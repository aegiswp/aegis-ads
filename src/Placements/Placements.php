<?php
/**
 * Placement storage and defaults.
 *
 * @package Aegis\Ads\Placements
 */

declare( strict_types=1 );

namespace Aegis\Ads\Placements;

use Aegis\Ads\Ads\Ad;
use function __;
use function absint;
use function array_key_exists;
use function array_values;
use function in_array;
use function is_array;
use function preg_match;
use function preg_replace;
use function sanitize_key;
use function sanitize_text_field;
use function strlen;
use function str_replace;
use function strtolower;
use function substr;
use function wp_generate_uuid4;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Placements say where an ad (or a group) shows and for whom. They live in one option.
 */
final class Placements {

	public const OPTION = 'aegis_ads_placements';

	/**
	 * Hooks a placement may not attach to. A placement echoes markup, so it needs an action that runs while the
	 * page is printed. These either run before any output (boot and request actions), fire for every hook
	 * (all), run after the page is done (shutdown), or are filters whose result is not echoed (the_content,
	 * the_title, the_excerpt, body_class, post_class). Other names, including saved ones, are accepted.
	 */
	private const BLOCKED_HOOKS = array(
		'all',
		'shutdown',
		'muplugins_loaded',
		'plugins_loaded',
		'setup_theme',
		'after_setup_theme',
		'init',
		'wp_loaded',
		'parse_request',
		'send_headers',
		'template_redirect',
		'wp',
		'pre_get_posts',
		'wp_enqueue_scripts',
		'admin_init',
		'rest_api_init',
		'the_content',
		'the_title',
		'the_excerpt',
		'body_class',
		'post_class',
	);

	/**
	 * Request cache.
	 *
	 * @var list<array<string, mixed>>|null
	 */
	private static ?array $cache = null;

	/**
	 * Placement types.
	 *
	 * @return array<string, array{label: string, icon: string, description: string, group: string}>
	 */
	public static function types(): array {
		return array(
			'hook'     => array(
				'label'       => __( 'Theme location', 'aegis-ads' ),
				'icon'        => 'layout',
				'description' => __( 'Before or after the header, footer, sidebar, or post content, or any Aegis hook.', 'aegis-ads' ),
				'group'       => 'page',
			),
			'content'  => array(
				'label'       => __( 'In content', 'aegis-ads' ),
				'icon'        => 'text-page',
				'description' => __( 'Inside articles: after a paragraph, every few paragraphs, or in the middle.', 'aegis-ads' ),
				'group'       => 'page',
			),
			'selector' => array(
				'label'       => __( 'By CSS selector', 'aegis-ads' ),
				'icon'        => 'admin-generic',
				'description' => __( 'Before or after any element on the page, picked with a CSS selector. For themes with no location for it.', 'aegis-ads' ),
				'group'       => 'page',
			),
			'archive'  => array(
				'label'       => __( 'In feed', 'aegis-ads' ),
				'icon'        => 'grid-view',
				'description' => __( 'Between posts in Query Loops on the blog, archives, and search.', 'aegis-ads' ),
				'group'       => 'page',
			),
			'sticky'   => array(
				'label'       => __( 'Sticky footer', 'aegis-ads' ),
				'icon'        => 'align-full-width',
				'description' => __( 'A bar fixed to the bottom of the screen, with a close button.', 'aegis-ads' ),
				'group'       => 'overlay',
			),
			'popup'    => array(
				'label'       => __( 'Popup', 'aegis-ads' ),
				'icon'        => 'external',
				'description' => __( 'A centered dialog after a delay, at most once per visit.', 'aegis-ads' ),
				'group'       => 'overlay',
			),
			'slidein'  => array(
				'label'       => __( 'Slide-in', 'aegis-ads' ),
				'icon'        => 'align-pull-right',
				'description' => __( 'A small box in a bottom corner that readers can close.', 'aegis-ads' ),
				'group'       => 'overlay',
			),
			'rails'    => array(
				'label'       => __( 'Side rails', 'aegis-ads' ),
				'icon'        => 'columns',
				'description' => __( 'Fixed skyscrapers beside the page on wide screens.', 'aegis-ads' ),
				'group'       => 'overlay',
			),
			'slider'   => array(
				'label'       => __( 'Ad slider', 'aegis-ads' ),
				'icon'        => 'images-alt2',
				'description' => __( 'One ad after another at a theme location. A group becomes the slides.', 'aegis-ads' ),
				'group'       => 'page',
			),
			'grid'     => array(
				'label'       => __( 'Ad grid', 'aegis-ads' ),
				'icon'        => 'screenoptions',
				'description' => __( 'Several ads side by side at a theme location. A group fills the cells.', 'aegis-ads' ),
				'group'       => 'page',
			),
			'parallax' => array(
				'label'       => __( 'Parallax', 'aegis-ads' ),
				'icon'        => 'image-flip-vertical',
				'description' => __( 'A window in the article. The ad moves at a different speed from the page.', 'aegis-ads' ),
				'group'       => 'page',
			),
			'skin'     => array(
				'label'       => __( 'Background skin', 'aegis-ads' ),
				'icon'        => 'cover-image',
				'description' => __( 'An image ad as the page wallpaper, clickable in the side margins on wide screens.', 'aegis-ads' ),
				'group'       => 'overlay',
			),
			'excerpt'  => array(
				'label'       => __( 'In excerpts', 'aegis-ads' ),
				'icon'        => 'excerpt-view',
				'description' => __( 'Before or after post excerpts in lists and archives. Your own image, text, and block ads only.', 'aegis-ads' ),
				'group'       => 'other',
			),
			'rss'      => array(
				'label'       => __( 'RSS feed', 'aegis-ads' ),
				'icon'        => 'rss',
				'description' => __( 'Your own image, text, and block ads inside feed items. Network ads cannot run in feeds.', 'aegis-ads' ),
				'group'       => 'other',
			),
		);
	}

	/**
	 * Default placement settings.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'id'             => '',
			'name'           => '',
			'type'           => 'hook',
			'enabled'        => '0',
			'ad'             => '',
			'hook'           => 'aegis_after_header',
			'selector'       => '',
			'occurrence'     => 1,
			'clearance'      => 'off',
			'position'       => 'after_paragraph',
			'paragraph'      => 3,
			'every'          => 4,
			'max'            => 3,
			'min_paragraphs' => 4,
			'loops'          => 'main',
			'delay'          => 5,
			'frequency'      => 'session',
			'corner'         => 'right',
			'trigger'        => 'delay',
			'scroll'         => 50,
			'align'          => 'center',
			'columns'        => 3,
			'height'         => 420,
			'speed'          => 40,
			'label'          => 'default',
			'label_text'     => '',
			'random'         => '0',
			'min_words'      => 0,
			'margin'         => '',
			'targeting'      => array(
				'page_types'    => array(),
				'post_types'    => array(),
				'terms'         => '',
				'exclude_terms' => '',
				'exclude_posts' => '',
				'devices'       => array(),
				'users'         => 'all',
				'preset'        => '',
				'countries'     => '',
				'country_mode'  => 'include',
				'languages'     => '',
				'membership'    => '',
				'gam_keys'      => '',
			),
		);
	}

	/**
	 * A CSS selector the browser will run with querySelectorAll(). Only characters a selector needs are kept, so
	 * nothing that could close an attribute or start markup gets through. The browser still checks the syntax.
	 *
	 * @param string $selector Selector as typed.
	 */
	public static function clean_selector( string $selector ): string {
		$selector = trim( $selector );

		if ( $selector === '' || strlen( $selector ) > 200 || ! preg_match( '/^[A-Za-z0-9\s_\-#.>+~*,:\/\[\]="\'()^$|]+$/', $selector ) ) {
			return '';
		}

		return $selector;
	}

	/**
	 * Whether a placement may attach to this action name.
	 *
	 * @param string $hook Hook name.
	 */
	public static function hook_allowed( string $hook ): bool {
		return $hook !== '' && ! in_array( $hook, self::BLOCKED_HOOKS, true );
	}

	/**
	 * A new short unique ID, for placements and ad groups.
	 *
	 * @param string $prefix ID prefix.
	 */
	public static function new_id( string $prefix = 'pl_' ): string {
		return $prefix . substr( str_replace( '-', '', wp_generate_uuid4() ), 0, 8 );
	}

	/**
	 * Starter placements, created disabled on first activation (like Newspack's global placements).
	 *
	 * The ones with a fifth element are the layout starters, added to sites that were installed before they existed.
	 *
	 * @param bool $layouts_only Only the layout starters.
	 * @return list<array<string, mixed>>
	 */
	private static function starters( bool $layouts_only = false ): array {
		$list = array(
			array( 'above_header', __( 'Global: Above Header', 'aegis-ads' ), 'hook', array( 'hook' => 'aegis_before_header' ) ),
			array( 'below_header', __( 'Global: Below Header', 'aegis-ads' ), 'hook', array( 'hook' => 'aegis_after_header' ) ),
			array( 'above_footer', __( 'Global: Above Footer', 'aegis-ads' ), 'hook', array( 'hook' => 'aegis_before_footer' ) ),
			array( 'sidebar', __( 'Sidebar', 'aegis-ads' ), 'hook', array( 'hook' => 'aegis_after_sidebar' ) ),
			array(
				'above_content',
				__( 'Article above content', 'aegis-ads' ),
				'hook',
				array(
					'hook'      => 'aegis_before_content',
					'targeting' => array( 'page_types' => array( 'singular' ) ),
				),
			),
			array( 'in_article', __( 'In-article', 'aegis-ads' ), 'content', array() ),
			array(
				'below_content',
				__( 'Article below content', 'aegis-ads' ),
				'hook',
				array(
					'hook'      => 'aegis_after_content',
					'targeting' => array( 'page_types' => array( 'singular' ) ),
				),
			),
			array( 'in_feed', __( 'In feed', 'aegis-ads' ), 'archive', array() ),
			array( 'sticky_footer', __( 'Sticky Footer', 'aegis-ads' ), 'sticky', array() ),
			array( 'popup', __( 'Popup', 'aegis-ads' ), 'popup', array() ),
			array( 'slide_in', __( 'Slide-in', 'aegis-ads' ), 'slidein', array() ),
			array( 'side_rails', __( 'Side rails', 'aegis-ads' ), 'rails', array() ),
			array(
				'ad_slider',
				__( 'Ad slider', 'aegis-ads' ),
				'slider',
				array(
					'hook'  => 'aegis_after_content',
					'delay' => 6,
				),
				true,
			),
			array(
				'ad_grid',
				__( 'Ad grid', 'aegis-ads' ),
				'grid',
				array(
					'hook'    => 'aegis_after_content',
					'columns' => 3,
				),
				true,
			),
			array(
				'parallax',
				__( 'Parallax', 'aegis-ads' ),
				'parallax',
				array(
					'position'  => 'after_paragraph',
					'paragraph' => 5,
					'height'    => 420,
					'speed'     => 40,
				),
				true,
			),
			array( 'page_skin', __( 'Background skin', 'aegis-ads' ), 'skin', array(), true ),
			array( 'rss', __( 'RSS feed', 'aegis-ads' ), 'rss', array( 'position' => 'after' ) ),
		);

		$out = array();

		foreach ( $list as $starter ) {
			[ $id, $name, $type, $extra ] = $starter;

			if ( $layouts_only && empty( $starter[4] ) ) {
				continue;
			}

			$out[] = self::sanitize(
				array_merge(
					array(
						'id'   => $id,
						'name' => $name,
						'type' => $type,
					),
					$extra
				)
			);
		}

		return $out;
	}

	/**
	 * Create the starters if no placements are stored yet.
	 */
	public static function install_defaults(): void {
		if ( get_option( self::OPTION, null ) === null ) {
			update_option( self::OPTION, self::starters(), true );
			self::$cache = null;
		}
	}

	/**
	 * Option set once the slider, grid, parallax, and skin starters have been offered.
	 */
	public const LAYOUTS = 'aegis_ads_layouts';

	/**
	 * Add the layout starters to a site that was installed before they existed.
	 *
	 * Runs once. A starter the site owner later deletes is not put back.
	 */
	public static function ensure_starters(): void {
		if ( get_option( self::OPTION, null ) === null ) {
			self::install_defaults();
			update_option( self::LAYOUTS, '1', false );
			return;
		}

		if ( get_option( self::LAYOUTS ) === '1' ) {
			return;
		}

		$ids   = array();
		$extra = array();

		foreach ( self::all() as $placement ) {
			$ids[ $placement['id'] ] = true;
		}

		foreach ( self::starters( true ) as $starter ) {
			if ( ! isset( $ids[ $starter['id'] ] ) ) {
				$extra[] = $starter;
			}
		}

		if ( $extra ) {
			update_option( self::OPTION, array_merge( self::all(), $extra ), true );
			self::$cache = null;
		}

		update_option( self::LAYOUTS, '1', false );
	}

	/**
	 * Back to the disabled starters.
	 */
	public static function restore_defaults(): void {
		update_option( self::OPTION, self::starters(), true );
		self::$cache = null;
	}

	/**
	 * Every placement.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function all(): array {
		if ( self::$cache === null ) {
			$stored      = get_option( self::OPTION, array() );
			self::$cache = array();

			foreach ( is_array( $stored ) ? $stored : array() as $placement ) {
				if ( is_array( $placement ) ) {
					self::$cache[] = array_replace_recursive( self::defaults(), $placement );
				}
			}
		}

		return self::$cache;
	}

	/**
	 * One placement.
	 *
	 * @param string $id Placement ID.
	 * @return array<string, mixed>|null
	 */
	public static function get( string $id ): ?array {
		foreach ( self::all() as $placement ) {
			if ( $placement['id'] === $id ) {
				return $placement;
			}
		}

		return null;
	}

	/**
	 * Sanitize and store the full list. A duplicate ID gets a new one.
	 *
	 * @param array<int, mixed> $input Raw placements.
	 * @return list<array<string, mixed>>
	 */
	public static function save( array $input ): array {
		$clean = array();
		$seen  = array();

		foreach ( $input as $placement ) {
			if ( ! is_array( $placement ) ) {
				continue;
			}

			$placement = self::sanitize( $placement );

			if ( isset( $seen[ $placement['id'] ] ) ) {
				$placement['id'] = self::new_id();
			}

			$seen[ $placement['id'] ] = true;
			$clean[]                  = $placement;
		}

		update_option( self::OPTION, $clean, true );
		self::$cache = null;

		return $clean;
	}

	/**
	 * Sanitize one placement.
	 *
	 * @param array<string, mixed> $raw Raw placement.
	 * @return array<string, mixed>
	 */
	public static function sanitize( array $raw ): array {
		$defaults = self::defaults();
		$out      = $defaults;

		$id        = sanitize_key( (string) ( $raw['id'] ?? '' ) );
		$out['id'] = $id !== '' ? $id : self::new_id();

		$out['name']    = sanitize_text_field( (string) ( $raw['name'] ?? '' ) );
		$out['type']    = array_key_exists( (string) ( $raw['type'] ?? '' ), self::types() ) ? (string) $raw['type'] : 'hook';
		$out['enabled'] = in_array( (string) ( $raw['enabled'] ?? '0' ), array( '1', 'true' ), true ) ? '1' : '0';

		$ad        = (string) ( $raw['ad'] ?? '' );
		$out['ad'] = preg_match( '/^(ad:\d+|group:[a-z0-9_]+)$/', $ad ) ? $ad : '';

		$hook              = preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) ( $raw['hook'] ?? $defaults['hook'] ) ) );
		$out['hook']       = self::hook_allowed( (string) $hook ) ? (string) $hook : '';
		$out['position']   = in_array( $raw['position'] ?? '', array( 'before', 'after', 'after_paragraph', 'every', 'middle', 'before_heading', 'after_image', 'prepend', 'append' ), true ) ? (string) $raw['position'] : $defaults['position'];
		$out['selector']   = self::clean_selector( (string) ( $raw['selector'] ?? '' ) );
		$out['clearance']  = in_array( $raw['clearance'] ?? '', array( 'off', 'headings', 'images', 'both' ), true ) ? (string) $raw['clearance'] : 'off';
		$out['occurrence'] = min( 50, max( 1, isset( $raw['occurrence'] ) ? absint( $raw['occurrence'] ) : 1 ) );
		$out['loops']      = ( $raw['loops'] ?? '' ) === 'all' ? 'all' : 'main';
		$out['frequency']  = in_array( $raw['frequency'] ?? '', array( 'always', 'session', 'day' ), true ) ? (string) $raw['frequency'] : 'session';
		$out['corner']     = ( $raw['corner'] ?? '' ) === 'left' ? 'left' : 'right';
		$out['trigger']    = in_array( $raw['trigger'] ?? '', array( 'delay', 'scroll', 'exit' ), true ) ? (string) $raw['trigger'] : 'delay';
		$out['align']      = in_array( $raw['align'] ?? '', array( 'left', 'center', 'right', 'wide', 'full' ), true ) ? (string) $raw['align'] : 'center';
		$out['columns']    = min( 4, max( 2, isset( $raw['columns'] ) ? absint( $raw['columns'] ) : 3 ) );
		$out['height']     = min( 800, max( 160, isset( $raw['height'] ) ? absint( $raw['height'] ) : 420 ) );
		$out['speed']      = min( 80, max( 10, isset( $raw['speed'] ) ? absint( $raw['speed'] ) : 40 ) );
		$out['label']      = in_array( $raw['label'] ?? '', array( 'default', 'hide', 'custom' ), true ) ? (string) $raw['label'] : 'default';
		$out['label_text'] = sanitize_text_field( (string) ( $raw['label_text'] ?? '' ) );
		$out['random']     = in_array( (string) ( $raw['random'] ?? '0' ), array( '1', 'true' ), true ) ? '1' : '0';
		$out['min_words']  = isset( $raw['min_words'] ) ? absint( $raw['min_words'] ) : 0;
		$margin            = (string) ( $raw['margin'] ?? '' );
		$out['margin']     = preg_match( '/^[\d.\s%a-z-]{0,40}$/', $margin ) ? $margin : '';

		foreach ( array( 'paragraph', 'every', 'max', 'min_paragraphs', 'delay', 'scroll' ) as $key ) {
			$out[ $key ] = isset( $raw[ $key ] ) ? absint( $raw[ $key ] ) : $defaults[ $key ];
		}

		$out['paragraph'] = max( 1, $out['paragraph'] );
		$out['every']     = max( 1, $out['every'] );
		$out['scroll']    = min( 100, $out['scroll'] );

		$t       = is_array( $raw['targeting'] ?? null ) ? $raw['targeting'] : array();
		$targets = $defaults['targeting'];
		$list    = static fn ( $v ): array => array_values( array_filter( array_map( 'sanitize_key', is_array( $v ) ? $v : explode( ',', (string) $v ) ) ) );
		$ids     = static fn ( $v ): string => implode( ',', array_filter( array_map( 'absint', explode( ',', (string) $v ) ) ) );

		$targets['page_types']    = array_values( array_intersect( $list( $t['page_types'] ?? array() ), array( 'front', 'home', 'singular', 'archive', 'search', '404' ) ) );
		$targets['post_types']    = $list( $t['post_types'] ?? array() );
		$targets['terms']         = $ids( $t['terms'] ?? '' );
		$targets['exclude_terms'] = $ids( $t['exclude_terms'] ?? '' );
		$targets['exclude_posts'] = $ids( $t['exclude_posts'] ?? '' );
		$targets['devices']       = array_values( array_intersect( $list( $t['devices'] ?? array() ), array( 'desktop', 'tablet', 'mobile' ) ) );
		$targets['users']         = in_array( $t['users'] ?? '', array( 'all', 'logged-in', 'logged-out' ), true ) ? (string) $t['users'] : 'all';
		$targets['preset']        = sanitize_text_field( (string) ( $t['preset'] ?? '' ) );
		$targets['countries']     = strtoupper( (string) preg_replace( '/[^A-Za-z,]/', '', (string) ( $t['countries'] ?? '' ) ) );
		$targets['country_mode']  = ( $t['country_mode'] ?? '' ) === 'exclude' ? 'exclude' : 'include';
		$targets['languages']     = strtolower( (string) preg_replace( '/[^a-z,-]/i', '', str_replace( '_', '-', (string) ( $t['languages'] ?? '' ) ) ) );
		$targets['membership']    = in_array( $t['membership'] ?? '', array( 'member', 'guest' ), true ) ? (string) $t['membership'] : '';
		$targets['gam_keys']      = Ad::sanitize( array( 'gam_keys' => (string) ( $t['gam_keys'] ?? '' ) ) )['gam_keys'];

		$out['targeting'] = $targets;

		return $out;
	}
}
