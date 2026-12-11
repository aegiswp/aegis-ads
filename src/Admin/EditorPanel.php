<?php
/**
 * Block editor: the Advertising panel, ad settings for block ads, and "Create ad from blocks".
 *
 * @package Aegis\Ads\Admin
 */

declare( strict_types=1 );

namespace Aegis\Ads\Admin;

use Aegis\Ads\Ads\Ad;
use Aegis\Ads\Ads\PostType;
use Aegis\Ads\Frontend\Assets;
use Aegis\Ads\Placements\Placements;
use Aegis\Ads\Settings;
use function add_action;
use function admin_url;
use function array_map;
use function array_values;
use function current_user_can;
use function get_current_screen;
use function in_array;
use function plugins_url;
use function wp_enqueue_script;
use function wp_enqueue_style;
use function wp_localize_script;
use function wp_set_script_translations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Editor script for posts (hide ads, sponsor) and for ads themselves (size, advertiser, notes).
 */
final class EditorPanel {

	/**
	 * Register hooks.
	 */
	public function init(): void {
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue' ) );
	}

	/**
	 * Editor assets.
	 */
	public function enqueue(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		// The Site Editor has no post settings panel.
		if ( ! $screen || $screen->base !== 'post' ) {
			return;
		}

		Assets::enqueue_inline_style( 'aegis-ads-editor', 'assets/css/editor.css', array( 'wp-components' ) );
		Assets::enqueue_inline_script( 'aegis-ads-editor', 'assets/js/editor.js', array( 'wp-plugins', 'wp-editor', 'wp-edit-post', 'wp-components', 'wp-data', 'wp-api-fetch', 'wp-blocks', 'wp-block-editor', 'wp-element', 'wp-i18n', 'wp-notices' ) );
		wp_set_script_translations( 'aegis-ads-editor', 'aegis-ads', \Aegis\Ads\DIR . 'languages' );

		$sizes = array();

		foreach ( Ad::sizes() as $value => $label ) {
			$sizes[] = array(
				'value' => (string) $value,
				'label' => $label,
			);
		}

		$placements = array();

		foreach ( Placements::all() as $placement ) {
			if ( $placement['enabled'] !== '1' || in_array( (string) $placement['type'], array( 'rss', 'archive', 'excerpt' ), true ) ) {
				continue;
			}

			$placements[] = array(
				'id'   => (string) $placement['id'],
				'name' => (string) $placement['name'],
			);
		}

		$config = array(
			'isAd'               => $screen->post_type === PostType::POST_TYPE,
			'canManage'          => current_user_can( \Aegis\Ads\Ads\Capabilities::CAP ),
			'adsUrl'             => admin_url( 'admin.php?page=' . App::PAGE . '&tab=ads' ),
			'advertisersUrl'     => admin_url( 'admin.php?page=' . App::PAGE . '&tab=advertisers' ),
			'sizes'              => $sizes,
			'meta'               => Ad::META,
			'placements'         => $placements,
			'suppressSponsored'  => Settings::enabled( 'suppress_sponsored' ),
			'suppressPostTypes'  => array_values( array_map( 'strval', (array) Settings::get( 'suppress_post_types' ) ) ),
			'suppressCategories' => array_values( array_map( 'intval', (array) Settings::get( 'suppress_categories' ) ) ),
			'suppressTags'       => array_values( array_map( 'intval', (array) Settings::get( 'suppress_tags' ) ) ),
		);

		wp_add_inline_script( 'aegis-ads-editor', 'window.aegisAdsEditor = ' . wp_json_encode( $config ) . ';', 'before' );
	}
}
