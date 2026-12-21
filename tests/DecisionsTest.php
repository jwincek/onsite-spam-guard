<?php
declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use Simple_Spam_Shield\Core\Config;
use Simple_Spam_Shield\Core\Decisions;
use Simple_Spam_Shield\Core\Guard_Runner;
use Simple_Spam_Shield\Core\Monitor_Review;
use Simple_Spam_Shield\Guards\Honeypot;
use Simple_Spam_Shield\Integrations\Jetpack_Forms;

/**
 * The verdict recorded on each Jetpack response, and the site owner's later
 * spam / not-spam decisions on it, counted against that verdict (#76).
 *
 * Jetpack is not loaded: these drive the integration's own callbacks the way
 * Jetpack calls them — the spam filter, then grunion_after_feedback_post_inserted
 * once the response is saved, then transition_post_status when the owner moves
 * it. tests/smoke/checks.php ('decisions') runs the same flow against real
 * WordPress, with real post updates and queries.
 */
final class DecisionsTest extends TestCase {

	private const IP = '198.51.100.76';

	public static function setUpBeforeClass(): void {
		Config::init( SIMPLE_SPAM_SHIELD_PLUGIN_ROOT . '/config/' );
		Guard_Runner::init();
		Decisions::track( Jetpack_Forms::CONTEXT, Jetpack_Forms::POST_TYPE );
	}

	protected function setUp(): void {
		$GLOBALS['simple_spam_shield_test_options']      = [
			'simple_spam_shield_enabled'     => true,
			'simple_spam_shield_log_blocked' => false,
		];
		$GLOBALS['simple_spam_shield_test_transients']   = [];
		$GLOBALS['simple_spam_shield_test_post_meta']    = [];
		$GLOBALS['simple_spam_shield_test_wp_queries']   = [];
		$GLOBALS['simple_spam_shield_test_wp_query_hook'] = null;
		$GLOBALS['simple_spam_shield_test_results']      = [];
		$_SERVER['REMOTE_ADDR']                          = self::IP;
		$_POST                                           = [];

		// Nothing left pending from an earlier test's check.
		Jetpack_Forms::record_verdict( 0 );
	}

	/**
	 * Jetpack's spam filter for one submission, then its save of the response
	 * as post $post_id. Returns whether Jetpack would have filed it as spam.
	 */
	private function submit( int $post_id, string $message, string $honeypot = '' ): bool {
		$_POST = [ Honeypot::field_name() => $honeypot ];

		$is_spam = Jetpack_Forms::check_form( false, [ 'comment_content' => $message ] );
		Jetpack_Forms::record_verdict( $post_id );

		return $is_spam;
	}

	private function post( int $id ): WP_Post {
		return new WP_Post( [ 'ID' => $id, 'post_type' => Jetpack_Forms::POST_TYPE ] );
	}

	private function move( int $id, string $from, string $to ): void {
		Jetpack_Forms::record_decision( $to, $from, $this->post( $id ) );
	}

	private function meta( int $id, string $key ): mixed {
		return get_post_meta( $id, $key, true );
	}

	private function counts(): array {
		return Decisions::totals()['counts'][ Jetpack_Forms::CONTEXT ] ?? [];
	}

	// --- Guard_Runner::last_result() -----------------------------------------

	public function test_last_result_reports_a_pass(): void {
		Guard_Runner::run( [ 'content' => 'Hello there.' ], 'jetpack_form' );

		$this->assertSame( [ 'outcome' => 'passed', 'guards' => [], 'log_only' => [], 'context' => 'jetpack_form' ], Guard_Runner::last_result() );
	}

	public function test_last_result_reports_a_block_and_the_guards_that_objected(): void {
		Guard_Runner::run( [ 'content' => 'Hello.', 'simple_spam_shield_website_url' => 'https://spam.example/' ], 'jetpack_form' );

		$result = Guard_Runner::last_result();
		$this->assertSame( 'blocked', $result['outcome'] );
		$this->assertContains( 'honeypot', $result['guards'] );
	}

	public function test_last_result_reports_monitoring(): void {
		$GLOBALS['simple_spam_shield_test_options']['simple_spam_shield_monitor_mode'] = true;

		Guard_Runner::run( [ 'content' => 'Hello.', 'simple_spam_shield_website_url' => 'https://spam.example/' ], 'jetpack_form' );

		$this->assertSame( 'monitored', Guard_Runner::last_result()['outcome'] );
		$this->assertContains( 'honeypot', Guard_Runner::last_result()['guards'] );
	}

	public function test_last_result_reports_an_allowlisted_sender(): void {
		$GLOBALS['simple_spam_shield_test_options']['simple_spam_shield_allowlist'] = self::IP;

		Guard_Runner::run( [ 'content' => 'Hello.', 'simple_spam_shield_website_url' => 'https://spam.example/' ], 'jetpack_form' );

		$this->assertSame( 'allowlisted', Guard_Runner::last_result()['outcome'] );
	}

	public function test_last_result_reports_protection_off(): void {
		$GLOBALS['simple_spam_shield_test_options']['simple_spam_shield_enabled'] = false;

		Guard_Runner::run( [ 'content' => 'Hello.' ], 'jetpack_form' );

		$this->assertSame( 'off', Guard_Runner::last_result()['outcome'] );
	}

	// --- the verdict on each response -----------------------------------------

	public function test_a_blocked_response_carries_its_verdict_and_guards(): void {
		$this->assertTrue( $this->submit( 11, 'Buy now.', 'https://spam.example/' ) );

		$this->assertSame( 'blocked', $this->meta( 11, Decisions::META_VERDICT ) );
		$this->assertStringContainsString( 'honeypot', $this->meta( 11, Decisions::META_GUARDS ) );
		$this->assertNotNull( Decisions::totals()['since'] );
	}

	public function test_a_genuine_response_carries_a_passed_verdict_and_no_guards(): void {
		$this->assertFalse( $this->submit( 12, 'When do you open on Saturdays?' ) );

		$this->assertSame( 'passed', $this->meta( 12, Decisions::META_VERDICT ) );
		$this->assertSame( '', $this->meta( 12, Decisions::META_GUARDS ) );
	}

	public function test_a_response_saved_without_a_check_carries_nothing(): void {
		// Jetpack skips the spam filter for a submission from the form preview.
		Jetpack_Forms::record_verdict( 13 );

		$this->assertSame( [], $GLOBALS['simple_spam_shield_test_post_meta'] );
	}

	public function test_a_verdict_is_stored_on_one_response_only(): void {
		$this->submit( 14, 'When do you open on Saturdays?' );
		Jetpack_Forms::record_verdict( 15 );

		$this->assertSame( '', $this->meta( 15, Decisions::META_VERDICT ) );
	}

	public function test_a_response_another_filter_flagged_carries_nothing(): void {
		// An earlier check in the same request whose response was never saved
		// must not lend its verdict to this one.
		Jetpack_Forms::check_form( false, [ 'comment_content' => 'Earlier, unsaved.' ] );

		$this->assertTrue( Jetpack_Forms::check_form( true, [ 'comment_content' => 'Hello.' ] ) );
		Jetpack_Forms::record_verdict( 16 );

		$this->assertSame( [], $GLOBALS['simple_spam_shield_test_post_meta'] );
	}

	public function test_no_verdict_is_stored_with_protection_off(): void {
		$GLOBALS['simple_spam_shield_test_options']['simple_spam_shield_enabled'] = false;

		$this->submit( 17, 'Hello.' );

		$this->assertSame( [], $GLOBALS['simple_spam_shield_test_post_meta'] );
	}

	// --- the owner's decisions ------------------------------------------------

	public function test_moving_a_blocked_response_to_the_inbox_is_a_false_positive(): void {
		$this->submit( 21, 'Buy now.', 'https://spam.example/' );

		$this->move( 21, 'spam', 'publish' );

		$this->assertSame( 'not_spam', $this->meta( 21, Decisions::META_DECISION ) );
		$this->assertSame( 1, $this->counts()['blocked']['not_spam'] );
		$this->assertSame( 1, Decisions::totals()['guards']['honeypot']['not_spam'] );
	}

	public function test_marking_a_passed_response_spam_is_missed_spam(): void {
		$this->submit( 22, 'When do you open on Saturdays?' );

		$this->move( 22, 'publish', 'spam' );

		$this->assertSame( 1, $this->counts()['passed']['spam'] );
		$this->assertSame( [], Decisions::totals()['guards'] );
	}

	public function test_changing_ones_mind_moves_the_count(): void {
		$this->submit( 23, 'When do you open on Saturdays?' );

		$this->move( 23, 'publish', 'spam' );
		$this->move( 23, 'spam', 'publish' );

		$this->assertSame( 0, $this->counts()['passed']['spam'] );
		$this->assertSame( 1, $this->counts()['passed']['not_spam'] );
	}

	public function test_the_same_decision_twice_counts_once(): void {
		$this->submit( 24, 'Buy now.', 'https://spam.example/' );

		$this->move( 24, 'spam', 'publish' );
		// A second spam → publish can only follow a publish → spam, but the
		// count must not depend on that.
		$this->assertFalse( Decisions::record_decision( 24, Jetpack_Forms::CONTEXT, Decisions::NOT_SPAM ) );

		$this->assertSame( 1, $this->counts()['blocked']['not_spam'] );
	}

	public function test_a_count_never_goes_below_zero(): void {
		$this->submit( 25, 'When do you open on Saturdays?' );
		// A decision stored, but its count lost (an option restored from an
		// older backup, say).
		update_post_meta( 25, Decisions::META_DECISION, 'spam' );

		$this->move( 25, 'spam', 'publish' );

		$this->assertSame( 0, $this->counts()['passed']['spam'] );
		$this->assertSame( 1, $this->counts()['passed']['not_spam'] );
	}

	public function test_the_initial_save_and_the_trash_are_not_decisions(): void {
		$this->submit( 26, 'Buy now.', 'https://spam.example/' );

		$this->move( 26, 'new', 'spam' );
		$this->move( 26, 'spam', 'trash' );
		$this->move( 26, 'trash', 'publish' );

		$this->assertSame( '', $this->meta( 26, Decisions::META_DECISION ) );
		$this->assertSame( [], $this->counts() );
	}

	public function test_a_response_without_a_verdict_is_ignored(): void {
		// Saved before this was added.
		$this->move( 27, 'spam', 'publish' );

		$this->assertSame( [], $GLOBALS['simple_spam_shield_test_post_meta'] );
		$this->assertSame( [], $this->counts() );
	}

	public function test_other_post_types_are_ignored(): void {
		update_post_meta( 28, Decisions::META_VERDICT, 'blocked' );

		Jetpack_Forms::record_decision( 'publish', 'spam', new WP_Post( [ 'ID' => 28, 'post_type' => 'post' ] ) );
		Jetpack_Forms::record_decision( 'publish', 'spam', null );

		$this->assertSame( [], $this->counts() );
	}

	// --- what the admin screens show ------------------------------------------

	public function test_describe_puts_overruled_verdicts_first(): void {
		$this->submit( 31, 'When do you open on Saturdays?' );
		$this->move( 31, 'publish', 'spam' );
		$this->submit( 32, 'Buy now.', 'https://spam.example/' );
		$this->move( 32, 'spam', 'publish' );
		$this->submit( 33, 'Buy now, again.', 'https://spam.example/again' );
		$this->move( 33, 'spam', 'publish' );

		$this->assertSame(
			'2 responses it blocked you marked not spam, 1 response it let through you marked spam',
			Decisions::describe( Jetpack_Forms::CONTEXT )
		);
	}

	public function test_describe_is_empty_without_decisions(): void {
		$this->submit( 34, 'When do you open on Saturdays?' );

		$this->assertSame( '', Decisions::describe( Jetpack_Forms::CONTEXT ) );
	}

	public function test_monitored_counts_only_this_spell_of_would_be_blocks(): void {
		$since = 1790000000;

		Decisions::monitored( Jetpack_Forms::CONTEXT, $since );

		$this->assertCount( 3, $GLOBALS['simple_spam_shield_test_wp_queries'] );
		foreach ( $GLOBALS['simple_spam_shield_test_wp_queries'] as $query ) {
			$this->assertSame( 'feedback', $query['post_type'] );
			$this->assertSame( [ 'publish', 'spam' ], $query['post_status'] );
			$this->assertContains( [ 'key' => Decisions::META_VERDICT, 'value' => 'monitored' ], $query['meta_query'] );
			$this->assertSame( gmdate( 'Y-m-d H:i:s', $since ), $query['date_query'][0]['after'] );
		}
		$this->assertContains( [ 'key' => Decisions::META_DECISION, 'value' => 'spam' ], $GLOBALS['simple_spam_shield_test_wp_queries'][1]['meta_query'] );
		$this->assertContains( [ 'key' => Decisions::META_DECISION, 'value' => 'not_spam' ], $GLOBALS['simple_spam_shield_test_wp_queries'][2]['meta_query'] );
	}

	public function test_monitored_is_null_for_a_form_whose_responses_are_not_saved(): void {
		$this->assertNull( Decisions::monitored( 'comment', null ) );
		$this->assertSame( [], $GLOBALS['simple_spam_shield_test_wp_queries'] );
	}

	public function test_the_monitored_review_reports_decisions(): void {
		$GLOBALS['simple_spam_shield_test_options']['simple_spam_shield_monitor_mode__jetpack_form']  = 'monitor';
		$GLOBALS['simple_spam_shield_test_options']['simple_spam_shield_monitor_since__jetpack_form'] = time() - 86400;
		$GLOBALS['simple_spam_shield_test_wp_query_hook'] = static function ( array $query ): int {
			$decision = array_column( array_filter( $query['meta_query'], 'is_array' ), 'value', 'key' )[ Decisions::META_DECISION ] ?? '';
			return [ '' => 14, 'spam' => 12, 'not_spam' => 2 ][ $decision ];
		};

		ob_start();
		Monitor_Review::render( Jetpack_Forms::CONTEXT );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Of the 14 saved responses it would have blocked, you marked 12 as spam and 2 as not spam.', $html );
	}

	public function test_the_monitored_review_says_nothing_of_decisions_without_responses(): void {
		$GLOBALS['simple_spam_shield_test_options']['simple_spam_shield_monitor_mode__jetpack_form'] = 'monitor';

		ob_start();
		Monitor_Review::render( Jetpack_Forms::CONTEXT );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Monitoring', $html );
		$this->assertStringNotContainsString( 'saved response', $html );
	}
}
