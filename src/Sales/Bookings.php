<?php
/**
 * Flights sold from ad packages.
 *
 * Payment creates a draft image ad. Approval publishes it and assigns the
 * placement. A refund or a finished flight pauses the ad.
 *
 * @package Aegis\Ads\Sales
 */

declare( strict_types=1 );

namespace Aegis\Ads\Sales;

use Aegis\Ads\Admin\App;
use Aegis\Ads\Ads\ReportLinks;
use Aegis\Ads\Ads\GroupStore;
use Aegis\Ads\Ads\Ad;
use Aegis\Ads\Ads\Advertisers;
use Aegis\Ads\Placements\Placements;
use function __;
use function admin_url;
use function add_option;
use function function_exists;
use function current_time;
use function delete_option;
use function get_option;
use function get_userdata;
use function in_array;
use function is_array;
use function sanitize_email;
use function sprintf;
use function str_starts_with;
use function update_option;
use function wp_cache_delete;
use function wp_mail;
use function wp_specialchars_decode;
use function wp_trash_post;
use function wp_update_post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One option holds every booking. Status moves pending → live, then ended,
 * or pending → rejected / cancelled. Conflict means the dates were gone
 * by the time payment finished (or the flight already started).
 *
 * A live booking has `placed` false until its start date: approval publishes
 * the ad, and the daily run puts it on the placement once the flight begins.
 * Rows written before that field existed count as placed.
 */
final class Bookings {

	public const OPTION = 'aegis_ads_bookings';

	/**
	 * Mutex for read-modify-write of the bookings option.
	 */
	private const LOCK = 'aegis_ads_bookings_lock';

	/**
	 * Mutex for paying orders: checking that dates are free and creating the booking happen as one step.
	 */
	private const RESERVE_LOCK = 'aegis_ads_reserve_lock';

	/**
	 * Remove the buyer's details from finished bookings, for a personal data erasure.
	 *
	 * @param list<string> $ids Booking IDs.
	 */
	public static function forget( array $ids ): void {
		if ( ! $ids ) {
			return;
		}

		self::modify(
			static function ( array $rows ) use ( $ids ): array {
				foreach ( $rows as $index => $row ) {
					if ( in_array( (string) ( $row['id'] ?? '' ), $ids, true ) ) {
						$rows[ $index ] = array_merge(
							$row,
							array(
								'user_id' => 0,
								'url'     => '',
								'alt'     => '',
							)
						);
					}
				}

				return $rows;
			}
		);
	}

	/**
	 * Every booking, oldest first.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function all(): array {
		$stored = get_option( self::OPTION, array() );

		return is_array( $stored ) ? array_values( array_filter( $stored, 'is_array' ) ) : array();
	}

	/**
	 * Customer-facing status.
	 *
	 * @param string $status Status key.
	 */
	public static function status_label( string $status ): string {
		switch ( $status ) {
			case 'pending':
				return __( 'Waiting for review', 'aegis-ads' );
			case 'live':
				return __( 'Running', 'aegis-ads' );
			case 'ended':
				return __( 'Finished', 'aegis-ads' );
			case 'rejected':
				return __( 'Not approved', 'aegis-ads' );
			case 'cancelled':
				return __( 'Cancelled', 'aegis-ads' );
			case 'conflict':
				return __( 'Dates unavailable', 'aegis-ads' );
			default:
				return $status;
		}
	}

	/**
	 * A refunded, cancelled, or failed order pauses its flights.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function cancel_order( int $order_id ): void {
		foreach ( self::all() as $booking ) {
			if ( (int) ( $booking['order_id'] ?? 0 ) !== $order_id ) {
				continue;
			}

			self::cancel( $booking );
		}
	}

	/**
	 * Refunding an ad's whole order line cancels its booking, although the order stays open for its other lines.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function cancel_refunded_lines( int $order_id ): void {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;

		if ( ! $order ) {
			return;
		}

		foreach ( $order->get_items() as $item_id => $item ) {
			$id    = (string) $item->get_meta( '_aegis_booking_id' );
			$total = (float) $item->get_total();

			// A part of the price given back is a discount, and the ad keeps running.
			if ( $id === '' || $total <= 0 || (float) $order->get_total_refunded_for_item( $item_id ) + 0.001 < $total ) {
				continue;
			}

			$booking = self::find( $id );

			if ( $booking ) {
				self::cancel( $booking );
			}
		}
	}

	/**
	 * Stop a booking that is still waiting, running, or in conflict.
	 *
	 * @param array<string, mixed> $booking Booking.
	 */
	private static function cancel( array $booking ): void {
		if ( ! in_array( $booking['status'] ?? '', array( 'pending', 'live', 'conflict' ), true ) ) {
			return;
		}

		if ( ( $booking['status'] ?? '' ) === 'live' ) {
			self::stop_flight( $booking, true );
		} elseif ( ( $booking['status'] ?? '' ) === 'pending' ) {
			self::stop_flight( $booking, false );
		}

		$booking['status'] = 'cancelled';
		self::replace_one( $booking );
		self::mail( $booking, 'cancelled' );
	}

	/**
	 * Pause flights whose last day was yesterday and put the placement back, then
	 * place approved flights that start today.
	 *
	 * Finished flights go first so a flight that starts the day after another one
	 * ended finds the original assignment on the placement.
	 */
	public static function close_finished(): void {
		$today = current_time( 'Y-m-d' );

		foreach ( self::all() as $booking ) {
			if ( ! self::is_finished( $booking, $today ) ) {
				continue;
			}

			self::stop_flight( $booking, true );
			$booking['status'] = 'ended';
			self::replace_one( $booking );
		}

		foreach ( self::all() as $booking ) {
			if ( ! self::is_due( $booking, $today ) ) {
				continue;
			}

			$placement = Placements::get( (string) ( $booking['placement'] ?? '' ) );

			if ( $placement ) {
				self::replace_one( self::place( $booking, $placement ) );
			}
		}
	}

	/**
	 * Whether the flight has begun: its first day is today or earlier.
	 *
	 * @param array<string, mixed> $booking Booking.
	 * @param string               $today   Y-m-d in site time.
	 */
	public static function starts_by( array $booking, string $today ): bool {
		return (string) ( $booking['start'] ?? '' ) <= $today;
	}

	/**
	 * Whether a live flight's last day is before today.
	 *
	 * @param array<string, mixed> $booking Booking.
	 * @param string               $today   Y-m-d in site time.
	 */
	public static function is_finished( array $booking, string $today ): bool {
		return ( $booking['status'] ?? '' ) === 'live' && (string) ( $booking['end'] ?? '' ) < $today;
	}

	/**
	 * Whether an approved flight is waiting for its first day and that day has come.
	 *
	 * @param array<string, mixed> $booking Booking.
	 * @param string               $today   Y-m-d in site time.
	 */
	public static function is_due( array $booking, string $today ): bool {
		return ( $booking['status'] ?? '' ) === 'live'
			&& ( $booking['placed'] ?? true ) === false
			&& self::starts_by( $booking, $today )
			&& (string) ( $booking['end'] ?? '' ) >= $today;
	}

	/**
	 * Where a shared flight goes. A placement that already rotates a group keeps
	 * that group; otherwise the package's group is used, or a new one is made that
	 * starts with the ad the placement shows now.
	 *
	 * @param string   $placement_ref The placement's current `ad:123`, `group:abc`, or empty.
	 * @param string   $package_group The group remembered on the package.
	 * @param callable $group_exists  Takes a group id, returns whether it exists.
	 * @param string   $new_group     Id to use when a group has to be created.
	 * @return array{group: string, also: list<int>}
	 */
	public static function shared_plan( string $placement_ref, string $package_group, callable $group_exists, string $new_group ): array {
		if ( str_starts_with( $placement_ref, 'group:' ) ) {
			$current = substr( $placement_ref, 6 );

			if ( $current !== '' && $group_exists( $current ) ) {
				return array(
					'group' => $current,
					'also'  => array(),
				);
			}
		}

		$also = array();

		if ( str_starts_with( $placement_ref, 'ad:' ) ) {
			$also[] = (int) substr( $placement_ref, 3 );
		}

		return array(
			'group' => $package_group !== '' && $group_exists( $package_group ) ? $package_group : $new_group,
			'also'  => $also,
		);
	}

	/**
	 * What an exclusive flight puts back on the placement when it stops.
	 *
	 * The assignment saved at placement time can be the ad of an earlier flight that
	 * has since finished; that ad is paused, so follow its own `previous` instead.
	 *
	 * @param array<string, mixed>       $booking Booking being stopped.
	 * @param list<array<string, mixed>> $rows    Every booking.
	 */
	public static function restore_target( array $booking, array $rows ): string {
		return self::restore_state( $booking, $rows )['ad'];
	}

	/**
	 * What an exclusive placement held before a flight, skipping ads of flights that are over.
	 *
	 * @param array<string, mixed>             $booking Booking that is ending.
	 * @param array<int, array<string, mixed>> $rows    All bookings.
	 * @return array{ad: string, enabled: string} `enabled` is '' when it was not recorded.
	 */
	public static function restore_state( array $booking, array $rows ): array {
		$ref     = (string) ( $booking['previous'] ?? '' );
		$enabled = (string) ( $booking['previous_enabled'] ?? '' );

		for ( $depth = 0; $depth < 10; ++$depth ) {
			if ( ! preg_match( '/^ad:(\d+)$/', $ref, $match ) ) {
				break;
			}

			$earlier = null;

			foreach ( $rows as $row ) {
				if ( (int) ( $row['ad_id'] ?? 0 ) === (int) $match[1]
					&& (string) ( $row['id'] ?? '' ) !== (string) ( $booking['id'] ?? '' )
					&& in_array( $row['status'] ?? '', array( 'ended', 'cancelled', 'rejected' ), true ) ) {
					$earlier = $row;
					break;
				}
			}

			if ( ! $earlier ) {
				break;
			}

			$ref     = (string) ( $earlier['previous'] ?? '' );
			$enabled = (string) ( $earlier['previous_enabled'] ?? $enabled );
		}

		return array(
			'ad'      => $ref,
			'enabled' => $enabled,
		);
	}

	/**
	 * Another placed, running flight in the same placement.
	 *
	 * @param array<string, mixed> $booking Booking.
	 * @return array<string, mixed>|null
	 */
	private static function running_beside( array $booking ): ?array {
		foreach ( self::all() as $row ) {
			if ( ( $row['id'] ?? '' ) !== ( $booking['id'] ?? '' )
				&& ( $row['placement'] ?? '' ) === ( $booking['placement'] ?? '' )
				&& ( $row['status'] ?? '' ) === 'live'
				&& ( $row['placed'] ?? true ) !== false ) {
				return $row;
			}
		}

		return null;
	}

	/**
	 * The campaign end date to write when a flight is stopped early, or null to leave it.
	 *
	 * A flight that already ran to its last day keeps its real end date.
	 *
	 * @param array<string, mixed> $booking Booking.
	 * @param string               $today   Y-m-d in site time.
	 */
	public static function campaign_end_after_stop( array $booking, string $today ): ?string {
		if ( (string) ( $booking['end'] ?? '' ) <= $today ) {
			return null;
		}

		$yesterday = date_create_immutable( $today, wp_timezone() );
		$yesterday = $yesterday ? $yesterday->modify( '-1 day' )->format( 'Y-m-d' ) : $today;
		$start     = (string) ( $booking['start'] ?? '' );

		return $start > $yesterday ? $start : $yesterday;
	}

	/**
	 * Find a booking.
	 *
	 * @param string $id Booking ID.
	 * @return array<string, mixed>|null
	 */
	public static function find( string $id ): ?array {
		foreach ( self::all() as $booking ) {
			if ( ( $booking['id'] ?? '' ) === $id ) {
				return $booking;
			}
		}

		return null;
	}

	/**
	 * Append a booking.
	 *
	 * @param array<string, mixed> $booking Booking.
	 */
	public static function add( array $booking ): void {
		self::modify(
			static function ( array $rows ) use ( $booking ): array {
				$rows[] = $booking;

				return $rows;
			}
		);
	}

	/**
	 * Replace one booking in the option.
	 *
	 * @param array<string, mixed> $booking Booking.
	 */
	public static function replace_one( array $booking ): void {
		self::modify(
			static function ( array $rows ) use ( $booking ): array {
				foreach ( $rows as $index => $row ) {
					if ( ( $row['id'] ?? '' ) === ( $booking['id'] ?? '' ) ) {
						$rows[ $index ] = $booking;
					}
				}

				return $rows;
			}
		);
	}

	/**
	 * Read, change, and save the bookings option while holding a short-lived lock,
	 * so two requests finishing at once do not overwrite each other's row.
	 *
	 * @param callable $change Takes the rows, returns the rows to save.
	 */
	private static function modify( callable $change ): void {
		$locked = self::lock( self::LOCK );

		update_option( self::OPTION, $change( self::all() ), true );

		if ( $locked ) {
			delete_option( self::LOCK );
		}
	}

	/**
	 * Run a step that checks the seats and books them, one request at a time, so two payments finishing together
	 * cannot both pass the check. Fulfilment runs under it too, so repeated payment hooks take turns.
	 *
	 * @param callable $step The work to run.
	 * @return mixed What the step returns.
	 */
	public static function serialised( callable $step ) {
		$db     = self::database();
		$name   = $db ? $db->prefix . 'aegis_ads_reserve' : '';
		$locked = false;

		if ( $db ) {
			// A lock the database drops when the connection ends, so a crashed request never leaves it behind.
			$locked = (int) $db->get_var( $db->prepare( 'SELECT GET_LOCK( %s, %d )', $name, 20 ) ) === 1;
		} else {
			$locked = self::lock( self::RESERVE_LOCK );
		}

		// Another request may have booked while this one waited, and options are cached per request.
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( self::OPTION, 'options' );

		try {
			return $step();
		} finally {
			if ( $locked && $db ) {
				$db->get_var( $db->prepare( 'SELECT RELEASE_LOCK( %s )', $name ) );
			} elseif ( $locked ) {
				delete_option( self::RESERVE_LOCK );
			}
		}
	}

	/**
	 * The WordPress database object, when there is a real one.
	 *
	 * @return \wpdb|null
	 */
	private static function database() {
		global $wpdb;

		return is_object( $wpdb ) && method_exists( $wpdb, 'get_var' ) && method_exists( $wpdb, 'prepare' ) ? $wpdb : null;
	}

	/**
	 * Take a mutex. add_option() fails when the row exists, which makes it atomic
	 * in the database. A lock older than ten seconds belongs to a crashed request.
	 * After two seconds the caller goes ahead unlocked rather than lose the booking.
	 *
	 * @param string $name Option that holds the lock.
	 */
	private static function lock( string $name ): bool {
		for ( $try = 0; $try < 40; ++$try ) {
			if ( add_option( $name, (string) time(), '', false ) ) {
				return true;
			}

			$held = (int) get_option( $name, 0 );

			if ( $held > 0 && time() - $held > 10 ) {
				delete_option( $name );
				continue;
			}

			usleep( 50000 );
		}

		return false;
	}

	/**
	 * Put an approved flight on its placement, remembering what was there.
	 *
	 * @param array<string, mixed> $booking   Booking.
	 * @param array<string, mixed> $placement The booking's placement.
	 * @return array<string, mixed> The booking, marked placed.
	 */
	public static function place( array $booking, array $placement ): array {
		$ad_id = (int) $booking['ad_id'];
		$on    = (string) ( $placement['enabled'] ?? '0' ) === '1';

		if ( ( $booking['mode'] ?? '' ) === 'exclusive' ) {
			$booking['previous']         = (string) ( $placement['ad'] ?? '' );
			$booking['previous_enabled'] = $on ? '1' : '0';
			self::assign_placement( (string) $placement['id'], 'ad:' . $ad_id );
		} else {
			$package = Packages::get( (string) ( $booking['package'] ?? '' ) );
			$beside  = self::running_beside( $booking );

			// What the placement held before the first flight of this rotation, to put back after the last.
			$booking['previous']         = (string) ( $beside['previous'] ?? $placement['ad'] ?? '' );
			$booking['previous_enabled'] = (string) ( $beside['previous_enabled'] ?? ( $on ? '1' : '0' ) );

			// A switched-off placement's ads were taken off the site, so selling the slot starts a clean rotation.
			$keep = $on || $beside;
			$plan = self::shared_plan(
				$keep ? (string) ( $placement['ad'] ?? '' ) : '',
				$keep ? (string) ( $package['group'] ?? $booking['group'] ?? '' ) : '',
				static function ( string $group ): bool {
					return GroupStore::get( $group ) !== null;
				},
				Packages::short_id( 'g_' )
			);

			GroupStore::ensure_variant( $plan['group'], (string) ( $package['name'] ?? __( 'Ad package', 'aegis-ads' ) ), $ad_id, $plan['also'] );

			if ( $package ) {
				Packages::remember_group( (string) $package['id'], $plan['group'] );
			}

			self::assign_placement( (string) $placement['id'], 'group:' . $plan['group'] );
			$booking['group'] = $plan['group'];
		}

		$booking['placed'] = true;

		return $booking;
	}

	/**
	 * Pause the ad, shorten the campaign if the flight is stopped early, and leave the placement.
	 *
	 * Exclusive flights restore the previous assignment when the placement
	 * still points at this ad. Shared flights drop the ad from the group.
	 * A flight that was never put on its placement only has its ad paused.
	 *
	 * @param array<string, mixed> $booking Booking.
	 * @param bool                 $placed  Whether approval already happened (false for a pending booking).
	 */
	public static function stop_flight( array $booking, bool $placed ): void {
		$ad_id = (int) ( $booking['ad_id'] ?? 0 );

		if ( $ad_id ) {
			wp_update_post(
				array(
					'ID'          => $ad_id,
					'post_status' => 'draft',
				)
			);
		}

		$campaign = (int) ( $booking['campaign_id'] ?? 0 );
		$end      = self::campaign_end_after_stop( $booking, current_time( 'Y-m-d' ) );

		if ( $campaign && $end !== null ) {
			Advertisers::save_campaign( array( 'end' => $end ), $campaign );
		}

		if ( ! $placed ) {
			if ( $ad_id && ( $booking['status'] ?? '' ) === 'pending' ) {
				wp_trash_post( $ad_id );
			}

			return;
		}

		if ( ( $booking['placed'] ?? true ) === false ) {
			return;
		}

		if ( ( $booking['mode'] ?? '' ) === 'exclusive' ) {
			$placement = Placements::get( (string) ( $booking['placement'] ?? '' ) );

			if ( $placement && (string) ( $placement['ad'] ?? '' ) === 'ad:' . $ad_id ) {
				$before = self::restore_state( $booking, self::all() );
				self::assign_placement(
					(string) $placement['id'],
					$before['ad'],
					// Switched off by the owner during the flight stays off.
					(string) ( $placement['enabled'] ?? '0' ) === '1' ? $before['enabled'] : '0'
				);
			}

			return;
		}

		if ( (string) ( $booking['group'] ?? '' ) !== '' && $ad_id ) {
			GroupStore::remove_variant( (string) $booking['group'], $ad_id );

			$placement = Placements::get( (string) ( $booking['placement'] ?? '' ) );

			if ( $placement
				&& (string) ( $booking['previous_enabled'] ?? '' ) === '0'
				&& (string) ( $placement['ad'] ?? '' ) === 'group:' . $booking['group']
				&& ! self::running_beside( $booking ) ) {
				self::assign_placement( (string) $placement['id'], (string) ( $booking['previous'] ?? '' ), '0' );
				GroupStore::forget_empty( (string) $booking['group'] );
			}
		}
	}

	/**
	 * Point a placement at an ad or a group and turn it on.
	 *
	 * An empty $ref clears the assignment.
	 *
	 * @param string $id  Placement ID.
	 * @param string $ref `ad:123`, `group:abc`, or empty.
	 * @param string $enabled '1' or '0' to set it; '' switches on a placement that gets an ad.
	 */
	private static function assign_placement( string $id, string $ref, string $enabled = '' ): void {
		$placements = Placements::all();

		foreach ( $placements as &$placement ) {
			if ( ( $placement['id'] ?? '' ) !== $id ) {
				continue;
			}

			$placement['ad']      = $ref;
			$placement['enabled'] = $ref !== '' ? '1' : (string) ( $placement['enabled'] ?? '0' );
			$placement['enabled'] = $enabled !== '' ? $enabled : $placement['enabled'];
		}

		unset( $placement );
		Placements::save( $placements );
	}

	/**
	 * Mail the customer and the site admin about a status change.
	 *
	 * @param array<string, mixed> $booking Booking.
	 * @param string               $event   pending, live, rejected, cancelled, or conflict.
	 */
	public static function mail( array $booking, string $event ): void {
		$user    = get_userdata( (int) ( $booking['user_id'] ?? 0 ) );
		$package = Packages::get( (string) ( $booking['package'] ?? '' ) );
		$name    = (string) ( $package['name'] ?? __( 'Ad package', 'aegis-ads' ) );
		$site    = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$account = function_exists( 'wc_get_account_endpoint_url' ) ? wc_get_account_endpoint_url( 'advertising' ) : home_url( '/' );

		$lines = array(
			'pending'   => sprintf( /* translators: 1: package name, 2: start date, 3: end date */ __( 'Your ad for %1$s is waiting for review. The flight is %2$s through %3$s. It does not go on the page until it is approved.', 'aegis-ads' ), $name, (string) $booking['start'], (string) $booking['end'] ),
			'live'      => sprintf( /* translators: 1: package name, 2: start date, 3: end date */ __( 'Your ad for %1$s is approved. It runs %2$s through %3$s.', 'aegis-ads' ), $name, (string) $booking['start'], (string) $booking['end'] ),
			'rejected'  => sprintf( /* translators: %s: package name */ __( 'Your ad for %s was not approved. The order is still open in the store so it can be refunded.', 'aegis-ads' ), $name ),
			'cancelled' => sprintf( /* translators: %s: package name */ __( 'Your ad for %s was cancelled and has been paused.', 'aegis-ads' ), $name ),
			'conflict'  => sprintf( /* translators: %s: package name */ __( 'The dates for %s were already sold when your payment finished. This order needs a refund, and the site owner has been told.', 'aegis-ads' ), $name ),
		);

		$body = ( $lines[ $event ] ?? '' ) . "\n\n" . $account . "\n";

		if ( $user ) {
			wp_mail( $user->user_email, sprintf( /* translators: %s: site name */ __( '[%s] Your ad', 'aegis-ads' ), $site ), $body );
		}

		$admin = sanitize_email( (string) get_option( 'admin_email' ) );

		if ( $admin !== '' ) {
			wp_mail(
				$admin,
				sprintf( /* translators: 1: site name, 2: package name */ __( '[%1$s] Ad booking: %2$s', 'aegis-ads' ), $site, $name ),
				self::owner_body( $booking, $event, $name, $user )
			);
		}
	}

	/**
	 * The site owner's copy: who bought the ad, which order it is, and what there is to do.
	 *
	 * @param array<string, mixed> $booking Booking.
	 * @param string               $event   pending, live, rejected, cancelled, or conflict.
	 * @param string               $name    Package name.
	 * @param \WP_User|false       $user    Buyer.
	 */
	private static function owner_body( array $booking, string $event, string $name, $user ): string {
		$buyer = $user
			? sprintf( '%1$s (%2$s)', wp_specialchars_decode( (string) $user->display_name, ENT_QUOTES ), $user->user_email )
			: __( '(deleted account)', 'aegis-ads' );

		$lines = array(
			'pending'   => sprintf( /* translators: 1: buyer, 2: package name, 3: start date, 4: end date */ __( '%1$s bought %2$s, %3$s through %4$s. The ad is waiting for your review.', 'aegis-ads' ), $buyer, $name, (string) $booking['start'], (string) $booking['end'] ),
			'live'      => sprintf( /* translators: 1: buyer, 2: package name, 3: start date, 4: end date */ __( 'The ad from %1$s for %2$s is approved. It runs %3$s through %4$s.', 'aegis-ads' ), $buyer, $name, (string) $booking['start'], (string) $booking['end'] ),
			'rejected'  => sprintf( /* translators: 1: buyer, 2: package name */ __( 'The ad from %1$s for %2$s was not approved. Refund the order in the store.', 'aegis-ads' ), $buyer, $name ),
			'cancelled' => sprintf( /* translators: 1: buyer, 2: package name */ __( 'The ad from %1$s for %2$s was cancelled and has been paused.', 'aegis-ads' ), $buyer, $name ),
			'conflict'  => sprintf( /* translators: 1: buyer, 2: package name */ __( '%1$s paid for %2$s, but the dates were already sold. Refund the order in the store.', 'aegis-ads' ), $buyer, $name ),
		);

		$body  = ( $lines[ $event ] ?? '' ) . "\n";
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( (int) ( $booking['order_id'] ?? 0 ) ) : false;

		if ( $order ) {
			$body .= "\n" . sprintf( /* translators: 1: order number, 2: URL */ __( 'Order %1$s: %2$s', 'aegis-ads' ), $order->get_order_number(), $order->get_edit_order_url() );
		}

		if ( $event === 'pending' ) {
			$body .= "\n" . sprintf( /* translators: %s: URL */ __( 'Approve or reject it: %s', 'aegis-ads' ), admin_url( 'admin.php?page=' . App::PAGE . '&tab=packages' ) );
		}

		$link = ReportLinks::link_for( (int) ( $booking['campaign_id'] ?? 0 ) );

		if ( $link !== '' ) {
			$body .= "\n" . sprintf( /* translators: %s: URL */ __( 'Report for the advertiser: %s', 'aegis-ads' ), $link );
		}

		return $body . "\n";
	}
}
