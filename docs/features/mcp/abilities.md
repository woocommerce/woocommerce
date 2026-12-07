---
post_title: WooCommerce abilities
sidebar_label: WooCommerce abilities
sidebar_position: 2
---

# WooCommerce abilities

This reference lists the abilities that WooCommerce core exposes through the WordPress MCP Adapter. Each ability checks the permissions of the connected WordPress user.

**Read** abilities only retrieve data. **Write** abilities can change data or trigger an action such as sending email. To check which abilities are available on your store and see their input and output schemas with the MCP Adapter, see [Discover WooCommerce Abilities](./mcp-adapter-setup.md#discover-woocommerce-abilities).

## Products

| Ability ID | What it does | Effect |
| --- | --- | --- |
| `woocommerce/products-query` | Finds products by ID or catalog filters, with pagination. | Read |
| `woocommerce/product-create` | Creates a product using supported catalog fields. | Write |
| `woocommerce/product-update` | Updates supported catalog fields on an existing product. | Write |
| `woocommerce/product-delete` | Moves a product to the trash or deletes it permanently. | Write |
| `woocommerce/product-attributes-query` | Lists global product attributes, such as Color or Size, and their terms. | Read |
| `woocommerce/product-attribute-create` | Creates a global product attribute. | Write |
| `woocommerce/product-terms-query` | Finds product categories, tags, brands, or terms of a global attribute. | Read |
| `woocommerce/product-term-create` | Creates a product category, tag, brand, or global attribute term. | Write |
| `woocommerce/product-term-update` | Changes a term's name, slug, parent, or description. | Write |
| `woocommerce/product-reviews-query` | Finds product reviews, ratings, and moderation statuses. Results omit reviewer identity. | Read |
| `woocommerce/product-review-update` | Approves, holds, marks as spam, or trashes a product review or reply. | Write |
| `woocommerce/product-review-reply` | Publishes a reply to an approved product review under the connected user's display name. | Write |

## Orders

| Ability ID | What it does | Effect |
| --- | --- | --- |
| `woocommerce/orders-query` | Finds orders by ID or order filters, with pagination. | Read |
| `woocommerce/order-create` | Creates an order for a customer or guest. It can record a payment method without charging it. The order status can trigger stock reductions and emails. | Write |
| `woocommerce/order-update` | Updates order addresses, the customer note, payment method, product lines, or shipping lines. Editing lines recalculates totals. | Write |
| `woocommerce/order-update-status` | Changes an order's status. | Write |
| `woocommerce/order-delete` | Moves an order to the trash or deletes it permanently. | Write |
| `woocommerce/order-notes-query` | Lists an order's notes, newest first. | Read |
| `woocommerce/order-add-note` | Adds an order note. Notes are private by default and can be made visible to the customer. | Write |
| `woocommerce/order-send-email` | Resends an order email to the customer or store recipients. | Write |
| `woocommerce/order-refunds-query` | Lists an order's refunds, newest first. | Read |
| `woocommerce/order-refund-create` | Refunds an amount or order lines. It records the refund and can also send the money back through the payment gateway. | Write |

## Customers

| Ability ID | What it does | Effect |
| --- | --- | --- |
| `woocommerce/customers-query` | Finds registered and guest customers in WooCommerce Analytics and returns order counts, total spend, and activity dates. Core results omit names and contact details. | Read |
| `woocommerce/customer-update` | Updates a registered customer's name, billing address, or shipping address. | Write |

## Coupons

| Ability ID | What it does | Effect |
| --- | --- | --- |
| `woocommerce/coupons-query` | Finds coupons by ID, exact code, or search term. | Read |
| `woocommerce/coupon-create` | Creates a coupon. By default, it publishes a fixed cart discount. | Write |
| `woocommerce/coupon-update` | Updates a coupon's details, such as its amount, expiry date, or usage limits. | Write |

## Shipping

| Ability ID | What it does | Effect |
| --- | --- | --- |
| `woocommerce/shipping-zones-query` | Lists shipping zones in matching order, with their regions and shipping methods. | Read |
| `woocommerce/shipping-zone-create` | Creates a shipping zone for a set of regions. The new zone starts without shipping methods. | Write |
| `woocommerce/shipping-zone-method-create` | Adds a flat rate, free shipping, or local pickup method to a shipping zone. | Write |
| `woocommerce/shipping-zone-method-update` | Enables, disables, reorders, or changes the settings of a supported shipping method in a zone. | Write |

## Taxes

| Ability ID | What it does | Effect |
| --- | --- | --- |
| `woocommerce/tax-rates-query` | Lists tax rates across tax classes in the order they appear in the tax settings. | Read |
| `woocommerce/tax-rate-create` | Adds a tax rate to a tax class. | Write |
| `woocommerce/tax-rate-update` | Updates specified fields of an existing tax rate. | Write |
| `woocommerce/tax-rate-delete` | Permanently deletes a tax rate. | Write |

## Payments

| Ability ID | What it does | Effect |
| --- | --- | --- |
| `woocommerce/payment-gateways-query` | Lists enabled and disabled payment gateways in checkout order or retrieves one by ID. | Read |
| `woocommerce/payment-gateway-update` | Enables or disables a payment gateway, changes its checkout title, or moves it in the checkout order. | Write |

## Store settings

| Ability ID | What it does | Effect |
| --- | --- | --- |
| `woocommerce/store-settings-get` | Summarizes store location, currency, units, tax, stock, and checkout settings where those fields are available to read. | Read |
| `woocommerce/settings-groups-query` | Lists settings groups, including groups for extensions and emails. | Read |
| `woocommerce/settings-query` | Reads settings in one group that have been opted into ability reads. | Read |
| `woocommerce/settings-update` | Updates settings in one group that have been opted into ability writes. If any requested setting is rejected, the ability saves none of the changes. | Write |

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
| `woocommerce/run-agent-readiness-check` | Checks one product immediately or queues a background check of the whole store. | Write |
