<?php
/**
 * OrderRefundResource class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Resources;

defined( 'ABSPATH' ) || exit;

/**
 * The `order_refund` resource.
 *
 * @internal
 *
 * @since 11.5.0
 */
final class OrderRefundResource extends WCDataResource {

	/**
	 * Slug of the resource.
	 *
	 * @return string
	 */
	protected static function get_name(): string {
		return 'order_refund';
	}

	/**
	 * The query clauses the list ability runs.
	 *
	 * @return string[]
	 */
	protected static function get_query_clauses(): array {
		return array( 'include_ids', 'exclude_ids' );
	}
}
