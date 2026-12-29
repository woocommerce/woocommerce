<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\POS\StoreApi;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\StoreApi\Utilities\OrderController;

defined( 'ABSPATH' ) || exit;

/**
 * The order checks of a POS checkout, where they differ from the web ones.
 *
 * A customer at the counter may give no email and no address. Used by the POS checkout route only.
 *
 * @since 11.5.0
 * @internal
 */
class PosOrderController extends OrderController {

	/**
	 * Validates the billing email, which is required only when the order has a downloadable product.
	 *
	 * Download links go to the billing email. An email that is given is always validated.
	 *
	 * @since 11.5.0
	 *
	 * @throws RouteException Exception if invalid data is detected.
	 * @param \WC_Order $order Order object.
	 */
	protected function validate_email( \WC_Order $order ): void {
		if ( '' === $order->get_billing_email() && ! $this->has_downloadable_product( $order ) ) {
			return;
		}

		parent::validate_email( $order );
	}

	/**
	 * Skips the address checks: a POS order is handed over at the counter and may have no address.
	 *
	 * @since 11.5.0
	 *
	 * @param \WC_Order $order Order object.
	 * @param bool      $needs_shipping Whether the order needs shipping.
	 */
	protected function validate_addresses( \WC_Order $order, bool $needs_shipping ): void {
	}

	/**
	 * Whether the order sells a downloadable product.
	 *
	 * @param \WC_Order $order Order object.
	 */
	private function has_downloadable_product( \WC_Order $order ): bool {
		foreach ( $order->get_items() as $item ) {
			$product = $item instanceof \WC_Order_Item_Product ? $item->get_product() : null;

			if ( $product instanceof \WC_Product && $product->is_downloadable() ) {
				return true;
			}
		}

		return false;
	}
}
