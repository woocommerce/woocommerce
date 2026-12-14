<?php
/**
 * DataResource class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Abilities\Resources;

defined( 'ABSPATH' ) || exit;

/**
 * For objects that extend WC_Data. Their data store knows which caches belong to them.
 *
 * @since 11.5.0
 */
abstract class DataResource extends AbstractResource {

	/**
	 * Zero while the object is not saved yet.
	 *
	 * @since 11.5.0
	 *
	 * @param \WC_Data $subject An object of the resource.
	 * @return int
	 */
	public function get_object_id( $subject ): int {
		return $subject->get_id();
	}

	/**
	 * The `get_type()` of the object, such as `simple` or `shop_order`.
	 *
	 * @since 11.5.0
	 *
	 * @param \WC_Data $subject An object of the resource.
	 * @return string
	 */
	public function get_object_type( $subject ): string {
		return (string) $subject->get_type();
	}

	/**
	 * A data store without clean_object_cache() leaves only the meta cache dropped.
	 *
	 * @since 11.5.0
	 *
	 * @param \WC_Data $subject An object of the resource.
	 * @return void
	 */
	public function clean_cache( $subject ): void {
		$data_store = $subject->get_data_store();
		if ( $data_store instanceof \WC_Data_Store && $data_store->has_callable( 'clean_object_cache' ) ) {
			$data_store->clean_object_cache( $subject );
			return;
		}
		$subject->delete_meta_cache();
	}
}
