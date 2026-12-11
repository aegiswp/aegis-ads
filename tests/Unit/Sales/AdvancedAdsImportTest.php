<?php
declare( strict_types=1 );

namespace AegisAds\Tests\Unit\Sales;

use Aegis\Ads\Content\AdvancedAds;
use PHPUnit\Framework\TestCase;

/**
 * An Advanced Ads export (written by that plugin's own XML encoder) becomes an Aegis Ads package.
 */
final class AdvancedAdsImportTest extends TestCase {

	/**
	 * @return array<string, mixed>
	 */
	private function package(): array {
		$xml     = (string) file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/advanced-ads-export.xml' );
		$package = AdvancedAds::convert( $xml );

		$this->assertIsArray( $package );

		return $package;
	}

	/**
	 * @param list<array<string, mixed>> $rows Rows.
	 * @return array<string, array<string, mixed>>
	 */
	private function by( array $rows, string $field ): array {
		return array_column( $rows, null, $field );
	}

	public function test_it_recognises_the_file(): void {
		$xml = (string) file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/advanced-ads-export.xml' );

		$this->assertTrue( AdvancedAds::looks_like( $xml ) );
		$this->assertFalse( AdvancedAds::looks_like( '{"format":"aegis-ads"}' ) );
	}

	public function test_html_and_image_ads_come_over_and_the_rest_are_listed(): void {
		$package = $this->package();
		$ads     = $this->by( $package['ads'], 'key' );

		$this->assertSame( array( 'aa-11', 'aa-12' ), array_keys( $ads ) );

		$this->assertSame( 'html', $ads['aa-11']['settings']['type'] );
		$this->assertSame( '<div class="x">Buy & save</div>', $ads['aa-11']['settings']['html'] );
		$this->assertSame( 'Banner <b>top</b>', $ads['aa-11']['title'] );
		$this->assertSame( '300x250', $ads['aa-11']['settings']['size'] );
		$this->assertSame( '2030-01-01T00:00', $ads['aa-11']['settings']['end'] );
		$this->assertSame( 'Spring sale', $ads['aa-11']['settings']['notes'] );
		$this->assertSame( 'publish', $ads['aa-11']['status'] );

		$this->assertSame( 'image', $ads['aa-12']['settings']['type'] );
		$this->assertSame( 'https://old.example/wp-content/uploads/a.png', $ads['aa-12']['settings']['image_url'] );
		$this->assertSame( 'https://shop.example/?a=1&b=2', $ads['aa-12']['settings']['url'] );
		$this->assertSame( '728x90', $ads['aa-12']['settings']['size'] );

		$notes = implode( "\n", $package['notes'] );
		$this->assertStringContainsString( 'PHP ad', $notes );
		$this->assertStringContainsString( 'adsense', $notes );
		$this->assertStringContainsString( 'conditions', $notes );
	}

	public function test_placements_match_where_they_can(): void {
		$package    = $this->package();
		$placements = $this->by( $package['placements'], 'id' );

		$this->assertSame( array( 'aa-21', 'aa-22', 'aa-24', 'aa-25' ), array_keys( $placements ) );

		$this->assertSame( 'hook', $placements['aa-21']['type'] );
		$this->assertSame( 'aegis_before_content', $placements['aa-21']['hook'] );
		$this->assertSame( 'ad:aa-11', $placements['aa-21']['ad'] );
		$this->assertSame( '1', $placements['aa-21']['enabled'] );

		$this->assertSame( 'content', $placements['aa-22']['type'] );
		$this->assertSame( 'after_paragraph', $placements['aa-22']['position'] );
		$this->assertSame( 3, $placements['aa-22']['paragraph'] );
		$this->assertSame( 'group:aa_g_7', $placements['aa-22']['ad'] );

		// Before the 2nd paragraph is after the 1st; a draft stays off.
		$this->assertSame( 1, $placements['aa-24']['paragraph'] );
		$this->assertSame( '0', $placements['aa-24']['enabled'] );

		// A placement pointing at an ad that is not in the file is kept, but off.
		$this->assertSame( '', $placements['aa-25']['ad'] );
		$this->assertSame( '0', $placements['aa-25']['enabled'] );

		$notes = implode( "\n", $package['notes'] );
		$this->assertStringContainsString( 'sidebar_widget', $notes );
		$this->assertStringContainsString( 'from the bottom', $notes );
	}

	public function test_groups_keep_their_ads_and_scaled_weights(): void {
		$groups = $this->package()['groups'];

		$this->assertCount( 1, $groups );
		$this->assertSame( 'aa_g_7', $groups[0]['id'] );
		$this->assertSame( 'Rotation', $groups[0]['name'] );
		$this->assertSame( 'weighted', $groups[0]['mode'] );
		$this->assertSame(
			array(
				array(
					'key'    => 'aa-11',
					'weight' => 100,
				),
				array(
					'key'    => 'aa-12',
					'weight' => 50,
				),
			),
			$groups[0]['ads']
		);
	}

	public function test_the_package_has_the_aegis_format(): void {
		$package = $this->package();

		$this->assertSame( 'aegis-ads', $package['format'] );
		$this->assertSame( 1, $package['version'] );
	}

	public function test_files_that_are_not_exports_or_that_are_unsafe_are_refused(): void {
		foreach ( array( '', 'not xml', '<other-root/>', '<advads-export><ads type="array"/></advads-export><!-- ok -->' . str_repeat( ' ', 8388700 ) ) as $text ) {
			$this->assertInstanceOf( \WP_Error::class, AdvancedAds::convert( $text ) );
		}

		$bomb = '<?xml version="1.0"?><!DOCTYPE x [<!ENTITY a "aaaa">]><advads-export><ads type="array"><item key="0" type="array"><post_title type="string">&a;</post_title></item></ads></advads-export>';
		$this->assertInstanceOf( \WP_Error::class, AdvancedAds::convert( $bomb ) );
	}

	public function test_an_export_with_no_ads_gives_an_empty_package(): void {
		$package = AdvancedAds::convert( '<advads-export><options type="array"><item key="x" type="numeric">1</item></options></advads-export>' );

		$this->assertSame( array(), $package['ads'] );
		$this->assertSame( array(), $package['placements'] );
		$this->assertStringContainsString( 'settings are not imported', implode( ' ', $package['notes'] ) );
	}
}
