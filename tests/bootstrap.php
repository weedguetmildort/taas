<?php
/**
 * PHPUnit bootstrap
 *
 * Plugin class files exit unless ABSPATH is defined, so define it before the
 * Composer autoloader can load them. Tests here cover pure logic only;
 * the few WordPress constants and functions that logic touches are stubbed.
 *
 * @package TAAS_Core
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', sys_get_temp_dir() . '/taas-wordpress-stub/' );
}

if ( ! defined( 'ARRAY_A' ) ) {
	// WordPress defines this; repositories pass it to $wpdb reads.
	define( 'ARRAY_A', 'ARRAY_A' );
}

if ( ! function_exists( 'esc_html' ) ) {
	/**
	 * Stand-in for the WordPress escaper, which tests run without.
	 *
	 * @param string $text Text to escape.
	 * @return string
	 */
	function esc_html( $text ) {
		return htmlspecialchars( (string) $text );
	}
}

if ( ! function_exists( '__' ) ) {
	/**
	 * Stand-in for the WordPress translator; returns the text unchanged.
	 *
	 * @param string $text Text to translate.
	 * @return string
	 */
	function __( $text ) {
		return $text;
	}
}

if ( ! function_exists( 'sanitize_key' ) ) {
	/**
	 * Stand-in for the WordPress key sanitizer.
	 *
	 * @param string $key Key to sanitize.
	 * @return string
	 */
	function sanitize_key( $key ) {
		return strtolower( (string) $key );
	}
}

if ( ! function_exists( 'wp_unslash' ) ) {
	/**
	 * Stand-in for the WordPress unslasher; tests pass unslashed values.
	 *
	 * @param mixed $value Value to unslash.
	 * @return mixed
	 */
	function wp_unslash( $value ) {
		return $value;
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	/**
	 * Stand-in for the WordPress error check.
	 *
	 * @param mixed $thing Value to check.
	 * @return bool
	 */
	function is_wp_error( $thing ) {
		return $thing instanceof WP_Error;
	}
}

if ( ! function_exists( 'rest_ensure_response' ) ) {
	/**
	 * Stand-in for the WordPress REST response wrapper.
	 *
	 * @param mixed $response Response so far.
	 * @return mixed
	 */
	function rest_ensure_response( $response ) {
		return $response instanceof WP_Error || $response instanceof WP_REST_Response ? $response : new WP_REST_Response( $response );
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	/**
	 * Stand-in for the WordPress filter runner; no filters are hooked in tests.
	 *
	 * @param string $hook_name Filter name.
	 * @param mixed  $value     Value to filter.
	 * @return mixed
	 */
	function apply_filters( $hook_name, $value ) {
		return $value;
	}
}

if ( ! function_exists( 'wp_delete_file' ) ) {
	/**
	 * Stand-in for the WordPress file deleter.
	 *
	 * @param string $file Path to delete.
	 * @return void
	 */
	function wp_delete_file( $file ) {
		if ( is_file( $file ) ) {
			unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- stands in for wp_delete_file itself.
		}
	}
}

if ( ! function_exists( 'esc_url' ) ) {
	/**
	 * Stand-in for the WordPress URL escaper.
	 *
	 * @param string $url URL to escape.
	 * @return string
	 */
	function esc_url( $url ) {
		return htmlspecialchars( (string) $url, ENT_QUOTES );
	}
}

if ( ! function_exists( 'wp_json_encode' ) ) {
	/**
	 * Stand-in for the WordPress JSON encoder.
	 *
	 * @param mixed $data Value to encode.
	 * @return string|false
	 */
	function wp_json_encode( $data ) {
		return json_encode( $data ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- stands in for wp_json_encode itself.
	}
}

/**
 * Options the get_option() and update_option() stand-ins read and write, reset by tests as needed
 */
$GLOBALS['taas_test_options'] = array();

if ( ! function_exists( 'get_option' ) ) {
	/**
	 * Stand-in for the WordPress option reader, backed by $GLOBALS['taas_test_options'].
	 *
	 * @param string $option        Option name.
	 * @param mixed  $default_value Value when the option is unset.
	 * @return mixed
	 */
	function get_option( $option, $default_value = false ) {
		return $GLOBALS['taas_test_options'][ $option ] ?? $default_value;
	}
}

if ( ! function_exists( 'update_option' ) ) {
	/**
	 * Stand-in for the WordPress option writer, backed by $GLOBALS['taas_test_options'].
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  New value.
	 * @return bool
	 */
	function update_option( $option, $value ) {
		$GLOBALS['taas_test_options'][ $option ] = $value;
		return true;
	}
}

require dirname( __DIR__ ) . '/vendor/autoload.php';
