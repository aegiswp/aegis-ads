<?php
/**
 * Versioned database steps. Add a step before changing a table; each runs once, in order.
 *
 * @package Aegis\Ads
 */

declare(strict_types=1);

namespace Aegis\Ads;

use Aegis\Ads\Insights\Stats;

use function get_option;
use function update_option;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Runs the steps a site has not had yet.
 */
final class Migrations {

	public const OPTION = 'aegis_ads_db_version';

	/**
	 * Step number to its callback. Never edit or renumber a step that has shipped; add a new one.
	 *
	 * @return array<int, callable>
	 */
	public static function steps(): array {
		return array(
			1 => array( Stats::class, 'install' ),
		);
	}

	/**
	 * The step number this site has reached.
	 */
	public static function current(): int {
		return (int) get_option( self::OPTION, 0 );
	}

	/**
	 * Run every step after the current one, saving progress after each so a failure resumes where it stopped.
	 *
	 * @param array<int, callable>|null $steps Steps to run; the shipped ones when null.
	 * @return list<int> Step numbers that ran.
	 */
	public static function run( ?array $steps = null ): array {
		$steps = $steps ?? self::steps();
		$done  = self::current();
		$ran   = array();

		ksort( $steps );

		foreach ( $steps as $number => $callback ) {
			if ( $number <= $done ) {
				continue;
			}

			$callback();
			update_option( self::OPTION, $number, false );
			$ran[] = $number;
		}

		return $ran;
	}
}
