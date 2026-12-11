<?php
/**
 * Import from WP AdCenter, which has no export of its own: it reads a WordPress export file (Tools, Export).
 *
 * @package Aegis\Ads
 */

declare(strict_types=1);

namespace Aegis\Ads\Content;

use DOMDocument;
use DOMElement;
use WP_Error;

use function __;
use function absint;
use function array_values;
use function libxml_clear_errors;
use function libxml_use_internal_errors;
use function preg_match;
use function sanitize_key;
use function sprintf;
use function str_contains;
use function stripos;
use function strlen;
use function trim;
use function wp_date;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHP's DOM classes use camelCase properties.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WP AdCenter ads and ad groups to Aegis Ads. AdCenter places ads by shortcode, widget and block, so there are no placements to bring.
 */
final class WpAdCenter {

	/**
	 * Largest file read.
	 */
	private const MAX_BYTES = 8388608;

	/**
	 * Whether this text looks like a WordPress export holding AdCenter ads.
	 *
	 * @param string $text File contents.
	 */
	public static function looks_like( string $text ): bool {
		return str_contains( $text, '<rss' ) && str_contains( $text, 'wpadcenter-ads' );
	}

	/**
	 * Convert an export file to a package, with a list of what could not be brought over.
	 *
	 * @param string $xml File contents.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function convert( string $xml ) {
		$bad = new WP_Error( 'aegis_ads_wpadcenter', __( 'This is not a WordPress export with WP AdCenter ads in it.', 'aegis-ads' ), array( 'status' => 400 ) );

		if ( strlen( $xml ) > self::MAX_BYTES || ! self::looks_like( $xml ) || stripos( $xml, '<!DOCTYPE' ) !== false || stripos( $xml, '<!ENTITY' ) !== false ) {
			return $bad;
		}

		$previous = libxml_use_internal_errors( true );
		$dom      = new DOMDocument();
		$loaded   = $dom->loadXML( trim( $xml ), LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		if ( ! $loaded ) {
			return $bad;
		}

		$items  = array();
		$images = array();

		foreach ( $dom->getElementsByTagName( 'item' ) as $node ) {
			$item = self::item( $node );

			if ( 'attachment' === $item['post_type'] ) {
				$images[ $item['post_id'] ] = $item['attachment_url'];
			} elseif ( 'wpadcenter-ads' === $item['post_type'] && 'trash' !== $item['status'] ) {
				$items[] = $item;
			}
		}

		return self::map( $items, $images );
	}

	/**
	 * One export item as an array.
	 *
	 * @param DOMElement $node Item element.
	 * @return array<string, mixed>
	 */
	private static function item( DOMElement $node ): array {
		$out = array(
			'title'          => '',
			'post_type'      => '',
			'post_id'        => 0,
			'status'         => '',
			'attachment_url' => '',
			'meta'           => array(),
			'groups'         => array(),
		);

		foreach ( $node->childNodes as $child ) {
			if ( ! $child instanceof DOMElement ) {
				continue;
			}

			$name = $child->localName;

			if ( 'postmeta' === $name ) {
				$key   = '';
				$value = '';

				foreach ( $child->childNodes as $part ) {
					if ( $part instanceof DOMElement && 'meta_key' === $part->localName ) {
						$key = $part->textContent;
					} elseif ( $part instanceof DOMElement && 'meta_value' === $part->localName ) {
						$value = $part->textContent;
					}
				}

				$out['meta'][ $key ] = $value;
			} elseif ( 'category' === $name && 'wpadcenter-adgroups' === $child->getAttribute( 'domain' ) ) {
				$out['groups'][ $child->getAttribute( 'nicename' ) ] = $child->textContent;
			} elseif ( 'title' === $name || 'attachment_url' === $name || 'post_type' === $name || 'status' === $name ) {
				$out[ $name ] = trim( $child->textContent );
			} elseif ( 'post_id' === $name ) {
				$out['post_id'] = absint( $child->textContent );
			}
		}

		return $out;
	}

	/**
	 * Build the package.
	 *
	 * @param list<array<string, mixed>> $items  Ad items.
	 * @param array<int, string>         $images Attachment URLs by post ID.
	 * @return array<string, mixed>
	 */
	public static function map( array $items, array $images ): array {
		$notes  = array();
		$ads    = array();
		$groups = array();

		foreach ( $items as $item ) {
			$label = $item['title'] !== '' ? $item['title'] : '#' . $item['post_id'];
			$ad    = self::ad( $item, $label, $images, $notes );

			if ( ! $item['post_id'] || ! $ad ) {
				continue;
			}

			$ads[] = $ad;

			foreach ( $item['groups'] as $slug => $name ) {
				$id = 'ac_g_' . str_replace( '-', '_', sanitize_key( (string) $slug ) );

				if ( ! isset( $groups[ $id ] ) ) {
					$groups[ $id ] = array(
						'id'   => $id,
						'name' => (string) $name,
						'mode' => 'weighted',
						'ads'  => array(),
					);
				}

				$groups[ $id ]['ads'][] = array(
					'key'    => $ad['key'],
					'weight' => 1,
				);
			}
		}

		if ( $groups ) {
			$notes[] = __( 'Groups are brought over, but they only show ads while Aegis Pro is active.', 'aegis-ads' );
		}

		$notes[] = __( 'WP AdCenter shows ads through shortcodes, widgets and blocks, so no placements were imported. Choose where each ad shows in Placements or with the Ad Slot block.', 'aegis-ads' );

		return array(
			'format'     => Transfer::FORMAT,
			'version'    => Transfer::VERSION,
			'site'       => 'wp-adcenter',
			'ads'        => $ads,
			'placements' => array(),
			'groups'     => array_values( $groups ),
			'notes'      => $notes,
		);
	}

	/**
	 * One ad, or null when it has no match here.
	 *
	 * @param array<string, mixed> $item   Item.
	 * @param string               $label  Name for notes.
	 * @param array<int, string>   $images Attachment URLs by post ID.
	 * @param list<string>         $notes  Notes, added to.
	 * @return array<string, mixed>|null
	 */
	private static function ad( array $item, string $label, array $images, array &$notes ): ?array {
		$meta   = $item['meta'];
		$get    = static fn ( string $key ): string => (string) ( $meta[ 'wpadcenter_' . $key ] ?? '' );
		$type   = $get( 'ad_type' );
		$status = 'publish' === $item['status'] ? 'publish' : 'draft';
		$set    = array();

		if ( 'ad_code' === $type || 'text_ad' === $type || 'import_from_adsense' === $type ) {
			$key         = 'ad_code' === $type ? 'ad_code' : ( 'text_ad' === $type ? 'text_ad_code' : 'ad_google_adsense' );
			$set['type'] = 'html';
			$set['html'] = $get( $key );

			if ( trim( $set['html'] ) === '' ) {
				/* translators: %s: ad name */
				$notes[] = sprintf( __( 'Ad "%s" had no code and was not imported.', 'aegis-ads' ), $label );
				return null;
			}

			if ( 'import_from_adsense' === $type ) {
				/* translators: %s: ad name */
				$notes[] = sprintf( __( 'Ad "%s" is AdSense code, kept as HTML. Connect AdSense under Networks to manage the unit.', 'aegis-ads' ), $label );
			}
		} elseif ( 'banner_image' === $type || 'external_image_link' === $type ) {
			$set['type']      = 'image';
			$set['image_url'] = 'banner_image' === $type ? ( $images[ absint( $meta['_thumbnail_id'] ?? 0 ) ] ?? '' ) : $get( 'external_image_link' );
			$set['url']       = $get( 'link_url' );

			if ( '' === $set['image_url'] ) {
				$status = 'draft';
				/* translators: %s: ad name */
				$notes[] = sprintf( __( 'Image ad "%s" had no image address, so it is a draft. Export "All content" to include images.', 'aegis-ads' ), $label );
			} elseif ( 'banner_image' === $type ) {
				/* translators: %s: ad name */
				$notes[] = sprintf( __( 'Image ad "%s" still loads its image from your old media library. Move the image if you remove that site.', 'aegis-ads' ), $label );
			}
		} else {
			/* translators: 1: ad name, 2: WP AdCenter ad type */
			$notes[] = sprintf( __( 'Ad "%1$s" is a "%2$s" ad, which has no match here, and was not imported.', 'aegis-ads' ), $label, '' !== $type ? $type : '?' );
			return null;
		}

		if ( preg_match( '/^\d+x\d+$/', $get( 'ad_size' ) ) ) {
			$set['size'] = $get( 'ad_size' );
		}

		foreach ( array(
			'start' => 'start_date',
			'end'   => 'end_date',
		) as $to => $from ) {
			$stamp = absint( $get( $from ) );

			if ( $stamp > 0 ) {
				$set[ $to ] = (string) wp_date( 'Y-m-d\TH:i', $stamp );
			}
		}

		if ( ! empty( $meta['wpadcenter_limit_impressions_set'] ) || ! empty( $meta['wpadcenter_limit_clicks_set'] ) ) {
			/* translators: %s: ad name */
			$notes[] = sprintf( __( 'Ad "%s" had an impression or click limit. Set it again on the ad.', 'aegis-ads' ), $label );
		}

		return array(
			'key'      => 'ac-' . $item['post_id'],
			'title'    => $label,
			'status'   => $status,
			'content'  => '',
			'settings' => $set,
		);
	}
}
