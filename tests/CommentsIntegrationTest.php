<?php
declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use Simple_Spam_Shield\Core\Config;
use Simple_Spam_Shield\Core\Guard_Runner;
use Simple_Spam_Shield\Integrations\Comments;
use Simple_Spam_Shield\Integrations\WooCommerce;

/**
 * Integration test: a comment submission flows through the real guard
 * pipeline (Comments -> Guard_Runner -> the configured guards) and a
 * blocked submission is routed to the spam queue rather than discarded.
 *
 * Uses the actual config/guards.json definitions; only WordPress's own
 * functions are stubbed (see tests/bootstrap.php).
 */
final class CommentsIntegrationTest extends TestCase {

	private const SECRET = 'integration-test-secret-key-at-least-64-characters-0123456789abcd';

	public static function setUpBeforeClass(): void {
		// Load the real guard definitions and register the pipeline once
		// (Guard_Runner::init() appends, so it must not run per-test).
		Config::init( SIMPLE_SPAM_SHIELD_PLUGIN_ROOT . '/config/' );
		Guard_Runner::init();
	}

	protected function setUp(): void {
		$GLOBALS['simple_spam_shield_test_options']    = [
			'simple_spam_shield_enabled'          => true,
			'simple_spam_shield_protect_comments' => true,
			'simple_spam_shield_log_blocked'      => false, // no DB writes under unit tests
			'simple_spam_shield_token_secret'     => self::SECRET,
		];
		$GLOBALS['simple_spam_shield_test_transients'] = [];
		$GLOBALS['simple_spam_shield_test_caps']       = [];
		$_SERVER['REMOTE_ADDR']                        = '198.51.100.23';
		$_POST                                         = [];

		// Reset the integration's own state. Not the "flagged" flag: a check
		// must reset that itself, because one request can create several
		// comments (test_a_flag_belongs_to_one_comment).
		( new ReflectionProperty( Comments::class, 'akismet_removed_at' ) )->setValue( null, null );
		$GLOBALS['simple_spam_shield_test_filters']     = [];
		$GLOBALS['simple_spam_shield_test_did_actions'] = [];
		$GLOBALS['simple_spam_shield_test_post_types']  = [ 7 => 'post', 42 => 'product' ];
	}

	/** A comment on post 42, a product; WooCommerce loaded unless told not. */
	private function review( array $commentdata, bool $woocommerce = true ): array {
		if ( $woocommerce ) {
			$GLOBALS['simple_spam_shield_test_did_actions']['woocommerce_init'] = 1;
		}
		return [ 'comment_post_ID' => 42 ] + $commentdata;
	}

	/** A comment on post 7, a blog post. */
	private function on_post( array $commentdata ): array {
		return [ 'comment_post_ID' => 7 ] + $commentdata;
	}

	private const AKISMET = [ 'Akismet', 'auto_check_comment' ];

	/** Akismet registers its comment check at priority 1. */
	private function with_akismet( int $priority = 1 ): void {
		add_filter( 'preprocess_comment', self::AKISMET, $priority );
	}

	private function spam_commentdata(): array {
		$_POST['simple_spam_shield_website_url'] = 'http://bot.example';
		return $this->commentdata();
	}

	private function clean_commentdata(): array {
		$_POST = [ 'simple_spam_shield_form_loaded' => $this->valid_token() ];
		return $this->commentdata();
	}

	private function valid_token(): string {
		$issued = time() - 30;
		return $issued . '.' . hash_hmac( 'sha256', (string) $issued, self::SECRET );
	}

	private function commentdata(): array {
		return [
			'comment_content'      => 'A genuinely nice and helpful comment.',
			'comment_author'       => 'Alice',
			'comment_author_email' => 'alice@example.com',
		];
	}

	// --- Akismet (#89) and per-comment state --------------------------------

	public function test_comments_are_checked_ahead_of_akismet(): void {
		Comments::init();
		$this->assertSame( 0, has_filter( 'preprocess_comment', [ Comments::class, 'check_comment' ] ) );
	}

	public function test_a_flag_belongs_to_one_comment(): void {
		Comments::check_comment( $this->spam_commentdata() );
		$this->assertSame( 'spam', Comments::maybe_mark_spam( 0, [] ) );

		Comments::check_comment( $this->clean_commentdata() );
		$this->assertSame( 1, Comments::maybe_mark_spam( 1, [] ), 'a later comment in the same request is not spam because an earlier one was' );
	}

	public function test_a_moderators_comment_after_a_flagged_one_is_not_spam(): void {
		Comments::check_comment( $this->spam_commentdata() );
		$GLOBALS['simple_spam_shield_test_caps'] = [ 'moderate_comments' => true ];
		Comments::check_comment( $this->spam_commentdata() );
		$this->assertSame( 1, Comments::maybe_mark_spam( 1, [] ) );
	}

	public function test_a_flagged_comment_skips_akismet(): void {
		$this->with_akismet();
		Comments::check_comment( $this->spam_commentdata() );
		$this->assertFalse( has_filter( 'preprocess_comment', self::AKISMET ) );
	}

	public function test_akismet_is_back_for_the_next_comment(): void {
		$this->with_akismet();
		Comments::check_comment( $this->spam_commentdata() );
		Comments::check_comment( $this->clean_commentdata() );
		$this->assertSame( 1, has_filter( 'preprocess_comment', self::AKISMET ), 'restored at the priority it was removed from' );
	}

	public function test_akismet_is_back_even_when_the_next_comment_skips_the_checks(): void {
		$this->with_akismet();
		Comments::check_comment( $this->spam_commentdata() );
		$GLOBALS['simple_spam_shield_test_caps'] = [ 'moderate_comments' => true ];
		Comments::check_comment( $this->commentdata() );
		$this->assertSame( 1, has_filter( 'preprocess_comment', self::AKISMET ) );
	}

	public function test_a_comment_let_through_still_reaches_akismet(): void {
		$this->with_akismet();
		Comments::check_comment( $this->clean_commentdata() );
		$this->assertSame( 1, has_filter( 'preprocess_comment', self::AKISMET ) );
	}

	public function test_a_monitored_comment_still_reaches_akismet(): void {
		$GLOBALS['simple_spam_shield_test_options']['simple_spam_shield_monitor_mode'] = true;
		$this->with_akismet();
		Comments::check_comment( $this->spam_commentdata() );
		$this->assertSame( 1, has_filter( 'preprocess_comment', self::AKISMET ) );
	}

	public function test_a_site_can_keep_akismet_checking_every_comment(): void {
		add_filter( 'simple_spam_shield_skip_akismet', static fn() => false );
		$this->with_akismet();
		Comments::check_comment( $this->spam_commentdata() );
		$this->assertSame( 1, has_filter( 'preprocess_comment', self::AKISMET ) );
	}

	public function test_an_akismet_check_that_runs_first_is_left_alone(): void {
		// At priority 0 or below it would run anyway: WordPress runs a
		// priority from a copy of its callbacks.
		$this->with_akismet( 0 );
		Comments::check_comment( $this->spam_commentdata() );
		$this->assertSame( 0, has_filter( 'preprocess_comment', self::AKISMET ) );
	}

	public function test_nothing_is_removed_without_akismet(): void {
		Comments::check_comment( $this->spam_commentdata() );
		$this->assertNull( ( new ReflectionProperty( Comments::class, 'akismet_removed_at' ) )->getValue() );
	}

	// --- WooCommerce reviews (#90) ------------------------------------------

	public function test_a_review_of_a_product_is_checked_as_a_review(): void {
		Comments::check_comment( $this->review( $this->spam_commentdata() ) );
		$this->assertSame( 'woo_review', Guard_Runner::last_result()['context'] );
		$this->assertSame( 'spam', Comments::maybe_mark_spam( 1, [] ) );
	}

	public function test_a_comment_on_anything_else_is_a_comment(): void {
		$this->assertSame( 'comment', Comments::context( $this->on_post( $this->commentdata() ) ) );
		$this->assertSame( 'comment', Comments::context( $this->commentdata() ), 'no post at all' );
		$this->assertSame( 'comment', Comments::context( $this->review( $this->commentdata(), false ) ), "a product post type without WooCommerce is another plugin's" );
	}

	public function test_reviews_are_checked_with_comment_protection_off(): void {
		$GLOBALS['simple_spam_shield_test_options']['simple_spam_shield_protect_comments'] = false;

		Comments::check_comment( $this->review( $this->spam_commentdata() ) );
		$this->assertSame( 'spam', Comments::maybe_mark_spam( 1, [] ), 'the review is checked' );

		Comments::check_comment( $this->on_post( $this->spam_commentdata() ) );
		$this->assertSame( 1, Comments::maybe_mark_spam( 1, [] ), 'the blog comment is not' );
	}

	public function test_reviews_are_left_alone_with_review_protection_off(): void {
		$GLOBALS['simple_spam_shield_test_options']['simple_spam_shield_protect_woo_reviews'] = false;

		Comments::check_comment( $this->review( $this->spam_commentdata() ) );
		$this->assertSame( 1, Comments::maybe_mark_spam( 1, [] ), 'the review is not checked' );

		Comments::check_comment( $this->on_post( $this->spam_commentdata() ) );
		$this->assertSame( 'spam', Comments::maybe_mark_spam( 1, [] ), 'the blog comment is' );
	}

	public function test_monitoring_reviews_alone_monitors_reviews_alone(): void {
		$GLOBALS['simple_spam_shield_test_options']['simple_spam_shield_monitor_mode__woo_review'] = 'monitor';

		Comments::check_comment( $this->review( $this->spam_commentdata() ) );
		$this->assertSame( 'monitored', Guard_Runner::last_result()['outcome'] );
		$this->assertSame( 1, Comments::maybe_mark_spam( 1, [] ), 'a monitored review is let through' );

		Comments::check_comment( $this->on_post( $this->spam_commentdata() ) );
		$this->assertSame( 'spam', Comments::maybe_mark_spam( 1, [] ), 'comments are still enforced' );
	}

	public function test_woocommerce_registers_the_review_check(): void {
		WooCommerce::register_hooks();
		$this->assertSame( 0, has_filter( 'preprocess_comment', [ Comments::class, 'check_comment' ] ) );
		$this->assertSame( 99, has_filter( 'pre_comment_approved', [ Comments::class, 'maybe_mark_spam' ] ) );
	}

	public function test_clean_submission_is_not_routed_to_spam(): void {
		$_POST['simple_spam_shield_website_url'] = '';
		$_POST['simple_spam_shield_form_loaded'] = $this->valid_token();

		$data = Comments::check_comment( $this->commentdata() );

		// Returned unchanged and left with its original approval status.
		$this->assertSame( 'A genuinely nice and helpful comment.', $data['comment_content'] );
		$this->assertSame( 1, Comments::maybe_mark_spam( 1, $data ) );
	}

	public function test_honeypot_hit_is_routed_to_the_spam_queue(): void {
		$_POST['simple_spam_shield_website_url'] = 'http://spam.example'; // bot filled the trap
		$_POST['simple_spam_shield_form_loaded'] = $this->valid_token();

		$data = Comments::check_comment( $this->commentdata() );

		$this->assertSame( 'spam', Comments::maybe_mark_spam( 1, $data ) );
	}

	public function test_forged_token_is_routed_to_the_spam_queue(): void {
		$_POST['simple_spam_shield_website_url'] = '';
		$_POST['simple_spam_shield_form_loaded'] = '123.deadbeef'; // bad signature

		Comments::check_comment( $this->commentdata() );

		$this->assertSame( 'spam', Comments::maybe_mark_spam( 1, [] ) );
	}

	public function test_moderator_submissions_bypass_the_pipeline(): void {
		$GLOBALS['simple_spam_shield_test_caps']['moderate_comments'] = true;
		$_POST['simple_spam_shield_website_url']                      = 'http://spam.example';

		$data = Comments::check_comment( $this->commentdata() );

		// Not flagged, despite the honeypot being filled.
		$this->assertSame( 1, Comments::maybe_mark_spam( 1, $data ) );
	}

	public function test_hard_block_mode_rejects_instead_of_routing(): void {
		$GLOBALS['simple_spam_shield_test_options']['simple_spam_shield_hard_block'] = true;
		$_POST['simple_spam_shield_website_url']                                     = 'http://spam.example';
		$_POST['simple_spam_shield_form_loaded']                                     = $this->valid_token();

		// The wp_die() stub throws so we can assert the hard-block path.
		$this->expectException( \RuntimeException::class );
		Comments::check_comment( $this->commentdata() );
	}

	// --- the fields in the rendered form --------------------------------------

	/**
	 * The fields are rendered on the server, inside the form. They used to be
	 * added only by guard.js, from an inline script a strict Content Security
	 * Policy blocks; without them every genuine comment was refused.
	 */
	public function test_the_comment_form_action_prints_the_fields_inside_the_form(): void {
		$GLOBALS['simple_spam_shield_test_actions'] = [];
		Comments::init();
		$this->assertContains( [ Comments::class, 'render_fields' ], $GLOBALS['simple_spam_shield_test_actions']['comment_form'] ?? [] );

		ob_start();
		do_action( 'comment_form', 1 );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'class="onsite-spam-guard-hp-wrap"', $html );
		$this->assertSame( 1, substr_count( $html, 'name="simple_spam_shield_form_loaded"' ) );
		$this->assertSame( 1, substr_count( $html, 'name="simple_spam_shield_behavioral_data"' ) );
	}

	public function test_the_rendered_token_is_one_the_guards_accept(): void {
		ob_start();
		Comments::render_fields();
		preg_match( '/name="simple_spam_shield_form_loaded" value="([^"]+)"/', (string) ob_get_clean(), $token );

		$this->assertNotFalse( \Simple_Spam_Shield\Core\Token::verify( $token[1] ?? '' ) );
	}

	/** The review forms are comment forms: WooCommerce registers the same callback. */
	public function test_woocommerce_review_forms_get_the_same_fields(): void {
		$GLOBALS['simple_spam_shield_test_actions'] = [];
		WooCommerce::register_hooks();

		$this->assertContains( [ Comments::class, 'render_fields' ], $GLOBALS['simple_spam_shield_test_actions']['comment_form'] ?? [] );
	}

	/** With protection off, the form is left alone. */
	public function test_no_fields_when_comment_protection_is_off(): void {
		$GLOBALS['simple_spam_shield_test_actions']                                           = [];
		$GLOBALS['simple_spam_shield_test_options']['simple_spam_shield_protect_comments'] = false;
		Comments::init();

		$this->assertArrayNotHasKey( 'comment_form', $GLOBALS['simple_spam_shield_test_actions'] );
	}
}
