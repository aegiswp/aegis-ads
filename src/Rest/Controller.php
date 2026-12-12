<?php
/**
 * REST API for the Aegis Ads app, the block editor, and the tracker.
 *
 * @package Aegis\Ads\Rest
 */

declare( strict_types=1 );

namespace Aegis\Ads\Rest;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Aegis\Ads\Ads\Ad;
use Aegis\Ads\Ads\Advertisers;
use Aegis\Ads\Ads\PostType;
use Aegis\Ads\Ads\Renderer;
use Aegis\Ads\Content\MediaKit;
use Aegis\Ads\Admin\Setup;
use Aegis\Ads\Content\AdInserter;
use Aegis\Ads\Content\AdvancedAds;
use Aegis\Ads\Content\WpAdCenter;
use Aegis\Ads\Content\Transfer;
use Aegis\Ads\Content\WpQuads;
use Aegis\Ads\Frontend\AdsTxt;
use Aegis\Ads\Insights\Report;
use Aegis\Ads\Insights\Stats;
use Aegis\Ads\Networks\Networks;
use Aegis\Ads\Ads\Capabilities;
use Aegis\Ads\Networks\Google;
use Aegis\Ads\Placements\Placements;
use Aegis\Ads\Plugin;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use function get_option;
use function absint;
use function _prime_post_caches;
use function add_action;
use function apply_filters;
use function array_key_exists;
use function count;
use function current_user_can;
use function get_post_types;
use function get_posts;
use function get_terms;
use function in_array;
use function is_array;
use function is_bool;
use function is_int;
use function is_numeric;
use function is_scalar;
use function is_string;
use function is_wp_error;
use function register_rest_route;
use function rest_ensure_response;
use function sanitize_text_field;
use function strlen;
use function wp_delete_term;
use function wp_insert_post;
use function wp_update_post;

/**
 * Routes under aegis-ads/v1.
 */
final class Controller {

	public const NS = 'aegis-ads/v1';

	/**
	 * HTTP methods, with the values WP_REST_Server gives the same names.
	 */
	public const READABLE  = 'GET';
	public const CREATABLE = 'POST';
	public const DELETABLE = 'DELETE';

	/**
	 * Registers the routes on rest_api_init.
	 */
	public function init(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	/**
	 * Site managers only.
	 */
	public static function can_manage(): bool {
		return current_user_can( Capabilities::CAP );
	}

	/**
	 * Administrators only: actions that reach beyond ads, such as ads.txt, the Google connection, whole-site
	 * export, import and reset. The Ads Manager role does not pass.
	 */
	public static function can_administer(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Network settings: site managers, except the header-bidding script address, which loads code on every
	 * page and is for administrators.
	 *
	 * @param WP_REST_Request|null $request Request, when there is one.
	 */
	public static function can_save_network( $request = null ): bool {
		$key = $request instanceof WP_REST_Request ? (string) $request->get_param( 'key' ) : '';

		return $key === 'prebid' ? self::can_administer() : self::can_manage();
	}

	/**
	 * Every route takes `args`: type, limits, and a sanitize and validate callback. Handlers still read the JSON
	 * body themselves and sanitise each field again (the args are the first gate). Fields that only reach a
	 * network's or package's own sanitiser are not listed.
	 */
	public function routes(): void {
		$manage = array( self::class, 'can_manage' );
		$edit   = static fn (): bool => current_user_can( 'edit_posts' );
		$id     = '(?P<id>\d+)';
		$id_arg = array( 'id' => self::arg_id() );
		$ad_arg = array(
			'title'    => self::arg_text( 200 ),
			'settings' => self::arg_object(),
		);

		register_rest_route(
			self::NS,
			'/state',
			array(
				'methods'             => self::READABLE,
				'callback'            => array( $this, 'state' ),
				'permission_callback' => $manage,
				'args'                => array(),
			)
		);
		register_rest_route(
			self::NS,
			'/ads',
			array(
				array(
					'methods'             => self::READABLE,
					'callback'            => array( $this, 'ad_options' ),
					'permission_callback' => $edit,
					'args'                => array(),
				),
				array(
					'methods'             => self::CREATABLE,
					'callback'            => array( $this, 'create_ad' ),
					'permission_callback' => $manage,
					'args'                => $ad_arg + array(
						'type'    => self::arg_ad_type(),
						'content' => self::arg_raw( 200000 ),
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/ads/' . $id,
			array(
				array(
					'methods'             => self::CREATABLE,
					'callback'            => array( $this, 'update_ad' ),
					'permission_callback' => $manage,
					'args'                => $id_arg + $ad_arg + array(
						'status' => self::arg_text( 20, 'sanitize_key' ),
					),
				),
				array(
					'methods'             => self::DELETABLE,
					'callback'            => array( $this, 'delete_ad' ),
					'permission_callback' => $manage,
					'args'                => $id_arg,
				),
			)
		);
		register_rest_route(
			self::NS,
			'/ads/' . $id . '/duplicate',
			array(
				'methods'             => self::CREATABLE,
				'callback'            => array( $this, 'duplicate_ad' ),
				'permission_callback' => $manage,
				'args'                => $id_arg,
			)
		);
		// Renders the creative, which can run PHP ads: managers only.
		register_rest_route(
			self::NS,
			'/ads/' . $id . '/preview',
			array(
				'methods'             => self::READABLE,
				'callback'            => array( $this, 'preview_ad' ),
				'permission_callback' => $manage,
				'args'                => $id_arg,
			)
		);
		register_rest_route(
			self::NS,
			'/ads/from-blocks',
			array(
				'methods'             => self::CREATABLE,
				'callback'            => array( $this, 'ad_from_blocks' ),
				'permission_callback' => $manage,
				'args'                => array(
					'title'    => self::arg_text( 200 ),
					'content'  => self::arg_raw( 200000 ),
					'activate' => self::arg_flag(),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/placements',
			array(
				'methods'             => self::CREATABLE,
				'callback'            => array( $this, 'save_placements' ),
				'permission_callback' => $manage,
				'args'                => array(
					'placements' => self::arg_array( 500 ),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/place',
			array(
				'methods'             => self::CREATABLE,
				'callback'            => array( $this, 'place' ),
				'permission_callback' => $manage,
				'args'                => array(
					'id'        => self::arg_text( 60, 'sanitize_key' ),
					'type'      => self::arg_text( 20, 'sanitize_key' ),
					'hook'      => self::arg_text( 100, 'sanitize_key' ),
					'position'  => self::arg_text( 40, 'sanitize_key' ),
					'paragraph' => self::arg_uint( 1000 ),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/google',
			array(
				'methods'             => self::CREATABLE,
				'callback'            => array( $this, 'save_google' ),
				'permission_callback' => array( self::class, 'can_administer' ),
				'args'                => array(
					'client_id'     => self::arg_text( 300 ),
					'client_secret' => self::arg_text( 300 ),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/networks/import',
			array(
				'methods'             => self::CREATABLE,
				'callback'            => array( $this, 'import_units' ),
				'permission_callback' => $manage,
				'args'                => array(
					'network' => self::arg_enum( array( 'adsense', 'gam' ) ),
					'units'   => self::arg_raw( 50000 ),
				),
			)
		);
		// The body's fields are the network's own; Networks::save() sanitises each by its definition.
		register_rest_route(
			self::NS,
			'/networks/(?P<key>[a-z0-9_-]+)',
			array(
				'methods'             => self::CREATABLE,
				'callback'            => array( $this, 'save_network' ),
				'permission_callback' => array( self::class, 'can_save_network' ),
				'args'                => array(
					'key' => self::arg_text( 40, 'sanitize_key' ),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/adstxt',
			array(
				'methods'             => self::CREATABLE,
				'callback'            => array( $this, 'save_ads_txt' ),
				'permission_callback' => array( self::class, 'can_administer' ),
				'args'                => array(
					'enabled'         => self::arg_flag(),
					'mode'            => self::arg_enum( array( 'content', 'redirect' ) ),
					'content'         => self::arg_raw( 200000 ),
					'redirect'        => self::arg_raw( 2048 ),
					'app_enabled'     => self::arg_flag(),
					'app_content'     => self::arg_raw( 200000 ),
					'owner_domain'    => self::arg_text( 253 ),
					'manager_domain'  => self::arg_text( 253 ),
					'manager_country' => self::arg_text( 2 ),
				),
			)
		);
		$advertiser_args = array(
			'name'    => self::arg_text( 200 ),
			'url'     => self::arg_text( 2048 ),
			'email'   => self::arg_text( 200 ),
			'logo_id' => self::arg_uint( PHP_INT_MAX ),
			'notes'   => self::arg_raw( 5000 ),
			'user'    => self::arg_uint( PHP_INT_MAX ),
		);
		register_rest_route(
			self::NS,
			'/advertisers',
			array(
				'methods'             => self::CREATABLE,
				'callback'            => array( $this, 'save_advertiser' ),
				'permission_callback' => $manage,
				'args'                => $advertiser_args,
			)
		);
		register_rest_route(
			self::NS,
			'/advertisers/' . $id,
			array(
				array(
					'methods'             => self::CREATABLE,
					'callback'            => array( $this, 'save_advertiser' ),
					'permission_callback' => $manage,
					'args'                => $id_arg + $advertiser_args,
				),
				array(
					'methods'             => self::DELETABLE,
					'callback'            => array( $this, 'delete_advertiser' ),
					'permission_callback' => $manage,
					'args'                => $id_arg,
				),
			)
		);
		$campaign_args = array(
			'name'       => self::arg_text( 200 ),
			'advertiser' => self::arg_uint( PHP_INT_MAX ),
			'start'      => self::arg_date( true ),
			'end'        => self::arg_date( true ),
			'goal_type'  => self::arg_enum( array( 'none', 'impressions', 'clicks' ), true ),
			'goal'       => self::arg_uint( PHP_INT_MAX ),
			'budget'     => self::arg_text( 100 ),
			'notes'      => self::arg_raw( 5000 ),
		);
		register_rest_route(
			self::NS,
			'/campaigns',
			array(
				'methods'             => self::CREATABLE,
				'callback'            => array( $this, 'save_campaign' ),
				'permission_callback' => $manage,
				'args'                => $campaign_args,
			)
		);
		register_rest_route(
			self::NS,
			'/campaigns/' . $id,
			array(
				array(
					'methods'             => self::CREATABLE,
					'callback'            => array( $this, 'save_campaign' ),
					'permission_callback' => $manage,
					'args'                => $id_arg + $campaign_args,
				),
				array(
					'methods'             => self::DELETABLE,
					'callback'            => array( $this, 'delete_campaign' ),
					'permission_callback' => $manage,
					'args'                => $id_arg,
				),
			)
		);
		register_rest_route(
			self::NS,
			'/insights',
			array(
				'methods'             => self::READABLE,
				'callback'            => array( $this, 'insights' ),
				'permission_callback' => $manage,
				'args'                => array(
					'days'       => self::arg_enum( array( 7, 30, 90, 365 ) ),
					'by'         => self::arg_breakdown(),
					'from'       => self::arg_date(),
					'to'         => self::arg_date(),
					'advertiser' => self::arg_uint( PHP_INT_MAX ),
					'campaign'   => self::arg_uint( PHP_INT_MAX ),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/media-kit',
			array(
				'methods'             => self::CREATABLE,
				'callback'            => array( $this, 'media_kit' ),
				'permission_callback' => $manage,
				'args'                => array(),
			)
		);
		register_rest_route(
			self::NS,
			'/package',
			array(
				array(
					'methods'             => self::READABLE,
					'callback'            => array( $this, 'export_package' ),
					'permission_callback' => array( self::class, 'can_administer' ),
					'args'                => array(),
				),
				array(
					'methods'             => self::CREATABLE,
					'callback'            => array( $this, 'import_package' ),
					'permission_callback' => array( self::class, 'can_administer' ),
					'args'                => array(
						'format'  => self::arg_text( 40 ),
						'version' => self::arg_uint( 1000 ),
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/sample',
			array(
				'methods'             => self::CREATABLE,
				'callback'            => array( $this, 'sample' ),
				'permission_callback' => array( self::class, 'can_administer' ),
				'args'                => array(),
			)
		);
		register_rest_route(
			self::NS,
			'/setup',
			array(
				'methods'             => self::CREATABLE,
				'callback'            => array( $this, 'run_setup' ),
				'permission_callback' => array( self::class, 'can_administer' ),
				'args'                => array(
					'skip'    => self::arg_flag(),
					'profile' => self::arg_enum( array( 'network', 'direct', 'both' ) ),
					'consent' => self::arg_enum( array( 'off', 'wait', 'npa' ) ),
					'ads_txt' => self::arg_flag(),
					'first'   => self::arg_enum( array( 'sample', 'own', 'import', '' ) ),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/reset',
			array(
				'methods'             => self::CREATABLE,
				'callback'            => array( $this, 'reset' ),
				'permission_callback' => array( self::class, 'can_administer' ),
				'args'                => array(
					'confirm'   => self::arg_text( 20 ),
					'permanent' => self::arg_flag(),
				),
			)
		);
		// Public: pages are cached, so there is no nonce. Stats::track() bounds and checks everything itself.
		register_rest_route(
			self::NS,
			'/track',
			array(
				'methods'             => self::CREATABLE,
				'callback'            => array( Stats::class, 'track' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'e' => self::arg_array( PHP_INT_MAX ),
					'd' => self::arg_text( 10 ),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/sponsors',
			array(
				'methods'             => self::READABLE,
				'callback'            => array( $this, 'sponsors' ),
				'permission_callback' => $manage,
				'args'                => array(),
			)
		);
	}

	/**
	 * Positive ID from the URL.
	 *
	 * @return array<string, mixed>
	 */
	public static function arg_id(): array {
		return array(
			'type'              => 'integer',
			'minimum'           => 1,
			'sanitize_callback' => 'absint',
			'validate_callback' => 'rest_validate_request_arg',
		);
	}

	/**
	 * Short text, limited in length. Numbers are accepted as text.
	 *
	 * @param int    $max      Most characters.
	 * @param string $sanitize Sanitize callback.
	 * @return array<string, mixed>
	 */
	public static function arg_text( int $max, string $sanitize = 'sanitize_text_field' ): array {
		return array(
			'type'              => 'string',
			'maxLength'         => $max,
			'sanitize_callback' => $sanitize,
			'validate_callback' => static fn ( $value ): bool => is_scalar( $value ) && strlen( (string) $value ) <= $max,
		);
	}

	/**
	 * Text that must stay as sent (markup, ad code, lines of a file), limited in length.
	 *
	 * @param int $max Most characters.
	 * @return array<string, mixed>
	 */
	public static function arg_raw( int $max ): array {
		return array(
			'type'              => 'string',
			'maxLength'         => $max,
			'sanitize_callback' => array( self::class, 'keep' ),
			'validate_callback' => static fn ( $value ): bool => is_scalar( $value ) && strlen( (string) $value ) <= $max,
		);
	}

	/**
	 * Whole number from 0 up; an empty value counts as 0.
	 *
	 * @param int $max Largest value.
	 * @return array<string, mixed>
	 */
	public static function arg_uint( int $max ): array {
		return array(
			'type'              => 'integer',
			'minimum'           => 0,
			'maximum'           => $max,
			'sanitize_callback' => 'absint',
			'validate_callback' => static fn ( $value ): bool => $value === '' || $value === null || ( is_numeric( $value ) && $value >= 0 && $value <= $max ),
		);
	}

	/**
	 * Boolean in any of the forms a form or script sends.
	 *
	 * @return array<string, mixed>
	 */
	public static function arg_flag(): array {
		return array(
			'type'              => 'boolean',
			'sanitize_callback' => 'rest_sanitize_boolean',
			'validate_callback' => static fn ( $value ): bool => is_bool( $value ) || in_array( $value, array( 0, 1, '0', '1', '', 'true', 'false' ), true ),
		);
	}

	/**
	 * One of a fixed set.
	 *
	 * @param list<int|string> $values      Allowed values.
	 * @param bool             $allow_empty Also accept an empty string.
	 * @return array<string, mixed>
	 */
	public static function arg_enum( array $values, bool $allow_empty = false ): array {
		return array(
			'type'              => is_int( $values[0] ?? '' ) ? 'integer' : 'string',
			'enum'              => $values,
			'sanitize_callback' => 'sanitize_text_field',
			'validate_callback' => static fn ( $value ): bool => ( $allow_empty && $value === '' ) || ( is_scalar( $value ) && in_array( is_int( $values[0] ?? '' ) ? (int) $value : (string) $value, $values, true ) ),
		);
	}

	/**
	 * A real calendar date (Y-m-d), or empty when allowed.
	 *
	 * @param bool $allow_empty Also accept an empty string.
	 * @return array<string, mixed>
	 */
	public static function arg_date( bool $allow_empty = false ): array {
		return array(
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_text_field',
			'validate_callback' => static fn ( $value ): bool => ( $allow_empty && $value === '' ) || ( is_string( $value ) && Stats::is_date( $value ) ),
		);
	}

	/**
	 * A list, limited in length.
	 *
	 * @param int $max Most items.
	 * @return array<string, mixed>
	 */
	public static function arg_array( int $max ): array {
		return array(
			'type'              => 'array',
			'maxItems'          => $max,
			'sanitize_callback' => array( self::class, 'keep' ),
			'validate_callback' => static fn ( $value ): bool => is_array( $value ) && count( $value ) <= $max,
		);
	}

	/**
	 * A key-value object; its fields go through the ad sanitiser.
	 *
	 * @return array<string, mixed>
	 */
	public static function arg_object(): array {
		return array(
			'type'              => 'object',
			'sanitize_callback' => array( self::class, 'keep' ),
			'validate_callback' => static fn ( $value ): bool => is_array( $value ),
		);
	}

	/**
	 * An ad type the plugin knows.
	 *
	 * @return array<string, mixed>
	 */
	public static function arg_ad_type(): array {
		return array(
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_key',
			'validate_callback' => static fn ( $value ): bool => is_string( $value ) && array_key_exists( $value, Ad::types() ),
		);
	}

	/**
	 * An Insights breakdown.
	 *
	 * @return array<string, mixed>
	 */
	public static function arg_breakdown(): array {
		return array(
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_key',
			'validate_callback' => static fn ( $value ): bool => is_string( $value ) && array_key_exists( $value, Report::breakdowns() ),
		);
	}

	/**
	 * Sanitize callback that leaves the value as sent.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	public static function keep( $value ) {
		return $value;
	}

	/**
	 * Route handler for the app state.
	 */
	public function state(): WP_REST_Response {
		return rest_ensure_response( self::app_state() );
	}

	/**
	 * Everything the Aegis Ads app shows, including the default Insights report.
	 *
	 * @return array<string, mixed>
	 */
	public static function app_state(): array {
		$stats = Stats::per_ad_30();
		$ads   = array();

		foreach ( self::ad_ids() as $ad_id ) {
			$ad = Ad::get( $ad_id );

			if ( $ad ) {
				$row          = Ad::to_app( $ad );
				$row['stats'] = $stats[ $ad_id ] ?? array(
					'impressions' => 0,
					'viewable'    => 0,
					'clicks'      => 0,
					'ctr'         => 0,
				);
				$ads[]        = $row;
			}
		}

		[ $from, $to ]    = Stats::range( 30 );
		$insights         = Report::build( 'ad', $from, $to );
		$insights['days'] = 30;
		$overview         = self::overview( $insights );

		$state = array(
			'ads'         => $ads,
			'placements'  => Placements::all(),
			'networks'    => Networks::for_app(),
			'advertisers' => Advertisers::advertisers(),
			'campaigns'   => self::campaigns_with_stats( $ads ),
			'adsTxt'      => self::ads_txt_state(),
			'setup'       => Setup::state(),
			'overview'    => $overview,
			'insights'    => $insights,
			'mediaKit'    => MediaKit::status(),
			'hooks'       => self::hooks(),
			'postTypes'   => self::post_types(),
			'terms'       => self::terms(),
			'groups'      => array(),
			'presets'     => array(),
			'membership'  => function_exists( 'wc_memberships_is_user_active_member' ) || function_exists( 'pmpro_hasMembershipLevel' ) || class_exists( '\MeprUtils' ),
			'google'      => Google::status(),
			'adInserter'  => (bool) get_option( 'ad_inserter' ),
		);

		/**
		 * Filters the Aegis Ads app state (Aegis Pro adds groups and Visibility Presets).
		 *
		 * @param array<string, mixed> $state State.
		 */
		return apply_filters( 'aegis_ads_app_state', $state );
	}

	/**
	 * Every ad ID that is not in the Trash, newest first, up to 500.
	 *
	 * @param bool $published_only Only published ads (for users who may not manage ads).
	 * @return list<int>
	 */
	private static function ad_ids( bool $published_only = false ): array {
		$ids = get_posts(
			array(
				'post_type'              => PostType::POST_TYPE,
				'post_status'            => $published_only ? 'publish' : array( 'publish', 'draft', 'pending', 'future', 'private' ),
				'posts_per_page'         => 500, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- Bounded ad list for the Ads Manager, admin-only.
				'orderby'                => 'date',
				'order'                  => 'DESC',
				'fields'                 => 'ids',
				'update_post_term_cache' => false,
			)
		);
		$ids = array_map( 'intval', $ids );

		if ( $ids ) {
			_prime_post_caches( $ids, true, false );
		}

		return $ids;
	}

	/**
	 * Campaigns with their ads' lifetime numbers and goal progress.
	 *
	 * @param list<array<string, mixed>>|null $ads Ads already loaded for the app. Null loads them.
	 * @return list<array<string, mixed>>
	 */
	public static function campaigns_with_stats( ?array $ads = null ): array {
		$by_campaign = array();

		if ( $ads === null ) {
			foreach ( self::ad_ids() as $ad_id ) {
				$ad = Ad::get( $ad_id );

				if ( $ad && $ad['campaign'] ) {
					$by_campaign[ (int) $ad['campaign'] ][] = $ad_id;
				}
			}
		} else {
			foreach ( $ads as $ad ) {
				if ( ! empty( $ad['campaign'] ) ) {
					$by_campaign[ (int) $ad['campaign'] ][] = (int) $ad['id'];
				}
			}
		}

		$out = array();

		foreach ( Advertisers::campaigns() as $campaign ) {
			$campaign_ads        = $by_campaign[ $campaign['id'] ] ?? array();
			$campaign['ads']     = $campaign_ads;
			$campaign['stats']   = Stats::lifetime( $campaign_ads );
			$campaign['running'] = Advertisers::campaign_running( $campaign );
			$out[]               = $campaign;
		}

		return $out;
	}

	/**
	 * State for the ads.txt editor. `app_problems` is the app-ads.txt counterpart of `problems`.
	 *
	 * @param array<string, string>|null $saved Settings just saved; null reads them.
	 * @return array<string, mixed>
	 */
	private static function ads_txt_state( ?array $saved = null ): array {
		$settings = $saved ?? AdsTxt::get();

		return array(
			'settings'     => $settings,
			'status'       => AdsTxt::status(),
			'hints'        => Networks::ads_txt_hints(),
			'problems'     => AdsTxt::validate( $settings['content'] ),
			'app_problems' => AdsTxt::validate( $settings['app_content'] ),
			'history'      => AdsTxt::history(),
		);
	}

	/**
	 * Overview numbers (last 30 days against the 30 before), taken from the 30-day report.
	 *
	 * @param array<string, mixed> $report Report::build() for the last 30 days.
	 * @return array<string, mixed>
	 */
	private static function overview( array $report ): array {
		return array(
			'from'     => $report['from'],
			'to'       => $report['to'],
			'totals'   => $report['totals'],
			'previous' => $report['previous'],
			'daily'    => $report['daily'],
		);
	}

	/**
	 * Front-end hook locations from Aegis Dash, grouped for a select.
	 *
	 * @return list<array{label: string, options: list<array{value: string, label: string}>}>
	 */
	private static function hooks(): array {
		$groups = array(
			'template-parts' => __( 'Theme template parts', 'aegis-ads' ),
			'content'        => __( 'Post content', 'aegis-ads' ),
			'global'         => __( 'Page', 'aegis-ads' ),
			'integrations'   => __( 'Integrations', 'aegis-ads' ),
		);
		$all    = class_exists( \Aegis\Plugin\Injection\LocationRegistry::class ) ? \Aegis\Plugin\Injection\LocationRegistry::get_grouped_for_select() : array();
		$out    = array();

		foreach ( $groups as $key => $label ) {
			$options = array();

			foreach ( (array) ( $all[ $key ] ?? array() ) as $hook => $hook_label ) {
				if ( $key === 'global' && ! in_array( $hook, array( 'wp_body_open', 'wp_footer' ), true ) ) {
					continue;
				}

				$options[] = array(
					'value' => (string) $hook,
					'label' => (string) $hook_label,
				);
			}

			if ( $options ) {
				$out[] = array(
					'label'   => $label,
					'options' => $options,
				);
			}
		}

		// WordPress's own comment form actions, so a placement can sit around the comments on any theme.
		$out[] = array(
			'label'   => __( 'Comments', 'aegis-ads' ),
			'options' => array(
				array(
					'value' => 'comment_form_before',
					'label' => __( 'Comments: before the comment form', 'aegis-ads' ),
				),
				array(
					'value' => 'comment_form_top',
					'label' => __( 'Comments: top of the comment form', 'aegis-ads' ),
				),
				array(
					'value' => 'comment_form_after',
					'label' => __( 'Comments: after the comment form', 'aegis-ads' ),
				),
			),
		);

		$extra = self::integration_hooks();

		if ( $extra ) {
			$out[] = array(
				'label'   => __( 'Plugins', 'aegis-ads' ),
				'options' => $extra,
			);
		}

		return $out;
	}

	/**
	 * Hook locations from plugins that are installed on this site.
	 *
	 * @return list<array{value: string, label: string}>
	 */
	private static function integration_hooks(): array {
		$catalog = array();

		if ( function_exists( 'buddypress' ) || class_exists( 'BuddyPress' ) ) {
			$catalog['bp_before_header']             = __( 'BuddyPress: before the header', 'aegis-ads' );
			$catalog['bp_after_header']              = __( 'BuddyPress: after the header', 'aegis-ads' );
			$catalog['bp_before_directory_activity'] = __( 'BuddyPress: before the activity directory', 'aegis-ads' );
			$catalog['bp_after_directory_activity']  = __( 'BuddyPress: after the activity directory', 'aegis-ads' );
		}

		if ( function_exists( 'bbpress' ) ) {
			$catalog['bbp_template_before_forums_loop']  = __( 'bbPress: before the forums', 'aegis-ads' );
			$catalog['bbp_template_after_forums_loop']   = __( 'bbPress: after the forums', 'aegis-ads' );
			$catalog['bbp_template_before_single_topic'] = __( 'bbPress: before a topic', 'aegis-ads' );
			$catalog['bbp_template_after_single_topic']  = __( 'bbPress: after a topic', 'aegis-ads' );
		}

		if ( function_exists( 'gamipress' ) ) {
			$catalog['gamipress_before_render_achievement'] = __( 'GamiPress: before an achievement', 'aegis-ads' );
			$catalog['gamipress_after_render_achievement']  = __( 'GamiPress: after an achievement', 'aegis-ads' );
			$catalog['gamipress_before_render_rank']        = __( 'GamiPress: before a rank', 'aegis-ads' );
		}

		if ( function_exists( 'genesis' ) ) {
			$catalog['genesis_before_header']  = __( 'Genesis: before the header', 'aegis-ads' );
			$catalog['genesis_before_content'] = __( 'Genesis: before the content', 'aegis-ads' );
			$catalog['genesis_after_entry']    = __( 'Genesis: after an entry', 'aegis-ads' );
			$catalog['genesis_before_footer']  = __( 'Genesis: before the footer', 'aegis-ads' );
		}

		if ( function_exists( 'wc_memberships' ) ) {
			$catalog['wc_memberships_before_my_memberships_list'] = __( 'WooCommerce Memberships: before the memberships', 'aegis-ads' );
		}

		if ( defined( 'PMPRO_VERSION' ) ) {
			$catalog['pmpro_before_account'] = __( 'Paid Memberships Pro: before the account', 'aegis-ads' );
			$catalog['pmpro_after_checkout'] = __( 'Paid Memberships Pro: after checkout', 'aegis-ads' );
		}

		if ( defined( 'MEPR_VERSION' ) ) {
			$catalog['mepr_account_nav'] = __( 'MemberPress: account navigation', 'aegis-ads' );
		}

		$options = array();

		foreach ( $catalog as $hook => $label ) {
			$options[] = array(
				'value' => $hook,
				'label' => $label,
			);
		}

		return $options;
	}

	/**
	 * Public post types for targeting and suppression.
	 *
	 * @return list<array{value: string, label: string}>
	 */
	public static function post_types(): array {
		$out = array();

		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type ) {
			if ( $type->name !== 'attachment' ) {
				$out[] = array(
					'value' => $type->name,
					'label' => (string) $type->labels->name,
				);
			}
		}

		return $out;
	}

	/**
	 * Categories and tags for targeting and suppression.
	 *
	 * @return list<array{id: int, name: string, taxonomy: string}>
	 */
	public static function terms(): array {
		$terms = get_terms(
			array(
				'taxonomy'   => array( 'category', 'post_tag' ),
				'hide_empty' => false,
				'number'     => 400,
				'orderby'    => 'count',
				'order'      => 'DESC',
			)
		);

		if ( is_wp_error( $terms ) ) {
			return array();
		}

		return array_map(
			static fn ( $t ): array => array(
				'id'       => (int) $t->term_id,
				'name'     => $t->name,
				'taxonomy' => $t->taxonomy,
			),
			$terms
		);
	}

	/**
	 * Lightweight ad list for the block editor's pickers. Users who cannot manage ads see published ads only.
	 */
	public function ad_options(): WP_REST_Response {
		$out = array();

		foreach ( self::ad_ids( ! self::can_manage() ) as $ad_id ) {
			$ad = Ad::get( $ad_id );

			if ( $ad ) {
				$out[] = array(
					'id'     => $ad_id,
					'title'  => $ad['title'] !== '' ? $ad['title'] : __( '(no title)', 'aegis-ads' ),
					'type'   => $ad['type'],
					'size'   => $ad['size'],
					'status' => $ad['status'],
				);
			}
		}

		return rest_ensure_response(
			array(
				'ads'    => $out,
				'groups' => apply_filters( 'aegis_ads_group_options', array() ),
			)
		);
	}

	/**
	 * Create an ad.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_ad( WP_REST_Request $request ) {
		$params = (array) $request->get_json_params();
		$type   = (string) ( $params['type'] ?? 'image' );
		$types  = Ad::types();

		$id = wp_insert_post(
			array(
				'post_type'    => PostType::POST_TYPE,
				'post_status'  => 'draft',
				'post_title'   => sanitize_text_field( (string) ( $params['title'] ?? '' ) ) ?: sprintf( /* translators: %s: ad type */ __( 'New %s ad', 'aegis-ads' ), strtolower( $types[ $type ]['label'] ?? '' ) ),
				'post_content' => $type === 'block' ? self::block_content( (string) ( $params['content'] ?? '' ) ) : '',
			),
			true
		);

		if ( is_wp_error( $id ) ) {
			return $id;
		}

		Ad::save( $id, Ad::sanitize( array_merge( (array) ( $params['settings'] ?? array() ), array( 'type' => $type ) ) ) );

		return rest_ensure_response( self::app_ad( $id ) );
	}

	/**
	 * Block markup for wp_insert_post(): filtered unless the user has unfiltered_html, and slashed because
	 * wp_insert_post() unslashes (without it, backslashes in block JSON are lost).
	 *
	 * @param string $content Block markup.
	 */
	private static function block_content( string $content ): string {
		return wp_slash( current_user_can( 'unfiltered_html' ) ? $content : wp_kses_post( $content ) );
	}

	/**
	 * Update an ad's title, status, and settings.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_ad( WP_REST_Request $request ) {
		$id = absint( $request['id'] );
		$ad = Ad::get( $id );

		if ( ! $ad ) {
			return new WP_Error( 'aegis_ads_not_found', __( 'Ad not found.', 'aegis-ads' ), array( 'status' => 404 ) );
		}

		$params = (array) $request->get_json_params();
		$post   = array( 'ID' => $id );

		if ( is_array( $params['settings'] ?? null ) ) {
			$problem = self::schedule_problem( Ad::sanitize( $params['settings'], $ad ) );

			if ( $problem ) {
				return $problem;
			}
		}

		if ( isset( $params['title'] ) ) {
			$post['post_title'] = sanitize_text_field( (string) $params['title'] );
		}

		if ( isset( $params['status'] ) && in_array( $params['status'], array( 'publish', 'draft' ), true ) ) {
			$post['post_status'] = (string) $params['status'];
		}

		if ( count( $post ) > 1 ) {
			wp_update_post( $post );
		}

		if ( is_array( $params['settings'] ?? null ) ) {
			Ad::save( $id, Ad::sanitize( $params['settings'], $ad ) );
		}

		Ad::flush();

		return rest_ensure_response( self::app_ad( $id ) );
	}

	/**
	 * Ad in the app's shape, with its numbers.
	 *
	 * @param int $id Ad ID.
	 * @return array<string, mixed>
	 */
	private static function app_ad( int $id ): array {
		Ad::flush();
		$ad    = Ad::get( $id );
		$row   = Ad::to_app( (array) $ad );
		$stats = Stats::per_ad_30();

		$row['stats'] = $stats[ $id ] ?? array(
			'impressions' => 0,
			'viewable'    => 0,
			'clicks'      => 0,
			'ctr'         => 0,
		);

		return $row;
	}

	/**
	 * Move an ad to the Trash and clear it from placements.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_ad( WP_REST_Request $request ) {
		$id = absint( $request['id'] );
		$ad = Ad::get( $id );

		if ( ! $ad ) {
			return new WP_Error( 'aegis_ads_not_found', __( 'Ad not found.', 'aegis-ads' ), array( 'status' => 404 ) );
		}

		if ( $ad['status'] !== 'trash' && ! wp_trash_post( $id ) ) {
			return new WP_Error( 'aegis_ads_delete_failed', __( 'The ad could not be moved to the Trash.', 'aegis-ads' ), array( 'status' => 500 ) );
		}

		$placements = Placements::all();

		foreach ( $placements as &$placement ) {
			if ( $placement['ad'] === 'ad:' . $id ) {
				$placement['ad']      = '';
				$placement['enabled'] = '0';
			}
		}

		unset( $placement );
		Placements::save( $placements );

		return rest_ensure_response(
			array(
				'deleted'    => true,
				'placements' => Placements::all(),
			)
		);
	}

	/**
	 * Copy an ad as a paused draft.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function duplicate_ad( WP_REST_Request $request ) {
		$ad = Ad::get( absint( $request['id'] ) );

		if ( ! $ad ) {
			return new WP_Error( 'aegis_ads_not_found', __( 'Ad not found.', 'aegis-ads' ), array( 'status' => 404 ) );
		}

		$id = wp_insert_post(
			array(
				'post_type'    => PostType::POST_TYPE,
				'post_status'  => 'draft',
				/* translators: %s: ad name */
				'post_title'   => sprintf( __( '%s (copy)', 'aegis-ads' ), $ad['title'] ),
				'post_content' => wp_slash( (string) $ad['content'] ),
			),
			true
		);

		if ( is_wp_error( $id ) ) {
			return $id;
		}

		Ad::save( $id, $ad );

		return rest_ensure_response( self::app_ad( $id ) );
	}

	/**
	 * Creative preview for the app and the editor.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function preview_ad( WP_REST_Request $request ): WP_REST_Response {
		$ad = Ad::get( absint( $request['id'] ) );

		return rest_ensure_response( array( 'html' => $ad ? Renderer::preview( $ad ) : '' ) );
	}

	/**
	 * "Create ad from blocks" in the block editor.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function ad_from_blocks( WP_REST_Request $request ) {
		$params  = (array) $request->get_json_params();
		$content = (string) ( $params['content'] ?? '' );

		if ( trim( $content ) === '' ) {
			return new WP_Error( 'aegis_ads_empty', __( 'Select the blocks to turn into an ad.', 'aegis-ads' ), array( 'status' => 400 ) );
		}

		$id = wp_insert_post(
			array(
				'post_type'    => PostType::POST_TYPE,
				'post_status'  => ! empty( $params['activate'] ) ? 'publish' : 'draft',
				'post_title'   => sanitize_text_field( (string) ( $params['title'] ?? '' ) ) ?: __( 'Block ad', 'aegis-ads' ),
				'post_content' => self::block_content( $content ),
			),
			true
		);

		if ( is_wp_error( $id ) ) {
			return $id;
		}

		Ad::save( $id, Ad::sanitize( array( 'type' => 'block' ) ) );

		return rest_ensure_response(
			array(
				'id'       => $id,
				'edit_url' => (string) get_edit_post_link( $id, 'raw' ),
			)
		);
	}

	/**
	 * Save every placement.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function save_placements( WP_REST_Request $request ): WP_REST_Response {
		$params = (array) $request->get_json_params();

		return rest_ensure_response( Placements::save( (array) ( $params['placements'] ?? array() ) ) );
	}

	/**
	 * Set one placement's location from the on-page placer.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function place( WP_REST_Request $request ) {
		$params = (array) $request->get_json_params();
		$id     = sanitize_key( (string) ( $params['id'] ?? '' ) );
		$list   = Placements::all();
		$found  = false;

		foreach ( $list as $index => $placement ) {
			if ( $placement['id'] !== $id ) {
				continue;
			}

			$found    = true;
			$parallax = $placement['type'] === 'parallax';

			if ( ( $params['type'] ?? '' ) === 'hook' ) {
				if ( $parallax ) {
					return new WP_Error( 'aegis_ads_parallax', __( 'Parallax shows inside the post. Click a paragraph, heading, or image.', 'aegis-ads' ), array( 'status' => 400 ) );
				}

				$placement['type'] = 'hook';
				$placement['hook'] = sanitize_key( (string) ( $params['hook'] ?? '' ) );
			} else {
				$placement['type']      = $parallax ? 'parallax' : 'content';
				$placement['position']  = (string) ( $params['position'] ?? 'after_paragraph' );
				$placement['paragraph'] = absint( $params['paragraph'] ?? 1 );
			}

			$list[ $index ] = $placement;
		}

		if ( ! $found ) {
			return new WP_Error( 'aegis_ads_not_found', __( 'Save the placement first.', 'aegis-ads' ), array( 'status' => 404 ) );
		}

		return rest_ensure_response( Placements::save( $list ) );
	}

	/**
	 * Store the Google OAuth client.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function save_google( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! Google::save_client( (array) $request->get_json_params() ) ) {
			return new WP_Error( 'aegis_ads_google', __( 'The Google client could not be saved.', 'aegis-ads' ), array( 'status' => 500 ) );
		}

		return rest_ensure_response(
			array_merge(
				Google::status(),
				array( 'authUrl' => Google::auth_url() )
			)
		);
	}

	/**
	 * Import AdSense or Ad Manager units as draft ads.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function import_units( WP_REST_Request $request ) {
		$params  = (array) $request->get_json_params();
		$network = (string) ( $params['network'] ?? '' );

		if ( ! in_array( $network, array( 'adsense', 'gam' ), true ) ) {
			return new WP_Error( 'aegis_ads_network', __( 'Choose AdSense or Google Ad Manager.', 'aegis-ads' ), array( 'status' => 400 ) );
		}

		$result = Google::import( $network, (string) ( $params['units'] ?? '' ) );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return rest_ensure_response( $result );
	}

	/**
	 * Save one network.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function save_network( WP_REST_Request $request ): WP_REST_Response {
		Networks::save( (string) $request['key'], (array) $request->get_json_params() );

		return rest_ensure_response(
			array(
				'networks' => Networks::for_app(),
				'adsTxt'   => self::ads_txt_state(),
			)
		);
	}

	/**
	 * Save ads.txt.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function save_ads_txt( WP_REST_Request $request ) {
		$input   = (array) $request->get_json_params();
		$problem = self::ads_txt_problem( $input );

		return $problem ? $problem : rest_ensure_response( self::ads_txt_state( AdsTxt::save( $input ) ) );
	}

	/**
	 * Refuse a typed ownership value that saving would drop, so it does not vanish behind "saved".
	 *
	 * @param array<string, mixed> $input Raw values.
	 */
	private static function ads_txt_problem( array $input ): ?WP_Error {
		$typed = static fn( string $key ): string => trim( (string) ( $input[ $key ] ?? '' ) );

		foreach ( array(
			'owner_domain'   => __( 'Owner Domain is not a domain such as example.com. Nothing was saved.', 'aegis-ads' ),
			'manager_domain' => __( 'Manager Domain is not a domain such as example.com. Nothing was saved.', 'aegis-ads' ),
		) as $key => $message ) {
			if ( $typed( $key ) !== '' && AdsTxt::clean_domain( $typed( $key ) ) === '' ) {
				return new WP_Error( 'aegis_ads_adstxt', $message, array( 'status' => 400 ) );
			}
		}

		if ( $typed( 'manager_domain' ) !== '' && $typed( 'manager_country' ) !== '' && AdsTxt::clean_country( $typed( 'manager_country' ) ) === '' ) {
			return new WP_Error( 'aegis_ads_adstxt', __( 'Manager Country needs a two-letter code such as US. Nothing was saved.', 'aegis-ads' ), array( 'status' => 400 ) );
		}

		if ( ( $input['mode'] ?? '' ) === 'redirect' && $typed( 'redirect' ) !== '' && AdsTxt::redirect_target( $typed( 'redirect' ) ) === '' ) {
			return new WP_Error( 'aegis_ads_adstxt', __( 'The redirect needs an https address on another file than this site\'s own. Nothing was saved.', 'aegis-ads' ), array( 'status' => 400 ) );
		}

		return null;
	}

	/**
	 * Create or update an advertiser.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function save_advertiser( WP_REST_Request $request ) {
		$result = Advertisers::save_advertiser( (array) $request->get_json_params(), absint( $request['id'] ?? 0 ) );

		return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
	}

	/**
	 * Delete an advertiser; its campaigns and ads stay, unassigned.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_advertiser( WP_REST_Request $request ) {
		$result = self::delete_term( absint( $request['id'] ), PostType::ADVERTISER );

		return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
	}

	/**
	 * Delete a term and say what happened: `deleted` only when WordPress really removed it.
	 *
	 * @param int    $id       Term ID.
	 * @param string $taxonomy Taxonomy.
	 * @return array{deleted: true}|WP_Error
	 */
	public static function delete_term( int $id, string $taxonomy ) {
		$result = wp_delete_term( $id, $taxonomy );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( $result !== true ) {
			return new WP_Error( 'aegis_ads_not_found', __( 'Not found, or it cannot be deleted.', 'aegis-ads' ), array( 'status' => $result === false ? 404 : 400 ) );
		}

		return array( 'deleted' => true );
	}

	/**
	 * Create or update a campaign.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function save_campaign( WP_REST_Request $request ) {
		$problem = self::schedule_problem( (array) $request->get_json_params() );

		if ( $problem ) {
			return $problem;
		}

		$result = Advertisers::save_campaign( (array) $request->get_json_params(), absint( $request['id'] ?? 0 ) );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		foreach ( self::campaigns_with_stats() as $campaign ) {
			if ( $campaign['id'] === $result['id'] ) {
				return rest_ensure_response( $campaign );
			}
		}

		return rest_ensure_response( $result );
	}

	/**
	 * A schedule that ends before it starts never runs, so it is refused instead of saved.
	 *
	 * @param array<string, mixed> $fields Fields with `start` and `end`, as a date or a date and time.
	 */
	private static function schedule_problem( array $fields ): ?WP_Error {
		$start = substr( (string) ( $fields['start'] ?? '' ), 0, 10 );
		$end   = substr( (string) ( $fields['end'] ?? '' ), 0, 10 );

		if ( $start !== '' && $end !== '' && $end < $start ) {
			return new WP_Error( 'aegis_ads_schedule', __( 'The end date is before the start date.', 'aegis-ads' ), array( 'status' => 400 ) );
		}

		return null;
	}

	/**
	 * Delete a campaign.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_campaign( WP_REST_Request $request ) {
		$result = self::delete_term( absint( $request['id'] ), PostType::CAMPAIGN );

		return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
	}

	/**
	 * Insights. Free: the last 30 days by ad. Aegis Pro: any range and breakdown.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function insights( WP_REST_Request $request ) {
		$pro  = Plugin::can( 'insights' );
		$by   = $pro ? (string) $request->get_param( 'by' ) : 'ad';
		$days = $pro ? absint( $request->get_param( 'days' ) ) : 30;
		$days = in_array( $days, array( 7, 30, 90, 365 ), true ) ? $days : 30;

		[ $from, $to ] = Stats::range( $days );

		$custom_from = (string) $request->get_param( 'from' );
		$custom_to   = (string) $request->get_param( 'to' );

		if ( $pro && ( $custom_from !== '' || $custom_to !== '' ) ) {
			$problem = Stats::check_range( $custom_from, $custom_to );

			if ( $problem !== null ) {
				return new WP_Error( 'aegis_ads_range', $problem, array( 'status' => 400 ) );
			}

			$from = $custom_from;
			$to   = $custom_to;
		}

		$advertiser = absint( $request->get_param( 'advertiser' ) );
		$campaign   = absint( $request->get_param( 'campaign' ) );
		$ads        = ( $advertiser || $campaign ) ? self::scoped_ad_ids( $advertiser, $campaign ) : array();

		return rest_ensure_response( Report::build( $by, $from, $to, $ads ) );
	}

	/**
	 * Ad IDs for an advertiser or campaign. A campaign wins when both are set.
	 * Trashed ads count, as in the unscoped breakdowns, and there is no cap.
	 * An empty match is [0] so the report stays empty instead of covering every ad.
	 *
	 * @param int $advertiser Advertiser term ID.
	 * @param int $campaign   Campaign term ID.
	 * @return list<int>
	 */
	public static function scoped_ad_ids( int $advertiser, int $campaign ): array {
		$ids = array();

		$all = array_map(
			'intval',
			get_posts(
				array(
					'post_type'              => PostType::POST_TYPE,
					'post_status'            => array( 'publish', 'draft', 'pending', 'future', 'private', 'trash' ),
					'posts_per_page'         => -1, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- IDs only, admin and token-gated reports.
					'fields'                 => 'ids',
					'no_found_rows'          => true,
					'update_post_term_cache' => false,
				)
			)
		);

		if ( $all ) {
			_prime_post_caches( $all, true, false );
		}

		foreach ( $all as $ad_id ) {
			$ad = Ad::get( $ad_id );

			if ( ! $ad ) {
				continue;
			}

			if ( $campaign ) {
				if ( (int) $ad['campaign'] === $campaign ) {
					$ids[] = $ad_id;
				}
			} elseif ( (int) $ad['advertiser'] === $advertiser ) {
				$ids[] = $ad_id;
			}
		}

		return $ids ? $ids : array( 0 );
	}

	/**
	 * Create or refresh the media kit page.
	 */
	public function media_kit(): WP_REST_Response|WP_Error {
		if ( MediaKit::create() === 0 ) {
			return new WP_Error( 'aegis_ads_forbidden', __( 'You cannot create pages.', 'aegis-ads' ), array( 'status' => 403 ) );
		}

		return rest_ensure_response( MediaKit::status() );
	}

	/**
	 * Downloadable package of ads, placements, advertisers, campaigns, and groups.
	 */
	public function export_package(): WP_REST_Response {
		return rest_ensure_response( Transfer::export() );
	}

	/**
	 * Import a package. The same file again updates items that share a key.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function import_package( WP_REST_Request $request ) {
		$package = $request->get_json_params();
		$notes   = array();

		// An Advanced Ads export file arrives as its XML text and is converted first.
		if ( is_array( $package ) && ( $package['format'] ?? '' ) === 'advanced-ads-xml' ) {
			$package = AdvancedAds::convert( (string) ( $package['xml'] ?? '' ) );

			if ( is_wp_error( $package ) ) {
				return $package;
			}

			$notes = (array) $package['notes'];
		}

		if ( is_array( $package ) && ( $package['format'] ?? '' ) === 'wp-adcenter-xml' ) {
			$package = WpAdCenter::convert( (string) ( $package['xml'] ?? '' ) );

			if ( is_wp_error( $package ) ) {
				return $package;
			}

			$notes = (array) $package['notes'];
		}

		if ( is_array( $package ) && ( $package['format'] ?? '' ) === 'wp-quads-json' ) {
			$package = WpQuads::convert( (string) ( $package['text'] ?? '' ) );

			if ( is_wp_error( $package ) ) {
				return $package;
			}

			$notes = (array) $package['notes'];
		}

		// Ad Inserter's free version has no export, so its settings are read from this site.
		if ( is_array( $package ) && ( $package['format'] ?? '' ) === 'ad-inserter-site' ) {
			$stored  = get_option( 'ad_inserter' );
			$package = is_array( $stored ) ? AdInserter::map( $stored ) : AdInserter::convert( (string) $stored );

			if ( is_wp_error( $package ) ) {
				return $package;
			}

			$notes = (array) $package['notes'];
		}

		if ( is_array( $package ) && ( $package['format'] ?? '' ) === 'ad-inserter-text' ) {
			$package = AdInserter::convert( (string) ( $package['text'] ?? '' ) );

			if ( is_wp_error( $package ) ) {
				return $package;
			}

			$notes = (array) $package['notes'];
		}

		$result = Transfer::import( is_array( $package ) ? $package : array() );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return rest_ensure_response( $notes ? $result + array( 'notes' => array_values( array_map( 'strval', $notes ) ) ) : $result );
	}

	/**
	 * Sample ads that do not need an ad network.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function sample() {
		$result = Transfer::sample();

		return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
	}

	/**
	 * POST /setup: apply the guided setup's answers, or close it with {skip: 1}.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function run_setup( WP_REST_Request $request ) {
		if ( ! empty( $request->get_param( 'skip' ) ) ) {
			Setup::skip();

			return rest_ensure_response( array( 'skipped' => true ) );
		}

		return rest_ensure_response( Setup::apply( (array) $request->get_json_params() ) );
	}

	/**
	 * POST /reset {confirm: "RESET", permanent} — remove ads, advertisers, campaigns, and groups.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function reset( WP_REST_Request $request ) {
		if ( (string) $request->get_param( 'confirm' ) !== 'RESET' ) {
			return new WP_Error( 'aegis_ads_reset_confirm', __( 'Type RESET to confirm.', 'aegis-ads' ), array( 'status' => 400 ) );
		}

		return rest_ensure_response( Transfer::reset( (bool) $request->get_param( 'permanent' ) ) );
	}

	/**
	 * Advertisers for the editor's Sponsored content picker.
	 */
	public function sponsors(): WP_REST_Response {
		return rest_ensure_response(
			array_map(
				static fn ( array $a ): array => array(
					'id'   => $a['id'],
					'name' => $a['name'],
				),
				Advertisers::advertisers()
			)
		);
	}
}
