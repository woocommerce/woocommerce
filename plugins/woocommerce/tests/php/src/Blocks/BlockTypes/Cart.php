<?php
namespace Automattic\WooCommerce\Tests\Blocks\BlockTypes;

use Automattic\WooCommerce\Tests\Blocks\Mocks\CartCheckoutUtilsMock;

/**
 * Tests for the Cart block type
 *
 * @since $VID:$
 */
class Cart extends \WC_Unit_Test_Case {
	/**
	 * We ensure deep sort works with all sort of arrays.
	 */
	public function test_deep_sort_with_accents() {
		$test_array_1 = array(
			'0',
			'1',
			array( '2', '3' ),
		);
		$test_array_2 = array(
			array( '0', '1' ),
			'2',
			'3',
		);
		$this->assertEquals( $test_array_1, CartCheckoutUtilsMock::deep_sort_test( $test_array_1 ), '' );
		$this->assertEquals( $test_array_2, CartCheckoutUtilsMock::deep_sort_test( $test_array_2 ), '' );
	}

	/**
	 * @testdox A legacy Cart without order summary inner blocks renders the registered shipping block.
	 */
	public function test_legacy_cart_renders_shipping_block(): void {
		$markup = do_blocks( '<!-- wp:woocommerce/cart --><div class="wp-block-woocommerce-cart"></div><!-- /wp:woocommerce/cart -->' );

		$this->assertStringContainsString( 'data-block-name="woocommerce/cart-order-summary-shipping-block"', $markup );
	}
}
