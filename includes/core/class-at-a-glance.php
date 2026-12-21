<?php
/**
 * A line in the dashboard's At a Glance box: submissions blocked as spam
 * this week.
 *
 * Gives the plugin a visible presence on the dashboard without a widget of
 * its own, which would be more than one number warrants (#60). It reads the
 * same cached 7-day summary as the settings page, so it costs no query on
 * most dashboard loads.
 *
 * @package Simple_Spam_Shield
 */

declare( strict_types=1 );

namespace Simple_Spam_Shield\Core;

final class At_A_Glance {

	/**
	 * Register the At a Glance item. Called from Admin::init().
	 */
	public static function init(): void {
		add_filter( 'dashboard_glance_items', [ __CLASS__, 'items' ] );
	}

	/**
	 * Add the week's count, and a second line when monitor mode let anything
	 * through. Both are short enough to stay on one line in the box's narrow
	 * columns, as core's own items do.
	 *
	 * Only real blocks count as blocked, so the headline never claims
	 * protection the site did not apply. Submissions monitor mode let
	 * through get their own line, so someone who looks only at the
	 * dashboard still sees that a form is being monitored. Entries only
	 * checks on trial objected to are left to the Guards tab.
	 *
	 * Shown to users who can open the Spam Logs, which it links to, and only
	 * while blocked submissions are logged: with logging off the count would
	 * be a confident zero.
	 *
	 * @param mixed $items The At a Glance items so far; another plugin may
	 *                     have returned something other than an array.
	 * @return mixed
	 */
	public static function items( $items ) {
		if ( ! is_array( $items ) || ! current_user_can( 'manage_options' ) || ! get_option( 'simple_spam_shield_log_blocked', true ) ) {
			return $items;
		}

		$stats = Database_Manager::get_stats();
		$logs  = 'admin.php?page=onsite-spam-guard-spam-logs&filter_outcome=';

		$blocked = (int) $stats['week_total'];
		$items[] = sprintf(
			'<a href="%1$s" class="onsite-spam-guard-glance">%2$s</a>',
			esc_url( admin_url( $logs . Database_Manager::OUTCOME_BLOCKED ) ),
			esc_html(
				sprintf(
					/* translators: %s: number of spam submissions blocked in the last 7 days. */
					_n( '%s blocked as spam this week', '%s blocked as spam this week', $blocked, 'onsite-spam-guard' ),
					number_format_i18n( $blocked )
				)
			)
		);

		$monitored = (int) $stats['week_monitored'];
		if ( $monitored > 0 ) {
			$items[] = sprintf(
				'<a href="%1$s" class="onsite-spam-guard-glance-monitored">%2$s</a>',
				esc_url( admin_url( $logs . Database_Manager::OUTCOME_MONITORED ) ),
				esc_html(
					sprintf(
						/* translators: %s: number of submissions monitor mode let through in the last 7 days that would otherwise have been blocked. */
						_n( '%s let through by monitor mode', '%s let through by monitor mode', $monitored, 'onsite-spam-guard' ),
						number_format_i18n( $monitored )
					)
				)
			);
		}

		return $items;
	}
}
