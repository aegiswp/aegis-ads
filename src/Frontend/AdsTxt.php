<?php
/**
 * Manager for ads.txt and app-ads.txt.
 *
 * @package Aegis\Ads\Frontend
 */

declare( strict_types=1 );

namespace Aegis\Ads\Frontend;

use function add_action;
use function apply_filters;
use function esc_url_raw;
use function file_exists;
use function get_option;
use function home_url;
use function get_current_user_id;
use function in_array;
use function is_array;
use function preg_match;
use function preg_split;
use function rtrim;
use function sanitize_textarea_field;
use function array_flip;
use function strtolower;
use function time;
use function trim;
use function update_option;
use function wp_parse_url;
use function wp_redirect; // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Off-site redirect to the admin-saved network ads.txt; see redirect below.
use function wp_unslash;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Serves /ads.txt and /app-ads.txt from settings, or redirects /ads.txt to a managed network.
 */
final class AdsTxt {

	public const OPTION = 'aegis_ads_txt';

	/**
	 * Earlier saved versions, newest first.
	 */
	public const HISTORY_OPTION = 'aegis_ads_txt_history';

	/**
	 * How many earlier versions are kept.
	 */
	public const HISTORY_LIMIT = 10;

	/**
	 * Serve early on init, before WordPress routes the request.
	 */
	public function init(): void {
		add_action( 'init', array( $this, 'serve' ), 1 );
	}

	/**
	 * Saved settings.
	 *
	 * @return array{enabled: string, mode: string, content: string, redirect: string, app_enabled: string, app_content: string, owner_domain: string, manager_domain: string, manager_country: string}
	 */
	public static function get(): array {
		$stored = get_option( self::OPTION, array() );

		return array_merge(
			array(
				'enabled'         => '0',
				'mode'            => 'content',
				'content'         => '',
				'redirect'        => '',
				'app_enabled'     => '0',
				'app_content'     => '',
				'owner_domain'    => '',
				'manager_domain'  => '',
				'manager_country' => '',
			),
			is_array( $stored ) ? $stored : array()
		);
	}

	/**
	 * Save settings. A redirect target that is not https, or that points back at this site's own ads.txt, is dropped.
	 *
	 * @param array<string, mixed> $input Raw values.
	 * @return array<string, string> The values as stored.
	 */
	public static function save( array $input ): array {
		$value = array(
			'enabled'     => ! empty( $input['enabled'] ) && $input['enabled'] !== '0' ? '1' : '0',
			'mode'        => ( $input['mode'] ?? '' ) === 'redirect' ? 'redirect' : 'content',
			'content'     => sanitize_textarea_field( (string) ( $input['content'] ?? '' ) ),
			'redirect'    => self::redirect_target( (string) ( $input['redirect'] ?? '' ) ),
			'app_enabled' => ! empty( $input['app_enabled'] ) && $input['app_enabled'] !== '0' ? '1' : '0',
			'app_content' => sanitize_textarea_field( (string) ( $input['app_content'] ?? '' ) ),
		);

		$value['owner_domain']    = self::clean_domain( (string) ( $input['owner_domain'] ?? '' ) );
		$value['manager_domain']  = self::clean_domain( (string) ( $input['manager_domain'] ?? '' ) );
		$value['manager_country'] = $value['manager_domain'] === '' ? '' : self::clean_country( (string) ( $input['manager_country'] ?? '' ) );

		self::remember( self::get(), $value );
		update_option( self::OPTION, $value, false );

		return $value;
	}

	/**
	 * A bare domain such as example.com, or an empty string. Schemes, paths and ports are stripped.
	 *
	 * @param string $value Typed value.
	 */
	public static function clean_domain( string $value ): string {
		$value = strtolower( trim( $value ) );
		$value = (string) preg_replace( '#^[a-z][a-z0-9+.-]*://#', '', $value );
		$value = (string) preg_replace( '#[/:?\#].*$#', '', $value );

		return preg_match( '/^(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,}$/', $value ) ? $value : '';
	}

	/**
	 * A two-letter country code in capitals, or an empty string for every country.
	 *
	 * @param string $value Typed value.
	 */
	public static function clean_country( string $value ): string {
		$value = strtoupper( trim( $value ) );

		return preg_match( '/^[A-Z]{2}$/', $value ) ? $value : '';
	}

	/**
	 * The file as served: the written lines, then the owner and manager lines from their own fields.
	 * A line the writer already typed is not added twice.
	 *
	 * @param string                $content  Written lines.
	 * @param array<string, string> $settings Saved settings.
	 */
	public static function compose( string $content, array $settings ): string {
		$extra = array();
		$owner = (string) ( $settings['owner_domain'] ?? '' );
		$boss  = (string) ( $settings['manager_domain'] ?? '' );

		if ( $owner !== '' && ! preg_match( '/^\s*ownerdomain\s*=/im', $content ) ) {
			$extra[] = 'OWNERDOMAIN=' . $owner;
		}

		if ( $boss !== '' && ! preg_match( '/^\s*managerdomain\s*=/im', $content ) ) {
			$country = (string) ( $settings['manager_country'] ?? '' );
			$extra[] = 'MANAGERDOMAIN=' . $boss . ( $country !== '' ? ', ' . $country : '' );
		}

		if ( ! $extra ) {
			return $content;
		}

		return rtrim( $content ) . ( trim( $content ) !== '' ? "\n" : '' ) . implode( "\n", $extra ) . "\n";
	}

	/**
	 * Earlier saved versions, newest first.
	 *
	 * @return list<array{time: int, user: int, settings: array<string, string>}>
	 */
	public static function history(): array {
		$stored = get_option( self::HISTORY_OPTION, array() );

		return is_array( $stored ) ? array_values( $stored ) : array();
	}

	/**
	 * Keep the version being replaced, unless nothing the file says has changed.
	 *
	 * @param array<string, string> $before Settings before.
	 * @param array<string, string> $after  Settings after.
	 */
	private static function remember( array $before, array $after ): void {
		$fields = array( 'content', 'app_content', 'owner_domain', 'manager_domain', 'manager_country', 'mode', 'redirect' );

		foreach ( $fields as $field ) {
			if ( ( $before[ $field ] ?? '' ) !== ( $after[ $field ] ?? '' ) ) {
				$history = self::history();

				if ( ( $before['content'] ?? '' ) === '' && ( $before['app_content'] ?? '' ) === '' && ( $before['owner_domain'] ?? '' ) === '' && ( $before['manager_domain'] ?? '' ) === '' && ( $before['redirect'] ?? '' ) === '' ) {
					return;
				}

				array_unshift(
					$history,
					array(
						'time'     => time(),
						'user'     => (int) get_current_user_id(),
						'settings' => array_intersect_key( $before, array_flip( $fields ) ),
					)
				);
				update_option( self::HISTORY_OPTION, array_slice( $history, 0, self::HISTORY_LIMIT ), false );
				return;
			}
		}
	}

	/**
	 * Whether WordPress can answer /ads.txt: installed at the domain root, with no physical file.
	 *
	 * @return array{root: bool, file: bool, app_file: bool, url: string, app_url: string}
	 */
	public static function status(): array {
		$path = trim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );

		return array(
			'root'     => $path === '',
			'file'     => file_exists( ABSPATH . 'ads.txt' ),
			'app_file' => file_exists( ABSPATH . 'app-ads.txt' ),
			'url'      => home_url( '/ads.txt' ),
			'app_url'  => home_url( '/app-ads.txt' ),
		);
	}

	/**
	 * A redirect target we may serve: https, with a host, and not this site's own ads.txt (that would loop).
	 * Anything else gives an empty string.
	 *
	 * @param string $url Raw URL.
	 */
	public static function redirect_target( string $url ): string {
		$url   = esc_url_raw( $url, array( 'https' ) );
		$parts = wp_parse_url( $url );

		if ( $url === '' || empty( $parts['host'] ) ) {
			return '';
		}

		$own = wp_parse_url( home_url( '/ads.txt' ) );

		if ( strtolower( (string) ( $own['host'] ?? '' ) ) === strtolower( $parts['host'] ) && strtolower( rtrim( (string) ( $parts['path'] ?? '' ), '/' ) ) === strtolower( rtrim( (string) ( $own['path'] ?? '' ), '/' ) ) ) {
			return '';
		}

		return $url;
	}

	/**
	 * What a path should answer: a redirect, a text body, or null to let WordPress carry on.
	 * Redirect mode without a usable target falls back to the written lines.
	 *
	 * @param string                $path     Lowercased request path.
	 * @param array<string, string> $settings Saved settings.
	 * @return array{type: string, url?: string, body?: string}|null
	 */
	public static function resolve( string $path, array $settings ): ?array {
		if ( $path === '/ads.txt' ) {
			if ( $settings['enabled'] !== '1' ) {
				return null;
			}

			$target = $settings['mode'] === 'redirect' ? self::redirect_target( $settings['redirect'] ) : '';

			if ( $target !== '' ) {
				return array(
					'type' => 'redirect',
					'url'  => $target,
				);
			}

			return array(
				'type' => 'text',
				'body' => self::compose( $settings['content'], $settings ),
			);
		}

		if ( $path === '/app-ads.txt' && $settings['app_enabled'] === '1' ) {
			return array(
				'type' => 'text',
				'body' => self::compose( $settings['app_content'], $settings ),
			);
		}

		return null;
	}

	/**
	 * Answer the request before WordPress routes it.
	 */
	public function serve(): void {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only compared.
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
		$path = strtolower( (string) wp_parse_url( $uri, PHP_URL_PATH ) );

		if ( ! in_array( $path, array( '/ads.txt', '/app-ads.txt' ), true ) || ! self::status()['root'] ) {
			return;
		}

		$answer = self::resolve( $path, self::get() );

		if ( ! $answer ) {
			return;
		}

		if ( $answer['type'] === 'redirect' ) {
			// The IAB spec allows one redirect to another domain; Mediavine, Raptive, and Ezoic rely on it.
			wp_redirect( $answer['url'], 301, 'Aegis Ads' ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- admin-configured https network URL.
			exit;
		}

		/**
		 * Filters how long browsers and caches may keep ads.txt and app-ads.txt, in seconds.
		 *
		 * @param int $seconds Seconds.
		 */
		$max_age = max( 0, (int) apply_filters( 'aegis_ads_adstxt_max_age', 300 ) );

		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Cache-Control: public, max-age=' . $max_age );
		header( 'X-Robots-Tag: noindex' );
		echo $answer['body']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plain text file.
		exit;
	}

	/**
	 * Check every line against the IAB ads.txt format.
	 *
	 * @param string $content Content.
	 * @return list<array{line: int, text: string, message: string}>
	 */
	public static function validate( string $content ): array {
		$problems   = array();
		$seen_owner = false;

		foreach ( (array) preg_split( '/\r\n|\r|\n/', $content ) as $index => $raw ) {
			$text = trim( (string) preg_replace( '/#.*$/', '', (string) $raw ) );

			if ( $text === '' ) {
				continue;
			}

			if ( preg_match( '/^(contact|subdomain|ownerdomain|managerdomain|inventorypartnerdomain)\s*=\s*(.*)$/i', $text, $variable ) ) {
				$name  = strtolower( $variable[1] );
				$value = trim( $variable[2] );

				if ( in_array( $name, array( 'ownerdomain', 'subdomain', 'inventorypartnerdomain' ), true ) && self::clean_domain( $value ) !== $value ) {
					$problems[] = array(
						'line'    => $index + 1,
						'text'    => (string) $raw,
						'message' => __( 'This line needs a plain domain, like example.com.', 'aegis-ads' ),
					);
				} elseif ( $name === 'managerdomain' && ! preg_match( '/^[^,\s]+(?:\s*,\s*[A-Za-z]{2})?$/', $value ) ) {
					$problems[] = array(
						'line'    => $index + 1,
						'text'    => (string) $raw,
						'message' => __( 'MANAGERDOMAIN needs a domain, then optionally a two-letter country code.', 'aegis-ads' ),
					);
				} elseif ( $name === 'ownerdomain' && $seen_owner ) {
					$problems[] = array(
						'line'    => $index + 1,
						'text'    => (string) $raw,
						'message' => __( 'Only one OWNERDOMAIN line is allowed.', 'aegis-ads' ),
					);
				}

				$seen_owner = $seen_owner || $name === 'ownerdomain';
				continue;
			}

			$fields = array_map( 'trim', explode( ',', $text ) );

			if ( count( $fields ) < 3 ) {
				$problems[] = array(
					'line'    => $index + 1,
					'text'    => (string) $raw,
					'message' => __( 'Needs at least three fields: domain, account ID, and DIRECT or RESELLER.', 'aegis-ads' ),
				);
				continue;
			}

			if ( ! preg_match( '/^[a-z0-9.-]+\.[a-z]{2,}$/i', $fields[0] ) ) {
				$problems[] = array(
					'line'    => $index + 1,
					'text'    => (string) $raw,
					'message' => __( 'The first field must be the ad system domain, like google.com.', 'aegis-ads' ),
				);
				continue;
			}

			if ( ! in_array( strtoupper( $fields[2] ), array( 'DIRECT', 'RESELLER' ), true ) ) {
				$problems[] = array(
					'line'    => $index + 1,
					'text'    => (string) $raw,
					'message' => __( 'The third field must be DIRECT or RESELLER.', 'aegis-ads' ),
				);
			}
		}

		return $problems;
	}
}
