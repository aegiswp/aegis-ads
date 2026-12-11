<?php
declare( strict_types=1 );

namespace AegisAds\Tests\Unit\Serving;

use Aegis\Ads\Placements\Engine;
use PHPUnit\Framework\TestCase;

/**
 * Clearance rules: keep an in-content ad off headings and images.
 */
final class ClearanceTest extends TestCase {

	/**
	 * Elements p, p, h2, p, figure, p, p with offsets in order.
	 *
	 * @return array{0: list<array{0: string, 1: int, 2: int}>, 1: list<array{0: string, 1: int, 2: int}>}
	 */
	private static function article(): array {
		$elements = array(
			array( 'p', 0, 10 ),
			array( 'p', 10, 20 ),
			array( 'h2', 20, 30 ),
			array( 'p', 30, 40 ),
			array( 'figure', 40, 50 ),
			array( 'p', 50, 60 ),
			array( 'p', 60, 70 ),
		);

		return array( array_values( array_filter( $elements, static fn ( array $e ): bool => $e[0] === 'p' ) ), $elements );
	}

	public function test_off_uses_the_wanted_paragraph(): void {
		[ $paragraphs, $elements ] = self::article();

		$this->assertSame( 1, Engine::clear_paragraph( $paragraphs, $elements, 1, 'off' ) );
		$this->assertSame( 2, Engine::clear_paragraph( $paragraphs, $elements, 2, '' ) );
	}

	public function test_headings_move_an_ad_that_would_sit_just_before_one(): void {
		[ $paragraphs, $elements ] = self::article();

		// Paragraph 2 (index 1) is followed by the h2, so the next clear paragraph, index 2, is used.
		$this->assertSame( 2, Engine::clear_paragraph( $paragraphs, $elements, 1, 'headings' ) );
		$this->assertSame( 0, Engine::clear_paragraph( $paragraphs, $elements, 0, 'headings' ) );
	}

	public function test_images_keep_an_ad_off_both_sides_of_one(): void {
		[ $paragraphs, $elements ] = self::article();

		// Index 2 is the paragraph right before the figure, so an ad after it would touch the image. Index 3 is
		// the paragraph after the figure: an ad after it has a paragraph on each side.
		$this->assertSame( 3, Engine::clear_paragraph( $paragraphs, $elements, 2, 'images' ) );
		$this->assertSame( 3, Engine::clear_paragraph( $paragraphs, $elements, 3, 'images' ) );
	}

	public function test_both_rules_together(): void {
		[ $paragraphs, $elements ] = self::article();

		$this->assertSame( 0, Engine::clear_paragraph( $paragraphs, $elements, 0, 'both' ) );
		// Index 1 is before the heading, and index 2 is before the figure, so the first clear one is index 3.
		$this->assertSame( 3, Engine::clear_paragraph( $paragraphs, $elements, 1, 'both' ) );
	}

	public function test_it_looks_backwards_when_nothing_after_is_clear(): void {
		[ $paragraphs, $elements ] = self::article();

		// The last paragraph (index 4) ends the article. Under images the figure sits before index 3 only.
		$this->assertSame( 4, Engine::clear_paragraph( $paragraphs, $elements, 4, 'images' ) );

		$elements = array( array( 'p', 0, 10 ), array( 'p', 10, 20 ), array( 'figure', 20, 30 ) );
		$only     = array( $elements[0], $elements[1] );

		$this->assertSame( 0, Engine::clear_paragraph( $only, $elements, 1, 'images' ) );
	}

	public function test_no_paragraph_means_no_spot(): void {
		$this->assertSame( -1, Engine::clear_paragraph( array(), array(), 0, 'both' ) );
		[ $paragraphs, $elements ] = self::article();
		$this->assertSame( -1, Engine::clear_paragraph( $paragraphs, $elements, 9, 'off' ) );
	}
}
