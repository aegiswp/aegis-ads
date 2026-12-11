# Contributing to Aegis Ads

Thank you for your interest in contributing to Aegis Ads ([github.com/aegiswp/aegis-ads](https://github.com/aegiswp/aegis-ads)).

## Prerequisites

- Free **Aegis** plugin ([aegiswp/plugin](https://github.com/aegiswp/plugin)) — required; Aegis Ads loads nothing without it
- **Aegis** theme ([aegiswp/theme](https://github.com/aegiswp/theme)) — recommended; theme locations come from it
- **Aegis Pro** ([aegiswp/pro](https://github.com/aegiswp/pro)) — to work on Pro-gated features
- **WooCommerce** — only to work on ad packages
- WordPress 7.0+ and PHP 8.1+

## Development Setup

1. Clone into `wp-content/plugins/aegis-ads`:

```bash
git clone https://github.com/aegiswp/aegis-ads.git
cd aegis-ads
```

2. Install the coding-standards tools:

```bash
composer install
```

Composer is dev-only here. The plugin has its own autoloader (`src/autoload.php`) and ships no `vendor/`.

3. Activate the free Aegis plugin, then Aegis Ads. **Tools → Import → Import sample ads** fills the Ads Manager with one ad of each type.

There is no build step. `assets/admin/*.js`, `assets/js/*.js`, and `assets/css/*.css` are edited and shipped as written.

## Coding Standards

```bash
composer lint          # PHPCS (WordPress Coding Standards)
composer standards:fix # PHPCBF
```

Text domain: `aegis-ads`. PHP namespace: `Aegis\Ads\`, autoloaded from `src/`. Global functions, hooks, options, and meta keys use the `aegis_ads_` prefix.

## Documentation

The handbook in `docs/` is the source of the published docs. Update it in the same pull request as the code: the page that describes the behavior, plus `docs/reference/data.md` and `docs/reference/developers.md` when options, routes, hooks, or blocks change. A new page is listed in `docs/aegis-docs.json` and `docs/_sidebar.md`. Code examples go in **Aegis → Code Snippets**, not a theme's `functions.php`.

## Branch Strategy

- `main` — production-ready code
- `dev` — integration branch
- `feature/*` / `bugfix/*` / `hotfix/*` — work branches

Open pull requests against `dev` unless the change is a hotfix for `main`.

## Pull Requests

Use the PR template. Test with Aegis Pro on and off, and add an entry to `CHANGELOG.md` and the `readme.txt` changelog.

## Releases

See [.github/WORKFLOWS.md](.github/WORKFLOWS.md). Tagging `vX.Y.Z` builds `aegis-ads.zip` and a draft GitHub Release; sites update from that release.

## Related Repositories

- Theme: [aegiswp/theme](https://github.com/aegiswp/theme)
- Free plugin: [aegiswp/plugin](https://github.com/aegiswp/plugin)
- Pro: [aegiswp/pro](https://github.com/aegiswp/pro)

## License

Contributions are licensed under GPL-2.0-or-later.
