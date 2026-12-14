<?php

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\BlockTypes;

use Automattic\WooCommerce\Tests\Blocks\Helpers\FixtureData;
use WC_Helper_Product;

/**
 * Tests for the ProductAverageRating block type.
 */
class ProductAverageRatingTest extends \WP_UnitTestCase {
	/**
	 * @testdox Product Average Rating shows the rating of the Single Product block's product.
	 */
	public function test_renders_product_rating(): void {
		$product  = WC_Helper_Product::create_simple_product();
		$fixtures = new FixtureData();
		$fixtures->add_product_review( $product->get_id(), 5 );
		$fixtures->add_product_review( $product->get_id(), 4 );

		$html = do_blocks(
			sprintf(
				'<!-- wp:woocommerce/single-product {"productId":%d} --><div>
				<!-- wp:woocommerce/product-average-rating /-->
				</div><!-- /wp:woocommerce/single-product -->',
				$product->get_id()
			)
		);

		$this->assertStringContainsString( '>4.50</div>', $html );
	}
}
