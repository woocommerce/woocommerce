# WooCommerce Interactivity API stores

This folder contains the Interactivity API (iAPI) stores that WooCommerce blocks use on the frontend. All stores here are **locked** (`lock: true`) and private by design — they are not intended for third-party extension, and removing or changing their state is **not** a breaking change. See the "Interactivity API Stores" section in `client/blocks/CLAUDE.md` and the [WordPress Private Stores reference](https://developer.wordpress.org/block-editor/reference-guides/interactivity-api/api-reference#private-stores).

Stores in this folder:

-   [`woocommerce/products`](#woocommerceproducts-store) — server-populated cache of product and variation data in Store API format.
-   [`woocommerce`](#woocommerce-store) — loaded from the `@woocommerce/stores/woocommerce` script module; the product and variation data of `woocommerce/products`, read-only, product scopes (the product a piece of markup is about, its cart line and the shopper's unsaved input), and cart state and actions (with mutation batching for performance). `addCartItem` and `updateCartItem` resolve with a structured per-call outcome (`CartItemOutcome`), and the store's cross-cutting side effects (sync event, legacy event, screen-reader announcement) fire exactly once per batch cycle, not once per request — see below.

---

## `woocommerce/products` store

A locked, server-populated iAPI store that exposes WooCommerce products and variations in Store API format (`ProductResponseItem`) to interactive blocks. PHP loaders populate the raw data during render; JS and PHP derived getters expose the "current" product for the surrounding context so that directives like `data-wp-text="state.productInContext.sku"` resolve correctly on both the server (SSR) and the client.

**Source files:**

-   JS: `plugins/woocommerce/client/blocks/assets/js/base/stores/products.ts`
-   PHP: `plugins/woocommerce/src/Blocks/SharedStores/ProductsStore.php`
-   PHP procedural wrappers: `plugins/woocommerce/includes/wc-interactivity-api-functions.php`
-   Behavioral tests: `plugins/woocommerce/client/blocks/assets/js/base/stores/test/products.test.ts`

### When to use it

Use this store when an interactive block needs to read product fields (price, SKU, stock, attributes, …) inside a directive, and the surrounding markup implies a single "current" product — a single product page, a product in a product-collection loop, a grouped-product child, a variation inside a variable product, etc.

### Architecture at a glance

```text
PHP                                                  Client
┌───────────────────────────────────┐               ┌───────────────────────────────────┐
│ ProductsStore::load_product()     │               │ store<ProductsStore>(             │
│ ProductsStore::load_variations()  │  populates    │   'woocommerce/products'          │
│ ProductsStore::load_purchasable_  │──────────────▶│ )                                 │
│   child_products()                │               │                                   │
└────────────┬──────────────────────┘               │ state.products                    │
             │                                      │ state.productVariations           │
             ▼                                      │                                   │
   wp_interactivity_state(                          │ Derived getters:                  │
     'woocommerce/products',                        │ • state.mainProductInContext      │
     [ 'products' => ..., ... ]                     │ • state.productVariationInContext │
   )                                                │ • state.productInContext          │
                                                    └─────────────────┬─────────────────┘
                                                                 │
 Selection (one of):                                             ▼
 • Global: wp_interactivity_state(..., [        Directives bound in markup:
     'productId' => N, 'variationId' => null   data-wp-interactive="woocommerce/products"
   ])                                          data-wp-text="state.productInContext.sku"
 • Local context: data-wp-context=
     'woocommerce/products::{"productId":N}'
```

Two planes:

1. **Raw data** — `state.products` and `state.productVariations`, both keyed by ID. Populated from PHP.
2. **Selection** — `state.productId` / `state.variationId` identify the "current" product/variation. Can be set globally via `wp_interactivity_state`, or via local context with `data-wp-context`. **Local context takes precedence over global state.**

Derived getters mirror each other in JS (`products.ts`) and PHP (`ProductsStore::register_getters`) so that directive bindings resolve during SSR as well as on the client.

### State reference

| Property                    | Type                                                          | Origin                    | Notes                                                                                                                                                                                                                         |
| --------------------------- | ------------------------------------------------------------- | ------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `products`                  | `Record<number, ProductResponseItem>`                         | Populated from PHP        | Keyed by product ID.                                                                                                                                                                                                          |
| `productVariations`         | `Record<number, ProductResponseItem>`                         | Populated from PHP        | Keyed by variation ID.                                                                                                                                                                                                        |
| `productId`                 | `number`                                                      | Populated / local context | Current product ID.                                                                                                                                                                                                           |
| `variationId`               | `number \| null`                                              | Populated / local context | Current variation ID, or `null`.                                                                                                                                                                                              |
| `mainProductInContext`      | `ProductResponseItem \| null`                                 | Derived                   | The top-level product for the current context. Always the parent product, **never** a variation.                                                                                                                              |
| `productVariationInContext` | `ProductResponseItem \| null`                                 | Derived                   | Currently selected variation, or `null` for simple/grouped/non-selected.                                                                                                                                                      |
| `productInContext`          | `ProductResponseItem \| null`                                 | Derived                   | `productVariationInContext ?? mainProductInContext`. Bind to this in the common case.                                                                                                                                         |
| `findProduct`               | `({ id, selectedAttributes }) => ProductResponseItem \| null` | Function                  | If `id` is a variation ID, returns it directly. For variable products with `selectedAttributes`, resolves to the matching variation. For any other product type (simple, grouped, external, etc.), returns the product as-is. |

### Populating state (PHP)

All loaders require a consent statement (they are experimental APIs). The literal to pass is:

```php
'I acknowledge that using experimental APIs means my theme or plugin will inevitably break in the next version of WooCommerce'
```

Loaders are idempotent — calling them multiple times for the same ID (or the same variation parent) is cheap.

#### Load a single product

Use `wc_interactivity_api_load_product( $consent, $product_id )`.

From `SingleProduct` block (`src/Blocks/BlockTypes/SingleProduct.php`):

```php
// Load product into the shared products store.
wc_interactivity_api_load_product(
    'I acknowledge that using experimental APIs means my theme or plugin will inevitably break in the next version of WooCommerce',
    $product->get_id()
);
```

#### Load purchasable child products of a grouped product

Use `wc_interactivity_api_load_purchasable_child_products( $consent, $parent_id )`. This uses the Store API `include[]` filter (not `parent[]`) because grouped-product children are standalone products, not variations. Only products whose `is_purchasable` is `true` are added to state.

#### Load variations of a variable product

Use `wc_interactivity_api_load_variations( $consent, $parent_id )`. This fetches `/wc/store/v1/products?parent[]=<id>&type=variation` and populates `state.productVariations`, keyed by variation ID. Variations for a given parent are only loaded once per request.

### Setting the "current" product

There are two ways to point the store at a specific product. **Local context always wins over global state.** Choose based on how the consuming block is rendered.

#### Globally (template-level)

Set `productId` / `variationId` on the store once for the page. Used when there is exactly one product on the page — e.g. the single product template.

From `SingleProductTemplate.php`:

```php
$product = wc_get_product( $post->ID );
if ( $product ) {
    $consent = 'I acknowledge that using experimental APIs means my theme or plugin will inevitably break in the next version of WooCommerce';

    // Load the product data into the products store so derived
    // state closures can resolve it during server-side rendering.
    ProductsStore::load_product( $consent, $product->get_id() );

    wp_interactivity_state(
        'woocommerce/products',
        array(
            'productId'   => $product->get_id(),
            'variationId' => null,
        )
    );
}
```

#### Local context (block-level)

Set `productId` / `variationId` on a wrapper element via `data-wp-context`. Use this whenever the same block type can appear multiple times on a page for different products (product loops, grouped product children, variations).

Use `wp_interactivity_data_wp_context()` to generate the properly encoded attribute. From `SingleProduct.php`:

```php
wc_interactivity_api_load_product(
    'I acknowledge that using experimental APIs means my theme or plugin will inevitably break in the next version of WooCommerce',
    $product->get_id()
);

$context = array(
    'productId'   => $product->get_id(),
    'variationId' => null,
);

printf(
    '<div data-wp-interactive="woocommerce/single-product" %s>%s</div>',
    wp_interactivity_data_wp_context( $context, 'woocommerce/products' ),
    $content
);
```

The second argument to `wp_interactivity_data_wp_context` (`'woocommerce/products'`) namespaces the context to the `woocommerce/products` store; the JS store's `getContext< ProductContext >( 'woocommerce/products' )` calls read from it.

### Reading product data in a block

Once state is populated and a current product is set, blocks read from it either through directives (SSR + client) or through a JS store reference.

#### From PHP / directives (SSR)

The derived getters are registered on the PHP side via `ProductsStore::register_getters()`, so bindings resolve during server render — no client-side flash during hydration.

From `ProductSKU.php`:

```php
$interactive_attributes = $is_interactive
    ? 'data-wp-interactive="woocommerce/products" data-wp-text="state.productInContext.sku"'
    : '';
```

Any `ProductResponseItem` field except `images` can be bound the same way, e.g. `state.productInContext.price_html`, `state.productInContext.stock_availability.text`, `state.mainProductInContext.name`. The `images` field is temporarily left out of the store's state, on both the server and the client.

#### From JS (client)

Import the store for its side effects and reference it with the `ProductsStore` type.

From `blocks/product-elements-blocks/button/frontend.ts`:

```ts
import { store } from '@wordpress/interactivity';
import '@woocommerce/stores/woocommerce/products';
import type { ProductsStore } from '@woocommerce/stores/woocommerce/products';

// Stores are locked to prevent 3PD usage until the API is stable.
const universalLock =
	'I acknowledge that using a private store means my plugin will inevitably break on the next store release.';

const { state: productsState } = store< ProductsStore >(
	'woocommerce/products',
	{},
	{ lock: universalLock }
);

// Later, in a getter or action:
const product = productsState.productInContext;
if ( ! product ) {
	return;
}
// product.id, product.sku, product.prices.price, ...
```

#### Resolving a variation by attributes

Use `state.findProduct({ id, selectedAttributes })` when you have a product or variation ID. If the ID is a variation, it returns it directly. For variable products with `selectedAttributes`, it resolves to the matching variation. For any other product type (simple, grouped, external, etc.), it returns the product as-is.

From `base/utils/variations/does-cart-item-match-attributes.ts`:

```ts
const { state: productsState } = store< ProductsStore >(
	'woocommerce/products',
	{},
	{ lock: universalLock }
);

const parentProductId = productsState.productVariations[ cartItem.id ]?.parent;
const productAttributes =
	productsState.products[ parentProductId ]?.attributes ?? [];
```

For variable products, `findProduct` returns `null` when no variation matches the given attributes. For simple, grouped, external, or any other non-variable product type, it returns the product itself.

### Patterns and pitfalls

-   **Always load before you bind.** If `wc_interactivity_api_load_product` was never called for the current `productId`, `state.mainProductInContext` resolves to `null` and directive bindings silently render empty.
-   **Prefer `productInContext`** for "whatever is currently being shown". Use `mainProductInContext` / `productVariationInContext` only when the distinction matters (e.g. rendering a variation-specific description vs. the parent title).
-   **`data-wp-context` sets local context.** Use it whenever the same block type can appear multiple times on a page for different products.
-   **Local context beats state.** If a block is wrapped in a `data-wp-context="woocommerce/products::{ ... }"` element, its `productId` / `variationId` override any globally-set values for descendants of that element. See `test/products.test.ts` for the exact precedence rules — notably, a context that has `productId` but no `variationId` key does **not** fall back to the global `variationId`.
-   **Keep the consent string in sync.** The literal string is defined in `ProductsStore::$consent_statement` (PHP) and `universalLock` (JS). They are intentionally different (loaders vs. store lock); copy-paste from this README or the source files.
-   **Do not extend this store from third-party code.** It is `lock: true` and private by design; anything here can change or disappear without notice.

---

## `woocommerce` store

The `woocommerce` Interactivity API store (`base/stores/woocommerce/`) is served as the script module `@woocommerce/stores/woocommerce`, and blocks load it from that id. It holds cart state and actions, with mutation batching for performance, exposes the product data of `woocommerce/products`, and resolves product scopes. This section covers that product data, product scopes, the `addCartItem` and `updateCartItem` outcome contract, and the once-per-cycle cross-cutting side effects below — it is not a write-up of the store's full state shape, its other actions, or the rest of the mutation batcher's internals.

### Product data

`state.products` and `state.productVariations` hold the same products and variations as the [`woocommerce/products` store](#woocommerceproducts-store), keyed by ID, in Store API format (`ProductResponseItem`, without `images`). An ID with no entry reads as `undefined` on the client and `null` on the server. The data is loaded the same way as for `woocommerce/products`, through the `ProductsStore` loaders, and it is read-only: nothing writes product data to the `woocommerce` store.

Read it in directives, on the server and the client:

```html
<div data-wp-interactive="woocommerce">
	<span data-wp-text="state.products.42.name"></span>
</div>
```

From PHP, while directives are processed, index the state by ID:

```php
$state   = wp_interactivity_state( 'woocommerce' );
$product = $state['products'][ $product_id ] ?? null;
```

From JS, with the `ProductDataState` type exported by `@woocommerce/stores/woocommerce`:

```ts
import type { ProductDataState } from '@woocommerce/stores/woocommerce';

const { state } = store< { state: ProductDataState } >(
	'woocommerce',
	{},
	{ lock: universalLock }
);

const product = state.products[ productId ];
```

For now the `woocommerce` store reads this data from `woocommerce/products` instead of holding a copy, so each record is sent to the page once. This has two consequences:

-   On the server, `products` and `productVariations` aren't arrays, so read them by ID only. `is_array()` is false for them, `foreach` finds no entries, and array functions such as `array_key_exists()` don't accept them (a `TypeError` on PHP 8). They exist only once a loader has loaded data in the request.
-   In the serialized interactivity data, `woocommerce` carries them as empty objects. The client reads the data once the `@woocommerce/stores/woocommerce` module loads, so a block that binds it must load that module.

### Product scopes

A *product scope* is a piece of markup about one product: a product form, a tile in a collection, a row of a grouped product. It declares its product in the `woocommerce` context, and the elements inside it read `state.productScope`: the product, its selected variation, its cart line and what the shopper has changed but not added to the cart yet. A directive bound to it renders the same value on the server and in the browser.

```html
<div data-wp-interactive="woocommerce">
	<div data-wp-context='{ "productId": 42, "scopeName": "hoodie-form" }'>
		<h2 data-wp-text="state.productScope.product.name"></h2>
		<input
			type="number"
			data-wp-bind--value="state.productScope.draftCartItem.quantity"
		/>
		<span data-wp-text="state.productScope.cartItem.quantity"></span>
		<button data-wp-bind--disabled="!state.productScope.productVariation">
			Add to cart
		</button>
	</div>
</div>
```

No block uses product scopes yet. The types below are exported by `@woocommerce/stores/woocommerce`: `ProductScope`, `DraftCartItem`, `ProductScopeRecord`, `ProductScopeRef` and `ProductScopesState`.

#### The context

All four props are optional.

| Prop          | Meaning                                                                                                                                                         |
| ------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `productId`   | The product the scope is about; for a variable product, the parent's id. A scope without it is about the product of `state.template`.                           |
| `variation`   | The selected attributes, as `[ { attribute, value } ]`, where `value` is the term's slug.                                                                       |
| `scopeName`   | The key of the scope's record in `state.productScopes`. Scopes with the same name share one record, so a scope must render the same name every time.            |
| `cartItemKey` | Pairs the scope with the cart line that has this key. The product still comes from `productId`, or from `state.template`, not from the line.                    |

A scope with no `scopeName`, declared or inherited, is read-only. It has no record: it reads the product and the selection its context declares, or the product of `state.template`, with quantity 1, and no record or seed reaches it. Every write through it throws a `TypeError`. So each scope that takes the shopper's input needs a `scopeName`, and scopes about different products, such as the tiles of a collection, each need their own: a record's product wins over the one the context declares.

A context inherits what the contexts around it declare. A scope nested in another scope, such as a row of a grouped product, therefore takes the outer scope's `scopeName`, `variation` and `cartItemKey` unless it declares its own, and a product or a selection written through it lands in the outer scope's context. A context that declares `productId` declares the other three props too, with `null` for none:

```html
<div data-wp-context='{ "productId": 31, "scopeName": "logo-collection", "variation": null, "cartItemKey": null }'>
	<div data-wp-context='{ "productId": 11, "scopeName": "logo-collection:11", "variation": null, "cartItemKey": null }'>
		…
	</div>
</div>
```

A nested `variation` list does not always replace the outer one: on the server the two lists merge entry by entry, where the browser takes the nested one. `null`, or a list with as many entries as the outer one, reads the same on both; a shorter list renders on the server with the outer scope's remaining entries.

After client-side navigation, the runtime keeps the context of an element it keeps, so the element can go on reading the previous page's `scopeName` or `productId`. Give a scope's element a `data-wp-key` that changes with what its context declares.

#### State

| Property                  | Notes                                                                                                                                                                                  |
| ------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `productScopes`           | Every scope's record, by scope name: `{ [ scopeName ]: { draftCartItem } }`. Read, replace and delete records here.                                                                    |
| `productScope`            | The scope the element's context declares. Its props are in the next table.                                                                                                             |
| `findProductScope( ref )` | The same object, read-only, for a product the element does not declare, such as a grouped product's child read from its parent's button. `ref` takes the context's props. Client only. |
| `template`                | `{ productId, variation }`: the product the Single Product template renders, and `productId: null` on any other page. Read-only. It follows client-side navigation.                   |

`state.productScope` stores nothing: each prop resolves when it is read, so read it again instead of keeping the object. A prop with no value reads `null`.

| Prop               | Writable | Notes                                                                                                                                                         |
| ------------------ | -------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `scopeName`        | No       | The key of the scope's record. `null` for a scope or a ref without a `scopeName`.                                                                             |
| `productId`        | Yes      | The product the scope is about.                                                                                                                               |
| `variation`        | Yes      | The selected attributes.                                                                                                                                      |
| `draftCartItem`    | Yes      | The item as it would be added to the cart: `id` and `variation` (the two props above), `quantity` (1 until it is written or seeded), and any extension prop. |
| `baseProduct`      | No       | `state.products[ productId ]`. For a variable product, the parent.                                                                                            |
| `productVariation` | No       | The variation in `state.productVariations` that the selection matches. `null` while the selection is empty, incomplete, or matches no loaded variation.       |
| `product`          | No       | `productVariation` when there is one, else `baseProduct`.                                                                                                     |
| `cartItem`         | No       | The scope's line in `state.cart.items`: the line with `cartItemKey`, else the line of `productVariation`, else the line with `productId`.                     |

`productId` and `variation` read from the record when it holds the field, then from the context, then, for a context without a `productId`, from `state.template`. A `null` selection is an emptied one, and the record holds it. A `null` product is no product: after `state.productScope.productId = null` the scope reads the product of `state.template`, if the page has one.

A ref without a `scopeName` reads the one record whose `id` is the ref's `productId` (and whose `variation` is the ref's, when it gives one). When no record or more than one matches, its `draftCartItem` reads the ref's own identity with quantity 1; `cartItem` and the product data resolve either way.

Product scopes resolve from data the page loaded:

-   **Load the product, and a variable product's variations, before you bind**, with the [`ProductsStore` loaders](#populating-state-php). `productVariation`, and so a variable product's `cartItem`, need `load_variations`. On the server `state.productScope` exists once a loader has run in the request.
-   `cartItem` reads `null` on a page that did not load the cart (`BlocksSharedState::load_cart_state`).

#### Writing to a scope

Assign through `state.productScope`. There are two kinds of write:

```ts
// The identity. Updates the record and the element's context.
state.productScope.variation = [
	{ attribute: 'Color', value: 'blue' },
	{ attribute: 'Logo', value: 'yes' },
];
state.productScope.productId = 42;

// The same two facts under the names `cart/add-item` uses. Same result.
state.productScope.draftCartItem.variation = [ … ];
state.productScope.draftCartItem.id = 42;

// Everything else on the item. Updates the record only.
state.productScope.draftCartItem.quantity = 2;
state.productScope.draftCartItem[ 'wc-gift-demo/message' ] = 'Happy birthday!';
```

-   The first write to a scope creates its record, `{ draftCartItem: { id, … } }`, at `state.productScopes[ scopeName ]`, with the `id` of the product the scope reads, and without `id` when it reads none.
-   Every element with the same `scopeName`, and `state.findProductScope( { scopeName } )`, reads the write at once.
-   Writing another `productId` empties the selection and keeps the quantity and the extension props. An emptied selection is kept in the record as `variation: null`.
-   `delete state.productScope.draftCartItem[ key ]` removes a prop from the record, so the scope reads its default again.
-   A scope without a `scopeName`, and the object `findProductScope` returns, throw a `TypeError` on a write, a `delete` included, and nothing changes.
-   To point an element at another record, as a product switcher does, change its context with `getContext( 'woocommerce' )` instead: set `scopeName` together with `productId` and `variation`. No record changes.

#### Seeding a record from PHP

A page can give a scope its initial input. A seeded `draftCartItem` must carry `id`:

```php
wp_interactivity_state(
	'woocommerce',
	array(
		'productScopes' => array(
			'hoodie-form' => array(
				'draftCartItem' => array(
					'id'       => 42,
					'quantity' => 2,
				),
			),
		),
	)
);
```

The scope reads the seed on the server and in the browser until the shopper writes to it. In the browser, `getServerState( 'woocommerce' ).productScopes` holds the current page's seeds.

#### Records and client-side navigation

Records are kept in memory, so they survive client-side navigation and are gone after a full page load, which starts from the page's seeds.

When the shopper navigates client-side to a page that seeds a scope name that already has a record, the record keeps every field it holds, and the seed fills the fields it lacks. A quantity the shopper typed stays, and so does a selection the shopper emptied. A form that must start from its server defaults on each page uses a `scopeName` of its own.

The product is one of those fields. The first write to a scope puts the product it reads in the record, also when that product came from `state.template`, and from then on the scope reads the record's product on every page. So a scope that reads the template's product needs a `scopeName` specific to that product, or it keeps showing the first product after the shopper navigates to another product's page.

The store never clears a record: not after an add to the cart, and not on navigation. Each block decides when its draft goes.

#### Naming a scope in PHP

`ProductScopes::get_scope_name()` (`src/Blocks/SharedStores/ProductScopes.php`) turns a form name into a `scopeName`. Like the store, it is internal, and no block calls it yet.

```php
// For this page only: the same on every render of the page, including after paging, sorting or filtering.
$scope_name = ProductScopes::get_scope_name( 'hoodie-form' );

// For every page: the same on every page.
$scope_name = ProductScopes::get_scope_name( 'hoodie-form', false );
```

-   Calls with the same form name and the same choice get the same name, wherever on the page they are made, so two surfaces that give one form name share one record. To keep two scopes apart, such as two copies of one block, give them different form names.
-   A name for this page only differs on another page: another product, archive, search or page. It stays the same when the shopper pages, sorts or filters, or when the cart refreshes the page.
-   The form name is used exactly as given, so `Hoodie-form` and `hoodie-form` are two names. Build it from data that is the same on every render.

Every name starts with `wc:` and is never `wc:` itself, so a named scope never shares the record of scopes that declare none.

#### Adding a draft to the cart

Pass the draft's `id`, `quantity` and `variation` to `addCartItem`:

```ts
const { id, quantity, variation } = state.productScope.draftCartItem;
if ( id !== null ) {
	yield actions.addCartItem( { id, quantity, variation } );
}
```

`addCartItem` always takes a payload: called without one, it does not read the scope's draft. The request carries those three props only: the draft's extension props, such as `'wc-gift-demo/message'`, are not posted. The call leaves the record as it was.

Read the draft from the scope, not from its record. A record holds only what was written or seeded: it lacks a selection that comes from the context or the template, so adding a variable product from it can fail.

#### Resetting a scope

Reset a scope in two steps, in this order:

```ts
const { scopeName } = state.productScope;
const seed = getServerState( 'woocommerce' ).productScopes?.[ scopeName ];

// 1. Write the selection back through the scope, so the context gets it too.
state.productScope.variation = seed?.draftCartItem?.variation ?? null;

// 2. Delete the record, or replace it with the seed.
if ( seed ) {
	state.productScopes[ scopeName ] = seed;
} else {
	delete state.productScopes[ scopeName ];
}
```

Deleting the record alone does not reset the scope. A `productId` or `variation` written through the scope is also in the element's context, and the scope reads it from there once the record is gone. A form that lets the shopper change its product writes `productId` back the same way, before the selection. A form whose first selection is declared in its context, not seeded, writes that selection back in step 1, where `null` would drop it.

### The `addCartItem` and `updateCartItem` outcome contract

`addCartItem` and `updateCartItem` return `Promise< CartItemOutcome >`, a structured per-call outcome:

```ts
export type CartItemError = {
	/** Server error code for a per-item rejection (e.g. `woocommerce_rest_product_out_of_stock`),
	 *  or the batcher's `unknown_error` fallback. Absent on whole-batch/transport failures. */
	code?: string;
	/** Human-readable failure description. Always present. */
	message: string;
};

export type CartItemOutcome =
	| { success: true }
	| { success: false; error: CartItemError };
```

Both types are exported from the `woocommerce` store's module, `@woocommerce/stores/woocommerce`, and reach consumers through a type-only import:

```ts
import type { CartItemOutcome } from '@woocommerce/stores/woocommerce';
```

**Both actions are fire-and-forget.** Neither rejects because of a request or server failure — every request path, whether the Store API accepts or rejects it, resolves with an outcome instead of throwing. `updateCartItem` rejects only when called without a `key`, before sending anything.

Read the outcome from a consuming generator:

```ts
const outcome = ( yield cartActions.addCartItem( {
	id,
	quantity,
} ) ) as CartItemOutcome;

if ( ! outcome.success ) {
	// outcome.error.code   — may be absent (e.g. transport/whole-batch failures)
	// outcome.error.message — always present
	return;
}
```

**`success: true` means the Store API accepted the request — nothing more needs checking.** That includes a brand-new standalone cart line (e.g. a bundle/booking/add-on "meta" line) as much as an incremented existing line, and a silently server-normalized quantity (capped to a maximum, bumped to a minimum/multiple, or forced to one for a sold-individually product) as much as an exact one. The same holds for an update the server applies at a different quantity than the one requested. A caller never needs to inspect or diff cart lines to interpret the outcome.

**Attribution is per-call, never per-batch.** When several `addCartItem` or `updateCartItem` calls are dispatched within the same tick and coalesced into one `wc/store/v1/batch` request, or issued one after another in a loop, each call's outcome reflects only that call's own request — never a shared or last-write-wins value from a sibling call, even when calls in the same batch land different outcomes (one accepted, another rejected).

**`addCartItem` only adds.** It takes an `AddCartItemPayload` — `{ id, quantity?, variation? }`, where a `null` `variation` means no selection — and always posts to `add-item`, where `quantity` is the amount to add (1 when omitted), never the line's new total. A numeric string such as `"2"` in `quantity` is added as the number it holds: the line shown rises by 2 and the request posts the number 2. `batchAddCartItems` takes the same payload for each item and reads its `quantity` the same way. To set a cart line's quantity, call `updateCartItem( { key, quantity }, options? )`, which posts to `update-item`.

**Both actions take `{ showCartUpdatesNotices }`**, which defaults to `true`. Set to `false`, an accepted request shows no notice for lines the server changed or removed and no notice for the response's `cart.errors`, and the notices already shown stay. A rejected request shows its error notice either way.

**`removeCartItem` and `batchAddCartItems` do not share this contract.** Both are typed `Promise<void>` and swallow their own request errors: a failed request shows an error notice and the call still resolves. Don't assume parity when touching either of them.

For a worked example, see `onClickMoveToCart` in `saved-for-later/frontend.ts` and `onClickAddToCart` in `wishlist/frontend.ts` — both read the outcome and gate a destructive list-removal on `outcome.success`.

### Once-per-cycle cross-cutting side effects

The store emits three cart-wide side effects whenever a mutation succeeds:

-   the cross-store sync event (`wc-blocks_store_sync_required`, `detail.type: 'from_iAPI'`), which drives the legacy `@wordpress/data` cart store's `GET /wc/store/v1/cart` resync (notice suppression and per-line pending flags included);
-   the legacy `wc-blocks_added_to_cart` event (payload `{ preserveCartData: true }`), consumed outside this store;
-   the screen-reader "added to cart" announcement, made only when the store is configured with an `addedToCartText` message.

These fire **exactly once per mutation batch cycle, not once per request**. When the mutation batcher (`woocommerce/cart/mutation-batcher.ts`) coalesces several concurrent mutations — e.g. N concurrent `addCartItem` calls issued in the same tick — into one processing cycle and one `/wc/store/v1/batch` request, each of the three effects fires only once for that cycle, not once per coalesced request. Before this mechanism existed, each of the three effects was wired per request rather than per cycle, so N coalesced mutations produced N sync events (N redundant resync GETs), N legacy events, and N announcements; a single successful mutation still produces exactly one of each, unchanged.

**Mechanism.** Every action that calls `sendCartRequest` attaches a per-request `meta: { quantityChanges, origin }` (type `CartMutationMeta`) describing that one mutation: `quantityChanges` is its contribution to the sync event's payload (`productsPendingAdd` / `cartItemsPendingQuantity` / `cartItemsPendingDelete`), and `origin` is `'add'` (set by `addCartItem` and `batchAddCartItems`, which post to `add-item`, and by `updateCartItem`, which posts to `update-item`) or `'remove'` (set by `removeCartItem`). The batcher carries `meta` through unchanged and, once a cycle settles — synchronously, after the cycle's server state is committed (or rolled back) and before the queue's `isProcessing` state clears — invokes the mutation queue's `onCycleSettled` config callback exactly once, with one `{ success, meta }` entry per request in the cycle. The `onCycleSettled` callback built into the queue passed to `createMutationQueue` inside `sendCartRequest` is the single place in `woocommerce/cart/actions.ts` that emits the three effects; no action emits them itself.

**Gates.** The callback applies three rules to the cycle's successful entries (`entry.success && entry.meta`):

-   **No successful entry** (every mutation in the cycle failed) → nothing fires: no sync event, no legacy event, no announcement.
-   **At least one successful entry, of any origin** → exactly one sync event, whose `quantityChanges` is the union of every successful entry's `quantityChanges` (via the module-level `mergeQuantityChanges` helper — duplicates collapsed, a key absent from every entry stays absent). A mixed cycle of successful adds and removes still fires only one sync event, carrying both the added product ids and the removed line keys.
-   **At least one successful entry with `origin: 'add'`** → exactly one legacy event and one announcement, in addition to the sync event above (the legacy event dispatches before the sync event, preserving the existing relative order). A remove-only cycle — however many concurrent removals — still fires the sync event, but never the legacy event or the announcement.

Per-item error notices and each action's own info-notice update (including its `removeOthers` behavior) are untouched by this mechanism — they remain per-action and per-item, raised from each action's own request handling, not collapsed into the once-per-cycle effects.

**`batchAddCartItems`.** A single `batchAddCartItems` call is just a cycle whose requests all originate from one call, so it goes through the exact same `onCycleSettled` mechanism as `addCartItem`/`removeCartItem`: each item submits its own `meta` (all `origin: 'add'`), and the call still produces one sync event, one legacy event, and one announcement when at least one item succeeds. Its merged sync `quantityChanges` is the union of only the *successful* items' entries — a failed item contributes nothing, since it made no server change.

**Stays internal.** This is purely store-side wiring: no new option, export, or event was added for consumers to orchestrate or suppress these effects. `addCartItem`, `updateCartItem` and `batchAddCartItems` expose only their `showCartUpdatesNotices` option, which does not touch these three effects, and the `woocommerce` store remains private — see the note at the top of this file.
