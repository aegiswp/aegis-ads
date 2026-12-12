<?php
/**
 * WooCommerce checkout for ad packages.
 *
 * The buyer never enters wp-admin. A logged-in customer uploads an image and
 * a link, pays in WooCommerce, and follows the flight under My Account →
 * Advertising. Card data stays in WooCommerce.
 *
 * @package Aegis\Ads\Sales
 */

declare( strict_types=1 );

namespace Aegis\Ads\Sales;

use function add_action;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What Aegis Ads keeps doing for sold flights.
 */
final class Store {

	/**
	 * Hooks that keep sold flights honest: end and start flights daily, and pause
	 * them when an order is refunded, cancelled, or fails.
	 *
	 * These must run whether or not a licence is active, so approved ads do not stay
	 * live after a lapse. Selling itself is part of Aegis Pro.
	 */
	public function lifecycle(): void {
		add_action( 'aegis_ads_daily', array( Bookings::class, 'close_finished' ) );
		add_action( 'woocommerce_order_status_refunded', array( Bookings::class, 'cancel_order' ) );
		add_action( 'woocommerce_order_refunded', array( Bookings::class, 'cancel_refunded_lines' ) );
		add_action( 'woocommerce_order_status_cancelled', array( Bookings::class, 'cancel_order' ) );
		add_action( 'woocommerce_order_status_failed', array( Bookings::class, 'cancel_order' ) );
	}
}
