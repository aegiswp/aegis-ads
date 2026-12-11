<?php
declare( strict_types=1 );

namespace AegisAds\Tests\Unit\Core;

use Aegis\Ads\Networks\Networks;
use AegisAds\Tests\Support\CoreState;
use AegisAds\Tests\Support\ServingState;
use PHPUnit\Framework\TestCase;

/**
 * Who may set a script address that loads on every page.
 */
final class NetworkScriptTest extends TestCase {

	private const STORED = 'https://cdn.example.com/prebid.js';

	protected function setUp(): void {
		parent::setUp();

		CoreState::$options = array( Networks::OPTION => array( 'prebid' => array( 'script_url' => self::STORED ) ) );
		ServingState::$caps = array( 'manage_options' => true );
		self::flush();
	}

	protected function tearDown(): void {
		ServingState::$caps = array();
		CoreState::$options = array();
		self::flush();

		parent::tearDown();
	}

	private static function flush(): void {
		$cache = new \ReflectionProperty( Networks::class, 'cache' );
		$cache->setAccessible( true );
		$cache->setValue( null, null );
	}

	private static function saved( string $url ): string {
		Networks::save(
			'prebid',
			array(
				'enabled'    => '1',
				'script_url' => $url,
			)
		);

		return (string) CoreState::$options[ Networks::OPTION ]['prebid']['script_url'];
	}

	public function test_without_unfiltered_html_the_stored_address_is_kept(): void {
		$this->assertSame( self::STORED, self::saved( 'https://evil.example.net/x.js' ) );
	}

	public function test_without_unfiltered_html_the_address_can_still_be_cleared(): void {
		$this->assertSame( '', self::saved( '' ) );
	}

	public function test_with_unfiltered_html_the_address_changes(): void {
		ServingState::$caps['unfiltered_html'] = true;

		$this->assertSame( 'https://other.example.com/prebid.js', self::saved( 'https://other.example.com/prebid.js' ) );
	}
}
