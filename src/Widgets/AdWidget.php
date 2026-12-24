<?php
/**
 * Legacy widget that shows one ad or ad group.
 *
 * @package Aegis\Ads\Widgets
 */

declare( strict_types=1 );

namespace Aegis\Ads\Widgets;

use Aegis\Ads\Ads\Ad;
use Aegis\Ads\Ads\GroupStore;
use Aegis\Ads\Ads\PostType;
use Aegis\Ads\Ads\Renderer;
use WP_Widget;
use function __;
use function absint;
use function add_action;
use function esc_attr;
use function esc_html;
use function esc_html__;
use function get_posts;
use function register_widget;
use function sanitize_key;
use function selected;
use function sprintf;
use function str_starts_with;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * For themes and sites that still use widget areas. It prints exactly what the Ad block and the
 * [aegis_ad] shortcode print, through the same renderer.
 */
final class AdWidget extends WP_Widget {

	/**
	 * Set the widget's name and description.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		parent::__construct(
			'aegis_ads_ad',
			__( 'Aegis Ad', 'aegis-ads' ),
			array(
				'description'                 => __( 'Show one ad, or a group of ads that rotate.', 'aegis-ads' ),
				'customize_selective_refresh' => false,
			)
		);
	}

	/**
	 * Register the widget.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'widgets_init', array( self::class, 'register' ) );
	}

	/**
	 * Hand the widget to WordPress.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function register(): void {
		register_widget( self::class );
	}

	/**
	 * Print the widget on the page.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, string>              $args     Widget area markup.
	 * @param array{ad?: string, group?: string} $instance Saved settings.
	 * @return void
	 */
	public function widget( $args, $instance ): void {
		$group = sanitize_key( (string) ( $instance['group'] ?? '' ) );
		$ref   = $group !== '' ? 'group:' . $group : (string) absint( $instance['ad'] ?? 0 );
		$html  = Renderer::for_reference( $ref, 'manual' );

		if ( $html === '' ) {
			return;
		}

		echo (string) ( $args['before_widget'] ?? '' ) . $html . (string) ( $args['after_widget'] ?? '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the renderer builds and escapes the ad; the area markup is the theme's.
	}

	/**
	 * Keep one choice: an ad or a group.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, string> $new_instance New settings.
	 * @param array<string, string> $old_instance Previous settings.
	 * @return array{ad: int, group: string}
	 */
	public function update( $new_instance, $old_instance ): array {
		$choice = (string) ( $new_instance['choice'] ?? '' );
		$group  = str_starts_with( $choice, 'group:' ) ? sanitize_key( substr( $choice, 6 ) ) : '';

		return array(
			'ad'    => $group === '' ? absint( $choice ) : 0,
			'group' => $group,
		);
	}

	/**
	 * The settings form in the widget area.
	 *
	 * @since 1.0.0
	 *
	 * @param array{ad?: int|string, group?: string} $instance Saved settings.
	 * @return string Empty, as WordPress expects.
	 */
	public function form( $instance ): string {
		$group   = (string) ( $instance['group'] ?? '' );
		$current = $group !== '' ? 'group:' . $group : (string) absint( $instance['ad'] ?? 0 );

		echo '<p><label for="' . esc_attr( $this->get_field_id( 'choice' ) ) . '">' . esc_html__( 'Ad or group', 'aegis-ads' ) . '</label>';
		echo '<select class="widefat" id="' . esc_attr( $this->get_field_id( 'choice' ) ) . '" name="' . esc_attr( $this->get_field_name( 'choice' ) ) . '">';
		echo '<option value="0">' . esc_html__( '— Choose an Ad —', 'aegis-ads' ) . '</option>';

		foreach ( self::choices() as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $current, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}

		echo '</select></p>';

		return '';
	}

	/**
	 * Ads and groups to pick from, by reference.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, string> "12" or "group:g_abc" => name.
	 */
	private static function choices(): array {
		$out = array();

		foreach ( get_posts(
			array(
				'post_type'      => PostType::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 200, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- Bounded list of ads for a picker.
				'fields'         => 'ids',
			)
		) as $id ) {
			$ad = Ad::get( (int) $id );

			if ( $ad && $ad['type'] !== 'network' ) {
				$out[ (string) $id ] = $ad['title'] !== '' ? (string) $ad['title'] : '#' . $id;
			}
		}

		foreach ( GroupStore::all() as $group ) {
			$out[ 'group:' . $group['id'] ] = sprintf(
				/* translators: %s: group name */
				__( 'Group: %s', 'aegis-ads' ),
				(string) $group['name']
			);
		}

		return $out;
	}
}
