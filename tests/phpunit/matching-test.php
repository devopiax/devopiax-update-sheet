<?php
/**
 * Which product a row belongs to, and that no row ever creates one.
 *
 * @package Devopiax_Sync
 */

/**
 * Matching tests.
 */
class Devopiax_Sync_Matching_Test extends Devopiax_Sync_Test_Case {

	/**
	 * A row matches by ID.
	 */
	public function test_matches_by_id() {
		$id    = $this->product( 'A-1' );
		$other = $this->product( 'A-2' );

		$stats = $this->sync( array( array( 'id', 'regular_price' ), array( $id, '25' ) ) );

		$this->assert_counts( 1, 0, $stats );
		$this->assertSame( '25', $this->stored( $id )->get_regular_price() );
		$this->assertSame( '10', $this->stored( $other )->get_regular_price() );
	}

	/**
	 * A row matches by SKU.
	 */
	public function test_matches_by_sku() {
		$id    = $this->product( 'A-1' );
		$other = $this->product( 'A-2' );

		$stats = $this->sync( array( array( 'sku', 'regular_price' ), array( 'A-1', '25' ) ) );

		$this->assert_counts( 1, 0, $stats );
		$this->assertSame( '25', $this->stored( $id )->get_regular_price() );
		$this->assertSame( '10', $this->stored( $other )->get_regular_price() );
	}

	/**
	 * The ID wins when ID and SKU point at different products.
	 */
	public function test_id_takes_precedence_over_sku() {
		$by_id  = $this->product( 'A-1' );
		$by_sku = $this->product( 'A-2' );

		$this->sync( array( array( 'id', 'sku', 'regular_price' ), array( $by_id, 'A-2', '25' ) ) );

		$this->assertSame( '25', $this->stored( $by_id )->get_regular_price() );
		$this->assertSame( '10', $this->stored( $by_sku )->get_regular_price() );
		$this->assertSame( 'A-1', $this->stored( $by_id )->get_sku() );
	}

	/**
	 * The SKU is used when the ID matches nothing.
	 */
	public function test_falls_back_to_sku_when_the_id_is_unknown() {
		$id = $this->product( 'A-1' );

		$stats = $this->sync( array( array( 'id', 'sku', 'regular_price' ), array( '99999999', 'A-1', '25' ) ) );

		$this->assert_counts( 1, 0, $stats );
		$this->assertSame( '25', $this->stored( $id )->get_regular_price() );
	}

	/**
	 * A variation matches by its own SKU, and its parent stays as it was.
	 */
	public function test_matches_a_variation_by_sku() {
		$parent = new WC_Product_Variable();
		$parent->set_props(
			array(
				'name' => 'Parent',
				'sku'  => 'P-1',
			)
		);
		$parent_id = $parent->save();

		$variation = new WC_Product_Variation();
		$variation->set_props(
			array(
				'parent_id'     => $parent_id,
				'sku'           => 'P-1-RED',
				'regular_price' => '10',
			)
		);
		$variation_id = $variation->save();

		$stats = $this->sync( array( array( 'sku', 'regular_price' ), array( 'P-1-RED', '25' ) ) );

		$this->assert_counts( 1, 0, $stats );
		$this->assertSame( '25', $this->stored( $variation_id )->get_regular_price() );
		$this->assertSame( 'Parent', $this->stored( $parent_id )->get_name() );
	}

	/**
	 * Column names come from the settings and ignore case.
	 */
	public function test_uses_the_configured_column_names() {
		$id = $this->product( 'A-1' );
		$this->settings(
			array(
				'map_sku'           => 'Item Code',
				'map_regular_price' => 'Price',
			)
		);

		$this->sync( array( array( 'ITEM CODE', 'price' ), array( 'A-1', '25' ) ) );

		$this->assertSame( '25', $this->stored( $id )->get_regular_price() );
	}

	/**
	 * The ID of a page or post is never written to.
	 */
	public function test_ignores_the_id_of_another_post_type() {
		$page = wp_insert_post(
			array(
				'post_type'   => 'page',
				'post_title'  => 'A page',
				'post_status' => 'publish',
			)
		);

		$stats = $this->sync( array( array( 'id', 'name' ), array( $page, 'Changed' ) ) );
		$title = get_post( $page )->post_title;
		wp_delete_post( $page, true );

		$this->assert_counts( 0, 1, $stats );
		$this->assertSame( 'A page', $title );
	}

	/**
	 * Products in the trash are left alone.
	 */
	public function test_ignores_trashed_products() {
		$id = $this->product( 'A-1' );
		wp_trash_post( $id );

		$stats = $this->sync(
			array(
				array( 'id', 'sku', 'regular_price', 'status' ),
				array( $id, '', '25', 'publish' ),
				array( '', 'A-1', '25', 'publish' ),
			)
		);

		$this->assert_counts( 0, 2, $stats );
		$this->assertSame( 'trash', $this->stored( $id )->get_status() );
		$this->assertSame( '10', $this->stored( $id )->get_regular_price() );
	}

	/**
	 * Unknown rows are skipped, known rows beside them are still updated, and
	 * the store holds exactly the same products afterwards.
	 */
	public function test_never_creates_products() {
		$id     = $this->product( 'A-1' );
		$before = $this->product_ids();

		$stats = $this->sync(
			array(
				array( 'id', 'sku', 'name', 'regular_price', 'stock_quantity', 'status' ),
				array( '', 'NEW-1', 'New product', '5', '10', 'publish' ),
				array( '99999999', '', 'New product', '5', '10', 'publish' ),
				array( '99999999', 'NEW-2', 'New product', '5', '10', 'publish' ),
				array( '', '', 'New product', '5', '10', 'publish' ),
				array( '', 'A-1', 'Known product', '25', '10', 'publish' ),
			)
		);

		$this->assertSame( 5, $stats['rows'] );
		$this->assert_counts( 1, 4, $stats );
		$this->assertSame( $before, $this->product_ids() );
		$this->assertSame( 'Known product', $this->stored( $id )->get_name() );
	}

	/**
	 * An empty store stays empty.
	 */
	public function test_never_creates_products_in_an_empty_store() {
		$stats = $this->sync( array( array( 'sku', 'name', 'regular_price' ), array( 'NEW-1', 'New product', '5' ) ) );

		$this->assert_counts( 0, 1, $stats );
		$this->assertSame( array(), $this->product_ids() );
	}

	/**
	 * Rows are matched across batch borders too.
	 */
	public function test_matches_rows_in_every_batch() {
		$rows = array( array( 'sku', 'regular_price' ) );
		$ids  = array();

		for ( $i = 1; $i <= 5; $i++ ) {
			$ids[]  = $this->product( 'B-' . $i );
			$rows[] = array( 'B-' . $i, (string) ( 20 + $i ) );
		}

		$small = static function () {
			return 2;
		};
		add_filter( 'devopiax_sync_batch_size', $small );
		$stats = $this->sync( $rows );
		remove_filter( 'devopiax_sync_batch_size', $small );

		$this->assert_counts( 5, 0, $stats );

		foreach ( $ids as $index => $id ) {
			$this->assertSame( (string) ( 21 + $index ), $this->stored( $id )->get_regular_price() );
		}
	}
}
