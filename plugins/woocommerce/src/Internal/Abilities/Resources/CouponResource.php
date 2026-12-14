<?php
/**
 * CouponResource class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Resources;

use Automattic\WooCommerce\Abilities\Resources\DataResource;

defined( 'ABSPATH' ) || exit;

/**
 * Coupons count as their discount type rather than a coupon type.
 *
 * @since 11.5.0
 */
final class CouponResource extends DataResource {

	/**
	 * Core's `coupon` resource.
	 *
	 * @return string
	 */
	public function get_name(): string {
		return 'coupon';
	}

	/**
	 * Clauses that the list ability of the resource runs.
	 *
	 * @var string[]|null
	 */
	protected ?array $query_clauses = array( 'meta_query', 'include_ids', 'exclude_ids' );

	/**
	 * The discount type, such as `percent`.
	 *
	 * @param \WC_Coupon $subject An object of the resource.
	 * @return string
	 */
	public function get_object_type( $subject ): string {
		return (string) $subject->get_discount_type();
	}
}
