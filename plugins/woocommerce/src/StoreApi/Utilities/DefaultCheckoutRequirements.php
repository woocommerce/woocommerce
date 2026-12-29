<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\StoreApi\Utilities;

/**
 * The requirements of the web checkout: a payment method, a billing email and valid addresses.
 *
 * @internal For use by WooCommerce core only. It can change or be removed without notice.
 * @since 11.5.0
 */
final class DefaultCheckoutRequirements implements CheckoutRequirements {

	/**
	 * Whether an order that needs payment can only be placed with a payment method.
	 *
	 * @since 11.5.0
	 */
	public function is_payment_method_required(): bool {
		return true;
	}

	/**
	 * Whether the order can only be placed with a billing email.
	 *
	 * @since 11.5.0
	 *
	 * @param \WC_Order $order Order being placed.
	 */
	public function is_billing_email_required( \WC_Order $order ): bool {
		return true;
	}

	/**
	 * Whether the billing and shipping address of the order are validated.
	 *
	 * @since 11.5.0
	 */
	public function should_validate_addresses(): bool {
		return true;
	}
}
