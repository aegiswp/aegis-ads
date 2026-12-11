<?php
/**
 * Notices on the plugin's screen.
 *
 * @package Aegis\Ads\Admin
 */

declare( strict_types=1 );

namespace Aegis\Ads\Admin;

use Closure;
use Throwable;
use ReflectionFunction;
use ReflectionMethod;

defined( 'ABSPATH' ) || exit;

/**
 * Shows only Aegis notices on the Aegis Ads screen. Every other screen is
 * left as it is, so nothing is dismissed or lost.
 */
final class Notices {

	private const HOOKS = array( 'admin_notices', 'all_admin_notices', 'user_admin_notices', 'network_admin_notices' );

	/**
	 * Remove, for this request, the notices that no Aegis package registered.
	 * Runs on in_admin_header, just before WordPress prints them.
	 */
	public static function keep_aegis_only(): void {
		global $wp_filter;

		foreach ( self::HOOKS as $hook ) {
			if ( empty( $wp_filter[ $hook ] ) ) {
				continue;
			}

			foreach ( $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					if ( ! self::is_aegis( $callback['function'] ) ) {
						remove_action( $hook, $callback['function'], $priority );
					}
				}
			}
		}
	}

	/**
	 * Whether a callback is written in an Aegis theme or plugin.
	 *
	 * @param mixed $callback Hooked callable.
	 */
	public static function is_aegis( $callback ): bool {
		try {
			if ( is_string( $callback ) && str_contains( $callback, '::' ) ) {
				$callback = explode( '::', $callback, 2 );
			}

			if ( is_array( $callback ) ) {
				$reflection = new ReflectionMethod( $callback[0], $callback[1] );
			} elseif ( is_string( $callback ) || $callback instanceof Closure ) {
				$reflection = new ReflectionFunction( $callback );
			} else {
				$reflection = new ReflectionMethod( $callback, '__invoke' );
			}
		} catch ( Throwable $e ) {
			return false;
		}

		$file = wp_normalize_path( (string) $reflection->getFileName() );

		return 1 === preg_match( '#/(?:plugins|themes)/aegis(?:-[^/]+)?/#', $file );
	}
}
