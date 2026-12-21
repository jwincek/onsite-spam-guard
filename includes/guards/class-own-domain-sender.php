<?php
/**
 * Own Domain Sender guard — rejects an anonymous submission from an email
 * address at the site's own domain. Spam uses it so a message looks as if it
 * came from inside the organisation.
 *
 * @package Simple_Spam_Shield
 */

declare( strict_types=1 );

namespace Simple_Spam_Shield\Guards;

final class Own_Domain_Sender extends Abstract_Guard {

	public function check( array $data, string $context ): \WP_Error|true {
		// Staff, and an owner testing their own form while logged in, use
		// these addresses legitimately. An owner testing while logged out is
		// what the allowlist is for.
		if ( is_user_logged_in() ) {
			return true;
		}

		$email = strtolower( trim( (string) ( $data['email'] ?? '' ) ) );
		$at    = strrpos( $email, '@' );
		$host  = self::site_host();

		if ( false === $at || '' === $host ) {
			return true;
		}

		$domain = substr( $email, $at + 1 );
		$domain = str_starts_with( $domain, 'www.' ) ? substr( $domain, 4 ) : $domain;

		if ( $domain !== $host ) {
			return true;
		}

		return $this->fail( __( 'Submission rejected — the sender\'s address is at this site\'s own domain.', 'onsite-spam-guard' ) );
	}
}
