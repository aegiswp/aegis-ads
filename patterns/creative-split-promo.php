<?php
/**
 * Title: Split Promo
 * Slug: aegis-ads/creative-split-promo
 * Categories: aegis-ads-creatives
 * Keywords: ad, promo, image, split, wide, sponsored, block ad
 * Description: A wide sponsored promotion with an image beside the headline, text, and button.
 * Viewport Width: 1280
 *
 * @package Aegis\Ads
 */

defined( 'ABSPATH' ) || exit;
?>
<!-- wp:columns {"verticalAlignment":"center","metadata":{"name":"Split Promo"},"align":"wide","className":"aegis-ad-creative","style":{"spacing":{"padding":{"top":"var:preset|spacing|sm","right":"var:preset|spacing|sm","bottom":"var:preset|spacing|sm","left":"var:preset|spacing|sm"},"blockGap":{"left":"var:preset|spacing|md"}},"border":{"width":"1px","color":"var:preset|color|neutral-200","radius":"8px"}}} -->
<div class="wp-block-columns alignwide are-vertically-aligned-center aegis-ad-creative has-border-color" style="border-color:var(--wp--preset--color--neutral-200);border-width:1px;border-radius:8px;padding-top:var(--wp--preset--spacing--sm);padding-right:var(--wp--preset--spacing--sm);padding-bottom:var(--wp--preset--spacing--sm);padding-left:var(--wp--preset--spacing--sm)"><!-- wp:column {"verticalAlignment":"center","width":"45%"} -->
<div class="wp-block-column is-vertically-aligned-center" style="flex-basis:45%"><!-- wp:image {"aspectRatio":"4/3","scale":"cover","sizeSlug":"large"} -->
<figure class="wp-block-image size-large"><img alt="" style="aspect-ratio:4/3;object-fit:cover"/></figure>
<!-- /wp:image --></div>
<!-- /wp:column -->

<!-- wp:column {"verticalAlignment":"center","width":"55%"} -->
<div class="wp-block-column is-vertically-aligned-center" style="flex-basis:55%"><!-- wp:paragraph {"className":"aegis-ad-tag","fontSize":"12"} -->
<p class="aegis-ad-tag has-12-font-size">Sponsored</p>
<!-- /wp:paragraph -->

<!-- wp:heading {"level":3,"fontSize":"28"} -->
<h3 class="wp-block-heading has-28-font-size">Make the offer the headline</h3>
<!-- /wp:heading -->

<!-- wp:paragraph -->
<p>Say what it is, who it is for, and why now, in two short sentences.</p>
<!-- /wp:paragraph -->

<!-- wp:buttons -->
<div class="wp-block-buttons"><!-- wp:button -->
<div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="#" rel="sponsored noopener">Get the offer</a></div>
<!-- /wp:button --></div>
<!-- /wp:buttons --></div>
<!-- /wp:column --></div>
<!-- /wp:columns -->
