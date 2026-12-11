<?php
declare( strict_types=1 );

namespace AegisAds\Tests\Unit\Sales;

use Aegis\Ads\Ads\ReportLinks;
use Aegis\Ads\Ads\PostType;
use AegisAds\Tests\Support\CoreState;
use AegisAds\Tests\Support\RestState;
use AegisAds\Tests\Support\TermState;
use PHPUnit\Framework\TestCase;

/**
 * Advertiser report links are stored encrypted and stop working after their last day.
 */
final class ReportLinkTest extends TestCase {

	private string $today;

	protected function setUp(): void {
		CoreState::reset();
		TermState::reset();
		$this->today      = RestState::$today;
		RestState::$today = '2027-03-01';
		TermState::add( 7, PostType::CAMPAIGN, 'Spring', array( '_aegis_ads_end' => '2027-03-31' ) );
	}

	protected function tearDown(): void {
		RestState::$today = $this->today;
		CoreState::reset();
		TermState::reset();
	}

	public function test_a_new_token_is_stored_encrypted_and_opens_its_campaign(): void {
		$token = ReportLinks::issue( 7 );

		$this->assertNotSame( '', $token );
		$this->assertStringStartsWith( 'aegis-enc:v1:', TermState::$meta[7][ ReportLinks::META ] );
		$this->assertStringNotContainsString( $token, implode( ' ', TermState::$meta[7] ) );
		$this->assertSame( 7, ReportLinks::campaign_for( $token ) );
		$this->assertSame( $token, ReportLinks::token( 7 ), 'The link can still be shown again.' );
		$this->assertSame( 0, ReportLinks::campaign_for( $token . 'x' ) );
		$this->assertSame( 0, ReportLinks::campaign_for( '' ) );
	}

	public function test_the_link_lasts_the_campaign_and_the_grace_period_then_stops(): void {
		$token = ReportLinks::issue( 7 );

		RestState::$today = '2027-06-29';
		$this->assertSame( 7, ReportLinks::campaign_for( $token ), '90 days after 31 March.' );

		RestState::$today = '2027-06-30';
		$this->assertSame( 0, ReportLinks::campaign_for( $token ) );
		$this->assertSame( '', ReportLinks::link_for( 7 ) );
	}

	public function test_the_last_day_rules(): void {
		$this->assertSame( '2027-06-29', ReportLinks::last_day( '2027-03-31', '2027-03-01' ) );
		$this->assertSame( '2027-08-30', ReportLinks::last_day( '2027-03-31', '2027-06-01' ), 'Made after the end.' );
		$this->assertSame( '2028-02-29', ReportLinks::last_day( '', '2027-03-01' ), 'No end date.' );
		$this->assertSame( '', ReportLinks::last_day( '', 'nonsense' ) );
	}

	public function test_an_old_plain_text_link_works_and_is_sealed_when_used(): void {
		TermState::$meta[7][ ReportLinks::META ] = 'LegacyPlainToken';

		$this->assertSame( 7, ReportLinks::campaign_for( 'LegacyPlainToken' ) );
		$this->assertStringStartsWith( 'aegis-enc:v1:', TermState::$meta[7][ ReportLinks::META ] );
		$this->assertSame( 7, ReportLinks::campaign_for( 'LegacyPlainToken' ), 'Still works once sealed.' );
	}

	public function test_an_old_link_of_a_long_ended_campaign_no_longer_works(): void {
		TermState::$meta[7] = array(
			'_aegis_ads_end'       => '2026-01-31',
			ReportLinks::META => 'LegacyPlainToken',
		);

		$this->assertSame( 0, ReportLinks::campaign_for( 'LegacyPlainToken' ) );
	}

	public function test_nothing_is_stored_when_encryption_is_unavailable(): void {
		CoreState::$encrypt_works = false;

		$this->assertSame( '', ReportLinks::issue( 7 ) );
		$this->assertArrayNotHasKey( ReportLinks::META, TermState::$meta[7] );
	}

	public function test_revoking_removes_the_link(): void {
		$token = ReportLinks::issue( 7 );
		ReportLinks::revoke( 7 );

		$this->assertSame( 0, ReportLinks::campaign_for( $token ) );
		$this->assertSame( array( '_aegis_ads_end' => '2027-03-31' ), TermState::$meta[7] );
	}
}
