<?php
/**
 * ProductAttributeResource class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Resources;

use Automattic\WooCommerce\Enums\ExtensibleAbilitiesResource;

defined( 'ABSPATH' ) || exit;

/**
 * The `product_attribute` resource: global product attributes, as wc_get_attribute() returns them. The type is the
 * attribute type, such as `select`.
 *
 * @internal
 *
 * @since 11.5.0
 */
final class ProductAttributeResource extends AbstractResource {

	/**
	 * Slug of the resource.
	 *
	 * @return ExtensibleAbilitiesResource::*
	 */
	protected static function get_name(): string {
		return ExtensibleAbilitiesResource::PRODUCT_ATTRIBUTE;
	}

	/**
	 * The attribute ID.
	 *
	 * @param \stdClass $subject The attribute.
	 * @return int
	 */
	public static function get_object_id( $subject ): int {
		return (int) $subject->id;
	}

	/**
	 * The attribute type, such as `select`.
	 *
	 * @param \stdClass $subject The attribute.
	 * @return string
	 */
	public static function get_object_type( $subject ): string {
		return (string) $subject->type;
	}

	/**
	 * Register the taxonomy again from the stored attribute, and drop the attribute caches.
	 *
	 * @param \stdClass $subject The attribute.
	 * @param int       $id      The attribute ID.
	 * @return void
	 */
	public static function clean_cache( $subject, int $id ): void {
		unset( $subject );
		\WC_Post_Types::refresh_attribute_taxonomy( $id );
	}
}
