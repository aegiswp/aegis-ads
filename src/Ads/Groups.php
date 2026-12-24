<?php
/**
 * Ad groups: one place that shows one of several ads, picked in the browser by weight.
 *
 * @package Aegis\Ads\Ads
 */

declare( strict_types=1 );

namespace Aegis\Ads\Ads;

use Aegis\Ads\Frontend\Assets;
use Aegis\Ads\Insights\Stats;
use Aegis\Ads\Placements\Placements;
use Aegis\Ads\Plugin;
use Aegis\Ads\Rest\Controller;
use WP_REST_Request;
use WP_REST_Response;
use function absint;
use function add_action;
use function add_filter;
use function current_time;
use function esc_attr;
use function in_array;
use function is_array;
use function max;
use function min;
use function register_rest_route;
use function rest_ensure_response;
use function sanitize_key;
use function sanitize_text_field;
use function update_option;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Every variant is printed in a <template>; ads.js picks one in the browser,
 * so rotation keeps working behind full-page caches. Ordered rotation and A/B tests need Aegis Pro.
 */
final class Groups {

	/**
	 * Register hooks.
	 */
	public function init(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
		add_filter( 'aegis_ads_render_group', array( $this, 'render' ), 5, 4 );
		add_filter( 'aegis_ads_app_state', array( $this, 'state' ) );
		add_filter( 'aegis_ads_group_options', array( $this, 'options' ) );
	}

	/**
	 * Routes.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function routes(): void {
		register_rest_route(
			Controller::NS,
			'/groups',
			array(
				'methods'             => Controller::CREATABLE,
				'callback'            => array( $this, 'save' ),
				'permission_callback' => array( Controller::class, 'can_manage' ),
				'args'                => array(
					'groups' => array(
						'type'              => 'array',
						'items'             => array( 'type' => 'object' ),
						'required'          => true,
						'sanitize_callback' => 'rest_sanitize_request_arg',
						'validate_callback' => 'rest_validate_request_arg',
					),
				),
			)
		);
	}

	/**
	 * Save every group.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function save( WP_REST_Request $request ): WP_REST_Response {
		$params = (array) $request->get_json_params();
		$clean  = array();

		foreach ( (array) ( $params['groups'] ?? array() ) as $raw ) {
			if ( ! is_array( $raw ) ) {
				continue;
			}

			$id  = sanitize_key( (string) ( $raw['id'] ?? '' ) );
			$ads = array();

			foreach ( (array) ( $raw['ads'] ?? array() ) as $item ) {
				$ad_id = absint( $item['id'] ?? 0 );

				if ( $ad_id ) {
					$ads[] = array(
						'id'     => $ad_id,
						'weight' => min( 100, max( 1, absint( $item['weight'] ?? 1 ) ) ),
					);
				}
			}

			$previous = $id !== '' ? GroupStore::get( $id ) : null;
			$mode     = self::mode( (string) ( $raw['mode'] ?? '' ) );
			$winner   = absint( $raw['winner'] ?? 0 );

			$clean[] = array(
				'id'              => $id !== '' ? $id : Placements::new_id( 'g_' ),
				'name'            => sanitize_text_field( (string) ( $raw['name'] ?? '' ) ),
				'mode'            => $mode,
				'ads'             => $ads,
				'min_impressions' => max( 100, absint( $raw['min_impressions'] ?? 1000 ) ),
				'winner'          => $mode === 'ab' && in_array( $winner, array_column( $ads, 'id' ), true ) ? $winner : 0,
				// A test (re)starts when it is created or switched to A/B.
				'started'         => $mode === 'ab' && ( ! $previous || ( $previous['mode'] ?? '' ) !== 'ab' ) ? current_time( 'Y-m-d' ) : (string) ( $previous['started'] ?? current_time( 'Y-m-d' ) ),
			);
		}

		update_option( GroupStore::OPTION, $clean, true );

		return rest_ensure_response( self::with_stats() );
	}

	/**
	 * A group's rotation mode. Ordered rotation and A/B tests come with Aegis Pro; without it, a group rotates by weight.
	 *
	 * @since 1.0.0
	 *
	 * @param string $mode Mode asked for.
	 * @return string One of weighted, ordered or ab.
	 */
	public static function mode( string $mode ): string {
		return in_array( $mode, array( 'ordered', 'ab' ), true ) && Plugin::can( 'groups' ) ? $mode : 'weighted';
	}

	/**
	 * Groups with each variant's numbers since the test started.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function with_stats(): array {
		$out = array();

		foreach ( GroupStore::all() as $group ) {
			foreach ( $group['ads'] as &$item ) {
				$item['stats'] = Stats::totals( (string) ( $group['started'] ?? '2000-01-01' ), current_time( 'Y-m-d' ), array( (int) $item['id'] ) );
			}

			unset( $item );
			$out[] = $group;
		}

		return $out;
	}

	/**
	 * Groups in the app state.
	 *
	 * @param array<string, mixed> $state State.
	 * @return array<string, mixed>
	 */
	public function state( array $state ): array {
		$state['groups'] = self::with_stats();

		return $state;
	}

	/**
	 * Groups in the editor's Ad Slot picker.
	 *
	 * @param array<int, mixed> $options Options.
	 * @return list<array{id: string, title: string}>
	 */
	public function options( array $options ): array {
		foreach ( GroupStore::all() as $group ) {
			$options[] = array(
				'id'    => (string) $group['id'],
				'title' => (string) $group['name'],
			);
		}

		return $options;
	}

	/**
	 * Group markup.
	 *
	 * @param string               $html      Markup.
	 * @param string               $group_id  Group ID.
	 * @param string               $placement Placement ID.
	 * @param array<string, mixed> $context   Wrapper options.
	 */
	public function render( string $html, string $group_id, string $placement, array $context ): string {
		$group = GroupStore::get( sanitize_key( $group_id ) );

		if ( ! $group || ! $group['ads'] ) {
			return '';
		}

		$mode = self::mode( (string) $group['mode'] );

		if ( $mode === 'ab' && ! empty( $group['winner'] ) ) {
			$ad = Ad::get( (int) $group['winner'] );

			return $ad ? Renderer::render( $ad, $placement, $context ) : '';
		}

		$variants = '';
		$space    = '';
		$tallest  = 0;

		foreach ( $group['ads'] as $item ) {
			$ad = Ad::get( (int) $item['id'] );

			if ( ! $ad ) {
				continue;
			}

			// Not claimed yet: the browser picks one variant, and once-per-page follows that pick.
			$markup = Renderer::render( $ad, $placement, $context, false );

			if ( $markup !== '' ) {
				// Hold the tallest variant's room, so picking another one never pushes the page further down.
				$height = preg_match( '/\sdata-size="\d+x(\d+)"/', $markup, $size ) ? (int) $size[1] : 0;

				if ( $height > $tallest ) {
					$tallest = $height;
					$space   = self::space( $markup );
				}

				$weight    = $mode === 'ab' ? 1 : (int) $item['weight'];
				$variants .= '<template data-weight="' . esc_attr( (string) $weight ) . '">' . $markup . '</template>';
			}
		}

		if ( $variants === '' ) {
			return '';
		}

		Assets::need();

		return '<div class="aegis-ad-group" data-group="' . esc_attr( (string) $group['id'] ) . '" data-mode="' . esc_attr( $mode ) . '">' . $variants . $space . '</div>';
	}

	/**
	 * An empty box the size of a variant, so the page does not move when the script puts the chosen ad in.
	 * The script replaces the whole group, box included. Ads without a size hold no space.
	 *
	 * @param string $markup One variant, as Renderer built it.
	 */
	private static function space( string $markup ): string {
		if ( ! preg_match( '/^<div class="([^"]*)"[^>]*?\sdata-size="(\d+)x(\d+)"/', $markup, $ad ) ) {
			return '';
		}

		$label = preg_match( '#<span class="aegis-ad__label">[^<]*</span>#', $markup, $found ) ? $found[0] : '';

		return sprintf(
			'<div class="%1$s" aria-hidden="true">%2$s<div class="aegis-ad__inner"><span class="aegis-ad__link" style="width:%3$dpx;max-width:100%%;aspect-ratio:%3$d/%4$d"></span></div></div>',
			$ad[1],
			$label === '' ? '' : str_replace( '">', '" style="visibility:hidden">', $label ),
			(int) $ad[2],
			(int) $ad[3]
		);
	}
}
