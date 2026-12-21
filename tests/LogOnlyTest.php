<?php
declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use Simple_Spam_Shield\Core\Config;
use Simple_Spam_Shield\Core\Database_Manager;
use Simple_Spam_Shield\Core\Decisions;
use Simple_Spam_Shield\Core\Guard_Runner;
use Simple_Spam_Shield\Integrations\Abilities_API;

/**
 * "Log only": a check on trial records what it would have blocked, but blocks
 * nothing, while the other checks keep working (#75).
 */
final class LogOnlyTest extends TestCase {

	private const SECRET = 'llllllllllllllllllllllllllllllllllllllllllllllllllllllllllllllll';

	protected function setUp(): void {
		Config::init( SIMPLE_SPAM_SHIELD_PLUGIN_ROOT . '/config/' );
		$GLOBALS['simple_spam_shield_test_options']               = [
			'simple_spam_shield_enabled'               => true,
			'simple_spam_shield_log_blocked'           => true,
			'simple_spam_shield_keyword_block_enabled' => true,
			'simple_spam_shield_blocked_keywords'      => 'casino',
			'simple_spam_shield_token_secret'          => self::SECRET,
		];
		$GLOBALS['simple_spam_shield_test_transients']            = [];
		$GLOBALS['simple_spam_shield_test_transient_expirations'] = [];
		$GLOBALS['simple_spam_shield_test_filters']               = [];
		$GLOBALS['simple_spam_shield_test_actions']               = [];
		$GLOBALS['simple_spam_shield_test_log_rows']              = [];
		$GLOBALS['simple_spam_shield_test_queries']               = [];
		$GLOBALS['simple_spam_shield_test_results']               = [];
		$GLOBALS['simple_spam_shield_test_post_meta']             = [];
		$GLOBALS['simple_spam_shield_test_user_id']               = 0;
		$_SERVER['REMOTE_ADDR']                                   = '198.51.100.75';

		Guard_Runner::init();
	}

	private function token(): string {
		$issued = time() - 30;
		return $issued . '.' . hash_hmac( 'sha256', (string) $issued, self::SECRET );
	}

	private function submission( array $overrides = [] ): array {
		return array_merge(
			[
				'content'                        => 'Hello, do you ship to Ohio?',
				'author'                         => 'Jane Doe',
				'email'                          => 'jane@example.com',
				'simple_spam_shield_form_loaded' => $this->token(),
			],
			$overrides
		);
	}

	private function rows(): array {
		return $GLOBALS['simple_spam_shield_test_log_rows'];
	}

	private function lastRow(): array {
		$rows = $this->rows();
		return (array) end( $rows );
	}

	private function option( string $name, mixed $value ): void {
		$GLOBALS['simple_spam_shield_test_options'][ $name ] = $value;
	}

	// --- a check on trial ---------------------------------------------------

	public function test_a_check_on_trial_lets_the_submission_through_and_logs_it(): void {
		$this->assertTrue( Guard_Runner::run( $this->submission( [ 'content' => 'Call me on 2102102101' ] ), 'jetpack_form' ) );

		$row = $this->lastRow();
		$this->assertSame( Database_Manager::OUTCOME_LOG_ONLY, $row['outcome'] );
		$this->assertSame( 'placeholder_phone', $row['guard'] );
		$this->assertSame( 'placeholder_phone', $row['guards_matched'] );
		$this->assertSame( 'jetpack_form', $row['context'] );
	}

	public function test_last_result_names_the_check_on_trial_but_reports_a_pass(): void {
		Guard_Runner::run( $this->submission( [ 'content' => 'Call me on 2102102101' ] ), 'jetpack_form' );

		$this->assertSame(
			[ 'outcome' => 'passed', 'guards' => [], 'log_only' => [ 'placeholder_phone' ], 'context' => 'jetpack_form' ],
			Guard_Runner::last_result()
		);
	}

	public function test_every_check_on_trial_that_objected_is_recorded_highest_weight_first(): void {
		$data = $this->submission( [ 'email' => 'sales@site.test', 'content' => 'I visited site.test. Call 2102102101' ] );

		$this->assertTrue( Guard_Runner::run( $data, 'jetpack_form' ) );

		$row = $this->lastRow();
		$this->assertSame( 'own_domain_sender', $row['guard'] );
		$this->assertSame( 'own_domain_sender,placeholder_phone,own_domain_message', $row['guards_matched'] );
		$this->assertStringContainsString( 'own domain', $row['reason'], 'the reason is the deciding check\'s' );
	}

	public function test_a_pass_on_trial_does_not_announce_a_block(): void {
		$fired = false;
		add_action( 'simple_spam_shield_blocked', static function () use ( &$fired ) {
			$fired = true;
		} );

		Guard_Runner::run( $this->submission( [ 'content' => 'Call me on 2102102101' ] ), 'jetpack_form' );

		$this->assertFalse( $fired );
	}

	public function test_a_pass_on_trial_is_committed_like_any_accepted_submission(): void {
		$data = $this->submission( [ 'content' => 'Call me on 2102102101' ] );

		$this->assertTrue( Guard_Runner::run( $data, 'jetpack_form' ) );

		// The duplicate check remembered it, so the same text again is refused.
		$this->assertInstanceOf( WP_Error::class, Guard_Runner::run( $data, 'jetpack_form' ) );
		$this->assertSame( 'duplicate', $this->lastRow()['guard'] );
	}

	public function test_a_clean_submission_logs_nothing(): void {
		$this->assertTrue( Guard_Runner::run( $this->submission(), 'jetpack_form' ) );
		$this->assertSame( [], $this->rows() );
		$this->assertSame( [], Guard_Runner::last_result()['log_only'] );
	}

	public function test_with_logging_off_the_check_on_trial_still_blocks_nothing(): void {
		$this->option( 'simple_spam_shield_log_blocked', false );

		$this->assertTrue( Guard_Runner::run( $this->submission( [ 'content' => 'Call me on 2102102101' ] ), 'jetpack_form' ) );
		$this->assertSame( [], $this->rows() );
	}

	// --- alongside the checks that block ------------------------------------

	public function test_a_block_is_logged_without_the_checks_on_trial(): void {
		$data = $this->submission( [ 'content' => 'casino deals, call 2102102101' ] );

		$this->assertInstanceOf( WP_Error::class, Guard_Runner::run( $data, 'jetpack_form' ) );

		$this->assertCount( 1, $this->rows(), 'one row, not one per mode' );
		$row = $this->lastRow();
		$this->assertSame( Database_Manager::OUTCOME_BLOCKED, $row['outcome'] );
		$this->assertSame( 'keyword_block', $row['guards_matched'] );

		$result = Guard_Runner::last_result();
		$this->assertSame( [ 'keyword_block' ], $result['guards'] );
		$this->assertSame( [ 'placeholder_phone' ], $result['log_only'], 'still reported, for the owner\'s decision' );
	}

	public function test_under_monitor_mode_a_trial_objection_is_still_logged_as_log_only(): void {
		$this->option( 'simple_spam_shield_monitor_mode', true );

		$this->assertTrue( Guard_Runner::run( $this->submission( [ 'content' => 'Call me on 2102102101' ] ), 'jetpack_form' ) );
		$this->assertSame( Database_Manager::OUTCOME_LOG_ONLY, $this->lastRow()['outcome'] );
	}

	public function test_under_monitor_mode_a_working_check_decides_the_row(): void {
		$this->option( 'simple_spam_shield_monitor_mode', true );

		$this->assertTrue( Guard_Runner::run( $this->submission( [ 'content' => 'casino, call 2102102101' ] ), 'jetpack_form' ) );

		$row = $this->lastRow();
		$this->assertSame( Database_Manager::OUTCOME_MONITORED, $row['outcome'] );
		$this->assertSame( 'keyword_block', $row['guards_matched'] );
		$this->assertSame( [ 'placeholder_phone' ], Guard_Runner::last_result()['log_only'] );
	}

	public function test_the_link_in_a_name_check_blocks_by_default(): void {
		$this->assertInstanceOf( WP_Error::class, Guard_Runner::run( $this->submission( [ 'author' => 'https://seo.example' ] ), 'comment' ) );
		$this->assertSame( 'name_url', $this->lastRow()['guard'] );
	}

	// --- the settings ---------------------------------------------------------

	public function test_switching_a_check_on_trial_to_blocking(): void {
		$this->option( Guard_Runner::log_only_option( 'placeholder_phone' ), false );

		$this->assertInstanceOf( WP_Error::class, Guard_Runner::run( $this->submission( [ 'content' => 'Call me on 2102102101' ] ), 'jetpack_form' ) );
		$this->assertSame( Database_Manager::OUTCOME_BLOCKED, $this->lastRow()['outcome'] );
	}

	public function test_any_check_can_be_put_on_trial(): void {
		$this->option( Guard_Runner::log_only_option( 'keyword_block' ), true );

		$this->assertTrue( Guard_Runner::run( $this->submission( [ 'content' => 'casino deals' ] ), 'comment' ) );

		$row = $this->lastRow();
		$this->assertSame( Database_Manager::OUTCOME_LOG_ONLY, $row['outcome'] );
		$this->assertSame( 'keyword_block', $row['guard'] );
	}

	public function test_a_disabled_check_is_not_run_even_when_set_to_log_only(): void {
		$this->option( 'simple_spam_shield_placeholder_phone_enabled', false );

		$this->assertTrue( Guard_Runner::run( $this->submission( [ 'content' => 'Call me on 2102102101' ] ), 'jetpack_form' ) );
		$this->assertSame( [], $this->rows() );
	}

	public function test_existing_checks_are_not_on_trial_by_default(): void {
		foreach ( [ 'honeypot', 'time_gate', 'nonce', 'link_limit', 'keyword_block', 'duplicate', 'rate_limit', 'behavioral', 'name_url' ] as $slug ) {
			$this->assertFalse( Guard_Runner::is_log_only( $slug ), $slug );
		}
	}

	public function test_a_registered_guard_can_start_on_trial(): void {
		add_filter( 'simple_spam_shield_guards', static function ( array $defs ): array {
			$defs['honeypot']['log_only_by_default'] = true;
			return $defs;
		} );
		Guard_Runner::init();

		$this->assertTrue( Guard_Runner::is_log_only( 'honeypot' ) );
	}

	public function test_reinitialising_forgets_a_guard_that_was_removed(): void {
		add_filter( 'simple_spam_shield_guards', static function ( array $defs ): array {
			$defs['extra_check'] = $defs['honeypot'] + [ 'log_only_by_default' => true ];
			return $defs;
		} );
		Guard_Runner::init();
		$this->assertTrue( Guard_Runner::is_log_only( 'extra_check' ) );

		$GLOBALS['simple_spam_shield_test_filters'] = [];
		Guard_Runner::init();

		$this->assertFalse( Guard_Runner::is_log_only( 'extra_check' ) );
	}

	public function test_an_unknown_guard_is_not_on_trial(): void {
		$this->assertFalse( Guard_Runner::is_log_only( 'no_such_guard' ) );
	}

	// --- the log ----------------------------------------------------------------

	public function test_the_log_keeps_the_log_only_outcome_and_nothing_unknown(): void {
		Database_Manager::insert( [ 'outcome' => Database_Manager::OUTCOME_LOG_ONLY ] );
		Database_Manager::insert( [ 'outcome' => 'whatever' ] );

		$rows = $this->rows();
		$this->assertSame( 'log_only', $rows[0]['outcome'] );
		$this->assertSame( 'blocked', $rows[1]['outcome'] );
	}

	public function test_the_log_can_be_filtered_to_log_only_rows(): void {
		Database_Manager::get_logs( 20, 0, 'blocked_at', 'DESC', [ 'outcome' => Database_Manager::OUTCOME_LOG_ONLY ] );

		$query = end( $GLOBALS['simple_spam_shield_test_queries'] );
		$this->assertStringContainsString( 'outcome = %s', $query['query'] );
		$this->assertContains( 'log_only', $query['args'] );
	}

	public function test_log_only_counts_are_split_per_guard(): void {
		$GLOBALS['simple_spam_shield_test_results'] = [
			(object) [ 'guards_matched' => 'placeholder_phone', 'hits' => '4' ],
			(object) [ 'guards_matched' => 'own_domain_sender,placeholder_phone', 'hits' => '2' ],
			(object) [ 'guards_matched' => 'own_domain_message', 'hits' => '1' ],
		];

		$this->assertSame(
			[ 'placeholder_phone' => 6, 'own_domain_sender' => 2, 'own_domain_message' => 1 ],
			Database_Manager::log_only_by_guard()
		);

		$query = end( $GLOBALS['simple_spam_shield_test_queries'] );
		$this->assertStringContainsString( 'GROUP BY guards_matched', $query['query'] );
		$this->assertSame( [ 'log_only' ], $query['args'] );
	}

	public function test_the_weekly_summary_counts_log_only_rows(): void {
		$GLOBALS['simple_spam_shield_test_var'] = '5';

		$stats = Database_Manager::get_stats();

		$this->assertSame( 5, $stats['week_log_only'] );
		$this->assertContains( 'log_only', array_merge( ...array_column( $GLOBALS['simple_spam_shield_test_queries'], 'args' ) ) );
		unset( $GLOBALS['simple_spam_shield_test_var'] );
	}

	public function test_a_summary_cached_before_this_release_is_recomputed(): void {
		$GLOBALS['simple_spam_shield_test_transients']['simple_spam_shield_stats'] = [
			'week_total'     => 12,
			'week_monitored' => 3,
			'top_guard'      => 'time_gate',
			'top_count'      => 9,
			'complete_since' => 0,
			'partial'        => '',
		];

		$this->assertArrayHasKey( 'week_log_only', Database_Manager::get_stats() );
	}

	// --- decisions and abilities ---------------------------------------------

	public function test_the_owners_decision_counts_for_the_check_on_trial(): void {
		Decisions::record_verdict( 41, [ 'outcome' => 'passed', 'guards' => [], 'log_only' => [ 'placeholder_phone' ] ] );
		Decisions::record_decision( 41, 'jetpack_form', Decisions::SPAM );

		$this->assertSame( 'placeholder_phone', get_post_meta( 41, Decisions::META_GUARDS, true ) );
		$this->assertSame( 1, Decisions::totals()['guards']['placeholder_phone'][ Decisions::SPAM ] ?? null );
	}

	public function test_a_check_both_working_and_on_trial_is_counted_once(): void {
		Decisions::record_verdict( 42, [ 'outcome' => 'blocked', 'guards' => [ 'keyword_block' ], 'log_only' => [ 'placeholder_phone', 'keyword_block' ] ] );

		$this->assertSame( 'keyword_block,placeholder_phone', get_post_meta( 42, Decisions::META_GUARDS, true ) );
	}

	public function test_the_abilities_report_log_only_entries(): void {
		$entry = Abilities_API::entry(
			(object) [
				'blocked_at'     => '2026-12-01 10:00:00',
				'outcome'        => 'log_only',
				'context'        => 'jetpack_form',
				'guard'          => 'placeholder_phone',
				'guards_matched' => 'placeholder_phone',
				'reason'         => 'x',
			]
		);

		$this->assertSame( 'log_only', $entry['outcome'] );
	}

	public function test_the_abilities_accept_a_log_only_filter(): void {
		Abilities_API::recent_blocks( [ 'outcome' => 'log_only' ] );

		$this->assertContains( 'log_only', $GLOBALS['simple_spam_shield_test_queries'][0]['args'] );
	}
}
