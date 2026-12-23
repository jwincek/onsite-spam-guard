# Changelog

All notable changes to Onsite Spam Guard are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

The user-facing changelog shipped to WordPress.org lives in the
`== Changelog ==` section of `readme.txt`; keep the two in sync.

## [Unreleased]

## [1.9.0] - 2026-12-23

### Added
- **WPForms** (#38): every WPForms form is protected, with WPForms Lite or a
  paid version, and a **WPForms forms** switch appears under Protection
  targets. WPForms Lite has a honeypot and a minimum submit time of its own
  but no checks on what a message says or who sends it; this adds the
  keyword and link rules, the structural checks, duplicate detection and the
  rate limit, plus the log. The hidden fields are rendered inside the form,
  outside `wpforms[fields]`, where WPForms' honeypot would take them for its
  own decoy. A refusal is a form-level error shown above the form, and it
  stops the submission before WPForms' CAPTCHA verification and Akismet run.
  What the guards record waits until WPForms accepts the submission, so one
  WPForms refused can be sent again without being refused as a duplicate.
  Field types decide what each value is: text, paragraph and rich-text fields
  are the message, the first name and email fields are the sender, phone
  fields go to the placeholder-phone check, and website and choice fields are
  left out, as is a text field holding nothing but a web address. Per-form
  thresholds use the `wpforms` context.
- **Fluent Forms** (#40): every Fluent Forms form is protected, and a
  **Fluent Forms forms** switch appears under Protection targets. Fluent
  Forms limits how often one address can submit, and its honeypot and token
  check are off until a site turns them on; this adds the honeypot, time and
  signature checks from the start, plus the keyword and link rules, the
  structural checks, duplicate detection and the log. The hidden fields are
  rendered inside the form and read from the posted form data, because
  Fluent Forms drops keys that aren't form fields before its hooks see them.
  A refusal is Fluent Forms' own form-level validation error, shown below the
  submit button, and it stops the submission before Fluent Forms' rate limit,
  CAPTCHA verification, Akismet and CleanTalk run. What the guards record
  waits until Fluent Forms is about to save the entry, and is dropped if
  Akismet or CleanTalk marked it as spam, so a submission Fluent Forms
  refused can be sent again without being refused as a duplicate. Field
  types decide what each value is: text, paragraph and rich-text fields are
  the message, the first name and email fields are the sender, phone fields
  go to the placeholder-phone check, and website, password and choice fields
  are left out, as is a text field holding nothing but a web address.
  Per-form thresholds use the `fluent_forms` context. Fluent Forms itself
  requires WordPress 6.5.
- **Spam Guard → Test a Submission** (#59): paste a message, with a name,
  email, phone and IP address if you like, choose a form, and see which
  checks would object and what the form's settings would do with it: block
  it, let monitor mode through, only log it, or pass it. Nothing is blocked,
  logged, counted or remembered. The checks that judge the text are run, with
  the form's own thresholds: blocked keywords, the link limit, a link in the
  name, the site's own domain as sender, a placeholder phone number and the
  site's domain in the message. The rest are listed as not tested, each with
  the reason: the honeypot, time gate, signature and behavioral checks judge
  how a browser filled in the form; the rate limit would spend the sender's
  allowance; duplicate detection compares against what the same sender sent
  recently; another plugin's check might record something. Input is judged
  as an anonymous visitor's, from the IP address entered, so the own-domain
  check doesn't exempt you and the allowlist sees the visitor's address, not
  yours. The name and message reach the checks as typed, as a form's do: HTML
  filtering would remove tag-shaped text such as `<https://…>` and change
  `&`, so a test could pass what a real submission fails. A comment or
  review's name has its tags stripped first, as WordPress does. Each Spam
  Logs entry has a **Test** link that opens the page filled in from it (the
  log keeps the first 500 characters, with HTML it doesn't allow removed, and
  no name or email, and the page says so; when the log keeps shortened IP
  addresses or none, the address is left blank), and the Spam Logs header
  links to the page.
- The dashboard's **At a Glance** box shows how many submissions were blocked
  as spam this week, linked to the Spam Logs filtered to them (#60). When
  monitor mode let anything through, a second line says how many, linked to
  those entries. Only real blocks are counted as blocked; entries only checks
  on trial objected to are left to the Guards tab. It reads the cached 7-day
  summary, is shown to users who can open the log, and is hidden while
  logging is off, when its count would be a confident zero.

### Changed
- The proxy check in Site Health and on the Allowlist tab is **critical**,
  not recommended, when a forwarded header shows a proxy the plugin is not
  using and the rate limit is on (#61). Every visitor then appears to come
  from the proxy and draws on one allowance, so a single busy window can
  refuse everyone's submissions. A rate limit set to Log only, or with a
  maximum of 0, refuses nobody and leaves the verdict at recommended.
- Checks run before Akismet, so a submission this plugin refuses no longer
  costs an Akismet check or sends the submission to Akismet (#89). Contact
  Form 7 and Jetpack forms are checked at priority 5, ahead of their own
  checks: Contact Form 7's Stripe (6), reCAPTCHA and Turnstile (9), and
  Akismet and disallowed list (10); Jetpack's blocklist and Akismet (10).
  Each of those returns early for a submission already marked spam. Contact
  Form 7's ran last before, so every refused submission still went to
  Akismet; Jetpack's order depended on which plugin registered first.
  Comments and WooCommerce reviews are checked at priority 0, ahead of
  Akismet's check at 1. Akismet checks every comment whatever an earlier
  check decided, so for a comment sent to the spam queue its
  `preprocess_comment` callback is removed for that comment and put back
  before the next. Return false from the new
  `simple_spam_shield_skip_akismet` filter to keep Akismet checking every
  comment. Whatever this plugin lets through, monitored, logged only or
  allowlisted, still reaches Akismet. Checking first means a Contact Form 7
  or Jetpack submission passes here before the host plugin's own checks have
  run, so what the guards record about an accepted submission (the duplicate
  check's fingerprint) is held until the end of the host's spam filter and
  kept only if nothing there refused it. A visitor refused by, say, an
  expired Turnstile token can send the same message again without being
  refused as a duplicate.

### Fixed
- Multisite (#2). On a network-activated install, subsites never got the
  plugin's defaults, because WordPress runs the activation hook for one site
  only. Most settings fall back to the same values, but the blocked keywords
  fall back to an empty list, so on a subsite nobody had saved settings on
  the keyword check had no keywords. Each site now gets any default it lacks
  on its first request, once per plugin version; a setting a site already
  has, even an empty one, is left alone. Network deactivation now unschedules
  the daily purge on every site, not only the current one (a large network,
  by `wp_is_large_network()`, is spared the loop). Deleting a subsite now
  deletes its log table, which WordPress left behind because it drops only
  the tables it knows about.
- After one comment was sent to the spam queue, every later comment created
  in the same request was too: the flag behind it was never reset. An import,
  or anything else calling `wp_new_comment()` more than once, sent genuine
  comments to spam. Reproduced on real WordPress by the new smoke stage.
- `Jetpack_Forms::check_form()` took its status as `bool`, but Jetpack's
  Akismet check returns a `WP_Error` to discard a submission; had it run
  first, the next filter would have fatally rejected it. The status is now
  `mixed` and passed through.
- WooCommerce product reviews were checked as ordinary comments (#90). They
  were logged as comments, so the Per-form tab's review settings, monitor mode
  for reviews included, never applied to them; and with **WordPress comments**
  off and **WooCommerce product reviews** on, reviews were not checked at all.
  The review-only check hung on `woocommerce_new_comment`, which WooCommerce
  never fires for a review submitted through the comment form. Reviews now go
  through the comment check, which tells them apart by the commented post's
  type (`product`, once WooCommerce has loaded), checks and logs them as
  `woo_review` under the review setting, and leaves the comment setting to
  comments. A blog post's comments with review protection on and comment
  protection off are, as the setting says, not checked. On updating, a site
  that protected comments keeps the protection its reviews had: **WooCommerce
  product reviews** is switched on if it was off, and each per-form override
  set for comments (monitor mode or a threshold) that reviews don't have is
  copied to them; a review override already set is kept. A site that didn't
  protect comments had unchecked reviews, and its reviews now follow the
  review setting.

### Internal
- `bin/screenshots.mjs` takes two more shots: a test run on the Test a
  Submission page, and the dashboard's At a Glance box with other plugins'
  counts hidden. It shows the first Spam Logs entry's row actions, and
  refuses to run when the readme's captions and its shots differ in number.
- The optional behavioral check has tests for each scoring rule and the
  edges of its band, the threshold, a per-form threshold, and the scores
  realistic visitors get today, pinned so a change to the rules is
  deliberate (#102). The four earlier tests caught none of 14 deliberate
  changes to the scoring; these catch all of them. The smoke test gains a
  stage that switches the check on and sends bot-like, human-like and
  missing data through real comments, the only test of the comment form's
  data reaching the check.
- `Link_Limit::is_bare_url()` is the one test for a field holding nothing but
  a web address. Contact Form 7's private copy is gone, and the WPForms and
  Fluent Forms integrations use it too.
- The WPForms integration finds WPForms' processor before checking, so a
  copy of WPForms without one gets no check rather than a logged block it
  can't enforce.
- The honeypot's hiding rules are `!important`. WPForms' stylesheet resets
  everything inside its forms with a more specific selector, which put back
  the field's position, size and overflow: it stayed invisible but left a
  gap above the submit button.
- The smoke test has a WPForms stage: the real WPForms Lite, installed from
  WordPress.org each run, with every request it makes answered locally. It
  checks the fields are rendered inside the form once, and drives WPForms'
  own processor with a genuine message, a duplicate, a filled honeypot, a
  blocked keyword, and a submission WPForms refuses and is then sent again.
  WordPress.org's update checks are answered with an empty reply rather than
  refused, because WordPress 6.2 logs a refused check as a PHP warning.
- The smoke test has a Fluent Forms stage, built the same way: the real
  Fluent Forms from WordPress.org, its own submission handler, and the same
  cases, run on WordPress 6.5 and later and skipped on 6.2. Both stages
  activate and deactivate their plugin through shared `activate` and
  `deactivate` modes in `checks.php`, with the plugin's requests answered.
- `Guard_Runner::run()` takes a third argument, `$defer_commit`, that holds
  an accepted submission's commit until `Guard_Runner::commit_deferred()` or
  `discard_deferred()`; the Contact Form 7 and Jetpack integrations settle it
  in a `PHP_INT_MAX` callback on their spam filters. The migration of review
  settings runs in `Lifecycle::seed_defaults()`, before any default is added,
  for a site last set up before 1.9.0.
- The smoke test's Akismet stage deactivates Akismet itself, while it still
  answers Akismet's requests, and run.sh deletes the files without running
  its code: Akismet's deactivation always posts to its API, key or no key,
  and uninstalling it from a separate WP-CLI process sent that request. The
  upgrade stage switches reviews off and sets comment overrides on the
  previous release, and checks the update carried them over.
- `Guard_Runner::guards()` returns the registered guards, and
  `Guard_Runner::is_allowlisted()` is public, for `Core\Submission_Test`.
  `Database_Manager::get_entry()` reads one log row.
- The unit-test stubs add `wp_create_nonce()` and `wp_set_current_user()`.
- The smoke test's admin stage runs a test on the page and checks it logged
  nothing and stored no transient, then opens it from a log entry's Test link
  and checks the message, form and IP address are filled in.
- The unit-test stubs record each filter's priority and add `has_filter()` and
  `remove_filter()`.
- A smoke stage installs the real Akismet, answers its requests locally, and
  counts its comment checks: none for a comment this plugin refuses, one for a
  genuine comment straight after it, one with the opt-out filter, and one for
  a comment monitor mode lets through.
- The unit-test stubs add `did_action()` (counting each `do_action()`) and
  `get_post_type()`, a network of sites with `switch_to_blog()`, per-site cron
  events, `$wpdb->get_blog_prefix()`, and the real `SIMPLE_SPAM_SHIELD_VERSION`
  read from the main file.
- Activation, deactivation and per-site setup move to `Core\Lifecycle`.
- `tests/smoke/multisite.sh` runs the plugin on a real subdirectory network:
  a subsite that existed before network activation, the main site and a
  subsite created after each get their defaults, their own log table and
  purge, and log spam in their own table only; deleting a subsite drops its
  table; network deactivation unschedules every purge; uninstall cleans every
  site. CI runs it on WordPress 7.2 in a new "WordPress multisite" job. The
  helpers it shares with `run.sh` move to `tests/smoke/lib.sh`.
- The smoke test's admin stage checks the proxy verdict with the rate limit
  blocking, logging only and off, and the At a Glance line.
- A smoke stage stands in WooCommerce's `woocommerce_init` and `product` post
  type and checks reviews through `wp_new_comment()`: logged as `woo_review`,
  monitored on their own, unchecked with review protection off, and checked
  with only review protection on.

## [1.8.0] - 2026-12-21

### Added
- Your spam / not-spam decisions in Jetpack's Responses screen are counted
  against the plugin's verdict on each response (#76). Each response Jetpack
  saves carries that verdict (blocked, would have blocked, passed or
  allowlisted) and the checks that objected, as post meta. Moving a response
  between the inbox and spam records your decision. The Spam Logs screen
  totals them — for example, how many responses it blocked you marked not
  spam, and how many it let through you marked spam — and a monitored Jetpack
  form's review says how many of the responses it would have blocked you
  marked spam. Only the verdict and your decision are stored; responses saved
  before this update carry no verdict and are not counted.
- `Guard_Runner::last_result()`: what the latest check decided and which
  guards objected, for integrations that record it against what they save.
- Uninstall also removes the verdicts and decisions stored on responses, and
  the totals.
- A limit on the spam log's size (#72): it keeps the newest 50,000 entries by
  default, adjustable under Logging → "Keep at most" (0 for no limit) or with
  the `simple_spam_shield_log_max_entries` filter. The daily purge enforces
  it, and so does about one insert in a hundred, so a flood of refused
  submissions can't outgrow it between purges.
- Four structural checks (#75), aimed at the sales outreach and lead-generation
  messages that pass the existing checks:
  - **Link in a name** rejects a name field holding a link or markup. It
    blocks from the start.
  - **Sender at the site's own domain** flags an anonymous submission from an
    address at the site's own domain. Logged-in users are exempt.
  - **Placeholder phone number** flags North American numbers nobody has: the
    555 exchange, a repeated block of digits, or a run in sequence.
  - **Site's own address in the message** flags a message naming the site's
    domain. A link to a page on the site does not count.

  The last three start in log-only mode.
- **Log only** for every guard (#75): a second checkbox beside each guard on
  the Guards tab. A guard on trial is evaluated and logged but never blocks,
  while the others keep working. Submissions only trial guards objected to are
  logged with the new `log_only` outcome, labelled "Logged only (check on
  trial)" and filterable in the Spam Logs, and counted in the summary. Under
  each guard on trial, the Guards tab shows how many it has caught and how
  many of the Jetpack responses it flagged you marked spam and not spam.
  Guard definitions accept `log_only_by_default`.
- The Guards tab shows each guard's description.
- Contact Form 7 `[tel]` fields are passed to the checks as `phone`, so the
  placeholder-phone check reads them; they are not screened as content.
- `Guard_Runner::last_result()` lists the guards on trial that objected under
  `log_only`, and a Jetpack response's stored guards include them.
- The `onsite-spam-guard/stats` ability reports `log_only`, and
  `onsite-spam-guard/recent-blocks` accepts and returns the `log_only`
  outcome.
- A Logging-tab setting for how much of each visitor's IP address the log
  keeps (#77): the full address (the default), a shortened one (WordPress's
  `wp_privacy_anonymize_ip()`: the last octet of an IPv4 address cleared, an
  IPv6 address cut to its /64 network), or none. Choosing to keep less also
  rewrites the entries already logged. The checks still use the full address;
  only the log changes. The suggested privacy-policy text follows the setting.
- Jetpack forms log no address when the site has told Jetpack to forget
  visitor addresses (`jetpack_contact_form_forget_ip_address`).
- The `simple_spam_shield_logged_ip` filter, for the address written to each
  log entry.
- When entries inside the last week have been deleted, by the limit or by a
  retention window shorter than a week, the Spam Logs summary counts from
  when the log is complete ("Blocked since …") and says why, rather than
  undercounting during exactly the floods the limit is for. The monitored-form
  review says so too, and the `onsite-spam-guard/stats` ability reports it as
  `complete_since`.

### Fixed
- Number fields whose range runs past four digits (the duplicate-detection and
  rate-limit windows, up to 86,400 seconds, and the log's entry limit) were
  WordPress's `small-text` width, which shows about four digits: the entry
  limit's own default of 50,000 appeared as "5000". `Admin::number_class()`
  gives those fields, on the Guards, Per-form and Logging tabs, a width that
  fits their largest value.

### Internal
- The smoke test stands in for Jetpack's post type and spam status to run
  verdicts, decisions and the monitored review's queries on real WordPress,
  and checks uninstall leaves none of that meta behind. A new stage fills the
  log past a small limit and checks what is kept and what the Spam Logs
  screen says.
- `AGENTS.md` for coding agents, listing what CONTRIBUTING.md and
  tests/README.md leave easy to get wrong, and a `CLAUDE.md` that loads it.
  Both are left out of the plugin package.
- The screenshot script also seeds a log-only entry and a link-in-a-name block,
  so the Spam Logs and Guards tab shots show 1.8.0's checks at work.

## [1.7.4] - 2026-12-08

### Changed
- Tested up to WordPress 7.2. Checked against 7.2's source: the abilities
  register and validate as before (7.2 now sanitizes ability input first, so
  a numeric string `limit` is accepted); the `comment_form` action 1.7.3 uses
  is unchanged; 7.2's new `note` and `reaction` comment types are created
  through REST, which does not fire `preprocess_comment`, so editor notes
  never reach the comment check; and core's new `core/settings-get` ability
  exposes only settings registered with `show_in_abilities`, which none of
  this plugin's are.
- On WordPress 7.2+, both abilities also declare `manage_options` through
  `required_capabilities`. `permission_callback` stays for 6.9 to 7.1, which
  report the argument as a mistake (`_doing_it_wrong`), so it is passed only
  when `WP_Ability` has the property.
- CI tests WordPress 6.2.16 (was 6.2.15) and 7.2 (was 7.1.4), and runs Plugin
  Check against 7.2. A third smoke job on 7.1.5 (PHP 8.3) covers the abilities'
  registration without `required_capabilities`; its log scan fails on any
  "called incorrectly" notice.

### Fixed
- The CI step that checks a smoke job's WordPress version against
  `Requires at least` / `Tested up to` compared `${WP_VERSION%.*}`, which turns
  `7.2` into `7`: a release without a patch number would have failed it. It now
  compares major.minor. The new 7.1 job, which claims nothing, skips the step.

## [1.7.3] - 2026-11-23

### Fixed
- Under a strict Content Security Policy every genuine comment and
  WooCommerce review was refused. Comment and review forms got their honeypot
  and token only from `guard.js`, which reads them from the inline script
  `wp_localize_script()` prints. A policy allowing only the site's own script
  files (`script-src 'self'`), as security plugins and hosts can send, blocks
  that script; `guard.js` exits when its settings object is missing, and in
  the `comment` and `woo_review` contexts a missing token is refused ("please
  enable JavaScript"). Reproduced in a browser with the policy applied: no
  fields on the comment form, and the server refused a token-less comment. The
  Jetpack form on the same page was unaffected, since 1.7.2 renders its fields
  server-side. `Comments::render_fields()` now prints `Assets::field_markup()`
  on the `comment_form` action, which fires inside every form
  `comment_form()` builds, WooCommerce's classic and block review forms
  included. The WooCommerce integration registers the same callback, and
  WordPress keeps one copy.

### Changed
- Comments and reviews no longer require JavaScript. With the token in the
  form's HTML, a visitor with scripts off is no longer refused. A comment
  arriving without a token still is: it did not come from a form the site
  rendered. That refusal now reads "please reload the page and try again"
  rather than "please enable JavaScript". This puts comments on the same
  footing as Jetpack, Contact Form 7 and WP Job Manager forms: a bot reading
  the HTML can obtain a token, but must avoid the server-rendered honeypot,
  wait out the time gate and pass the content guards.
- Removed `WooCommerce::add_form_fields()`, a `woocommerce_product_review_comment_form_args`
  filter that returned its argument unchanged.
- README: "Front-end injection" becomes "Front-end fields", describing which
  forms get server-rendered fields and what `guard.js` still adds. readme.txt
  gains a Content Security Policy FAQ.

## [1.7.2] - 2026-11-03

### Fixed
- Jetpack forms received none of the plugin's fields on current Jetpack, so
  the honeypot, time-gate, signature and behavioral guards never ran on them.
  Found from a live site's data: a bot's first submission reached Jetpack's
  inbox and only its repeat, seconds later, was refused as a duplicate. In
  the `jetpack_form` context no guard that reads a field ever matched, while
  the same bot, a minute later, filled the honeypot on a comment form. Current
  Jetpack (16.3.1) wraps the form in `.jetpack-contact-form-container`.
  `guard.js` looked for `.wp-block-jetpack-contact-form form` and
  `.jetpack-contact-form form`, which matched nothing, and for `jetpack_form` a
  missing token skips rather than fails. The integration now renders
  `Assets::field_markup()` right after the opening `<form>` tag through
  Jetpack's `jetpack_contact_form_html` filter, as the Contact Form 7, WP Job
  Manager and registration integrations already did, and the selectors add
  `form.jetpack-contact-form__form`. Verified in a browser on Jetpack 16.3.1:
  the form carries one token, one behavioral field and one hidden honeypot; a
  person's submission is accepted; a bot filling every field is refused on its
  first submission and stored by Jetpack as spam. Against 1.7.1 the same form
  had no honeypot at all. Pages cached before the update keep the old form
  HTML until the cache is cleared.
- The README described a two-phase Jetpack integration (`template_redirect`
  plus the spam filter) that did not exist. It now describes the two filters
  the integration uses.

## [1.7.1] - 2026-11-01

### Fixed
- The rate limit keyed IPv6 senders by their exact address. A subscriber is
  normally allocated a whole /64 and can use any address in it, so each
  submission from a new address started a fresh budget. `Request::sender()`
  returns the address for IPv4 and its /64 network for IPv6 (for example
  `2001:db8:1:2::/64`). `Rate_Limit` keys on it, and so does the `Duplicate`
  fingerprint, so moving within the network is not a new sender. The rate
  limit is off by default.
- Addresses are canonical. `Request::ip()` returns one spelling per address
  (as `inet_ntop()` writes it), and an IPv4 client reported as
  `::ffff:a.b.c.d` as plain IPv4. The same address in different case or
  zero-padding used to be a different sender, was logged differently, and
  missed an exact allowlist entry written another way; an IPv4 client
  reported in IPv6 form also missed IPv4 allowlist entries and ranges. The
  allowlist's exact match now compares canonical forms on both sides
  (`Request::canonical()`).

### Changed
- CI tests the newest point releases at both ends of the supported range:
  WordPress 6.2.15 (was 6.2.13) and 7.1.4 (was 7.1.2).

## [1.7.0] - 2026-09-30

### Added
- Contexts can carry threshold `defaults` (#45) through the
  `simple_spam_shield_contexts` filter, so an integration ships starting values
  that suit its form instead of inheriting ones tuned for comments. Only the
  six per-form thresholds are accepted (`Contexts::THRESHOLDS`), clamped to the
  settings page's bounds; monitor mode, guard toggles and anything else are
  dropped, so a registration cannot default its form's protection off. A
  per-form override still wins, and so does a global the site changed from the
  shipped default. The issue proposed placing the context default *below* the
  global; that would never have applied, because activation stores every
  default and saving the settings page stores every field, so the global
  exists on practically every site. A global still equal to the shipped default
  is therefore treated as unchosen. `Contexts::inherited()` resolves this for
  both the guards and the Per-form tab, whose blank fields now say whether they
  inherit the global value or the form's own default. The bounds, previously
  literals in the settings code, live in `Contexts::THRESHOLDS`, and a test
  fails if its defaults drift from `config/guards.json`.
- A review of each monitored form on the Per-form tab (#57): how long it has
  been monitored, how many submissions would have been blocked and by which
  guards, **View them** (the Spam Logs filtered to that form and to "Would have
  blocked") and **Enforce this form**, a nonce-protected `admin-post.php`
  action that sets its override to Enforce. Covers forms monitored by their own
  override or by the site-wide setting. When monitoring began is recorded as
  the mode changes (`simple_spam_shield_monitor_since`, and `__<context>` per
  form), by option hooks that also catch changes from WP-CLI, rather than
  inferred from the earliest monitored row — which would report nothing for a
  quiet week. Monitoring begun before 1.7.0 has no recorded start, and the
  review says so; with logging off it says nothing is being recorded rather
  than reporting zero.
- A **Settings** link in the plugin's row on the Plugins screen (#58), first
  in the row and shown only to users who can change the settings.
- Read-only abilities (#9) for WordPress 6.9+'s Abilities API:
  `onsite-spam-guard/stats` (the cached 7-day summary) and
  `onsite-spam-guard/recent-blocks` (recent log entries, `limit` 1–100 and an
  optional `outcome` filter). Both require `manage_options`, are annotated
  read-only and idempotent, and set `show_in_rest` explicitly — 7.1's `public`
  flag, which seeds it, is not in 6.9 or 7.0. **No personal data:** an entry
  carries when, where, which checks objected and why, never the IP address,
  user agent or content excerpt the log also holds, because an ability's output
  goes wherever its caller sends it — the site's AI provider, for the AI
  Client. Entries select fields rather than strip them, so a column added to
  the log later is not exposed by default. Registration hangs off the
  Abilities API's own init actions and checks for each function, so
  `Requires at least` stays at 6.2.
- The smoke test also runs at `Tested up to`: WordPress 7.1.2 on PHP 8.4,
  alongside the 6.2 floor, with a step checking each against the claim it
  represents. Its abilities stage asserts both sides of the 6.9 line: below it
  nothing registers and nothing fails; above it both abilities register,
  refuse visitors, pass core's output-schema validation and carry no personal
  data. Verified to fail when an entry drifts from its declared shape. The
  admin stage now sets up the admin request itself instead of using WP-CLI's
  `--context=admin`, whose bootstrap raises warnings in core's
  `wp-admin/includes/menu.php` on WordPress 7.x with no plugin active.
- CI tests the declared minimum (#62). `Requires at least: 6.2` was never
  exercised: PHPUnit runs against stubs, and Plugin Check needs WordPress 6.3.
  A new job installs WordPress 6.2.13 on PHP 8.2 and runs
  `tests/smoke/run.sh` against the built package: an upgrade from 1.5.1 by
  replacing its files with no reactivation and no `admin_init` (the path the
  1.6.0 schema fix repaired), uninstall, fresh activation, rendering the admin
  screens, the guard pipeline including monitor mode, every integration with
  its host plugin absent, and a second uninstall. It fails on any error the
  plugin writes to the debug log, and on WordPress's "called incorrectly" and
  "deprecated since" notices; PHP deprecations raised inside core are reported
  and excused, since 6.2's PHP 8.2 support was beta. Verified to fail with the
  1.6.0 fix reverted, and on a warning, deprecation or `_doing_it_wrong()`
  raised from plugin code. A step fails the job if `WP_VERSION` stops matching
  the header's `Requires at least`.

### Changed
- WP Job Manager job submissions start with a link limit of 10 instead of the
  comment-sized 3 (#45). An ordinary listing linking to an about page, a
  benefits page, a team page and where to apply has four and was rejected. A
  site that has changed the global link limit keeps its own value for job
  listings too.

### Fixed
- The settings page banner counted submissions monitor mode let through as
  blocked: "N submissions blocked" counted every log row. It now counts
  blocked rows only. Since 1.6.0.
- The translation template regenerated for #9 listed every source reference
  twice, once under `build/`: it was generated while a packaged copy of the
  plugin sat there, and `make-pot` does not skip it. The strings were right, so
  `bin/check-pot.sh`, which compares only strings, passed it. Never released.
  The template is regenerated, `check-pot.sh` now excludes `build/` and fails
  on a template that references it, and the documented command in
  CONTRIBUTING.md passes `--exclude=build`.
- `bin/screenshots.mjs` did not leave the site as it found it. It recorded each
  fixture's previous value just before writing it, so an option created by
  another fixture's hook — setting a monitor mode starts its clock — was
  recorded as the value to restore and left behind. And the Spam Logs shot
  cached the 7-day summary with the seeded rows in it, so for 15 minutes the
  site reported blocks that never happened. Previous values are now all read
  before any is written, removing the seeded rows clears the cache, and the
  script fingerprints the plugin's options, transients and log row count
  before the run and fails if they differ afterwards. Dev tooling only.

## [1.6.0] - 2026-09-28

### Added
- Monitor mode (#48): evaluate every guard and log what would be blocked, but
  block nothing. Set site-wide on the General tab, and overridable per form on
  the Per-form tab (inherit / enforce / monitor) in either direction, so one
  form can be trialled while the rest stay enforced. Every threshold change was
  previously tried in production; both false positives fixed in 1.5.0 were found
  only by stress-testing before release.
- Log rows record an `outcome` — `blocked` or `monitored` — through a schema
  migration (1.2 -> 1.3). Rows written before the upgrade read as `blocked`,
  which is what they were. The log viewer labels monitored rows "Would have
  blocked" and can filter by outcome, and the 7-day summary counts them
  separately so the headline figure never claims protection that was not
  applied.
- An admin notice on every screen while site-wide monitor mode is on, and a
  list of monitored forms on the plugin's own screens. Monitor mode blocks
  nothing by design, which makes forgetting it switched on the worst failure
  this plugin has.

- Account registration protection (#49), off by default, covering WordPress
  core (`registration_errors`), WooCommerce's My Account form
  (`woocommerce_process_registration_errors`) and BuddyPress signup
  (`bp_core_validate_user_signup`), each with its own context for per-form
  thresholds and monitoring. The username is screened as content, alongside
  the email address.

  WooCommerce is hooked through `woocommerce_process_registration_errors`, not
  `woocommerce_registration_errors`. The latter fires inside
  `wc_create_new_customer()`, which is also used for account creation at
  checkout, after purchase, for back-in-stock signups, and by the customer data
  store behind the REST API, admin and imports — hooking it would have put spam
  guards in front of paying customers and administrators.

  BuddyPress refusals are added under `user_name`. Its signup screen copies only
  the `user_name` and `user_email` keys and completes the signup when that copy
  is empty, so a refusal under any other key would be ignored and the account
  created anyway.

  A signup the host form is already refusing is not screened, so the duplicate
  cache and the log never record a registration that was never accepted. These
  contexts fail open when the hidden fields are absent, since the BuddyPress
  REST endpoint and custom forms calling `register_new_user()` never render them.

- Trusted-proxy diagnostics (#50). 1.5.1 documented that "Trust proxy headers"
  is only safe when the server accepts traffic solely through the proxy; this
  checks it. The Allowlist tab shows what the server sees for the current
  request — connecting address, forwarded header, and the address in use —
  with a verdict, and a Site Health test reports the same. On with no
  forwarded header is critical when an allowlist is in use, since a visitor
  can then supply an allowlisted address, and recommended otherwise. More
  forwarded entries than configured hops points at the hop-count filter.
  Diagnostics only; address resolution is unchanged, and now reads the hop
  count through `Request::trusted_proxy_hops()`, shared with the diagnostics
  so they always report on the address actually in use.

### Changed
- Keyword matching treats underscore as a word separator. It counted as part of
  a word, so any underscore-joined name escaped a blocked keyword:
  "casino_bonus_77" and "promo_casino@example.com" never matched "casino".
  Usernames and email addresses use it as they use hyphens and dots, and the
  email is screened in every form. Letters and digits still join words, so
  "casinobonus77" still does not match — the Scunthorpe protection is intact.
- `simple_spam_shield_blocked` does not fire for a submission let through by
  monitor mode. It is documented as firing on a block, and a listener acting on
  it would otherwise act on accepted traffic. `Guard_Runner::is_monitoring()`
  is public for code that needs to know.

### Fixed
- Log-table upgrades ran only on `admin_init`. An update never fires the
  activation hook, and an automatic update runs from WP-Cron, where
  `admin_init` does not fire either — so after an automatic update that
  changed the schema, every log insert failed with "Unknown column" until
  someone opened wp-admin. Submissions were still blocked; their log rows were
  lost. The schema check now runs on `plugins_loaded` for every request, which
  once the table is current is one cached option read. The gap has existed
  since the first migration, in 1.3.0; 1.6.0's `outcome` column would have hit
  it on every auto-updated site.

## [1.5.1] - 2026-09-28

### Fixed
- **Client IP with the trusted-proxy option enabled.** `Request::ip()` read the
  leftmost `X-Forwarded-For` entry. Proxies append to that header rather than
  replace it, so the leftmost entry is client-supplied; the address the site's
  own proxy recorded is at the right. It now reads the proxy-appended entry and
  nothing to its left, which affects the allowlist, rate limit and duplicate
  detection. New `simple_spam_shield_trusted_proxy_hops` filter for sites
  behind more than one proxy. The previous test asserted the leftmost entry
  was correct. The settings text and FAQ now state the option's actual
  precondition: the server accepting traffic only from the proxy.
- **Keyword matching outside Latin script.** Single words were matched with
  `\b` and no `u` flag, and lowercased with `strtolower()`, which folds ASCII
  only in PHP 8. A Cyrillic, Greek or CJK single-word keyword therefore never
  matched, and non-Latin case-folding never worked. Now uses `mb_strtolower()`
  after `mb_scrub()`, Unicode-aware letter boundaries, and substring matching
  for scripts written without spaces between words. Also corrects a latent
  false positive: the old `\b` matched "café" inside "cafés".
- **"Clear all logs" redirect.** The handler ran in the menu page's render
  callback, after `admin-header.php` had printed. It worked only where the page
  happened to be fully buffered; on a typical host the redirect failed with
  "headers already sent" and `exit` left a truncated page. Now runs on
  `load-{$page_hook}`, before any output.
- **Duplicate fingerprint.** Fields were concatenated before hashing, so text
  crossing a field boundary produced the same key for different submissions.
  Each field is now length-prefixed.

## [1.5.0] - 2026-09-15

### Fixed
- The link limit counted an autolinked URL twice. Rich-text editors produce
  `<a href="https://x">https://x</a>` constantly — one link a reader sees, two
  matches — so a WP Job Manager description carrying four links, one of them
  autolinked, counted five and was rejected at the default limit of three. It
  now counts distinct addresses, ignoring trailing sentence punctuation. The
  trade is that a submission repeating one address many times counts as one
  link, which is the honest reading of "how many links is this" and is squarely
  what the keyword and duplicate guards are for.

### Added
- BuddyPress private messages integration, **off by default**. BuddyPress
  applies WordPress's disallowed-keys and moderation lists to the activity
  stream but applies nothing at all to private messages, leaving message spam
  unaddressed. The guards that fit authenticated messaging are the rate limit
  and duplicate detection, keyed on the sender; moderators are never throttled.
- Message bodies are never persisted to the spam log. A block records the
  sender, the time, and which guard objected — enough to act on — without
  accumulating private correspondence in a table the administrator browses. The
  guards still read the real message; only what is stored changes.
- New `simple_spam_shield_log_content` filter, which is what makes that
  possible. Return an empty string to record a block without its content, for
  any surface where what was submitted should not be retained.
- Contact Form 7 integration: every form is protected when that plugin is
  active, with a **Contact Form 7 forms** toggle under Protection targets. A
  blocked submission is marked as spam through Contact Form 7's purpose-built
  `wpcf7_spam` filter rather than as a field validation error — a validation
  error tells the sender which field to change, which is precisely what a
  spammer wants to learn. The reason is recorded in Contact Form 7's own spam
  log alongside the plugin name.
- Because Contact Form 7 field names are author-defined, the mapping reads the
  form's tag *types* instead of matching on names: textarea and text values are
  screened as content, the email field supplies the sender's address, and `url`
  fields are excluded so a form asking for the visitor's website cannot trip the
  link limit — as is a text field holding nothing but a URL, since many forms
  ask for a website with `[text]` rather than `[url]`. URLs appearing among
  prose still count. Text fields are included deliberately — the default template's
  subject is a plain text field, and subject lines are a common spam vector.
- WP Job Manager integration: the frontend job submission form is protected when
  that plugin is active, with a **WP Job Manager job submissions** toggle under
  Protection targets. It hooks the same extension points WP Job Manager uses for
  its own reCAPTCHA — `submit_job_form_end` to render the hidden fields, and
  both `submit_job_form_validate_fields` and
  `submit_draft_job_form_validate_fields` for the verdict. Registering both
  matters: the draft-save path deliberately skips `validate_fields()`, so
  hooking only the first would leave "save as draft" unprotected.
- The submission form registers a `job_submission` context, so its thresholds
  can be tuned on the Per-form tab independently of the rest of the site. Job
  listings run long and carry more links than a comment, and a time gate suited
  to a comment box is far too lenient for a form that takes minutes to fill.
  Only the title and description are inspected as content — the company website,
  video and Twitter fields are structured values a legitimate listing always
  fills, and counting them as content links would reject ordinary submissions.

## [1.4.0] - 2026-08-31

### Security
- The honeypot field name is now derived per site from the signing secret
  (`ossg_<12 hex>`) instead of being `simple_spam_shield_website_url` on every
  install. A fixed name made the highest-weight guard a permanent, skip-listable
  target: a bot author who encountered the plugin once could defeat the honeypot
  on every site running it. The name is stable for a site, so cached pages and
  forms already open in a browser keep working.

  The legacy name is still accepted on submission, which matters more than it
  looks: a page cached before this release serves a form carrying the old name,
  and without the fallback that submission would arrive with no honeypot value
  and pass rather than block — failing open, silently, for as long as the cache
  lives. The reader takes the first *non-empty* value of the two, so an empty
  new field cannot mask a bot that filled the old one.

  Only the rendered name changed. The `$fields` key accepted by
  `simple_spam_shield_check()` remains `simple_spam_shield_website_url`, so no
  integration needs updating.

### Added
- Per-form threshold overrides. Every guard threshold was global — one link
  limit, one time gate, one rate limit — applied identically to comments,
  WooCommerce reviews, Jetpack forms and anything integrated through the API, so
  the only way to resolve a conflict between two forms was to loosen the setting
  for both. A new **Per-form** settings tab overrides any of six thresholds per
  context: minimum submit time, maximum links, duplicate window, rate-limit
  maximum, rate-limit window, and behavioral threshold. A blank field inherits,
  so one threshold can be changed without restating the rest.
- `simple_spam_shield_contexts` filter, so a plugin protecting its own form
  through `simple_spam_shield_check()` can register that form and have it appear
  on the Per-form tab. Registration affects configurability only — an
  unregistered form is still protected, using the global thresholds.
- `simple_spam_shield_duplicate_window_seconds` and
  `simple_spam_shield_rate_limit_window_seconds` settings on the Guards tab.
  Both windows were fixed at 60 seconds in `config/guards.json` with no UI, so
  the only way to move them was editing a file inside the plugin that an update
  overwrites. A rate limit of "20 per hour" is now expressible, and a busy
  comment thread can take a shorter duplicate window rather than disabling the
  guard. Defaults are unchanged at 60 seconds, and the JSON value remains the
  fallback when the option is unset.

### Changed
- The rate-limit maximum is labelled "max submissions" with the window stated
  separately. "per minute" was baked into the label while the window was fixed.
- Number settings are clamped to their own min/max when saved. They were
  sanitised with `absint()`, which ignores the field's range entirely and
  returns the *absolute* value, so -5 was stored as 5 rather than the floor.

### Fixed
- A window of 0 can no longer produce a permanent block. `set_transient()`
  treats 0 as "no expiration" (`wp-includes/option.php`), so a zero window
  would have made a duplicate block last forever and a throttled sender
  throttled forever. Both guards now floor the window at 1 second when reading
  it, which covers a value written by anything other than the settings form —
  the save-time clamp alone would not.

## [1.3.0] - 2026-08-24

### Added
- Other plugins can register their own guard through the new
  `simple_spam_shield_guards` filter. A registered guard participates fully:
  sorted by weight, short-circuiting on failure, recorded in the log, and given
  its own on/off toggle on the Guards settings tab, because the pipeline and the
  settings screen now read the same filtered definitions. The filter can also
  adjust or remove a built-in guard. A class that does not implement
  `Guard_Interface`, or a filter that returns something other than an array, is
  refused and the built-in guards are kept rather than leaving the site
  unprotected.
- New `simple_spam_shield_blocked` action, fired once a submission has been
  blocked and logged, carrying the deciding guard, the context, every guard that
  matched, and the normalized submission data.
- The spam log now records **every** guard that matched a blocked submission,
  not just the first one to fire. The guard that decided the outcome is still
  shown on its own line in the log viewer, with any additional matches listed
  beneath it, so the guard filter and the 7-day summary are unchanged.
- `Guard_Interface` splits evaluation from recording. `check( $data, $context )`
  evaluates and is called whatever the outcome, so the log can record every
  guard that matched; the runner keeps its short-circuit for the *verdict*, so
  the highest-weight failure still decides what the visitor sees. The new
  `commit( $data, $context )` runs on every enabled guard only once no guard has
  objected, and is where state describing an accepted submission belongs.
  `Abstract_Guard::commit()` is an empty default, so guards holding no state are
  unaffected.

### Changed
- `Duplicate` now records on commit instead of during its check, fixing a bug
  where a submission rejected by any lower-weight guard was still entered in the
  duplicate cache. A visitor who fixed whatever tripped them and resubmitted was
  then refused a second time as a duplicate of their own blocked attempt, naming
  the wrong reason. Only `Honeypot` outranks `Duplicate`, so this affected
  rejections from six of the eight guards.
- `Rate_Limit` now counts every attempt, including rejected ones — the opposite
  correction, for the opposite reason. It sits below `Honeypot`, so it was
  previously never counting the traffic it exists to throttle: a bot could flood
  a form indefinitely without consuming any budget, while a legitimate visitor
  who tripped a guard once did consume it. The limiter was effectively
  throttling only real users.

  Both of these are bugs in released code, not regressions introduced during
  this cycle. In 1.2.1 the runner returned on the first failure, so `Rate_Limit`
  never ran once a higher-weight guard had blocked, and `Duplicate` recorded
  unconditionally inside its check. Sites running 1.2.0 or 1.2.1 with either
  guard enabled are affected.
- Database schema 1.1 -> 1.2 adds a `guards_matched` column, applied by
  `dbDelta` on upgrade. Existing rows are preserved and simply carry an empty
  value.

## [1.2.1] - 2026-08-21

### Fixed
- Allowlist CIDR matching ignored IPv6 entirely. `ip_in_cidr()` used
  `ip2long()` and 32-bit arithmetic, so a range like `2001:db8::/32` silently
  never matched — no warning, no log entry, no effect — in the very control
  that exists to rescue legitimate visitors from false positives. It now
  compares the packed binary forms from `inet_pton()`, handling both address
  families through one path, and rejects mismatched families and malformed
  prefixes rather than over-matching. The allowlist previously had no test
  coverage at all; it now has 11 cases exercised through the public path.
- The uninstall routine removed duplicate-detection transients but not the
  rate-limit transients added in 1.2.0, leaving rows in `wp_options` after
  deletion. It now matches on the shared prefix, so families added later are
  covered too. The `LIKE` patterns also now escape `_`, which is a
  single-character wildcard in SQL and made the old patterns looser than they
  appeared.
- The honeypot guard read its field name from `config/guards.json`, but the
  rendered markup, the front-end script and all eight integration reads
  hardcoded it. Changing the configured value made the guard look for a field
  nothing produced, silently disabling the highest-weight guard. The name is
  now a constant; see #23 for wiring it through properly, which would allow a
  per-site randomised name.

## [1.2.0] - 2026-08-21

### Added
- Rate-limit guard that throttles repeated submissions from the same sender
  (logged-in user, or IP when anonymous) within a short window. Off by default;
  suited to authenticated flows such as private messages.
- Option to also apply WordPress's Disallowed Comment Keys (Settings →
  Discussion) to every protected form via `wp_check_comment_disallowed_list()`,
  extending that one core blocklist beyond comments to reviews, Jetpack forms,
  and public-API integrations.

### Changed
- CI now verifies the translation template still matches the strings in the
  source (`bin/check-pot.sh`). The version check could only see the template's
  version, so a release could previously ship a `.pot` missing newly added
  strings.
- Documented in `CONTRIBUTING.md` why the internal `simple_spam_shield_*`
  prefixes deliberately do not match the `onsite-spam-guard` slug.

### Removed
- The unused `simple_spam_shield_block_log` option from the uninstall cleanup
  list; nothing has written it since logging moved to a custom table.

## [1.1.3] - 2026-08-19

### Changed
- Tested up to WordPress 7.1. No code changes: every core API the plugin
  uses is present and undeprecated in 7.1, `preprocess_comment` and
  `pre_comment_approved` are unchanged, and the test suite, coding
  standards and Plugin Check all pass against it.

## [1.1.2] - 2026-08-03

### Changed
- Renamed to **Onsite Spam Guard** (slug `onsite-spam-guard`) following the
  WordPress.org review: "Simple Spam Shield" was judged too generic and
  overlapping with existing directory entries (`solverguard-spam-shield`,
  `gotechark-advanced-spam-shield-for-contact-form-7`), and "Simple" is
  explicitly called out as a generic word that does not resolve similarity.
  The new name leads with a distinctive term that also states the
  differentiator: everything runs on the site, with no external service.
- The rename is deliberately **minimum-depth**: display name, text domain,
  slug, folder, and artwork change; the `Simple_Spam_Shield\` namespace,
  `SIMPLE_SPAM_SHIELD_*` constants, `simple_spam_shield_*` option keys, the
  log table name, and the public API function names are unchanged. Verified
  with Plugin Check that non-slug-matching prefixes raise no findings, so
  existing installs keep their settings and logs with no migration.

### Security
- The spam-log bulk-delete handler now verifies `current_user_can()` directly
  in addition to the nonce, rather than relying on the page-level capability
  check of its caller.

## [1.1.1] - 2026-07-12

### Fixed
- Jetpack contact form submissions could be flagged as spam on their own
  metadata. Jetpack passes the `jetpack_contact_form_is_spam` filter the array
  from `prepare_for_akismet()`, which carries the visitor's input *alongside*
  site/server metadata — `blog` (home URL), `referrer`, `permalink`,
  `REQUEST_URI`, and every `HTTP_*` header. `normalize()` concatenated every
  string value into the inspected content, so four URLs the visitor never typed
  could exceed a link limit of three, and keywords could match the user-agent
  string. It now allow-lists only the visitor's own input: `comment_content`,
  `comment_author_url`, and each `contact_form_field_*` value.
- The sender's name and email were read from `name`/`email` keys that Jetpack
  never sets; they come from `comment_author` / `comment_author_email`. They
  were therefore always empty, so the keyword guard never searched them and the
  duplicate guard's hash was weaker.

## [1.1.0] - 2026-06-25

### Added
- Settings are grouped into tabs (General, Guards, Allowlist, Logging) to cut
  down on scrolling. Progressive enhancement: without JavaScript every section
  is shown, so nothing becomes unreachable.
- New "Delete all plugin data when this plugin is deleted" setting (on by
  default) so you can keep your settings and logs across a reinstall.

### Fixed
- Uninstall now removes the plugin's table, options, transients, and scheduled
  task on **every site of a multisite network**, rather than only the site the
  plugin was deleted from.

## [1.0.1] - 2026-06-25

### Changed
- `simple_spam_shield_check()` now accepts the hidden honeypot/token/behavioral
  fields explicitly in its `$fields` argument (falling back to `$_POST`), so
  REST/AJAX endpoints with a JSON body — where `$_POST` is empty — can pass
  them from the request.
- The time-gate and signature guards skip (rather than block) when no signed
  token is supplied for a custom context, so a content-only integration is not
  falsely rejected. The built-in comment and review forms still hard-fail on a
  missing token.

## [1.0.0] - 2026-06-24

Initial release.

### Added
- Guard pipeline that runs independent spam checks in weighted order and
  short-circuits on the first block: honeypot, duplicate detection, time
  gate, signature (HMAC-signed token), link limit, keyword block, and
  optional behavioral analysis.
- Integrations for WordPress comments, WooCommerce product reviews, and
  Jetpack contact form blocks, each normalizing its data into a shared
  shape consumed by the guard pipeline.
- Server-signed form token driving both the time gate (tamper-proof issue
  time) and the signature guard (proof the form came from this site).
  Because the HMAC does not expire, protection stays valid under full-page
  caching without producing false positives.
- Allowlist supporting exact IPs, CIDR ranges, email addresses, and email
  domains, with an optional trusted-proxy mode for IP detection (off by
  default; direct connection IP is used otherwise).
- Blocked comments and reviews routed to the spam queue by default
  (recoverable), with an option to reject them outright with an error.
- Database-backed logging with a paginated admin viewer: filter by guard
  and context, a user-agent column, and a cached 7-day "blocked / most
  active guard" summary.
- Configurable log retention with a daily auto-purge (default 30 days;
  0 keeps entries indefinitely).
- Suggested privacy-policy content describing what is logged, and a clean
  uninstall routine that removes the table, options, scheduled task, and
  transients.
- Public integration API (`includes/api.php`) so other plugins can protect
  their own forms: `simple_spam_shield_check()`,
  `simple_spam_shield_protect_selector()`, and `simple_spam_shield_field_markup()`.

[Unreleased]: https://github.com/jwincek/onsite-spam-guard/compare/v1.9.0...HEAD
[1.9.0]: https://github.com/jwincek/onsite-spam-guard/compare/v1.8.0...v1.9.0
[1.8.0]: https://github.com/jwincek/onsite-spam-guard/compare/v1.7.4...v1.8.0
[1.7.4]: https://github.com/jwincek/onsite-spam-guard/compare/v1.7.3...v1.7.4
[1.7.3]: https://github.com/jwincek/onsite-spam-guard/compare/v1.7.2...v1.7.3
[1.7.2]: https://github.com/jwincek/onsite-spam-guard/compare/v1.7.1...v1.7.2
[1.7.1]: https://github.com/jwincek/onsite-spam-guard/compare/v1.7.0...v1.7.1
[1.7.0]: https://github.com/jwincek/onsite-spam-guard/compare/v1.6.0...v1.7.0
[1.6.0]: https://github.com/jwincek/onsite-spam-guard/compare/v1.5.1...v1.6.0
[1.5.1]: https://github.com/jwincek/onsite-spam-guard/compare/v1.5.0...v1.5.1
[1.5.0]: https://github.com/jwincek/onsite-spam-guard/compare/v1.4.0...v1.5.0
[1.4.0]: https://github.com/jwincek/onsite-spam-guard/compare/v1.3.0...v1.4.0
[1.3.0]: https://github.com/jwincek/onsite-spam-guard/compare/v1.2.1...v1.3.0
[1.2.1]: https://github.com/jwincek/onsite-spam-guard/compare/v1.2.0...v1.2.1
[1.2.0]: https://github.com/jwincek/onsite-spam-guard/compare/v1.1.3...v1.2.0
[1.1.3]: https://github.com/jwincek/onsite-spam-guard/compare/v1.1.2...v1.1.3
[1.1.2]: https://github.com/jwincek/onsite-spam-guard/compare/v1.1.1...v1.1.2
[1.1.1]: https://github.com/jwincek/onsite-spam-guard/compare/v1.1.0...v1.1.1
[1.1.0]: https://github.com/jwincek/onsite-spam-guard/compare/v1.0.1...v1.1.0
[1.0.1]: https://github.com/jwincek/onsite-spam-guard/compare/v1.0.0...v1.0.1
[1.0.0]: https://github.com/jwincek/onsite-spam-guard/releases/tag/v1.0.0
