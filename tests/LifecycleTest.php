<?php
declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use Simple_Spam_Shield\Core\Config;
use Simple_Spam_Shield\Core\Lifecycle;

/** Setting sites up and tearing them down, on a single site and a network (#2). */
final class LifecycleTest extends TestCase {

	protected function setUp(): void {
		Config::init( SIMPLE_SPAM_SHIELD_PLUGIN_ROOT . '/config/' );
		$GLOBALS['simple_spam_shield_test_options']       = [];
		$GLOBALS['simple_spam_shield_test_filters']       = [];
		$GLOBALS['simple_spam_shield_test_transients']    = [];
		$GLOBALS['simple_spam_shield_test_cron']          = [];
		$GLOBALS['simple_spam_shield_test_multisite']     = false;
		$GLOBALS['simple_spam_shield_test_large_network'] = false;
		$GLOBALS['simple_spam_shield_test_sites']         = [ 1 ];
		$GLOBALS['simple_spam_shield_test_blog_id']       = 1;
		$GLOBALS['simple_spam_shield_test_blog_stack']    = [];
	}

	/** The defaults in config/settings.json, keyed by option name. */
	private function defaults(): array {
		$settings = json_decode( (string) file_get_contents( SIMPLE_SPAM_SHIELD_PLUGIN_ROOT . '/config/settings.json' ), true );
		$options  = [];
		foreach ( $settings['defaults'] as $key => $value ) {
			$options[ "simple_spam_shield_{$key}" ] = $value;
		}
		return $options;
	}

	/** A network of three sites, each with the purge scheduled. */
	private function network(): void {
		$GLOBALS['simple_spam_shield_test_multisite'] = true;
		$GLOBALS['simple_spam_shield_test_sites']     = [ 1, 2, 3 ];
		foreach ( [ 1, 2, 3 ] as $site ) {
			$GLOBALS['simple_spam_shield_test_cron'][ $site ][ Lifecycle::PURGE_HOOK ] = 1;
		}
	}

	private function scheduled_on( int $site ): bool {
		return isset( $GLOBALS['simple_spam_shield_test_cron'][ $site ][ Lifecycle::PURGE_HOOK ] );
	}

	// --- defaults -------------------------------------------------------------

	public function test_a_site_without_settings_gets_every_default(): void {
		Lifecycle::maybe_seed_defaults();

		foreach ( $this->defaults() as $option => $value ) {
			$this->assertSame( $value, $GLOBALS['simple_spam_shield_test_options'][ $option ] ?? null, $option );
		}
	}

	public function test_the_keyword_list_is_seeded_where_its_fallback_is_empty(): void {
		Lifecycle::maybe_seed_defaults();

		$this->assertNotSame( '', get_option( 'simple_spam_shield_blocked_keywords', '' ) );
	}

	public function test_seeding_records_the_version(): void {
		Lifecycle::maybe_seed_defaults();

		$this->assertSame( SIMPLE_SPAM_SHIELD_VERSION, get_option( Lifecycle::SEEDED_KEY ) );
	}

	public function test_a_setting_the_site_already_has_is_left_alone_even_empty(): void {
		update_option( 'simple_spam_shield_blocked_keywords', '' );
		update_option( 'simple_spam_shield_link_limit_max', 7 );

		Lifecycle::maybe_seed_defaults();

		$this->assertSame( '', get_option( 'simple_spam_shield_blocked_keywords' ) );
		$this->assertSame( 7, get_option( 'simple_spam_shield_link_limit_max' ) );
	}

	public function test_defaults_are_seeded_once_per_version(): void {
		Lifecycle::maybe_seed_defaults();
		delete_option( 'simple_spam_shield_log_ip' );

		Lifecycle::maybe_seed_defaults();
		$this->assertFalse( get_option( 'simple_spam_shield_log_ip' ), 'not again for the same version' );

		update_option( Lifecycle::SEEDED_KEY, '0.9.0' );
		Lifecycle::maybe_seed_defaults();
		$this->assertSame( 'full', get_option( 'simple_spam_shield_log_ip' ), 'again after an update' );
	}

	// --- reviews, checked as comments before 1.9.0 ---------------------------

	/**
	 * A site set up by a release before 1.9.0, which recorded no version.
	 * A switched-off setting is stored as '', as WordPress stores false.
	 */
	private function before_1_9( array $options ): void {
		$GLOBALS['simple_spam_shield_test_options'] = $options + [
			'simple_spam_shield_protect_comments' => true,
		];
	}

	public function test_reviews_keep_the_protection_they_had_as_comments(): void {
		$this->before_1_9( [ 'simple_spam_shield_protect_woo_reviews' => '' ] );

		Lifecycle::maybe_seed_defaults();

		$this->assertTrue( (bool) get_option( 'simple_spam_shield_protect_woo_reviews' ) );
	}

	public function test_comment_overrides_the_reviews_lack_are_copied_to_them(): void {
		$this->before_1_9(
			[
				'simple_spam_shield_link_limit_max__comment'      => '7',
				'simple_spam_shield_monitor_mode__comment'        => 'monitor',
				'simple_spam_shield_rate_limit_max__comment'      => '5',
				'simple_spam_shield_rate_limit_max__woo_review'   => '20',
				'simple_spam_shield_time_gate_seconds__comment'   => '',
				'simple_spam_shield_time_gate_seconds__woo_review' => '',
			]
		);

		Lifecycle::maybe_seed_defaults();

		$this->assertSame( '7', get_option( 'simple_spam_shield_link_limit_max__woo_review' ) );
		$this->assertSame( 'monitor', get_option( 'simple_spam_shield_monitor_mode__woo_review' ) );
		$this->assertSame( '20', get_option( 'simple_spam_shield_rate_limit_max__woo_review' ), 'a review override the owner set is kept' );
		$this->assertSame( '', get_option( 'simple_spam_shield_time_gate_seconds__woo_review' ), 'an empty comment override is not copied' );
	}

	public function test_without_comment_protection_reviews_follow_their_own_setting(): void {
		// Reviews were unchecked before 1.9.0 on this site.
		$this->before_1_9(
			[
				'simple_spam_shield_protect_comments'        => '',
				'simple_spam_shield_protect_woo_reviews'     => '',
				'simple_spam_shield_link_limit_max__comment' => '7',
			]
		);

		Lifecycle::maybe_seed_defaults();

		$this->assertFalse( (bool) get_option( 'simple_spam_shield_protect_woo_reviews' ) );
		$this->assertFalse( get_option( 'simple_spam_shield_link_limit_max__woo_review' ) );
	}

	public function test_reviews_switched_off_on_1_9_or_later_stay_off(): void {
		$this->before_1_9(
			[
				Lifecycle::SEEDED_KEY                        => '1.9.0',
				'simple_spam_shield_protect_woo_reviews'     => '',
				'simple_spam_shield_link_limit_max__comment' => '7',
			]
		);

		Lifecycle::seed_defaults();

		$this->assertFalse( (bool) get_option( 'simple_spam_shield_protect_woo_reviews' ) );
		$this->assertFalse( get_option( 'simple_spam_shield_link_limit_max__woo_review' ) );
	}

	public function test_a_site_last_set_up_before_1_9_is_migrated(): void {
		$this->before_1_9(
			[
				Lifecycle::SEEDED_KEY                    => '1.8.0',
				'simple_spam_shield_protect_woo_reviews' => '',
			]
		);

		Lifecycle::seed_defaults();

		$this->assertTrue( (bool) get_option( 'simple_spam_shield_protect_woo_reviews' ) );
	}

	public function test_a_fresh_install_is_not_migrated(): void {
		// What activation runs first, on a site with no settings yet.
		Lifecycle::seed_defaults();

		$this->assertSame( $this->defaults()['simple_spam_shield_protect_woo_reviews'], get_option( 'simple_spam_shield_protect_woo_reviews' ) );
		$this->assertFalse( get_option( 'simple_spam_shield_monitor_mode__woo_review' ) );
	}

	public function test_init_seeds_and_registers_the_table_drop(): void {
		Lifecycle::init();

		$this->assertSame( SIMPLE_SPAM_SHIELD_VERSION, get_option( Lifecycle::SEEDED_KEY ) );
		$this->assertNotEmpty( $GLOBALS['simple_spam_shield_test_filters']['wpmu_drop_tables'] ?? [] );
	}

	// --- activation -------------------------------------------------------------

	public function test_activation_seeds_and_schedules_the_purge(): void {
		update_option( 'simple_spam_shield_db_version', '1.3' );

		Lifecycle::activate();

		$this->assertSame( SIMPLE_SPAM_SHIELD_VERSION, get_option( Lifecycle::SEEDED_KEY ) );
		$this->assertTrue( $this->scheduled_on( 1 ) );
	}

	public function test_scheduling_the_purge_keeps_an_existing_event(): void {
		$GLOBALS['simple_spam_shield_test_cron'][1][ Lifecycle::PURGE_HOOK ] = 42;

		Lifecycle::schedule_purge();

		$this->assertSame( 42, wp_next_scheduled( Lifecycle::PURGE_HOOK ) );
	}

	// --- deactivation -------------------------------------------------------------

	public function test_deactivation_on_a_single_site_clears_its_purge_and_summary(): void {
		$GLOBALS['simple_spam_shield_test_cron'][1][ Lifecycle::PURGE_HOOK ] = 1;
		set_transient( 'simple_spam_shield_stats', [ 'week_total' => 1 ] );

		Lifecycle::deactivate( false );

		$this->assertFalse( $this->scheduled_on( 1 ) );
		$this->assertFalse( get_transient( 'simple_spam_shield_stats' ) );
	}

	public function test_network_deactivation_clears_every_site(): void {
		$this->network();
		$GLOBALS['simple_spam_shield_test_blog_id'] = 2;

		Lifecycle::deactivate( true );

		foreach ( [ 1, 2, 3 ] as $site ) {
			$this->assertFalse( $this->scheduled_on( $site ), "site {$site}" );
		}
		$this->assertSame( 2, $GLOBALS['simple_spam_shield_test_blog_id'], 'the current site is restored' );
		$this->assertSame( [], $GLOBALS['simple_spam_shield_test_blog_stack'] );
	}

	public function test_deactivating_one_site_of_a_network_leaves_the_others(): void {
		$this->network();
		$GLOBALS['simple_spam_shield_test_blog_id'] = 2;

		Lifecycle::deactivate( false );

		$this->assertFalse( $this->scheduled_on( 2 ) );
		$this->assertTrue( $this->scheduled_on( 1 ) );
		$this->assertTrue( $this->scheduled_on( 3 ) );
	}

	public function test_a_large_network_is_spared_the_loop(): void {
		$this->network();
		$GLOBALS['simple_spam_shield_test_large_network'] = true;

		Lifecycle::deactivate( true );

		$this->assertFalse( $this->scheduled_on( 1 ) );
		$this->assertTrue( $this->scheduled_on( 2 ) );
	}

	public function test_network_wide_without_a_network_clears_the_one_site(): void {
		$GLOBALS['simple_spam_shield_test_cron'][1][ Lifecycle::PURGE_HOOK ] = 1;

		Lifecycle::deactivate( true );

		$this->assertFalse( $this->scheduled_on( 1 ) );
	}

	// --- a deleted subsite ------------------------------------------------------------

	public function test_a_deleted_site_s_log_table_is_dropped_with_it(): void {
		$tables = Lifecycle::drop_site_table( [ 'wp_3_posts' ], 3 );

		$this->assertSame( [ 'wp_3_posts', 'wp_3_simple_spam_shield_spam_logs' ], $tables );
	}

	public function test_a_malformed_table_list_is_passed_through(): void {
		$this->assertSame( 'not an array', Lifecycle::drop_site_table( 'not an array', 3 ) );
	}
}
