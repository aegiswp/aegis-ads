<?php
declare( strict_types=1 );

namespace AegisAds\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class ScaffoldTest extends TestCase {

	public function test_autoloader_finds_plugin_classes(): void {
		$this->assertTrue( class_exists( \Aegis\Ads\Settings::class ) );
	}
}
