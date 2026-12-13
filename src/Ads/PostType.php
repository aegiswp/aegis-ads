<?php
/**
 * Ad post type, advertiser and campaign taxonomies, and editor meta.
 *
 * @package Aegis\Ads\Ads
 */

declare( strict_types=1 );

namespace Aegis\Ads\Ads;

use Aegis\Ads\Rest\PrivatePostsController;
use Aegis\Ads\Rest\PrivateTermsController;
use function __;
use function add_action;
use function absint;
use function add_filter;
use function rest_sanitize_boolean;
use function get_post_types;
use function is_array;
use function register_post_meta;
use function register_post_type;
use function register_taxonomy;
use function sanitize_key;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Ads are private posts managed from Aegis → Advertising; only block ads open the editor.
 */
final class PostType {

	public const POST_TYPE  = 'aegis_ad';
	public const ADVERTISER = 'aegis_advertiser';
	public const CAMPAIGN   = 'aegis_campaign';

	/**
	 * Per-post "no ads" switch on regular content.
	 */
	public const SUPPRESS_META = '_aegis_ads_suppress';

	/**
	 * Advertiser term ID on sponsored posts.
	 */
	public const SPONSOR_META = '_aegis_ads_sponsor';

	/**
	 * Automatic placement IDs hidden on this post. Ad Slot blocks are not in this list.
	 */
	public const SUPPRESS_PLACEMENTS_META = '_aegis_ads_suppress_placements';

	/**
	 * Register hooks.
	 */
	public function init(): void {
		add_action( 'init', array( $this, 'register' ), 5 );
		add_action( 'init', array( $this, 'register_meta' ), 20 );
		add_filter( 'use_block_editor_for_post_type', array( $this, 'block_editor' ), 10, 2 );
	}

	/**
	 * Capabilities: ads are for site managers.
	 *
	 * @return array<string, string>
	 */
	private static function caps(): array {
		$caps = array();

		foreach ( array( 'edit_post', 'read_post', 'delete_post', 'edit_posts', 'edit_others_posts', 'delete_posts', 'publish_posts', 'read_private_posts', 'create_posts', 'edit_published_posts', 'delete_published_posts', 'delete_others_posts', 'edit_private_posts', 'delete_private_posts' ) as $cap ) {
			$caps[ $cap ] = Capabilities::CAP;
		}

		return $caps;
	}

	/**
	 * Post type and taxonomies.
	 */
	public function register(): void {
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'                => array(
					'name'           => __( 'Ads', 'aegis-ads' ),
					'singular_name'  => __( 'Ad', 'aegis-ads' ),
					'add_new_item'   => __( 'Add Ad', 'aegis-ads' ),
					'edit_item'      => __( 'Edit Ad', 'aegis-ads' ),
					'new_item'       => __( 'New Ad', 'aegis-ads' ),
					'search_items'   => __( 'Search Ads', 'aegis-ads' ),
					'not_found'      => __( 'No ads found.', 'aegis-ads' ),
					'item_published' => __( 'Ad activated.', 'aegis-ads' ),
					'item_updated'   => __( 'Ad updated.', 'aegis-ads' ),
				),
				'public'                => false,
				'show_ui'               => true,
				'show_in_menu'          => false,
				'show_in_rest'          => true,
				'rest_base'             => 'aegis-ads',
				// Core would otherwise let anyone read published ads, code and all.
				'rest_controller_class' => PrivatePostsController::class,
				'capabilities'          => self::caps(),
				'map_meta_cap'          => false,
				'hierarchical'          => false,
				'supports'              => array( 'title', 'editor', 'revisions', 'custom-fields' ),
				'rewrite'               => false,
				'query_var'             => false,
				'can_export'            => true,
				'delete_with_user'      => false,
			)
		);

		$tax_caps = array(
			'manage_terms' => Capabilities::CAP,
			'edit_terms'   => Capabilities::CAP,
			'delete_terms' => Capabilities::CAP,
			'assign_terms' => Capabilities::CAP,
		);

		register_taxonomy(
			self::ADVERTISER,
			array( self::POST_TYPE ),
			array(
				'labels'                => array(
					'name'          => __( 'Advertisers', 'aegis-ads' ),
					'singular_name' => __( 'Advertiser', 'aegis-ads' ),
				),
				'public'                => false,
				'show_ui'               => false,
				'show_in_rest'          => true,
				'rest_base'             => 'aegis-advertisers',
				'rest_controller_class' => PrivateTermsController::class,
				'hierarchical'          => false,
				'rewrite'               => false,
				'capabilities'          => $tax_caps,
			)
		);

		register_taxonomy(
			self::CAMPAIGN,
			array( self::POST_TYPE ),
			array(
				'labels'       => array(
					'name'          => __( 'Campaigns', 'aegis-ads' ),
					'singular_name' => __( 'Campaign', 'aegis-ads' ),
				),
				'public'       => false,
				'show_ui'      => false,
				'show_in_rest' => false,
				'hierarchical' => false,
				'rewrite'      => false,
				'capabilities' => $tax_caps,
			)
		);
	}

	/**
	 * Meta edited from the block editor's Advertising panel.
	 */
	public function register_meta(): void {
		// Core checks this right before it writes the meta, so it is where Ad::sanitize_meta() learns which ad is written.
		$can = static function ( $allowed, $key, $post_id = 0 ): bool {
			Ad::note_write( (int) $post_id );

			return current_user_can( Capabilities::CAP );
		};

		register_post_meta(
			self::POST_TYPE,
			Ad::META,
			array(
				'type'              => 'string',
				'single'            => true,
				'show_in_rest'      => true,
				'sanitize_callback' => array( Ad::class, 'sanitize_meta' ),
				'auth_callback'     => $can,
			)
		);

		foreach ( get_post_types( array( 'public' => true ) ) as $type ) {
			if ( $type === 'attachment' ) {
				continue;
			}

			register_post_meta(
				$type,
				self::SUPPRESS_META,
				array(
					'type'              => 'boolean',
					'single'            => true,
					'default'           => false,
					'show_in_rest'      => true,
					'sanitize_callback' => static fn ( $value ): bool => rest_sanitize_boolean( $value ),
					'auth_callback'     => static fn ( $allowed, $key, $post_id ): bool => current_user_can( 'edit_post', (int) $post_id ),
				)
			);

			register_post_meta(
				$type,
				self::SPONSOR_META,
				array(
					'type'              => 'integer',
					'single'            => true,
					'default'           => 0,
					'show_in_rest'      => true,
					'sanitize_callback' => static fn ( $value ): int => absint( $value ),
					// A sponsor credit is a paid disclosure, so an editor cannot add or remove it. Ad managers can.
					'auth_callback'     => static fn ( $allowed, $key, $post_id ): bool => current_user_can( Capabilities::CAP ) && current_user_can( 'edit_post', (int) $post_id ),
				)
			);

			register_post_meta(
				$type,
				self::SUPPRESS_PLACEMENTS_META,
				array(
					'type'              => 'array',
					'single'            => true,
					'default'           => array(),
					'show_in_rest'      => array(
						'schema' => array(
							'type'  => 'array',
							'items' => array( 'type' => 'string' ),
						),
					),
					'sanitize_callback' => array( self::class, 'sanitize_placement_ids' ),
					'auth_callback'     => static fn ( $allowed, $key, $post_id ): bool => current_user_can( 'edit_post', (int) $post_id ),
				)
			);
		}
	}

	/**
	 * Placement IDs stored on a post.
	 *
	 * @param mixed $value Raw meta.
	 * @return list<string>
	 */
	public static function sanitize_placement_ids( $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}

		$ids = array();

		foreach ( $value as $id ) {
			$key = sanitize_key( (string) $id );

			if ( $key !== '' ) {
				$ids[ $key ] = $key;
			}
		}

		return array_values( $ids );
	}

	/**
	 * Every ad type is edited in the Aegis Ads app; block ads also open the block editor.
	 *
	 * @param bool   $use_block_editor Whether to use the block editor.
	 * @param string $post_type        Post type.
	 */
	public function block_editor( bool $use_block_editor, string $post_type ): bool {
		return $post_type === self::POST_TYPE ? true : $use_block_editor;
	}
}
