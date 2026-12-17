<?php
/**
 * Unit tests for WC_Discounts class.
 *
 * @package WooCommerce\Tests.
 */

use Automattic\WooCommerce\Enums\OrderStatus;

/**
  * Class WC_Discounts_Tests.
  */
class WC_Discounts_Tests extends WC_Unit_Test_Case {

	/**
	 * Tear down test fixtures.
	 *
	 * The current user is an in-memory global that the per-test DB transaction does not
	 * roll back, so reset it explicitly to avoid leaking state into other tests.
	 */
	public function tearDown(): void {
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	/**
	 * Helper method to create limited coupon.
	 */
	private function create_limited_coupon() {
		update_option( 'woocommerce_hold_stock_minutes', 60 );
		return WC_Helper_Coupon::create_coupon(
			'coupon4one' . microtime( true ) . wp_generate_password( 6, false, false ),
			array(
				'usage_limit'          => 1,
				'usage_limit_per_user' => 1,
			)
		);
	}

	/**
	 * Helper method to create customer.
	 */
	public function create_customer() {
		$username = sanitize_title( 'testusername-' . microtime( true ) . wp_generate_password( 6, false, false ) );
		$customer = new WC_Customer();
		$customer->set_username( $username );
		$customer->set_password( 'test123' );
		$customer->set_email( "$username@woo.local" );
		$customer->save();
		return $customer;
	}

	/**
	 * Test if coupon is valid when usage limit is reached for guest
	 */
	public function test_is_coupon_valid_when_limit_reached_for_guest() {
		$coupon     = $this->create_limited_coupon();
		$data_store = WC_Data_Store::load( 'coupon' );

		$result = $data_store->check_and_hold_coupon( $coupon );
		$this->assertNotNull( $result );

		wp_set_current_user( 0 );
		$valid = ( new WC_Discounts() )->is_coupon_valid( $coupon );
		$this->assertWPError( $valid );
		$this->assertEquals( $coupon->get_coupon_error( WC_Coupon::E_WC_COUPON_USAGE_LIMIT_COUPON_STUCK_GUEST ), $valid->get_error_message() );
	}

	/**
	 * Test if coupon is valid when usage limit is reached for logged in user.
	 */
	public function test_is_coupon_valid_when_limit_reached_for_user() {
		$coupon     = $this->create_limited_coupon();
		$customer   = $this->create_customer();
		$data_store = WC_Data_Store::load( 'coupon' );
		$order      = wc_create_order(
			array(
				'status'      => OrderStatus::PENDING,
				'customer_id' => $customer->get_id(),
			)
		);
		$order->save();

		$result = $data_store->check_and_hold_coupon( $coupon );
		$this->assertNotNull( $result );

		wp_set_current_user( $customer->get_id() );
		$valid = ( new WC_Discounts() )->is_coupon_valid( $coupon );
		$this->assertWPError( $valid );
		$this->assertEquals( $coupon->get_coupon_error( WC_Coupon::E_WC_COUPON_USAGE_LIMIT_COUPON_STUCK ), $valid->get_error_message() );
	}

	/**
	 * Test if coupon is valid when usage limit per user is reached for logged in user.
	 */
	public function test_is_coupon_valid_per_user_when_limit_reached_for_user() {
		$coupon     = $this->create_limited_coupon();
		$data_store = WC_Data_Store::load( 'coupon' );
		$customer   = $this->create_customer();

		$result = $data_store->check_and_hold_coupon_for_user( $coupon, array( $customer->get_id() ), $customer->get_id() );
		$this->assertNotNull( $result );

		wp_set_current_user( $customer->get_id() );
		$valid = ( new WC_Discounts() )->is_coupon_valid( $coupon );
		$this->assertWPError( $valid );
		$this->assertEquals( $coupon->get_coupon_error( WC_Coupon::E_WC_COUPON_USAGE_LIMIT_COUPON_STUCK ), $valid->get_error_message() );
	}

	/**
	 * Test if coupon is valid (it shouldn't be) if it has been placed in the trash.
	 */
	public function test_is_trashed_coupon_valid() {
		$coupon = new WC_Coupon( uniqid() );
		$coupon->set_discount_type( 'fixed_cart' );
		$coupon->set_amount( 10 );
		$coupon->save();

		$discounts = new WC_Discounts();
		$this->assertTrue( $discounts->is_coupon_valid( $coupon ), 'Newly created coupon is initially valid.' );

		wp_trash_post( $coupon->get_id() );
		$coupon = new WC_Coupon( $coupon );
		$result = $discounts->is_coupon_valid( $coupon );
		$this->assertInstanceOf( WP_Error::class, $result, 'Once trashed, the coupon is no longer valid.' );
		$this->assertEquals( 'invalid_coupon', $result->get_error_code(), 'We receive an appropriate WP_Error.' );
	}

	/**
	 * Add a product to the cart and apply a 50% coupon while coupons are enabled.
	 *
	 * @return WC_Coupon The applied coupon.
	 */
	private function apply_percent_coupon_to_cart(): WC_Coupon {
		update_option( 'woocommerce_enable_coupons', 'yes' );
		WC()->cart->empty_cart();

		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( 10 );
		$product->set_virtual( true );
		$product->save();
		WC()->cart->add_to_cart( $product->get_id(), 1 );

		$coupon = WC_Helper_Coupon::create_coupon(
			'half' . wp_generate_password( 6, false, false ),
			array(
				'discount_type' => 'percent',
				'coupon_amount' => '50',
			)
		);
		$this->assertTrue( WC()->cart->apply_coupon( $coupon->get_code() ), 'The coupon applies while coupons are enabled.' );

		return $coupon;
	}

	/**
	 * @testdox is_coupon_valid rejects a coupon already applied to the cart once coupons are disabled.
	 */
	public function test_is_coupon_valid_rejects_applied_coupon_when_coupons_are_disabled(): void {
		$coupon = $this->apply_percent_coupon_to_cart();

		update_option( 'woocommerce_enable_coupons', 'no' );

		$result = ( new WC_Discounts( WC()->cart ) )->is_coupon_valid( $coupon );
		$this->assertWPError( $result, 'Coupons are disabled, so the applied coupon should be invalid.' );
		$this->assertSame( 'Coupons are disabled.', $result->get_error_message(), 'The error should say coupons are disabled.' );
	}

	/**
	 * @testdox Cart totals and cart checks drop an applied coupon once coupons are disabled.
	 */
	public function test_cart_drops_applied_coupon_when_coupons_are_disabled(): void {
		$coupon = $this->apply_percent_coupon_to_cart();
		WC()->cart->calculate_totals();
		$this->assertEquals( 5, WC()->cart->get_discount_total(), 'The coupon discounts the cart while coupons are enabled.' );

		update_option( 'woocommerce_enable_coupons', 'no' );
		WC()->cart->calculate_totals();
		$this->assertEquals( 0, WC()->cart->get_discount_total(), 'No discount should be applied once coupons are disabled.' );
		$this->assertEquals( 10, WC()->cart->get_total( 'edit' ), 'The cart total should be the full price.' );

		WC()->cart->check_cart_coupons();
		$this->assertNotContains( $coupon->get_code(), WC()->cart->get_applied_coupons(), 'The coupon should be removed from the cart.' );
	}

	/**
	 * @testdox is_coupon_valid keeps an applied coupon valid when the coupons filter overrides the setting.
	 * @testWith ["no", true]
	 *           ["yes", false]
	 *
	 * @param string $option_value  Value of the woocommerce_enable_coupons option.
	 * @param bool   $filter_result Value returned from the woocommerce_coupons_enabled filter.
	 */
	public function test_is_coupon_valid_follows_coupons_enabled_filter( string $option_value, bool $filter_result ): void {
		$coupon = $this->apply_percent_coupon_to_cart();

		update_option( 'woocommerce_enable_coupons', $option_value );
		add_filter( 'woocommerce_coupons_enabled', $filter_result ? '__return_true' : '__return_false' );

		$this->assertTrue( ( new WC_Discounts( WC()->cart ) )->is_coupon_valid( $coupon ), 'The applied coupon should stay valid.' );
	}

	/**
	 * Add a 10% off virtual coupon, through the woocommerce_get_shop_coupon_data filter.
	 *
	 * @param string $added_code Code of the coupon to add.
	 */
	private function add_virtual_coupon( string $added_code ): void {
		add_filter(
			'woocommerce_get_shop_coupon_data',
			function ( $data, $code ) use ( $added_code ) {
				return $added_code === $code ? array(
					'discount_type' => 'percent',
					'amount'        => 10,
				) : $data;
			},
			10,
			2
		);
	}

	/**
	 * @testdox is_coupon_valid accepts a virtual coupon while coupons are disabled.
	 */
	public function test_is_coupon_valid_accepts_virtual_coupon_when_coupons_are_disabled(): void {
		$this->apply_percent_coupon_to_cart();
		$this->add_virtual_coupon( 'bulk discount' );

		update_option( 'woocommerce_enable_coupons', 'no' );

		$this->assertTrue( ( new WC_Discounts( WC()->cart ) )->is_coupon_valid( new WC_Coupon( 'bulk discount' ) ), 'The setting should not apply to a virtual coupon.' );
	}

	/**
	 * @testdox A virtual coupon keeps discounting the cart while coupons are disabled, and a stored coupon next to it is removed.
	 */
	public function test_cart_keeps_only_virtual_coupon_when_coupons_are_disabled(): void {
		$stored_coupon = $this->apply_percent_coupon_to_cart();
		$this->add_virtual_coupon( 'bulk discount' );
		WC()->cart->set_applied_coupons( array( $stored_coupon->get_code(), 'bulk discount' ) );

		update_option( 'woocommerce_enable_coupons', 'no' );
		wc_clear_notices();
		WC()->cart->check_cart_coupons();
		WC()->cart->calculate_totals();

		$this->assertSame( array( 'bulk discount' ), array_values( WC()->cart->get_applied_coupons() ), 'Only the stored coupon should be removed.' );
		$this->assertCount( 1, wc_get_notices( 'error' ), 'Only the stored coupon should be reported as removed.' );
		$this->assertEquals( 1, WC()->cart->get_discount_total(), 'Only the virtual coupon should discount the cart.' );
		$this->assertEquals( 9, WC()->cart->get_total( 'edit' ), 'The cart total should include that discount.' );
	}

	/**
	 * @testdox is_coupon_valid rejects a stored coupon once coupons are disabled, even when the filter returns data for it.
	 */
	public function test_is_coupon_valid_rejects_stored_coupon_with_filter_data_when_coupons_are_disabled(): void {
		$code = $this->apply_percent_coupon_to_cart()->get_code();
		$this->add_virtual_coupon( $code );
		$coupon = new WC_Coupon( $code );
		$this->assertTrue( $coupon->get_virtual(), 'The filter should make the stored coupon virtual.' );

		update_option( 'woocommerce_enable_coupons', 'no' );

		$result = ( new WC_Discounts( WC()->cart ) )->is_coupon_valid( $coupon );
		$this->assertWPError( $result, 'A code that exists as a stored coupon should be invalid while coupons are disabled.' );
		$this->assertSame( 'Coupons are disabled.', $result->get_error_message(), 'The error should say coupons are disabled.' );
	}

	/**
	 * @testdox is_coupon_valid for an order is unaffected by the coupons setting.
	 */
	public function test_is_coupon_valid_for_order_ignores_coupons_setting(): void {
		$coupon = WC_Helper_Coupon::create_coupon( 'order' . wp_generate_password( 6, false, false ) );
		$order  = WC_Helper_Order::create_order();

		update_option( 'woocommerce_enable_coupons', 'no' );

		$this->assertTrue( ( new WC_Discounts( $order ) )->is_coupon_valid( $coupon ), 'Order coupons are validated without the store-wide setting.' );
	}

	/**
	 * @testdox is_coupon_valid rejects a coupon when the cart subtotal is below its minimum spend.
	 */
	public function test_is_coupon_valid_rejects_below_minimum_spend() {
		update_option( 'woocommerce_calc_taxes', 'no' );
		WC()->cart->empty_cart();

		$product = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 20 ) );
		$coupon  = new WC_Coupon();
		$coupon->set_props(
			array(
				'discount_type'  => 'fixed_cart',
				'amount'         => 10,
				'minimum_amount' => 50,
			)
		);
		$coupon->save();

		// $20 < $50 minimum.
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		$discounts = new WC_Discounts( WC()->cart );

		$result = $discounts->is_coupon_valid( $coupon );
		$this->assertWPError( $result, 'coupon below minimum spend should be invalid' );
		$this->assertEquals( $coupon->get_coupon_error( WC_Coupon::E_WC_COUPON_MIN_SPEND_LIMIT_NOT_MET ), $result->get_error_message() );
	}

	/**
	 * @testdox is_coupon_valid rejects a product/category-restricted coupon when the cart has none of its products.
	 */
	public function test_is_coupon_valid_rejects_non_included_product() {
		update_option( 'woocommerce_calc_taxes', 'no' );
		WC()->cart->empty_cart();

		$included = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 20 ) );
		$other    = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 20 ) );
		$coupon   = new WC_Coupon();
		$coupon->set_props(
			array(
				'code'          => 'included-only',
				'discount_type' => 'fixed_cart',
				'amount'        => 10,
				'product_ids'   => array( $included->get_id() ),
			)
		);
		$coupon->save();

		// Not the included product.
		WC()->cart->add_to_cart( $other->get_id(), 1 );
		$discounts = new WC_Discounts( WC()->cart );

		$result = $discounts->is_coupon_valid( $coupon );
		$this->assertWPError( $result, 'coupon should not apply to non-included products' );
		// The product_ids rule throws its own inline message (class-wc-discounts.php) rather than
		// routing through WC_Coupon::get_coupon_error(), so assert that stable phrase directly.
		$this->assertStringContainsString( 'is not applicable to selected products.', $result->get_error_message() );
	}

	/**
	 * @testdox is_coupon_valid rejects a coupon when the cart contains one of its excluded products.
	 *
	 * Closes the gap left by the e2e "excluded product/category" test, which never applied the excluded coupon.
	 */
	public function test_is_coupon_valid_rejects_excluded_product() {
		update_option( 'woocommerce_calc_taxes', 'no' );
		WC()->cart->empty_cart();

		$excluded = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 20 ) );
		$coupon   = new WC_Coupon();
		$coupon->set_props(
			array(
				'discount_type'        => 'fixed_cart',
				'amount'               => 20,
				'excluded_product_ids' => array( $excluded->get_id() ),
			)
		);
		$coupon->save();

		WC()->cart->add_to_cart( $excluded->get_id(), 1 );
		$discounts = new WC_Discounts( WC()->cart );

		$result = $discounts->is_coupon_valid( $coupon );
		$this->assertWPError( $result, 'coupon should be rejected when an excluded product is in the cart' );
		$this->assertEquals( $coupon->get_coupon_error( WC_Coupon::E_WC_COUPON_EXCLUDED_PRODUCTS ), $result->get_error_message() );
	}

	/**
	 * @testdox is_coupon_valid rejects an email-restricted coupon for a non-matching customer.
	 */
	public function test_is_coupon_valid_rejects_disallowed_email() {
		update_option( 'woocommerce_calc_taxes', 'no' );
		WC()->cart->empty_cart();

		$product = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 20 ) );
		$coupon  = new WC_Coupon();
		$coupon->set_props(
			array(
				'discount_type'      => 'fixed_cart',
				'amount'             => 25,
				'email_restrictions' => array( 'allowed@example.com' ),
			)
		);
		$coupon->save();

		wp_set_current_user( 0 );
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		$discounts = new WC_Discounts( WC()->cart );

		$result = $discounts->is_coupon_valid( $coupon );
		$this->assertWPError( $result, 'email-restricted coupon should be invalid for a non-matching customer' );
		$this->assertEquals( $coupon->get_coupon_error( WC_Coupon::E_WC_COUPON_NOT_YOURS_REMOVED ), $result->get_error_message() );
	}

	/**
	 * @testdox The woocommerce_coupon_is_valid_for_product_ids filter can bypass or force product ID validation.
	 */
	public function test_product_ids_validation_filter() {
		$in_cart     = WC_Helper_Product::create_simple_product();
		$not_in_cart = WC_Helper_Product::create_simple_product();
		WC()->cart->add_to_cart( $in_cart->get_id(), 1 );
		$discounts = new WC_Discounts( WC()->cart );

		$coupon = new WC_Coupon();
		$coupon->set_props(
			array(
				'discount_type' => 'fixed_cart',
				'amount'        => 10,
				'product_ids'   => array( $not_in_cart->get_id() ),
			)
		);
		$coupon->save();

		$result = $discounts->is_coupon_valid( $coupon );
		$this->assertWPError( $result, 'A coupon restricted to a product not in the cart should be invalid.' );
		$this->assertStringContainsString( 'is not applicable to selected products', $result->get_error_message(), 'The failure should come from the product_ids check.' );

		add_filter( 'woocommerce_coupon_is_valid_for_product_ids', '__return_true' );
		$this->assertTrue( $discounts->is_coupon_valid( $coupon ), 'Returning true from the filter should bypass the product ID restriction.' );
		remove_filter( 'woocommerce_coupon_is_valid_for_product_ids', '__return_true' );

		$this->assertWPError( $discounts->is_coupon_valid( $coupon ), 'Normal validation should resume once the filter is removed.' );

		$valid_coupon = new WC_Coupon();
		$valid_coupon->set_props(
			array(
				'discount_type' => 'fixed_cart',
				'amount'        => 10,
				'product_ids'   => array( $in_cart->get_id() ),
			)
		);
		$valid_coupon->save();

		$this->assertTrue( $discounts->is_coupon_valid( $valid_coupon ), 'A coupon restricted to a product in the cart should be valid.' );
		add_filter( 'woocommerce_coupon_is_valid_for_product_ids', '__return_false' );
		$result = $discounts->is_coupon_valid( $valid_coupon );
		$this->assertWPError( $result, 'Returning false from the filter should force rejection.' );
		$this->assertStringContainsString( 'is not applicable to selected products', $result->get_error_message(), 'Forced rejection should surface the product_ids error.' );
	}

	/**
	 * @testdox The woocommerce_coupon_is_valid_for_product_categories filter can bypass or force category validation.
	 */
	public function test_product_categories_validation_filter() {
		$product = WC_Helper_Product::create_simple_product();
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		$discounts = new WC_Discounts( WC()->cart );

		$term   = wp_insert_term( 'coupon-cat-' . uniqid(), 'product_cat' );
		$coupon = new WC_Coupon();
		$coupon->set_props(
			array(
				'discount_type'      => 'fixed_cart',
				'amount'             => 10,
				'product_categories' => array( $term['term_id'] ),
			)
		);
		$coupon->save();

		$result = $discounts->is_coupon_valid( $coupon );
		$this->assertWPError( $result, 'A coupon restricted to a category none of the cart items belong to should be invalid.' );
		$this->assertStringContainsString( 'is not applicable to selected products', $result->get_error_message(), 'The failure should come from the product_categories check.' );

		add_filter( 'woocommerce_coupon_is_valid_for_product_categories', '__return_true' );
		$this->assertTrue( $discounts->is_coupon_valid( $coupon ), 'Returning true from the filter should bypass the category restriction.' );
		remove_filter( 'woocommerce_coupon_is_valid_for_product_categories', '__return_true' );

		// Force-reject a coupon that is otherwise valid for the cart's categories.
		$stocked_term = wp_insert_term( 'coupon-cat-stocked-' . uniqid(), 'product_cat' );
		$categorized  = WC_Helper_Product::create_simple_product();
		$categorized->set_category_ids( array( $stocked_term['term_id'] ) );
		$categorized->save();
		WC()->cart->add_to_cart( $categorized->get_id(), 1 );
		$discounts = new WC_Discounts( WC()->cart );

		$valid_coupon = new WC_Coupon();
		$valid_coupon->set_props(
			array(
				'discount_type'      => 'fixed_cart',
				'amount'             => 10,
				'product_categories' => array( $stocked_term['term_id'] ),
			)
		);
		$valid_coupon->save();

		$this->assertTrue( $discounts->is_coupon_valid( $valid_coupon ), 'A coupon whose category is in the cart should be valid.' );
		add_filter( 'woocommerce_coupon_is_valid_for_product_categories', '__return_false' );
		$result = $discounts->is_coupon_valid( $valid_coupon );
		$this->assertWPError( $result, 'Returning false from the filter should force rejection.' );
		$this->assertStringContainsString( 'is not applicable to selected products', $result->get_error_message(), 'Forced rejection should surface the product_categories error.' );
	}

	/**
	 * @testdox The woocommerce_coupon_is_valid_for_excluded_items filter can bypass or force excluded item validation.
	 */
	public function test_excluded_items_validation_filter() {
		$product = WC_Helper_Product::create_simple_product();
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		$discounts = new WC_Discounts( WC()->cart );

		// excluded_items only runs for product-type coupons (e.g. percent).
		$coupon = new WC_Coupon();
		$coupon->set_props(
			array(
				'discount_type'        => 'percent',
				'amount'               => 10,
				'excluded_product_ids' => array( $product->get_id() ),
			)
		);
		$coupon->save();

		$result = $discounts->is_coupon_valid( $coupon );
		$this->assertWPError( $result, 'A product coupon whose only cart item is excluded should be invalid.' );
		$this->assertStringContainsString( 'is not applicable to selected products', $result->get_error_message(), 'The failure should come from the excluded_items check.' );

		add_filter( 'woocommerce_coupon_is_valid_for_excluded_items', '__return_true' );
		$this->assertTrue( $discounts->is_coupon_valid( $coupon ), 'Returning true from the filter should bypass the excluded item restriction.' );
		remove_filter( 'woocommerce_coupon_is_valid_for_excluded_items', '__return_true' );

		// Force-reject an unrestricted product coupon that is otherwise valid for the cart items.
		$valid_coupon = new WC_Coupon();
		$valid_coupon->set_props(
			array(
				'discount_type' => 'percent',
				'amount'        => 10,
			)
		);
		$valid_coupon->save();

		$this->assertTrue( $discounts->is_coupon_valid( $valid_coupon ), 'An unrestricted product coupon should be valid for the cart.' );
		add_filter( 'woocommerce_coupon_is_valid_for_excluded_items', '__return_false' );
		$result = $discounts->is_coupon_valid( $valid_coupon );
		$this->assertWPError( $result, 'Returning false from the filter should force rejection.' );
		$this->assertStringContainsString( 'is not applicable to selected products', $result->get_error_message(), 'Forced rejection should surface the excluded_items error.' );
	}

	/**
	 * @testdox The woocommerce_coupon_is_valid_for_sale_items filter can bypass or force sale item validation.
	 */
	public function test_sale_items_validation_filter() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( 10 );
		$product->set_sale_price( 5 );
		$product->save();
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		$discounts = new WC_Discounts( WC()->cart );

		// sale_items runs for cart-type coupons that exclude sale items.
		$coupon = new WC_Coupon();
		$coupon->set_props(
			array(
				'discount_type'      => 'fixed_cart',
				'amount'             => 10,
				'exclude_sale_items' => true,
			)
		);
		$coupon->save();

		$result = $discounts->is_coupon_valid( $coupon );
		$this->assertWPError( $result, 'A coupon excluding sale items should be invalid when the cart holds a sale item.' );
		$this->assertStringContainsString( 'is not valid for sale items', $result->get_error_message(), 'The failure should come from the sale_items check.' );

		add_filter( 'woocommerce_coupon_is_valid_for_sale_items', '__return_true' );
		$this->assertTrue( $discounts->is_coupon_valid( $coupon ), 'Returning true from the filter should bypass the sale item restriction.' );
		remove_filter( 'woocommerce_coupon_is_valid_for_sale_items', '__return_true' );

		// Force-reject a sale-exclusion coupon that is otherwise valid (cart holds no sale items).
		WC()->cart->empty_cart();
		$regular = WC_Helper_Product::create_simple_product();
		$regular->set_regular_price( 10 );
		$regular->save();
		WC()->cart->add_to_cart( $regular->get_id(), 1 );
		$discounts = new WC_Discounts( WC()->cart );

		$valid_coupon = new WC_Coupon();
		$valid_coupon->set_props(
			array(
				'discount_type'      => 'fixed_cart',
				'amount'             => 10,
				'exclude_sale_items' => true,
			)
		);
		$valid_coupon->save();

		$this->assertTrue( $discounts->is_coupon_valid( $valid_coupon ), 'A sale-exclusion coupon should be valid when the cart has no sale items.' );
		add_filter( 'woocommerce_coupon_is_valid_for_sale_items', '__return_false' );
		$result = $discounts->is_coupon_valid( $valid_coupon );
		$this->assertWPError( $result, 'Returning false from the filter should force rejection.' );
		$this->assertStringContainsString( 'is not valid for sale items', $result->get_error_message(), 'Forced rejection should surface the sale_items error.' );
	}

	/**
	 * @testdox The woocommerce_coupon_is_valid_for_excluded_product_ids filter can bypass excluded product ID validation.
	 */
	public function test_excluded_product_ids_validation_filter() {
		$product = WC_Helper_Product::create_simple_product();
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		$discounts = new WC_Discounts( WC()->cart );

		// excluded_product_ids runs for cart-type coupons.
		$coupon = new WC_Coupon();
		$coupon->set_props(
			array(
				'discount_type'        => 'fixed_cart',
				'amount'               => 10,
				'excluded_product_ids' => array( $product->get_id() ),
			)
		);
		$coupon->save();

		$result = $discounts->is_coupon_valid( $coupon );
		$this->assertWPError( $result, 'A coupon excluding the only cart product should be invalid.' );
		$this->assertStringContainsString( 'is not applicable to the products', $result->get_error_message(), 'The failure should come from the excluded_product_ids check.' );

		add_filter( 'woocommerce_coupon_is_valid_for_excluded_product_ids', '__return_true' );
		$this->assertTrue( $discounts->is_coupon_valid( $coupon ), 'Returning true from the filter should bypass the excluded product restriction.' );
		remove_filter( 'woocommerce_coupon_is_valid_for_excluded_product_ids', '__return_true' );

		// Force-reject when no cart item matched: the generic message is used, not a dangling empty list.
		$unmatched_coupon = new WC_Coupon();
		$unmatched_coupon->set_props(
			array(
				'discount_type'        => 'fixed_cart',
				'amount'               => 10,
				'excluded_product_ids' => array( $product->get_id() + 999 ),
			)
		);
		$unmatched_coupon->save();

		$this->assertTrue( $discounts->is_coupon_valid( $unmatched_coupon ), 'A coupon excluding a product not in the cart is valid by default.' );
		add_filter( 'woocommerce_coupon_is_valid_for_excluded_product_ids', '__return_false' );
		$result = $discounts->is_coupon_valid( $unmatched_coupon );
		$this->assertWPError( $result, 'Returning false should reject even when no excluded product is in the cart.' );
		$this->assertStringContainsString( 'is not applicable to selected products', $result->get_error_message(), 'With no matched products the generic message is used.' );
		$this->assertStringNotContainsString( 'products: .', $result->get_error_message(), 'The rejection message should not contain an empty product list.' );
	}

	/**
	 * @testdox The woocommerce_coupon_is_valid_for_excluded_product_categories filter can bypass or force excluded category validation.
	 */
	public function test_excluded_product_categories_validation_filter() {
		$term    = wp_insert_term( 'excl-cat-' . uniqid(), 'product_cat' );
		$product = WC_Helper_Product::create_simple_product();
		$product->set_category_ids( array( $term['term_id'] ) );
		$product->save();
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		$discounts = new WC_Discounts( WC()->cart );

		// excluded_product_categories runs for cart-type coupons.
		$coupon = new WC_Coupon();
		$coupon->set_props(
			array(
				'discount_type'               => 'fixed_cart',
				'amount'                      => 10,
				'excluded_product_categories' => array( $term['term_id'] ),
			)
		);
		$coupon->save();

		$result = $discounts->is_coupon_valid( $coupon );
		$this->assertWPError( $result, 'A coupon excluding the cart product\'s category should be invalid.' );
		$this->assertStringContainsString( 'is not applicable to the categories', $result->get_error_message(), 'The failure should come from the excluded_product_categories check.' );

		add_filter( 'woocommerce_coupon_is_valid_for_excluded_product_categories', '__return_true' );
		$this->assertTrue( $discounts->is_coupon_valid( $coupon ), 'Returning true from the filter should bypass the excluded category restriction.' );
		remove_filter( 'woocommerce_coupon_is_valid_for_excluded_product_categories', '__return_true' );

		// Force-reject when no cart item is in the excluded category: the generic message is used.
		$unused_term      = wp_insert_term( 'excl-cat-unused-' . uniqid(), 'product_cat' );
		$unmatched_coupon = new WC_Coupon();
		$unmatched_coupon->set_props(
			array(
				'discount_type'               => 'fixed_cart',
				'amount'                      => 10,
				'excluded_product_categories' => array( $unused_term['term_id'] ),
			)
		);
		$unmatched_coupon->save();

		$this->assertTrue( $discounts->is_coupon_valid( $unmatched_coupon ), 'A coupon excluding a category not in the cart is valid by default.' );
		add_filter( 'woocommerce_coupon_is_valid_for_excluded_product_categories', '__return_false' );
		$result = $discounts->is_coupon_valid( $unmatched_coupon );
		$this->assertWPError( $result, 'Returning false should reject even when no excluded category is in the cart.' );
		$this->assertStringContainsString( 'is not applicable to selected products', $result->get_error_message(), 'With no matched categories the generic message is used.' );
	}

	/**
	 * @testdox A fixed cart coupon larger than the item stops at the item price when the price ends in half a cent.
	 */
	public function test_fixed_cart_coupon_stops_at_half_cent_item_price(): void {
		update_option( 'woocommerce_calc_taxes', 'no' );
		$product = WC_Helper_Product::create_simple_product(
			true,
			array(
				'regular_price' => 9.995,
				'price'         => 9.995,
			)
		);
		$coupon  = WC_Helper_Coupon::create_coupon(
			'fixed-cart-25',
			array(
				'discount_type' => 'fixed_cart',
				'coupon_amount' => '25',
			)
		);
		WC()->cart->add_to_cart( $product->get_id(), 1 );

		$discounts = new WC_Discounts( WC()->cart );
		$discounts->apply_coupon( $coupon );

		$this->assertEquals( 1000, $discounts->get_discounts_by_coupon( true )[ $coupon->get_code() ], 'The discount should stop at the rounded item price' );
		$this->assertSame( 0, $discounts->get_discounted_price_in_cents( current( $discounts->get_items() ) ), 'A used-up item should have nothing left to discount' );
	}

	/**
	 * Data provider for test_percent_coupon_discount_capped_at_line_price_does_not_move_to_other_lines.
	 *
	 * @return array[] First coupon type and amount, 50% coupon item limit, expected 50% coupon discount on the cheap line in cents.
	 */
	public function provide_capped_percent_coupon_cases(): array {
		return array(
			'percent then percent limited to 1 item' => array( 'percent', '70', '1', 0 ),
			'fixed product then percent, no limit'   => array( 'fixed_product', '70', '', 20000 ),
		);
	}

	/**
	 * @testdox A percent coupon capped at a line already reduced by another coupon does not move the cut-off amount to other lines.
	 *
	 * @dataProvider provide_capped_percent_coupon_cases
	 *
	 * @param string $first_type     Discount type of the coupon restricted to the expensive product.
	 * @param string $first_amount   Amount of that coupon.
	 * @param string $limit_items    Item limit of the 50% coupon.
	 * @param int    $expected_cheap Expected discount of the 50% coupon on the cheap line, in cents.
	 */
	public function test_percent_coupon_discount_capped_at_line_price_does_not_move_to_other_lines( string $first_type, string $first_amount, string $limit_items, int $expected_cheap ): void {
		update_option( 'woocommerce_calc_taxes', 'no' );
		$expensive = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 100 ) );
		$cheap     = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 0.2 ) );

		$first_coupon  = WC_Helper_Coupon::create_coupon(
			'first-' . $first_type,
			array(
				'discount_type' => $first_type,
				'coupon_amount' => $first_amount,
				'product_ids'   => (string) $expensive->get_id(),
			)
		);
		$second_coupon = WC_Helper_Coupon::create_coupon(
			'percent-50',
			array(
				'discount_type'          => 'percent',
				'coupon_amount'          => '50',
				'limit_usage_to_x_items' => $limit_items,
			)
		);

		$expensive_key = WC()->cart->add_to_cart( $expensive->get_id(), 1 );
		$cheap_key     = WC()->cart->add_to_cart( $cheap->get_id(), 2000 );

		$discounts = new WC_Discounts( WC()->cart );
		$discounts->apply_coupon( $first_coupon );
		$discounts->apply_coupon( $second_coupon );

		$by_coupon = $discounts->get_discounts( true );
		$this->assertSame( 0, (int) $by_coupon[ $first_coupon->get_code() ][ $cheap_key ], 'The first coupon should not discount the cheap line' );
		$this->assertSame( 3000, (int) $by_coupon[ $second_coupon->get_code() ][ $expensive_key ], 'The 50% coupon should stop at what is left of the expensive line' );
		$this->assertSame( $expected_cheap, (int) $by_coupon[ $second_coupon->get_code() ][ $cheap_key ], 'The amount cut off at the expensive line should not move to the cheap line' );
	}

	/**
	 * @testdox A percent coupon still adds rounding cents to lines that have a price left when another line is capped.
	 */
	public function test_percent_coupon_rounding_cents_reach_uncapped_lines_next_to_capped_line(): void {
		update_option( 'woocommerce_calc_taxes', 'no' );
		$expensive = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 100 ) );
		$cheap     = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 0.1 ) );

		$fixed_coupon   = WC_Helper_Coupon::create_coupon(
			'fixed-product-70',
			array(
				'discount_type' => 'fixed_product',
				'coupon_amount' => '70',
				'product_ids'   => (string) $expensive->get_id(),
			)
		);
		$percent_coupon = WC_Helper_Coupon::create_coupon(
			'percent-33',
			array(
				'discount_type' => 'percent',
				'coupon_amount' => '33',
			)
		);

		$expensive_key = WC()->cart->add_to_cart( $expensive->get_id(), 1 );
		$cheap_key     = WC()->cart->add_to_cart( $cheap->get_id(), 3 );

		$discounts = new WC_Discounts( WC()->cart );
		$discounts->apply_coupon( $fixed_coupon );
		$discounts->apply_coupon( $percent_coupon );

		$percent_discounts = $discounts->get_discounts( true )[ $percent_coupon->get_code() ];
		$this->assertSame( 3000, (int) $percent_discounts[ $expensive_key ], 'The percent coupon should stop at what is left of the expensive line' );
		$this->assertSame( 10, (int) $percent_discounts[ $cheap_key ], '33% of 0.30 should round to 0.10, not stay at 0.09 or take more' );
	}
}
