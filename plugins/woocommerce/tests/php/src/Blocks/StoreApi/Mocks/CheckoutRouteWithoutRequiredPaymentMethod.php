<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\StoreApi\Mocks;

use Automattic\WooCommerce\StoreApi\Routes\V1\Checkout;
use Automattic\WooCommerce\StoreApi\Utilities\CheckoutRequirements;
use Automattic\WooCommerce\StoreApi\Utilities\CheckoutTrait;
use Automattic\WooCommerce\StoreApi\Utilities\DraftOrderTrait;
use Automattic\WooCommerce\StoreApi\Utilities\ProcessCheckoutTrait;

/**
 * Checkout route that places orders with its own requirements, which do not include a payment method.
 *
 * The private methods of the traits belong to the class that uses them, so this class uses the traits itself for
 * its own get_checkout_requirements() to be the one they call.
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
	 * What this route requires of an order before it is placed.
	 */
	private function get_checkout_requirements(): CheckoutRequirements {
		return new class() implements CheckoutRequirements {
			/**
			 * Whether an order that needs payment can only be placed with a payment method.
			 */
			public function is_payment_method_required(): bool {
				return false;
			}
		};
	}
}
