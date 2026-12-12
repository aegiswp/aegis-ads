<?php
/**
 * Reads Ad Inserter's settings and turns its code blocks into an Aegis Ads package.
 *
 * @package Aegis\Ads
 */

declare(strict_types=1);

namespace Aegis\Ads\Content;

use WP_Error;

use function __;
use function absint;
use function count;
use function ctype_digit;
use function base64_decode; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Ad Inserter stores its settings this way.
use function html_entity_decode;
use function in_array;
use function is_array;
use function is_wp_error;
use function json_decode;
use function max;
use function preg_match;
use function sprintf;
use function str_starts_with;
use function stripos;
use function strlen;
use function substr;
use function trim;
use function unserialize; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Classes are refused below.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Ad Inserter to Aegis Ads. Blocks that have no match here are left out and listed in the notes.
 */
final class AdInserter {

	/**
	 * Largest text read.
	 */
	private const MAX_BYTES = 8388608;

	/**
	 * Whether this text looks like Ad Inserter settings: the stored form, a serialized array, or JSON.
	 *
	 * @param string $text File contents.
	 */
	public static function looks_like( string $text ): bool {
		$text = trim( substr( $text, 0, 8 ) );

		return str_starts_with( $text, ':AI:' ) || str_starts_with( $text, 'a:' );
	}

	/**
	 * Convert settings text to a package, with a list of what could not be brought over.
	 *
	 * @param string $text Settings text.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function convert( string $text ) {
		$options = self::decode( $text );

		return is_wp_error( $options ) ? $options : self::map( $options );
	}

	/**
	 * Read the text into the settings array.
	 *
	 * @param string $text Settings text.
	 * @return array<mixed>|WP_Error
	 */
	public static function decode( string $text ) {
		$text = trim( $text );
		$bad  = new WP_Error( 'aegis_ads_ad_inserter', __( 'This is not an Ad Inserter settings export.', 'aegis-ads' ), array( 'status' => 400 ) );

		if ( $text === '' || strlen( $text ) > self::MAX_BYTES ) {
			return $bad;
		}

		if ( str_starts_with( $text, ':AI:' ) ) {
			$text = (string) base64_decode( substr( $text, 4 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Ad Inserter's own storage format.
		}

		if ( str_starts_with( $text, '{' ) ) {
			$options = json_decode( $text, true );
		} elseif ( str_starts_with( $text, 'a:' ) ) {
			$options = @unserialize( $text, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged -- Objects are refused, and so is damaged text.
		} else {
			return $bad;
		}

		return is_array( $options ) ? $options : $bad;
	}

	/**
	 * Build the package.
	 *
	 * @param array<mixed> $options Ad Inserter settings.
	 * @return array<string, mixed>
	 */
	public static function map( array $options ): array {
		$notes      = array();
		$ads        = array();
		$placements = array();

		foreach ( $options as $index => $block ) {
			$index = (string) $index;

			if ( ! is_array( $block ) || ! ( ctype_digit( $index ) || in_array( $index, array( 'h', 'f', 'a' ), true ) ) ) {
				continue;
			}

			$code = trim( (string) ( $block['code'] ?? '' ) );

			if ( $code === '' ) {
				continue;
			}

			$name = trim( (string) ( $block['name'] ?? '' ) );
			$name = $name !== '' ? $name : sprintf( /* translators: %s: block number */ __( 'Block %s', 'aegis-ads' ), $index );
			$key  = 'ai-' . $index;
			$ad   = self::ad( $code, $name, $key, $notes );

			if ( ! $ad ) {
				continue;
			}

			$ads[]     = $ad;
			$placement = self::placement( $block, $index, $name, $key, $notes );

			if ( $placement ) {
				$placements[] = $placement;
			}
		}

		return array(
			'format'     => Transfer::FORMAT,
			'version'    => Transfer::VERSION,
			'site'       => 'ad-inserter',
			'ads'        => $ads,
			'placements' => $placements,
			'groups'     => array(),
			'notes'      => $notes,
		);
	}

	/**
	 * One block as an ad, or null when it has no match here.
	 *
	 * @param string       $code  Block code.
	 * @param string       $name  Block name.
	 * @param string       $key   Package key.
	 * @param list<string> $notes Notes, added to.
	 * @return array<string, mixed>|null
	 */
	private static function ad( string $code, string $name, string $key, array &$notes ): ?array {
		if ( stripos( $code, '<?php' ) !== false ) {
			/* translators: %s: block name */
			$notes[] = sprintf( __( 'Block "%s" has PHP in it and was not imported. Add it again as a PHP ad.', 'aegis-ads' ), $name );
			return null;
		}

		$settings = array(
			'type' => 'html',
			'html' => $code,
		);

		if ( preg_match( '/^<a\s[^>]*href=["\']([^"\']+)["\'][^>]*>\s*<img\s[^>]*src=["\']([^"\']+)["\'][^>]*>\s*<\/a>$/is', $code, $m ) || preg_match( '/^()<img\s[^>]*src=["\']([^"\']+)["\'][^>]*>$/is', $code, $m ) ) {
			$settings = array(
				'type'      => 'image',
				'url'       => html_entity_decode( $m[1] ),
				'image_url' => html_entity_decode( $m[2] ),
			);

			if ( preg_match( '/\salt=["\']([^"\']*)["\']/i', $code, $alt ) ) {
				$settings['alt'] = html_entity_decode( $alt[1] );
			}

			/* translators: %s: block name */
			$notes[] = sprintf( __( 'Image ad "%s" still loads its image from the address it had. Move the image if that site goes away.', 'aegis-ads' ), $name );
		} elseif ( stripos( $code, 'adsbygoogle' ) !== false ) {
			/* translators: %s: block name */
			$notes[] = sprintf( __( 'Block "%s" is AdSense code. It is imported as an HTML ad; use the AdSense network to manage units from now on.', 'aegis-ads' ), $name );
		}

		return array(
			'key'      => $key,
			'title'    => $name,
			'status'   => 'publish',
			'content'  => '',
			'settings' => $settings,
		);
	}

	/**
	 * Where the block was inserted, or null when it was a manual block or has no match here.
	 *
	 * @param array<mixed> $block Block settings.
	 * @param string       $index Block key.
	 * @param string       $name  Block name.
	 * @param string       $key   Ad key.
	 * @param list<string> $notes Notes, added to.
	 * @return array<string, mixed>|null
	 */
	private static function placement( array $block, string $index, string $name, string $key, array &$notes ): ?array {
		$out = array(
			'id'        => 'ai-' . $index,
			'name'      => $name,
			'enabled'   => '1',
			'ad'        => 'ad:' . $key,
			'targeting' => self::targeting( $block ),
		);

		// Header and footer code runs on every page.
		if ( $index === 'h' || $index === 'f' ) {
			$out['targeting'] = array();
		}

		if ( $index === 'h' ) {
			return $out + array(
				'type' => 'hook',
				'hook' => 'wp_body_open',
			);
		}

		if ( $index === 'f' ) {
			return $out + array(
				'type' => 'hook',
				'hook' => 'wp_footer',
			);
		}

		$display = absint( $block['display_type'] ?? 0 );
		$para    = max( 1, absint( $block['paragraph_number'] ?? 1 ) );

		if ( in_array( $display, array( 1, 3 ), true ) ) {
			return $out + array(
				'type' => 'hook',
				'hook' => 'aegis_before_content',
			);
		}

		if ( $display === 13 ) {
			return $out + array(
				'type' => 'hook',
				'hook' => 'wp_footer',
			);
		}

		if ( in_array( $display, array( 2, 4 ), true ) ) {
			return $out + array(
				'type' => 'hook',
				'hook' => 'aegis_after_content',
			);
		}

		if ( $display === 6 ) {
			return $out + array(
				'type'      => 'content',
				'position'  => 'after_paragraph',
				'paragraph' => $para,
			);
		}

		if ( $display === 5 ) {
			if ( $para === 1 ) {
				return $out + array(
					'type' => 'hook',
					'hook' => 'aegis_before_content',
				);
			}

			return $out + array(
				'type'      => 'content',
				'position'  => 'after_paragraph',
				'paragraph' => $para - 1,
			);
		}

		if ( $display !== 0 && $index !== 'a' ) {
			/* translators: %s: block name */
			$notes[] = sprintf( __( 'Block "%s" used an insertion position that has no match here. The ad was imported without a placement; add one, or use the Ad Slot block or the shortcode.', 'aegis-ads' ), $name );
		}

		return null;
	}

	/**
	 * Page types and devices the block was limited to.
	 *
	 * @param array<mixed> $block Block settings.
	 * @return array<string, array<int, string>>
	 */
	private static function targeting( array $block ): array {
		$pages = array();

		// Ad Inserter stores only what differs from its defaults: posts on, every other page type off.
		$posts = ( $block['display_on_posts'] ?? '' ) !== '0';
		$page  = ! empty( $block['display_on_pages'] );
		$types = array();

		if ( $posts || $page ) {
			$pages[] = 'singular';
		}

		if ( ! empty( $block['display_on_homepage'] ) ) {
			$pages[] = 'front';
		}

		if ( ! empty( $block['display_on_category_pages'] ) || ! empty( $block['display_on_archive_pages'] ) ) {
			$pages[] = 'archive';
		}

		if ( ! empty( $block['display_on_search_pages'] ) ) {
			$pages[] = 'search';
		}

		// Only posts, or only pages: say which, unless other kinds of page are on too.
		if ( $pages === array( 'singular' ) && $posts !== $page ) {
			$types[] = $posts ? 'post' : 'page';
		}

		if ( ! empty( $block['enable_404'] ) ) {
			$pages[] = '404';
		}

		$devices = array();

		foreach ( array(
			'detect_viewport_1' => 'desktop',
			'detect_viewport_2' => 'tablet',
			'detect_viewport_3' => 'mobile',
		) as $flag => $device ) {
			if ( ! empty( $block[ $flag ] ) ) {
				$devices[] = $device;
			}
		}

		return array(
			'page_types' => $pages,
			'post_types' => $types,
			'devices'    => count( $devices ) < 3 ? $devices : array(),
		);
	}
}
