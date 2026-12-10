# Shared ability definitions

The classes in this folder, such as `ExtensibleAbilities` and `ActionableAbility`, work for every resource: Core's `product`, `order` or `coupon`, and the resources that extensions register. They are public API, so extensions build on them as well.

## Keep resource-specific logic out

Code in this folder must not know about any one resource. Do not add:

- A check on a resource name, such as `'order' === $this->get_resource()`.
- A reference to the class, function or data of one resource, such as `WC_Order`, `wc_get_product()`, stock, order statuses or emails.
- A method or argument that only one resource uses.

When a resource needs its own behavior, add an optional callback to one of the existing `register_` functions of `ExtensibleAbilities`, and call it from the shared code without knowing which resource it belongs to. Register Core's callbacks with Core's resources in `Internal\Abilities\AbilitiesLoader`. For example, `ActionableAbility` drops the caches of rolled back objects through the `clean_cache_callback` of `register_resource()`, and `AbilitiesLoader` passes a callback that cleans the product or order caches.

When the behavior belongs to a single ability, put it in that ability's subclass in `Internal\Abilities\Domain`, or apply a filter there, not in the shared classes.
