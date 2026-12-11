<?php
/**
 * The page debugger: an Ads item in the admin bar that says what each placement did on this page and why.
 *
 * @package Aegis\Ads
 */

declare(strict_types=1);

namespace Aegis\Ads\Frontend;

use Aegis\Ads\Ads\Ad;
use Aegis\Ads\Ads\Capabilities;
use Aegis\Ads\Ads\Renderer;
use Aegis\Ads\Placements\Engine;
use Aegis\Ads\Placements\Placements;
use Aegis\Ads\Settings;

use function absint;
use function add_action;
use function _n;
use function __;
use function apply_filters;
use function array_key_exists;
use function count;
use function esc_attr__;
use function current_user_can;
use function did_action;
use function esc_attr;
use function esc_html;
use function esc_html__;
use function in_array;
use function is_admin;
use function is_feed;
use function is_user_logged_in;
use function sprintf;
use function str_starts_with;
use function substr;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shown only to people who manage ads. Nothing here runs for visitors.
 */
final class Debug {

	private const ANCHOR = 'aegis-ads-debug';

	/**
	 * Counts for the admin bar title.
	 *
	 * @var array{shown: int, total: int}|null
	 */
	private ?array $summary = null;

	/**
	 * Register hooks.
	 */
	public function init(): void {
		add_action( 'admin_bar_menu', array( $this, 'bar' ), 90 );
		add_action( 'wp_footer', array( $this, 'panel' ), 99 );
	}

	/**
	 * Whether the debugger shows on this request.
	 */
	private static function active(): bool {
		if ( is_admin() || is_feed() || ! is_user_logged_in() || ! current_user_can( Capabilities::CAP ) ) {
			return false;
		}

		/**
		 * Filters whether the page debugger shows for people who manage ads.
		 *
		 * @param bool $show Whether to show it.
		 */
		return (bool) apply_filters( 'aegis_ads_debug_bar', true );
	}

	/**
	 * What one placement did, from facts about the request.
	 *
	 * Facts: allowed (bool), suppress (code), mismatch (code), hook_ok (bool), hook_ran (bool|null, null when the type has no hook),
	 * ad (ok|group|missing|blocked), printed (bool).
	 *
	 * @param array<string, mixed> $placement Placement.
	 * @param array<string, mixed> $facts     Facts.
	 * @return array{status: string, reason: string}
	 */
	public static function decide( array $placement, array $facts ): array {
		if ( ( $placement['enabled'] ?? '' ) !== '1' ) {
			return self::result( 'off', esc_html__( 'Turned off.', 'aegis-ads' ) );
		}

		if ( ( $placement['ad'] ?? '' ) === '' ) {
			return self::result( 'skipped', esc_html__( 'No ad is chosen.', 'aegis-ads' ) );
		}

		if ( empty( $facts['allowed'] ) ) {
			return self::result( 'skipped', self::label( 'suppress_' . (string) ( $facts['suppress'] ?? '' ) ) );
		}

		if ( empty( $facts['hook_ok'] ) ) {
			return self::result( 'skipped', self::label( 'hook_blocked' ) );
		}

		if ( ( $facts['mismatch'] ?? '' ) !== '' ) {
			return self::result( 'skipped', self::label( (string) $facts['mismatch'] ) );
		}

		$ad = (string) ( $facts['ad'] ?? 'ok' );

		if ( 'missing' === $ad || 'blocked' === $ad ) {
			return self::result( 'skipped', self::label( 'ad_' . $ad ) );
		}

		if ( array_key_exists( 'hook_ran', $facts ) && false === $facts['hook_ran'] ) {
			return self::result( 'skipped', sprintf( self::label( 'hook_never_ran' ), (string) ( $placement['hook'] ?? '' ) ) );
		}

		if ( ! empty( $facts['printed'] ) ) {
			return self::result( 'shown', '' );
		}

		if ( 'group' === $ad ) {
			return self::result( 'group', self::label( 'group' ) );
		}

		if ( in_array( (string) ( $placement['type'] ?? '' ), array( 'rss', 'archive', 'excerpt' ), true ) ) {
			return self::result( 'skipped', self::label( 'only_' . $placement['type'] ) );
		}

		return self::result( 'skipped', self::label( 'not_printed' ) );
	}

	/**
	 * One placement's outcome.
	 *
	 * @param string $status Status.
	 * @param string $reason Reason.
	 * @return array{status: string, reason: string}
	 */
	private static function result( string $status, string $reason ): array {
		return array(
			'status' => $status,
			'reason' => $reason,
		);
	}

	/**
	 * Plain-language text for a reason code.
	 *
	 * @param string $code Code from Suppression::reason(), Engine::mismatch() or this class.
	 */
	public static function label( string $code ): string {
		$labels = array(
			'suppress_role'       => esc_html__( 'Ads are hidden for your user role (Settings, Suppression).', 'aegis-ads' ),
			'suppress_post'       => esc_html__( 'This post turns ads off: its "no ads" switch, its post type, or a sponsored-post rule.', 'aegis-ads' ),
			'suppress_tag'        => esc_html__( 'Ads are turned off for this tag archive (Settings, Suppression).', 'aegis-ads' ),
			'suppress_category'   => esc_html__( 'Ads are turned off for this category archive (Settings, Suppression).', 'aegis-ads' ),
			'suppress_author'     => esc_html__( 'Ads are turned off on author pages (Settings, Suppression).', 'aegis-ads' ),
			'suppress_search'     => esc_html__( 'Ads are turned off on search results (Settings, Suppression).', 'aegis-ads' ),
			'suppress_404'        => esc_html__( 'Ads are turned off on error pages (Settings, Suppression).', 'aegis-ads' ),
			'suppress_admin'      => esc_html__( 'Ads do not show in the admin.', 'aegis-ads' ),
			'suppress_'           => esc_html__( 'A filter (aegis_ads_should_show_ads) turned ads off here.', 'aegis-ads' ),
			'hook_blocked'        => esc_html__( 'The placement uses a hook that is not on the allowed list.', 'aegis-ads' ),
			'users'               => esc_html__( 'The placement is limited to logged-in or logged-out visitors, and you are the other kind.', 'aegis-ads' ),
			'page_type'           => esc_html__( 'The placement is limited to other page types.', 'aegis-ads' ),
			'post_type'           => esc_html__( 'The placement is limited to other post types.', 'aegis-ads' ),
			'excluded_post'       => esc_html__( 'This post is on the placement\'s exclude list.', 'aegis-ads' ),
			'hidden_on_post'      => esc_html__( 'This post hides this placement in its own ad settings.', 'aegis-ads' ),
			'terms'               => esc_html__( 'This post is not in the categories or tags the placement is limited to.', 'aegis-ads' ),
			'excluded_terms'      => esc_html__( 'This post is in a category or tag the placement excludes.', 'aegis-ads' ),
			'language_membership' => esc_html__( 'The placement is limited to a language or membership level that does not match.', 'aegis-ads' ),
			'filter'              => esc_html__( 'A visibility rule (a preset, a country, or a filter) hid it here.', 'aegis-ads' ),
			'ad_missing'          => esc_html__( 'The ad no longer exists.', 'aegis-ads' ),
			'ad_blocked'          => esc_html__( 'The ad is paused, outside its schedule, or its network is off.', 'aegis-ads' ),
			// translators: %s: hook name.
			'hook_never_ran'      => esc_html__( 'The theme never ran the hook %s on this page.', 'aegis-ads' ),
			'group'               => esc_html__( 'Shows a group: its rotation picks the ad for each visitor, so this panel cannot say.', 'aegis-ads' ),
			'only_rss'            => esc_html__( 'Prints only in the RSS feed.', 'aegis-ads' ),
			'only_archive'        => esc_html__( 'Prints only in a post list, such as the blog or an archive.', 'aegis-ads' ),
			'only_excerpt'        => esc_html__( 'Prints only where an excerpt shows.', 'aegis-ads' ),
			'not_printed'         => esc_html__( 'Nothing was printed: no spot fit (for example too few paragraphs or no post list here), the ad is limited to once per page, or it came out empty.', 'aegis-ads' ),
		);

		return $labels[ $code ] ?? $code;
	}

	/**
	 * Facts for one placement on this request.
	 *
	 * @param array<string, mixed> $placement Placement.
	 * @param list<int>            $printed   Ad IDs printed so far.
	 * @return array<string, mixed>
	 */
	private static function facts( array $placement, array $printed ): array {
		$type   = (string) $placement['type'];
		$hooked = in_array( $type, array( 'hook', 'slider', 'grid' ), true );
		$ref    = (string) $placement['ad'];
		$state  = 'ok';
		$id     = 0;

		if ( str_starts_with( $ref, 'group:' ) ) {
			$state = 'group';
		} else {
			$id = absint( str_starts_with( $ref, 'ad:' ) ? substr( $ref, 3 ) : $ref );
			$ad = $id ? Ad::get( $id ) : null;

			if ( ! $ad ) {
				$state = 'missing';
			} elseif ( ! Renderer::deliverable( $ad ) ) {
				$state = 'blocked';
			}
		}

		$allowed = Suppression::ads_allowed();

		return array(
			'allowed'  => $allowed,
			'suppress' => $allowed ? '' : Suppression::reason(),
			'mismatch' => Engine::mismatch( $placement ),
			'hook_ok'  => ! $hooked || Placements::hook_allowed( (string) $placement['hook'] ),
			'hook_ran' => $hooked ? did_action( (string) $placement['hook'] ) > 0 : null,
			'ad'       => $state,
			'printed'  => $id > 0 && in_array( $id, $printed, true ),
		);
	}

	/**
	 * Every placement with what it did on this page.
	 *
	 * @return list<array<string, mixed>>
	 */
	private static function rows(): array {
		$printed = Renderer::printed();
		$rows    = array();

		foreach ( Placements::all() as $placement ) {
			$row = array(
				'name' => (string) ( $placement['name'] ?: $placement['type'] ),
				'type' => (string) $placement['type'],
				'ad'   => (string) $placement['ad'],
			) + self::decide( $placement, self::facts( $placement, $printed ) );

			if ( 'shown' === $row['status'] ) {
				$ad     = Ad::get( absint( str_starts_with( $row['ad'], 'ad:' ) ? substr( $row['ad'], 3 ) : $row['ad'] ) );
				$height = $ad ? Renderer::reserved_height( $ad ) : 0;

				if ( $height > 0 ) {
					/* translators: %d: height in pixels. */
					$row['reason'] = sprintf( __( 'Reserves %d px so the page does not jump when the ad fills.', 'aegis-ads' ), $height );
				}
			}

			$rows[] = $row;
		}

		return $rows;
	}

	/**
	 * The admin bar item.
	 *
	 * @param \WP_Admin_Bar $bar Admin bar.
	 */
	public function bar( $bar ): void {
		if ( ! self::active() ) {
			return;
		}

		$bar->add_node(
			array(
				'id'    => self::ANCHOR,
				'title' => esc_html__( 'Ads', 'aegis-ads' ),
				'href'  => '#' . self::ANCHOR . '-panel',
				'meta'  => array( 'title' => esc_attr__( 'Why each ad placement did or did not show on this page', 'aegis-ads' ) ),
			)
		);
	}

	/**
	 * The panel the admin bar item opens.
	 */
	public function panel(): void {
		if ( ! self::active() ) {
			return;
		}

		$rows    = self::rows();
		$shown   = 0;
		$printed = Renderer::printed();

		foreach ( $rows as $row ) {
			if ( 'shown' === $row['status'] ) {
				++$shown;
			}
		}

		$allowed = Suppression::ads_allowed();
		$consent = (string) Settings::get( 'consent' );
		$modes   = array(
			'off'  => esc_html__( 'Not needed: ads load at once.', 'aegis-ads' ),
			'wait' => esc_html__( 'Wait for consent: network ads load after the visitor agrees.', 'aegis-ads' ),
			'npa'  => esc_html__( 'Non-personalized first.', 'aegis-ads' ),
		);

		echo '<style>#' . esc_attr( self::ANCHOR ) . '-panel{display:none;position:fixed;z-index:99999;top:40px;right:12px;width:min(560px,calc(100vw - 24px));max-height:calc(100vh - 60px);overflow:auto;background:#fff;color:#1e1e1e;border:1px solid #c3c4c7;border-radius:8px;padding:16px;font:13px/1.5 system-ui,sans-serif;box-shadow:0 4px 16px rgba(0,0,0,.2)}#' . esc_attr( self::ANCHOR ) . '-panel:target{display:block}#' . esc_attr( self::ANCHOR ) . '-panel h2{margin:0 0 8px;font-size:15px;color:#1e1e1e;font-family:inherit}#' . esc_attr( self::ANCHOR ) . '-panel table{width:100%;border-collapse:collapse;margin:8px 0}#' . esc_attr( self::ANCHOR ) . '-panel td{padding:6px 4px;border-top:1px solid #dcdcde;vertical-align:top}#' . esc_attr( self::ANCHOR ) . '-panel .ok{color:#007017;font-weight:600}#' . esc_attr( self::ANCHOR ) . '-panel .no{color:#8a2424;font-weight:600}#' . esc_attr( self::ANCHOR ) . '-panel .off{color:#646970;font-weight:600}#' . esc_attr( self::ANCHOR ) . '-panel p{margin:4px 0}</style>';
		echo '<div id="' . esc_attr( self::ANCHOR ) . '-panel" role="region" aria-label="' . esc_attr__( 'Ads on this page', 'aegis-ads' ) . '">';
		echo '<h2>' . esc_html(
			sprintf(
				/* translators: 1: number of placements that showed an ad, 2: number of placements. */
				__( 'Ads on this page: %1$d of %2$d placements showed an ad', 'aegis-ads' ),
				$shown,
				count( $rows )
			)
		) . '</h2>';
		echo '<p>' . esc_html( $allowed ? __( 'Ads are allowed on this page.', 'aegis-ads' ) : self::label( 'suppress_' . Suppression::reason() ) ) . '</p>';
		echo '<p>' . esc_html__( 'Consent:', 'aegis-ads' ) . ' ' . esc_html( $modes[ $consent ] ?? $consent ) . '</p>';
		echo '<p>' . esc_html(
			sprintf(
				/* translators: %d: number of ads printed. */
				_n( '%d ad printed on this page.', '%d ads printed on this page.', count( $printed ), 'aegis-ads' ),
				count( $printed )
			)
		) . '</p>';

		echo '<table>';

		foreach ( $rows as $row ) {
			$class = 'shown' === $row['status'] ? 'ok' : ( in_array( $row['status'], array( 'off', 'group' ), true ) ? 'off' : 'no' );
			$word  = 'shown' === $row['status'] ? __( 'Shown', 'aegis-ads' ) : ( 'off' === $row['status'] ? __( 'Off', 'aegis-ads' ) : ( 'group' === $row['status'] ? __( 'Group', 'aegis-ads' ) : __( 'Not shown', 'aegis-ads' ) ) );
			echo '<tr><td>' . esc_html( $row['name'] ) . '<br><small>' . esc_html( $row['type'] ) . '</small></td><td class="' . esc_attr( $class ) . '">' . esc_html( $word ) . '</td><td>' . esc_html( (string) $row['reason'] ) . '</td></tr>';
		}

		echo '</table></div>';
	}
}
