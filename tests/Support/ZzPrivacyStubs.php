<?php
/**
 * Term, term meta and user stand-ins for the report link and privacy tests.
 *
 * Named to load last, so it only fills what the other stub files leave out.
 */

declare( strict_types=1 );

namespace AegisAds\Tests\Support {

	final class TermState {

		/** @var array<int, object> Terms by ID. */
		public static array $terms = array();

		/** @var array<int, array<string, mixed>> Term meta by term ID. */
		public static array $meta = array();

		/** @var array<string, object> Users by email. */
		public static array $users = array();

		/** @var list<string> Advertiser IDs that a published post credits. */
		public static array $sponsors = array();

		public static function reset(): void {
			self::$terms = array();
			self::$meta  = array();
			self::$users    = array();
			self::$sponsors = array();
		}

		public static function add( int $id, string $taxonomy, string $name, array $meta = array() ): void {
			$term           = new \WP_Term();
			$term->term_id  = $id;
			$term->name     = $name;
			$term->slug     = strtolower( str_replace( ' ', '-', $name ) );
			$term->taxonomy = $taxonomy;

			self::$terms[ $id ] = $term;
			self::$meta[ $id ]  = $meta;
		}
	}
}

namespace {

	use AegisAds\Tests\Support\CoreState;
	use AegisAds\Tests\Support\TermState;

	if ( ! class_exists( 'WP_Term' ) ) {
		#[\AllowDynamicProperties]
		class WP_Term {} // phpcs:ignore
	}

	if ( ! function_exists( 'get_term_meta' ) ) {
		function get_term_meta( $id, $key = '', $single = false ) { // phpcs:ignore
			return TermState::$meta[ (int) $id ][ $key ] ?? '';
		}
	}

	if ( ! function_exists( 'update_term_meta' ) ) {
		function update_term_meta( $id, $key, $value ) { // phpcs:ignore
			TermState::$meta[ (int) $id ][ $key ] = $value;

			return true;
		}
	}

	if ( ! function_exists( 'delete_term_meta' ) ) {
		function delete_term_meta( $id, $key ) { // phpcs:ignore
			unset( TermState::$meta[ (int) $id ][ $key ] );

			return true;
		}
	}

	if ( ! function_exists( 'get_terms' ) ) {
		function get_terms( $args ) { // phpcs:ignore
			return array_values(
				array_filter(
					TermState::$terms,
					static function ( $term ) use ( $args ): bool {
						$query = $args['meta_query'][0] ?? null;

						return $term->taxonomy === $args['taxonomy']
							&& ( ! $query || ( TermState::$meta[ $term->term_id ][ $query['key'] ] ?? null ) === $query['value'] );
					}
				)
			);
		}
	}

	if ( ! function_exists( 'get_term' ) ) {
		function get_term( $id, $taxonomy = '' ) { // phpcs:ignore
			return TermState::$terms[ (int) $id ] ?? null;
		}
	}

	if ( ! function_exists( 'wp_update_term' ) ) {
		function wp_update_term( $id, $taxonomy, $args = array() ) { // phpcs:ignore
			foreach ( $args as $key => $value ) {
				TermState::$terms[ (int) $id ]->$key = $value;
			}

			return array( 'term_id' => (int) $id );
		}
	}

	if ( ! function_exists( 'get_posts' ) ) {
		function get_posts( $args ) { // phpcs:ignore
			return in_array( $args['meta_value'] ?? null, TermState::$sponsors, true ) ? array( 1 ) : array();
		}
	}

	if ( ! function_exists( 'get_user_by' ) ) {
		function get_user_by( $field, $value ) { // phpcs:ignore
			return TermState::$users[ $value ] ?? false;
		}
	}

	if ( ! function_exists( 'add_option' ) ) {
		function add_option( $name, $value = '', $deprecated = '', $autoload = null ) { // phpcs:ignore
			if ( array_key_exists( $name, CoreState::$options ) ) {
				return false;
			}

			CoreState::$options[ $name ] = $value;

			return true;
		}
	}

	if ( ! function_exists( 'delete_option' ) ) {
		function delete_option( $name ) { // phpcs:ignore
			unset( CoreState::$options[ $name ] );

			return true;
		}
	}

	if ( ! function_exists( 'wp_salt' ) ) {
		function wp_salt( $scheme = 'auth' ) { // phpcs:ignore
			return 'test-salt-' . $scheme;
		}
	}
}
