# Shared by run.sh and multisite.sh. Expects WP_PATH, BUILD and DEBUG_LOG set
# by the caller, and `set -euo pipefail` in effect.
# shellcheck shell=bash
SLUG="onsite-spam-guard"
CHECKS="$( cd "$( dirname "${BASH_SOURCE[0]}" )" && pwd )/checks.php"
DEST="${WP_PATH}/wp-content/plugins/${SLUG}"

if [ -n "${WP_CLI:-}" ]; then
	WP=( php "${WP_CLI}" )
else
	WP=( wp )
fi

# Not named wp(): with WP=( wp ) the function would call itself.
wpcli() { "${WP[@]}" --path="${WP_PATH}" "$@"; }
checks() { wpcli eval-file "${CHECKS}" "$@"; }
stage() { printf '\n== %s\n' "$1"; }

# Install the build as an update would leave it: files replaced in place.
install_build() {
	rm -rf "${DEST}"
	cp -R "${BUILD}" "${DEST}"
}

# Fail on anything this plugin, or WordPress on its behalf, wrote to the log.
#
# The minimum is WordPress 6.2 on PHP 8.2, and 6.2's PHP 8.2 support was beta:
# core raises deprecations of its own. Those are PHP-level deprecations in
# wp-includes/ or wp-admin/, and are reported but not failed. Everything else
# fails, including WordPress's own "called incorrectly" and "deprecated since"
# notices — core files raise those, but on behalf of whoever called them.
scan_log() {
	[ -f "${DEBUG_LOG}" ] || { echo "  ok    no debug log written"; return 0; }

	awk -v core="${WP_PATH%/}/wp-" '
		function flush() {
			if ( entry == "" ) return
			if ( entry ~ /called <strong>incorrectly<\/strong>|is <strong>deprecated<\/strong> since|deprecated since version/ ) {
				failed++; print "  FAIL  " entry
			} else if ( entry ~ /PHP Deprecated:/ && ( index( entry, core "includes/" ) || index( entry, core "admin/" ) ) ) {
				excused++
			} else {
				failed++; print "  FAIL  " entry
			}
			entry = ""
		}
		/^\[/ { flush(); entry = $0; next }
		{ entry = entry "\n" $0 }
		END {
			flush()
			printf "  %s   %d error(s); %d core deprecation(s) excused\n", ( failed ? "FAIL" : "ok  " ), failed, excused
			exit failed ? 1 : 0
		}
	' "${DEBUG_LOG}"
}
