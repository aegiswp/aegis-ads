<?php
/**
 * GitHub Plugin Updater
 *
 * Offers Aegis Ads updates from the latest GitHub release through WordPress
 * core's native update flow. The plugin declares
 * `Update URI: https://www.atmostfear-entertainment.com/aegis/plugin/` in aegis-ads.php,
 * so core skips WordPress.org for it and asks the
 * `update_plugins_www.atmostfear-entertainment.com` filter instead.
 * Core then compares versions and shows the usual "update now" links, Dashboard →
 * Updates entry, and the auto-update toggle; the update itself installs the
 * release's aegis-ads.zip asset, checked against the release's aegis-ads.zip.sha256
 * asset when there is one. The "View details" popup reads `plugins_api`, which
 * is answered from the cached release so GitHub never has to load in a frame.
 *
 * Releases are read from GitHub's API without a token, so an update is offered
 * only while the repository's releases are publicly readable. For a private
 * repository GitHub answers 404 and the plugin shows no update.
 *
 * @package Aegis\Ads\Admin
 */

declare(strict_types=1);

namespace Aegis\Ads\Admin;

use stdClass;
use WP_Error;
use function add_action;
use function add_filter;
use function apply_filters;
use function current_user_can;
use function delete_site_transient;
use function download_url;
use function esc_html;
use function esc_html__;
use function get_site_transient;
use function hash_equals;
use function hash_file;
use function in_array;
use function is_array;
use function is_object;
use function is_string;
use function is_wp_error;
use function json_decode;
use function ltrim;
use function plugin_basename;
use function preg_match;
use function set_site_transient;
use function str_contains;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;
use function wp_delete_file;
use function wp_parse_url;
use function wp_remote_get;
use function wp_remote_retrieve_body;
use function wp_remote_retrieve_response_code;
use function wp_safe_remote_get;
use function wpautop;
use const Aegis\Ads\FILE;
use const Aegis\Ads\PLUGIN_URL;
use const Aegis\Ads\VERSION;

/**
 * Supplies update data for Aegis Ads from GitHub releases.
 */
final class GitHubUpdater {

	public const PLUGIN_SLUG = 'aegis-ads';

	/**
	 * GitHub repository in owner/name form.
	 */
	public const REPOSITORY = 'aegiswp/aegis-ads';

	/**
	 * Release asset installed on update. Its top-level folder must be "aegis-ads/".
	 */
	public const ASSET_NAME = 'aegis-ads.zip';

	/**
	 * Release asset holding the SHA-256 of ASSET_NAME (`sha256sum` output).
	 */
	public const CHECKSUM_NAME = 'aegis-ads.zip.sha256';

	/**
	 * Site transient caching the latest release.
	 */
	public const CACHE_KEY = 'aegis_ads_github_release';

	/**
	 * Seconds to cache a successful lookup.
	 */
	public const CACHE_TTL = 6 * HOUR_IN_SECONDS;

	/**
	 * Seconds to cache a failed lookup, so GitHub's unauthenticated rate limit is respected.
	 */
	public const ERROR_TTL = 30 * MINUTE_IN_SECONDS;

	/**
	 * Generic user agent: GitHub requires one, and it must not reveal the site.
	 */
	private const USER_AGENT = 'Aegis-Ads-Updater';

	/**
	 * Register update hooks.
	 *
	 * Runs on every request (not only admin): core also checks for updates from cron.
	 */
	public function init(): void {
		add_filter( 'update_plugins_' . (string) wp_parse_url( PLUGIN_URL, PHP_URL_HOST ), array( $this, 'filter_update' ), 10, 3 );
		add_filter( 'plugins_api', array( $this, 'filter_plugin_info' ), 10, 3 );
		add_filter( 'upgrader_pre_download', array( $this, 'verify_download' ), 10, 2 );
		add_action( 'upgrader_process_complete', array( $this, 'flush_cache' ) );
	}

	/**
	 * Whether a value is a GitHub repository in owner/name form.
	 *
	 * @param string $repository Candidate.
	 */
	public static function is_valid_repository( string $repository ): bool {
		if ( 1 !== preg_match( '#^([A-Za-z0-9_.-]+)/([A-Za-z0-9_.-]+)$#', $repository, $parts ) ) {
			return false;
		}

		return ! in_array( $parts[1], array( '.', '..' ), true ) && ! in_array( $parts[2], array( '.', '..' ), true );
	}

	/**
	 * Whether a URL is the named asset of a release of this repository, served over HTTPS by github.com.
	 *
	 * Anything else in a GitHub response (another host, another repository, a source zipball) is not installed.
	 *
	 * @param string $url        URL from the release data.
	 * @param string $repository Repository in owner/name form.
	 * @param string $asset      Asset file name.
	 */
	public static function is_trusted_asset_url( string $url, string $repository, string $asset ): bool {
		if ( ! self::is_valid_repository( $repository ) ) {
			return false;
		}

		$parts = wp_parse_url( $url );

		if ( ! is_array( $parts ) || 'https' !== ( $parts['scheme'] ?? '' ) || 'github.com' !== strtolower( (string) ( $parts['host'] ?? '' ) ) ) {
			return false;
		}

		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['port'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) ) {
			return false;
		}

		$path = (string) ( $parts['path'] ?? '' );

		return str_starts_with( $path, '/' . $repository . '/releases/download/' )
			&& '/' . $asset === substr( $path, -strlen( $asset ) - 1 )
			&& ! str_contains( $path, '..' );
	}

	/**
	 * The hash in a `sha256sum` file ("<hash>  <file name>"), lowercase, or '' when it is not one.
	 *
	 * @param string $contents File contents.
	 */
	public static function parse_checksum( string $contents ): string {
		return 1 === preg_match( '/^\s*([0-9a-fA-F]{64})(?:\s|$)/', $contents, $match ) ? strtolower( $match[1] ) : '';
	}

	/**
	 * Provide update data for core's Update URI flow.
	 *
	 * @param array<string, mixed>|false $update      Update data from earlier callbacks, or false.
	 * @param array<string, mixed>       $plugin_data Plugin headers.
	 * @param string                     $plugin_file Plugin file relative to the plugins directory.
	 *
	 * @return array<string, mixed>|false
	 */
	public function filter_update( $update, array $plugin_data, string $plugin_file ) {
		if ( plugin_basename( FILE ) !== $plugin_file ) {
			return $update;
		}

		$release = $this->get_release();

		if ( null === $release ) {
			return $update;
		}

		return array(
			'slug'    => self::PLUGIN_SLUG,
			'version' => $release['version'],
			'url'     => PLUGIN_URL,
			'package' => $release['package'],
		);
	}

	/**
	 * Answer core's "View details" popup for the plugin from the cached release.
	 *
	 * @param false|object|array<string, mixed> $result Result from earlier callbacks, or false.
	 * @param string                            $action API action requested.
	 * @param object                            $args   Request arguments.
	 *
	 * @return false|object|array<string, mixed>
	 */
	public function filter_plugin_info( $result, string $action, $args ) {
		if ( 'plugin_information' !== $action || ! is_object( $args ) || self::PLUGIN_SLUG !== ( $args->slug ?? '' ) ) {
			return $result;
		}

		$release = $this->get_release();
		$info    = new stdClass();

		$info->name     = 'Aegis Ads';
		$info->slug     = self::PLUGIN_SLUG;
		$info->author   = '<a href="https://www.atmostfear-entertainment.com/">Atmostfear Entertainment</a>';
		$info->homepage = PLUGIN_URL;

		// Answer even without a release, so core never shows an unrelated WordPress.org plugin named "aegis-ads".
		if ( null === $release ) {
			$info->version  = VERSION;
			$info->sections = array(
				'changelog' => '<p>' . esc_html__( 'Release notes are not available right now.', 'aegis-ads' ) . '</p>',
			);

			return $info;
		}

		$notes = '' !== $release['notes'] ? wpautop( esc_html( $release['notes'] ) ) : '<p>' . esc_html( $release['name'] ) . '</p>';

		$info->version       = $release['version'];
		$info->download_link = $release['package'];
		$info->last_updated  = $release['published'];
		$info->sections      = array( 'changelog' => $notes );

		return $info;
	}

	/**
	 * Check the downloaded release zip against the release's published SHA-256, when the release has one.
	 *
	 * Core has no checksum step for third-party packages, so this takes over the download of our own package.
	 * Returning false leaves every other package, and a release without a checksum asset, to core.
	 *
	 * @param bool|string|WP_Error $reply   Earlier result; false to let core download.
	 * @param string               $package Package URL core is about to download.
	 *
	 * @return bool|string|WP_Error
	 */
	public function verify_download( $reply, $package ) {
		if ( false !== $reply || ! is_string( $package ) ) {
			return $reply;
		}

		$release = $this->get_release();

		if ( null === $release || $package !== $release['package'] || '' === $release['checksum'] ) {
			return $reply;
		}

		$response = wp_safe_remote_get(
			$release['checksum'],
			array(
				'timeout'    => 10,
				'user-agent' => self::USER_AGENT,
			)
		);
		$expected = is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response )
			? ''
			: self::parse_checksum( (string) wp_remote_retrieve_body( $response ) );

		if ( '' === $expected ) {
			return new WP_Error( 'aegis_ads_checksum_missing', esc_html__( 'The update could not be checked against its published checksum, so it was not installed.', 'aegis-ads' ) );
		}

		$file = download_url( $package );

		if ( is_wp_error( $file ) ) {
			return $file;
		}

		if ( ! hash_equals( $expected, (string) hash_file( 'sha256', $file ) ) ) {
			wp_delete_file( $file );

			return new WP_Error( 'aegis_ads_checksum_mismatch', esc_html__( 'The downloaded update does not match its published checksum, so it was not installed.', 'aegis-ads' ) );
		}

		return $file;
	}

	/**
	 * Latest published release, cached.
	 *
	 * "Check again" on Dashboard → Updates (force-check) bypasses the cache.
	 *
	 * @return array{version: string, package: string, checksum: string, name: string, notes: string, published: string}|null
	 */
	public function get_release(): ?array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only cache bypass, mirrors core's force-check.
		$force  = ! empty( $_GET['force-check'] ) && current_user_can( 'update_plugins' );
		$cached = $force ? false : get_site_transient( self::CACHE_KEY );

		if ( is_array( $cached ) && empty( $cached['version'] ) ) {
			return null;
		}

		if ( is_array( $cached ) && $this->is_trusted( $cached ) ) {
			return $cached;
		}

		$release = $this->fetch_release();

		set_site_transient( self::CACHE_KEY, $release ?? array( 'error' => true ), null === $release ? self::ERROR_TTL : self::CACHE_TTL );

		return $release;
	}

	/**
	 * Repository to update from: the filtered value when it is well formed, else the default.
	 */
	private function repository(): string {
		/**
		 * Filters the GitHub repository the plugin updates from.
		 *
		 * @param string $repository Repository in owner/name form.
		 */
		$repository = apply_filters( 'aegis_ads_update_repository', self::REPOSITORY );

		return is_string( $repository ) && self::is_valid_repository( $repository ) ? $repository : self::REPOSITORY;
	}

	/**
	 * Whether cached release data still points at this repository's assets.
	 *
	 * @param array<string, mixed> $release Release data.
	 */
	private function is_trusted( array $release ): bool {
		$repository = $this->repository();

		return isset( $release['package'], $release['checksum'] )
			&& is_string( $release['package'] )
			&& is_string( $release['checksum'] )
			&& self::is_trusted_asset_url( $release['package'], $repository, self::ASSET_NAME )
			&& ( '' === $release['checksum'] || self::is_trusted_asset_url( $release['checksum'], $repository, self::CHECKSUM_NAME ) );
	}

	/**
	 * Query GitHub for the latest non-draft, non-prerelease release with the plugin asset.
	 *
	 * @return array{version: string, package: string, checksum: string, name: string, notes: string, published: string}|null
	 */
	private function fetch_release(): ?array {
		$repository = $this->repository();

		$response = wp_remote_get(
			'https://api.github.com/repos/' . $repository . '/releases/latest',
			array(
				'timeout'    => 10,
				'user-agent' => self::USER_AGENT,
				'headers'    => array(
					'Accept'     => 'application/vnd.github+json',
					'User-Agent' => self::USER_AGENT,
				),
			)
		);

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}

		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $data ) || ! empty( $data['draft'] ) || ! empty( $data['prerelease'] ) ) {
			return null;
		}

		$version = ltrim( (string) ( $data['tag_name'] ?? '' ), 'vV' );

		if ( ! preg_match( '/^\d+\.\d+(\.\d+)?([.-][0-9A-Za-z.-]+)?$/', $version ) ) {
			return null;
		}

		$package  = '';
		$checksum = '';

		foreach ( (array) ( $data['assets'] ?? array() ) as $asset ) {
			if ( ! is_array( $asset ) ) {
				continue;
			}

			$name = (string) ( $asset['name'] ?? '' );
			$url  = (string) ( $asset['browser_download_url'] ?? '' );

			if ( self::ASSET_NAME === $name && self::is_trusted_asset_url( $url, $repository, self::ASSET_NAME ) ) {
				$package = $url;
			} elseif ( self::CHECKSUM_NAME === $name && self::is_trusted_asset_url( $url, $repository, self::CHECKSUM_NAME ) ) {
				$checksum = $url;
			}
		}

		// Without the packaged asset there is nothing safe to install (source zipballs use another folder name).
		if ( '' === $package ) {
			return null;
		}

		return array(
			'version'   => $version,
			'package'   => $package,
			'checksum'  => $checksum,
			'name'      => (string) ( $data['name'] ?? $data['tag_name'] ?? '' ),
			'notes'     => (string) ( $data['body'] ?? '' ),
			'published' => (string) ( $data['published_at'] ?? '' ),
		);
	}

	/**
	 * Drop the cached release after any update, so the next check sees fresh data.
	 */
	public function flush_cache(): void {
		delete_site_transient( self::CACHE_KEY );
	}
}
