<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\StoreApi;

/**
 * What a Store API checkout route requires of an order before it is placed.
 *
 * The defaults are the requirements of the web checkout.
 *
 * @internal For use by WooCommerce core only. It can change or be removed without notice.
 * @since 11.6.0
 */
final class CheckoutRequirements {

	/**
	 * Whether an order that needs payment can only be placed with a payment method.
	 *
	 * @var bool
	 */
	private $payment_method_required;

	/**
	 * Set the requirements.
	 *
	 * @since 11.6.0
	 *
	 * @param bool $payment_method_required Whether an order that needs payment can only be placed with a payment method.
	 */
	public function __construct( bool $payment_method_required = true ) {
		$this->payment_method_required = $payment_method_required;
	}

	/**
	 * Whether an order that needs payment can only be placed with a payment method.
	 *
	 * When it is not required, an order without one is placed as pending and is paid for separately.
	 *
	 * @since 11.6.0
	 */
	public function is_payment_method_required(): bool {
		return $this->payment_method_required;
	}
}
