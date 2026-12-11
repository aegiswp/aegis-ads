<?php
declare( strict_types=1 );

namespace AegisAds\Tests\Unit\Sales;

use Aegis\Ads\Content\Transfer;
use PHPUnit\Framework\TestCase;

/**
 * What an imported package is allowed to bring in.
 */
final class TransferTest extends TestCase {

	/**
	 * A PNG header that claims a size. Only the header is read when the dimensions are checked.
	 */
	private static function png( int $width, int $height ): string {
		return "\x89PNG\r\n\x1a\n" . pack( 'N', 13 ) . 'IHDR' . pack( 'NN', $width, $height ) . "\x08\x02\x00\x00\x00" . 'abcd';
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function pack( string $site ): array {
		return array(
			'site'        => $site,
			'advertisers' => array( array( 'key' => 'advertiser-3', 'name' => 'A' ) ),
			'campaigns'   => array( array( 'key' => 'campaign-5', 'advertiser' => 'advertiser-3' ) ),
			'ads'         => array( array( 'key' => 'ad-12', 'settings' => array( 'advertiser' => 'advertiser-3', 'campaign' => '' ) ) ),
			'placements'  => array( array( 'id' => 'below_header', 'ad' => 'ad:ad-12' ), array( 'id' => 'footer', 'ad' => 'group:g1' ) ),
			'groups'      => array( array( 'ads' => array( array( 'key' => 'ad-12', 'weight' => 1 ) ) ) ),
		);
	}

	public function test_a_file_from_another_site_cannot_overwrite_this_sites_items(): void {
		$out = Transfer::keep_foreign_keys_apart( self::pack( 'othersite123' ) );

		$this->assertNotSame( 'ad-12', $out['ads'][0]['key'] );
		$this->assertStringStartsWith( 'x', $out['ads'][0]['key'] );
		$this->assertStringEndsWith( '-ad-12', $out['ads'][0]['key'] );
		$this->assertSame( 'ad:' . $out['ads'][0]['key'], $out['placements'][0]['ad'] );
		$this->assertSame( 'group:g1', $out['placements'][1]['ad'] );
		$this->assertSame( $out['ads'][0]['key'], $out['groups'][0]['ads'][0]['key'] );
		$this->assertSame( $out['advertisers'][0]['key'], $out['campaigns'][0]['advertiser'] );
		$this->assertSame( $out['advertisers'][0]['key'], $out['ads'][0]['settings']['advertiser'] );
		$this->assertSame( '', $out['ads'][0]['settings']['campaign'] );
	}

	public function test_a_file_with_no_site_is_kept_apart_and_the_same_file_maps_the_same_way(): void {
		$a = Transfer::keep_foreign_keys_apart( self::pack( '' ) );
		$b = Transfer::keep_foreign_keys_apart( self::pack( '' ) );

		$this->assertSame( $a, $b );
		$this->assertNotSame( 'ad-12', $a['ads'][0]['key'] );
	}

	public function test_this_sites_own_backup_and_the_sample_keep_their_keys(): void {
		$own = self::pack( Transfer::site_id() );
		$this->assertSame( $own, Transfer::keep_foreign_keys_apart( $own ) );

		$sample           = self::pack( '' );
		$sample['sample'] = true;
		$this->assertSame( $sample, Transfer::keep_foreign_keys_apart( $sample ) );
	}

	public function test_today_and_offsets_count_from_the_same_day(): void {
		$this->assertSame( '2026-11-20', Transfer::expand_date( '{{today}}', '2026-11-20' ) );
		$this->assertSame( '2027-01-19', Transfer::expand_date( '{{today+60}}', '2026-11-20' ) );
		$this->assertSame( '2026-11-21', Transfer::expand_date( '{{today+1}}', '2026-11-20' ) );
	}

	public function test_an_offset_near_midnight_does_not_drift_a_day(): void {
		$this->assertSame( '2026-03-01', Transfer::expand_date( '{{today+1}}', '2026-02-28' ) );
		$this->assertSame( '2026-12-31', Transfer::expand_date( '{{today+365}}', '2025-12-31' ) );
	}

	public function test_real_dates_and_unknown_placeholders_are_left_alone(): void {
		$this->assertSame( '2026-05-01', Transfer::expand_date( '2026-05-01', '2026-11-20' ) );
		$this->assertSame( '', Transfer::expand_date( '', '2026-11-20' ) );
		$this->assertSame( '{{today-5}}', Transfer::expand_date( '{{today-5}}', '2026-11-20' ) );
		$this->assertSame( '{{today+99999}}', Transfer::expand_date( '{{today+99999}}', '2026-11-20' ) );
	}

	public function test_the_pictures_in_the_package_win_over_the_ids_in_it(): void {
		$is_image = static fn ( int $id ): bool => in_array( $id, array( 7, 9 ), true );

		$this->assertSame( 7, Transfer::choose_image( 7, 9, $is_image ) );
		$this->assertSame( 9, Transfer::choose_image( 0, 9, $is_image ), 'No packed picture: keep what the item has.' );
		$this->assertSame( 9, Transfer::choose_image( 55, 9, $is_image ), 'A packed id that is not an image is ignored.' );
		$this->assertSame( 0, Transfer::choose_image( 0, 55, $is_image ) );
		$this->assertSame( 0, Transfer::choose_image( 0, 0, $is_image ) );
	}

	public function test_a_normal_image_is_accepted(): void {
		$tiny = (string) base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==', true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

		$this->assertSame( 'image/png', Transfer::checked_image_mime( $tiny ) );
		$this->assertSame( 'image/png', Transfer::checked_image_mime( self::png( 4000, 4000 ) ), '16 million pixels is the limit.' );
	}

	public function test_an_image_with_too_many_pixels_is_refused_before_decoding(): void {
		$this->assertSame( '', Transfer::checked_image_mime( self::png( 4001, 4000 ) ) );
		$this->assertSame( '', Transfer::checked_image_mime( self::png( 60000, 60000 ) ) );
		$this->assertSame( '', Transfer::checked_image_mime( self::png( 0, 100 ) ) );
	}

	public function test_oversized_empty_and_non_image_bytes_are_refused(): void {
		$this->assertSame( '', Transfer::checked_image_mime( '' ) );
		$this->assertSame( '', Transfer::checked_image_mime( 'not an image' ) );
		$this->assertSame( '', Transfer::checked_image_mime( self::png( 10, 10 ) . str_repeat( 'x', 1500000 ) ), 'Over 1.5 MB.' );
		$this->assertSame( '', Transfer::checked_image_mime( '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"></svg>' ), 'SVG is never stored.' );
	}

	public function test_a_package_over_the_size_limit_is_refused_before_anything_is_imported(): void {
		$result = Transfer::import(
			array(
				'format'  => 'aegis-ads',
				'version' => 1,
				'ads'     => array( array( 'key' => 'x', 'content' => str_repeat( 'a', 16000100 ) ) ),
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'aegis_ads_package', $result->get_error_code() );
	}

	public function test_a_package_with_too_many_images_is_refused(): void {
		$images = array();

		for ( $i = 0; $i < 101; ++$i ) {
			$images[ 'img' . $i ] = array( 'data' => '' );
		}

		$result = Transfer::import(
			array(
				'format'  => 'aegis-ads',
				'version' => 1,
				'images'  => $images,
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
	}

	public function test_a_file_that_is_not_a_package_is_refused(): void {
		$this->assertInstanceOf( \WP_Error::class, Transfer::import( array( 'format' => 'something-else' ) ) );
		$this->assertInstanceOf( \WP_Error::class, Transfer::import( array( 'format' => 'aegis-ads', 'version' => 2 ) ) );
	}
}
