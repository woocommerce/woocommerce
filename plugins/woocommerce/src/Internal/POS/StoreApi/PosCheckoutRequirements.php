<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\POS\StoreApi;

use Automattic\WooCommerce\StoreApi\Utilities\CheckoutRequirements;

defined( 'ABSPATH' ) || exit;

/**
 * The requirements of a POS checkout, where the customer is at the counter.
 *
 * @since 11.5.0
 * @internal
 */
final class PosCheckoutRequirements implements CheckoutRequirements {

	/**
	 * A POS order is paid for after checkout, at the counter.
	 *
	 * @since 11.5.0
	 */
	public function is_payment_method_required(): bool {
		return false;
	}

	/**
	 * A billing email is required only for a downloadable product, whose download links go to that email.
	 *
	 * @since 11.5.0
	 *
	 * @param \WC_Order $order Order being placed.
	 */
	public function is_billing_email_required( \WC_Order $order ): bool {
		foreach ( $order->get_items() as $item ) {
			$product = $item instanceof \WC_Order_Item_Product ? $item->get_product() : null;

			if ( $product instanceof \WC_Product && $product->is_downloadable() ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * A POS order is handed over at the counter and may have no address.
	 *
	 * @since 11.5.0
	 */
	public function should_validate_addresses(): bool {
		return false;
	}
}
