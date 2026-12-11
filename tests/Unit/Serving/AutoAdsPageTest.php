<?php
declare( strict_types=1 );

namespace AegisAds\Tests\Unit\Serving;

use Aegis\Ads\Frontend\Assets;
use PHPUnit\Framework\TestCase;

/**
 * Google's Auto ads never load on pages without publisher content.
 */
final class AutoAdsPageTest extends TestCase {

	public function test_normal_pages_may_have_auto_ads(): void {
		$this->assertTrue( Assets::auto_ads_allowed( false, false, false ) );
	}

	public function test_a_404_search_results_and_a_locked_post_never_do(): void {
		$this->assertFalse( Assets::auto_ads_allowed( true, false, false ) );
		$this->assertFalse( Assets::auto_ads_allowed( false, true, false ) );
		$this->assertFalse( Assets::auto_ads_allowed( false, false, true ) );
	}
}
