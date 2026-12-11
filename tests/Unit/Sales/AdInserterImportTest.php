<?php
declare( strict_types=1 );

namespace AegisAds\Tests\Unit\Sales;

use Aegis\Ads\Content\AdInserter;
use PHPUnit\Framework\TestCase;

/**
 * Ad Inserter's saved settings become an Aegis Ads package.
 */
final class AdInserterImportTest extends TestCase {

	/**
	 * @return array<mixed>
	 */
	private function options(): array {
		return array(
			1        => array(
				'name'               => 'Top banner',
				'code'               => '<div class="promo">Buy</div>',
				'display_type'       => 1,
				'display_on_pages'   => '1',
				'detect_viewport_1'  => 1,
				'detect_viewport_2'  => 0,
				'detect_viewport_3'  => 0,
			),
			2        => array(
				'name'             => 'Mid content',
				'code'             => '<a href="https://shop.example/?a=1&amp;b=2"><img src="https://old.example/a.png" alt="Sale"></a>',
				'display_type'     => 6,
				'paragraph_number' => 4,
			),
			3        => array(
				'name'             => 'Before 3rd',
				'code'             => '<script async src="https://pagead2.googlesyndication.com/pagead/js/adsbygoogle.js"></script><ins class="adsbygoogle"></ins>',
				'display_type'     => 5,
				'paragraph_number' => 3,
				'display_on_posts'    => '0',
				'display_on_homepage' => '1',
			),
			4        => array(
				'name' => 'Empty',
				'code' => '',
			),
			5        => array(
				'name' => 'Has PHP',
				'code' => '<?php echo 1;',
			),
			6        => array(
				'name'         => 'Odd position',
				'code'         => '<p>x</p>',
				'display_type' => 9,
			),
			'h'      => array(
				'code' => '<meta name="x">',
			),
			'f'      => array(
				'name' => 'Footer',
				'code' => '<i>f</i>',
			),
			'a'      => array(
				'name' => 'Manual',
				'code' => '<i>manual</i>',
			),
			'global' => array( 'MINIMUM_USER_ROLE' => 'administrator' ),
		);
	}

	/**
	 * @param array<string, mixed> $package Package.
	 * @return array<string, array<string, mixed>>
	 */
	private function by( array $package, string $list, string $field ): array {
		return array_column( $package[ $list ], null, $field );
	}

	public function test_blocks_become_ads(): void {
		$package = AdInserter::map( $this->options() );
		$ads     = $this->by( $package, 'ads', 'key' );

		$this->assertSame( array( 'ai-1', 'ai-2', 'ai-3', 'ai-6', 'ai-h', 'ai-f', 'ai-a' ), array_keys( $ads ) );
		$this->assertSame( 'Top banner', $ads['ai-1']['title'] );
		$this->assertSame( 'html', $ads['ai-1']['settings']['type'] );
		$this->assertSame( '<div class="promo">Buy</div>', $ads['ai-1']['settings']['html'] );

		$this->assertSame( 'image', $ads['ai-2']['settings']['type'] );
		$this->assertSame( 'https://shop.example/?a=1&b=2', $ads['ai-2']['settings']['url'] );
		$this->assertSame( 'https://old.example/a.png', $ads['ai-2']['settings']['image_url'] );
		$this->assertSame( 'Sale', $ads['ai-2']['settings']['alt'] );

		$this->assertSame( 'html', $ads['ai-3']['settings']['type'] );
		$this->assertSame( 'Block h', $ads['ai-h']['title'] );

		$notes = implode( "\n", $package['notes'] );
		$this->assertStringContainsString( 'Has PHP', $notes );
		$this->assertStringContainsString( 'AdSense', $notes );
		$this->assertStringNotContainsString( 'Empty', $notes );
	}

	public function test_real_settings_store_only_what_differs_from_the_defaults(): void {
		$package    = AdInserter::map(
			array(
				1 => array(
					'name'         => 'Footer position',
					'code'         => '<i>x</i>',
					'display_type' => '13',
				),
			)
		);
		$placements = $this->by( $package, 'placements', 'id' );

		$this->assertSame( 'wp_footer', $placements['ai-1']['hook'] );
		$this->assertSame( array( 'singular' ), $placements['ai-1']['targeting']['page_types'] );
		$this->assertSame( array( 'post' ), $placements['ai-1']['targeting']['post_types'] );
	}

	public function test_insertion_positions_become_placements(): void {
		$package    = AdInserter::map( $this->options() );
		$placements = $this->by( $package, 'placements', 'id' );

		$this->assertSame( array( 'ai-1', 'ai-2', 'ai-3', 'ai-h', 'ai-f' ), array_keys( $placements ) );

		$this->assertSame( 'aegis_before_content', $placements['ai-1']['hook'] );
		$this->assertSame( 'ad:ai-1', $placements['ai-1']['ad'] );
		$this->assertSame( array( 'singular' ), $placements['ai-1']['targeting']['page_types'] );
		$this->assertSame( array( 'desktop' ), $placements['ai-1']['targeting']['devices'] );

		$this->assertSame( 'content', $placements['ai-2']['type'] );
		$this->assertSame( 'after_paragraph', $placements['ai-2']['position'] );
		$this->assertSame( 4, $placements['ai-2']['paragraph'] );

		// Before the 3rd paragraph is after the 2nd.
		$this->assertSame( 2, $placements['ai-3']['paragraph'] );
		$this->assertSame( array( 'front' ), $placements['ai-3']['targeting']['page_types'] );

		$this->assertSame( 'wp_body_open', $placements['ai-h']['hook'] );
		$this->assertSame( 'wp_footer', $placements['ai-f']['hook'] );

		$this->assertStringContainsString( 'Odd position', implode( "\n", $package['notes'] ) );
	}

	public function test_the_stored_text_forms_are_read(): void {
		$options = array( 1 => array( 'name' => 'A', 'code' => '<b>a</b>' ) );

		foreach ( array( ':AI:' . base64_encode( serialize( $options ) ), serialize( $options ), (string) json_encode( $options ) ) as $text ) {
			$package = AdInserter::convert( $text );

			$this->assertIsArray( $package, $text );
			$this->assertCount( 1, $package['ads'] );
		}
	}

	public function test_text_that_is_not_settings_is_refused(): void {
		foreach ( array( '', 'hello', '<advads-export/>', ':AI:' . base64_encode( 'not serialized' ), 'a:1:{i:0;O:8:"stdClass":0:{}}x' ) as $text ) {
			$result = AdInserter::convert( $text );

			if ( is_array( $result ) ) {
				// A serialized object is turned into an incomplete class, never run; it has no blocks.
				$this->assertSame( array(), $result['ads'], $text );
			} else {
				$this->assertInstanceOf( \WP_Error::class, $result, $text );
			}
		}
	}

	public function test_it_recognises_the_text(): void {
		$this->assertTrue( AdInserter::looks_like( ':AI:abc' ) );
		$this->assertTrue( AdInserter::looks_like( 'a:1:{i:0;i:1;}' ) );
		$this->assertFalse( AdInserter::looks_like( '{"format":"aegis-ads"}' ) );
		$this->assertFalse( AdInserter::looks_like( '<advads-export>' ) );
	}
}
