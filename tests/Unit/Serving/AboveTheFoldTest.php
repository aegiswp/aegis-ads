<?php
declare( strict_types=1 );

namespace AegisAds\Tests\Unit\Serving;

use Aegis\Ads\Ads\Renderer;
use PHPUnit\Framework\TestCase;

/**
 * Image ads at the top of the page load at once; the rest stay lazy.
 */
final class AboveTheFoldTest extends TestCase {

	private const IMG = '<img class="aegis-ad__image" src="a.png" width="728" height="90" loading="lazy" decoding="async">';

	protected function setUp(): void {
		$prop = new \ReflectionProperty( Renderer::class, 'priority_given' );
		$prop->setValue( null, false );
	}

	public function test_a_top_placement_loads_at_once_and_the_first_gets_priority(): void {
		$first = Renderer::unlazy_above_the_fold( self::IMG, 'below_header' );

		$this->assertStringContainsString( 'loading="eager" fetchpriority="high"', $first );
		$this->assertStringNotContainsString( 'lazy', $first );

		$second = Renderer::unlazy_above_the_fold( self::IMG, 'above_content' );

		$this->assertStringContainsString( 'loading="eager"', $second );
		$this->assertStringNotContainsString( 'fetchpriority', $second );
	}

	public function test_other_placements_stay_lazy(): void {
		foreach ( array( 'in_article', 'sidebar', 'in_feed', 'sticky_footer', 'manual', '' ) as $placement ) {
			$this->assertSame( self::IMG, Renderer::unlazy_above_the_fold( self::IMG, $placement ), $placement );
		}
	}
}
