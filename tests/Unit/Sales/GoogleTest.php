<?php
declare( strict_types=1 );

namespace AegisAds\Tests\Unit\Sales;

use Aegis\Ads\Networks\Google;
use Aegis\Ads\Networks\Networks;
use PHPUnit\Framework\TestCase;

/**
 * Google token replies, AdSense ids, and the Prebid script URL check.
 */
final class GoogleTest extends TestCase {

	public function test_a_good_token_reply_is_returned(): void {
		$reply = Google::parse_token_response( 200, '{"access_token":"ya29.x","expires_in":3599}' );

		$this->assertIsArray( $reply );
		$this->assertSame( 'ya29.x', $reply['access_token'] );
	}

	public function test_a_revoked_token_is_an_error_even_with_a_200_status(): void {
		$reply = Google::parse_token_response( 200, '{"error":"invalid_grant","error_description":"Token has been expired or revoked."}' );

		$this->assertInstanceOf( \WP_Error::class, $reply );
	}

	public function test_http_errors_and_bad_bodies_are_errors(): void {
		$this->assertInstanceOf( \WP_Error::class, Google::parse_token_response( 400, '{"access_token":"x"}' ) );
		$this->assertInstanceOf( \WP_Error::class, Google::parse_token_response( 500, '' ) );
		$this->assertInstanceOf( \WP_Error::class, Google::parse_token_response( 200, '<html>proxy error</html>' ) );
		$this->assertInstanceOf( \WP_Error::class, Google::parse_token_response( 200, 'null' ) );
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function slots(): array {
		return array(
			'bare slot'                 => array( '1234567890', '1234567890' ),
			'publisher and slot, slash' => array( 'pub-1234567890123456/9876543210', '9876543210' ),
			'ca-pub and slot, colon'    => array( 'ca-pub-1234567890123456:9876543210', '9876543210' ),
			'surrounding space'         => array( '  9876543210  ', '9876543210' ),
			'publisher id alone'        => array( 'ca-pub-1234567890123456', '' ),
			'short number'              => array( '123', '' ),
			'letters'                   => array( 'abc', '' ),
			'empty'                     => array( '', '' ),
			'resource name'             => array( 'accounts/pub-1/adclients/ca-pub-1/adunits/5551234567', '5551234567' ),
		);
	}

	/**
	 * @dataProvider slots
	 */
	public function test_adsense_slot_is_the_last_segment_not_every_digit_joined( string $input, string $expected ): void {
		$this->assertSame( $expected, Google::adsense_slot( $input ) );
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function script_urls(): array {
		return array(
			'https build'      => array( 'https://cdn.example.com/prebid.js', 'https://cdn.example.com/prebid.js' ),
			'surrounding ws'   => array( '  https://cdn.example.com/prebid.js ', 'https://cdn.example.com/prebid.js' ),
			'plain http'       => array( 'http://cdn.example.com/prebid.js', '' ),
			'javascript'       => array( 'javascript:alert(1)', '' ),
			'data'             => array( 'data:text/javascript,alert(1)', '' ),
			'relative path'    => array( '/wp-content/prebid.js', '' ),
			'protocol-relative' => array( '//cdn.example.com/prebid.js', '' ),
			'no host'          => array( 'https:///prebid.js', '' ),
			'empty'            => array( '', '' ),
		);
	}

	/**
	 * @dataProvider script_urls
	 */
	public function test_prebid_script_url_must_be_an_absolute_https_url( string $input, string $expected ): void {
		$this->assertSame( $expected, Networks::script_url( $input ) );
	}
}
