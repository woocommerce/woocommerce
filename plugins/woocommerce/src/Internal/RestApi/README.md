# WooCommerce REST API (v4 and above)

**⚠️ IMPORTANT: REST API v4 is currently in development and is NOT public.**

This directory contains the implementation of WooCommerce's REST API v4, which represents a complete architectural rewrite of the REST API system.

Only `Routes/V4/` is the experimental v4 API. Other code in this directory is shared with the production endpoints and must stay if the v4 routes are removed:

- `Refunds/`: the version-neutral refund engine used by the wc/v3 refund endpoints and the v4 routes.
- `ProductRequestPreparationTrait.php`: used by the wc/v2 and wc/v3 product endpoints.
- `OrderLineItemValidationTrait.php`: used by the wc/v1, wc/v2 and wc/v3 order endpoints.
- `InteractiveSessionCheck.php`: used by the wc-admin plugin and onboarding endpoints.

`Routes/V4/` now contains only no-op compatibility stubs and two `class_alias` shims, kept to avoid a
mid-upgrade fatal if an in-place update swaps files out from under a request that already resolved
one of the old v4 class names (see `src/Autoloader.php` for background on this class of issue).
