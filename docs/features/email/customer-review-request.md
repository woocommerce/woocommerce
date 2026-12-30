---
post_title: Customer review request email
sidebar_label: Customer review request
---

# Customer Review Request

## Overview

The Customer Review Request feature emails customers a few days after their order is marked completed, asking them to review the products they bought. The email links to a dedicated tokenized landing page where the customer rates and reviews the products they choose, and submits everything in a single form.

The feature lives in the `Automattic\WooCommerce\Internal\OrderReviews` namespace and registers its WordPress hooks only when the feature flag is on.

## Feature flag

The feature ships **off by default** behind the `customer_review_request` feature flag (beta). Merchants enable it under **WooCommerce → Settings → Advanced → Features**. While the flag is off, none of the feature's hooks run, the review-request email is not registered with `WC_Emails`, and no host page is created. Enabling it registers the hooks and seeds the host page (see "Host page" below).

## How it works

When the feature is enabled, these pieces register their hooks:

- **Scheduler** — on order completion, schedules the delayed email via Action Scheduler, and cancels it if the order later leaves the eligible set (cancelled, refunded, processing, on-hold, pending, failed, trashed, deleted). It also skips scheduling when nothing on the order is reviewable (see "Skip when nothing is reviewable" below).
- **Endpoint** — routes `/review-order/{id}/?key={order_key}` to the WC-managed Review Order page and renders it through the `[woocommerce_review_order]` shortcode. Access requires a matching order key, an eligible status and a billing email on the order; for an order that has a customer id, a logged-in visitor must be that customer (guests, and anyone holding the key for a customer-less guest order, still pass).
- **SubmissionHandler** — the `wc-ajax` endpoint that stores submitted reviews, one per `(product, variation)` slot. Each one is saved through `wp_handle_comment_submission()`, as on the product page, so the store's Discussion settings and plugins that check comments apply. While a review is being saved, `$_POST` also holds the fields the product form would send (`comment_post_ID`, `comment` and `rating`, plus `author` and `email` for guests). The purchase check is skipped, and the flood check only counts earlier attempts at the same review. It refuses a row the customer has already reviewed on this order. As on the product page, a submitted review cannot be edited. A review the store marked as spam or moved to the trash no longer counts, so the customer can write a new one, which is stored separately.
- **CommentFormHooks** — runs the product review form's hooks, such as `comment_form_after_fields` and `comment_form_submit_button`, once around the submit button. Plugins that add a field there, such as a CAPTCHA, show it once for the whole form.
- **CaptchaResponses** — CAPTCHA services accept a code only once, but plugins check it for every review. While the reviews of one submission are saved, the service's approval is reused for the same request. This covers plugins that contact the service through WordPress's HTTP functions.
- **ItemEligibility** — decides which line items are reviewable, excludes fully-refunded items, and keeps each variation's row independent.

`StarRating` and `Meta` are stateless view helpers the templates call directly.

## Host page

When the feature is enabled, WooCommerce creates and maintains a dedicated Review Order page (slug `review-order`, embedding the `[woocommerce_review_order]` shortcode). It is seeded by any "create default WooCommerce pages" run — fresh install, activation, database upgrade, and **Status → Tools → Create default WooCommerce pages** — and is self-healing: if the page is unpublished or the stored page option is re-pointed, it is restored on the next load. The page is hidden from nav menus and `wp_list_pages()` / `core/page-list` output, and is labeled "— Review Order Page" in the admin Pages list (matching how Cart / Checkout / Shop / My account are labeled). Its theme-rendered page title is suppressed so it does not duplicate the body `<h1>`.

## Skip when nothing is reviewable

If an order would land on the empty "nothing to review" page anyway, no email is scheduled or sent. At schedule time the Scheduler skips the order and logs the reason `no reviewable items`; at send time the email re-checks and is silently dropped if every item has since been reviewed or stopped taking reviews (for example, the admin turns off reviews or unpublishes the product during the delay window). The email is also dropped at send time when the order has no billing email, even if a filter supplies a recipient, because the page refuses such an order.

A customer can still reach the empty-state page directly — by finishing or losing their reviewable items after the email went out, or by opening a bookmarked or admin-shared link — so `customer-review-order-empty.php` keeps rendering that fallback.

## Per-variation reviews

The Review Order page renders one row per reviewable slot — a distinct `(product, variation)` pair — rather than one per raw line item. `customer-review-order.php` passes the items through `ItemEligibility::unique_slot_items()` first, so two line items of the same variation collapse into a single row. Two *different* variations of one variable product (e.g. a T-shirt purchased in Small + Medium) still get two distinct rows, each with its own image and attribute summary, and each can carry an independent rating + text review.

Storage is on the parent product post — WC reviews don't live on variations — but the line item context is captured via two pieces of comment meta written by `SubmissionHandler` alongside `_review_order_id`:

- `_review_variation_id` — the line item's `variation_id` (`0` for simple products, kept for symmetry).
- `_review_variation_summary` — the attribute summary at the moment the review was written (e.g. `"Size: Small, Colour: Red"`). Captured as a snapshot so historical reviews stay readable even if the variation is later retired or its attribute terms are renamed.

`ItemEligibility::find_existing_review()` keys by `(order_id, product_id, variation_id, email)`, so each variation row shows its own review on revisit. The Review Order row template renders the variation's attribute summary via `ItemEligibility::format_variation_summary()`, which restricts the attributes to the live variation's whitelisted slugs before passing them to `wc_get_formatted_variation()` — third-party item meta (engraving, gift-wrap, custom add-ons) is intentionally excluded so private personalisation data can't leak into the public review snapshot.

On the parent product's single-product Reviews tab, the variation summary is prepended above each comment body through the existing `woocommerce_review_before_comment_text` action; reviews without the summary meta render unchanged. The theming class is `.woocommerce-review__variation-summary`.

## Tokenized URL helper

```php
$url = wc_get_review_order_url( $order );
```

Returns the tokenized review-order URL for a given `WC_Order`. Use this rather than constructing the URL manually so the helper's filter and pretty/plain-permalink fallback both apply.

## Filter and action reference

### Filters

- `woocommerce_should_send_review_request` (`bool`, `WC_Order`)  
  Return `false` to skip scheduling the email for a specific order.

- `woocommerce_review_request_delay_seconds` (`int`)  
  Override the delay (in seconds) before the email fires. Defaults to the value configured on the email settings screen.

- `woocommerce_review_order_url` (`string`, `WC_Order`)  
  Replace the URL emitted by `wc_get_review_order_url()`.

- `woocommerce_review_order_eligible_statuses` (`string[]`, `WC_Order|null`)  
  The order statuses treated as eligible. Defaults to `[ 'completed' ]`. The same list is consulted at four points: the route-level page gate, the AJAX submission handler, the send-time re-check, and the scheduler's cancellation (a queued email is unscheduled only when the order leaves this set). Initial scheduling stays tied to the `completed` transition, so widening this filter does not queue a request when an order enters the added status; it only keeps a queued request alive through transitions inside the expanded set and lets the page and send pass. The second argument is the order, or `null` when the scheduler evaluates a status change without a resolved order.

- `woocommerce_review_order_eligible_items` (`WC_Order_Item[]`, `WC_Order`)  
  The order items considered reviewable. The default callback excludes fully-refunded items. Beyond choosing which rows the page renders, it feeds the actionable-items check at both schedule time and send time, so emptying it for an order suppresses scheduling and sending too.

- `woocommerce_review_order_captcha_approved` (`bool`, `array $response`, `string $url`)  
  Whether an HTTP response received while reviews are saved approves a single-use CAPTCHA code, so it can be reused for the other reviews sent together. Defaults to `true` when an address ending in `/siteverify` answers with `success`. Return `true` for the approval of a service that answers differently.

- `woocommerce_review_order_rating_labels` (`array<int,string>`)  
  Customize the 1-5 star labels surfaced beside the control. Defaults to `Very poor / Not that bad / Average / Good / Perfect`.

### Actions

#### Send pipeline

- `woocommerce_send_review_request` (`int $order_id`)  
  Action Scheduler hook. `Scheduler` enqueues this for each eligible order when the order moves to `completed`, with the delay configured on the email settings screen. When the delay elapses, Action Scheduler fires the hook and WC's transactional-email pipeline re-dispatches it as `woocommerce_send_review_request_notification` (the hook is registered with the pipeline in `WC_Emails::init_transactional_emails()`). Useful for plugins that need to observe the scheduled send without owning the email itself. It is a plain `do_action`, so a callback's return value cannot cancel the send — to prevent a send, use the `woocommerce_should_send_review_request` filter (evaluated at schedule time) instead.

- `woocommerce_send_review_request_notification` (`int $order_id`)  
  Transactional email pipeline action, fired by `WC_Emails` after `woocommerce_send_review_request`. `WC_Email_Customer_Review_Request::trigger()` listens here and builds + sends the email. Useful when you need to add a second listener (e.g. analytics) alongside the built-in mailer.

#### Form

- `woocommerce_review_order_form_fields` (`WC_Order_Item_Product`, `WC_Product`, `WC_Order`, `int $row_index`)  
  Fires after each row's image / rating / review columns, as a sibling of `.woocommerce-review-order__item-row` and immediately before `</li>`. Echo extra fields directly; they render below the row's columns so injected UI doesn't disturb the three-column layout. It does not fire for products already reviewed on this order, which have no form.

- `woocommerce_review_order_submitted` (`WC_Order $order`, `array $results`)  
  Fires after the form has been processed, even when some rows ended in `error`. `$results` is the per-row outcome map keyed by row index, with `product_id`, `variation_id`, `status` (`ok | pending_moderation | error`), (on success) `comment_id`, and (on failure) `error`. An error can also carry a customer-facing `message` in plain text, such as the reason WordPress or a plugin gave for refusing the review. Escape it before printing it as HTML. If a plugin throws or calls `wp_die()` before a review is stored, only that row ends in `error`, with the `wp_die()` text as its `message`. If it happens after the review is stored, the row still reports the review as saved. That includes this action: a callback cannot replace the response with its own. Exceptions are logged under the `order-reviews` source.

## Post-submit thank-you flow

After a successful AJAX submission the thank-you view is shown in place of the form, re-using the empty-state copy. Both views add a line when a review on the order is awaiting approval. If any row failed, the form stays visible so the per-row error notes remain readable. If the whole request fails, for example because the page expired, the script shows one message above the form and focuses it. Rows that were saved, or that can no longer be reviewed, are locked and are not sent again.

Refreshing the page or re-clicking the email link re-renders the form for any remaining items — server-side routing is unchanged, so there is no URL hop and no server-side flag.

## Theme overrides

The page renders through `wc_get_template()`, so themes can override any of:

- `templates/order/customer-review-order.php` — the page wrapper. Branches between the form view and the empty-state thank-you view, and pre-computes the per-row decisions consumed by the row template. Guests also get a `reviewer_name` field for the name shown on their reviews; without it, as in an override copied before 11.6.0, the billing name is used. The submit button is printed through `CommentFormHooks::render_submit()`; an override without that call shows no CAPTCHA fields.
- `templates/order/customer-review-order-row.php` — one form row per item that has no review for this order yet.
- `templates/order/customer-review-order-reviewed-row.php` — read-only row for an item already reviewed on this order. Receives `rating` and `text`.
- `templates/order/customer-review-order-empty.php` — thank-you view rendered when no actionable rows remain (every item already reviewed for this order, or every item skipped because its product does not take reviews).
- `templates/order/star-rating.php` — the accessible star-rating control partial.

To override, copy a template into your theme while preserving the relative path:

- `templates/order/customer-review-order.php` → `yourtheme/woocommerce/order/customer-review-order.php`
- `templates/order/customer-review-order-row.php` → `yourtheme/woocommerce/order/customer-review-order-row.php`
- `templates/order/customer-review-order-empty.php` → `yourtheme/woocommerce/order/customer-review-order-empty.php`
- `templates/order/star-rating.php` → `yourtheme/woocommerce/order/star-rating.php`

### Theme-aware classes used by the page

The templates lean on built-in WC/WP classes so the active theme drives the styling instead of opinionated SCSS:

- The disabled-products notice composes with `.woocommerce-info` — themes that already restyle classic WC notices automatically restyle this one too.
- The customer/order meta line uses `.woocommerce-breadcrumb` so it adopts the theme's small-grey-secondary-text treatment.
- The Submit button picks up `wc_wp_theme_get_element_class_name( 'button' )` (i.e. `wp-element-button` on block themes), so block themes paint it with their button styling.

If you do override `customer-review-order.php`, preserve those class names so theme integrators don't have to re-style the page from scratch.

## Email template overrides

The HTML and plain-text bodies of the email itself follow standard WC conventions:

- `templates/emails/customer-review-request.php`
- `templates/emails/plain/customer-review-request.php`
- `templates/emails/block/customer-review-request.php` (block-based email editor)

## Tests

PHPUnit tests live under `plugins/woocommerce/tests/php/src/Internal/OrderReviews/` (plus the email-class test under `plugins/woocommerce/tests/php/includes/emails/`); the Playwright specs are in `plugins/woocommerce/tests/e2e/tests/order/review-order-page.spec.ts`.

```bash
pnpm --filter=@woocommerce/plugin-woocommerce test:php:env -- --filter "OrderReviews|Customer_Review_Request"
pnpm --filter=@woocommerce/plugin-woocommerce test:e2e:default --grep "Customer Review Request — Review Order page"
```

## Accessibility notes

- The star-rating control is a group of five native `<input type="radio">` elements inside a wrapper that carries the ARIA `role="radiogroup"` and `aria-labelledby` pointing at the rating label. The visual stars are SVG; the inputs themselves are visually hidden but remain in the accessibility tree.
- Keyboard navigation is supported via Arrow keys and Home/End. The horizontal keys follow the visual order in both LTR and RTL; the vertical keys are direction-independent.
- The caption below the stars is visual only: it is neither a live region nor the group's `aria-describedby` target, because each radio's own label already carries the rating text.
- The stars follow the store's rating settings: with ratings turned off they are not rendered and a submitted rating is ignored, and with ratings optional a review can be saved without one. When ratings are required, a rating is only needed once the row has review text, so the group carries no `aria-required` and the label carries no required marker. `SubmissionHandler` skips empty rows and refuses one without text (`text_required`) or without a required rating (`rating_required`), while still saving the other rows. The script then focuses the first textarea that needs text, and each one points at its message through `aria-invalid` and `aria-describedby`.
- Guests have to enter a name when the store requires one for comments (`require_name_email`). The field then has `required` and a marker, as on the product review form.
- The mandatory-rating error paragraph is rendered empty by the row template so it exists before the script writes to it. It is not a live region: on submit the script focuses the first star of the first invalid group and scrolls the message to the top of the viewport, then the focused star into view, since at 600px and below a short viewport cannot hold both. Each radio points at the message through `aria-invalid` and `aria-describedby`.
- Per-row outcomes are written into the row's pre-rendered `role="status"` paragraph. The script re-creates either paragraph if an override drops it, but a live region added at the moment its text changes is not announced, so overrides should keep them.
- The Submit button is gated with `aria-disabled` rather than `disabled`, so it stays focusable while the form is incomplete. Because a focusable button that does nothing needs an explanation, the script appends a hint next to it and points the button at it with `aria-describedby`, then hides the hint and drops the link once a row has been edited.
- After a successful submission focus moves to the thank-you heading, which is why the success block's `.woocommerce-review-order__empty-title` in `customer-review-order.php` carries `tabindex="-1"`. The standalone empty-state template needs none, since that is a full page load. The page heading carries one so dismissing the disabled-products notice can hand focus back.
- The host-page heading suppression keeps the chrome `<h1>` from duplicating the body `<h1>`, avoiding the "page announced twice" issue with screen readers.
