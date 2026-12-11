<?php
declare( strict_types=1 );

namespace AegisAds\Tests\Unit\Blocks;

use Aegis\Ads\Blocks\Registry;
use AegisAds\Tests\Support\BlocksState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RegistryTest extends TestCase {

	protected function setUp(): void {
		BlocksState::reset();
	}

	protected function tearDown(): void {
		BlocksState::reset();
	}

	/**
	 * @return array<string, array{string, bool, bool}>
	 */
	public static function routes(): array {
		return array(
			'block renderer for an editor'      => array( '/wp/v2/block-renderer/aegis-ads/ad', true, true ),
			'route without a leading slash'     => array( 'wp/v2/block-renderer/aegis-ads/sponsor', true, true ),
			'block renderer without edit right' => array( '/wp/v2/block-renderer/aegis-ads/ad', false, false ),
			'reading a post is not a preview'   => array( '/wp/v2/posts/12', true, false ),
			'plugin routes are not a preview'   => array( '/aegis-ads/v1/ads', true, false ),
			'empty route'                       => array( '', true, false ),
		);
	}

	#[DataProvider( 'routes' )]
	public function test_only_the_block_renderer_route_with_edit_rights_is_a_preview( string $route, bool $can_edit, bool $expected ): void {
		$this->assertSame( $expected, Registry::is_block_renderer_route( $route, $can_edit ) );
	}

	public function test_a_slot_hidden_on_a_device_carries_the_class_on_the_wrapper(): void {
		BlocksState::prepare( array( 'placeholders' => '1' ) );

		$html = ( new Registry() )->render_ad(
			array(
				'size'    => '300x250',
				'devices' => array( 'desktop' ),
			)
		);

		$this->assertSame( 1, preg_match( '/^<div class="([^"]*)"/', $html, $wrapper ) );
		$classes = explode( ' ', $wrapper[1] );

		$this->assertContains( 'aegis-ad-slot', $classes );
		$this->assertContains( 'aegis-ad--hide-mobile', $classes );
		$this->assertContains( 'aegis-ad--hide-tablet', $classes );
		$this->assertNotContains( 'aegis-ad--hide-desktop', $classes );
	}

	public function test_a_slot_shown_everywhere_has_no_hide_class(): void {
		BlocksState::prepare( array( 'placeholders' => '1' ) );

		$html = ( new Registry() )->render_ad(
			array(
				'size'    => '300x250',
				'devices' => array(),
			)
		);

		$this->assertStringContainsString( 'aegis-ad-slot', $html );
		$this->assertStringNotContainsString( 'aegis-ad--hide-', $html );
	}

	public function test_an_empty_slot_renders_nothing_when_placeholders_are_off(): void {
		BlocksState::prepare( array( 'placeholders' => '0' ) );

		$this->assertSame( '', ( new Registry() )->render_ad( array( 'size' => '300x250' ) ) );
	}
}
