<?php
/**
 * Stored ad groups.
 *
 * @package Aegis\Ads\Ads
 */

declare( strict_types=1 );

namespace Aegis\Ads\Ads;

use Aegis\Ads\Ads\Ad;
use function absint;
use function current_time;
use function in_array;
use function is_array;
use function update_option;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stored ad groups. Free code, so export, reset, uninstall and closing a sold flight
 * work without Aegis Pro. Weighted rotation is free (see Groups); ordered rotation and A/B tests are the Pro part.
 */
final class GroupStore {

	public const OPTION = 'aegis_ads_groups';

	/**
	 * Every group.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function all(): array {
		$stored = get_option( self::OPTION, array() );

		return is_array( $stored ) ? array_values( array_filter( $stored, 'is_array' ) ) : array();
	}

	/**
	 * One group.
	 *
	 * @param string $id Group ID.
	 * @return array<string, mixed>|null
	 */
	public static function get( string $id ): ?array {
		foreach ( self::all() as $group ) {
			if ( ( $group['id'] ?? '' ) === $id ) {
				return $group;
			}
		}

		return null;
	}

	/**
	 * Create a weighted group if needed, then add an ad to it.
	 *
	 * @param string    $id   Group ID.
	 * @param string    $name Name used when the group is created.
	 * @param int       $ad_id Ad to add.
	 * @param list<int> $also Other ads to include when the group is created.
	 */
	public static function ensure_variant( string $id, string $name, int $ad_id, array $also = array() ): void {
		$groups = self::all();
		$found  = false;

		foreach ( $groups as &$group ) {
			if ( ( $group['id'] ?? '' ) !== $id ) {
				continue;
			}

			$found = true;
			$ids   = array_map( 'intval', array_column( (array) ( $group['ads'] ?? array() ), 'id' ) );

			// A rotation is reused between flights, so the slot's current ad may not be in it yet.
			foreach ( array_merge( $also, array( $ad_id ) ) as $extra ) {
				$extra = absint( $extra );

				if ( $extra && ! in_array( $extra, $ids, true ) ) {
					$ids[]          = $extra;
					$group['ads'][] = array(
						'id'     => $extra,
						'weight' => 1,
					);
				}
			}
		}

		unset( $group );

		if ( ! $found ) {
			$ads = array();

			foreach ( array_merge( $also, array( $ad_id ) ) as $extra ) {
				$extra = absint( $extra );

				if ( $extra && ! in_array( $extra, array_column( $ads, 'id' ), true ) ) {
					$ads[] = array(
						'id'     => $extra,
						'weight' => 1,
					);
				}
			}

			$groups[] = array(
				'id'              => $id,
				'name'            => $name,
				'mode'            => 'weighted',
				'ads'             => $ads,
				'min_impressions' => 1000,
				'winner'          => 0,
				'started'         => current_time( 'Y-m-d' ),
			);
		}

		update_option( self::OPTION, $groups, true );
	}

	/**
	 * Remove one ad from a group.
	 *
	 * @param string $id    Group ID.
	 * @param int    $ad_id Ad ID.
	 */
	public static function remove_variant( string $id, int $ad_id ): void {
		$groups = self::all();

		foreach ( $groups as &$group ) {
			if ( ( $group['id'] ?? '' ) !== $id ) {
				continue;
			}

			$group['ads'] = array_values(
				array_filter(
					(array) ( $group['ads'] ?? array() ),
					static function ( $item ) use ( $ad_id ): bool {
						return (int) ( $item['id'] ?? 0 ) !== $ad_id;
					}
				)
			);
		}

		unset( $group );
		update_option( self::OPTION, $groups, true );
	}

	/**
	 * Delete a rotation that has no ads left in it.
	 *
	 * @param string $id Group ID.
	 */
	public static function forget_empty( string $id ): void {
		$groups = self::all();
		$kept   = array_values(
			array_filter(
				$groups,
				static function ( $group ) use ( $id ): bool {
					return ( $group['id'] ?? '' ) !== $id || ! empty( $group['ads'] );
				}
			)
		);

		if ( count( $kept ) !== count( $groups ) ) {
			update_option( self::OPTION, $kept, true );
		}
	}
}
