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
	 * Show a status in memory. The order takes it as a value read from storage, so it sets no completion or payment
	 * date and records no status change.
	 *
	 * @param \WC_Order $order  Order.
	 * @param string    $status Status.
	 */
	private static function preview_status( \WC_Order $order, string $status ): void {
		$order->set_object_read( false );
		$order->set_status( $status );
		$order->set_object_read( true );
	}

	/**
	 * Put the real status back, and forget the status change that a `stage_callback` recorded on the order.
	 *
	 * @param \WC_Order $order  Order.
	 * @param string    $status The status before the preview.
	 * @return string The status that the validators saw, for the real change.
	 */
	private static function end_status_preview( \WC_Order $order, string $status ): string {
		$seen = $order->get_status( 'edit' );
		( function () {
			unset( $this->changes['status'] );
			$this->status_transition = false;
		} )->call( $order );
		self::preview_status( $order, $status );
		return $seen;
	}
}
