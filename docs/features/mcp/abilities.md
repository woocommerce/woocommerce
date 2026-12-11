---
post_title: WooCommerce abilities
sidebar_label: WooCommerce abilities
sidebar_position: 2
---

# WooCommerce abilities

This catalog summarizes the abilities that WooCommerce core exposes through the WordPress MCP Adapter. Each ability checks the permissions of the connected WordPress user.

**Read** abilities only retrieve data. **Write** abilities can change data or trigger an action such as sending email. For the abilities available on your store, their current descriptions, and their input and output schemas, see [Discover WooCommerce Abilities](./mcp-adapter-setup.md#discover-woocommerce-abilities).

## Products

| Ability ID | What it does | Effect |
| --- | --- | --- |
| `woocommerce/products-query` | Finds products by ID or catalog filters. | Read |
| `woocommerce/product-create` | Creates a product. | Write |
| `woocommerce/product-update` | Updates an existing product. | Write |
| `woocommerce/product-delete` | Moves a product to the trash or deletes it permanently. | Write |
| `woocommerce/product-attributes-query` | Lists global product attributes and their terms. | Read |
| `woocommerce/product-attribute-create` | Creates a global product attribute. | Write |
| `woocommerce/product-terms-query` | Finds product terms, such as categories or tags. | Read |
| `woocommerce/product-term-create` | Creates a product term, such as a category or tag. | Write |
| `woocommerce/product-term-update` | Updates an existing product term. | Write |
| `woocommerce/product-reviews-query` | Finds product reviews and their ratings and moderation status. | Read |
| `woocommerce/product-review-update` | Changes the moderation status of a product review or reply. | Write |
| `woocommerce/product-review-reply` | Publishes a reply to a product review. | Write |

## Orders

| Ability ID | What it does | Effect |
| --- | --- | --- |
| `woocommerce/orders-query` | Finds orders by ID or order filters. | Read |
| `woocommerce/order-create` | Creates an order for a customer or guest. The order status can trigger stock changes and emails. | Write |
| `woocommerce/order-update` | Updates an order's details or line items. | Write |
| `woocommerce/order-update-status` | Changes an order's status. | Write |
| `woocommerce/order-delete` | Moves an order to the trash or deletes it permanently. | Write |
| `woocommerce/order-notes-query` | Lists an order's notes. | Read |
| `woocommerce/order-add-note` | Adds a private or customer-facing note to an order. | Write |
| `woocommerce/order-send-email` | Resends an order email. | Write |
| `woocommerce/order-refunds-query` | Lists an order's refunds. | Read |
| `woocommerce/order-refund-create` | Creates a refund for an order. It can also return funds through the payment gateway. | Write |

## Customers

| Ability ID | What it does | Effect |
| --- | --- | --- |
| `woocommerce/customers-query` | Finds registered and guest customers and summarizes their order activity. | Read |
| `woocommerce/customer-update` | Updates a registered customer's details, such as their name or address. | Write |

## Coupons

| Ability ID | What it does | Effect |
| --- | --- | --- |
| `woocommerce/coupons-query` | Finds coupons by ID, code, or search term. | Read |
| `woocommerce/coupon-create` | Creates a coupon. | Write |
| `woocommerce/coupon-update` | Updates a coupon's details, such as its amount, expiry date, or usage limits. | Write |

## Shipping

| Ability ID | What it does | Effect |
| --- | --- | --- |
| `woocommerce/shipping-zones-query` | Lists shipping zones with their regions and methods. | Read |
| `woocommerce/shipping-zone-create` | Creates a shipping zone for a set of regions. | Write |
| `woocommerce/shipping-zone-method-create` | Adds a supported shipping method to a zone. | Write |
| `woocommerce/shipping-zone-method-update` | Changes a shipping method's settings or position in a zone. | Write |

## Taxes

| Ability ID | What it does | Effect |
| --- | --- | --- |
| `woocommerce/tax-rates-query` | Lists tax rates across tax classes. | Read |
| `woocommerce/tax-rate-create` | Adds a tax rate to a tax class. | Write |
| `woocommerce/tax-rate-update` | Updates specified fields of an existing tax rate. | Write |
| `woocommerce/tax-rate-delete` | Permanently deletes a tax rate. | Write |

## Payments

| Ability ID | What it does | Effect |
| --- | --- | --- |
| `woocommerce/payment-gateways-query` | Lists payment gateways or retrieves a specific gateway. | Read |
| `woocommerce/payment-gateway-update` | Changes a gateway's availability or how it appears at checkout. | Write |

## Store settings

| Ability ID | What it does | Effect |
| --- | --- | --- |
| `woocommerce/store-settings-get` | Summarizes store configuration, such as currency and checkout settings. | Read |
| `woocommerce/settings-groups-query` | Lists available settings groups. | Read |
| `woocommerce/settings-query` | Reads settings in one group that have been opted into ability reads. | Read |
| `woocommerce/settings-update` | Updates settings in one group that have been opted into ability writes. | Write |

## System status and maintenance

| Ability ID | What it does | Effect |
| --- | --- | --- |
| `woocommerce/system-status-get` | Reports store diagnostics such as the WooCommerce version, order storage, enabled features, and installed plugins. | Read |
| `woocommerce/system-status-tools-query` | Lists WooCommerce maintenance tools and identifies which ones can run through an ability. | Read |
| `woocommerce/system-status-tool-run` | Runs a supported maintenance tool, such as clearing a cache or rebuilding a lookup table. | Write |

## Agent readiness

| Ability ID | What it does | Effect |
| --- | --- | --- |
| `woocommerce/get-agent-readiness` | Reads current store checks and the latest saved product checks for AI shopping channels. | Read |
| `woocommerce/run-agent-readiness-check` | Starts an agent readiness check for a product or the whole store. | Write |
