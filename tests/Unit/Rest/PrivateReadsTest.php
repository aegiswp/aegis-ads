<?php
declare( strict_types=1 );

namespace AegisAds\Tests\Unit\Rest;

use Aegis\Ads\Rest\PrivatePostsController;
use Aegis\Ads\Rest\PrivateTermsController;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Core REST reads of ads and advertisers take the ads capability.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class PrivateReadsTest extends TestCase {

	protected function setUp(): void {
		require_once dirname( __DIR__, 2 ) . '/fixtures/core-rest-controllers.php';
	}

	public function test_without_the_capability_nothing_is_read(): void {
		$GLOBALS['aegis_ads_private_can'] = false;

		foreach ( array( new PrivatePostsController(), new PrivateTermsController() ) as $controller ) {
			$this->assertSame( 'rest_forbidden', $controller->get_items_permissions_check( null )->get_error_code() );
			$this->assertSame( 'rest_forbidden', $controller->get_item_permissions_check( null )->get_error_code() );
		}

		$this->assertFalse( ( new PrivatePostsController() )->check_read_permission( null ) );
	}

	public function test_a_manager_gets_the_usual_checks(): void {
		$GLOBALS['aegis_ads_private_can'] = true;

		foreach ( array( new PrivatePostsController(), new PrivateTermsController() ) as $controller ) {
			$this->assertTrue( $controller->get_items_permissions_check( null ) );
			$this->assertTrue( $controller->get_item_permissions_check( null ) );
		}

		$this->assertTrue( ( new PrivatePostsController() )->check_read_permission( null ) );
	}
}
