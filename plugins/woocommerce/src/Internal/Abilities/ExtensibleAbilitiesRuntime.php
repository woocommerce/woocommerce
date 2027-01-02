<?php
/**
 * ExtensibleAbilitiesRuntime class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities;

use Automattic\WooCommerce\Abilities\ExtensibleAbilities;
use Automattic\WooCommerce\Utilities\FeaturesUtil;

defined( 'ABSPATH' ) || exit;

/**
 * Holds what extensions register with ExtensibleAbilities, and the helpers that Core's abilities use to read and
 * write extension fields, run filters and call the registered callbacks. It also registers the resources. Only
 * Core registers resources.
 *
 * @internal
 *
 * @since 11.5.0
 */
class ExtensibleAbilitiesRuntime {

	/**
	 * ID of the experimental feature.
	 */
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
	 * Entries that the prime callbacks returned for the last list of each resource,
	 * keyed by resource, then object instance, then namespace.
	 *
	 * @var array<string, \SplObjectStorage<object, array<string, mixed>>>
	 */
	private static array $primed = array();

	/**
	 * Whether the store turned on the experimental `extensible_abilities` feature.
	 *
	 * @since 11.5.0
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
	 * Register a kind of object that abilities read and write, so extensions can add fields, filters and callbacks to it.
	 *
	 * Core registers its resources before `woocommerce_extensible_abilities_init` fires, each through a subclass of
	 * Resources\AbstractResource. An extension's registration for a resource that is not registered is refused.
	 * Registering the same resource again does nothing.
	 *
	 * @since 11.5.0
	 *
	 * @param string $resource_name Slug of the resource: an ExtensibleAbilitiesResource constant.
	 * @param array  $args          {
	 *     Resource arguments.
	 *
	 *     @type callable $object_id_callback    `function( object $object ): int`. Required. Returns the ID of the
	 *                                           object, or zero when it is not saved yet. Prime callbacks key their
	 *                                           entries by this ID.
	 *     @type callable $object_type_callback  `function( object $object ): string`. Required. Returns the type of
	 *                                           the object, which the `object_types` of a field are compared with.
	 *     @type callable $parent_types_callback `function( object $object ): string[]`. Optional. Returns the other
	 *                                           types the object counts as, so a field scoped to one of them also
	 *                                           applies to the object, unless the field is `exact`.
	 *     @type string[] $query_clauses         Optional. The clauses that the list ability of the resource runs. A
	 *                                           query filter that returns another clause fails the call. Without it, a
	 *                                           filter can return any clause.
	 *     @type callable $clean_cache_callback  `function( object $object, int $id ): void`. Optional. Drops the
	 *                                           caches of the object after a rollback, so a read in the same request
	 *                                           does not see the rolled back data.
	 * }
	 */
	public static function register_resource( string $resource_name, array $args = array() ): void {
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
	 * Store a field. ExtensibleAbilities::register_field() documents the arguments.
	 *
	 * @since 11.5.0
	 *
	 * @param array $args Field arguments.
	 */
	public static function register_field( array $args ): void {
		if ( did_action( 'woocommerce_extensible_abilities_init' ) && ! doing_action( 'woocommerce_extensible_abilities_init' ) ) {
			wc_doing_it_wrong( ExtensibleAbilities::class . '::register_field', 'Register a field inside the woocommerce_extensible_abilities_init action, before the abilities build their schemas.', '11.3.0' );
			return;
		}
		foreach ( array( 'resource', 'namespace', 'field' ) as $key ) {
			if ( ! is_string( $args[ $key ] ?? null ) || '' === $args[ $key ] || sanitize_key( $args[ $key ] ) !== $args[ $key ] || ctype_digit( $args[ $key ] ) ) {
				wc_doing_it_wrong(
					ExtensibleAbilities::class . '::register_field',
					sprintf(
						'The "%s" argument must be a slug of lowercase letters, numbers, dashes and underscores, not only numbers.',
						$key
					),
					'11.3.0'
				);
				return;
			}
		}
		if ( ! isset( self::$resources[ $args['resource'] ] ) && empty( self::$resources ) ) {
			wc_doing_it_wrong( ExtensibleAbilities::class . '::register_field', 'Register a field inside the woocommerce_extensible_abilities_init action. The resources are not registered yet.', '11.3.0' );
			return;
		}
		if ( ! isset( self::$resources[ $args['resource'] ] ) ) {
			wc_doing_it_wrong(
				ExtensibleAbilities::class . '::register_field',
				sprintf(
					'The "%s" resource is not registered.',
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
			wc_doing_it_wrong( ExtensibleAbilities::class . '::register_field', 'A field needs "get_callback" and "output_schema", "input_schema", or both.', '11.4.0' );
			return;
		}
		if ( $readable ) {
			if ( ! is_callable( $args['get_callback'] ?? null ) ) {
				wc_doing_it_wrong( ExtensibleAbilities::class . '::register_field', 'The "get_callback" argument must be callable, and a field with an "output_schema" needs it.', '11.3.0' );
				return;
			}
			if ( ! is_array( $args['output_schema'] ?? null ) || ! isset( $args['output_schema']['type'] ) ) {
				wc_doing_it_wrong( ExtensibleAbilities::class . '::register_field', 'The "output_schema" argument must be an array with a "type".', '11.4.0' );
				return;
			}
			if ( ! is_string( $args['output_schema']['type'] ) || 'null' === $args['output_schema']['type'] ) {
				wc_doing_it_wrong( ExtensibleAbilities::class . '::register_field', 'The "type" of the "output_schema" argument must be one type name other than "null". Return null to leave the field out.', '11.4.0' );
				return;
			}
		}
		if ( $writable ) {
			foreach ( $callbacks as $key => $callback ) {
				if ( ! is_callable( $callback ) ) {
					wc_doing_it_wrong( ExtensibleAbilities::class . '::register_field', sprintf( 'The "%s" argument must be callable.', $key ), '11.5.0' );
					return;
				}
			}
			if ( ! is_array( $args['input_schema'] ?? null ) || ! self::input_schema_has_type( $args['input_schema'] ) ) {
				wc_doing_it_wrong( ExtensibleAbilities::class . '::register_field', 'A field with a "validate_callback", "stage_callback" or "after_save_callback" needs an "input_schema". The "input_schema" argument must be an array with one "type" name, or with an "anyOf" where each branch has one "type" name. For a nullable field, use an "anyOf" with a {"type":"null"} branch instead of a list of types.', '11.4.0' );
				return;
			}
		}
		foreach ( array( 'output_schema', 'input_schema' ) as $key ) {
			$path = isset( $args[ $key ] ) ? self::find_nested_type_list( $args[ $key ] ) : null;
			if ( null !== $path ) {
				wc_doing_it_wrong( ExtensibleAbilities::class . '::register_field', sprintf( 'The "%1$s" argument has a list of types at "%2$s". Use an "anyOf" with a {"type":"null"} branch instead. In an output, prefer to leave the property out when it has no value.', $key, $path ), '11.4.0' );
				return;
			}
		}
		if ( isset( $args['object_types'] ) ) {
			$exact        = is_array( $args['object_types'] ) && array_key_exists( 'exact', $args['object_types'] ) ? $args['object_types']['exact'] : false;
			$object_types = is_array( $args['object_types'] ) ? array_diff_key( $args['object_types'], array( 'exact' => true ) ) : $args['object_types'];
			if ( ! is_bool( $exact ) ) {
				wc_doing_it_wrong( ExtensibleAbilities::class . '::register_field', 'The "exact" key of the "object_types" argument must be true or false.', '11.5.0' );
				return;
			}
			if ( is_array( $object_types ) && isset( $object_types['include'], $object_types['exclude'] ) ) {
				wc_doing_it_wrong( ExtensibleAbilities::class . '::register_field', 'The "object_types" argument has both "include" and "exclude". Use "include" to list the only types the field applies to, or "exclude" to list the types it does not apply to.', '11.5.0' );
				return;
			}
			$mode  = is_array( $object_types ) && 1 === count( $object_types ) ? key( $object_types ) : null;
			$types = in_array( $mode, array( 'include', 'exclude' ), true ) ? $object_types[ $mode ] : null;
			if ( ! is_array( $types ) || empty( $types ) || ! wp_is_numeric_array( $types ) || array_filter( $types, static fn( $type ) => ! is_string( $type ) ) ) {
				wc_doing_it_wrong( ExtensibleAbilities::class . '::register_field', 'The "object_types" argument must be an array with an "include" or an "exclude" list of object types, such as array( "include" => array( "simple" ) ).', '11.5.0' );
				return;
			}
			$args['object_types'] = array(
				$mode   => array_values( $types ),
				'exact' => $exact,
			);
		}
		if ( isset( self::$fields[ $args['resource'] ][ $args['namespace'] ][ $args['field'] ] ) ) {
			wc_doing_it_wrong(
				ExtensibleAbilities::class . '::register_field',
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
	 * Store a query filter. ExtensibleAbilities::register_query_filter() documents the arguments.
	 *
	 * @since 11.5.0
	 *
	 * @param array $args Filter arguments.
	 */
	public static function register_query_filter( array $args ): void {
		if ( did_action( 'woocommerce_extensible_abilities_init' ) && ! doing_action( 'woocommerce_extensible_abilities_init' ) ) {
			wc_doing_it_wrong( ExtensibleAbilities::class . '::register_query_filter', 'Register a filter inside the woocommerce_extensible_abilities_init action, before the abilities build their schemas.', '11.3.0' );
			return;
		}
		foreach ( array( 'resource', 'namespace', 'filter' ) as $key ) {
			if ( ! is_string( $args[ $key ] ?? null ) || '' === $args[ $key ] || sanitize_key( $args[ $key ] ) !== $args[ $key ] || ctype_digit( $args[ $key ] ) ) {
				wc_doing_it_wrong(
					ExtensibleAbilities::class . '::register_query_filter',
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
				ExtensibleAbilities::class . '::register_query_filter',
				sprintf(
					'The "%s" resource is not registered.',
					$args['resource']
				),
				'11.3.0'
			);
			return;
		}
		if ( ! is_array( $args['schema'] ?? null ) || ! isset( $args['schema']['type'] ) ) {
			wc_doing_it_wrong( ExtensibleAbilities::class . '::register_query_filter', 'The "schema" argument must be an array with a "type".', '11.3.0' );
			return;
		}
		if ( ! is_callable( $args['callback'] ?? null ) ) {
			wc_doing_it_wrong( ExtensibleAbilities::class . '::register_query_filter', 'The "callback" argument must be callable.', '11.3.0' );
			return;
		}
		if ( isset( self::$filters[ $args['resource'] ][ $args['namespace'] ][ $args['filter'] ] ) ) {
			wc_doing_it_wrong(
				ExtensibleAbilities::class . '::register_query_filter',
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
	 * Add the extension filters of a resource to the input schema of its list ability.
	 *
	 * @since 11.5.0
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
	 * Turn the extension filters in the input of a list ability into query clauses for its backend.
	 *
	 * @since 11.5.0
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
	 * The error of a list ability that could not apply the clauses of the extension filters in its input.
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
	 * Store a validator. ExtensibleAbilities::register_validator() documents the arguments.
	 *
	 * @since 11.5.0
	 *
	 * @param array $args Validator arguments.
	 */
	public static function register_validator( array $args ): void {
		if ( ! self::check_callback_args( $args, ExtensibleAbilities::class . '::register_validator', 'validator', '11.3.0' ) ) {
			return;
		}

		self::$validators[ $args['resource'] ][] = $args;
	}

	/**
	 * Store an after-save callback. ExtensibleAbilities::register_after_save() documents the arguments.
	 *
	 * @since 11.5.0
	 *
	 * @param array $args After-save callback arguments.
	 */
	public static function register_after_save( array $args ): void {
		if ( ! self::check_callback_args( $args, ExtensibleAbilities::class . '::register_after_save', 'after-save callback', '11.5.0' ) ) {
			return;
		}

		self::$after_save[ $args['resource'] ][] = $args;
	}

	/**
	 * Store an after-complete callback. ExtensibleAbilities::register_after_complete() documents the arguments.
	 *
	 * @since 11.5.0
	 *
	 * @param array $args After-complete callback arguments.
	 */
	public static function register_after_complete( array $args ): void {
		if ( ! self::check_callback_args( $args, ExtensibleAbilities::class . '::register_after_complete', 'after-complete callback', '11.5.0' ) ) {
			return;
		}

		self::$after_complete[ $args['resource'] ][] = $args;
	}

	/**
	 * Store a prime callback. ExtensibleAbilities::register_prime() documents the arguments.
	 *
	 * @since 11.5.0
	 *
	 * @param array $args Prime arguments.
	 */
	public static function register_prime( array $args ): void {
		if ( ! self::check_callback_args( $args, ExtensibleAbilities::class . '::register_prime', 'prime callback', '11.4.0' ) ) {
			return;
		}
		if ( in_array( $args['namespace'], array_column( self::$primes[ $args['resource'] ] ?? array(), 'namespace' ), true ) ) {
			wc_doing_it_wrong( ExtensibleAbilities::class . '::register_prime', sprintf( 'The "%1$s" namespace already has a prime callback for "%2$s". Load the data of all its fields in that one callback.', $args['namespace'], $args['resource'] ), '11.5.0' );
			return;
		}

		self::$primes[ $args['resource'] ][] = $args;
	}

	/**
	 * Let the prime callbacks of a resource load their data for a list of objects before an ability formats it.
	 *
	 * @since 11.5.0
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
				wc_doing_it_wrong( ExtensibleAbilities::class . '::register_prime', sprintf( 'The prime callback of "%1$s" for "%2$s" must return an array keyed by object ID. Return an empty array when no object has data.', $args['namespace'], $resource_name ), '11.5.0' );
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
	 * Drop the data that prime callbacks loaded, so a write never formats an object with data from before it.
	 *
	 * @since 11.5.0
	 */
	public static function forget_primed(): void {
		self::$primed = array();
	}

	/**
	 * Log an error from an extension callback to the `extensible-abilities` source.
	 *
	 * @since 11.5.0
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
			wc_doing_it_wrong( $method, sprintf( 'The "%s" resource is not registered.', $args['resource'] ), $version );
			return false;
		}
		return true;
	}

	/**
	 * Add the extension field values of an object to its formatted output.
	 *
	 * @since 11.5.0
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
			$primed->offsetUnset( $subject );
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
	 * @since 11.5.0
	 *
	 * @param array<string, mixed> $args    Field arguments from `register_field()`.
	 * @param mixed                $subject The object.
	 * @return bool
	 */
	public static function field_applies_to( array $args, $subject ): bool {
		if ( empty( $args['object_types'] ) ) {
			return true;
		}
		$types = array( self::get_object_type( $subject, $args['resource'] ) );
		if ( empty( $args['object_types']['exact'] ) ) {
			$types = array_merge( $types, self::get_parent_types( $subject, $args['resource'] ) );
		}
		return self::object_types_match( $args, $types );
	}

	/**
	 * Whether a field applies to an object type, from the `object_types` of the field.
	 *
	 * @since 11.5.0
	 *
	 * @param array<string, mixed> $args        Field arguments from `register_field()`.
	 * @param string               $object_type Object type, as the `object_type_callback` of the resource returns it.
	 * @return bool
	 */
	public static function field_applies_to_type( array $args, string $object_type ): bool {
		return empty( $args['object_types'] ) || self::object_types_match( $args, array( $object_type ) );
	}

	/**
	 * Whether any of the types is in the `include` list of a field, or none is in its `exclude` list.
	 *
	 * @param array<string, mixed> $args  Field arguments from `register_field()`, with `object_types`.
	 * @param string[]             $types Types of one object.
	 * @return bool
	 */
	private static function object_types_match( array $args, array $types ): bool {
		if ( isset( $args['object_types']['exclude'] ) ) {
			return empty( array_intersect( $types, $args['object_types']['exclude'] ) );
		}
		return ! empty( array_intersect( $types, $args['object_types']['include'] ) );
	}

	/**
	 * The other types an object counts as, from the `parent_types_callback` of its resource. Empty when the
	 * resource has no such callback.
	 *
	 * @param mixed  $subject       The object.
	 * @param string $resource_name Resource of the object.
	 * @return string[]
	 */
	private static function get_parent_types( $subject, string $resource_name ): array {
		$callback = self::get_registered_resource( $resource_name )['parent_types_callback'] ?? null;
		$parents  = null === $callback ? array() : call_user_func( $callback, $subject );
		return is_array( $parents ) ? array_filter( $parents, 'is_string' ) : array();
	}

	/**
	 * The sentence that tells a client which object types a field applies to. Empty for a field without `object_types`.
	 *
	 * @since 11.5.0
	 *
	 * @param array<string, mixed> $args Field arguments from `register_field()`.
	 * @return string
	 */
	public static function describe_object_types( array $args ): string {
		if ( isset( $args['object_types']['exclude'] ) ) {
			/* translators: %s: Comma-separated list of object types. */
			return sprintf( __( 'Applies to every type except: %s.', 'woocommerce' ), implode( ', ', $args['object_types']['exclude'] ) );
		}
		if ( isset( $args['object_types']['include'] ) ) {
			/* translators: %s: Comma-separated list of object types. */
			return sprintf( __( 'Applies to: %s.', 'woocommerce' ), implode( ', ', $args['object_types']['include'] ) );
		}
		return '';
	}

	/**
	 * The type of an object, which the `object_types` of a field are compared with.
	 *
	 * @since 11.5.0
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
	 * Drop the caches of an object, so a read after a rolled back write does not see the rolled back rows.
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
	 * The ID of an object of a resource.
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
			throw new \LogicException( esc_html( sprintf( 'The "%s" resource is not registered. Call ExtensibleAbilitiesRuntime::register_resource() first.', $resource_name ) ) );
		}
		return self::$resources[ $resource_name ];
	}

	/**
	 * Add the extension fields of a resource to the output schema of an ability.
	 *
	 * @since 11.5.0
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
	 * The schema of the `extensions` input of an ability that writes a resource.
	 *
	 * @since 11.5.0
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
	 * @since 11.5.0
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
	 * @since 11.5.0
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
	 * @since 11.5.0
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
	 * @since 11.5.0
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
	 * @since 11.5.0
	 *
	 * @param string $resource_name Resource.
	 * @return array<int, array<string, mixed>>
	 */
	public static function get_after_complete( string $resource_name ): array {
		return self::$after_complete[ $resource_name ] ?? array();
	}

	/**
	 * Turn an error that came after the save into one that says the change is saved, so a client does not send it again.
	 *
	 * @since 11.5.0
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
		wc_doing_it_wrong( ExtensibleAbilities::class . '::register_field', $message, '11.4.0' );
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
		wc_doing_it_wrong( ExtensibleAbilities::class . '::register_field', $message . ' ' . $exception->getMessage(), '11.3.0' );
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
