<?php
/**
 * Ad Slot, Sponsored By and Ad Packages blocks, the [aegis_ad] shortcode, and the block category.
 *
 * @package Aegis\Ads\Blocks
 */

declare( strict_types=1 );

namespace Aegis\Ads\Blocks;

use Aegis\Ads\Ads\Ad;
use Aegis\Ads\Ads\Renderer;
use Aegis\Ads\Frontend\Assets;
use Aegis\Ads\Frontend\Sponsored;
use Aegis\Ads\Frontend\Suppression;
use Aegis\Ads\Sales\Catalog;
use Aegis\Ads\Settings;
use WP_Block;
use function __;
use function add_action;
use function add_filter;
use function add_shortcode;
use function admin_url;
use function array_diff;
use function current_user_can;
use function esc_html;
use function get_block_wrapper_attributes;
use function plugins_url;
use function str_starts_with;
use function register_block_type;
use function shortcode_atts;
use function wp_localize_script;
use function wp_register_script;
use function wp_set_script_translations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Blocks render on the server, so ad markup can change without block validation errors.
 */
final class Registry {

	/**
	 * Register hooks.
	 */
	public function init(): void {
		add_action( 'init', array( $this, 'register' ), 8 );
		add_filter( 'block_categories_all', array( $this, 'category' ) );
		add_shortcode( 'aegis_ad', array( $this, 'shortcode' ) );
		Catalog::init();
	}

	/**
	 * Aegis Ads category in the inserter.
	 *
	 * @param list<array<string, mixed>> $categories Categories.
	 * @return list<array<string, mixed>>
	 */
	public function category( array $categories ): array {
		$categories[] = array(
			'slug'  => 'aegis-ads',
			'title' => __( 'Ads', 'aegis-ads' ),
			'icon'  => null,
		);

		return $categories;
	}

	/**
	 * Register the editor script and the blocks.
	 */
	public function register(): void {
		// Inline, because ad blockers drop script files under /aegis-ads/ and the blocks then vanish from the editor.
		Assets::register_inline_script( 'aegis-ads-blocks', 'assets/js/blocks.js', array( 'wp-blocks', 'wp-block-editor', 'wp-components', 'wp-element', 'wp-i18n', 'wp-data', 'wp-api-fetch', 'wp-server-side-render' ) );
		wp_set_script_translations( 'aegis-ads-blocks', 'aegis-ads', \Aegis\Ads\DIR . 'languages' );

		$sizes = array();

		foreach ( Ad::sizes() as $value => $label ) {
			$sizes[] = array(
				'value' => (string) $value,
				'label' => $label,
			);
		}

		wp_localize_script(
			'aegis-ads-blocks',
			'aegisAdsBlocks',
			array(
				'sizes'          => $sizes,
				'canManage'      => current_user_can( \Aegis\Ads\Ads\Capabilities::CAP ),
				'adsUrl'         => admin_url( 'admin.php?page=aegis-ads&tab=ads' ),
				'sponsoredLabel' => (string) Settings::get( 'sponsored_label' ),
			)
		);

		// Front-end style handle used by block.json; Assets registers it on wp_enqueue_scripts too.
		wp_register_style( 'aegis-ads', plugins_url( 'assets/css/ads.css', \Aegis\Ads\FILE ), array(), Assets::version( 'assets/css/ads.css' ) );

		register_block_type( \Aegis\Ads\DIR . 'blocks/ad', array( 'render_callback' => array( $this, 'render_ad' ) ) );
		register_block_type( \Aegis\Ads\DIR . 'blocks/sponsor', array( 'render_callback' => array( $this, 'render_sponsor' ) ) );

		register_block_type(
			'aegis-ads/packages',
			array(
				'api_version'     => 3,
				'title'           => __( 'Ad Packages', 'aegis-ads' ),
				'description'     => __( 'A rate card of ad packages for sale. Checkout, tax, and invoices stay in WooCommerce.', 'aegis-ads' ),
				'category'        => 'aegis-ads',
				'icon'            => 'cart',
				'keywords'        => array( 'ads', 'packages', 'woocommerce' ),
				'supports'        => array(
					'html'         => false,
					'align'        => array( 'wide', 'full' ),
					// Has no editor script, so the editor registers it from the server definition.
					'autoRegister' => true,
				),
				'render_callback' => array( Catalog::class, 'render' ),
			)
		);
	}

	/**
	 * Whether the request is the editor's server-side preview (the block-renderer route used by ServerSideRender).
	 */
	private static function is_editor_preview(): bool {
		if ( ! defined( 'REST_REQUEST' ) || ! REST_REQUEST ) {
			return false;
		}

		$route = isset( $GLOBALS['wp']->query_vars['rest_route'] ) ? (string) $GLOBALS['wp']->query_vars['rest_route'] : '';

		return self::is_block_renderer_route( $route, current_user_can( 'edit_posts' ) );
	}

	/**
	 * Whether a REST route is the block renderer and the user may edit posts.
	 *
	 * @param string $route    REST route, with or without the leading slash.
	 * @param bool   $can_edit Whether the current user has edit_posts.
	 */
	public static function is_block_renderer_route( string $route, bool $can_edit ): bool {
		return $can_edit && str_starts_with( '/' . ltrim( $route, '/' ), '/wp/v2/block-renderer/' );
	}

	/**
	 * Ad Slot.
	 *
	 * @param array<string, mixed> $attributes Attributes.
	 */
	public function render_ad( array $attributes ): string {
		$size    = (string) ( $attributes['size'] ?? '' );
		$ref     = (string) ( $attributes['ad'] ?? '' );
		$devices = (array) ( $attributes['devices'] ?? array() );
		$classes = array();

		if ( $devices && count( $devices ) < 3 ) {
			foreach ( array_diff( array( 'desktop', 'tablet', 'mobile' ), $devices ) as $device ) {
				$classes[] = 'aegis-ad--hide-' . $device;
			}
		}

		if ( self::is_editor_preview() ) {
			$ad = str_starts_with( $ref, 'ad:' ) ? Ad::get( (int) substr( $ref, 3 ) ) : null;

			$inner = $ad
				? '<div class="aegis-ad aegis-ad--' . esc_attr( (string) $ad['type'] ) . '"><div class="aegis-ad__inner">' . Renderer::preview( $ad ) . '</div></div>'
				: Renderer::placeholder( $size, $ref !== '' ? __( 'Ad group', 'aegis-ads' ) : __( 'Ad slot', 'aegis-ads' ) );

			return '<div ' . get_block_wrapper_attributes( array( 'class' => 'aegis-ad-slot' ) ) . '>' . $inner . '</div>';
		}

		$html = $ref !== '' ? Renderer::for_reference(
			$ref,
			'block',
			array(
				'classes'    => $classes,
				'label'      => (string) ( $attributes['label'] ?? 'default' ),
				'label_text' => (string) ( $attributes['labelText'] ?? '' ),
			)
		) : '';

		if ( $html === '' ) {
			// Pattern placeholders: visible to site managers only, so empty slots are easy to find.
			if ( ! is_feed() && Settings::enabled( 'placeholders' ) && current_user_can( \Aegis\Ads\Ads\Capabilities::CAP ) && Suppression::ads_allowed() ) {
				$label = $ref === '' ? __( 'Empty ad slot — assign an ad in the block settings', 'aegis-ads' ) : __( 'This slot\'s ad is paused or not delivering', 'aegis-ads' );

				return '<div ' . get_block_wrapper_attributes( array( 'class' => implode( ' ', array_merge( array( 'aegis-ad-slot', 'is-empty' ), $classes ) ) ) ) . '>' . Renderer::placeholder( $size, $label ) . '</div>';
			}

			return '';
		}

		return '<div ' . get_block_wrapper_attributes( array( 'class' => implode( ' ', array_merge( array( 'aegis-ad-slot' ), $classes ) ) ) ) . '>' . $html . '</div>';
	}

	/**
	 * Sponsored By.
	 *
	 * @param array<string, mixed> $attributes Attributes.
	 * @param string               $content    Inner content.
	 * @param WP_Block|null        $block      Block.
	 */
	public function render_sponsor( array $attributes, string $content = '', $block = null ): string {
		$post_id = (int) ( $block instanceof WP_Block ? ( $block->context['postId'] ?? 0 ) : 0 );
		$post_id = $post_id ? $post_id : (int) get_the_ID();
		$html    = Sponsored::html(
			$post_id,
			array(
				'showLogo' => ! empty( $attributes['showLogo'] ),
				'label'    => (string) ( $attributes['label'] ?? '' ),
			)
		);

		if ( $html === '' ) {
			if ( self::is_editor_preview() ) {
				return '<div ' . get_block_wrapper_attributes( array( 'class' => 'aegis-sponsor is-empty' ) ) . '><p class="aegis-sponsor__text"><span class="aegis-sponsor__label">' . esc_html( (string) Settings::get( 'sponsored_label' ) ) . '</span> ' . esc_html__( 'Choose a sponsor in the Advertising panel of the post settings.', 'aegis-ads' ) . '</p></div>';
			}

			return '';
		}

		return '<div ' . get_block_wrapper_attributes() . '>' . $html . '</div>';
	}

	/**
	 * [aegis_ad id="12"] or [aegis_ad group="g_abc"].
	 *
	 * @param array<string, string>|string $atts Attributes.
	 */
	public function shortcode( $atts ): string {
		$atts = shortcode_atts(
			array(
				'id'    => '',
				'group' => '',
			),
			(array) $atts,
			'aegis_ad'
		);

		$ref = $atts['group'] !== '' ? 'group:' . sanitize_key( $atts['group'] ) : (string) absint( $atts['id'] );

		return Renderer::for_reference( $ref, 'manual' );
	}
}
