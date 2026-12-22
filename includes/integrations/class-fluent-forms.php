<?php
/**
 * Fluent Forms integration.
 *
 * Fluent Forms limits how often one address can submit, and offers a honeypot
 * and a token that proves the form was loaded, both off until a site turns
 * them on. Its content-aware options are outside services (CAPTCHAs, Akismet,
 * CleanTalk). This integration adds the plugin's checks to every Fluent Forms
 * form.
 *
 * - **Fields:** rendered on `fluentform/form_element_start`, inside the form,
 *   where Fluent Forms renders its own honeypot and token. The form is posted
 *   as one URL-encoded `data` value, so they arrive inside it, not as
 *   top-level `$_POST` keys; and Fluent Forms drops every key that isn't a
 *   form field from the data it hands to hooks, so they are read from the
 *   request.
 * - **The check:** on `fluentform/before_form_validation`, before Fluent
 *   Forms' rate limit, CAPTCHA verification, field validation, Akismet and
 *   CleanTalk. A refusal is thrown as Fluent Forms' own validation exception,
 *   with the form-level `restricted` key its own refusals use, so Fluent
 *   Forms answers it, shows it below the submit button, and none of those
 *   run.
 * - **The commit:** Fluent Forms' own checks run after this one, so what the
 *   guards record about an accepted submission is held. On
 *   `fluentform/before_insert_submission`, after its honeypot and token
 *   checks, it is committed, or discarded if Akismet or CleanTalk marked the
 *   submission as spam.
 *
 * Field types, not names, decide what each value is: a form's field names are
 * the author's to choose.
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

final class Fluent_Forms {

	/**
	 * Submission context, also the slug of its per-form settings section.
	 */
	public const CONTEXT = 'fluent_forms';

	/**
	 * The class Fluent Forms puts on every rendered form.
	 */
	private const FORM_SELECTOR = 'form.frm-fluent-form';

	/**
	 * Fluent Forms' validation exception, which its submission handlers catch
	 * and answer.
	 */
	private const EXCEPTION = '\FluentForm\Framework\Validator\ValidationException';

	/**
	 * Element types whose values are screened as the message. Never a
	 * password field.
	 */
	private const CONTENT_TYPES = [ 'input_text', 'textarea', 'rich_text_input' ];

	/**
	 * Register hooks — only when Fluent Forms is active.
	 */
	public static function init(): void {
		if ( ! defined( 'FLUENTFORM_VERSION' ) ) {
			return;
		}

		// Registered whatever the toggle says, so thresholds tuned on the
		// Per-form tab are not orphaned by switching protection off.
		add_filter( 'simple_spam_shield_contexts', [ __CLASS__, 'register_context' ] );

		if ( ! (bool) get_option( 'simple_spam_shield_protect_fluent_forms', true ) ) {
			return;
		}

		add_action( 'fluentform/form_element_start', [ __CLASS__, 'render_fields' ] );
		add_action( 'fluentform/before_form_validation', [ __CLASS__, 'check' ], 10, 2 );
		add_action( 'fluentform/before_insert_submission', [ __CLASS__, 'settle' ], PHP_INT_MAX );
		add_filter( 'simple_spam_shield_form_selectors', [ __CLASS__, 'add_selector' ] );
	}

	/**
	 * Print the protection fields inside the form.
	 */
	public static function render_fields(): void {
		echo Assets::field_markup(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts in Assets::field_markup().
	}

	/**
	 * Check a submission and, if the guards refuse it, stop it with Fluent
	 * Forms' own form-level error.
	 *
	 * @param mixed $fields    The form's inputs, keyed by name.
	 * @param mixed $form_data The submitted values of those inputs.
	 * @throws \Exception Fluent Forms' validation exception, on a refusal.
	 */
	public static function check( $fields, $form_data ): void {
		if ( ! is_array( $fields ) || ! is_array( $form_data ) ) {
			return;
		}

		$result = Guard_Runner::run( self::submission_data( $fields, $form_data, self::raw_data() ), self::CONTEXT, true );

		if ( is_wp_error( $result ) ) {
			self::refuse( $result->get_error_message() );
		}
	}

	/**
	 * Commit what the guards held back once Fluent Forms has run its own
	 * checks, or drop it if Akismet or CleanTalk marked the submission as
	 * spam. A submission Fluent Forms refused never gets here, and its hold
	 * lapses with the request.
	 *
	 * @param mixed $insert_data The entry about to be saved.
	 */
	public static function settle( $insert_data ): void {
		if ( is_array( $insert_data ) && 'spam' === ( $insert_data['status'] ?? '' ) ) {
			Guard_Runner::discard_deferred();
			return;
		}

		Guard_Runner::commit_deferred();
	}

	/**
	 * Map a Fluent Forms submission onto the shape the guards read.
	 *
	 * @param array $fields    The form's inputs, keyed by name.
	 * @param array $form_data The submitted values of those inputs.
	 * @param array $raw       The whole submitted form, the plugin's fields included.
	 * @return array
	 */
	public static function submission_data( array $fields, array $form_data, array $raw ): array {
		$author  = '';
		$email   = '';
		$phones  = [];
		$content = [];

		foreach ( $fields as $name => $field ) {
			// The parts of a name field are listed as inputs of their own
			// (`names[first_name]`); the value is under the parent.
			if ( ! is_array( $field ) || str_contains( (string) $name, '[' ) || ! array_key_exists( $name, $form_data ) ) {
				continue;
			}

			$type  = (string) ( $field['element'] ?? '' );
			$value = $form_data[ $name ];

			switch ( $type ) {
				case 'input_name':
					$author = '' !== $author ? $author : self::join( $value, ' ' );
					break;

				case 'input_email':
					$email = '' !== $email ? $email : self::join( $value, ' ' );
					break;

				case 'phone':
					// Not content — a number carries no links or keywords — but
					// the placeholder-phone check reads it.
					$phones[] = self::join( $value, ' ' );
					break;

				default:
					// Website, choice, number, date, address, hidden and
					// password fields are left out: the sender didn't write
					// them as a message, and a website field holds a URL by
					// design.
					if ( ! in_array( $type, self::CONTENT_TYPES, true ) ) {
						break;
					}

					$text = self::join( $value, "\n" );

					// So does a single-line field holding only a web address:
					// a website field built from a text field.
					if ( 'input_text' !== $type || ! Link_Limit::is_bare_url( $text ) ) {
						$content[] = $text;
					}
			}
		}

		return [
			'content'                            => trim( implode( "\n\n", self::filled( $content ) ) ),
			'author'                             => $author,
			'email'                              => $email,
			'phone'                              => trim( implode( "\n", self::filled( $phones ) ) ),
			'simple_spam_shield_website_url'     => Honeypot::value_from_request( $raw ),
			'simple_spam_shield_form_loaded'     => sanitize_text_field( self::text( $raw, 'simple_spam_shield_form_loaded' ) ),
			'simple_spam_shield_behavioral_data' => sanitize_textarea_field( self::text( $raw, 'simple_spam_shield_behavioral_data' ) ),
		];
	}

	/**
	 * Register the context so the Per-form tab offers its thresholds.
	 *
	 * @param array $contexts Registered contexts.
	 * @return array
	 */
	public static function register_context( array $contexts ): array {
		$contexts[ self::CONTEXT ] = [
			'label' => __( 'Fluent Forms forms', 'onsite-spam-guard' ),
		];

		return $contexts;
	}

	/**
	 * Let guard.js find Fluent Forms forms too, as a fallback to the rendered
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
	 * The submitted form as Fluent Forms parses it: one URL-encoded `data`
	 * value. Empty for a submission that didn't come through its form script,
	 * where the token guards then skip, as for any form without the fields.
	 *
	 * @return array
	 */
	private static function raw_data(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Anti-spam check on a public submission; Fluent Forms verifies its own nonce where it is enabled.
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- A URL-encoded string, parsed below; sanitizing it whole would strip its encoding. Each value is sanitized when read.
		$data = isset( $_POST['data'] ) && is_string( $_POST['data'] ) ? wp_unslash( $_POST['data'] ) : '';
		// phpcs:enable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( '' === $data ) {
			return [];
		}

		parse_str( $data, $raw );

		return $raw;
	}

	/**
	 * Stop the submission with Fluent Forms' own form-level error.
	 *
	 * @param string $message Why it was refused.
	 * @throws \Exception Fluent Forms' validation exception.
	 */
	private static function refuse( string $message ): void {
		// Fluent Forms' script inserts the message as HTML.
		$answer = [ 'errors' => [ 'restricted' => [ esc_html( $message ) ] ] ];
		$class  = self::EXCEPTION;

		if ( class_exists( $class ) ) {
			$exception = new $class( '', 422, null, $answer );
			throw $exception;
		}

		// Fluent Forms' own honeypot answers this way.
		wp_send_json( $answer, 422 );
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
	 * One submitted value as a string, or empty if it is missing or not text.
	 *
	 * @param array  $raw The submitted form.
	 * @param string $key The value's name.
	 */
	private static function text( array $raw, string $key ): string {
		return is_scalar( $raw[ $key ] ?? null ) ? (string) $raw[ $key ] : '';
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
