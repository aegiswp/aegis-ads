<?php
/**
 * Ad Packages block: the rate card on a media kit page.
 *
 * The rest of the page stays editable. This block only lists packages.
 *
 * @package Aegis\Ads\Sales
 */

declare( strict_types=1 );

namespace Aegis\Ads\Sales;

use Aegis\Ads\Ads\Ad;
use function add_action;
use function apply_filters;
use function esc_html__;
use function has_block;
use function is_singular;
use function wp_enqueue_style;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Server-rendered list of packages for sale.
 */
final class Catalog {

	/**
	 * Load the stylesheet when the block is on the page.
	 */
	public static function init(): void {
		add_action( 'wp_enqueue_scripts', array( self::class, 'assets' ) );
	}

	/**
	 * Enqueue the front stylesheet for the rate card.
	 */
	public static function assets(): void {
		if ( is_singular() && has_block( 'aegis-ads/packages' ) ) {
			wp_enqueue_style( 'aegis-ads' );
		}
	}

	/**
	 * Render the block. Aegis Pro supplies the rate card.
	 *
	 * @param array<string, mixed> $attributes Block attributes. Unused.
	 * @param string               $content    Inner content. Unused.
	 */
	public static function render( array $attributes = array(), string $content = '' ): string {
		unset( $attributes, $content );

		$fallback = '<div class="aegis-packages"><p>' . esc_html__( 'Ad packages are part of Aegis Pro.', 'aegis-ads' ) . '</p></div>';

		/**
		 * Filters what the Ad Packages block shows.
		 *
		 * @param string $html Markup.
		 */
		return (string) apply_filters( 'aegis_ads_packages_html', $fallback );
	}
}
