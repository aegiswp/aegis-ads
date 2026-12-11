<?php
declare( strict_types=1 );

namespace AegisAds\Tests\Unit\Blocks;

use PHPUnit\Framework\TestCase;

/**
 * Lint-style checks over the pattern files and the sample package.
 */
final class PatternFilesTest extends TestCase {

	/**
	 * @return list<string>
	 */
	private static function files(): array {
		return glob( dirname( __DIR__, 3 ) . '/patterns/*.php' ) ?: array();
	}

	private static function sample(): string {
		return (string) file_get_contents( dirname( __DIR__, 3 ) . '/sample/aegis-ads.json' );
	}

	public function test_every_pattern_declares_the_standard_viewport_width(): void {
		$this->assertNotEmpty( self::files() );

		foreach ( self::files() as $file ) {
			$this->assertMatchesRegularExpression( '/^ \* Viewport Width: 1280\r?$/m', (string) file_get_contents( $file ), basename( $file ) );
		}
	}

	public function test_no_pattern_or_sample_uses_a_colour_slug_that_is_not_a_colour(): void {
		foreach ( self::files() as $file ) {
			$this->assertStringNotContainsString( 'surface-border', (string) file_get_contents( $file ), basename( $file ) );
		}

		$this->assertStringNotContainsString( 'surface-border', self::sample() );
	}

	public function test_the_sample_package_parses_and_references_only_registered_patterns(): void {
		$sample = json_decode( self::sample(), true );

		$this->assertIsArray( $sample );
		$this->assertSame( 'aegis-ads', $sample['format'] );

		$slugs = array();

		foreach ( self::files() as $file ) {
			$this->assertSame( 1, preg_match( '/^ \* Slug: (\S+)\r?$/m', (string) file_get_contents( $file ), $m ), basename( $file ) );
			$slugs[] = $m[1];
		}

		preg_match_all( '#aegis-ads/(?:slot|creative|media-kit)-[a-z0-9-]+#', self::sample(), $found );

		foreach ( array_unique( $found[0] ) as $slug ) {
			$this->assertContains( $slug, $slugs, $slug );
		}
	}

	public function test_the_sample_wide_creatives_match_their_patterns(): void {
		foreach ( array( 'creative-house-newsletter', 'creative-house-advertise', 'creative-native-card' ) as $file ) {
			$pattern = (string) file_get_contents( dirname( __DIR__, 3 ) . '/patterns/' . $file . '.php' );

			$this->assertStringContainsString( '"align":"wide"', $pattern, $file );
		}

		foreach ( array( 'Newsletter House Ad', 'Advertise With Us House Ad', 'Sponsored Card' ) as $name ) {
			$this->assertStringContainsString( '{\"metadata\":{\"name\":\"' . $name . '\"},\"align\":\"wide\"', self::sample(), $name );
		}
	}
}
