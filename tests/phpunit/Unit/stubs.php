<?php
/**
 * Minimal WordPress function stubs for unit tests.
 *
 * @package MT8\Monomi
 */

// phpcs:ignoreFile

class WP_Error {
	private $code;
	private $message;
	private $data;
	public function __construct( $code = '', $message = '', $data = '' ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = $data;
	}
	public function get_error_code() {
		return $this->code;
	}
	public function get_error_message() {
		return $this->message;
	}
	public function get_error_data() {
		return $this->data;
	}
}

$GLOBALS['monomi_test_filters'] = array();

function add_filter( $hook, $callback ) {
	$GLOBALS['monomi_test_filters'][ $hook ][] = $callback;
	return true;
}

function remove_all_filters( $hook ) {
	unset( $GLOBALS['monomi_test_filters'][ $hook ] );
	return true;
}

function apply_filters( $hook, $value, ...$args ) {
	if ( empty( $GLOBALS['monomi_test_filters'][ $hook ] ) ) {
		return $value;
	}
	foreach ( $GLOBALS['monomi_test_filters'][ $hook ] as $callback ) {
		$value = $callback( $value, ...$args );
	}
	return $value;
}

function __( $text, $domain = 'default' ) {
	return $text;
}

function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}

function wp_json_encode( $data, $options = 0, $depth = 512 ) {
	return json_encode( $data, $options, $depth );
}

function wp_strip_all_tags( $text, $remove_breaks = false ) {
	$text = preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', $text );
	$text = strip_tags( $text );
	if ( $remove_breaks ) {
		$text = preg_replace( '/[\r\n\t ]+/', ' ', $text );
	}
	return trim( $text );
}

function _n( $single, $plural, $number, $domain = 'default' ) {
	return 1 === (int) $number ? $single : $plural;
}

function has_filter( $hook, $callback = false ) {
	return ! empty( $GLOBALS['monomi_test_filters'][ $hook ] );
}

function trailingslashit( $value ) {
	return rtrim( $value, '/\\' ) . '/';
}

function untrailingslashit( $value ) {
	return rtrim( $value, '/\\' );
}

function wp_normalize_path( $path ) {
	return preg_replace( '|(?<=.)/+|', '/', str_replace( '\\', '/', $path ) );
}

function wp_parse_url( $url, $component = -1 ) {
	return parse_url( $url, $component );
}

$GLOBALS['monomi_test_transients'] = array();

function get_transient( $key ) {
	return isset( $GLOBALS['monomi_test_transients'][ $key ] ) ? $GLOBALS['monomi_test_transients'][ $key ] : false;
}

function set_transient( $key, $value, $expiration = 0 ) {
	$GLOBALS['monomi_test_transients'][ $key ] = $value;
	return true;
}

function absint( $value ) {
	return abs( (int) $value );
}

$GLOBALS['monomi_test_http'] = null;

function wp_safe_remote_get( $url, $args = array() ) {
	$GLOBALS['monomi_test_http_log'][] = array( $url, $args );
	return call_user_func( $GLOBALS['monomi_test_http'], $url, $args );
}

function wp_remote_retrieve_response_code( $response ) {
	return isset( $response['response']['code'] ) ? $response['response']['code'] : '';
}

function wp_remote_retrieve_header( $response, $header ) {
	return isset( $response['headers'][ $header ] ) ? $response['headers'][ $header ] : '';
}

function wp_remote_retrieve_body( $response ) {
	return isset( $response['body'] ) ? $response['body'] : '';
}

$GLOBALS['monomi_test_options'] = array();

function get_option( $name, $default = false ) {
	return array_key_exists( $name, $GLOBALS['monomi_test_options'] ) ? $GLOBALS['monomi_test_options'][ $name ] : $default;
}

function update_option( $name, $value, $autoload = null ) {
	$GLOBALS['monomi_test_options'][ $name ] = $value;
	return true;
}

function wp_generate_password( $length = 12, $special_chars = true, $extra_special_chars = false ) {
	return substr( str_repeat( 'abc123XYZ789', 4 ), 0, $length );
}

function wp_cache_delete( $key, $group = '' ) {
	return true;
}

/**
 * Minimal wpdb for Store::change_option() (named locks).
 */
class Monomi_Test_Wpdb {
	public $prefix = 'wp_';
	public $queries = array();
	public function prepare( $query, ...$args ) {
		return vsprintf( str_replace( array( '%s', '%d' ), array( "'%s'", '%d' ), $query ), $args );
	}
	public function get_var( $query ) {
		$this->queries[] = $query;
		return '1';
	}
}
$GLOBALS['wpdb'] = new Monomi_Test_Wpdb();

function get_bloginfo( $show = '' ) {
	return 'version' === $show ? '7.1.5' : '';
}
