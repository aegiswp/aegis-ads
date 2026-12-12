<?php
/**
 * WP-CLI commands.
 *
 * @package Aegis\Ads
 */

declare(strict_types=1);

namespace Aegis\Ads;

use Aegis\Ads\Ads\Ad;
use Aegis\Ads\Ads\PostType;
use Aegis\Ads\Content\Transfer;
use Aegis\Ads\Insights\Report;
use Aegis\Ads\Insights\Stats;
use Aegis\Ads\Placements\Placements;
use WP_CLI;

use function absint;
use function array_column;
use function file_get_contents;
use function file_put_contents; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- WP-CLI export to a chosen path.
use function implode;
use function max;
use function get_posts;
use function is_array;
use function is_readable;
use function is_wp_error;
use function json_decode;
use function wp_json_encode;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manage Aegis Ads from the command line.
 */
final class Cli {

	/**
	 * Register the command when WP-CLI runs.
	 */
	public static function init(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			WP_CLI::add_command( 'aegis-ads', self::class );
		}
	}

	/**
	 * Lists the ads.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table, csv, json, ids or count. Default table.
	 *
	 * @subcommand list
	 *
	 * @param list<string>          $args  Unused.
	 * @param array<string, string> $assoc Flags.
	 */
	public function list_ads( array $args, array $assoc ): void {
		$ids = get_posts(
			array(
				'post_type'   => PostType::POST_TYPE,
				'post_status' => 'any',
				'numberposts' => -1,
				'fields'      => 'ids',
			)
		);

		$format = (string) ( $assoc['format'] ?? 'table' );
		$rows   = array();

		foreach ( $ids as $id ) {
			$ad = Ad::get( (int) $id );

			if ( $ad ) {
				$rows[] = array(
					'ID'     => $ad['id'],
					'title'  => $ad['title'],
					'type'   => $ad['type'],
					'status' => $ad['status'],
				);
			}
		}

		if ( 'ids' === $format ) {
			WP_CLI::line( implode( ' ', array_column( $rows, 'ID' ) ) );
			return;
		}

		\WP_CLI\Utils\format_items( $format, $rows, array( 'ID', 'title', 'type', 'status' ) );
	}

	/**
	 * Lists the placements.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table, csv, json or count. Default table.
	 *
	 * @param list<string>          $args  Unused.
	 * @param array<string, string> $assoc Flags.
	 */
	public function placements( array $args, array $assoc ): void {
		$rows = array();

		foreach ( Placements::all() as $placement ) {
			$rows[] = array(
				'id'      => $placement['id'],
				'name'    => $placement['name'],
				'type'    => $placement['type'],
				'enabled' => $placement['enabled'] === '1' ? 'yes' : 'no',
				'ad'      => $placement['ad'],
			);
		}

		\WP_CLI\Utils\format_items( (string) ( $assoc['format'] ?? 'table' ), $rows, array( 'id', 'name', 'type', 'enabled', 'ad' ) );
	}

	/**
	 * Shows impressions and clicks per ad.
	 *
	 * ## OPTIONS
	 *
	 * [--days=<days>]
	 * : Days up to today. Default 30.
	 *
	 * [--format=<format>]
	 * : table, csv, json or count. Default table.
	 *
	 * @param list<string>          $args  Unused.
	 * @param array<string, string> $assoc Flags.
	 */
	public function stats( array $args, array $assoc ): void {
		[ $from, $to ] = Stats::range( max( 1, absint( $assoc['days'] ?? 30 ) ) );

		\WP_CLI\Utils\format_items( (string) ( $assoc['format'] ?? 'table' ), Report::rows( 'ad', $from, $to ), array( 'key', 'label', 'impressions', 'viewable', 'clicks', 'ctr' ) );
	}

	/**
	 * Writes a backup of ads, placements, advertisers, campaigns and groups.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Where to write the JSON file.
	 *
	 * @param list<string> $args File path.
	 */
	public function export( array $args ): void {
		$json = wp_json_encode( Transfer::export(), JSON_PRETTY_PRINT );

		if ( ! is_dir( dirname( $args[0] ) ) || false === file_put_contents( $args[0], (string) $json ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- A path the person running WP-CLI chose.
			WP_CLI::error( 'Could not write ' . $args[0] );
		}

		WP_CLI::success( 'Wrote ' . $args[0] );
	}

	/**
	 * Imports a backup made by export. Add --user=<admin> so ad code is kept as written.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : The JSON file.
	 *
	 * @param list<string> $args File path.
	 */
	public function import( array $args ): void {
		if ( ! is_readable( $args[0] ) ) {
			WP_CLI::error( 'Cannot read ' . $args[0] );
		}

		$package = json_decode( (string) file_get_contents( $args[0] ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A path the person running WP-CLI chose.

		if ( ! is_array( $package ) ) {
			WP_CLI::error( 'That file is not JSON.' );
		}

		$result = Transfer::import( $package );

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}

		WP_CLI::success( 'Imported: ' . wp_json_encode( $result ) );
	}

	/**
	 * Deletes statistics older than the retention setting.
	 */
	public function prune(): void {
		Stats::prune();
		WP_CLI::success( 'Removed statistics older than ' . Stats::retention_start() . '.' );
	}
}
