<?php
/**
 * Stand-ins for the serving tests: ads, renderer, placements engine, cloak, suppression, serving-side Pro.
 *
 * State the code under test reads lives in ServingState (call reset() in setUp()). Functions that the tests must
 * steer (current user, posts, meta, options, the request) are defined inside the plugin's own namespaces, where an
 * unqualified call finds them before a global one. Pure helpers are global and guarded, so another suite's
 * versions (or WordPress) win when they exist.
 */

declare( strict_types=1 );

namespace AegisAds\Tests\Support {

	use Aegis\Ads\Ads\Ad;
	use Aegis\Ads\Ads\Renderer;
	use Aegis\Ads\Frontend\Suppression;
	use Aegis\Ads\Networks\Networks;
	use Aegis\Ads\Placements\Placements;
	use Aegis\Ads\Settings;
	use ReflectionProperty;

	/**
	 * Thrown by the wp_redirect() stand-in in place of the real exit.
	 */
	final class ServingRedirect extends \RuntimeException {

		public function __construct( public readonly string $url ) {
			parent::__construct( 'redirect: ' . $url );
		}
	}

	/**
	 * Thrown by the wp_die() stand-in.
	 */
	final class ServingDie extends \RuntimeException {
	}

	/**
	 * A $wpdb that records what Stats::record() would write.
	 */
	final class ServingWpdb {

		public string $prefix = 'wp_';

		public string $posts = 'wp_posts';

		/** @var list<string> */
		public array $queries = array();

		public function prepare( string $query, ...$args ): string {
			return $query;
		}

		public function query( string $query ): int {
			$this->queries[] = $query;

			return 1;
		}
	}

	/**
	 * State behind the stand-ins.
	 */
	final class ServingState {

		/** @var array<string, bool> Capabilities of the current user. */
		public static array $caps = array();

		public static bool $multisite = false;

		public static bool $super_admin = false;

		/** @var array<int, array<string, mixed>> Posts by ID: post_type, post_status, post_title, post_content. */
		public static array $posts = array();

		/** @var array<int, array<string, mixed>> Post meta by post ID and key. */
		public static array $meta = array();

		/** @var array<string, mixed> */
		public static array $options = array();

		/** @var array<string, mixed> Conditional tags and ids of the current request. */
		public static array $request = array();

		/** @var list<array{type: string, key: string, args: array<string, mixed>}> */
		public static array $registered_meta = array();

		/** @var list<string> wp_redirect() targets that were reached. */
		public static array $redirects = array();

		public static function reset(): void {
			self::$caps            = array();
			self::$multisite       = false;
			self::$super_admin     = false;
			self::$posts           = array();
			self::$meta            = array();
			self::$options         = array();
			self::$registered_meta = array();
			self::$redirects       = array();
			self::$request         = array(
				'feed'      => false,
				'singular'  => true,
				'logged_in' => false,
				'post_id'   => 1,
			);

			unset( $_GET['aegis_go'], $GLOBALS['aegis_ads_test_runs'], $GLOBALS['wpdb'] );
			$_SERVER['REQUEST_URI'] = '/';

			( new ReflectionProperty( Settings::class, 'cache' ) )->setValue( null, array_merge( Settings::defaults(), array( 'label' => '0' ) ) );
			( new ReflectionProperty( Suppression::class, 'allowed' ) )->setValue( null, true );
			( new ReflectionProperty( Networks::class, 'cache' ) )->setValue( null, array() );
			( new ReflectionProperty( Placements::class, 'cache' ) )->setValue( null, null );
			( new ReflectionProperty( Ad::class, 'cache' ) )->setValue( null, array() );
			( new ReflectionProperty( Renderer::class, 'shown' ) )->setValue( null, array() );
			( new ReflectionProperty( Renderer::class, 'campaigns' ) )->setValue( null, array() );
			( new ReflectionProperty( Renderer::class, 'slot' ) )->setValue( null, 0 );
		}

		/**
		 * Store an ad post the way the plugin saves it: post fields plus the settings JSON.
		 *
		 * @param int                  $id       Post ID.
		 * @param array<string, mixed> $settings Ad settings.
		 * @param string               $status   Post status.
		 */
		public static function ad( int $id, array $settings, string $status = 'publish' ): void {
			self::$posts[ $id ]                    = array(
				'post_type'    => 'aegis_ad',
				'post_status'  => $status,
				'post_title'   => 'Ad ' . $id,
				'post_content' => '',
			);
			self::$meta[ $id ][ Ad::META ]         = (string) json_encode( $settings );
			( new ReflectionProperty( Ad::class, 'cache' ) )->setValue( null, array() );
		}

		/**
		 * Placements as the engine sees them (what Placements::all() returns).
		 *
		 * @param list<array<string, mixed>> $placements Raw placements, sanitized here.
		 */
		public static function placements( array $placements ): void {
			$list = array();

			foreach ( $placements as $raw ) {
				$list[] = Placements::sanitize( $raw );
			}

			( new ReflectionProperty( Placements::class, 'cache' ) )->setValue( null, $list );
		}
	}
}

namespace AegisAds\Tests\Support {

	use AegisTests\Framework\Wp;
	use PHPUnit\Framework\TestCase;

	/**
	 * Resets the shared state before each serving test.
	 */
	abstract class ServingTestCase extends TestCase {

		protected function setUp(): void {
			parent::setUp();
			Wp::reset();
			ServingState::reset();
		}

		protected function tearDown(): void {
			ServingState::reset();
			Wp::reset();
			parent::tearDown();
		}
	}
}

namespace Aegis\Ads\Ads {

	use AegisAds\Tests\Support\ServingState;

	if ( ! function_exists( __NAMESPACE__ . '\\current_user_can' ) ) {
		function current_user_can( $capability, ...$args ) { // phpcs:ignore
			return ! empty( ServingState::$caps[ $capability ] );
		}

		function is_multisite() { // phpcs:ignore
			return ServingState::$multisite;
		}

		function is_super_admin() { // phpcs:ignore
			return ServingState::$super_admin;
		}

		function get_post( $id ) { // phpcs:ignore
			$id = (int) $id;

			return isset( ServingState::$posts[ $id ] ) ? (object) ( array( 'ID' => $id ) + ServingState::$posts[ $id ] ) : null;
		}

		function get_post_meta( $id, $key, $single = false ) { // phpcs:ignore
			return ServingState::$meta[ (int) $id ][ $key ] ?? '';
		}

		/** Like WordPress: unslash, run the registered sanitize callback of the REST meta, store. */
		function update_post_meta( $id, $key, $value ) { // phpcs:ignore
			$value = stripslashes( (string) $value );

			if ( $key === Ad::META ) {
				$value = Ad::sanitize_meta( $value );
			}

			ServingState::$meta[ (int) $id ][ $key ] = $value;

			return true;
		}

		function wp_get_attachment_image_src( $id, $size = 'full' ) { // phpcs:ignore
			return false;
		}
	}
}

namespace Aegis\Ads\Networks {

	use AegisAds\Tests\Support\ServingState;

	if ( ! function_exists( __NAMESPACE__ . '\\current_user_can' ) ) {
		function current_user_can( $capability, ...$args ) { // phpcs:ignore
			return ! empty( ServingState::$caps[ $capability ] );
		}
	}
}

namespace Aegis\Ads\Placements {

	use AegisAds\Tests\Support\ServingState;

	if ( ! function_exists( __NAMESPACE__ . '\\is_feed' ) ) {
		function is_feed() { // phpcs:ignore
			return (bool) ServingState::$request['feed'];
		}

		function is_singular() { // phpcs:ignore
			return (bool) ServingState::$request['singular'];
		}

		function is_user_logged_in() { // phpcs:ignore
			return (bool) ServingState::$request['logged_in'];
		}

		function get_the_ID() { // phpcs:ignore
			return ServingState::$request['post_id'];
		}

		function get_queried_object_id() { // phpcs:ignore
			return ServingState::$request['post_id'];
		}

		function doing_filter( $hook = null ) { // phpcs:ignore
			return false;
		}

		function get_post_meta( $id, $key, $single = false ) { // phpcs:ignore
			return ServingState::$meta[ (int) $id ][ $key ] ?? '';
		}

		function get_post_type( $id = null ) { // phpcs:ignore
			return ServingState::$posts[ (int) $id ]['post_type'] ?? 'post';
		}

		function get_option( $name, $default = false ) { // phpcs:ignore
			return array_key_exists( $name, ServingState::$options ) ? ServingState::$options[ $name ] : $default;
		}

		function update_option( $name, $value, $autoload = null ) { // phpcs:ignore
			ServingState::$options[ $name ] = $value;

			return true;
		}
	}
}

namespace Aegis\Ads\Frontend {

	use AegisAds\Tests\Support\ServingState;

	if ( ! function_exists( __NAMESPACE__ . '\\get_post_meta' ) ) {
		function get_post_meta( $id, $key, $single = false ) { // phpcs:ignore
			return ServingState::$meta[ (int) $id ][ $key ] ?? '';
		}

		function get_post_type( $id = null ) { // phpcs:ignore
			return ServingState::$posts[ (int) $id ]['post_type'] ?? 'post';
		}
	}
}

namespace {

	use AegisAds\Tests\Support\ServingDie;
	use AegisAds\Tests\Support\ServingRedirect;
	use AegisAds\Tests\Support\ServingState;

	if ( ! function_exists( 'in_the_loop' ) ) {
		function in_the_loop() { // phpcs:ignore
			return true;
		}
	}

	if ( ! function_exists( 'absint' ) ) {
		function absint( $value ) { // phpcs:ignore
			return abs( (int) $value );
		}
	}

	if ( ! function_exists( 'esc_attr' ) ) {
		function esc_attr( $text ) { // phpcs:ignore
			return htmlspecialchars( (string) $text, ENT_QUOTES );
		}
	}

	if ( ! function_exists( 'esc_attr__' ) ) {
		function esc_attr__( $text, $domain = 'default' ) { // phpcs:ignore
			return htmlspecialchars( (string) $text, ENT_QUOTES );
		}
	}

	if ( ! function_exists( 'esc_url' ) ) {
		function esc_url( $url ) { // phpcs:ignore
			return htmlspecialchars( (string) $url, ENT_QUOTES );
		}
	}

	if ( ! function_exists( 'esc_url_raw' ) ) {
		function esc_url_raw( $url ) { // phpcs:ignore
			return preg_match( '#^https?://#i', (string) $url ) ? (string) $url : '';
		}
	}

	if ( ! function_exists( 'sanitize_text_field' ) ) {
		function sanitize_text_field( $text ) { // phpcs:ignore
			return trim( strip_tags( (string) $text ) );
		}
	}

	if ( ! function_exists( 'sanitize_textarea_field' ) ) {
		function sanitize_textarea_field( $text ) { // phpcs:ignore
			return trim( strip_tags( (string) $text ) );
		}
	}

	if ( ! function_exists( 'sanitize_key' ) ) {
		function sanitize_key( $key ) { // phpcs:ignore
			return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
		}
	}

	if ( ! function_exists( 'sanitize_html_class' ) ) {
		function sanitize_html_class( $class ) { // phpcs:ignore
			return preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $class );
		}
	}

	if ( ! function_exists( 'wp_strip_all_tags' ) ) {
		function wp_strip_all_tags( $text ) { // phpcs:ignore
			return trim( strip_tags( (string) $text ) );
		}
	}

	if ( ! function_exists( 'wp_slash' ) ) {
		function wp_slash( $value ) { // phpcs:ignore
			return addslashes( (string) $value );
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

	if ( ! function_exists( 'add_query_arg' ) ) {
		/** Sets or replaces one query argument, keeping the fragment. */
		function add_query_arg( $key, $value, $url ) { // phpcs:ignore
			$fragment = '';

			if ( str_contains( $url, '#' ) ) {
				[ $url, $fragment ] = explode( '#', $url, 2 );
				$fragment           = '#' . $fragment;
			}

			$base  = strstr( $url, '?', true );
			$base  = $base === false ? $url : $base;
			$query = (string) parse_url( $url, PHP_URL_QUERY );

			parse_str( $query, $args );
			$args[ $key ] = $value;

			return $base . '?' . http_build_query( $args ) . $fragment;
		}
	}

	if ( ! function_exists( 'home_url' ) ) {
		function home_url( $path = '' ) { // phpcs:ignore
			return 'https://example.test' . $path;
		}
	}

	if ( ! function_exists( 'do_action' ) ) {
		function do_action( $tag, ...$args ) { // phpcs:ignore
		}
	}

	if ( ! function_exists( 'do_blocks' ) ) {
		function do_blocks( $content ) { // phpcs:ignore
			return (string) $content;
		}
	}

	if ( ! function_exists( 'wp_get_attachment_image' ) ) {
		function wp_get_attachment_image( $id, $size = 'full', $icon = false, $attr = '' ) { // phpcs:ignore
			return '<img src="attachment-' . (int) $id . '.jpg" alt="">';
		}
	}

	if ( ! function_exists( 'wp_http_validate_url' ) ) {
		function wp_http_validate_url( $url ) { // phpcs:ignore
			return preg_match( '#^https?://[^/]+#i', (string) $url ) ? $url : false;
		}
	}

	if ( ! function_exists( 'wp_generate_uuid4' ) ) {
		function wp_generate_uuid4() { // phpcs:ignore
			return 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee';
		}
	}

	if ( ! function_exists( 'nocache_headers' ) ) {
		function nocache_headers() { // phpcs:ignore
		}
	}

	if ( ! function_exists( 'status_header' ) ) {
		function status_header( $code ) { // phpcs:ignore
		}
	}

	if ( ! function_exists( 'wp_die' ) ) {
		function wp_die( $message = '', $title = '', $args = array() ) { // phpcs:ignore
			throw new ServingDie( (string) $message );
		}
	}

	if ( ! function_exists( 'wp_redirect' ) ) {
		function wp_redirect( $url, $status = 302 ) { // phpcs:ignore
			ServingState::$redirects[] = (string) $url;

			throw new ServingRedirect( (string) $url );
		}
	}

	if ( ! function_exists( 'is_admin' ) ) {
		function is_admin() { // phpcs:ignore
			return false;
		}
	}

	if ( ! function_exists( 'wp_script_is' ) ) {
		function wp_script_is( $handle, $status = 'enqueued' ) { // phpcs:ignore
			return true;
		}
	}

	if ( ! function_exists( 'register_post_meta' ) ) {
		function register_post_meta( $type, $key, $args = array() ) { // phpcs:ignore
			ServingState::$registered_meta[] = array(
				'type' => (string) $type,
				'key'  => (string) $key,
				'args' => (array) $args,
			);

			return true;
		}
	}

	if ( ! function_exists( 'get_post_types' ) ) {
		function get_post_types( $args = array() ) { // phpcs:ignore
			return array(
				'post' => 'post',
				'page' => 'page',
			);
		}
	}

	if ( ! function_exists( 'rest_sanitize_boolean' ) ) {
		function rest_sanitize_boolean( $value ) { // phpcs:ignore
			return is_string( $value ) ? ! in_array( strtolower( $value ), array( 'false', '0', '' ), true ) : (bool) $value;
		}
	}
}
