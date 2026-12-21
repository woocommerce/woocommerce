<?php
/**
 * OrderItemResource class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Resources;

use Automattic\WooCommerce\Enums\ExtensibleAbilitiesResource;

defined( 'ABSPATH' ) || exit;

/**
 * The `order_item` resource: the line items, shipping, fee, tax and coupon lines of an order.
 *
 * @internal
 *
 * @since 11.5.0
 */
final class OrderItemResource extends WCDataResource {

	/**
	 * Slug of the resource.
	 *
	 * @return ExtensibleAbilitiesResource::*
	 */
	protected static function get_name(): string {
		return ExtensibleAbilitiesResource::ORDER_ITEM;
	}
}
