<?php
declare( strict_types=1 );

use FluentForm\Framework\Validator\ValidationException;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Simple_Spam_Shield\Core\Config;
use Simple_Spam_Shield\Core\Guard_Runner;
use Simple_Spam_Shield\Guards\Honeypot;
use Simple_Spam_Shield\Integrations\Fluent_Forms;

/** What the wp_send_json() stand-in throws, so a test can read the answer. */
final class Fake_JSON_Sent extends Exception {
	public function __construct( public mixed $response, public int $status ) {
		parent::__construct( 'JSON sent' );
	}
}

if ( ! function_exists( 'wp_send_json' ) ) {
	function wp_send_json( $response, $status_code = null ) {
		throw new Fake_JSON_Sent( $response, (int) $status_code );
	}
}

/** Fluent Forms (#40). */
final class FluentFormsIntegrationTest extends TestCase {

	private const SECRET = 'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee';

	protected function setUp(): void {
		// Fluent Forms' exception, except in the test of what happens without it.
		if ( 'test_without_fluent_forms_exception_class_the_refusal_is_sent_as_json' !== $this->name() ) {
			require_once __DIR__ . '/fixtures/fluent-forms-validation-exception.php';
		}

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
		$_SERVER['REMOTE_ADDR']                                   = '198.51.100.46';
		$this->post_form();

		Guard_Runner::init();
	}

	private function token(): string {
		$issued = time() - 30;
		return $issued . '.' . hash_hmac( 'sha256', (string) $issued, self::SECRET );
	}

	/**
	 * Post the form as Fluent Forms' script does: the whole form as one
	 * URL-encoded `data` value, slashed as WordPress slashes $_POST.
	 */
	private function post_form( array $extra = [] ): void {
		$_POST = [
			'action'  => 'fluentform_submit',
			'form_id' => '1',
			'data'    => addslashes(
				http_build_query(
					array_merge(
						[
							'names'                              => [
								'first_name' => 'Jane',
								'last_name'  => 'Doe',
							],
							'message'                            => 'Hello',
							'simple_spam_shield_form_loaded'     => $this->token(),
							'simple_spam_shield_behavioral_data' => '',
						],
						$extra
					)
				)
			),
		];
	}

	/** The default contact form's inputs, as Fluent Forms lists them, plus a few. */
	private function fields(): array {
		return [
			'names'             => [ 'element' => 'input_name' ],
			'names[first_name]' => [ 'element' => 'input_text' ],
			'names[last_name]'  => [ 'element' => 'input_text' ],
			'email'             => [ 'element' => 'input_email' ],
			'phone'             => [ 'element' => 'phone' ],
			'website'           => [ 'element' => 'input_url' ],
			'subject'           => [ 'element' => 'input_text' ],
			'message'           => [ 'element' => 'textarea' ],
			'topic'             => [ 'element' => 'select' ],
			'password'          => [ 'element' => 'input_password' ],
		];
	}

	/** The values Fluent Forms hands to hooks for those inputs. */
	private function form_data( array $overrides = [] ): array {
		return array_replace(
			[
				'names'    => [
					'first_name' => 'Jane',
					'last_name'  => 'Doe',
				],
				'email'    => 'jane@example.com',
				'phone'    => '(412) 908-3376',
				'website'  => 'https://jane.example',
				'subject'  => 'Opening hours',
				'message'  => 'Hello, when are you open on Sundays?',
				'topic'    => 'Sales',
				'password' => 'hunter2-secret',
			],
			$overrides
		);
	}

	/** Run the check and return the refusal's form-level message, or null. */
	private function refusal( array $form_data = [] ): ?string {
		try {
			Fluent_Forms::check( $this->fields(), $this->form_data( $form_data ) );
		} catch ( ValidationException $e ) {
			$this->assertSame( 422, $e->getCode() );
			return $e->errors()['errors']['restricted'][0] ?? '';
		}

		return null;
	}

	// --- what each field is read as -----------------------------------------

	public function test_fields_are_read_by_their_type(): void {
		$data = Fluent_Forms::submission_data( $this->fields(), $this->form_data(), [] );

		$this->assertSame( "Opening hours\n\nHello, when are you open on Sundays?", $data['content'] );
		$this->assertSame( 'Jane Doe', $data['author'] );
		$this->assertSame( 'jane@example.com', $data['email'] );
		$this->assertSame( '(412) 908-3376', $data['phone'] );
	}

	public function test_a_password_website_or_choice_is_never_content(): void {
		$content = Fluent_Forms::submission_data( $this->fields(), $this->form_data(), [] )['content'];

		$this->assertStringNotContainsString( 'hunter2', $content );
		$this->assertStringNotContainsString( 'jane.example', $content );
		$this->assertStringNotContainsString( 'Sales', $content );
	}

	public function test_the_parts_of_a_name_are_not_read_twice(): void {
		$form_data                      = $this->form_data();
		$form_data['names[first_name]'] = 'Jane';

		$data = Fluent_Forms::submission_data( $this->fields(), $form_data, [] );

		$this->assertStringNotContainsString( 'Jane', $data['content'] );
	}

	public function test_only_the_first_name_and_email_fields_are_the_sender(): void {
		$fields              = $this->fields();
		$fields['names_2']   = [ 'element' => 'input_name' ];
		$fields['email_2']   = [ 'element' => 'input_email' ];
		$form_data           = $this->form_data();
		$form_data['names_2'] = [ 'first_name' => 'Someone' ];
		$form_data['email_2'] = 'other@example.com';

		$data = Fluent_Forms::submission_data( $fields, $form_data, [] );

		$this->assertSame( 'Jane Doe', $data['author'] );
		$this->assertSame( 'jane@example.com', $data['email'] );
	}

	public function test_a_middle_name_is_kept_and_empty_parts_dropped(): void {
		$data = Fluent_Forms::submission_data(
			$this->fields(),
			$this->form_data(
				[
					'names' => [
						'first_name'  => 'Jane',
						'middle_name' => '',
						'last_name'   => 'Doe',
					],
				]
			),
			[]
		);

		$this->assertSame( 'Jane Doe', $data['author'] );
	}

	public function test_a_rich_text_field_is_content(): void {
		$fields                 = $this->fields();
		$fields['details']      = [ 'element' => 'rich_text_input' ];
		$form_data              = $this->form_data();
		$form_data['details']   = '<p>More detail</p>';

		$this->assertStringEndsWith( "\n\n<p>More detail</p>", Fluent_Forms::submission_data( $fields, $form_data, [] )['content'] );
	}

	public function test_fields_missing_from_the_data_or_malformed_are_skipped(): void {
		$fields          = $this->fields();
		$fields['bogus'] = 'not a field';
		$form_data       = $this->form_data();
		unset( $form_data['subject'] );

		$this->assertSame( 'Hello, when are you open on Sundays?', Fluent_Forms::submission_data( $fields, $form_data, [] )['content'] );
	}

	public function test_the_protection_fields_come_from_the_posted_form(): void {
		$this->post_form(
			[
				Honeypot::field_name()               => 'http://bot.example',
				'simple_spam_shield_behavioral_data' => '{"moves":3}',
			]
		);

		try {
			Fluent_Forms::check( $this->fields(), $this->form_data() );
			$this->fail( 'the filled honeypot was not read from the posted form' );
		} catch ( ValidationException $e ) {
			$this->assertNotSame( '', $e->errors()['errors']['restricted'][0] ?? '' );
		}
	}

	public function test_without_the_posted_form_the_token_guards_skip(): void {
		$_POST = [];

		$this->assertNull( $this->refusal(), 'no token is not a refusal outside comments' );

		$_POST = [ 'data' => [ 'not', 'a', 'string' ] ];
		$this->assertNull( $this->refusal() );
	}

	// --- the check -----------------------------------------------------------

	public function test_a_genuine_submission_is_not_refused(): void {
		$this->assertNull( $this->refusal() );
	}

	public function test_a_blocked_keyword_in_a_text_field_is_refused_at_form_level(): void {
		$GLOBALS['simple_spam_shield_test_options']['simple_spam_shield_keyword_block_enabled'] = true;
		$GLOBALS['simple_spam_shield_test_options']['simple_spam_shield_blocked_keywords']      = "casino\nviagra";

		$this->assertNotEmpty( $this->refusal( [ 'subject' => 'Cheap casino deals' ] ) );
	}

	public function test_the_refusal_is_escaped_because_fluent_forms_inserts_it_as_html(): void {
		$refuse = new ReflectionMethod( Fluent_Forms::class, 'refuse' );

		try {
			$refuse->invoke( null, 'Refused <b>here</b> & "now"' );
			$this->fail( 'Expected Fluent Forms\' validation exception.' );
		} catch ( ValidationException $e ) {
			$this->assertSame(
				'Refused &lt;b&gt;here&lt;/b&gt; &amp; &quot;now&quot;',
				$e->errors()['errors']['restricted'][0] ?? ''
			);
		}
	}

	public function test_a_website_field_does_not_count_against_the_link_limit(): void {
		$GLOBALS['simple_spam_shield_test_options']['simple_spam_shield_link_limit_enabled'] = true;
		$GLOBALS['simple_spam_shield_test_options']['simple_spam_shield_link_limit_max']     = 0;

		$this->assertNull( $this->refusal() );
		$this->assertNotEmpty( $this->refusal( [ 'message' => 'See https://spam.example' ] ), 'a link in the message still counts' );
	}

	public function test_a_text_field_holding_only_a_web_address_does_not_count_against_the_link_limit(): void {
		$GLOBALS['simple_spam_shield_test_options']['simple_spam_shield_link_limit_enabled'] = true;
		$GLOBALS['simple_spam_shield_test_options']['simple_spam_shield_link_limit_max']     = 0;

		// A "Website" field built from a single-line text field.
		$this->assertNull( $this->refusal( [ 'subject' => 'https://jane.example/shop' ] ) );
		$this->assertNotEmpty( $this->refusal( [ 'subject' => 'Visit https://spam.example now' ] ), 'an address among words still counts' );
		$this->assertNotEmpty( $this->refusal( [ 'message' => 'https://spam.example' ] ), 'a paragraph field holding only an address still counts' );
	}

	public function test_a_placeholder_in_a_phone_field_is_refused_once_the_check_blocks(): void {
		$GLOBALS['simple_spam_shield_test_options']['simple_spam_shield_placeholder_phone_log_only'] = false;

		$this->assertNotEmpty( $this->refusal( [ 'phone' => '(202) 555-0142' ] ) );
	}

	public function test_blocks_are_logged_as_fluent_forms(): void {
		$GLOBALS['simple_spam_shield_test_options']['simple_spam_shield_log_blocked'] = true;
		$this->post_form( [ Honeypot::field_name() => 'http://bot.example' ] );

		$this->refusal();

		$this->assertSame( 'fluent_forms', $GLOBALS['simple_spam_shield_test_log_rows'][0]['context'] ?? null );
	}

	public function test_a_malformed_call_does_not_fatal(): void {
		Fluent_Forms::check( null, $this->form_data() );
		Fluent_Forms::check( $this->fields(), 'data' );

		$this->assertSame( [], $GLOBALS['simple_spam_shield_test_transients'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_without_fluent_forms_exception_class_the_refusal_is_sent_as_json(): void {
		$this->assertFalse( class_exists( ValidationException::class, false ) );
		$this->post_form( [ Honeypot::field_name() => 'http://bot.example' ] );

		try {
			Fluent_Forms::check( $this->fields(), $this->form_data() );
			$this->fail( 'not refused' );
		} catch ( Fake_JSON_Sent $sent ) {
			$this->assertSame( 422, $sent->status );
			$this->assertNotEmpty( $sent->response['errors']['restricted'][0] ?? '' );
		}
	}

	// --- what the guards record waits for Fluent Forms' own checks ----------

	public function test_nothing_is_recorded_until_fluent_forms_saves_the_submission(): void {
		$this->assertNull( $this->refusal() );
		$this->assertSame( [], $GLOBALS['simple_spam_shield_test_transients'], 'the duplicate guard has not recorded it yet' );

		Fluent_Forms::settle( [ 'status' => 'unread' ] );
		$this->assertNotEmpty( $GLOBALS['simple_spam_shield_test_transients'], 'recorded once Fluent Forms is saving it' );

		$this->assertNotEmpty( $this->refusal(), 'the same message again is a duplicate' );
	}

	public function test_a_submission_akismet_marked_as_spam_is_not_recorded(): void {
		$this->assertNull( $this->refusal() );

		Fluent_Forms::settle( [ 'status' => 'spam' ] );

		$this->assertSame( [], $GLOBALS['simple_spam_shield_test_transients'] );
	}

	public function test_a_submission_fluent_forms_refused_can_be_sent_again(): void {
		// Fluent Forms refuses it after this check (a required field left
		// empty, or its own honeypot), so it never gets to saving it.
		$this->assertNull( $this->refusal() );

		$this->assertNull( $this->refusal(), 'not refused as a duplicate' );
	}

	// --- hooks ---------------------------------------------------------------

	private function define_fluent_forms(): void {
		// init() registers only when Fluent Forms is loaded. Nothing else in
		// the unit tests reads the constant.
		if ( ! defined( 'FLUENTFORM_VERSION' ) ) {
			define( 'FLUENTFORM_VERSION', '7.0.1' );
		}
	}

	private function has_action( string $hook, string $method ): bool {
		return in_array( [ Fluent_Forms::class, $method ], $GLOBALS['simple_spam_shield_test_actions'][ $hook ] ?? [], true );
	}

	public function test_forms_get_the_fields_the_check_and_the_commit(): void {
		$this->define_fluent_forms();
		Fluent_Forms::init();

		$this->assertTrue( $this->has_action( 'fluentform/form_element_start', 'render_fields' ) );
		$this->assertTrue( $this->has_action( 'fluentform/before_form_validation', 'check' ) );
		$this->assertTrue( $this->has_action( 'fluentform/before_insert_submission', 'settle' ) );
		$this->assertNotFalse( has_filter( 'simple_spam_shield_form_selectors', [ Fluent_Forms::class, 'add_selector' ] ) );
		$this->assertNotFalse( has_filter( 'simple_spam_shield_contexts', [ Fluent_Forms::class, 'register_context' ] ) );
	}

	public function test_switching_protection_off_keeps_only_the_context(): void {
		$this->define_fluent_forms();
		$GLOBALS['simple_spam_shield_test_options']['simple_spam_shield_protect_fluent_forms'] = '';

		Fluent_Forms::init();

		$this->assertFalse( $this->has_action( 'fluentform/before_form_validation', 'check' ) );
		$this->assertFalse( $this->has_action( 'fluentform/form_element_start', 'render_fields' ) );
		$this->assertNotFalse( has_filter( 'simple_spam_shield_contexts', [ Fluent_Forms::class, 'register_context' ] ), 'per-form settings stay reachable' );
	}

	public function test_the_context_and_selector_are_registered(): void {
		$this->assertArrayHasKey( 'fluent_forms', Fluent_Forms::register_context( [] ) );
		$this->assertContains( 'form.frm-fluent-form', Fluent_Forms::add_selector( [] ) );
	}

	public function test_the_hidden_fields_are_printed(): void {
		ob_start();
		Fluent_Forms::render_fields();
		$out = (string) ob_get_clean();

		$this->assertStringContainsString( 'name="simple_spam_shield_form_loaded"', $out );
		$this->assertStringContainsString( 'name="' . Honeypot::field_name() . '"', $out );
	}
}
