<?php
/**
 * Aegis Ads bootstrap.
 *
 * @package Aegis\Ads
 */

declare( strict_types=1 );

namespace Aegis\Ads;

use Aegis\Ads\Admin\App;
use Aegis\Ads\Admin\EditorPanel;
use Aegis\Ads\Admin\Palette;
use Aegis\Ads\Admin\SettingsPage;
use Aegis\Ads\Ads\Capabilities;
use Aegis\Ads\Ads\Groups;
use Aegis\Ads\Widgets\AdWidget;
use Aegis\Ads\Ads\PostType;
use Aegis\Ads\Frontend\Amp;
use Aegis\Ads\Frontend\Cloak;
use Aegis\Ads\Frontend\Debug;
use Aegis\Ads\Insights\Looker;
use Aegis\Ads\Networks\Google;
use Aegis\Ads\Placements\Placer;
use Aegis\Ads\Blocks\Registry as Blocks;
use Aegis\Ads\Frontend\Assets;
use Aegis\Ads\Frontend\Optimizers;
use Aegis\Ads\Frontend\AdsTxt;
use Aegis\Ads\Frontend\Sponsored;
use Aegis\Ads\Insights\Stats;
use Aegis\Ads\Networks\Networks;
use Aegis\Ads\Patterns\Registry as Patterns;
use Aegis\Ads\Placements\Engine;
use Aegis\Ads\Placements\Placements;
use Aegis\Ads\Sales\Privacy;
use Aegis\Ads\Sales\Store;
use Aegis\Ads\Rest\Controller;
use function add_action;
use function defined;
use function do_action;
use function in_array;
use function is_admin;
use function sanitize_key;
use function wp_unslash;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Wires every Aegis Ads module.
 */
final class Plugin {

	/**
	 * Option holding the version whose activation steps last ran.
	 */
	public const VERSION_OPTION = 'aegis_ads_version';

	/**
	 * Boot.
	 */
	public function init(): void {
		( new PostType() )->init();
		Capabilities::init();
		( new Networks() )->init();
		( new Google() )->init();
		( new Engine() )->init();
		( new Placer() )->init();
		( new Groups() )->init();
		AdWidget::init();
		( new Assets() )->init();
		( new Optimizers() )->init();
		( new AdsTxt() )->init();
		( new Cloak() )->init();
		( new Debug() )->init();
		Amp::init();
		( new Sponsored() )->init();
		( new Stats() )->init();
		( new Looker() )->init();
		( new Controller() )->init();
		( new Palette() )->init();
		Cli::init();
		( new Blocks() )->init();
		( new Patterns() )->init();
		( new App() )->init();
		( new SettingsPage() )->init();
		( new EditorPanel() )->init();

		// Closing finished flights and refund handling must not stop when the licence lapses.
		( new Store() )->lifecycle();

		// Advertiser details stay on the site without a licence, so the privacy tools always cover them.
		( new Privacy() )->init();

		/**
		 * Fires once Aegis Ads has registered its modules, for add-ons that attach to it.
		 */
		do_action( 'aegis_ads_loaded' );

		// Offer this plugin's snippets in the Aegis Dash snippet library.
		add_filter(
			'aegis_snippet_library',
			static function ( array $entries ): array {
				$extra = include __DIR__ . '/Snippets/library.php';

				return array_merge( $entries, is_array( $extra ) ? $extra : array() );
			}
		);

		add_action( 'admin_notices', array( self::class, 'notice_outdated_pro' ) );
		add_action( 'admin_init', array( self::class, 'maybe_upgrade' ) );
		add_action( 'admin_init', array( Placements::class, 'ensure_starters' ), 1 );
		add_action( 'rest_api_init', array( Placements::class, 'ensure_starters' ), 1 );
	}

	/**
	 * Whether the current admin screen is one of these Aegis pages (`?page=`).
	 *
	 * @param string ...$pages Page slugs.
	 */
	public static function is_screen( string ...$pages ): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : '';

		return is_admin() && in_array( $page, $pages, true );
	}

	/**
	 * What an add-on has switched on. Empty without one.
	 *
	 * Aegis Ads never checks a license. Aegis Pro fills this list when its license is active:
	 * `refresh`, `adblock`, `click_fraud`, `groups`, `bidding`, `popup_triggers`, `insights`.
	 *
	 * @return list<string>
	 */
	public static function capabilities(): array {
		/**
		 * Filters the features an add-on provides.
		 *
		 * @param list<string> $capabilities Feature keys.
		 */
		$list = (array) apply_filters( 'aegis_ads_capabilities', array() );

		return array_values( array_unique( array_filter( $list, 'is_string' ) ) );
	}

	/**
	 * Whether one feature is switched on.
	 *
	 * @param string $capability Feature key.
	 */
	public static function can( string $capability ): bool {
		return in_array( $capability, self::capabilities(), true );
	}

	/**
	 * Aegis Pro is running but predates this list, so its features would stay off without a word.
	 */
	public static function notice_outdated_pro(): void {
		if ( ! defined( 'AEGIS_PRO_VERSION' ) || array() !== self::capabilities() || ! current_user_can( 'update_plugins' ) ) {
			return;
		}

		printf(
			'<div class="notice notice-warning"><p>%s</p></div>',
			esc_html__( 'Update Aegis Pro. This version of Aegis Ads needs a newer one, and its Pro features are off until then.', 'aegis-ads' )
		);
	}

	/**
	 * Create the stats table and starter placements; safe to run again.
	 */
	public static function activate(): void {
		Migrations::run();
		Placements::install_defaults();
		update_option( self::VERSION_OPTION, VERSION, false );
	}

	/**
	 * Run activation steps after an update that skipped the activation hook.
	 */
	public static function maybe_upgrade(): void {
		if ( get_option( self::VERSION_OPTION ) !== VERSION || Migrations::current() < max( array_keys( Migrations::steps() ) ) ) {
			self::activate();
		}
	}

	/**
	 * Deactivation: stop scheduled reports and A/B checks.
	 */
	public static function deactivate(): void {
		wp_unschedule_hook( 'aegis_ads_daily' );
	}
}
