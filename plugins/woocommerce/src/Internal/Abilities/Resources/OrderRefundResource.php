<?php
/**
 * OrderRefundResource class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Resources;

use Automattic\WooCommerce\Abilities\Resources\DataResource;

defined( 'ABSPATH' ) || exit;

/**
 * Refunds typed by `get_type()`, which is `shop_order_refund`.
 *
 * @since 11.5.0
 */
final class OrderRefundResource extends DataResource {

	/**
	 * Core's `order_refund` resource.
	 *
	 * @return string
	 */
	public function get_name(): string {
		return 'order_refund';
	}

	/**
	 * Clauses that the list ability of the resource runs.
	 *
	 * @var string[]|null
	 */
	protected ?array $query_clauses = array( 'include_ids', 'exclude_ids' );
}
