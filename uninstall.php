<?php
/**
 * Aegis Ads uninstall.
 *
 * Settings, secrets, the Ads Manager role, and bookkeeping are always removed. Everything a site owner built or
 * earned with the plugin (ads, advertisers, campaigns, placements, networks, groups, ads.txt, packages, bookings,
 * Insights data) is only deleted when "Delete data on uninstall" is on in Aegis → Settings → Data.
 * On multisite, every site is cleaned by its own setting.
 *
 * Names come from the classes that own them, so a new option or meta key cannot be forgotten here without
 * tests/Unit/Core/UninstallListTest.php failing.
 *
 * @package Aegis\Ads
 */

declare( strict_types=1 );

use Aegis\Ads\Ads\GroupStore;
use Aegis\Ads\Admin\GitHubUpdater;
use Aegis\Ads\Ads\Ad;
use Aegis\Ads\Ads\Capabilities;
use Aegis\Ads\Ads\PostType;
use Aegis\Ads\Content\Transfer;
use Aegis\Ads\Frontend\AdsTxt;
use Aegis\Ads\Networks\Google;
use Aegis\Ads\Networks\Networks;
use Aegis\Ads\Placements\Placements;
use Aegis\Ads\Plugin;
use Aegis\Ads\Sales\Bookings;
use Aegis\Ads\Sales\Packages;
use Aegis\Ads\Settings;

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/src/autoload.php';

if ( ! function_exists( 'aegis_ads_uninstall_site' ) ) {
	/**
	 * Remove Aegis Ads from the current site.
	 */
	function aegis_ads_uninstall_site(): void {
		global $wpdb;

		$aegis_ads_delete_data = (bool) get_option( 'aegis_remove_data_on_uninstall' );

		if ( $aegis_ads_delete_data ) {
			$aegis_ads_packages = get_option( Packages::OPTION, array() );

			if ( is_array( $aegis_ads_packages ) ) {
				foreach ( $aegis_ads_packages as $aegis_ads_package ) {
					$aegis_ads_product = absint( is_array( $aegis_ads_package ) ? ( $aegis_ads_package['product'] ?? 0 ) : 0 );

					if ( $aegis_ads_product ) {
						wp_delete_post( $aegis_ads_product, true );
					}
				}
			}
		}

		// Always: settings, the Google connection (secrets), and bookkeeping.
		$aegis_ads_options = array( Settings::OPTION, Settings::TOKEN_OPTION, Google::OPTION, Plugin::VERSION_OPTION, 'aegis_ads_sales_rewrite', 'aegis_ads_import_images', 'aegis_ads_bookings_lock', 'aegis_ads_reserve_lock', 'aegis_ads_setup', 'aegis_ads_db_version' );

		// Only with "Delete data on uninstall": what the site owner configured or sold.
		if ( $aegis_ads_delete_data ) {
			$aegis_ads_options = array_merge(
				$aegis_ads_options,
				array( Networks::OPTION, Placements::OPTION, Placements::LAYOUTS, GroupStore::OPTION, AdsTxt::OPTION, AdsTxt::HISTORY_OPTION, Packages::OPTION, Bookings::OPTION )
			);
		}

		foreach ( $aegis_ads_options as $aegis_ads_option ) {
			delete_option( $aegis_ads_option );
		}

		wp_clear_scheduled_hook( 'aegis_ads_daily' );

		// Transients: the connect-to-Google state (one per user) and the tracker's rate-limit windows.
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( '_transient_aegis_ads_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_aegis_ads_' ) . '%'
			)
		);

		// Users keep their role assignment in user meta, so a reinstall brings their access back.
		remove_role( Capabilities::ROLE );

		$aegis_ads_admin = get_role( 'administrator' );

		if ( $aegis_ads_admin ) {
			$aegis_ads_admin->remove_cap( Capabilities::CAP );
		}

		if ( ! $aegis_ads_delete_data ) {
			return;
		}

		// The post type and taxonomies are not registered during uninstall, so query directly.
		$aegis_ads_ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s", PostType::POST_TYPE ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		foreach ( $aegis_ads_ids as $aegis_ads_id ) {
			wp_delete_post( (int) $aegis_ads_id, true );
		}

		foreach ( array( PostType::ADVERTISER, PostType::CAMPAIGN ) as $aegis_ads_taxonomy ) {
			$aegis_ads_terms = $wpdb->get_col( $wpdb->prepare( "SELECT term_id FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s", $aegis_ads_taxonomy ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

			// wp_delete_term() needs a registered taxonomy, so remove the rows directly.
			foreach ( $aegis_ads_terms as $aegis_ads_term ) {
				$wpdb->delete( $wpdb->termmeta, array( 'term_id' => (int) $aegis_ads_term ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->delete( $wpdb->term_taxonomy, array( 'term_id' => (int) $aegis_ads_term ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->delete( $wpdb->terms, array( 'term_id' => (int) $aegis_ads_term ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
		}

		$aegis_ads_meta_keys = array( Ad::META, PostType::SUPPRESS_META, PostType::SPONSOR_META, PostType::SUPPRESS_PLACEMENTS_META, Transfer::KEY, '_aegis_ads_package' );

		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'DELETE FROM ' . $wpdb->postmeta . ' WHERE meta_key IN (' . implode( ', ', array_fill( 0, count( $aegis_ads_meta_keys ), '%s' ) ) . ')', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only %s placeholders are built.
				$aegis_ads_meta_keys
			)
		);

		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}aegis_ads_stats" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
}

if ( is_multisite() ) {
	$aegis_ads_sites = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);

	foreach ( $aegis_ads_sites as $aegis_ads_site ) {
		switch_to_blog( (int) $aegis_ads_site );
		aegis_ads_uninstall_site();
		restore_current_blog();
	}
} else {
	aegis_ads_uninstall_site();
}

delete_site_transient( GitHubUpdater::CACHE_KEY );
