<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\StoreApi\Utilities;

use Automattic\WooCommerce\Enums\ProductStockStatus;
use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\StoreApi\Utilities\CartController;
use Automattic\WooCommerce\Tests\Blocks\Helpers\FixtureData;

/**
 * Unit tests for the CartController class.
 */
class CartControllerTests extends \WC_Unit_Test_Case {
	/**
	 * tearDown.
	 */
	public function tearDown(): void {
		// Reset DI container to clear any mocks.
		$container = wc_get_container();
		$container->reset_all_resolved();
		$container->reset_all_replacements();

		parent::tearDown();
	}

	/**
	 * Test the normalize_cart method.
	 */
	public function test_normalize_cart() {
		$class    = new CartController();
		$fixtures = new FixtureData();

		$product = $fixtures->get_simple_product(
			array(
				'name'          => 'Test Product 1',
				'regular_price' => 10,
			)
		);

		// Test maximum quantity after normalizing.
		$product_key = wc()->cart->add_to_cart( $product->get_id(), 5 );
		add_filter(
			'woocommerce_store_api_product_quantity_maximum',
			function () {
				return 2;
			},
			10
		);
		$class->normalize_cart();
		$this->assertEquals( 2, wc()->cart->get_cart_item( $product_key )['quantity'] );
		remove_all_filters( 'woocommerce_store_api_product_quantity_maximum' );
		wc()->cart->empty_cart();

		// Test minimum quantity after normalizing.
		$product_key = wc()->cart->add_to_cart( $product->get_id(), 1 );
		add_filter(
			'woocommerce_store_api_product_quantity_minimum',
			function () {
				return 5;
			},
			10
		);
		$class->normalize_cart();
		$this->assertEquals( 5, wc()->cart->get_cart_item( $product_key )['quantity'] );
		remove_all_filters( 'woocommerce_store_api_product_quantity_minimum' );
		wc()->cart->empty_cart();

		// Test multiple of after normalizing.
		$product_key = wc()->cart->add_to_cart( $product->get_id(), 7 );
		add_filter(
			'woocommerce_store_api_product_quantity_multiple_of',
			function () {
				return 3;
			},
			10
		);
		$class->normalize_cart();
		$this->assertEquals( 6, wc()->cart->get_cart_item( $product_key )['quantity'] );
		remove_all_filters( 'woocommerce_store_api_product_quantity_multiple_of' );
		wc()->cart->empty_cart();
	}

	/**
	 * Test set_cart_item_quantity stores the normalized quantity that was validated, not the raw value.
	 */
	public function test_set_cart_item_quantity_stores_normalized_quantity() {
		$class    = new CartController();
		$fixtures = new FixtureData();

		$product = $fixtures->get_simple_product(
			array(
				'name'          => 'Test Product 1',
				'regular_price' => 10,
			)
		);

		$product_key = wc()->cart->add_to_cart( $product->get_id(), 1 );
		$class->set_cart_item_quantity( $product_key, '3abc' );

		$this->assertSame( 3, wc()->cart->get_cart_item( $product_key )['quantity'] );
		wc()->cart->empty_cart();
	}

	/**
	 * Test cart error code is getting exposed.
	 */
	public function test_get_cart_errors() {
		$class    = new CartController();
		$fixtures = new FixtureData();

		// This product will simply be in/out of stock.
		$out_of_stock_product     = $fixtures->get_simple_product(
			array(
				'name'          => 'Test Product 1',
				'regular_price' => 10,
			)
		);
		$out_of_stock_product_key = wc()->cart->add_to_cart( $out_of_stock_product->get_id(), 2 );
		$out_of_stock_in_cart     = wc()->cart->get_cart_item( $out_of_stock_product_key )['data'];

		// This product will have exact levels of stock known.
		$partially_out_of_stock_product = $fixtures->get_simple_product(
			array(
				'name'          => 'Test Product 2',
				'regular_price' => 10,
			)
		);
		$partially_out_of_stock_key     = wc()->cart->add_to_cart( $partially_out_of_stock_product->get_id(), 4 );
		$partially_out_of_stock_in_cart = wc()->cart->get_cart_item( $partially_out_of_stock_key )['data'];

		// This product will have exact levels of stock known.
		$too_many_in_cart_product     = $fixtures->get_simple_product(
			array(
				'name'          => 'Test Product 3',
				'regular_price' => 10,
			)
		);
		$too_many_in_cart_product_key = wc()->cart->add_to_cart( $too_many_in_cart_product->get_id(), 4 );
		$too_many_in_cart_in_cart     = wc()->cart->get_cart_item( $too_many_in_cart_product_key )['data'];

		$out_of_stock_in_cart->set_stock_status( ProductStockStatus::OUT_OF_STOCK );
		$partially_out_of_stock_in_cart->set_manage_stock( true );
		$partially_out_of_stock_in_cart->set_stock_quantity( 2 );
		$too_many_in_cart_in_cart->set_sold_individually( true );

		// This product will not be purchasable.
		$not_purchasable_product = $fixtures->get_simple_product(
			array(
				'name'          => 'Test Product 4',
				'regular_price' => 10,
			)
		);
		wc()->cart->add_to_cart( $not_purchasable_product->get_id(), 2 );

		// This function will force the $product->is_purchasable() function to return false for our $not_purchasable_product.
		add_filter(
			'woocommerce_is_purchasable',
			function ( $is_purchasable, $product ) use ( $not_purchasable_product ) {
				if ( $product->get_id() === $not_purchasable_product->get_id() ) {
					return false;
				}
				return true;
			},
			10,
			2
		);

		$errors = $class->get_cart_errors();

		$this->assertTrue( is_wp_error( $errors ) );
		$this->assertTrue( $errors->has_errors() );

		$error_codes     = $errors->get_error_codes();
		$expected_errors = array(
			'woocommerce_rest_product_partially_out_of_stock',
			'woocommerce_rest_product_out_of_stock',
			'woocommerce_rest_product_not_purchasable',
			'woocommerce_rest_product_too_many_in_cart',
		);

		foreach ( $expected_errors as $expected_error ) {
			$this->assertContains( $expected_error, $error_codes );
		}
	}

	/**
	 * Test that get_shipping_packages returns packages with package_id and package_name.
	 */
	public function test_get_shipping_packages_includes_package_id_and_package_name() {
		$class    = new CartController();
		$fixtures = new FixtureData();
		$fixtures->shipping_add_flat_rate();

		$product = $fixtures->get_simple_product(
			array(
				'name'          => 'Test Product',
				'regular_price' => 10,
				'weight'        => 10,
			)
		);

		wc()->cart->add_to_cart( $product->get_id(), 1 );

		// Set shipping address so packages are generated.
		wc()->customer->set_shipping_country( 'US' );
		wc()->customer->set_shipping_state( 'CA' );
		wc()->customer->set_shipping_postcode( '90210' );

		$packages = $class->get_shipping_packages( false );

		$this->assertCount( 1, $packages, 'Should have one shipping package.' );
		$this->assertArrayHasKey( 'package_id', $packages[0], 'Package should have package_id.' );
		$this->assertArrayHasKey( 'package_name', $packages[0], 'Package should have package_name.' );
		$this->assertEquals( 0, $packages[0]['package_id'], 'First package should have package_id of 0 (array key).' );
		$this->assertSame( 'Shipment', $packages[0]['package_name'], 'Single package should have package_name of "Shipment".' );
	}

	/**
	 * Test that get_shipping_packages handles multiple packages correctly.
	 */
	public function test_get_shipping_packages_handles_multiple_packages() {
		$class    = new CartController();
		$fixtures = new FixtureData();
		$fixtures->shipping_add_flat_rate();

		$product = $fixtures->get_simple_product(
			array(
				'name'          => 'Test Product',
				'regular_price' => 10,
				'weight'        => 10,
			)
		);

		wc()->cart->add_to_cart( $product->get_id(), 1 );

		// Set shipping address.
		wc()->customer->set_shipping_country( 'US' );
		wc()->customer->set_shipping_state( 'CA' );
		wc()->customer->set_shipping_postcode( '90210' );

		// Filter to create multiple packages.
		add_filter(
			'woocommerce_cart_shipping_packages',
			function ( $packages ) {
				$packages[] = $packages[0];
				return $packages;
			}
		);

		$packages = $class->get_shipping_packages( false );

		$this->assertCount( 2, $packages, 'Should have two shipping packages.' );

		// First package.
		$this->assertArrayHasKey( 'package_id', $packages[0], 'First package should have package_id.' );
		$this->assertArrayHasKey( 'package_name', $packages[0], 'First package should have package_name.' );
		$this->assertEquals( 0, $packages[0]['package_id'], 'First package should have package_id of 0.' );
		$this->assertStringContainsString( 'Shipment 1', $packages[0]['package_name'], 'First package should have package_name containing "Shipment 1".' );

		// Second package.
		$this->assertArrayHasKey( 'package_id', $packages[1], 'Second package should have package_id.' );
		$this->assertArrayHasKey( 'package_name', $packages[1], 'Second package should have package_name.' );
		$this->assertEquals( 1, $packages[1]['package_id'], 'Second package should have package_id of 1.' );
		$this->assertStringContainsString( 'Shipment 2', $packages[1]['package_name'], 'Second package should have package_name containing "Shipment 2".' );
	}

	/**
	 * Test that get_shipping_packages respects custom package_id from filter.
	 */
	public function test_get_shipping_packages_respects_custom_package_id() {
		$class    = new CartController();
		$fixtures = new FixtureData();
		$fixtures->shipping_add_flat_rate();

		$product = $fixtures->get_simple_product(
			array(
				'name'          => 'Test Product',
				'regular_price' => 10,
				'weight'        => 10,
			)
		);

		wc()->cart->add_to_cart( $product->get_id(), 1 );

		// Set shipping address.
		wc()->customer->set_shipping_country( 'US' );
		wc()->customer->set_shipping_state( 'CA' );
		wc()->customer->set_shipping_postcode( '90210' );

		// Filter to add custom package_id.
		add_filter(
			'woocommerce_cart_shipping_packages',
			function ( $packages ) {
				$packages[0]['package_id'] = 'custom-package-123';
				return $packages;
			}
		);

		$packages = $class->get_shipping_packages( false );

		$this->assertNotEmpty( $packages, 'Should have at least one shipping package.' );
		$this->assertEquals( 'custom-package-123', $packages[0]['package_id'], 'Package should use custom package_id from filter.' );
		$this->assertArrayHasKey( 'package_name', $packages[0], 'Package should still have package_name.' );
	}

	/**
	 * @testdox Add to cart applies woocommerce_add_to_cart_quantity to the requested quantity.
	 */
	public function test_add_to_cart_applies_quantity_filter(): void {
		$fixtures = new FixtureData();
		$product  = $fixtures->get_simple_product(
			array(
				'name'          => 'Quantity Filter Product',
				'regular_price' => 10,
			)
		);

		$captured = array();
		$filter   = static function ( $quantity, $product_id, $variation_id ) use ( &$captured ) {
			$captured = array( $quantity, $product_id, $variation_id );
			return 4;
		};

		add_filter( 'woocommerce_add_to_cart_quantity', $filter, 10, 3 );
		try {
			$cart_id = ( new CartController() )->add_to_cart(
				array(
					'id'       => $product->get_id(),
					'quantity' => 1,
				)
			);
		} finally {
			remove_filter( 'woocommerce_add_to_cart_quantity', $filter, 10 );
		}

		$this->assertSame( array( 1, $product->get_id(), 0 ), $captured );
		$this->assertSame( 4, wc()->cart->get_cart_item( $cart_id )['quantity'] );
	}

	/**
	 * @testdox Add to cart passes the variation ID to woocommerce_add_to_cart_quantity.
	 */
	public function test_add_to_cart_quantity_filter_receives_variation_id(): void {
		$product   = \WC_Helper_Product::create_variation_product();
		$variation = null;
		foreach ( $product->get_available_variations() as $available_variation ) {
			if ( ! in_array( '', $available_variation['attributes'], true ) ) {
				$variation = $available_variation;
				break;
			}
		}
		$this->assertIsArray( $variation, 'Expected a variation with every attribute set.' );

		$variation_request = array();
		foreach ( $variation['attributes'] as $name => $value ) {
			$attribute = $name;
			if ( str_starts_with( $attribute, 'attribute_' ) ) {
				$attribute = substr( $attribute, strlen( 'attribute_' ) );
			}
			$variation_request[] = array(
				'attribute' => $attribute,
				'value'     => $value,
			);
		}

		$captured = array();
		$filter   = static function ( $quantity, $product_id, $variation_id ) use ( &$captured ) {
			$captured = array( $quantity, $product_id, $variation_id );
			return 4;
		};

		add_filter( 'woocommerce_add_to_cart_quantity', $filter, 10, 3 );
		try {
			$cart_id = ( new CartController() )->add_to_cart(
				array(
					'id'        => $variation['variation_id'],
					'quantity'  => 1,
					'variation' => $variation_request,
				)
			);
		} finally {
			remove_filter( 'woocommerce_add_to_cart_quantity', $filter, 10 );
		}

		$this->assertSame( array( 1, $product->get_id(), (int) $variation['variation_id'] ), $captured );
		$this->assertSame( 4, wc()->cart->get_cart_item( $cart_id )['quantity'] );
	}

	/**
	 * @testdox Add to cart rejects an attribute value outside the configured options, including when an Any variation exists.
	 */
	public function test_add_to_cart_rejects_attribute_value_outside_options_when_any_variation_exists(): void {
		$product   = new \WC_Product_Variable();
		$attribute = new \WC_Product_Attribute();
		$attribute->set_name( 'Color' );
		$attribute->set_options( array( 'Red', 'Blue' ) );
		$attribute->set_variation( true );
		$product->set_attributes( array( $attribute ) );
		$product->save();

		$red = new \WC_Product_Variation();
		$red->set_parent_id( $product->get_id() );
		$red->set_attributes( array( 'color' => 'Red' ) );
		$red->set_regular_price( '5' );
		$red->save();

		$any = new \WC_Product_Variation();
		$any->set_parent_id( $product->get_id() );
		$any->set_attributes( array( 'color' => '' ) );
		$any->set_regular_price( '4' );
		$any->save();

		try {
			( new CartController() )->add_to_cart(
				array(
					'id'        => $product->get_id(),
					'quantity'  => 1,
					'variation' => array(
						array(
							'attribute' => 'Color',
							'value'     => 'Green',
						),
					),
				)
			);
			$this->fail( 'Posting an attribute value that is not an option should be rejected, including when an Any variation exists.' );
		} catch ( RouteException $exception ) {
			$this->assertSame( 'woocommerce_rest_invalid_variation_data', $exception->getErrorCode() );
			$this->assertStringContainsString( 'Invalid value posted for Color', $exception->getMessage() );
		}
	}

	/**
	 * @testdox Store API cart validation removes individual-use conflicts left in a saved cart.
	 */
	public function test_validate_cart_coupons_removes_individual_use_conflict_after_setting_change(): void {
		$fixtures = new FixtureData();
		$product  = $fixtures->get_simple_product(
			array(
				'name'          => 'Coupon Conflict Product',
				'regular_price' => 100,
			)
		);

		wc()->cart->empty_cart();
		wc()->cart->add_to_cart( $product->get_id(), 1 );

		$coupon_one = \WC_Helper_Coupon::create_coupon( 'store-api-combo1' );
		$coupon_two = \WC_Helper_Coupon::create_coupon( 'store-api-combo2' );

		$this->assertTrue( wc()->cart->add_discount( $coupon_one->get_code() ) );
		$this->assertTrue( wc()->cart->add_discount( $coupon_two->get_code() ) );

		$coupon_one->set_individual_use( true );
		$coupon_one->save();

		$controller = new CartController();
		try {
			$controller->validate_cart_coupons();
			$this->fail( 'Expected InvalidCartException for an individual-use coupon conflict.' );
		} catch ( \Automattic\WooCommerce\StoreApi\Exceptions\InvalidCartException $exception ) {
			$this->assertSame( 'woocommerce_coupons_error', $exception->getErrorCode() );
			$this->assertStringContainsString( 'store-api-combo2', $exception->getError()->get_error_message() );
		}

		$this->assertSame( array( 'store-api-combo1' ), array_values( wc()->cart->get_applied_coupons() ) );
		wc()->cart->empty_cart();
	}

	/**
	 * @testdox Store API cart validation allows coupons retained via woocommerce_apply_individual_use_coupon.
	 */
	public function test_validate_cart_coupons_allows_coupons_retained_with_individual_use(): void {
		$fixtures = new FixtureData();
		$product  = $fixtures->get_simple_product(
			array(
				'name'          => 'Retained Coupon Product',
				'regular_price' => 100,
			)
		);

		wc()->cart->empty_cart();
		wc()->cart->add_to_cart( $product->get_id(), 1 );

		$keep_coupon = \WC_Helper_Coupon::create_coupon( 'store-api-keep-me' );
		$iu_coupon   = \WC_Helper_Coupon::create_coupon( 'store-api-iu-keep' );
		$iu_coupon->set_individual_use( true );
		$iu_coupon->save();

		$retain_filter = static function () {
			return array( 'store-api-keep-me' );
		};

		$this->assertTrue( wc()->cart->add_discount( $keep_coupon->get_code() ) );

		add_filter( 'woocommerce_apply_individual_use_coupon', $retain_filter );
		$this->assertTrue( wc()->cart->add_discount( $iu_coupon->get_code() ) );
		$this->assertCount( 2, wc()->cart->get_applied_coupons() );

		$controller = new CartController();
		$controller->validate_cart_coupons();

		$this->assertCount( 2, wc()->cart->get_applied_coupons() );

		remove_filter( 'woocommerce_apply_individual_use_coupon', $retain_filter );
		wc()->cart->empty_cart();
	}

	/**
	 * @testdox Add to cart rejects a variation when an earlier variation matches.
	 */
	public function test_add_to_cart_rejects_a_variation_when_an_earlier_variation_matches(): void {
		$product   = new \WC_Product_Variable();
		$attribute = new \WC_Product_Attribute();
		$attribute->set_name( 'Color' );
		$attribute->set_options( array( 'Red' ) );
		$attribute->set_variation( true );
		$product->set_attributes( array( $attribute ) );
		$product->save();

		$red = new \WC_Product_Variation();
		$red->set_parent_id( $product->get_id() );
		$red->set_attributes( array( 'color' => 'Red' ) );
		$red->set_regular_price( '10' );
		$red->set_menu_order( 0 );
		$red->save();

		$any = new \WC_Product_Variation();
		$any->set_parent_id( $product->get_id() );
		$any->set_attributes( array( 'color' => '' ) );
		$any->set_regular_price( '5' );
		$any->set_menu_order( 1 );
		$any->save();

		try {
			( new CartController() )->add_to_cart(
				array(
					'id'        => $any->get_id(),
					'quantity'  => 1,
					'variation' => array(
						array(
							'attribute' => 'Color',
							'value'     => 'Red',
						),
					),
				)
			);
			$this->fail( 'Add to cart should reject a variation when an earlier variation matches.' );
		} catch ( RouteException $exception ) {
			$this->assertSame( 'woocommerce_rest_invalid_variation_data', $exception->getErrorCode() );
			$this->assertSame( 'The selected options belong to a different variation of this product.', $exception->getMessage() );
		}
	}
}
