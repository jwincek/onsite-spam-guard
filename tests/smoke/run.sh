#!/usr/bin/env bash
#
# Smoke-test a built copy of the plugin inside a real WordPress install.
#
# PHPUnit runs against stubs, so it cannot show the plugin working on any
# particular WordPress. This does. CI runs it at both ends of the range the
# plugin claims: the declared minimum (`Requires at least`, on the minimum
# PHP) and the newest version tested (`Tested up to`), and on 7.1, the last
# version with the Abilities API but not 7.2's `required_capabilities`.
#
# Stages, each asserted by tests/smoke/checks.php:
#   1. Upgrade from the previous release by replacing its files, as an update
#      does — no reactivation and no admin_init — then block and log spam.
#   2. Uninstall that upgraded install.
#   3. Fresh activation.
#   4. Admin: settings, menu, settings page, spam log page, Site Health test.
#   5. Guard pipeline: a genuine comment passes, honeypot spam is blocked,
#      monitor mode lets it through and logs it, a check on trial logs
#      without blocking, and blocks once switched on, and the log keeps as
#      much of each address as the IP setting says.
#   6. Abilities: registered, admin-only and free of personal data on
#      WordPress 6.9+; absent and harmless below it.
#   7. Every integration initialises with its host plugin absent.
#   8. Jetpack response decisions, with Jetpack's post type and spam status
#      stood in: verdicts stored on save, owner decisions counted, the
#      monitored review's queries.
#   9. WooCommerce reviews, with WooCommerce's init hook and product post
#      type stood in: checked and logged as reviews under their own setting.
#  10. The optional behavioral check through real comments: off by default,
#      bot-like data refused once on, human-like and missing data accepted,
#      a per-form threshold and Log only respected.
#  11. Log size cap: the newest entries kept, the summary counting from
#      when the log is complete and saying why, clearing resetting it.
#  12. Comments alongside the real Akismet: what this plugin refuses never
#      reaches Akismet, and none of Akismet's requests leaves the machine.
#  13. The real WPForms Lite: the fields inside its form, refusals as its
#      form error, nothing recorded until it accepts a submission.
#  14. The real Fluent Forms, the same way (WordPress 6.5 and later).
#  15. Uninstall, including the verdicts and decisions on responses.
#  16. The debug log holds no error from this plugin (see scan_log).
#
# Usage:
#   tests/smoke/run.sh <wordpress-dir> <built-plugin-dir>
#
# The WordPress install must have WP_DEBUG and WP_DEBUG_LOG on, with the log
# at DEBUG_LOG (default <wordpress-dir>/wp-content/debug.log).
#
#   WP_CLI=/path/wp-cli.phar   use this WP-CLI rather than `wp` from PATH
#   UPGRADE_FROM=x.y.z          previous release to upgrade from (default below)
#
set -euo pipefail

WP_PATH="${1:?usage: run.sh <wordpress-dir> <built-plugin-dir>}"
BUILD="${2:?usage: run.sh <wordpress-dir> <built-plugin-dir>}"
DEBUG_LOG="${DEBUG_LOG:-${WP_PATH}/wp-content/debug.log}"

# The last release before the newest schema migration, so stage 1 exercises
# that migration. Move it forward whenever Database_Manager::DB_VERSION changes.
UPGRADE_FROM="${UPGRADE_FROM:-1.5.1}"

# shellcheck source=tests/smoke/lib.sh
. "$( cd "$( dirname "${BASH_SOURCE[0]}" )" && pwd )/lib.sh"

: > "${DEBUG_LOG}"
echo "WordPress $( wpcli core version ) on PHP $( wpcli eval 'echo PHP_VERSION;' )"

stage "1. Upgrade from ${UPGRADE_FROM} without reactivation"
wpcli plugin install "${SLUG}" --version="${UPGRADE_FROM}" --activate --force --quiet
from_schema="$( wpcli option get simple_spam_shield_db_version )"
# Before 1.9.0 reviews were checked as comments whatever the review setting
# said. A site with comments protected, reviews switched off and comment
# overrides set should keep that protection for its reviews.
wpcli option update simple_spam_shield_protect_woo_reviews 0 --quiet
wpcli option update simple_spam_shield_link_limit_max__comment 7 --quiet
wpcli option update simple_spam_shield_rate_limit_max__comment 5 --quiet
wpcli option update simple_spam_shield_rate_limit_max__woo_review 20 --quiet
install_build
checks upgrade "${from_schema}"

stage "2. Uninstall the upgraded install"
wpcli plugin uninstall "${SLUG}" --deactivate --quiet
checks uninstalled

stage "3. Fresh activation"
install_build
wpcli plugin activate "${SLUG}" --quiet
checks activation

stage "4. Admin screens"
# WP_ADMIN must be defined before WordPress loads, so is_admin() is true on
# plugins_loaded; checks.php sets up the rest of the admin request.
checks admin --exec="define( 'WP_ADMIN', true );"

stage "5. Guard pipeline"
checks guards

stage "6. Abilities"
checks abilities

stage "7. Integrations without their host plugins"
checks integrations

stage "8. Jetpack response decisions"
checks decisions

stage "9. WooCommerce reviews, with WooCommerce stood in"
checks reviews
# Again with comment protection off before the plugin loads, so only the
# WooCommerce integration registers the check.
comments_was="$( wpcli option get simple_spam_shield_protect_comments )"
wpcli option update simple_spam_shield_protect_comments 0 --quiet
checks reviews-only
wpcli option update simple_spam_shield_protect_comments "${comments_was}" --quiet

stage "10. Behavioral check"
checks behavioral

stage "11. Log size cap"
# Renders the Spam Logs and settings pages, so wp-admin like stage 4.
checks log-cap --exec="define( 'WP_ADMIN', true );"

stage "12. Alongside Akismet"
# The real Akismet, from WordPress.org; checks.php answers its requests, so
# none leaves the machine. Activating it sends none. checks.php also
# deactivates it, because its deactivation always posts to its API; deleting
# the files afterwards runs none of its code. Gone before the uninstall stage.
wpcli plugin install akismet --activate --quiet
checks akismet
wpcli plugin delete akismet --quiet

stage "13. Alongside WPForms"
# The real WPForms Lite, from WordPress.org. checks.php activates and
# deactivates it and answers every request it makes in between, so none
# leaves the machine. Deleting the files afterwards runs none of its code.
# Gone before the uninstall stage.
wpcli plugin install wpforms-lite --quiet
checks activate wpforms-lite/wpforms.php
checks wpforms
checks deactivate wpforms-lite/wpforms.php
wpcli plugin delete wpforms-lite --quiet

stage "14. Alongside Fluent Forms"
# The real Fluent Forms, handled the same way. It requires WordPress 6.5, so
# the floor job skips it.
if [ "$( wpcli eval 'echo version_compare( get_bloginfo( "version" ), "6.5", ">=" ) ? "yes" : "no";' )" = yes ]; then
	wpcli plugin install fluentform --quiet
	checks activate fluentform/fluentform.php
	checks fluentforms
	checks deactivate fluentform/fluentform.php
	wpcli plugin delete fluentform --quiet
else
	echo "  skip  Fluent Forms requires WordPress 6.5"
fi

stage "15. Uninstall"
wpcli plugin uninstall "${SLUG}" --deactivate --quiet
checks uninstalled

stage "16. PHP errors"
scan_log
