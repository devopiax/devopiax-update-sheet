#!/usr/bin/env bash
#
# Create a throwaway WordPress + WooCommerce site for the test suite.
#
# Usage: tests/bin/install-site.sh [wordpress-version] [woocommerce-version]
#
# Everything is downloaded from GitHub. The database named in DB_NAME is
# DROPPED and created again, so never point this at a database you need.

set -euo pipefail

WP_VERSION="${1:-7.2}"
WC_VERSION="${2:-11.4.1}"
WP_CLI_VERSION="2.12.0"

SITE_DIR="${DEVOPIAX_TEST_SITE:-/tmp/devopiax-sync-test-site}"
CACHE_DIR="${DEVOPIAX_TEST_CACHE:-/tmp/devopiax-sync-test-cache}"
SITE_URL="${DEVOPIAX_TEST_URL:-http://localhost:8080}"

DB_NAME="${DB_NAME:-devopiax_sync_tests}"
DB_USER="${DB_USER:-root}"
DB_PASS="${DB_PASS:-}"
DB_HOST="${DB_HOST:-127.0.0.1}"

PLUGIN_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"

# Only ever replace a directory this script created itself.
if [ -e "$SITE_DIR" ] && [ ! -f "$SITE_DIR/.devopiax-sync-test-site" ]; then
	echo "$SITE_DIR exists and is not a test site; refusing to replace it." >&2
	exit 1
fi

case "$DB_NAME" in
	*test*) ;;
	*)
		echo "DB_NAME must contain \"test\", because the database is dropped." >&2
		exit 1
		;;
esac

download() {
	if [ ! -s "$CACHE_DIR/$1" ]; then
		echo "Downloading $1"
		curl -fsSL --retry 3 -o "$CACHE_DIR/$1.part" "$2"
		mv "$CACHE_DIR/$1.part" "$CACHE_DIR/$1"
	fi
}

mkdir -p "$CACHE_DIR"
download "wordpress-$WP_VERSION.zip" "https://github.com/WordPress/WordPress/archive/refs/tags/$WP_VERSION.zip"
download "woocommerce-$WC_VERSION.zip" "https://github.com/woocommerce/woocommerce/releases/download/$WC_VERSION/woocommerce.zip"
download "wp-cli-$WP_CLI_VERSION.phar" "https://github.com/wp-cli/wp-cli/releases/download/v$WP_CLI_VERSION/wp-cli-$WP_CLI_VERSION.phar"

rm -rf "$SITE_DIR"
mkdir -p "$SITE_DIR"
touch "$SITE_DIR/.devopiax-sync-test-site"

UNPACK_DIR="$(mktemp -d)"
trap 'rm -rf "$UNPACK_DIR"' EXIT
unzip -q "$CACHE_DIR/wordpress-$WP_VERSION.zip" -d "$UNPACK_DIR"
cp -R "$UNPACK_DIR"/WordPress-*/. "$SITE_DIR/"
unzip -q "$CACHE_DIR/woocommerce-$WC_VERSION.zip" -d "$SITE_DIR/wp-content/plugins"
ln -s "$PLUGIN_DIR" "$SITE_DIR/wp-content/plugins/devopiax-update-sheet"

wp() {
	# WP-CLI and older WordPress versions print deprecation notices on newer PHP.
	php -d memory_limit=512M -d error_reporting=8191 -d display_errors=stderr \
		"$CACHE_DIR/wp-cli-$WP_CLI_VERSION.phar" --allow-root --path="$SITE_DIR" "$@"
}

php -r '
	mysqli_report( MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT );
	list( , $host, $user, $pass, $name ) = $argv;
	$db = new mysqli( $host, $user, $pass );
	$db->query( "DROP DATABASE IF EXISTS `$name`" );
	$db->query( "CREATE DATABASE `$name` DEFAULT CHARACTER SET utf8mb4" );
' "$DB_HOST" "$DB_USER" "$DB_PASS" "$DB_NAME"

wp config create --skip-check --dbname="$DB_NAME" --dbuser="$DB_USER" --dbpass="$DB_PASS" --dbhost="$DB_HOST" --extra-php <<'PHP'
define( 'DEVOPIAX_SYNC_TEST_SITE', true );
define( 'DISABLE_WP_CRON', true );
define( 'AUTOMATIC_UPDATER_DISABLED', true );
define( 'WP_DEBUG', true );
define( 'WP_DEBUG_DISPLAY', false );
define( 'WP_DEBUG_LOG', true );
PHP

wp core install --url="$SITE_URL" --title="Sync tests" --admin_user=admin \
	--admin_password="$(php -r 'echo bin2hex( random_bytes( 16 ) );')" --admin_email=admin@example.org --skip-email
wp plugin activate woocommerce
wp plugin activate devopiax-update-sheet

echo "Ready: WordPress $WP_VERSION + WooCommerce $WC_VERSION in $SITE_DIR"
