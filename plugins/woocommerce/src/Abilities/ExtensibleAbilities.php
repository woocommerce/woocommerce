<?php
/**
 * Extensible abilities class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Abilities;

use Automattic\WooCommerce\Internal\Abilities\ExtensibleAbilitiesRuntime;

defined( 'ABSPATH' ) || exit;

/**
 * The entry point for extensions in WooCommerce's abilities.
 *
 * An extension registers a field on a resource, such as `product`, inside the
 * `woocommerce_extensible_abilities_init` action. An ability that formats an
 * object of that resource returns the field values under
 * `extensions.<namespace>.<field>`, and lists the fields in its output schema.
 * An ActionableAbility checks and stages the same `extensions` input on the fields
 * that have an `input_schema`, runs the validators of the resource, saves
 * the object one time, and then runs the after-save writes of the fields.
 * An extension also registers a query filter, which the list ability of the
 * resource accepts under `filters.extensions.<namespace>.<filter>`.
 * And it registers an order email that the order-send-email ability can send.
 *
 * The API is experimental while the `extensible_abilities` feature exists.
 *
 * @since 11.3.0
 */
class ExtensibleAbilities {

	/**
	 * Register a field that the abilities of a resource return under `extensions.<namespace>.<field>`.
	 *
	 * Call it inside the `woocommerce_extensible_abilities_init` action. A call after that action is refused.
	 * The resource must be registered with `register_resource()`.
	 * A field declares `get_callback` and `output_schema` to be readable, and `input_schema` to be writable.
	 * A writable field can have three callbacks, which run in this order: `validate_callback` checks the
	 * value, `stage_callback` puts it on the object in memory, and `after_save_callback` writes it after
	 * the save. Each one is optional, and each one is refused without `input_schema`.
	 *
	 * A field kept on the object, such as a meta value of a `WC_Data` object or a property of another
	 * object, such as a `WP_Term`, has a `stage_callback`, and Core saves the value with the object. A field
	 * kept elsewhere, such as a row in a table of the extension or the meta of a term, has an
	 * `after_save_callback`, which gets the saved object and its ID.
	 *
	 * When a `stage_callback` runs on an object that is not `WC_Data`, Core writes the whole object, even
	 * if the value did not change, so hooks such as `edited_term` fire.
	 *
	 * @since 11.3.0
	 *
	 * @param array $args {
	 *     Field arguments.
	 *
	 *     @type string   $resource     Resource that an ability formats, for example `product`, `order` or `order_item`.
	 *     @type string   $namespace    Slug of the extension that owns the field, such as `subscriptions`.
	 *     @type string   $field        Field name inside the namespace, such as `trial_length`.
	 *     @type array    $output_schema Optional. JSON schema of the value that `get_callback` returns. Required
	 *                                  with `get_callback`. It needs one `type` other than null, because clients
	 *                                  expect one type for each field. Core publishes it as declared. Its
	 *                                  `title` is the label clients show. Leave a nested property out when it has
	 *                                  no value. Where a nested value must be null, such as an item of a list,
	 *                                  declare it with an `anyOf` that has a `{"type":"null"}` branch. A list of
	 *                                  types is refused in every nested schema under `properties`,
	 *                                  `patternProperties`, `additionalProperties`, `items`, `anyOf` and `oneOf`,
	 *                                  which are the keywords with a nested schema that WordPress supports (see
	 *                                  `rest_get_allowed_schema_keywords()`), and under `allOf`, which
	 *                                  WooCommerce also reads, because some clients refuse it.
	 *     @type array    $object_types Optional. The object types the field applies to, as the `object_type_callback` of
	 *                                  the resource returns them, such as `simple` and `subscription` for a product,
	 *                                  `line_item`, `shipping`, `fee` and `coupon` for an order item or `product_brand`
	 *                                  for a term. It takes one of two forms:
	 *                                  - `array( 'include' => array( 'simple', 'subscription' ) )`: only these types.
	 *                                  - `array( 'exclude' => array( 'variation' ) )`: every type except these,
	 *                                    also the types that other extensions register later.
	 *                                  A field with both `include` and `exclude` is refused. A listed type also
	 *                                  matches the objects that count as it, as the `parent_types_callback` of the
	 *                                  resource returns them: a product field that excludes `variation` also leaves
	 *                                  out every subscription variation. Add `'exact' => true` to match the type of
	 *                                  the object only. The abilities leave the field out of the objects it does not
	 *                                  apply to, and an ability that writes the resource refuses a write to them. The
	 *                                  write is checked against the type after Core's changes and before any field is
	 *                                  staged, so a type that a `stage_callback` sets does not count. A rule about the
	 *                                  final type goes in a validator. Omit it for every type: an `order_item` field
	 *                                  without it is then read on product, shipping, fee and coupon lines and on the
	 *                                  items of the types that extensions register, such as `gift_card`, so its
	 *                                  `get_callback` must accept each of them.
	 *     @type callable $get_callback Optional. Receives the object and the entry that the prime callback of the
	 *                                  same namespace returned for it, and returns the value. The entry is null
	 *                                  when no list was loaded for the object, or when the prime callback failed
	 *                                  or returned no array. The callback then loads the data of that one
	 *                                  object itself. A user-defined function, method or closure that needs no
	 *                                  entry can take only the object. A PHP built-in function with a fixed
	 *                                  number of parameters, such as `get_class`, fails on the extra argument,
	 *                                  so wrap it in a closure. A second parameter always receives the entry, so the callback must not
	 *                                  use it for another value with a default. A field without it
	 *                                  is not in the output. Required with `output_schema`. Return null when the
	 *                                  object has no value, and the field is left out with no error. Any other
	 *                                  value that `output_schema` does not allow fails the call with
	 *                                  `woocommerce_ability_field_output_invalid`. A callback that throws fails
	 *                                  the call with `woocommerce_ability_extension_failed`. It reads the object
	 *                                  it is given, not the database, because an ability can format an object
	 *                                  before it is saved. An empty array for an `object` is sent as `{}`. The
	 *                                  callback must not return a list for an `object` or a `date-time` without
	 *                                  a UTC offset: the schema check accepts them, and a strict client refuses
	 *                                  the whole result.
	 *     @type array    $input_schema Optional. JSON schema of the value that the client sends. It makes the
	 *                                  field writable. It needs
	 *                                  one `type` name, or an `anyOf` where each branch has one `type` name. A
	 *                                  list of types is refused, at the top level and in every nested schema under
	 *                                  the keywords listed for `output_schema`, because some clients refuse it: a
	 *                                  nullable value uses `[{"type":"string"},{"type":"null"}]` as its `anyOf`.
	 *                                  Core publishes it as declared. A value can be null only where it declares
	 *                                  null.
	 *     @type callable $validate_callback Optional. Receives the object and the value, before any field is
	 *                                  staged and before the validators of the resource, when an ability
	 *                                  creates or updates the object. It returns a WP_Error to refuse the
	 *                                  value, and then nothing is saved and the field's other callbacks do not
	 *                                  run. It holds every rule on the value of the field. It only reads: it
	 *                                  does not change the object, save, send email or make HTTP requests.
	 *     @type callable $stage_callback Optional. Receives the object and the value, and changes the object in
	 *                                  memory, after the `validate_callback` of every field. It also runs after
	 *                                  Core refuses another value of the primary object. It can return a
	 *                                  WP_Error to refuse the value, but a rule on the value belongs in
	 *                                  `validate_callback`. Without a `stage_callback` or an `after_save_callback`,
	 *                                  Core only checks the value against `input_schema`, and validators and save callbacks
	 *                                  read it with the `sent()` method of their context. Rules:
	 *                                  1. It only sets values in memory. It does not save, send email
	 *                                     or make HTTP requests.
	 *                                  2. A null value, where `input_schema` declares null, deletes the value
	 *                                     of the field.
	 *                                  3. It writes one object: the one it receives. Data that a
	 *                                     write must keep on another object, such as a price range
	 *                                     that a variable parent derives from its variations, is
	 *                                     written by a callback that register_after_save() adds.
	 *     @type callable $after_save_callback Optional. Receives the saved object and the value, after every
	 *                                  object of the call is saved, inside the transaction of the ability and
	 *                                  before the callbacks that register_after_save() adds. The object has its ID, also on a create. It writes the
	 *                                  value where Core does not save it with the object. It does not validate,
	 *                                  because the save hooks have already fired. A WP_Error or a thrown
	 *                                  exception rolls back every save of the call, so it is for a failed
	 *                                  write, such as a database error. It must not send email or make HTTP
	 *                                  requests, because a rollback does not reach outside the database. It
	 *                                  does not run for an object that the call deleted or trashed.
	 *
	 *                                  Every callback receives the value already cast to `input_schema`.
	 * }
	 */
	public static function register_field( array $args ): void {
		ExtensibleAbilitiesRuntime::register_field( $args );
	}

	/**
	 * Register a filter that the list ability of a resource accepts under `filters.extensions.<namespace>.<filter>`.
	 *
	 * Call it inside the `woocommerce_extensible_abilities_init` action. A call after that action is refused.
	 * The resource must be registered with `register_resource()`.
	 *
	 * @since 11.3.0
	 *
	 * @param array $args {
	 *     Filter arguments.
	 *
	 *     @type string   $resource  Resource whose list ability applies the filters. The list ability calls
	 *                               `get_query_args()` and `add_query_filters_schema()`. The resource can name
	 *                               the clauses its list ability runs.
	 *     @type string   $namespace Slug of the extension that owns the filter, such as `subscriptions`.
	 *     @type string   $filter    Filter name inside the namespace, such as `subscribable`.
	 *     @type array    $schema    JSON schema of the value. Its `description` tells agents how to use the filter.
	 *     @type callable $callback  Receives the value, sanitized with the schema, and returns query clauses,
	 *                               such as a `meta_query`, `include_ids` or `exclude_ids`. The list ability adds
	 *                               each one to the query with AND. Return a WP_Error to refuse the value. A clause
	 *                               that the resource does not accept, or a value that is not an array of
	 *                               clause arrays, fails the call and is logged.
	 *                               `include_ids` and `exclude_ids` are lists of object IDs. Use them for
	 *                               data that is not meta, such as order items or a table of the extension:
	 *                               query that data and return the IDs that match. Core keeps the IDs that
	 *                               every `include_ids` filter returns, then drops the IDs that any
	 *                               `exclude_ids` filter returns. An empty `include_ids` matches nothing.
	 * }
	 */
	public static function register_query_filter( array $args ): void {
		ExtensibleAbilitiesRuntime::register_query_filter( $args );
	}

	/**
	 * Register a validator that can refuse a change to an object of a resource.
	 *
	 * Call it inside the `woocommerce_extensible_abilities_init` action. Validators
	 * run only when the `extensible_abilities` feature is on.
	 *
	 * Use a field `validate_callback` to refuse a bad value of one field. It runs
	 * only when the input sends that field. Use a validator to refuse a change as
	 * a whole. It runs on every change of the resource, also when the input sends
	 * no extension fields. For example, a validator refuses a product change that
	 * would break a subscription plan.
	 *
	 * Core's product abilities and order-delete run validators. The other order
	 * abilities of Core run none for now.
	 *
	 * @since 11.3.0
	 *
	 * @param array $args {
	 *     Validator arguments.
	 *
	 *     @type string   $resource  Resource that an ActionableAbility changes, such as `product`.
	 *     @type string   $namespace Slug of the extension that owns the validator, such as `subscriptions`.
	 *     @type callable $callback  Receives a ValidationContext, after Core's changes and the field callbacks,
	 *                               before the one save. The context gives the changed object, the call it
	 *                               belongs to and the fields the call sent. A validator checks the final state of
	 *                               the object, also when the call sent none of its fields. It returns a WP_Error
	 *                               to refuse the change, and then nothing is saved. The other validators still
	 *                               run, and the client gets every refusal in one error. The client sees the code prefixed with the namespace, as
	 *                               `<namespace>:<code>`. A code that another validator in the same namespace
	 *                               already used gets a numeric suffix, as `<namespace>:<code>:2`. The error
	 *                               gets the namespace in its data, and the 400 status when it has no status.
	 *                               Its message can name the ability or screen to use instead. Validators also
	 *                               run after a field callback or Core refuses a value, so the client gets every
	 *                               refusal together, with all messages in the first one. After a Core refusal
	 *                               they run on the primary object only, which keeps the values Core refused at
	 *                               their old values. Rules:
	 *                               1. It only reads. It does not change the object, save, send email or
	 *                                  make HTTP requests.
	 *                               2. It sees the object before the save. A listener that changes the object
	 *                                  during the save, such as one on `woocommerce_before_product_object_save`,
	 *                                  is outside its check. A register_after_save() callback sees the stored
	 *                                  object and can still refuse the change.
	 * }
	 */
	public static function register_validator( array $args ): void {
		ExtensibleAbilitiesRuntime::register_validator( $args );
	}

	/**
	 * Register a callback that adds more data after an ability call saves its
	 * objects, still inside the save. It runs once per call, after every object
	 * of the call is saved and has an ID, and writes what the saved objects imply
	 * elsewhere, such as the price range a variable parent derives from its
	 * variations. A value of one field kept outside the object goes in the
	 * `after_save_callback` of the field instead. "Save" means the save of
	 * the whole call, not of one object. Its writes are part of the save, and the
	 * callback can refuse the change. The writes roll back with the change only
	 * when WC_USE_TRANSACTIONS is not false and the tables they touch support
	 * transactions. For email, HTTP requests and charges, use register_after_complete().
	 *
	 * Call it inside the `woocommerce_extensible_abilities_init` action.
	 * After-save callbacks run only when the `extensible_abilities` feature is on.
	 *
	 * An after-save callback registered for a resource runs only when an object
	 * of that resource was saved, deleted or trashed in the call. It runs once per
	 * call, not once per object. It can run with no saved objects when a call only
	 * deletes, and then it reads the deleted objects from the context.
	 *
	 * @since 11.5.0
	 *
	 * @param array $args {
	 *     After-save callback arguments.
	 *
	 *     @type string   $resource  Resource that an ActionableAbility saves, such as `product`.
	 *     @type string   $namespace Slug of the extension that owns the callback, such as `subscriptions`.
	 *     @type callable $callback  Receives an AfterSaveContext: the saved objects of the callback's own
	 *                               resource, the call they belong to and the fields the call sent. A callback
	 *                               writes the data kept outside the object from AfterSaveContext::sent(), for
	 *                               every saved object and not only the first. It returns a WP_Error to refuse,
	 *                               and then every save of the call is undone. A thrown exception refuses it too. The error gets the namespace in its data, and the 400
	 *                               status when it has no status, as a validator's error does. It must not
	 *                               send email or make HTTP requests, because an undo does not reach outside
	 *                               the database. An undo does not drop the caches that the callback fills.
	 * }
	 */
	public static function register_after_save( array $args ): void {
		ExtensibleAbilitiesRuntime::register_after_save( $args );
	}

	/**
	 * Register a callback that dispatches a side effect after the save of an
	 * ability call, such as an email, an HTTP request or a charge. It runs once
	 * per call, after the save succeeds, and before the ability prepares its
	 * response. "Save" means the save of the whole call, not of one object.
	 *
	 * Call it inside the `woocommerce_extensible_abilities_init` action.
	 * After-complete callbacks run only when the `extensible_abilities` feature is on,
	 * on the same calls as after-save callbacks.
	 *
	 * @since 11.5.0
	 *
	 * @param array $args {
	 *     After-complete callback arguments.
	 *
	 *     @type string   $resource  Resource that an ActionableAbility saves, such as `product`.
	 *     @type string   $namespace Slug of the extension that owns the callback, such as `subscriptions`.
	 *     @type callable $callback  Receives an AfterCompleteContext, with the same data as the AfterSaveContext of
	 *                               an after-save callback. Core ignores the return value, so it cannot refuse the
	 *                               change. It may save, send email and make HTTP requests. A write commits on its own, as on a normal save.
	 *                               When it throws, Core logs the exception and runs the next callback. The
	 *                               change stays saved, and the ability returns a `woocommerce_after_complete_failed`
	 *                               error that names each failed namespace, with `saved` set to true and the ID
	 *                               of the object.
	 * }
	 */
	public static function register_after_complete( array $args ): void {
		ExtensibleAbilitiesRuntime::register_after_complete( $args );
	}

	/**
	 * Register a prime callback on a resource. Before an ability formats a list
	 * of objects of the resource, Core calls every prime callback of the
	 * resource once, with the full list. An extension loads the data of its
	 * fields for the whole list in one query and returns it. Core passes the
	 * entry of each object to the get_callbacks of the same namespace. Data in
	 * the meta of a product or an order needs no prime callback: WooCommerce
	 * loads that meta with the object, and clears it when the object is saved.
	 *
	 * Call it inside the `woocommerce_extensible_abilities_init` action. A namespace
	 * has one prime callback per resource, and a second one is refused. Prime
	 * callbacks run only when the `extensible_abilities` feature is on, in the
	 * order they were registered.
	 *
	 * @since 11.4.0
	 *
	 * @param array $args {
	 *     Prime arguments.
	 *
	 *     @type string   $resource  Resource that an ability formats, such as `product`.
	 *     @type string   $namespace Slug of the extension that owns the callback, such as `google`.
	 *     @type callable $callback  Receives `object[] $objects`, every object the ability formats, and
	 *                               returns an array keyed by object ID, with only the objects that have
	 *                               data. Each object of the list gets its entry, and an object the array
	 *                               leaves out gets an empty array. Data that the whole list shares goes
	 *                               in the entry of each object. Core reads the ID with the
	 *                               `object_id_callback` of the resource. When the callback
	 *                               throws, Core logs the error, and the get_callbacks get null. They
	 *                               also get null when it returns no array, which Core reports with
	 *                               wc_doing_it_wrong(). Core keeps an entry until the get_callbacks of
	 *                               its object have read it, until the next list of the resource, or
	 *                               until an ActionableAbility starts a write, so such a write never
	 *                               gets an old entry. Core calls prime callbacks only on reads, not on
	 *                               writes.
	 * }
	 */
	public static function register_prime( array $args ): void {
		ExtensibleAbilitiesRuntime::register_prime( $args );
	}
}
