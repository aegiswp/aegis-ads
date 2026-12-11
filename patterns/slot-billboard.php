<?php
/**
 * Title: Billboard Ad
 * Slug: aegis-ads/slot-billboard
 * Categories: aegis-ads-slots
 * Keywords: ad, billboard, 970x250, homepage, banner
 * Description: A 970×250 billboard across the page on desktop, with a 300×250 rectangle on phones and tablets.
 * Viewport Width: 1280
 *
 * @package Aegis\Ads
 */

defined( 'ABSPATH' ) || exit;
?>
<!-- wp:group {"metadata":{"name":"Billboard Ad"},"align":"wide","className":"aegis-ad-section","style":{"spacing":{"padding":{"top":"var:preset|spacing|lg","bottom":"var:preset|spacing|lg"}}},"layout":{"type":"constrained","contentSize":"970px"}} -->
<div class="wp-block-group alignwide aegis-ad-section" style="padding-top:var(--wp--preset--spacing--lg);padding-bottom:var(--wp--preset--spacing--lg)"><!-- wp:aegis-ads/ad {"size":"970x250","devices":["desktop"],"align":"center"} /-->

<!-- wp:aegis-ads/ad {"size":"300x250","devices":["tablet","mobile"],"align":"center"} /--></div>
<!-- /wp:group -->
