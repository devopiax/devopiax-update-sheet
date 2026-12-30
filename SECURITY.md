# Security Policy

## Supported Versions

| Version | Supported |
|---------|-----------|
| 1.2.x   | ✅        |
| 1.1.x   | ❌        |
| 1.0.x   | ❌        |

Only the latest minor release receives security fixes.

## Reporting a Vulnerability

**Please do not open a public GitHub issue for security vulnerabilities.**

Email **security@devopiax.com** with:

- A description of the vulnerability and its impact.
- Steps to reproduce, or a proof of concept.
- The plugin, WordPress, WooCommerce and PHP versions involved.

You can expect an acknowledgement within 72 hours and a status update within 7 days. Once a fix is released we will credit you in the changelog, unless you prefer to remain anonymous.

Please give us a reasonable window to ship a patch before disclosing publicly.

## Security Model

Things worth knowing when auditing this plugin:

- **Admin actions** require both a valid nonce and the `manage_woocommerce` capability. Neither alone is treated as sufficient.
- **The REST endpoint** is disabled entirely when no secret token is configured. Tokens are compared with `hash_equals()` to avoid timing leaks. Header and query-parameter token input is length-clamped before comparison.
- **REST rate limiting.** After 10 failed authentication attempts, further invalid requests from the same connection address get `429 Too Many Requests` for 5 minutes. Forwarding headers such as `X-Forwarded-For` are ignored here, because the caller can forge them. A valid token is always accepted, so failures by others behind the same proxy cannot block it.
- **REST `url` and `force` are admin-only.** A bare token can trigger the configured feed, but cannot redirect the fetch to an arbitrary URL (SSRF) or bypass the concurrency lock to stack up concurrent full-catalogue syncs. Both require a logged-in `manage_woocommerce` session, not just the token.
- **Failed REST attempts are logged with a hashed fingerprint, not the raw IP.** The IP is passed through `hash_hmac()` with the site's own salt (`wp_salt( 'nonce' )`) and truncated. It cannot be reversed and cannot be matched against a fingerprint from any other site. See [PRIVACY.md](PRIVACY.md).
- **Downloaded CSV size is capped** at 100 MB by default (`devopiax_sync_max_download_bytes` filter), enforced by the HTTP transport while streaming — not after the fact — so a misconfigured or hostile feed URL cannot exhaust memory or fill the disk.
- **The log file** lives in `wp-content/uploads/devopiax-sync/` behind an `.htaccess` deny rule and an `index.html` stub, and its name contains a key derived from the site's own salt, so it cannot be guessed. On nginx, also add an equivalent `location` deny rule — the `.htaccess` file has no effect there.
- **Direct database writes** are limited to the timestamp bump (`$wpdb->update()` with explicit format specifiers and an integer-cast product ID) and the run lock, a single options row.
- **Query values in the feed URL** often hold an access key, so they are hidden in the log and in the last-run statistics.
- **CSV content is untrusted input.** Descriptions pass through `wp_kses_post()`, names through `wp_strip_all_tags()`, prices through `wc_format_decimal()`, and stock quantities through `wc_stock_amount()`. Product IDs are validated against the post type before anything is written, so a hostile feed cannot overwrite arbitrary posts.
- **A remote CSV URL is a server-side request.** Anyone who can change that setting already has `manage_woocommerce`, but be aware the fetch runs from your server with SSL verification on by default.
