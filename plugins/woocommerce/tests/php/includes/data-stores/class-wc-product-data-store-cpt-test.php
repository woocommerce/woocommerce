<?php

use Automattic\WooCommerce\Enums\ProductStatus;
use Automattic\WooCommerce\Enums\ProductStockStatus;
use Automattic\WooCommerce\Internal\CostOfGoodsSold\CogsAwareUnitTestSuiteTrait;

/**
 * Class WC_Product_Data_Store_CPT_Test
 */
class WC_Product_Data_Store_CPT_Test extends WC_Unit_Test_Case {
	use CogsAwareUnitTestSuiteTrait;

	/**
	 * @testdox Variations should appear when searching for parent product's SKU.
	 */
	public function test_variation_searches_parent_sku() {
		$parent = new WC_Product_Variable();
		$parent->set_name( 'Blue widget' );
		$parent->set_sku( 'blue-widget-1' );
		$parent->save();

		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$variation->set_sku( '' );
		$variation->save();

		$data_store = WC_Data_Store::load( 'product' );

		// No variations should be found searching for just the parent.
		$results = $data_store->search_products( 'blue-widget-1', '', false, true );
		$this->assertContains( $parent->get_id(), $results );
		$this->assertNotContains( $variation->get_id(), $results );

		// Variation should be found when searching for it.
		$results = $data_store->search_products( 'blue-widget-1', '', true, true );
		$this->assertContains( $parent->get_id(), $results );
		$this->assertContains( $variation->get_id(), $results );

		$variation->set_sku( 'test-widget' );
		$variation->save();

		// Variations should be found when searching for their specific SKU.
		$results = $data_store->search_products( 'test-widget', '', true, true );
		$this->assertContains( $variation->get_id(), $results );
	}

	/**
	 * Create a simple product with the given name and status, for OR-term search tests.
	 *
	 * @param string $name   Product name.
	 * @param string $status Post status.
	 * @param array  $props  Extra product props, such as sku or description.
	 * @return WC_Product_Simple The saved product.
	 */
	private function create_search_test_product( string $name, string $status = 'publish', array $props = array() ): WC_Product_Simple {
		$product = new WC_Product_Simple();
		$product->set_name( $name );
		$product->set_status( $status );
		$product->set_regular_price( '10' );
		$product->set_props( $props );
		$product->save();

		return $product;
	}

	/**
	 * @testdox Search with an OR term should apply the exclude list to every OR group.
	 */
	public function test_search_products_or_term_applies_exclude(): void {
		$alpha = $this->create_search_test_product( 'Searchable alpha product' );
		$beta  = $this->create_search_test_product( 'Searchable beta product' );

		$data_store = WC_Data_Store::load( 'product' );
		$results    = $data_store->search_products( 'Searchable alpha product or Searchable beta product', '', false, true, null, null, array( $alpha->get_id() ) );

		$this->assertNotContains( $alpha->get_id(), $results, 'Excluded product matched by the first OR group should not be returned' );
		$this->assertContains( $beta->get_id(), $results, 'Non-excluded product should still be returned' );
	}

	/**
	 * @testdox Search with an OR term should apply the include list to every OR group.
	 */
	public function test_search_products_or_term_applies_include(): void {
		$alpha = $this->create_search_test_product( 'Searchable alpha product' );
		$beta  = $this->create_search_test_product( 'Searchable beta product' );

		$data_store = WC_Data_Store::load( 'product' );
		$results    = $data_store->search_products( 'Searchable alpha product or Searchable beta product', '', false, true, null, array( $beta->get_id() ) );

		$this->assertNotContains( $alpha->get_id(), $results, 'Product outside the include list matched by the first OR group should not be returned' );
		$this->assertContains( $beta->get_id(), $results, 'Included product should be returned' );
	}

	/**
	 * @testdox Search with an OR term should apply the status filter to every OR group.
	 */
	public function test_search_products_or_term_applies_status_filter(): void {
		$draft = $this->create_search_test_product( 'Searchable gamma product', 'draft' );
		$beta  = $this->create_search_test_product( 'Searchable beta product' );

		$data_store = WC_Data_Store::load( 'product' );
		$results    = $data_store->search_products( 'Searchable gamma product or Searchable beta product', '', false, false );

		$this->assertNotContains( $draft->get_id(), $results, 'Draft product matched by the first OR group should not be returned when searching published only' );
		$this->assertContains( $beta->get_id(), $results, 'Published product should be returned' );
	}

	/**
	 * @testdox Search with an OR term should apply the product type filter to every OR group.
	 */
	public function test_search_products_or_term_applies_type_filter(): void {
		$plain        = $this->create_search_test_product( 'Searchable alpha product' );
		$downloadable = $this->create_search_test_product( 'Searchable beta product' );
		$downloadable->set_downloadable( true );
		$downloadable->save();

		$data_store = WC_Data_Store::load( 'product' );
		$results    = $data_store->search_products( 'Searchable alpha product or Searchable beta product', 'downloadable', false, true );

		$this->assertNotContains( $plain->get_id(), $results, 'Non-downloadable product matched by the first OR group should not be returned for a downloadable search' );
		$this->assertContains( $downloadable->get_id(), $results, 'Downloadable product should be returned' );
	}

	/**
	 * @testdox Search with an OR term including variations should apply the type and status filters to every OR group.
	 */
	public function test_search_products_or_term_applies_filters_with_variations(): void {
		$plain = $this->create_search_test_product( 'Searchable alpha product' );

		$parent = new WC_Product_Variable();
		$parent->set_name( 'Searchable beta product' );
		$parent->save();

		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$variation->set_regular_price( '10' );
		$variation->set_downloadable( true );
		$variation->save();

		$data_store = WC_Data_Store::load( 'product' );
		$results    = $data_store->search_products( 'Searchable alpha product or Searchable beta product', 'downloadable', true, false );

		$this->assertNotContains( $plain->get_id(), $results, 'Non-downloadable product matched by the first OR group should not be returned for a downloadable variations search' );
		$this->assertContains( $variation->get_id(), $results, 'Downloadable variation matched by the second OR group should be returned' );
	}

	/**
	 * @testdox Search with an OR term should apply the post type constraint to every OR group.
	 */
	public function test_search_products_or_term_applies_post_type(): void {
		$alpha   = $this->create_search_test_product( 'Searchable alpha product' );
		$page_id = wp_insert_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_title'  => 'Searchable beta product page',
			)
		);

		$this->assertGreaterThan( 0, $page_id, 'Page fixture should have been created' );

		$data_store = WC_Data_Store::load( 'product' );
		$results    = $data_store->search_products( 'Searchable alpha product or Searchable beta product page', '', false, true );

		$this->assertNotContains( $page_id, $results, 'A page matched by the last OR group should not be returned from a product search' );
		$this->assertContains( $alpha->get_id(), $results, 'Product matched by the first OR group should be returned' );
	}

	/**
	 * @testdox Search with a three-group OR term should apply the status filter to the middle group.
	 */
	public function test_search_products_or_term_applies_status_filter_to_middle_group(): void {
		$alpha = $this->create_search_test_product( 'Searchable alpha product' );
		$draft = $this->create_search_test_product( 'Searchable gamma product', 'draft' );
		$beta  = $this->create_search_test_product( 'Searchable beta product' );

		$data_store = WC_Data_Store::load( 'product' );
		$results    = $data_store->search_products( 'Searchable alpha product or Searchable gamma product or Searchable beta product', '', false, false );

		$this->assertNotContains( $draft->get_id(), $results, 'Draft product matched by the middle OR group should not be returned when searching published only' );
		$this->assertContains( $alpha->get_id(), $results, 'Published product matched by the first OR group should be returned' );
		$this->assertContains( $beta->get_id(), $results, 'Published product matched by the last OR group should be returned' );
	}

	/**
	 * @testdox Search with an OR term without extra filters should return matches from every OR group.
	 */
	public function test_search_products_or_term_returns_all_groups(): void {
		$alpha = $this->create_search_test_product( 'Searchable alpha product' );
		$beta  = $this->create_search_test_product( 'Searchable beta product' );

		$data_store = WC_Data_Store::load( 'product' );
		$results    = $data_store->search_products( 'Searchable alpha product or Searchable beta product', '', false, true );

		$this->assertContains( $alpha->get_id(), $results, 'Product matched by the first OR group should be returned' );
		$this->assertContains( $beta->get_id(), $results, 'Product matched by the second OR group should be returned' );
	}

	/**
	 * @testdox Excluded variable products should not be re-added to search results by their matching variations.
	 */
	public function test_search_products_excludes_variable_products_with_matching_variations(): void {
		$parent = new WC_Product_Variable();
		$parent->set_name( 'Excludable variable product' );
		$parent->save();

		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$variation->save();

		$data_store = WC_Data_Store::load( 'product' );

		$results = $data_store->search_products( 'Excludable variable', '', true, true );
		$this->assertContains( $parent->get_id(), $results );
		$this->assertContains( $variation->get_id(), $results );

		$results = $data_store->search_products( 'Excludable variable', '', true, true, null, null, array( $parent->get_id() ) );
		$this->assertNotContains( $parent->get_id(), $results, 'An excluded parent must not be re-added through its matching variations' );
		$this->assertContains( $variation->get_id(), $results, 'Excluding a parent must not exclude its variations' );

		$results = $data_store->search_products( 'Excludable variable', '', true, true, null, null, array( $variation->get_id() ) );
		$this->assertNotContains( $variation->get_id(), $results, 'An excluded variation must not be returned' );
		$this->assertContains( $parent->get_id(), $results, 'Excluding a variation must not exclude its parent' );
	}

	/**
	 * @testdox Excluded products should not be re-added to search results when the search term is their numeric ID.
	 */
	public function test_search_products_excludes_numeric_term_matches() {
		$product = new WC_Product_Simple();
		$product->set_name( 'Numeric term widget' );
		$product->save();

		$data_store = WC_Data_Store::load( 'product' );

		$results = $data_store->search_products( (string) $product->get_id(), '', false, true );
		$this->assertContains( $product->get_id(), $results );

		$results = $data_store->search_products( (string) $product->get_id(), '', false, true, null, null, array( $product->get_id() ) );
		$this->assertNotContains( $product->get_id(), $results, 'An excluded product must not be re-added by the numeric term match' );
	}

	/**
	 * A numeric term appends both the searched ID and its parent, so the parent needs its own
	 * exclusion check. Searching a variation by ID is the case that exercises it, since a
	 * top-level product has no parent to re-add.
	 *
	 * @testdox Excluded parents should not be re-added when the search term is a variation's numeric ID.
	 */
	public function test_search_products_excludes_parent_for_numeric_variation_term() {
		$parent = new WC_Product_Variable();
		$parent->set_name( 'Numeric parent widget' );
		$parent->save();

		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$variation->save();

		$data_store = WC_Data_Store::load( 'product' );

		$results = $data_store->search_products( (string) $variation->get_id(), '', true, true );
		$this->assertContains( $variation->get_id(), $results );
		$this->assertContains( $parent->get_id(), $results, 'A numeric variation term should surface its parent' );

		$results = $data_store->search_products( (string) $variation->get_id(), '', true, true, null, null, array( $parent->get_id() ) );
		$this->assertNotContains( $parent->get_id(), $results, 'An excluded parent must not be re-added by a numeric variation term' );
		$this->assertContains( $variation->get_id(), $results, 'Excluding the parent must not drop the searched variation' );
	}

	/**
	 * absint() maps any non-numeric exclude value to 0, and 0 is the post_parent every top-level
	 * product carries. Zeros are filtered out of the exclusion list so that such input stays the
	 * no-op it has always been, rather than matching every top-level row.
	 *
	 * @testdox Exclude values that normalise to zero should leave search results untouched.
	 */
	public function test_search_products_ignores_zero_exclude_values() {
		$product = new WC_Product_Simple();
		$product->set_name( 'Zero exclude widget' );
		$product->save();

		$data_store = WC_Data_Store::load( 'product' );

		$baseline = $data_store->search_products( 'Zero exclude', '', true, true );
		$this->assertContains( $product->get_id(), $baseline );

		$zero_like = array(
			'integer zero'      => 0,
			'string zero'       => '0',
			'non-numeric value' => 'abc',
			'empty string'      => '',
		);

		foreach ( $zero_like as $label => $value ) {
			$results = $data_store->search_products( 'Zero exclude', '', true, true, null, null, array( $value ) );
			$this->assertEqualSets( $baseline, $results, "An exclude list holding a {$label} must not change the results" );
		}
	}

	/**
	 * @testdox Search should include private products for users who can read them but not edit them.
	 */
	public function test_search_products_includes_private_products_for_users_who_can_read_them(): void {
		$product = $this->create_search_test_product( 'Searchable private product', 'private' );
		$user_id = self::factory()->user->create( array( 'role' => 'customer' ) );
		wp_set_current_user( $user_id );

		$data_store = WC_Data_Store::load( 'product' );

		$this->assertNotContains( $product->get_id(), $data_store->search_products( 'Searchable private product', '', false, false ), 'Private product should not be returned to users who cannot read private products' );

		wp_get_current_user()->add_cap( 'read_private_products' );

		$this->assertTrue( current_user_can( 'read_private_products' ), 'The user under test should be able to read private products' );
		$this->assertFalse( current_user_can( 'edit_private_products' ), 'Granting read access should leave the user unable to edit private products' );

		$this->assertContains( $product->get_id(), $data_store->search_products( 'Searchable private product', '', false, false ), 'Private product should be returned to users who can read private products but not edit them' );
	}

	/**
	 * @testdox Limited search should keep SKU matches when more description-only matches sort ahead of them by title.
	 */
	public function test_search_products_limit_keeps_sku_matches_over_description_matches(): void {
		for ( $i = 1; $i <= 5; $i++ ) {
			$this->create_search_test_product(
				"Aaa Filler Card {$i}",
				'publish',
				array(
					'sku'         => "FILLER-{$i}",
					'description' => 'A greeting card featuring a rose motif.',
				)
			);
		}

		$parent = WC_Helper_Product::create_variation_product();
		$parent->set_name( 'Rose Oil' );
		$parent->set_sku( 'ROSO' );
		$parent->save();

		list( $exact_sku_variation_id, $prefix_sku_variation_id ) = $parent->get_children();

		$exact_sku_variation = wc_get_product( $exact_sku_variation_id );
		$exact_sku_variation->set_sku( 'ROS' );
		$exact_sku_variation->save();
		$prefix_sku_variation = wc_get_product( $prefix_sku_variation_id );
		$prefix_sku_variation->set_sku( 'ROS4' );
		$prefix_sku_variation->save();

		$results = WC_Data_Store::load( 'product' )->search_products( 'ROS', '', true, false, 5 );

		$this->assertContains( $parent->get_id(), $results, 'Variable product with a matching SKU should be returned' );
		$this->assertContains( $exact_sku_variation_id, $results, 'Variation with an exact SKU match should be returned' );
		$this->assertContains( $prefix_sku_variation_id, $results, 'Variation with a matching SKU prefix should be returned' );
	}

	/**
	 * @testdox Search should rank SKU matches, then title matches, ahead of description-only matches.
	 */
	public function test_search_products_ranks_results_by_relevance(): void {
		$products = array();
		foreach (
			array(
				'description' => array( 'Aaa bulb', 'BULB-1', 'Fits any lamp.' ),
				'contains'    => array( 'Floor lamp', 'FLOOR-1', '' ),
				'title_start' => array( 'Lamp shade', 'SHADE-1', '' ),
				'sku_start'   => array( 'Table light', 'LAMP-2', '' ),
				'sku_exact'   => array( 'Desk lamp', 'LAMP', '' ),
			) as $key => list( $name, $sku, $description )
		) {
			$products[ $key ] = $this->create_search_test_product(
				$name,
				'publish',
				array(
					'sku'         => $sku,
					'description' => $description,
				)
			)->get_id();
		}

		// Simple products report a parent ID of 0, which search_products() appends after the matches.
		$results = array_values( array_filter( WC_Data_Store::load( 'product' )->search_products( 'lamp', '', false, false ) ) );

		$this->assertSame(
			array( $products['sku_exact'], $products['sku_start'], $products['title_start'], $products['contains'], $products['description'] ),
			$results,
			'Results should be ordered by exact SKU, SKU prefix, title prefix, title match, then other matches'
		);
	}

	/**
	 * @testdox Search for $term should rank the exact SKU match ahead of title matches.
	 *
	 * @testWith ["\"lamp\"", "LAMP", "Lamp shade"]
	 *           ["AB+12", "AB+12", "AB 12 holder"]
	 *
	 * @param string $term             Search term, as typed.
	 * @param string $sku              SKU that exactly matches the term.
	 * @param string $title_match_name Name of a product that only matches by title.
	 */
	public function test_search_products_ranks_exact_sku_first_for_quoted_and_split_terms( string $term, string $sku, string $title_match_name ): void {
		$title_match = $this->create_search_test_product( $title_match_name );
		$exact_sku   = $this->create_search_test_product( 'Zzz item', 'publish', array( 'sku' => $sku ) );

		$results = WC_Data_Store::load( 'product' )->search_products( $term, '', false, false );

		$this->assertSame( array( $exact_sku->get_id(), $title_match->get_id() ), array_values( array_filter( $results ) ), 'The exact SKU match should rank first' );
	}

	/**
	 * @testdox Limited search should keep a GTIN match when a description-only match sorts ahead of it by title.
	 */
	public function test_search_products_limit_keeps_gtin_matches_over_description_matches(): void {
		$this->create_search_test_product( 'Aaa barcode list', 'publish', array( 'description' => 'Replaces 4006381333931.' ) );
		$product = $this->create_search_test_product( 'Pencil', 'publish', array( 'global_unique_id' => '4006381333931' ) );

		$results = WC_Data_Store::load( 'product' )->search_products( '4006381333931', '', false, false, 1 );

		$this->assertContains( $product->get_id(), $results, 'Product with an exact GTIN match should be returned' );
	}

	/**
	 * Ensure product rating counts are calculated correctly.
	 *
	 * @return void
	 */
	public function test_rating_counts_are_summed_correctly(): void {
		$product = WC_Helper_Product::create_simple_product(
			true,
			array( 'manage_stock' => true )
		);

		// Introduce an empty string as one of the values (to simulate bad or legacy data). Doing this through the
		// product model won't work, because of sanitization (the empty string will become 0).
		update_post_meta( $product->get_id(), '_wc_rating_count', array( 1, 2, 3, '', '4' ) );

		// We alter the manage stock property not as part of the test but as a way to ensure a lookup table update
		// takes place when we save (which won't happen if the product model doesn't know of any property changes).
		$product->set_manage_stock( false );

		// No type errors should be raised during this process, since in #41203 we discovered that a type error could be
		// raised from within WC_Product_Data_Store_CPT::get_data_for_lookup_table().
		$product->save();

		// Grab a fresh instance of the product (to avoid caching problems) and verify the rating count.
		$product = wc_get_product( $product->get_id() );
		$this->assertEquals( 10, $product->get_rating_count(), 'The product rating count is the expected value.' );
	}

	/**
	 * @testdox Saving an unpriced product stores NULL for min_price and max_price in the lookup table.
	 */
	public function test_get_data_for_lookup_table_normalizes_empty_price_to_null(): void {
		global $wpdb;

		// 1. Unpriced product (empty regular price).
		$unpriced_product = new WC_Product_Simple();
		$unpriced_product->set_name( 'Unpriced Product' );
		$unpriced_product->save();

		$unpriced_row = $wpdb->get_row(
			$wpdb->prepare( "SELECT min_price, max_price FROM {$wpdb->wc_product_meta_lookup} WHERE product_id = %d", $unpriced_product->get_id() ),
			ARRAY_A
		);
		$this->assertNull( $unpriced_row['min_price'], 'Unpriced product min_price should be NULL.' );
		$this->assertNull( $unpriced_row['max_price'], 'Unpriced product max_price should be NULL.' );

		// 2. Free product ($0 regular price).
		$free_product = new WC_Product_Simple();
		$free_product->set_name( 'Free Product' );
		$free_product->set_regular_price( 0 );
		$free_product->save();

		$free_row = $wpdb->get_row(
			$wpdb->prepare( "SELECT min_price, max_price FROM {$wpdb->wc_product_meta_lookup} WHERE product_id = %d", $free_product->get_id() ),
			ARRAY_A
		);
		$this->assertNotNull( $free_row['min_price'], 'Free product min_price should not be NULL.' );
		$this->assertNotNull( $free_row['max_price'], 'Free product max_price should not be NULL.' );
		$this->assertSame( 0.0, (float) $free_row['min_price'], 'Free product min_price should be 0.0.' );
		$this->assertSame( 0.0, (float) $free_row['max_price'], 'Free product max_price should be 0.0.' );

		// 3. Priced product.
		$priced_product = new WC_Product_Simple();
		$priced_product->set_name( 'Priced Product' );
		$priced_product->set_regular_price( 15.5 );
		$priced_product->save();

		$priced_row = $wpdb->get_row(
			$wpdb->prepare( "SELECT min_price, max_price FROM {$wpdb->wc_product_meta_lookup} WHERE product_id = %d", $priced_product->get_id() ),
			ARRAY_A
		);
		$this->assertSame( 15.5, (float) $priced_row['min_price'], 'Priced product min_price should match.' );
		$this->assertSame( 15.5, (float) $priced_row['max_price'], 'Priced product max_price should match.' );
	}

	/**
	 * Test that only one product is created with a unique SKU
	 * during concurrent requests and when request is initiated via REST API,
	 * and that the resulting error names the conflicting published product.
	 *
	 * @return void
	 */
	public function test_create_product_with_unique_sku_on_concurrent_requests() {
		// exception is only thrown during the REST API request.
		$_SERVER['REQUEST_URI'] = '/wp-json/wc/v3/products';

		$default_props = array(
			'name'          => 'Dummy Product',
			'regular_price' => 10,
			'price'         => 10,
			'sku'           => 'DUMMY SKU',
		);

		// Set props on both before either is saved, so neither exists in the
		// database yet when the SKU is assigned - the regular uniqueness check
		// (wc_product_has_unique_sku) can't catch this, only the DB-level lock
		// obtained during create() can, which is what this test targets.
		$product1 = new WC_Product_Simple();
		$product1->set_props( $default_props );

		$product2 = new WC_Product_Simple();
		$product2->set_props( $default_props );

		$product1->save();

		$this->expectException( 'Exception' );
		$this->expectExceptionMessage(
			sprintf(
				'The SKU (DUMMY SKU) is already in use by published product #%d. Use a different SKU.',
				$product1->get_id()
			)
		);

		$product2->save();
	}

	/**
	 * Test that creating a product with a SKU already held by a trashed
	 * product names the trashed product specifically, since the regular
	 * uniqueness check (wc_product_has_unique_sku) excludes trashed products
	 * and would otherwise let this conflict through with no explanation.
	 *
	 * @return void
	 */
	public function test_create_product_with_sku_conflicting_with_trashed_product() {
		$_SERVER['REQUEST_URI'] = '/wp-json/wc/v3/products';

		$trashed_product = new WC_Product_Simple();
		$trashed_product->set_props(
			array(
				'name'          => 'Trashed Product',
				'regular_price' => 10,
				'price'         => 10,
				'sku'           => 'TRASHED SKU',
			)
		);
		$trashed_product->save();
		wp_trash_post( $trashed_product->get_id() );

		$this->expectException( 'Exception' );
		$this->expectExceptionMessage(
			sprintf(
				'The SKU (TRASHED SKU) conflicts with product #%d, which is in the Trash. Use a different SKU, or restore or permanently delete that product to free it up.',
				$trashed_product->get_id()
			)
		);

		$new_product = new WC_Product_Simple();
		$new_product->set_props(
			array(
				'name'          => 'New Product',
				'regular_price' => 10,
				'price'         => 10,
				'sku'           => 'TRASHED SKU',
			)
		);
		$new_product->save();
	}

	/**
	 * Test that a concurrent-creation conflict with a draft product names it
	 * as a draft. Props are set on both before either is saved, same as the
	 * published-conflict test, since a draft is still caught by the regular
	 * uniqueness check once saved - only the race case reaches this code.
	 *
	 * @return void
	 */
	public function test_create_product_with_sku_conflicting_with_draft_product() {
		$_SERVER['REQUEST_URI'] = '/wp-json/wc/v3/products';

		$draft_product = new WC_Product_Simple();
		$draft_product->set_props(
			array(
				'name'          => 'Draft Product',
				'regular_price' => 10,
				'price'         => 10,
				'sku'           => 'DRAFT SKU',
				'status'        => 'draft',
			)
		);

		$conflicting_product = new WC_Product_Simple();
		$conflicting_product->set_props(
			array(
				'name'          => 'Conflicting Product',
				'regular_price' => 10,
				'price'         => 10,
				'sku'           => 'DRAFT SKU',
			)
		);

		$draft_product->save();

		$this->expectException( 'Exception' );
		$this->expectExceptionMessage(
			sprintf(
				'The SKU (DRAFT SKU) is already assigned to draft product #%d. Use a different SKU, or update the existing draft.',
				$draft_product->get_id()
			)
		);

		$conflicting_product->save();
	}

	/**
	 * Test that a status with no dedicated message - private here, but equally
	 * a scheduled product or a status added by an extension - still falls back
	 * to naming the conflicting product rather than saying nothing useful.
	 *
	 * @return void
	 */
	public function test_create_product_with_sku_conflicting_with_other_status_product() {
		$_SERVER['REQUEST_URI'] = '/wp-json/wc/v3/products';

		$private_product = new WC_Product_Simple();
		$private_product->set_props(
			array(
				'name'          => 'Private Product',
				'regular_price' => 10,
				'price'         => 10,
				'sku'           => 'PRIVATE SKU',
				'status'        => 'private',
			)
		);

		$conflicting_product = new WC_Product_Simple();
		$conflicting_product->set_props(
			array(
				'name'          => 'Conflicting Product',
				'regular_price' => 10,
				'price'         => 10,
				'sku'           => 'PRIVATE SKU',
			)
		);

		$private_product->save();

		$this->expectException( 'Exception' );
		$this->expectExceptionMessage(
			sprintf(
				'The SKU (PRIVATE SKU) is already in use by product #%d. Use a different SKU.',
				$private_product->get_id()
			)
		);

		$conflicting_product->save();
	}

	/**
	 * @testDox Test that meta cache key is changed on direct post meta add.
	 */
	public function test_get_meta_data_is_busted_on_post_meta_add() {
		$product = new WC_Product();
		$product->save();

		// Set the cache.
		$product->get_meta_data();

		$object_id_cache_key = WC_Cache_Helper::get_cache_prefix( 'object_' . $product->get_id() );
		add_post_meta( $product->get_id(), 'test', 'value' );

		$r_object_id_cache_key = WC_Cache_Helper::get_cache_prefix( 'object_' . $product->get_id() );
		$this->assertNotEquals( $object_id_cache_key, $r_object_id_cache_key );

		$product = wc_get_product( $product->get_id() );
		$this->assertEquals( 'value', $product->get_meta( 'test', true ) );
	}


	/**
	 * @testDox Test that meta cache key is changed on direct post meta update.
	 */
	public function test_get_meta_data_is_busted_on_post_meta_update() {
		$product = new WC_Product();
		$product->add_meta_data( 'test', 'value' );
		$product->save();

		// Set the cache.
		$product->get_meta_data();

		$object_id_cache_key = WC_Cache_Helper::get_cache_prefix( 'object_' . $product->get_id() );
		update_post_meta( $product->get_id(), 'test', 'value2' );

		$r_object_id_cache_key = WC_Cache_Helper::get_cache_prefix( 'object_' . $product->get_id() );
		$this->assertNotEquals( $object_id_cache_key, $r_object_id_cache_key );

		$product = wc_get_product( $product->get_id() );
		$this->assertEquals( 'value2', $product->get_meta( 'test', true ) );
	}

	/**
	 * @testDox Test that meta cache key is changed on direct post meta delete.
	 */
	public function test_get_meta_data_is_busted_on_post_meta_delete() {
		$product = new WC_Product();
		$product->add_meta_data( 'test', 'value' );
		$product->save();

		// Set the cache.
		$product->get_meta_data();

		$object_id_cache_key = WC_Cache_Helper::get_cache_prefix( 'object_' . $product->get_id() );
		delete_post_meta( $product->get_id(), 'test' );

		$r_object_id_cache_key = WC_Cache_Helper::get_cache_prefix( 'object_' . $product->get_id() );
		$this->assertNotEquals( $object_id_cache_key, $r_object_id_cache_key );

		$product = wc_get_product( $product->get_id() );
		$this->assertEmpty( $product->get_meta( 'test', true ) );
	}

	/**
	 * @testdox Cost of Goods Sold information is not persisted when the feature is disabled.
	 */
	public function test_cogs_is_not_persisted_when_feature_is_disabled() {
		$this->disable_cogs_feature();
		$error_message = '';

		$this->register_legacy_proxy_function_mocks(
			array(
				'wc_doing_it_wrong' => function ( $function_name, $message ) use ( &$error_message ) {
					$error_message = $message; },
			)
		);

		$product = new WC_Product();
		$product->set_cogs_value( 12.34 );
		$product->save();

		$this->assertEmpty( get_post_meta( $product->get_id(), '_cogs_total_value', true ) );
		$this->assertMatchesRegularExpression( '/The Cost of Goods sold feature is disabled, thus the method called will do nothing and will return dummy data/', $error_message );
	}

	/**
	 * @testdox Cost of Goods Sold information is persisted when the feature is enabled and the value is not null.
	 */
	public function test_cogs_is_persisted_when_feature_is_enabled_and_value_is_not_null() {
		$this->enable_cogs_feature();

		// phpcs:disable Squiz.Commenting
		$product = new class() extends WC_Product {
			protected function adjust_cogs_value_before_set( ?float $value ): ?float {
				return $value;
			}
		};
		// phpcs:enable Squiz.Commenting
		$product->set_cogs_value( 12.34 );
		$product->save();

		$this->assertEquals( '12.34', get_post_meta( $product->get_id(), '_cogs_total_value', true ) );

		// Explicitly test for zero, as in the past the COGS value was not nullable
		// and the behavior of the data store was "don't store when it's zero".

		$product->set_cogs_value( 0 );
		$product->save();

		$this->assertEquals( '0', get_post_meta( $product->get_id(), '_cogs_total_value', true ) );
	}

	/**
	 * @testdox Cost of Goods Sold information is not persisted when the feature is enabled but the value is null.
	 */
	public function test_cogs_is_not_persisted_when_feature_is_enabled_and_value_is_null() {
		$this->enable_cogs_feature();

		// phpcs:disable Squiz.Commenting
		$product = new class() extends WC_Product {
			protected function adjust_cogs_value_before_set( ?float $value ): ?float {
				return $value;
			}
		};
		// phpcs:enable Squiz.Commenting
		$product->set_cogs_value( 12.34 );
		$product->save();

		$this->assertEquals( '12.34', get_post_meta( $product->get_id(), '_cogs_total_value', true ) );

		$product->set_cogs_value( null );
		$product->save();

		$this->assertEmpty( get_post_meta( $product->get_id(), '_cogs_total_value', true ) );
	}

	/**
	 * @testdox Loaded Cost of Goods Sold information can be modified using the woocommerce_load_cogs_value filter.
	 */
	public function test_cogs_loaded_value_can_be_altered_via_filter() {
		$this->enable_cogs_feature();

		$product = new WC_Product();
		$product->set_cogs_value( 12.34 );
		$product->save();

		add_filter( 'woocommerce_load_product_cogs_value', fn( $value, $product ) => $value + $product->get_id(), 10, 2 );

		// The save above populates the product object cache; flush so the re-read goes through the
		// data store and applies the load filter registered after the save.
		wp_cache_flush();

		$product = wc_get_product( $product->get_id() );
		$this->assertEquals( 12.34 + $product->get_id(), $product->get_cogs_value() );
	}

	/**
	 * @testdox Saved Cost of Goods Sold information can be modified using the woocommerce_save_cogs_value filter.
	 */
	public function test_cogs_saved_value_can_be_altered_via_filter() {
		$this->enable_cogs_feature();

		add_filter( 'woocommerce_save_product_cogs_value', fn( $value, $product ) => $value + $product->get_id(), 10, 2 );

		$product = new WC_Product();
		$product->set_cogs_value( 12.34 );
		$product->save();

		$this->assertEquals( (string) ( 12.34 + $product->get_id() ), get_post_meta( $product->get_id(), '_cogs_total_value', true ) );
	}

	/**
	 * @testdox Saving of the Cost of Goods Sold information can be suppressed using the woocommerce_save_cogs_value filter with a return value of false.
	 */
	public function test_cogs_saved_value_saving_can_be_suppressed_via_filter() {
		$this->enable_cogs_feature();

		$product = new WC_Product();
		$product->set_cogs_value( 12.34 );
		$product->save();

		// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		add_filter( 'woocommerce_save_product_cogs_value', fn( $value, $product ) => false, 10, 2 );

		$product->set_cogs_value( 56.78 );
		$product->save();

		$this->assertEquals( '12.34', get_post_meta( $product->get_id(), '_cogs_total_value', true ) );
	}

	/**
	 * Test update_product_stock updates on the meta-entry.
	 */
	public function test_update_product_stock_meta_update(): void {
		/** @var WC_Product_Data_Store_CPT $store */
		$store = WC_Data_Store::load( 'product' );

		$product = new WC_Product();
		$product->save();
		$product_id = $product->get_id();

		$store->update_product_stock( $product_id, null, 'set' );
		$this->assertSame( '0.000000', get_post_meta( $product_id, '_stock', true ) );
		$store->update_product_stock( $product_id, 10, 'set' );
		$this->assertSame( '10.000000', get_post_meta( $product_id, '_stock', true ) );
		$store->update_product_stock( $product_id, 20.0, 'set' );
		$this->assertSame( '20.000000', get_post_meta( $product_id, '_stock', true ) );
		$store->update_product_stock( $product_id, 30.5, 'set' );
		$this->assertSame( '30.000000', get_post_meta( $product_id, '_stock', true ) );
	}

	/**
	 * @testdox update_version_and_type sets the product_type term when the type changes, skips it when unchanged, and writes _product_version when stale.
	 */
	public function test_update_version_and_type_fires_when_type_changes(): void {
		$store = new class() extends WC_Product_Data_Store_CPT {
			public function update_version_and_type( &$product ): void { // phpcs:ignore Generic.CodeAnalysis.UselessOverridingMethod.Found, Squiz.Commenting.FunctionComment.Missing
				parent::update_version_and_type( $product );
			}
		};

		$product = new WC_Product_Simple();
		$product->save();
		$product_id       = $product->get_id();
		$external_product = new WC_Product_External( $product_id );

		update_post_meta( $product_id, '_product_version', '1.0.0-stale' );

		$store->update_version_and_type( $external_product );

		$this->assertSame( 'external', get_the_terms( $product_id, 'product_type' )[0]->slug );
		$this->assertSame( WC_VERSION, get_post_meta( $product_id, '_product_version', true ) );

		// Type is now unchanged — calling again must not alter the term or the version.
		$store->update_version_and_type( $external_product );

		$this->assertSame( 'external', get_the_terms( $product_id, 'product_type' )[0]->slug );

		$product->delete();
	}

	/**
	 * @testdox update_version_and_type uses the filtered product type as $old_type, not the stored term.
	 */
	public function test_update_version_and_type_respects_product_type_query_filter(): void {
		$store = new class() extends WC_Product_Data_Store_CPT {
			public function update_version_and_type( &$product ): void { // phpcs:ignore Generic.CodeAnalysis.UselessOverridingMethod.Found, Squiz.Commenting.FunctionComment.Missing
				parent::update_version_and_type( $product );
			}
		};

		// Mimics WC_Product_Booking: stored as 'variable' term, but filter overrides type to 'booking' at runtime.
		$product = new WC_Product_Variable();
		$product->save();
		$product_id = $product->get_id();

		$external = new WC_Product_External( $product_id );
		$filter   = static fn ( $override, $id ) => $id === $product_id ? 'external' : false;
		add_filter( 'woocommerce_product_type_query', $filter, 10, 2 );

		$fired_args = null;
		$tracker    = function ( $p, $from, $to ) use ( &$fired_args ) {
			$fired_args = array( $from, $to );
		};
		add_action( 'woocommerce_product_type_changed', $tracker, 10, 3 );

		try {
			$store->update_version_and_type( $external );
		} finally {
			remove_filter( 'woocommerce_product_type_query', $filter, 10 );
			remove_action( 'woocommerce_product_type_changed', $tracker, 10 );
		}

		// Filter overrides old type to 'external', matching new type — no transition expected.
		$this->assertNull( $fired_args );

		$product->delete( true );
	}

	/**
	 * @testdox update_version_and_type corrects a stale stored term when a filter makes $old_type match $new_type but the DB term differs.
	 */
	public function test_update_version_and_type_corrects_stale_term_under_filter(): void {
		$store = new class() extends WC_Product_Data_Store_CPT {
			public function update_version_and_type( &$product ): void { // phpcs:ignore Generic.CodeAnalysis.UselessOverridingMethod.Found, Squiz.Commenting.FunctionComment.Missing
				parent::update_version_and_type( $product );
			}
		};

		// Create a variable product — stored term is 'variable'.
		$product = new WC_Product_Variable();
		$product->save();
		$product_id = $product->get_id();
		$this->assertSame( 'variable', get_the_terms( $product_id, 'product_type' )[0]->slug );

		// Filter makes old_type match new_type ('external'), but stored term is still 'variable' — must be corrected.
		$external = new WC_Product_External( $product_id );
		$filter   = static fn ( $override, $id ) => $id === $product_id ? 'external' : false;
		add_filter( 'woocommerce_product_type_query', $filter, 10, 2 );

		try {
			$store->update_version_and_type( $external );
		} finally {
			remove_filter( 'woocommerce_product_type_query', $filter, 10 );
		}

		// The stored term must now be 'external', not the stale 'variable'.
		$terms = get_the_terms( $product_id, 'product_type' );
		$this->assertSame( 'external', $terms[0]->slug, 'Stored term should be corrected to match $new_type even when the filter masks the mismatch.' );

		$product->delete( true );
	}

	/**
	 * Test update_product_sales updates on the meta-entry.
	 */
	public function test_update_product_sales_meta_update(): void {
		/** @var WC_Product_Data_Store_CPT $store */
		$store = WC_Data_Store::load( 'product' );

		$product = new WC_Product();
		$product->save();
		$product_id = $product->get_id();

		$store->update_product_sales( $product_id, null, 'set' );
		$this->assertSame( '0.000000', get_post_meta( $product_id, 'total_sales', true ) );
		$store->update_product_sales( $product_id, 10, 'set' );
		$this->assertSame( '10.000000', get_post_meta( $product_id, 'total_sales', true ) );
		$store->update_product_sales( $product_id, 20.0, 'set' );
		$this->assertSame( '20.000000', get_post_meta( $product_id, 'total_sales', true ) );
		$store->update_product_sales( $product_id, 30.5, 'set' );
		$this->assertSame( '30.500000', get_post_meta( $product_id, 'total_sales', true ) );
	}

	/**
	 * @testdox Default attributes stored as a single object should load as empty, not as the object's class name.
	 */
	public function test_read_product_data_ignores_default_attributes_stored_as_an_object(): void {
		$product = new WC_Product_Variable();
		$product->save();
		update_post_meta( $product->get_id(), '_default_attributes', new ObjectInstantiationProbe() );

		$product = new WC_Product_Variable( $product->get_id() );

		$this->assertSame( array(), $product->get_default_attributes() );
	}

	/**
	 * @testdox Reading a product should not create objects from serialized product meta.
	 */
	public function test_read_product_data_does_not_unserialize_objects(): void {
		ObjectInstantiationProbe::$was_unserialized = false;
		$product                                    = new WC_Product_Variable();
		$product->save();
		update_post_meta(
			$product->get_id(),
			'_default_attributes',
			array(
				'probe' => new ObjectInstantiationProbe(),
				'size'  => 'small',
			)
		);

		$product = new WC_Product_Variable( $product->get_id() );

		$this->assertFalse( ObjectInstantiationProbe::$was_unserialized, 'Stored product meta must not instantiate objects' );
		$this->assertSame( array( 'size' => 'small' ), $product->get_default_attributes(), 'Scalar default attributes should still load' );
	}

	/**
	 * @testdox Malformed date args return no products instead of a fatal error.
	 *
	 * @dataProvider malformed_date_arg_provider
	 * @param string $date_key   The date query var.
	 * @param mixed  $date_value The malformed value.
	 */
	public function test_malformed_date_arg_returns_no_products( string $date_key, $date_value ): void {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_date_created( '2000-01-01T10:00:00' );
		$product->save();

		$this->assertSame(
			array( $product->get_id() ),
			wc_get_products(
				array(
					$date_key => '2000-01-01',
					'return'  => 'ids',
				)
			),
			'A valid date should match the product'
		);

		$queried_products = wc_get_products(
			array(
				$date_key => $date_value,
				'return'  => 'ids',
			)
		);

		$this->assertSame( array(), $queried_products, 'A malformed date should not match any product' );
	}

	/**
	 * Data provider for test_malformed_date_arg_returns_no_products.
	 *
	 * @return array
	 */
	public function malformed_date_arg_provider(): array {
		return array(
			'post column, array'      => array( 'date_created', array( '2000-01-01' ) ),
			'post column, object'     => array( 'date_created', new stdClass() ),
			'post column, Stringable' => array( 'date_created', new WC_Product_Data_Store_CPT_Test_Stringable( '2000-01-01' ) ),
		);
	}

	/**
	 * @testdox An empty date array applies no date filter and keeps the other filters, like an unset date arg.
	 */
	public function test_empty_date_array_applies_no_date_filter(): void {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_date_created( '2000-01-01T10:00:00' );
		$product->set_stock_status( ProductStockStatus::OUT_OF_STOCK );
		$product->save();
		WC_Helper_Product::create_simple_product();

		$queried_products = wc_get_products(
			array(
				'date_created' => array(),
				'stock_status' => ProductStockStatus::OUT_OF_STOCK,
				'return'       => 'ids',
			)
		);

		$this->assertSame( array( $product->get_id() ), $queried_products );
	}

	/**
	 * @testdox Creating and updating a product keeps backslashes and quotes in its name and descriptions.
	 */
	public function test_create_and_update_keep_backslashes_in_post_fields(): void {
		$product = new WC_Product_Simple();
		$product->set_name( 'Cable 1\\2" it\'s' );
		$product->set_description( 'Path C:\\temp' );
		$product->set_short_description( 'Short C:\\temp' );
		$product->save();

		$post = get_post( $product->get_id() );
		$this->assertSame( 'Cable 1\\2" it\'s', $post->post_title, 'The created name should keep its backslash and quotes.' );
		$this->assertSame( 'Path C:\\temp', $post->post_content, 'The created description should keep its backslash.' );
		$this->assertSame( 'Short C:\\temp', $post->post_excerpt, 'The created short description should keep its backslash.' );

		$product->set_name( 'Cable 3\\4" it\'s' );
		$product->set_description( 'Path D:\\temp' );
		$product->set_short_description( 'Short D:\\temp' );
		$product->save();

		$post = get_post( $product->get_id() );
		$this->assertSame( 'Cable 3\\4" it\'s', $post->post_title, 'The updated name should keep its backslash and quotes.' );
		$this->assertSame( 'Path D:\\temp', $post->post_content, 'The updated description should keep its backslash.' );
		$this->assertSame( 'Short D:\\temp', $post->post_excerpt, 'The updated short description should keep its backslash.' );
	}

	/**
	 * Values in already-slashed form, as extensions pass them after wp_filter_post_kses() or from $_POST.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public function provider_already_slashed_post_fields(): array {
		return array(
			'output of wp_filter_post_kses()' => array( 'Men\\\'s 12\\" shirt', 'Men\'s 12" shirt' ),
			'slashed twice'                   => array( 'Men\\\\\\\'s shirt', 'Men\\\'s shirt' ),
		);
	}

	/**
	 * @testdox Saving a product keeps the existing behavior for values that are already slashed.
	 * @dataProvider provider_already_slashed_post_fields
	 *
	 * @param string $value    Value passed to the setters.
	 * @param string $expected Stored value.
	 */
	public function test_save_unslashes_already_slashed_post_fields( string $value, string $expected ): void {
		$product = new WC_Product_Simple();
		$product->set_name( $value );
		$product->set_description( $value );
		$product->save();

		$post = get_post( $product->get_id() );
		$this->assertSame( $expected, $post->post_title, 'A created name in slashed form should be unslashed.' );
		$this->assertSame( $expected, $post->post_content, 'A created description in slashed form should be unslashed.' );

		$product->set_name( 'Renamed' );
		$product->save();
		$product->set_name( $value );
		$product->set_short_description( $value );
		$product->save();

		$post = get_post( $product->get_id() );
		$this->assertSame( $expected, $post->post_title, 'An updated name in slashed form should be unslashed.' );
		$this->assertSame( $expected, $post->post_excerpt, 'An updated short description in slashed form should be unslashed.' );
	}

	/**
	 * @testdox A woocommerce_new_product_data callback that slashes its values keeps working.
	 */
	public function test_create_unslashes_values_slashed_by_new_product_data_filter(): void {
		add_filter(
			'woocommerce_new_product_data',
			function ( $data ) {
				$data['post_title'] = wp_slash( 'Men\'s 1\\2 inch' );
				return $data;
			}
		);

		$product = new WC_Product_Simple();
		$product->save();

		$this->assertSame( 'Men\'s 1\\2 inch', get_post( $product->get_id() )->post_title );
	}

	/**
	 * @testdox Creating a product syncs the slug and modified date WordPress generates, so renaming the same object keeps its permalink.
	 */
	public function test_product_create_syncs_generated_post_fields(): void {
		$product = new WC_Product_Simple();
		$changes = null;
		add_action(
			'woocommerce_product_object_updated_props',
			function ( $updated_product ) use ( $product, &$changes ) {
				if ( $updated_product === $product ) {
					$changes = $updated_product->get_changes();
				}
			}
		);
		$product->set_name( 'Hydration test product' );
		$product->save();

		$this->assertArrayNotHasKey( 'date_modified', $changes, 'Hooks that run during creation should not see the synced modified date as a pending change' );
		$this->assertSame( 'hydration-test-product', $product->get_slug(), 'The generated slug should be on the saved object' );
		$date_modified = $product->get_date_modified();
		$this->assertSame( strtotime( get_post_field( 'post_modified_gmt', $product->get_id() ) ), $date_modified ? $date_modified->getTimestamp() : null, 'The modified date should be on the saved object' );
		$this->assertSame( array(), $product->get_changes(), 'A saved product should have no pending changes' );

		$product->set_name( 'Renamed hydration test product' );
		$product->save();

		$this->assertSame( 'hydration-test-product', get_post_field( 'post_name', $product->get_id() ), 'Renaming the saved object should not change its permalink' );
	}

	/**
	 * @testdox Creating a product puts the stored slug on the object and leaves the text fields as the caller set them.
	 */
	public function test_product_create_syncs_stored_slug_and_keeps_caller_text_fields(): void {
		// Text fields come from view-context getters, so syncing them back would apply the getter filters twice.
		add_filter(
			'woocommerce_new_product_data',
			function ( $data ) {
				$data['post_name']    = 'filtered-slug';
				$data['post_title']   = 'Filtered title';
				$data['post_content'] = 'Filtered description.';
				$data['post_excerpt'] = 'Filtered summary.';
				return $data;
			}
		);

		$product = new WC_Product_Simple();
		$product->set_name( 'Input title' );
		$product->set_description( 'Input description.' );
		$product->set_short_description( 'Input summary.' );
		$product->save();

		$this->assertSame( 'filtered-slug', $product->get_slug( 'edit' ), 'The saved object should have the stored slug' );
		$this->assertSame( 'Input title', $product->get_name( 'edit' ), 'The name should keep the caller value' );
		$this->assertSame( 'Input description.', $product->get_description( 'edit' ), 'The description should keep the caller value' );
		$this->assertSame( 'Input summary.', $product->get_short_description( 'edit' ), 'The short description should keep the caller value' );
	}

	/**
	 * @testdox Saving a product without categories, on create or after clearing them, puts the stored default category on the object.
	 */
	public function test_product_save_without_categories_sets_default_category_on_object(): void {
		$default_category_id = self::factory()->term->create(
			array(
				'taxonomy' => 'product_cat',
				'name'     => 'Default hydration category',
			)
		);
		add_filter(
			'pre_option_default_product_cat',
			function () use ( $default_category_id ) {
				// Stored options come back from the database as strings.
				return (string) $default_category_id;
			}
		);

		$product = new WC_Product_Simple();
		$product->set_name( 'Uncategorized hat' );
		$product->save();

		$this->assertSame( array( $default_category_id ), $product->get_category_ids( 'edit' ), 'The saved object should have the default category that was stored' );
		$this->assertSame( array(), $product->get_changes(), 'A saved product should have no pending changes' );

		$product->set_category_ids( array( self::factory()->term->create( array( 'taxonomy' => 'product_cat' ) ) ) );
		$product->save();
		$product->set_category_ids( array() );
		$product->save();

		$this->assertSame( array( $default_category_id ), $product->get_category_ids( 'edit' ), 'Clearing the categories should leave the stored default category on the object' );
		$this->assertSame( array( $default_category_id ), wp_get_post_terms( $product->get_id(), 'product_cat', array( 'fields' => 'ids' ) ), 'Clearing the categories should store the default category' );
	}

	/**
	 * @testdox Saving a product without categories leaves the object without categories when the default category no longer exists.
	 */
	public function test_product_save_without_categories_skips_deleted_default_category(): void {
		$deleted_category_id = self::factory()->term->create( array( 'taxonomy' => 'product_cat' ) );
		wp_delete_term( $deleted_category_id, 'product_cat' );
		add_filter(
			'pre_option_default_product_cat',
			function () use ( $deleted_category_id ) {
				return (string) $deleted_category_id;
			}
		);

		$product = new WC_Product_Simple();
		$product->set_name( 'Orphaned scarf' );
		$product->save();

		$this->assertSame( array(), $product->get_category_ids( 'edit' ), 'The saved object should not have a category that was not stored' );
	}

	/**
	 * @testdox Publishing a draft product puts the slug WordPress generated on the object, so renaming it later keeps the permalink.
	 */
	public function test_product_update_syncs_slug_generated_on_publish(): void {
		$product = new WC_Product_Simple();
		$product->set_name( 'Draft lamp' );
		$product->set_status( ProductStatus::DRAFT );
		$product->save();

		$product = new WC_Product_Simple( $product->get_id() );
		$product->set_status( ProductStatus::PUBLISH );
		$product->save();

		$product_id = $product->get_id();
		$this->assertSame( 'draft-lamp', get_post_field( 'post_name', $product_id ), 'Publishing should generate the slug' );
		$this->assertSame( 'draft-lamp', $product->get_slug( 'edit' ), 'The saved object should have the generated slug' );

		$product->set_name( 'Draft torch' );
		$product->save();

		$this->assertSame( 'draft-lamp', get_post_field( 'post_name', $product_id ), 'Renaming the same object should keep the permalink' );
	}

	/**
	 * @testdox Updating a product puts the stored modified date on the object after the hooks that run during the save.
	 * @testWith ["set_regular_price", "12", "regular_price", false]
	 *           ["set_menu_order", 2, "menu_order", false]
	 *           ["set_menu_order", 3, "menu_order", true]
	 *
	 * @param string     $setter           Product setter to call.
	 * @param int|string $value            Value to set.
	 * @param string     $changed_key      Change key the setter adds.
	 * @param bool       $inside_save_post Whether to save inside save_post, where the post is written directly.
	 */
	public function test_product_update_syncs_stored_date_modified_after_hooks( string $setter, $value, string $changed_key, bool $inside_save_post ): void {
		global $wpdb;

		// A non-UTC site, so a local time stored as GMT is detected.
		add_filter(
			'pre_option_gmt_offset',
			function () {
				return 3;
			}
		);
		$product_id = WC_Helper_Product::create_simple_product()->get_id();
		// An old stored date, so the synced date is a change the hooks could see.
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_modified'     => '2020-01-01 00:00:00',
				'post_modified_gmt' => '2020-01-01 00:00:00',
			),
			array( 'ID' => $product_id )
		);
		clean_post_cache( $product_id );
		$product = new WC_Product_Simple( $product_id );
		$changes = null;
		add_action(
			'woocommerce_product_object_updated_props',
			function ( $updated_product ) use ( $product, &$changes ) {
				if ( $updated_product === $product ) {
					$changes = $updated_product->get_changes();
				}
			}
		);

		$product->$setter( $value );
		if ( $inside_save_post ) {
			add_action(
				'save_post',
				function ( $post_id ) use ( $product, $product_id ) {
					if ( $product_id === $post_id ) {
						$product->save();
					}
				}
			);
			do_action( 'save_post', $product_id, get_post( $product_id ), true );
		} else {
			$product->save();
		}

		$stored_modified = wc_string_to_timestamp( get_post_field( 'post_modified_gmt', $product_id ) );
		$this->assertSame( $value, ( new WC_Product_Simple( $product_id ) )->get_data()[ $changed_key ], 'The save should store the change the caller made' );
		$this->assertArrayHasKey( $changed_key, $changes, 'The callback should see the change the caller made' );
		$this->assertArrayNotHasKey( 'date_modified', $changes, 'The modified date written by the save should not be reported as a pending change' );
		$this->assertEqualsWithDelta( time(), $stored_modified, 60, 'The save should record the save time in GMT' );
		$this->assertSame( $stored_modified, $product->get_date_modified( 'edit' )->getTimestamp(), 'The saved object should have the stored modified date' );
		$this->assertSame( array(), $product->get_changes(), 'A saved product should have no pending changes' );
	}

	/**
	 * @testdox Saving a product keeps the modified date stored by a save of the same product from a hook that runs during the save.
	 * @testWith [false]
	 *           [true]
	 *
	 * @param bool $create Whether the outer save creates the product.
	 */
	public function test_product_save_keeps_date_modified_stored_by_nested_save( bool $create ): void {
		$nested_date = strtotime( '2021-01-01 00:00:00 UTC' );
		$anchor_id   = WC_Helper_Product::create_simple_product()->get_id();
		$product     = $create ? new WC_Product_Simple() : new WC_Product_Simple( $anchor_id );
		$is_nested   = false;
		add_action(
			'woocommerce_product_object_updated_props',
			function ( $updated_product ) use ( $product, $nested_date, &$is_nested ) {
				if ( $is_nested || $updated_product !== $product ) {
					return;
				}
				$is_nested = true;
				$updated_product->set_date_modified( $nested_date );
				$updated_product->save();
				$is_nested = false;
			}
		);
		// Inside save_post the nested save writes its date directly, so it differs from the outer save's date.
		$save_in_save_post = function ( $post_id ) use ( $product, $anchor_id ) {
			if ( $anchor_id === $post_id ) {
				$product->set_regular_price( '12' );
				$product->save();
			}
		};
		add_action( 'save_post', $save_in_save_post );
		do_action( 'save_post', $anchor_id, get_post( $anchor_id ), true );
		remove_action( 'save_post', $save_in_save_post );

		$this->assertSame( $nested_date, wc_string_to_timestamp( get_post_field( 'post_modified_gmt', $product->get_id() ) ), 'The nested save should store its own date' );
		$this->assertSame( $nested_date, $product->get_date_modified( 'edit' )->getTimestamp(), 'The saved object should keep the date the nested save stored' );
	}

	/**
	 * @testdox Saving an existing product keeps the loaded modified date on the object when the direct post write fails.
	 */
	public function test_product_update_keeps_loaded_date_modified_when_direct_post_write_fails(): void {
		global $wpdb;

		$product_id = WC_Helper_Product::create_simple_product()->get_id();
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_modified'     => '2020-01-01 00:00:00',
				'post_modified_gmt' => '2020-01-01 00:00:00',
			),
			array( 'ID' => $product_id )
		);
		clean_post_cache( $product_id );
		$loaded_modified = wc_string_to_timestamp( '2020-01-01 00:00:00' );

		// Point the product's posts row update at a missing table, so $wpdb->update() returns false.
		$fail_post_write = function ( $query ) use ( $wpdb, $product_id ) {
			if ( 0 === strpos( $query, "UPDATE `{$wpdb->posts}` SET" ) && false !== strpos( $query, "WHERE `ID` = {$product_id}" ) ) {
				return str_replace( "UPDATE `{$wpdb->posts}`", "UPDATE `{$wpdb->posts}_missing`", $query );
			}
			return $query;
		};
		add_filter( 'query', $fail_post_write );
		$suppress_errors = $wpdb->suppress_errors( true );

		$product = new WC_Product_Simple( $product_id );
		$product->set_regular_price( '12' );
		$product->save();
		$meta_only_modified = $product->get_date_modified( 'edit' );

		$product           = new WC_Product_Simple( $product_id );
		$save_in_save_post = function ( $post_id ) use ( $product, $product_id ) {
			if ( $product_id === $post_id ) {
				$product->set_menu_order( 3 );
				$product->save();
			}
		};
		add_action( 'save_post', $save_in_save_post );
		do_action( 'save_post', $product_id, get_post( $product_id ), true );
		$save_post_modified = $product->get_date_modified( 'edit' );

		$wpdb->suppress_errors( $suppress_errors );
		remove_filter( 'query', $fail_post_write );

		$this->assertSame( $loaded_modified, wc_string_to_timestamp( get_post_field( 'post_modified_gmt', $product_id ) ), 'The failed writes should leave the stored date unchanged' );
		$this->assertSame( $loaded_modified, $meta_only_modified ? $meta_only_modified->getTimestamp() : null, 'A failed meta-only save should keep the loaded modified date' );
		$this->assertSame( $loaded_modified, $save_post_modified ? $save_post_modified->getTimestamp() : null, 'A failed save inside save_post should keep the loaded modified date' );
	}

	/**
	 * @testdox Saving a product while cache invalidation is suspended keeps the new slug on the object and in the post cache, so a later save does not revert the permalink.
	 */
	public function test_product_update_keeps_new_slug_while_cache_invalidation_is_suspended(): void {
		// Another product owns the requested slug, so WordPress stores a unique one that only the database knows.
		$slug_owner = WC_Helper_Product::create_simple_product();
		$slug_owner->set_slug( 'renamed-while-importing' );
		$slug_owner->save();
		$product_id = WC_Helper_Product::create_simple_product()->get_id();
		$product    = new WC_Product_Simple( $product_id );
		$old_slug   = $product->get_slug( 'edit' );
		$cached     = wp_cache_get( $product_id, 'posts' );

		$this->assertSame( $old_slug, $cached ? $cached->post_name : null, 'The post cache should hold the row from before the save' );

		$was_suspended = wp_suspend_cache_invalidation( true );
		$product->set_slug( 'renamed-while-importing' );
		$product->save();
		$cached_slug = get_post( $product_id )->post_name;
		wp_suspend_cache_invalidation( $was_suspended );

		$this->assertSame( 'renamed-while-importing-2', $product->get_slug( 'edit' ), 'The saved object should have the stored slug, not the cached or requested one' );
		$this->assertSame( 'renamed-while-importing-2', $cached_slug, 'The post cache should hold the stored row after the save' );

		$product->set_menu_order( 2 );
		$product->save();
		clean_post_cache( $product_id );

		$this->assertSame( 'renamed-while-importing-2', get_post_field( 'post_name', $product_id ), 'A later save of the same object should keep the new slug' );
	}

	/**
	 * @testdox Creating variations applies default values that are data props and ignores the rest.
	 */
	public function test_create_all_product_variations_ignores_default_values_that_are_not_data_keys(): void {
		$attribute = new WC_Product_Attribute();
		$attribute->set_name( 'color' );
		$attribute->set_options( array( 'red' ) );
		$attribute->set_visible( true );
		$attribute->set_variation( true );

		$product = new WC_Product_Variable();
		$product->set_name( 'Variable product' );
		$product->set_attributes( array( $attribute ) );
		$product->save();

		$existing = new WC_Product_Simple();
		$existing->set_name( 'Existing product' );
		$existing->set_regular_price( '5' );
		$existing->save();

		$data_store = WC_Data_Store::load( 'product' );
		$count      = $data_store->create_all_product_variations(
			wc_get_product( $product->get_id() ),
			-1,
			array(
				'regular_price' => '12',
				'id'            => $existing->get_id(),
			)
		);

		$children = wc_get_product( $product->get_id() )->get_children();

		$this->assertSame( 1, $count, 'One variation should be created' );
		$this->assertCount( 1, $children, 'The variable product should have one child variation' );
		$this->assertNotContains( $existing->get_id(), $children, 'A default id should not be reused as the new variation' );

		$variation = wc_get_product( $children[0] );
		$this->assertSame( '12', $variation->get_regular_price(), 'A default regular price should be stored on the new variation' );

		$existing = wc_get_product( $existing->get_id() );
		$this->assertSame( 'Existing product', $existing->get_name(), 'An unrelated product passed as a default id should be left unchanged' );
		$this->assertSame( '5', $existing->get_regular_price(), 'An unrelated product passed as a default id should keep its price' );
	}
}

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test double.
/**
 * A Stringable value for date query tests.
 */
class WC_Product_Data_Store_CPT_Test_Stringable {
	/**
	 * The string value.
	 *
	 * @var string
	 */
	private $value;

	/**
	 * Constructor.
	 *
	 * @param string $value The string value.
	 */
	public function __construct( string $value ) {
		$this->value = $value;
	}

	/**
	 * @return string
	 */
	public function __toString(): string {
		return $this->value;
	}
}
