<?php
/**
 * Who may run the Ads Manager.
 *
 * @package Aegis\Ads\Ads
 */

declare( strict_types=1 );

namespace Aegis\Ads\Ads;

use function add_action;
use function add_role;
use function get_role;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Ads Manager role, separate from a full administrator.
 */
final class Capabilities {

	public const CAP = 'aegis_ads_manage';

	public const ROLE = 'aegis_ads_manager';

	/**
	 * Grant the capability on every load so updates do not wait for reactivation.
	 */
	public static function init(): void {
		add_action( 'init', array( self::class, 'grant' ) );
	}

	/**
	 * Administrators keep access. The Ads Manager role can run ads and upload creatives.
	 */
	public static function grant(): void {
		$admin = get_role( 'administrator' );

		if ( $admin && ! $admin->has_cap( self::CAP ) ) {
			$admin->add_cap( self::CAP );
		}

		if ( ! get_role( self::ROLE ) ) {
			add_role(
				self::ROLE,
				__( 'Ads Manager', 'aegis-ads' ),
				array(
					'read'         => true,
					'upload_files' => true,
					self::CAP      => true,
				)
			);
		}
	}
}
