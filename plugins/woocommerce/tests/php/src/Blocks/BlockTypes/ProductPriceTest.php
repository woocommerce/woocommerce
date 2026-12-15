<?php

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\BlockTypes;

use WC_Helper_Product;
use WC_Product_Variable;
use WC_Unit_Test_Case;

/**
 * Tests for the ProductPrice block type.
 */
class ProductPriceTest extends WC_Unit_Test_Case {

	/**
	 * @testdox When all variations cost the same, the Product Price block switches to the selected variation's price only if taxes are on, the product is taxable, and the price suffix uses a tag like {price_including_tax}.
	 * @testWith ["{price_including_tax} (inc vat)", "yes", "taxable", true]
	 *           ["inc. VAT", "yes", "taxable", false]
	 *           ["{price_including_tax} (inc vat)", "no", "taxable", false]
	 *           ["{price_including_tax} (inc vat)", "yes", "none", false]
	 *
	 * @param string $suffix               The price display suffix option.
	 * @param string $calc_taxes           The calc taxes option.
	 * @param string $tax_status           The variable product tax status.
	 * @param bool   $expected_interactive Whether the block switches to the selected variation's price.
	 */
	public function test_same_price_variations_switch_price_only_for_tax_tag_suffix( string $suffix, string $calc_taxes, string $tax_status, bool $expected_interactive ): void {
		update_option( 'woocommerce_calc_taxes', $calc_taxes );
		update_option( 'woocommerce_price_display_suffix', $suffix );
		$product = WC_Helper_Product::create_variation_product();
		$product->set_tax_status( $tax_status );
		$product->save();
		foreach ( $product->get_children() as $child_id ) {
			$child = wc_get_product( $child_id );
			$child->set_regular_price( '10' );
			$child->set_sale_price( '' );
			$child->save();
		}
		WC_Product_Variable::sync( $product->get_id() );

		$markup = do_blocks( '<!-- wp:woocommerce/single-product {"productId":' . $product->get_id() . '} --><!-- wp:woocommerce/product-price /--><!-- /wp:woocommerce/single-product -->' );

		$this->assertSame( $expected_interactive, str_contains( $markup, 'data-wp-watch="callbacks.updateValue"' ) );
	}

	/**
	 * @testdox Product Price puts its border on the inner price element and leaves margin off it.
	 */
	public function test_inner_price_gets_border_but_not_margin(): void {
		$product = WC_Helper_Product::create_simple_product();

		$markup = do_blocks( '<!-- wp:woocommerce/single-product {"productId":' . $product->get_id() . '} --><!-- wp:woocommerce/product-price {"style":{"border":{"width":"1px","style":"solid"},"spacing":{"margin":{"top":"8px"}}}} /--><!-- /wp:woocommerce/single-product -->' );

		$html = new \WP_HTML_Tag_Processor( $markup );

		$this->assertTrue( $html->next_tag( array( 'class_name' => 'wc-block-components-product-price' ) ) );
		$style = (string) $html->get_attribute( 'style' );
		$this->assertStringContainsString( 'border-width:1px', $style );
		$this->assertStringNotContainsString( 'margin', $style );
	}

	/**
	 * @testdox Product Price prints the text align class from its own textAlign setting on the inner price element.
	 */
	public function test_inner_price_gets_its_own_text_align_class(): void {
		$product = WC_Helper_Product::create_simple_product();

		$markup = do_blocks( '<!-- wp:woocommerce/single-product {"productId":' . $product->get_id() . '} --><!-- wp:woocommerce/product-price {"textAlign":"left"} /--><!-- /wp:woocommerce/single-product -->' );

		$html = new \WP_HTML_Tag_Processor( $markup );

		$this->assertTrue( $html->next_tag( array( 'class_name' => 'wc-block-components-product-price' ) ) );
		$this->assertTrue( $html->has_class( 'has-text-align-left' ) );
	}

	/**
	 * @testdox Product Price renders nothing for a product without a price, so its border doesn't show as an empty box.
	 */
	public function test_renders_nothing_without_a_price(): void {
		$product = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => '' ) );

		$markup = do_blocks( '<!-- wp:woocommerce/single-product {"productId":' . $product->get_id() . '} --><!-- wp:woocommerce/product-price {"style":{"border":{"width":"1px","style":"solid"}}} /--><!-- /wp:woocommerce/single-product -->' );

		$this->assertStringNotContainsString( 'wp-block-woocommerce-product-price', $markup );
	}
}
