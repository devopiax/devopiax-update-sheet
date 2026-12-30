<?php
/**
 * Uninstall routine.
 *
 * Destructive cleanup only runs when the site owner explicitly opted in via
 * Settings → Uninstall. Silent data deletion is not a courtesy. On multisite,
 * each site makes that choice for itself.
 *
 * @package Devopiax_Sync
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Delete the current site's data, if its owner asked for that.
 *
 * @return void
 */
function devopiax_sync_uninstall_site() {
	$settings = get_option( 'devopiax_sync_settings', array() );

	if ( ! is_array( $settings ) || ! isset( $settings['delete_data_on_uninstall'] ) || 'yes' !== $settings['delete_data_on_uninstall'] ) {
		return;
	}

	// Options and transients.
	delete_option( 'devopiax_sync_settings' );
	delete_option( 'devopiax_sync_last_run' );
	delete_option( 'devopiax_sync_running' ); // Run lock.
	delete_transient( 'devopiax_sync_running' ); // Run lock before 1.2.0.

	// Scheduled events.
	wp_clear_scheduled_hook( 'devopiax_sync_scheduled_event' );

	// Log directory.
	$uploads = wp_upload_dir( null, false );

	if ( empty( $uploads['basedir'] ) ) {
		return;
	}

	$dir = trailingslashit( $uploads['basedir'] ) . 'devopiax-sync';

	if ( ! is_dir( $dir ) ) {
		return;
	}

	// The log name contains a site-specific key since 1.2.1.
	$files   = (array) glob( $dir . '/devopiax-sync*.log' );
	$files[] = $dir . '/.htaccess';
	$files[] = $dir . '/index.html';

	foreach ( array_filter( $files ) as $file ) {
		if ( file_exists( $file ) ) {
			wp_delete_file( $file );
		}
	}

	@rmdir( $dir ); // phpcs:ignore
}

if ( is_multisite() ) {
	$devopiax_sync_sites = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);

	foreach ( $devopiax_sync_sites as $devopiax_sync_site_id ) {
		switch_to_blog( $devopiax_sync_site_id );
		devopiax_sync_uninstall_site();
		restore_current_blog();
	}
} else {
	devopiax_sync_uninstall_site();
}
