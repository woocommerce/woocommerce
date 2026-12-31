<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\POS\StoreApi;

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Internal\POS\StoreApi\CartToken;
use Automattic\WooCommerce\Internal\POS\StoreApi\PosStoreApi;
use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\StoreApi\SchemaController;
use Automattic\WooCommerce\StoreApi\StoreApi;
use Automattic\WooCommerce\Tests\Internal\POS\StoreApi\Routes\ProbeRoute;
use WC_Unit_Test_Case;

/**
 * Base for POS Store API tests: a REST server with the web and POS Store API routes, and helpers that
 * stand in for the HTTP requests of a POS client.
 */
abstract class PosStoreApiTestCase extends WC_Unit_Test_Case {

	/**
	 * The session, customer and cart the harness set up, restored after a route binds its own.
	 *
	 * @var array{session: \WC_Session|null, customer: \WC_Customer|null, cart: \WC_Cart|null, loaded: int|null, totals: int|null}
	 */
	private array $wc_globals_backup;

	/**
	 * Set up the REST server.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->wc_globals_backup = array(
			'session'  => WC()->session,
			'customer' => WC()->customer,
			'cart'     => WC()->cart,
			'loaded'   => $GLOBALS['wp_actions']['woocommerce_load_cart_from_session'] ?? null,
			'totals'   => $GLOBALS['wp_actions']['woocommerce_after_calculate_totals'] ?? null,
		);

		global $wp_rest_server;
		$wp_rest_server = new \Spy_REST_Server();
		self::with_rest_route_context(
			'/wc/store/v1',
			static function () use ( $wp_rest_server ) {
				// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Core hook, fired to build the test server.
				do_action( 'rest_api_init', $wp_rest_server );
			}
		);
		wc_get_container()->get( PosStoreApi::class )->register_routes();
	}

	/**
	 * Put back the WC() singletons and the request state a POS request replaces.
	 */
	public function tearDown(): void {
		global $wp_rest_server;
		$wp_rest_server = null;

		unset( $_SERVER['HTTP_CART_TOKEN'] );
		ProbeRoute::$handler       = null;
		ProbeRoute::$after_handler = null;

		WC()->session  = $this->wc_globals_backup['session'];
		WC()->customer = $this->wc_globals_backup['customer'];
		WC()->cart     = $this->wc_globals_backup['cart'];

		if ( WC()->cart instanceof \WC_Cart ) {
			\WC_Cart_Session::set_updates_enabled_for_cart( WC()->cart, true );
		}

		$this->restore_action_marker( 'woocommerce_load_cart_from_session', $this->wc_globals_backup['loaded'] );
		$this->restore_action_marker( 'woocommerce_after_calculate_totals', $this->wc_globals_backup['totals'] );

		parent::tearDown();
	}

	/**
	 * Do what the end of an HTTP request does to the cart: save the session, then forget everything in memory.
	 */
	protected function end_http_request(): void {
		if ( WC()->session ) {
			WC()->session->save_data();
		}

		WC()->session  = null; // @phpstan-ignore assign.propertyType
		WC()->customer = null; // @phpstan-ignore assign.propertyType
		WC()->cart     = null; // @phpstan-ignore assign.propertyType
		$this->restore_action_marker( 'woocommerce_load_cart_from_session', null );
		$this->restore_action_marker( 'woocommerce_after_calculate_totals', null );

		unset( $_SERVER['HTTP_CART_TOKEN'] );
	}

	/**
	 * Send the given token in the `Cart-Token` header of the requests that follow.
	 *
	 * @param string $token Token, or an empty string for no header.
	 */
	protected function set_request_cart_token( string $token ): void {
		if ( '' === $token ) {
			unset( $_SERVER['HTTP_CART_TOKEN'] );
			return;
		}

		$_SERVER['HTTP_CART_TOKEN'] = $token;
	}

	/**
	 * Register the probe route and give it the work to do in place of a real route's.
	 *
	 * @param callable $handler Receives the route and the request; its return value becomes the response data.
	 */
	protected function register_probe_route( callable $handler ): void {
		ProbeRoute::$handler = $handler;

		$schema_controller = StoreApi::container()->get( SchemaController::class );
		$route             = new ProbeRoute( $schema_controller, $schema_controller->get( ProbeRoute::SCHEMA_TYPE, ProbeRoute::SCHEMA_VERSION ) );

		register_rest_route( 'wc/internal/pos/v1', $route->get_path(), $route->get_args() );
	}

	/**
	 * Log in as a POS operator.
	 *
	 * @param string $role Role of the operator.
	 * @return int The operator's user id.
	 */
	protected function log_in_as_operator( string $role = 'shop_manager' ): int {
		$operator_id = self::factory()->user->create( array( 'role' => $role ) );
		wp_set_current_user( $operator_id );

		return $operator_id;
	}

	/**
	 * Send one POS HTTP request and end it, as a client talking to the store would.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $path   Path under the POS namespace, such as `/cart`.
	 * @param string               $token  Cart token to send, or an empty string for none.
	 * @param array<string, mixed> $body   Body parameters.
	 * @return \WP_REST_Response
	 */
	protected function pos_request( string $method, string $path, string $token = '', array $body = array() ): \WP_REST_Response {
		$this->set_request_cart_token( $token );

		$request = new \WP_REST_Request( $method, '/wc/internal/pos/v1' . $path );
		$request->set_body_params( $body );

		try {
			return rest_get_server()->dispatch( $request );
		} finally {
			$this->end_http_request();
		}
	}

	/**
	 * Send an add-items request.
	 *
	 * @param array<int, array<string, mixed>> $items Items to add.
	 * @param string                           $token Cart token, or an empty string for a new cart.
	 * @return \WP_REST_Response
	 */
	protected function pos_add_items( array $items, string $token = '' ): \WP_REST_Response {
		return $this->pos_request( 'POST', '/cart/add-items', $token, array( 'items' => $items ) );
	}

	/**
	 * Start a POS cart holding one product.
	 *
	 * @param \WC_Product $product  Product to add.
	 * @param int         $quantity Quantity to add.
	 * @return string The cart token.
	 */
	protected function pos_add_item( \WC_Product $product, int $quantity = 1 ): string {
		$response = $this->pos_add_items(
			array(
				array(
					'id'       => $product->get_id(),
					'quantity' => $quantity,
				),
			)
		);

		return (string) ( $response->get_headers()['Cart-Token'] ?? '' );
	}

	/**
	 * Send a checkout request.
	 *
	 * @param string               $token Cart token.
	 * @param array<string, mixed> $body  Body parameters.
	 * @return \WP_REST_Response
	 */
	protected function pos_checkout( string $token, array $body = array() ): \WP_REST_Response {
		return $this->pos_request( 'POST', '/checkout', $token, $body );
	}

	/**
	 * Send an add-fee request.
	 *
	 * @param string               $token Cart token, or an empty string for a new cart.
	 * @param array<string, mixed> $fee   Body parameters, merged over a fee "fee-1" of 2.50.
	 * @return \WP_REST_Response
	 */
	protected function pos_add_fee( string $token, array $fee = array() ): \WP_REST_Response {
		$default = array(
			'id'     => 'fee-1',
			'name'   => 'Gift wrapping',
			'amount' => '250',
		);

		return $this->pos_request( 'POST', '/cart/add-fee', $token, array_merge( $default, $fee ) );
	}

	/**
	 * Send an apply-coupon request.
	 *
	 * @param string $token Cart token.
	 * @param string $code  Coupon code.
	 * @return \WP_REST_Response
	 */
	protected function pos_apply_coupon( string $token, string $code ): \WP_REST_Response {
		return $this->pos_request( 'POST', '/cart/apply-coupon', $token, array( 'code' => $code ) );
	}

	/**
	 * Read a cart.
	 *
	 * @param string $token Cart token.
	 * @return array<string, mixed> The cart response data.
	 */
	protected function pos_get_cart( string $token ): array {
		return $this->pos_request( 'GET', '/cart', $token )->get_data();
	}

	/**
	 * Make checkout fail after the order is placed as an auto-draft, the way a faulty extension would.
	 *
	 * @return callable The callback, to remove it again.
	 */
	protected function fail_checkout_after_order_is_placed(): callable {
		$callback = static function () {
			throw new RouteException( 'test_extension_failure', 'An extension refused the order.', 400 );
		};
		add_action( 'woocommerce_store_api_checkout_order_processed', $callback );

		return $callback;
	}

	/**
	 * Put the store in California, taxed at 10%, with a 20% rate for the United Kingdom.
	 *
	 * @param string $tax_based_on The "Calculate tax based on" setting.
	 */
	protected function tax_the_store_base_at_10_and_gb_at_20( string $tax_based_on ): void {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'no' );
		update_option( 'woocommerce_tax_based_on', $tax_based_on );
		update_option( 'woocommerce_default_country', 'US:CA' );
		update_option( 'woocommerce_store_postcode', '94110' );
		update_option( 'woocommerce_store_city', 'San Francisco' );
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
	}

	/**
	 * Ids of every order in the store, drafts included, oldest first.
	 *
	 * @return int[]
	 */
	protected function get_order_ids(): array {
		return wc_get_orders(
			array(
				'limit'   => 20,
				'return'  => 'ids',
				'status'  => array_merge( array_keys( wc_get_order_statuses() ), array( 'wc-checkout-draft', OrderStatus::AUTO_DRAFT ) ),
				'orderby' => 'ID',
				'order'   => 'ASC',
			)
		);
	}

	/**
	 * The number of holds on a coupon.
	 *
	 * @param \WC_Coupon $coupon Coupon.
	 */
	protected function count_coupon_holds( \WC_Coupon $coupon ): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $wpdb->postmeta WHERE post_id = %d AND meta_key LIKE %s", $coupon->get_id(), '_coupon_held_%' ) );
	}

	/**
	 * The number of stored cart sessions.
	 */
	protected function count_sessions(): int {
		global $wpdb;

		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}woocommerce_sessions" );
	}

	/**
	 * The session id inside the POS cart token of a response.
	 *
	 * @param \WP_REST_Response $response Response of a POS route.
	 * @return string|null Null when the response carries no valid POS token.
	 */
	protected function get_response_session_id( \WP_REST_Response $response ): ?string {
		$session = CartToken::get_session( (string) ( $response->get_headers()['Cart-Token'] ?? '' ) );

		return $session['session_id'] ?? null;
	}

	/**
	 * Set or clear the marker WordPress keeps for an action that has fired.
	 *
	 * @param string   $action Action name.
	 * @param int|null $count  Times it fired, or null for never.
	 */
	private function restore_action_marker( string $action, ?int $count ): void {
		if ( null === $count ) {
			unset( $GLOBALS['wp_actions'][ $action ] );
			return;
		}

		$GLOBALS['wp_actions'][ $action ] = $count; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the per-process marker.
	}
}
