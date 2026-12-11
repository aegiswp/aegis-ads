<?php
declare( strict_types=1 );

namespace AegisAds\Tests\Unit\Core;

use Aegis\Ads\Admin\GitHubUpdater;
use AegisAds\Tests\Support\CoreState;
use AegisTests\Framework\Wp;
use PHPUnit\Framework\TestCase;
use WP_Error;

/**
 * Which repository, host, and files the updater trusts.
 */
final class GitHubUpdaterTest extends TestCase {

	private const API     = 'https://api.github.com/repos/aegiswp/aegis-ads/releases/latest';
	private const PACKAGE = 'https://github.com/aegiswp/aegis-ads/releases/download/v1.2.0/aegis-ads.zip';
	private const SUM     = 'https://github.com/aegiswp/aegis-ads/releases/download/v1.2.0/aegis-ads.zip.sha256';

	protected function setUp(): void {
		CoreState::reset();
		Wp::reset();
		unset( $_GET['force-check'] );
	}

	protected function tearDown(): void {
		CoreState::reset();
		Wp::reset();
	}

	/**
	 * @param array<int, array{name: string, browser_download_url: string}> $assets Release assets.
	 */
	private function release( array $assets, string $url = self::API ): void {
		CoreState::$responses[ $url ] = array(
			'code' => 200,
			'body' => (string) json_encode(
				array(
					'tag_name'     => 'v1.2.0',
					'name'         => 'Aegis Ads 1.2.0',
					'body'         => 'Notes',
					'published_at' => '2026-11-01T00:00:00Z',
					'assets'       => $assets,
				)
			),
		);
	}

	/**
	 * @return array{name: string, browser_download_url: string}
	 */
	private static function asset( string $name, string $url ): array {
		return array(
			'name'                 => $name,
			'browser_download_url' => $url,
		);
	}

	/**
	 * @dataProvider repositories
	 */
	public function test_repository_names_are_checked( string $repository, bool $valid ): void {
		$this->assertSame( $valid, GitHubUpdater::is_valid_repository( $repository ) );
	}

	/**
	 * @return array<string, array{0: string, 1: bool}>
	 */
	public static function repositories(): array {
		return array(
			'default'          => array( 'aegiswp/aegis-ads', true ),
			'dots and dashes'  => array( 'my-org/my.repo_2', true ),
			'no owner'         => array( 'ads', false ),
			'three parts'      => array( 'a/b/c', false ),
			'traversal'        => array( '../ads', false ),
			'dot name'         => array( 'aegiswp/..', false ),
			'a query'          => array( 'aegiswp/aegis-ads?x=1', false ),
			'a host'           => array( 'evil.example/ads/', false ),
			'whitespace'       => array( 'aegiswp/aegis-ads ', false ),
			'empty'            => array( '', false ),
		);
	}

	/**
	 * @dataProvider asset_urls
	 */
	public function test_only_release_assets_of_this_repository_on_github_are_trusted( string $url, bool $trusted ): void {
		$this->assertSame( $trusted, GitHubUpdater::is_trusted_asset_url( $url, 'aegiswp/aegis-ads', 'aegis-ads.zip' ) );
	}

	/**
	 * @return array<string, array{0: string, 1: bool}>
	 */
	public static function asset_urls(): array {
		return array(
			'the real asset'          => array( self::PACKAGE, true ),
			'host in capitals'        => array( 'https://GitHub.com/aegiswp/aegis-ads/releases/download/v1/aegis-ads.zip', true ),
			'plain http'              => array( 'http://github.com/aegiswp/aegis-ads/releases/download/v1/aegis-ads.zip', false ),
			'another host'            => array( 'https://evil.example/aegiswp/aegis-ads/releases/download/v1/aegis-ads.zip', false ),
			'lookalike host'          => array( 'https://github.com.evil.example/aegiswp/aegis-ads/releases/download/v1/aegis-ads.zip', false ),
			'user info'               => array( 'https://github.com@evil.example/aegiswp/aegis-ads/releases/download/v1/aegis-ads.zip', false ),
			'another repository'      => array( 'https://github.com/someone/else/releases/download/v1/aegis-ads.zip', false ),
			'a source zipball'        => array( 'https://github.com/aegiswp/aegis-ads/archive/refs/tags/v1.zip', false ),
			'another file'            => array( 'https://github.com/aegiswp/aegis-ads/releases/download/v1/other.zip', false ),
			'a longer file name'      => array( 'https://github.com/aegiswp/aegis-ads/releases/download/v1/not-aegis-ads.zip', false ),
			'a query'                 => array( 'https://github.com/aegiswp/aegis-ads/releases/download/v1/aegis-ads.zip?x=1', false ),
			'a port'                  => array( 'https://github.com:8443/aegiswp/aegis-ads/releases/download/v1/aegis-ads.zip', false ),
			'path traversal'          => array( 'https://github.com/aegiswp/aegis-ads/releases/download/../../../evil/aegis-ads.zip', false ),
			'not a url'               => array( 'aegis-ads.zip', false ),
		);
	}

	public function test_an_invalid_repository_never_trusts_anything(): void {
		$this->assertFalse( GitHubUpdater::is_trusted_asset_url( self::PACKAGE, '../x', 'aegis-ads.zip' ) );
	}

	public function test_checksum_files_are_parsed_in_sha256sum_format(): void {
		$hash = str_repeat( 'AB', 32 );

		$this->assertSame( strtolower( $hash ), GitHubUpdater::parse_checksum( $hash . "  aegis-ads.zip\n" ) );
		$this->assertSame( '', GitHubUpdater::parse_checksum( 'not a hash' ) );
		$this->assertSame( '', GitHubUpdater::parse_checksum( str_repeat( 'a', 63 ) ), 'Too short.' );
		$this->assertSame( '', GitHubUpdater::parse_checksum( str_repeat( 'a', 65 ) ), 'Too long.' );
		$this->assertSame( '', GitHubUpdater::parse_checksum( '' ) );
	}

	public function test_a_release_with_the_trusted_asset_is_offered(): void {
		$this->release(
			array(
				self::asset( 'aegis-ads.zip', self::PACKAGE ),
				self::asset( 'aegis-ads.zip.sha256', self::SUM ),
			)
		);

		$release = ( new GitHubUpdater() )->get_release();

		$this->assertSame( '1.2.0', $release['version'] );
		$this->assertSame( self::PACKAGE, $release['package'] );
		$this->assertSame( self::SUM, $release['checksum'] );
	}

	public function test_a_package_url_on_another_host_is_not_offered(): void {
		$this->release( array( self::asset( 'aegis-ads.zip', 'https://evil.example/aegiswp/aegis-ads/releases/download/v1.2.0/aegis-ads.zip' ) ) );

		$this->assertNull( ( new GitHubUpdater() )->get_release() );
	}

	public function test_an_untrusted_checksum_url_is_dropped_but_the_package_is_still_offered(): void {
		$this->release(
			array(
				self::asset( 'aegis-ads.zip', self::PACKAGE ),
				self::asset( 'aegis-ads.zip.sha256', 'http://evil.example/aegis-ads.zip.sha256' ),
			)
		);

		$release = ( new GitHubUpdater() )->get_release();

		$this->assertSame( self::PACKAGE, $release['package'] );
		$this->assertSame( '', $release['checksum'] );
	}

	public function test_the_request_uses_a_generic_user_agent_without_the_site_address(): void {
		$this->release( array( self::asset( 'aegis-ads.zip', self::PACKAGE ) ) );

		( new GitHubUpdater() )->get_release();

		$args = CoreState::$requests[0]['args'];

		$this->assertSame( 'Aegis-Ads-Updater', $args['user-agent'] );
		$this->assertSame( 'Aegis-Ads-Updater', $args['headers']['User-Agent'] );
	}

	public function test_a_malformed_repository_from_the_filter_falls_back_to_the_default(): void {
		Wp::$filter_results['aegis_ads_update_repository'] = '../../evil/repo?x=';
		$this->release( array( self::asset( 'aegis-ads.zip', self::PACKAGE ) ) );

		( new GitHubUpdater() )->get_release();

		$this->assertSame( self::API, CoreState::$requests[0]['url'] );
	}

	public function test_a_well_formed_repository_from_the_filter_is_used_and_its_assets_are_required(): void {
		Wp::$filter_results['aegis_ads_update_repository'] = 'fork/ads-fork';
		$this->release( array( self::asset( 'aegis-ads.zip', 'https://github.com/fork/ads-fork/releases/download/v1.2.0/aegis-ads.zip' ) ), 'https://api.github.com/repos/fork/ads-fork/releases/latest' );

		$release = ( new GitHubUpdater() )->get_release();

		$this->assertSame( 'https://api.github.com/repos/fork/ads-fork/releases/latest', CoreState::$requests[0]['url'] );
		$this->assertSame( '1.2.0', $release['version'] );
	}

	public function test_a_cached_release_for_another_repository_is_not_reused(): void {
		CoreState::$site_transients[ GitHubUpdater::CACHE_KEY ] = array(
			'version'   => '9.9.9',
			'package'   => 'https://github.com/someone/else/releases/download/v9.9.9/aegis-ads.zip',
			'checksum'  => '',
			'name'      => '',
			'notes'     => '',
			'published' => '',
		);
		$this->release( array( self::asset( 'aegis-ads.zip', self::PACKAGE ) ) );

		$release = ( new GitHubUpdater() )->get_release();

		$this->assertSame( '1.2.0', $release['version'], 'The stale entry is ignored and GitHub is asked again.' );
	}

	public function test_update_data_is_only_given_for_this_plugin(): void {
		$this->release( array( self::asset( 'aegis-ads.zip', self::PACKAGE ) ) );
		$updater = new GitHubUpdater();

		$this->assertFalse( $updater->filter_update( false, array(), 'other-plugin/other-plugin.php' ) );
		$this->assertSame( self::PACKAGE, $updater->filter_update( false, array(), 'aegis-ads/aegis-ads.php' )['package'] );
	}

	public function test_a_download_that_matches_the_published_checksum_is_handed_to_core(): void {
		$this->release(
			array(
				self::asset( 'aegis-ads.zip', self::PACKAGE ),
				self::asset( 'aegis-ads.zip.sha256', self::SUM ),
			)
		);
		CoreState::$download_contents    = 'the real zip';
		CoreState::$responses[ self::SUM ] = array(
			'code' => 200,
			'body' => hash( 'sha256', 'the real zip' ) . "  aegis-ads.zip\n",
		);

		$file = ( new GitHubUpdater() )->verify_download( false, self::PACKAGE );

		$this->assertIsString( $file );
		$this->assertSame( 'the real zip', file_get_contents( $file ) );
		@unlink( $file ); // phpcs:ignore
	}

	public function test_a_download_that_does_not_match_the_checksum_is_refused_and_deleted(): void {
		$this->release(
			array(
				self::asset( 'aegis-ads.zip', self::PACKAGE ),
				self::asset( 'aegis-ads.zip.sha256', self::SUM ),
			)
		);
		CoreState::$download_contents    = 'a tampered zip';
		CoreState::$responses[ self::SUM ] = array(
			'code' => 200,
			'body' => hash( 'sha256', 'the real zip' ) . "  aegis-ads.zip\n",
		);

		$result = ( new GitHubUpdater() )->verify_download( false, self::PACKAGE );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertCount( 1, CoreState::$deleted_files );
	}

	public function test_an_unreadable_checksum_blocks_the_install(): void {
		$this->release(
			array(
				self::asset( 'aegis-ads.zip', self::PACKAGE ),
				self::asset( 'aegis-ads.zip.sha256', self::SUM ),
			)
		);
		CoreState::$responses[ self::SUM ] = array(
			'code' => 404,
			'body' => '',
		);

		$this->assertInstanceOf( WP_Error::class, ( new GitHubUpdater() )->verify_download( false, self::PACKAGE ) );
	}

	public function test_a_release_without_a_checksum_asset_and_other_packages_are_left_to_core(): void {
		$this->release( array( self::asset( 'aegis-ads.zip', self::PACKAGE ) ) );
		$updater = new GitHubUpdater();

		$this->assertFalse( $updater->verify_download( false, self::PACKAGE ) );
		$this->assertFalse( $updater->verify_download( false, 'https://downloads.wordpress.org/plugin/other.zip' ) );
	}
}
