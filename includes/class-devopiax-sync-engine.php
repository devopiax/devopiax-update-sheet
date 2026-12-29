<?php
/**
 * Core synchronisation engine.
 *
 * Downloads a remote CSV, matches each row to an existing WooCommerce product
 * by ID or SKU, and updates it in place. It never creates products.
 *
 * @package Devopiax_Sync
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Devopiax_Sync_Engine
 */
class Devopiax_Sync_Engine {

	/**
	 * Singleton instance.
	 *
	 * @var Devopiax_Sync_Engine|null
	 */
	protected static $instance = null;

	/**
	 * Logger instance.
	 *
	 * @var Devopiax_Sync_Logger
	 */
	protected $logger;

	/**
	 * Statistics for the run in progress.
	 *
	 * @var array
	 */
	protected $stats = array();

	/**
	 * Optional progress callback, invoked once per processed row.
	 *
	 * @var callable|null
	 */
	protected $progress = null;

	/**
	 * Lock value written by this process, or '' when it holds no lock.
	 *
	 * @var string
	 */
	protected $lock_value = '';

	/**
	 * Temporary CSV file of the run in progress, or ''.
	 *
	 * @var string
	 */
	protected $temp_file = '';

	/**
	 * SKU => product ID lookups resolved ahead for the current batch.
	 *
	 * @var array
	 */
	protected $sku_ids = array();

	/**
	 * Retrieve the singleton instance.
	 *
	 * @return Devopiax_Sync_Engine
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	protected function __construct() {
		$this->logger = Devopiax_Sync_Logger::instance();
	}

	/*
	|----------------------------------------------------------------------
	| Locking
	|----------------------------------------------------------------------
	| The lock is a single row in the options table, written with queries the
	| database resolves atomically, so two simultaneous triggers can never both
	| win. A running sync renews it after every batch: a long run keeps it, and
	| the lock of a killed process expires on its own after the TTL.
	|
	| Direct queries are deliberate — the options API caches values per request
	| and would hide what other processes write.
	*/

	/**
	 * Read the raw lock row.
	 *
	 * @return string|null Null when there is no lock.
	 */
	protected function read_lock() {
		global $wpdb;

		return $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", DEVOPIAX_SYNC_LOCK_KEY )
		);
	}

	/**
	 * Split a raw lock value into its parts.
	 *
	 * @param string|null $value Raw value: "started|renewed|owner".
	 *
	 * @return int[]|null Start and renewal timestamps, or null when absent or expired.
	 */
	protected function parse_lock( $value ) {
		$parts = array_map( 'intval', explode( '|', (string) $value ) );

		if ( count( $parts ) < 2 || $parts[1] + DEVOPIAX_SYNC_LOCK_TTL < time() ) {
			return null;
		}

		return array( $parts[0], $parts[1] );
	}

	/**
	 * Whether a sync is currently locked.
	 *
	 * @return bool
	 */
	public function is_locked() {
		return null !== $this->parse_lock( $this->read_lock() );
	}

	/**
	 * Timestamp at which the current lock was acquired.
	 *
	 * @return int Unix timestamp, or 0 when unlocked.
	 */
	public function lock_started_at() {
		$lock = $this->parse_lock( $this->read_lock() );

		return $lock ? $lock[0] : 0;
	}

	/**
	 * Acquire the run lock.
	 *
	 * @param bool $force Take the lock over even when another run holds it.
	 *
	 * @return bool False when another run already holds it.
	 */
	protected function acquire_lock( $force = false ) {
		global $wpdb;

		$value   = time() . '|' . time() . '|' . wp_generate_password( 20, false );
		$current = $this->read_lock();

		if ( null === $current ) {
			// INSERT IGNORE: exactly one of several simultaneous callers inserts the row.
			$rows = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
					DEVOPIAX_SYNC_LOCK_KEY,
					$value
				)
			);
		} elseif ( $force || null === $this->parse_lock( $current ) ) {
			// Replace the value only if it is still the one just read.
			$rows = $this->swap_lock( $current, $value );
		} else {
			$rows = 0;
		}

		if ( 1 !== $rows ) {
			return false;
		}

		$this->lock_value = $value;

		// Runs even after a fatal error, so a crashed run does not block the next one.
		add_action( 'shutdown', array( $this, 'handle_shutdown' ), 0 );

		return true;
	}

	/**
	 * Replace the lock value, provided it has not changed in the meantime.
	 *
	 * @param string $from Expected current value.
	 * @param string $to   New value.
	 *
	 * @return int|false Rows changed, or false on a database error.
	 */
	protected function swap_lock( $from, $to ) {
		global $wpdb;

		return $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->options,
			array( 'option_value' => $to ),
			array(
				'option_name'  => DEVOPIAX_SYNC_LOCK_KEY,
				'option_value' => $from,
			)
		);
	}

	/**
	 * Renew the lock during a long run, and stop if it is no longer ours.
	 *
	 * Losing the lock means it was released by hand or taken over with --force.
	 * Carrying on would mean two runs writing the same products.
	 *
	 * @throws RuntimeException When the lock was released or taken over.
	 *
	 * @return void
	 */
	protected function renew_lock() {
		$parts = explode( '|', $this->lock_value );

		// Every ten seconds is plenty against a TTL of minutes.
		if ( 3 !== count( $parts ) || time() - (int) $parts[1] < 10 ) {
			return;
		}

		$value = $parts[0] . '|' . time() . '|' . $parts[2];

		if ( 0 === $this->swap_lock( $this->lock_value, $value ) ) {
			throw new RuntimeException( esc_html__( 'The run was stopped because its lock was released or taken over by another run.', 'devopiax-update-sheet' ) );
		}

		$this->lock_value = $value;
	}

	/**
	 * Release the run lock, whoever holds it.
	 *
	 * @return void
	 */
	public function release_lock() {
		global $wpdb;

		$wpdb->delete( $wpdb->options, array( 'option_name' => DEVOPIAX_SYNC_LOCK_KEY ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->lock_value = '';
	}

	/**
	 * Release the lock and delete the temporary file of this process's own run.
	 *
	 * @return void
	 */
	protected function clean_up() {
		global $wpdb;

		if ( '' !== $this->temp_file && file_exists( $this->temp_file ) ) {
			@unlink( $this->temp_file ); // phpcs:ignore
		}

		if ( '' !== $this->lock_value ) {
			$wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->options,
				array(
					'option_name'  => DEVOPIAX_SYNC_LOCK_KEY,
					'option_value' => $this->lock_value,
				)
			);
		}

		$this->temp_file  = '';
		$this->lock_value = '';
		$this->sku_ids    = array();

		remove_action( 'shutdown', array( $this, 'handle_shutdown' ), 0 );
	}

	/**
	 * Clean up after a run that ended in a fatal error or an exit.
	 *
	 * @return void
	 */
	public function handle_shutdown() {
		$error = error_get_last();
		$fatal = $error && in_array( $error['type'], array( E_ERROR, E_PARSE, E_COMPILE_ERROR, E_RECOVERABLE_ERROR ), true );

		$this->logger->error( 'Run ended unexpectedly' . ( $fatal ? ': ' . $error['message'] : '.' ) );
		$this->clean_up();
	}

	/**
	 * Register a per-row progress callback.
	 *
	 * @param callable|null $callback Receives ( int $processed, int $total, array $row_result ).
	 *
	 * @return void
	 */
	public function set_progress_callback( $callback ) {
		$this->progress = is_callable( $callback ) ? $callback : null;
	}

	/*
	|----------------------------------------------------------------------
	| Entry point
	|----------------------------------------------------------------------
	*/

	/**
	 * Run a synchronisation.
	 *
	 * @param array $args {
	 *     Optional. Run arguments.
	 *
	 *     @type string $url     CSV URL override. Defaults to the configured URL.
	 *     @type bool   $force   Bypass the lock. Default false.
	 *     @type bool   $dry_run Parse and match without writing. Default false.
	 *     @type string $source  Trigger origin for logging (cron|cli|rest|admin).
	 * }
	 *
	 * @return array|WP_Error Statistics array on success.
	 */
	public function run( $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'url'     => '',
				'force'   => false,
				'dry_run' => false,
				'source'  => 'manual',
			)
		);

		$url = '' !== $args['url'] ? $args['url'] : Devopiax_Sync_Settings::get( 'csv_url' );
		$url = trim( (string) $url );

		if ( '' === $url || ! wp_http_validate_url( $url ) ) {
			$error = new WP_Error(
				'devopiax_sync_no_url',
				__( 'No valid CSV URL is configured.', 'devopiax-update-sheet' )
			);
			$this->logger->error( $error->get_error_message() );

			return $error;
		}

		if ( ! $this->acquire_lock( (bool) $args['force'] ) ) {
			$started = $this->lock_started_at();
			$error   = new WP_Error(
				'devopiax_sync_locked',
				sprintf(
					/* translators: %s: human readable time difference. */
					__( 'A synchronisation is already running (started %s ago). Use --force to override.', 'devopiax-update-sheet' ),
					human_time_diff( $started ? $started : time() )
				)
			);
			$this->logger->info( 'Run skipped: lock held. Source: ' . $args['source'] . '.' );

			return $error;
		}

		try {
			return $this->execute( $url, $args );
		} finally {
			$this->clean_up();
			$this->logger->close();
		}
	}

	/**
	 * Download and process the feed. The caller holds the lock.
	 *
	 * @param string $url  CSV URL.
	 * @param array  $args Resolved run arguments.
	 *
	 * @return array|WP_Error Statistics array on success.
	 *
	 * @throws RuntimeException When the CSV download fails. Never reaches the
	 *                          caller — it is converted to a WP_Error below.
	 */
	protected function execute( $url, array $args ) {
		$this->raise_limits();

		$started_at  = microtime( true );
		$this->stats = array(
			'timestamp' => time(),
			'duration'  => 0,
			'rows'      => 0,
			'updated'   => 0,
			'skipped'   => 0,
			'failed'    => 0,
			'source'    => $args['source'],
			'dry_run'   => (bool) $args['dry_run'],
			'error'     => '',
			'url'       => $this->redact_url( $url ),
		);

		$this->logger->info(
			sprintf(
				'=== Sync started (source: %1$s%2$s) — %3$s',
				$args['source'],
				$args['dry_run'] ? ', dry-run' : '',
				$this->stats['url']
			)
		);

		try {
			/**
			 * Fires immediately before a synchronisation begins.
			 *
			 * @since 1.0.0
			 *
			 * @param array $args Resolved run arguments.
			 */
			do_action( 'devopiax_sync_before_process', $args );

			$file = $this->download( $url, (int) Devopiax_Sync_Settings::get( 'request_timeout', 60 ) );

			if ( is_wp_error( $file ) ) {
				throw new RuntimeException( $file->get_error_message() );
			}

			$result = $this->process_file( $file, $args );
		} catch ( Throwable $e ) {
			$result = new WP_Error( 'devopiax_sync_failed', $e->getMessage() );
		}

		if ( is_wp_error( $result ) ) {
			$this->stats['error'] = $result->get_error_message();
			$this->logger->error( 'Fatal: ' . $this->stats['error'] );
		}

		if ( $this->stats['updated'] > 0 && ! $args['dry_run'] ) {
			// Once per run: tells WooCommerce that cached product queries are out of date.
			WC_Cache_Helper::get_transient_version( 'product', true );
		}

		$this->stats['duration'] = round( microtime( true ) - $started_at, 3 );

		Devopiax_Sync_Settings::set_last_run( $this->stats );

		$this->logger->info(
			sprintf(
				'=== Sync finished in %1$ss — rows: %2$d, updated: %3$d, skipped: %4$d, failed: %5$d',
				$this->stats['duration'],
				$this->stats['rows'],
				$this->stats['updated'],
				$this->stats['skipped'],
				$this->stats['failed']
			)
		);

		/**
		 * Fires after a synchronisation completes, successfully or not.
		 *
		 * @since 1.0.0
		 *
		 * @param array $stats Run statistics.
		 */
		do_action( 'devopiax_sync_after_process', $this->stats );

		return is_wp_error( $result ) ? $result : $this->stats;
	}

	/**
	 * Hide query values in a URL before it is logged or stored.
	 *
	 * Feed URLs often carry an access key there, and the log is a plain file
	 * that not every web server keeps private.
	 *
	 * @param string $url Feed URL.
	 *
	 * @return string
	 */
	protected function redact_url( $url ) {
		return preg_replace( '/([?&][^=&\#]*=)[^&\#]*/', '$1***', $url );
	}

	/**
	 * Raise PHP limits for the duration of the run.
	 *
	 * @return void
	 */
	protected function raise_limits() {
		wp_raise_memory_limit( 'admin' );

		/**
		 * Filter the memory limit a run asks for.
		 *
		 * Only ever raises the limit: a higher or unlimited one is left alone.
		 *
		 * @since 1.0.0
		 *
		 * @param string $limit Shorthand size. Default '512M'.
		 */
		$limit   = apply_filters( 'devopiax_sync_memory_limit', '512M' );
		$wanted  = wp_convert_hr_to_bytes( $limit );
		$current = wp_convert_hr_to_bytes( ini_get( 'memory_limit' ) );

		if ( $current > 0 && ( $wanted < 0 || $wanted > $current ) ) {
			@ini_set( 'memory_limit', $limit ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.IniSet.Risky, WordPress.PHP.IniSet.memory_limit_Disallowed
		}

		wc_set_time_limit( 0 );

		// Webhook callers and browsers may give up waiting; the run should still finish.
		ignore_user_abort( true );
	}

	/*
	|----------------------------------------------------------------------
	| Download & parse
	|----------------------------------------------------------------------
	*/

	/**
	 * Download the CSV to a temporary file.
	 *
	 * The response is streamed straight to disk, so memory use does not depend
	 * on the feed's size. It is also capped in bytes (default 100 MB,
	 * filterable) so a misconfigured or hostile feed URL cannot fill the disk.
	 *
	 * @param string $url     Remote CSV URL.
	 * @param int    $timeout Request timeout in seconds.
	 *
	 * @return string|WP_Error Absolute temp file path.
	 */
	protected function download( $url, $timeout = 60 ) {
		$this->logger->debug( 'Downloading CSV: ' . $this->redact_url( $url ) );

		// WordPress only loads this file in the admin; cron and REST runs need it too.
		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		$file = wp_tempnam( 'devopiax-sync-' );

		if ( ! $file ) {
			return new WP_Error( 'devopiax_sync_tempfile', __( 'Unable to create a temporary file.', 'devopiax-update-sheet' ) );
		}

		// From here on clean_up() deletes the file, however the run ends.
		$this->temp_file = $file;

		/**
		 * Filter the maximum accepted response size, in bytes.
		 *
		 * @since 1.0.0
		 *
		 * @param int $bytes Default 100 MB.
		 */
		$max_bytes = (int) apply_filters( 'devopiax_sync_max_download_bytes', 100 * MB_IN_BYTES );

		$request = array(
			'timeout'             => max( 5, (int) $timeout ),
			'redirection'         => 5,
			'sslverify'           => true,
			'limit_response_size' => $max_bytes,
			'user-agent'          => 'DevopiaxSync/' . DEVOPIAX_SYNC_VERSION . '; ' . home_url( '/' ),
			'headers'             => array( 'Accept' => 'text/csv, text/plain, */*' ),
		);

		if ( ! function_exists( 'curl_init' ) ) {
			// Without cURL, WordPress does not decompress a response streamed to a file.
			$request['headers']['Accept-Encoding'] = 'identity';
		}

		/**
		 * Filter the HTTP arguments used to fetch the CSV.
		 *
		 * @since 1.0.0
		 *
		 * @param array  $request HTTP arguments.
		 * @param string $url     Target URL.
		 */
		$request = apply_filters( 'devopiax_sync_request_args', $request, $url );

		$request['stream']   = true;
		$request['filename'] = $file;

		$response = wp_remote_get( $url, $request );

		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'devopiax_sync_http_error',
				sprintf(
					/* translators: %s: HTTP error message. */
					__( 'CSV download failed: %s', 'devopiax-update-sheet' ),
					$response->get_error_message()
				)
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );

		if ( 200 !== $code ) {
			return new WP_Error(
				'devopiax_sync_http_status',
				sprintf(
					/* translators: %d: HTTP status code. */
					__( 'CSV download failed with HTTP status %d.', 'devopiax-update-sheet' ),
					$code
				)
			);
		}

		// Code that answers the request through pre_http_request returns a body instead of a file.
		$body = wp_remote_retrieve_body( $response );

		if ( '' !== $body && false === file_put_contents( $file, $body ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
			return new WP_Error( 'devopiax_sync_write', __( 'Unable to write the temporary CSV file.', 'devopiax-update-sheet' ) );
		}

		unset( $body );
		clearstatcache( true, $file );

		$size = (int) filesize( $file );

		if ( 0 === $size ) {
			return new WP_Error( 'devopiax_sync_empty', __( 'The downloaded CSV is empty.', 'devopiax-update-sheet' ) );
		}

		// A response landing exactly on the cap almost certainly means the feed
		// is larger and was cut off mid-row. Fail loudly rather than sync a
		// truncated file silently.
		if ( $size >= $max_bytes ) {
			return new WP_Error(
				'devopiax_sync_too_large',
				sprintf(
					/* translators: %s: formatted maximum size. */
					__( 'The CSV feed exceeds the %s size limit and was not processed. Raise the limit with the devopiax_sync_max_download_bytes filter if this feed is expected to be this large.', 'devopiax-update-sheet' ),
					size_format( $max_bytes )
				)
			);
		}

		$this->convert_lone_cr( $file );

		$this->logger->debug( 'CSV cached at ' . $file . ' (' . size_format( $size ) . ').' );

		return $file;
	}

	/**
	 * Rewrite a file whose rows end in a bare CR (classic Mac) to use LF.
	 *
	 * PHP's CSV reader handles LF and CRLF but would read such a file as one row.
	 *
	 * @param string $file Absolute path.
	 *
	 * @return void
	 */
	protected function convert_lone_cr( $file ) {
		// phpcs:disable WordPress.WP.AlternativeFunctions
		$sample = (string) file_get_contents( $file, false, null, 0, 65536 );

		if ( false !== strpos( $sample, "\r" ) && false === strpos( $sample, "\n" ) ) {
			file_put_contents( $file, str_replace( "\r", "\n", file_get_contents( $file ) ) );
		}
		// phpcs:enable
	}

	/**
	 * Open the CSV and position it on the header row.
	 *
	 * @param string $file Absolute path.
	 *
	 * @return resource|false
	 */
	protected function open_csv( $file ) {
		$handle = fopen( $file, 'r' ); // phpcs:ignore

		// Skip a UTF-8 BOM, which would otherwise corrupt the first header cell.
		if ( false !== $handle && "\xEF\xBB\xBF" !== fread( $handle, 3 ) ) { // phpcs:ignore
			rewind( $handle );
		}

		return $handle;
	}

	/**
	 * Build a reader that returns the next CSV row of a handle.
	 *
	 * @return callable Receives a file handle; returns an array, or false at the end.
	 */
	protected function csv_reader() {
		$delimiter = Devopiax_Sync_Settings::get( 'csv_delimiter', ',' );
		$enclosure = Devopiax_Sync_Settings::get( 'csv_enclosure', '"' );

		/**
		 * Filter the CSV escape character.
		 *
		 * Empty by default, as in standard CSV, where a quote is escaped by
		 * doubling it. PHP's own default, a backslash, makes a cell ending in a
		 * backslash swallow the rows after it.
		 *
		 * @since 1.2.0
		 *
		 * @param string $escape A single character, or '' for none.
		 */
		$escape = (string) apply_filters( 'devopiax_sync_csv_escape', '' );

		return static function ( $handle ) use ( $delimiter, $enclosure, $escape ) {
			return fgetcsv( $handle, 0, $delimiter, $enclosure, $escape );
		};
	}

	/**
	 * Stream the CSV file, handing it on in batches.
	 *
	 * @param string $file Absolute path to the CSV.
	 * @param array  $args Run arguments.
	 *
	 * @return true|WP_Error
	 */
	protected function process_file( $file, array $args ) {
		$read   = $this->csv_reader();
		$handle = $this->open_csv( $file );

		if ( false === $handle ) {
			return new WP_Error( 'devopiax_sync_read', __( 'Unable to read the temporary CSV file.', 'devopiax-update-sheet' ) );
		}

		$header = $read( $handle );

		if ( ! is_array( $header ) || empty( $header ) ) {
			fclose( $handle ); // phpcs:ignore

			return new WP_Error( 'devopiax_sync_header', __( 'The CSV has no header row.', 'devopiax-update-sheet' ) );
		}

		// Lowercase and trim headers so mapping is case-insensitive.
		$header = array_map(
			static function ( $column ) {
				return strtolower( trim( (string) $column ) );
			},
			$header
		);

		$this->logger->debug( 'CSV columns: ' . implode( ', ', $header ) );

		$map = Devopiax_Sync_Settings::column_map();

		// Without an ID or SKU column no row can ever match: wrong delimiter,
		// wrong mapping, or a login page where the CSV should be.
		if ( ! array_intersect( array( $map['id'] ?? 'id', $map['sku'] ?? 'sku' ), array_filter( $header, 'strlen' ) ) ) {
			fclose( $handle ); // phpcs:ignore

			return new WP_Error(
				'devopiax_sync_columns',
				sprintf(
					/* translators: %s: comma-separated column names. */
					__( 'The CSV has neither the ID nor the SKU column that is set under Column mapping, so no row can match. Check the mapping, the delimiter and the feed URL. Columns found: %s', 'devopiax-update-sheet' ),
					wp_html_excerpt( implode( ', ', $header ), 200, '…' )
				)
			);
		}

		// Counting means reading the file twice, so only do it when someone is watching.
		$total = $this->progress ? $this->count_rows( $file ) : 0;

		/**
		 * Filter how many rows are looked up and processed together.
		 *
		 * @since 1.2.0
		 *
		 * @param int $rows Default 200.
		 */
		$batch_size = max( 1, (int) apply_filters( 'devopiax_sync_batch_size', 200 ) );
		$batch      = array();
		$line       = 1;

		while ( false !== ( $row = $read( $handle ) ) ) { // phpcs:ignore
			++$line;

			// Skip blank lines emitted by trailing newlines.
			if ( null === $row || ( 1 === count( $row ) && '' === trim( (string) $row[0] ) ) ) {
				continue;
			}

			$batch[ $line ] = $this->combine( $header, $row );

			if ( count( $batch ) >= $batch_size ) {
				$this->process_batch( $batch, $map, $args, $total );
				$batch = array();
			}
		}

		if ( $batch ) {
			$this->process_batch( $batch, $map, $args, $total );
		}

		fclose( $handle ); // phpcs:ignore

		return true;
	}

	/**
	 * Process a batch of rows.
	 *
	 * @param array $batch Line number => associative CSV row.
	 * @param array $map   Column mapping.
	 * @param array $args  Run arguments.
	 * @param int   $total Total number of rows, 0 when unknown.
	 *
	 * @return void
	 */
	protected function process_batch( array $batch, array $map, array $args, $total ) {
		$this->prime_batch( $batch, $map );

		foreach ( $batch as $line => $row ) {
			$this->renew_lock();

			++$this->stats['rows'];

			$result = $this->process_row( $row, $map, $line, $args );

			if ( $this->progress ) {
				call_user_func( $this->progress, $this->stats['rows'], $total, $result );
			}
		}

		// Keep memory flat on very large files.
		$this->free_memory();
	}

	/**
	 * Load everything a batch needs with a handful of queries.
	 *
	 * Row by row, WooCommerce needs one query to find a SKU and several more to
	 * load the product. Doing it per batch fills the same caches, so the code
	 * that follows is unchanged and simply finds the data already there.
	 *
	 * @param array $batch Line number => associative CSV row.
	 * @param array $map   Column mapping.
	 *
	 * @return void
	 */
	protected function prime_batch( array $batch, array $map ) {
		$identifiers = array();
		$ids         = array();
		$skus        = array();

		foreach ( $batch as $row ) {
			$identifier    = $this->extract_identifier( $row, $map );
			$identifiers[] = $identifier;

			if ( is_numeric( $identifier['id'] ) ) {
				$ids[] = absint( $identifier['id'] );
			}
		}

		$this->prime_products( $ids );

		foreach ( $identifiers as $identifier ) {
			if ( '' !== $identifier['sku'] && ! $this->match_id( $identifier['id'] ) ) {
				$skus[] = $identifier['sku'];
			}
		}

		$this->sku_ids = $this->find_skus( array_values( array_unique( $skus ) ) );

		$this->prime_products( $this->sku_ids );
	}

	/**
	 * Load posts, meta and terms of several products, and of their parents.
	 *
	 * @param int[] $ids Product or variation IDs.
	 *
	 * @return void
	 */
	protected function prime_products( array $ids ) {
		$ids = array_unique( array_filter( $ids ) );

		if ( ! $ids ) {
			return;
		}

		_prime_post_caches( $ids );

		$parents = array();

		foreach ( $ids as $id ) {
			if ( 'product_variation' === get_post_type( $id ) ) {
				$parents[] = wp_get_post_parent_id( $id );
			}
		}

		$parents = array_unique( array_filter( $parents ) );

		if ( $parents ) {
			_prime_post_caches( $parents );
		}
	}

	/**
	 * Look up several SKUs at once.
	 *
	 * Gives the same answer as wc_get_product_id_by_sku(). A SKU this method
	 * cannot be certain about is left out, and is then looked up individually.
	 *
	 * @param string[] $skus Unique SKUs.
	 *
	 * @return int[] SKU => product ID, 0 when there is no such product.
	 */
	protected function find_skus( array $skus ) {
		global $wpdb;

		// Another plugin decides how SKUs resolve: leave every lookup to WooCommerce.
		if ( ! $skus || has_filter( 'woocommerce_get_product_id_by_sku' ) ) {
			return array();
		}

		$placeholders = implode( ', ', array_fill( 0, count( $skus ), '%s' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT posts.ID, lookup.sku
				FROM {$wpdb->posts} AS posts
				INNER JOIN {$wpdb->wc_product_meta_lookup} AS lookup ON posts.ID = lookup.product_id
				WHERE posts.post_type IN ( 'product', 'product_variation' )
				AND posts.post_status != 'trash'
				AND lookup.sku IN ( {$placeholders} )
				ORDER BY posts.ID DESC",
				$skus
			)
		);
		// phpcs:enable

		if ( ! is_array( $rows ) || $wpdb->last_error ) {
			return array();
		}

		/*
		 * The database compares SKUs by its collation: always ignoring case, and
		 * usually accents too. Only case can be reproduced safely here, so as soon
		 * as other characters are involved, "not found" is no longer certain.
		 */
		$plain   = '/^[\x21-\x7E]+( +[\x21-\x7E]+)*$/D';
		$certain = true;
		$by_sku  = array();

		foreach ( $rows as $row ) {
			$by_sku[ strtolower( $row->sku ) ] = (int) $row->ID;
			$certain                           = $certain && preg_match( $plain, $row->sku );
		}

		$found = array();

		foreach ( $skus as $sku ) {
			$key = strtolower( $sku );

			if ( isset( $by_sku[ $key ] ) ) {
				$found[ $sku ] = $by_sku[ $key ];
			} elseif ( $certain && preg_match( $plain, $sku ) ) {
				$found[ $sku ] = 0;
			}
		}

		return $found;
	}

	/**
	 * Count data rows without loading the file into memory.
	 *
	 * @param string $file Absolute path.
	 *
	 * @return int
	 */
	protected function count_rows( $file ) {
		$read   = $this->csv_reader();
		$handle = $this->open_csv( $file );
		$count  = 0;

		if ( false === $handle ) {
			return 0;
		}

		// A CSV read, not a line count, so a quoted multi-line cell counts as one row.
		while ( false !== $read( $handle ) ) {
			++$count;
		}

		fclose( $handle ); // phpcs:ignore

		return max( 0, $count - 1 ); // Exclude the header.
	}

	/**
	 * Combine a header row and a data row into an associative array.
	 *
	 * Tolerates ragged rows (more or fewer cells than headers).
	 *
	 * @param array $header Lowercased header cells.
	 * @param array $row    Data cells.
	 *
	 * @return array
	 */
	protected function combine( array $header, array $row ) {
		$assoc = array();

		foreach ( $header as $index => $column ) {
			if ( '' === $column ) {
				continue;
			}

			$value = isset( $row[ $index ] ) ? trim( $row[ $index ] ) : '';

			// Multi-line cells: use LF whatever the feed uses.
			$assoc[ $column ] = false === strpos( $value, "\r" ) ? $value : str_replace( array( "\r\n", "\r" ), "\n", $value );
		}

		return $assoc;
	}

	/*
	|----------------------------------------------------------------------
	| Row processing
	|----------------------------------------------------------------------
	*/

	/**
	 * Process a single CSV row.
	 *
	 * @param array $row  Associative CSV row.
	 * @param array $map  Column mapping.
	 * @param int   $line 1-based line number, for logging.
	 * @param array $args Run arguments.
	 *
	 * @return array {
	 *     @type string $status  updated|skipped|failed.
	 *     @type int    $product_id Resolved product ID, 0 when unmatched.
	 *     @type string $reason  Human readable explanation.
	 * }
	 */
	protected function process_row( array $row, array $map, $line, array $args ) {
		$identifier = $this->extract_identifier( $row, $map );

		$product_id = $this->resolve_product_id( $identifier['id'], $identifier['sku'] );

		/*
		 * STRICT UPDATE-ONLY RULE.
		 * No match means the row is discarded. The plugin never calls
		 * wc_get_product_object()->save() on a new object, and never inserts a
		 * post — a missing product is a data problem upstream, not something to
		 * paper over by creating a half-populated product.
		 */
		if ( ! $product_id ) {
			++$this->stats['skipped'];
			$this->logger->debug(
				sprintf(
					'Line %1$d: skipped — no product for ID "%2$s" / SKU "%3$s".',
					$line,
					$identifier['id'],
					$identifier['sku']
				)
			);

			return array(
				'status'     => 'skipped',
				'product_id' => 0,
				'reason'     => 'no-match',
			);
		}

		$product = wc_get_product( $product_id );

		if ( ! $product instanceof WC_Product ) {
			++$this->stats['skipped'];
			$this->logger->debug( sprintf( 'Line %1$d: skipped — #%2$d is not a product object.', $line, $product_id ) );

			return array(
				'status'     => 'skipped',
				'product_id' => $product_id,
				'reason'     => 'not-a-product',
			);
		}

		$data = $this->build_product_data( $row, $map, $product );

		/**
		 * Filter the property set about to be written to a product.
		 *
		 * Return an empty array to skip the row entirely.
		 *
		 * @since 1.0.0
		 *
		 * @param array      $product_data Canonical property => value pairs.
		 * @param array      $csv_row      The raw associative CSV row.
		 * @param WC_Product $product      The matched product object.
		 */
		$data = apply_filters( 'devopiax_sync_product_data', $data, $row, $product );

		if ( ! is_array( $data ) || empty( $data ) ) {
			++$this->stats['skipped'];
			$this->logger->debug( sprintf( 'Line %1$d: skipped — no updatable fields for #%2$d.', $line, $product_id ) );

			return array(
				'status'     => 'skipped',
				'product_id' => $product_id,
				'reason'     => 'no-fields',
			);
		}

		if ( Devopiax_Sync_Settings::is_enabled( 'skip_unchanged' ) && ! $this->has_changes( $product, $data ) ) {
			++$this->stats['skipped'];
			$this->logger->debug( sprintf( 'Line %1$d: skipped — #%2$d already up to date.', $line, $product_id ) );

			return array(
				'status'     => 'skipped',
				'product_id' => $product_id,
				'reason'     => 'unchanged',
			);
		}

		if ( $args['dry_run'] ) {
			++$this->stats['updated'];
			$this->logger->info(
				sprintf( 'Line %1$d: [dry-run] would update #%2$d (%3$s).', $line, $product_id, implode( ', ', array_keys( $data ) ) )
			);

			return array(
				'status'     => 'updated',
				'product_id' => $product_id,
				'reason'     => 'dry-run',
			);
		}

		/**
		 * Fires immediately before a matched product is written.
		 *
		 * @since 1.0.0
		 *
		 * @param int   $product_id Product ID.
		 * @param array $data_row   The raw associative CSV row.
		 */
		do_action( 'devopiax_sync_before_update_product', $product_id, $row );

		try {
			$product->set_props( $data );
			$product->save();
		} catch ( Throwable $e ) {
			++$this->stats['failed'];
			$this->logger->error( sprintf( 'Line %1$d: failed to save #%2$d — %3$s', $line, $product_id, $e->getMessage() ) );

			return array(
				'status'     => 'failed',
				'product_id' => $product_id,
				'reason'     => $e->getMessage(),
			);
		}

		if ( Devopiax_Sync_Settings::is_enabled( 'bump_timestamps' ) ) {
			$this->bump_timestamps( $product_id );
		}

		++$this->stats['updated'];

		$this->logger->info(
			sprintf(
				'Line %1$d: updated #%2$d (%3$s) — fields: %4$s',
				$line,
				$product_id,
				$product->get_sku() ? $product->get_sku() : 'no-sku',
				implode( ', ', array_keys( $data ) )
			)
		);

		/**
		 * Fires immediately after a matched product has been written.
		 *
		 * @since 1.0.0
		 *
		 * @param int   $product_id Product ID.
		 * @param array $data_row   The raw associative CSV row.
		 */
		do_action( 'devopiax_sync_after_update_product', $product_id, $row );

		return array(
			'status'     => 'updated',
			'product_id' => $product_id,
			'reason'     => '',
		);
	}

	/**
	 * Pull the ID and SKU candidates out of a row.
	 *
	 * @param array $row Associative CSV row.
	 * @param array $map Column mapping.
	 *
	 * @return array { @type string $id, @type string $sku }
	 */
	protected function extract_identifier( array $row, array $map ) {
		$id_col  = isset( $map['id'] ) ? $map['id'] : 'id';
		$sku_col = isset( $map['sku'] ) ? $map['sku'] : 'sku';

		return array(
			'id'  => isset( $row[ $id_col ] ) ? trim( (string) $row[ $id_col ] ) : '',
			'sku' => isset( $row[ $sku_col ] ) ? trim( (string) $row[ $sku_col ] ) : '',
		);
	}

	/**
	 * Resolve a CSV row to an existing product ID.
	 *
	 * ID takes precedence; SKU is the fallback. Both are validated against the
	 * post type so an arbitrary post ID cannot be written to.
	 *
	 * @param string $id  Candidate product ID.
	 * @param string $sku Candidate SKU.
	 *
	 * @return int 0 when nothing matches.
	 */
	protected function resolve_product_id( $id, $sku ) {
		$product_id = $this->match_id( $id );

		if ( ! $product_id && '' !== $sku ) {
			// The batch lookup normally has the answer already.
			$product_id = isset( $this->sku_ids[ $sku ] ) ? $this->sku_ids[ $sku ] : (int) wc_get_product_id_by_sku( $sku );
		}

		/**
		 * Filter the resolved product ID for a row.
		 *
		 * Return 0 to force the row to be skipped.
		 *
		 * @since 1.0.0
		 *
		 * @param int    $product_id Resolved ID.
		 * @param string $id         Raw ID column value.
		 * @param string $sku        Raw SKU column value.
		 */
		return (int) apply_filters( 'devopiax_sync_resolve_product_id', $product_id, $id, $sku );
	}

	/**
	 * Validate a candidate product ID.
	 *
	 * @param string $id Raw ID column value.
	 *
	 * @return int The ID, or 0 when it is not an existing, untrashed product.
	 */
	protected function match_id( $id ) {
		$id = is_numeric( $id ) ? absint( $id ) : 0;

		if ( ! $id
			|| ! in_array( get_post_type( $id ), array( 'product', 'product_variation' ), true )
			|| 'trash' === get_post_status( $id ) ) {
			return 0;
		}

		return $id;
	}

	/**
	 * Translate a CSV row into WooCommerce CRUD properties.
	 *
	 * Only columns that are present in the CSV are considered, so a feed that
	 * carries stock levels alone will never blank out descriptions.
	 *
	 * @param array      $row     Associative CSV row.
	 * @param array      $map     Column mapping.
	 * @param WC_Product $product Matched product.
	 *
	 * @return array Property => value.
	 */
	protected function build_product_data( array $row, array $map, $product ) {
		$data = array();

		$has = static function ( $key ) use ( $row, $map ) {
			$column = isset( $map[ $key ] ) ? $map[ $key ] : $key;

			return '' !== $column && array_key_exists( $column, $row );
		};

		$val = static function ( $key ) use ( $row, $map ) {
			$column = isset( $map[ $key ] ) ? $map[ $key ] : $key;

			return isset( $row[ $column ] ) ? $row[ $column ] : '';
		};

		// --- Name -----------------------------------------------------------
		// WooCommerce always generates a variation's name from its parent and attributes.
		if ( Devopiax_Sync_Settings::is_enabled( 'update_name' ) && $has( 'name' ) && ! $product->is_type( 'variation' ) ) {
			$name = wp_strip_all_tags( (string) $val( 'name' ) );

			if ( '' !== $name ) {
				$data['name'] = $name;
			}
		}

		// --- Description ----------------------------------------------------
		if ( Devopiax_Sync_Settings::is_enabled( 'update_description' ) && $has( 'description' ) ) {
			$description = (string) $val( 'description' );

			if ( '' !== $description ) {
				$data['description'] = wp_kses_post( $description );
			}
		}

		// --- Pricing --------------------------------------------------------
		if ( Devopiax_Sync_Settings::is_enabled( 'update_prices' ) ) {
			if ( $has( 'regular_price' ) ) {
				$regular = wc_format_decimal( $val( 'regular_price' ) );

				if ( '' !== $regular ) {
					$data['regular_price'] = $regular;
				}
			}

			if ( $has( 'sale_price' ) ) {
				// An explicitly empty sale price column clears the sale.
				$sale               = wc_format_decimal( $val( 'sale_price' ) );
				$data['sale_price'] = '' === $sale ? '' : $sale;
			}
		}

		// --- Stock ----------------------------------------------------------
		if ( Devopiax_Sync_Settings::is_enabled( 'update_stock' ) ) {
			if ( $has( 'manage_stock' ) ) {
				$manage = $this->to_bool( $val( 'manage_stock' ) );

				if ( null !== $manage ) {
					$data['manage_stock'] = $manage;
				}
			}

			if ( $has( 'stock_quantity' ) ) {
				$quantity = $val( 'stock_quantity' );

				if ( '' !== $quantity && is_numeric( $quantity ) ) {
					$data['stock_quantity'] = wc_stock_amount( $quantity );

					// A quantity is meaningless unless stock management is on. The 'edit'
					// context matters: otherwise a variation reports its parent's setting.
					if ( ! isset( $data['manage_stock'] ) && ! $product->get_manage_stock( 'edit' ) ) {
						$data['manage_stock'] = true;
					}
				}
			}

			if ( $has( 'stock_status' ) ) {
				$status = $this->normalize_stock_status( $val( 'stock_status' ) );

				if ( '' !== $status ) {
					$data['stock_status'] = $status;
				}
			}
		}

		// --- Published status ------------------------------------------------
		if ( Devopiax_Sync_Settings::is_enabled( 'update_status' ) && $has( 'status' ) ) {
			$status = $this->normalize_post_status( $val( 'status' ) );

			if ( '' !== $status ) {
				$data['status'] = $status;
			}
		}

		return $data;
	}

	/**
	 * Determine whether any property actually differs from the stored value.
	 *
	 * @param WC_Product $product Product object.
	 * @param array      $data    Property => value.
	 *
	 * @return bool
	 */
	protected function has_changes( $product, array $data ) {
		// WooCommerce discards a quantity while stock is not managed, and derives the
		// stock status from the quantity while it is. Comparing the discarded value
		// would report the product as changed on every run.
		$manages = isset( $data['manage_stock'] ) ? $data['manage_stock'] : $product->get_manage_stock( 'edit' );

		if ( ! $manages ) {
			unset( $data['stock_quantity'] );
		}

		if ( $manages || 'parent' === $product->get_manage_stock() ) {
			unset( $data['stock_status'] );
		}

		foreach ( $data as $property => $value ) {
			$getter = 'get_' . $property;

			if ( ! is_callable( array( $product, $getter ) ) ) {
				return true;
			}

			$current = $product->{$getter}( 'edit' );

			if ( is_bool( $value ) ) {
				if ( (bool) $current !== $value ) {
					return true;
				}
				continue;
			}

			if ( is_numeric( $value ) && is_numeric( $current ) ) {
				if ( abs( (float) $current - (float) $value ) > 0.00001 ) {
					return true;
				}
				continue;
			}

			// WordPress may store "&" as "&amp;", depending on who saves.
			if ( html_entity_decode( (string) $current, ENT_QUOTES, 'UTF-8' ) !== html_entity_decode( (string) $value, ENT_QUOTES, 'UTF-8' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Force a product to appear freshly published.
	 *
	 * WooCommerce CRUD deliberately leaves post_date alone, so the dates are
	 * rewritten directly and the caches invalidated afterwards.
	 *
	 * @param int $product_id Product ID.
	 *
	 * @return void
	 */
	protected function bump_timestamps( $product_id ) {
		global $wpdb;

		$now     = current_time( 'mysql' );
		$now_gmt = current_time( 'mysql', true );

		$updated = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->posts,
			array(
				'post_date'         => $now,
				'post_date_gmt'     => $now_gmt,
				'post_modified'     => $now,
				'post_modified_gmt' => $now_gmt,
			),
			array( 'ID' => (int) $product_id ),
			array( '%s', '%s', '%s', '%s' ),
			array( '%d' )
		);

		if ( false === $updated ) {
			$this->logger->error( sprintf( 'Timestamp bump failed for #%d: %s', $product_id, $wpdb->last_error ) );

			return;
		}

		// WooCommerce cleared its own caches when the product was saved a moment ago,
		// and none of them holds the publish date.
		clean_post_cache( $product_id );

		/**
		 * Fires after a product's publish timestamps have been bumped.
		 *
		 * @since 1.0.0
		 *
		 * @param int    $product_id Product ID.
		 * @param string $now        Local MySQL datetime written.
		 */
		do_action( 'devopiax_sync_after_timestamp_bump', $product_id, $now );
	}

	/*
	|----------------------------------------------------------------------
	| Value normalisation
	|----------------------------------------------------------------------
	*/

	/**
	 * Interpret a loose boolean cell.
	 *
	 * @param mixed $value Raw cell value.
	 *
	 * @return bool|null Null when the value is not recognisable.
	 */
	protected function to_bool( $value ) {
		$value = strtolower( trim( (string) $value ) );

		if ( '' === $value ) {
			return null;
		}

		if ( in_array( $value, array( '1', 'yes', 'y', 'true', 'on', 'enabled' ), true ) ) {
			return true;
		}

		if ( in_array( $value, array( '0', 'no', 'n', 'false', 'off', 'disabled' ), true ) ) {
			return false;
		}

		return null;
	}

	/**
	 * Normalise a stock status cell to a WooCommerce value.
	 *
	 * @param mixed $value Raw cell value.
	 *
	 * @return string instock|outofstock|onbackorder, or '' when unrecognised.
	 */
	protected function normalize_stock_status( $value ) {
		$value = strtolower( trim( (string) $value ) );

		if ( '' === $value ) {
			return '';
		}

		$value = str_replace( array( ' ', '-', '_' ), '', $value );

		$aliases = array(
			'instock'     => 'instock',
			'in'          => 'instock',
			'available'   => 'instock',
			'yes'         => 'instock',
			'1'           => 'instock',
			'outofstock'  => 'outofstock',
			'out'         => 'outofstock',
			'unavailable' => 'outofstock',
			'no'          => 'outofstock',
			'0'           => 'outofstock',
			'onbackorder' => 'onbackorder',
			'backorder'   => 'onbackorder',
		);

		return isset( $aliases[ $value ] ) ? $aliases[ $value ] : '';
	}

	/**
	 * Normalise a publish status cell.
	 *
	 * @param mixed $value Raw cell value.
	 *
	 * @return string publish|draft|pending|private, or '' when unrecognised.
	 */
	protected function normalize_post_status( $value ) {
		$value = strtolower( trim( (string) $value ) );

		if ( '' === $value ) {
			return '';
		}

		$aliases = array(
			'publish'   => 'publish',
			'published' => 'publish',
			'active'    => 'publish',
			'yes'       => 'publish',
			'1'         => 'publish',
			'draft'     => 'draft',
			'inactive'  => 'draft',
			'no'        => 'draft',
			'0'         => 'draft',
			'pending'   => 'pending',
			'private'   => 'private',
		);

		return isset( $aliases[ $value ] ) ? $aliases[ $value ] : '';
	}

	/**
	 * Drop accumulated caches so long runs stay memory-flat.
	 *
	 * @return void
	 */
	protected function free_memory() {
		global $wpdb, $wp_object_cache;

		$wpdb->queries = array();

		if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_runtime' ) ) {
			wp_cache_flush_runtime();

			return;
		}

		// WordPress before 6.1, or an older persistent cache drop-in.
		if ( is_object( $wp_object_cache ) ) {
			foreach ( array( 'group_ops', 'stats', 'memcache_debug', 'cache' ) as $property ) {
				if ( property_exists( $wp_object_cache, $property ) ) {
					$wp_object_cache->$property = array();
				}
			}

			if ( is_callable( array( $wp_object_cache, '__remoteset' ) ) ) {
				$wp_object_cache->__remoteset();
			}
		}
	}

	/**
	 * Statistics of the run in progress.
	 *
	 * @return array
	 */
	public function get_stats() {
		return $this->stats;
	}
}
