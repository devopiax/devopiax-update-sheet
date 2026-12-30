# Contributing to Devopiax Update Sheet for WooCommerce

Thank you for considering contributing to **Devopiax Update Sheet**! Community contributions help us keep this plugin fast, reliable, and modern.

## How to Contribute

### 1. Reporting Bugs

Before creating a bug report, please check the [Issue Tracker](https://github.com/devopiax/devopiax-update-sheet/issues) to ensure it hasn't already been reported.

When creating an issue, please include:

- WordPress and WooCommerce versions.
- PHP version and hosting environment (shared, VPS, containerised).
- Steps to reproduce the issue.
- Relevant log output from the plugin's **Log** tab (set the log level to **Debug** first).
- A redacted sample of the CSV row that triggers the problem, where relevant.

> **Never paste your REST token, CSV URL credentials, or customer data into a public issue.** Redact them first.

### 2. Suggesting Enhancements

Feature requests are welcome. Please open an issue with the `enhancement` label and describe:

- The problem your request solves.
- How you envision the feature working.
- Whether it can be achieved with an existing hook — many integrations can, and a filter is cheaper to maintain than a setting.

### 3. Submitting Pull Requests

1. Fork the repository.
2. Create a topic branch (`git checkout -b feature/amazing-feature`).
3. Follow the [WordPress Coding Standards (WPCS)](https://developer.wordpress.org/coding-standards/wordpress-coding-standards/).
4. Test your changes thoroughly against a real WooCommerce install.
5. Commit your changes (`git commit -m 'Add some amazing feature'`).
6. Push to the branch (`git push origin feature/amazing-feature`).
7. Open a Pull Request pointing to the `main` branch.

## Development Setup

```bash
git clone https://github.com/devopiax/devopiax-update-sheet.git
cd devopiax-update-sheet
composer install          # installs PHPCS + the WordPress standards
composer run lint         # PHP syntax check across all files
composer run phpcs        # coding standards
composer run phpcbf       # auto-fix what can be fixed
```

### Running the sync tests

The tests run the plugin on a real, throwaway WordPress and WooCommerce store. You need PHP 8.3+, Composer, `curl`, `unzip`, a MySQL or MariaDB server, and ports 8080 and 8888 free.

```bash
DB_USER=root DB_PASS=secret tests/bin/install-site.sh   # drops and creates the database devopiax_sync_tests
composer run test
```

The script takes other versions as arguments, for example `tests/bin/install-site.sh 7.1 11.3.2`. The suite deletes every product, so it only runs on a site this script created.

CI runs the same checks on every pull request, so running them locally first saves a round trip.

## Code Standards

- WordPress Coding Standards for PHP, CSS and JavaScript.
- Every input sanitized, every output escaped — no exceptions.
- Security first: nonce verification **and** a `manage_woocommerce` capability check on every write path.
- All user-facing strings translatable via the `devopiax-update-sheet` text domain.
- Public methods and hooks carry a docblock with `@since`.
- Prefer a new filter over a new setting when the audience is developers.

## The Update-Only Invariant

The plugin's defining constraint is that it **never creates products**. Please do not submit pull requests that add product creation, even behind an opt-in setting — it changes the plugin's safety guarantees, and there are excellent importers that already do that job. Bug reports about unmatched rows should be answered with better logging and diagnostics, not with insertion.

## Commit Messages

Use the imperative mood and reference an issue where one exists:

```
Fix stock status normalisation for backordered rows (#42)
```

## Releasing (maintainers)

One tag publishes the same version to GitHub Releases and, once it is set up, to WordPress.org.

1. Bump the version in `devopiax-update-sheet.php` (both the header and `DEVOPIAX_SYNC_VERSION`) and in `readme.txt` (`Stable tag`).
2. Add an entry for the version to `CHANGELOG.md` and to the changelog in `readme.txt`. `.github/scripts/check-version.sh` checks steps 1 and 2, and runs on every pull request.
3. Tag the release: `git tag -a v1.0.1 -m "v1.0.1" && git push origin v1.0.1`.
4. The release workflow checks the version again, builds the distributable ZIP, and publishes it. If only one of the two places fails, re-run the failed job. WordPress.org can take a few hours to show an update.

To rehearse a WordPress.org release without publishing, run the Release workflow by hand from the Actions tab.

### Setting up WordPress.org (once)

The WordPress.org step is skipped until `WPORG_SLUG` is set.

1. Submit the ZIP at <https://wordpress.org/plugins/developers/add/>. WordPress.org derives the address (slug) from the plugin name, which would give `devopiax-update-sheet-for-woocommerce`. Change it to `devopiax-update-sheet` before the review starts, so that it matches the text domain and plugin folder. It cannot be changed after approval.
2. After approval, generate an SVN password in your WordPress.org profile under **Account & Security**. It is separate from the account password.
3. In the repository's **Settings → Secrets and variables → Actions**, add the secrets `SVN_USERNAME` (the WordPress.org username, case-sensitive) and `SVN_PASSWORD`, then the variable `WPORG_SLUG` with the approved slug.

The store icon, banner and screenshots go in `.wordpress-org/`. They are uploaded with a release and are not part of the plugin ZIP.

## Code of Conduct

See [CODE_OF_CONDUCT.md](CODE_OF_CONDUCT.md). In short: technical disagreement is welcome, personal attacks are not. Maintainers may close or lock threads that stop being productive.
