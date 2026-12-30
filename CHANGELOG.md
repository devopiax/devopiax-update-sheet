# Changelog

All notable changes to this project are documented here.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.2.1] - 2026-12-30

### Fixed

- The log could be written to the plugin's own folder when the uploads directory was unavailable. Nothing is written in that case now.
- On multisite, deleting the plugin only removed the main site's log. Every site's log is now removed.

### Changed

- **Requires PHP 8.3, WordPress 7.1 and WooCommerce 11.3 or newer.** PHP versions before 8.3 no longer get security fixes, or stop getting them at the end of 2026. WordPress does not install or activate the plugin on an older PHP or WordPress version.
- The log file name contains a key unique to the site, so it cannot be guessed on servers that ignore `.htaccess`. An existing log is moved to the new name.
- On multisite, each site's own "Delete all settings and logs" setting now decides what is deleted there. The main site's setting used to decide for all of them.
- The settings screen reads only the plugin's own form fields instead of the whole request.
- The memory limit is raised through WordPress instead of `ini_set()`. The `devopiax_sync_memory_limit` filter works as before.
- Translations are loaded by WordPress itself, without `load_plugin_textdomain()`.
- `PRIVACY.md` is no longer part of the release ZIP. readme.txt has the same information.

### Added

- The four screenshots that readme.txt describes, for the WordPress.org page.

## [1.2.0] - 2026-12-29

### Fixed

- Scheduled (WP-Cron) and REST-triggered runs failed with `Call to undefined function wp_tempnam()`, because WordPress only loads that function in the admin. The crash also left the run locked for 15 minutes. Manual and WP-CLI runs were not affected.
- The run lock was not atomic: syncs triggered at the same moment could all start. It is now a single options row written atomically. A running sync renews it, so runs longer than 15 minutes stay protected, and it is released even after a PHP fatal error.
- A run whose lock is released by hand or taken over with `--force` now stops instead of carrying on beside the new run.
- A feed with neither the mapped ID nor the mapped SKU column is now an error that lists the columns found. It used to be reported as a successful run with every row skipped.
- Errors found while parsing the feed are now recorded as the last run's error.
- A PHP `Error` thrown by another plugin while a product is saved now fails that row only. It used to end the run and leave the lock and the temporary file behind.
- "Skip unchanged" rewrote unchanged products on every run when the feed's stock status or quantity contradicted `manage_stock`, when a name contained `&`, or when a variation had a name.
- A quantity for a variation was ignored when the parent product manages stock.
- A cell ending in a backslash swallowed the rows after it. Quotes are now escaped only by doubling them, as in standard CSV.
- `wp devopiax-sync run --url=<feed>` silently synced the configured feed, because WP-CLI reserves `--url` for the site address. The option is now `--feed`; a `--url` ending in `.csv` is still honoured, with a warning.
- `--quiet` had no effect on the run summary.
- The log was written to the plugin's own folder, and so lost on every update, instead of `uploads/devopiax-sync`.
- The log could grow far beyond 5 MB within a single run.
- A run could lower PHP's memory limit to 512 MB. It now only ever raises it.
- The release ZIP contained an empty `build` folder.

### Changed

- Rows are looked up in batches of 200, which replaces several queries per row with a handful per batch.
- The feed is streamed to disk instead of being held in memory.
- Product caches are no longer cleared a second time after each save.
- The CSV is only read twice when a progress bar needs the total.
- The admin classes are no longer loaded on front-end requests.
- Tested with WordPress 7.2 and WooCommerce 11.4.

### Added

- Filters `devopiax_sync_batch_size` and `devopiax_sync_csv_escape`.

### Security

- The webhook rate limit counted by a header the caller can forge, so it could be bypassed while adding database rows with each request. It now uses the connection's own address. A valid token is always accepted, so failures by others behind the same proxy cannot block it.
- Query values in the feed URL, which often hold an access key, are hidden in the log and in the last-run statistics.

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

[Unreleased]: https://github.com/devopiax/devopiax-update-sheet/compare/v1.2.1...HEAD
[1.2.1]: https://github.com/devopiax/devopiax-update-sheet/compare/v1.2.0...v1.2.1
[1.2.0]: https://github.com/devopiax/devopiax-update-sheet/compare/v1.1.3...v1.2.0
[1.1.3]: https://github.com/devopiax/devopiax-update-sheet/compare/v1.1.2...v1.1.3
[1.1.2]: https://github.com/devopiax/devopiax-update-sheet/compare/v1.1.1...v1.1.2
[1.1.1]: https://github.com/devopiax/devopiax-update-sheet/compare/v1.1.0...v1.1.1
[1.1.0]: https://github.com/devopiax/devopiax-update-sheet/compare/v1.0.0...v1.1.0
[1.0.0]: https://github.com/devopiax/devopiax-update-sheet/releases/tag/v1.0.0
