<?php
declare( strict_types=1 );

namespace AegisAds\Tests\Unit\Serving;

use Aegis\Ads\Ads\Renderer;
use Aegis\Ads\Networks\Networks;
use AegisTests\Framework\Wp;
use AegisAds\Tests\Support\RestState;
use AegisAds\Tests\Support\ServingState;
use AegisAds\Tests\Support\ServingTestCase;
use ReflectionProperty;

/**
 * One build per creative, safe inline CSS/JS, and the Amazon tag rule.
 */
final class RendererTest extends ServingTestCase {

	// A PHP ad is printed by an add-on through aegis_ads_creative, so each filter run is one build.
	private function php_ad( int $id, array $extra = array() ): void {
		Wp::$filter_results['aegis_ads_creative'] = 'built';
		ServingState::ad( $id, array_merge( array( 'type' => 'php' ), $extra ) );
	}

	private function runs( int $id ): int {
		return count(
			array_filter(
				Wp::$filters_applied,
				static fn ( array $applied ): bool => $applied['tag'] === 'aegis_ads_creative' && $applied['args'][1]['id'] === $id
			)
		);
	}

	private function amazon_tag( string $tag ): void {
		( new ReflectionProperty( Networks::class, 'cache' ) )->setValue(
			null,
			array(
				'affiliate' => array(
					'enabled'    => '1',
					'amazon_tag' => $tag,
				),
			)
		);
	}

	public function test_a_php_ad_runs_once_per_render(): void {
		$this->php_ad( 7 );

		$html = Renderer::render( \Aegis\Ads\Ads\Ad::get( 7 ), 'manual' );

		$this->assertStringContainsString( 'built', $html );
		$this->assertSame( 1, $this->runs( 7 ), 'The creative must not be built once to test it and again to print it.' );
	}

	public function test_each_ad_in_a_fallback_chain_is_built_once(): void {
		$this->php_ad( 7, array( 'fallback' => 8 ) );
		$this->php_ad( 8 );

		$html = Renderer::render( \Aegis\Ads\Ads\Ad::get( 7 ), 'manual' );

		$this->assertStringContainsString( 'aegis-ad__fallback', $html );
		$this->assertSame( 1, $this->runs( 7 ) );
		$this->assertSame( 1, $this->runs( 8 ) );
	}

	public function test_a_held_ad_hands_over_to_its_fallback_without_building_it_twice(): void {
		$this->php_ad( 7, array( 'once' => '1', 'fallback' => 8 ) );
		$this->php_ad( 8 );
		Renderer::claim( \Aegis\Ads\Ads\Ad::get( 7 ) );

		$html = Renderer::render( \Aegis\Ads\Ads\Ad::get( 7 ), 'manual' );

		$this->assertStringContainsString( 'built', $html );
		$this->assertSame( 0, $this->runs( 7 ), 'An ad that is held back must not run at all.' );
		$this->assertSame( 1, $this->runs( 8 ) );
	}

	public function test_choose_returns_the_creative_it_built(): void {
		$this->php_ad( 7 );
		$stack = array();

		$picked = Renderer::choose( \Aegis\Ads\Ads\Ad::get( 7 ), true, $stack );

		$this->assertSame( 'built', $picked['creative'] );
		$this->assertSame( 7, $picked['ad']['id'] );
		$this->assertSame( 1, $this->runs( 7 ) );
	}

	public function test_an_empty_creative_falls_through_to_the_fallback(): void {
		ServingState::ad( 7, array( 'type' => 'html', 'html' => '', 'fallback' => 8 ) );
		ServingState::ad( 8, array( 'type' => 'html', 'html' => '<p>backup</p>' ) );

		$html = Renderer::render( \Aegis\Ads\Ads\Ad::get( 7 ), 'manual' );

		$this->assertStringContainsString( '<p>backup</p>', $html );
		$this->assertStringContainsString( 'data-aegis-ad="8"', $html );
	}

	public function test_ad_css_and_js_cannot_close_their_elements(): void {
		ServingState::ad(
			7,
			array(
				'type' => 'html',
				'html' => '<p>x</p>',
				'css'  => 'a{}</</stylestyle><img src=x onerror=alert(1)>',
				'js'   => 'x();</scr</scriptipt><img src=x>',
			)
		);

		$html = Renderer::render( \Aegis\Ads\Ads\Ad::get( 7 ), 'manual' );

		$this->assertSame( 1, substr_count( strtolower( $html ), '</style' ), 'Only the closing tag the renderer prints.' );
		$this->assertSame( 1, substr_count( strtolower( $html ), '</script' ), 'Only the closing tag the renderer prints.' );
		$this->assertStringContainsString( '<style>a{}', $html );
	}

	private function linked( array $extra, string $creative = '<a href="https://first.example/?a=1&amp;b=2">Go</a>' ): string {
		$ad = array_merge( \Aegis\Ads\Ads\Ad::defaults(), array( 'id' => 9, 'type' => 'html', 'link_all' => '1' ), $extra );

		return Renderer::wrap( $ad, $creative, 'manual' );
	}

	public function test_a_whole_ad_link_uses_the_first_link_when_no_address_is_set(): void {
		$html = $this->linked( array() );

		$this->assertStringContainsString( 'aegis-ad--link', $html );
		$this->assertStringContainsString( '<a class="aegis-ad__cover" href="https://first.example/?a=1&amp;b=2" rel="noopener sponsored" target="_blank" tabindex="-1" aria-hidden="true"></a>', $html );
	}

	public function test_a_whole_ad_link_prefers_the_ads_own_address_and_tab_setting(): void {
		$html = $this->linked( array( 'url' => 'https://own.example/', 'new_tab' => '0', 'sponsored' => '0' ) );

		$this->assertStringContainsString( 'href="https://own.example/" rel="noopener" tabindex="-1"', $html );
		$this->assertStringNotContainsString( 'target="_blank"', $html );
	}

	public function test_no_cover_without_the_option_an_address_or_a_code_or_block_ad(): void {
		$this->assertStringNotContainsString( 'aegis-ad__cover', $this->linked( array( 'link_all' => '0' ) ) );
		$this->assertStringNotContainsString( 'aegis-ad__cover', $this->linked( array(), '<p>No link here</p>' ) );
		$this->assertStringNotContainsString( 'aegis-ad__cover', $this->linked( array( 'type' => 'text' ) ) );
	}

	private function one_per_campaign( bool $on ): void {
		( new ReflectionProperty( \Aegis\Ads\Settings::class, 'cache' ) )->setValue( null, array_merge( \Aegis\Ads\Settings::defaults(), array( 'label' => '0', 'one_per_campaign' => $on ? '1' : '0' ) ) );
		ServingState::ad( 1, array( 'type' => 'html', 'html' => '<b>ONE</b>', 'campaign' => 5 ) );
		ServingState::ad( 2, array( 'type' => 'html', 'html' => '<b>TWO</b>', 'campaign' => 5 ) );
		ServingState::ad( 3, array( 'type' => 'html', 'html' => '<b>THREE</b>', 'campaign' => 6 ) );
		ServingState::ad( 4, array( 'type' => 'html', 'html' => '<b>FOUR</b>', 'campaign' => 5, 'fallback' => 3 ) );
	}

	public function test_a_second_ad_of_the_same_campaign_steps_aside_when_asked(): void {
		$this->one_per_campaign( true );

		$first  = Renderer::render( \Aegis\Ads\Ads\Ad::get( 1 ), 'a' );
		$again  = Renderer::render( \Aegis\Ads\Ads\Ad::get( 1 ), 'b' );
		$second = Renderer::render( \Aegis\Ads\Ads\Ad::get( 2 ), 'b' );
		$other  = Renderer::render( \Aegis\Ads\Ads\Ad::get( 3 ), 'b' );

		$this->assertStringContainsString( 'data-campaign="5"', $first );
		$this->assertStringContainsString( 'ONE', $again, 'The same ad may repeat; only another ad of the campaign is held back.' );
		$this->assertSame( '', $second );
		$this->assertStringContainsString( 'THREE', $other );
	}

	public function test_a_held_campaign_ad_hands_over_to_its_fallback(): void {
		$this->one_per_campaign( true );
		Renderer::render( \Aegis\Ads\Ads\Ad::get( 1 ), 'a' );

		$html = Renderer::render( \Aegis\Ads\Ads\Ad::get( 4 ), 'b' );

		$this->assertStringContainsString( 'THREE', $html );
		$this->assertStringNotContainsString( 'FOUR', $html );
	}

	public function test_campaigns_do_not_interfere_by_default(): void {
		$this->one_per_campaign( false );

		$first  = Renderer::render( \Aegis\Ads\Ads\Ad::get( 1 ), 'a' );
		$second = Renderer::render( \Aegis\Ads\Ads\Ad::get( 2 ), 'b' );

		$this->assertStringContainsString( 'TWO', $second );
		$this->assertStringNotContainsString( 'data-campaign', $first );
	}

	private function group_fallback( int $id, bool $group_html ): void {
		( new ReflectionProperty( \Aegis\Ads\Settings::class, 'cache' ) )->setValue( null, array_merge( \Aegis\Ads\Settings::defaults(), array( 'label' => '0', 'group_fallback' => $id ) ) );
		ServingState::ad( 8, array( 'type' => 'html', 'html' => '<b>SPARE</b>' ) );
		Wp::$filter_results['aegis_ads_render_group'] = $group_html ? '<div>GROUP</div>' : '';
	}

	public function test_an_empty_group_shows_the_fallback_ad(): void {
		$this->group_fallback( 8, false );

		$this->assertStringContainsString( 'SPARE', Renderer::for_reference( 'group:g_x', 'manual' ) );
	}

	public function test_a_group_with_output_keeps_it_and_no_fallback_means_nothing(): void {
		$this->group_fallback( 8, true );
		$this->assertSame( '<div>GROUP</div>', Renderer::for_reference( 'group:g_x', 'manual' ) );

		$this->group_fallback( 0, false );
		$this->assertSame( '', Renderer::for_reference( 'group:g_x', 'manual' ) );
	}

	public function test_amazon_links_get_the_tag_once(): void {
		$this->amazon_tag( 'mysite-20' );

		$this->assertSame( 'https://www.amazon.com/dp/B00?tag=mysite-20', Renderer::affiliate_url( 'https://www.amazon.com/dp/B00' ) );
		$this->assertSame( 'https://www.amazon.co.uk/dp/B00?tag=mysite-20', Renderer::affiliate_url( 'https://www.amazon.co.uk/dp/B00' ) );
		$this->assertSame( 'https://www.amazon.com/dp/B00?ref=1&tag=other-21', Renderer::affiliate_url( 'https://www.amazon.com/dp/B00?ref=1&tag=other-21' ), 'An existing tag is kept.' );
	}

	public function test_a_parameter_that_only_ends_in_tag_is_not_a_tag(): void {
		$this->amazon_tag( 'mysite-20' );

		$tagged = Renderer::affiliate_url( 'https://www.amazon.com/dp/B00?utm_tag=x&stag=y' );

		$this->assertStringContainsString( 'tag=mysite-20', $tagged );
		$this->assertStringContainsString( 'utm_tag=x', $tagged );
	}

	public function test_only_real_amazon_hosts_are_tagged(): void {
		$this->amazon_tag( 'mysite-20' );

		$this->assertSame( 'https://amzn.to/3xyz', Renderer::affiliate_url( 'https://amzn.to/3xyz' ) );
		$this->assertSame( 'https://amazon.evil.com/dp/B00', Renderer::affiliate_url( 'https://amazon.evil.com/dp/B00' ) );
		$this->assertSame( 'https://example.com/?x=amazon.com', Renderer::affiliate_url( 'https://example.com/?x=amazon.com' ) );
	}

	public function test_no_tag_is_added_without_a_configured_tag(): void {
		$this->amazon_tag( '' );

		$this->assertSame( 'https://www.amazon.com/dp/B00', Renderer::affiliate_url( 'https://www.amazon.com/dp/B00' ) );
	}

	public function test_cloaked_ads_link_to_the_cloak_address_and_keep_rel(): void {
		$this->amazon_tag( 'mysite-20' );

		$this->assertSame( 'https://example.test/?aegis_go=7', Renderer::href( array( 'id' => 7, 'cloak' => '1', 'url' => 'https://www.amazon.com/dp/B00' ) ) );
		$this->assertSame( 'noopener sponsored nofollow', Renderer::rel( array( 'sponsored' => '1', 'nofollow' => '1' ) ) );
		$this->assertSame( 'noopener', Renderer::rel( array( 'sponsored' => '0' ) ) );
	}

	public function test_an_ad_is_held_back_before_its_start_and_after_its_end(): void {
		$ad = static fn ( array $extra ): array => array_merge( array( 'status' => 'publish', 'type' => 'html' ), $extra );

		$today            = RestState::$today;
		RestState::$today = '2026-06-15 12:00';

		$this->assertTrue( Renderer::deliverable( $ad( array( 'start' => '', 'end' => '' ) ) ) );
		$this->assertFalse( Renderer::deliverable( $ad( array( 'start' => '2026-06-15T12:01', 'end' => '' ) ) ), 'Not started yet.' );
		$this->assertTrue( Renderer::deliverable( $ad( array( 'start' => '2026-06-15T12:00', 'end' => '' ) ) ), 'Starts this minute.' );
		$this->assertFalse( Renderer::deliverable( $ad( array( 'start' => '', 'end' => '2026-06-15T11:59' ) ) ), 'Already ended.' );
		$this->assertTrue( Renderer::deliverable( $ad( array( 'start' => '', 'end' => '2026-06-15' ) ) ), 'A date-only end runs to the end of that day.' );
		$this->assertFalse( Renderer::deliverable( $ad( array( 'start' => '', 'end' => '2026-06-14' ) ) ), 'The day after a date-only end.' );

		RestState::$today = $today;
	}
}
