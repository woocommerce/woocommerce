<?php

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Enums;

/**
 * Enum class for the resources of the extensible abilities: the kinds of object that an extension's fields,
 * filters and callbacks apply to. Pass one as the `resource` argument of the ExtensibleAbilities methods.
 *
 * Each constant says what the ID and the type of an object of the resource are, and which query clauses its list
 * ability runs. A field's `object_types` match the type, and a prime callback keys its entries by the ID.
 *
 * @since 11.5.0
 */
final class ExtensibleAbilitiesResource {
	/**
	 * Coupons. The ID is the coupon ID, and the type is the discount type. The list ability runs `meta_query`,
	 * `include_ids` and `exclude_ids`.
	 *
	 * @var string
	 */
	public const COUPON = 'coupon';

	/**
	 * Registered customers. The ID is the user ID, and the type is the role. The list ability runs `include_ids`
	 * and `exclude_ids`. It lists the customers in the Analytics customer table, which adds a registered user only
	 * when its role is in the `woocommerce_analytics_customer_roles` filter, `customer` by default. The customer
	 * data store does not save the role on an update, so a field that writes the role sets it in
	 * `after_save_callback`.
	 *
	 * @var string
	 */
	public const CUSTOMER = 'customer';

	/**
	 * Marketing channels that an extension registers with MarketingChannels. A channel has no ID, so prime callbacks
	 * do not run, and the type is the channel slug, such as `google-listings-and-ads`. Abilities only read channels.
	 * No list ability runs query filters on it.
	 *
	 * @var string
	 */
	public const MARKETING_CHANNEL = 'marketing_channel';

	/**
	 * Orders, including other order types such as subscriptions. The ID is the order ID, and the type is the
	 * order type, such as `shop_order` or `shop_subscription`. The list ability runs `meta_query`, `include_ids`
	 * and `exclude_ids`.
	 *
	 * A field that changes the coupons of an order calls `apply_coupon()` or `remove_coupon()` on it in
	 * `after_save_callback`. A coupon line that a `stage_callback` adds, removes or changes is refused, because the
	 * line alone does not update the usage of the coupon.
	 *
	 * @var string
	 */
	public const ORDER = 'order';

	/**
	 * The lines of an order: line items, shipping, fee, tax and coupon lines. The ID is the item ID, and the type
	 * is the item type, such as `line_item` or `shipping`. No list ability runs query filters on it.
	 *
	 * A field that sets the price of a line item sets its subtotal and its total. When the coupons of the order are applied
	 * again, such as after a product is added, WooCommerce calculates the total from the subtotal.
	 *
	 * The lines of a refund only return the values of the fields. Validators and save callbacks do not run for them, and
	 * `get_order()` returns the refund, a `WC_Order_Refund`, so a `get_callback` cannot expect a `WC_Order`.
	 * In a validator of a new refund, `get_order()` returns false, because the refund has no ID yet. Use the refund from the context.
	 *
	 * @var string
	 */
	public const ORDER_ITEM = 'order_item';

	/**
	 * Order refunds. The ID is the refund ID, and the type is `shop_order_refund`. The list ability runs
	 * `include_ids` and `exclude_ids`.
	 *
	 * @var string
	 */
	public const ORDER_REFUND = 'order_refund';

	/**
	 * Products and variations. The ID is the product ID, and the type is the product type. A variation also counts
	 * as `variation`, whatever its own type. The list ability runs `meta_query`, `tax_query`, `include_ids` and
	 * `exclude_ids`.
	 *
	 * @var string
	 */
	public const PRODUCT = 'product';

	/**
	 * Global product attributes. The ID is the attribute ID, and the type is the attribute type, such as `select`.
	 * No list ability runs query filters on it. A slug set in `stage_callback` skips the update's slug confirmation.
	 *
	 * @var string
	 */
	public const PRODUCT_ATTRIBUTE = 'product_attribute';

	/**
	 * Product reviews and their replies. The ID is the comment ID, and the type is the comment type: `review` for
	 * a review and `comment` for a reply. The list ability runs `meta_query`, `include_ids` and `exclude_ids`.
	 *
	 * @var string
	 */
	public const PRODUCT_REVIEW = 'product_review';

	/**
	 * Product categories, tags, brands and attribute terms. The ID is the term ID, and the type is the taxonomy,
	 * such as `product_cat`. The list ability runs `meta_query`, `include_ids` and `exclude_ids`.
	 *
	 * @var string
	 */
	public const PRODUCT_TERM = 'product_term';

	/**
	 * The shipping methods of a shipping zone. The ID is the instance ID, and the type is the method ID, such as
	 * `flat_rate`. No list ability runs query filters on it.
	 *
	 * @var string
	 */
	public const SHIPPING_METHOD = 'shipping_method';

	/**
	 * The shipping zones. The ID is the zone ID, and every zone has the type `shipping_zone`. No list ability runs
	 * query filters on it. The zone abilities neither accept nor return extension fields; validators and save
	 * callbacks run.
	 *
	 * @var string
	 */
	public const SHIPPING_ZONE = 'shipping_zone';
}
