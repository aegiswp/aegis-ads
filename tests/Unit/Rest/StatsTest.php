<?php
declare( strict_types=1 );

namespace AegisAds\Tests\Unit\Rest;

use Aegis\Ads\Insights\Report;
use Aegis\Ads\Insights\Stats;
use AegisAds\Tests\Support\FakeWpdb;
use AegisAds\Tests\Support\RestState;
use AegisTests\Framework\Wp;
use PHPUnit\Framework\TestCase;

final class StatsTest extends TestCase {

	protected function setUp(): void {
		Wp::reset();
		RestState::reset();
		$GLOBALS['wpdb'] = new FakeWpdb();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		Wp::reset();
	}

	public function test_dates_must_be_real(): void {
		$this->assertTrue( Stats::is_date( '2024-02-29' ) );
		$this->assertFalse( Stats::is_date( '2026-02-29' ) );
		$this->assertFalse( Stats::is_date( '0000-00-00' ) );
		$this->assertFalse( Stats::is_date( '2026-1-5' ) );
		$this->assertFalse( Stats::is_date( 'tomorrow' ) );
	}

	public function test_range_check_rejects_reversed_unreal_and_oversized_ranges(): void {
		$this->assertNull( Stats::check_range( '2026-01-01', '2026-01-01' ) );
		$this->assertNull( Stats::check_range( '2025-06-15', '2026-06-15' ), 'Exactly 366 days is allowed.' );

		$this->assertNotNull( Stats::check_range( '2026-02-02', '2026-02-01' ) );
		$this->assertNotNull( Stats::check_range( '2026-02-30', '2026-03-01' ) );
		$this->assertNotNull( Stats::check_range( '2025-06-14', '2026-06-15' ), '367 days is too long.' );
		$this->assertNotNull( Stats::check_range( '0001-01-01', '9999-12-31' ) );
	}

	public function test_the_span_cap_can_be_filtered(): void {
		Wp::$filter_results['aegis_ads_max_report_days'] = 10;

		$this->assertNull( Stats::check_range( '2026-03-01', '2026-03-10' ) );
		$this->assertNotNull( Stats::check_range( '2026-03-01', '2026-03-11' ) );
	}

	public function test_daily_series_is_bounded_whatever_the_range(): void {
		$series = Stats::daily( '0001-01-01', '9999-12-31' );

		$this->assertCount( 366, $series );
		$this->assertSame( '0001-01-01', $series[0]['key'] );
	}

	public function test_daily_series_fills_missing_days_and_rejects_bad_ranges(): void {
		RestState::$grouped['day'] = array(
			array(
				'k'           => '2026-03-02',
				'impressions' => 10,
				'viewable'    => 6,
				'clicks'      => 1,
			),
		);

		$series = Stats::daily( '2026-03-01', '2026-03-03' );

		$this->assertSame( array( '2026-03-01', '2026-03-02', '2026-03-03' ), array_column( $series, 'key' ) );
		$this->assertSame( array( 0, 10, 0 ), array_column( $series, 'impressions' ) );
		$this->assertSame( array(), Stats::daily( '2026-03-03', '2026-03-01' ) );
		$this->assertSame( array(), Stats::daily( 'nope', '2026-03-01' ) );
	}

	public function test_report_totals_and_ctr(): void {
		RestState::$grouped['device'] = array(
			array(
				'k'           => 'desktop',
				'impressions' => 150,
				'viewable'    => 90,
				'clicks'      => 3,
			),
			array(
				'k'           => 'mobile',
				'impressions' => 50,
				'viewable'    => 30,
				'clicks'      => 2,
			),
		);

		$report = Report::build( 'device', '2026-06-01', '2026-06-10' );

		$this->assertSame( 200, $report['totals']['impressions'] );
		$this->assertSame( 120, $report['totals']['viewable'] );
		$this->assertSame( 5, $report['totals']['clicks'] );
		$this->assertSame( 2.5, $report['totals']['ctr'] );
		$this->assertSame( 'desktop', $report['rows'][0]['key'], 'Busiest row first.' );
		$this->assertSame( 4.0, $report['rows'][1]['ctr'] );
		$this->assertSame( 60.0, $report['rows'][0]['viewability'] );
		$this->assertCount( 10, $report['daily'] );
	}

	public function test_ctr_is_zero_without_impressions(): void {
		$this->assertSame( 0.0, Stats::ctr( 5, 0 ) );
		$this->assertSame( 12.5, Stats::ctr( 1, 8 ) );
	}

	public function test_previous_period_is_the_same_length_right_before(): void {
		Report::build( 'device', '2026-06-01', '2026-06-10' );

		$ranges = implode( "\n", RestState::$queries );

		$this->assertStringContainsString( "'2026-05-22' AND '2026-05-31'", $ranges );
	}

	public function test_report_with_unusable_dates_falls_back_to_the_last_30_days(): void {
		$report = Report::build( 'ad', '2026-06-10', '2026-06-01' );

		$this->assertSame( '2026-05-17', $report['from'] );
		$this->assertSame( '2026-06-15', $report['to'] );
	}

	public function test_scoped_reports_leave_out_ad_block_views(): void {
		RestState::$blocked = 40;

		$this->assertSame( 40, Report::build( 'ad', '2026-06-01', '2026-06-10' )['blocked'] );
		$this->assertSame( 0, Report::build( 'ad', '2026-06-01', '2026-06-10', array( 0 ) )['blocked'] );
	}
}
