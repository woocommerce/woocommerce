<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\POS\StoreApi\Routes;

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Internal\POS\StoreApi\IdempotencyKey;
use Automattic\WooCommerce\Internal\POS\StoreApi\OperatorSwap;
use Automattic\WooCommerce\Internal\POS\StoreApi\Routes\Batch;
use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\Tests\Blocks\Helpers\FixtureData;
use Automattic\WooCommerce\Tests\Internal\POS\StoreApi\PosStoreApiTestCase;

/**
 * Tests for the POS Batch route.
 */
class BatchTest extends PosStoreApiTestCase {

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
	 * Log in, create a product and a coupon of 1.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->product = ( new FixtureData() )->get_simple_product( array( 'regular_price' => 10 ) );
		( new FixtureData() )->get_coupon(
			array(
				'code'   => 'one-off',
				'amount' => 1,
			)
		);
		$this->operator_id = $this->log_in_as_operator();
	}

	/**
	 * Send a batch request.
	 *
	 * @param array<int, array<string, mixed>> $requests The steps.
	 * @param string                           $token    Cart token of the batch, or an empty string for none.
	 * @param string                           $key      Idempotency key of the batch, or an empty string for none.
	 * @return \WP_REST_Response
	 */
	private function pos_batch( array $requests, string $token = '', string $key = '' ): \WP_REST_Response {
		return $this->pos_request( 'POST', '/batch', $token, array( 'requests' => $requests ), '' === $key ? array() : array( 'Idempotency-Key' => $key ) );
	}

	/**
	 * The steps of a sale, with an idempotency key in the headers of the checkout step.
	 *
	 * @param string $key Key of the checkout step.
	 * @return array<int, array<string, mixed>>
	 */
	private function sale_steps_with_checkout_key( string $key ): array {
		$steps                                  = $this->sale_steps();
		$steps[3]['headers']['Idempotency-Key'] = $key;

		return $steps;
	}

	/**
	 * A step of a batch.
	 *
	 * @param string               $path Path under the POS namespace.
	 * @param array<string, mixed> $body Body of the step.
	 * @return array<string, mixed>
	 */
	private function step( string $path, array $body = array() ): array {
		return array(
			'method' => 'POST',
			'path'   => '/wc/internal/pos/v1' . $path,
			'body'   => $body,
		);
	}

	/**
	 * The steps of a sale: one product at 10, a fee of 2.50, a coupon of 1, checkout.
	 *
	 * @param array<string, array<string, mixed>> $bodies Bodies to use in place of the valid ones, keyed by path.
	 * @return array<int, array<string, mixed>>
	 */
	private function sale_steps( array $bodies = array() ): array {
		$steps = array(
			'/cart/add-items'    => array( 'items' => array( array( 'id' => $this->product->get_id() ) ) ),
			'/cart/add-fee'      => array(
				'id'     => 'fee-1',
				'name'   => 'Gift wrapping',
				'amount' => '250',
			),
			'/cart/apply-coupon' => array( 'code' => 'one-off' ),
			'/checkout'          => array(),
		);

		return array_map(
			fn( $path ) => $this->step( $path, $bodies[ $path ] ?? $steps[ $path ] ),
			array_keys( $steps )
		);
	}

	/**
	 * The HTTP statuses of the steps a batch ran.
	 *
	 * @param \WP_REST_Response $response Batch response.
	 * @return int[]
	 */
	private function get_step_statuses( \WP_REST_Response $response ): array {
		return array_column( $response->get_data()['responses'] ?? array(), 'status' );
	}

	/**
	 * The number of orders in the store.
	 */
	private function count_orders(): int {
		return count(
			wc_get_orders(
				array(
					'limit'  => 20,
					'return' => 'ids',
					'status' => array_merge( array_keys( wc_get_order_statuses() ), array( 'wc-checkout-draft' ) ),
				)
			)
		);
	}

	/**
	 * The number of stored cart sessions.
	 */
	private function count_sessions(): int {
		global $wpdb;

		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}woocommerce_sessions" );
	}

	/**
	 * @testdox Should run a whole sale as one request and leave a pending POS order for a guest.
	 */
	public function test_batch_runs_a_sale(): void {
		$response = $this->pos_batch( $this->sale_steps() );

		$this->assertSame( 207, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( 201, 200, 200, 200 ), $this->get_step_statuses( $response ), (string) wp_json_encode( $response->get_data() ) );
		$steps = $response->get_data()['responses'];
		$this->assertSame( '1000', $steps[0]['body']['totals']->total_price );
		$this->assertSame( '1250', $steps[1]['body']['totals']->total_price );
		$this->assertSame( '1150', $steps[2]['body']['totals']->total_price, 'Each step must return the totals of the cart as it left it.' );
		$order = wc_get_order( $steps[3]['body']['order_id'] );
		$this->assertSame( OrderStatus::PENDING, $order->get_status() );
		$this->assertSame( 'pos-rest-api', $order->get_created_via() );
		$this->assertSame( 0, $order->get_customer_id() );
		$this->assertSame( (string) $this->operator_id, $order->get_meta( OperatorSwap::ORDER_META_KEY ) );
		$this->assertSame( '11.50', $order->get_total() );
		$this->assertCount( 1, $order->get_fees() );
		$this->assertSame( array( 'one-off' ), $order->get_coupon_codes() );
		$this->assertArrayNotHasKey( 'Cart-Token', $response->get_headers(), 'A finished sale leaves no cart.' );
		$this->assertSame( 0, $this->count_sessions() );
		$this->assertSame( $this->operator_id, get_current_user_id() );
	}

	/**
	 * @testdox Should attach the customer named in the checkout step of a batch, and cover the customer with the batch's idempotency key.
	 */
	public function test_batch_checkout_step_attaches_a_customer(): void {
		$customer_id = self::factory()->user->create(
			array(
				'role'       => 'customer',
				'user_email' => 'grace@example.com',
			)
		);

		$response = $this->pos_batch( $this->sale_steps( array( '/checkout' => array( 'customer_id' => $customer_id ) ) ), '', self::KEY );
		$repeat   = $this->pos_batch( $this->sale_steps( array( '/checkout' => array( 'customer_id' => $customer_id ) ) ), '', self::KEY );
		$as_guest = $this->pos_batch( $this->sale_steps(), '', self::KEY );
		$unknown  = $this->pos_batch( $this->sale_steps( array( '/checkout' => array( 'customer_id' => 999999 ) ) ) );

		$this->assertSame( array( 201, 200, 200, 200 ), $this->get_step_statuses( $response ), (string) wp_json_encode( $response->get_data() ) );
		$order = wc_get_order( $response->get_data()['responses'][3]['body']['order_id'] );
		$this->assertSame( $customer_id, $order->get_customer_id() );
		$this->assertSame( 'grace@example.com', $order->get_billing_email() );
		$this->assertSame( (string) $this->operator_id, $order->get_meta( OperatorSwap::ORDER_META_KEY ) );
		$this->assertSame( array( 200 ), $this->get_step_statuses( $repeat ), (string) wp_json_encode( $repeat->get_data() ) );
		$this->assertSame( $order->get_id(), $repeat->get_data()['responses'][0]['body']['order_id'] );
		$this->assertSame( 409, $as_guest->get_status() );
		$this->assertSame( 'woocommerce_pos_idempotency_key_reused', $as_guest->get_data()['code'] );
		$this->assertSame( array( 201, 200, 200, 400 ), $this->get_step_statuses( $unknown ) );
		$this->assertSame( 'woocommerce_pos_checkout_invalid_customer', $unknown->get_data()['responses'][3]['body']['code'] );
		$this->assertSame( 1, $this->count_orders() );
		$this->assertSame( $this->operator_id, get_current_user_id() );
	}

	/**
	 * @testdox Should refuse the batch of a user who cannot manage WooCommerce, and run none of it.
	 */
	public function test_batch_requires_manage_woocommerce(): void {
		$this->log_in_as_operator( 'customer' );

		$response = $this->pos_batch( $this->sale_steps() );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'woocommerce_pos_cannot_access', $response->get_data()['code'] );
		$this->assertSame( 0, $this->count_orders() );
		$this->assertSame( 0, $this->count_sessions() );
	}

	/**
	 * @testdox Should check each step's permission as the operator, and run each step's handler as a guest and as a Store API request.
	 */
	public function test_steps_run_as_guest_after_their_own_permission_check(): void {
		$_SERVER['REQUEST_URI'] = '/wp-json/wc/internal/pos/v1/batch';
		$permission_users       = array();
		$handler_users          = array();
		$store_api              = array();
		add_filter(
			'rest_request_before_callbacks',
			static function ( $response, $handler, $request ) use ( &$permission_users ) {
				$permission_users[ $request->get_route() ] = get_current_user_id();

				return $response;
			},
			10,
			3
		);
		$record = static function () use ( &$handler_users, &$store_api ) {
			$handler_users[ current_action() ] = get_current_user_id();
			$store_api[ current_action() ]     = WC()->is_store_api_request();
		};
		foreach ( array( 'woocommerce_add_to_cart', 'woocommerce_cart_calculate_fees', 'woocommerce_applied_coupon', 'woocommerce_store_api_checkout_order_processed' ) as $hook ) {
			add_action( $hook, $record );
		}

		$response = $this->pos_batch( $this->sale_steps() );

		$this->assertSame( array( 201, 200, 200, 200 ), $this->get_step_statuses( $response ) );
		$this->assertSame(
			array(
				'/wc/internal/pos/v1/batch'             => $this->operator_id,
				'/wc/internal/pos/v1/cart/add-items'    => $this->operator_id,
				'/wc/internal/pos/v1/cart/add-fee'      => $this->operator_id,
				'/wc/internal/pos/v1/cart/apply-coupon' => $this->operator_id,
				'/wc/internal/pos/v1/checkout'          => $this->operator_id,
			),
			$permission_users
		);
		$this->assertSame( array( 0, 0, 0, 0 ), array_values( $handler_users ) );
		$this->assertSame( array( true, true, true, true ), array_values( $store_api ) );
	}

	/**
	 * @testdox Should stop at the step that fails, return the responses up to it, create no order and restore the operator: $_dataName.
	 * @dataProvider provide_failing_steps
	 *
	 * @param string               $path     Path of the step that fails.
	 * @param array<string, mixed> $body     Its body.
	 * @param int[]                $statuses Statuses of the steps that ran.
	 * @param string               $code     Error code of the failed step.
	 */
	public function test_batch_stops_at_the_first_failure( string $path, array $body, array $statuses, string $code ): void {
		$response = $this->pos_batch( $this->sale_steps( array( $path => $body ) ) );

		$this->assertSame( 207, $response->get_status() );
		$this->assertSame( $statuses, $this->get_step_statuses( $response ) );
		$responses = $response->get_data()['responses'];
		$this->assertSame( $code, end( $responses )['body']['code'] );
		$this->assertSame( 0, $this->count_orders() );
		$this->assertSame( $this->operator_id, get_current_user_id() );
		$this->assertSame( 0, OperatorSwap::get_operator_id() );
	}

	/**
	 * Steps of a sale that fail.
	 *
	 * @return array<string, array{string, array<string, mixed>, int[], string}>
	 */
	public function provide_failing_steps(): array {
		return array(
			'add-items with a product that does not exist' => array( '/cart/add-items', array( 'items' => array( array( 'id' => 999999 ) ) ), array( 400 ), 'woocommerce_pos_cart_add_items_failed' ),
			'add-items that fails argument validation'     => array( '/cart/add-items', array(), array( 400 ), 'rest_missing_callback_param' ),
			'apply-coupon with an unknown coupon'          => array( '/cart/apply-coupon', array( 'code' => 'nope' ), array( 201, 200, 400 ), 'woocommerce_rest_cart_coupon_error' ),
		);
	}

	/**
	 * @testdox Should refuse a batch with a step that is not a POS route, before running any step: $path.
	 * @testWith ["/wc/v3/orders"]
	 *           ["/wc/store/v1/cart/add-item"]
	 *           ["/wc/internal/pos/v1/batch"]
	 *           ["/wc/internal/pos/v1/BATCH/"]
	 *           ["/wp/v2/users?x=/wc/internal/pos/v1/cart"]
	 *           [""]
	 *
	 * @param string $path Path of the refused step.
	 */
	public function test_batch_refuses_other_paths( string $path ): void {
		$steps   = $this->sale_steps();
		$steps[] = array(
			'method' => 'POST',
			'path'   => $path,
		);

		$response = $this->pos_batch( $steps );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'woocommerce_pos_batch_invalid_path', $response->get_data()['code'] );
		$this->assertSame( 0, $this->count_orders() );
		$this->assertSame( 0, $this->count_sessions() );
	}

	/**
	 * @testdox Should refuse a batch with more steps than the maximum.
	 */
	public function test_batch_limits_its_steps(): void {
		$response = $this->pos_batch( array_fill( 0, Batch::MAX_STEPS + 1, $this->step( '/cart/add-items', array( 'items' => array( array( 'id' => $this->product->get_id() ) ) ) ) ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );
		$this->assertSame( 0, $this->count_sessions() );
	}

	/**
	 * @testdox Should build one cart for a batch without a token, return its token, and continue that cart in a batch that sends it.
	 */
	public function test_batch_shares_one_cart_and_returns_its_token(): void {
		$steps = $this->sale_steps();

		$first  = $this->pos_batch( array( $steps[0], $steps[1] ) );
		$token  = (string) ( $first->get_headers()['Cart-Token'] ?? '' );
		$second = $this->pos_batch( array( $steps[2], $steps[3] ), $token );

		$this->assertSame( array( 201, 200 ), $this->get_step_statuses( $first ) );
		$this->assertNotSame( '', $token );
		$this->assertSame( $first->get_data()['responses'][1]['headers']['Cart-Token'], $token );
		$this->assertSame( array( 200, 200 ), $this->get_step_statuses( $second ), (string) wp_json_encode( $second->get_data() ) );
		$this->assertSame( '11.50', wc_get_order( $second->get_data()['responses'][1]['body']['order_id'] )->get_total() );
		$this->assertSame( 1, $this->count_orders() );
	}

	/**
	 * @testdox Should let a step name its own cart token, for that step only.
	 */
	public function test_step_can_carry_its_own_token(): void {
		$other_token = $this->pos_add_item( $this->product, 5 );
		$own_step    = $this->step( '/cart/add-items', array( 'items' => array( array( 'id' => $this->product->get_id() ) ) ) );
		$other_step  = array_merge( $own_step, array( 'headers' => array( 'Cart-Token' => $other_token ) ) );

		$response = $this->pos_batch( array( $own_step, $other_step, $own_step ) );

		$this->assertSame( array( 201, 201, 201 ), $this->get_step_statuses( $response ) );
		$quantities = array_map( fn( $step ) => $step['body']['items'][0]['quantity'], $response->get_data()['responses'] );
		$this->assertSame( array( 1, 6, 2 ), $quantities );
		$this->assertArrayNotHasKey( 'HTTP_CART_TOKEN', $_SERVER );
	}

	/**
	 * @testdox Should calculate the cart totals a known number of times for a whole sale.
	 */
	public function test_batch_recalculation_count(): void {
		$calculations = 0;
		add_action(
			'woocommerce_after_calculate_totals',
			static function () use ( &$calculations ) {
				++$calculations;
			}
		);

		$response = $this->pos_batch( $this->sale_steps() );

		$this->assertSame( array( 201, 200, 200, 200 ), $this->get_step_statuses( $response ) );
		$this->assertSame( 5, $calculations, 'One for each cart step and two for checkout. A higher number means a step started calculating twice.' );
	}

	/**
	 * @testdox Should build the same cart again, with no item doubled and the coupon applied again, when a failed batch is retried on its token with replace.
	 */
	public function test_failed_batch_retried_with_replace(): void {
		$callback = static function () {
			throw new RouteException( 'test_extension_failure', 'An extension refused the order.', 400 );
		};
		add_action( 'woocommerce_store_api_checkout_order_processed', $callback );
		$failed = $this->pos_batch( $this->sale_steps() );
		remove_action( 'woocommerce_store_api_checkout_order_processed', $callback );
		$token      = (string) $failed->get_headers()['Cart-Token'];
		$cart_after = $failed->get_data()['responses'][2]['body'];
		$add_items  = array(
			'replace' => true,
			'items'   => array( array( 'id' => $this->product->get_id() ) ),
		);

		$without_replace = $this->pos_batch( array_slice( $this->sale_steps(), 0, 3 ), $token );
		$retried         = $this->pos_batch( $this->sale_steps( array( '/cart/add-items' => $add_items ) ), $token );

		$this->assertSame( array( 201, 200, 200, 400 ), $this->get_step_statuses( $failed ) );
		$this->assertSame( array( 201, 200, 400 ), $this->get_step_statuses( $without_replace ), 'Without replace the retry stops at the coupon the cart already holds.' );
		$this->assertSame( array( 201, 200, 200, 200 ), $this->get_step_statuses( $retried ), (string) wp_json_encode( $retried->get_data() ) );
		$retried_cart = $retried->get_data()['responses'][2]['body'];
		$this->assertSame( 1, $retried_cart['items'][0]['quantity'] );
		$this->assertSame( array( 'one-off' ), wp_list_pluck( $retried_cart['coupons'], 'code' ) );
		$this->assertCount( 1, $retried_cart['fees'] );
		$this->assertSame( $cart_after['totals']->total_price, $retried_cart['totals']->total_price );
		$this->assertSame( '1150', $retried_cart['totals']->total_price );
		$order = wc_get_order( $retried->get_data()['responses'][3]['body']['order_id'] );
		$this->assertSame( '11.50', $order->get_total() );
		$this->assertSame( OrderStatus::PENDING, $order->get_status() );
	}

	/**
	 * @testdox Should run no step and return the order as the only response when a batch is sent again with its idempotency key $_dataName.
	 * @dataProvider provide_key_places
	 *
	 * @param bool $on_batch Whether the batch request carries the key.
	 * @param bool $on_step  Whether the checkout step carries the key.
	 */
	public function test_batch_sent_again_with_its_key_returns_the_order( bool $on_batch, bool $on_step ): void {
		$steps = $on_step ? $this->sale_steps_with_checkout_key( self::KEY ) : $this->sale_steps();

		$first    = $this->pos_batch( $steps, '', $on_batch ? self::KEY : '' );
		$sessions = $this->count_sessions();
		$second   = $this->pos_batch( $steps, '', $on_batch ? self::KEY : '' );

		$this->assertSame( array( 201, 200, 200, 200 ), $this->get_step_statuses( $first ), (string) wp_json_encode( $first->get_data() ) );
		$this->assertArrayNotHasKey( 'Idempotent-Replayed', $first->get_headers() );
		$order_id = $first->get_data()['responses'][3]['body']['order_id'];
		$this->assertSame( self::KEY, wc_get_order( $order_id )->get_meta( IdempotencyKey::ORDER_META_KEY ) );
		$this->assertSame( 207, $second->get_status() );
		$this->assertSame( array( 200 ), $this->get_step_statuses( $second ), (string) wp_json_encode( $second->get_data() ) );
		$this->assertSame( $order_id, $second->get_data()['responses'][0]['body']['order_id'] );
		$this->assertSame( OrderStatus::PENDING, $second->get_data()['responses'][0]['body']['status'] );
		$this->assertSame( 'true', $second->get_data()['responses'][0]['headers']['Idempotent-Replayed'] );
		$this->assertSame( 'true', $second->get_headers()['Idempotent-Replayed'] );
		$this->assertArrayNotHasKey( 'Cart-Token', $second->get_headers() );
		$this->assertSame( 1, $this->count_orders() );
		$this->assertSame( $sessions, $this->count_sessions(), 'The repeat starts no cart.' );
		$this->assertSame( $this->operator_id, get_current_user_id() );
	}

	/**
	 * Where a batch can carry its idempotency key.
	 *
	 * @return array<string, array{bool, bool}>
	 */
	public function provide_key_places(): array {
		return array(
			'in its own header'             => array( true, false ),
			'in the header of its checkout' => array( false, true ),
			'in both'                       => array( true, true ),
		);
	}

	/**
	 * @testdox Should return the order when a batch that used up a coupon with one use is sent again with its key, on its token or without one.
	 * @testWith [false]
	 *           [true]
	 *
	 * @param bool $with_token Whether the batches run on a cart token.
	 */
	public function test_batch_with_a_single_use_coupon_sent_again_returns_the_order( bool $with_token ): void {
		( new FixtureData() )->get_coupon(
			array(
				'code'        => 'once',
				'amount'      => 1,
				'usage_limit' => 1,
			)
		);
		$steps = $this->sale_steps( array( '/cart/apply-coupon' => array( 'code' => 'once' ) ) );
		$token = $with_token ? (string) $this->pos_request( 'GET', '/cart' )->get_headers()['Cart-Token'] : '';

		$first       = $this->pos_batch( $steps, $token, self::KEY );
		$without_key = $this->pos_batch( $steps );
		$second      = $this->pos_batch( $steps, $token, self::KEY );

		$this->assertSame( array( 201, 200, 200, 200 ), $this->get_step_statuses( $first ), (string) wp_json_encode( $first->get_data() ) );
		$this->assertSame( array( 201, 200, 400 ), $this->get_step_statuses( $without_key ), 'Without the key the repeat stops at the coupon the first order holds.' );
		$this->assertSame( array( 200 ), $this->get_step_statuses( $second ), (string) wp_json_encode( $second->get_data() ) );
		$this->assertSame( $first->get_data()['responses'][3]['body']['order_id'], $second->get_data()['responses'][0]['body']['order_id'] );
		$this->assertSame( 1, $this->count_orders() );
	}

	/**
	 * @testdox Should refuse a batch whose steps differ from the ones its key placed an order with, and run none of them.
	 */
	public function test_different_batch_with_a_used_key_is_refused(): void {
		$this->pos_batch( $this->sale_steps(), '', self::KEY );
		$sessions = $this->count_sessions();
		$items    = array(
			'items' => array(
				array(
					'id'       => $this->product->get_id(),
					'quantity' => 2,
				),
			),
		);

		$response = $this->pos_batch( $this->sale_steps( array( '/cart/add-items' => $items ) ), '', self::KEY );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'woocommerce_pos_idempotency_key_reused', $response->get_data()['code'] );
		$this->assertSame( 1, $this->count_orders() );
		$this->assertSame( $sessions, $this->count_sessions() );
	}

	/**
	 * @testdox Should treat a batch as the same when only the order of the properties of its steps differs.
	 */
	public function test_batch_fingerprint_ignores_property_order(): void {
		$steps    = $this->sale_steps();
		$reversed = array_map( 'array_reverse', $steps );

		$this->assertNotSame( wp_json_encode( $steps ), wp_json_encode( $reversed ) );
		$this->assertSame( IdempotencyKey::get_batch_fingerprint( $steps ), IdempotencyKey::get_batch_fingerprint( $reversed ) );
		$this->assertNotSame( IdempotencyKey::get_batch_fingerprint( $steps ), IdempotencyKey::get_batch_fingerprint( array_reverse( $steps ) ), 'The order of the steps counts.' );
	}

	/**
	 * @testdox Should refuse the batch and run no step when its idempotency key is unusable: $_dataName.
	 * @dataProvider provide_unusable_keys
	 *
	 * @param string      $batch_key Key in the header of the batch, or an empty string for none.
	 * @param string|null $step_key  Key in the header of the checkout step, or null for none.
	 * @param bool        $checkout  Whether the batch has its checkout step.
	 * @param string      $code      Expected error code.
	 */
	public function test_batch_refuses_unusable_keys( string $batch_key, ?string $step_key, bool $checkout, string $code ): void {
		$steps = null === $step_key ? $this->sale_steps() : $this->sale_steps_with_checkout_key( $step_key );

		$response = $this->pos_batch( $checkout ? $steps : array_slice( $steps, 0, 3 ), '', $batch_key );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( $code, $response->get_data()['code'] );
		$this->assertSame( 0, $this->count_orders() );
		$this->assertSame( 0, $this->count_sessions() );
	}

	/**
	 * Keys a batch cannot use.
	 *
	 * @return array<string, array{string, string|null, bool, string}>
	 */
	public function provide_unusable_keys(): array {
		return array(
			'different keys on the batch and its checkout' => array( self::KEY, 'another-key-0123456789', true, 'woocommerce_pos_idempotency_key_conflict' ),
			'a batch key that is too short'                => array( 'short', null, true, 'woocommerce_pos_idempotency_key_invalid' ),
			'a checkout key that is too short'             => array( '', 'short', true, 'woocommerce_pos_idempotency_key_invalid' ),
			'a batch key without a checkout step'          => array( self::KEY, null, false, 'woocommerce_pos_idempotency_key_needs_one_checkout' ),
		);
	}

	/**
	 * @testdox Should place a second order when the batch of a finished sale is sent again without an idempotency key.
	 */
	public function test_batch_sent_again_places_a_second_order(): void {
		$first  = $this->pos_batch( $this->sale_steps() );
		$second = $this->pos_batch( $this->sale_steps() );

		$this->assertSame( array( 201, 200, 200, 200 ), $this->get_step_statuses( $second ) );
		$this->assertNotSame( $first->get_data()['responses'][3]['body']['order_id'], $second->get_data()['responses'][3]['body']['order_id'] );
		$this->assertSame( 2, $this->count_orders() );
	}
}
