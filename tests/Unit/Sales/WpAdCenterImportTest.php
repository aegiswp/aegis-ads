<?php
declare(strict_types=1);

namespace Aegis\Ads\Tests\Unit\Sales;

use Aegis\Ads\Content\WpAdCenter;
use PHPUnit\Framework\TestCase;

final class WpAdCenterImportTest extends TestCase {

	private function package(): array {
		return WpAdCenter::convert( (string) file_get_contents( __DIR__ . '/../../fixtures/wp-adcenter-export.xml' ) );
	}

	public function test_ads_groups_and_skips(): void {
		$p = $this->package();

		$this->assertSame( array( 'ac-11', 'ac-12' ), array_column( $p['ads'], 'key' ) );
		$this->assertSame( 'https://old.example/logo.png', $p['ads'][0]['settings']['image_url'] );
		$this->assertSame( '468x60', $p['ads'][0]['settings']['size'] );
		$this->assertStringStartsWith( '20', $p['ads'][0]['settings']['end'] );
		$this->assertSame( '<b>Buy</b>', $p['ads'][1]['settings']['html'] );
		$this->assertSame( 'draft', $p['ads'][1]['status'] );
		$this->assertSame( 'ac_g_top_ads', $p['groups'][0]['id'] );
		$this->assertSame( array(), $p['placements'] );
		$this->assertStringContainsString( 'video_ad', implode( ' ', $p['notes'] ) );
	}

	public function test_refuses_other_files_and_doctype(): void {
		$this->assertTrue( is_wp_error( WpAdCenter::convert( '<rss></rss>' ) ) );
		$this->assertTrue( is_wp_error( WpAdCenter::convert( '<!DOCTYPE x><rss>wpadcenter-ads</rss>' ) ) );
	}
}
