<?php
/**
 * Admin settings — provides WP admin pages for configuring the plugin
 * and viewing spam logs.
 *
 * Now includes: allowlist field, behavioral analysis threshold, and
 * a dedicated Spam Logs subpage using WP_List_Table backed by a
 * custom database table (all ported from Comment & Form Guard).
 *
 * @package Simple_Spam_Shield
 */

declare( strict_types=1 );

namespace Simple_Spam_Shield\Core;

final class Admin {

	/**
	 * Register hooks.
	 */
	public static function init(): void {
		add_action( 'admin_menu', [ __CLASS__, 'add_menus' ] );
		add_action( 'admin_init', [ __CLASS__, 'register_settings' ] );
		add_action( 'admin_init', [ __CLASS__, 'add_privacy_policy_content' ] );
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue_settings_assets' ] );
		add_action( 'admin_notices', [ __CLASS__, 'monitor_mode_notice' ] );
		add_filter( 'site_status_tests', [ Proxy_Diagnostics::class, 'register_site_health_test' ] );
		At_A_Glance::init();
		add_filter( 'plugin_action_links_' . plugin_basename( SIMPLE_SPAM_SHIELD_FILE ), [ __CLASS__, 'add_action_links' ] );
	}

	/**
	 * Put a Settings link first in the plugin's row on the Plugins screen, so
	 * the settings are one click away straight after activation.
	 *
	 * @param mixed $links Action links. An array, unless another plugin's
	 *                     filter returned something else; that is passed on.
	 * @return mixed
	 */
	public static function add_action_links( mixed $links ): mixed {
		if ( ! is_array( $links ) || ! current_user_can( 'manage_options' ) ) {
			return $links;
		}

		return [
			'settings' => sprintf(
				'<a href="%s">%s</a>',
				esc_url( admin_url( 'admin.php?page=onsite-spam-guard' ) ),
				esc_html__( 'Settings', 'onsite-spam-guard' )
			),
		] + $links;
	}

	/**
	 * Say so, plainly, whenever monitor mode is letting spam through.
	 *
	 * Monitor mode blocks nothing by design, which makes forgetting it switched
	 * on the worst failure this plugin has: protection silently off. So the
	 * site-wide setting is announced on every admin screen, and per-form
	 * monitoring on this plugin's own screens, naming the forms.
	 */
	public static function monitor_mode_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$settings_url = admin_url( 'admin.php?page=onsite-spam-guard' );

		if ( (bool) get_option( 'simple_spam_shield_monitor_mode', false ) ) {
			printf(
				'<div class="notice notice-warning"><p><strong>%1$s</strong> %2$s <a href="%3$s">%4$s</a></p></div>',
				esc_html__( 'Onsite Spam Guard is in monitor mode.', 'onsite-spam-guard' ),
				esc_html__( 'Submissions that would be blocked are being logged and let through. Nothing is being blocked.', 'onsite-spam-guard' ),
				esc_url( $settings_url ),
				esc_html__( 'Change this setting', 'onsite-spam-guard' )
			);
			return;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! str_contains( (string) $screen->id, 'onsite-spam-guard' ) ) {
			return;
		}

		$monitored = [];
		foreach ( Contexts::all() as $context => $definition ) {
			if ( 'monitor' === get_option( Contexts::option( 'simple_spam_shield_monitor_mode', $context ), '' ) ) {
				$monitored[] = $definition['label'];
			}
		}

		if ( ! $monitored ) {
			return;
		}

		printf(
			'<div class="notice notice-info"><p><strong>%1$s</strong> %2$s</p></div>',
			esc_html__( 'Some forms are in monitor mode:', 'onsite-spam-guard' ),
			esc_html(
				sprintf(
					/* translators: %s: comma-separated list of form names. */
					__( '%s. Submissions to these that would be blocked are being logged and let through.', 'onsite-spam-guard' ),
					implode( ', ', $monitored )
				)
			)
		);
	}

	/**
	 * Enqueue the tabbed-settings CSS/JS, only on the settings screen.
	 *
	 * @param string $hook Current admin page hook suffix.
	 */
	public static function enqueue_settings_assets( string $hook ): void {
		if ( 'toplevel_page_onsite-spam-guard' !== $hook ) {
			return;
		}

		wp_enqueue_style(
			'onsite-spam-guard-admin',
			SIMPLE_SPAM_SHIELD_URL . 'assets/css/admin-settings.css',
			[],
			SIMPLE_SPAM_SHIELD_VERSION
		);

		wp_enqueue_script(
			'onsite-spam-guard-admin',
			SIMPLE_SPAM_SHIELD_URL . 'assets/js/admin-settings.js',
			[],
			SIMPLE_SPAM_SHIELD_VERSION,
			[ 'in_footer' => true ]
		);
	}

	/**
	 * Register suggested privacy-policy text.
	 *
	 * The plugin records the IP address, user agent, and a content excerpt
	 * of blocked submissions in a custom table, so site owners should
	 * disclose this in their privacy policy.
	 */
	public static function add_privacy_policy_content(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		// The translator comment goes immediately before the gettext call:
		// WP-CLI 3 drops one placed before a ternary branch.
		$days      = (int) get_option( 'simple_spam_shield_log_retention_days', 30 );
		$retention = $days > 0
			? sprintf(
				/* translators: %d: number of days. */
				_n( '%d day', '%d days', $days, 'onsite-spam-guard' ),
				$days
			)
			: __( 'as long as the plugin is active', 'onsite-spam-guard' );

		// What the log keeps of each visitor's address follows the Logging
		// tab, so the suggested text does too. Each is a whole sentence, so
		// translators never assemble one from fragments.
		$mode = Request::log_ip_mode();
		if ( Request::LOG_IP_NONE === $mode ) {
			$content = sprintf(
				/* translators: %s: how long log entries are kept, such as "30 days", or "as long as the plugin is active". */
				__( 'Onsite Spam Guard blocks spam submissions on comment, review, and contact forms. When a submission is blocked, the plugin records the browser user-agent string and a short excerpt of the submitted content in a log on this site, to help the site owner review false positives and tune spam protection. It does not record the visitor IP address. These entries are stored for %s and are not shared with any third party.', 'onsite-spam-guard' ),
				$retention
			);
		} elseif ( Request::LOG_IP_SHORTENED === $mode ) {
			$content = sprintf(
				/* translators: %s: how long log entries are kept, such as "30 days", or "as long as the plugin is active". */
				__( 'Onsite Spam Guard blocks spam submissions on comment, review, and contact forms. When a submission is blocked, the plugin records a shortened form of the visitor IP address (with its last part removed), the browser user-agent string, and a short excerpt of the submitted content in a log on this site, to help the site owner review false positives and tune spam protection. These entries are stored for %s and are not shared with any third party.', 'onsite-spam-guard' ),
				$retention
			);
		} else {
			$content = sprintf(
				/* translators: %s: how long log entries are kept, such as "30 days", or "as long as the plugin is active". */
				__( 'Onsite Spam Guard blocks spam submissions on comment, review, and contact forms. When a submission is blocked, the plugin records the visitor IP address, browser user-agent string, and a short excerpt of the submitted content in a log on this site, to help the site owner review false positives and tune spam protection. These entries are stored for %s and are not shared with any third party.', 'onsite-spam-guard' ),
				$retention
			);
		}

		wp_add_privacy_policy_content( 'Onsite Spam Guard', wp_kses_post( wpautop( $content ) ) );
	}

	// ------------------------------------------------------------------
	// Menu registration
	// ------------------------------------------------------------------

	/**
	 * Add a top-level menu with Settings and Spam Logs subpages.
	 * Mirrors the Comment & Form Guard admin menu structure.
	 */
	public static function add_menus(): void {
		add_menu_page(
			__( 'Spam Guard', 'onsite-spam-guard' ),
			__( 'Spam Guard', 'onsite-spam-guard' ),
			'manage_options',
			'onsite-spam-guard',
			[ __CLASS__, 'render_settings_page' ],
			'dashicons-shield',
			80
		);

		add_submenu_page(
			'onsite-spam-guard',
			__( 'Settings', 'onsite-spam-guard' ),
			__( 'Settings', 'onsite-spam-guard' ),
			'manage_options',
			'onsite-spam-guard',
			[ __CLASS__, 'render_settings_page' ]
		);

		$logs_hook = add_submenu_page(
			'onsite-spam-guard',
			__( 'Spam Logs', 'onsite-spam-guard' ),
			__( 'Spam Logs', 'onsite-spam-guard' ),
			'manage_options',
			'onsite-spam-guard-spam-logs',
			[ __CLASS__, 'render_logs_page' ]
		);

		Submission_Test::add_menu();

		// Actions that redirect must run before any output. The render
		// callback runs after wp-admin/admin-header.php has already printed
		// the admin chrome, so a redirect from there is sent too late.
		if ( $logs_hook ) {
			add_action( "load-{$logs_hook}", [ __CLASS__, 'handle_logs_actions' ] );
		}
	}

	// ------------------------------------------------------------------
	// Settings registration
	// ------------------------------------------------------------------

	/**
	 * Register all settings, sections, and fields for the settings page.
	 */
	public static function register_settings(): void {

		$tabs = self::tabs();

		// ---- General tab: General + Protection targets ----
		add_settings_section( 'simple_spam_shield_general', __( 'General', 'onsite-spam-guard' ), '__return_null', $tabs['general']['page'] );
		self::add_toggle( 'simple_spam_shield_enabled', __( 'Enable spam protection', 'onsite-spam-guard' ), $tabs['general']['page'], 'simple_spam_shield_general', true );
		self::add_toggle( 'simple_spam_shield_monitor_mode', __( 'Monitor mode — log what would be blocked, but block nothing', 'onsite-spam-guard' ), $tabs['general']['page'], 'simple_spam_shield_general', false );
		self::add_toggle( 'simple_spam_shield_hard_block', __( 'Reject blocked comments with an error instead of moving them to the spam queue', 'onsite-spam-guard' ), $tabs['general']['page'], 'simple_spam_shield_general', false );

		add_settings_section( 'simple_spam_shield_targets', __( 'Protection targets', 'onsite-spam-guard' ), function () {
			echo '<p>' . esc_html__( 'Choose which form types to protect.', 'onsite-spam-guard' ) . '</p>';
		}, $tabs['general']['page'] );

		self::add_toggle( 'simple_spam_shield_protect_comments', __( 'WordPress comments', 'onsite-spam-guard' ), $tabs['general']['page'], 'simple_spam_shield_targets', true );
		self::add_toggle( 'simple_spam_shield_protect_woo_reviews', __( 'WooCommerce product reviews', 'onsite-spam-guard' ), $tabs['general']['page'], 'simple_spam_shield_targets', true );
		self::add_toggle( 'simple_spam_shield_protect_jetpack_forms', __( 'Jetpack contact form blocks', 'onsite-spam-guard' ), $tabs['general']['page'], 'simple_spam_shield_targets', true );

		// Only offered when the plugin providing the form is present, so the
		// list of targets describes this site rather than a catalogue.
		if ( defined( 'WPCF7_VERSION' ) ) {
			self::add_toggle( 'simple_spam_shield_protect_cf7', __( 'Contact Form 7 forms', 'onsite-spam-guard' ), $tabs['general']['page'], 'simple_spam_shield_targets', true );
		}

		if ( defined( 'WPFORMS_VERSION' ) ) {
			self::add_toggle( 'simple_spam_shield_protect_wpforms', __( 'WPForms forms', 'onsite-spam-guard' ), $tabs['general']['page'], 'simple_spam_shield_targets', true );
		}

		if ( defined( 'FLUENTFORM_VERSION' ) ) {
			self::add_toggle( 'simple_spam_shield_protect_fluent_forms', __( 'Fluent Forms forms', 'onsite-spam-guard' ), $tabs['general']['page'], 'simple_spam_shield_targets', true );
		}

		if ( defined( 'JOB_MANAGER_VERSION' ) ) {
			self::add_toggle( 'simple_spam_shield_protect_job_manager', __( 'WP Job Manager job submissions', 'onsite-spam-guard' ), $tabs['general']['page'], 'simple_spam_shield_targets', true );
		}

		// The remaining targets are off by default, so they are listed after
		// the forms protected as soon as the plugin is active.

		// A false positive here stops someone creating an account. Covers
		// whichever of WordPress, WooCommerce and BuddyPress signup forms the
		// site has; monitor mode is how to trial it.
		self::add_toggle( 'simple_spam_shield_protect_registration', __( 'Account registration forms (WordPress, WooCommerce, BuddyPress)', 'onsite-spam-guard' ), $tabs['general']['page'], 'simple_spam_shield_targets', false );

		// Private messages are correspondence between people who already know
		// each other, so the site owner should opt in rather than discover
		// their users throttled.
		if ( function_exists( 'bp_is_active' ) && bp_is_active( 'messages' ) ) {
			self::add_toggle( 'simple_spam_shield_protect_bp_messages', __( 'BuddyPress private messages', 'onsite-spam-guard' ), $tabs['general']['page'], 'simple_spam_shield_targets', false );
		}

		// ---- Guards tab ----
		$guards_page = $tabs['guards']['page'];
		add_settings_section( 'simple_spam_shield_guards', __( 'Spam guards', 'onsite-spam-guard' ), function () {
			echo '<p>' . esc_html__( 'Enable or disable individual spam checks.', 'onsite-spam-guard' ) . '</p>';
			echo '<p>' . esc_html__( 'A check set to "Log only" is on trial: it records the submissions it would have blocked, in the Spam Logs, but blocks nothing, while the other checks keep working as usual. Switch it to blocking once its record shows it catches spam and not people.', 'onsite-spam-guard' ) . '</p>';
		}, $guards_page );

		// The filtered definitions, so a guard registered by another plugin
		// through simple_spam_shield_guards gets its own toggle here too.
		$guard_defs = Guard_Runner::definitions();
		foreach ( $guard_defs as $slug => $def ) {
			self::add_guard_field( (string) $slug, (array) $def, $guards_page, 'simple_spam_shield_guards' );
		}

		self::add_number( 'simple_spam_shield_time_gate_seconds', __( 'Minimum seconds before submit', 'onsite-spam-guard' ), $guards_page, 'simple_spam_shield_guards', 3, 1, 30, __( 'seconds', 'onsite-spam-guard' ) );
		self::add_number( 'simple_spam_shield_link_limit_max', __( 'Maximum links per submission', 'onsite-spam-guard' ), $guards_page, 'simple_spam_shield_guards', 3, 0, 50 );
		self::add_number( 'simple_spam_shield_duplicate_window_seconds', __( 'Duplicate detection window', 'onsite-spam-guard' ), $guards_page, 'simple_spam_shield_guards', 60, 1, 86400, __( 'seconds — how long an accepted submission is remembered', 'onsite-spam-guard' ) );

		// "per minute" was baked into this label while the window was fixed at
		// 60 seconds. Now that the window is settable, the label would be wrong.
		self::add_number( 'simple_spam_shield_rate_limit_max', __( 'Rate limit: max submissions', 'onsite-spam-guard' ), $guards_page, 'simple_spam_shield_guards', 10, 0, 1000, __( 'per sender, per window (0 = no limit)', 'onsite-spam-guard' ) );
		self::add_number( 'simple_spam_shield_rate_limit_window_seconds', __( 'Rate limit: window length', 'onsite-spam-guard' ), $guards_page, 'simple_spam_shield_guards', 60, 1, 86400, __( 'seconds', 'onsite-spam-guard' ) );

		// Behavioral threshold.
		register_setting( 'onsite-spam-guard', 'simple_spam_shield_behavioral_threshold', [
			'type'              => 'number',
			'sanitize_callback' => function ( $v ) {
				return max( 0.0, min( 1.0, (float) $v ) );
			},
			'default'           => 0.6,
		] );

		add_settings_field(
			'simple_spam_shield_behavioral_threshold',
			__( 'Behavioral suspicion threshold', 'onsite-spam-guard' ),
			function () {
				$value = get_option( 'simple_spam_shield_behavioral_threshold', 0.6 );
				printf(
					'<input type="number" name="simple_spam_shield_behavioral_threshold" value="%.1f" min="0.0" max="1.0" step="0.1" class="small-text">' .
					'<p class="description">%s</p>',
					esc_attr( $value ),
					esc_html__( 'Score between 0.0 (lenient) and 1.0 (strict). Submissions scoring at or above this threshold are blocked. Default 0.6.', 'onsite-spam-guard' )
				);
			},
			$guards_page,
			'simple_spam_shield_guards'
		);

		// Blocked keywords.
		register_setting( 'onsite-spam-guard', 'simple_spam_shield_blocked_keywords', [
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_textarea_field',
			'default'           => '',
		] );

		add_settings_field(
			'simple_spam_shield_blocked_keywords',
			__( 'Blocked keywords', 'onsite-spam-guard' ),
			function () {
				$value = get_option( 'simple_spam_shield_blocked_keywords', '' );
				printf(
					'<textarea name="simple_spam_shield_blocked_keywords" rows="8" cols="50" class="large-text code">%s</textarea>' .
					'<p class="description">%s</p>',
					esc_textarea( $value ),
					esc_html__( 'One keyword or phrase per line. Case-insensitive.', 'onsite-spam-guard' )
				);
			},
			$guards_page,
			'simple_spam_shield_guards'
		);

		self::add_toggle( 'simple_spam_shield_use_wp_disallowed_keys', __( 'Also apply WordPress\'s Disallowed Comment Keys (Settings → Discussion) to every protected form', 'onsite-spam-guard' ), $guards_page, 'simple_spam_shield_guards', false );

		// ---- Per-form tab ----
		// One section per registered context. Every field is blank by default
		// and shows what it would otherwise inherit: the global value, or the
		// form's own default where its registration supplies one.
		$contexts_page = $tabs['contexts']['page'];

		add_settings_section(
			'simple_spam_shield_contexts_intro',
			__( 'Per-form thresholds', 'onsite-spam-guard' ),
			function (): void {
				echo '<p>' . esc_html__( 'Guard thresholds on the Guards tab apply to every form. Where one form needs different values — a contact form is more suspicious of links than a comment thread, and a long application form needs a longer minimum fill time than a comment box — override them here. Leave a field blank to inherit; each field says what that means for its form.', 'onsite-spam-guard' ) . '</p>';
				echo '<p class="description">' . esc_html__( 'Forms added by other plugins appear here once they register themselves. A form that has not is still protected; it uses the global thresholds.', 'onsite-spam-guard' ) . '</p>';
			},
			$contexts_page
		);

		foreach ( Contexts::all() as $context => $definition ) {
			$section = 'simple_spam_shield_context_' . $context;

			// A monitored form opens with what enforcing it would catch.
			add_settings_section(
				$section,
				$definition['label'],
				static function () use ( $context ): void {
					Monitor_Review::render( $context );
				},
				$contexts_page
			);

			self::add_mode_override( $context, $contexts_page, $section );

			self::add_number_override( 'simple_spam_shield_time_gate_seconds', $context, __( 'Minimum seconds before submit', 'onsite-spam-guard' ), $contexts_page, $section );
			self::add_number_override( 'simple_spam_shield_link_limit_max', $context, __( 'Maximum links per submission', 'onsite-spam-guard' ), $contexts_page, $section );
			self::add_number_override( 'simple_spam_shield_duplicate_window_seconds', $context, __( 'Duplicate detection window', 'onsite-spam-guard' ), $contexts_page, $section );
			self::add_number_override( 'simple_spam_shield_rate_limit_max', $context, __( 'Rate limit: max submissions', 'onsite-spam-guard' ), $contexts_page, $section );
			self::add_number_override( 'simple_spam_shield_rate_limit_window_seconds', $context, __( 'Rate limit: window length', 'onsite-spam-guard' ), $contexts_page, $section );
			self::add_float_override( 'simple_spam_shield_behavioral_threshold', $context, __( 'Behavioral suspicion threshold', 'onsite-spam-guard' ), $contexts_page, $section );
		}

		// ---- Allowlist tab ----
		$allowlist_page = $tabs['allowlist']['page'];
		add_settings_section( 'simple_spam_shield_allowlist', __( 'Allowlist', 'onsite-spam-guard' ), function () {
			echo '<p>' . esc_html__( 'Submissions from allowlisted IPs or emails bypass all guards.', 'onsite-spam-guard' ) . '</p>';
		}, $allowlist_page );

		register_setting( 'onsite-spam-guard', 'simple_spam_shield_allowlist', [
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_textarea_field',
			'default'           => '',
		] );

		add_settings_field(
			'simple_spam_shield_allowlist',
			__( 'Allowed IPs and emails', 'onsite-spam-guard' ),
			function () {
				$value = get_option( 'simple_spam_shield_allowlist', '' );
				printf(
					'<textarea name="simple_spam_shield_allowlist" rows="6" cols="50" class="large-text code">%s</textarea>' .
					'<p class="description">%s</p>',
					esc_textarea( $value ),
					esc_html__( 'One entry per line. Supports: exact IPs (192.168.1.1), CIDR ranges (10.0.0.0/8), exact emails (user@example.com), or email domains (@trusted.org).', 'onsite-spam-guard' )
				);
			},
			$allowlist_page,
			'simple_spam_shield_allowlist'
		);

		// Trusted-proxy toggle — governs whether forwarded headers are
		// trusted for IP detection (allowlist + logging).
		register_setting( 'onsite-spam-guard', 'simple_spam_shield_trust_proxy', [
			'type'              => 'boolean',
			'sanitize_callback' => 'rest_sanitize_boolean',
			'default'           => false,
		] );

		add_settings_field(
			'simple_spam_shield_trust_proxy',
			__( 'Trust proxy headers for IP detection', 'onsite-spam-guard' ),
			function () {
				printf(
					'<label><input type="checkbox" name="simple_spam_shield_trust_proxy" value="1" %1$s> %2$s</label><p class="description">%3$s</p>',
					checked( get_option( 'simple_spam_shield_trust_proxy', false ), true, false ),
					esc_html__( 'Use the X-Forwarded-For header to determine the visitor IP.', 'onsite-spam-guard' ),
					esc_html__( 'Enable only if this site is behind a reverse proxy or load balancer (e.g. Cloudflare, Nginx), and only if the server accepts traffic from that proxy alone. The address is read from the entry your proxy added, which a visitor cannot forge — but a visitor who can reach the server directly, around the proxy, can still supply their own. When off, the direct connection IP is used.', 'onsite-spam-guard' )
				);
			},
			$allowlist_page,
			'simple_spam_shield_allowlist'
		);

		// What the server actually sees, beneath the setting that depends on it.
		add_settings_field(
			'simple_spam_shield_proxy_diagnostics',
			__( 'What this server sees', 'onsite-spam-guard' ),
			[ Proxy_Diagnostics::class, 'render_panel' ],
			$allowlist_page,
			'simple_spam_shield_allowlist'
		);

		// ---- Logging tab ----
		$logging_page = $tabs['logging']['page'];
		add_settings_section( 'simple_spam_shield_logging', __( 'Logging', 'onsite-spam-guard' ), '__return_null', $logging_page );
		self::add_toggle( 'simple_spam_shield_log_blocked', __( 'Log blocked submissions to database', 'onsite-spam-guard' ), $logging_page, 'simple_spam_shield_logging', true );
		self::add_number( 'simple_spam_shield_log_retention_days', __( 'Delete logs older than', 'onsite-spam-guard' ), $logging_page, 'simple_spam_shield_logging', 30, 0, 3650, __( 'days (0 = keep forever)', 'onsite-spam-guard' ) );
		self::add_number( Database_Manager::MAX_ENTRIES_KEY, __( 'Keep at most', 'onsite-spam-guard' ), $logging_page, 'simple_spam_shield_logging', Database_Manager::DEFAULT_MAX_ENTRIES, 0, 10000000, __( 'entries, deleting the oldest first (0 = no limit)', 'onsite-spam-guard' ) );

		register_setting( 'onsite-spam-guard', Request::LOG_IP_OPTION, [
			'type'              => 'string',
			'sanitize_callback' => static function ( $value ): string {
				return in_array( $value, Request::LOG_IP_MODES, true ) ? $value : Request::LOG_IP_FULL;
			},
			'default'           => Request::LOG_IP_FULL,
		] );

		add_settings_field( Request::LOG_IP_OPTION, __( 'IP addresses in the log', 'onsite-spam-guard' ), function () {
			$current = Request::log_ip_mode();
			$choices = [
				Request::LOG_IP_FULL      => __( 'Keep the full address', 'onsite-spam-guard' ),
				Request::LOG_IP_SHORTENED => __( 'Keep a shortened address, with its last part removed (192.0.2.15 is kept as 192.0.2.0)', 'onsite-spam-guard' ),
				Request::LOG_IP_NONE      => __( 'Keep no address', 'onsite-spam-guard' ),
			];

			echo '<fieldset><legend class="screen-reader-text">' . esc_html__( 'IP addresses in the log', 'onsite-spam-guard' ) . '</legend>';
			foreach ( $choices as $value => $label ) {
				printf(
					'<label><input type="radio" name="%s" value="%s" %s> %s</label><br>',
					esc_attr( Request::LOG_IP_OPTION ),
					esc_attr( $value ),
					checked( $current, $value, false ),
					esc_html( $label )
				);
			}
			echo '</fieldset>';
			echo '<p class="description">' . esc_html__( 'The checks always use the full address while they check a submission; this only changes what the log keeps. Choosing to keep less also applies to the entries already in the log. Jetpack forms keep no address when Jetpack is set to forget visitor addresses.', 'onsite-spam-guard' ) . '</p>';
		}, $logging_page, 'simple_spam_shield_logging' );
		self::add_toggle( 'simple_spam_shield_delete_data_on_uninstall', __( 'Delete all plugin data (spam logs and settings) when this plugin is deleted', 'onsite-spam-guard' ), $logging_page, 'simple_spam_shield_logging', true );
	}

	/**
	 * The settings tabs, in display order: id => [ label, page ].
	 *
	 * Each tab renders one settings page; the General tab reuses the top-level
	 * menu slug so its sections keep the primary page.
	 *
	 * @return array<string, array{label:string, page:string}>
	 */
	private static function tabs(): array {
		return [
			'general'   => [
				'label' => __( 'General', 'onsite-spam-guard' ),
				'page'  => 'onsite-spam-guard',
			],
			'guards'    => [
				'label' => __( 'Guards', 'onsite-spam-guard' ),
				'page'  => 'onsite-spam-guard-guards',
			],
			'contexts'  => [
				'label' => __( 'Per-form', 'onsite-spam-guard' ),
				'page'  => 'onsite-spam-guard-contexts',
			],
			'allowlist' => [
				'label' => __( 'Allowlist', 'onsite-spam-guard' ),
				'page'  => 'onsite-spam-guard-allowlist',
			],
			'logging'   => [
				'label' => __( 'Logging', 'onsite-spam-guard' ),
				'page'  => 'onsite-spam-guard-logging',
			],
		];
	}

	// ------------------------------------------------------------------
	// Page renderers
	// ------------------------------------------------------------------

	/**
	 * Render the Settings page.
	 */
	public static function render_settings_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		echo '<div class="wrap">';
		echo '<h1>' . esc_html( get_admin_page_title() ) . '</h1>';

		// Confirmation from Monitor_Review::handle_enforce(), which verified
		// its nonce before redirecting here; this only chooses what to display.
		$enforced = isset( $_GET['enforced'] ) ? sanitize_key( wp_unslash( $_GET['enforced'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only flag set by our own redirect.
		$contexts = Contexts::all();
		if ( isset( $contexts[ $enforced ] ) ) {
			printf(
				'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %s: form name, e.g. "Contact Form 7 forms". */
						__( 'Now enforcing %s: submissions that fail a check are blocked.', 'onsite-spam-guard' ),
						$contexts[ $enforced ]['label']
					)
				)
			);
		}

		// Quick stats banner. Blocked only: a submission monitor mode let
		// through was not blocked, whatever it would have been.
		$count = Database_Manager::get_count( [ 'outcome' => Database_Manager::OUTCOME_BLOCKED ] );
		if ( $count > 0 ) {
			echo '<div class="notice notice-info"><p>';
			printf(
				/* translators: 1: number of blocked submissions, 2: link to logs page */
				esc_html__( '%1$d submissions blocked. %2$s', 'onsite-spam-guard' ),
				absint( $count ),
				'<a href="' . esc_url( admin_url( 'admin.php?page=onsite-spam-guard-spam-logs' ) ) . '">' .
				esc_html__( 'View spam logs →', 'onsite-spam-guard' ) . '</a>'
			);
			echo '</p></div>';
		}

		$tabs = self::tabs();

		echo '<div class="onsite-spam-guard-settings">';

		// Tab navigation (revealed and wired up by the admin script; without
		// JavaScript the bar is hidden and every panel is shown, so nothing
		// becomes unreachable).
		echo '<h2 class="nav-tab-wrapper onsite-spam-guard-tabs">';
		$first = true;
		foreach ( $tabs as $tab_id => $tab ) {
			printf(
				'<a href="#" class="nav-tab%1$s" data-sss-tab="%2$s">%3$s</a>',
				$first ? ' nav-tab-active' : '',
				esc_attr( $tab_id ),
				esc_html( $tab['label'] )
			);
			$first = false;
		}
		echo '</h2>';

		echo '<form method="post" action="options.php">';
		settings_fields( 'onsite-spam-guard' );

		$first = true;
		foreach ( $tabs as $tab_id => $tab ) {
			printf(
				'<div class="onsite-spam-guard-tab-panel%1$s" data-sss-panel="%2$s">',
				$first ? ' is-active' : '',
				esc_attr( $tab_id )
			);
			do_settings_sections( $tab['page'] );
			echo '</div>';
			$first = false;
		}

		submit_button();
		echo '</form>';
		echo '</div>'; // .onsite-spam-guard-settings
		echo '</div>'; // .wrap
	}

	/**
	 * Handle Spam Logs actions that end in a redirect.
	 *
	 * Runs on `load-{$page_hook}`, before any output. It used to run inside the
	 * render callback, after the admin header had printed; the redirect then
	 * worked only where something happened to buffer the whole page. On a
	 * typical host the 4 KB output buffer had already flushed, so the redirect
	 * failed with "headers already sent" and `exit` left a truncated page —
	 * with the logs deleted and no confirmation shown.
	 */
	public static function handle_logs_actions(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// The nonce is specific to this action, so verifying it first also
		// establishes that "clear all" is what was requested.
		$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';

		if ( ! wp_verify_nonce( $nonce, 'simple_spam_shield_clear_all_logs' ) ) {
			return;
		}

		$action = isset( $_GET['action'] ) ? sanitize_text_field( wp_unslash( $_GET['action'] ) ) : '';

		if ( 'clear_all' !== $action ) {
			return;
		}

		Database_Manager::delete_all();
		wp_safe_redirect( admin_url( 'admin.php?page=onsite-spam-guard-spam-logs&cleared=1' ) );
		exit;
	}

	/**
	 * Render the Spam Logs page with WP_List_Table.
	 */
	public static function render_logs_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// Load the list table class.
		require_once SIMPLE_SPAM_SHIELD_DIR . 'admin/class-spam-logs-list-table.php';
		$table = new \Simple_Spam_Shield\Admin\Spam_Logs_List_Table();
		$table->prepare_items();

		echo '<div class="wrap">';
		echo '<h1 class="wp-heading-inline">' . esc_html__( 'Spam Logs', 'onsite-spam-guard' ) . '</h1>';
		echo '<a href="' . esc_url( admin_url( 'admin.php?page=' . Submission_Test::PAGE ) ) . '" class="page-title-action">' . esc_html__( 'Test a Submission', 'onsite-spam-guard' ) . '</a>';

		// Show success notices. `cleared` only chooses whether to display a
		// confirmation after handle_logs_actions() redirects; it changes nothing,
		// so it carries no nonce — the same pattern as core's `?updated=1`.
		if ( isset( $_GET['cleared'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only flag set by our own redirect.
			echo '<div class="notice notice-success is-dismissible"><p>' .
				esc_html__( 'All spam logs cleared.', 'onsite-spam-guard' ) . '</p></div>';
		}

		$count = Database_Manager::get_count();
		if ( $count > 0 ) {
			$clear_url = wp_nonce_url(
				admin_url( 'admin.php?page=onsite-spam-guard-spam-logs&action=clear_all' ),
				'simple_spam_shield_clear_all_logs'
			);
			echo '<a href="' . esc_url( $clear_url ) . '" class="page-title-action" onclick="return confirm(\'' .
				esc_js( __( 'Delete all log entries?', 'onsite-spam-guard' ) ) . '\')">' .
				esc_html__( 'Clear all logs', 'onsite-spam-guard' ) . '</a>';
		}

		// 7-day blocked-submission summary (cached). When entries inside the
		// week were removed, it counts from when the log is complete instead,
		// and says so, rather than undercounting during exactly the floods
		// the size limit exists for.
		$stats = Database_Manager::get_stats();
		$from  = $stats['complete_since'] > 0
			? wp_date( (string) get_option( 'date_format', 'F j, Y' ) . ' ' . (string) get_option( 'time_format', 'g:i a' ), $stats['complete_since'] )
			: '';
		if ( $stats['week_total'] > 0 ) {
			echo '<p class="description">';
			if ( '' === $from ) {
				printf(
					/* translators: %d: number of submissions blocked in the last 7 days. */
					esc_html__( 'Blocked in the last 7 days: %d.', 'onsite-spam-guard' ),
					absint( $stats['week_total'] )
				);
			} else {
				printf(
					/* translators: 1: date and time the complete count begins, 2: number of submissions blocked since then. */
					esc_html__( 'Blocked since %1$s: %2$d.', 'onsite-spam-guard' ),
					esc_html( $from ),
					absint( $stats['week_total'] )
				);
			}
			if ( '' !== $stats['top_guard'] ) {
				echo ' ';
				printf(
					/* translators: 1: guard name, 2: number of blocks by that guard. */
					esc_html__( 'Most active guard: %1$s (%2$d).', 'onsite-spam-guard' ),
					esc_html( $stats['top_guard'] ),
					absint( $stats['top_count'] )
				);
			}
			echo '</p>';
		}

		if ( $stats['week_monitored'] > 0 ) {
			echo '<p class="description">';
			if ( '' === $from ) {
				printf(
					/* translators: %d: submissions monitor mode let through in the last 7 days that would otherwise have been blocked. */
					esc_html__( 'Would have blocked in the last 7 days, but let through by monitor mode: %d.', 'onsite-spam-guard' ),
					absint( $stats['week_monitored'] )
				);
			} else {
				printf(
					/* translators: 1: date and time the complete count begins, 2: submissions monitor mode let through since then that would otherwise have been blocked. */
					esc_html__( 'Would have blocked since %1$s, but let through by monitor mode: %2$d.', 'onsite-spam-guard' ),
					esc_html( $from ),
					absint( $stats['week_monitored'] )
				);
			}
			echo '</p>';
		}

		if ( $stats['week_log_only'] > 0 ) {
			echo '<p class="description">';
			if ( '' === $from ) {
				printf(
					/* translators: %d: submissions in the last 7 days that only checks set to "Log only" objected to. */
					esc_html__( 'Objected to in the last 7 days only by checks set to "Log only", and let through: %d.', 'onsite-spam-guard' ),
					absint( $stats['week_log_only'] )
				);
			} else {
				printf(
					/* translators: 1: date and time the complete count begins, 2: submissions since then that only checks set to "Log only" objected to. */
					esc_html__( 'Objected to since %1$s only by checks set to "Log only", and let through: %2$d.', 'onsite-spam-guard' ),
					esc_html( $from ),
					absint( $stats['week_log_only'] )
				);
			}
			echo '</p>';
		}

		if ( '' !== $from && ( $stats['week_total'] > 0 || $stats['week_monitored'] > 0 || $stats['week_log_only'] > 0 ) ) {
			echo '<p class="description">';
			if ( 'cap' === $stats['partial'] ) {
				printf(
					/* translators: %s: the most entries the log keeps, e.g. "50,000". */
					esc_html__( 'Older entries were deleted to keep the log within its limit of %s entries, so these counts start later than a week ago.', 'onsite-spam-guard' ),
					esc_html( number_format_i18n( Database_Manager::max_entries() ) )
				);
			} else {
				esc_html_e( 'Entries are deleted sooner than a week after they are logged, so these counts start later than a week ago.', 'onsite-spam-guard' );
			}
			echo '</p>';
		}

		// The owner's own spam / not-spam decisions on saved responses, counted
		// against the verdict the plugin gave each one.
		$decisions = Decisions::totals();
		$contexts  = Contexts::all();
		foreach ( array_keys( $decisions['counts'] ) as $context ) {
			$described = Decisions::describe( (string) $context );
			if ( '' === $described || null === $decisions['since'] ) {
				continue;
			}
			echo '<p class="description">';
			printf(
				/* translators: 1: form type, e.g. "Jetpack contact forms", 2: date counting began, 3: list of counts, e.g. "2 responses it blocked you marked not spam". */
				esc_html__( '%1$s, your decisions since %2$s: %3$s.', 'onsite-spam-guard' ),
				esc_html( $contexts[ $context ]['label'] ?? (string) $context ),
				esc_html( wp_date( (string) get_option( 'date_format', 'F j, Y' ), $decisions['since'] ) ),
				esc_html( $described )
			);
			echo '</p>';
		}

		echo '<form method="get">';
		echo '<input type="hidden" name="page" value="onsite-spam-guard-spam-logs">';
		$table->display();
		echo '</form>';
		echo '</div>';
	}

	// ------------------------------------------------------------------
	// Field helpers
	// ------------------------------------------------------------------

	/**
	 * Register a toggle (checkbox) setting + field on a given tab page.
	 */
	private static function add_toggle( string $option, string $label, string $page, string $section, bool $default ): void {
		register_setting( 'onsite-spam-guard', $option, [
			'type'              => 'boolean',
			'sanitize_callback' => 'rest_sanitize_boolean',
			'default'           => $default,
		] );

		add_settings_field( $option, $label, function () use ( $option, $default ) {
			printf(
				'<input type="checkbox" name="%s" value="1" %s>',
				esc_attr( $option ),
				checked( get_option( $option, $default ), true, false )
			);
		}, $page, $section );
	}

	/**
	 * Register a guard's two settings — enabled, and log only — and the one
	 * field that shows them, with what a check on trial has caught so far.
	 *
	 * @param string               $slug    Guard slug.
	 * @param array<string, mixed> $def     Guard definition.
	 * @param string               $page    Settings page.
	 * @param string               $section Settings section.
	 */
	private static function add_guard_field( string $slug, array $def, string $page, string $section ): void {
		$enabled          = "simple_spam_shield_{$slug}_enabled";
		$log_only         = Guard_Runner::log_only_option( $slug );
		$enabled_default  = (bool) ( $def['enabled_by_default'] ?? true );
		$log_only_default = Guard_Runner::log_only_by_default( $def );

		foreach ( [
			$enabled  => $enabled_default,
			$log_only => $log_only_default,
		] as $option => $default ) {
			register_setting( 'onsite-spam-guard', $option, [
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => $default,
			] );
		}

		add_settings_field( $enabled, (string) ( $def['label'] ?? $slug ), function () use ( $slug, $def, $enabled, $log_only, $enabled_default, $log_only_default ) {
			$is_enabled  = (bool) get_option( $enabled, $enabled_default );
			$is_log_only = (bool) get_option( $log_only, $log_only_default );

			printf(
				'<label><input type="checkbox" name="%s" id="%s" value="1" %s> %s</label> &nbsp; ',
				esc_attr( $enabled ),
				esc_attr( $enabled ),
				checked( $is_enabled, true, false ),
				esc_html__( 'Enabled', 'onsite-spam-guard' )
			);
			printf(
				'<label><input type="checkbox" name="%s" value="1" %s> %s</label>',
				esc_attr( $log_only ),
				checked( $is_log_only, true, false ),
				esc_html__( 'Log only', 'onsite-spam-guard' )
			);

			if ( ! empty( $def['description'] ) && is_string( $def['description'] ) ) {
				echo '<p class="description">' . esc_html( $def['description'] ) . '</p>';
			}

			if ( $is_enabled && $is_log_only ) {
				echo '<p class="description">' . wp_kses( self::trial_record( $slug ), [ 'a' => [ 'href' => [] ] ] ) . '</p>';
			}
		}, $page, $section, [ 'label_for' => $enabled ] );
	}

	/**
	 * What a check on trial has caught so far: the submissions only it (or
	 * only checks on trial) objected to that are still in the log, and the
	 * owner's own spam or not-spam decisions on responses it flagged.
	 *
	 * @param string $slug Guard slug.
	 * @return string HTML: plain text and at most one link.
	 */
	private static function trial_record( string $slug ): string {
		static $logged = null;
		$logged      ??= Database_Manager::log_only_by_guard();

		$count = (int) ( $logged[ $slug ] ?? 0 );
		$link  = '';

		if ( ! (bool) get_option( 'simple_spam_shield_log_blocked', true ) ) {
			$text = esc_html__( 'Logging is off, so nothing it catches is recorded. Turn logging on in the Logging tab to see its record.', 'onsite-spam-guard' );
		} elseif ( 0 === $count ) {
			$text = esc_html__( 'Nothing logged yet: no submission still in the log was objected to by this check alone.', 'onsite-spam-guard' );
		} else {
			$text = sprintf(
				/* translators: %d: number of log entries. */
				esc_html( _n( 'Logged %d submission that blocking with this check would have stopped.', 'Logged %d submissions that blocking with this check would have stopped.', $count, 'onsite-spam-guard' ) ),
				$count
			);
			$link = ' <a href="' . esc_url( admin_url( 'admin.php?page=onsite-spam-guard-spam-logs&filter_outcome=' . Database_Manager::OUTCOME_LOG_ONLY ) ) . '">' . esc_html__( 'View them', 'onsite-spam-guard' ) . '</a>';
		}

		$guards   = Decisions::totals()['guards'];
		$counts   = isset( $guards[ $slug ] ) && is_array( $guards[ $slug ] ) ? $guards[ $slug ] : [];
		$spam     = max( 0, (int) ( $counts[ Decisions::SPAM ] ?? 0 ) );
		$not_spam = max( 0, (int) ( $counts[ Decisions::NOT_SPAM ] ?? 0 ) );

		if ( $spam + $not_spam > 0 ) {
			$text .= ' ' . sprintf(
				/* translators: 1: responses marked as spam, 2: responses marked as not spam. */
				esc_html__( 'Of the Jetpack responses it flagged, you marked %1$d as spam and %2$d as not spam.', 'onsite-spam-guard' ),
				$spam,
				$not_spam
			);
		}

		return $text . $link;
	}

	/**
	 * Register a number input setting + field on a given tab page.
	 */
	private static function add_number( string $option, string $label, string $page, string $section, int $default, int $min, int $max, string $suffix = '' ): void {
		register_setting( 'onsite-spam-guard', $option, [
			'type'              => 'integer',
			// Clamp to the field's own range rather than using absint(): the
			// min/max attributes are client-side only, and absint() takes the
			// absolute value, so -5 arrived as 5 instead of the floor. Two of
			// these settings are transient lifetimes, where a stored 0 means
			// "never expires" and would make a block permanent.
			'sanitize_callback' => static function ( $value ) use ( $min, $max ): int {
				return max( $min, min( $max, (int) $value ) );
			},
			'default'           => $default,
		] );

		add_settings_field( $option, $label, function () use ( $option, $default, $min, $max, $suffix ) {
			$value = get_option( $option, $default );
			printf(
				'<input type="number" name="%s" value="%d" min="%d" max="%d" class="%s">',
				esc_attr( $option ),
				esc_attr( $value ),
				absint( $min ),
				absint( $max ),
				esc_attr( self::number_class( $max ) )
			);
			if ( $suffix ) {
				echo ' ' . esc_html( $suffix );
			}
		}, $page, $section );
	}

	/**
	 * The class for a number field. WordPress's `small-text` number field shows
	 * about four digits, so a field whose range runs past that (a day in
	 * seconds, the log's entry limit) also gets room for its largest value.
	 *
	 * @param int $max The field's largest value.
	 */
	public static function number_class( int $max ): string {
		return strlen( (string) $max ) > 4 ? 'small-text onsite-spam-guard-wide-number' : 'small-text';
	}

	/**
	 * Register an integer override of a global setting, for one context.
	 *
	 * Blank means inherit, which is why this cannot reuse add_number(): an
	 * integer field has no way to express "unset", and storing 0 would be a real
	 * value rather than an absence. The stored value is a string for that
	 * reason — '' for inherit, the number otherwise.
	 */
	private static function add_number_override( string $option, string $context, string $label, string $page, string $section ): void {
		$name = Contexts::option( $option, $context );
		$min  = (int) Contexts::THRESHOLDS[ $option ]['min'];
		$max  = (int) Contexts::THRESHOLDS[ $option ]['max'];

		register_setting( 'onsite-spam-guard', $name, [
			'type'              => 'string',
			'sanitize_callback' => static function ( $value ) use ( $min, $max ): string {
				if ( '' === $value || null === $value ) {
					return '';
				}

				return (string) max( $min, min( $max, (int) $value ) );
			},
			'default'           => '',
		] );

		add_settings_field( $name, $label, static function () use ( $name, $option, $context, $min, $max ): void {
			printf(
				'<input type="number" name="%1$s" value="%2$s" min="%3$d" max="%4$d" step="1" class="%5$s"> <span class="description">%6$s</span>',
				esc_attr( $name ),
				esc_attr( (string) get_option( $name, '' ) ),
				absint( $min ),
				absint( $max ),
				esc_attr( self::number_class( $max ) ),
				esc_html( self::inherited_description( $option, $context ) )
			);
		}, $page, $section );
	}

	/**
	 * Register a per-form choice between the site-wide mode, enforcing, and
	 * monitoring.
	 *
	 * Stored as '' (inherit), 'enforce' or 'monitor'. A per-form setting wins
	 * in either direction, so one form can be trialled while the rest are
	 * enforced — the usual way to roll out a new integration safely.
	 */
	private static function add_mode_override( string $context, string $page, string $section ): void {
		$name = Contexts::option( 'simple_spam_shield_monitor_mode', $context );

		register_setting( 'onsite-spam-guard', $name, [
			'type'              => 'string',
			'sanitize_callback' => static function ( $value ): string {
				return in_array( $value, [ 'enforce', 'monitor' ], true ) ? $value : '';
			},
			'default'           => '',
		] );

		add_settings_field( $name, __( 'Mode', 'onsite-spam-guard' ), static function () use ( $name ): void {
			$value   = (string) get_option( $name, '' );
			$choices = [
				''        => __( 'Use the site-wide setting', 'onsite-spam-guard' ),
				'enforce' => __( 'Enforce — block submissions', 'onsite-spam-guard' ),
				'monitor' => __( 'Monitor — log only, block nothing', 'onsite-spam-guard' ),
			];

			// Sized to its longest option, a select leaves the chevron pressed
			// against the text; a minimum width gives it room.
			printf( '<select name="%s" style="min-width:20em">', esc_attr( $name ) );
			foreach ( $choices as $key => $label ) {
				printf( '<option value="%s"%s>%s</option>', esc_attr( $key ), selected( $value, $key, false ), esc_html( $label ) );
			}
			echo '</select>';
		}, $page, $section );
	}

	/**
	 * Register a float override of a global setting, for one context.
	 *
	 * Separate from add_number_override() only because the behavioral threshold
	 * is a 0.0-1.0 score rather than a whole number.
	 */
	private static function add_float_override( string $option, string $context, string $label, string $page, string $section ): void {
		$name = Contexts::option( $option, $context );
		$min  = (float) Contexts::THRESHOLDS[ $option ]['min'];
		$max  = (float) Contexts::THRESHOLDS[ $option ]['max'];

		register_setting( 'onsite-spam-guard', $name, [
			'type'              => 'string',
			'sanitize_callback' => static function ( $value ) use ( $min, $max ): string {
				if ( '' === $value || null === $value ) {
					return '';
				}

				return (string) max( $min, min( $max, (float) $value ) );
			},
			'default'           => '',
		] );

		add_settings_field( $name, $label, static function () use ( $name, $option, $context, $min, $max ): void {
			printf(
				'<input type="number" name="%1$s" value="%2$s" min="%3$s" max="%4$s" step="0.1" class="small-text"> <span class="description">%5$s</span>',
				esc_attr( $name ),
				esc_attr( (string) get_option( $name, '' ) ),
				esc_attr( (string) $min ),
				esc_attr( (string) $max ),
				esc_html( self::inherited_description( $option, $context ) )
			);
		}, $page, $section );
	}

	/**
	 * What a blank Per-form field means for this form: the value it inherits,
	 * and whether that is the site-wide setting or the default its
	 * registration supplies. Resolved by Contexts::inherited(), the same
	 * function the guards use, so the page cannot describe one value while a
	 * different one is enforced.
	 */
	private static function inherited_description( string $option, string $context ): string {
		$inherited = Contexts::inherited( $option, $context, Contexts::THRESHOLDS[ $option ]['default'] );

		return 'context' === $inherited['source']
			? sprintf(
				/* translators: %s: the value this form inherits when the field is blank. */
				__( 'blank = use the default for this form (%s)', 'onsite-spam-guard' ),
				(string) $inherited['value']
			)
			: sprintf(
				/* translators: %s: the global value this form inherits when the field is blank. */
				__( 'blank = use the global value (%s)', 'onsite-spam-guard' ),
				(string) $inherited['value']
			);
	}
}
