<?php
declare( strict_types=1 );

namespace AegisAds\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * php -l cannot see a wrong or missing import; a typo only fails when the line runs.
 */
final class ImportsTest extends TestCase {

	public function test_every_plugin_class_import_resolves_to_a_file(): void {
		$root    = dirname( __DIR__, 2 );
		$prefix  = 'Aegis\\Ads\\';
		$missing = array();
		$files   = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . '/src', \FilesystemIterator::SKIP_DOTS ) );

		foreach ( $files as $file ) {
			if ( $file->getExtension() !== 'php' ) {
				continue;
			}

			preg_match_all( '/^use (Aegis[\\\\A-Za-z]+)(?: as \w+)?;/m', (string) file_get_contents( $file->getPathname() ), $found );

			foreach ( $found[1] as $class_name ) {
				if ( strncmp( $class_name, $prefix, strlen( $prefix ) ) !== 0 ) {
					if ( strncmp( $class_name, 'Aegis\\', 6 ) !== 0 ) {
						$missing[] = $file->getPathname() . ' imports ' . $class_name . ' (not a namespaced class)';
					}

					continue;
				}

				$path = $root . '/src/' . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';

				if ( ! is_file( $path ) ) {
					$missing[] = $file->getPathname() . ' imports ' . $class_name;
				}
			}
		}

		$this->assertSame( array(), $missing );
	}
}
