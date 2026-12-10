<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\StoreApi\Predictability;

/**
 * Tells which line values of a Store API cart response a client could compute exactly after each kind of change.
 *
 * It starts from the values the client formulas compute for each kind, and takes out the values that anything on the
 * store can change: callbacks on the hooks and settings the model knows, unless they are reviewed callbacks reviewed
 * for those values; replaced pluggable functions; and lines and product types of classes that are not WooCommerce's
 * own. It reads the callbacks registered when it is called and keeps nothing between calls.
 *
 * @internal Just for internal use.
 */
class PredictableValues {

	/**
	 * Values a line whose product's class is not WooCommerce's own takes out of the answer for the other lines.
	 *
	 * @var string[]
	 */
	const CLASS_VALUES = array( 'items', 'items.*.quantity', 'items_count' );

	/**
	 * The model reader.
	 *
	 * @var Model
	 */
	private $model;

	/**
	 * Initializes the service.
	 *
	 * @internal
	 * @param Model $model The model reader.
	 */
	final public function init( Model $model ): void {
		$this->model = $model;
	}

	/**
	 * Works out the answer for the cart a Store API cart response describes.
	 *
	 * The answer has three keys:
	 * - "properties": for a change to a line whose product's class is WooCommerce's own, each value with the kinds
	 *   in which it is predictable;
	 * - "lines": for each line whose product's class is not WooCommerce's own, by cart item key, its values and kinds;
	 * - "productTypes": for each product type whose class is WooCommerce's own, the values and add kinds of an add of
	 *   a product of that type.
	 *
	 * A value predictable in no kind is left out. Whatever cannot be established lists less; it never throws.
	 *
	 * @param \WC_Cart $cart The cart the response describes.
	 * @return array{properties: array, lines: array, productTypes: array}
	 */
	public function get_for_cart( \WC_Cart $cart ): array {
		try {
			$model   = $this->model->get();
			$removed = $this->removed_by_callbacks( $model );
			foreach ( $this->removed_by_functions_and_registry( $model ) as $kind => $values ) {
				$removed[ $kind ] = array_merge( $removed[ $kind ] ?? array(), $values );
			}

			$general = array();
			foreach ( $model['formulas'] as $kind => $values ) {
				$general[ $kind ] = array_values( array_diff( $values, $removed[ $kind ] ?? array() ) );
			}

			$foreign = $this->foreign_lines( $model, $cart );
			$listed  = $foreign ? $this->without( $general, self::CLASS_VALUES ) : $general;

			$lines = array();
			foreach ( $foreign as $key ) {
				$per_kind           = $listed;
				$per_kind['remove'] = count( $foreign ) > 1 ? $listed['remove'] : $general['remove'];
				$lines[ $key ]      = $this->by_value( $per_kind );
			}

			$add_kinds     = array_keys( array_intersect( $model['kinds'], array( $model['kinds']['add_new'] ) ) );
			$product_types = array();
			foreach ( $model['product_classes'] as $type ) {
				$product_types[ $type ] = $this->by_value( array_intersect_key( $listed, array_flip( $add_kinds ) ) );
			}

			return array(
				'properties'   => $this->by_value( $listed ),
				'lines'        => $lines,
				'productTypes' => $product_types,
			);
		} catch ( \Throwable $error ) {
			return array(
				'properties'   => array(),
				'lines'        => array(),
				'productTypes' => array(),
			);
		}
	}

	/**
	 * The values taken out of each kind by callbacks on the hooks the model knows: hooks, hooks named after settings,
	 * and deprecated names.
	 *
	 * @param array $model The model.
	 * @return array<string, string[]> Kind => values.
	 */
	private function removed_by_callbacks( array $model ): array {
		global $wp_filter;

		$matcher  = new CallbackMatcher( $model );
		$settings = $this->setting_values_by_kind( $model );
		$removed  = array();

		foreach ( (array) $wp_filter as $hook_name => $hook ) {
			if ( ! $hook instanceof \WP_Hook || empty( $hook->callbacks ) ) {
				continue;
			}
			$hook_name = (string) $hook_name;
			$entries   = $this->entries_for( $model, $hook_name, $settings );
			if ( ! $entries ) {
				continue;
			}
			foreach ( $hook->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$unchanged = $matcher->unchanged( $hook_name, $priority, $callback['function'] ?? null ) ?? array();
					foreach ( $entries as $kind => $values ) {
						$removed[ $kind ] = array_merge( $removed[ $kind ] ?? array(), array_diff( $values, $unchanged ) );
					}
				}
			}
		}
		return $removed;
	}

	/**
	 * The values a hook's callbacks could change in each kind, from every entry that names the hook: its own, the
	 * hook a deprecated name stands in for, and the setting it is named after.
	 *
	 * @param array  $model     The model.
	 * @param string $hook_name Hook name.
	 * @param array  $settings  The values of the settings known in each kind.
	 * @return array<string, string[]> Kind => values.
	 */
	private function entries_for( array $model, string $hook_name, array $settings ): array {
		$entries = array();
		$names   = array( $hook_name );
		if ( isset( $model['deprecated'][ $hook_name ] ) ) {
			$names[] = $model['deprecated'][ $hook_name ];
		}
		foreach ( $names as $name ) {
			$entry = $this->model->hook_entry( $model, $name );
			if ( null !== $entry ) {
				$entries[] = array( $entry, ! empty( $entry['every_setting'] ) ? $settings : null );
			}
		}
		$setting = $this->model->setting_of_hook( $hook_name );
		if ( null !== $setting ) {
			$entry = $this->model->setting_entry( $model, $setting );
			if ( null !== $entry ) {
				$entries[] = array( $entry, null );
			}
		}

		$values = array();
		foreach ( $entries as list( $entry, $per_kind ) ) {
			foreach ( $this->kinds( $model ) as $kind ) {
				if ( ! $this->model->takes_part( $model, $entry, $kind ) ) {
					continue;
				}
				$changed         = null === $per_kind ? $this->model->values_of( $model, $entry ) : ( $per_kind[ $kind ] ?? array() );
				$values[ $kind ] = array_values( array_unique( array_merge( $values[ $kind ] ?? array(), $changed ) ) );
			}
		}
		return array_filter( $values );
	}

	/**
	 * The values of every setting the model knows in each kind, which a hook that applies to every setting can change.
	 *
	 * @param array $model The model.
	 * @return array<string, string[]> Kind => values.
	 */
	private function setting_values_by_kind( array $model ): array {
		$values = array();
		foreach ( $model['settings'] as $entry ) {
			foreach ( $this->kinds( $model ) as $kind ) {
				if ( $this->model->takes_part( $model, $entry, $kind ) ) {
					$values[ $kind ] = array_values( array_unique( array_merge( $values[ $kind ] ?? array(), $this->model->values_of( $model, $entry ) ) ) );
				}
			}
		}
		return $values;
	}

	/**
	 * The values taken out by pluggable functions whose definition in effect is not WooCommerce's, and by the
	 * extension registry's endpoints.
	 *
	 * @param array $model The model.
	 * @return array<string, string[]> Kind => values.
	 */
	private function removed_by_functions_and_registry( array $model ): array {
		$removed = array();
		foreach ( $model['pluggable'] as $name => $entry ) {
			$function = (string) $name;
			$values   = $this->model->values_of( $model, $entry );
			if ( ! $values || ! function_exists( $function ) ) {
				continue;
			}
			$definition = ( new \ReflectionFunction( $function ) )->getFileName();
			if ( $definition && realpath( $definition ) === realpath( WC_ABSPATH . $entry['file'] ) ) {
				continue;
			}
			foreach ( $this->kinds( $model ) as $kind ) {
				if ( $this->model->takes_part( $model, $entry, $kind ) ) {
					$removed[ $kind ] = array_merge( $removed[ $kind ] ?? array(), $values );
				}
			}
		}
		foreach ( $model['registry']['endpoints'] as $values ) {
			foreach ( $this->kinds( $model ) as $kind ) {
				$removed[ $kind ] = array_merge( $removed[ $kind ] ?? array(), $values );
			}
		}
		return $removed;
	}

	/**
	 * The model's kinds of change.
	 *
	 * @param array $model The model.
	 * @return string[]
	 */
	private function kinds( array $model ): array {
		return array_map( 'strval', array_keys( $model['kinds'] ) );
	}

	/**
	 * The keys of the lines whose product's class is not exactly one of WooCommerce's own product classes. It reads
	 * the cart's lines as they are, without running the filters of the cart getters.
	 *
	 * @param array    $model The model.
	 * @param \WC_Cart $cart  Cart.
	 * @return string[]
	 */
	private function foreign_lines( array $model, \WC_Cart $cart ): array {
		$keys = array();
		foreach ( (array) $cart->cart_contents as $key => $item ) {
			$product = $item['data'] ?? null;
			if ( ! is_object( $product ) || ! isset( $model['product_classes'][ get_class( $product ) ] ) ) {
				$keys[] = (string) $key;
			}
		}
		return $keys;
	}

	/**
	 * Takes some values out of every kind.
	 *
	 * @param array    $per_kind Kind => values.
	 * @param string[] $values   Values to take out.
	 * @return array Kind => values.
	 */
	private function without( array $per_kind, array $values ): array {
		foreach ( $per_kind as $kind => $listed ) {
			$per_kind[ $kind ] = array_values( array_diff( $listed, $values ) );
		}
		return $per_kind;
	}

	/**
	 * Turns kind => values into value => kinds, leaving out values listed in no kind.
	 *
	 * @param array $per_kind Kind => values.
	 * @return array<string, string[]> Value => kinds.
	 */
	private function by_value( array $per_kind ): array {
		$by_value = array();
		foreach ( $per_kind as $kind => $values ) {
			foreach ( $values as $value ) {
				$by_value[ $value ][] = $kind;
			}
		}
		return $by_value;
	}
}
