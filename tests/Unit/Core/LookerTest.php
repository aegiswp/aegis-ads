<?php
declare( strict_types=1 );

namespace AegisAds\Tests\Unit\Core;

use Aegis\Ads\Insights\Looker;
use Aegis\Ads\Settings;
use AegisAds\Tests\Support\CoreState;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use WP_Error;
use WP_REST_Request;

/**
 * The Looker Studio feed answers only to the current token, whatever form it is stored in.
 */
final class LookerTest extends TestCase {

	protected function setUp(): void {
		CoreState::reset();
		$this->forget_cache();
		Settings::take_new_token();
	}

	protected function tearDown(): void {
		$this->forget_cache();
		CoreState::reset();
	}

	private function forget_cache(): void {
		( new ReflectionProperty( Settings::class, 'cache' ) )->setValue( null, null );
	}

	private function enable(): string {
		Settings::save( array( 'looker' => '1' ) );

		return Settings::take_new_token();
	}

	public function test_the_current_token_is_accepted_although_it_is_stored_encrypted(): void {
		$token = $this->enable();

		$this->assertTrue( Looker::authorised( $token ) );
	}

	public function test_a_wrong_or_missing_token_is_refused(): void {
		$token = $this->enable();

		$this->assertFalse( Looker::authorised( '' ) );
		$this->assertFalse( Looker::authorised( $token . 'x' ) );
		$this->assertFalse( Looker::authorised( 'aegis-enc:v1:' . base64_encode( strrev( $token ) ) ), 'The stored form is not a credential.' );
	}

	public function test_the_feed_is_refused_while_it_is_switched_off(): void {
		$token = $this->enable();
		Settings::save( array( 'looker' => '0' ) );

		$this->assertFalse( Looker::authorised( $token ) );
	}

	public function test_an_old_plain_text_token_keeps_working(): void {
		CoreState::$options[ Settings::OPTION ] = array(
			'looker'       => '1',
			'looker_token' => 'legacyplaintexttoken',
		);

		$this->assertTrue( Looker::authorised( 'legacyplaintexttoken' ) );
		$this->assertFalse( Looker::authorised( 'other' ) );
	}

	public function test_the_old_token_stops_working_after_a_rotation(): void {
		$old = $this->enable();
		Settings::save( array( 'looker' => '1' ), true );
		$new = Settings::take_new_token();

		$this->assertFalse( Looker::authorised( $old ) );
		$this->assertTrue( Looker::authorised( $new ) );
	}

	public function test_the_route_answers_403_without_the_token(): void {
		$this->enable();
		$request = new WP_REST_Request( 'GET', '/aegis-ads/v1/looker' );

		$response = ( new Looker() )->feed( $request );

		$this->assertInstanceOf( WP_Error::class, $response );
		$this->assertSame( array( 'status' => 403 ), $response->data );
	}
}
