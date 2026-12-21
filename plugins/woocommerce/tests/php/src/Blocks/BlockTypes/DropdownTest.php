<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\BlockTypes;

use WC_Unit_Test_Case;

/**
 * Tests for the Dropdown block type.
 */
class DropdownTest extends WC_Unit_Test_Case {

	/**
	 * @testdox Should show each option's product count in a single select.
	 */
	public function test_single_selection_shows_counts(): void {
		$markup = $this->render_dropdown(
			array(
				array(
					'id'    => 'item-red',
					'label' => 'Red',
					'value' => 'red',
					'count' => 3,
				),
				array(
					'id'    => 'item-blue',
					'label' => 'Blue',
					'value' => 'blue',
					'count' => 0,
				),
			)
		);

		$this->assertMatchesRegularExpression( '/value="red"[^>]*>\s*Red \(3\)\s*</', $markup );
		$this->assertMatchesRegularExpression( '/value="blue"[^>]*>\s*Blue \(0\)\s*</', $markup );
	}

	/**
	 * @testdox Should show only the label when items have no count.
	 */
	public function test_single_selection_without_counts_shows_label(): void {
		$markup = $this->render_dropdown(
			array(
				array(
					'id'    => 'item-red',
					'label' => 'Red',
					'value' => 'red',
				),
			)
		);

		$this->assertMatchesRegularExpression( '/value="red"[^>]*>\s*Red\s*</', $markup );
	}

	/**
	 * Render a single-select Dropdown block.
	 *
	 * @param array $items Selectable items.
	 * @return string Rendered markup.
	 */
	private function render_dropdown( array $items ): string {
		$block = new \WP_Block(
			array(
				'blockName'    => 'woocommerce/dropdown',
				'attrs'        => array(),
				'innerContent' => array(),
			),
			array(
				'woocommerce/selectableItems' => array(
					'items'          => $items,
					'selectionMode'  => 'single',
					'storeNamespace' => 'woocommerce/product-filters',
				),
			)
		);

		return $block->render();
	}
}
