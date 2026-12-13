# Aegis Ads

[![CI](https://github.com/aegiswp/aegis-ads/actions/workflows/ci.yml/badge.svg)](https://github.com/aegiswp/aegis-ads/actions/workflows/ci.yml)
[![Spelling](https://github.com/aegiswp/aegis-ads/actions/workflows/spelling.yml/badge.svg)](https://github.com/aegiswp/aegis-ads/actions/workflows/spelling.yml)
[![CodeQL](https://github.com/aegiswp/aegis-ads/actions/workflows/github-code-scanning/codeql/badge.svg)](https://github.com/aegiswp/aegis-ads/actions/workflows/github-code-scanning/codeql)
![License: GPL-2.0-or-later](https://img.shields.io/badge/license-GPL--2.0--or--later-blue)
![Requires WordPress 7.0+](https://img.shields.io/badge/WordPress-7.0%2B-21759b)
![Requires PHP 8.1+](https://img.shields.io/badge/PHP-8.1%2B-777bb4)

Ads add-on for the [Aegis block theme](https://github.com/aegiswp/aegis) and [Aegis free plugin](https://github.com/aegiswp/aegis-dash). Run your own image, text, HTML, and block ads, connect ad networks, place ads anywhere on the page, manage advertisers and sponsored posts, and see how every ad performs. [Aegis Pro](https://www.atmostfear-entertainment.com/docs/aegis/plugins/pro/) unlocks the Pro features.

**Canonical repository:** [github.com/aegiswp/aegis-ads](https://github.com/aegiswp/aegis-ads)

## Documentation

- [Aegis Ads handbook](https://www.atmostfear-entertainment.com/docs/aegis/plugins/ads/)
- [Developers: hooks, REST, template tags](https://www.atmostfear-entertainment.com/docs/aegis/plugins/ads/)
- [Aegis Dash docs](https://www.atmostfear-entertainment.com/docs/aegis/plugins/dash/)
- [Plugin readme](readme.txt) · [Changelog](CHANGELOG.md)

## Features

| Area | Free | Aegis Pro |
|------|------|-----------|
| **Ads** | Image, text, HTML / code, block, and network unit ads; "Create ad from blocks" | PHP ads, schedules, country, city, and radius targeting, frequency caps |
| **Placements** | Theme locations, in content, in feed, slider, grid, parallax, background skin, sticky footer, popup, slide-in, side rails, RSS | Scroll and exit-intent triggers, Visibility Presets |
| **Networks** | Google Ad Manager, AdSense, Media.net, Ezoic, Broadstreet, Mediavine, Raptive, affiliate and sponsor deals | Prebid.js and Amazon Publisher Services header bidding |
| **Blocks & patterns** | Ad Slot, Sponsored By, and Ad Packages blocks; Advertising panel on each post; 17 patterns | — |
| **Direct sales** | Advertisers, campaigns with goals, sponsored content, media kit page | Ad packages sold through WooCommerce, shareable advertiser reports |
| **Insights** | Impressions, viewable impressions, clicks, and CTR for 30 days, by ad | Date ranges, breakdowns, CSV export, email reports, GA4 forwarding |
| **Optimization** | ads.txt manager, lazy loading, fixed slot height, consent tools, suppression rules | Ad refresh, rotation and A/B tests, click-fraud protection, ad-block recovery |

## Requirements

- WordPress 7.0+ and PHP 8.1+
- The **Aegis** theme, or a child of it
- **Aegis Dash** (declared in `Requires Plugins`)
- **Aegis Pro** for the Pro features; WooCommerce optional, for selling ad packages

## Quick start

1. Activate the free Aegis plugin, then Aegis Ads.
2. Open **Aegis → Advertising**. Use **Tools → Import → Import sample ads** to try every ad type, or add your own ad from **Add Items**.
3. Open **Placements**, choose an ad, and switch a placement on.

### Development

```bash
cd wp-content/plugins/aegis-ads
composer install
composer lint
```

There is no build step: admin and front-end scripts in `assets/` ship as written. See [CONTRIBUTING.md](CONTRIBUTING.md). Release zips exclude GitHub, docs, and Composer tooling via `.distignore`; see [.github/WORKFLOWS.md](.github/WORKFLOWS.md).

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
