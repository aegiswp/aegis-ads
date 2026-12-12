<?php
declare( strict_types=1 );

namespace AegisAds\Tests\Unit\Rest;

use Aegis\Ads\Placements\Placements;
use Aegis\Ads\Rest\Controller;
use AegisTests\Framework\Wp;
use PHPUnit\Framework\TestCase;

final class PlaceTest extends TestCase {

	protected function setUp(): void {
		Wp::reset();
		Placements::save( array( array( 'id' => 'px', 'type' => 'parallax' ) ) );
	}

	private function click( array $body ) {
		$request = new \WP_REST_Request();
		$request->set_body( (string) json_encode( array( 'id' => 'px' ) + $body ) );

		return ( new \ReflectionClass( Controller::class ) )->newInstanceWithoutConstructor()->place( $request );
	}

	public function test_a_parallax_placement_stays_parallax(): void {
		$this->click(
			array(
				'type'      => 'content',
				'position'  => 'before_heading',
				'paragraph' => 2,
			)
		);

		$saved = Placements::get( 'px' );
		$this->assertSame( 'parallax', $saved['type'] );
		$this->assertSame( 'before_heading', $saved['position'] );
		$this->assertSame( 2, $saved['paragraph'] );
	}

	public function test_a_parallax_placement_takes_no_theme_location(): void {
		$this->assertInstanceOf( \WP_Error::class, $this->click( array( 'type' => 'hook', 'hook' => 'aegis_after_header' ) ) );
		$this->assertSame( 'parallax', Placements::get( 'px' )['type'] );
	}
}
