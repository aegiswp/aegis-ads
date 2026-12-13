<?php
/**
 * Core REST routes of the ad post type, for ad managers only.
 *
 * @package Aegis\Ads\Rest
 */

declare( strict_types=1 );

namespace Aegis\Ads\Rest;

use Aegis\Ads\Ads\Capabilities;
use WP_Error;
use WP_Post;
use WP_REST_Posts_Controller;
use WP_REST_Request;

use function __;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WordPress lets anyone read published posts of a post type that is in the REST API, even a private one.
 * An ad carries its code, targeting, campaign and advertiser, so reading takes the ads capability.
 *
 * @since 1.0.0
 */
final class PrivatePostsController extends WP_REST_Posts_Controller {

	/**
	 * Who may list ads.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public function get_items_permissions_check( $request ) {
		return current_user_can( Capabilities::CAP ) ? parent::get_items_permissions_check( $request ) : self::refuse();
	}

	/**
	 * Who may read one ad.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public function get_item_permissions_check( $request ) {
		return current_user_can( Capabilities::CAP ) ? parent::get_item_permissions_check( $request ) : self::refuse();
	}

	/**
	 * Also asked when an ad is embedded in another response.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_Post $post Ad.
	 * @return bool
	 */
	public function check_read_permission( $post ) {
		return current_user_can( Capabilities::CAP ) && parent::check_read_permission( $post );
	}

	/**
	 * The refusal WordPress itself would send.
	 *
	 * @since 1.0.0
	 *
	 * @return WP_Error
	 */
	private static function refuse(): WP_Error {
		return new WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to view ads.', 'aegis-ads' ), array( 'status' => rest_authorization_required_code() ) );
	}
}
