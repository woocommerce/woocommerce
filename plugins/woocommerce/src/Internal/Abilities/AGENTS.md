# WooCommerce abilities

The Core abilities live in `Domain/`. `AbilitiesLoader` registers them with `Ability` or a subclass of `ActionableAbility`. Two PHPStan rules keep it that way.

## Start from the REST route and the admin screen

An ability does what a merchant can already do in wp-admin or through the `wc/v3` REST API. Before you write one, read the REST controller and the admin screen for the same task. Match their validation and side effects. For example, `ProductTermDelete` gives products left without a category the default one, as the REST route does.

When the ability has to behave differently, decide that on purpose and say why in the pull request. Do not copy a bug: when REST or wp-admin is wrong, say so in the pull request. The Store API (`wc/store/v1`) is the reference only for actions a shopper takes, such as cart and checkout. It checks what a shopper may do, not what a merchant may do.

## Check permissions as the REST API does

Use the same check as the matching REST route, usually one of the `wc_rest_check_*_permissions()` helpers. Do not invent a capability, and do not use `current_user_can( 'manage_woocommerce' )` instead of a narrower REST check.

- When the ability reads, edits or deletes one object, pass its ID to the helper, as REST does. The check then covers that object, not only its type.
- Make sure the `woocommerce_rest_check_permissions` filter runs, so extensions that change REST access change ability access too. The helpers run it for you. When you cannot use a helper, apply the filter yourself with the same arguments, as `CouponDelete::can_delete_coupon()` does.
- In query results, skip items the caller cannot read, as `ProductReviewsQuery` does.

## Keep extensions working

Extensions react to the writes that wp-admin and REST make. An ability must make the same writes, so those extensions still run.

- Write through the `WC_Data` objects and WooCommerce functions that REST uses, so the `woocommerce_new_*`, `woocommerce_update_*` and status change actions fire. Do not write post meta, options or tables directly when an object or function owns the data.
- Fire the hooks and apply the filters REST does, under the same conditions and with the same arguments. For example, fire a status change hook only when the status changes, and apply `woocommerce_*_object_trashable` before a delete.
- Build a write ability on `ActionableAbility`, add its resource as a subclass of `Resources/AbstractResource` if it has none yet, and let `save()` write the object. `ActionableAbility` then runs the fields, validators and after-save callbacks that extensions register.
- Add a new filter only when extensions need a choice that no existing hook offers. Prefix it with `woocommerce_ability_`.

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

## Keep the contract the same across abilities

Agents learn one rule and apply it to every ability. Some existing abilities do not follow these rules yet. Follow them in new code, but change an existing ability's error codes, input or annotations only when the task asks for it, because clients may depend on them.

- Name error codes `woocommerce_ability_<resource>_<reason>`, also for not-found errors.
- Return a 4xx status when the caller can fix the input or work around the failure. Return 500 only when the store failed. When a WordPress function refuses the input, return its message under an ability error code.
- Accept in a write every value the matching query returns, in the same format, so an agent can send back what it read.
- Give every list a `maxItems` and every free-text string a `maxLength`, and state the limit in the field description. Use the limit that similar fields in other abilities use.
- Give a query that returns a list `include` and a `total`, and paging when the list can grow large. An empty `include` means no filter.

## Set the annotations by what a call changes

Clients read the annotations to decide whether to ask the merchant first and whether to retry.

- Set `'readonly' => true` on every ability that does not write. `Ability::validate_output()` adds a hint to an invalid output error that the ability may already have saved changes. It leaves out the hint only when `readonly` is `true`.
- Set `destructive: true` when a call can overwrite or delete existing data, and `false` when it only adds. A create can be destructive: an order created as processing reduces the stock of existing products.
- Set `idempotent: true` when repeating a call with the same input changes nothing more, even when the repeat returns an error such as "already trashed". The REST run endpoint of the Abilities API then expects DELETE instead of POST for a destructive ability, so leave an existing destructive update non-idempotent: `CustomerUpdate` does.

Do not use `destructive: false` to mean read-only. An email send only adds, so it is not destructive, but it still changes the store.

## Suggested next steps in ability errors

Describe the failure and, when known, what was saved. Include suggested next steps only when an accompanying evaluation describes, or will describe, how the caller should respond to this error.

Write the guidance for the caller, which is usually an agent acting on the merchant’s behalf. Append the suggested next steps as a separate translatable sentence or paragraph in the error message. Keep the guidance short and specific to the failure. Name an equivalent supported operation when one exists. If a partial write would change the result, ask for agreement before making it.

Use a translator comment when the intended reader or the reason for the suggestion would otherwise be unclear. Clients identify the failure by its error code.

## Use `ExtensibleAbilitiesTestTrait` in tests

A test that needs the `extensible_abilities` feature on uses `Automattic\WooCommerce\Tests\Internal\Abilities\ExtensibleAbilitiesTestTrait`. Do not turn the feature on with `update_option()` alone, fire the init actions by hand, or reach into the registries of `ExtensibleAbilities` with reflection.

- Call `enable_extensible_abilities()` to turn the feature on with Core's resources registered. Pass a callback to register the fields, validators, after-save or after-complete callbacks, or filters of the test.
- Call `isolate_extensible_abilities()` when the feature is off. It empties the registries and registers Core's resources, because a write ability refuses a call when its resource is not registered, also with the feature off.
- Do not restore anything by hand. The trait restores the registries after each test.

Turning only the option on is not enough. When an earlier test built the abilities registry while the feature was off, `woocommerce_extensible_abilities_init` did not fire, so the fields, validators, save callbacks and filters of the test are not registered.

## Call the ability through MCP before you finish

After the unit tests pass, call each new or changed ability in wp-env with MCP Inspector, as a client would, and once as a user the ability should refuse. [Testing abilities over MCP](../../../../../docs/contribution/testing/mcp-abilities-testing.md) has the setup and commands.
