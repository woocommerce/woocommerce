---
post_title: Back in stock notifications
sidebar_label: Back in stock notifications
sidebar_position: 5
---

# Back in stock notifications

Back in stock notifications let customers sign up on an out-of-stock product page and get an email when the product is available again.

The feature's classes live in `Automattic\WooCommerce\Internal\StockNotifications` and are not public API. Build on the hooks, templates and REST API below instead.

The feature is generally available since WooCommerce 11.5. Some hooks below were added in earlier releases; check each hook's `@since` tag before relying on it in an older version.

## Checking whether the feature is on

-   Feature ID: `customer_stock_notifications`. Option: `woocommerce_feature_customer_stock_notifications_enabled` (`yes` or `no`). New stores have it on from install. Stores that update from an earlier version keep their value, which is off unless a merchant turned it on.
-   The feature is hidden from **WooCommerce > Settings > Advanced > Features**. Merchants turn it on with **Enable notifications** in **WooCommerce > Settings > Products > Inventory**.
-   Check it with `Automattic\WooCommerce\Utilities\FeaturesUtil::feature_is_enabled( 'customer_stock_notifications' )`.

The feature wires up its services on `init` at priority 1, and only while it is on. While it is off, none of the hooks below fire (except the settings filter), the REST routes and My account endpoint don't exist, and the privacy exporter and eraser aren't registered. Turning it off also cancels every queued send job.

## Data model

Sign-ups are stored in two custom tables, `{$wpdb->prefix}wc_stock_notifications` and `{$wpdb->prefix}wc_stock_notificationmeta`. Use the hooks and REST API rather than querying them directly.

-   **Statuses:** `pending` (waiting for double opt-in), `active`, `sent`, `cancelled`.
-   **Cancellation sources:** `admin`, `user`, `system`, `privacy` (`privacy` since 11.3.0).
-   Guest sign-ups store `user_id` `0`, even when an account with the same email exists.
-   Sign-ups for variations with "Any" attributes store the chosen values in the `posted_attributes` meta.
-   The per-product **Stock notifications** checkbox is product meta `customer_stock_notifications_enable_signups`. Only `no` turns sign-ups off. Variations follow their parent.

Hooks pass a `Notification` object. It extends `WC_Data`, so read it through getters such as `get_id()`, `get_product_id()`, `get_user_id()`, `get_user_email()` and `get_status()`. Because the class is internal, keep callback parameters untyped rather than type-hinting against it.

## Eligibility filters

| Filter | Arguments | Default | Purpose |
|---|---|---|---|
| `woocommerce_customer_stock_notifications_supported_product_types` | `array $product_types` | `simple`, `variable`, `variation` | Product types that support sign-ups. |
| `woocommerce_customer_stock_notifications_supported_product_statuses` | `array $product_statuses` | `publish` | Product statuses that can be sent notifications. Staff accounts (`manage_woocommerce` or `manage_options`) bypass this check. |
| `woocommerce_customer_stock_notifications_supported_stock_statuses` | `array $stock_statuses` | `instock`, `onbackorder` | Stock statuses that count as back in stock. The form shows only when the product is in none of them. |
| `woocommerce_customer_stock_notifications_product_is_valid` | `bool $is_valid`, `WC_Product $product` | `true` | Custom per-product check. Applies to the form, sign-up, queueing and batch sending. |

The first three are read once per request and cached, so add them from a plugin rather than late in the request. Products in `trash`, `auto-draft`, `pending` or `future` status never get the form.

To turn sign-ups off for a product category, check the parent for variations, since `$product` can be a variation:

```php
add_filter(
	'woocommerce_customer_stock_notifications_product_is_valid',
	function ( $is_valid, $product ) {
		$product_id = $product->get_parent_id() ? $product->get_parent_id() : $product->get_id();

		return has_term( 'clearance', 'product_cat', $product_id ) ? false : $is_valid;
	},
	10,
	2
);
```

## Sign-up form

**Template:** `single-product/back-in-stock-form.php`. Override it at `yourtheme/woocommerce/single-product/back-in-stock-form.php`. See [Template structure and overriding templates](../../theming/theme-development/template-structure.md).

The template receives `$product_id`, `$show_email_field`, `$button_class` and `$is_visible`. An override must keep the `wc_bis_form` wrapper with its `hidden` attribute, and the field names `wc_bis_register`, `wc_bis_product_id`, `wc_bis_email` and `wc_bis_nonce`. The sign-up handler and the variation scripts rely on them.

The form renders only on single product pages:

-   **Classic templates:** on `woocommerce_simple_add_to_cart` and `woocommerce_after_add_to_cart_form`, both at priority 30.
-   **Block themes:** the **Add to Cart with Options** block (`woocommerce/add-to-cart-form`), used by the default single product template, fires the classic hooks above. With the **Add to Cart + Options (Beta)** block (`woocommerce/add-to-cart-with-options`), the form is appended after the block, for the product being viewed only. For variable products in the beta block, the `woocommerce/back-in-stock-form` script module shows the form for the chosen variation.
-   Each add-to-cart form on the page gets its own sign-up form.

| Hook | Type | Arguments | Purpose |
|---|---|---|---|
| `woocommerce_customer_stock_notifications_account_required_message_html` | Filter | `string\|null $html`, `WC_Product $product` | Replace the login prompt shown to guests when **Require login** is on. Return `null` to keep the default. The HTML is passed through `wp_kses_post()`. |
| `woocommerce_customer_stock_notifications_already_signed_up_message_html` | Filter | `string\|null $html`, `WC_Product $product`, `Notification $notification` | Replace the "already joined" notice. Return `null` to keep the default. The HTML is passed through `wp_kses_post()`. |
| `woocommerce_customer_stock_notifications_personalization_enabled` | Filter | `bool $enabled` (default `true`) | Whether logged-in customers with an active sign-up see the "already joined" notice instead of the form. |
| `woocommerce_customer_stock_notifications_requires_nonce_check` | Filter | `bool $requires` | Whether the sign-up request checks a nonce. |
| `woocommerce_customer_stock_notifications_signup_rate_limit_options` | Filter | `array $options` | Rate limit options: `enabled` (`true`), `proxy_support` (`false`), `client_delay` (`30`), `email_delay` (`30`). Delays are in seconds; `0` turns that limit off. |
| `woocommerce_customer_stock_notifications_signup` | Action | `Notification $notification` | Fires after a sign-up from the form is saved, as `pending` or `active`. |
| `woocommerce_customer_stock_notifications_signup_rate_limit_exceeded` | Action | `string $rate_limit_id`, `string $user_email` | Fires when a sign-up is refused for retrying too soon. |

**Caching:** the nonce check defaults to on only when personalization is on and either the customer is logged in or **Require login** is on. The form always prints a nonce field, but guest sign-ups aren't checked against it, so full-page caches can serve the form to guests. If your cache serves logged-in pages across users, turn personalization off, which also turns off the nonce check.

**Rate limiting:** the client limit uses the user ID for logged-in customers and the IP address for guests. Only set `proxy_support` to `true` behind a proxy, load balancer or CDN that sets `X-Real-IP` or `X-Forwarded-For`, since those headers can otherwise be spoofed.

## Verification and unsubscribe links

With double opt-in on, new sign-ups are `pending` until the customer follows the link in the verification email. The confirmation email gives guests, and customers with no My account page to manage sign-ups from, a one-click unsubscribe link. Both keys are stored hashed.

| Hook | Type | Arguments | Purpose |
|---|---|---|---|
| `woocommerce_customer_stock_notifications_verification_expiration_time_threshold` | Filter | `int $seconds` (default `3600`) | How long a verification link stays valid. |
| `woocommerce_customer_stock_notification_verified_redirect_url` | Filter | `string $url` (default: Shop page) | Where the customer lands after following a verification link, whatever the outcome. |
| `woocommerce_customer_stock_notification_unsubscribe_redirect_url` | Filter | `string $url` (default: Shop page) | Where the customer lands after following an unsubscribe link, whatever the outcome. |
| `woocommerce_customer_stock_notifications_verified` | Action | `Notification $notification` | Fires after a sign-up is verified and set to `active`, before the confirmation email is sent. |

Both redirects use `wp_safe_redirect()`, so a URL on another host also needs `allowed_redirect_hosts`.

## Sending

1.  When a product or variation's stock status changes to a supported stock status (`woocommerce_product_set_stock_status` and `woocommerce_variation_set_stock_status`, priority 100), eligible products with active sign-ups are queued. Variable products that manage stock also queue their variations that share the parent's stock.
2.  On `shutdown`, WooCommerce schedules one Action Scheduler action per product, `wc_send_stock_notifications_batch` in the group `wc-stock-notifications`, then fires `woocommerce_customer_stock_notifications_product_sync`. No new action is added while one is already queued for the product.
3.  Each batch sends to `active` sign-ups only. It stops if the product is out of stock again or no longer eligible. A full batch schedules the next one.
4.  A delivered sign-up becomes `sent`. A failed one becomes `cancelled` with source `system`, including when the email is turned off in **WooCommerce > Settings > Emails**. A sign-up is notified once; a later restock doesn't email it again unless it's set back to `active`.

| Hook | Type | Arguments | Purpose |
|---|---|---|---|
| `woocommerce_customer_stock_notifications_first_batch_delay` | Filter | `int $delay` (default `60`), `int $product_id` | Seconds between the restock and the first batch. |
| `woocommerce_customer_stock_notifications_batch_size` | Filter | `int $batch_size` (default `50`) | Sign-ups processed per batch. |
| `woocommerce_customer_stock_notifications_next_batch_delay` | Filter | `int $delay` (default `0`), `int $product_id` | Seconds between batches. |
| `woocommerce_customer_stock_notification_throttle_threshold` | Filter | `int $seconds` (default `86400`) | Skip sign-ups notified within this window. `0` or less turns it off. |
| `woocommerce_customer_stock_notification_should_skip_sending` | Filter | `bool $should_skip`, `int $notification_id` | Skip one sign-up in a batch. A skipped sign-up stays `active`. |
| `woocommerce_customer_stock_notification_pre_send` | Filter | `null\|bool\|WP_Error $handled` (default `null`), `Notification $notification`, `WC_Product $product` | Deliver through another channel instead of the email. |
| `woocommerce_customer_stock_notifications_product_sync` | Action | `array $product_ids` | Fires after the product IDs are queued for sending. |
| `woocommerce_customer_stock_notification_sent` | Action | `Notification $notification`, `WC_Product $product` | Fires after a sign-up is delivered and saved as `sent`, from a batch or the admin **Send** action. |

For `woocommerce_customer_stock_notification_pre_send`, return `null` to let WooCommerce send its email, `true` when you delivered it (the sign-up is marked `sent`), or `false` or a `WP_Error` when delivery failed. In a batch, a failed delivery cancels the sign-up with source `system`, so return `null` when you can't deliver and the email should go out instead. The filter also runs for the admin **Send** action. That action only requires the product to be in stock; it skips the eligibility, throttle and skip filters.

```php
add_filter(
	'woocommerce_customer_stock_notification_pre_send',
	function ( $handled, $notification, $product ) {
		if ( null !== $handled ) {
			return $handled;
		}

		// my_plugin_get_phone() and my_plugin_send_sms() stand in for your own code.
		$phone = my_plugin_get_phone( $notification->get_user_id() );
		if ( ! $phone ) {
			// No phone number, for example a guest sign-up (user ID 0). Let WooCommerce send its email.
			return null;
		}

		$sent = my_plugin_send_sms( $phone, $product->get_name() );

		return $sent ? true : new WP_Error( 'my_plugin_sms_failed', 'SMS delivery failed.' );
	},
	10,
	3
);
```

**Cleanup:** the daily WP-Cron event `customer_stock_notifications_daily` deletes `pending` sign-ups older than the **Delete unverified sign-ups (days)** setting, unless their verification email was resent within that time. It's scheduled only while the feature is on and the setting is above 0.

## Emails

The feature registers three customer emails in `woocommerce_email_classes`:

| Email ID | Key in `woocommerce_email_classes` | Title |
|---|---|---|
| `customer_stock_notification` | `WC_Email_Customer_Stock_Notification` | Back in stock notification |
| `customer_stock_notification_verify` | `WC_Email_Customer_Stock_Notification_Verify` | Back in stock sign-up verification |
| `customer_stock_notification_verified` | `WC_Email_Customer_Stock_Notification_Verified` | Back in stock sign-up confirmation |

All three support the block email editor; see [Email editor integration](../email/email-editor-integration.md). They extend `WC_Email`, so the per-email filters apply, for example `woocommerce_email_subject_customer_stock_notification` and `woocommerce_email_enabled_customer_stock_notification`.

**Templates**, each overridable at `yourtheme/woocommerce/<path>`:

-   HTML: `emails/customer-stock-notification.php`, `emails/customer-stock-notification-verify.php`, `emails/customer-stock-notification-verified.php`
-   Plain text: the same file names under `emails/plain/`
-   Block email editor content: `emails/block/general-block-content-for-stock-notification-emails.php`

| Hook | Type | Arguments | Purpose |
|---|---|---|---|
| `woocommerce_email_stock_notification_intro_content` | Filter | `string $content`, `Notification $notification`, `WC_Email $email` | Change the **Email content** text in all three emails. |
| `woocommerce_email_stock_notification_button_text` | Filter | `string $text` (default "Shop Now"), `Notification $notification`, `WC_Product $product` | Button text in the back in stock email. |
| `woocommerce_email_stock_notification_button_link` | Filter | `string $url`, `Notification $notification`, `WC_Product $product` | Button link in the back in stock email. Defaults to the product URL with UTM parameters. |
| `woocommerce_email_stock_notification_verify_button_text` | Filter | `string $text` (default "Confirm"), `Notification $notification`, `WC_Product $product` | Button text in the verification email. |
| `woocommerce_email_stock_notification_emails_to_style` | Filter | `array $email_ids` | Email IDs that get the feature's extra CSS. |
| `woocommerce_email_stock_notification_base_text_color` | Filter | `string $color`, `WC_Email $email` | Text color used on the base color in that CSS. |
| `woocommerce_email_stock_notification_product` | Action | `WC_Product $product`, `Notification $notification`, `bool $plain_text`, `WC_Email $email` | Renders the product block. Core adds the image (priority 10), title (20), attributes (30) and price (40). These print nothing in plain-text emails. |

The plain-text templates also pass the intro through `woocommerce_email_intro_content` (`string $content`, `Notification $notification`).

## My account

**Template:** `myaccount/stock-notifications.php`. Override it at `yourtheme/woocommerce/myaccount/stock-notifications.php`.

The endpoint slug is stored in `woocommerce_myaccount_stock_notifications_endpoint` (default `stock-notifications`) and edited under **Account endpoints** in **WooCommerce > Settings > Advanced > Page setup** while the feature is on. A blank slug removes the endpoint and its menu item. The menu item uses the key `stock-notifications` in `woocommerce_account_menu_items`, and the page renders on `woocommerce_account_stock-notifications_endpoint`. The page lists only sign-ups linked to the logged-in user's ID.

| Hook | Type | Arguments | Purpose |
|---|---|---|---|
| `woocommerce_account_customer_stock_notifications_per_page` | Filter | `int $per_page` (default `10`) | Active sign-ups per page. |
| `woocommerce_account_customer_stock_notifications_pending_limit` | Filter | `int $limit` (default `10`) | Maximum pending sign-ups listed. That table isn't paginated. |
| `woocommerce_before_account_customer_stock_notifications` | Action | `bool $has_items` | Before the tables. |
| `woocommerce_before_account_customer_stock_notifications_pending` | Action | `bool $has_pending` | Before the **Awaiting confirmation** table. Fires only when that table has rows. |
| `woocommerce_after_account_customer_stock_notifications_pending` | Action | `bool $has_pending` | After the **Awaiting confirmation** table. Fires only when that table has rows. |
| `woocommerce_before_account_customer_stock_notifications_pagination` | Action | None | After the active table, before its pagination. Fires whenever the active table has rows, even with a single page. |
| `woocommerce_after_account_customer_stock_notifications` | Action | `bool $has_items` | After the tables. |

## Settings

The **Back in stock notifications** section in **WooCommerce > Settings > Products > Inventory** is filtered by `woocommerce_customer_stock_notifications_settings` (`array $settings`, standard settings API fields). Since 11.5.0 the section is listed whether or not the feature is on.

| Option | Setting | Value when never saved |
|---|---|---|
| `woocommerce_feature_customer_stock_notifications_enabled` | Enable notifications | `no` |
| `woocommerce_customer_stock_notifications_allow_signups` | Allow sign-ups | `no` |
| `woocommerce_customer_stock_notifications_require_double_opt_in` | Require double opt-in to sign up | `yes` |
| `woocommerce_customer_stock_notifications_unverified_deletions_days_threshold` | Delete unverified sign-ups (days) | `0` (keep them) |
| `woocommerce_customer_stock_notifications_require_account` | Require login | `no` |

Checkbox options store `yes` or `no`. New stores save the first three as `yes` at install. The 11.5.0 update saves **Allow sign-ups** and **Require double opt-in to sign up** as `yes` where they were never saved and the feature is off, and as `no` where the feature was already on.

## Data store and privacy hooks

These fire from any code path that saves through the data store, including the admin screens, bulk actions and the privacy eraser.

| Action | Arguments | Fires |
|---|---|---|
| `woocommerce_new_stock_notification` | `int $notification_id`, `Notification $notification` | After a sign-up is created. With double opt-in it's still `pending`; without it, it's already `active`. |
| `woocommerce_update_stock_notification` | `int $notification_id`, `Notification $notification` | After a sign-up is updated, whether or not anything changed. Also fires inside send batches, so defer remote calls. |
| `woocommerce_stock_notification_status_changed` | `int $notification_id`, `string $status_from`, `string $status_to`, `Notification $notification` | After an update changes the status. Doesn't fire when a sign-up is created. To act on every confirmed sign-up, handle `woocommerce_new_stock_notification` when `get_status()` is `active`, and this hook when `$status_to` is `active`. |
| `woocommerce_delete_stock_notification` | `int $notification_id`, `Notification $notification` | After a sign-up is deleted. |
| `woocommerce_privacy_before_remove_stock_notification_personal_data` | `int $notification_id`, `string $original_email`, `Notification $notification` | Before the privacy eraser deletes a pending sign-up or anonymizes any other. The last chance to see the original email and user ID. |

## REST API

Two read-only routes. Both need the `manage_woocommerce` capability.

-   `GET /wp-json/wc/v3/stock-notifications`
-   `GET /wp-json/wc/v3/stock-notifications/{id}` (returns `404` with `woocommerce_rest_stock_notification_invalid_id` for an unknown ID)

**Collection parameters:**

-   `page`, `per_page` (default 10, max 100), `offset`
-   `order` (`asc` or `desc`, default `desc`), `orderby` (`id`, `date_created`, `date_modified`, `date_notified`; default `date_created`)
-   `status` (array of statuses), `product_id` (array; a variable product ID also matches its variations), `user_id`, `email` (exact match)
-   `after`, `before` (creation date), `notified_after`, `notified_before` (send date), `dates_are_gmt` (default `false`). The `after` dates are inclusive, the `before` dates exclusive.
-   `context` (`view` or `edit`)

Responses include `X-WP-Total` and `X-WP-TotalPages` headers, and `Link` headers for the previous and next page.

**Response fields:** `id`, `status`, `product_id`, `parent_id`, `variation_id`, `sku`, `posted_attributes`, `user_id` (`0` for guests), `user_email`, `cancellation_source`, `product_permalink`, and `date_created`, `date_modified`, `date_confirmed`, `date_notified`, `date_last_attempt`, `date_cancelled`, each with a `_gmt` variant. `posted_attributes` is an object. `parent_id`, `variation_id`, `sku` and `product_permalink` are `null` when the product no longer exists; `product_id` keeps the stored ID. Each item has `self` and `collection` links, and an `up` link to its product or variation.

Filter each item with `woocommerce_rest_prepare_stock_notification` (`WP_REST_Response $response`, `Notification $notification`, `WP_REST_Request $request`). The callback must return a `WP_REST_Response`; anything else is ignored.

## Analytics

The **Analytics > Stock notifications** report has these extension points:

| Hook | Type | Arguments | Purpose |
|---|---|---|---|
| `woocommerce_rest_prepare_report_stock_notifications` | PHP filter | `WP_REST_Response $response`, `array $report`, `WP_REST_Request $request` | Change a report table row. |
| `woocommerce_rest_prepare_report_stock_notifications_stats` | PHP filter | `WP_REST_Response $response`, `array $report`, `WP_REST_Request $request` | Change a stats interval. |
| `woocommerce_report_stock_notifications_export_columns` | PHP filter | `array $export_columns` | CSV export columns (column ID => label). |
| `woocommerce_report_stock_notifications_prepare_export_item` | PHP filter | `array $export_item`, `array $item` | Values of one CSV export row. |
| `woocommerce_admin_stock_notifications_report_charts` | JS filter | Charts array | Summary charts. |
| `woocommerce_admin_stock_notifications_report_filters` | JS filter | Filters array | The **Show** filter options. |
| `woocommerce_admin_stock_notifications_report_advanced_filters` | JS filter | Advanced filters object | Advanced filters. None are built in. |

JS filters use `addFilter` from `@wordpress/hooks`. They are applied once, when the report script loads, so add yours before that.
