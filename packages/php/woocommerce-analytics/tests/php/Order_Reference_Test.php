<?php
/**
 * Tests for Order_Reference.
 *
 * @package automattic/woocommerce-analytics
 */

namespace Automattic\Woocommerce_Analytics;

use WC_Order;
use WorDBless\BaseTestCase;

/**
 * Tests for Order_Reference.
 */
class Order_Reference_Test extends BaseTestCase {

	/**
	 * Reset the wc_get_orders() mock.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->reset_orders_mock();
	}

	/**
	 * Reset the wc_get_orders() mock.
	 */
	public function tear_down(): void {
		$this->reset_orders_mock();
		parent::tear_down();
	}

	/**
	 * Clear the wc_get_orders() mock state.
	 */
	private function reset_orders_mock(): void {
		global $wc_get_orders_mock_return, $wc_get_orders_calls;
		$wc_get_orders_mock_return = array();
		$wc_get_orders_calls       = array();
	}

	/**
	 * An order with the given id and meta.
	 *
	 * @param int   $id   Order id.
	 * @param array $meta Meta, by key.
	 * @return WC_Order
	 */
	private function order( int $id, array $meta = array() ): WC_Order {
		$order = new WC_Order();
		$order->set_id( $id );
		foreach ( $meta as $key => $value ) {
			$order->update_meta_data( $key, $value );
		}
		return $order;
	}

	/**
	 * The first reference is random, stored as a string and saved once; later calls reuse it.
	 */
	public function test_for_order_creates_the_reference_once_and_reuses_it(): void {
		$order = $this->order( 10 );

		$reference = Order_Reference::for_order( $order );

		$this->assertGreaterThanOrEqual( 1, $reference );
		$this->assertLessThanOrEqual( Order_Reference::MAX, $reference );
		$this->assertSame( (string) $reference, $order->get_meta( Order_Reference::META_KEY ) );
		$this->assertSame( array( true ), $order->meta_saves_skipping_order_save, 'Only the meta is saved, not the whole order.' );
		$this->assertFalse( has_filter( 'woocommerce_orders_table_datastore_should_save_after_meta_change' ) );

		$this->assertSame( $reference, Order_Reference::for_order( $order ) );
		$this->assertSame( 1, $order->meta_saves, 'An existing reference must not be saved again.' );
	}

	/**
	 * An order that is not in the database yet keeps the reference in memory only.
	 */
	public function test_for_order_does_not_save_an_unsaved_order(): void {
		$order = $this->order( 0 );

		$reference = Order_Reference::for_order( $order );

		$this->assertSame( $reference, Order_Reference::get( $order ) );
		$this->assertSame( 0, $order->meta_saves );
	}

	/**
	 * Stored values that are not a positive integer within range read as no reference.
	 *
	 * @dataProvider invalid_stored_values
	 *
	 * @param mixed $value Stored value.
	 */
	public function test_get_ignores_invalid_stored_values( $value ): void {
		$this->assertNull( Order_Reference::get( $this->order( 10, array( Order_Reference::META_KEY => $value ) ) ) );
	}

	/**
	 * Invalid stored values.
	 *
	 * @return array
	 */
	public function invalid_stored_values(): array {
		return array(
			'empty'        => array( '' ),
			'zero'         => array( '0' ),
			'negative'     => array( '-5' ),
			'not a number' => array( 'abc' ),
			'over the max' => array( '9007199254740992' ),
			'too long'     => array( '12345678901234567890' ),
			'array'        => array( array( '5' ) ),
			'zero int'     => array( 0 ),
			'over max int' => array( Order_Reference::MAX + 1 ),
		);
	}

	/**
	 * The largest reference reads back, stored as a string or an int.
	 */
	public function test_get_accepts_the_largest_reference(): void {
		$this->assertSame( Order_Reference::MAX, Order_Reference::get( $this->order( 10, array( Order_Reference::META_KEY => (string) Order_Reference::MAX ) ) ) );
		$this->assertSame( Order_Reference::MAX, Order_Reference::get( $this->order( 10, array( Order_Reference::META_KEY => Order_Reference::MAX ) ) ) );
	}

	/**
	 * Lookup matches the package's reference and Woo Ads' one, keyed by the reference asked for.
	 */
	public function test_find_many_matches_both_meta_keys(): void {
		global $wc_get_orders_mock_return, $wc_get_orders_calls;
		$own                       = $this->order( 1, array( Order_Reference::META_KEY => '11' ) );
		$woo_ads                   = $this->order( 2, array( Order_Reference::WOO_ADS_META_KEY => '22' ) );
		$not_asked_for             = $this->order( 3, array( Order_Reference::META_KEY => '44' ) );
		$wc_get_orders_mock_return = array( $own, $woo_ads, $not_asked_for );

		$found = Order_Reference::find_many( array( 11, '22', 33, 'not-a-reference', 11 ) );

		$this->assertSame( array( 11 => $own, 22 => $woo_ads ), $found );

		$this->assertCount( 1, $wc_get_orders_calls );
		$this->assertSame( 3, $wc_get_orders_calls[0]['args']['limit'] );
		$this->assertSame(
			array(
				array(
					'key'         => array( Order_Reference::META_KEY, Order_Reference::WOO_ADS_META_KEY ),
					'compare_key' => 'IN',
					'value'       => array( '11', '22', '33' ),
					'compare'     => 'IN',
				),
			),
			$wc_get_orders_calls[0]['cpt_query']['meta_query'],
			'Without HPOS the meta query goes into the posts query.'
		);
		$this->assertFalse( has_filter( 'woocommerce_order_data_store_cpt_get_orders_query' ), 'The posts query filter must not outlive the lookup.' );
	}

	/**
	 * Without HPOS the reference condition is added to a meta query other code already set.
	 */
	public function test_find_many_keeps_an_existing_posts_meta_query(): void {
		global $wc_get_orders_calls;
		$other = static function ( $query ) {
			$query['meta_query'] = array( array( 'key' => '_other' ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			return $query;
		};
		add_filter( 'woocommerce_order_data_store_cpt_get_orders_query', $other, 5 );

		try {
			Order_Reference::find_many( array( 11 ) );
		} finally {
			remove_filter( 'woocommerce_order_data_store_cpt_get_orders_query', $other, 5 );
		}

		$meta_query = $wc_get_orders_calls[0]['cpt_query']['meta_query'];
		$this->assertCount( 2, $meta_query );
		$this->assertSame( '_other', $meta_query[0]['key'] );
		$this->assertSame( array( '11' ), $meta_query[1]['value'] );
	}

	/**
	 * With HPOS the meta query goes straight into the order query.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_find_many_passes_the_meta_query_directly_with_hpos(): void {
		require_once __DIR__ . '/mocks/class-order-util-hpos.php';
		global $wc_get_orders_calls;

		Order_Reference::find_many( array( 11 ) );

		$this->assertSame( array( '11' ), $wc_get_orders_calls[0]['args']['meta_query'][0]['value'] );
		$this->assertArrayNotHasKey( 'meta_query', $wc_get_orders_calls[0]['cpt_query'] );
	}

	/**
	 * Nothing valid to look up means no query.
	 */
	public function test_find_many_skips_the_query_without_valid_references(): void {
		global $wc_get_orders_calls;

		$this->assertSame( array(), Order_Reference::find_many( array( 0, '', 'x', -1 ) ) );
		$this->assertCount( 0, $wc_get_orders_calls );
	}

	/**
	 * A single lookup returns the order or null.
	 */
	public function test_find_returns_the_order_or_null(): void {
		global $wc_get_orders_mock_return;
		$order                     = $this->order( 1, array( Order_Reference::META_KEY => '11' ) );
		$wc_get_orders_mock_return = array( $order );

		$this->assertSame( $order, Order_Reference::find( 11 ) );
		$this->assertNull( Order_Reference::find( 99 ) );
	}

	/**
	 * Forgetting removes only the package's reference.
	 */
	public function test_forget_removes_the_reference(): void {
		$order = $this->order(
			1,
			array(
				Order_Reference::META_KEY         => '11',
				Order_Reference::WOO_ADS_META_KEY => '22',
			)
		);

		$this->assertTrue( Order_Reference::forget( $order ) );
		$this->assertSame( '', $order->get_meta( Order_Reference::META_KEY ) );
		$this->assertSame( '22', $order->get_meta( Order_Reference::WOO_ADS_META_KEY ) );
		$this->assertFalse( Order_Reference::forget( $order ) );
		$this->assertFalse( Order_Reference::forget( 'not an order' ) );
	}

	/**
	 * Loading the package registers the hooks, since consumers skip init() once a store stops tracking.
	 */
	public function test_loading_the_package_registers_the_hooks(): void {
		remove_all_filters( 'wp_privacy_personal_data_erasers' );
		remove_all_actions( 'woocommerce_privacy_before_remove_order_personal_data' );
		remove_all_filters( 'wc_subscriptions_object_data' );

		require __DIR__ . '/../../src/actions.php';

		$this->assertNotFalse( has_filter( 'wp_privacy_personal_data_erasers', array( Order_Reference::class, 'register_eraser' ) ) );
		$this->assertNotFalse( has_action( 'woocommerce_privacy_before_remove_order_personal_data', array( Order_Reference::class, 'forget' ) ) );
		$this->assertNotFalse( has_filter( 'wc_subscriptions_object_data', array( Order_Reference::class, 'exclude_from_copy' ) ) );
	}

	/**
	 * Loaded before WordPress's plugin API, the file queues the hooks for plugins_loaded instead of dropping them.
	 */
	public function test_loading_the_package_before_wordpress_queues_the_hooks(): void {
		if ( ! function_exists( 'shell_exec' ) ) {
			$this->markTestSkipped( 'Needs shell_exec to load the file in a fresh PHP process.' );
		}
		$file   = escapeshellarg( realpath( __DIR__ . '/../../src/actions.php' ) );
		$script = escapeshellarg( 'require ' . $file . '; echo json_encode( $GLOBALS["wp_filter"] );' );
		$output = shell_exec( escapeshellarg( PHP_BINARY ) . ' -r ' . $script ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_shell_exec

		$this->assertSame(
			array(
				'plugins_loaded' => array(
					10 => array(
						array(
							'accepted_args' => 0,
							'function'      => array( Order_Reference::class, 'init_hooks' ),
						),
					),
				),
			),
			json_decode( (string) $output, true )
		);
	}

	/**
	 * Subscriptions copies a parent order's meta onto the subscription and its renewals; the reference must stay on the parent.
	 */
	public function test_subscriptions_does_not_copy_the_reference(): void {
		Order_Reference::init_hooks();
		$data = array(
			Order_Reference::META_KEY => '11',
			'_billing_email'          => 'shopper@example.com',
		);

		$this->assertSame(
			array( '_billing_email' => 'shopper@example.com' ),
			apply_filters( 'wc_subscriptions_object_data', $data, null, null, 'subscription' )
		);
		$this->assertSame( 'not an array', Order_Reference::exclude_from_copy( 'not an array' ) );
	}

	/**
	 * The eraser is registered alongside the others.
	 */
	public function test_eraser_is_registered(): void {
		Order_Reference::init_hooks();

		$erasers = apply_filters( 'wp_privacy_personal_data_erasers', array( 'other' => array() ) );

		$this->assertArrayHasKey( 'other', $erasers );
		$this->assertSame( array( Order_Reference::class, 'erase' ), $erasers['woocommerce-analytics-order-reference']['callback'] );
		$this->assertSame( 'not an array', Order_Reference::register_eraser( 'not an array' ) );
	}

	/**
	 * The eraser removes and saves the references of the shopper's orders.
	 */
	public function test_erase_removes_references_from_the_shoppers_orders(): void {
		global $wc_get_orders_mock_return, $wc_get_orders_calls;
		$with                      = $this->order( 1, array( Order_Reference::META_KEY => '11' ) );
		$without                   = $this->order( 2 );
		$wc_get_orders_mock_return = array( $with, $without );

		$response = Order_Reference::erase( 'shopper@example.com', 1 );

		$this->assertTrue( $response['items_removed'] );
		$this->assertFalse( $response['items_retained'] );
		$this->assertTrue( $response['done'] );
		$this->assertCount( 1, $response['messages'] );
		$this->assertNull( Order_Reference::get( $with ) );
		$this->assertSame( array( true ), $with->meta_saves_skipping_order_save );
		$this->assertSame( 0, $with->saves );
		$this->assertSame( 0, $without->meta_saves );
		$this->assertSame( array( 'shopper@example.com' ), $wc_get_orders_calls[0]['args']['customer'] );
		$this->assertSame( 1, $wc_get_orders_calls[0]['args']['page'] );
	}

	/**
	 * With posts authoritative and HPOS sync on, only a full save syncs the removal to the orders table.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_erase_saves_the_whole_order_when_posts_sync_to_hpos(): void {
		require_once __DIR__ . '/mocks/class-order-util-posts.php';
		global $wc_get_orders_mock_return;
		update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'yes' );
		$order                     = $this->order( 1, array( Order_Reference::META_KEY => '11' ) );
		$wc_get_orders_mock_return = array( $order );

		Order_Reference::erase( 'shopper@example.com', 1 );

		$this->assertNull( Order_Reference::get( $order ) );
		$this->assertSame( 1, $order->saves );
		$this->assertSame( 0, $order->meta_saves );
	}

	/**
	 * A registered shopper's orders are also found by account, not only by billing email.
	 */
	public function test_erase_also_looks_up_orders_by_the_shoppers_account(): void {
		global $wc_get_orders_calls;
		$user_id = wp_insert_user(
			array(
				'user_login' => 'shopper',
				'user_email' => 'registered@example.com',
				'user_pass'  => 'secret',
			)
		);
		$this->assertIsInt( $user_id );

		Order_Reference::erase( 'registered@example.com', 1 );

		$this->assertSame( array( 'registered@example.com', $user_id ), $wc_get_orders_calls[0]['args']['customer'] );
	}

	/**
	 * A full page asks WordPress for the next one; nothing found removes nothing.
	 */
	public function test_erase_pages_through_orders(): void {
		global $wc_get_orders_mock_return, $wc_get_orders_calls;
		$wc_get_orders_mock_return = array_map(
			function ( $id ) {
				return $this->order( $id );
			},
			range( 1, Order_Reference::ERASER_BATCH_SIZE )
		);

		$response = Order_Reference::erase( 'shopper@example.com', 2 );
		Order_Reference::erase( 'shopper@example.com', 0 );

		$this->assertFalse( $response['done'] );
		$this->assertFalse( $response['items_removed'] );
		$this->assertSame( array(), $response['messages'] );
		$this->assertSame( array( 2, 1 ), array_column( array_column( $wc_get_orders_calls, 'args' ), 'page' ) );
	}

	/**
	 * Without an email there is no shopper to look up, so no query runs.
	 */
	public function test_erase_does_nothing_without_an_email(): void {
		global $wc_get_orders_calls;

		$response = Order_Reference::erase( '', 1 );

		$this->assertTrue( $response['done'] );
		$this->assertFalse( $response['items_removed'] );
		$this->assertCount( 0, $wc_get_orders_calls );
	}
}
