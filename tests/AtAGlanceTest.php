<?php
declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use Simple_Spam_Shield\Core\At_A_Glance;

/** The dashboard's At a Glance line (#60). */
final class AtAGlanceTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['simple_spam_shield_test_options']    = [];
		$GLOBALS['simple_spam_shield_test_filters']    = [];
		$GLOBALS['simple_spam_shield_test_transients'] = [];
		$GLOBALS['simple_spam_shield_test_caps']       = [ 'manage_options' => true ];
	}

	/** Seed the cached 7-day summary the item reads. */
	private function stats( int $blocked, int $monitored = 0, int $log_only = 0 ): void {
		$GLOBALS['simple_spam_shield_test_transients']['simple_spam_shield_stats'] = [
			'week_total'     => $blocked,
			'week_monitored' => $monitored,
			'week_log_only'  => $log_only,
			'top_guard'      => '',
			'top_count'      => 0,
			'complete_since' => 0,
			'partial'        => '',
		];
	}

	public function test_it_hooks_into_at_a_glance(): void {
		At_A_Glance::init();
		$this->assertNotEmpty( $GLOBALS['simple_spam_shield_test_filters']['dashboard_glance_items'] ?? [] );
	}

	public function test_it_adds_the_week_s_blocks_linked_to_the_log(): void {
		$this->stats( 1234 );
		$items = At_A_Glance::items( [ 'existing' ] );

		$this->assertCount( 2, $items );
		$this->assertSame( 'existing', $items[0], 'other items are kept' );
		$this->assertStringContainsString( '1,234 blocked as spam this week', $items[1] );
		$this->assertStringContainsString( 'page=onsite-spam-guard-spam-logs&amp;filter_outcome=blocked', $items[1] );
	}

	public function test_a_quiet_week_still_shows_zero(): void {
		$this->stats( 0 );
		$items = At_A_Glance::items( [] );

		$this->assertCount( 1, $items );
		$this->assertStringContainsString( '0 blocked as spam this week', $items[0] );
	}

	public function test_monitored_submissions_get_their_own_line_and_are_not_counted_as_blocked(): void {
		$this->stats( 3, 2 );
		$items = At_A_Glance::items( [] );

		$this->assertCount( 2, $items );
		$this->assertStringContainsString( '3 blocked as spam', $items[0] );
		$this->assertStringContainsString( '2 let through by monitor mode', $items[1] );
		$this->assertStringContainsString( 'filter_outcome=monitored', $items[1] );
	}

	public function test_entries_only_checks_on_trial_objected_to_are_left_out(): void {
		$this->stats( 0, 0, 9 );
		$items = At_A_Glance::items( [] );

		$this->assertCount( 1, $items );
		$this->assertStringContainsString( '0 blocked as spam', $items[0] );
	}

	public function test_users_who_cannot_open_the_log_do_not_see_it(): void {
		$this->stats( 5 );
		$GLOBALS['simple_spam_shield_test_caps'] = [];

		$this->assertSame( [ 'existing' ], At_A_Glance::items( [ 'existing' ] ) );
	}

	public function test_nothing_is_shown_while_logging_is_off(): void {
		$this->stats( 0 );
		$GLOBALS['simple_spam_shield_test_options']['simple_spam_shield_log_blocked'] = false;

		$this->assertSame( [], At_A_Glance::items( [] ) );
	}

	public function test_a_malformed_items_value_is_passed_through(): void {
		$this->stats( 5 );
		$this->assertSame( 'not an array', At_A_Glance::items( 'not an array' ) );
	}
}
