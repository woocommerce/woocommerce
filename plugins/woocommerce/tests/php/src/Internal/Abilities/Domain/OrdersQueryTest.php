<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Abilities\Domain;

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Internal\Abilities\Domain\OrdersQuery;
use Automattic\WooCommerce\RestApi\UnitTests\HPOSToggleTrait;
use Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper;
use Automattic\WooCommerce\Utilities\OrderUtil;
use WC_Helper_Order;
use WC_Helper_Product;
use WC_Unit_Test_Case;

/**
 * Tests for the orders-query ability.
 */
class OrdersQueryTest extends WC_Unit_Test_Case {
	use HPOSToggleTrait;

	/**
	 * The order storage that was active before the test.
	 *
	 * @var bool|null
	 */
	private ?bool $original_hpos = null;

	/**
	 * An administrator, for the tests that need the order capabilities.
	 *
	 * @var int
	 */
	private static $administrator_id;

	/**
	 * Create the HPOS tables outside the test transaction, since DDL commits implicitly.
	 *
	 * @param \WP_UnitTest_Factory $factory WordPress unit test factory.
	 */
	public static function wpSetUpBeforeClass( $factory ): void {
		self::$administrator_id = $factory->user->create( array( 'role' => 'administrator' ) );

		$previous_hpos = OrderUtil::custom_orders_table_usage_is_enabled();
		add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		try {
			self::setup_cot_tables();
			if ( OrderUtil::custom_orders_table_usage_is_enabled() !== $previous_hpos ) {
				OrderHelper::toggle_cot_feature_and_usage( $previous_hpos );
			}
		} finally {
			remove_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		}
	}

	/**
	 * Restore the order storage a test switched.
	 */
	public function tearDown(): void {
		try {
			if ( null !== $this->original_hpos ) {
				$this->toggle_cot_feature_and_usage( $this->original_hpos );
				$this->original_hpos = null;
			}
		} finally {
			parent::tearDown();
		}
	}

	/**
	 * Storage modes.
	 *
	 * @return array<string, array{0: bool}>
	 */
	public function storage_modes(): array {
		return array(
			'posts storage' => array( false ),
			'HPOS storage'  => array( true ),
		);
	}

	/**
	 * @testdox Should return exactly the included orders of the requested type and drop excluded IDs.
	 *
	 * @dataProvider storage_modes
	 * @param bool $hpos Whether to use the custom orders table.
	 */
	public function test_include_returns_only_listed_orders( bool $hpos ): void {
		$this->use_storage( $hpos );
		$first = wc_create_order();
		$first->set_total( '10' );
		$first->save();
		$second = wc_create_order();
		$third  = wc_create_order();
		wc_create_order();
		$refund = wc_create_refund(
			array(
				'order_id' => $first->get_id(),
				'amount'   => 1,
			)
		);

		$included = OrdersQuery::execute( array( 'include' => array( $first->get_id(), $second->get_id(), $third->get_id(), $refund->get_id() ) ) );
		$excluded = OrdersQuery::execute(
			array(
				'include' => array( $first->get_id(), $second->get_id() ),
				'exclude' => array( $second->get_id() ),
			)
		);
		$all_out  = OrdersQuery::execute(
			array(
				'include' => array( $first->get_id() ),
				'exclude' => array( $first->get_id() ),
			)
		);

		$this->assertEqualsCanonicalizing( array( $first->get_id(), $second->get_id(), $third->get_id() ), array_column( $included['orders'], 'id' ), 'A refund ID in include should not return the refund.' );
		$this->assertSame( array( $first->get_id() ), array_column( $excluded['orders'], 'id' ) );
		$this->assertSame( array(), $all_out['orders'], 'Excluding every included ID should return no orders, not all of them.' );
	}

	/**
	 * @testdox Should refuse an include list that is empty or longer than 100 IDs.
	 */
	public function test_refuses_include_outside_size_limits(): void {
		$schema = OrdersQuery::get_registration_args()['input_schema'];

		$this->assertWPError( rest_validate_value_from_schema( array( 'include' => array() ), $schema, 'input' ), 'An empty list should be refused instead of returning every order.' );
		$this->assertWPError( rest_validate_value_from_schema( array( 'include' => range( 1, 101 ) ), $schema, 'input' ) );
		$this->assertTrue( rest_validate_value_from_schema( array( 'include' => range( 1, 100 ) ), $schema, 'input' ) );
	}

	/**
	 * @testdox Should return every included order in one page when per_page is not sent, counting each remaining ID once.
	 */
	public function test_include_without_per_page_returns_one_page(): void {
		wp_set_current_user( self::$administrator_id );
		$order_ids = array();
		foreach ( range( 1, 11 ) as $unused ) {
			$order_ids[] = wc_create_order()->get_id();
		}

		$all_ids = wp_get_ability( 'woocommerce/orders-query' )->execute( array( 'include' => $order_ids ) );
		$paged   = wp_get_ability( 'woocommerce/orders-query' )->execute(
			array(
				'include'  => $order_ids,
				'per_page' => 10,
			)
		);

		$deduped = wp_get_ability( 'woocommerce/orders-query' )->execute(
			array(
				'include' => array( $order_ids[0], $order_ids[0], $order_ids[1] ),
				'exclude' => array( $order_ids[1] ),
			)
		);
		$all_out = wp_get_ability( 'woocommerce/orders-query' )->execute(
			array(
				'include' => array( $order_ids[0] ),
				'exclude' => array( $order_ids[0] ),
			)
		);

		$per_page = OrdersQuery::get_registration_args()['input_schema']['properties']['per_page'];
		$this->assertArrayNotHasKey( 'default', $per_page, 'A client that fills in schema defaults would send 10 and page the included orders.' );
		$this->assertEqualsCanonicalizing( $order_ids, array_column( $all_ids['orders'], 'id' ) );
		$this->assertSame( 1, $all_ids['total_pages'] );
		$this->assertCount( 10, $paged['orders'], 'An explicit per_page should still apply.' );
		$this->assertSame( 1, $deduped['per_page'], 'Duplicate and excluded IDs should not count toward the default per_page.' );
		$this->assertSame( 1, $all_out['per_page'], 'The default per_page should stay at least 1 when every ID is excluded.' );
	}

	/**
	 * @testdox Should refuse an id together with include.
	 */
	public function test_refuses_id_with_include(): void {
		$result = OrdersQuery::execute(
			array(
				'id'      => 1,
				'include' => array( 1 ),
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_ability_include_with_id', $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
	}

	/**
	 * @testdox Should find an order by each customer and item detail the search input describes.
	 *
	 * @dataProvider storage_modes
	 * @param bool $hpos Whether to use the custom orders table.
	 */
	public function test_search_matches_order_details( bool $hpos ): void {
		$this->use_storage( $hpos );
		$order = $this->create_detailed_order();
		$this->create_customer_order( 'John', 'Smith', 'john@example.com' );
		$terms = array(
			'first name'         => 'Jane',
			'last name'          => 'doe',
			'start of the email' => 'jane.doe@',
			'product name'       => 'Enamel',
			'billing address'    => 'Elm Street',
			'phone'              => '0199-44',
			'shipping name'      => 'Robin',
			'shipping line'      => 'Courier',
			'fee name'           => 'Gift wrap',
			'coupon code'        => 'spring10',
			'padded term'        => ' Enamel ',
		);

		foreach ( $terms as $detail => $search ) {
			$result = OrdersQuery::execute( array( 'search' => $search ) );

			$this->assertSame( array( $order ), array_column( $result['orders'], 'id' ), "Search by $detail." );
		}
	}

	/**
	 * @testdox The order search join tolerates callers that omit the posts query.
	 */
	public function test_posts_join_without_query(): void {
		$this->assertSame( 'existing join', apply_filters( 'posts_join', 'existing join' ) );
	}

	/**
	 * @testdox Posts storage pages all search matches even when the legacy ID-list filter replaces its results.
	 */
	public function test_posts_search_pages_matches_in_the_order_query(): void {
		$this->use_storage( false );
		$first  = $this->create_customer_order( 'Zoe', 'Jones', 'zoe@example.com', 'Zebra mug' );
		$second = $this->create_customer_order( 'Zac', 'Smith', 'zac@example.com' );
		$third  = $this->create_customer_order( 'Zara', 'Shaw', 'zara@example.com' );
		$this->create_customer_order( 'Jane', 'Doe', 'jane@example.com' );

		$args = array(
			'search'   => 'z',
			'per_page' => 2,
			'orderby'  => 'id',
			'order'    => 'asc',
		);

		add_filter( 'woocommerce_shop_order_search_results', '__return_empty_array' );
		try {
			$page_one = OrdersQuery::execute( $args );
			$page_two = OrdersQuery::execute( array_merge( $args, array( 'page' => 2 ) ) );
		} finally {
			remove_filter( 'woocommerce_shop_order_search_results', '__return_empty_array' );
		}

		$this->assertSame( array( $first, $second ), array_column( $page_one['orders'], 'id' ) );
		$this->assertSame( array( $third ), array_column( $page_two['orders'], 'id' ) );
		$this->assertSame( 3, $page_one['total'] );
		$this->assertSame( 3, $page_two['total'] );
		$this->assertSame( 2, $page_one['total_pages'] );
		$this->assertSame( 2, $page_two['total_pages'] );
	}

	/**
	 * @testdox Updating a customer's phone changes matches without an order edit.
	 */
	public function test_posts_search_reflects_customer_phone_changes(): void {
		$this->use_storage( false );
		$customer = self::factory()->user->create( array( 'role' => 'customer' ) );
		$order    = $this->create_customer_order( 'Jane', 'Doe', 'jane@example.com', null, $customer );
		\Automattic\WooCommerce\Admin\API\Reports\Orders\Stats\DataStore::sync_order( $order );

		$args   = array( 'search' => '555-0199' );
		$before = OrdersQuery::execute( $args );
		update_user_meta( $customer, 'shipping_phone', '555-0199' );
		$after = OrdersQuery::execute( $args );

		$this->assertSame( array(), $before['orders'] );
		$this->assertSame( array( $order ), array_column( $after['orders'], 'id' ) );
	}

	/**
	 * @testdox Should find an order by its order number, with or without an "Order #" prefix.
	 *
	 * @dataProvider storage_modes
	 * @param bool $hpos Whether to use the custom orders table.
	 */
	public function test_search_matches_order_number( bool $hpos ): void {
		$this->use_storage( $hpos );
		$this->create_customer_order( 'John', 'Smith', 'john@example.com' );
		$order = $this->create_customer_order( 'Jane', 'Doe', 'jane.doe@example.com' );

		$number   = OrdersQuery::execute( array( 'search' => (string) $order ) );
		$prefixed = OrdersQuery::execute( array( 'search' => 'Order #' . $order ) );

		$this->assertContains( $order, array_column( $number['orders'], 'id' ) );
		$this->assertContains( $order, array_column( $prefixed['orders'], 'id' ), 'An "Order #" prefix should match on both storages.' );
	}

	/**
	 * @testdox Should refuse an id together with search.
	 */
	public function test_refuses_id_with_search(): void {
		$result = OrdersQuery::execute(
			array(
				'id'     => 1,
				'search' => 'Jane',
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_ability_search_with_id', $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
	}

	/**
	 * @testdox Should return no orders when nothing matches the search.
	 *
	 * @dataProvider storage_modes
	 * @param bool $hpos Whether to use the custom orders table.
	 */
	public function test_search_without_matches_returns_nothing( bool $hpos ): void {
		$this->use_storage( $hpos );
		$this->create_customer_order( 'Jane', 'Doe', 'jane.doe@example.com' );

		$result = OrdersQuery::execute( array( 'search' => 'Nobody' ) );

		$this->assertSame( array(), $result['orders'] );
		$this->assertSame( 0, $result['total_pages'] );
	}

	/**
	 * @testdox Should apply include, customer_id and exclude to the orders a search matches.
	 *
	 * @dataProvider storage_modes
	 * @param bool $hpos Whether to use the custom orders table.
	 */
	public function test_search_combines_with_other_filters( bool $hpos ): void {
		$this->use_storage( $hpos );
		$customer_id = self::factory()->user->create( array( 'role' => 'customer' ) );
		$guest       = $this->create_customer_order( 'Jane', 'Doe', 'jane.doe@example.com' );
		$first       = $this->create_customer_order( 'Jane', 'Doe', 'jane.doe@example.com', null, $customer_id );
		$second      = $this->create_customer_order( 'Jane', 'Doe', 'jane.doe@example.com', null, $customer_id );
		$john        = $this->create_customer_order( 'John', 'Smith', 'john@example.com' );

		$included    = OrdersQuery::execute(
			array(
				'search'  => 'Jane',
				'include' => array( $guest, $john ),
			)
		);
		$by_customer = OrdersQuery::execute(
			array(
				'search'      => 'Jane',
				'customer_id' => $customer_id,
			)
		);
		$excluded    = OrdersQuery::execute(
			array(
				'search'  => 'Jane',
				'exclude' => array( $first ),
			)
		);

		$this->assertSame( array( $guest ), array_column( $included['orders'], 'id' ), 'A search should narrow an include list, not add to it.' );
		$this->assertEqualsCanonicalizing( array( $first, $second ), array_column( $by_customer['orders'], 'id' ) );
		$this->assertEqualsCanonicalizing( array( $guest, $second ), array_column( $excluded['orders'], 'id' ) );
	}

	/**
	 * @testdox Should refuse a search with no text to match, including "0", which the order queries treat as no search.
	 *
	 * @testWith ["", "woocommerce_ability_search_empty"]
	 *           ["  ", "woocommerce_ability_search_empty"]
	 *           ["0", "woocommerce_ability_search_unsupported"]
	 *           [" 0 ", "woocommerce_ability_search_unsupported"]
	 *           ["<b></b>", "woocommerce_ability_search_empty"]
	 *           ["Order #", "woocommerce_ability_search_empty"]
	 *
	 * @param string $search Search text.
	 * @param string $code   Expected error code.
	 */
	public function test_refuses_search_without_text( string $search, string $code ): void {
		$result = OrdersQuery::execute( array( 'search' => $search ) );

		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
	}

	/**
	 * @testdox Should return each order exactly once across pages when orders tie on every sort field.
	 *
	 * @dataProvider storage_modes
	 * @param bool $hpos Whether to use the custom orders table.
	 */
	public function test_pages_tied_orders_once_each( bool $hpos ): void {
		$this->use_storage( $hpos );
		$ids = array();
		for ( $i = 0; $i < 7; $i++ ) {
			$ids[] = $this->create_dated_order( 10 );
		}
		$this->set_modified_date( $ids, $hpos );

		foreach ( array( 'date', 'date_modified', 'total', 'id' ) as $orderby ) {
			foreach ( array( 'asc', 'desc' ) as $order ) {
				$paged = array();
				for ( $page = 1; $page <= 3; $page++ ) {
					$result = OrdersQuery::execute(
						array(
							'orderby'  => $orderby,
							'order'    => $order,
							'page'     => $page,
							'per_page' => 3,
						)
					);
					$this->assertIsArray( $result );
					$paged = array_merge( $paged, array_column( $result['orders'], 'id' ) );
				}

				$expected = $ids;
				if ( 'desc' === $order ) {
					rsort( $expected );
				}
				$this->assertSame( $expected, $paged, "Tied orders should be sorted by ID when sorting by $orderby $order." );
			}
		}
	}

	/**
	 * @testdox Should sort orders by total.
	 *
	 * @dataProvider storage_modes
	 * @param bool $hpos Whether to use the custom orders table.
	 */
	public function test_sorts_by_total( bool $hpos ): void {
		$this->use_storage( $hpos );
		$hundred = $this->create_dated_order( 100 );
		$nine    = $this->create_dated_order( 9 );
		$ten     = $this->create_dated_order( 10 );

		$result = OrdersQuery::execute(
			array(
				'orderby' => 'total',
				'order'   => 'asc',
			)
		);

		$this->assertSame( array( $nine, $ten, $hundred ), array_column( $result['orders'], 'id' ) );
	}

	/**
	 * Create a processing order with a fixed creation date.
	 *
	 * @param float $total Order total.
	 * @return int
	 */
	private function create_dated_order( float $total ): int {
		$order = wc_create_order();
		$order->set_status( OrderStatus::PROCESSING );
		$order->set_date_created( '2026-01-01T10:00:00' );
		$order->set_total( $total );
		$order->save();

		return $order->get_id();
	}

	/**
	 * Give orders one modified date in the table the query reads, since saving an order sets it to now.
	 *
	 * @param int[] $ids  Order IDs.
	 * @param bool  $hpos Whether the custom orders table stores the orders.
	 */
	private function set_modified_date( array $ids, bool $hpos ): void {
		global $wpdb;

		foreach ( $ids as $id ) {
			if ( $hpos ) {
				$wpdb->update( OrderUtil::get_table_for_orders(), array( 'date_updated_gmt' => '2026-01-02 10:00:00' ), array( 'id' => $id ) );
			} else {
				$wpdb->update(
					$wpdb->posts,
					array(
						'post_modified'     => '2026-01-02 10:00:00',
						'post_modified_gmt' => '2026-01-02 10:00:00',
					),
					array( 'ID' => $id )
				);
			}
		}
	}

	/**
	 * @testdox Should return the order number, type, parent, totals and paid and completed dates of every order.
	 *
	 * @dataProvider storage_modes
	 * @param bool $hpos Whether to use the custom orders table.
	 */
	public function test_returns_order_fields( bool $hpos ): void {
		$this->use_storage( $hpos );
		wp_set_current_user( self::$administrator_id );
		$paid_at = strtotime( '2026-01-02 03:04:05 UTC' );
		$parent  = wc_create_order();
		$child   = OrderHelper::create_order();
		$child->set_parent_id( $parent->get_id() );
		$child->set_date_paid( $paid_at );
		$child->set_date_completed( $paid_at + HOUR_IN_SECONDS );
		$child->save();
		add_filter(
			'woocommerce_order_number',
			static function ( $number ) {
				return 'A-' . $number;
			}
		);

		$result = wp_get_ability( 'woocommerce/orders-query' )->execute( array( 'include' => array( $parent->get_id(), $child->get_id() ) ) );

		$this->assertNotWPError( $result, 'The new fields should match the output schema.' );
		$orders = array_column( $result['orders'], null, 'id' );
		$child  = $orders[ $child->get_id() ];
		$parent = $orders[ $parent->get_id() ];
		$this->assertSame( 'A-' . $child['id'], $child['number'], 'The number should be the one shown to the customer, not the ID.' );
		$this->assertSame( 'shop_order', $child['type'] );
		$this->assertSame( $parent['id'], $child['parent_id'] );
		$this->assertSame( 0, $parent['parent_id'] );
		$this->assertSame( '10', $child['shipping_total'] );
		$this->assertSame( '0', $child['discount_total'] );
		$this->assertSame( '0', $child['total_tax'] );
		$this->assertSame( '2026-01-02T03:04:05+00:00', $child['date_paid_gmt'] );
		$this->assertSame( '2026-01-02T04:04:05+00:00', $child['date_completed_gmt'] );
		$this->assertArrayHasKey( 'date_paid', $child );
		$this->assertArrayHasKey( 'date_completed', $child );
		$this->assertArrayNotHasKey( 'date_paid', $parent, 'An unpaid order should leave the date out rather than return null.' );
		$this->assertArrayNotHasKey( 'date_completed_gmt', $parent );
	}

	/**
	 * @testdox Should return the shipping, fee, coupon and tax lines with include_lines, named as in wc/v3/orders.
	 *
	 * @dataProvider storage_modes
	 * @param bool $hpos Whether to use the custom orders table.
	 */
	public function test_include_lines_returns_every_line_type( bool $hpos ): void {
		$this->use_storage( $hpos );
		wp_set_current_user( self::$administrator_id );
		list( $order, $rate_id ) = $this->create_order_with_every_line();

		$result = wp_get_ability( 'woocommerce/orders-query' )->execute(
			array(
				'id'            => $order->get_id(),
				'include_lines' => true,
			)
		);

		$this->assertNotWPError( $result, 'The lines should match the output schema.' );
		$data = $result['orders'][0];
		$this->assertArrayNotHasKey( 'line_items', $data, 'include_lines should not also return the product lines.' );
		$this->assertSame( '5', $data['discount_total'] );

		$this->assertCount( 1, $data['shipping_lines'] );
		$this->assertSame( 'flat_rate_shipping', $data['shipping_lines'][0]['method_id'] );
		$this->assertSame( '1', $data['shipping_lines'][0]['total_tax'] );

		$this->assertCount( 1, $data['fee_lines'] );
		$this->assertSame( 'Handling', $data['fee_lines'][0]['name'] );
		$this->assertSame( 'taxable', $data['fee_lines'][0]['tax_status'] );
		$this->assertSame( '5', $data['fee_lines'][0]['total'] );

		$this->assertCount( 1, $data['coupon_lines'] );
		$this->assertSame( 'save5', $data['coupon_lines'][0]['code'] );
		$this->assertSame( '5', $data['coupon_lines'][0]['discount'] );

		$this->assertCount( 1, $data['tax_lines'] );
		$tax_line = $data['tax_lines'][0];
		$this->assertSame( $rate_id, $tax_line['rate_id'] );
		$this->assertSame( 'VAT', $tax_line['label'] );
		$this->assertFalse( $tax_line['compound'] );
		$this->assertEqualsWithDelta( (float) $data['total_tax'], (float) $tax_line['tax_total'] + (float) $tax_line['shipping_tax_total'], 0.001, 'The tax line should add up to the order tax.' );
	}

	/**
	 * @testdox Should return the SKU, price, tax class and taxes of each line item.
	 */
	public function test_line_items_return_price_and_taxes(): void {
		wp_set_current_user( self::$administrator_id );
		list( $order ) = $this->create_order_with_every_line();
		$product       = current( $order->get_items() )->get_product();

		$result = wp_get_ability( 'woocommerce/orders-query' )->execute(
			array(
				'id'                 => $order->get_id(),
				'include_line_items' => true,
			)
		);

		$this->assertNotWPError( $result, 'The line items should match the output schema.' );
		$line_item = $result['orders'][0]['line_items'][0];
		$this->assertArrayNotHasKey( 'shipping_lines', $result['orders'][0], 'Shipping lines should need include_lines.' );
		$this->assertSame( $product->get_sku(), $line_item['sku'] );
		$this->assertSame( '8.75', $line_item['price'], 'The price should be per unit and after the coupon: 35 over 4 units.' );
		$this->assertSame( '', $line_item['tax_class'] );
		$this->assertSame( '4', $line_item['subtotal_tax'] );
		$this->assertSame( '3.5', $line_item['total_tax'] );
	}

	/**
	 * @testdox Should leave out the SKU of a deleted product and return a price of 0 for a line with no quantity.
	 */
	public function test_line_items_without_product_or_quantity(): void {
		wp_set_current_user( self::$administrator_id );
		$order = OrderHelper::create_order();
		$item  = current( $order->get_items() );
		$item->set_quantity( 0 );
		$item->save();
		wc_get_product( $item->get_product_id() )->delete( true );

		$result = wp_get_ability( 'woocommerce/orders-query' )->execute(
			array(
				'id'                 => $order->get_id(),
				'include_line_items' => true,
			)
		);

		$this->assertNotWPError( $result );
		$line_item = $result['orders'][0]['line_items'][0];
		$this->assertArrayNotHasKey( 'sku', $line_item, 'A missing product should leave the SKU out rather than return null.' );
		$this->assertSame( '0', $line_item['price'] );
	}

	/**
	 * @testdox Should return no line arrays when neither include_line_items nor include_lines is sent.
	 */
	public function test_returns_no_lines_by_default(): void {
		$order = wc_create_order();

		$result = OrdersQuery::execute( array( 'id' => $order->get_id() ) );

		foreach ( array( 'line_items', 'shipping_lines', 'fee_lines', 'coupon_lines', 'tax_lines' ) as $key ) {
			$this->assertArrayNotHasKey( $key, $result['orders'][0] );
		}
	}

	/**
	 * Create a taxed order with one product line, one shipping line, a fee and a coupon.
	 *
	 * @return array{0: \WC_Order, 1: int} The order and the ID of its tax rate.
	 */
	private function create_order_with_every_line(): array {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		$rate_id = \WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => '',
				'tax_rate_state'    => '',
				'tax_rate'          => '10.0000',
				'tax_rate_name'     => 'VAT',
				'tax_rate_priority' => '1',
				'tax_rate_compound' => '0',
				'tax_rate_shipping' => '1',
				'tax_rate_order'    => '1',
				'tax_rate_class'    => '',
			)
		);
		\WC_Helper_Coupon::create_coupon(
			'save5',
			array(
				'discount_type' => 'fixed_cart',
				'coupon_amount' => '5',
			)
		);

		$order = OrderHelper::create_order();
		$fee   = new \WC_Order_Item_Fee();
		$fee->set_props(
			array(
				'name'       => 'Handling',
				'tax_status' => 'taxable',
				'total'      => '5',
			)
		);
		$order->add_item( $fee );
		$order->apply_coupon( 'save5' );
		$order->calculate_totals();

		return array( wc_get_order( $order->get_id() ), $rate_id );
	}

	/**
	 * Switch the order storage for the current test.
	 *
	 * @param bool $hpos Whether to use the custom orders table.
	 */
	private function use_storage( bool $hpos ): void {
		$this->original_hpos = OrderUtil::custom_orders_table_usage_is_enabled();
		add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		$this->toggle_cot_feature_and_usage( $hpos );
	}

	/**
	 * Create Jane Doe's order, whose address, phone, shipping name and item names appear in no other test order.
	 *
	 * @return int Order ID.
	 */
	private function create_detailed_order(): int {
		$order = wc_get_order( $this->create_customer_order( 'Jane', 'Doe', 'jane.doe@example.com', 'Enamel mug' ) );
		$order->set_billing_address_1( '42 Elm Street' );
		$order->set_billing_phone( '0199-4477' );
		$order->set_shipping_first_name( 'Robin' );

		$shipping = new \WC_Order_Item_Shipping();
		$shipping->set_method_title( 'Courier express' );
		$order->add_item( $shipping );

		$fee = new \WC_Order_Item_Fee();
		$fee->set_name( 'Gift wrap' );
		$order->add_item( $fee );

		$coupon = new \WC_Order_Item_Coupon();
		$coupon->set_code( 'spring10' );
		$order->add_item( $coupon );

		$order->save();

		return $order->get_id();
	}

	/**
	 * Create an order with one product and the given billing and shipping names.
	 *
	 * @param string      $first_name   Billing first name.
	 * @param string      $last_name    Billing last name.
	 * @param string      $email        Billing email.
	 * @param string|null $product_name Name of the ordered product, or null for the helper's default.
	 * @param int         $customer_id  Customer ID, 0 for a guest.
	 * @return int Order ID.
	 */
	private function create_customer_order( string $first_name, string $last_name, string $email, ?string $product_name = null, int $customer_id = 0 ): int {
		$product = WC_Helper_Product::create_simple_product();
		if ( null !== $product_name ) {
			$product->set_name( $product_name );
			$product->save();
		}

		$order = WC_Helper_Order::create_order( $customer_id, $product );
		$order->set_billing_first_name( $first_name );
		$order->set_billing_last_name( $last_name );
		$order->set_billing_email( $email );
		$order->set_shipping_first_name( $first_name );
		$order->set_shipping_last_name( $last_name );
		$order->save();

		return $order->get_id();
	}

	/**
	 * @testdox Should return the exact total of matching orders on partial, empty and out-of-range pages.
	 *
	 * @dataProvider storage_modes
	 * @param bool $hpos Whether to use the custom orders table.
	 */
	public function test_returns_total_across_pages( bool $hpos ): void {
		$this->use_storage( $hpos );
		$order_ids = array();
		foreach ( range( 1, 11 ) as $unused ) {
			$order_ids[] = wc_create_order()->get_id();
		}

		$last = OrdersQuery::execute( array( 'page' => 2 ) );
		$this->assertSame( 11, $last['total'] );
		$this->assertSame( 2, $last['total_pages'] );
		$this->assertCount( 1, $last['orders'] );

		$beyond = OrdersQuery::execute( array( 'page' => 3 ) );
		$this->assertSame( array(), $beyond['orders'] );
		$this->assertSame( 11, $beyond['total'], 'An out-of-range page should keep the matching total.' );
		$this->assertSame( 2, $beyond['total_pages'] );

		$none = OrdersQuery::execute( array( 'status' => array( OrderStatus::REFUNDED ) ) );
		$this->assertSame( 0, $none['total'] );
		$this->assertSame( 0, $none['total_pages'] );
		$this->assertSame( array(), $none['orders'] );
		$none_beyond = OrdersQuery::execute(
			array(
				'status' => array( OrderStatus::REFUNDED ),
				'page'   => 3,
			)
		);
		$this->assertSame( 0, $none_beyond['total'] );
		$this->assertSame( 0, $none_beyond['total_pages'] );

		$id = OrdersQuery::execute( array( 'id' => $order_ids[0] ) );
		$this->assertSame( 1, $id['total'] );
		$this->assertSame( 1, $id['total_pages'] );

		$schema = OrdersQuery::get_registration_args()['output_schema'];
		$this->assertTrue( rest_validate_value_from_schema( $last, $schema, 'orders' ) );
	}

	/**
	 * @testdox Should preserve filtered page sizes on full, partial and empty pages.
	 *
	 * @dataProvider storage_modes
	 * @param bool $hpos Whether to use the custom orders table.
	 */
	public function test_pagination_follows_filtered_page_size( bool $hpos ): void {
		$this->use_storage( $hpos );
		for ( $i = 0; $i < 11; ++$i ) {
			wc_create_order( array( 'status' => OrderStatus::PENDING ) );
		}

		$callback = static function ( $args ) {
			if ( 10 === $args['limit'] ) {
				$args['limit'] = 5;
			}
			return $args;
		};
		add_filter( 'woocommerce_order_query_args', $callback );
		try {
			foreach ( array(
				1 => 5,
				3 => 1,
				4 => 0,
			) as $page => $rows ) {
				$result = OrdersQuery::execute(
					array(
						'page'     => $page,
						'per_page' => 10,
					)
				);
				$this->assertCount( $rows, $result['orders'] );
				$this->assertSame( 11, $result['total'] );
				$this->assertSame( 3, $result['total_pages'] );
				$this->assertSame( 10, $result['per_page'] );
			}
		} finally {
			remove_filter( 'woocommerce_order_query_args', $callback );
		}
	}

	/**
	 * @testdox Should narrow the total with extension query filters.
	 *
	 * @dataProvider storage_modes
	 * @param bool $hpos Whether to use the custom orders table.
	 */
	public function test_total_follows_extension_query_filter( bool $hpos ): void {
		$this->use_storage( $hpos );
		$kept     = wc_create_order();
		$excluded = wc_create_order();

		$callback = static function ( $args ) use ( $excluded ) {
			if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
				$args['exclude'] = array( $excluded->get_id() );
			} else {
				$args['post__not_in'] = array( $excluded->get_id() );
			}
			return $args;
		};
		$hook     = $hpos ? 'woocommerce_order_query_args' : 'woocommerce_order_data_store_cpt_get_orders_query';
		add_filter( $hook, $callback );
		$result = OrdersQuery::execute( array() );
		remove_filter( $hook, $callback );

		$this->assertSame( 1, $result['total'] );
		$this->assertSame( $kept->get_id(), $result['orders'][0]['id'] );
	}
}
