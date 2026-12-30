<?php
declare(strict_types=1);
namespace Automattic\WooCommerce\StoreApi\Routes\V1;

use Automattic\WooCommerce\StoreApi\StoreApi;
use Automattic\WooCommerce\StoreApi\StoreApiRequestContext;
use Automattic\WooCommerce\StoreApi\Utilities\UnexpectedErrorResponse;
use Automattic\WooCommerce\StoreApi\Payments\PaymentResult;
use Automattic\WooCommerce\StoreApi\Exceptions\InvalidCartException;
use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\StoreApi\SessionHandler;
use Automattic\WooCommerce\StoreApi\Utilities\DraftOrderTrait;
use Automattic\WooCommerce\StoreApi\Utilities\OrderController;
use Automattic\WooCommerce\StoreApi\Utilities\SessionConcurrencyGuard;
use Automattic\WooCommerce\StoreApi\Utilities\CheckoutTrait;
use Automattic\WooCommerce\StoreApi\Utilities\ProcessCheckoutTrait;
use Automattic\WooCommerce\Internal\Checkout\PaymentRecovery;

/**
 * Checkout class.
 */
class Checkout extends AbstractCartRoute {
	use DraftOrderTrait;
	use CheckoutTrait;
	use ProcessCheckoutTrait;

	/**
	 * The route identifier.
	 *
	 * @var string
	 */
	const IDENTIFIER = 'checkout';

	/**
	 * The routes schema.
	 *
	 * @var string
	 */
	const SCHEMA_TYPE = 'checkout';

	/**
	 * Holds the current order being processed. Null until `create_or_update_draft_order()`
	 * materialises it (either by reusing the session's pending/failed order or by creating
	 * a new one from the cart).
	 *
	 * @var \WC_Order|null
	 */
	private $order = null;

	/**
	 * Get the path of this REST route.
	 *
	 * @return string
	 */
	public function get_path() {
		return self::get_path_regex();
	}

	/**
	 * Get the path of this rest route.
	 *
	 * @return string
	 */
	public static function get_path_regex() {
		return '/checkout';
	}

	/**
	 * Checks if a nonce is required for the route.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool
	 */
	protected function requires_nonce( \WP_REST_Request $request ) {
		return ! $this->has_cart_token( $request );
	}

	/**
	 * Get method arguments for this REST route.
	 *
	 * @return array An array of endpoints.
	 */
	public function get_args() {
		return [
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_response' ],
				'permission_callback' => '__return_true',
				'args'                => [
					'context' => $this->get_context_param( [ 'default' => 'view' ] ),
				],
			],
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'get_response' ],
				'permission_callback' => '__return_true',
				'args'                => array_merge(
					[
						'payment_data'      => [
							'description' => __( 'Data to pass through to the payment method when processing payment.', 'woocommerce' ),
							'type'        => 'array',
							'items'       => [
								'type'       => 'object',
								'properties' => [
									'key'   => [
										'type' => 'string',
									],
									'value' => [
										'type' => [ 'string', 'boolean' ],
									],
								],
							],
						],
						'customer_password' => [
							'description' => __( 'Customer password for new accounts, if applicable.', 'woocommerce' ),
							'type'        => 'string',
						],
						'expected_total'    => [
							'description'       => __( 'The order total the shopper confirmed on the client, as a string in the smallest unit of the store currency (e.g. cents), matching the cart `totals.total_price` format. When provided, the order is rejected if the total calculated on the server no longer matches it, protecting the shopper from being charged an unexpected amount.', 'woocommerce' ),
							'type'              => 'string',
							// Digits only. The value is compared as an integer, so decimals or stray characters would silently weaken the check.
							'pattern'           => '^[0-9]+$',
							'validate_callback' => 'rest_validate_request_arg',
						],
					],
					$this->schema->get_endpoint_args_for_item_schema( \WP_REST_Server::CREATABLE )
				),
			],
			[
				'methods'             => \WP_REST_Server::EDITABLE,
				'callback'            => [ $this, 'get_response' ],
				'permission_callback' => '__return_true',
				'args'                => array_merge(
					[
						'additional_fields' => [
							'description' => __( 'Additional fields related to the order.', 'woocommerce' ),
							'type'        => 'object',
						],
						'payment_method'    => [
							'description' => __( 'Selected payment method for the order.', 'woocommerce' ),
							'type'        => 'string',
						],
						'order_notes'       => [
							'description' => __( 'Order notes.', 'woocommerce' ),
							'type'        => 'string',
						],
					],
					$this->schema->get_endpoint_args_for_item_schema( \WP_REST_Server::EDITABLE )
				),
			],
			'schema'      => [ $this->schema, 'get_public_item_schema' ],
			'allow_batch' => [ 'v1' => true ],
		];
	}

	/**
	 * Clear the order held from a previous request. One route instance can serve several requests
	 * in the same PHP process, so each request must resolve its own order.
	 */
	private function reset_request_state(): void {
		$this->order = null;
	}

	/**
	 * Get the route response based on the type of request.
	 *
	 * @param \WP_REST_Request $request Request object.
	 *
	 * @throws RouteException If the persisted session changed after this request loaded it.
	 * @return \WP_REST_Response
	 */
	public function get_response( \WP_REST_Request $request ) {
		$this->reset_request_state();

		try {
			$this->load_cart_session( $request );
		} catch ( \Throwable $error ) {
			return $this->add_response_headers( $this->get_cart_session_error_response( $error ) );
		}

		$response    = null;
		$nonce_check = $this->requires_nonce( $request ) ? $this->check_nonce( $request ) : null;

		if ( is_wp_error( $nonce_check ) ) {
			$response = $nonce_check;
		}

		if ( ! $response ) {
			$response = StoreApi::container()->get( StoreApiRequestContext::class )->run_with_request(
				$request,
				function () use ( $request ) {
					try {
						$this->throw_if_customer_cart_without_customer_login();
						// Every method of this route reads and writes the draft order, so take it before anything reads it.
						$this->lock_order_or_throw( absint( $this->get_draft_order_id() ) );
						// The session was loaded before the lock. Refuse externally persisted changes rather than overwrite a newer draft and potentially complete the wrong total.
						// Reads are checked in get_route_response(), because the checkout page loads them while other requests may still be saving the session.
						if ( $this->is_update_request( $request ) ) {
							$this->throw_if_persisted_session_changed();
						}
						return $this->get_response_by_request_method( $request );
					} catch ( InvalidCartException $error ) {
						return $this->get_route_error_response_from_object( $error->getError(), $error->getCode(), $error->getAdditionalData() );
					} catch ( RouteException $error ) {
						return $this->get_route_error_response( $error->getErrorCode(), $error->getMessage(), $error->getCode(), $error->getAdditionalData() );
					} catch ( \Exception $error ) {
						UnexpectedErrorResponse::log_exception( $error, static::class );
						return $this->get_route_error_response( 'woocommerce_rest_unknown_server_error', $error->getMessage(), 500 );
					} catch ( \Throwable $error ) {
						return UnexpectedErrorResponse::create( $error, static::class );
					}
				}
			);
		}

		if ( is_wp_error( $response ) ) {
			$response = $this->error_to_response( $response );

			// If we encountered an exception, free up stock and release held coupons. Only an order
			// that moved past awaiting payment keeps both: its stock is committed and its coupons
			// are spent. Everything else still needs the cleanup, a fully discounted order and one
			// that never left checkout-draft included.
			// Re-read the order first, since a gateway that advanced it may have done so on its own
			// instance, leaving the one held here reporting a stale status.
			$order = $this->order instanceof \WC_Order ? PaymentRecovery::refresh_order( $this->order ) : null;

			if ( $order && ! PaymentRecovery::order_moved_past_payment( $order ) ) {
				wc_release_stock_for_order( $order );
				wc_release_coupons_for_order( $order );
			}

			if ( $request->get_method() === \WP_REST_Server::CREATABLE ) {
				// Step logs the exception. If nothing abnormal occurred (a 4xx failure, like a validation error or a decline), the log is removed.
				// If something unexpected happened (a 5xx failure), the log is kept so it can be debugged.
				wc_log_order_step(
					'[Store API #FAIL] Placing Order failed',
					array(
						'status' => $response->get_status(),
						'data'   => $response->get_data(),
					),
					$response->get_status() < 500
				);
			}
		}

		return $this->add_response_headers( $response );
	}

	/**
	 * Refuse checkout for a customer's Cart-Token cart unless the request is authenticated as that customer.
	 *
	 * A token alone can open the customer's cart, but checkout returns and updates the customer's order, including
	 * their addresses.
	 *
	 * @throws RouteException If the cart belongs to a registered customer who is not the current user.
	 */
	private function throw_if_customer_cart_without_customer_login(): void {
		$customer_id = WC()->session instanceof SessionHandler ? (string) WC()->session->get_customer_id() : '';

		if ( ctype_digit( $customer_id ) && (string) get_current_user_id() !== $customer_id ) {
			throw new RouteException(
				'woocommerce_rest_checkout_customer_login_required',
				esc_html__( 'Log in to check out with this cart.', 'woocommerce' ),
				401
			);
		}
	}

	/**
	 * Return a checkout response for GET requests.
	 *
	 * If a `pending`/`failed` order from a previous payment attempt is in the customer
	 * session, reuse it (the failed-payment retry path). Otherwise build a no-order
	 * response directly from cart + customer + request.
	 *
	 * @throws RouteException On error.
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response
	 */
	protected function get_route_response( \WP_REST_Request $request ) {
		$this->order = $this->get_draft_order();

		if ( $this->order ) {
			// If another request changed the session, return the order as stored rather than overwrite it with older data.
			if ( ! $this->has_persisted_session_changed() ) {
				$this->create_or_update_draft_order( $request );
			}

			return $this->prepare_item_for_response(
				(object) [
					'order'          => $this->order,
					'payment_result' => new PaymentResult(),
				],
				$request
			);
		}

		return $this->build_draft_route_response( $request );
	}

	/**
	 * Get route response for PUT/PATCH requests.
	 *
	 * Branches on whether a pending/failed order already exists in the customer's
	 * session:
	 *
	 * - Order in session (failed-payment retry): update the existing order via
	 *   `create_or_update_draft_order()` + `update_order_from_request()`. Same
	 *   shape as the POST flow.
	 * - No order in session (fresh checkout form interaction): persist request
	 *   state to the customer session via `update_session_from_request()` and
	 *   return a no-order response built from cart + customer + request.
	 *
	 * Draft order creation is deferred to POST (place-order time) to avoid
	 * orphaned `wc-checkout-draft` rows from form interactions that never
	 * complete. POSTs do not flow through this method — see
	 * `get_route_post_response()`.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @throws RouteException On error.
	 * @return \WP_REST_Response|\WP_Error
	 */
	protected function get_route_update_response( \WP_REST_Request $request ) {
		$validation_callback = $this->validate_callback( $request );

		if ( is_wp_error( $validation_callback ) ) {
			return $validation_callback;
		}

		/**
		 * Create (or update) Draft Order and process request data.
		 */
		$this->order = $this->get_draft_order();

		if ( $this->order ) {
			$this->create_or_update_draft_order( $request );
			// Order save-point: 1.

			/**
			 * Persist additional fields, order notes and payment method for order.
			 */
			$this->update_order_from_request( $request );
			// Order save-point: 2.
		} else {
			$this->update_session_from_request( $request );
		}

		if ( $request->get_param( '__experimental_calc_totals' ) ) {
			/**
			 * Before triggering validation, ensure totals are current and in turn, things such as shipping costs are present.
			 * This is so plugins that validate other cart data (e.g. conditional shipping and payments) can access this data.
			 */
			$this->cart_controller->calculate_totals();
			/**
			 * Validate that the cart is not empty.
			 */
			$this->cart_controller->validate_cart_not_empty();

			/**
			 * Validate items and fix violations before the order is processed.
			 */
			$this->cart_controller->validate_cart();
		}

		if ( $this->order ) {
			return $this->prepare_item_for_response(
				(object) [
					'order' => wc_get_order( $this->order ),
					'cart'  => $this->cart_controller->get_cart_instance(),
				],
				$request
			);
		}

		/**
		 * Fires after a Store API checkout PATCH request has been validated and live
		 * customer/session state has been updated, before the response is returned.
		 *
		 * Hook this action when an extension needs to observe live checkout state — e.g.
		 * abandoned-cart trackers, side-panel previews, conditional shipping or payment
		 * validators, or anything else that needs to react to every customer interaction
		 * with the form.
		 *
		 * No `WC_Order` exists at this point under deferred draft order creation. Read
		 * checkout state from `WC()->cart`, `WC()->customer`, and the supplied
		 * `$request`, and persist any extension-owned state to `WC()->session`. To
		 * apply that state to the real order at place-order time, hook
		 * `woocommerce_store_api_checkout_update_order_meta` or
		 * `woocommerce_store_api_checkout_update_order_from_request` — both fire
		 * against the real, persisted order at POST exactly as they always have.
		 *
		 * @since 10.8.0
		 *
		 * @param \WP_REST_Request $request The current PATCH request.
		 */
		do_action( 'woocommerce_store_api_checkout_update_draft', $request );

		return $this->build_draft_route_response( $request );
	}

	/**
	 * Persist the PATCH request's payment method and additional fields to the customer
	 * session. Counterpart to `update_order_from_request` for the no-order PATCH path.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @throws RouteException If the supplied payment method id is unknown or disabled.
	 */
	private function update_session_from_request( \WP_REST_Request $request ): void {
		$payment_method = $this->get_request_payment_method( $request );
		if ( null !== $payment_method ) {
			WC()->session->set( 'chosen_payment_method', $payment_method->id );
		}
		if ( isset( $request['order_notes'] ) ) {
			WC()->session->set( 'store_api_customer_note', wc_sanitize_textarea( $request['order_notes'] ) );
		}
		$this->persist_additional_fields_for_customer( $request );
	}

	/**
	 * Build a checkout response for a session with no order in flight.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response
	 */
	private function build_draft_route_response( \WP_REST_Request $request ) {
		/**
		 * Narrow the parent-declared schema property to the checkout subclass for phpstan.
		 *
		 * @var \Automattic\WooCommerce\StoreApi\Schemas\V1\CheckoutSchema $schema
		 */
		$schema = $this->schema;

		return new \WP_REST_Response(
			$schema->get_draft_response(
				$this->cart_controller->get_cart_instance(),
				wc()->customer
			)
		);
	}

	/**
	 * Process an order.
	 *
	 * @throws RouteException On error.
	 * @param \WP_REST_Request<array<string, mixed>> $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	protected function get_route_post_response( \WP_REST_Request $request ) { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint
		try {
			return $this->process_order( $request );
		} catch ( \Throwable $exception ) {
			if ( $this->order ) {
				// The optimistic order save bounced back, persist the order as it is to preserve the intermediate state.
				try {
					$this->order->save();
				} catch ( \Throwable $save_exception ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
					// Ignore the save exception, the root cause will be bubbled up via re-throwing $exception.
				}
				$this->forget_draft_order_if_not_saved( $this->order );
			}
			throw $exception;
		}
	}

	/**
	 * Get route response when something went wrong.
	 *
	 * @param string $error_code String based error code.
	 * @param string $error_message User facing error message.
	 * @param int    $http_status_code HTTP status. Defaults to 500.
	 * @param array  $additional_data  Extra data (key value pairs) to expose in the error response.
	 * @return \WP_Error WP Error object.
	 */
	protected function get_route_error_response( $error_code, $error_message, $http_status_code = 500, $additional_data = [] ) {
		$error_from_message = new \WP_Error(
			$error_code,
			$error_message
		);
		// 409 is when there was a conflict, so we return the cart so the client can resolve it.
		if ( 409 === $http_status_code ) {
			return $this->add_data_to_error_object( $error_from_message, $additional_data, $http_status_code, true );
		}
		return $this->add_data_to_error_object( $error_from_message, $additional_data, $http_status_code );
	}

	/**
	 * Get route response when something went wrong.
	 *
	 * @param \WP_Error $error_object User facing error message.
	 * @param int       $http_status_code HTTP status. Defaults to 500.
	 * @param array     $additional_data  Extra data (key value pairs) to expose in the error response.
	 * @return \WP_Error WP Error object.
	 */
	protected function get_route_error_response_from_object( $error_object, $http_status_code = 500, $additional_data = [] ) {
		// 409 is when there was a conflict, so we return the cart so the client can resolve it.
		if ( 409 === $http_status_code ) {
			return $this->add_data_to_error_object( $error_object, $additional_data, $http_status_code, true );
		}
		return $this->add_data_to_error_object( $error_object, $additional_data, $http_status_code );
	}

	/**
	 * Adds additional data to the \WP_Error object.
	 *
	 * @param \WP_Error $error The error object to add the cart to.
	 * @param array     $data The data to add to the error object.
	 * @param int       $http_status_code The HTTP status code this error should return.
	 * @param bool      $include_cart Whether the cart should be included in the error data.
	 * @returns \WP_Error The \WP_Error with the cart added.
	 */
	private function add_data_to_error_object( $error, $data, $http_status_code, bool $include_cart = false ) {
		$data = array_merge( $data, [ 'status' => $http_status_code ] );
		if ( $include_cart ) {
			$data = array_merge( $data, [ 'cart' => $this->cart_schema->get_item_response( $this->cart_controller->get_cart_for_response() ) ] );
		}
		$error->add_data( $data );
		return $error;
	}

	/**
	 * Refuse to use a session that another request changed after this request loaded it.
	 *
	 * Mutations made by this request are allowed because the session handler compares the latest persisted data with
	 * the persisted data that initialized this request, not with its current in-memory data.
	 *
	 * @throws RouteException If another request changed the persisted session.
	 */
	private function throw_if_persisted_session_changed(): void {
		if ( $this->has_persisted_session_changed() ) {
			throw new RouteException(
				'woocommerce_rest_checkout_session_changed',
				esc_html__( 'Your cart changed during checkout. Please review it and try again.', 'woocommerce' ),
				409
			);
		}
	}

	/**
	 * Whether another request changed the persisted session after this request loaded it.
	 *
	 * @return bool
	 */
	private function has_persisted_session_changed(): bool {
		return WC()->session && SessionConcurrencyGuard::has_changed( WC()->session );
	}

	/**
	 * Give this request exclusive use of an order, or confirm that it still has it, and refuse the request otherwise.
	 *
	 * Checkout and other order writers must hold the same lock so an order cannot change between validation and placement.
	 *
	 * @see OrderController::lock_order()
	 *
	 * @throws RouteException If another request is using the order. Returns HTTP 409 with the cart so the client can refresh.
	 * @param int $order_id Order ID.
	 */
	private function lock_order_or_throw( int $order_id ): void {
		if ( ! OrderController::lock_order( $order_id ) ) {
			throw new RouteException(
				'woocommerce_rest_checkout_order_locked',
				esc_html( OrderController::get_order_lock_error_message() ),
				409
			);
		}
	}
}
