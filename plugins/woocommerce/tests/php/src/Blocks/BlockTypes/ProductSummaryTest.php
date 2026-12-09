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
	 * @testdox Block styles render once, on the element that also holds the summary class.
	 */
	public function test_styles_render_on_one_summary_element(): void {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_short_description( 'A warm beanie.' );
		$product->save();

		$html = $this->render_summary(
			$product->get_id(),
			array(
				'fontSize' => 'large',
				'showLink' => true,
				'linkText' => 'Read more',
				'style'    => array(
					'color'   => array( 'gradient' => 'linear-gradient(90deg,#f00 0%,#00f 100%)' ),
					'border'  => array(
						'radius' => 'var:preset|border-radius|md',
						'style'  => 'solid',
					),
					'spacing' => array( 'padding' => array( 'top' => '20px' ) ),
				),
			)
		);

		$tags = new WP_HTML_Tag_Processor( $html );
		$this->assertTrue( $tags->next_tag( 'div' ) );
		$this->assertTrue( $tags->has_class( 'wp-block-woocommerce-product-summary' ) );
		$this->assertTrue( $tags->has_class( 'wc-block-components-product-summary' ) );
		$this->assertTrue( $tags->has_class( 'has-font-size' ), 'The legacy has-font-size class is kept for preset font sizes.' );
		$this->assertTrue( $tags->has_class( 'has-large-font-size' ) );
		$style = (string) $tags->get_attribute( 'style' );
		$this->assertStringContainsString( 'background:linear-gradient(90deg,#f00 0%,#00f 100%)', $style );
		$this->assertStringContainsString( 'border-radius:var(--wp--preset--border-radius--md)', $style );
		$this->assertStringContainsString( 'padding-top:20px', $style );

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
