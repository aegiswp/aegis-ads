<?php
/**
 * Ad markup.
 *
 * @package Aegis\Ads\Ads
 */

declare( strict_types=1 );

namespace Aegis\Ads\Ads;

use Aegis\Ads\Frontend\Assets;
use Aegis\Ads\Frontend\Suppression;
use Aegis\Ads\Frontend\Amp;
use Aegis\Ads\Frontend\Cloak;
use Aegis\Ads\Networks\Networks;
use Aegis\Ads\Settings;
use function absint;
use function add_query_arg;
use function apply_filters;
use function array_keys;
use function array_filter;
use function array_map;
use function do_action;
use function current_time;
use function do_blocks;
use function esc_attr;
use function esc_html;
use function esc_url;
use function explode;
use function implode;
use function max;
use function min;
use function parse_str;
use function preg_match;
use function sprintf;
use function in_array;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function substr;
use function strtolower;
use function trim;
use function wp_get_attachment_image;
use function wp_parse_url;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds the wrapper, label, and creative for each ad type and network.
 *
 * Network slots are inert markup; assets/js/ads.js fills them once consent
 * and lazy loading allow, so pages stay cacheable.
 */
final class Renderer {

	/**
	 * Slot counter for unique element IDs.
	 *
	 * @var int
	 */
	private static int $slot = 0;

	/**
	 * Block ads being rendered, to stop an ad from including itself.
	 *
	 * @var array<int, true>
	 */
	private static array $rendering = array();

	/**
	 * Render an ad or group reference ("123", "ad:123", "group:g_abc").
	 *
	 * @param string               $reference Reference.
	 * @param string               $placement Placement ID, or "manual" / "block".
	 * @param array<string, mixed> $context   Extra wrapper options (classes, label, align).
	 */
	public static function for_reference( string $reference, string $placement = 'manual', array $context = array() ): string {
		if ( ! Suppression::ads_allowed() ) {
			return '';
		}

		$reference = trim( $reference );

		if ( str_starts_with( $reference, 'group:' ) ) {
			/**
			 * Render a group of ads (Aegis Pro adds rotation and A/B tests).
			 *
			 * @param string               $html      Markup.
			 * @param string               $group_id  Group ID.
			 * @param string               $placement Placement ID.
			 * @param array<string, mixed> $context   Wrapper options.
			 */
			$html  = (string) apply_filters( 'aegis_ads_render_group', '', substr( $reference, 6 ), $placement, $context );
			$spare = (int) Settings::get( 'group_fallback' );

			if ( $html === '' && $spare > 0 ) {
				$ad = Ad::get( $spare );

				return $ad ? self::render( $ad, $placement, $context ) : '';
			}

			return $html;
		}

		$id = absint( str_starts_with( $reference, 'ad:' ) ? substr( $reference, 3 ) : $reference );
		$ad = $id ? Ad::get( $id ) : null;

		return $ad ? self::render( $ad, $placement, $context ) : '';
	}

	/**
	 * Ad IDs already printed on this request. Used by "only the first spot on a page".
	 *
	 * @var array<int, true>
	 */
	private static array $shown = array();

	/**
	 * Campaign IDs that already have an ad on this request, with that ad's ID. Used by "one ad per campaign".
	 *
	 * @var array<int, int>
	 */
	private static array $campaigns = array();

	/**
	 * Whether an ad may be delivered now.
	 *
	 * @param array<string, mixed> $ad Ad.
	 */
	public static function deliverable( array $ad ): bool {
		if ( $ad['status'] !== 'publish' ) {
			return false;
		}

		if ( $ad['type'] === 'network' && ( $ad['network'] === '' || ! Networks::active( (string) $ad['network'] ) ) ) {
			return false;
		}

		$now = current_time( 'Y-m-d\TH:i' );

		if ( (string) $ad['start'] !== '' && $now < $ad['start'] ) {
			return false;
		}

		// A date-only end runs to the end of that day.
		if ( (string) $ad['end'] !== '' && $now > ( strlen( (string) $ad['end'] ) === 10 ? $ad['end'] . 'T23:59' : $ad['end'] ) ) {
			return false;
		}

		/**
		 * Filters whether an ad is delivered (Aegis Pro adds day and hour schedules, countries and caps).
		 *
		 * @param bool                 $deliver Whether to deliver.
		 * @param array<string, mixed> $ad      Ad.
		 */
		return (bool) apply_filters( 'aegis_ads_deliver_ad', true, $ad );
	}

	/**
	 * Full markup for one ad.
	 *
	 * @param array<string, mixed> $ad        Ad.
	 * @param string               $placement Placement ID.
	 * @param array<string, mixed> $context   Wrapper options.
	 * @param bool                 $live      Whether this copy counts for once per page. Group variants pass false.
	 */
	public static function render( array $ad, string $placement = 'manual', array $context = array(), bool $live = true ): string {
		$stack = array();

		return self::render_chain( $ad, $placement, $context, $live, $stack );
	}

	/**
	 * The ad to print after fallbacks, with its creative, or null.
	 *
	 * Walks the fallback when the ad is paused, outside its schedule or campaign,
	 * blocked by country, empty, or — when $live — already printed on this page.
	 * The creative is built here once and returned, so callers never build it again.
	 *
	 * @param array<string, mixed> $ad    Ad.
	 * @param bool                 $live  Whether "already printed" applies.
	 * @param array<int, true>     $stack Ids already walked.
	 * @return array{ad: array<string, mixed>, creative: string}|null
	 */
	public static function choose( array $ad, bool $live, array &$stack ): ?array {
		return self::walk( $ad, $live, $stack );
	}

	/**
	 * IDs of the ads printed so far on this request.
	 *
	 * @return list<int>
	 */
	public static function printed(): array {
		return array_keys( self::$shown );
	}

	/**
	 * Count an ad as printed for the once-per-page rule.
	 *
	 * @param array<string, mixed> $ad Ad.
	 */
	public static function claim( array $ad ): void {
		self::$shown[ (int) $ad['id'] ] = true;

		if ( (int) $ad['campaign'] > 0 ) {
			self::$campaigns[ (int) $ad['campaign'] ] ??= (int) $ad['id'];
		}
	}

	/**
	 * Whether another ad of this ad's campaign is already on the page and the site asks for one per campaign.
	 *
	 * @param array<string, mixed> $ad Ad.
	 */
	private static function campaign_taken( array $ad ): bool {
		$campaign = (int) ( $ad['campaign'] ?? 0 );

		return $campaign > 0 && ( self::$campaigns[ $campaign ] ?? (int) $ad['id'] ) !== (int) $ad['id'] && Settings::enabled( 'one_per_campaign' );
	}

	/**
	 * Render, following the fallback chain without looping.
	 *
	 * @param array<string, mixed> $ad        Ad.
	 * @param string               $placement Placement ID.
	 * @param array<string, mixed> $context   Wrapper options.
	 * @param bool                 $live      Whether this copy counts as printed.
	 * @param array<int, true>     $stack     Ids already walked.
	 */
	private static function render_chain( array $ad, string $placement, array $context, bool $live, array &$stack ): string {
		$picked = self::walk( $ad, $live, $stack );

		if ( ! $picked ) {
			return '';
		}

		$chosen   = $picked['ad'];
		$creative = $picked['creative'];

		if ( $live ) {
			self::claim( $chosen );
		}

		$fallback = '';
		$next_id  = (int) ( $chosen['fallback'] ?? 0 );

		if ( $next_id && ! isset( $stack[ $next_id ] ) ) {
			$next = Ad::get( $next_id );

			if ( $next ) {
				// Kept for the browser: a cached page can expire or cap the ad after this HTML was saved.
				$fallback = self::render_chain( $next, $placement, $context, false, $stack );
			}
		}

		Assets::need();

		return self::wrap( $chosen, $creative, $placement, $context, $fallback );
	}

	/**
	 * Next deliverable ad in the fallback chain.
	 *
	 * @param array<string, mixed> $ad    Ad.
	 * @param bool                 $live  Whether the once-per-page rule applies.
	 * @param array<int, true>     $stack Ids already walked.
	 * @return array{ad: array<string, mixed>, creative: string}|null
	 */
	private static function walk( array $ad, bool $live, array &$stack ): ?array {
		$id = (int) $ad['id'];

		if ( $id === 0 || isset( $stack[ $id ] ) ) {
			return null;
		}

		$stack[ $id ] = true;
		$held         = ! self::deliverable( $ad );
		$creative     = '';

		if ( ! $held && $live && ( ( ( $ad['once'] ?? '0' ) === '1' && isset( self::$shown[ $id ] ) ) || self::campaign_taken( $ad ) ) ) {
			$held = true;
		}

		if ( ! $held ) {
			$creative = self::creative( $ad );
			$held     = $creative === '';
		}

		if ( ! $held ) {
			return array(
				'ad'       => $ad,
				'creative' => $creative,
			);
		}

		$next_id = (int) ( $ad['fallback'] ?? 0 );
		$next    = $next_id ? Ad::get( $next_id ) : null;

		return $next ? self::walk( $next, $live, $stack ) : null;
	}

	/**
	 * Placements that sit at the top of the page, where a lazy-loaded image would delay the largest paint.
	 *
	 * @var list<string>
	 */
	private const ABOVE_THE_FOLD = array( 'above_header', 'below_header', 'above_content' );

	/**
	 * Whether the first above-the-fold image of this request has been given priority.
	 *
	 * @var bool
	 */
	private static bool $priority_given = false;

	/**
	 * An image ad in a placement at the top of the page loads at once, and the first one is fetched with high
	 * priority. Lazy loading stays for everything else.
	 *
	 * @param string $creative  Image ad markup.
	 * @param string $placement Placement ID.
	 */
	public static function unlazy_above_the_fold( string $creative, string $placement ): string {
		/**
		 * Filters the placements treated as above the fold, whose image ads are not lazy-loaded.
		 *
		 * @param list<string> $placements Placement IDs.
		 */
		$top = (array) apply_filters( 'aegis_ads_above_the_fold_placements', self::ABOVE_THE_FOLD );

		if ( ! in_array( $placement, $top, true ) || ! str_contains( $creative, 'loading="lazy"' ) ) {
			return $creative;
		}

		$priority = '';

		if ( ! self::$priority_given ) {
			self::$priority_given = true;
			$priority             = ' fetchpriority="high"';
		}

		return str_replace( 'loading="lazy"', 'loading="eager"' . $priority, $creative );
	}

	/**
	 * Wrapper with label and data attributes for tracking, lazy loading, and Pro rules.
	 *
	 * @param array<string, mixed> $ad        Ad.
	 * @param string               $creative  Inner markup.
	 * @param string               $placement Placement ID.
	 * @param array<string, mixed> $context   Wrapper options.
	 * @param string               $fallback Fallback markup, for the browser when this copy is held back later.
	 */
	public static function wrap( array $ad, string $creative, string $placement, array $context = array(), string $fallback = '' ): string {
		$classes = array( 'aegis-ad', 'aegis-ad--' . $ad['type'] );

		if ( $ad['type'] === 'network' ) {
			$classes[] = 'aegis-ad--' . $ad['network'];
		}

		$cover = self::cover( $ad, $creative );

		if ( $cover !== '' ) {
			$classes[] = 'aegis-ad--link';
			$creative .= $cover;
		}

		if ( ! empty( $context['align'] ) ) {
			$classes[] = 'align' . sanitize_html_class( (string) $context['align'] );
		}

		foreach ( (array) ( $context['classes'] ?? array() ) as $class ) {
			$classes[] = sanitize_html_class( (string) $class );
		}

		$attributes = array(
			'data-aegis-ad'  => (string) $ad['id'],
			'data-placement' => $placement,
		);

		if ( $ad['size'] !== '' ) {
			$attributes['data-size'] = (string) $ad['size'];
		}

		$min = self::reserved_height( $ad );

		if ( $min > 0 ) {
			$attributes['style'] = '--aegis-ad-min-height:' . $min . 'px';
		}

		if ( $ad['type'] === 'image' ) {
			$dims = Ad::dimensions( (string) $ad['size'] );

			if ( $dims ) {
				$attributes['style'] = trim( ( $attributes['style'] ?? '' ) . ';--aegis-ad-ratio:' . $dims[0] . '/' . $dims[1], ';' );
			}

			$creative = self::unlazy_above_the_fold( $creative, $placement );
		}

		if ( ( $ad['once'] ?? '0' ) === '1' ) {
			$attributes['data-once'] = '1';
		}

		if ( (int) $ad['campaign'] > 0 && Settings::enabled( 'one_per_campaign' ) ) {
			$attributes['data-campaign'] = (string) $ad['campaign'];
		}

		if ( ! empty( $context['margin'] ) ) {
			$attributes['style'] = trim( ( $attributes['style'] ?? '' ) . ';margin:' . (string) $context['margin'], ';' );
		}

		if ( ! empty( $context['gam_keys'] ) ) {
			$attributes['data-gam-keys'] = str_replace( "\n", '|', (string) $context['gam_keys'] );
		}

		/**
		 * Filters the ad wrapper attributes (Aegis Pro adds schedules and frequency caps for the browser).
		 *
		 * @param array<string, string> $attributes Attributes.
		 * @param array<string, mixed>  $ad         Ad.
		 * @param string                $placement  Placement ID.
		 */
		$attributes = (array) apply_filters( 'aegis_ads_ad_attributes', $attributes, $ad, $placement );

		$html = '<div class="' . esc_attr( implode( ' ', array_unique( $classes ) ) ) . '"';

		foreach ( $attributes as $name => $value ) {
			$html .= ' ' . esc_attr( (string) $name ) . '="' . esc_attr( (string) $value ) . '"';
		}

		$html .= '>' . self::label( $context ) . '<div class="aegis-ad__inner">' . $creative . '</div>';

		if ( ( $ad['css'] ?? '' ) !== '' ) {
			$html .= '<style>' . Ad::strip_closing_tag( (string) $ad['css'], 'style' ) . '</style>';
		}

		if ( ( $ad['js'] ?? '' ) !== '' ) {
			$html .= '<script>' . Ad::strip_closing_tag( (string) $ad['js'], 'script' ) . '</script>';
		}

		if ( $fallback !== '' ) {
			$html .= '<template class="aegis-ad__fallback">' . $fallback . '</template>';
		}

		$html .= '</div>';

		ob_start();
		/**
		 * Fires before an ad is printed. Output lands before the ad.
		 *
		 * @param array<string, mixed> $ad        Ad.
		 * @param string               $placement Placement ID.
		 */
		do_action( 'aegis_ads_before_ad', $ad, $placement );
		$before = (string) ob_get_clean();

		ob_start();
		/**
		 * Fires after an ad is printed. Output lands after the ad.
		 *
		 * @param array<string, mixed> $ad        Ad.
		 * @param string               $placement Placement ID.
		 */
		do_action( 'aegis_ads_after_ad', $ad, $placement );
		$after = (string) ob_get_clean();

		/**
		 * Filters the final ad markup.
		 *
		 * @param string               $html      Markup.
		 * @param array<string, mixed> $ad        Ad.
		 * @param string               $placement Placement ID.
		 */
		return (string) apply_filters( 'aegis_ads_ad_html', $before . $html . $after, $ad, $placement );
	}

	/**
	 * "Advertisement" label, unless the placement or block turns it off or changes it.
	 *
	 * @param array<string, mixed> $context Wrapper options.
	 */
	private static function label( array $context ): string {
		$mode = (string) ( $context['label'] ?? 'default' );

		if ( $mode === 'hide' || ( $mode === 'default' && ! Settings::enabled( 'label' ) ) ) {
			return '';
		}

		$text = $mode === 'custom' ? (string) ( $context['label_text'] ?? '' ) : (string) Settings::get( 'label_text' );

		return $text === '' ? '' : '<span class="aegis-ad__label">' . esc_html( $text ) . '</span>';
	}

	/**
	 * Height reserved before a network slot fills, to avoid layout shift.
	 *
	 * @param array<string, mixed> $ad Ad.
	 */
	public static function reserved_height( array $ad ): int {
		if ( $ad['type'] !== 'network' || ! Settings::enabled( 'fixed_height' ) ) {
			return 0;
		}

		$height = 0;

		foreach ( self::unit_sizes( $ad ) as $size ) {
			$height = max( $height, $size[1] );
		}

		if ( $height === 0 ) {
			$dims = Ad::dimensions( (string) $ad['size'] );

			if ( $dims ) {
				$height = $dims[1];
			}
		}

		if ( $height > 0 && Settings::enabled( 'max_height' ) ) {
			$height = min( $height, max( 1, (int) Settings::get( 'max_height_value' ) ) );
		}

		return $height;
	}

	/**
	 * Sizes of a network unit ("728x90, 300x250"), falling back to the ad size.
	 *
	 * @param array<string, mixed> $ad Ad.
	 * @return list<array{0: int, 1: int}>
	 */
	private static function unit_sizes( array $ad ): array {
		$raw   = (string) ( $ad['unit']['sizes'] ?? $ad['size'] );
		$sizes = array();

		foreach ( explode( ',', $raw ) as $size ) {
			$dims = Ad::dimensions( strtolower( trim( $size ) ) );

			if ( $dims ) {
				$sizes[] = $dims;
			}
		}

		if ( ! $sizes ) {
			$dims = Ad::dimensions( (string) $ad['size'] );

			if ( $dims ) {
				$sizes[] = $dims;
			}
		}

		return $sizes;
	}

	/**
	 * The creative for each ad type.
	 *
	 * @param array<string, mixed> $ad Ad.
	 */
	public static function creative( array $ad ): string {
		switch ( $ad['type'] ) {
			case 'image':
				return self::image( $ad );
			case 'text':
				return self::text( $ad );
			case 'html':
				return (string) $ad['html'];
			case 'block':
				return self::blocks( $ad );
			case 'network':
				return self::network( $ad );
		}

		/**
		 * The markup of an ad type added through aegis_ads_ad_types, and of PHP ads.
		 *
		 * @param string               $html Empty by default.
		 * @param array<string, mixed> $ad   Ad.
		 */
		return (string) apply_filters( 'aegis_ads_creative', '', $ad );
	}

	/**
	 * Image ad.
	 *
	 * @param array<string, mixed> $ad Ad.
	 */
	private static function image( array $ad ): string {
		$dims = Ad::dimensions( (string) $ad['size'] );

		if ( $ad['image_id'] ) {
			$img = wp_get_attachment_image(
				(int) $ad['image_id'],
				'full',
				false,
				array(
					'alt'      => (string) $ad['alt'],
					'class'    => 'aegis-ad__image',
					'loading'  => 'lazy',
					'decoding' => 'async',
				)
			);
		} elseif ( $ad['image_url'] !== '' ) {
			$img = sprintf(
				'<img class="aegis-ad__image" src="%s" alt="%s"%s loading="lazy" decoding="async">',
				esc_url( (string) $ad['image_url'] ),
				esc_attr( (string) $ad['alt'] ),
				$dims ? sprintf( ' width="%d" height="%d"', $dims[0], $dims[1] ) : ''
			);
		} else {
			return '';
		}

		return $ad['url'] !== '' ? self::link( $ad, $img, 'aegis-ad__link' ) : $img;
	}

	/**
	 * Text ad, styled by the theme (headline, text, button).
	 *
	 * @param array<string, mixed> $ad Ad.
	 */
	private static function text( array $ad ): string {
		if ( $ad['headline'] === '' && $ad['body'] === '' ) {
			return '';
		}

		$html = '<div class="aegis-ad__text">';

		if ( $ad['headline'] !== '' ) {
			$headline = esc_html( (string) $ad['headline'] );
			$html    .= '<p class="aegis-ad__headline">' . ( $ad['url'] !== '' ? self::link( $ad, $headline ) : $headline ) . '</p>';
		}

		if ( $ad['body'] !== '' ) {
			$html .= '<p class="aegis-ad__body">' . esc_html( (string) $ad['body'] ) . '</p>';
		}

		if ( $ad['cta'] !== '' && $ad['url'] !== '' ) {
			$html .= '<div class="wp-block-buttons"><div class="wp-block-button">' . self::link( $ad, esc_html( (string) $ad['cta'] ), 'wp-block-button__link wp-element-button' ) . '</div></div>';
		}

		return $html . '</div>';
	}

	/**
	 * Block ad: the post's blocks, rendered like post content.
	 *
	 * @param array<string, mixed> $ad Ad.
	 */
	private static function blocks( array $ad ): string {
		$id = (int) $ad['id'];

		if ( isset( self::$rendering[ $id ] ) || trim( (string) $ad['content'] ) === '' ) {
			return '';
		}

		self::$rendering[ $id ] = true;
		$html                   = do_blocks( (string) $ad['content'] );
		unset( self::$rendering[ $id ] );

		// The click URL wraps nothing: links inside the blocks are tracked as clicks instead.
		return $html;
	}

	/**
	 * Advertiser link with rel="sponsored" and the Amazon tag when set.
	 *
	 * @param array<string, mixed> $ad         Ad.
	 * @param string               $inner      Escaped inner HTML.
	 * @param string               $class_name Class.
	 */
	private static function link( array $ad, string $inner, string $class_name = '' ): string {
		return sprintf(
			'<a href="%s"%s rel="%s"%s>%s</a>',
			esc_url( self::href( $ad ) ),
			$class_name !== '' ? ' class="' . esc_attr( $class_name ) . '"' : '',
			esc_attr( self::rel( $ad ) ),
			$ad['new_tab'] === '1' ? ' target="_blank"' : '',
			$inner
		);
	}

	/**
	 * A link laid over a code or block ad so the whole ad is clickable, for ads that opt in.
	 *
	 * The address is the ad's own link, or else the first link in the creative. It stays out of the tab order and
	 * the accessibility tree, because the creative already holds a link for them, and a click on it counts like any
	 * other click inside the ad.
	 *
	 * @param array<string, mixed> $ad       Ad.
	 * @param string               $creative Creative markup.
	 * @return string Link markup, or an empty string when the ad did not opt in or has no address.
	 */
	private static function cover( array $ad, string $creative ): string {
		if ( ( $ad['link_all'] ?? '0' ) !== '1' || ! in_array( $ad['type'], array( 'html', 'block' ), true ) ) {
			return '';
		}

		$href = (string) $ad['url'] !== '' ? self::href( $ad ) : '';

		if ( $href === '' && preg_match( '#<a\b[^>]*?\shref=(["\'])(.*?)\1#is', $creative, $found ) ) {
			$href = html_entity_decode( $found[2] );
		}

		if ( $href === '' ) {
			return '';
		}

		return sprintf(
			'<a class="aegis-ad__cover" href="%s" rel="%s"%s tabindex="-1" aria-hidden="true"></a>',
			esc_url( $href ),
			esc_attr( self::rel( $ad ) ),
			( $ad['new_tab'] ?? '1' ) === '1' ? ' target="_blank"' : ''
		);
	}

	/**
	 * Where a click on the ad goes: the cloaked address, or the advertiser URL with the Amazon tag.
	 *
	 * @param array<string, mixed> $ad Ad.
	 */
	public static function href( array $ad ): string {
		return ( $ad['cloak'] ?? '0' ) === '1' ? Cloak::url( (int) $ad['id'] ) : self::affiliate_url( (string) $ad['url'] );
	}

	/**
	 * The rel attribute of the advertiser link.
	 *
	 * @param array<string, mixed> $ad Ad.
	 */
	public static function rel( array $ad ): string {
		$rel = array( 'noopener' );

		if ( ( $ad['sponsored'] ?? '0' ) === '1' ) {
			$rel[] = 'sponsored';
		}

		if ( ( $ad['nofollow'] ?? '0' ) === '1' ) {
			$rel[] = 'nofollow';
		}

		return implode( ' ', $rel );
	}

	/**
	 * Add the Amazon Associates tag to Amazon links that have none.
	 *
	 * @param string $url URL.
	 */
	public static function affiliate_url( string $url ): string {
		$tag = Networks::active( 'affiliate' ) ? (string) ( Networks::get( 'affiliate' )['amazon_tag'] ?? '' ) : '';

		if ( $tag === '' || $url === '' ) {
			return $url;
		}

		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );

		// Only amazon.<tld> (com, de, co.uk, com.au). Short amzn.to links are left alone: the tag belongs to the page they open.
		if ( ! preg_match( '/(^|\.)amazon\.([a-z]{2,3}|co\.[a-z]{2}|com\.[a-z]{2,3})$/', $host ) ) {
			return $url;
		}

		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );

		if ( isset( $query['tag'] ) && $query['tag'] !== '' ) {
			return $url;
		}

		return add_query_arg( 'tag', rawurlencode( $tag ), $url );
	}

	/**
	 * Ad Manager unit path ("/network code/unit code") of a GAM ad, or '' while either part is missing.
	 *
	 * @param array<string, mixed> $ad Ad.
	 */
	public static function gam_path( array $ad ): string {
		$code    = trim( (string) ( ( (array) $ad['unit'] )['code'] ?? '' ), '/' );
		$network = (string) Networks::get( 'gam' )['network_code'];

		return $code === '' || $network === '' ? '' : '/' . $network . '/' . $code;
	}

	/**
	 * Network slot markup.
	 *
	 * @param array<string, mixed> $ad Ad.
	 */
	private static function network( array $ad ): string {
		$amp = Amp::unit( $ad );

		if ( $amp !== '' ) {
			return $amp;
		}

		$unit = (array) $ad['unit'];
		$n    = ++self::$slot;

		switch ( $ad['network'] ) {
			case 'gam':
				$path = self::gam_path( $ad );

				if ( $path === '' ) {
					return '';
				}

				$sizes = array_map( static fn ( array $s ): string => $s[0] . 'x' . $s[1], self::unit_sizes( $ad ) );

				if ( str_contains( strtolower( (string) ( $unit['sizes'] ?? '' ) ), 'fluid' ) ) {
					$sizes[] = 'fluid';
				}

				return sprintf(
					'<div class="aegis-ad__slot" id="aegis-gam-%1$d" data-network="gam" data-unit="%2$s" data-sizes="%3$s" data-keys="%4$s"></div>',
					$n,
					esc_attr( $path ),
					esc_attr( implode( ',', $sizes ) ),
					esc_attr( str_replace( "\n", '|', (string) ( $ad['gam_keys'] ?? '' ) ) )
				);

			case 'adsense':
				$client = (string) Networks::get( 'adsense' )['publisher_id'];
				$slot   = preg_replace( '/\D/', '', (string) ( $unit['slot'] ?? '' ) );
				$format = (string) ( $unit['format'] ?? 'auto' );

				if ( $client === '' || $slot === '' ) {
					return '';
				}

				$dims  = Ad::dimensions( (string) $ad['size'] );
				$style = $format === 'fixed' && $dims ? sprintf( 'display:inline-block;width:%dpx;height:%dpx', $dims[0], $dims[1] ) : 'display:block';
				$extra = '';

				if ( $format === 'auto' ) {
					$extra = ' data-ad-format="auto" data-full-width-responsive="true"';
				} elseif ( $format === 'fluid' ) {
					$extra = ' data-ad-format="fluid"' . ( ! empty( $unit['layout_key'] ) ? ' data-ad-layout-key="' . esc_attr( (string) $unit['layout_key'] ) . '"' : ' data-ad-layout="in-article"' );
				} elseif ( $format === 'autorelaxed' ) {
					$extra = ' data-ad-format="autorelaxed"';
				}

				return sprintf(
					'<ins class="adsbygoogle aegis-ad__slot" data-network="adsense" style="%1$s" data-ad-client="%2$s" data-ad-slot="%3$s"%4$s></ins>',
					esc_attr( $style ),
					esc_attr( $client ),
					esc_attr( $slot ),
					$extra
				);

			case 'medianet':
				$crid = preg_replace( '/\D/', '', (string) ( $unit['crid'] ?? '' ) );
				$dims = Ad::slot_dimensions( $ad );

				return $crid === '' ? '' : sprintf(
					'<div class="aegis-ad__slot" id="aegis-mnet-%1$d" data-network="medianet" data-crid="%2$s" data-size="%3$s"></div>',
					$n,
					esc_attr( $crid ),
					esc_attr( $dims[0] . 'x' . $dims[1] )
				);

			case 'ezoic':
				$placeholder = absint( $unit['placeholder'] ?? 0 );

				return $placeholder ? sprintf( '<div class="aegis-ad__slot" id="ezoic-pub-ad-placeholder-%1$d" data-network="ezoic" data-placeholder="%1$d"></div>', $placeholder ) : '';

			case 'broadstreet':
				$zone = absint( $unit['zone'] ?? 0 );

				return $zone ? sprintf( '<div class="aegis-ad__slot" data-network="broadstreet" data-zone="%d"></div>', $zone ) : '';
		}

		/**
		 * Markup for a unit of a network added with the `aegis_ads_networks` filter.
		 *
		 * @param string               $html Markup.
		 * @param array<string, mixed> $ad   Ad.
		 */
		return (string) apply_filters( 'aegis_ads_network_unit_html', '', $ad );
	}

	/**
	 * Admin preview of a creative (the block editor and the Aegis Ads app).
	 * Network slots show a labeled box, since their scripts only run on the site.
	 *
	 * @param array<string, mixed> $ad Ad.
	 */
	public static function preview( array $ad ): string {
		if ( $ad['type'] === 'network' ) {
			$networks = Networks::definitions();
			$label    = (string) ( $networks[ $ad['network'] ]['label'] ?? __( 'Network', 'aegis-ads' ) );

			return '<div class="aegis-ad__preview">' . esc_html( $label ) . ( $ad['size'] !== '' ? ' · ' . esc_html( str_replace( 'x', '×', (string) $ad['size'] ) ) : '' ) . '</div>';
		}

		return self::creative( $ad );
	}

	/**
	 * Placeholder shown to site managers where a slot has no ad yet.
	 *
	 * @param string $size  Size ("728x90" or "").
	 * @param string $label Label.
	 */
	public static function placeholder( string $size, string $label = '' ): string {
		$dims  = Ad::dimensions( $size );
		$style = $dims ? sprintf( ' style="--aegis-ad-w:%dpx;--aegis-ad-h:%dpx"', $dims[0], $dims[1] ) : '';
		$text  = $label !== '' ? $label : __( 'Ad slot', 'aegis-ads' );

		if ( $dims ) {
			$text .= ' · ' . $dims[0] . '×' . $dims[1];
		}

		return '<div class="aegis-ad-placeholder"' . $style . '><span>' . esc_html( $text ) . '</span></div>';
	}

	/**
	 * Comma-separated IDs as integers.
	 *
	 * @param string $csv Comma-separated IDs.
	 * @return list<int>
	 */
	public static function ids( string $csv ): array {
		return array_values( array_filter( array_map( 'absint', explode( ',', $csv ) ) ) );
	}
}
