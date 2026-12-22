# AGENTS.md

How coding agents should work on Onsite Spam Guard. Read
[CONTRIBUTING.md](CONTRIBUTING.md) before changing anything: it covers setup,
the quality checks, how the code is organised, adding a guard, releases, and
why the internals are named `simple_spam_shield`.
[tests/README.md](tests/README.md) covers the test suites. This file lists what
is easy to get wrong despite them.

## What the plugin promises

- **Nothing leaves the site.** The plugin makes no HTTP requests, and no change
  may add one: no external service, no telemetry. A test that exercises code
  which could make a request, such as another plugin's spam service, answers
  it with a `pre_http_request` filter so nothing leaves the machine.
- **The abilities return no personal data:** no IP address, user agent or
  submitted text. `Abilities_API::entry()` picks the fields it returns, so a
  column added to the log is not exposed by default. Keep it that way.

## What fails quietly, or late

- **A form integration prints its hidden fields itself,** with
  `Assets::field_markup()` on the form plugin's own hook, as the integrations
  do on `comment_form`, `jetpack_contact_form_html`, `wpcf7_form_elements`,
  `wpforms_display_submit_before`, `fluentform/form_element_start`,
  `submit_job_form_end` and the registration forms' hooks. Leaving it to
  `guard.js` failed twice without an error: when Jetpack changed its markup
  (1.7.2), and under a strict Content Security Policy, which blocks the
  inline settings `guard.js` reads (1.7.3).
- **A form plugin's stylesheet can undo the honeypot's hiding.** WPForms
  resets everything inside its forms with a more specific selector; the field
  stayed invisible but took up space, which no test showed. For a new
  integration, look at the rendered form in a browser and check the
  honeypot's box is 1×1 and off-screen.
- **In the `comment` and `woo_review` contexts a missing token is refused,**
  not skipped (`Abstract_Guard::is_js_injected_context()`). A change to how
  those forms render must keep the token in them, or every genuine comment is
  refused.
- **Make the translation template with WP-CLI 3.0.1,** the phar CI downloads,
  not an older local WP-CLI, and pass `--exclude=build`. Put a translator
  comment immediately before its gettext call: 3.0.1 drops one placed before a
  `?:` branch, and `bin/check-pot.sh`, which compares only strings, does not
  notice.
- **WordPress 6.9 to 7.1 report an ability argument they don't know** through
  `_doing_it_wrong`. Feature-detect anything newer, as `required_capabilities`
  is with `property_exists( WP_Ability::class, ... )`. CI's 7.1 smoke job fails
  on that notice.
- **On a network, activation runs for one site.** Anything every site needs
  (defaults, the log table, the daily purge) is set up on that site's own
  first request, from `plugins_loaded`: see `Core\Lifecycle`. A new setting
  whose missing-option fallback differs from `config/settings.json` is wrong
  on every subsite until then. CI's multisite job runs
  `tests/smoke/multisite.sh` on a real network.
- **When `Requires at least` or `Tested up to` moves, move the smoke matrix**
  in `.github/workflows/ci.yml` with it. A step fails a job whose WordPress
  version no longer matches the claim it represents.
- **A fix comes with the test that would have caught it,** and that test fails
  once the fix is reverted. Try it. Where only real WordPress can show the
  bug, add a check to `tests/smoke/checks.php`.
- **Names stored in a site's database or used by other plugins never change:**
  option keys, including the per-form `{option}__{context}` ones; context
  slugs; the log table and its columns; hook and filter names; the functions
  in `includes/api.php`; ability names.

## Pull requests and releases

A person reviews and merges pull requests, and decides when to release. Agents
prepare both, and don't merge.

- **Work on a branch** and open a pull request. `main` is what releases are
  tagged from.
- **Never push a `v*` tag unless asked.** It starts the release workflow,
  which publishes to GitHub and WordPress.org. When asked, tag `origin/main`
  by name, not whatever happens to be checked out.
- **Add an entry under `## [Unreleased]` in [CHANGELOG.md](CHANGELOG.md)** for
  anything a site, a developer or a contributor would notice. Tooling and CI
  changes go under `### Internal`; a change only to docs needs none. The
  `readme.txt` changelog is written when releasing.
- **Keep docblock tags out of commit messages, pull request titles and
  descriptions,** unless in backticks. A bare `@since` or `@param` there links
  a GitHub user of that name, and a squash merge copies it to `main`. Write
  "since 7.2".

## This repository is public

Nothing about a particular site, person or machine goes into code, tests,
fixtures, commits, pull requests or issues. That means no real submissions,
spam-log rows or form exports, which hold real people's names, emails, phone
numbers and IP addresses; no site names or URLs; no API keys; no local paths.
Describe evidence from a real site with counts and invented examples. In tests
and screenshots, use documentation addresses (`192.0.2.0/24`,
`198.51.100.0/24`, `203.0.113.0/24`, `2001:db8::/32`) and example domains, as
`bin/screenshots.mjs` does.

## Markdown

Hard-wrap Markdown at about 79 columns, like CONTRIBUTING.md.
