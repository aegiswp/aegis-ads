<?php
declare( strict_types=1 );

namespace AegisAds\Tests\Unit\Sales;

use Aegis\Ads\Ads\Ad;
use Aegis\Ads\Ads\ReportLinks;
use Aegis\Ads\Ads\PostType;
use Aegis\Ads\Sales\Bookings;
use Aegis\Ads\Sales\Privacy;
use AegisAds\Tests\Support\CoreState;
use AegisAds\Tests\Support\ServingState;
use AegisAds\Tests\Support\TermState;
use PHPUnit\Framework\TestCase;

/**
 * Export and erasure of advertiser records and bookings.
 */
final class PrivacyTest extends TestCase {

	protected function setUp(): void {
		CoreState::reset();
		TermState::reset();
		ServingState::reset();
		TermState::$users['buyer@example.test'] = (object) array( 'ID' => 42 );
		TermState::add(
			3,
			PostType::ADVERTISER,
			'Pat Buyer',
			array(
				'_aegis_ads_email' => 'buyer@example.test',
				'_aegis_ads_user'  => 42,
				'_aegis_ads_notes' => 'Prefers email',
			)
		);
		TermState::add( 4, PostType::ADVERTISER, 'Someone Else', array( '_aegis_ads_email' => 'other@example.test' ) );
		TermState::add( 7, PostType::CAMPAIGN, 'Spring', array( '_aegis_ads_advertiser' => 3 ) );
		TermState::$meta[7][ ReportLinks::META ] = 'LegacyPlainToken';
	}

	protected function tearDown(): void {
		CoreState::reset();
		TermState::reset();
	}

	private function book( string $status ): void {
		CoreState::$options[ Bookings::OPTION ] = array(
			array(
				'id'            => 'bk_1',
				'order_id'      => 100,
				'user_id'       => 42,
				'advertiser_id' => 3,
				'campaign_id'   => 7,
				'status'        => $status,
				'start'         => '2027-01-01',
				'end'           => '2027-01-31',
				'url'           => 'https://buyer.example.test/',
				'alt'           => 'Buy from Pat',
			),
		);
	}

	public function test_export_lists_only_this_persons_records(): void {
		$this->book( 'ended' );

		$export = ( new Privacy() )->export( 'buyer@example.test' );
		$flat   = (string) json_encode( $export['data'] );

		$this->assertTrue( $export['done'] );
		$this->assertCount( 2, $export['data'] );
		$this->assertStringContainsString( 'Pat Buyer', $flat );
		$this->assertStringNotContainsString( 'Someone Else', $flat );
		$this->assertSame( array(), ( new Privacy() )->export( '' )['data'] );
	}

	public function test_erasing_after_the_flight_removes_details_and_the_report_link(): void {
		$this->book( 'ended' );

		$result = ( new Privacy() )->erase( 'buyer@example.test' );

		$this->assertTrue( $result['items_removed'] );
		$this->assertFalse( $result['items_retained'] );
		$this->assertSame( 'Removed advertiser 3', TermState::$terms[3]->name );
		$this->assertSame( 'removed-advertiser-3', TermState::$terms[3]->slug );
		$this->assertSame( array(), TermState::$meta[3] );
		$this->assertArrayNotHasKey( ReportLinks::META, TermState::$meta[7] );
		$booking = Bookings::all()[0];
		$this->assertSame( array( 0, '', '', 100 ), array( $booking['user_id'], $booking['url'], $booking['alt'], $booking['order_id'] ) );
		$this->assertSame( 'Someone Else', TermState::$terms[4]->name );
		$this->assertSame( 'other@example.test', TermState::$meta[4]['_aegis_ads_email'] );
	}

	public function test_erasing_clears_the_link_and_description_from_the_booking_ad(): void {
		$this->book( 'rejected' );
		CoreState::$options[ Bookings::OPTION ][0]['ad_id'] = 55;
		ServingState::$posts[55]                            = array(
			'post_type'    => PostType::POST_TYPE,
			'post_status'  => 'trash',
			'post_title'   => 'Package',
			'post_content' => '',
		);
		ServingState::$meta[55][ Ad::META ]                 = (string) json_encode(
			array(
				'type' => 'image',
				'url'  => 'https://buyer.example.test/',
				'alt'  => 'Buy from Pat',
				'size' => '728x90',
			)
		);
		Ad::flush();

		( new Privacy() )->erase( 'buyer@example.test' );

		$ad = Ad::get( 55 );
		$this->assertSame( array( '', '', '728x90' ), array( $ad['url'], $ad['alt'], $ad['size'] ) );
	}

	public function test_an_advertiser_with_a_running_campaign_and_no_booking_is_kept(): void {
		TermState::$meta[7]['_aegis_ads_end'] = '';

		$result = ( new Privacy() )->erase( 'buyer@example.test' );

		$this->assertFalse( $result['items_removed'] );
		$this->assertTrue( $result['items_retained'] );
		$this->assertStringContainsString( 'campaign', $result['messages'][0] );
		$this->assertSame( 'Pat Buyer', TermState::$terms[3]->name );
		$this->assertArrayHasKey( ReportLinks::META, TermState::$meta[7] );
	}

	public function test_an_advertiser_credited_on_a_published_post_is_kept(): void {
		$this->book( 'ended' );
		TermState::$sponsors = array( '3' );

		$result = ( new Privacy() )->erase( 'buyer@example.test' );

		$this->assertTrue( $result['items_retained'] );
		$this->assertStringContainsString( 'sponsor', $result['messages'][0] );
		$this->assertSame( 'Pat Buyer', TermState::$terms[3]->name );
	}

	public function test_a_running_booking_is_kept_and_explained(): void {
		$this->book( 'live' );

		$result = ( new Privacy() )->erase( 'buyer@example.test' );

		$this->assertFalse( $result['items_removed'] );
		$this->assertTrue( $result['items_retained'] );
		$this->assertStringContainsString( '#100', $result['messages'][0] );
		$this->assertSame( 'Pat Buyer', TermState::$terms[3]->name );
		$this->assertSame( 42, Bookings::all()[0]['user_id'] );
		$this->assertArrayHasKey( ReportLinks::META, TermState::$meta[7] );
	}
}
