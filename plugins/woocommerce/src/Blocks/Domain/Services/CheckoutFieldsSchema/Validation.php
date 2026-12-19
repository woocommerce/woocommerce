<?php
declare( strict_types = 1);

namespace Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFieldsSchema;

use Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFieldsSchema\DocumentObject;
use Automattic\WooCommerce\Internal\Checkout\DateFormatLimitParser;
use Automattic\WooCommerce\Internal\Checkout\JavaScriptPattern;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Errors\ValidationError;
use Opis\JsonSchema\Parsers\DefaultVocabulary;
use Opis\JsonSchema\Parsers\SchemaParser;
use Opis\JsonSchema\SchemaLoader;
use Opis\JsonSchema\{
	Helper,
	Validator
};
use WP_Error;

/**
 * Service class validating checkout field schema.
 */
class Validation {
	/**
	 * Meta schema.
	 *
	 * @var string
	 */
	private static $meta_schema_json = '';

	/**
	 * Date comparison keywords shared with ajv-formats.
	 */
	private const FORMAT_LIMIT_KEYWORDS = [
		'formatMinimum',
		'formatMaximum',
		'formatExclusiveMinimum',
		'formatExclusiveMaximum',
	];

	/**
	 * Keywords that may hold a `$data` reference instead of a literal value, because
	 * the base document schema we have doesn't include those.
	 */
	private const DATA_REF_KEYWORDS = [
		'multipleOf',
		'maximum',
		'exclusiveMaximum',
		'minimum',
		'exclusiveMinimum',
		'maxLength',
		'minLength',
		'pattern',
		'maxItems',
		'minItems',
		'uniqueItems',
		'maxProperties',
		'minProperties',
		'required',
		'enum',
		'format',
	];

	/**
	 * Prefix added to messages taken from `errorMessage`, so they can be told apart from
	 * Opis' default messages whatever their text. A private-use character, so it can't
	 * clash with a real message.
	 */
	private const CUSTOM_MESSAGE_MARKER = "\u{E000}";

	/**
	 * `errorMessage` keys whose value maps property names to messages, as in `ajv-errors`.
	 */
	private const PROPERTY_MESSAGE_KEYWORDS = [
		'properties',
		'required',
		'dependencies',
	];

	/**
	 * Keywords whose value is a list or map of subschemas.
	 */
	private const SUBSCHEMA_COLLECTION_KEYWORDS = [
		'properties',
		'patternProperties',
		'definitions',
		'$defs',
		'dependencies',
		'allOf',
		'anyOf',
		'oneOf',
	];

	/**
	 * Keywords whose value is a single subschema.
	 */
	private const SUBSCHEMA_KEYWORDS = [
		'items',
		'additionalItems',
		'additionalProperties',
		'contains',
		'propertyNames',
		'not',
		'if',
		'then',
		'else',
	];

	/**
	 * Get the field schema with context.
	 *
	 * @param string $field_id The field ID.
	 * @param array  $field_schema The field schema.
	 * @param string $context The context.
	 * @return array
	 */
	public static function get_field_schema_with_context( $field_id, $field_schema, $context ) {
		$primary_key   = 'checkout';
		$secondary_key = 'additional_fields';
		switch ( $context ) {
			case 'billing_address':
			case 'shipping_address':
				$primary_key   = 'customer';
				$secondary_key = $context;
				break;
			case 'contact':
				$primary_key   = 'customer';
				$secondary_key = 'additional_fields';
				break;
		}
		return [
			$primary_key => [
				'properties' => [
					$secondary_key => [
						'properties' => [
							$field_id => $field_schema,
						],
					],
				],
			],
		];
	}

	/**
	 * Check if the schema is unwrapped (has cart, checkout, customer, as top level keys).
	 *
	 * @param array $schema The schema to check.
	 * @return bool
	 */
	private static function schema_is_unwrapped( $schema ) {
		return isset( $schema['cart'] ) || isset( $schema['checkout'] ) || isset( $schema['customer'] );
	}

	/**
	 * Validate the field rules.
	 *
	 * When the failing rule defines an `errorMessage`, the returned error carries that
	 * message and `has_custom_message` is set in its data.
	 *
	 * @param DocumentObject $document_object The document object to validate.
	 * @param array          $rules The rules to validate against.
	 * @return bool|WP_Error
	 */
	public static function validate_document_object( DocumentObject $document_object, $rules ) {
		if ( self::schema_is_unwrapped( $rules ) ) {
			$rules = [
				'$schema'    => 'http://json-schema.org/draft-07/schema#',
				'type'       => 'object',
				'properties' => $rules,
			];
		} else {
			if ( ! isset( $rules['$schema'] ) ) {
				$rules['$schema'] = 'http://json-schema.org/draft-07/schema#';
			}
			if ( ! isset( $rules['type'] ) ) {
				$rules['type'] = 'object';
			}
		}

		try {
			$vocabulary = new DefaultVocabulary();
			foreach ( self::FORMAT_LIMIT_KEYWORDS as $keyword ) {
				$vocabulary->appendKeyword( new DateFormatLimitParser( $keyword ) );
			}
			$validator = new Validator( new SchemaLoader( new SchemaParser( [], [], $vocabulary ) ) );
			$result    = $validator->validate(
				Helper::toJSON( $document_object->get_data() ),
				Helper::toJSON( self::use_opis_error_keyword( $rules ) )
			);

			if ( ! $result->hasError() ) {
				return true;
			}

			$custom_message = self::get_custom_error_message( $result->error() );
		} catch ( \Exception $e ) {
			return new WP_Error( 'woocommerce_rest_checkout_validation_failed', __( 'Validation failed.', 'woocommerce' ) );
		}

		if ( null !== $custom_message ) {
			return new WP_Error( 'woocommerce_rest_checkout_invalid_field', $custom_message, array( 'has_custom_message' => true ) );
		}

		// Return generic error message.
		return new WP_Error( 'woocommerce_rest_checkout_invalid_field', __( 'Invalid field.', 'woocommerce' ) );
	}

	/**
	 * Checks whether rules use the Opis `$error` keyword, which the browser does not support.
	 *
	 * @internal For exclusive usage of WooCommerce core, backwards compatibility not guaranteed.
	 *
	 * @since n.e.x.t
	 *
	 * @param mixed $rules The rules to check.
	 * @return bool True if any (sub)schema defines `$error`.
	 */
	public static function uses_opis_error_keyword( $rules ): bool {
		if ( ! is_array( $rules ) ) {
			return false;
		}

		if ( self::schema_is_unwrapped( $rules ) ) {
			$rules = [ 'properties' => $rules ];
		}

		$found = false;
		self::map_schemas(
			$rules,
			static function ( array $schema ) use ( &$found ): array {
				$found = $found || array_key_exists( '$error', $schema );
				return $schema;
			}
		);

		return $found;
	}

	/**
	 * Swaps AJV's `errorMessage` keyword for its Opis equivalent, `$error`.
	 *
	 * The browser validates with AJV and the server with Opis, so a message written
	 * once as `errorMessage` is used by both. A `$error` already in the rules is
	 * dropped because the browser ignores it, which would leave the two out of step.
	 *
	 * @param array $rules The rules to convert.
	 * @return array The rules Opis should validate with.
	 */
	private static function use_opis_error_keyword( array $rules ): array {
		return self::map_schemas(
			$rules,
			static function ( array $schema ): array {
				unset( $schema['$error'] );

				if ( array_key_exists( 'errorMessage', $schema ) ) {
					$message = self::to_opis_error( $schema['errorMessage'] );
					unset( $schema['errorMessage'] );

					if ( null !== $message ) {
						$schema['$error'] = $message;
					}
				}

				return $schema;
			}
		);
	}

	/**
	 * Converts an `errorMessage` value to the shape Opis expects for `$error`.
	 *
	 * Both accept a single message or messages keyed by keyword, and, for `properties`,
	 * `required` and `dependencies`, messages keyed by property name. They differ only in
	 * the fallback key: `_` in AJV, `*` in Opis. Any other shape is ignored, so only
	 * strings ever reach Opis as messages. Each message is marked as custom.
	 *
	 * @param mixed $message The `errorMessage` value.
	 * @return string|array|null The `$error` value, or null if there is nothing usable.
	 */
	private static function to_opis_error( $message ) {
		if ( is_string( $message ) ) {
			return self::CUSTOM_MESSAGE_MARKER . $message;
		}

		if ( ! is_array( $message ) || empty( $message ) || array_is_list( $message ) ) {
			return null;
		}

		$converted = [];
		foreach ( $message as $key => $value ) {
			if ( is_string( $value ) ) {
				$converted[ '_' === $key ? '*' : $key ] = self::CUSTOM_MESSAGE_MARKER . $value;
			} elseif ( in_array( $key, self::PROPERTY_MESSAGE_KEYWORDS, true ) && is_array( $value ) ) {
				$property_messages = array_map(
					static fn( string $property_message ): string => self::CUSTOM_MESSAGE_MARKER . $property_message,
					array_filter( $value, 'is_string' )
				);

				if ( $property_messages ) {
					$converted[ $key ] = $property_messages;
				}
			}
		}

		return $converted ? $converted : null;
	}

	/**
	 * Applies a callback to a schema and every subschema nested in it.
	 *
	 * @param array    $schema   The schema.
	 * @param callable $callback Receives each schema array and returns its replacement.
	 * @return array The updated schema.
	 */
	private static function map_schemas( array $schema, callable $callback ): array {
		$schema = $callback( $schema );

		foreach ( $schema as $keyword => $value ) {
			if ( ! is_array( $value ) ) {
				continue;
			}

			if (
				in_array( $keyword, self::SUBSCHEMA_COLLECTION_KEYWORDS, true ) ||
				( 'items' === $keyword && array_is_list( $value ) )
			) {
				foreach ( $value as $key => $subschema ) {
					if ( is_array( $subschema ) && ! array_is_list( $subschema ) ) {
						$schema[ $keyword ][ $key ] = self::map_schemas( $subschema, $callback );
					}
				}
			} elseif ( in_array( $keyword, self::SUBSCHEMA_KEYWORDS, true ) ) {
				$schema[ $keyword ] = self::map_schemas( $value, $callback );
			}
		}

		return $schema;
	}

	/**
	 * Returns the message a failing rule defined for itself, if any.
	 *
	 * Custom messages are recognised by their marker rather than by comparing their text
	 * with Opis' defaults, so a message that happens to match a default is still used.
	 * If the messages can't be read, null is returned so the field keeps the generic error.
	 *
	 * @param ValidationError $error The validation error.
	 * @return string|null The message, or null if the rules only produced default messages.
	 */
	private static function get_custom_error_message( ValidationError $error ): ?string {
		$formatter = new ErrorFormatter();
		$marker    = self::CUSTOM_MESSAGE_MARKER;

		try {
			$custom = $formatter->format(
				$error,
				true,
				// The message is returned as written: AJV doesn't fill Opis' {placeholders}, so the server shouldn't either.
				static fn( ValidationError $e, $message = null ): ?string => is_string( $message ) && 0 === strpos( $message, $marker )
					? substr( $message, strlen( $marker ) )
					: null
			);
		} catch ( \Throwable $e ) {
			return null;
		}

		foreach ( $custom as $path_messages ) {
			foreach ( $path_messages as $message ) {
				if ( null !== $message ) {
					return $message;
				}
			}
		}

		return null;
	}

	/**
	 * Check if the fields have defined schema.
	 *
	 * @param array $fields The fields.
	 * @return bool
	 */
	public static function has_field_schema( $fields ) {
		$return = false;

		foreach ( $fields as $field ) {
			if (
				( ! empty( $field['validation'] ) && is_array( $field['validation'] ) ) ||
				( ! empty( $field['required'] ) && is_array( $field['required'] ) ) ||
				( ! empty( $field['hidden'] ) && is_array( $field['hidden'] ) )
			) {
				$return = true;
				break;
			}
		}

		return $return;
	}

	/**
	 * Validate meta schema for field rules.
	 *
	 * @param mixed $rules The rules to validate.
	 * @return bool|WP_Error True if the field options are valid, a WP_Error otherwise.
	 */
	public static function is_valid_schema( $rules ) {
		if ( ! is_array( $rules ) ) {
			return new WP_Error( 'woocommerce_rest_checkout_invalid_field_schema', 'Rules must be defined as an array.' );
		}

		if ( empty( $rules ) ) {
			return true;
		}

		if ( self::schema_is_unwrapped( $rules ) ) {
			$rules = [
				'type'       => 'object',
				'properties' => $rules,
			];
		}

		if ( empty( self::$meta_schema_json ) ) {
			self::$meta_schema_json = self::build_meta_schema();
		}

		$validator = new Validator();
		$result    = $validator->validate(
			Helper::toJSON(
				[
					'$schema'    => 'http://json-schema.org/draft-07/schema#',
					'type'       => 'object',
					'properties' => [
						'test' => $rules,
					],
					'required'   => [ 'test' ],
				]
			),
			self::$meta_schema_json
		);

		$error = $result->error();
		if ( null !== $error ) {
			return new WP_Error( 'woocommerce_rest_checkout_invalid_field_schema', self::format_schema_error( $error ) );
		}

		return true;
	}

	/**
	 * Reports the first `pattern` value or `patternProperties` key the browser cannot compile.
	 *
	 * This check is separate from meta-schema validation so PHP-valid rules can
	 * remain registered and enforced on the server.
	 *
	 * @internal For exclusive usage of WooCommerce core, backwards compatibility not guaranteed.
	 *
	 * @since 11.4.0
	 *
	 * @param mixed  $rules The rules to walk.
	 * @param string $path  The path to the rules, for the error message.
	 * @return WP_Error|null An error describing the pattern, or null when every pattern is usable.
	 */
	public static function find_unsupported_pattern( $rules, string $path = '' ) {
		if ( ! is_array( $rules ) ) {
			return null;
		}

		if ( '' === $path && self::schema_is_unwrapped( $rules ) ) {
			$rules = [
				'type'       => 'object',
				'properties' => $rules,
			];
		}

		foreach ( $rules as $keyword => $value ) {
			$child_path = $path . '/' . $keyword;
			$patterns   = [];

			if ( 'pattern' === $keyword && is_string( $value ) ) {
				$patterns[] = $value;
			} elseif ( 'patternProperties' === $keyword && is_array( $value ) ) {
				$patterns = array_map( 'strval', array_keys( $value ) );
			}

			foreach ( $patterns as $pattern ) {
				$unsupported = JavaScriptPattern::find_unsupported_construct( $pattern );

				if ( null !== $unsupported ) {
					return new WP_Error(
						'woocommerce_rest_checkout_invalid_field_schema',
						sprintf(
							'At "%s": The pattern "%s" is not a valid JavaScript regular expression, %s. Patterns are compiled in the browser with the JavaScript `u` flag, so they must be valid ECMA-262.',
							rawurldecode( $child_path ),
							$pattern,
							$unsupported
						)
					);
				}
			}

			if ( ! is_array( $value ) ) {
				continue;
			}

			// Only schema keywords contain rules; const, enum and annotations hold data.
			$subschemas = [];
			if (
				in_array( $keyword, self::SUBSCHEMA_COLLECTION_KEYWORDS, true ) ||
				( 'items' === $keyword && isset( $value[0] ) )
			) {
				foreach ( $value as $key => $subschema ) {
					$subschemas[ $child_path . '/' . $key ] = $subschema;
				}
			} elseif ( in_array( $keyword, self::SUBSCHEMA_KEYWORDS, true ) ) {
				$subschemas[ $child_path ] = $value;
			}

			foreach ( $subschemas as $subschema_path => $subschema ) {
				$nested = self::find_unsupported_pattern( $subschema, $subschema_path );

				if ( null !== $nested ) {
					return $nested;
				}
			}
		}

		return null;
	}

	/**
	 * Describes schema errors at the failing keyword instead of the outer schema wrapper.
	 *
	 * @param ValidationError $error The schema validation error.
	 * @return string The error paths and messages.
	 */
	private static function format_schema_error( ValidationError $error ): string {
		$formatter = new ErrorFormatter();
		$errors    = $formatter->format(
			$error,
			true,
			static function ( ValidationError $error ) use ( $formatter ): string {
				if ( 'const' === $error->keyword() ) {
					return sprintf( 'The value must be %s', wp_json_encode( $error->args()['const'] ) );
				}
				$schema = $error->schema()->info()->data();
				if ( 'enum' === $error->keyword() && is_object( $schema ) && isset( $schema->enum ) ) {
					return sprintf( 'The value must be one of: %s', implode( ', ', array_map( 'wp_json_encode', $schema->enum ) ) );
				}
				return $formatter->formatErrorMessage( $error );
			}
		);
		$messages  = [];
		foreach ( $errors as $path => $details ) {
			// The properties/test prefix belongs to our meta-schema check, not the supplied rule.
			$path       = rawurldecode( preg_replace( '#^/properties/test(?=/|$)#', '', $path ) ?? $path );
			$messages[] = sprintf( 'At "%s": %s.', $path ? $path : '/', implode( '; ', $details ) );
		}

		return implode( ' ', $messages );
	}

	/**
	 * Adds $data references and date comparisons to the draft-07 meta schema.
	 *
	 * @return string The meta schema as JSON.
	 */
	private static function build_meta_schema(): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$draft_07    = (string) file_get_contents( __DIR__ . '/json-schema-draft-07.json' );
		$meta_schema = json_decode( $draft_07, true );

		// Fall back to the pristine meta schema rather than none at all, so rules are still checked.
		if ( ! is_array( $meta_schema ) ) {
			return $draft_07;
		}

		$meta_schema['definitions']['dataRef'] = [
			'type'                 => 'object',
			'required'             => [ '$data' ],
			'properties'           => [
				'$data' => [
					'type'  => 'string',
					'anyOf' => [
						[ 'format' => 'json-pointer' ],
						[ 'format' => 'relative-json-pointer' ],
					],
				],
			],
			'additionalProperties' => false,
		];

		foreach ( self::DATA_REF_KEYWORDS as $keyword ) {
			$meta_schema['properties'][ $keyword ] = [
				'anyOf' => [
					$meta_schema['properties'][ $keyword ],
					[ '$ref' => '#/definitions/dataRef' ],
				],
			];
		}

		foreach ( self::FORMAT_LIMIT_KEYWORDS as $keyword ) {
			$meta_schema['properties'][ $keyword ]   = [
				'anyOf' => [
					[
						'type'   => 'string',
						'format' => 'date',
					],
					[ '$ref' => '#/definitions/dataRef' ],
				],
			];
			$meta_schema['dependencies'][ $keyword ] = [
				'required'   => [ 'format' ],
				'properties' => [ 'format' => [ 'const' => 'date' ] ],
			];
		}

		$widened = wp_json_encode( $meta_schema );

		return is_string( $widened ) ? $widened : $draft_07;
	}
}
