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
	 * Whether an order can only be placed with a billing email.
	 *
	 * @var bool
	 */
	private $billing_email_required;

	/**
	 * Whether the billing and shipping addresses of an order are validated.
	 *
	 * @var bool
	 */
	private $addresses_validated;

	/**
	 * Set the requirements.
	 *
	 * @since 11.6.0
	 *
	 * @param bool $payment_method_required Whether an order that needs payment can only be placed with a payment method.
	 * @param bool $billing_email_required  Whether an order can only be placed with a billing email.
	 * @param bool $addresses_validated     Whether the billing and shipping addresses of an order are validated.
	 */
	public function __construct( bool $payment_method_required = true, bool $billing_email_required = true, bool $addresses_validated = true ) {
		$this->payment_method_required = $payment_method_required;
		$this->billing_email_required  = $billing_email_required;
		$this->addresses_validated     = $addresses_validated;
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

	/**
	 * Whether an order can only be placed with a billing email.
	 *
	 * An email that is given is validated either way.
	 *
	 * @since 11.6.0
	 */
	public function is_billing_email_required(): bool {
		return $this->billing_email_required;
	}

	/**
	 * Whether the billing and shipping addresses of an order are validated.
	 *
	 * @since 11.6.0
	 */
	public function should_validate_addresses(): bool {
		return $this->addresses_validated;
	}
}
