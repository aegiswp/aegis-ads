<?php
/**
 * Title: In-Article Ad
 * Slug: aegis-ads/slot-in-article
 * Categories: aegis-ads-slots
 * Keywords: ad, in-article, content, story, 300x250
 * Description: An ad break inside an article, set apart from the story by rules, with a note that the story continues.
 * Viewport Width: 1280
 *
 * @package Aegis\Ads
 */

defined( 'ABSPATH' ) || exit;
?>
<!-- wp:group {"metadata":{"name":"In-Article Ad"},"className":"aegis-ad-section aegis-ad-break","style":{"spacing":{"margin":{"top":"var:preset|spacing|md","bottom":"var:preset|spacing|md"},"padding":{"top":"var:preset|spacing|sm","bottom":"var:preset|spacing|sm"},"blockGap":"var:preset|spacing|xs"},"border":{"top":{"color":"var:preset|color|neutral-200","width":"1px"},"bottom":{"color":"var:preset|color|neutral-200","width":"1px"}}},"layout":{"type":"constrained"}} -->
<div class="wp-block-group aegis-ad-section aegis-ad-break" style="border-top-color:var(--wp--preset--color--neutral-200);border-top-width:1px;border-bottom-color:var(--wp--preset--color--neutral-200);border-bottom-width:1px;margin-top:var(--wp--preset--spacing--md);margin-bottom:var(--wp--preset--spacing--md);padding-top:var(--wp--preset--spacing--sm);padding-bottom:var(--wp--preset--spacing--sm)"><!-- wp:aegis-ads/ad {"size":"300x250","align":"center"} /-->

<!-- wp:paragraph {"align":"center","className":"aegis-ad-note","fontSize":"12"} -->
<p class="has-text-align-center aegis-ad-note has-12-font-size">Story continues below</p>
<!-- /wp:paragraph --></div>
<!-- /wp:group -->
