<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\BlockTypes;

use WC_Unit_Test_Case;
use WP_HTML_Tag_Processor;

/**
 * Tests for the Product Filter Removable Chips block type.
 */
class ProductFilterRemovableChipsTest extends WC_Unit_Test_Case {

	/**
	 * @testdox Border styles, including per-side colors, go on each chip.
	 * @covers \Automattic\WooCommerce\Blocks\BlockTypes\ProductFilterRemovableChips::render
	 */
	public function test_border_styles_apply_to_each_chip(): void {
		$block = new \WP_Block(
			array(
				'blockName'    => 'woocommerce/product-filter-removable-chips',
				'attrs'        => array(
					'style' => array(
						'border' => array(
							'color'  => '#e63946',
							'radius' => '12px',
							'width'  => '3px',
							'top'    => array(
								'color' => '#0000ff',
								'width' => '4px',
							),
						),
					),
				),
				'innerContent' => array( '<div class="wp-block-woocommerce-product-filter-removable-chips wc-block-product-filter-removable-chips"></div>' ),
			),
			array(
				'woocommerce/removableItems' => array(
					'items' => array(
						array(
							'id'    => 'color-blue',
							'type'  => 'Color',
							'label' => 'Blue',
						),
					),
				),
			)
		);

		$processor = new WP_HTML_Tag_Processor( $block->render() );
		$this->assertTrue( $processor->next_tag( array( 'class_name' => 'wc-block-product-filter-removable-chips__item' ) ) );
		$item_style = (string) $processor->get_attribute( 'style' );

		$this->assertStringContainsString( 'border-radius:12px', $item_style );
		$this->assertStringContainsString( 'border-width:3px', $item_style );
		$this->assertStringContainsString( 'border-top-width:4px', $item_style );
		$this->assertStringContainsString( 'border-color:#e63946', $item_style );
		$this->assertStringContainsString( 'border-top-color:#0000ff', $item_style );
	}
}
