<?php
/**
 * Reads an Advanced Ads export (Tools > Import / Export, an XML file) and turns it into an Aegis Ads package.
 *
 * @package Aegis\Ads
 */

declare(strict_types=1);

namespace Aegis\Ads\Content;

use DOMDocument;
use DOMElement;
use WP_Error;

use function array_merge;
use function array_keys;
use function array_map;
use function __;
use function absint;
use function array_unique;
use function array_values;
use function ctype_digit;
use function wp_date;
use function in_array;
use function is_array;
use function is_numeric;
use function is_wp_error;
use function libxml_clear_errors;
use function libxml_use_internal_errors;
use function max;
use function min;
use function preg_match;
use function sanitize_key;
use function sprintf;
use function str_contains;
use function stripos;
use function strlen;
use function strtolower;
use function substr;
use function trim;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHP's DOM classes use camelCase properties.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Advanced Ads to Aegis Ads. Ads and placements that have no match here are left out and listed in the notes.
 */
final class AdvancedAds {

	/**
	 * Largest file read.
	 */
	private const MAX_BYTES = 8388608;

	/**
	 * Whether this text looks like an Advanced Ads export.
	 *
	 * @param string $text File contents.
	 */
	public static function looks_like( string $text ): bool {
		return str_contains( substr( $text, 0, 2000 ), '<advads-export' );
	}

	/**
	 * Convert an export file to a package, with a list of what could not be brought over.
	 *
	 * @param string $xml File contents.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function convert( string $xml ) {
		$data = self::decode( $xml );

		return is_wp_error( $data ) ? $data : self::map( $data );
	}

	/**
	 * Read the XML into an array, the way the plugin wrote it.
	 *
	 * @param string $xml File contents.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function decode( string $xml ) {
		$bad = new WP_Error( 'aegis_ads_advanced_ads', __( 'This is not an Advanced Ads export file.', 'aegis-ads' ), array( 'status' => 400 ) );

		if ( trim( $xml ) === '' || strlen( $xml ) > self::MAX_BYTES || ! self::looks_like( $xml ) || stripos( $xml, '<!DOCTYPE' ) !== false || stripos( $xml, '<!ENTITY' ) !== false ) {
			return $bad;
		}

		$previous = libxml_use_internal_errors( true );
		$dom      = new DOMDocument();
		$loaded   = $dom->loadXML( $xml, LIBXML_NONET | LIBXML_NOBLANKS );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		if ( ! $loaded || ! $dom->documentElement || $dom->documentElement->nodeName !== 'advads-export' ) {
			return $bad;
		}

		$out = self::value( $dom->documentElement );

		return is_array( $out ) ? $out : $bad;
	}

	/**
	 * One element as a PHP value.
	 *
	 * @param DOMElement $node Element.
	 * @return mixed
	 */
	private static function value( DOMElement $node ) {
		$type = $node->getAttribute( 'type' );

		if ( $type === 'array' || ( $type === '' && $node->getElementsByTagName( '*' )->length > 0 ) ) {
			$out = array();

			foreach ( $node->childNodes as $child ) {
				if ( ! $child instanceof DOMElement ) {
					continue;
				}

				$key = $child->hasAttribute( 'key' ) ? $child->getAttribute( 'key' ) : $child->nodeName;
				$key = ctype_digit( $key ) ? (int) $key : $key;

				$out[ $key ] = self::value( $child );
			}

			return $out;
		}

		$text = $node->textContent;

		if ( $type === 'null' ) {
			return null;
		}

		if ( $type === 'boolean' ) {
			return (bool) (int) $text;
		}

		if ( $type === 'numeric' && is_numeric( $text ) ) {
			return 0 + $text;
		}

		return $text;
	}

	/**
	 * Build the package.
	 *
	 * @param array<string, mixed> $data Decoded export.
	 * @return array<string, mixed>
	 */
	public static function map( array $data ): array {
		$notes      = array();
		$ads        = array();
		$ad_keys    = array();
		$membership = array();
		$weights    = array();

		foreach ( self::rows( $data['ads'] ?? null ) as $row ) {
			$id    = absint( $row['ID'] ?? 0 );
			$title = (string) ( $row['post_title'] ?? '' );
			$label = $title !== '' ? $title : '#' . $id;
			$ad    = self::ad( $row, $label, $notes );

			if ( ! $id || ! $ad ) {
				continue;
			}

			$ad_keys[ $id ] = $ad['key'];
			$ads[]          = $ad;

			foreach ( self::rows( $row['groups'] ?? null ) as $group ) {
				$term = absint( $group['term_id'] ?? 0 );

				if ( $term ) {
					$membership[ $term ][] = $id;
					$weights[ $term ]      = is_array( $group['weight'] ?? null ) ? $group['weight'] : ( $weights[ $term ] ?? array() );
				}
			}
		}

		$groups = self::groups( $data, $membership, $weights, $ad_keys, $notes );

		if ( $groups ) {
			$notes[] = __( 'Groups are brought over, but they only show ads while Aegis Pro is active.', 'aegis-ads' );
		}

		$placements = array();

		foreach ( self::rows( $data['placements'] ?? null ) as $row ) {
			$placement = self::placement( $row, $ad_keys, $groups, $notes );

			if ( $placement ) {
				$placements[] = $placement;
			}
		}

		if ( ! empty( $data['options'] ) ) {
			$notes[] = __( 'Advanced Ads plugin settings are not imported.', 'aegis-ads' );
		}

		return array(
			'format'     => Transfer::FORMAT,
			'version'    => Transfer::VERSION,
			'site'       => 'advanced-ads',
			'ads'        => $ads,
			'placements' => $placements,
			'groups'     => array_values( $groups ),
			'notes'      => $notes,
		);
	}

	/**
	 * A list of arrays, whatever shape the file gave.
	 *
	 * @param mixed $value Value.
	 * @return list<array<string, mixed>>
	 */
	private static function rows( $value ): array {
		$out = array();

		foreach ( is_array( $value ) ? $value : array() as $row ) {
			if ( is_array( $row ) ) {
				$out[] = $row;
			}
		}

		return $out;
	}

	/**
	 * One ad, or null when it has no match here.
	 *
	 * @param array<string, mixed> $row   Ad row.
	 * @param string               $label Name for notes.
	 * @param list<string>         $notes Notes, added to.
	 * @return array<string, mixed>|null
	 */
	private static function ad( array $row, string $label, array &$notes ): ?array {
		$id      = absint( $row['ID'] ?? 0 );
		$meta    = is_array( $row['meta_input'] ?? null ) ? $row['meta_input'] : array();
		$options = is_array( $meta['advanced_ads_ad_options'] ?? null ) ? $meta['advanced_ads_ad_options'] : array();
		$type    = (string) ( $options['type'] ?? '' );
		$status  = (string) ( $row['post_status'] ?? '' ) === 'publish' ? 'publish' : 'draft';
		$content = (string) ( $row['post_content'] ?? '' );
		$set     = array();

		// Advanced Ads writes "no" for a switched-off option, so empty() is not enough.
		if ( $type === 'plain' && self::is_on( $options['allow_php'] ?? '' ) ) {
			/* translators: %s: ad name */
			$notes[] = sprintf( __( 'Ad "%s" runs PHP and was not imported. Add it again as a PHP ad, which needs Aegis Pro.', 'aegis-ads' ), $label );
			return null;
		}

		if ( $type === 'plain' || $type === 'content' ) {
			$set['type'] = 'html';
			$set['html'] = $content;
		} elseif ( $type === 'image' ) {
			$set['type']      = 'image';
			$set['image_url'] = (string) ( $row['attached_img_url'] ?? '' );
			$set['url']       = (string) ( $options['url'] ?? '' );

			if ( $set['image_url'] === '' ) {
				$status = 'draft';
				/* translators: %s: ad name */
				$notes[] = sprintf( __( 'Image ad "%s" had no image address, so it is a draft.', 'aegis-ads' ), $label );
			} else {
				/* translators: %s: ad name */
				$notes[] = sprintf( __( 'Image ad "%s" still loads its image from your old media library. Move the image if you remove that site.', 'aegis-ads' ), $label );
			}
		} else {
			/* translators: 1: ad name, 2: Advanced Ads ad type */
			$notes[] = sprintf( __( 'Ad "%1$s" is a "%2$s" ad, which has no match here, and was not imported.', 'aegis-ads' ), $label, $type !== '' ? $type : '?' );
			return null;
		}

		$width  = absint( $options['width'] ?? 0 );
		$height = absint( $options['height'] ?? 0 );

		if ( $width && $height ) {
			$set['size'] = $width . 'x' . $height;
		}

		$expiry = absint( $options['expiry_date'] ?? 0 );

		if ( $expiry > 0 ) {
			$set['end'] = (string) wp_date( 'Y-m-d\TH:i', $expiry );
		}

		if ( ! empty( $options['description'] ) ) {
			$set['notes'] = (string) $options['description'];
		}

		if ( ! empty( $options['conditions'] ) || ! empty( $options['visitors'] ) || self::is_on( $options['weekdays']['enabled'] ?? '' ) ) {
			/* translators: %s: ad name */
			$notes[] = sprintf( __( 'Ad "%s" had display, visitor or weekday conditions. They are not imported; set them again on its placement.', 'aegis-ads' ), $label );
		}

		return array(
			'key'      => 'aa-' . $id,
			'title'    => $label,
			'status'   => $status,
			'content'  => '',
			'settings' => $set,
		);
	}

	/**
	 * Groups, with the ads that belong to each.
	 *
	 * @param array<string, mixed>        $data       Decoded export.
	 * @param array<int, list<int>>       $membership Ad IDs by group term ID.
	 * @param array<int, array<int, int>> $weights    Weights by group term ID, then ad ID.
	 * @param array<int, string>          $ad_keys    Imported ad keys by ID.
	 * @param list<string>                $notes      Notes, added to.
	 * @return array<int, array<string, mixed>>
	 */
	private static function groups( array $data, array $membership, array $weights, array $ad_keys, array &$notes ): array {
		$out = array();

		foreach ( self::rows( $data['groups'] ?? null ) as $row ) {
			$term = absint( $row['term_id'] ?? 0 );

			if ( $term ) {
				$membership[ $term ] = $membership[ $term ] ?? array();
				$weights[ $term ]    = is_array( $row['weight'] ?? null ) ? $row['weight'] : ( $weights[ $term ] ?? array() );
			}
		}

		// An ad does not always list its groups; the group's weights name its members too.
		foreach ( $weights as $term => $list ) {
			$membership[ $term ] = array_merge( $membership[ $term ] ?? array(), array_map( 'intval', array_keys( $list ) ) );
		}

		$names = array();
		$types = array();

		foreach ( self::rows( $data['groups'] ?? null ) as $row ) {
			$names[ absint( $row['term_id'] ?? 0 ) ] = (string) ( $row['name'] ?? '' );
			$types[ absint( $row['term_id'] ?? 0 ) ] = (string) ( $row['type'] ?? 'default' );
		}

		foreach ( self::rows( $data['ads'] ?? null ) as $ad_row ) {
			foreach ( self::rows( $ad_row['groups'] ?? null ) as $row ) {
				$term = absint( $row['term_id'] ?? 0 );

				$names[ $term ] = $names[ $term ] ?? (string) ( $row['name'] ?? '' );
				$types[ $term ] = $types[ $term ] ?? (string) ( $row['type'] ?? 'default' );
			}
		}

		foreach ( $membership as $term => $ad_ids ) {
			$items = array();

			foreach ( array_unique( $ad_ids ) as $ad_id ) {
				if ( isset( $ad_keys[ $ad_id ] ) ) {
					$weight  = absint( $weights[ $term ][ $ad_id ] ?? 10 );
					$items[] = array(
						'key'    => $ad_keys[ $ad_id ],
						'weight' => max( 1, min( 100, $weight * 10 ) ),
					);
				}
			}

			if ( ! $items ) {
				continue;
			}

			$type = $types[ $term ] ?? 'default';
			$name = $names[ $term ] ?? '';

			if ( ! in_array( $type, array( 'default', 'ordered' ), true ) ) {
				/* translators: 1: group name, 2: group type */
				$notes[] = sprintf( __( 'Group "%1$s" is a "%2$s" group. It is imported as a weighted group that shows one ad at a time.', 'aegis-ads' ), $name !== '' ? $name : '#' . $term, $type );
			}

			$out[ $term ] = array(
				'id'   => 'aa_g_' . $term,
				'name' => $name !== '' ? $name : 'Advanced Ads group ' . $term,
				'mode' => $type === 'ordered' ? 'ordered' : 'weighted',
				'ads'  => $items,
			);
		}

		return $out;
	}

	/**
	 * One placement, or null when it has no match here.
	 *
	 * @param array<string, mixed>             $row     Placement row.
	 * @param array<int, string>               $ad_keys Imported ad keys by ID.
	 * @param array<int, array<string, mixed>> $groups  Imported groups by term ID.
	 * @param list<string>                     $notes   Notes, added to.
	 * @return array<string, mixed>|null
	 */
	private static function placement( array $row, array $ad_keys, array $groups, array &$notes ): ?array {
		$id      = absint( $row['ID'] ?? 0 );
		$title   = (string) ( $row['post_title'] ?? '' );
		$label   = $title !== '' ? $title : '#' . $id;
		$meta    = is_array( $row['meta_input'] ?? null ) ? $row['meta_input'] : array();
		$type    = (string) ( $meta['type'] ?? '' );
		$options = is_array( $meta['options'] ?? null ) ? $meta['options'] : array();
		$item    = (string) ( $meta['item'] ?? '' );
		$ref     = '';

		if ( preg_match( '/^ad_(\d+)$/', $item, $m ) && isset( $ad_keys[ (int) $m[1] ] ) ) {
			$ref = 'ad:' . $ad_keys[ (int) $m[1] ];
		} elseif ( preg_match( '/^group_(\d+)$/', $item, $m ) && isset( $groups[ (int) $m[1] ] ) ) {
			$ref = 'group:' . $groups[ (int) $m[1] ]['id'];
		}

		if ( ! $id ) {
			return null;
		}

		$out = array(
			'id'      => 'aa-' . $id,
			'name'    => $label,
			'enabled' => (string) ( $row['post_status'] ?? '' ) === 'publish' && $ref !== '' ? '1' : '0',
			'ad'      => $ref,
		);

		switch ( $type ) {
			case 'post_top':
				return $out + array(
					'type' => 'hook',
					'hook' => 'aegis_before_content',
				);

			case 'post_bottom':
				return $out + array(
					'type' => 'hook',
					'hook' => 'aegis_after_content',
				);

			case 'header':
				return $out + array(
					'type' => 'hook',
					'hook' => 'wp_body_open',
				);

			case 'footer':
				return $out + array(
					'type' => 'hook',
					'hook' => 'wp_footer',
				);

			case 'post_content':
				return self::in_content( $out, $options, $label, $notes );
		}

		/* translators: 1: placement name, 2: Advanced Ads placement type */
		$notes[] = sprintf( __( 'Placement "%1$s" is a "%2$s" placement, which has no match here, and was not imported. Use the Ad Slot block or the shortcode instead.', 'aegis-ads' ), $label, $type !== '' ? $type : '?' );

		return null;
	}

	/**
	 * Inside the content: after the Nth paragraph, before a heading, or after an image.
	 *
	 * @param array<string, mixed> $out     Placement so far.
	 * @param array<string, mixed> $options Advanced Ads placement options.
	 * @param string               $label   Name for notes.
	 * @param list<string>         $notes   Notes, added to.
	 * @return array<string, mixed>|null
	 */
	private static function in_content( array $out, array $options, string $label, array &$notes ): ?array {
		$tag      = strtolower( (string) ( $options['tag'] ?? 'p' ) );
		$index    = max( 1, absint( $options['index'] ?? 1 ) );
		$before   = ( $options['position'] ?? 'after' ) === 'before';
		$out_base = $out + array( 'type' => 'content' );

		if ( ! empty( $options['start_from_bottom'] ) ) {
			/* translators: %s: placement name */
			$notes[] = sprintf( __( 'Placement "%s" counted from the bottom. Here it counts from the top.', 'aegis-ads' ), $label );
		}

		if ( $tag === 'p' || $tag === '' ) {
			if ( $before && $index === 1 ) {
				return $out + array(
					'type' => 'hook',
					'hook' => 'aegis_before_content',
				);
			}

			return $out_base + array(
				'position'  => 'after_paragraph',
				'paragraph' => $before ? $index - 1 : $index,
			);
		}

		if ( $tag === 'img' ) {
			return $out_base + array( 'position' => 'after_image' );
		}

		if ( preg_match( '/^h[1-6]$/', $tag ) && $before ) {
			return $out_base + array( 'position' => 'before_heading' );
		}

		/* translators: 1: placement name, 2: HTML tag */
		$notes[] = sprintf( __( 'Placement "%1$s" injects next to a "%2$s" element, which has no match here, and was not imported. Try a CSS selector placement.', 'aegis-ads' ), $label, $tag );

		return null;
	}

	/**
	 * Whether a stored Advanced Ads switch is on.
	 *
	 * @param mixed $value Stored value.
	 */
	private static function is_on( $value ): bool {
		return ! in_array( strtolower( (string) $value ), array( '', '0', 'no', 'false', 'off' ), true );
	}
}
