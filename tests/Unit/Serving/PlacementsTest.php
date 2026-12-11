<?php
declare( strict_types=1 );

namespace AegisAds\Tests\Unit\Serving;

use Aegis\Ads\Placements\Placements;
use AegisAds\Tests\Support\ServingState;
use AegisAds\Tests\Support\ServingTestCase;

/**
 * Placement hook validation and the layout starters.
 */
final class PlacementsTest extends ServingTestCase {

	public function test_core_boot_and_filter_hooks_are_refused(): void {
		foreach ( array( 'all', 'shutdown', 'init', 'template_redirect', 'wp', 'the_content', 'the_title', 'body_class' ) as $hook ) {
			$this->assertFalse( Placements::hook_allowed( $hook ), $hook );
			$this->assertSame( '', Placements::sanitize( array( 'hook' => $hook ) )['hook'], $hook . ' is not saved.' );
		}
	}

	public function test_output_hooks_and_existing_values_are_accepted(): void {
		foreach ( array( 'aegis_after_header', 'aegis_before_content', 'wp_footer', 'wp_body_open', 'my_theme_hero_slot', 'astra-before-header' ) as $hook ) {
			$this->assertTrue( Placements::hook_allowed( $hook ), $hook );
			$this->assertSame( $hook, Placements::sanitize( array( 'hook' => $hook ) )['hook'], $hook );
		}
	}

	public function test_hook_text_is_normalised_before_it_is_checked(): void {
		$this->assertSame( '', Placements::sanitize( array( 'hook' => 'SHUTDOWN ' ) )['hook'] );
		$this->assertSame( 'wp_footer', Placements::sanitize( array( 'hook' => ' WP_Footer ' ) )['hook'] );
	}

	public function test_a_missing_hook_gets_the_default(): void {
		$this->assertSame( 'aegis_after_header', Placements::sanitize( array() )['hook'] );
	}

	public function test_layout_starters_are_offered_to_an_older_site_without_listing_ids_twice(): void {
		ServingState::$options[ Placements::OPTION ] = array(
			Placements::sanitize( array( 'id' => 'in_article', 'type' => 'content' ) ),
			Placements::sanitize( array( 'id' => 'ad_grid', 'type' => 'grid' ) ),
		);

		Placements::ensure_starters();

		$ids = array_column( (array) ServingState::$options[ Placements::OPTION ], 'id' );

		$this->assertSame( array( 'in_article', 'ad_grid', 'ad_slider', 'parallax', 'page_skin' ), $ids, 'Missing layout starters are added; the existing grid and non-layout starters are not duplicated or added.' );
		$this->assertSame( '1', ServingState::$options[ Placements::LAYOUTS ] );
	}

	public function test_layout_starters_are_offered_once(): void {
		ServingState::$options[ Placements::OPTION ] = array();
		ServingState::$options[ Placements::LAYOUTS ] = '1';

		Placements::ensure_starters();

		$this->assertSame( array(), ServingState::$options[ Placements::OPTION ] );
	}

	public function test_new_ids_carry_the_prefix_and_are_short(): void {
		$this->assertMatchesRegularExpression( '/^pl_[a-f0-9]{8}$/', Placements::new_id() );
		$this->assertMatchesRegularExpression( '/^g_[a-f0-9]{8}$/', Placements::new_id( 'g_' ) );
	}
}
