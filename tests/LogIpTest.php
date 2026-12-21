<?php
declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use Simple_Spam_Shield\Core\Admin;
use Simple_Spam_Shield\Core\Config;
use Simple_Spam_Shield\Core\Database_Manager;
use Simple_Spam_Shield\Core\Guard_Runner;
use Simple_Spam_Shield\Core\Request;
use Simple_Spam_Shield\Integrations\Jetpack_Forms;

/**
 * How much of each visitor's address the log keeps, and following Jetpack's
 * forget-IP filter on Jetpack forms (#77). Addresses are from the
 * documentation ranges.
 */
final class LogIpTest extends TestCase {

	private const SECRET = 'iiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiii';

	protected function setUp(): void {
		Config::init( SIMPLE_SPAM_SHIELD_PLUGIN_ROOT . '/config/' );
		$GLOBALS['simple_spam_shield_test_options']               = [
			'simple_spam_shield_enabled'      => true,
			'simple_spam_shield_log_blocked'  => true,
			'simple_spam_shield_token_secret' => self::SECRET,
		];
		$GLOBALS['simple_spam_shield_test_transients']            = [];
		$GLOBALS['simple_spam_shield_test_transient_expirations'] = [];
		$GLOBALS['simple_spam_shield_test_filters']               = [];
		$GLOBALS['simple_spam_shield_test_actions']               = [];
		$GLOBALS['simple_spam_shield_test_log_rows']              = [];
		$GLOBALS['simple_spam_shield_test_queries']               = [];
		$GLOBALS['simple_spam_shield_test_executed']              = [];
		$GLOBALS['simple_spam_shield_test_col']                   = [];
		$GLOBALS['simple_spam_shield_test_affected']              = 0;
		$GLOBALS['simple_spam_shield_test_privacy_policy']        = [];
		$_SERVER['REMOTE_ADDR']                                   = '192.0.2.15';

		Guard_Runner::init();
	}

	protected function tearDown(): void {
		$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
	}

	private function mode( string $mode ): void {
		$GLOBALS['simple_spam_shield_test_options'][ Request::LOG_IP_OPTION ] = $mode;
	}

	// --- the setting ----------------------------------------------------------

	public function test_the_full_address_is_kept_by_default(): void {
		$this->assertSame( Request::LOG_IP_FULL, Request::log_ip_mode() );
		$this->assertSame( '192.0.2.15', Request::ip_to_log( 'comment' ) );
	}

	public function test_an_unknown_stored_value_counts_as_the_default(): void {
		$this->mode( 'partial' );

		$this->assertSame( Request::LOG_IP_FULL, Request::log_ip_mode() );
	}

	public function test_activation_stores_the_default(): void {
		$this->assertSame( Request::LOG_IP_FULL, Config::get( 'settings', 'defaults', [] )['log_ip'] ?? null );
	}

	public function test_a_shortened_ipv4_address_loses_its_last_octet(): void {
		$this->mode( Request::LOG_IP_SHORTENED );

		$this->assertSame( '192.0.2.0', Request::ip_to_log( 'comment' ) );
	}

	public function test_a_shortened_ipv6_address_keeps_its_network(): void {
		$this->mode( Request::LOG_IP_SHORTENED );
		$_SERVER['REMOTE_ADDR'] = '2001:db8:1:2:3:4:5:6';

		$this->assertSame( '2001:db8:1:2::', Request::ip_to_log( 'comment' ) );
	}

	public function test_no_address_is_kept_when_set_to_none(): void {
		$this->mode( Request::LOG_IP_NONE );

		$this->assertSame( '', Request::ip_to_log( 'comment' ) );
	}

	public function test_reduce_leaves_an_empty_address_empty(): void {
		$this->assertSame( '', Request::reduce( '', Request::LOG_IP_SHORTENED ) );
		$this->assertSame( '', Request::reduce( '', Request::LOG_IP_FULL ) );
	}

	public function test_the_checks_still_see_the_full_address(): void {
		$this->mode( Request::LOG_IP_NONE );

		$this->assertSame( '192.0.2.15', Request::ip() );
		$this->assertSame( '192.0.2.15', Request::sender() );
	}

	// --- the filter -------------------------------------------------------------

	public function test_the_filter_sees_the_reduced_and_the_full_address(): void {
		$this->mode( Request::LOG_IP_SHORTENED );
		$seen = [];
		add_filter( 'simple_spam_shield_logged_ip', static function ( $logged, $ip, $context ) use ( &$seen ) {
			$seen = [ $logged, $ip, $context ];
			return 'filtered';
		} );

		$this->assertSame( 'filtered', Request::ip_to_log( 'cf7' ) );
		$this->assertSame( [ '192.0.2.0', '192.0.2.15', 'cf7' ], $seen );
	}

	public function test_a_filter_returning_nonsense_logs_no_address(): void {
		add_filter( 'simple_spam_shield_logged_ip', static fn() => [ 'not', 'a', 'string' ] );

		$this->assertSame( '', Request::ip_to_log( 'comment' ) );
	}

	// --- Jetpack's forget-IP filter ------------------------------------------------

	public function test_the_jetpack_integration_follows_jetpacks_filter(): void {
		Jetpack_Forms::init();
		$asked = null;
		add_filter( 'jetpack_contact_form_forget_ip_address', static function ( $forget, $ip = null ) use ( &$asked ) {
			$asked = $ip;
			return true;
		} );

		$this->assertSame( '', Request::ip_to_log( Jetpack_Forms::CONTEXT ) );
		$this->assertSame( '192.0.2.15', $asked, 'Jetpack\'s filter gets the address, as Jetpack passes it' );
	}

	public function test_jetpacks_filter_only_applies_to_jetpack_forms(): void {
		Jetpack_Forms::init();
		add_filter( 'jetpack_contact_form_forget_ip_address', static fn() => true );

		$this->assertSame( '192.0.2.15', Request::ip_to_log( 'comment' ) );
	}

	public function test_jetpack_forms_keep_the_address_when_jetpack_does(): void {
		Jetpack_Forms::init();

		$this->assertSame( '192.0.2.15', Request::ip_to_log( Jetpack_Forms::CONTEXT ) );
	}

	public function test_the_jetpack_hook_is_registered_even_with_protection_off(): void {
		$GLOBALS['simple_spam_shield_test_options']['simple_spam_shield_protect_jetpack_forms'] = false;
		Jetpack_Forms::init();

		$this->assertContains( [ Jetpack_Forms::class, 'forget_ip' ], $GLOBALS['simple_spam_shield_test_filters']['simple_spam_shield_logged_ip'] ?? [] );
	}

	// --- what is logged -----------------------------------------------------------

	public function test_a_blocked_submission_is_logged_with_the_reduced_address(): void {
		$this->mode( Request::LOG_IP_SHORTENED );

		$verdict = Guard_Runner::run( [ 'content' => 'x', 'simple_spam_shield_website_url' => 'https://spam.example/' ], 'comment' );

		$this->assertInstanceOf( WP_Error::class, $verdict );
		$this->assertSame( '192.0.2.0', $GLOBALS['simple_spam_shield_test_log_rows'][0]['ip_address'] );
	}

	// --- entries already in the log -----------------------------------------------

	public function test_choosing_none_clears_every_logged_address(): void {
		$GLOBALS['simple_spam_shield_test_affected'] = 7;

		$this->assertSame( 7, Database_Manager::reduce_ips( Request::LOG_IP_NONE ) );

		$sql = (string) end( $GLOBALS['simple_spam_shield_test_executed'] );
		$this->assertStringContainsString( "SET ip_address = ''", $sql );
		$this->assertStringContainsString( "WHERE ip_address <> ''", $sql );
	}

	public function test_choosing_full_changes_nothing(): void {
		$GLOBALS['simple_spam_shield_test_col'] = [ '192.0.2.15' ];

		$this->assertSame( 0, Database_Manager::reduce_ips( Request::LOG_IP_FULL ) );
		$this->assertSame( [], $GLOBALS['simple_spam_shield_test_executed'] );
	}

	public function test_choosing_shortened_rewrites_each_address_once(): void {
		$GLOBALS['simple_spam_shield_test_col']      = [ '192.0.2.15', '192.0.2.0', '2001:db8:1:2:3:4:5:6', '198.51.100.7' ];
		$GLOBALS['simple_spam_shield_test_affected'] = 3;

		Database_Manager::reduce_ips( Request::LOG_IP_SHORTENED );

		$this->assertCount( 1, $GLOBALS['simple_spam_shield_test_executed'], 'one batch' );
		$query = end( $GLOBALS['simple_spam_shield_test_queries'] );
		$this->assertStringContainsString( 'CASE ip_address WHEN %s THEN %s WHEN %s THEN %s WHEN %s THEN %s END', $query['query'] );
		$this->assertStringContainsString( 'IN (%s,%s,%s)', $query['query'] );
		$this->assertSame(
			[
				'192.0.2.15', '192.0.2.0',
				'2001:db8:1:2:3:4:5:6', '2001:db8:1:2::',
				'198.51.100.7', '198.51.100.0',
				'192.0.2.15', '2001:db8:1:2:3:4:5:6', '198.51.100.7',
			],
			$query['args'],
			'an address already shortened is left alone'
		);
	}

	public function test_a_long_log_is_rewritten_in_batches(): void {
		$ips = [];
		for ( $i = 0; $i < 501; $i++ ) {
			$ips[] = '10.' . intdiv( $i, 256 ) . '.' . ( $i % 256 ) . '.9';
		}
		$GLOBALS['simple_spam_shield_test_col']      = $ips;
		$GLOBALS['simple_spam_shield_test_affected'] = 1;

		$this->assertSame( 2, Database_Manager::reduce_ips( Request::LOG_IP_SHORTENED ) );
		$this->assertCount( 2, $GLOBALS['simple_spam_shield_test_executed'] );
	}

	public function test_nothing_to_shorten_runs_no_update(): void {
		$GLOBALS['simple_spam_shield_test_col'] = [ '192.0.2.0', '2001:db8:1:2::' ];

		$this->assertSame( 0, Database_Manager::reduce_ips( Request::LOG_IP_SHORTENED ) );
		$this->assertSame( [], $GLOBALS['simple_spam_shield_test_executed'] );
	}

	public function test_changing_the_setting_applies_it_to_the_log(): void {
		Database_Manager::init();
		$this->mode( Request::LOG_IP_NONE );

		do_action( 'update_option_' . Request::LOG_IP_OPTION, Request::LOG_IP_FULL, Request::LOG_IP_NONE, Request::LOG_IP_OPTION );
		$this->assertCount( 1, $GLOBALS['simple_spam_shield_test_executed'] );

		do_action( 'add_option_' . Request::LOG_IP_OPTION, Request::LOG_IP_OPTION, Request::LOG_IP_NONE );
		$this->assertCount( 2, $GLOBALS['simple_spam_shield_test_executed'], 'the first save of the setting counts too' );
	}

	// --- the suggested privacy-policy text --------------------------------------------

	private function policy(): string {
		Admin::add_privacy_policy_content();
		return (string) ( $GLOBALS['simple_spam_shield_test_privacy_policy']['Onsite Spam Guard'] ?? '' );
	}

	public function test_the_policy_names_the_full_address_by_default(): void {
		$this->assertStringContainsString( 'records the visitor IP address,', $this->policy() );
	}

	public function test_the_policy_says_when_the_address_is_shortened(): void {
		$this->mode( Request::LOG_IP_SHORTENED );

		$this->assertStringContainsString( 'a shortened form of the visitor IP address', $this->policy() );
	}

	public function test_the_policy_says_when_no_address_is_kept(): void {
		$this->mode( Request::LOG_IP_NONE );

		$policy = $this->policy();
		$this->assertStringContainsString( 'It does not record the visitor IP address.', $policy );
		$this->assertStringNotContainsString( 'records the visitor IP address', $policy );
	}
}
