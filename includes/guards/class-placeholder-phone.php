<?php
/**
 * Placeholder Phone guard — rejects a submission carrying a phone number
 * nobody has: the fictional 555 exchange, one digit throughout, a repeated
 * block of digits, or a run in sequence.
 *
 * North American numbers only, for now: ten digits, optionally after "+1" or
 * "1", in the usual punctuation. A number in any other format is not looked
 * at, so an international number is never flagged by mistake.
 *
 * @package Simple_Spam_Shield
 */

declare( strict_types=1 );

namespace Simple_Spam_Shield\Guards;

final class Placeholder_Phone extends Abstract_Guard {

	/**
	 * A North American number: optional +1 / 1, then 3-3-4 digits with
	 * optional brackets around the area code and spaces, dots or hyphens
	 * between groups. Not touching other digits, so it never picks ten digits
	 * out of a longer number.
	 */
	private const NUMBER = '~(?<![\d+])(?:\+?1[\s.\-]?)?\(?\d{3}\)?[\s.\-]?\d{3}[\s.\-]?\d{4}(?!\d)~';

	public function check( array $data, string $context ): \WP_Error|true {
		// An integration with phone fields passes them as `phone`, so a number
		// never counts toward the content checks. Otherwise look in the content,
		// where a form that screens every field puts its phone field.
		$text = (string) ( $data['phone'] ?? '' );
		if ( '' === trim( $text ) ) {
			$text = (string) ( $data['content'] ?? '' );
		}

		if ( '' === $text || ! preg_match_all( self::NUMBER, $text, $matches, PREG_OFFSET_CAPTURE ) ) {
			return true;
		}

		foreach ( $matches[0] as [ $number, $offset ] ) {
			// Ten digits after another country's code ("+44 207 946 0958") are
			// not a North American number, whatever they look like.
			if ( preg_match( '~\+\d{1,3}[\s.\-]?$~', substr( $text, 0, (int) $offset ) ) ) {
				continue;
			}

			if ( self::is_placeholder( (string) $number ) ) {
				return $this->fail( __( 'Submission rejected — the phone number is a placeholder.', 'onsite-spam-guard' ) );
			}
		}

		return true;
	}

	/**
	 * Whether a matched number is one nobody has.
	 *
	 * @param string $number As written, e.g. "(202) 555-0142".
	 */
	public static function is_placeholder( string $number ): bool {
		$digits = (string) preg_replace( '/\D/', '', $number );

		if ( 11 === strlen( $digits ) && '1' === $digits[0] ) {
			$digits = substr( $digits, 1 );
		}

		if ( 10 !== strlen( $digits ) ) {
			return false;
		}

		// The 555 exchange: 555-0100 to 555-0199 are reserved for fiction, and
		// the rest of it is almost never anyone's own number.
		if ( '555' === substr( $digits, 3, 3 ) ) {
			return true;
		}

		// A repeated block: two digits four times over ("12121212.."), three
		// digits three times ("310310310."), or five digits twice. One digit
		// throughout ("0000000000") is the first of these.
		foreach ( [
			2 => 8,
			3 => 9,
			5 => 10,
		] as $length => $span ) {
			$block = substr( $digits, 0, $length );
			if ( substr( str_repeat( $block, (int) ceil( $span / $length ) ), 0, $span ) === substr( $digits, 0, $span ) ) {
				return true;
			}
		}

		// A run in sequence, either way: 1234567890, 0123456789, 9876543210.
		$up   = true;
		$down = true;
		for ( $i = 1; $i < 10; $i++ ) {
			$step = ( (int) $digits[ $i ] - (int) $digits[ $i - 1 ] + 10 ) % 10;
			$up   = $up && 1 === $step;
			$down = $down && 9 === $step;
		}

		return $up || $down;
	}
}
