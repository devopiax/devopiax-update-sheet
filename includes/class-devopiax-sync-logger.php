<?php
/**
 * File logger with ISO-8601 timestamps and size-based rotation.
 *
 * Writes to wp-content/uploads/devopiax-sync/ by default. The directory is
 * protected with .htaccess + an index.html stub, and the file name contains a
 * site-specific key for servers that ignore .htaccess. The handle is
 * kept open for the lifetime of the request so a 50k-row sync performs one
 * fopen(), not 50k.
 *
 * @package Devopiax_Sync
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Devopiax_Sync_Logger
 */
class Devopiax_Sync_Logger {

	/**
	 * Maximum log size before rotation, in bytes (5 MB).
	 */
	const MAX_SIZE = 5242880;

	/**
	 * Number of bytes exposed to the admin log viewer (20 KB).
	 */
	const TAIL_BYTES = 20480;

	/**
	 * Log file name before 1.2.1, when it was the same on every site.
	 */
	const LEGACY_FILENAME = 'devopiax-sync.log';

	/**
	 * Singleton instance.
	 *
	 * @var Devopiax_Sync_Logger|null
	 */
	protected static $instance = null;

	/**
	 * Open file handle, lazily created.
	 *
	 * @var resource|null
	 */
	protected $handle = null;

	/**
	 * Approximate size of the open log file, in bytes.
	 *
	 * @var int
	 */
	protected $written = 0;

	/**
	 * Absolute path to the log file, or '' when there is nowhere to write it.
	 *
	 * @var string
	 */
	protected $path = '';

	/**
	 * Severity ranking used to honour the configured log level.
	 *
	 * @var array
	 */
	protected $levels = array(
		'debug' => 10,
		'info'  => 20,
		'error' => 30,
	);

	/**
	 * Retrieve the singleton instance.
	 *
	 * @return Devopiax_Sync_Logger
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Constructor. Resolves the log path.
	 */
	protected function __construct() {
		$this->path = $this->resolve_path();
	}

	/**
	 * Close the handle when the object is destroyed.
	 */
	public function __destruct() {
		$this->close();
	}

	/**
	 * Resolve the absolute log path.
	 *
	 * Without a usable uploads directory nothing is written: the plugin's own
	 * folder is no alternative, because every update replaces it.
	 *
	 * @return string Empty when there is nowhere to write.
	 */
	protected function resolve_path() {
		$uploads = wp_upload_dir( null, false );

		// 'error' is always set; it is false when all is well.
		if ( ! empty( $uploads['basedir'] ) && empty( $uploads['error'] ) ) {
			$dir = trailingslashit( $uploads['basedir'] ) . 'devopiax-sync';
		} else {
			$dir = '';
		}

		/**
		 * Filter the directory the log file is written to.
		 *
		 * @since 1.0.0
		 *
		 * @param string $dir Absolute directory path, no trailing slash. Empty when
		 *                    the uploads directory is unavailable.
		 */
		$dir = (string) apply_filters( 'devopiax_sync_log_dir', $dir );

		if ( '' === $dir ) {
			return '';
		}

		// Not every web server honours .htaccess, so the name must not be guessable.
		$key = substr( hash_hmac( 'sha256', 'devopiax-sync-log', wp_salt( 'auth' ) ), 0, 20 );

		return trailingslashit( $dir ) . 'devopiax-sync-' . $key . '.log';
	}

	/**
	 * Absolute path to the log file.
	 *
	 * @return string
	 */
	public function get_path() {
		return $this->path;
	}

	/**
	 * Create and harden the log directory.
	 *
	 * @return bool True when the directory exists and is writable.
	 */
	public function prepare_directory() {
		if ( '' === $this->path ) {
			return false;
		}

		$dir = dirname( $this->path );

		if ( ! file_exists( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return false;
		}

		// Deny direct HTTP access on Apache; the index stub covers directory listing elsewhere.
		$htaccess = trailingslashit( $dir ) . '.htaccess';
		if ( ! file_exists( $htaccess ) ) {
			$rules = "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n"
				. "<IfModule !mod_authz_core.c>\n\tOrder Deny,Allow\n\tDeny from all\n</IfModule>\n";
			@file_put_contents( $htaccess, $rules ); // phpcs:ignore
		}

		$index = trailingslashit( $dir ) . 'index.html';
		if ( ! file_exists( $index ) ) {
			@file_put_contents( $index, '' ); // phpcs:ignore
		}

		$this->move_legacy_file( $dir );

		return wp_is_writable( $dir );
	}

	/**
	 * Move the log of an earlier version to its new name.
	 *
	 * @param string $dir Absolute path of the log directory.
	 *
	 * @return void
	 */
	protected function move_legacy_file( $dir ) {
		$legacy = trailingslashit( $dir ) . self::LEGACY_FILENAME;

		if ( ! file_exists( $legacy ) ) {
			return;
		}

		if ( file_exists( $this->path ) ) {
			wp_delete_file( $legacy );
		} else {
			@rename( $legacy, $this->path ); // phpcs:ignore
		}
	}

	/**
	 * Open the log handle, rotating first when the file is oversized.
	 *
	 * @return resource|false
	 */
	protected function get_handle() {
		if ( is_resource( $this->handle ) ) {
			return $this->handle;
		}

		if ( ! $this->prepare_directory() ) {
			return false;
		}

		$this->maybe_rotate();

		$handle = @fopen( $this->path, 'a' ); // phpcs:ignore

		if ( false === $handle ) {
			return false;
		}

		$this->handle  = $handle;
		$this->written = $this->size();

		return $this->handle;
	}

	/**
	 * Close the log handle.
	 *
	 * @return void
	 */
	public function close() {
		if ( is_resource( $this->handle ) ) {
			fclose( $this->handle ); // phpcs:ignore
			$this->handle = null;
		}
	}

	/**
	 * Truncate the log when it exceeds MAX_SIZE.
	 *
	 * A hard truncate (rather than a rolling archive) keeps disk usage bounded
	 * and predictable on shared hosting.
	 *
	 * @return bool True when a rotation occurred.
	 */
	public function maybe_rotate() {
		if ( ! file_exists( $this->path ) ) {
			return false;
		}

		clearstatcache( true, $this->path );

		if ( filesize( $this->path ) <= self::MAX_SIZE ) {
			return false;
		}

		$this->close();

		$stamp = gmdate( 'c' );
		@file_put_contents( // phpcs:ignore
			$this->path,
			'[' . $stamp . '] [INFO] Log rotated: previous file exceeded ' . size_format( self::MAX_SIZE ) . '.' . PHP_EOL
		);

		return true;
	}

	/**
	 * Write a line to the log.
	 *
	 * @param string $message Message body.
	 * @param string $level   debug|info|error.
	 *
	 * @return void
	 */
	public function log( $message, $level = 'info' ) {
		$level     = isset( $this->levels[ $level ] ) ? $level : 'info';
		$threshold = Devopiax_Sync_Settings::get( 'log_level', 'info' );
		$threshold = isset( $this->levels[ $threshold ] ) ? $threshold : 'info';

		if ( $this->levels[ $level ] < $this->levels[ $threshold ] ) {
			return;
		}

		/**
		 * Fires for every log line, before it is written.
		 *
		 * Useful for shipping events to an external aggregator.
		 *
		 * @since 1.0.0
		 *
		 * @param string $message Message body.
		 * @param string $level   Severity.
		 */
		do_action( 'devopiax_sync_log', $message, $level );

		$handle = $this->get_handle();

		if ( false === $handle ) {
			return;
		}

		$line = sprintf(
			'[%1$s] [%2$s] %3$s%4$s',
			gmdate( 'c' ),
			strtoupper( $level ),
			is_scalar( $message ) ? (string) $message : wp_json_encode( $message ),
			PHP_EOL
		);

		$this->written += (int) fwrite( $handle, $line ); // phpcs:ignore

		// A single long run can outgrow the limit too: closing makes the next line rotate.
		if ( $this->written > self::MAX_SIZE ) {
			$this->close();
		}
	}

	/**
	 * Log a debug message.
	 *
	 * @param string $message Message body.
	 *
	 * @return void
	 */
	public function debug( $message ) {
		$this->log( $message, 'debug' );
	}

	/**
	 * Log an informational message.
	 *
	 * @param string $message Message body.
	 *
	 * @return void
	 */
	public function info( $message ) {
		$this->log( $message, 'info' );
	}

	/**
	 * Log an error message.
	 *
	 * @param string $message Message body.
	 *
	 * @return void
	 */
	public function error( $message ) {
		$this->log( $message, 'error' );
	}

	/**
	 * Read the tail of the log file.
	 *
	 * Seeks to the last N bytes rather than reading the whole file, so a 5 MB
	 * log costs the same as an empty one.
	 *
	 * @param int $bytes Number of trailing bytes to read.
	 *
	 * @return string
	 */
	public function tail( $bytes = self::TAIL_BYTES ) {
		if ( ! file_exists( $this->path ) ) {
			return '';
		}

		$bytes = max( 1024, absint( $bytes ) );
		$size  = filesize( $this->path );

		$handle = @fopen( $this->path, 'r' ); // phpcs:ignore

		if ( false === $handle ) {
			return '';
		}

		if ( $size > $bytes ) {
			fseek( $handle, $size - $bytes );
			// Discard the first (likely partial) line.
			fgets( $handle );
		}

		$contents = stream_get_contents( $handle );
		fclose( $handle ); // phpcs:ignore

		return false === $contents ? '' : $contents;
	}

	/**
	 * Current log file size in bytes.
	 *
	 * @return int
	 */
	public function size() {
		if ( ! file_exists( $this->path ) ) {
			return 0;
		}

		clearstatcache( true, $this->path );

		return (int) filesize( $this->path );
	}

	/**
	 * Empty the log file.
	 *
	 * @return bool
	 */
	public function clear() {
		$this->close();

		if ( ! $this->prepare_directory() ) {
			return false;
		}

		$written = @file_put_contents( // phpcs:ignore
			$this->path,
			'[' . gmdate( 'c' ) . '] [INFO] Log cleared.' . PHP_EOL
		);

		return false !== $written;
	}
}
