<?php
/**
 * Template tags for themes, Aegis Hooks, and Aegis Code Snippets.
 *
 * @package Aegis\Ads
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'aegis_ads_ad' ) ) {
	/**
	 * Print an ad, or a group of ads (Aegis Pro).
	 *
	 * Ads still follow the site's suppression rules, so a snippet can call this anywhere.
	 *
	 * @param int|string $ad Ad ID, or "group:{id}".
	 */
	function aegis_ads_ad( $ad ): void {
		echo \Aegis\Ads\Ads\Renderer::for_reference( (string) $ad, 'manual' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built and escaped by the renderer.
	}
}

if ( ! function_exists( 'aegis_ads_get_ad' ) ) {
	/**
	 * Ad markup as a string.
	 *
	 * @param int|string $ad Ad ID, or "group:{id}".
	 */
	function aegis_ads_get_ad( $ad ): string {
		return \Aegis\Ads\Ads\Renderer::for_reference( (string) $ad, 'manual' );
	}
}

if ( ! function_exists( 'aegis_ads_enabled' ) ) {
	/**
	 * Whether ads may show on the current request (suppression rules, sponsored posts, roles).
	 */
	function aegis_ads_enabled(): bool {
		return \Aegis\Ads\Frontend\Suppression::ads_allowed();
	}
}
