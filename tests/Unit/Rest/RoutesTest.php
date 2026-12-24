<?php
declare( strict_types=1 );

namespace AegisAds\Tests\Unit\Rest;

use Aegis\Ads\Rest\Controller;
use AegisAds\Tests\Support\RestState;
use AegisTests\Framework\Wp;
use PHPUnit\Framework\TestCase;
use WP_Error;

final class RoutesTest extends TestCase {

	protected function setUp(): void {
		Wp::reset();
		RestState::reset();
	}

	protected function tearDown(): void {
		Wp::reset();
	}

	/**
	 * @return list<array{route: string, endpoint: array<string, mixed>}>
	 */
	private function endpoints(): array {
		( new Controller() )->routes();

		$out = array();

		foreach ( Wp::$rest_routes as $registered ) {
			$args = $registered['args'];

			foreach ( isset( $args['callback'] ) ? array( $args ) : $args as $endpoint ) {
				$out[] = array(
					'route'    => $registered['route'],
					'endpoint' => $endpoint,
				);
			}
		}

		return $out;
	}

	public function test_every_route_has_a_permission_callback_and_args(): void {
		$endpoints = $this->endpoints();

		$this->assertGreaterThan( 25, count( $endpoints ) );

		foreach ( $endpoints as $item ) {
			$label = $item['endpoint']['methods'] . ' ' . $item['route'];

			$this->assertArrayHasKey( 'permission_callback', $item['endpoint'], $label );
			$this->assertArrayHasKey( 'args', $item['endpoint'], $label );
			$this->assertIsArray( $item['endpoint']['args'], $label );

			foreach ( $item['endpoint']['args'] as $name => $arg ) {
				$this->assertArrayHasKey( 'type', $arg, "$label: $name" );
				$this->assertArrayHasKey( 'sanitize_callback', $arg, "$label: $name" );
				$this->assertArrayHasKey( 'validate_callback', $arg, "$label: $name" );
			}
		}
	}

	public function test_only_the_tracker_is_public(): void {
		foreach ( $this->endpoints() as $item ) {
			$public = $item['endpoint']['permission_callback'] === '__return_true';

			$this->assertSame( $item['route'] === '/track', $public, $item['route'] );
		}
	}

	public function test_routes_with_an_id_validate_it(): void {
		foreach ( $this->endpoints() as $item ) {
			if ( strpos( $item['route'], '(?P<id>' ) !== false ) {
				$this->assertArrayHasKey( 'id', $item['endpoint']['args'], $item['route'] );
			}
		}
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	private function permission_caps( string $route, string $method ): array {
		foreach ( $this->endpoints() as $item ) {
			if ( $item['route'] === $route && $item['endpoint']['methods'] === $method ) {
				Wp::$caps_checked = array();
				call_user_func( $item['endpoint']['permission_callback'] );

				return Wp::$caps_checked;
			}
		}

		$this->fail( "No $method $route" );
	}

	public function test_preview_needs_the_manage_capability(): void {
		$caps = $this->permission_caps( '/ads/(?P<id>\d+)/preview', 'GET' );

		$this->assertSame( array( 'aegis_ads_manage' ), $caps );
	}

	public function test_editor_pickers_stay_open_to_editors(): void {
		$this->assertSame( array( 'edit_posts' ), $this->permission_caps( '/ads', 'GET' ) );
		$this->assertSame( array( 'aegis_ads_manage' ), $this->permission_caps( '/sponsors', 'GET' ) );
		$this->assertSame( array( 'aegis_ads_manage' ), $this->permission_caps( '/ads', 'POST' ) );
	}

	public function test_site_wide_actions_are_open_to_the_ads_manager(): void {
		foreach ( array( array( '/google', 'POST' ), array( '/adstxt', 'POST' ), array( '/reset', 'POST' ), array( '/package', 'GET' ), array( '/package', 'POST' ), array( '/sample', 'POST' ) ) as $case ) {
			$this->assertSame( array( 'aegis_ads_manage' ), $this->permission_caps( $case[0], $case[1] ), $case[0] . ' ' . $case[1] );
		}
	}

	public function test_the_prebid_script_address_is_for_administrators_only(): void {
		$request = new \WP_REST_Request( 'POST', '/aegis-ads/v1/networks/prebid' );
		$request->set_param( 'key', 'prebid' );
		Wp::$caps_checked = array();
		Controller::can_save_network( $request );
		$this->assertSame( array( 'manage_options' ), Wp::$caps_checked );

		$request->set_param( 'key', 'adsense' );
		Wp::$caps_checked = array();
		Controller::can_save_network( $request );
		$this->assertSame( array( 'aegis_ads_manage' ), Wp::$caps_checked );
	}

	public function test_uint_arg_accepts_empty_and_numbers_but_not_negatives_or_text(): void {
		$validate = Controller::arg_uint( 100 )['validate_callback'];

		$this->assertTrue( $validate( '' ) );
		$this->assertTrue( $validate( '7' ) );
		$this->assertTrue( $validate( 100 ) );
		$this->assertFalse( $validate( 101 ) );
		$this->assertFalse( $validate( '-1' ) );
		$this->assertFalse( $validate( 'abc' ) );
		$this->assertFalse( $validate( array( 1 ) ) );
	}

	public function test_text_arg_enforces_its_length_and_rejects_arrays(): void {
		$validate = Controller::arg_text( 5 )['validate_callback'];

		$this->assertTrue( $validate( 'short' ) );
		$this->assertFalse( $validate( 'too long' ) );
		$this->assertFalse( $validate( array( 'a' ) ) );
	}

	public function test_enum_and_date_args(): void {
		$days = Controller::arg_enum( array( 7, 30, 90, 365 ) )['validate_callback'];
		$this->assertTrue( $days( '30' ) );
		$this->assertFalse( $days( '31' ) );

		$goal = Controller::arg_enum( array( 'none', 'clicks' ), true )['validate_callback'];
		$this->assertTrue( $goal( '' ) );
		$this->assertTrue( $goal( 'clicks' ) );
		$this->assertFalse( $goal( 'budget' ) );

		$date = Controller::arg_date()['validate_callback'];
		$this->assertTrue( $date( '2026-02-28' ) );
		$this->assertFalse( $date( '2026-02-30' ) );
		$this->assertFalse( $date( '' ) );
		$this->assertTrue( Controller::arg_date( true )['validate_callback']( '' ) );
	}

	public function test_deleting_a_term_reports_what_happened(): void {
		RestState::$term_result = true;
		$this->assertSame( array( 'deleted' => true ), Controller::delete_term( 5, 'aegis_campaign' ) );

		RestState::$term_result = false;
		$missing                = Controller::delete_term( 5, 'aegis_campaign' );
		$this->assertInstanceOf( WP_Error::class, $missing );
		$this->assertSame( 404, $missing->data['status'] );

		RestState::$term_result = 0;
		$default                = Controller::delete_term( 5, 'aegis_campaign' );
		$this->assertInstanceOf( WP_Error::class, $default );
		$this->assertSame( 400, $default->data['status'] );

		RestState::$term_result = new WP_Error( 'invalid_taxonomy', 'No' );
		$this->assertSame( 'invalid_taxonomy', Controller::delete_term( 5, 'nope' )->get_error_code() );
	}
}
