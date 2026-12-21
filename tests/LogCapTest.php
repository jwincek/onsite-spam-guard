<?php
declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use Simple_Spam_Shield\Core\Config;
use Simple_Spam_Shield\Core\Database_Manager;
use Simple_Spam_Shield\Core\Monitor_Review;

/**
 * The spam log's size limit (#72): the newest entries are kept, inserts
 * enforce it as well as the daily purge, and the summaries say when entries
 * inside their period were deleted rather than undercount.
 *
 * $wpdb is the bootstrap's stand-in, so these assert the queries issued and
 * the state recorded; tests/smoke/checks.php ('log-cap') runs the same against
 * a real table.
 */
final class LogCapTest extends TestCase {

	private const CAPPED = 'simple_spam_shield_log_capped_through';

	protected function setUp(): void {
		Config::init( SIMPLE_SPAM_SHIELD_PLUGIN_ROOT . '/config/' );
		$GLOBALS['simple_spam_shield_test_options']    = [];
		$GLOBALS['simple_spam_shield_test_filters']    = [];
		$GLOBALS['simple_spam_shield_test_transients'] = [];
		$GLOBALS['simple_spam_shield_test_log_rows']   = [];
		$GLOBALS['simple_spam_shield_test_queries']    = [];
		$GLOBALS['simple_spam_shield_test_executed']   = [];
		$GLOBALS['simple_spam_shield_test_results']    = [];
		unset( $GLOBALS['simple_spam_shield_test_row'], $GLOBALS['simple_spam_shield_test_var'], $GLOBALS['simple_spam_shield_test_rand'], $GLOBALS['simple_spam_shield_test_affected'] );
	}

	/** The newest entry past the limit, as the cutoff query returns it. */
	private function cutoff( int $id, string $blocked_at ): void {
		$GLOBALS['simple_spam_shield_test_row'] = (object) [ 'id' => (string) $id, 'blocked_at' => $blocked_at ];
	}

	private function deletes(): array {
		return array_values( array_filter( $GLOBALS['simple_spam_shield_test_queries'], static fn( array $q ): bool => str_starts_with( $q['query'], 'DELETE' ) ) );
	}

	// --- the limit ----------------------------------------------------------

	public function test_number_fields_past_four_digits_are_widened(): void {
		// The entry limit's default (50000) did not fit WordPress's small-text
		// number field, which showed it as "5000".
		$this->assertSame( 'small-text onsite-spam-guard-wide-number', \Simple_Spam_Shield\Core\Admin::number_class( 10000000 ) );
		$this->assertSame( 'small-text onsite-spam-guard-wide-number', \Simple_Spam_Shield\Core\Admin::number_class( 86400 ) );
		$this->assertSame( 'small-text', \Simple_Spam_Shield\Core\Admin::number_class( 9999 ) );
		$this->assertSame( 'small-text', \Simple_Spam_Shield\Core\Admin::number_class( 30 ) );
	}

	public function test_the_limit_defaults_to_fifty_thousand(): void {
		$this->assertSame( 50000, Database_Manager::max_entries() );
	}

	public function test_the_limit_comes_from_the_logging_tab(): void {
		$GLOBALS['simple_spam_shield_test_options']['simple_spam_shield_log_max_entries'] = '2000';

		$this->assertSame( 2000, Database_Manager::max_entries() );
	}

	public function test_a_filter_can_change_the_limit_but_not_below_zero(): void {
		add_filter( 'simple_spam_shield_log_max_entries', static fn(): int => 500 );
		$this->assertSame( 500, Database_Manager::max_entries() );

		$GLOBALS['simple_spam_shield_test_filters'] = [];
		add_filter( 'simple_spam_shield_log_max_entries', static fn(): int => -5 );
		$this->assertSame( 0, Database_Manager::max_entries() );

		$GLOBALS['simple_spam_shield_test_filters'] = [];
		add_filter( 'simple_spam_shield_log_max_entries', static fn(): string => 'lots' );
		$this->assertSame( 50000, Database_Manager::max_entries() );
	}

	// --- trimming -----------------------------------------------------------

	public function test_trimming_deletes_everything_older_than_the_newest_n(): void {
		$GLOBALS['simple_spam_shield_test_options']['simple_spam_shield_log_max_entries'] = 1000;
		$this->cutoff( 4321, '2026-12-20 10:00:00' );
		$GLOBALS['simple_spam_shield_test_affected'] = 37;

		$this->assertSame( 37, Database_Manager::trim_to_cap() );

		$this->assertStringContainsString( 'ORDER BY id DESC LIMIT 1 OFFSET %d', $GLOBALS['simple_spam_shield_test_queries'][0]['query'] );
		$this->assertSame( [ 1000 ], $GLOBALS['simple_spam_shield_test_queries'][0]['args'] );
		$this->assertStringContainsString( 'WHERE id <= %d', $this->deletes()[0]['query'] );
		$this->assertSame( [ 4321 ], $this->deletes()[0]['args'] );
	}

	public function test_trimming_remembers_when_the_newest_deleted_entry_was_logged(): void {
		$this->cutoff( 10, '2026-12-20 10:00:00' );

		// A server whose PHP time zone isn't UTC must still read it as UTC.
		$zone = date_default_timezone_get();
		date_default_timezone_set( 'America/New_York' );
		try {
			Database_Manager::trim_to_cap();
		} finally {
			date_default_timezone_set( $zone );
		}

		// Stored in UTC, so read as UTC.
		$this->assertSame( strtotime( '2026-12-20 10:00:00 UTC' ), $GLOBALS['simple_spam_shield_test_options'][ self::CAPPED ] );
	}

	public function test_that_time_never_moves_backwards(): void {
		$later = strtotime( '2026-12-20 12:00:00 UTC' );
		$GLOBALS['simple_spam_shield_test_options'][ self::CAPPED ] = $later;
		$this->cutoff( 10, '2026-12-20 10:00:00' );

		Database_Manager::trim_to_cap();

		$this->assertSame( $later, $GLOBALS['simple_spam_shield_test_options'][ self::CAPPED ] );
	}

	public function test_trimming_clears_the_cached_summary(): void {
		$GLOBALS['simple_spam_shield_test_transients']['simple_spam_shield_stats'] = [ 'week_total' => 9 ];
		$this->cutoff( 10, '2026-12-20 10:00:00' );

		Database_Manager::trim_to_cap();

		$this->assertArrayNotHasKey( 'simple_spam_shield_stats', $GLOBALS['simple_spam_shield_test_transients'] );
	}

	public function test_nothing_is_deleted_under_the_limit(): void {
		// The cutoff query finds no entry past the limit.
		$this->assertSame( 0, Database_Manager::trim_to_cap() );

		$this->assertSame( [], $this->deletes() );
		$this->assertArrayNotHasKey( self::CAPPED, $GLOBALS['simple_spam_shield_test_options'] );
	}

	public function test_no_limit_means_no_query(): void {
		$GLOBALS['simple_spam_shield_test_options']['simple_spam_shield_log_max_entries'] = 0;

		$this->assertSame( 0, Database_Manager::trim_to_cap() );
		$this->assertSame( [], $GLOBALS['simple_spam_shield_test_queries'] );
	}

	// --- inserts --------------------------------------------------------------

	public function test_an_insert_enforces_the_limit_on_its_draw(): void {
		$GLOBALS['simple_spam_shield_test_rand'] = 1;
		$this->cutoff( 10, '2026-12-20 10:00:00' );

		$this->assertSame( 1, Database_Manager::insert( [ 'guard' => 'honeypot' ] ) );

		$this->assertCount( 1, $this->deletes() );
	}

	public function test_other_inserts_leave_the_limit_to_the_purge(): void {
		$GLOBALS['simple_spam_shield_test_rand'] = 2;
		$this->cutoff( 10, '2026-12-20 10:00:00' );

		Database_Manager::insert( [ 'guard' => 'honeypot' ] );

		$this->assertSame( [], $GLOBALS['simple_spam_shield_test_queries'] );
	}

	public function test_clearing_the_log_makes_it_complete_again(): void {
		$GLOBALS['simple_spam_shield_test_options'][ self::CAPPED ] = time();

		Database_Manager::delete_all();

		$this->assertArrayNotHasKey( self::CAPPED, $GLOBALS['simple_spam_shield_test_options'] );
	}

	// --- the 7-day summary ----------------------------------------------------

	public function test_a_whole_week_is_reported_as_complete(): void {
		$stats = Database_Manager::get_stats();

		$this->assertSame( 0, $stats['complete_since'] );
		$this->assertSame( '', $stats['partial'] );
	}

	public function test_entries_deleted_inside_the_week_start_the_count_later(): void {
		$capped = time() - 2 * 86400;
		$GLOBALS['simple_spam_shield_test_options'][ self::CAPPED ] = $capped;

		$stats = Database_Manager::get_stats();

		$this->assertSame( $capped, $stats['complete_since'] );
		$this->assertSame( 'cap', $stats['partial'] );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', $capped ), $GLOBALS['simple_spam_shield_test_queries'][0]['args'][0] );
	}

	public function test_a_limit_reached_before_the_week_does_not_matter(): void {
		$GLOBALS['simple_spam_shield_test_options'][ self::CAPPED ] = time() - 30 * 86400;

		$this->assertSame( '', Database_Manager::get_stats()['partial'] );
	}

	public function test_a_retention_shorter_than_a_week_starts_the_count_later(): void {
		$GLOBALS['simple_spam_shield_test_options']['simple_spam_shield_log_retention_days'] = 3;

		$stats = Database_Manager::get_stats();

		$this->assertSame( 'retention', $stats['partial'] );
		$this->assertEqualsWithDelta( time() - 3 * 86400, $stats['complete_since'], 5 );
	}

	public function test_a_summary_cached_before_the_limit_existed_is_recomputed(): void {
		$GLOBALS['simple_spam_shield_test_transients']['simple_spam_shield_stats'] = [
			'week_total'     => 4,
			'week_monitored' => 0,
			'top_guard'      => 'honeypot',
			'top_count'      => 4,
		];

		$this->assertArrayHasKey( 'partial', Database_Manager::get_stats() );
	}

	// --- the monitored-form review --------------------------------------------

	public function test_the_review_warns_when_the_limit_deleted_entries_during_monitoring(): void {
		$GLOBALS['simple_spam_shield_test_options'] = [
			'simple_spam_shield_monitor_mode__comment'  => 'monitor',
			'simple_spam_shield_monitor_since__comment' => time() - 6 * 86400,
			self::CAPPED                                => time() - 86400,
		];

		ob_start();
		Monitor_Review::render( 'comment' );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'reached its size limit', $html );
	}

	public function test_the_review_says_nothing_of_a_limit_reached_before_monitoring(): void {
		$GLOBALS['simple_spam_shield_test_options'] = [
			'simple_spam_shield_monitor_mode__comment'  => 'monitor',
			'simple_spam_shield_monitor_since__comment' => time() - 86400,
			self::CAPPED                                => time() - 6 * 86400,
		];

		ob_start();
		Monitor_Review::render( 'comment' );
		$html = (string) ob_get_clean();

		$this->assertStringNotContainsString( 'size limit', $html );
	}
}
