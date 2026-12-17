# WooCommerce abilities API

This directory holds the API that extensions call: `ExtensibleAbilities`, the context classes its callbacks receive, and `AbilityDefinition`. The runtime behind it, `ExtensibleAbilitiesRuntime` and `ActionableAbility`, is internal and lives in [Internal/Abilities](../Internal/Abilities/), with the Core abilities in [Internal/Abilities/Domain](../Internal/Abilities/Domain/). See the [internal abilities guide](../Internal/Abilities/AGENTS.md) when working on them.

## Keep shared code independent of resource types

`ExtensibleAbilitiesRuntime` and `ActionableAbility` must work with every resource. Keep resource-name checks and resource-specific methods out of these classes.

Keep behavior used by one ability in its implementation. When a shared operation needs different behavior for each resource, consider an optional callback on the resource. For example, `ExtensibleAbilitiesRuntime::register_resource()` accepts `clean_cache_callback`.
