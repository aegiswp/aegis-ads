<?php
/**
 * Aegis Ads screen under Aegis → Advertising.
 *
 * @package Aegis\Ads\Admin
 */

declare( strict_types=1 );

namespace Aegis\Ads\Admin;

use Aegis\Ads\Ads\Ad;
use Aegis\Ads\Ads\Capabilities;
use Aegis\Ads\Insights\Stats;
use Aegis\Ads\Ads\PostType;
use Aegis\Ads\Frontend\Assets;
use Aegis\Ads\Insights\Report;
use Aegis\Ads\Placements\Placements;
use Aegis\Ads\Plugin;
use Aegis\Ads\Rest\Controller;
use function __;
use function add_action;
use function add_filter;
use function add_menu_page;
use function add_submenu_page;
use function admin_url;
use function array_merge;
use function current_user_can;
use function esc_html_e;
use function get_current_screen;
use function get_permalink;
use function get_posts;
use function home_url;
use function number_format_i18n;
use function plugins_url;
use function rest_url;
use function sprintf;
use function wp_create_nonce;
use function wp_enqueue_media;
use function wp_enqueue_style;
use function wp_json_encode;
use function wp_script_is;
use function wp_set_script_translations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the Aegis Ads tab and renders the app container; assets/admin/app.js draws the rest.
 */
final class App {

	public const PAGE = 'aegis-ads';

	/**
	 * Register hooks.
	 */
	public function init(): void {
		add_filter( 'aegis_admin_tabs', array( $this, 'register_tab' ) );
		add_filter( 'aegis_dashboard_addons', array( $this, 'dashboard_card' ) );
		add_action( 'aegis_addon_set_features', array( $this, 'set_features' ), 10, 2 );
		add_filter( 'aegis_admin_docs_url', array( $this, 'docs_url' ), 10, 2 );
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_filter( 'aegis_admin_shell_screens', array( $this, 'shell_screens' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'in_admin_header', array( $this, 'own_notices' ), PHP_INT_MAX );
		add_filter( 'parent_file', array( $this, 'parent_file' ) );
		add_filter( 'submenu_file', array( $this, 'submenu_file' ) );
	}

	/**
	 * Dashboard tab.
	 *
	 * @param array<string, array<string, mixed>> $tabs Tabs.
	 * @return array<string, array<string, mixed>>
	 */
	public function register_tab( array $tabs ): array {
		$tabs['ads'] = array(
			'label'    => __( 'Advertising', 'aegis-ads' ),
			'url'      => admin_url( 'admin.php?page=' . self::PAGE ),
			'priority' => 26,
			'group'    => 'add-ons',
		);

		return $tabs;
	}

	/**
	 * `aegis_addon_set_features` callback: the Aegis dashboard switch for this add-on.
	 *
	 * @param string $slug Add-on key.
	 * @param bool   $on   Target state.
	 */
	public function set_features( $slug, $on ): void {
		if ( 'ads' === (string) $slug && current_user_can( 'manage_options' ) ) {
			\Aegis\Ads\Settings::set_all( (bool) $on );
		}
	}

	/**
	 * Card on the Aegis dashboard: the last 30 days.
	 *
	 * @param array<string, array<string, string>> $addons Cards.
	 * @return array<string, array<string, string>>
	 */
	public function dashboard_card( array $addons ): array {
		[ $from, $to ] = Stats::range( 30 );
		$totals        = Stats::totals( $from, $to );

		$addons['ads'] = array(
			'features'     => \Aegis\Ads\Settings::feature_counts(),
			'label'        => __( 'Advertising', 'aegis-ads' ),
			'icon'         => 'megaphone',
			'summary'      => sprintf(
				/* translators: 1: impressions, 2: clicks */
				__( '%1$s impressions · %2$s clicks, last 30 days', 'aegis-ads' ),
				number_format_i18n( $totals['impressions'] ),
				number_format_i18n( $totals['clicks'] )
			),
			'url'          => admin_url( 'admin.php?page=' . self::PAGE ),
			'action'       => __( 'Open Ads Manager', 'aegis-ads' ),
			'settings_url' => admin_url( 'admin.php?page=' . self::PAGE . '&tab=settings' ),
		);

		return $addons;
	}

	/**
	 * TopBar "Documentation" link opens the Aegis Ads docs.
	 *
	 * @param string $url  Documentation URL.
	 * @param string $page Page slug.
	 */
	public function docs_url( string $url, string $page ): string {
		return $page === self::PAGE ? \Aegis\Ads\DOCS_URL : $url;
	}

	/**
	 * Submenu.
	 */
	public function register_menu(): void {
		$cap = Capabilities::CAP;
		add_submenu_page( 'aegis-dashboard', __( 'Advertising', 'aegis-ads' ), __( 'Advertising', 'aegis-ads' ), $cap, self::PAGE, array( $this, 'render' ) );

		if ( current_user_can( $cap ) && ! current_user_can( 'manage_options' ) ) {
			add_menu_page( __( 'Advertising', 'aegis-ads' ), __( 'Advertising', 'aegis-ads' ), $cap, self::PAGE, array( $this, 'render' ), 'dashicons-megaphone', 58 );
		}
	}

	/**
	 * Keep Aegis → Advertising highlighted while editing a block ad.
	 *
	 * @param string $parent_file Parent file.
	 */
	public function parent_file( string $parent_file ): string {
		return $this->is_ad_screen() ? 'aegis-dashboard' : $parent_file;
	}

	/**
	 * Submenu highlight.
	 *
	 * @param string|null $submenu_file Submenu file.
	 */
	public function submenu_file( ?string $submenu_file ): ?string {
		return $this->is_ad_screen() ? self::PAGE : $submenu_file;
	}

	/**
	 * Whether the screen edits an ad.
	 */
	private function is_ad_screen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		return $screen && $screen->post_type === PostType::POST_TYPE;
	}

	/**
	 * Only Aegis notices on the Advertising screen.
	 */
	public function own_notices(): void {
		if ( Plugin::is_screen( self::PAGE ) ) {
			Notices::keep_aegis_only();
		}
	}

	/**
	 * App assets, on the Advertising screen only.
	 */
	public function enqueue(): void {
		if ( ! Plugin::is_screen( self::PAGE ) ) {
			return;
		}

		// Shared admin UI kit (frame, cards, stat tiles, menus), shipped with Aegis 1.0.3+.
		$ui     = wp_script_is( 'aegis-admin-ui', 'registered' ) ? array( 'aegis-admin-ui' ) : array();
		$styles = wp_style_is( 'aegis-dash-ui', 'registered' ) ? array( 'aegis-dash-ui' ) : $ui; // Aegis Dash before 1.2 has only the older handle.

		wp_enqueue_media();
		// The app's own CSS and JS print inline: ad blockers block URLs that contain "ads", which left this screen on "Loading Ads Manager…".
		Assets::enqueue_inline_style( 'aegis-ads-app', 'assets/admin/app.css', array_merge( $styles, array( 'dashicons' ) ) );
		wp_enqueue_style( 'aegis-ads', plugins_url( 'assets/css/ads.css', \Aegis\Ads\FILE ), array(), Assets::version( 'assets/css/ads.css' ) );
		Assets::enqueue_inline_script( 'aegis-ads-app', 'assets/admin/app.js', array_merge( $ui, array( 'wp-api-fetch', 'wp-i18n' ) ) );
		wp_set_script_translations( 'aegis-ads-app', 'aegis-ads', \Aegis\Ads\DIR . 'languages' );

		$types = array();

		foreach ( Ad::types() as $key => $type ) {
			$types[] = array( 'key' => $key ) + $type;
		}

		$placement_types = array();

		foreach ( Placements::types() as $key => $type ) {
			$placement_types[] = array( 'key' => $key ) + $type;
		}

		$sizes = array();

		foreach ( Ad::sizes() as $value => $label ) {
			$sizes[] = array(
				'value' => (string) $value,
				'label' => $label,
			);
		}

		$config = array(
			'restPath'       => '/aegis-ads/v1',
			'restUrl'        => rest_url( 'aegis-ads/v1/' ),
			'restNonce'      => wp_create_nonce( 'wp_rest' ),
			'sampleUrl'      => plugins_url( 'sample/aegis-ads.json', \Aegis\Ads\FILE ),
			'pro'            => array() !== Plugin::capabilities(),
			'licenseUrl'     => admin_url( 'admin.php?page=aegis-license' ),
			'presetsUrl'     => admin_url( 'admin.php?page=aegis-presets' ),
			'hooksUrl'       => admin_url( 'admin.php?page=aegis-hooks' ),
			'homeUrl'        => home_url( '/' ),
			'placeUrl'       => self::place_url(),
			'patternsUrl'    => admin_url( 'site-editor.php?path=%2Fpatterns' ),
			'canPhp'         => \Aegis\Ads\Ads\Ad::can_manage_php(),
			'canAdminister'  => current_user_can( 'manage_options' ),
			'canManage'      => current_user_can( \Aegis\Ads\Ads\Capabilities::CAP ),
			'unfiltered'     => current_user_can( 'unfiltered_html' ),
			'phpAllowed'     => \Aegis\Ads\Ads\Ad::can_manage_php(),
			'exportUrl'      => admin_url( 'admin-post.php?action=aegis_ads_export&_wpnonce=' . wp_create_nonce( 'aegis_ads_export' ) ),
			'adTypes'        => $types,
			'placementTypes' => $placement_types,
			'sizes'          => $sizes,
			'breakdowns'     => Report::breakdowns(),
		);

		wp_add_inline_script( 'aegis-ads-app', 'window.aegisAdsApp = ' . wp_json_encode( $config ) . ';', 'before' );
	}

	/**
	 * Page the on-page placer opens: the newest post, which has text to click. The front page often has none.
	 */
	private static function place_url(): string {
		$posts = get_posts(
			array(
				'numberposts'  => 1,
				'post_type'    => 'post',
				'post_status'  => 'publish',
				'has_password' => false,
				'fields'       => 'ids',
			)
		);
		$url   = $posts ? get_permalink( (int) $posts[0] ) : false;

		return $url ? (string) $url : home_url( '/' );
	}

	/**
	 * App container. The toolbar, canvas, and side panel are drawn by app.js.
	 * Settings is one of those tabs; its markup is parked here and moved into the canvas.
	 */
	public function render(): void {
		$state = wp_json_encode( Controller::app_state(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
		?>
		<div class="wrap aegis-admin-page aegis-ui-page aegis-ads-page">
			<h1 class="screen-reader-text"><?php esc_html_e( 'Advertising', 'aegis-ads' ); ?></h1>
			<script type="application/json" id="aegis-ads-boot"><?php echo $state; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON_HEX_* escapes markup. ?></script>
			<div id="aegis-ads-app" class="aegis-ui-frame aad aad-shell">
				<div class="aegis-ui-loading"><span class="spinner is-active"></span> <?php esc_html_e( 'Loading Ads Manager…', 'aegis-ads' ); ?></div>
			</div>
			<div id="aegis-ads-settings" hidden>
				<?php ( new SettingsPage() )->render_page(); ?>
			</div>
			<noscript><p><?php esc_html_e( 'The Ads Manager needs JavaScript.', 'aegis-ads' ); ?></p></noscript>
		</div>
		<?php
	}

	/**
	 * Put the screen in the Aegis Dash frame, with its sections in the section list.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, array<string, mixed>> $screens Entries keyed by page slug.
	 * @return array<string, array<string, mixed>>
	 */
	public function shell_screens( array $screens ): array {
		$screens[ self::PAGE ] = array(
			'area'     => 'plugins',
			'frame'    => 'dash',
			'sections' => self::sections(),
		);

		return $screens;
	}

	/**
	 * What Aegis Dash lists under Advertising. An id is a tab's key, or `settings-` and a Settings section's key.
	 *
	 * @since 1.0.0
	 *
	 * @return list<array{id: string, label: string, icon: string, group: string}>
	 */
	public static function sections(): array {
		$section = static fn ( string $id, string $label, string $icon, string $group = '' ): array => array(
			'id'    => $id,
			'label' => $label,
			'icon'  => $icon,
			'group' => $group,
		);

		$list = array(
			$section( 'overview', __( 'Overview', 'aegis-ads' ), 'dashboard' ),
			$section( 'ads', __( 'Ads', 'aegis-ads' ), 'advertising', __( 'Delivery', 'aegis-ads' ) ),
			$section( 'placements', __( 'Placements', 'aegis-ads' ), 'layout', __( 'Delivery', 'aegis-ads' ) ),
			$section( 'groups', __( 'Groups', 'aegis-ads' ), 'randomize', __( 'Delivery', 'aegis-ads' ) ),
			$section( 'networks', __( 'Networks', 'aegis-ads' ), 'networking', __( 'Supply', 'aegis-ads' ) ),
			$section( 'adstxt', __( 'ads.txt', 'aegis-ads' ), 'file-text', __( 'Supply', 'aegis-ads' ) ),
			$section( 'advertisers', __( 'Advertisers', 'aegis-ads' ), 'businessperson', __( 'Direct Sales', 'aegis-ads' ) ),
			$section( 'packages', __( 'Packages', 'aegis-ads' ), 'cart', __( 'Direct Sales', 'aegis-ads' ) ),
			$section( 'insights', __( 'Insights', 'aegis-ads' ), 'chart-bar', __( 'Insights', 'aegis-ads' ) ),
		);

		$icons = array(
			'consent'     => 'shield-check',
			'suppression' => 'eye-off',
			'sponsored'   => 'award',
			'insights'    => 'chart-bar',
			'refresh'     => 'update',
			'adblock'     => 'privacy',
			'clickfraud'  => 'shield',
			'developers'  => 'code',
		);

		foreach ( SettingsPage::sections() as $id => [ $label ] ) {
			$list[] = $section( 'settings-' . $id, $label, $icons[ $id ] ?? 'settings', __( 'Settings', 'aegis-ads' ) );
		}

		return $list;
	}
}
