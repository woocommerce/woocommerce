<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\POS\StoreApi\Routes;

use Automattic\WooCommerce\Internal\POS\StoreApi\CartToken;
use Automattic\WooCommerce\Internal\POS\StoreApi\IdempotencyKey;
use Automattic\WooCommerce\StoreApi\Exceptions\InvalidCartException;
use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\StoreApi\Payments\PaymentResult;
use Automattic\WooCommerce\StoreApi\Utilities\CartTokenUtils;
use Automattic\WooCommerce\StoreApi\Utilities\CheckoutTrait;
use Automattic\WooCommerce\StoreApi\Utilities\ProcessCheckoutTrait;
use Automattic\WooCommerce\StoreApi\Utilities\ProtectCheckoutTrait;
use Automattic\WooCommerce\StoreApi\Utilities\UnexpectedErrorResponse;

defined( 'ABSPATH' ) || exit;

/**
 * Turns the POS cart into an order: `POST /wc/internal/pos/v1/checkout`.
 *
 * The order goes through the same steps as a web checkout, in the shared ProcessCheckoutTrait, with the
 * same protections around them, in the shared ProtectCheckoutTrait. No payment is taken: the order is
 * left pending and the app pays for it afterwards, with the order id. The cart session ends with a
 * successful checkout.
 *
 * A request can carry an `Idempotency-Key` header. The order it places stores the key, and a later
 * request with the same key gets that order back, marked with an `Idempotent-Replayed` header.
 *
 * @since 11.5.0
 * @internal
 */
class Checkout extends AbstractPosRoute {
	use CheckoutTrait;
	use ProcessCheckoutTrait;
	use ProtectCheckoutTrait;

	/**
	 * The route identifier.
	 *
	 * @var string
	 */
	const IDENTIFIER = 'pos-checkout';

	/**
	 * The route's schema.
	 *
	 * @var string
	 */
	const SCHEMA_TYPE = 'checkout';

	/**
	 * Request parameters that belong to taking payment, which this route never does.
	 */
	private const PAYMENT_PARAMS = array( 'payment_method', 'payment_data' );

	/**
	 * The order of the request being handled. Null until the shared checkout code creates it or finds it in the session.
	 *
	 * @var \WC_Order|null
	 */
	private $order = null; // @phpstan-ignore property.unusedType (ProcessCheckoutTrait assigns the order.)

	/**
	 * The idempotency key of the request being handled, or null when it has none.
	 *
	 * @var string|null
	 */
	private ?string $idempotency_key = null;

	/**
	 * The order an earlier request placed with the key of the request being handled, or null when there is none.
	 *
	 * @var \WC_Order|null
	 */
	private ?\WC_Order $replayed_order = null;

	/**
	 * Get the path of this REST route.
	 *
	 * @return string
	 */
	public function get_path() {
		return '/checkout';
	}

	/**
	 * Get method arguments for this REST route.
	 *
	 * The body of the web checkout route, with the billing address optional and without the parameters for
	 * taking payment and creating an account.
	 *
	 * @return array<int|string, mixed> An array of endpoints.
	 */
	public function get_args() {
		$args = $this->schema->get_endpoint_args_for_item_schema( \WP_REST_Server::CREATABLE );

		unset( $args['payment_method'] );

		if ( isset( $args['billing_address'] ) ) {
			$args['billing_address']['required'] = false;
		}

		$args['expected_total'] = array(
			'description'       => __( 'The order total the client showed, as a string in the smallest unit of the store currency. When given, the order is refused if the total calculated on the server is higher.', 'woocommerce' ),
			'type'              => 'string',
			'pattern'           => '^[0-9]+$',
			'validate_callback' => 'rest_validate_request_arg',
		);

		return array(
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'get_response' ),
				'permission_callback' => array( $this, 'check_permission' ),
				'args'                => $args,
			),
			'schema' => array( $this->schema, 'get_public_item_schema' ),
		);
	}

	/**
	 * Get the route response. A request with an idempotency key is answered with the order the key already placed.
	 *
	 * The order is looked up before the cart session loads, and returned from the handler, which has the
	 * cart the request names to compare with it.
	 *
	 * @since 11.5.0
	 *
	 * @param \WP_REST_Request $request Request object.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return \WP_REST_Response
	 */
	public function get_response( \WP_REST_Request $request ) {
		$key = IdempotencyKey::get_from_request( $request );

		if ( null === $key ) {
			return parent::get_response( $request );
		}

		if ( ! IdempotencyKey::is_valid( $key ) ) {
			return $this->add_response_headers( $this->error_to_response( IdempotencyKey::get_invalid_key_error() ) );
		}

		if ( ! IdempotencyKey::lock( $key ) ) {
			return $this->add_response_headers( $this->error_to_response( IdempotencyKey::get_key_in_use_error() ) );
		}

		try {
			$this->idempotency_key = $key;
			$this->replayed_order  = IdempotencyKey::find_order( $key );

			// A token that is no longer accepted, such as an expired one, must not stand between the client and its order.
			if ( null !== $this->replayed_order && ! $this->request_names_a_cart() ) {
				return $this->without_request_cart_token( fn() => parent::get_response( $request ) );
			}

			return parent::get_response( $request );
		} finally {
			$this->idempotency_key = null;
			$this->replayed_order  = null;
			IdempotencyKey::unlock( $key );
		}
	}

	/**
	 * Place the order and end the cart session, or leave the session as it is and report what went wrong.
	 *
	 * The steps around the shared pipeline are the web checkout route's, from the shared trait and in the
	 * same order. The errors are turned into responses here, as the web route does, because what a failed
	 * checkout releases and logs depends on the response.
	 *
	 * @param \WP_REST_Request $request Request object.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	protected function get_route_post_response( \WP_REST_Request $request ) {
		if ( null !== $this->replayed_order ) {
			return $this->get_response_for_cart_of_replayed_order( $request );
		}

		$this->reset_request_state();

		try {
			$this->throw_if_payment_requested( $request );
			$this->lock_order_or_throw( absint( $this->get_draft_order_id() ) );
			$this->throw_if_persisted_session_changed();

			$response = $this->process_order_and_save_on_failure( $request );
		} catch ( InvalidCartException $error ) {
			$response = $this->get_route_error_response_from_object( $error->getError(), $error->getCode(), $error->getAdditionalData() );
		} catch ( RouteException $error ) {
			$response = $this->get_route_error_response( $error->getErrorCode(), $error->getMessage(), $error->getCode(), $error->getAdditionalData() );
		} catch ( \Exception $error ) {
			$response = $this->get_route_error_response( 'woocommerce_rest_unknown_server_error', $error->getMessage(), 500 );
		} catch ( \Throwable $error ) {
			$response = UnexpectedErrorResponse::create( $error, static::class );
		}

		if ( is_wp_error( $response ) ) {
			$this->release_order_holds_after_failure();
			$this->log_place_order_failure( $this->error_to_response( $response ) );

			return $response;
		}

		if ( null !== $this->idempotency_key && $this->order instanceof \WC_Order ) {
			IdempotencyKey::tag_order( $this->order, $this->idempotency_key, IdempotencyKey::get_cart_fingerprint( $this->cart_controller ) );
		}

		$this->cart_controller->empty_cart();
		$this->discard_cart_session();

		return $response;
	}

	/**
	 * Whether the request carries a POS cart token this store accepts.
	 */
	private function request_names_a_cart(): bool {
		return null !== CartToken::get_session( CartTokenUtils::get_request_cart_token() );
	}

	/**
	 * Answer a request whose key already placed an order.
	 *
	 * The cart of the finished sale is gone, so its token loads an empty cart, as no token does: a plain
	 * repeat. A cart that holds the same sale was built again for it, and ends here like the first one
	 * did. Any other cart is a different sale under a used key, and is refused.
	 *
	 * @throws RouteException When the cart is not the one the order was placed from.
	 *
	 * @param \WP_REST_Request $request Request object.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 */
	private function get_response_for_cart_of_replayed_order( \WP_REST_Request $request ): \WP_REST_Response {
		$order = $this->replayed_order;

		if ( null === $order ) {
			throw new RouteException( 'woocommerce_rest_checkout_missing_order', esc_html__( 'Unable to create order', 'woocommerce' ), 500 );
		}

		if ( ! $this->cart_controller->get_cart_instance()->is_empty() ) {
			$this->cart_controller->calculate_totals();

			if ( ! hash_equals( (string) $order->get_meta( IdempotencyKey::CART_FINGERPRINT_META_KEY ), IdempotencyKey::get_cart_fingerprint( $this->cart_controller ) ) ) {
				$error = IdempotencyKey::get_key_reused_error();

				throw new RouteException( esc_html( (string) $error->get_error_code() ), esc_html( $error->get_error_message() ), 409 );
			}

			$this->cart_controller->empty_cart();
		}

		// The response reads the session's customer, so it is built before the session ends.
		$response = $this->get_replayed_order_response( $request );
		$this->discard_cart_session();

		return $response;
	}

	/**
	 * The checkout response of the order an earlier request placed, as that order is now.
	 *
	 * @param \WP_REST_Request $request Request object.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 */
	private function get_replayed_order_response( \WP_REST_Request $request ): \WP_REST_Response {
		$response = $this->prepare_item_for_response(
			(object) array(
				'order'          => $this->replayed_order,
				'payment_result' => new PaymentResult(),
			),
			$request
		);
		$response->header( IdempotencyKey::REPLAYED_HEADER, 'true' );

		return $response;
	}

	/**
	 * Refuse a request that asks for payment to be taken, so a client never takes the order for paid.
	 *
	 * @throws RouteException When the request names a payment method or carries payment data.
	 *
	 * @param \WP_REST_Request $request Request object.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 */
	private function throw_if_payment_requested( \WP_REST_Request $request ): void {
		foreach ( self::PAYMENT_PARAMS as $param ) {
			if ( ! empty( $request[ $param ] ) ) {
				throw new RouteException(
					'woocommerce_pos_checkout_payment_not_supported',
					esc_html__( 'Point of Sale checkout does not take payment. Place the order without a payment method, then pay for it.', 'woocommerce' ),
					400
				);
			}
		}
	}
}
