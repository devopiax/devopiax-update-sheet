<?php
/**
 * Uninstall routine.
 *
 * Destructive cleanup only runs when the site owner explicitly opted in via
 * Settings → Uninstall. Silent data deletion is not a courtesy.
 *
 * @package Devopiax_Sync
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$devopiax_settings = get_option( 'devopiax_sync_settings', array() );

if ( ! is_array( $devopiax_settings ) || 'yes' !== ( isset( $devopiax_settings['delete_data_on_uninstall'] ) ? $devopiax_settings['delete_data_on_uninstall'] : 'no' ) ) {
	return;
}

// Options and transients.
delete_option( 'devopiax_sync_settings' );
delete_option( 'devopiax_sync_last_run' );
delete_transient( 'devopiax_sync_running' );

// Scheduled events.
wp_clear_scheduled_hook( 'devopiax_sync_scheduled_event' );

// Log directory.
$devopiax_uploads = wp_upload_dir( null, false );

if ( ! empty( $devopiax_uploads['basedir'] ) ) {
	$devopiax_dir = trailingslashit( $devopiax_uploads['basedir'] ) . 'devopiax-sync';

	if ( is_dir( $devopiax_dir ) ) {
		foreach ( array( 'devopiax-sync.log', '.htaccess', 'index.html' ) as $devopiax_file ) {
			$devopiax_path = trailingslashit( $devopiax_dir ) . $devopiax_file;

			if ( file_exists( $devopiax_path ) ) {
				@unlink( $devopiax_path ); // phpcs:ignore
			}
		}

		@rmdir( $devopiax_dir ); // phpcs:ignore
	}
}

// Multisite: repeat the option cleanup for every site.
if ( is_multisite() ) {
	$devopiax_sites = get_sites( array( 'fields' => 'ids', 'number' => 0 ) );

	foreach ( $devopiax_sites as $devopiax_site_id ) {
		switch_to_blog( $devopiax_site_id );

		delete_option( 'devopiax_sync_settings' );
		delete_option( 'devopiax_sync_last_run' );
		delete_transient( 'devopiax_sync_running' );
		wp_clear_scheduled_hook( 'devopiax_sync_scheduled_event' );

		restore_current_blog();
	}
}
