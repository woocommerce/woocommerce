<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\StoreApi\Utilities;

/**
 * The requirements of the web checkout.
 *
 * @internal For use by WooCommerce core only. It can change or be removed without notice.
 * @since 11.6.0
 */
final class DefaultCheckoutRequirements implements CheckoutRequirements {

	/**
	 * Whether an order that needs payment can only be placed with a payment method.
	 *
	 * @since 11.6.0
	 */
	public function is_payment_method_required(): bool {
		return true;
	}
}
