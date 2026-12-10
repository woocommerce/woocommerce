<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Internal\StoreApi\Predictability;

use Automattic\WooCommerce\Internal\StoreApi\Predictability\Model;
use Automattic\WooCommerce\StoreApi\Schemas\ExtendSchema;
use Automattic\WooCommerce\StoreApi\StoreApi;
use Automattic\WooCommerce\Tests\Internal\StoreApi\Predictability\Harness\Checks;
use Automattic\WooCommerce\Tests\Internal\StoreApi\Predictability\Harness\SourceScanner;
use Automattic\WooCommerce\Tests\Internal\StoreApi\Predictability\Harness\TracedRun;

/**
 * The checks that keep the model of the cart line values complete. They fail when the cart code comes to depend on
 * something the model does not know, or when its formulas no longer compute the responses. The traced carts are
 * served once, in a process of their own, and the checks that read them depend on that test.
 */
class ModelChecksTest extends \WC_Unit_Test_Case {

	/**
	 * @testdox The traced carts are served in a process of their own, and no traced request ends in a server error.
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @return array The run, exported for the checks that read it.
	 */
	public function test_serves_the_traced_carts(): array {
		$run    = TracedRun::serve( $this );
		$errors = array();
		foreach ( $run->exchanges as $exchange ) {
			$statuses = array_merge( array( $exchange['response']['status'] ), array_column( $exchange['response']['body']['responses'] ?? array(), 'status' ) );
			if ( max( $statuses ) >= 500 ) {
				$errors[] = sprintf( '%s / %s: %s', $exchange['cart'], $exchange['label'], wp_json_encode( $exchange['response']['body'] ) );
			}
		}

		$this->assertSame( array(), $errors, implode( "\n", $errors ) );
		return $run->export();
	}

	/**
	 * @testdox The traced carts request every cart route the Store API registers, with a method of each of its handlers.
	 * @depends test_serves_the_traced_carts
	 *
	 * @param array $traced The traced run.
	 */
	public function test_route_check( array $traced ): void {
		$run      = TracedRun::import( $traced );
		$messages = $this->checks()->routes( $run->routes, $run->exchanges );

		$this->assertNotEmpty( $run->routes, 'The Store API registered its cart routes.' );
		$this->assertSame( array(), $messages, Checks::report( 'route check', $messages ) );
	}

	/**
	 * @testdox Every hook and setting the Store API cart routes run over the traced carts is in the model.
	 * @depends test_serves_the_traced_carts
	 *
	 * @param array $traced The traced run.
	 */
	public function test_trace_check( array $traced ): void {
		$messages = $this->checks()->trace( TracedRun::import( $traced )->recorder );

		$this->assertSame( array(), $messages, Checks::report( 'trace check', $messages ) );
	}

	/**
	 * @testdox Every hook, setting and pluggable function written in the WooCommerce code the cart routes run is in the model.
	 * @depends test_serves_the_traced_carts
	 *
	 * @param array $traced The traced run.
	 */
	public function test_static_check( array $traced ): void {
		$run       = TracedRun::import( $traced );
		$pluggable = $run->scanner->pluggable_functions( $run->scanner->php_files( array( 'includes', 'src' ) ) );
		$messages  = ( new Checks( ( new Model() )->get(), $run->scanner ) )->source( $run->recorder, $pluggable );

		$this->assertSame( array(), $messages, Checks::report( 'static check', $messages ) );
	}

	/**
	 * @testdox Every WooCommerce callback on a hook the model knows is in the model, and every WooCommerce or WordPress callback on one that can change a line value is reviewed.
	 * @depends test_serves_the_traced_carts
	 *
	 * @param array $traced The traced run.
	 */
	public function test_callback_check( array $traced ): void {
		$messages = array_values( TracedRun::import( $traced )->callback_findings );

		$this->assertSame( array(), $messages, Checks::report( 'callback check', $messages ) );
	}

	/**
	 * @testdox Each change of each kind, alone and inside a batch, adds above a product's maximum and adds of a variation for any size posted by the attribute label included, returns the line values the model's formulas compute from the previous response, the posted change and the posted product's data; only a change meant to fail fails, and it changes no line.
	 * @depends test_serves_the_traced_carts
	 *
	 * @param array $traced The traced run.
	 */
	public function test_formula_check( array $traced ): void {
		$run        = TracedRun::import( $traced );
		$mismatches = array();
		$checked    = array();

		foreach ( $run->exchanges as $exchange ) {
			if ( $exchange['between'] ) {
				// The store's data changed between the requests, which no prediction covers.
				continue;
			}
			$changes = array();
			if ( $exchange['kind'] ) {
				$changes[] = array( $exchange['kind'], $exchange['body'], $exchange['response']['status'], $exchange['response']['body'] );
			}
			foreach ( $exchange['parts'] as $index => $kind ) {
				$part      = $exchange['response']['body']['responses'][ $index ] ?? array();
				$changes[] = array( $kind, $exchange['body']['requests'][ $index ]['body'], (int) ( $part['status'] ?? 0 ), $part['body'] ?? array() );
			}
			$before = $exchange['before'];
			foreach ( $changes as list( $kind, $request, $status, $body ) ) {
				$after = isset( $body['items'] ) ? $body : ( $body['data']['cart'] ?? null );
				if ( $status >= 400 ) {
					if ( ! $exchange['fails'] ) {
						$mismatches[] = sprintf( '%s / %s: the %s failed with %d, and only a request marked "fails" may fail.', $exchange['cart'], $exchange['label'], $kind, $status );
					}
					if ( $after && $this->lines( $after ) !== $this->lines( $before ) ) {
						$mismatches[] = sprintf( '%s / %s: a failed %s changed the lines.', $exchange['cart'], $exchange['label'], $kind );
					}
					continue;
				}
				$expected = $this->predict( $kind, $before, $request, $run->products );
				if ( $expected !== $this->lines( $after, $kind, $before ) ) {
					$mismatches[] = sprintf( '%s / %s (%s): expected %s, got %s.', $exchange['cart'], $exchange['label'], $kind, wp_json_encode( $expected ), wp_json_encode( $this->lines( $after, $kind, $before ) ) );
				}
				$checked[ $kind ] = ( $checked[ $kind ] ?? 0 ) + 1;
				$before           = $after;
			}
		}

		$this->assertSame( array(), $mismatches, implode( "\n", $mismatches ) );
		foreach ( array( 'add_new', 'add_existing', 'update', 'remove' ) as $kind ) {
			$this->assertGreaterThan( 1, $checked[ $kind ] ?? 0, "Changes of kind $kind were checked." );
		}
	}

	/**
	 * @testdox Every cart and cart-item registration in the Store API extension registry is in the model.
	 */
	public function test_registry_check(): void {
		$messages = $this->checks()->registry( $this->registrations() );

		$this->assertSame( array(), $messages, Checks::report( 'registry check', $messages ) );
	}

	/**
	 * @testdox Every deprecated name WooCommerce runs in place of a hook the model knows is in the model.
	 */
	public function test_deprecated_names_check(): void {
		$messages = $this->checks()->deprecated( $this->deprecated_maps() );

		$this->assertSame( array(), $messages, Checks::report( 'deprecated-names check', $messages ) );
	}

	/**
	 * @testdox The model lists exactly the product classes WooCommerce declares.
	 */
	public function test_product_class_check(): void {
		$scanner  = new SourceScanner();
		$messages = $this->checks()->product_classes( $scanner->class_parents( $scanner->php_files( array( 'includes', 'src' ) ) ) );

		$this->assertSame( array(), $messages, Checks::report( 'product-class check', $messages ) );
	}

	/**
	 * @testdox Every model entry names only values, kinds, routes, placeholders and identity forms the model defines.
	 */
	public function test_model_check(): void {
		$messages = $this->checks()->model();

		$this->assertSame( array(), $messages, Checks::report( 'model check', $messages ) );
	}

	/**
	 * The line values a client computes for a change from what it knows before sending it: each line's key, quantity
	 * and parent in order, and the item count. The line an add creates is not predicted, so it is left out.
	 *
	 * @param string $kind     Kind of change.
	 * @param array  $before   The previous response's cart.
	 * @param array  $request  The posted change.
	 * @param array  $products The data a client has of each product, by ID.
	 * @return array
	 */
	private function predict( string $kind, array $before, array $request, array $products ): array {
		$lines = $this->lines( $before );
		switch ( $kind ) {
			case 'add_new':
				$lines['items_count'] += $this->within_limits( (int) $request['quantity'], $products[ $this->posted_product( $request, $products ) ]['add_to_cart'] );
				break;
			case 'add_existing':
				$key                                 = $this->line_of( $before, $request, $products );
				$lines['items'][ $key ]['quantity'] += (int) $request['quantity'];
				$lines['items_count']               += (int) $request['quantity'];
				break;
			case 'update':
				$lines['items_count']                         += (int) $request['quantity'] - $lines['items'][ $request['key'] ]['quantity'];
				$lines['items'][ $request['key'] ]['quantity'] = (int) $request['quantity'];
				break;
			case 'remove':
				$lines['items_count'] -= $lines['items'][ $request['key'] ]['quantity'];
				unset( $lines['items'][ $request['key'] ] );
				break;
		}
		return $lines;
	}

	/**
	 * A posted quantity brought within a product's add-to-cart limits: at most the maximum, at least the minimum, and
	 * rounded to the multiple. A product sold individually has a maximum of 1.
	 *
	 * @param int   $quantity Posted quantity.
	 * @param array $limits   The product's "add_to_cart" data: minimum, maximum and multiple_of.
	 * @return int
	 */
	private function within_limits( int $quantity, array $limits ): int {
		if ( $limits['maximum'] ) {
			$quantity = min( $quantity, $limits['maximum'] );
		}
		$quantity = max( $quantity, $limits['minimum'] );
		return $limits['multiple_of'] > 0 ? (int) ( round( $quantity / $limits['multiple_of'] ) * $limits['multiple_of'] ) : $quantity;
	}

	/**
	 * The attribute values an add posts, by the key a variation's attributes use, read as the Store API reads them
	 * through the variable product's attributes, whether the add posts it or one of its variations: a posted name may be
	 * the prefixed name ("attribute_pa_size"), the label, the label in lower case, or the name. A taxonomy's value is a
	 * term slug, and another value is stored without tags or HTML entities.
	 *
	 * @param array $request  The posted add.
	 * @param array $products The data a client has of each product, by ID.
	 * @return array<string, string>
	 */
	private function selected_attributes( array $request, array $products ): array {
		$posted   = array_column( $request['variation'] ?? array(), 'value', 'attribute' );
		$selected = array();
		foreach ( $products[ $this->variable_product( $request, $products ) ]['variation_attributes'] ?? array() as $attribute ) {
			foreach ( array( 'attribute_' . $attribute['key'], $attribute['label'], strtolower( $attribute['label'] ), $attribute['name'] ) as $name ) {
				if ( isset( $posted[ $name ] ) ) {
					$selected[ $attribute['key'] ] = $attribute['taxonomy'] ? sanitize_title( $posted[ $name ] ) : wp_strip_all_tags( html_entity_decode( (string) $posted[ $name ], ENT_QUOTES, get_bloginfo( 'charset' ) ) );
					break;
				}
			}
		}
		return $selected;
	}

	/**
	 * The product whose attributes an add's posted attributes name: the variable product it posts, or the one the
	 * variation it posts belongs to.
	 *
	 * @param array $request  The posted add.
	 * @param array $products The data a client has of each product, by ID.
	 * @return int Product ID.
	 */
	private function variable_product( array $request, array $products ): int {
		$id     = (int) $request['id'];
		$parent = (int) ( $products[ $id ]['parent'] ?? 0 );
		return $parent ? $parent : $id;
	}

	/**
	 * The product an add posts: the product or variation itself or, for a variable product, the first variation a
	 * shopper can choose that the posted attributes select. The check fails when none matches, rather than reading the
	 * variable product's data.
	 *
	 * @param array $request  The posted add.
	 * @param array $products The data a client has of each product, by ID.
	 * @return int Product ID.
	 */
	private function posted_product( array $request, array $products ): int {
		$id = (int) $request['id'];
		if ( empty( $products[ $id ]['variation_attributes'] ) ) {
			return $id;
		}
		$selected = $this->selected_attributes( $request, $products );
		foreach ( $products[ $id ]['variations'] as $variation_id ) {
			foreach ( $products[ $variation_id ]['attributes'] as $key => $value ) {
				if ( '' !== $value && ( $selected[ $key ] ?? null ) !== $value ) {
					continue 2;
				}
			}
			return $variation_id;
		}
		$this->fail( sprintf( 'No variation of product %d matches the posted attributes %s.', $id, wp_json_encode( $request['variation'] ?? array() ) ) );
	}

	/**
	 * The key of the line of a cart that an add grows: the line of the product it posts, or of the variation the
	 * posted attributes select, whose attributes have the names of the posted terms or the posted values. A variation
	 * for any value of an attribute holds one line per value. The cart's values are compared without HTML entities.
	 *
	 * @param array $cart     Cart from a response.
	 * @param array $request  The posted add.
	 * @param array $products The data a client has of each product, by ID.
	 * @return string
	 */
	private function line_of( array $cart, array $request, array $products ): string {
		$product_id = $this->posted_product( $request, $products );
		$terms      = $products[ $this->variable_product( $request, $products ) ]['terms'] ?? array();
		$names      = array();
		foreach ( $this->selected_attributes( $request, $products ) as $key => $value ) {
			$names[ 'attribute_' . $key ] = $terms[ $key ][ $value ] ?? $value;
		}
		ksort( $names );
		foreach ( $cart['items'] ?? array() as $item ) {
			$attributes = array_map(
				function ( $value ) {
					return html_entity_decode( (string) $value, ENT_QUOTES, get_bloginfo( 'charset' ) );
				},
				array_column( $item['variation'] ?? array(), 'value', 'raw_attribute' )
			);
			ksort( $attributes );
			if ( (int) $item['id'] === $product_id && $attributes === $names ) {
				return (string) $item['key'];
			}
		}
		return 'missing';
	}

	/**
	 * A cart's line values: key => quantity and parent, in order, and the item count. For an add of a new line, the
	 * line it created is left out.
	 *
	 * @param array       $cart   Cart from a response.
	 * @param string|null $kind   Kind of the change that returned it.
	 * @param array       $before The previous response's cart.
	 * @return array
	 */
	private function lines( array $cart, ?string $kind = null, array $before = array() ): array {
		$new   = null;
		$known = array_column( $before['items'] ?? array(), 'key' );
		foreach ( 'add_new' === $kind ? $cart['items'] ?? array() : array() as $item ) {
			if ( ! in_array( $item['key'], $known, true ) ) {
				$new = $item['key'];
			}
		}
		$lines = array();
		foreach ( $cart['items'] ?? array() as $item ) {
			if ( $item['key'] !== $new ) {
				$lines[ $item['key'] ] = array(
					'quantity' => (int) $item['quantity'],
					'parent'   => $item['parent_item_key'] ?? null,
				);
			}
		}
		return array(
			'items'       => $lines,
			'items_count' => (int) ( $cart['items_count'] ?? 0 ),
		);
	}

	/**
	 * The checks over the model as it is.
	 *
	 * @return Checks
	 */
	private function checks(): Checks {
		return new Checks( ( new Model() )->get(), new SourceScanner() );
	}

	/**
	 * The registrations the Store API's extension registry holds.
	 *
	 * @return array
	 */
	private function registrations(): array {
		$extend = StoreApi::container()->get( ExtendSchema::class );
		return ( function () {
			return $this->extend_data;
		} )->call( $extend );
	}

	/**
	 * The maps of WooCommerce's deprecated-hook handlers, by handler.
	 *
	 * @return array
	 */
	private function deprecated_maps(): array {
		$maps = array();
		foreach ( WC()->deprecated_hook_handlers as $type => $handler ) {
			$maps[ get_class( $handler ) ] = ( function () {
				return $this->deprecated_hooks;
			} )->call( $handler );
		}
		return $maps;
	}
}
