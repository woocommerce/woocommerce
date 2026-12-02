# Refunds in the Analytics lookup tables

Analytics reads from lookup tables, not from orders. Each refund writes its own rows, and a report adds the order's rows and its refunds' rows together. Most refund bugs in Analytics came from a refund row that took back too much or too little, so the sum stopped matching what the store kept.

Read this before changing how refunds are synced in `Orders/Stats/DataStore.php`, `Products/DataStore.php`, `Taxes/DataStore.php` or `Coupons/DataStore.php`, or the helpers in `src/Admin/Overrides/OrderTraits.php`.

## The rule

**When the order is fully refunded, the order row plus all its refund rows must add up to zero, column by column.**

A refund row takes back only what the order row and the earlier refund rows left. It never takes back the whole order or the whole line again.

## How a refund reaches the tables

| Refund | How it is made | `wc_order_stats` | `wc_order_product_lookup` | `wc_order_tax_lookup` |
|---|---|---|---|---|
| Partial, with line items | The merchant refunds items or amounts in the order screen | One row for the refund, with its own negative totals | One row per refund item, keyed by the refund item ID | One row per refund tax item |
| Full, without line items | The merchant sets the order to Refunded. `wc_order_fully_refunded()` refunds the remaining amount with no line items | One row, built from the parent order minus what earlier refunds recorded | One row per parent line, keyed by the **parent** item ID with the refund's order ID | None (see [Known gaps](#known-gaps)) |

Refunds never write `wc_order_coupon_lookup` rows.

Two flags decide which path a refund takes:

- `_refund_type` refund meta is `partial` or `full`. `Products/DataStore::init()` sets it from the `woocommerce_order_partially_refunded` and `woocommerce_order_fully_refunded` hooks. A line-item refund that leaves nothing to refund also gets `full`, so check for line items as well as the type.
- `OrderUtil::uses_new_full_refund_data()` is false on stores that had refunds before 10.2.0 (option `woocommerce_analytics_uses_old_full_refund_data`). Those stores keep the old rows until they run the "Fix analytics full refund data" tool in Status > Tools.

## The full refund row, column by column

This is the row in `wc_order_product_lookup` that `sync_order_products()` writes for each parent line when the order is set to Refunded.

| Column | What the row takes back |
|---|---|
| `product_qty` | Line quantity minus units earlier refunds took from this line |
| `product_net_revenue` | Line total minus what earlier refunds took from this line |
| `tax_amount` | Line tax minus tax earlier refunds took from this line |
| `shipping_amount` | Shipping left on the order, spread over the units left on the order, times the units left on this line |
| `shipping_tax_amount` | Same as shipping, using shipping tax left on the order |
| `coupon_amount` | 0. Coupons stay on the order row |

Match earlier refunds to the line by the refund item's `_refunded_item_id` meta, not by product ID. Two lines of the same product are separate lines.

Read earlier refunds from the refund objects, rounded the way their own rows were written. An earlier version summed refund rows by product ID in the lookup table, which took one line's refund off every line of that product (#71545).

### Example

An order has 4 mugs at $25 and $10 shipping, with 10% tax on both. The total is $121.

1. The merchant refunds one broken mug: $25 and $2.50 tax, no shipping.
2. The merchant sets the order to Refunded. WooCommerce refunds the remaining $93.50.

| Row | Qty | Net | Tax | Shipping | Shipping tax | Gross |
|---|---|---|---|---|---|---|
| Order | 4 | 100.00 | 10.00 | 10.00 | 1.00 | 121.00 |
| Broken mug refund | -1 | -25.00 | -2.50 | 0.00 | 0.00 | -27.50 |
| Set to Refunded | -3 | -75.00 | -7.50 | -10.00 | -1.00 | -93.50 |
| **Sum** | 0 | 0.00 | 0.00 | 0.00 | 0.00 | 0.00 |

Before WOOPLUG-8361, the last row took the whole line tax (-$10) and spread the $10 shipping over 3 units but multiplied by 4 (-$13.33). The mugs then ended $6.17 below zero, which showed in revenue split by product.

## Checklist for refund changes

- Test a partial refund followed by setting the order to Refunded, not only each on its own. Most past bugs only showed in that sequence.
- Test an order with two lines of the same product, and an order with two different products.
- Test with taxes on shipping, and with a partial refund that includes shipping.
- Assert that each column sums to zero across the order and its refunds, not only that one row has a value.
- Check that the order's `wc_order_stats` rows and its `wc_order_product_lookup` rows agree.
- Don't trust `WC_Order::get_total_shipping_tax_refunded()`. It calls `method_exists()` on the data store proxy, which is always false, so it returns 0. Sum `get_shipping_tax()` over the refunds instead.
- In tests, get the full refund by its `_refund_type` and empty line items, not by its position. `get_refunds()` returns the newest first, so `end()` gives the oldest refund once the refunds were made in different seconds.
- Stores on old full refund data (see above) keep their old rows. A change to the new path doesn't touch them.

## Known gaps

These were reproduced on a test store and are not fixed yet.

- **Shipping-only refunds are missing from the products lookup.** A refund of only shipping has no product lines, so it writes no product rows. The order's product rows then keep the refunded shipping.
- **Shipping spread moves shipping between products.** Shipping left on the order is spread over the units left on it. If an earlier refund took back shipping with one product, the full refund row gives the other products more than their share. The order adds up to zero, but each product does not.
- **A full refund without line items writes no tax rows.** `sync_order_taxes()` reads only the refund's own tax items, and this refund has none. The Taxes report still counts the tax on those lines as collected.
- **A line that earlier refunds emptied of money is skipped.** If its net revenue is 0, the full refund row isn't written, even when tax or shipping is left on the line.

## Past cases

| PR or issue | Scenario | What went wrong |
|---|---|---|
| #53019 (reverted in #58410, back in #58744) | Partial or full refund | Refunded lines were missing from the products lookup. Added `_refund_type` and product rows for full refunds without line items. |
| #60814 | Upgrade to 10.2.0 | Switching every store to the new rows would have changed past reports. Old stores stay on the old rows until they run the fix tool. |
| #64106 | Order set to Refunded with no earlier refund | The stats row put tax and shipping into net sales. It now splits the amounts using the parent order. |
| #66320, #66505 | Partial refund, then set to Refunded | Revenue counted the partial refund twice. The stats row took the whole order total. #66505 repairs old rows. |
| #71545 (open) | Partial refund, then set to Refunded | Products lookup used the whole line quantity, and took a per-product sum off every line of that product. |
| WOOPLUG-8361 (#71564) | Partial refund, then set to Refunded | Products lookup took the whole line tax, and multiplied the shipping left by the whole line quantity. |
| #65747 | Refund of an amount only, with decimal quantities | A strict `0 === 0.0` check let a division by zero through in the shipping spread. |
| #66885 | Partial refunds a fraction above the order total | `'-0'` got past the guard and created a $0.00 refund. |
| #66615 | Refund with a 0% tax rate | 0% tax lines were dropped, so they had no refund tax rows. |
| #67710 | Never-paid order set to Refunded | The refund row got paid and completed dates the order didn't have, so Revenue counted a return. |
| #64157 | Refund deleted on HPOS | No hook fired, so the refund's rows stayed in the tables. |
