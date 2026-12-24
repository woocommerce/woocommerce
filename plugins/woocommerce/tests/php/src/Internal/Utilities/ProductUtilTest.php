<?php

declare(strict_types=1);

namespace Automattic\WooCommerce\Tests\Internal\Utilities;

use Automattic\WooCommerce\Enums\ProductStatus;
use Automattic\WooCommerce\Enums\ProductStockStatus;
use Automattic\WooCommerce\Admin\API\Reports\Stock\Controller as StockController;
use Automattic\WooCommerce\Caches\ProductCountCache;
use Automattic\WooCommerce\Internal\Utilities\ActionSchedulerUtil;
use Automattic\WooCommerce\Internal\Utilities\ProductUtil;
use Automattic\WooCommerce\RestApi\UnitTests\Helpers\ProductHelper;
use Automattic\WooCommerce\StoreApi\Utilities\ProductQuery;

/**
 * Tests for the internal ProductUtil class.
 */
class ProductUtilTest extends \WC_Unit_Test_Case {
	/**
	 * @testdox Filtered URL quantities respect explicit button quantities and sold-individually limits.
	 * @testWith [null, 30]
	 *           [10, 10]
	 *           [30, 30]
	 *           [null, 1, true]
	 * @param int|null $quantity Explicit button quantity.
	 * @param int      $expected Expected quantity.
	 * @param bool     $sold_individually Whether the product is sold individually.
	 */
	public function test_catalog_button_preserves_filtered_url_quantity( ?int $quantity, int $expected, bool $sold_individually = false ): void {
		$product = \WC_Helper_Product::create_simple_product();
		$product->set_sold_individually( $sold_individually );
		$sut        = wc_get_container()->get( ProductUtil::class );
		$minimum    = static fn() => 10;
		$url_filter = static fn( $url ) => add_query_arg(
			array(
				'quantity' => '030',
				'custom'   => 'a b',
			),
			$url
		);
		add_filter( 'woocommerce_quantity_input_min', $minimum );
		add_filter( 'woocommerce_product_add_to_cart_url', $url_filter );
		try {
			$url  = $product->add_to_cart_url();
			$data = $sut->get_catalog_add_to_cart_button_data( $product, $quantity );
		} finally {
			remove_filter( 'woocommerce_quantity_input_min', $minimum );
			remove_filter( 'woocommerce_product_add_to_cart_url', $url_filter );
		}
		$this->assertSame( $expected, $data['quantity'] );
		$expected_text = $expected > 1 ? 'Add ' . $expected . ' to cart' : 'Add to cart';
		$this->assertSame( $expected_text, $data['text'] );
		$this->assertStringContainsString( $expected_text . ':', $data['description'] );
		if ( 30 === $expected ) {
			$this->assertSame( $url, $data['url'], 'An unchanged quantity must preserve the filtered URL exactly.' );
		} else {
			parse_str( wp_parse_url( $data['url'], PHP_URL_QUERY ), $query );
			$this->assertSame( (string) $expected, $query['quantity'] );
			$this->assertSame( 'a b', $query['custom'], 'Other URL customizations must remain intact.' );
		}
	}

	/**
	 * @testdox Product cache cleanup can be scheduled when the loaded Action Scheduler lacks async actions.
	 */
	public function test_cleanup_supports_action_scheduler_without_async_actions(): void {
		$previous = wp_using_ext_object_cache();
		wp_using_ext_object_cache( true );
		ActionSchedulerUtil::reset_cache();
		$this->register_legacy_proxy_function_mocks(
			array( 'function_exists' => static fn( $name ) => 'as_enqueue_async_action' !== $name && function_exists( $name ) )
		);
		add_filter( 'pre_as_enqueue_async_action', '__return_zero' );

		try {
			$this->assertTrue( wc_get_container()->get( ProductUtil::class )->schedule_product_transient_cleanup() );
			$this->assertTrue( as_has_scheduled_action( 'woocommerce_delete_product_transients_batch', array( 0 ), 'woocommerce' ) );
		} finally {
			ActionSchedulerUtil::reset_cache();
			wp_using_ext_object_cache( $previous );
		}
	}

	/**
	 * @testdox A product transient cleanup batch fails when it cannot schedule the next batch.
	 */
	public function test_cleanup_batch_fails_when_next_batch_cannot_be_scheduled(): void {
		\WC_Helper_Product::insert_product_post_rows( ProductUtil::TRANSIENT_CLEANUP_BATCH_SIZE );
		$previous = wp_using_ext_object_cache();
		wp_using_ext_object_cache( true );
		add_filter( 'pre_as_enqueue_async_action', '__return_zero' );

		try {
			$this->expectException( \RuntimeException::class );
			wc_get_container()->get( ProductUtil::class )->handle_woocommerce_delete_product_transients_batch( 0 );
		} finally {
			wp_using_ext_object_cache( $previous );
		}
	}

	/**
	 * @testdox prime_image_caches accepts a collection with string keys.
	 */
	public function test_prime_image_caches_accepts_string_keyed_collection(): void {
		$featured_id = self::factory()->post->create( array( 'post_type' => 'attachment' ) );
		$gallery_id  = self::factory()->post->create( array( 'post_type' => 'attachment' ) );
		$product     = \WC_Helper_Product::create_simple_product();
		$product->set_image_id( $featured_id );
		$product->set_gallery_image_ids( array( $gallery_id ) );
		$product->save();
		clean_post_cache( $featured_id );
		clean_post_cache( $gallery_id );
		$sut = wc_get_container()->get( ProductUtil::class );

		$sut->prime_image_caches( array( 'first' => $product ) );

		$this->assertNotFalse( wp_cache_get( $featured_id, 'posts' ), 'The featured image post should be cached' );
		$this->assertNotFalse( wp_cache_get( $gallery_id, 'posts' ), 'The gallery image post should be cached' );
	}

	/**
	 * @testdox get_product_id extracts IDs from the product references accepted by the factory.
	 */
	public function test_get_product_id_extracts_product_references(): void {
		$product = \WC_Helper_Product::create_simple_product();
		$sut     = wc_get_container()->get( ProductUtil::class );

		$this->assertSame( $product->get_id(), $sut->get_product_id( $product ) );
		$this->assertSame( $product->get_id(), $sut->get_product_id( get_post( $product->get_id() ) ) );
		$this->assertSame( $product->get_id(), $sut->get_product_id( (string) $product->get_id() ) );
	}

	/**
	 * @testdox get_product_id returns 0 for values without a product ID.
	 */
	public function test_get_product_id_returns_zero_without_id(): void {
		$sut = wc_get_container()->get( ProductUtil::class );

		$this->assertSame( 0, $sut->get_product_id( null ) );
		$this->assertSame( 0, $sut->get_product_id( 'abc' ) );
		$this->assertSame( 0, $sut->get_product_id( array( 'ID' => 1 ) ) );
		$this->assertSame( 0, $sut->get_product_id( (object) array( 'id' => 1 ) ) );
	}

	/**
	 * @testdox get_product_id ignores the global post when passed false.
	 */
	public function test_get_product_id_ignores_global_post_for_false(): void {
		$product  = \WC_Helper_Product::create_simple_product();
		$sut      = wc_get_container()->get( ProductUtil::class );
		$old_post = $GLOBALS['post'] ?? null;

		try {
			$GLOBALS['post'] = get_post( $product->get_id() ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored in finally.
			$this->assertSame( 0, $sut->get_product_id( false ) );
		} finally {
			$GLOBALS['post'] = $old_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the prior global.
		}
	}

	/**
	 * @testdox `get_counts_for_type` returns per-status counts for the given post type.
	 */
	public function test_get_counts_for_type_returns_per_status_counts(): void {
		$before = wc_get_container()->get( ProductUtil::class )->get_counts_for_type( 'product' );

		$published = \WC_Helper_Product::create_simple_product();
		$draft     = \WC_Helper_Product::create_simple_product( true, array( 'status' => ProductStatus::DRAFT ) );
		$pending   = \WC_Helper_Product::create_simple_product( true, array( 'status' => ProductStatus::PENDING ) );

		$after = wc_get_container()->get( ProductUtil::class )->get_counts_for_type( 'product' );

		$this->assertSame( ( $before[ ProductStatus::PUBLISH ] ?? 0 ) + 1, $after[ ProductStatus::PUBLISH ] );
		$this->assertSame( ( $before[ ProductStatus::DRAFT ] ?? 0 ) + 1, $after[ ProductStatus::DRAFT ] );
		$this->assertSame( ( $before[ ProductStatus::PENDING ] ?? 0 ) + 1, $after[ ProductStatus::PENDING ] );

		$published->delete( true );
		$draft->delete( true );
		$pending->delete( true );
	}

	/**
	 * Data provider for injected status types that PHP may coerce when used as array keys.
	 *
	 * @return array
	 */
	public function provider_injected_status_types(): array {
		return array(
			'integer status (42)'   => array( 42, 7 ),
			'string status (42)'    => array( '42', 7 ),
			'string status (valid)' => array( 'custom-status', 25 ),
		);
	}

	/**
	 * @testdox get_counts_for_type normalizes injected status keys to strings and populates cache with integer values.
	 * @dataProvider provider_injected_status_types
	 *
	 * @param mixed $injected_status The status key to inject via wp_count_posts filter.
	 * @param int   $injected_count  The count value for the injected status.
	 */
	public function test_get_counts_for_type_normalizes_and_caches_injected_status( $injected_status, int $injected_count ): void {
		$cache = wc_get_container()->get( ProductCountCache::class );
		$cache->flush( 'product' );

		$filter = function ( $counts ) use ( $injected_status, $injected_count ) {
			$counts->{$injected_status} = $injected_count;
			return $counts;
		};
		add_filter( 'wp_count_posts', $filter, 10, 1 );
		wp_cache_delete( 'posts-product', 'counts' );

		try {
			$result = wc_get_container()->get( ProductUtil::class )->get_counts_for_type( 'product' );
		} finally {
			remove_filter( 'wp_count_posts', $filter, 10 );
		}

		// Second call without the filter — if the injected status is present, it came from cache.
		$cached = wc_get_container()->get( ProductUtil::class )->get_counts_for_type( 'product' );

		$this->assertSame( $result, $cached );
		$this->assertSame( $injected_count, $cached[ $injected_status ] );
		$this->assertSame( $injected_count, $cached[ (string) $injected_status ] );
	}

	/**
	 * @testdox delete_product_transients_for_products deletes fixed-name transients once and fires hooks once per product.
	 */
	public function test_delete_product_transients_for_products_deletes_fixed_transients_and_fires_hooks() {
		$product_ids = array( 0, 123, 123, 456 );
		$deleted_ids = array();
		$track_hook  = static function ( $product_id ) use ( &$deleted_ids ) {
			$deleted_ids[] = (int) $product_id;
		};

		set_transient( 'wc_products_onsale', 'before' );
		set_transient( 'product-transient-version', 'before' );
		set_transient( 'product_query-transient-version', 'before' );
		add_action( 'woocommerce_delete_product_transients', $track_hook );
		try {
			wc_get_container()->get( ProductUtil::class )->delete_product_transients_for_products( $product_ids );
		} finally {
			remove_action( 'woocommerce_delete_product_transients', $track_hook );
		}

		$this->assertSame( array( 0, 123, 456 ), $deleted_ids );
		$this->assertNotSame( 'before', get_transient( 'wc_products_onsale' ) );
		$this->assertNotSame( 'before', get_transient( 'product-transient-version' ) );
		$this->assertNotSame( 'before', get_transient( 'product_query-transient-version' ) );
	}

	/**
	 * @testdox delete_product_specific_transients deletes the transients for a product that is not a variation.
	 *
	 * @param bool $use_id True to pass the product id to delete_product_specific_transients, false to pass the product object.
	 *
	 * @testWith [true]
	 *           [false]
	 */
	public function test_delete_product_specific_transients_deletes_transients_for_simple_product( bool $use_id ) {
		$product        = ProductHelper::create_simple_product();
		$transient_name = 'wc_related_' . $product->get_id();
		set_transient( $transient_name, 'foobar' );

		wc_get_container()->get( ProductUtil::class )->delete_product_specific_transients( $use_id ? $product->get_id() : $product );

		$this->assertFalse( get_transient( $transient_name ) );
	}

	/**
	 * delete_product_specific_transients deletes the transients for a variation product and also for its parent.
	 *
	 * @param bool $use_id True to pass the product id to delete_product_specific_transients, false to pass the product object.
	 *
	 * @testWith [true]
	 *           [false]
	 */
	public function test_delete_product_specific_transients_deletes_transients_for_variation_and_parent( bool $use_id ) {
		$parent_product = ProductHelper::create_variation_product();
		$child_id       = $parent_product->get_children()[0];
		$child          = wc_get_product( $child_id );

		$parent_transient_name = 'wc_related_' . $parent_product->get_id();
		$child_transient_name  = 'wc_related_' . $child_id;

		set_transient( $parent_transient_name, 'foobar' );
		set_transient( $child_transient_name, 'foobar' );

		wc_get_container()->get( ProductUtil::class )->delete_product_specific_transients( $use_id ? $child_id : $child );

		$this->assertFalse( get_transient( $parent_transient_name ) );
		$this->assertFalse( get_transient( $child_transient_name ) );
	}

	/**
	 * @testdox delete_product_specific_transients_for_products deletes parent variation transients once for multiple variations.
	 */
	public function test_delete_product_specific_transients_for_products_coalesces_parent_variation_transient_deletes() {
		$parent_product  = ProductHelper::create_variation_product();
		$child_ids       = array_slice( $parent_product->get_children(), 0, 2 );
		$delete_attempts = 0;
		$track_deletes   = static function () use ( &$delete_attempts ) {
			++$delete_attempts;
		};

		add_action( 'delete_transient_wc_product_children_' . $parent_product->get_id(), $track_deletes );
		try {
			wc_get_container()->get( ProductUtil::class )->delete_product_specific_transients_for_products( $child_ids );
		} finally {
			remove_action( 'delete_transient_wc_product_children_' . $parent_product->get_id(), $track_deletes );
		}

		$this->assertSame( 1, $delete_attempts );
	}

	/**
	 * Join clauses that do not contain the wc_product_meta_lookup alias.
	 *
	 * %1$s is the prefixed lookup table name and %2$s is the posts table name.
	 *
	 * @return array<string, array<string>>
	 */
	public function provider_joins_without_the_lookup_alias(): array {
		return array(
			'empty clause'                     => array( '' ),
			'unrelated table join'             => array( ' LEFT JOIN unrelated_table unrelated ON %2$s.ID = unrelated.post_id ' ),
			'lookup table under another alias' => array( ' LEFT JOIN %1$s extension_lookup ON %2$s.ID = extension_lookup.product_id ' ),
		);
	}

	/**
	 * @testdox append_product_sorting_table_join appends the aliased lookup join when the clause does not contain the alias.
	 * @dataProvider provider_joins_without_the_lookup_alias
	 *
	 * @param string $join_template Join clause template.
	 */
	public function test_append_product_sorting_table_join_appends_when_the_alias_is_missing( string $join_template ): void {
		global $wpdb;
		$join = sprintf( $join_template, $wpdb->wc_product_meta_lookup, $wpdb->posts );

		$result = wc_get_container()->get( ProductUtil::class )->append_product_sorting_table_join( $join );

		if ( '' !== $join ) {
			$this->assertStringStartsWith( $join, $result, 'Existing joins should be preserved.' );
		}
		$this->assertStringContainsString(
			"LEFT JOIN {$wpdb->wc_product_meta_lookup} wc_product_meta_lookup ON {$wpdb->posts}.ID = wc_product_meta_lookup.product_id",
			$result,
			'The wc_product_meta_lookup alias should be joined whenever the clause does not already define it, even when other joins to the table exist.'
		);
	}

	/**
	 * @testdox Non-string query clauses are normalized before appending the lookup join.
	 * @testWith [null]
	 *           [false]
	 *           [0]
	 *           [true]
	 *           [1.5]
	 *           [[]]
	 *
	 * @param mixed $join Filtered join clause.
	 */
	public function test_append_product_sorting_table_join_normalizes_non_strings( $join ): void {
		global $wpdb;

		$result = wc_get_container()->get( ProductUtil::class )->append_product_sorting_table_join( $join );

		$this->assertSame(
			" LEFT JOIN {$wpdb->wc_product_meta_lookup} wc_product_meta_lookup ON $wpdb->posts.ID = wc_product_meta_lookup.product_id ",
			$result,
			'Non-string input must not produce an invalid SQL prefix.'
		);
	}

	/**
	 * @testdox A stringable query clause retains its join without duplicating the lookup alias.
	 */
	public function test_append_product_sorting_table_join_preserves_stringable_clause(): void {
		$join = new class() {
			/**
			 * Return an existing lookup join.
			 *
			 * @return string
			 */
			public function __toString(): string {
				return ' LEFT JOIN lookup_table wc_product_meta_lookup ON posts.ID = wc_product_meta_lookup.product_id ';
			}
		};

		$result = wc_get_container()->get( ProductUtil::class )->append_product_sorting_table_join( $join );

		$this->assertSame( (string) $join, $result, 'Preserve the original join and do not append a duplicate alias.' );
	}

	/**
	 * @testdox Product queries still return products when an earlier filter supplies a non-string join.
	 * @testWith ["catalog_sort", null]
	 *           ["stock_join", null]
	 *           ["stock_sort", null]
	 *           ["store_api", null]
	 *           ["store_api", 0]
	 *           ["store_api", true]
	 *           ["store_api", 1.5]
	 *
	 * @param string $path Query path to exercise.
	 * @param mixed  $join Filtered join clause.
	 */
	public function test_lookup_join_consumers_tolerate_non_strings_from_filters( string $path, $join ): void {
		global $wpdb;

		$product = \WC_Helper_Product::create_simple_product();

		if ( 'stock_join' === $path ) {
			add_filter( 'posts_join', '__return_null', 5 );
			add_filter( 'posts_join', array( StockController::class, 'add_wp_query_join' ), 10, 2 );
		} else {
			add_filter(
				'posts_clauses',
				static function ( $clauses ) use ( $join ) {
					$clauses['join'] = $join;
					return $clauses;
				},
				5
			);
			$callback = 'catalog_sort' === $path
				? array( WC()->query, 'order_by_price_asc_post_clauses' )
				: array( StockController::class, 'add_wp_query_orderby' );
			if ( 'store_api' === $path ) {
				$callback = array( new ProductQuery(), 'add_query_clauses' );
			}
			add_filter( 'posts_clauses', $callback, 10, 2 );
		}

		$query = new \WP_Query(
			array(
				'post_type'    => 'product',
				'post__in'     => array( $product->get_id() ),
				'fields'       => 'ids',
				'orderby'      => 'stock_quantity',
				'stock_status' => 'store_api' === $path ? array( ProductStockStatus::IN_STOCK ) : ProductStockStatus::IN_STOCK,
			)
		);

		$this->assertSame( '', $wpdb->last_error, 'The lookup join must produce valid SQL.' );
		$this->assertStringContainsString(
			"LEFT JOIN {$wpdb->wc_product_meta_lookup} wc_product_meta_lookup",
			$query->request,
			'The query must include the lookup join after normalizing the filtered clause.'
		);
		$this->assertSame( array( $product->get_id() ), $query->posts, 'The product must remain visible after a non-string join from an earlier filter.' );
	}

	/**
	 * Join clauses that already define the wc_product_meta_lookup alias.
	 *
	 * %1$s is the prefixed lookup table name and %2$s is the posts table name.
	 *
	 * @return array<string, array<string>>
	 */
	public function provider_joins_with_the_lookup_alias(): array {
		return array(
			'implicit alias'   => array( ' LEFT JOIN %1$s wc_product_meta_lookup ON %2$s.ID = wc_product_meta_lookup.product_id ' ),
			'AS keyword'       => array( ' LEFT JOIN %1$s AS wc_product_meta_lookup ON %2$s.ID = wc_product_meta_lookup.product_id ' ),
			'backticked alias' => array( ' LEFT JOIN %1$s `wc_product_meta_lookup` ON %2$s.ID = `wc_product_meta_lookup`.product_id ' ),
		);
	}

	/**
	 * @testdox append_product_sorting_table_join leaves the clause alone when it already defines the alias.
	 * @dataProvider provider_joins_with_the_lookup_alias
	 *
	 * @param string $join_template Join clause template.
	 */
	public function test_append_product_sorting_table_join_is_a_noop_when_the_alias_exists( string $join_template ): void {
		global $wpdb;
		$join = sprintf( $join_template, $wpdb->wc_product_meta_lookup, $wpdb->posts );

		$result = wc_get_container()->get( ProductUtil::class )->append_product_sorting_table_join( $join );

		$this->assertSame( $join, $result, 'A clause that already defines the wc_product_meta_lookup alias must be left alone; a second definition is a duplicate-alias SQL error.' );
	}

	/**
	 * @testdox The stored price of a variation is the saved one, even when its sale has ended since.
	 */
	public function test_get_stored_price_returns_saved_price_of_variation_with_ended_sale(): void {
		$parent = new \WC_Product_Variable();
		$parent->save();

		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$variation->set_regular_price( '50' );
		$variation->set_sale_price( '20' );
		$variation->set_date_on_sale_to( gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ) );
		$variation->save();

		update_post_meta( $variation->get_id(), '_sale_price_dates_to', time() - 5 );
		clean_post_cache( $variation->get_id() );
		$variation = wc_get_product( $variation->get_id() );

		$this->assertSame( '50', $variation->get_price( 'edit' ), 'A variation read after its sale ended should have its regular price.' );
		$sut = wc_get_container()->get( ProductUtil::class );
		$this->assertSame( '20', $sut->get_stored_price( $variation ), 'The stored price should still be the sale price.' );

		add_filter( 'woocommerce_data_stores', static fn( $stores ) => array_merge( $stores, array( 'product-custom_variation' => 'WC_Product_Variation_Data_Store_CPT' ) ) );
		$custom_variation = new class( $variation->get_id() ) extends \WC_Product_Variation {
			/**
			 * Get the product type.
			 *
			 * @return string
			 */
			public function get_type() {
				return 'custom_variation';
			}
		};

		$this->assertSame( '50', $custom_variation->get_price( 'edit' ), 'The extended variation should use the variation data store.' );
		$this->assertSame( '20', $sut->get_stored_price( $custom_variation ), 'A class extending the variation class should return its saved price too.' );
	}

	/**
	 * @testdox The stored price of a simple product is its active price.
	 */
	public function test_get_stored_price_returns_active_price_of_simple_product(): void {
		$product = \WC_Helper_Product::create_simple_product( true, array( 'regular_price' => '50' ) );
		$sut     = wc_get_container()->get( ProductUtil::class );

		$this->assertSame( '50', $sut->get_stored_price( $product ) );
	}
}
