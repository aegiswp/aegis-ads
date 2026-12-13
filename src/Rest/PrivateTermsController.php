<?php
/**
 * Core REST routes of the advertiser taxonomy, for ad managers only.
 *
 * @package Aegis\Ads\Rest
 */

declare( strict_types=1 );

namespace Aegis\Ads\Rest;

use Aegis\Ads\Ads\Capabilities;
use WP_Error;
use WP_REST_Request;
use WP_REST_Terms_Controller;

use function __;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WordPress lets anyone list the terms of a taxonomy that is in the REST API. Advertiser names are the
 * publisher's customer list, so reading takes the ads capability.
 *
 * @since 1.0.0
 */
final class PrivateTermsController extends WP_REST_Terms_Controller {

	/**
	 * Who may list advertisers.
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
	 * Who may read one advertiser.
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
	 * The refusal WordPress itself would send.
	 *
	 * @since 1.0.0
	 *
	 * @return WP_Error
	 */
	private static function refuse(): WP_Error {
		return new WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to view advertisers.', 'aegis-ads' ), array( 'status' => rest_authorization_required_code() ) );
	}
}
