<?php
declare( strict_types=1 );

namespace AegisAds\Tests\Unit\Sales;

use Aegis\Ads\Sales\Bookings;
use PHPUnit\Framework\TestCase;

/**
 * The decisions behind approving and stopping a sold flight.
 */
final class BookingsTest extends TestCase {

	public function test_a_flight_starting_in_the_future_is_not_placed_at_approval(): void {
		$this->assertFalse( Bookings::starts_by( array( 'start' => '2026-12-01' ), '2026-11-20' ) );
		$this->assertTrue( Bookings::starts_by( array( 'start' => '2026-11-20' ), '2026-11-20' ) );
		$this->assertTrue( Bookings::starts_by( array( 'start' => '2026-11-01' ), '2026-11-20' ) );
	}

	public function test_only_approved_unplaced_flights_inside_their_dates_are_due(): void {
		$due = array(
			'status' => 'live',
			'placed' => false,
			'start'  => '2026-11-20',
			'end'    => '2026-12-19',
		);

		$this->assertTrue( Bookings::is_due( $due, '2026-11-20' ) );
		$this->assertFalse( Bookings::is_due( $due, '2026-11-19' ), 'Not before the first day.' );
		$this->assertFalse( Bookings::is_due( $due, '2026-12-20' ), 'Not after the last day.' );
		$this->assertFalse( Bookings::is_due( array_merge( $due, array( 'placed' => true ) ), '2026-11-20' ) );
		$this->assertFalse( Bookings::is_due( array_merge( $due, array( 'status' => 'pending' ) ), '2026-11-20' ) );

		unset( $due['placed'] );
		$this->assertFalse( Bookings::is_due( $due, '2026-11-20' ), 'Rows from before the field existed count as placed.' );
	}

	public function test_a_live_flight_finishes_the_day_after_its_last_day(): void {
		$live = array(
			'status' => 'live',
			'end'    => '2026-11-19',
		);

		$this->assertTrue( Bookings::is_finished( $live, '2026-11-20' ) );
		$this->assertFalse( Bookings::is_finished( $live, '2026-11-19' ), 'The end date is a running day.' );
		$this->assertFalse( Bookings::is_finished( array_merge( $live, array( 'status' => 'pending' ) ), '2026-11-20' ) );
	}

	public function test_a_shared_flight_keeps_the_group_the_placement_already_rotates(): void {
		$exists = static fn ( string $group ): bool => in_array( $group, array( 'g_live', 'g_pkg' ), true );
		$plan   = Bookings::shared_plan( 'group:g_live', 'g_pkg', $exists, 'g_new' );

		$this->assertSame( 'g_live', $plan['group'] );
		$this->assertSame( array(), $plan['also'] );
	}

	public function test_a_shared_flight_ignores_a_group_that_no_longer_exists(): void {
		$none = static fn ( string $group ): bool => false;
		$plan = Bookings::shared_plan( 'group:gone', '', $none, 'g_new' );

		$this->assertSame( 'g_new', $plan['group'] );
	}

	public function test_a_shared_flight_folds_in_the_single_ad_on_the_placement(): void {
		$exists = static fn ( string $group ): bool => $group === 'g_pkg';

		$with_package_group = Bookings::shared_plan( 'ad:42', 'g_pkg', $exists, 'g_new' );
		$this->assertSame( 'g_pkg', $with_package_group['group'] );
		$this->assertSame( array( 42 ), $with_package_group['also'] );

		$new_group = Bookings::shared_plan( 'ad:42', '', $exists, 'g_new' );
		$this->assertSame( 'g_new', $new_group['group'] );
		$this->assertSame( array( 42 ), $new_group['also'] );
	}

	public function test_stopping_a_chained_flight_restores_the_original_not_a_finished_ad(): void {
		$rows = array(
			array(
				'id'       => 'bk_a',
				'ad_id'    => 11,
				'status'   => 'ended',
				'previous' => 'ad:5',
			),
			array(
				'id'       => 'bk_b',
				'ad_id'    => 12,
				'status'   => 'live',
				'previous' => 'ad:11',
			),
		);

		$this->assertSame( 'ad:5', Bookings::restore_target( $rows[1], $rows ) );
	}

	public function test_stopping_a_flight_restores_a_previous_ad_that_is_not_a_booking(): void {
		$rows = array(
			array(
				'id'       => 'bk_b',
				'ad_id'    => 12,
				'status'   => 'live',
				'previous' => 'ad:5',
			),
		);

		$this->assertSame( 'ad:5', Bookings::restore_target( $rows[0], $rows ) );
		$this->assertSame( '', Bookings::restore_target( array( 'id' => 'x' ), $rows ) );
	}

	public function test_a_previous_chain_that_loops_terminates(): void {
		$rows = array(
			array(
				'id'       => 'bk_a',
				'ad_id'    => 11,
				'status'   => 'ended',
				'previous' => 'ad:12',
			),
			array(
				'id'       => 'bk_b',
				'ad_id'    => 12,
				'status'   => 'ended',
				'previous' => 'ad:11',
			),
			array(
				'id'       => 'bk_c',
				'ad_id'    => 13,
				'status'   => 'live',
				'previous' => 'ad:11',
			),
		);

		$this->assertMatchesRegularExpression( '/^ad:1[12]$/', Bookings::restore_target( $rows[2], $rows ) );
	}

	public function test_a_flight_that_ran_to_its_end_keeps_the_campaign_end_date(): void {
		$booking = array(
			'start' => '2026-10-01',
			'end'   => '2026-10-30',
		);

		$this->assertNull( Bookings::campaign_end_after_stop( $booking, '2026-11-20' ) );
		$this->assertNull( Bookings::campaign_end_after_stop( $booking, '2026-10-30' ) );
	}

	public function test_cancelling_a_running_flight_ends_the_campaign_yesterday(): void {
		$booking = array(
			'start' => '2026-11-01',
			'end'   => '2026-11-30',
		);

		$this->assertSame( '2026-11-19', Bookings::campaign_end_after_stop( $booking, '2026-11-20' ) );
	}

	public function test_cancelling_before_the_start_never_puts_the_end_before_the_start(): void {
		$booking = array(
			'start' => '2026-12-10',
			'end'   => '2026-12-31',
		);

		$this->assertSame( '2026-12-10', Bookings::campaign_end_after_stop( $booking, '2026-11-20' ) );
	}
}
