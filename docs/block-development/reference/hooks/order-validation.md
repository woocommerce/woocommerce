---
sidebar_label: Order validation hooks
---

# Order validation hooks by checkout flow

WooCommerce exposes different validation hooks for classic checkout and Store API checkout. Use the hook for the flow your extension supports. This reference describes WooCommerce 11.4.1.

| Flow | Hook or integration point | When it runs |
| --- | --- | --- |
| Classic shortcode checkout | `woocommerce_after_checkout_validation( $data, $errors )` | WooCommerce passes the submitted checkout data and a `WP_Error` object after its checkout checks. Add a validation error to prevent the current checkout submission from proceeding to order creation or payment. |
| Checkout block or an integration that submits the current cart through `POST /wc/store/v1/checkout` | `woocommerce_checkout_validate_order_before_payment( $order, $errors )` | WooCommerce passes the populated `WC_Order` and a `WP_Error` object during final validation, before payment. A draft order may already exist when this hook runs. |
| Payment for an existing order through `POST /wc/store/v1/checkout/{ORDER_ID}` | `woocommerce_checkout_validate_order_before_payment( $order, $errors )` | The same action runs on the existing `WC_Order` during its final validation. Validate against the order data. This handler validates the existing order without using the cart. |
| Classic customer payment link for an existing order | `woocommerce_before_pay_action( $order )` | The classic payment handler invokes this action before it attempts payment. This is the existing-order payment flow and the hook receives the order only. |
| WooCommerce AI shopping (UCP) with a payable checkout handed off to the store | `woocommerce_checkout_validate_order_before_payment( $order, $errors )` | WooCommerce validates the populated order before handing the shopper off to pay at the store. Treat the handoff and the eventual payment as distinct steps. |
| Orders created in wp-admin or through the WooCommerce Orders REST API | Validate through the corresponding admin or API integration | These flows create or save orders separately from shopper checkout. The checkout-validation hooks in the preceding rows apply when the relevant checkout handler runs. |
| A plugin creates an order directly with `wc_create_order()` or saves a `WC_Order` | Validate in the calling integration | Apply the integration’s rule before calling `wc_create_order()` or `$order->save()`. The `wc_create_order()` helper saves the order internally. |

For express payment buttons, check which handler the gateway and version use. For example, the Stripe extension's Express Checkout Element in 11.3.0 uses the Store API for both current-cart checkout and payment for an existing order.

The Store API's `woocommerce_store_api_cart_errors( $errors, $cart )` action provides earlier cart feedback and also runs when Store API checkout validates the cart. Use final order validation for rules that need the populated order. Reading or updating checkout draft data is a separate step from submitting checkout for payment. The `woocommerce_is_purchasable` filter belongs to product purchase eligibility. Variations also expose `woocommerce_variation_is_purchasable`.

Test every flow your extension supports. Confirm that an allowed order can proceed and that a rejected order stops at the intended step with a useful error. If the rule must cover orders created outside shopper checkout, test those integrations separately.

See the [Hook alternatives](https://developer.woocommerce.com/docs/block-development/reference/hooks/hook-alternatives/), [Store API Checkout](https://developer.woocommerce.com/docs/apis/store-api/resources-endpoints/checkout/), [Store API Checkout order](https://developer.woocommerce.com/docs/apis/store-api/resources-endpoints/checkout-order/), and [WooCommerce endpoints](https://developer.woocommerce.com/docs/best-practices/urls-and-routing/woocommerce-endpoints/) references.
