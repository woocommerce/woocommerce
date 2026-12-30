<?php
/**
 * CouponResource class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Resources;

use Automattic\WooCommerce\Enums\ExtensibleAbilitiesResource;

defined( 'ABSPATH' ) || exit;

/**
 * The `coupon` resource. The type of a coupon is its discount type.
 *
 * @internal
 *
 * @since 11.5.0
 */
final class CouponResource extends WCDataResource {

	/**
	 * Slug of the resource.
	 *
	 * @return ExtensibleAbilitiesResource::*
	 */
	protected static function get_name(): string {
		return ExtensibleAbilitiesResource::COUPON;
	}

	/**
	 * The discount type of the coupon.
	 *
	 * @param \WC_Coupon $subject The object.
	 * @return string
	 */
	public static function get_object_type( $subject ): string {
		return $subject->get_discount_type();
	}

	/**
	 * The query clauses the list ability runs.
	 *
	 * @return string[]
	 */
	protected static function get_query_clauses(): array {
		return array( 'meta_query', 'include_ids', 'exclude_ids' );
	}
}
