# Onsite Spam Guard

Config-driven spam prevention for WordPress comments, Contact Form 7, WPForms, Fluent Forms, WooCommerce product reviews, Jetpack contact forms and WP Job Manager submissions, with optional protection for account registration and BuddyPress private messages — no external services, no API keys, no CAPTCHA.

## Architecture

This plugin follows a **config-driven, layered architecture**, pioneered by [ShelterKit Pets](https://github.com/jwincek/shelterkit-pets), adapted for spam prevention and extended:

```
config/                  → JSON definitions (guard rules, default settings)
includes/core/           → Infrastructure (Config loader, Guard Runner, Database Manager, Decisions, Assets, Admin, At a Glance)
includes/guards/         → Individual spam checks
includes/integrations/   → Thin hooks into the forms it protects, and the Abilities API
admin/                   → WP_List_Table for the spam logs admin page
assets/css/              → Honeypot field styling
assets/js/               → Front-end guard injection + behavioral signals
uninstall.php            → Clean deletion of all plugin data
```

**Guards** are thin, testable operations with clear inputs/outputs. Each guard implements `Guard_Interface` and is registered from `config/guards.json`. The `Guard_Runner` loads them, sorts by weight, and runs them as a pipeline. Every enabled guard is evaluated, so the log records all that matched; the highest-weight failure is the verdict and blocks the submission.

**Integrations** are thin consumers that hook into the lifecycle events of the forms they protect, normalize the incoming data into a common format, and delegate all spam-checking to the shared guard pipeline.

## Requirements

- WordPress 6.2+
- PHP 8.2+
- Optional: WooCommerce (for review and account-registration protection)
- Optional: Jetpack (for contact form protection)
- Optional: Contact Form 7, WPForms, WP Job Manager, BuddyPress (for their forms and messages)
- Optional: Fluent Forms, which itself requires WordPress 6.5+ (for its forms)
- Optional: WordPress 6.9+ (for the read-only abilities)

## Installation

1. Download or clone into `wp-content/plugins/onsite-spam-guard/`.
2. Activate in **Plugins → Installed Plugins**.
3. Configure at **Spam Guard → Settings**.
4. View blocked submissions at **Spam Guard → Spam Logs**.

## Spam Guards

| Guard | Weight | Default | Description |
|---|---|---|---|
| **Honeypot** | 100 | On | Hidden field that bots fill in but humans never see. The field name is derived from the site's signing secret, so it differs per install rather than being a fixed target a bot author can skip-list once |
| **Duplicate detection** | 95 | On | Rejects identical submissions within a configurable window (default 60 seconds) using transient-based hashing |
| **Time gate** | 90 | On | Rejects submissions completed faster than a human could type (configurable, default 3s), using a server-signed issue time |
| **Rate limit** | 85 | Off | Throttles repeated submissions from the same sender within a rolling window; keyed on the logged-in user ID when present, the connection IP otherwise — for IPv6, the address's /64 network, since one subscriber can use any address in it |
| **Signature** | 80 | On | Requires a valid server-signed token (HMAC) proving the form was served by this site; does not expire, so it is cache-safe |
| **Link limit** | 70 | On | Flags submissions containing too many distinct URLs (configurable, default 3; a form can bring its own, such as 10 for WP Job Manager listings) |
| **Keyword block** | 60 | On | Rejects submissions matching blocked keywords or phrases |
| **Behavioral analysis** | 55 | Off | Scores mouse movements, clicks, and time-on-page to detect bot-like interaction patterns |
| **Link in a name** | 65 | On | Rejects a name field holding a link or markup: a scheme, a bare `www.` host, an `<a>` tag or BBCode `[url]`. No person's name does |
| **Sender at the site's own domain** | 50 | Log only | Flags an anonymous submission from an email address at the site's own domain (`www.` ignored), which outreach uses to look internal. Logged-in users are exempt; an owner testing while logged out belongs on the allowlist |
| **Placeholder phone number** | 45 | Log only | Flags a North American number nobody has: the 555 exchange, a repeated block of digits (one digit throughout, `2102102101`, `1212121234`, `4567845678`), or a run in sequence either way. Reads the integration's `phone` field when it passes one, the content otherwise; a number after another country's code is skipped |
| **Site's own address in the message** | 40 | Log only | Flags a message naming the site's own domain as a whole word ("I just visited example.com"). A link to a page on the site, an email address at the domain and longer hosts containing it are not counted |

Every enabled guard evaluates every submission, in descending weight order. The highest-weight objection is the verdict, and every guard that objected is logged. All can be toggled individually from the admin settings page, and their thresholds overridden per form. Definitions (weights, defaults, thresholds) live in `config/guards.json`.

### Log only

Any guard can be set to **Log only** on the Guards tab, a second checkbox next
to its on/off toggle. A guard on trial is evaluated and recorded but never
blocks: the other guards keep working, so a new check can be tried against
real traffic without monitoring the whole form. The last three guards above
ship in this state (`log_only_by_default` in their definitions); the option is
`simple_spam_shield_<slug>_log_only`, and it applies only while the guard is
enabled.

When only guards on trial object, the submission is accepted and committed
like a clean one, and logged with `outcome = 'log_only'`, every objecting
trial guard in `guards_matched` and the reason of the highest-weight one. When
a working guard also objects, the row is the ordinary blocked or monitored
one and lists the working guards only — enforcing the trial guard would have
changed nothing for that submission. `simple_spam_shield_blocked` does not
fire for a log-only pass.

Either way `Guard_Runner::last_result()` lists the trial guards that objected
in `log_only`, and a Jetpack response's stored guards include them, so the
owner's spam / not-spam decisions count for them too. The Guards tab shows,
under each guard on trial, how many logged submissions only trial guards
objected to (`Database_Manager::log_only_by_guard()`) with a link to them, and
how many of the Jetpack responses it flagged the owner marked spam and not
spam: the evidence for switching it to blocking. `Guard_Runner::is_log_only()`
says whether a guard is on trial.

## How It Works

### Front-end fields

Every protected form carries three hidden fields: a honeypot, an HMAC-signed `<issued_at>.<signature>` token minted server-side (`includes/core/class-token.php`), and a behavioral-data field. The time gate reads the token's signed issue time and the signature guard verifies it.

**The fields are rendered on the server**, inside the form's HTML, wherever the form's own plugin offers a hook: comment forms and WooCommerce review forms (classic and block) through `comment_form`, Jetpack forms through `jetpack_contact_form_html`, Contact Form 7, WPForms through `wpforms_display_submit_before`, Fluent Forms through `fluentform/form_element_start`, the WP Job Manager submission form, and the registration forms. Because the honeypot is in the HTML, a bot that fills every field trips it whether or not it runs JavaScript. And the forms keep their protection under a strict Content Security Policy, which blocks the inline script WordPress prints for `guard.js`'s settings.

`guard.js` then finds the forms — by the honeypot, or by CSS selectors registered through the `simple_spam_shield_form_selectors` filter — and adds what can only come from the browser: behavioral data (mouse movement count, click count, time on page), serialized into the hidden field at submit time. For a form with no server-side hook, such as one another plugin registers only by selector, it also adds the fields themselves; that path needs JavaScript and the inline settings. A `MutationObserver` (debounced) catches forms loaded later, such as AJAX-loaded WooCommerce reviews.

Before 1.7.3, comment and review forms got their fields only from `guard.js`. Under a strict Content Security Policy the script found no settings and added nothing, and a comment without a token is refused, so every genuine comment was refused.

### Server-side pipeline

When a form is submitted, the relevant integration class normalizes the data and passes it to `Guard_Runner::run()`. The runner checks the allowlist first — if the submitter's IP or email matches, all guards are bypassed. Otherwise every enabled guard evaluates the submission, in weight order, and the highest-weight objection is the verdict; the log records every guard that objected, not only the first. Only when no guard objects does the runner call each guard's `commit()`, so a state-holding guard (duplicate detection) never records a submission that was refused.

Under monitor mode — site-wide, or for one form — a submission that would have been refused is logged with `outcome = 'monitored'` and accepted instead (see [Monitor mode](#monitor-mode)).

### Comments and WooCommerce reviews

A WooCommerce product review is a comment, so both go through one check on
`preprocess_comment`, registered by whichever of the two integrations is on
(WordPress runs a callback once, however often it is added). The check decides
which form it is looking at from the commented post: a comment on a `product`,
once WooCommerce has loaded, is a review, checked and logged as `woo_review`
under **WooCommerce product reviews**; anything else is a comment, under
**WordPress comments**. Each setting covers only its own form, and the Per-form
tab's review settings, monitor mode included, apply to reviews.

It goes by the post type, not `comment_type`, because WooCommerce sets
`comment_type` to `review` at priority 1 of the same filter, after this check
has run at priority 0. Before 1.9.0 every review was checked as a comment,
under the comment settings, and with comment protection off reviews were not
checked at all.

Updating from an earlier version keeps what reviews had. On a site that
protected comments, `Lifecycle::seed_defaults()` switches **WooCommerce
product reviews** on if it was off and copies each comment override (monitor
mode and the thresholds in `Contexts::THRESHOLDS`) that reviews lack to
`<option>__woo_review`; a review override already set is kept. It runs once,
for a site last set up before 1.9.0 (no `simple_spam_shield_defaults_seeded`,
or an older version in it), and before any default is added, so a fresh
install is left alone.

### Jetpack forms

Jetpack runs its own submission pipeline. Current Jetpack submits the form by
AJAX to `admin-ajax.php?action=grunion-contact-form`, sending every input in
the form (`new FormData( form )`), and asks other plugins whether the
submission is spam through the `jetpack_contact_form_is_spam` filter. The
integration hooks two filters:

- **`jetpack_contact_form_html`** renders the honeypot and signed token into
  the form, right after its opening tag, as the Contact Form 7, WP Job Manager
  and registration integrations do. Because the honeypot is in the HTML, a bot
  that fills every field trips it with or without JavaScript, and `guard.js`
  finds the form by that field and adds behavioral tracking.
- **`jetpack_contact_form_is_spam`** runs the guard pipeline in the
  `jetpack_form` context. Returning `true` lets Jetpack handle the rejection
  through its own UX: it stores the message as spam.

Only the visitor's own input is inspected: `comment_content`,
`comment_author_url` and the `contact_form_field_*` values. Jetpack's
Akismet-shaped array also carries the site's URLs, the referrer and request
headers, and inspecting those flagged legitimate submissions (fixed in 1.1.1).

Until 1.7.2 the fields were added only by `guard.js`, matching Jetpack's
markup by class. Current Jetpack wraps the form in
`.jetpack-contact-form-container`, which no selector matched, so on a live site
no field reached the form and only the content guards ran: bots got through on
their first submission and were caught only on a repeat. The selectors now
include `form.jetpack-contact-form__form` as well, for any path that skips the
filter.

**Your decisions in Jetpack's Responses screen.** Each spam or not-spam
decision there is a judgement on the plugin's verdict, so the integration
records both (`Core\Decisions`):

- **The verdict, when Jetpack saves the response.** `check_form()` keeps
  `Guard_Runner::last_result()`, and on `grunion_after_feedback_post_inserted`
  it is stored on the `feedback` post: `_simple_spam_shield_verdict` (blocked,
  monitored, passed or allowlisted) and `_simple_spam_shield_guards` (the
  guards that objected). A form preview's test submission skips the spam
  filter, a submission another filter already flagged was never checked, and
  with protection off there is no verdict, so none of those stores anything.
- **The decision, when the response moves.** On `transition_post_status`,
  spam → publish records `not_spam` and publish → spam records `spam`, in
  `_simple_spam_shield_decision`. Every way the Responses screen changes a
  status, single or bulk, and Jetpack's own `jetpack-forms/update-response`
  and `bulk-update-responses` abilities, goes through the REST route for the
  response, which updates the post. Jetpack's initial save starts from `new`,
  and moves to or from the trash, are not decisions. Jetpack's own
  `contact_form_akismet` action is not a substitute: it fires `spam` only for
  bulk actions.

Totals are kept in `simple_spam_shield_decisions` (not autoloaded), keyed by
context, verdict and decision, and by guard. The latest decision on a
response is the one counted: changing your mind moves it from one count to
the other. Responses saved before 1.8.0 carry no verdict and are ignored. The
Spam Logs screen prints the totals under the 7-day summary.

### BuddyPress private messages

Off by default. BuddyPress has no pre-save hook that can return an error, but
`messages_message_before_save` passes the message **by reference**, and
`BP_Messages_Message::send()` bails on empty recipients on the line immediately
after — before any row is written. Clearing them is therefore a clean abort, and
`messages_new_message()` turns it into BuddyPress's generic "Message was not
sent. Please try again." That vagueness is the right behaviour here: it names
nothing a spammer can work around.

Hooking the model rather than the transport means one hook covers every send
path — the REST endpoint, both AJAX template packs, the compose and view
screens, and WP-CLI — and nothing writes to the messages table except `send()`
itself.

**Message bodies are never logged.** The integration registers a
`simple_spam_shield_log_content` filter returning an empty string for its own
context, so a block records the sender, the time and the deciding guard while
the message itself is never persisted. The guards read the real content to
decide; only what is stored changes. The filter is public, for any integration
protecting content that should not be retained:

```php
add_filter( 'simple_spam_shield_log_content', function ( $content, $context ) {
    return 'my_private_form' === $context ? '' : $content;
}, 10, 2 );
```

Moderators are exempt: throttling someone who sends legitimate bulk
correspondence, and locking them out of their own inbox, is worse than the spam.

### Contact Form 7

Every form is protected when Contact Form 7 is active. The verdict goes through
`wpcf7_spam`, Contact Form 7's purpose-built spam hook, rather than
`wpcf7_validate`: a validation error is keyed to a field and tells the sender
what to change, which is what a spammer wants to know. Marking the submission as
spam surfaces the form's own spam message and records the reason via
`add_spam_log()`, so it appears next to Contact Form 7's own entries.

Hidden fields are appended through `wpcf7_form_elements` — the filter Contact
Form 7's own Turnstile module uses. Not `wpcf7_form_hidden_fields`, which
renders every value as `type="hidden"`; the honeypot has to be a text input a
bot will fill.

**Field names are author-defined, so nothing matches on them.** The mapping
reads the form's tag types via `scan_form_tags()`:

| Guard input | Tag basetypes |
| --- | --- |
| `content` | `textarea` + `text` |
| `author` | first `text` |
| `email` | first `email` |
| `phone` | every `tel`, one per line — read by the placeholder-phone guard, not screened as content |

`text` is included in content on purpose: the default template's `your-subject`
is a plain text field, and a subject line is a real spam vector. `url` and `tel`
fields are excluded — a form asking for the sender's website receives a URL from
every legitimate submission, and counting it would push ordinary messages past
the link limit.

That exclusion is by *value* as well as by type. Plenty of forms ask for a
website with `[text your-website]` rather than `[url ...]`, and a text field
holding nothing but a URL is structurally a URL however it was declared, so it
is left out of the content too. The exclusion is deliberately narrow: URLs
appearing *among* prose still count, which is what link-stuffing looks like.

### WPForms

Every WPForms form is protected when WPForms is active, Lite or paid, and the
form type registers a `wpforms` context for per-form thresholds. WPForms Lite
has a honeypot and a minimum submit time of its own. What its free version
lacks are checks on what a submission says and who sends it: its keyword
filter is paid, and its other options are outside services (CAPTCHAs,
Akismet). This adds those, plus the log, monitor mode, Log only and Test a
Submission.

- **Fields:** rendered on `wpforms_display_submit_before`, inside the form,
  just before the submit button. They are posted as top-level keys beside
  `wpforms[]`, never inside `wpforms[fields]`: WPForms' own honeypot treats
  any key there that isn't one of the form's fields as its decoy, filled in.
  `.wpforms-form` is also registered as a selector, so `guard.js` finds the
  form either way.
- **Check:** on `wpforms_process_before`, which receives the entry and the
  form. A refusal is written to the processor's form-level error
  (`errors[ $form_id ]['header']`), shown above the form. WPForms reads its
  errors straight after that hook and stops, so a refused submission never
  reaches its token check, CAPTCHA verification or Akismet, and isn't saved
  as an entry, not even in paid WPForms' spam folder; the log has it. It is a
  form-level error rather than a field error for the reason Contact Form 7's
  verdict is a spam flag: a field error tells a spammer what to change.
- **Commit:** WPForms' own checks run after this one, so what the guards
  record is held (`Guard_Runner::run( $data, 'wpforms', true )`) and
  committed on `wpforms_process_complete`, which fires only for a submission
  WPForms accepted and didn't mark as spam. A submission WPForms refused, for
  a missing required field or an expired CAPTCHA, can be sent again without
  being refused as a duplicate.

Field types decide what each value is, never labels:

| Guard input | Field types |
| --- | --- |
| `content` | `text`, `textarea`, `richtext` |
| `author` | first `name` (first, middle and last joined) |
| `email` | first `email` (the primary address when confirmation is on) |
| `phone` | every `phone`, one per line — read by the placeholder-phone guard, not screened as content |

`url` fields are left out, as in Contact Form 7: a form asking for a website
receives a URL from every genuine submission. So is a single-line `text` field
holding nothing but a web address, which is a website field built from a text
field (`Link_Limit::is_bare_url()`, the test Contact Form 7 uses too). Choice
fields (dropdowns, checkboxes, radio buttons) are left out because the sender
didn't write them.

WPForms' stylesheet resets everything inside its forms with
`div.wpforms-container-full *`, which is more specific than the honeypot's
own rule and put back its position, size and overflow. The field stayed
invisible but took up space above the submit button, so the honeypot's
hiding rules are `!important`.

### Fluent Forms

Every Fluent Forms form is protected when Fluent Forms is active, and the form
type registers a `fluent_forms` context for per-form thresholds. Fluent Forms
limits how often one address can submit (five saved entries in 30 seconds), and
offers a honeypot and a token that proves the form was loaded, both off until a
site turns them on. Its content-aware options are outside services (CAPTCHAs,
Akismet, CleanTalk). This adds the plugin's checks, plus the log, monitor mode,
Log only and Test a Submission.

- **Fields:** rendered on `fluentform/form_element_start`, inside the form,
  where Fluent Forms renders its own honeypot and token. Fluent Forms posts the
  whole form as one URL-encoded `data` value, so the fields arrive inside it
  rather than as top-level `$_POST` keys. It also drops every key that isn't
  one of the form's fields from the data it hands to hooks, so the integration
  reads them by parsing `data` itself. `form.frm-fluent-form` is registered as
  a selector, so `guard.js` finds the form either way.
- **Check:** on `fluentform/before_form_validation`, which runs before Fluent
  Forms' own rate limit, CAPTCHA verification, field validation, Akismet and
  CleanTalk. A refusal is thrown as Fluent Forms' own `ValidationException`
  with the form-level `restricted` key its own refusals use, so Fluent Forms
  answers it, shows it below the submit button, and none of those run. The
  refused submission isn't saved as an entry; the log has it. If the exception
  class is ever missing, the same answer is sent with `wp_send_json()`.
- **Commit:** Fluent Forms' own checks run after this one, so what the guards
  record is held (`Guard_Runner::run( $data, 'fluent_forms', true )`). It is
  settled on `fluentform/before_insert_submission` at `PHP_INT_MAX`, after
  Fluent Forms' honeypot and token checks: committed, or discarded when Akismet
  or CleanTalk marked the submission as spam. A submission Fluent Forms
  refused, for a missing required field or an expired CAPTCHA, can be sent
  again without being refused as a duplicate.

Field types decide what each value is, never field names, which are the form
author's to choose:

| Guard input | Field types |
| --- | --- |
| `content` | `input_text`, `textarea`, `rich_text_input` |
| `author` | first `input_name` (its parts joined) |
| `email` | first `input_email` |
| `phone` | every `phone`, one per line — read by the placeholder-phone guard, not screened as content |

Website (`input_url`), password, choice, number, date, address and hidden
fields are left out: the sender didn't write them as a message, and a website
field holds a URL by design. So is a single-line `input_text` field holding
nothing but a web address (`Link_Limit::is_bare_url()`). A password never
reaches the guards or the log.

Fluent Forms requires WordPress 6.5, so the smoke test's Fluent Forms stage
runs on the 7.1 and 7.2 jobs and is skipped on 6.2.

### WP Job Manager

The frontend job submission form is protected when WP Job Manager is active,
through the same extension points WP Job Manager uses for its own reCAPTCHA
(`WP_Job_Manager_Recaptcha::maybe_enable_recaptcha`): `submit_job_form_end`
renders the hidden fields inside the form, and the verdict returns through
`submit_job_form_validate_fields`, which already returns `true|WP_Error` and
displays the error — the contract `Guard_Runner::run()` satisfies unchanged.

`submit_draft_job_form_validate_fields` is hooked as well. The draft-save path
deliberately skips `validate_fields()`, so hooking only the main filter would
leave "save as draft" unprotected.

Only `job_title` and `job_description` are inspected as content.
`company_website`, `company_video`, `company_twitter`, and an `application`
field holding a URL are excluded on purpose: a legitimate listing fills them,
and folding them into the content would inflate the link count with valid data.
An `application` value is passed as the submitter's email only when it really is
an address.

The form registers a `job_submission` context, so a site can raise the link
limit and the minimum submit time for job listings without loosening either
anywhere else.

### Account registration

Off by default. Covers three signup forms, each through a hook verified against
its source:

| Form | Validation | Render |
| --- | --- | --- |
| WordPress core | `registration_errors` | `register_form` |
| WooCommerce My Account | `woocommerce_process_registration_errors` | `woocommerce_register_form` |
| BuddyPress | `bp_core_validate_user_signup` | `bp_before_registration_submit_buttons` |

**Not `woocommerce_registration_errors`.** That fires inside
`wc_create_new_customer()`, which WooCommerce also calls for checkout account
creation, post-purchase account creation, back-in-stock signups, and from the
customer data store behind the REST API, admin and imports.
`woocommerce_process_registration_errors` fires only for the My Account form,
after WooCommerce has verified its own nonce.

**BuddyPress refusals go under `user_name`.** Its signup screen copies only the
`user_name` and `user_email` keys into its own error list and completes the
signup when that list is empty; an error under any other key is neither shown
nor enforced. The REST signup endpoint checks every message, so `user_name`
works for both. `bp_before_registration_submit_buttons` fires inside the form in
both the Legacy and Nouveau template packs.

Hooked at priority 99, and a signup the form is already refusing is left alone,
so nothing is recorded for a registration that was never accepted. The contexts
fail open when the hidden fields are absent — the BuddyPress REST endpoint and
custom forms calling `register_new_user()` never render them.

### Proxy diagnostics

"Trust proxy headers" is safe only when the server accepts traffic solely
through the proxy — a request that reaches it directly can carry any
`X-Forwarded-For` it likes. `Core\Proxy_Diagnostics` checks the current request
against the setting and reports in two places: a **What this server sees**
panel beneath the setting on the Allowlist tab, and a Site Health test.

| Setting | Forwarded header | Verdict |
| --- | --- | --- |
| off | absent | good — reached directly |
| off | present | **critical** with the rate limit on and blocking, recommended otherwise — a proxy is in front but unused, so every visitor shares one address, and with the rate limit one allowance |
| on | absent | **critical** with an allowlist, recommended without — the server is reachable around the proxy, or there is none |
| on | fewer entries than hops | recommended — falls back to the connecting address |
| on | present | good, noting the hop filter when there are more entries than hops |

One `assess()` feeds both, so the panel and Site Health never disagree, and
the hop count comes from `Request::trusted_proxy_hops()`, the same helper
`Request::ip()` uses. The request inspected is the administrator's own.

An unused proxy is a nuisance for most guards, which then see one sender, but
with the rate limit on it is lockout-shaped: every visitor draws on one
allowance, so a single busy window refuses everyone's submissions until it
passes. That case is critical. A rate limit set to Log only refuses nobody,
so it stays recommended (`snapshot()`'s `rate_limited`).

### Monitor mode

Monitor mode evaluates every guard and logs the result but blocks nothing, so a
threshold change or a newly enabled integration can be tried against real
traffic before it takes effect. It is set site-wide on the General tab and can
be overridden per form on the Per-form tab — **Enforce** or **Monitor** — in
either direction, so one form can be trialled while the rest stay enforced.

It is applied in `Guard_Runner::run()`, which every integration and
`simple_spam_shield_check()` go through, so forms registered by other plugins
are covered without changes on their side.

A monitored submission is **accepted**: the runner returns `true`, and
state-holding guards `commit()` it as they would a clean one. It is logged with
`outcome = 'monitored'`, the log viewer labels it "Would have blocked", and the
7-day summary counts it separately from real blocks.

**`simple_spam_shield_blocked` does not fire for monitored submissions.** It is
documented as firing when a submission has been blocked, and a listener acting
on it — banning an address, say — would otherwise act on traffic the site let
through. Use `Guard_Runner::is_monitoring( $context )` if you need to know.

Because monitor mode blocks nothing, the plugin announces it on every admin
screen while it is on site-wide, and lists monitored forms on its own screens.

**Reviewing a monitored form.** The question monitor mode leaves the site owner
with is *what would enforcing this catch?* On the Per-form tab, each form that
is being monitored — by its own override or by the site-wide setting — opens
with the answer: how long it has been monitored, how many submissions would
have been blocked broken down by guard, a **View them** link to the Spam Logs
filtered to that form and to "Would have blocked", and an **Enforce this form**
link (a nonce-protected `admin-post.php` action) that sets its override to
Enforce. See `Core\Monitor_Review`. For a Jetpack form it adds how many of the
saved responses it would have blocked the owner has marked spam and not spam
since monitoring began (`Decisions::monitored()`), the clearest sign of
whether enforcing is safe.

The start of each spell of monitoring is recorded when the mode changes, in
`simple_spam_shield_monitor_since` (site-wide) and
`simple_spam_shield_monitor_since__<context>`, by `added_option` /
`updated_option` hooks — so a change from WP-CLI or code is timed too. It is
not inferred from the earliest monitored log row: a form monitored for a week
without seeing spam has no rows, and the honest report is "a week, nothing
would have been blocked", not nothing at all. Monitoring begun before 1.7.0 has
no recorded start; the review says so and counts everything still in the log.
With logging off nothing monitored is recorded, and the review says that too
rather than reporting zero.

### Test a submission

**Spam Guard → Test a Submission** (`Core\Submission_Test`, `manage_options`)
answers *why was this blocked?* and *would this check catch that?* without
touching real traffic. Paste a message, optionally a name, email, phone and IP
address, choose a form, and the page lists every check with what it would do,
then sums up what the form's settings would do with the submission: block it
(naming the deciding check), let it through under monitor mode, only log it
because the checks objecting are on trial, pass it, or skip it because the
sender is allowlisted or the form's protection is off.

It never goes through `Guard_Runner::run()`, so nothing is logged,
`simple_spam_shield_blocked` doesn't fire, and no guard's `commit()` runs. It
calls `check( $data, $context )` itself on the checks that judge only the text,
with the form's own thresholds: `keyword_block`, `link_limit`, `name_url`,
`own_domain_sender`, `placeholder_phone` and `own_domain_message`, each matched
by its exact class, so another plugin's guard that reuses a slug isn't run. The
rest are listed as **Not tested**, with the reason:

- `honeypot`, `time_gate`, `nonce` and `behavioral` judge how a browser filled
  in the form, which pasted text can't reproduce.
- `rate_limit` writes a transient in `check()`, so a test would spend the
  sender's allowance.
- `duplicate` keys on the sender's address, so a test from the admin's own
  address would compare against the wrong history.
- A guard another plugin registered might record something, so it isn't run.

The submission is judged as an anonymous visitor's: the current user is set to
0 for the test (`own_domain_sender` exempts logged-in users), `REMOTE_ADDR` is
set to the IP address entered (or cleared), `X-Forwarded-For` and the user
agent are cleared, and all of it is restored afterwards. The allowlist
therefore checks the visitor's address and email, not the admin's.

Each Spam Logs row has a **Test** action linking to the page with the entry's
ID and a per-entry nonce; the page fills in the message, form and address from
the row. The log keeps the first 500 characters of the content and no name or
email, so the page says the test may differ from the original submission.

### Allowlist

Submissions from allowlisted IPs or emails bypass all guards entirely. The allowlist supports exact IPs, CIDR ranges (e.g. `10.0.0.0/8`), exact email addresses, and email domain patterns (e.g. `@trusted.org`). IP detection uses the direct connection IP (`REMOTE_ADDR`) by default; the spoofable `X-Forwarded-For` header is honored only when the **Trust proxy headers** option is enabled (for sites behind a trusted reverse proxy), so a visitor cannot forge a header to spoof an allowlisted IP.

### Sharing WordPress's blocklist

The Keyword block guard checks its own list of words and phrases. It can optionally also run each
submission through **`wp_check_comment_disallowed_list()`** — WordPress's own *Disallowed Comment
Keys* from Settings → Discussion — via the *Also apply WordPress's Disallowed Comment Keys* option
on the Guards tab (off by default).

Core only applies that list to comments. Running it through the guard pipeline extends the same
single, already-maintained blocklist to WooCommerce reviews, Jetpack contact forms, and any form
integrated through the public API. Jetpack Forms uses the same core function for its own
submissions; this applies it more broadly, and without the Akismet dependency Jetpack pairs it with.

### Alongside Akismet

The checks run before Akismet's, so a submission this plugin refuses never
reaches Akismet: it uses up no Akismet check, and nothing about it is sent.
Whatever this plugin lets through, including what it only monitors or logs,
and allowlisted senders, still goes to Akismet.

- **Contact Form 7 and Jetpack forms** are checked at priority 5. Every check
  after it, Akismet's included, returns early for a submission already marked
  spam: Contact Form 7's Stripe (6), reCAPTCHA and Turnstile (9), Akismet and
  disallowed list (10), and Jetpack's blocklist and Akismet (10). Because a
  submission passes here before those checks, what the guards record about it
  is held: `Guard_Runner::run( $data, $context, true )` defers the commit,
  and a callback at `PHP_INT_MAX` on the same filter commits it if the final
  verdict is not spam and discards it otherwise (a Jetpack discard is a
  `WP_Error`, which counts as refused). Otherwise a visitor refused by an
  expired CAPTCHA token would be refused again, as a duplicate, on sending
  the same message.
- **WPForms forms** are checked on `wpforms_process_before`. An error found
  there stops the submission before WPForms' token check, CAPTCHA
  verification and Akismet run, and the commit is held until
  `wpforms_process_complete` for the same reason (see [WPForms](#wpforms)).
- **Fluent Forms forms** are checked on `fluentform/before_form_validation`,
  before Fluent Forms' rate limit, CAPTCHA verification, Akismet and
  CleanTalk, and the commit is held until `fluentform/before_insert_submission`
  (see [Fluent Forms](#fluent-forms)).
- **Comments and WooCommerce reviews** are checked at priority 0. Akismet
  checks every comment on `preprocess_comment` at priority 1, whatever an
  earlier check decided, so when this plugin sends a comment to the spam queue
  it removes Akismet's callback for that comment and puts it back before the
  next one. WordPress runs each priority from a copy of its callbacks, which
  is why this has to happen at a lower priority than Akismet's. Akismet keeps
  no history for a comment it did not check, and its "Check for spam" button
  can still check one later.

To have Akismet check every comment anyway, return false from
`simple_spam_shield_skip_akismet`:

```php
add_filter( 'simple_spam_shield_skip_akismet', '__return_false' );
```

### Logging

Blocked submissions — and, under monitor mode, ones that would have been blocked — are logged to a custom database table (`wp_simple_spam_shield_spam_logs`) with the time, the deciding guard and every guard that matched, the outcome (`blocked`, `monitored`, or `log_only` when only guards on trial objected), context, reason, content excerpt, IP, and user agent. The **Spam Guard → Spam Logs** admin page provides a paginated, sortable `WP_List_Table` that can be filtered by guard, by context and by outcome, labels monitored rows "Would have blocked" and log-only rows "Logged only (check on trial)", shows a user-agent column, and offers individual and bulk delete. A cached 7-day summary above the list gives the blocked count and most active guard, and separately the counts monitor mode and guards on trial let through. The dashboard's **At a Glance** box shows the same week's blocked count, and a second line when monitor mode let anything through, each linking to the Spam Logs filtered to those entries (`Core\At_A_Glance`, for users who can open the log, and only while logging is on). Logging can be disabled from the settings page, and a configurable retention window (default 30 days) prunes old rows daily via WP-Cron.

**Size limit.** The log also keeps at most the newest 50,000 entries
(`simple_spam_shield_log_max_entries`, on the Logging tab; 0 for no limit;
filterable with `simple_spam_shield_log_max_entries`). Retention alone bounds
the log by age, not size, so a sustained flood of refused submissions could
grow it for the whole window. `Database_Manager::trim_to_cap()` deletes every
entry at or below the newest one past the limit; the daily purge runs it, and
so does one insert in about a hundred (a random draw, not `insert_id`
arithmetic, which a database replicating with an auto-increment step above 1
may never satisfy), so a flood can't outrun a once-a-day purge.

Deleting entries from inside the last week would make the 7-day summary
undercount exactly when the numbers are largest, so the time of the newest
deleted entry is kept in `simple_spam_shield_log_capped_through`. While it is
inside the week, `get_stats()` counts from it and reports
`complete_since`/`partial`; the Spam Logs screen then says "Blocked since …"
and why, as it does for a retention window shorter than a week. The
monitored-form review notes when the limit deleted entries during its spell,
and the stats ability returns `complete_since`. Clearing the log resets it.

**IP addresses.** How much of each visitor's address the log keeps is set on
the Logging tab (`simple_spam_shield_log_ip`): `full` (the default), `shortened`
— WordPress's `wp_privacy_anonymize_ip()`, which clears the last octet of an
IPv4 address and all but the /64 network of an IPv6 one — or `none`. Only the
log changes: the guards read the full address through `Request::ip()` and
`Request::sender()` while they check, and what they keep between requests (the
duplicate and rate-limit transients) holds only a hash of it.

Choosing to keep less applies to the entries already logged, not only to new
ones: `add_option_` / `update_option_simple_spam_shield_log_ip` run
`Database_Manager::reduce_ips()`, which clears every address for `none`, and
for `shortened` shortens each distinct address in PHP and writes them back in
batches of `CASE` updates. Going back to `full` restores nothing.

The address written to each row comes from `Request::ip_to_log( $context )`,
after the setting, through the `simple_spam_shield_logged_ip` filter
(`$logged, $ip, $context`; return `''` to log none). The Jetpack integration
uses it to follow Jetpack's own `jetpack_contact_form_forget_ip_address`
filter: a site that tells Jetpack to forget visitor addresses gets none in this
log for Jetpack forms either. The suggested privacy-policy text follows the
setting.

### Abilities (WordPress 6.9+)

The log is readable through WordPress's Abilities API as two read-only
abilities in the `onsite-spam-guard` category:

| Ability | Input | Output |
| --- | --- | --- |
| `onsite-spam-guard/stats` | none | `{ days, blocked, monitored, log_only, top_guard, top_guard_blocked, complete_since }` — the cached 7-day summary |
| `onsite-spam-guard/recent-blocks` | `{ limit?: 1–100 (default 20), outcome?: "blocked" \| "monitored" \| "log_only" }` | `{ entries: [ { logged_at, outcome, context, guard, guards_matched[], reason } ], total }`, newest first |

Both require `manage_options`, the capability the Spam Logs screen needs, and
are annotated `readonly`, `idempotent` and not `destructive`. On WordPress 7.2
and later they also declare it through `required_capabilities`, which core
checks before `permission_callback` and which tools can read without running
anything. Earlier versions report that argument as a mistake, so it is passed
only when `WP_Ability` has the property. Both set
`show_in_rest`, so core serves them at
`/wp-abilities/v1/abilities/onsite-spam-guard/{stats,recent-blocks}/run`
(`GET`, since they are read-only; input goes in the `input` query parameter).
The flag is set explicitly because the `public` flag that seeds it arrived in
7.1.

**No personal data.** An entry carries when, where, which checks objected and
why — never the IP address, user agent or content excerpt the log also holds.
An ability's output goes wherever its caller sends it, which for the AI Client
means the site's AI provider. `Abilities_API::entry()` *selects* fields rather
than removing them, so a column added to the log later is not exposed by
default. `reason` is the refusing guard's message: fixed text for the built-in
guards, but whatever a third-party guard wrote for its own.

Registration is optional, not a requirement: the callbacks hang off
`wp_abilities_api_categories_init` and `wp_abilities_api_init`, which only 6.9+
fires, and each also checks for the function it calls, so `Requires at least`
stays at 6.2. CI tests both sides of that line (see `tests/smoke/`). Core
validates each result against the ability's output schema, so an entry that
drifts from the declared shape fails loudly rather than returning stale data.

### Settings

Settings live under **Spam Guard → Settings**, organized into tabs — General, Guards, Per-form, Allowlist, and Logging — rendered as a single form so one Save persists everything. It degrades gracefully: without JavaScript the tab bar is hidden and every section is shown.

### Multisite

Network-activated, every site keeps its own settings, log table and daily
purge. WordPress runs the activation hook for the site it is activated from
only, so `Core\Lifecycle` sets each other site up on its own first request,
from `plugins_loaded`: defaults from `config/settings.json` the site lacks are
added (`maybe_seed_defaults()`, once per plugin version, marked by
`simple_spam_shield_defaults_seeded`), `Database_Manager::create_table()`
creates its table, and the purge is scheduled. That covers sites that existed
at activation and sites created later, without looping over a large network
at activation.

- **Defaults:** most settings fall back to their default when missing, but the
  blocked keywords fall back to an empty list, so before 1.9.0 a subsite nobody
  had saved settings on ran the keyword check with no keywords. A setting a
  site already has, even an empty one, is never overwritten.
- **A deleted site:** WordPress drops only the tables it knows about, so the
  log table is added through `wpmu_drop_tables`. That callback is registered
  only where the plugin is loaded, and site deletion runs in network admin, so
  a plugin activated on a single subsite rather than network-activated leaves
  that subsite's table behind; drop it by hand if needed.
- **Network deactivation:** every site's purge is unscheduled and its cached
  summary dropped. A large network (`wp_is_large_network()`) is spared that
  loop: an event left behind finds nothing listening, and uninstall clears it.

### Clean uninstall

When the plugin is deleted (not just deactivated), `uninstall.php` drops the custom table, removes all `simple_spam_shield_*` options, clears the scheduled purge, purges transients, and deletes the verdicts and decisions stored on Jetpack responses (the responses themselves stay) — on **every site of a multisite network**. This is gated by the **Delete all plugin data when this plugin is deleted** setting (on by default), so you can keep your settings and logs across a reinstall.

## Protecting another plugin's forms

Other plugins can run their own form submissions through Onsite Spam Guard's guards via a small, stable public API (`includes/api.php`). Integrate through these prefixed functions — not the internal classes — and wrap calls in `function_exists()` so your plugin degrades gracefully when Onsite Spam Guard is inactive.

**1. Check a submission (server side).** Pass the human-meaningful fields; the hidden honeypot/token/behavioral fields are read from `$_POST` automatically. Returns `true` or a `WP_Error`.

The honeypot's rendered field name is per-site, so read it from `Honeypot::field_name()` rather than hardcoding it — or simply let `simple_spam_shield_field_markup()` render the field for you, which is the usual path. The `$fields` key in the call below stays `simple_spam_shield_website_url` regardless; that is a stable contract, unrelated to the name on the wire.

```php
if ( function_exists( 'simple_spam_shield_check' ) ) {
    $result = simple_spam_shield_check(
        array( 'content' => $message, 'author' => $name, 'email' => $email ),
        'acme_contact_form' // a label for your form; shows up in the spam log
    );
    if ( is_wp_error( $result ) ) {
        // Reject, mark as spam, etc.
        wp_die( esc_html( $result->get_error_message() ) );
    }
}
```

For a **REST or AJAX endpoint with a JSON body**, `$_POST` is empty, so pass the hidden fields explicitly from the request:

```php
simple_spam_shield_check( array(
    'content'                        => $request->get_param( 'message' ),
    'author'                         => $request->get_param( 'name' ),
    'email'                          => $request->get_param( 'email' ),
    'simple_spam_shield_website_url' => $request->get_param( 'simple_spam_shield_website_url' ),
    'simple_spam_shield_form_loaded' => $request->get_param( 'simple_spam_shield_form_loaded' ),
), 'acme_rest_form' );
```

The time-gate and signature guards skip (rather than block) when no token is supplied for a custom context, so a **content-only** integration that passes just `content`/`author`/`email` still works — it gets the keyword, link-limit, and duplicate guards without any front-end token plumbing.

**2. Add the hidden fields to your form** so the JS-dependent guards (honeypot, time gate, signature, behavioral) have data. Either register your form's selector — the front-end script then injects the fields for you:

```php
add_action( 'wp_enqueue_scripts', function () {
    if ( function_exists( 'simple_spam_shield_protect_selector' ) ) {
        simple_spam_shield_protect_selector( '#acme-contact-form' );
    }
} );
```

…or render the fields inline in your form template:

```php
if ( function_exists( 'simple_spam_shield_field_markup' ) ) {
    echo simple_spam_shield_field_markup(); // already escaped
}
```

Without step 2, only the content-based guards (keyword, link limit, duplicate) apply.

### Registering your form for per-form settings

Guard thresholds are global by default. A site can override any of them for one
form — a contact form is reasonably stricter about links than a comment thread,
and a long application form needs a longer minimum fill time than a comment box.
Without overrides the only way to settle a conflict between two forms is to
loosen the setting for both, weakening protection everywhere to fix one place.

Register the context you pass to `simple_spam_shield_check()` and it gains its
own section on the **Per-form** settings tab:

```php
add_filter( 'simple_spam_shield_contexts', function ( array $contexts ) {
    $contexts['commission_form'] = [ 'label' => 'Commission requests' ];
    return $contexts;
} );
```

Register it when your plugin file loads, so the filter is in place before
`admin_init` builds the settings screen.

Registration is optional and affects configurability only. **A form that never
registers is still fully protected** — it just uses the global thresholds, with
nowhere to override them.

Overridable thresholds: minimum submit time, maximum links, duplicate window,
rate-limit maximum, rate-limit window, and behavioral threshold — the keys of
`Contexts::THRESHOLDS`, which also holds their bounds.

#### Giving your form its own starting values

A default tuned for comments is often wrong for another form: the link limit of
3 rejects an ordinary job listing with four links. A registration can carry
`defaults` for any of the thresholds above:

```php
$contexts['commission_form'] = [
    'label'    => 'Commission requests',
    'defaults' => [ 'simple_spam_shield_link_limit_max' => 10 ],
];
```

Values are clamped to the settings page's bounds. Keys that are not thresholds
are dropped — including `simple_spam_shield_monitor_mode` and the guard
toggles, so a registration cannot switch its own form's protection off. The
built-in WP Job Manager integration uses this for a link limit of 10.

Each threshold then resolves in this order:

1. the per-form override, if the site set one
2. the global setting on the Guards tab, if the site changed it from the default
3. the form's own default, if its registration supplies one
4. the global setting, then the default in `config/guards.json`

Step 2 is judged by value. Activation stores every default and saving the
settings page stores every field, so the global option exists on practically
every site whether anyone chose it or not; one still equal to the shipped
default counts as unchosen. A site that deliberately keeps exactly the default
cannot be told apart from one that never looked, and its form gets the form's
default — a per-form override is how to insist. `Contexts::inherited()`
implements steps 2–4, and the Per-form tab uses it to label each blank field
with what it inherits and from where.

A blank override field means inherit, so a site can override one threshold for a
form without restating the rest.

### Adding your own guard

Register a class implementing `Guard_Interface` through the
`simple_spam_shield_guards` filter, and it joins the pipeline as a first-class
guard — sorted by weight, evaluated on every submission, logged, and given its own
on/off toggle on the Guards settings tab automatically.

```php
add_filter( 'simple_spam_shield_guards', function ( array $guards ) {
    $guards['acme_blocklist'] = [
        'class'              => \Acme\Blocklist_Guard::class,
        'label'              => 'Acme blocklist',
        'weight'             => 65,   // higher runs first
        'enabled_by_default' => true,
    ];
    return $guards;
} );
```

Register it when your plugin file loads, so the filter is in place before the
pipeline is built on `plugins_loaded`.

Your guard is evaluated even when an earlier guard has already blocked, so the
log can record every guard that matched. `check()` must therefore return the
same verdict whatever the outcome. Anything you want to remember about a
submission goes in `commit()`, which the runner calls only once no guard has
objected:

```php
public function check( array $data, string $context ): \WP_Error|true {
    // Evaluate only. Called whatever the outcome, so no side effects that
    // assume the submission was accepted.
}

public function commit( array $data, string $context ): void {
    // The submission cleared every guard. Record it here.
}
```

`Abstract_Guard::commit()` is an empty default, so a guard holding no state can
simply omit it.

The distinction is the difference between two questions. `Duplicate` asks "have
I already taken this exact content?", so it records on commit — a submission
some other guard rejected was never taken, and recording it would refuse the
visitor who fixed the problem and resubmitted. `Rate_Limit` asks "is this sender
hammering the form?", so it counts inside `check()`, including rejected
attempts: a flooding sender is overwhelmingly being rejected by some other
guard, and counting only what got through would let a bot flood forever while
still charging a legitimate visitor for one mistake.

The same filter can adjust or remove a built-in guard by editing or unsetting
its entry.

### Reacting to a block

```php
add_action( 'simple_spam_shield_blocked', function ( $guard, $context, $matched, $data ) {
    // $guard   — the guard that decided the block
    // $matched — every guard that matched, in weight order ($matched[0] === $guard)
    // $context — 'comment', 'contact_form_7', 'job_submission', … or your own label
}, 10, 4 );
```

`$data` carries the submitted content, author name and email, so treat it as
personal data.

It fires only when a submission is actually refused — not for one monitor mode let
through. Use `Guard_Runner::is_monitoring( $context )` if you need to know.

## Lineage

The plugin's architecture draws from two sources:

- **[ShelterKit Pets](https://github.com/jwincek/shelterkit-pets)** — The config-driven, layered structure: `config/` JSON definitions, `includes/core/` infrastructure, namespaced autoloader, activation/deactivation hooks, and the pattern of thin, testable operations with clear inputs and outputs, which became the guards.

- **Comment & Form Guard** — Five features were ported and adapted: duplicate submission detection (transient-based hashing), behavioral analysis (mouse/click/time scoring), the allowlist system (IP, CIDR, email, domain matching with proxy-aware IP detection), database-backed logging with `WP_List_Table`, and `uninstall.php` for clean plugin deletion.

### Improvements over both

- **Guard pipeline with weighted priority** — Guards run as an ordered pipeline rather than being registered individually or checked with sequential if/else blocks. Every guard is evaluated so the log can say everything that was wrong with a submission, and the highest-weight objection decides.
- **Normalized data layer** — Each integration normalizes its form data into a common format so guards never need to know about WP comment arrays, WooCommerce review data, or Jetpack field structures.
- **Jetpack through its own filters** — The plugin's fields are rendered into the form through `jetpack_contact_form_html` and the verdict returned through `jetpack_contact_form_is_spam`, so Jetpack keeps control of the submission and of how a rejection looks.
- **Server-signed form token** — A single HMAC-signed `<issued_at>.<signature>` token drives both the time gate (tamper-proof issue time) and the signature guard (proof the form came from this site). Because the HMAC does not expire, it is safe under full-page caching — where a WordPress nonce would go stale and block legitimate visitors.
- **No jQuery dependency** — The front-end script uses vanilla JS with `MutationObserver` for dynamic form detection.
- **PHP 8.2+ with strict types** — Union return types (including `true`), `str_starts_with`/`str_contains`, and `match` expressions throughout.

## Development

```bash
composer install
composer lint        # PHP_CodeSniffer (WordPress standard)
composer lint:fix    # auto-fix what can be fixed
composer analyse     # PHPStan
composer test        # PHPUnit
```

`CONTRIBUTING.md` covers the full set of checks CI runs — including the smoke
test against real WordPress at both ends of the supported range — plus how to
add a guard and how releases are cut.

## License

GPL-2.0-or-later.
