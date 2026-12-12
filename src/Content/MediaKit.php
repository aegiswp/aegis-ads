<?php
/**
 * Media kit page: an "Advertise with us" page built from the media kit patterns.
 *
 * @package Aegis\Ads\Content
 */

declare( strict_types=1 );

namespace Aegis\Ads\Content;

use Aegis\Ads\Ads\Ad;
use Aegis\Ads\Insights\Stats;
use Aegis\Ads\Placements\Placements;
use Aegis\Ads\Settings;
use WP_Block_Patterns_Registry;
use function __;
use function current_user_can;
use function esc_html;
use function get_edit_post_link;
use function get_permalink;
use function get_post;
use function get_post_status;
use function number_format_i18n;
use function wp_count_posts;
use function wp_insert_post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Creates a draft page once; the site owner reviews, edits, and publishes it.
 */
final class MediaKit {

	/**
	 * Page status for the app.
	 *
	 * @return array{id: int, status: string, edit_url: string, view_url: string}
	 */
	public static function status(): array {
		$id   = (int) Settings::get( 'media_kit_page' );
		$post = $id ? get_post( $id ) : null;

		if ( ! $post || $post->post_type !== 'page' || $post->post_status === 'trash' ) {
			return array(
				'id'       => 0,
				'status'   => '',
				'edit_url' => '',
				'view_url' => '',
			);
		}

		return array(
			'id'       => $id,
			'status'   => (string) get_post_status( $id ),
			'edit_url' => (string) get_edit_post_link( $id, 'raw' ),
			'view_url' => (string) get_permalink( $id ),
		);
	}

	/**
	 * Create the draft page, or return the existing one. Returns 0 without the edit_pages capability.
	 */
	public static function create(): int {
		$status = self::status();

		if ( $status['id'] ) {
			return $status['id'];
		}

		if ( ! current_user_can( 'edit_pages' ) ) {
			return 0;
		}

		$id = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'draft',
				'post_title'   => __( 'Advertise with us', 'aegis-ads' ),
				'post_name'    => 'advertise',
				'post_content' => wp_slash( self::content() ),
			)
		);

		if ( $id ) {
			Settings::save( array( 'media_kit_page' => $id ) );
		}

		return (int) $id;
	}

	/**
	 * Page content: hero, audience, formats (from your placements), rates, contact.
	 */
	private static function content(): string {
		$registry = WP_Block_Patterns_Registry::get_instance();
		$pattern  = static function ( string $slug ) use ( $registry ): string {
			$p = $registry->get_registered( 'aegis-ads/' . $slug );
			return $p ? (string) $p['content'] : '';
		};

		$audience      = $pattern( 'media-kit-audience' );
		$posts         = wp_count_posts( 'post' );
		[ $from, $to ] = Stats::range( 30 );
		$totals        = Stats::totals( $from, $to );

		// The pattern ships example figures. Swap in the real ones; what is not measured shows a dash, never an invented number.
		$audience = str_replace(
			array( '1,250', '2.4M', '68%', '4 min' ),
			array( number_format_i18n( (int) ( $posts->publish ?? 0 ) ), $totals['impressions'] > 0 ? number_format_i18n( $totals['impressions'] ) : '—', '—', '—' ),
			$audience
		);

		return implode(
			"\n\n",
			array_filter(
				array(
					$pattern( 'media-kit-hero' ),
					$audience,
					self::formats(),
					$pattern( 'media-kit-rates' ),
					$pattern( 'media-kit-contact' ),
				)
			)
		);
	}

	/**
	 * Ad formats table built from enabled placements.
	 */
	private static function formats(): string {
		$types = Placements::types();
		$rows  = '';

		foreach ( Placements::all() as $placement ) {
			if ( $placement['enabled'] !== '1' ) {
				continue;
			}

			$size = '';

			if ( str_starts_with( (string) $placement['ad'], 'ad:' ) ) {
				$ad   = Ad::get( (int) substr( (string) $placement['ad'], 3 ) );
				$size = $ad && $ad['size'] !== '' ? str_replace( 'x', '×', (string) $ad['size'] ) : '';

				if ( $ad && $ad['type'] === 'network' && ! empty( $ad['unit']['sizes'] ) ) {
					$size = str_replace( 'x', '×', (string) $ad['unit']['sizes'] );
				}
			}

			$rows .= '<tr><td>' . esc_html( (string) $placement['name'] ) . '</td><td>' . esc_html( (string) ( $types[ $placement['type'] ]['label'] ?? '' ) ) . '</td><td>' . esc_html( $size !== '' ? $size : __( 'Responsive', 'aegis-ads' ) ) . '</td></tr>';
		}

		if ( $rows === '' ) {
			$rows = '<tr><td>' . esc_html__( 'Leaderboard', 'aegis-ads' ) . '</td><td>' . esc_html__( 'Below the header, every page', 'aegis-ads' ) . '</td><td>728×90, 320×50</td></tr>'
				. '<tr><td>' . esc_html__( 'In-article', 'aegis-ads' ) . '</td><td>' . esc_html__( 'Inside articles', 'aegis-ads' ) . '</td><td>300×250</td></tr>';
		}

		$heading = esc_html__( 'Ad formats', 'aegis-ads' );
		$intro   = esc_html__( 'Placements available on this site. Sizes follow IAB standards and adapt to every screen.', 'aegis-ads' );
		$cols    = array( esc_html__( 'Placement', 'aegis-ads' ), esc_html__( 'Where', 'aegis-ads' ), esc_html__( 'Sizes', 'aegis-ads' ) );

		return '<!-- wp:group {"metadata":{"name":"Ad formats"},"align":"wide","style":{"spacing":{"padding":{"top":"var:preset|spacing|lg","bottom":"var:preset|spacing|lg"}}},"layout":{"type":"constrained"}} -->
<div class="wp-block-group alignwide" style="padding-top:var(--wp--preset--spacing--lg);padding-bottom:var(--wp--preset--spacing--lg)"><!-- wp:heading -->
<h2 class="wp-block-heading">' . $heading . '</h2>
<!-- /wp:heading -->

<!-- wp:paragraph -->
<p>' . $intro . '</p>
<!-- /wp:paragraph -->

<!-- wp:table {"hasFixedLayout":false} -->
<figure class="wp-block-table"><table><thead><tr><th>' . implode( '</th><th>', $cols ) . '</th></tr></thead><tbody>' . $rows . '</tbody></table></figure>
<!-- /wp:table --></div>
<!-- /wp:group -->';
	}
}
