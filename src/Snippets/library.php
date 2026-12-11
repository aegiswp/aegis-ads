<?php
/**
 * Snippet Library entries for Aegis Ads, shown in Aegis Dash's snippet editor while this plugin is active.
 * Generated from this plugin's docs.
 *
 * @package Aegis\Ads
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return array(
	array(
		'group'    => 'Aegis Ads',
		'requires' => 'aegis-ads',
		'type'     => 'php',
		'label'    => 'No Ads on the Shop',
		'desc'     => 'The Hide ads from roles setting and suppression cover most cases without code. aegis_ads_should_show_ads is for everything else.',
		'code'     => '<?php
add_filter( \'aegis_ads_should_show_ads\', function ( $allowed ) {
	return function_exists( \'is_woocommerce\' ) && is_woocommerce() ? false : $allowed;
} );
',
	),
	array(
		'group'    => 'Aegis Ads',
		'requires' => 'aegis-ads',
		'type'     => 'php',
		'label'    => 'Skip the Popup on the Landing Page',
		'desc'     => 'aegis_ads_placement_matches runs after a placement\'s own targeting rules. Starter placements have IDs such as popup, sticky_footer, and sidebar; a placement you add gets a generated ID, which is in the file from Tools → Export.',
		'code'     => '<?php
add_filter( \'aegis_ads_placement_matches\', function ( $matches, $placement ) {
	return \'popup\' === $placement[\'id\'] && is_page( \'welcome\' ) ? false : $matches;
}, 10, 2 );
',
	),
	array(
		'group'    => 'Aegis Ads',
		'requires' => 'aegis-ads',
		'type'     => 'php',
		'label'    => 'Keep Advertiser 7\'s Ads Off the News Category',
		'desc'     => 'An ad that is not delivered is held back like a paused ad: its Fallback shows instead, or nothing.',
		'code'     => '<?php
add_filter( \'aegis_ads_deliver_ad\', function ( $deliver, $ad ) {
	return 7 === (int) $ad[\'advertiser\'] && is_singular() && has_category( \'news\' ) ? false : $deliver;
}, 10, 2 );
',
	),
	array(
		'group'    => 'Aegis Ads',
		'requires' => 'aegis-ads',
		'type'     => 'php',
		'label'    => 'Add a Data Attribute for Your Own Analytics',
		'desc'     => 'Attribute values are escaped when printed. Do not remove class or the data-aegis-ad attribute: the front-end script finds ads by them.',
		'code'     => '<?php
add_filter( \'aegis_ads_ad_attributes\', function ( $attributes, $ad, $placement ) {
	$attributes[\'data-campaign\'] = (string) $ad[\'campaign\'];
	return $attributes;
}, 10, 3 );
',
	),
	array(
		'group'    => 'Aegis Ads',
		'requires' => 'aegis-ads',
		'type'     => 'php',
		'label'    => '"Advertise Here" Link Under the Sidebar Ad',
		'desc'     => 'aegis_ads_before_ad and aegis_ads_after_ad print. Their output is captured and joined to the ad before aegis_ads_ad_html runs.',
		'code'     => '<?php
add_action( \'aegis_ads_after_ad\', function ( $ad, $placement ) {
	if ( \'sidebar\' === $placement ) {
		printf( \'<p class="aegis-ad-cta"><a href="%s">%s</a></p>\', esc_url( home_url( \'/advertise/\' ) ), esc_html__( \'Advertise here\' ) );
	}
}, 10, 2 );
',
	),
	array(
		'group'    => 'Aegis Ads',
		'requires' => 'aegis-ads',
		'type'     => 'php',
		'label'    => 'Read the Country from a Header Your Host Sets',
		'desc'     => 'Aegis Ads already reads CF-IPCountry, CloudFront-Viewer-Country, X-Vercel-IP-Country, Fastly-Country-Code, X-Country-Code, X-Geo-Country, and GEOIP_COUNTRY_CODE. Add this filter only when your host uses another header (Aegis Pro).',
		'code'     => '<?php
add_filter( \'aegis_ads_visitor_country\', function ( $country ) {
	if ( \'\' !== $country || empty( $_SERVER[\'HTTP_X_MY_COUNTRY\'] ) ) {
		return $country;
	}
	$value = strtoupper( sanitize_text_field( wp_unslash( $_SERVER[\'HTTP_X_MY_COUNTRY\'] ) ) );
	return preg_match( \'/^[A-Z]{2}$/\', $value ) ? $value : \'\';
} );
',
	),
	array(
		'group'    => 'Aegis Ads',
		'requires' => 'aegis-ads',
		'type'     => 'php',
		'label'    => 'Refresh Every 20 Seconds',
		'desc'     => 'Advertisers may flag refresh intervals under 30 seconds. The settings screen does not accept less than 30, but this filter does (Aegis Pro).',
		'code'     => '<?php
add_filter( \'aegis_ads_refresh_interval\', function () {
	return 20;
} );
',
	),
	array(
		'group'    => 'Aegis Ads',
		'requires' => 'aegis-ads',
		'type'     => 'php',
		'label'    => 'Send Each Counted Click to the PHP Error Log',
		'desc'     => 'aegis_ads_tracked receives one row per ad and placement: ad (ID, 0 for an ad-block page view), placement, impressions, viewable, and clicks. It runs after the visitor has its answer, so a slow handler does not slow the page.',
		'code'     => '<?php
add_action( \'aegis_ads_tracked\', function ( $rows, $device ) {
	foreach ( $rows as $row ) {
		if ( $row[\'clicks\'] > 0 ) {
			error_log( sprintf( \'Ad %d clicked %d times in %s (%s)\', $row[\'ad\'], $row[\'clicks\'], $row[\'placement\'], $device ) );
		}
	}
}, 10, 2 );
',
	),
);
