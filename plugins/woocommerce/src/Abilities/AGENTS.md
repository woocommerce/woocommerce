# WooCommerce abilities API

This directory holds the API that extensions call: `ExtensibleAbilities`, the context classes its callbacks receive, and `AbilityDefinition`. `ExtensibleAbilitiesResource`, in [Enums](../Enums/), names the resources and belongs to the same API. The runtime behind it, `ExtensibleAbilitiesRuntime` and `ActionableAbility`, is internal and lives in [Internal/Abilities](../Internal/Abilities/), with the Core abilities in [Internal/Abilities/Domain](../Internal/Abilities/Domain/). See the [internal abilities guide](../Internal/Abilities/AGENTS.md) when working on them.

## Write docblocks for the extension developer

The docblocks here are the reference for extension developers and their agents.

- Start with what the method is for, in one or two sentences.
- Then state what a caller depends on: when a callback runs, what it may do, and what refuses a write.
- Leave out how the method works inside, and never name a list of resources or abilities. Such a list goes out of date when Core adds one. Point to `ExtensibleAbilitiesResource` for the resources.
- Start each callable's description with its signature, such as `` `function( ValidationContext $context ): ?WP_Error` ``, and say what it receives and returns.
- Give each `register_*` method an `Example:` block, in the format of the WordPress abilities API.
- Check every example against the code: each context method it calls exists, and its arguments and return values are what the runtime passes and expects.
- Label each field key "For a readable field." or "For a writable field.". Write "Optional." only for a key that neither shape needs.
- Describe refusals with a returned WP_Error. Do not document a thrown exception as a way to refuse. A callback that cannot refuse, such as an after-complete callback, says that throwing is how it reports a failure.
- Put what differs by resource, such as its ID, its type and its query clauses, on the `ExtensibleAbilitiesResource` constant.

## Keep shared code independent of resource types

`ExtensibleAbilitiesRuntime` and `ActionableAbility` must work with every resource. Keep resource-name checks and resource-specific methods out of these classes.

Keep behavior used by one ability in its implementation. When a shared operation needs different behavior for each resource, consider an optional callback on the resource. For example, `ExtensibleAbilitiesRuntime::register_resource()` accepts `clean_cache_callback`.
