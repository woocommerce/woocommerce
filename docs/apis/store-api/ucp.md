---
post_title: 'Universal Commerce Protocol (UCP) API'
sidebar_label: 'UCP API'
sidebar_position: 5
---

# WooCommerce UCP API

The UCP API lets AI shopping services search products, manage carts, and start checkouts. WooCommerce implements [Universal Commerce Protocol (UCP)](https://ucp.dev/) version `2026-04-08` over REST. Discovery and catalog routes were added in WooCommerce 11.3; cart and checkout routes were added in 11.4.

## Requirements and limitations

- Turn on **Allow AI assistants to shop your store** under **WooCommerce > Settings > AI tools > AI shopping**. See the [merchant setup guide](https://woocommerce.com/document/woocommerce-ai/agentic-commerce/).
- Agents can add simple products and variations of variable products to carts. Use a variation's ID, rather than its parent product's ID.
- Checkout routes are available only when guest checkout is enabled. The buyer pays on the store; WooCommerce does not accept payment through these UCP routes.
- Send request bodies as JSON. Cart and checkout writes require an `Idempotency-Key` header by default. Use a new key for each operation and the same key when retrying that request.
- Keep cart and checkout IDs private. They identify the buyer's session and are separate from Store API `Cart-Token` headers.

## UCP namespace

The public discovery document at `/.well-known/ucp` advertises the store's REST endpoint and available capabilities. Use its endpoint URL when making requests. A typical endpoint is `https://example-store.com/wp-json/wc/ucp/v1`.

For example, create a cart with a product or variation ID returned by the catalog:

```sh
curl --request POST "https://example-store.com/wp-json/wc/ucp/v1/carts" \
  --header "Content-Type: application/json" \
  --header "Idempotency-Key: 9a6e407f-7bb2-4d2c-8df8-03d6b079298e" \
  --data '{"line_items":[{"item":{"id":"123"},"quantity":1}]}'
```

## Resources and endpoints

Paths below are relative to the REST endpoint in the discovery document.

| Resource | Methods | Endpoint |
| --- | --- | --- |
| Catalog search | `POST` | `/catalog/search` |
| Catalog lookup | `POST` | `/catalog/lookup` |
| Catalog product | `POST` | `/catalog/product` |
| Cart | `POST` | `/carts` |
| Cart | `GET`, `PUT` | `/carts/{id}` |
| Cart cancellation | `POST` | `/carts/{id}/cancel` |
| Checkout session | `POST` | `/checkout-sessions` |
| Checkout session | `GET`, `PUT` | `/checkout-sessions/{id}` |
| Checkout completion | `POST` | `/checkout-sessions/{id}/complete` |
| Checkout cancellation | `POST` | `/checkout-sessions/{id}/cancel` |

Catalog search accepts `query`, `filters`, and `pagination`; lookup accepts `ids`; product detail accepts `id`.

## Carts and checkout

`POST /carts` creates a cart from `line_items` and returns its `id` and `continue_url`. `PUT /carts/{id}` replaces all line items when `line_items` is supplied. When coupons are enabled, `discounts.codes` replaces the applied codes.

`POST /checkout-sessions` starts checkout from a `cart_id` or `line_items`. Send buyer and address details when creating the session or updating it with `PUT`. Once the session is `ready_for_complete`, `POST /checkout-sessions/{id}/complete` returns a `continue_url` for the buyer to finish on the store.

Successful responses and UCP business errors carry `ucp.status` and may include `messages`. Check them even when HTTP returns `200`. See the [UCP shopping specification](https://ucp.dev/2026-04-08/specification/overview) for request and response schemas.
