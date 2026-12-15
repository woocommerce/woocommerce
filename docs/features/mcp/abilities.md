---
post_title: WooCommerce abilities
sidebar_label: WooCommerce abilities
sidebar_position: 2
---

# WooCommerce abilities

This catalog summarizes the abilities that WooCommerce core exposes through the WordPress MCP Adapter. Each ability checks the permissions of the connected WordPress user.

Each table shows the WooCommerce version that added the ability and the [annotations](#tool-annotations-and-client-approval) it declares. **Read-only** abilities only retrieve data. The others can change data or trigger an action such as sending email.

The annotations are those of the latest development version, and they can change between releases. For the abilities available on your store, their current descriptions, annotations, and input and output schemas, see [Discover WooCommerce Abilities](./mcp-adapter-setup.md#discover-woocommerce-abilities). The `mcp-adapter-get-ability-info` tool returns an ability's annotations in its `meta`.

## Products

| Ability ID | What it does | Since | Read-only | Destructive | Idempotent |
| --- | --- | --- | --- | --- | --- |
| `woocommerce/products-query` | Finds products by ID or catalog filters. | 11.3 | Yes | No | Yes |
| `woocommerce/product-create` | Creates a product. | 11.3 | No | No | No |
| `woocommerce/product-update` | Updates an existing product. | 11.3 | No | Yes | No |
| `woocommerce/product-delete` | Moves a product to the trash or deletes it permanently. | 11.3 | No | Yes | No |
| `woocommerce/product-attributes-query` | Lists global product attributes and their terms. | 11.4 | Yes | No | Yes |
| `woocommerce/product-attribute-create` | Creates a global product attribute. | 11.4 | No | No | No |
| `woocommerce/product-terms-query` | Finds product terms, such as categories or tags. | 11.4 | Yes | No | Yes |
| `woocommerce/product-term-create` | Creates a product term, such as a category or tag. | 11.4 | No | No | No |
| `woocommerce/product-term-update` | Updates an existing product term. | 11.4 | No | Yes | No |
| `woocommerce/product-reviews-query` | Finds product reviews and their ratings and moderation status. | 11.4 | Yes | No | Yes |
| `woocommerce/product-review-update` | Changes the moderation status of a product review or reply. | 11.4 | No | Yes | No |
| `woocommerce/product-review-reply` | Publishes a reply to a product review. | 11.4 | No | No | No |

## Orders

| Ability ID | What it does | Since | Read-only | Destructive | Idempotent |
| --- | --- | --- | --- | --- | --- |
| `woocommerce/orders-query` | Finds orders by ID or order filters. | 11.3 | Yes | No | Yes |
| `woocommerce/order-create` | Creates an order for a customer or guest. The order status can trigger stock changes and emails. | 11.4 | No | No | No |
| `woocommerce/order-update` | Updates an order's details or line items. | 11.4 | No | Yes | No |
| `woocommerce/order-update-status` | Changes an order's status. | 11.3 | No | Yes | No |
| `woocommerce/order-delete` | Moves an order to the trash or deletes it permanently. | 11.4 | No | Yes | No |
| `woocommerce/order-notes-query` | Lists an order's notes. | 11.3 | Yes | No | Yes |
| `woocommerce/order-add-note` | Adds a private or customer-facing note to an order. | 11.3 | No | No | No |
| `woocommerce/order-send-email` | Resends an order email. | 11.4 | No | No | No |
| `woocommerce/order-refunds-query` | Lists an order's refunds. | 11.4 | Yes | No | Yes |
| `woocommerce/order-refund-create` | Creates a refund for an order. It can also return funds through the payment gateway. | 11.4 | No | Yes | No |

## Customers

| Ability ID | What it does | Since | Read-only | Destructive | Idempotent |
| --- | --- | --- | --- | --- | --- |
| `woocommerce/customers-query` | Finds registered and guest customers and summarizes their order activity. | 11.4 | Yes | No | Yes |
| `woocommerce/customer-update` | Updates a registered customer's details, such as their name or address. | 11.4 | No | Yes | No |

## Coupons

| Ability ID | What it does | Since | Read-only | Destructive | Idempotent |
| --- | --- | --- | --- | --- | --- |
| `woocommerce/coupons-query` | Finds coupons by ID, code, or search term. | 11.4 | Yes | No | Yes |
| `woocommerce/coupon-create` | Creates a coupon. | 11.4 | No | No | No |
| `woocommerce/coupon-update` | Updates a coupon's details, such as its amount, expiry date, or usage limits. | 11.4 | No | Yes | No |

## Shipping

| Ability ID | What it does | Since | Read-only | Destructive | Idempotent |
| --- | --- | --- | --- | --- | --- |
| `woocommerce/shipping-zones-query` | Lists shipping zones with their regions and methods. | 11.4 | Yes | No | Yes |
| `woocommerce/shipping-zone-create` | Creates a shipping zone for a set of regions. | 11.4 | No | No | No |
| `woocommerce/shipping-zone-method-create` | Adds a supported shipping method to a zone. | 11.4 | No | No | No |
| `woocommerce/shipping-zone-method-update` | Changes a shipping method's settings or position in a zone. | 11.4 | No | Yes | Yes |

## Taxes

| Ability ID | What it does | Since | Read-only | Destructive | Idempotent |
| --- | --- | --- | --- | --- | --- |
| `woocommerce/tax-rates-query` | Lists tax rates across tax classes. | 11.4 | Yes | No | Yes |
| `woocommerce/tax-rate-create` | Adds a tax rate to a tax class. | 11.4 | No | No | No |
| `woocommerce/tax-rate-update` | Updates specified fields of an existing tax rate. | 11.4 | No | Yes | Yes |
| `woocommerce/tax-rate-delete` | Permanently deletes a tax rate. | 11.4 | No | Yes | Yes |

## Payments

| Ability ID | What it does | Since | Read-only | Destructive | Idempotent |
| --- | --- | --- | --- | --- | --- |
| `woocommerce/payment-gateways-query` | Lists payment gateways or retrieves a specific gateway. | 11.4 | Yes | No | Yes |
| `woocommerce/payment-gateway-update` | Changes a gateway's availability or how it appears at checkout. | 11.4 | No | Yes | Yes |

## Store settings

| Ability ID | What it does | Since | Read-only | Destructive | Idempotent |
| --- | --- | --- | --- | --- | --- |
| `woocommerce/store-settings-get` | Summarizes store configuration, such as currency and checkout settings. | 11.4 | Yes | No | Yes |
| `woocommerce/settings-groups-query` | Lists available settings groups. | 11.4 | Yes | No | Yes |
| `woocommerce/settings-query` | Reads settings in one group that have been opted into ability reads. | 11.4 | Yes | No | Yes |
| `woocommerce/settings-update` | Updates settings in one group that have been opted into ability writes. | 11.4 | No | Yes | Yes |

## System status and maintenance

| Ability ID | What it does | Since | Read-only | Destructive | Idempotent |
| --- | --- | --- | --- | --- | --- |
| `woocommerce/system-status-get` | Reports store diagnostics such as the WooCommerce version, order storage, enabled features, and installed plugins. | 11.4 | Yes | No | Yes |
| `woocommerce/system-status-tools-query` | Lists WooCommerce maintenance tools and identifies which ones can run through an ability. | 11.4 | Yes | No | Yes |
| `woocommerce/system-status-tool-run` | Runs a supported maintenance tool, such as clearing a cache or rebuilding a lookup table. | 11.4 | No | No | Yes |

## Agent readiness

| Ability ID | What it does | Since | Read-only | Destructive | Idempotent |
| --- | --- | --- | --- | --- | --- |
| `woocommerce/get-agent-readiness` | Reads current store checks and the latest saved product checks for AI shopping channels. | 11.4 | Yes | No | Yes |
| `woocommerce/run-agent-readiness-check` | Starts an agent readiness check for a product or the whole store. | 11.4 | No | No | No |

## Tool annotations and client approval

Each ability declares how it behaves in the `annotations` of its metadata. The MCP Adapter passes these to MCP clients as [tool annotations](https://modelcontextprotocol.io/specification/2025-11-25/server/tools#tool-annotations):

| Ability annotation | MCP tool annotation | Meaning when `true` |
| --- | --- | --- |
| `readonly` | `readOnlyHint` | The ability does not change the store. |
| `destructive` | `destructiveHint` | The ability can overwrite or delete existing data. |
| `idempotent` | `idempotentHint` | Repeating a call with the same input has no further effect. |
| `open_world` | `openWorldHint` | The ability interacts with systems outside the site. Mapped by MCP Adapter 0.7.3 and later. |

MCP clients use these hints to decide when to ask the user for approval. A client may run a read-only tool without asking, ask for confirmation before a destructive one, or retry an idempotent one after a network error. What a client does with each hint is up to the client. The hints are not access control either: an ability's permission callback decides whether it runs, whatever its annotations say.

An annotation that an ability leaves out is not sent, and the client falls back to the MCP defaults: not read-only, destructive, not idempotent, and open world. A client that asks for approval before destructive tools will therefore ask before every tool without annotations, including ones that only read. When you [register an ability](./register-and-extend-abilities.md), set all three of `readonly`, `destructive`, and `idempotent`.

:::note Default server

Clients read annotations from MCP tools, not from abilities. On the MCP Adapter's default server, every ability runs through the `mcp-adapter-execute-ability` tool, which is annotated as destructive and not read-only. A client that decides approval from tool annotations treats every ability on the default server as destructive, including read-only ones such as `woocommerce/products-query`. The ability's own annotations are only returned as data, in the `meta` of the `mcp-adapter-get-ability-info` response.

To give clients the annotations of each ability, list the abilities as tools on a custom MCP server. See [Choosing between default and custom servers](https://github.com/WordPress/mcp-adapter/blob/trunk/docs/guides/default-server.md#choosing-between-default-and-custom-servers).

:::
