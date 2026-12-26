<?php
/**
 * Test bootstrap: loads the throwaway site and serves it, and the feeds, over HTTP.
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
$devopiax_sync_url = $devopiax_sync_url ? $devopiax_sync_url : 'http://localhost:8888';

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

/**
 * Serve a directory over HTTP until the tests end.
 *
 * @param string $url       Address, including the port.
 * @param string $directory Directory to serve.
 *
 * @return void
 */
function devopiax_sync_serve( $url, $directory ) {
	$log    = tempnam( sys_get_temp_dir(), 'devopiax-sync-server-' );
	$server = proc_open(
		array( PHP_BINARY, '-d', 'memory_limit=512M', '-S', preg_replace( '#^https?://#', '', $url ), '-t', $directory ),
		array(
			0 => array( 'file', '/dev/null', 'r' ),
			1 => array( 'file', $log, 'a' ),
			2 => array( 'file', $log, 'a' ),
		),
		$pipes
	);

	register_shutdown_function(
		static function () use ( $server, $log ) {
			proc_terminate( $server );
			unlink( $log );
		}
	);

	$answered = false;

	for ( $try = 0; $try < 50 && ! $answered; $try++ ) {
		usleep( 100000 );
		$answered = 200 === wp_remote_retrieve_response_code( wp_remote_get( $url . '/ready.txt' ) );
	}

	// A server that died, for example because the port is taken, must not go unnoticed.
	if ( ! $answered || ! proc_get_status( $server )['running'] ) {
		fwrite( STDERR, "The test web server on $url did not start:\n" . file_get_contents( $log ) );
		exit( 1 );
	}
}

/*
 * The feeds get a server of their own, because PHP's web server handles one
 * request at a time and a webhook or cron request downloads the feed while it is
 * being handled. PHP_CLI_SERVER_WORKERS is no alternative: requests sometimes
 * hang with it on PHP 7.4. WordPress only accepts feeds on port 80, 443 or 8080.
 */
define( 'DEVOPIAX_SYNC_TEST_FEED_URL', 'http://localhost:8080' );
define( 'DEVOPIAX_SYNC_TEST_FEED_DIR', $devopiax_sync_site . '/test-feeds' );

wp_mkdir_p( DEVOPIAX_SYNC_TEST_FEED_DIR );
file_put_contents( DEVOPIAX_SYNC_TEST_FEED_DIR . '/ready.txt', 'ready' );
file_put_contents( $devopiax_sync_site . '/ready.txt', 'ready' );

devopiax_sync_serve( $devopiax_sync_url, $devopiax_sync_site );
devopiax_sync_serve( DEVOPIAX_SYNC_TEST_FEED_URL, DEVOPIAX_SYNC_TEST_FEED_DIR );

require_once __DIR__ . '/class-devopiax-sync-test-case.php';
