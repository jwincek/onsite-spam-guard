<?php
/**
 * Onsite Spam Guard — Uninstall Script.
 *
 * Runs when the plugin is deleted (not just deactivated). Removes all plugin
 * data — the custom table, options, transients, and scheduled task — for every
 * site on a multisite network, or the single site otherwise.
 *
 * @package Simple_Spam_Shield
 */

// Exit if WP_UNINSTALL_PLUGIN is not defined.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Remove all Onsite Spam Guard data for the current site.
 */
function simple_spam_shield_uninstall_site(): void {
	global $wpdb;

	// Respect the opt-out: leave all data in place unless deletion is enabled
	// (default on, matching the plugin's documented clean-uninstall behavior).
	if ( ! (bool) get_option( 'simple_spam_shield_delete_data_on_uninstall', true ) ) {
		return;
	}

	// 1. Drop the custom spam logs database table.
	$table = $wpdb->prefix . 'simple_spam_shield_spam_logs';
	$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table identifier cannot be a prepared placeholder; value is the plugin's own prefixed table name.

	// 2. Delete all plugin options.
	$options = [
		'simple_spam_shield_enabled',
		'simple_spam_shield_monitor_mode',
		'simple_spam_shield_monitor_since',
		'simple_spam_shield_hard_block',
		'simple_spam_shield_protect_comments',
		'simple_spam_shield_protect_woo_reviews',
		'simple_spam_shield_protect_jetpack_forms',
		'simple_spam_shield_protect_job_manager',
		'simple_spam_shield_protect_cf7',
		'simple_spam_shield_protect_wpforms',
		'simple_spam_shield_protect_fluent_forms',
		'simple_spam_shield_protect_bp_messages',
		'simple_spam_shield_protect_registration',
		'simple_spam_shield_honeypot_enabled',
		'simple_spam_shield_time_gate_enabled',
		'simple_spam_shield_time_gate_seconds',
		'simple_spam_shield_nonce_enabled',
		'simple_spam_shield_link_limit_enabled',
		'simple_spam_shield_link_limit_max',
		'simple_spam_shield_keyword_block_enabled',
		'simple_spam_shield_blocked_keywords',
		'simple_spam_shield_use_wp_disallowed_keys',
		'simple_spam_shield_duplicate_enabled',
		'simple_spam_shield_duplicate_window_seconds',
		'simple_spam_shield_rate_limit_enabled',
		'simple_spam_shield_rate_limit_max',
		'simple_spam_shield_rate_limit_window_seconds',
		'simple_spam_shield_behavioral_enabled',
		'simple_spam_shield_behavioral_threshold',
		'simple_spam_shield_name_url_enabled',
		'simple_spam_shield_own_domain_sender_enabled',
		'simple_spam_shield_placeholder_phone_enabled',
		'simple_spam_shield_own_domain_message_enabled',
		'simple_spam_shield_log_blocked',
		'simple_spam_shield_log_retention_days',
		'simple_spam_shield_log_max_entries',
		'simple_spam_shield_log_capped_through',
		'simple_spam_shield_log_ip',
		'simple_spam_shield_delete_data_on_uninstall',
		'simple_spam_shield_allowlist',
		'simple_spam_shield_trust_proxy',
		'simple_spam_shield_token_secret',
		'simple_spam_shield_db_version',
		'simple_spam_shield_defaults_seeded',
		'simple_spam_shield_decisions',
	];

	foreach ( $options as $option ) {
		delete_option( $option );
	}

	// 3. Delete per-context threshold overrides. These cannot be listed
	// individually: there is one per setting per context, and contexts are
	// registered by other plugins at runtime, so the set is not knowable here.
	// Matching the `<option>__<context>` suffix covers every one.
	//
	// Underscores are escaped because `_` is a single-character wildcard in
	// SQL LIKE, so an unescaped pattern matches more loosely than it looks.
	$wpdb->query(
		"DELETE FROM {$wpdb->options}
		  WHERE option_name LIKE 'simple\_spam\_shield\_%\_\_%'"
	); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

	// Every guard's "Log only" setting, built-in or registered by another
	// plugin: one per guard, so likewise matched by suffix.
	$wpdb->query(
		"DELETE FROM {$wpdb->options}
		  WHERE option_name LIKE 'simple\_spam\_shield\_%\_log\_only'"
	); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

	// 4. Clean up every transient the plugin creates. Matching on the shared
	// prefix covers duplicate detection, rate limiting, and anything added
	// later, rather than naming each family and forgetting one — the
	// rate-limit transients added in 1.2.0 were missed by the old pattern.
	//
	// Underscores are escaped: `_` is a single-character wildcard in SQL LIKE,
	// so an unescaped pattern matches more loosely than it appears to.
	$wpdb->query(
		"DELETE FROM {$wpdb->options}
		  WHERE option_name LIKE '\\_transient\\_simple\\_spam\\_shield\\_%'
		     OR option_name LIKE '\\_transient\\_timeout\\_simple\\_spam\\_shield\\_%'"
	); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

	// 5. Delete the stats transient.
	delete_transient( 'simple_spam_shield_stats' );

	// 6. Clear the scheduled retention-purge cron event.
	wp_clear_scheduled_hook( 'simple_spam_shield_purge_logs' );

	// 7. Delete the verdict and decision stored on saved form responses
	// (Decisions::META_*). The responses themselves belong to the form plugin
	// and stay.
	foreach ( [ '_simple_spam_shield_verdict', '_simple_spam_shield_guards', '_simple_spam_shield_decision' ] as $meta_key ) {
		delete_post_meta_by_key( $meta_key );
	}
}

// Run for every site on a network, or just the current site otherwise.
if ( is_multisite() ) {
	$simple_spam_shield_site_ids = get_sites( [
		'fields' => 'ids',
		'number' => 0,
	] );

	foreach ( $simple_spam_shield_site_ids as $simple_spam_shield_site_id ) {
		switch_to_blog( (int) $simple_spam_shield_site_id );
		simple_spam_shield_uninstall_site();
		restore_current_blog();
	}
} else {
	simple_spam_shield_uninstall_site();
}
