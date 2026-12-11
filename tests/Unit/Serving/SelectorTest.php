<?php
declare( strict_types=1 );

namespace AegisAds\Tests\Unit\Serving;

use Aegis\Ads\Placements\Placements;
use PHPUnit\Framework\TestCase;

/**
 * The selector a placement may hold.
 */
final class SelectorTest extends TestCase {

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function selectors(): array {
		return array(
			'class and tag'      => array( '.entry-content h2', '.entry-content h2' ),
			'id'                 => array( '#comments', '#comments' ),
			'child and sibling'  => array( 'main > article + section', 'main > article + section' ),
			'attribute'          => array( 'a[href^="https://x.test"]', 'a[href^="https://x.test"]' ),
			'pseudo class'       => array( 'p:nth-of-type(2)', 'p:nth-of-type(2)' ),
			'list'               => array( 'h2, h3', 'h2, h3' ),
			'trimmed'            => array( '  .a  ', '.a' ),
			'empty'              => array( '', '' ),
			'markup'             => array( '<script>alert(1)</script>', '' ),
			'closing a rule'     => array( '.a{color:red}', '' ),
			'a semicolon'        => array( '.a; .b', '' ),
			'a backslash'        => array( '.a\62', '' ),
			'too long'           => array( str_repeat( 'a', 201 ), '' ),
		);
	}

	public function test_the_new_placement_types_survive_saving(): void {
		$excerpt = Placements::sanitize( array( 'type' => 'excerpt', 'position' => 'before', 'every' => '2', 'max' => '5' ) );

		$this->assertSame( 'excerpt', $excerpt['type'] );
		$this->assertSame( 'before', $excerpt['position'] );
		$this->assertSame( 2, $excerpt['every'] );
		$this->assertSame( 5, $excerpt['max'] );

		$selector = Placements::sanitize( array( 'type' => 'selector', 'selector' => '#comments', 'position' => 'prepend', 'occurrence' => '2', 'clearance' => 'both' ) );

		$this->assertSame( 'selector', $selector['type'] );
		$this->assertSame( '#comments', $selector['selector'] );
		$this->assertSame( 'prepend', $selector['position'] );
		$this->assertSame( 2, $selector['occurrence'] );
		$this->assertSame( 'both', $selector['clearance'] );

		$bad = Placements::sanitize( array( 'type' => 'selector', 'selector' => '<b>', 'position' => 'sideways', 'clearance' => 'x' ) );

		$this->assertSame( '', $bad['selector'] );
		$this->assertSame( 'off', $bad['clearance'] );
	}

	/**
	 * @dataProvider selectors
	 */
	public function test_only_selector_characters_are_kept( string $input, string $expected ): void {
		$this->assertSame( $expected, Placements::clean_selector( $input ) );
	}
}
