<?php
declare( strict_types=1 );

namespace AegisAds\Tests\Unit\Serving;

use Aegis\Ads\Frontend\Cloak;
use AegisAds\Tests\Support\ServingDie;
use AegisAds\Tests\Support\ServingRedirect;
use AegisAds\Tests\Support\ServingState;
use AegisAds\Tests\Support\ServingTestCase;
use AegisAds\Tests\Support\ServingWpdb;

/**
 * Cloaked links: the redirect itself is never a counted click (ads.js counts the click once).
 */
final class CloakTest extends ServingTestCase {

	public function test_destination_is_the_saved_url_of_a_published_cloaked_ad(): void {
		ServingState::ad( 7, array( 'type' => 'image', 'cloak' => '1', 'url' => 'https://advertiser.example/deal' ) );

		$this->assertSame( 'https://advertiser.example/deal', Cloak::destination( 7 ) );
	}

	public function test_unpublished_uncloaked_or_unsafe_ads_have_no_destination(): void {
		ServingState::ad( 7, array( 'cloak' => '1', 'url' => 'https://advertiser.example/' ), 'draft' );
		ServingState::ad( 8, array( 'cloak' => '0', 'url' => 'https://advertiser.example/' ) );
		ServingState::ad( 9, array( 'cloak' => '1', 'url' => 'javascript:alert(1)' ) );

		$this->assertSame( '', Cloak::destination( 7 ) );
		$this->assertSame( '', Cloak::destination( 8 ) );
		$this->assertSame( '', Cloak::destination( 9 ) );
		$this->assertSame( '', Cloak::destination( 404 ) );
	}

	public function test_following_the_cloak_address_redirects_and_writes_no_statistics(): void {
		ServingState::ad( 7, array( 'cloak' => '1', 'url' => 'https://advertiser.example/deal' ) );
		$wpdb              = new ServingWpdb();
		$GLOBALS['wpdb']   = $wpdb;
		$_GET['aegis_go']  = '7';

		try {
			( new Cloak() )->redirect();
			$this->fail( 'The visitor should have been redirected.' );
		} catch ( ServingRedirect $redirect ) {
			$this->assertSame( 'https://advertiser.example/deal', $redirect->url );
		}

		$this->assertSame( array(), $wpdb->queries, 'A request to the cloak address alone (a bot, a link preview) is not a click.' );
	}

	public function test_an_unknown_ad_is_a_404_not_a_redirect(): void {
		$_GET['aegis_go'] = '404';

		$this->expectException( ServingDie::class );

		( new Cloak() )->redirect();
	}
}
