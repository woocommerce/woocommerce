# WooCommerce REST API (v4 and above)

**⚠️ IMPORTANT: REST API v4 is currently in development and is NOT public.**

This directory contains the implementation of WooCommerce's REST API v4, which represents a complete architectural rewrite of the REST API system.

Only `Routes/V4/` is the experimental v4 API. Other code in this directory is shared with the production endpoints and must stay if the v4 routes are removed:

- `Refunds/`: the version-neutral refund engine used by the wc/v3 refund endpoints and the v4 routes.
- `ProductRequestPreparationTrait.php`: used by the wc/v2 and wc/v3 product endpoints.
- `OrderLineItemValidationTrait.php`: used by the wc/v1, wc/v2 and wc/v3 order endpoints.
- `AddressNamesTrait.php`: used by the wc/v2 and wc/v3 order and customer endpoints.
- `InteractiveSessionCheck.php`: used by the wc-admin plugin and onboarding endpoints.

## Using v4 code outside v4

Don't use code from `Routes/V4/` outside v4. The v4 API is planned for removal, and anything that depends on its code would break. The v4 routes are off by default (`rest-api-v4` feature flag), but the classes load even when the flag is off, so nothing stops production code from depending on them by mistake.

If you need logic from `Routes/V4/`, extract it and add it where it makes sense for your implementation.

---

**Note**: This API is not ready for production use. Do not use in production environments.
