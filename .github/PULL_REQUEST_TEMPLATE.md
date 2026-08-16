## Summary

<!-- What does this change and why? Link the issue it closes: Closes #123 -->

## Type of change

- [ ] Bug fix (non-breaking)
- [ ] New feature (non-breaking)
- [ ] Breaking change
- [ ] Documentation only

## How it was tested

<!-- WordPress / WooCommerce / PHP versions, feed size, and what you observed. -->

- WordPress version:
- WooCommerce version:
- PHP version:
- Rows in the test feed:

## Checklist

- [ ] Follows the WordPress Coding Standards (`composer run phpcs` passes)
- [ ] All input sanitized and all output escaped
- [ ] Nonce and `manage_woocommerce` checks on any new write path
- [ ] New user-facing strings are translatable with the `devopiax-sync` text domain
- [ ] New hooks documented in the README with an `@since` docblock
- [ ] `CHANGELOG.md` updated under `[Unreleased]`
- [ ] Does **not** introduce product creation (see the update-only invariant in CONTRIBUTING.md)
