<?php
/**
 * PHPUnit bootstrap — lightweight WordPress stubs + plugin autoloader.
 *
 * These are fast, dependency-free unit tests for the plugin's pure logic
 * (token signing, IP resolution, guard decisions). They do not require a
 * WordPress install or a database; only the handful of WP functions the
 * tested classes call are stubbed below.
 *
 * @package Simple_Spam_Shield
 */

declare( strict_types=1 );

define( 'SIMPLE_SPAM_SHIELD_PLUGIN_ROOT', dirname( __DIR__ ) );

// Satisfies the `if ( ! defined( 'ABSPATH' ) ) exit;` direct-access guards.
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', SIMPLE_SPAM_SHIELD_PLUGIN_ROOT . '/' );
}

// The plugin's version, read from the main file so a test compares against the
// real one.
if ( ! defined( 'SIMPLE_SPAM_SHIELD_VERSION' ) ) {
	preg_match( "/define\\(\\s*'SIMPLE_SPAM_SHIELD_VERSION',\\s*'([^']+)'/", (string) file_get_contents( SIMPLE_SPAM_SHIELD_PLUGIN_ROOT . '/onsite-spam-guard.php' ), $simple_spam_shield_version );
	define( 'SIMPLE_SPAM_SHIELD_VERSION', $simple_spam_shield_version[1] ?? '0.0.0' );
}

// --- In-memory option store ------------------------------------------------
// WordPress's time constants (wp-includes/default-constants.php).
foreach ( [ 'MINUTE_IN_SECONDS' => 60, 'HOUR_IN_SECONDS' => 3600, 'DAY_IN_SECONDS' => 86400, 'WEEK_IN_SECONDS' => 604800 ] as $simple_spam_shield_constant => $simple_spam_shield_seconds ) {
	if ( ! defined( $simple_spam_shield_constant ) ) {
		define( $simple_spam_shield_constant, $simple_spam_shield_seconds );
	}
}

$GLOBALS['simple_spam_shield_test_options'] = [];

if ( ! function_exists( 'get_option' ) ) {
	function get_option( $key, $default = false ) {
		return $GLOBALS['simple_spam_shield_test_options'][ $key ] ?? $default;
	}
}
if ( ! function_exists( 'update_option' ) ) {
	function update_option( $key, $value, $autoload = null ) {
		$GLOBALS['simple_spam_shield_test_options'][ $key ] = $value;
		return true;
	}
}
if ( ! function_exists( 'delete_option' ) ) {
	function delete_option( $key ) {
		$existed = array_key_exists( $key, $GLOBALS['simple_spam_shield_test_options'] );
		unset( $GLOBALS['simple_spam_shield_test_options'][ $key ] );
		return $existed;
	}
}
if ( ! function_exists( '_n' ) ) {
	function _n( $single, $plural, $number, $domain = 'default' ) {
		return 1 === (int) $number ? $single : $plural;
	}
}
if ( ! function_exists( 'number_format_i18n' ) ) {
	function number_format_i18n( $number, $decimals = 0 ) {
		return number_format( (float) $number, $decimals );
	}
}
if ( ! function_exists( 'wp_date' ) ) {
	function wp_date( $format, $timestamp = null ) {
		return gmdate( $format, $timestamp ?? time() );
	}
}
if ( ! function_exists( 'human_time_diff' ) ) {
	function human_time_diff( $from, $to = 0 ) {
		return max( 1, (int) round( ( ( $to ?: time() ) - $from ) / 86400 ) ) . ' days';
	}
}
if ( ! function_exists( 'wp_nonce_url' ) ) {
	function wp_nonce_url( $url, $action = -1 ) {
		return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . '_wpnonce=nonce-' . $action;
	}
}
if ( ! function_exists( 'add_option' ) ) {
	function add_option( $key, $value = '', $deprecated = '', $autoload = 'yes' ) {
		$GLOBALS['simple_spam_shield_test_options'][ $key ] = $value;
		return true;
	}
}

// --- In-memory transient store ---------------------------------------------
$GLOBALS['simple_spam_shield_test_transients'] = [];

if ( ! function_exists( 'sanitize_key' ) ) {
	// Mirrors wp-includes/formatting.php: lowercase, then strip anything
	// outside [a-z0-9_-].
	function sanitize_key( $key ) {
		return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
	}
}
if ( ! function_exists( 'get_transient' ) ) {
	function get_transient( $key ) {
		return $GLOBALS['simple_spam_shield_test_transients'][ $key ] ?? false;
	}
}
if ( ! function_exists( 'set_transient' ) ) {
	function set_transient( $key, $value, $expiration = 0 ) {
		$GLOBALS['simple_spam_shield_test_transients'][ $key ]            = $value;
		$GLOBALS['simple_spam_shield_test_transient_expirations'][ $key ] = $expiration;
		return true;
	}
}
if ( ! function_exists( 'delete_transient' ) ) {
	function delete_transient( $key ) {
		unset( $GLOBALS['simple_spam_shield_test_transients'][ $key ] );
		return true;
	}
}

// --- Misc WP helpers -------------------------------------------------------
if ( ! function_exists( '__' ) ) {
	function __( $text, $domain = 'default' ) {
		return $text;
	}
}
if ( ! function_exists( 'wp_kses_post' ) ) {
	// The real one strips disallowed HTML; for these tests the value only needs
	// to pass through, since what is asserted is which content arrives.
	function wp_kses_post( $data ) {
		return (string) $data;
	}
}
if ( ! function_exists( 'esc_url' ) ) {
	function esc_url( $url ) {
		return htmlspecialchars( (string) $url, ENT_QUOTES );
	}
}
if ( ! function_exists( 'admin_url' ) ) {
	function admin_url( $path = '' ) {
		return 'https://example.test/wp-admin/' . ltrim( (string) $path, '/' );
	}
}
if ( ! function_exists( 'current_time' ) ) {
	function current_time( $type = 'mysql', $gmt = 0 ) {
		return 'mysql' === $type ? gmdate( 'Y-m-d H:i:s' ) : time();
	}
}

/**
 * Minimal $wpdb. insert() collects rows in a global so a test can assert what
 * would have been written without a database. prepare() records each query
 * with its arguments, and the readers return whatever a test put in
 * `simple_spam_shield_test_results` / `simple_spam_shield_test_var`.
 */
if ( ! class_exists( 'Simple_Spam_Shield_Test_WPDB' ) ) {
	class Simple_Spam_Shield_Test_WPDB {
		public string $prefix     = 'wp_';
		public int    $insert_id  = 0;
		public string $last_error = '';

		/** As core's: the main site's prefix, or the prefix plus "<id>_". */
		public function get_blog_prefix( $blog_id = null ) {
			$blog_id = (int) ( $blog_id ?? ( $GLOBALS['simple_spam_shield_test_blog_id'] ?? 1 ) );

			return $blog_id > 1 ? "wp_{$blog_id}_" : 'wp_';
		}

		public function insert( $table, $data, $format = null ) {
			$GLOBALS['simple_spam_shield_test_log_rows'][] = $data;
			$this->insert_id = count( $GLOBALS['simple_spam_shield_test_log_rows'] );

			return 1;
		}

		public function prepare( $query, ...$args ) {
			$GLOBALS['simple_spam_shield_test_queries'][] = [ 'query' => $query, 'args' => $args ];

			return $query;
		}

		public function get_results( $query = null, $output = null ) {
			return $GLOBALS['simple_spam_shield_test_results'] ?? [];
		}

		public function get_var( $query = null ) {
			return $GLOBALS['simple_spam_shield_test_var'] ?? null;
		}

		public function get_col( $query = null, $x = 0 ) {
			return $GLOBALS['simple_spam_shield_test_col'] ?? [];
		}

		public function get_row( $query = null, $output = null, $y = 0 ) {
			return $GLOBALS['simple_spam_shield_test_row'] ?? null;
		}

		public function query( $query ) {
			$GLOBALS['simple_spam_shield_test_executed'][] = $query;

			return $GLOBALS['simple_spam_shield_test_affected'] ?? 0;
		}
	}
}

$GLOBALS['simple_spam_shield_test_log_rows'] = [];
$GLOBALS['simple_spam_shield_test_queries']  = [];
$GLOBALS['simple_spam_shield_test_executed'] = [];
$GLOBALS['wpdb']                             = new Simple_Spam_Shield_Test_WPDB();

// wp_rand() answers from `rand`, a value a test sets, so code that acts on a
// random draw can be tested both ways. Unset, it returns the maximum, which
// never matches a "1 in N" draw.
if ( ! function_exists( 'wp_rand' ) ) {
	function wp_rand( $min = null, $max = null ) {
		return $GLOBALS['simple_spam_shield_test_rand'] ?? (int) $max;
	}
}

if ( ! function_exists( 'user_can' ) ) {
	function user_can( $user, $capability, ...$args ) {
		$id = is_object( $user ) ? (int) $user->ID : (int) $user;

		return in_array( $capability, $GLOBALS['simple_spam_shield_test_user_caps'][ $id ] ?? [], true );
	}
}
if ( ! function_exists( 'get_userdata' ) ) {
	function get_userdata( $user_id ) {
		$users = $GLOBALS['simple_spam_shield_test_users'] ?? [];

		return isset( $users[ $user_id ] ) ? (object) $users[ $user_id ] : false;
	}
}
if ( ! function_exists( 'current_user_can' ) ) {
	function current_user_can( $capability, ...$args ) {
		return $GLOBALS['simple_spam_shield_test_caps'][ $capability ] ?? false;
	}
}
if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id() {
		return (int) ( $GLOBALS['simple_spam_shield_test_user_id'] ?? 0 );
	}
}
if ( ! function_exists( 'wp_privacy_anonymize_ip' ) ) {
	// Core's own function (wp-includes/functions.php, WordPress 7.2), so a
	// test sees exactly the address the plugin would log.
	function wp_privacy_anonymize_ip( $ip_addr, $ipv6_fallback = false ) {
		if ( empty( $ip_addr ) ) {
			return '0.0.0.0';
		}
		$ip_prefix = '';
		$is_ipv6   = substr_count( $ip_addr, ':' ) > 1;
		$is_ipv4   = ( 3 === substr_count( $ip_addr, '.' ) );
		if ( $is_ipv6 && $is_ipv4 ) {
			$ip_prefix = '::ffff:';
			$ip_addr   = preg_replace( '/^\[?[0-9a-f:]*:/i', '', $ip_addr );
			$ip_addr   = str_replace( ']', '', $ip_addr );
			$is_ipv6   = false;
		}
		if ( $is_ipv6 ) {
			$left_bracket  = strpos( $ip_addr, '[' );
			$right_bracket = strpos( $ip_addr, ']' );
			$percent       = strpos( $ip_addr, '%' );
			$netmask       = 'ffff:ffff:ffff:ffff:0000:0000:0000:0000';
			if ( false !== $left_bracket && false !== $right_bracket ) {
				$ip_addr = substr( $ip_addr, $left_bracket + 1, $right_bracket - $left_bracket - 1 );
			} elseif ( false !== $left_bracket || false !== $right_bracket ) {
				return '::';
			}
			if ( false !== $percent ) {
				$ip_addr = substr( $ip_addr, 0, $percent );
			}
			if ( preg_match( '/[^0-9a-f:]/i', $ip_addr ) ) {
				return '::';
			}
			$ip_addr = inet_ntop( inet_pton( $ip_addr ) & inet_pton( $netmask ) );
			if ( false === $ip_addr ) {
				return '::';
			}
		} elseif ( $is_ipv4 ) {
			$last_octet_position = strrpos( $ip_addr, '.' );
			$ip_addr             = substr( $ip_addr, 0, $last_octet_position ) . '.0';
		} else {
			return '0.0.0.0';
		}
		return $ip_prefix . $ip_addr;
	}
}
if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
	function wp_add_privacy_policy_content( $plugin_name, $policy_text ) {
		$GLOBALS['simple_spam_shield_test_privacy_policy'][ $plugin_name ] = $policy_text;
	}
}
if ( ! function_exists( 'wpautop' ) ) {
	function wpautop( $text, $br = true ) {
		return '<p>' . $text . '</p>';
	}
}
if ( ! function_exists( 'wp_create_nonce' ) ) {
	function wp_create_nonce( $action = -1 ) {
		return 'nonce-' . $action;
	}
}
if ( ! function_exists( 'wp_set_current_user' ) ) {
	function wp_set_current_user( $id, $name = '' ) {
		$GLOBALS['simple_spam_shield_test_user_id'] = (int) $id;
		return null;
	}
}
if ( ! function_exists( 'is_user_logged_in' ) ) {
	function is_user_logged_in() {
		return get_current_user_id() > 0;
	}
}
if ( ! function_exists( 'home_url' ) ) {
	function home_url( $path = '' ) {
		return rtrim( (string) ( $GLOBALS['simple_spam_shield_test_home_url'] ?? 'https://site.test' ), '/' ) . '/' . ltrim( (string) $path, '/' );
	}
}
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( (string) $url, $component );
	}
}
if ( ! function_exists( 'wp_check_comment_disallowed_list' ) ) {
	function wp_check_comment_disallowed_list( $author, $email, $url, $comment, $user_ip = '', $user_agent = '' ) {
		$list = trim( (string) get_option( 'disallowed_keys', '' ) );
		if ( '' === $list ) {
			return false;
		}
		$haystack = strtolower( "$author $email $url $comment $user_ip $user_agent" );
		foreach ( array_filter( array_map( 'trim', explode( "\n", $list ) ) ) as $word ) {
			if ( str_contains( $haystack, strtolower( $word ) ) ) {
				return true;
			}
		}
		return false;
	}
}
if ( ! function_exists( 'esc_html' ) ) {
	// As core's: special characters encoded, entities already there kept.
	function esc_html( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8', false );
	}
}
if ( ! function_exists( 'esc_html__' ) ) {
	function esc_html__( $text, $domain = 'default' ) {
		return $text;
	}
}
if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $text ) {
		return $text;
	}
}

// --- In-memory filter registry ---------------------------------------------
// Callbacks in registration order (apply_filters ignores priority). Each
// one's priority is kept apart, by hook and callback, for has_filter(); a
// test that resets the callbacks leaves stale priorities that nothing reads.
$GLOBALS['simple_spam_shield_test_filters']    = [];
$GLOBALS['simple_spam_shield_test_priorities'] = [];

if ( ! function_exists( 'simple_spam_shield_test_callback_id' ) ) {
	function simple_spam_shield_test_callback_id( $callback ): string {
		if ( is_string( $callback ) ) {
			return $callback;
		}
		if ( is_array( $callback ) ) {
			return ( is_object( $callback[0] ) ? spl_object_hash( $callback[0] ) : $callback[0] ) . '::' . $callback[1];
		}
		return spl_object_hash( $callback );
	}
}
if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
		$GLOBALS['simple_spam_shield_test_filters'][ $hook ][] = $callback;
		$GLOBALS['simple_spam_shield_test_priorities'][ $hook ][ simple_spam_shield_test_callback_id( $callback ) ] = $priority;
		return true;
	}
}
if ( ! function_exists( 'has_filter' ) ) {
	// As WordPress: the callback's priority, or false when it isn't hooked.
	function has_filter( $hook, $callback = false ) {
		$id = simple_spam_shield_test_callback_id( $callback );
		foreach ( $GLOBALS['simple_spam_shield_test_filters'][ $hook ] ?? [] as $registered ) {
			if ( simple_spam_shield_test_callback_id( $registered ) === $id ) {
				return $GLOBALS['simple_spam_shield_test_priorities'][ $hook ][ $id ] ?? 10;
			}
		}
		return false;
	}
}
if ( ! function_exists( 'remove_filter' ) ) {
	// As WordPress: removes the callback only at the priority given.
	function remove_filter( $hook, $callback, $priority = 10 ) {
		$id = simple_spam_shield_test_callback_id( $callback );
		if ( ( $GLOBALS['simple_spam_shield_test_priorities'][ $hook ][ $id ] ?? null ) !== $priority ) {
			return false;
		}
		$before = count( $GLOBALS['simple_spam_shield_test_filters'][ $hook ] ?? [] );
		$GLOBALS['simple_spam_shield_test_filters'][ $hook ] = array_values(
			array_filter(
				$GLOBALS['simple_spam_shield_test_filters'][ $hook ] ?? [],
				static fn( $registered ) => simple_spam_shield_test_callback_id( $registered ) !== $id
			)
		);
		unset( $GLOBALS['simple_spam_shield_test_priorities'][ $hook ][ $id ] );
		return count( $GLOBALS['simple_spam_shield_test_filters'][ $hook ] ) < $before;
	}
}
if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $hook, $value, ...$args ) {
		foreach ( $GLOBALS['simple_spam_shield_test_filters'][ $hook ] ?? [] as $callback ) {
			$value = $callback( $value, ...$args );
		}
		return $value;
	}
}
// --- In-memory action registry -----------------------------------------------
// In WordPress actions and filters share a mechanism, but actions take no
// return value, so they get their own store here to keep the stubs honest.
$GLOBALS['simple_spam_shield_test_actions'] = [];

if ( ! function_exists( 'add_action' ) ) {
	function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
		$GLOBALS['simple_spam_shield_test_actions'][ $hook ][] = $callback;
		return true;
	}
}
if ( ! function_exists( 'do_action' ) ) {
	function do_action( $hook, ...$args ) {
		$GLOBALS['simple_spam_shield_test_did_actions'][ $hook ] = ( $GLOBALS['simple_spam_shield_test_did_actions'][ $hook ] ?? 0 ) + 1;
		foreach ( $GLOBALS['simple_spam_shield_test_actions'][ $hook ] ?? [] as $callback ) {
			$callback( ...$args );
		}
	}
}
if ( ! function_exists( 'did_action' ) ) {
	// How many times do_action() ran the hook, or what a test put in did_actions.
	function did_action( $hook ) {
		return $GLOBALS['simple_spam_shield_test_did_actions'][ $hook ] ?? 0;
	}
}
if ( ! function_exists( 'get_post_type' ) ) {
	// A post's type from post_types, keyed by post ID; false for any other.
	function get_post_type( $post = null ) {
		return $GLOBALS['simple_spam_shield_test_post_types'][ (int) $post ] ?? false;
	}
}
if ( ! function_exists( '_doing_it_wrong' ) ) {
	function _doing_it_wrong( $function_name, $message, $version ) {
		// Recorded rather than emitted: these are deliberate in some tests.
		$GLOBALS['simple_spam_shield_test_doing_it_wrong'][] = compact( 'function_name', 'message', 'version' );
	}
}

if ( ! function_exists( 'wp_die' ) ) {
	function wp_die( $message = '', $title = '', $args = [] ) {
		// Throw instead of exiting so tests can assert the hard-block path.
		throw new \RuntimeException( is_string( $message ) ? $message : 'wp_die' );
	}
}
if ( ! function_exists( 'wp_generate_password' ) ) {
	function wp_generate_password( $length = 12, $special_chars = true, $extra_special_chars = false ) {
		return substr( str_repeat( 'aB3$xY7!', (int) ceil( $length / 8 ) ), 0, (int) $length );
	}
}
if ( ! function_exists( 'wp_unslash' ) ) {
	function wp_unslash( $value ) {
		return is_string( $value ) ? stripslashes( $value ) : $value;
	}
}
if ( ! function_exists( 'trailingslashit' ) ) {
	function trailingslashit( $string ) {
		return rtrim( (string) $string, '/\\' ) . '/';
	}
}
if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $string ) {
		return trim( strip_tags( (string) $string ) );
	}
}
if ( ! function_exists( 'sanitize_text_field' ) ) {
	function sanitize_text_field( $str ) {
		$str = is_string( $str ) ? $str : '';
		return trim( (string) preg_replace( '/[\r\n\t ]+/', ' ', wp_strip_all_tags( $str ) ) );
	}
}
if ( ! function_exists( 'is_email' ) ) {
	// Good enough for the integration tests: core's version is far stricter,
	// but the only decision riding on it is email-vs-URL.
	function is_email( $email ) {
		return (bool) filter_var( (string) $email, FILTER_VALIDATE_EMAIL );
	}
}
if ( ! function_exists( 'sanitize_textarea_field' ) ) {
	function sanitize_textarea_field( $str ) {
		return is_string( $str ) ? wp_strip_all_tags( $str ) : '';
	}
}

// --- Post meta, WP_Post, WP_Query ----------------------------------------
// Post meta keyed post ID => key => value (single values only; the plugin
// stores nothing else). WP_Query records each query's arguments and answers
// found_posts from a callback a test sets, so code that counts posts can be
// tested without a database.
$GLOBALS['simple_spam_shield_test_post_meta']     = [];
$GLOBALS['simple_spam_shield_test_wp_queries']    = [];
$GLOBALS['simple_spam_shield_test_wp_query_hook'] = null;

if ( ! function_exists( 'get_post_meta' ) ) {
	function get_post_meta( $post_id, $key = '', $single = false ) {
		$value = $GLOBALS['simple_spam_shield_test_post_meta'][ (int) $post_id ][ $key ] ?? null;
		if ( null === $value ) {
			return $single ? '' : [];
		}
		return $single ? $value : [ $value ];
	}
}
if ( ! function_exists( 'update_post_meta' ) ) {
	function update_post_meta( $post_id, $key, $value, $prev_value = '' ) {
		$GLOBALS['simple_spam_shield_test_post_meta'][ (int) $post_id ][ $key ] = $value;
		return true;
	}
}
if ( ! function_exists( 'delete_post_meta' ) ) {
	function delete_post_meta( $post_id, $key, $value = '' ) {
		unset( $GLOBALS['simple_spam_shield_test_post_meta'][ (int) $post_id ][ $key ] );
		return true;
	}
}
if ( ! class_exists( 'WP_Post' ) ) {
	final class WP_Post {
		public $ID          = 0;
		public $post_type   = 'post';
		public $post_status = 'publish';

		public function __construct( $post = null ) {
			foreach ( (array) $post as $key => $value ) {
				$this->$key = $value;
			}
		}
	}
}
if ( ! class_exists( 'WP_Query' ) ) {
	class WP_Query {
		public $query_vars  = [];
		public $found_posts = 0;
		public $posts       = [];

		public function __construct( $query = '' ) {
			$this->query_vars                                 = (array) $query;
			$GLOBALS['simple_spam_shield_test_wp_queries'][] = $this->query_vars;
			$hook = $GLOBALS['simple_spam_shield_test_wp_query_hook'];
			if ( is_callable( $hook ) ) {
				$this->found_posts = (int) $hook( $this->query_vars );
			}
		}
	}
}

// --- WP_Error --------------------------------------------------------------
if ( ! class_exists( 'WP_Error' ) ) {
	/**
	 * Mirrors wp-includes/class-wp-error.php: a container that can hold several
	 * errors, keyed by code. The earlier stub modelled a single error, so code
	 * relying on has_errors() or add() — as the registration integration does,
	 * against real WordPress — could not be tested against it.
	 */
	class WP_Error {
		public $errors     = [];
		public $error_data = [];

		public function __construct( $code = '', $message = '', $data = '' ) {
			if ( '' === $code || null === $code ) {
				return;
			}
			$this->add( $code, $message, $data );
		}

		public function add( $code, $message, $data = '' ) {
			$this->errors[ $code ][] = $message;
			if ( '' !== $data && null !== $data ) {
				$this->error_data[ $code ] = $data;
			}
		}

		public function has_errors() {
			return ! empty( $this->errors );
		}

		public function get_error_codes() {
			return array_keys( $this->errors );
		}

		public function get_error_code() {
			$codes = $this->get_error_codes();
			return $codes[0] ?? '';
		}

		public function get_error_messages( $code = '' ) {
			if ( '' === $code ) {
				return $this->errors ? array_merge( ...array_values( $this->errors ) ) : [];
			}
			return $this->errors[ $code ] ?? [];
		}

		public function get_error_message( $code = '' ) {
			if ( '' === $code ) {
				$code = $this->get_error_code();
			}
			return $this->errors[ $code ][0] ?? '';
		}

		public function get_error_data( $code = '' ) {
			if ( '' === $code ) {
				$code = $this->get_error_code();
			}
			return $this->error_data[ $code ] ?? null;
		}
	}
}
if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $thing ) {
		return $thing instanceof WP_Error;
	}
}

// --- Multisite and cron ------------------------------------------------------
// One network of `sites` (IDs), the current one in `blog_id`. Cron events are
// kept per site, as WordPress keeps them in each site's options.
if ( ! function_exists( 'is_multisite' ) ) {
	function is_multisite() {
		return ! empty( $GLOBALS['simple_spam_shield_test_multisite'] );
	}
}
if ( ! function_exists( 'wp_is_large_network' ) ) {
	function wp_is_large_network( $using = 'sites', $network_id = null ) {
		return ! empty( $GLOBALS['simple_spam_shield_test_large_network'] );
	}
}
if ( ! function_exists( 'get_sites' ) ) {
	function get_sites( $args = [] ) {
		return $GLOBALS['simple_spam_shield_test_sites'] ?? [ 1 ];
	}
}
if ( ! function_exists( 'switch_to_blog' ) ) {
	function switch_to_blog( $new_blog_id, $deprecated = null ) {
		$GLOBALS['simple_spam_shield_test_blog_stack'][] = $GLOBALS['simple_spam_shield_test_blog_id'] ?? 1;
		$GLOBALS['simple_spam_shield_test_blog_id']      = (int) $new_blog_id;
		return true;
	}
}
if ( ! function_exists( 'restore_current_blog' ) ) {
	function restore_current_blog() {
		$GLOBALS['simple_spam_shield_test_blog_id'] = array_pop( $GLOBALS['simple_spam_shield_test_blog_stack'] ) ?? 1;
		return true;
	}
}
if ( ! function_exists( 'wp_next_scheduled' ) ) {
	function wp_next_scheduled( $hook, $args = [] ) {
		return $GLOBALS['simple_spam_shield_test_cron'][ $GLOBALS['simple_spam_shield_test_blog_id'] ?? 1 ][ $hook ] ?? false;
	}
}
if ( ! function_exists( 'wp_schedule_event' ) ) {
	function wp_schedule_event( $timestamp, $recurrence, $hook, $args = [], $wp_error = false ) {
		$GLOBALS['simple_spam_shield_test_cron'][ $GLOBALS['simple_spam_shield_test_blog_id'] ?? 1 ][ $hook ] = (int) $timestamp;
		return true;
	}
}
if ( ! function_exists( 'wp_clear_scheduled_hook' ) ) {
	function wp_clear_scheduled_hook( $hook, $args = [], $wp_error = false ) {
		unset( $GLOBALS['simple_spam_shield_test_cron'][ $GLOBALS['simple_spam_shield_test_blog_id'] ?? 1 ][ $hook ] );
		return 1;
	}
}

// --- Plugin autoloader (mirrors the plugin's own) --------------------------
spl_autoload_register( function ( $class ) {
	if ( ! str_starts_with( $class, 'Simple_Spam_Shield\\' ) ) {
		return;
	}
	$relative = substr( $class, strlen( 'Simple_Spam_Shield\\' ) );
	$parts    = explode( '\\', $relative );
	$name     = array_pop( $parts );
	$dir      = strtolower( implode( '/', $parts ) );
	$file     = SIMPLE_SPAM_SHIELD_PLUGIN_ROOT . '/includes/' . $dir . '/class-' . strtolower( str_replace( '_', '-', $name ) ) . '.php';
	if ( file_exists( $file ) ) {
		require_once $file;
	}
} );

// Public API functions (not autoloaded — they are plain global functions).
require_once SIMPLE_SPAM_SHIELD_PLUGIN_ROOT . '/includes/api.php';
