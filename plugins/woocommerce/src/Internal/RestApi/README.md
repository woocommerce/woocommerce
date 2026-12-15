# WooCommerce REST API (v4 and above)

**⚠️ IMPORTANT: REST API v4 is currently in development and is NOT public.**

This directory contains the implementation of WooCommerce's REST API v4, which represents a complete architectural rewrite of the REST API system.

Only `Routes/V4/` is the experimental v4 API. Other code in this directory is shared with the production endpoints and must stay if the v4 routes are removed:

- `Refunds/`: the version-neutral refund engine used by the wc/v3 refund endpoints and the v4 routes.
- `ProductRequestPreparationTrait.php`: used by the wc/v2 and wc/v3 product endpoints.
- `OrderLineItemValidationTrait.php`: used by the wc/v1, wc/v2 and wc/v3 order endpoints.
- `InteractiveSessionCheck.php`: used by the wc-admin plugin and onboarding endpoints.

## Using v4 code outside v4

Don't use code from `Routes/V4/` outside v4. The v4 routes are off by default (`rest-api-v4` feature flag), but the classes load even when the flag is off, so nothing stops production code from depending on them by mistake.

If code outside v4 needs something from `Routes/V4/`, first move the shared part to a version-neutral namespace, as [PR #68733](https://github.com/woocommerce/woocommerce/pull/68733) did for `Refunds/`.

The exceptions are `includes/rest-api/Server.php`, which registers the routes, and tests of v4 code.

Two existing uses don't follow this rule. Don't copy them, and move the classes out of `Routes/V4/` before removing the v4 routes:

- `Routes/V4/Orders/OrderLineMetaValidator.php`: used by the wc/v2 and wc/v3 order endpoints.
- `Routes/V4/ShippingZoneMethod/ShippingZoneMethodService.php`: used by the shipping method abilities.

---

**Note**: This API is not ready for production use. Do not use in production environments.
