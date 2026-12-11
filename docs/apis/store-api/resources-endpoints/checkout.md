# Checkout API 

The checkout API facilitates the creation of orders (from the current cart) and handling payments for payment methods.

All checkout endpoints require either a [Nonce Token](/docs/apis/store-api/nonce-tokens) or a [Cart Token](/docs/apis/store-api/cart-tokens) otherwise these endpoints will return an error.

## Get Checkout Data

Returns data required for the checkout. This includes a draft order (created from the current cart) and customer billing and shipping addresses. The payment information will be empty, as it's only persisted when the order gets updated via POST requests (right before payment processing).

```http
GET /wc/store/v1/checkout
```

There are no parameters required for this endpoint.

```sh
curl --header "Nonce: 12345" --request GET https://example-store.com/wp-json/wc/store/v1/checkout
```

### Example Response

```json
{
  "order_id": 146,
  "status": "checkout-draft",
  "order_key": "wc_order_VPffqyvgWVqWL",
  "customer_note": "",
  "customer_id": 1,
  "billing_address": {
    "first_name": "Peter",
    "last_name": "Venkman",
    "company": "",
    "address_1": "550 Central Park West",
    "address_2": "Corner Penthouse Spook Central",
    "city": "New York",
    "state": "NY",
    "postcode": "10023",
    "country": "US",
    "email": "admin@example.com",
    "phone": "555-2368"
  },
  "shipping_address": {
    "first_name": "Peter",
    "last_name": "Venkman",
    "company": "",
    "address_1": "550 Central Park West",
    "address_2": "Corner Penthouse Spook Central",
    "city": "New York",
    "state": "NY",
    "postcode": "10023",
    "country": "US"
  },
  "payment_method": "",
  "payment_result": {
    "payment_status": "",
    "payment_details": [],
    "redirect_url": ""
  }
}
```

## Update checkout data

This endpoint allows you to update the checkout data for the current order. This can be called from the frontend to persist checkout fields, for example.

```http
PUT /wc/store/v1/checkout?__experimental_calc_totals=true
```

Note the `__experimental_calc_totals` parameter. This is used to determine if the cart totals should be recalculated. This should be set to true if the cart totals are being updated in response to a PUT request, false otherwise.

| Attribute           | Type   | Required | Description                                         |
| :------------------ | :----- | :------: | :-------------------------------------------------- |
| `additional_fields` | object |    No    | Name => value pairs of additional fields to update. |
| `payment_method`    | string |    No    | The ID of the payment method selected.              |
| `order_notes`       | string |    No    | Order notes.                                        |
| `regulatory_fields` | object |    No    | Field ID => value pairs of regulatory fields typed so far. See [Regulatory fields](#regulatory-fields). |

```sh
curl --header "Nonce: 12345" --request PUT https://example-store.com/wp-json/wc/store/v1/checkout?additional_fields[plugin-namespace/leave-on-porch]=true&additional_fields[plugin-namespace/location-on-porch]=dsdd&payment_method=bacs&order_notes=Please%20leave%20package%20on%20back%20porch
```

### Example Request

```json
{
  "additional_fields": {
    "plugin-namespace/leave-on-porch": true,
    "plugin-namespace/location-on-porch": "dsdd"
  },
  "payment_method": "bacs",
  "order_notes": "Please leave package on back porch"
}
```

### Example Response

```json
{
    "order_id": 1486,
    "status": "checkout-draft",
    "order_key": "wc_order_KLpMaJ054PVlb",
    "order_number": "1486",
    "customer_note": "",
    "customer_id": 1,
    "billing_address": {
        "first_name": "Peter",
        "last_name": "Venkman",
        "company": "",
        "address_1": "550 Central Park West",
        "address_2": "Corner Penthouse Spook Central",
        "city": "New York",
        "state": "NY",
        "postcode": "10023",
        "country": "US",
        "email": "admin@example.com",
        "phone": "555-2368"
    },
    "shipping_address": {
        "first_name": "Peter",
        "last_name": "Venkman",
        "company": "",
        "address_1": "550 Central Park West",
        "address_2": "Corner Penthouse Spook Central",
        "city": "New York",
        "state": "NY",
        "postcode": "10023",
        "country": "US"
    },
    "payment_method": "bacs",
    "payment_result": null,
    "additional_fields": {
        "plugin-namespace/leave-on-porch": true,
        "plugin-namespace/location-on-porch": "dsdd"
    },
    "__experimentalCart": { ... },
    "extensions": {}
}
```

Note the `__experimentalCart` field that is returned as part of the response. Totals will be updated on the front-end following a PUT request. This makes it possible to manipulate cart totals in response to fields persisted via the PUT request.

## Process Order and Payment

Accepts the final customer addresses and chosen payment method, and any additional payment data, then attempts payment and
returns the result.

```http
POST /wc/store/v1/checkout
```

| Attribute           | Type   | Required | Description                                                         |
| :------------------ | :----- | :------: | :------------------------------------------------------------------ |
| `billing_address`   | object |   Yes    | Object of updated billing address data for the customer.            |
| `shipping_address`  | object |   Yes    | Object of updated shipping address data for the customer.           |
| `customer_note`     | string |    No    | Note added to the order by the customer during checkout.            |
| `payment_method`    | string |   Yes    | The ID of the payment method being used to process the payment.     |
| `payment_data`      | array  |    No    | Data to pass through to the payment method when processing payment. |
| `customer_password` | string |    No    | Optionally define a password for new accounts.                      |
| `expected_total`    | string |    No    | Total the shopper confirmed, in minor units. See note below.        |
| `regulatory_fields` | object |    No    | Field ID => value pairs for the regulatory fields the cart lists. See [Regulatory fields](#regulatory-fields). |

`expected_total` is a string in the smallest unit of the store currency (e.g. cents), matching the cart `totals.total_price` format. When provided, the order is rejected with a `409` (`woocommerce_rest_checkout_total_mismatch`) if the total the server calculates for the request no longer matches it, and the refreshed cart is returned so the client can display the updated total. Omit it to skip the check — e.g. for flows that cannot know the final total up front, such as some express payment methods.

```sh
curl --header "Nonce: 12345" --request POST https://example-store.com/wp-json/wc/store/v1/checkout?payment_method=paypal&payment_data[0][key]=test-key&payment_data[0][value]=test-value
```

### Example Request

```json
{
  "billing_address": {
    "first_name": "Peter",
    "last_name": "Venkman",
    "company": "",
    "address_1": "550 Central Park West",
    "address_2": "Corner Penthouse Spook Central",
    "city": "New York",
    "state": "NY",
    "postcode": "10023",
    "country": "US",
    "email": "admin@example.com",
    "phone": "555-2368"
  },
  "shipping_address": {
    "first_name": "Peter",
    "last_name": "Venkman",
    "company": "",
    "address_1": "550 Central Park West",
    "address_2": "Corner Penthouse Spook Central",
    "city": "New York",
    "state": "NY",
    "postcode": "10023",
    "country": "US"
  },
  "customer_note": "Test notes on order.",
  "create_account": false,
  "payment_method": "cheque",
  "payment_data": [],
  "extensions": {
    "some-extension-name": {
      "some-data-key": "some data value"
    }
  }
}
```

### Example Response

```json
{
  "order_id": 146,
  "status": "on-hold",
  "order_key": "wc_order_VPffqyvgWVqWL",
  "customer_note": "",
  "customer_id": 1,
  "billing_address": {
    "first_name": "Peter",
    "last_name": "Venkman",
    "company": "",
    "address_1": "550 Central Park West",
    "address_2": "Corner Penthouse Spook Central",
    "city": "New York",
    "state": "NY",
    "postcode": "10023",
    "country": "US",
    "email": "admin@example.com",
    "phone": "555-2368"
  },
  "shipping_address": {
    "first_name": "Peter",
    "last_name": "Venkman",
    "company": "",
    "address_1": "550 Central Park West",
    "address_2": "Corner Penthouse Spook Central",
    "city": "New York",
    "state": "NY",
    "postcode": "10023",
    "country": "US"
  },
  "payment_method": "cheque",
  "payment_result": {
    "payment_status": "success",
    "payment_details": [],
    "redirect_url": "https://local.wordpress.test/block-checkout/order-received/146/?key=wc_order_VPffqyvgWVqWL"
  }
}
```

## Regulatory fields

Some countries require extra information with every order, such as the CPF or CNPJ in Brazil. WooCommerce decides which fields apply from where the order is delivered, and lists them in the `regulatory_fields` property of the [cart response](/docs/apis/store-api/resources-endpoints/cart#cart-response).

Send a value for each listed field in the `regulatory_fields` object, keyed by field ID:

```json
{
  "regulatory_fields": {
    "br_tax_id": "529.982.247-25"
  }
}
```

- When the order is placed (`POST`), a missing required value or a value that is not valid rejects the order with a `400` and the code `woocommerce_rest_invalid_regulatory_field`. The error data names the field in `field`.
- Values are stored without punctuation and returned that way in the checkout response, for example `52998224725`.
- Values for fields the cart does not list are ignored.
- A `PUT` keeps the values as typed for the rest of the session, without validating them, so a checkout page can restore them after a reload.

Express payment methods are not supported for orders that need a regulatory field. They place the order without the checkout form, so unless the shopper already typed the value in the form, the value is missing and the order is rejected with the error above. No order is created, and the payment step is never reached. The shopper has to enter the value in the checkout form and pay from there.

## Payment Data

There are many payment gateways available for merchants to use, and each one will be expecting different `payment_data`. We cannot comprehensively list all expected requests for all payment gateways, and we would recommend reaching out to the authors of the payment gateway plugins you're working with for further information.

The example below shows the payment data the [WooCommerce Stripe Payment Gateway](https://wordpress.org/plugins/woocommerce-gateway-stripe/) sends for a card payment. Other Stripe payment methods send different data, and the gateway may change it between releases, so check [the gateway source](https://github.com/woocommerce/woocommerce-gateway-stripe) for the current implementation.

For cards, the gateway creates a [Stripe PaymentMethod](https://docs.stripe.com/api/payment_methods) in the browser with Stripe.js and sends its ID. The PaymentIntent is created and confirmed on the server when the order is processed, so you don't send a PaymentIntent yourself. The older `stripe_source` key used Stripe's deprecated Sources API.

```json
{
  "payment_method": "stripe",
  "payment_data": [
    {
      "key": "payment_method",
      "value": "stripe"
    },
    {
      "key": "wc-stripe-payment-method",
      "value": "pm_xxxxxxxxxxxxx"
    }
  ]
}
```
