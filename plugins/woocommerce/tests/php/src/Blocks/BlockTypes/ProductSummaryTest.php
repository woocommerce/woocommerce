<?php
/**
 * Product Summary block rendering tests.
 *
 * @package WooCommerce\Tests\Blocks
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\BlockTypes;

use WC_Helper_Product;
use WC_Unit_Test_Case;
use WP_Block;
use WP_HTML_Tag_Processor;

/**
 * Tests the Product Summary block render.
 */
class ProductSummaryTest extends WC_Unit_Test_Case {
	/**
	 * @testdox The summary renders as one element that holds the summary class and the Read more link.
	 */
	public function test_summary_renders_as_one_element(): void {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_short_description( 'A warm beanie.' );
		$product->save();

		$html = $this->render_summary(
			$product->get_id(),
			array(
				'fontSize' => 'large',
				'showLink' => true,
				'linkText' => 'Read more',
			)
		);

		$tags = new WP_HTML_Tag_Processor( $html );
		$this->assertTrue( $tags->next_tag( 'div' ) );
		$this->assertTrue( $tags->has_class( 'wc-block-components-product-summary' ) );
		$this->assertTrue( $tags->has_class( 'has-font-size' ), 'The legacy has-font-size class is kept for preset font sizes.' );

		$this->assertFalse( $tags->next_tag( 'div' ), 'The summary renders as a single element.' );
		$this->assertStringContainsString( 'A warm beanie.', $html );
		$this->assertMatchesRegularExpression( '#Read more</a>\s*</div>\s*$#', $html, 'The Read more link sits inside the styled element.' );
	}

	/**
	 * Render a Product Summary block for a product.
	 *
	 * @param int   $product_id Product ID.
	 * @param array $attributes Block attributes.
	 * @return string Rendered HTML.
	 */
	private function render_summary( int $product_id, array $attributes ): string {
		$block = new WP_Block(
			array(
				'blockName'    => 'woocommerce/product-summary',
				'attrs'        => $attributes,
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			),
			array( 'postId' => $product_id )
		);

		return trim( $block->render() );
	}
}
