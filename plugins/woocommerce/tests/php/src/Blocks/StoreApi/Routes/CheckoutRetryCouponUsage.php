<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\StoreApi\Routes;

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\StoreApi\Routes\V1\Checkout as CheckoutRoute;
use Automattic\WooCommerce\StoreApi\SchemaController;
use Automattic\WooCommerce\StoreApi\StoreApi;
use Automattic\WooCommerce\Tests\Blocks\Helpers\FixtureData;

/**
 * Tests for coupon usage when a placed order is sent through the Store API checkout again.
 *
 * phpcs:disable WordPress.PHP.DevelopmentFunctions.error_log_print_r
 */
class CheckoutRetryCouponUsage extends \WP_Test_REST_TestCase {
	use StoreApiRestTestCaseTrait;

	/**
	 * Product added to the cart.
	 *
	 * @var \WC_Product
	 */
	private $product;

	/**
	 * Payment gateways before the test.
	 *
	 * @var array
	 */
	private $gateways_before;

	/**
	 * PayPal Standard instance before the test.
	 *
	 * @var \WC_Gateway_Paypal|null
	 */
	private $paypal_before;

	/**
	 * Set up a guest session with PayPal Standard, which leaves a placed order pending and keeps the cart.
	 */
	protected function setUp(): void {
		parent::setUp();

		add_filter( 'woocommerce_set_cookie_enabled', array( $this, 'filter_woocommerce_set_cookie_enabled' ), 10, 4 );
		add_filter( 'pre_http_request', array( $this, 'mock_incentives_request' ), 10, 3 );
		update_option( 'woocommerce_enable_guest_checkout', 'yes' );
		update_option( 'woocommerce_checkout_phone_field', 'optional' );

		$this->gateways_before = WC()->payment_gateways()->payment_gateways;
		$this->paypal_before   = \WC_Gateway_Paypal::get_instance();

		update_option(
			'woocommerce_paypal_settings',
			array(
				'enabled'  => 'yes',
				'email'    => 'merchant@example.com',
				'testmode' => 'yes',
			)
		);
		$paypal = new \WC_Gateway_Paypal();
		\WC_Gateway_Paypal::set_instance( $paypal );
		WC()->payment_gateways()->payment_gateways = array( 'paypal' => $paypal );

		$this->initialize_store_api_server();
		wp_set_current_user( 0 );

		$this->product = ( new FixtureData() )->get_simple_product(
			array(
				'name'          => 'Retry product',
				'regular_price' => 10,
				'virtual'       => true,
			)
		);

		wc_empty_cart();
		WC()->session->set( 'store_api_draft_order', 0 );
	}

	/**
	 * Restore the session, cart and gateways.
	 */
	protected function tearDown(): void {
		try {
			remove_filter( 'woocommerce_set_cookie_enabled', array( $this, 'filter_woocommerce_set_cookie_enabled' ) );
			remove_filter( 'pre_http_request', array( $this, 'mock_incentives_request' ) );
			WC()->cart->empty_cart();
			WC()->session->destroy_session();
			WC()->customer = null;
			WC()->initialize_cart();
			$GLOBALS['wp_rest_server'] = null;
		} finally {
			try {
				parent::tearDown();
			} finally {
				WC()->payment_gateways()->payment_gateways = $this->gateways_before;
				\WC_Gateway_Paypal::set_instance( $this->paypal_before );
			}
		}
	}

	/**
	 * Apply cookies to $_COOKIE instead of sending them.
	 *
	 * @param bool   $enabled Whether setcookie() is enabled.
	 * @param string $name    Cookie name.
	 * @param string $value   Cookie value.
	 * @param int    $expire  Cookie expiry.
	 * @return false
	 */
	public function filter_woocommerce_set_cookie_enabled( $enabled, $name, $value, $expire ) {
		if ( $expire < time() ) {
			unset( $_COOKIE[ $name ] );
		} else {
			$_COOKIE[ $name ] = $value;
		}

		return false;
	}

	/**
	 * Answer the WooPayments incentives request with an empty list.
	 *
	 * @param false|array|\WP_Error $response Response to short-circuit with.
	 * @param array                 $args     Request arguments.
	 * @param string                $url      Request URL.
	 * @return false|array|\WP_Error
	 */
	public function mock_incentives_request( $response, $args, $url ) {
		if ( false === strpos( $url, '/wcpay/incentives' ) ) {
			return $response;
		}

		return array(
			'headers'  => array(),
			'body'     => '[]',
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
		);
	}

	/**
	 * Create a percent coupon with a per-user limit.
	 *
	 * @param string $code  Coupon code.
	 * @param int    $limit Usage limit per user.
	 * @return \WC_Coupon
	 */
	private function create_coupon( string $code, int $limit = 1 ): \WC_Coupon {
		$coupon = new \WC_Coupon();
		$coupon->set_code( $code );
		$coupon->set_discount_type( 'percent' );
		$coupon->set_amount( 10 );
		$coupon->set_usage_limit_per_user( $limit );
		$coupon->save();

		return $coupon;
	}

	/**
	 * Send a Store API request.
	 *
	 * @param string $method HTTP method.
	 * @param string $path   Route path below /wc/store/v1/.
	 * @param array  $body   Body parameters.
	 * @return \WP_REST_Response
	 */
	private function store_api_request( string $method, string $path, array $body = array() ): \WP_REST_Response {
		$request = new \WP_REST_Request( $method, '/wc/store/v1/' . $path );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params( $body );

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Add the product and the coupon to the cart through the Store API.
	 *
	 * @param string $code Coupon code.
	 */
	private function fill_cart( string $code ): void {
		$add_item = $this->store_api_request(
			'POST',
			'cart/add-item',
			array(
				'id'       => $this->product->get_id(),
				'quantity' => 1,
			)
		);
		$this->assertSame( 201, $add_item->get_status(), print_r( $add_item->get_data(), true ) );

		$apply_coupon = $this->store_api_request( 'POST', 'cart/apply-coupon', array( 'code' => $code ) );
		$this->assertSame( 200, $apply_coupon->get_status(), print_r( $apply_coupon->get_data(), true ) );
	}

	/**
	 * Send POST /checkout through a new route instance, as a new HTTP request would.
	 *
	 * @param string $email          Billing email.
	 * @param string $payment_method Payment method.
	 * @return \WP_REST_Response
	 */
	private function checkout( string $email, string $payment_method = 'paypal' ): \WP_REST_Response {
		$this->register_new_checkout_route();

		return $this->store_api_request( 'POST', 'checkout', $this->get_checkout_body( $email, $payment_method ) );
	}

	/**
	 * Register a new Checkout route instance, so it holds no order from an earlier request.
	 */
	private function register_new_checkout_route(): void {
		$schema_controller = StoreApi::container()->get( SchemaController::class );
		$route             = new CheckoutRoute( $schema_controller, $schema_controller->get( 'checkout' ) );
		register_rest_route( $route->get_namespace(), $route->get_path(), $route->get_args(), true );
	}

	/**
	 * Build the POST /checkout body.
	 *
	 * @param string $email          Billing email.
	 * @param string $payment_method Payment method.
	 * @return array
	 */
	private function get_checkout_body( string $email, string $payment_method = 'paypal' ): array {
		$address = array(
			'first_name' => 'Sam',
			'last_name'  => 'Shopper',
			'company'    => '',
			'address_1'  => '1 Main St',
			'address_2'  => '',
			'city'       => 'San Francisco',
			'state'      => 'CA',
			'postcode'   => '94110',
			'country'    => 'US',
			'phone'      => '',
		);

		return array(
			'billing_address'  => array_merge( $address, array( 'email' => $email ) ),
			'shipping_address' => $address,
			'payment_method'   => $payment_method,
		);
	}

	/**
	 * Read the coupon's usage count and used-by list from the database.
	 *
	 * @param int $coupon_id Coupon ID.
	 * @return array
	 */
	private function get_usage( int $coupon_id ): array {
		wp_cache_delete( $coupon_id, 'post_meta' );
		$coupon = new \WC_Coupon( $coupon_id );

		return array(
			'count'   => $coupon->get_usage_count(),
			'used_by' => array_values( array_map( 'strval', $coupon->get_used_by() ) ),
		);
	}

	/**
	 * Record one earlier use of the coupon by an email, as another placed order would.
	 *
	 * @param \WC_Coupon $coupon Coupon.
	 * @param string     $email  Billing email.
	 */
	private function record_earlier_use( \WC_Coupon $coupon, string $email ): void {
		$coupon->increase_usage_count( $email );
	}

	/**
	 * @testdox Sending the same checkout again gives back the use when the coupon is removed, so the email can use it later.
	 */
	public function test_same_checkout_twice_releases_the_use(): void {
		$coupon = $this->create_coupon( 'retry-same' );
		$this->fill_cart( 'retry-same' );

		$first = $this->checkout( 'shopper@example.com' );
		$this->assertSame( 200, $first->get_status(), print_r( $first->get_data(), true ) );
		$order_id = (int) $first->get_data()['order_id'];

		$retry = $this->checkout( 'shopper@example.com' );

		$this->assertSame( 409, $retry->get_status(), print_r( $retry->get_data(), true ) );
		$this->assertSame( array(), wc_get_order( $order_id )->get_coupon_codes() );
		$this->assertSame(
			array(
				'count'   => 0,
				'used_by' => array(),
			),
			$this->get_usage( $coupon->get_id() ),
			'The use must go back when the coupon leaves the order.'
		);

		wc_get_order( $order_id )->update_status( OrderStatus::CANCELLED );

		$this->assertSame( 0, $this->get_usage( $coupon->get_id() )['count'], 'Cancelling must not give back a use twice.' );
	}

	/**
	 * @testdox A logged-in customer's retry gives back the use counted under their user ID when the coupon is removed.
	 */
	public function test_logged_in_retry_releases_the_use_counted_under_the_user_id(): void {
		$customer_id = $this->factory->user->create(
			array(
				'role'       => 'customer',
				'user_email' => 'customer@example.com',
			)
		);
		wp_set_current_user( $customer_id );
		$coupon = $this->create_coupon( 'retry-customer', 2 );
		$this->record_earlier_use( $coupon, 'customer@example.com' );
		$this->fill_cart( 'retry-customer' );

		$first = $this->checkout( 'customer@example.com' );
		$this->assertSame( 200, $first->get_status(), print_r( $first->get_data(), true ) );
		$order_id = (int) $first->get_data()['order_id'];
		$this->assertSame(
			array(
				'count'   => 2,
				'used_by' => array( 'customer@example.com', (string) $customer_id ),
			),
			$this->get_usage( $coupon->get_id() ),
			'The order should count its use under the user ID.'
		);

		$retry = $this->checkout( 'customer@example.com' );

		$this->assertSame( 409, $retry->get_status(), print_r( $retry->get_data(), true ) );
		$this->assertSame( 'woocommerce_rest_cart_coupon_errors', $retry->get_data()['code'] );
		$this->assertSame( array(), wc_get_order( $order_id )->get_coupon_codes() );
		$this->assertSame(
			array(
				'count'   => 1,
				'used_by' => array( 'customer@example.com' ),
			),
			$this->get_usage( $coupon->get_id() ),
			'The use counted under the user ID must go back when the coupon leaves the order.'
		);

		wc_get_order( $order_id )->update_status( OrderStatus::CANCELLED );

		$this->assertSame( 1, $this->get_usage( $coupon->get_id() )['count'], 'Cancelling must not give back a use twice.' );
	}

	/**
	 * @testdox Two checkouts in one batch request give back the use when the second one removes the coupon.
	 */
	public function test_two_checkouts_in_one_batch_release_the_use(): void {
		$coupon = $this->create_coupon( 'retry-batch' );
		$this->fill_cart( 'retry-batch' );
		$this->register_new_checkout_route();
		$checkout_request = array(
			'method'  => 'POST',
			'path'    => '/wc/store/v1/checkout',
			'body'    => $this->get_checkout_body( 'shopper@example.com' ),
			'headers' => array( 'Nonce' => wp_create_nonce( 'wc_store_api' ) ),
		);

		$batch = $this->store_api_request( 'POST', 'batch', array( 'requests' => array( $checkout_request, $checkout_request ) ) );

		$responses = $batch->get_data()['responses'];
		$this->assertSame( 200, $responses[0]['status'], print_r( $responses[0], true ) );
		$this->assertSame( 409, $responses[1]['status'], print_r( $responses[1], true ) );
		$this->assertSame(
			array(
				'count'   => 0,
				'used_by' => array(),
			),
			$this->get_usage( $coupon->get_id() ),
			'The use must go back when the coupon leaves the order.'
		);
	}

	/**
	 * @testdox Removing one refused coupon keeps the use of another coupon on the order until the order is cancelled.
	 */
	public function test_refused_coupon_release_keeps_other_coupon_use(): void {
		$limited   = $this->create_coupon( 'retry-limited' );
		$unlimited = $this->create_coupon( 'retry-unlimited', 0 );
		$this->fill_cart( 'retry-limited' );
		$apply = $this->store_api_request( 'POST', 'cart/apply-coupon', array( 'code' => 'retry-unlimited' ) );
		$this->assertSame( 200, $apply->get_status(), print_r( $apply->get_data(), true ) );

		$first = $this->checkout( 'shopper@example.com' );
		$this->assertSame( 200, $first->get_status(), print_r( $first->get_data(), true ) );
		$order_id = (int) $first->get_data()['order_id'];

		$retry = $this->checkout( 'shopper@example.com' );

		$this->assertSame( 409, $retry->get_status(), print_r( $retry->get_data(), true ) );
		$order = wc_get_order( $order_id );
		$this->assertSame( array( 'retry-unlimited' ), $order->get_coupon_codes() );
		$this->assertTrue( $order->get_recorded_coupon_usage_counts(), 'The order still carries a counted coupon.' );
		$this->assertSame( 0, $this->get_usage( $limited->get_id() )['count'] );
		$this->assertSame( 1, $this->get_usage( $unlimited->get_id() )['count'] );

		$order->update_status( OrderStatus::CANCELLED );

		$this->assertSame( 0, $this->get_usage( $limited->get_id() )['count'] );
		$this->assertSame( 0, $this->get_usage( $unlimited->get_id() )['count'] );
	}

	/**
	 * @testdox A refused coupon that joined the order after its usage was counted gives back nothing.
	 */
	public function test_refused_coupon_added_after_counting_gives_back_nothing(): void {
		$placed = $this->create_coupon( 'retry-placed', 0 );
		$added  = new \WC_Coupon();
		$added->set_code( 'retry-added' );
		$added->set_discount_type( 'percent' );
		$added->set_amount( 0 );
		$added->set_free_shipping( true );
		$added->set_usage_limit_per_user( 1 );
		$added->save();
		$this->record_earlier_use( $added, 'shopper@example.com' );
		$this->fill_cart( 'retry-placed' );

		$first = $this->checkout( 'shopper@example.com' );
		$this->assertSame( 200, $first->get_status(), print_r( $first->get_data(), true ) );
		$order_id = (int) $first->get_data()['order_id'];

		$apply = $this->store_api_request( 'POST', 'cart/apply-coupon', array( 'code' => 'retry-added' ) );
		$this->assertSame( 200, $apply->get_status(), print_r( $apply->get_data(), true ) );
		$order       = wc_get_order( $order_id );
		$coupon_item = new \WC_Order_Item_Coupon();
		$coupon_item->set_props(
			array(
				'code'     => 'retry-added',
				'discount' => 0,
			)
		);
		$order->add_item( $coupon_item );
		$order->save();
		$this->assertContains( 'retry-added', wc_get_order( $order_id )->get_coupon_codes() );

		$retry = $this->checkout( 'shopper@example.com' );

		$this->assertSame( 409, $retry->get_status(), print_r( $retry->get_data(), true ) );
		$this->assertSame( array( 'retry-placed' ), wc_get_order( $order_id )->get_coupon_codes(), 'The retry should reuse the placed order.' );
		$this->assertSame(
			array(
				'count'   => 1,
				'used_by' => array( 'shopper@example.com' ),
			),
			$this->get_usage( $added->get_id() ),
			'The earlier use of the added coupon must stay counted.'
		);
		$this->assertSame(
			array(
				'count'   => 1,
				'used_by' => array( 'shopper@example.com' ),
			),
			$this->get_usage( $placed->get_id() ),
			'The coupon the order was placed with keeps its counted use.'
		);
	}

	/**
	 * @testdox A new order by an email whose use is held by another pending order is still refused.
	 */
	public function test_new_order_is_refused_while_another_order_holds_the_use(): void {
		$coupon = $this->create_coupon( 'retry-other-order' );
		$this->fill_cart( 'retry-other-order' );

		$first = $this->checkout( 'shopper@example.com' );
		$this->assertSame( 200, $first->get_status(), print_r( $first->get_data(), true ) );

		wc_empty_cart();
		WC()->session->set( 'store_api_draft_order', 0 );
		$this->fill_cart( 'retry-other-order' );

		$second_order = $this->checkout( 'shopper@example.com' );

		$this->assertSame( 409, $second_order->get_status(), print_r( $second_order->get_data(), true ) );
		$this->assertSame( 1, $this->get_usage( $coupon->get_id() )['count'] );
	}

	/**
	 * @testdox When the retry is refused the coupon, the order gives back the use it recorded.
	 */
	public function test_refused_retry_releases_the_order_use(): void {
		$coupon = $this->create_coupon( 'retry-refused' );
		$this->record_earlier_use( $coupon, 'other@example.com' );
		$this->fill_cart( 'retry-refused' );

		$first = $this->checkout( 'shopper@example.com' );
		$this->assertSame( 200, $first->get_status(), print_r( $first->get_data(), true ) );
		$order_id = (int) $first->get_data()['order_id'];

		$retry = $this->checkout( 'other@example.com' );

		$this->assertSame( 409, $retry->get_status(), print_r( $retry->get_data(), true ) );
		$this->assertSame( 'woocommerce_rest_cart_coupon_errors', $retry->get_data()['code'] );
		$this->assertSame( array(), wc_get_order( $order_id )->get_coupon_codes() );
		$this->assertSame(
			array(
				'count'   => 1,
				'used_by' => array( 'other@example.com' ),
			),
			$this->get_usage( $coupon->get_id() ),
			'Only the earlier use by other@example.com should remain.'
		);

		wc_get_order( $order_id )->update_status( OrderStatus::CANCELLED );

		$this->assertSame( 1, $this->get_usage( $coupon->get_id() )['count'], 'Cancelling must not give back a use twice.' );
	}
}
