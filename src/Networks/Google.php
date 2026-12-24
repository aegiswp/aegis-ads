<?php
/**
 * Google account connection for importing AdSense and Ad Manager units.
 *
 * @package Aegis\Ads\Networks
 */

declare( strict_types=1 );

namespace Aegis\Ads\Networks;

use Aegis\Ads\Ads\Ad;
use Aegis\Ads\Ads\PostType;
use Aegis\Plugin\Integrations\Secrets;
use WP_Error;
use function add_action;
use function add_query_arg;
use function admin_url;
use function array_filter;
use function array_map;
use function array_slice;
use function array_values;
use function class_exists;
use function count;
use function basename;
use function current_user_can;
use function delete_transient;
use function get_current_user_id;
use function get_option;
use function get_posts;
use function get_transient;
use function hash_equals;
use function is_array;
use function is_string;
use function is_wp_error;
use function json_decode;
use function preg_split;
use function sanitize_text_field;
use function set_transient;
use function update_option;
use function wp_generate_password;
use function wp_insert_post;
use function wp_remote_get;
use function wp_remote_post;
use function wp_remote_retrieve_body;
use function wp_remote_retrieve_response_code;
use function wp_safe_redirect;
use function wp_unslash;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * OAuth client stored apart from the settings form, plus unit import.
 */
final class Google {

	public const OPTION = 'aegis_ads_google';

	/**
	 * Option keys that hold secrets and are stored encrypted.
	 *
	 * @var array<int, string>
	 */
	private const SECRET_KEYS = array( 'client_secret', 'refresh_token' );

	/**
	 * Most units one import will create. Longer lists are cut and the rest counted as skipped.
	 */
	private const MAX_UNITS = 200;

	/**
	 * Most existing ads looked at when checking for duplicates.
	 */
	private const MAX_SCAN = 2000;

	/**
	 * Register the OAuth return.
	 */
	public function init(): void {
		add_action( 'admin_init', array( $this, 'callback' ) );
	}

	/**
	 * Stored client, without revealing the secret to the app.
	 *
	 * @return array{client_id: string, connected: bool, has_secret: bool}
	 */
	public static function status(): array {
		$stored = self::stored();

		return array(
			'client_id'  => (string) ( $stored['client_id'] ?? '' ),
			'connected'  => ( $stored['refresh_token'] ?? '' ) !== '',
			'has_secret' => ( $stored['client_secret'] ?? '' ) !== '',
		);
	}

	/**
	 * Save the OAuth client. An empty secret keeps the one already stored; a new client id drops the old token.
	 *
	 * @param array<string, mixed> $input Raw values.
	 * @return bool False when the secrets could not be stored safely.
	 */
	public static function save_client( array $input ): bool {
		$stored    = self::stored();
		$secret    = trim( (string) ( $input['client_secret'] ?? '' ) );
		$client_id = trim( sanitize_text_field( (string) ( $input['client_id'] ?? '' ) ) );

		return self::persist(
			array(
				'client_id'     => $client_id,
				'client_secret' => $secret !== '' ? $secret : (string) ( $stored['client_secret'] ?? '' ),
				// A refresh token only works with the client that was issued it.
				'refresh_token' => $client_id === (string) ( $stored['client_id'] ?? '' ) ? (string) ( $stored['refresh_token'] ?? '' ) : '',
			)
		);
	}

	/**
	 * Google's consent screen.
	 */
	public static function auth_url(): string {
		$stored = self::stored();
		$state  = wp_generate_password( 32, false );

		set_transient( self::state_key(), $state, 15 * MINUTE_IN_SECONDS );

		return add_query_arg(
			array(
				'client_id'     => (string) ( $stored['client_id'] ?? '' ),
				'redirect_uri'  => self::redirect_uri(),
				'response_type' => 'code',
				'scope'         => 'https://www.googleapis.com/auth/adsense.readonly https://www.googleapis.com/auth/admanager',
				'access_type'   => 'offline',
				'prompt'        => 'consent',
				'state'         => $state,
			),
			'https://accounts.google.com/o/oauth2/v2/auth'
		);
	}

	/**
	 * Trade the returned code for a refresh token.
	 */
	public function callback(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Google redirects here with a one-time code.
		if ( ! isset( $_GET['aegis_google'], $_GET['code'] ) || $_GET['aegis_google'] !== 'callback' ) {
			return;
		}

		// Connecting Google stores site-wide credentials; the Ads Manager role may do it (decided 2026-12-24).
		if ( ! current_user_can( \Aegis\Ads\Ads\Capabilities::CAP ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- matched against the transient from Connect.
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['state'] ) ) : '';
		$saved = get_transient( self::state_key() );
		delete_transient( self::state_key() );

		if ( ! is_string( $saved ) || $saved === '' || ! hash_equals( $saved, $state ) ) {
			wp_safe_redirect( admin_url( 'admin.php?page=aegis-ads&tab=networks&google=failed' ) );
			exit;
		}

		$code   = sanitize_text_field( wp_unslash( (string) $_GET['code'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- OAuth callback; the state was checked with hash_equals() above.
		$stored = self::stored();
		$token  = self::token_request(
			array(
				'code'          => $code,
				'client_id'     => (string) ( $stored['client_id'] ?? '' ),
				'client_secret' => (string) ( $stored['client_secret'] ?? '' ),
				'redirect_uri'  => self::redirect_uri(),
				'grant_type'    => 'authorization_code',
			)
		);

		if ( is_wp_error( $token ) || empty( $token['refresh_token'] ) ) {
			wp_safe_redirect( admin_url( 'admin.php?page=aegis-ads&tab=networks&google=failed' ) );
			exit;
		}

		$stored['refresh_token'] = (string) $token['refresh_token'];
		$saved                   = self::persist( $stored );
		wp_safe_redirect( admin_url( 'admin.php?page=aegis-ads&tab=networks&google=' . ( $saved ? 'connected' : 'failed' ) ) );
		exit;
	}

	/**
	 * Create draft network ads from pasted units or from the connected account.
	 *
	 * @param string $network adsense or gam.
	 * @param string $pasted  One unit per line, or empty to ask Google.
	 * @return array{created: int, skipped: int}|WP_Error
	 */
	public static function import( string $network, string $pasted ) {
		$lines = array_values( array_filter( array_map( 'trim', preg_split( '/\r\n|\r|\n/', $pasted ) ?: array() ) ) );

		if ( ! $lines ) {
			$lines = $network === 'gam' ? self::fetch_gam() : self::fetch_adsense();

			if ( is_wp_error( $lines ) ) {
				return $lines;
			}
		}

		$created = 0;
		$skipped = 0;

		if ( count( $lines ) > self::MAX_UNITS ) {
			$skipped += count( $lines ) - self::MAX_UNITS;
			$lines    = array_slice( $lines, 0, self::MAX_UNITS );
		}

		$known = self::existing_units( $network );

		foreach ( $lines as $line ) {
			$unit = $network === 'gam'
				? array( 'code' => trim( $line, '/' ) )
				: array(
					'slot'   => self::adsense_slot( $line ),
					'format' => 'auto',
				);

			$value = (string) ( $unit['code'] ?? $unit['slot'] ?? '' );

			if ( $value === '' || isset( $known[ $value ] ) ) {
				++$skipped;
				continue;
			}

			$title = $network === 'gam' ? $unit['code'] : 'AdSense ' . $unit['slot'];
			$id    = wp_insert_post(
				array(
					'post_type'   => PostType::POST_TYPE,
					'post_status' => 'draft',
					'post_title'  => $title,
				),
				true
			);

			if ( is_wp_error( $id ) ) {
				continue;
			}

			Ad::save(
				(int) $id,
				Ad::sanitize(
					array(
						'type'    => 'network',
						'network' => $network,
						'unit'    => $unit,
					)
				)
			);
			$known[ $value ] = true;
			++$created;
		}

		return array(
			'created' => $created,
			'skipped' => $skipped,
		);
	}

	/**
	 * The ad slot id in a pasted line or an API value.
	 *
	 * Accepts `1234567890`, `pub-123/1234567890`, `ca-pub-123:1234567890` and similar. The
	 * slot is the last segment; a publisher id on its own, or anything that is not 5 to 20
	 * digits, gives ''.
	 *
	 * @param string $value Pasted line or API value.
	 */
	public static function adsense_slot( string $value ): string {
		$parts = preg_split( '#[/:]#', trim( $value ) ) ?: array();
		$last  = trim( (string) end( $parts ) );

		return preg_match( '/^\d{5,20}$/', $last ) ? $last : '';
	}

	/**
	 * Read Google's token endpoint reply.
	 *
	 * An HTTP error, a body that is not JSON, or an `error` field (such as invalid_grant for a
	 * revoked token) is a failure, never a token.
	 *
	 * @param int    $status HTTP status.
	 * @param string $body   Response body.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function parse_token_response( int $status, string $body ) {
		$decoded = json_decode( $body, true );

		if ( $status >= 400 || ! is_array( $decoded ) || ! empty( $decoded['error'] ) ) {
			return new WP_Error( 'aegis_ads_google', __( 'Google did not accept the connection. Connect the Google account again.', 'aegis-ads' ) );
		}

		return $decoded;
	}

	/**
	 * Whether an API resource name such as `accounts/pub-123` is safe to put in a URL.
	 *
	 * @param mixed $name Name from Google's reply.
	 */
	private static function resource_name( $name ): bool {
		return is_string( $name ) && preg_match( '#^[A-Za-z0-9_.\-]+(/[A-Za-z0-9_.\-]+)*$#', $name ) === 1 && ! str_contains( $name, '..' );
	}

	/**
	 * AdSense unit slot ids.
	 *
	 * @return list<string>|WP_Error
	 */
	private static function fetch_adsense() {
		$accounts = self::api( 'https://adsense.googleapis.com/v2/accounts' );

		if ( is_wp_error( $accounts ) ) {
			return $accounts;
		}

		$slots = array();

		foreach ( (array) ( $accounts['accounts'] ?? array() ) as $account ) {
			if ( ! self::resource_name( $account['name'] ?? null ) ) {
				continue;
			}

			$clients = self::api( 'https://adsense.googleapis.com/v2/' . $account['name'] . '/adclients' );

			if ( is_wp_error( $clients ) ) {
				return $clients;
			}

			foreach ( (array) ( $clients['adClients'] ?? array() ) as $client ) {
				if ( ! self::resource_name( $client['name'] ?? null ) ) {
					continue;
				}

				$units = self::api( 'https://adsense.googleapis.com/v2/' . $client['name'] . '/adunits' );

				if ( is_wp_error( $units ) ) {
					return $units;
				}

				foreach ( (array) ( $units['adUnits'] ?? array() ) as $unit ) {
					$slot = self::adsense_slot( (string) ( $unit['reportingDimensionId'] ?? '' ) );
					$slot = $slot !== '' ? $slot : self::adsense_slot( basename( (string) ( $unit['name'] ?? '' ) ) );

					if ( $slot !== '' ) {
						$slots[] = $slot;
					}
				}
			}
		}

		return $slots;
	}

	/**
	 * Ad Manager unit paths.
	 *
	 * @return list<string>|WP_Error
	 */
	private static function fetch_gam() {
		$networks = self::api( 'https://admanager.googleapis.com/v1/networks' );

		if ( is_wp_error( $networks ) ) {
			return $networks;
		}

		$paths = array();

		foreach ( (array) ( $networks['networks'] ?? array() ) as $network ) {
			if ( ! self::resource_name( $network['name'] ?? null ) ) {
				continue;
			}

			$units = self::api( 'https://admanager.googleapis.com/v1/' . $network['name'] . '/adUnits' );

			if ( is_wp_error( $units ) ) {
				return $units;
			}

			foreach ( (array) ( $units['adUnits'] ?? array() ) as $unit ) {
				if ( ! empty( $unit['adUnitCode'] ) ) {
					$paths[] = (string) $unit['adUnitCode'];
				}
			}
		}

		return $paths;
	}

	/**
	 * Authenticated GET, or an error.
	 *
	 * @param string $url URL.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function api( string $url ) {
		$token = self::access_token();

		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$response = wp_remote_get(
			$url,
			array(
				'timeout' => 20,
				'headers' => array( 'Authorization' => 'Bearer ' . $token ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( wp_remote_retrieve_response_code( $response ) >= 400 || ! is_array( $body ) ) {
			return new WP_Error( 'aegis_ads_google', __( 'Google did not return the units. Paste them instead, one per line.', 'aegis-ads' ) );
		}

		return $body;
	}

	/**
	 * A short-lived access token from the stored refresh token.
	 *
	 * @return string|WP_Error
	 */
	private static function access_token() {
		$stored = self::stored();

		if ( ( $stored['refresh_token'] ?? '' ) === '' ) {
			return new WP_Error( 'aegis_ads_google', __( 'Connect the Google account first, or paste the unit ids.', 'aegis-ads' ) );
		}

		$token = self::token_request(
			array(
				'client_id'     => (string) $stored['client_id'],
				'client_secret' => (string) $stored['client_secret'],
				'refresh_token' => (string) $stored['refresh_token'],
				'grant_type'    => 'refresh_token',
			)
		);

		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$access = $token['access_token'] ?? '';

		if ( ! is_string( $access ) || $access === '' ) {
			return new WP_Error( 'aegis_ads_google', __( 'Google did not accept the connection. Connect the Google account again.', 'aegis-ads' ) );
		}

		return $access;
	}

	/**
	 * POST to Google's token endpoint.
	 *
	 * @param array<string, string> $body Form fields.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function token_request( array $body ) {
		$response = wp_remote_post(
			'https://oauth2.googleapis.com/token',
			array(
				'timeout' => 20,
				'body'    => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		return self::parse_token_response( (int) wp_remote_retrieve_response_code( $response ), (string) wp_remote_retrieve_body( $response ) );
	}

	/**
	 * Unit values of the network ads that already exist, as keys.
	 *
	 * Read once per import. Looks at every status that holds an ad and stops after
	 * MAX_SCAN ads so a very large library cannot stall the request.
	 *
	 * @param string $network adsense or gam.
	 * @return array<string, true>
	 */
	private static function existing_units( string $network ): array {
		$ids   = get_posts(
			array(
				'post_type'      => PostType::POST_TYPE,
				'post_status'    => array( 'publish', 'draft', 'pending', 'future', 'private' ),
				'posts_per_page' => self::MAX_SCAN, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- Bounded lookup of existing ads during import.
				'fields'         => 'ids',
			)
		);
		$known = array();
		$field = $network === 'gam' ? 'code' : 'slot';

		foreach ( $ids as $id ) {
			$ad = Ad::get( (int) $id );

			if ( ! $ad || $ad['type'] !== 'network' || $ad['network'] !== $network ) {
				continue;
			}

			$unit  = (array) $ad['unit'];
			$value = (string) ( $unit[ $field ] ?? '' );

			if ( $value !== '' ) {
				$known[ $value ] = true;
			}
		}

		return $known;
	}

	/**
	 * Transient that ties the Google return to the user who clicked Connect.
	 */
	private static function state_key(): string {
		return 'aegis_ads_google_' . get_current_user_id();
	}

	/**
	 * Address Google sends the user back to.
	 */
	private static function redirect_uri(): string {
		return admin_url( 'admin.php?page=aegis-ads&aegis_google=callback' );
	}

	/**
	 * Stored client, with its secrets decrypted.
	 *
	 * Without Dash's Secrets class nothing secret was ever stored, so only the client id is returned.
	 *
	 * @return array<string, string>
	 */
	private static function stored(): array {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();

		if ( ! class_exists( Secrets::class ) ) {
			return array_diff_key( $stored, array_flip( self::SECRET_KEYS ) );
		}

		// Plain-text values from earlier versions are encrypted the first time they are read.
		$needs_upgrade = false;

		foreach ( self::SECRET_KEYS as $key ) {
			if ( isset( $stored[ $key ] ) && is_string( $stored[ $key ] ) && '' !== $stored[ $key ] && ! Secrets::is_encrypted( $stored[ $key ] ) ) {
				$needs_upgrade = true;
			}
		}

		$plain = Secrets::decrypt_keys( $stored, self::SECRET_KEYS );

		if ( $needs_upgrade ) {
			update_option( self::OPTION, Secrets::encrypt_keys( $plain, self::SECRET_KEYS ), false );
		}

		return $plain;
	}

	/**
	 * Save the client with its secrets encrypted. Fails closed: without Secrets nothing is saved.
	 *
	 * @param array<string, mixed> $values Plain values.
	 * @return bool Whether the values were saved.
	 */
	private static function persist( array $values ): bool {
		if ( ! class_exists( Secrets::class ) ) {
			return false;
		}

		update_option( self::OPTION, Secrets::encrypt_keys( $values, self::SECRET_KEYS ), false );

		return true;
	}
}
