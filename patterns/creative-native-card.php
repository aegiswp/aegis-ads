<?php
/**
 * Title: Sponsored Card
 * Slug: aegis-ads/creative-native-card
 * Categories: aegis-ads-creatives
 * Keywords: ad, native, sponsored, card, in-feed, block ad
 * Description: A native sponsored card: image, Sponsored tag, headline, short text, and a button. Use it as a block ad in feeds and sidebars.
 * Viewport Width: 1280
 *
 * @package Aegis\Ads
 */

defined( 'ABSPATH' ) || exit;
?>
<!-- wp:group {"metadata":{"name":"Sponsored Card"},"align":"wide","className":"aegis-ad-creative","style":{"spacing":{"padding":{"top":"var:preset|spacing|sm","right":"var:preset|spacing|sm","bottom":"var:preset|spacing|sm","left":"var:preset|spacing|sm"},"blockGap":"var:preset|spacing|xs"},"border":{"width":"1px","color":"var:preset|color|neutral-200","radius":"8px"}},"layout":{"type":"default"}} -->
<div class="wp-block-group alignwide aegis-ad-creative has-border-color" style="border-color:var(--wp--preset--color--neutral-200);border-width:1px;border-radius:8px;padding-top:var(--wp--preset--spacing--sm);padding-right:var(--wp--preset--spacing--sm);padding-bottom:var(--wp--preset--spacing--sm);padding-left:var(--wp--preset--spacing--sm)"><!-- wp:image {"aspectRatio":"16/9","scale":"cover","sizeSlug":"large"} -->
<figure class="wp-block-image size-large"><img alt="" style="aspect-ratio:16/9;object-fit:cover"/></figure>
<!-- /wp:image -->

<!-- wp:paragraph {"className":"aegis-ad-tag","fontSize":"12"} -->
<p class="aegis-ad-tag has-12-font-size">Sponsored</p>
<!-- /wp:paragraph -->

<!-- wp:heading {"level":3,"fontSize":"20"} -->
<h3 class="wp-block-heading has-20-font-size">A headline that tells readers what they get</h3>
<!-- /wp:heading -->

<!-- wp:paragraph {"fontSize":"15"} -->
<p class="has-15-font-size">One or two sentences about the offer, written for your readers.</p>
<!-- /wp:paragraph -->

<!-- wp:buttons -->
<div class="wp-block-buttons"><!-- wp:button -->
<div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="#" rel="sponsored noopener">Learn more</a></div>
<!-- /wp:button --></div>
<!-- /wp:buttons --></div>
<!-- /wp:group -->
