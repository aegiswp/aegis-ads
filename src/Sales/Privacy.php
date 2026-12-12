<?php
/**
 * Personal data export and erasure for advertisers and their bookings.
 *
 * @package Aegis\Ads\Sales
 */

declare( strict_types=1 );

namespace Aegis\Ads\Sales;

use Aegis\Ads\Ads\Ad;
use Aegis\Ads\Ads\ReportLinks;
use Aegis\Ads\Ads\Advertisers;
use Aegis\Ads\Ads\PostType;
use function __;
use function add_filter;
use function current_time;
use function delete_post_meta;
use function delete_term_meta;
use function get_posts;
use function get_user_by;
use function sanitize_email;
use function sprintf;
use function wp_update_term;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adds Aegis Ads to Tools → Export Personal Data and Erase Personal Data.
 *
 * An advertiser record is kept while it is still in use: a booking waiting or running, a campaign that has not
 * ended, or a published post that credits it as sponsor. Orders belong to WooCommerce, which handles them itself.
 */
final class Privacy {

	/**
	 * Booking states in which the advertiser's details are still needed.
	 */
	private const OPEN = array( 'pending', 'live' );

	/**
	 * Register hooks.
	 */
	public function init(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'erasers' ) );
	}

	/**
	 * Add the exporter.
	 *
	 * @param array<string, array<string, mixed>> $exporters Exporters.
	 * @return array<string, array<string, mixed>>
	 */
	public function exporters( array $exporters ): array {
		$exporters['aegis-ads'] = array(
			'exporter_friendly_name' => __( 'Aegis Ads', 'aegis-ads' ),
			'callback'               => array( $this, 'export' ),
		);

		return $exporters;
	}

	/**
	 * Add the eraser.
	 *
	 * @param array<string, array<string, mixed>> $erasers Erasers.
	 * @return array<string, array<string, mixed>>
	 */
	public function erasers( array $erasers ): array {
		$erasers['aegis-ads'] = array(
			'eraser_friendly_name' => __( 'Aegis Ads', 'aegis-ads' ),
			'callback'             => array( $this, 'erase' ),
		);

		return $erasers;
	}

	/**
	 * Advertiser records and bookings held for an email address.
	 *
	 * @param string $email Email address.
	 * @return array{data: list<array<string, mixed>>, done: bool}
	 */
	public function export( string $email ): array {
		$found = self::find( $email );
		$data  = array();

		foreach ( $found['advertisers'] as $advertiser ) {
			$data[] = array(
				'group_id'    => 'aegis-ads-advertisers',
				'group_label' => __( 'Advertiser records', 'aegis-ads' ),
				'item_id'     => 'aegis-ads-advertiser-' . (int) $advertiser['id'],
				'data'        => self::pairs(
					array(
						__( 'Name', 'aegis-ads' )    => (string) $advertiser['name'],
						__( 'Email', 'aegis-ads' )   => (string) $advertiser['email'],
						__( 'Website', 'aegis-ads' ) => (string) $advertiser['url'],
						__( 'Notes', 'aegis-ads' )   => (string) $advertiser['notes'],
					)
				),
			);
		}

		foreach ( $found['bookings'] as $booking ) {
			$data[] = array(
				'group_id'    => 'aegis-ads-bookings',
				'group_label' => __( 'Ad bookings', 'aegis-ads' ),
				'item_id'     => 'aegis-ads-booking-' . (string) ( $booking['id'] ?? '' ),
				'data'        => self::pairs(
					array(
						__( 'Order', 'aegis-ads' )  => (string) ( $booking['order_id'] ?? '' ),
						__( 'Start', 'aegis-ads' )  => (string) ( $booking['start'] ?? '' ),
						__( 'End', 'aegis-ads' )    => (string) ( $booking['end'] ?? '' ),
						__( 'Status', 'aegis-ads' ) => Bookings::status_label( (string) ( $booking['status'] ?? '' ) ),
						__( 'Link', 'aegis-ads' )   => (string) ( $booking['url'] ?? '' ),
					)
				),
			);
		}

		return array(
			'data' => $data,
			'done' => true,
		);
	}

	/**
	 * Remove the personal details, keeping what an unfinished booking still needs.
	 *
	 * @param string $email Email address.
	 * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}
	 */
	public function erase( string $email ): array {
		$found    = self::find( $email );
		$removed  = false;
		$messages = array();
		$open     = array();
		$finished = array();

		foreach ( $found['bookings'] as $booking ) {
			if ( in_array( (string) ( $booking['status'] ?? '' ), self::OPEN, true ) ) {
				$open[ (int) ( $booking['advertiser_id'] ?? 0 ) ] = true;
				$messages[]                                       = sprintf(
					/* translators: %d: order number */
					__( 'Aegis Ads kept the booking for order #%d and its advertiser record, because the ad is waiting for review or running. Erase again after it ends.', 'aegis-ads' ),
					(int) ( $booking['order_id'] ?? 0 )
				);
			} else {
				$finished[] = (string) ( $booking['id'] ?? '' );
				self::clear_ad( $booking );
			}
		}

		if ( $finished ) {
			Bookings::forget( $finished );
			$removed = true;
		}

		foreach ( $found['advertisers'] as $advertiser ) {
			$id = (int) $advertiser['id'];

			if ( isset( $open[ $id ] ) ) {
				continue;
			}

			$use = self::in_use( $id, $finished );

			if ( $use !== '' ) {
				$messages[] = sprintf(
					/* translators: 1: record number, 2: reason */
					__( 'Aegis Ads kept advertiser record %1$d: %2$s Erase again afterwards.', 'aegis-ads' ),
					$id,
					$use
				);
				continue;
			}

			foreach ( array( 'email', 'user', 'url', 'notes', 'logo_id' ) as $field ) {
				delete_term_meta( $id, '_aegis_ads_' . $field );
			}

			// The name is often the buyer's own, and the slug repeats it.
			wp_update_term(
				$id,
				PostType::ADVERTISER,
				array(
					/* translators: %d: record number */
					'name' => sprintf( __( 'Removed advertiser %d', 'aegis-ads' ), $id ),
					'slug' => 'removed-advertiser-' . $id,
				)
			);

			foreach ( Advertisers::campaigns() as $campaign ) {
				if ( (int) $campaign['advertiser'] === $id ) {
					ReportLinks::revoke( (int) $campaign['id'] );
				}
			}

			$removed = true;
		}

		return array(
			'items_removed'  => $removed,
			'items_retained' => (bool) $messages,
			'messages'       => $messages,
			'done'           => true,
		);
	}

	/**
	 * A booking's ad holds a copy of the link and the image description.
	 *
	 * @param array<string, mixed> $booking Finished booking.
	 */
	private static function clear_ad( array $booking ): void {
		$id = (int) ( $booking['ad_id'] ?? 0 );
		$ad = $id ? Ad::get( $id ) : null;

		if ( ! $ad ) {
			return;
		}

		Ad::save(
			$id,
			array_merge(
				$ad,
				array(
					'url' => '',
					'alt' => '',
				)
			)
		);

		if ( (int) $ad['image_id'] ) {
			delete_post_meta( (int) $ad['image_id'], '_wp_attachment_image_alt' );
		}
	}

	/**
	 * Why an advertiser record is still needed, or '' when it is not.
	 *
	 * @param int          $advertiser Advertiser term ID.
	 * @param list<string> $finished   IDs of this person's finished bookings, whose campaigns no longer count.
	 */
	private static function in_use( int $advertiser, array $finished ): string {
		$stopped = array();

		foreach ( Bookings::all() as $booking ) {
			if ( in_array( (string) ( $booking['id'] ?? '' ), $finished, true ) ) {
				$stopped[] = (int) ( $booking['campaign_id'] ?? 0 );
			}
		}

		$today = current_time( 'Y-m-d' );

		foreach ( Advertisers::campaigns() as $campaign ) {
			if ( (int) $campaign['advertiser'] !== $advertiser || in_array( (int) $campaign['id'], $stopped, true ) ) {
				continue;
			}

			if ( (string) $campaign['end'] === '' || (string) $campaign['end'] >= $today ) {
				return __( 'it has a campaign that has not ended.', 'aegis-ads' );
			}
		}

		$sponsored = get_posts(
			array(
				'post_type'      => 'any',
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_key'       => PostType::SPONSOR_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'     => (string) $advertiser, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);

		return $sponsored ? __( 'a published post credits it as sponsor.', 'aegis-ads' ) : '';
	}

	/**
	 * Advertisers with this email address or this user's account, and their bookings.
	 *
	 * @param string $email Email address.
	 * @return array{advertisers: list<array<string, mixed>>, bookings: list<array<string, mixed>>}
	 */
	private static function find( string $email ): array {
		$email = sanitize_email( $email );

		if ( $email === '' ) {
			return array(
				'advertisers' => array(),
				'bookings'    => array(),
			);
		}

		$user        = get_user_by( 'email', $email );
		$user_id     = $user ? (int) $user->ID : 0;
		$advertisers = array_values(
			array_filter(
				Advertisers::advertisers(),
				static fn ( array $a ): bool => strcasecmp( (string) $a['email'], $email ) === 0 || ( $user_id && (int) $a['user'] === $user_id )
			)
		);
		$ids         = array_map( static fn ( array $a ): int => (int) $a['id'], $advertisers );
		$bookings    = array_values(
			array_filter(
				Bookings::all(),
				static fn ( array $b ): bool => ( $user_id && (int) ( $b['user_id'] ?? 0 ) === $user_id ) || in_array( (int) ( $b['advertiser_id'] ?? 0 ), $ids, true )
			)
		);

		return array(
			'advertisers' => $advertisers,
			'bookings'    => $bookings,
		);
	}

	/**
	 * Non-empty values in the shape the exporter prints.
	 *
	 * @param array<string, string> $values Label => value.
	 * @return list<array{name: string, value: string}>
	 */
	private static function pairs( array $values ): array {
		$pairs = array();

		foreach ( $values as $name => $value ) {
			if ( $value !== '' && $value !== '0' ) {
				$pairs[] = array(
					'name'  => (string) $name,
					'value' => $value,
				);
			}
		}

		return $pairs;
	}
}
