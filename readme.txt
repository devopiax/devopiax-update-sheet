=== Devopiax Update Sheet for WooCommerce ===
Contributors: devopiax
Donate link: https://buymeacoffee.com/devopiax
Tags: woocommerce, csv, inventory, sync, stock
Requires at least: 7.1
Tested up to: 7.2
Requires PHP: 8.3
Requires Plugins: woocommerce
WC requires at least: 11.3
WC tested up to: 11.4
Stable tag: 1.2.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Update-only WooCommerce CSV inventory synchroniser with WP-CLI, a REST webhook, cron scheduling and developer hooks.

== Description ==

Devopiax Update Sheet keeps an existing WooCommerce catalogue in step with a remote CSV feed. It matches each row to a product by ID or SKU and updates it in place. Rows without a match are logged and skipped — the plugin never creates products, so a typo'd SKU in a supplier feed cannot pollute your catalogue.

**Highlights**

* Strict update-only engine (ID first, SKU fallback)
* Configurable column mapping, so any supplier's header row works
* Per-field control: name, description, prices, stock quantity/status, manage-stock, publish status
* Optional timestamp bump so updated products read as freshly published
* WP-CLI command with progress bar, `--dry-run` and `--force`
* Token-protected REST webhook for external schedulers
* Dynamic WP-Cron interval with a lock against overlapping runs
* Rotating log file with an in-admin viewer
* Actions and filters at every meaningful point

Source, issue tracker and full developer documentation: https://github.com/devopiax/devopiax-update-sheet

= External services =

This plugin connects to exactly one external service: **the CSV feed URL that you configure yourself** in Settings, or that you pass to the WP-CLI `--feed` flag or the REST `url` parameter. It is not a service operated by the plugin author — you choose it.

* **What is sent:** an HTTP GET request containing only a User-Agent header of the form `DevopiaxSync/1.2.1; https://your-site.com/` and an Accept header. No product data, customer data, or site data is transmitted.
* **What is received:** the CSV body, which is written to a temporary file, parsed, and deleted at the end of the run.
* **When:** on a scheduled cron run, a manual run from the admin screen, a WP-CLI run, or a REST webhook trigger.
* **Terms and privacy policy:** these are determined by whoever operates the feed you point the plugin at. If that is your own supplier or your own server, their terms apply.

The plugin makes no other outbound connections. There is no analytics, telemetry, licence check, update server, or error reporting of any kind, and it loads nothing from a third party on the front end of your site.

= Privacy =

The plugin stores no personal data.

Its settings, last-run statistics and run lock contain configuration and counters only. Its log file records run summaries, updated product IDs and SKUs, and errors.

The single place where personal data could otherwise appear is the REST webhook audit trail. Because an IP address is personal data under the GDPR, the raw IP is never written to the log — it is passed through `hash_hmac()` with the site's own salt and truncated, producing an entry such as `client:3f8a1c92be04`. This distinguishes repeated attempts without storing anything that identifies a person, cannot be reversed, and cannot be matched against a hash from any other site.

No customer or order data is read, no cookies are set, nothing runs on the front end, and no data is shared with the plugin author or any third party. Because no personal data is stored, the plugin registers no personal data exporters or erasers.

To remove all data, tick **Settings → Uninstall → Delete all settings and logs when the plugin is deleted** before deleting the plugin.

= Trademarks =

WooCommerce® and its associated designs are trademarks of Automattic Inc. This plugin is developed independently by Devopiax. It is not affiliated with, endorsed by, or sponsored by Automattic Inc. or WooCommerce.

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/`, or install the ZIP via Plugins → Add New → Upload.
2. Activate it. WooCommerce must be active.
3. Open **Devopiax Update Sheet** in the admin menu, set your CSV URL and column mapping.
4. Optionally set a sync interval, or drive runs from WP-CLI or the REST webhook.

== Frequently Asked Questions ==

= Will it create products that are missing from my store? =

No. That is the plugin's defining constraint. Unmatched rows are logged and skipped.

= Can I sync only stock levels? =

Yes. Include only the columns you care about, and untick the other field groups under Settings → Behaviour.

= What happens if two syncs overlap? =

A lock makes the second run exit immediately. A running sync keeps renewing it, however long it takes. If the process is killed, the lock expires after 15 minutes so it cannot block the schedule permanently.

= My feed is behind HTTP auth. =

Use the `devopiax_sync_request_args` filter to add an Authorization header.

= Does the plugin phone home? =

No. The only outbound request is to the CSV feed URL you configure. See the External services section above.

= My feed is larger than 100 MB. =

Downloads are capped at 100 MB by default to protect the server from a misconfigured or oversized feed. Raise the limit with the `devopiax_sync_max_download_bytes` filter, in bytes.

== Screenshots ==

1. The Settings tab: feed source, schedule, REST webhook and column mapping.
2. The Actions tab: manual run trigger, run status and maintenance.
3. The log viewer, showing the last 20 KB of the run log.
4. The dashboard widget with last-run statistics and the next scheduled run.

== Changelog ==

= 1.2.1 =
* Requires PHP 8.3, WordPress 7.1 and WooCommerce 11.3 or newer. Older PHP versions no longer get security fixes.
* Fixed: the log could be written to the plugin folder when the uploads directory was unavailable.
* Fixed: on multisite, deleting the plugin left the logs of all sites but the main one. Each site's own uninstall setting now applies.
* Security: the log file name now contains a key unique to your site, so it cannot be guessed on servers that ignore .htaccess.
* Code quality: changes to meet the WordPress.org plugin guidelines.

= 1.2.0 =
* Fixed: scheduled (WP-Cron) runs and the REST webhook crashed with "Call to undefined function wp_tempnam()". Manual and WP-CLI runs were not affected.
* Fixed: two syncs triggered at the same moment could both run, and a sync longer than 15 minutes lost its lock.
* Fixed: a feed without the mapped ID or SKU column (wrong delimiter, or a login page instead of a CSV) was reported as a success. It is now an error.
* Fixed: an error in another plugin while saving a product stopped the whole run and left it locked. Only that row fails now.
* Fixed: "Skip unchanged" rewrote some unchanged products on every run.
* Fixed: a quantity for a variation was ignored when its parent product manages stock.
* Fixed: a cell ending in a backslash swallowed the rows after it.
* Fixed: `wp devopiax-sync run --url=<feed>` ignored the given feed, because WP-CLI reserves `--url`. Use `--feed` instead.
* Fixed: the log was written to the plugin folder and lost on every update. It is now in uploads/devopiax-sync, as documented.
* Fixed: a run could lower PHP's memory limit; it now only raises it.
* Performance: products are looked up in batches, and downloads go straight to disk. Unchanged and unmatched rows are many times faster; updates need about a third fewer queries.
* Security: the webhook rate limit can no longer be bypassed with a forged X-Forwarded-For header, and query values in the feed URL are hidden in the log.

= 1.1.3 =
* Fixed: a wrong file name in the plugin bootstrap (`class-devopiax-update-sheet.php` instead of the actual `class-devopiax-sync.php`) caused a fatal error on every page load whenever WooCommerce was active, including on activation. This affected all sites running 1.1.0 through 1.1.2.
* Fixed: ID-based row matching could update a product that had been moved to the trash; it is now skipped like any other non-match.
* Fixed: the WP-CLI/admin progress count could overstate the number of CSV rows when a cell contained an embedded line break; it now counts logical rows instead of physical lines.
* Hardened: manually-entered REST webhook tokens shorter than 20 characters are now rejected in favour of the existing token, instead of leaving the webhook weakly protected.
* Code quality: removed a dead `$method` parameter and an unused localized string.

= 1.1.2 =
* Code quality: fixed the remaining PHPCS/WPCS findings — correct placement of a `phpcs:ignore` comment for the global `devopiax_sync()` accessor, a corrected `@throws RuntimeException` docblock tag on `Devopiax_Sync_Engine::run()`, and reformatted the admin log viewer's embedded PHP so open/close tags aren't split across lines. No functional or behavioral changes.

= 1.1.1 =
* Code quality: adopted PHPCS/WPCS 3.x property syntax in the dev ruleset, registered `manage_woocommerce` as a known capability, and cleared the remaining coding-standard warnings across the codebase (docblocks, array alignment, an unprefixed-global suppression in the uninstall routine, and a parameter rename). No functional or behavioral changes.

= 1.1.0 =
* Security: capped CSV downloads at 100 MB by default (filterable), enforced while streaming, to prevent memory/disk exhaustion from a misconfigured or oversized feed.
* Security: the REST `url` and `force` parameters now require a logged-in admin session — a bare token can no longer redirect the fetch to an arbitrary URL (SSRF) or bypass the concurrency lock.
* Security: added rate limiting — 10 failed REST authentication attempts from the same source trigger a 5-minute lockout.
* Fixed: the Donate link on the Plugins screen now also considers the Buy Me a Coffee URL, not just GitHub Sponsors.
* Added Buy Me a Coffee as a support link.

= 1.0.0 =
* Initial release.

== Upgrade Notice ==

= 1.2.1 =
The log file name can no longer be guessed, and multisite uninstall cleans up every site. Now needs PHP 8.3, WordPress 7.1 and WooCommerce 11.3.

= 1.2.0 =
Critical fix: scheduled syncs and the REST webhook crashed in 1.1.3 and earlier. Also much faster on large feeds. Update recommended for all sites.

= 1.1.3 =
Critical fix: 1.1.0–1.1.2 fatal-error on every page load with WooCommerce active, due to a wrong file name in the plugin bootstrap. Update immediately.

= 1.1.2 =
Coding-standards cleanup only — no functional changes, safe to update any time.

= 1.1.1 =
Coding-standards cleanup only — no functional changes, safe to update any time.

= 1.1.0 =
Security hardening for the REST webhook — recommended for all sites using it. No settings changes needed.

= 1.0.0 =
Initial release.
