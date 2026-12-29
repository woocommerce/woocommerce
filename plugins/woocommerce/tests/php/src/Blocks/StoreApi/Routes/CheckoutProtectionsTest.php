<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\StoreApi\Routes;

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\StoreApi\Exceptions\InvalidCartException;
use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\StoreApi\Utilities\OrderController;
use Automattic\WooCommerce\StoreApi\Utilities\SessionConcurrencyGuard;
use Automattic\WooCommerce\Tests\Blocks\Helpers\FixtureData;
use WC_Unit_Test_Case;

/**
 * Tests for what the Store API checkout route does around placing the order: the order lock, the changed
 * session check, the error of an invalid cart, and what a failed checkout saves and releases.
 */
class CheckoutProtectionsTest extends WC_Unit_Test_Case {
	/**
	 * A virtual product at 10.
	 *
	 * @var \WC_Product
	 */
	private \WC_Product $product;

	/**
	 * A coupon that can be used once, so checkout puts a hold on it.
	 *
	 * @var \WC_Coupon
	 */
	private \WC_Coupon $coupon;

	/**
	 * Set up the REST server and a guest cart holding the product and the coupon.
	 */
	public function setUp(): void {
		parent::setUp();

		update_option( 'woocommerce_checkout_phone_field', 'optional' );
		update_option( 'woocommerce_enable_guest_checkout', 'yes' );
		wp_set_current_user( 0 );
		global $wp_rest_server;
		$wp_rest_server = new \Spy_REST_Server();
		self::with_rest_route_context(
			'/wc/store/v1',
			static function () use ( $wp_rest_server ) {
				// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Core hook, fired to build the test server.
				do_action( 'rest_api_init', $wp_rest_server );
			}
		);

		$fixtures = new FixtureData();
		$fixtures->payments_enable_bacs();
		$this->product = $fixtures->get_simple_product(
			array(
				'regular_price' => 10,
				'virtual'       => true,
			)
		);
		$this->coupon  = $fixtures->get_coupon(
			array(
				'code'        => 'once',
				'amount'      => 1,
				'usage_limit' => 1,
			)
		);

		wc_empty_cart();
		WC()->cart->add_to_cart( $this->product->get_id() );
		WC()->cart->apply_coupon( 'once' );
	}

	/**
	 * Empty the cart and drop the REST server.
	 */
	public function tearDown(): void {
		// Resets wc_log_order_step()'s static state between tests.
		wc_log_order_step( 'Test cleanup', null, true );

		WC()->cart->empty_cart();
		WC()->session->destroy_session();
		WC()->customer = null; // @phpstan-ignore assign.propertyType
		WC()->initialize_cart();
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Drops the test server.

		parent::tearDown();
	}

	/**
	 * Send a checkout request that places the order when nothing interferes.
	 *
	 * @param array<string, mixed> $params Body parameters to add.
	 * @return \WP_REST_Response
	 */
	private function check_out( array $params = array() ): \WP_REST_Response {
		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array_merge(
				array(
					'billing_address' => (object) array(
						'first_name' => 'Ada',
						'last_name'  => 'Lovelace',
						'address_1'  => '10 Billing Street',
						'city'       => 'Cambridge',
						'postcode'   => 'cb241ab',
						'country'    => 'GB',
						'email'      => 'ada@example.com',
					),
					'payment_method'  => 'bacs',
				),
				$params
			)
		);

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Every order in the store, oldest first.
	 *
	 * @return \WC_Order[]
	 */
	private function get_orders(): array {
		return wc_get_orders(
			array(
				'limit'   => 20,
				'status'  => array_merge( array_keys( wc_get_order_statuses() ), array( 'wc-checkout-draft' ) ),
				'orderby' => 'ID',
				'order'   => 'ASC',
			)
		);
	}

	/**
	 * Make checkout fail between holding the coupons and placing the order as pending, with a stock hold on the order.
	 *
	 * @param string|null $status Status something moves the order to before the failure, or null to leave it a draft.
	 */
	private function fail_checkout_while_coupons_are_held( ?string $status ): void {
		add_filter(
			'woocommerce_hold_stock_for_checkout',
			function () use ( $status ) {
				global $wpdb;
				$order = $this->get_orders()[0];

				if ( null !== $status ) {
					$order->update_status( $status );
				}

				$wpdb->insert(
					$wpdb->prefix . 'wc_reserved_stock',
					array(
						'order_id'       => $order->get_id(),
						'product_id'     => $this->product->get_id(),
						'stock_quantity' => 1,
						'timestamp'      => current_time( 'mysql', true ),
						'expires'        => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ),
					)
				);

				throw new RouteException( 'test_extension_failure', 'An extension refused the order.', 400 );
			}
		);
	}

	/**
	 * The number of holds on the coupon.
	 */
	private function count_coupon_holds(): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $wpdb->postmeta WHERE post_id = %d AND meta_key LIKE %s", $this->coupon->get_id(), '_coupon_held_%' ) );
	}

	/**
	 * The number of stock holds in the store.
	 */
	private function count_stock_holds(): int {
		global $wpdb;

		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_reserved_stock" );
	}

	/**
	 * @testdox Should refuse checkout with a conflict and the cart while another request holds the lock of the session's order.
	 */
	public function test_checkout_refuses_a_locked_order(): void {
		global $wpdb;
		$fail = static function () {
			throw new RouteException( 'test_extension_failure', 'An extension refused the order.', 400 );
		};
		add_action( 'woocommerce_store_api_checkout_order_processed', $fail );
		$this->check_out();
		remove_action( 'woocommerce_store_api_checkout_order_processed', $fail );
		$order_id = $this->get_orders()[0]->get_id();
		// The lock of another request: a row this process does not own, released a minute from now.
		$wpdb->delete( $wpdb->options, array( 'option_name' => OrderController::ORDER_LOCK_OPTION_PREFIX . $order_id ) );
		$wpdb->insert(
			$wpdb->options,
			array(
				'option_name'  => OrderController::ORDER_LOCK_OPTION_PREFIX . $order_id,
				'option_value' => number_format( microtime( true ) + 60, 6, '.', '' ),
				'autoload'     => 'no',
			)
		);
		$unlock = \Closure::bind(
			static function () {
				self::$order_locks = array();
			},
			null,
			OrderController::class
		);
		$unlock();

		$response = $this->check_out();

		$wpdb->delete( $wpdb->options, array( 'option_name' => OrderController::ORDER_LOCK_OPTION_PREFIX . $order_id ) );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'woocommerce_rest_checkout_order_locked', $response->get_data()['code'] );
		$this->assertArrayHasKey( 'cart', $response->get_data()['data'], 'A conflict returns the cart.' );
		$this->assertSame( OrderStatus::PENDING, wc_get_order( $order_id )->get_status() );
	}

	/**
	 * @testdox Should refuse to place an order with a conflict and the cart when another request changed the stored session.
	 */
	public function test_checkout_refuses_a_session_another_request_changed(): void {
		SessionConcurrencyGuard::capture( WC()->session, array( 'simulated' => 'stale' ) );

		$response = $this->check_out();

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'woocommerce_rest_checkout_session_changed', $response->get_data()['code'] );
		$this->assertArrayHasKey( 'cart', $response->get_data()['data'] );
		$this->assertSame( array(), $this->get_orders() );
	}

	/**
	 * @testdox Should report an invalid cart with its own error code, its data, a conflict status and the cart.
	 */
	public function test_invalid_cart_error_keeps_its_code_and_data(): void {
		add_action(
			'woocommerce_store_api_checkout_update_order_meta',
			static function () {
				$error = new \WP_Error( 'test_cart_item_error', 'An item cannot be bought.' );

				throw new InvalidCartException( 'woocommerce_rest_cart_error', $error, array( 'test_detail' => 'kept' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test values.
			}
		);

		$response = $this->check_out();

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'test_cart_item_error', $response->get_data()['code'] );
		$this->assertSame( 'An item cannot be bought.', $response->get_data()['message'] );
		$this->assertSame( 'kept', $response->get_data()['data']['test_detail'] );
		$this->assertArrayHasKey( 'cart', $response->get_data()['data'] );
	}

	/**
	 * @testdox Should save the order as far as it got and give back its coupon and stock when checkout fails.
	 */
	public function test_failed_checkout_saves_the_order_and_releases_holds(): void {
		$holds_during_checkout = null;
		add_filter(
			'woocommerce_hold_stock_for_checkout',
			function ( $hold ) use ( &$holds_during_checkout ) {
				$holds_during_checkout = $this->count_coupon_holds();

				return $hold;
			},
			9
		);
		$this->fail_checkout_while_coupons_are_held( null );

		$response = $this->check_out( array( 'customer_note' => 'Set after the last save.' ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'test_extension_failure', $response->get_data()['code'] );
		$this->assertSame( 1, $holds_during_checkout, 'Checkout must have held the coupon for this test to mean anything.' );
		$this->assertSame( 0, $this->count_coupon_holds() );
		$this->assertSame( 0, $this->count_stock_holds() );
		$orders = $this->get_orders();
		$this->assertCount( 1, $orders );
		$this->assertSame( OrderStatus::CHECKOUT_DRAFT, $orders[0]->get_status() );
		$this->assertSame( 'Set after the last save.', $orders[0]->get_customer_note() );
	}

	/**
	 * @testdox Should keep what an order holds when it moved past payment before checkout failed.
	 */
	public function test_failed_checkout_keeps_holds_of_an_order_past_payment(): void {
		$this->fail_checkout_while_coupons_are_held( OrderStatus::ON_HOLD );

		$response = $this->check_out();

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'test_extension_failure', $response->get_data()['code'] );
		$this->assertSame( 1, $this->count_stock_holds() );
		$this->assertSame( 1, $this->count_coupon_holds() );
	}

	/**
	 * @testdox Should close the place-order log of a refused checkout as one to delete, and keep it for a server error: $_dataName.
	 * @testWith [400, false]
	 *           [500, true]
	 *
	 * @param int  $status      HTTP status of the failure.
	 * @param bool $log_is_kept Whether the log is kept.
	 */
	public function test_failed_checkout_closes_the_place_order_log( int $status, bool $log_is_kept ): void {
		add_action(
			'woocommerce_store_api_checkout_order_processed',
			static function () use ( $status ) {
				throw new RouteException( 'test_extension_failure', 'An extension refused the order.', $status ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test value.
			}
		);

		$response = $this->check_out();

		$this->assertSame( $status, $response->get_status() );
		$order = $this->get_orders()[0];
		$this->assertSame( $log_is_kept, '' !== (string) $order->get_meta( '_debug_log_source' ) );
		$this->assertSame( ! $log_is_kept, '' !== (string) $order->get_meta( '_debug_log_source_pending_deletion' ) );
	}

	/**
	 * @testdox Should not touch the order of an earlier request when a later one fails before it has an order.
	 */
	public function test_request_state_is_reset_between_requests(): void {
		$placed = $this->check_out();
		WC()->cart->empty_cart();
		$saves = 0;
		add_action(
			'woocommerce_before_order_object_save',
			static function () use ( &$saves ) {
				++$saves;
			}
		);

		$empty = $this->check_out();

		$this->assertSame( 200, $placed->get_status(), (string) wp_json_encode( $placed->get_data() ) );
		$this->assertSame( 409, $empty->get_status() );
		$this->assertSame( 'woocommerce_rest_cart_empty', $empty->get_data()['code'] );
		$this->assertSame( 0, $saves, 'The failed request must not save the order of the request before it.' );
	}
}
