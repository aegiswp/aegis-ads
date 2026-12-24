<?php
declare( strict_types=1 );

namespace AegisAds\Tests\Unit\Serving;

use Aegis\Ads\Frontend\Suppression;
use Aegis\Ads\Placements\Engine;
use Aegis\Ads\Placements\Placements;
use AegisAds\Tests\Support\ServingState;
use AegisAds\Tests\Support\ServingTestCase;
use AegisTests\Framework\Wp;
use ReflectionProperty;

/**
 * What the placement engine counts, where it inserts, and when it holds back.
 */
final class EngineTest extends ServingTestCase {

	private const THREE = '<p>One</p><p>Two</p><p>Three</p>';

	private function html_ad( int $id, array $extra = array() ): void {
		ServingState::ad( $id, array_merge( array( 'type' => 'html', 'html' => '<b>AD' . $id . '</b>' ), $extra ) );
	}

	/**
	 * Stored placements exactly as given, without sanitizing (as an older site may have them).
	 *
	 * @param list<array<string, mixed>> $placements Placements.
	 */
	private function raw_placements( array $placements ): void {
		$list = array();

		foreach ( $placements as $placement ) {
			$list[] = array_replace_recursive( Placements::defaults(), $placement );
		}

		( new ReflectionProperty( Placements::class, 'cache' ) )->setValue( null, $list );
	}

	private function attach(): Engine {
		$engine = new Engine();
		$engine->attach();

		return $engine;
	}

	private function the_content( string $content ): string {
		foreach ( Wp::$hooks as $hook ) {
			if ( $hook['tag'] === 'the_content' ) {
				$content = (string) ( $hook['callback'] )( $content );
			}
		}

		return $content;
	}

	/**
	 * @return list<callable>
	 */
	private function callbacks( string $tag ): array {
		return array_values( array_map( static fn ( array $hook ) => $hook['callback'], array_filter( Wp::$hooks, static fn ( array $hook ): bool => $hook['tag'] === $tag ) ) );
	}

	private function content_placement( array $extra = array() ): array {
		return array_merge(
			array(
				'id'             => 'in_article',
				'type'           => 'content',
				'enabled'        => '1',
				'ad'             => 'ad:7',
				'position'       => 'after_paragraph',
				'paragraph'      => 2,
				'min_paragraphs' => 1,
			),
			$extra
		);
	}

	public function test_theme_locations_print_nothing_in_a_feed(): void {
		$this->html_ad( 7 );
		$this->raw_placements(
			array(
				array( 'id' => 'top', 'type' => 'hook', 'enabled' => '1', 'ad' => 'ad:7', 'hook' => 'aegis_before_content' ),
				array( 'id' => 'grid', 'type' => 'grid', 'enabled' => '1', 'ad' => 'ad:7', 'hook' => 'aegis_after_content' ),
			)
		);
		$this->attach();
		ServingState::$request['feed'] = true;

		ob_start();

		foreach ( array_merge( $this->callbacks( 'aegis_before_content' ), $this->callbacks( 'aegis_after_content' ) ) as $callback ) {
			$callback();
		}

		$this->assertSame( '', ob_get_clean() );
	}

	/* ------------------------------------------------------------------ counting */

	public function test_only_top_level_elements_are_counted(): void {
		$html = '<div class="g"><p>nested</p></div><p>a</p><figure><img src="x.jpg"></figure><h2>H</h2><img src="y.jpg"><p>b</p>';

		$names = array_column( Engine::top_level( $html ), 0 );

		$this->assertSame( array( 'div', 'p', 'figure', 'h2', 'img', 'p' ), $names, 'An img inside a figure is not an element of its own.' );
	}

	public function test_awkward_markup_still_counts_the_right_elements(): void {
		$cases = array(
			'a greater-than sign in an attribute' => array( '<p data-x="a>b">One</p><p>Two</p>', array( 'p', 'p' ) ),
			'a greater-than sign in an image alt' => array( '<figure><img alt="a > b" src="x.jpg"></figure><p>Two</p>', array( 'figure', 'p' ) ),
			'a tag inside a comment'              => array( '<!-- <p>fake</p> --><p>One</p>', array( 'p' ) ),
			'a tag inside a script'               => array( '<script>var a="<p>x</p>";</script><p>One</p>', array( 'script', 'p' ) ),
			'a self-closing tag'                  => array( '<p>One</p><hr/><p>Two</p>', array( 'p', 'hr', 'p' ) ),
			'upper-case tags'                     => array( '<P>One</P><P>Two</P>', array( 'p', 'p' ) ),
		);

		foreach ( $cases as $label => [ $html, $expected ] ) {
			$this->assertSame( $expected, array_column( Engine::top_level( $html ), 0 ), $label );
		}
	}

	public function test_offsets_cut_the_markup_at_element_boundaries(): void {
		$html = '<p>a</p><h3>t</h3>';

		foreach ( Engine::top_level( $html ) as [ $name, $start, $end ] ) {
			$piece = substr( $html, $start, $end - $start );
			$this->assertStringStartsWith( '<' . $name, $piece );
			$this->assertStringEndsWith( '>', $piece );
		}
	}

	public function test_content_wrapped_in_a_single_group_is_counted_inside_it(): void {
		$content  = '<div class="wp-block-group"><p>One</p><p>Two</p></div>';
		$elements = Engine::content_elements( $content );

		$this->assertSame( array( 'p', 'p' ), array_column( $elements, 0 ) );
		$this->assertSame( '<p>One</p>', substr( $content, $elements[0][1], $elements[0][2] - $elements[0][1] ), 'Offsets stay relative to the whole content.' );
	}

	public function test_a_group_next_to_paragraphs_is_not_opened(): void {
		$elements = Engine::content_elements( '<div><p>in group</p></div><p>a</p><p>b</p>' );

		$this->assertSame( array( 'div', 'p', 'p' ), array_column( $elements, 0 ) );
	}

	/* ------------------------------------------------------------------ placement */

	public function test_ad_goes_after_the_chosen_top_level_paragraph(): void {
		$this->html_ad( 7 );
		$this->raw_placements( array( $this->content_placement( array( 'paragraph' => 2 ) ) ) );
		$this->attach();

		$this->assertSame( '<p>One</p><p>Two</p>' . $this->ad_markup_of( 7 ) . '<p>Three</p>', $this->the_content( self::THREE ) );
	}

	public function test_paragraphs_inside_other_blocks_do_not_shift_the_count(): void {
		$this->html_ad( 7 );
		$this->raw_placements( array( $this->content_placement( array( 'paragraph' => 1 ) ) ) );
		$this->attach();

		$out = $this->the_content( '<div class="g"><p>nested</p></div><p>One</p><p>Two</p>' );

		$this->assertStringStartsWith( '<div class="g"><p>nested</p></div><p>One</p><div class="aegis-ad', $out );
	}

	public function test_missing_spot_does_not_use_up_a_once_ad(): void {
		$this->html_ad( 7, array( 'once' => '1' ) );
		$this->raw_placements(
			array(
				$this->content_placement( array( 'id' => 'deep', 'paragraph' => 9 ) ),
				$this->content_placement( array( 'id' => 'end', 'position' => 'after' ) ),
			)
		);
		$this->attach();

		$out = $this->the_content( self::THREE );

		$this->assertSame( 1, substr_count( $out, 'AD7' ), 'The first spot does not exist, so the once-ad is still free for the second.' );
		$this->assertStringEndsWith( '</div>', $out );
	}

	public function test_a_once_ad_is_used_by_the_first_spot_that_exists(): void {
		$this->html_ad( 7, array( 'once' => '1' ) );
		$this->raw_placements(
			array(
				$this->content_placement( array( 'id' => 'a', 'paragraph' => 1 ) ),
				$this->content_placement( array( 'id' => 'b', 'position' => 'after' ) ),
			)
		);
		$this->attach();

		$out = $this->the_content( self::THREE );

		$this->assertSame( 1, substr_count( $out, 'AD7' ) );
		$this->assertStringStartsWith( '<p>One</p><div', $out );
	}

	public function test_every_spot_with_a_once_ad_lands_in_the_first_spot_only(): void {
		$this->html_ad( 7, array( 'once' => '1' ) );
		$this->raw_placements( array( $this->content_placement( array( 'position' => 'every', 'every' => 1, 'max' => 3 ) ) ) );
		$this->attach();

		$out = $this->the_content( self::THREE );

		$this->assertSame( 1, substr_count( $out, 'AD7' ) );
		$this->assertStringStartsWith( '<p>One</p><div', $out );
	}

	public function test_every_spot_without_once_fills_each_spot(): void {
		$this->html_ad( 7 );
		$this->raw_placements( array( $this->content_placement( array( 'position' => 'every', 'every' => 1, 'max' => 3 ) ) ) );
		$this->attach();

		$this->assertSame( 3, substr_count( $this->the_content( self::THREE ), 'AD7' ) );
	}

	/* ------------------------------------------------------------------ hooks */

	private function printed( string $tag ): string {
		ob_start();

		foreach ( $this->callbacks( $tag ) as $callback ) {
			$callback();
		}

		return (string) ob_get_clean();
	}

	public function test_comment_form_positions_print_the_ad(): void {
		$this->html_ad( 7 );
		$list = array();

		foreach ( array( 'comment_form_before', 'comment_form_top', 'comment_form_after' ) as $hook ) {
			$list[] = array( 'id' => $hook, 'type' => 'hook', 'enabled' => '1', 'ad' => 'ad:7', 'hook' => $hook );
		}

		$this->raw_placements( $list );
		$this->attach();

		foreach ( array( 'comment_form_before', 'comment_form_top', 'comment_form_after' ) as $hook ) {
			$this->assertStringContainsString( '<b>AD7</b>', $this->printed( $hook ), $hook );
		}
	}

	public function test_excerpt_positions_wrap_every_second_excerpt(): void {
		ServingState::$request['singular'] = false;
		$this->html_ad( 7, array( 'type' => 'text', 'headline' => 'Words' ) );
		$this->raw_placements( array( array( 'id' => 'x', 'type' => 'excerpt', 'enabled' => '1', 'ad' => 'ad:7', 'position' => 'after', 'every' => 2 ) ) );
		$this->attach();

		$excerpt = $this->callbacks( 'render_block_core/post-excerpt' )[0];

		$this->assertSame( '<p>first</p>', $excerpt( '<p>first</p>' ) );
		$this->assertMatchesRegularExpression( '#^<p>second</p>.*Words#s', $excerpt( '<p>second</p>' ) );
	}

	public function test_code_ads_stay_out_of_excerpts(): void {
		ServingState::$request['singular'] = false;
		$this->html_ad( 7 );
		$this->raw_placements( array( array( 'id' => 'x', 'type' => 'excerpt', 'enabled' => '1', 'ad' => 'ad:7', 'position' => 'after', 'every' => 1 ) ) );
		$this->attach();

		$excerpt = $this->callbacks( 'render_block_core/post-excerpt' )[0];

		$this->assertSame( '<p>first</p>', $excerpt( '<p>first</p>' ) );
	}

	public function test_selector_ad_waits_in_a_hidden_holder(): void {
		$this->html_ad( 7 );
		$this->raw_placements( array( array( 'id' => 's', 'type' => 'selector', 'enabled' => '1', 'ad' => 'ad:7', 'selector' => '.title', 'position' => 'after' ) ) );
		$this->attach();

		$out = $this->printed( 'wp_footer' );

		$this->assertStringContainsString( 'class="aegis-ad-queue" hidden data-selector=".title" data-position="after"', $out );
		$this->assertStringContainsString( '<b>AD7</b>', $out );
	}

	public function test_ad_moves_past_a_paragraph_that_sits_before_a_heading(): void {
		$this->html_ad( 7 );
		$this->raw_placements( array( $this->content_placement( array( 'clearance' => 'headings' ) ) ) );
		$this->attach();

		$out = $this->the_content( '<p>One</p><p>Two</p><h2>H</h2><p>Three</p>' );

		$this->assertMatchesRegularExpression( '#<p>Three</p>.*<b>AD7</b>#s', $out );
		$this->assertStringContainsString( '<p>Two</p><h2>H</h2>', $out );
	}

	public function test_placements_never_attach_to_blocked_hooks_even_when_saved(): void {
		$this->html_ad( 7 );
		$this->raw_placements(
			array(
				array( 'id' => 'a', 'type' => 'hook', 'enabled' => '1', 'ad' => 'ad:7', 'hook' => 'the_title' ),
				array( 'id' => 'b', 'type' => 'hook', 'enabled' => '1', 'ad' => 'ad:7', 'hook' => 'shutdown' ),
				array( 'id' => 'c', 'type' => 'hook', 'enabled' => '1', 'ad' => 'ad:7', 'hook' => 'wp_footer' ),
				array( 'id' => 'd', 'type' => 'hook', 'enabled' => '1', 'ad' => 'ad:7', 'hook' => 'aegis_after_header' ),
			)
		);
		$this->attach();

		$tags = array_column( Wp::$hooks, 'tag' );

		$this->assertNotContains( 'the_title', $tags );
		$this->assertNotContains( 'shutdown', $tags );
		$this->assertContains( 'wp_footer', $tags );
		$this->assertContains( 'aegis_after_header', $tags );
	}

	/* ------------------------------------------------------------------ groups */

	public function test_group_in_a_slider_renders_nothing_while_pro_is_off(): void {
		$this->html_ad( 7 );
		ServingState::$options['aegis_ads_groups'] = array(
			array(
				'id'  => 'g_1',
				'ads' => array( array( 'id' => 7, 'weight' => 1 ) ),
			),
		);
		$this->raw_placements( array( array( 'id' => 's', 'type' => 'slider', 'enabled' => '1', 'ad' => 'group:g_1', 'hook' => 'aegis_after_content' ) ) );
		$this->attach();

		ob_start();
		foreach ( $this->callbacks( 'aegis_after_content' ) as $callback ) {
			$callback();
		}

		$this->assertSame( '', ob_get_clean() );
	}

	public function test_single_ad_in_a_slider_still_renders(): void {
		$this->html_ad( 7 );
		$this->raw_placements( array( array( 'id' => 's', 'type' => 'slider', 'enabled' => '1', 'ad' => 'ad:7', 'hook' => 'aegis_after_content' ) ) );
		$this->attach();

		ob_start();
		foreach ( $this->callbacks( 'aegis_after_content' ) as $callback ) {
			$callback();
		}

		$this->assertStringContainsString( 'aegis-slider', (string) ob_get_clean() );
	}

	/* ------------------------------------------------------------------ rss */

	private function feed_item( array $placement_extra = array() ): string {
		ServingState::$request = array(
			'feed'      => true,
			'singular'  => false,
			'logged_in' => false,
			'post_id'   => 5,
		);
		ServingState::$posts[5] = array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'P', 'post_content' => '' );
		$this->html_ad( 7, array( 'type' => 'text', 'headline' => 'Words' ) );
		$this->raw_placements( array( array_merge( array( 'id' => 'rss', 'type' => 'rss', 'enabled' => '1', 'ad' => 'ad:7', 'position' => 'after' ), $placement_extra ) ) );
		$this->attach();

		$out = '<p>Item</p>';

		foreach ( $this->callbacks( 'the_content_feed' ) as $callback ) {
			$out = (string) $callback( $out );
		}

		return $out;
	}

	public function test_rss_item_gets_the_ad(): void {
		$this->assertMatchesRegularExpression( '#^<p>Item</p><div class="aegis-ad">.*Words.*</div>$#s', $this->feed_item() );
	}

	public function test_rss_honours_the_per_post_no_ads_switch(): void {
		ServingState::$meta[5]['_aegis_ads_suppress'] = '1';

		$this->assertSame( '<p>Item</p>', $this->feed_item() );
	}

	public function test_rss_honours_site_wide_suppression(): void {
		( new ReflectionProperty( Suppression::class, 'allowed' ) )->setValue( null, false );

		$this->assertSame( '<p>Item</p>', $this->feed_item() );
	}

	public function test_rss_honours_placement_targeting_and_per_post_hiding(): void {
		$this->assertSame( '<p>Item</p>', $this->feed_item( array( 'targeting' => array( 'users' => 'logged-in' ) ) ) );

		Wp::reset();
		ServingState::$meta[5]['_aegis_ads_suppress_placements'] = array( 'rss' );

		$this->assertSame( '<p>Item</p>', $this->feed_item() );
	}

	/* ------------------------------------------------------------------ skin */

	public function test_skin_uses_the_shared_wrapper_cloak_nofollow_and_filters(): void {
		ServingState::ad(
			7,
			array(
				'type'      => 'image',
				'image_url' => 'https://cdn.example/skin.jpg',
				'url'       => 'https://advertiser.example/',
				'cloak'     => '1',
				'nofollow'  => '1',
				'sponsored' => '1',
			)
		);
		Wp::$filter_results['aegis_ads_ad_attributes'] = array(
			'data-aegis-ad'  => '7',
			'data-placement' => 'page_skin',
			'data-from-pro'  => 'yes',
		);
		$this->raw_placements( array( array( 'id' => 'page_skin', 'type' => 'skin', 'enabled' => '1', 'ad' => 'ad:7' ) ) );
		$engine = $this->attach();

		ob_start();
		$engine->print_overlays();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'data-overlay="skin"', $html );
		$this->assertStringContainsString( 'class="aegis-ad aegis-ad--image aegis-ad--placement-skin"', $html );
		$this->assertStringContainsString( 'data-from-pro="yes"', $html, 'The attribute filter applies to the skin wrapper too.' );
		$this->assertStringContainsString( 'href="https://example.test/?aegis_go=7"', $html, 'A cloaked ad never exposes its destination.' );
		$this->assertStringNotContainsString( 'advertiser.example', $html );
		$this->assertStringContainsString( 'rel="noopener sponsored nofollow"', $html );
		$this->assertStringContainsString( 'src="https://cdn.example/skin.jpg"', $html );
	}

	/* ------------------------------------------------------------------ helpers */

	/**
	 * What the renderer prints for an html ad, as seen inside the content (class and data attribute only).
	 */
	private function ad_markup_of( int $id ): string {
		return '<div class="aegis-ad aegis-ad--html aegis-ad--placement-content" data-aegis-ad="' . $id . '" data-placement="in_article"><div class="aegis-ad__inner"><b>AD' . $id . '</b></div></div>';
	}
}
