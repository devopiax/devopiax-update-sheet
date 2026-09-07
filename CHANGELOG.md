# Changelog

All notable changes to this project are documented here.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.1.3] - 2026-09-07

### Fixed

- `devopiax_sync_load_files()` in `devopiax-update-sheet.php` required a nonexistent file, `includes/class-devopiax-update-sheet.php`, instead of the actual `includes/class-devopiax-sync.php` where `Devopiax_Sync` is defined. This caused a PHP fatal error on every page load whenever WooCommerce was active — including on activation — from the file's introduction in 1.1.0 through 1.1.2.
- `Devopiax_Sync_Engine::resolve_product_id()` could match a CSV row against a product in the trash; it now also requires the post status not be `trash`.
- `Devopiax_Sync_Engine::count_rows()` used `fgets()` to estimate the CSV row count for progress reporting, which overcounts when a quoted cell contains an embedded newline; it now uses `fgetcsv()` with the configured delimiter/enclosure so it counts logical rows.

### Security

- `Devopiax_Sync_Settings::sanitize()` now rejects a manually-entered `rest_token` shorter than 20 characters, keeping the previously stored token instead. Clearing the field entirely is still allowed and disables the REST endpoint as before.

### Changed

- Removed the unused `$method` parameter from `Devopiax_Sync_Admin::authorize()` (both branches called `check_admin_referer()` identically).
- Removed the unused `i18n.copied` localized string from the admin screen's script data (no clipboard-copy UI consumes it).

## [1.1.2] - 2026-08-20

### Changed

- Moved the `phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed` suppression in `class-devopiax-sync.php` to sit directly above the flagged `devopiax_sync()` function declaration instead of above its docblock, so it actually suppresses the violation it targets.
- Corrected the `@throws` tag on `Devopiax_Sync_Engine::run()` to reference `RuntimeException` (the exception actually thrown) instead of the generic `Exception`, with a short note on when it's thrown.
- Reformatted the admin Log tab's textarea markup in `class-devopiax-sync-admin.php` so the embedded PHP block is a single-line, single-statement echo (precomputed into a `$log_display` variable beforehand), matching the pattern already used for the REST curl example, instead of splitting `<?php` / `?>` across lines mixed with HTML.

No functional or behavioral changes.

## [1.1.1] - 2026-08-17

### Changed

- Updated `phpcs.xml.dist` to PHPCS/WPCS 3.x property syntax (`<element value="...">` nodes instead of comma-separated `value=""` attributes) for `text_domain` and `prefixes`.
- Registered `manage_woocommerce` as a known custom capability so `WordPress.WP.Capabilities` no longer flags it in the REST controller.
- Cleared the remaining WPCS warnings: file-header docblock format, array double-arrow alignment (aligned to the single longest key per array, not per visual sub-group), a documented `@throws` tag on `Devopiax_Sync_Engine::run()`, an explicit suppression for the `memory_limit` `ini_set()` call, and an unprefixed-global suppression for uninstall.php's intentionally short `$devopiax_*` cleanup variables.
- Renamed the `$default` parameter on `Devopiax_Sync_Settings::get()` to `$default_value` for clarity.
- Rebuilt the REST settings screen's curl example so its multi-line indentation lives inside a PHP string rather than as raw space-indented source lines, without changing the rendered output.

No functional or behavioral changes.

## [1.1.0] - 2026-08-16

### Security

- CSV downloads are now capped at 100 MB by default (`devopiax_sync_max_download_bytes` filter), enforced while streaming, preventing memory/disk exhaustion from a misconfigured or hostile feed URL.
- REST `url` and `force` parameters now require a logged-in `manage_woocommerce` session; a bare token can no longer redirect the fetch to an arbitrary URL (SSRF) or bypass the concurrency lock.
- Added rate limiting: 10 failed REST authentication attempts from the same fingerprint trigger a 5-minute lockout.
- REST token input (header and query parameter) is length-clamped before comparison; the stored token itself is capped at 128 characters.

### Added

- Buy Me a Coffee added as a support link.

### Fixed

- The Plugins-screen Donate link now also falls back to the Buy Me a Coffee URL, not just GitHub Sponsors, so it appears as soon as either is configured.

## [1.0.0] - 2026-08-14

### Added

- Core update-only synchronization engine: matches products by ID or SKU, never creates.
- Configurable CSV column mapping with case-insensitive header matching.
- Per-field update toggles for name, description, prices, stock and publish status.
- Optional timestamp bump (`post_date` / `post_modified`) to force republished status.
- WP-CLI command `wp devopiax-sync` with `run`, `status`, `log`, `clear-log`, `unlock` and `regenerate-token` subcommands, plus `--url`, `--force`, `--dry-run` and `--quiet` flags.
- REST API: token-protected `POST /wp-json/devopiax-sync/v1/trigger` and `GET /wp-json/devopiax-sync/v1/status`.
- WP-Cron scheduling with a dynamic minute-based interval (`0` disables it).
- Transient locking with a 15-minute TTL to prevent overlapping runs.
- Rotating log file with ISO-8601 timestamps, 5 MB truncation and a 20 KB in-admin viewer.
- Branded admin screen with Settings, Actions, Log and Support tabs.
- Dashboard widget showing last-run statistics and the next scheduled run.
- Plugin row action links for Settings, GitHub and Donate.
- Developer actions and filters covering the full pipeline.
- HPOS (Custom Order Tables) and Cart/Checkout Blocks compatibility declarations.
- Opt-in data removal on uninstall, multisite aware.

[Unreleased]: https://github.com/devopiax/devopiax-update-sheet/compare/v1.1.3...HEAD
[1.1.3]: https://github.com/devopiax/devopiax-update-sheet/compare/v1.1.2...v1.1.3
[1.1.2]: https://github.com/devopiax/devopiax-update-sheet/compare/v1.1.1...v1.1.2
[1.1.1]: https://github.com/devopiax/devopiax-update-sheet/compare/v1.1.0...v1.1.1
[1.1.0]: https://github.com/devopiax/devopiax-update-sheet/compare/v1.0.0...v1.1.0
[1.0.0]: https://github.com/devopiax/devopiax-update-sheet/releases/tag/v1.0.0
