<?php
/**
 * Site-wide Aegis Ads settings.
 *
 * @package Aegis\Ads
 */

declare( strict_types=1 );

namespace Aegis\Ads;

use Aegis\Plugin\Integrations\Secrets;
use function absint;
use function array_filter;
use function array_key_exists;
use function array_map;
use function array_values;
use function class_exists;
use function explode;
use function get_option;
use function implode;
use function in_array;
use function is_array;
use function is_int;
use function max;
use function min;
use function round;
use function sanitize_email;
use function sanitize_key;
use function sanitize_text_field;
use function sanitize_textarea_field;
use function update_option;
use function wp_generate_password;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One option holds every setting; defaults fill anything missing.
 */
final class Settings {

	public const OPTION = 'aegis_ads_settings';

	/**
	 * The Looker Studio token, encrypted. Kept out of the autoloaded settings.
	 */
	public const TOKEN_OPTION = 'aegis_ads_looker_token';

	/**
	 * Smallest values the settings screen offers, enforced on save.
	 */
	private const MIN_RETENTION  = 30;
	private const MIN_MAX_HEIGHT = 50;

	/**
	 * Request cache.
	 *
	 * @var array<string, mixed>|null
	 */
	private static ?array $cache = null;

	/**
	 * Looker token created by the last save() in this request, so the screen can show it once.
	 *
	 * @var string
	 */
	private static string $new_token = '';

	/**
	 * Defaults. Keys are grouped by the Settings view section they appear in.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			// General.
			'label'                      => '1',
			'label_text'                 => __( 'Advertisement', 'aegis-ads' ),
			'lazy_load'                  => '1',
			'fetch_margin'               => 100,
			'render_margin'              => 0,
			'mobile_scaling'             => 2,
			'fixed_height'               => '1',
			'max_height'                 => '1',
			'max_height_value'           => 600,
			'placeholders'               => '1',
			'one_per_campaign'           => '0',
			'group_fallback'             => 0,
			'hide_roles'                 => array(),
			// Consent.
			'consent'                    => 'off',
			'consent_cmp'                => 'auto',
			// Suppression.
			'suppress_post_types'        => array(),
			'suppress_tags'              => array(),
			'suppress_tag_archives'      => '0',
			'suppress_categories'        => array(),
			'suppress_category_archives' => '0',
			'suppress_author_archives'   => '0',
			'suppress_search'            => '0',
			'suppress_404'               => '1',
			'suppress_sponsored'         => '1',
			// Sponsored content.
			'sponsored_label'            => __( 'Sponsored', 'aegis-ads' ),
			'sponsored_auto'             => '1',
			'sponsored_disclosure'       => '',
			// Insights.
			'track'                      => '1',
			'track_logged_in'            => '0',
			'retention'                  => 395,
			'ga4'                        => '0',
			'reports'                    => 'off',
			'reports_to'                 => '',
			// Ad refresh (Pro).
			'refresh'                    => '0',
			'refresh_threshold'          => 70,
			'refresh_interval'           => 30,
			'refresh_max'                => 10,
			'refresh_advertisers'        => '',
			'refresh_line_items'         => '',
			'refresh_sizes'              => '',
			'refresh_slots'              => '',
			// Ad-block recovery (Pro).
			'adblock'                    => '0',
			'adblock_fallback'           => '1',
			'adblock_fallback_ad'        => 0,
			'adblock_message'            => '0',
			'adblock_title'              => __( 'Please support us', 'aegis-ads' ),
			'adblock_text'               => __( 'Ads keep this site free. Please turn off your ad blocker for this site, or keep reading.', 'aegis-ads' ),
			'adblock_dismissible'        => '1',
			'adblock_funding_choices'    => '0',
			// Click-fraud protection (Pro).
			'click_fraud'                => '0',
			'click_fraud_limit'          => 1,
			'click_fraud_hours'          => 24,
			// Looker Studio.
			'looker'                     => '0',
			'looker_token'               => '',
			// Media kit.
			'media_kit_page'             => 0,
		);
	}

	/**
	 * Every setting.
	 *
	 * @return array<string, mixed>
	 */
	public static function all(): array {
		if ( self::$cache === null ) {
			$stored      = get_option( self::OPTION, array() );
			self::$cache = array_merge( self::defaults(), is_array( $stored ) ? $stored : array() );
		}

		return self::$cache;
	}

	/**
	 * One setting.
	 *
	 * @param string $key Key.
	 * @return mixed
	 */
	public static function get( string $key ) {
		return self::all()[ $key ] ?? null;
	}

	/**
	 * Whether a "0"/"1" setting is on.
	 *
	 * @param string $key Key.
	 */
	public static function enabled( string $key ): bool {
		return (string) self::get( $key ) === '1';
	}

	/**
	 * Merge and save sanitized input.
	 *
	 * A posted `looker_token` is ignored: the token is only created on first use of the feed or when
	 * $rotate_token is true.
	 *
	 * @param array<string, mixed> $input        Raw values keyed by setting.
	 * @param bool                 $rotate_token Replace the Looker token.
	 */
	public static function save( array $input, bool $rotate_token = false ): void {
		$defaults = self::defaults();
		$current  = self::all();

		foreach ( $input as $key => $value ) {
			if ( ! array_key_exists( $key, $defaults ) || 'looker_token' === $key ) {
				continue;
			}

			$current[ $key ] = self::sanitize( (string) $key, $value, $defaults[ $key ] );
		}

		// The plugin enforces a 30 second minimum so advertisers never flag the site.
		$current['refresh_interval']  = max( 30, (int) $current['refresh_interval'] );
		$current['refresh_threshold'] = min( 100, max( 1, (int) $current['refresh_threshold'] ) );
		$current['click_fraud_limit'] = min( 10, max( 1, (int) $current['click_fraud_limit'] ) );
		$current['click_fraud_hours'] = min( 168, max( 1, (int) $current['click_fraud_hours'] ) );
		$current['retention']         = max( self::MIN_RETENTION, (int) $current['retention'] );
		$current['max_height_value']  = max( self::MIN_MAX_HEIGHT, (int) $current['max_height_value'] );

		$token = $rotate_token ? '' : self::looker_token();

		if ( (string) $current['looker'] === '1' && $token === '' ) {
			$token           = wp_generate_password( 32, false );
			self::$new_token = $token;
		}

		// The token has its own option, which is not autoloaded. One that an earlier build kept with the
		// settings moves there, encrypted, on this save.
		$sealed = self::seal( $token );

		if ( $sealed === '' ) {
			self::$new_token = '';
		}

		update_option( self::TOKEN_OPTION, $sealed, false );
		$current['looker_token'] = '';

		update_option( self::OPTION, $current, true );
		self::$cache = null;
	}

	/**
	 * Sanitize one value by the type of its default.
	 *
	 * @param string $key      Key.
	 * @param mixed  $value    Raw value.
	 * @param mixed  $fallback Default.
	 * @return mixed
	 */
	private static function sanitize( string $key, $value, $fallback ) {
		if ( is_array( $fallback ) ) {
			$list = is_array( $value ) ? $value : explode( ',', (string) $value );

			return in_array( $key, array( 'suppress_tags', 'suppress_categories' ), true )
				? array_values( array_filter( array_map( 'absint', $list ) ) )
				: array_values( array_filter( array_map( 'sanitize_key', $list ) ) );
		}

		if ( 'mobile_scaling' === $key ) {
			return round( max( 0.0, (float) $value ), 2 );
		}

		if ( is_int( $fallback ) ) {
			return absint( $value );
		}

		switch ( $key ) {
			case 'consent':
				return in_array( $value, array( 'off', 'wait', 'npa' ), true ) ? $value : 'off';
			case 'consent_cmp':
				return in_array( $value, array( 'auto', 'tcf', 'gcm', 'wpconsent', 'complianz', 'cookieyes', 'cookiebot', 'rcb' ), true ) ? $value : 'auto';
			case 'reports':
				return in_array( $value, array( 'off', 'weekly', 'monthly' ), true ) ? $value : 'off';
			case 'reports_to':
				return implode( ',', array_filter( array_map( 'sanitize_email', explode( ',', (string) $value ) ) ) );
			case 'adblock_text':
			case 'sponsored_disclosure':
				return sanitize_textarea_field( (string) $value );
		}

		if ( $fallback === '0' || $fallback === '1' ) {
			return in_array( (string) $value, array( '1', 'true', 'on' ), true ) ? '1' : '0';
		}

		return sanitize_text_field( (string) $value );
	}

	/**
	 * The Looker token in plain text, or '' when there is none, it cannot be read, or the secrets helper is missing.
	 */
	public static function looker_token(): string {
		$stored = (string) get_option( self::TOKEN_OPTION, '' );

		if ( $stored === '' ) {
			$stored = (string) self::get( 'looker_token' );
		}

		if ( $stored === '' || ! class_exists( Secrets::class ) ) {
			return '';
		}

		return Secrets::is_encrypted( $stored ) ? Secrets::decrypt( $stored ) : $stored;
	}

	/**
	 * The Looker token as the settings screen shows it.
	 */
	public static function looker_token_mask(): string {
		return class_exists( Secrets::class ) ? Secrets::mask( self::looker_token() ) : '';
	}

	/**
	 * The token the last save() created, once. The only time the plain token leaves the server.
	 */
	public static function take_new_token(): string {
		$token           = self::$new_token;
		self::$new_token = '';

		return $token;
	}

	/**
	 * Encrypted form of a token for storage. Empty when it cannot be encrypted: a secret is never stored in plain text.
	 *
	 * @param string $token Plain token.
	 */
	private static function seal( string $token ): string {
		if ( $token === '' || ! class_exists( Secrets::class ) ) {
			return '';
		}

		$sealed = Secrets::encrypt( $token );

		return Secrets::is_encrypted( $sealed ) ? $sealed : '';
	}

	/**
	 * Comma-separated setting as a list of trimmed strings.
	 *
	 * @param string $key Key.
	 * @return list<string>
	 */
	public static function list( string $key ): array {
		return array_values( array_filter( array_map( 'trim', explode( ',', (string) self::get( $key ) ) ) ) );
	}

	/**
	 * Feature keys the Aegis dashboard switch controls.
	 *
	 * @return array<int, string>
	 */
	public static function feature_keys(): array {
		$keys = array( 'label', 'lazy_load', 'placeholders', 'sponsored_auto', 'track' );

		return array_merge( $keys, array_values( array_intersect( array( 'refresh', 'adblock', 'click_fraud' ), Plugin::capabilities() ) ) );
	}

	/**
	 * How many of the features available on this site are on.
	 *
	 * @return array{on: int, total: int}
	 */
	public static function feature_counts(): array {
		$keys = self::feature_keys();
		$on   = 0;

		foreach ( $keys as $key ) {
			if ( self::enabled( $key ) ) {
				++$on;
			}
		}

		return array(
			'on'    => $on,
			'total' => count( $keys ),
		);
	}

	/**
	 * Switch every feature the dashboard controls on or off.
	 *
	 * @param bool $on Target state.
	 */
	public static function set_all( bool $on ): void {
		$input = array();

		foreach ( self::feature_keys() as $key ) {
			$input[ $key ] = $on ? '1' : '0';
		}

		self::save( $input );
	}
}
