<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\POS\StoreApi\Routes;

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Internal\Orders\PointOfSaleOrderUtil;
use Automattic\WooCommerce\Internal\POS\StoreApi\IdempotencyKey;
use Automattic\WooCommerce\Internal\POS\StoreApi\OperatorSwap;
use Automattic\WooCommerce\Internal\POS\StoreApi\Policies;
use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\StoreApi\Utilities\OrderController;
use Automattic\WooCommerce\Tests\Blocks\Helpers\FixtureData;
use Automattic\WooCommerce\Tests\Internal\POS\StoreApi\PosStoreApiTestCase;

/**
 * Tests for the POS Checkout route.
 */
class CheckoutTest extends PosStoreApiTestCase {

	/**
	 * An idempotency key, as a client would generate it.
	 */
	private const KEY = '7b1d6d0e-8c53-4c0a-9a43-0f8a2a1c9e11';

	/**
	 * Id of the operator sending the requests.
	 *
	 * @var int
	 */
	private int $operator_id;

	/**
	 * A product at 10.
	 *
	 * @var \WC_Product
	 */
	private \WC_Product $product;

	/**
	 * Log in and create a product.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->product     = ( new FixtureData() )->get_simple_product( array( 'regular_price' => 10 ) );
		$this->operator_id = $this->log_in_as_operator();
	}

	/**
	 * Check out a new cart holding one of the product.
	 *
	 * @param array<string, mixed> $body Body of the checkout request.
	 * @return \WP_REST_Response
	 */
	private function check_out_new_cart( array $body = array() ): \WP_REST_Response {
		return $this->pos_checkout( $this->pos_add_item( $this->product ), $body );
	}

	/**
	 * Make checkout fail after the order is placed as pending, the way a faulty extension would.
	 *
	 * @param string|null $status Status to move the order to before failing, or null to leave it pending.
	 * @return callable The callback, to remove it again.
	 */
	private function fail_checkout_after_order_is_placed( ?string $status = null ): callable {
		$callback = static function ( \WC_Order $order ) use ( $status ) {
			if ( null !== $status ) {
				wc_get_order( $order->get_id() )->update_status( $status );
			}

			throw new RouteException( 'test_extension_failure', 'An extension refused the order.', 400 );
		};
		add_action( 'woocommerce_store_api_checkout_order_processed', $callback );

		return $callback;
	}

	/**
	 * A coupon that can be used once, so checkout puts a hold on it.
	 */
	private function create_single_use_coupon(): \WC_Coupon {
		return ( new FixtureData() )->get_coupon(
			array(
				'code'        => 'once',
				'amount'      => 1,
				'usage_limit' => 1,
			)
		);
	}

	/**
	 * The number of holds on a coupon.
	 *
	 * @param \WC_Coupon $coupon Coupon.
	 */
	private function count_coupon_holds( \WC_Coupon $coupon ): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $wpdb->postmeta WHERE post_id = %d AND meta_key LIKE %s", $coupon->get_id(), '_coupon_held_%' ) );
	}

	/**
	 * Ids of every order in the store, oldest first.
	 *
	 * @return int[]
	 */
	private function get_order_ids(): array {
		return wc_get_orders(
			array(
				'limit'   => 20,
				'return'  => 'ids',
				'status'  => array_merge( array_keys( wc_get_order_statuses() ), array( 'wc-checkout-draft' ) ),
				'orderby' => 'ID',
				'order'   => 'ASC',
			)
		);
	}

	/**
	 * @testdox Should place a pending POS order for a guest, with the operator in its meta and no payment method.
	 */
	public function test_checkout_places_a_pending_pos_order(): void {
		$response = $this->check_out_new_cart( array( 'created_via' => 'checkout' ) );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$data  = $response->get_data();
		$order = wc_get_order( $data['order_id'] );
		$this->assertInstanceOf( \WC_Order::class, $order );
		$this->assertSame( OrderStatus::PENDING, $data['status'] );
		$this->assertSame( '', $data['payment_result']['payment_status'], 'No payment is attempted.' );
		$this->assertSame( OrderStatus::PENDING, $order->get_status() );
		$this->assertTrue( $order->needs_payment() );
		$this->assertSame( '', $order->get_payment_method() );
		$this->assertSame( 'pos-rest-api', $order->get_created_via(), 'The route sets the marker, whatever the client sends.' );
		$this->assertTrue( PointOfSaleOrderUtil::is_pos_order( $order ) );
		$this->assertSame( 0, $order->get_customer_id() );
		$this->assertSame( (string) $this->operator_id, $order->get_meta( OperatorSwap::ORDER_META_KEY ) );
		$this->assertSame( '10.00', $order->get_total() );
		$this->assertSame( $this->operator_id, get_current_user_id(), 'The operator must be the current user again.' );
	}

	/**
	 * @testdox Should never store the order as a web Store API order, not even on its first save.
	 */
	public function test_order_is_marked_before_its_first_save(): void {
		$created_via = array();
		add_action(
			'woocommerce_new_order',
			static function ( $order_id, $order ) use ( &$created_via ) {
				$created_via[] = $order->get_created_via();
			},
			10,
			2
		);

		$this->check_out_new_cart();

		$this->assertSame( array( 'pos-rest-api' ), $created_via );
	}

	/**
	 * @testdox Should run the checkout handler as a guest and as a Store API request.
	 */
	public function test_checkout_handler_runs_as_guest(): void {
		$seen = array();
		add_action(
			'woocommerce_store_api_checkout_order_processed',
			static function () use ( &$seen ) {
				$seen = array(
					'user'      => get_current_user_id(),
					'operator'  => OperatorSwap::get_operator_id(),
					'store_api' => WC()->is_store_api_request(),
				);
			}
		);

		$_SERVER['REQUEST_URI'] = '/wp-json/wc/internal/pos/v1/checkout';
		$this->check_out_new_cart();

		$this->assertSame(
			array(
				'user'      => 0,
				'operator'  => $this->operator_id,
				'store_api' => true,
			),
			$seen
		);
	}

	/**
	 * @testdox Should restore the operator after a checkout that fails.
	 */
	public function test_operator_is_restored_after_a_failed_checkout(): void {
		$this->fail_checkout_after_order_is_placed();

		$response = $this->check_out_new_cart();

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'test_extension_failure', $response->get_data()['code'] );
		$this->assertSame( $this->operator_id, get_current_user_id() );
		$this->assertSame( 0, OperatorSwap::get_operator_id() );
	}

	/**
	 * @testdox Should refuse a checkout without the capability, and create nothing.
	 */
	public function test_checkout_requires_manage_woocommerce(): void {
		$token = $this->pos_add_item( $this->product );
		$this->log_in_as_operator( 'customer' );

		$response = $this->pos_checkout( $token );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'woocommerce_pos_cannot_access', $response->get_data()['code'] );
		$this->assertSame( array(), $this->get_order_ids() );
	}

	/**
	 * @testdox Should refuse a request that asks for payment through $param, and create no order.
	 * @testWith ["payment_method", "bacs"]
	 *           ["payment_data", [{"key": "token", "value": "abc"}]]
	 *
	 * @param string $param Request parameter.
	 * @param mixed  $value Its value.
	 */
	public function test_checkout_refuses_payment_parameters( string $param, $value ): void {
		( new FixtureData() )->payments_enable_bacs();

		$response = $this->check_out_new_cart( array( $param => $value ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'woocommerce_pos_checkout_payment_not_supported', $response->get_data()['code'] );
		$this->assertSame( array(), $this->get_order_ids() );
	}

	/**
	 * @testdox Should store the billing address, email and note the client sends, and refuse an email that is not one.
	 */
	public function test_checkout_takes_customer_details(): void {
		$placed  = $this->check_out_new_cart(
			array(
				'billing_address' => array(
					'first_name' => 'Ada',
					'email'      => 'ada@example.com',
				),
				'customer_note'   => 'Gift receipt, please.',
			)
		);
		$refused = $this->check_out_new_cart( array( 'billing_address' => array( 'email' => 'not-an-email' ) ) );

		$this->assertSame( 200, $placed->get_status(), (string) wp_json_encode( $placed->get_data() ) );
		$order = wc_get_order( $placed->get_data()['order_id'] );
		$this->assertSame( 'Ada', $order->get_billing_first_name() );
		$this->assertSame( 'ada@example.com', $order->get_billing_email() );
		$this->assertSame( 'Gift receipt, please.', $order->get_customer_note() );
		$this->assertSame( 400, $refused->get_status() );
	}

	/**
	 * @testdox Should check out as a guest and create no account when guest checkout is off and account creation is $signup.
	 * @testWith ["yes"]
	 *           ["no"]
	 *
	 * @param string $signup The "Allow customers to create an account during checkout" setting.
	 */
	public function test_checkout_never_creates_an_account( string $signup ): void {
		update_option( 'woocommerce_enable_guest_checkout', 'no' );
		update_option( 'woocommerce_enable_signup_and_login_from_checkout', $signup );
		$users_before = count_users()['total_users'];

		$response = $this->check_out_new_cart(
			array(
				'billing_address' => array(
					'first_name' => 'Ada',
					'last_name'  => 'Lovelace',
					'email'      => 'ada@example.com',
				),
				'create_account'  => true,
			)
		);

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( 0, wc_get_order( $response->get_data()['order_id'] )->get_customer_id() );
		$this->assertSame( 0, $response->get_data()['customer_id'] );
		$this->assertSame( $users_before, count_users()['total_users'] );
		$this->assertFalse( email_exists( 'ada@example.com' ) );
	}

	/**
	 * @testdox Should still refuse a guest on the web checkout route when guest checkout is off.
	 */
	public function test_web_checkout_still_refuses_guests(): void {
		update_option( 'woocommerce_enable_guest_checkout', 'no' );
		update_option( 'woocommerce_enable_signup_and_login_from_checkout', 'no' );
		wp_set_current_user( 0 );
		wc_load_cart();
		WC()->cart->add_to_cart( $this->product->get_id() );
		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'billing_address' => array(
					'first_name' => 'Ada',
					'last_name'  => 'Lovelace',
					'address_1'  => '1 Main St',
					'city'       => 'San Francisco',
					'state'      => 'CA',
					'postcode'   => '94110',
					'country'    => 'US',
					'email'      => 'ada@example.com',
				),
				'payment_method'  => 'bacs',
			)
		);

		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'woocommerce_rest_guest_checkout_disabled', $response->get_data()['code'] );
	}

	/**
	 * @testdox Should place an order without a shipping line or an address for a shippable cart in a store with shipping zones.
	 */
	public function test_checkout_needs_no_shipping(): void {
		( new FixtureData() )->shipping_add_flat_rate();
		$product = ( new FixtureData() )->get_simple_product(
			array(
				'regular_price' => 10,
				'weight'        => 10,
			)
		);

		$response = $this->pos_checkout( $this->pos_add_item( $product ) );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$order = wc_get_order( $response->get_data()['order_id'] );
		$this->assertSame( array(), $order->get_items( 'shipping' ) );
		$this->assertSame( '10.00', $order->get_total() );
		$this->assertSame( '', $order->get_shipping_address_1() );
	}

	/**
	 * @testdox Should check out a product the store has too little stock of, hold no stock, and reduce stock once when the order is paid: $_dataName.
	 * @dataProvider provide_products_without_enough_stock
	 *
	 * @param array<string, mixed> $props          Product props.
	 * @param int|null             $stock_when_paid Stock quantity once the order is paid, or null when stock is not managed.
	 */
	public function test_checkout_does_not_enforce_stock( array $props, ?int $stock_when_paid ): void {
		global $wpdb;
		$product = ( new FixtureData() )->get_simple_product( array_merge( array( 'regular_price' => 10 ), $props ) );

		$response = $this->pos_checkout( $this->pos_add_item( $product, 3 ) );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_reserved_stock" ) );
		$this->assertSame( $props['stock_quantity'] ?? null, wc_get_product( $product->get_id() )->get_stock_quantity(), 'An unpaid order must not reduce stock.' );

		$order = wc_get_order( $response->get_data()['order_id'] );
		$order->payment_complete();
		wc_maybe_reduce_stock_levels( $order->get_id() );

		$this->assertSame( $stock_when_paid, wc_get_product( $product->get_id() )->get_stock_quantity() );
	}

	/**
	 * Products the web checkout refuses to sell three of.
	 *
	 * @return array<string, array{array<string, mixed>, int|null}>
	 */
	public function provide_products_without_enough_stock(): array {
		return array(
			'out of stock'       => array( array( 'stock_status' => 'outofstock' ), null ),
			'not enough managed' => array(
				array(
					'manage_stock'   => true,
					'stock_quantity' => 1,
				),
				-2,
			),
		);
	}

	/**
	 * @testdox Should tax the order as the cart, at the store base, when tax is based on the $tax_based_on address and the billing address is elsewhere.
	 * @testWith ["shipping"]
	 *           ["billing"]
	 *
	 * @param string $tax_based_on The "Calculate tax based on" setting.
	 */
	public function test_order_tax_equals_cart_tax( string $tax_based_on ): void {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'no' );
		update_option( 'woocommerce_tax_based_on', $tax_based_on );
		update_option( 'woocommerce_default_country', 'US:CA' );
		foreach ( array( array( 'US', 'CA', '10.0000' ), array( 'GB', '', '20.0000' ) ) as $rate ) {
			\WC_Tax::_insert_tax_rate(
				array(
					'tax_rate_country' => $rate[0],
					'tax_rate_state'   => $rate[1],
					'tax_rate'         => $rate[2],
					'tax_rate_name'    => 'TAX ' . $rate[0],
				)
			);
		}
		$cart = $this->pos_add_items( array( array( 'id' => $this->product->get_id() ) ) );

		$response = $this->pos_checkout(
			$cart->get_headers()['Cart-Token'],
			array(
				'billing_address' => array(
					'city'     => 'London',
					'postcode' => 'SW1A 1AA',
					'country'  => 'GB',
				),
			)
		);

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$order = wc_get_order( $response->get_data()['order_id'] );
		$this->assertSame( 'GB', $order->get_billing_country() );
		$this->assertSame( '100', $cart->get_data()['totals']->total_tax );
		$this->assertSame( '1', $order->get_total_tax() );
		$this->assertSame( '11.00', $order->get_total() );
	}

	/**
	 * @testdox Should put the fee and the coupon of the cart on the order.
	 */
	public function test_order_carries_the_fee_and_the_coupon(): void {
		( new FixtureData() )->get_coupon(
			array(
				'code'   => 'one-off',
				'amount' => 1,
			)
		);
		$token = $this->pos_add_item( $this->product );
		$this->pos_request(
			'POST',
			'/cart/add-fee',
			$token,
			array(
				'id'     => 'fee-1',
				'name'   => 'Gift wrapping',
				'amount' => '250',
			)
		);
		$this->pos_request( 'POST', '/cart/apply-coupon', $token, array( 'code' => 'one-off' ) );

		$response = $this->pos_checkout( $token );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$order = wc_get_order( $response->get_data()['order_id'] );
		$fees  = array_values( $order->get_fees() );
		$this->assertCount( 1, $fees );
		$this->assertSame( 'Gift wrapping', $fees[0]->get_name() );
		$this->assertSame( '2.50', wc_format_decimal( $fees[0]->get_total(), 2 ) );
		$this->assertSame( array( 'one-off' ), $order->get_coupon_codes() );
		$this->assertSame( '11.50', $order->get_total() );
	}

	/**
	 * @testdox Should refuse to check out a cart that holds only a fee.
	 */
	public function test_fee_only_cart_cannot_check_out(): void {
		$token = $this->pos_request(
			'POST',
			'/cart/add-fee',
			'',
			array(
				'id'     => 'fee-1',
				'name'   => 'Gift wrapping',
				'amount' => '250',
			)
		)->get_headers()['Cart-Token'];

		$response = $this->pos_checkout( $token );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'woocommerce_rest_cart_empty', $response->get_data()['code'] );
		$this->assertSame( array(), $this->get_order_ids() );
	}

	/**
	 * @testdox Should end the cart session with the sale: no token in the response, and nothing of the sale in a cart read with the old token.
	 */
	public function test_checkout_discards_the_session(): void {
		global $wpdb;
		$token = $this->pos_add_item( $this->product );
		$this->pos_request(
			'POST',
			'/cart/add-fee',
			$token,
			array(
				'id'     => 'fee-1',
				'name'   => 'Gift wrapping',
				'amount' => '250',
			)
		);

		$checkout  = $this->pos_checkout( $token, array( 'billing_address' => array( 'email' => 'ada@example.com' ) ) );
		$next_sale = $this->pos_add_items( array( array( 'id' => $this->product->get_id() ) ), $token );

		$this->assertSame( 200, $checkout->get_status(), (string) wp_json_encode( $checkout->get_data() ) );
		$this->assertArrayNotHasKey( 'Cart-Token', $checkout->get_headers() );
		$this->assertSame( 201, $next_sale->get_status() );
		$this->assertCount( 1, $next_sale->get_data()['items'] );
		$this->assertSame( 1, $next_sale->get_data()['items'][0]['quantity'] );
		$this->assertSame( array(), $next_sale->get_data()['fees'] );
		$this->assertSame( '', $next_sale->get_data()['billing_address']->email );
		$this->assertSame( '1000', $next_sale->get_data()['totals']->total_price );
		$this->assertSame( 1, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}woocommerce_sessions" ), 'Only the session of the next sale is stored.' );
	}

	/**
	 * @testdox Should refuse a second checkout on the token of a finished sale as an empty cart, and create no second order.
	 */
	public function test_checkout_again_after_success_creates_no_second_order(): void {
		$token = $this->pos_add_item( $this->product );
		$first = $this->pos_checkout( $token );

		$second = $this->pos_checkout( $token );

		$this->assertSame( 409, $second->get_status() );
		$this->assertSame( 'woocommerce_rest_cart_empty', $second->get_data()['code'] );
		$this->assertSame( array( $first->get_data()['order_id'] ), $this->get_order_ids() );
	}

	/**
	 * @testdox Should reuse the order of a failed checkout when the cart is unchanged, and place a new one when it changed.
	 */
	public function test_checkout_again_after_failure(): void {
		$token    = $this->pos_add_item( $this->product );
		$callback = $this->fail_checkout_after_order_is_placed();
		$failed   = $this->pos_checkout( $token );
		remove_action( 'woocommerce_store_api_checkout_order_processed', $callback );
		$failed_order_ids = $this->get_order_ids();

		$unchanged_token = $this->pos_add_item( $this->product );
		add_action( 'woocommerce_store_api_checkout_order_processed', $callback );
		$this->pos_checkout( $unchanged_token );
		remove_action( 'woocommerce_store_api_checkout_order_processed', $callback );
		$order_ids_before_retries = $this->get_order_ids();

		$retry_unchanged = $this->pos_checkout( $unchanged_token );
		$this->pos_add_items( array( array( 'id' => $this->product->get_id() ) ), $token );
		$retry_changed = $this->pos_checkout( $token );

		$this->assertSame( 400, $failed->get_status() );
		$this->assertArrayHasKey( 'Cart-Token', $failed->get_headers(), 'A failed checkout keeps its session.' );
		$this->assertCount( 1, $failed_order_ids );
		$this->assertSame( OrderStatus::PENDING, wc_get_order( $failed_order_ids[0] )->get_status() );
		$this->assertSame( 200, $retry_unchanged->get_status(), (string) wp_json_encode( $retry_unchanged->get_data() ) );
		$this->assertSame( $order_ids_before_retries[1], $retry_unchanged->get_data()['order_id'], 'The unchanged cart must get its own order back.' );
		$this->assertSame( 200, $retry_changed->get_status(), (string) wp_json_encode( $retry_changed->get_data() ) );
		$this->assertNotContains( $retry_changed->get_data()['order_id'], $order_ids_before_retries, 'The changed cart must get a new order.' );
		$this->assertSame( '20.00', wc_get_order( $retry_changed->get_data()['order_id'] )->get_total() );
		$this->assertSame( OrderStatus::PENDING, wc_get_order( $failed_order_ids[0] )->get_status(), 'The order of the first attempt is left unpaid.' );
		$this->assertCount( 3, $this->get_order_ids() );
	}

	/**
	 * Make checkout fail between holding the coupons and placing the order as pending.
	 *
	 * Leaves a stock hold on the order too, which a POS order never has by itself, to show what the failure releases.
	 *
	 * @param string|null $status Status something moves the order to before the failure, or null to leave it a draft.
	 */
	private function fail_checkout_while_coupons_are_held( ?string $status ): void {
		add_filter(
			'woocommerce_hold_stock_for_checkout',
			function () use ( $status ) {
				global $wpdb;
				$order = wc_get_order( $this->get_order_ids()[0] );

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
	 * The number of stock holds in the store.
	 */
	private function count_stock_holds(): int {
		global $wpdb;

		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_reserved_stock" );
	}

	/**
	 * @testdox Should save the order as far as it got and give back its coupon and stock when checkout fails.
	 */
	public function test_failed_checkout_saves_the_order_and_releases_holds(): void {
		$coupon = $this->create_single_use_coupon();
		$token  = $this->pos_add_item( $this->product );
		$this->pos_request( 'POST', '/cart/apply-coupon', $token, array( 'code' => 'once' ) );
		$holds_during_checkout = null;
		add_filter(
			'woocommerce_hold_stock_for_checkout',
			function ( $hold ) use ( $coupon, &$holds_during_checkout ) {
				$holds_during_checkout = $this->count_coupon_holds( $coupon );

				return $hold;
			},
			9
		);
		$this->fail_checkout_while_coupons_are_held( null );

		$response = $this->pos_checkout( $token, array( 'customer_note' => 'Set after the last save.' ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'test_extension_failure', $response->get_data()['code'] );
		$this->assertSame( 1, $holds_during_checkout, 'Checkout must have held the coupon for this test to mean anything.' );
		$this->assertSame( 0, $this->count_coupon_holds( $coupon ) );
		$this->assertSame( 0, $this->count_stock_holds() );
		$order = wc_get_order( $this->get_order_ids()[0] );
		$this->assertSame( OrderStatus::CHECKOUT_DRAFT, $order->get_status() );
		$this->assertSame( 'Set after the last save.', $order->get_customer_note() );
		$this->assertSame( 'pos-rest-api', $order->get_created_via() );
	}

	/**
	 * @testdox Should keep what an order holds when it moved past payment before checkout failed.
	 */
	public function test_failed_checkout_keeps_holds_of_an_order_past_payment(): void {
		$token = $this->pos_add_item( $this->product );
		$this->fail_checkout_while_coupons_are_held( OrderStatus::ON_HOLD );

		$response = $this->pos_checkout( $token );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'test_extension_failure', $response->get_data()['code'] );
		$this->assertSame( 1, $this->count_stock_holds() );
	}

	/**
	 * @testdox Should not touch the order of an earlier request when a later one fails before it has an order.
	 */
	public function test_request_state_is_reset_between_requests(): void {
		$placed = $this->check_out_new_cart();
		$saves  = 0;
		add_action(
			'woocommerce_before_order_object_save',
			static function () use ( &$saves ) {
				++$saves;
			}
		);

		$empty = $this->pos_checkout( '' );

		$this->assertSame( 200, $placed->get_status(), (string) wp_json_encode( $placed->get_data() ) );
		$this->assertSame( 409, $empty->get_status() );
		$this->assertSame( 'woocommerce_rest_cart_empty', $empty->get_data()['code'] );
		$this->assertSame( 0, $saves, 'The failed request must not save the order of the request before it.' );
	}

	/**
	 * @testdox Should refuse checkout while another request holds the lock of the session's order.
	 */
	public function test_checkout_refuses_a_locked_order(): void {
		global $wpdb;
		$token    = $this->pos_add_item( $this->product );
		$callback = $this->fail_checkout_after_order_is_placed();
		$this->pos_checkout( $token );
		remove_action( 'woocommerce_store_api_checkout_order_processed', $callback );
		$order_id = $this->get_order_ids()[0];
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

		$response = $this->pos_checkout( $token );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'woocommerce_rest_checkout_order_locked', $response->get_data()['code'] );
		$this->assertArrayHasKey( 'cart', $response->get_data()['data'], 'A conflict returns the cart.' );
		$this->assertSame( OrderStatus::PENDING, wc_get_order( $order_id )->get_status() );
	}

	/**
	 * @testdox Should refuse checkout when another request saved the session after this one loaded it.
	 */
	public function test_checkout_refuses_a_session_another_request_changed(): void {
		global $wpdb;
		$token = $this->pos_add_item( $this->product );
		add_action(
			'woocommerce_cart_loaded_from_session',
			static function () use ( $wpdb ) {
				$wpdb->query( "UPDATE {$wpdb->prefix}woocommerce_sessions SET session_value = 'a:1:{s:4:\"cart\";s:6:\"a:0:{}\";}'" );
			}
		);

		$response = $this->pos_checkout( $token );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'woocommerce_rest_checkout_session_changed', $response->get_data()['code'] );
		$this->assertSame( array(), $this->get_order_ids() );
	}

	/**
	 * @testdox Should require a billing email for a cart with a downloadable product, and place the order once it has one.
	 */
	public function test_downloadable_product_needs_a_billing_email(): void {
		$download = ( new FixtureData() )->get_simple_product(
			array(
				'regular_price' => 10,
				'virtual'       => true,
				'downloadable'  => true,
			)
		);
		$token    = (string) $this->pos_add_items( array( array( 'id' => $this->product->get_id() ), array( 'id' => $download->get_id() ) ) )->get_headers()['Cart-Token'];

		$refused = $this->pos_checkout( $token );
		$placed  = $this->pos_checkout( $token, array( 'billing_address' => array( 'email' => 'ada@example.com' ) ) );

		$this->assertSame( 400, $refused->get_status() );
		$this->assertSame( 'woocommerce_rest_missing_email_address', $refused->get_data()['code'] );
		$this->assertSame( 200, $placed->get_status(), (string) wp_json_encode( $placed->get_data() ) );
		$this->assertSame( 'ada@example.com', wc_get_order( $placed->get_data()['order_id'] )->get_billing_email() );
		$this->assertSame( array( $placed->get_data()['order_id'] ), $this->get_order_ids(), 'The second attempt must reuse the order of the first.' );
	}

	/**
	 * @testdox Should decide whether a billing email is required from the cart of each request, not from the request before it.
	 */
	public function test_billing_email_requirement_follows_the_cart_of_each_request(): void {
		$download = ( new FixtureData() )->get_simple_product(
			array(
				'regular_price' => 10,
				'virtual'       => true,
				'downloadable'  => true,
			)
		);

		$before  = $this->check_out_new_cart();
		$refused = $this->pos_checkout( $this->pos_add_item( $download ) );
		$after   = $this->check_out_new_cart();

		$this->assertSame( 200, $before->get_status(), (string) wp_json_encode( $before->get_data() ) );
		$this->assertSame( 400, $refused->get_status(), 'A cart with a downloadable product needs an email after a cart that needed none.' );
		$this->assertSame( 'woocommerce_rest_missing_email_address', $refused->get_data()['code'] );
		$this->assertSame( 200, $after->get_status(), 'A cart without a downloadable product needs no email after a cart that needed one.' );
	}

	/**
	 * @testdox Should place an order without a billing email for a virtual product that is not downloadable.
	 */
	public function test_virtual_product_needs_no_billing_email(): void {
		$service = ( new FixtureData() )->get_simple_product(
			array(
				'regular_price' => 10,
				'virtual'       => true,
			)
		);

		$response = $this->pos_checkout( $this->pos_add_item( $service ) );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( '', wc_get_order( $response->get_data()['order_id'] )->get_billing_email() );
	}

	/**
	 * @testdox Should leave a sale with nothing to pay pending, unpaid and with its stock untouched until it is completed: $_dataName.
	 * @dataProvider provide_zero_total_carts
	 *
	 * @param float $price       Price of the product.
	 * @param bool  $with_coupon Whether a coupon takes the whole price off.
	 */
	public function test_zero_total_checkout_stays_pending( float $price, bool $with_coupon ): void {
		$product = ( new FixtureData() )->get_simple_product(
			array(
				'regular_price'  => $price,
				'manage_stock'   => true,
				'stock_quantity' => 5,
			)
		);
		$token   = $this->pos_add_item( $product, 2 );
		if ( $with_coupon ) {
			( new FixtureData() )->get_coupon(
				array(
					'code'          => 'allfree',
					'discount_type' => 'percent',
					'amount'        => 100,
				)
			);
			$this->pos_request( 'POST', '/cart/apply-coupon', $token, array( 'code' => 'allfree' ) );
		}
		// The emails of a paid order are sent on these.
		$paid  = 0;
		$count = static function () use ( &$paid ) {
			++$paid;
		};
		add_action( 'woocommerce_payment_complete', $count );
		add_action( 'woocommerce_order_status_processing', $count );
		add_action( 'woocommerce_order_status_completed', $count );

		$response = $this->pos_checkout( $token, array( 'billing_address' => array( 'email' => 'ada@example.com' ) ) );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( OrderStatus::PENDING, $response->get_data()['status'] );
		$this->assertSame( '', $response->get_data()['payment_result']['payment_status'] );
		$order = wc_get_order( $response->get_data()['order_id'] );
		$this->assertSame( OrderStatus::PENDING, $order->get_status() );
		$this->assertSame( '0.00', $order->get_total() );
		$this->assertNull( $order->get_date_paid() );
		$this->assertSame( '', $order->get_payment_method() );
		$this->assertSame( 0, $paid, 'Checkout must not complete the payment, nor move the order to a paid status.' );
		$this->assertSame( 5, wc_get_product( $product->get_id() )->get_stock_quantity() );
		$this->assertSame( '', (string) $order->get_meta( '_order_stock_reduced' ) );

		$order->payment_complete();

		$this->assertTrue( wc_get_order( $order->get_id() )->is_paid() );
		$this->assertGreaterThan( 0, $paid );
		$this->assertSame( 3, wc_get_product( $product->get_id() )->get_stock_quantity(), 'Stock drops once, when the app completes the order.' );
	}

	/**
	 * Carts with nothing to pay.
	 *
	 * @return array<string, array{float, bool}>
	 */
	public function provide_zero_total_carts(): array {
		return array(
			'free product'               => array( 0.0, false ),
			'coupon for the whole price' => array( 10.0, true ),
		);
	}

	/**
	 * @testdox Should still take a web order with nothing to pay for paid at checkout.
	 */
	public function test_web_zero_total_checkout_is_still_paid(): void {
		$product = ( new FixtureData() )->get_simple_product(
			array(
				'regular_price'  => 0,
				'manage_stock'   => true,
				'stock_quantity' => 5,
			)
		);
		wp_set_current_user( 0 );
		wc_load_cart();
		WC()->cart->add_to_cart( $product->get_id() );
		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'billing_address' => array(
					'first_name' => 'Ada',
					'last_name'  => 'Lovelace',
					'address_1'  => '1 Main St',
					'city'       => 'San Francisco',
					'state'      => 'CA',
					'postcode'   => '94110',
					'country'    => 'US',
					'email'      => 'ada@example.com',
					'phone'      => '5555555555',
				),
			)
		);

		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$order = wc_get_order( $response->get_data()['order_id'] );
		$this->assertTrue( $order->is_paid() );
		$this->assertNotNull( $order->get_date_paid() );
		$this->assertSame( 4, wc_get_product( $product->get_id() )->get_stock_quantity() );
	}

	/**
	 * @testdox Should leave the payment need of an order alone outside a POS request.
	 */
	public function test_needs_payment_rule_does_nothing_on_web(): void {
		$order = wc_create_order();

		$this->assertFalse( Policies::handle_order_needs_payment( false, $order, array( OrderStatus::PENDING ) ) );
		$this->assertFalse( $order->needs_payment() );
	}

	/**
	 * @testdox Should store the idempotency key on the order, and answer a repeat of the request with that order and no second one: $_dataName.
	 * @dataProvider provide_repeated_requests
	 *
	 * @param string|null $repeat_token Cart token of the repeat, or null for the token of the finished sale.
	 */
	public function test_repeat_with_the_same_key_returns_the_order( ?string $repeat_token ): void {
		$token = $this->pos_add_item( $this->product );

		$first  = $this->pos_checkout( $token, array(), self::KEY );
		$second = $this->pos_checkout( $repeat_token ?? $token, array(), self::KEY );

		$this->assertSame( 200, $first->get_status(), (string) wp_json_encode( $first->get_data() ) );
		$this->assertArrayNotHasKey( 'Idempotent-Replayed', $first->get_headers() );
		$order = wc_get_order( $first->get_data()['order_id'] );
		$this->assertSame( self::KEY, $order->get_meta( IdempotencyKey::ORDER_META_KEY ) );
		$this->assertSame( 200, $second->get_status(), (string) wp_json_encode( $second->get_data() ) );
		$this->assertSame( 'true', $second->get_headers()['Idempotent-Replayed'] );
		$this->assertArrayNotHasKey( 'Cart-Token', $second->get_headers() );
		$this->assertSame( $first->get_data()['order_id'], $second->get_data()['order_id'] );
		$this->assertSame( $first->get_data()['order_key'], $second->get_data()['order_key'] );
		$this->assertSame( OrderStatus::PENDING, $second->get_data()['status'] );
		$this->assertSame( array( $order->get_id() ), $this->get_order_ids() );
		$this->assertSame( $this->operator_id, get_current_user_id() );
	}

	/**
	 * Repeats of a checkout request.
	 *
	 * @return array<string, array{string|null}>
	 */
	public function provide_repeated_requests(): array {
		return array(
			'with the token of the finished sale'     => array( null ),
			'without a cart token'                    => array( '' ),
			'with a token that is no longer accepted' => array( 'not.a.token' ),
		);
	}

	/**
	 * @testdox Should answer with the order, and end the new cart, when the same sale is built again and checked out with the same key.
	 */
	public function test_same_cart_built_again_with_the_same_key_returns_the_order(): void {
		( new FixtureData() )->get_coupon(
			array(
				'code'   => 'one-off',
				'amount' => 1,
			)
		);
		$build_cart  = function (): string {
			$token = $this->pos_add_item( $this->product );
			$this->pos_request( 'POST', '/cart/apply-coupon', $token, array( 'code' => 'one-off' ) );
			$this->pos_request(
				'POST',
				'/cart/add-fee',
				$token,
				array(
					'id'     => 'fee-1',
					'name'   => 'Gift wrapping',
					'amount' => '250',
				)
			);

			return $token;
		};
		$first       = $this->pos_checkout( $build_cart(), array(), self::KEY );
		$again_token = $build_cart();

		$second = $this->pos_checkout( $again_token, array(), self::KEY );

		$this->assertSame( 200, $second->get_status(), (string) wp_json_encode( $second->get_data() ) );
		$this->assertSame( $first->get_data()['order_id'], $second->get_data()['order_id'] );
		$this->assertSame( 'true', $second->get_headers()['Idempotent-Replayed'] );
		$this->assertArrayNotHasKey( 'Cart-Token', $second->get_headers() );
		$this->assertSame( 0, $this->pos_request( 'GET', '/cart', $again_token )->get_data()['items_count'] );
		$this->assertSame( '11.50', wc_get_order( $first->get_data()['order_id'] )->get_total() );
		$this->assertCount( 1, $this->get_order_ids() );
	}

	/**
	 * @testdox Should refuse a cart that differs from the one a used key placed an order from only by its $_dataName.
	 * @testWith ["fee"]
	 *           ["coupon"]
	 *
	 * @param string $difference What the second cart has and the first did not.
	 */
	public function test_cart_with_another_fee_or_coupon_is_a_different_cart( string $difference ): void {
		( new FixtureData() )->get_coupon(
			array(
				'code'   => 'nothing-off',
				'amount' => 0,
			)
		);
		$this->pos_checkout( $this->pos_add_item( $this->product ), array(), self::KEY );
		$token = $this->pos_add_item( $this->product );
		if ( 'fee' === $difference ) {
			$fee = array(
				'id'     => 'fee-1',
				'name'   => 'Gift wrapping',
				'amount' => '250',
			);
			$this->pos_request( 'POST', '/cart/add-fee', $token, $fee );
		} else {
			$this->pos_request( 'POST', '/cart/apply-coupon', $token, array( 'code' => 'nothing-off' ) );
		}

		$response = $this->pos_checkout( $token, array(), self::KEY );

		$this->assertSame( 409, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'woocommerce_pos_idempotency_key_reused', $response->get_data()['code'] );
		$this->assertCount( 1, $this->get_order_ids() );
	}

	/**
	 * @testdox Should refuse a different cart sent with a key that already placed an order, and leave that cart alone.
	 */
	public function test_different_cart_with_a_used_key_is_refused(): void {
		$first       = $this->pos_checkout( $this->pos_add_item( $this->product ), array(), self::KEY );
		$other_token = $this->pos_add_item( $this->product, 2 );

		$second = $this->pos_checkout( $other_token, array(), self::KEY );

		$this->assertSame( 200, $first->get_status(), (string) wp_json_encode( $first->get_data() ) );
		$this->assertSame( 409, $second->get_status() );
		$this->assertSame( 'woocommerce_pos_idempotency_key_reused', $second->get_data()['code'] );
		$this->assertArrayHasKey( 'Cart-Token', $second->get_headers() );
		$this->assertSame( 2, $this->pos_request( 'GET', '/cart', $other_token )->get_data()['items_count'] );
		$this->assertCount( 1, $this->get_order_ids() );
	}

	/**
	 * @testdox Should refuse a key that is not 16 to 64 letters, digits, hyphens or underscores, and place no order: $_dataName.
	 * @testWith ["too-short"]
	 *           ["has spaces in it, and more"]
	 *           ["aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa"]
	 *
	 * @param string $key Key to send.
	 */
	public function test_invalid_key_is_refused( string $key ): void {
		$response = $this->pos_checkout( $this->pos_add_item( $this->product ), array(), $key );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'woocommerce_pos_idempotency_key_invalid', $response->get_data()['code'] );
		$this->assertSame( array(), $this->get_order_ids() );
	}

	/**
	 * @testdox Should answer a repeat with the order in the status it has now: $status.
	 * @testWith ["processing"]
	 *           ["cancelled"]
	 *
	 * @param string $status Status the order moved to after checkout.
	 */
	public function test_repeat_returns_the_order_as_it_is_now( string $status ): void {
		$first = $this->pos_checkout( $this->pos_add_item( $this->product ), array(), self::KEY );
		wc_get_order( $first->get_data()['order_id'] )->update_status( $status );

		$second = $this->pos_checkout( '', array(), self::KEY );

		$this->assertSame( 200, $second->get_status(), (string) wp_json_encode( $second->get_data() ) );
		$this->assertSame( $first->get_data()['order_id'], $second->get_data()['order_id'] );
		$this->assertSame( $status, $second->get_data()['status'] );
		$this->assertCount( 1, $this->get_order_ids() );
	}

	/**
	 * @testdox Should place a new order for a key whose order is $_dataName.
	 * @dataProvider provide_orders_that_no_longer_count
	 *
	 * @param callable $change Receives the order of the first checkout and makes it stop counting.
	 */
	public function test_key_of_an_order_that_no_longer_counts_places_a_new_order( callable $change ): void {
		$first = $this->pos_checkout( $this->pos_add_item( $this->product ), array(), self::KEY );
		$change( wc_get_order( $first->get_data()['order_id'] ) );

		$without_cart = $this->pos_checkout( '', array(), self::KEY );
		$second       = $this->pos_checkout( $this->pos_add_item( $this->product ), array(), self::KEY );

		$this->assertSame( 409, $without_cart->get_status() );
		$this->assertSame( 'woocommerce_rest_cart_empty', $without_cart->get_data()['code'], 'Without a cart there is nothing to place.' );
		$this->assertSame( 200, $second->get_status(), (string) wp_json_encode( $second->get_data() ) );
		$this->assertArrayNotHasKey( 'Idempotent-Replayed', $second->get_headers() );
		$this->assertNotSame( $first->get_data()['order_id'], $second->get_data()['order_id'] );
		$this->assertSame( OrderStatus::PENDING, wc_get_order( $second->get_data()['order_id'] )->get_status() );
	}

	/**
	 * Ways the order of a key stops counting.
	 *
	 * @return array<string, array{callable}>
	 */
	public function provide_orders_that_no_longer_count(): array {
		return array(
			'in the trash'                     => array(
				static function ( \WC_Order $order ) {
					$order->delete( false );
				},
			),
			'older than the keys are kept for' => array(
				static function ( \WC_Order $order ) {
					$order->set_date_created( time() - IdempotencyKey::LIFETIME - HOUR_IN_SECONDS );
					$order->save();
				},
			),
		);
	}

	/**
	 * @testdox Should not store the key of a checkout that fails, so the next attempt with it places the order.
	 */
	public function test_failed_checkout_does_not_use_up_the_key(): void {
		$token    = $this->pos_add_item( $this->product );
		$callback = $this->fail_checkout_after_order_is_placed();
		$failed   = $this->pos_checkout( $token, array(), self::KEY );
		remove_action( 'woocommerce_store_api_checkout_order_processed', $callback );
		$key_after_failure = wc_get_order( $this->get_order_ids()[0] )->get_meta( IdempotencyKey::ORDER_META_KEY );

		$retry = $this->pos_checkout( $token, array(), self::KEY );

		$this->assertSame( 400, $failed->get_status() );
		$this->assertSame( '', $key_after_failure );
		$this->assertSame( 200, $retry->get_status(), (string) wp_json_encode( $retry->get_data() ) );
		$this->assertArrayNotHasKey( 'Idempotent-Replayed', $retry->get_headers() );
		$this->assertSame( self::KEY, wc_get_order( $retry->get_data()['order_id'] )->get_meta( IdempotencyKey::ORDER_META_KEY ) );
		$this->assertCount( 1, $this->get_order_ids() );
	}

	/**
	 * @testdox Should refuse a request while another request is using the same key, and place no order.
	 */
	public function test_key_in_use_by_another_request_is_refused(): void {
		global $wpdb;
		$token = $this->pos_add_item( $this->product );
		// The lock of another request: a row this process does not own, released a minute from now.
		$wpdb->insert(
			$wpdb->options,
			array(
				'option_name'  => IdempotencyKey::LOCK_OPTION_PREFIX . md5( self::KEY ),
				'option_value' => number_format( microtime( true ) + 60, 6, '.', '' ),
				'autoload'     => 'no',
			)
		);

		$response = $this->pos_checkout( $token, array(), self::KEY );

		$wpdb->delete( $wpdb->options, array( 'option_name' => IdempotencyKey::LOCK_OPTION_PREFIX . md5( self::KEY ) ) );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'woocommerce_pos_idempotency_key_in_use', $response->get_data()['code'] );
		$this->assertSame( array(), $this->get_order_ids() );
	}

	/**
	 * @testdox Should release the key when the request ends, whether it placed an order or not.
	 */
	public function test_key_is_released_after_the_request(): void {
		global $wpdb;

		$this->pos_checkout( '', array(), self::KEY );
		$this->pos_checkout( $this->pos_add_item( $this->product ), array(), self::KEY );
		$this->pos_checkout( '', array(), self::KEY );

		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $wpdb->options WHERE option_name LIKE %s", IdempotencyKey::LOCK_OPTION_PREFIX . '%' ) ) );
	}

	/**
	 * @testdox Should ignore the idempotency key header on the web checkout route.
	 */
	public function test_web_checkout_ignores_the_key(): void {
		$order_ids = array();
		foreach ( array( 1, 2 ) as $attempt ) {
			wp_set_current_user( 0 );
			wc_load_cart();
			WC()->cart->add_to_cart( $this->product->get_id() );
			$request = new \WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
			$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
			$request->set_header( 'Idempotency-Key', self::KEY );
			$request->set_body_params(
				array(
					'billing_address' => array(
						'first_name' => 'Ada',
						'last_name'  => 'Lovelace',
						'address_1'  => '1 Main St',
						'city'       => 'San Francisco',
						'state'      => 'CA',
						'postcode'   => '94110',
						'country'    => 'US',
						'email'      => 'ada@example.com',
						'phone'      => '5555555555',
					),
					'payment_method'  => 'bacs',
				)
			);

			$response = rest_get_server()->dispatch( $request );

			$this->assertSame( 200, $response->get_status(), "Attempt $attempt: " . wp_json_encode( $response->get_data() ) );
			$this->assertArrayNotHasKey( 'Idempotent-Replayed', $response->get_headers() );
			$order_ids[] = $response->get_data()['order_id'];
		}

		$this->assertNotSame( $order_ids[0], $order_ids[1] );
		$this->assertSame( '', wc_get_order( $order_ids[0] )->get_meta( IdempotencyKey::ORDER_META_KEY ) );
	}

	/**
	 * @testdox Should place an order with no payment method, email or address whatever callbacks on the removed internal checkout hooks return.
	 */
	public function test_removed_internal_checkout_hooks_do_not_bring_the_requirements_back(): void {
		add_filter( 'internal_woocommerce_store_api_checkout_payment_method_required', '__return_true' );
		add_filter( 'internal_woocommerce_store_api_checkout_billing_email_required', '__return_true' );
		add_filter( 'internal_woocommerce_store_api_checkout_validate_addresses', '__return_true' );

		$response = $this->check_out_new_cart();

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$order = wc_get_order( $response->get_data()['order_id'] );
		$this->assertSame( OrderStatus::PENDING, $order->get_status() );
		$this->assertSame( '', $order->get_payment_method() );
		$this->assertSame( '', $order->get_billing_email() );
		$this->assertSame( '', $order->get_billing_address_1() );
	}

	/**
	 * @testdox Should refuse a web checkout without a payment method, without an email and without an address, as before.
	 * @testWith ["payment_method", "woocommerce_rest_checkout_missing_payment_method"]
	 *           ["email", "woocommerce_rest_missing_email_address"]
	 *           ["address", "woocommerce_rest_invalid_address_country"]
	 *
	 * @param string $missing    What the request leaves out.
	 * @param string $error_code Error code of the refusal.
	 */
	public function test_web_checkout_keeps_its_requirements( string $missing, string $error_code ): void {
		wp_set_current_user( 0 );
		( new FixtureData() )->payments_enable_bacs();
		add_filter( 'woocommerce_cart_needs_shipping', '__return_false' );
		wc_load_cart();
		WC()->cart->add_to_cart( $this->product->get_id() );

		$billing_address = array(
			'first_name' => 'Ada',
			'last_name'  => 'Lovelace',
			'address_1'  => '1 Main St',
			'city'       => 'San Francisco',
			'state'      => 'CA',
			'postcode'   => '94105',
			'country'    => 'US',
			'email'      => 'ada@example.com',
		);
		if ( 'email' === $missing ) {
			$billing_address['email'] = '';
		}
		if ( 'address' === $missing ) {
			$billing_address = array_merge( array_fill_keys( array_keys( $billing_address ), '' ), array( 'email' => 'ada@example.com' ) );
		}

		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'billing_address' => $billing_address,
				'payment_method'  => 'payment_method' === $missing ? '' : 'bacs',
			)
		);
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 400, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( $error_code, $response->get_data()['code'] );
	}

	/**
	 * @testdox Should leave the orders of web requests alone.
	 */
	public function test_checkout_policies_do_nothing_on_web(): void {
		$order = new \WC_Order();
		$order->set_created_via( 'store-api' );

		$order->save();

		$this->assertSame( 'store-api', wc_get_order( $order->get_id() )->get_created_via() );
		$this->assertSame( '', wc_get_order( $order->get_id() )->get_meta( OperatorSwap::ORDER_META_KEY ) );
	}

	/**
	 * A customer account with a saved billing address.
	 *
	 * @param string $email Email of the account.
	 * @return int The user id.
	 */
	private function create_customer_with_billing( string $email = 'grace@example.com' ): int {
		$customer_id = self::factory()->user->create(
			array(
				'role'       => 'customer',
				'user_email' => $email,
			)
		);
		update_user_meta( $customer_id, 'billing_first_name', 'Grace' );
		update_user_meta( $customer_id, 'billing_last_name', 'Hopper' );
		update_user_meta( $customer_id, 'billing_address_1', '1 Navy Yard' );
		update_user_meta( $customer_id, 'billing_city', 'Arlington' );
		update_user_meta( $customer_id, 'billing_state', 'VA' );
		update_user_meta( $customer_id, 'billing_postcode', '22201' );
		update_user_meta( $customer_id, 'billing_country', 'US' );
		update_user_meta( $customer_id, 'billing_email', 'billing-' . $email );

		return $customer_id;
	}

	/**
	 * @testdox Should attach the customer the request names to the order, keep the operator in its meta, and run the handler as a guest.
	 */
	public function test_checkout_attaches_the_customer(): void {
		$customer_id   = $this->create_customer_with_billing();
		$handler_users = array();
		add_action(
			'woocommerce_store_api_checkout_order_processed',
			static function () use ( &$handler_users ) {
				$handler_users[] = get_current_user_id();
			}
		);

		$response = $this->check_out_new_cart( array( 'customer_id' => $customer_id ) );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$data  = $response->get_data();
		$order = wc_get_order( $data['order_id'] );
		$this->assertSame( $customer_id, $order->get_customer_id() );
		$this->assertSame( $customer_id, $data['customer_id'] );
		$this->assertSame( (string) $this->operator_id, $order->get_meta( OperatorSwap::ORDER_META_KEY ) );
		$this->assertSame( 'pos-rest-api', $order->get_created_via() );
		$this->assertSame( OrderStatus::PENDING, $order->get_status() );
		$this->assertSame( array( 0 ), $handler_users, 'The handler must not run as the customer, nor as the operator.' );
		$this->assertSame( $this->operator_id, get_current_user_id(), 'The operator must be the current user again.' );
	}

	/**
	 * @testdox Should place a guest order when the customer id is $_dataName.
	 * @testWith [{}]
	 *           [{"customer_id": 0}]
	 *
	 * @param array<string, mixed> $body Body of the checkout request.
	 */
	public function test_checkout_without_a_customer_is_a_guest_order( array $body ): void {
		$response = $this->check_out_new_cart( $body );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( 0, wc_get_order( $response->get_data()['order_id'] )->get_customer_id() );
	}

	/**
	 * @testdox Should refuse a customer id that is not a user, and create no order.
	 */
	public function test_checkout_refuses_an_unknown_customer(): void {
		$response = $this->check_out_new_cart( array( 'customer_id' => 999999 ) );
		$negative = $this->check_out_new_cart( array( 'customer_id' => -1 ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'woocommerce_pos_checkout_invalid_customer', $response->get_data()['code'] );
		$this->assertArrayHasKey( 'Cart-Token', $response->get_headers(), 'The cart must survive the refusal.' );
		$this->assertSame( 400, $negative->get_status() );
		$this->assertSame( 'rest_invalid_param', $negative->get_data()['code'] );
		$this->assertSame( array(), $this->get_order_ids() );
		$this->assertSame( $this->operator_id, get_current_user_id() );
	}

	/**
	 * @testdox Should give the order the customer's saved billing address and billing email when the request has none.
	 */
	public function test_billing_falls_back_to_the_customer(): void {
		$customer_id = $this->create_customer_with_billing();

		$response = $this->check_out_new_cart( array( 'customer_id' => $customer_id ) );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$order = wc_get_order( $response->get_data()['order_id'] );
		$this->assertSame( 'Grace', $order->get_billing_first_name() );
		$this->assertSame( 'Hopper', $order->get_billing_last_name() );
		$this->assertSame( '1 Navy Yard', $order->get_billing_address_1() );
		$this->assertSame( 'Arlington', $order->get_billing_city() );
		$this->assertSame( 'VA', $order->get_billing_state() );
		$this->assertSame( '22201', $order->get_billing_postcode() );
		$this->assertSame( 'US', $order->get_billing_country() );
		$this->assertSame( 'billing-grace@example.com', $order->get_billing_email() );
		$this->assertSame( 'billing-grace@example.com', $response->get_data()['billing_address']->email );
	}

	/**
	 * @testdox Should give the order the name and email of the account when the customer has no saved billing details.
	 */
	public function test_billing_falls_back_to_the_account(): void {
		$customer_id = self::factory()->user->create(
			array(
				'role'       => 'customer',
				'user_email' => 'new@example.com',
				'first_name' => 'Nia',
				'last_name'  => 'New',
			)
		);

		$response = $this->check_out_new_cart( array( 'customer_id' => $customer_id ) );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$order = wc_get_order( $response->get_data()['order_id'] );
		$this->assertSame( 'new@example.com', $order->get_billing_email() );
		$this->assertSame( 'Nia', $order->get_billing_first_name() );
		$this->assertSame( 'New', $order->get_billing_last_name() );
	}

	/**
	 * @testdox Should keep the billing details of the request over the customer's saved ones, and leave the customer's account as it was.
	 */
	public function test_request_billing_wins_and_the_account_is_not_changed(): void {
		$customer_id = $this->create_customer_with_billing();
		$meta_before = get_user_meta( $customer_id );

		$response   = $this->check_out_new_cart(
			array(
				'customer_id'     => $customer_id,
				'billing_address' => array(
					'first_name' => 'Ada',
					'city'       => 'London',
					'email'      => 'ada@example.com',
				),
			)
		);
		$email_only = $this->check_out_new_cart(
			array(
				'customer_id'     => $customer_id,
				'billing_address' => array( 'email' => 'receipt@example.com' ),
			)
		);

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$order = wc_get_order( $response->get_data()['order_id'] );
		$this->assertSame( $customer_id, $order->get_customer_id() );
		$this->assertSame( 'Ada', $order->get_billing_first_name() );
		$this->assertSame( 'London', $order->get_billing_city() );
		$this->assertSame( 'ada@example.com', $order->get_billing_email() );
		$this->assertSame( '', $order->get_billing_address_1(), 'A billing address in the request is taken as a whole.' );
		$this->assertSame( '', $order->get_billing_last_name() );
		$email_order = wc_get_order( $email_only->get_data()['order_id'] );
		$this->assertSame( 'receipt@example.com', $email_order->get_billing_email() );
		$this->assertSame( '1 Navy Yard', $email_order->get_billing_address_1(), 'An email alone leaves the address to the saved one.' );
		wp_cache_delete( $customer_id, 'user_meta' );
		$meta_after = get_user_meta( $customer_id );
		// The order data store marks the customer of every order it saves as active.
		unset( $meta_after['wc_last_active'] );
		$this->assertSame( $meta_before, $meta_after, 'Checkout must not write to the customer account.' );
		$this->assertSame( 'grace@example.com', get_userdata( $customer_id )->user_email );
	}

	/**
	 * @testdox Should give the order reused by a retry the customer of the retry: another one, then none.
	 */
	public function test_retry_on_the_same_cart_takes_the_customer_of_the_retry(): void {
		$first_customer  = $this->create_customer_with_billing();
		$second_customer = $this->create_customer_with_billing( 'second@example.com' );
		$token           = $this->pos_add_item( $this->product );
		$callback        = $this->fail_checkout_after_order_is_placed();

		$failed          = $this->pos_checkout( $token, array( 'customer_id' => $first_customer ) );
		$order_id        = $this->get_order_ids()[0];
		$after_first     = wc_get_order( $order_id )->get_customer_id();
		$failed_again    = $this->pos_checkout( $token, array( 'customer_id' => $second_customer ) );
		$after_second    = wc_get_order( $order_id );
		$second_customer = array( $after_second->get_customer_id(), $after_second->get_billing_email(), $second_customer );
		remove_action( 'woocommerce_store_api_checkout_order_processed', $callback );
		$placed = $this->pos_checkout( $token );

		$this->assertSame( 400, $failed->get_status() );
		$this->assertSame( $first_customer, $after_first );
		$this->assertSame( 400, $failed_again->get_status() );
		$this->assertSame( $second_customer[2], $second_customer[0] );
		$this->assertSame( 'billing-second@example.com', $second_customer[1] );
		$this->assertSame( 200, $placed->get_status(), (string) wp_json_encode( $placed->get_data() ) );
		$this->assertSame( $order_id, $placed->get_data()['order_id'], 'The retries must reuse the order.' );
		$order = wc_get_order( $order_id );
		$this->assertSame( 0, $order->get_customer_id() );
		$this->assertSame( '', $order->get_billing_email(), 'Nothing of the earlier customers may stay on a guest order.' );
		$this->assertSame( '', $order->get_billing_first_name() );
		$this->assertSame( '', $order->get_billing_address_1() );
		$this->assertSame( array( $order_id ), $this->get_order_ids() );
	}

	/**
	 * @testdox Should check a coupon limited to one use per customer against the attached customer, and not against a guest.
	 */
	public function test_coupon_usage_limit_per_user_counts_the_attached_customer(): void {
		$customer_id = $this->create_customer_with_billing();
		$coupon      = ( new FixtureData() )->get_coupon(
			array(
				'code'                 => 'once-each',
				'amount'               => 1,
				'usage_limit_per_user' => 1,
			)
		);
		$coupon->increase_usage_count( (string) $customer_id );
		$tokens = array();
		foreach ( array( 'customer', 'guest' ) as $who ) {
			$tokens[ $who ] = $this->pos_add_item( $this->product );
			$this->pos_request( 'POST', '/cart/apply-coupon', $tokens[ $who ], array( 'code' => 'once-each' ) );
		}

		$refused = $this->pos_checkout( $tokens['customer'], array( 'customer_id' => $customer_id ) );
		$placed  = $this->pos_checkout( $tokens['guest'] );

		$this->assertSame( 409, $refused->get_status(), (string) wp_json_encode( $refused->get_data() ) );
		$this->assertSame( 'woocommerce_rest_cart_coupon_errors', $refused->get_data()['code'] );
		$this->assertSame( 200, $placed->get_status(), (string) wp_json_encode( $placed->get_data() ) );
	}

	/**
	 * @testdox Should answer a repeat with the same key and customer with the order, and refuse the key for another customer.
	 */
	public function test_idempotency_key_covers_the_customer(): void {
		$customer_id = $this->create_customer_with_billing();
		$token       = $this->pos_add_item( $this->product );

		$first         = $this->pos_checkout( $token, array( 'customer_id' => $customer_id ), self::KEY );
		$repeat        = $this->pos_checkout( '', array( 'customer_id' => $customer_id ), self::KEY );
		$as_guest      = $this->pos_checkout( '', array(), self::KEY );
		$other_on_cart = $this->pos_checkout( $this->pos_add_item( $this->product ), array( 'customer_id' => $this->create_customer_with_billing( 'other@example.com' ) ), self::KEY );

		$this->assertSame( 200, $first->get_status(), (string) wp_json_encode( $first->get_data() ) );
		$this->assertSame( 200, $repeat->get_status(), (string) wp_json_encode( $repeat->get_data() ) );
		$this->assertSame( 'true', $repeat->get_headers()['Idempotent-Replayed'] );
		$this->assertSame( $first->get_data()['order_id'], $repeat->get_data()['order_id'] );
		$this->assertSame( $customer_id, $repeat->get_data()['customer_id'] );
		$this->assertSame( 409, $as_guest->get_status() );
		$this->assertSame( 'woocommerce_pos_idempotency_key_reused', $as_guest->get_data()['code'] );
		$this->assertSame( 409, $other_on_cart->get_status() );
		$this->assertSame( 'woocommerce_pos_idempotency_key_reused', $other_on_cart->get_data()['code'] );
		$this->assertArrayHasKey( 'Cart-Token', $other_on_cart->get_headers(), 'The refused cart is left alone.' );
		$this->assertCount( 1, $this->get_order_ids() );
	}

	/**
	 * @testdox Should ignore a customer id on the web checkout route.
	 */
	public function test_web_checkout_ignores_the_customer_id(): void {
		$customer_id = $this->create_customer_with_billing();
		wp_set_current_user( 0 );
		wc_load_cart();
		WC()->cart->add_to_cart( $this->product->get_id() );
		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'customer_id'     => $customer_id,
				'billing_address' => array(
					'first_name' => 'Ada',
					'last_name'  => 'Lovelace',
					'address_1'  => '1 Main St',
					'city'       => 'San Francisco',
					'state'      => 'CA',
					'postcode'   => '94110',
					'country'    => 'US',
					'email'      => 'ada@example.com',
					'phone'      => '5555555555',
				),
				'payment_method'  => 'bacs',
			)
		);

		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$order = wc_get_order( $response->get_data()['order_id'] );
		$this->assertSame( 0, $order->get_customer_id() );
		$this->assertSame( 'store-api', $order->get_created_via() );
		$this->assertSame( 'Ada', $order->get_billing_first_name() );
		$this->assertSame( 'Grace', get_user_meta( $customer_id, 'billing_first_name', true ) );
	}

	/**
	 * @testdox Should place the order of the cart as a sequence of edits left it: items added, a quantity changed, an item, a coupon and a fee removed.
	 */
	public function test_order_matches_a_cart_edited_request_by_request(): void {
		$fixtures = new FixtureData();
		$other    = $fixtures->get_simple_product( array( 'regular_price' => 4 ) );
		$fixtures->get_coupon(
			array(
				'code'   => 'one-off',
				'amount' => 1,
			)
		);
		$fee   = array(
			'name'   => 'Gift wrapping',
			'amount' => '250',
		);
		$added = $this->pos_add_items( array( array( 'id' => $this->product->get_id() ), array( 'id' => $other->get_id() ) ) );
		$token = $added->get_headers()['Cart-Token'];
		$keys  = wp_list_pluck( $added->get_data()['items'], 'key' );
		$edits = array(
			array(
				'/cart/update-item',
				array(
					'key'      => $keys[0],
					'quantity' => 3,
				),
				'3400',
			),
			array( '/cart/remove-item', array( 'key' => $keys[1] ), '3000' ),
			array( '/cart/apply-coupon', array( 'code' => 'one-off' ), '2900' ),
			array( '/cart/remove-coupon', array( 'code' => 'one-off' ), '3000' ),
			array( '/cart/add-fee', array( 'id' => 'fee-1' ) + $fee, '3250' ),
			array( '/cart/add-fee', array( 'id' => 'fee-2' ) + $fee, '3500' ),
			array( '/cart/remove-fee', array( 'id' => 'fee-1' ), '3250' ),
		);

		foreach ( $edits as list( $path, $body, $total ) ) {
			$response = $this->pos_request( 'POST', $path, $token, $body );

			$this->assertSame( 200, $response->get_status(), $path . ': ' . wp_json_encode( $response->get_data() ) );
			$this->assertSame( $total, $response->get_data()['totals']->total_price, $path );
			$this->assertSame( $this->get_response_session_id( $added ), $this->get_response_session_id( $response ), 'Every edit must stay on the cart.' );
		}
		$placed = $this->pos_checkout( $token );

		$this->assertSame( 200, $placed->get_status(), (string) wp_json_encode( $placed->get_data() ) );
		$order = wc_get_order( $placed->get_data()['order_id'] );
		$items = array_values( $order->get_items() );
		$fees  = array_values( $order->get_fees() );
		$this->assertCount( 1, $items );
		$this->assertSame( $this->product->get_id(), $items[0]->get_product_id() );
		$this->assertSame( 3, $items[0]->get_quantity() );
		$this->assertSame( array(), $order->get_coupon_codes() );
		$this->assertCount( 1, $fees );
		$this->assertSame( '2.50', wc_format_decimal( $fees[0]->get_total(), 2 ) );
		$this->assertSame( '32.50', $order->get_total() );
		$this->assertSame( OrderStatus::PENDING, $order->get_status() );
		$this->assertSame( (string) $this->operator_id, $order->get_meta( OperatorSwap::ORDER_META_KEY ) );
		$this->assertSame( array( $order->get_id() ), $this->get_order_ids() );
		$this->assertSame( $this->operator_id, get_current_user_id() );
	}
}
