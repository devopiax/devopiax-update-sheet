# Changelog

All notable changes to this project are documented here.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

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

[Unreleased]: https://github.com/devopiax/devopiax-update-sheet/compare/v1.1.0...HEAD
[1.1.0]: https://github.com/devopiax/devopiax-update-sheet/compare/v1.0.0...v1.1.0
[1.0.0]: https://github.com/devopiax/devopiax-update-sheet/releases/tag/v1.0.0
