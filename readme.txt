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

== Screenshots ==

1. Overview: impressions, viewable impressions, clicks and CTR for the last 30 days, with a daily chart
2. Ads: every ad with its type, status and numbers, and a picker to add image, text, block, HTML and network unit ads
3. Placements: choose where ads show, from theme locations and in-content to sticky footer and popup
4. Networks: connect Google Ad Manager, AdSense, Media.net, Ezoic, Broadstreet and more
5. Insights: cookieless impressions, viewable impressions, clicks, CTR and ad-blocked page views
6. Settings: consent handling before ad networks load

== Changelog ==

= 1.0.0 - Unreleased =
* Initial release.

== External services ==

Aegis Ads contacts a third-party service **only when you turn that service on** in **Aegis → Advertising → Networks** (or use the matching feature). Your own image, text, HTML and block ads, Insights and ads.txt need no outside service. Insights is cookieless and stored on your site.

= Ad network scripts (visitors' browsers) =

* **What:** the network's own ad script, loaded on your pages so it can serve ads.
* **When:** only for a network you enabled and only on pages that show an ad.
* **Data sent:** what the network's script collects (such as the page address and the visitor's IP address). Consent tools can hold the script until a visitor agrees.
* **Services:** Google Ad Manager and AdSense (googlesyndication.com, doubleclick.net) — [Terms](https://policies.google.com/terms), [Privacy](https://policies.google.com/privacy); Media.net — [Privacy](https://www.media.net/privacy-policy); Ezoic (ezojs.com, with the Gatekeeper consent scripts) — [Privacy](https://www.ezoic.com/privacy-policy/); Mediavine — [Privacy](https://www.mediavine.com/privacy-policy/); Raptive (AdThrive) — [Privacy](https://raptive.com/privacy-policy/); Broadstreet — [Privacy](https://broadstreetads.com/privacy-policy/).

= Header bidding =

* **What:** Amazon Publisher Services (c.amazon-adsystem.com) and the Prebid.js file at the address you enter. Both need Aegis Pro.
* **When:** only when you turn on header bidding and enter your publisher ID or Prebid address.
* **Data sent:** what those scripts collect, such as the page address and ad slot sizes.
* **Service:** Amazon Publisher Services — [Privacy](https://advertising.amazon.com/legal/privacy-notice). Prebid.js comes from the host you enter, so read that host's terms.

= Google account connection (your server) =

* **What:** requests to the AdSense and Ad Manager APIs (googleapis.com, oauth2.googleapis.com) that list your ad units so you can import them.
* **When:** only after you connect a Google account with your own OAuth credentials, and when you import units.
* **Data sent:** the OAuth token and the unit list request. The client secret and tokens are stored encrypted.
* **Service:** [Google APIs](https://developers.google.com/terms) — [Privacy](https://policies.google.com/privacy)

= AMP =

* **What:** the amp-ad script from cdn.ampproject.org.
* **When:** only on AMP pages that carry an ad, when an AMP plugin is active.
* **Service:** [AMP Project](https://amp.dev/) — [Privacy](https://policies.google.com/privacy)

= ads.txt redirects =

* **What:** if you use Mediavine, Raptive or Ezoic ads.txt management, your `/ads.txt` redirects to the network's hosted file. Your server sends nothing; the crawler that reads ads.txt follows the redirect.

= Deactivation feedback =

* **What:** when you deactivate Aegis Ads, Aegis Dash shows a short dialog asking why.
* **When:** only if you press **Send and deactivate**. **Skip and deactivate** sends nothing.
* **Data sent:** the reason and note you wrote, the plugin name and version, and your site address and email address only if you tick those boxes.
* **Service:** Atmostfear Entertainment feedback endpoint (www.atmostfear-entertainment.com), the plugin author
