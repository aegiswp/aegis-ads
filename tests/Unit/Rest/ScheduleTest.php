<?php
declare( strict_types=1 );

namespace AegisAds\Tests\Unit\Rest;

use Aegis\Ads\Rest\Controller;
use AegisTests\Framework\Wp;
use PHPUnit\Framework\TestCase;

final class ScheduleTest extends TestCase {

	protected function setUp(): void {
		Wp::reset();
	}

	private function problem( array $fields ) {
		$method = new \ReflectionMethod( Controller::class, 'schedule_problem' );

		return $method->invoke( null, $fields );
	}

	public function test_an_end_before_the_start_is_refused(): void {
		$problem = $this->problem( array( 'start' => '2026-12-31', 'end' => '2026-12-01' ) );

		$this->assertInstanceOf( \WP_Error::class, $problem );
		$this->assertSame( 'aegis_ads_schedule', $problem->get_error_code() );
	}

	public function test_dates_with_times_compare_by_day(): void {
		$this->assertInstanceOf( \WP_Error::class, $this->problem( array( 'start' => '2026-12-31T08:00', 'end' => '2026-12-30' ) ) );
		$this->assertNull( $this->problem( array( 'start' => '2026-12-01T18:00', 'end' => '2026-12-01' ) ) );
	}

	public function test_open_ended_or_ordered_schedules_pass(): void {
		$this->assertNull( $this->problem( array( 'start' => '', 'end' => '2026-12-01' ) ) );
		$this->assertNull( $this->problem( array( 'start' => '2026-12-01', 'end' => '' ) ) );
		$this->assertNull( $this->problem( array( 'start' => '2026-12-01', 'end' => '2026-12-31' ) ) );
		$this->assertNull( $this->problem( array() ) );
	}
}
