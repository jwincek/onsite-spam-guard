<?php
declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use Simple_Spam_Shield\Core\Config;
use Simple_Spam_Shield\Core\Guard_Runner;
use Simple_Spam_Shield\Guards\Honeypot;
use Simple_Spam_Shield\Integrations\WPForms;

/** Stand-in for WPForms_Process: only its public errors are used. */
final class Fake_WPForms_Process {
	public $errors = [];
}

/** Stand-in for the object wpforms() returns: only obj() is used. */
final class Fake_WPForms {
	public function __construct( public ?object $process ) {}

	public function obj( string $name ): ?object {
		return 'process' === $name ? $this->process : null;
	}
}

if ( ! function_exists( 'wpforms' ) ) {
	function wpforms(): Fake_WPForms {
		return $GLOBALS['simple_spam_shield_test_wpforms'];
	}
}

/** WPForms (#38). */
final class WPFormsIntegrationTest extends TestCase {

	private const SECRET = 'dddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddd';

	private const FORM_ID = 5;

	private Fake_WPForms_Process $process;

	protected function setUp(): void {
		Config::init( SIMPLE_SPAM_SHIELD_PLUGIN_ROOT . '/config/' );
		$GLOBALS['simple_spam_shield_test_options']               = [
			'simple_spam_shield_enabled'      => true,
			'simple_spam_shield_log_blocked'  => false,
			'simple_spam_shield_token_secret' => self::SECRET,
		];
		$GLOBALS['simple_spam_shield_test_transients']            = [];
		$GLOBALS['simple_spam_shield_test_transient_expirations'] = [];
		$GLOBALS['simple_spam_shield_test_filters']               = [];
		$GLOBALS['simple_spam_shield_test_actions']               = [];
		$GLOBALS['simple_spam_shield_test_log_rows']              = [];
		$_SERVER['REMOTE_ADDR']                                   = '198.51.100.45';
		$_POST                                                    = [ 'simple_spam_shield_form_loaded' => $this->token() ];

		$this->process                               = new Fake_WPForms_Process();
		$GLOBALS['simple_spam_shield_test_wpforms'] = new Fake_WPForms( $this->process );

		Guard_Runner::init();
	}

	private function token(): string {
		$issued = time() - 30;
		return $issued . '.' . hash_hmac( 'sha256', (string) $issued, self::SECRET );
	}

	/** A contact form as WPForms stores it: fields keyed by ID. */
	private function form_data(): array {
		return [
			'id'     => self::FORM_ID,
			'fields' => [
				1 => [ 'id' => '1', 'type' => 'name', 'format' => 'first-last' ],
				2 => [ 'id' => '2', 'type' => 'email' ],
				3 => [ 'id' => '3', 'type' => 'phone' ],
				4 => [ 'id' => '4', 'type' => 'url' ],
				5 => [ 'id' => '5', 'type' => 'text' ],
				6 => [ 'id' => '6', 'type' => 'textarea' ],
				7 => [ 'id' => '7', 'type' => 'select' ],
			],
		];
	}

	/** The values WPForms posts for that form. */
	private function entry( array $overrides = [] ): array {
		return [
			'id'     => (string) self::FORM_ID,
			'fields' => array_replace(
				[
					1 => [ 'first' => 'Jane', 'last' => 'Doe' ],
					2 => 'jane@example.com',
					3 => '(412) 908-3376',
					4 => 'https://jane.example',
					5 => 'Question about opening hours',
					6 => 'Hello, when are you open on Sundays?',
					7 => 'Sales',
				],
				$overrides
			),
		];
	}

	private function header_error(): ?string {
		return $this->process->errors[ self::FORM_ID ]['header'] ?? null;
	}

	// --- what each field is read as -----------------------------------------

	public function test_fields_are_read_by_their_type(): void {
		$data = WPForms::submission_data( $this->entry(), $this->form_data() );

		$this->assertSame( "Question about opening hours\n\nHello, when are you open on Sundays?", $data['content'] );
		$this->assertSame( 'Jane Doe', $data['author'] );
		$this->assertSame( 'jane@example.com', $data['email'] );
		$this->assertSame( '(412) 908-3376', $data['phone'] );
	}

	public function test_a_website_field_and_a_dropdown_are_not_content(): void {
		$data = WPForms::submission_data( $this->entry(), $this->form_data() );

		$this->assertStringNotContainsString( 'jane.example', $data['content'] );
		$this->assertStringNotContainsString( 'Sales', $data['content'] );
	}

	public function test_a_simple_name_and_a_confirmed_email(): void {
		$form                               = $this->form_data();
		$form['fields'][1]['format']        = 'simple';
		$entry                              = $this->entry(
			[
				1 => 'Jane Doe',
				2 => [
					'primary'   => 'jane@example.com',
					'secondary' => 'jane@example.com',
				],
			]
		);

		$data = WPForms::submission_data( $entry, $form );

		$this->assertSame( 'Jane Doe', $data['author'] );
		$this->assertSame( 'jane@example.com', $data['email'] );
	}

	public function test_a_middle_name_is_kept_and_empty_parts_dropped(): void {
		$data = WPForms::submission_data(
			$this->entry( [ 1 => [ 'first' => 'Jane', 'middle' => '', 'last' => 'Doe' ] ] ),
			$this->form_data()
		);

		$this->assertSame( 'Jane Doe', $data['author'] );
	}

	public function test_only_the_first_name_and_email_fields_are_the_sender(): void {
		$form              = $this->form_data();
		$form['fields'][8] = [ 'id' => '8', 'type' => 'name' ];
		$form['fields'][9] = [ 'id' => '9', 'type' => 'email' ];
		$entry             = $this->entry();

		$entry['fields'][8] = 'Someone Else';
		$entry['fields'][9] = 'other@example.com';

		$data = WPForms::submission_data( $entry, $form );

		$this->assertSame( 'Jane Doe', $data['author'] );
		$this->assertSame( 'jane@example.com', $data['email'] );
	}

	public function test_every_text_field_is_content(): void {
		$form               = $this->form_data();
		$form['fields'][10] = [ 'id' => '10', 'type' => 'richtext' ];
		$entry              = $this->entry();

		$entry['fields'][10] = '<p>More detail</p>';

		$this->assertStringEndsWith( "\n\n<p>More detail</p>", WPForms::submission_data( $entry, $form )['content'] );
	}

	public function test_fields_missing_from_the_entry_or_malformed_are_skipped(): void {
		$form              = $this->form_data();
		$form['fields'][8] = 'not a field';
		$entry             = $this->entry();
		unset( $entry['fields'][5] );

		$data = WPForms::submission_data( $entry, $form );

		$this->assertSame( 'Hello, when are you open on Sundays?', $data['content'] );
		$this->assertSame( [ 'content' => '', 'author' => '', 'email' => '', 'phone' => '' ], array_intersect_key( WPForms::submission_data( [], [] ), array_flip( [ 'content', 'author', 'email', 'phone' ] ) ) );
	}

	public function test_the_protection_fields_come_from_the_request(): void {
		$_POST[ Honeypot::field_name() ]                 = 'http://bot.example';
		$_POST['simple_spam_shield_behavioral_data']     = '{"moves":3}';
		$data                                            = WPForms::submission_data( $this->entry(), $this->form_data() );

		$this->assertSame( 'http://bot.example', $data['simple_spam_shield_website_url'] );
		$this->assertSame( $this->token(), $data['simple_spam_shield_form_loaded'] );
		$this->assertSame( '{"moves":3}', $data['simple_spam_shield_behavioral_data'] );
	}

	// --- the check -----------------------------------------------------------

	public function test_a_genuine_submission_gets_no_error(): void {
		WPForms::check( $this->entry(), $this->form_data() );

		$this->assertSame( [], $this->process->errors );
	}

	public function test_a_filled_honeypot_is_refused_with_a_form_error(): void {
		$_POST[ Honeypot::field_name() ] = 'http://bot.example';

		WPForms::check( $this->entry(), $this->form_data() );

		$this->assertNotEmpty( $this->header_error() );
	}

	public function test_a_blocked_keyword_in_a_text_field_is_refused(): void {
		$GLOBALS['simple_spam_shield_test_options']['simple_spam_shield_keyword_block_enabled'] = true;
		$GLOBALS['simple_spam_shield_test_options']['simple_spam_shield_blocked_keywords']      = "casino\nviagra";

		WPForms::check( $this->entry( [ 5 => 'Cheap casino deals' ] ), $this->form_data() );

		$this->assertNotEmpty( $this->header_error() );
	}

	public function test_errors_wpforms_already_found_are_kept(): void {
		$this->process->errors = [ self::FORM_ID => [ 6 => 'This field is required.' ] ];
		$_POST[ Honeypot::field_name() ] = 'http://bot.example';

		WPForms::check( $this->entry(), $this->form_data() );

		$this->assertSame( 'This field is required.', $this->process->errors[ self::FORM_ID ][6] );
		$this->assertNotEmpty( $this->header_error() );
	}

	public function test_a_website_field_does_not_count_against_the_link_limit(): void {
		$GLOBALS['simple_spam_shield_test_options']['simple_spam_shield_link_limit_enabled'] = true;
		$GLOBALS['simple_spam_shield_test_options']['simple_spam_shield_link_limit_max']     = 0;

		WPForms::check( $this->entry(), $this->form_data() );
		$this->assertNull( $this->header_error() );

		WPForms::check( $this->entry( [ 6 => 'See https://spam.example' ] ), $this->form_data() );
		$this->assertNotEmpty( $this->header_error(), 'a link in the message still counts' );
	}

	public function test_a_text_field_holding_only_a_web_address_does_not_count_against_the_link_limit(): void {
		$GLOBALS['simple_spam_shield_test_options']['simple_spam_shield_link_limit_enabled'] = true;
		$GLOBALS['simple_spam_shield_test_options']['simple_spam_shield_link_limit_max']     = 0;

		// A "Website" field built from a single-line text field, as in Contact Form 7.
		WPForms::check( $this->entry( [ 5 => 'https://jane.example/shop' ] ), $this->form_data() );
		$this->assertNull( $this->header_error() );

		WPForms::check( $this->entry( [ 5 => 'Visit https://spam.example now' ] ), $this->form_data() );
		$this->assertNotEmpty( $this->header_error(), 'an address among words still counts' );

		$this->process->errors = [];
		WPForms::check( $this->entry( [ 6 => 'https://spam.example' ] ), $this->form_data() );
		$this->assertNotEmpty( $this->header_error(), 'a paragraph field holding only an address still counts' );
	}

	public function test_a_placeholder_in_a_phone_field_is_refused_once_the_check_blocks(): void {
		$GLOBALS['simple_spam_shield_test_options']['simple_spam_shield_placeholder_phone_log_only'] = false;

		WPForms::check( $this->entry( [ 3 => '(202) 555-0142' ] ), $this->form_data() );

		$this->assertNotEmpty( $this->header_error() );
	}

	public function test_blocks_are_logged_as_wpforms(): void {
		$GLOBALS['simple_spam_shield_test_options']['simple_spam_shield_log_blocked'] = true;
		$_POST[ Honeypot::field_name() ] = 'http://bot.example';

		WPForms::check( $this->entry(), $this->form_data() );

		$this->assertSame( 'wpforms', $GLOBALS['simple_spam_shield_test_log_rows'][0]['context'] ?? null );
	}

	public function test_a_malformed_call_or_a_missing_processor_does_not_fatal(): void {
		WPForms::check( null, $this->form_data() );
		WPForms::check( $this->entry(), 'form' );

		$_POST[ Honeypot::field_name() ]             = 'http://bot.example';
		$GLOBALS['simple_spam_shield_test_wpforms'] = new Fake_WPForms( null );
		WPForms::check( $this->entry(), $this->form_data() );

		$this->assertSame( [], $this->process->errors );
	}

	public function test_without_wpforms_processor_nothing_is_checked_or_logged(): void {
		$GLOBALS['simple_spam_shield_test_options']['simple_spam_shield_log_blocked'] = true;
		$_POST[ Honeypot::field_name() ]             = 'http://bot.example';
		$GLOBALS['simple_spam_shield_test_wpforms'] = new Fake_WPForms( null );

		WPForms::check( $this->entry(), $this->form_data() );

		// A block it couldn't enforce would be logged for a submission WPForms saves.
		$this->assertSame( [], $GLOBALS['simple_spam_shield_test_log_rows'] );
	}

	public function test_a_malformed_email_value_is_skipped_without_a_warning(): void {
		$warnings = [];
		set_error_handler(
			static function ( int $level, string $message ) use ( &$warnings ): bool {
				$warnings[] = $message;
				return true;
			}
		);

		try {
			$data = WPForms::submission_data( $this->entry( [ 2 => [ 'primary' => [ 'x' ] ] ] ), $this->form_data() );
		} finally {
			restore_error_handler();
		}

		$this->assertSame( [], $warnings );
		$this->assertSame( 'x', $data['email'], 'flattened as every other field is, never "Array"' );
	}

	// --- what the guards record waits for WPForms' own checks ---------------

	public function test_nothing_is_recorded_until_wpforms_accepts_the_submission(): void {
		WPForms::check( $this->entry(), $this->form_data() );
		$this->assertSame( [], $GLOBALS['simple_spam_shield_test_transients'], 'the duplicate guard has not recorded it yet' );

		WPForms::settle();
		$this->assertNotEmpty( $GLOBALS['simple_spam_shield_test_transients'], 'recorded once WPForms accepted it' );

		WPForms::check( $this->entry(), $this->form_data() );
		$this->assertNotEmpty( $this->header_error(), 'the same message again is a duplicate' );
	}

	public function test_a_submission_wpforms_refused_can_be_sent_again(): void {
		// WPForms refuses it after this check (a required field left empty),
		// so wpforms_process_complete never fires.
		WPForms::check( $this->entry(), $this->form_data() );

		// The visitor fills the field in and sends the same message.
		WPForms::check( $this->entry(), $this->form_data() );
		$this->assertNull( $this->header_error(), 'not refused as a duplicate' );
	}

	// --- hooks ---------------------------------------------------------------

	private function define_wpforms(): void {
		// init() registers only when WPForms is loaded. Nothing else in the
		// unit tests reads the constant.
		if ( ! defined( 'WPFORMS_VERSION' ) ) {
			define( 'WPFORMS_VERSION', '2.0.6' );
		}
	}

	private function has_action( string $hook, string $method ): bool {
		return in_array( [ WPForms::class, $method ], $GLOBALS['simple_spam_shield_test_actions'][ $hook ] ?? [], true );
	}

	public function test_forms_get_the_fields_the_check_and_the_commit(): void {
		$this->define_wpforms();
		WPForms::init();

		$this->assertTrue( $this->has_action( 'wpforms_display_submit_before', 'render_fields' ) );
		$this->assertTrue( $this->has_action( 'wpforms_process_before', 'check' ) );
		$this->assertTrue( $this->has_action( 'wpforms_process_complete', 'settle' ) );
		$this->assertNotFalse( has_filter( 'simple_spam_shield_form_selectors', [ WPForms::class, 'add_selector' ] ) );
		$this->assertNotFalse( has_filter( 'simple_spam_shield_contexts', [ WPForms::class, 'register_context' ] ) );
	}

	public function test_switching_protection_off_keeps_only_the_context(): void {
		$this->define_wpforms();
		$GLOBALS['simple_spam_shield_test_options']['simple_spam_shield_protect_wpforms'] = '';

		WPForms::init();

		$this->assertFalse( $this->has_action( 'wpforms_process_before', 'check' ) );
		$this->assertFalse( $this->has_action( 'wpforms_display_submit_before', 'render_fields' ) );
		$this->assertNotFalse( has_filter( 'simple_spam_shield_contexts', [ WPForms::class, 'register_context' ] ), 'per-form settings stay reachable' );
	}

	public function test_the_context_and_selector_are_registered(): void {
		$this->assertArrayHasKey( 'wpforms', WPForms::register_context( [] ) );
		$this->assertContains( '.wpforms-form', WPForms::add_selector( [] ) );
	}

	public function test_the_hidden_fields_are_printed(): void {
		ob_start();
		WPForms::render_fields();
		$out = (string) ob_get_clean();

		$this->assertStringContainsString( 'name="simple_spam_shield_form_loaded"', $out );
		$this->assertStringContainsString( 'name="' . Honeypot::field_name() . '"', $out );
	}
}
