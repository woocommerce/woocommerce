# WooCommerce abilities

The Core abilities live in `Domain/`. `AbilitiesLoader` registers them with `Ability` or a subclass of `ActionableAbility`. Two PHPStan rules keep it that way.

## Trust the input schema

`WP_Ability::execute()` validates the input against the input schema before it calls the permission or execute callback. `Ability` also converts the input to the schema types. So a callback gets `true`, not `"true"`, and `5`, not `"5"`.

Do not repeat in a callback what the schema already checks:

- No casts or type checks on input fields: `(int)`, `(string)`, `(bool)`, `is_array()`, `is_string()`.
- No string-boolean helpers on boolean fields: `wc_string_to_bool()`, `wp_validate_boolean()`. Read a boolean with `$input['field'] ?? false`.
- No checks for required fields, `minimum`, `maximum`, `enum` or `pattern`.
- No sanitizers on `enum` fields, or on the `email`, `date-time` and `uri` formats. The conversion already sanitizes those formats.

Put a new rule in the schema when the schema can express it. Check in the callback only what the schema cannot express, such as "send `id` or `filters`, not both".

Keep:

- Sanitizers on free text, such as `wp_kses_post()` on a note or `wc_clean()` on a SKU.
- Calls that normalize a valid value, such as `sanitize_title()` on a slug or `wc_format_decimal()` on a price.
- A cast that a WooCommerce function needs, such as `(int)` for `add_order_note()`.

## Omit unavailable output fields

Core ability output types are never nullable. Omit an unavailable field instead of returning `null`. Declare date fields as `string` with the `date-time` format.

## Mark abilities that do not write as read-only

Set `'readonly' => true` in the `annotations` meta of every ability that does not write. `Ability::validate_output()` adds a hint to an invalid output error that the ability may already have saved changes. It leaves out the hint only when `readonly` is `true`.

Do not use `destructive` for this. An ability with `destructive: false`, such as a create or an email send, still changes the store.

## Suggested next steps in ability errors

Describe the failure and, when known, what was saved. Include suggested next steps only when an accompanying evaluation describes, or will describe, how the caller should respond to this error.

Write the guidance for the caller, which is usually an agent acting on the merchant’s behalf. Append the suggested next steps as a separate translatable sentence or paragraph in the error message. Keep the guidance short and specific to the failure. Name an equivalent supported operation when one exists. If a partial write would change the result, ask for agreement before making it.

Use a translator comment when the intended reader or the reason for the suggestion would otherwise be unclear. Clients identify the failure by its error code.

## Link abilities that complete a setup task

When a new ability does the work of a WooCommerce Home setup task, add it to the map in `Domain/Traits/SetupTaskAbilityTrait.php`. `woocommerce/setup-tasks-query` returns it as the task's `completed_by`. Extensions name the ability for their own tasks with the `woocommerce_ability_setup_task_completed_by` filter.

## Use `ExtensibleAbilitiesTestTrait` in tests

A test that needs the `extensible_abilities` feature on uses `Automattic\WooCommerce\Tests\Internal\Abilities\ExtensibleAbilitiesTestTrait`. Do not turn the feature on with `update_option()` alone, fire the init actions by hand, or reach into the registries of `ExtensibleAbilities` with reflection.

- Call `enable_extensible_abilities()` to turn the feature on with Core's resources registered. Pass a callback to register the fields, validators, after-save or after-complete callbacks, or filters of the test.
- Call `isolate_extensible_abilities()` when the feature is off. It empties the registries and registers Core's resources, because a write ability refuses a call when its resource is not registered, also with the feature off.
- Do not restore anything by hand. The trait restores the registries after each test.

Turning only the option on is not enough. When an earlier test built the abilities registry while the feature was off, `woocommerce_extensible_abilities_init` did not fire, so the fields, validators, save callbacks and filters of the test are not registered.
