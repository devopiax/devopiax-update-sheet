<?php
/**
 * Settings storage, defaults and sanitisation.
 *
 * All configuration lives in a single serialised option so reads cost exactly
 * one autoloaded row and writes are atomic.
 *
 * @package Devopiax_Sync
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Devopiax_Sync_Settings
 */
class Devopiax_Sync_Settings {

	/**
	 * Option key holding the settings array.
	 *
	 * @var string
	 */
	const OPTION_KEY = 'devopiax_sync_settings';

	/**
	 * Option key holding the statistics of the last completed run.
	 *
	 * @var string
	 */
	const STATS_KEY = 'devopiax_sync_last_run';

	/**
	 * Runtime cache of the resolved settings array.
	 *
	 * @var array|null
	 */
	protected static $cache = null;

	/**
	 * Canonical default configuration.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			// Source.
			'csv_url'                  => '',
			'csv_delimiter'            => ',',
			'csv_enclosure'            => '"',
			'request_timeout'          => 60,

			// Scheduling.
			'interval_minutes'         => 0, // 0 disables WP-Cron entirely.

			// Security.
			'rest_token'               => '',

			// Behaviour.
			'bump_timestamps'          => 'yes',
			'update_name'              => 'yes',
			'update_description'       => 'yes',
			'update_prices'            => 'yes',
			'update_stock'             => 'yes',
			'update_status'            => 'yes',
			'skip_unchanged'           => 'no',
			'log_level'                => 'info', // debug|info|error.

			// Column mapping: canonical field => CSV header name.
			'map_id'                   => 'id',
			'map_sku'                  => 'sku',
			'map_name'                 => 'name',
			'map_regular_price'        => 'regular_price',
			'map_sale_price'           => 'sale_price',
			'map_stock_quantity'       => 'stock_quantity',
			'map_stock_status'         => 'stock_status',
			'map_manage_stock'         => 'manage_stock',
			'map_status'               => 'status',
			'map_description'          => 'description',

			// Housekeeping.
			'delete_data_on_uninstall' => 'no',
		);
	}

	/**
	 * Retrieve the full settings array, merged over defaults.
	 *
	 * @return array
	 */
	public static function all() {
		if ( null === self::$cache ) {
			$stored = get_option( self::OPTION_KEY, array() );
			$stored = is_array( $stored ) ? $stored : array();

			/**
			 * Filter the resolved plugin settings.
			 *
			 * @since 1.0.0
			 *
			 * @param array $settings Settings merged over defaults.
			 */
			self::$cache = apply_filters( 'devopiax_sync_settings', wp_parse_args( $stored, self::defaults() ) );
		}

		return self::$cache;
	}

	/**
	 * Retrieve a single setting.
	 *
	 * @param string $key           Setting key.
	 * @param mixed  $default_value Fallback when the key is unknown.
	 *
	 * @return mixed
	 */
	public static function get( $key, $default_value = null ) {
		$settings = self::all();

		if ( array_key_exists( $key, $settings ) ) {
			return $settings[ $key ];
		}

		return $default_value;
	}

	/**
	 * Convenience boolean accessor for 'yes'/'no' settings.
	 *
	 * @param string $key Setting key.
	 *
	 * @return bool
	 */
	public static function is_enabled( $key ) {
		return 'yes' === self::get( $key, 'no' );
	}

	/**
	 * Persist a sanitised settings array.
	 *
	 * @param array $values Raw values (typically $_POST).
	 *
	 * @return array The sanitised array that was stored.
	 */
	public static function save( array $values ) {
		$clean = self::sanitize( $values );

		update_option( self::OPTION_KEY, $clean, true );
		self::$cache = null;

		return $clean;
	}

	/**
	 * Sanitise a raw settings payload against the schema.
	 *
	 * Unknown keys are discarded; missing keys fall back to the stored value so
	 * partial updates (e.g. a single tab's form) never wipe other settings.
	 *
	 * @param array $values Raw values.
	 *
	 * @return array
	 */
	public static function sanitize( array $values ) {
		$current  = self::all();
		$defaults = self::defaults();
		$clean    = $current;

		$booleans = array(
			'bump_timestamps',
			'update_name',
			'update_description',
			'update_prices',
			'update_stock',
			'update_status',
			'skip_unchanged',
			'delete_data_on_uninstall',
		);

		foreach ( $defaults as $key => $default ) {
			if ( ! array_key_exists( $key, $values ) ) {
				continue;
			}

			$raw = $values[ $key ];

			if ( in_array( $key, $booleans, true ) ) {
				$clean[ $key ] = ( '1' === (string) $raw || 'yes' === $raw || true === $raw ) ? 'yes' : 'no';
				continue;
			}

			switch ( $key ) {
				case 'csv_url':
					$raw           = trim( (string) $raw );
					$clean[ $key ] = '' === $raw ? '' : esc_url_raw( $raw );
					break;

				case 'interval_minutes':
					$clean[ $key ] = max( 0, absint( $raw ) );
					break;

				case 'request_timeout':
					$clean[ $key ] = min( 600, max( 5, absint( $raw ) ) );
					break;

				case 'csv_delimiter':
				case 'csv_enclosure':
					$raw           = (string) $raw;
					$clean[ $key ] = '' === $raw ? $default : substr( $raw, 0, 1 );
					break;

				case 'rest_token':
					// Tokens are opaque: strip whitespace, keep the rest intact, cap the length.
					$token = substr( preg_replace( '/\s+/', '', sanitize_text_field( (string) $raw ) ), 0, 128 );

					// Reject weak manual tokens rather than leaving the webhook under-protected;
					// clearing the field entirely is still allowed, and disables the endpoint.
					if ( '' !== $token && strlen( $token ) < 20 ) {
						$token = isset( $current['rest_token'] ) ? (string) $current['rest_token'] : '';
					}

					$clean[ $key ] = $token;
					break;

				case 'log_level':
					$raw           = strtolower( sanitize_key( $raw ) );
					$clean[ $key ] = in_array( $raw, array( 'debug', 'info', 'error' ), true ) ? $raw : 'info';
					break;

				default:
					// Column mappings and anything else textual.
					$clean[ $key ] = sanitize_text_field( (string) $raw );
					break;
			}
		}

		return $clean;
	}

	/**
	 * Seed defaults on activation without clobbering an existing configuration.
	 *
	 * @return void
	 */
	public static function install_defaults() {
		$stored = get_option( self::OPTION_KEY, null );

		if ( ! is_array( $stored ) ) {
			$stored = array();
		}

		// Generate a REST token on first install so the endpoint is never open.
		if ( empty( $stored['rest_token'] ) ) {
			$stored['rest_token'] = self::generate_token();
		}

		update_option( self::OPTION_KEY, wp_parse_args( $stored, self::defaults() ), true );
		self::$cache = null;
	}

	/**
	 * Generate a cryptographically strong REST token.
	 *
	 * @return string 40 character hexadecimal string.
	 */
	public static function generate_token() {
		if ( function_exists( 'wp_generate_password' ) ) {
			return substr( hash( 'sha256', wp_generate_password( 64, true, true ) . microtime( true ) ), 0, 40 );
		}

		return substr( hash( 'sha256', uniqid( '', true ) ), 0, 40 );
	}

	/**
	 * Column mapping as canonical field => CSV header.
	 *
	 * @return array
	 */
	public static function column_map() {
		$settings = self::all();
		$map      = array();

		foreach ( $settings as $key => $value ) {
			if ( 0 === strpos( $key, 'map_' ) ) {
				$map[ substr( $key, 4 ) ] = strtolower( trim( (string) $value ) );
			}
		}

		/**
		 * Filter the CSV column mapping.
		 *
		 * @since 1.0.0
		 *
		 * @param array $map Canonical field => CSV header (lowercased).
		 */
		return apply_filters( 'devopiax_sync_column_map', $map );
	}

	/**
	 * Read the statistics of the last completed run.
	 *
	 * @return array
	 */
	public static function get_last_run() {
		$stats = get_option( self::STATS_KEY, array() );

		return wp_parse_args(
			is_array( $stats ) ? $stats : array(),
			array(
				'timestamp'  => 0,
				'duration'   => 0,
				'rows'       => 0,
				'updated'    => 0,
				'skipped'    => 0,
				'failed'     => 0,
				'source'     => '',
				'dry_run'    => false,
				'error'      => '',
			)
		);
	}

	/**
	 * Persist the statistics of a completed run.
	 *
	 * @param array $stats Run statistics.
	 *
	 * @return void
	 */
	public static function set_last_run( array $stats ) {
		update_option( self::STATS_KEY, $stats, false );
	}

	/**
	 * Reset the runtime cache. Useful in tests and long-running CLI processes.
	 *
	 * @return void
	 */
	public static function flush_cache() {
		self::$cache = null;
	}
}
