<?php

declare( strict_types = 1 );

/**
 * Tests for WC_Query.
 */
class WC_Query_Test extends \WC_Unit_Test_Case {

	/**
	 * The query string before each test.
	 *
	 * @var array
	 */
	private $original_get;

	/**
	 * Saves the query string, which these tests change, and clears the layered nav cache that is_filtered() reads.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->original_get = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		WC_Query::reset_chosen_attributes();
	}

	/**
	 * Restores the query string so the price params don't reach later tests.
	 */
	public function tearDown(): void {
		$_GET = $this->original_get;
		parent::tearDown();
	}

	/**
	 * @testdox Query string errors are escaped before being added as notices.
	 */
	public function test_get_errors_escapes_query_parameter(): void {
		$_GET['wc_error'] = '< a href="https://example.com">Verify payment</a>';
		$sut              = new WC_Query();

		$sut->get_errors();

		$notices = wc_get_notices( 'error' );
		$this->assertSame( '&lt; a href=&quot;https://example.com&quot;&gt;Verify payment', $notices[0]['notice'], 'Query string errors should not create notice markup.' );
	}

	/**
	 * @testdox View order titles disclose the order number only to customers who can view the order.
	 * @testWith ["owner", true, "Order #CUSTOM-123"]
	 *           ["other_customer", true, ""]
	 *           ["logged_out", true, ""]
	 *           ["owner", false, ""]
	 *           ["logged_out", true, "", true]
	 *
	 * @param string $viewer         The customer viewing the endpoint.
	 * @param bool   $order_exists   Whether the requested order exists.
	 * @param string $expected_title The expected endpoint title.
	 * @param bool   $guest_order    Whether the order belongs to a guest.
	 */
	public function test_get_view_order_endpoint_title( string $viewer, bool $order_exists, string $expected_title, bool $guest_order = false ): void {
		$owner_id = self::factory()->user->create( array( 'role' => 'customer' ) );
		$order_id = PHP_INT_MAX;

		if ( $order_exists ) {
			$order = new WC_Order();
			$order->set_customer_id( $guest_order ? 0 : $owner_id );
			$order_id = $order->save();
		}

		$user_id = $owner_id;
		if ( 'other_customer' === $viewer ) {
			$user_id = self::factory()->user->create( array( 'role' => 'customer' ) );
		} elseif ( 'logged_out' === $viewer ) {
			$user_id = 0;
		}
		wp_set_current_user( $user_id );

		add_filter(
			'woocommerce_order_number',
			static function () {
				return 'CUSTOM-123';
			}
		);

		$this->go_to( '/?view-order=' . $order_id );
		$sut = new WC_Query();

		$this->assertSame( $expected_title, $sut->get_endpoint_title( 'view-order' ), 'Only an authorized customer should see the order number in the endpoint title.' );
	}

	/**
	 * @testdox 'price_filter_post_clauses' generates the proper 'where' clause when there are 'max_price' and 'min_price' arguments in the query.
	 */
	public function test_price_filter_post_clauses_creates_the_proper_where_clause() {
		// phpcs:disable Squiz.Commenting
		$wp_query = new class() {
			public function is_main_query() {
				return true;
			}
		};
		// phpcs:enable Squiz.Commenting

		$_GET['min_price'] = '100';
		$_GET['max_price'] = '200';

		$sut = new WC_Query();

		$args = array(
			'join'  => '(JOIN CLAUSE)',
			'where' => '(WHERE CLAUSE)',
		);

		$args     = $sut->price_filter_post_clauses( $args, $wp_query );
		$expected = '(WHERE CLAUSE) AND NOT (200.000000<wc_product_meta_lookup.min_price OR 100.000000>wc_product_meta_lookup.max_price ) ';

		$this->assertEquals( $expected, $args['where'] );
	}

	/**
	 * @testdox 'price_filter_post_clauses' treats an empty 'min_price' or 'max_price' as if it were not in the query.
	 *
	 * @testWith [{"min_price": "100", "max_price": ""}]
	 *           [{"min_price": "100", "max_price": " "}]
	 *           [{"min_price": "", "max_price": ""}]
	 *
	 * @param array $params The price filter query string parameters.
	 */
	public function test_price_filter_post_clauses_ignores_empty_prices( array $params ) {
		// phpcs:disable Squiz.Commenting
		$wp_query = new class() {
			public function is_main_query() {
				return true;
			}
		};
		// phpcs:enable Squiz.Commenting

		$sut  = new WC_Query();
		$args = array(
			'join'  => '(JOIN CLAUSE)',
			'where' => '(WHERE CLAUSE)',
		);

		$_GET     = array_filter(
			$params,
			function ( $value ) {
				return '' !== trim( $value );
			}
		);
		$expected = $sut->price_filter_post_clauses( $args, $wp_query );

		$_GET = $params;
		$this->assertSame( $expected, $sut->price_filter_post_clauses( $args, $wp_query ) );
	}

	/**
	 * @testdox 'is_filtered' ignores a blank 'min_price' or 'max_price' and counts a set one.
	 *
	 * @testWith [{"max_price": ""}, false]
	 *           [{"min_price": " ", "max_price": ""}, false]
	 *           [{"max_price": "0"}, true]
	 *           [{"min_price": "30", "max_price": ""}, true]
	 *           [{"max_price": ["1"]}, true]
	 *
	 * @param array $params   The price filter query string parameters.
	 * @param bool  $expected Whether products count as filtered.
	 */
	public function test_is_filtered_ignores_blank_prices( array $params, bool $expected ) {
		$_GET = $params;
		$this->assertSame( $expected, is_filtered() );
	}

	/**
	 * @testdox Shop page can be set as the homepage on block themes.
	 */
	public function test_shop_page_in_home_displays_correctly() {
		switch_theme( 'twentytwentyfour' );

		// Create a page and use it as the Shop page.
		$shop_page_id                     = wp_insert_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_title'  => 'Shop',
			)
		);
		$default_woocommerce_shop_page_id = get_option( 'woocommerce_shop_page_id' );
		update_option( 'woocommerce_shop_page_id', $shop_page_id );

		// Set the Shop page as the homepage.
		$default_show_on_front = get_option( 'show_on_front' );
		$default_page_on_front = get_option( 'page_on_front' );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $shop_page_id );

		// Simulate the main query.
		$query = new WP_Query(
			array(
				'post_type' => 'page',
				'page_id'   => $shop_page_id,
			)
		);
		global $wp_the_query;
		$previous_wp_the_query = $wp_the_query;
		$wp_the_query          = $query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$query->get_posts();

		$this->assertTrue( defined( 'SHOP_IS_ON_FRONT' ) && SHOP_IS_ON_FRONT );
		$this->assert_shop_page_queried_object( $query, $shop_page_id );

		foreach ( array( 'categories', 'tags', 'brands' ) as $query_var ) {
			$query        = new WP_Query();
			$wp_the_query = $query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			$query->query( array( $query_var => 'filter-term' ) );

			$this->assertSame( 'product_query', $query->get( 'wc_query' ), "{$query_var} should preserve the product query." );
			$this->assert_shop_page_queried_object( $query, $shop_page_id );
		}

		// Reset main query, options and delete the page we created.
		$wp_the_query = $previous_wp_the_query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		update_option( 'woocommerce_shop_page_id', $default_woocommerce_shop_page_id );
		update_option( 'show_on_front', $default_show_on_front );
		update_option( 'page_on_front', $default_page_on_front );
		wp_delete_post( $shop_page_id, true );
	}

	/**
	 * @testdox Product archive queries set queried_object to the Shop page.
	 */
	public function test_shop_page_sets_queried_object_on_product_archive(): void {
		$shop_page_id         = wp_insert_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_title'  => 'Shop',
			)
		);
		$default_shop_page_id = get_option( 'woocommerce_shop_page_id' );
		update_option( 'woocommerce_shop_page_id', $shop_page_id );

		$query                       = new WP_Query(
			array(
				'post_type' => 'product',
			)
		);
		$query->is_post_type_archive = true;
		$query->is_archive           = true;
		$query->is_tax               = false;
		$query->is_home              = false;

		global $wp_the_query, $wp_query;
		$previous_wp_the_query = $wp_the_query;
		$previous_wp_query     = $wp_query;
		$wp_the_query          = $query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$wp_query              = $query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$query->get_posts();

		$this->assert_shop_page_queried_object( $query, $shop_page_id );

		$wp_the_query = $previous_wp_the_query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$wp_query     = $previous_wp_query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		update_option( 'woocommerce_shop_page_id', $default_shop_page_id );
		wp_delete_post( $shop_page_id, true );
	}

	/**
	 * Assert that a query's queried object matches the configured Shop page.
	 *
	 * @param WP_Query $query        The query to inspect.
	 * @param int      $shop_page_id The expected Shop page ID.
	 */
	private function assert_shop_page_queried_object( WP_Query $query, int $shop_page_id ): void {
		$this->assertInstanceOf( WP_Post::class, $query->queried_object, 'queried_object should be a WP_Post instance.' );
		$this->assertSame( $shop_page_id, $query->queried_object->ID, 'queried_object ID should match the Shop page ID.' );
		$this->assertSame( $shop_page_id, $query->queried_object_id, 'queried_object_id should match the Shop page ID.' );
	}

	/**
	 * Data provider for search ordering tests.
	 *
	 * @return array[] Each entry: [ search query string, whether relevance ordering is expected, description ].
	 */
	public function data_provider_search_ordering(): array {
		return array(
			'normal search'              => array( 'shirt', true, 'Normal search should use relevance ordering' ),
			'exclusion-only search'      => array( '-condebug', false, 'Exclusion-only search should not use relevance ordering' ),
			'empty search'               => array( '', false, 'Empty search should not use relevance ordering' ),
			'multiple exclusion terms'   => array( '-foo+-bar', false, 'Multiple exclusion terms should not use relevance ordering' ),
			'mixed positive + exclusion' => array( 'shirt+-condebug', true, 'Mixed search with positive terms should use relevance ordering' ),
			'bare dash'                  => array( '-', false, 'Bare dash search should not use relevance ordering' ),
			'comma-separated mixed'      => array( '-foo,bar', true, 'Comma-separated search with positive terms should use relevance ordering' ),
		);
	}

	/**
	 * @testdox Ordering args: $description.
	 * @dataProvider data_provider_search_ordering
	 *
	 * @param string $search           The search query string.
	 * @param bool   $expect_relevance Whether relevance ordering is expected.
	 * @param string $description      Test case description.
	 */
	public function test_get_catalog_ordering_args_search_ordering( string $search, bool $expect_relevance, string $description ): void {
		$sut = new WC_Query();

		$this->go_to( '/?s=' . rawurlencode( $search ) . '&post_type=product' );

		$result = $sut->get_catalog_ordering_args();

		if ( $expect_relevance ) {
			$this->assertSame( 'relevance', $result['orderby'], $description );
		} else {
			$this->assertNotEquals( 'relevance', $result['orderby'], $description );
		}
	}

	/**
	 * @testdox Ordering args should respect the wp_query_search_exclusion_prefix filter.
	 */
	public function test_get_catalog_ordering_args_respects_custom_exclusion_prefix(): void {
		$sut = new WC_Query();

		$custom_prefix = static function () {
			return '!';
		};
		add_filter( 'wp_query_search_exclusion_prefix', $custom_prefix );

		$this->go_to( '/?s=!foo&post_type=product' );

		$result = $sut->get_catalog_ordering_args();

		remove_filter( 'wp_query_search_exclusion_prefix', $custom_prefix );

		$this->assertNotEquals( 'relevance', $result['orderby'], 'Exclusion-only search with custom prefix should not use relevance ordering' );
	}

	/**
	 * @testdox Sitewide search includes or excludes products according to their catalog visibility setting.
	 *
	 * @dataProvider visibility_search_provider
	 *
	 * @param string $visibility       The catalog visibility setting to test.
	 * @param bool   $should_be_found  Whether the product is expected to appear in search results.
	 * @param string $expected_message The expected assertion message.
	 */
	public function test_search_respects_product_visibility( string $visibility, bool $should_be_found, string $expected_message ) {
		// Create a baseline product that should always appear in search.
		$visible_product = WC_Helper_Product::create_simple_product();
		$visible_product->set_name( 'Search Visible Product' );
		$visible_product->set_catalog_visibility( 'visible' );
		$visible_product->save();

		// Create the product under test with the visibility provided by the data provider.
		$test_product = WC_Helper_Product::create_simple_product();
		$test_product->set_name( 'Search Tested Product' );
		$test_product->set_catalog_visibility( $visibility );
		$test_product->save();

		// Save the previous main query and prepare for a new one.
		global $wp_the_query, $wp_query;
		$previous_wp_the_query = $wp_the_query;
		$previous_wp_query     = $wp_query;

		// Set the query as the main query before running so pre_get_posts fires with WC_Query's handler.
		$query        = new WP_Query();
		$wp_the_query = $query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$wp_query     = $query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$query->query( array( 's' => 'Search' ) );
		$found_ids = wp_list_pluck( $query->posts, 'ID' );

		$this->assertContains( $visible_product->get_id(), $found_ids, 'Visible product should always appear in search results' );

		if ( $should_be_found ) {
			$this->assertContains( $test_product->get_id(), $found_ids, $expected_message );
		} else {
			$this->assertNotContains( $test_product->get_id(), $found_ids, $expected_message );
		}

		// Cleanup.
		$wp_the_query = $previous_wp_the_query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$wp_query     = $previous_wp_query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$visible_product->delete( true );
		$test_product->delete( true );
	}

	/**
	 * Data provider for visibility-based search tests.
	 *
	 * @return array
	 */
	public function visibility_search_provider(): array {
		return array(
			'catalog visibility (shop only)' => array( 'catalog', false, 'Product with catalog-only visibility should not appear in search results' ),
			'hidden visibility'              => array( 'hidden', false, 'Product with hidden visibility should not appear in search results' ),
			'search visibility'              => array( 'search', true, 'Product with search-only visibility should appear in search results' ),
		);
	}

	/**
	 * @testdox Sitewide search excludes hidden products while continuing to return regular posts.
	 */
	public function test_search_excludes_hidden_products_but_keeps_other_post_types() {
		$hidden_product = WC_Helper_Product::create_simple_product();
		$hidden_product->set_name( 'Search Hidden Companion Product' );
		$hidden_product->set_catalog_visibility( 'hidden' );
		$hidden_product->save();

		$post_id = wp_insert_post(
			array(
				'post_type'    => 'post',
				'post_status'  => 'publish',
				'post_title'   => 'Search Regular Post',
				'post_content' => 'Body content referencing Search.',
			)
		);

		global $wp_the_query, $wp_query;
		$previous_wp_the_query = $wp_the_query;
		$previous_wp_query     = $wp_query;

		$query        = new WP_Query();
		$wp_the_query = $query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$wp_query     = $query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$query->query( array( 's' => 'Search' ) );
		$found_ids = wp_list_pluck( $query->posts, 'ID' );

		$this->assertContains( $post_id, $found_ids, 'Regular posts should still appear in sitewide search results' );
		$this->assertNotContains( $hidden_product->get_id(), $found_ids, 'Hidden products should be filtered out of sitewide search results' );

		$wp_the_query = $previous_wp_the_query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$wp_query     = $previous_wp_query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		wp_delete_post( $post_id, true );
		$hidden_product->delete( true );
	}

	/**
	 * @testdox A tax_query set by another plugin or hook before WC_Query's pre_get_posts survives the visibility merge.
	 */
	public function test_search_preserves_existing_tax_query() {
		$existing_clause = array(
			'taxonomy' => 'category',
			'field'    => 'slug',
			'terms'    => array( 'uncategorized' ),
		);

		// Hook at priority 5 so it runs before WC_Query::pre_get_posts (default priority 10).
		$hook = function ( $q ) use ( $existing_clause ) {
			if ( $q->is_search() ) {
				$q->set( 'tax_query', array( $existing_clause ) );
			}
		};
		add_action( 'pre_get_posts', $hook, 5 );

		global $wp_the_query, $wp_query;
		$previous_wp_the_query = $wp_the_query;
		$previous_wp_query     = $wp_query;

		$query        = new WP_Query();
		$wp_the_query = $query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$wp_query     = $query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$query->query( array( 's' => 'Search' ) );

		$tax_query = $query->get( 'tax_query' );
		$this->assertIsArray( $tax_query, 'Tax query should be an array after WC_Query merges its clause.' );
		$this->assertContains( $existing_clause, $tax_query, 'Pre-existing tax_query clause should survive the merge.' );

		$product_visibility_terms = wc_get_product_visibility_term_ids();
		$exclude_term_id          = (int) $product_visibility_terms['exclude-from-search'];
		$visibility_clause        = null;
		foreach ( $tax_query as $clause ) {
			if ( is_array( $clause ) && isset( $clause['taxonomy'] ) && 'product_visibility' === $clause['taxonomy'] ) {
				$visibility_clause = $clause;
				break;
			}
		}
		$this->assertNotNull( $visibility_clause, 'WC_Query should append the product_visibility exclusion clause to the existing tax_query.' );
		$this->assertSame( 'term_taxonomy_id', $visibility_clause['field'], 'Visibility clause should match by term_taxonomy_id.' );
		$this->assertSame( array( $exclude_term_id ), $visibility_clause['terms'], 'Visibility clause should target the exclude-from-search term.' );
		$this->assertSame( 'NOT IN', $visibility_clause['operator'], 'Visibility clause should use the NOT IN operator.' );

		remove_action( 'pre_get_posts', $hook, 5 );
		$wp_the_query = $previous_wp_the_query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$wp_query     = $previous_wp_query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	}

	/**
	 * @testdox A non-search listing with a post_type list containing product excludes products hidden from the catalog.
	 */
	public function test_post_type_list_listing_excludes_products_hidden_from_catalog() {
		$visible_product = WC_Helper_Product::create_simple_product();
		$visible_product->set_catalog_visibility( 'visible' );
		$visible_product->save();

		$hidden_product = WC_Helper_Product::create_simple_product();
		$hidden_product->set_catalog_visibility( 'hidden' );
		$hidden_product->save();

		$search_only_product = WC_Helper_Product::create_simple_product();
		$search_only_product->set_catalog_visibility( 'search' );
		$search_only_product->save();

		global $wp_the_query, $wp_query;
		$previous_wp_the_query = $wp_the_query;
		$previous_wp_query     = $wp_query;

		$query        = new WP_Query();
		$wp_the_query = $query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$wp_query     = $query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$query->query( array( 'post_type' => array( 'product' ) ) );
		$found_ids = wp_list_pluck( $query->posts, 'ID' );

		$this->assertContains( $visible_product->get_id(), $found_ids, 'Visible products should be listed.' );
		$this->assertNotContains( $hidden_product->get_id(), $found_ids, 'Hidden products should not be listed.' );
		$this->assertNotContains( $search_only_product->get_id(), $found_ids, 'Search-only products should not be listed in a catalog listing.' );

		$wp_the_query = $previous_wp_the_query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$wp_query     = $previous_wp_query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$visible_product->delete( true );
		$hidden_product->delete( true );
		$search_only_product->delete( true );
	}

	/**
	 * @testdox A post_type list listing ANDs the catalog visibility exclusion with an OR tax_query set by an earlier callback.
	 */
	public function test_post_type_list_listing_ands_visibility_exclusion_with_or_tax_query() {
		$category_a = self::factory()->term->create( array( 'taxonomy' => 'product_cat' ) );
		$category_b = self::factory()->term->create( array( 'taxonomy' => 'product_cat' ) );
		$category_c = self::factory()->term->create( array( 'taxonomy' => 'product_cat' ) );

		$visible_in_category = WC_Helper_Product::create_simple_product();
		$visible_in_category->set_catalog_visibility( 'visible' );
		$visible_in_category->set_category_ids( array( $category_a ) );
		$visible_in_category->save();

		$visible_outside_categories = WC_Helper_Product::create_simple_product();
		$visible_outside_categories->set_catalog_visibility( 'visible' );
		$visible_outside_categories->set_category_ids( array( $category_c ) );
		$visible_outside_categories->save();

		$hidden_in_category = WC_Helper_Product::create_simple_product();
		$hidden_in_category->set_catalog_visibility( 'hidden' );
		$hidden_in_category->set_category_ids( array( $category_b ) );
		$hidden_in_category->save();

		// Hook at priority 5 so it runs before WC_Query::pre_get_posts (default priority 10).
		$hook = function ( $q ) use ( $category_a, $category_b ) {
			if ( $q->is_main_query() ) {
				$q->set(
					'tax_query',
					array(
						'relation' => 'OR',
						array(
							'taxonomy' => 'product_cat',
							'field'    => 'term_id',
							'terms'    => array( $category_a ),
						),
						array(
							'taxonomy' => 'product_cat',
							'field'    => 'term_id',
							'terms'    => array( $category_b ),
						),
					)
				);
			}
		};
		add_action( 'pre_get_posts', $hook, 5 );

		global $wp_the_query, $wp_query;
		$previous_wp_the_query = $wp_the_query;
		$previous_wp_query     = $wp_query;

		$query        = new WP_Query();
		$wp_the_query = $query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$wp_query     = $query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$query->query( array( 'post_type' => array( 'product' ) ) );
		$found_ids = wp_list_pluck( $query->posts, 'ID' );

		$this->assertContains( $visible_in_category->get_id(), $found_ids, 'Visible products in a matching category should be listed.' );
		$this->assertNotContains( $visible_outside_categories->get_id(), $found_ids, 'Visible products outside the matching categories should not be listed.' );
		$this->assertNotContains( $hidden_in_category->get_id(), $found_ids, 'Hidden products in a matching category should not be listed.' );

		remove_action( 'pre_get_posts', $hook, 5 );
		$wp_the_query = $previous_wp_the_query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$wp_query     = $previous_wp_query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	}
}
