# Checkout order locking

> This document is for WooCommerce core contributors. The locking implementation is internal and is not a supported extension API.

This document describes the internal order locking system used by various checkout flows in Woo.

The lock system prevents concurrent requests from changing the same order during sensitive checkout operations, e.g. placing and paying for an order. It is a short-lived lock implemented using `wp_options`, and not as a database transaction.

## Scope

The implementation is [`OrderController::lock_order()`](https://github.com/woocommerce/woocommerce/blob/trunk/plugins/woocommerce/src/StoreApi/Utilities/OrderController.php#L204-L335).

It is currently used by:

- [Store API checkout](https://github.com/woocommerce/woocommerce/blob/trunk/plugins/woocommerce/src/StoreApi/Routes/V1/Checkout.php), before reading or changing an existing draft order and again before placement.
- [Classic checkout](https://github.com/woocommerce/woocommerce/blob/trunk/plugins/woocommerce/includes/class-wc-checkout.php), when resuming an existing order, after saving a new order, and immediately before payment or completion without payment.
- [Store API cart item removal](https://github.com/woocommerce/woocommerce/blob/trunk/plugins/woocommerce/src/StoreApi/Routes/V1/CartRemoveItem.php), as a non-blocking guard before releasing stock held by a draft order.
- [PayPal Standard shipping callback](https://github.com/woocommerce/woocommerce/blob/trunk/plugins/woocommerce/includes/rest-api/Controllers/Version3/class-wc-rest-paypal-standard-controller.php), before replacing the shipping line and totals of the order.

This lock is separate from:

- The [HPOS admin edit lock](https://github.com/woocommerce/woocommerce/blob/trunk/plugins/woocommerce/src/Internal/Admin/Orders/EditLock.php), which records which administrator is editing an order and integrates with Heartbeat.
- Feature-specific locks, such as the [refund ability's own operation lock](https://github.com/woocommerce/woocommerce/blob/trunk/plugins/woocommerce/src/Internal/Abilities/Domain/OrderRefundCreate.php).
- [Session concurrency checks](https://github.com/woocommerce/woocommerce/blob/trunk/plugins/woocommerce/src/StoreApi/Utilities/SessionConcurrencyGuard.php), stock reservation, and database row locks. Those mechanisms protect different state and may be needed alongside the order lock.

## Storage

Each lock is a non-autoloaded row in the WordPress options table:

| Field | Value |
| --- | --- |
| `option_name` | `wc_store_api_order_lock_{order_id}` |
| `option_value` | The lease expiry as a microtime value with six decimal places |
| `autoload` | `no` |

The row represents an active lock while its stored expiry is later than the current time. New and renewed locks receive a 60-second lease.

The implementation uses the options table so the lock works with both HPOS and `wp_posts` order storage. It queries the database directly to preserve atomic conditional writes and avoid Options API hooks and object-cache behavior.

## Lock acquisition

`lock_order( $order_id, $timeout )` behaves as follows:

1. If the order ID is zero or negative, it returns `true` immediately without creating a row or recording ownership.
2. An `INSERT` attempts to create the lock row.
3. If the row already exists, it attempts a conditional `UPDATE` that succeeds only when the stored expiry is in the past.
4. If neither write succeeds, it sleeps for 50 milliseconds and retries until the timeout expires.
5. On successful acquisition for a positive order ID, the request records the order ID and ownership value in memory.

The defaults are:

- Lease duration: 60 seconds ([`ORDER_LOCK_TTL`](https://github.com/woocommerce/woocommerce/blob/trunk/plugins/woocommerce/src/StoreApi/Utilities/OrderController.php#L41-L50)).
- Acquisition timeout: 10 seconds ([`ORDER_LOCK_TIMEOUT`](https://github.com/woocommerce/woocommerce/blob/trunk/plugins/woocommerce/src/StoreApi/Utilities/OrderController.php#L52-L57)).

The timeout controls how long a caller waits, independently of whether acquiring the lock is required. Callers can use `0` for a single, fail-fast attempt or the default timeout to wait for another request. Required operations must stop and report an error when acquisition fails; best-effort operations may instead skip their protected side effect.

## Lock renewal

A request can call `lock_order()` repeatedly for the same order. If it still owns the lock, the method renews the lease with a conditional update:

```sql
UPDATE wp_options
SET option_value = new_expiry
WHERE option_name = lock_name
  AND option_value = owned_expiry
```

The comparison prevents a stale request from renewing a lock that another request has taken over. The new expiry is always greater than the previous ownership value, even if two calls happen within the same microsecond.

If the conditional renewal fails, the request drops its in-memory ownership record and returns `false`. Callers must stop relying on exclusive access at that point.

Renewal is not automatic while arbitrary application or gateway code runs. If a request may run longer than 60 seconds, it should call `lock_order()` again before relying on exclusive ownership. A successful call renews the lease for another 60 seconds.

## Lock release and stale locks

The first successful acquisition registers a `shutdown` callback for the request. At shutdown, it deletes every lock held by that request, using both the option name and ownership value in the `DELETE` condition.

Matching the ownership value is important: if the original lease expired and another request took over, the stale owner's shutdown callback must not delete the replacement owner's lock.

The callback runs at `PHP_INT_MAX`, after WooCommerce session handlers normally persist their data at shutdown priority 20.

A fatal error or terminated process may prevent shutdown cleanup. The 60-second lease bounds how long such a lock remains active. Expired rows are not required to be cleaned up separately because the next acquisition can atomically take them over.

## Guarantees and limitations

The lock provides mutual exclusion only among code paths that use `OrderController::lock_order()` for the same order ID.

It does not:

- Roll back changes when a request fails.
- Make a sequence of order writes a database transaction.
- Protect cart or session state. Store API checkout uses a separate session concurrency guard.
- Protect against extensions or other code that mutate the order without taking the lock.
- Automatically refresh during a long-running payment gateway call.
- Replace stock reservation or the row-level locking used by stock operations.

Because order objects and related data may already be cached in a request, taking a lock after reading an order does not make that earlier object current. Acquire the lock before the protected read whenever possible. If a request deliberately waits after reading, it must invalidate or bypass the relevant caches before making decisions from the order's persisted state.

## Caller guidance

Use the order lock when concurrent requests could act on the same persisted checkout order and stale state could cause an invalid transition, duplicate side effect, or payment attempt.

A required operation should fail when the lock cannot be acquired:

```php
if ( ! OrderController::lock_order( $order_id ) ) {
    throw new Exception( esc_html( OrderController::get_order_lock_error_message() ) );
}

$order = wc_get_order( $order_id );
// Validate and mutate the order while the request owns the lock.
```

A best-effort operation can use a zero timeout and skip its side effect:

```php
if ( OrderController::lock_order( $order_id, 0 ) ) {
    wc_release_stock_for_order( $order_id );
}
```

Follow these rules when adding a caller:

1. Validate that the order ID is positive before relying on the lock. A non-positive ID returns `true` without acquiring one.
2. Acquire the lock before the first order read whose result must remain valid.
3. Use the same per-order lock across all competing writers; a second lock namespace does not serialize with this one.
4. Treat `false` as loss of exclusive access and stop the protected operation.
5. Re-enter the lock before relying on it after potentially long-running work.
6. Do not manually delete the option row. Shutdown cleanup and stale takeover are ownership-aware.
7. Keep the protected section as short as practical, especially when using the default blocking timeout.
8. Use the shared shopper-facing error message unless the calling API needs a more specific response envelope.

Store API checkout reports failure as HTTP `409` with error code `woocommerce_rest_checkout_order_locked`. Classic checkout throws an exception with the same shopper-facing message.
