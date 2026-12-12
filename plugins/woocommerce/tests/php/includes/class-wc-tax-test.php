<?php
/**
 * Class WC_Tax_Test file.
 *
 * @package WooCommerce\Tests\Includes
 */

declare( strict_types=1 );

/**
 * Unit tests for the WC_Tax class get_shipping_tax_rates method and related functionality.
 * Covers edge case bug from https://github.com/woocommerce/woocommerce/issues/58757
 */
class WC_Tax_Test extends WC_Unit_Test_Case {

	/**
	 * Set up test.
	 */
	public function setUp(): void {
		parent::setUp();

		// Clear any existing tax rates and settings.
		$this->clean_up_tax_rates();

		update_option( 'woocommerce_calc_taxes', 'yes' );

		// Ensure required tax classes exist for testing.
		$this->ensure_tax_classes_exist();

		// Clear cart.
		WC()->cart->empty_cart();
	}

	/**
	 * Helper method to clean up all tax rates.
	 */
	private function clean_up_tax_rates() {
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_tax_rate_locations" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_tax_rates" );
		wp_cache_flush();
		\WC_Cache_Helper::invalidate_cache_group( 'taxes' );
	}

	/**
	 * Ensure required tax classes exist for testing.
	 * Creates them only if they don't already exist.
	 */
	private function ensure_tax_classes_exist() {
		$existing_tax_class_slugs = WC_Tax::get_tax_class_slugs();

		// Check and create reduced-rate tax class if needed.
		if ( ! in_array( 'reduced-rate', $existing_tax_class_slugs, true ) ) {
			WC_Tax::create_tax_class( 'Reduced rate', 'reduced-rate' );
		}

		// Check and create zero-rate tax class if needed.
		if ( ! in_array( 'zero-rate', $existing_tax_class_slugs, true ) ) {
			WC_Tax::create_tax_class( 'Zero rate', 'zero-rate' );
		}
	}

	/**
	 * Helper method to create a product with specified tax class.
	 *
	 * @param string $tax_class Tax class slug ('' for standard, 'reduced-rate', etc).
	 * @param string $name Product name.
	 * @return WC_Product_Simple
	 */
	private function create_product_with_tax_class( $tax_class = '', $name = 'Test Product' ) {
		$product = new WC_Product_Simple();
		$product->set_name( $name );
		$product->set_regular_price( 10.00 );
		$product->set_tax_class( $tax_class );
		$product->save();

		return $product;
	}

	/**
	 * Test get_shipping_tax_rates returns correct rates for standard tax class.
	 */
	public function test_get_shipping_tax_rates_with_standard_tax_class() {
		// Create a standard tax rate with shipping enabled.
		$tax_rate = array(
			'tax_rate_country'  => '',
			'tax_rate_state'    => '',
			'tax_rate'          => '10.0000',
			'tax_rate_name'     => 'Test Sales Tax',
			'tax_rate_priority' => '1',
			'tax_rate_compound' => '0',
			'tax_rate_shipping' => '1',
			'tax_rate_order'    => '1',
			'tax_rate_class'    => '',
		);

		$tax_rate_id = WC_Tax::_insert_tax_rate( $tax_rate );

		// Set shipping tax class to inherit.
		update_option( 'woocommerce_shipping_tax_class', 'inherit' );

		// Create product with standard tax class and add to cart.
		$product = $this->create_product_with_tax_class( '', 'Standard Tax Product' );
		WC()->cart->add_to_cart( $product->get_id(), 1 );

		$shipping_rates = WC_Tax::get_shipping_tax_rates();

		$this->assertArrayHasKey( $tax_rate_id, $shipping_rates );
		$this->assertEquals( '10.0000', $shipping_rates[ $tax_rate_id ]['rate'] );
		$this->assertEquals( 'Test Sales Tax', $shipping_rates[ $tax_rate_id ]['label'] );
		$this->assertEquals( 'yes', $shipping_rates[ $tax_rate_id ]['shipping'] );

		WC_Tax::_delete_tax_rate( $tax_rate_id );
	}

	/**
	 * Test get_shipping_tax_rates with reduced rate tax class.
	 */
	public function test_get_shipping_tax_rates_with_reduced_tax_class() {
		// Create reduced rate tax with shipping enabled.
		$reduced_tax_rate = array(
			'tax_rate_country'  => '',
			'tax_rate_state'    => '',
			'tax_rate'          => '5.0000',
			'tax_rate_name'     => 'Reduced Tax',
			'tax_rate_priority' => '1',
			'tax_rate_compound' => '0',
			'tax_rate_shipping' => '1',
			'tax_rate_order'    => '1',
			'tax_rate_class'    => 'reduced-rate',
		);

		$reduced_tax_rate_id = WC_Tax::_insert_tax_rate( $reduced_tax_rate );

		// Set shipping tax class to inherit.
		update_option( 'woocommerce_shipping_tax_class', 'inherit' );

		// Create product with reduced rate tax class and add to cart.
		$product = $this->create_product_with_tax_class( 'reduced-rate', 'Reduced Rate Product' );
		WC()->cart->add_to_cart( $product->get_id(), 1 );

		$shipping_rates = WC_Tax::get_shipping_tax_rates();

		$this->assertArrayHasKey( $reduced_tax_rate_id, $shipping_rates );
		$this->assertEquals( '5.0000', $shipping_rates[ $reduced_tax_rate_id ]['rate'] );
		$this->assertEquals( 'Reduced Tax', $shipping_rates[ $reduced_tax_rate_id ]['label'] );

		WC_Tax::_delete_tax_rate( $reduced_tax_rate_id );
	}

	/**
	 * Test the correct behavior: when reduced rate items have no shipping tax rates,
	 * it should return empty array (no shipping tax) rather than falling back to standard rates.
	 * This tests the fix for https://github.com/woocommerce/woocommerce/issues/58757
	 */
	public function test_get_shipping_tax_rates_edge_case_no_reduced_shipping_rates() {
		// Create standard tax rate with shipping enabled.
		$standard_tax_rate = array(
			'tax_rate_country'  => '',
			'tax_rate_state'    => '',
			'tax_rate'          => '10.0000',
			'tax_rate_name'     => 'Standard Tax',
			'tax_rate_priority' => '1',
			'tax_rate_compound' => '0',
			'tax_rate_shipping' => '1',
			'tax_rate_order'    => '1',
			'tax_rate_class'    => '',
		);

		// Create reduced rate tax WITHOUT shipping enabled (shipping = 0).
		$reduced_tax_rate = array(
			'tax_rate_country'  => '',
			'tax_rate_state'    => '',
			'tax_rate'          => '5.0000',
			'tax_rate_name'     => 'Reduced Tax',
			'tax_rate_priority' => '1',
			'tax_rate_compound' => '0',
			'tax_rate_shipping' => '0', // This is the key - no shipping tax for reduced rate.
			'tax_rate_order'    => '1',
			'tax_rate_class'    => 'reduced-rate',
		);

		$standard_tax_rate_id = WC_Tax::_insert_tax_rate( $standard_tax_rate );
		$reduced_tax_rate_id  = WC_Tax::_insert_tax_rate( $reduced_tax_rate );

		// Set shipping tax class to inherit.
		update_option( 'woocommerce_shipping_tax_class', 'inherit' );

		// Create product with reduced rate tax class and add to cart (the problematic scenario).
		$product = $this->create_product_with_tax_class( 'reduced-rate', 'Reduced Rate Product' );
		WC()->cart->add_to_cart( $product->get_id(), 1 );

		$shipping_rates = WC_Tax::get_shipping_tax_rates();

		// The correct behavior: when reduced rate has no shipping tax enabled,
		// no shipping tax should be applied (empty array), not fall back to standard rates.
		$this->assertEmpty( $shipping_rates, 'Should return empty array when reduced rate has no shipping tax enabled' );

		WC_Tax::_delete_tax_rate( $standard_tax_rate_id );
		WC_Tax::_delete_tax_rate( $reduced_tax_rate_id );
	}

	/**
	 * Test get_shipping_tax_rates with explicit shipping tax class setting.
	 */
	public function test_get_shipping_tax_rates_with_explicit_shipping_tax_class() {
		// Create reduced rate tax with shipping enabled.
		$reduced_tax_rate = array(
			'tax_rate_country'  => '',
			'tax_rate_state'    => '',
			'tax_rate'          => '5.0000',
			'tax_rate_name'     => 'Reduced Tax',
			'tax_rate_priority' => '1',
			'tax_rate_compound' => '0',
			'tax_rate_shipping' => '1',
			'tax_rate_order'    => '1',
			'tax_rate_class'    => 'reduced-rate',
		);

		$reduced_tax_rate_id = WC_Tax::_insert_tax_rate( $reduced_tax_rate );

		// Set explicit shipping tax class (not inherit).
		update_option( 'woocommerce_shipping_tax_class', 'reduced-rate' );

		// Create product with standard tax class - should be ignored due to explicit setting.
		$product = $this->create_product_with_tax_class( '', 'Standard Tax Product' );
		WC()->cart->add_to_cart( $product->get_id(), 1 );

		$shipping_rates = WC_Tax::get_shipping_tax_rates();

		$this->assertArrayHasKey( $reduced_tax_rate_id, $shipping_rates );
		$this->assertEquals( '5.0000', $shipping_rates[ $reduced_tax_rate_id ]['rate'] );

		WC_Tax::_delete_tax_rate( $reduced_tax_rate_id );
	}

	/**
	 * Test get_shipping_tax_rates returns empty array when no taxable items.
	 */
	public function test_get_shipping_tax_rates_no_taxable_items() {
		// Set shipping tax class to inherit.
		update_option( 'woocommerce_shipping_tax_class', 'inherit' );

		// Create product with no tax status (non-taxable) and add to cart.
		$product = new WC_Product_Simple();
		$product->set_name( 'Non-taxable Product' );
		$product->set_regular_price( 10.00 );
		$product->set_tax_status( 'none' );
		$product->save();

		WC()->cart->add_to_cart( $product->get_id(), 1 );

		$shipping_rates = WC_Tax::get_shipping_tax_rates();

		$this->assertEmpty( $shipping_rates );
	}

	/**
	 * Test get_shipping_tax_rates with mixed tax classes prioritizes standard.
	 */
	public function test_get_shipping_tax_rates_mixed_tax_classes_prioritizes_standard() {
		// Create both standard and reduced rate taxes with shipping enabled.
		$standard_tax_rate = array(
			'tax_rate_country'  => '',
			'tax_rate_state'    => '',
			'tax_rate'          => '10.0000',
			'tax_rate_name'     => 'Standard Tax',
			'tax_rate_priority' => '1',
			'tax_rate_compound' => '0',
			'tax_rate_shipping' => '1',
			'tax_rate_order'    => '1',
			'tax_rate_class'    => '',
		);

		$reduced_tax_rate = array(
			'tax_rate_country'  => '',
			'tax_rate_state'    => '',
			'tax_rate'          => '5.0000',
			'tax_rate_name'     => 'Reduced Tax',
			'tax_rate_priority' => '1',
			'tax_rate_compound' => '0',
			'tax_rate_shipping' => '1',
			'tax_rate_order'    => '1',
			'tax_rate_class'    => 'reduced-rate',
		);

		$standard_tax_rate_id = WC_Tax::_insert_tax_rate( $standard_tax_rate );
		$reduced_tax_rate_id  = WC_Tax::_insert_tax_rate( $reduced_tax_rate );

		// Set shipping tax class to inherit.
		update_option( 'woocommerce_shipping_tax_class', 'inherit' );

		// Add products with mixed tax classes to cart.
		$standard_product = $this->create_product_with_tax_class( '', 'Standard Tax Product' );
		$reduced_product  = $this->create_product_with_tax_class( 'reduced-rate', 'Reduced Rate Product' );

		WC()->cart->add_to_cart( $standard_product->get_id(), 1 );
		WC()->cart->add_to_cart( $reduced_product->get_id(), 1 );

		$shipping_rates = WC_Tax::get_shipping_tax_rates();

		// Should prioritize standard tax class.
		$this->assertArrayHasKey( $standard_tax_rate_id, $shipping_rates );
		$this->assertEquals( '10.0000', $shipping_rates[ $standard_tax_rate_id ]['rate'] );

		WC_Tax::_delete_tax_rate( $standard_tax_rate_id );
		WC_Tax::_delete_tax_rate( $reduced_tax_rate_id );
	}

	/**
	 * Test get_shipping_tax_rates returns empty array for empty cart.
	 */
	public function test_get_shipping_tax_rates_empty_cart() {
		// Set shipping tax class to inherit.
		update_option( 'woocommerce_shipping_tax_class', 'inherit' );

		// Ensure cart is empty.
		WC()->cart->empty_cart();

		$shipping_rates = WC_Tax::get_shipping_tax_rates();

		$this->assertEmpty( $shipping_rates );
	}

	/**
	 * Test get_shipping_tax_class_from_cart_items returns standard for empty cart.
	 */
	public function test_get_shipping_tax_class_from_cart_items_empty_cart() {
		// Ensure cart is empty.
		WC()->cart->empty_cart();

		// Use reflection to test private method.
		$reflection = new ReflectionClass( 'WC_Tax' );
		$method     = $reflection->getMethod( 'get_shipping_tax_class_from_cart_items' );
		$method->setAccessible( true );

		$result = $method->invoke( null );

		$this->assertEquals( '', $result );
	}

	/**
	 * @testdox Should return shipping tax rates for the standard tax class when the cart was never loaded.
	 */
	public function test_get_shipping_tax_rates_without_cart(): void {
		$tax_rate_id = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => '',
				'tax_rate_state'    => '',
				'tax_rate'          => '10.0000',
				'tax_rate_name'     => 'Test Sales Tax',
				'tax_rate_priority' => '1',
				'tax_rate_compound' => '0',
				'tax_rate_shipping' => '1',
				'tax_rate_order'    => '1',
				'tax_rate_class'    => '',
			)
		);

		update_option( 'woocommerce_shipping_tax_class', 'inherit' );

		// WC()->cart is null outside front-end requests (WP-Cron, REST API, non-AJAX admin).
		$cart      = WC()->cart;
		WC()->cart = null;

		try {
			$shipping_rates = WC_Tax::get_shipping_tax_rates();
		} finally {
			WC()->cart = $cart;
		}

		$this->assertArrayHasKey( $tax_rate_id, $shipping_rates, 'A missing cart should resolve the standard tax class, like an empty cart does' );
		$this->assertEquals( '10.0000', $shipping_rates[ $tax_rate_id ]['rate'], 'The standard shipping rate should be returned' );
	}

	/**
	 * Test get_shipping_tax_class_from_cart_items returns null for no taxable items.
	 */
	public function test_get_shipping_tax_class_from_cart_items_no_taxable_items() {
		// Create non-taxable product and add to cart.
		$product = new WC_Product_Simple();
		$product->set_name( 'Non-taxable Product' );
		$product->set_regular_price( 10.00 );
		$product->set_tax_status( 'none' );
		$product->save();

		WC()->cart->add_to_cart( $product->get_id(), 1 );

		// Use reflection to test private method.
		$reflection = new ReflectionClass( 'WC_Tax' );
		$method     = $reflection->getMethod( 'get_shipping_tax_class_from_cart_items' );
		$method->setAccessible( true );

		$result = $method->invoke( null );

		$this->assertNull( $result );
	}

	/**
	 * Test get_shipping_tax_class_from_cart_items prioritizes standard tax class.
	 */
	public function test_get_shipping_tax_class_from_cart_items_prioritizes_standard() {
		// Add products with mixed tax classes to cart.
		$reduced_product  = $this->create_product_with_tax_class( 'reduced-rate', 'Reduced Rate Product' );
		$standard_product = $this->create_product_with_tax_class( '', 'Standard Tax Product' );

		WC()->cart->add_to_cart( $reduced_product->get_id(), 1 );
		WC()->cart->add_to_cart( $standard_product->get_id(), 1 );

		// Use reflection to test private method.
		$reflection = new ReflectionClass( 'WC_Tax' );
		$method     = $reflection->getMethod( 'get_shipping_tax_class_from_cart_items' );
		$method->setAccessible( true );

		$result = $method->invoke( null );

		$this->assertEquals( '', $result, 'Should prioritize standard tax class (empty string)' );
	}

	/**
	 * Test get_shipping_tax_class_from_cart_items returns single tax class.
	 */
	public function test_get_shipping_tax_class_from_cart_items_single_tax_class() {
		// Add product with reduced rate tax class to cart.
		$product = $this->create_product_with_tax_class( 'reduced-rate', 'Reduced Rate Product' );
		WC()->cart->add_to_cart( $product->get_id(), 1 );

		// Use reflection to test private method.
		$reflection = new ReflectionClass( 'WC_Tax' );
		$method     = $reflection->getMethod( 'get_shipping_tax_class_from_cart_items' );
		$method->setAccessible( true );

		$result = $method->invoke( null );

		$this->assertEquals( 'reduced-rate', $result );
	}

	/**
	 * Test get_shipping_tax_class_from_cart_items follows tax class hierarchy.
	 */
	public function test_get_shipping_tax_class_from_cart_items_follows_hierarchy() {
		// Add products with zero-rate and reduced-rate tax classes to cart.
		$zero_product    = $this->create_product_with_tax_class( 'zero-rate', 'Zero Rate Product' );
		$reduced_product = $this->create_product_with_tax_class( 'reduced-rate', 'Reduced Rate Product' );

		WC()->cart->add_to_cart( $zero_product->get_id(), 1 );
		WC()->cart->add_to_cart( $reduced_product->get_id(), 1 );

		// Use reflection to test private method.
		$reflection = new ReflectionClass( 'WC_Tax' );
		$method     = $reflection->getMethod( 'get_shipping_tax_class_from_cart_items' );
		$method->setAccessible( true );

		$result = $method->invoke( null );

		// Should return the first tax class found in the hierarchy (reduced-rate comes before zero-rate).
		$this->assertEquals( 'reduced-rate', $result );
	}

	/**
	 * @testdox Shipping tax for a cart with several tax classes uses tax classes created after an earlier calculation.
	 */
	public function test_get_shipping_tax_rates_sees_tax_classes_created_after_an_earlier_calculation() {
		update_option( 'woocommerce_shipping_tax_class', 'inherit' );

		// An earlier calculation for a cart with several tax classes, as another request or test would make first.
		WC()->cart->add_to_cart( $this->create_product_with_tax_class( 'reduced-rate' )->get_id(), 1 );
		WC()->cart->add_to_cart( $this->create_product_with_tax_class( 'zero-rate' )->get_id(), 1 );
		WC_Tax::get_shipping_tax_rates();
		WC()->cart->empty_cart();

		WC_Tax::create_tax_class( 'Alpha shipping', 'alpha-shipping' );
		WC_Tax::create_tax_class( 'Beta shipping', 'beta-shipping' );
		$alpha_rate_id = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => '',
				'tax_rate'          => '7.0000',
				'tax_rate_name'     => 'Alpha',
				'tax_rate_priority' => '1',
				'tax_rate_compound' => '0',
				'tax_rate_shipping' => '1',
				'tax_rate_order'    => '1',
				'tax_rate_class'    => 'alpha-shipping',
			)
		);
		WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => '',
				'tax_rate'          => '9.0000',
				'tax_rate_name'     => 'Beta',
				'tax_rate_priority' => '1',
				'tax_rate_compound' => '0',
				'tax_rate_shipping' => '1',
				'tax_rate_order'    => '1',
				'tax_rate_class'    => 'beta-shipping',
			)
		);
		WC()->cart->add_to_cart( $this->create_product_with_tax_class( 'alpha-shipping' )->get_id(), 1 );
		WC()->cart->add_to_cart( $this->create_product_with_tax_class( 'beta-shipping' )->get_id(), 1 );

		$shipping_rates = WC_Tax::get_shipping_tax_rates();

		$this->assertSame( array( $alpha_rate_id ), array_keys( $shipping_rates ), 'Shipping should use the first of the new tax classes in settings order.' );
	}

	/**
	 * Test woocommerce_shipping_tax_class filter fires with correct parameters.
	 */
	public function test_shipping_tax_class_filter_fires_with_correct_parameters() {
		update_option( 'woocommerce_shipping_tax_class', 'inherit' );

		$product = $this->create_product_with_tax_class( '', 'Standard Product' );
		WC()->cart->add_to_cart( $product->get_id(), 1 );

		$this->create_tax_rate_for_class( '', 20.0 );

		$filter_called = false;
		$filter_params = array();

		add_filter(
			'woocommerce_shipping_tax_class',
			function ( $tax_class, $cart, $customer, $location ) use ( &$filter_called, &$filter_params ) {
				$filter_called = true;
				$filter_params = array(
					'tax_class' => $tax_class,
					'cart'      => $cart,
					'customer'  => $customer,
					'location'  => $location,
				);
				return $tax_class;
			},
			10,
			4
		);

		WC_Tax::get_shipping_tax_rates();

		$this->assertTrue( $filter_called, 'Filter should have been called' );
		$this->assertEquals( '', $filter_params['tax_class'], 'Tax class should be empty string (standard)' );
		$this->assertInstanceOf( 'WC_Cart', $filter_params['cart'], 'Cart parameter should be WC_Cart instance' );
		$this->assertIsArray( $filter_params['location'], 'Location should be an array' );
		$this->assertCount( 4, $filter_params['location'], 'Location should have 4 elements' );
	}

	/**
	 * Test woocommerce_shipping_tax_class filter can modify tax class.
	 */
	public function test_shipping_tax_class_filter_can_modify_tax_class() {
		$standard_product = $this->create_product_with_tax_class( '', 'Standard Product' );
		WC()->cart->add_to_cart( $standard_product->get_id(), 1 );

		$this->create_tax_rate_for_class( '', 20.0 );
		$this->create_tax_rate_for_class( 'reduced-rate', 10.0 );

		update_option( 'woocommerce_shipping_tax_class', 'inherit' );

		$rates_without_filter = WC_Tax::get_shipping_tax_rates();
		$this->assertNotEmpty( $rates_without_filter );
		$rate_without_filter = reset( $rates_without_filter );
		$this->assertEquals( '20.0000', $rate_without_filter['rate'] );

		add_filter(
			'woocommerce_shipping_tax_class',
			function () {
				return 'reduced-rate';
			}
		);

		wp_cache_flush();
		\WC_Cache_Helper::invalidate_cache_group( 'taxes' );

		$rates_with_filter = WC_Tax::get_shipping_tax_rates();
		$this->assertNotEmpty( $rates_with_filter );
		$rate_with_filter = reset( $rates_with_filter );
		$this->assertEquals( '10.0000', $rate_with_filter['rate'], 'Filter should override tax class to reduced-rate (10%)' );
	}

	/**
	 * Test woocommerce_shipping_tax_class filter receives empty string when standard tax class.
	 */
	public function test_shipping_tax_class_filter_receives_empty_string_for_standard() {
		update_option( 'woocommerce_shipping_tax_class', 'inherit' );

		$product = $this->create_product_with_tax_class( '', 'Standard Product' );
		WC()->cart->add_to_cart( $product->get_id(), 1 );

		$this->create_tax_rate_for_class( '', 20.0 );

		$received_tax_class = null;

		add_filter(
			'woocommerce_shipping_tax_class',
			function ( $tax_class ) use ( &$received_tax_class ) {
				$received_tax_class = $tax_class;
				return $tax_class;
			}
		);

		WC_Tax::get_shipping_tax_rates();

		$this->assertSame( '', $received_tax_class, 'Filter should receive empty string for standard tax class' );
	}

	/**
	 * Test woocommerce_shipping_tax_class filter can return null to indicate no taxable items.
	 */
	public function test_shipping_tax_class_filter_can_return_null() {
		update_option( 'woocommerce_shipping_tax_class', 'inherit' );

		$product = $this->create_product_with_tax_class( '', 'Standard Product' );
		WC()->cart->add_to_cart( $product->get_id(), 1 );

		$this->create_tax_rate_for_class( '', 20.0 );

		add_filter(
			'woocommerce_shipping_tax_class',
			function () {
				return null;
			}
		);

		$rates = WC_Tax::get_shipping_tax_rates();

		$this->assertEmpty( $rates, 'Should return empty array when filter returns null' );
	}

	/**
	 * Test backward compatibility: original behavior without filter.
	 */
	public function test_shipping_tax_class_backward_compatibility_without_filter() {
		$standard_product = $this->create_product_with_tax_class( '', 'Standard Product' );
		$reduced_product  = $this->create_product_with_tax_class( 'reduced-rate', 'Reduced Product' );

		WC()->cart->add_to_cart( $standard_product->get_id(), 1 );
		WC()->cart->add_to_cart( $reduced_product->get_id(), 1 );

		$this->create_tax_rate_for_class( '', 20.0 );
		$this->create_tax_rate_for_class( 'reduced-rate', 10.0 );

		update_option( 'woocommerce_shipping_tax_class', 'inherit' );

		$rates = WC_Tax::get_shipping_tax_rates();

		$this->assertNotEmpty( $rates );
		$rate = reset( $rates );
		$this->assertEquals( '20.0000', $rate['rate'], 'Should use standard rate (20%) when no filter is hooked' );
	}

	/**
	 * Test woocommerce_shipping_tax_class filter works with explicit shipping tax class setting.
	 */
	public function test_shipping_tax_class_filter_with_explicit_setting() {
		$standard_product = $this->create_product_with_tax_class( '', 'Standard Product' );
		WC()->cart->add_to_cart( $standard_product->get_id(), 1 );

		$this->create_tax_rate_for_class( '', 20.0 );
		$this->create_tax_rate_for_class( 'reduced-rate', 10.0 );

		update_option( 'woocommerce_shipping_tax_class', 'reduced-rate' );

		$received_tax_class = null;

		add_filter(
			'woocommerce_shipping_tax_class',
			function ( $tax_class ) use ( &$received_tax_class ) {
				$received_tax_class = $tax_class;
				return $tax_class;
			}
		);

		$rates = WC_Tax::get_shipping_tax_rates();

		$this->assertEquals( 'reduced-rate', $received_tax_class, 'Filter should receive explicitly set tax class' );
		$this->assertNotEmpty( $rates );
		$rate = reset( $rates );
		$this->assertEquals( '10.0000', $rate['rate'], 'Should use reduced rate (10%) from explicit setting' );
	}

	/**
	 * Helper method to create a tax rate for a specific tax class.
	 *
	 * @param string $tax_class Tax class slug ('' for standard, 'reduced-rate', etc).
	 * @param float  $rate Tax rate percentage.
	 * @return int Tax rate ID.
	 */
	private function create_tax_rate_for_class( $tax_class = '', $rate = 20.0 ) {
		$tax_rate = array(
			'tax_rate_country'  => '',
			'tax_rate_state'    => '',
			'tax_rate'          => number_format( $rate, 4, '.', '' ),
			'tax_rate_name'     => $tax_class ? ucfirst( str_replace( '-', ' ', $tax_class ) ) . ' Rate' : 'Standard Rate',
			'tax_rate_priority' => '1',
			'tax_rate_compound' => '0',
			'tax_rate_shipping' => '1',
			'tax_rate_order'    => '1',
			'tax_rate_class'    => $tax_class,
		);

		return WC_Tax::_insert_tax_rate( $tax_rate );
	}

	/**
	 * Test calc_shipping_tax default behavior (exclusive).
	 */
	public function test_calc_shipping_tax_default_behavior() {
		$tax_rate = array(
			'tax_rate_country'  => 'GB',
			'tax_rate_state'    => '',
			'tax_rate'          => '10.0000',
			'tax_rate_name'     => 'VAT',
			'tax_rate_priority' => '1',
			'tax_rate_compound' => '0',
			'tax_rate_shipping' => '1',
			'tax_rate_order'    => '1',
			'tax_rate_class'    => '',
		);

		$tax_rate_id = WC_Tax::_insert_tax_rate( $tax_rate );

		$tax_rates = WC_Tax::find_rates(
			array(
				'country'   => 'GB',
				'state'     => 'Cambs',
				'postcode'  => 'PE14 1XX',
				'city'      => 'Somewhere',
				'tax_class' => '',
			)
		);

		$taxes = WC_Tax::calc_shipping_tax( 10.00, $tax_rates );

		// 10.00 * 10% = 1.00
		$this->assertEquals( 1.00, array_sum( $taxes ), 'Default: 10% of 10.00 should be 1.00' );
		$this->assertArrayHasKey( $tax_rate_id, $taxes, 'Default: Tax should be calculated from net price' );
		$this->assertEquals( 1.00, $taxes[ $tax_rate_id ], 'Default: Tax amount should be 1.00' );
	}

	/**
	 * Test calc_shipping_tax with inclusive filter enabled.
	 */
	public function test_calc_shipping_tax_inclusive_filter() {
		$tax_rate = array(
			'tax_rate_country'  => 'GB',
			'tax_rate_state'    => '',
			'tax_rate'          => '20.0000',
			'tax_rate_name'     => 'VAT',
			'tax_rate_priority' => '1',
			'tax_rate_compound' => '0',
			'tax_rate_shipping' => '1',
			'tax_rate_order'    => '1',
			'tax_rate_class'    => '',
		);

		WC_Tax::_insert_tax_rate( $tax_rate );

		$tax_rates = WC_Tax::find_rates(
			array(
				'country'   => 'GB',
				'state'     => 'Cambs',
				'postcode'  => 'PE14 1XX',
				'city'      => 'Somewhere',
				'tax_class' => '',
			)
		);

		// With filter: shipping cost is gross, tax is calculated from inclusive price.
		// 10.00 gross, tax = 10.00 - (10.00 / 1.20) ≈ 1.67.
		add_filter( 'woocommerce_shipping_prices_include_tax', '__return_true' );
		$taxes = WC_Tax::calc_shipping_tax( 10.00, $tax_rates );
		remove_filter( 'woocommerce_shipping_prices_include_tax', '__return_true' );

		$expected_tax = 10.00 - ( 10.00 / 1.20 );
		$this->assertEqualsWithDelta( $expected_tax, array_sum( $taxes ), 0.01, 'Inclusive: tax should be calculated from gross price' );
	}

	/**
	 * Test calc_shipping_tax filter can be toggled.
	 */
	public function test_calc_shipping_tax_filter_toggle() {
		$tax_rate = array(
			'tax_rate_country'  => 'GB',
			'tax_rate_state'    => '',
			'tax_rate'          => '20.0000',
			'tax_rate_name'     => 'VAT',
			'tax_rate_priority' => '1',
			'tax_rate_compound' => '0',
			'tax_rate_shipping' => '1',
			'tax_rate_order'    => '1',
			'tax_rate_class'    => '',
		);

		$tax_rate_id = WC_Tax::_insert_tax_rate( $tax_rate );

		$tax_rates = WC_Tax::find_rates(
			array(
				'country'   => 'GB',
				'state'     => 'Cambs',
				'postcode'  => 'PE14 1XX',
				'city'      => 'Somewhere',
				'tax_class' => '',
			)
		);

		// Without filter: 10.00 * 20% = 2.00.
		$taxes_exclusive = WC_Tax::calc_shipping_tax( 10.00, $tax_rates );
		$this->assertEquals( 2.00, array_sum( $taxes_exclusive ), 'Without filter: tax should be 2.00' );

		// With filter: 10.00 is gross, tax = 10.00 - (10.00 / 1.20) ≈ 1.67.
		add_filter( 'woocommerce_shipping_prices_include_tax', '__return_true' );
		$taxes_inclusive = WC_Tax::calc_shipping_tax( 10.00, $tax_rates );
		$expected_tax    = 10.00 - ( 10.00 / 1.20 );
		$this->assertEqualsWithDelta( $expected_tax, array_sum( $taxes_inclusive ), 0.01, 'With filter: tax should be calculated from gross' );

		// Verify net cost after removing tax from gross.
		$expected_net = 10.00 / 1.20;
		$net          = 10.00 - array_sum( $taxes_inclusive );
		$this->assertEqualsWithDelta( $expected_net, $net, 0.01, 'Net cost should equal gross divided by (1 + rate)' );
	}

	/**
	 * Test calc_shipping_tax with zero tax rate.
	 */
	public function test_calc_shipping_tax_zero_rate() {
		$tax_rate = array(
			'tax_rate_country'  => 'GB',
			'tax_rate_state'    => '',
			'tax_rate'          => '0.0000',
			'tax_rate_name'     => 'VAT',
			'tax_rate_priority' => '1',
			'tax_rate_compound' => '0',
			'tax_rate_shipping' => '1',
			'tax_rate_order'    => '1',
			'tax_rate_class'    => '',
		);

		WC_Tax::_insert_tax_rate( $tax_rate );

		$tax_rates = WC_Tax::find_rates(
			array(
				'country'   => 'GB',
				'state'     => 'Cambs',
				'postcode'  => 'PE14 1XX',
				'city'      => 'Somewhere',
				'tax_class' => '',
			)
		);

		// With zero tax, both exclusive and inclusive should return same result.
		$taxes_exclusive = WC_Tax::calc_shipping_tax( 10.00, $tax_rates );
		$this->assertEquals( 0.00, array_sum( $taxes_exclusive ), 'Zero tax: exclusive should be 0' );

		add_filter( 'woocommerce_shipping_prices_include_tax', '__return_true' );
		$taxes_inclusive = WC_Tax::calc_shipping_tax( 10.00, $tax_rates );
		$this->assertEquals( 0.00, array_sum( $taxes_inclusive ), 'Zero tax: inclusive should be 0' );
	}

	/**
	 * Test calc_shipping_tax with no tax rates.
	 */
	public function test_calc_shipping_tax_no_rates() {
		$taxes = WC_Tax::calc_shipping_tax( 10.00, array() );
		$this->assertEmpty( $taxes, 'No tax rates should return empty array' );

		add_filter( 'woocommerce_shipping_prices_include_tax', '__return_true' );
		$taxes = WC_Tax::calc_shipping_tax( 10.00, array() );
		$this->assertEmpty( $taxes, 'No tax rates with filter should return empty array' );
	}

	/**
	 * Test calc_shipping_tax filter receives correct parameters.
	 */
	public function test_calc_shipping_tax_filter_parameters() {
		$tax_rate = array(
			'tax_rate_country'  => 'GB',
			'tax_rate_state'    => '',
			'tax_rate'          => '10.0000',
			'tax_rate_name'     => 'VAT',
			'tax_rate_priority' => '1',
			'tax_rate_compound' => '0',
			'tax_rate_shipping' => '1',
			'tax_rate_order'    => '1',
			'tax_rate_class'    => '',
		);

		$tax_rate_id = WC_Tax::_insert_tax_rate( $tax_rate );

		$tax_rates = WC_Tax::find_rates(
			array(
				'country'   => 'GB',
				'state'     => 'Cambs',
				'postcode'  => 'PE14 1XX',
				'city'      => 'Somewhere',
				'tax_class' => '',
			)
		);

		$received_args = null;

		add_filter(
			'woocommerce_shipping_prices_include_tax',
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Parameter is captured via func_get_args() for the assertion.
			function ( $include_tax ) use ( &$received_args ) {
				$received_args = func_get_args();
				return true;
			},
			10,
			1
		);

		$taxes_with_filter = WC_Tax::calc_shipping_tax( 15.00, $tax_rates );

		$this->assertIsArray( $received_args, 'Filter should be called' );
		$this->assertCount( 1, $received_args, 'Filter should only receive the include_tax parameter' );

		$expected_tax = 15.00 - ( 15.00 / 1.10 );
		$this->assertEqualsWithDelta( $expected_tax, array_sum( $taxes_with_filter ), 0.01, 'Filter return value should be used for inclusive calculation' );
	}

	/**
	 * Test per-item shipping tax when prices do not include tax.
	 */
	public function test_calc_shipping_tax_per_item_flow_exclusive() {
		$tax_rate = array(
			'tax_rate_country'  => 'GB',
			'tax_rate_state'    => '',
			'tax_rate'          => '20.0000',
			'tax_rate_name'     => 'VAT',
			'tax_rate_priority' => '1',
			'tax_rate_compound' => '0',
			'tax_rate_shipping' => '1',
			'tax_rate_order'    => '1',
			'tax_rate_class'    => '',
		);

		WC_Tax::_insert_tax_rate( $tax_rate );

		$tax_rates = WC_Tax::find_rates(
			array(
				'country'   => 'GB',
				'state'     => 'Cambs',
				'postcode'  => 'PE14 1XX',
				'city'      => 'Somewhere',
				'tax_class' => '',
			)
		);

		// Two items at 5 each. Tax is added on top.
		$cost_item1 = 5.00;
		$cost_item2 = 5.00;
		$taxes1     = WC_Tax::calc_shipping_tax( $cost_item1, $tax_rates );
		$taxes2     = WC_Tax::calc_shipping_tax( $cost_item2, $tax_rates );

		$total_tax  = array_sum( $taxes1 ) + array_sum( $taxes2 );
		$total_cost = $cost_item1 + $cost_item2;

		$this->assertEquals( 2.00, $total_tax, 'Tax should be 2.00' );
		$this->assertEquals( 10.00, $total_cost, 'Cost should stay 10.00' );
	}

	/**
	 * Test per-item shipping tax when prices include tax.
	 */
	public function test_calc_shipping_tax_per_item_flow_inclusive() {
		$tax_rate = array(
			'tax_rate_country'  => 'GB',
			'tax_rate_state'    => '',
			'tax_rate'          => '20.0000',
			'tax_rate_name'     => 'VAT',
			'tax_rate_priority' => '1',
			'tax_rate_compound' => '0',
			'tax_rate_shipping' => '1',
			'tax_rate_order'    => '1',
			'tax_rate_class'    => '',
		);

		WC_Tax::_insert_tax_rate( $tax_rate );

		$tax_rates = WC_Tax::find_rates(
			array(
				'country'   => 'GB',
				'state'     => 'Cambs',
				'postcode'  => 'PE14 1XX',
				'city'      => 'Somewhere',
				'tax_class' => '',
			)
		);

		add_filter( 'woocommerce_shipping_prices_include_tax', '__return_true' );

		// Two items at 6 each. Price includes tax.
		$cost_item1 = 6.00;
		$cost_item2 = 6.00;
		$taxes1     = WC_Tax::calc_shipping_tax( $cost_item1, $tax_rates );
		$taxes2     = WC_Tax::calc_shipping_tax( $cost_item2, $tax_rates );

		$total_tax   = array_sum( $taxes1 ) + array_sum( $taxes2 );
		$total_gross = $cost_item1 + $cost_item2;
		$net_cost    = $total_gross - $total_tax;

		$this->assertEqualsWithDelta( 2.00, $total_tax, 0.02, 'Tax taken from 12.00 should be about 2.00' );
		$this->assertEqualsWithDelta( 10.00, $net_cost, 0.02, 'Net cost should be 10.00' );
	}

	/**
	 * @testdox find_rates applies a rate limited to a 5-digit ZIP code, or a range of them, to a ZIP+4 postcode.
	 *
	 * @testWith ["10001"]
	 *           ["10000...10099"]
	 *
	 * @param string $rule Postcode rule of the tax rate.
	 */
	public function test_find_rates_matches_zip_plus_four_postcode( string $rule ): void {
		$tax_rate_id = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => '',
				'tax_rate'          => '10.0000',
				'tax_rate_name'     => 'ZIP code tax',
				'tax_rate_priority' => '1',
				'tax_rate_compound' => '0',
				'tax_rate_shipping' => '1',
				'tax_rate_order'    => '1',
				'tax_rate_class'    => '',
			)
		);
		WC_Tax::_update_tax_rate_postcodes( $tax_rate_id, $rule );

		foreach ( array( '10001', '10001-1234' ) as $postcode ) {
			$rates = WC_Tax::find_rates(
				array(
					'country'   => 'US',
					'state'     => 'NY',
					'postcode'  => $postcode,
					'city'      => '',
					'tax_class' => '',
				)
			);

			$this->assertArrayHasKey( $tax_rate_id, $rates, "{$postcode} should get the rate limited to {$rule}." );
		}

		$rates = WC_Tax::find_rates(
			array(
				'country'   => 'US',
				'state'     => 'NY',
				'postcode'  => '10101-1234',
				'city'      => '',
				'tax_class' => '',
			)
		);

		$this->assertArrayNotHasKey( $tax_rate_id, $rates, "A ZIP+4 code outside {$rule} should not get the rate." );
	}
}
