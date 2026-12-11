<?php
/**
 * Looker Studio feed of daily ad numbers.
 *
 * @package Aegis\Ads\Insights
 */

declare( strict_types=1 );

namespace Aegis\Ads\Insights;

use Aegis\Ads\Settings;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use function __;
use function add_action;
use function hash_equals;
use function register_rest_route;
use function rest_ensure_response;
use function sanitize_text_field;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A token-protected JSON feed Looker Studio can pull.
 */
final class Looker {

	/**
	 * Register hooks.
	 */
	public function init(): void {
		add_action( 'rest_api_init', array( $this, 'route' ) );
	}

	/**
	 * Public route. The token is the permission.
	 *
	 * The token travels as ?token= because Looker Studio connectors can only send it in the address.
	 */
	public function route(): void {
		register_rest_route(
			'aegis-ads/v1',
			'/looker',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'feed' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'token' => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
	}

	/**
	 * Whether the feed is on and the given token is the current one.
	 *
	 * The comparison is against the decrypted token, so tokens saved in plain text by earlier versions keep working.
	 *
	 * @param string $given Token from the request.
	 */
	public static function authorised( string $given ): bool {
		$token = Settings::looker_token();

		return (string) Settings::get( 'looker' ) === '1' && $token !== '' && hash_equals( $token, sanitize_text_field( $given ) );
	}

	/**
	 * Daily rows for the last 90 days.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function feed( WP_REST_Request $request ) {
		if ( ! self::authorised( (string) $request->get_param( 'token' ) ) ) {
			return new WP_Error( 'aegis_ads_looker', __( 'Looker Studio is off, or the token does not match.', 'aegis-ads' ), array( 'status' => 403 ) );
		}

		[ $from, $to ] = Stats::range( 90 );
		$rows          = array();

		foreach ( Stats::grouped( 'day', $from, $to ) as $row ) {
			$rows[] = array(
				'day'         => $row['key'],
				'impressions' => $row['impressions'],
				'viewable'    => $row['viewable'],
				'clicks'      => $row['clicks'],
			);
		}

		$response = rest_ensure_response( array( 'rows' => $rows ) );
		$response->header( 'Cache-Control', 'no-store' );

		return $response;
	}
}
