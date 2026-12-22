<?php
/**
 * WP-CLI integration.
 *
 * @package Devopiax_Sync
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

/**
 * Synchronise WooCommerce products from a remote CSV.
 *
 * ## EXAMPLES
 *
 *     wp devopiax-sync run
 *     wp devopiax-sync run --feed=https://example.com/feed.csv --force
 *     wp devopiax-sync status
 */
class Devopiax_Sync_CLI {

	/**
	 * Run a synchronisation.
	 *
	 * ## OPTIONS
	 *
	 * [--feed=<csv_url>]
	 * : Override the configured CSV URL for this run only.
	 *
	 * [--force]
	 * : Ignore the running lock and take it over. Use when a previous run died.
	 *
	 * [--dry-run]
	 * : Download, parse and match without writing anything.
	 *
	 * ## EXAMPLES
	 *
	 *     wp devopiax-sync run
	 *     wp devopiax-sync run --feed=https://cdn.example.com/stock.csv
	 *     wp devopiax-sync run --quiet
	 *     wp devopiax-sync run --force --dry-run
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 *
	 * @return void
	 */
	public function run( $args, $assoc_args ) {
		$url     = (string) WP_CLI\Utils\get_flag_value( $assoc_args, 'feed', '' );
		$force   = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'force', false );
		$dry_run = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false );
		$quiet   = (bool) WP_CLI::get_config( 'quiet' ); // A global WP-CLI flag, so never in $assoc_args.

		// WP-CLI keeps --url for itself (the site address), so the --url documented
		// before 1.2.0 never arrived here. Honour it when it clearly names a feed.
		$global_url = (string) WP_CLI::get_config( 'url' );

		if ( '' === $url && preg_match( '/\.csv(\?|$)/i', $global_url ) ) {
			$url = $global_url;
			WP_CLI::warning( 'WP-CLI reserves --url for the site address. Use --feed=<csv_url> instead.' );
		}

		$engine = Devopiax_Sync_Engine::instance();

		WP_CLI::log( '' );
		WP_CLI::log( WP_CLI::colorize( '%B Devopiax Update Sheet for WooCommerce %n v' . DEVOPIAX_SYNC_VERSION ) );
		WP_CLI::log( str_repeat( '-', 56 ) );
		WP_CLI::log( 'Source : ' . ( '' !== $url ? $url : Devopiax_Sync_Settings::get( 'csv_url' ) ) );
		WP_CLI::log( 'Mode   : ' . ( $dry_run ? 'dry-run (no writes)' : 'live' ) . ( $force ? ', forced' : '' ) );
		WP_CLI::log( str_repeat( '-', 56 ) );

		$progress = null;

		if ( ! $quiet ) {
			$engine->set_progress_callback(
				function ( $processed, $total, $result ) use ( &$progress ) {
					if ( null === $progress ) {
						$progress = WP_CLI\Utils\make_progress_bar( 'Processing rows', max( 1, (int) $total ) );
					}

					$progress->tick();

					if ( 'failed' === $result['status'] ) {
						WP_CLI::warning( sprintf( 'Row %1$d failed (#%2$d): %3$s', $processed, $result['product_id'], $result['reason'] ) );
					}
				}
			);
		}

		$result = $engine->run(
			array(
				'url'     => $url,
				'force'   => $force,
				'dry_run' => $dry_run,
				'source'  => 'cli',
			)
		);

		if ( $progress ) {
			$progress->finish();
		}

		$engine->set_progress_callback( null );

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}

		if ( ! $quiet ) {
			WP_CLI::line( '' );
			WP_CLI\Utils\format_items(
				'table',
				array(
					array(
						'rows'     => $result['rows'],
						'updated'  => $result['updated'],
						'skipped'  => $result['skipped'],
						'failed'   => $result['failed'],
						'duration' => $result['duration'] . 's',
					),
				),
				array( 'rows', 'updated', 'skipped', 'failed', 'duration' )
			);
		}

		if ( $result['failed'] > 0 ) {
			WP_CLI::warning( sprintf( '%d row(s) failed. See the log for details.', $result['failed'] ) );
		}

		WP_CLI::success(
			sprintf(
				'Sync complete: %1$d updated, %2$d skipped in %3$ss.%4$s',
				$result['updated'],
				$result['skipped'],
				$result['duration'],
				$dry_run ? ' (dry-run — nothing was written)' : ''
			)
		);
	}

	/**
	 * Show the current configuration and last run statistics.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 *
	 * @return void
	 */
	public function status( $args, $assoc_args ) {
		$format = (string) WP_CLI\Utils\get_flag_value( $assoc_args, 'format', 'table' );
		$last   = Devopiax_Sync_Settings::get_last_run();
		$next   = Devopiax_Sync_Cron::next_run();
		$engine = Devopiax_Sync_Engine::instance();

		$rows = array(
			array(
				'key'   => 'CSV URL',
				'value' => Devopiax_Sync_Settings::get( 'csv_url' ) ? Devopiax_Sync_Settings::get( 'csv_url' ) : '(not set)',
			),
			array(
				'key'   => 'Cron interval',
				'value' => Devopiax_Sync_Settings::get( 'interval_minutes' ) ? Devopiax_Sync_Settings::get( 'interval_minutes' ) . ' min' : 'disabled',
			),
			array(
				'key'   => 'Next run',
				'value' => $next ? gmdate( 'c', $next ) : '—',
			),
			array(
				'key'   => 'Lock',
				'value' => $engine->is_locked() ? 'held since ' . gmdate( 'c', $engine->lock_started_at() ) : 'free',
			),
			array(
				'key'   => 'REST endpoint',
				'value' => Devopiax_Sync_REST::trigger_url(),
			),
			array(
				'key'   => 'Last run',
				'value' => $last['timestamp'] ? gmdate( 'c', $last['timestamp'] ) : 'never',
			),
			array(
				'key'   => 'Last result',
				'value' => $last['timestamp']
					? sprintf( '%d updated / %d skipped / %d failed in %ss', $last['updated'], $last['skipped'], $last['failed'], $last['duration'] )
					: '—',
			),
			array(
				'key'   => 'Log file',
				'value' => Devopiax_Sync_Logger::instance()->get_path() . ' (' . size_format( Devopiax_Sync_Logger::instance()->size() ) . ')',
			),
		);

		WP_CLI\Utils\format_items( $format, $rows, array( 'key', 'value' ) );
	}

	/**
	 * Release a stuck synchronisation lock.
	 *
	 * ## EXAMPLES
	 *
	 *     wp devopiax-sync unlock
	 *
	 * @return void
	 */
	public function unlock() {
		Devopiax_Sync_Engine::instance()->release_lock();
		WP_CLI::success( 'Lock released.' );
	}

	/**
	 * Truncate the plugin log file.
	 *
	 * ## EXAMPLES
	 *
	 *     wp devopiax-sync clear-log
	 *
	 * @subcommand clear-log
	 *
	 * @return void
	 */
	public function clear_log() {
		if ( Devopiax_Sync_Logger::instance()->clear() ) {
			WP_CLI::success( 'Log cleared.' );

			return;
		}

		WP_CLI::error( 'Could not clear the log file. Check filesystem permissions.' );
	}

	/**
	 * Print the last portion of the log file.
	 *
	 * ## OPTIONS
	 *
	 * [--bytes=<bytes>]
	 * : How many trailing bytes to read.
	 * ---
	 * default: 20480
	 * ---
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 *
	 * @return void
	 */
	public function log( $args, $assoc_args ) {
		$bytes    = absint( WP_CLI\Utils\get_flag_value( $assoc_args, 'bytes', 20480 ) );
		$contents = Devopiax_Sync_Logger::instance()->tail( $bytes );

		if ( '' === trim( $contents ) ) {
			WP_CLI::line( 'Log is empty.' );

			return;
		}

		WP_CLI::line( $contents );
	}

	/**
	 * Regenerate the REST API secret token.
	 *
	 * ## EXAMPLES
	 *
	 *     wp devopiax-sync regenerate-token
	 *
	 * @subcommand regenerate-token
	 *
	 * @return void
	 */
	public function regenerate_token() {
		$token = Devopiax_Sync_Settings::generate_token();

		Devopiax_Sync_Settings::save( array( 'rest_token' => $token ) );

		WP_CLI::success( 'New token: ' . $token );
	}
}

WP_CLI::add_command( 'devopiax-sync', 'Devopiax_Sync_CLI' );
