<?php
/**
 * WPForms integration.
 *
 * WPForms Lite has its own honeypot, a minimum time to submit and, with AJAX
 * submission on, a refusal of direct POSTs. What it lacks are checks on what
 * a submission says and who sends it: its keyword filter is paid, and its
 * other content-aware options are external services. This integration adds
 * the plugin's checks to every WPForms form.
 *
 * - **Fields:** rendered on the server inside the form, on
 *   `wpforms_display_submit_before`. The AJAX submit posts the whole form, so
 *   they arrive as top-level `$_POST` keys. They must stay outside
 *   `wpforms[fields]`: WPForms treats any key there that isn't a form field
 *   as its own honeypot, filled in.
 * - **The check:** on `wpforms_process_before`, which gets the raw entry and
 *   the form. An error added to the processor there is read straight after
 *   (`wpforms_process_initial_errors`) and stops the submission before
 *   WPForms' legacy honeypot, its token, CAPTCHA verification and Akismet, so
 *   a refused submission costs none of them.
 * - **The commit:** WPForms' own checks run after this one, so what the
 *   guards record about an accepted submission is held until
 *   `wpforms_process_complete`, which fires only for a submission WPForms
 *   accepted and didn't mark as spam.
 *
 * Field types, not labels, decide what each value is: `name`, `email`,
 * `phone`, `url`, and `text`, `textarea` and `richtext` as content.
 *
 * @package Simple_Spam_Shield
 * @since   1.9.0
 */

declare( strict_types=1 );

namespace Simple_Spam_Shield\Integrations;

use Simple_Spam_Shield\Core\Assets;
use Simple_Spam_Shield\Core\Guard_Runner;
use Simple_Spam_Shield\Guards\Honeypot;
use Simple_Spam_Shield\Guards\Link_Limit;

final class WPForms {

	/**
	 * Submission context, also the slug of its per-form settings section.
	 */
	public const CONTEXT = 'wpforms';

	/**
	 * The class WPForms puts on every rendered form.
	 */
	private const FORM_SELECTOR = '.wpforms-form';

	/**
	 * Field types whose values are screened as the message.
	 */
	private const CONTENT_TYPES = [ 'text', 'textarea', 'richtext' ];

	/**
	 * Register hooks — only when WPForms is active.
	 */
	public static function init(): void {
		if ( ! defined( 'WPFORMS_VERSION' ) ) {
			return;
		}

		// Registered whatever the toggle says, so thresholds tuned on the
		// Per-form tab are not orphaned by switching protection off.
		add_filter( 'simple_spam_shield_contexts', [ __CLASS__, 'register_context' ] );

		if ( ! (bool) get_option( 'simple_spam_shield_protect_wpforms', true ) ) {
			return;
		}

		add_action( 'wpforms_display_submit_before', [ __CLASS__, 'render_fields' ] );
		add_action( 'wpforms_process_before', [ __CLASS__, 'check' ], 10, 2 );
		add_action( 'wpforms_process_complete', [ __CLASS__, 'settle' ] );
		add_filter( 'simple_spam_shield_form_selectors', [ __CLASS__, 'add_selector' ] );
	}

	/**
	 * Print the protection fields inside the form, before its submit button.
	 */
	public static function render_fields(): void {
		echo Assets::field_markup(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts in Assets::field_markup().
	}

	/**
	 * Check a submission and, if the guards refuse it, add a form error.
	 *
	 * @param mixed $entry     The submitted values, `$_POST['wpforms']` unslashed.
	 * @param mixed $form_data The form's settings and fields.
	 */
	public static function check( $entry, $form_data ): void {
		if ( ! is_array( $entry ) || ! is_array( $form_data ) ) {
			return;
		}

		// Found first: without WPForms' processor a refusal can't be enforced,
		// and the log would record a block for a submission WPForms then saves.
		$process = self::processor();
		$form_id = (int) ( $form_data['id'] ?? $entry['id'] ?? 0 );

		if ( null === $process || $form_id <= 0 ) {
			return;
		}

		$result = Guard_Runner::run( self::submission_data( $entry, $form_data ), self::CONTEXT, true );

		if ( ! is_wp_error( $result ) ) {
			return;
		}

		$errors = is_array( $process->errors ) ? $process->errors : [];

		$errors[ $form_id ]['header'] = $result->get_error_message();
		$process->errors              = $errors;
	}

	/**
	 * Commit what the guards held back, now that WPForms has accepted the
	 * submission. A submission WPForms refused never gets here, and its hold
	 * lapses with the request.
	 */
	public static function settle(): void {
		Guard_Runner::commit_deferred();
	}

	/**
	 * Map a WPForms entry onto the shape the guards read.
	 *
	 * @param array $entry     The submitted values.
	 * @param array $form_data The form's settings and fields.
	 * @return array
	 */
	public static function submission_data( array $entry, array $form_data ): array {
		$values  = is_array( $entry['fields'] ?? null ) ? $entry['fields'] : [];
		$author  = '';
		$email   = '';
		$phones  = [];
		$content = [];

		foreach ( (array) ( $form_data['fields'] ?? [] ) as $id => $field ) {
			if ( ! is_array( $field ) || ! array_key_exists( $id, $values ) ) {
				continue;
			}

			$type  = (string) ( $field['type'] ?? '' );
			$value = $values[ $id ];

			switch ( $type ) {
				case 'name':
					// A simple name is a string; the other formats send first,
					// middle and last.
					$author = '' !== $author ? $author : self::join( $value, ' ' );
					break;

				case 'email':
					// With confirmation on, the address comes as primary and
					// secondary.
					$email = '' !== $email ? $email : self::join( is_array( $value ) ? ( $value['primary'] ?? '' ) : $value, ' ' );
					break;

				case 'phone':
					// Not content — a number carries no links or keywords — but
					// the placeholder-phone check reads it.
					$phones[] = self::join( $value, ' ' );
					break;

				case 'url':
					// A website field holds a URL by design; counting it would
					// push a genuine enquiry over the link limit.
					break;

				default:
					if ( ! in_array( $type, self::CONTENT_TYPES, true ) ) {
						break;
					}

					$text = self::join( $value, "\n" );

					// A single-line field holding only a web address is a
					// website field built from a text field, as with a `url`
					// field above.
					if ( 'text' !== $type || ! Link_Limit::is_bare_url( $text ) ) {
						$content[] = $text;
					}
			}
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Anti-spam check on a public submission; WPForms verifies its own nonce for logged-in users. Values are sanitized on read.
		return [
			'content'                            => trim( implode( "\n\n", self::filled( $content ) ) ),
			'author'                             => $author,
			'email'                              => $email,
			'phone'                              => trim( implode( "\n", self::filled( $phones ) ) ),
			'simple_spam_shield_website_url'     => Honeypot::value_from_request( $_POST ),
			'simple_spam_shield_form_loaded'     => sanitize_text_field( wp_unslash( $_POST['simple_spam_shield_form_loaded'] ?? '' ) ),
			'simple_spam_shield_behavioral_data' => sanitize_textarea_field( wp_unslash( $_POST['simple_spam_shield_behavioral_data'] ?? '' ) ),
		];
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	/**
	 * Register the context so the Per-form tab offers its thresholds.
	 *
	 * @param array $contexts Registered contexts.
	 * @return array
	 */
	public static function register_context( array $contexts ): array {
		$contexts[ self::CONTEXT ] = [
			'label' => __( 'WPForms forms', 'onsite-spam-guard' ),
		];

		return $contexts;
	}

	/**
	 * Let guard.js find WPForms forms too, as a fallback to the rendered
	 * fields.
	 *
	 * @param array $selectors Form selectors.
	 * @return array
	 */
	public static function add_selector( array $selectors ): array {
		$selectors[] = self::FORM_SELECTOR;

		return $selectors;
	}

	/**
	 * A submitted value as text: a string as it is, an array of parts joined.
	 *
	 * @param mixed  $value     A field's value.
	 * @param string $separator Between the parts of an array.
	 */
	private static function join( $value, string $separator ): string {
		if ( is_array( $value ) ) {
			return implode( $separator, self::filled( array_map( static fn( $part ): string => is_scalar( $part ) ? trim( (string) $part ) : '', $value ) ) );
		}

		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/**
	 * WPForms' form processor, whose form-level error stops a submission. Null
	 * when this copy of WPForms doesn't offer one in the shape used here.
	 *
	 * @return object|null
	 */
	private static function processor(): ?object {
		$wpforms = function_exists( 'wpforms' ) ? wpforms() : null;

		if ( ! is_object( $wpforms ) || ! method_exists( $wpforms, 'obj' ) ) {
			return null;
		}

		$process = $wpforms->obj( 'process' );

		return is_object( $process ) && property_exists( $process, 'errors' ) ? $process : null;
	}

	/**
	 * The non-empty strings of a list, in order. Not array_filter()'s default
	 * test, which would also drop a value of "0".
	 *
	 * @param string[] $parts Strings, some possibly empty.
	 * @return string[]
	 */
	private static function filled( array $parts ): array {
		return array_filter( $parts, static fn( string $part ): bool => '' !== $part );
	}
}
