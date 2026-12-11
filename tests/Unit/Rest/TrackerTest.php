<?php
declare( strict_types=1 );

namespace AegisAds\Tests\Unit\Rest;

use Aegis\Ads\Insights\Stats;
use PHPUnit\Framework\TestCase;

final class TrackerTest extends TestCase {

	/**
	 * @param list<mixed> $events Events.
	 */
	private function body( array $events, string $device = 'mobile' ): string {
		return (string) json_encode(
			array(
				'e' => $events,
				'd' => $device,
			)
		);
	}

	public function test_payload_is_parsed_with_its_device(): void {
		$payload = Stats::parse_payload( $this->body( array( array( 'i', 5, 'top' ) ) ) );

		$this->assertSame( 'mobile', $payload['device'] );
		$this->assertCount( 1, $payload['events'] );
	}

	public function test_unknown_device_means_desktop(): void {
		$this->assertSame( 'desktop', Stats::parse_payload( $this->body( array( array( 'i', 5 ) ), 'toaster' ) )['device'] );
		$this->assertSame( 'desktop', Stats::parse_payload( '{"e":[["i",5]],"d":["mobile"]}' )['device'] );
	}

	public function test_payload_must_be_small_and_the_tracker_shape(): void {
		$this->assertNull( Stats::parse_payload( '' ) );
		$this->assertNull( Stats::parse_payload( 'not json' ) );
		$this->assertNull( Stats::parse_payload( '{"e":[]}' ) );
		$this->assertNull( Stats::parse_payload( '{"e":"x"}' ) );
		$this->assertNull( Stats::parse_payload( $this->body( array( array( 'i', 5, str_repeat( 'x', 20000 ) ) ) ) ) );
	}

	public function test_a_batch_is_cut_to_sixty_events(): void {
		$events = array_fill( 0, 100, array( 'i', 5, 'top' ) );

		$this->assertCount( 60, Stats::parse_payload( $this->body( $events ) )['events'] );
	}

	public function test_malformed_events_are_dropped_without_warnings(): void {
		$rows = Stats::events_to_rows(
			array(
				array( array( 'x' ), 5, 'top' ),
				array( 'i', array( 5 ), 'top' ),
				array( 'i', 5, array( 'top' ) ),
				'nonsense',
				array( 'i' ),
				array(
					'i' => 1,
					'x' => 5,
				),
				array( 'z', 5, 'top' ),
			),
			array( 5 => true ),
			array( 'top' => true )
		);

		$this->assertCount( 1, $rows, 'Only the event whose placement was unusable survives, as a manual placement.' );
		$this->assertSame( 'manual', array_values( $rows )[0]['placement'] );
	}

	public function test_events_count_per_ad_and_placement(): void {
		$rows = Stats::events_to_rows(
			array(
				array( 'i', 5, 'top' ),
				array( 'i', 5, 'top' ),
				array( 'v', 5, 'top' ),
				array( 'c', 5, 'top' ),
				array( 'i', 6, 'top' ),
			),
			array(
				5 => true,
				6 => true,
			),
			array( 'top' => true )
		);

		$this->assertSame( 2, $rows['5|top']['impressions'] );
		$this->assertSame( 1, $rows['5|top']['viewable'] );
		$this->assertSame( 1, $rows['5|top']['clicks'] );
		$this->assertSame( 1, $rows['6|top']['impressions'] );
	}

	public function test_inactive_or_zero_ads_are_not_counted(): void {
		$rows = Stats::events_to_rows(
			array(
				array( 'i', 99, 'top' ),
				array( 'i', 0, 'top' ),
				array( 'c', 99, 'top' ),
			),
			array( 5 => true ),
			array( 'top' => true )
		);

		$this->assertSame( array(), $rows );
	}

	public function test_unknown_placements_fall_back_to_manual_but_reserved_ones_stay(): void {
		$rows = Stats::events_to_rows(
			array(
				array( 'i', 5, 'made-up' ),
				array( 'i', 5, 'block' ),
				array( 'i', 5, 'manual' ),
			),
			array( 5 => true ),
			array()
		);

		$this->assertSame( array( '5|manual', '5|block' ), array_keys( $rows ) );
		$this->assertSame( 2, $rows['5|manual']['impressions'] );
	}

	public function test_ad_block_page_views_are_stored_against_ad_zero(): void {
		$rows = Stats::events_to_rows( array( array( 'b', 0, '_adblock' ) ), array(), array() );

		$this->assertSame( 1, $rows['0|_adblock']['impressions'] );
		$this->assertSame( 0, $rows['0|_adblock']['ad'] );
	}

	public function test_ad_block_events_naming_an_inactive_ad_are_dropped(): void {
		$events = array( array( 'b', 99, 'top' ) );

		$this->assertSame( array(), Stats::events_to_rows( $events, array( 5 => true ), array() ) );
		$this->assertSame( array( '0|_adblock' ), array_keys( Stats::events_to_rows( array( array( 'b', 5, 'top' ) ), array( 5 => true ), array() ) ) );
	}

	public function test_event_ad_ids_skip_malformed_events(): void {
		$this->assertSame( array( 5, 7 ), Stats::event_ad_ids( array( array( 'i', 5 ), array( 'i', array( 1 ) ), 'x', array( 'v', '7' ), array( 'i', 5 ), array( 'b', 0 ) ) ) );
	}

	public function test_rate_window_allows_up_to_the_limit_then_blocks(): void {
		$first = Stats::rate_window( false, 60, 100, 1000 );
		$this->assertTrue( $first['allowed'] );
		$this->assertSame( 60, $first['window']['n'] );

		$second = Stats::rate_window( $first['window'], 40, 100, 1010 );
		$this->assertTrue( $second['allowed'] );

		$third = Stats::rate_window( $second['window'], 1, 100, 1020 );
		$this->assertFalse( $third['allowed'] );
		$this->assertSame( 100, $third['window']['n'], 'A refused batch is not counted.' );
	}

	public function test_rate_window_starts_over_after_a_minute_or_on_junk(): void {
		$full = array(
			'n' => 100,
			't' => 1000,
		);

		$this->assertFalse( Stats::rate_window( $full, 1, 100, 1059 )['allowed'] );
		$this->assertTrue( Stats::rate_window( $full, 1, 100, 1060 )['allowed'] );
		$this->assertTrue( Stats::rate_window( 'junk', 1, 100, 1000 )['allowed'] );
		$this->assertTrue( Stats::rate_window( $full, 1, 100, 900 )['allowed'], 'A window from the future is discarded.' );
	}

	public function test_reserved_placements_are_defined_once(): void {
		$this->assertSame( array( 'manual', 'block', '_adblock' ), Stats::RESERVED_PLACEMENTS );
		$this->assertSame( '_adblock', Stats::ADBLOCK );
	}
}
