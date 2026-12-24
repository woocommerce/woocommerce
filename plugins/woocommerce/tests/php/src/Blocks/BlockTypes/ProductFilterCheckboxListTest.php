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
	 * @testdox Should keep showing checkboxes with multiple select.
	 */
	public function test_multiple_selection_shows_checkboxes(): void {
		$inputs = $this->get_inputs( $this->render_list( 'multiple' ) );

		$this->assertGreaterThanOrEqual( 2, count( $inputs ) );
		$this->assertSame( array( 'checkbox' ), array_unique( array_column( $inputs, 'type' ) ) );
		$this->assertStringNotContainsString( '>All<', $this->render_list( 'multiple' ) );
	}

	/**
	 * @testdox Should keep the label color of a List saved before the core text color support.
	 */
	public function test_label_color_saved_before_core_text_color_still_shows(): void {
		$custom = new WP_HTML_Tag_Processor( $this->render_list( 'multiple', array( 'customLabelElement' => '#c00000' ) ) );
		$custom->next_tag( array( 'class_name' => 'wp-block-woocommerce-product-filter-checkbox-list' ) );
		$this->assertStringContainsString( 'color:#c00000', (string) $custom->get_attribute( 'style' ) );
		$this->assertTrue( $custom->has_class( 'has-text-color' ) );

		$preset = new WP_HTML_Tag_Processor( $this->render_list( 'multiple', array( 'labelElement' => 'theme-7' ) ) );
		$preset->next_tag( array( 'class_name' => 'wp-block-woocommerce-product-filter-checkbox-list' ) );
		$this->assertTrue( $preset->has_class( 'has-text-color' ) );
		$this->assertTrue( $preset->has_class( 'has-theme-7-color' ) );

		$migrated = new WP_HTML_Tag_Processor(
			$this->render_list(
				'multiple',
				array(
					'customLabelElement' => '#c00000',
					'style'              => array( 'color' => array( 'text' => '#0000ff' ) ),
				)
			)
		);
		$migrated->next_tag( array( 'class_name' => 'wp-block-woocommerce-product-filter-checkbox-list' ) );
		$this->assertStringNotContainsString( '#c00000', (string) $migrated->get_attribute( 'style' ), 'The core text color wins over the old label color.' );
		$this->assertStringContainsString( 'color:#0000ff', (string) $migrated->get_attribute( 'style' ) );

		// Hand-edited markup can hold an array instead of a color. The List still renders.
		$this->assertStringContainsString( 'type="checkbox"', $this->render_list( 'multiple', array( 'labelElement' => array( 'red' ) ) ) );
		$this->assertStringContainsString( 'type="checkbox"', $this->render_list( 'multiple', array( 'customLabelElement' => array( 'red' ) ) ) );
	}

	/**
	 * Render the Checkbox List block with two options.
	 *
	 * @param string $selection_mode Either "single" or "multiple".
	 * @param array  $attributes     Block attributes.
	 * @return string Rendered markup.
	 */
	private function render_list( string $selection_mode, array $attributes = array() ): string {
		$block = new \WP_Block(
			array(
				'blockName'    => 'woocommerce/product-filter-checkbox-list',
				'attrs'        => $attributes,
				'innerContent' => array(),
			),
			array(
				'woocommerce/selectableItems' => array(
					'items'          => array(
						array(
							'id'       => 'item-red',
							'label'    => 'Red',
							'value'    => 'red',
							'selected' => false,
						),
						array(
							'id'       => 'item-blue',
							'label'    => 'Blue',
							'value'    => 'blue',
							'selected' => false,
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
