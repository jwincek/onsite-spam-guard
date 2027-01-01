# Security policy

## Reporting a vulnerability

Please report security problems privately, through GitHub's private
vulnerability reporting:

**[Report a vulnerability](https://github.com/jwincek/onsite-spam-guard/security/advisories/new)**

That opens a draft security advisory that only you and the maintainer can see.
Please don't report a security problem in a public issue, pull request or
support-forum thread.

Include what you can of:

- the plugin version, and the WordPress and PHP versions;
- what an attacker can do, and what access they need: a visitor, a logged-in
  user with a given role, or an administrator;
- the steps to reproduce it on a fresh test site.

Test only against sites you own or have permission to test. A proof of concept
should show that the problem exists, not cause harm.

If you can't use GitHub, or get no reply, the WordPress.org Plugin Review Team
takes security reports for the plugins it hosts at plugins@wordpress.org.

## What to report privately

- A way past one of the plugin's checks that works on a released version
  whatever the submission says, such as a request that skips the token or
  honeypot check.
- Cross-site scripting, SQL injection, or any other way to run code or reach
  data through the plugin.
- A way to do something your role shouldn't allow, such as reading or clearing
  the spam log, or changing settings, without the `manage_options`
  capability.
- Personal data the plugin stores (IP addresses, user agents, submitted text)
  reachable by someone who shouldn't see it, including through its abilities.

## What to report as an ordinary issue

- Spam a check didn't catch, or a genuine message it refused. That's about how
  the checks are tuned, not a vulnerability.
- Limitations already described in public issues, such as the form token that
  can be reused
  ([#73](https://github.com/jwincek/onsite-spam-guard/issues/73)).

## Supported versions

Security fixes go into a new release of the latest version. Older versions
don't get fixes, so keep the plugin up to date; WordPress can update it
automatically.

## What happens next

The plugin is maintained by one person. Once a report has been read and
reproduced, you'll hear what happens next. When a fix is released, the
advisory is published, crediting you if you'd like, and a CVE can be requested
through GitHub.
