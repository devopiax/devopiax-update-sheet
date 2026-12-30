<?php
/**
 * What a matched row changes, and what it leaves alone.
 *
 * @package Devopiax_Sync
 */

/**
 * Field update tests.
 */
class Devopiax_Sync_Updates_Test extends Devopiax_Sync_Test_Case {

	/**
	 * Regular and sale price are written, and the sale price is what customers pay.
	 */
	public function test_updates_prices() {
		$id = $this->product( 'A-1' );

		$this->sync( array( array( 'sku', 'regular_price', 'sale_price' ), array( 'A-1', '49.90', '39.90' ) ) );

		$product = $this->stored( $id );
		$this->assertEquals( 49.9, $product->get_regular_price() );
		$this->assertEquals( 39.9, $product->get_sale_price() );
		$this->assertEquals( 39.9, $product->get_price() );
	}

	/**
	 * An empty sale price ends the sale.
	 */
	public function test_empty_sale_price_ends_the_sale() {
		$id = $this->product( 'A-1', array( 'sale_price' => '8' ) );

		$this->sync( array( array( 'sku', 'sale_price' ), array( 'A-1', '' ) ) );

		$product = $this->stored( $id );
		$this->assertSame( '', $product->get_sale_price() );
		$this->assertEquals( 10, $product->get_price() );
	}

	/**
	 * A quantity is written.
	 */
	public function test_updates_stock_quantity() {
		$id = $this->product( 'A-1' );

		$this->sync( array( array( 'sku', 'stock_quantity' ), array( 'A-1', '120' ) ) );

		$this->assertEquals( 120, $this->stored( $id )->get_stock_quantity() );
		$this->assertSame( 'instock', $this->stored( $id )->get_stock_status() );
	}

	/**
	 * A quantity of zero is a real value: the product is sold out.
	 */
	public function test_zero_quantity_means_out_of_stock() {
		$id = $this->product( 'A-1' );

		$this->sync( array( array( 'sku', 'stock_quantity' ), array( 'A-1', '0' ) ) );

		$this->assertEquals( 0, $this->stored( $id )->get_stock_quantity() );
		$this->assertSame( 'outofstock', $this->stored( $id )->get_stock_status() );
	}

	/**
	 * A quantity turns stock management on when it was off.
	 */
	public function test_quantity_turns_stock_management_on() {
		$id = $this->product(
			'A-1',
			array(
				'manage_stock'   => false,
				'stock_quantity' => null,
			)
		);

		$this->sync( array( array( 'sku', 'stock_quantity' ), array( 'A-1', '7' ) ) );

		$this->assertTrue( $this->stored( $id )->get_manage_stock() );
		$this->assertEquals( 7, $this->stored( $id )->get_stock_quantity() );
	}

	/**
	 * The stock status is written for a product without a managed quantity.
	 */
	public function test_updates_stock_status() {
		$id = $this->product(
			'A-1',
			array(
				'manage_stock'   => false,
				'stock_quantity' => null,
			)
		);

		$this->sync( array( array( 'sku', 'manage_stock', 'stock_status' ), array( 'A-1', 'no', 'Out of stock' ) ) );

		$this->assertFalse( $this->stored( $id )->get_manage_stock() );
		$this->assertSame( 'outofstock', $this->stored( $id )->get_stock_status() );
	}

	/**
	 * The name is written, without markup.
	 */
	public function test_updates_name() {
		$id = $this->product( 'A-1' );

		$this->sync( array( array( 'sku', 'name' ), array( 'A-1', '<b>Carbon</b> Widget' ) ) );

		$this->assertSame( 'Carbon Widget', $this->stored( $id )->get_name() );
	}

	/**
	 * The description keeps its line breaks and safe markup, but no scripts.
	 */
	public function test_updates_description() {
		$id = $this->product( 'A-1' );

		$this->sync( array( array( 'sku', 'description' ), array( 'A-1', "<p>Good, \"solid\"\nwidget.</p><script>x</script>" ) ) );

		$description = $this->stored( $id )->get_description();
		$this->assertStringContainsString( "<p>Good, \"solid\"\nwidget.</p>", $description );
		$this->assertStringNotContainsString( '<script', $description );
	}

	/**
	 * Status words from the feed and the status they give.
	 *
	 * @return array[]
	 */
	public function statuses() {
		return array(
			'draft'     => array( 'publish', 'draft', 'draft' ),
			'private'   => array( 'publish', 'private', 'private' ),
			'pending'   => array( 'publish', 'pending', 'pending' ),
			'published' => array( 'draft', 'Published', 'publish' ),
			'unknown'   => array( 'publish', 'whatever', 'publish' ),
		);
	}

	/**
	 * The status is written; an unknown word changes nothing.
	 *
	 * @dataProvider statuses
	 *
	 * @param string $before   Status before the run.
	 * @param string $cell     Status in the feed.
	 * @param string $expected Status after the run.
	 */
	public function test_updates_status( $before, $cell, $expected ) {
		$id = $this->product( 'A-1', array( 'status' => $before ) );

		$this->sync( array( array( 'sku', 'regular_price', 'status' ), array( 'A-1', '25', $cell ) ) );

		$this->assertSame( $expected, $this->stored( $id )->get_status() );
		$this->assertSame( '25', $this->stored( $id )->get_regular_price() );
	}

	/**
	 * Columns missing from the feed, and empty cells, keep the stored values.
	 */
	public function test_missing_and_empty_values_change_nothing_else() {
		$id = $this->product( 'A-1' );

		$this->sync(
			array(
				array( 'sku', 'name', 'regular_price', 'stock_quantity', 'status' ),
				array( 'A-1', '', '25', '', '' ),
			)
		);

		$product = $this->stored( $id );
		$this->assertSame( '25', $product->get_regular_price() );
		$this->assertSame( 'Original name', $product->get_name() );
		$this->assertSame( 'Original description', $product->get_description() );
		$this->assertEquals( 5, $product->get_stock_quantity() );
		$this->assertSame( 'publish', $product->get_status() );
	}

	/**
	 * Fields switched off in the settings are not written.
	 */
	public function test_disabled_fields_are_not_written() {
		$id = $this->product( 'A-1' );
		$this->settings(
			array(
				'update_name'        => 'no',
				'update_description' => 'no',
				'update_stock'       => 'no',
				'update_status'      => 'no',
			)
		);

		$this->sync(
			array(
				array( 'sku', 'name', 'description', 'regular_price', 'stock_quantity', 'status' ),
				array( 'A-1', 'Changed', 'Changed', '25', '99', 'draft' ),
			)
		);

		$product = $this->stored( $id );
		$this->assertSame( '25', $product->get_regular_price() );
		$this->assertSame( 'Original name', $product->get_name() );
		$this->assertSame( 'Original description', $product->get_description() );
		$this->assertEquals( 5, $product->get_stock_quantity() );
		$this->assertSame( 'publish', $product->get_status() );
	}

	/**
	 * With "skip unchanged" on, a second identical run writes nothing.
	 */
	public function test_skips_unchanged_products() {
		$this->product( 'A-1' );
		$this->settings( array( 'skip_unchanged' => 'yes' ) );

		$rows = array(
			array( 'sku', 'name', 'regular_price', 'stock_quantity', 'stock_status' ),
			array( 'A-1', 'Nuts & bolts', '25', '3', 'instock' ),
		);

		$this->assert_counts( 1, 0, $this->sync( $rows ) );
		$this->assert_counts( 0, 1, $this->sync( $rows ) );
	}

	/**
	 * A dry run reports the update without writing it.
	 */
	public function test_dry_run_writes_nothing() {
		$id = $this->product( 'A-1' );

		$stats = $this->sync( array( array( 'sku', 'regular_price' ), array( 'A-1', '25' ) ), array( 'dry_run' => true ) );

		$this->assert_counts( 1, 0, $stats );
		$this->assertSame( '10', $this->stored( $id )->get_regular_price() );
	}
}
