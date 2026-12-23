=== Onsite Spam Guard ===
Contributors: jeromewincek
Tags: spam, antispam, comments, honeypot, woocommerce
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 1.9.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Spam protection for comments, Contact Form 7, WPForms, Fluent Forms, WooCommerce, Jetpack and WP Job Manager — no external services or CAPTCHAs.

== Description ==

Onsite Spam Guard blocks spam on the forms your visitors actually use — WordPress comments, Contact Form 7, WPForms, Fluent Forms, WooCommerce product reviews, Jetpack contact forms and WP Job Manager job submissions, plus account registration and BuddyPress private messages if you want them — without sending anything to a third-party service, requiring an API key, or putting a CAPTCHA in front of your users.

Protection is built from a pipeline of independent **guards**. Each guard is a small, focused check (a hidden honeypot field, a submit-speed gate, a keyword filter, and so on). Every enabled guard looks at every submission, and one objection is enough to block it; the log records every guard that objected, so you can see exactly why. Every guard can be toggled and tuned from a single settings page — for the whole site, or form by form — and every block can be logged for review.

= Spam guards =

* **Honeypot** — a hidden field that bots fill in but humans never see.
* **Duplicate detection** — rejects identical submissions sent within a short window.
* **Time gate** — rejects submissions completed faster than a human could plausibly type.
* **Signature** — requires a server-signed token proving the form was served by this site, deterring automated cross-site posting.
* **Rate limit** (optional) — throttles repeated submissions from the same sender within a short window, keyed on the logged-in user when there is one and the connection IP otherwise. An IPv6 address counts together with the rest of its network (its /64), since one household or office can use any address in it.
* **Link limit** — flags submissions that contain too many URLs.
* **Keyword block** — rejects submissions matching a configurable blocklist of words or phrases.
* **Behavioral analysis** (optional) — scores mouse movement, clicks, and time on page to spot bot-like interaction.
* **Link in a name** — rejects a name field holding a link or markup. No person's name does.
* **Sender at your own domain** (on trial) — flags anonymous submissions from an email address at your site's own domain, which sales outreach uses to look internal. Logged-in users are exempt.
* **Placeholder phone number** (on trial) — flags North American numbers nobody has: the 555 exchange, a repeated block of digits, or a run in sequence.
* **Your own address in the message** (on trial) — flags messages that name your site's own domain, as outreach does ("I just visited example.com"). A link to one of your pages doesn't count.

= Why you might choose it =

* **No external services.** Nothing leaves your site. No accounts, no API keys, no per-submission fees.
* **No CAPTCHA.** Protection is invisible to legitimate visitors.
* **Try before you enforce.** Monitor mode records what would have been blocked without blocking anything, for the whole site or a single form, and the Per-form tab sums up what enforcing a form would catch before you switch it on. A single check can be trialled the same way: set to **Log only**, it records what it would have blocked while the other checks keep working.
* **Tuned per form.** A contact form can be stricter about links than a comment thread, and a form such as a job listing starts with limits that suit it.
* **Allowlist.** Trusted IPs, CIDR ranges, email addresses, and email domains bypass every guard.
* **Logging with retention.** Blocked submissions are recorded in a dedicated table with a paginated admin viewer, and old entries are pruned automatically on a schedule you control.
* **Privacy-aware.** The plugin registers suggested privacy-policy text describing exactly what it records.
* **Modern, dependency-free code.** PHP 8.2+, vanilla front-end JavaScript (no jQuery), and no runtime third-party libraries.

= Works with =

* WordPress comments (always).
* WooCommerce product reviews (when WooCommerce is active).
* Jetpack contact form blocks (when Jetpack is active).
* WP Job Manager job submissions (when WP Job Manager is active).
* Contact Form 7 forms (when Contact Form 7 is active).
* WPForms forms, Lite or paid (when WPForms is active).
* Fluent Forms forms (when Fluent Forms is active).
* BuddyPress private messages (when BuddyPress is active; off by default).
* Account registration forms — WordPress, WooCommerce My Account and BuddyPress signup (off by default).

== Installation ==

1. Upload the `onsite-spam-guard` folder to `/wp-content/plugins/`, or install it through **Plugins → Add New**.
2. Activate the plugin through the **Plugins** menu in WordPress.
3. Go to **Spam Guard → Settings** to choose which form types to protect and to enable or tune individual guards.
4. Review anything that gets blocked under **Spam Guard → Spam Logs**.

No further configuration is required — sensible defaults are applied on activation.

== Frequently Asked Questions ==

= Does this send my data to any external service? =

No. Every check runs on your own server. Nothing about a submission is sent anywhere outside your site.

= Will legitimate visitors see a CAPTCHA or extra step? =

No. All protection is invisible. The honeypot field is hidden, and the timing and behavioral checks happen in the background.

= What does it store, and for how long? =

When a submission is blocked, would have been under monitor mode, or was flagged by a check set to Log only (and logging is enabled), the plugin records when it happened, every guard that objected, the form, the reason, whether it was blocked or let through, a short excerpt of the content, the visitor IP address, and the browser user-agent. Entries older than the retention window (default 30 days, configurable; set to 0 to keep them indefinitely) are pruned automatically, and the log keeps at most 50,000 entries (configurable), deleting the oldest first, so a flood of spam can't grow your database without limit.

To keep less, choose on the **Logging** tab to keep a shortened IP address (192.0.2.15 is kept as 192.0.2.0) or none at all. The checks still use the full address while they check a submission; only the log changes, and the change also applies to the entries already in it. For Jetpack forms, no address is kept if Jetpack is set to forget visitor addresses. The plugin also registers suggested privacy-policy text you can add to your site's policy, and that text follows this setting.

On each Jetpack form response, it also stores its own verdict (blocked, would have blocked, passed or allowlisted), the checks that objected, and, if you move the response between the inbox and spam, your decision. These hold no personal data and stay with the response, which Jetpack keeps; the Spam Logs screen totals your decisions so you can see how often the plugin was wrong.

= Can AI assistants and other tools read the spam log? =

On WordPress 6.9 and later, the plugin offers two read-only "abilities" through WordPress's Abilities API: a summary of the last 7 days, and a list of recent blocks. Tools that use the API — REST clients, MCP connectors, and AI features built on WordPress's AI Client — can read them, but only when acting for someone who can manage the site's settings: the same people who can open the Spam Logs screen.

They leave out personal data. There are no IP addresses, no browser user-agents and none of the submitted text: only when a submission was blocked, on which form, which checks objected, and why. The plugin sends nothing anywhere itself; the abilities answer only when something on your site asks. On earlier versions of WordPress they are not registered and nothing changes.

= I'm behind Cloudflare or a load balancer and the wrong IP is logged. =

By default the plugin uses the direct connection IP, because forwarded headers can be forged. If your site sits behind a reverse proxy, enable **Trust proxy headers for IP detection** under **Spam Guard → Settings → Allowlist**.

The visitor's address is then read from the entry your proxy added to the X-Forwarded-For header, which a visitor cannot forge. That relies on your server accepting traffic *only* from the proxy: if it can also be reached directly, a visitor who goes around the proxy can still supply an address of their choosing. With Cloudflare, that means restricting your server to Cloudflare's published address ranges.

To check your setup, look at **What this server sees** beneath the setting. It shows the address your request arrived from, whether a forwarded header was present, and the address the plugin is using, with a plain verdict on whether the setting matches. The same check runs under **Tools → Site Health**, and is marked critical when the setting is on, an allowlist is in use, and a request reached the server without passing through a proxy.

If your site sits behind **two** proxies — Cloudflare in front of a load balancer, for example — every visitor will appear to come from a Cloudflare address. A developer can correct that with the `simple_spam_shield_trusted_proxy_hops` filter, returning the number of proxies in front of the site.

= A legitimate submission was blocked. What do I do? =

By default a blocked comment or review is placed in the **spam queue** (Comments → Spam) rather than being rejected outright, so you can restore a false positive with one click — nothing is lost. Open **Spam Guard → Spam Logs** to see which guard blocked it and why, then loosen that guard on the settings page — for example, raise the link limit, lower the behavioral threshold, or add the sender to the allowlist. The entry's **Test** link opens **Spam Guard → Test a Submission** with the message filled in, so you can see which checks still object after a change without waiting for the next real submission. Nothing you test there is blocked or logged. If you would rather reject blocked comments with an error message, enable that option under **Spam Guard → Settings → General**.

= Can I limit how often one person can submit? =

Yes. Enable **Rate limit** on the Guards tab, then set the maximum number of submissions and the window they are counted over — 20 per hour and 5 per minute are both expressible. It counts per sender — the logged-in user where there is one, otherwise the connection IP — and each form type is counted separately. It is off by default, because on sites where many visitors share an address (an office, a school, or mobile carrier NAT) an IP-based limit can catch people who are not doing anything wrong. Set the maximum to 0 to disable it without turning the guard off.

= Does this work with Contact Form 7? =

Yes. Every Contact Form 7 form on the site is protected the moment the plugin is active, and a **Contact Form 7 forms** switch appears under Protection targets on the General tab.

**There is nothing to add to your forms.** You do not place a tag in each form, and there is no per-form setup — forms you build later are covered the same way, with no step to forget.

What runs is the full set of guards rather than a single trick: a hidden field bots fill in, a check that the form was not submitted faster than a person could type, a signature proving the submission came from your site, duplicate detection, an optional rate limit, and your own keyword and link rules. A bot written to step around any one of those still has to get past the rest.

A blocked submission is marked as spam, so the visitor sees the message you configured for spam on that form, and the reason is recorded in Contact Form 7's own spam log next to the plugin name.

Because Contact Form 7 lets you name fields whatever you like, nothing here matches on field names. It reads the *types* you built the form from: the message and text fields are screened for content — including the subject line, which spam often targets — and the email field is used as the sender's address. A field holding nothing but a web address is not counted as a link, whether you built it with a URL field or a plain text one, so asking visitors for their website cannot trip the link limit just by being filled in correctly. Links written *among* your visitor's words still count, which is what spam actually looks like.

= Does this work with WPForms? =

Yes. Every WPForms form is protected the moment the plugin is active, with WPForms Lite or a paid version, and a **WPForms forms** switch appears under Protection targets on the General tab. There is nothing to add to your forms.

WPForms Lite already has a hidden honeypot field and a minimum time to submit. What its free version doesn't have is any check on what a message says or who sends it: its keyword filter is a paid feature, and its other options are outside services such as a CAPTCHA or Akismet. This plugin adds your own keyword and link rules, the checks for a link in a name, placeholder phone numbers and your own address, duplicate detection and an optional rate limit, all on your own server, plus a log of what was blocked and why, which WPForms Lite doesn't keep.

A blocked submission shows an error above the form and isn't saved. It is checked before WPForms' CAPTCHA and Akismet checks, so a submission it refuses uses up neither. The message and text fields are screened, a website field — or a text field holding nothing but a web address — is not counted as a link, and the name, email and phone fields are read as the sender's.

= Does this work with Fluent Forms? =

Yes. Every Fluent Forms form is protected the moment the plugin is active, and a **Fluent Forms forms** switch appears under Protection targets on the General tab. There is nothing to add to your forms.

Fluent Forms limits how often one visitor can submit, and offers a honeypot and a token check that are both off until you turn them on. Its other options are outside services such as a CAPTCHA, Akismet or CleanTalk. This plugin adds a hidden honeypot field and a submit-speed check that are on from the start, your own keyword and link rules, the checks for a link in a name, placeholder phone numbers and your own address, and duplicate detection, all on your own server, plus a log of what was blocked and why.

A blocked submission shows an error below the submit button and isn't saved. It is checked before Fluent Forms' CAPTCHA, Akismet and CleanTalk checks, so a submission it refuses uses up none of them. The message and text fields are screened, website and password fields are left out, a text field holding nothing but a web address is not counted as a link, and the name, email and phone fields are read as the sender's. Fluent Forms itself requires WordPress 6.5 or later.

= Does this work with WP Job Manager? =

Yes. When WP Job Manager is active the frontend job submission form is protected automatically — including the "save as draft" path — and a **WP Job Manager job submissions** switch appears under Protection targets on the General tab. WP Job Manager's own answer to submission spam is Google reCAPTCHA; this gives you the same protection without the third-party service or the puzzle your posters have to solve.

Job listings run longer than comments and legitimately carry more links, so the form gets its own section on the **Per-form** tab and its own starting link limit: **10 links**, where comments get 3. An ordinary job description linking to an about page, a benefits page, a team page and an application page already has four. If you have changed the site-wide link limit on the Guards tab, your setting applies to job listings too; set a limit on the Per-form tab to give them their own. It is also worth raising the minimum submit time there, well above the site-wide default — nobody writes a job description in three seconds, so a longer minimum costs genuine posters nothing and stops scripted submissions. The company website, video and Twitter fields are never counted as content links, so filling them in normally cannot trip the limit.

= Does it replace WordPress's built-in comment moderation? =

No — it complements it. Onsite Spam Guard's guards run *before* WordPress's own comment checks, and those built-ins still run underneath: the duplicate-comment check, the comment flood throttle, the **Disallowed Comment Keys** blocklist, and the "hold a comment with this many links" setting (all under **Settings → Discussion**). Its Keyword, Link limit, and Duplicate guards overlap those, so you can rely on either or both. What it adds on top is the honeypot, timing, signature, and behavioral checks core has no equivalent for, one settings screen with logging, and protection for WooCommerce reviews and Jetpack contact forms — not just comments.

You can also go the other way and put WordPress's list to work everywhere: enable **Also apply WordPress's Disallowed Comment Keys** on the Guards tab and the plugin runs every protected submission through core's own blocklist — so the list you already maintain under Settings → Discussion starts covering reviews, Jetpack forms, and any form added through the plugin's API, not only comments.

= Can it stop fake account registrations? =

Yes. Turn on **Account registration forms** under Protection targets on the General tab. It covers the WordPress registration form, the WooCommerce **My Account** registration form, and BuddyPress signup — whichever your site has.

It is **off by default**, because a mistake here stops a real person creating an account, which is worse than a rejected comment. The safest way to switch it on is to set that form to **Monitor** on the Per-form tab first, watch the spam log for a few days, and enforce it once you are happy with what it would catch.

WooCommerce **checkout** is deliberately left alone. Accounts created while placing an order, after purchase, or through the WooCommerce REST API are never screened, so a customer is never turned away at the point of paying.

= Could this lock me out of my site? =

No. Onsite Spam Guard never touches logging in: it adds nothing to the login form and does not check login attempts at all.

A refused registration, a blocked comment or a rejected form submission is not a failed login, so none of them can count towards a limit on failed login attempts that you might have from another plugin. You can also always add accounts yourself under **Users → Add New**, which is never screened, and neither is account creation at WooCommerce checkout or by administrators.

The one thing worth knowing concerns the optional **rate limit**, which is off by default. It counts submissions per visitor address. If your site sits behind a proxy or CDN that the plugin is not set up for, every visitor can appear to come from the same address — so with the rate limit on, one busy minute could refuse everyone's submissions to your protected forms until that minute passes. It does not affect logging in. **What this server sees**, beneath *Trust proxy headers* on the Allowlist tab, tells you whether your site is in that situation. With the rate limit on, **Tools → Site Health** reports that situation as a critical issue.

If you have been locked out of logging in by another plugin before, a shared address is a common cause there too: every failed attempt, from anyone, counts against the one address everybody appears to have. Adding your own IP address to that plugin's allow list is the usual safeguard.

= Can I try a change before it starts blocking anything? =

Yes. Turn on **Monitor mode** on the General tab and the plugin keeps checking every submission and recording what it *would* have blocked, but lets everything through. The spam log labels those entries **Would have blocked**, so after a few days you can see exactly what a new setting would have caught — including anything it would have caught by mistake — before you rely on it.

You can also monitor a single form while the rest stay protected: on the **Per-form** tab, set that form's mode to **Monitor**. This is the safest way to switch on protection for a new form.

When you are ready to decide, the **Per-form** tab sums it up beside each monitored form: how long it has been monitored, how many submissions would have been blocked and by which checks, a link to those entries in the spam log, and an **Enforce this form** link that switches it on.

To try a single check instead, tick **Log only** beside it on the **Guards** tab. It then records the submissions it would have blocked, labelled **Logged only (check on trial)** in the spam log, while every other check keeps blocking as usual. Under the check, the Guards tab shows how many it has caught, with a link to them, and — for Jetpack forms — how many of those responses you marked as spam or not spam. Three of the newer checks start this way; untick **Log only** once you're happy with what they catch.

While monitor mode is on for the whole site, a notice on every admin screen reminds you that nothing is being blocked.

= Does it work with Akismet? =

Yes, and it saves Akismet checks. Onsite Spam Guard checks comments, WooCommerce reviews, Contact Form 7, WPForms, Fluent Forms and Jetpack forms before Akismet does, so a submission it refuses never reaches Akismet: it uses up no Akismet check, and nothing about it is sent. Anything it lets through, including what it only monitors or logs, still goes to Akismet as before. A developer can have Akismet check every comment anyway with the `simple_spam_shield_skip_akismet` filter.

= Does it work with caching plugins? =

Yes. The timing and authenticity checks use a token whose signature does not expire (unlike a WordPress nonce, which would go stale on a cached page and block legitimate visitors), so full-page caching does not produce false positives.

= Does it work with a Content Security Policy? =

Yes. Security plugins and hosts can send a Content Security Policy, a header that tells the browser which scripts it may run. A strict one blocks inline scripts, including the small settings script this plugin's front-end JavaScript uses. Since 1.7.3, the hidden fields on comment, review, Jetpack, Contact Form 7, WP Job Manager and registration forms are part of the page itself, so those forms stay protected and genuine submissions go through. Under such a policy, only the optional behavioral check loses its data, and it is skipped rather than counted against anyone.

= Does it work on a multisite network? =

Yes. Network-activate it and every site gets its own settings, spam log and daily cleanup, set up on the site's first visit after activation, so sites created later are covered too. Each site's administrators manage its settings under **Spam Guard**. Deleting a site deletes its spam log, and network-deactivating the plugin stops the daily cleanup on every site.

= Does removing the plugin clean up after itself? =

By default, yes — deleting the plugin (not just deactivating it) drops its database table, removes all of its options, clears its scheduled task, and purges its transients, on every site of a multisite network. If you would rather keep your settings and logs (for example, before reinstalling), turn off **Delete all plugin data when this plugin is deleted** under **Spam Guard → Settings → Logging** first.

== Screenshots ==

1. The General tab — switch protection on, trial changes in monitor mode, and choose the forms to protect: comments, WooCommerce reviews, Jetpack, Contact Form 7 and WP Job Manager, plus account registration and BuddyPress messages if you want them.
2. The Guards tab — individual guard toggles, Log only for trialling a check, and the thresholds that apply to every form.
3. The Per-form tab — override any threshold for one form, see the starting values a form brings with it, or run a single form in monitor mode and see what enforcing it would catch.
4. The Allowlist tab — allowed IPs, CIDR ranges and emails, the trusted-proxy option, and a check that it matches how your server is reached.
5. The Logging tab — log retention and size, how much of each IP address to keep, and the option to keep or delete data when the plugin is removed.
6. The Spam Logs viewer — every guard that matched, what monitor mode would have blocked and what a check on trial logged, filters by guard, form and outcome, a Test link for each entry, and per-row and bulk delete.
7. Test a Submission — paste a message, choose a form, and see which checks would block it, which would only log it, and which can't be judged from pasted text. Nothing is blocked, logged or counted.
8. The dashboard's At a Glance box — spam blocked this week, and anything monitor mode let through, each linked to those entries in the Spam Logs.

== Changelog ==

= 1.9.0 =
* New: WPForms forms are protected, with WPForms Lite or a paid version. WPForms Lite has a honeypot and a minimum submit time of its own; this adds your keyword and link rules, the checks for sales outreach, duplicate detection, the rate limit and the log.
* New: Fluent Forms forms are protected. Fluent Forms' own honeypot and token check are off until you turn them on; this adds a honeypot and timing checks from the start, plus your keyword and link rules, the checks for sales outreach, duplicate detection and the log.
* New: Spam Guard → Test a Submission. Paste a message, choose a form, and see which checks would block it and why. Nothing is blocked, logged or counted. Each Spam Logs entry has a Test link that fills the page in from it.
* New: the dashboard's At a Glance box shows how much spam was blocked this week, and anything monitor mode let through.
* Changed: the plugin's checks run before Akismet on comments, WooCommerce reviews, Contact Form 7 and Jetpack forms, so a submission it refuses doesn't use up an Akismet check.
* Changed: Site Health reports a critical problem when your site sits behind a proxy the plugin isn't set to trust and the rate limit is on, because every visitor would then share one allowance.
* Fixed: WooCommerce product reviews follow their own setting and their own per-form settings. They were checked as comments, and with comment protection off they weren't checked at all. If you protected comments, your reviews stay protected the same way after updating.
* Fixed: on a multisite network, every site now gets the plugin's default settings, including the blocked keywords; deactivating across the network stops every site's daily clean-up; and deleting a site deletes its spam log.
* Fixed: after one comment was sent to spam, later comments created in the same request, during an import for example, were sent to spam too.

= 1.8.0 =
* New: four checks aimed at sales outreach and lead-generation messages. "Link in a name" refuses a name field holding a link, and blocks from the start. "Sender at the site's own domain", "Placeholder phone number" and "Site's own web address in the message" start in Log only.
* New: Log only, for every check. A check on trial records what it would have blocked but blocks nothing, while the other checks keep working. The Guards tab shows what each check on trial has caught, and the Spam Logs can be filtered to those entries. Switch a check to blocking once you trust it.
* New: if you use Jetpack forms, the responses you mark as spam or not spam in Jetpack's Responses screen are counted against the plugin's own verdict. The Spam Logs screen, a monitored form's review and each check on trial show those counts, so you can see how often it was right.
* New: the spam log keeps at most 50,000 entries, deleting the oldest first, so a flood of spam can't fill your database. Change it under Logging, "Keep at most".
* New: choose whether the log keeps each visitor's full IP address, a shortened one, or none. The checks still use the full address while checking a submission. Jetpack forms keep no address when Jetpack is set to forget visitor addresses.
* Contact Form 7 phone fields are checked for placeholder numbers.
* The Guards tab describes each check.
* Fixed: number fields that accept large values, such as the duplicate-detection window in seconds, cut off anything longer than four digits.

= 1.7.4 =
* Tested with WordPress 7.2.
* On WordPress 7.2 and later, the plugin's two read-only abilities also declare, in the form WordPress 7.2 introduced, that only administrators may use them, so tools can see that without trying. Nothing changes on earlier versions.

= 1.7.3 =
* Fixed: on sites that send a strict Content Security Policy, which some security plugins and hosts do, every genuine comment and WooCommerce review was refused with "please enable JavaScript". The policy blocked a small script the plugin relied on to add its hidden fields to those forms. The fields are now part of the form itself, so they no longer depend on that script. **Recommended if you use a security plugin that sets security headers.**
* Changed: visitors with JavaScript turned off can now leave comments and reviews. They were refused before.
* If you use a page cache, clear it after updating so cached pages pick this up.

= 1.7.2 =
* Fixed: on sites running a current version of Jetpack, the plugin's hidden checks (the honeypot, the minimum submission time and the signature) were not reaching Jetpack contact forms. Only the content checks applied, so a bot's first submission could get through; only an immediate repeat was caught. The hidden fields are now built into Jetpack forms directly, so a bot that fills in every field is refused on its first attempt. **Recommended for every site using Jetpack forms.** If you use a page cache, clear it after updating so cached pages pick this up.

= 1.7.1 =
* Fixed: the optional rate limit now counts an IPv6 address together with the rest of its network (its /64), which one household or office can use all of. Each address used to count as a separate sender, so a visitor on IPv6 could avoid the limit by changing address. Duplicate detection now groups IPv6 senders the same way. **Recommended if you use the rate limit.**
* Fixed: an allowlisted IP address now matches however it is written — in capitals, with leading zeros, or an IPv4 address that the server reports in IPv6 form — and the spam log records each address in one consistent form.

= 1.7.0 =
* Monitored forms now come with a review on the **Per-form** tab: how long the form has been monitored, how many submissions would have been blocked and by which checks, a link to those entries in the spam log, and an **Enforce this form** link that switches it on when you are ready.
* Changed: WP Job Manager job listings now start with a limit of 10 links instead of 3. An ordinary listing linking to an about page, a benefits page, a team page and where to apply was being rejected. If you have changed the site-wide link limit, your setting still applies to job listings.
* Each blank field on the **Per-form** tab now says what it inherits: the site-wide value, or a starting value the form brings with it.
* On WordPress 6.9 and later, tools that use WordPress's Abilities API — REST clients, MCP connectors and AI features — can read a summary of the last 7 days and a list of recent blocks. Only for administrators, and with no personal data: no IP addresses, browser details or submitted text.
* A **Settings** link in the plugin's row on the Plugins screen.
* For developers: a plugin that registers its form through the `simple_spam_shield_contexts` filter can give it its own starting thresholds.
* Fixed: the "submissions blocked" count at the top of the settings page included submissions that monitor mode let through.

= 1.6.0 =
* Monitor mode: try the plugin, or a change to its settings, without blocking anyone. Every check still runs and anything it would have blocked is logged as "Would have blocked", but the submission goes through. Turn it on for the whole site on the General tab, or for one form on the Per-form tab while the rest stay protected. While it is on for the whole site, a notice on every admin screen says so, so it cannot be forgotten.
* Account registration forms can now be protected, **off by default**: WordPress's own registration form, WooCommerce's My Account registration, and BuddyPress signup. Accounts created at WooCommerce checkout, and accounts you add yourself under **Users → Add New**, are never screened. Monitor mode is a good way to trial it first.
* The Allowlist tab now shows what your server sees — the connecting address, any forwarded header, and the address the plugin will use — and whether **Trust proxy headers** is set correctly for how your site is reached. Site Health reports the same.
* The spam log records whether each submission was blocked or only would have been, and the 7-day summary counts the two separately. The log table is upgraded; existing entries are kept.
* Changed: blocked keywords now match words joined by underscores, as in usernames and email addresses, so "casino" matches "casino_bonus_77". Words run together, such as "casinobonus", still do not match.
* Changed, for developers: the `simple_spam_shield_blocked` action no longer fires for a submission let through by monitor mode.
* Fixed: after an automatic update that changed the log table, logging stopped until someone opened the WordPress admin. Spam was still blocked, but not recorded. The table is now upgraded on the first request of any kind.

= 1.5.1 =
* Fixed: with **Trust proxy headers** enabled, the visitor's address is now read from the entry your proxy added, which a visitor cannot set. Previously it could be taken from a value supplied by the visitor, which could affect the allowlist, the rate limit and duplicate detection. **Updating is recommended for every site using this setting.** The setting's description and the FAQ now also explain what it relies on: your server accepting traffic only from the proxy.
* Fixed: blocked keywords now match in every script. A single-word keyword written in Cyrillic, Greek, Chinese, Japanese or another non-Latin script never matched before, and upper- and lower-case versions of non-Latin text were treated as different. If you block words in a language other than English, they will start working with this update.
* Fixed: "Clear all logs" could leave a blank, half-drawn admin page on some servers instead of returning to the log with a confirmation. The logs were still cleared.
* Fixed: two different comments could occasionally be mistaken for duplicates of each other when their text differed only in where the author's name ended and the message began.

= 1.5.0 =
* Contact Form 7 forms are now protected. Every form is covered the moment the plugin is active — there is no tag to add to each form and no per-form setup, so forms you build later are protected too. A blocked submission is marked as spam, so the visitor sees the spam message you configured for that form, and the reason is recorded in Contact Form 7's own spam log.
* WP Job Manager job submissions are now protected, including the "save as draft" path. WP Job Manager's built-in answer to submission spam is Google reCAPTCHA; this is the same protection with no third-party service and no puzzle for the person posting the job.
* BuddyPress private messages can now be protected, **off by default**. BuddyPress applies WordPress's blocklists to the activity stream but nothing at all to private messages. The checks that suit private messaging are the rate limit and duplicate detection, keyed on the sender rather than on what they wrote, and moderators are never throttled. **Message bodies are never written to the spam log** — a block records who sent it, when, and which check objected, so private correspondence does not accumulate in a table for an administrator to browse.
* Each newly protected form gets its own section on the Per-form tab, so a contact form, a job listing and a comment thread can have thresholds suited to each.
* Fixed: the link limit counted a linked web address twice whenever the link text was the address itself — which is what happens when a visual editor turns a pasted address into a link. An ordinary job description or comment with four links could be counted as five and rejected. Repeated addresses now count once.
* Fixed: a field holding nothing but a web address is no longer counted as a link in Contact Form 7 forms, whether it was built as a URL field or a plain text one. Asking visitors for their website could otherwise push a genuine message over the link limit.

= 1.4.0 =
* The hidden honeypot field now has a different name on every site, derived from the site's own secret. Previously every installation used the same name, so a spammer who learned it once could skip that field on every site running this plugin. Nothing to configure, and forms already open in a visitor's browser keep working.
* New **Per-form** settings tab. Guard thresholds used to apply identically to every form on the site, so making a contact form stricter also made the comment form stricter. Thresholds can now be set per form — a comment thread can allow several links while a contact form allows one, and a long application form can require a longer fill time than a comment box. Leave a field blank to use the global value.
* Plugins that protect their own forms through this plugin can register them so they appear on the Per-form tab. A form that does not register is still protected; it uses the global thresholds.
* The duplicate-detection window and the rate-limit window are now settable on the Guards tab. Both were fixed at 60 seconds and could only be changed by editing a file inside the plugin, which an update overwrote. A rate limit of "20 per hour" is now expressible, and a busy comment thread where several people legitimately post a short reply within a minute can use a shorter duplicate window instead of turning the guard off.
* The rate-limit maximum is no longer labelled "per minute", since the window is no longer always a minute.
* Number settings are now range-checked when saved. Previously a value outside a field's range was stored as given, and a negative number was stored as its positive equivalent.

= 1.3.0 =
* The spam log now records every guard that matched a blocked submission, not just the first one. The guard that decided the outcome is still shown on its own line, with any additional matches listed beneath it.
* Fixed: a submission rejected by one guard was recorded as "seen" by the duplicate guard, so a visitor who corrected the problem and resubmitted was refused a second time — told they had submitted a duplicate rather than what was actually wrong.
* Fixed: the rate limit was not counting submissions that another guard had already rejected, which is most of what a spam bot sends. A bot could keep submitting indefinitely without ever reaching the limit, while a legitimate visitor who tripped a guard once did count against it. Rejected attempts now count.
* For developers: other plugins can now register their own guard through the simple_spam_shield_guards filter. A registered guard runs in the pipeline, appears in the log, and gets its own toggle on the Guards tab. A new simple_spam_shield_blocked action fires whenever a submission is blocked. See the readme in the plugin's repository.

= 1.2.1 =
* Fixed: allowlist entries using an IPv6 range (for example 2001:db8::/32) never matched. IPv4 ranges, exact addresses and email rules were unaffected.
* Fixed: rate-limit data left rows behind in the database when the plugin was deleted.
* Fixed: the honeypot guard's field name is no longer presented as configurable, since changing it disabled the guard rather than renaming the field.

= 1.2.0 =
* New Rate limit guard: throttles repeated submissions from the same sender (the logged-in user where there is one, otherwise the connection IP). Off by default.
* New option to also apply WordPress's Disallowed Comment Keys (Settings → Discussion) to every protected form, extending that one blocklist beyond comments to reviews, Jetpack forms, and forms added through the plugin's API.

= 1.1.3 =
* Tested with WordPress 7.1. No functional changes.

= 1.1.2 =
* Renamed to Onsite Spam Guard. The previous name was too generic and overlapped existing plugins in the directory. Your settings and logs are unaffected by the rename.
* Security hardening: the spam-log bulk-delete action now checks the current user's capability directly, in addition to verifying the nonce.

= 1.1.1 =
* Fixed: Jetpack contact form submissions could be wrongly flagged. The plugin inspected everything Jetpack passes its spam filter, which includes site and server metadata — the site address, the referrer, the page permalink, and request headers. Those count as links and text, so a legitimate submission containing no links of its own could still exceed the link limit, and keywords could match against the browser's user-agent string. Only what the visitor actually submitted is inspected now.
* Fixed: the sender's name and email were not read from Jetpack submissions, so the keyword guard never checked them and duplicate detection was less accurate.

= 1.1.0 =
* Settings are now organized into tabs (General, Guards, Allowlist, Logging) to reduce scrolling.
* New setting to control whether all plugin data is removed when the plugin is deleted (on by default).
* Uninstall now removes the plugin's table, options, transients, and scheduled task on every site of a multisite network, not just the main site.

= 1.0.1 =
* simple_spam_shield_check() accepts the hidden honeypot/token/behavioral fields explicitly, so REST/AJAX endpoints (JSON body, empty $_POST) can pass them from the request.
* The time-gate and signature guards skip rather than block when no token is supplied for a custom context, so content-only integrations are not falsely rejected. Built-in comment and review forms still require the token.

= 1.0.0 =
* Initial release.
* Guard pipeline: honeypot, duplicate detection, time gate, signature, link limit, keyword block, and optional behavioral analysis.
* Integrations for WordPress comments, WooCommerce product reviews, and Jetpack contact form blocks.
* Allowlist supporting IPs, CIDR ranges, email addresses, and email domains, with an optional trusted-proxy mode for IP detection.
* Blocked comments and reviews are routed to the spam queue by default (recoverable), with an option to reject them outright instead.
* Database-backed logging with a paginated admin viewer and a configurable auto-purge retention window.
* Public integration API (simple_spam_shield_check / simple_spam_shield_protect_selector / simple_spam_shield_field_markup) so other plugins can protect their own forms.
* Suggested privacy-policy content and a clean uninstall routine.
* Developed by Jerome Wincek, with engineering assistance from Anthropic's Claude.

== Upgrade Notice ==

= 1.9.0 =
Protects WPForms and Fluent Forms, adds a Test a Submission page and a weekly spam count in At a Glance, and runs before Akismet. Reviews now follow their own setting; if you protected comments, your reviews stay protected.

= 1.8.0 =
New checks for sales and lead-generation spam: "Link in a name" blocks straight away; three more start in Log only, so you can see what they would catch first. Also a size limit on the spam log, and an option to keep shortened or no IP addresses.

= 1.7.4 =
Tested with WordPress 7.2. Nothing needs reconfiguring.

= 1.7.3 =
Recommended if a security plugin or your host sends security headers: a strict Content Security Policy made every genuine comment and review be refused. Clear any page cache after updating.

= 1.7.2 =
Recommended for every site using Jetpack contact forms: the hidden honeypot and timing checks were not reaching current Jetpack forms, so a bot's first submission could get through. Clear any page cache after updating.

= 1.7.1 =
Recommended if you use the optional rate limit: it now counts each IPv6 network as one sender. Also makes allowlisted IP addresses match however they are written.

= 1.7.0 =
Adds a review of monitored forms with a one-click Enforce, and read-only access to spam stats for WordPress 6.9+ tools, with no personal data. WP Job Manager listings now allow 10 links instead of 3. Nothing needs reconfiguring.

= 1.6.0 =
Adds monitor mode, for trying changes without blocking anyone, and optional protection for account registration forms. Upgrades the log table; existing entries are kept and nothing needs reconfiguring.

= 1.5.1 =
Recommended for every site that has "Trust proxy headers" turned on. Also makes blocked keywords work in non-Latin scripts, and fixes "Clear all logs" on some servers.

= 1.5.0 =
Adds protection for Contact Form 7, WP Job Manager and BuddyPress private messages. Also fixes link counting: a linked web address whose text is the address itself was counted twice, which could reject ordinary submissions containing four links. Nothing needs reconfiguring.

= 1.3.0 =
Recommended if you use the duplicate or rate-limit guard: both were recording the wrong submissions, which let a bot bypass the rate limit and could refuse a genuine visitor as a duplicate. Upgrades the log table; existing entries are kept and nothing needs reconfiguring.

= 1.2.1 =
Fixes IPv6 allowlist entries being ignored, plus two smaller issues. Recommended if you allowlist by IP range.

= 1.2.0 =
Adds an optional rate-limit guard and an option to reuse WordPress's own Disallowed Comment Keys on every protected form. Both are off by default; nothing changes unless you enable them.

= 1.1.3 =
Compatibility bump for WordPress 7.1. No functional changes.

= 1.1.2 =
Renamed to Onsite Spam Guard, plus a capability check on the spam-log bulk delete. Settings and logs carry over unchanged.

= 1.1.1 =
Fixes legitimate Jetpack contact form submissions being wrongly flagged as spam. Recommended for anyone protecting Jetpack forms.

= 1.1.0 =
Tabbed settings, an option to keep your data on uninstall, and multisite-wide cleanup.

= 1.0.1 =
Adds explicit-field support to the integration API for REST/JSON forms and prevents false rejections for content-only integrations.

= 1.0.0 =
Initial release.
