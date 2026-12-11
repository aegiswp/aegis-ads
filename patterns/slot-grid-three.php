<?php
/**
 * Title: Three Ad Grid
 * Slug: aegis-ads/slot-grid-three
 * Categories: aegis-ads-slots
 * Keywords: ad, grid, three, rectangles, 300x250, row
 * Description: Three 300×250 rectangles in a row that stack on phones, for homepages and section fronts.
 * Viewport Width: 1280
 *
 * @package Aegis\Ads
 */

defined( 'ABSPATH' ) || exit;
?>
<!-- wp:columns {"metadata":{"name":"Three Ad Grid"},"align":"wide","className":"aegis-ad-section","style":{"spacing":{"padding":{"top":"var:preset|spacing|lg","bottom":"var:preset|spacing|lg"}}}} -->
<div class="wp-block-columns alignwide aegis-ad-section" style="padding-top:var(--wp--preset--spacing--lg);padding-bottom:var(--wp--preset--spacing--lg)"><!-- wp:column -->
<div class="wp-block-column"><!-- wp:aegis-ads/ad {"size":"300x250","align":"center"} /--></div>
<!-- /wp:column -->

<!-- wp:column -->
<div class="wp-block-column"><!-- wp:aegis-ads/ad {"size":"300x250","align":"center"} /--></div>
<!-- /wp:column -->

<!-- wp:column -->
<div class="wp-block-column"><!-- wp:aegis-ads/ad {"size":"300x250","align":"center"} /--></div>
<!-- /wp:column --></div>
<!-- /wp:columns -->
