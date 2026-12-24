<?php
declare( strict_types=1 );

namespace AegisAds\Tests\Unit\Frontend;

use Aegis\Ads\Frontend\Optimizers;
use AegisTests\Framework\Wp;
use PHPUnit\Framework\TestCase;

/**
 * The ads script is kept out of the delay and defer lists of optimiser plugins.
 */
final class OptimizersTest extends TestCase {

	protected function setUp(): void {
		Wp::$hooks = array();
	}

	public function test_it_hooks_the_filters_of_the_supported_optimisers(): void {
		( new Optimizers() )->init();

		$tags = array_column( Wp::$hooks, 'tag' );

		foreach ( array( 'perfmatters_delay_js_exclusions', 'rocket_delay_js_exclusions', 'rocket_exclude_defer_js', 'autoptimize_filter_js_exclude' ) as $tag ) {
			$this->assertContains( $tag, $tags );
		}
	}

	public function test_an_array_list_keeps_its_entries_and_gains_the_ads_script_once(): void {
		$list = ( new Optimizers() )->add( array( 'other', 'aegis-ads' ) );

		$this->assertSame( array( 'other', 'aegis-ads', 'aegisAds' ), $list );
	}

	public function test_a_comma_list_stays_a_comma_list(): void {
		$optimizers = new Optimizers();

		$this->assertSame( 'wp-includes/js, aegis-ads, aegisAds', $optimizers->add_to_list( 'wp-includes/js' ) );
		$this->assertSame( 'aegis-ads, aegisAds', $optimizers->add_to_list( '' ) );
		$this->assertSame( array( 'x', 'aegis-ads', 'aegisAds' ), $optimizers->add_to_list( array( 'x' ) ) );
	}
}
