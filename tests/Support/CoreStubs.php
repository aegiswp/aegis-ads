<?php
/**
 * Stubs for the Core unit tests: settings, Looker token, uninstall list, GitHub updater.
 *
 * Everything is guarded, so another suite's stubs (or WordPress itself) win when they exist. State lives in
 * CoreState; call CoreState::reset() in setUp().
 */

declare( strict_types=1 );

namespace Aegis\Ads {

	if ( ! defined( 'Aegis\Ads\DIR' ) ) {
		define( 'Aegis\Ads\DIR', dirname( __DIR__, 2 ) . DIRECTORY_SEPARATOR );
	}

	if ( ! defined( 'Aegis\Ads\FILE' ) ) {
		define( 'Aegis\Ads\FILE', dirname( __DIR__, 2 ) . DIRECTORY_SEPARATOR . 'aegis-ads.php' );
	}

	if ( ! defined( 'Aegis\Ads\VERSION' ) ) {
		define( 'Aegis\Ads\VERSION', '1.0.0' );
	}

	if ( ! defined( 'Aegis\Ads\PLUGIN_URL' ) ) {
		define( 'Aegis\Ads\PLUGIN_URL', 'https://www.atmostfear-entertainment.com/aegis/plugin/' );
	}
}

namespace AegisAds\Tests\Support {

	/**
	 * State behind the stubs below.
	 */
	final class CoreState {

		/** @var array<string, mixed> Options, by name. */
		public static array $options = array();

		/** @var array<string, mixed> Site transients, by name. */
		public static array $site_transients = array();

		/** @var bool Whether the Secrets stand-in really encrypts; false mimics a host without libsodium. */
		public static bool $encrypt_works = true;

		/** @var int Counter behind wp_generate_password(), so every generated token differs. */
		public static int $passwords = 0;

		/** @var array<int, array{url: string, args: array}> Requests made through wp_remote_get() / wp_safe_remote_get(). */
		public static array $requests = array();

		/** @var array<string, array{code: int, body: string}> Canned responses by URL; the '*' entry answers anything else. */
		public static array $responses = array();

		/** @var array<int, string> Files removed by wp_delete_file(). */
		public static array $deleted_files = array();

		/** @var string Contents download_url() puts in the file it returns. */
		public static string $download_contents = '';

		public static function reset(): void {
			self::$options           = array();
			self::$site_transients   = array();
			self::$encrypt_works     = true;
			self::$passwords         = 0;
			self::$requests          = array();
			self::$responses         = array();
			self::$deleted_files     = array();
			self::$download_contents = '';
		}
	}
}

namespace Aegis\Plugin\Integrations {

	use AegisAds\Tests\Support\CoreState;

	if ( ! class_exists( Secrets::class ) ) {
		/**
		 * Stand-in for Aegis Dash's secret helper: a reversible prefix, or no encryption at all when CoreState says so.
		 */
		final class Secrets {

			public const ENCRYPTED_PREFIX = 'aegis-enc:v1:';

			public static function mask( string $value, int $visible = 0 ): string {
				unset( $visible );

				return '' === $value ? '' : str_repeat( '•', 12 );
			}

			public static function is_encrypted( string $value ): bool {
				return str_starts_with( $value, self::ENCRYPTED_PREFIX );
			}

			public static function encrypt( string $value ): string {
				if ( '' === $value || self::is_encrypted( $value ) || ! CoreState::$encrypt_works ) {
					return $value;
				}

				return self::ENCRYPTED_PREFIX . base64_encode( strrev( $value ) );
			}

			public static function decrypt( string $value ): string {
				return self::is_encrypted( $value ) ? strrev( (string) base64_decode( substr( $value, strlen( self::ENCRYPTED_PREFIX ) ) ) ) : $value;
			}
		}
	}
}

namespace {

	use AegisAds\Tests\Support\CoreState;

	foreach ( array( 'HOUR_IN_SECONDS' => 3600, 'MINUTE_IN_SECONDS' => 60 ) as $aegis_ads_const => $aegis_ads_value ) {
		if ( ! defined( $aegis_ads_const ) ) {
			define( $aegis_ads_const, $aegis_ads_value );
		}
	}

	if ( ! class_exists( 'WP_Error' ) ) {
		class WP_Error { // phpcs:ignore
			public function __construct( public string $code = '', public string $message = '', public $data = '' ) {}

			public function get_error_code(): string {
				return $this->code;
			}
		}
	}

	if ( ! function_exists( 'absint' ) ) {
		function absint( $value ) { // phpcs:ignore
			return abs( (int) $value );
		}
	}

	if ( ! function_exists( 'sanitize_key' ) ) {
		function sanitize_key( $key ) { // phpcs:ignore
			return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
		}
	}

	if ( ! function_exists( 'sanitize_text_field' ) ) {
		function sanitize_text_field( $text ) { // phpcs:ignore
			return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $text ) ) );
		}
	}

	if ( ! function_exists( 'sanitize_textarea_field' ) ) {
		function sanitize_textarea_field( $text ) { // phpcs:ignore
			return trim( strip_tags( (string) $text ) );
		}
	}

	if ( ! function_exists( 'sanitize_email' ) ) {
		function sanitize_email( $email ) { // phpcs:ignore
			$email = trim( (string) $email );

			return false !== filter_var( $email, FILTER_VALIDATE_EMAIL ) ? $email : '';
		}
	}

	if ( ! function_exists( 'get_current_user_id' ) ) {
		function get_current_user_id() { // phpcs:ignore
			return 1;
		}
	}

	if ( ! function_exists( 'wp_date' ) ) {
		function wp_date( $format, $timestamp = null ) { // phpcs:ignore
			return gmdate( (string) $format, (int) ( $timestamp ?? time() ) );
		}
	}

	if ( ! function_exists( 'get_option' ) ) {
		function get_option( $name, $default = false ) { // phpcs:ignore
			return array_key_exists( $name, CoreState::$options ) ? CoreState::$options[ $name ] : $default;
		}
	}

	if ( ! function_exists( 'update_option' ) ) {
		function update_option( $name, $value, $autoload = null ) { // phpcs:ignore
			CoreState::$options[ $name ] = $value;

			return true;
		}
	}

	if ( ! function_exists( 'wp_generate_password' ) ) {
		function wp_generate_password( $length = 12, $special = true ) { // phpcs:ignore
			return substr( str_pad( 'tok' . ( ++CoreState::$passwords ) . 'x', (int) $length, 'a' ), 0, (int) $length );
		}
	}

	if ( ! function_exists( 'wp_parse_url' ) ) {
		function wp_parse_url( $url, $component = -1 ) { // phpcs:ignore
			return parse_url( (string) $url, $component );
		}
	}

	if ( ! function_exists( 'get_site_transient' ) ) {
		function get_site_transient( $name ) { // phpcs:ignore
			return CoreState::$site_transients[ $name ] ?? false;
		}
	}

	if ( ! function_exists( 'set_site_transient' ) ) {
		function set_site_transient( $name, $value, $expiration = 0 ) { // phpcs:ignore
			CoreState::$site_transients[ $name ] = $value;

			return true;
		}
	}

	if ( ! function_exists( 'delete_site_transient' ) ) {
		function delete_site_transient( $name ) { // phpcs:ignore
			unset( CoreState::$site_transients[ $name ] );

			return true;
		}
	}

	if ( ! function_exists( 'is_wp_error' ) ) {
		function is_wp_error( $thing ) { // phpcs:ignore
			return $thing instanceof WP_Error;
		}
	}

	if ( ! function_exists( 'aegis_ads_test_http' ) ) {
		/**
		 * Record a request and answer it from CoreState::$responses.
		 *
		 * @return array{code: int, body: string}|WP_Error
		 */
		function aegis_ads_test_http( string $url, array $args ) {
			CoreState::$requests[] = array(
				'url'  => $url,
				'args' => $args,
			);

			return CoreState::$responses[ $url ] ?? CoreState::$responses['*'] ?? new WP_Error( 'http', 'no canned response' );
		}
	}

	if ( ! function_exists( 'wp_remote_get' ) ) {
		function wp_remote_get( $url, $args = array() ) { // phpcs:ignore
			return aegis_ads_test_http( (string) $url, (array) $args );
		}
	}

	if ( ! function_exists( 'wp_safe_remote_get' ) ) {
		function wp_safe_remote_get( $url, $args = array() ) { // phpcs:ignore
			return aegis_ads_test_http( (string) $url, (array) $args );
		}
	}

	if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
		function wp_remote_retrieve_response_code( $response ) { // phpcs:ignore
			return is_array( $response ) ? $response['code'] : '';
		}
	}

	if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
		function wp_remote_retrieve_body( $response ) { // phpcs:ignore
			return is_array( $response ) ? $response['body'] : '';
		}
	}

	if ( ! function_exists( 'download_url' ) ) {
		function download_url( $url ) { // phpcs:ignore
			$file = tempnam( sys_get_temp_dir(), 'aegis-ads-test' );
			file_put_contents( $file, CoreState::$download_contents );

			return $file;
		}
	}

	if ( ! function_exists( 'wp_delete_file' ) ) {
		function wp_delete_file( $file ) { // phpcs:ignore
			CoreState::$deleted_files[] = (string) $file;
			@unlink( (string) $file ); // phpcs:ignore

			return true;
		}
	}

	if ( ! function_exists( 'wpautop' ) ) {
		function wpautop( $text ) { // phpcs:ignore
			return '<p>' . $text . '</p>';
		}
	}

	if ( ! function_exists( 'rest_ensure_response' ) ) {
		function rest_ensure_response( $response ) { // phpcs:ignore
			return $response;
		}
	}
}
