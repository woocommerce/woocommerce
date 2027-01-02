<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Blocks\StoreApi\Utilities;

use Automattic\WooCommerce\StoreApi\Utilities\ProductQuery;
use Automattic\WooCommerce\Tests\Blocks\Helpers\FixtureData;

/**
 * Unit tests for the ProductQuery class.
 */
class ProductQueryTest extends \WC_Unit_Test_Case {

	/**
	 * @var ProductQuery
	 */
	private ProductQuery $product_query;

	/**
	 * Setup test data. Called before every test.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->product_query = new ProductQuery();
		wp_cache_delete( 'last_modified', 'wc_products' );
	}

	/**
	 * @testdox get_last_modified returns null when no products exist.
	 */
	public function test_get_last_modified_returns_null_when_no_products(): void {
		global $wpdb;

		// Temporarily remove all product posts to test the null case.
		$original_posts = $wpdb->get_results(
			"SELECT ID, post_type, post_status FROM {$wpdb->posts} WHERE post_type IN ('product', 'product_variation')"
		);
		$wpdb->query(
			"UPDATE {$wpdb->posts} SET post_type = '_tmp_hidden' WHERE post_type IN ('product', 'product_variation')"
		);

		$result = $this->product_query->get_last_modified();

		// Restore original posts.
		$wpdb->query(
			"UPDATE {$wpdb->posts} SET post_type = REPLACE(post_type, '_tmp_hidden', '') WHERE post_type = '_tmp_hidden'"
		);

		// Restore correct post types from the saved data.
		foreach ( $original_posts as $post ) {
			$wpdb->update( $wpdb->posts, array( 'post_type' => $post->post_type ), array( 'ID' => $post->ID ) );
		}

		$this->assertNull( $result );
	}

	/**
	 * @testdox get_last_modified returns an HTTP-date formatted string.
	 */
	public function test_get_last_modified_returns_http_date_format(): void {
		$fixtures = new FixtureData();
		$fixtures->get_simple_product(
			array(
				'name'          => 'Test Product',
				'regular_price' => 10,
			)
		);

		$result = $this->product_query->get_last_modified();

		$this->assertNotNull( $result );
		$this->assertStringEndsWith( 'GMT', $result );
		// Verify it parses as a valid date.
		$this->assertNotFalse( strtotime( $result ) );
	}

	/**
	 * @testdox get_last_modified caches the result in the object cache.
	 */
	public function test_get_last_modified_caches_result(): void {
		$fixtures = new FixtureData();
		$fixtures->get_simple_product(
			array(
				'name'          => 'Test Product',
				'regular_price' => 10,
			)
		);

		// First call seeds the cache.
		$result = $this->product_query->get_last_modified();

		// Verify cache is populated.
		$cached = wp_cache_get( 'last_modified', 'wc_products' );
		$this->assertNotFalse( $cached );
		$this->assertSame( $result, $cached );
	}

	/**
	 * @testdox get_last_modified returns cached value without querying the database.
	 */
	public function test_get_last_modified_uses_cached_value(): void {
		$sentinel = 'Thu, 01 Jan 2099 00:00:00 GMT';
		wp_cache_set( 'last_modified', $sentinel, 'wc_products' );

		$result = $this->product_query->get_last_modified();

		$this->assertSame( $sentinel, $result );
	}

	/**
	 * @testdox Cache is invalidated when a product post cache is cleaned.
	 */
	public function test_cache_invalidated_on_product_change(): void {
		$fixtures = new FixtureData();
		$product  = $fixtures->get_simple_product(
			array(
				'name'          => 'Test Product',
				'regular_price' => 10,
			)
		);

		// Seed the cache.
		$this->product_query->get_last_modified();
		$this->assertNotFalse( wp_cache_get( 'last_modified', 'wc_products' ) );

		// Simulate product change — clean_post_cache fires WC_Post_Data::invalidate_products_last_modified.
		clean_post_cache( $product->get_id() );

		$this->assertFalse( wp_cache_get( 'last_modified', 'wc_products' ) );
	}

	/**
	 * @testdox Cache is invalidated when a product variation post cache is cleaned.
	 */
	public function test_cache_invalidated_on_variation_change(): void {
		$fixtures = new FixtureData();
		$product  = $fixtures->get_simple_product(
			array(
				'name'          => 'Test Product',
				'regular_price' => 10,
			)
		);

		// Create a variation post directly to avoid complex variable product setup.
		$variation_id = wp_insert_post(
			array(
				'post_type'   => 'product_variation',
				'post_parent' => $product->get_id(),
				'post_status' => 'publish',
			)
		);

		// Seed the cache.
		$this->product_query->get_last_modified();
		$this->assertNotFalse( wp_cache_get( 'last_modified', 'wc_products' ) );

		// Clean variation post cache.
		clean_post_cache( $variation_id );

		$this->assertFalse( wp_cache_get( 'last_modified', 'wc_products' ) );
	}

	/**
	 * @testdox Cache is NOT invalidated when a non-product post cache is cleaned.
	 */
	public function test_cache_not_invalidated_on_non_product_change(): void {
		$fixtures = new FixtureData();
		$fixtures->get_simple_product(
			array(
				'name'          => 'Test Product',
				'regular_price' => 10,
			)
		);

		// Seed the cache.
		$this->product_query->get_last_modified();
		$cached_value = wp_cache_get( 'last_modified', 'wc_products' );
		$this->assertNotFalse( $cached_value );

		// Create and clean a regular post.
		$post_id = wp_insert_post(
			array(
				'post_title'  => 'Regular Post',
				'post_type'   => 'post',
				'post_status' => 'publish',
			)
		);
		clean_post_cache( $post_id );

		$this->assertSame( $cached_value, wp_cache_get( 'last_modified', 'wc_products' ) );
	}

	/**
	 * @testdox get_last_modified re-seeds cache from DB after invalidation.
	 */
	public function test_get_last_modified_reseeds_after_invalidation(): void {
		$fixtures = new FixtureData();
		$product  = $fixtures->get_simple_product(
			array(
				'name'          => 'Test Product',
				'regular_price' => 10,
			)
		);

		// Seed the cache.
		$first_result = $this->product_query->get_last_modified();

		// Invalidate.
		clean_post_cache( $product->get_id() );

		// Next call should re-query DB and re-seed.
		$second_result = $this->product_query->get_last_modified();

		$this->assertNotNull( $second_result );
		$this->assertNotFalse( wp_cache_get( 'last_modified', 'wc_products' ) );
	}

	/**
	 * @testdox Slug filters containing double quotes are safely prepared when NO_BACKSLASH_ESCAPES is enabled.
	 */
	public function test_slug_filter_with_double_quote_is_prepared_with_no_backslash_escapes(): void {
		global $wpdb;

		$fixtures = new FixtureData();
		$product  = $fixtures->get_simple_product(
			array(
				'name' => 'Slug filter product',
				'slug' => 'slug-filter-product',
			)
		);
		$sql_mode = $wpdb->get_var( 'SELECT @@SESSION.sql_mode' );

		try {
			$wpdb->query( "SET SESSION sql_mode = 'NO_BACKSLASH_ESCAPES'" );
			$this->assertSame( 'NO_BACKSLASH_ESCAPES', $wpdb->get_var( 'SELECT @@SESSION.sql_mode' ), 'The test requires NO_BACKSLASH_ESCAPES.' );
			$matching_ids = $this->get_product_ids_for_slug_filter( $product->get_slug() . '"' );
			$last_error   = $wpdb->last_error;
		} finally {
			$wpdb->query( $wpdb->prepare( 'SET SESSION sql_mode = %s', $sql_mode ) );
		}

		$this->assertSame( '', $last_error, 'The slug filter query should remain valid SQL.' );
		$this->assertNotContains( $product->get_id(), $matching_ids, 'The slug value must be matched literally.' );
	}

	/**
	 * @testdox Slug filters support single and comma-separated values when NO_BACKSLASH_ESCAPES is enabled.
	 */
	public function test_slug_filter_supports_valid_values_with_no_backslash_escapes(): void {
		global $wpdb;

		$fixtures = new FixtureData();
		$product1 = $fixtures->get_simple_product(
			array(
				'name' => 'First slug filter product',
				'slug' => 'first-slug-filter-product',
			)
		);
		$product2 = $fixtures->get_simple_product(
			array(
				'name' => 'Second slug filter product',
				'slug' => 'second-slug-filter-product',
			)
		);
		$sql_mode = $wpdb->get_var( 'SELECT @@SESSION.sql_mode' );

		try {
			$wpdb->query( "SET SESSION sql_mode = 'NO_BACKSLASH_ESCAPES'" );
			$single_slug_ids   = $this->get_product_ids_for_slug_filter( $product1->get_slug() );
			$multiple_slug_ids = $this->get_product_ids_for_slug_filter( $product1->get_slug() . ',' . $product2->get_slug() );
		} finally {
			$wpdb->query( $wpdb->prepare( 'SET SESSION sql_mode = %s', $sql_mode ) );
		}

		$this->assertSame( array( $product1->get_id() ), $single_slug_ids, 'A single slug should return the matching product.' );
		$this->assertEqualsCanonicalizing(
			array( $product1->get_id(), $product2->get_id() ),
			$multiple_slug_ids,
			'Comma-separated slugs should return all matching products.'
		);
	}

	/**
	 * on_sale=true combined with include must intersect: only the included products that are on sale.
	 */
	public function test_on_sale_true_intersects_with_include(): void {
		set_transient( 'wc_products_onsale', array( 55, 66, 77 ) );

		$request = new \WP_REST_Request( 'GET', '/wc/store/v1/products' );
		$request->set_param( 'on_sale', true );
		$request->set_param( 'include', array( 55, 101 ) );

		$args = $this->product_query->prepare_objects_query( $request );

		$this->assertEqualsCanonicalizing( array( 55 ), $args['post__in'] );
	}

	/**
	 * on_sale=true with an include list that contains no on-sale products must return nothing, not the include list.
	 */
	public function test_on_sale_true_is_not_ignored_when_include_has_no_on_sale_products(): void {
		set_transient( 'wc_products_onsale', array( 55, 66 ) );

		$request = new \WP_REST_Request( 'GET', '/wc/store/v1/products' );
		$request->set_param( 'on_sale', true );
		$request->set_param( 'include', array( 101, 102 ) );

		$args = $this->product_query->prepare_objects_query( $request );

		$this->assertSame( array( 0 ), $args['post__in'] );
	}

	/**
	 * on_sale=false combined with exclude must merge: exclude the explicit list plus every on-sale product.
	 */
	public function test_on_sale_false_merges_on_sale_ids_into_exclude(): void {
		set_transient( 'wc_products_onsale', array( 55, 66 ) );

		$request = new \WP_REST_Request( 'GET', '/wc/store/v1/products' );
		$request->set_param( 'on_sale', false );
		$request->set_param( 'exclude', array( 99 ) );

		$args = $this->product_query->prepare_objects_query( $request );

		$this->assertEqualsCanonicalizing( array( 99, 55, 66 ), $args['post__not_in'] );
	}

	/**
	 * on_sale=false combined with include must remove the on-sale products from post__in, because WP_Query ignores post__not_in when post__in is set.
	 */
	public function test_on_sale_false_removes_on_sale_products_from_include(): void {
		set_transient( 'wc_products_onsale', array( 55, 66 ) );

		$request = new \WP_REST_Request( 'GET', '/wc/store/v1/products' );
		$request->set_param( 'on_sale', false );
		$request->set_param( 'include', array( 55, 101 ) );

		$args = $this->product_query->prepare_objects_query( $request );

		$this->assertSame( array( 101 ), $args['post__in'] );
	}

	/**
	 * on_sale=true combined with exclude must remove the excluded products from post__in.
	 */
	public function test_on_sale_true_removes_excluded_products(): void {
		set_transient( 'wc_products_onsale', array( 55, 66, 77 ) );

		$request = new \WP_REST_Request( 'GET', '/wc/store/v1/products' );
		$request->set_param( 'on_sale', true );
		$request->set_param( 'exclude', array( 66 ) );

		$args = $this->product_query->prepare_objects_query( $request );

		$this->assertEqualsCanonicalizing( array( 55, 77 ), $args['post__in'] );
	}

	/**
	 * The related filter must return no products when none of the included products are related, not every product.
	 */
	public function test_related_filter_with_empty_intersection_returns_no_products(): void {
		$fixtures = new FixtureData();
		$anchor   = $fixtures->get_simple_product( array( 'name' => 'Related anchor' ) );

		$callback = static function () {
			return array( 55, 66 );
		};
		add_filter( 'woocommerce_related_products', $callback );

		$request = new \WP_REST_Request( 'GET', '/wc/store/v1/products' );
		$request->set_param( 'related', $anchor->get_id() );
		$request->set_param( 'include', array( 101 ) );

		$args = $this->product_query->prepare_objects_query( $request );

		remove_filter( 'woocommerce_related_products', $callback );

		$this->assertSame( array( 0 ), $args['post__in'] );
	}

	/**
	 * @testdox Taxonomy filters work for product taxonomies that are also registered for other post types.
	 */
	public function test_taxonomy_filter_supports_taxonomy_registered_for_multiple_object_types(): void {
		$taxonomy = 'test_multi_object_tax';
		register_taxonomy( $taxonomy, array( 'product', 'product_variation' ) );

		try {
			$fixtures      = new FixtureData();
			$alpha_product = $fixtures->get_simple_product( array( 'name' => 'Alpha product' ) );
			$beta_product  = $fixtures->get_simple_product( array( 'name' => 'Beta product' ) );
			wp_set_object_terms( $alpha_product->get_id(), 'alpha', $taxonomy );
			wp_set_object_terms( $beta_product->get_id(), 'beta', $taxonomy );

			$request = new \WP_REST_Request( 'GET', '/wc/store/v1/products' );
			$request->set_param( 'include', array( $alpha_product->get_id(), $beta_product->get_id() ) );
			$request->set_param( '_unstable_tax_' . $taxonomy, array( 'alpha' ) );

			$results = $this->product_query->get_results( $request );
		} finally {
			unregister_taxonomy( $taxonomy );
		}

		$this->assertSame( array( $alpha_product->get_id() ), $results['results'], 'Only the product assigned the requested term should be returned.' );
	}

	/**
	 * @testdox Taxonomy filters on variations use terms for taxonomies that are registered for variations.
	 */
	public function test_variation_taxonomy_filter_supports_taxonomy_registered_for_variations(): void {
		$taxonomy = 'test_multi_object_tax';
		register_taxonomy( $taxonomy, array( 'product', 'product_variation' ) );

		try {
			$fixtures        = new FixtureData();
			$parent_product  = $fixtures->get_variable_product( array() );
			$alpha_variation = $fixtures->get_variation_product( $parent_product->get_id() );
			$beta_variation  = $fixtures->get_variation_product( $parent_product->get_id() );
			wp_set_object_terms( $alpha_variation->get_id(), 'alpha', $taxonomy );
			wp_set_object_terms( $beta_variation->get_id(), 'beta', $taxonomy );

			$request = new \WP_REST_Request( 'GET', '/wc/store/v1/products' );
			$request->set_param( 'type', 'variation' );
			$request->set_param( 'include', array( $alpha_variation->get_id(), $beta_variation->get_id() ) );
			$request->set_param( '_unstable_tax_' . $taxonomy, array( 'alpha' ) );

			$results = $this->product_query->get_results( $request );
		} finally {
			unregister_taxonomy( $taxonomy );
		}

		$this->assertSame( array( $alpha_variation->get_id() ), $results['results'], 'Only the variation assigned the requested term should be returned.' );
	}

	/**
	 * @testdox Attribute filters on variations use attribute meta even when the attribute taxonomy is registered for variations.
	 */
	public function test_variation_attribute_filter_uses_meta_when_attribute_is_registered_for_variations(): void {
		$fixtures  = new FixtureData();
		$attribute = $fixtures->get_product_attribute( 'variation-registered', array( 'red', 'blue' ) );
		$taxonomy  = $attribute['attribute_taxonomy'];
		register_taxonomy_for_object_type( $taxonomy, 'product_variation' );

		$parent_product = $fixtures->get_variable_product( array(), array( $attribute ) );
		$red_variation  = $fixtures->get_variation_product( $parent_product->get_id(), array( $taxonomy => 'red' ) );
		$blue_variation = $fixtures->get_variation_product( $parent_product->get_id(), array( $taxonomy => 'blue' ) );

		$request = new \WP_REST_Request( 'GET', '/wc/store/v1/products' );
		$request->set_param( 'type', 'variation' );
		$request->set_param( 'include', array( $red_variation->get_id(), $blue_variation->get_id() ) );
		$request->set_param(
			'attributes',
			array(
				array(
					'attribute' => $taxonomy,
					'slug'      => array( 'red' ),
				),
			)
		);

		$results = $this->product_query->get_results( $request );

		$this->assertSame( array( $red_variation->get_id() ), $results['results'], 'Only the variation with the requested attribute value should be returned.' );
	}

	/**
	 * @testdox Variations can be filtered by more than one attribute, each with its own operator.
	 *
	 * @testWith ["in", "in", "red-large"]
	 *           ["in", "not_in", "red-small"]
	 *           ["not_in", "in", "blue-large"]
	 *           ["not_in", "not_in", "blue-small"]
	 *
	 * @param string $color_operator Operator for the color filter, which requests red.
	 * @param string $size_operator  Operator for the size filter, which requests large.
	 * @param string $expected       Key of the only variation that should match.
	 */
	public function test_variation_filter_supports_multiple_attributes( string $color_operator, string $size_operator, string $expected ): void {
		$fixtures = new FixtureData();
		$color    = $fixtures->get_product_attribute( 'multi-color', array( 'red', 'blue' ) );
		$size     = $fixtures->get_product_attribute( 'multi-size', array( 'small', 'large' ) );
		$parent   = $fixtures->get_variable_product( array(), array( $color, $size ) );

		$variation_ids = array();
		foreach ( array( 'red', 'blue' ) as $color_slug ) {
			foreach ( array( 'small', 'large' ) as $size_slug ) {
				$variation = $fixtures->get_variation_product(
					$parent->get_id(),
					array(
						$color['attribute_taxonomy'] => "$color_slug-slug",
						$size['attribute_taxonomy']  => "$size_slug-slug",
					)
				);

				$variation_ids[ "$color_slug-$size_slug" ] = $variation->get_id();
			}
		}

		$request = new \WP_REST_Request( 'GET', '/wc/store/v1/products' );
		$request->set_param( 'type', 'variation' );
		$request->set_param( 'include', array_values( $variation_ids ) );
		$request->set_param(
			'attributes',
			array(
				array(
					'attribute' => $color['attribute_taxonomy'],
					'slug'      => array( 'red-slug' ),
					'operator'  => $color_operator,
				),
				array(
					'attribute' => $size['attribute_taxonomy'],
					'slug'      => array( 'large-slug' ),
					'operator'  => $size_operator,
				),
			)
		);

		$results = $this->product_query->get_results( $request );

		$this->assertSame( array( $variation_ids[ $expected ] ), $results['results'], 'Only the variation matching both attribute filters should be returned.' );
	}

	/**
	 * Get product IDs matched by a Store API slug filter.
	 *
	 * @param string $slug_filter Slug filter value.
	 * @return int[]
	 */
	private function get_product_ids_for_slug_filter( string $slug_filter ): array {
		global $wpdb;

		$wp_query = new \WP_Query();
		$wp_query->set( 'slug', $slug_filter );
		$clauses = $this->product_query->add_query_clauses(
			array(
				'join'  => '',
				'where' => '',
			),
			$wp_query
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- The slug query clause is prepared by ProductQuery.
		return array_map( 'intval', $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'product'{$clauses['where']}" ) );
	}
}
