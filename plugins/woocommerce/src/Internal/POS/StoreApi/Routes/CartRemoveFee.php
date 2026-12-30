<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\POS\StoreApi\Routes;

use Automattic\WooCommerce\Internal\POS\StoreApi\CartFees;
use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;

defined( 'ABSPATH' ) || exit;

/**
 * Removes a custom amount from the POS cart: `POST /wc/internal/pos/v1/cart/remove-fee`.
 *
 * The fee is named by the id the client gave it in the add-fee request.
 *
 * @since 11.6.0
 * @internal
 */
class CartRemoveFee extends AbstractPosRoute {

	/**
	 * The route identifier.
	 *
	 * @var string
	 */
	const IDENTIFIER = 'pos-cart-remove-fee';

	/**
	 * Get the path of this REST route.
	 *
	 * @since 11.6.0
	 *
	 * @return string
	 */
	public function get_path() {
		return '/cart/remove-fee';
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
					'id' => array(
						'description' => __( 'Identifier the client generated for the fee.', 'woocommerce' ),
						'type'        => 'string',
						'required'    => true,
					),
				),
			),
			'schema' => array( $this->schema, 'get_public_item_schema' ),
		);
	}

	/**
	 * Take the fee out of the cart session and return the cart.
	 *
	 * @since 11.6.0
	 *
	 * @throws RouteException When the cart has no fee with the id.
	 *
	 * @param \WP_REST_Request $request Request object.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return \WP_REST_Response
	 */
	protected function get_route_post_response( \WP_REST_Request $request ) {
		if ( ! CartFees::remove_fee( (string) $request['id'] ) ) {
			throw new RouteException( 'woocommerce_pos_cart_fee_invalid_id', esc_html__( 'Fee cannot be removed because it is not in the cart.', 'woocommerce' ), 409 );
		}

		return rest_ensure_response( $this->schema->get_item_response( $this->cart_controller->calculate_totals() ) );
	}
}
