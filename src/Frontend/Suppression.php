<?php
/**
 * Where ads must not show.
 *
 * @package Aegis\Ads\Frontend
 */

declare( strict_types=1 );

namespace Aegis\Ads\Frontend;

use Aegis\Ads\Ads\PostType;
use Aegis\Ads\Settings;
use function apply_filters;
use function array_intersect;
use function did_action;
use function get_queried_object_id;
use function has_category;
use function has_tag;
use function in_array;
use function is_404;
use function is_admin;
use function is_author;
use function is_category;
use function is_search;
use function is_singular;
use function is_tag;
use function is_user_logged_in;
use function wp_doing_ajax;
use function wp_get_current_user;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Suppression rules from Aegis → Advertising → Settings, per-post switches, and sponsored posts.
 */
final class Suppression {

	/**
	 * Request cache, set once the main query has run.
	 *
	 * @var bool|null
	 */
	private static ?bool $allowed = null;

	/**
	 * Whether ads may show on this request.
	 */
	public static function ads_allowed(): bool {
		if ( self::$allowed !== null ) {
			return self::$allowed;
		}

		$allowed = self::evaluate();

		/**
		 * Filters whether ads show on the current request.
		 *
		 * @param bool $allowed Whether ads show.
		 */
		$allowed = (bool) apply_filters( 'aegis_ads_should_show_ads', $allowed );

		// Conditional tags only answer after the main query; don't cache an early guess.
		if ( did_action( 'wp' ) ) {
			self::$allowed = $allowed;
		}

		return $allowed;
	}

	/**
	 * Whether the per-post rules allow ads on one post: the "no ads" switch, sponsored posts, post type, tags, categories.
	 *
	 * Also used for feed items, where the post being printed is not the queried object.
	 *
	 * @param int $id Post ID.
	 */
	public static function post_allows( int $id ): bool {
		if ( get_post_meta( $id, PostType::SUPPRESS_META, true ) ) {
			return false;
		}

		if ( Settings::enabled( 'suppress_sponsored' ) && (int) get_post_meta( $id, PostType::SPONSOR_META, true ) > 0 ) {
			return false;
		}

		if ( in_array( (string) get_post_type( $id ), (array) Settings::get( 'suppress_post_types' ), true ) ) {
			return false;
		}

		$tags = (array) Settings::get( 'suppress_tags' );
		$cats = (array) Settings::get( 'suppress_categories' );

		return ! ( ( $tags && has_tag( $tags, $id ) ) || ( $cats && has_category( $cats, $id ) ) );
	}

	/**
	 * Site-wide rules, then the per-post rules on a single post.
	 */
	private static function evaluate(): bool {
		return self::reason() === '';
	}

	/**
	 * Why the built-in rules turn ads off on this request, as a short code, or '' when they allow ads.
	 *
	 * Codes: admin, role, post, tag, category, author, search, 404.
	 */
	public static function reason(): string {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return 'admin';
		}

		$roles = (array) Settings::get( 'hide_roles' );

		if ( $roles && is_user_logged_in() && array_intersect( $roles, (array) wp_get_current_user()->roles ) ) {
			return 'role';
		}

		if ( is_singular() ) {
			return self::post_allows( (int) get_queried_object_id() ) ? '' : 'post';
		}

		if ( is_tag() ) {
			return Settings::enabled( 'suppress_tag_archives' ) || in_array( (int) get_queried_object_id(), (array) Settings::get( 'suppress_tags' ), true ) ? 'tag' : '';
		}

		if ( is_category() ) {
			return Settings::enabled( 'suppress_category_archives' ) || in_array( (int) get_queried_object_id(), (array) Settings::get( 'suppress_categories' ), true ) ? 'category' : '';
		}

		if ( is_author() && Settings::enabled( 'suppress_author_archives' ) ) {
			return 'author';
		}

		if ( is_search() && Settings::enabled( 'suppress_search' ) ) {
			return 'search';
		}

		return is_404() && Settings::enabled( 'suppress_404' ) ? '404' : '';
	}
}
