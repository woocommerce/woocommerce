<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Internal\StoreApi\Predictability;

use Automattic\WooCommerce\Internal\StoreApi\Predictability\Model;
use Automattic\WooCommerce\Internal\StoreApi\Predictability\PredictableValues;

/**
 * The checks and the answer apply the same entries: for every entry of the model, a third-party callback or
 * replacement takes out of the answer exactly the values the entry states, in the kinds where it takes part.
 */
class ModelCoverageTest extends \WC_Unit_Test_Case {

	/**
	 * Sample store data for each placeholder, to name one member of each family.
	 *
	 * @var array<string, string>
	 */
	const SAMPLES = array(
		'{id}'          => '42',
		'{attribute}'   => 'size',
		'{block}'       => 'core/paragraph',
		'{field_type}'  => 'fancy_dropdown',
		'{hook_prefix}' => 'woocommerce_product_variation_get_',
	);

	/**
	 * The model.
	 *
	 * @var array
	 */
	private $model;

	/**
	 * Callbacks registered before the test, set aside so each answer sees only the callback under test.
	 *
	 * @var array
	 */
	private $filters;

	/**
	 * Sets aside every registered callback.
	 */
	public function setUp(): void {
		parent::setUp();
		global $wp_filter;
		$this->model   = ( new Model() )->get();
		$this->filters = $wp_filter;
		$wp_filter     = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	}

	/**
	 * Restores the callbacks.
	 */
	public function tearDown(): void {
		global $wp_filter;
		$wp_filter = $this->filters; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		parent::tearDown();
	}

	/**
	 * @testdox A third-party callback on any hook, setting or deprecated name of the model takes out exactly that entry's values in its kinds, and nothing else.
	 */
	public function test_every_entry_takes_out_exactly_its_values(): void {
		$reader     = new Model();
		$mismatches = array();
		$cases      = array();
		foreach ( $this->model['hooks'] as $name => $entry ) {
			$cases[ 'hook ' . $name ] = array( $this->sample( (string) $name ), null );
		}
		foreach ( $this->model['settings'] as $name => $entry ) {
			$cases[ 'setting ' . $name ] = array( 'option_' . $this->sample( (string) $name ), $this->per_kind( $entry ) );
		}
		foreach ( $this->model['deprecated'] as $old => $new ) {
			$cases[ 'deprecated ' . $old ] = array( (string) $old, null );
		}

		foreach ( $cases as $case => list( $hook, $expected ) ) {
			// A hook name takes out what every entry that names it lists: its own and its families', which the reader
			// unites, and for a deprecated name, its hook's.
			$expected = $expected ?? $this->union(
				array(
					$reader->hook_entry( $this->model, $hook ),
					$this->model['hooks'][ $this->model['deprecated'][ $hook ] ?? '' ] ?? null,
				)
			);
			add_filter( $hook, '__return_null' );
			$answer = $this->answer();
			remove_filter( $hook, '__return_null' );

			$removed = $this->removed( $answer );
			if ( $removed !== $expected ) {
				$mismatches[] = sprintf( '%s (%s): expected %s out, got %s out.', $case, $hook, wp_json_encode( $expected ), wp_json_encode( $removed ) );
			}
		}

		$this->assertGreaterThan( 500, count( $cases ) );
		$this->assertSame( array(), $mismatches, implode( "\n", $mismatches ) );
	}

	/**
	 * @testdox A pluggable function the site replaces takes out exactly its entry's values, and WooCommerce's own definition, in the file its entry names, takes out none, even when the entry lists every value.
	 */
	public function test_replaced_pluggable_functions_take_out_their_values(): void {
		foreach ( $this->model['pluggable'] as $name => $entry ) {
			foreach ( array( $entry, array( 'values' => $this->model['values'] ) + $entry ) as $tested ) {
				$model                       = $this->model;
				$model['pluggable'][ $name ] = $tested;

				$kept                                = $this->removed( $this->answer( $model ) );
				$model['pluggable'][ $name ]['file'] = 'woocommerce.php';
				$replaced                            = $this->removed( $this->answer( $model ) );

				$this->assertSame( array(), $kept, "WooCommerce's own $name, with the values " . wp_json_encode( $tested['values'] ?? null ) . '.' );
				$this->assertSame( $this->per_kind( $tested ), $replaced, "Replacing $name, with the values " . wp_json_encode( $tested['values'] ?? null ) . '.' );
			}
		}
	}

	/**
	 * @testdox A line each line rule applies to takes exactly that rule's values out of every other list, and its own removal keeps them.
	 */
	public function test_every_line_rule_takes_out_exactly_its_values(): void {
		$draft = \WC_Helper_Product::create_simple_product( true, array( 'status' => 'draft' ) );
		$lines = array(
			'other_class' => new class() extends \WC_Product_Simple {},
			'unpublished' => $draft,
		);
		$this->assertSame( array_keys( $lines ), array_keys( $this->model['line_rules'] ) );

		foreach ( $this->model['line_rules'] as $rule => $values ) {
			// A cart that holds only the line; constructing one would hook its own methods, which no entry reviews.
			$cart                = ( new \ReflectionClass( \WC_Cart::class ) )->newInstanceWithoutConstructor();
			$cart->cart_contents = array( 'line' => array( 'data' => $lines[ $rule ] ) );

			$answer = $this->answer( null, $cart );

			$expected = array();
			foreach ( $this->model['formulas'] as $kind => $formula ) {
				$expected[ $kind ] = array_values( array_intersect( $formula, $values ) );
			}
			$this->assertSame( $this->normalize( array_filter( $expected ) ), $this->removed( $answer ), "The $rule rule." );
			$this->assertSame( array(), $this->removed( array( 'properties' => $answer['lines']['line'] ) )['remove'] ?? array(), "Removing the line of the $rule rule." );
		}
	}

	/**
	 * @testdox No answer lists a value outside the four line values, even with every hook of the model free of callbacks.
	 */
	public function test_lists_only_the_four_line_values(): void {
		$answer = $this->answer();

		$this->assertSame( array( 'items', 'items.*.parent_item_key', 'items.*.quantity', 'items_count' ), $this->sorted( array_keys( $answer['properties'] ) ) );
	}

	/**
	 * The answer for a cart, from a model.
	 *
	 * @param array|null    $model The model; the model file by default.
	 * @param \WC_Cart|null $cart  The cart; the bootstrap cart by default.
	 * @return array
	 */
	private function answer( ?array $model = null, ?\WC_Cart $cart = null ): array {
		$service = new PredictableValues();
		$service->init(
			new class( $model ) extends Model {
				/**
				 * The model to read.
				 *
				 * @var array|null
				 */
				private $data;

				/**
				 * Constructor.
				 *
				 * @param array|null $data The model to read, or null for the model file.
				 */
				public function __construct( ?array $data ) {
					$this->data = $data;
				}

				/**
				 * The model.
				 *
				 * @return array
				 */
				public function get(): array {
					return null === $this->data ? parent::get() : $this->compile( $this->data );
				}
			}
		);
		return $service->get_for_cart( $cart ?? WC()->cart );
	}

	/**
	 * The values an answer takes out of the formulas, by kind, from the lists a client reads for a simple product:
	 * "properties" for updates and removals, the simple type's entry in "productTypes" for adds.
	 *
	 * @param array $answer The answer, or a list of a line as "properties".
	 * @return array Kind => values.
	 */
	private function removed( array $answer ): array {
		$listed = $answer['properties'];
		foreach ( $answer['productTypes']['simple'] ?? array() as $value => $kinds ) {
			$listed[ $value ] = array_merge( $listed[ $value ] ?? array(), $kinds );
		}
		$kinds   = isset( $answer['productTypes'] ) ? array_keys( $this->model['formulas'] ) : array( 'update', 'remove' );
		$removed = array();
		foreach ( array_intersect_key( $this->model['formulas'], array_flip( $kinds ) ) as $kind => $values ) {
			foreach ( $values as $value ) {
				if ( ! in_array( $kind, $listed[ $value ] ?? array(), true ) ) {
					$removed[ $kind ][] = $value;
				}
			}
		}
		return $this->normalize( $removed );
	}

	/**
	 * The values an entry takes out of each kind: its values, or for a hook of every setting the values of the
	 * settings known in each kind, limited to the formulas.
	 *
	 * @param array $entry Entry.
	 * @return array Kind => values.
	 */
	private function per_kind( array $entry ): array {
		$reader  = new Model();
		$removed = array();
		foreach ( $this->model['formulas'] as $kind => $formula ) {
			if ( ! $reader->takes_part( $this->model, $entry, $kind ) ) {
				continue;
			}
			$values = array();
			if ( empty( $entry['every_setting'] ) ) {
				$values = $reader->values_of( $this->model, $entry );
			} else {
				foreach ( $this->model['settings'] as $setting ) {
					if ( $reader->takes_part( $this->model, $setting, $kind ) ) {
						$values = array_merge( $values, $reader->values_of( $this->model, $setting ) );
					}
				}
			}
			$removed[ $kind ] = array_values( array_intersect( $formula, $values ) );
		}
		return $this->normalize( array_filter( $removed ) );
	}

	/**
	 * A member of a family of names, or the name itself.
	 *
	 * @param string $name Name.
	 * @return string
	 */
	private function sample( string $name ): string {
		return strtr( $name, self::SAMPLES );
	}

	/**
	 * The values a set of entries takes out of each kind together.
	 *
	 * @param array<array|null> $entries Entries; null for a missing one.
	 * @return array Kind => values.
	 */
	private function union( array $entries ): array {
		$union = array();
		foreach ( $entries as $entry ) {
			foreach ( null === $entry ? array() : $this->per_kind( $entry ) as $kind => $values ) {
				$union[ $kind ] = array_merge( $union[ $kind ] ?? array(), $values );
			}
		}
		return $this->normalize( $union );
	}

	/**
	 * Sorts kind => values.
	 *
	 * @param array $per_kind Kind => values.
	 * @return array
	 */
	private function normalize( array $per_kind ): array {
		ksort( $per_kind );
		return array_map( array( $this, 'sorted' ), $per_kind );
	}

	/**
	 * A sorted copy of a list.
	 *
	 * @param array $names List.
	 * @return array
	 */
	private function sorted( array $names ): array {
		sort( $names );
		return array_values( array_unique( $names ) );
	}
}
