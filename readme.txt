=== Aegis Ads ===
Contributors: atmostfear
Tags: ads, advertising, adsense, ad manager, ads.txt
Requires at least: 7.0
Tested up to: 7.2
Requires PHP: 8.1
Requires Plugins: aegis-dash
Stable tag: 1.0.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Ads for Aegis sites: your own ads and ad networks, placements, ads.txt, advertisers and sponsored content, and Insights.

== Description ==

Aegis Ads is the ads add-on for sites built with the Aegis theme and Aegis Dash. Everything lives in **Aegis → Advertising**.

* **Your own ads** — Image, text, HTML / code, and block ads (PHP ads with Aegis Pro), designed in the block editor or turned into an ad from selected blocks
* **Ad networks** — Google Ad Manager, AdSense, Media.net, Ezoic, Broadstreet, Mediavine, Raptive, and affiliate and sponsor deals
* **Placements** — Theme locations, in content, in feed, sticky footer, popup, slide-in, side rails, ad slider, ad grid, parallax, background skin, and RSS, with page, post type, term, device, and visitor targeting
* **Blocks and patterns** — Ad Slot, Sponsored By, and Ad Packages blocks, an Advertising panel on each post, and 17 ad slot, block ad, and media kit patterns
* **ads.txt** — Serve ads.txt and app-ads.txt, with suggested lines from your networks
* **Direct sales** — Advertisers, campaigns with goals, sponsored content credits, and a media kit page
* **Insights** — Cookieless impressions, viewable impressions, clicks, and CTR
* **Privacy and control** — Consent tools (IAB TCF, Google Consent Mode, and common consent plugins), suppression rules, lazy loading, and fixed slot heights

With **Aegis Pro**:

* Schedules, country, city, and radius targeting, and frequency caps
* Rotation and A/B tests, ad refresh, ad-block recovery, and click-fraud protection
* Prebid.js and Amazon Publisher Services header bidding
* Ad packages sold through WooCommerce, advertiser reports, Insights date ranges, breakdowns, CSV export, and email reports

Documentation: https://www.atmostfear-entertainment.com/docs/aegis/plugins/ads/

== Installation ==

1. Install and activate the Aegis theme (or a child of it) and Aegis Dash 1.2 or later. Both are required. Aegis Pro unlocks the Pro features.
2. Upload the `aegis-ads` folder to `/wp-content/plugins/` (or install from a release zip).
3. Activate Aegis Ads through the Plugins menu.
4. Open **Aegis → Advertising**. To try every ad type, use **Tools → Import → Import sample ads**.

On activation Aegis Ads creates its Insights table and 17 starter placements, all switched off.

Development and release packaging notes live in the [Aegis Ads repository](https://github.com/aegiswp/aegis-ads) (`CONTRIBUTING.md`, `.distignore`, `.github/WORKFLOWS.md`).

== Frequently Asked Questions ==

= Does Aegis Ads work on its own? =

No. It is part of the Aegis products and needs the Aegis theme (or a child of it) and Aegis Dash 1.2 or later. If either is missing or older, Aegis Ads loads nothing and shows a notice. Your ads and settings are kept.

= Does it set cookies? =

No. Frequency caps and Insights use the browser's local and session storage. Ad networks you connect may set their own cookies; use the Consent settings to hold them until a visitor accepts.

= Where do updates come from? =

From releases of the GitHub repository, through the normal WordPress update screens.

== Changelog ==

= 1.0.0 - Unreleased =
* Initial release.
