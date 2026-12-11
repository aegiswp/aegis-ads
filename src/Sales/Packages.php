<?php
/**
 * Ad packages for sale.
 *
 * A package is a rate-card row: one placement, exclusive or shared, a price,
 * and how long the flight lasts. This class reads the stored rows; editing
 * and selling them is part of Aegis Pro.
 *
 * @package Aegis\Ads\Sales
 */

declare( strict_types=1 );

namespace Aegis\Ads\Sales;

use Aegis\Ads\Placements\Placements;
use function get_option;
use function is_array;
use function sanitize_key;
use function update_option;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Packages live in one option.
 */
final class Packages {

	public const OPTION = 'aegis_ads_packages';

	/**
	 * Product meta that marks a WooCommerce product as an ad package.
	 */
	public const META = '_aegis_ads_package';

	/**
	 * Every package.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function all(): array {
		$stored = get_option( self::OPTION, array() );

		return is_array( $stored ) ? array_values( array_filter( $stored, 'is_array' ) ) : array();
	}

	/**
	 * One package.
	 *
	 * @param string $id Package ID.
	 * @return array<string, mixed>|null
	 */
	public static function get( string $id ): ?array {
		foreach ( self::all() as $package ) {
			if ( ( $package['id'] ?? '' ) === $id ) {
				return $package;
			}
		}

		return null;
	}

	/**
	 * Remember the rotation group created for a shared package.
	 *
	 * @param string $id    Package ID.
	 * @param string $group Group ID.
	 */
	public static function remember_group( string $id, string $group ): void {
		$packages = self::all();

		foreach ( $packages as &$package ) {
			if ( ( $package['id'] ?? '' ) === $id ) {
				$package['group'] = sanitize_key( $group );
			}
		}

		unset( $package );
		update_option( self::OPTION, $packages, true );
	}

	/**
	 * A short random id such as `pkg_1a2b3c4d`.
	 *
	 * @param string $prefix Id prefix, including the underscore.
	 */
	public static function short_id( string $prefix ): string {
		return Placements::new_id( $prefix );
	}
}
