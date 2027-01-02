<?php
/**
 * Stand-ins for the REST, Insights, Pro reports, and ads.txt unit tests.
 *
 * Everything is guarded, so another suite's stubs (or WordPress itself) win when they exist. The WordPress
 * function recorders (register_rest_route, current_user_can, apply_filters) come from the theme's framework bootstrap.
 */

declare( strict_types=1 );

namespace AegisAds\Tests\Support {

	/**
	 * Controls for the stubs below; reset() before each test.
	 */
	final class RestState {

		public static string $today = '2026-06-15';

		/** @var mixed Return value of wp_delete_term(). */
		public static $term_result = true;

		/** @var list<array<string, mixed>> Rows get_results() returns for a "GROUP BY {column}" query, keyed by column. */
		public static array $grouped = array();

		public static int $blocked = 0;

		/** @var array<string, mixed> Options written by update_option(). */
		public static array $options = array();

		/** @var list<string> Every query the fake $wpdb saw. */
		public static array $queries = array();

		public static function reset(): void {
			self::$today       = '2026-06-15';
			self::$term_result = true;
			self::$grouped     = array();
			self::$blocked     = 0;
			self::$options     = array();
			self::$queries     = array();
		}
	}

	/**
	 * Minimal $wpdb: interpolating prepare(), canned results, and a query log.
	 */
	final class FakeWpdb {

		public string $prefix = 'wp_';

		public string $posts = 'wp_posts';

		public function prepare( string $query, ...$args ): string {
			foreach ( $args as $arg ) {
				$query = (string) preg_replace_callback(
					'/%[sdi]/',
					static fn ( array $m ): string => '%i' === $m[0] ? (string) $arg : ( is_int( $arg ) ? (string) $arg : "'" . $arg . "'" ),
					$query,
					1
				);
			}

			return $query;
		}

		/**
		 * @return list<array<string, mixed>>
		 */
		public function get_results( string $query, $output = null ): array {
			RestState::$queries[] = $query;

			if ( preg_match( '/GROUP BY (\w+)/', $query, $m ) ) {
				return RestState::$grouped[ $m[1] ] ?? array();
			}

			return array();
		}

		public function get_var( string $query ) {
			RestState::$queries[] = $query;

			return RestState::$blocked;
		}
	}
}

namespace {

	use AegisAds\Tests\Support\RestState;

	if ( ! defined( 'ARRAY_A' ) ) {
		define( 'ARRAY_A', 'ARRAY_A' );
	}

	if ( ! class_exists( 'WP_Error' ) ) {
		class WP_Error { // phpcs:ignore
			/** @param array<string, mixed> $data */
			public function __construct( public string $code = '', public string $message = '', public $data = array() ) {}

			public function get_error_code(): string {
				return $this->code;
			}

			public function get_error_data() {
				return $this->data;
			}
		}
	}

	if ( ! function_exists( 'is_wp_error' ) ) {
		function is_wp_error( $thing ) { // phpcs:ignore
			return $thing instanceof WP_Error;
		}
	}

	if ( ! function_exists( 'absint' ) ) {
		function absint( $value ) { // phpcs:ignore
			return abs( (int) $value );
		}
	}

	if ( ! function_exists( 'sanitize_key' ) ) {
		function sanitize_key( $key ) { // phpcs:ignore
			return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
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

	if ( ! function_exists( 'wp_unslash' ) ) {
		function wp_unslash( $value ) { // phpcs:ignore
			return is_string( $value ) ? stripslashes( $value ) : $value;
		}
	}

	if ( ! function_exists( 'wp_parse_url' ) ) {
		function wp_parse_url( $url, $component = -1 ) { // phpcs:ignore
			return parse_url( (string) $url, $component );
		}
	}

	if ( ! function_exists( 'home_url' ) ) {
		function home_url( $path = '' ) { // phpcs:ignore
			return 'https://example.test' . $path;
		}
	}

	if ( ! function_exists( 'esc_url_raw' ) ) {
		/** Keeps absolute URLs whose scheme is allowed, like WordPress; anything else becomes an empty string. */
		function esc_url_raw( $url, $protocols = null ) { // phpcs:ignore
			$scheme = strtolower( (string) parse_url( (string) $url, PHP_URL_SCHEME ) );

			return in_array( $scheme, $protocols ?? array( 'http', 'https' ), true ) ? (string) $url : '';
		}
	}

	if ( ! function_exists( 'current_time' ) ) {
		function current_time( $type, $gmt = 0 ) { // phpcs:ignore
			return gmdate( (string) $type, strtotime( RestState::$today ) );
		}
	}

	if ( ! function_exists( 'update_option' ) ) {
		function update_option( $name, $value, $autoload = null ) { // phpcs:ignore
			RestState::$options[ $name ] = $value;

			return true;
		}
	}

	if ( ! function_exists( 'wp_delete_term' ) ) {
		function wp_delete_term( $term, $taxonomy ) { // phpcs:ignore
			return RestState::$term_result;
		}
	}
}
