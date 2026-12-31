<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\POS\StoreApi\Routes;

use Automattic\WooCommerce\Internal\POS\StoreApi\CartFees;
use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;

defined( 'ABSPATH' ) || exit;

/**
 * Adds a custom amount to the POS cart as a fee: `POST /wc/internal/pos/v1/cart/add-fee`.
 *
 * The client generates the fee id, so sending the same fee again replaces it instead of adding a second one.
 *
 * @since 11.6.0
 * @internal
 */
class CartAddFee extends AbstractPosRoute {

	/**
	 * The route identifier.
	 *
	 * @var string
	 */
	const IDENTIFIER = 'pos-cart-add-fee';

	/**
	 * Get the path of this REST route.
	 *
	 * @since 11.6.0
	 *
	 * @return string
	 */
	public function get_path() {
		return '/cart/add-fee';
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
					'id'        => array(
						'description' => __( 'Identifier the client generated for the fee. A fee sent again with the same identifier replaces the earlier one.', 'woocommerce' ),
						'type'        => 'string',
						'required'    => true,
						// WC_Cart_Fees takes the id "0" for no id and generates another one.
						'pattern'     => '^(?!0$)[A-Za-z0-9_-]{1,64}$',
					),
					'name'      => array(
						'description' => __( 'Fee name.', 'woocommerce' ),
						'type'        => 'string',
						'required'    => true,
						'maxLength'   => 200,
					),
					'amount'    => array(
						'description' => __( 'Fee amount before tax, more than zero, as a string of digits in the smallest unit of the store currency.', 'woocommerce' ),
						'type'        => 'string',
						'required'    => true,
						'pattern'     => '^[1-9][0-9]{0,11}$',
					),
					'taxable'   => array(
						'description' => __( 'Whether tax is added to the fee.', 'woocommerce' ),
						'type'        => 'boolean',
						'default'     => false,
					),
					'tax_class' => array(
						'description' => __( 'Tax class of a taxable fee. Empty for the standard class.', 'woocommerce' ),
						'type'        => 'string',
						'default'     => '',
					),
				),
			),
			'schema' => array( $this->schema, 'get_public_item_schema' ),
		);
	}

	/**
	 * Store the fee in the cart session and return the cart.
	 *
	 * @since 11.6.0
	 *
	 * @throws RouteException When the name is empty or the tax class does not exist.
	 *
	 * @param \WP_REST_Request $request Request object.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return \WP_REST_Response
	 */
	protected function get_route_post_response( \WP_REST_Request $request ) {
		$name      = sanitize_text_field( (string) $request['name'] );
		$tax_class = (string) $request['tax_class'];

		if ( '' === $name ) {
			throw new RouteException( 'woocommerce_pos_cart_fee_invalid_name', esc_html__( 'The fee needs a name.', 'woocommerce' ), 400 );
		}

		if ( '' !== $tax_class && ! in_array( $tax_class, \WC_Tax::get_tax_class_slugs(), true ) ) {
			throw new RouteException( 'woocommerce_pos_cart_fee_invalid_tax_class', esc_html__( 'The tax class of the fee does not exist.', 'woocommerce' ), 400 );
		}

		CartFees::set_fee( (string) $request['id'], $name, (int) $request['amount'], true === $request['taxable'], $tax_class );

		return rest_ensure_response( $this->schema->get_item_response( $this->cart_controller->calculate_totals() ) );
	}
}
