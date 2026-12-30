<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\POS\StoreApi\Routes;

use Automattic\WooCommerce\Internal\StoreApi\CheckoutRequirements;
use Automattic\WooCommerce\StoreApi\Exceptions\InvalidCartException;
use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\StoreApi\Utilities\CheckoutTrait;
use Automattic\WooCommerce\StoreApi\Utilities\OrderController;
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
 * The order belongs to a guest unless the request names a `customer_id`. The handler still runs as a guest:
 * the customer is only written on the order, and the customer's account is never changed.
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
	 * What the request being handled requires of its order. Null until the request's cart has been looked at.
	 *
	 * @var CheckoutRequirements|null
	 */
	private ?CheckoutRequirements $checkout_requirements = null;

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
	 * The body of the web checkout route, with the billing address optional, without the parameters for
	 * taking payment and creating an account, and with the customer the order is for.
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

		$args['customer_id'] = array(
			'description'       => __( 'User ID of the customer the order is for. Leave out, or send 0, for a guest order.', 'woocommerce' ),
			'type'              => 'integer',
			'minimum'           => 0,
			'default'           => 0,
			'sanitize_callback' => 'absint',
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
		$this->set_checkout_requirements_from_cart();

		try {
			$this->throw_if_payment_requested( $request );
			$this->throw_if_customer_unknown( $request );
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

	/**
	 * Refuse a customer that is not a user of this site.
	 *
	 * @throws RouteException When the request names a customer that does not exist.
	 *
	 * @param \WP_REST_Request $request Request object.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 */
	private function throw_if_customer_unknown( \WP_REST_Request $request ): void {
		$customer_id = absint( $request['customer_id'] );

		if ( 0 === $customer_id ) {
			return;
		}

		if ( false === get_userdata( $customer_id ) || ( is_multisite() && ! is_user_member_of_blog( $customer_id ) ) ) {
			throw new RouteException(
				'woocommerce_pos_checkout_invalid_customer',
				esc_html__( 'The customer does not exist.', 'woocommerce' ),
				400
			);
		}
	}

	/**
	 * Decide what this request's order must have, and give the answer to the order controller.
	 *
	 * A POS order is paid for after checkout and handed over at the counter, so it needs no payment method and
	 * no address. It needs a billing email only for a downloadable product, whose download links go to that email.
	 * The cart answers that, because the order is built from it later in the request.
	 *
	 * @since 11.6.0
	 */
	private function set_checkout_requirements_from_cart(): void {
		$this->checkout_requirements = new CheckoutRequirements( false, $this->cart_has_downloadable_product(), false );
		$this->order_controller      = new OrderController( $this->checkout_requirements );
	}

	/**
	 * Whether the cart of the request holds a downloadable product.
	 *
	 * @since 11.6.0
	 */
	private function cart_has_downloadable_product(): bool {
		foreach ( $this->cart_controller->get_cart_instance()->get_cart() as $cart_item ) {
			$product = $cart_item['data'] ?? null;

			if ( $product instanceof \WC_Product && $product->is_downloadable() ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The requirements of the request being handled. Used by the shared checkout code in place of the trait's own method.
	 *
	 * Before a request has set them, they are the web checkout's.
	 */
	private function get_checkout_requirements(): CheckoutRequirements {
		return $this->checkout_requirements ?? new CheckoutRequirements();
	}

	/**
	 * Put the customer the request names on the order. Used by the shared checkout code in place of the trait's own step.
	 *
	 * The web step creates an account when the store asks for one and copies the order's addresses to the
	 * customer's account. A POS sale does neither: the cashier's entries are for this order only.
	 *
	 * @param \WP_REST_Request $request Request object.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 */
	private function process_customer( \WP_REST_Request $request ): void {
		$order       = $this->get_order_or_throw();
		$customer_id = absint( $request['customer_id'] );

		// The shared code gave the order the current user, a guest. A reused order may carry the customer of an earlier attempt.
		$order->set_customer_id( $customer_id );

		if ( $customer_id > 0 ) {
			$this->fill_billing_from_customer( $order, new \WC_Customer( $customer_id ), $request );
		}
	}

	/**
	 * Give the order the customer's saved billing details where the request gave none.
	 *
	 * The address is taken as a whole: a request with any billing field besides the email keeps its own
	 * address. The email is decided on its own, and falls back to the email of the account.
	 *
	 * @param \WC_Order        $order    Order being placed.
	 * @param \WC_Customer     $customer The customer, read from the account. Never saved.
	 * @param \WP_REST_Request $request  Request object.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 */
	private function fill_billing_from_customer( \WC_Order $order, \WC_Customer $customer, \WP_REST_Request $request ): void {
		$posted = array_filter(
			(array) ( $request['billing_address'] ?? array() ),
			static fn( $value ) => is_scalar( $value ) && '' !== trim( (string) $value )
		);
		$email  = $posted['email'] ?? '';
		unset( $posted['email'] );

		if ( array() === $posted ) {
			$saved = array_merge(
				$customer->get_billing(),
				array(
					'first_name' => $customer->get_billing_first_name() ? $customer->get_billing_first_name() : $customer->get_first_name(),
					'last_name'  => $customer->get_billing_last_name() ? $customer->get_billing_last_name() : $customer->get_last_name(),
				)
			);
			unset( $saved['email'] );

			foreach ( $saved as $key => $value ) {
				$setter = "set_billing_{$key}";

				if ( is_callable( array( $order, $setter ) ) ) {
					$order->$setter( $value );
				}
			}
		}

		if ( '' === $email ) {
			$saved_email = $customer->get_billing_email() ? $customer->get_billing_email() : $customer->get_email();

			if ( is_email( $saved_email ) ) {
				$order->set_billing_email( $saved_email );
			}
		}
	}
}
