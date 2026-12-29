<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\POS\StoreApi\Routes;

use Automattic\WooCommerce\StoreApi\Exceptions\InvalidCartException;
use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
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
}
