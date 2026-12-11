<?php
/**
 * Title: Content with Sidebar Ads
 * Slug: aegis-ads/slot-content-sidebar
 * Categories: aegis-ads-slots
 * Keywords: ad, sidebar, columns, section, rectangle, half page
 * Description: A text section beside a column with a 300×250 rectangle and a 300×600 half-page ad.
 * Viewport Width: 1280
 *
 * @package Aegis\Ads
 */

defined( 'ABSPATH' ) || exit;
?>
<!-- wp:columns {"metadata":{"name":"Content with Sidebar Ads"},"align":"wide","className":"aegis-ad-section","style":{"spacing":{"padding":{"top":"var:preset|spacing|lg","bottom":"var:preset|spacing|lg"},"blockGap":{"left":"var:preset|spacing|lg"}}}} -->
<div class="wp-block-columns alignwide aegis-ad-section" style="padding-top:var(--wp--preset--spacing--lg);padding-bottom:var(--wp--preset--spacing--lg)"><!-- wp:column {"width":"66.66%"} -->
<div class="wp-block-column" style="flex-basis:66.66%"><!-- wp:heading -->
<h2 class="wp-block-heading">Section heading</h2>
<!-- /wp:heading -->

<!-- wp:paragraph -->
<p>Write the section here. The ads stay beside your content on wide screens and move below it on phones.</p>
<!-- /wp:paragraph -->

<!-- wp:paragraph -->
<p>Replace this text with a Query Loop, a list of stories, or anything this part of the page needs.</p>
<!-- /wp:paragraph --></div>
<!-- /wp:column -->

<!-- wp:column {"width":"33.33%","style":{"spacing":{"blockGap":"var:preset|spacing|md"}}} -->
<div class="wp-block-column" style="flex-basis:33.33%"><!-- wp:aegis-ads/ad {"size":"300x250","align":"center"} /-->

<!-- wp:aegis-ads/ad {"size":"300x600","devices":["desktop"],"align":"center"} /--></div>
<!-- /wp:column --></div>
<!-- /wp:columns -->
