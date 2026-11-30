<?php
/**
 * PHPUnit bootstrap: minimal WordPress stubs for pure unit tests.
 *
 * @package KeepItPeace
 */

define( 'ABSPATH', sys_get_temp_dir() . '/' );
define( 'KEEPITPEACE_VERSION', '0.0.0-test' );
define( 'KEEPITPEACE_API_VERSION', '1.0.0' );
define( 'KEEPITPEACE_EXPORT_SCHEMA_VERSION', '1.0.0' );
define( 'KEEPITPEACE_RULESET_SCHEMA_VERSION', 1 );
define( 'KEEPITPEACE_DIR', dirname( __DIR__ ) . '/' );
define( 'KEEPITPEACE_FILE', KEEPITPEACE_DIR . 'keep-it-peace.php' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'WEEK_IN_SECONDS', 604800 );
define( 'HOUR_IN_SECONDS', 3600 );

require dirname( __DIR__ ) . '/vendor/autoload.php';
require dirname( __DIR__ ) . '/src/Autoloader.php';
\KeepItPeace\Autoloader::register( 'KeepItPeace\\', dirname( __DIR__ ) . '/src/' );

$GLOBALS['kip_test_filters'] = array();

function __( $text, $domain = 'default' ) {
	return $text;
}
function _n( $single, $plural, $number, $domain = 'default' ) {
	return 1 === (int) $number ? $single : $plural;
}
function esc_html__( $text, $domain = 'default' ) {
	return $text;
}
function add_filter( $hook, $callback ) {
	$GLOBALS['kip_test_filters'][ $hook ][] = $callback;
}
function apply_filters( $hook, $value, ...$args ) {
	foreach ( $GLOBALS['kip_test_filters'][ $hook ] ?? array() as $callback ) {
		$value = $callback( $value, ...$args );
	}
	return $value;
}
function do_action( $hook, ...$args ) {
}
function wp_json_encode( $data, $options = 0 ) {
	return json_encode( $data, $options );
}
$GLOBALS['kip_test_options']  = array();
$GLOBALS['kip_test_requests'] = array();

function get_option( $name, $default = false ) {
	return array_key_exists( $name, $GLOBALS['kip_test_options'] ) ? $GLOBALS['kip_test_options'][ $name ] : $default;
}
function update_option( $name, $value, $autoload = null ) {
	$GLOBALS['kip_test_options'][ $name ] = $value;
	return true;
}
function delete_option( $name ) {
	unset( $GLOBALS['kip_test_options'][ $name ] );
	return true;
}
function get_transient( $name ) {
	return false;
}
function set_transient( $name, $value, $expiration = 0 ) {
	return true;
}
function current_time( $type, $gmt = 0 ) {
	return gmdate( 'Y-m-d H:i:s' );
}
function wp_cache_delete( $key, $group = '' ) {
	return true;
}
function has_action( $hook ) {
	return false;
}
function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}
// Outgoing requests are recorded so tests can assert that nothing was sent.
function wp_safe_remote_get( $url, $args = array() ) {
	$GLOBALS['kip_test_requests'][] = array( 'GET', $url );
	return new WP_Error( 'test', 'no network in tests' );
}
function wp_safe_remote_post( $url, $args = array() ) {
	$GLOBALS['kip_test_requests'][] = array( 'POST', $url );
	return new WP_Error( 'test', 'no network in tests' );
}
if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error { // phpcs:ignore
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
}
function wp_parse_url( $url, $component = -1 ) {
	return parse_url( $url, $component );
}
function trailingslashit( $value ) {
	return rtrim( $value, '/\\' ) . '/';
}
function untrailingslashit( $value ) {
	return rtrim( $value, '/\\' );
}
