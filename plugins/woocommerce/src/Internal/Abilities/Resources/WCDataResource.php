<?php
/**
 * WCDataResource class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Resources;

defined( 'ABSPATH' ) || exit;

/**
 * A Core resource whose objects are WC_Data objects.
 *
 * @internal
 *
 * @since 11.5.0
 */
abstract class WCDataResource extends AbstractResource {

	/**
	 * The ID of the object.
	 *
	 * @param \WC_Data $subject The object.
	 * @return int
	 */
	public static function get_object_id( $subject ): int {
		return $subject->get_id();
	}

	/**
	 * The type of the object.
	 *
	 * @param \WC_Product|\WC_Abstract_Order|\WC_Order_Item $subject The object.
	 * @return string
	 */
	public static function get_object_type( $subject ): string {
		return $subject->get_type();
	}

	/**
	 * Drop the caches of the object through its data store. A data store without `clean_object_cache()` leaves
	 * only the meta cache dropped.
	 *
	 * @param \WC_Data $subject The object.
	 * @param int      $id      The ID of the object.
	 * @return void
	 */
	public static function clean_cache( $subject, int $id ): void {
		$data_store = $subject->get_data_store();
		if ( $data_store instanceof \WC_Data_Store && $data_store->has_callable( 'clean_object_cache' ) ) {
			$data_store->clean_object_cache( $subject );
			return;
		}
		$subject->delete_meta_cache();
	}
}
