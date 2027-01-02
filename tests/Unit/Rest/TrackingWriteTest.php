<?php
declare( strict_types=1 );

namespace AegisAds\Tests\Unit\Rest;

use Aegis\Ads\Insights\Stats;
use Aegis\Ads\Migrations;
use AegisAds\Tests\Support\RestState;
use AegisTests\Framework\Wp;
use PHPUnit\Framework\TestCase;

final class TrackingWriteTest extends TestCase {

	protected function setUp(): void {
		Wp::reset();
		RestState::reset();
		$GLOBALS['wpdb'] = new class() {
			public string $prefix = 'wp_';
			public array $queries = array();

			public function prepare( string $query, ...$args ): string {
				return $query . ' /* ' . ( count( $args ) - 1 ) . ' values */';
			}

			public function query( string $query ): int {
				$this->queries[] = $query;

				return 1;
			}
		};
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		Wp::reset();
	}

	private function rows( int $count ): array {
		$rows = array();

		for ( $i = 1; $i <= $count; $i++ ) {
			$rows[ $i . '|p' ] = array(
				'ad'          => $i,
				'placement'   => 'p',
				'impressions' => 1,
				'viewable'    => 0,
				'clicks'      => 0,
			);
		}

		return $rows;
	}

	public function test_rows_are_written_in_one_statement_per_hundred(): void {
		Stats::record( $this->rows( 250 ), 'desktop' );

		$this->assertCount( 3, $GLOBALS['wpdb']->queries );
		$this->assertStringContainsString( '700 values', $GLOBALS['wpdb']->queries[0] );
		$this->assertStringContainsString( '350 values', $GLOBALS['wpdb']->queries[2] );
	}

	public function test_nothing_is_written_for_no_rows(): void {
		Stats::record( array(), 'desktop' );

		$this->assertSame( array(), $GLOBALS['wpdb']->queries );
	}

	public function test_deferred_rows_are_written_on_flush_only(): void {
		Stats::defer( $this->rows( 2 ), 'mobile' );
		$this->assertSame( array(), $GLOBALS['wpdb']->queries );

		Stats::flush();
		$this->assertCount( 1, $GLOBALS['wpdb']->queries );

		Stats::flush();
		$this->assertCount( 1, $GLOBALS['wpdb']->queries, 'A second flush has nothing left to write.' );
	}

	public function test_migrations_run_once_in_order_and_resume(): void {
		$log   = array();
		$steps = array(
			2 => static function () use ( &$log ): void {
				$log[] = 2;
			},
			1 => static function () use ( &$log ): void {
				$log[] = 1;
			},
		);

		$this->assertSame( array( 1, 2 ), Migrations::run( $steps ) );
		$this->assertSame( array(), Migrations::run( $steps ) );
		$this->assertSame( array( 1, 2 ), $log );
		$this->assertSame( 2, Migrations::current() );
	}
}
