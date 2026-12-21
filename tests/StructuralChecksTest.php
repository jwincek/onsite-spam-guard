<?php
declare( strict_types=1 );

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Simple_Spam_Shield\Core\Config;
use Simple_Spam_Shield\Core\Guard_Runner;
use Simple_Spam_Shield\Guards\Name_Url;
use Simple_Spam_Shield\Guards\Own_Domain_Message;
use Simple_Spam_Shield\Guards\Own_Domain_Sender;
use Simple_Spam_Shield\Guards\Placeholder_Phone;

/**
 * The structural checks (#75): a link in the name, a sender at the site's own
 * domain, a placeholder phone number, the site's own address in the message.
 *
 * Every example is made up. The test site is https://site.test.
 */
final class StructuralChecksTest extends TestCase {

	protected function setUp(): void {
		Config::init( SIMPLE_SPAM_SHIELD_PLUGIN_ROOT . '/config/' );
		$GLOBALS['simple_spam_shield_test_options'] = [];
		$GLOBALS['simple_spam_shield_test_filters'] = [];
		$GLOBALS['simple_spam_shield_test_user_id'] = 0;
		unset( $GLOBALS['simple_spam_shield_test_home_url'] );
	}

	protected function tearDown(): void {
		$GLOBALS['simple_spam_shield_test_user_id'] = 0;
		unset( $GLOBALS['simple_spam_shield_test_home_url'] );
	}

	private function def( string $slug ): array {
		return Guard_Runner::definitions()[ $slug ];
	}

	private function name_url(): Name_Url {
		return new Name_Url( 'name_url', $this->def( 'name_url' ) );
	}

	private function sender(): Own_Domain_Sender {
		return new Own_Domain_Sender( 'own_domain_sender', $this->def( 'own_domain_sender' ) );
	}

	private function message(): Own_Domain_Message {
		return new Own_Domain_Message( 'own_domain_message', $this->def( 'own_domain_message' ) );
	}

	private function phone(): Placeholder_Phone {
		return new Placeholder_Phone( 'placeholder_phone', $this->def( 'placeholder_phone' ) );
	}

	// --- defaults -----------------------------------------------------------

	public function test_the_link_in_a_name_check_blocks_from_the_start(): void {
		$def = $this->def( 'name_url' );

		$this->assertTrue( $def['enabled_by_default'] );
		$this->assertFalse( Guard_Runner::log_only_by_default( $def ) );
	}

	public function test_the_other_three_start_on_trial(): void {
		foreach ( [ 'own_domain_sender', 'placeholder_phone', 'own_domain_message' ] as $slug ) {
			$def = $this->def( $slug );
			$this->assertTrue( $def['enabled_by_default'], $slug );
			$this->assertTrue( Guard_Runner::log_only_by_default( $def ), $slug );
		}
	}

	public function test_activation_defaults_match_the_definitions(): void {
		$settings = json_decode( (string) file_get_contents( SIMPLE_SPAM_SHIELD_PLUGIN_ROOT . '/config/settings.json' ), true );
		$defaults = $settings['defaults'] ?? $settings;

		foreach ( [ 'name_url', 'own_domain_sender', 'placeholder_phone', 'own_domain_message' ] as $slug ) {
			$def = $this->def( $slug );
			$this->assertSame( $def['enabled_by_default'], $defaults[ "{$slug}_enabled" ] ?? null, "{$slug}_enabled" );
			$this->assertSame( Guard_Runner::log_only_by_default( $def ), $defaults[ "{$slug}_log_only" ] ?? false, "{$slug}_log_only" );
		}
	}

	// --- a link in the name -------------------------------------------------

	/** @return array<string, array{string}> */
	public static function names_with_links(): array {
		return [
			'http'        => [ 'http://cheap-pills.example' ],
			'https'       => [ 'Best deals https://deals.example/now' ],
			'www'         => [ 'www.seo-service.example' ],
			'upper case'  => [ 'HTTPS://SHOUTY.EXAMPLE' ],
			'anchor'      => [ '<a href="/offer">Bob</a>' ],
			'BBCode'      => [ '[url=x.example]Bob[/url]' ],
		];
	}

	#[DataProvider( 'names_with_links' )]
	public function test_a_name_with_a_link_is_rejected( string $name ): void {
		$this->assertInstanceOf( WP_Error::class, $this->name_url()->check( [ 'author' => $name ], 'comment' ) );
	}

	/** @return array<string, array{string}> */
	public static function real_names(): array {
		return [
			'apostrophe'   => [ "Siobhan O'Brien" ],
			'mixed case'   => [ 'Hamish McLaughlin' ],
			'initials'     => [ 'J.R.R. Tolkien' ],
			'title'        => [ 'Dr. Ana Souza' ],
			'www in word'  => [ 'Awwwesome Farms' ],
			'empty'        => [ '' ],
		];
	}

	#[DataProvider( 'real_names' )]
	public function test_a_real_name_passes( string $name ): void {
		$this->assertTrue( $this->name_url()->check( [ 'author' => $name ], 'comment' ) );
	}

	public function test_only_the_name_field_is_read(): void {
		$this->assertTrue( $this->name_url()->check( [ 'author' => 'Jo', 'content' => 'See https://x.example' ], 'comment' ) );
	}

	// --- a sender at the site's own domain ----------------------------------

	public function test_a_sender_at_the_sites_domain_is_flagged(): void {
		$this->assertInstanceOf( WP_Error::class, $this->sender()->check( [ 'email' => 'office@site.test' ], 'jetpack_form' ) );
	}

	public function test_the_comparison_ignores_case_and_www(): void {
		$this->assertInstanceOf( WP_Error::class, $this->sender()->check( [ 'email' => 'Office@WWW.Site.Test' ], 'jetpack_form' ) );

		$GLOBALS['simple_spam_shield_test_home_url'] = 'https://www.site.test/blog';
		$this->assertInstanceOf( WP_Error::class, $this->sender()->check( [ 'email' => 'office@site.test' ], 'jetpack_form' ) );
	}

	public function test_other_domains_pass(): void {
		foreach ( [ 'jane@example.com', 'jane@mail.site.test', 'jane@site.test.example', 'jane@notsite.test', '' ] as $email ) {
			$this->assertTrue( $this->sender()->check( [ 'email' => $email ], 'jetpack_form' ), $email );
		}
	}

	public function test_a_logged_in_user_is_exempt(): void {
		$GLOBALS['simple_spam_shield_test_user_id'] = 3;

		$this->assertTrue( $this->sender()->check( [ 'email' => 'office@site.test' ], 'jetpack_form' ) );
	}

	public function test_a_site_without_a_host_flags_nothing(): void {
		$GLOBALS['simple_spam_shield_test_home_url'] = '';

		$this->assertTrue( $this->sender()->check( [ 'email' => 'office@' ], 'jetpack_form' ) );
	}

	// --- the site's own address in the message ------------------------------

	/** @return array<string, array{string}> */
	public static function messages_naming_the_site(): array {
		return [
			'bare domain'    => [ 'I just visited site.test and loved it.' ],
			'end of line'    => [ 'Your website: site.test' ],
			'sentence end'   => [ 'I came across site.test.' ],
			'www'            => [ 'Saw www.site.test today' ],
			'home page URL'  => [ 'About https://site.test - can we talk?' ],
			'trailing slash' => [ 'About https://site.test/ - can we talk?' ],
			'upper case'     => [ 'SITE.TEST NEEDS MORE TRAFFIC' ],
		];
	}

	#[DataProvider( 'messages_naming_the_site' )]
	public function test_a_message_naming_the_site_is_flagged( string $content ): void {
		$this->assertInstanceOf( WP_Error::class, $this->message()->check( [ 'content' => $content ], 'jetpack_form' ) );
	}

	/** @return array<string, array{string}> */
	public static function messages_that_pass(): array {
		return [
			'link to a page'    => [ 'Is https://site.test/products/honey still in stock?' ],
			'email address'     => [ 'Please reply to me@site.test' ],
			'longer domain'     => [ 'Try site.testing.example instead' ],
			'subdomain'         => [ 'The shop at shop.site.test is down' ],
			'prefix'            => [ 'Visit mysite.test' ],
			'business name'     => [ 'Hello Site Test team!' ],
			'empty'             => [ '' ],
		];
	}

	#[DataProvider( 'messages_that_pass' )]
	public function test_other_messages_pass( string $content ): void {
		$this->assertTrue( $this->message()->check( [ 'content' => $content ], 'jetpack_form' ) );
	}

	// --- placeholder phone numbers ------------------------------------------

	/** @return array<string, array{string}> */
	public static function placeholders(): array {
		return [
			'555 exchange'      => [ '(202) 555-0142' ],
			'555 with +1'       => [ '+1 212 555 0100' ],
			'one digit'         => [ '000-000-0000' ],
			'repeated pair'     => [ '1212121234' ],
			'repeated triple'   => [ '310-310-3101' ],
			'another triple'    => [ '2102102101' ],
			'repeated five'     => [ '4567845678' ],
			'sequence up'       => [ '123-456-7890' ],
			'sequence from 0'   => [ '0123456789' ],
			'sequence down'     => [ '987.654.3210' ],
			'leading 1'         => [ '1-987-654-3210' ],
		];
	}

	#[DataProvider( 'placeholders' )]
	public function test_placeholder_numbers_are_recognised( string $number ): void {
		$this->assertTrue( Placeholder_Phone::is_placeholder( $number ) );
	}

	/** @return array<string, array{string}> */
	public static function ordinary_numbers(): array {
		return [
			'ordinary'        => [ '(412) 908-3376' ],
			'dots'            => [ '724.381.2290' ],
			'leading 1'       => [ '1 814 226 7041' ],
			'too short'       => [ '555-0142' ],
			'too long'        => [ '12345678901234' ],
			'partial run'     => [ '1234567099' ],
		];
	}

	#[DataProvider( 'ordinary_numbers' )]
	public function test_ordinary_numbers_are_not( string $number ): void {
		$this->assertFalse( Placeholder_Phone::is_placeholder( $number ) );
	}

	public function test_a_placeholder_in_the_phone_field_is_flagged(): void {
		$this->assertInstanceOf( WP_Error::class, $this->phone()->check( [ 'phone' => '(202) 555-0142' ], 'cf7' ) );
	}

	public function test_the_phone_field_wins_over_the_content(): void {
		$data = [
			'phone'   => '(412) 908-3376',
			'content' => 'Order number 2102102101',
		];

		$this->assertTrue( $this->phone()->check( $data, 'cf7' ) );
	}

	public function test_without_a_phone_field_the_content_is_read(): void {
		$this->assertInstanceOf( WP_Error::class, $this->phone()->check( [ 'content' => 'Jane 2102102101 hello' ], 'jetpack_form' ) );
		$this->assertTrue( $this->phone()->check( [ 'content' => 'Call me on (412) 908-3376' ], 'jetpack_form' ) );
	}

	public function test_any_placeholder_among_several_numbers_is_flagged(): void {
		$content = 'Office (412) 908-3376, mobile 555-555-5555';

		$this->assertInstanceOf( WP_Error::class, $this->phone()->check( [ 'content' => $content ], 'jetpack_form' ) );
	}

	public function test_another_countrys_number_is_not_read_as_north_american(): void {
		// Without the country code, "123 456 7890" would be a sequence.
		$this->assertTrue( $this->phone()->check( [ 'phone' => '+49 123 456 7890' ], 'cf7' ) );
	}

	public function test_ten_digits_inside_a_longer_number_are_ignored(): void {
		// Neither the first ten digits nor the last ten are a phone number.
		$this->assertTrue( $this->phone()->check( [ 'content' => 'Tracking 21021021019' ], 'jetpack_form' ) );
		$this->assertTrue( $this->phone()->check( [ 'content' => 'Tracking 92102102101' ], 'jetpack_form' ) );
	}
}
