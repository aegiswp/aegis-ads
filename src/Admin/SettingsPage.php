<?php
/**
 * Settings screen of Aegis → Advertising.
 *
 * @package Aegis\Ads\Admin
 */

declare( strict_types=1 );

namespace Aegis\Ads\Admin;

use Aegis\Ads\Ads\Ad;
use Aegis\Ads\Ads\PostType;
use Aegis\Ads\Frontend\Assets;
use Aegis\Ads\Plugin;
use Aegis\Ads\Rest\Controller;
use Aegis\Ads\Settings;
use function __;
use function add_action;
use function check_ajax_referer;
use function checked;
use function current_user_can;
use function esc_attr;
use function esc_attr_e;
use function esc_html;
use function esc_html__;
use function esc_html_e;
use function esc_url;
use function get_posts;
use function in_array;
use function is_array;
use function selected;
use function wp_roles;
use function wp_send_json_error;
use function wp_send_json_success;
use function wp_unslash;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Every site-wide ad setting, using the Ads Manager's cards, fields, and switches.
 * Not an .aegis-settings-form: the free plugin would save those as its own settings.
 */
final class SettingsPage {

	/**
	 * Register hooks.
	 */
	public function init(): void {
		add_action( 'wp_ajax_aegis_ads_save_settings', array( $this, 'save' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Save script, on the Advertising screen (its settings live there).
	 */
	public function enqueue(): void {
		if ( ! Plugin::is_screen( App::PAGE ) ) {
			return;
		}

		Assets::enqueue_inline_script( 'aegis-ads-settings', 'assets/admin/settings.js', array( 'jquery' ) );
	}

	/**
	 * Section header, then the card body. The caller closes the body.
	 *
	 * @param string $title Title.
	 * @param string $desc  Description.
	 * @param string $icon  Dashicon.
	 * @param string $needs Feature an add-on must provide, or empty.
	 * @param bool   $flush Rows run to the card edges; false pads the body.
	 */
	private function header( string $title, string $desc, string $icon, string $needs = '', bool $flush = true ): void {
		$locked = '' !== $needs && ! Plugin::can( $needs );
		?>
		<div class="aegis-ui-card-head">
			<div>
				<h3><span class="dashicons dashicons-<?php echo esc_attr( $icon ); ?>" aria-hidden="true"></span><?php echo esc_html( $title ); ?></h3>
				<p><?php echo esc_html( $desc ); ?></p>
			</div>
			<?php if ( $locked ) : ?>
				<span class="aegis-pro-badge"><?php esc_html_e( 'Pro', 'aegis-ads' ); ?></span>
			<?php endif; ?>
		</div>
		<?php if ( $locked ) : ?>
			<div class="aegis-ui-locked">
				<span class="dashicons dashicons-lock" aria-hidden="true"></span>
				<span><?php esc_html_e( 'Available with Aegis Pro. Your settings are kept and apply as soon as Pro is active.', 'aegis-ads' ); ?></span>
				<a class="button aegis-ui-btn" href="<?php echo esc_url( admin_url( 'admin.php?page=aegis-license' ) ); ?>"><?php esc_html_e( 'Get Aegis Pro', 'aegis-ads' ); ?></a>
			</div>
		<?php endif; ?>
		<div class="aegis-ui-card-body<?php echo $flush ? ' aegis-ui-card-body--flush' : ''; ?><?php echo $locked ? ' is-locked' : ''; ?>">
		<?php
	}

	/**
	 * Switch row.
	 *
	 * @param string $key   Setting key.
	 * @param string $title Title.
	 * @param string $desc  Description.
	 */
	private function toggle( string $key, string $title, string $desc ): void {
		?>
		<div class="aegis-ui-setting">
			<div>
				<strong><?php echo esc_html( $title ); ?></strong>
				<?php if ( $desc !== '' ) : ?>
					<small><?php echo esc_html( $desc ); ?></small>
				<?php endif; ?>
			</div>
			<label class="aegis-ui-switch">
				<input type="checkbox" data-aad="<?php echo esc_attr( $key ); ?>" value="1" <?php checked( Settings::enabled( $key ) ); ?>>
				<span></span>
			</label>
		</div>
		<?php
	}

	/**
	 * Labelled control.
	 *
	 * @param string $title   Title.
	 * @param string $desc    Description.
	 * @param string $control Control HTML (escaped by the caller).
	 */
	private function field( string $title, string $desc, string $control ): void {
		// The visible title is not a <label>, so name the control for screen readers.
		if ( ! str_contains( $control, '<label' ) && ! str_contains( $control, 'aria-label' ) ) {
			$control = (string) preg_replace( '/<(input|select|textarea)\b/', '<$1 aria-label="' . esc_attr( $title ) . '"', $control, 1 );
		}
		?>
		<div class="aegis-ui-field">
			<span><?php echo esc_html( $title ); ?></span>
			<?php echo $control; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts. ?>
			<?php if ( $desc !== '' ) : ?>
				<small><?php echo esc_html( $desc ); ?></small>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Number input.
	 *
	 * @param string $key  Setting key.
	 * @param int    $min  Minimum.
	 * @param string $unit Unit label.
	 * @param string $step Step.
	 */
	private function number( string $key, int $min = 0, string $unit = '', string $step = '1' ): string {
		$html = '<span class="aegis-ui-unit-row"><input type="number" class="aegis-ui-input" min="' . esc_attr( (string) $min ) . '" step="' . esc_attr( $step ) . '" data-aad="' . esc_attr( $key ) . '" value="' . esc_attr( (string) Settings::get( $key ) ) . '">';

		if ( $unit !== '' ) {
			$html .= '<span class="aegis-ui-unit">' . esc_html( $unit ) . '</span>';
		}

		return $html . '</span>';
	}

	/**
	 * Text input.
	 *
	 * @param string $key         Setting key.
	 * @param string $placeholder Placeholder.
	 */
	private function text( string $key, string $placeholder = '' ): string {
		return '<input type="text" class="aegis-ui-input" data-aad="' . esc_attr( $key ) . '" value="' . esc_attr( (string) Settings::get( $key ) ) . '" placeholder="' . esc_attr( $placeholder ) . '">';
	}

	/**
	 * Select.
	 *
	 * @param string                    $key     Setting key.
	 * @param array<int|string, string> $options Options.
	 */
	private function select( string $key, array $options ): string {
		$html = '<select class="aegis-ui-input" data-aad="' . esc_attr( $key ) . '">';

		foreach ( $options as $value => $label ) {
			$html .= '<option value="' . esc_attr( (string) $value ) . '"' . selected( (string) Settings::get( $key ), (string) $value, false ) . '>' . esc_html( $label ) . '</option>';
		}

		return $html . '</select>';
	}

	/**
	 * Checkbox list saved as an array.
	 *
	 * @param string                    $key     Setting key.
	 * @param array<int|string, string> $options Options.
	 * @param bool                      $search  Add a filter box.
	 */
	private function checklist( string $key, array $options, bool $search = false ): string {
		$current = array_map( 'strval', (array) Settings::get( $key ) );
		$html    = $search ? '<input type="search" class="aegis-ui-input aad-checklist-filter" aria-label="' . esc_attr__( 'Filter the list', 'aegis-ads' ) . '" placeholder="' . esc_attr__( 'Filter…', 'aegis-ads' ) . '">' : '';
		$html   .= '<div class="aegis-ui-checks" data-aegis-ui-list="' . esc_attr( $key ) . '">';

		foreach ( $options as $value => $label ) {
			$html .= '<label class="aegis-ui-check"><input type="checkbox" value="' . esc_attr( (string) $value ) . '"' . checked( in_array( (string) $value, $current, true ), true, false ) . '> ' . esc_html( $label ) . '</label>';
		}

		if ( ! $options ) {
			$html .= '<p class="description">' . esc_html__( 'Nothing to choose yet.', 'aegis-ads' ) . '</p>';
		}

		return $html . '</div>';
	}

	/**
	 * The Settings sections: id => label and dashicon.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function sections(): array {
		return array(
			'general'     => array( __( 'General', 'aegis-ads' ), 'admin-generic' ),
			'consent'     => array( __( 'Consent', 'aegis-ads' ), 'shield' ),
			'suppression' => array( __( 'Suppression', 'aegis-ads' ), 'hidden' ),
			'sponsored'   => array( __( 'Sponsored Content', 'aegis-ads' ), 'awards' ),
			'insights'    => array( __( 'Insights', 'aegis-ads' ), 'chart-bar' ),
			'refresh'     => array( __( 'Ad Refresh', 'aegis-ads' ), 'update' ),
			'adblock'     => array( __( 'Ad-block Recovery', 'aegis-ads' ), 'privacy' ),
			'clickfraud'  => array( __( 'Click Fraud', 'aegis-ads' ), 'shield' ),
			'developers'  => array( __( 'Developers', 'aegis-ads' ), 'editor-code' ),
		);
	}

	/**
	 * The Settings screen.
	 */
	public function render_page(): void {
		$pro      = array() !== Plugin::capabilities();
		$sections = self::sections();
		?>
		<div class="aegis-ads-settings-page">
			<form method="post" action="#" class="aegis-ads-settings-form<?php echo $pro ? '' : ' is-free'; ?>">
				<header class="aegis-ui-head">
					<span class="aegis-ui-icon aegis-ui-icon--lg"><span class="dashicons dashicons-admin-settings" aria-hidden="true"></span></span>
					<div class="aegis-ui-head-text">
						<h2><?php esc_html_e( 'Settings', 'aegis-ads' ); ?></h2>
						<p><?php esc_html_e( 'How ads look, load, and stay off the pages where they should not appear.', 'aegis-ads' ); ?></p>
					</div>
				</header>
				<div class="aegis-ui-split">
					<nav class="aegis-ui-subnav" role="tablist" aria-label="<?php esc_attr_e( 'Settings Sections', 'aegis-ads' ); ?>">
						<?php foreach ( $sections as $id => [ $label, $icon ] ) : ?>
							<button type="button" class="aegis-ui-subnav-item<?php echo $id === 'general' ? ' is-active' : ''; ?>" role="tab" data-aad-section="<?php echo esc_attr( $id ); ?>" aria-selected="<?php echo $id === 'general' ? 'true' : 'false'; ?>">
								<span class="dashicons dashicons-<?php echo esc_attr( $icon ); ?>" aria-hidden="true"></span>
								<?php echo esc_html( $label ); ?>
								<?php if ( in_array( $id, array( 'refresh', 'adblock', 'clickfraud' ), true ) && ! Plugin::can( 'clickfraud' === $id ? 'click_fraud' : $id ) ) : ?>
									<span class="aegis-pro-badge"><?php esc_html_e( 'Pro', 'aegis-ads' ); ?></span>
								<?php endif; ?>
							</button>
						<?php endforeach; ?>
					</nav>
					<div class="aad-settings-sections">
				<?php
				$this->general();
				$this->consent();
				$this->suppression();
				$this->sponsored();
				$this->insights();
				$this->refresh();
				$this->adblock();
				$this->click_fraud();
				$this->developers();
				?>
						<div class="aegis-ui-savebar">
							<span class="aegis-ui-status aegis-ads-settings-status" role="status" aria-live="polite"></span>
							<button type="submit" class="button button-primary aegis-ui-btn"><?php esc_html_e( 'Save Settings', 'aegis-ads' ); ?></button>
						</div>
					</div>
				</div>
			</form>
		</div>
		<?php
	}

	/**
	 * General.
	 */
	private function general(): void {
		$roles = array();

		foreach ( wp_roles()->roles as $slug => $role ) {
			$roles[ $slug ] = translate_user_role( (string) $role['name'] );
		}
		?>
		<section id="general" class="aegis-ui-card aad-settings-section is-active" role="tabpanel">
			<?php $this->header( __( 'General', 'aegis-ads' ), __( 'How every ad looks and loads, whichever network or placement it comes from.', 'aegis-ads' ), 'admin-generic' ); ?>
			<div class="aegis-ui-fields">
				<?php
				$this->toggle( 'label', __( 'Ad Label', 'aegis-ads' ), __( 'Show a short text above every ad, so readers can tell ads from content. Placements and Ad Slot blocks can hide or change it.', 'aegis-ads' ) );
				echo '<div class="aegis-ui-nested">';
				$this->field( __( 'Label Text', 'aegis-ads' ), __( 'For example "Advertisement" or "Sponsored".', 'aegis-ads' ), $this->text( 'label_text', __( 'Advertisement', 'aegis-ads' ) ) );
				echo '</div>';

				$this->toggle( 'lazy_load', __( 'Lazy Loading', 'aegis-ads' ), __( 'Load ads shortly before they scroll into view. Pages load faster and viewability goes up.', 'aegis-ads' ) );
				echo '<div class="aegis-ui-nested">';
				$this->field( __( 'Fetch Margin', 'aegis-ads' ), __( 'Request an ad when it is this far from the screen, as a percentage of the screen height.', 'aegis-ads' ), $this->number( 'fetch_margin', 0, '%' ) );
				$this->field( __( 'Render Margin', 'aegis-ads' ), __( 'Show the fetched ad when it is this far from the screen. Google Ad Manager only.', 'aegis-ads' ), $this->number( 'render_margin', 0, '%' ) );
				$this->field( __( 'Mobile Scaling', 'aegis-ads' ), __( 'Multiply both margins on phones, where people scroll faster.', 'aegis-ads' ), $this->number( 'mobile_scaling', 0, '×', '0.5' ) );
				echo '</div>';

				$this->toggle( 'fixed_height', __( 'Fixed Height', 'aegis-ads' ), __( 'Reserve each network slot\'s height from its sizes before the ad arrives, so the page does not jump.', 'aegis-ads' ) );
				echo '<div class="aegis-ui-nested">';
				$this->toggle( 'max_height', __( 'Set a Maximum Fixed Height', 'aegis-ads' ), __( 'Taller creatives grow the slot when they load, which can shift the layout.', 'aegis-ads' ) );
				$this->field( __( 'Maximum Fixed Height', 'aegis-ads' ), __( 'Largest height reserved for a slot, in pixels.', 'aegis-ads' ), $this->number( 'max_height_value', 50, 'px' ) );
				echo '</div>';

				$this->toggle( 'placeholders', __( 'Show empty slots to site managers', 'aegis-ads' ), __( 'Ad Slot blocks without an ad, like those in the ad patterns, show a dashed placeholder to you only. Visitors see nothing.', 'aegis-ads' ) );
				$this->toggle( 'one_per_campaign', __( 'One Ad per Campaign on a Page', 'aegis-ads' ), __( 'Once an ad of a campaign is on the page, other ads of the same campaign step aside, so two designs of one campaign never appear together. Ads without a campaign are not affected.', 'aegis-ads' ) );
				$this->field( __( 'Group Fallback Ad', 'aegis-ads' ), __( 'Shown where an ad group has nothing to show, for example while Aegis Pro is off or after the group was removed.', 'aegis-ads' ), $this->select( 'group_fallback', $this->ad_choices() ) );
				$this->field( __( 'Hide Ads from Roles', 'aegis-ads' ), __( 'Logged-in users with these roles see no ads, for example your editors.', 'aegis-ads' ), $this->checklist( 'hide_roles', $roles ) );
				?>
			</div>
		</div></section>
		<?php
	}

	/**
	 * Consent.
	 */
	private function consent(): void {
		?>
		<section id="consent" class="aegis-ui-card aad-settings-section" role="tabpanel">
			<?php $this->header( __( 'Consent', 'aegis-ads' ), __( 'Respect your visitors\' privacy choices (GDPR, CCPA) before ad networks load. Mediavine, Raptive, and Ezoic handle consent themselves.', 'aegis-ads' ), 'shield' ); ?>
			<div class="aegis-ui-fields">
				<?php
				$this->field(
					__( 'Before Consent', 'aegis-ads' ),
					__( 'What ad networks do until a visitor accepts advertising cookies.', 'aegis-ads' ),
					$this->select(
						'consent',
						array(
							'off'  => __( 'Load ads normally (no consent tool)', 'aegis-ads' ),
							'npa'  => __( 'Load Non-personalized Ads', 'aegis-ads' ),
							'wait' => __( 'Wait: Load No Network Ads', 'aegis-ads' ),
						)
					)
				);
				$this->field(
					__( 'Consent Source', 'aegis-ads' ),
					__( 'Where consent comes from. Automatic finds IAB TCF, Google Consent Mode, Complianz, CookieYes, Cookiebot, or Real Cookie Banner. Your own image, text, and block ads use no cookies and always show.', 'aegis-ads' ),
					$this->select(
						'consent_cmp',
						array(
							'auto'      => __( 'Automatic', 'aegis-ads' ),
							'tcf'       => __( 'IAB TCF v2 (any certified CMP)', 'aegis-ads' ),
							'gcm'       => __( 'Google Consent Mode V2', 'aegis-ads' ),
							'wpconsent' => __( 'WP Consent API', 'aegis-ads' ),
							'complianz' => 'Complianz',
							'cookieyes' => 'CookieYes',
							'cookiebot' => 'Cookiebot',
							'rcb'       => 'Real Cookie Banner',
						)
					)
				);
				?>
			</div>
		</div></section>
		<?php
	}

	/**
	 * Suppression.
	 */
	private function suppression(): void {
		$types = array();

		foreach ( Controller::post_types() as $type ) {
			$types[ $type['value'] ] = $type['label'];
		}

		$cats = array();
		$tags = array();

		foreach ( Controller::terms() as $term ) {
			if ( $term['taxonomy'] === 'category' ) {
				$cats[ (string) $term['id'] ] = $term['name'];
			} else {
				$tags[ (string) $term['id'] ] = $term['name'];
			}
		}
		?>
		<section id="suppression" class="aegis-ui-card aad-settings-section" role="tabpanel">
			<?php $this->header( __( 'Suppression', 'aegis-ads' ), __( 'Where ads never show. Each post also has a "Hide ads" switch in the Advertising panel of the editor.', 'aegis-ads' ), 'hidden' ); ?>
			<div class="aegis-ui-fields">
				<?php
				$this->field( __( 'Post Types', 'aegis-ads' ), __( 'No ads on these post types.', 'aegis-ads' ), $this->checklist( 'suppress_post_types', $types ) );
				$this->field( __( 'Categories', 'aegis-ads' ), __( 'No ads on posts in these categories, or on their archive pages.', 'aegis-ads' ), $this->checklist( 'suppress_categories', $cats, count( $cats ) > 12 ) );
				$this->toggle( 'suppress_category_archives', __( 'All Category Archive Pages', 'aegis-ads' ), __( 'No ads on any category archive.', 'aegis-ads' ) );
				$this->field( __( 'Tags', 'aegis-ads' ), __( 'No ads on posts with these tags, or on their archive pages.', 'aegis-ads' ), $this->checklist( 'suppress_tags', $tags, count( $tags ) > 12 ) );
				$this->toggle( 'suppress_tag_archives', __( 'All Tag Archive Pages', 'aegis-ads' ), __( 'No ads on any tag archive.', 'aegis-ads' ) );
				$this->toggle( 'suppress_author_archives', __( 'Author Archive Pages', 'aegis-ads' ), __( 'No ads on the pages listing an author\'s posts.', 'aegis-ads' ) );
				$this->toggle( 'suppress_search', __( 'Search Results', 'aegis-ads' ), __( 'No ads on search result pages.', 'aegis-ads' ) );
				$this->toggle( 'suppress_404', __( 'Page Not Found (404)', 'aegis-ads' ), __( 'No ads on 404 pages; networks rarely pay for them.', 'aegis-ads' ) );
				?>
			</div>
		</div></section>
		<?php
	}

	/**
	 * Sponsored content.
	 */
	private function sponsored(): void {
		?>
		<section id="sponsored" class="aegis-ui-card aad-settings-section" role="tabpanel">
			<?php $this->header( __( 'Sponsored Content', 'aegis-ads' ), __( 'Posts paid for by an advertiser. Pick the sponsor in the Advertising panel of the editor; add advertisers in the Ads Manager.', 'aegis-ads' ), 'awards' ); ?>
			<div class="aegis-ui-fields">
				<?php
				$this->field( __( 'Sponsored Label', 'aegis-ads' ), __( 'Shown before the sponsor\'s name.', 'aegis-ads' ), $this->text( 'sponsored_label', __( 'Sponsored', 'aegis-ads' ) ) );
				$this->toggle( 'sponsored_auto', __( 'Show the sponsor above sponsored posts', 'aegis-ads' ), __( 'Adds the "Sponsored by" line at the top of the post, unless the post or template already has a Sponsored By block.', 'aegis-ads' ) );
				$this->field( __( 'Disclosure', 'aegis-ads' ), __( 'Optional sentence under the sponsor, for example how sponsored posts are written.', 'aegis-ads' ), '<textarea rows="2" class="aegis-ui-input" data-aad="sponsored_disclosure">' . esc_textarea( (string) Settings::get( 'sponsored_disclosure' ) ) . '</textarea>' );
				$this->toggle( 'suppress_sponsored', __( 'No other ads on sponsored posts', 'aegis-ads' ), __( 'Keep competing ads off posts a sponsor paid for.', 'aegis-ads' ) );
				?>
			</div>
		</div></section>
		<?php
	}

	/**
	 * Insights.
	 */
	private function insights(): void {
		?>
		<section id="insights" class="aegis-ui-card aad-settings-section" role="tabpanel">
			<?php $this->header( __( 'Insights', 'aegis-ads' ), __( 'Impressions, viewable impressions, and clicks, counted on your site without cookies. A click inside a network frame is counted when the visitor leaves the page for that frame.', 'aegis-ads' ), 'chart-bar' ); ?>
			<div class="aegis-ui-fields">
				<?php
				$this->toggle( 'track', __( 'Count Ad Performance', 'aegis-ads' ), __( 'An ad counts as an impression when it enters the screen, and as viewable when half of it stays visible for one second.', 'aegis-ads' ) );
				$this->toggle( 'track_logged_in', __( 'Count Logged-in Users', 'aegis-ads' ), __( 'Off by default, so your own visits do not inflate the numbers.', 'aegis-ads' ) );
				$this->field( __( 'Keep Data For', 'aegis-ads' ), __( 'Older daily rows are deleted.', 'aegis-ads' ), $this->number( 'retention', 30, __( 'days', 'aegis-ads' ) ) );
				$this->toggle( 'looker', __( 'Looker Studio Feed', 'aegis-ads' ), __( 'A JSON address Looker Studio can pull. The token is the password.', 'aegis-ads' ) );
				$this->field( __( 'Looker Token', 'aegis-ads' ), sprintf( /* translators: %s: feed address */ __( 'Feed address: %s?token= followed by this token. The token is shown once, when it is created. Tick Regenerate and save to replace it.', 'aegis-ads' ), rest_url( 'aegis-ads/v1/looker' ) ), '<div><input type="text" class="aegis-ui-input" id="aegis-ads-looker-token" aria-label="' . esc_attr__( 'Looker Token', 'aegis-ads' ) . '" readonly value="' . esc_attr( Settings::looker_token_mask() ) . '"><label class="aegis-ui-check"><input type="checkbox" data-aad="looker_rotate" value="1"> ' . esc_html__( 'Regenerate', 'aegis-ads' ) . '</label></div>' );
				?>
			</div>
			<details class="aad-fieldset<?php echo Plugin::can( 'insights' ) ? '' : ' is-locked'; ?>" open>
				<summary>
					<?php esc_html_e( 'Reports', 'aegis-ads' ); ?>
					<?php if ( ! Plugin::can( 'insights' ) ) : ?>
						<span class="aegis-pro-badge"><?php esc_html_e( 'Pro', 'aegis-ads' ); ?></span>
					<?php endif; ?>
				</summary>
			<div class="aegis-ui-fields">
				<?php
				$this->toggle( 'ga4', __( 'Send ad events to Google Analytics 4', 'aegis-ads' ), __( 'aegis_ad_impression and aegis_ad_click events with the ad and placement, through the GA4 tag Aegis Analytics adds.', 'aegis-ads' ) );
				$this->field(
					__( 'Email Reports', 'aegis-ads' ),
					__( 'A summary of impressions, clicks, and top ads.', 'aegis-ads' ),
					$this->select(
						'reports',
						array(
							'off'     => __( 'Off', 'aegis-ads' ),
							'weekly'  => __( 'Weekly, on Mondays', 'aegis-ads' ),
							'monthly' => __( 'Monthly, on the 1st', 'aegis-ads' ),
						)
					)
				);
				$this->field( __( 'Send Reports To', 'aegis-ads' ), __( 'Comma-separated emails. Leave empty for the site admin email.', 'aegis-ads' ), $this->text( 'reports_to', get_option( 'admin_email' ) ) );
				?>
			</div>
			</details>
		</div></section>
		<?php
	}

	/**
	 * Ad refresh (Pro).
	 */
	private function refresh(): void {
		?>
		<section id="refresh" class="aegis-ui-card aad-settings-section" role="tabpanel">
			<?php $this->header( __( 'Ad Refresh Control', 'aegis-ads' ), __( 'Refresh Google Ad Manager slots that stay in view, based on Active View viewability. No code changes needed.', 'aegis-ads' ), 'update', 'refresh' ); ?>
			<div class="aegis-ui-fields">
				<?php
				$this->toggle( 'refresh', __( 'Refresh Ads in View', 'aegis-ads' ), __( 'Each slot refreshes after it has been viewable for the interval below.', 'aegis-ads' ) );
				echo '<div class="aegis-ui-nested">';
				$this->field( __( 'Viewability Threshold', 'aegis-ads' ), __( 'Percentage of the slot that must be on screen to count toward a refresh. Below 50, viewability vendors may flag your impressions.', 'aegis-ads' ), $this->number( 'refresh_threshold', 1, '%' ) );
				$this->field( __( 'Refresh Interval', 'aegis-ads' ), __( 'Seconds a slot must stay viewable before it refreshes. At least 30, so advertisers never flag the site; the aegis_ads_refresh_interval filter can change it.', 'aegis-ads' ), $this->number( 'refresh_interval', 30, __( 'seconds', 'aegis-ads' ) ) );
				$this->field( __( 'Maximum Refreshes', 'aegis-ads' ), __( 'Per slot and page view. With 4, a slot can show 5 impressions: the first load plus 4 refreshes.', 'aegis-ads' ), $this->number( 'refresh_max', 1 ) );
				$this->field( __( 'Excluded Advertiser IDs', 'aegis-ads' ), __( 'Comma-separated. A slot that shows one of these advertisers stops refreshing for the rest of the page view. AdSense creatives never refresh.', 'aegis-ads' ), $this->text( 'refresh_advertisers', '125,594,293' ) );
				$this->field( __( 'Excluded Line Item IDs', 'aegis-ads' ), __( 'Comma-separated line item IDs that must never refresh.', 'aegis-ads' ), $this->text( 'refresh_line_items' ) );
				$this->field( __( 'Excluded Sizes', 'aegis-ads' ), __( 'Comma-separated, for example fluid, 300x250.', 'aegis-ads' ), $this->text( 'refresh_sizes', 'fluid, 300x250' ) );
				$this->field( __( 'Excluded Slot IDs', 'aegis-ads' ), __( 'Comma-separated element IDs or ad unit codes, for example aegis-gam-1, homepage_leaderboard.', 'aegis-ads' ), $this->text( 'refresh_slots' ) );
				echo '</div>';
				?>
			</div>
		</div></section>
		<?php
	}

	/**
	 * Published ads your own site serves, for a picker.
	 *
	 * @return array<int|string, string> Ad ID => title, led by an empty choice.
	 */
	private function ad_choices(): array {
		$ads = array( '0' => __( '— Choose an Ad —', 'aegis-ads' ) );

		foreach ( get_posts(
			array(
				'post_type'      => PostType::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 200, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- Bounded list of ads for a picker.
				'fields'         => 'ids',
			)
		) as $id ) {
			$ad = Ad::get( (int) $id );

			if ( $ad && $ad['type'] !== 'network' ) {
				$ads[ (string) $id ] = $ad['title'] !== '' ? (string) $ad['title'] : '#' . $id;
			}
		}

		return $ads;
	}

	/**
	 * Ad-block recovery (Pro).
	 */
	private function adblock(): void {
		$ads = $this->ad_choices();
		?>
		<section id="adblock" class="aegis-ui-card aad-settings-section" role="tabpanel">
			<?php $this->header( __( 'Ad-block Recovery', 'aegis-ads' ), __( 'Notice visitors who block ads, show them your own ads instead, or ask them to allow ads.', 'aegis-ads' ), 'privacy', 'adblock' ); ?>
			<div class="aegis-ui-fields">
				<?php
				$this->toggle( 'adblock', __( 'Detect Ad Blockers', 'aegis-ads' ), __( 'Blocked page views are counted in Insights.', 'aegis-ads' ) );
				echo '<div class="aegis-ui-nested">';
				$this->toggle( 'adblock_fallback', __( 'Replace Blocked Network Ads', 'aegis-ads' ), __( 'Show one of your own ads in each blocked slot. Image, text, and block ads served from your site usually get through.', 'aegis-ads' ) );
				$this->field( __( 'Replacement Ad', 'aegis-ads' ), __( 'A house ad works well, like the Newsletter or Advertise With Us patterns.', 'aegis-ads' ), $this->select( 'adblock_fallback_ad', $ads ) );
				$this->toggle( 'adblock_message', __( 'Ask Visitors to Allow Ads', 'aegis-ads' ), __( 'A polite message at the bottom of the screen.', 'aegis-ads' ) );
				$this->field( __( 'Message Title', 'aegis-ads' ), '', $this->text( 'adblock_title' ) );
				$this->field( __( 'Message', 'aegis-ads' ), '', '<textarea rows="2" class="aegis-ui-input" data-aad="adblock_text">' . esc_textarea( (string) Settings::get( 'adblock_text' ) ) . '</textarea>' );
				$this->toggle( 'adblock_dismissible', __( 'Visitors can close the message', 'aegis-ads' ), __( 'Recommended. Closed messages stay closed for the visit.', 'aegis-ads' ) );
				$this->toggle( 'adblock_funding_choices', __( 'Google Ad Block Recovery', 'aegis-ads' ), __( 'Also load Google\'s recovery message (Privacy & messaging in Ad Manager or AdSense). Uses the publisher ID from Networks.', 'aegis-ads' ) );
				echo '</div>';
				?>
			</div>
		</div></section>
		<?php
	}

	/**
	 * Click-fraud protection (Pro).
	 */
	private function click_fraud(): void {
		?>
		<section id="clickfraud" class="aegis-ui-card aad-settings-section" role="tabpanel">
			<?php $this->header( __( 'Click-fraud Protection', 'aegis-ads' ), __( 'Stop the same visitor from clicking one ad over and over, including AdSense Auto ads and other network units.', 'aegis-ads' ), 'shield', 'click_fraud' ); ?>
			<div class="aegis-ui-fields">
				<?php
				$this->toggle( 'click_fraud', __( 'Limit Repeated Clicks', 'aegis-ads' ), __( 'Clicks past the limit do nothing until the window ends. The allowed clicks still go through, and nothing is stored in a cookie.', 'aegis-ads' ) );
				echo '<div class="aegis-ui-nested">';
				$this->field( __( 'Clicks Allowed', 'aegis-ads' ), __( 'How many times this visitor may click the same ad. From 1 to 10.', 'aegis-ads' ), $this->number( 'click_fraud_limit', 1 ) );
				$this->field( __( 'Window', 'aegis-ads' ), __( 'Hours before those clicks are forgotten. From 1 to 168 (one week).', 'aegis-ads' ), $this->number( 'click_fraud_hours', 1, __( 'hours', 'aegis-ads' ) ) );
				echo '</div>';
				?>
			</div>
		</div></section>
		<?php
	}

	/**
	 * Developers: template tags, shortcode, hooks.
	 */
	private function developers(): void {
		$rows = array(
			array( '[aegis_ad id="12"]', __( 'Shortcode for an ad. Use group="g_abc" for a group (Aegis Pro).', 'aegis-ads' ) ),
			array( '&lt;?php aegis_ads_ad( 12 ); ?&gt;', __( 'Template tag for theme files and Aegis Code Snippets. Suppression rules still apply.', 'aegis-ads' ) ),
			array( 'aegis_ads_enabled()', __( 'Whether ads may show on the current page.', 'aegis-ads' ) ),
			array( 'aegis_ads_should_show_ads', __( 'Filter: turn ads off for a request.', 'aegis-ads' ) ),
			array( 'aegis_ads_placement_matches', __( 'Filter: extra targeting rules for a placement.', 'aegis-ads' ) ),
			array( 'aegis_ads_ad_html', __( 'Filter: change the final ad markup.', 'aegis-ads' ) ),
			array( 'aegis_ads_before_ad / aegis_ads_after_ad', __( 'Actions around every ad.', 'aegis-ads' ) ),
			array( 'aegis_ads_networks', __( 'Filter: add an ad network with its fields; render its units with aegis_ads_network_unit_html.', 'aegis-ads' ) ),
			array( 'aegis_ads_refresh_interval', __( 'Filter (Aegis Pro): change the 30-second minimum refresh interval.', 'aegis-ads' ) ),
		);
		?>
		<section id="developers" class="aegis-ui-card aad-settings-section" role="tabpanel">
			<?php $this->header( __( 'Developers', 'aegis-ads' ), __( 'Place ads from code, Aegis Hooks, and Aegis Code Snippets, and extend Aegis Ads.', 'aegis-ads' ), 'editor-code', '', false ); ?>
			<p class="aegis-ui-muted"><a href="<?php echo esc_url( \Aegis\Ads\DOCS_URL ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Aegis Ads Documentation', 'aegis-ads' ); ?></a> <?php esc_html_e( 'covers these tags, the shortcode, and the filters below.', 'aegis-ads' ); ?></p>
			<table class="aegis-ui-table aad-dev-table">
				<tbody>
					<?php foreach ( $rows as [ $code, $text ] ) : ?>
						<tr><td><code><?php echo $code; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static, pre-escaped. ?></code></td><td><?php echo esc_html( $text ); ?></td></tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div></section>
		<?php
	}

	/**
	 * AJAX save.
	 */
	public function save(): void {
		if ( ! check_ajax_referer( 'aegis_settings_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'aegis-ads' ) ) );
		}

		if ( ! current_user_can( \Aegis\Ads\Ads\Capabilities::CAP ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'aegis-ads' ) ) );
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized per key in Settings::save().
		$raw = isset( $_POST['settings'] ) && is_array( $_POST['settings'] ) ? wp_unslash( $_POST['settings'] ) : array();

		Settings::save( $raw, ! empty( $raw['looker_rotate'] ) );

		$token = Settings::take_new_token();

		wp_send_json_success( $token !== '' ? array( 'looker_token' => $token ) : array() );
	}
}
