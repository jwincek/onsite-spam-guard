# Tests

Fast unit and integration tests for Onsite Spam Guard. They run **without a
WordPress install or a database** — `bootstrap.php` stubs the handful of WP
functions the code touches and reuses the plugin's own autoloader.

## Running

```bash
composer test            # all tests
vendor/bin/phpunit --filter TokenTest   # a single test class
```

CI runs the same suite on PHP 8.2, 8.3, and 8.4 (`.github/workflows/ci.yml`).

## Layout

| Area | Files |
| --- | --- |
| The pipeline | `EvaluateAllGuardsTest` — every enabled guard is evaluated, the highest-weight objection is the verdict, and `commit()` runs only on acceptance · `GuardRegistrationTest` — guards registered by other plugins through `simple_spam_shield_guards`, and malformed ones refused · `MonitorModeTest` — monitor mode site-wide and per form · `MonitorReviewTest` — the review of a monitored form and "Enforce this form" · `DecisionsTest` — `Guard_Runner::last_result()`, the verdict stored on each Jetpack response, the owner's decisions counted against it, and what the admin screens say about them · `LogOnlyTest` — guards set to Log only: logged but never blocking, beside the guards that do, and what the log, decisions and abilities make of it |
| Guards, one file each | `HoneypotTest`, `HoneypotFieldNameTest` (the per-site field name), `TimeGateTest`, `NonceTest` (the signature guard), `LinkLimitTest`, `KeywordBlockTest`, `DuplicateTest`, `RateLimitTest`, `BehavioralTest` — each scoring rule and the edges of its band, the threshold (a score at it blocks), a per-form threshold, malformed or non-object data skipped, and today's scores for realistic visitors, pinned (#102) · `StructuralChecksTest` — a link in the name, a sender at the site's own domain, placeholder phone numbers and the site's own address in the message · `ConfigurableWindowsTest` — the duplicate and rate-limit windows |
| Per-form settings | `PerContextConfigTest` — the contexts registry and per-form overrides · `ContextDefaultsTest` — thresholds a context brings with it, and where they sit in the chain |
| Integrations | `CommentsIntegrationTest` — a comment through the real pipeline to the spam queue · `JetpackFormsTest` · `ContactForm7IntegrationTest` · `WPFormsIntegrationTest` — field types mapped, the refusal as WPForms' form error, the commit held until WPForms accepts · `FluentFormsIntegrationTest` — field types mapped, the hidden fields read from the posted form data, the refusal as Fluent Forms' validation exception (or JSON without it), the commit held until Fluent Forms saves the entry and dropped when it's spam · `JobManagerIntegrationTest` · `BuddyPressMessagesTest` · `RegistrationTest` (WordPress, WooCommerce and BuddyPress signup) · `AbilitiesApiTest` — the read-only abilities, including that no personal data leaves |
| Core pieces | `TokenTest` — the signed form token · `RequestTest` — visitor-IP resolution behind trusted proxies · `ProxyDiagnosticsTest` — the proxy verdict, critical behind an unused proxy with the rate limit blocking · `AllowlistTest` · `DatabaseManagerTest` — the prepared filter-clause builder · `LogCapTest` — the log's size limit, and the summaries saying when entries inside their period were deleted · `LogIpTest` — how much of each IP address the log keeps, rewriting entries already logged, Jetpack's forget-IP filter, and the privacy-policy text · `ApiTest` — the public functions in `includes/api.php` · `SettingsLinkTest` · `LifecycleTest` — activation, deactivation and per-site setup on a single site and a network · `AtAGlanceTest` — the week's count in the dashboard's At a Glance box · `SubmissionTestTest` — the Test a Submission page: which checks run, the verdict, judging as an anonymous visitor, and that nothing is logged, announced or spent |

## Smoke test on a real WordPress

The unit tests cannot show the plugin working on any particular WordPress, so
`smoke/run.sh` installs the built package into a real one and checks it there:
an upgrade from the previous release by replacing its files (no reactivation,
no `admin_init`, as an automatic update runs), uninstall, fresh activation, the
admin screens, the guard pipeline, the abilities, every integration with its
host plugin absent, decisions on Jetpack responses (Jetpack's post type and spam
status stood in, the posts and queries real), WooCommerce reviews, the optional behavioral check through real comments, the log's
size limit, comments alongside the real Akismet, WPForms forms through the real
WPForms Lite, Fluent Forms forms through the real Fluent Forms on WordPress 6.5
and later (all installed from WordPress.org, every request they make answered
locally), and a debug log free of errors from the plugin. `smoke/checks.php` holds the assertions for each stage.

CI's `wp-smoke` job runs it at both ends of the claimed range, and between:

- **the declared minimum** (WordPress 6.2 on PHP 8.2), where the Abilities API
  does not exist and the stage asserts nothing registers or fails;
- **WordPress 7.1** (PHP 8.3), which has the Abilities API but not 7.2's
  `required_capabilities` argument, so the abilities must register without
  it; the log scan fails the run on any "called incorrectly" notice;
- **`Tested up to`** (WordPress 7.2 on PHP 8.4), where both abilities must
  register with `manage_options` as their required capability, refuse
  visitors, pass core's output-schema validation and carry no personal data;
- **a multisite network** (WordPress 7.2 on PHP 8.4), where `smoke/multisite.sh`
  runs instead: network activation, each site setting itself up on its first
  request, a deleted subsite's table, network deactivation and uninstall on
  every site.

To run it yourself you need a throwaway WordPress with `WP_DEBUG` and
`WP_DEBUG_LOG` on — **it uninstalls the plugin, dropping its table and
options**:

```bash
bin/build-dist.sh build
tests/smoke/run.sh /path/to/wordpress build/onsite-spam-guard
```

`WP_CLI=/path/wp-cli.phar` selects a WP-CLI other than `wp`, `DEBUG_LOG` points
at a log outside `wp-content/`, and `UPGRADE_FROM` changes the release stage 1
upgrades from. Keep that default at the last release before the newest schema
migration, so the upgrade stage exercises it.

## How the stubs work

`bootstrap.php` defines the WordPress functions the code touches, each guarded by
`function_exists()`, backed by in-memory stores that tests read and write
directly. Reset the ones a test uses in `setUp()`:

| Global (`$GLOBALS['simple_spam_shield_test_…']`) | Backs |
| --- | --- |
| `options` | `get_option()`, `update_option()`, `add_option()`, `delete_option()` |
| `transients`, `transient_expirations` | the transient functions; the expiration each `set_transient()` asked for |
| `caps` | `current_user_can()` for the current user |
| `user_caps`, `users`, `user_id` | `user_can()`, `get_userdata()`, `get_current_user_id()`, and `is_user_logged_in()` (a user ID above 0); `wp_set_current_user()` sets `user_id` |
| `home_url` | `home_url()`; unset, the site is `https://site.test` |
| `filters`, `actions` | `add_filter()` / `apply_filters()` and `add_action()` / `do_action()`: callbacks are recorded and run, in the order added |
| `priorities` | each filter's priority, for `has_filter()` (the priority, or false) and `remove_filter()` (removes it only at that priority), as WordPress's do |
| `doing_it_wrong` | each `_doing_it_wrong()` call, so a test can assert one was raised |
| `log_rows` | rows passed to `$wpdb->insert()` |
| `queries`, `results`, `var`, `row`, `col` | `$wpdb->prepare()` records each query with its arguments; `get_results()`, `get_var()`, `get_row()` and `get_col()` return whatever a test put in `results`, `var`, `row` and `col` |
| `privacy_policy` | `wp_add_privacy_policy_content()`, keyed by plugin name |
| `executed`, `affected` | each SQL string passed to `$wpdb->query()`; what it returns (rows affected) |
| `rand` | what `wp_rand()` returns; unset, it returns its maximum, so a "1 in N" draw never fires |
| `post_meta` | `get_post_meta()`, `update_post_meta()`, `delete_post_meta()`, keyed post ID → key → value |
| `post_types` | `get_post_type()`, keyed by post ID; an ID not in it returns false |
| `did_actions` | `did_action()`: how many times `do_action()` fired each hook. A test can set a count directly, such as `woocommerce_init`, without running the action |
| `multisite`, `large_network`, `sites` | `is_multisite()`, `wp_is_large_network()`, and the site IDs `get_sites()` returns (`[ 1 ]` unset) |
| `blog_id`, `blog_stack` | the current site, which `switch_to_blog()` changes and `restore_current_blog()` restores; `$wpdb->get_blog_prefix()` gives `wp_` for site 1 and `wp_<id>_` otherwise |
| `cron` | `wp_next_scheduled()`, `wp_schedule_event()` and `wp_clear_scheduled_hook()`, keyed site ID → hook → time, as WordPress keeps events per site |
| `wp_queries`, `wp_query_hook` | each `new WP_Query()` records its arguments in `wp_queries`; `found_posts` is whatever the `wp_query_hook` callable returns for them |

`wp_create_nonce()` returns `nonce-<action>`, so a test can predict a link's
nonce. `wp_privacy_anonymize_ip()` is core's own function, copied, so a test sees the
address the plugin would log. `wp_die()` is stubbed to **throw** a `RuntimeException`, so the hard-block path
can be asserted. `WP_Error` mirrors core's interface (`add()`, `has_errors()`,
`get_error_codes()`, `get_error_messages()`, `get_error_data()` …), so code that
builds on an existing error behaves as it does in WordPress. `WP_Post` is a
plain object built from an array (`new WP_Post( [ 'ID' => 5, 'post_type' =>
'feedback' ] )`). For example:

```php
protected function setUp(): void {
    $GLOBALS['simple_spam_shield_test_options'] = [
        'simple_spam_shield_token_secret' => str_repeat( 'k', 64 ),
    ];
}
```

`fixtures/` holds stand-ins for classes another plugin defines, loaded only by
the tests that need them. `fluent-forms-validation-exception.php` mirrors
Fluent Forms' `ValidationException` (a message, a code and the `errors()` it
answers with), so a test can catch the refusal the integration throws. A test
that needs the class to be missing runs in a separate process.

## Adding a test for a new guard

Guards are plain objects — construct one with its slug and config array, set
any options it reads, then assert the return value:

```php
$guard  = new My_Guard( 'my_guard', [ 'threshold' => 5 ] );
$result = $guard->check( [ 'content' => '…' ], 'comment' );

$this->assertTrue( $result );                       // passed
$this->assertInstanceOf( WP_Error::class, $result ); // blocked
```

Cover the blocking path, the passing path, and — if the guard depends on a
JS-injected field — the `'jetpack_form'` context, where it should skip
rather than hard-fail.

If the tested class calls a WP function not yet stubbed, add a guarded
`if ( ! function_exists( … ) )` stub to `bootstrap.php`.

This directory is excluded from the distributed plugin (see `.distignore`).
