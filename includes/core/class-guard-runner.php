<?php
/**
 * Guard Runner — executes the spam-check pipeline.
 *
 * Guards are thin, testable operations with clear inputs and outputs. Each
 * is a class implementing Guard_Interface. The runner loads them from
 * config, sorts by weight, and runs them in order. (Not to be confused with
 * the WordPress Abilities API, which Integrations\Abilities_API uses to
 * expose the log.)
 *
 * @package Simple_Spam_Shield
 */

declare( strict_types=1 );

namespace Simple_Spam_Shield\Core;

use Simple_Spam_Shield\Guards\Guard_Interface;

final class Guard_Runner {

	/** @var Guard_Interface[] */
	private static array $guards = [];

	/** Outcome of a run() that let the submission through: no guard objected. */
	public const RESULT_PASSED = 'passed';

	/** Outcome of a run() that let the submission through: the sender is allowlisted. */
	public const RESULT_ALLOWLISTED = 'allowlisted';

	/** Outcome of a run() that let the submission through: protection is off. */
	public const RESULT_OFF = 'off';

	/**
	 * What the most recent run() decided, for integrations that record it
	 * against the submission, such as a Jetpack response.
	 *
	 * @var array{outcome: string, guards: list<string>, log_only: list<string>, context: string}|null
	 */
	private static ?array $last_result = null;

	/**
	 * Commit held back by a run with $defer_commit, until the integration
	 * knows whether its host plugin accepted the submission.
	 *
	 * @var array{guards: Guard_Interface[], data: array, context: string}|null
	 */
	private static ?array $deferred = null;

	/**
	 * Slug => whether the guard starts in log-only mode, from each
	 * definition's `log_only_by_default`. Filled by init().
	 *
	 * @var array<string, bool>
	 */
	private static array $log_only_defaults = [];

	/**
	 * Initialize: register all guards defined in config/guards.json.
	 */
	public static function init(): void {
		self::$guards            = []; // Idempotent: re-initializing replaces, never appends.
		self::$log_only_defaults = [];

		foreach ( self::definitions() as $slug => $def ) {
			$class = $def['class'] ?? null;

			if ( ! is_string( $class ) || ! class_exists( $class ) ) {
				continue;
			}

			// A guard that does not implement the contract would fail at the
			// first submission; skip it now and say why, rather than fataling
			// on someone's comment form.
			if ( ! is_subclass_of( $class, Guard_Interface::class ) ) {
				_doing_it_wrong(
					__METHOD__,
					sprintf(
						/* translators: 1: guard slug, 2: class name, 3: interface name. */
						esc_html__( 'Guard "%1$s" was skipped: %2$s does not implement %3$s.', 'onsite-spam-guard' ),
						esc_html( (string) $slug ),
						esc_html( $class ),
						'Guard_Interface'
					),
					'1.3.0'
				);
				continue;
			}

			self::$guards[]                            = new $class( (string) $slug, $def );
			self::$log_only_defaults[ (string) $slug ] = ! empty( $def['log_only_by_default'] );
		}

		// Sort by weight descending (highest priority first).
		usort( self::$guards, fn( Guard_Interface $a, Guard_Interface $b ) => $b->get_weight() <=> $a->get_weight() );
	}

	/**
	 * The guards in force this request, highest weight first.
	 *
	 * @return list<Guard_Interface>
	 */
	public static function guards(): array {
		return self::$guards;
	}

	/**
	 * The guard definitions, after filtering.
	 *
	 * Built-in guards come from config/guards.json; each entry is given the
	 * class that implements it. Other plugins can register their own guard, or
	 * adjust or remove a built-in one, through the
	 * `simple_spam_shield_guards` filter.
	 *
	 * This is the single source of truth for both the pipeline and the
	 * settings screen, so a registered guard automatically gets its own on/off
	 * toggle on the Guards tab without any extra work.
	 *
	 * @return array<string, array<string, mixed>> Slug => definition.
	 */
	public static function definitions(): array {
		$builtin_classes = [
			'honeypot'           => \Simple_Spam_Shield\Guards\Honeypot::class,
			'time_gate'          => \Simple_Spam_Shield\Guards\Time_Gate::class,
			'nonce'              => \Simple_Spam_Shield\Guards\Nonce::class,
			'link_limit'         => \Simple_Spam_Shield\Guards\Link_Limit::class,
			'keyword_block'      => \Simple_Spam_Shield\Guards\Keyword_Block::class,
			'duplicate'          => \Simple_Spam_Shield\Guards\Duplicate::class,
			'rate_limit'         => \Simple_Spam_Shield\Guards\Rate_Limit::class,
			'behavioral'         => \Simple_Spam_Shield\Guards\Behavioral::class,
			'name_url'           => \Simple_Spam_Shield\Guards\Name_Url::class,
			'own_domain_sender'  => \Simple_Spam_Shield\Guards\Own_Domain_Sender::class,
			'placeholder_phone'  => \Simple_Spam_Shield\Guards\Placeholder_Phone::class,
			'own_domain_message' => \Simple_Spam_Shield\Guards\Own_Domain_Message::class,
		];

		$definitions = [];

		foreach ( Config::get( 'guards', 'guards', [] ) as $slug => $def ) {
			if ( ! isset( $builtin_classes[ $slug ] ) ) {
				continue;
			}

			$def['class']         = $builtin_classes[ $slug ];
			$definitions[ $slug ] = $def;
		}

		/**
		 * Filter the guards that make up the spam-check pipeline.
		 *
		 * Each entry is keyed by slug and understands:
		 *
		 *   class              Fully-qualified class implementing Guard_Interface.
		 *   label              Shown on the Guards settings tab.
		 *   description        Optional longer explanation.
		 *   weight             Higher runs first; the highest-weight failure
		 *                      decides the outcome and the visitor's message.
		 *   enabled_by_default Whether the toggle starts on.
		 *   log_only_by_default
		 *                      Whether the guard starts in log-only mode: its
		 *                      objections are logged but block nothing, so a
		 *                      site can trial it first. Since 1.8.0.
		 *
		 * Any other keys are handed to the guard's constructor as its config.
		 *
		 * Hook this before `plugins_loaded` priority 10 — registering it when
		 * your plugin file loads is the usual way.
		 *
		 * A registered guard is evaluated even after another guard has blocked,
		 * so the log can record every guard that matched. `check()` must
		 * therefore return the same verdict whatever the outcome. State
		 * describing an *accepted* submission belongs in `commit()`, which the
		 * runner calls only once no guard has objected.
		 *
		 * @since 1.3.0
		 *
		 * @param array<string, array<string, mixed>> $definitions Slug => definition.
		 */
		/** @var mixed $filtered */
		$filtered = apply_filters( 'simple_spam_shield_guards', $definitions );

		// A filter belonging to another plugin can return anything. Falling back
		// to an empty list would silently disable every guard and leave the site
		// unprotected, so fall back to the built-in definitions instead.
		return is_array( $filtered ) ? $filtered : $definitions;
	}

	/**
	 * Run all enabled guards against a submission.
	 *
	 * An integration that checks ahead of its host plugin's own spam checks
	 * passes $defer_commit: the submission is accepted here, but the host may
	 * still refuse it, and a guard must not record a submission something
	 * else rejected. The commit is then held until the integration calls
	 * commit_deferred() or discard_deferred().
	 *
	 * @param array  $data         Submission data (comment fields, form fields, etc.).
	 * @param string $context      One of 'comment', 'woo_review', 'jetpack_form'.
	 * @param bool   $defer_commit Hold the commit of an accepted submission.
	 * @return \WP_Error|true  True if all guards pass, WP_Error on first failure.
	 */
	public static function run( array $data, string $context, bool $defer_commit = false ): \WP_Error|true {
		self::$last_result = null;
		self::$deferred    = null;

		if ( ! (bool) get_option( 'simple_spam_shield_enabled', true ) ) {
			self::remember( self::RESULT_OFF, [], $context );
			return true;
		}

		// Allowlist bypass — ported from Comment & Form Guard.
		// Check IPs and emails against the allowlist before running any guards.
		if ( self::is_allowlisted( $data ) ) {
			self::remember( self::RESULT_ALLOWLISTED, [], $context );
			return true;
		}

		$verdict = null;
		$matched = [];
		$enabled = [];
		$trial   = null;
		$on_try  = [];

		foreach ( self::$guards as $guard ) {
			if ( ! $guard->is_enabled() ) {
				continue;
			}

			// Every enabled guard is evaluated even once one has blocked, so the
			// log can record each guard that matched rather than only the first.
			// The verdict is still decided by the highest-weight failure, so
			// nothing evaluated later changes what the visitor sees.
			$enabled[] = $guard;

			$result = $guard->check( $data, $context );

			if ( ! is_wp_error( $result ) ) {
				continue;
			}

			// A guard in log-only mode is on trial: its objection is recorded,
			// but it neither blocks nor counts towards the verdict.
			if ( self::is_log_only( $guard->get_slug() ) ) {
				$on_try[] = $guard->get_slug();
				$trial  ??= $result;
				continue;
			}

			$matched[] = $guard->get_slug();

			// The highest-weight failure decides the outcome and the message.
			if ( null === $verdict ) {
				$verdict = $result;
			}
		}

		// Nothing objected: tell the guards the submission was accepted, so the
		// ones holding state record it. Doing this only now is the whole point —
		// a guard must not record a submission that some later guard rejects.
		if ( null === $verdict ) {
			// Only checks on trial objected. Log what they would have caught,
			// so the site owner can judge them before switching them on. A
			// submission that a working guard also objected to is not logged
			// this way: enforcing the trial check would change nothing for it.
			if ( null !== $trial ) {
				self::log_block( $on_try[0], $context, $trial->get_error_message(), $data, $on_try, Database_Manager::OUTCOME_LOG_ONLY );
			}

			self::commit( $enabled, $data, $context, $defer_commit );

			self::remember( self::RESULT_PASSED, [], $context, $on_try );
			return true;
		}

		// Monitor mode: record what would have happened, then let it through.
		if ( self::is_monitoring( $context ) ) {
			self::log_block( $matched[0], $context, $verdict->get_error_message(), $data, $matched, Database_Manager::OUTCOME_MONITORED );

			// The submission is accepted, so state-holding guards record it
			// exactly as they would a clean one. `simple_spam_shield_blocked`
			// deliberately does not fire: it promises a block, and a listener
			// acting on it — banning an address, say — would otherwise act on
			// traffic that was let through.
			self::commit( $enabled, $data, $context, $defer_commit );

			self::remember( Database_Manager::OUTCOME_MONITORED, $matched, $context, $on_try );
			return true;
		}

		self::log_block( $matched[0], $context, $verdict->get_error_message(), $data, $matched );
		self::remember( Database_Manager::OUTCOME_BLOCKED, $matched, $context, $on_try );

		/**
		 * Fires when a submission has been blocked.
		 *
		 * Runs after the block is logged and just before the error is returned
		 * to whichever integration is handling the submission. Use it to
		 * notify, count, or feed a dashboard without polling the log table.
		 *
		 * Thanks to the pipeline evaluating every guard, $matched lists all of
		 * them, not just the one that decided the outcome — $guard is always
		 * $matched[0].
		 *
		 * $data carries the submitted content, author name and email, so treat
		 * it as personal data: do not send it anywhere the site owner has not
		 * agreed to.
		 *
		 * @since 1.3.0
		 *
		 * @param string   $guard   Slug of the guard that decided the block.
		 * @param string   $context Form context, e.g. 'comment' or a custom label.
		 * @param string[] $matched Every guard that matched, in weight order.
		 * @param array    $data    Normalized submission data.
		 */
		do_action( 'simple_spam_shield_blocked', $matched[0], $context, $matched, $data );

		return $verdict;
	}

	/**
	 * Commit a submission held back by run() with $defer_commit, now that the
	 * host plugin has accepted it. Does nothing if no commit is held.
	 */
	public static function commit_deferred(): void {
		$deferred       = self::$deferred;
		self::$deferred = null;

		if ( null !== $deferred ) {
			self::commit( $deferred['guards'], $deferred['data'], $deferred['context'], false );
		}
	}

	/**
	 * Drop a held commit: the host plugin refused the submission after this
	 * plugin accepted it, so no guard should record it.
	 */
	public static function discard_deferred(): void {
		self::$deferred = null;
	}

	/**
	 * Tell each enabled guard an accepted submission went through, or hold
	 * that until the host plugin has decided.
	 *
	 * @param Guard_Interface[] $guards  The guards that evaluated it.
	 * @param array             $data    Submission data.
	 * @param string            $context Form context.
	 * @param bool              $defer   Hold the commit for commit_deferred().
	 */
	private static function commit( array $guards, array $data, string $context, bool $defer ): void {
		if ( $defer ) {
			self::$deferred = [
				'guards'  => $guards,
				'data'    => $data,
				'context' => $context,
			];
			return;
		}

		foreach ( $guards as $guard ) {
			$guard->commit( $data, $context );
		}
	}

	/**
	 * What the most recent run() in this request decided.
	 *
	 * The outcome is blocked, monitored, passed, allowlisted or off; guards
	 * lists every guard that objected, in weight order (empty unless blocked
	 * or monitored), and log_only every guard in log-only mode that objected
	 * (which never affects the outcome). Null before any run(). An
	 * integration that records the verdict against what it saves — a Jetpack
	 * response, say — reads this right after calling run().
	 *
	 * @return array{outcome: string, guards: list<string>, log_only: list<string>, context: string}|null
	 */
	public static function last_result(): ?array {
		return self::$last_result;
	}

	/**
	 * Note what run() decided, for last_result().
	 *
	 * @param string   $outcome  One of the RESULT_* or OUTCOME_* values.
	 * @param string[] $guards   Guards that objected.
	 * @param string   $context  Submission context.
	 * @param string[] $log_only Guards in log-only mode that objected.
	 */
	private static function remember( string $outcome, array $guards, string $context, array $log_only = [] ): void {
		self::$last_result = [
			'outcome'  => $outcome,
			'guards'   => array_values( $guards ),
			'log_only' => array_values( $log_only ),
			'context'  => $context,
		];
	}

	/**
	 * Whether a guard is in log-only mode: evaluated and logged, but never
	 * blocking. It applies only while the guard is enabled.
	 *
	 * @param string $slug Guard slug.
	 */
	public static function is_log_only( string $slug ): bool {
		return (bool) get_option( self::log_only_option( $slug ), self::$log_only_defaults[ $slug ] ?? false );
	}

	/**
	 * The option that holds a guard's log-only setting.
	 *
	 * @param string $slug Guard slug.
	 */
	public static function log_only_option( string $slug ): string {
		return "simple_spam_shield_{$slug}_log_only";
	}

	/**
	 * Whether a guard starts in log-only mode, per its definition.
	 *
	 * @param array<string, mixed> $definition A guard definition.
	 */
	public static function log_only_by_default( array $definition ): bool {
		return ! empty( $definition['log_only_by_default'] );
	}

	/**
	 * Whether submissions to this form are only being monitored.
	 *
	 * A per-form setting wins over the site-wide one in either direction, so a
	 * single form can be trialled while the rest are enforced, or one form kept
	 * enforced while the rest are monitored.
	 *
	 * @param string $context Submission context.
	 */
	public static function is_monitoring( string $context ): bool {
		$override = get_option( Contexts::option( 'simple_spam_shield_monitor_mode', $context ), '' );

		if ( 'monitor' === $override ) {
			return true;
		}

		if ( 'enforce' === $override ) {
			return false;
		}

		return (bool) get_option( 'simple_spam_shield_monitor_mode', false );
	}

	/**
	 * Log a blocked submission to the custom database table.
	 *
	 * @param string   $guard   Slug of the guard that blocked the submission.
	 * @param string   $context Form context.
	 * @param string   $reason  Human-readable block reason.
	 * @param array    $data    Normalized submission data (provides the content).
	 * @param string[] $matched Every guard that failed, in weight order. The
	 *                          first is $guard; the rest were evaluated for the
	 *                          record after the outcome was already decided.
	 * @param string   $outcome Database_Manager::OUTCOME_BLOCKED;
	 *                          OUTCOME_MONITORED when the submission was let
	 *                          through under monitor mode; or OUTCOME_LOG_ONLY
	 *                          when only guards in log-only mode objected.
	 */
	private static function log_block( string $guard, string $context, string $reason, array $data, array $matched = [], string $outcome = Database_Manager::OUTCOME_BLOCKED ): void {
		if ( ! (bool) get_option( 'simple_spam_shield_log_blocked', true ) ) {
			return;
		}

		// The content comes from the normalized submission data so the log
		// works for any form (comments, reviews, Jetpack, or a third-party
		// form via simple_spam_shield_check()). It is escaped on insert and
		// only ever rendered escaped in the log table.

		/**
		 * Filters the submission content written to the spam log.
		 *
		 * Recording what was submitted is what makes a block reviewable — a
		 * false positive is hard to recognise without it. But not every
		 * protected surface is public: correspondence a site's users expect to
		 * be private should not accumulate in a table the administrator
		 * browses, simply because a guard objected to it.
		 *
		 * Return an empty string to record the block without its content. The
		 * guards still run on the real submission either way; only what is
		 * persisted changes. The rest of the row — guard, context, IP, user
		 * agent, timestamp — is unaffected, and is what a site owner needs in
		 * order to act.
		 *
		 * @since 1.5.0
		 *
		 * @param string $content The content about to be logged.
		 * @param string $context Submission context.
		 * @param array  $data    The full normalized submission data.
		 */
		$logged_content = (string) apply_filters(
			'simple_spam_shield_log_content',
			(string) ( $data['content'] ?? '' ),
			$context,
			$data
		);

		Database_Manager::insert( [
			'guard'          => $guard,
			'guards_matched' => implode( ',', $matched ),
			'outcome'        => $outcome,
			'context'        => $context,
			'reason'         => $reason,
			'content'        => $logged_content,
			'ip_address'     => Request::ip_to_log( $context ),
			'user_agent'     => sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ?? '' ) ),
		] );
	}

	/**
	 * Check whether the submission is from an allowlisted IP or email.
	 *
	 * Ported from Comment & Form Guard's is_whitelisted() method,
	 * adapted to our config-driven architecture.
	 */
	public static function is_allowlisted( array $data ): bool {
		$allowlisted_raw = get_option( 'simple_spam_shield_allowlist', '' );

		if ( empty( $allowlisted_raw ) ) {
			return false;
		}

		$entries = array_filter( array_map( 'trim', explode( "\n", $allowlisted_raw ) ) );

		if ( empty( $entries ) ) {
			return false;
		}

		$ip    = Request::ip();
		$email = strtolower( $data['email'] ?? $data['author_email'] ?? '' );

		foreach ( $entries as $entry ) {
			$entry_lower = strtolower( $entry );

			// IP match (exact), compared in canonical form: "2001:DB8::1" and
			// "2001:db8::1" are one address, as are 192.0.2.1 and
			// ::ffff:192.0.2.1.
			if ( filter_var( $entry, FILTER_VALIDATE_IP ) && Request::canonical( $entry ) === $ip ) {
				return true;
			}

			// CIDR match.
			if ( str_contains( $entry, '/' ) && self::ip_in_cidr( $ip, $entry ) ) {
				return true;
			}

			// Email domain match (e.g. @example.com).
			if ( str_starts_with( $entry_lower, '@' ) && ! empty( $email ) && str_ends_with( $email, $entry_lower ) ) {
				return true;
			}

			// Exact email match.
			if ( filter_var( $entry, FILTER_VALIDATE_EMAIL ) && $entry_lower === $email ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Check whether an IP falls inside a CIDR range.
	 *
	 * Handles IPv4 and IPv6 through the same path by comparing the packed
	 * binary forms from inet_pton(): 4 bytes for IPv4, 16 for IPv6. The
	 * previous implementation used ip2long() and 32-bit arithmetic, so an
	 * IPv6 range in the allowlist silently never matched.
	 *
	 * @param string $ip   Visitor IP.
	 * @param string $cidr Range in CIDR notation.
	 * @return bool
	 */
	private static function ip_in_cidr( string $ip, string $cidr ): bool {
		if ( ! str_contains( $cidr, '/' ) ) {
			return false;
		}

		[ $subnet, $prefix ] = explode( '/', $cidr, 2 );

		if ( '' === $prefix || ! ctype_digit( $prefix ) ) {
			return false;
		}

		$ip_packed     = @inet_pton( $ip );     // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- returns false for malformed input, which is handled below.
		$subnet_packed = @inet_pton( $subnet ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- as above.

		if ( false === $ip_packed || false === $subnet_packed ) {
			return false;
		}

		// Different address families never match (4 bytes vs 16).
		if ( strlen( $ip_packed ) !== strlen( $subnet_packed ) ) {
			return false;
		}

		$bits = (int) $prefix;
		$max  = strlen( $ip_packed ) * 8;

		if ( $bits > $max ) {
			return false;
		}

		$whole_bytes   = intdiv( $bits, 8 );
		$leftover_bits = $bits % 8;

		if ( $whole_bytes > 0 && strncmp( $ip_packed, $subnet_packed, $whole_bytes ) !== 0 ) {
			return false;
		}

		if ( 0 === $leftover_bits ) {
			return true;
		}

		// Compare only the significant high bits of the next byte.
		$mask = chr( ( 0xFF << ( 8 - $leftover_bits ) ) & 0xFF );

		return ( $ip_packed[ $whole_bytes ] & $mask ) === ( $subnet_packed[ $whole_bytes ] & $mask );
	}
}
