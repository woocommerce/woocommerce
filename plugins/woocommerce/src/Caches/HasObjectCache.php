<?php
/**
 * HasObjectCache interface file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Caches;

/**
 * An object whose cached copies can be dropped, for example after a database rollback undid its save.
 *
 * @since 11.5.0
 */
interface HasObjectCache {

	/**
	 * Drop the cached copies of the object, so the next read loads it from the database.
	 *
	 * @since 11.5.0
	 */
	public function clean_object_cache(): void;
}
