<?php
/**
 * Extensible abilities class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Abilities;

use Automattic\WooCommerce\Utilities\FeaturesUtil;
use Automattic\WooCommerce\Utilities\OrderUtil;

defined( 'ABSPATH' ) || exit;

/**
 * The entry point for extensions in WooCommerce's abilities.
 *
 * An extension registers a resource inside the `woocommerce_extensible_abilities_resources_init`
 * action. It registers a field on a resource, such as `product`, inside the
 * `woocommerce_extensible_abilities_init` action, which fires after. An ability that formats an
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

	public const FEATURE_ID = 'extensible_abilities';

	/**
	 * Fields keyed by resource, then namespace, then field name.
	 *
	 * @var array<string, array<string, array<string, array<string, mixed>>>>
	 */
	private static array $fields = array();

	/**
	 * Registered resources, keyed by resource name. The value holds the arguments from `register_resource()`.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private static array $resources = array();

	/**
	 * Validators keyed by resource.
	 *
	 * @var array<string, array<int, array<string, mixed>>>
	 */
	private static array $validators = array();

	/**
	 * After-save callbacks keyed by resource.
	 *
	 * @var array<string, array<int, array<string, mixed>>>
	 */
	private static array $after_save = array();

	/**
	 * After-complete callbacks keyed by resource.
	 *
	 * @var array<string, array<int, array<string, mixed>>>
	 */
	private static array $after_complete = array();

	/**
	 * Prime callbacks keyed by resource.
	 *
	 * @var array<string, array<int, array<string, mixed>>>
	 */
	private static array $primes = array();

	/**
	 * Order emails that the order-send-email ability can send, keyed by email name.
	 *
	 * @var array<string, array{email_class: string, description: string, statuses: array<int, string>, trigger_callback: callable|null}>
	 */
	private static array $order_emails = array();

	/**
	 * Entries that the prime callbacks returned for the last list of each resource,
	 * keyed by resource, then object instance, then namespace.
	 *
	 * @var array<string, \SplObjectStorage<object, array<string, mixed>>>
	 */
	private static array $primed = array();

	/**
	 * Whether the store enabled the experimental feature.
	 *
	 * @since 11.3.0
	 *
	 * @return bool
	 */
	public static function is_enabled(): bool {
		return FeaturesUtil::feature_is_enabled( self::FEATURE_ID );
	}

	/**
	 * Query filters keyed by resource, then namespace, then filter name.
	 *
	 * @var array<string, array<string, array<string, array<string, mixed>>>>
	 */
	private static array $filters = array();

	/**
	 * Type names that the REST schema check knows. It accepts any value for another name.
	 */
	private const JSON_TYPES = array( 'array', 'boolean', 'integer', 'null', 'number', 'object', 'string' );

	/**
	 * Register a resource that abilities format, so extensions can register fields on it.
	 *
	 * Call it inside the `woocommerce_extensible_abilities_resources_init` action. A call after that action is refused.
	 * Core registers `product`, `order`, `order_item`, `order_refund`, `product_term`, `product_review`, `customer`
	 * and `coupon` there. An extension registers a resource that its own abilities format, and then calls
	 * `add_fields_to_object()` and `add_fields_schema()` from those abilities, exactly as Core's abilities do.
	 * Registering the same resource again does nothing.
	 *
	 * @since 11.3.0
	 *
	 * @param string $resource_name Slug of the resource, such as `ticket`.
	 * @param array  $args          {
	 *     Arguments of the resource. The ID and type callbacks are required.
	 *
	 *     @type callable $object_id_callback   Receives an object of the resource and returns its ID as an integer,
	 *                                          or zero when the object is not saved yet. Core's `product` returns
	 *                                          `get_id()` and its `product_term` returns the term ID.
	 *     @type callable $object_type_callback Receives an object of the resource and returns its type as a string,
	 *                                          which the `object_types` of a field are compared with. Core's `product`
	 *                                          returns `get_type()`, its `product_term` the taxonomy, its `coupon` the
	 *                                          discount type, its `customer` the user role and its `product_review`
	 *                                          the comment type.
	 *     @type callable $parent_types_callback Optional. Receives an object type and returns the types it is based
	 *                                          on, so a field that lists a type also matches the types based on it.
	 *                                          Core's `product` returns the types whose class the type's class
	 *                                          extends, such as `variation` for `subscription_variation`. Without it,
	 *                                          types match only exactly.
	 *     @type string[] $query_clauses        Optional. Clauses that the list ability of the resource runs, such as
	 *                                          `meta_query`, `tax_query`, `include_ids` and `exclude_ids`. A query
	 *                                          filter can return only these. Without it, a filter can return any clause.
	 *     @type callable $clean_cache_callback Optional. Receives an object of the resource and its ID, and drops the
	 *                                          caches of the object. Core calls it when it rolls back a call that saved
	 *                                          or deleted the object, so a later read in the same request does not see
	 *                                          the rolled back rows.
	 * }
	 */
	public static function register_resource( string $resource_name, array $args = array() ): void {
		if ( did_action( 'woocommerce_extensible_abilities_resources_init' ) && ! doing_action( 'woocommerce_extensible_abilities_resources_init' ) ) {
			wc_doing_it_wrong( __METHOD__, 'Register a resource inside the woocommerce_extensible_abilities_resources_init action, before the fields are registered.', '11.3.0' );
			return;
		}
		if ( '' === $resource_name || sanitize_key( $resource_name ) !== $resource_name || ctype_digit( $resource_name ) ) {
			wc_doing_it_wrong( __METHOD__, 'The resource name must be a slug of lowercase letters, numbers, dashes and underscores, not only numbers.', '11.3.0' );
			return;
		}
		foreach ( array( 'object_id_callback', 'object_type_callback' ) as $callback ) {
			if ( ! isset( $args[ $callback ] ) || ! is_callable( $args[ $callback ] ) ) {
				wc_doing_it_wrong( __METHOD__, sprintf( 'The "%1$s" resource needs a callable "%2$s" argument.', $resource_name, $callback ), '11.5.0' );
				return;
			}
		}

		if ( isset( $args['query_clauses'] ) ) {
			if ( ! is_array( $args['query_clauses'] ) || empty( $args['query_clauses'] ) || array_filter( $args['query_clauses'], static fn( $clause ) => ! is_string( $clause ) ) ) {
				wc_doing_it_wrong( __METHOD__, 'The "query_clauses" argument must be a list of clause names.', '11.5.0' );
				return;
			}
			$args['query_clauses'] = array_values( $args['query_clauses'] );
		}

		foreach ( array( 'clean_cache_callback', 'parent_types_callback' ) as $callback ) {
			if ( isset( $args[ $callback ] ) && ! is_callable( $args[ $callback ] ) ) {
				wc_doing_it_wrong( __METHOD__, sprintf( 'The "%1$s" argument of the "%2$s" resource must be callable.', $callback, $resource_name ), '11.5.0' );
				return;
			}
		}

		self::$resources[ $resource_name ] = self::$resources[ $resource_name ] ?? $args;
	}

	/**
	 * Register a field that the abilities of a resource return under `extensions.<namespace>.<field>`.
	 *
	 * Call it inside the `woocommerce_extensible_abilities_init` action. A call after that action is refused.
	 * The resource must be registered with `register_resource()` in the earlier `woocommerce_extensible_abilities_resources_init` action.
	 * A field declares `get_callback` and `output_schema` to be readable, and `input_schema` to be writable.
	 * A writable field can have three callbacks, which run in this order: `validate_callback` checks the
	 * value, `stage_callback` puts it on the object in memory, and `after_save_callback` writes it after
	 * the save. Each one is optional, and each one is refused without `input_schema`.
	 *
	 * A field kept on the object, such as a meta value of a `WC_Data` object, has a `stage_callback`, and
	 * Core saves the value with the object. A field kept elsewhere, such as a row in a table of the
	 * extension or the meta of a term, has an `after_save_callback`, which gets the saved object and its ID.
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
	 *                                  matches the types based on it, as the `parent_types_callback` of the resource
	 *                                  returns them: a product field that excludes `variation` also leaves out
	 *                                  `subscription_variation`. Add `'exact' => true` to match the listed types only. The abilities leave the
	 *                                  field out of the objects it does not apply to, and an ability that writes the
	 *                                  resource refuses a write to them. The write is checked against the type after
	 *                                  Core's changes and before any field is staged, so a type that a `stage_callback`
	 *                                  sets does not count. A rule about the final type goes in a validator. Omit it
	 *                                  for every type: an `order_item` field without it is then read on product,
	 *                                  shipping, fee and coupon lines, so its `get_callback` must accept each of them.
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
		if ( did_action( 'woocommerce_extensible_abilities_init' ) && ! doing_action( 'woocommerce_extensible_abilities_init' ) ) {
			wc_doing_it_wrong( __METHOD__, 'Register a field inside the woocommerce_extensible_abilities_init action, before the abilities build their schemas.', '11.3.0' );
			return;
		}
		foreach ( array( 'resource', 'namespace', 'field' ) as $key ) {
			if ( ! is_string( $args[ $key ] ?? null ) || '' === $args[ $key ] || sanitize_key( $args[ $key ] ) !== $args[ $key ] || ctype_digit( $args[ $key ] ) ) {
				wc_doing_it_wrong(
					__METHOD__,
					sprintf(
						'The "%s" argument must be a slug of lowercase letters, numbers, dashes and underscores, not only numbers.',
						$key
					),
					'11.3.0'
				);
				return;
			}
		}
		if ( ! isset( self::$resources[ $args['resource'] ] ) && ! did_action( 'woocommerce_extensible_abilities_resources_init' ) ) {
			wc_doing_it_wrong( __METHOD__, 'Register a field inside the woocommerce_extensible_abilities_init action. The resources are not registered yet.', '11.3.0' );
			return;
		}
		if ( ! isset( self::$resources[ $args['resource'] ] ) ) {
			wc_doing_it_wrong(
				__METHOD__,
				sprintf(
					'The "%s" resource is not registered. Call ExtensibleAbilities::register_resource() first.',
					$args['resource']
				),
				'11.3.0'
			);
			return;
		}
		$readable  = isset( $args['get_callback'] ) || isset( $args['output_schema'] );
		$callbacks = array_intersect_key( $args, array_flip( array( 'validate_callback', 'stage_callback', 'after_save_callback' ) ) );
		$writable  = ! empty( $callbacks ) || isset( $args['input_schema'] );
		if ( ! $readable && ! $writable ) {
			wc_doing_it_wrong( __METHOD__, 'A field needs "get_callback" and "output_schema", "input_schema", or both.', '11.4.0' );
			return;
		}
		if ( $readable ) {
			if ( ! is_callable( $args['get_callback'] ?? null ) ) {
				wc_doing_it_wrong( __METHOD__, 'The "get_callback" argument must be callable, and a field with an "output_schema" needs it.', '11.3.0' );
				return;
			}
			if ( ! is_array( $args['output_schema'] ?? null ) || ! isset( $args['output_schema']['type'] ) ) {
				wc_doing_it_wrong( __METHOD__, 'The "output_schema" argument must be an array with a "type".', '11.4.0' );
				return;
			}
			if ( ! is_string( $args['output_schema']['type'] ) || 'null' === $args['output_schema']['type'] ) {
				wc_doing_it_wrong( __METHOD__, 'The "type" of the "output_schema" argument must be one type name other than "null". Return null to leave the field out.', '11.4.0' );
				return;
			}
		}
		if ( $writable ) {
			foreach ( $callbacks as $key => $callback ) {
				if ( ! is_callable( $callback ) ) {
					wc_doing_it_wrong( __METHOD__, sprintf( 'The "%s" argument must be callable.', $key ), '11.5.0' );
					return;
				}
			}
			if ( ! is_array( $args['input_schema'] ?? null ) || ! self::input_schema_has_type( $args['input_schema'] ) ) {
				wc_doing_it_wrong( __METHOD__, 'A field with a "validate_callback", "stage_callback" or "after_save_callback" needs an "input_schema". The "input_schema" argument must be an array with one "type" name, or with an "anyOf" where each branch has one "type" name. For a nullable field, use an "anyOf" with a {"type":"null"} branch instead of a list of types.', '11.4.0' );
				return;
			}
		}
		foreach ( array( 'output_schema', 'input_schema' ) as $key ) {
			$path = isset( $args[ $key ] ) ? self::find_nested_type_list( $args[ $key ] ) : null;
			if ( null !== $path ) {
				wc_doing_it_wrong( __METHOD__, sprintf( 'The "%1$s" argument has a list of types at "%2$s". Use an "anyOf" with a {"type":"null"} branch instead. In an output, prefer to leave the property out when it has no value.', $key, $path ), '11.4.0' );
				return;
			}
		}
		if ( isset( $args['object_types'] ) ) {
			$exact        = is_array( $args['object_types'] ) ? ( $args['object_types']['exact'] ?? false ) : false;
			$object_types = is_array( $args['object_types'] ) ? array_diff_key( $args['object_types'], array( 'exact' => true ) ) : $args['object_types'];
			if ( ! is_bool( $exact ) ) {
				wc_doing_it_wrong( __METHOD__, 'The "exact" key of the "object_types" argument must be true or false.', '11.5.0' );
				return;
			}
			if ( is_array( $object_types ) && isset( $object_types['include'], $object_types['exclude'] ) ) {
				wc_doing_it_wrong( __METHOD__, 'The "object_types" argument has both "include" and "exclude". Use "include" to list the only types the field applies to, or "exclude" to list the types it does not apply to.', '11.5.0' );
				return;
			}
			$mode  = is_array( $object_types ) && 1 === count( $object_types ) ? key( $object_types ) : null;
			$types = in_array( $mode, array( 'include', 'exclude' ), true ) ? $object_types[ $mode ] : null;
			if ( ! is_array( $types ) || empty( $types ) || ! wp_is_numeric_array( $types ) || array_filter( $types, static fn( $type ) => ! is_string( $type ) ) ) {
				wc_doing_it_wrong( __METHOD__, 'The "object_types" argument must be an array with an "include" or an "exclude" list of object types, such as array( "include" => array( "simple" ) ).', '11.5.0' );
				return;
			}
			$args['object_types'] = array(
				$mode   => array_values( $types ),
				'exact' => $exact,
			);
		}
		if ( isset( self::$fields[ $args['resource'] ][ $args['namespace'] ][ $args['field'] ] ) ) {
			wc_doing_it_wrong(
				__METHOD__,
				sprintf(
					'The field "%1$s.%2$s" of "%3$s" is already registered.',
					$args['namespace'],
					$args['field'],
					$args['resource']
				),
				'11.3.0'
			);
			return;
		}

		self::$fields[ $args['resource'] ][ $args['namespace'] ][ $args['field'] ] = $args;
	}

	/**
	 * Whether a field input schema has one top-level JSON type name, or a non-empty
	 * `anyOf` list where each branch has one JSON type name. The REST schema check
	 * needs a known type for every branch that a value can match.
	 *
	 * @param array<string, mixed> $schema Field input schema.
	 * @return bool
	 */
	private static function input_schema_has_type( array $schema ): bool {
		if ( isset( $schema['type'] ) ) {
			return in_array( $schema['type'], self::JSON_TYPES, true );
		}
		$branches = $schema['anyOf'] ?? null;
		if ( ! is_array( $branches ) || empty( $branches ) || array_values( $branches ) !== $branches ) {
			return false;
		}
		foreach ( $branches as $branch ) {
			if ( ! is_array( $branch ) || ! in_array( $branch['type'] ?? null, self::JSON_TYPES, true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Find the first nested schema under `properties`, `patternProperties`, `additionalProperties`, `items`,
	 * `anyOf`, `oneOf` or `allOf` whose `type` is a list.
	 *
	 * @param array<string, mixed> $schema Field schema.
	 * @param string               $path   Path of the schema, such as `properties.size`.
	 * @return string|null Path of the first schema with a list of types, or null when there is none.
	 */
	private static function find_nested_type_list( array $schema, string $path = '' ): ?string {
		foreach ( array( 'properties', 'patternProperties', 'additionalProperties', 'items', 'anyOf', 'oneOf', 'allOf' ) as $keyword ) {
			$children = $schema[ $keyword ] ?? null;
			if ( ! is_array( $children ) ) {
				continue;
			}
			if ( 'additionalProperties' === $keyword || ( 'items' === $keyword && ! wp_is_numeric_array( $children ) ) ) {
				$children = array( '' => $children );
			}
			foreach ( $children as $key => $child ) {
				if ( ! is_array( $child ) ) {
					continue;
				}
				$child_path = trim( "$path.$keyword.$key", '.' );
				if ( is_array( $child['type'] ?? null ) ) {
					return $child_path;
				}
				$found = self::find_nested_type_list( $child, $child_path );
				if ( null !== $found ) {
					return $found;
				}
			}
		}
		return null;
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
		if ( did_action( 'woocommerce_extensible_abilities_init' ) && ! doing_action( 'woocommerce_extensible_abilities_init' ) ) {
			wc_doing_it_wrong( __METHOD__, 'Register a filter inside the woocommerce_extensible_abilities_init action, before the abilities build their schemas.', '11.3.0' );
			return;
		}
		foreach ( array( 'resource', 'namespace', 'filter' ) as $key ) {
			if ( ! is_string( $args[ $key ] ?? null ) || '' === $args[ $key ] || sanitize_key( $args[ $key ] ) !== $args[ $key ] || ctype_digit( $args[ $key ] ) ) {
				wc_doing_it_wrong(
					__METHOD__,
					sprintf(
						'The "%s" argument must be a slug of lowercase letters, numbers, dashes and underscores, not only numbers.',
						$key
					),
					'11.3.0'
				);
				return;
			}
		}
		if ( ! isset( self::$resources[ $args['resource'] ] ) ) {
			wc_doing_it_wrong(
				__METHOD__,
				sprintf(
					'The "%s" resource is not registered. Call ExtensibleAbilities::register_resource() first.',
					$args['resource']
				),
				'11.3.0'
			);
			return;
		}
		if ( ! is_array( $args['schema'] ?? null ) || ! isset( $args['schema']['type'] ) ) {
			wc_doing_it_wrong( __METHOD__, 'The "schema" argument must be an array with a "type".', '11.3.0' );
			return;
		}
		if ( ! is_callable( $args['callback'] ?? null ) ) {
			wc_doing_it_wrong( __METHOD__, 'The "callback" argument must be callable.', '11.3.0' );
			return;
		}
		if ( isset( self::$filters[ $args['resource'] ][ $args['namespace'] ][ $args['filter'] ] ) ) {
			wc_doing_it_wrong(
				__METHOD__,
				sprintf(
					'The filter "%1$s.%2$s" of "%3$s" is already registered.',
					$args['namespace'],
					$args['filter'],
					$args['resource']
				),
				'11.3.0'
			);
			return;
		}

		self::$filters[ $args['resource'] ][ $args['namespace'] ][ $args['filter'] ] = $args;
	}

	/**
	 * Add the `filters.extensions` property to the input schema of a list
	 * ability, when the feature is on and the resource has filters. It does
	 * not allow other filters, because a filter that the query ignores
	 * returns wrong results.
	 *
	 * @since 11.3.0
	 *
	 * @param array<string, mixed> $schema        Input schema.
	 * @param string               $resource_name Resource.
	 * @return array<string, mixed>
	 */
	public static function add_query_filters_schema( array $schema, string $resource_name ): array {
		if ( empty( self::$filters[ $resource_name ] ) || ! self::is_enabled() ) {
			return $schema;
		}

		$extensions = array(
			'type'                 => 'object',
			'description'          => __( 'Filters that extensions add, keyed by extension namespace, then filter.', 'woocommerce' ),
			'properties'           => array(),
			'additionalProperties' => false,
		);
		foreach ( self::$filters[ $resource_name ] as $namespace => $filters ) {
			$extensions['properties'][ $namespace ] = array(
				'type'                 => 'object',
				'properties'           => array_map(
					static function ( array $args ): array {
						return $args['schema'];
					},
					$filters
				),
				'additionalProperties' => false,
			);
		}
		$schema['properties']['filters'] = array(
			'type'                 => 'object',
			'properties'           => array( 'extensions' => $extensions ),
			'additionalProperties' => false,
		);
		return $schema;
	}

	/**
	 * Get the query clauses of the filters in the input of a list ability, which maps them to its backend.
	 * Each clause key holds one clause for each filter, to add to the query with AND. `include_ids` holds the
	 * IDs that every `include_ids` filter returned, without the IDs that any `exclude_ids` filter returned, or
	 * `0` when none remain, so a backend that ignores an empty list still matches nothing. Without
	 * `include_ids`, `exclude_ids` holds the excluded IDs.
	 *
	 * @since 11.3.0
	 *
	 * @param string               $resource_name Resource.
	 * @param array<string, mixed> $input         Ability input.
	 * @return array<string, array>|\WP_Error The error of a value that fails its schema, or of a filter that refused its value or failed.
	 */
	public static function get_query_args( string $resource_name, array $input ) {
		$clauses    = self::$resources[ $resource_name ]['query_clauses'] ?? null;
		$query_args = array();
		$include    = null;
		$exclude    = array();
		if ( ! self::is_enabled() ) {
			return $query_args;
		}

		foreach ( self::$filters[ $resource_name ] ?? array() as $namespace => $filters ) {
			foreach ( $filters as $filter => $args ) {
				if ( ! is_array( $input['filters']['extensions'][ $namespace ] ?? null ) || ! array_key_exists( $filter, $input['filters']['extensions'][ $namespace ] ) ) {
					continue;
				}

				$value = rest_sanitize_value_from_schema( $input['filters']['extensions'][ $namespace ][ $filter ], $args['schema'], $filter );
				if ( is_wp_error( $value ) ) {
					$value->add_data( array( 'status' => 400 ) );
					return $value;
				}
				try {
					$filter_clauses = call_user_func( $args['callback'], $value );
				} catch ( \Throwable $e ) {
					self::log_error( sprintf( 'Ability filter "%s.%s" of "%s" failed: %s', $namespace, $filter, $resource_name, $e->getMessage() ) );
					return self::get_filter_failed_error( $namespace . '.' . $filter );
				}
				if ( is_wp_error( $filter_clauses ) ) {
					return $filter_clauses;
				}
				if ( ! is_array( $filter_clauses ) || in_array( false, array_map( 'is_array', $filter_clauses ), true ) ) {
					self::log_error( sprintf( 'Ability filter "%s.%s" of "%s" must return an array of clause arrays.', $namespace, $filter, $resource_name ) );
					return self::get_filter_failed_error( $namespace . '.' . $filter );
				}
				$refused = null === $clauses ? array() : array_diff( array_keys( $filter_clauses ), $clauses );
				if ( ! empty( $refused ) ) {
					self::log_error( sprintf( 'Ability filter "%s.%s" of "%s" returned the clause "%s". The resource accepts: %s.', $namespace, $filter, $resource_name, implode( '", "', $refused ), implode( ', ', $clauses ) ) );
					return self::get_filter_failed_error( $namespace . '.' . $filter );
				}
				if ( isset( $filter_clauses['include_ids'] ) ) {
					$filter_ids = self::get_filter_ids( $filter_clauses['include_ids'], $namespace . '.' . $filter, $resource_name );
					if ( is_wp_error( $filter_ids ) ) {
						return $filter_ids;
					}
					$include = null === $include ? $filter_ids : array_values( array_intersect( $include, $filter_ids ) );
					unset( $filter_clauses['include_ids'] );
				}
				if ( isset( $filter_clauses['exclude_ids'] ) ) {
					$filter_ids = self::get_filter_ids( $filter_clauses['exclude_ids'], $namespace . '.' . $filter, $resource_name );
					if ( is_wp_error( $filter_ids ) ) {
						return $filter_ids;
					}
					$exclude = array_merge( $exclude, $filter_ids );
					unset( $filter_clauses['exclude_ids'] );
				}
				foreach ( $filter_clauses as $key => $clause ) {
					if ( empty( $clause ) ) {
						continue;
					}
					$query_args[ $key ][] = $clause;
				}
			}
		}
		if ( null !== $include ) {
			$include                   = array_values( array_diff( $include, $exclude ) );
			$query_args['include_ids'] = empty( $include ) ? array( 0 ) : $include;
		} elseif ( ! empty( $exclude ) ) {
			$query_args['exclude_ids'] = array_values( array_unique( $exclude ) );
		}
		return $query_args;
	}

	/**
	 * The IDs that a filter returned, as integers.
	 *
	 * @param array  $ids           IDs from the filter callback.
	 * @param string $filter        Filter name, such as `subscriptions.related_to`.
	 * @param string $resource_name Resource.
	 * @return int[]|\WP_Error An error when an ID is not a positive integer.
	 */
	private static function get_filter_ids( array $ids, string $filter, string $resource_name ) {
		$valid = array_filter(
			array_map(
				static fn( $id ) => filter_var( $id, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) ),
				$ids
			)
		);
		if ( count( $valid ) !== count( $ids ) ) {
			self::log_error( sprintf( 'Ability filter "%s" of "%s" must return IDs that are positive integers.', $filter, $resource_name ) );
			return self::get_filter_failed_error( $filter );
		}
		return array_values( array_unique( $valid ) );
	}

	/**
	 * The error of a query filter that failed. The log names the cause for the extension developer.
	 *
	 * @param string $filter Filter name, such as `subscriptions.related_to`.
	 * @return \WP_Error
	 */
	private static function get_filter_failed_error( string $filter ): \WP_Error {
		return new \WP_Error(
			'woocommerce_ability_extension_filter_failed',
			sprintf(
				/* translators: %s: filter name, such as subscriptions.subscribable. */
				__( 'The "%s" filter failed. Call again without it, and ask the store owner to check the extensible-abilities log in WooCommerce > Status > Logs.', 'woocommerce' ),
				$filter
			),
			array( 'status' => 500 )
		);
	}

	/**
	 * The error of a list ability that could not apply the clauses of the filters in its input, with the
	 * same code, message and log as a filter that failed.
	 *
	 * @internal
	 *
	 * @since 11.5.0
	 *
	 * @param string $resource_name Resource.
	 * @param array  $input         Input of the list ability.
	 * @param string $reason        Cause, for the log.
	 * @return \WP_Error
	 */
	public static function query_clauses_failed_error( string $resource_name, array $input, string $reason ): \WP_Error {
		$names = array();
		foreach ( self::$filters[ $resource_name ] ?? array() as $namespace => $filters ) {
			foreach ( array_keys( $filters ) as $filter ) {
				if ( array_key_exists( $filter, (array) ( $input['filters']['extensions'][ $namespace ] ?? array() ) ) ) {
					$names[] = $namespace . '.' . $filter;
				}
			}
		}
		$filter = implode( '", "', $names );
		self::log_error( sprintf( 'Ability filter "%s" of "%s" failed: %s', $filter, $resource_name, $reason ) );
		return self::get_filter_failed_error( $filter );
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
		if ( ! self::check_callback_args( $args, __METHOD__, 'validator', '11.3.0' ) ) {
			return;
		}

		self::$validators[ $args['resource'] ][] = $args;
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
	 *                               the database.
	 * }
	 */
	public static function register_after_save( array $args ): void {
		if ( ! self::check_callback_args( $args, __METHOD__, 'after-save callback', '11.5.0' ) ) {
			return;
		}

		self::$after_save[ $args['resource'] ][] = $args;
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
		if ( ! self::check_callback_args( $args, __METHOD__, 'after-complete callback', '11.5.0' ) ) {
			return;
		}

		self::$after_complete[ $args['resource'] ][] = $args;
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
		if ( ! self::check_callback_args( $args, __METHOD__, 'prime callback', '11.4.0' ) ) {
			return;
		}
		if ( in_array( $args['namespace'], array_column( self::$primes[ $args['resource'] ] ?? array(), 'namespace' ), true ) ) {
			wc_doing_it_wrong( __METHOD__, sprintf( 'The "%1$s" namespace already has a prime callback for "%2$s". Load the data of all its fields in that one callback.', $args['namespace'], $args['resource'] ), '11.5.0' );
			return;
		}

		self::$primes[ $args['resource'] ][] = $args;
	}

	/**
	 * Call every prime callback of a resource with the objects that an ability
	 * is about to format, and keep the entries they return for add_fields_to_object().
	 * The entries replace those of the last list of the resource, also when a
	 * get_callback lists the same resource while the first list is formatted. The
	 * objects of the first list that are not formatted yet then get null, and each
	 * get_callback loads the data of its object itself. A callback that
	 * throws is logged, and the next one runs. An extension that registers its own
	 * resource calls it from its list abilities before add_fields_to_object(), as
	 * Core's abilities do.
	 *
	 * @since 11.4.0
	 *
	 * @param string   $resource_name Resource.
	 * @param object[] $objects       Objects to format.
	 */
	public static function prime( string $resource_name, array $objects ): void {
		unset( self::$primed[ $resource_name ] );
		if ( empty( self::$primes[ $resource_name ] ) || empty( $objects ) || ! self::is_enabled() ) {
			return;
		}

		$objects = array_values( $objects );
		$primed  = new \SplObjectStorage();
		foreach ( self::$primes[ $resource_name ] as $args ) {
			try {
				$data = call_user_func( $args['callback'], $objects );
			} catch ( \Throwable $e ) {
				self::log_error( sprintf( 'Ability prime callback of "%s" for "%s" failed: %s', $args['namespace'], $resource_name, $e->getMessage() ) );
				continue;
			}
			if ( ! is_array( $data ) ) {
				wc_doing_it_wrong( __CLASS__ . '::register_prime', sprintf( 'The prime callback of "%1$s" for "%2$s" must return an array keyed by object ID. Return an empty array when no object has data.', $args['namespace'], $resource_name ), '11.5.0' );
				continue;
			}
			foreach ( $objects as $subject ) {
				$id = self::get_object_id( $subject, $resource_name );
				if ( 0 === $id ) {
					continue;
				}
				$entries                       = $primed->offsetExists( $subject ) ? $primed[ $subject ] : array();
				$entries[ $args['namespace'] ] = $data[ $id ] ?? array();
				$primed[ $subject ]            = $entries;
			}
		}
		self::$primed[ $resource_name ] = $primed;
	}

	/**
	 * Drop the entries of every resource. ActionableAbility calls it when a write starts,
	 * so the write does not format an object with an entry from before the write.
	 *
	 * @internal
	 *
	 * @since 11.5.0
	 */
	public static function forget_primed(): void {
		self::$primed = array();
	}

	/**
	 * Register an order email that the `woocommerce/order-send-email` ability can send.
	 *
	 * Call it inside the `woocommerce_extensible_abilities_init` action. The ability accepts the email
	 * as `<namespace>:<email>` only when the `extensible_abilities` feature is on. It lists the email
	 * with its description and statuses in its input schema, so an agent can choose it.
	 *
	 * @since 11.5.0
	 *
	 * @param array $args {
	 *     Order email arguments.
	 *
	 *     @type string   $namespace        Slug of the extension that owns the email, such as `deposits`.
	 *     @type string   $email            Slug of the email inside the namespace, such as `payment-reminder`.
	 *     @type string   $email_class      Key of the email in WC()->mailer()->get_emails(), usually its class name.
	 *     @type string   $description      One sentence on what the email says and who gets it, for agents.
	 *     @type string[] $statuses         Optional. Order statuses in which the email can be sent, without the
	 *                                      `wc-` prefix. The ability refuses the email for an order with another
	 *                                      status. Leave it out when the email can be sent in any status.
	 *     @type callable $trigger_callback Optional. Receives the WC_Email and the order, and sends the email.
	 *                                      Leave it out when `$email->trigger( $order_id, $order )` sends it.
	 *                                      The ability checks that the email was sent through the
	 *                                      `woocommerce_email_sent` action of that WC_Email.
	 * }
	 */
	public static function register_order_email( array $args ): void {
		if ( did_action( 'woocommerce_extensible_abilities_init' ) && ! doing_action( 'woocommerce_extensible_abilities_init' ) ) {
			wc_doing_it_wrong( __METHOD__, 'Register an order email inside the woocommerce_extensible_abilities_init action, before the abilities build their schemas.', '11.5.0' );
			return;
		}
		foreach ( array( 'namespace', 'email' ) as $key ) {
			if ( ! is_string( $args[ $key ] ?? null ) || '' === $args[ $key ] || sanitize_key( $args[ $key ] ) !== $args[ $key ] ) {
				wc_doing_it_wrong( __METHOD__, sprintf( 'The "%s" argument must be a slug of lowercase letters, numbers, dashes and underscores.', $key ), '11.5.0' );
				return;
			}
		}
		foreach ( array( 'email_class', 'description' ) as $key ) {
			if ( ! is_string( $args[ $key ] ?? null ) || '' === trim( $args[ $key ] ) ) {
				wc_doing_it_wrong( __METHOD__, sprintf( 'The "%s" argument must be a non-empty string.', $key ), '11.5.0' );
				return;
			}
		}
		$statuses = $args['statuses'] ?? array();
		if ( ! is_array( $statuses ) || count( array_filter( $statuses, 'is_string' ) ) !== count( $statuses ) ) {
			wc_doing_it_wrong( __METHOD__, 'The "statuses" argument must be a list of order statuses.', '11.5.0' );
			return;
		}
		if ( isset( $args['trigger_callback'] ) && ! is_callable( $args['trigger_callback'] ) ) {
			wc_doing_it_wrong( __METHOD__, 'The "trigger_callback" argument must be callable.', '11.5.0' );
			return;
		}

		$name = $args['namespace'] . ':' . $args['email'];
		if ( isset( self::$order_emails[ $name ] ) ) {
			wc_doing_it_wrong( __METHOD__, sprintf( 'The order email "%s" is already registered.', $name ), '11.5.0' );
			return;
		}

		self::$order_emails[ $name ] = array(
			'email_class'      => $args['email_class'],
			'description'      => $args['description'],
			'statuses'         => array_values( array_unique( array_map( array( OrderUtil::class, 'remove_status_prefix' ), $statuses ) ) ),
			'trigger_callback' => $args['trigger_callback'] ?? null,
		);
	}

	/**
	 * Order emails that extensions registered, keyed by `<namespace>:<email>`. Empty when the feature is off.
	 *
	 * @internal
	 *
	 * @since 11.5.0
	 *
	 * @return array<string, array{email_class: string, description: string, statuses: array<int, string>, trigger_callback: callable|null}>
	 */
	public static function get_order_emails(): array {
		return self::is_enabled() ? self::$order_emails : array();
	}

	/**
	 * Log an error from an extension callback. A logger that throws does not
	 * stop the ability.
	 *
	 * @internal
	 *
	 * @param string $message Message to log.
	 */
	public static function log_error( string $message ): void {
		try {
			wc_get_logger()->error( $message, array( 'source' => 'extensible-abilities' ) );
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Check the arguments of a validator, a save callback or a prime callback, and
	 * report the first problem with wc_doing_it_wrong().
	 *
	 * @param array  $args    Callback arguments.
	 * @param string $method  Method that registers the callback.
	 * @param string $kind    Kind of callback, such as `validator`, for the message.
	 * @param string $version Version that added the method.
	 * @return bool Whether the arguments are valid.
	 */
	private static function check_callback_args( array $args, string $method, string $kind, string $version ): bool {
		if ( did_action( 'woocommerce_extensible_abilities_init' ) && ! doing_action( 'woocommerce_extensible_abilities_init' ) ) {
			wc_doing_it_wrong( $method, sprintf( 'Register a %s inside the woocommerce_extensible_abilities_init action.', $kind ), $version );
			return false;
		}
		foreach ( array( 'resource', 'namespace' ) as $key ) {
			if ( ! is_string( $args[ $key ] ?? null ) || '' === $args[ $key ] || sanitize_key( $args[ $key ] ) !== $args[ $key ] ) {
				wc_doing_it_wrong( $method, sprintf( 'The "%s" argument must be a slug of lowercase letters, numbers, dashes and underscores.', $key ), $version );
				return false;
			}
		}
		if ( ! is_callable( $args['callback'] ?? null ) ) {
			wc_doing_it_wrong( $method, 'The "callback" argument must be callable.', $version );
			return false;
		}
		if ( ! isset( self::$resources[ $args['resource'] ] ) ) {
			wc_doing_it_wrong( $method, sprintf( 'The "%s" resource is not registered. Call ExtensibleAbilities::register_resource() first.', $args['resource'] ), $version );
			return false;
		}
		return true;
	}

	/**
	 * Add the field values of an object to its formatted output, under
	 * `extensions.<namespace>.<field>`. A value is cast to its schema type, so
	 * `'12'` becomes `12` for an integer field. A field that returns null is
	 * left out. Any other value that its output schema
	 * does not allow returns a `woocommerce_ability_field_output_invalid` error,
	 * and a get_callback that throws returns a `woocommerce_ability_extension_failed`
	 * error. The ability returns the error. A namespace with no
	 * values is left out, and `extensions` is left out when no namespace has
	 * values or the feature is off.
	 *
	 * @since 11.3.0
	 *
	 * @param array<string, mixed> $output   Formatted object.
	 * @param string               $resource_name Resource.
	 * @param object               $subject  Object to read.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function add_fields_to_object( array $output, string $resource_name, $subject ) {
		if ( empty( self::$fields[ $resource_name ] ) || ! self::is_enabled() ) {
			return $output;
		}

		$extensions = array();
		$primed     = self::$primed[ $resource_name ] ?? null;
		$entries    = array();
		if ( null !== $primed && $primed->offsetExists( $subject ) ) {
			$entries = $primed[ $subject ];
			$primed->detach( $subject );
		}
		foreach ( self::$fields[ $resource_name ] as $namespace => $fields ) {
			foreach ( $fields as $field => $args ) {
				if ( ! isset( $args['get_callback'] ) || ! self::field_applies_to( $args, $subject ) ) {
					continue;
				}
				try {
					$value = call_user_func( $args['get_callback'], $subject, $entries[ $namespace ] ?? null );
				} catch ( \Throwable $e ) {
					return self::field_callback_failed_error( $args, $e );
				}
				if ( null === $value ) {
					continue;
				}
				$valid = rest_validate_value_from_schema( $value, $args['output_schema'], $field );
				if ( true === $valid ) {
					$valid = rest_sanitize_value_from_schema( $value, $args['output_schema'], $field );
				}
				if ( is_wp_error( $valid ) ) {
					return self::field_output_invalid_error( $args, $valid );
				}
				$extensions[ $namespace ][ $field ] = self::prepare_json_value( $valid, $args['output_schema'] );
			}
		}
		if ( ! empty( $extensions ) ) {
			$output['extensions'] = $extensions;
		}
		return $output;
	}

	/**
	 * Whether a field applies to an object, from the `object_types` of the field.
	 *
	 * @since 11.4.0
	 *
	 * @param array<string, mixed> $args    Field arguments from `register_field()`.
	 * @param mixed                $subject The object.
	 * @return bool
	 */
	public static function field_applies_to( array $args, $subject ): bool {
		return empty( $args['object_types'] ) || self::field_applies_to_type( $args, self::get_object_type( $subject, $args['resource'] ) );
	}

	/**
	 * Whether a field applies to an object type, from the `include` or `exclude` list of its `object_types`.
	 *
	 * @internal
	 *
	 * @since 11.5.0
	 *
	 * @param array<string, mixed> $args        Field arguments from `register_field()`.
	 * @param string               $object_type Object type, as the `object_type_callback` of the resource returns it.
	 * @return bool
	 */
	public static function field_applies_to_type( array $args, string $object_type ): bool {
		if ( empty( $args['object_types'] ) ) {
			return true;
		}
		$types = empty( $args['object_types']['exact'] ) ? array_merge( array( $object_type ), self::get_parent_types( $args['resource'], $object_type ) ) : array( $object_type );
		if ( isset( $args['object_types']['exclude'] ) ) {
			return empty( array_intersect( $types, $args['object_types']['exclude'] ) );
		}
		return ! empty( array_intersect( $types, $args['object_types']['include'] ) );
	}

	/**
	 * The types an object type is based on, from the `parent_types_callback` of its resource. Empty when the
	 * resource has no such callback.
	 *
	 * @param string $resource_name Resource of the type.
	 * @param string $object_type   Object type, as the `object_type_callback` of the resource returns it.
	 * @return string[]
	 */
	private static function get_parent_types( string $resource_name, string $object_type ): array {
		$callback = self::get_registered_resource( $resource_name )['parent_types_callback'] ?? null;
		$parents  = null === $callback ? array() : call_user_func( $callback, $object_type );
		return is_array( $parents ) ? array_filter( $parents, 'is_string' ) : array();
	}

	/**
	 * The sentence that tells a client which object types a field applies to, or an empty string for a field
	 * without `object_types`.
	 *
	 * @internal
	 *
	 * @since 11.5.0
	 *
	 * @param array<string, mixed> $args Field arguments from `register_field()`.
	 * @return string
	 */
	public static function describe_object_types( array $args ): string {
		if ( empty( $args['object_types'] ) ) {
			return '';
		}
		$based_on = empty( $args['object_types']['exact'] ) && isset( self::get_registered_resource( $args['resource'] )['parent_types_callback'] );
		if ( isset( $args['object_types']['exclude'] ) ) {
			return $based_on
				/* translators: %s: Comma-separated list of object types. */
				? sprintf( __( 'Applies to every type except: %s, and the types based on them.', 'woocommerce' ), implode( ', ', $args['object_types']['exclude'] ) )
				/* translators: %s: Comma-separated list of object types. */
				: sprintf( __( 'Applies to every type except: %s.', 'woocommerce' ), implode( ', ', $args['object_types']['exclude'] ) );
		}
		return $based_on
			/* translators: %s: Comma-separated list of object types. */
			? sprintf( __( 'Applies to: %s, and the types based on them.', 'woocommerce' ), implode( ', ', $args['object_types']['include'] ) )
			/* translators: %s: Comma-separated list of object types. */
			: sprintf( __( 'Applies to: %s.', 'woocommerce' ), implode( ', ', $args['object_types']['include'] ) );
	}

	/**
	 * The type of an object, from the `object_type_callback` of its resource.
	 *
	 * @since 11.4.0
	 *
	 * @param mixed  $subject       The object.
	 * @param string $resource_name Resource of the object.
	 * @return string
	 * @throws \LogicException When the resource is not registered.
	 */
	public static function get_object_type( $subject, string $resource_name ): string {
		return call_user_func( self::get_registered_resource( $resource_name )['object_type_callback'], $subject );
	}

	/**
	 * Drop the caches of an object with the `clean_cache_callback` of its resource. Does nothing when the
	 * resource has no such callback.
	 *
	 * @since 11.5.0
	 *
	 * @param mixed  $subject       The object.
	 * @param int    $id            The ID of the object.
	 * @param string $resource_name Resource of the object.
	 * @throws \LogicException When the resource is not registered.
	 */
	public static function clean_object_cache( $subject, int $id, string $resource_name ): void {
		$callback = self::get_registered_resource( $resource_name )['clean_cache_callback'] ?? null;
		if ( null !== $callback ) {
			call_user_func( $callback, $subject, $id );
		}
	}

	/**
	 * The ID of an object, from the `object_id_callback` of its resource.
	 *
	 * @since 11.5.0
	 *
	 * @param mixed  $subject       The object.
	 * @param string $resource_name Resource of the object.
	 * @return int The ID, or zero when the object is not saved yet.
	 * @throws \LogicException When the resource is not registered.
	 */
	public static function get_object_id( $subject, string $resource_name ): int {
		return call_user_func( self::get_registered_resource( $resource_name )['object_id_callback'], $subject );
	}

	/**
	 * The arguments of a registered resource.
	 *
	 * @param string $resource_name Resource.
	 * @return array<string, mixed>
	 * @throws \LogicException When the resource is not registered.
	 */
	private static function get_registered_resource( string $resource_name ): array {
		if ( ! isset( self::$resources[ $resource_name ] ) ) {
			throw new \LogicException( esc_html( sprintf( 'The "%s" resource is not registered. Call ExtensibleAbilities::register_resource() inside the woocommerce_extensible_abilities_resources_init action.', $resource_name ) ) );
		}
		return self::$resources[ $resource_name ];
	}

	/**
	 * Add the `extensions` property to an object schema when the feature is on.
	 * It lists each namespace with its fields. Call it after the
	 * `woocommerce_extensible_abilities_init` action, when the ability builds its
	 * schema. The schema stays unchanged when the resource has no readable field.
	 *
	 * @since 11.3.0
	 *
	 * @param array<string, mixed> $schema        Object schema.
	 * @param string               $resource_name Resource.
	 * @param callable|null        $field_filter  Optional. Gets the arguments of a field and returns whether the schema lists it.
	 * @return array<string, mixed>
	 */
	public static function add_fields_schema( array $schema, string $resource_name, ?callable $field_filter = null ): array {
		if ( ! self::is_enabled() ) {
			return $schema;
		}

		$extensions = array(
			'type'                 => 'object',
			'description'          => __( 'Values that extensions add, keyed by extension namespace, then field.', 'woocommerce' ),
			'additionalProperties' => false,
		);
		foreach ( self::$fields[ $resource_name ] ?? array() as $namespace => $fields ) {
			$listed = array_filter(
				$fields,
				static function ( array $args ): bool {
					return isset( $args['get_callback'] );
				}
			);
			if ( null !== $field_filter ) {
				$listed = array_filter( $listed, $field_filter );
			}
			if ( empty( $listed ) ) {
				continue;
			}
			$extensions['properties'][ $namespace ] = array(
				'type'                 => 'object',
				'properties'           => array_map(
					static function ( array $args ): array {
						return $args['output_schema'];
					},
					$listed
				),
				'additionalProperties' => false,
			);
		}
		if ( empty( $extensions['properties'] ) ) {
			return $schema;
		}
		$schema['properties']['extensions'] = $extensions;
		return $schema;
	}

	/**
	 * The schema of the `extensions` input of a resource. It lists the fields
	 * that have an input schema, each as declared, and says
	 * which object types a field with `object_types` applies to. ActionableAbility adds it to the input schema of every
	 * ability that takes extensions. An ability that writes other objects of the resource in the same
	 * call, such as the variations of a product, adds it to their input too.
	 *
	 * @since 11.4.0
	 *
	 * @param string        $resource_name Resource.
	 * @param callable|null $field_filter  Optional. Gets the arguments of a field and returns whether the schema lists it.
	 * @return array<string, mixed>
	 */
	public static function get_input_schema( string $resource_name, ?callable $field_filter = null ): array {
		$extensions = array(
			'type'                 => 'object',
			'description'          => __( 'Values to write to the fields that extensions add, keyed by extension namespace, then field.', 'woocommerce' ),
			'additionalProperties' => false,
		);
		foreach ( self::get_fields( $resource_name ) as $namespace => $fields ) {
			$writable = array_filter(
				null === $field_filter ? $fields : array_filter( $fields, $field_filter ),
				static function ( array $args ): bool {
					return isset( $args['input_schema'] );
				}
			);
			if ( empty( $writable ) ) {
				continue;
			}
			$extensions['properties'][ $namespace ] = array(
				'type'                 => 'object',
				'properties'           => array_map(
					static function ( array $args ): array {
						$field_schema = $args['input_schema'];
						$applies_to   = self::describe_object_types( $args );
						if ( '' !== $applies_to ) {
							$field_schema['description'] = trim( ( $field_schema['description'] ?? '' ) . ' ' . $applies_to );
						}
						return $field_schema;
					},
					$writable
				),
				'additionalProperties' => false,
			);
		}
		return $extensions;
	}

	/**
	 * Fields of a resource, keyed by namespace, then field.
	 *
	 * @internal
	 *
	 * @since 11.3.0
	 *
	 * @param string $resource_name Resource.
	 * @return array<string, array<string, array<string, mixed>>>
	 */
	public static function get_fields( string $resource_name ): array {
		return self::$fields[ $resource_name ] ?? array();
	}

	/**
	 * Validators of a resource.
	 *
	 * @internal
	 *
	 * @param string $resource_name Resource.
	 * @return array<int, array<string, mixed>>
	 */
	public static function get_validators( string $resource_name ): array {
		return self::$validators[ $resource_name ] ?? array();
	}

	/**
	 * Whether a resource is registered.
	 *
	 * @internal
	 *
	 * @since 11.4.0
	 *
	 * @param string $resource_name Resource.
	 * @return bool
	 */
	public static function is_resource_registered( string $resource_name ): bool {
		return isset( self::$resources[ $resource_name ] );
	}

	/**
	 * After-save callbacks of a resource.
	 *
	 * @internal
	 *
	 * @param string $resource_name Resource.
	 * @return array<int, array<string, mixed>>
	 */
	public static function get_after_save( string $resource_name ): array {
		return self::$after_save[ $resource_name ] ?? array();
	}

	/**
	 * After-complete callbacks of a resource.
	 *
	 * @internal
	 *
	 * @param string $resource_name Resource.
	 * @return array<int, array<string, mixed>>
	 */
	public static function get_after_complete( string $resource_name ): array {
		return self::$after_complete[ $resource_name ] ?? array();
	}

	/**
	 * Mark an error from a write that saved before it failed. The message names
	 * the saved object, because MCP clients get the message and not the data.
	 * The data gets `saved` set to true and the `id` of the object.
	 *
	 * @internal
	 *
	 * @param \WP_Error            $error         Error after the save.
	 * @param string               $resource_name Resource, such as product.
	 * @param int                  $id            ID of the saved object.
	 * @param array<string, mixed> $data          More data to add.
	 * @return \WP_Error
	 */
	public static function saved_write_error( \WP_Error $error, string $resource_name, int $id, array $data = array() ): \WP_Error {
		$current = $error->get_error_data();
		return new \WP_Error(
			$error->get_error_code(),
			sprintf(
				/* translators: 1: Error message. 2: Resource, such as product. 3: Object ID. */
				__( '%1$s The change is saved on the %2$s %3$d, so do not send it again.', 'woocommerce' ),
				$error->get_error_message(),
				$resource_name,
				$id
			),
			array_merge(
				array( 'status' => 400 ),
				is_array( $current ) ? $current : array(),
				$data,
				array(
					'saved' => true,
					'id'    => $id,
				)
			)
		);
	}

	/**
	 * The error for a field value that does not match its schema. It is also
	 * reported with wc_doing_it_wrong(), so the extension developer sees it in the log.
	 *
	 * @param array<string, mixed> $args  Field arguments.
	 * @param \WP_Error            $error Error of the schema check.
	 * @return \WP_Error
	 */
	private static function field_output_invalid_error( array $args, \WP_Error $error ): \WP_Error {
		$message = sprintf(
			/* translators: 1: Extension namespace. 2: Field name. 3: Resource, such as product. 4: What the field schema expected. */
			__( 'The "%1$s" extension returned a value for the "%2$s" field of the %3$s that does not match the field schema: %4$s', 'woocommerce' ),
			$args['namespace'],
			$args['field'],
			$args['resource'],
			$error->get_error_message()
		);
		wc_doing_it_wrong( __CLASS__ . '::register_field', $message, '11.4.0' );
		return new \WP_Error(
			'woocommerce_ability_field_output_invalid',
			$message,
			array(
				'status'    => 500,
				'namespace' => $args['namespace'],
				'field'     => $args['field'],
				'details'   => $error->get_error_message(),
			)
		);
	}

	/**
	 * The error for a get_callback that throws. The exception text goes to the
	 * log through wc_doing_it_wrong(), and stays out of the response.
	 *
	 * @param array<string, mixed> $args      Field arguments.
	 * @param \Throwable           $exception Exception that the get_callback threw.
	 * @return \WP_Error
	 */
	private static function field_callback_failed_error( array $args, \Throwable $exception ): \WP_Error {
		$message = sprintf(
			/* translators: 1: Extension namespace. 2: Field name. 3: Resource, such as product. */
			__( 'The "%1$s" extension failed while reading the "%2$s" field of the %3$s.', 'woocommerce' ),
			$args['namespace'],
			$args['field'],
			$args['resource']
		);
		wc_doing_it_wrong( __CLASS__ . '::register_field', $message . ' ' . $exception->getMessage(), '11.3.0' );
		return new \WP_Error(
			'woocommerce_ability_extension_failed',
			$message,
			array(
				'status'    => 500,
				'namespace' => $args['namespace'],
				'field'     => $args['field'],
			)
		);
	}

	/**
	 * Send an empty array for an `object` as an empty object, at any depth.
	 * rest_sanitize_value_from_schema() turns every object into an array, so a
	 * callback cannot send `{}` by itself. A part with no schema stays as it is.
	 * The nested schemas of every `allOf` branch, and of the `anyOf` and `oneOf`
	 * branch that the sanitized value matches, apply too, after the schema's own.
	 * A value that matches no branch stays as it is. An empty array fits both an
	 * `object` and an `array` branch, so it takes the first `anyOf` branch, and
	 * under a `oneOf` it stays as it is. Only one level of `allOf`, `anyOf` and
	 * `oneOf` branches is read, so a combinator inside a branch is not followed.
	 * When more than one branch declares the same property, the first one is used.
	 *
	 * @param mixed                $value  Sanitized value.
	 * @param array<string, mixed> $schema Schema of the value.
	 * @return mixed The value for the JSON output.
	 */
	private static function prepare_json_value( $value, array $schema ) {
		$branches = (array) ( $schema['allOf'] ?? array() );
		$finders  = array(
			'anyOf' => 'rest_find_any_matching_schema',
			'oneOf' => 'rest_find_one_matching_schema',
		);
		foreach ( $finders as $keyword => $find_branch ) {
			if ( isset( $schema[ $keyword ] ) ) {
				$branch = $find_branch( $value, $schema, '' );
				if ( is_wp_error( $branch ) ) {
					return $value;
				}
				$branches[] = $branch;
			}
		}
		foreach ( array_filter( $branches, 'is_array' ) as $branch ) {
			$schema['type']                 = $schema['type'] ?? $branch['type'] ?? null;
			$schema['properties']           = (array) ( $schema['properties'] ?? array() ) + (array) ( $branch['properties'] ?? array() );
			$schema['patternProperties']    = (array) ( $schema['patternProperties'] ?? array() ) + (array) ( $branch['patternProperties'] ?? array() );
			$schema['items']                = $schema['items'] ?? $branch['items'] ?? null;
			$schema['additionalProperties'] = $schema['additionalProperties'] ?? $branch['additionalProperties'] ?? null;
		}
		$type = rest_get_best_type_for_value( $value, (array) ( $schema['type'] ?? array() ) );
		if ( 'array' === $type ) {
			$children = array_fill_keys( array_keys( $value ), $schema['items'] ?? null );
		} elseif ( 'object' === $type ) {
			if ( empty( $value ) ) {
				return new \stdClass();
			}
			$children = array();
			foreach ( array_keys( $value ) as $key ) {
				$children[ $key ] = $schema['properties'][ $key ] ?? rest_find_matching_pattern_property_schema( (string) $key, $schema ) ?? ( $schema['additionalProperties'] ?? null );
			}
		} else {
			return $value;
		}

		foreach ( $children as $key => $child_schema ) {
			if ( is_array( $child_schema ) ) {
				$value[ $key ] = self::prepare_json_value( $value[ $key ], $child_schema );
			}
		}
		return $value;
	}
}
