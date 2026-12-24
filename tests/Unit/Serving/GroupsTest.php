<?php
declare( strict_types=1 );

namespace AegisAds\Tests\Unit\Serving;

use Aegis\Ads\Ads\GroupStore;
use Aegis\Ads\Ads\Groups;
use AegisAds\Tests\Support\CoreState;
use AegisAds\Tests\Support\ServingState;
use AegisAds\Tests\Support\ServingTestCase;
use AegisTests\Framework\Wp;
use WP_REST_Request;

/**
 * Weighted groups work without Aegis Pro; ordered rotation and A/B tests need it.
 */
final class GroupsTest extends ServingTestCase {

	private function pro( bool $on ): void {
		$list = $on ? array( 'groups' ) : array();

		Wp::$filter_results['aegis_ads_capabilities'] = $list;
		// CapabilitiesTest defines a namespaced apply_filters that reads this when the whole suite runs in one process.
		$GLOBALS['aegis_ads_test_capabilities'] = $list;
	}

	protected function tearDown(): void {
		unset( $GLOBALS['aegis_ads_test_capabilities'] );
		parent::tearDown();
	}

	private function group( string $mode, array $ads, array $extra = array() ): void {
		$groups = array(
			array_merge(
				array(
					'id'   => 'g_one',
					'name' => 'Header',
					'mode' => $mode,
					'ads'  => $ads,
				),
				$extra
			),
		);

		// GroupStore reads and writes through whichever option stand-in the suite loaded first.
		ServingState::$options[ GroupStore::OPTION ] = $groups;
		CoreState::$options[ GroupStore::OPTION ]    = $groups;
	}

	private function html_ad( int $id ): void {
		ServingState::ad( $id, array( 'type' => 'html', 'html' => '<b>AD' . $id . '</b>' ) );
	}

	public function test_without_pro_only_weighted_rotation_is_available(): void {
		$this->pro( false );

		$this->assertSame( 'weighted', Groups::mode( 'weighted' ) );
		$this->assertSame( 'weighted', Groups::mode( 'ordered' ) );
		$this->assertSame( 'weighted', Groups::mode( 'ab' ) );
		$this->assertSame( 'weighted', Groups::mode( 'nonsense' ) );
	}

	public function test_with_pro_ordered_rotation_and_ab_tests_are_kept(): void {
		$this->pro( true );

		$this->assertSame( 'ordered', Groups::mode( 'ordered' ) );
		$this->assertSame( 'ab', Groups::mode( 'ab' ) );
		$this->assertSame( 'weighted', Groups::mode( 'nonsense' ) );
	}

	public function test_every_variant_is_printed_with_its_weight(): void {
		$this->pro( false );
		$this->html_ad( 7 );
		$this->html_ad( 8 );
		$this->group( 'weighted', array( array( 'id' => 7, 'weight' => 3 ), array( 'id' => 8, 'weight' => 1 ) ) );

		$html = ( new Groups() )->render( '', 'g_one', 'in_article', array() );

		$this->assertStringContainsString( 'class="aegis-ad-group" data-group="g_one" data-mode="weighted"', $html );
		$this->assertStringContainsString( '<template data-weight="3">', $html );
		$this->assertStringContainsString( '<template data-weight="1">', $html );
		$this->assertStringContainsString( 'AD7', $html );
		$this->assertStringContainsString( 'AD8', $html );
	}

	public function test_a_stored_ab_group_rotates_by_weight_when_pro_is_off(): void {
		$this->pro( false );
		$this->html_ad( 7 );
		$this->html_ad( 8 );
		$this->group( 'ab', array( array( 'id' => 7, 'weight' => 5 ), array( 'id' => 8, 'weight' => 5 ) ), array( 'winner' => 8 ) );

		$html = ( new Groups() )->render( '', 'g_one', 'in_article', array() );

		$this->assertStringContainsString( 'data-mode="weighted"', $html );
		$this->assertStringContainsString( 'AD7', $html, 'The stored winner is ignored while Pro is off.' );
	}

	public function test_a_missing_or_empty_group_prints_nothing(): void {
		$this->pro( false );
		$this->group( 'weighted', array() );

		$this->assertSame( '', ( new Groups() )->render( '', 'g_one', 'in_article', array() ) );
		$this->assertSame( '', ( new Groups() )->render( '', 'g_missing', 'in_article', array() ) );
	}

	public function test_saving_clamps_weights_and_downgrades_pro_modes(): void {
		$this->pro( false );

		$GLOBALS['wpdb'] = new class() {
			public string $prefix = 'wp_';

			public function prepare( string $query, ...$args ): string {
				return $query;
			}

			public function get_results( string $query, $output = null ): array {
				return array();
			}
		};

		$request = new WP_REST_Request( 'POST', '/groups' );
		$request->set_body(
			(string) json_encode(
				array(
					'groups' => array(
						array(
							'id'   => 'g_one',
							'name' => 'Header',
							'mode' => 'ab',
							'ads'  => array(
								array( 'id' => 7, 'weight' => 500 ),
								array( 'id' => 8, 'weight' => 0 ),
								array( 'id' => 0, 'weight' => 4 ),
							),
						),
					),
				)
			)
		);

		try {
			( new Groups() )->save( $request );
		} catch ( \TypeError ) {
			// The rest_ensure_response() stand-in returns an array, not a WP_REST_Response; the groups are saved by then.
		}

		$saved = ( CoreState::$options[ GroupStore::OPTION ] ?? ServingState::$options[ GroupStore::OPTION ] )[0];

		$this->assertSame( 'weighted', $saved['mode'] );
		$this->assertSame( array( 100, 1 ), array_column( $saved['ads'], 'weight' ) );
		$this->assertCount( 2, $saved['ads'], 'An item with no ad is dropped.' );
		$this->assertSame( 0, $saved['winner'] );
	}
}
