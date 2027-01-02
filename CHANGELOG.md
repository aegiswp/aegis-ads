# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.0.0] - Unreleased

Initial release. Requires the Aegis theme and Aegis Dash 1.2 or later; Pro features unlock with an Aegis Pro license. Tested up to WordPress 7.1.4.

### Added

- **Ads Manager** at **Aegis → Advertising**, in the Aegis Dash frame: Dash's icon rail, a section list under Advertising (Delivery, Supply, Direct Sales, Insights, Settings) and breadcrumbs, with the dark appearance shared with other Aegis screens and only Aegis notices on the screen (with Aegis Dash 1.2 or later, under the shared Aegis bar, where each section's note also shows); an All Ads dashboard, Ads, Placements, Groups, Networks, ads.txt, Advertisers, Packages, Insights and Settings sections; and **Tools** for import, export, and reset.
- **Ad types**: image, text, HTML / code, block, and network unit ads (PHP ads with Aegis Pro), with fallbacks (also shown when AdSense or Ad Manager leaves a unit unfilled), once-per-page, link cloaking, and "Create ad from blocks" in the block editor.
- **WordPress admin look**: buttons, fields, switches, dialogs and save notices follow the sizes and colours of the admin (with Aegis Dash 1.2 or later), with labels in Title Case.
- **Keyboard and screen readers**: popups keep focus until closed, the ad slider has a pause button, and the Ads Manager keeps your place when it redraws, does not read whole screens aloud after a change, names its filter boxes and setup choices, and returns focus to the scope picker button when you press Escape.
- **Placements**: 17 starter placements, all off — theme locations, in content, in feed, sticky footer, popup, slide-in, side rails, ad slider, ad grid, parallax, background skin, and RSS — with page, post type, term, device, and visitor targeting, plus an on-page placer.
- **Networks**: Google Ad Manager (with AdSense and Ad Manager unit import), AdSense, Media.net, Ezoic, Broadstreet, Mediavine, Raptive, and affiliate and sponsor deals; Prebid.js and Amazon Publisher Services header bidding with Aegis Pro.
- **ads.txt and app-ads.txt manager** with suggested lines from connected networks, owner and manager fields (ads.txt 1.1), and the last ten saved versions to restore.
- **WP-CLI and Command Palette**: `wp aegis-ads` lists ads and placements, shows stats, exports, imports and prunes. The Command Palette opens each Ads Manager section.
- **Faster tracking**: impressions and clicks are written in one statement per hundred rows, after the visitor has its answer, instead of one statement per row during the request. A small database migration runner keeps table changes in order.
- **Page debugger**: an Ads item in the admin bar opens a panel that lists every placement as shown, not shown or off, with the reason, plus the consent mode and reserved space.
- **Onboarding**: a four-step setup panel on first run that finds consent tools, WooCommerce, membership plugins, AdSense and other ads plugins, then sets the consent mode, an ads.txt starting point and a first ad. Ad managers can skip it and run it again from the Tools menu or the Onboarding card, which lists the next steps and keeps count.
- **Import from WP AdCenter**: a WordPress export file (Tools, Export, all content) brings over image, code, text and AdSense ads and ad groups, with their dates.
- **Import from WP QUADS**: its settings export brings over code, loop and image ads, random groups, the matching placements and simple "show on" rules.
- **Import from Ad Inserter**: its saved settings, read from this site or from a file, bring over code blocks as ads, with the matching placements, page types and devices.
- **Import from Advanced Ads**: its XML export brings over HTML and image ads, groups, and the matching placements, and lists what could not come over.
- **Auto ads page rules**: Google's Auto ads never load on 404 pages, search results or password-protected posts.
- **Excerpt placement**: your own ads before or after every few excerpts in lists.
- **Clearance rules**: keep in-content ads off headings and images.
- **Whole-ad link**: on code and block ads, one option makes a click anywhere on the ad follow one link, with the click counted.
- **Optimiser compatibility**: the ads script is kept out of the delay and defer lists of Perfmatters, WP Rocket and Autoptimize, so ads are not left empty until the first click. `aegis_ads_optimizer_exclusions` changes the list.
- **Aegis Ad widget**: for themes that still use widget areas, a legacy widget that shows one ad or one ad group. It prints the same markup as the Ad block and the `[aegis_ad]` shortcode.
- **Weighted rotation is free**: ad groups can be created and rotated by weight without Aegis Pro, and the Groups screen is open to every site. Rotating in order and A/B tests stay in Aegis Pro; a group saved in one of those modes rotates by weight while Pro is off.
- **Start and end dates on every ad, free**: an ad now stops before its start and after its end without Aegis Pro, and the Schedule box in the ad form is no longer locked. Day and hour schedules, places and caps stay in Pro.
- **One ad per campaign on a page**: a new setting that holds back a second ad of the same campaign, across placements and in groups, so two designs of one campaign never appear together.
- **Group fallback ad**: a setting that picks the ad shown where an ad group has nothing to show, such as while Aegis Pro is off.
- **Placement by CSS selector**: put an ad before, after, or inside any element of the page, for themes with no location for it.
- **Blocks and patterns**: Ad Slot, Sponsored By, and Ad Packages blocks; an Advertising panel on every post; 17 ad slot, block ad, and media kit patterns.
- **Direct sales**: advertisers, campaigns with goals (an end date before the start date is refused), sponsored content credits, a media kit page, and ad packages sold through WooCommerce (Aegis Pro).
- **Insights**: cookieless impressions, viewable impressions, clicks, and CTR, a chart with daily figures and Day/Week/Month grouping, and a Looker Studio feed; date ranges (with Pro, also a month, a year or two dates), breakdowns, CSV export, email reports, GA4 forwarding, and shareable advertiser reports with Aegis Pro, on links that expire.
- **Settings**: ad label, lazy loading (never for image ads at the top of the page), fixed slot height, consent (IAB TCF, Google Consent Mode, WP Consent API, Global Privacy Control, and common consent plugins), suppression rules, and roles that see no ads.
- **Aegis Pro features**: ad refresh, rotation and A/B tests, schedules and geo and frequency rules, ad-block recovery (its message still appears when a blocker stops the plugin's script), and click-fraud protection.
- **Matching versions**: if Aegis Pro is too old for Aegis Ads, administrators are told to update it. Add-ons switch features on through the `aegis_ads_capabilities` filter.
- **Privacy**: ads and advertiser names can be read over the WordPress REST API only by ad managers.
- **Developers**: template tags, the `[aegis_ad]` shortcode, filters and actions, a REST API under `aegis-ads/v1`, and an **Ads Manager** role.
- **Aegis dashboard**: an **Advertising** card with impressions and clicks from the last 30 days, and the optional Aegis feedback dialog on **Deactivate**.
- **Security and privacy**: PHP ads (Aegis Pro) are for administrators only and stay off with `DISALLOW_FILE_EDIT`; only the Prebid script address (it loads on every page) is administrator-only, while ads.txt, the Google connection, reset, export and import, and setup need the Ads Manager role; only ad managers can set or clear a post's sponsor credit; HTML and JavaScript ads, and setting the Prebid script address, need `unfiltered_html`; REST arguments are validated; the public tracker is rate limited; payments take their seats one at a time; creative uploads from the rate card are limited; a file from another site adds its own ads, advertisers and campaigns instead of overwriting yours, and the sample warns before it changes placements; Google secrets, the Looker Studio token and report link tokens are stored encrypted; advertiser data is covered by the WordPress personal data export and erase tools; consent set to **Wait** loads no network ads until a signal arrives.
- **Uninstall** keeps your ads and settings unless **Delete data on uninstall** is on.
- Updates from GitHub releases through the WordPress update screens, checked against the published SHA-256 when there is one.

[1.0.0]: https://github.com/aegiswp/aegis-ads/releases/tag/v1.0.0
