<?php
/**
 * AMP versions of AdSense and Google Ad Manager units.
 *
 * @package Aegis\Ads\Frontend
 */

declare( strict_types=1 );

namespace Aegis\Ads\Frontend;

use Aegis\Ads\Ads\Ad;
use Aegis\Ads\Ads\Renderer;
use Aegis\Ads\Networks\Networks;
use function add_filter;
use function esc_attr;
use function explode;
use function function_exists;
use function preg_replace;
use function preg_split;
use function sprintf;
use function wp_json_encode;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Prints amp-ad markup when the request is an AMP page.
 */
final class Amp {

	/**
	 * Whether this request already printed an AMP unit.
	 *
	 * @var bool
	 */
	private static bool $needed = false;

	/**
	 * Register the component script once a unit asks for it.
	 */
	public static function init(): void {
		add_filter( 'amp_component_scripts', array( self::class, 'component' ) );
	}

	/**
	 * Whether the current request is AMP.
	 */
	public static function is_request(): bool {
		if ( function_exists( 'amp_is_request' ) && amp_is_request() ) {
			return true;
		}

		return function_exists( 'is_amp_endpoint' ) && is_amp_endpoint();
	}

	/**
	 * AdSense or Ad Manager unit, or '' when this network has no AMP form.
	 *
	 * @param array<string, mixed> $ad Ad.
	 */
	public static function unit( array $ad ): string {
		if ( ! self::is_request() ) {
			return '';
		}

		$dims = Ad::slot_dimensions( $ad );
		$unit = (array) $ad['unit'];

		if ( $ad['network'] === 'adsense' ) {
			$client = (string) Networks::get( 'adsense' )['publisher_id'];
			$slot   = preg_replace( '/\D/', '', (string) ( $unit['slot'] ?? '' ) );

			if ( $client === '' || $slot === '' ) {
				return '';
			}

			self::$needed = true;

			return sprintf(
				'<amp-ad width="%1$d" height="%2$d" type="adsense" data-ad-client="%3$s" data-ad-slot="%4$s"></amp-ad>',
				$dims[0],
				$dims[1],
				esc_attr( $client ),
				esc_attr( (string) $slot )
			);
		}

		if ( $ad['network'] === 'gam' ) {
			$path = Renderer::gam_path( $ad );

			if ( $path === '' ) {
				return '';
			}

			self::$needed = true;

			return sprintf(
				'<amp-ad width="%1$d" height="%2$d" type="doubleclick" data-slot="%3$s"%4$s></amp-ad>',
				$dims[0],
				$dims[1],
				esc_attr( $path ),
				self::json_targets( (string) ( $ad['gam_keys'] ?? '' ) )
			);
		}

		return '';
	}

	/**
	 * Build the data-json targeting for an AMP doubleclick unit.
	 *
	 * @param string $lines key=value lines.
	 */
	private static function json_targets( string $lines ): string {
		$targets = array();

		foreach ( preg_split( '/\r\n|\r|\n/', $lines ) ?: array() as $line ) {
			$parts = explode( '=', $line, 2 );

			if ( count( $parts ) === 2 && $parts[0] !== '' ) {
				$targets[ $parts[0] ] = $parts[1];
			}
		}

		if ( ! $targets ) {
			return '';
		}

		return ' data-json="' . esc_attr( (string) wp_json_encode( array( 'targeting' => $targets ) ) ) . '"';
	}

	/**
	 * Ask the AMP plugin for the amp-ad component.
	 *
	 * @param array<string, string> $scripts Scripts.
	 * @return array<string, string>
	 */
	public static function component( array $scripts ): array {
		if ( self::$needed ) {
			$scripts['amp-ad'] = 'https://cdn.ampproject.org/v0/amp-ad-0.1.js';
		}

		return $scripts;
	}
}
