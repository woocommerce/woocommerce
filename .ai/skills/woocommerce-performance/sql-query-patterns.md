# SQL Query Patterns: Performance Anti-patterns and Fixes

**When to use:** Writing or reviewing any SQL query in WooCommerce PHP code — joins, aggregates, meta lookups, or range queries. Apply proactively when generating new code, or flag violations when reviewing.

**Before rewriting a query, pin down what it must return.** A faster query that returns different rows is a bug, not an optimization: keep the same eligible rows (post type, status, visibility), the same handling of duplicates and NULLs, and the same result for empty input. HPOS and posts order storage use different tables and indexes, so check both paths.

---

## Cross-cutting: safe `IN (...)` list construction

All patterns that build a dynamic `IN (...)` list share two requirements:

**1. Guard against empty input** — `WHERE col IN ()` is a MySQL syntax error. Always check before building the query:

```php
if ( empty( $ids ) ) {
    return array(); // never reach the SQL
}
$placeholders = implode( ',', array_map( 'absint', $ids ) );
```

**2. Sanitize values** — Use `array_map('absint', $ids)` for integer ID lists. For string values, use `$wpdb->prepare()` with `%s` placeholders or `esc_sql()`. Never interpolate unsanitized input.

```php
// Integer IDs (products, terms, orders):
$in_sql = implode( ',', array_map( 'absint', $ids ) );
$sql    = "WHERE product_id IN ($in_sql)";

// String values (slugs, statuses):
$placeholders = implode( ',', array_fill( 0, count( $values ), '%s' ) );
$sql = $wpdb->prepare( "WHERE stock_status IN ($placeholders)", ...$values );
```

---

## Pattern A — Redundant posts join (flag this)

**Only join `wp_posts` when you need a column from it.**

When a query receives `$product_ids` from an upstream `WP_Query` that explicitly enforced both `post_type='product'` **and** `post_status='publish'`, the `wp_posts` join adds no new filtering. A `WP_Query` result used as returned qualifies; a raw ID list from user input, a query that only enforced one of the two constraints, or a list that filters or other code can add IDs to does not.

| You need from `wp_posts`                                                   | Join required?                               |
|----------------------------------------------------------------------------|----------------------------------------------|
| `post_type`, `post_status`, `post_author`                                  | Yes                                          |
| `post_date`, `post_content`, `post_title`                                  | Yes                                          |
| Only `ID` — upstream enforced `post_type` **and** `post_status`            | **No — drop it**                             |
| Only `ID` — upstream enforced one or neither constraint                    | Yes (to enforce the missing constraint)      |
| Only `ID` — IDs from user input or external source                         | Yes (must enforce `post_type`/`post_status`) |

```sql
-- Redundant: posts joined only to use posts.ID
SELECT terms.term_id, COUNT(DISTINCT posts.ID) AS term_count
FROM wp_posts
INNER JOIN wp_term_relationships ON posts.ID = term_relationships.object_id
INNER JOIN wp_term_taxonomy       USING (term_taxonomy_id)
INNER JOIN wp_terms               USING (term_id)
WHERE posts.post_type   = 'product'
  AND posts.post_status = 'publish'
  AND posts.ID IN (1, 2, 3, ...)      -- already guaranteed by upstream WP_Query
  AND terms.term_id IN (10, 20, 30)
GROUP BY terms.term_id
```

**Fix — drive from the narrow side, drop posts:**

```sql
-- Optimal: starts from term_taxonomy (~174 rows for a taxonomy)
SELECT terms.term_id, COUNT(DISTINCT term_relationships.object_id) AS term_count
FROM wp_term_relationships
INNER JOIN wp_term_taxonomy USING (term_taxonomy_id)
INNER JOIN wp_terms         USING (term_id)
WHERE term_relationships.object_id IN (1, 2, 3, ...)
  AND terms.term_id IN (10, 20, 30)
GROUP BY terms.term_id
```

**Why it matters:** `wp_posts` is the largest table. Starting from `wp_term_taxonomy` gives the optimizer a narrow driving side (~174 rows for a product taxonomy) versus starting from `wp_posts` or the `(product × term)` cross-product in a lookup table (~25k rows). Eliminating the join also prevents the fan-out problem (Pattern C).

**Canonical example:** `FilterData::get_attribute_counts` in `src/Internal/ProductFilters/FilterData.php`.

---

## Pattern B — Necessary posts join

When there is no upstream product ID pre-filter, `wp_posts` must be joined to enforce `post_type` and `post_status`:

```sql
SELECT terms.term_id, COUNT(DISTINCT posts.ID) AS term_count
FROM wp_posts
INNER JOIN wp_term_relationships ON posts.ID = term_relationships.object_id
INNER JOIN wp_term_taxonomy       USING (term_taxonomy_id)
INNER JOIN wp_terms               USING (term_id)
WHERE posts.post_type   = 'product'
  AND posts.post_status = 'publish'
  AND terms.term_id IN (10, 20, 30)
GROUP BY terms.term_id
```

This is correct — do not remove it.

---

## Pattern C — Fan-out JOIN on `wp_term_relationships` (flag this)

A fan-out occurs when `wp_term_relationships` is joined on `object_id` alone without also constraining `term_taxonomy_id`. Every product matched by the outer filter may appear in `wp_term_relationships` multiple times (once per category, tag, attribute, etc.), multiplying intermediate rows by the average number of taxonomy terms per product.

**Example at scale:** 24k products × 8 attribute terms × 7 category entries per product ≈ 1.34M intermediate rows from a query that should touch ~192k rows.

**Detection:** A join on `term_relationships.object_id` where `term_taxonomy_id` is not also constrained in the `JOIN ON` or a tight `WHERE` clause.

**Fix options:**

1. Add `AND term_taxonomy_id = <id>` to the join condition.
2. Replace the fan-out join entirely with a subquery:

```sql
-- Replaces: LEFT JOIN wp_term_relationships ON posts.ID = term_relationships.object_id
-- With:
WHERE posts.ID IN (
    SELECT object_id FROM wp_term_relationships
    WHERE term_taxonomy_id IN (...)
)
```

This is what `TaxQuery` (`src/Internal/ProductAttributesLookup/TaxQuery.php`) does for the `IN` operator — it intercepts `WP_Tax_Query`'s default fan-out `LEFT JOIN` and replaces it with a pre-materialized subquery.

---

## Pattern D — N-query loop (flag this)

Issuing one query per status/term/attribute in a loop is always worse than a single aggregated query. Collapse with `GROUP BY`.

```php
// Before: N queries
foreach ( $statuses as $status ) {
    $counts[ $status ] = $wpdb->get_var(
        $wpdb->prepare( "SELECT COUNT(*) FROM ... WHERE stock_status = %s", $status )
    );
}

// After: 1 query
$rows = $wpdb->get_results(
    "SELECT stock_status, COUNT(DISTINCT product_id) AS cnt
     FROM wc_product_meta_lookup
     WHERE product_id IN (...)
     GROUP BY stock_status"
);
$counts = array_fill_keys( $statuses, 0 );
foreach ( $rows as $row ) {
    if ( isset( $counts[ $row->stock_status ] ) ) {
        $counts[ $row->stock_status ] = (int) $row->cnt;
    }
}
```

**Canonical example:** `FilterData::get_stock_status_counts` in `src/Internal/ProductFilters/FilterData.php`.

---

## Pattern E — OR across heterogeneous indexed columns (flag this)

An `OR` condition that spans two different indexed columns is typically resolved with an `index_merge sort_union` — the optimizer scans each index separately and merges the result sets. This is often worse than a single index range scan.

```sql
-- index_merge sort_union on billing_email + customer_id_status indexes:
WHERE status IN ('wc-processing', 'wc-completed')
  AND ( billing_email IN ('1', 'user@example.com') OR customer_id = 1 )
```

**Fix — check the selective branch first, avoid the OR in the best case:**

When one branch is strictly more selective (e.g. `customer_id` is a resolved integer vs. `billing_email` fallback), evaluate that branch first at the PHP level and only construct the OR fallback when the best-case branch cannot be used. Only drop a branch that cannot change the result: in `wc_customer_bought_product()` a known `customer_id` does not replace the `billing_email` branch, because guest orders placed with the same email carry no customer ID.

```sql
-- Best case: customer_id is the only identity to match → single range on
-- customer_id_status (covering index, no row data fetched, ~6ms)
WHERE status IN ('wc-processing', 'wc-completed')
  AND customer_id = 1

-- Parity (both identities needed): same index_merge as before, but now the more
-- selective index (customer_id_status) is listed first, which improves merge order
WHERE status IN ('wc-processing', 'wc-completed')
  AND ( customer_id = 1 OR billing_email IN ('user@example.com') )
```

**Why it matters:** A covering index scan (`Using index`) reads no row data and handles 6–12ms queries. An `index_merge sort_union` touches multiple indexes, merges intermediate sets, and materializes a temporary table.

**Canonical example:** `wc_customer_bought_product()` in `includes/wc-user-functions.php`.

---

## Pattern F — Cross-product `meta_key IN + meta_value IN` (flag this)

Combining `meta_key IN ('_key1', '_key2') AND meta_value IN ('val1', 'val2')` creates a logical cross-product: it matches any combination of the two keys with any of the two values, including semantically invalid ones (e.g. `_billing_email = '1'`). This forces a `range` scan over the entire `meta_key` index rather than a precise lookup.

```sql
-- Bad: range scan on meta_key, 200k rows examined; also semantically incorrect
-- (matches _billing_email = '1' and _customer_user = 'email')
WHERE meta_key IN ( '_billing_email', '_customer_user' )
  AND meta_value IN ( '1', 'user@example.com' )
```

**Fix — separate conditions per key:**

```sql
-- Good: each branch is a ref/const on meta_key; ~104k rows per branch (49% fewer total)
-- Note: when both branches must be evaluated (parity case), the OR still causes a range
-- scan on meta_key. The gain is realized in the best-case branch (only one key needed).
WHERE ( meta_key = '_customer_user' AND meta_value = '1' )
   OR ( meta_key = '_billing_email' AND meta_value = 'user@example.com' )
```

**Bonus — decouple multi-fan joins via subquery:**

When the postmeta result set drives a join into a second fan-out table (e.g. `order_items → order_itemmeta`), a flat JOIN multiplies the fans: `postmeta_rows × itemmeta_rows`. Restructure the postmeta side as a subquery so the optimizer can evaluate it as a semijoin (`Start/End temporary`) and prevent fan multiplication:

```sql
-- Flat join: postmeta fan × itemmeta fan multiply
SELECT DISTINCT im.meta_value
FROM wp_posts AS p
INNER JOIN wp_postmeta                     AS pm ON p.ID = pm.post_id
INNER JOIN wp_woocommerce_order_items      AS i  ON p.ID = i.order_id
INNER JOIN wp_woocommerce_order_itemmeta   AS im ON i.order_item_id = im.order_item_id
WHERE ...

-- Subquery: postmeta side materializes as semijoin; fans are additive, not multiplicative
SELECT DISTINCT itemmeta.meta_value
FROM wp_woocommerce_order_items    AS items
INNER JOIN wp_woocommerce_order_itemmeta AS itemmeta ON items.order_item_id = itemmeta.order_item_id
WHERE items.order_id IN (
    SELECT posts.ID FROM wp_posts AS posts
    INNER JOIN wp_postmeta AS postmeta ON posts.ID = postmeta.post_id
    WHERE posts.post_type   = 'shop_order'
      AND posts.post_status IN ('wc-processing', 'wc-completed')
      AND postmeta.meta_key   = '_customer_user'
      AND postmeta.meta_value = '1'
)
  AND itemmeta.meta_key   IN ('_product_id', '_variation_id')
  AND itemmeta.meta_value != '0'
```

**Canonical example:** Legacy path of `wc_customer_bought_product()` in `includes/wc-user-functions.php` (PR #63995).

---

## Pattern G — Prefer WooCommerce lookup tables over posts+postmeta join

WooCommerce maintains two dedicated lookup tables with pre-aggregated product data and narrow, indexed rows. When the required data exists there, drop the `wp_posts + wp_postmeta` join entirely. The lookup tables have no `post_type` or `post_status` columns: when the result must be limited to published products, keep that filter (a `wp_posts` join, or IDs that were already filtered).

### `wc_product_meta_lookup` — product scalars

Stores one row per product and per variation. Available columns and indexes:

```sql
-- Columns (all indexed unless noted):
product_id       BIGINT          PK
sku              VARCHAR(100)    INDEX sku(50)
global_unique_id VARCHAR(100)    INDEX global_unique_id(50)
virtual          TINYINT(1)      INDEX virtual
downloadable     TINYINT(1)      INDEX downloadable
min_price        DECIMAL(19,4)   INDEX min_max_price(min_price, max_price)
max_price        DECIMAL(19,4)   (part of min_max_price)
onsale           TINYINT(1)      INDEX onsale
stock_quantity   DOUBLE          INDEX stock_quantity
stock_status     VARCHAR(100)    INDEX stock_status
rating_count     BIGINT          (no index)
average_rating   DECIMAL(3,2)    (no index)
total_sales      BIGINT          (no index)
tax_status       VARCHAR(100)    (no index)
tax_class        VARCHAR(100)    (no index)
```

**Example — 2-table join replaced by single-table lookup (82% faster):**

```sql
-- Before: posts + postmeta join, ~55ms avg (1,002 rows scanned, rowid filter)
SELECT wp_posts.ID
FROM wp_posts
INNER JOIN wp_postmeta ON wp_posts.ID = wp_postmeta.post_id
WHERE wp_posts.post_type   = 'product'
  AND wp_posts.post_status = 'publish'
  AND wp_postmeta.meta_key   = '_downloadable'
  AND wp_postmeta.meta_value = 'yes'
LIMIT 1

-- After: single index seek on lookup table, ~10ms avg
SELECT product_id FROM wp_wc_product_meta_lookup WHERE downloadable = 1 LIMIT 1
```

The "after" query no longer checks `post_type` or `post_status`, so it also counts variations and products that are not published, and it can disagree with the "before" query that still runs while the lookup table regenerates. `DownloadsWrapper` tolerates that because the value only sets a CSS class in the editor preview; a query that must return published products has to keep the filter.

**Canonical example:** `DownloadsWrapper` in `src/Blocks/BlockTypes/OrderConfirmation/DownloadsWrapper.php`; `FilterData::get_stock_status_counts` in `src/Internal/ProductFilters/FilterData.php`.

### `wc_product_attributes_lookup` — product-term relationships

Stores one row per `(product, term)` pair with `in_stock` and variation flags. Use for attribute-based filtering and counting instead of joining `wp_term_relationships`.

**Canonical example:** `Filterer` in `src/Internal/ProductAttributesLookup/Filterer.php`.

### Regeneration guards

The two tables use different options with opposite semantics — gate each one separately:

```php
// wc_product_meta_lookup: option is truthy while the table is being regenerated.
if ( get_option( 'woocommerce_product_lookup_table_is_generating' ) ) {
    // fall back to wp_postmeta
} else {
    // use wc_product_meta_lookup
}

// wc_product_attributes_lookup: must be explicitly enabled by the merchant.
if ( 'yes' === get_option( 'woocommerce_attribute_lookup_enabled' ) ) {
    // use wc_product_attributes_lookup
} else {
    // fall back to wp_term_relationships
}
```

**Exception:** Code that builds or regenerates the lookup tables themselves (`LookupDataStore`, regeneration scripts) must read from the source tables (`wp_postmeta`, `wp_term_relationships`). This is not a Pattern G violation.

---

## Pattern H — `MIN/MAX` full scan → `UNION ALL + LIMIT 1`

`SELECT MIN(col), MAX(col) FROM table WHERE ...` reads every matching row when the optimizer cannot jump to the ends of an index. When an index returns the rows sorted by the column, the min and max can each be found by reading from one end of it.

**When it applies:** All three conditions must hold:

1. An index returns the rows already sorted by the ORDER BY column: either an index that starts with that column, or a composite index where every column before it has an equality predicate (`col = const`). A range, `IN (...)`, `OR` or `!=` on an earlier column does not qualify, because the index is then sorted by that column first. An index that stores only a prefix of a column, such as `meta_key_value (meta_key(50), meta_value(20))` on the HPOS order meta table, does not qualify either: it does not sort the full value.
2. Few rows at each end of that index fail the remaining WHERE predicates. Each failing row is read and skipped before the first qualifying one.
3. `LIMIT 1` stops the scan after the first qualifying row.

When every WHERE predicate is an equality with a constant on the leading columns of a composite index that has the column next, keep the plain `MIN()` / `MAX()`: MySQL and MariaDB already answer it from the index ends (`EXPLAIN` shows `Select tables optimized away`).

The example below does not use `type_status_date(type, status, date_created_gmt)`: `status != 'trash'` is not an equality, so that index is sorted by status before date. The optimizer walks the single-column `date_created(date_created_gmt)` index from each end and checks `type` and `status` on each row. That reads one row per branch when the oldest and newest rows are orders that are not trashed, and one more for every refund or trashed order it has to skip first — confirm with `EXPLAIN`.

```sql
-- Full scan: 51,831 rows examined, ~66ms avg
SELECT MIN(date_created_gmt), MAX(date_created_gmt)
FROM wp_wc_orders
WHERE type = 'shop_order' AND status != 'trash'

-- Two seeks via UNION ALL: 2 rows total, ~12ms avg (82% faster)
SELECT MIN(date_created_gmt), MAX(date_created_gmt)
FROM (
    ( SELECT date_created_gmt FROM wp_wc_orders
      WHERE type = 'shop_order' AND status != 'trash' AND date_created_gmt IS NOT NULL
      ORDER BY date_created_gmt DESC LIMIT 1 )
    UNION ALL
    ( SELECT date_created_gmt FROM wp_wc_orders
      WHERE type = 'shop_order' AND status != 'trash' AND date_created_gmt IS NOT NULL
      ORDER BY date_created_gmt ASC LIMIT 1 )
) d
```

**NULL handling:** `MIN()` / `MAX()` ignore NULLs; `ORDER BY col ASC LIMIT 1` returns NULL first (MySQL sorts NULLs before values in ASC). On a nullable column the two approaches produce different results. Pattern H is only safe when the column is `NOT NULL`, or when both UNION branches add `AND col IS NOT NULL` (as above: `date_created_gmt` is nullable).

**Grouped queries:** Pattern H does not apply to a query with `GROUP BY`: the two seeks return one row, not one per group.

**If the required index does not exist:** Adding it is a prerequisite, not a reason to skip the pattern. Evaluate whether the index's write, storage, and migration cost is justified before adding it. For example, `SELECT MAX(post_modified_gmt) FROM wp_posts WHERE post_type IN ('product', 'product_variation')` is a Pattern H candidate, but `post_modified_gmt` has no standard WordPress index — the optimization requires first adding `(post_type, post_modified_gmt)`. The `IN (...)` list is not an equality, so one `ORDER BY post_modified_gmt DESC LIMIT 1` over both types still reads and sorts every matching row: query each post type separately (`WHERE post_type = 'product'`, then `'product_variation'`) and take the larger result.

**Table scope:** The pattern applies to any table with a suitable index — not only `wp_wc_orders`. When HPOS is disabled, orders reside in `wp_posts` with index `type_status_date(post_type, post_status, post_date, ID)` and no index that starts with `post_date`, so the `status != 'trash'` example above has no cheap seek there. Always check the target table's actual indexes against condition 1 before applying the rewrite.

**Canonical example:** `ListTable` in `src/Internal/Admin/Orders/ListTable.php`.

---

## Pattern I — Keyset paging on `wp_postmeta` scans the whole table (flag this)

Paging through one meta key in `meta_id` order looks index-friendly but isn't. The `meta_key` index is a prefix index (`meta_key(191)`), so it can't return rows in `meta_id` order. For `meta_key = … AND meta_id > N ORDER BY meta_id LIMIT …` the optimizer picks a range scan on `PRIMARY` instead, which reads `wp_postmeta` in primary-key order until it has collected a batch. Across all batches that is a scan of the whole table, `meta_value` included. Forcing the `meta_key` index doesn't help: each batch then filesorts every remaining match.

```php
// Avoid: EXPLAIN shows key=PRIMARY and rows≈the whole table.
$rows = $wpdb->get_results(
	$wpdb->prepare(
		"SELECT meta_id, post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_id > %d ORDER BY meta_id LIMIT 500",
		$meta_key,
		$last_meta_id
	)
);
```

Instead, collect the matching IDs from the `meta_key` index in one query, then read rows by primary key in chunks:

```php
$meta_ids = $wpdb->get_col( $wpdb->prepare( "SELECT meta_id FROM {$wpdb->postmeta} WHERE meta_key = %s", $meta_key ) );

foreach ( array_chunk( array_map( 'absint', $meta_ids ), 500 ) as $chunk ) {
	$rows = $wpdb->get_results( "SELECT meta_id, post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_id IN (" . implode( ',', $chunk ) . ')' );
	// ...
}
```

If the key matches a very large number of rows, add a narrowing condition (for example a `LIKE` on `meta_value`) to the ID query, so the ID list stays small. The same applies to `wp_usermeta`, `wp_termmeta` and `wp_commentmeta`, which share the prefix index. In one measurement on a 2M-row `wp_postmeta` table, a pass over a key with no matching rows took about 1.1 s with keyset paging and about 90 ms with the ID query.

---

## Pattern J — One `UPDATE` per row in a loop (flag this)

Writing rows one at a time in a loop is the write-side version of Pattern D. Each statement commits on its own, and a commit costs far more than the row change. In one measurement, rewriting 100,000 `wp_postmeta` rows one `UPDATE` at a time took about 53 s, long enough to time out a web request.

When every row gets the same value, use one `UPDATE … WHERE meta_id IN (…)` per chunk. When each row gets its own value, use a `CASE` per chunk, and keep any per-row condition (such as "only if the value hasn't changed since it was read") in the `WHERE` clause:

```php
$cases  = array();
$values = array();
$ids    = array();
foreach ( $rows as $row ) {
	$cases[]  = $wpdb->prepare( 'WHEN %d THEN %s', $row->meta_id, $new_value_for_row );
	$values[] = $wpdb->prepare( 'WHEN %d THEN %s', $row->meta_id, $row->meta_value );
	$ids[]    = (int) $row->meta_id;
}

if ( $ids ) {
	$wpdb->query( "UPDATE {$wpdb->postmeta} SET meta_value = CASE meta_id " . implode( ' ', $cases ) . ' END WHERE meta_id IN (' . implode( ',', $ids ) . ') AND meta_value = CASE meta_id ' . implode( ' ', $values ) . ' END' );
}
```

The same 100,000 rows took about 1.7 s in chunks of 500. A batched statement carries every value it writes, so estimate its size when rows can be large: it must stay under the server's `max_allowed_packet` (4 MB by default on MySQL 5.7). Typical meta rows are a few hundred bytes, so 500-row chunks are far below that, and no extra size cap is needed. Direct writes like these bypass the meta API, so clear the affected objects' meta cache afterwards (`wp_cache_delete_multiple( $post_ids, 'post_meta' )`).

---

## Summary checklist

When writing or reviewing a SQL query:

- [ ] Does the join on `wp_posts` use any column besides `ID`? If not and IDs are pre-filtered, drop the join. (Pattern A)
- [ ] Is `wp_term_relationships` joined without constraining `term_taxonomy_id`? Fan-out risk. (Pattern C)
- [ ] Are there N queries in a loop with a different parameter each time? Collapse with `GROUP BY`. (Pattern D)
- [ ] Is the narrowest table driving the query? Prefer `wp_term_taxonomy` / `wp_terms` (small) over `wp_posts` / `wp_term_relationships` (large). (Pattern A)
- [ ] Does a `WHERE` clause use `OR` across two different indexed columns? Check the more selective branch first at the PHP level, without dropping a branch the result needs. (Pattern E)
- [ ] Does a `WHERE` clause combine `meta_key IN (...) AND meta_value IN (...)`? Split into per-key conditions. (Pattern F)
- [ ] Are two fan-out tables joined flat (multiplying rows)? Decouple one side as a subquery. (Pattern F)
- [ ] Does a `wp_posts + wp_postmeta` join fetch data available in `wc_product_meta_lookup`? Use the lookup table if the regeneration guard passes, keeping any `post_status` filter the result needs. (Pattern G)
- [ ] Does any dynamic `IN (...)` list guard against empty input and sanitize values? (Cross-cutting)
- [ ] Does the query compute `MIN(col)` or `MAX(col)` over a large indexed table? Use `UNION ALL + LIMIT 1` if an index returns the rows sorted by that column, few rows at its ends fail the WHERE, and the column is `NOT NULL` (or both branches add `AND col IS NOT NULL`). Keep plain `MIN` / `MAX` when every predicate is an equality on the index's leading columns. (Pattern H)
- [ ] Does the query page through a meta table with `meta_key = … AND meta_id > N ORDER BY meta_id LIMIT …`? It scans the whole table; collect IDs from the `meta_key` index first. (Pattern I)
- [ ] Does a loop issue one `UPDATE` (or `$wpdb->update()`) per row? Batch it per chunk with `IN (…)` or `CASE`. (Pattern J)
- [ ] After applying any optimization, verify the execution plan changed as expected with `EXPLAIN` — check `type`, `key`, `rows`, and `Extra` columns before and after.
