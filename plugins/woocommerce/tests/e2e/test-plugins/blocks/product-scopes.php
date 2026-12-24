<?php
/**
 * Plugin Name: WooCommerce Blocks Test Product Scopes
 * Description: Serves pages that declare product scopes in the woocommerce store, for blocks e2e tests.
 * Plugin URI: https://github.com/woocommerce/woocommerce
 * Author: WooCommerce
 *
 * @package woocommerce-blocks-test-product-scopes
 */

declare(strict_types=1);

use Automattic\WooCommerce\Blocks\SharedStores\ProductDataView;
use Automattic\WooCommerce\Blocks\SharedStores\ProductScopes;
use Automattic\WooCommerce\Blocks\SharedStores\ProductsStore;
use Automattic\WooCommerce\Blocks\Utils\BlocksSharedState;

// Only requests from specs that enable this plugin send the cookie.
if ( ! isset( $_COOKIE['woocommerce-blocks-test-product-scopes'] ) ) {
	return;
}

/**
 * A declaration with every key.
 *
 * @param int|string|null $product_id    The product.
 * @param array|null      $variation     The selection, as attribute label => term slug.
 * @param string|null     $scope_name    The scope name.
 * @param string|null     $cart_item_key The cart item key.
 * @return array
 */
function product_scopes_test_scope( $product_id, $variation = null, $scope_name = null, $cart_item_key = null ) {
	if ( null !== $variation ) {
		$variation = array_map(
			fn( $attribute, $value ) => array(
				'attribute' => $attribute,
				'value'     => $value,
			),
			array_keys( $variation ),
			$variation
		);
	}

	return array(
		'productId'   => $product_id,
		'variation'   => $variation,
		'scopeName'   => $scope_name,
		'cartItemKey' => $cart_item_key,
	);
}

/**
 * An element that declares a scope as the stores README says: reset, the object, and a key built from all of it.
 *
 * @param array  $declaration The declaration.
 * @param string $content     The element's content.
 * @param string $test_id     The element's test id.
 * @return string
 */
function product_scopes_test_declare( $declaration, $content, $test_id ) {
	$json = wp_json_encode( array( 'productScope' => $declaration ) );

	return sprintf(
		'<div data-testid="%s" data-wp-key="%s" data-wp-context=\'{"productScope":null}\' data-wp-context---product-scope=\'%s\'>%s</div>',
		esc_attr( $test_id ),
		esc_attr( md5( $json ) ),
		$json,
		$content
	);
}

/**
 * The bindings a spec reads, and a client readout of the same values once the element hydrates.
 *
 * @return string
 */
function product_scopes_test_readout() {
	$fields = array(
		'scope-name'       => 'state.productScope.scopeName',
		'product-id'       => 'state.productScope.productId',
		'variation-length' => 'state.productScope.variation.length',
		'variation-1'      => 'state.productScope.variation.1.value',
		'product'          => 'state.productScope.product.name',
		'price'            => 'state.productScope.product.prices.price',
		'cart-item'        => 'state.productScope.cartItem.key',
		'cart-item-name'   => 'state.productScope.cartItem.name',
		'cart-lines'       => 'state.productScope.cartItems.length',
		'line-quantity'    => 'state.productScope.cartItem.quantity',
		'quantity'         => 'state.productScope.draftCartItem.quantity',
	);
	$html   = '<span data-wp-init="product-scopes-test::callbacks.readOnClient"></span>';
	foreach ( $fields as $field => $path ) {
		$html .= sprintf( '<span data-field="%s" data-wp-text="%s"></span>', $field, $path );
	}

	return $html;
}

/**
 * Buttons that write the scope and post its draft.
 *
 * @return string
 */
function product_scopes_test_buttons() {
	return '<button data-action="keep" data-wp-on--click="product-scopes-test::actions.keep">Keep scope</button>'
		. '<button data-action="pick" data-wp-on--click="product-scopes-test::actions.pickBlueS">Pick Blue/S</button>'
		. '<button data-action="more" data-wp-on--click="product-scopes-test::actions.addOne">One more</button>'
		. '<button data-action="add" data-wp-on--click="product-scopes-test::actions.addDraft">Add to cart</button>'
		. '<button data-action="increment-line" data-wp-on--click="product-scopes-test::actions.incrementLine">Increment line</button>';
}

/**
 * Put the products and variations in state, as the loaders do.
 */
function product_scopes_test_load_fixture() {
	$fixture = json_decode(
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local fixture file.
		(string) file_get_contents( __DIR__ . '/product-scopes.json' ),
		true
	);
	wp_interactivity_state(
		'woocommerce/products',
		array(
			'products'          => $fixture['products'],
			'productVariations' => $fixture['productVariations'],
		)
	);
	wp_interactivity_state(
		'woocommerce',
		array(
			'products'          => new ProductDataView( 'products' ),
			'productVariations' => new ProductDataView( 'productVariations' ),
		)
	);
	ProductScopes::register();

	return $fixture;
}

/**
 * The page's markup.
 *
 * @param string $page The page requested.
 * @return string
 */
function product_scopes_test_page( $page ) {
	$readout  = product_scopes_test_readout();
	$buttons  = product_scopes_test_buttons();
	$nav_link = fn( $to ) => sprintf( '<a data-testid="to-%1$s" href="%2$s" data-wp-on--click="product-scopes-test::actions.navigate">%1$s</a>', $to, esc_url( add_query_arg( 'product-scopes-test', $to, home_url( '/' ) ) ) );
	$links    = implode( '', array_map( $nav_link, array( 'tshirt', 'tshirt-green', 'hoodie', 'tiles-1', 'tiles-2' ) ) );

	switch ( $page ) {
		case 'parity':
			$fixture = product_scopes_test_load_fixture();
			wp_interactivity_state(
				'woocommerce',
				array(
					'cart'          => array( 'items' => $fixture['cartItems'] ),
					'productScopes' => array(
						'typed' => array(
							'draftCartItem' => array(
								'id'       => 22,
								'quantity' => 2,
							),
						),
					),
					'template'      => product_scopes_test_scope( 22, array( 'Color' => 'blue', 'Size' => 's' ), 't-shirt-page' ),
				)
			);
			$filtered = product_scopes_test_scope( 22, null, 'filtered' );
			// The gap that array_filter() leaves makes JSON print the selection as an object.
			$filtered['variation'] = array_filter(
				array(
					array(
						'attribute' => 'Color',
						'value'     => 'blue',
					),
					null,
					array(
						'attribute' => 'Size',
						'value'     => 'm',
					),
				)
			);

			$unordered = product_scopes_test_scope( 22, null, 'unordered' );
			// As a list sorted with its keys kept, whose first entry JavaScript lists last.
			$unordered['variation'] = array(
				2 => array(
					'attribute' => 'Size',
					'value'     => 'm',
				),
				0 => array(
					'attribute' => 'Color',
					'value'     => 'blue',
				),
			);

			$valueless = product_scopes_test_scope( 28, null, 'valueless' );
			// Two attributes with the same name, the second with nothing chosen.
			$valueless['variation'] = array(
				array(
					'attribute' => 'Size',
					'value'     => '8',
				),
				array(
					'attribute' => 'Size',
					'value'     => null,
				),
			);

			$rows = '<ul data-testid="rows" data-wp-context=\'{"productScope":null}\'><template data-wp-each--product-scope="state.cartItemScopes" data-wp-each-key="context.productScope.cartItemKey"><li>' . $readout . '</li></template></ul>';

			return product_scopes_test_declare(
				product_scopes_test_scope( 22, array( 'Color' => 'blue', 'Size' => 'm' ), 'single-product-22' ),
				$readout
					. product_scopes_test_declare( product_scopes_test_scope( 23, array( 'Color' => 'red' ), 'look/23' ), $readout, 'hoodie' )
					. product_scopes_test_declare( product_scopes_test_scope( 24, array( 'Color' => 'red' ), 'look/24' ), $readout, 'beanie' )
					. $rows,
				'tshirt'
			)
				. '<div data-testid="template">' . $readout . '</div>'
				. product_scopes_test_declare( product_scopes_test_scope( null, null, null, 'removed' ), $readout, 'missing-row' )
				. product_scopes_test_declare( product_scopes_test_scope( '22', array( 'Color' => 'blue', 'Size' => 'm' ), 'typed' ), $readout, 'text-id' )
				. product_scopes_test_declare( $filtered, $readout, 'filtered-selection' )
				. product_scopes_test_declare( $unordered, $readout, 'unordered-selection' )
				. product_scopes_test_declare( product_scopes_test_scope( 27, array( 'Color' => 'black', 'Size' => 8 ), 'number' ), $readout, 'number-value' )
				. product_scopes_test_declare( $valueless, $readout, 'missing-value' );

		case 'tshirt':
		case 'tshirt-green':
		case 'hoodie':
			product_scopes_test_load_fixture();
			$declarations = array(
				'tshirt'       => product_scopes_test_scope( 22, array( 'Color' => 'blue', 'Size' => 'm' ), 'tshirt-page' ),
				'tshirt-green' => product_scopes_test_scope( 22, array( 'Color' => 'green', 'Size' => 'm' ), 'tshirt-page-green' ),
				'hoodie'       => product_scopes_test_scope( 23, null, 'hoodie-page' ),
			);

			wp_interactivity_state(
				'woocommerce',
				array( 'template' => product_scopes_test_scope( $declarations[ $page ]['productId'], null, $page . '-template' ) )
			);

			$picker = '<div data-wp-context=\'product-scopes-test::{"picked":null}\'>'
				. '<button data-action="change-in-place" data-wp-on--click="product-scopes-test::actions.changeInPlace">Change the selection read</button>'
				. '<span data-testid="picked-in-context" data-wp-text="product-scopes-test::context.picked.1.value"></span>'
				. '<span data-testid="picked-in-state" data-wp-text="product-scopes-test::state.picked.1.value"></span>'
				. '</div>';

			return $links . '<main data-wp-interactive="woocommerce" data-wp-router-region="product-scopes-test">'
				. product_scopes_test_declare( $declarations[ $page ], $readout . $buttons . $picker, 'product' )
				. '<div data-testid="template">' . $readout . '</div>'
				. '</main>';

		case 'tiles-1':
		case 'tiles-2':
			product_scopes_test_load_fixture();
			$tiles = 'tiles-1' === $page
				? array( product_scopes_test_scope( 22, array( 'Color' => 'blue', 'Size' => 'm' ), 'collection/22' ), product_scopes_test_scope( 25, null, 'collection/25' ) )
				: array( product_scopes_test_scope( 24, array( 'Color' => 'red' ), 'collection/24' ) );

			return $links . '<main data-wp-interactive="woocommerce" data-wp-router-region="product-scopes-test">'
				. implode(
					'',
					array_map(
						fn( $tile ) => product_scopes_test_declare( $tile, $readout . $buttons, 'tile-' . $tile['productId'] ),
						$tiles
					)
				)
				. '</main>';

		case 'search':
			product_scopes_test_load_fixture();
			BlocksSharedState::load_cart_state( 'I acknowledge that using private APIs means my theme or plugin will inevitably break in the next version of WooCommerce' );

			return '<button data-action="narrow" data-wp-on--click="product-scopes-test::actions.narrow">Narrow</button>'
				. '<ul data-testid="results" data-wp-context=\'{"productScope":null}\'><template data-wp-each--product-scope="state.productScopesTestResults" data-wp-each-key="context.productScope.scopeName"><li data-wp-bind--data-testid="context.productScope.scopeName">' . $readout . $buttons . '</li></template></ul>';

		case 'beanie-with-logo':
		case 'belt':
			$product_id = get_page_by_path( $page, OBJECT, 'product' )->ID;
			ProductsStore::load_product( 'I acknowledge that using experimental APIs means my theme or plugin will inevitably break in the next version of WooCommerce', $product_id );
			BlocksSharedState::load_cart_state( 'I acknowledge that using private APIs means my theme or plugin will inevitably break in the next version of WooCommerce' );
			wp_interactivity_state(
				'woocommerce',
				array( 'template' => product_scopes_test_scope( $product_id, null, $page ) )
			);

			return $nav_link( 'beanie-with-logo' ) . $nav_link( 'belt' ) . '<main data-wp-interactive="woocommerce" data-wp-router-region="product-scopes-test">'
				. '<div data-testid="template">' . $readout . $buttons . '</div>'
				. '</main>';

		case 'cart':
			BlocksSharedState::load_cart_state( 'I acknowledge that using private APIs means my theme or plugin will inevitably break in the next version of WooCommerce' );

			return '<ul data-testid="rows"><template data-wp-each--product-scope="state.cartItemScopes" data-wp-each-key="context.productScope.cartItemKey"><li data-wp-bind--data-testid="context.productScope.cartItemKey">' . $readout . $buttons . '</li></template></ul>';
	}

	return '';
}

add_action(
	'wp_enqueue_scripts',
	function () {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A test page.
		if ( ! isset( $_GET['product-scopes-test'] ) ) {
			return;
		}
		wp_register_script_module(
			'product-scopes-test',
			plugins_url( 'product-scopes.js', __FILE__ ),
			array(
				'@wordpress/interactivity',
				array(
					'id'     => '@wordpress/interactivity-router',
					'import' => 'dynamic',
				),
				'@woocommerce/stores/woocommerce',
			),
			(string) filemtime( __DIR__ . '/product-scopes.js' )
		);
		wp_enqueue_script_module( 'product-scopes-test' );
	}
);

add_action(
	'template_redirect',
	function () {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A test page.
		if ( ! isset( $_GET['product-scopes-test'] ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A test page.
		$page = sanitize_key( wp_unslash( $_GET['product-scopes-test'] ) );
		$html = wp_interactivity_process_directives( '<div data-wp-interactive="woocommerce">' . product_scopes_test_page( $page ) . '</div>' );

		echo '<!doctype html><html><head>';
		wp_head();
		echo '</head><body>';
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Markup built above.
		echo $html;
		wp_footer();
		echo '</body></html>';
		exit;
	}
);
