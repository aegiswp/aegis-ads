<?php
/**
 * Front-end stylesheet, runtime script, and its configuration.
 *
 * @package Aegis\Ads\Frontend
 */

declare( strict_types=1 );

namespace Aegis\Ads\Frontend;

use Aegis\Ads\Ads\PostType;
use Aegis\Ads\Networks\Networks;
use Aegis\Ads\Settings;
use WP_Post;
use function add_action;
use function apply_filters;
use function file_exists;
use function filemtime;
use function get_post;
use function is_404;
use function is_search;
use function is_singular;
use function post_password_required;
use function is_user_logged_in;
use function plugins_url;
use function rest_url;
use function wp_count_posts;
use function wp_enqueue_script;
use function wp_enqueue_style;
use function wp_localize_script;
use function wp_register_script;
use function wp_register_style;
use function wp_script_is;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The ads.js script loads network scripts after consent, fills slots lazily, runs overlays,
 * and reports impressions, viewable impressions, and clicks to Insights.
 */
final class Assets {

	/**
	 * Register hooks.
	 */
	public function init(): void {
		add_action( 'wp_enqueue_scripts', array( $this, 'register' ), 5 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ), 20 );
		add_action( 'enqueue_block_assets', array( $this, 'editor_style' ) );
	}

	/**
	 * Version from file time.
	 *
	 * @param string $path Relative path.
	 */
	public static function version( string $path ): string {
		$file = \Aegis\Ads\DIR . $path;

		return file_exists( $file ) ? (string) filemtime( $file ) : \Aegis\Ads\VERSION;
	}

	/**
	 * Enqueue an admin script by printing its code inline instead of linking the file.
	 *
	 * Many browser ad blockers block any URL that contains "ads" (such as /plugins/aegis-ads/...),
	 * which stops the Ads Manager and the editor panel from loading for those users. Inline code
	 * has no URL to block. Only for admin screens: front-end ad assets are meant to be filterable.
	 *
	 * @param string            $handle    Script handle.
	 * @param string            $relative  File path relative to the plugin folder.
	 * @param array<int,string> $deps      Dependencies.
	 * @param bool              $in_footer Print in the footer.
	 */
	public static function enqueue_inline_script( string $handle, string $relative, array $deps = array(), bool $in_footer = true ): void {
		if ( self::register_inline_script( $handle, $relative, $deps, $in_footer ) ) {
			wp_enqueue_script( $handle );
		}
	}

	/**
	 * Register an admin script as inline code, for handles something else enqueues (a block's editorScript).
	 *
	 * @param string            $handle    Script handle.
	 * @param string            $relative  File path relative to the plugin folder.
	 * @param array<int,string> $deps      Dependencies.
	 * @param bool              $in_footer Print in the footer.
	 * @return bool Whether the file could be read.
	 */
	public static function register_inline_script( string $handle, string $relative, array $deps = array(), bool $in_footer = true ): bool {
		$file = \Aegis\Ads\DIR . $relative;
		$code = is_readable( $file ) ? (string) file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local plugin file.

		if ( $code === '' ) {
			return false;
		}

		wp_register_script( $handle, false, $deps, self::version( $relative ), $in_footer );
		wp_add_inline_script( $handle, $code );

		return true;
	}

	/**
	 * Enqueue an admin stylesheet by printing it inline instead of linking the file.
	 *
	 * @param string            $handle   Style handle.
	 * @param string            $relative File path relative to the plugin folder.
	 * @param array<int,string> $deps     Dependencies.
	 */
	public static function enqueue_inline_style( string $handle, string $relative, array $deps = array() ): void {
		$file = \Aegis\Ads\DIR . $relative;
		$css  = is_readable( $file ) ? (string) file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local plugin file.

		if ( $css === '' ) {
			return;
		}

		wp_register_style( $handle, false, $deps, self::version( $relative ) );
		wp_add_inline_style( $handle, $css );
		wp_enqueue_style( $handle );
	}

	/**
	 * Register the stylesheet and runtime.
	 */
	public function register(): void {
		wp_register_style( 'aegis-ads', plugins_url( 'assets/css/ads.css', \Aegis\Ads\FILE ), array(), self::version( 'assets/css/ads.css' ) );
		wp_register_script(
			'aegis-ads',
			plugins_url( 'assets/js/ads.js', \Aegis\Ads\FILE ),
			array(),
			self::version( 'assets/js/ads.js' ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	/**
	 * Load on the front end while ads are allowed and something can show.
	 */
	public function enqueue(): void {
		if ( ! Suppression::ads_allowed() ) {
			return;
		}

		$counts = wp_count_posts( PostType::POST_TYPE );

		if ( empty( $counts->publish ) && ! Networks::active( 'adsense' ) ) {
			// Pattern-only pages (media kit, creative sections) need the styles but no script.
			if ( self::content_uses_patterns() ) {
				wp_enqueue_style( 'aegis-ads' );
			}

			return;
		}

		wp_enqueue_style( 'aegis-ads' );
		wp_enqueue_script( 'aegis-ads' );
		wp_localize_script( 'aegis-ads', 'aegisAds', self::config() );
	}

	/**
	 * Whether the current singular post holds markup from the plugin's section patterns.
	 */
	private static function content_uses_patterns(): bool {
		$post = is_singular() ? get_post() : null;

		if ( ! $post instanceof \WP_Post ) {
			return false;
		}

		foreach ( array( 'aegis-ad-section', 'aegis-ad-creative', 'aegis-ad-tag', 'aegis-ads-icon-tile' ) as $class_name ) {
			if ( str_contains( $post->post_content, $class_name ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Called whenever an ad is printed, in case the page skipped enqueue().
	 */
	public static function need(): void {
		if ( is_admin() || wp_script_is( 'aegis-ads', 'enqueued' ) || ! wp_script_is( 'aegis-ads', 'registered' ) ) {
			return;
		}

		wp_enqueue_style( 'aegis-ads' );
		wp_enqueue_script( 'aegis-ads' );
		wp_localize_script( 'aegis-ads', 'aegisAds', self::config() );
	}

	/**
	 * Slot and placeholder styles inside the block editor.
	 */
	public function editor_style(): void {
		if ( is_admin() ) {
			wp_enqueue_style( 'aegis-ads', plugins_url( 'assets/css/ads.css', \Aegis\Ads\FILE ), array(), self::version( 'assets/css/ads.css' ) );
		}
	}

	/**
	 * Whether Google's Auto ads may load on this page. AdSense policy asks for no ads on pages without
	 * publisher content, so a 404, search results, and a post asking for its password never get them,
	 * whatever the "no ads on 404" setting says.
	 */
	private static function auto_ads_page(): bool {
		$allowed = self::auto_ads_allowed( is_404(), is_search(), is_singular() && post_password_required() );

		/**
		 * Filters whether Google's Auto ads load on this page.
		 *
		 * @param bool $allowed Whether they load.
		 */
		return (bool) apply_filters( 'aegis_ads_auto_ads_page', $allowed );
	}

	/**
	 * The rule behind auto_ads_page().
	 *
	 * @param bool $not_found Whether this is a 404.
	 * @param bool $search    Whether this is a search results page.
	 * @param bool $locked    Whether this is a post asking for its password.
	 */
	public static function auto_ads_allowed( bool $not_found, bool $search, bool $locked ): bool {
		return ! ( $not_found || $search || $locked );
	}

	/**
	 * Runtime configuration.
	 *
	 * @return array<string, mixed>
	 */
	private static function config(): array {
		$track = Settings::enabled( 'track' ) && ( ! is_user_logged_in() || Settings::enabled( 'track_logged_in' ) );

		$config = array(
			'pro'        => \Aegis\Ads\Plugin::can( 'popup_triggers' ),
			'track'      => $track,
			'trackUrl'   => rest_url( 'aegis-ads/v1/track' ),
			'lazy'       => array(
				'enabled' => Settings::enabled( 'lazy_load' ),
				'fetch'   => (int) Settings::get( 'fetch_margin' ),
				'render'  => (int) Settings::get( 'render_margin' ),
				'mobile'  => (float) Settings::get( 'mobile_scaling' ),
			),
			'collapse'   => Networks::get( 'gam' )['collapse'] !== '0',
			'single'     => Networks::get( 'gam' )['single_request'] !== '0',
			'autoAds'    => Networks::active( 'adsense' ) && Networks::get( 'adsense' )['auto_ads'] === '1' && self::auto_ads_page() ? Networks::get( 'adsense' )['publisher_id'] : '',
			'consent'    => array(
				'mode' => (string) Settings::get( 'consent' ),
				'cmp'  => (string) Settings::get( 'consent_cmp' ),
			),
			'clickFraud' => \Aegis\Ads\Plugin::can( 'click_fraud' ) && Settings::enabled( 'click_fraud' )
				? array(
					'limit' => (int) Settings::get( 'click_fraud_limit' ),
					'hours' => (int) Settings::get( 'click_fraud_hours' ),
				)
				: null,
			'networks'   => Networks::for_frontend(),
			'i18n'       => array(
				'close'    => __( 'Close', 'aegis-ads' ),
				'previous' => __( 'Previous slide', 'aegis-ads' ),
				'next'     => __( 'Next slide', 'aegis-ads' ),
				'slide'    => __( 'Slide', 'aegis-ads' ),
			),
		);

		/**
		 * Filters the front-end runtime configuration (Aegis Pro adds refresh, bidding, and recovery).
		 *
		 * @param array<string, mixed> $config Configuration.
		 */
		return (array) apply_filters( 'aegis_ads_frontend_config', $config );
	}
}
