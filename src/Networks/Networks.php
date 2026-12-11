<?php
/**
 * Ad network definitions and connection settings.
 *
 * @package Aegis\Ads\Networks
 */

declare( strict_types=1 );

namespace Aegis\Ads\Networks;

use Aegis\Ads\Frontend\Suppression;
use Aegis\Ads\Plugin;
use Aegis\Ads\Settings;
use function __;
use function add_action;
use function apply_filters;
use function array_key_exists;
use function did_action;
use function esc_attr;
use function esc_url;
use function esc_url_raw;
use function get_option;
use function is_array;
use function preg_replace;
use function sanitize_text_field;
use function update_option;
use function wp_parse_url;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Four kinds of network:
 * - "units": you place their ad units (GAM, AdSense, Media.net, Ezoic, Broadstreet);
 * - "managed": their script places ads by itself (Mediavine, Raptive);
 * - "own": deals you run as your own ads (affiliate and sponsors);
 * - "bidding": header bidding in front of Google Ad Manager (Prebid.js, Amazon APS; Aegis Pro).
 */
final class Networks {

	public const OPTION = 'aegis_ads_networks';

	/**
	 * Request cache.
	 *
	 * @var array<string, array<string, string>>|null
	 */
	private static ?array $cache = null;

	/**
	 * Built-in definitions, before the filter.
	 *
	 * @var array<string, array<string, mixed>>|null
	 */
	private static ?array $built_in = null;

	/**
	 * Register hooks.
	 */
	public function init(): void {
		add_action( 'wp_head', array( $this, 'head' ), 1 );
	}

	/**
	 * Network definitions. Extend with the `aegis_ads_networks` filter, which runs on every call.
	 *
	 * Field types: text, toggle, number, select (with options), textarea.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		/**
		 * Filters the ad networks. Add a network with fields, unit fields, and a `kind`;
		 * render its units with the `aegis_ads_network_unit_html` filter.
		 *
		 * @param array<string, array<string, mixed>> $networks Definitions keyed by network.
		 */
		return (array) apply_filters( 'aegis_ads_networks', self::built_in() );
	}

	/**
	 * The networks that ship with the plugin. Built once per request, after init so the labels are
	 * already translated; the 60-odd translations are the costly part of definitions().
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function built_in(): array {
		if ( self::$built_in !== null ) {
			return self::$built_in;
		}

		$networks = array(
			'gam'         => array(
				'label'       => __( 'Google Ad Manager', 'aegis-ads' ),
				'kind'        => 'units',
				'description' => __( 'Serve direct-sold and programmatic ads from your Ad Manager network with Google Publisher Tags.', 'aegis-ads' ),
				'help'        => 'https://support.google.com/admanager/answer/7674889',
				'fields'      => array(
					'network_code'   => array(
						'type'        => 'text',
						'label'       => __( 'Network code', 'aegis-ads' ),
						'placeholder' => '21812345678',
						'help'        => __( 'Admin → Global settings → Network code in Ad Manager.', 'aegis-ads' ),
					),
					'publisher_id'   => array(
						'type'        => 'text',
						'label'       => __( 'Publisher ID for ads.txt', 'aegis-ads' ),
						'placeholder' => 'pub-1234567890123456',
						'help'        => __( 'Optional. Adds the Google line to the ads.txt suggestions.', 'aegis-ads' ),
					),
					'single_request' => array(
						'type'    => 'toggle',
						'label'   => __( 'Single request', 'aegis-ads' ),
						'default' => '1',
						'help'    => __( 'Request every slot on the page at once so roadblocks and competitive exclusions work.', 'aegis-ads' ),
					),
					'collapse'       => array(
						'type'    => 'toggle',
						'label'   => __( 'Collapse empty slots', 'aegis-ads' ),
						'default' => '1',
						'help'    => __( 'Hide a slot when Ad Manager has nothing to fill it.', 'aegis-ads' ),
					),
				),
				'unit'        => array(
					'code'  => array(
						'type'        => 'text',
						'label'       => __( 'Ad unit code', 'aegis-ads' ),
						'placeholder' => 'homepage_leaderboard',
						'help'        => __( 'The code of the ad unit, or a path such as sports/leaderboard. The network code is added for you.', 'aegis-ads' ),
					),
					'sizes' => array(
						'type'        => 'text',
						'label'       => __( 'Sizes', 'aegis-ads' ),
						'placeholder' => '728x90, 970x250, 320x50',
						'help'        => __( 'Comma-separated. Sizes wider than the slot are skipped on smaller screens. Add "fluid" for native ads.', 'aegis-ads' ),
					),
				),
			),
			'adsense'     => array(
				'label'       => __( 'Google AdSense', 'aegis-ads' ),
				'kind'        => 'units',
				'description' => __( 'Show AdSense display and in-feed units, and optionally let Auto ads place ads for you.', 'aegis-ads' ),
				'help'        => 'https://support.google.com/adsense/answer/9274025',
				'fields'      => array(
					'publisher_id' => array(
						'type'        => 'text',
						'label'       => __( 'Publisher ID', 'aegis-ads' ),
						'placeholder' => 'ca-pub-1234567890123456',
					),
					'auto_ads'     => array(
						'type'    => 'toggle',
						'label'   => __( 'Auto ads', 'aegis-ads' ),
						'default' => '0',
						'help'    => __( 'Load the AdSense code on every page so the Auto ads you turned on in AdSense can run. Suppression rules still apply.', 'aegis-ads' ),
					),
				),
				'unit'        => array(
					'slot'       => array(
						'type'        => 'text',
						'label'       => __( 'Ad slot ID', 'aegis-ads' ),
						'placeholder' => '1234567890',
					),
					'format'     => array(
						'type'    => 'select',
						'label'   => __( 'Format', 'aegis-ads' ),
						'options' => array(
							'auto'        => __( 'Responsive', 'aegis-ads' ),
							'fixed'       => __( 'Fixed size (uses the ad size)', 'aegis-ads' ),
							'fluid'       => __( 'In-feed / in-article (fluid)', 'aegis-ads' ),
							'autorelaxed' => __( 'Multiplex', 'aegis-ads' ),
						),
					),
					'layout_key' => array(
						'type'        => 'text',
						'label'       => __( 'Layout key', 'aegis-ads' ),
						'placeholder' => '-fb+5w+4e-db+86',
						'help'        => __( 'In-feed units only.', 'aegis-ads' ),
					),
				),
			),
			'medianet'    => array(
				'label'       => __( 'Media.net', 'aegis-ads' ),
				'kind'        => 'units',
				'description' => __( 'Contextual ads from the Yahoo and Bing network.', 'aegis-ads' ),
				'help'        => 'https://www.media.net/',
				'fields'      => array(
					'customer_id' => array(
						'type'        => 'text',
						'label'       => __( 'Customer ID (CID)', 'aegis-ads' ),
						'placeholder' => '8CU123456',
					),
				),
				'unit'        => array(
					'crid' => array(
						'type'        => 'text',
						'label'       => __( 'Ad unit ID (crid)', 'aegis-ads' ),
						'placeholder' => '123456789',
					),
				),
			),
			'ezoic'       => array(
				'label'       => __( 'Ezoic', 'aegis-ads' ),
				'kind'        => 'units',
				'description' => __( 'Ezoic standalone integration: Ezoic fills the placeholders you place.', 'aegis-ads' ),
				'help'        => 'https://docs.ezoic.com/docs/ezoicads/integration/',
				'fields'      => array(
					'privacy'   => array(
						'type'    => 'toggle',
						'label'   => __( 'Load Ezoic privacy scripts', 'aegis-ads' ),
						'default' => '1',
						'help'    => __( 'Ezoic\'s Gatekeeper consent scripts, first in the page head. Turn off if another consent tool handles consent for Ezoic.', 'aegis-ads' ),
					),
					'adstxt_id' => array(
						'type'        => 'text',
						'label'       => __( 'Ads.txt Manager ID', 'aegis-ads' ),
						'placeholder' => '19390',
						'help'        => __( 'Ezoic keeps your ads.txt up to date when /ads.txt redirects to its Ads.txt Manager.', 'aegis-ads' ),
					),
				),
				'unit'        => array(
					'placeholder' => array(
						'type'        => 'number',
						'label'       => __( 'Placeholder ID', 'aegis-ads' ),
						'placeholder' => '101',
					),
				),
			),
			'broadstreet' => array(
				'label'       => __( 'Broadstreet', 'aegis-ads' ),
				'kind'        => 'units',
				'description' => __( 'Direct-sold campaigns from your Broadstreet network, served into zones.', 'aegis-ads' ),
				'help'        => 'https://information.broadstreetads.com/',
				'fields'      => array(
					'network_id' => array(
						'type'        => 'text',
						'label'       => __( 'Network ID', 'aegis-ads' ),
						'placeholder' => '1234',
					),
				),
				'unit'        => array(
					'zone' => array(
						'type'        => 'text',
						'label'       => __( 'Zone ID', 'aegis-ads' ),
						'placeholder' => '56789',
					),
				),
			),
			'mediavine'   => array(
				'label'       => __( 'Mediavine', 'aegis-ads' ),
				'kind'        => 'managed',
				'description' => __( 'Mediavine places and optimizes ads itself. Aegis Ads loads its script, respects your suppression rules, and points ads.txt at Mediavine.', 'aegis-ads' ),
				'help'        => 'https://help.mediavine.com/',
				'fields'      => array(
					'site_id' => array(
						'type'        => 'text',
						'label'       => __( 'Site ID', 'aegis-ads' ),
						'placeholder' => 'your-site-slug',
					),
				),
			),
			'raptive'     => array(
				'label'       => __( 'Raptive', 'aegis-ads' ),
				'kind'        => 'managed',
				'description' => __( 'Raptive (formerly AdThrive) places ads itself. Aegis Ads loads its script, respects your suppression rules, and points ads.txt at Raptive.', 'aegis-ads' ),
				'help'        => 'https://help.raptive.com/',
				'fields'      => array(
					'site_id' => array(
						'type'        => 'text',
						'label'       => __( 'Site ID', 'aegis-ads' ),
						'placeholder' => '5f0c1a2b3c4d5e6f7a8b9c0d',
					),
				),
			),
			'affiliate'   => array(
				'label'       => __( 'Affiliate & sponsors', 'aegis-ads' ),
				'kind'        => 'own',
				'description' => __( 'Run affiliate and sponsor deals as your own ads. Links get rel="sponsored" and your Amazon Associates tag.', 'aegis-ads' ),
				'help'        => 'https://affiliate-program.amazon.com/',
				'fields'      => array(
					'amazon_tag' => array(
						'type'        => 'text',
						'label'       => __( 'Amazon Associates tag', 'aegis-ads' ),
						'placeholder' => 'yoursite-20',
						'help'        => __( 'Added to Amazon links in your ads that have no tag yet.', 'aegis-ads' ),
					),
				),
			),
			'prebid'      => array(
				'label'       => __( 'Prebid.js', 'aegis-ads' ),
				'kind'        => 'bidding',
				'pro'         => true,
				'requires'    => 'gam',
				'description' => __( 'Header bidding: demand partners bid on each Ad Manager slot before it is requested.', 'aegis-ads' ),
				'help'        => 'https://docs.prebid.org/download.html',
				'fields'      => array(
					'script_url'  => array(
						'type'        => 'text',
						'label'       => __( 'Prebid.js build URL', 'aegis-ads' ),
						'placeholder' => 'https://example.com/prebid.js',
						'help'        => __( 'A Prebid.js build with your bidder adapters, hosted on your site or CDN.', 'aegis-ads' ),
					),
					'timeout'     => array(
						'type'    => 'number',
						'label'   => __( 'Timeout (ms)', 'aegis-ads' ),
						'default' => '1000',
					),
					'granularity' => array(
						'type'    => 'select',
						'label'   => __( 'Price granularity', 'aegis-ads' ),
						'default' => 'medium',
						'options' => array(
							'low'    => __( 'Low', 'aegis-ads' ),
							'medium' => __( 'Medium', 'aegis-ads' ),
							'high'   => __( 'High', 'aegis-ads' ),
							'auto'   => __( 'Auto', 'aegis-ads' ),
							'dense'  => __( 'Dense', 'aegis-ads' ),
						),
					),
					'bidders'     => array(
						'type'        => 'textarea',
						'label'       => __( 'Bids (JSON)', 'aegis-ads' ),
						'placeholder' => '{ "*": [ { "bidder": "appnexus", "params": { "placementId": 13144370 } } ] }',
						'help'        => __( 'Bids per ad unit code; "*" applies to every unit without its own entry.', 'aegis-ads' ),
					),
				),
			),
			'aps'         => array(
				'label'       => __( 'Amazon Publisher Services', 'aegis-ads' ),
				'kind'        => 'bidding',
				'pro'         => true,
				'requires'    => 'gam',
				'description' => __( 'Amazon Transparent Ad Marketplace bids on your Ad Manager slots alongside Prebid.', 'aegis-ads' ),
				'help'        => 'https://aps.amazon.com/aps/transparent-ad-marketplace/',
				'fields'      => array(
					'pub_id'  => array(
						'type'        => 'text',
						'label'       => __( 'Publisher ID', 'aegis-ads' ),
						'placeholder' => '1234-5678-90ab',
					),
					'timeout' => array(
						'type'    => 'number',
						'label'   => __( 'Timeout (ms)', 'aegis-ads' ),
						'default' => '1000',
					),
				),
			),
		);

		if ( did_action( 'init' ) ) {
			self::$built_in = $networks;
		}

		return $networks;
	}

	/**
	 * Saved settings for every network, with field defaults.
	 *
	 * @return array<string, array<string, string>>
	 */
	public static function all(): array {
		if ( self::$cache !== null ) {
			return self::$cache;
		}

		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		$out    = array();

		foreach ( self::definitions() as $key => $network ) {
			$values = array( 'enabled' => '0' );

			foreach ( (array) ( $network['fields'] ?? array() ) as $field => $def ) {
				$values[ $field ] = (string) ( $def['default'] ?? '' );
			}

			$out[ $key ] = array_merge( $values, is_array( $stored[ $key ] ?? null ) ? $stored[ $key ] : array() );
		}

		self::$cache = $out;

		return $out;
	}

	/**
	 * One network's settings.
	 *
	 * @param string $key Network.
	 * @return array<string, string>
	 */
	public static function get( string $key ): array {
		return self::all()[ $key ] ?? array( 'enabled' => '0' );
	}

	/**
	 * Whether a network is switched on (Pro networks also need Aegis Pro).
	 *
	 * @param string $key Network.
	 */
	public static function active( string $key ): bool {
		$definition = self::definitions()[ $key ] ?? null;

		if ( ! $definition || self::get( $key )['enabled'] !== '1' ) {
			return false;
		}

		if ( ! empty( $definition['pro'] ) && ! Plugin::can( 'bidding' ) ) {
			return false;
		}

		return empty( $definition['requires'] ) || self::active( (string) $definition['requires'] );
	}

	/**
	 * Save one network.
	 *
	 * @param string               $key   Network.
	 * @param array<string, mixed> $input Raw values.
	 */
	public static function save( string $key, array $input ): void {
		$definition = self::definitions()[ $key ] ?? null;

		if ( ! $definition ) {
			return;
		}

		$stored            = get_option( self::OPTION, array() );
		$stored            = is_array( $stored ) ? $stored : array();
		$values            = self::get( $key );
		$values['enabled'] = ! empty( $input['enabled'] ) ? '1' : '0';

		foreach ( (array) ( $definition['fields'] ?? array() ) as $field => $def ) {
			if ( ! array_key_exists( $field, $input ) ) {
				continue;
			}

			$value = $input[ $field ];

			// A script address runs on every page, so setting one takes the same right as raw HTML. Clearing it
			// stays open to anyone who may save the network.
			if ( $field === 'script_url' && trim( (string) $value ) !== '' && ! current_user_can( 'unfiltered_html' ) ) {
				continue;
			}

			switch ( $def['type'] ) {
				case 'toggle':
					$values[ $field ] = ! empty( $value ) ? '1' : '0';
					break;
				case 'number':
					$values[ $field ] = (string) absint( $value );
					break;
				case 'select':
					$values[ $field ] = array_key_exists( (string) $value, (array) $def['options'] ) ? (string) $value : (string) array_key_first( (array) $def['options'] );
					break;
				case 'textarea':
					// JSON bid config: keep it verbatim but valid.
					$decoded          = json_decode( (string) $value, true );
					$values[ $field ] = trim( (string) $value ) === '' || is_array( $decoded ) ? trim( (string) $value ) : (string) ( $values[ $field ] ?? '' );
					break;
				default:
					$values[ $field ] = self::clean_id( $key, $field, (string) $value );
			}
		}

		$stored[ $key ] = $values;
		update_option( self::OPTION, $stored, true );
		self::flush();
	}

	/**
	 * Forget the per-request settings and definitions caches.
	 */
	public static function flush(): void {
		self::$cache    = null;
		self::$built_in = null;
	}

	/**
	 * Normalize IDs people paste in different forms.
	 *
	 * @param string $network Network.
	 * @param string $field   Field.
	 * @param string $value   Raw value.
	 */
	private static function clean_id( string $network, string $field, string $value ): string {
		$value = trim( sanitize_text_field( $value ) );

		if ( $field === 'script_url' ) {
			return self::script_url( $value );
		}

		if ( $network === 'adsense' && $field === 'publisher_id' && $value !== '' ) {
			$digits = preg_replace( '/\D/', '', $value );
			return $digits !== '' ? 'ca-pub-' . $digits : '';
		}

		if ( $field === 'publisher_id' && $value !== '' ) {
			$digits = preg_replace( '/\D/', '', $value );
			return $digits !== '' ? 'pub-' . $digits : '';
		}

		return (string) preg_replace( '/[^A-Za-z0-9_.\-\/]/', '', $value );
	}

	/**
	 * A script URL that is safe to load on every page: absolute and https, or ''.
	 *
	 * @param string $url Raw value.
	 */
	public static function script_url( string $url ): string {
		$clean  = esc_url_raw( trim( $url ), array( 'https' ) );
		$scheme = (string) wp_parse_url( $clean, PHP_URL_SCHEME );
		$host   = (string) wp_parse_url( $clean, PHP_URL_HOST );

		return $scheme === 'https' && $host !== '' ? $clean : '';
	}

	/**
	 * Settings for the admin app, with Pro availability.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function for_app(): array {
		$out = array();

		foreach ( self::definitions() as $key => $network ) {
			$out[] = array(
				'key'         => $key,
				'label'       => (string) $network['label'],
				'kind'        => (string) $network['kind'],
				'description' => (string) $network['description'],
				'help'        => (string) ( $network['help'] ?? '' ),
				'pro'         => ! empty( $network['pro'] ),
				'requires'    => (string) ( $network['requires'] ?? '' ),
				'fields'      => (array) ( $network['fields'] ?? array() ),
				'unit'        => (array) ( $network['unit'] ?? array() ),
				'values'      => self::get( $key ),
				'active'      => self::active( $key ),
			);
		}

		return $out;
	}

	/**
	 * Early head output: network consent scripts, managed networks, and preconnect hints.
	 * Everything else loads from ads.js once consent allows.
	 */
	public function head(): void {
		if ( is_admin() || ! Suppression::ads_allowed() ) {
			return;
		}

		if ( self::active( 'ezoic' ) && self::get( 'ezoic' )['privacy'] === '1' ) {
			// Ezoic requires its Gatekeeper consent scripts first in <head>, synchronous, from these fixed URLs.
			// phpcs:disable WordPress.WP.EnqueuedResources.NonEnqueuedScript
			echo '<script data-cfasync="false" src="https://cmp.gatekeeperconsent.com/min.js"></script>' . "\n";
			echo '<script data-cfasync="false" src="https://the.gatekeeperconsent.com/cmp.min.js"></script>' . "\n";
			// phpcs:enable
		}

		$hosts = array();

		// In "wait" mode nothing may contact an ad host before consent, not even a preconnect.
		$connect = Settings::get( 'consent' ) !== 'wait';

		if ( $connect && self::active( 'gam' ) ) {
			$hosts[] = 'https://securepubads.g.doubleclick.net';
		}

		if ( $connect && self::active( 'adsense' ) ) {
			$hosts[] = 'https://pagead2.googlesyndication.com';
		}

		foreach ( $hosts as $host ) {
			printf( '<link rel="preconnect" href="%s" crossorigin>' . "\n", esc_url( $host ) );
		}

		if ( self::active( 'mediavine' ) && ( self::get( 'mediavine' )['site_id'] ?? '' ) !== '' ) {
			// Mediavine's loader must stay out of optimizers (data-noptimize, data-cfasync); the URL is escaped.
			printf( '<script async data-noptimize="1" data-cfasync="false" src="%s"></script>' . "\n", esc_url( 'https://scripts.mediavine.com/tags/' . rawurlencode( (string) self::get( 'mediavine' )['site_id'] ) . '.js' ) ); // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript
		}

		if ( self::active( 'raptive' ) && ( self::get( 'raptive' )['site_id'] ?? '' ) !== '' ) {
			$site = esc_attr( rawurlencode( (string) self::get( 'raptive' )['site_id'] ) );
			// Raptive's loader snippet: it adds a cache-busting value and the page URL itself.
			// $site is escaped above; rawurlencode() leaves only [A-Za-z0-9-_.~%], safe inside the JS string.
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<script data-no-optimize="1" data-cfasync="false">(function(w,d){w.adthrive=w.adthrive||{};w.adthrive.cmd=w.adthrive.cmd||[];w.adthrive.plugin="aegis-ads";w.adthrive.host="ads.adthrive.com";var s=d.createElement("script");s.async=true;s.referrerpolicy="no-referrer-when-downgrade";s.src="https://"+w.adthrive.host+"/sites/' . $site . '/ads.min.js?referrer="+w.encodeURIComponent(w.location.href)+"&cb="+(Math.floor(Math.random()*100)+1);var n=d.getElementsByTagName("script")[0];n.parentNode.insertBefore(s,n);})(window,document);</script>' . "\n";
		}
	}

	/**
	 * Lines and redirects the configured networks need in ads.txt.
	 *
	 * @return array{lines: list<array{line: string, network: string}>, redirect: array{url: string, network: string}|null}
	 */
	public static function ads_txt_hints(): array {
		$lines    = array();
		$redirect = null;
		$google   = 'f08c47fec0942fa0';

		if ( self::active( 'adsense' ) && self::get( 'adsense' )['publisher_id'] !== '' ) {
			$lines[] = array(
				'line'    => 'google.com, ' . preg_replace( '/^ca-/', '', self::get( 'adsense' )['publisher_id'] ) . ', DIRECT, ' . $google,
				'network' => 'adsense',
			);
		}

		if ( self::active( 'gam' ) && self::get( 'gam' )['publisher_id'] !== '' ) {
			$lines[] = array(
				'line'    => 'google.com, ' . self::get( 'gam' )['publisher_id'] . ', DIRECT, ' . $google,
				'network' => 'gam',
			);
		}

		if ( self::active( 'medianet' ) && self::get( 'medianet' )['customer_id'] !== '' ) {
			$lines[] = array(
				'line'    => 'media.net, ' . self::get( 'medianet' )['customer_id'] . ', DIRECT',
				'network' => 'medianet',
			);
		}

		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );

		if ( self::active( 'mediavine' ) && self::get( 'mediavine' )['site_id'] !== '' ) {
			$redirect = array(
				'url'     => 'https://adstxt.mediavine.com/sites/' . rawurlencode( self::get( 'mediavine' )['site_id'] ) . '/ads.txt',
				'network' => 'mediavine',
			);
		} elseif ( self::active( 'raptive' ) && self::get( 'raptive' )['site_id'] !== '' ) {
			$redirect = array(
				'url'     => 'https://ads.adthrive.com/sites/' . rawurlencode( self::get( 'raptive' )['site_id'] ) . '/ads.txt',
				'network' => 'raptive',
			);
		} elseif ( self::active( 'ezoic' ) && self::get( 'ezoic' )['adstxt_id'] !== '' ) {
			$redirect = array(
				'url'     => 'https://srv.adstxtmanager.com/' . rawurlencode( self::get( 'ezoic' )['adstxt_id'] ) . '/' . $host,
				'network' => 'ezoic',
			);
		}

		return array(
			'lines'    => $lines,
			'redirect' => $redirect,
		);
	}

	/**
	 * Front-end configuration (never includes anything secret).
	 *
	 * @return array<string, array<string, string>>
	 */
	public static function for_frontend(): array {
		$out = array();

		foreach ( array( 'gam', 'adsense', 'medianet', 'ezoic', 'broadstreet', 'prebid', 'aps' ) as $key ) {
			if ( ! self::active( $key ) ) {
				continue;
			}

			$values = self::get( $key );
			unset( $values['enabled'], $values['adstxt_id'], $values['publisher_id'] );

			if ( $key === 'adsense' ) {
				$values['client'] = self::get( 'adsense' )['publisher_id'];
			}

			if ( $key === 'prebid' ) {
				$values['script_url'] = self::script_url( (string) ( $values['script_url'] ?? '' ) );
				$values['bidders']    = json_decode( (string) $values['bidders'], true ) ?: new \stdClass();
			}

			$out[ $key ] = $values;
		}

		return $out;
	}
}
