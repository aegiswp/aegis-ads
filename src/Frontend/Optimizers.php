<?php
/**
 * Keeps speed-optimisation plugins from delaying or deferring the ads script.
 *
 * @package Aegis\Ads\Frontend
 */

declare( strict_types=1 );

namespace Aegis\Ads\Frontend;

use function add_filter;
use function apply_filters;
use function array_filter;
use function array_map;
use function array_merge;
use function array_unique;
use function array_values;
use function explode;
use function implode;
use function is_array;
use function is_string;
use function trim;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adds the ads script to the exclusion lists of Perfmatters, WP Rocket and Autoptimize.
 *
 * The script picks and counts ads, and waits for consent, so a "delay until first interaction" setting would
 * leave the ad space empty. The Aegis Ads handle, its file path and its inline settings object are excluded.
 */
final class Optimizers {

	/**
	 * Register hooks.
	 *
	 * @since 1.0.0
	 */
	public function init(): void {
		add_filter( 'perfmatters_delay_js_exclusions', array( $this, 'add' ) );
		add_filter( 'rocket_delay_js_exclusions', array( $this, 'add' ) );
		add_filter( 'rocket_exclude_defer_js', array( $this, 'add' ) );
		add_filter( 'autoptimize_filter_js_exclude', array( $this, 'add_to_list' ) );
	}

	/**
	 * Strings that identify the ads script and its inline settings.
	 *
	 * @since 1.0.0
	 *
	 * @return list<string>
	 */
	public static function exclusions(): array {
		/**
		 * Filters what Aegis Ads asks optimiser plugins to leave alone. Return an empty array to ask for nothing.
		 *
		 * @since 1.0.0
		 *
		 * @param list<string> $exclusions Handle, file path and settings object name.
		 */
		$list = (array) apply_filters( 'aegis_ads_optimizer_exclusions', array( 'aegis-ads', 'aegisAds' ) );

		return array_values( array_unique( array_filter( $list, 'is_string' ) ) );
	}

	/**
	 * Exclusion lists kept as arrays.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $exclusions Entries so far.
	 * @return list<string>
	 */
	public function add( $exclusions ): array {
		return array_values( array_unique( array_merge( is_array( $exclusions ) ? $exclusions : array(), self::exclusions() ) ) );
	}

	/**
	 * Exclusion lists that Autoptimize keeps as a comma-separated string, or as an array in newer versions.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $exclusions Entries so far.
	 * @return string|list<string>
	 */
	public function add_to_list( $exclusions ) {
		if ( is_array( $exclusions ) ) {
			return $this->add( $exclusions );
		}

		$current = array_filter( array_map( 'trim', explode( ',', is_string( $exclusions ) ? $exclusions : '' ) ) );

		return implode( ', ', $this->add( $current ) );
	}
}
