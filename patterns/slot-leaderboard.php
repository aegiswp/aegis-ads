<?php
/**
 * Title: Leaderboard Ad
 * Slug: aegis-ads/slot-leaderboard
 * Categories: aegis-ads-slots
 * Keywords: ad, leaderboard, banner, 728x90, header
 * Description: A 728×90 leaderboard on desktop and tablet, swapped for a 320×50 banner on phones.
 * Viewport Width: 1280
 *
 * @package Aegis\Ads
 */

defined( 'ABSPATH' ) || exit;
?>
<!-- wp:group {"metadata":{"name":"Leaderboard Ad"},"align":"wide","className":"aegis-ad-section","style":{"spacing":{"padding":{"top":"var:preset|spacing|lg","bottom":"var:preset|spacing|lg"}}},"layout":{"type":"constrained"}} -->
<div class="wp-block-group alignwide aegis-ad-section" style="padding-top:var(--wp--preset--spacing--lg);padding-bottom:var(--wp--preset--spacing--lg)"><!-- wp:aegis-ads/ad {"size":"728x90","devices":["desktop","tablet"],"align":"center"} /-->

<!-- wp:aegis-ads/ad {"size":"320x50","devices":["mobile"],"align":"center"} /--></div>
<!-- /wp:group -->
