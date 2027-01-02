<?php
/**
 * What Aegis Ads needs before it does anything.
 *
 * @package Aegis\Ads
 */

declare( strict_types=1 );

namespace Aegis\Ads;

use function class_exists;
use function defined;
use function get_template;
use function version_compare;
use function wp_get_theme;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The Aegis theme, or a child of it, and Aegis Dash 1.2 or newer.
 */
final class Requirements {

	/**
	 * What is not active. Empty when Aegis Ads may run.
	 *
	 * @return list<string> Any of "theme" and "dash".
	 */
	public static function missing(): array {
		$missing = array();

		// A child of Aegis names it as its template, so this accepts both.
		if ( wp_get_theme( get_template() )->get_template() !== 'aegis' ) {
			$missing[] = 'theme';
		}

		// Aegis Dash autoloads its classes only when it goes on to load. 1.2 is the first with the section list Advertising uses.
		if ( ! class_exists( \Aegis\Plugin\Settings\Repository::class ) || version_compare( defined( 'Aegis\\Plugin\\VERSION' ) ? (string) \constant( 'Aegis\\Plugin\\VERSION' ) : '0', '1.2.0', '<' ) ) {
			$missing[] = 'dash';
		}

		return $missing;
	}
}
