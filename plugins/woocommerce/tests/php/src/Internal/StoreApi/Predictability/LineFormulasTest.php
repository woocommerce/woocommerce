<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Internal\StoreApi\Predictability;

use Automattic\WooCommerce\Tests\Internal\StoreApi\Predictability\Harness\TracedRun;

/**
 * On a store running WordPress and WooCommerce alone, each kind of change gives the line values a client computes
 * from the previous response and the posted change, or the request fails.
 */
class LineFormulasTest extends \WC_Unit_Test_Case {

	/**
	 * @testdox Each change of each kind, alone and inside a batch, returns the line values the formulas compute from the previous response, or fails.
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_responses_hold_the_values_the_formulas_compute(): void {
		$run        = TracedRun::get( $this );
		$mismatches = array();
		$checked    = array();

		foreach ( $run->carts->exchanges as $exchange ) {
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
					if ( $after && $this->lines( $after ) !== $this->lines( $before ) ) {
						$mismatches[] = sprintf( '%s / %s: a failed %s changed the lines.', $exchange['cart'], $exchange['label'], $kind );
					}
					continue;
				}
				$expected = $this->predict( $kind, $before, $request, $after, $run->carts->products );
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
	 * The line values a client computes for a change: each line's key, quantity and parent in order, and the item count.
	 * The line an add creates is not predicted, so it is left out.
	 *
	 * @param string $kind     Kind of change.
	 * @param array  $before   The previous response's cart.
	 * @param array  $request  The posted change.
	 * @param array  $after    The response's cart, to tell which product an add posted.
	 * @param array  $products The store's products, as the run created them.
	 * @return array
	 */
	private function predict( string $kind, array $before, array $request, array $after, array $products ): array {
		$lines = $this->lines( $before );
		switch ( $kind ) {
			case 'add_new':
				$added = $this->new_line( $before, $after )['id'];
				$once  = false;
				foreach ( $products as $product ) {
					$once = $once || ( $product->get_id() === (int) $added && $product->is_sold_individually() );
				}
				$lines['items_count'] += $once ? 1 : (int) $request['quantity'];
				break;
			case 'add_existing':
				foreach ( $lines['items'] as $key => $line ) {
					if ( $this->line_of_product( $before, $key, (int) $request['id'] ) ) {
						$lines['items'][ $key ]['quantity'] += (int) $request['quantity'];
					}
				}
				$lines['items_count'] += (int) $request['quantity'];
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
	 * A cart's line values: key => quantity and parent, in order, and the item count. For an add of a new line, the
	 * line it created is left out.
	 *
	 * @param array       $cart   Cart from a response.
	 * @param string|null $kind   Kind of the change that returned it.
	 * @param array       $before The previous response's cart.
	 * @return array
	 */
	private function lines( array $cart, ?string $kind = null, array $before = array() ): array {
		$new   = 'add_new' === $kind ? $this->new_line( $before, $cart )['key'] : null;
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
	 * The line an add created: the line of the response that the previous response did not hold.
	 *
	 * @param array $before The previous response's cart.
	 * @param array $after  The response's cart.
	 * @return array
	 */
	private function new_line( array $before, array $after ): array {
		$keys = array_column( $before['items'] ?? array(), 'key' );
		foreach ( $after['items'] ?? array() as $item ) {
			if ( ! in_array( $item['key'], $keys, true ) ) {
				return $item;
			}
		}
		return array(
			'key' => null,
			'id'  => 0,
		);
	}

	/**
	 * Whether a line of a cart is of a product, or of a variation of it.
	 *
	 * @param array  $cart       Cart.
	 * @param string $key        Line key.
	 * @param int    $product_id Product ID.
	 * @return bool
	 */
	private function line_of_product( array $cart, string $key, int $product_id ): bool {
		foreach ( $cart['items'] as $item ) {
			if ( $item['key'] === $key ) {
				return (int) $item['id'] === $product_id || (int) ( $item['parent_id'] ?? 0 ) === $product_id;
			}
		}
		return false;
	}
}
