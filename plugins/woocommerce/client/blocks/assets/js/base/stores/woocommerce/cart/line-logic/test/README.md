# Cart line logic: covered cases and parity tests

`computeChange` and `replayChanges` (`../index.ts`) return the cart lines, their quantities, the line each names as its parent, `items_count` and a product's quantity in the cart that the Store API cart routes return when only WooCommerce's own callbacks run on the cart's hooks. Where their inputs don't establish a value, `computeChange` returns `CANT_TELL`, and `replayChanges` keeps the value the earlier changes gave it and marks it `stale`. This file states which cases they cover and which they can't tell. Each case below names the parity cases that exercise it, and `coverage.ts` checks the names against `parity-cases.json`.

## Outside the results

- Callbacks other than WooCommerce's own on the cart's hooks, such as quantity filters or an extension's item data. The server's permissions keep the values they can change from being predicted.
- Product types whose classes change prices, limits or stock behavior. The logic treats any product as core code does, and the permissions keep these types from being predicted.
- Server state the inputs don't show: stock or reservations that changed since the product data or the last answer, remaining stock that other shoppers' checkouts hold in full (the product data then shows the stock quantity as the maximum), a product that stopped being purchasable, a change made in another tab, and a quantity the server lowers at the start of a request because stock dropped.

## Covered

Each value a change can change is the server's, except the list of lines after an add that creates a line: the logic never returns a line the server hasn't, so that list is `CANT_TELL`.

- An add of a product with no line creates a line at the end of the cart. Cases: `add-new-line`, `two-adds-of-new-product`.
- An add grows the line an add without item data created, also when that add is still pending. A line that carries item data isn't grown: the add creates its own line. Cases: `add-grows-plain-line`, `two-adds-of-new-product`, `plain-add-next-to-line-with-item-data`.
- An add of a variation posted as the Add to cart with options form posts it: attribute names as labels, lowercase labels, meta keys or taxonomy names, values as term slugs or custom values, values outside ASCII, and fixed values left out. Each value of an "any" attribute gets its own line, an empty one included, also for a variation listed after a disabled one with the same values. Cases: `add-grows-variation-line`, `add-any-variation-creates-line-per-selection`, `add-any-variation-with-empty-value`, `add-variation-with-non-ascii-option`, `add-any-variation-after-disabled-one`, `quantity-in-cart-as-product-button-counts`.
- An add of a sold-individually product creates a line of 1, whatever whole quantity is posted, 0 included, and a second add is rejected. Cases: `sold-individually-add-above-one`, `two-adds-of-new-sold-individually-product`, `add-zero-quantity`, `add-to-line-at-maximum`.
- An add past a line's maximum, or past the remaining stock of a product whose maximum isn't 9999, is rejected, whether it would create a line or grow one. Cases: `add-to-line-at-maximum`, `add-past-remaining-stock`.
- An add of a product the product data shows as not purchasable or out of stock, or of 0 of a product that isn't sold individually, is rejected. Cases: `add-not-purchasable-or-out-of-stock`, `add-zero-quantity`.
- An update to a whole quantity within the line's limits sets it, and one outside them is rejected. Cases: `update-and-remove-lines`, `update-outside-line-limits`, `child-line-counts-in-items-count`.
- A removal drops its line, the other lines keep their order, and the lines that named it as their parent name none. Adds, updates and removals of other lines leave each line's parent as it was, and a line an add creates names none. Cases: `update-and-remove-lines`, `remove-parent-line`, `parent-line-through-each-kind`.
- An update or removal of a line an earlier change removed is rejected. An add can create that line again, with the same key, at the end of the cart. Cases: `remove-then-update-and-remove-again`, `remove-then-add-same-product`.
- `items_count` counts every line, child lines included. A product's quantity in the cart counts as the Product Button counts it: lines with and without item data, no child lines, and variation lines that match the selection, an empty "any" value included. Cases: `child-line-counts-in-items-count`, `quantity-in-cart-as-product-button-counts`, `add-any-variation-with-empty-value`, `remove-parent-line`.
- Changes posted as the parts of one Store API batch, as the store sends them, apply in order, each to the cart the parts before it leave. Cases: `batch-add-then-add-to-the-line`, `batch-update-then-remove`, `batch-one-change-of-each-kind`.
- The replay applies the changes in order, and a rejected change leaves the cart as it was. A value stops at the first change that the permissions don't allow for it, whether or not the change changes it, or after which it can't be told. The permissions name the list of lines (`items`), line quantities (`items.*.quantity`), parent lines (`items.*.parent_item_key`) and `items_count`. A product's quantity in the cart has no name: it stops at the first change for which they don't allow line quantities, parent lines and the list of lines, or `items_count` in place of the list for an add that creates a line. A selection's quantity in the cart also reads how the server shows each variation line's attributes, which every answer shows again and no permission names. So it stops at the first change while the cart holds a line of the selected variation before or after it, and it goes on through changes with no such line. The quantity without a selection goes on as any other value does. The values a later change changes can't be told when its outcome depends on a value an earlier change's list didn't allow. A list that allows line quantities and `items_count` but not the list of lines, as the server's list for an add that creates a line does, leaves no line unseen, so later adds are still predicted. A line's own list decides for every value of a change on that line, and a product type's own list for an add of that type. An add whose line the logic can't establish is predicted only when the lists of every line it may grow allow it, and those of every product type when its type is unknown. Cases: `add-new-line`, `two-adds-of-new-product`, `add-any-variation-creates-line-per-selection`, `add-grows-variation-line`, `add-past-remaining-stock`, `replay-stops-value-at-change-it-may-not-predict`, `replay-without-permission`, `line-list-stops-update`, `line-list-predicts-removal`, `quantity-in-cart-as-product-button-counts`.

## Can't tell

Each value a change of these kinds can change is `CANT_TELL`, or `stale` in the replay. The other values keep their values.

- An add that would take a product past 9999 in the cart when its maximum is 9999: it may not manage stock, or have exactly 9999 left. Cases: `add-above-maximum-without-stock`, `add-above-maximum-with-stock-9999`.
- A plain add of a sold-individually product that already has a line with item data: it is rejected when exactly 1 is left in stock. Cases: `sold-individually-add-next-to-item-data-without-stock`, `sold-individually-add-next-to-item-data-with-stock-1`.
- An add of a password-protected product: it depends on whether the shopper entered the password. Cases: `add-password-protected-product-with-password`, `add-password-protected-product-without-password`.
- An add of a variation while other variations of the product are in the cart, when their quantities and the add's pass the maximum: it depends on whether they share the parent's stock. Cases: `add-variation-past-stock-shared-with-parent`, `add-variation-within-own-stock`.
- An add of a variation with "any" attributes whose values an earlier variation of the product also matches: the server rejects it when that variation is available. Cases: `add-any-variation-matched-by-earlier-one`.
- An add of a variation with posted values the logic doesn't normalize as the server does, such as a term's name instead of its slug, or custom values with markup, entities or surrounding spaces. Cases: `add-with-attribute-value-not-a-slug`.
- A quantity that isn't a whole number. Cases: `fractional-quantities`, `remove-then-add-same-product-fractional-quantity`.
- An add of a product whose product data isn't given, or of a variation whose parent's product data isn't given. Cases: `add-without-product-data`.
- An add posted with a variable product's ID. Cases: `add-by-variable-product-id`, `add-by-variable-product-id-and-taxonomy-name`, `add-any-variation-after-disabled-one-by-variable-product-id`, `add-any-variation-with-changed-custom-values`.
- An update or removal of a key that is no line of the server cart and that no earlier change removed. Cases: `unknown-line-key`.
- In a replay, a later change that reads a line one of the adds above may have created or grown: an add that grows that line or whose stock check counts it, and an update or removal posted to the key of a line such an add would create, which the server answers with 409 when it rejected that add. `replay-changes.ts` checks this.

## How the parity tests work

`parity-cases.json` holds the cases. Each one sets up a store and a cart, then posts changes to the Store API cart routes, alone or as the parts of a Store API batch. The PHPUnit test `CartLineLogicParity` (`plugins/woocommerce/tests/php/src/Blocks/StoreApi/Routes/`) runs each case and writes what the routes answer to `parity-recording.json`: the product data, the cart before the changes, and each change's status and the cart after it, as the route or, for a batch part, the batch response answers it or, for a rejected change, as the cart route returns it right after. It keeps only the fields its `PRODUCT_FIELDS` and `CART_FIELDS` list, with case-local product IDs, and line keys rebuilt from them as the server builds keys. The recording also holds the server model's `formulas` table (`src/Internal/StoreApi/Predictability/model-data.php`): for each kind of change, the values the server allows a client to compute.

In CI, the PHPUnit test runs in every PHPUnit job and fails when the routes no longer answer as the recording says, or when the `formulas` table differs from the recorded one. The Jest tests in this folder run the logic over the recording and fail when the logic doesn't return the recorded answers: `computeChange` from the server's cart before each change, and `replayChanges` from the cart before the first change, over each prefix of the changes. `formulas.ts` fails when, for a kind, the table lists a value the logic computes for no accepted change of that kind in the recording, or leaves out one it computes.

When a change to the PHP cart code or to the `formulas` table changes the recording on purpose, rewrite the recording, then change the logic until the Jest tests pass:

```bash
pnpm --filter=@woocommerce/plugin-woocommerce wp-env:test run --env-cwd='wp-content/plugins/woocommerce' cli env WC_CART_LINE_PARITY_RECORD=1 tests/php/bin/run-phpunit.sh -c phpunit.xml --filter CartLineLogicParity
```

To add a case, add it to `parity-cases.json`, list it in this file, and rewrite the recording with the same command. A case for another cart value adds the fields that value needs to the PHPUnit test's field lists, and compares the value with the recording in its own Jest test.

### The case format

| Field | What it holds |
| --- | --- |
| `id`, `title` | The case's name and what it shows. |
| `expect` | `computed` or `cant-tell`: the section of this file that lists it. |
| `group` | Cases that give the logic the same inputs while the server's state differs. Their inputs must be equal, and the logic's answer must be right for each. |
| `setup.products` | Products by reference. `{}` is a simple product that doesn't manage stock. `stock` manages a stock without backorders, and `soldIndividually`, `password`, `price` (`""` makes it not purchasable) and `outOfStock` set the rest. `attributes` and `variations` make a variable product: `pa_tone` and `pa_fit` are taxonomy attributes, other names are custom, and `""` is an "any" value. A variation with `disabled` isn't enabled, and the page has no product data for it, so the case lists it in `withoutProductData`. |
| `setup.cart` | The starting cart's lines: `ref`, `product`, `quantity`, the `attributes` of "any" values, `itemData` for a line with item data, and `parent` for a line that names another as its parent. |
| `setup.passwordEntered`, `setup.withoutProductData` | Products whose password the shopper entered, and products left out of the product data. |
| `changes` | `kind` and `input`, as a mutation record holds them, with `@reference` for a product ID or a line key. Consecutive changes with the same `batch` are posted as the parts of one Store API batch. `cantTell` lists the values `computeChange` must return `CANT_TELL` for. Every other value must be the server's. |
| `targets` | Named products with a selection, whose quantity in the cart the tests check, besides every product without one. |
| `replays` | `permissions` (`"all"`, `null`, or `properties` with optional `lines` and `productTypes`, each a list or `"all"`, with `@reference` for a line's list), and the status `replayChanges` must give values after all the changes in `expect`: `confirmed`, `optimistic`, or `stale@<n>` for a value kept from after the first `<n>` changes. `prefixes` gives the statuses after fewer changes, by their number. A case with batches states every value, in `expect` and in `prefixes` after each part. |

Values are named `items`, `items_count`, `quantity:<line reference>`, `parent:<line reference>` and `quantityInCart:<product reference or target name>`.
