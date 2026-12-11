<?php
/**
 * Reads WP QUADS settings and turns its ads into an Aegis Ads package.
 *
 * @package Aegis\Ads
 */

declare(strict_types=1);

namespace Aegis\Ads\Content;

use WP_Error;

use function esc_html;
use function esc_attr;
use function esc_url;
use function count;
use function array_values;
use function array_filter;
use function __;
use function absint;
use function html_entity_decode;
use function in_array;
use function preg_replace;
use function stripos;
use function strtolower;
use function is_array;
use function json_decode;
use function max;
use function sprintf;
use function str_starts_with;
use function strlen;
use function substr;
use function trim;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WP QUADS to Aegis Ads. Ads that have no match here are left out and listed in the notes.
 */
final class WpQuads {

	/**
	 * Largest text read.
	 */
	private const MAX_BYTES = 8388608;

	/**
	 * Whether a decoded JSON file looks like WP QUADS settings: no Aegis format marker, and a list of ads that carry an ad type.
	 *
	 * @param mixed $data Decoded JSON.
	 */
	public static function looks_like( $data ): bool {
		if ( ! is_array( $data ) || isset( $data['format'] ) || ! is_array( $data['ads'] ?? null ) ) {
			return false;
		}

		foreach ( $data['ads'] as $ad ) {
			if ( is_array( $ad ) && isset( $ad['ad_type'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Convert settings JSON to a package, with a list of what could not be brought over.
	 *
	 * @param string $text Settings JSON.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function convert( string $text ) {
		$text = trim( $text );
		$data = $text !== '' && strlen( $text ) <= self::MAX_BYTES && str_starts_with( $text, '{' ) ? json_decode( $text, true ) : null;

		if ( ! self::looks_like( $data ) ) {
			return new WP_Error( 'aegis_ads_quads', __( 'This is not a WP QUADS settings export.', 'aegis-ads' ), array( 'status' => 400 ) );
		}

		return self::map( $data );
	}

	/**
	 * Build the package.
	 *
	 * @param array<string, mixed> $data QUADS settings.
	 * @return array<string, mixed>
	 */
	public static function map( array $data ): array {
		$notes      = array();
		$ads        = array();
		$placements = array();
		$groups     = array();
		$keys       = array();
		$later      = array();

		foreach ( (array) $data['ads'] as $slot => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$id    = (string) ( $row['ad_id'] ?? $slot );
			$name  = trim( (string) ( $row['label'] ?? '' ) );
			$name  = $name !== '' ? $name : sprintf( /* translators: %s: ad number */ __( 'Ad %s', 'aegis-ads' ), $id );
			$type  = (string) ( $row['ad_type'] ?? '' );
			$ident = 'quads-' . preg_replace( '/[^a-z0-9]/', '', strtolower( $id ) );

			if ( $type === 'random_ads' ) {
				$later[] = array( $row, $ident, $name );
				continue;
			}

			$ad = self::ad( $row, $type, $ident, $name, $notes );

			if ( ! $ad ) {
				continue;
			}

			$keys[ $id ] = $ident;
			$ads[]       = $ad;
			$placement   = self::placement( $row, $ident, $name, 'ad:' . $ident, $notes );

			if ( $placement ) {
				$placements[] = $placement;
			}
		}

		foreach ( $later as list( $row, $ident, $name ) ) {
			$items = array();

			foreach ( (array) ( $row['ads_list'] ?? array() ) as $item ) {
				$wanted = is_array( $item ) ? (string) ( $item['value'] ?? '' ) : (string) $item;

				if ( isset( $keys[ $wanted ] ) ) {
					$items[] = array(
						'key'    => $keys[ $wanted ],
						'weight' => 10,
					);
				}
			}

			if ( ! $items ) {
				/* translators: %s: ad name */
				$notes[] = sprintf( __( 'Random group "%s" has none of its ads here and was not imported.', 'aegis-ads' ), $name );
				continue;
			}

			$group_id = 'quads_g_' . substr( $ident, 6 );
			$groups[] = array(
				'id'   => $group_id,
				'name' => $name,
				'mode' => 'weighted',
				'ads'  => $items,
			);

			$placement = self::placement( $row, $ident, $name, 'group:' . $group_id, $notes );

			if ( $placement ) {
				$placements[] = $placement;
			}
		}

		if ( $groups ) {
			$notes[] = __( 'Groups are brought over, but they only show ads while Aegis Pro is active.', 'aegis-ads' );
		}

		return array(
			'format'     => Transfer::FORMAT,
			'version'    => Transfer::VERSION,
			'site'       => 'wp-quads',
			'ads'        => $ads,
			'placements' => $placements,
			'groups'     => $groups,
			'notes'      => $notes,
		);
	}

	/**
	 * The "show on" rules as placement targeting.
	 *
	 * Only the plain cases are carried: the whole site, the homepage, or a list of post types.
	 *
	 * @param array<string, mixed> $row QUADS ad.
	 * @return array<string, array<int, string>>|null An empty array means everywhere; null means they have no match here.
	 */
	private static function targeting( array $row ): ?array {
		$rules = array_values( (array) ( $row['visibility_include'] ?? array() ) );
		$types = array();

		foreach ( $rules as $index => $rule ) {
			$type  = (string) ( $rule['type']['value'] ?? '' );
			$value = (string) ( $rule['value']['value'] ?? '' );

			if ( count( $rules ) === 1 && $type === 'general' && in_array( $value, array( 'show_globally', 'homepage' ), true ) ) {
				return $value === 'homepage' ? array( 'page_types' => array( 'front' ) ) : array();
			}

			// Several rules only add up when each is joined to the next with "OR".
			if ( $type !== 'post_type' || $value === '' || ( $index < count( $rules ) - 1 && ( $rule['condition'] ?? 'AND' ) !== 'OR' ) ) {
				return null;
			}

			$types[] = $value;
		}

		return $types ? array(
			'page_types' => array( 'singular' ),
			'post_types' => $types,
		) : array();
	}

	/**
	 * A loop ad is a small card built from separate fields, not code.
	 *
	 * @param array<string, mixed> $row QUADS ad.
	 */
	private static function loop_card( array $row ): string {
		$image = (string) ( $row['image_src'] ?? '' );
		$title = trim( (string) ( $row['loop_add_title'] ?? '' ) );
		$text  = trim( (string) ( $row['loop_add_description'] ?? '' ) );
		$link  = (string) ( $row['loop_add_link'] ?? '' );
		$card  = '';

		if ( $image !== '' ) {
			$card .= '<img src="' . esc_url( html_entity_decode( $image ) ) . '" alt="' . esc_attr( $title ) . '">';
		}

		if ( $title !== '' ) {
			$card .= '<strong>' . esc_html( $title ) . '</strong>';
		}

		if ( $text !== '' ) {
			$card .= '<p>' . esc_html( $text ) . '</p>';
		}

		return $card !== '' && $link !== '' ? '<a href="' . esc_url( html_entity_decode( $link ) ) . '" rel="sponsored">' . $card . '</a>' : $card;
	}

	/**
	 * One ad, or null when it has no match here.
	 *
	 * @param array<string, mixed> $row   QUADS ad.
	 * @param string               $type  QUADS ad type.
	 * @param string               $key   Package key.
	 * @param string               $name  Ad name.
	 * @param list<string>         $notes Notes, added to.
	 * @return array<string, mixed>|null
	 */
	private static function ad( array $row, string $type, string $key, string $name, array &$notes ): ?array {
		$set = array();

		if ( $type === 'loop_ads' ) {
			$code = self::loop_card( $row );

			if ( $code === '' ) {
				/* translators: %s: ad name */
				$notes[] = sprintf( __( 'Loop ad "%s" has no image, title or text and was not imported.', 'aegis-ads' ), $name );
				return null;
			}

			$set = array(
				'type' => 'html',
				'html' => $code,
			);
		} elseif ( $type === 'plain_text' ) {
			$code = trim( (string) ( $row['code'] ?? '' ) );

			if ( $code === '' ) {
				return null;
			}

			if ( stripos( $code, '<?php' ) !== false ) {
				/* translators: %s: ad name */
				$notes[] = sprintf( __( 'Ad "%s" has PHP in it and was not imported. Add it again as a PHP ad.', 'aegis-ads' ), $name );
				return null;
			}

			$set = array(
				'type' => 'html',
				'html' => $code,
			);
		} elseif ( in_array( $type, array( 'ad_image', 'background_ad', 'parallax_ads' ), true ) ) {
			$src = (string) ( $row['image_src'] ?? '' );

			if ( $src === '' ) {
				/* translators: %s: ad name */
				$notes[] = sprintf( __( 'Image ad "%s" has no image address and was not imported.', 'aegis-ads' ), $name );
				return null;
			}

			$set = array(
				'type'      => 'image',
				'image_url' => html_entity_decode( $src ),
				'url'       => html_entity_decode( (string) ( $row['image_redirect_url'] ?? '' ) ),
			);

			$width  = absint( $row['banner_ad_width'] ?? 0 );
			$height = absint( $row['banner_ad_height'] ?? 0 );

			if ( $width && $height ) {
				$set['size'] = $width . 'x' . $height;
			}

			if ( $type !== 'ad_image' ) {
				/* translators: %s: ad name */
				$notes[] = sprintf( __( 'Ad "%s" was a background or parallax ad. It is imported as a plain image ad.', 'aegis-ads' ), $name );
			}
		} else {
			/* translators: 1: ad name, 2: WP QUADS ad type */
			$notes[] = sprintf( __( 'Ad "%1$s" is a "%2$s" ad, which has no match here, and was not imported.', 'aegis-ads' ), $name, $type !== '' ? $type : '?' );
			return null;
		}

		if ( self::targeting( $row ) === null || ! empty( $row['visibility_exclude'] ) || ! empty( $row['targeting_include'] ) || ! empty( $row['targeting_exclude'] ) ) {
			/* translators: %s: ad name */
			$notes[] = sprintf( __( 'Ad "%s" had visibility or targeting rules. They are not imported; set them again on its placement.', 'aegis-ads' ), $name );
		}

		return array(
			'key'      => $key,
			'title'    => $name,
			'status'   => ( $row['status'] ?? 'publish' ) === 'draft' ? 'draft' : 'publish',
			'content'  => '',
			'settings' => $set,
		);
	}

	/**
	 * Where the ad was inserted, or null when it has no match here.
	 *
	 * @param array<string, mixed> $row   QUADS ad.
	 * @param string               $key   Ad key.
	 * @param string               $name  Ad name.
	 * @param string               $ref   Reference to the ad or group.
	 * @param list<string>         $notes Notes, added to.
	 * @return array<string, mixed>|null
	 */
	private static function placement( array $row, string $key, string $name, string $ref, array &$notes ): ?array {
		$out      = array(
			'id'      => $key,
			'name'    => $name,
			'enabled' => '1',
			'ad'      => $ref,
		);
		$position = (string) ( $row['position'] ?? '' );
		$para     = max( 1, absint( $row['paragraph_number'] ?? 1 ) );
		$out     += array_filter( array( 'targeting' => self::targeting( $row ) ) );

		switch ( $position ) {
			case 'beginning_of_post':
				return $out + array(
					'type' => 'hook',
					'hook' => 'aegis_before_content',
				);

			case 'end_of_post':
				return $out + array(
					'type' => 'hook',
					'hook' => 'aegis_after_content',
				);

			case 'middle_of_post':
				return $out + array(
					'type'     => 'content',
					'position' => 'middle',
				);

			case 'after_paragraph':
				// "Display after every N paragraphs" repeats it down the post.
				if ( ! empty( $row['repeat_paragraph'] ) ) {
					return $out + array(
						'type'     => 'content',
						'position' => 'every',
						'every'    => $para,
						'max'      => 20,
					);
				}

				return $out + array(
					'type'      => 'content',
					'position'  => 'after_paragraph',
					'paragraph' => $para,
				);

			// "Inbetween Loop": between the items of a post list.
			case 'amp_ads_in_loops':
				return $out + array(
					'type'  => 'archive',
					'every' => max( 1, absint( $row['ads_loop_number'] ?? 1 ) ),
					'max'   => empty( $row['display_after_every'] ) ? 1 : 20,
				);

			case 'ad_shortcode':
				return null;

			case 'after_image':
				return $out + array(
					'type'     => 'content',
					'position' => 'after_image',
				);
		}

		/* translators: 1: ad name, 2: WP QUADS position */
		$notes[] = sprintf( __( 'Ad "%1$s" used the "%2$s" position, which has no match here. It was imported without a placement; add one, or use the Ad Slot block or the shortcode.', 'aegis-ads' ), $name, $position !== '' ? $position : '?' );

		return null;
	}
}
