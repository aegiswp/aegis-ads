<?php
declare( strict_types=1 );

namespace AegisAds\Tests\Unit\Rest;

use Aegis\Ads\Rest\Controller;
use AegisTests\Framework\Wp;
use PHPUnit\Framework\TestCase;

final class AdsTxtSaveTest extends TestCase {

	protected function setUp(): void {
		Wp::reset();
	}

	private function problem( array $input ) {
		$method = new \ReflectionMethod( Controller::class, 'ads_txt_problem' );

		return $method->invoke( null, $input );
	}

	public function test_a_value_that_would_be_dropped_is_refused(): void {
		$this->assertInstanceOf( \WP_Error::class, $this->problem( array( 'owner_domain' => 'not a domain' ) ) );
		$this->assertInstanceOf( \WP_Error::class, $this->problem( array( 'manager_domain' => 'agency' ) ) );
		$this->assertInstanceOf(
			\WP_Error::class,
			$this->problem( array( 'manager_domain' => 'agency.example', 'manager_country' => 'u1' ) )
		);
	}

	public function test_empty_and_cleanable_values_pass(): void {
		$this->assertNull( $this->problem( array() ) );
		$this->assertNull( $this->problem( array( 'owner_domain' => ' https://Example.com/about ' ) ) );
		$this->assertNull( $this->problem( array( 'manager_domain' => 'agency.example', 'manager_country' => 'us' ) ) );
		// A country without a manager is not used.
		$this->assertNull( $this->problem( array( 'manager_country' => 'u1' ) ) );
	}
}
