<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\StoreApi\Mocks;

use Automattic\WooCommerce\StoreApi\Routes\V1\Checkout;
use Automattic\WooCommerce\StoreApi\Utilities\CheckoutTrait;
use Automattic\WooCommerce\StoreApi\Utilities\DraftOrderTrait;
use Automattic\WooCommerce\StoreApi\Utilities\ProcessCheckoutTrait;

/**
 * Checkout route that places orders without requiring a payment method.
 *
 * It uses the traits itself, as a route of its own does: their private methods belong to the class that uses
 * them, so only then is this class's is_payment_method_required() the one the shared checkout code calls.
 */
class CheckoutRouteWithoutRequiredPaymentMethod extends Checkout {
	use DraftOrderTrait;
	use CheckoutTrait;
	use ProcessCheckoutTrait;

	/**
	 * The order of the request being handled.
	 *
	 * @var \WC_Order|null
	 */
	private $order = null;

	/**
	 * Place the order with this class's copy of the shared checkout code.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	protected function get_route_post_response( \WP_REST_Request $request ) {
		return $this->process_order( $request );
	}

	/**
	 * Used by the shared checkout code in place of the trait's own method.
	 */
	private function is_payment_method_required(): bool {
		return false;
	}
}
