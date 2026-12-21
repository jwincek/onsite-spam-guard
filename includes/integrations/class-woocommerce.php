<?php
/**
 * WooCommerce integration — protects product reviews.
 *
 * WooCommerce reviews are WordPress comments on the `product` post type, so
 * the Comments integration checks them on preprocess_comment, as woo_review,
 * under the WooCommerce product reviews setting. This integration makes sure
 * that check runs, and the fields render, when only reviews are protected.
 *
 * @package Simple_Spam_Shield
 */

declare( strict_types=1 );

namespace Simple_Spam_Shield\Integrations;

final class WooCommerce {

	/**
	 * The context reviews are checked, logged and configured in.
	 */
	public const CONTEXT = 'woo_review';

	/**
	 * The post type a review is left on.
	 */
	public const POST_TYPE = 'product';

	/**
	 * Register hooks — only if WooCommerce is active.
	 */
	public static function init(): void {
		if ( ! (bool) get_option( 'simple_spam_shield_protect_woo_reviews', true ) ) {
			return;
		}

		// Wait for WooCommerce to load before hooking.
		add_action( 'woocommerce_init', [ __CLASS__, 'register_hooks' ] );
	}

	/**
	 * Register the review protection hooks.
	 *
	 * Until 1.9.0 a separate check hung on `woocommerce_new_comment`, which
	 * WooCommerce never fires: with comment protection off, reviews got the
	 * fields and no check, and with it on they were checked as comments. The
	 * Comments integration's own callbacks are registered here too, so they
	 * run with comment protection off. WordPress keeps one copy of a
	 * callback registered twice on a hook at one priority, so with both
	 * settings on each runs once.
	 */
	public static function register_hooks(): void {
		add_filter( 'preprocess_comment', [ Comments::class, 'check_comment' ], 0 );
		add_filter( 'pre_comment_approved', [ Comments::class, 'maybe_mark_spam' ], 99, 2 );

		// Render the honeypot and token into the review form. WooCommerce
		// builds it with comment_form(), in the classic template and the
		// Product Review Form block alike, so the comment form's own action
		// reaches both.
		add_action( 'comment_form', [ Comments::class, 'render_fields' ] );
	}
}
