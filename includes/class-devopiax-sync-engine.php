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
	| A transient lock is the pragmatic choice here: it works on every host,
	| survives across PHP workers, and self-heals via TTL if a run fatals.
	*/

	/**
	 * Whether a sync is currently locked.
	 *
	 * @return bool
	 */
	public function is_locked() {
		return false !== get_transient( DEVOPIAX_SYNC_LOCK_KEY );
	}

	/**
	 * Timestamp at which the current lock was acquired.
	 *
	 * @return int Unix timestamp, or 0 when unlocked.
	 */
	public function lock_started_at() {
		$value = get_transient( DEVOPIAX_SYNC_LOCK_KEY );

		return $value ? absint( $value ) : 0;
	}

	/**
	 * Acquire the run lock.
	 *
	 * @return bool False when another run already holds it.
	 */
	protected function acquire_lock() {
		if ( $this->is_locked() ) {
			return false;
		}

		set_transient( DEVOPIAX_SYNC_LOCK_KEY, time(), DEVOPIAX_SYNC_LOCK_TTL );

		return true;
	}

	/**
	 * Release the run lock.
	 *
	 * @return void
	 */
	public function release_lock() {
		delete_transient( DEVOPIAX_SYNC_LOCK_KEY );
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
	 *
	 * @throws RuntimeException When the CSV download fails (network error or
	 *                          invalid response). Never propagates to the
	 *                          caller — the internal try/catch converts it
	 *                          to a WP_Error before this method returns.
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

		if ( ! $args['force'] && ! $this->acquire_lock() ) {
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

		if ( $args['force'] ) {
			// Take ownership of the lock so a forced run is still exclusive.
			set_transient( DEVOPIAX_SYNC_LOCK_KEY, time(), DEVOPIAX_SYNC_LOCK_TTL );
		}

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
			'url'       => $url,
		);

		$this->logger->info(
			sprintf(
				'=== Sync started (source: %1$s%2$s) — %3$s',
				$args['source'],
				$args['dry_run'] ? ', dry-run' : '',
				$url
			)
		);

		/**
		 * Fires immediately before a synchronisation begins.
		 *
		 * @since 1.0.0
		 *
		 * @param array $args Resolved run arguments.
		 */
		do_action( 'devopiax_sync_before_process', $args );

		$result = null;

		try {
			$file = $this->download( $url, (int) Devopiax_Sync_Settings::get( 'request_timeout', 60 ) );

			if ( is_wp_error( $file ) ) {
				throw new RuntimeException( $file->get_error_message() );
			}

			$result = $this->process_file( $file, $args );

			// Temp file is ours; always clean it up.
			if ( file_exists( $file ) ) {
				@unlink( $file ); // phpcs:ignore
			}
		} catch ( Exception $e ) {
			$this->stats['error'] = $e->getMessage();
			$this->logger->error( 'Fatal: ' . $e->getMessage() );
			$result = new WP_Error( 'devopiax_sync_failed', $e->getMessage() );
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

		$this->release_lock();
		$this->logger->close();

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return $this->stats;
	}

	/**
	 * Raise PHP limits for the duration of the run.
	 *
	 * @return void
	 */
	protected function raise_limits() {
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'admin' );
		}

		// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.IniSet.Risky, WordPress.PHP.IniSet.memory_limit_Disallowed
		@ini_set( 'memory_limit', apply_filters( 'devopiax_sync_memory_limit', '512M' ) );

		if ( function_exists( 'set_time_limit' ) && false === strpos( ini_get( 'disable_functions' ), 'set_time_limit' ) ) {
			@set_time_limit( 0 );
		}

		@ini_set( 'auto_detect_line_endings', '1' );
		// phpcs:enable

		if ( function_exists( 'wc_set_time_limit' ) ) {
			wc_set_time_limit( 0 );
		}
	}

	/*
	|----------------------------------------------------------------------
	| Download & parse
	|----------------------------------------------------------------------
	*/

	/**
	 * Download the CSV to a temporary file and normalise its line breaks.
	 *
	 * The response is capped in bytes (default 100 MB, filterable) so a
	 * misconfigured or hostile feed URL cannot exhaust memory or fill the
	 * disk on a shared-hosting box. WordPress's HTTP transport enforces the
	 * cap while streaming, not after the fact, so an oversized response never
	 * fully lands in memory.
	 *
	 * @param string $url     Remote CSV URL.
	 * @param int    $timeout Request timeout in seconds.
	 *
	 * @return string|WP_Error Absolute temp file path.
	 */
	protected function download( $url, $timeout = 60 ) {
		$this->logger->debug( 'Downloading CSV: ' . $url );

		/**
		 * Filter the maximum accepted response size, in bytes.
		 *
		 * @since 1.0.0
		 *
		 * @param int $bytes Default 100 MB.
		 */
		$max_bytes = (int) apply_filters( 'devopiax_sync_max_download_bytes', 100 * MB_IN_BYTES );

		$response = wp_remote_get(
			$url,
			/**
			 * Filter the HTTP arguments used to fetch the CSV.
			 *
			 * @since 1.0.0
			 *
			 * @param array  $args HTTP arguments.
			 * @param string $url  Target URL.
			 */
			apply_filters(
				'devopiax_sync_request_args',
				array(
					'timeout'             => max( 5, (int) $timeout ),
					'redirection'         => 5,
					'sslverify'           => true,
					'limit_response_size' => $max_bytes,
					'user-agent'          => 'DevopiaxSync/' . DEVOPIAX_SYNC_VERSION . '; ' . home_url( '/' ),
					'headers'             => array( 'Accept' => 'text/csv, text/plain, */*' ),
				),
				$url
			)
		);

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

		$body = wp_remote_retrieve_body( $response );

		if ( '' === trim( (string) $body ) ) {
			return new WP_Error( 'devopiax_sync_empty', __( 'The downloaded CSV is empty.', 'devopiax-update-sheet' ) );
		}

		// A response landing exactly on the cap almost certainly means the feed
		// is larger and was cut off mid-row. Fail loudly rather than sync a
		// truncated file silently.
		if ( strlen( $body ) >= $max_bytes ) {
			return new WP_Error(
				'devopiax_sync_too_large',
				sprintf(
					/* translators: %s: formatted maximum size. */
					__( 'The CSV feed exceeds the %s size limit and was not processed. Raise the limit with the devopiax_sync_max_download_bytes filter if this feed is expected to be this large.', 'devopiax-update-sheet' ),
					size_format( $max_bytes )
				)
			);
		}

		// Strip a UTF-8 BOM, which would otherwise corrupt the first header cell.
		$body = preg_replace( '/^\xEF\xBB\xBF/', '', $body );

		// Normalise CRLF and lone CR to LF so fgetcsv behaves identically everywhere.
		$body = str_replace( array( "\r\n", "\r" ), "\n", $body );

		$file = wp_tempnam( 'devopiax-sync-' );

		if ( ! $file ) {
			return new WP_Error( 'devopiax_sync_tempfile', __( 'Unable to create a temporary file.', 'devopiax-update-sheet' ) );
		}

		if ( false === file_put_contents( $file, $body ) ) { // phpcs:ignore
			return new WP_Error( 'devopiax_sync_write', __( 'Unable to write the temporary CSV file.', 'devopiax-update-sheet' ) );
		}

		unset( $body );

		$this->logger->debug( 'CSV cached at ' . $file . ' (' . size_format( filesize( $file ) ) . ').' );

		return $file;
	}

	/**
	 * Stream the CSV file row by row.
	 *
	 * @param string $file Absolute path to the CSV.
	 * @param array  $args Run arguments.
	 *
	 * @return true|WP_Error
	 */
	protected function process_file( $file, array $args ) {
		$delimiter = Devopiax_Sync_Settings::get( 'csv_delimiter', ',' );
		$enclosure = Devopiax_Sync_Settings::get( 'csv_enclosure', '"' );

		$handle = fopen( $file, 'r' ); // phpcs:ignore

		if ( false === $handle ) {
			return new WP_Error( 'devopiax_sync_read', __( 'Unable to read the temporary CSV file.', 'devopiax-update-sheet' ) );
		}

		$header = fgetcsv( $handle, 0, $delimiter, $enclosure );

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

		$total = $this->count_rows( $file );
		$map   = Devopiax_Sync_Settings::column_map();

		$line = 1;

		while ( false !== ( $row = fgetcsv( $handle, 0, $delimiter, $enclosure ) ) ) { // phpcs:ignore
			++$line;

			// Skip blank lines emitted by trailing newlines.
			if ( null === $row || ( 1 === count( $row ) && ( null === $row[0] || '' === trim( (string) $row[0] ) ) ) ) {
				continue;
			}

			++$this->stats['rows'];

			$assoc  = $this->combine( $header, $row );
			$result = $this->process_row( $assoc, $map, $line, $args );

			if ( is_callable( $this->progress ) ) {
				call_user_func( $this->progress, $this->stats['rows'], $total, $result );
			}

			// Keep memory flat on very large files.
			if ( 0 === $this->stats['rows'] % 200 ) {
				$this->free_memory();
			}
		}

		fclose( $handle ); // phpcs:ignore

		return true;
	}

	/**
	 * Count data rows without loading the file into memory.
	 *
	 * @param string $file Absolute path.
	 *
	 * @return int
	 */
	protected function count_rows( $file ) {
		$delimiter = Devopiax_Sync_Settings::get( 'csv_delimiter', ',' );
		$enclosure = Devopiax_Sync_Settings::get( 'csv_enclosure', '"' );

		$count  = 0;
		$handle = fopen( $file, 'r' ); // phpcs:ignore

		if ( false === $handle ) {
			return 0;
		}

		// fgetcsv (not fgets) so a quoted, multi-line cell counts as one row, not several.
		while ( false !== fgetcsv( $handle, 0, $delimiter, $enclosure ) ) {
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

			$value           = isset( $row[ $index ] ) ? $row[ $index ] : '';
			$assoc[ $column ] = is_string( $value ) ? trim( $value ) : $value;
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
		} catch ( Exception $e ) {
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
		$product_id = 0;

		if ( '' !== $id && is_numeric( $id ) ) {
			$candidate = absint( $id );
			$post_type = $candidate ? get_post_type( $candidate ) : '';

			if ( in_array( $post_type, array( 'product', 'product_variation' ), true )
				&& 'trash' !== get_post_status( $candidate ) ) {
				$product_id = $candidate;
			}
		}

		if ( ! $product_id && '' !== $sku ) {
			$product_id = (int) wc_get_product_id_by_sku( $sku );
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
		if ( Devopiax_Sync_Settings::is_enabled( 'update_name' ) && $has( 'name' ) ) {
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
				$sale                = wc_format_decimal( $val( 'sale_price' ) );
				$data['sale_price']  = '' === $sale ? '' : $sale;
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

					// A quantity is meaningless unless stock management is on.
					if ( ! isset( $data['manage_stock'] ) && ! $product->get_manage_stock() ) {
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

			if ( (string) $current !== (string) $value ) {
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

		clean_post_cache( $product_id );

		if ( function_exists( 'wc_delete_product_transients' ) ) {
			wc_delete_product_transients( $product_id );
		}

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
			'instock'      => 'instock',
			'in'           => 'instock',
			'available'    => 'instock',
			'yes'          => 'instock',
			'1'            => 'instock',
			'outofstock'   => 'outofstock',
			'out'          => 'outofstock',
			'unavailable'  => 'outofstock',
			'no'           => 'outofstock',
			'0'            => 'outofstock',
			'onbackorder'  => 'onbackorder',
			'backorder'    => 'onbackorder',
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

		if ( is_object( $wp_object_cache ) ) {
			if ( property_exists( $wp_object_cache, 'group_ops' ) ) {
				$wp_object_cache->group_ops = array();
			}
			if ( property_exists( $wp_object_cache, 'stats' ) ) {
				$wp_object_cache->stats = array();
			}
			if ( property_exists( $wp_object_cache, 'memcache_debug' ) ) {
				$wp_object_cache->memcache_debug = array();
			}
			if ( property_exists( $wp_object_cache, 'cache' ) ) {
				$wp_object_cache->cache = array();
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
