# GitHub Actions — Aegis Ads

| Workflow | File | Purpose |
|----------|------|---------|
| CI | `workflows/ci.yml` | Composer install, PHP 8.1 syntax check, PHPCS, JSON validation, version match, required-file checks |
| Spelling | `workflows/spelling.yml` | Typos via `.typos.toml` |
| Stale | `workflows/stale.yml` | Auto-close inactive issues/PRs |
| Release | `workflows/release.yml` | Tag `v*` → check the tag matches the plugin version, package zip with `.distignore`, draft GitHub Release |

## Release packaging

- **Included:** `aegis-ads.php`, `uninstall.php`, `index.php`, `LICENSE`, `readme.txt`, `src/`, `assets/`, `blocks/`, `patterns/`, `languages/`, `sample/`
- **Excluded:** `.github/`, `docs/`, `vendor/`, Composer manifests, PHPCS config, community files — see root `.distignore`
- **Parity:** `.gitattributes` `export-ignore` mirrors `.distignore` for `git archive`
- **Updates:** `src/Admin/GitHubUpdater.php` reads the latest release of `aegiswp/aegis-ads` and installs its `aegis-ads.zip` asset. Keep the asset name and the `v1.2.3` tag format.

## Cutting a release

1. Set the same version in the `Version:` header and `VERSION` constant of `aegis-ads.php`, `Stable tag:` in `readme.txt`, and `composer.json`.
2. Move the `CHANGELOG.md` and `readme.txt` changelog entries from Unreleased to the release date.
3. Merge `dev` into `main`, tag `vX.Y.Z` on `main`, and push the tag.
4. Review the draft release and publish it.

Local dry-run:

```bash
rsync -am ./ /tmp/aegis-ads-dist/aegis-ads/ --exclude-from='.distignore'
```
