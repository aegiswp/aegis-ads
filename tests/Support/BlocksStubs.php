<?php
/**
 * Stubs for the Blocks and Patterns unit tests.
 *
 * Everything is guarded, so another suite's stubs (or WordPress itself) win when they exist. The WordPress
 * function recorders come from the theme's framework bootstrap.
 */

declare( strict_types=1 );

namespace Aegis\Ads {

	if ( ! defined( 'Aegis\Ads\DIR' ) ) {
		define( 'Aegis\Ads\DIR', dirname( __DIR__, 2 ) . DIRECTORY_SEPARATOR );
	}

	if ( ! defined( 'Aegis\Ads\FILE' ) ) {
		define( 'Aegis\Ads\FILE', dirname( __DIR__, 2 ) . DIRECTORY_SEPARATOR . 'aegis-ads.php' );
	}
}

namespace AegisAds\Tests\Support {

	use Aegis\Ads\Frontend\Suppression;
	use Aegis\Ads\Settings;
	use ReflectionProperty;

	/**
	 * Control over the static caches the Ad Slot render path reads, and a recorder for registered patterns.
	 */
	final class BlocksState {

		/** @var array<string, array<string, mixed>> Patterns passed to register_block_pattern(), by slug. */
		public static array $patterns = array();

		/**
		 * Make the render path see these settings and allow ads on the request.
		 *
		 * @param array<string, mixed> $settings Settings overrides.
		 */
		public static function prepare( array $settings = array() ): void {
			( new ReflectionProperty( Settings::class, 'cache' ) )->setValue( null, array_merge( Settings::defaults(), $settings ) );
			( new ReflectionProperty( Suppression::class, 'allowed' ) )->setValue( null, true );
		}

		/**
		 * Forget everything prepare() set and any recorded patterns.
		 */
		public static function reset(): void {
			( new ReflectionProperty( Settings::class, 'cache' ) )->setValue( null, null );
			( new ReflectionProperty( Suppression::class, 'allowed' ) )->setValue( null, null );
			self::$patterns = array();
		}
	}
}

namespace {

	use AegisAds\Tests\Support\BlocksState;

	if ( ! function_exists( 'get_block_wrapper_attributes' ) ) {
		/**
		 * Only the class attribute; the block supports would add the rest.
		 *
		 * @param array<string, string> $extra Extra attributes.
		 */
		function get_block_wrapper_attributes( $extra = array() ) { // phpcs:ignore
			return 'class="' . ( $extra['class'] ?? '' ) . '"';
		}
	}

	if ( ! function_exists( 'is_feed' ) ) {
		function is_feed() { // phpcs:ignore
			return false;
		}
	}

	if ( ! function_exists( 'esc_attr' ) ) {
		function esc_attr( $text ) { // phpcs:ignore
			return htmlspecialchars( (string) $text, ENT_QUOTES );
		}
	}

	if ( ! function_exists( 'get_file_data' ) ) {
		/**
		 * Reads "Header: value" lines from the top of a file, as WordPress does.
		 *
		 * @param string               $file    Path.
		 * @param array<string,string> $headers Key => header name.
		 * @return array<string, string>
		 */
		function get_file_data( $file, $headers ) { // phpcs:ignore
			$head   = (string) file_get_contents( $file, false, null, 0, 8192 );
			$result = array();

			foreach ( $headers as $key => $name ) {
				$result[ $key ] = preg_match( '/^[ \t\/*#@]*' . preg_quote( $name, '/' ) . ':(.*)$/mi', $head, $m ) ? trim( $m[1] ) : '';
			}

			return $result;
		}
	}

	if ( ! function_exists( 'register_block_pattern' ) ) {
		function register_block_pattern( $slug, $properties ) { // phpcs:ignore
			BlocksState::$patterns[ $slug ] = $properties;

			return true;
		}
	}

	if ( ! function_exists( 'register_block_pattern_category' ) ) {
		function register_block_pattern_category( $slug, $properties ) { // phpcs:ignore
			return true;
		}
	}
}
