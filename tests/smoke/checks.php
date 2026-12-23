<?php
/**
 * Smoke checks run inside a real WordPress install by tests/smoke/run.sh.
 *
 * Each mode asserts one stage of the plugin's life on a real database and a
 * real request lifecycle — the parts PHPUnit's stubs cannot reach. Run as:
 *
 *   wp eval-file tests/smoke/checks.php <mode> [args]
 *
 * Every failed assertion is reported, and the mode then exits non-zero.
 *
 * @package Onsite_Spam_Guard
 */

use Simple_Spam_Shield\Core\Admin;
use Simple_Spam_Shield\Core\Assets;
use Simple_Spam_Shield\Core\Contexts;
use Simple_Spam_Shield\Core\Database_Manager;
use Simple_Spam_Shield\Core\Decisions;
use Simple_Spam_Shield\Core\Guard_Runner;
use Simple_Spam_Shield\Core\Monitor_Review;
use Simple_Spam_Shield\Core\Proxy_Diagnostics;
use Simple_Spam_Shield\Core\Request;
use Simple_Spam_Shield\Core\Submission_Test;
use Simple_Spam_Shield\Guards\Honeypot;
use Simple_Spam_Shield\Integrations\Comments;
use Simple_Spam_Shield\Integrations\Fluent_Forms;
use Simple_Spam_Shield\Integrations\Jetpack_Forms;
use Simple_Spam_Shield\Integrations\WPForms;

$mode     = $args[0] ?? '';
$failures = 0;

$check = static function ( bool $ok, string $label ) use ( &$failures ): void {
	if ( $ok ) {
		WP_CLI::log( "  ok    {$label}" );
		return;
	}
	++$failures;
	WP_CLI::log( "  FAIL  {$label}" );
};

// The schema version this build expects, without duplicating the constant.
$schema = static function (): string {
	return ( new ReflectionClassConstant( Database_Manager::class, 'DB_VERSION' ) )->getValue();
};

// Spelled out rather than read from Database_Manager: after uninstall the
// plugin's files are gone, so its classes cannot load. 'activation' checks
// the two still agree.
$log_table = $GLOBALS['wpdb']->prefix . 'simple_spam_shield_spam_logs';

$table_exists = static function () use ( $log_table ): bool {
	global $wpdb;
	return $log_table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $log_table ) );
};

$columns = static function () use ( $log_table ): array {
	global $wpdb;
	return $wpdb->get_col( "SHOW COLUMNS FROM {$log_table}" );
};

$latest_row = static function () use ( $log_table ): ?array {
	global $wpdb;
	return $wpdb->get_row( "SELECT guard, guards_matched, outcome, context FROM {$log_table} ORDER BY id DESC LIMIT 1", ARRAY_A );
};

// A comment exactly as the Comments integration normalises one. The token is
// the one the real form markup carries; the honeypot is empty unless filled.
$submission = static function ( string $token, string $honeypot = '' ): array {
	return [
		'content'                            => 'Thanks for the write-up, the second section was useful.',
		'author'                             => 'Smoke Test',
		'email'                              => 'smoke@example.com',
		'simple_spam_shield_website_url'     => $honeypot,
		'simple_spam_shield_form_loaded'     => $token,
		'simple_spam_shield_behavioral_data' => '',
	];
};

// A visitor address from the documentation range, so no allowlist matches.
$_SERVER['REMOTE_ADDR'] = '192.0.2.10';

// Set up the request as wp-admin/admin.php does for a plugin page, so core
// functions the page calls see what a real page load gives them. A CLI
// request has no host, no page and no screen. Needs WP_ADMIN defined before
// WordPress loads (run.sh passes it for the modes that render pages).
$open_page = static function ( string $page ): void {
	$GLOBALS['pagenow']     = 'admin.php';
	$GLOBALS['plugin_page'] = $page;
	$_GET['page']           = $page;
	$_SERVER['HTTP_HOST']   = (string) wp_parse_url( home_url(), PHP_URL_HOST );
	$_SERVER['REQUEST_URI'] = '/wp-admin/admin.php?page=' . $page;
	$GLOBALS['hook_suffix'] = (string) get_plugin_page_hook( $page, 'admin.php' );
	set_current_screen();
};

// The admin request every page-rendering mode needs: an administrator, the
// settings registered and the menu built.
$as_admin = static function (): void {
	require_once ABSPATH . 'wp-admin/includes/admin.php';
	$admins = get_users( [ 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ] );
	wp_set_current_user( (int) ( $admins[0] ?? 0 ) );
	do_action( 'admin_init' );
	do_action( 'admin_menu' );
};

// Answers every outgoing request this process makes, so none leaves the
// machine, and records each URL. WordPress.org's update and version checks
// get an empty answer: refused, WordPress 6.2 raises a PHP warning that the
// log scan would fail on. Everything else is refused.
$requests        = [];
$answer_requests = static function () use ( &$requests ): void {
	add_filter(
		'pre_http_request',
		static function ( $pre, $args, $url ) use ( &$requests ) {
			$requests[] = (string) $url;

			if ( 'api.wordpress.org' !== wp_parse_url( (string) $url, PHP_URL_HOST ) ) {
				return new WP_Error( 'osg_smoke_offline', 'Answered by the smoke test.' );
			}

			return [
				'headers'  => [],
				'body'     => wp_json_encode( [ 'plugins' => [], 'themes' => [], 'translations' => [], 'no_update' => [], 'offers' => [] ] ),
				'response' => [
					'code'    => 200,
					'message' => 'OK',
				],
				'cookies'  => [],
				'filename' => null,
			];
		},
		10,
		3
	);
};

switch ( $mode ) {
	/*
	 * An update replaces the files and fires no activation hook, and an
	 * automatic one runs from WP-Cron, where admin_init does not fire. This
	 * request is the same: no activation, no admin_init.
	 */
	case 'upgrade':
		$from = $args[1] ?? '';
		$check( '' !== $from && $from !== $schema(), "the previous release had an older schema ({$from}, now {$schema()})" );
		$check( 0 === did_action( 'admin_init' ), 'admin_init has not fired in this request' );
		$check( $schema() === get_option( 'simple_spam_shield_db_version' ), "the table was upgraded to {$schema()} without admin_init" );
		$check( in_array( 'outcome', $columns(), true ), 'the upgraded table has the outcome column' );

		$verdict = Guard_Runner::run( $submission( '', 'https://spam.example/' ), 'comment' );
		$row     = $latest_row();
		$check( is_wp_error( $verdict ), 'spam submitted straight after the update is blocked' );
		$check( null !== $row && 'blocked' === $row['outcome'], 'and the block is logged' );

		// Set by run.sh on the previous release, before the update.
		$check( (bool) get_option( 'simple_spam_shield_protect_woo_reviews' ), 'reviews, checked as comments before 1.9.0, are still protected' );
		$check( '7' === (string) get_option( 'simple_spam_shield_link_limit_max__woo_review' ), 'a comment override the reviews lacked was copied to them' );
		$check( '20' === (string) get_option( 'simple_spam_shield_rate_limit_max__woo_review' ), 'a review override already set was kept' );
		break;

	case 'activation':
		$check( Database_Manager::table_name() === $log_table, 'the log table name matches Database_Manager' );
		$check( $table_exists(), 'activation creates the log table' );
		$check( $schema() === get_option( 'simple_spam_shield_db_version' ), "at schema {$schema()}" );
		$check( (bool) get_option( 'simple_spam_shield_enabled' ), 'protection is on by default' );
		$check( false !== wp_next_scheduled( 'simple_spam_shield_purge_logs' ), 'the log-retention purge is scheduled' );
		break;

	/*
	 * run.sh defines WP_ADMIN before WordPress loads, so is_admin() was true
	 * on plugins_loaded and Admin::init() ran. The rest of an admin request is
	 * set up here. Not WP-CLI's --context=admin: on WordPress 7.x its
	 * bootstrap raises warnings in wp-admin/includes/menu.php with no plugin
	 * active at all, which the log scan cannot tell from the plugin's own.
	 */
	case 'admin':
		global $wp_registered_settings;

		$check( is_admin() && false !== has_action( 'admin_init', [ Admin::class, 'register_settings' ] ), 'Admin::init() ran on plugins_loaded' );

		require_once ABSPATH . 'wp-admin/includes/admin.php';
		$admins = get_users( [ 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ] );
		wp_set_current_user( (int) ( $admins[0] ?? 0 ) );
		do_action( 'admin_init' );
		$check( isset( $wp_registered_settings['simple_spam_shield_monitor_mode'] ), 'settings register on admin_init' );

		do_action( 'admin_menu' );
		$check( '' !== (string) menu_page_url( 'onsite-spam-guard', false ), 'the admin menu is registered' );

		$row = apply_filters( 'plugin_action_links_' . plugin_basename( SIMPLE_SPAM_SHIELD_FILE ), [ 'deactivate' => '' ] );
		$check( is_array( $row ) && 'settings' === array_key_first( $row ) && str_contains( $row['settings'], 'page=onsite-spam-guard' ), 'the Plugins screen row links to Settings first' );

		$open_page( 'onsite-spam-guard' );
		ob_start();
		Admin::render_settings_page();
		$settings = (string) ob_get_clean();
		$check( str_contains( $settings, 'simple_spam_shield_monitor_mode' ), 'the settings page renders its fields' );
		$check( 1 === preg_match( '/name="simple_spam_shield_placeholder_phone_log_only" value="1"\s+checked/', $settings ) && 1 === preg_match( '/name="simple_spam_shield_name_url_log_only" value="1"\s+>/', $settings ), 'the Guards tab shows each check\'s Log only setting, on for the checks that start on trial' );
		$check( str_contains( $settings, 'Nothing logged yet' ), 'and what a check on trial has caught so far' );
		$check( 1 === preg_match( '/name="simple_spam_shield_log_ip" value="full"\s+checked/', $settings ), 'the Logging tab offers the IP address setting, at full by default' );
		$wide = static fn( string $name ): bool => 1 === preg_match( '/name="' . preg_quote( $name, '/' ) . '"[^>]*class="[^"]*onsite-spam-guard-wide-number/', $settings );
		$check( $wide( Database_Manager::MAX_ENTRIES_KEY ) && $wide( 'simple_spam_shield_duplicate_window_seconds' ) && $wide( Contexts::option( 'simple_spam_shield_duplicate_window_seconds', 'comment' ) ) && ! $wide( 'simple_spam_shield_time_gate_seconds' ), 'number fields whose range runs past four digits are wide enough to show it' );

		$open_page( 'onsite-spam-guard-spam-logs' );
		ob_start();
		Admin::render_logs_page();
		$logs = (string) ob_get_clean();
		$check( str_contains( $logs, 'wp-list-table' ), 'the spam log page renders its table' );

		// Test a Submission (#59): a verdict, with nothing logged or recorded.
		global $wpdb;
		$check( '' !== (string) menu_page_url( Submission_Test::PAGE, false ), 'the Test a Submission page is registered' );
		$count_rows = static fn(): int => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$log_table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows_were  = $count_rows();
		$stored     = static fn(): int => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_simple\\_spam\\_shield\\_%'" );
		$transients = $stored();
		$open_page( Submission_Test::PAGE );
		$_POST    = [
			'simple_spam_shield_test' => 'Test',
			'_wpnonce'                => wp_create_nonce( 'simple_spam_shield_test_submission' ),
			'context'                 => 'comment',
			'author'                  => 'Smoke Test',
			'email'                   => 'smoke@example.com',
			'phone'                   => '',
			'content'                 => 'Cheap viagra, today only.',
			'ip'                      => '',
		];
		$_REQUEST = $_POST;
		ob_start();
		Submission_Test::render_page();
		$tested   = (string) ob_get_clean();
		$_POST    = [];
		$_REQUEST = [];
		$check( str_contains( $tested, 'Would be blocked by Blocked keywords on WordPress comments.' ) && str_contains( $tested, 'simple-spam-shield-test-untested' ), 'Test a Submission says which check would block a message, and which checks it cannot test' );
		$check( $rows_were === $count_rows() && $transients === $stored(), 'and logs and records nothing' );

		// The checks see the message as a visitor sent it. kses would remove
		// these tag-shaped links and the link limit would pass the message.
		$_POST    = [
			'simple_spam_shield_test' => 'Test',
			'_wpnonce'                => wp_create_nonce( 'simple_spam_shield_test_submission' ),
			'context'                 => 'comment',
			'author'                  => '',
			'email'                   => '',
			'phone'                   => '',
			'content'                 => 'Visit <https://a.example> <https://b.example> <https://c.example> <https://d.example>',
			'ip'                      => '',
		];
		$_REQUEST = $_POST;
		ob_start();
		Submission_Test::render_page();
		$tested   = (string) ob_get_clean();
		$_POST    = [];
		$_REQUEST = [];
		$check( 1 === preg_match( '/<tr class="simple-spam-shield-test-objects">\s*<td>[^<]*Link/', $tested ), 'Test a Submission sees links written as <https://…>, as a real comment would' );

		$entry = Database_Manager::insert(
			[
				'guard'          => 'keyword_block',
				'guards_matched' => 'keyword_block',
				'context'        => 'jetpack_form',
				'reason'         => 'Submission rejected — contains blocked content.',
				'content'        => 'Smoke: a logged message about poker',
				'ip_address'     => '192.0.2.10',
			]
		);
		$open_page( 'onsite-spam-guard-spam-logs' );
		ob_start();
		Admin::render_logs_page();
		$logs = (string) ob_get_clean();
		$check( str_contains( $logs, 'page=' . Submission_Test::PAGE . '&#038;entry=' . (int) $entry ), "each log entry links to a test of it" );
		wp_parse_str( (string) wp_parse_url( Submission_Test::entry_url( (int) $entry ), PHP_URL_QUERY ), $_GET );
		$open_page( Submission_Test::PAGE );
		ob_start();
		Submission_Test::render_page();
		$prefilled = (string) ob_get_clean();
		$_GET      = [];
		$check( str_contains( $prefilled, 'Smoke: a logged message about poker</textarea>' ) && 1 === preg_match( '/<option value="jetpack_form"\s+selected/', $prefilled ) && str_contains( $prefilled, 'value="192.0.2.10"' ), 'which opens the test filled in from the entry' );

		// With the log keeping shortened addresses, the logged one isn't the
		// sender's, so it is left out. A filter, not the setting: saving the
		// setting would shorten every address already logged.
		$shortened = static fn() => 'shortened';
		add_filter( 'pre_option_simple_spam_shield_log_ip', $shortened );
		wp_parse_str( (string) wp_parse_url( Submission_Test::entry_url( (int) $entry ), PHP_URL_QUERY ), $_GET );
		ob_start();
		Submission_Test::render_page();
		$prefilled = (string) ob_get_clean();
		$_GET      = [];
		remove_filter( 'pre_option_simple_spam_shield_log_ip', $shortened );
		$check( ! str_contains( $prefilled, 'value="192.0.2.10"' ) && str_contains( $prefilled, 'the IP address is left blank' ), 'but leaves the IP address out when the log keeps shortened ones' );
		$wpdb->delete( $log_table, [ 'id' => (int) $entry ] );

		$tests  = apply_filters( 'site_status_tests', [ 'direct' => [], 'async' => [] ] );
		$health = isset( $tests['direct']['onsite_spam_guard_trusted_proxy'] )
			? call_user_func( $tests['direct']['onsite_spam_guard_trusted_proxy']['test'] )
			: [];
		$check( in_array( $health['status'] ?? '', [ Proxy_Diagnostics::GOOD, Proxy_Diagnostics::RECOMMENDED, Proxy_Diagnostics::CRITICAL ], true ), 'the Site Health test runs' );

		// Behind a proxy the plugin is not using, every visitor shares one
		// address: with the rate limit blocking, that is critical (#61).
		$proxy_test   = $tests['direct']['onsite_spam_guard_trusted_proxy']['test'] ?? null;
		$rate_was     = get_option( 'simple_spam_shield_rate_limit_enabled', null );
		$log_only_was = get_option( 'simple_spam_shield_rate_limit_log_only', null );
		$trust_was    = get_option( 'simple_spam_shield_trust_proxy', null );
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.9';
		update_option( 'simple_spam_shield_trust_proxy', false );
		update_option( 'simple_spam_shield_rate_limit_enabled', true );
		update_option( 'simple_spam_shield_rate_limit_log_only', false );
		$blocking = $proxy_test ? call_user_func( $proxy_test ) : [];
		update_option( 'simple_spam_shield_rate_limit_log_only', true );
		$logging = $proxy_test ? call_user_func( $proxy_test ) : [];
		update_option( 'simple_spam_shield_rate_limit_enabled', false );
		$off = $proxy_test ? call_user_func( $proxy_test ) : [];
		unset( $_SERVER['HTTP_X_FORWARDED_FOR'] );
		foreach ( [ 'simple_spam_shield_rate_limit_enabled' => $rate_was, 'simple_spam_shield_rate_limit_log_only' => $log_only_was, 'simple_spam_shield_trust_proxy' => $trust_was ] as $option => $was ) {
			null === $was ? delete_option( $option ) : update_option( $option, $was );
		}
		$check(
			Proxy_Diagnostics::CRITICAL === ( $blocking['status'] ?? '' ) && Proxy_Diagnostics::RECOMMENDED === ( $logging['status'] ?? '' ) && Proxy_Diagnostics::RECOMMENDED === ( $off['status'] ?? '' ),
			sprintf( 'behind an unused proxy, Site Health is critical with the rate limit blocking, and recommended with it logging only or off (%s, %s, %s)', $blocking['status'] ?? '-', $logging['status'] ?? '-', $off['status'] ?? '-' )
		);

		// The week's count in the dashboard's At a Glance box (#60).
		$glance = apply_filters( 'dashboard_glance_items', [] );
		$lines  = is_array( $glance ) ? array_values( array_filter( $glance, static fn( $item ): bool => 1 === preg_match( '/\\d[\\d,.]* blocked as spam this week/', (string) $item ) ) ) : [];
		$check( 1 === count( $lines ) && str_contains( $lines[0], 'page=onsite-spam-guard-spam-logs&#038;filter_outcome=blocked' ), 'At a Glance shows the week\'s blocked count, linked to the log' );
		break;

	case 'guards':
		// The field markup every protected form carries. Its token is signed
		// at issue, and the time gate refuses it for its first 3 seconds.
		$markup = Assets::field_markup();
		preg_match( '/name="simple_spam_shield_form_loaded" value="([^"]+)"/', $markup, $token );
		$token = $token[1] ?? '';
		$check( '' !== $token && str_contains( $markup, 'name="' . Honeypot::field_name() . '"' ), 'the form markup carries a token and the honeypot field' );
		sleep( 4 );

		$check( true === Guard_Runner::run( $submission( $token ), 'comment' ), 'a genuine comment is accepted' );

		$verdict = Guard_Runner::run( $submission( $token, 'https://spam.example/' ), 'comment' );
		$row     = $latest_row();
		$check( is_wp_error( $verdict ), 'a comment with the honeypot filled is blocked' );
		$check( null !== $row && 'honeypot' === $row['guard'] && 'blocked' === $row['outcome'], 'and logged as a honeypot block' );

		update_option( 'simple_spam_shield_monitor_mode', true );
		$verdict = Guard_Runner::run( $submission( $token, 'https://spam.example/other' ), 'comment' );
		$row     = $latest_row();
		$review  = Monitor_Review::summary( 'comment' );
		update_option( 'simple_spam_shield_monitor_mode', false );
		$check( true === $verdict, 'in monitor mode the same spam is let through' );
		$check( null !== $row && 'monitored' === $row['outcome'], 'and logged as monitored' );
		$check( null !== $review['since'] && [ 'honeypot' => 1 ] === $review['by_guard'], 'the monitor review counts it, timed from when monitoring began' );
		$check( false === get_option( Monitor_Review::SINCE ), 'turning monitor mode off clears its start time' );

		// One form monitored on its own, then enforced from its review.
		// Not $mode: that names the stage, for the failure message.
		$form_mode = Contexts::option( 'simple_spam_shield_monitor_mode', 'comment' );
		$since     = Contexts::option( Monitor_Review::SINCE, 'comment' );
		update_option( $form_mode, 'monitor' );
		$check( is_numeric( get_option( $since ) ), 'monitoring one form records when it began' );
		Monitor_Review::enforce( 'comment' );
		$check( 'enforce' === get_option( $form_mode ) && false === get_option( $since ), 'enforcing it from the review stores enforce and clears the start time' );
		delete_option( $form_mode );

		// Checks on trial (#75). Activation stored each check's defaults.
		$check( (bool) get_option( Guard_Runner::log_only_option( 'placeholder_phone' ) ) && false === (bool) get_option( Guard_Runner::log_only_option( 'name_url' ) ), 'activation puts the new checks on trial, except the link-in-a-name check' );
		$verdict = Guard_Runner::run( array_merge( $submission( $token ), [ 'content' => 'Please call me back on 2102102101.' ] ), 'comment' );
		$row     = $latest_row();
		$check( true === $verdict, 'a placeholder phone number, checked on trial, is let through' );
		$check( null !== $row && 'log_only' === $row['outcome'] && 'placeholder_phone' === $row['guard'], 'and logged as log only' );

		// The rest add blocked rows the abilities stage would count; remove them.
		global $wpdb;
		$kept = (int) $wpdb->get_var( "SELECT MAX(id) FROM {$log_table}" );
		update_option( Guard_Runner::log_only_option( 'placeholder_phone' ), false );
		$verdict = Guard_Runner::run( array_merge( $submission( $token ), [ 'content' => 'Or try 3103103101 instead.' ] ), 'comment' );
		update_option( Guard_Runner::log_only_option( 'placeholder_phone' ), true );
		$check( is_wp_error( $verdict ) && 'placeholder_phone' === ( $latest_row()['guard'] ?? '' ), 'switched to blocking, the same check blocks' );

		$verdict = Guard_Runner::run( array_merge( $submission( $token ), [ 'author' => 'https://seo.example', 'content' => 'A third comment.' ] ), 'comment' );
		$check( is_wp_error( $verdict ) && 'name_url' === ( $latest_row()['guard'] ?? '' ), 'a link in the name is blocked from the start' );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$log_table} WHERE id > %d", $kept ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// IP addresses in the log (#77). Choosing to keep less rewrites the
		// entries already logged, so this works on its own two rows and
		// restores the earlier ones' addresses afterwards.
		$earlier = $wpdb->get_results( "SELECT id, ip_address FROM {$log_table}" );
		Guard_Runner::run( $submission( $token, 'https://spam.example/ip-1' ), 'comment' );
		// get_col() reports an empty string as null; strval() puts it back.
		$ips = static fn(): array => array_map( 'strval', $wpdb->get_col( $wpdb->prepare( "SELECT ip_address FROM {$log_table} WHERE id > %d ORDER BY id", $kept ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$check( [ '192.0.2.10' ] === $ips(), 'by default the log keeps the full address' );

		update_option( Request::LOG_IP_OPTION, Request::LOG_IP_SHORTENED );
		Guard_Runner::run( $submission( $token, 'https://spam.example/ip-2' ), 'comment' );
		$check( [ '192.0.2.0', '192.0.2.0' ] === $ips(), 'choosing shortened addresses shortens new entries and the ones already logged' );

		update_option( Request::LOG_IP_OPTION, Request::LOG_IP_NONE );
		$check( [ '', '' ] === $ips(), 'choosing none clears them' );

		delete_option( Request::LOG_IP_OPTION );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$log_table} WHERE id > %d", $kept ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( $earlier as $row ) {
			$wpdb->update( $log_table, [ 'ip_address' => $row->ip_address ], [ 'id' => $row->id ] );
		}
		break;

	/*
	 * None of the host plugins is installed. Every integration's init() has
	 * already run on plugins_loaded; running each again here makes that
	 * explicit rather than implied by the request not having died.
	 */
	case 'integrations':
		$hosts = [
			'WooCommerce'    => class_exists( 'WooCommerce' ),
			'Jetpack'        => class_exists( 'Jetpack' ),
			'Contact Form 7' => defined( 'WPCF7_VERSION' ),
			'WPForms'        => defined( 'WPFORMS_VERSION' ),
			'Fluent Forms'   => defined( 'FLUENTFORM_VERSION' ),
			'WP Job Manager' => class_exists( 'WP_Job_Manager' ),
			'BuddyPress'     => function_exists( 'buddypress' ),
		];
		$check( ! in_array( true, $hosts, true ), 'no host plugin is active (' . implode( ', ', array_keys( $hosts ) ) . ')' );

		foreach ( [ 'Comments', 'WooCommerce', 'Jetpack_Forms', 'Job_Manager', 'Contact_Form_7', 'WPForms', 'Fluent_Forms', 'BuddyPress_Messages', 'Registration', 'Abilities_API' ] as $integration ) {
			call_user_func( [ "Simple_Spam_Shield\\Integrations\\{$integration}", 'init' ] );
			$check( true, "{$integration}::init() runs without its host" );
		}
		$check( false !== has_filter( 'preprocess_comment' ), 'comment protection is hooked' );

		// comment_form() prints the fields inside the form, once, even though
		// Comments::init() has now registered the callback twice. A fresh
		// install's first post has comments open.
		$first = get_posts( [ 'numberposts' => 1, 'orderby' => 'ID', 'order' => 'ASC' ] );
		ob_start();
		comment_form( [], $first ? $first[0]->ID : 0 );
		$form = (string) ob_get_clean();
		$end  = strrpos( $form, '</form>' );
		$at   = strpos( $form, 'name="simple_spam_shield_form_loaded"' );
		$check( 1 === substr_count( $form, 'name="simple_spam_shield_form_loaded"' ) && 1 === substr_count( $form, 'onsite-spam-guard-hp-wrap' ), 'the comment form carries the honeypot and token once' );
		$check( false !== $at && false !== $end && $at < $end, 'inside the form' );
		break;

	/*
	 * The abilities exist from WordPress 6.9. Below that, registration must
	 * do nothing and break nothing; from 6.9, both abilities must register,
	 * refuse visitors, pass core's own output validation, and carry none of
	 * the personal data the log holds. Runs after 'guards', so the log has
	 * a blocked and a monitored entry from the smoke visitor.
	 */
	case 'abilities':
		if ( ! function_exists( 'wp_get_ability' ) ) {
			$check( true, 'no Abilities API in WordPress ' . get_bloginfo( 'version' ) . ': nothing registered, nothing failed' );
			break;
		}

		$names = [ 'onsite-spam-guard/stats', 'onsite-spam-guard/recent-blocks' ];
		foreach ( $names as $name ) {
			$check( null !== wp_get_ability( $name ), "{$name} is registered" );
		}

		// WordPress 7.2 takes the capability as data. Earlier versions are not
		// given it: they would report it as a mistake, which the log scan
		// at the end of the run fails on.
		if ( method_exists( wp_get_ability( $names[0] ), 'get_required_capabilities' ) ) {
			foreach ( $names as $name ) {
				$check( [ 'manage_options' ] === wp_get_ability( $name )->get_required_capabilities(), "{$name} declares manage_options as its required capability" );
			}
		}

		wp_set_current_user( 0 );
		$check( is_wp_error( wp_get_ability( $names[0] )->execute() ), 'a visitor is refused' );

		$admins = get_users( [ 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ] );
		wp_set_current_user( (int) ( $admins[0] ?? 0 ) );

		// The summary is cached for 15 minutes and logging does not clear it.
		// The spam log page cached it in 'admin', before anything was logged.
		Database_Manager::flush_stats();
		$stats = wp_get_ability( $names[0] )->execute();
		$check( is_array( $stats ) && 1 === $stats['blocked'] && 1 === $stats['monitored'] && 1 === $stats['log_only'], 'stats passes core output validation and counts the log' );

		$recent = wp_get_ability( $names[1] )->execute( [ 'limit' => 5 ] );
		$check( is_array( $recent ) && 3 === count( $recent['entries'] ), 'recent-blocks passes core output validation and lists the log' );
		$check( is_array( $recent ) && in_array( 'log_only', array_column( $recent['entries'], 'outcome' ), true ), 'including the entry from a check on trial' );

		$flat = (string) wp_json_encode( $recent );
		$check( ! str_contains( $flat, '192.0.2.10' ) && ! str_contains( $flat, 'smoke@example.com' ) && ! str_contains( $flat, 'second section' ), 'and carries no IP address, email or submitted text' );

		$run = rest_do_request( new WP_REST_Request( 'GET', '/wp-abilities/v1/abilities/onsite-spam-guard/stats/run' ) );
		$check( 200 === $run->get_status(), 'stats runs over REST' );
		break;

	/*
	 * Jetpack isn't installed, so this stands in for it the way Jetpack
	 * behaves: the same post type and spam status, the spam filter, then the
	 * response saved and grunion_after_feedback_post_inserted fired. The
	 * owner's decisions are real post updates, and the monitored review's
	 * counts are real queries. The responses are left for 'uninstalled' to
	 * check their meta is removed.
	 */
	case 'decisions':
		register_post_type( Jetpack_Forms::POST_TYPE, [ 'public' => false ] );
		register_post_status( 'spam', [ 'public' => false, 'exclude_from_search' => true, 'protected' => true ] );

		// Another visitor than 'guards' used, so its duplicate and rate-limit
		// state doesn't carry over.
		$_SERVER['REMOTE_ADDR'] = '192.0.2.20';
		preg_match( '/name="simple_spam_shield_form_loaded" value="([^"]+)"/', Assets::field_markup(), $token );
		sleep( 4 );

		$respond = static function ( string $message, string $honeypot = '' ) use ( $token ): array {
			$_POST = [
				'simple_spam_shield_form_loaded' => $token[1] ?? '',
				Honeypot::field_name()           => $honeypot,
			];
			$is_spam = (bool) apply_filters( 'jetpack_contact_form_is_spam', false, [ 'comment_content' => $message, 'comment_author' => 'Smoke Test', 'comment_author_email' => 'smoke@example.com' ] );
			$id      = wp_insert_post( [ 'post_type' => Jetpack_Forms::POST_TYPE, 'post_status' => $is_spam ? 'spam' : 'publish', 'post_title' => 'Smoke response', 'post_content' => $message ] );
			do_action( 'grunion_after_feedback_post_inserted', $id, [], $is_spam, [] );
			return [ $id, $is_spam ];
		};
		$move = static function ( int $id, string $status ): void {
			wp_update_post( [ 'ID' => $id, 'post_status' => $status ] );
		};

		[ $blocked, $is_spam ] = $respond( 'Blocked response from the smoke test.', 'https://spam.example/' );
		$check( $is_spam && 'blocked' === get_post_meta( $blocked, Decisions::META_VERDICT, true ) && str_contains( (string) get_post_meta( $blocked, Decisions::META_GUARDS, true ), 'honeypot' ), 'a blocked response carries its verdict and the guards that objected' );

		[ $passed, $is_spam ] = $respond( 'Genuine response from the smoke test.' );
		$check( ! $is_spam && 'passed' === get_post_meta( $passed, Decisions::META_VERDICT, true ), 'a genuine response carries a passed verdict' );

		$untested = wp_insert_post( [ 'post_type' => Jetpack_Forms::POST_TYPE, 'post_status' => 'publish', 'post_title' => 'Smoke preview response' ] );
		do_action( 'grunion_after_feedback_post_inserted', $untested, [], false, [] );
		$check( '' === get_post_meta( $untested, Decisions::META_VERDICT, true ), 'a response saved without a check (a form preview) carries none' );

		$move( $blocked, 'publish' );
		$move( $passed, 'spam' );
		$move( $passed, 'publish' );
		$move( $untested, 'spam' );
		$totals = Decisions::totals();
		$counts = $totals['counts']['jetpack_form'] ?? [];
		$check( 1 === ( $counts['blocked']['not_spam'] ?? 0 ) && 1 === ( $totals['guards']['honeypot']['not_spam'] ?? 0 ), 'moving a blocked response to the inbox counts a false positive' );
		$check( 0 === ( $counts['passed']['spam'] ?? 0 ) && 1 === ( $counts['passed']['not_spam'] ?? 0 ), 'changing one\'s mind moves the count rather than adding one' );
		$decided = array_sum( array_map( 'array_sum', Decisions::by_verdict() ) );
		$check( null !== $totals['since'] && 2 === $decided && '' === get_post_meta( $untested, Decisions::META_DECISION, true ), 'a response without a verdict counts nothing' );

		// A form monitored on its own: the review counts decisions on the
		// responses it would have blocked, from when monitoring began.
		$form_mode = Contexts::option( 'simple_spam_shield_monitor_mode', Jetpack_Forms::CONTEXT );
		update_option( $form_mode, 'monitor' );
		[ $monitored, $is_spam ] = $respond( 'Monitored response from the smoke test.', 'https://spam.example/monitored' );
		$check( ! $is_spam && 'monitored' === get_post_meta( $monitored, Decisions::META_VERDICT, true ), 'a monitored response is let through and says so' );
		$move( $monitored, 'spam' );
		$decided = Decisions::monitored( Jetpack_Forms::CONTEXT, Monitor_Review::since( Jetpack_Forms::CONTEXT ) );
		$check( [ 'responses' => 1, 'spam' => 1, 'not_spam' => 0 ] === $decided, 'the monitored review queries its decisions' . ( $decided === null ? '' : ' (' . wp_json_encode( $decided ) . ')' ) );
		ob_start();
		Monitor_Review::render( Jetpack_Forms::CONTEXT );
		$check( str_contains( (string) ob_get_clean(), 'Of the 1 saved response it would have blocked, you marked 1 as spam and 0 as not spam.' ), 'and the review says so' );
		delete_option( $form_mode );
		$_POST = [];
		break;

	/*
	 * The log keeps the newest entries up to its limit, set very low here.
	 * Then the Spam Logs screen counts from when the log is complete and says
	 * why, and clearing the log makes it complete again.
	 */
	case 'log-cap':
		global $wpdb;
		update_option( Database_Manager::MAX_ENTRIES_KEY, 5 );
		for ( $i = 1; $i <= 30; $i++ ) {
			Database_Manager::insert( [ 'guard' => 'honeypot', 'context' => 'comment', 'reason' => "Smoke flood {$i}" ] );
		}
		// What the daily purge does, after any trims the inserts drew.
		Database_Manager::trim_to_cap();
		$kept = $wpdb->get_col( "SELECT reason FROM {$log_table} ORDER BY id ASC" );
		$check( [ 'Smoke flood 26', 'Smoke flood 27', 'Smoke flood 28', 'Smoke flood 29', 'Smoke flood 30' ] === $kept, 'the log keeps only its newest entries, up to the limit' . ( 5 === count( $kept ) ? '' : ' (kept ' . count( $kept ) . ')' ) );

		$capped = (int) get_option( Database_Manager::CAPPED_THROUGH_KEY );
		$stats  = Database_Manager::get_stats();
		$check( $capped > time() - 60 && $capped <= time(), 'and records when the newest deleted entry was logged' );
		$check( 'cap' === $stats['partial'] && $capped === $stats['complete_since'] && 5 === $stats['week_total'], 'the 7-day summary counts from then' );

		$as_admin();
		$open_page( 'onsite-spam-guard-spam-logs' );
		ob_start();
		Admin::render_logs_page();
		$logs = (string) ob_get_clean();
		$check( str_contains( $logs, 'Blocked since ' ) && str_contains( $logs, 'its limit of 5 entries' ), 'and the Spam Logs screen says so' );
		// These entries carry no address, as "Keep no address" (#77) leaves them.
		$check( 1 === preg_match( '/column-ip_address[^>]*>\s*—\s*</u', $logs ), 'an entry without an address shows a dash, not a blank cell' );

		$open_page( 'onsite-spam-guard' );
		ob_start();
		Admin::render_settings_page();
		$check( str_contains( (string) ob_get_clean(), 'name="' . Database_Manager::MAX_ENTRIES_KEY . '"' ), 'the limit is on the Logging tab' );

		Database_Manager::delete_all();
		$check( false === get_option( Database_Manager::CAPPED_THROUGH_KEY ) && '' === Database_Manager::get_stats()['partial'], 'clearing the log makes the summary complete again' );
		delete_option( Database_Manager::MAX_ENTRIES_KEY );
		break;

	/*
	 * WooCommerce product reviews (#90), with WooCommerce stood in: its
	 * `product` post type, and its woocommerce_init action, when the
	 * WooCommerce integration registers. Reviews and comments go through
	 * wp_new_comment(), as the forms' do. run.sh runs this twice: as
	 * `reviews`, and as `reviews-only` with comment protection already off
	 * when the plugin loaded, so only the WooCommerce integration registered
	 * the check.
	 */
	case 'reviews':
	case 'reviews-only':
		global $wpdb;
		register_post_type( 'product', [ 'public' => true ] );
		do_action( 'woocommerce_init' );
		// Every comment comes from one address; core's flood check would
		// refuse all but the first.
		add_filter( 'wp_is_comment_flood', '__return_false', 99 );

		$kept    = (int) $wpdb->get_var( "SELECT COALESCE( MAX(id), 0 ) FROM {$log_table}" );
		$product = (int) wp_insert_post(
			[
				'post_type'      => 'product',
				'post_title'     => 'Smoke: a product',
				'post_status'    => 'publish',
				'comment_status' => 'open',
			]
		);
		$post    = (int) wp_insert_post(
			[
				'post_title'     => 'Smoke: a post',
				'post_status'    => 'publish',
				'comment_status' => 'open',
			]
		);
		preg_match( '/name="simple_spam_shield_form_loaded" value="([^"]+)"/', Assets::field_markup(), $token );
		$token = $token[1] ?? '';
		sleep( 4 );

		$made    = [];
		$n       = 0;
		$comment = static function ( int $on, string $honeypot = '' ) use ( $token, &$made, &$n ): string {
			++$n;
			$_POST = [
				Honeypot::field_name()               => $honeypot,
				'simple_spam_shield_form_loaded'     => $token,
				'simple_spam_shield_behavioral_data' => '',
			];
			$id    = wp_new_comment(
				[
					'comment_post_ID'      => $on,
					'comment_author'       => 'Smoke Test',
					'comment_author_email' => 'smoke@example.com',
					'comment_author_url'   => '',
					'comment_content'      => "Smoke review or comment number {$n}.",
					'comment_type'         => 'comment',
					'comment_parent'       => 0,
					'user_id'              => 0,
				],
				true
			);
			$_POST = [];
			if ( is_wp_error( $id ) ) {
				return 'error: ' . $id->get_error_code();
			}
			$made[] = (int) $id;
			return (string) wp_get_comment_status( (int) $id );
		};
		$spam = 'https://spam.example/';

		if ( 'reviews-only' === $mode ) {
			$check( 0 === has_filter( 'preprocess_comment', [ Comments::class, 'check_comment' ] ), 'with comment protection off, the WooCommerce integration registers the check' );
			$review = $comment( $product, $spam );
			$check( 'spam' === $review && 'woo_review' === ( $latest_row()['context'] ?? '' ), "so a spam review is still refused ({$review})" );
			$blog = $comment( $post, $spam );
			$check( 'spam' !== $blog, "and a comment on a post is not checked ({$blog})" );
		} else {
			$review = $comment( $product, $spam );
			$row    = $latest_row();
			$check( 'spam' === $review && 'woo_review' === ( $row['context'] ?? '' ), "a spam review is refused, and logged as a product review ({$review}, " . ( $row['context'] ?? 'no row' ) . ')' );

			$monitor = Contexts::option( 'simple_spam_shield_monitor_mode', 'woo_review' );
			update_option( $monitor, 'monitor' );
			$review = $comment( $product, $spam );
			$row    = $latest_row();
			$blog   = $comment( $post, $spam );
			delete_option( $monitor );
			$check( 'spam' !== $review && 'monitored' === ( $row['outcome'] ?? '' ) && 'woo_review' === ( $row['context'] ?? '' ), "monitoring reviews on the Per-form tab lets a spam review through and logs it ({$review})" );
			$check( 'spam' === $blog, "while comments are still enforced ({$blog})" );

			update_option( 'simple_spam_shield_protect_woo_reviews', false );
			$review = $comment( $product, $spam );
			$blog   = $comment( $post, $spam );
			delete_option( 'simple_spam_shield_protect_woo_reviews' );
			$check( 'spam' !== $review && 'spam' === $blog, "with review protection off, reviews are not checked and comments still are ({$review}, {$blog})" );
		}

		foreach ( $made as $id ) {
			wp_delete_comment( $id, true );
		}
		wp_delete_post( $product, true );
		wp_delete_post( $post, true );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$log_table} WHERE id > %d", $kept ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		break;

	/*
	 * The optional behavioral check, through real comments: wp_new_comment()
	 * with the data in the posted form, as the comment form sends it. It is
	 * off by default, so every other stage sends the field empty and never
	 * runs it.
	 */
	case 'behavioral':
		global $wpdb;
		// Every comment comes from one address; core's flood check would
		// refuse all but the first.
		add_filter( 'wp_is_comment_flood', '__return_false', 99 );

		$kept = (int) $wpdb->get_var( "SELECT COALESCE( MAX(id), 0 ) FROM {$log_table}" );
		$post = (int) wp_insert_post(
			[
				'post_title'     => 'Smoke: behavioral',
				'post_status'    => 'publish',
				'comment_status' => 'open',
			]
		);
		preg_match( '/name="simple_spam_shield_form_loaded" value="([^"]+)"/', Assets::field_markup(), $token );
		$token = $token[1] ?? '';
		sleep( 4 );

		$made    = [];
		$n       = 0;
		$comment = static function ( string $behavioral ) use ( $post, $token, &$made, &$n ): string {
			++$n;
			$_POST = [
				Honeypot::field_name()               => '',
				'simple_spam_shield_form_loaded'     => $token,
				'simple_spam_shield_behavioral_data' => $behavioral,
			];
			$id    = wp_new_comment(
				[
					'comment_post_ID'      => $post,
					'comment_author'       => 'Smoke Test',
					'comment_author_email' => 'smoke@example.com',
					'comment_author_url'   => '',
					'comment_content'      => "Smoke behavioral comment number {$n}.",
					'comment_type'         => 'comment',
					'comment_parent'       => 0,
					'user_id'              => 0,
				],
				true
			);
			$_POST = [];
			if ( is_wp_error( $id ) ) {
				return 'error: ' . $id->get_error_code();
			}
			$made[] = (int) $id;
			return (string) wp_get_comment_status( (int) $id );
		};
		// What guard.js sends: seconds since the page loaded, mouse movements, clicks.
		$bot   = (string) wp_json_encode( [ 'time_spent' => 0.8, 'mouse_movements' => 0, 'clicks' => 0 ] );
		$human = (string) wp_json_encode( [ 'time_spent' => 30.5, 'mouse_movements' => 40, 'clicks' => 3 ] );
		$last  = static fn(): string => (string) ( $latest_row()['guard'] ?? '' );

		$status = $comment( $bot );
		$check( false === (bool) get_option( 'simple_spam_shield_behavioral_enabled' ) && 'spam' !== $status && 'behavioral' !== $last(), "off by default: bot-like data is not checked ({$status})" );

		update_option( 'simple_spam_shield_behavioral_enabled', true );

		$status = $comment( $bot );
		$row    = $latest_row();
		$check( 'spam' === $status && 'behavioral' === ( $row['guard'] ?? '' ) && 'blocked' === ( $row['outcome'] ?? '' ), "switched on, a comment with bot-like data is refused and logged as a behavioral block ({$status})" );

		$status = $comment( $human );
		$check( 'spam' !== $status, "a comment with human-like data is accepted ({$status})" );

		$status = $comment( '' );
		$check( 'spam' !== $status, "a comment without the data is accepted: the check skips rather than refusing ({$status})" );

		$threshold = Contexts::option( 'simple_spam_shield_behavioral_threshold', 'comment' );
		update_option( $threshold, 1 );
		$status = $comment( $bot );
		delete_option( $threshold );
		$check( 'spam' !== $status, "a per-form threshold of 1 for comments lets the same bot-like data through ({$status})" );

		update_option( Guard_Runner::log_only_option( 'behavioral' ), true );
		$status = $comment( $bot );
		$row    = $latest_row();
		delete_option( Guard_Runner::log_only_option( 'behavioral' ) );
		$check( 'spam' !== $status && 'behavioral' === ( $row['guard'] ?? '' ) && 'log_only' === ( $row['outcome'] ?? '' ), "on trial, it is let through and logged as log only ({$status})" );

		delete_option( 'simple_spam_shield_behavioral_enabled' );
		foreach ( $made as $id ) {
			wp_delete_comment( $id, true );
		}
		wp_delete_post( $post, true );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$log_table} WHERE id > %d", $kept ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		break;

	/*
	 * Alongside the real Akismet (#89), whose requests are answered here so
	 * nothing leaves the machine. A comment this plugin refuses never reaches
	 * it; one it lets through does, even straight after a refused one in the
	 * same request. Comments go through wp_new_comment(), as a submitted
	 * comment form's do.
	 */
	case 'akismet':
		global $wpdb;
		$requests = [];
		add_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) use ( &$requests ) {
				$requests[] = (string) $url;
				// Akismet's answer for a genuine comment: not spam.
				return [
					'headers'  => [],
					'body'     => 'false',
					'response' => [
						'code'    => 200,
						'message' => 'OK',
					],
					'cookies'  => [],
					'filename' => null,
				];
			},
			10,
			3
		);
		$akismet_checks = static function () use ( &$requests ): int {
			return count( array_filter( $requests, static fn( string $url ): bool => str_contains( $url, 'comment-check' ) ) );
		};
		update_option( 'wordpress_api_key', 'smoke-test-key' );

		$check( class_exists( 'Akismet' ) && 1 === has_filter( 'preprocess_comment', [ 'Akismet', 'auto_check_comment' ] ), 'Akismet is active and checks comments at priority 1' );
		$check( 0 === has_filter( 'preprocess_comment', [ Comments::class, 'check_comment' ] ), 'this plugin checks comments ahead of it, at priority 0' );

		// Every comment comes from one address; core's flood check would
		// refuse all but the first.
		add_filter( 'wp_is_comment_flood', '__return_false', 99 );
		$kept    = (int) $wpdb->get_var( "SELECT COALESCE( MAX(id), 0 ) FROM {$log_table}" );
		$post_id = (int) wp_insert_post(
			[
				'post_title'     => 'Smoke: alongside Akismet',
				'post_status'    => 'publish',
				'comment_status' => 'open',
			]
		);
		preg_match( '/name="simple_spam_shield_form_loaded" value="([^"]+)"/', Assets::field_markup(), $token );
		$token = $token[1] ?? '';
		sleep( 4 );

		$made    = [];
		$comment = static function ( string $content, string $honeypot = '' ) use ( $post_id, $token, &$made ): string {
			$_POST = [
				Honeypot::field_name()             => $honeypot,
				'simple_spam_shield_form_loaded'   => $token,
				'simple_spam_shield_behavioral_data' => '',
			];
			$id    = wp_new_comment(
				[
					'comment_post_ID'      => $post_id,
					'comment_author'       => 'Smoke Test',
					'comment_author_email' => 'smoke@example.com',
					'comment_author_url'   => '',
					'comment_content'      => $content,
					'comment_type'         => 'comment',
					'comment_parent'       => 0,
					'user_id'              => 0,
				],
				true
			);
			$_POST = [];
			if ( is_wp_error( $id ) ) {
				return 'error: ' . $id->get_error_code();
			}
			$made[] = (int) $id;
			return (string) wp_get_comment_status( (int) $id );
		};

		$before = $akismet_checks();
		$status = $comment( 'Cheap watches, best prices, visit now.', 'https://spam.example/' );
		$check( 'spam' === $status && $akismet_checks() === $before, "a comment this plugin refuses goes to spam without reaching Akismet ({$status})" );

		$before = $akismet_checks();
		$status = $comment( 'Thanks, the second section answered my question.' );
		$check( 'spam' !== $status && $akismet_checks() === $before + 1, "a genuine comment straight after it reaches Akismet, and is not spam because the last one was ({$status})" );

		add_filter( 'simple_spam_shield_skip_akismet', '__return_false' );
		$before = $akismet_checks();
		$status = $comment( 'Discount replica bags shipped worldwide.', 'https://spam.example/' );
		remove_filter( 'simple_spam_shield_skip_akismet', '__return_false' );
		$check( 'spam' === $status && $akismet_checks() === $before + 1, "a site can have Akismet check every comment ({$status})" );

		update_option( 'simple_spam_shield_monitor_mode', true );
		$before = $akismet_checks();
		$status = $comment( 'Earn money from home with this one trick.', 'https://spam.example/' );
		delete_option( 'simple_spam_shield_monitor_mode' );
		$check( 'spam' !== $status && $akismet_checks() === $before + 1, "a comment monitor mode lets through still reaches Akismet ({$status})" );

		foreach ( $made as $id ) {
			wp_delete_comment( $id, true );
		}
		wp_delete_post( $post_id, true );
		delete_option( 'wordpress_api_key' );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$log_table} WHERE id > %d", $kept ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// Akismet's deactivation always posts to its API, key or no key, so it
		// is deactivated here, where that request is answered. run.sh then
		// deletes its files, which runs none of its code.
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$before = count( $requests );
		deactivate_plugins( 'akismet/akismet.php' );
		$check( ! is_plugin_active( 'akismet/akismet.php' ), 'Akismet is deactivated with its requests still answered' );
		$check( count( $requests ) > $before && str_contains( (string) end( $requests ), 'deactivate' ), 'and its deactivation request was answered here, not sent' );
		break;

	/*
	 * Another plugin, activated or deactivated with every request it makes
	 * answered here, so none leaves the machine. Takes the plugin's file.
	 */
	case 'activate':
	case 'deactivate':
		$answer_requests();
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$file = (string) ( $args[1] ?? '' );
		if ( 'activate' === $mode ) {
			$result = activate_plugin( $file );
			$check( null === $result && is_plugin_active( $file ), "{$file} is activated with its requests answered here (" . count( $requests ) . ' answered)' );
		} else {
			deactivate_plugins( $file );
			$check( ! is_plugin_active( $file ), "{$file} is deactivated with its requests answered here (" . count( $requests ) . ' answered)' );
		}
		break;

	/*
	 * The real WPForms Lite, a fresh copy from WordPress.org each run (#38), so
	 * a change to its hooks or markup fails here rather than on a site. The
	 * submissions go through WPForms' own processor: the rendered form must
	 * carry the fields, a refusal must arrive as WPForms' form error and stop
	 * it, and what the guards record must wait until WPForms accepts it.
	 */
	case 'wpforms':
		global $wpdb;
		$answer_requests();
		// Its notifications are off; this is in case a version sends one anyway.
		add_filter( 'pre_wp_mail', '__return_true' );

		$check( defined( 'WPFORMS_VERSION' ) && function_exists( 'wpforms' ), 'WPForms ' . ( defined( 'WPFORMS_VERSION' ) ? WPFORMS_VERSION : '' ) . ' is loaded' );
		$check( false !== has_action( 'wpforms_process_before', [ WPForms::class, 'check' ] ), 'and its submissions are checked' );

		// A contact form as the builder saves one. WPForms' own honeypot is on:
		// it treats unknown keys in wpforms[fields] as filled in, which the
		// plugin's fields must not be. Its time limit and AJAX submission are
		// off, because they need a browser this request doesn't have.
		$admins = get_users( [ 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ] );
		wp_set_current_user( (int) ( $admins[0] ?? 0 ) );
		$form_id = (int) wpforms()->obj( 'form' )->add( 'Smoke contact form', [], [] );
		wpforms()->obj( 'form' )->update(
			$form_id,
			[
				'id'       => $form_id,
				'field_id' => 4,
				'fields'   => [
					1 => [ 'id' => '1', 'type' => 'name', 'label' => 'Name', 'format' => 'first-last', 'required' => '1' ],
					2 => [ 'id' => '2', 'type' => 'email', 'label' => 'Email', 'required' => '1' ],
					3 => [ 'id' => '3', 'type' => 'textarea', 'label' => 'Message', 'required' => '1' ],
				],
				'settings' => [
					'form_title'          => 'Smoke contact form',
					'submit_text'         => 'Send',
					'ajax_submit'         => '0',
					'antispam_v3'         => '1',
					'anti_spam'           => [ 'time_limit' => [ 'enable' => '0' ] ],
					'notification_enable' => '0',
					'confirmations'       => [ 1 => [ 'type' => 'message', 'message' => '<p>Thanks.</p>' ] ],
				],
			]
		);
		wp_set_current_user( 0 );
		$check( $form_id > 0, "a WPForms form is created ({$form_id})" );

		$form   = (string) do_shortcode( '[wpforms id="' . $form_id . '"]' );
		$start  = strpos( $form, '<form' );
		$end    = strrpos( $form, '</form>' );
		$at     = strpos( $form, 'name="simple_spam_shield_form_loaded"' );
		$submit = strpos( $form, 'name="wpforms[submit]"' );
		$check( 1 === substr_count( $form, 'name="simple_spam_shield_form_loaded"' ) && 1 === substr_count( $form, 'onsite-spam-guard-hp-wrap' ), 'the rendered form carries the honeypot and token once' );
		$check( false !== $start && false !== $at && false !== $end && $start < $at && $at < $end, 'inside the form' );
		$check( false !== $submit && $at < $submit, 'before the submit button' );
		$check( ! str_contains( $form, 'wpforms[fields][' . Honeypot::field_name() ), 'outside wpforms[fields], where WPForms would take them for its own honeypot' );

		preg_match( '/name="simple_spam_shield_form_loaded" value="([^"]+)"/', $form, $token );
		$token = $token[1] ?? '';
		sleep( 4 );

		// Another documentation address, so earlier stages' submissions don't
		// count toward this sender's rate limit.
		$_SERVER['REMOTE_ADDR'] = '192.0.2.38';
		$kept                   = (int) $wpdb->get_var( "SELECT COALESCE( MAX( id ), 0 ) FROM {$log_table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$process                = wpforms()->obj( 'process' );

		// One submission as WPForms' listener hands it over, with the plugin's
		// fields beside wpforms[] as the browser posts them.
		$submit = static function ( string $message, array $extra = [], string $email = 'jane@example.com' ) use ( $form_id, $token, $process ): string {
			$entry = [
				'id'     => (string) $form_id,
				'fields' => [
					1 => [ 'first' => 'Jane', 'last' => 'Doe' ],
					2 => $email,
					3 => $message,
				],
			];
			$_POST = array_merge(
				[
					'wpforms'                            => $entry,
					'simple_spam_shield_form_loaded'     => $token,
					'simple_spam_shield_behavioral_data' => '',
				],
				$extra
			);
			$before = did_action( 'wpforms_process_complete' );
			$process->process( $entry );
			$errors = $process->errors[ $form_id ] ?? [];

			if ( did_action( 'wpforms_process_complete' ) > $before ) {
				return 'accepted';
			}

			return (string) ( $errors['header'] ?? ( $errors ? 'field errors' : 'no error, not completed' ) );
		};
		$rows = static function () use ( $log_table, $kept ): array {
			global $wpdb;
			return $wpdb->get_results( $wpdb->prepare( "SELECT guard, context FROM {$log_table} WHERE id > %d ORDER BY id", $kept ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		};
		$last_guard = static function () use ( $rows ): string {
			$logged = $rows();
			return (string) ( $logged ? $logged[ array_key_last( $logged ) ]['guard'] : '' );
		};

		$result = $submit( 'Hello, do you ship to Canada?' );
		$check( 'accepted' === $result, "a genuine message is accepted ({$result})" );
		$check( [] === $rows(), 'and nothing is logged' );

		$result = $submit( 'Hello, do you ship to Canada?' );
		$check( 'accepted' !== $result && 'duplicate' === $last_guard(), "the same message again is refused as a duplicate ({$result})" );

		$result = $submit( 'A different message.', [ Honeypot::field_name() => 'https://spam.example/' ] );
		$check( 'accepted' !== $result && 'honeypot' === $last_guard(), "a filled honeypot is refused with WPForms' form error ({$result})" );

		// "casino" is on the default keyword list.
		$result = $submit( 'Cheap casino deals every day.' );
		$check( 'accepted' !== $result && 'keyword_block' === $last_guard(), "a blocked keyword in the message field is refused ({$result})" );

		$logged = $rows();
		$check( 3 === count( $logged ) && [ 'wpforms' ] === array_values( array_unique( array_column( $logged, 'context' ) ) ), 'each refusal is logged once, as WPForms' );

		// WPForms refuses it after the plugin's check: the email is required.
		$result = $submit( 'Is the shop open on Sundays?', [], '' );
		$check( 'accepted' !== $result && 3 === count( $rows() ), "a submission WPForms refuses is not logged by the plugin ({$result})" );
		$result = $submit( 'Is the shop open on Sundays?' );
		$check( 'accepted' === $result, "and sent again with the email, it is accepted, not refused as a duplicate ({$result})" );

		$_POST = [];
		wp_delete_post( $form_id, true );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$log_table} WHERE id > %d", $kept ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		break;

	/*
	 * The real Fluent Forms, a fresh copy from WordPress.org each run (#40).
	 * The submissions go through its own submission handler: the rendered
	 * form must carry the fields, a refusal must arrive as its form-level
	 * validation error before its own checks run, and what the guards record
	 * must wait until it is saving the submission.
	 */
	case 'fluentforms':
		global $wpdb;
		$answer_requests();
		add_filter( 'pre_wp_mail', '__return_true' );

		$check( defined( 'FLUENTFORM_VERSION' ), 'Fluent Forms ' . ( defined( 'FLUENTFORM_VERSION' ) ? FLUENTFORM_VERSION : '' ) . ' is loaded' );
		$check( false !== has_action( 'fluentform/before_form_validation', [ Fluent_Forms::class, 'check' ] ), 'and its submissions are checked' );

		// The contact form Fluent Forms creates on activation: the first with
		// an email field and a message field. Field names are the form's own,
		// read from it rather than assumed.
		$form_id = 0;
		$names   = [];
		foreach ( (array) $wpdb->get_col( "SELECT id FROM {$wpdb->prefix}fluentform_forms WHERE status = 'published' ORDER BY id" ) as $id ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$inputs = \FluentForm\App\Modules\Form\FormFieldsParser::getEssentialInputs( \FluentForm\App\Models\Form::find( (int) $id ), [], [ 'rules', 'raw' ] );
			$by     = [];
			foreach ( $inputs as $name => $input ) {
				$by[ $input['element'] ?? '' ] ??= $name;
			}
			if ( isset( $by['input_email'], $by['textarea'] ) ) {
				$form_id = (int) $id;
				$names   = $by;
				break;
			}
		}
		$check( $form_id > 0, "Fluent Forms created a contact form on activation ({$form_id})" );

		$form  = (string) do_shortcode( '[fluentform id="' . $form_id . '"]' );
		$start = strpos( $form, '<form' );
		$end   = strpos( $form, '</form>' );
		$at    = strpos( $form, 'name="simple_spam_shield_form_loaded"' );
		$check( 1 === substr_count( $form, 'name="simple_spam_shield_form_loaded"' ) && 1 === substr_count( $form, 'onsite-spam-guard-hp-wrap' ), 'the rendered form carries the honeypot and token once' );
		$check( false !== $start && false !== $at && false !== $end && $start < $at && $at < $end, 'inside the form' );

		preg_match( '/name="simple_spam_shield_form_loaded" value="([^"]+)"/', $form, $token );
		$token = $token[1] ?? '';
		sleep( 4 );

		$_SERVER['REMOTE_ADDR'] = '192.0.2.40';
		$kept                   = (int) $wpdb->get_var( "SELECT COALESCE( MAX( id ), 0 ) FROM {$log_table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$entries                = static fn(): int => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}fluentform_submissions WHERE form_id = %d", $form_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$saved_before           = $entries();

		// One submission as Fluent Forms' script posts it: the whole form as
		// one URL-encoded value, the plugin's fields inside it.
		$submit = static function ( string $message, array $extra = [], string $email = 'jane@example.com' ) use ( $form_id, $token, $names ): string {
			$data = array_merge(
				[
					$names['input_email']                => $email,
					$names['textarea']                   => $message,
					'simple_spam_shield_form_loaded'     => $token,
					'simple_spam_shield_behavioral_data' => '',
				],
				isset( $names['input_name'] ) ? [ $names['input_name'] => [ 'first_name' => 'Jane', 'last_name' => 'Doe' ] ] : [],
				$extra
			);
			$_POST  = [
				'action'  => 'fluentform_submit',
				'form_id' => (string) $form_id,
				'data'    => http_build_query( $data ),
			];
			$before = did_action( 'fluentform/submission_inserted' );
			try {
				( new \FluentForm\App\Services\Form\SubmissionHandlerService() )->handleSubmission( $data, $form_id );
			} catch ( \FluentForm\Framework\Validator\ValidationException $e ) {
				$errors = $e->errors()['errors'] ?? [];
				return is_array( $errors ) ? (string) ( $errors['restricted'][0] ?? 'its own validation errors: ' . implode( ', ', array_keys( $errors ) ) ) : (string) $errors;
			}
			return did_action( 'fluentform/submission_inserted' ) > $before ? 'accepted' : 'not saved';
		};
		$rows       = static function () use ( $log_table, $kept ): array {
			global $wpdb;
			return $wpdb->get_results( $wpdb->prepare( "SELECT guard, context FROM {$log_table} WHERE id > %d ORDER BY id", $kept ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		};
		$last_guard = static function () use ( $rows ): string {
			$logged = $rows();
			return (string) ( $logged ? $logged[ array_key_last( $logged ) ]['guard'] : '' );
		};

		$result = $submit( 'Hello, do you ship to Canada?' );
		$check( 'accepted' === $result && [] === $rows(), "a genuine message is accepted, and nothing is logged ({$result})" );

		$result = $submit( 'Hello, do you ship to Canada?' );
		$check( 'accepted' !== $result && 'duplicate' === $last_guard(), "the same message again is refused as a duplicate ({$result})" );

		$result = $submit( 'A different message.', [ Honeypot::field_name() => 'https://spam.example/' ] );
		$check( 'accepted' !== $result && 'honeypot' === $last_guard(), "a filled honeypot inside the posted form is refused ({$result})" );

		// "casino" is on the default keyword list.
		$result = $submit( 'Cheap casino deals every day.' );
		$check( 'accepted' !== $result && 'keyword_block' === $last_guard(), "a blocked keyword in the message is refused ({$result})" );

		$logged = $rows();
		$check( 3 === count( $logged ) && [ 'fluent_forms' ] === array_values( array_unique( array_column( $logged, 'context' ) ) ), 'each refusal is logged once, as Fluent Forms' );

		// Fluent Forms refuses it after the plugin's check: the email is required.
		$result = $submit( 'Is the shop open on Sundays?', [], '' );
		$check( 'accepted' !== $result && 3 === count( $rows() ), "a submission Fluent Forms refuses is not logged by the plugin ({$result})" );
		$result = $submit( 'Is the shop open on Sundays?' );
		$check( 'accepted' === $result, "and sent again with the email, it is accepted, not refused as a duplicate ({$result})" );
		$check( $entries() - $saved_before === 2, 'Fluent Forms saved the two accepted messages and nothing it or the plugin refused' );

		$_POST = [];
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$log_table} WHERE id > %d", $kept ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		break;

	/*
	 * One site of a network-activated install (#2). The activation hook ran
	 * on the main site only, so this request has to have set this site up.
	 */
	case 'ms-site':
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$site = get_current_blog_id();
		$check( is_multisite() && is_plugin_active_for_network( plugin_basename( SIMPLE_SPAM_SHIELD_FILE ) ), "site {$site}: the plugin is network-active" );
		$check( SIMPLE_SPAM_SHIELD_VERSION === get_option( 'simple_spam_shield_defaults_seeded' ) && '' !== trim( (string) get_option( 'simple_spam_shield_blocked_keywords', '' ) ), 'its defaults are seeded, the keyword list included' );
		$check( $table_exists() && $wpdb->get_blog_prefix( $site ) . 'simple_spam_shield_spam_logs' === Database_Manager::table_name(), "it has its own log table ({$log_table})" );
		$check( false !== wp_next_scheduled( 'simple_spam_shield_purge_logs' ), 'and its own daily purge' );

		$main_table = $wpdb->get_blog_prefix( get_main_site_id() ) . 'simple_spam_shield_spam_logs';
		$rows       = static fn( string $table ): int => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$here       = $rows( $log_table );
		$main       = $rows( $main_table );

		$post = (int) wp_insert_post(
			[
				'post_title'     => 'Smoke: a post on site ' . $site,
				'post_status'    => 'publish',
				'comment_status' => 'open',
			]
		);
		preg_match( '/name="simple_spam_shield_form_loaded" value="([^"]+)"/', Assets::field_markup(), $token );
		sleep( 4 );
		$_POST = [
			Honeypot::field_name()               => 'https://spam.example/',
			'simple_spam_shield_form_loaded'     => $token[1] ?? '',
			'simple_spam_shield_behavioral_data' => '',
		];
		$id    = wp_new_comment(
			[
				'comment_post_ID'      => $post,
				'comment_author'       => 'Smoke Test',
				'comment_author_email' => 'smoke@example.com',
				'comment_author_url'   => '',
				'comment_content'      => 'Smoke comment on a network site.',
				'comment_type'         => 'comment',
				'comment_parent'       => 0,
				'user_id'              => 0,
			],
			true
		);
		$_POST  = [];
		$status = is_wp_error( $id ) ? 'error: ' . $id->get_error_code() : (string) wp_get_comment_status( (int) $id );
		$check( 'spam' === $status && $here + 1 === $rows( $log_table ), "spam sent to it is refused and logged in its own table ({$status})" );
		if ( ! is_main_site() ) {
			$check( $main === $rows( $main_table ), "and not in the main site's" );
		}

		if ( ! is_wp_error( $id ) ) {
			wp_delete_comment( (int) $id, true );
		}
		wp_delete_post( $post, true );
		break;

	case 'ms-dropped':
		global $wpdb;
		$prefix = (string) ( $args[1] ?? '' );
		$table  = $prefix . 'simple_spam_shield_spam_logs';
		$check( '' !== $prefix && null === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ), "deleting a subsite drops its log table ({$table})" );
		break;

	// The plugin is no longer loaded here, so nothing of it may be used.
	case 'ms-deactivated':
		$check( false === wp_next_scheduled( 'simple_spam_shield_purge_logs' ), 'site ' . get_current_blog_id() . ': network deactivation unschedules its purge' );
		break;

	case 'uninstalled':
		global $wpdb;
		$left = $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'simple\\_spam\\_shield\\_%'" );
		$meta = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key LIKE '\\_simple\\_spam\\_shield\\_%'" );
		$check( ! $table_exists(), 'uninstall drops the log table' );
		$check( [] === $left, 'and deletes every option' . ( $left ? ' — left: ' . implode( ', ', $left ) : '' ) );
		$check( 0 === $meta, 'and the verdicts and decisions stored on responses' . ( $meta ? " — {$meta} left" : '' ) );
		$check( false === wp_next_scheduled( 'simple_spam_shield_purge_logs' ), 'and unschedules the purge' );
		break;

	default:
		WP_CLI::error( "Unknown mode '{$mode}'." );
}

if ( $failures > 0 ) {
	WP_CLI::error( "{$failures} check(s) failed in '{$mode}'." );
}
