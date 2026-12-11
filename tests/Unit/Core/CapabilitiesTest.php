<?php
declare( strict_types=1 );

namespace Aegis\Ads {
	if ( ! function_exists( __NAMESPACE__ . '\\apply_filters' ) ) {
		function apply_filters( $hook, $value ) { // phpcs:ignore
			return $GLOBALS['aegis_ads_test_capabilities'] ?? $value;
		}
	}
}

namespace AegisAds\Tests\Unit\Core {

	use Aegis\Ads\Plugin;
	use PHPUnit\Framework\Attributes\PreserveGlobalState;
	use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
	use PHPUnit\Framework\TestCase;

	/**
	 * Pro features are on only when an add-on lists them.
	 */
	#[RunTestsInSeparateProcesses]
	#[PreserveGlobalState( false )]
	final class CapabilitiesTest extends TestCase {

		public function test_nothing_is_on_without_an_add_on(): void {
			$this->assertSame( array(), Plugin::capabilities() );
			$this->assertFalse( Plugin::can( 'groups' ) );
		}

		public function test_only_listed_features_are_on(): void {
			$GLOBALS['aegis_ads_test_capabilities'] = array( 'groups', 'groups', 7 );

			$this->assertSame( array( 'groups' ), Plugin::capabilities() );
			$this->assertTrue( Plugin::can( 'groups' ) );
			$this->assertFalse( Plugin::can( 'insights' ) );
		}
	}
}
