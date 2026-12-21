#!/usr/bin/env bash
#
# Smoke-test a built copy of the plugin on a multisite network.
#
# Activation runs for one site even when the plugin is network-activated, so
# every other site has to set itself up on its first request (#2). CI runs
# this on a fresh network at the newest version the readme claims.
#
# Stages, each asserted by tests/smoke/checks.php:
#   1. A subsite that existed before network activation, on its first
#      request: its defaults seeded, its own log table, its own daily purge,
#      and spam sent to it refused and logged in its own table only.
#   2. The main site, which ran the activation hook: the same.
#   3. A subsite created after network activation: the same.
#   4. Deleting a subsite drops its log table.
#   5. Network deactivation unschedules every site's purge.
#   6. Uninstall removes the plugin's table and options from every site.
#   7. The debug log holds no error from this plugin (see scan_log).
#
# Usage:
#   tests/smoke/multisite.sh <wordpress-dir> <built-plugin-dir>
#
# The install must be a fresh subdirectory network (`wp core multisite-install`)
# with WP_DEBUG and WP_DEBUG_LOG on, as for run.sh. It creates and deletes
# subsites and uninstalls the plugin, so use one you can throw away.
#
#   WP_CLI=/path/wp-cli.phar   use this WP-CLI rather than `wp` from PATH
#
set -euo pipefail

WP_PATH="${1:?usage: multisite.sh <wordpress-dir> <built-plugin-dir>}"
BUILD="${2:?usage: multisite.sh <wordpress-dir> <built-plugin-dir>}"
DEBUG_LOG="${DEBUG_LOG:-${WP_PATH}/wp-content/debug.log}"

# shellcheck source=tests/smoke/lib.sh
. "$( cd "$( dirname "${BASH_SOURCE[0]}" )" && pwd )/lib.sh"

# The URL WP-CLI needs to run a request on one site of the network.
site_url() { wpcli site list --field=url --site__in="$1"; }

: > "${DEBUG_LOG}"
echo "WordPress $( wpcli core version ) on PHP $( wpcli eval 'echo PHP_VERSION;' ), multisite"
wpcli eval 'exit( is_multisite() ? 0 : 1 );' || { echo "  FAIL  not a multisite install"; exit 1; }

stage "1. A subsite that existed before network activation"
before_id="$( wpcli site create --slug=before --porcelain )"
before_url="$( site_url "${before_id}" )"
install_build
wpcli plugin activate "${SLUG}" --network --quiet
checks ms-site --url="${before_url}"

stage "2. The main site, which ran the activation hook"
checks ms-site

stage "3. A subsite created after network activation"
after_id="$( wpcli site create --slug=after --porcelain )"
checks ms-site --url="$( site_url "${after_id}" )"

stage "4. Deleting a subsite"
after_prefix="$( wpcli eval "echo \$GLOBALS['wpdb']->get_blog_prefix( ${after_id} );" )"
wpcli site delete "${after_id}" --yes --quiet
checks ms-dropped "${after_prefix}"

stage "5. Network deactivation"
wpcli plugin deactivate "${SLUG}" --network --quiet
checks ms-deactivated
checks ms-deactivated --url="${before_url}"

stage "6. Uninstall"
wpcli plugin uninstall "${SLUG}" --quiet
checks uninstalled
checks uninstalled --url="${before_url}"

stage "7. PHP errors"
scan_log
