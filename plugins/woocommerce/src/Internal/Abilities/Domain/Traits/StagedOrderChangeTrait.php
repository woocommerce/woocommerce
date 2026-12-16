<?php
/**
 * Staged order change trait file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain\Traits;

use Automattic\WooCommerce\Internal\Abilities\StagedOrdersCompatibility;

defined( 'ABSPATH' ) || exit;

/**
 * For the abilities that stage an order change in memory: refuse the change while an active extension has not
 * declared staged_orders, mark the order as staged while change() and the validators run, so it fires the staged
 * order hooks, and hold its status transition and payment work until the change is final.
 */
trait StagedOrderChangeTrait {

	/**
	 * Refuse the change while an active extension has not declared staged_orders, or mark the order as staged.
	 *
	 * @param object $subject The order.
	 * @return \WP_Error|null
	 */
	protected function before_change( $subject ): ?\WP_Error {
		if ( ! $subject instanceof \WC_Abstract_Order ) {
			return null;
		}
		$refusal = wc_get_container()->get( StagedOrdersCompatibility::class )->get_refusal();
		if ( null !== $refusal ) {
			return $refusal;
		}
		$subject->set_staged( true );
		return null;
	}

	/**
	 * Remove the staged mark, so the save fires the usual order hooks.
	 *
	 * @param object $subject The order.
	 */
	protected function after_change( $subject ): void {
		if ( $subject instanceof \WC_Abstract_Order ) {
			$subject->set_staged( false );
		}
	}

	/**
	 * Hold the status transition and the work that stage methods left for after the save until the change is final.
	 *
	 * @param object $subject The order.
	 */
	protected function before_save( $subject ): void {
		if ( $subject instanceof \WC_Order ) {
			$subject->hold_save_work();
		}
	}

	/**
	 * Run the held status transition and work when the write was kept, so a change that a callback refuses and the
	 * transaction rolls back sends no status email and fires no status or payment hook. Drop them otherwise.
	 *
	 * @param object $subject The order.
	 * @param bool   $kept    Whether the write was kept.
	 */
	protected function finish_change( $subject, bool $kept ): void {
		if ( $subject instanceof \WC_Order ) {
			$subject->release_save_work( $kept );
		}
	}
}
