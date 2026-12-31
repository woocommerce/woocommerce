<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\POS\StoreApi;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\StoreApi\Utilities\OrderController;

defined( 'ABSPATH' ) || exit;

/**
 * The order checks of the POS checkout route, where they differ from the web ones, and the customer of its order. For that route only.
 *
 * The address override would also apply to the parent's methods for an existing order, which POS does not call.
 *
 * @since 11.6.0
 * @internal
 */
final class PosOrderController extends OrderController {

	/**
	 * User ID of the customer the order being placed is for. 0 for a guest.
	 *
	 * @var int
	 */
	private int $customer_id = 0;

	/**
	 * Name the customer of the order this request places. The route calls it on every request, before the order is created.
	 *
	 * @since 11.6.0
	 *
	 * @param int $customer_id User ID of the customer, 0 for a guest.
	 */
	public function set_customer_id( int $customer_id ): void {
		$this->customer_id = $customer_id;
	}

	/**
	 * Updates the order from the cart, then gives it the customer of the request in place of the current user.
	 *
	 * A new order is marked as a POS order before the parent saves it for the first time. The operator is
	 * written on every call, as a retry by another operator reuses the order. The handler runs as a guest, so the
	 * parent leaves the order without a customer: it is set here, before the checkout hooks get the order.
	 *
	 * @since 11.6.0
	 *
	 * @param \WC_Order $order         The order object to update.
	 * @param boolean   $update_totals Whether to update totals or not.
	 */
	public function update_order_from_cart( \WC_Order $order, $update_totals = true ): void {
		if ( 0 === $order->get_id() ) {
			$order->set_created_via( Policies::POS_CREATED_VIA );
		}

		$order->update_meta_data( OperatorSwap::ORDER_META_KEY, (string) OperatorSwap::get_operator_id() );

		parent::update_order_from_cart( $order, $update_totals );

		$order->set_customer_id( $this->customer_id );
	}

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
	 * Skips the limit per customer for a guest without an email: there is nobody to count the uses of.
	 *
	 * The parent would look the empty email up and count the uses of unrelated accounts and guests.
	 *
	 * @since 11.6.0
	 *
	 * @throws \Exception When the customer has used the coupon as often as it allows.
	 * @param \WC_Coupon $coupon Coupon object applied to the cart.
	 * @param \WC_Order  $order  Order object.
	 */
	protected function validate_coupon_usage_limit( \WC_Coupon $coupon, \WC_Order $order ): void {
		if ( 0 === $order->get_customer_id() && '' === $order->get_billing_email() ) {
			return;
		}

		parent::validate_coupon_usage_limit( $coupon, $order );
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
