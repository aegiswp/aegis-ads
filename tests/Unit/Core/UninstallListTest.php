<?php
declare( strict_types=1 );

namespace AegisAds\Tests\Unit\Core;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Every option, post-meta key, and transient the plugin creates must be named in uninstall.php, either through the
 * class constant that owns it or as a literal. Reads the source; uninstall.php itself is not run.
 */
final class UninstallListTest extends TestCase {

	/**
	 * Names that are removed without being listed, with the reason.
	 *
	 * @var array<string, string>
	 */
	private const COVERED_ELSEWHERE = array(
		'_aegis_ads_report_token' => 'Term meta of advertisers; deleted with the term rows.',
		'_aegis_ads_report_hash'  => 'Term meta of campaigns; deleted with the term rows.',
		'_aegis_ads_report_issued' => 'Term meta of campaigns; deleted with the term rows.',
		'_aegis_ads_end'           => 'Term meta of campaigns; deleted with the term rows.',
		'_aegis_ads_user'         => 'Term meta of advertisers; deleted with the term rows.',
	);

	private static string $uninstall = '';

	/** @var array<string, string> Source of each file under src/, by relative path. */
	private static array $sources = array();

	public static function setUpBeforeClass(): void {
		$root            = dirname( __DIR__, 3 );
		self::$uninstall = (string) file_get_contents( $root . '/uninstall.php' );

		$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/src', RecursiveDirectoryIterator::SKIP_DOTS ) );

		foreach ( $files as $file ) {
			if ( 'php' === $file->getExtension() ) {
				self::$sources[ str_replace( $root . DIRECTORY_SEPARATOR, '', $file->getPathname() ) ] = (string) file_get_contents( $file->getPathname() );
			}
		}
	}

	/**
	 * Constants whose value is an Aegis Ads option, meta key, or transient: [class, constant, value].
	 *
	 * @return array<int, array{0: string, 1: string, 2: string}>
	 */
	private static function constants(): array {
		$found = array();

		foreach ( self::$sources as $source ) {
			if ( ! preg_match( '/^\s*(?:final\s+)?class\s+(\w+)/m', $source, $class ) ) {
				continue;
			}

			preg_match_all( '/^\s*(public|private|protected)?\s*const\s+(\w+)\s*=\s*\'(_?aegis_ads_[a-z_]+)\';/m', $source, $matches, PREG_SET_ORDER );

			foreach ( $matches as $match ) {
				$found[] = array( $class[1], $match[2], $match[3] );
			}
		}

		return $found;
	}

	public function test_the_scan_finds_the_constants_this_test_relies_on(): void {
		$values = array_column( self::constants(), 2 );

		foreach ( array( 'aegis_ads_settings', 'aegis_ads_bookings', 'aegis_ads_layouts', '_aegis_ads_suppress_placements', 'aegis_ads_github_release' ) as $expected ) {
			$this->assertContains( $expected, $values );
		}
	}

	public function test_every_owned_constant_is_removed_by_uninstall(): void {
		foreach ( self::constants() as [ $class, $constant, $value ] ) {
			if ( isset( self::COVERED_ELSEWHERE[ $value ] ) ) {
				continue;
			}

			$this->assertTrue(
				str_contains( self::$uninstall, $class . '::' . $constant ) || str_contains( self::$uninstall, "'" . $value . "'" ),
				"uninstall.php does not remove {$class}::{$constant} ('{$value}')."
			);
		}
	}

	public function test_every_option_written_with_a_literal_name_is_removed_by_uninstall(): void {
		$names   = array();
		$pattern = '/\b(?:add|update|delete)_(?:site_)?option\(\s*\'(aegis_ads_[a-z_]+)\'/';

		foreach ( self::$sources as $source ) {
			preg_match_all( $pattern, $source, $matches );
			$names = array_merge( $names, $matches[1] );
		}

		// No source writes one today, so check that the scan would see it.
		$this->assertSame( 1, preg_match( $pattern, "update_option( 'aegis_ads_example', 1 );" ) );

		foreach ( array_unique( $names ) as $name ) {
			$this->assertTrue( $this->is_listed( $name ), "uninstall.php does not remove the option '{$name}'." );
		}
	}

	public function test_every_meta_key_used_with_a_literal_name_is_removed_by_uninstall(): void {
		$names = array();

		foreach ( self::$sources as $source ) {
			preg_match_all( '/\'(_aegis_ads_[a-z_]+)\'/', $source, $matches );
			$names = array_merge( $names, $matches[1] );
		}

		foreach ( array_unique( $names ) as $name ) {
			if ( isset( self::COVERED_ELSEWHERE[ $name ] ) ) {
				continue;
			}

			$this->assertTrue( $this->is_listed( $name ), "uninstall.php does not remove the meta key '{$name}'." );
		}
	}

	public function test_the_plugins_transients_are_removed(): void {
		$this->assertStringContainsString( "'_transient_aegis_ads_'", self::$uninstall );
		$this->assertStringContainsString( "'_transient_timeout_aegis_ads_'", self::$uninstall );
	}

	public function test_the_role_and_capability_are_removed(): void {
		$this->assertStringContainsString( 'remove_role( Capabilities::ROLE )', self::$uninstall );
		$this->assertStringContainsString( 'remove_cap( Capabilities::CAP )', self::$uninstall );
	}

	/**
	 * Whether a literal name appears in uninstall.php, directly or as the constant that holds it.
	 */
	private function is_listed( string $name ): bool {
		if ( str_contains( self::$uninstall, "'" . $name . "'" ) ) {
			return true;
		}

		foreach ( self::constants() as [ $class, $constant, $value ] ) {
			if ( $value === $name && str_contains( self::$uninstall, $class . '::' . $constant ) ) {
				return true;
			}
		}

		return false;
	}
}
