<?php
/**
 * WordPress stand-ins for the Sales, Networks and Content unit tests.
 *
 * Every function and class is declared only when it does not exist yet, so another area's stubs can define
 * the same names. The tests that use these only rely on behaviour every sensible stand-in shares.
 */

declare( strict_types=1 );

namespace {

	if ( ! class_exists( 'WP_Error' ) ) {
		class WP_Error { // phpcs:ignore

			/** @var string */
			private $code;

			/** @var string */
			private $message;

			/** @var mixed */
			private $data;

			public function __construct( $code = '', $message = '', $data = '' ) {
				$this->code    = (string) $code;
				$this->message = (string) $message;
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

	if ( ! function_exists( 'sanitize_key' ) ) {
		function sanitize_key( $key ) { // phpcs:ignore
			return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
		}
	}

	if ( ! function_exists( 'absint' ) ) {
		function absint( $value ) { // phpcs:ignore
			return abs( (int) $value );
		}
	}

	if ( ! function_exists( 'sanitize_text_field' ) ) {
		function sanitize_text_field( $value ) { // phpcs:ignore
			return trim( strip_tags( (string) $value ) );
		}
	}

	if ( ! function_exists( 'sanitize_textarea_field' ) ) {
		function sanitize_textarea_field( $value ) { // phpcs:ignore
			return trim( strip_tags( (string) $value ) );
		}
	}

	if ( ! function_exists( 'wp_timezone' ) ) {
		function wp_timezone() { // phpcs:ignore
			return new DateTimeZone( 'UTC' );
		}
	}

	if ( ! function_exists( 'wp_generate_uuid4' ) ) {
		function wp_generate_uuid4() { // phpcs:ignore
			return sprintf( '%08x-%04x-4%03x-8%03x-%012x', random_int( 0, 0xffffffff ), random_int( 0, 0xffff ), random_int( 0, 0xfff ), random_int( 0, 0xfff ), random_int( 0, 0xffffffffffff ) );
		}
	}

	if ( ! function_exists( 'wp_parse_url' ) ) {
		function wp_parse_url( $url, $component = -1 ) { // phpcs:ignore
			return parse_url( (string) $url, $component );
		}
	}

	if ( ! function_exists( 'esc_url_raw' ) ) {
		function esc_url_raw( $url, $protocols = null ) { // phpcs:ignore
			$url = trim( (string) $url );

			if ( preg_match( '#^([a-z][a-z0-9+.\-]*):#i', $url, $m ) ) {
				$allowed = $protocols ?: array( 'http', 'https', 'ftp', 'mailto' );

				return in_array( strtolower( $m[1] ), $allowed, true ) ? $url : '';
			}

			return $url;
		}
	}
}
