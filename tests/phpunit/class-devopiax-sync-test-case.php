<?php
/**
 * Shared helpers for the sync tests.
 *
 * @package Devopiax_Sync
 */

use PHPUnit\Framework\TestCase;

/**
 * Base class: every test starts with an empty store and default settings.
 */
abstract class Devopiax_Sync_Test_Case extends TestCase {

	/**
	 * Webhook token configured for every test.
	 */
	const TOKEN = 'test-token-0123456789abcdef';

	/**
	 * Empty the store and reset the plugin.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		global $wpdb;

		parent::setUp();

		$ids = $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type IN ( 'product_variation', 'product' ) ORDER BY post_type DESC" );

		foreach ( $ids as $id ) {
			wp_delete_post( $id, true );
		}

		$wpdb->query( "DELETE FROM {$wpdb->prefix}wc_product_meta_lookup" );
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%devopiax_sync_auth_fail_%' OR option_name LIKE '%transient%doing_cron'" );
		wp_cache_flush();

		Devopiax_Sync_Engine::instance()->release_lock();
		delete_option( Devopiax_Sync_Settings::STATS_KEY );
		delete_option( Devopiax_Sync_Settings::OPTION_KEY );
		Devopiax_Sync_Settings::flush_cache();

		$this->settings(
			array(
				'csv_url'    => $this->feed_url(),
				'rest_token' => self::TOKEN,
			)
		);
		Devopiax_Sync_Cron::clear_schedules();
	}

	/**
	 * Change plugin settings.
	 *
	 * @param array $values Setting key => value.
	 *
	 * @return void
	 */
	protected function settings( array $values ) {
		Devopiax_Sync_Settings::save( $values );
	}

	/**
	 * Address the feed is downloaded from.
	 *
	 * @param string $name File name.
	 *
	 * @return string
	 */
	protected function feed_url( $name = 'feed.csv' ) {
		return DEVOPIAX_SYNC_TEST_FEED_URL . '/' . $name;
	}

	/**
	 * Publish a feed on the test web server.
	 *
	 * @param array  $rows Header row followed by data rows.
	 * @param string $name File name.
	 *
	 * @return void
	 */
	protected function feed( array $rows, $name = 'feed.csv' ) {
		$handle = fopen( DEVOPIAX_SYNC_TEST_FEED_DIR . '/' . $name, 'w' );

		foreach ( $rows as $row ) {
			fputcsv( $handle, $row, ',', '"', '' );
		}

		fclose( $handle );
	}

	/**
	 * Create a published simple product: price 10, five in stock.
	 *
	 * @param string $sku   SKU.
	 * @param array  $props Properties to override.
	 *
	 * @return int Product ID.
	 */
	protected function product( $sku, array $props = array() ) {
		$product = new WC_Product_Simple();
		$product->set_props(
			array_merge(
				array(
					'name'           => 'Original name',
					'description'    => 'Original description',
					'sku'            => $sku,
					'regular_price'  => '10',
					'manage_stock'   => true,
					'stock_quantity' => 5,
					'status'         => 'publish',
				),
				$props
			)
		);

		return $product->save();
	}

	/**
	 * Read a product as it is stored now, whichever process wrote it.
	 *
	 * @param int $id Product ID.
	 *
	 * @return WC_Product
	 */
	protected function stored( $id ) {
		wp_cache_flush();

		return wc_get_product( $id );
	}

	/**
	 * Publish a feed and synchronise it in this process.
	 *
	 * @param array $rows Header row followed by data rows.
	 * @param array $args Run arguments.
	 *
	 * @return array Run statistics.
	 */
	protected function sync( array $rows, array $args = array() ) {
		$this->feed( $rows );

		$stats = Devopiax_Sync_Engine::instance()->run( $args );

		$this->assertIsArray( $stats, is_wp_error( $stats ) ? $stats->get_error_message() : '' );

		return $stats;
	}

	/**
	 * Check the result counters of a run.
	 *
	 * @param int   $updated Expected updated rows.
	 * @param int   $skipped Expected skipped rows.
	 * @param array $stats   Run statistics.
	 *
	 * @return void
	 */
	protected function assert_counts( $updated, $skipped, array $stats ) {
		$this->assertSame(
			array(
				'updated' => $updated,
				'skipped' => $skipped,
				'failed'  => 0,
			),
			array(
				'updated' => $stats['updated'],
				'skipped' => $stats['skipped'],
				'failed'  => $stats['failed'],
			)
		);
	}

	/**
	 * Every product and variation in the database, whatever its status.
	 *
	 * @return int[]
	 */
	protected function product_ids() {
		global $wpdb;

		return array_map( 'intval', $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type IN ( 'product', 'product_variation' ) ORDER BY ID" ) );
	}

	/**
	 * Statistics of the last run, whichever process ran it.
	 *
	 * @return array
	 */
	protected function last_run() {
		wp_cache_flush();

		return Devopiax_Sync_Settings::get_last_run();
	}

	/**
	 * Send a real HTTP request to the site.
	 *
	 * @param string $method HTTP method.
	 * @param string $path   Path and query.
	 * @param array  $args   Extra request arguments.
	 *
	 * @return array{int, mixed} Status code and decoded JSON body.
	 */
	protected function http( $method, $path, array $args = array() ) {
		$response = wp_remote_request(
			home_url( $path ),
			array_merge(
				array(
					'method'  => $method,
					'timeout' => 60,
				),
				$args
			)
		);

		$this->assertFalse( is_wp_error( $response ), is_wp_error( $response ) ? $response->get_error_message() : '' );

		return array(
			wp_remote_retrieve_response_code( $response ),
			json_decode( wp_remote_retrieve_body( $response ), true ),
		);
	}
}
