<?php
declare( strict_types=1 );

namespace AegisAds\Tests\Unit\Blocks;

use Aegis\Ads\Patterns\Registry;
use AegisAds\Tests\Support\BlocksState;
use PHPUnit\Framework\TestCase;

final class PatternRegistryTest extends TestCase {

	protected function setUp(): void {
		BlocksState::reset();
	}

	public function test_register_reads_each_header_into_the_pattern_properties(): void {
		( new Registry() )->register();

		$this->assertCount( 17, BlocksState::$patterns );
		$this->assertArrayHasKey( 'aegis-ads/slot-leaderboard', BlocksState::$patterns );

		$leaderboard = BlocksState::$patterns['aegis-ads/slot-leaderboard'];

		$this->assertSame( array( 'aegis-ads-slots' ), $leaderboard['categories'] );
		$this->assertSame( 1280, $leaderboard['viewportWidth'] );
		$this->assertNotSame( '', $leaderboard['description'] );
		$this->assertStringEndsWith( 'patterns/slot-leaderboard.php', str_replace( '\\', '/', $leaderboard['filePath'] ) );
	}

	public function test_every_registered_pattern_has_a_title_and_a_known_category(): void {
		( new Registry() )->register();

		foreach ( BlocksState::$patterns as $slug => $properties ) {
			$this->assertNotSame( '', $properties['title'], $slug );

			foreach ( $properties['categories'] as $category ) {
				$this->assertArrayHasKey( $category, Registry::categories(), $slug );
			}
		}
	}
}
