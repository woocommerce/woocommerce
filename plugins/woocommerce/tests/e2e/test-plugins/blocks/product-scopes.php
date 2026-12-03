<?php
/**
 * Plugin Name: WooCommerce Blocks Test Product Scopes
 * Description: Renders markup bound to the product scopes of the woocommerce Interactivity API store.
 * Plugin URI: https://github.com/woocommerce/woocommerce
 * Author: WooCommerce
 *
 * @package woocommerce-blocks-test-product-scopes
 */

/**
 * No block uses product scopes, so this plugin stands in for one. In the footer
 * of every page it renders a panel with one card per scope the request asks for,
 * each showing the scope's props and offering controls that write to it, plus
 * the template's product and a control that navigates client-side.
 *
 * A spec describes the panel in the `product-scopes` query parameter, as JSON:
 * `scopes` is a list of `woocommerce` contexts, one per card, and `seeds` is
 * what the page seeds as `state.productScopes`.
 */

declare(strict_types=1);

use Automattic\WooCommerce\Blocks\SharedStores\ProductsStore;
use Automattic\WooCommerce\Blocks\Utils\BlocksSharedState;

// Only requests from specs that enable this plugin send the cookie.
if ( ! isset( $_COOKIE['woocommerce-blocks-test-product-scopes'] ) ) {
	return;
}

add_action(
	'wp_enqueue_scripts',
	function () {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Test-only JSON, decoded and escaped on output.
		$request = json_decode( wp_unslash( $_GET['product-scopes'] ?? '' ), true );
		$scopes  = is_array( $request['scopes'] ?? null ) ? $request['scopes'] : array();
		$seeds   = is_array( $request['seeds'] ?? null ) ? $request['seeds'] : array();

		BlocksSharedState::load_cart_state( 'I acknowledge that using private APIs means my theme or plugin will inevitably break in the next version of WooCommerce' );

		$consent     = 'I acknowledge that using experimental APIs means my theme or plugin will inevitably break in the next version of WooCommerce';
		$product_ids = array_merge(
			array_column( $scopes, 'productId' ),
			array_column( array_column( $seeds, 'draftCartItem' ), 'id' )
		);
		foreach ( array_unique( array_filter( $product_ids, 'is_int' ) ) as $product_id ) {
			ProductsStore::load_product( $consent, $product_id );
		}
		// The template's product is in the state too, and a scope may read it.
		$products_state = wp_interactivity_state( 'woocommerce/products' );
		foreach ( $products_state['products'] ?? array() as $product_id => $product ) {
			if ( 'variable' === ( $product['type'] ?? '' ) ) {
				ProductsStore::load_variations( $consent, $product_id );
			}
		}

		if ( $seeds ) {
			wp_interactivity_state( 'woocommerce', array( 'productScopes' => $seeds ) );
		}

		wp_enqueue_script_module(
			'wc-product-scopes-test',
			plugins_url( 'product-scopes.js', __FILE__ ),
			array(
				'@wordpress/interactivity',
				'@woocommerce/stores/woocommerce',
				array(
					'id'     => '@wordpress/interactivity-router',
					'import' => 'dynamic',
				),
			),
			(string) filemtime( __DIR__ . '/product-scopes.js' )
		);

		$test  = 'wc-product-scopes-test::';
		$cards = '';
		foreach ( $scopes as $index => $context ) {
			// The key makes a card with another context a new element after client-side
			// navigation. The runtime keeps the context of an element it keeps.
			$key    = 'scope-' . (int) $index . '-' . md5( (string) wp_json_encode( $context ) );
			$cards .= '<div data-testid="scope-' . (int) $index . '" data-wp-key="' . esc_attr( $key ) . '" ' . wp_interactivity_data_wp_context( $context ) . '>'
				// Resolved on the server and in the browser.
				. '<span data-testid="scope-name" data-wp-text="state.productScope.scopeName"></span>'
				. '<span data-testid="product-id" data-wp-text="state.productScope.productId"></span>'
				. '<span data-testid="product-name" data-wp-text="state.productScope.product.name"></span>'
				. '<span data-testid="base-product-name" data-wp-text="state.productScope.baseProduct.name"></span>'
				. '<span data-testid="variation-id" data-wp-text="state.productScope.productVariation.id"></span>'
				. '<span data-testid="quantity" data-wp-text="state.productScope.draftCartItem.quantity"></span>'
				. '<span data-testid="cart-quantity" data-wp-text="state.productScope.cartItem.quantity"></span>'
				. '<span data-testid="cart-key" data-wp-text="state.productScope.cartItem.key"></span>'
				. '<button data-testid="add-draft" data-wp-bind--disabled="!state.productScope.productVariation" data-wp-on--click="' . $test . 'actions.addDraft">Add draft</button>'
				// Resolved in the browser only.
				. '<span data-testid="selection" data-wp-text="' . $test . 'state.selection"></span>'
				. '<span data-testid="gift-message" data-wp-text="' . $test . 'state.giftMessage"></span>'
				. '<span data-testid="record" data-wp-text="' . $test . 'state.record"></span>'
				. '<span data-testid="found" data-wp-text="' . $test . 'state.found"></span>'
				. '<input data-testid="set-quantity" type="number" data-wp-on--change="' . $test . 'actions.setQuantity" />'
				. '<input data-testid="set-gift-message" type="text" data-wp-on--change="' . $test . 'actions.setGiftMessage" />'
				. '<input data-testid="set-selection" type="text" data-wp-on--change="' . $test . 'actions.setSelection" />'
				. '<input data-testid="set-product" type="number" data-wp-on--change="' . $test . 'actions.setProduct" />'
				. '<button data-testid="clear-selection" data-wp-on--click="' . $test . 'actions.clearSelection">Clear selection</button>'
				. '</div>';
		}

		$panel = wp_interactivity_process_directives(
			'<div data-testid="product-scopes" data-wp-interactive="woocommerce" data-wp-router-region="wc-product-scopes-test">'
			. '<span data-testid="hydrated" data-wp-text="' . $test . 'state.hydrated"></span>'
			. '<span data-testid="template-product-id" data-wp-text="state.template.productId"></span>'
			. $cards
			. '<input data-testid="navigate-url" id="wc-product-scopes-test-url" type="text" />'
			. '<button data-testid="navigate" data-wp-on--click="' . $test . 'actions.navigate">Navigate</button>'
			. '</div>'
		);

		add_action(
			'wp_footer',
			function () use ( $panel ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built above from escaped parts.
				echo $panel;
			},
			1
		);
	}
);
