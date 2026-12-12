<?php
/**
 * Puts placements on the page.
 *
 * @package Aegis\Ads\Placements
 */

declare( strict_types=1 );

namespace Aegis\Ads\Placements;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Aegis\Ads\Ads\Ad;
use Aegis\Ads\Ads\PostType;
use Aegis\Ads\Ads\Renderer;
use Aegis\Ads\Frontend\Assets;
use Aegis\Ads\Frontend\Suppression;
use Aegis\Ads\Plugin;
use WP_Block;
use function add_action;
use function add_filter;
use function absint;
use function apply_filters;
use function array_filter;
use function array_map;
use function count;
use function explode;
use function function_exists;
use function get_current_user_id;
use function get_locale;
use function has_filter;
use function esc_attr;
use function esc_attr__;
use function esc_url;
use function floor;
use function is_array;
use function max;
use function has_term;
use function in_array;
use function in_the_loop;
use function is_404;
use function is_archive;
use function is_front_page;
use function is_home;
use function is_search;
use function min;
use function preg_match_all;
use function sanitize_key;
use function sprintf;
use function str_starts_with;
use function str_word_count;
use function strtolower;
use function substr;
use function wp_get_attachment_image_url;
use function wp_strip_all_tags;


/**
 * Hooks enabled placements in once the main query is known.
 */
final class Engine {

	/**
	 * Ad types that need no script, the only ones placed in feeds and excerpts.
	 */
	private const SCRIPTLESS = array( 'image', 'text', 'block' );

	/**
	 * Elements without a closing tag.
	 */
	private const VOID = array( 'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr' );

	/**
	 * Overlay placements to print in the footer.
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $overlays = array();

	/**
	 * In-content placements already used on this request.
	 *
	 * @var array<string, true>
	 */
	private array $done = array();

	/**
	 * Register hooks.
	 */
	public function init(): void {
		add_action( 'wp', array( $this, 'attach' ) );
	}

	/**
	 * Attach each enabled placement to its location.
	 */
	public function attach(): void {
		if ( is_admin() ) {
			return;
		}

		foreach ( Placements::all() as $placement ) {
			if ( $placement['enabled'] !== '1' || $placement['ad'] === '' ) {
				continue;
			}

			switch ( $placement['type'] ) {
				case 'hook':
					if ( Placements::hook_allowed( (string) $placement['hook'] ) ) {
						add_action(
							$placement['hook'],
							function () use ( $placement ): void {
								echo $this->markup( $placement ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built and escaped by the renderer.
							}
						);
					}
					break;

				case 'content':
				case 'parallax':
					add_filter( 'the_content', fn ( string $content ): string => $this->content( $content, $placement ), 20 );
					break;

				case 'slider':
				case 'grid':
					if ( Placements::hook_allowed( (string) $placement['hook'] ) ) {
						add_action(
							$placement['hook'],
							function () use ( $placement ): void {
								echo $this->showcase( $placement ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built and escaped by the renderer.
							}
						);
					}
					break;

				case 'selector':
					if ( $placement['selector'] !== '' ) {
						$this->selectors[] = $placement;
					}
					break;

				case 'archive':
					add_filter( 'render_block_core/post-template', fn ( string $html, array $block, $instance = null ): string => $this->feed( $html, $placement, $instance ), 10, 3 );
					break;

				case 'excerpt':
					add_filter( 'render_block_core/post-excerpt', fn ( string $html ): string => $this->excerpt( $html, $placement ) );
					add_filter( 'the_excerpt', fn ( string $html ): string => $this->excerpt( $html, $placement ) );
					break;

				case 'rss':
					add_filter( 'the_content_feed', fn ( string $content ): string => $this->rss( $content, $placement ) );
					break;

				default:
					$this->overlays[] = $placement;
			}
		}

		if ( $this->overlays ) {
			add_action( 'wp_footer', array( $this, 'print_overlays' ), 5 );
		}

		if ( $this->selectors ) {
			add_action( 'wp_footer', array( $this, 'print_selectors' ), 4 );
		}
	}

	/**
	 * Whether a placement's targeting matches this request.
	 *
	 * @param array<string, mixed> $placement Placement.
	 */
	private static function matches( array $placement ): bool {
		return self::mismatch( $placement ) === '';
	}

	/**
	 * Why a placement's targeting does not match this request, as a short code, or '' when it matches.
	 *
	 * @param array<string, mixed> $placement Placement.
	 */
	public static function mismatch( array $placement ): string {
		$t = (array) $placement['targeting'];

		if ( $t['users'] === 'logged-in' && ! is_user_logged_in() ) {
			return 'users';
		}

		if ( $t['users'] === 'logged-out' && is_user_logged_in() ) {
			return 'users';
		}

		if ( $t['page_types'] ) {
			$current = array_keys(
				array_filter(
					array(
						'front'    => is_front_page(),
						'home'     => is_home(),
						'singular' => is_singular(),
						'archive'  => is_archive(),
						'search'   => is_search(),
						'404'      => is_404(),
					)
				)
			);

			if ( ! array_intersect( $current, $t['page_types'] ) ) {
				return 'page_type';
			}
		}

		// A feed item is not the queried object; the post being printed is.
		$id = is_singular() ? (int) get_queried_object_id() : ( is_feed() ? (int) get_the_ID() : 0 );

		if ( $t['post_types'] && $id && ! in_array( (string) get_post_type( $id ), $t['post_types'], true ) ) {
			return 'post_type';
		}

		if ( $id && in_array( $id, Renderer::ids( (string) $t['exclude_posts'] ), true ) ) {
			return 'excluded_post';
		}

		if ( $id && self::placement_hidden_on_post( $id, (string) $placement['id'] ) ) {
			return 'hidden_on_post';
		}

		$include = Renderer::ids( (string) $t['terms'] );
		$exclude = Renderer::ids( (string) $t['exclude_terms'] );

		if ( $include && ! self::in_terms( $include, $id ) ) {
			return 'terms';
		}

		if ( $exclude && self::in_terms( $exclude, $id ) ) {
			return 'excluded_terms';
		}

		if ( ! self::language_matches( (string) ( $t['languages'] ?? '' ) ) || ! self::membership_matches( (string) ( $t['membership'] ?? '' ) ) ) {
			return 'language_membership';
		}

		/**
		 * Filters whether a placement shows here (Aegis Pro adds Visibility Presets and countries).
		 *
		 * @param bool                 $matches   Whether the placement matches.
		 * @param array<string, mixed> $placement Placement.
		 */
		return (bool) apply_filters( 'aegis_ads_placement_matches', true, $placement ) ? '' : 'filter';
	}

	/**
	 * Whether this post hides one automatic placement. Ad Slot blocks are unaffected.
	 *
	 * @param int    $post_id      Post ID.
	 * @param string $placement_id Placement ID.
	 */
	private static function placement_hidden_on_post( int $post_id, string $placement_id ): bool {
		$hidden = get_post_meta( $post_id, PostType::SUPPRESS_PLACEMENTS_META, true );

		return is_array( $hidden ) && in_array( $placement_id, $hidden, true );
	}

	/**
	 * Whether the post, or the archive being viewed, has one of the terms.
	 *
	 * @param list<int> $terms   Term IDs.
	 * @param int       $post_id Post ID, or 0 on archives.
	 */
	private static function in_terms( array $terms, int $post_id ): bool {
		if ( $post_id ) {
			foreach ( get_object_taxonomies( (string) get_post_type( $post_id ) ) as $taxonomy ) {
				if ( has_term( $terms, $taxonomy, $post_id ) ) {
					return true;
				}
			}

			return false;
		}

		return ( is_category() || is_tag() || is_tax() ) && in_array( (int) get_queried_object_id(), $terms, true );
	}

	/**
	 * Site language from WPML, Polylang, or the site locale. An empty list allows every language.
	 *
	 * @param string $languages Comma-separated codes, such as en, es.
	 */
	private static function language_matches( string $languages ): bool {
		$codes = array_filter( array_map( 'trim', explode( ',', strtolower( $languages ) ) ) );

		if ( ! $codes ) {
			return true;
		}

		$current = '';

		if ( has_filter( 'wpml_current_language' ) ) {
			// WPML's own filter, read here to match its current language.
			$current = (string) apply_filters( 'wpml_current_language', null ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		} elseif ( function_exists( 'pll_current_language' ) ) {
			$current = (string) pll_current_language( 'slug' );
		}

		if ( $current === '' ) {
			$current = strtolower( substr( (string) get_locale(), 0, 2 ) );
		}

		return in_array( $current, $codes, true );
	}

	/**
	 * Membership plugin rule. With no membership plugin, a member rule matches nobody.
	 *
	 * @param string $rule '', member, or guest.
	 */
	private static function membership_matches( string $rule ): bool {
		if ( $rule === '' ) {
			return true;
		}

		$member = false;

		if ( function_exists( 'wc_memberships_is_user_active_member' ) && is_user_logged_in() ) {
			$member = (bool) wc_memberships_is_user_active_member();
		} elseif ( function_exists( 'pmpro_hasMembershipLevel' ) ) {
			$member = (bool) pmpro_hasMembershipLevel();
		} elseif ( class_exists( '\MeprUtils' ) && method_exists( '\MeprUtils', 'is_user_active' ) && is_user_logged_in() ) {
			$member = (bool) \MeprUtils::is_user_active( get_current_user_id() );
		}

		return $rule === 'member' ? $member : ! $member;
	}

	/**
	 * Ad markup for a placement, or ''.
	 *
	 * @param array<string, mixed> $placement Placement.
	 * @param array<string, mixed> $extra     Extra wrapper options.
	 */
	private function markup( array $placement, array $extra = array() ): string {
		// A theme location can fire while a feed is built. Feeds have their own RSS placement.
		if ( is_feed() || ! Suppression::ads_allowed() || ! self::matches( $placement ) ) {
			return '';
		}

		$classes = array_merge(
			array( 'aegis-ad--placement-' . $placement['type'] ),
			$this->hide_classes( $placement )
		);

		return Renderer::for_reference(
			(string) $placement['ad'],
			(string) $placement['id'],
			array_merge(
				array(
					'classes'    => $classes,
					'align'      => $placement['align'] === 'center' ? '' : $placement['align'],
					'label'      => $placement['label'],
					'label_text' => $placement['label_text'],
					'margin'     => (string) ( $placement['margin'] ?? '' ),
					'gam_keys'   => (string) ( $placement['targeting']['gam_keys'] ?? '' ),
				),
				$extra
			)
		);
	}

	/**
	 * Placements that put an ad next to an element chosen by CSS selector.
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $selectors = array();

	/**
	 * Print each selector placement's ad in a hidden holder. ads.js moves the ad next to the element before it
	 * starts any ad, and drops the holder when the element is not on the page, so the ad is never counted.
	 */
	public function print_selectors(): void {
		foreach ( $this->selectors as $placement ) {
			$html = $this->markup( $placement );

			if ( $html === '' ) {
				continue;
			}

			printf(
				'<div class="aegis-ad-queue" hidden data-selector="%1$s" data-position="%2$s" data-occurrence="%3$d">%4$s</div>' . "\n",
				esc_attr( (string) $placement['selector'] ),
				esc_attr( (string) $placement['position'] ),
				(int) $placement['occurrence'],
				$html // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built and escaped by the renderer.
			);
		}
	}

	/**
	 * Top-level elements of an HTML fragment: [name, start, end] for each, in order.
	 *
	 * Counting rule, shared with assets/js/placer.js (keep the two in step): only the direct children of the
	 * post content count, plus the children of one wrapper when the content is a single div, section, article
	 * or main with no paragraph at its top level (see content_elements()). Paragraphs are p; headings are
	 * h2 to h4; images are figure or a bare top-level img, so an img inside a figure is not counted twice.
	 * Elements nested in groups, columns, or quotes are not counted, so ads never land inside another block.
	 *
	 * @param string $html Markup.
	 * @return list<array{0: string, 1: int, 2: int}>
	 */
	public static function top_level( string $html ): array {
		preg_match_all( '#<(/?)([a-zA-Z][a-zA-Z0-9-]*)\b[^>]*?(/?)>|<!--.*?-->#s', $html, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );

		$out   = array();
		$depth = 0;
		$open  = null;
		$skip  = '';

		foreach ( $tags as $tag ) {
			if ( ! isset( $tag[2] ) ) {
				continue;
			}

			$name    = strtolower( $tag[2][0] );
			$closing = $tag[1][0] === '/';
			$offset  = (int) $tag[0][1];
			$end     = $offset + strlen( $tag[0][0] );

			if ( $skip !== '' ) {
				if ( $closing && $name === $skip ) {
					$skip = '';
					--$depth;
					if ( $depth === 0 && $open ) {
						$out[] = array( $open[0], $open[1], $end );
						$open  = null;
					}
				}
				continue;
			}

			if ( ! $closing && ( in_array( $name, self::VOID, true ) || $tag[3][0] === '/' ) ) {
				if ( $depth === 0 ) {
					$out[] = array( $name, $offset, $end );
				}
				continue;
			}

			if ( $closing ) {
				$depth = max( 0, $depth - 1 );

				if ( $depth === 0 && $open ) {
					$out[] = array( $open[0], $open[1], $end );
					$open  = null;
				}
				continue;
			}

			if ( $depth === 0 ) {
				$open = array( $name, $offset );
			}

			++$depth;

			if ( in_array( $name, array( 'script', 'style', 'textarea' ), true ) ) {
				$skip = $name;
			}
		}

		return $out;
	}

	/**
	 * Elements where in-content ads may go: the top level, or inside a single wrapper
	 * (content wrapped in one Group block), with offsets relative to the whole content.
	 *
	 * @param string $content Post content.
	 * @return list<array{0: string, 1: int, 2: int}>
	 */
	public static function content_elements( string $content ): array {
		$elements = self::top_level( $content );
		$base     = 0;

		for ( $depth = 0; $depth < 3; $depth++ ) {
			$has_text = (bool) array_filter( $elements, static fn ( array $e ): bool => $e[0] === 'p' );

			if ( $has_text || count( $elements ) !== 1 || ! in_array( $elements[0][0], array( 'div', 'section', 'article', 'main' ), true ) ) {
				break;
			}

			$open_end = strpos( $content, '>', $elements[0][1] ) + 1;
			$close    = strrpos( substr( $content, 0, $elements[0][2] ), '</' );
			$inner    = substr( $content, $open_end, $close - $open_end );
			$base     = $open_end;
			$elements = array_map(
				static fn ( array $e ): array => array( $e[0], $e[1] + $base, $e[2] + $base ),
				self::top_level( $inner )
			);
			// Later iterations work on the inner string, so keep absolute offsets from here on.
			$content = str_repeat( ' ', $base ) . $inner;
		}

		return $elements;
	}

	/**
	 * In-content placement.
	 *
	 * @param string               $content   Post content.
	 * @param array<string, mixed> $placement Placement.
	 */
	private function content( string $content, array $placement ): string {
		if ( is_feed() || ! is_singular() || doing_filter( 'get_the_excerpt' ) || isset( $this->done[ $placement['id'] ] ) ) {
			return $content;
		}

		if ( (int) get_the_ID() !== (int) get_queried_object_id() ) {
			return $content;
		}

		$elements   = self::content_elements( $content );
		$paragraphs = array_values( array_filter( $elements, static fn ( array $e ): bool => $e[0] === 'p' ) );
		$words      = str_word_count( wp_strip_all_tags( $content ) );

		if ( (int) ( $placement['min_words'] ?? 0 ) > 0 && $words < (int) $placement['min_words'] ) {
			return $content;
		}

		if ( ( $placement['random'] ?? '0' ) === '1' && $placement['position'] === 'after_paragraph' && $paragraphs ) {
			$placement['paragraph'] = wp_rand( 1, count( $paragraphs ) );
		}

		if ( count( $paragraphs ) < (int) $placement['min_paragraphs'] && ! in_array( $placement['position'], array( 'before', 'after' ), true ) ) {
			return $content;
		}

		$this->done[ $placement['id'] ] = true;

		// Built only once a spot exists: building claims a "once" ad, which a missing spot must not use up.
		$build = fn (): string => $placement['type'] === 'parallax' ? $this->parallax( $placement ) : $this->markup( $placement );

		if ( $placement['position'] === 'before' ) {
			return $build() . $content;
		}

		if ( $placement['position'] === 'after' ) {
			return $content . $build();
		}

		$offsets = array();

		switch ( $placement['position'] ) {
			case 'after_paragraph':
				$index  = self::clear_paragraph( $paragraphs, $elements, (int) $placement['paragraph'] - 1, (string) $placement['clearance'] );
				$target = $index >= 0 ? $paragraphs[ $index ] : null;
				if ( $target ) {
					$offsets[] = $target[2];
				}
				break;

			case 'every':
				$every = max( 1, (int) $placement['every'] );
				$max   = max( 1, (int) $placement['max'] );

				$total = count( $paragraphs );

				for ( $i = $every; $i <= $total; $i += $every ) {
					if ( count( $offsets ) >= $max ) {
						break;
					}
					$index = self::clear_paragraph( $paragraphs, $elements, $i - 1, (string) $placement['clearance'] );

					if ( $index >= 0 ) {
						$offsets[] = $paragraphs[ $index ][2];
					}
				}

				$offsets = array_values( array_unique( $offsets ) );
				break;

			case 'middle':
				$index  = self::clear_paragraph( $paragraphs, $elements, (int) floor( ( count( $paragraphs ) - 1 ) / 2 ), (string) $placement['clearance'] );
				$target = $index >= 0 ? $paragraphs[ $index ] : null;
				if ( $target ) {
					$offsets[] = $target[2];
				}
				break;

			case 'before_heading':
				$headings = array_values( array_filter( $elements, static fn ( array $e ): bool => (bool) preg_match( '/^h[2-4]$/', $e[0] ) ) );
				$target   = $headings[ (int) $placement['paragraph'] - 1 ] ?? null;
				if ( $target ) {
					$offsets[] = $target[1];
				}
				break;

			case 'after_image':
				$images = array_values( array_filter( $elements, static fn ( array $e ): bool => in_array( $e[0], array( 'figure', 'img' ), true ) ) );
				$target = $images[ (int) $placement['paragraph'] - 1 ] ?? null;
				if ( $target ) {
					$offsets[] = $target[2];
				}
				break;
		}

		if ( ! $offsets ) {
			return $content;
		}

		// Built from the first spot down, so a "once" ad lands in the first one. Each spot renders its own slot.
		sort( $offsets );

		$html = array();

		foreach ( $offsets as $offset ) {
			$html[ $offset ] = $build();
		}

		// Insert from the end so earlier offsets stay valid.
		foreach ( array_reverse( $offsets ) as $offset ) {
			$content = substr( $content, 0, $offset ) . $html[ $offset ] . substr( $content, $offset );
		}

		return $content;
	}

	/**
	 * The paragraph to put an ad after, honouring a clearance rule. The wanted paragraph is used when it is clear;
	 * otherwise the nearest clear one after it, then before it. Returns -1 when there is no paragraph at all, or
	 * none that is clear.
	 *
	 * A spot is not clear when, under `headings`, a heading comes straight after it, and under `images`, an image
	 * comes straight before or after it. `both` applies the two, and `off` accepts any paragraph.
	 *
	 * @param list<array{0: string, 1: int, 2: int}> $paragraphs Paragraph elements, in order.
	 * @param list<array{0: string, 1: int, 2: int}> $elements   Every counted element, in order.
	 * @param int                                    $wanted     Zero-based index of the wanted paragraph.
	 * @param string                                 $mode       off, headings, images, or both.
	 */
	public static function clear_paragraph( array $paragraphs, array $elements, int $wanted, string $mode ): int {
		if ( ! isset( $paragraphs[ $wanted ] ) ) {
			return -1;
		}

		if ( $mode === 'off' || $mode === '' ) {
			return $wanted;
		}

		$order = array();
		$total = count( $paragraphs );

		for ( $i = $wanted; $i < $total; ++$i ) {
			$order[] = $i;
		}

		for ( $i = $wanted - 1; $i >= 0; --$i ) {
			$order[] = $i;
		}

		foreach ( $order as $i ) {
			if ( self::spot_is_clear( $elements, (int) $paragraphs[ $i ][2], $mode ) ) {
				return $i;
			}
		}

		return -1;
	}

	/**
	 * Whether an ad at this offset keeps clear of headings and images next to it.
	 *
	 * @param list<array{0: string, 1: int, 2: int}> $elements Every counted element, in order.
	 * @param int                                    $offset   Where the ad would go: the end of an element.
	 * @param string                                 $mode     headings, images, or both.
	 */
	private static function spot_is_clear( array $elements, int $offset, string $mode ): bool {
		$before = null;
		$after  = null;

		foreach ( $elements as $element ) {
			if ( $element[2] === $offset ) {
				$before = $element[0];
			} elseif ( $element[1] >= $offset && $after === null ) {
				$after = $element[0];
			}
		}

		$image = static fn ( ?string $name ): bool => in_array( $name, array( 'figure', 'img' ), true );

		if ( in_array( $mode, array( 'headings', 'both' ), true ) && $after !== null && preg_match( '/^h[1-6]$/', $after ) ) {
			return false;
		}

		if ( in_array( $mode, array( 'images', 'both' ), true ) && ( $image( $before ) || $image( $after ) ) ) {
			return false;
		}

		return true;
	}

	/**
	 * In-feed placement: a list item between posts in a Query Loop.
	 *
	 * @param string               $html      Post template markup.
	 * @param array<string, mixed> $placement Placement.
	 * @param WP_Block|null|mixed  $instance  Block instance.
	 */
	private function feed( string $html, array $placement, $instance ): string {
		if ( is_singular() || is_feed() ) {
			return $html;
		}

		$inherit = $instance instanceof WP_Block && ! empty( $instance->context['query']['inherit'] );

		if ( $placement['loops'] === 'main' && ! $inherit ) {
			return $html;
		}

		// The list itself is the only top-level element; its items are one level down.
		$list = self::top_level( $html );

		if ( count( $list ) !== 1 || ! in_array( $list[0][0], array( 'ul', 'ol', 'div' ), true ) ) {
			return $html;
		}

		$open_end = strpos( $html, '>', $list[0][1] ) + 1;
		$close    = strrpos( $html, '</' );
		$inner    = substr( $html, $open_end, $close - $open_end );
		$items    = array_values( array_filter( self::top_level( $inner ), static fn ( array $e ): bool => $e[0] === 'li' ) );
		$every    = max( 1, (int) $placement['every'] );
		$max      = max( 1, (int) $placement['max'] );
		$offsets  = array();

		$total = count( $items );

		for ( $i = $every; $i <= $total; $i += $every ) {
			if ( count( $offsets ) >= $max ) {
				break;
			}
			if ( $i < $total ) {
				$offsets[] = $items[ $i - 1 ][2];
			}
		}

		rsort( $offsets );

		foreach ( $offsets as $offset ) {
			$ad = $this->markup( $placement, array( 'classes' => array( 'aegis-ad--placement-archive' ) ) );

			if ( $ad !== '' ) {
				$inner = substr( $inner, 0, $offset ) . '<li class="wp-block-post aegis-ad-feed-item">' . $ad . '</li>' . substr( $inner, $offset );
			}
		}

		return substr( $html, 0, $open_end ) . $inner . substr( $html, $close );
	}

	/**
	 * RSS placement: own ads only (feed readers do not run ad scripts).
	 *
	 * @param string               $content   Feed item content.
	 * @param array<string, mixed> $placement Placement.
	 */
	private function rss( string $content, array $placement ): string {
		$ref = (string) $placement['ad'];

		if ( ! str_starts_with( $ref, 'ad:' ) ) {
			return $content;
		}

		if ( ! Suppression::ads_allowed() || ! Suppression::post_allows( (int) get_the_ID() ) || ! self::matches( $placement ) ) {
			return $content;
		}

		$ad = Ad::get( absint( substr( $ref, 3 ) ) );

		if ( ! $ad ) {
			return $content;
		}

		$stack  = array();
		$picked = Renderer::choose( $ad, true, $stack );

		if ( ! $picked || ! in_array( $picked['ad']['type'], self::SCRIPTLESS, true ) ) {
			return $content;
		}

		Renderer::claim( $picked['ad'] );

		$html = '<div class="aegis-ad">' . $picked['creative'] . '</div>';

		if ( $placement['position'] === 'before' ) {
			return $html . $content;
		}

		if ( $placement['position'] === 'after_paragraph' ) {
			$paragraphs = array_values( array_filter( self::top_level( $content ), static fn ( array $e ): bool => $e[0] === 'p' ) );
			$target     = $paragraphs[ (int) $placement['paragraph'] - 1 ] ?? null;

			if ( $target ) {
				return substr( $content, 0, $target[2] ) . $html . substr( $content, $target[2] );
			}
		}

		return $content . $html;
	}

	/**
	 * Ads started so far per excerpt placement, and how many excerpts went by.
	 *
	 * @var array<string, array{seen: int, shown: int}>
	 */
	private array $excerpts = array();

	/**
	 * Excerpt placement: an ad before or after every few excerpts in lists. Your own image, text and block ads
	 * only, because themes often strip scripts from excerpts.
	 *
	 * @param string               $html      Excerpt markup.
	 * @param array<string, mixed> $placement Placement.
	 */
	private function excerpt( string $html, array $placement ): string {
		if ( is_feed() || is_singular() || ! in_the_loop() ) {
			return $html;
		}

		$id = (string) $placement['id'];

		if ( ! Suppression::ads_allowed() || ! Suppression::post_allows( (int) get_the_ID() ) || ! self::matches( $placement ) ) {
			return $html;
		}

		$ref = (string) $placement['ad'];
		$ad  = str_starts_with( $ref, 'ad:' ) ? Ad::get( absint( substr( $ref, 3 ) ) ) : null;

		if ( ! $ad || ! in_array( $ad['type'], self::SCRIPTLESS, true ) ) {
			return $html;
		}

		$state = $this->excerpts[ $id ] ?? array(
			'seen'  => 0,
			'shown' => 0,
		);
		++$state['seen'];

		if ( $state['seen'] % max( 1, (int) $placement['every'] ) !== 0 || $state['shown'] >= max( 1, (int) $placement['max'] ) ) {
			$this->excerpts[ $id ] = $state;
			return $html;
		}

		$ad_html = $this->markup( $placement );

		if ( $ad_html !== '' ) {
			++$state['shown'];
		}

		$this->excerpts[ $id ] = $state;

		return $placement['position'] === 'before' ? $ad_html . $html : $html . $ad_html;
	}

	/**
	 * Classes that hide a placement on the devices it does not target.
	 *
	 * @param array<string, mixed> $placement Placement.
	 * @return list<string>
	 */
	private function hide_classes( array $placement ): array {
		$classes = array();
		$devices = (array) $placement['targeting']['devices'];

		if ( $devices && count( $devices ) < 3 ) {
			foreach ( array_diff( array( 'desktop', 'tablet', 'mobile' ), $devices ) as $hidden ) {
				$classes[] = 'aegis-ad--hide-' . $hidden;
			}
		}

		return $classes;
	}

	/**
	 * Ads assigned to a placement. A group lists every member, in group order.
	 *
	 * @param array<string, mixed> $placement Placement.
	 * @return list<array<string, mixed>>
	 */
	private function assigned_ads( array $placement ): array {
		$ref = (string) $placement['ad'];
		$ads = array();

		if ( str_starts_with( $ref, 'group:' ) ) {
			if ( ! Plugin::can( 'groups' ) ) {
				return $ads;
			}

			$group = \Aegis\Ads\Ads\GroupStore::get( sanitize_key( substr( $ref, 6 ) ) );

			if ( $group ) {
				foreach ( $group['ads'] as $item ) {
					$ad = Ad::get( (int) $item['id'] );

					if ( $ad ) {
						$ads[] = $ad;
					}
				}
			}

			return $ads;
		}

		if ( str_starts_with( $ref, 'ad:' ) ) {
			$ad = Ad::get( absint( substr( $ref, 3 ) ) );

			if ( $ad ) {
				$ads[] = $ad;
			}
		}

		return $ads;
	}

	/**
	 * Slider or grid at a theme location.
	 *
	 * A single ad is one slide or one cell. A group shows every deliverable member
	 * at once, instead of rotating one of them.
	 *
	 * @param array<string, mixed> $placement Placement.
	 */
	private function showcase( array $placement ): string {
		if ( is_feed() || ! Suppression::ads_allowed() || ! self::matches( $placement ) ) {
			return '';
		}

		$context = array(
			'align'      => $placement['align'] === 'center' ? '' : $placement['align'],
			'label'      => $placement['label'],
			'label_text' => $placement['label_text'],
			'classes'    => array( 'aegis-ad--placement-' . $placement['type'] ),
		);
		$slides  = array();

		foreach ( $this->assigned_ads( $placement ) as $ad ) {
			$markup = Renderer::render( $ad, (string) $placement['id'], $context );

			if ( $markup !== '' ) {
				$slides[] = $markup;
			}
		}

		if ( ! $slides ) {
			return '';
		}

		$classes = array_merge( array( 'aegis-' . $placement['type'] ), $this->hide_classes( $placement ) );

		if ( $placement['type'] === 'grid' ) {
			return sprintf(
				'<div class="%1$s" style="--aegis-grid-columns:%2$d">%3$s</div>',
				esc_attr( implode( ' ', $classes ) ),
				min( 4, max( 2, (int) $placement['columns'] ) ),
				implode( '', $slides ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- each slide is escaped by the renderer.
			);
		}

		$frames = '';

		foreach ( $slides as $index => $slide ) {
			$frames .= '<div class="aegis-slider__slide"' . ( $index === 0 ? '' : ' hidden' ) . '>' . $slide . '</div>';
		}

		$nav = '';

		if ( count( $slides ) > 1 ) {
			$nav = sprintf(
				'<div class="aegis-slider__nav"><button type="button" class="aegis-slider__prev" aria-label="%1$s"><svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path d="m14.5 6.5-5 5 5 5" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></button><div class="aegis-slider__dots"></div><button type="button" class="aegis-slider__pause" aria-label="%3$s" data-pause="%3$s" data-play="%4$s"><svg class="aegis-slider__icon-pause" viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path d="M8 6h2.5v12H8zM13.5 6H16v12h-2.5z" fill="currentColor"/></svg><svg class="aegis-slider__icon-play" viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path d="m9 6 9 6-9 6z" fill="currentColor"/></svg></button><button type="button" class="aegis-slider__next" aria-label="%2$s"><svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path d="m9.5 6.5 5 5-5 5" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></button></div>',
				esc_attr__( 'Previous slide', 'aegis-ads' ),
				esc_attr__( 'Next slide', 'aegis-ads' ),
				esc_attr__( 'Pause slides', 'aegis-ads' ),
				esc_attr__( 'Play slides', 'aegis-ads' )
			);
		}

		return sprintf(
			'<div class="%1$s" data-interval="%2$d">%3$s%4$s</div>',
			esc_attr( implode( ' ', $classes ) ),
			min( 30, max( 3, (int) $placement['delay'] ) ),
			$frames, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- slides are escaped by the renderer.
			$nav // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		);
	}

	/**
	 * Parallax window around one ad.
	 *
	 * @param array<string, mixed> $placement Placement.
	 */
	private function parallax( array $placement ): string {
		$ad = $this->markup( $placement );

		if ( $ad === '' ) {
			return '';
		}

		$classes = array_merge( array( 'aegis-parallax' ), $this->hide_classes( $placement ) );

		return sprintf(
			'<div class="%1$s" style="height:%2$dpx" data-speed="%3$d"><div class="aegis-parallax__layer">%4$s</div></div>',
			esc_attr( implode( ' ', $classes ) ),
			min( 800, max( 160, (int) $placement['height'] ) ),
			min( 80, max( 10, (int) $placement['speed'] ) ),
			$ad // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by the renderer.
		);
	}

	/**
	 * Full-page image wallpaper. Empty unless the assignment includes an image ad.
	 *
	 * @param array<string, mixed> $placement Placement.
	 */
	private function skin( array $placement ): string {
		if ( ! Suppression::ads_allowed() || ! self::matches( $placement ) ) {
			return '';
		}

		$image = null;
		$stack = array();

		foreach ( $this->assigned_ads( $placement ) as $ad ) {
			$picked = Renderer::choose( $ad, true, $stack );

			if ( $picked && $picked['ad']['type'] === 'image' && $this->image_src( $picked['ad'] ) !== '' ) {
				$image = $picked['ad'];
				Renderer::claim( $image );
				break;
			}
		}

		if ( ! $image ) {
			return '';
		}

		Assets::need();

		$sides = '';

		if ( (string) $image['url'] !== '' ) {
			foreach ( array( 'left', 'right' ) as $side ) {
				$sides .= sprintf(
					'<a class="aegis-skin__side aegis-skin__side--%1$s" href="%2$s" rel="%3$s"%4$s aria-label="%5$s"></a>',
					esc_attr( $side ),
					esc_url( Renderer::href( $image ) ),
					esc_attr( Renderer::rel( $image ) ),
					( $image['new_tab'] ?? '' ) === '1' ? ' target="_blank"' : '',
					esc_attr__( 'Advertisement', 'aegis-ads' )
				);
			}
		}

		$classes = array_merge(
			array( 'aegis-overlay', 'aegis-overlay--skin' ),
			$this->hide_classes( $placement )
		);

		$ad = Renderer::wrap(
			$image,
			sprintf(
				'<img class="aegis-skin__image" src="%1$s" alt="%2$s">%3$s',
				esc_url( $this->image_src( $image ) ),
				esc_attr( (string) $image['alt'] ),
				$sides // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
			),
			(string) $placement['id'],
			array(
				'classes' => array( 'aegis-ad--placement-skin' ),
				'label'   => 'hide',
			)
		);

		return sprintf(
			'<div class="%1$s" data-overlay="skin" data-id="%2$s" data-frequency="%3$s" hidden>%4$s<button type="button" class="aegis-overlay__close" aria-label="%5$s"><svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path d="m13.06 12 6.47-6.47-1.06-1.06L12 10.94 5.53 4.47 4.47 5.53 10.94 12l-6.47 6.47 1.06 1.06L12 13.06l6.47 6.47 1.06-1.06L13.06 12Z" fill="currentColor"/></svg></button></div>',
			esc_attr( implode( ' ', $classes ) ),
			esc_attr( (string) $placement['id'] ),
			esc_attr( (string) $placement['frequency'] ),
			$ad, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built and escaped by the renderer.
			esc_attr__( 'Close', 'aegis-ads' )
		);
	}

	/**
	 * Full-size URL for an image ad.
	 *
	 * @param array<string, mixed> $ad Ad.
	 */
	private function image_src( array $ad ): string {
		if ( ( $ad['image_id'] ?? 0 ) ) {
			$src = wp_get_attachment_image_url( (int) $ad['image_id'], 'full' );

			if ( is_string( $src ) && $src !== '' ) {
				return $src;
			}
		}

		return (string) ( $ad['image_url'] ?? '' );
	}

	/**
	 * Overlay containers. ads.js decides when to open them.
	 */
	public function print_overlays(): void {
		foreach ( $this->overlays as $placement ) {
			if ( (string) $placement['type'] === 'skin' ) {
				echo $this->skin( $placement ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built and escaped in skin().
				continue;
			}

			$ad = $this->markup( $placement, array( 'align' => '' ) );

			if ( $ad === '' ) {
				continue;
			}

			$type = (string) $placement['type'];

			if ( $type === 'rails' ) {
				foreach ( array( 'left', 'right' ) as $side ) {
					printf(
						'<aside class="aegis-overlay aegis-overlay--rails aegis-overlay--%1$s" data-overlay="rails" aria-label="%2$s">%3$s</aside>',
						esc_attr( $side ),
						esc_attr__( 'Advertisement', 'aegis-ads' ),
						$side === 'left' ? $ad : $this->markup( $placement, array( 'align' => '' ) ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					);
				}
				continue;
			}

			printf(
				'<div class="aegis-overlay aegis-overlay--%1$s aegis-overlay--%2$s" data-overlay="%1$s" data-id="%3$s" data-delay="%4$d" data-frequency="%5$s" data-trigger="%6$s" data-scroll="%7$d"%8$s hidden><div class="aegis-overlay__box"><button type="button" class="aegis-overlay__close" aria-label="%9$s"><svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path d="m13.06 12 6.47-6.47-1.06-1.06L12 10.94 5.53 4.47 4.47 5.53 10.94 12l-6.47 6.47 1.06 1.06L12 13.06l6.47 6.47 1.06-1.06L13.06 12Z" fill="currentColor"/></svg></button>%10$s</div></div>',
				esc_attr( $type ),
				esc_attr( $placement['corner'] ),
				esc_attr( (string) $placement['id'] ),
				(int) $placement['delay'],
				esc_attr( (string) $placement['frequency'] ),
				esc_attr( (string) $placement['trigger'] ),
				(int) $placement['scroll'],
				$type === 'popup' ? ' role="dialog" aria-modal="true" aria-label="' . esc_attr__( 'Advertisement', 'aegis-ads' ) . '"' : '',
				esc_attr__( 'Close', 'aegis-ads' ),
				$ad // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built and escaped by the renderer.
			);
		}
	}
}
