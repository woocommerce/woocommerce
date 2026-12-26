<?php
/**
 * OrderStatusPreviewTrait trait file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain\Traits;

defined( 'ABSPATH' ) || exit;

/**
 * Shows the extension fields and the validators the status that an order will have, before its status changes.
 */
trait OrderStatusPreviewTrait {

	/**
	 * Show a status in memory, as a change that is not saved. The old status stays in `get_base_data()`, so a rule can check
	 * both. Unlike WC_Order::set_status(), it sets no completion or payment date and records no transition for the status hooks.
	 *
	 * @param \WC_Order $order  Order.
	 * @param string    $status Status.
	 */
	private static function preview_status( \WC_Order $order, string $status ): void {
		( function () use ( $status ): void {
			$this->changes['status'] = $status;
		} )->call( $order );
	}

	/**
	 * Drop the preview, and the transition that a `stage_callback` recorded on the order, so the order has its old status again.
	 *
	 * @param \WC_Order $order Order.
	 * @return string The status that the validators saw, for the real change.
	 */
	private static function end_status_preview( \WC_Order $order ): string {
		$seen = $order->get_status( 'edit' );
		( function (): void {
			unset( $this->changes['status'] );
			$this->status_transition = false;
		} )->call( $order );
		return $seen;
	}

	/**
	 * Change the status with WC_Order::update_status(). The order's own rules run, and the order is saved.
	 *
	 * @param \WC_Order $order  Order.
	 * @param string    $status New status, without the wc- prefix.
	 * @param string    $note   Status change note.
	 * @param bool      $manual Whether the call asked for the status, so the order note names the user.
	 * @return null|\WP_Error
	 */
	private static function update_status( \WC_Order $order, string $status, string $note = '', bool $manual = false ): ?\WP_Error {
		try {
			$updated = $order->update_status( $status, $note, $manual );
		} catch ( \Exception $e ) {
			return new \WP_Error(
				'woocommerce_order_status_update_failed',
				$e->getMessage(),
				array( 'status' => 400 )
			);
		}

		if ( ! $updated ) {
			return new \WP_Error(
				'woocommerce_order_status_update_failed',
				__( 'Failed to update order status.', 'woocommerce' ),
				array( 'status' => 500 )
			);
		}

		return null;
	}
}
