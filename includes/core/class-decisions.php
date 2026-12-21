<?php
/**
 * The site owner's spam / not-spam decisions on what the plugin let through or
 * blocked, counted against the verdict it gave.
 *
 * An integration whose submissions are saved as posts — Jetpack's responses —
 * records the plugin's verdict on each one as it is saved. When the owner
 * later moves one between the inbox and spam, that is a judgement on the
 * verdict: a blocked response moved to the inbox is a false positive, a
 * passed one marked spam is spam that got through. Those are the only
 * false-positive and missed-spam counts the plugin can get without asking.
 *
 * Only the verdict and the decision are stored, as post meta on the saved
 * submission, plus running totals in one option. The submission itself stays
 * where the form plugin keeps it.
 *
 * @package Simple_Spam_Shield
 */

declare( strict_types=1 );

namespace Simple_Spam_Shield\Core;

defined( 'ABSPATH' ) || exit;

final class Decisions {

	/** Post meta: the verdict — blocked, monitored, passed or allowlisted. */
	public const META_VERDICT = '_simple_spam_shield_verdict';

	/** Post meta: comma-separated slugs of the guards that objected. */
	public const META_GUARDS = '_simple_spam_shield_guards';

	/** Post meta: the owner's latest decision, spam or not_spam. */
	public const META_DECISION = '_simple_spam_shield_decision';

	/**
	 * Option: running totals.
	 *
	 * `since` is when the first verdict was recorded. `counts` is keyed
	 * context => verdict => decision, `guards` guard slug => decision; each
	 * holds how many saved submissions currently carry that decision.
	 */
	public const OPTION = 'simple_spam_shield_decisions';

	/** The owner marked it spam. */
	public const SPAM = 'spam';

	/** The owner marked it not spam (moved it to the inbox). */
	public const NOT_SPAM = 'not_spam';

	/**
	 * Verdicts worth recording. "off" is not one: with protection off there
	 * was no verdict to judge.
	 */
	private const VERDICTS = [
		Database_Manager::OUTCOME_BLOCKED,
		Database_Manager::OUTCOME_MONITORED,
		Guard_Runner::RESULT_PASSED,
		Guard_Runner::RESULT_ALLOWLISTED,
	];

	/**
	 * Context => post type its submissions are saved as.
	 *
	 * @var array<string, string>
	 */
	private static array $post_types = [];

	/**
	 * Declare that a context's submissions are saved as posts of a type, so
	 * the monitored-form review can count decisions on them.
	 */
	public static function track( string $context, string $post_type ): void {
		self::$post_types[ $context ] = $post_type;
	}

	/**
	 * Store the plugin's verdict on a saved submission.
	 *
	 * @param int                  $post_id The saved submission.
	 * @param array<string, mixed> $result  From Guard_Runner::last_result():
	 *                                      outcome, and the guards that objected.
	 * @return bool Whether a verdict was stored.
	 */
	public static function record_verdict( int $post_id, array $result ): bool {
		$outcome = (string) ( $result['outcome'] ?? '' );

		if ( $post_id <= 0 || ! in_array( $outcome, self::VERDICTS, true ) ) {
			return false;
		}

		// Checks in log-only mode are counted with the rest: the owner's
		// decision on a submission one of them flagged is exactly the evidence
		// needed before switching it on.
		$guards = array_values(
			array_unique(
				array_filter(
					array_map(
						'sanitize_key',
						array_merge( (array) ( $result['guards'] ?? [] ), (array) ( $result['log_only'] ?? [] ) )
					)
				)
			)
		);

		update_post_meta( $post_id, self::META_VERDICT, $outcome );
		if ( $guards ) {
			update_post_meta( $post_id, self::META_GUARDS, implode( ',', $guards ) );
		}

		$totals = self::totals();
		if ( null === $totals['since'] ) {
			$totals['since'] = time();
			self::save( $totals );
		}

		return true;
	}

	/**
	 * Count the owner's decision on a saved submission.
	 *
	 * The latest decision is the one counted: changing one's mind moves the
	 * submission from one count to the other, and repeating a decision counts
	 * nothing. A submission saved without a verdict — before this was added,
	 * or with protection off — is ignored.
	 *
	 * @param int    $post_id  The saved submission.
	 * @param string $context  Its context, e.g. jetpack_form.
	 * @param string $decision self::SPAM or self::NOT_SPAM.
	 * @return bool Whether the counts changed.
	 */
	public static function record_decision( int $post_id, string $context, string $decision ): bool {
		if ( $post_id <= 0 || ! in_array( $decision, [ self::SPAM, self::NOT_SPAM ], true ) ) {
			return false;
		}

		$verdict = (string) get_post_meta( $post_id, self::META_VERDICT, true );
		if ( ! in_array( $verdict, self::VERDICTS, true ) ) {
			return false;
		}

		$previous = (string) get_post_meta( $post_id, self::META_DECISION, true );
		if ( $previous === $decision ) {
			return false;
		}

		$guards = array_filter( explode( ',', (string) get_post_meta( $post_id, self::META_GUARDS, true ) ) );
		$totals = self::totals();

		if ( in_array( $previous, [ self::SPAM, self::NOT_SPAM ], true ) ) {
			self::bump( $totals['counts'][ $context ][ $verdict ][ $previous ], -1 );
			foreach ( $guards as $guard ) {
				self::bump( $totals['guards'][ $guard ][ $previous ], -1 );
			}
		}

		self::bump( $totals['counts'][ $context ][ $verdict ][ $decision ], 1 );
		foreach ( $guards as $guard ) {
			self::bump( $totals['guards'][ $guard ][ $decision ], 1 );
		}

		if ( null === $totals['since'] ) {
			$totals['since'] = time();
		}

		update_post_meta( $post_id, self::META_DECISION, $decision );
		self::save( $totals );

		return true;
	}

	/**
	 * The running totals, normalised.
	 *
	 * Counts come from the database, so their shape is checked where read.
	 *
	 * @return array{since: ?int, counts: array<string, mixed>, guards: array<string, mixed>}
	 */
	public static function totals(): array {
		$stored = get_option( self::OPTION, [] );
		$stored = is_array( $stored ) ? $stored : [];

		return [
			'since'  => isset( $stored['since'] ) && is_numeric( $stored['since'] ) && (int) $stored['since'] > 0 ? (int) $stored['since'] : null,
			'counts' => isset( $stored['counts'] ) && is_array( $stored['counts'] ) ? $stored['counts'] : [],
			'guards' => isset( $stored['guards'] ) && is_array( $stored['guards'] ) ? $stored['guards'] : [],
		];
	}

	/**
	 * Decisions summed over every context: verdict => decision => count.
	 *
	 * @return array<string, array<string, int>>
	 */
	public static function by_verdict(): array {
		$sums = [];

		foreach ( self::totals()['counts'] as $verdicts ) {
			if ( ! is_array( $verdicts ) ) {
				continue;
			}
			foreach ( $verdicts as $verdict => $decisions ) {
				if ( ! is_array( $decisions ) ) {
					continue;
				}
				foreach ( $decisions as $decision => $count ) {
					$sums[ (string) $verdict ][ (string) $decision ] = ( $sums[ (string) $verdict ][ (string) $decision ] ?? 0 ) + max( 0, (int) $count );
				}
			}
		}

		return $sums;
	}

	/**
	 * One context's decisions as a sentence for the Spam Logs screen, e.g.
	 * "2 responses it blocked you marked not spam, 5 responses it let through
	 * you marked spam". Plain text; empty when there are none.
	 */
	public static function describe( string $context ): string {
		$counts = self::totals()['counts'][ $context ] ?? [];
		$counts = is_array( $counts ) ? $counts : [];
		$parts  = [];

		$n = static function ( string $verdict, string $decision ) use ( $counts ): int {
			return max( 0, (int) ( $counts[ $verdict ][ $decision ] ?? 0 ) );
		};

		// Overruled verdicts first: they are the ones worth acting on.
		$count = $n( Database_Manager::OUTCOME_BLOCKED, self::NOT_SPAM );
		if ( $count > 0 ) {
			/* translators: %s: number of saved responses. */
			$parts[] = sprintf( _n( '%s response it blocked you marked not spam', '%s responses it blocked you marked not spam', $count, 'onsite-spam-guard' ), number_format_i18n( $count ) );
		}
		$count = $n( Guard_Runner::RESULT_PASSED, self::SPAM );
		if ( $count > 0 ) {
			/* translators: %s: number of saved responses. */
			$parts[] = sprintf( _n( '%s response it let through you marked spam', '%s responses it let through you marked spam', $count, 'onsite-spam-guard' ), number_format_i18n( $count ) );
		}
		$count = $n( Database_Manager::OUTCOME_MONITORED, self::SPAM );
		if ( $count > 0 ) {
			/* translators: %s: number of saved responses. */
			$parts[] = sprintf( _n( '%s response it would have blocked you marked spam', '%s responses it would have blocked you marked spam', $count, 'onsite-spam-guard' ), number_format_i18n( $count ) );
		}
		$count = $n( Database_Manager::OUTCOME_MONITORED, self::NOT_SPAM );
		if ( $count > 0 ) {
			/* translators: %s: number of saved responses. */
			$parts[] = sprintf( _n( '%s response it would have blocked you marked not spam', '%s responses it would have blocked you marked not spam', $count, 'onsite-spam-guard' ), number_format_i18n( $count ) );
		}
		$count = $n( Guard_Runner::RESULT_ALLOWLISTED, self::SPAM );
		if ( $count > 0 ) {
			/* translators: %s: number of saved responses. */
			$parts[] = sprintf( _n( '%s response from an allowlisted sender you marked spam', '%s responses from allowlisted senders you marked spam', $count, 'onsite-spam-guard' ), number_format_i18n( $count ) );
		}
		$count = $n( Database_Manager::OUTCOME_BLOCKED, self::SPAM );
		if ( $count > 0 ) {
			/* translators: %s: number of saved responses. */
			$parts[] = sprintf( _n( '%s response it blocked you marked spam', '%s responses it blocked you marked spam', $count, 'onsite-spam-guard' ), number_format_i18n( $count ) );
		}
		$count = $n( Guard_Runner::RESULT_PASSED, self::NOT_SPAM );
		if ( $count > 0 ) {
			/* translators: %s: number of saved responses. */
			$parts[] = sprintf( _n( '%s response it let through you marked not spam', '%s responses it let through you marked not spam', $count, 'onsite-spam-guard' ), number_format_i18n( $count ) );
		}
		$count = $n( Guard_Runner::RESULT_ALLOWLISTED, self::NOT_SPAM );
		if ( $count > 0 ) {
			/* translators: %s: number of saved responses. */
			$parts[] = sprintf( _n( '%s response from an allowlisted sender you marked not spam', '%s responses from allowlisted senders you marked not spam', $count, 'onsite-spam-guard' ), number_format_i18n( $count ) );
		}

		// Joined as Monitor_Review::describe() joins its list.
		return implode( ', ', $parts );
	}

	/**
	 * Decisions on the submissions monitor mode let through in one spell of
	 * monitoring, for the monitored-form review.
	 *
	 * @param string   $context The monitored form.
	 * @param int|null $since   When this spell began; null counts every one.
	 * @return array{responses: int, spam: int, not_spam: int}|null Null for a
	 *         context whose submissions are not saved as posts.
	 */
	public static function monitored( string $context, ?int $since ): ?array {
		$post_type = self::$post_types[ $context ] ?? null;
		if ( null === $post_type ) {
			return null;
		}

		$count = static function ( array $meta ) use ( $post_type, $since ): int {
			$args = [
				'post_type'              => $post_type,
				// Decisions only ever move a submission between these two.
				'post_status'            => [ 'publish', 'spam' ],
				'fields'                 => 'ids',
				'posts_per_page'         => 1,
				'no_found_rows'          => false,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				// Runs only on the Per-form tab, for a form being monitored, and
				// fetches no posts: found_posts is the count.
				'meta_query'             => array_merge( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					[
						'relation' => 'AND',
						[
							'key'   => self::META_VERDICT,
							'value' => Database_Manager::OUTCOME_MONITORED,
						],
					],
					$meta
				),
			];

			if ( null !== $since ) {
				$args['date_query'] = [
					[
						'column'    => 'post_date_gmt',
						'after'     => gmdate( 'Y-m-d H:i:s', $since ),
						'inclusive' => true,
					],
				];
			}

			$query = new \WP_Query( $args );

			return (int) $query->found_posts;
		};

		return [
			'responses' => $count( [] ),
			'spam'      => $count( [
				[
					'key'   => self::META_DECISION,
					'value' => self::SPAM,
				],
			] ),
			'not_spam'  => $count( [
				[
					'key'   => self::META_DECISION,
					'value' => self::NOT_SPAM,
				],
			] ),
		];
	}

	/**
	 * Add to a count, never taking it below zero.
	 *
	 * @param mixed $count The count, by reference; created when missing.
	 * @param int   $by    How much to add.
	 */
	private static function bump( mixed &$count, int $by ): void {
		$count = max( 0, (int) $count + $by );
	}

	/**
	 * Store the totals. Read only in wp-admin, so not autoloaded.
	 *
	 * @param array $totals From totals().
	 */
	private static function save( array $totals ): void {
		update_option( self::OPTION, $totals, false );
	}
}
