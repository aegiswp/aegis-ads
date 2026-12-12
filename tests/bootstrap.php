<?php
/**
 * Bootstrap for the Aegis Ads unit tests.
 *
 * Loads the WordPress stand-ins (tests/Framework), the plugin's autoloader and any area-specific
 * stand-ins from tests/Support (one file per area).
 */

declare( strict_types=1 );

require_once __DIR__ . '/Framework/wordpress.php';

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}

require_once dirname( __DIR__ ) . '/src/autoload.php';

foreach ( glob( __DIR__ . '/Support/*.php' ) ?: [] as $aegis_ads_support_file ) {
	require_once $aegis_ads_support_file;
}
