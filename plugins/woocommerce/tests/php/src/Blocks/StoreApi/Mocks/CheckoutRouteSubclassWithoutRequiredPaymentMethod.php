<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\StoreApi\Mocks;

use Automattic\WooCommerce\StoreApi\Routes\V1\Checkout;

/**
 * Checkout route that extends the web one and tries to place orders without a payment method.
 */
class CheckoutRouteSubclassWithoutRequiredPaymentMethod extends Checkout {

	/**
	 * Has the name of the web route's private method, which the web route's code must keep calling.
	 */
	protected function is_payment_method_required(): bool {
		return false;
	}
}
