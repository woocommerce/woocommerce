<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\POS\StoreApi\Routes;

use Automattic\WooCommerce\Internal\Checkout\PaymentRecovery;
use Automattic\WooCommerce\StoreApi\Exceptions\InvalidCartException;
use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\StoreApi\Utilities\CheckoutTrait;
use Automattic\WooCommerce\StoreApi\Utilities\OrderController;
use Automattic\WooCommerce\StoreApi\Utilities\ProcessCheckoutTrait;
use Automattic\WooCommerce\StoreApi\Utilities\SessionConcurrencyGuard;

defined( 'ABSPATH' ) || exit;

/**
 * Turns the POS cart into an order: `POST /wc/internal/pos/v1/checkout`.
 *
 * The order goes through the same steps as a web checkout, in the shared ProcessCheckoutTrait. No payment
 * is taken: the order is left pending and the app pays for it afterwards, with the order id. The cart
 * session ends with a successful checkout.
 *
 * @since 11.5.0
 * @internal
 */
class Checkout extends AbstractPosRoute {
	use CheckoutTrait;
	use ProcessCheckoutTrait;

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
	 * Place the order and end the cart session, or leave the session as it is and report what went wrong.
	 *
	 * What the web checkout route does around the shared pipeline is done here too: one route instance
	 * handles every request of the process, so the order of an earlier request is dropped first; the
	 * session's order is locked before it is read; a session another request changed is refused; and a
	 * failed checkout saves the order and gives back the coupons and stock it held.
	 *
	 * @throws \Throwable When the checkout fails. The route base turns it into an error response.
	 *
	 * @param \WP_REST_Request $request Request object.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	protected function get_route_post_response( \WP_REST_Request $request ) {
		$this->order = null;

		try {
			$this->throw_if_payment_requested( $request );
			$this->lock_order_or_throw( absint( $this->get_draft_order_id() ) );
			$this->throw_if_persisted_session_changed();

			$response = $this->process_order( $request );
		} catch ( InvalidCartException $error ) {
			$response = $this->get_invalid_cart_error( $error );
		} catch ( \Throwable $error ) {
			$this->clean_up_failed_checkout( $error instanceof RouteException ? (int) $error->getCode() : 500, $error->getMessage() );

			throw $error;
		}

		if ( is_wp_error( $response ) ) {
			$error_data = $response->get_error_data();
			$this->clean_up_failed_checkout( is_array( $error_data ) ? (int) ( $error_data['status'] ?? 500 ) : 500, $response->get_error_message() );

			return $response;
		}

		$this->cart_controller->empty_cart();
		$this->discard_cart_session();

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

	/**
	 * Give this request exclusive use of the session's order, or refuse the request.
	 *
	 * @throws RouteException When another request is using the order.
	 *
	 * @param int $order_id Order id, or 0 when the session has no order yet.
	 */
	private function lock_order_or_throw( int $order_id ): void {
		if ( ! OrderController::lock_order( $order_id ) ) {
			throw new RouteException( 'woocommerce_rest_checkout_order_locked', esc_html( OrderController::get_order_lock_error_message() ), 409 );
		}
	}

	/**
	 * Refuse a session that another request saved after this request loaded it, such as a second tablet on the same cart.
	 *
	 * @throws RouteException When the stored session changed.
	 */
	private function throw_if_persisted_session_changed(): void {
		if ( WC()->session && SessionConcurrencyGuard::has_changed( WC()->session ) ) {
			throw new RouteException(
				'woocommerce_rest_checkout_session_changed',
				esc_html__( 'Your cart changed during checkout. Please review it and try again.', 'woocommerce' ),
				409
			);
		}
	}

	/**
	 * The error of a cart that failed validation, with its status and, for a conflict, the cart.
	 *
	 * @param InvalidCartException $error The validation failure.
	 */
	private function get_invalid_cart_error( InvalidCartException $error ): \WP_Error {
		$status   = (int) $error->getCode();
		$wp_error = $error->getError();
		$data     = array_merge( $error->getAdditionalData(), array( 'status' => $status ) );

		if ( 409 === $status ) {
			$data['cart'] = $this->cart_schema->get_item_response( $this->cart_controller->get_cart_for_response() );
		}

		$wp_error->add_data( $data );

		return $wp_error;
	}

	/**
	 * Leave a failed checkout in a state the next attempt can start from.
	 *
	 * The order is saved as far as it got. Its held stock and coupons are given back, unless something
	 * already moved the order past awaiting payment: then the stock is committed and the coupons are spent.
	 *
	 * @param int    $status  HTTP status the failure is reported with.
	 * @param string $message Message the failure is reported with.
	 */
	private function clean_up_failed_checkout( int $status, string $message ): void {
		if ( $this->order instanceof \WC_Order ) {
			try {
				$this->order->save();
			} catch ( \Throwable $save_error ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- The failure that brought the request here is the one reported.
			}

			$this->forget_draft_order_if_not_saved( $this->order );

			$order = PaymentRecovery::refresh_order( $this->order );

			if ( ! PaymentRecovery::order_moved_past_payment( $order ) ) {
				wc_release_stock_for_order( $order );
				wc_release_coupons_for_order( $order );
			}
		}

		// Closes the step log the shared pipeline opened: kept for an unexpected failure, dropped for a refusal.
		wc_log_order_step(
			'[POS Store API #FAIL] Placing Order failed',
			array(
				'status'  => $status,
				'message' => $message,
			),
			$status < 500
		);
	}
}
