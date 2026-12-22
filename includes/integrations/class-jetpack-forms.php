<?php
/**
 * Jetpack Forms integration — protects Jetpack Contact Form block submissions.
 *
 * Jetpack's contact form (the jetpack/contact-form block, or the classic
 * shortcode) sends submissions through its own processing pipeline. This
 * integration renders the plugin's fields into the form through
 * jetpack_contact_form_html, and runs the guards in
 * jetpack_contact_form_is_spam, so Jetpack handles a rejection through its
 * own UX.
 *
 * @package Simple_Spam_Shield
 */

declare( strict_types=1 );

namespace Simple_Spam_Shield\Integrations;

use Simple_Spam_Shield\Core\Assets;
use Simple_Spam_Shield\Core\Decisions;
use Simple_Spam_Shield\Core\Guard_Runner;

final class Jetpack_Forms {

	/** The context Jetpack form submissions are checked in. */
	public const CONTEXT = 'jetpack_form';

	/** The post type Jetpack saves each response as. */
	public const POST_TYPE = 'feedback';

	/**
	 * The verdict on the submission being processed, waiting for Jetpack to
	 * save it as a response.
	 *
	 * @var array{outcome: string, guards: list<string>, context: string}|null
	 */
	private static ?array $pending = null;

	/**
	 * Register hooks — only if Jetpack is active.
	 */
	public static function init(): void {
		// The owner's spam / not-spam decisions in Jetpack's Responses screen
		// are counted against the verdict recorded on each response. Watched
		// even with protection switched off since, so responses checked
		// before then still count.
		Decisions::track( self::CONTEXT, self::POST_TYPE );
		add_action( 'transition_post_status', [ __CLASS__, 'record_decision' ], 10, 3 );

		// A site that tells Jetpack not to keep visitor addresses gets none
		// in this plugin's log either, for the same submissions.
		add_filter( 'simple_spam_shield_logged_ip', [ __CLASS__, 'forget_ip' ], 10, 3 );

		if ( ! (bool) get_option( 'simple_spam_shield_protect_jetpack_forms', true ) ) {
			return;
		}

		// Render the honeypot and signed token into the form itself, as the
		// Contact Form 7, WP Job Manager and registration integrations do.
		// guard.js used to add them by matching Jetpack's markup, and that
		// markup changed: current Jetpack (16.3.1 here) puts the form in
		// .jetpack-contact-form-container, which no selector matched. No field
		// reached the form, so every guard that reads one skipped, and on a
		// live site only the content guards ran. A filter on the finished
		// HTML does not depend on class names.
		add_filter( 'jetpack_contact_form_html', [ __CLASS__, 'add_fields' ] );

		// Jetpack's contact form spam filter — returns true to mark as spam.
		// Priority 5, ahead of Jetpack's own checks at 10, its blocklist and
		// Akismet. Akismet's returns early for a submission already marked
		// spam, so one refused here costs no Akismet check. At 10 the order
		// depended on which plugin registered first.
		add_filter( 'jetpack_contact_form_is_spam', [ __CLASS__, 'check_form' ], 5, 2 );

		// Fallback: hook into the grunion (Jetpack forms module) processing.
		add_filter( 'grunion_contact_form_is_spam', [ __CLASS__, 'check_form' ], 5, 2 );

		// Checking first means a submission passes here before Jetpack's own
		// checks have run, so what the guards record about it is held until
		// the end of the filter.
		add_filter( 'jetpack_contact_form_is_spam', [ __CLASS__, 'settle' ], PHP_INT_MAX );
		add_filter( 'grunion_contact_form_is_spam', [ __CLASS__, 'settle' ], PHP_INT_MAX );

		// Jetpack saves the response after the spam filter has run; store the
		// verdict on it then.
		add_action( 'grunion_after_feedback_post_inserted', [ __CLASS__, 'record_verdict' ], 10, 1 );
	}

	/**
	 * Put the plugin's fields inside the form, right after its opening tag.
	 *
	 * Rendered on the server, the honeypot is in the HTML a bot reads, so a
	 * bot that fills every field trips it whether or not it runs JavaScript.
	 * guard.js finds the form by that field and adds the behavioral tracking.
	 * Jetpack's AJAX submission posts every input in the form, so the fields
	 * reach check_form().
	 *
	 * @param mixed $html The form's HTML, as Jetpack built it. A string,
	 *                    unless another plugin's filter returned something else.
	 * @return mixed
	 */
	public static function add_fields( mixed $html ): mixed {
		if ( ! is_string( $html ) || str_contains( $html, 'name="simple_spam_shield_form_loaded"' ) ) {
			return $html;
		}

		$with_fields = preg_replace_callback(
			'/<form\b[^>]*>/i',
			static fn( array $match ): string => $match[0] . Assets::field_markup(),
			$html,
			1
		);

		return is_string( $with_fields ) ? $with_fields : $html;
	}

	/**
	 * Run the guard pipeline on a Jetpack form submission.
	 *
	 * The status is mixed, not bool: Jetpack's Akismet check returns a
	 * WP_Error when Akismet says to discard a submission, and a bool
	 * parameter would fatally reject it if any filter ran ahead of this one
	 * and returned one.
	 *
	 * @param mixed $is_spam   Current spam status: a bool, or a WP_Error.
	 * @param array $form_data Form field values (varies by form config).
	 * @return mixed True if spam, otherwise the status it was given.
	 */
	public static function check_form( mixed $is_spam, array $form_data = [] ): mixed {
		self::$pending = null;

		// If already flagged as spam by another filter, don't override. The
		// plugin gave no verdict, so none is recorded on the response.
		if ( $is_spam ) {
			return $is_spam;
		}

		$data = self::normalize( $form_data );

		$result        = Guard_Runner::run( $data, self::CONTEXT, true );
		self::$pending = Guard_Runner::last_result();

		if ( is_wp_error( $result ) ) {
			return true; // Mark as spam.
		}

		return $is_spam;
	}

	/**
	 * Commit what the guards held back, once Jetpack's own checks have run:
	 * only if none of them marked the submission spam or discarded it
	 * (Akismet's discard is a WP_Error).
	 *
	 * @param mixed $is_spam Jetpack's final verdict.
	 * @return mixed The verdict, unchanged.
	 */
	public static function settle( mixed $is_spam ): mixed {
		// A WP_Error is truthy, so a discard counts as refused.
		if ( $is_spam ) {
			Guard_Runner::discard_deferred();
		} else {
			Guard_Runner::commit_deferred();
		}

		return $is_spam;
	}

	/**
	 * Store the verdict on the response Jetpack has just saved.
	 *
	 * Jetpack skips the spam filter for a test submission from the form
	 * preview, so nothing is pending and nothing is stored.
	 *
	 * @param mixed $post_id The response's post ID.
	 */
	public static function record_verdict( mixed $post_id ): void {
		$pending       = self::$pending;
		self::$pending = null;

		if ( null !== $pending && is_numeric( $post_id ) ) {
			Decisions::record_verdict( (int) $post_id, $pending );
		}
	}

	/**
	 * Count a response moved between the inbox and spam as the owner's
	 * decision on the plugin's verdict.
	 *
	 * Every way Jetpack's Responses screen changes a response's status —
	 * single, bulk, and its own abilities — goes through the REST route for
	 * the response, which updates the post. Jetpack's initial save starts
	 * from "new" and is not a decision; a move to or from the trash is not
	 * one either.
	 *
	 * @param mixed $new_status New status.
	 * @param mixed $old_status Previous status.
	 * @param mixed $post       The post.
	 */
	public static function record_decision( mixed $new_status, mixed $old_status, mixed $post ): void {
		if ( ! $post instanceof \WP_Post || self::POST_TYPE !== $post->post_type ) {
			return;
		}

		if ( 'spam' === $old_status && 'publish' === $new_status ) {
			Decisions::record_decision( (int) $post->ID, self::CONTEXT, Decisions::NOT_SPAM );
		} elseif ( 'publish' === $old_status && 'spam' === $new_status ) {
			Decisions::record_decision( (int) $post->ID, self::CONTEXT, Decisions::SPAM );
		}
	}

	/**
	 * Log no address for a Jetpack form when the site has told Jetpack to
	 * forget visitor addresses, through Jetpack's own filter.
	 *
	 * @param mixed $logged  The address about to be logged.
	 * @param mixed $ip      The visitor's full address.
	 * @param mixed $context Submission context.
	 * @return mixed The address to log.
	 */
	public static function forget_ip( mixed $logged, mixed $ip = '', mixed $context = '' ): mixed {
		if ( self::CONTEXT !== $context ) {
			return $logged;
		}

		/** This filter is documented in Jetpack's contact-form module (jetpack-forms). */
		$forget = apply_filters( 'jetpack_contact_form_forget_ip_address', false, (string) $ip ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Jetpack's hook, read so its setting is honoured here too.

		return $forget ? '' : $logged;
	}

	/**
	 * Normalize Jetpack's Akismet-shaped values for the guard pipeline.
	 *
	 * Jetpack hands the filter prepare_for_akismet()'s array, which carries the
	 * visitor's submission *alongside* site and server metadata: the blog home
	 * URL, the referrer, the entry permalink, REQUEST_URI, and every HTTP_*
	 * header. Only the visitor's own input may be inspected — concatenating
	 * every string value made the link and keyword guards match Jetpack's own
	 * URLs and the user-agent string, which flagged legitimate submissions.
	 *
	 * The visitor's input lives in `comment_content` (which Jetpack sets to
	 * null when empty), `comment_author_url`, and one `contact_form_field_*`
	 * entry per submitted field, so allow-list exactly those.
	 *
	 * @param array $form_data Jetpack's Akismet values array.
	 * @return array Normalized data for the guard pipeline.
	 */
	private static function normalize( array $form_data ): array {
		$content_parts = [];

		foreach ( $form_data as $key => $value ) {
			if ( ! is_string( $value ) || '' === $value ) {
				continue;
			}

			if ( 'comment_content' === $key
				|| 'comment_author_url' === $key
				|| str_starts_with( $key, 'contact_form_field_' ) ) {
				$content_parts[] = $value;
			}
		}

		return [
			'content'                            => implode( ' ', $content_parts ),
			'author'                             => self::string_value( $form_data, 'comment_author' ),
			'email'                              => self::string_value( $form_data, 'comment_author_email' ),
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

	/**
	 * Read a string value from the form data, defaulting to an empty string.
	 *
	 * @param array  $form_data Jetpack's Akismet values array.
	 * @param string $key       Key to read.
	 * @return string
	 */
	private static function string_value( array $form_data, string $key ): string {
		return isset( $form_data[ $key ] ) && is_string( $form_data[ $key ] ) ? $form_data[ $key ] : '';
	}
}
