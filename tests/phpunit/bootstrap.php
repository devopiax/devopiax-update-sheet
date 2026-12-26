<?php
/**
 * Test bootstrap: loads the throwaway site and serves it over HTTP.
 *
 * WordPress is loaded the way a visitor's request loads it, without the admin
 * files. The suite therefore sees the same missing functions as WP-Cron and the
 * webhook do.
 *
 * @package Devopiax_Sync
 */

// PHPUnit includes this file inside a function; WordPress expects the global scope.
global $wpdb, $table_prefix, $wp, $wp_query, $wp_the_query, $wp_rewrite, $wp_version, $wp_filter, $wp_object_cache, $shortcode_tags, $wp_plugin_paths;

$devopiax_sync_site = getenv( 'DEVOPIAX_TEST_SITE' );
$devopiax_sync_site = $devopiax_sync_site ? $devopiax_sync_site : '/tmp/devopiax-sync-test-site';

if ( ! file_exists( $devopiax_sync_site . '/.devopiax-sync-test-site' ) ) {
	fwrite( STDERR, "No test site found. Run tests/bin/install-site.sh first.\n" );
	exit( 1 );
}

$devopiax_sync_url = getenv( 'DEVOPIAX_TEST_URL' );
$devopiax_sync_url = $devopiax_sync_url ? $devopiax_sync_url : 'http://localhost:8080';

$_SERVER['HTTP_HOST']       = preg_replace( '#^https?://#', '', $devopiax_sync_url );
$_SERVER['REQUEST_METHOD']  = 'GET';
$_SERVER['REQUEST_URI']     = '/';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
$_SERVER['REMOTE_ADDR']     = '127.0.0.1';

require $devopiax_sync_site . '/wp-load.php';

// The suite deletes every product, so it must never run against a real store.
if ( ! defined( 'DEVOPIAX_SYNC_TEST_SITE' ) || ! DEVOPIAX_SYNC_TEST_SITE ) {
	fwrite( STDERR, "The site is not marked as a test site; refusing to run.\n" );
	exit( 1 );
}

/*
 * Several workers, because a webhook or cron request downloads the feed from
 * this same server while it is still being handled.
 */
$devopiax_sync_server = proc_open(
	array( PHP_BINARY, '-d', 'memory_limit=512M', '-S', $_SERVER['HTTP_HOST'], '-t', $devopiax_sync_site ),
	array(
		0 => array( 'file', '/dev/null', 'r' ),
		1 => array( 'file', $devopiax_sync_site . '/server.log', 'w' ),
		2 => array( 'file', $devopiax_sync_site . '/server.log', 'a' ),
	),
	$devopiax_sync_pipes,
	null,
	array_merge( getenv(), array( 'PHP_CLI_SERVER_WORKERS' => '4' ) )
);

register_shutdown_function(
	static function () use ( $devopiax_sync_server ) {
		// The server's workers are its child processes, and outlive it unless stopped too.
		exec( 'pkill -P ' . (int) proc_get_status( $devopiax_sync_server )['pid'] );
		proc_terminate( $devopiax_sync_server );
	}
);

for ( $devopiax_sync_try = 0; $devopiax_sync_try < 50; $devopiax_sync_try++ ) {
	usleep( 100000 );

	if ( 200 === wp_remote_retrieve_response_code( wp_remote_get( $devopiax_sync_url . '/readme.html' ) ) ) {
		break;
	}
}

// A server that died, for example because the port is taken, must not go unnoticed.
if ( 50 === $devopiax_sync_try || ! proc_get_status( $devopiax_sync_server )['running'] ) {
	fwrite( STDERR, "The test web server did not start:\n" . file_get_contents( $devopiax_sync_site . '/server.log' ) );
	exit( 1 );
}

require_once __DIR__ . '/class-devopiax-sync-test-case.php';
