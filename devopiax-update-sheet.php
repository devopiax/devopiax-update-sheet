<?php
/**
 * Plugin Name:       Devopiax Update Sheet for WooCommerce
 * Plugin URI:        https://github.com/devopiax/devopiax-update-sheet
 * Description:       Enterprise-grade WooCommerce CSV product inventory synchronizer. Strictly updates existing products by ID/SKU, bumps timestamps, provides WP-CLI integration, REST API webhook triggers, and developer hooks.
 * Version:           1.2.1
 * Author:            Devopiax
 * Author URI:        https://devopiax.com
 * Text Domain:       devopiax-update-sheet
 * Domain Path:       /languages
 * License:           GPL-2.0+
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Requires at least: 7.1
 * Requires PHP:      8.3
 * Requires Plugins:  woocommerce
 * WC requires at least: 11.3
 * WC tested up to:   11.4
 *
 * @package Devopiax_Sync
 *
 * Devopiax Update Sheet for WooCommerce
 * Copyright (C) 2026 Mehrad Khammar (Devopiax)
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 */

defined( 'ABSPATH' ) || exit;

/*
|--------------------------------------------------------------------------
| Constants
|--------------------------------------------------------------------------
| Everything downstream resolves paths/URLs from these, so the plugin can be
| relocated (mu-plugins, symlinked repo checkout, etc.) without edits.
*/

define( 'DEVOPIAX_SYNC_VERSION', '1.2.1' );
define( 'DEVOPIAX_SYNC_FILE', __FILE__ );
define( 'DEVOPIAX_SYNC_BASENAME', plugin_basename( __FILE__ ) );
define( 'DEVOPIAX_SYNC_PATH', plugin_dir_path( __FILE__ ) );
define( 'DEVOPIAX_SYNC_URL', plugin_dir_url( __FILE__ ) );
define( 'DEVOPIAX_SYNC_SLUG', 'devopiax-update-sheet' );

/** Public project endpoints surfaced in the admin UI. */
define( 'DEVOPIAX_SYNC_GITHUB_URL', 'https://github.com/devopiax/devopiax-update-sheet' );
define( 'DEVOPIAX_SYNC_ISSUES_URL', 'https://github.com/devopiax/devopiax-update-sheet/issues' );
define( 'DEVOPIAX_SYNC_DOCS_URL', 'https://github.com/devopiax/devopiax-update-sheet#readme' );

/*
 * Funding links.
 *
 * Leave any of these as an empty string and the corresponding button, badge or
 * plugin row link disappears entirely — nothing renders a dead link. Fill one
 * in once the matching account actually exists and it appears automatically.
 *
 * Example: define( 'DEVOPIAX_SYNC_SPONSOR_URL', 'https://github.com/sponsors/devopiax' );
 */
define( 'DEVOPIAX_SYNC_SPONSOR_URL', '' );
define( 'DEVOPIAX_SYNC_COFFEE_URL', 'https://buymeacoffee.com/devopiax' );
define( 'DEVOPIAX_SYNC_DONATE_URL', '' );
define( 'DEVOPIAX_SYNC_SITE_URL', 'https://devopiax.com' );

/**
 * Whether any funding channel has been configured.
 *
 * @return bool
 */
function devopiax_sync_has_funding() {
	return '' !== DEVOPIAX_SYNC_SPONSOR_URL
		|| '' !== DEVOPIAX_SYNC_COFFEE_URL
		|| '' !== DEVOPIAX_SYNC_DONATE_URL;
}

/** Option holding the run lock, and seconds without a sign of life before it expires. */
define( 'DEVOPIAX_SYNC_LOCK_KEY', 'devopiax_sync_running' );
define( 'DEVOPIAX_SYNC_LOCK_TTL', 15 * MINUTE_IN_SECONDS );

/*
|--------------------------------------------------------------------------
| Class map / loader
|--------------------------------------------------------------------------
| A tiny explicit map is preferred over a magic autoloader: it is greppable,
| has zero runtime cost, and makes the module boundaries obvious.
*/

/**
 * Load the plugin's class files.
 *
 * @return void
 */
function devopiax_sync_load_files() {
	$files = array(
		'includes/class-devopiax-sync-logger.php',
		'includes/class-devopiax-sync-settings.php',
		'includes/class-devopiax-sync-engine.php',
		'includes/class-devopiax-sync-cron.php',
		'includes/class-devopiax-sync-rest.php',
		'includes/class-devopiax-sync.php',
	);

	// The admin screens are by far the largest files; visitors never need them.
	if ( is_admin() ) {
		$files[] = 'includes/class-devopiax-sync-admin.php';
		$files[] = 'includes/class-devopiax-sync-dashboard-widget.php';
	}

	foreach ( $files as $file ) {
		require_once DEVOPIAX_SYNC_PATH . $file;
	}

	// WP-CLI command is only ever needed in a CLI context.
	if ( defined( 'WP_CLI' ) && WP_CLI ) {
		require_once DEVOPIAX_SYNC_PATH . 'includes/class-devopiax-sync-cli.php';
	}
}

/*
|--------------------------------------------------------------------------
| Bootstrap
|--------------------------------------------------------------------------
*/

/**
 * Boot the plugin once all other plugins (i.e. WooCommerce) are loaded.
 *
 * @return void
 */
function devopiax_sync_bootstrap() {
	if ( ! devopiax_sync_woocommerce_active() ) {
		add_action( 'admin_notices', 'devopiax_sync_missing_wc_notice' );
		return;
	}

	devopiax_sync_load_files();

	// Singleton entry point — see includes/class-devopiax-sync.php.
	Devopiax_Sync::instance();
}
add_action( 'plugins_loaded', 'devopiax_sync_bootstrap', 20 );

/**
 * Determine whether WooCommerce is available.
 *
 * Checks the class first (covers must-use / composer loaded installs) and
 * falls back to the active plugin list.
 *
 * @return bool
 */
function devopiax_sync_woocommerce_active() {
	if ( class_exists( 'WooCommerce' ) ) {
		return true;
	}

	$active = (array) get_option( 'active_plugins', array() );

	if ( is_multisite() ) {
		$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
	}

	return in_array( 'woocommerce/woocommerce.php', $active, true );
}

/**
 * Render an admin notice when WooCommerce is not present.
 *
 * @return void
 */
function devopiax_sync_missing_wc_notice() {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}

	printf(
		'<div class="notice notice-error"><p><strong>%1$s</strong> %2$s</p></div>',
		esc_html__( 'Devopiax Update Sheet for WooCommerce:', 'devopiax-update-sheet' ),
		esc_html__( 'WooCommerce is required but not active. The plugin has been loaded in a dormant state.', 'devopiax-update-sheet' )
	);
}

/*
|--------------------------------------------------------------------------
| HPOS / Custom Order Tables compatibility
|--------------------------------------------------------------------------
| The plugin never touches order tables directly, so it is fully compatible.
*/

add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', DEVOPIAX_SYNC_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', DEVOPIAX_SYNC_FILE, true );
		}
	}
);

/*
|--------------------------------------------------------------------------
| Activation / Deactivation
|--------------------------------------------------------------------------
*/

/**
 * Activation routine: seed defaults, prepare the log directory, schedule cron.
 *
 * @return void
 */
function devopiax_sync_activate() {
	devopiax_sync_load_files();

	Devopiax_Sync_Settings::install_defaults();
	Devopiax_Sync_Logger::instance()->prepare_directory();
	Devopiax_Sync_Cron::reschedule();

	Devopiax_Sync_Logger::instance()->info( 'Plugin activated (v' . DEVOPIAX_SYNC_VERSION . ').' );
}
register_activation_hook( __FILE__, 'devopiax_sync_activate' );

/**
 * Deactivation routine: clear schedules and release any dangling lock.
 *
 * Settings and logs are intentionally preserved — see uninstall.php for the
 * destructive path.
 *
 * @return void
 */
function devopiax_sync_deactivate() {
	devopiax_sync_load_files();

	Devopiax_Sync_Cron::clear_schedules();
	Devopiax_Sync_Engine::instance()->release_lock();

	Devopiax_Sync_Logger::instance()->info( 'Plugin deactivated. Cron schedules cleared.' );
}
register_deactivation_hook( __FILE__, 'devopiax_sync_deactivate' );
