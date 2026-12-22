<?php
/**
 * TaxClassResource class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Resources;

use Automattic\WooCommerce\Enums\ExtensibleAbilitiesResource;

defined( 'ABSPATH' ) || exit;

/**
 * The `tax_class` resource: tax classes as WC_Tax::get_tax_rate_classes() returns them. The standard class is
 * not stored, so it has no ID and is not part of the resource.
 *
 * @internal
 *
 * @since 11.5.0
 */
final class TaxClassResource extends AbstractResource {

	/**
	 * Slug of the resource.
	 *
	 * @return ExtensibleAbilitiesResource::*
	 */
	protected static function get_name(): string {
		return ExtensibleAbilitiesResource::TAX_CLASS;
	}

	/**
	 * The tax class ID.
	 *
	 * @param \stdClass $subject The tax class.
	 * @return int
	 */
	public static function get_object_id( $subject ): int {
		return (int) $subject->tax_rate_class_id;
	}

	/**
	 * Always `tax_class`.
	 *
	 * @param \stdClass $subject The tax class.
	 * @return string
	 */
	public static function get_object_type( $subject ): string {
		unset( $subject );
		return ExtensibleAbilitiesResource::TAX_CLASS;
	}

	/**
	 * Drop the cached tax classes and the rates found for them.
	 *
	 * @param \stdClass $subject The tax class.
	 * @param int       $id      The tax class ID.
	 * @return void
	 */
	public static function clean_cache( $subject, int $id ): void {
		unset( $subject, $id );
		wp_cache_delete( 'tax-rate-classes', 'taxes' );
		\WC_Cache_Helper::invalidate_cache_group( 'taxes' );
	}
}
