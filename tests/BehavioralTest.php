<?php
declare( strict_types=1 );

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Simple_Spam_Shield\Core\Contexts;
use Simple_Spam_Shield\Guards\Behavioral;

final class BehavioralTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['simple_spam_shield_test_options'] = [ 'simple_spam_shield_behavioral_threshold' => 0.6 ];
	}

	private function guard(): Behavioral {
		return new Behavioral( 'behavioral', [ 'threshold' => 0.6 ] );
	}

	private function payload( array $behavior ): array {
		return [ 'simple_spam_shield_behavioral_data' => (string) wp_json_encode_compat( $behavior ) ];
	}

	public function test_blocks_botlike_interaction(): void {
		// Fast submit + no mouse movement + no clicks => 0.4 + 0.3 + 0.2 = 0.9.
		$result = $this->guard()->check(
			$this->payload( [ 'time_spent' => 1, 'mouse_movements' => 0, 'clicks' => 0 ] ),
			'comment'
		);
		$this->assertInstanceOf( WP_Error::class, $result );
	}

	public function test_allows_humanlike_interaction(): void {
		$result = $this->guard()->check(
			$this->payload( [ 'time_spent' => 30, 'mouse_movements' => 50, 'clicks' => 4 ] ),
			'comment'
		);
		$this->assertTrue( $result );
	}

	public function test_skips_when_data_absent(): void {
		$this->assertTrue( $this->guard()->check( [], 'comment' ) );
	}

	public function test_skips_on_malformed_json(): void {
		$data = [ 'simple_spam_shield_behavioral_data' => '{not valid json' ];
		$this->assertTrue( $this->guard()->check( $data, 'comment' ) );
	}

	public function test_json_that_is_not_an_object_is_skipped(): void {
		foreach ( [ '5', 'true', '"text"', 'null' ] as $json ) {
			$this->assertTrue( $this->guard()->check( [ 'simple_spam_shield_behavioral_data' => $json ], 'comment' ), $json );
		}
	}

	// --- the score -----------------------------------------------------------

	private function score( array $behavior ): float {
		return ( new ReflectionMethod( Behavioral::class, 'calculate_score' ) )->invoke( $this->guard(), $behavior );
	}

	/**
	 * Each rule on its own, and where its band starts and ends.
	 *
	 * @return array<string, array{0: array<string, int|float|string>, 1: float}>
	 */
	public static function rules(): array {
		return [
			'nothing suspicious'                         => [ [ 'time_spent' => 30, 'mouse_movements' => 50, 'clicks' => 1 ], 0.0 ],
			'under 3 seconds'                            => [ [ 'time_spent' => 2.9, 'mouse_movements' => 50, 'clicks' => 1 ], 0.4 ],
			'exactly 3 seconds is the next band'         => [ [ 'time_spent' => 3, 'mouse_movements' => 50, 'clicks' => 1 ], 0.2 ],
			'under 10 seconds'                           => [ [ 'time_spent' => 9.9, 'mouse_movements' => 50, 'clicks' => 1 ], 0.2 ],
			'exactly 10 seconds adds nothing'            => [ [ 'time_spent' => 10, 'mouse_movements' => 50, 'clicks' => 1 ], 0.0 ],
			'fewer than 5 mouse movements'               => [ [ 'time_spent' => 30, 'mouse_movements' => 4, 'clicks' => 1 ], 0.3 ],
			'5 mouse movements are enough'               => [ [ 'time_spent' => 30, 'mouse_movements' => 5, 'clicks' => 1 ], 0.0 ],
			'no clicks under 5 seconds'                  => [ [ 'time_spent' => 4.9, 'mouse_movements' => 50, 'clicks' => 0 ], 0.4 ],
			'no clicks from 5 seconds on adds nothing'   => [ [ 'time_spent' => 5, 'mouse_movements' => 50, 'clicks' => 0 ], 0.2 ],
			'every rule at once'                         => [ [ 'time_spent' => 1, 'mouse_movements' => 0, 'clicks' => 0 ], 0.9 ],
			// The time bands need a time above 0; the no-clicks rule doesn't.
			'no time reported'                           => [ [ 'mouse_movements' => 0, 'clicks' => 0 ], 0.5 ],
			'nothing reported'                           => [ [], 0.5 ],
			'numbers sent as strings are read as numbers' => [ [ 'time_spent' => '1', 'mouse_movements' => '0', 'clicks' => '0' ], 0.9 ],
		];
	}

	#[DataProvider( 'rules' )]
	public function test_each_rule_adds_its_points( array $behavior, float $expected ): void {
		$this->assertEqualsWithDelta( $expected, $this->score( $behavior ), 1e-9 );
	}

	public function test_a_score_at_the_threshold_blocks_and_below_it_passes(): void {
		$behavior = [ 'time_spent' => 8, 'mouse_movements' => 0, 'clicks' => 1 ]; // 0.2 + 0.3.

		$GLOBALS['simple_spam_shield_test_options']['simple_spam_shield_behavioral_threshold'] = 0.5;
		$this->assertInstanceOf( WP_Error::class, $this->guard()->check( $this->payload( $behavior ), 'comment' ) );

		$GLOBALS['simple_spam_shield_test_options']['simple_spam_shield_behavioral_threshold'] = 0.6;
		$this->assertTrue( $this->guard()->check( $this->payload( $behavior ), 'comment' ) );
	}

	public function test_a_per_form_threshold_changes_the_verdict_for_that_form_only(): void {
		$behavior = [ 'time_spent' => 1, 'mouse_movements' => 0, 'clicks' => 1 ]; // 0.4 + 0.3.

		$GLOBALS['simple_spam_shield_test_options'][ Contexts::option( 'simple_spam_shield_behavioral_threshold', 'comment' ) ] = 0.8;

		$this->assertTrue( $this->guard()->check( $this->payload( $behavior ), 'comment' ) );
		$this->assertInstanceOf( WP_Error::class, $this->guard()->check( $this->payload( $behavior ), 'cf7' ), 'other forms keep the global 0.6' );
	}

	/**
	 * What realistic visitors score today, at the default threshold. These pin
	 * the current rules: #102 asks whether touch visitors, who never move a
	 * mouse, should start at 0.3. Change them deliberately, with that issue.
	 *
	 * @return array<string, array{0: array<string, int|float>, 1: bool}>
	 */
	public static function visitors(): array {
		return [
			'phone, 25 s, taps submit'                => [ [ 'time_spent' => 25, 'mouse_movements' => 0, 'clicks' => 2 ], true ],
			'phone, 8 s, taps submit'                 => [ [ 'time_spent' => 8, 'mouse_movements' => 0, 'clicks' => 1 ], true ],
			'phone, autofill, 2.5 s'                  => [ [ 'time_spent' => 2.5, 'mouse_movements' => 0, 'clicks' => 1 ], false ],
			'form submitted by a script, 4 s'         => [ [ 'time_spent' => 4, 'mouse_movements' => 0, 'clicks' => 0 ], false ],
			'desktop, 2 s, mouse, button click'       => [ [ 'time_spent' => 2, 'mouse_movements' => 30, 'clicks' => 1 ], true ],
			'a client reporting nothing useful'       => [ [], true ],
		];
	}

	#[DataProvider( 'visitors' )]
	public function test_realistic_visitors_at_the_default_threshold( array $behavior, bool $passes ): void {
		$result = $this->guard()->check(
			[ 'simple_spam_shield_behavioral_data' => [] === $behavior ? '{}' : $this->payload( $behavior )['simple_spam_shield_behavioral_data'] ],
			'comment'
		);

		$this->assertSame( $passes, true === $result );
	}
}

/**
 * Local JSON encoder so the test does not depend on a WP stub.
 */
function wp_json_encode_compat( array $data ): string {
	return json_encode( $data );
}
