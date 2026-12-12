<?php
/**
 * Click a spot on the public site to set where a placement goes.
 *
 * @package Aegis\Ads\Placements
 */

declare( strict_types=1 );

namespace Aegis\Ads\Placements;

use Aegis\Ads\Ads\Capabilities;
use Aegis\Ads\Frontend\Assets;
use function __;
use function add_action;
use function current_user_can;
use function plugins_url;
use function rest_url;
use function sanitize_key;
use function wp_add_inline_script;
use function wp_create_nonce;
use function wp_enqueue_script;
use function wp_json_encode;
use function wp_register_script;
use function wp_unslash;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Front-end placer for people who can manage ads. Open with ?aegis_place={placement id}.
 */
final class Placer {

	/**
	 * Register hooks.
	 */
	public function init(): void {
		add_action( 'wp_enqueue_scripts', array( $this, 'assets' ) );
	}

	/**
	 * Load the placer script for a manager who opened the page with ?aegis_place=.
	 */
	public function assets(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a logged-in manager opening the placer.
		$id = isset( $_GET['aegis_place'] ) ? sanitize_key( wp_unslash( (string) $_GET['aegis_place'] ) ) : '';

		if ( $id === '' || ! current_user_can( Capabilities::CAP ) ) {
			return;
		}

		$placement = Placements::get( $id );

		// Parallax lives inside the post content, so it gets no theme locations.
		$parallax = ( $placement['type'] ?? '' ) === 'parallax';

		wp_register_script( 'aegis-ads-placer', false, array(), '1.0.0', true );
		wp_enqueue_script( 'aegis-ads-placer' );
		wp_add_inline_script(
			'aegis-ads-placer',
			'window.aegisAdsPlace = ' . wp_json_encode(
				array(
					'id'      => $id,
					'found'   => $placement !== null,
					'name'    => $placement['name'] ?? '',
					'rest'    => rest_url( 'aegis-ads/v1/place' ),
					'nonce'   => wp_create_nonce( 'wp_rest' ),
					'missing' => __( 'Save this placement in Ads Manager, then open this page again.', 'aegis-ads' ),
					'hint'    => $parallax
						? __( 'Click a paragraph, heading, or image in a post to put the ad there.', 'aegis-ads' )
						: __( 'Click a paragraph, heading, or image to put the ad there. Or choose a theme location below.', 'aegis-ads' ),
					'outside' => __( 'Click a paragraph, heading, or image in the post content, not nested in another block.', 'aegis-ads' ),
					'saved'   => __( 'Saved. This placement now uses that spot.', 'aegis-ads' ),
					'hooks'   => $parallax ? array() : array(
						'aegis_before_header'  => __( 'Above the header', 'aegis-ads' ),
						'aegis_after_header'   => __( 'Below the header', 'aegis-ads' ),
						'aegis_before_content' => __( 'Above the content', 'aegis-ads' ),
						'aegis_after_content'  => __( 'Below the content', 'aegis-ads' ),
						'aegis_before_footer'  => __( 'Above the footer', 'aegis-ads' ),
					),
				)
			) . ';',
			'before'
		);
		wp_enqueue_script(
			'aegis-ads-placer-ui',
			plugins_url( 'assets/js/placer.js', \Aegis\Ads\FILE ),
			array( 'aegis-ads-placer' ),
			Assets::version( 'assets/js/placer.js' ),
			true
		);
	}
}
