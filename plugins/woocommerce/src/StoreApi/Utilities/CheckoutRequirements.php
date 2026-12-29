<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\StoreApi\Utilities;

/**
 * What a checkout route requires of an order before it is placed.
 *
 * @internal For use by WooCommerce core only. It can change or be removed without notice.
 * @since 11.5.0
 */
interface CheckoutRequirements {

	/**
	 * Whether an order that needs payment can only be placed with a payment method.
	 *
	 * When it is not required, an order without one is placed as pending and is paid for separately.
	 *
	 * @since 11.5.0
	 */
	public function is_payment_method_required(): bool;

	/**
	 * Whether the order can only be placed with a billing email. An email that is given is always validated.
	 *
	 * @since 11.5.0
	 *
	 * @param \WC_Order $order Order being placed.
	 */
	public function is_billing_email_required( \WC_Order $order ): bool;

	/**
	 * Whether the billing and shipping address of the order are validated.
	 *
	 * @since 11.5.0
	 */
	public function should_validate_addresses(): bool;
}
