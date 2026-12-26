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

		$options = $this->get_option_texts( $markup );
		$this->assertSame( 'Red (3)', $options['red'] ?? null );
		$this->assertSame( 'Blue (0)', $options['blue'] ?? null );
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

		$this->assertSame( 'Red', $this->get_option_texts( $markup )['red'] ?? null );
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

	/**
	 * Get the text of each option that has a value, keyed by that value.
	 *
	 * @param string $markup Rendered markup.
	 * @return array<string, string> Option text by value.
	 */
	private function get_option_texts( string $markup ): array {
		$document                = new \DOMDocument();
		$previous_libxml_setting = libxml_use_internal_errors( true );
		$document->loadHTML( '<!DOCTYPE html><html><body>' . $markup . '</body></html>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous_libxml_setting );

		$texts = array();
		foreach ( $document->getElementsByTagName( 'option' ) as $option ) {
			if ( '' !== $option->getAttribute( 'value' ) ) {
				$texts[ $option->getAttribute( 'value' ) ] = trim( $option->textContent ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode defines this public property name.
			}
		}

		return $texts;
	}
}
