<?php
/**
 * Setting a site up and tearing it down: activation, deactivation, the
 * defaults every site needs, and a deleted subsite's log table.
 *
 * On a network, activation runs for one site only, so nothing here relies
 * on it. Every site sets itself up on its first request instead: its
 * defaults are seeded here, its log table is created by
 * Database_Manager::create_table() and its purge is scheduled by the
 * bootstrap, all on plugins_loaded. That covers subsites that existed when
 * the plugin was network-activated and those created later, without
 * looping over every site of a large network at activation (#2).
 *
 * @package Simple_Spam_Shield
 */

declare( strict_types=1 );

namespace Simple_Spam_Shield\Core;

use Simple_Spam_Shield\Integrations\WooCommerce;

final class Lifecycle {

	/** Option: the plugin version whose defaults this site has been given. */
	public const SEEDED_KEY = 'simple_spam_shield_defaults_seeded';

	/** The daily purge's cron hook. */
	public const PURGE_HOOK = 'simple_spam_shield_purge_logs';

	/**
	 * Per-request setup, from plugins_loaded. Runs before any integration or
	 * guard reads an option, and before the hooks that react to an option
	 * being added are registered, so seeding a default triggers nothing.
	 */
	public static function init(): void {
		self::maybe_seed_defaults();
		add_filter( 'wpmu_drop_tables', [ __CLASS__, 'drop_site_table' ], 10, 2 );
	}

	/**
	 * Activation. Sets up the site it runs on; on a network, every other
	 * site sets itself up on its first request (see the class comment).
	 */
	public static function activate(): void {
		self::seed_defaults();
		Database_Manager::create_table();
		self::schedule_purge();
	}

	/**
	 * Deactivation. Network-wide, every site's purge is unscheduled and its
	 * cached summary dropped, since with the plugin gone from the network no
	 * request will do it later. A large network (wp_is_large_network()) is
	 * spared the loop: a purge left scheduled there finds nothing listening
	 * and does nothing, and uninstall clears it from every site.
	 *
	 * @param mixed $network_wide Whether the plugin is being deactivated
	 *                            network-wide; WordPress passes a bool.
	 */
	public static function deactivate( $network_wide = false ): void {
		if ( ! $network_wide || ! is_multisite() || wp_is_large_network() ) {
			self::tear_down();
			return;
		}

		$site_ids = get_sites(
			[
				'fields' => 'ids',
				'number' => 0,
			]
		);

		foreach ( $site_ids as $site_id ) {
			switch_to_blog( (int) $site_id );
			self::tear_down();
			restore_current_blog();
		}
	}

	/**
	 * Give this site any default it does not have yet, once per plugin
	 * version. Cheap when already done: one autoloaded option compared.
	 */
	public static function maybe_seed_defaults(): void {
		if ( SIMPLE_SPAM_SHIELD_VERSION !== get_option( self::SEEDED_KEY ) ) {
			self::seed_defaults();
		}
	}

	/**
	 * Add each default from config/settings.json the site lacks. A setting
	 * the site already has, even an empty one an owner saved, is left alone.
	 *
	 * Most settings fall back to the same default when missing, but not all:
	 * the blocked keywords fall back to an empty list, so a subsite nobody
	 * had saved settings on ran the keyword check with no keywords.
	 */
	public static function seed_defaults(): void {
		self::migrate( (string) get_option( self::SEEDED_KEY, '' ) );

		$defaults = Config::get( 'settings', 'defaults', [] );

		foreach ( (array) $defaults as $key => $value ) {
			if ( false === get_option( "simple_spam_shield_{$key}" ) ) {
				add_option( "simple_spam_shield_{$key}", $value );
			}
		}

		update_option( self::SEEDED_KEY, SIMPLE_SPAM_SHIELD_VERSION );
	}

	/**
	 * Carry a site's settings forward from the version last set up.
	 *
	 * Before 1.9.0 every WooCommerce review was checked as a comment: under
	 * the comment setting and the comment overrides, whatever the review
	 * setting said. 1.9.0 checks reviews as reviews. So a site that protected
	 * comments keeps the protection its reviews had: the review setting is
	 * turned on, and each comment override the reviews have none of is
	 * copied to them. A review override an owner already set is kept. A site
	 * that didn't protect comments had unchecked reviews, and now gets what
	 * its review setting says.
	 *
	 * Runs before the defaults are added, so a fresh install, which has no
	 * settings yet, is left alone. A version below 1.9.0 or none at all (no
	 * version was recorded before 1.9.0) means the site predates the change.
	 *
	 * @param string $from The version the site was last set up for.
	 */
	private static function migrate( string $from ): void {
		if ( '' !== $from && version_compare( $from, '1.9.0', '>=' ) ) {
			return;
		}

		if ( ! (bool) get_option( 'simple_spam_shield_protect_comments', true ) ) {
			return;
		}

		if ( ! (bool) get_option( 'simple_spam_shield_protect_woo_reviews', true ) ) {
			update_option( 'simple_spam_shield_protect_woo_reviews', true );
		}

		foreach ( array_merge( array_keys( Contexts::THRESHOLDS ), [ 'simple_spam_shield_monitor_mode' ] ) as $option ) {
			$comment = (string) get_option( Contexts::option( $option, 'comment' ), '' );
			$review  = Contexts::option( $option, WooCommerce::CONTEXT );

			if ( '' !== $comment && '' === (string) get_option( $review, '' ) ) {
				update_option( $review, $comment );
			}
		}
	}

	/**
	 * Schedule the daily purge if it is not already.
	 */
	public static function schedule_purge(): void {
		if ( ! wp_next_scheduled( self::PURGE_HOOK ) ) {
			wp_schedule_event( time(), 'daily', self::PURGE_HOOK );
		}
	}

	/**
	 * Add a deleted subsite's log table to the tables WordPress drops with
	 * it. Core drops only the tables it knows about, so without this the
	 * table outlived its site.
	 *
	 * @param mixed $tables  Table names WordPress will drop.
	 * @param mixed $site_id The site being deleted.
	 * @return mixed
	 */
	public static function drop_site_table( $tables, $site_id = 0 ) {
		global $wpdb;

		if ( ! is_array( $tables ) ) {
			return $tables;
		}

		$tables[] = $wpdb->get_blog_prefix( (int) $site_id ) . Database_Manager::TABLE;

		return $tables;
	}

	/**
	 * Undo this site's scheduled work and cached state.
	 */
	private static function tear_down(): void {
		Database_Manager::flush_stats();
		wp_clear_scheduled_hook( self::PURGE_HOOK );
	}
}
