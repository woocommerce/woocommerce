<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\BlockTypes;

use WC_Helper_Product;
use WC_Unit_Test_Case;
use WP_HTML_Tag_Processor;

/**
 * Tests for the price ranges in the Price filter block.
 */
class ProductFilterPriceTest extends WC_Unit_Test_Case {

	/**
	 * Create products at $5, $20, $25 and $30.
	 */
	public function setUp(): void {
		parent::setUp();

		foreach ( array( 5, 20, 25, 30 ) as $price ) {
			WC_Helper_Product::create_simple_product(
				true,
				array(
					'regular_price' => $price,
					'price'         => $price,
				)
			);
		}
	}

	/**
	 * @testdox Should show each range with its product count, and hide ranges with no products.
	 */
	public function test_renders_price_ranges_with_counts(): void {
		$_SERVER['REQUEST_URI'] = '/shop/';

		$context = $this->get_price_context( $this->render_price_filter( array( 25, 10, 100 ) ) );

		// "$100 & up" has no products, so it is hidden.
		$this->assertSame(
			array(
				'Up to $10'  => 1,
				'$10 - $25'  => 2,
				'$25 - $100' => 2,
			),
			array_column( $context['items'], 'count', 'label' )
		);
	}

	/**
	 * @testdox Should select the range from the URL and show radio buttons.
	 */
	public function test_selects_range_matching_url(): void {
		$_SERVER['REQUEST_URI'] = '/shop/?min_price=10&max_price=25';

		$output   = $this->render_price_filter( array( 10, 25 ) );
		$context  = $this->get_price_context( $output );
		$selected = array_keys( array_filter( array_column( $context['items'], 'selected', 'label' ) ) );

		$this->assertSame( array( '$10 - $25' ), $selected );

		$processor = new WP_HTML_Tag_Processor( $output );
		$types     = array();
		while ( $processor->next_tag( array( 'class_name' => 'wc-block-product-filter-checkbox-list__input' ) ) ) {
			$types[] = $processor->get_attribute( 'type' );
		}
		$this->assertNotEmpty( $types );
		$this->assertSame( array( 'radio' ), array_values( array_unique( $types ) ) );
	}

	/**
	 * @testdox Should build ranges for a block that reads them, whatever the saved style says, and none for the Slider.
	 */
	public function test_builds_ranges_from_the_block_inside(): void {
		$_SERVER['REQUEST_URI'] = '/shop/';

		// A Dropdown added from the inserter, inside a Group, while the saved style still says Slider.
		$dropdown = $this->get_price_context(
			$this->render_price_filter(
				array( 25 ),
				array(
					'blockName'    => 'core/group',
					'attrs'        => array(),
					'innerBlocks'  => array( $this->make_block( 'woocommerce/dropdown' ) ),
					'innerHTML'    => '<div class="wp-block-group"></div>',
					'innerContent' => array( '<div class="wp-block-group">', null, '</div>' ),
				),
				array( 'displayStyle' => 'woocommerce/product-filter-price-slider' )
			)
		);
		$this->assertSame( array( 'Up to $25', '$25 & up' ), array_column( $dropdown['items'], 'label' ) );

		// The Slider reads only the lowest and highest price, even when the saved style says List.
		$slider = $this->get_price_context(
			$this->render_price_filter(
				array( 25 ),
				$this->make_block( 'woocommerce/product-filter-price-slider' ),
				array( 'displayStyle' => 'woocommerce/product-filter-checkbox-list' )
			)
		);
		$this->assertArrayNotHasKey( 'items', $slider );
		$this->assertEquals( 5, $slider['minRange'] );
		$this->assertEquals( 30, $slider['maxRange'] );

		// A List that belongs to another filter nested in the Price filter doesn't make it build ranges.
		$nested_filter                 = $this->make_block( 'woocommerce/product-filter-status' );
		$nested_filter['innerBlocks']  = array( $this->make_block( 'woocommerce/product-filter-checkbox-list' ) );
		$nested_filter['innerContent'] = array( null );
		$with_nested_filter            = $this->get_price_context(
			$this->render_price_filter(
				array( 25 ),
				array(
					'blockName'    => 'core/group',
					'attrs'        => array(),
					'innerBlocks'  => array( $this->make_block( 'woocommerce/product-filter-price-slider' ), $nested_filter ),
					'innerHTML'    => '<div class="wp-block-group"></div>',
					'innerContent' => array( '<div class="wp-block-group">', null, null, '</div>' ),
				)
			)
		);
		$this->assertArrayNotHasKey( 'items', $with_nested_filter );
	}

	/**
	 * Make a block with no inner blocks.
	 *
	 * @param string $name Block name.
	 * @return array
	 */
	private function make_block( string $name ): array {
		return array(
			'blockName'    => $name,
			'attrs'        => array(),
			'innerBlocks'  => array(),
			'innerHTML'    => '',
			'innerContent' => array(),
		);
	}

	/**
	 * Render a Product Filters block holding a Price filter.
	 *
	 * @param array      $price_ranges Prices where each range ends.
	 * @param array|null $style_block  Block inside the Price filter. Defaults to a List.
	 * @param array      $attributes   Other Price filter attributes.
	 * @return string
	 */
	private function render_price_filter( array $price_ranges, ?array $style_block = null, array $attributes = array() ): string {
		// The filters read the shop's main query, as on the Shop page.
		$GLOBALS['wp_query'] = new \WP_Query( array( 'post_type' => 'product' ) ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$price_block = array(
			'blockName'    => 'woocommerce/product-filter-price',
			'attrs'        => array(
				'priceRanges' => $price_ranges,
				'showCounts'  => true,
			) + $attributes,
			'innerBlocks'  => array( $style_block ?? $this->make_block( 'woocommerce/product-filter-checkbox-list' ) ),
			'innerHTML'    => '',
			'innerContent' => array( null ),
		);

		return ( new \WP_Block(
			array(
				'blockName'    => 'woocommerce/product-filters',
				'attrs'        => array( 'showFilterDrawer' => false ),
				'innerBlocks'  => array( $price_block ),
				'innerHTML'    => '',
				'innerContent' => array( null ),
			)
		) )->render();
	}

	/**
	 * Get the data the Price filter passes to its list or slider.
	 *
	 * @param string $output Rendered markup.
	 * @return array|null
	 */
	private function get_price_context( string $output ): ?array {
		$processor = new WP_HTML_Tag_Processor( $output );
		while ( $processor->next_tag() ) {
			$context = $processor->get_attribute( 'data-wp-context' );
			if ( is_string( $context ) && str_contains( $context, '"filterType":"price"' ) ) {
				return json_decode( $context, true );
			}
		}

		return null;
	}
}
