<?php
/**
 * Plugin Name:  Aegis Ads
 * Plugin URI:   https://www.atmostfear-entertainment.com/aegis/plugin/
 * Description:  Ads for Aegis sites — your own image, text, HTML, and block ads, ad networks (Google Ad Manager, AdSense, Media.net, Mediavine, Ezoic, Raptive, Broadstreet), placements, ads.txt, advertisers and campaigns, and Insights. Requires the Aegis theme and Aegis Dash.
 * Author:       Atmostfear Entertainment
 * Author URI:   https://www.atmostfear-entertainment.com/
 * Version:      1.0.0
 * License:      GPL-2.0-or-later
 * License URI:  https://www.gnu.org/licenses/gpl-2.0.html
 * Requires at least: 7.0
 * Requires PHP: 8.1
 * Requires Plugins: aegis-dash
 * Update URI:   https://www.atmostfear-entertainment.com/aegis/plugin/
 * Text Domain:  aegis-ads
 * Domain Path:  /languages
 *
 * @package Aegis\Ads
 */

declare( strict_types=1 );

namespace Aegis\Ads;

use function add_action;
use function add_filter;
use function add_shortcode;
use function __;
use function count;
use function dirname;
use function esc_html;
use function esc_html__;
use function esc_url;
use function load_plugin_textdomain;
use function plugin_basename;
use function printf;
use function register_activation_hook;
use function register_deactivation_hook;
use const DIRECTORY_SEPARATOR;

if ( ! defined( 'ABSPATH' ) ) {
	return;
}

const DIR     = __DIR__ . DIRECTORY_SEPARATOR;
const FILE    = __FILE__;
const VERSION = '1.0.0';

/** What add-ons can build on. Raised when Aegis Pro needs a newer Aegis Ads. */
const PRO_API = 1;

// Same address as the Update URI header above; the updater derives its filter name from it.
const PLUGIN_URL = 'https://www.atmostfear-entertainment.com/aegis/plugin/';
const DOCS_URL   = 'https://www.atmostfear-entertainment.com/docs/aegis/plugins/ads/';

require_once DIR . 'src/autoload.php';

// Updates from GitHub releases (Update URI header), even while Aegis Dash is inactive.
// The WordPress.org package leaves the class out, and WordPress.org supplies its updates.
if ( class_exists( __NAMESPACE__ . '\\Admin\\GitHubUpdater' ) ) {
	( new Admin\GitHubUpdater() )->init();
}

add_filter( 'plugin_row_meta', __NAMESPACE__ . '\\plugin_row_meta', 10, 2 );

// Feedback dialog on Deactivate (shown by Aegis Dash, which this one requires).
add_filter(
	'aegis_deactivation_feedback_plugins',
	static function ( array $plugins ): array {
		$plugins[ plugin_basename( FILE ) ] = array(
			'slug'    => 'aegis-ads',
			'name'    => 'Aegis Ads',
			'version' => VERSION,
		);

		return $plugins;
	}
);

add_action(
	'init',
	static function (): void {
		load_plugin_textdomain( 'aegis-ads', false, dirname( plugin_basename( FILE ) ) . '/languages' );
	},
	0
);

register_activation_hook( FILE, array( Plugin::class, 'activate' ) );
register_deactivation_hook( FILE, array( Plugin::class, 'deactivate' ) );

// Aegis Dash may load before or after this plugin (plugins load alphabetically), and Aegis Pro defines
// aegis_pro_is_licensed() on plugins_loaded:10, so decide what to boot at :20.
add_action( 'plugins_loaded', __NAMESPACE__ . '\\boot', 20 );

/**
 * Documentation link on Plugins → Installed Plugins.
 *
 * @param array<int, string> $links Links under the plugin description.
 * @param string             $file  Plugin basename.
 * @return array<int, string>
 */
function plugin_row_meta( array $links, string $file ): array {
	if ( plugin_basename( FILE ) !== $file ) {
		return $links;
	}

	$links[] = sprintf(
		'<a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a>',
		esc_url( DOCS_URL ),
		esc_html__( 'Documentation', 'aegis-ads' )
	);

	return $links;
}

/**
 * Boot Aegis Ads once the Aegis theme and Aegis Dash are available.
 *
 * Without either, show a notice and load nothing, so the dashboard
 * entry and every ad disappear together.
 */
function boot(): void {
	$missing = Requirements::missing();

	if ( $missing ) {
		// The ads disappear; a shortcode left in content must not show visitors its own text.
		add_shortcode( 'aegis_ad', '__return_empty_string' );

		add_action(
			'admin_notices',
			static function () use ( $missing ): void {
				if ( count( $missing ) > 1 ) {
					$message = __( 'Aegis Ads requires the Aegis theme and Aegis Dash 1.2 or newer. Activate both to use Aegis Ads. Your ads and settings are kept.', 'aegis-ads' );
				} elseif ( $missing[0] === 'theme' ) {
					$message = __( 'Aegis Ads requires the Aegis theme. Activate it, or a child of it, to use Aegis Ads. Your ads and settings are kept.', 'aegis-ads' );
				} else {
					$message = __( 'Aegis Ads requires Aegis Dash 1.2 or newer. Activate or update Aegis Dash to use Aegis Ads. Your ads and settings are kept.', 'aegis-ads' );
				}

				printf( '<div class="notice notice-warning is-dismissible"><p>%s</p></div>', esc_html( $message ) );
			}
		);

		return;
	}

	require_once DIR . 'src/functions.php';

	( new Plugin() )->init();
}
