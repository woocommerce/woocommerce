<?php

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Enums;

/**
 * Enum class for the resources of the extensible abilities: the kinds of object that an extension's fields,
 * filters and callbacks apply to. Pass one as the `resource` argument of the ExtensibleAbilities methods.
 *
 * @since 11.5.0
 */
final class ExtensibleAbilitiesResource {
	/**
	 * Coupons. The type of a coupon is its discount type.
	 *
	 * @var string
	 */
	public const COUPON = 'coupon';

	/**
	 * Registered customers. The ID of a customer is its user ID, and its type is its role.
	 *
	 * @var string
	 */
	public const CUSTOMER = 'customer';

	/**
	 * Orders, including other order types such as subscriptions. The type of an order is its order type, such as
	 * `shop_order` or `shop_subscription`.
	 *
	 * @var string
	 */
	public const ORDER = 'order';

	/**
	 * The lines of an order: line items, shipping, fee, tax and coupon lines. The type of a line is its item type,
	 * such as `line_item` or `shipping`.
	 *
	 * @var string
	 */
	public const ORDER_ITEM = 'order_item';

	/**
	 * Order refunds.
	 *
	 * @var string
	 */
	public const ORDER_REFUND = 'order_refund';

	/**
	 * Products and variations. The type of a product is its product type.
	 *
	 * @var string
	 */
	public const PRODUCT = 'product';

	/**
	 * Product reviews and their replies. The type of a review is its comment type.
	 *
	 * @var string
	 */
	public const PRODUCT_REVIEW = 'product_review';

	/**
	 * Product categories, tags, brands and attribute terms. The type of a term is its taxonomy, such as `product_cat`.
	 *
	 * @var string
	 */
	public const PRODUCT_TERM = 'product_term';

	/**
	 * The shipping methods of a shipping zone. The type of a method is its method ID, such as `flat_rate`.
	 *
	 * @var string
	 */
	public const SHIPPING_METHOD = 'shipping_method';
}
