<?php
/**
 * Ad model: one aegis_ad post plus its settings meta.
 *
 * @package Aegis\Ads\Ads
 */

declare( strict_types=1 );

namespace Aegis\Ads\Ads;

use Aegis\Ads\Networks\Networks;
use function absint;
use function array_key_exists;
use function array_slice;
use function count;
use function esc_url_raw;
use function implode;
use function is_int;
use function is_string;
use function strtoupper;
use function explode;
use function get_edit_post_link;
use function sanitize_key;
use function wp_slash;
use function in_array;
use function is_array;
use function json_decode;
use function preg_match;
use function preg_replace;
use function preg_split;
use function sanitize_text_field;
use function sanitize_textarea_field;
use function str_ireplace;
use function str_replace;
use function strtolower;
use function trim;
use function wp_get_attachment_image_src;
use function wp_json_encode;
use function wp_strip_all_tags;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settings live in one JSON meta value; block ads keep their blocks in post_content.
 */
final class Ad {

	public const META = '_aegis_ads_ad';

	/**
	 * Request cache.
	 *
	 * @var array<int, array<string, mixed>|null>
	 */
	private static array $cache = array();

	/**
	 * Post the next direct write of META is for; set by the meta auth check, which is the only hook that knows the post.
	 *
	 * @var int
	 */
	private static int $writing = 0;

	/**
	 * True while save() writes data that already went through sanitize().
	 *
	 * @var bool
	 */
	private static bool $trusted = false;

	/**
	 * Ad types.
	 *
	 * @return array<string, array{label: string, icon: string, description: string}>
	 */
	public static function types(): array {
		$types = array(
			'image'   => array(
				'label'       => __( 'Image', 'aegis-ads' ),
				'icon'        => 'format-image',
				'description' => __( 'A banner image that links to the advertiser.', 'aegis-ads' ),
			),
			'text'    => array(
				'label'       => __( 'Text', 'aegis-ads' ),
				'icon'        => 'editor-paragraph',
				'description' => __( 'A headline, a short text, and a link, styled by your theme.', 'aegis-ads' ),
			),
			'block'   => array(
				'label'       => __( 'Block', 'aegis-ads' ),
				'icon'        => 'block-default',
				'description' => __( 'Any blocks or a whole section, designed in the block editor.', 'aegis-ads' ),
			),
			'html'    => array(
				'label'       => __( 'HTML / Code', 'aegis-ads' ),
				'icon'        => 'editor-code',
				'description' => __( 'Ad code from any ad server, affiliate program, or sponsor.', 'aegis-ads' ),
			),
			'network' => array(
				'label'       => __( 'Network unit', 'aegis-ads' ),
				'icon'        => 'networking',
				'description' => __( 'An ad unit from a connected ad network.', 'aegis-ads' ),
			),
		);

		/**
		 * The ad types offered. Add-ons add their own and print them through aegis_ads_creative.
		 *
		 * @param array<string, array{label: string, icon: string, description: string}> $types Types by key.
		 */
		return (array) apply_filters( 'aegis_ads_ad_types', $types );
	}

	/**
	 * Whether the current user may add or change PHP ads. Aegis Ads itself never runs PHP.
	 */
	public static function can_manage_php(): bool {
		/**
		 * Return true to let the current user store PHP in an ad. Aegis Pro answers for administrators.
		 *
		 * @param bool $allowed False by default.
		 */
		return (bool) apply_filters( 'aegis_ads_can_manage_php', false );
	}

	/**
	 * IAB sizes offered in the size pickers.
	 *
	 * @return array<string, string>
	 */
	public static function sizes(): array {
		return array(
			''        => __( 'Responsive (any size)', 'aegis-ads' ),
			'728x90'  => __( 'Leaderboard — 728×90', 'aegis-ads' ),
			'970x90'  => __( 'Large leaderboard — 970×90', 'aegis-ads' ),
			'970x250' => __( 'Billboard — 970×250', 'aegis-ads' ),
			'300x250' => __( 'Medium rectangle — 300×250', 'aegis-ads' ),
			'336x280' => __( 'Large rectangle — 336×280', 'aegis-ads' ),
			'300x600' => __( 'Half page — 300×600', 'aegis-ads' ),
			'160x600' => __( 'Wide skyscraper — 160×600', 'aegis-ads' ),
			'320x50'  => __( 'Mobile banner — 320×50', 'aegis-ads' ),
			'320x100' => __( 'Large mobile banner — 320×100', 'aegis-ads' ),
			'300x50'  => __( 'Mobile leaderboard — 300×50', 'aegis-ads' ),
			'468x60'  => __( 'Banner — 468×60', 'aegis-ads' ),
		);
	}

	/**
	 * Default settings.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'type'              => 'image',
			'size'              => '',
			'url'               => '',
			'new_tab'           => '1',
			'sponsored'         => '1',
			'image_id'          => 0,
			'image_url'         => '',
			'alt'               => '',
			'headline'          => '',
			'body'              => '',
			'cta'               => '',
			'html'              => '',
			'php'               => '',
			'css'               => '',
			'js'                => '',
			'nofollow'          => '0',
			'cloak'             => '0',
			'link_all'          => '0',
			'network'           => '',
			'unit'              => array(),
			'gam_keys'          => '',
			'advertiser'        => 0,
			'campaign'          => 0,
			'notes'             => '',
			// Aegis Pro delivery rules; stored for everyone so nothing is lost when Pro is off.
			'start'             => '',
			'end'               => '',
			'cap_session'       => 0,
			'cap_day'           => 0,
			'countries'         => '',
			'country_mode'      => 'include',
			'cities'            => '',
			'city_mode'         => 'include',
			'regions'           => '',
			'region_mode'       => 'include',
			'radius_km'         => 0,
			'radius_lat'        => '',
			'radius_lng'        => '',
			'languages'         => '',
			'language_mode'     => 'include',
			'user_agent'        => '',
			'user_agent_mode'   => 'include',
			'visitor'           => '',
			'pageviews_min'     => 0,
			'pageviews_max'     => 0,
			'seen_max'          => 0,
			'clicked_max'       => 0,
			'limit_impressions' => 0,
			'limit_clicks'      => 0,
			'pace'              => '0',
			'fallback'          => 0,
			'once'              => '0',
		);
	}

	/**
	 * One ad with its settings, or null.
	 *
	 * @param int $id Post ID.
	 * @return array<string, mixed>|null
	 */
	public static function get( int $id ): ?array {
		if ( array_key_exists( $id, self::$cache ) ) {
			return self::$cache[ $id ];
		}

		$post = get_post( $id );

		if ( ! $post || $post->post_type !== PostType::POST_TYPE ) {
			self::$cache[ $id ] = null;
			return null;
		}

		$raw  = get_post_meta( $id, self::META, true );
		$data = is_string( $raw ) ? json_decode( $raw, true ) : $raw;
		$data = array_merge( self::defaults(), is_array( $data ) ? $data : array() );

		$data['id']      = $id;
		$data['title']   = $post->post_title;
		$data['status']  = $post->post_status;
		$data['content'] = $post->post_content;

		self::$cache[ $id ] = $data;

		return $data;
	}

	/**
	 * Width and height from "300x250".
	 *
	 * @param string $size Size string.
	 * @return array{0: int, 1: int}|null
	 */
	public static function dimensions( string $size ): ?array {
		return preg_match( '/^(\d{1,4})x(\d{1,4})$/', $size, $m ) ? array( (int) $m[1], (int) $m[2] ) : null;
	}

	/**
	 * Width and height of an ad's slot, 300x250 when the ad sets no size.
	 *
	 * @param array<string, mixed> $ad Ad.
	 * @return array{0: int, 1: int}
	 */
	public static function slot_dimensions( array $ad ): array {
		return self::dimensions( (string) ( $ad['size'] ?? '' ) ) ?? array( 300, 250 );
	}

	/**
	 * Sanitize settings from the admin app or the editor panel.
	 *
	 * @param array<string, mixed> $input Raw settings.
	 * @param array<string, mixed> $base  Current settings to merge into.
	 * @return array<string, mixed>
	 */
	public static function sanitize( array $input, array $base = array() ): array {
		$data = array_merge( self::defaults(), $base );

		foreach ( self::defaults() as $key => $default ) {
			if ( ! array_key_exists( $key, $input ) ) {
				continue;
			}

			$value = $input[ $key ];

			switch ( $key ) {
				case 'type':
					if ( $value === 'php' ) {
						// A stored PHP ad keeps its type while the add-on that runs it is off. Turning another ad into
						// one would run code stored in it, so that takes the same permission as writing the code.
						$data[ $key ] = $data[ $key ] === 'php' || self::can_manage_php() ? 'php' : (string) $data[ $key ];
						break;
					}

					$data[ $key ] = array_key_exists( (string) $value, self::types() ) ? (string) $value : 'image';
					break;
				case 'size':
					$data[ $key ] = self::dimensions( (string) $value ) ? (string) $value : '';
					break;
				case 'url':
				case 'image_url':
					$data[ $key ] = esc_url_raw( (string) $value );
					break;
				case 'php':
					// PHP runs on the server, so nobody may change it unless the add-on that runs it says so.
					$data[ $key ] = self::can_manage_php() ? (string) $value : (string) $data[ $key ];
					break;
				case 'html':
				case 'js':
					// Ad code is trusted admin input (scripts included), like a Custom HTML block.
					$data[ $key ] = current_user_can( 'unfiltered_html' ) ? (string) $value : (string) $data[ $key ];
					break;
				case 'css':
					$data[ $key ] = self::strip_closing_tag( wp_strip_all_tags( (string) $value ), 'style' );
					break;
				case 'gam_keys':
					$data[ $key ] = self::key_lines( (string) $value );
					break;
				case 'country_mode':
				case 'city_mode':
				case 'region_mode':
				case 'language_mode':
				case 'user_agent_mode':
					$data[ $key ] = $value === 'exclude' ? 'exclude' : 'include';
					break;
				case 'visitor':
					$data[ $key ] = in_array( (string) $value, array( 'new', 'returning' ), true ) ? (string) $value : '';
					break;
				case 'languages':
					// Regional codes keep their hyphen: en-CA, pt_BR.
					$data[ $key ] = strtolower( (string) preg_replace( '/[^a-z,-]/i', '', str_replace( '_', '-', (string) $value ) ) );
					break;
				case 'radius_lat':
				case 'radius_lng':
					$data[ $key ] = preg_match( '/^-?\d{1,3}(\.\d+)?$/', trim( (string) $value ) ) ? trim( (string) $value ) : '';
					break;
				case 'body':
				case 'notes':
					$data[ $key ] = sanitize_textarea_field( (string) $value );
					break;
				case 'network':
					$data[ $key ] = array_key_exists( (string) $value, Networks::definitions() ) ? (string) $value : '';
					break;
				case 'unit':
					$data[ $key ] = self::sanitize_unit( is_array( $value ) ? $value : array() );
					break;
				case 'countries':
					$data[ $key ] = strtoupper( preg_replace( '/[^A-Za-z,]/', '', (string) $value ) );
					break;
				case 'start':
				case 'end':
					$data[ $key ] = preg_match( '/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2})?$/', (string) $value ) ? (string) $value : '';
					break;
				default:
					if ( is_int( $default ) ) {
						$data[ $key ] = absint( $value );
					} elseif ( $default === '0' || $default === '1' ) {
						$data[ $key ] = in_array( (string) $value, array( '1', 'true' ), true ) ? '1' : '0';
					} else {
						$data[ $key ] = sanitize_text_field( (string) $value );
					}
			}
		}

		if ( $data['type'] === 'image' && $data['image_id'] ) {
			$src = wp_get_attachment_image_src( (int) $data['image_id'], 'full' );

			if ( $src ) {
				$data['image_url'] = (string) $src[0];

				if ( $data['size'] === '' && $src[1] && $src[2] ) {
					$data['size'] = $src[1] . 'x' . $src[2];
				}
			}
		}

		return $data;
	}

	/**
	 * Remove every "</tag" so ad CSS or JS cannot close the element it is printed in.
	 *
	 * One pass is not enough: "</</stylestyle" collapses back to "</style" after a single replace.
	 *
	 * @param string $value Raw CSS or JS.
	 * @param string $tag   Element name, such as style or script.
	 */
	public static function strip_closing_tag( string $value, string $tag ): string {
		do {
			$before = $value;
			$value  = str_ireplace( '</' . $tag, '', $value );
		} while ( $value !== $before );

		return $value;
	}

	/**
	 * Remember which post a direct write of META is for (see sanitize_meta()).
	 *
	 * @param int $post_id Post ID.
	 */
	public static function note_write( int $post_id ): void {
		self::$writing = $post_id;
	}

	/**
	 * Sanitize callback of the REST-exposed META.
	 *
	 * Writes through core (REST, update_post_meta) skip sanitize(), so the same gates run here: PHP only for
	 * users who may manage PHP ads, HTML and JS only with unfiltered_html. A field the user may not change keeps
	 * its stored value; when the post is unknown it falls back to the empty default. Takes and returns the JSON string.
	 *
	 * @param mixed $value Raw meta value, JSON or array.
	 */
	public static function sanitize_meta( $value ): string {
		if ( self::$trusted ) {
			return is_string( $value ) ? $value : (string) wp_json_encode( $value );
		}

		$id            = self::$writing;
		self::$writing = 0;
		$base          = array();

		if ( $id > 0 ) {
			$stored = get_post_meta( $id, self::META, true );
			$stored = is_string( $stored ) ? json_decode( $stored, true ) : $stored;
			$base   = is_array( $stored ) ? $stored : array();
		}

		$input = is_string( $value ) ? json_decode( $value, true ) : $value;

		if ( ! is_array( $input ) ) {
			return $base ? (string) wp_json_encode( array_intersect_key( $base, self::defaults() ) ) : '';
		}

		return (string) wp_json_encode( array_intersect_key( self::sanitize( $input, $base ), self::defaults() ) );
	}

	/**
	 * Network unit fields: plain strings only, validated per network when rendered.
	 *
	 * @param array<string, mixed> $unit Raw unit fields.
	 * @return array<string, string>
	 */
	private static function sanitize_unit( array $unit ): array {
		$clean = array();

		foreach ( $unit as $key => $value ) {
			$clean[ sanitize_key( (string) $key ) ] = sanitize_text_field( (string) $value );
		}

		return $clean;
	}

	/**
	 * Targeting key=value lines for Google Ad Manager.
	 *
	 * @param string $value Raw lines.
	 */
	private static function key_lines( string $value ): string {
		$lines = array();

		foreach ( preg_split( '/\r\n|\r|\n/', $value ) ?: array() as $line ) {
			$parts = explode( '=', trim( $line ), 2 );

			if ( count( $parts ) === 2 && preg_match( '/^[A-Za-z0-9_]{1,40}$/', $parts[0] ) ) {
				$lines[] = $parts[0] . '=' . sanitize_text_field( $parts[1] );
			}
		}

		return implode( "\n", array_slice( $lines, 0, 20 ) );
	}

	/**
	 * Save settings meta.
	 *
	 * @param int                  $id   Post ID.
	 * @param array<string, mixed> $data Sanitized settings.
	 */
	public static function save( int $id, array $data ): void {
		$store = array_intersect_key( $data, self::defaults() );

		self::$trusted = true;

		try {
			update_post_meta( $id, self::META, wp_slash( (string) wp_json_encode( $store ) ) );
		} finally {
			self::$trusted = false;
		}

		unset( self::$cache[ $id ] );
	}

	/**
	 * Shape for the admin app.
	 *
	 * @param array<string, mixed> $ad Ad.
	 * @return array<string, mixed>
	 */
	public static function to_app( array $ad ): array {
		$ad['edit_url'] = (string) get_edit_post_link( (int) $ad['id'], 'raw' );
		$ad['thumb']    = '';

		if ( $ad['type'] === 'image' && $ad['image_id'] ) {
			$src         = wp_get_attachment_image_src( (int) $ad['image_id'], 'medium' );
			$ad['thumb'] = $src ? (string) $src[0] : (string) $ad['image_url'];
		} elseif ( $ad['type'] === 'image' ) {
			$ad['thumb'] = (string) $ad['image_url'];
		}

		unset( $ad['content'] );
		$ad['id'] = absint( $ad['id'] );
		// An empty PHP array would reach the app as a JSON list and lose named unit fields.
		$ad['unit'] = (object) $ad['unit'];

		return $ad;
	}

	/**
	 * Forget cached ads after a save that did not go through save().
	 */
	public static function flush(): void {
		self::$cache = array();
	}
}
