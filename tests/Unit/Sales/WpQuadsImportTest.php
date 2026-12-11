<?php
declare( strict_types=1 );

namespace AegisAds\Tests\Unit\Sales;

use Aegis\Ads\Content\WpQuads;
use PHPUnit\Framework\TestCase;

/**
 * WP QUADS settings become an Aegis Ads package.
 */
final class WpQuadsImportTest extends TestCase {

	/**
	 * @return array<string, mixed>
	 */
	private function settings(): array {
		return array(
			'ads' => array(
				'ad1' => array(
					'ad_id'            => 1,
					'label'            => 'Top code',
					'ad_type'          => 'plain_text',
					'code'             => '<div>buy</div>',
					'position'         => 'beginning_of_post',
					'visibility_include' => array( array( 'type' => array( 'value' => 'post_type' ) ) ),
				),
				'ad2' => array(
					'ad_id'              => 2,
					'label'              => 'Banner',
					'ad_type'            => 'ad_image',
					'image_src'          => 'https://old.example/b.png',
					'image_redirect_url' => 'https://shop.example/?a=1&amp;b=2',
					'banner_ad_width'    => 728,
					'banner_ad_height'   => 90,
					'position'           => 'after_paragraph',
					'paragraph_number'   => 3,
				),
				'ad3' => array(
					'ad_id'               => 3,
					'label'               => 'Loop',
					'ad_type'             => 'loop_ads',
					'loop_add_title'      => 'Loop & card',
					'loop_add_link'       => 'https://shop.example/',
					'position'            => 'amp_ads_in_loops',
					'ads_loop_number'     => 4,
					'display_after_every' => true,
				),
				'ad4' => array(
					'ad_id'   => 4,
					'label'   => 'Random',
					'ad_type' => 'random_ads',
					'position' => 'end_of_post',
					'ads_list' => array( array( 'value' => 1 ), array( 'value' => 2 ), array( 'value' => 99 ) ),
				),
				'ad5' => array(
					'ad_id'    => 5,
					'label'    => 'AdSense',
					'ad_type'  => 'adsense',
					'position' => 'end_of_post',
				),
				'ad6' => array(
					'ad_id'    => 6,
					'label'    => 'Odd',
					'ad_type'  => 'plain_text',
					'code'     => '<p>x</p>',
					'position' => 'ad_after_class',
				),
				'ad7' => array(
					'ad_id'   => 7,
					'label'   => 'PHP',
					'ad_type' => 'plain_text',
					'code'    => '<?php echo 1;',
				),
			),
		);
	}

	/**
	 * @param array<string, mixed> $package Package.
	 * @return array<string, array<string, mixed>>
	 */
	private function by( array $package, string $list, string $field ): array {
		return array_column( $package[ $list ], null, $field );
	}

	public function test_ads_and_groups_come_over(): void {
		$package = WpQuads::map( $this->settings() );
		$ads     = $this->by( $package, 'ads', 'key' );

		$this->assertSame( array( 'quads-1', 'quads-2', 'quads-3', 'quads-6' ), array_keys( $ads ) );
		$this->assertSame( 'html', $ads['quads-1']['settings']['type'] );
		$this->assertSame( '<div>buy</div>', $ads['quads-1']['settings']['html'] );
		$this->assertSame( 'image', $ads['quads-2']['settings']['type'] );
		$this->assertSame( 'https://shop.example/?a=1&b=2', $ads['quads-2']['settings']['url'] );
		$this->assertSame( '728x90', $ads['quads-2']['settings']['size'] );

		$this->assertCount( 1, $package['groups'] );
		$this->assertSame( 'quads_g_4', $package['groups'][0]['id'] );
		$this->assertSame( array( 'quads-1', 'quads-2' ), array_column( $package['groups'][0]['ads'], 'key' ) );

		$notes = implode( "\n", $package['notes'] );
		$this->assertStringContainsString( 'AdSense', $notes );
		$this->assertStringContainsString( 'PHP', $notes );
		$this->assertStringContainsString( 'visibility or targeting', $notes );
	}

	public function test_positions_become_placements(): void {
		$package    = WpQuads::map( $this->settings() );
		$placements = $this->by( $package, 'placements', 'id' );

		$this->assertSame( array( 'quads-1', 'quads-2', 'quads-3', 'quads-4' ), array_keys( $placements ) );
		$this->assertSame( 'aegis_before_content', $placements['quads-1']['hook'] );
		$this->assertSame( 'ad:quads-1', $placements['quads-1']['ad'] );
		$this->assertSame( 'after_paragraph', $placements['quads-2']['position'] );
		$this->assertSame( 3, $placements['quads-2']['paragraph'] );
		$this->assertSame( 'archive', $placements['quads-3']['type'] );
		$this->assertSame( 4, $placements['quads-3']['every'] );
		$this->assertSame( 'group:quads_g_4', $placements['quads-4']['ad'] );
		$this->assertSame( 'aegis_after_content', $placements['quads-4']['hook'] );

		$this->assertStringContainsString( 'ad_after_class', implode( "\n", $package['notes'] ) );
	}

	public function test_show_on_rules_and_paragraph_repeat_come_over(): void {
		$rule    = static fn ( string $type, string $value ): array => array(
			'type'      => array( 'value' => $type ),
			'value'     => array( 'value' => $value ),
			'condition' => 'OR',
		);
		$ad      = static fn ( int $id, array $rules ): array => array(
			'ad_id'              => $id,
			'ad_type'            => 'plain_text',
			'code'               => '<i>x</i>',
			'position'           => 'after_paragraph',
			'paragraph_number'   => 2,
			'repeat_paragraph'   => true,
			'visibility_include' => $rules,
		);
		$package = WpQuads::map(
			array(
				'ads' => array(
					$ad( 1, array( $rule( 'post_type', 'post' ), $rule( 'post_type', 'page' ) ) ),
					$ad( 2, array( $rule( 'general', 'show_globally' ) ) ),
					$ad( 3, array( $rule( 'post_category', '4' ) ) ),
				),
			)
		);
		$by      = array_column( $package['placements'], null, 'id' );

		$this->assertSame( 'every', $by['quads-1']['position'] );
		$this->assertSame( 2, $by['quads-1']['every'] );
		$this->assertSame( array( 'post', 'page' ), $by['quads-1']['targeting']['post_types'] );
		$this->assertArrayNotHasKey( 'targeting', $by['quads-2'] );

		// Only the category rule is left for the owner to set again.
		$this->assertCount( 1, $package['notes'] );
	}

	public function test_only_quads_settings_are_accepted(): void {
		$this->assertTrue( WpQuads::looks_like( $this->settings() ) );
		$this->assertFalse( WpQuads::looks_like( array( 'format' => 'aegis-ads', 'ads' => array( array( 'ad_type' => 'x' ) ) ) ) );
		$this->assertFalse( WpQuads::looks_like( array( 'ads' => array( array( 'title' => 'x' ) ) ) ) );

		foreach ( array( '', 'nope', '[]', '{"ads":[]}', '{"format":"aegis-ads"}' ) as $text ) {
			$this->assertInstanceOf( \WP_Error::class, WpQuads::convert( $text ), $text );
		}

		$this->assertIsArray( WpQuads::convert( (string) json_encode( $this->settings() ) ) );
	}
}
