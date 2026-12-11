<?php
/**
 * Title: Presented By Banner
 * Slug: aegis-ads/creative-sponsor-banner
 * Categories: aegis-ads-creatives
 * Keywords: ad, sponsor, presented by, partner, logo, block ad
 * Description: A wide Presented by strip with the sponsor logo, a line of text, and a link.
 * Viewport Width: 1280
 *
 * @package Aegis\Ads
 */

defined( 'ABSPATH' ) || exit;
?>
<!-- wp:group {"metadata":{"name":"Presented By Banner"},"align":"wide","className":"aegis-ad-creative","style":{"spacing":{"padding":{"top":"var:preset|spacing|sm","right":"var:preset|spacing|md","bottom":"var:preset|spacing|sm","left":"var:preset|spacing|md"}},"border":{"width":"1px","color":"var:preset|color|neutral-200","radius":"8px"}},"layout":{"type":"flex","flexWrap":"wrap","justifyContent":"space-between","verticalAlignment":"center"}} -->
<div class="wp-block-group alignwide aegis-ad-creative has-border-color" style="border-color:var(--wp--preset--color--neutral-200);border-width:1px;border-radius:8px;padding-top:var(--wp--preset--spacing--sm);padding-right:var(--wp--preset--spacing--md);padding-bottom:var(--wp--preset--spacing--sm);padding-left:var(--wp--preset--spacing--md)"><!-- wp:group {"style":{"spacing":{"blockGap":"var:preset|spacing|sm"}},"layout":{"type":"flex","flexWrap":"nowrap","verticalAlignment":"center"}} -->
<div class="wp-block-group"><!-- wp:paragraph {"className":"aegis-ad-tag","fontSize":"12"} -->
<p class="aegis-ad-tag has-12-font-size">Presented by</p>
<!-- /wp:paragraph -->

<!-- wp:image {"width":"140px","sizeSlug":"medium"} -->
<figure class="wp-block-image size-medium is-resized"><img alt="Sponsor logo" style="width:140px"/></figure>
<!-- /wp:image --></div>
<!-- /wp:group -->

<!-- wp:paragraph -->
<p>This section is made possible by our partner.</p>
<!-- /wp:paragraph -->

<!-- wp:buttons -->
<div class="wp-block-buttons"><!-- wp:button {"className":"is-style-ghost"} -->
<div class="wp-block-button is-style-ghost"><a class="wp-block-button__link wp-element-button" href="#" rel="sponsored noopener">Visit sponsor</a></div>
<!-- /wp:button --></div>
<!-- /wp:buttons --></div>
<!-- /wp:group -->
