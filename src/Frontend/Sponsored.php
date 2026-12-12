<?php
/**
 * Sponsored content: posts paid for by an advertiser.
 *
 * @package Aegis\Ads\Frontend
 */

declare( strict_types=1 );

namespace Aegis\Ads\Frontend;

use Aegis\Ads\Ads\Advertisers;
use Aegis\Ads\Ads\PostType;
use Aegis\Ads\Settings;
use function add_filter;
use function esc_attr;
use function esc_html;
use function esc_url;
use function get_post_meta;
use function get_queried_object_id;
use function get_the_ID;
use function has_block;
use function is_singular;
use function parse_blocks;
use function sprintf;
use function str_contains;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adds the "Sponsored by" disclosure and a body class to sponsored posts.
 */
final class Sponsored {

	/**
	 * Register hooks.
	 */
	public function init(): void {
		add_filter( 'the_content', array( $this, 'disclosure' ), 9 );
		add_filter( 'body_class', array( $this, 'body_class' ) );
		add_filter( 'post_class', array( $this, 'post_class' ), 10, 3 );
	}

	/**
	 * Advertiser of a sponsored post, or null.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string, mixed>|null
	 */
	public static function sponsor( int $post_id ): ?array {
		$id = (int) get_post_meta( $post_id, PostType::SPONSOR_META, true );

		return $id ? Advertisers::get_advertiser( $id ) : null;
	}

	/**
	 * "Sponsored by" markup.
	 *
	 * @param int                  $post_id Post ID.
	 * @param array<string, mixed> $args    showLogo, label, className.
	 */
	public static function html( int $post_id, array $args = array() ): string {
		$sponsor = self::sponsor( $post_id );

		if ( ! $sponsor ) {
			return '';
		}

		$label = (string) ( $args['label'] ?? '' );
		$label = $label !== '' ? $label : (string) Settings::get( 'sponsored_label' );
		$name  = esc_html( (string) $sponsor['name'] );

		if ( $sponsor['url'] !== '' ) {
			$name = sprintf( '<a href="%s" rel="sponsored noopener" target="_blank">%s</a>', esc_url( (string) $sponsor['url'] ), $name );
		}

		$logo = '';

		if ( ( $args['showLogo'] ?? true ) && $sponsor['logo'] !== '' ) {
			$logo = sprintf( '<img class="aegis-sponsor__logo" src="%s" alt="%s" loading="lazy" decoding="async">', esc_url( (string) $sponsor['logo'] ), esc_attr( (string) $sponsor['name'] ) );
		}

		$disclosure = (string) Settings::get( 'sponsored_disclosure' );

		return sprintf(
			'<div class="aegis-sponsor%5$s">%1$s<p class="aegis-sponsor__text"><span class="aegis-sponsor__label">%2$s</span> %3$s</p>%4$s</div>',
			$logo,
			esc_html( $label ),
			$name,
			$disclosure !== '' ? '<p class="aegis-sponsor__disclosure">' . esc_html( $disclosure ) . '</p>' : '',
			! empty( $args['className'] ) ? ' ' . esc_attr( (string) $args['className'] ) : ''
		);
	}

	/**
	 * Show the disclosure above sponsored posts that don't place the Sponsor block themselves.
	 *
	 * @param string $content Content.
	 */
	public function disclosure( string $content ): string {
		if ( ! Settings::enabled( 'sponsored_auto' ) || ! is_singular() || is_feed() || (int) get_the_ID() !== (int) get_queried_object_id() ) {
			return $content;
		}

		// Blocks are already rendered here, so look for the block's output: that also covers synced patterns.
		if ( str_contains( $content, 'class="aegis-sponsor' ) || self::template_places_sponsor() ) {
			return $content;
		}

		return self::html( (int) get_the_ID() ) . $content;
	}

	/**
	 * Whether the block template places the Sponsor block for the post it shows.
	 */
	private static function template_places_sponsor(): bool {
		// Core keeps the block template being rendered here.
		$template = (string) ( $GLOBALS['_wp_current_template_content'] ?? '' );

		return has_block( 'aegis-ads/sponsor', $template ) && self::outside_query_loops( parse_blocks( $template ) );
	}

	/**
	 * Whether a Sponsor block sits outside every Query Loop. One inside a loop credits the listed posts.
	 *
	 * @param array<int, array<string, mixed>> $blocks Parsed blocks.
	 */
	private static function outside_query_loops( array $blocks ): bool {
		foreach ( $blocks as $block ) {
			if ( $block['blockName'] === 'aegis-ads/sponsor' ) {
				return true;
			}

			if ( $block['blockName'] !== 'core/query' && self::outside_query_loops( (array) $block['innerBlocks'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Body class on sponsored posts.
	 *
	 * @param list<string> $classes Classes.
	 * @return list<string>
	 */
	public function body_class( array $classes ): array {
		if ( is_singular() && self::sponsor( (int) get_queried_object_id() ) ) {
			$classes[] = 'is-sponsored';
		}

		return $classes;
	}

	/**
	 * Post class on sponsored posts, so Query Loops can mark them.
	 *
	 * @param list<string> $classes Classes.
	 * @param list<string> $extra   Extra classes.
	 * @param int          $post_id Post ID.
	 * @return list<string>
	 */
	public function post_class( array $classes, $extra, $post_id ): array {
		if ( (int) get_post_meta( (int) $post_id, PostType::SPONSOR_META, true ) > 0 ) {
			$classes[] = 'is-sponsored';
		}

		return $classes;
	}
}
