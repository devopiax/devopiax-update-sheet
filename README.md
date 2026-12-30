<div align="center">

# ⚡ Devopiax Update Sheet for WooCommerce

**Enterprise-Grade Automated CSV Product Inventory Synchronizer for WooCommerce**

[![WordPress](https://img.shields.io/badge/WordPress-5.8%2B-blue.svg)](https://wordpress.org)
[![WooCommerce](https://img.shields.io/badge/WooCommerce-6.0%2B-purple.svg)](https://woocommerce.com)
[![PHP](https://img.shields.io/badge/PHP-7.4%20%7C%208.0%20%7C%208.1%20%7C%208.2%20%7C%208.3-777BB4.svg)](https://php.net)
[![License: GPL v2](https://img.shields.io/badge/License-GPL%20v2-green.svg)](https://www.gnu.org/licenses/gpl-2.0.html)

*A lightweight, robust, update-only inventory synchronization engine built for scaling e-commerce platforms.*

[Features](#-key-features) • [Installation](#-installation) • [CSV Format](#-csv-format) • [WP-CLI](#-wp-cli-integration) • [REST API](#-rest-api-webhook) • [Hooks](#-developer-hooks--filters) • [Support](#-support-the-project)

</div>

---

## 🚀 Key Features

- 🎯 **Strict Update-Only Rule:** Matches existing WooCommerce products by **ID** or **SKU** and updates them. Rows with no match are logged and skipped — never created (zero database bloat).
- 🕒 **Timestamp Bump (Republishing):** Optionally rewrites `post_date` and `post_modified` after each save to push updated products back to the top of shop feeds.
- ⚙️ **Variable WP-Cron Engine:** Customizable update frequency in minutes, with an atomic lock that prevents overlapping runs.
- 💻 **WP-CLI Support:** Run synchronization from the terminal with a live progress bar, `--dry-run` and `--force`.
- 🔗 **REST API Webhook Trigger:** Trigger updates remotely via secured HTTP POST (ideal for GitHub Actions, external cron services, or ERP integrations).
- 🗺️ **Configurable Column Mapping:** Point each WooCommerce property at whatever your supplier's header row happens to be called.
- 🛠️ **Developer Friendly:** Custom actions and filters at every meaningful point in the pipeline.
- 📊 **Dashboard Analytics:** Live widget on the WordPress dashboard showing last execution status, updated item counts, and the next run countdown.
- ⚡ **Performance Optimized:** Streaming download and CSV parser, batched product lookups, periodic cache flushing, and a chunked log viewer that never loads the whole file.

---

## 📥 Installation

### From a release

1. Download the latest `.zip` from the [Releases](https://github.com/devopiax/devopiax-update-sheet/releases) page.
2. Upload it via **WordPress Admin → Plugins → Add New → Upload Plugin**.
3. Activate **Devopiax Update Sheet for WooCommerce**.
4. Open the **Devopiax Update Sheet** entry in the admin sidebar (directly below WooCommerce) and configure your CSV URL, column mapping and sync interval.

### From source

```bash
cd wp-content/plugins
git clone https://github.com/devopiax/devopiax-update-sheet.git
wp plugin activate devopiax-update-sheet
```

**Requirements:** WordPress 5.8+, WooCommerce 6.0+ (HPOS compatible), PHP 7.4+.

---

## 📄 CSV Format

The first row must be a header row. Column names are matched case-insensitively and are fully remappable under **Settings → Column mapping**.

```csv
id,sku,name,regular_price,sale_price,stock_quantity,stock_status,manage_stock,status,description
,DX-1001,Carbon Widget,49.90,39.90,120,instock,yes,publish,"A very good widget."
2418,,Alloy Widget,89.00,,0,outofstock,yes,publish,
```

| Rule | Behaviour |
|---|---|
| Column absent from the feed | That property is left untouched — a `sku,stock_quantity` feed never blanks descriptions. |
| Empty `sale_price` cell | **Clears** the sale price. This is the only field where an empty cell is destructive. |
| Both `id` and `sku` present | `id` wins; `sku` is the fallback. IDs are validated against the post type first. |
| Booleans | `1/0`, `yes/no`, `true/false`, `on/off` |
| Stock status | `instock`, `outofstock`, `onbackorder` (plus `in`, `out`, `available`, `backorder`) |
| Publish status | `publish`, `draft`, `pending`, `private` (plus `active`, `inactive`, `1`, `0`) |
| Quotes inside a cell | Double them (`""`), as in standard CSV. A backslash is an ordinary character. |
| Line endings / BOM | CRLF and lone CR are normalized to LF; a UTF-8 BOM is stripped automatically. |

A ready-to-test file ships as [`sample-inventory.csv`](sample-inventory.csv).

> **Feed size:** downloads are capped at 100 MB by default to protect shared hosting from a misconfigured or oversized feed. Raise it with the `devopiax_sync_max_download_bytes` filter if your catalogue genuinely needs more:
> ```php
> add_filter( 'devopiax_sync_max_download_bytes', fn() => 250 * MB_IN_BYTES );
> ```

---

## 💻 WP-CLI Integration

```bash
# Run synchronization using the saved settings URL
wp devopiax-sync run

# Force synchronization with a custom CSV URL
wp devopiax-sync run --feed="https://example.com/custom-data.csv" --force

# Parse and match without writing anything
wp devopiax-sync run --dry-run

# Inspect configuration and last-run statistics
wp devopiax-sync status --format=json

# Maintenance
wp devopiax-sync log --bytes=40000
wp devopiax-sync clear-log
wp devopiax-sync unlock
wp devopiax-sync regenerate-token
```

On a low-traffic store a system cron entry is more reliable than WP-Cron:

```cron
*/30 * * * * cd /var/www/shop && wp devopiax-sync run --quiet
```

---

## 🔗 REST API Webhook

Trigger synchronization programmatically from an external server or service:

- **Endpoint:** `POST /wp-json/devopiax-sync/v1/trigger`
- **Status:** `GET /wp-json/devopiax-sync/v1/status`
- **Header:** `X-Devopiax-Token: YOUR_SECRET_TOKEN`
- **Query alternative:** `?token=YOUR_SECRET_TOKEN`
- **Optional parameters:** `dry_run` (any authenticated caller); `url` and `force` (logged-in admin session only — see note below)

```bash
curl -X POST https://your-store.com/wp-json/devopiax-sync/v1/trigger \
     -H "X-Devopiax-Token: your_secret_token_here"
```

> **`url` and `force` are ignored for token-only requests.** A bare token is often shared with an external scheduler, so it can trigger the *configured* feed but cannot redirect the fetch to an arbitrary URL (which would be an SSRF risk) or force past the concurrency lock (which would let a retrying scheduler stack up multiple full-catalogue syncs). Both parameters work as documented when the request carries a logged-in admin session instead of a token — e.g. from the admin screen's own AJAX calls.

| Status | Meaning |
|---|---|
| `200` | Run completed; the body carries a `stats` object. |
| `409` | A synchronization is already in progress. |
| `403` | Missing or invalid token. |
| `429` | Too many requests with an invalid token. |
| `500` | Download or parse failure. |

<details>
<summary>GitHub Actions example</summary>

```yaml
name: Sync inventory
on:
  schedule:
    - cron: '0 */2 * * *'
  workflow_dispatch:

jobs:
  trigger:
    runs-on: ubuntu-latest
    steps:
      - name: Trigger Devopiax Update Sheet
        run: |
          curl -sS -f -X POST \
            -H "X-Devopiax-Token: ${{ secrets.DEVOPIAX_SYNC_TOKEN }}" \
            "${{ secrets.STORE_URL }}/wp-json/devopiax-sync/v1/trigger"
```

</details>

---

## 🛠 Developer Hooks & Filters

Extend or alter plugin behaviour without modifying core files.

### Actions

| Hook | Arguments |
|---|---|
| `devopiax_sync_before_process` | `array $args` |
| `devopiax_sync_before_update_product` | `int $product_id, array $data_row` |
| `devopiax_sync_after_update_product` | `int $product_id, array $data_row` |
| `devopiax_sync_after_timestamp_bump` | `int $product_id, string $now` |
| `devopiax_sync_after_process` | `array $stats` |
| `devopiax_sync_log` | `string $message, string $level` |
| `devopiax_sync_loaded` | `Devopiax_Sync $plugin` |

### Filters

| Hook | Arguments | Purpose |
|---|---|---|
| `devopiax_sync_product_data` | `array $product_data, array $csv_row, WC_Product $product` | Alter the property set before saving. Return `[]` to skip the row. |
| `devopiax_sync_resolve_product_id` | `int $product_id, string $id, string $sku` | Override matching. Return `0` to skip. |
| `devopiax_sync_column_map` | `array $map` | Adjust the field → CSV header mapping. |
| `devopiax_sync_settings` | `array $settings` | Override resolved settings (e.g. from `wp-config.php`). |
| `devopiax_sync_request_args` | `array $args, string $url` | Add auth headers or tweak the HTTP fetch. |
| `devopiax_sync_memory_limit` | `string $limit` | Change the memory limit a run asks for. It is only ever raised. |
| `devopiax_sync_batch_size` | `int $rows` | Rows looked up together (default 200). |
| `devopiax_sync_csv_escape` | `string $escape` | CSV escape character (default none). Return `"\\"` for a feed that writes quotes as `\"`. |
| `devopiax_sync_log_dir` | `string $dir` | Relocate the log file. |

### Filter: modify product data before save

```php
add_filter( 'devopiax_sync_product_data', function ( $product_data, $csv_row ) {
	// Example: apply a 10% discount to the regular price before saving.
	if ( isset( $product_data['regular_price'] ) ) {
		$product_data['regular_price'] = wc_format_decimal( (float) $product_data['regular_price'] * 0.90 );
	}

	return $product_data;
}, 10, 2 );
```

### Action: perform something after a product update

```php
add_action( 'devopiax_sync_after_update_product', function ( $product_id, $data_row ) {
	// Trigger a custom notification or a third-party cache flush.
	error_log( "Product ID {$product_id} was updated via Devopiax Update Sheet." );
}, 10, 2 );
```

### Trigger a sync from your own code

```php
$stats = devopiax_sync()->sync( array( 'source' => 'my-integration' ) );
```

---

## 📝 Logging

Logs are written to `wp-content/uploads/devopiax-sync/`, protected by an `.htaccess` deny rule and a file name with a key unique to the site, with ISO-8601 timestamps and automatic truncation at 5 MB. The admin viewer streams the last 20 KB.

Set the log level to **Debug** while calibrating a new feed — it records every skipped row and the reason. Return to **Info** afterwards; a 50,000-row feed at debug level is a lot of disk.

---

## 🩺 Troubleshooting

| Symptom | Likely cause |
|---|---|
| "A synchronisation is already running" | Another run is in progress, or a previous one was killed. Use **Actions → Release lock** or `wp devopiax-sync unlock`. A killed run's lock also expires on its own after 15 minutes. |
| "The CSV has neither the ID nor the SKU column" | Column mapping doesn't match your header row, the feed uses a different delimiter, or the URL returns a web page instead of a CSV. The message lists the columns that were found. |
| Every row is skipped | None of the IDs or SKUs exist in the store. Check the log at debug level — it prints each one. |
| Manual run times out in the browser | Use WP-CLI or the REST trigger for large feeds; the run continues server-side even when the browser gives up. |
| Prices update but stock doesn't | `manage_stock` is off on those products and the feed has no `manage_stock` column. Add one, or supply `stock_quantity` and let the plugin infer it. |
| Cron never fires | WP-Cron only runs on page loads. On a quiet store, disable it here and drive the sync from a system cron entry or the REST webhook. |

---

## 🔐 Security

Every admin write path checks `manage_woocommerce` **and** a nonce. The REST endpoint compares tokens with `hash_equals()` and stays disabled while no token is set. To report a vulnerability, see [SECURITY.md](SECURITY.md) — please don't open a public issue.

---

## 🕵️ Privacy & External Services

**This plugin contacts exactly one external service: the CSV feed URL you configure.** No analytics, no telemetry, no licence server, no update checks, no third-party fonts or scripts. The plugin's authors receive nothing about your site.

The outbound request carries only a `User-Agent` of the form `DevopiaxSync/1.2.1; https://your-site.com/` and an `Accept` header. **No product data, customer data, or site data is transmitted.**

It stores no personal data. The one place personal data could have appeared — the REST webhook audit trail — logs a salted, truncated `hash_hmac()` fingerprint instead of the raw IP address, since an IP is personal data under the GDPR:

```
[2026-08-14T09:12:44+00:00] [ERROR] REST authentication failed from client:3f8a1c92be04.
```

Nothing runs on the front end, no cookies are set, and no customer or order data is read. Full disclosure in [PRIVACY.md](PRIVACY.md).

---

## 💖 Support the Project

Devopiax Update Sheet is open-source software built and maintained by **Devopiax**. There is no paid tier and nothing to buy. If the plugin saves you time, the most useful things you can do cost nothing:

- ⭐ **Star the repository** — it's the main way other WooCommerce developers find it
- 🐛 **Report bugs you hit**, with the feed shape that triggered them
- 🌍 **Contribute a translation** for your language
- 📣 **Tell someone** who is still updating stock by hand

If you'd like to chip in anyway:

- ☕ [Buy Me a Coffee](https://buymeacoffee.com/devopiax)

GitHub Sponsors isn't open yet — it needs separate approval from GitHub beyond just having an account, and will appear here (with a Sponsor button on the repository) once that's live. More about the maintainers at [devopiax.com](https://devopiax.com).


---

## 🤝 Contributing

Pull requests are welcome — see [CONTRIBUTING.md](CONTRIBUTING.md) for coding standards and the review process. Release history lives in [CHANGELOG.md](CHANGELOG.md), and community expectations in [CODE_OF_CONDUCT.md](CODE_OF_CONDUCT.md).

---

## 📜 License

Distributed under the **GPL v2 or later** license. See [LICENSE](LICENSE) for the full text.

### Trademarks

WooCommerce® and its associated designs are trademarks of Automattic Inc. This plugin is developed independently by Devopiax. It is not affiliated with, endorsed by, or sponsored by Automattic Inc. or WooCommerce.
