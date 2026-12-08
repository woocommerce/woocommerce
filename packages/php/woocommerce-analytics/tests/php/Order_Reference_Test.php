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
	 * Another plugin's `__return_false` on the same filter is still registered after the save.
	 */
	public function test_for_order_keeps_another_plugins_identical_filter_callback(): void {
		add_filter( 'woocommerce_orders_table_datastore_should_save_after_meta_change', '__return_false' );

		try {
			Order_Reference::for_order( $this->order( 10 ) );

			$this->assertSame( 10, has_filter( 'woocommerce_orders_table_datastore_should_save_after_meta_change', '__return_false' ) );
		} finally {
			remove_filter( 'woocommerce_orders_table_datastore_should_save_after_meta_change', '__return_false' );
		}
	}

	/**
	 * A stored reference is reused even when a view-context filter hides it.
	 */
	public function test_for_order_reuses_a_reference_hidden_by_a_view_filter(): void {
		$order = $this->order( 10, array( Order_Reference::META_KEY => '11' ) );
		add_filter( 'woocommerce_order_get_' . Order_Reference::META_KEY, '__return_empty_string' );

		try {
			$this->assertSame( 11, Order_Reference::for_order( $order ) );
			$this->assertSame( 0, $order->meta_saves );
		} finally {
			remove_filter( 'woocommerce_order_get_' . Order_Reference::META_KEY, '__return_empty_string' );
		}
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
	 * Forgetting removes only the package's reference, not Woo Ads' own.
	 */
	public function test_forget_removes_the_reference(): void {
		$order = $this->order(
			1,
			array(
				Order_Reference::META_KEY => '11',
				'_woo_ads_order_ref'      => '22',
			)
		);

		$this->assertTrue( Order_Reference::forget( $order ) );
		$this->assertSame( '', $order->get_meta( Order_Reference::META_KEY ) );
		$this->assertSame( '22', $order->get_meta( '_woo_ads_order_ref' ) );
		$this->assertFalse( Order_Reference::forget( $order ) );
		$this->assertFalse( Order_Reference::forget( 'not an order' ) );
	}

	/**
	 * Forgetting marks the order modified only on WooCommerce 10.4 to 11.3, so posts-to-HPOS sync deletes the reference there.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @dataProvider woocommerce_versions
	 *
	 * @param string $version       WooCommerce version.
	 * @param bool   $marks_modified Whether the save writes a new modified date.
	 */
	public function test_forget_marks_the_order_modified_only_where_sync_needs_it( string $version, bool $marks_modified ): void {
		define( 'WC_VERSION', $version );
		$order   = $this->order( 1, array( Order_Reference::META_KEY => '11' ) );
		$updates = $this->record_posts_updates();

		$before = gmdate( 'Y-m-d H:i:s' );
		Order_Reference::forget( $order );
		$this->assertSame( array(), $updates->rows, 'The date is written only after the caller saves.' );
		$order->save();

		$this->assertFalse( $order->date_modified_set, 'A modified date on the order would make the save rewrite the whole post.' );
		if ( $marks_modified ) {
			$this->assertCount( 1, $updates->rows );
			$this->assertSame( array( 'ID' => 1 ), $updates->rows[0]['where'] );
			$this->assertSame( array( 'post_modified', 'post_modified_gmt' ), array_keys( $updates->rows[0]['data'] ) );
			$this->assertGreaterThanOrEqual( $before, $updates->rows[0]['data']['post_modified_gmt'] );
		} else {
			$this->assertSame( array(), $updates->rows );
		}

		$order->save();
		$this->assertCount( $marks_modified ? 1 : 0, $updates->rows, 'A later save of the same order writes no date.' );
	}

	/**
	 * WooCommerce versions on each side of the range where forgetting marks the order modified.
	 *
	 * @return array
	 */
	public function woocommerce_versions(): array {
		return array(
			'10.3, whose sync never deletes meta'                               => array( '10.3.2', false ),
			'10.4'                                                              => array( '10.4.0', true ),
			'11.3'                                                              => array( '11.3.1', true ),
			'11.4 beta, where a meta-only save marks the order modified itself' => array( '11.4.0-beta.1', false ),
		);
	}

	/**
	 * With HPOS authoritative, the posts copy is a placeholder, so forgetting leaves its modified date alone.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_forget_leaves_the_posts_copy_alone_when_hpos_is_authoritative(): void {
		define( 'WC_VERSION', '11.3.1' );
		\Automattic\WooCommerce\Utilities\OrderUtil::$hpos_enabled = true;
		$order   = $this->order( 1, array( Order_Reference::META_KEY => '11' ) );
		$updates = $this->record_posts_updates();

		$this->assertTrue( Order_Reference::forget( $order ) );
		$order->save();

		$this->assertSame( array(), $updates->rows );
	}

	/**
	 * An unsaved order has no post to mark modified.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_forget_does_not_mark_an_unsaved_order_modified(): void {
		define( 'WC_VERSION', '11.3.1' );
		$order   = $this->order( 0, array( Order_Reference::META_KEY => '11' ) );
		$updates = $this->record_posts_updates();

		$this->assertTrue( Order_Reference::forget( $order ) );
		$order->save();

		$this->assertSame( array(), $updates->rows );
	}

	/**
	 * Record every $wpdb->update() on the posts table.
	 *
	 * @return object With `rows`, each holding the update's `data` and `where`.
	 */
	private function record_posts_updates() {
		$updates = (object) array( 'rows' => array() );
		add_filter(
			'wordbless_wpdb_update',
			function ( $result, $table, $data, $where ) use ( $updates ) {
				global $wpdb;
				if ( $wpdb->posts === $table ) {
					$updates->rows[] = array(
						'data'  => $data,
						'where' => $where,
					);
				}
				return $result;
			},
			10,
			4
		);

		return $updates;
	}

	/**
	 * The stored key is removed even when a view-context filter hides its value, or the value is not a valid reference.
	 */
	public function test_forget_removes_the_key_whatever_its_value_reads_as(): void {
		$filtered = $this->order( 1, array( Order_Reference::META_KEY => '11' ) );
		$invalid  = $this->order( 2, array( Order_Reference::META_KEY => 'garbage' ) );
		add_filter( 'woocommerce_order_get_' . Order_Reference::META_KEY, '__return_empty_string' );

		try {
			$this->assertTrue( Order_Reference::forget( $filtered ) );
			$this->assertTrue( Order_Reference::forget( $invalid ) );
		} finally {
			remove_filter( 'woocommerce_order_get_' . Order_Reference::META_KEY, '__return_empty_string' );
		}
		$this->assertFalse( $filtered->meta_exists( Order_Reference::META_KEY ) );
		$this->assertFalse( $invalid->meta_exists( Order_Reference::META_KEY ) );
	}

	/**
	 * Loading the package registers the hooks, since consumers skip init() once a store stops tracking.
	 */
	public function test_loading_the_package_registers_the_hooks(): void {
		$hooks = $this->hooks_after_loading_the_package( 'require ' . var_export( ABSPATH . WPINC . '/plugin.php', true ) . ';' );

		$this->assertContains( array( Order_Reference::class, 'register_eraser' ), $hooks['wp_privacy_personal_data_erasers'] ?? array() );
		$this->assertContains( array( Order_Reference::class, 'forget' ), $hooks['woocommerce_privacy_before_remove_order_personal_data'] ?? array() );
		$this->assertContains( array( Order_Reference::class, 'exclude_from_copy' ), $hooks['wc_subscriptions_object_data'] ?? array() );
	}

	/**
	 * Loaded before WordPress's plugin API, the package queues the hooks for plugins_loaded instead of dropping them.
	 */
	public function test_loading_the_package_before_wordpress_queues_the_hooks(): void {
		$hooks = $this->hooks_after_loading_the_package( '' );

		$this->assertContains( array( Order_Reference::class, 'init_hooks' ), $hooks['plugins_loaded'] ?? array() );
	}

	/**
	 * Load the package's Composer autoloader in a fresh PHP process, so the test fails if Composer stops loading `src/actions.php`.
	 *
	 * @param string $prelude PHP to run first.
	 * @return array Callbacks on each hook, by hook name.
	 */
	private function hooks_after_loading_the_package( string $prelude ): array {
		if ( ! function_exists( 'shell_exec' ) ) {
			$this->markTestSkipped( 'Needs shell_exec to load the package in a fresh PHP process.' );
		}
		$autoload = var_export( realpath( __DIR__ . '/../../vendor/autoload.php' ), true );
		$script   = $prelude . ' require ' . $autoload . '; $hooks = array();'
			. ' foreach ( $GLOBALS["wp_filter"] as $name => $hook ) {'
			. ' foreach ( ( $hook instanceof WP_Hook ? $hook->callbacks : $hook ) as $callbacks ) {'
			. ' foreach ( $callbacks as $callback ) { $hooks[ $name ][] = $callback["function"]; } } }'
			. ' echo json_encode( $hooks );';
		$output = (string) shell_exec( escapeshellarg( PHP_BINARY ) . ' -r ' . escapeshellarg( $script ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_shell_exec
		$hooks  = json_decode( $output, true );
		if ( ! is_array( $hooks ) ) {
			$this->fail( 'Loading the package printed no hook list: ' . $output );
		}

		return $hooks;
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
	 * The eraser removes the references of the shopper's orders, trashed ones included, and saves each.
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
		$this->assertSame( 1, $with->saves );
		$this->assertSame( 0, $with->meta_saves );
		$this->assertSame( 0, $without->saves );
		$this->assertSame( array( 'shopper@example.com' ), $wc_get_orders_calls[0]['args']['customer'] );
		$this->assertSame( 1, $wc_get_orders_calls[0]['args']['page'] );
		$this->assertSame(
			array_merge( array_keys( wc_get_order_statuses() ), array( 'trash' ) ),
			$wc_get_orders_calls[0]['args']['status']
		);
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
