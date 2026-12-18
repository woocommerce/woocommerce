<?php
declare(strict_types=1);
namespace Automattic\WooCommerce\StoreApi\Routes\V1;

use Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields;
use Automattic\WooCommerce\StoreApi\Utilities\UnexpectedErrorResponse;
use Automattic\WooCommerce\StoreApi\Payments\PaymentResult;
use Automattic\WooCommerce\StoreApi\Exceptions\InvalidCartException;
use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\StoreApi\SessionHandler;
use Automattic\WooCommerce\StoreApi\Utilities\DraftOrderTrait;
use Automattic\WooCommerce\StoreApi\Utilities\OrderController;
use Automattic\WooCommerce\StoreApi\Utilities\SessionConcurrencyGuard;
use Automattic\WooCommerce\Checkout\Helpers\ReserveStockException;
use Automattic\WooCommerce\StoreApi\Utilities\CheckoutTrait;
use Automattic\WooCommerce\StoreApi\Schemas\V1\AbstractAddressSchema;
use Automattic\WooCommerce\StoreApi\Schemas\V1\BillingAddressSchema;
use Automattic\WooCommerce\StoreApi\Schemas\V1\ShippingAddressSchema;
use Automattic\WooCommerce\Internal\Checkout\PaymentRecovery;

/**
 * Checkout class.
 */
class Checkout extends AbstractCartRoute {
	use DraftOrderTrait;
	use CheckoutTrait;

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
						'untouched_additional_fields' => [
							'description' => __( 'IDs of visible optional contact and order fields that were left untouched.', 'woocommerce' ),
							'type'        => 'array',
							'items'       => [ 'type' => 'string' ],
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
	 * Save untouched defaults without adding them to the values used by conditional rules.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 *
	 * @param \WP_REST_Request $request Checkout request.
	 * @param \WC_Order        $order The order to update.
	 */
	private function persist_untouched_additional_fields( \WP_REST_Request $request, \WC_Order $order ): void {
		$untouched = $request['untouched_additional_fields'] ?? [];
		if ( ! $untouched ) {
			return;
		}

		$posted_fields   = (array) ( $request['additional_fields'] ?? [] );
		$untouched_ids   = array_fill_keys( $untouched, true );
		$document_object = $this->get_document_object_from_rest_request( $request );

		foreach ( [ 'contact', 'order' ] as $location ) {
			$document_object->set_context( $location );
			$fields = $this->additional_fields_controller->get_contextual_fields_for_location( $location, $document_object );

			foreach ( array_intersect_key( $fields, $untouched_ids ) as $id => $field ) {
				if ( $field['required'] || ! in_array( $field['type'], [ 'text', 'checkbox' ], true ) ) {
					continue;
				}
				if ( array_key_exists( $id, $posted_fields ) || $order->meta_exists( CheckoutFields::OTHER_FIELDS_PREFIX . $id ) ) {
					continue;
				}

				$value = 'checkbox' === $field['type'] ? false : '';
				$this->additional_fields_controller->persist_field_for_order( $id, $value, $order, 'other', false );
			}
		}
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
			try {
				$this->throw_if_customer_cart_without_customer_login();
				// Every method of this route reads and writes the draft order, so take it before anything reads it.
				$this->lock_order_or_throw( absint( $this->get_draft_order_id() ) );
				// The session was loaded before the lock. Refuse externally persisted changes rather than overwrite a newer draft and potentially complete the wrong total.
				// Reads are checked in get_route_response(), because the checkout page loads them while other requests may still be saving the session.
				if ( $this->is_update_request( $request ) ) {
					$this->throw_if_persisted_session_changed();
				}
				$response = $this->get_response_by_request_method( $request );
			} catch ( InvalidCartException $error ) {
				$response = $this->get_route_error_response_from_object( $error->getError(), $error->getCode(), $error->getAdditionalData() );
			} catch ( RouteException $error ) {
				$response = $this->get_route_error_response( $error->getErrorCode(), $error->getMessage(), $error->getCode(), $error->getAdditionalData() );
			} catch ( \Exception $error ) {
				$response = $this->get_route_error_response( 'woocommerce_rest_unknown_server_error', $error->getMessage(), 500 );
			} catch ( \Throwable $error ) {
				$response = UnexpectedErrorResponse::create( $error, static::class );
			}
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
	 * Validation callback for the checkout route.
	 *
	 * This runs after individual field validation_callbacks have been called.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return true|\WP_Error
	 */
	public function validate_callback( $request ) {
		$validate_contexts = [
			'shipping_address' => [
				'group'    => 'shipping',
				'location' => 'address',
				'param'    => 'shipping_address',
			],
			'billing_address'  => [
				'group'    => 'billing',
				'location' => 'address',
				'param'    => 'billing_address',
			],
			'contact'          => [
				'group'    => 'other',
				'location' => 'contact',
				'param'    => 'additional_fields',
			],
			'order'            => [
				'group'    => 'other',
				'location' => 'order',
				'param'    => 'additional_fields',
			],
		];

		if ( ! WC()->cart->needs_shipping() ) {
			unset( $validate_contexts['shipping_address'] );
		}

		$invalid_groups  = [];
		$invalid_details = [];
		$is_partial      = in_array( $request->get_method(), [ 'PUT', 'PATCH' ], true );

		foreach ( $validate_contexts as $context => $context_data ) {
			$errors = new \WP_Error();

			$document_object = $this->get_document_object_from_rest_request( $request );
			$document_object->set_context( $context );
			$additional_fields = $this->additional_fields_controller->get_contextual_fields_for_location( $context_data['location'], $document_object );

			// These values are used to validate custom rules and generate the document object.
			$field_values = (array) $request->get_param( $context_data['param'] ) ?? [];

			foreach ( $additional_fields as $field_key => $field ) {
				// Skip values that were not posted if the request is partial or the field is not required.
				if ( ! isset( $field_values[ $field_key ] ) && ( $is_partial || true !== $field['required'] ) ) {
					continue;
				}

				// Clean the field value to trim whitespace. Request body is JSON-decoded and never magic-quoted, so no wp_unslash().
				$field_value = wc_clean( $field_values[ $field_key ] ?? '' );

				if ( empty( $field_value ) ) {
					if ( true === $field['required'] ) {
						/* translators: %s: is the field label */
						$error_message = sprintf( __( '%s is required', 'woocommerce' ), $field['label'] );
						if ( 'shipping_address' === $context ) {
							/* translators: %s: is the field error message */
							$error_message = sprintf( __( 'There was a problem with the provided shipping address: %s', 'woocommerce' ), $error_message );
						} elseif ( 'billing_address' === $context ) {
							/* translators: %s: is the field error message */
							$error_message = sprintf( __( 'There was a problem with the provided billing address: %s', 'woocommerce' ), $error_message );
						}
						$errors->add( 'woocommerce_required_checkout_field', $error_message, [ 'key' => $field_key ] );
					}
					continue;
				}

				$valid_check = $this->additional_fields_controller->validate_field( $field, $field_value );

				if ( is_wp_error( $valid_check ) && $valid_check->has_errors() ) {
					foreach ( $valid_check->get_error_codes() as $code ) {
						$valid_check->add_data(
							array(
								'location' => $context_data['location'],
								'key'      => $field_key,
							),
							$code
						);
					}
					$errors->merge_from( $valid_check );
					continue;
				}
			}

			// Validate all fields for this location (this runs custom validation callbacks).
			$valid_location_check = $this->additional_fields_controller->validate_fields_for_location( $field_values, $context_data['location'], $context_data['group'] );

			if ( is_wp_error( $valid_location_check ) && $valid_location_check->has_errors() ) {
				foreach ( $valid_location_check->get_error_codes() as $code ) {
					$valid_location_check->add_data(
						array(
							'location' => $context_data['location'],
						),
						$code
					);
				}
				$errors->merge_from( $valid_location_check );
			}

			if ( $errors->has_errors() ) {
				$invalid_groups[ $context_data['param'] ]  = $errors->get_error_message();
				$invalid_details[ $context_data['param'] ] = rest_convert_error_to_response( $errors )->get_data();
			}
		}

		if ( $invalid_groups ) {
			return new \WP_Error(
				'rest_invalid_param',
				/* translators: %s: List of invalid parameters. */
				esc_html( sprintf( __( 'Invalid parameter(s): %s', 'woocommerce' ), implode( ', ', array_keys( $invalid_groups ) ) ) ),
				array(
					'status'  => 400,
					'params'  => $invalid_groups,
					'details' => $invalid_details,
				)
			);
		}

		return true;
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
	 * Process an order based on optimistic save approach to minimize the number of order saves.
	 *
	 * 1. Obtain Draft Order
	 * 2. Process Request
	 * 3. Process Customer
	 * 4. Validate Order
	 * 5. Process Payment
	 *
	 * @throws RouteException On error.
	 * @param \WP_REST_Request<array<string, mixed>> $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function process_order( \WP_REST_Request $request ) { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint
		wc_log_order_step( '[Store API #1] Place Order flow initiated', null, false, true );

		$validation_callback = $this->validate_callback( $request );

		if ( is_wp_error( $validation_callback ) ) {
			return $validation_callback;
		}

		/**
		 * Ensure required permissions based on store settings are valid to place the order.
		 */
		$this->validate_user_can_place_order();

		/**
		 * Validate that the cart is not empty.
		 */
		$this->cart_controller->validate_cart_not_empty();
		wc_log_order_step( '[Store API #2] Cart validated' );

		/**
		 * Answer a repeat submit before the cart and stock checks: the gateway already moved this
		 * order on and the request died before the cart was emptied, so a new order would charge
		 * the shopper twice, and the first one may have taken the last units.
		 */
		$session_order = PaymentRecovery::get_session_order_moved_past_payment( (int) $this->get_draft_order_id() );
		if ( $session_order ) {
			return $this->get_repeat_submit_response( $session_order, $request );
		}

		/**
		 * Persist customer session data from the request first so that OrderController::update_addresses_from_cart
		 * uses the up-to-date customer address.
		 */
		$this->update_customer_from_request( $request );
		// Customer save-point: 1 (session-stored).
		wc_log_order_step( '[Store API #3] Updated customer data from request' );

		/**
		 * Before triggering validation, ensure totals are current and in turn, things such as shipping costs are present.
		 * This is so plugins that validate other cart data (e.g. conditional shipping and payments) can access this data.
		 */
		$this->cart_controller->calculate_totals();

		/**
		 * Validate items and fix violations before the order is processed.
		 */
		$this->cart_controller->validate_cart();

		/**
		 * Reject the order if the total the shopper confirmed no longer matches the total the
		 * server calculates for this request (e.g. a server-side filter or another concurrent
		 * request changed the cart, a product price/quantity was edited, a stock limit clamped
		 * a quantity, a coupon expired, or shipping/tax was recalculated).
		 */
		$this->validate_order_totals( $request );

		/**
		 * Create (or update) Draft Order and process request data.
		 */
		$this->create_or_update_draft_order( $request );
		// Order save-point: 1.
		wc_log_order_step( '[Store API #4] Created/Updated draft order', array( 'order_object' => $this->order ) );
		$this->update_order_from_request( $request, false );
		wc_log_order_step( '[Store API #5] Updated order with posted data', array( 'order_object' => $this->order ) );
		$this->process_customer( $request );
		// Customer save-point: 2 (db-stored; optional, guest -> customer transition or customer data has changed).
		wc_log_order_step( '[Store API #6] Created and/or persisted customer data from order', array( 'order_object' => $this->order ) );

		/**
		 * Validate updated order before payment is attempted.
		 */
		$this->order_controller->validate_order_before_payment( $this->order );
		wc_log_order_step( '[Store API #7] Validated order data', array( 'order_object' => $this->order ) );

		/**
		 * Hold coupons for the order as soon as the draft order is created.
		 */
		try {
			// $this->order->get_billing_email() is already validated by validate_order_before_payment()
			$this->order->hold_applied_coupons( $this->order->get_billing_email() );
		} catch ( \Exception $e ) {
			// Turn the Exception into a RouteException for the API.
			throw new RouteException(
				'woocommerce_rest_coupon_reserve_failed',
				esc_html( $e->getMessage() ),
				400
			);
		}

		/**
		 * Reserve stock for the order.
		 *
		 * In the shortcode based checkout, when POSTing the checkout form the order would be created and fire the
		 * `woocommerce_checkout_order_created` action. This in turn would trigger the `wc_reserve_stock_for_order`
		 * function so that stock would be held pending payment.
		 *
		 * Via the block based checkout and Store API we already have a draft order, but when POSTing to the /checkout
		 * endpoint we do the same; reserve stock for the order to allow time to process payment.
		 *
		 * Note, stock stays "held" while the order is in one of the statuses counted by the reserved stock
		 * query (see the woocommerce_reserved_stock_order_statuses filter) and until the hold expires or is
		 * released. The hold is released once the order's stock is reduced, on cancellation or failure, or
		 * on an exception.
		 *
		 * @see ReserveStock::get_query_for_reserved_stock()
		 *
		 * @since 9.2 Stock is no longer held for all draft orders, nor on non-POST requests. See https://github.com/woocommerce/woocommerce/issues/44231
		 * @since 9.2 Uses wc_reserve_stock_for_order() instead of using the ReserveStock class directly.
		 */
		try {
			wc_reserve_stock_for_order( $this->order );
		} catch ( ReserveStockException $e ) {
			throw new RouteException(
				esc_html( $e->getErrorCode() ),
				esc_html( $e->getMessage() ),
				esc_html( $e->getCode() )
			);
		}
		wc_log_order_step( '[Store API #8] Reserved stock for order', array( 'order_object' => $this->order ) );

		wc_do_deprecated_action(
			'__experimental_woocommerce_blocks_checkout_order_processed',
			array(
				$this->order,
			),
			'6.3.0',
			'woocommerce_store_api_checkout_order_processed',
			'This action was deprecated in WooCommerce Blocks version 6.3.0. Please use woocommerce_store_api_checkout_order_processed instead.'
		);

		wc_do_deprecated_action(
			'woocommerce_blocks_checkout_order_processed',
			array(
				$this->order,
			),
			'7.2.0',
			'woocommerce_store_api_checkout_order_processed',
			'This action was deprecated in WooCommerce Blocks version 7.2.0. Please use woocommerce_store_api_checkout_order_processed instead.'
		);

		// The order is placed from here on as it was validated above, so make sure no other request could have written
		// to it in the meantime. This also takes the lock for an order that was only created by this request.
		if ( ! OrderController::lock_order( $this->order->get_id() ) ) {
			throw new RouteException(
				'woocommerce_rest_checkout_order_locked',
				esc_html( OrderController::get_order_lock_error_message() ),
				409
			);
		}

		// Set initial status to 'pending'; woocommerce_store_api_checkout_order_processed (fired below) can override it.
		// Custom statuses are preserved when no payment is needed; payment gateway statuses take precedence otherwise.
		$order = $this->get_order_or_throw();
		$this->persist_untouched_additional_fields( $request, $order );
		$order->update_status( 'pending' );
		// Order save-point: 2.
		$this->validate_order_was_saved();

		/**
		 * Fires after the Checkout Block/Store API request has populated and validated the order.
		 *
		 * The action runs before payment is processed, so callbacks can still act on the order
		 * on its way to the gateway. Do not use this action for payment-completion logic or to
		 * call WC_Order::payment_complete(). Use woocommerce_payment_complete or
		 * woocommerce_order_status_completed instead.
		 *
		 * This is similar to existing core hook woocommerce_checkout_order_processed. We're using a new action:
		 * - To keep the interface focused (only pass $order, not passing request data).
		 * - This also explicitly indicates these orders are from checkout block/StoreAPI.
		 *
		 * @since 7.2.0
		 *
		 * @see https://github.com/woocommerce/woocommerce-gutenberg-products-block/pull/3238
		 * @example docs/examples/checkout-order-processed.md
		 *
		 * @param \WC_Order $order Order object.
		 */
		do_action( 'woocommerce_store_api_checkout_order_processed', $order );

		/**
		 * Process the payment and return the results.
		 */
		$payment_result = new PaymentResult();
		$needs_payment  = $order->needs_payment();

		// Callbacks on the action above, or on the needs_payment() filters, may have saved the order.
		$this->validate_order_was_saved();

		if ( $needs_payment ) {
			$this->process_payment( $request, $payment_result );
		} else {
			$this->process_without_payment( $request, $payment_result );
		}

		// Build the response before logging, so a failure here still gets logged.
		$response = $this->prepare_item_for_response(
			(object) [
				'order'          => wc_get_order( $order ),
				'payment_result' => $payment_result,
			],
			$request
		);

		wc_log_order_step(
			'[Store API #9] Order processed',
			array(
				'order_object'           => $order,
				'processed_with_payment' => $order->needs_payment() ? 'yes' : 'no',
				'payment_status'         => $payment_result->get_status(),
			),
			'error' !== $payment_result->get_status()
		);

		return $response;
	}

	/**
	 * Answers a submit that repeats one the gateway already took, with that order's received page.
	 *
	 * Both redirect fields are set, as on the normal success path: gateway client code reads the
	 * redirect from the payment details rather than from redirect_url.
	 *
	 * @param \WC_Order                              $order   The order the gateway moved past payment.
	 * @param \WP_REST_Request<array<string, mixed>> $request Request object.
	 * @return \WP_REST_Response
	 */
	private function get_repeat_submit_response( \WC_Order $order, \WP_REST_Request $request ) { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint
		PaymentRecovery::record_repeat_submit( $order );

		$payment_result = new PaymentResult( 'success' );
		$payment_result->set_redirect_url( $order->get_checkout_order_received_url() );
		$payment_result->set_payment_details( array( 'redirect' => $payment_result->get_redirect_url() ) );

		wc_log_order_step(
			'[Store API #2A] Repeat submit for an order that moved past payment, sending to the order received page',
			array( 'order_object' => $order ),
			true
		);

		return $this->prepare_item_for_response(
			(object) [
				'order'          => $order,
				'payment_result' => $payment_result,
			],
			$request
		);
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
	 * Create or update a draft order based on the cart.
	 *
	 * @phpstan-assert \WC_Order $this->order
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @throws RouteException On error.
	 */
	private function create_or_update_draft_order( \WP_REST_Request $request ) {
		// Reuse the failed/pending order from the customer's session if one exists; otherwise the POST flow would orphan it by creating a fresh order on every retry.
		$this->order = $this->get_draft_order();

		if ( ! $this->order ) {
			$this->order = $this->order_controller->create_order_from_cart();
			wc_log_order_step( '[Store API #4::create_or_update_draft_order] Created order from cart', array( 'order_object' => $this->order ) );

			/**
			 * Fires once when the Store API checkout draft order is first materialised.
			 *
			 * Use this hook for first-touch logic that should only run when the draft
			 * order is initially created (e.g. analytics, abandoned-cart trackers). As
			 * of WooCommerce 10.8.0 the Store API defers draft order creation to
			 * place-order time, so this action fires once at POST rather than on the
			 * first PATCH.
			 *
			 * @since 10.8.0
			 *
			 * @param \WC_Order $order Order object.
			 */
			do_action( 'woocommerce_store_api_checkout_order_created', $this->order );
		} else {
			$this->order_controller->update_order_from_cart( $this->order, true );
			wc_log_order_step( '[Store API #4::create_or_update_draft_order] Updated order from cart', array( 'order_object' => $this->order ) );
		}

		wc_do_deprecated_action(
			'__experimental_woocommerce_blocks_checkout_update_order_meta',
			array(
				$this->order,
			),
			'6.3.0',
			'woocommerce_store_api_checkout_update_order_meta',
			'This action was deprecated in WooCommerce Blocks version 6.3.0. Please use woocommerce_store_api_checkout_update_order_meta instead.'
		);

		wc_do_deprecated_action(
			'woocommerce_blocks_checkout_update_order_meta',
			array(
				$this->order,
			),
			'7.2.0',
			'woocommerce_store_api_checkout_update_order_meta',
			'This action was deprecated in WooCommerce Blocks version 7.2.0. Please use woocommerce_store_api_checkout_update_order_meta instead.'
		);

		/**
		 * Fires when the Checkout Block/Store API updates an order's meta data.
		 *
		 * This hook gives extensions the chance to add or update meta data on the $order.
		 * Throwing an exception from a callback attached to this action will make the Checkout Block render in a warning state, effectively preventing checkout.
		 *
		 * This is similar to existing core hook woocommerce_checkout_update_order_meta.
		 * We're using a new action:
		 * - To keep the interface focused (only pass $order, not passing request data).
		 * - This also explicitly indicates these orders are from checkout block/StoreAPI.
		 *
		 * @since 7.2.0
		 *
		 * @see https://github.com/woocommerce/woocommerce-gutenberg-products-block/pull/3686
		 *
		 * @param \WC_Order $order Order object.
		 */
		do_action( 'woocommerce_store_api_checkout_update_order_meta', $this->order );

		// Confirm order is valid before proceeding further.
		if ( ! $this->order instanceof \WC_Order ) {
			throw new RouteException(
				'woocommerce_rest_checkout_missing_order',
				esc_html__( 'Unable to create order', 'woocommerce' ),
				500
			);
		}

		// Store order ID to session.
		$this->set_draft_order_id( $this->order->get_id() );
		wc_log_order_step( '[Store API #4::create_or_update_draft_order] Set order draft id', array( 'order_object' => $this->order ) );

		$this->validate_order_was_saved();
	}

	/**
	 * Updates a customer address field.
	 *
	 * @param \WC_Customer $customer The customer to update.
	 * @param string       $key The key of the field to update.
	 * @param mixed        $value The value to update the field to.
	 * @param string       $address_type The type of address to update (billing|shipping).
	 */
	private function update_customer_address_field( $customer, $key, $value, $address_type ) {
		$callback = "set_{$address_type}_{$key}";

		if ( is_callable( [ $customer, $callback ] ) ) {
			$customer->$callback( $value );
			return;
		}

		if ( $this->additional_fields_controller->is_field( $key ) ) {
			$this->additional_fields_controller->persist_field_for_customer( $key, $value, $customer, $address_type );
		}
	}

	/**
	 * Updates the current customer session using data from the request (e.g. address data).
	 *
	 * Address session data is synced to the order itself later on by OrderController::update_order_from_cart()
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 */
	private function update_customer_from_request( \WP_REST_Request $request ) {
		$customer                  = WC()->customer;
		$additional_field_contexts = [
			'shipping_address' => [
				'group'    => 'shipping',
				'location' => 'address',
				'param'    => 'shipping_address',
			],
			'billing_address'  => [
				'group'    => 'billing',
				'location' => 'address',
				'param'    => 'billing_address',
			],
			'contact'          => [
				'group'    => 'other',
				'location' => 'contact',
				'param'    => 'additional_fields',
			],
		];

		// Validate both addresses before persisting either, so a rejected request leaves the session untouched.
		$posted_addresses    = [ 'billing_address' => (array) ( $request['billing_address'] ?? [] ) ];
		$validated_addresses = [ 'billing_address' => $this->get_validated_address( $request, 'billing_address', $posted_addresses['billing_address'], $customer->get_billing( 'edit' ) ) ];

		// Like the classic checkout, stores that ship to the billing address only ignore the request's shipping address.
		if ( WC()->cart->needs_shipping() && ! wc_ship_to_billing_address_only() ) {
			$posted_addresses['shipping_address']    = (array) ( $request['shipping_address'] ?? $request['billing_address'] ?? [] );
			$validated_addresses['shipping_address'] = $this->get_validated_address( $request, 'shipping_address', $posted_addresses['shipping_address'], $customer->get_shipping( 'edit' ) );
		} else {
			// Ships to billing: use the whole billing address so no shipping value left in the session reaches the order.
			$posted_addresses['shipping_address']    = $this->get_full_billing_address( $customer, $request );
			$validated_addresses['shipping_address'] = $validated_addresses['billing_address'];
		}

		foreach ( $additional_field_contexts as $context => $context_data ) {

			$document_object = $this->get_document_object_from_rest_request( $request );
			$document_object->set_context( $context );
			$additional_fields = $this->additional_fields_controller->get_contextual_fields_for_location( $context_data['location'], $document_object );

			if ( isset( $posted_addresses[ $context ] ) ) {
				$field_values = array_merge( $posted_addresses[ $context ], $validated_addresses[ $context ] );
			} else {
				$field_values = (array) $request[ $context_data['param'] ] ?? [];
			}

			if ( 'address' === $context_data['location'] ) {
				$persist_keys = array_merge( $this->additional_fields_controller->get_address_fields_keys(), [ 'email' ], array_keys( $additional_fields ) );
			} else {
				$persist_keys = array_keys( $additional_fields );
			}

			foreach ( $field_values as $key => $value ) {
				if ( in_array( $key, $persist_keys, true ) ) {
					$this->update_customer_address_field( $customer, $key, $value, $context_data['group'] );
				}
			}
			wc_log_order_step( '[Store API #3::update_customer_from_request] Persisted ' . $context . ' fields' );
		}

		/**
		 * Fires when the Checkout Block/Store API updates a customer from the API request data.
		 *
		 * @since 8.2.0
		 *
		 * @param \WC_Customer $customer Customer object.
		 * @param \WP_REST_Request $request Full details about the request.
		 */
		do_action( 'woocommerce_store_api_checkout_update_customer_from_request', $customer, $request );

		$customer->save();
	}

	/**
	 * Gets the country, state and postcode the address will end up with, then sanitizes and validates them.
	 *
	 * A partial address can leave out any of the three, so the ones it leaves out come from the session and all of them
	 * are checked together, against the final country. Other fields keep the request's own validation.
	 *
	 * @throws RouteException When the state or postcode is not valid for the country.
	 * @param \WP_REST_Request $request Full details about the request.
	 * @param string           $param   Request parameter the address came from: billing_address or shipping_address.
	 * @param array            $posted  Address fields from the request.
	 * @param array            $stored  Address the session customer holds.
	 * @return array The country, state and postcode, sanitized.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 */
	private function get_validated_address( \WP_REST_Request $request, string $param, array $posted, array $stored ): array {
		/** @var AbstractAddressSchema $schema */ // phpcs:ignore Generic.Commenting.DocComment.MissingShort
		$schema     = $this->schema_controller->get( 'billing_address' === $param ? BillingAddressSchema::IDENTIFIER : ShippingAddressSchema::IDENTIFIER );
		$location   = array_flip( [ 'country', 'state', 'postcode' ] );
		$address    = wp_parse_args( array_intersect_key( $posted, $location ), array_intersect_key( $stored, $location ) );
		$validation = $schema->validate_callback( $address, $request, $param );

		if ( is_wp_error( $validation ) ) {
			// The Checkout block builds its notices from details, as returned by validate_callback() and cart/update-customer.
			$error_data = array(
				'params'  => array( $param => implode( ' ', $validation->get_error_messages() ) ),
				'details' => array( $param => rest_convert_error_to_response( $validation )->get_data() ),
			);

			throw new RouteException(
				'rest_invalid_param',
				/* translators: %s: List of invalid parameters. */
				esc_html( sprintf( __( 'Invalid parameter(s): %s', 'woocommerce' ), $param ) ),
				400,
				$error_data // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Error data for the REST response, not output.
			);
		}

		return $schema->sanitize_callback( $address, $request, $param );
	}

	/**
	 * Gets the customer's billing address with the request's billing address applied on top.
	 *
	 * Used as the shipping address when the order ships to billing, so no shipping value left in the session reaches the order.
	 *
	 * @param \WC_Customer     $customer Customer object.
	 * @param \WP_REST_Request $request  Full details about the request.
	 * @return array
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 */
	private function get_full_billing_address( \WC_Customer $customer, \WP_REST_Request $request ): array {
		return array_merge(
			(array) $customer->get_billing( 'edit' ),
			$this->additional_fields_controller->get_all_fields_from_object( $customer, 'billing' ),
			(array) ( $request['billing_address'] ?? [] )
		);
	}

	/**
	 * Gets the chosen payment method from the request.
	 *
	 * @throws RouteException On error.
	 * @param \WP_REST_Request $request Request object.
	 * @return \WC_Payment_Gateway|null
	 */
	private function get_request_payment_method( \WP_REST_Request $request ) {
		$request_payment_method = wc_clean( wp_unslash( $request['payment_method'] ?? '' ) );

		if ( empty( $request_payment_method ) ) {
			return null;
		}

		$available_gateways = WC()->payment_gateways->get_available_payment_gateways();

		if ( ! isset( $available_gateways[ $request_payment_method ] ) ) {
			$all_payment_gateways = WC()->payment_gateways->payment_gateways();
			$gateway_title        = isset( $all_payment_gateways[ $request_payment_method ] ) ? $all_payment_gateways[ $request_payment_method ]->get_title() : $request_payment_method;
			throw new RouteException(
				'woocommerce_rest_checkout_payment_method_disabled',
				sprintf(
					// Translators: %s Payment method ID.
					esc_html__( '%s is not available for this order—please choose a different payment method', 'woocommerce' ),
					esc_html( $gateway_title )
				),
				400
			);
		}

		return $available_gateways[ $request_payment_method ];
	}

	/**
	 * Order processing relating to customer account.
	 *
	 * Creates a customer account as needed (based on request & store settings) and  updates the order with the new customer ID.
	 * Updates the order with user details (e.g. address).
	 *
	 * @throws RouteException API error object with error details.
	 * @param \WP_REST_Request $request Request object.
	 */
	private function process_customer( \WP_REST_Request $request ) {
		$order = $this->get_order_or_throw();

		if ( $this->should_create_customer_account( $request ) ) {
			$customer_id = wc_create_new_customer(
				$request['billing_address']['email'],
				'',
				$request['customer_password'],
				[
					'first_name' => $request['billing_address']['first_name'],
					'last_name'  => $request['billing_address']['last_name'],
					'source'     => 'store-api',
				]
			);

			if ( is_wp_error( $customer_id ) ) {
				throw new RouteException(
					esc_html( $customer_id->get_error_code() ),
					esc_html( $customer_id->get_error_message() ),
					400
				);
			}

			// Associate customer with the order.
			$order->set_customer_id( $customer_id );

			// Set the customer auth cookie.
			wc_set_customer_auth_cookie( $customer_id );
			wc_log_order_step( '[Store API #6::process_customer] Created new customer', array( 'customer_id' => $customer_id ) );
		}

		// Persist customer address data to account.
		$this->order_controller->sync_customer_data_with_order( $order );
		wc_log_order_step( '[Store API #6::process_customer] Synced customer data from order', array( 'customer_id' => $order->get_customer_id() ) );
	}

	/**
	 * Check request options and store (shop) config to determine if a user account should be created as part of order
	 * processing.
	 *
	 * @param \WP_REST_Request $request The current request object being handled.
	 * @return boolean True if a new user account should be created.
	 */
	private function should_create_customer_account( \WP_REST_Request $request ) {
		if ( is_user_logged_in() ) {
			return false;
		}

		// Return false if registration is not enabled for the store.
		if ( false === filter_var( WC()->checkout()->is_registration_enabled(), FILTER_VALIDATE_BOOLEAN ) ) {
			return false;
		}

		// Return true if the store requires an account for all purchases. Note - checkbox is not displayed to shopper in this case.
		if ( true === filter_var( WC()->checkout()->is_registration_required(), FILTER_VALIDATE_BOOLEAN ) ) {
			return true;
		}

		// Create an account if requested via the endpoint.
		if ( true === filter_var( $request['create_account'], FILTER_VALIDATE_BOOLEAN ) ) {
			// User has requested an account as part of checkout processing.
			return true;
		}

		return false;
	}

	/**
	 * Reject the order if what the customer is going to be charged at is higher from what they saw.
	 *
	 * Runs on POST /checkout only, before the draft order is materialised, so a mismatch leaves
	 * no order behind. The check only runs when the client sends the total it displayed; flows
	 * that cannot know the final total up front (e.g. some express payment methods) omit it and
	 * are unaffected.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @throws RouteException When the recalculated total is higher. Returns HTTP 409 with the refreshed cart so the client can display the updated total.
	 */
	private function validate_order_totals( \WP_REST_Request $request ): void {
		// The route schema constrains this to minor-unit digits, so the integer comparison below is exact.
		$expected_total = (string) ( $request['expected_total'] ?? '' );

		if ( '' === $expected_total ) {
			return;
		}

		// CartSchema::prepare_money_response() is not exported, so we use the money formatter directly here to match the total_price format.
		$decimals     = wc_get_price_decimals();
		$actual_total = woocommerce_store_api_get_formatter( 'money' )->format(
			$this->cart_controller->get_cart_instance()->get_total( 'edit' ),
			[ 'decimals' => $decimals ]
		);

		if ( (int) $actual_total <= (int) $expected_total ) {
			return;
		}

		$expected_amount = wc_remove_number_precision( absint( $expected_total ) );
		$actual_amount   = wc_remove_number_precision( absint( $actual_total ) );

		throw new RouteException(
			'woocommerce_rest_checkout_total_mismatch',
			sprintf(
				/* translators: %1$s: total the shopper confirmed, %2$s: updated, higher total */
				esc_html__( 'The order total changed from %1$s to %2$s while you were checking out. Please review the updated total and place your order again.', 'woocommerce' ),
				esc_html( wc_price( $expected_amount, [ 'in_span' => false ] ) ),
				esc_html( wc_price( $actual_amount, [ 'in_span' => false ] ) )
			),
			409,
			[
				'expected_total' => absint( $expected_total ),
				'actual_total'   => absint( $actual_total ),
			]
		);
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

	/**
	 * This validates if the order can be placed regarding settings in WooCommerce > Settings > Accounts & Privacy
	 * If registration during checkout is disabled, guest checkout is disabled and the user is not logged in, prevent checkout.
	 *
	 * @throws RouteException If user cannot place order.
	 */
	private function validate_user_can_place_order() {
		if (
			// "woocommerce_enable_signup_and_login_from_checkout" === no.
			false === filter_var( WC()->checkout()->is_registration_enabled(), FILTER_VALIDATE_BOOLEAN ) &&
			// "woocommerce_enable_guest_checkout" === no.
			true === filter_var( WC()->checkout()->is_registration_required(), FILTER_VALIDATE_BOOLEAN ) &&
			! is_user_logged_in()
		) {
			throw new RouteException(
				'woocommerce_rest_guest_checkout_disabled',
				esc_html(
					/**
					 * Filter to customize the checkout message when a user must be logged in.
					 *
					 * @since 9.4.3
					 *
					 * @param string $message Message to display when a user must be logged in to check out.
					 */
					apply_filters(
						'woocommerce_checkout_must_be_logged_in_message',
						__( 'You must be logged in to checkout.', 'woocommerce' )
					)
				),
				403
			);
		}
	}
}
