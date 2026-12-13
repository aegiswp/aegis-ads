<?php
/**
 * Impressions, viewable impressions, and clicks, counted per day.
 *
 * @package Aegis\Ads\Insights
 */

declare( strict_types=1 );

namespace Aegis\Ads\Insights;

use Aegis\Ads\Ads\PostType;
use Aegis\Ads\Settings;
use DateTimeImmutable;
use DateTimeZone;
use WP_REST_Request;
use WP_REST_Response;
use function absint;
use function array_chunk;
use function array_values;
use function function_exists;
use function ignore_user_abort;
use function do_action;
use function add_action;
use function apply_filters;
use function array_unique;
use function checkdate;
use function current_time;
use function dbDelta;
use function get_transient;
use function gmdate;
use function implode;
use function in_array;
use function is_array;
use function is_scalar;
use function preg_match;
use function sanitize_key;
use function set_transient;
use function sprintf;
use function strtotime;
use function substr;
use function wp_hash;
use function wp_next_scheduled;
use function wp_schedule_event;
use function wp_timezone;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One row per day × ad × placement × device keeps the table small whatever the traffic.
 */
final class Stats {

	/**
	 * Event codes sent by ads.js.
	 */
	private const EVENTS = array(
		'i' => 'impressions',
		'v' => 'viewable',
		'c' => 'clicks',
	);

	/**
	 * Placement of ad-block page views (tracker event `b`, stored with ad 0).
	 */
	public const ADBLOCK = '_adblock';

	/**
	 * Placements that exist without a placement record. Any other unknown placement is stored as `manual`.
	 */
	public const RESERVED_PLACEMENTS = array( 'manual', 'block', self::ADBLOCK );

	/**
	 * A page sends at most this many short events; the rest of a batch is ignored.
	 */
	private const MAX_EVENTS = 60;

	/**
	 * Largest tracker body in bytes.
	 */
	private const MAX_BODY = 20000;

	/**
	 * Seconds in one rate-limit window.
	 */
	private const RATE_WINDOW = 60;

	/**
	 * Register hooks.
	 */
	public function init(): void {
		add_action( 'init', array( $this, 'schedule' ) );
		add_action( 'aegis_ads_daily', array( self::class, 'prune' ) );
	}

	/**
	 * Stats table, with the site prefix.
	 */
	public static function table(): string {
		global $wpdb;

		return $wpdb->prefix . 'aegis_ads_stats';
	}

	/**
	 * Remove recorded impressions, viewable impressions, and clicks.
	 */
	public static function clear(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Fixed table name from self::table(); no input.
		$wpdb->query( 'DELETE FROM ' . self::table() );
	}

	/**
	 * Create or update the table with dbDelta.
	 */
	public static function install(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		dbDelta(
			"CREATE TABLE {$table} (
				day date NOT NULL,
				ad_id bigint(20) unsigned NOT NULL DEFAULT 0,
				placement varchar(40) NOT NULL DEFAULT '',
				device varchar(8) NOT NULL DEFAULT '',
				impressions int(10) unsigned NOT NULL DEFAULT 0,
				viewable int(10) unsigned NOT NULL DEFAULT 0,
				clicks int(10) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (day,ad_id,placement,device),
				KEY ad_id (ad_id)
			) {$charset};"
		);
	}

	/**
	 * Daily housekeeping (pruning here; Aegis Pro adds reports and A/B decisions), at 03:00 site time.
	 */
	public function schedule(): void {
		if ( ! wp_next_scheduled( 'aegis_ads_daily' ) ) {
			wp_schedule_event( ( new DateTimeImmutable( 'tomorrow 03:00', wp_timezone() ) )->getTimestamp(), 'daily', 'aegis_ads_daily' );
		}
	}

	/**
	 * Oldest day still kept: the retention setting counted back from today in site time, the same clock as the rows' days.
	 */
	public static function retention_start(): string {
		$days = max( 30, (int) Settings::get( 'retention' ) );

		return gmdate( 'Y-m-d', strtotime( current_time( 'Y-m-d' ) . ' -' . $days . ' days' ) );
	}

	/**
	 * Drop rows older than the retention setting.
	 */
	public static function prune(): void {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . ' WHERE day < %s', self::retention_start() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Track endpoint. Public by design: pages are cached, so there is no nonce to check.
	 * Only known, active ads and placements are counted, in small batches, at a bounded rate per visitor address
	 * and ad, and bots are ignored. The answer is always an empty 204.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public static function track( WP_REST_Request $request ): WP_REST_Response {
		$response = new WP_REST_Response( null, 204 );

		if ( ! Settings::enabled( 'track' ) ) {
			return $response;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only matched.
		$agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? (string) wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) : '';

		if ( $agent === '' || preg_match( '/bot|crawl|spider|slurp|facebookexternalhit|preview|headless|lighthouse|pingdom|monitor/i', $agent ) ) {
			return $response;
		}

		if ( (int) $request->get_header( 'content_length' ) > self::MAX_BODY ) {
			return $response;
		}

		$payload = self::parse_payload( (string) $request->get_body() );

		if ( ! $payload ) {
			return $response;
		}

		$device     = $payload['device'];
		$active     = self::active_ads( self::event_ad_ids( $payload['events'] ) );
		$placements = array_flip( array_column( \Aegis\Ads\Placements\Placements::all(), 'id' ) );
		$rows       = self::events_to_rows( $payload['events'], $active, $placements );

		// Only REMOTE_ADDR: forwarded-for headers are client-controlled and would let anyone dodge the limit.
		$ip   = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) filter_var( wp_unslash( $_SERVER['REMOTE_ADDR'] ), FILTER_VALIDATE_IP ) : '';
		$rows = self::limit_rows( $rows, $ip !== '' ? $ip : 'unknown', time() );

		if ( ! $rows ) {
			return $response;
		}

		/**
		 * Filters whether counting waits until the visitor has its answer. Return false to count while the request runs.
		 *
		 * @param bool $defer Whether to count after the response.
		 */
		if ( (bool) apply_filters( 'aegis_ads_track_defer', true ) ) {
			self::defer( $rows, $device );
		} else {
			self::count( $rows, $device );
		}

		return $response;
	}

	/**
	 * Rows waiting to be counted after the response, with their device.
	 *
	 * @var list<array{rows: array<string, array<string, mixed>>, device: string}>
	 */
	private static array $queue = array();

	/**
	 * Whether the shutdown flush is registered.
	 *
	 * @var bool
	 */
	private static bool $flush_registered = false;

	/**
	 * Count rows once the answer has gone to the visitor.
	 *
	 * @param array<string, array<string, mixed>> $rows   Rows.
	 * @param string                              $device Device.
	 */
	public static function defer( array $rows, string $device ): void {
		self::$queue[] = array(
			'rows'   => $rows,
			'device' => $device,
		);

		if ( ! self::$flush_registered ) {
			self::$flush_registered = true;
			add_action( 'shutdown', array( self::class, 'flush' ), 0 );
		}
	}

	/**
	 * Send the answer, then count what was queued. Without FastCGI the visitor waits for the write, as before.
	 */
	public static function flush(): void {
		if ( ! self::$queue ) {
			return;
		}

		ignore_user_abort( true );

		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		}

		$queue       = self::$queue;
		self::$queue = array();

		foreach ( $queue as $item ) {
			self::count( $item['rows'], $item['device'] );
		}
	}

	/**
	 * Write the rows, then tell listeners.
	 *
	 * @param array<string, array<string, mixed>> $rows   Rows.
	 * @param string                              $device Device.
	 */
	private static function count( array $rows, string $device ): void {
		self::record( $rows, $device );

		/**
		 * Fires after events are counted (Aegis Pro forwards them and checks campaign goals).
		 *
		 * @param array<string, array<string, mixed>> $rows   Counted rows.
		 * @param string                              $device Device.
		 */
		do_action( 'aegis_ads_tracked', $rows, $device );
	}

	/**
	 * Events and device from a tracker body, or null when it is empty, too large, or not the tracker's shape.
	 *
	 * @param string $body Raw request body.
	 * @return array{events: list<mixed>, device: string}|null
	 */
	public static function parse_payload( string $body ): ?array {
		if ( $body === '' || strlen( $body ) > self::MAX_BODY ) {
			return null;
		}

		$data = json_decode( $body, true );

		if ( ! is_array( $data ) || ! is_array( $data['e'] ?? null ) || ! $data['e'] ) {
			return null;
		}

		return array(
			'events' => array_slice( array_values( $data['e'] ), 0, self::MAX_EVENTS ),
			'device' => in_array( $data['d'] ?? '', array( 'desktop', 'tablet', 'mobile' ), true ) ? (string) $data['d'] : 'desktop',
		);
	}

	/**
	 * Non-zero ad IDs named by well-formed events.
	 *
	 * @param list<mixed> $events Events.
	 * @return list<int>
	 */
	public static function event_ad_ids( array $events ): array {
		$ids = array();

		foreach ( $events as $event ) {
			if ( is_array( $event ) && isset( $event[1] ) && is_scalar( $event[1] ) ) {
				$ids[] = absint( $event[1] );
			}
		}

		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/**
	 * Count well-formed events per ad and placement. Anything else is dropped.
	 *
	 * @param list<mixed>          $events     Events as [type, ad ID, placement].
	 * @param array<int, true>     $active     Published ad IDs among the events' ads.
	 * @param array<string, mixed> $placements Known placement IDs as keys.
	 * @return array<string, array<string, mixed>>
	 */
	public static function events_to_rows( array $events, array $active, array $placements ): array {
		$rows = array();

		foreach ( $events as $event ) {
			if ( ! is_array( $event ) || ! isset( $event[0], $event[1] ) || ! is_scalar( $event[0] ) || ! is_scalar( $event[1] ) ) {
				continue;
			}

			$type      = (string) $event[0];
			$ad        = absint( $event[1] );
			$placement = isset( $event[2] ) && is_scalar( $event[2] ) ? sanitize_key( (string) $event[2] ) : '';

			if ( ! isset( self::EVENTS[ $type ] ) && $type !== 'b' ) {
				continue;
			}

			// ads.js sends ad 0 for an ad-block page view; any other ID must be a published ad.
			if ( $ad !== 0 && ! isset( $active[ $ad ] ) ) {
				continue;
			}

			if ( $type === 'b' ) {
				$ad        = 0;
				$placement = self::ADBLOCK;
				$type      = 'i';
			} elseif ( $ad === 0 ) {
				continue;
			}

			if ( ! isset( $placements[ $placement ] ) && ! in_array( $placement, self::RESERVED_PLACEMENTS, true ) ) {
				$placement = 'manual';
			}

			$key = $ad . '|' . $placement;

			$rows[ $key ] ??= array(
				'ad'          => $ad,
				'placement'   => $placement,
				'impressions' => 0,
				'viewable'    => 0,
				'clicks'      => 0,
			);

			++$rows[ $key ][ self::EVENTS[ $type ] ];
		}

		return $rows;
	}

	/**
	 * Drop the rows of any ad whose visitor went over the per-minute limit.
	 *
	 * @param array<string, array<string, mixed>> $rows Rows from events_to_rows().
	 * @param string                              $ip   Visitor address.
	 * @param int                                 $now  Unix time.
	 * @return array<string, array<string, mixed>>
	 *
	 * @since 1.0.0
	 */
	private static function limit_rows( array $rows, string $ip, int $now ): array {
		$events = array();

		foreach ( $rows as $row ) {
			$events[ (int) $row['ad'] ] = ( $events[ (int) $row['ad'] ] ?? 0 ) + (int) $row['impressions'] + (int) $row['viewable'] + (int) $row['clicks'];
		}

		$blocked = array();

		foreach ( $events as $ad => $count ) {
			/**
			 * Filters how many tracker events one visitor address may send for one ad per minute.
			 *
			 * @param int $limit Events per minute. 0 turns the limit off.
			 * @param int $ad    Ad ID (0 for ad-block page views).
			 */
			$limit = (int) apply_filters( 'aegis_ads_track_rate_limit', 120, $ad );

			if ( $limit <= 0 ) {
				continue;
			}

			// Keyed with the site's salts: a plain hash of an address can be reversed by trying them all.
			$name     = 'aegis_ads_rl_' . wp_hash( $ip . '|' . $ad );
			$decision = self::rate_window( get_transient( $name ), $count, $limit, $now );

			if ( ! $decision['allowed'] ) {
				$blocked[ $ad ] = true;
				continue;
			}

			set_transient( $name, $decision['window'], max( 1, self::RATE_WINDOW - ( $now - $decision['window']['t'] ) ) );
		}

		return array_filter( $rows, static fn ( array $row ): bool => ! isset( $blocked[ (int) $row['ad'] ] ) );
	}

	/**
	 * Fixed-window counter: whether `$events` more events fit under `$limit` in the current window.
	 *
	 * @param mixed $window Stored window ({n: events so far, t: start time}); anything else means none.
	 * @param int   $events Events about to be counted.
	 * @param int   $limit  Events allowed per window.
	 * @param int   $now    Unix time.
	 * @return array{allowed: bool, window: array{n: int, t: int}}
	 */
	public static function rate_window( $window, int $events, int $limit, int $now ): array {
		if ( ! is_array( $window ) || ! isset( $window['n'], $window['t'] ) || $now - (int) $window['t'] >= self::RATE_WINDOW || $now < (int) $window['t'] ) {
			$window = array(
				'n' => 0,
				't' => $now,
			);
		}

		$window = array(
			'n' => (int) $window['n'],
			't' => (int) $window['t'],
		);

		if ( $window['n'] + $events > $limit ) {
			return array(
				'allowed' => false,
				'window'  => $window,
			);
		}

		$window['n'] += $events;

		return array(
			'allowed' => true,
			'window'  => $window,
		);
	}

	/**
	 * Published ads among the given IDs, as a set.
	 *
	 * @param list<int> $ids Ad IDs.
	 * @return array<int, true>
	 */
	private static function active_ads( array $ids ): array {
		global $wpdb;

		if ( ! $ids ) {
			return array();
		}

		$list  = implode( ',', array_map( 'absint', $ids ) );
		$found = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish' AND ID IN ({$list})", PostType::POST_TYPE ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return array_fill_keys( array_map( 'intval', $found ), true );
	}

	/**
	 * Add counts to today's rows (site time).
	 *
	 * @param array<string, array<string, mixed>> $rows   Rows.
	 * @param string                              $device Device.
	 */
	public static function record( array $rows, string $device ): void {
		global $wpdb;

		if ( ! $rows ) {
			return;
		}

		$table = self::table();
		$day   = current_time( 'Y-m-d' );

		// One statement per 100 rows instead of one per row. Fixed table name from self::table(); every value goes through placeholders.
		foreach ( array_chunk( array_values( $rows ), 100 ) as $chunk ) {
			$marks = array();
			$args  = array();

			foreach ( $chunk as $row ) {
				$marks[] = '(%s, %d, %s, %s, %d, %d, %d)';
				$args[]  = $day;
				$args[]  = $row['ad'];
				$args[]  = substr( (string) $row['placement'], 0, 40 );
				$args[]  = $device;
				$args[]  = $row['impressions'];
				$args[]  = $row['viewable'];
				$args[]  = $row['clicks'];
			}

			// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query(
				$wpdb->prepare(
					"INSERT INTO {$table} (day, ad_id, placement, device, impressions, viewable, clicks) VALUES " . implode( ', ', $marks ) . '
					ON DUPLICATE KEY UPDATE impressions = impressions + VALUES(impressions), viewable = viewable + VALUES(viewable), clicks = clicks + VALUES(clicks)',
					...$args
				)
			);
			// phpcs:enable
		}
	}

	/**
	 * Start and end dates for "last N days" (today included).
	 *
	 * @param int $days Days.
	 * @return array{0: string, 1: string}
	 */
	public static function range( int $days ): array {
		$today = current_time( 'Y-m-d' );

		return array( gmdate( 'Y-m-d', strtotime( $today . ' -' . max( 0, $days - 1 ) . ' days' ) ), $today );
	}

	/**
	 * Whether a string is a real calendar date as Y-m-d.
	 *
	 * @param string $date Date.
	 */
	public static function is_date( string $date ): bool {
		return preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m ) === 1 && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
	}

	/**
	 * Most days a report range may cover (`aegis_ads_max_report_days`, default 366).
	 */
	public static function max_span(): int {
		/**
		 * Filters the longest date range Insights, exports, and the daily series will cover.
		 *
		 * @param int $days Days.
		 */
		return max( 1, (int) apply_filters( 'aegis_ads_max_report_days', 366 ) );
	}

	/**
	 * Days from `$from` to `$to`, both included. Both must be valid dates.
	 *
	 * @param string $from Start date.
	 * @param string $to   End date.
	 */
	public static function span_days( string $from, string $to ): int {
		$utc = new DateTimeZone( 'UTC' );

		return (int) ( new DateTimeImmutable( $from, $utc ) )->diff( new DateTimeImmutable( $to, $utc ) )->format( '%r%a' ) + 1;
	}

	/**
	 * Why a custom range is unusable, or null when it is fine: real dates, in order, within max_span().
	 *
	 * @param string $from Start date.
	 * @param string $to   End date.
	 */
	public static function check_range( string $from, string $to ): ?string {
		if ( ! self::is_date( $from ) || ! self::is_date( $to ) ) {
			return __( 'Use real dates in the form YYYY-MM-DD.', 'aegis-ads' );
		}

		if ( $from > $to ) {
			return __( 'The start date must not be after the end date.', 'aegis-ads' );
		}

		if ( self::span_days( $from, $to ) > self::max_span() ) {
			/* translators: %d: number of days */
			return sprintf( __( 'The range can cover at most %d days.', 'aegis-ads' ), self::max_span() );
		}

		return null;
	}

	/**
	 * Rows grouped by a column between two dates.
	 *
	 * @param string    $by   day, ad_id, placement, or device.
	 * @param string    $from Start date (Y-m-d).
	 * @param string    $to   End date (Y-m-d).
	 * @param list<int> $ads  Only these ads (empty = all).
	 * @return list<array<string, mixed>>
	 */
	public static function grouped( string $by, string $from, string $to, array $ads = array() ): array {
		global $wpdb;

		if ( ! in_array( $by, array( 'day', 'ad_id', 'placement', 'device' ), true ) ) {
			return array();
		}

		$where = $wpdb->prepare( 'day BETWEEN %s AND %s AND placement <> %s', $from, $to, self::ADBLOCK );

		if ( $ads ) {
			$where .= ' AND ad_id IN (' . implode( ',', array_map( 'absint', $ads ) ) . ')';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results( "SELECT {$by} AS k, SUM(impressions) AS impressions, SUM(viewable) AS viewable, SUM(clicks) AS clicks FROM " . self::table() . " WHERE {$where} GROUP BY {$by} ORDER BY {$by}", ARRAY_A );

		return array_map(
			static fn ( array $r ): array => array(
				'key'         => (string) $r['k'],
				'impressions' => (int) $r['impressions'],
				'viewable'    => (int) $r['viewable'],
				'clicks'      => (int) $r['clicks'],
			),
			is_array( $rows ) ? $rows : array()
		);
	}

	/**
	 * Totals between two dates.
	 *
	 * @param string    $from Start date.
	 * @param string    $to   End date.
	 * @param list<int> $ads  Only these ads.
	 * @return array{impressions: int, viewable: int, clicks: int, ctr: float}
	 */
	public static function totals( string $from, string $to, array $ads = array() ): array {
		$sum = array(
			'impressions' => 0,
			'viewable'    => 0,
			'clicks'      => 0,
		);

		foreach ( self::grouped( 'device', $from, $to, $ads ) as $row ) {
			foreach ( $sum as $key => $value ) {
				$sum[ $key ] = $value + $row[ $key ];
			}
		}

		$sum['ctr'] = self::ctr( $sum['clicks'], $sum['impressions'] );

		return $sum;
	}

	/**
	 * Ad-blocked page views between two dates.
	 *
	 * @param string $from Start date.
	 * @param string $to   End date.
	 */
	public static function blocked( string $from, string $to ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Fixed table name from self::table(); dates and placement are placeholders.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT SUM(impressions) FROM ' . self::table() . ' WHERE day BETWEEN %s AND %s AND placement = %s', $from, $to, self::ADBLOCK ) );
	}

	/**
	 * Click-through rate in percent, two decimals.
	 *
	 * @param int $clicks      Clicks.
	 * @param int $impressions Impressions.
	 */
	public static function ctr( int $clicks, int $impressions ): float {
		return $impressions > 0 ? round( $clicks / $impressions * 100, 2 ) : 0.0;
	}

	/**
	 * Every day in a range with zero rows filled in, for charts. Empty for an invalid or reversed range;
	 * a range longer than max_span() is cut to its first max_span() days.
	 *
	 * @param string    $from Start date.
	 * @param string    $to   End date.
	 * @param list<int> $ads  Only these ads.
	 * @return list<array<string, mixed>>
	 */
	public static function daily( string $from, string $to, array $ads = array() ): array {
		if ( ! self::is_date( $from ) || ! self::is_date( $to ) || $from > $to ) {
			return array();
		}

		$days = min( self::span_days( $from, $to ), self::max_span() );
		$rows = array();

		foreach ( self::grouped( 'day', $from, $to, $ads ) as $row ) {
			$rows[ substr( $row['key'], 0, 10 ) ] = $row;
		}

		$start = new DateTimeImmutable( $from, new DateTimeZone( 'UTC' ) );
		$out   = array();

		for ( $i = 0; $i < $days; ++$i ) {
			$day   = $start->modify( '+' . $i . ' days' )->format( 'Y-m-d' );
			$out[] = $rows[ $day ] ?? array(
				'key'         => $day,
				'impressions' => 0,
				'viewable'    => 0,
				'clicks'      => 0,
			);
		}

		return $out;
	}

	/**
	 * Last-30-day numbers per ad, for the Ads list.
	 *
	 * @return array<int, array{impressions: int, clicks: int, ctr: float}>
	 */
	public static function per_ad_30(): array {
		[ $from, $to ] = self::range( 30 );
		$out           = array();

		foreach ( self::grouped( 'ad_id', $from, $to ) as $row ) {
			$out[ (int) $row['key'] ] = array(
				'impressions' => $row['impressions'],
				'viewable'    => $row['viewable'],
				'clicks'      => $row['clicks'],
				'ctr'         => self::ctr( $row['clicks'], $row['impressions'] ),
			);
		}

		return $out;
	}

	/**
	 * Totals for a set of ads (campaign goals) over the rows still kept. Rows older than the retention
	 * setting are pruned, so "lifetime" means the retention window (395 days by default), not all time.
	 *
	 * @param list<int> $ads Ad IDs.
	 * @return array{impressions: int, viewable: int, clicks: int, ctr: float}
	 */
	public static function lifetime( array $ads ): array {
		return $ads ? self::totals( self::retention_start(), current_time( 'Y-m-d' ), $ads ) : array(
			'impressions' => 0,
			'viewable'    => 0,
			'clicks'      => 0,
			'ctr'         => 0.0,
		);
	}
}
