<?php
/**
 * OrderResource class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Resources;

use Automattic\WooCommerce\Abilities\Resources\DataResource;

defined( 'ABSPATH' ) || exit;

/**
 * Orders typed by `get_type()`, such as `shop_order`.
 *
 * @since 11.5.0
 */
final class OrderResource extends DataResource {

	/**
	 * Core's `order` resource.
	 *
	 * @return string
	 */
	public function get_name(): string {
		return 'order';
	}

	/**
	 * Clauses that the list ability of the resource runs.
	 *
	 * @var string[]|null
	 */
	protected ?array $query_clauses = array( 'meta_query', 'include_ids', 'exclude_ids' );
}
