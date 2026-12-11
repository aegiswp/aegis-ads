<?php
/**
 * Link cloaking: the visible href stays on this site and redirects to the advertiser.
 *
 * @package Aegis\Ads\Frontend
 */

declare( strict_types=1 );

namespace Aegis\Ads\Frontend;

use Aegis\Ads\Ads\Ad;
use Aegis\Ads\Ads\Renderer;
use function absint;
use function add_action;
use function add_query_arg;
use function esc_html__;
use function home_url;
use function nocache_headers;
use function status_header;
use function wp_die;
use function wp_http_validate_url;
use function wp_redirect; // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- The click redirect must leave the site for the advertiser.
use function wp_unslash;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Public redirect for ads that hide their destination.
 */
final class Cloak {

	/**
	 * Register hooks.
	 */
	public function init(): void {
		add_action( 'template_redirect', array( $this, 'redirect' ), 0 );
	}

	/**
	 * Address used as the link href.
	 *
	 * @param int $id Ad ID.
	 */
	public static function url( int $id ): string {
		return add_query_arg( 'aegis_go', $id, home_url( '/' ) );
	}

	/**
	 * The advertiser URL behind a cloaked ad, or '' when the ad is not published, not cloaked, or has no valid http(s) URL.
	 *
	 * @param int $id Ad ID.
	 */
	public static function destination( int $id ): string {
		$ad = $id ? Ad::get( $id ) : null;

		if ( ! $ad || ( $ad['cloak'] ?? '0' ) !== '1' || $ad['status'] !== 'publish' ) {
			return '';
		}

		return (string) wp_http_validate_url( Renderer::affiliate_url( (string) $ad['url'] ) );
	}

	/**
	 * Send the visitor to the advertiser.
	 *
	 * The click is not counted here. ads.js counts it once, when the link is clicked, through the track
	 * endpoint, which applies the tracking setting, the logged-in rule, the bot filter, and the real device.
	 * A request to this address alone (a crawler, a link preview) is therefore never a click.
	 */
	public function redirect(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public ad redirect, the destination is the ad's own URL.
		if ( ! isset( $_GET['aegis_go'] ) ) {
			return;
		}

		$url = self::destination( absint( wp_unslash( (string) $_GET['aegis_go'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public click link; only a published, cloaked ad's saved URL is used.

		if ( $url === '' ) {
			status_header( 404 );
			wp_die( esc_html__( 'Ad not found.', 'aegis-ads' ), '', array( 'response' => 404 ) );
		}

		nocache_headers();
		wp_redirect( $url, 302 ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- the URL is the ad's saved http(s) destination.
		exit;
	}
}
