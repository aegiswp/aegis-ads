<?php
/**
 * Command Palette entries for the Ads Manager.
 *
 * @package Aegis\Ads
 */

declare(strict_types=1);

namespace Aegis\Ads\Admin;

use Aegis\Ads\Ads\Capabilities;
use Aegis\Ads\Frontend\Assets;

use function add_action;
use function admin_url;
use function current_user_can;
use function wp_add_inline_script;
use function wp_json_encode;
use function wp_script_is;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the commands for people who manage ads.
 */
final class Palette {

	private const HANDLE = 'aegis-ads-palette';

	/**
	 * Register hooks.
	 */
	public function init(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Load the commands on admin screens that have the Command Palette.
	 */
	public function enqueue(): void {
		if ( ! current_user_can( Capabilities::CAP ) || ! wp_script_is( 'wp-commands', 'registered' ) ) {
			return;
		}

		// Printed inline: ad blockers block file addresses that contain "ads".
		Assets::enqueue_inline_script( self::HANDLE, 'assets/admin/palette.js', array( 'wp-commands', 'wp-data', 'wp-dom-ready', 'wp-i18n' ) );
		wp_add_inline_script( self::HANDLE, 'window.aegisAdsPalette = ' . wp_json_encode( array( 'url' => admin_url( 'admin.php?page=' . App::PAGE ) ) ) . ';', 'before' );
	}
}
