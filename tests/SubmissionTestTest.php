<?php
declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use Simple_Spam_Shield\Core\Config;
use Simple_Spam_Shield\Core\Contexts;
use Simple_Spam_Shield\Core\Guard_Runner;
use Simple_Spam_Shield\Core\Submission_Test;
use Simple_Spam_Shield\Guards\Guard_Interface;

/** A guard from another plugin that records every call made to it. */
final class Submission_Test_Recording_Guard implements Guard_Interface {
	public static int $calls = 0;
	public function __construct( private string $slug = 'recording', private array $config = [] ) {}
	public function check( array $data, string $context ): \WP_Error|true {
		++self::$calls;
		return new \WP_Error( 'recorded', 'Recorded.' );
	}
	public function commit( array $data, string $context ): void {
		++self::$calls;
	}
	public function is_enabled(): bool {
		return true;
	}
	public function get_weight(): int {
		return 99;
	}
	public function get_slug(): string {
		return $this->slug;
	}
}

/** Test a submission (#59): verdicts without blocking, logging or counting. */
final class SubmissionTestTest extends TestCase {

	protected function setUp(): void {
		Config::init( SIMPLE_SPAM_SHIELD_PLUGIN_ROOT . '/config/' );
		$GLOBALS['simple_spam_shield_test_options']     = [ 'simple_spam_shield_blocked_keywords' => "casino\nviagra" ];
		$GLOBALS['simple_spam_shield_test_filters']     = [];
		$GLOBALS['simple_spam_shield_test_actions']     = [];
		$GLOBALS['simple_spam_shield_test_did_actions'] = [];
		$GLOBALS['simple_spam_shield_test_transients']  = [];
		$GLOBALS['simple_spam_shield_test_log_rows']    = [];
		$GLOBALS['simple_spam_shield_test_user_id']     = 1;
		$_SERVER['REMOTE_ADDR']                         = '198.51.100.7';
		$_SERVER['HTTP_USER_AGENT']                     = 'Admin browser';
		unset( $_SERVER['HTTP_X_FORWARDED_FOR'], $GLOBALS['simple_spam_shield_test_home_url'] );
		Submission_Test_Recording_Guard::$calls = 0;
		Guard_Runner::init();
	}

	protected function tearDown(): void {
		unset( $_SERVER['HTTP_USER_AGENT'] );
		$GLOBALS['simple_spam_shield_test_user_id'] = 0;
		$GLOBALS['simple_spam_shield_test_filters'] = [];
		Guard_Runner::init();
	}

	private function row( array $result, string $slug ): array {
		foreach ( $result['checks'] as $check ) {
			if ( $slug === $check['slug'] ) {
				return $check;
			}
		}
		$this->fail( "no row for {$slug}" );
	}

	public function test_a_blocked_keyword_would_block_and_says_why(): void {
		$result = Submission_Test::evaluate( [ 'content' => 'Best casino bonus here' ], 'comment' );

		$this->assertSame( 'blocked', $result['verdict'] );
		$this->assertSame( 'keyword_block', $result['deciding'] );
		$this->assertSame( Submission_Test::OBJECTS, $this->row( $result, 'keyword_block' )['status'] );
		$this->assertStringContainsString( 'blocked content', $this->row( $result, 'keyword_block' )['detail'] );
	}

	public function test_a_clean_message_passes(): void {
		$result = Submission_Test::evaluate( [ 'author' => 'Sam', 'content' => 'Lovely honey, thank you.' ], 'comment' );

		$this->assertSame( 'passed', $result['verdict'] );
		$this->assertSame( Submission_Test::PASSES, $this->row( $result, 'keyword_block' )['status'] );
	}

	public function test_the_checks_pasted_text_cannot_exercise_are_not_run_and_say_why(): void {
		$result = Submission_Test::evaluate( [ 'content' => 'Hello' ], 'comment' );

		foreach ( [ 'honeypot', 'time_gate', 'nonce' ] as $slug ) {
			$this->assertSame( Submission_Test::UNTESTED, $this->row( $result, $slug )['status'], $slug );
			$this->assertStringContainsString( 'browser', $this->row( $result, $slug )['detail'], $slug );
		}
		$this->assertStringContainsString( 'same sender', $this->row( $result, 'duplicate' )['detail'] );
	}

	public function test_the_rate_limit_is_not_run_so_it_spends_nothing(): void {
		update_option( 'simple_spam_shield_rate_limit_enabled', true );

		$result = Submission_Test::evaluate( [ 'content' => 'Hello' ], 'comment' );

		$this->assertSame( Submission_Test::UNTESTED, $this->row( $result, 'rate_limit' )['status'] );
		$this->assertStringContainsString( 'allowance', $this->row( $result, 'rate_limit' )['detail'] );
		$this->assertSame( [], $GLOBALS['simple_spam_shield_test_transients'] );
	}

	public function test_nothing_is_logged_announced_or_remembered(): void {
		$before = Guard_Runner::last_result();

		Submission_Test::evaluate( [ 'content' => 'casino casino' ], 'comment' );
		Submission_Test::evaluate( [ 'content' => 'A genuine message' ], 'comment' );

		$this->assertSame( [], $GLOBALS['simple_spam_shield_test_log_rows'], 'nothing logged' );
		$this->assertArrayNotHasKey( 'simple_spam_shield_blocked', $GLOBALS['simple_spam_shield_test_did_actions'], 'no block announced' );
		$this->assertSame( [], $GLOBALS['simple_spam_shield_test_transients'], 'no duplicate or rate-limit record' );
		$this->assertSame( $before, Guard_Runner::last_result(), 'the last verdict is untouched' );
	}

	public function test_the_form_s_own_threshold_applies(): void {
		$links = 'See https://a.example https://b.example https://c.example https://d.example';
		update_option( Contexts::option( 'simple_spam_shield_link_limit_max', 'jetpack_form' ), 10 );

		$this->assertSame( 'blocked', Submission_Test::evaluate( [ 'content' => $links ], 'comment' )['verdict'] );
		$this->assertSame( 'passed', Submission_Test::evaluate( [ 'content' => $links ], 'jetpack_form' )['verdict'] );
	}

	public function test_it_is_judged_as_an_anonymous_visitor_and_the_administrator_is_restored(): void {
		update_option( 'simple_spam_shield_own_domain_sender_log_only', false );

		$result = Submission_Test::evaluate( [ 'email' => 'owner@site.test', 'content' => 'Hello' ], 'jetpack_form' );

		$this->assertSame( Submission_Test::OBJECTS, $this->row( $result, 'own_domain_sender' )['status'], 'a logged-in administrator would be exempt' );
		$this->assertSame( 1, get_current_user_id() );
	}

	public function test_only_checks_on_trial_objecting_would_be_logged_only(): void {
		$result = Submission_Test::evaluate( [ 'content' => 'Call me on 555-555-0123' ], 'comment' );

		$this->assertSame( 'log_only', $result['verdict'] );
		$this->assertSame( [ 'placeholder_phone' ], $result['trial'] );
		$this->assertSame( Submission_Test::TRIAL, $this->row( $result, 'placeholder_phone' )['status'] );
	}

	public function test_a_monitored_form_would_let_it_through(): void {
		update_option( Contexts::option( 'simple_spam_shield_monitor_mode', 'comment' ), 'monitor' );

		$this->assertSame( 'monitored', Submission_Test::evaluate( [ 'content' => 'casino' ], 'comment' )['verdict'] );
	}

	public function test_an_allowlisted_email_skips_every_check_but_still_shows_them(): void {
		update_option( 'simple_spam_shield_allowlist', 'friend@example.com' );

		$result = Submission_Test::evaluate( [ 'email' => 'friend@example.com', 'content' => 'casino' ], 'comment' );

		$this->assertSame( 'allowlisted', $result['verdict'] );
		$this->assertSame( Submission_Test::OBJECTS, $this->row( $result, 'keyword_block' )['status'] );
	}

	public function test_the_allowlist_matches_the_address_entered_not_the_administrator_s(): void {
		update_option( 'simple_spam_shield_allowlist', "198.51.100.7\n192.0.2.44" );

		$this->assertSame( 'blocked', Submission_Test::evaluate( [ 'content' => 'casino' ], 'comment' )['verdict'], "the administrator's own address" );
		$this->assertSame( 'allowlisted', Submission_Test::evaluate( [ 'content' => 'casino', 'ip' => '192.0.2.44' ], 'comment' )['verdict'] );
	}

	public function test_behind_a_trusted_proxy_the_address_entered_is_used_not_the_forwarded_one(): void {
		update_option( 'simple_spam_shield_trust_proxy', true );
		update_option( 'simple_spam_shield_allowlist', '203.0.113.5' );
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.5';

		$this->assertSame( 'blocked', Submission_Test::evaluate( [ 'content' => 'casino', 'ip' => '192.0.2.44' ], 'comment' )['verdict'] );
	}

	public function test_the_heaviest_check_that_objects_decides(): void {
		$result = Submission_Test::evaluate( [ 'content' => 'casino https://a.example https://b.example https://c.example https://d.example' ], 'comment' );

		$this->assertSame( 'link_limit', $result['deciding'], 'link limit (70) outweighs the keyword check (60)' );
	}

	public function test_the_request_is_put_back(): void {
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.5';

		Submission_Test::evaluate( [ 'content' => 'Hello', 'ip' => '192.0.2.44' ], 'comment' );

		$this->assertSame( '198.51.100.7', $_SERVER['REMOTE_ADDR'] );
		$this->assertSame( 'Admin browser', $_SERVER['HTTP_USER_AGENT'] );
		$this->assertSame( '203.0.113.5', $_SERVER['HTTP_X_FORWARDED_FOR'] );
	}

	public function test_protection_off_is_said_first(): void {
		update_option( 'simple_spam_shield_enabled', false );

		$this->assertSame( 'off', Submission_Test::evaluate( [ 'content' => 'casino' ], 'comment' )['verdict'] );
	}

	public function test_a_check_that_is_off_says_so(): void {
		update_option( 'simple_spam_shield_keyword_block_enabled', false );

		$result = Submission_Test::evaluate( [ 'content' => 'casino' ], 'comment' );

		$this->assertSame( Submission_Test::OFF, $this->row( $result, 'keyword_block' )['status'] );
		$this->assertSame( 'passed', $result['verdict'] );
	}

	public function test_another_plugin_s_guard_is_never_run(): void {
		add_filter(
			'simple_spam_shield_guards',
			static function ( array $guards ): array {
				$guards['recording']     = [ 'class' => Submission_Test_Recording_Guard::class, 'label' => 'Recording' ];
				$guards['keyword_block'] = [ 'class' => Submission_Test_Recording_Guard::class, 'label' => 'Taken over' ] + $guards['keyword_block'];
				return $guards;
			}
		);
		Guard_Runner::init();

		$result = Submission_Test::evaluate( [ 'content' => 'casino' ], 'comment' );

		$this->assertSame( 0, Submission_Test_Recording_Guard::$calls );
		$this->assertSame( Submission_Test::UNTESTED, $this->row( $result, 'recording' )['status'] );
		$this->assertStringContainsString( 'another plugin', $this->row( $result, 'recording' )['detail'] );
		$this->assertSame( Submission_Test::UNTESTED, $this->row( $result, 'keyword_block' )['status'], 'a built-in slug with another class' );
	}

	public function test_a_log_entry_s_link_carries_its_own_nonce(): void {
		$url = Submission_Test::entry_url( 42 );

		$this->assertStringContainsString( 'page=onsite-spam-guard-test&entry=42', $url );
		$this->assertStringContainsString( '_wpnonce=nonce-simple_spam_shield_test_entry_42', $url );
		$this->assertStringNotContainsString( '&amp;', $url, 'raw, escaped only where it is printed' );
	}
}
