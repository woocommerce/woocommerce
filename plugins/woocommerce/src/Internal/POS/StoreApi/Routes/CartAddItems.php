<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\POS\StoreApi\Routes;

use Automattic\WooCommerce\Internal\Checkout\PaymentRecovery;
use Automattic\WooCommerce\Internal\POS\StoreApi\CartFees;
use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\StoreApi\Utilities\AddItemToCartTrait;

defined( 'ABSPATH' ) || exit;

/**
 * Adds several items to the POS cart in one request: `POST /wc/internal/pos/v1/cart/add-items`.
 *
 * Each item goes through the same steps as the web add-item route. Either every item is added or
 * the cart is left as it was, and totals are calculated once for the whole request. With `replace`
 * the items become the whole cart: what the cart held before, coupons and fees included, is dropped.
 *
 * @since 11.6.0
 * @internal
 */
class CartAddItems extends AbstractPosRoute {
	use AddItemToCartTrait;

	/**
	 * The route identifier.
	 *
	 * @var string
	 */
	const IDENTIFIER = 'pos-cart-add-items';

	/**
	 * Session values that emptying the cart clears, and that a refused `replace` puts back.
	 */
	private const SESSION_KEYS_CLEARED_WITH_CART = array(
		'order_awaiting_payment',
		PaymentRecovery::ORDER_SENT_TO_GATEWAY,
		PaymentRecovery::CART_SENT_TO_GATEWAY,
		'store_api_draft_order',
	);

	/**
	 * Get the path of this REST route.
	 *
	 * @since 11.6.0
	 *
	 * @return string
	 */
	public function get_path() {
		return '/cart/add-items';
	}

	/**
	 * Get method arguments for this REST route.
	 *
	 * @since 11.6.0
	 *
	 * @return array<int|string, mixed> An array of endpoints.
	 */
	public function get_args() {
		return array(
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'get_response' ),
				'permission_callback' => array( $this, 'check_permission' ),
				'args'                => array(
					'replace' => array(
						'description' => __( 'Whether the items replace the cart. When true, the items, coupons and fees the cart holds are removed before the items are added. A request that fails leaves the cart as it was.', 'woocommerce' ),
						'type'        => 'boolean',
						'default'     => false,
					),
					'items'   => array(
						'description' => __( 'The items to add to the cart, in order.', 'woocommerce' ),
						'type'        => 'array',
						'required'    => true,
						'minItems'    => 1,
						'items'       => array(
							'type'       => 'object',
							'properties' => array(
								'id'        => array(
									'description' => __( 'The cart item product or variation ID.', 'woocommerce' ),
									'type'        => 'integer',
									'required'    => true,
									'minimum'     => 1,
								),
								'quantity'  => array(
									'description' => __( 'Quantity of this item to add to the cart.', 'woocommerce' ),
									'type'        => 'number',
								),
								'variation' => array(
									'description' => __( 'Chosen attributes (for variations).', 'woocommerce' ),
									'type'        => 'array',
									'items'       => array(
										'type'       => 'object',
										'properties' => array(
											'attribute' => array(
												'description' => __( 'Variation attribute name.', 'woocommerce' ),
												'type' => 'string',
											),
											'value'     => array(
												'description' => __( 'Variation attribute value.', 'woocommerce' ),
												'type' => 'string',
											),
										),
									),
								),
							),
						),
					),
				),
			),
			'schema' => array( $this->schema, 'get_public_item_schema' ),
		);
	}

	/**
	 * Add the items and return the cart, or leave the cart as it was and report what happened to each item.
	 *
	 * @since 11.6.0
	 *
	 * @throws RouteException When an item could not be added. Its data lists a result for each item.
	 * @throws \Throwable When adding an item fails unexpectedly.
	 *
	 * @param \WP_REST_Request $request Request object.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return \WP_REST_Response
	 */
	protected function get_route_post_response( \WP_REST_Request $request ) {
		$cart             = $this->cart_controller->get_cart_instance();
		$restore_cart     = $this->get_cart_restorer( $cart );
		$results          = array();
		$first_error      = null;
		$per_item_totals  = array( $cart, 'calculate_totals' );
		$totals_suspended = remove_action( 'woocommerce_add_to_cart', $per_item_totals, 20 );

		try {
			if ( true === $request['replace'] ) {
				$cart->empty_cart();
			}

			foreach ( array_values( (array) $request['items'] ) as $index => $item ) {
				$result = array(
					'index'   => $index,
					'id'      => (int) ( $item['id'] ?? 0 ),
					'success' => true,
				);

				try {
					$this->add_item_to_cart_from_request( $this->get_item_request( $request, (array) $item ) );
				} catch ( RouteException $error ) {
					$first_error       = $first_error ?? $error;
					$result['success'] = false;
					$result['code']    = $error->getErrorCode();
					$result['message'] = $error->getMessage();
				}

				$results[] = $result;
			}
		} catch ( \Throwable $error ) {
			$restore_cart();

			throw $error;
		} finally {
			if ( $totals_suspended ) {
				add_action( 'woocommerce_add_to_cart', $per_item_totals, 20, 0 );
			}
		}

		if ( null !== $first_error ) {
			$restore_cart();

			throw new RouteException(
				'woocommerce_pos_cart_add_items_failed',
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Already escaped by the code that raised it.
				$first_error->getMessage(),
				400,
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Becomes JSON response data.
				array( 'items' => $results )
			);
		}

		$response = rest_ensure_response( $this->schema->get_item_response( $this->cart_controller->calculate_totals() ) );
		$response->set_status( 201 );

		return $response;
	}

	/**
	 * Remember the cart as it is now, and return the callback that puts it back.
	 *
	 * @param \WC_Cart $cart The cart of the request.
	 * @return callable(): void
	 */
	private function get_cart_restorer( \WC_Cart $cart ): callable {
		$contents = $cart->get_cart_contents();
		$removed  = $cart->get_removed_cart_contents();
		$coupons  = $cart->get_applied_coupons();
		$fees     = CartFees::get_stored();
		$session  = array();

		foreach ( self::SESSION_KEYS_CLEARED_WITH_CART as $key ) {
			$session[ $key ] = WC()->session->get( $key, null );
		}

		return function () use ( $cart, $contents, $removed, $coupons, $fees, $session ): void {
			$cart->set_cart_contents( $contents );
			$cart->set_removed_cart_contents( $removed );
			$cart->set_applied_coupons( $coupons );
			CartFees::restore_stored( $fees );

			foreach ( $session as $key => $value ) {
				WC()->session->set( $key, $value );
			}

			$this->cart_controller->calculate_totals();
		};
	}

	/**
	 * Build the request the shared add-item code reads one item from.
	 *
	 * Extensions read their own item data from it in the `woocommerce_store_api_add_to_cart_data` filter.
	 *
	 * @param \WP_REST_Request     $request The route's request.
	 * @param array<string, mixed> $item    One entry of its `items`.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 * @phpstan-return \WP_REST_Request<array<string, mixed>>
	 *
	 * @return \WP_REST_Request
	 */
	private function get_item_request( \WP_REST_Request $request, array $item ): \WP_REST_Request {
		$item_request = new \WP_REST_Request( $request->get_method(), $request->get_route() );
		$item_request->set_headers( $request->get_headers() );
		$item_request->set_body_params( $item );

		return $item_request;
	}
}
