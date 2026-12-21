<?php
/**
 * Name URL guard — rejects a submission whose name field holds a link or
 * markup. No person's name contains one, so this is precise enough to block
 * by default.
 *
 * @package Simple_Spam_Shield
 */

declare( strict_types=1 );

namespace Simple_Spam_Shield\Guards;

final class Name_Url extends Abstract_Guard {

	public function check( array $data, string $context ): \WP_Error|true {
		$name = (string) ( $data['author'] ?? '' );

		if ( '' === $name ) {
			return true;
		}

		// A scheme, a bare www. host, an anchor tag or BBCode's [url].
		if ( ! preg_match( '~https?://|\bwww\.|<\s*a[\s>]|\[url\b~i', $name ) ) {
			return true;
		}

		return $this->fail( __( 'Submission rejected — the name contains a link.', 'onsite-spam-guard' ) );
	}
}
