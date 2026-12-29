#!/usr/bin/env bash
#
# Check that every place that states the plugin version agrees, then print it.
#
# Usage: .github/scripts/check-version.sh [expected-version]

set -euo pipefail

cd "$(dirname "$0")/../.."

header=$(sed -nE 's/^ \* Version:[[:space:]]*([^[:space:]]+).*/\1/p' devopiax-update-sheet.php)
constant=$(sed -nE "s/^define\( 'DEVOPIAX_SYNC_VERSION', '([^']+)' \);.*/\1/p" devopiax-update-sheet.php)
stable=$(sed -nE 's/^Stable tag:[[:space:]]*([^[:space:]]+).*/\1/p' readme.txt)
expected=${1:-$header}
failed=0

fail() {
	echo "::error::$1" >&2
	failed=1
}

# WordPress.org only accepts numbers and periods in a release tag.
[[ $expected =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || fail "'$expected' is not a version like 1.2.3."
[[ $header == "$expected" ]] || fail "The plugin header says '$header', expected '$expected'."
[[ $constant == "$expected" ]] || fail "DEVOPIAX_SYNC_VERSION says '$constant', expected '$expected'."
[[ $stable == "$expected" ]] || fail "Stable tag in readme.txt says '$stable', expected '$expected'."
grep -qF "= $expected =" readme.txt || fail "readme.txt has no changelog entry for $expected."
grep -qF "## [$expected]" CHANGELOG.md || fail "CHANGELOG.md has no entry for $expected."

[[ $failed -eq 0 ]] || exit 1
echo "$expected"
