<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\POS\StoreApi;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\StoreApi\Utilities\OrderController;

defined( 'ABSPATH' ) || exit;

/**
 * The order checks of the POS checkout route, where they differ from the web ones. For that route only.
 *
 * The address override would also apply to the parent's methods for an existing order, which POS does not call.
 *
 * @since 11.6.0
 * @internal
 */
final class PosOrderController extends OrderController {

	/**
	 * Validates the billing email, which may be missing unless the order has a downloadable product.
	 *
	 * Download links go to the billing email. An email that is given is always validated.
	 *
	 * @since 11.6.0
	 *
	 * @throws RouteException When the email is required and missing, or is not valid.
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
	 * @since 11.6.0
	 *
	 * @param \WC_Order $order          Order object.
	 * @param bool      $needs_shipping Whether the order needs shipping.
	 */
	protected function validate_addresses( \WC_Order $order, bool $needs_shipping ): void {
	}

	/**
	 * Whether the order has a downloadable product.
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
