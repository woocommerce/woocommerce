<?php
declare(strict_types=1);

namespace Automattic\WooCommerce\Blocks\SharedStores;

use Automattic\WooCommerce\Enums\ProductType;

/**
 * Resolves `state.productScope` of the `woocommerce` Interactivity API store
 * during server rendering, for the element whose directive is being processed.
 *
 * It applies the rule of the client store
 * (client/blocks/assets/js/base/stores/woocommerce/product-scopes.ts) to the data
 * the page publishes, so a directive renders the value the browser resolves.
 * Change both together.
 *
 * @internal
 * @since 11.5.0
 */
final class ProductScopeResolver {

	/**
	 * The namespace of the store.
	 */
	private const STORE_NAMESPACE = 'woocommerce';

	/**
	 * The name of the scope of a context that declares none.
	 */
	private const DEFAULT_SCOPE_NAME = '_default';

	/**
	 * Add `productScope` to the `woocommerce` server state as derived state.
	 *
	 * @since 11.5.0
	 *
	 * @return void
	 */
	public static function register(): void {
		wp_interactivity_state(
			self::STORE_NAMESPACE,
			array(
				'productScope' => static function (): array {
					return self::resolve(
						wp_interactivity_get_context( self::STORE_NAMESPACE ),
						wp_interactivity_state( self::STORE_NAMESPACE )
					);
				},
			)
		);
	}

	/**
	 * Resolve the scope a context declares. A prop with no value is null.
	 *
	 * @param array $context The element's `woocommerce` context.
	 * @param array $state   The `woocommerce` server state.
	 * @return array The props of the client's `state.productScope`.
	 */
	private static function resolve( array $context, array $state ): array {
		$scope_name = is_string( $context['scopeName'] ?? null ) ? $context['scopeName'] : self::DEFAULT_SCOPE_NAME;
		$seed       = $state['productScopes'][ $scope_name ]['draftCartItem'] ?? null;
		$seed       = is_array( $seed ) ? $seed : array();

		// A seed holds a field when its key exists, so a null selection in a seed is an empty selection.
		$product_id = array_key_exists( 'id', $seed )
			? $seed['id']
			: ( $context['productId'] ?? $state['template']['productId'] ?? null );

		if ( array_key_exists( 'variation', $seed ) ) {
			$variation = $seed['variation'];
		} elseif ( array_key_exists( 'variation', $context ) ) {
			$variation = $context['variation'];
		} else {
			$variation = isset( $context['productId'] ) ? null : ( $state['template']['variation'] ?? null );
		}
		$variation = is_array( $variation ) ? $variation : null;

		$base_product      = self::get_record( $state, 'products', $product_id );
		$product_variation = self::find_variation( $state, $base_product, $variation );
		$product           = $product_variation ?? $base_product;

		return array(
			'scopeName'        => $scope_name,
			'productId'        => $product_id,
			'variation'        => $variation,
			'draftCartItem'    => array_merge(
				$seed,
				array(
					'id'        => $product_id,
					'variation' => $variation,
					'quantity'  => $seed['quantity'] ?? 1,
				)
			),
			'baseProduct'      => $base_product,
			'productVariation' => $product_variation,
			'product'          => $product,
			'cartItem'         => self::find_cart_item( $state, $context, $product_variation['id'] ?? $product_id, $variation ),
		);
	}

	/**
	 * Read a product or a variation from the state.
	 *
	 * @param array  $state  The `woocommerce` server state.
	 * @param string $member The state member to read: `products` or `productVariations`.
	 * @param mixed  $id     The product or variation ID.
	 * @return array|null The record in Store API shape, or null when it was not loaded.
	 */
	private static function get_record( array $state, string $member, $id ): ?array {
		if ( ! is_int( $id ) && ! is_string( $id ) ) {
			return null;
		}

		$record = $state[ $member ][ $id ] ?? null;

		return null === $record ? null : self::to_array( $record );
	}

	/**
	 * Find the loaded variation of a variable product that a selection matches.
	 *
	 * Every attribute of the variation must be selected, and an attribute the
	 * variation leaves open ("any") matches any selected value.
	 *
	 * @param array      $state        The `woocommerce` server state.
	 * @param array|null $base_product The product in Store API shape.
	 * @param array|null $variation    The selection, as a list of `attribute` and `value` pairs.
	 * @return array|null The variation in Store API shape, or null.
	 */
	private static function find_variation( array $state, ?array $base_product, ?array $variation ): ?array {
		if ( ProductType::VARIABLE !== ( $base_product['type'] ?? null ) || ! $variation ) {
			return null;
		}

		foreach ( self::to_array( $base_product['variations'] ?? null ) as $candidate ) {
			$candidate = self::to_array( $candidate );
			$matches   = true;
			foreach ( self::to_array( $candidate['attributes'] ?? null ) as $attribute ) {
				$attribute = self::to_array( $attribute );
				$selected  = self::find_by_attribute_name( $variation, 'attribute', $attribute['name'] ?? null );
				$value     = $attribute['value'] ?? null;
				if ( null === $selected || ! isset( $selected['value'] ) || ( null !== $value && $selected['value'] !== $value ) ) {
					$matches = false;
					break;
				}
			}

			if ( $matches ) {
				return self::get_record( $state, 'productVariations', $candidate['id'] ?? null );
			}
		}

		return null;
	}

	/**
	 * Find the scope's line in the published cart.
	 *
	 * @param array      $state     The `woocommerce` server state.
	 * @param array      $context   The element's `woocommerce` context.
	 * @param mixed      $id        The ID of the scope's variation, or of its product when it has none.
	 * @param array|null $variation The selection, as a list of `attribute` and `value` pairs.
	 * @return array|null The cart line in Store API shape, or null.
	 */
	private static function find_cart_item( array $state, array $context, $id, ?array $variation ): ?array {
		$key = $context['cartItemKey'] ?? null;

		if ( ! $key && ! $id ) {
			return null;
		}

		foreach ( self::to_array( $state['cart']['items'] ?? null ) as $item ) {
			$item = self::to_array( $item );

			if ( $key ) {
				$matches = ( $item['key'] ?? null ) === $key;
			} elseif ( ( $item['id'] ?? null ) !== $id ) {
				$matches = false;
			} else {
				$matches = ProductType::VARIATION !== ( $item['type'] ?? null ) || self::line_matches_selection( $state, $item, $variation );
			}

			if ( $matches ) {
				return $item;
			}
		}

		return null;
	}

	/**
	 * Whether a variation's cart line carries a selection.
	 *
	 * The line names each attribute's term, where the selection carries its slug,
	 * so the names are turned into slugs through the parent product's attributes.
	 *
	 * @param array      $state     The `woocommerce` server state.
	 * @param array      $item      The cart line in Store API shape.
	 * @param array|null $variation The selection, as a list of `attribute` and `value` pairs.
	 * @return bool
	 */
	private static function line_matches_selection( array $state, array $item, ?array $variation ): bool {
		$line_variation = $item['variation'] ?? null;

		if ( ! is_array( $line_variation ) || null === $variation || count( $line_variation ) !== count( $variation ) ) {
			return false;
		}

		$parent_id         = self::get_record( $state, 'productVariations', $item['id'] )['parent'] ?? null;
		$parent_attributes = self::to_array( self::get_record( $state, 'products', $parent_id )['attributes'] ?? null );

		foreach ( $line_variation as $line_attribute ) {
			$line_attribute = self::to_array( $line_attribute );
			$name           = $line_attribute['attribute'] ?? null;
			$term_name      = $line_attribute['value'] ?? null;
			$terms          = self::to_array( self::find_by_attribute_name( $parent_attributes, 'name', $name )['terms'] ?? null );
			$term_slug      = $term_name;
			foreach ( $terms as $term ) {
				$term = self::to_array( $term );
				if ( ( $term['name'] ?? null ) === $term_name && ! empty( $term['slug'] ) ) {
					$term_slug = $term['slug'];
					break;
				}
			}

			$is_selected = false;
			foreach ( $variation as $selected ) {
				$selected = self::to_array( $selected );
				if (
					is_string( $term_slug ) &&
					is_string( $selected['value'] ?? null ) &&
					self::attribute_names_match( $selected['attribute'] ?? null, $name ) &&
					wc_strtolower( $selected['value'] ) === wc_strtolower( $term_slug )
				) {
					$is_selected = true;
					break;
				}
			}

			if ( ! $is_selected ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Find the first entry of a list whose attribute name matches.
	 *
	 * @param array  $entries The list to search.
	 * @param string $key     The key of an entry that holds its attribute name.
	 * @param mixed  $name    The attribute name to find.
	 * @return array|null The entry, or null when none matches.
	 */
	private static function find_by_attribute_name( array $entries, string $key, $name ): ?array {
		foreach ( $entries as $entry ) {
			$entry = self::to_array( $entry );
			if ( self::attribute_names_match( $entry[ $key ] ?? null, $name ) ) {
				return $entry;
			}
		}

		return null;
	}

	/**
	 * Read a value of the published state as an array. Store API responses carry
	 * some entries, such as a product's variations, as objects.
	 *
	 * @param mixed $value The value.
	 * @return array The array, the object's props, or an empty array for anything else.
	 */
	private static function to_array( $value ): array {
		if ( is_object( $value ) ) {
			return get_object_vars( $value );
		}

		return is_array( $value ) ? $value : array();
	}

	/**
	 * Whether two attribute names are the same attribute, so that a label such
	 * as "Color" matches a slug such as "attribute_pa_color".
	 *
	 * @param mixed $name       An attribute name.
	 * @param mixed $other_name Another attribute name.
	 * @return bool
	 */
	private static function attribute_names_match( $name, $other_name ): bool {
		if ( ! is_string( $name ) || ! is_string( $other_name ) ) {
			return false;
		}

		$normalize = static fn( string $value ): string => wc_strtolower( str_replace( '-', ' ', (string) preg_replace( '/^attribute_(pa_)?/', '', $value ) ) );

		return $normalize( $name ) === $normalize( $other_name );
	}
}
