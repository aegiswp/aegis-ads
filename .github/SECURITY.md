# Security Policy

## Supported Versions

| Version | Supported          | Security Updates |
| ------- | ------------------ | ---------------- |
| 1.0.x   | :white_check_mark: | :white_check_mark: |
| dev     | :white_check_mark: | :white_check_mark: |
| main    | :white_check_mark: | :white_check_mark: |

## Reporting a Vulnerability

**Please do not open a public GitHub issue for security vulnerabilities.**

1. **GitHub Security Advisory (recommended):** [Report a vulnerability](https://github.com/aegiswp/aegis-ads/security/advisories/new)
2. **Email:** `mail@atmostfear-entertainment.com`
3. **PGP Key:** `https://www.atmostfear-entertainment.com/aegis/security/pgp`
4. **Include:** description, reproduction steps or PoC, impact, WordPress / PHP / Aegis Ads versions, and whether any other Aegis plugin was active (never paste network API keys, OAuth secrets, or advertiser report links)

## Response Timeline

- **Initial Response**: Within 48 hours
- **Detailed Assessment**: Within 5 business days
- **Patch Release**: Within 14 days for critical vulnerabilities
- **Public Disclosure**: After a patch is available (typically 7–14 days later)

## Scope

- Aegis Ads PHP, blocks, patterns, and shipped front-end and admin scripts
- REST routes under `aegis-ads/v1`, including the public `/track` and `/looker` endpoints
- Advertiser report links, the ad click redirect (`?aegis_go=`), ads.txt output, and package bookings
- Capability checks for the **Ads Manager** role and PHP / HTML ad creatives

## Out of Scope

Third-party ad networks and their scripts, WooCommerce checkout, custom site code, modified Aegis Ads files, and the separate [theme](https://github.com/aegiswp/aegis), and [free plugin](https://github.com/aegiswp/aegis-dash) repositories (report those upstream).

For non-security bugs, use the [Bug Report](https://github.com/aegiswp/aegis-ads/issues/new?template=bug_report.yml) template.
