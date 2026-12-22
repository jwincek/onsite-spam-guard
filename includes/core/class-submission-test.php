<?php
/**
 * Test a submission: which checks would object to a message, and why, with
 * nothing blocked, logged or counted (#59).
 *
 * It answers "why was this blocked?" and lets keyword lists and thresholds be
 * tuned against an example instead of waiting for real traffic. It never
 * calls Guard_Runner::run(), which logs, fires `simple_spam_shield_blocked`
 * and lets guards record state. It runs only the checks that judge the
 * submission itself and record nothing, and says plainly why the others
 * cannot be tested from pasted text.
 *
 * Admin-only (manage_options): an open version would tell a spammer exactly
 * what gets through, which is why no content-checking ability exists.
 *
 * @package Simple_Spam_Shield
 */

declare( strict_types=1 );

namespace Simple_Spam_Shield\Core;

use Simple_Spam_Shield\Guards\Behavioral;
use Simple_Spam_Shield\Guards\Duplicate;
use Simple_Spam_Shield\Guards\Guard_Interface;
use Simple_Spam_Shield\Guards\Honeypot;
use Simple_Spam_Shield\Guards\Keyword_Block;
use Simple_Spam_Shield\Guards\Link_Limit;
use Simple_Spam_Shield\Guards\Name_Url;
use Simple_Spam_Shield\Guards\Nonce;
use Simple_Spam_Shield\Guards\Own_Domain_Message;
use Simple_Spam_Shield\Guards\Own_Domain_Sender;
use Simple_Spam_Shield\Guards\Placeholder_Phone;
use Simple_Spam_Shield\Guards\Rate_Limit;
use Simple_Spam_Shield\Guards\Time_Gate;
use Simple_Spam_Shield\Integrations\WooCommerce;

final class Submission_Test {

	/** The admin page's slug. */
	public const PAGE = 'onsite-spam-guard-test';

	/** Nonce action for the test form. */
	private const NONCE = 'simple_spam_shield_test_submission';

	/** Nonce action prefix for a log entry's "Test" link. */
	private const ENTRY_NONCE = 'simple_spam_shield_test_entry_';

	/**
	 * Checks run as they are: each reads the submission and the settings, and
	 * records nothing. Matched by class as well as slug, so a slug another
	 * plugin has given its own class is not run.
	 */
	private const TESTED = [
		'keyword_block'      => Keyword_Block::class,
		'link_limit'         => Link_Limit::class,
		'name_url'           => Name_Url::class,
		'own_domain_sender'  => Own_Domain_Sender::class,
		'placeholder_phone'  => Placeholder_Phone::class,
		'own_domain_message' => Own_Domain_Message::class,
	];

	/** Checks that judge how a browser filled in the form. */
	private const BROWSER = [
		'honeypot'   => Honeypot::class,
		'time_gate'  => Time_Gate::class,
		'nonce'      => Nonce::class,
		'behavioral' => Behavioral::class,
	];

	/** What a check's row can say. */
	public const OBJECTS  = 'objects';
	public const TRIAL    = 'trial';
	public const PASSES   = 'passes';
	public const OFF      = 'off';
	public const UNTESTED = 'untested';

	/**
	 * Judge a submission without acting on it.
	 *
	 * It is judged as an anonymous visitor's would be, not as the
	 * administrator running the test: one check exempts logged-in users, and
	 * the allowlist and WordPress's Disallowed Comment Keys would otherwise
	 * match the administrator's own address and browser.
	 *
	 * @param array{author?: string, email?: string, phone?: string, content?: string, ip?: string} $input   What was entered.
	 * @param string                                                                                $context The form to judge it as.
	 * @return array{verdict: string, deciding: string, trial: list<string>, checks: list<array{slug: string, label: string, status: string, detail: string}>}
	 */
	public static function evaluate( array $input, string $context ): array {
		$data = [
			'author'  => (string) ( $input['author'] ?? '' ),
			'email'   => (string) ( $input['email'] ?? '' ),
			'phone'   => (string) ( $input['phone'] ?? '' ),
			'content' => (string) ( $input['content'] ?? '' ),
		];

		$labels   = Guard_Runner::definitions();
		$checks   = [];
		$deciding = '';
		$trial    = [];

		$restore = self::as_visitor( (string) ( $input['ip'] ?? '' ) );

		try {
			$allowlisted = Guard_Runner::is_allowlisted( $data );

			foreach ( Guard_Runner::guards() as $guard ) {
				$slug = $guard->get_slug();
				$row  = [
					'slug'   => $slug,
					'label'  => (string) ( $labels[ $slug ]['label'] ?? $slug ),
					'status' => self::PASSES,
					'detail' => '',
				];

				if ( ! $guard->is_enabled() ) {
					$checks[] = [ 'status' => self::OFF ] + $row;
					continue;
				}

				$untested = self::untested_reason( $guard );
				if ( '' !== $untested ) {
					$checks[] = [
						'status' => self::UNTESTED,
						'detail' => $untested,
					] + $row;
					continue;
				}

				$result = $guard->check( $data, $context );

				if ( ! is_wp_error( $result ) ) {
					$checks[] = $row;
					continue;
				}

				$row['detail'] = $result->get_error_message();

				if ( Guard_Runner::is_log_only( $slug ) ) {
					$trial[]  = $slug;
					$checks[] = [ 'status' => self::TRIAL ] + $row;
					continue;
				}

				$deciding = '' === $deciding ? $slug : $deciding;
				$checks[] = [ 'status' => self::OBJECTS ] + $row;
			}
		} finally {
			$restore();
		}

		if ( ! (bool) get_option( 'simple_spam_shield_enabled', true ) ) {
			$verdict = self::OFF;
		} elseif ( $allowlisted ) {
			$verdict = Guard_Runner::RESULT_ALLOWLISTED;
		} elseif ( '' !== $deciding ) {
			$verdict = Guard_Runner::is_monitoring( $context ) ? Database_Manager::OUTCOME_MONITORED : Database_Manager::OUTCOME_BLOCKED;
		} elseif ( $trial ) {
			$verdict = Database_Manager::OUTCOME_LOG_ONLY;
		} else {
			$verdict = Guard_Runner::RESULT_PASSED;
		}

		return [
			'verdict'  => $verdict,
			'deciding' => $deciding,
			'trial'    => $trial,
			'checks'   => $checks,
		];
	}

	/**
	 * Why a check is not run, or an empty string if it is.
	 *
	 * @param Guard_Interface $guard The check.
	 */
	private static function untested_reason( Guard_Interface $guard ): string {
		$slug  = $guard->get_slug();
		$class = get_class( $guard );

		if ( ( self::TESTED[ $slug ] ?? '' ) === $class ) {
			return '';
		}

		if ( ( self::BROWSER[ $slug ] ?? '' ) === $class ) {
			return __( 'It judges how a browser filled in the form, which pasted text cannot reproduce. It still checks every real submission.', 'onsite-spam-guard' );
		}

		if ( 'rate_limit' === $slug && Rate_Limit::class === $class ) {
			return __( 'It counts how often one sender submits, and a test would use up your own allowance.', 'onsite-spam-guard' );
		}

		if ( 'duplicate' === $slug && Duplicate::class === $class ) {
			return __( 'It compares a submission with what the same sender sent recently, which pasted text cannot stand in for.', 'onsite-spam-guard' );
		}

		return __( 'It was added by another plugin, and a test cannot tell whether running it would record anything.', 'onsite-spam-guard' );
	}

	/**
	 * Make this request look like an anonymous visitor's from $ip until the
	 * returned function is called.
	 *
	 * @param string $ip The visitor address to judge with; empty for none.
	 * @return callable(): void Puts everything back.
	 */
	private static function as_visitor( string $ip ): callable {
		$user   = get_current_user_id();
		$server = [];
		foreach ( [ 'REMOTE_ADDR', 'HTTP_X_FORWARDED_FOR', 'HTTP_USER_AGENT' ] as $key ) {
			$server[ $key ] = $_SERVER[ $key ] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Saved to be put back unchanged, never used.
		}

		wp_set_current_user( 0 );
		$_SERVER['REMOTE_ADDR']     = $ip;
		$_SERVER['HTTP_USER_AGENT'] = '';
		unset( $_SERVER['HTTP_X_FORWARDED_FOR'] );

		return static function () use ( $user, $server ): void {
			foreach ( $server as $key => $value ) {
				if ( null === $value ) {
					unset( $_SERVER[ $key ] );
				} else {
					$_SERVER[ $key ] = $value;
				}
			}
			wp_set_current_user( $user );
		};
	}

	/**
	 * The link a log entry's "Test" row action points at: the test form,
	 * filled in from that entry.
	 *
	 * @param int $entry Log entry ID.
	 */
	public static function entry_url( int $entry ): string {
		// Raw, not wp_nonce_url(), which returns the URL already HTML-escaped:
		// escape it where it is printed.
		return admin_url( 'admin.php?page=' . self::PAGE . '&entry=' . $entry . '&_wpnonce=' . wp_create_nonce( self::ENTRY_NONCE . $entry ) );
	}

	/**
	 * Register the page under Spam Guard. Called from Admin::add_menus().
	 */
	public static function add_menu(): void {
		add_submenu_page(
			'onsite-spam-guard',
			__( 'Test a Submission', 'onsite-spam-guard' ),
			__( 'Test a Submission', 'onsite-spam-guard' ),
			'manage_options',
			self::PAGE,
			[ __CLASS__, 'render_page' ]
		);
	}

	/**
	 * What the form starts with: the posted test, a log entry the "Test" link
	 * named, or nothing.
	 *
	 * @return array{input: array{author: string, email: string, phone: string, content: string, ip: string}, context: string, from_entry: bool, posted: bool}
	 */
	private static function request(): array {
		$input   = [
			'author'  => '',
			'email'   => '',
			'phone'   => '',
			'content' => '',
			'ip'      => '',
		];
		$context = 'comment';

		if ( isset( $_POST['simple_spam_shield_test'] ) ) {
			check_admin_referer( self::NONCE );

			$context = isset( $_POST['context'] ) ? sanitize_key( wp_unslash( $_POST['context'] ) ) : $context;

			// The checks are given the name and message as a visitor sent them,
			// which is what every form hands them: a comment is checked before
			// WordPress filters its HTML, and Contact Form 7 and Jetpack pass
			// the posted values. kses or sanitize_textarea_field() would remove
			// anything shaped like a tag, such as <https://…>, and turn & into
			// &amp;, so the test could pass what a real submission fails. Only
			// invalid UTF-8 is removed; every output of them is escaped.
			$input = [
				'author'  => isset( $_POST['author'] ) ? wp_check_invalid_utf8( wp_unslash( $_POST['author'] ), true ) : '',
				'email'   => isset( $_POST['email'] ) ? sanitize_text_field( wp_unslash( $_POST['email'] ) ) : '',
				'phone'   => isset( $_POST['phone'] ) ? sanitize_text_field( wp_unslash( $_POST['phone'] ) ) : '',
				'content' => isset( $_POST['content'] ) ? wp_check_invalid_utf8( wp_unslash( $_POST['content'] ), true ) : '',
				'ip'      => isset( $_POST['ip'] ) ? sanitize_text_field( wp_unslash( $_POST['ip'] ) ) : '',
			];

			// WordPress strips tags from a comment's name before the check
			// sees it (wp_handle_comment_submission()); reviews are comments.
			if ( in_array( $context, [ 'comment', WooCommerce::CONTEXT ], true ) ) {
				$input['author'] = trim( wp_strip_all_tags( $input['author'] ) );
			}

			return [
				'input'      => $input,
				'context'    => $context,
				'from_entry' => false,
				'posted'     => true,
			];
		}

		$entry = isset( $_GET['entry'] ) ? intval( wp_unslash( $_GET['entry'] ) ) : 0;
		$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		$row   = $entry > 0 && wp_verify_nonce( $nonce, self::ENTRY_NONCE . $entry ) ? Database_Manager::get_entry( $entry ) : null;

		if ( null !== $row ) {
			$input['content'] = (string) $row['content'];
			// A shortened address is still a valid one, but not the sender's:
			// the allowlist would be checked against the wrong address.
			$input['ip'] = Request::LOG_IP_FULL === Request::log_ip_mode() && filter_var( (string) $row['ip_address'], FILTER_VALIDATE_IP ) ? (string) $row['ip_address'] : '';
			$context     = (string) $row['context'];
		}

		return [
			'input'      => $input,
			'context'    => $context,
			'from_entry' => null !== $row,
			'posted'     => false,
		];
	}

	/**
	 * Render the page: the form, then the result of the test just run.
	 */
	public static function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$request  = self::request();
		$input    = $request['input'];
		$contexts = Contexts::all();
		$context  = $request['context'];
		if ( ! isset( $contexts[ $context ] ) ) {
			$contexts[ $context ] = [ 'label' => $context ];
		}

		echo '<div class="wrap">';
		echo '<h1>' . esc_html__( 'Test a Submission', 'onsite-spam-guard' ) . '</h1>';
		echo '<p>' . esc_html__( 'Enter a message as a visitor would send it, choose the form, and see which checks would object and why. Nothing is blocked, logged or counted.', 'onsite-spam-guard' ) . '</p>';

		if ( $request['from_entry'] ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'Filled in from a Spam Logs entry. The log keeps the first 500 characters of a message, with HTML it doesn\'t allow removed, and not the sender\'s name or email, so add those if the original had them; the result can differ from the original\'s.', 'onsite-spam-guard' );

			if ( Request::LOG_IP_FULL !== Request::log_ip_mode() ) {
				echo ' ' . esc_html__( 'The log keeps shortened IP addresses or none, so the IP address is left blank.', 'onsite-spam-guard' );
			}

			echo '</p></div>';
		}

		$ip_error = '' !== $input['ip'] && ! filter_var( $input['ip'], FILTER_VALIDATE_IP );

		if ( $request['posted'] && ! $ip_error ) {
			self::render_result( self::evaluate( $input, $context ), $contexts[ $context ]['label'] );
		}

		echo '<form method="post" action="">';
		wp_nonce_field( self::NONCE );
		echo '<table class="form-table" role="presentation"><tbody>';

		echo '<tr><th scope="row"><label for="simple-spam-shield-test-context">' . esc_html__( 'Form', 'onsite-spam-guard' ) . '</label></th><td><select name="context" id="simple-spam-shield-test-context">';
		foreach ( $contexts as $slug => $definition ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( (string) $slug ), selected( $context, (string) $slug, false ), esc_html( (string) $definition['label'] ) );
		}
		echo '</select><p class="description">' . esc_html__( 'Its own settings on the Per-form tab, such as its link limit, apply.', 'onsite-spam-guard' ) . '</p></td></tr>';

		self::render_text_row( 'author', __( 'Name', 'onsite-spam-guard' ), $input['author'] );
		self::render_text_row( 'email', __( 'Email', 'onsite-spam-guard' ), $input['email'] );
		self::render_text_row( 'phone', __( 'Phone', 'onsite-spam-guard' ), $input['phone'], __( 'Only some forms have a phone field. Without one, the message is searched for phone numbers.', 'onsite-spam-guard' ) );

		echo '<tr><th scope="row"><label for="simple-spam-shield-test-content">' . esc_html__( 'Message', 'onsite-spam-guard' ) . '</label></th><td>';
		printf( '<textarea name="content" id="simple-spam-shield-test-content" rows="8" class="large-text">%s</textarea>', esc_textarea( $input['content'] ) );
		echo '</td></tr>';

		self::render_text_row( 'ip', __( 'IP address', 'onsite-spam-guard' ), $input['ip'], __( 'Optional. Checked against the allowlist and WordPress\'s Disallowed Comment Keys, as the visitor\'s address would be.', 'onsite-spam-guard' ), $ip_error ? __( 'This is not a valid IP address.', 'onsite-spam-guard' ) : '' );

		echo '</tbody></table>';
		submit_button( __( 'Test', 'onsite-spam-guard' ), 'primary', 'simple_spam_shield_test' );
		echo '</form></div>';
	}

	/**
	 * One text field of the form.
	 *
	 * @param string $name        Field name.
	 * @param string $label       Field label.
	 * @param string $value       Current value.
	 * @param string $description Text beneath the field.
	 * @param string $error       Error to show beneath the field.
	 */
	private static function render_text_row( string $name, string $label, string $value, string $description = '', string $error = '' ): void {
		$id = 'simple-spam-shield-test-' . $name;
		printf(
			'<tr><th scope="row"><label for="%1$s">%2$s</label></th><td><input type="text" name="%3$s" id="%1$s" value="%4$s" class="regular-text"%5$s>',
			esc_attr( $id ),
			esc_html( $label ),
			esc_attr( $name ),
			esc_attr( $value ),
			'' !== $error ? ' aria-invalid="true" aria-describedby="' . esc_attr( $id ) . '-error"' : ''
		);
		if ( '' !== $error ) {
			printf( '<p class="description" id="%1$s-error" style="color:#d63638">%2$s</p>', esc_attr( $id ), esc_html( $error ) );
		}
		if ( '' !== $description ) {
			echo '<p class="description">' . esc_html( $description ) . '</p>';
		}
		echo '</td></tr>';
	}

	/**
	 * The verdict, then every check's result.
	 *
	 * @param array  $result An evaluate() result.
	 * @param string $form   The form's label.
	 */
	private static function render_result( array $result, string $form ): void {
		$labels = [];
		foreach ( $result['checks'] as $check ) {
			$labels[ $check['slug'] ] = $check['label'];
		}
		$trial = implode( ', ', array_map( static fn( string $slug ): string => $labels[ $slug ] ?? $slug, $result['trial'] ) );

		switch ( $result['verdict'] ) {
			case self::OFF:
				$class   = 'notice-warning';
				$summary = __( 'Protection is switched off on the General tab, so nothing would be checked. This is what the checks would say if it were on.', 'onsite-spam-guard' );
				break;
			case Guard_Runner::RESULT_ALLOWLISTED:
				$class   = 'notice-info';
				$summary = __( 'This sender is on the allowlist, so a real submission would skip every check. This is what the checks would say otherwise.', 'onsite-spam-guard' );
				break;
			case Database_Manager::OUTCOME_BLOCKED:
				$class = 'notice-error';
				/* translators: 1: name of the check that decides, 2: form name. */
				$summary = sprintf( __( 'Would be blocked by %1$s on %2$s.', 'onsite-spam-guard' ), $labels[ $result['deciding'] ] ?? $result['deciding'], $form );
				break;
			case Database_Manager::OUTCOME_MONITORED:
				$class = 'notice-warning';
				/* translators: 1: name of the check that decides, 2: form name. */
				$summary = sprintf( __( '%1$s would object, but %2$s is in monitor mode, so it would be let through and logged as "Would have blocked".', 'onsite-spam-guard' ), $labels[ $result['deciding'] ] ?? $result['deciding'], $form );
				break;
			case Database_Manager::OUTCOME_LOG_ONLY:
				$class = 'notice-info';
				/* translators: %s: names of the checks set to Log only that would object. */
				$summary = sprintf( __( 'Only checks set to "Log only" would object (%s), so it would be let through and logged as "Logged only".', 'onsite-spam-guard' ), $trial );
				break;
			default:
				$class   = 'notice-success';
				$summary = __( 'None of the checks that can be tested would object. The checks marked "Not tested" still apply to a real submission.', 'onsite-spam-guard' );
		}

		printf( '<div class="notice inline %1$s"><p><strong>%2$s</strong></p></div>', esc_attr( $class ), esc_html( $summary ) );

		$statuses = [
			self::OBJECTS  => __( 'Would block', 'onsite-spam-guard' ),
			self::TRIAL    => __( 'Would object (Log only)', 'onsite-spam-guard' ),
			self::PASSES   => __( 'Passes', 'onsite-spam-guard' ),
			self::OFF      => __( 'Off', 'onsite-spam-guard' ),
			self::UNTESTED => __( 'Not tested', 'onsite-spam-guard' ),
		];

		// What would happen first, then what passed, then what was not run.
		// usort() is stable, so each group keeps the checks' weight order.
		$rank   = array_flip( [ self::OBJECTS, self::TRIAL, self::PASSES, self::OFF, self::UNTESTED ] );
		$checks = $result['checks'];
		usort( $checks, static fn( array $a, array $b ): int => ( $rank[ $a['status'] ] ?? 9 ) <=> ( $rank[ $b['status'] ] ?? 9 ) );

		echo '<table class="widefat striped" style="max-width:60em;margin:1em 0 2em"><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Check', 'onsite-spam-guard' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Result', 'onsite-spam-guard' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Why', 'onsite-spam-guard' ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( $checks as $check ) {
			printf(
				'<tr class="simple-spam-shield-test-%1$s"><td>%2$s</td><td>%3$s</td><td>%4$s</td></tr>',
				esc_attr( $check['status'] ),
				esc_html( $check['label'] ),
				esc_html( $statuses[ $check['status'] ] ?? $check['status'] ),
				esc_html( $check['detail'] )
			);
		}
		echo '</tbody></table>';
	}
}
