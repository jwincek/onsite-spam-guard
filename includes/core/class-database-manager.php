<?php
/**
 * Database Manager — custom table for spam log storage.
 *
 * Ported from Comment & Form Guard's My_Spam_Plugin_Database_Manager.
 * Uses a proper custom database table with dbDelta instead of the
 * wp_options array, supporting pagination, sorting, and bulk actions.
 *
 * @package Simple_Spam_Shield
 */

declare( strict_types=1 );

namespace Simple_Spam_Shield\Core;

final class Database_Manager {

	private const DB_VERSION     = '1.3';
	private const DB_VERSION_KEY = 'simple_spam_shield_db_version';

	/** A submission that was refused. */
	public const OUTCOME_BLOCKED = 'blocked';

	/** A submission that would have been refused, but was let through under monitor mode. */
	public const OUTCOME_MONITORED = 'monitored';

	/** A submission let through that only guards in log-only mode objected to. */
	public const OUTCOME_LOG_ONLY = 'log_only';

	/** Every outcome a log row can record. */
	public const OUTCOMES   = [ self::OUTCOME_BLOCKED, self::OUTCOME_MONITORED, self::OUTCOME_LOG_ONLY ];
	private const STATS_KEY = 'simple_spam_shield_stats';

	/** Option: the most entries the log keeps (0 = no limit). */
	public const MAX_ENTRIES_KEY = 'simple_spam_shield_log_max_entries';

	/** The limit when the option has never been saved. */
	public const DEFAULT_MAX_ENTRIES = 50000;

	/** Option: when the newest entry the limit removed was logged (Unix time). */
	public const CAPPED_THROUGH_KEY = 'simple_spam_shield_log_capped_through';

	/** The log table's name after the site's table prefix. */
	public const TABLE = 'simple_spam_shield_spam_logs';

	/** On average, one insert in this many also enforces the limit. */
	private const TRIM_EVERY = 100;

	/**
	 * Get the full table name with prefix.
	 */
	public static function table_name(): string {
		global $wpdb;
		return $wpdb->prefix . self::TABLE;
	}

	/**
	 * Create or update the spam logs table.
	 * Called on plugin activation and on every request from plugins_loaded, so
	 * a schema change is applied before anything is logged, however the
	 * plugin was updated.
	 */
	public static function create_table(): void {
		// Skip if the table is already at the current version.
		if ( get_option( self::DB_VERSION_KEY ) === self::DB_VERSION ) {
			return;
		}

		global $wpdb;

		$table_name      = self::table_name();
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table_name} (
			id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			blocked_at datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
			guard varchar(50) NOT NULL,
			guards_matched varchar(255) NOT NULL DEFAULT '',
			outcome varchar(20) NOT NULL DEFAULT 'blocked',
			context varchar(50) NOT NULL,
			reason text NOT NULL,
			content longtext NOT NULL,
			ip_address varchar(100) NOT NULL,
			user_agent varchar(255) NOT NULL,
			PRIMARY KEY  (id),
			KEY blocked_at (blocked_at),
			KEY guard (guard),
			KEY context (context),
			KEY outcome (outcome)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );

		update_option( self::DB_VERSION_KEY, self::DB_VERSION );
	}

	/**
	 * Insert a spam log entry.
	 *
	 * @param array $entry Log entry data.
	 * @return int|false Insert ID on success, false on failure.
	 */
	public static function insert( array $entry ): int|false {
		global $wpdb;

		$data = [
			'blocked_at'     => current_time( 'mysql', true ),
			'guard'          => sanitize_text_field( $entry['guard'] ?? '' ),
			'guards_matched' => sanitize_text_field( $entry['guards_matched'] ?? '' ),
			// Whether the submission was actually refused, would have been under
			// monitor mode, or was objected to only by a check in log-only mode.
			// Existing rows default to 'blocked', which is what every row
			// written before 1.6.0 was.
			'outcome'        => in_array( $entry['outcome'] ?? '', self::OUTCOMES, true ) ? $entry['outcome'] : self::OUTCOME_BLOCKED,
			'context'        => sanitize_text_field( $entry['context'] ?? '' ),
			'reason'         => sanitize_textarea_field( $entry['reason'] ?? '' ),
			'content'        => wp_kses_post( mb_substr( $entry['content'] ?? '', 0, 500 ) ),
			'ip_address'     => sanitize_text_field( $entry['ip_address'] ?? '' ),
			'user_agent'     => sanitize_text_field( mb_substr( $entry['user_agent'] ?? '', 0, 255 ) ),
		];

		$inserted = $wpdb->insert( self::table_name(), $data, array_fill( 0, count( $data ), '%s' ) );

		if ( ! $inserted ) {
			return false;
		}

		$id = (int) $wpdb->insert_id;

		// A flood must not outrun the daily purge, so inserts enforce the
		// limit too: on average one in TRIM_EVERY, chosen at random rather
		// than by ID, since a database replicating with an auto-increment
		// step above 1 may never hand out an ID divisible by TRIM_EVERY.
		if ( 1 === wp_rand( 1, self::TRIM_EVERY ) ) {
			self::trim_to_cap();
		}

		return $id;
	}

	/**
	 * The most entries the log keeps; 0 for no limit.
	 */
	public static function max_entries(): int {
		$max = (int) get_option( self::MAX_ENTRIES_KEY, self::DEFAULT_MAX_ENTRIES );

		/**
		 * Filters the most entries the spam log keeps.
		 *
		 * The newest entries are kept. Return 0 for no limit.
		 *
		 * @since 1.8.0
		 *
		 * @param int $max The limit from the Logging tab (default 50,000).
		 */
		/** @var mixed $filtered Whatever the filter returned; it is another plugin's code. */
		$filtered = apply_filters( 'simple_spam_shield_log_max_entries', $max );

		return max( 0, is_numeric( $filtered ) ? (int) $filtered : $max );
	}

	/**
	 * Delete the oldest entries beyond the limit.
	 *
	 * Remembers when the newest removed entry was logged, so the summaries
	 * can say their counts start there rather than undercount silently.
	 *
	 * @return int Number of entries deleted.
	 */
	public static function trim_to_cap(): int {
		$max = self::max_entries();
		if ( 0 === $max ) {
			return 0;
		}

		global $wpdb;
		$table = self::table_name();

		// The newest entry past the limit. IDs grow with time, so everything
		// at or below it is older than the entries kept.
		$cutoff = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, blocked_at FROM {$table} ORDER BY id DESC LIMIT 1 OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL
				$max
			)
		);

		if ( ! $cutoff ) {
			return 0;
		}

		$deleted = (int) $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$table} WHERE id <= %d", // phpcs:ignore WordPress.DB.PreparedSQL
				(int) $cutoff->id
			)
		);

		// blocked_at is stored in UTC (current_time( 'mysql', true )).
		$time = strtotime( (string) $cutoff->blocked_at . ' UTC' );
		if ( false !== $time && $time > (int) get_option( self::CAPPED_THROUGH_KEY, 0 ) ) {
			update_option( self::CAPPED_THROUGH_KEY, $time, false );
		}

		self::flush_stats();

		return $deleted;
	}

	/**
	 * Build the optional WHERE clause and bound parameters for a filtered
	 * log query. Only the guard and context columns can be filtered, both
	 * via prepared %s placeholders.
	 *
	 * @param array $filters Associative filters: 'guard' and/or 'context'.
	 * @return array{0:string,1:array} [ where-clause, bound params ].
	 */
	public static function build_filter( array $filters ): array {
		$clauses = [];
		$params  = [];

		if ( ! empty( $filters['guard'] ) ) {
			$clauses[] = 'guard = %s';
			$params[]  = (string) $filters['guard'];
		}
		if ( ! empty( $filters['context'] ) ) {
			$clauses[] = 'context = %s';
			$params[]  = (string) $filters['context'];
		}
		if ( ! empty( $filters['outcome'] ) && in_array( $filters['outcome'], self::OUTCOMES, true ) ) {
			$clauses[] = 'outcome = %s';
			$params[]  = (string) $filters['outcome'];
		}

		$where = $clauses ? ' WHERE ' . implode( ' AND ', $clauses ) : '';

		return [ $where, $params ];
	}

	/**
	 * Get spam log entries with pagination and optional filtering.
	 *
	 * @param int    $per_page Items per page.
	 * @param int    $offset   Offset for pagination.
	 * @param string $orderby  Column to sort by.
	 * @param string $order    ASC or DESC.
	 * @param array  $filters  Optional guard/context filters.
	 * @return \stdClass[] Row objects.
	 */
	public static function get_logs( int $per_page = 20, int $offset = 0, string $orderby = 'blocked_at', string $order = 'DESC', array $filters = [] ): array {
		global $wpdb;

		$table = self::table_name();

		// Whitelist sortable columns to prevent SQL injection.
		$allowed_orderby = [ 'blocked_at', 'guard', 'context', 'ip_address' ];
		if ( ! in_array( $orderby, $allowed_orderby, true ) ) {
			$orderby = 'blocked_at';
		}
		$order = strtoupper( $order ) === 'ASC' ? 'ASC' : 'DESC';

		[ $where, $params ] = self::build_filter( $filters );
		$params[]           = $per_page;
		$params[]           = $offset;

		// Table/ORDER BY are interpolated from whitelisted values; the %s/%d
		// placeholders live in the prepared $where fragment and the variadic
		// $params spread, which the static sniffs cannot follow.
		// phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table}{$where} ORDER BY {$orderby} {$order} LIMIT %d OFFSET %d",
				...$params
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter
	}

	/**
	 * One log entry, or null if there is none with that ID.
	 *
	 * @param int $id Log entry ID.
	 * @return array<string, string>|null
	 */
	public static function get_entry( int $id ): ?array {
		global $wpdb;
		$table = self::table_name();

		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), // phpcs:ignore WordPress.DB.PreparedSQL
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Get the total count of log entries, optionally filtered.
	 *
	 * @param array $filters Optional guard/context filters.
	 * @return int
	 */
	public static function get_count( array $filters = [] ): int {
		global $wpdb;

		$table              = self::table_name();
		[ $where, $params ] = self::build_filter( $filters );

		if ( empty( $params ) ) {
			return (int) $wpdb->get_var( "SELECT COUNT(id) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL
		}

		// The %s placeholders live in the prepared $where fragment from
		// build_filter(); the table name is the plugin's own.
		// phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(id) FROM {$table}{$where}",
				...$params
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter
	}

	/**
	 * Get the distinct values present in a filterable column.
	 *
	 * @param string $column One of 'guard' or 'context'.
	 * @return string[]
	 */
	public static function distinct_values( string $column ): array {
		if ( ! in_array( $column, [ 'guard', 'context' ], true ) ) {
			return [];
		}

		global $wpdb;
		$table = self::table_name();

		// $column is whitelisted above; identifiers cannot be placeholders.
		return $wpdb->get_col( "SELECT DISTINCT {$column} FROM {$table} ORDER BY {$column} ASC" ); // phpcs:ignore WordPress.DB.PreparedSQL, PluginCheck.Security.DirectDB.UnescapedDBParameter
	}

	/**
	 * Get cached blocked-submission stats for the last 7 days.
	 *
	 * The counts cover the whole week unless entries inside it were removed,
	 * by the size limit or by a retention window shorter than a week. Then
	 * `complete_since` is when the complete counts begin, and `partial` says
	 * why: 'cap' or 'retention'. Otherwise they are 0 and ''.
	 *
	 * @return array{week_total:int,week_monitored:int,week_log_only:int,top_guard:string,top_count:int,complete_since:int,partial:string}
	 */
	public static function get_stats(): array {
		$cached = get_transient( self::STATS_KEY );
		if ( is_array( $cached ) && isset( $cached['partial'], $cached['week_log_only'] ) ) {
			return $cached;
		}

		global $wpdb;
		$table = self::table_name();

		$from    = time() - WEEK_IN_SECONDS;
		$partial = '';

		$capped = (int) get_option( self::CAPPED_THROUGH_KEY, 0 );
		if ( $capped > $from ) {
			$from    = $capped;
			$partial = 'cap';
		}

		$days = (int) get_option( 'simple_spam_shield_log_retention_days', 30 );
		if ( $days > 0 && time() - $days * DAY_IN_SECONDS > $from ) {
			$from    = time() - $days * DAY_IN_SECONDS;
			$partial = 'retention';
		}

		$since = gmdate( 'Y-m-d H:i:s', $from );

		// Only real blocks count as blocked. A submission let through under
		// monitor mode is reported separately, so the headline figure never
		// claims protection the site did not actually apply.
		$week_total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(id) FROM {$table} WHERE blocked_at >= %s AND outcome = %s", // phpcs:ignore WordPress.DB.PreparedSQL
				$since,
				self::OUTCOME_BLOCKED
			)
		);

		$week_monitored = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(id) FROM {$table} WHERE blocked_at >= %s AND outcome = %s", // phpcs:ignore WordPress.DB.PreparedSQL
				$since,
				self::OUTCOME_MONITORED
			)
		);

		$week_log_only = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(id) FROM {$table} WHERE blocked_at >= %s AND outcome = %s", // phpcs:ignore WordPress.DB.PreparedSQL
				$since,
				self::OUTCOME_LOG_ONLY
			)
		);

		$top = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT guard, COUNT(id) AS hits FROM {$table} WHERE blocked_at >= %s AND outcome = %s GROUP BY guard ORDER BY hits DESC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL
				$since,
				self::OUTCOME_BLOCKED
			)
		);

		$stats = [
			'week_total'     => $week_total,
			'week_monitored' => $week_monitored,
			'week_log_only'  => $week_log_only,
			'top_guard'      => $top->guard ?? '',
			'top_count'      => isset( $top->hits ) ? (int) $top->hits : 0,
			'complete_since' => '' === $partial ? 0 : $from,
			'partial'        => $partial,
		];

		set_transient( self::STATS_KEY, $stats, 15 * MINUTE_IN_SECONDS );

		return $stats;
	}

	/**
	 * Count one form's monitored submissions by the guard whose objection was
	 * reported — what enforcing that form would have caught.
	 *
	 * @param string   $context Form context.
	 * @param int|null $since   Only rows logged at or after this Unix time;
	 *                          null for every row still in the log.
	 * @return array<string, int> Guard slug => count, highest first.
	 */
	public static function monitored_by_guard( string $context, ?int $since = null ): array {
		global $wpdb;

		$table  = self::table_name();
		$where  = 'context = %s AND outcome = %s';
		$params = [ $context, self::OUTCOME_MONITORED ];

		if ( null !== $since ) {
			$where   .= ' AND blocked_at >= %s';
			$params[] = gmdate( 'Y-m-d H:i:s', $since );
		}

		// $table is the plugin's own prefixed table and $where is built from
		// literals above; every value is a placeholder.
		// phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT guard, COUNT(id) AS hits FROM {$table} WHERE {$where} GROUP BY guard ORDER BY hits DESC, guard ASC",
				...$params
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter

		$counts = [];
		foreach ( (array) $rows as $row ) {
			$counts[ (string) $row->guard ] = (int) $row->hits;
		}

		return $counts;
	}

	/**
	 * Hook the clean-up of addresses already in the log to the setting.
	 */
	public static function init(): void {
		// add_option_{name} when the setting is first saved, update_option_
		// {name} when it changes. Both fire after the value is stored.
		add_action( 'add_option_' . Request::LOG_IP_OPTION, [ __CLASS__, 'apply_ip_setting' ] );
		add_action( 'update_option_' . Request::LOG_IP_OPTION, [ __CLASS__, 'apply_ip_setting' ] );
	}

	/**
	 * Bring the addresses already in the log down to the current setting.
	 *
	 * Choosing to keep less applies to what was kept before, not only to new
	 * entries; otherwise full addresses would stay for the whole retention
	 * period after the owner chose not to keep them. Going back to full keeps
	 * nothing more: what was cleared is gone.
	 */
	public static function apply_ip_setting(): void {
		self::reduce_ips( Request::log_ip_mode() );
	}

	/**
	 * Reduce every address in the log to what a setting keeps.
	 *
	 * Shortening is done in PHP with WordPress's own function, so the stored
	 * result matches what new entries get, then written back in batches of
	 * CASE updates: a full log of different addresses takes a hundred
	 * queries, not fifty thousand.
	 *
	 * @param string $mode One of the Request::LOG_IP_* values.
	 * @return int Rows changed.
	 */
	public static function reduce_ips( string $mode ): int {
		global $wpdb;

		$table = self::table_name();

		if ( Request::LOG_IP_NONE === $mode ) {
			return (int) $wpdb->query( "UPDATE {$table} SET ip_address = '' WHERE ip_address <> ''" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table; no input.
		}

		if ( Request::LOG_IP_SHORTENED !== $mode ) {
			return 0;
		}

		$changes = [];
		foreach ( (array) $wpdb->get_col( "SELECT DISTINCT ip_address FROM {$table} WHERE ip_address <> ''" ) as $ip ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table; no input.
			$short = Request::reduce( (string) $ip, $mode );
			if ( $short !== $ip ) {
				$changes[ (string) $ip ] = $short;
			}
		}

		$changed = 0;
		foreach ( array_chunk( $changes, 500, true ) as $batch ) {
			$cases  = implode( ' ', array_fill( 0, count( $batch ), 'WHEN %s THEN %s' ) );
			$in     = implode( ',', array_fill( 0, count( $batch ), '%s' ) );
			$params = [];
			foreach ( $batch as $from => $to ) {
				$params[] = $from;
				$params[] = $to;
			}

			// $table is the plugin's own prefixed table; $cases and $in are
			// placeholder lists built above, and every value is a placeholder.
			// phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$changed += (int) $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$table} SET ip_address = CASE ip_address {$cases} END WHERE ip_address IN ({$in})",
					...array_merge( $params, array_keys( $batch ) )
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter
		}

		return $changed;
	}

	/**
	 * Count, for each guard in log-only mode, the submissions still in the log
	 * that only checks in log-only mode objected to — what switching the
	 * guard on would newly have blocked.
	 *
	 * Rows are grouped by their list of matched guards in SQL, which yields a
	 * handful of combinations however long the log is, then split here.
	 *
	 * @return array<string, int> Guard slug => count.
	 */
	public static function log_only_by_guard(): array {
		global $wpdb;

		$table = self::table_name();

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT guards_matched, COUNT(id) AS hits FROM {$table} WHERE outcome = %s GROUP BY guards_matched", // phpcs:ignore WordPress.DB.PreparedSQL
				self::OUTCOME_LOG_ONLY
			)
		);

		$counts = [];
		foreach ( (array) $rows as $row ) {
			foreach ( array_filter( explode( ',', (string) $row->guards_matched ) ) as $slug ) {
				$counts[ $slug ] = ( $counts[ $slug ] ?? 0 ) + (int) $row->hits;
			}
		}

		return $counts;
	}

	/**
	 * Invalidate the cached stats (after a manual clear or purge).
	 */
	public static function flush_stats(): void {
		delete_transient( self::STATS_KEY );
	}

	/**
	 * Delete a single log entry by ID.
	 */
	public static function delete( int $id ): bool {
		global $wpdb;
		return (bool) $wpdb->delete( self::table_name(), [ 'id' => $id ], [ '%d' ] );
	}

	/**
	 * Delete multiple log entries by ID.
	 *
	 * @param int[] $ids Array of log IDs.
	 * @return int Number of rows deleted.
	 */
	public static function delete_many( array $ids ): int {
		global $wpdb;

		$ids = array_map( 'absint', $ids );
		$ids = array_filter( $ids );

		if ( empty( $ids ) ) {
			return 0;
		}

		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$table        = self::table_name();

		$deleted = (int) $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$table} WHERE id IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Table name and %d placeholders are built from a known-safe count of integer IDs.
				...$ids
			)
		);

		self::flush_stats();

		return $deleted;
	}

	/**
	 * Delete log entries older than a given number of days.
	 *
	 * Rows are stored with GMT timestamps (see insert()), so the cutoff is
	 * computed in GMT to match. A value of 0 (or less) disables pruning.
	 *
	 * @param int $days Retention window in days.
	 * @return int Number of rows deleted.
	 */
	public static function purge_older_than( int $days ): int {
		if ( $days <= 0 ) {
			return 0;
		}

		global $wpdb;

		$table  = self::table_name();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( $days * DAY_IN_SECONDS ) );

		$deleted = (int) $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$table} WHERE blocked_at < %s", // phpcs:ignore WordPress.DB.PreparedSQL
				$cutoff
			)
		);

		self::flush_stats();

		return $deleted;
	}

	/**
	 * Delete all log entries.
	 */
	public static function delete_all(): bool {
		global $wpdb;
		$result = false !== $wpdb->query( 'TRUNCATE TABLE ' . self::table_name() ); // phpcs:ignore WordPress.DB.PreparedSQL
		// An empty log is complete again.
		delete_option( self::CAPPED_THROUGH_KEY );
		self::flush_stats();
		return $result;
	}
}
