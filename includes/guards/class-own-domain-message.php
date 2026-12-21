<?php
/**
 * Own Domain Message guard — rejects a message that names the site's own web
 * address. Sales outreach addresses the website ("I just visited
 * example.com"); people writing to the site almost never type its domain.
 *
 * @package Simple_Spam_Shield
 */

declare( strict_types=1 );

namespace Simple_Spam_Shield\Guards;

final class Own_Domain_Message extends Abstract_Guard {

	public function check( array $data, string $context ): \WP_Error|true {
		$content = (string) ( $data['content'] ?? '' );
		$host    = self::site_host();

		if ( '' === $content || '' === $host ) {
			return true;
		}

		// The host, with or without "www.", as a whole word. It must not be
		// preceded by a letter, digit, dot, hyphen or "@", so it is never part
		// of a longer host or of an email address: forms that put the sender's
		// address into the content would otherwise match it. Nor may it be
		// followed by a letter, digit or hyphen, or by a path. A link to a page
		// on the site ("this jar: example.com/shop/honey") is what a customer
		// pastes; outreach names the site itself.
		$pattern = '~(?<![\w.@-])(?:www\.)?' . preg_quote( $host, '~' ) . '(?![\w-])(?!/[^\s/])~i';

		if ( ! preg_match( $pattern, $content ) ) {
			return true;
		}

		return $this->fail( __( 'Submission rejected — the message names this site\'s own web address.', 'onsite-spam-guard' ) );
	}
}
