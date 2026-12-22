<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\BlockTypes;

use WC_Unit_Test_Case;
use WP_HTML_Tag_Processor;

/**
 * Tests for the Product Filter Checkbox List block type.
 */
class ProductFilterCheckboxListTest extends WC_Unit_Test_Case {

	/**
	 * @testdox Should show radio buttons in one group with single select.
	 */
	public function test_single_selection_shows_radio_buttons(): void {
		$inputs = $this->get_inputs( $this->render_list( 'single' ) );

		$this->assertGreaterThanOrEqual( 2, count( $inputs ) );
		$this->assertSame( array( 'radio' ), array_unique( array_column( $inputs, 'type' ) ) );
		$names = array_unique( array_column( $inputs, 'name' ) );
		$this->assertCount( 1, $names, 'Radio buttons must share a name, so selecting one clears the other.' );
		$this->assertNotEmpty( $names[0] );

		// The first option is "All", selected while no option is.
		$this->assertSame( '', $inputs[0]['value'] );
		$this->assertTrue( $inputs[0]['checked'] );
		$this->assertStringContainsString( '>All<', $this->render_list( 'single' ) );
	}

	/**
	 * Selections where the filter is active, so "All" must not be selected.
	 *
	 * @return array<string, array<mixed>>
	 */
	public function provider_active_selections(): array {
		return array(
			'active value with no option in the list' => array(
				array(
					'selectedItems' => array(
						array(
							'id'       => 'item-green',
							'label'    => 'Green',
							'value'    => 'green',
							'selected' => true,
						),
					),
				),
			),
			'parent without selected items'           => array( array(), 'blue' ),
		);
	}

	/**
	 * @testdox Should not select "All" while the filter has an active value.
	 * @dataProvider provider_active_selections
	 *
	 * @param array  $context        Extra selectable items context.
	 * @param string $selected_value Value of the option marked selected, if any.
	 */
	public function test_single_selection_all_is_not_selected_while_filter_is_active( array $context, string $selected_value = '' ): void {
		$inputs = $this->get_inputs( $this->render_list( 'single', $context, $selected_value ) );

		$this->assertSame( '', $inputs[0]['value'] );
		$this->assertFalse( $inputs[0]['checked'] );
	}

	/**
	 * @testdox Should keep showing checkboxes with multiple select.
	 */
	public function test_multiple_selection_shows_checkboxes(): void {
		$inputs = $this->get_inputs( $this->render_list( 'multiple' ) );

		$this->assertGreaterThanOrEqual( 2, count( $inputs ) );
		$this->assertSame( array( 'checkbox' ), array_unique( array_column( $inputs, 'type' ) ) );
		$this->assertStringNotContainsString( '>All<', $this->render_list( 'multiple' ) );
	}

	/**
	 * Render the Checkbox List block with two options.
	 *
	 * @param string $selection_mode Either "single" or "multiple".
	 * @param array  $context        Extra selectable items context.
	 * @param string $selected_value Value of the option to mark selected, if any.
	 * @return string Rendered markup.
	 */
	private function render_list( string $selection_mode, array $context = array(), string $selected_value = '' ): string {
		$block = new \WP_Block(
			array(
				'blockName'    => 'woocommerce/product-filter-checkbox-list',
				'attrs'        => array(),
				'innerContent' => array(),
			),
			array(
				'woocommerce/selectableItems' => $context + array(
					'items'          => array(
						array(
							'id'       => 'item-red',
							'label'    => 'Red',
							'value'    => 'red',
							'selected' => 'red' === $selected_value,
						),
						array(
							'id'       => 'item-blue',
							'label'    => 'Blue',
							'value'    => 'blue',
							'selected' => 'blue' === $selected_value,
						),
					),
					'selectionMode'  => $selection_mode,
					'storeNamespace' => 'woocommerce/product-filters',
				),
			)
		);

		return $block->render();
	}

	/**
	 * Get the type and name of each option input.
	 *
	 * @param string $markup Rendered markup.
	 * @return array List of arrays with `type`, `name`, `value` and `checked` keys.
	 */
	private function get_inputs( string $markup ): array {
		$processor = new WP_HTML_Tag_Processor( $markup );
		$inputs    = array();
		while ( $processor->next_tag( array( 'class_name' => 'wc-block-product-filter-checkbox-list__input' ) ) ) {
			$inputs[] = array(
				'type'    => $processor->get_attribute( 'type' ),
				'name'    => $processor->get_attribute( 'name' ),
				'value'   => $processor->get_attribute( 'value' ),
				'checked' => null !== $processor->get_attribute( 'checked' ),
			);
		}

		return $inputs;
	}
}
