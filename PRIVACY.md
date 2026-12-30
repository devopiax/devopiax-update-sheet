# Privacy & External Services

*Last updated: 30 December 2026. This document describes version 1.2.1.*

This plugin is designed to hold as little personal data as possible. This page states plainly what it does, so that site owners can complete their own privacy documentation without reading the source.

---

## External services

**Devopiax Update Sheet contacts exactly one external service: the CSV feed URL that you configure.** There are no other outbound connections — no analytics, no telemetry, no licence server, no update server, no error reporting, no fonts or scripts loaded from a CDN. The plugin's authors receive nothing.

| Detail | Value |
|---|---|
| Which service | The URL you enter in **Settings → Source → CSV URL**, or one passed to `--feed` / the REST `url` parameter |
| Who operates it | You, or whoever supplies your feed. It is not operated by Devopiax. |
| When the request happens | On a scheduled cron run, a manual admin run, a WP-CLI run, or a REST webhook trigger |
| What is sent | A `GET` request containing only a `User-Agent` header of the form `DevopiaxSync/1.2.1; https://your-site.com/`, and an `Accept` header. **No product data, customer data, or site data is transmitted.** |
| What is received | The CSV body, written to a temporary file, parsed, and deleted at the end of the run |

Because the site URL appears in the `User-Agent`, the operator of the feed can see which sites are pulling it. If that matters to you, override it with the `devopiax_sync_request_args` filter.

The requests are made server-to-server by your web server. Your visitors' browsers never contact the feed, and nothing is loaded from a third party on the front end.

---

## Data the plugin stores

### In the database

| Where | What |
|---|---|
| Option `devopiax_sync_settings` | Your configuration: feed URL, column mapping, interval, REST token, behaviour toggles |
| Option `devopiax_sync_last_run` | Counts and timings for the last run (rows, updated, skipped, failed, duration, trigger source) |
| Option `devopiax_sync_running` | Two timestamps and a random ID used as a run lock. Present only during a run; expires 15 minutes after a killed one |
| Transients `devopiax_sync_auth_fail_*` | A counter of failed webhook logins, under a salted hash of the caller's address, expiring after 5 minutes |

None of this contains personal data.

### In the log file

The log lives in `wp-content/uploads/devopiax-sync/`, in a file whose name contains a key unique to your site, and records run summaries, updated product IDs and SKUs, and errors. It truncates itself at 5 MB.

**One entry deserves specific mention.** When the REST webhook is called, the plugin records that a request arrived and whether authentication succeeded. Because an IP address is personal data under the GDPR, **the raw IP is never written.** It is passed through `hash_hmac()` with your site's own salt and truncated, producing an entry like:

```
[2026-08-14T09:12:44+00:00] [ERROR] REST authentication failed from client:3f8a1c92be04.
```

This lets you tell repeated attempts from the same source apart while storing nothing that identifies a person. The hash cannot be reversed, and because it is salted with your site's keys it cannot be matched against a hash from any other site.

If you operate somewhere that permits it and you need raw IPs for abuse investigation, opt in explicitly:

```php
add_filter( 'devopiax_sync_client_fingerprint', function ( $fingerprint, $ip ) {
	return $ip; // You are now storing personal data — disclose it in your privacy policy.
}, 10, 2 );
```

---

## Data the plugin does not touch

- No customer, order, or user data is read, written, or transmitted.
- No cookies are set, and no browser storage is used.
- Nothing is loaded or executed on the front end of your site. The plugin is admin, cron and CLI only.
- No data is shared with Devopiax or any third party.

---

## Personal data requests

The plugin does not store personal data about your customers, so it does not register exporters or erasers with WordPress's privacy tools. It has nothing to contribute to a data export or erasure request.

---

## Removing the data

Deactivating the plugin clears its scheduled events but leaves settings and logs intact, so you don't lose your configuration.

To remove everything, tick **Settings → Uninstall → Delete all settings and logs when the plugin is deleted** *before* deleting the plugin. On deletion, the options, scheduled events, and the entire log directory are removed. On multisite, this applies to every site in the network where the box is ticked.

Deleting the plugin without ticking that box leaves the data in place, by design — silent data deletion is not a courtesy.

---

## A note for site owners in the EU/UK

The plugin itself neither requires nor generates a lawful basis question, since it processes no personal data. Two things are still worth doing:

1. **Check where your feed comes from.** If it is hosted outside your jurisdiction, that is a transfer *you* are making, not one the plugin makes on your behalf.
2. **Secure the log directory on nginx.** The plugin writes an `.htaccess` deny rule, which nginx ignores. Add an equivalent `location` block — see [SECURITY.md](SECURITY.md).

This document is a factual description of the software, not legal advice. Your own privacy policy remains your responsibility.
