<?php
/**
 * Stand-ins for the core controllers the private routes extend, and for the capability check.
 *
 * @package Aegis\Ads
 */

declare( strict_types=1 );

namespace {
	class WP_REST_Posts_Controller { // phpcs:ignore
		public function get_items_permissions_check( $request ) {
			return true;
		}
		public function get_item_permissions_check( $request ) {
			return true;
		}
		public function check_read_permission( $post ) {
			return true;
		}
	}
	class WP_REST_Terms_Controller { // phpcs:ignore
		public function get_items_permissions_check( $request ) {
			return true;
		}
		public function get_item_permissions_check( $request ) {
			return true;
		}
	}
}

namespace Aegis\Ads\Rest {
	function current_user_can( string $capability ): bool {
		return $capability === 'aegis_ads_manage' && $GLOBALS['aegis_ads_private_can'];
	}
	function rest_authorization_required_code(): int {
		return 401;
	}
}
