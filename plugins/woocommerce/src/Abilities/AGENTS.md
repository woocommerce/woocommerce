# WooCommerce abilities API

This directory contains the public interfaces and classes that WooCommerce and extensions use to define and extend abilities. Core ability implementations live in [Internal/Abilities/Domain](../Internal/Abilities/Domain/). See the [internal abilities guide](../Internal/Abilities/AGENTS.md) when working on them.

## Keep shared code independent of resource types

Shared classes such as `ExtensibleAbilities` and `ActionableAbility` must work with resources registered by extensions. Keep resource-name checks and resource-specific methods out of these classes.

Keep behavior used by one ability in its implementation. When a shared operation needs different behavior for each resource, consider an optional callback on an existing registration method. For example, `register_resource()` accepts `parent_types_callback`.
