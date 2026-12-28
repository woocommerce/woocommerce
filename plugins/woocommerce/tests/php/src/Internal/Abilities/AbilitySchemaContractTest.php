<?php
/**
 * Tests that the registered abilities follow the shared schema and annotation contract.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Internal\Abilities;

/**
 * Checks the registered schemas and annotations of every WooCommerce ability, without running any of them.
 */
class AbilitySchemaContractTest extends \WC_Unit_Test_Case {

	/**
	 * Values in each format that a write input must accept when the query returns that format.
	 */
	private const FORMAT_SAMPLES = array(
		'date-time' => '2026-01-02T03:04:05+01:00',
		'uri'       => 'https://example.com/a',
		'email'     => 'ana@example.com',
	);

	/**
	 * Create and update abilities that have no query to compare with, and why.
	 */
	private const WRITES_WITHOUT_QUERY = array(
		'woocommerce/shipping-zone-method-create' => 'Methods are nested in shipping-zones-query and their settings are free-form.',
		'woocommerce/shipping-zone-method-update' => 'Methods are nested in shipping-zones-query and their settings are free-form.',
	);

	/**
	 * One row for each registered WooCommerce ability.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function provider_abilities(): array {
		$rows = array();
		foreach ( self::get_ability_names() as $name ) {
			$rows[ $name ] = array( $name );
		}
		return $rows;
	}

	/**
	 * One row for each create or update ability that has a query for the same resource.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public function provider_write_query_pairs(): array {
		$names = self::get_ability_names();
		$rows  = array();
		foreach ( $names as $name ) {
			$query = self::find_query( $name, $names );
			if ( null !== $query ) {
				$rows[ $name ] = array( $name, $query );
			}
		}
		return $rows;
	}

	/**
	 * @testdox Should pair every create and update ability with a query, unless it is listed as a write without one.
	 */
	public function test_writes_have_a_query(): void {
		$names = self::get_ability_names();
		$this->assertContains( 'woocommerce/products-query', $names, 'The Core abilities should be registered, or every case passes without checking anything.' );

		$violations = array();
		foreach ( $names as $name ) {
			if ( preg_match( '/-(create|update)$/', $name ) && null === self::find_query( $name, $names ) && ! isset( self::WRITES_WITHOUT_QUERY[ $name ] ) ) {
				$violations[ $name ] = 'has no query to compare its input with';
			}
		}
		foreach ( array_keys( self::WRITES_WITHOUT_QUERY ) as $name ) {
			if ( ! in_array( $name, $names, true ) ) {
				$violations[ $name ] = 'is listed as a write without a query but is not registered';
			} elseif ( null !== self::find_query( $name, $names ) ) {
				$violations[ $name ] = 'is listed as a write without a query but has one';
			}
		}

		$lines = array();
		foreach ( $violations as $name => $violation ) {
			$lines[] = "{$name} {$violation}";
		}
		$this->assertSame( array(), $violations, "Add a query for each write, or list the write in WRITES_WITHOUT_QUERY with a reason.\n" . implode( "\n", $lines ) );
	}

	/**
	 * @testdox Should set readonly, destructive and idempotent to booleans on $ability_name.
	 * @dataProvider provider_abilities
	 *
	 * @param string $ability_name Ability to check.
	 */
	public function test_annotations_are_explicit( string $ability_name ): void {
		$annotations = self::get_ability( $ability_name )->get_meta()['annotations'] ?? array();
		$violations  = array();
		foreach ( array( 'readonly', 'destructive', 'idempotent' ) as $key ) {
			if ( ! is_bool( $annotations[ $key ] ?? null ) ) {
				$violations[ "annotations.{$key}" ] = 'is not a boolean';
			}
		}

		$this->assert_rule( $ability_name, $violations, 'MCP clients treat a missing destructive annotation as true.' );
	}

	/**
	 * @testdox Should mark $ability_name both destructive and idempotent only when it is a delete.
	 * @dataProvider provider_abilities
	 *
	 * @param string $ability_name Ability to check.
	 */
	public function test_only_deletes_are_destructive_and_idempotent( string $ability_name ): void {
		$annotations = self::get_ability( $ability_name )->get_meta()['annotations'] ?? array();
		$violations  = array();
		if ( true === ( $annotations['destructive'] ?? null ) && true === ( $annotations['idempotent'] ?? null ) && ! str_ends_with( $ability_name, '-delete' ) ) {
			$violations['annotations'] = 'are destructive and idempotent on an ability that is not a delete';
		}

		$this->assert_rule( $ability_name, $violations, 'The REST run endpoint then expects DELETE instead of POST.' );
	}

	/**
	 * @testdox Should give $ability_name an include input and a total output when it queries a list.
	 * @dataProvider provider_abilities
	 *
	 * @param string $ability_name Ability to check.
	 */
	public function test_list_queries_have_include_and_total( string $ability_name ): void {
		$ability    = self::get_ability( $ability_name );
		$violations = array();
		if ( str_ends_with( $ability_name, '-query' ) && null !== self::get_list_key( (array) $ability->get_output_schema() ) ) {
			if ( ! isset( $ability->get_input_schema()['properties']['include'] ) ) {
				$violations['input.include'] = 'is missing';
			}
			if ( ! isset( $ability->get_output_schema()['properties']['total'] ) ) {
				$violations['output.total'] = 'is missing';
			}
		}

		$this->assert_rule( $ability_name, $violations, 'Give a query that returns a list an include input and a total output.' );
	}

	/**
	 * @testdox Should refuse an empty include in $ability_name when it queries a list.
	 * @dataProvider provider_abilities
	 *
	 * @param string $ability_name Ability to check.
	 */
	public function test_list_queries_refuse_an_empty_include( string $ability_name ): void {
		$include    = self::get_ability( $ability_name )->get_input_schema()['properties']['include'] ?? null;
		$violations = array();
		if ( str_ends_with( $ability_name, '-query' ) && is_array( $include ) && 1 !== ( $include['minItems'] ?? null ) ) {
			$violations['input.include.minItems'] = 'is not 1';
		}

		$this->assert_rule( $ability_name, $violations, 'An empty include would read as every item to one caller and as none to another.' );
	}

	/**
	 * @testdox Should declare no nullable output type and a format or pattern on every date output of $ability_name.
	 * @dataProvider provider_abilities
	 *
	 * @param string $ability_name Ability to check.
	 */
	public function test_output_types_are_not_nullable_and_dates_have_a_format( string $ability_name ): void {
		$violations = array();
		self::walk_schema(
			(array) self::get_ability( $ability_name )->get_output_schema(),
			'output',
			static function ( array $schema, string $path, ?string $name ) use ( &$violations ): void {
				$types = self::get_types( $schema );
				if ( in_array( 'null', $types, true ) ) {
					$violations[ $path ] = 'allows null';
				}
				if ( null !== $name && in_array( 'string', $types, true ) && preg_match( '/^date_|_date$|_at$|_day$/', $name ) && ! preg_match( '/_format$/', $name ) && ! isset( $schema['format'] ) && ! isset( $schema['pattern'] ) ) {
					$violations[ $path ] = 'is a date without a format';
				}
			}
		);

		$this->assert_rule( $ability_name, $violations, 'Omit a missing value instead of returning null, and declare a format, such as date-time, or a pattern on dates.' );
	}

	/**
	 * @testdox Should accept in $write_name every scalar value $query_name returns for the same field.
	 * @dataProvider provider_write_query_pairs
	 *
	 * @param string $write_name Create or update ability to check.
	 * @param string $query_name Query of the same resource.
	 */
	public function test_write_accepts_what_its_query_returns( string $write_name, string $query_name ): void {
		$output = (array) self::get_ability( $query_name )->get_output_schema();
		$key    = self::get_list_key( $output );
		$this->assertNotNull( $key, "{$query_name} returns no list to compare {$write_name} with." );

		$input      = (array) self::get_ability( $write_name )->get_input_schema();
		$path       = 'input';
		$input_list = $input['properties'][ $key ] ?? null;
		if ( is_array( $input_list ) && in_array( 'array', self::get_types( $input_list ), true ) && is_array( $input_list['items'] ?? null ) ) {
			$input = $input_list['items'];
			$path  = "input.{$key}[]";
		}

		$violations = array();
		self::compare_round_trip( (array) ( $output['properties'][ $key ]['items'] ?? array() ), $input, $path, $violations );

		$this->assert_rule( $write_name, $violations, "Accept in a write every value {$query_name} returns, in the same format." );
	}

	/**
	 * Fails with every violation of the rule, one per line.
	 *
	 * @param string                $ability_name Ability checked.
	 * @param array<string, string> $violations   What breaks the rule, by path.
	 * @param string                $rule         The rule, for the failure message.
	 */
	private function assert_rule( string $ability_name, array $violations, string $rule ): void {
		$lines = array();
		foreach ( $violations as $path => $violation ) {
			$lines[] = "{$path} {$violation}";
		}
		$this->assertSame( array(), $violations, "{$rule} Fix {$ability_name}.\n" . implode( "\n", $lines ) );
	}

	/**
	 * Registered ability names in the woocommerce namespace.
	 *
	 * @return string[]
	 */
	private static function get_ability_names(): array {
		$names = array();
		foreach ( wp_get_abilities() as $ability ) {
			if ( 0 === strpos( $ability->get_name(), 'woocommerce/' ) ) {
				$names[] = $ability->get_name();
			}
		}
		sort( $names );
		return $names;
	}

	/**
	 * The query of the resource a create or update ability writes, by its plural or singular name.
	 *
	 * @param string   $write_name Ability name, which is not a write when it does not end in -create or -update.
	 * @param string[] $names      Registered ability names.
	 * @return string|null
	 */
	private static function find_query( string $write_name, array $names ): ?string {
		if ( ! preg_match( '/^(.+)-(create|update)$/', $write_name, $matches ) ) {
			return null;
		}
		foreach ( array( $matches[1] . 's-query', $matches[1] . 'es-query', $matches[1] . '-query' ) as $query ) {
			if ( in_array( $query, $names, true ) ) {
				return $query;
			}
		}
		return null;
	}

	/**
	 * A registered ability; the providers list only registered names.
	 *
	 * @param string $name Ability name.
	 * @return \WP_Ability
	 * @throws \UnexpectedValueException When the ability is not registered.
	 */
	private static function get_ability( string $name ): \WP_Ability {
		$ability = wp_get_ability( $name );
		if ( null === $ability ) {
			throw new \UnexpectedValueException( esc_html( $name ) . ' is not registered.' );
		}
		return $ability;
	}

	/**
	 * Key of the first top-level list property of an output schema that holds objects.
	 *
	 * @param array $schema Output schema.
	 * @return string|null
	 */
	private static function get_list_key( array $schema ): ?string {
		foreach ( (array) ( $schema['properties'] ?? array() ) as $key => $property ) {
			if ( is_array( $property ) && in_array( 'array', self::get_types( $property ), true ) && in_array( 'object', self::get_types( (array) ( $property['items'] ?? array() ) ), true ) ) {
				return (string) $key;
			}
		}
		return null;
	}

	/**
	 * Types a schema allows; a type can be a string or a list of strings.
	 *
	 * @param array $schema Schema of one value.
	 * @return string[]
	 */
	private static function get_types( array $schema ): array {
		return array_values( array_filter( (array) ( $schema['type'] ?? array() ), 'is_string' ) );
	}

	/**
	 * Calls the visitor on a schema and on every schema nested in it.
	 *
	 * @param array       $schema  Schema to walk.
	 * @param string      $path    Path of the schema, in the form input.line_items[].name.
	 * @param callable    $visitor Called with the schema, its path and its property name, or null when it is not a property.
	 * @param string|null $name    Property name of the schema.
	 */
	private static function walk_schema( array $schema, string $path, callable $visitor, ?string $name = null ): void {
		$visitor( $schema, $path, $name );
		foreach ( (array) ( $schema['properties'] ?? array() ) as $key => $property ) {
			if ( is_array( $property ) ) {
				self::walk_schema( $property, "{$path}.{$key}", $visitor, (string) $key );
			}
		}
		if ( isset( $schema['items'] ) && is_array( $schema['items'] ) ) {
			self::walk_schema( $schema['items'], "{$path}[]", $visitor );
		}
		if ( isset( $schema['additionalProperties'] ) && is_array( $schema['additionalProperties'] ) ) {
			self::walk_schema( $schema['additionalProperties'], "{$path}.*", $visitor );
		}
		foreach ( array( 'anyOf', 'oneOf', 'allOf' ) as $keyword ) {
			foreach ( (array) ( $schema[ $keyword ] ?? array() ) as $index => $branch ) {
				if ( is_array( $branch ) ) {
					self::walk_schema( $branch, "{$path}<{$keyword}:{$index}>", $visitor, $name );
				}
			}
		}
	}

	/**
	 * Records each field the query returns that the write input has under the same name but would reject.
	 *
	 * @param array                 $output     Schema of the value the query returns.
	 * @param array                 $input      Schema of the value the write accepts.
	 * @param string                $path       Path of the input value.
	 * @param array<string, string> $violations Collected violations, by path.
	 */
	private static function compare_round_trip( array $output, array $input, string $path, array &$violations ): void {
		foreach ( (array) ( $output['properties'] ?? array() ) as $key => $output_property ) {
			$input_property = $input['properties'][ $key ] ?? null;
			if ( is_array( $output_property ) && is_array( $input_property ) ) {
				self::compare_value( $output_property, $input_property, "{$path}.{$key}", $violations );
			}
		}
	}

	/**
	 * Records why the input schema would reject a scalar value the output schema allows.
	 * Scalar unions are compared by their types only, since a list or an object can go to a separate field, such as values.
	 * An object is compared property by property with the input object alternatives that declare each property.
	 * An object the input takes as an ID, such as a term or an image, is left out by design.
	 * Enum values are not compared, because outputs report internal states, such as trash or auto-draft, and extension types that writes don't take.
	 *
	 * @param array                 $output     Schema of the returned value.
	 * @param array                 $input      Schema of the accepted value.
	 * @param string                $path       Path of the input value.
	 * @param array<string, string> $violations Collected violations, by path.
	 */
	private static function compare_value( array $output, array $input, string $path, array &$violations ): void {
		if ( isset( $input['anyOf'] ) || isset( $input['oneOf'] ) || isset( $output['anyOf'] ) || isset( $output['oneOf'] ) ) {
			if ( ! isset( $output['anyOf'] ) && ! isset( $output['oneOf'] ) && in_array( 'object', self::get_types( $output ), true ) ) {
				self::compare_object_alternatives( $output, $input, $path, $violations );
			} else {
				self::compare_scalar_alternatives( $output, $input, $path, $violations );
			}
			return;
		}
		$input_types  = self::get_types( $input );
		$output_types = array_diff( self::get_types( $output ), array( 'null' ) );
		if ( in_array( 'object', $output_types, true ) ) {
			if ( array() === $input_types || in_array( 'object', $input_types, true ) ) {
				self::compare_round_trip( $output, $input, $path, $violations );
			}
			return;
		}
		if ( in_array( 'array', $output_types, true ) ) {
			if ( array() !== $input_types && ! in_array( 'array', $input_types, true ) ) {
				$violations[ $path ] = 'returns array but accepts ' . implode( '|', $input_types );
			} elseif ( is_array( $output['items'] ?? null ) && is_array( $input['items'] ?? null ) ) {
				self::compare_value( $output['items'], $input['items'], "{$path}[]", $violations );
			}
			return;
		}

		if ( array() !== $input_types ) {
			$missing = array_filter(
				$output_types,
				static function ( string $type ) use ( $input_types ): bool {
					return ! in_array( $type, $input_types, true ) && ! ( 'integer' === $type && in_array( 'number', $input_types, true ) );
				}
			);
			if ( array() !== $missing ) {
				$violations[ $path ] = 'returns ' . implode( '|', $output_types ) . ' but accepts ' . implode( '|', $input_types );
				return;
			}
		}

		$format = $output['format'] ?? null;
		if ( null !== $format && ( $input['format'] ?? $format ) !== $format ) {
			$violations[ $path ] = "returns format {$format} but accepts format {$input['format']}";
		} elseif ( null !== $format && ! isset( $input['format'] ) && isset( $input['pattern'] ) ) {
			$sample = self::FORMAT_SAMPLES[ $format ] ?? null;
			if ( null === $sample || ! preg_match( '#' . str_replace( '#', '\#', $input['pattern'] ) . '#u', $sample ) ) {
				$violations[ $path ] = "returns format {$format} but accepts only the pattern {$input['pattern']}";
			}
		}
	}

	/**
	 * Records the object properties that no input object alternative declaring them accepts.
	 * A property is compared only with the alternatives that declare it, so an alternative without it can't hide a change.
	 *
	 * @param array                 $output     Schema of the returned object.
	 * @param array                 $input      Schema of the accepted value.
	 * @param string                $path       Path of the input value.
	 * @param array<string, string> $violations Collected violations, by path.
	 */
	private static function compare_object_alternatives( array $output, array $input, string $path, array &$violations ): void {
		$alternatives = array_filter(
			self::get_alternatives( $input ),
			static function ( array $alternative ): bool {
				$types = self::get_types( $alternative );
				return array() === $types || in_array( 'object', $types, true );
			}
		);
		foreach ( (array) ( $output['properties'] ?? array() ) as $key => $output_property ) {
			if ( ! is_array( $output_property ) ) {
				continue;
			}
			$rejections = null;
			foreach ( $alternatives as $alternative ) {
				if ( ! is_array( $alternative['properties'][ $key ] ?? null ) ) {
					continue;
				}
				$found = array();
				self::compare_value( $output_property, $alternative['properties'][ $key ], "{$path}.{$key}", $found );
				if ( array() === $found ) {
					$rejections = null;
					break;
				}
				$rejections = $rejections ?? $found;
			}
			$violations = array_merge( $violations, $rejections ?? array() );
		}
	}

	/**
	 * Records the scalar types a union output returns that no alternative of the input accepts.
	 * An alternative without a type accepts any value.
	 *
	 * @param array                 $output     Schema of the returned value.
	 * @param array                 $input      Schema of the accepted value.
	 * @param string                $path       Path of the input value.
	 * @param array<string, string> $violations Collected violations, by path.
	 */
	private static function compare_scalar_alternatives( array $output, array $input, string $path, array &$violations ): void {
		$accepted = array();
		foreach ( self::get_alternatives( $input ) as $alternative ) {
			$types = self::get_types( $alternative );
			if ( array() === $types ) {
				return;
			}
			$accepted = array_merge( $accepted, $types );
		}

		$returned = array();
		foreach ( self::get_alternatives( $output ) as $alternative ) {
			$returned = array_merge( $returned, array_diff( self::get_types( $alternative ), array( 'null', 'array', 'object' ) ) );
		}

		$missing = array_filter(
			array_unique( $returned ),
			static function ( string $type ) use ( $accepted ): bool {
				return ! in_array( $type, $accepted, true ) && ! ( 'integer' === $type && in_array( 'number', $accepted, true ) );
			}
		);
		if ( array() !== $missing ) {
			$violations[ $path ] = 'returns ' . implode( '|', $missing ) . ' but no alternative accepts it';
		}
	}

	/**
	 * The anyOf and oneOf branches of a schema, or the schema itself when it has none.
	 *
	 * @param array $schema Schema of one value.
	 * @return array[]
	 */
	private static function get_alternatives( array $schema ): array {
		$alternatives = array_filter( array_merge( (array) ( $schema['anyOf'] ?? array() ), (array) ( $schema['oneOf'] ?? array() ) ), 'is_array' );
		return array() === $alternatives ? array( $schema ) : array_values( $alternatives );
	}
}
