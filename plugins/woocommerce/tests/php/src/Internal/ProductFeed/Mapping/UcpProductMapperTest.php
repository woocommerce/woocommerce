<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\ProductFeed\Mapping;

use Automattic\WooCommerce\Internal\ProductFeed\Mapping\ProductShapeMapperInterface;
use Automattic\WooCommerce\Internal\ProductFeed\Mapping\UcpProductMapper;
use WC_Helper_Product;

/**
 * Tests for the UCP product shape mapper.
 */
class UcpProductMapperTest extends \WC_Unit_Test_Case {
	/**
	 * @testdox The mapper should be consumable through the delivery-agnostic shape contract.
	 */
	public function test_is_a_product_shape_mapper(): void {
		$this->assertInstanceOf( ProductShapeMapperInterface::class, new UcpProductMapper() );
	}

	/**
	 * @testdox Mapping a simple product should express every amount as integer minor units.
	 */
	public function test_maps_amounts_to_integer_minor_units(): void {
		$product = WC_Helper_Product::create_simple_product(
			true,
			array(
				'regular_price' => '19.99',
				'sale_price'    => '14.50',
				'price'         => '14.50',
			)
		);

		$mapped = ( new UcpProductMapper( 'USD' ) )->map_product( $product );

		$this->assertSame( 1450, $mapped['price_range']['min']['amount'] );
		$this->assertSame( 'USD', $mapped['price_range']['min']['currency'] );
		$this->assertSame( 1999, $mapped['list_price_range']['max']['amount'] );
		$this->assertSame( 1450, $mapped['variants'][0]['price']['amount'] );
	}

	/**
	 * A variable product with no enabled variation cannot satisfy the catalog schema,
	 * which requires at least one variant, so it must be reported as ineligible.
	 *
	 * @testdox A variable product with no enabled variation should not be catalog-eligible.
	 */
	public function test_variable_product_without_enabled_variations_is_ineligible(): void {
		$mapper   = new UcpProductMapper( 'USD' );
		$variable = WC_Helper_Product::create_variation_product();

		$this->assertTrue( $mapper->has_catalog_variants( $variable ) );

		// Disabling a variation sets it private; saving through the CRUD layer
		// invalidates the parent's cached children list.
		foreach ( $variable->get_children() as $child_id ) {
			$variation = wc_get_product( $child_id );
			$variation->set_status( 'private' );
			$variation->save();
		}

		$variable = wc_get_product( $variable->get_id() );

		$this->assertFalse( $mapper->has_catalog_variants( $variable ) );
		$this->assertSame( array(), $mapper->map_products( array( $variable ) ) );
	}

	/**
	 * A sale price outside its scheduled window is not the effective price, so
	 * advertising it as a list price would render a strikethrough equal to the price.
	 *
	 * @testdox A simple product whose sale window has passed should carry no list price.
	 */
	public function test_expired_sale_yields_no_list_price(): void {
		$product = WC_Helper_Product::create_simple_product(
			true,
			array(
				'regular_price'     => '72.22',
				'sale_price'        => '45.00',
				'date_on_sale_from' => time() - 20 * DAY_IN_SECONDS,
				'date_on_sale_to'   => time() - 10 * DAY_IN_SECONDS,
			)
		);

		$mapped = ( new UcpProductMapper( 'USD' ) )->map_product( $product );

		$this->assertSame( 7222, $mapped['price_range']['min']['amount'] );
		$this->assertArrayNotHasKey( 'list_price_range', $mapped );
		$this->assertArrayNotHasKey( 'list_price', $mapped['variants'][0] );
	}

	/**
	 * `get_variation_prices()` rewrites `sale_price` to the regular price when a sale
	 * is not active, so only the effective `price` distinguishes a real discount.
	 *
	 * @testdox A variable product should carry list prices only for variations on sale now.
	 */
	public function test_variable_product_list_prices_follow_active_sales_only(): void {
		$variable = new \WC_Product_Variable();
		$variable->set_name( 'Variable Sale Windows' );
		$variable->set_status( 'publish' );
		$variable->set_attributes( array( WC_Helper_Product::create_product_attribute_object( 'size', array( 'small', 'medium', 'large' ) ) ) );
		$parent_id = $variable->save();

		// Active sale, sale that has expired, and sale that has not started.
		$windows = array(
			'small'  => array( '100', '80', null, null ),
			'medium' => array( '200', '150', time() - 20 * DAY_IN_SECONDS, time() - 10 * DAY_IN_SECONDS ),
			'large'  => array( '300', '250', time() + 10 * DAY_IN_SECONDS, time() + 20 * DAY_IN_SECONDS ),
		);

		foreach ( $windows as $size => $window ) {
			$variation = new \WC_Product_Variation();
			$variation->set_parent_id( $parent_id );
			$variation->set_attributes( array( 'pa_size' => $size ) );
			$variation->set_regular_price( $window[0] );
			$variation->set_sale_price( $window[1] );
			$variation->set_date_on_sale_from( $window[2] );
			$variation->set_date_on_sale_to( $window[3] );
			$variation->set_status( 'publish' );
			$variation->save();
		}

		\WC_Product_Variable::sync( $parent_id );
		wc_delete_product_transients( $parent_id );

		$mapped = ( new UcpProductMapper( 'USD' ) )->map_product( wc_get_product( $parent_id ) );

		$this->assertSame( 8000, $mapped['price_range']['min']['amount'] );
		$this->assertSame( 30000, $mapped['price_range']['max']['amount'] );

		// The range spans every regular price, because one variation is genuinely discounted.
		$this->assertSame( 10000, $mapped['list_price_range']['min']['amount'] );
		$this->assertSame( 30000, $mapped['list_price_range']['max']['amount'] );

		$list_prices = array();
		foreach ( $mapped['variants'] as $variant ) {
			$list_prices[ $variant['price']['amount'] ] = $variant['list_price']['amount'] ?? null;
		}

		$this->assertSame( 10000, $list_prices[8000] );
		$this->assertNull( $list_prices[20000] );
		$this->assertNull( $list_prices[30000] );
	}

	/**
	 * `description.plain` is declared plain text, so entities left in it would
	 * reach a shopper literally as `&nbsp;` or `&amp;`.
	 *
	 * @testdox A plain description should be decoded and free of HTML entities.
	 */
	public function test_description_decodes_html_entities(): void {
		$product = WC_Helper_Product::create_simple_product( false );
		$product->set_short_description( 'Rich &amp; smooth &mdash; 100&nbsp;% arabica <strong>bold</strong>' );
		$product->save();

		$mapped = ( new UcpProductMapper( 'USD' ) )->map_product( $product );

		$this->assertSame( "Rich & smooth \u{2014} 100 % arabica bold", $mapped['description']['plain'] );
		$this->assertStringNotContainsString( "\u{A0}", $mapped['description']['plain'] );
	}

	/**
	 * @testdox A description of only non-breaking spaces should map to an empty string.
	 */
	public function test_description_of_entities_only_is_trimmed_to_empty(): void {
		$product = WC_Helper_Product::create_simple_product( false );
		$product->set_short_description( "&nbsp;\r\n\r\n&nbsp;" );
		$product->save();

		$mapped = ( new UcpProductMapper( 'USD' ) )->map_product( $product );

		$this->assertSame( '', $mapped['description']['plain'] );
	}

	/**
	 * UCP requires `selected` to describe the variants returned, so an
	 * unmatched selection is relaxed from its last option rather than echoed.
	 *
	 * @testdox A selection matching no variation should be relaxed and reported as relaxed.
	 */
	public function test_detail_selection_is_relaxed_until_a_variation_matches(): void {
		$variable = new \WC_Product_Variable();
		$variable->set_name( 'Relaxed Selection' );
		$variable->set_status( 'publish' );
		$variable->set_attributes( array( WC_Helper_Product::create_product_attribute_object( 'size', array( 'small', 'large' ) ) ) );
		$parent_id = $variable->save();

		foreach ( array( 'small', 'large' ) as $size ) {
			$variation = new \WC_Product_Variation();
			$variation->set_parent_id( $parent_id );
			$variation->set_attributes( array( 'pa_size' => $size ) );
			$variation->set_regular_price( '10' );
			$variation->set_status( 'publish' );
			$variation->save();
		}

		\WC_Product_Variable::sync( $parent_id );
		$mapper  = new UcpProductMapper( 'USD' );
		$product = wc_get_product( $parent_id );

		$size  = array(
			'name'  => 'size',
			'label' => 'large',
		);
		$color = array(
			'name'  => 'color',
			'label' => 'red',
		);

		$mapped = $mapper->map_detail_product( $product, array( $size, $color ) );
		$this->assertSame( array( $size ), $mapped['selected'] );
		$this->assertCount( 1, $mapped['variants'] );

		$mapped = $mapper->map_detail_product(
			$product,
			array(
				array(
					'name'  => 'size',
					'label' => 'medium',
				),
			)
		);
		$this->assertSame( array(), $mapped['selected'] );
		$this->assertCount( 2, $mapped['variants'] );
	}

	/**
	 * @testdox A request with no selection should report the featured variation's options as selected.
	 */
	public function test_detail_without_selection_reports_the_featured_variation(): void {
		$variable = new \WC_Product_Variable();
		$variable->set_name( 'Default Selection' );
		$variable->set_status( 'publish' );
		$variable->set_attributes( array( WC_Helper_Product::create_product_attribute_object( 'size', array( 'small', 'large' ) ) ) );
		$parent_id = $variable->save();

		$ids = array();
		foreach ( array( 'small', 'large' ) as $size ) {
			$variation = new \WC_Product_Variation();
			$variation->set_parent_id( $parent_id );
			$variation->set_attributes( array( 'pa_size' => $size ) );
			$variation->set_regular_price( '10' );
			$variation->set_status( 'publish' );
			$ids[ $size ] = $variation->save();
		}

		\WC_Product_Variable::sync( $parent_id );
		$mapper = new UcpProductMapper( 'USD' );

		$mapped = $mapper->map_detail_product( wc_get_product( $parent_id ) );
		$this->assertSame( 'small', $mapped['selected'][0]['label'] );
		$this->assertSame( (string) $ids['small'], $mapped['variants'][0]['id'] );

		// An integer variation id, as the parameter used to be, still names the variation.
		$mapped = $mapper->map_detail_product( wc_get_product( $parent_id ), array(), $ids['large'] );
		$this->assertSame( (string) $ids['large'], $mapped['variants'][0]['id'] );

		$product = wc_get_product( $parent_id );
		$product->set_default_attributes( array( 'pa_size' => 'large' ) );
		$product->save();

		$mapped = $mapper->map_detail_product( wc_get_product( $parent_id ) );
		$this->assertSame( 'large', $mapped['selected'][0]['label'] );
		$this->assertSame( (string) $ids['large'], $mapped['variants'][0]['id'] );
		$this->assertCount( 2, $mapped['variants'] );
	}

	/**
	 * @testdox The featured variation should come from the variants left after the returned prices are filtered.
	 */
	public function test_detail_features_a_variation_the_returned_prices_keep(): void {
		$variable = new \WC_Product_Variable();
		$variable->set_name( 'Featured In Range' );
		$variable->set_status( 'publish' );
		$variable->set_attributes( array( WC_Helper_Product::create_product_attribute_object( 'size', array( 'small', 'large' ) ) ) );
		$parent_id = $variable->save();

		$ids = array();
		foreach ( array(
			'small' => '10',
			'large' => '12',
		) as $size => $price ) {
			$variation = new \WC_Product_Variation();
			$variation->set_parent_id( $parent_id );
			$variation->set_attributes( array( 'pa_size' => $size ) );
			$variation->set_regular_price( $price );
			$variation->set_status( 'publish' );
			$ids[ $size ] = $variation->save();
		}

		\WC_Product_Variable::sync( $parent_id );

		// The cached price list keeps small at 10; its returned price is 20.
		$raise_small = function ( $price, $variation ) use ( $ids ) {
			return $variation->get_id() === $ids['small'] ? '20' : $price;
		};
		add_filter( 'woocommerce_product_variation_get_price', $raise_small, 10, 2 );

		$mapper = new UcpProductMapper( 'USD' );
		$mapper->begin_response( array( 'max' => 1500 ) );
		$mapped = $mapper->map_detail_product( wc_get_product( $parent_id ) );

		remove_filter( 'woocommerce_product_variation_get_price', $raise_small, 10 );

		$this->assertSame( array( (string) $ids['large'] ), array_column( $mapped['variants'], 'id' ) );
		$this->assertSame( 'large', $mapped['selected'][0]['label'] );
	}

	/**
	 * The storefront treats an "Any" variation attribute as a wildcard and
	 * `options` advertises every term for it, so a selection must match it too.
	 *
	 * @testdox A variation left as "Any" for an attribute should match every selection of it.
	 */
	public function test_detail_selection_matches_any_variations(): void {
		$variable = new \WC_Product_Variable();
		$variable->set_name( 'Any Color' );
		$variable->set_status( 'publish' );
		$variable->set_attributes(
			array(
				WC_Helper_Product::create_product_attribute_object( 'size', array( 'small', 'large' ) ),
				WC_Helper_Product::create_product_attribute_object( 'color', array( 'red', 'blue' ) ),
			)
		);
		$parent_id = $variable->save();

		foreach ( array( 'small', 'large' ) as $size ) {
			$variation = new \WC_Product_Variation();
			$variation->set_parent_id( $parent_id );
			$variation->set_attributes(
				array(
					'pa_size'  => $size,
					'pa_color' => '',
				)
			);
			$variation->set_regular_price( '10' );
			$variation->set_status( 'publish' );
			$variation->save();
		}

		\WC_Product_Variable::sync( $parent_id );

		$selected = array(
			array(
				'name'  => 'color',
				'label' => 'red',
			),
			array(
				'name'  => 'size',
				'label' => 'large',
			),
		);
		$mapped   = ( new UcpProductMapper( 'USD' ) )->map_detail_product( wc_get_product( $parent_id ), $selected );

		$this->assertSame( $selected, $mapped['selected'] );
		$this->assertCount( 1, $mapped['variants'] );
		$this->assertCount( 2, $mapped['options'][1]['values'] );
	}

	/**
	 * Agents compare titles, SKUs and option labels literally, so the storefront
	 * HTML formatter must not reach them and both option lists must agree.
	 *
	 * @testdox Mapped strings should be raw and option labels should be term names on both lists.
	 */
	public function test_strings_are_raw_and_option_labels_are_term_names(): void {
		$variable = new \WC_Product_Variable();
		$variable->set_name( 'Frame 10x20 "Classic"' );
		$variable->set_status( 'publish' );
		$variable->set_attributes( array( WC_Helper_Product::create_product_attribute_object( 'size', array( 'Extra Large' ) ) ) );
		$parent_id = $variable->save();

		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $parent_id );
		$variation->set_attributes( array( 'pa_size' => 'extra-large' ) );
		$variation->set_regular_price( '10' );
		$variation->set_sku( 'FRAME-10x20' );
		$variation->set_status( 'publish' );
		$variation->save();

		\WC_Product_Variable::sync( $parent_id );

		$mapped = ( new UcpProductMapper( 'USD' ) )->map_product( wc_get_product( $parent_id ) );

		$this->assertSame( 'Frame 10x20 "Classic"', $mapped['title'] );
		$this->assertSame( 'FRAME-10x20', $mapped['variants'][0]['sku'] );
		$this->assertSame(
			array(
				array(
					'name'   => 'size',
					'values' => array( array( 'label' => 'Extra Large' ) ),
				),
			),
			$mapped['options']
		);
		$this->assertSame(
			array(
				array(
					'name'  => 'size',
					'label' => 'Extra Large',
				),
			),
			$mapped['variants'][0]['options']
		);
	}

	/**
	 * Agents match offers across stores by GTIN, so a valid one must reach the
	 * variant, normalized to digits, and an invalid one must not.
	 *
	 * @testdox A valid GTIN should be sent as a variant barcode and an invalid one should be left out.
	 */
	public function test_valid_gtin_is_sent_as_a_variant_barcode(): void {
		$mapper = new UcpProductMapper( 'USD' );

		$product = WC_Helper_Product::create_simple_product();
		$product->set_global_unique_id( '4006-3813-3393-1' );
		$product->save();

		$this->assertSame(
			array(
				array(
					'type'  => 'GTIN',
					'value' => '4006381333931',
				),
			),
			$mapper->map_product( $product )['variants'][0]['barcodes']
		);

		$product->set_global_unique_id( '4006381333932' );
		$product->save();

		$this->assertSame( '4006381333932', $mapper->map_product( $product )['variants'][0]['barcodes'][0]['value'], 'WooCommerce\'s own GTIN is sent as the product page prints it, check digit or not' );

		$product->set_global_unique_id( '12345' );
		$product->save();

		$this->assertArrayNotHasKey( 'barcodes', $mapper->map_product( $product )['variants'][0] );
	}

	/**
	 * @testdox A GTIN kept by a barcode plugin should be sent when WooCommerce's GTIN field is empty, and WooCommerce's should win when both are set.
	 */
	public function test_barcode_plugin_gtin_is_sent(): void {
		$mapper  = new UcpProductMapper( 'USD' );
		$product = WC_Helper_Product::create_simple_product();
		$product->update_meta_data( '_alg_ean', '4006381333931' );
		$product->save();

		$this->assertSame( '4006381333931', $mapper->map_product( $product )['variants'][0]['barcodes'][0]['value'] );

		$product->update_meta_data( '_alg_ean', '4006381333932' );
		$product->save();
		$this->assertArrayNotHasKey( 'barcodes', $mapper->map_product( $product )['variants'][0], 'A plugin barcode with a bad check digit is left out' );

		$product->update_meta_data( '_alg_ean', 'EAN:4006381333931' );
		$product->save();
		$this->assertArrayNotHasKey( 'barcodes', $mapper->map_product( $product )['variants'][0], 'A plugin barcode with letters is left out, as readiness calls it invalid' );

		$product->set_global_unique_id( '036000291452' );
		$product->save();

		$this->assertSame( '036000291452', $mapper->map_product( $product )['variants'][0]['barcodes'][0]['value'] );
	}

	/**
	 * @testdox Each variation should send its own GTIN, not the parent's.
	 */
	public function test_variation_sends_its_own_gtin(): void {
		$variable = WC_Helper_Product::create_variation_product();
		$variable->set_global_unique_id( '96385074' );
		$variable->save();

		$children = $variable->get_children();
		$own      = wc_get_product( $children[0] );
		$own->set_global_unique_id( '4006381333931' );
		$own->save();

		// Keyed by variation: one with "Any" attributes yields several variants, all alike here.
		$variants = array();
		foreach ( ( new UcpProductMapper( 'USD' ) )->map_product( wc_get_product( $variable->get_id() ) )['variants'] as $variant ) {
			$variants[ (int) $variant['id'] ] = $variant;
		}

		$this->assertSame( '4006381333931', $variants[ $children[0] ]['barcodes'][0]['value'] );
		$this->assertArrayNotHasKey( 'barcodes', $variants[ $children[1] ] );
	}

	/**
	 * @testdox Each variation should send its own stock status, and a backordered one should stay available.
	 */
	public function test_variation_sends_its_own_stock_status(): void {
		$variable = WC_Helper_Product::create_variation_product();
		$children = $variable->get_children();
		foreach ( array( 'instock', 'outofstock', 'onbackorder' ) as $index => $stock_status ) {
			$variation = wc_get_product( $children[ $index ] );
			$variation->set_stock_status( $stock_status );
			$variation->save();
		}

		// Keyed by variation: one with "Any" attributes yields several variants, all alike here.
		$availability = array();
		foreach ( ( new UcpProductMapper( 'USD' ) )->map_product( wc_get_product( $variable->get_id() ) )['variants'] as $variant ) {
			$availability[ (int) $variant['id'] ] = $variant['availability'];
		}

		$this->assertSame(
			array(
				'available' => true,
				'status'    => 'in_stock',
			),
			$availability[ $children[0] ]
		);
		$this->assertSame(
			array(
				'available' => false,
				'status'    => 'out_of_stock',
			),
			$availability[ $children[1] ]
		);
		$this->assertSame(
			array(
				'available' => true,
				'status'    => 'backorder',
			),
			$availability[ $children[2] ]
		);
	}
}
