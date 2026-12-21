<?php
/**
 * Comments integration — protects WordPress comments, and WooCommerce
 * product reviews, which are comments too.
 *
 * This is a thin integration class (the "consumer" pattern from the
 * reference architecture). It hooks into WP's comment lifecycle and
 * delegates all spam-checking to the Guard_Runner pipeline. A review is
 * checked in its own context, under its own setting: see context().
 *
 * @package Simple_Spam_Shield
 */

declare( strict_types=1 );

namespace Simple_Spam_Shield\Integrations;

use Simple_Spam_Shield\Core\Assets;
use Simple_Spam_Shield\Core\Guard_Runner;

final class Comments {

	/**
	 * Akismet's comment check, which this integration stops for a comment it
	 * has already sent to the spam queue. See skip_akismet().
	 */
	private const AKISMET_CHECK = [ 'Akismet', 'auto_check_comment' ];

	/**
	 * Whether the comment being checked was flagged by a guard. Reset at the
	 * start of every check: one request can create several comments.
	 *
	 * @var bool
	 */
	private static bool $flagged = false;

	/**
	 * The priority Akismet's check was removed from, so the next check can
	 * put it back; null when it was not removed.
	 *
	 * @var int|null
	 */
	private static ?int $akismet_removed_at = null;

	/**
	 * Register hooks.
	 */
	public static function init(): void {
		if ( ! (bool) get_option( 'simple_spam_shield_protect_comments', true ) ) {
			return;
		}

		add_action( 'comment_form', [ __CLASS__, 'render_fields' ] );
		// Priority 0, ahead of Akismet's check at 1, so that check can be
		// skipped for a comment flagged here (see skip_akismet()).
		add_filter( 'preprocess_comment', [ __CLASS__, 'check_comment' ], 0 );
		add_filter( 'pre_comment_approved', [ __CLASS__, 'maybe_mark_spam' ], 99, 2 );
	}

	/**
	 * Print the honeypot and signed token inside a comment form.
	 *
	 * WordPress's comment_form() fires this action just before its closing
	 * </form> tag, so the fields are part of the form's HTML. Until 1.7.3 guard.js added
	 * them, reading the token from an inline script WordPress prints for it.
	 * A Content Security Policy that allows only the site's own script files
	 * blocks that inline script, so guard.js added nothing, and a comment
	 * without a token is refused as coming from a browser without JavaScript.
	 * Every genuine comment was refused. Rendered here, the fields do not
	 * depend on JavaScript at all; guard.js finds the form by its honeypot
	 * and adds only the behavioral tracking.
	 *
	 * WooCommerce's review forms, classic and block, are built by
	 * comment_form() too. Its integration registers this same callback, and
	 * WordPress keeps one copy of a callback registered twice on one hook, so
	 * a form never gets the fields twice.
	 */
	public static function render_fields(): void {
		echo Assets::field_markup(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Pre-escaped markup.
	}

	/**
	 * Run the guard pipeline on a comment submission.
	 *
	 * @param array $commentdata Comment data array.
	 * @return array Unmodified data if checks pass.
	 */
	public static function check_comment( array $commentdata ): array {
		// A flag, and Akismet's removal, belong to one comment. Until 1.9.0
		// the flag was never reset, so every later comment created in the
		// same request (an import, say) went to the spam queue too.
		self::$flagged = false;
		self::restore_akismet();

		$context = self::context( $commentdata );

		if ( ! self::protects( $context ) ) {
			return $commentdata;
		}

		// Skip logged-in users with moderate_comments capability.
		if ( current_user_can( 'moderate_comments' ) ) {
			return $commentdata;
		}

		// Build normalized data for the guard pipeline.
		$data = self::normalize( $commentdata );

		$result = Guard_Runner::run( $data, $context );

		if ( is_wp_error( $result ) ) {
			// Hard-block mode: reject outright with an error page.
			if ( (bool) get_option( 'simple_spam_shield_hard_block', false ) ) {
				wp_die(
					esc_html( $result->get_error_message() ),
					esc_html__( 'Comment Blocked', 'onsite-spam-guard' ),
					[
						'response'  => 403,
						'back_link' => true,
					]
				);
			}

			// Default: let the comment save but route it to the spam queue,
			// so a false positive can be recovered by a moderator instead of
			// being lost. The status is applied via pre_comment_approved.
			self::$flagged = true;
			self::skip_akismet();
		}

		return $commentdata;
	}

	/**
	 * The context a comment is checked in: woo_review for a review of a
	 * WooCommerce product, comment for anything else.
	 *
	 * Until 1.9.0 reviews were checked as comments, so the Per-form tab's
	 * product review settings, monitor mode included, never applied (#90).
	 * Decided from the post's type, not the comment's: WooCommerce sets the
	 * type to "review" on preprocess_comment at priority 1, after this check.
	 * A `product` post type without WooCommerce loaded is another plugin's,
	 * and its comments stay comments.
	 *
	 * @param array $commentdata Comment data array.
	 */
	public static function context( array $commentdata ): string {
		$post_id = (int) ( $commentdata['comment_post_ID'] ?? 0 );

		if ( $post_id > 0 && did_action( 'woocommerce_init' ) && WooCommerce::POST_TYPE === get_post_type( $post_id ) ) {
			return WooCommerce::CONTEXT;
		}

		return 'comment';
	}

	/**
	 * Whether this context's protection is on. Both integrations register
	 * the check, so it runs whichever setting is on, and asks here.
	 *
	 * @param string $context The comment's context.
	 */
	private static function protects( string $context ): bool {
		$option = WooCommerce::CONTEXT === $context ? 'simple_spam_shield_protect_woo_reviews' : 'simple_spam_shield_protect_comments';

		return (bool) get_option( $option, true );
	}

	/**
	 * Stop Akismet checking a comment this plugin has sent to the spam queue.
	 *
	 * Akismet checks every comment on preprocess_comment, at priority 1,
	 * whatever an earlier check decided; it skips only a comment that matches
	 * WordPress's Disallowed Comment Keys, and has no filter for skipping one.
	 * A comment flagged here is spam either way, so asking Akismet costs a
	 * check, which its plans are priced by, and sends a bot's submission to
	 * a third party for nothing.
	 *
	 * WordPress runs each priority from a copy of its callbacks, so a callback
	 * removed while its own priority runs still runs. That is why this
	 * integration checks at priority 0, and why an Akismet check at 0 or below
	 * is left alone. Without its check Akismet records nothing about the
	 * comment; its "Check for spam" button can still check it later. A comment
	 * this plugin only monitors, or let through, still reaches Akismet.
	 */
	private static function skip_akismet(): void {
		$priority = has_filter( 'preprocess_comment', self::AKISMET_CHECK );

		if ( false === $priority || $priority <= 0 ) {
			return;
		}

		/**
		 * Filters whether Akismet skips a comment this plugin has sent to spam.
		 *
		 * Return false to have Akismet check every comment, as it did before
		 * 1.9.0, for example to keep its comment history complete.
		 *
		 * @since 1.9.0
		 *
		 * @param bool $skip Whether to skip Akismet's check. Default true.
		 */
		if ( ! (bool) apply_filters( 'simple_spam_shield_skip_akismet', true ) ) {
			return;
		}

		if ( remove_filter( 'preprocess_comment', self::AKISMET_CHECK, $priority ) ) {
			self::$akismet_removed_at = (int) $priority;
		}
	}

	/**
	 * Put back Akismet's check, if the previous comment removed it.
	 *
	 * Called at the start of every check. Added while this integration's
	 * priority runs, it still runs at its own priority for this comment.
	 */
	private static function restore_akismet(): void {
		if ( null === self::$akismet_removed_at ) {
			return;
		}

		add_filter( 'preprocess_comment', self::AKISMET_CHECK, self::$akismet_removed_at );
		self::$akismet_removed_at = null;
	}

	/**
	 * Force a flagged comment into the spam queue.
	 *
	 * @param int|string $approved    Current approval status.
	 * @param array      $commentdata Comment data (unused).
	 * @return int|string 'spam' when flagged, otherwise the original status.
	 */
	public static function maybe_mark_spam( $approved, $commentdata ) {
		unset( $commentdata );
		return self::$flagged ? 'spam' : $approved;
	}

	/**
	 * Normalize comment data into the format the guards expect.
	 */
	private static function normalize( array $commentdata ): array {
		return [
			'content'                            => $commentdata['comment_content'] ?? '',
			'author'                             => $commentdata['comment_author'] ?? '',
			'email'                              => $commentdata['comment_author_email'] ?? '',
			// JS-injected fields from a public form submission; there is no
			// plugin nonce to verify at this stage (that is the optional Nonce
			// guard's job downstream). Values are sanitized on read.
			// phpcs:disable WordPress.Security.NonceVerification.Missing
			'simple_spam_shield_website_url'     => \Simple_Spam_Shield\Guards\Honeypot::value_from_request( $_POST ),
			'simple_spam_shield_form_loaded'     => sanitize_text_field( wp_unslash( $_POST['simple_spam_shield_form_loaded'] ?? '' ) ),
			'simple_spam_shield_behavioral_data' => sanitize_textarea_field( wp_unslash( $_POST['simple_spam_shield_behavioral_data'] ?? '' ) ),
			// phpcs:enable WordPress.Security.NonceVerification.Missing
		];
	}
}
