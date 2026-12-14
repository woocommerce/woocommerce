<?php
/**
 * OrderItemResource class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Resources;

use Automattic\WooCommerce\Abilities\Resources\DataResource;

defined( 'ABSPATH' ) || exit;

/**
 * Order items typed by `get_type()`, such as `line_item`; no list ability runs over them.
 *
 * @since 11.5.0
 */
final class OrderItemResource extends DataResource {

	/**
	 * Core's `order_item` resource.
	 *
	 * @return string
	 */
	public function get_name(): string {
		return 'order_item';
	}
}
