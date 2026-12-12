<?php
/**
 * Insights reports: totals, a daily series, and a labeled breakdown.
 *
 * @package Aegis\Ads\Insights
 */

declare( strict_types=1 );

namespace Aegis\Ads\Insights;

use Aegis\Ads\Ads\Ad;
use Aegis\Ads\Ads\Advertisers;
use Aegis\Ads\Placements\Placements;
use function __;
use function gmdate;
use function in_array;
use function round;
use function strtotime;
use function usort;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shared by the Insights tab, CSV export, email reports, and advertiser report links.
 */
final class Report {

	/**
	 * Breakdown keys and labels.
	 *
	 * @return array<string, string>
	 */
	public static function breakdowns(): array {
		return array(
			'ad'         => __( 'Ad', 'aegis-ads' ),
			'placement'  => __( 'Placement', 'aegis-ads' ),
			'device'     => __( 'Device', 'aegis-ads' ),
			'advertiser' => __( 'Advertiser', 'aegis-ads' ),
			'campaign'   => __( 'Campaign', 'aegis-ads' ),
		);
	}

	/**
	 * Build a report. `previous` covers the same number of days right before `from`.
	 * Ad-block views (`blocked`) are site-wide, so a scoped report (`$ads` set) reports 0.
	 *
	 * @param string    $by   Breakdown.
	 * @param string    $from Start date.
	 * @param string    $to   End date.
	 * @param list<int> $ads  Only these ads (advertiser reports).
	 * @return array<string, mixed>
	 */
	public static function build( string $by, string $from, string $to, array $ads = array() ): array {
		$by = isset( self::breakdowns()[ $by ] ) ? $by : 'ad';

		if ( ! Stats::is_date( $from ) || ! Stats::is_date( $to ) || $from > $to ) {
			[ $from, $to ] = Stats::range( 30 );
		}

		$span  = max( 1, Stats::span_days( $from, $to ) );
		$pfrom = gmdate( 'Y-m-d', strtotime( $from . ' -' . $span . ' days' ) );
		$pto   = gmdate( 'Y-m-d', strtotime( $from . ' -1 day' ) );

		return array(
			'by'       => $by,
			'from'     => $from,
			'to'       => $to,
			'totals'   => Stats::totals( $from, $to, $ads ),
			'previous' => Stats::totals( $pfrom, $pto, $ads ),
			'daily'    => Stats::daily( $from, $to, $ads ),
			'rows'     => self::rows( $by, $from, $to, $ads ),
			'blocked'  => $ads ? 0 : Stats::blocked( $from, $to ),
		);
	}

	/**
	 * Labeled rows for a breakdown, busiest first.
	 *
	 * @param string    $by   Breakdown.
	 * @param string    $from Start date.
	 * @param string    $to   End date.
	 * @param list<int> $ads  Only these ads.
	 * @return list<array<string, mixed>>
	 */
	public static function rows( string $by, string $from, string $to, array $ads = array() ): array {
		$column = array(
			'ad'        => 'ad_id',
			'placement' => 'placement',
			'device'    => 'device',
		)[ $by ] ?? 'ad_id';

		$raw  = Stats::grouped( $column, $from, $to, $ads );
		$rows = array();

		foreach ( $raw as $row ) {
			$key = $row['key'];

			if ( in_array( $by, array( 'advertiser', 'campaign' ), true ) ) {
				$ad  = Ad::get( (int) $key );
				$key = (string) ( $ad ? (int) $ad[ $by ] : 0 );
			}

			// Every position that is not a placement shares one label, so it is one row.
			if ( $by === 'placement' && $key !== 'block' && ! Placements::get( (string) $key ) ) {
				$key = 'manual';
			}

			if ( ! isset( $rows[ $key ] ) ) {
				$rows[ $key ] = array(
					'key'         => $key,
					'label'       => self::label( $by, $key ),
					'impressions' => 0,
					'viewable'    => 0,
					'clicks'      => 0,
				);
			}

			$rows[ $key ]['impressions'] += $row['impressions'];
			$rows[ $key ]['viewable']    += $row['viewable'];
			$rows[ $key ]['clicks']      += $row['clicks'];
		}

		foreach ( $rows as &$row ) {
			$row['ctr']         = Stats::ctr( $row['clicks'], $row['impressions'] );
			$row['viewability'] = $row['impressions'] > 0 ? round( $row['viewable'] / $row['impressions'] * 100, 1 ) : 0.0;
		}

		unset( $row );

		$rows = array_values( $rows );
		usort( $rows, static fn ( array $a, array $b ): int => $b['impressions'] <=> $a['impressions'] );

		return $rows;
	}

	/**
	 * Human label for a breakdown key.
	 *
	 * @param string $by  Breakdown.
	 * @param string $key Key.
	 */
	private static function label( string $by, string $key ): string {
		switch ( $by ) {
			case 'ad':
				$ad = Ad::get( (int) $key );
				return $ad ? ( $ad['title'] !== '' ? (string) $ad['title'] : '#' . $key ) : __( 'Deleted ad', 'aegis-ads' );

			case 'placement':
				$placement = Placements::get( $key );
				if ( $placement ) {
					return (string) $placement['name'];
				}
				return $key === 'block' ? __( 'Ad blocks in content', 'aegis-ads' ) : __( 'Manual (shortcode, PHP, snippets)', 'aegis-ads' );

			case 'device':
				return array(
					'desktop' => __( 'Desktop', 'aegis-ads' ),
					'tablet'  => __( 'Tablet', 'aegis-ads' ),
					'mobile'  => __( 'Mobile', 'aegis-ads' ),
				)[ $key ] ?? $key;

			case 'advertiser':
				$advertiser = Advertisers::get_advertiser( (int) $key );
				return $advertiser ? (string) $advertiser['name'] : __( 'No advertiser', 'aegis-ads' );

			case 'campaign':
				$campaign = Advertisers::get_campaign( (int) $key );
				return $campaign ? (string) $campaign['name'] : __( 'No campaign', 'aegis-ads' );
		}

		return $key;
	}
}
