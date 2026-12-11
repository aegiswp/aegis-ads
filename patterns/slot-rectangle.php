<?php
/**
 * Title: Sidebar Rectangle Ad
 * Slug: aegis-ads/slot-rectangle
 * Categories: aegis-ads-slots
 * Keywords: ad, sidebar, rectangle, mpu, 300x250, widget
 * Description: A 300×250 medium rectangle with a small note below, sized for sidebars.
 * Viewport Width: 1280
 *
 * @package Aegis\Ads
 */

defined( 'ABSPATH' ) || exit;
?>
<!-- wp:group {"metadata":{"name":"Sidebar Rectangle Ad"},"className":"aegis-ad-section","style":{"spacing":{"padding":{"top":"var:preset|spacing|md","bottom":"var:preset|spacing|md"},"blockGap":"var:preset|spacing|xs"}},"layout":{"type":"flex","orientation":"vertical","justifyContent":"center"}} -->
<div class="wp-block-group aegis-ad-section" style="padding-top:var(--wp--preset--spacing--md);padding-bottom:var(--wp--preset--spacing--md)"><!-- wp:aegis-ads/ad {"size":"300x250","label":"hide"} /-->

<!-- wp:paragraph {"align":"center","className":"aegis-ad-note","fontSize":"12"} -->
<p class="has-text-align-center aegis-ad-note has-12-font-size">Advertisement</p>
<!-- /wp:paragraph --></div>
<!-- /wp:group -->
