<?php
/**
 * Scheduled and webhook runs, over real HTTP.
 *
 * Both crashed in 1.1.3 with "Call to undefined function wp_tempnam()", because
 * WordPress loads that function only in the admin. They run in the web server's
 * own process here, so nothing the test tools load can hide such a crash.
 *
 * @package Devopiax_Sync
 */

/**
 * Trigger tests.
 */
class Devopiax_Sync_Triggers_Test extends Devopiax_Sync_Test_Case {

	/**
	 * Webhook path.
	 */
	const TRIGGER = '/index.php?rest_route=/devopiax-sync/v1/trigger';

	/**
	 * Request arguments carrying the right token.
	 *
	 * @param array $body Body parameters.
	 *
	 * @return array
	 */
	private function authorized( array $body = array() ) {
		return array(
			'headers' => array( 'X-Devopiax-Token' => self::TOKEN ),
			'body'    => $body,
		);
	}

	/**
	 * Make the scheduled event due and call wp-cron.php.
	 *
	 * @return void
	 */
	private function run_due_cron() {
		Devopiax_Sync_Cron::clear_schedules();
		wp_schedule_event( time() - 10, Devopiax_Sync_Cron::SCHEDULE, Devopiax_Sync_Cron::HOOK );
		$this->assertNotFalse( wp_next_scheduled( Devopiax_Sync_Cron::HOOK ), 'The event could not be scheduled.' );

		$this->http( 'GET', '/wp-cron.php?doing_wp_cron' );
	}

	/**
	 * A due scheduled event updates products, finishes and is scheduled again.
	 */
	public function test_scheduled_run_updates_products() {
		$id = $this->product( 'A-1' );
		$this->feed( array( array( 'sku', 'regular_price' ), array( 'A-1', '25' ) ) );
		$this->settings( array( 'interval_minutes' => 60 ) );

		$this->run_due_cron();

		$this->assertSame( '25', $this->stored( $id )->get_regular_price() );
		$this->assertSame( 'cron', $this->last_run()['source'] );
		$this->assertSame( '', $this->last_run()['error'] );
		$this->assertFalse( Devopiax_Sync_Engine::instance()->is_locked(), 'The run left its lock behind.' );
		$this->assertGreaterThan( time(), Devopiax_Sync_Cron::next_run() );
	}

	/**
	 * Scheduled runs never create products either.
	 */
	public function test_scheduled_run_never_creates_products() {
		$this->feed( array( array( 'sku', 'name' ), array( 'NEW-1', 'New product' ) ) );
		$this->settings( array( 'interval_minutes' => 60 ) );

		$this->run_due_cron();

		$this->assertSame( 'cron', $this->last_run()['source'] );
		$this->assertSame( 1, $this->last_run()['skipped'] );
		$this->assertSame( array(), $this->product_ids() );
	}

	/**
	 * An interval of zero removes the schedule.
	 */
	public function test_no_schedule_without_an_interval() {
		$this->settings( array( 'interval_minutes' => 60 ) );
		Devopiax_Sync_Cron::reschedule();
		$this->assertGreaterThan( time(), Devopiax_Sync_Cron::next_run() );

		$this->settings( array( 'interval_minutes' => 0 ) );
		Devopiax_Sync_Cron::ensure_scheduled();
		$this->assertSame( 0, Devopiax_Sync_Cron::next_run() );
	}

	/**
	 * A webhook call with the right token updates products and finishes.
	 */
	public function test_webhook_updates_products() {
		$id = $this->product( 'A-1' );
		$this->feed( array( array( 'sku', 'regular_price' ), array( 'A-1', '25' ), array( 'NEW-1', '5' ) ) );

		list( $status, $body ) = $this->http( 'POST', self::TRIGGER, $this->authorized() );

		$this->assertSame( 200, $status );
		$this->assertTrue( $body['success'] );
		$this->assertSame( 'rest', $body['stats']['source'] );
		$this->assert_counts( 1, 1, $body['stats'] );
		$this->assertSame( '25', $this->stored( $id )->get_regular_price() );
		$this->assertSame( array( $id ), $this->product_ids() );
		$this->assertFalse( Devopiax_Sync_Engine::instance()->is_locked(), 'The run left its lock behind.' );
	}

	/**
	 * The token is also accepted as a parameter.
	 */
	public function test_webhook_accepts_the_token_as_a_parameter() {
		$this->feed( array( array( 'sku', 'regular_price' ), array( 'A-1', '25' ) ) );

		list( $status ) = $this->http( 'POST', self::TRIGGER, array( 'body' => array( 'token' => self::TOKEN ) ) );

		$this->assertSame( 200, $status );
	}

	/**
	 * Without the right token nothing runs.
	 */
	public function test_webhook_rejects_a_missing_or_wrong_token() {
		$id = $this->product( 'A-1' );
		$this->feed( array( array( 'sku', 'regular_price' ), array( 'A-1', '25' ) ) );

		list( $missing ) = $this->http( 'POST', self::TRIGGER );
		list( $wrong )   = $this->http( 'POST', self::TRIGGER, array( 'headers' => array( 'X-Devopiax-Token' => 'wrong' ) ) );

		$this->assertSame( 403, $missing );
		$this->assertSame( 403, $wrong );
		$this->assertSame( '10', $this->stored( $id )->get_regular_price() );
		$this->assertSame( 0, $this->last_run()['timestamp'] );
	}

	/**
	 * With no token configured the webhook is closed, not open.
	 */
	public function test_webhook_is_closed_without_a_configured_token() {
		$this->settings( array( 'rest_token' => '' ) );

		list( $status, $body ) = $this->http( 'POST', self::TRIGGER, array( 'headers' => array( 'X-Devopiax-Token' => '' ) ) );

		$this->assertSame( 403, $status );
		$this->assertSame( 'devopiax_sync_no_token', $body['code'] );
	}

	/**
	 * A token alone cannot point the sync at another feed.
	 */
	public function test_webhook_ignores_another_feed_address() {
		$id = $this->product( 'A-1' );
		$this->feed( array( array( 'sku', 'regular_price' ), array( 'A-1', '25' ) ) );
		$this->feed( array( array( 'sku', 'regular_price' ), array( 'A-1', '1' ) ), 'other.csv' );

		$this->http( 'POST', self::TRIGGER, $this->authorized( array( 'url' => $this->feed_url( 'other.csv' ) ) ) );

		$this->assertSame( '25', $this->stored( $id )->get_regular_price() );
	}

	/**
	 * A webhook call during another run is refused, even when it asks to force.
	 */
	public function test_webhook_does_not_start_beside_a_running_sync() {
		global $wpdb;

		$id = $this->product( 'A-1' );
		$this->feed( array( array( 'sku', 'regular_price' ), array( 'A-1', '25' ) ) );
		$wpdb->insert(
			$wpdb->options,
			array(
				'option_name'  => DEVOPIAX_SYNC_LOCK_KEY,
				'option_value' => time() . '|' . time() . '|another-run',
			)
		);

		list( $status, $body ) = $this->http( 'POST', self::TRIGGER, $this->authorized( array( 'force' => '1' ) ) );

		$this->assertSame( 409, $status );
		$this->assertSame( 'devopiax_sync_locked', $body['code'] );
		$this->assertSame( '10', $this->stored( $id )->get_regular_price() );
		$this->assertTrue( Devopiax_Sync_Engine::instance()->is_locked(), 'The other run lost its lock.' );
	}

	/**
	 * A feed that cannot be downloaded is reported and does not block the next run.
	 */
	public function test_webhook_reports_a_missing_feed() {
		$this->settings( array( 'csv_url' => home_url( '/wp-content/no-such-feed.csv?key=secret' ) ) );

		list( $status, $body ) = $this->http( 'POST', self::TRIGGER, $this->authorized() );

		$this->assertSame( 500, $status );
		$this->assertSame( 'devopiax_sync_failed', $body['code'] );
		$this->assertNotSame( '', $this->last_run()['error'] );
		$this->assertStringNotContainsString( 'secret', wp_json_encode( $this->last_run() ) );
		$this->assertFalse( Devopiax_Sync_Engine::instance()->is_locked(), 'The run left its lock behind.' );
	}

	/**
	 * A file without an ID or SKU column is an error, not a successful run.
	 */
	public function test_webhook_reports_a_feed_without_id_and_sku() {
		$this->feed( array( array( 'title', 'price' ), array( 'Something', '5' ) ) );

		list( $status ) = $this->http( 'POST', self::TRIGGER, $this->authorized() );

		$this->assertSame( 500, $status );
		$this->assertStringContainsString( 'title, price', $this->last_run()['error'] );
	}
}
