<?php
/**
 * Bootstrap for the Aegis Ads unit tests.
 *
 * Reuses the theme's framework test stubs (WordPress function recorders), loads the plugin's autoloader and
 * any area-specific stand-ins from tests/Support (one file per area).
 */

declare( strict_types=1 );

$aegis_ads_theme_bootstrap = dirname( __DIR__, 3 ) . '/themes/aegis/tests/Framework/bootstrap.php';

if ( ! is_file( $aegis_ads_theme_bootstrap ) ) {
	fwrite( STDERR, "The theme's test bootstrap is missing: {$aegis_ads_theme_bootstrap}\n" );
	exit( 1 );
}

require_once $aegis_ads_theme_bootstrap;

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}

require_once dirname( __DIR__ ) . '/src/autoload.php';

foreach ( glob( __DIR__ . '/Support/*.php' ) ?: [] as $aegis_ads_support_file ) {
	require_once $aegis_ads_support_file;
}
