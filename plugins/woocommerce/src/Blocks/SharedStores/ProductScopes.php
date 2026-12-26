<?php
declare(strict_types=1);

namespace Automattic\WooCommerce\Blocks\SharedStores;

use Automattic\WooCommerce\Enums\ProductType;

/**
 * Resolves product scopes in the `woocommerce` Interactivity API server state.
 *
 * Registers `productScope`, `findProductScope` and `cartItemScopes` as derived state,
 * so directives bound to them print during server-side rendering the values the
 * client store (client/blocks/assets/js/base/stores/woocommerce/product-scopes.ts)
 * resolves on its first render. Both follow the rules in the stores README.
 *
 * In a loaded product, the listed variations, the attributes and their terms are
 * objects, so they are cast to arrays before reading them.
 *
 * @internal
 */
final class ProductScopes {

	/**
	 * Register the derived state. Registering again replaces it with the same closures.
	 *
	 * @return void
	 */
	public static function register(): void {
		wp_interactivity_state(
			'woocommerce',
			array(
				'productScope'     => static function (): array {
					$context = wp_interactivity_get_context( 'woocommerce' );

					return self::resolve( self::to_declaration( $context['productScope'] ?? null ) );
				},
				'findProductScope' => static function ( $ref ): array {
					return self::resolve( self::to_declaration( $ref ) );
				},
				'cartItemScopes'   => static function (): array {
					$scopes = array();
					foreach ( self::get_cart_lines() as $line ) {
						if ( ! empty( $line['key'] ) ) {
							$scopes[] = array(
								'productId'   => null,
								'variation'   => null,
								'scopeName'   => null,
								'cartItemKey' => $line['key'],
							);
						}
					}

					return $scopes;
				},
			)
		);
	}

	/**
	 * Read a declaration with every key present, `null` for none.
	 *
	 * @param mixed $ref The declared `productScope` value.
	 * @return array{productId: int|null, variation: array|null, scopeName: string|null, cartItemKey: string|null}
	 */
	private static function to_declaration( $ref ): array {
		$ref = is_array( $ref ) ? $ref : array();

		return array(
			'productId'   => isset( $ref['productId'] ) ? (int) $ref['productId'] : null,
			'variation'   => self::read_selection( $ref['variation'] ?? null ),
			'scopeName'   => isset( $ref['scopeName'] ) ? (string) $ref['scopeName'] : null,
			'cartItemKey' => isset( $ref['cartItemKey'] ) ? (string) $ref['cartItemKey'] : null,
		);
	}

	/**
	 * Read a selection as a list, as `readSelection()` does in the browser: the entries of an array or
	 * object, whatever its keys, without those that name no attribute, such as `null`. A value given as a
	 * number is read as its text, and one that is neither a text nor a number is null.
	 *
	 * The entries come in the order JavaScript lists an object's keys: whole numbers first, ascending, then
	 * the others as printed. The browser cannot see the order PHP printed the numbers in.
	 *
	 * @param mixed $selection The selection, wherever it comes from.
	 * @return array|null The list, or null when it is neither an array nor an object.
	 */
	private static function read_selection( $selection ): ?array {
		if ( ! is_array( $selection ) && ! is_object( $selection ) ) {
			return null;
		}

		$selection = (array) $selection;
		$numbered  = array_filter( $selection, static fn( $key ): bool => is_int( $key ) && $key >= 0, ARRAY_FILTER_USE_KEY );
		ksort( $numbered );

		$entries = array();
		foreach ( $numbered + $selection as $entry ) {
			$entry     = (array) $entry;
			$attribute = $entry['attribute'] ?? null;
			if ( is_string( $attribute ) && '' !== $attribute ) {
				$value     = $entry['value'] ?? null;
				$entries[] = array(
					'attribute' => $attribute,
					'value'     => is_string( $value ) || is_int( $value ) || is_float( $value ) ? (string) $value : null,
				);
			}
		}

		return $entries;
	}

	/**
	 * Resolve the scope a declaration gives.
	 *
	 * @param array $declaration The declaration, every key present.
	 * @return array The scope's properties.
	 */
	private static function resolve( array $declaration ): array {
		$lines = self::get_cart_lines();

		if ( null === $declaration['productId'] && null !== $declaration['cartItemKey'] ) {
			return self::resolve_cart_row( $declaration['cartItemKey'], $lines );
		}

		$state         = wp_interactivity_state( 'woocommerce' );
		$from_template = null === $declaration['productId'];
		$template      = is_array( $state['template'] ?? null ) ? $state['template'] : array();
		$scope_name    = $declaration['scopeName'] ?? ( $from_template ? ( $template['scopeName'] ?? null ) : null );
		$declared_id   = $from_template ? ( $template['productId'] ?? null ) : $declaration['productId'];
		$declared_sel  = $from_template ? self::read_selection( $template['variation'] ?? null ) : $declaration['variation'];
		$records       = is_array( $state['productScopes'] ?? null ) ? $state['productScopes'] : array();

		$record = null !== $scope_name ? ( $records[ $scope_name ] ?? null ) : null;
		$draft  = is_array( $record['draftCartItem'] ?? null ) ? $record['draftCartItem'] : array();

		// A record says nothing about the product or the selection until it has the key, and null there means none.
		$has_no_product = array_key_exists( 'id', $draft ) && null === $draft['id'];
		$product_id     = $has_no_product ? null : ( $draft['id'] ?? $declared_id );

		if ( $has_no_product ) {
			$variation = null;
		} elseif ( array_key_exists( 'variation', $draft ) ) {
			$variation = self::read_selection( $draft['variation'] );
		} else {
			// The declared selection is the declared product's, so a record of another product never takes it.
			$variation = $product_id === $declared_id ? $declared_sel : null;
		}

		$base_product      = null !== $product_id ? self::get_product( (int) $product_id ) : null;
		$product_variation = null !== $base_product && ProductType::VARIABLE === ( $base_product['type'] ?? null ) && ! empty( $variation )
			? self::find_variation( $base_product, $variation )
			: null;
		$cart_items        = self::get_counted_lines( $lines, $base_product, $product_variation, $variation );

		if ( $has_no_product ) {
			$cart_item = null;
		} elseif ( null !== $declaration['cartItemKey'] ) {
			$cart_item = self::find_line( $lines, $declaration['cartItemKey'] );
		} else {
			$cart_item = 1 === count( $cart_items ) ? $cart_items[0] : null;
		}

		return array(
			'scopeName'        => $scope_name,
			'productId'        => $product_id,
			'variation'        => $variation,
			'draftCartItem'    => array_merge(
				$draft,
				array(
					'id'        => $product_id,
					'variation' => $variation,
					'quantity'  => $draft['quantity'] ?? 1,
				)
			),
			'isCartRow'        => false,
			'baseProduct'      => $base_product,
			'productVariation' => $product_variation,
			'product'          => $product_variation ?? $base_product,
			'cartItem'         => $cart_item,
			'cartItems'        => $cart_items,
		);
	}

	/**
	 * Resolve a cart row: a scope identified by its cart line, never by the template.
	 *
	 * @param string $key   The declared cart item key.
	 * @param array  $lines The cart lines.
	 * @return array The scope's properties.
	 */
	private static function resolve_cart_row( string $key, array $lines ): array {
		$line              = self::find_line( $lines, $key );
		$is_variation      = null !== $line && ProductType::VARIATION === ( $line['type'] ?? null );
		$product_id        = null !== $line ? self::get_line_product_id( $line, $is_variation ) : null;
		$base_product      = null !== $product_id ? self::get_product( $product_id ) : null;
		$product_variation = $is_variation ? self::get_variation( (int) $line['id'] ) : null;
		$variation         = $is_variation && null !== $base_product ? self::get_line_selection( $line, $base_product ) : null;

		return array(
			'scopeName'        => null,
			'productId'        => $product_id,
			'variation'        => $variation,
			'draftCartItem'    => null,
			'isCartRow'        => true,
			'baseProduct'      => $base_product,
			'productVariation' => $product_variation,
			'product'          => $product_variation ?? $base_product,
			'cartItem'         => $line,
			'cartItems'        => null !== $line ? array( $line ) : array(),
		);
	}

	/**
	 * The lines the Product Button counts for a product and selection: no child lines,
	 * and for a variable product only the lines of the variation the selection matches.
	 *
	 * @param array      $lines             The cart lines.
	 * @param array|null $base_product      The product's record.
	 * @param array|null $product_variation The matched variation's record.
	 * @param array|null $variation         The selection.
	 * @return array The counted lines, in cart order.
	 */
	private static function get_counted_lines( array $lines, ?array $base_product, ?array $product_variation, ?array $variation ): array {
		if ( null === $base_product ) {
			return array();
		}

		$is_variable = ProductType::VARIABLE === ( $base_product['type'] ?? null );
		if ( $is_variable && null === $product_variation ) {
			return array();
		}

		$counted_id = $is_variable ? $product_variation['id'] : $base_product['id'];
		$counted    = array();
		foreach ( $lines as $line ) {
			if ( ( $line['id'] ?? null ) !== $counted_id || ! empty( $line['parent_item_key'] ) ) {
				continue;
			}
			if ( $is_variable && ProductType::VARIATION === ( $line['type'] ?? null ) && ! self::line_matches_selection( $line, $variation ?? array() ) ) {
				continue;
			}
			$counted[] = $line;
		}

		return $counted;
	}

	/**
	 * The variation of a variable product that a selection matches, as the `woocommerce/products`
	 * store's `findProduct` matches it.
	 *
	 * @param array $base_product The variable product's record.
	 * @param array $selection    The selection.
	 * @return array|null The variation's record, or null when none matches or it is not loaded.
	 */
	private static function find_variation( array $base_product, array $selection ): ?array {
		foreach ( $base_product['variations'] ?? array() as $listed ) {
			$listed  = (array) $listed;
			$matches = true;
			foreach ( $listed['attributes'] ?? array() as $attribute ) {
				$attribute = (array) $attribute;
				$selected  = self::find_selected( $selection, (string) $attribute['name'] );
				$value     = $attribute['value'] ?? null;
				if ( null === $value ? null === ( $selected['value'] ?? null ) : ( $selected['value'] ?? null ) !== $value ) {
					$matches = false;
					break;
				}
			}
			if ( $matches ) {
				return self::get_variation( (int) $listed['id'] );
			}
		}

		return null;
	}

	/**
	 * Whether a variation line's attributes match a selection, as `doesCartItemMatchAttributes` compares them.
	 *
	 * @param array $line      The cart line.
	 * @param array $selection The selection.
	 * @return bool
	 */
	private static function line_matches_selection( array $line, array $selection ): bool {
		$line_attributes = $line['variation'] ?? null;
		if ( ! is_array( $line_attributes ) || count( $line_attributes ) !== count( $selection ) ) {
			return false;
		}

		$parent_id  = self::get_variation( (int) $line['id'] )['parent'] ?? null;
		$parent     = null !== $parent_id ? self::get_product( (int) $parent_id ) : null;
		$attributes = $parent['attributes'] ?? array();

		foreach ( $line_attributes as $entry ) {
			$slug = self::find_term_slug( $attributes, (string) $entry['attribute'], (string) $entry['value'] ) ?? (string) $entry['value'];
			$hit  = false;
			foreach ( $selection as $selected ) {
				if ( self::attribute_names_match( (string) $selected['attribute'], (string) $entry['attribute'] ) && wc_strtolower( (string) $selected['value'] ) === wc_strtolower( $slug ) ) {
					$hit = true;
					break;
				}
			}
			if ( ! $hit ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The product of a line: its id, or for a variation line the variation's parent,
	 * else the loaded product that lists the variation.
	 *
	 * @param array $line         The cart line.
	 * @param bool  $is_variation Whether the line is a variation's.
	 * @return int|null
	 */
	private static function get_line_product_id( array $line, bool $is_variation ): ?int {
		if ( ! $is_variation ) {
			return isset( $line['id'] ) ? (int) $line['id'] : null;
		}

		$parent = self::get_variation( (int) $line['id'] )['parent'] ?? null;
		if ( $parent ) {
			return (int) $parent;
		}

		// `woocommerce` holds product data in a by-ID view, so the loaded products are listed from `woocommerce/products`.
		$products = wp_interactivity_state( 'woocommerce/products' )['products'] ?? array();
		foreach ( is_array( $products ) ? $products : array() as $product ) {
			foreach ( $product['variations'] ?? array() as $listed ) {
				if ( (int) ( (array) $listed )['id'] === (int) $line['id'] ) {
					return (int) $product['id'];
				}
			}
		}

		return null;
	}

	/**
	 * The selection of a variation line: attribute labels and term slugs. The line shows
	 * term names, so the slugs come from the parent's record.
	 *
	 * @param array $line           The cart line.
	 * @param array $parent_product The parent product's record.
	 * @return array The selection.
	 */
	private static function get_line_selection( array $line, array $parent_product ): array {
		$listed_attributes = array();
		foreach ( $parent_product['variations'] ?? array() as $listed ) {
			$listed = (array) $listed;
			if ( (int) $listed['id'] === (int) $line['id'] ) {
				$listed_attributes = $listed['attributes'] ?? array();
				break;
			}
		}

		$selection = array();
		foreach ( $line['variation'] ?? array() as $entry ) {
			$attribute = (string) $entry['attribute'];
			$value     = null;
			foreach ( $listed_attributes as $listed_attribute ) {
				$listed_attribute = (array) $listed_attribute;
				if ( self::attribute_names_match( (string) $listed_attribute['name'], $attribute ) ) {
					$value = $listed_attribute['value'] ?? null;
					break;
				}
			}
			$selection[] = array(
				'attribute' => $attribute,
				'value'     => $value ?? self::find_term_slug( $parent_product['attributes'] ?? array(), $attribute, (string) $entry['value'] ) ?? $entry['value'],
			);
		}

		return $selection;
	}

	/**
	 * The slug of the term with this name, among the terms of the product attribute with this name.
	 *
	 * @param array  $attributes The product's attributes.
	 * @param string $attribute  The attribute name.
	 * @param string $term_name  The term name.
	 * @return string|null
	 */
	private static function find_term_slug( array $attributes, string $attribute, string $term_name ): ?string {
		foreach ( $attributes as $product_attribute ) {
			$product_attribute = (array) $product_attribute;
			if ( ! self::attribute_names_match( $attribute, (string) $product_attribute['name'] ) ) {
				continue;
			}
			foreach ( $product_attribute['terms'] ?? array() as $term ) {
				$term = (array) $term;
				if ( $term['name'] === $term_name && '' !== (string) $term['slug'] ) {
					return (string) $term['slug'];
				}
			}

			return null;
		}

		return null;
	}

	/**
	 * The selection entry for an attribute.
	 *
	 * @param array  $selection The selection.
	 * @param string $attribute The attribute name.
	 * @return array|null
	 */
	private static function find_selected( array $selection, string $attribute ): ?array {
		foreach ( $selection as $selected ) {
			if ( self::attribute_names_match( $attribute, (string) ( $selected['attribute'] ?? '' ) ) ) {
				return $selected;
			}
		}

		return null;
	}

	/**
	 * Whether two attribute names match, ignoring the `attribute_` / `attribute_pa_` prefix, case and hyphens.
	 *
	 * @param string $a An attribute name or label.
	 * @param string $b An attribute name or label.
	 * @return bool
	 */
	private static function attribute_names_match( string $a, string $b ): bool {
		$normalize = static fn( string $name ): string => wc_strtolower( str_replace( '-', ' ', (string) preg_replace( '/^attribute_(pa_)?/', '', $name ) ) );

		return $normalize( $a ) === $normalize( $b );
	}

	/**
	 * The line with this key.
	 *
	 * @param array  $lines The cart lines.
	 * @param string $key   The cart item key.
	 * @return array|null
	 */
	private static function find_line( array $lines, string $key ): ?array {
		foreach ( $lines as $line ) {
			if ( ( $line['key'] ?? null ) === $key ) {
				return $line;
			}
		}

		return null;
	}

	/**
	 * The cart lines in state, in cart order.
	 *
	 * @return array
	 */
	private static function get_cart_lines(): array {
		$items = wp_interactivity_state( 'woocommerce' )['cart']['items'] ?? array();

		return is_array( $items ) ? array_values( array_filter( $items, 'is_array' ) ) : array();
	}

	/**
	 * A product's record in state.
	 *
	 * @param int $id The product ID.
	 * @return array|null
	 */
	private static function get_product( int $id ): ?array {
		$products = wp_interactivity_state( 'woocommerce' )['products'] ?? null;

		return null !== $products ? ( $products[ $id ] ?? null ) : null;
	}

	/**
	 * A variation's record in state.
	 *
	 * @param int $id The variation ID.
	 * @return array|null
	 */
	private static function get_variation( int $id ): ?array {
		$variations = wp_interactivity_state( 'woocommerce' )['productVariations'] ?? null;

		return null !== $variations ? ( $variations[ $id ] ?? null ) : null;
	}
}
