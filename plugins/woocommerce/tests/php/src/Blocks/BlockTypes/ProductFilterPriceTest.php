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
	 * @testdox Should keep a URL price that matches no range as a hidden selected item, so "All" isn't selected.
	 */
	public function test_keeps_url_price_without_range_selected(): void {
		$_SERVER['REQUEST_URI'] = '/shop/?min_price=15&max_price=30';

		$output  = $this->render_price_filter( array( 10, 25 ) );
		$context = $this->get_price_context( $output );
		$item    = array_values( array_filter( $context['items'], fn( $item ) => '15|30' === $item['value'] ) );

		$this->assertCount( 1, $item );
		$this->assertTrue( $item[0]['selected'] );
		$this->assertTrue( $item[0]['hidden'] );
		$this->assertSame( '$15 - $30', $item[0]['label'] );

		$processor = new WP_HTML_Tag_Processor( $output );
		$processor->next_tag( array( 'class_name' => 'wc-block-product-filter-checkbox-list__input' ) );
		$this->assertSame( '', $processor->get_attribute( 'value' ), 'The first option is "All".' );
		$this->assertNull( $processor->get_attribute( 'checked' ) );
	}

	/**
	 * Render a Product Filters block holding a Price filter.
	 *
	 * @param array $price_ranges Prices where each range ends.
	 * @return string
	 */
	private function render_price_filter( array $price_ranges ): string {
		// The filters read the shop's main query, as on the Shop page.
		$GLOBALS['wp_query'] = new \WP_Query( array( 'post_type' => 'product' ) ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$price_block = array(
			'blockName'    => 'woocommerce/product-filter-price',
			'attrs'        => array(
				'displayStyle' => 'woocommerce/product-filter-checkbox-list',
				'priceRanges'  => $price_ranges,
				'showCounts'   => true,
			),
			'innerBlocks'  => array(
				array(
					'blockName'    => 'woocommerce/product-filter-checkbox-list',
					'attrs'        => array(),
					'innerBlocks'  => array(),
					'innerHTML'    => '',
					'innerContent' => array(),
				),
			),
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
