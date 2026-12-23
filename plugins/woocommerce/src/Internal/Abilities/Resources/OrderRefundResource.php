<?php
/**
 * OrderRefundResource class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Resources;

use Automattic\WooCommerce\Enums\ExtensibleAbilitiesResource;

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
	 * @return ExtensibleAbilitiesResource::*
	 */
	protected static function get_name(): string {
		return ExtensibleAbilitiesResource::ORDER_REFUND;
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
