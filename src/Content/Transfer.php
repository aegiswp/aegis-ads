<?php
/**
 * Import, export, and sample ads.
 *
 * A package is one JSON document (format "aegis-ads", version 1): advertisers, campaigns,
 * ads, placements, and groups. Importing the same package again updates items that share
 * a key. Network connections are not part of the package.
 *
 * @package Aegis\Ads\Content
 */

declare( strict_types=1 );

namespace Aegis\Ads\Content;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Aegis\Ads\Ads\GroupStore;
use Aegis\Ads\Ads\Ad;
use Aegis\Ads\Ads\Advertisers;
use Aegis\Ads\Ads\PostType;
use Aegis\Ads\Insights\Stats;
use Aegis\Ads\Placements\Placements;
use Aegis\Ads\Plugin;
use Aegis\Ads\Sales\Bookings;
use WP_Error;
use function hash;
use function hash_equals;
use function hash_hmac;
use function wp_salt;
use function __;
use function absint;
use function base64_decode; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Images are embedded in backup files as base64.
use function base64_encode; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Images are embedded in backup files as base64.
use function current_time;
use function current_user_can;
use function delete_metadata;
use function delete_option;
use function file_get_contents;
use function get_attached_file;
use function get_post_meta;
use function get_posts;
use function get_terms;
use function getimagesizefromstring;
use function is_array;
use function is_wp_error;
use function sanitize_file_name;
use function sanitize_key;
use function sanitize_text_field;
use function update_option;
use function update_post_meta;
use function update_term_meta;
use function wp_attachment_is_image;
use function wp_check_filetype;
use function wp_delete_post;
use function wp_delete_term;
use function wp_generate_attachment_metadata;
use function wp_insert_attachment;
use function wp_insert_post;
use function wp_kses_post;
use function wp_slash;
use function wp_trash_post;
use function wp_update_attachment_metadata;
use function wp_update_post;
use function wp_upload_bits;


/**
 * Moves ads between sites, and imports the sample set shipped in sample/aegis-ads.json.
 */
final class Transfer {

	public const FORMAT = 'aegis-ads';

	public const VERSION = 1;

	/**
	 * Stable id so importing a package again updates the same item.
	 */
	public const KEY = '_aegis_ads_import_key';

	/**
	 * Largest image stored in a package.
	 */
	private const MAX_IMAGE = 1500000;

	/**
	 * Most pixels (width times height) an imported image may have. Checked before the
	 * image is decoded to make thumbnails, so a tiny file cannot expand into gigabytes.
	 */
	private const MAX_PIXELS = 16000000;

	/**
	 * Largest package, as JSON, that import() accepts. The admin app stops files over 8 MB;
	 * this is the server-side limit for requests that do not come from the app.
	 */
	private const MAX_PACKAGE = 16000000;

	/**
	 * Most images one package may carry.
	 */
	private const MAX_IMAGES = 100;

	/**
	 * Option that maps a hash of each imported image to the attachment made from it.
	 */
	private const IMAGES_OPTION = 'aegis_ads_import_images';

	/**
	 * Package of everything that can move between sites.
	 *
	 * @return array<string, mixed>
	 */
	public static function export(): array {
		$advertisers = array();
		$images      = array();

		foreach ( Advertisers::advertisers() as $advertiser ) {
			$key           = self::term_key( (int) $advertiser['id'], 'advertiser-' . $advertiser['id'] );
			$advertisers[] = array(
				'key'     => $key,
				'name'    => $advertiser['name'],
				'url'     => $advertiser['url'],
				'email'   => $advertiser['email'],
				'notes'   => $advertiser['notes'],
				'logo_id' => (int) $advertiser['logo_id'],
				'image'   => self::pack_image( (int) $advertiser['logo_id'], 'logo-' . $key, $images ),
			);
		}

		$campaigns = array();

		foreach ( Advertisers::campaigns() as $campaign ) {
			$owner = (int) $campaign['advertiser'];

			$campaigns[] = array(
				'key'        => self::term_key( (int) $campaign['id'], 'campaign-' . $campaign['id'] ),
				'name'       => $campaign['name'],
				'advertiser' => $owner ? (string) get_term_meta( $owner, self::KEY, true ) : '',
				'start'      => $campaign['start'],
				'end'        => $campaign['end'],
				'goal_type'  => $campaign['goal_type'],
				'goal'       => (int) $campaign['goal'],
				'budget'     => $campaign['budget'],
				'notes'      => $campaign['notes'],
			);
		}

		$ads    = array();
		$ad_key = array();

		foreach ( get_posts(
			array(
				'post_type'      => PostType::POST_TYPE,
				'post_status'    => array( 'publish', 'draft', 'pending', 'future', 'private' ),
				'posts_per_page' => -1, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- A backup has to hold every ad; IDs only, admin-only.
				'orderby'        => 'date',
				'order'          => 'ASC',
				'fields'         => 'ids',
			)
		) as $post_id ) {
			$ad = Ad::get( (int) $post_id );

			if ( ! $ad ) {
				continue;
			}

			$key                    = self::post_key( (int) $post_id, 'ad-' . $post_id );
			$ad_key[ $post_id ]     = $key;
			$settings               = array_intersect_key( $ad, Ad::defaults() );
			$settings['advertiser'] = $settings['advertiser'] ? (string) get_term_meta( (int) $settings['advertiser'], self::KEY, true ) : '';
			$settings['campaign']   = $settings['campaign'] ? (string) get_term_meta( (int) $settings['campaign'], self::KEY, true ) : '';
			$image_key              = self::pack_image( (int) $settings['image_id'], $key, $images );

			$ads[] = array(
				'key'      => $key,
				'title'    => $ad['title'],
				'status'   => $ad['status'] === 'publish' ? 'publish' : 'draft',
				'content'  => (string) $ad['content'],
				'image'    => $image_key,
				'settings' => $settings,
			);
		}

		$placements = array();

		foreach ( Placements::all() as $placement ) {
			$placement['ad'] = self::export_ref( (string) $placement['ad'], $ad_key );
			$placements[]    = $placement;
		}

		$groups = array();

		foreach ( GroupStore::all() as $group ) {
			$items = array();

			foreach ( (array) ( $group['ads'] ?? array() ) as $item ) {
				$ad_id = (int) ( $item['id'] ?? 0 );

				if ( isset( $ad_key[ $ad_id ] ) ) {
					$items[] = array(
						'key'    => $ad_key[ $ad_id ],
						'weight' => (int) ( $item['weight'] ?? 1 ),
					);
				}
			}

			$group['ads'] = $items;
			unset( $group['stats'] );
			$groups[] = $group;
		}

		return array(
			'format'      => self::FORMAT,
			'version'     => self::VERSION,
			'site'        => self::site_id(),
			'advertisers' => $advertisers,
			'campaigns'   => $campaigns,
			'images'      => $images,
			'ads'         => $ads,
			'placements'  => $placements,
			'groups'      => $groups,
		);
	}

	/**
	 * Create or update everything in a package.
	 *
	 * @param array<string, mixed> $package Package.
	 * @return array<string, int>|WP_Error
	 */
	public static function import( array $package ) {
		if ( ( $package['format'] ?? '' ) !== self::FORMAT || (int) ( $package['version'] ?? 0 ) !== self::VERSION ) {
			return new WP_Error( 'aegis_ads_package', __( 'This file is not an Aegis Ads package.', 'aegis-ads' ), array( 'status' => 400 ) );
		}

		if ( strlen( (string) wp_json_encode( $package ) ) > self::MAX_PACKAGE || count( (array) ( $package['images'] ?? array() ) ) > self::MAX_IMAGES ) {
			return new WP_Error( 'aegis_ads_package', __( 'This package is too large to import.', 'aegis-ads' ), array( 'status' => 413 ) );
		}

		if ( ! empty( $package['sample'] ) && ! Plugin::can( 'groups' ) && is_array( $package['placements'] ?? null ) ) {
			foreach ( $package['placements'] as $index => $placement ) {
				if ( is_array( $placement ) && ( $placement['id'] ?? '' ) === 'below_header' && str_starts_with( (string) ( $placement['ad'] ?? '' ), 'group:' ) ) {
					$package['placements'][ $index ]['ad'] = 'ad:leaderboard';
				}
			}
		}

		$package     = self::keep_foreign_keys_apart( $package );
		$images      = array();
		$pack_images = is_array( $package['images'] ?? null ) ? $package['images'] : array();
		$image_for   = static function ( string $key ) use ( &$images, $pack_images ): array {
			$key = sanitize_key( $key );

			if ( $key === '' ) {
				return array(
					'id'  => 0,
					'url' => '',
				);
			}

			if ( ! isset( $images[ $key ] ) ) {
				$images[ $key ] = self::reuse_or_attach( is_array( $pack_images[ $key ] ?? null ) ? $pack_images[ $key ] : array() );
			}

			return $images[ $key ];
		};
		$advertisers = array();
		$counts      = array(
			'ads_created' => 0,
			'ads_updated' => 0,
			'advertisers' => 0,
			'campaigns'   => 0,
			'placements'  => 0,
			'groups'      => 0,
		);

		foreach ( is_array( $package['advertisers'] ?? null ) ? $package['advertisers'] : array() as $raw ) {
			if ( ! is_array( $raw ) ) {
				continue;
			}

			$key = sanitize_key( (string) ( $raw['key'] ?? '' ) );

			if ( $key === '' ) {
				continue;
			}

			$existing = self::find_term( PostType::ADVERTISER, $key );
			$before   = $existing ? Advertisers::get_advertiser( $existing ) : null;

			// logo_id in the file is an attachment id from the source site, so it is never used.
			$logo = self::choose_image( (int) $image_for( (string) ( $raw['image'] ?? '' ) )['id'], (int) ( $before['logo_id'] ?? 0 ), 'wp_attachment_is_image' );

			$saved = Advertisers::save_advertiser(
				array(
					'name'    => (string) ( $raw['name'] ?? '' ),
					'url'     => (string) ( $raw['url'] ?? '' ),
					'email'   => (string) ( $raw['email'] ?? '' ),
					'notes'   => (string) ( $raw['notes'] ?? '' ),
					'logo_id' => $logo,
				),
				$existing
			);

			if ( is_wp_error( $saved ) ) {
				continue;
			}

			update_term_meta( (int) $saved['id'], self::KEY, $key );
			$advertisers[ $key ] = (int) $saved['id'];
			++$counts['advertisers'];
		}

		$campaigns = array();

		foreach ( is_array( $package['campaigns'] ?? null ) ? $package['campaigns'] : array() as $raw ) {
			if ( ! is_array( $raw ) ) {
				continue;
			}

			$key = sanitize_key( (string) ( $raw['key'] ?? '' ) );

			if ( $key === '' ) {
				continue;
			}

			$owner = sanitize_key( (string) ( $raw['advertiser'] ?? '' ) );
			$saved = Advertisers::save_campaign(
				array(
					'name'       => (string) ( $raw['name'] ?? '' ),
					'advertiser' => $advertisers[ $owner ] ?? self::find_term( PostType::ADVERTISER, $owner ),
					'start'      => self::package_date( (string) ( $raw['start'] ?? '' ) ),
					'end'        => self::package_date( (string) ( $raw['end'] ?? '' ) ),
					'goal_type'  => (string) ( $raw['goal_type'] ?? 'none' ),
					'goal'       => (int) ( $raw['goal'] ?? 0 ),
					'budget'     => (string) ( $raw['budget'] ?? '' ),
					'notes'      => (string) ( $raw['notes'] ?? '' ),
				),
				self::find_term( PostType::CAMPAIGN, $key )
			);

			if ( is_wp_error( $saved ) ) {
				continue;
			}

			update_term_meta( (int) $saved['id'], self::KEY, $key );
			$campaigns[ $key ] = (int) $saved['id'];
			++$counts['campaigns'];
		}

		$ad_ids = array();

		foreach ( is_array( $package['ads'] ?? null ) ? $package['ads'] : array() as $raw ) {
			if ( ! is_array( $raw ) ) {
				continue;
			}

			$key = sanitize_key( (string) ( $raw['key'] ?? '' ) );

			if ( $key === '' ) {
				continue;
			}

			$existing               = self::find_post( $key );
			$current                = $existing ? Ad::get( $existing ) : null;
			$settings               = is_array( $raw['settings'] ?? null ) ? $raw['settings'] : array();
			$owner                  = sanitize_key( (string) ( $settings['advertiser'] ?? '' ) );
			$campaign               = sanitize_key( (string) ( $settings['campaign'] ?? '' ) );
			$settings['advertiser'] = $advertisers[ $owner ] ?? ( $owner !== '' ? self::find_term( PostType::ADVERTISER, $owner ) : 0 );
			$settings['campaign']   = $campaigns[ $campaign ] ?? ( $campaign !== '' ? self::find_term( PostType::CAMPAIGN, $campaign ) : 0 );

			// image_id in the file is an attachment id from the source site, so it is never used.
			$settings['image_id'] = self::choose_image( (int) $image_for( (string) ( $raw['image'] ?? '' ) )['id'], (int) ( $current['image_id'] ?? 0 ), 'wp_attachment_is_image' );
			$content              = self::fill_images( (string) ( $raw['content'] ?? '' ), $image_for );
			$content              = current_user_can( 'unfiltered_html' ) ? $content : wp_kses_post( $content );
			$status               = ( $raw['status'] ?? '' ) === 'publish' ? 'publish' : 'draft';
			$post                 = array(
				'post_type'    => PostType::POST_TYPE,
				'post_status'  => $status,
				'post_title'   => sanitize_text_field( (string) ( $raw['title'] ?? '' ) ) ?: __( 'Ad', 'aegis-ads' ),
				'post_content' => wp_slash( $content ),
			);

			if ( $existing ) {
				$post['ID'] = $existing;
				$result     = wp_update_post( $post, true );
				++$counts['ads_updated'];
			} else {
				$result = wp_insert_post( $post, true );
				++$counts['ads_created'];
			}

			if ( is_wp_error( $result ) || ! $result ) {
				if ( $existing ) {
					--$counts['ads_updated'];
				} else {
					--$counts['ads_created'];
				}
				continue;
			}

			$id = (int) $result;
			Ad::save( $id, Ad::sanitize( $settings, $current ?: array() ) );
			update_post_meta( $id, self::KEY, $key );
			$ad_ids[ $key ] = $id;
		}

		Ad::flush();

		$counts['placements'] = self::import_placements(
			is_array( $package['placements'] ?? null ) ? $package['placements'] : array(),
			$ad_ids,
			( $package['placement_mode'] ?? '' ) === 'assign'
		);
		$counts['groups']     = self::import_groups( is_array( $package['groups'] ?? null ) ? $package['groups'] : array(), $ad_ids );

		return $counts;
	}

	/**
	 * Import the sample package stored at sample/aegis-ads.json.
	 *
	 * @return array<string, int>|WP_Error
	 */
	public static function sample() {
		$path = self::sample_path();
		$raw  = is_readable( $path ) ? file_get_contents( $path ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads sample/aegis-ads.json from this plugin.
		$data = is_string( $raw ) ? json_decode( $raw, true ) : null;

		if ( ! is_array( $data ) ) {
			return new WP_Error( 'aegis_ads_sample', __( 'The sample file in the plugin could not be read.', 'aegis-ads' ), array( 'status' => 500 ) );
		}

		return self::import( $data );
	}

	/**
	 * Path to the sample package shipped with the plugin.
	 */
	public static function sample_path(): string {
		return dirname( __DIR__, 2 ) . '/sample/aegis-ads.json';
	}

	/**
	 * Fill {{today}} and {{today+N}} (N days, up to four digits) from the sample package.
	 *
	 * @param string $value Date or placeholder from the package.
	 */
	private static function package_date( string $value ): string {
		return self::expand_date( $value, current_time( 'Y-m-d' ) );
	}

	/**
	 * Expand a date placeholder against one "today", so every placeholder in a package
	 * counts from the same site-time day. Anything else is returned as it came.
	 *
	 * @param string $value Date or placeholder from the package.
	 * @param string $today Y-m-d in site time.
	 */
	public static function expand_date( string $value, string $today ): string {
		if ( ! preg_match( '/^\{\{today(?:\+(\d{1,4}))?\}\}$/', $value, $match ) ) {
			return $value;
		}

		$days = (int) ( $match[1] ?? 0 );
		$date = date_create_immutable( $today . ' 00:00:00', new \DateTimeZone( 'UTC' ) );

		return $date ? $date->modify( '+' . $days . ' days' )->format( 'Y-m-d' ) : $today;
	}

	/**
	 * The attachment for an imported image: the one made from the package's own picture,
	 * else the one the item already has. Attachment ids written in the file belong to the
	 * site that exported it and are never offered here.
	 *
	 * @param int      $packed   Attachment made from the picture packed in the file, or 0.
	 * @param int      $current  Attachment the existing item already uses, or 0.
	 * @param callable $is_image Takes an attachment id, returns whether it is an image.
	 */
	public static function choose_image( int $packed, int $current, callable $is_image ): int {
		if ( $packed > 0 && $is_image( $packed ) ) {
			return $packed;
		}

		return $current > 0 && $is_image( $current ) ? $current : 0;
	}

	/**
	 * MIME type of image bytes that may be stored, or '' to refuse them.
	 *
	 * PNG, JPEG, GIF, and WebP only (never SVG), up to MAX_IMAGE bytes and MAX_PIXELS pixels.
	 * The dimensions are read from the header, before anything decodes the image.
	 *
	 * @param string $data Raw image bytes.
	 */
	public static function checked_image_mime( string $data ): string {
		if ( $data === '' || strlen( $data ) > self::MAX_IMAGE ) {
			return '';
		}

		$info = getimagesizefromstring( $data );

		if ( ! is_array( $info ) || ! in_array( (string) ( $info['mime'] ?? '' ), array( 'image/png', 'image/jpeg', 'image/gif', 'image/webp' ), true ) ) {
			return '';
		}

		if ( (int) $info[0] < 1 || (int) $info[1] < 1 || (int) $info[0] * (int) $info[1] > self::MAX_PIXELS ) {
			return '';
		}

		return (string) $info['mime'];
	}

	/**
	 * Remove ads, advertisers, campaigns, groups, and Insights numbers.
	 *
	 * Settings, network connections, ads.txt, and the media kit page stay.
	 * Placements return to the disabled starters from a fresh install.
	 * Advertisers and campaigns are terms, so they are always deleted.
	 *
	 * @param bool $permanent Delete ads instead of moving them to the Trash.
	 * @return array{ads: int, advertisers: int, campaigns: int}
	 */
	public static function reset( bool $permanent ): array {
		$ads = 0;

		$posts = get_posts(
			array(
				'post_type'      => PostType::POST_TYPE,
				'post_status'    => $permanent ? array( 'publish', 'draft', 'pending', 'private', 'future', 'trash' ) : array( 'publish', 'draft', 'pending', 'private', 'future' ),
				'posts_per_page' => -1,
				'fields'         => 'ids',
			)
		);

		foreach ( $posts as $post_id ) {
			$done = $permanent ? wp_delete_post( (int) $post_id, true ) : wp_trash_post( (int) $post_id );
			$ads += $done ? 1 : 0;
		}

		$advertisers = self::delete_terms( PostType::ADVERTISER );
		$campaigns   = self::delete_terms( PostType::CAMPAIGN );

		delete_option( GroupStore::OPTION );
		delete_option( self::IMAGES_OPTION );
		// Sold flights point at ads this reset removes. The packages for sale stay.
		delete_option( Bookings::OPTION );
		delete_metadata( 'post', 0, PostType::SPONSOR_META, '', true );
		Placements::restore_defaults();
		Stats::clear();
		Ad::flush();

		return array(
			'ads'         => $ads,
			'advertisers' => $advertisers,
			'campaigns'   => $campaigns,
		);
	}

	/**
	 * Delete every term in a taxonomy.
	 *
	 * @param string $taxonomy Taxonomy.
	 */
	private static function delete_terms( string $taxonomy ): int {
		$terms = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
				'fields'     => 'ids',
			)
		);
		$count = 0;

		foreach ( is_array( $terms ) ? $terms : array() as $term_id ) {
			if ( wp_delete_term( (int) $term_id, $taxonomy ) === true ) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * Attachment already made from this exact picture, or a new one.
	 *
	 * The picture is matched by a hash of its bytes, not by the key in the package: keys such as
	 * `logo` repeat across unrelated packages, and an updated picture under the same key has to
	 * replace the old one.
	 *
	 * @param array<string, mixed> $image filename, mime, base64 data.
	 * @return array{id: int, url: string}
	 */
	private static function reuse_or_attach( array $image ): array {
		$data = (string) ( $image['data'] ?? '' );
		$hash = $data !== '' ? sha1( $data ) : '';
		$map  = get_option( self::IMAGES_OPTION, array() );
		$id   = $hash !== '' && is_array( $map ) ? absint( $map[ $hash ] ?? 0 ) : 0;

		if ( $hash !== '' && ! wp_attachment_is_image( $id ) ) {
			$id = self::attach( $image );

			if ( $id ) {
				self::remember_image( $hash, $id );
			}
		}

		return array(
			'id'  => $id,
			'url' => $id ? (string) wp_get_attachment_url( $id ) : '',
		);
	}

	/**
	 * Note which library image holds a file, so importing that file again reuses it.
	 *
	 * @param string $hash Hash of the encoded file.
	 * @param int    $id   Attachment.
	 */
	private static function remember_image( string $hash, int $id ): void {
		$map = get_option( self::IMAGES_OPTION, array() );
		$map = is_array( $map ) ? $map : array();

		if ( isset( $map[ $hash ] ) && wp_attachment_is_image( absint( $map[ $hash ] ) ) ) {
			return;
		}

		$map[ $hash ] = $id;
		update_option( self::IMAGES_OPTION, $map, false );
	}

	/**
	 * Store one image in the media library.
	 *
	 * @param array<string, mixed> $image filename, mime, base64 data.
	 */
	private static function attach( array $image ): int {
		$data = base64_decode( (string) ( $image['data'] ?? '' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Image bytes from a backup file; size, type and pixel count are checked below.
		$mime = is_string( $data ) ? self::checked_image_mime( $data ) : '';

		if ( $mime === '' ) {
			return 0;
		}

		$name = sanitize_file_name( (string) ( $image['filename'] ?? 'ad.png' ) );
		$name = $name !== '' ? $name : 'ad.png';
		$file = wp_check_filetype( $name );

		if ( ( $file['type'] ?? '' ) !== $mime ) {
			$ext  = array(
				'image/png'  => 'png',
				'image/jpeg' => 'jpg',
				'image/gif'  => 'gif',
				'image/webp' => 'webp',
			);
			$name = 'ad.' . $ext[ $mime ];
		}

		$upload = wp_upload_bits( $name, null, $data );

		if ( ! empty( $upload['error'] ) ) {
			return 0;
		}

		$id = wp_insert_attachment(
			array(
				'post_mime_type' => $mime,
				'post_title'     => sanitize_text_field( pathinfo( $name, PATHINFO_FILENAME ) ),
				'post_status'    => 'inherit',
			),
			$upload['file']
		);

		if ( is_wp_error( $id ) || ! $id ) {
			return 0;
		}

		require_once ABSPATH . 'wp-admin/includes/image.php';
		wp_update_attachment_metadata( (int) $id, wp_generate_attachment_metadata( (int) $id, $upload['file'] ) );

		return (int) $id;
	}

	/**
	 * Add an image to the package when the file is small enough.
	 *
	 * @param int                  $attachment_id Attachment.
	 * @param string               $key           Image key.
	 * @param array<string, mixed> $images        Package images, by reference.
	 */
	private static function pack_image( int $attachment_id, string $key, array &$images ): string {
		if ( ! wp_attachment_is_image( $attachment_id ) ) {
			return '';
		}

		$path = (string) get_attached_file( $attachment_id );

		if ( $path === '' || ! is_readable( $path ) || filesize( $path ) > self::MAX_IMAGE ) {
			return '';
		}

		$bytes = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads a local image already checked for size and readability.

		if ( ! is_string( $bytes ) || $bytes === '' ) {
			return '';
		}

		$type = wp_check_filetype( $path );
		$data = base64_encode( $bytes ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Image bytes for the backup file.

		$images[ $key ] = array(
			'filename' => basename( $path ),
			'mime'     => (string) ( $type['type'] ?? 'image/png' ),
			'data'     => $data,
		);

		// Restoring this backup here must find the original, not upload a copy of it.
		self::remember_image( sha1( $data ), $attachment_id );

		return $key;
	}

	/**
	 * Replace {{image:key}} tokens with uploaded URLs.
	 *
	 * @param string   $content Content.
	 * @param callable $image  Resolves an image key to id and url.
	 */
	private static function fill_images( string $content, callable $image ): string {
		return (string) preg_replace_callback(
			'/\{\{image:([a-z0-9_-]+)\}\}/',
			static function ( array $matches ) use ( $image ): string {
				$stored = $image( $matches[1] );

				return esc_url( (string) ( $stored['url'] ?? '' ) );
			},
			$content
		);
	}

	/**
	 * Update listed placements and leave the others alone.
	 *
	 * @param array<int, mixed>  $incoming Incoming placements.
	 * @param array<string, int> $ad_ids  Ad keys to post IDs.
	 * @param bool               $assign  Only change the ad and the on/off switch of placements that already exist.
	 */
	private static function import_placements( array $incoming, array $ad_ids, bool $assign ): int {
		$by_id = array();

		foreach ( Placements::all() as $placement ) {
			$by_id[ $placement['id'] ] = $placement;
		}

		$count = 0;

		foreach ( $incoming as $raw ) {
			if ( ! is_array( $raw ) ) {
				continue;
			}

			$id = sanitize_key( (string) ( $raw['id'] ?? '' ) );

			if ( $id === '' ) {
				continue;
			}

			$raw['ad'] = self::import_ref( (string) ( $raw['ad'] ?? '' ), $ad_ids );

			if ( $raw['ad'] === '' ) {
				$raw['enabled'] = '0';
			}

			if ( $assign && isset( $by_id[ $id ] ) ) {
				$by_id[ $id ]['ad']      = $raw['ad'];
				$by_id[ $id ]['enabled'] = $raw['enabled'];
			} else {
				$by_id[ $id ] = array_merge( $by_id[ $id ] ?? array(), $raw );
			}

			++$count;
		}

		Placements::save( array_values( $by_id ) );

		return $count;
	}

	/**
	 * Update listed groups and leave the others alone.
	 *
	 * @param array<int, mixed>  $incoming Incoming groups.
	 * @param array<string, int> $ad_ids   Ad keys to post IDs.
	 */
	private static function import_groups( array $incoming, array $ad_ids ): int {
		$by_id = array();

		foreach ( GroupStore::all() as $group ) {
			$by_id[ (string) $group['id'] ] = $group;
		}

		$count = 0;

		foreach ( $incoming as $raw ) {
			if ( ! is_array( $raw ) ) {
				continue;
			}

			$id = sanitize_key( (string) ( $raw['id'] ?? '' ) );

			if ( $id === '' ) {
				continue;
			}

			$ads = array();

			foreach ( (array) ( $raw['ads'] ?? array() ) as $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}

				$key = sanitize_key( (string) ( $item['key'] ?? '' ) );

				if ( isset( $ad_ids[ $key ] ) ) {
					$ads[] = array(
						'id'     => $ad_ids[ $key ],
						'weight' => max( 1, min( 100, absint( $item['weight'] ?? 1 ) ) ),
					);
				}
			}

			$previous = $by_id[ $id ] ?? null;
			$mode     = in_array( $raw['mode'] ?? '', array( 'weighted', 'ordered', 'ab' ), true ) ? (string) $raw['mode'] : 'weighted';
			$winner   = absint( $raw['winner'] ?? 0 );

			$by_id[ $id ] = array(
				'id'              => $id,
				'name'            => sanitize_text_field( (string) ( $raw['name'] ?? '' ) ),
				'mode'            => $mode,
				'ads'             => $ads,
				'min_impressions' => max( 100, absint( $raw['min_impressions'] ?? 1000 ) ),
				'winner'          => $mode === 'ab' && in_array( $winner, array_column( $ads, 'id' ), true ) ? $winner : 0,
				'started'         => (string) ( $previous['started'] ?? '' ) !== '' ? (string) $previous['started'] : current_time( 'Y-m-d' ),
			);
			++$count;
		}

		if ( $count ) {
			update_option( GroupStore::OPTION, array_values( $by_id ), true );
		}

		return $count;
	}

	/**
	 * Turn ad:123 into ad:{key} for a package. Group ids are already stable.
	 *
	 * @param string             $ref    Stored reference.
	 * @param array<int, string> $ad_key Post ID to key.
	 */
	private static function export_ref( string $ref, array $ad_key ): string {
		if ( preg_match( '/^ad:(\d+)$/', $ref, $match ) ) {
			$id = (int) $match[1];

			return isset( $ad_key[ $id ] ) ? 'ad:' . $ad_key[ $id ] : '';
		}

		return $ref;
	}

	/**
	 * Turn ad:{key} back into ad:{post id}.
	 *
	 * @param string             $ref    Package reference.
	 * @param array<string, int> $ad_ids Keys to post IDs.
	 */
	private static function import_ref( string $ref, array $ad_ids ): string {
		if ( preg_match( '/^ad:([a-z0-9_-]+)$/', $ref, $match ) ) {
			$key = sanitize_key( $match[1] );

			if ( isset( $ad_ids[ $key ] ) ) {
				return 'ad:' . $ad_ids[ $key ];
			}

			$existing = self::find_post( $key );

			return $existing ? 'ad:' . $existing : '';
		}

		if ( preg_match( '/^group:[a-z0-9_]+$/', $ref ) ) {
			return $ref;
		}

		return preg_match( '/^ad:\d+$/', $ref ) ? $ref : '';
	}

	/**
	 * A short id for this site, kept in exports so an import can tell its own backup from another site's file.
	 * It comes from the site's salt, so it is stable and says nothing about the site.
	 */
	public static function site_id(): string {
		return substr( hash_hmac( 'sha256', 'aegis-ads-site', wp_salt( 'auth' ) ), 0, 12 );
	}

	/**
	 * Keys in a file from another site are local ids such as `ad-12`, and would overwrite this site's own
	 * `ad-12`. Give them a prefix from the file's site, so such a file adds new items and importing it again
	 * updates those items. A backup from this site, and the sample file shipped with the plugin, keep their keys.
	 *
	 * @param array<string, mixed> $package Package.
	 * @return array<string, mixed>
	 */
	public static function keep_foreign_keys_apart( array $package ): array {
		$site = (string) ( $package['site'] ?? '' );

		if ( ! empty( $package['sample'] ) || ( $site !== '' && hash_equals( self::site_id(), $site ) ) ) {
			return $package;
		}

		$prefix = 'x' . substr( hash( 'sha256', $site ), 0, 8 ) . '-';
		$add    = static fn ( $key ): string => sanitize_key( (string) $key ) === '' ? '' : sanitize_key( $prefix . sanitize_key( (string) $key ) );

		foreach ( array( 'advertisers', 'campaigns', 'ads' ) as $list ) {
			foreach ( is_array( $package[ $list ] ?? null ) ? $package[ $list ] : array() as $i => $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}

				$package[ $list ][ $i ]['key'] = $add( $row['key'] ?? '' );

				if ( $list === 'campaigns' ) {
					$package[ $list ][ $i ]['advertiser'] = $add( $row['advertiser'] ?? '' );
				}

				if ( $list === 'ads' && is_array( $row['settings'] ?? null ) ) {
					$package[ $list ][ $i ]['settings']['advertiser'] = $add( $row['settings']['advertiser'] ?? '' );
					$package[ $list ][ $i ]['settings']['campaign']   = $add( $row['settings']['campaign'] ?? '' );
				}
			}
		}

		foreach ( is_array( $package['placements'] ?? null ) ? $package['placements'] : array() as $i => $row ) {
			if ( is_array( $row ) && str_starts_with( (string) ( $row['ad'] ?? '' ), 'ad:' ) ) {
				$package['placements'][ $i ]['ad'] = 'ad:' . $add( substr( (string) $row['ad'], 3 ) );
			}
		}

		foreach ( is_array( $package['groups'] ?? null ) ? $package['groups'] : array() as $i => $group ) {
			foreach ( is_array( $group['ads'] ?? null ) ? $group['ads'] : array() as $j => $item ) {
				if ( is_array( $item ) ) {
					$package['groups'][ $i ]['ads'][ $j ]['key'] = $add( $item['key'] ?? '' );
				}
			}
		}

		return $package;
	}

	/**
	 * Read or assign an ad's import key.
	 *
	 * @param int    $id       Post ID.
	 * @param string $fallback Key to store when the ad has none.
	 */
	private static function post_key( int $id, string $fallback ): string {
		$key = sanitize_key( (string) get_post_meta( $id, self::KEY, true ) );

		if ( $key === '' ) {
			$key = sanitize_key( $fallback );
			update_post_meta( $id, self::KEY, $key );
		}

		return $key;
	}

	/**
	 * Read or assign a term's import key.
	 *
	 * @param int    $id       Term ID.
	 * @param string $fallback Key to store when the term has none.
	 */
	private static function term_key( int $id, string $fallback ): string {
		$key = sanitize_key( (string) get_term_meta( $id, self::KEY, true ) );

		if ( $key === '' ) {
			$key = sanitize_key( $fallback );
			update_term_meta( $id, self::KEY, $key );
		}

		return $key;
	}

	/**
	 * Post already imported under this key.
	 *
	 * @param string $key Import key.
	 */
	private static function find_post( string $key ): int {
		if ( $key === '' ) {
			return 0;
		}

		// phpcs:disable WordPress.DB.SlowDBQuery -- Import only: finds the one item already imported under this key.
		$ids = get_posts(
			array(
				'post_type'      => PostType::POST_TYPE,
				'post_status'    => array( 'publish', 'draft', 'pending', 'future', 'private' ),
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_key'       => self::KEY,
				'meta_value'     => $key,
			)
		);
		// phpcs:enable WordPress.DB.SlowDBQuery

		return (int) ( $ids[0] ?? 0 );
	}

	/**
	 * Term already imported under this key.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @param string $key      Import key.
	 */
	private static function find_term( string $taxonomy, string $key ): int {
		if ( $key === '' ) {
			return 0;
		}

		// phpcs:disable WordPress.DB.SlowDBQuery -- Import only: finds the one term already imported under this key.
		$terms = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
				'number'     => 1,
				'meta_key'   => self::KEY,
				'meta_value' => $key,
			)
		);
		// phpcs:enable WordPress.DB.SlowDBQuery

		if ( is_wp_error( $terms ) || ! $terms ) {
			return 0;
		}

		return (int) $terms[0]->term_id;
	}
}
