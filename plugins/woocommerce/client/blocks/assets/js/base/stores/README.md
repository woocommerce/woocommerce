# WooCommerce Interactivity API stores

This folder contains the Interactivity API (iAPI) stores that WooCommerce blocks use on the frontend. All stores here are **locked** (`lock: true`) and private by design — they are not intended for third-party extension, and removing or changing their state is **not** a breaking change. See the "Interactivity API Stores" section in `client/blocks/CLAUDE.md` and the [WordPress Private Stores reference](https://developer.wordpress.org/block-editor/reference-guides/interactivity-api/api-reference#private-stores).

Stores in this folder:

-   [`woocommerce/products`](#woocommerceproducts-store) — server-populated cache of product and variation data in Store API format.
-   [`woocommerce`](#woocommerce-store) — loaded from the `@woocommerce/stores/woocommerce` script module; the product and variation data of `woocommerce/products`, read-only, [product scopes](#product-scopes), and cart state and actions (with mutation batching for performance). `addCartItem` and `updateCartItem` resolve with a structured per-call outcome (`CartItemOutcome`), and the store's cross-cutting side effects (sync event, legacy event, screen-reader announcement) fire exactly once per batch cycle, not once per request — see below.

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

The `woocommerce` Interactivity API store (`base/stores/woocommerce/`) is served as the script module `@woocommerce/stores/woocommerce`, and blocks load it from that id. It holds cart state and actions, with mutation batching for performance, and exposes the product data of `woocommerce/products`. This section covers that product data, product scopes, the `addCartItem` and `updateCartItem` outcome contract, and the once-per-cycle cross-cutting side effects below — it is not a write-up of the store's full state shape, its other actions, or the rest of the mutation batcher's internals.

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

A product scope tells the blocks inside an element which product they are about, which attributes the shopper has selected, what the shopper has typed but not yet added to the cart, and which cart lines are that product's. Blocks read and write it through `state.productScope`, on the server and the client alike, so the server prints what the browser renders first. The store stays locked: this section describes how WooCommerce blocks use it.

#### Declaring a scope

An element declares a scope with one `productScope` object in its `woocommerce` context, always with all four keys, `null` for none:

```html
<div
	data-wp-interactive="woocommerce"
	data-wp-key="tshirt-22-blue-tshirt-page"
	data-wp-context='{"productScope":null}'
	data-wp-context---product-scope='{"productScope":{"productId":22,"variation":[{"attribute":"Color","value":"blue"}],"scopeName":"tshirt-page","cartItemKey":null}}'
>
	<span data-wp-text="state.productScope.product.name"></span>
</div>
```

The first `data-wp-context` resets the enclosing scope, which [WordPress versions that merge nested contexts recursively](#declaring-scopes-on-wordpress-versions-that-merge-nested-contexts-recursively) need.

-   `productId` is the product. An id given as text, such as one from a data attribute, is read as its number. With `null`, the scope takes its product, selection and (unless it declares its own) name from `state.template`, which the server seeds for the page.
-   `variation` is the selection, a list of `{ attribute, value }`: the attribute's label, as the product's record names it (`Color`, `Tamaño`), and the term's slug. A name such as `attribute_pa_tamano` matches nothing when the label isn't the slug. A list filtered in PHP needs no `array_values()`: the object JSON makes of it is read as the list of its entries, and empty entries are left out. A list sorted with its keys kept needs it to stay in that order, since the entries are read in the order of their keys. A slug that PHP prints as a number, such as `8`, is read as its text.
-   `scopeName` names the scope's record in `state.productScopes` (see below). A scope without a name is read-only. Use a name for one product only, above all in `state.template`: a record keeps its product, so with one name for every product page, the page reached by client-side navigation shows the product written on the previous one.
-   `cartItemKey` is a cart line's key. With a `null` `productId`, it makes the element a cart row.

A missing key reads as `null`, so a declaration without a `productId` and a `cartItemKey`, such as one with only a `variation`, silently takes the page's product.

A nested declaration replaces the outer one whole: an inner scope reads none of the outer scope's keys. A form with a preselected variation inside a tile therefore repeats the tile's whole declaration, name included, with its own selection: a quantity set in the tile keeps the preselection, and a selection written in either one shows in both. The element that declares a scope carries a `data-wp-key` that changes with everything it declares, the selection included, so client-side navigation never reuses the element for another declaration. In a list, the list's `data-wp-each-key` plays that role. An element that declares nothing needs no key: in the browser, `state.template` is read-only and always reads the current page's server state, so after client-side navigation it is the new page's template.

#### Reading a scope

`state.productScope` resolves the nearest declaration:

-   `scopeName` is the declared name, else the template's name for a scope that takes its product from the template, else `null`.
-   `productId` and `variation` are the record's, else the declaration's, else the template's. A declared or template selection belongs to its product: over a record of another product, `variation` is `null` until one is written. To list a selection with `data-wp-each`, give it a `data-wp-each-key` such as `context.entry.attribute`, since each read gives new entries.
-   `draftCartItem` is `{ id, variation, quantity, …extension props }`: what the shopper has picked and typed, shaped as `add-item` takes it. `quantity` is 1 until written. In a cart row it is `null`.
-   `isCartRow` is `true` in a cart row and `false` everywhere else.

The rest splits into a catalog half and a cart half, which never stand in for each other:

-   `baseProduct` (catalog) is `state.products[ productId ]`, or `null`.
-   `productVariation` (catalog) is the variation the selection matches, as `woocommerce/products`' `findProduct` matches it, or `null`.
-   `product` (catalog) is `productVariation` when there is one, else `baseProduct`.
-   `cartItems` (cart) is the lines the Product Button counts for this product and selection, in cart order. Lines that belong to another line (`parent_item_key`) are left out, and a variable product with no matching variation has none.
-   `cartItem` (cart) is, with a declared `cartItemKey`, the line with that key; without one, the only line of `cartItems` when there is exactly one. Otherwise it is `null`.

A cart line shows its attribute labels and term names formatted for HTML, so some differ from the product record's: those with an apostrophe, a quotation mark or double prime (`10"`), an ampersand, a hyphen between spaces ("6 - 12 months"), an `x` between digits ("8x10") or three dots. While such a line is in the cart, the scope of a tile for its variation has a `null` `cartItem` and empty `cartItems`. In the line's cart row, for an attribute whose label is formatted, `variation` carries the formatted label and the term's name as the line shows it, not its slug. An attribute whose label is unchanged keeps its slug, unless its term name is formatted and the variation accepts any value of it. A selection without the record's label or slug may match no variation.

Catalog properties are records the page loaded through the `ProductsStore` loaders; nothing is fetched, so an unloaded product reads `null`.

#### Writing a scope

Assigning `productId`, `variation`, or any key of `draftCartItem` writes the scope's record and nothing else; the declaration and the template are never written. The record is `state.productScopes[ scopeName ]`, so every scope with the same name shares it, across client-side navigation too. A full page load starts with no records except those the server seeds.

```ts
import type { ProductScopesState } from '@woocommerce/stores/woocommerce';

const { state } = store< { state: ProductScopesState } >(
	'woocommerce',
	{},
	{ lock: universalLock }
);

// In an action of an element inside the scope.
const { productScope } = state;
productScope.variation = [ { attribute: 'Color', value: 'green' } ];
// A cart row has no draft.
if ( productScope.draftCartItem ) {
	productScope.draftCartItem.quantity = 2;
	productScope.draftCartItem.gift_message = 'Happy birthday';
}
```

-   The first write creates the record with the scope's product, if it has one, and what was written. Until a selection is written, the record says nothing about it, so scopes that share a name each keep the selection they declare for that product. The store keeps its own copy of an assigned selection.
-   To change a selection, assign a new list; do not change the one you read. It is a copy, so a change made in it reaches no scope and no record.
-   An id written as text, such as the value of a `<select>`, is stored as its number.
-   Writing a different `productId` leaves the scope with no selection until one is written, whatever it declares, and keeps the record's quantity and extension props.
-   Writing `null` as the product, or anything else that is not a positive number or the text of one, means that nothing is chosen, and the record holds `null`. An empty text, 0, `"0"`, `false` and a text that is not a number all count, so the value of a `<select>`'s placeholder can be written as it is, also when the option has no `value` and gives its label. Then every scope of the name has no product, selection or cart line, whatever it declares, and adding its draft is refused. Two ways lead back to the declared product: deleting the record, which brings back the declared selection too, or writing that product's id, which leaves the scope with no selection.
-   Deleting an extension prop from `draftCartItem` removes it from the record, and deleting `quantity` returns it to 1. Deleting `id` or `variation` throws; write them instead.
-   To return a scope to its declaration or the template, delete its record: `delete state.productScopes[ scopeName ]`.
-   A scope without a name, every cart row included, is read-only: each assignment throws and changes nothing.

To add the draft to the cart, pass it to `addCartItem` (or to `batchAddCartItems` with other items); every extension prop is posted with it, and the record stays as it was. The add takes the draft as it is when the action is called, so the block can change it or delete its record at once. Clearing the record after an add is the block's choice.

```ts
const { draftCartItem } = state.productScope;
if ( draftCartItem ) {
	yield cartActions.addCartItem( draftCartItem );
}
```

A tile's "+" adds through `addCartItem` too, rather than updating `cartItem`: when the product is in the cart in two lines, `cartItem` is `null`, and an add lands where the server puts it.

#### Keeping a scope

A scope kept in a variable, or its `draftCartItem` kept on its own, shows the current state in the browser: each property gives what it resolves to when it is read, whoever changed the record, the cart or the loaded products. What a property returned, such as a `product` or a `cartItem` kept in its own variable, isn't live: read it from the scope again.

Keep a scope or its draft in a JavaScript variable, not in a context or a store's state, where the runtime keeps what it first read of each property. There, keep the `scopeName` and read the scope through `state.findProductScope`, passing the name with the rest of the declaration.

Which scope it is stays fixed. After its element's declaration changes, as with a product switcher, or after client-side navigation to a page with another template, a kept scope still reads, writes and adds the product it had; read `state.productScope` again for the new one.

`state.productScope` is the scope of the element whose directive or action is running, so reading it in a timer or a promise callback throws, unless the callback is wrapped in `withScope()`. An `async` action throws in the same way after an `await`; a generator action can read it after a `yield`. Keep the scope before waiting:

```ts
const { productScope } = state;
setTimeout( () => {
	if ( productScope.draftCartItem ) {
		productScope.draftCartItem.quantity = 1;
	}
}, 1000 );
```

#### Cart rows

A cart row is a read-only scope identified by its line, declared as `{ "productId": null, "variation": null, "scopeName": null, "cartItemKey": "<line key>" }`. Its `cartItem` is that line and `cartItems` holds only it; its `productId` and `variation` are the line's product and selection, resolved from the loaded catalog records. A row never reads the template or an enclosing declaration, and with a key that names no line, `productId`, `variation`, the catalog properties and `cartItem` read `null` and `cartItems` is empty.

A row has no draft: `draftCartItem` is `null`, and a directive bound to one of its keys, such as `state.productScope.draftCartItem.quantity`, prints nothing, on the server and in the browser. A row's quantity is `cartItem.quantity`, changed with `updateCartItem`.

A block in a cart row binds what the line shows and charges from `cartItem` (`cartItem.name`, `cartItem.prices`, `cartItem.images`). `product` and the row's `productId` and `variation` can be `null` until a block loads that product, for example for a line added in the browser. So a block that binds `product` isn't expected to work unchanged in a row: a block meant for both a row and a tile branches on `state.productScope.isCartRow`, or binds a getter that does; otherwise each place has its own block.

List the cart rows with `state.cartItemScopes`, one declaration per keyed line, in cart order. `data-wp-each-key` is required, so rows of unchanged lines keep their elements when another line changes:

```html
<ul data-wp-interactive="woocommerce">
	<template
		data-wp-each--product-scope="state.cartItemScopes"
		data-wp-each-key="context.productScope.cartItemKey"
	>
		<li data-wp-text="state.productScope.cartItem.name"></li>
	</template>
</ul>
```

A loop over `state.cart.items` is not a list of rows: its items declare no scope, so `state.productScope` inside it is the enclosing scope or the page's product, the same in every item.

A line appears as a row once the server has answered its add; a pending line has no key and no row.

#### Client-rendered lists

A list a block renders in the browser, such as search results, is a list of `productScope` objects, each with all four keys, iterated with `data-wp-each--product-scope` in the `woocommerce` namespace and keyed by whatever identifies an item:

```ts
store(
	'woocommerce',
	{
		state: {
			get searchResults() {
				return resultIds.map( ( productId ) => ( {
					productId,
					variation: null,
					scopeName: `search-${ productId }`,
					cartItemKey: null,
				} ) );
			},
		},
	},
	{ lock: universalLock }
);
```

```html
<template
	data-wp-each--product-scope="state.searchResults"
	data-wp-each-key="context.productScope.scopeName"
>
	<li data-wp-text="state.productScope.product.name"></li>
</template>
```

Each item is a scope like any other: it reads, writes and adds its own draft.

#### Reading another scope

`state.findProductScope( ref )` returns the scope a declaration `ref` would resolve, with the same properties and write rules as `state.productScope`, without reading the context. A parent reads a child with the child's whole declaration, selection included, so it sees what the child sees; for example, a grouped product's button reads each child row's draft before adding it:

```ts
const child = state.findProductScope( {
	productId: 31,
	variation: null,
	scopeName: 'logo-collection-31',
	cartItemKey: null,
} );
```

Without a `scopeName`, a ref that gives a product resolves its product, variation and cart lines, but has no record, whatever records hold that product: its `quantity` is 1 and it is read-only. To read what the shopper typed, pass the scope's name.

#### On the server

The same members are closures in `wp_interactivity_state( 'woocommerce' )`, registered whenever a `ProductsStore` loader runs or the cart state is loaded, so directives such as `data-wp-text="state.productScope.product.name"` print the client's first render. The products and variations in them are the records the loaders store: arrays whose listed variations, attributes, terms and prices are objects (`$scope['product']['prices']->price`). PHP derived state reads another scope with the `findProductScope` closure:

```php
$state = wp_interactivity_state( 'woocommerce' );
$scope = $state['findProductScope']( array( 'productId' => 22, 'variation' => null, 'scopeName' => 'tshirt-page', 'cartItemKey' => null ) );
```

A server seeds records and the page's template the same way. A record without an `id`, such as one with only a quantity, leaves each scope its declared product until the first write, which records the product of the scope that writes. One with a `null` `id` gives the scope no product:

```php
wp_interactivity_state(
	'woocommerce',
	array(
		'productScopes' => array(
			'tshirt-page' => array( 'draftCartItem' => array( 'id' => 22, 'quantity' => 2 ) ),
		),
		'template'      => array( 'productId' => 22, 'variation' => null, 'scopeName' => 'tshirt-page' ),
	)
);
```

### Declaring scopes on WordPress versions that merge nested contexts recursively

WordPress 7.1 and 7.2 merge a nested `data-wp-context` into the enclosing one recursively on the server, so a nested `productScope` inherits keys and selection entries from the outer one, and the server prints values the browser does not. Until every supported WordPress version merges nested contexts per key, declaring markup works around it:

-   An element that declares a scope puts `{"productScope":null}` in its plain `data-wp-context` and the object in `data-wp-context---product-scope` on the same element. The reset makes the server's merge start from nothing; the browser reads the object either way.
-   An element that holds a server-rendered `data-wp-each--product-scope` list puts `{"productScope":null}` in its `data-wp-context`. The list of `state.cartItemScopes` needs none, because its items declare every key with a `null` selection.

```html
<div
	data-wp-key="tshirt-22-blue-tshirt-page"
	data-wp-context='{"productScope":null}'
	data-wp-context---product-scope='{"productScope":{"productId":22,"variation":[{"attribute":"Color","value":"blue"}],"scopeName":"tshirt-page","cartItemKey":null}}'
></div>
```

The workaround lives only in declaring markup; neither the store nor the server closures know about it. To remove it, declare the object in the plain `data-wp-context` again and drop the resets; no name, shape or behavior of the store changes.

### The `addCartItem` and `updateCartItem` outcome contract

`addCartItem` and `updateCartItem` return `Promise< CartItemOutcome >`, a structured per-call outcome:

```ts
export type CartItemError = {
	/** Server error code for a per-item rejection (e.g. `woocommerce_rest_product_out_of_stock`),
	 *  or the batcher's `unknown_error` fallback. Absent on whole-batch/transport failures. */
	code?: string;
	/** Human-readable failure description, as HTML. Always present. */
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

**Both actions are fire-and-forget.** Neither rejects because of a request or server failure — every request path, whether the Store API accepts or rejects it, resolves with an outcome instead of throwing, and so does `addCartItem` whatever its payload holds. `updateCartItem` rejects only when called without a `key`, before sending anything.

Read the outcome from a consuming generator:

```ts
const outcome = ( yield cartActions.addCartItem( {
	id,
	quantity,
} ) ) as CartItemOutcome;

if ( ! outcome.success ) {
	// outcome.error.code   — may be absent (e.g. transport/whole-batch failures)
	// outcome.error.message — always present, as HTML
	return;
}
```

`error.message` is HTML, as the error notices show it, so it can hold entities such as `&#039;`. `data-wp-text` would print them as they are.

**`success: true` means the Store API accepted the request — nothing more needs checking.** That includes a brand-new standalone cart line (e.g. a bundle/booking/add-on "meta" line) as much as an incremented existing line, and a silently server-normalized quantity (capped to a maximum, bumped to a minimum/multiple, or forced to one for a sold-individually product) as much as an exact one. The same holds for an update the server applies at a different quantity than the one requested. A caller never needs to inspect or diff cart lines to interpret the outcome.

**Attribution is per-call, never per-batch.** When several `addCartItem` or `updateCartItem` calls are dispatched within the same tick and coalesced into one `wc/store/v1/batch` request, or issued one after another in a loop, each call's outcome reflects only that call's own request — never a shared or last-write-wins value from a sibling call, even when calls in the same batch land different outcomes (one accepted, another rejected).

**`addCartItem` only adds.** It takes an `AddCartItemPayload` — `{ id, quantity?, variation?, …extension props }` — and always posts to `add-item`, where `quantity` is the amount to add (1 when omitted), never the line's new total. A numeric string such as `"2"` in `quantity` is added as the number it holds: the line shown rises by 2 and the request posts the number 2. A `null` or empty `variation` is left out of the request. A payload that names no product — a cart row's `null` draft, or an `id` that is missing or not a positive whole number, such as the `null` of a scope with no product, 0 or an empty text — is refused with an error notice and a failed outcome whose code is `missing_product`: nothing is posted and no line is shown. An `id` given as text is added as its number. A payload that cannot be sent as JSON, such as one with a prop that refers back to itself, a `BigInt` or a `toJSON` that gives no object, or whose `variation` is not a list of entries, is refused in the same way with the code `invalid_payload`, and the console shows what failed. `batchAddCartItems` shows the notice and adds the other items. Given something that is not a list, it adds nothing, shows no notice and logs a `console.error`. Every other key of the payload, such as a plugin's gift message, is posted to `add-item` as it is, so a scope's `draftCartItem` can be passed whole; the pending line shown until the server answers holds only `id`, `quantity` and its own copy of `variation`. A variable product's id with a selection, as a scope's `draftCartItem` carries it, is matched to the variation the selection picks when the page loaded that product: the line of that variation already in the cart rises, or the pending line takes the variation's id. The add counts in the scope's `cartItems` at once when the page also loaded the variation's record and the line that rises isn't another line's child. Without that record the scope has no variation, so `cartItems` never counts the line; a child line shows the rise until the server answers, and `cartItems` counts the add from then on. `batchAddCartItems` takes the same payload for each item and reads it the same way. To set a cart line's quantity, call `updateCartItem( { key, quantity }, options? )`, which posts to `update-item`.

**Both actions take `{ showCartUpdatesNotices }`**, which defaults to `true`. Set to `false`, an accepted request shows no notice for lines the server changed or removed and no notice for the response's `cart.errors`, and the notices already shown stay. A rejected request shows its error notice either way.

**`removeCartItem` and `batchAddCartItems` do not share this contract.** Both are typed `Promise<void>` and swallow their own request errors: a failed request shows an error notice and the call still resolves. Don't assume parity when touching either of them.

For a worked example, see `onClickMoveToCart` in `saved-for-later/frontend.ts` and `onClickAddToCart` in `wishlist/frontend.ts` — both read the outcome and gate a destructive list-removal on `outcome.success`.

**Error notices show the error's own message.** An error the server answered shows the server's message, whatever its code. The add actions' own refusals take theirs from `errorMessages` in the `woocommerce` namespace's config, where `BlocksSharedState::load_cart_state()` publishes the translated text of `missing_product` and `invalid_payload`, so a page that doesn't load the cart shows them in English.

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
