<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\BlockTypes;

use WC_Helper_Product;
use WC_Unit_Test_Case;
use WP_HTML_Tag_Processor;

/**
 * Tests for the price ranges display of the ProductFilterPrice block type.
 */
class ProductFilterPriceTest extends WC_Unit_Test_Case {

	/**
	 * Request URI before the test.
	 *
	 * @var string|null
	 */
	private $request_uri;

	/**
	 * Main query before the test.
	 *
	 * @var \WP_Query|null
	 */
	private $wp_query;

	/**
	 * Create products at $5, $20, $25 and $30.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->request_uri = $_SERVER['REQUEST_URI'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$this->wp_query    = $GLOBALS['wp_query'] ?? null;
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
	 * Restore the request URI and the main query.
	 */
	public function tearDown(): void {
		$GLOBALS['wp_query'] = $this->wp_query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		if ( null === $this->request_uri ) {
			unset( $_SERVER['REQUEST_URI'] );
		} else {
			$_SERVER['REQUEST_URI'] = $this->request_uri;
		}

		parent::tearDown();
	}

	/**
	 * @testdox Should list one range per split point, with inclusive edges and counts, and hide empty ranges.
	 */
	public function test_renders_price_ranges_with_counts(): void {
		$_SERVER['REQUEST_URI'] = '/shop/';

		$context = $this->get_price_context( $this->render_price_filter( array( 25, 10, 100 ) ) );

		$this->assertIsArray( $context, 'The price filter should expose its ranges.' );
		$labels = array_column( $context['items'], 'label' );
		$counts = array_column( $context['items'], 'count', 'label' );

		// "From $100" has no products, so it is hidden.
		$this->assertSame( array( 'Up to $10', '$10 - $25', '$25 - $100' ), $labels );
		$this->assertSame( 1, $counts['Up to $10'] );
		// The $25 product is in both ranges that touch $25, matching how min_price and max_price filter.
		$this->assertSame( 2, $counts['$10 - $25'] );
		$this->assertSame( 2, $counts['$25 - $100'] );
	}

	/**
	 * @testdox Should count products by the price shoppers see when the shop shows prices with tax.
	 */
	public function test_counts_use_displayed_prices_with_tax(): void {
		$_SERVER['REQUEST_URI'] = '/shop/';
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'no' );
		update_option( 'woocommerce_tax_display_shop', 'incl' );
		\WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => '',
				'tax_rate'          => '20.0000',
				'tax_rate_name'     => 'VAT',
				'tax_rate_priority' => 1,
				'tax_rate_class'    => '',
			)
		);

		// With 20% tax, the products show as $6, $24, $30 and $36.
		$context = $this->get_price_context( $this->render_price_filter( array( 10, 25, 100 ) ) );
		$counts  = array_column( $context['items'], 'count', 'label' );

		$this->assertSame(
			array(
				'Up to $10'  => 1,
				'$10 - $25'  => 1,
				'$25 - $100' => 2,
			),
			$counts
		);
	}

	/**
	 * @testdox Should select the range that matches the URL's min and max price, and use radio buttons.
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
	 * @testdox Should keep showing the slider for a Price filter saved before price ranges existed.
	 */
	public function test_without_display_style_renders_slider_only(): void {
		$_SERVER['REQUEST_URI'] = '/shop/';

		$output = $this->render_price_filter( array(), null );

		$this->assertStringContainsString( 'wc-block-product-filter-price-slider__range', $output );
		$this->assertStringNotContainsString( 'wc-block-product-filter-checkbox-list__input', $output );
	}

	/**
	 * Render a Product Filters block holding a Price filter.
	 *
	 * @param array       $price_ranges  Split points.
	 * @param string|null $display_style Display style, or null for none.
	 * @return string
	 */
	private function render_price_filter( array $price_ranges, ?string $display_style = 'woocommerce/product-filter-checkbox-list' ): string {
		// The filters read the shop's main query, as on the Shop page.
		$GLOBALS['wp_query'] = new \WP_Query( array( 'post_type' => 'product' ) ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$attributes = $price_ranges ? array(
			'priceRanges' => $price_ranges,
			'showCounts'  => true,
		) : array();
		if ( null !== $display_style ) {
			$attributes['displayStyle'] = $display_style;
		}

		$price_block = array(
			'blockName'    => 'woocommerce/product-filter-price',
			'attrs'        => $attributes,
			'innerBlocks'  => array(
				array(
					'blockName'    => $display_style ?? 'woocommerce/product-filter-price-slider',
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
	 * Get the interactivity context of the Price filter wrapper.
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
