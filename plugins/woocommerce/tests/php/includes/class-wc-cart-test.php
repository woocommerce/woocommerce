<?php
/**
 * Unit tests for the WC_Cart_Test class.
 *
 * @package WooCommerce\Tests\Cart.
 */

use Automattic\WooCommerce\Checkout\Helpers\ReserveStock;
use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Internal\Checkout\PaymentRecovery;
use Automattic\WooCommerce\Tests\Blocks\Helpers\FixtureData;

/**
 * Class WC_Cart_Test
 */
class WC_Cart_Test extends \WC_Unit_Test_Case {

	/**
	 * Stores arguments received by the woocommerce_add_to_cart_quantity filter.
	 *
	 * @var array
	 */
	protected $add_to_cart_quantity_filter_args = array();

	/**
	 * Called before every test.
	 */
	public function setUp(): void {
		parent::setUp();
		$fixtures = new FixtureData();
		$fixtures->shipping_add_flat_rate();
	}

	/**
	 * tearDown.
	 */
	public function tearDown(): void {
		parent::tearDown();

		// The checkout fields may have been built while a test's filters were attached.
		$this->clear_checkout_fields();

		// The parent teardown only clears chosen_shipping_methods, through
		// WC_Shipping::reset_shipping(). Planted shipping_for_package_* rates survive and
		// make later shipping calculations fail on a missing package hash, so clear them
		// here, where a failing assertion cannot skip it.
		foreach ( array( 'shipping_method_counts', 'previous_shipping_methods', 'shipping_for_package_0', 'shipping_for_package_1', 'chosen_shipping_methods' ) as $key ) {
			WC()->session->set( $key, null );
		}
	}

	/**
	 * @testdox Order Again should enforce sold individually for variable products (no duplicates, qty forced to 1)
	 */
	public function test_order_again_enforces_sold_individually_for_variations() {
		$user_id = $this->factory->user->create();
		wp_set_current_user( $user_id );

		WC()->session = new WC_Session_Handler();
		WC()->session->init();
		WC()->session->set_customer_session_cookie( true );

		WC()->cart->empty_cart();
		WC()->session->set( 'wc_notices', null );

		$variable_product = new WC_Product_Variable();
		$variable_product->set_name( 'Sold individually variable product' );
		$variable_product->set_attributes(
			array( WC_Helper_Product::create_product_attribute_object( 'size', array( 'small' ) ) )
		);
		$variable_product->set_sold_individually( true );
		$variable_product->save();
		WC_Helper_Product::create_product_variation_object(
			$variable_product->get_id(),
			'SOLD INDIVIDUALLY VARIATION ' . microtime(),
			10,
			array( 'pa_size' => 'small' )
		);
		$variable_product = new WC_Product_Variable( $variable_product->get_id() );

		$variation_ids = $variable_product->get_children();
		$this->assertNotEmpty( $variation_ids, 'Expected at least one variation.' );
		$variation_id = (int) $variation_ids[0];
		$variation    = wc_get_product( $variation_id );

		$this->assertTrue( $variation->is_sold_individually(), 'Variation should be sold individually.' );

		$order = WC_Helper_Order::create_order( $user_id, $variation, array( 'status' => OrderStatus::COMPLETED ) );
		$this->assertGreaterThan( 0, $order->get_id(), 'Order should be created.' );

		$order_items = $order->get_items();
		$this->assertNotEmpty( $order_items, 'Order should have at least one item.' );
		$order_item = array_values( $order_items )[0];
		foreach ( $variation->get_attributes() as $att_key => $att_val ) {
			$order_item->add_meta_data( $att_key, $att_val, true );
		}
		$order_item->save();
		$order->save();

		$cart_session = new WC_Cart_Session( WC()->cart );
		$ref          = new ReflectionClass( WC_Cart_Session::class );
		$method       = $ref->getMethod( 'populate_cart_from_order' );
		$method->setAccessible( true );
		$current_cart = WC()->session->get( 'cart', null );
		$populated    = $method->invoke( $cart_session, $order->get_id(), $current_cart );
		WC()->session->set( 'cart', $populated );
		WC()->cart->set_cart_contents( $populated ? $populated : array() );

		$cart_contents = WC()->cart->get_cart();
		$this->assertCount( 1, $cart_contents, 'Cart should contain one item after Order Again for sold individually product.' );

		$only_item = array_values( $cart_contents )[0];
		$this->assertEquals( $variation_id, $only_item['variation_id'], 'Cart item should correspond to the ordered variation.' );
		$this->assertEquals( 1, $only_item['quantity'], 'Quantity should be forced to 1 for sold individually products.' );

		$available_variations     = $variable_product->get_available_variations();
		$attributes_for_variation = array();
		foreach ( $available_variations as $v ) {
			if ( (int) $v['variation_id'] === $variation_id ) {
				$attributes_for_variation = $v['attributes'];
				break;
			}
		}
		$this->assertNotEmpty( $attributes_for_variation, 'Expected to find attributes for variation.' );

		$added = WC()->cart->add_to_cart( $variable_product->get_id(), 1, $variation_id, $attributes_for_variation );
		$this->assertFalse( $added, 'Adding duplicate sold individually variation should be blocked.' );

		$notices = wc_get_notices();
		$this->assertArrayHasKey( 'error', $notices );
		$this->assertNotEmpty( $notices['error'], 'Expected an error notice when adding duplicate sold individually item.' );

		$cart_contents_after = WC()->cart->get_cart();
		$this->assertCount( 1, $cart_contents_after, 'Cart should still contain one item.' );
		$only_item_after = array_values( $cart_contents_after )[0];
		$this->assertEquals( 1, $only_item_after['quantity'], 'Quantity should remain 1.' );

		WC_Helper_Order::delete_order( $order->get_id() );
		WC_Helper_Product::delete_product( $variable_product->get_id() );
		wp_delete_user( $user_id );
	}

	/**
	 * @testdox check_cart_items should reduce quantity to 1 when product is marked as sold individually after being added to cart
	 */
	public function test_check_cart_items_reduces_sold_individually_quantity() {
		WC()->cart->empty_cart();
		WC()->session->set( 'wc_notices', null );

		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( 10 );
		$product->save();

		WC()->cart->add_to_cart( $product->get_id(), 2 );

		$product->set_sold_individually( true );
		$product->save();

		WC()->session->set( 'wc_notices', null );

		$result = WC()->cart->check_cart_items();
		$this->assertFalse( $result, 'check_cart_items should return false when fixing sold individually quantity (indicating an issue was found)' );

		$cart_contents_after = WC()->cart->get_cart();
		$cart_item_after     = array_values( $cart_contents_after )[0];
		$this->assertEquals( 1, $cart_item_after['quantity'], 'Cart item quantity should be reduced to 1' );

		$error_notices = wp_list_pluck( wc_get_notices( 'error' ), 'notice' );
		$this->assertContains(
			sprintf( 'You can only have 1 %s in your cart.', $product->get_name() ),
			$error_notices
		);

		WC()->cart->empty_cart();
		WC()->session->set( 'wc_notices', null );
		$product->delete( true );
	}

	/**
	 * @testdox Sold individually product with quantity 1 should not trigger an error or get modified by check_cart_items
	 */
	public function test_check_cart_items_does_not_modify_sold_individually_quantity_one() {
		WC()->cart->empty_cart();
		WC()->session->set( 'wc_notices', null );

		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( 10 );
		$product->set_sold_individually( true );
		$product->save();

		WC()->cart->add_to_cart( $product->get_id(), 1 );

		$result = WC()->cart->check_cart_items();
		$this->assertTrue( $result, 'check_cart_items should return true when no issues found' );

		$cart_contents = WC()->cart->get_cart();
		$cart_item     = array_values( $cart_contents )[0];
		$this->assertEquals( 1, $cart_item['quantity'], 'Quantity should remain 1' );

		$error_notices = wp_list_pluck( wc_get_notices( 'error' ), 'notice' );
		$this->assertEmpty( $error_notices, 'No error notices should be added' );

		WC()->cart->empty_cart();
		WC()->session->set( 'wc_notices', null );
		$product->delete( true );
	}

	/**
	 * @testdox generate_cart_id should not depend on the order the variation attributes are listed in
	 */
	public function test_generate_cart_id_ignores_variation_attribute_order(): void {
		$this->assertSame(
			WC()->cart->generate_cart_id(
				1,
				2,
				array(
					'attribute_pa_size'   => 'small',
					'attribute_pa_colour' => 'red',
				)
			),
			WC()->cart->generate_cart_id(
				1,
				2,
				array(
					'attribute_pa_colour' => 'red',
					'attribute_pa_size'   => 'small',
				)
			)
		);
	}

	/**
	 * @testdox should throw a notice to the cart if an "any" attribute is empty.
	 */
	public function test_add_variation_to_the_cart_with_empty_attributes() {
		WC()->cart->empty_cart();
		WC()->session->set( 'wc_notices', null );

		$product    = WC_Helper_Product::create_variation_product();
		$variations = $product->get_available_variations();

		// Get a variation with small pa_size and any pa_colour and pa_number.
		$variation = $variations[0];

		// Add variation using parent id.
		WC()->cart->add_to_cart(
			$variation['variation_id'],
			1,
			0,
			array(
				'attribute_pa_colour' => '',
				'attribute_pa_number' => '',
			)
		);
		$notices = WC()->session->get( 'wc_notices', array() );

		// Check for cart contents.
		$this->assertCount( 0, WC()->cart->get_cart_contents() );
		$this->assertEquals( 0, WC()->cart->get_cart_contents_count() );

		// Check that the notices contain an error message about invalid colour and number.
		$this->assertArrayHasKey( 'error', $notices );
		$this->assertCount( 1, $notices['error'] );
		$this->assertEquals( 'colour and number are required fields', $notices['error'][0]['notice'] );

		// Reset cart.
		WC()->cart->empty_cart();
		WC()->customer->set_is_vat_exempt( false );
		$product->delete( true );
	}

	/**
	 * @testdox Should preserve zero variation attributes when adding a variation directly by ID.
	 */
	public function test_add_variation_to_the_cart_directly_by_id_preserves_zero_attributes(): void {
		$product = new WC_Product_Variable();
		$product->set_name( 'Variable product with zero attribute' );

		$attribute = new WC_Product_Attribute();
		$attribute->set_id( 0 );
		$attribute->set_name( 'length' );
		$attribute->set_options( array( '0', '1' ) );
		$attribute->set_visible( true );
		$attribute->set_variation( true );

		$product->set_attributes( array( $attribute ) );
		$product->save();

		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $product->get_id() );
		$variation->set_attributes( array( 'length' => '0' ) );
		$variation->set_regular_price( '10' );
		$variation->save();

		$cart_item_key = WC()->cart->add_to_cart( $variation->get_id(), 1 );

		$this->assertNotFalse( $cart_item_key, 'The variation should be added to the cart.' );

		$cart_item = WC()->cart->get_cart_item( (string) $cart_item_key );

		$this->assertSame( $product->get_id(), $cart_item['product_id'], 'The cart item should use the parent product ID.' );
		$this->assertSame( $variation->get_id(), $cart_item['variation_id'], 'The cart item should use the variation ID.' );
		$this->assertSame(
			array( 'attribute_length' => '0' ),
			$cart_item['variation'],
			'The zero variation attribute should be preserved in cart item data.'
		);

		$variation->delete( true );
		$product->delete( true );
	}

	/**
	 * @testdox Cart item product names include selected Any variation attributes.
	 *
	 * @dataProvider selected_any_variation_name_provider
	 *
	 * @param string                $product_name      Product name.
	 * @param array<string, string> $stored_attributes Stored variation attributes.
	 * @param string                $expected_name     Expected contextual cart item name.
	 */
	public function test_cart_item_product_name_includes_selected_any_variation_attributes( string $product_name, array $stored_attributes, string $expected_name ): void {
		list( $product, $variation ) = WC_Helper_Product::create_variation_product_with_global_attributes( $product_name, $stored_attributes );
		$option_filter_calls         = 0;
		$option_filter               = function ( $value ) use ( &$option_filter_calls ) {
			++$option_filter_calls;

			return 'Filtered ' . $value;
		};
		add_filter( 'woocommerce_variation_option_name', $option_filter );

		try {
			list( , $cart_item ) = $this->add_variation_to_cart( $product, $variation );
			$name                = WC()->cart->get_item_product_name( $cart_item );

			$this->assertSame( $expected_name, $name );
			$this->assertSame( '', trim( wc_get_formatted_cart_item_data( $cart_item, true, $name ) ) );
			$this->assertSame( 0, $option_filter_calls );
		} finally {
			$variation->delete( true );
			$product->delete( true );
		}
	}

	/**
	 * Provides stored variation attribute shapes for contextual name cases.
	 *
	 * @return array<string, array{string, array<string, string>, string}>
	 */
	public static function selected_any_variation_name_provider(): array {
		return array(
			'one fixed, one Any' => array(
				'Cart Any Product',
				array(
					'pa_size'   => 'huge',
					'pa_number' => '',
				),
				'Cart Any Product - huge, 1',
			),
			'all Any'            => array(
				'shirt',
				array(
					'pa_size'   => '',
					'pa_number' => '',
				),
				'shirt - huge, 1',
			),
		);
	}

	/**
	 * @testdox Cart item product names honor swapped product objects and non-variation items.
	 */
	public function test_cart_item_product_name_honors_swapped_products_and_non_variations(): void {
		$simple = WC_Helper_Product::create_simple_product();

		try {
			$cart_item = array(
				'data'      => $simple,
				'variation' => array(),
			);

			$this->assertSame( $simple->get_name(), WC()->cart->get_item_product_name( $cart_item ) );

			$swapped = new WC_Product_Simple();
			$swapped->set_name( 'Swapped Display Product' );

			$this->assertSame( 'Swapped Display Product', WC()->cart->get_item_product_name( $cart_item, $swapped ) );
			$this->assertSame( '', WC()->cart->get_item_product_name( array() ) );
		} finally {
			$simple->delete( true );
		}
	}

	/**
	 * @testdox Cart item names preserve filtered custom Any attribute labels without duplicate metadata.
	 */
	public function test_cart_item_name_preserves_filtered_custom_any_attribute_labels(): void {
		$variation = new WC_Product_Variation();
		$variation->set_name( 'Custom Any Product' );
		$variation->set_attributes( array( 'finish' => '' ) );

		// For custom attributes, core passes wc_attribute_taxonomy_name( 'attribute_finish' ) as the
		// attribute name, so the filter sees "pa_attribute_finish" rather than "finish".
		$filter_option_name = function ( $value, $term, $attribute_name ) {
			unset( $term );

			return 'pa_attribute_finish' === $attribute_name && 'gloss' === $value ? 'Polished' : $value;
		};
		add_filter( 'woocommerce_variation_option_name', $filter_option_name, 10, 3 );

		$cart_item = array(
			'data'      => $variation,
			'variation' => array( 'attribute_finish' => 'gloss' ),
		);

		$rendered_name = WC()->cart->get_item_product_name( $cart_item );

		$this->assertSame( 'Custom Any Product - Polished', $rendered_name );
		$this->assertSame( '', trim( wc_get_formatted_cart_item_data( $cart_item, true, $rendered_name ) ) );

		$cart_item['variation']['attribute_finish'] = 'Black & White';
		$this->assertSame( '', trim( wc_get_formatted_cart_item_data( $cart_item, true, 'Custom Any Product - Black &amp; White' ) ) );

		$variation->set_name( 'Custom Any Product - Black & White' );
		$this->assertSame( '', trim( wc_get_formatted_cart_item_data( $cart_item, true, false ) ) );
	}

	/**
	 * @testdox Two-argument cart item formatting preserves selected Any variation metadata.
	 */
	public function test_formatted_cart_item_data_preserves_selected_any_value_when_product_name_is_omitted(): void {
		$variation = new WC_Product_Variation();
		$variation->set_name( 'Legacy Any Product' );
		$variation->set_attributes( array( 'finish' => '' ) );
		$option_filter_calls    = 0;
		$option_filter          = function () use ( &$option_filter_calls ) {
			++$option_filter_calls;

			return 'Filtered ' . $option_filter_calls;
		};
		$attribute_filter_calls = 0;
		$attribute_filter       = function ( $is_in_name ) use ( &$attribute_filter_calls ) {
			++$attribute_filter_calls;

			return $is_in_name;
		};
		add_filter( 'woocommerce_variation_option_name', $option_filter );
		add_filter( 'woocommerce_is_attribute_in_product_name', $attribute_filter );

		$cart_item = array(
			'data'      => $variation,
			'variation' => array( 'attribute_finish' => 'Black%20White' ),
		);

		$this->assertSame( 'finish: Filtered 1', trim( wc_get_formatted_cart_item_data( $cart_item, true ) ) );
		$this->assertSame( 1, $option_filter_calls );
		$this->assertSame( 1, $attribute_filter_calls );
	}

	/**
	 * @testdox Cart item formatting omits custom Any metadata when filtered display values cannot be rendered.
	 * @dataProvider unrenderable_variation_option_label_provider
	 *
	 * @param mixed $filtered_value Filtered variation option label.
	 */
	public function test_formatted_cart_item_data_omits_unrenderable_custom_any_metadata( $filtered_value ): void {
		$variation = new WC_Product_Variation();
		$variation->set_name( 'Unrenderable Any Product' );
		$variation->set_attributes( array( 'finish' => '' ) );

		$option_filter = static function () use ( $filtered_value ) {
			return $filtered_value;
		};
		add_filter( 'woocommerce_variation_option_name', $option_filter );

		$cart_item = array(
			'data'      => $variation,
			'variation' => array( 'attribute_finish' => 'gloss' ),
		);

		$this->assertSame( '', trim( wc_get_formatted_cart_item_data( $cart_item, true ) ) );
	}

	/**
	 * Provides filtered variation option labels that cannot be rendered.
	 *
	 * @return array<string, array{mixed}>
	 */
	public static function unrenderable_variation_option_label_provider(): array {
		return array(
			'false'            => array( false ),
			'non-scalar array' => array( array( 'unexpected' ) ),
		);
	}

	/**
	 * @testdox Cart item formatting skips non-scalar variation values before term lookups and option filters.
	 * @dataProvider non_scalar_variation_value_provider
	 *
	 * @param mixed $raw_value Raw cart variation value.
	 */
	public function test_formatted_cart_item_data_skips_non_scalar_variation_values( $raw_value ): void {
		list( $product, $variation ) = WC_Helper_Product::create_variation_product_with_global_attributes(
			'Non-scalar Variation Product',
			array( 'pa_size' => '' )
		);

		$option_filter_calls = 0;
		$option_filter       = function ( $value ) use ( &$option_filter_calls ) {
			++$option_filter_calls;

			return $value;
		};
		add_filter( 'woocommerce_variation_option_name', $option_filter );

		$cart_item = array(
			'data'      => $variation,
			'variation' => array(
				'attribute_pa_size' => $raw_value,
				'attribute_finish'  => $raw_value,
			),
		);

		try {
			$this->assertSame( '', trim( wc_get_formatted_cart_item_data( $cart_item, true ) ) );
			$this->assertSame( 0, $option_filter_calls );
		} finally {
			$variation->delete( true );
			$product->delete( true );
		}
	}

	/**
	 * Provides non-scalar cart variation values.
	 *
	 * @return array<string, array{mixed}>
	 */
	public static function non_scalar_variation_value_provider(): array {
		return array(
			'array'  => array( array( 'gloss' ) ),
			'object' => array( new stdClass() ),
		);
	}

	/**
	 * @testdox Cart item formatting decodes taxonomy term entities when checking the rendered product name for duplicate metadata.
	 */
	public function test_formatted_cart_item_data_decodes_taxonomy_term_entities_for_name_comparison(): void {
		$taxonomy = 'pa_encoded_finish';
		$term     = false;

		register_taxonomy( $taxonomy, array( 'product' ) );

		try {
			$term = wp_insert_term( 'Black & White', $taxonomy, array( 'slug' => 'black-white' ) );
			$this->assertNotWPError( $term );

			$variation = new WC_Product_Variation();
			$variation->set_name( 'Encoded Any Product' );
			$variation->set_attributes( array( $taxonomy => '' ) );

			$cart_item = array(
				'data'      => $variation,
				'variation' => array( 'attribute_' . $taxonomy => 'black-white' ),
			);

			$this->assertSame( '', trim( wc_get_formatted_cart_item_data( $cart_item, true, 'Encoded Any Product - Black & White' ) ) );
		} finally {
			if ( is_array( $term ) ) {
				wp_delete_term( $term['term_id'], $taxonomy );
			}

			unregister_taxonomy( $taxonomy );
		}
	}

	/**
	 * @testdox Cart item metadata decodes URL-encoded custom attribute values for the name comparison and for display.
	 */
	public function test_formatted_cart_item_data_decodes_url_encoded_custom_values(): void {
		// A fixed attribute whose stored value carries a percent escape. wc_get_formatted_variation()
		// decodes it when generating the variation title, so the cart value must be decoded to match.
		$variation = new WC_Product_Variation();
		$variation->set_name( 'Encoded Fixed Product - Black White' );
		$variation->set_attributes( array( 'finish' => 'Black%20White' ) );

		$cart_item = array(
			'data'      => $variation,
			'variation' => array( 'attribute_finish' => 'Black%20White' ),
		);

		$this->assertSame(
			'',
			trim( wc_get_formatted_cart_item_data( $cart_item, true, $variation->get_name() ) ),
			'A decoded value already shown in the name must not be repeated as metadata.'
		);

		$this->assertSame(
			'finish: Black White',
			trim( wc_get_formatted_cart_item_data( $cart_item, true, 'Encoded Fixed Product' ) ),
			'A value missing from the name must display decoded, matching how the name renders it.'
		);

		// The same normalisation applies to a selected "Any" value reaching the cart.
		$any_variation = new WC_Product_Variation();
		$any_variation->set_name( 'Encoded Any Product' );
		$any_variation->set_attributes( array( 'finish' => '' ) );

		$any_cart_item = array(
			'data'      => $any_variation,
			'variation' => array( 'attribute_finish' => 'Black%20White' ),
		);

		$this->assertSame( 'Encoded Any Product - Black White', WC()->cart->get_item_product_name( $any_cart_item ) );
		$this->assertSame( '', trim( wc_get_formatted_cart_item_data( $any_cart_item, true, 'Encoded Any Product - Black White' ) ) );
	}

	/**
	 * @testdox Cart item metadata omits fixed taxonomy attributes already shown in the variation name.
	 */
	public function test_formatted_cart_item_data_omits_metadata_for_fixed_taxonomy_attributes(): void {
		list( $product, $variation ) = WC_Helper_Product::create_variation_product_with_global_attributes(
			'Cart Fixed Taxonomy Product',
			array(
				'pa_size'   => 'huge',
				'pa_number' => '1',
			)
		);

		try {
			list( , $cart_item ) = $this->add_variation_to_cart( $product, $variation );
			$this->assertSame( '', trim( wc_get_formatted_cart_item_data( $cart_item, true ) ) );
		} finally {
			$variation->delete( true );
			$product->delete( true );
		}
	}

	/**
	 * @testdox Cart item metadata keeps an attribute whose value only appears in the parent product name.
	 */
	public function test_formatted_cart_item_data_keeps_attribute_that_matches_the_parent_name(): void {
		// Three attributes keep the attribute list out of the variation title, so it is just "Vienna Huge"
		// and the "huge" size must not be treated as already shown.
		list( $product, $variation ) = WC_Helper_Product::create_variation_product_with_global_attributes(
			'Vienna Huge',
			array(
				'pa_size'   => 'huge',
				'pa_number' => '1',
				'pa_colour' => 'black',
			),
			array(
				'size'   => array( 'small', 'huge' ),
				'number' => array( '0', '1' ),
				'colour' => array( 'black', 'white' ),
			)
		);

		try {
			list( , $cart_item ) = $this->add_variation_to_cart(
				$product,
				$variation,
				array(
					'attribute_pa_size'   => 'huge',
					'attribute_pa_number' => '1',
					'attribute_pa_colour' => 'black',
				)
			);

			$this->assertSame( 'Vienna Huge', WC()->cart->get_item_product_name( $cart_item ) );
			$this->assertSame(
				"size: huge\nnumber: 1\ncolour: black",
				trim( wc_get_formatted_cart_item_data( $cart_item, true ) )
			);
		} finally {
			$variation->delete( true );
			$product->delete( true );
		}
	}

	/**
	 * @testdox The cart template passes the cart item and its key to the backorder notification filter, so callbacks can tell variations apart.
	 */
	public function test_cart_template_passes_cart_item_to_backorder_notification_filter(): void {
		list( $product, $variation ) = WC_Helper_Product::create_variation_product_with_global_attributes(
			'Backorder Variation Product',
			array(
				'pa_size'   => 'huge',
				'pa_number' => '',
			)
		);
		$variation->set_manage_stock( true );
		$variation->set_stock_quantity( 0 );
		$variation->set_backorders( 'notify' );
		$variation->save();

		$received = array();
		$capture  = function ( $notification, $product_id, $cart_item = null, $cart_item_key = null ) use ( &$received ) {
			$received = array( $product_id, $cart_item, $cart_item_key );
			return '<p class="backorder_notification">Variation ' . ( $cart_item['variation_id'] ?? 'unknown' ) . ' ships later</p>';
		};
		add_filter( 'woocommerce_cart_item_backorder_notification', $capture, 10, 4 );

		list( $cart_item_key ) = $this->add_variation_to_cart( $product, $variation );

		$html = wc_get_template_html( 'cart/cart.php' );

		$this->assertSame( $product->get_id(), $received[0], 'The product ID argument stays the parent ID for backward compatibility.' );
		$this->assertIsArray( $received[1], 'The cart item should be passed to the filter.' );
		$this->assertSame( $variation->get_id(), $received[1]['variation_id'] );
		$this->assertSame( $cart_item_key, $received[2] );
		$this->assertStringContainsString( 'Variation ' . $variation->get_id() . ' ships later', $html );
	}

	/**
	 * @testdox Cart item metadata dedup keys on the template-provided name regardless of name filters.
	 */
	public function test_formatted_cart_item_data_dedupes_against_the_provided_name_regardless_of_name_filters(): void {
		list( $product, $variation ) = WC_Helper_Product::create_variation_product_with_global_attributes(
			'Cart Replaced Name Product',
			array(
				'pa_size'   => 'huge',
				'pa_number' => '',
			)
		);

		$replace_name = function () {
			return 'Custom cart label';
		};
		add_filter( 'woocommerce_cart_item_name', $replace_name, 20 );

		try {
			list( $cart_item_key, $cart_item ) = $this->add_variation_to_cart( $product, $variation );

			$name = WC()->cart->get_item_product_name( $cart_item );
			/**
			 * This filter is documented in woocommerce/templates/cart/cart.php.
			 *
			 * @since 2.1.0
			 */
			$rendered_name = apply_filters( 'woocommerce_cart_item_name', $name, $cart_item, (string) $cart_item_key );

			$this->assertSame( 'Custom cart label', $rendered_name );
			$this->assertSame( 'Cart Replaced Name Product - huge, 1', $name );
			$this->assertSame( '', trim( wc_get_formatted_cart_item_data( $cart_item, true, $name ) ), 'Dedup must key on the template-provided name, not on name-filter output.' );
		} finally {
			$variation->delete( true );
			$product->delete( true );
		}
	}

	/**
	 * @testdox should throw a notice to the cart if using variation_id
	 * that doesn't belong to specified variable product.
	 */
	public function test_add_variation_to_the_cart_invalid_variation_id() {
		WC()->cart->empty_cart();
		WC()->session->set( 'wc_notices', null );

		$variable_product = WC_Helper_Product::create_variation_product();
		$single_product   = WC_Helper_Product::create_simple_product();

		// Add variation using parent id.
		WC()->cart->add_to_cart(
			$variable_product->get_id(),
			1,
			$single_product->get_id()
		);
		$notices = WC()->session->get( 'wc_notices', array() );

		// Check for cart contents.
		$this->assertCount( 0, WC()->cart->get_cart_contents() );
		$this->assertEquals( 0, WC()->cart->get_cart_contents_count() );

		// Check that the notices contain an error message about invalid colour and number.
		$this->assertArrayHasKey( 'error', $notices );
		$this->assertCount( 1, $notices['error'] );
		$expected = sprintf( sprintf( 'The selected product isn\'t a variation of %2$s, please choose product options by visiting <a href="%1$s" title="%2$s">%2$s</a>.', esc_url( $variable_product->get_permalink() ), esc_html( $variable_product->get_name() ) ) );
		$this->assertEquals( $expected, $notices['error'][0]['notice'] );

		// Reset cart.
		WC()->cart->empty_cart();
		WC()->customer->set_is_vat_exempt( false );
		$variable_product->delete( true );
	}

	/**
	 * @testdox Completing an order and ordering again preserves percent escapes and the selected variation.
	 * @testWith ["Black%20White"]
	 *           [""]
	 * @param string $variation_value Fixed value or an Any variation.
	 */
	public function test_order_again_preserves_custom_attribute_percent_escapes( string $variation_value ): void {
		$user_id = $this->factory->user->create();
		wp_set_current_user( $user_id );
		WC()->cart->empty_cart();

		$product   = new WC_Product_Variable();
		$attribute = new WC_Product_Attribute();
		$attribute->set_name( 'Finish' );
		$attribute->set_options( array( 'Black%20White', 'Gloss' ) );
		$attribute->set_variation( true );
		$product->set_attributes( array( $attribute ) );
		$product->save();

		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $product->get_id() );
		$variation->set_attributes( array( 'finish' => $variation_value ) );
		$variation->set_regular_price( '10' );
		$variation->save();

		$this->assertContains( 'Black%20White', wc_get_product( $product->get_id() )->get_variation_attributes()['Finish'], 'The ordered option must be available on the product.' );

		$order = wc_create_order( array( 'customer_id' => $user_id ) );
		$order->add_product( $variation, 1, array( 'variation' => array( 'finish' => 'Black%20White' ) ) );
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();

		$order_items = wc_get_order( $order->get_id() )->get_items();
		$order_item  = reset( $order_items );
		$this->assertSame( 'Black%20White', $order_item->get_meta( 'finish' ), 'Stored order metadata should contain the literal selected value.' );

		$sut    = new WC_Cart_Session( WC()->cart );
		$method = new ReflectionMethod( WC_Cart_Session::class, 'populate_cart_from_order' );
		$method->setAccessible( true );
		$cart = $method->invoke( $sut, $order->get_id(), array() );

		$this->assertCount( 1, $cart, 'The ordered variation should be restored.' );
		$item = reset( $cart );
		$this->assertSame( $variation->get_id(), $item['variation_id'], 'The variation ID must survive reordering.' );
		$this->assertSame( 'Black%20White', $item['variation']['attribute_finish'], 'Reordering must preserve the selected custom value.' );
	}

	/**
	 * @testdox Custom attribute values containing a percent escape can be added to the cart.
	 */
	public function test_add_to_cart_accepts_custom_attribute_values_containing_percent_escapes() {
		WC()->cart->empty_cart();
		WC()->session->set( 'wc_notices', null );

		$product   = new WC_Product_Variable();
		$attribute = new WC_Product_Attribute();
		$attribute->set_name( 'Finish' );
		$attribute->set_options( array( 'Black%20White', 'Gloss' ) );
		$attribute->set_visible( true );
		$attribute->set_variation( true );
		$product->set_name( 'Percent Escape Product' );
		$product->set_attributes( array( $attribute ) );
		$product->save();

		$fixed_variation = new WC_Product_Variation();
		$fixed_variation->set_parent_id( $product->get_id() );
		$fixed_variation->set_attributes( array( 'finish' => 'Black%20White' ) );
		$fixed_variation->set_regular_price( '10' );
		$fixed_variation->set_menu_order( 1 );
		$fixed_variation->save();

		$cart_item_key = WC()->cart->add_to_cart( $product->get_id(), 1, $fixed_variation->get_id(), array( 'attribute_finish' => 'Black%20White' ) );

		$this->assertNotFalse( $cart_item_key, 'A posted value matching the stored option must pass validation.' );
		$this->assertSame( 'Black%20White', WC()->cart->get_cart_item( $cart_item_key )['variation']['attribute_finish'], 'The percent escape must survive sanitization unaltered.' );

		WC()->cart->empty_cart();

		// Ordered before the fixed variation so that variation does not claim this selection.
		$any_variation = new WC_Product_Variation();
		$any_variation->set_parent_id( $product->get_id() );
		$any_variation->set_attributes( array( 'finish' => '' ) );
		$any_variation->set_regular_price( '10' );
		$any_variation->set_menu_order( 0 );
		$any_variation->save();

		$any_cart_item_key = WC()->cart->add_to_cart( $product->get_id(), 1, $any_variation->get_id(), array( 'attribute_finish' => 'Black%20White' ) );

		$this->assertNotFalse( $any_cart_item_key, 'A posted value for an Any attribute must validate against the configured options.' );
		$this->assertSame( 'Black%20White', WC()->cart->get_cart_item( $any_cart_item_key )['variation']['attribute_finish'], 'The percent escape must survive sanitization on the Any path too.' );
	}

	/**
	 * @testdox should throw a notice to the cart if using an invalid product_id.
	 */
	public function test_add_variation_to_the_cart_invalid_product() {
		WC()->cart->empty_cart();
		WC()->session->set( 'wc_notices', null );

		$single_product = WC_Helper_Product::create_simple_product();

		// Add variation using parent id.
		WC()->cart->add_to_cart(
			-1,
			1,
			$single_product->get_id()
		);
		$notices = WC()->session->get( 'wc_notices', array() );

		// Check for cart contents.
		$this->assertCount( 0, WC()->cart->get_cart_contents() );
		$this->assertEquals( 0, WC()->cart->get_cart_contents_count() );

		$this->assertArrayHasKey( 'error', $notices );
		$this->assertCount( 1, $notices['error'] );
		$expected = sprintf( 'The selected product is invalid.' );
		$this->assertEquals( $expected, $notices['error'][0]['notice'] );

		// Reset cart.
		WC()->cart->empty_cart();
		WC()->customer->set_is_vat_exempt( false );
	}

	/**
	 * @testdox variable product should not be added to the cart if variation_id=0.
	 */
	public function test_add_variation_to_the_cart_zero_variation_id() {
		WC()->cart->empty_cart();
		WC()->session->set( 'wc_notices', null );

		$variable_product = WC_Helper_Product::create_variation_product();

		// Add variable and variation_id=0.
		WC()->cart->add_to_cart(
			$variable_product->get_id(),
			1,
			0
		);
		$notices = WC()->session->get( 'wc_notices', array() );

		// Check for cart contents.
		$this->assertCount( 0, WC()->cart->get_cart_contents() );
		$this->assertEquals( 0, WC()->cart->get_cart_contents_count() );

		// Check that the notices contain an error message about the product option is not selected.
		$this->assertArrayHasKey( 'error', $notices );
		$this->assertCount( 1, $notices['error'] );
		$expected = sprintf( sprintf( 'Please choose product options by visiting <a href="%1$s" title="%2$s">%2$s</a>.', esc_url( $variable_product->get_permalink() ), esc_html( $variable_product->get_name() ) ) );
		$this->assertEquals( $expected, $notices['error'][0]['notice'] );

		// Reset cart.
		WC()->cart->empty_cart();
		WC()->customer->set_is_vat_exempt( false );
		$variable_product->delete( true );
	}

	/**
	 * Create a variable product with an "Any" variation for the unpublished product tests.
	 *
	 * @param string $status Status of the variable product.
	 * @return WC_Product_Variation The (published) variation.
	 */
	private function create_any_variation_of_product_with_status( string $status ): WC_Product_Variation {
		$product   = new WC_Product_Variable();
		$attribute = new WC_Product_Attribute();
		$attribute->set_name( 'Secret Finish' );
		$attribute->set_options( array( 'Matte', 'Gloss' ) );
		$attribute->set_variation( true );
		$product->set_name( 'Unreleased Product' );
		$product->set_status( $status );
		$product->set_date_created( 'future' === $status ? time() + DAY_IN_SECONDS : time() );
		$product->set_attributes( array( $attribute ) );
		$product->save();

		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $product->get_id() );
		$variation->set_attributes( array( 'secret-finish' => '' ) );
		$variation->set_regular_price( '10' );
		$variation->save();

		return $variation;
	}

	/**
	 * @testdox Add to cart errors do not name a variable product, or its attributes, when the shopper cannot view it.
	 * @testWith ["draft"]
	 *           ["pending"]
	 *           ["private"]
	 *           ["future"]
	 * @param string $status Status of the variable product.
	 */
	public function test_add_to_cart_errors_do_not_name_products_the_shopper_cannot_view( string $status ): void {
		wp_set_current_user( 0 );
		WC()->cart->empty_cart();

		$variation      = $this->create_any_variation_of_product_with_status( $status );
		$product_id     = $variation->get_parent_id();
		$single_product = WC_Helper_Product::create_simple_product();

		$requests = array(
			'no variation'      => array( $product_id, 1, 0, array(), 'Sorry, this product cannot be purchased.' ),
			'missing attribute' => array( $product_id, 1, $variation->get_id(), array(), 'Sorry, this product cannot be purchased.' ),
			'invalid attribute' => array( $product_id, 1, $variation->get_id(), array( 'attribute_secret-finish' => 'Nope' ), 'Sorry, this product cannot be purchased.' ),
			'variation by ID'   => array( $variation->get_id(), 1, 0, array(), 'Sorry, this product cannot be purchased.' ),
			'foreign variation' => array( $product_id, 1, $single_product->get_id(), array(), 'The selected product is invalid.' ),
		);

		foreach ( $requests as $label => $request ) {
			WC()->session->set( 'wc_notices', null );
			$expected = array_pop( $request );

			$this->assertFalse( WC()->cart->add_to_cart( ...$request ), $label );
			$this->assertSame( array( $expected ), wp_list_pluck( wc_get_notices( 'error' ), 'notice' ), $label );
		}

		$this->assertCount( 0, WC()->cart->get_cart_contents() );
	}

	/**
	 * @testdox Add to cart errors still name an unpublished variable product for a user who can edit it.
	 */
	public function test_add_to_cart_errors_name_unpublished_products_the_user_can_edit(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
		WC()->cart->empty_cart();
		WC()->session->set( 'wc_notices', null );

		$variation = $this->create_any_variation_of_product_with_status( 'draft' );

		$this->assertFalse( WC()->cart->add_to_cart( $variation->get_parent_id() ) );
		$this->assertStringContainsString( 'Unreleased Product', wc_get_notices( 'error' )[0]['notice'] );
	}

	/**
	 * Test cloning cart holds no references in session
	 */
	public function test_cloning_cart_session() {
		$product = WC_Helper_Product::create_simple_product();

		// Initialize $cart1 and $cart2 as empty carts.
		$cart1 = WC()->cart;
		$cart1->empty_cart();
		$cart2 = clone $cart1;

		// Create a cart in session.
		$cart1->add_to_cart( $product->get_id(), 1 );
		$cart1->set_session();

		// Empty the cart without clearing the session.
		$cart1->set_cart_contents( array() );

		// Both carts are empty at that point.
		$this->assertTrue( $cart2->is_empty() );
		$this->assertTrue( $cart1->is_empty() );

		$cart2->get_cart_from_session();

		// We retrieved $cart2 from the previously set session so it should not be empty.
		$this->assertFalse( $cart2->is_empty() );

		// We didn't touch $cart1 so it should still be empty.
		$this->assertTrue( $cart1->is_empty() );
	}

	/**
	 * Test show shipping.
	 */
	public function test_show_shipping() {
		// Start from a customer without an address; WC()->customer outlives a test.
		WC()->customer->set_shipping_location( '', '', '', '' );

		// Test with an empty cart.
		$this->assertFalse( WC()->cart->show_shipping() );

		// Add a product to the cart.
		$product = WC_Helper_Product::create_simple_product();
		WC()->cart->add_to_cart( $product->get_id(), 1 );

		// Test with "woocommerce_ship_to_countries" disabled.
		$default_ship_to_countries = get_option( 'woocommerce_ship_to_countries', '' );
		update_option( 'woocommerce_ship_to_countries', 'disabled' );
		$this->assertFalse( WC()->cart->show_shipping() );

		// Test with default "woocommerce_ship_to_countries" and "woocommerce_shipping_cost_requires_address".
		update_option( 'woocommerce_ship_to_countries', $default_ship_to_countries );
		$this->assertTrue( WC()->cart->show_shipping() );

		// Test with "woocommerce_shipping_cost_requires_address" enabled.
		$default_shipping_cost_requires_address = get_option( 'woocommerce_shipping_cost_requires_address', 'no' );
		update_option( 'woocommerce_shipping_cost_requires_address', 'yes' );
		$this->assertFalse( WC()->cart->show_shipping() );

		// Set address for shipping calculation required for "woocommerce_shipping_cost_requires_address".
		WC()->cart->get_customer()->set_shipping_country( 'US' );
		WC()->cart->get_customer()->set_shipping_state( 'NY' );
		WC()->cart->get_customer()->set_shipping_city( 'New York' );
		WC()->cart->get_customer()->set_shipping_postcode( '12345' );
		$this->assertTrue( WC()->cart->show_shipping() );

		// Remove postcode while it is still required, validate shipping is hidden again.
		WC()->cart->get_customer()->set_shipping_postcode( '' );
		$this->assertFalse( WC()->cart->show_shipping() );

		/**
		 * Make shipping fields postcode optional.
		 * @param array $fields Shipping fields.
		 *
		 * @return array
		 */
		function make_shipping_fields_postcode_optional( $fields ) {
			$fields['shipping_postcode']['required'] = 0;
			return $fields;
		}
		add_filter(
			'woocommerce_shipping_fields',
			'make_shipping_fields_postcode_optional'
		);
		$this->assertTrue( WC()->cart->show_shipping() );
		// Check shipping still shows when postcode is optional and set.
		WC()->cart->get_customer()->set_shipping_postcode( '12345' );
		$this->assertTrue( WC()->cart->show_shipping() );

		remove_all_filters( 'woocommerce_shipping_fields' );
		$this->assertTrue( WC()->cart->show_shipping() );
		WC()->cart->get_customer()->set_shipping_postcode( '' );
		$this->assertFalse( WC()->cart->show_shipping() );

		/**
		 * Make locale postcode optional.
		 * @param array $locales Locales.
		 *
		 * @return array
		 */
		function make_locale_postcode_optional( $locales ) {
			foreach ( $locales as $country => $locale ) {
				$locales[ $country ]['postcode']['required'] = false;
				$locales[ $country ]['postcode']['hidden']   = true;
			}
			return $locales;
		}
		add_filter( 'woocommerce_get_country_locale', 'make_locale_postcode_optional' );

		// Reset locales so they are regenerated with the new postcode optional.
		WC()->countries->locale = null;
		$this->assertTrue( WC()->cart->show_shipping() );
		// Check shipping still shows when postcode is optional and set.
		WC()->cart->get_customer()->set_shipping_postcode( '12345' );
		$this->assertTrue( WC()->cart->show_shipping() );

		// Check that both fields and locale filter work when both are in use together.
		add_filter(
			'woocommerce_shipping_fields',
			'make_shipping_fields_postcode_optional'
		);
		WC()->cart->get_customer()->set_shipping_postcode( '' );
		$this->assertTrue( WC()->cart->show_shipping() );

		// Check shipping still shows when postcode is optional and set.
		WC()->cart->get_customer()->set_shipping_postcode( '12345' );
		$this->assertTrue( WC()->cart->show_shipping() );

		// Reset.
		remove_all_filters( 'woocommerce_shipping_fields' );
		remove_all_filters( 'woocommerce_get_country_locale' );

		/**
		 * Remove unwanted fields from checkout page.
		 *
		 * @param array $fields of checkout fields.
		 *
		 * @return mixed
		 */
		function remove_unwanted_fields_from_checkout_page( $fields ) {
			unset( $fields['shipping']['shipping_company'] );
			unset( $fields['shipping']['shipping_city'] );
			unset( $fields['shipping']['shipping_postcode'] );
			unset( $fields['shipping']['shipping_address_2'] );
			return $fields;
		}
		add_filter( 'woocommerce_checkout_fields', 'remove_unwanted_fields_from_checkout_page' );

		WC()->cart->get_customer()->set_shipping_postcode( '' );
		WC()->cart->get_customer()->set_shipping_city( '' );
		$this->assertTrue( WC()->cart->show_shipping() );
		WC()->cart->get_customer()->set_shipping_postcode( '12345' );
		WC()->cart->get_customer()->set_shipping_city( 'San Francisco' );
		$this->assertTrue( WC()->cart->show_shipping() );

		remove_filter( 'woocommerce_checkout_fields', 'remove_unwanted_fields_from_checkout_page' );

		update_option( 'woocommerce_shipping_cost_requires_address', $default_shipping_cost_requires_address );
		$product->delete( true );
		WC()->cart->get_customer()->set_shipping_country( 'GB' );
		WC()->cart->get_customer()->set_shipping_state( '' );
		WC()->cart->get_customer()->set_shipping_city( '' );
		WC()->cart->get_customer()->set_shipping_postcode( '' );
	}

	/**
	 * @testdox show_shipping() checks the billing fields when shipping is forced to the billing address, so a removed billing postcode no longer hides shipping.
	 *
	 * @testWith [ "billing_only", true ]
	 *           [ "billing", false ]
	 *           [ "shipping", false ]
	 *
	 * @param string $ship_to_destination Value of the woocommerce_ship_to_destination option.
	 * @param bool   $expected            Expected show_shipping() result with an empty postcode.
	 */
	public function test_show_shipping_reads_billing_fields_when_shipping_is_forced_to_billing( string $ship_to_destination, bool $expected ): void {
		$remove_billing_address = static function ( $fields ) {
			unset( $fields['billing']['billing_city'], $fields['billing']['billing_address_1'], $fields['billing']['billing_postcode'] );
			return $fields;
		};
		add_filter( 'woocommerce_checkout_fields', $remove_billing_address );
		update_option( 'woocommerce_shipping_cost_requires_address', 'yes' );
		update_option( 'woocommerce_ship_to_destination', $ship_to_destination );

		$product = WC_Helper_Product::create_simple_product();
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->customer->set_shipping_location( 'US', 'NY', '', '' );

		$this->assertSame( $expected, WC()->cart->show_shipping(), 'Shipping should only stay hidden while the shopper has a postcode field to fill in.' );

		WC()->customer->set_shipping_location( 'US', '', '', '' );
		$this->assertFalse( WC()->cart->show_shipping(), 'A removed postcode must not stop the state from being required.' );
	}

	/**
	 * Test that show_shipping returns true when Local Pickup is enabled,
	 * even when "Hide shipping costs until an address is entered" is enabled
	 * and no customer address is set.
	 *
	 * This tests the fix for https://github.com/woocommerce/woocommerce/issues/62785
	 * where Local Pickup would not display in the Block Checkout when a third-party
	 * plugin called calculate_totals() early with the shortcode cart context.
	 */
	public function test_show_shipping_returns_true_with_local_pickup_enabled_and_no_address() {
		// Save original settings.
		$default_shipping_cost_requires_address = get_option( 'woocommerce_shipping_cost_requires_address', 'no' );
		$default_pickup_location_settings       = get_option( 'woocommerce_pickup_location_settings', array() );

		// Enable "Hide shipping costs until an address is entered".
		update_option( 'woocommerce_shipping_cost_requires_address', 'yes' );

		// Enable Local Pickup.
		update_option(
			'woocommerce_pickup_location_settings',
			array(
				'enabled' => 'yes',
				'title'   => 'Pickup',
			)
		);

		// Add a product to the cart.
		$product = WC_Helper_Product::create_simple_product();
		WC()->cart->add_to_cart( $product->get_id(), 1 );

		// Clear customer address to simulate a new guest user.
		WC()->cart->get_customer()->set_shipping_country( '' );
		WC()->cart->get_customer()->set_shipping_state( '' );
		WC()->cart->get_customer()->set_shipping_postcode( '' );

		// Test with shortcode context (the bug scenario).
		WC()->cart->cart_context = 'shortcode';
		$this->assertTrue(
			WC()->cart->show_shipping(),
			'show_shipping() should return true when Local Pickup is enabled, even with shortcode context and no address'
		);

		// Test with store-api context (should also work).
		WC()->cart->cart_context = 'store-api';
		$this->assertTrue(
			WC()->cart->show_shipping(),
			'show_shipping() should return true when Local Pickup is enabled with store-api context and no address'
		);

		// Clean up.
		update_option( 'woocommerce_shipping_cost_requires_address', $default_shipping_cost_requires_address );
		update_option( 'woocommerce_pickup_location_settings', $default_pickup_location_settings );
		$product->delete( true );
		WC()->cart->cart_context = 'shortcode'; // Reset to default.
	}

	/**
	 * @testdox show_shipping() does not recurse when an address field filter recalculates the cart totals.
	 *
	 * @dataProvider provide_address_field_filters
	 *
	 * @param string $hook Address field filter that recalculates the totals.
	 */
	public function test_show_shipping_does_not_recurse_when_an_address_field_filter_recalculates_totals( string $hook ): void {
		$this->add_product_for_an_address_without_postcode();
		$calls = 0;
		add_filter(
			$hook,
			function ( $fields ) use ( &$calls ) {
				++$calls;
				// Stop a runaway recursion well above the bounded count, so a regression fails the assertion below instead of exhausting the process.
				if ( $calls <= 30 ) {
					WC()->cart->calculate_totals();
				}
				return $fields;
			}
		);

		$result = WC()->cart->show_shipping();

		$this->assertLessThanOrEqual( 10, $calls, "The {$hook} filter should not run again for every nested shipping check." );
		$this->assertFalse( $result, 'A missing postcode should still hide shipping costs.' );
	}

	/**
	 * Address field filters that run while show_shipping() reads the shipping address fields.
	 *
	 * @return array<string, array<string>>
	 */
	public function provide_address_field_filters(): array {
		return array(
			'default address fields' => array( 'woocommerce_default_address_fields' ),
			'shipping fields'        => array( 'woocommerce_shipping_fields' ),
			'billing fields'         => array( 'woocommerce_billing_fields' ),
		);
	}

	/**
	 * @testdox show_shipping() reads filtered fields for one nested call, then uses the country locale to stop further nesting.
	 */
	public function test_show_shipping_limits_nested_field_reads_before_checking_the_country_locale(): void {
		$this->add_product_for_an_address_without_postcode();
		$answers = array();
		$level   = 1;
		$calls   = 0;
		add_filter(
			'woocommerce_shipping_fields',
			function ( $fields ) use ( &$answers, &$level, &$calls ) {
				$fields['shipping_postcode']['required'] = false;
				// Stop a runaway recursion so a regression fails an assertion instead of exhausting the process.
				if ( ++$calls <= 30 ) {
					$nested_level = ++$level;
					$answer       = WC()->cart->show_shipping();
					--$level;
					$answers[ $nested_level ][] = $answer;
				}
				return $fields;
			}
		);

		$answers[1] = WC()->cart->show_shipping();

		$this->assertTrue( $answers[1], 'The outer call should apply the shipping fields filter that makes the postcode optional.' );
		$this->assertSame( array( true ), array_unique( $answers[2] ), 'A call nested once should read the same fields and answer like the outer call.' );
		$this->assertSame( array( false ), array_unique( $answers[3] ), 'A call nested twice should require the postcode, as the US locale does.' );
		$this->assertArrayNotHasKey( 4, $answers, 'The nesting should stop at the call that checks the country locale.' );
	}

	/**
	 * @testdox show_shipping() keeps the totals it found when a guarded field filter recalculates them for an address without a city.
	 */
	public function test_show_shipping_keeps_the_totals_when_a_guarded_field_filter_recalculates_them(): void {
		$this->add_product_for_an_address_without_postcode();
		WC()->cart->get_customer()->set_shipping_postcode( '10001' );
		WC()->cart->get_customer()->set_shipping_city( '' );
		add_filter(
			'woocommerce_default_address_fields',
			function ( $fields ) {
				static $calculating = false;
				// Recalculate once per nesting chain, as extensions that read the cart total from a field filter do.
				if ( ! $calculating ) {
					$calculating = true;
					WC()->cart->calculate_totals();
					$calculating = false;
				}
				return $fields;
			}
		);
		WC()->cart->calculate_totals();
		$shipping_total = (float) WC()->cart->get_shipping_total();

		$result = WC()->cart->show_shipping();

		$this->assertGreaterThan( 0.0, $shipping_total, 'The classic check does not require a city, so the flat rate should be charged.' );
		$this->assertTrue( $result, 'The classic check does not require a city.' );
		$this->assertSame( $shipping_total, (float) WC()->cart->get_shipping_total(), 'The recalculation inside show_shipping() should keep the shipping total.' );
		$this->assertSame( (float) WC()->cart->get_subtotal() + $shipping_total, (float) WC()->cart->get_total( 'edit' ), 'The total should still include shipping.' );
	}

	/**
	 * @testdox show_shipping() leaves totals that match its answer when a field filter recalculates them and makes the postcode optional.
	 */
	public function test_show_shipping_leaves_totals_that_match_its_answer_when_a_field_filter_recalculates_them(): void {
		$this->add_product_for_an_address_without_postcode();
		$calls = 0;
		add_filter(
			'woocommerce_shipping_fields',
			function ( $fields ) use ( &$calls ) {
				++$calls;
				$fields['shipping_postcode']['required'] = false;
				// Stop a runaway recursion so a regression fails an assertion below instead of exhausting the process.
				if ( $calls <= 30 ) {
					WC()->cart->calculate_totals();
				}
				return $fields;
			}
		);
		WC()->cart->calculate_totals();

		$result = WC()->cart->show_shipping();

		$this->assertTrue( $result, 'The shipping fields filter makes the postcode optional.' );
		$this->assertTrue( WC()->cart->has_calculated_shipping(), 'The recalculation inside show_shipping() should keep shipping calculated.' );
		$this->assertGreaterThan( 0.0, (float) WC()->cart->get_shipping_total(), 'The recalculation inside show_shipping() should keep the flat rate.' );
		$this->assertSame( (float) WC()->cart->get_subtotal() + (float) WC()->cart->get_shipping_total(), (float) WC()->cart->get_total( 'edit' ), 'The total should include shipping.' );
	}

	/**
	 * @testdox show_shipping() reads the address fields again after a call that ran a nested check.
	 */
	public function test_show_shipping_reads_the_address_fields_again_after_a_nested_check(): void {
		$this->add_product_for_an_address_without_postcode();
		$ran_nested_check = false;
		add_filter(
			'woocommerce_shipping_fields',
			function ( $fields ) use ( &$ran_nested_check ) {
				if ( ! $ran_nested_check ) {
					$ran_nested_check = true;
					WC()->cart->show_shipping();
				}
				return $fields;
			}
		);
		WC()->cart->show_shipping();
		add_filter(
			'woocommerce_shipping_fields',
			function ( $fields ) {
				$fields['shipping_postcode']['required'] = false;
				return $fields;
			}
		);

		$result = WC()->cart->show_shipping();

		$this->assertTrue( $result, 'A later call should apply a shipping fields filter that makes the postcode optional.' );
	}

	/**
	 * @testdox calculate_totals() leaves out shipping that a nested totals calculation added while the Store API checked shipping.
	 */
	public function test_calculate_totals_leaves_out_shipping_added_by_a_nested_calculation(): void {
		$this->add_product_for_an_address_without_postcode();
		WC()->cart->cart_context = 'store-api';
		$calls                   = 0;
		add_filter(
			'woocommerce_default_address_fields',
			function ( $fields ) use ( &$calls ) {
				++$calls;
				// Stop a runaway recursion so a regression fails an assertion below instead of exhausting the process.
				if ( $calls <= 10 ) {
					WC()->cart->calculate_totals();
				}
				return $fields;
			}
		);
		// Build the country locale during the calculation, as the first shipping check of a request does.
		WC()->countries->locale = array();

		WC()->cart->calculate_totals();

		$this->assertFalse( WC()->cart->has_calculated_shipping(), 'A missing postcode should keep shipping uncalculated.' );
		$this->assertSame( 0.0, (float) WC()->cart->get_shipping_total(), 'A missing postcode should leave the shipping total at zero.' );
		$this->assertSame( (float) WC()->cart->get_subtotal(), (float) WC()->cart->get_total( 'edit' ), 'The total should not include shipping.' );
	}

	/**
	 * @testdox calculate_shipping() clears shipping totals before reading address fields and after a field filter changes them.
	 */
	public function test_calculate_shipping_clears_totals_around_the_address_field_filters(): void {
		$this->add_product_for_an_address_without_postcode();
		WC()->cart->set_shipping_total( 9 );
		WC()->cart->set_shipping_tax( 2 );
		WC()->cart->set_shipping_taxes( array( 1 => 2 ) );
		$before_filter = null;
		add_filter(
			'woocommerce_shipping_fields',
			function ( $fields ) use ( &$before_filter ) {
				if ( null === $before_filter ) {
					$before_filter = array( (float) WC()->cart->get_shipping_total(), (float) WC()->cart->get_shipping_tax(), WC()->cart->get_shipping_taxes() );
				}
				// Represent shipping state left by an extension's totals calculation inside the field filter.
				WC()->cart->set_shipping_total( 5 );
				WC()->cart->set_shipping_tax( 1 );
				WC()->cart->set_shipping_taxes( array( 1 => 1 ) );
				return $fields;
			}
		);

		$result = WC()->cart->calculate_shipping();

		$this->assertSame( array( 0.0, 0.0, array() ), $before_filter, 'Address field filters should start with cleared shipping totals and taxes.' );
		$this->assertSame( array(), $result, 'A missing postcode should leave no calculated shipping methods.' );
		$this->assertSame( 0.0, (float) WC()->cart->get_shipping_total(), 'Rejected shipping should clear the total left by the filter.' );
		$this->assertSame( 0.0, (float) WC()->cart->get_shipping_tax(), 'Rejected shipping should clear the tax left by the filter.' );
		$this->assertSame( array(), WC()->cart->get_shipping_taxes(), 'Rejected shipping should clear the tax breakdown left by the filter.' );
		$this->assertFalse( WC()->cart->has_calculated_shipping(), 'A missing postcode should keep shipping uncalculated.' );
	}

	/**
	 * @testdox calculate_totals() leaves out shipping that a nested check allowed while the address fields still require a postcode.
	 */
	public function test_calculate_totals_leaves_out_shipping_that_a_nested_check_allowed(): void {
		$this->add_product_for_an_address_without_postcode();
		// The AE locale makes the postcode optional, so the innermost nested check, which reads the locale, allows shipping.
		WC()->cart->get_customer()->set_shipping_country( 'AE' );
		WC()->cart->get_customer()->set_shipping_state( '' );
		WC()->cart->get_customer()->set_shipping_city( 'Dubai' );
		$calls = 0;
		add_filter(
			'woocommerce_shipping_fields',
			function ( $fields ) use ( &$calls ) {
				++$calls;
				$fields['shipping_postcode']['required'] = true;
				// The AE locale also hides the postcode, and show_shipping() skips a hidden field, so show it.
				$fields['shipping_postcode']['hidden'] = false;
				// Stop a runaway recursion so a regression fails an assertion below instead of exhausting the process.
				if ( $calls <= 30 ) {
					WC()->cart->calculate_totals();
				}
				return $fields;
			}
		);

		WC()->cart->calculate_totals();

		$this->assertFalse( WC()->cart->has_calculated_shipping(), 'A postcode that the shipping fields require should keep shipping uncalculated.' );
		$this->assertSame( 0.0, (float) WC()->cart->get_shipping_total(), 'A postcode that the shipping fields require should leave the shipping total at zero.' );
	}

	/**
	 * @testdox calculate_totals() charges shipping when the shipping fields make the postcode optional, even though a nested check requires it.
	 */
	public function test_calculate_totals_charges_shipping_when_the_fields_make_the_postcode_optional(): void {
		$this->add_product_for_an_address_without_postcode();
		$calls = 0;
		add_filter(
			'woocommerce_shipping_fields',
			function ( $fields ) use ( &$calls ) {
				++$calls;
				$fields['shipping_postcode']['required'] = false;
				// Stop a runaway recursion so a regression fails an assertion below instead of exhausting the process.
				if ( $calls <= 30 ) {
					WC()->cart->calculate_totals();
				}
				return $fields;
			}
		);

		WC()->cart->calculate_totals();

		$this->assertTrue( WC()->cart->has_calculated_shipping(), 'An optional postcode should let shipping be calculated.' );
		$this->assertGreaterThan( 0.0, (float) WC()->cart->get_shipping_total(), 'An optional postcode should charge the flat rate.' );
	}

	/**
	 * Add a product to the cart and give the customer a US shipping address without a postcode, with shipping costs hidden until an address is entered.
	 */
	private function add_product_for_an_address_without_postcode(): void {
		$this->add_product_for_a_us_address_missing( 'postcode' );
		$this->clear_checkout_fields();
	}

	/**
	 * Clear the checkout fields that WC_Checkout keeps after first building them, so the next read builds them through the filters again.
	 */
	private function clear_checkout_fields(): void {
		$fields = new ReflectionProperty( WC_Checkout::class, 'fields' );
		$fields->setAccessible( true );
		$fields->setValue( WC()->checkout(), null );
	}

	/**
	 * @testdox show_shipping() in the classic cart does not wait for an address field that the country locale hides.
	 *
	 * @testWith [ "postcode" ]
	 *           [ "state" ]
	 *
	 * @param string $field Address field the locale hides while it stays required.
	 */
	public function test_show_shipping_skips_an_address_field_the_locale_hides( string $field ): void {
		$this->hide_us_address_field_in_locale( $field, true );
		$this->add_product_for_a_us_address_missing( $field );

		WC()->cart->calculate_totals();

		$this->assertTrue( WC()->cart->show_shipping(), "A hidden {$field} should not hold back shipping." );
		$this->assertTrue( WC()->cart->has_calculated_shipping(), "A hidden {$field} should let shipping be calculated." );
		$this->assertGreaterThan( 0.0, (float) WC()->cart->get_shipping_total(), "A hidden {$field} should still charge the flat rate." );
	}

	/**
	 * @testdox show_shipping() in the classic cart still requires an address field whose hidden flag is not exactly true.
	 *
	 * @testWith [ "postcode", "yes" ]
	 *           [ "postcode", 1 ]
	 *           [ "state", "yes" ]
	 *           [ "state", 1 ]
	 *
	 * @param string $field  Address field the locale flags as hidden.
	 * @param mixed  $hidden Hidden flag the locale sets on the field.
	 */
	public function test_show_shipping_requires_a_field_whose_hidden_flag_is_not_exactly_true( string $field, $hidden ): void {
		$this->hide_us_address_field_in_locale( $field, $hidden );
		$this->add_product_for_a_us_address_missing( $field );

		$this->assertFalse( WC()->cart->show_shipping(), "The classic checkout only treats hidden => true as hidden, so the {$field} stays required." );
	}

	/**
	 * The classic cart asks for the fields the shopper's own country requires, and GB asks for no
	 * state. Away from it the question is `has_full_shipping_address()`, which also wants a town,
	 * so the same half-typed address reads differently on the two sides.
	 *
	 * @testdox show_shipping() away from the classic cart wants the whole address, not the fields the country requires.
	 */
	public function test_show_shipping_away_from_the_classic_cart_wants_the_whole_address(): void {
		update_option( 'woocommerce_shipping_cost_requires_address', 'yes' );
		$product = WC_Helper_Product::create_simple_product();
		WC()->cart->add_to_cart( $product->get_id(), 1 );

		$customer = WC()->cart->get_customer();
		$customer->set_shipping_country( 'GB' );
		$customer->set_shipping_state( '' );
		$customer->set_shipping_city( '' );
		$customer->set_shipping_postcode( 'PR1 4SS' );

		$this->assertFalse(
			$customer->has_full_shipping_address(),
			'The fixture turns on GB requiring a town, so this should be an incomplete address.'
		);

		WC()->cart->cart_context = 'shortcode';

		$this->assertTrue(
			WC()->cart->show_shipping(),
			'Field by field this is enough for GB, which requires no state and does not ask about the town.'
		);

		WC()->cart->cart_context = 'store-api';

		$this->assertFalse(
			WC()->cart->show_shipping(),
			'Asked as a whole, the same address is still missing a town.'
		);
	}

	/**
	 * Hide a US address field in the country locale while leaving it required.
	 *
	 * @param string $field  Address field key, without the type prefix.
	 * @param mixed  $hidden Value for the hidden flag.
	 */
	private function hide_us_address_field_in_locale( string $field, $hidden ): void {
		add_filter(
			'woocommerce_get_country_locale',
			function ( $locale ) use ( $field, $hidden ) {
				$locale['US'][ $field ]['hidden'] = $hidden;
				return $locale;
			}
		);
		WC()->countries->locale = array();
	}

	/**
	 * Add a product to the cart and give the customer a US shipping address without the given field, with shipping costs hidden until an address is entered.
	 *
	 * @param string $missing_field Address field to leave empty: 'postcode' or 'state'.
	 */
	private function add_product_for_a_us_address_missing( string $missing_field ): void {
		update_option( 'woocommerce_shipping_cost_requires_address', 'yes' );
		$product = WC_Helper_Product::create_simple_product();
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		$customer = WC()->cart->get_customer();
		$customer->set_shipping_country( 'US' );
		$customer->set_shipping_city( 'New York' );
		$customer->set_shipping_state( 'state' === $missing_field ? '' : 'NY' );
		$customer->set_shipping_postcode( 'postcode' === $missing_field ? '' : '10001' );
	}

	/**
	 * Test show_shipping for countries with various state/postcode requirement.
	 */
	public function test_show_shipping_for_countries_different_shipping_requirements() {
		$default_shipping_cost_requires_address = get_option( 'woocommerce_shipping_cost_requires_address', 'no' );
		update_option( 'woocommerce_shipping_cost_requires_address', 'yes' );

		WC()->cart->empty_cart();
		$this->assertFalse( WC()->cart->show_shipping() );

		$product = WC_Helper_Product::create_simple_product();
		WC()->cart->add_to_cart( $product->get_id(), 1 );

		// Country that does not require state.
		WC()->cart->get_customer()->set_shipping_country( 'LB' );
		WC()->cart->get_customer()->set_shipping_state( '' );
		WC()->cart->get_customer()->set_shipping_city( 'Test' );
		WC()->cart->get_customer()->set_shipping_postcode( '12345' );
		$this->assertTrue( WC()->cart->show_shipping() );

		// Country that does not require postcode.
		WC()->cart->get_customer()->set_shipping_country( 'NG' );
		WC()->cart->get_customer()->set_shipping_state( 'AB' );
		WC()->cart->get_customer()->set_shipping_city( 'Test' );
		WC()->cart->get_customer()->set_shipping_postcode( '' );
		$this->assertTrue( WC()->cart->show_shipping() );

		// Reset.
		update_option( 'woocommerce_shipping_cost_requires_address', $default_shipping_cost_requires_address );
		$product->delete( true );
		WC()->cart->get_customer()->set_shipping_country( 'GB' );
		WC()->cart->get_customer()->set_shipping_state( '' );
		WC()->cart->get_customer()->set_shipping_city( 'Test' );
		WC()->cart->get_customer()->set_shipping_postcode( '' );
	}

	/**
	 * Test adding a variable product without selecting variations.
	 *
	 * @see WC_Form_Handler::add_to_cart_action()
	 */
	public function test_form_handler_add_to_cart_action_with_parent_variable_product() {
		$this->tearDown();

		$product                 = WC_Helper_Product::create_variation_product();
		$product_id              = $product->get_id();
		$url                     = get_permalink( $product_id );
		$_REQUEST['add-to-cart'] = $product_id;

		WC_Form_Handler::add_to_cart_action();

		$notices = WC()->session->get( 'wc_notices', array() );

		$this->assertArrayHasKey( 'error', $notices );
		$this->assertCount( 1, $notices['error'] );
		$this->assertMatchesRegularExpression( '/Please choose product options by visiting/', $notices['error'][0]['notice'] );
	}

	/**
	 * @testdox The add to cart form handler does not name a variable product the shopper cannot view.
	 *
	 * @see WC_Form_Handler::add_to_cart_action()
	 */
	public function test_form_handler_add_to_cart_action_with_unpublished_parent_variable_product(): void {
		wp_set_current_user( 0 );
		WC()->session->set( 'wc_notices', null );

		$_REQUEST['add-to-cart'] = $this->create_any_variation_of_product_with_status( 'draft' )->get_parent_id();

		WC_Form_Handler::add_to_cart_action();

		unset( $_REQUEST['add-to-cart'] );

		$this->assertSame( array( 'Sorry, this product cannot be purchased.' ), wp_list_pluck( wc_get_notices( 'error' ), 'notice' ) );
	}

	/**
	 * Test case sensitivity fix for coupon discount amounts.
	 *
	 * This test verifies that the fix for issue #58864 works correctly.
	 * It creates a coupon with uppercase code in the database, applies it with lowercase code,
	 * and ensures that get_coupon_discount_amount and get_coupon_discount_tax_amount
	 * return the correct values regardless of case.
	 *
	 * @see https://github.com/woocommerce/woocommerce/issues/58864
	 */
	public function test_coupon_discount_amount_case_sensitivity() {
		update_option( 'woocommerce_calc_taxes', 'yes' );

		$tax_rate = array(
			'tax_rate_country'  => '',
			'tax_rate_state'    => '',
			'tax_rate'          => '20.0000',
			'tax_rate_name'     => 'TAX20',
			'tax_rate_priority' => '1',
			'tax_rate_compound' => '0',
			'tax_rate_shipping' => '0',
			'tax_rate_order'    => '1',
		);

		WC_Tax::_insert_tax_rate( $tax_rate );

		// Rates are only ever found for a customer with a country.
		WC()->customer->set_shipping_country( 'GB' );
		WC()->customer->set_billing_country( 'GB' );

		// Create a product to add to cart.
		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( 100 );
		$product->save();

		// Create a coupon with uppercase code.
		$coupon = WC_Helper_Coupon::create_coupon( 'TESTCOUPON123' );
		$coupon->set_discount_type( 'fixed_cart' );
		$coupon->set_amount( 10 );
		$coupon->save();

		// Add product to cart.
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->calculate_totals();

		// Apply the coupon using lowercase code.
		$applied = WC()->cart->apply_coupon( 'testcoupon123' );
		$this->assertTrue( $applied, 'Coupon should be applied successfully with lowercase code' );

		// Verify the coupon is in applied coupons (should be stored in original case).
		$applied_coupons = WC()->cart->get_applied_coupons();
		$this->assertContains( 'testcoupon123', $applied_coupons, 'Coupon should be stored in provided case' );

		// Test get_coupon_discount_amount with lowercase code.
		$discount_amount = WC()->cart->get_coupon_discount_amount( 'testcoupon123' );
		$this->assertEquals( 10.00, $discount_amount, 'get_coupon_discount_amount should return correct value with lowercase code' );

		// Test get_coupon_discount_amount with uppercase code.
		$discount_amount_upper = WC()->cart->get_coupon_discount_amount( 'TESTCOUPON123' );
		$this->assertEquals( 10.00, $discount_amount_upper, 'get_coupon_discount_amount should return correct value with uppercase code' );

		// Test get_coupon_discount_tax_amount with lowercase code.
		$tax_amount = WC()->cart->get_coupon_discount_tax_amount( 'testcoupon123' );
		$this->assertEquals( 2.00, $tax_amount, 'get_coupon_discount_tax_amount should return correct value with lowercase code' );

		// Test get_coupon_discount_tax_amount with uppercase code.
		$tax_amount_upper = WC()->cart->get_coupon_discount_tax_amount( 'TESTCOUPON123' );
		$this->assertEquals( 2.00, $tax_amount_upper, 'get_coupon_discount_tax_amount should return correct value with uppercase code' );
	}

		/**
		 * Test coupon codes with special characters (ampersands, quotes, etc.).
		 *
		 * This test verifies that coupon codes containing special characters work correctly
		 * when users input them in various formats (raw, HTML-encoded, etc.).
		 * It tests the html_entity_decode() functionality in wc_format_coupon_code().
		 */
	public function test_coupon_codes_with_special_characters() {
		// Create a product to add to cart.
		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( 100 );
		$product->save();

		// Test cases with various special character scenarios.
		$test_cases = array(
			// Ampersand test cases.
			array(
				'coupon_code' => 'TEST&COUPON-SPECIAL',
				'user_inputs' => array( 'TEST&COUPON-SPECIAL', 'TEST&amp;COUPON-SPECIAL', 'test&coupon-special' ),
				'discount'    => 15,
				'description' => 'Coupon with ampersand',
			),
			// Quote test cases.
			array(
				'coupon_code' => 'TEST&COUPON\'S',
				'user_inputs' => array( 'TEST&COUPON\'S', 'TEST&amp;COUPON\'S', 'test&coupon\'s' ),
				'discount'    => 20,
				'description' => 'Coupon with ampersand and apostrophe',
			),
			// Quote characters test.
			array(
				'coupon_code' => 'TEST"2024"',
				'user_inputs' => array( 'TEST"2024"', 'TEST&quot;2024&quot;', 'test"2024"' ),
				'discount'    => 25,
				'description' => 'Coupon with quote characters',
			),
		);

		foreach ( $test_cases as $test_case ) {
			$coupon_code = $test_case['coupon_code'];
			$user_inputs = $test_case['user_inputs'];
			$discount    = $test_case['discount'];
			$description = $test_case['description'];

			// Create coupon with special characters.
			$coupon = WC_Helper_Coupon::create_coupon( $coupon_code );
			$coupon->set_discount_type( 'fixed_cart' );
			$coupon->set_amount( $discount );
			$coupon->save();

			foreach ( $user_inputs as $user_input ) {
				// Add product to cart and clear any previously applied coupons.
				WC()->cart->add_to_cart( $product->get_id(), 1 );
				WC()->cart->remove_coupons();
				WC()->cart->calculate_totals();

				// Apply coupon with user input variation.
				$applied = WC()->cart->apply_coupon( $user_input );
				$this->assertTrue(
					$applied,
					sprintf(
						'%s: Coupon should be applied successfully with user input "%s"',
						$description,
						$user_input
					)
				);

				// Verify discount amount is correct.
				$applied_coupons = WC()->cart->get_applied_coupons();
				$this->assertNotEmpty( $applied_coupons, sprintf( '%s: Should have applied coupons', $description ) );

				// Get the applied coupon code and verify discount amount.
				$applied_coupon_code = reset( $applied_coupons );
				$discount_amount     = WC()->cart->get_coupon_discount_amount( $applied_coupon_code );
				$this->assertEquals(
					(float) $discount,
					$discount_amount,
					sprintf(
						'%s: Discount amount should be %s for user input "%s"',
						$description,
						$discount,
						$user_input
					)
				);

				WC()->cart->empty_cart();
			}

			$coupon->delete( true );
		}

		// Test edge case: Double-encoded input (simulating form submission issues).
		$coupon = WC_Helper_Coupon::create_coupon( 'COMPANY&CO' );
		$coupon->set_discount_type( 'fixed_cart' );
		$coupon->set_amount( 30 );
		$coupon->save();

		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->calculate_totals();

		// Test with double-encoded input (what might come from a problematic form).
		$double_encoded_input = 'COMPANY&amp;amp;CO';
		$applied              = WC()->cart->apply_coupon( $double_encoded_input );
		$this->assertTrue(
			$applied,
			'Double-encoded coupon input should still be applied successfully'
		);

		$applied_coupons = WC()->cart->get_applied_coupons();
		$applied_coupon  = reset( $applied_coupons );
		$discount_amount = WC()->cart->get_coupon_discount_amount( $applied_coupon );
		$this->assertEquals( 30.0, $discount_amount, 'Double-encoded input should produce correct discount' );

		// Clean up.
		WC()->cart->empty_cart();
		WC()->cart->remove_coupons();
		$product->delete( true );
		$coupon->delete( true );
	}


	/**
	 * @testdox should not clear store_api_draft_order from session when cart is not empty
	 */
	public function test_setting_session_should_not_clear_store_api_draft_order_when_cart_is_not_empty() {
		$cart    = WC()->cart;
		$product = WC_Helper_Product::create_simple_product();

		$cart->add_to_cart( $product->get_id() );
		$order = WC_Helper_Order::create_order();
		$order->set_status( 'checkout-draft' );
		$order_id = $order->save();
		WC()->session->set( 'store_api_draft_order', $order_id );

		$this->assertEquals( $order_id, WC()->session->get( 'store_api_draft_order' ) );

		$cart->set_session();

		$order = wc_get_order( $order_id );
		$this->assertEquals( $order_id, $order->get_id() );
		$this->assertEquals( $order_id, WC()->session->get( 'store_api_draft_order' ) );
	}


	/**
	 * @testdox should NOT delete non-draft orders when clearing store_api_draft_order from session
	 */
	public function test_emptying_cart_should_not_delete_non_draft_orders() {
		$cart = WC()->cart;

		// Create a processing order (simulating a completed checkout).
		$order = WC_Helper_Order::create_order();
		$order->set_status( 'processing' );
		$order_id = $order->save();

		// Simulate stale session data where order ID still exists in session.
		WC()->session->set( 'store_api_draft_order', $order_id );

		$cart->empty_cart();

		// Session should be cleared.
		$this->assertNull( WC()->session->get( 'store_api_draft_order' ) );

		// BUT the order should NOT be deleted.
		$order = wc_get_order( $order_id );
		$this->assertNotFalse( $order, 'Non-draft order should not be deleted' );
		$this->assertEquals( 'processing', $order->get_status(), 'Order status should remain unchanged' );

		// Clean up.
		$order->delete( true );
	}

	/**
	 * Set up a stock-managed product with exactly one unit, held by a separate unpaid order.
	 *
	 * Mirrors the state an abandoned checkout leaves behind: the last unit is reserved by an
	 * order that belongs to the shopper's own session.
	 *
	 * @return array{0: WC_Product, 1: WC_Order} The product and the order holding its stock.
	 */
	private function create_last_unit_product_held_by_order(): array {
		$product       = $this->create_stock_managed_product( 1 );
		$holding_order = $this->create_order_holding_stock( $product, 1 );

		// Sanity check: the separate order really holds the only unit.
		$this->assertEquals( 1, wc_get_held_stock_quantity( wc_get_product( $product->get_id() ), 0 ) );

		return array( $product, $holding_order );
	}

	/**
	 * Create a simple product that manages stock, with no backorders.
	 *
	 * @param int $stock_quantity How many units the product has in stock.
	 * @return WC_Product The product.
	 */
	private function create_stock_managed_product( int $stock_quantity ): WC_Product {
		update_option( 'woocommerce_manage_stock', 'yes' );
		update_option( 'woocommerce_hold_stock_minutes', 60 );
		// ReserveStock is only enabled once the reserved-stock table has shipped (schema >= 430).
		update_option( 'woocommerce_schema_version', 430 );

		$product = WC_Helper_Product::create_simple_product();
		$product->set_manage_stock( true );
		$product->set_stock_quantity( $stock_quantity );
		$product->set_backorders( 'no' );
		$product->set_stock_status( 'instock' );
		$product->save();

		return $product;
	}

	/**
	 * Create an unpaid order that holds a quantity of a product, as an in-progress checkout does.
	 *
	 * @param WC_Product $product  The product to hold stock for.
	 * @param int        $quantity How many units the order holds.
	 * @return WC_Order The order holding the stock.
	 */
	private function create_order_holding_stock( WC_Product $product, int $quantity ): WC_Order {
		$holding_order = WC_Helper_Order::create_order();
		$holding_order->remove_order_items();
		$holding_order->add_product( wc_get_product( $product->get_id() ), $quantity );
		$holding_order->set_status( OrderStatus::PENDING );
		$holding_order->save();

		( new ReserveStock() )->reserve_stock_for_order( $holding_order, 60 );

		return $holding_order;
	}

	/**
	 * @testdox check_cart_item_stock does not block the shopper when their own hold is tracked by store_api_draft_order and order_awaiting_payment is boolean false (Cause A: payment_complete() writes false, not unset).
	 */
	public function test_check_cart_item_stock_not_blocked_by_own_hold_when_awaiting_payment_is_false() {
		list( $product, $holding_order ) = $this->create_last_unit_product_held_by_order();

		WC()->cart->empty_cart();
		WC()->cart->add_to_cart( $product->get_id(), 1 );

		// The draft pointer correctly identifies the shopper's own holding order...
		WC()->session->set( 'store_api_draft_order', $holding_order->get_id() );
		// ...but a completed payment earlier in the session left this as boolean false rather than unsetting it.
		WC()->session->set( 'order_awaiting_payment', false );

		$this->assertTrue(
			WC()->cart->check_cart_item_stock(),
			'A boolean-false order_awaiting_payment must fall through to the store_api_draft_order pointer, not skip it.'
		);
	}

	/**
	 * @testdox check_cart_item_stock does not block the shopper when only store_api_draft_order identifies their own hold (baseline fallback, no order_awaiting_payment set).
	 */
	public function test_check_cart_item_stock_not_blocked_by_own_hold_via_draft_fallback() {
		list( $product, $holding_order ) = $this->create_last_unit_product_held_by_order();

		WC()->cart->empty_cart();
		WC()->cart->add_to_cart( $product->get_id(), 1 );

		WC()->session->set( 'store_api_draft_order', $holding_order->get_id() );
		WC()->session->set( 'order_awaiting_payment', null );

		$this->assertTrue( WC()->cart->check_cart_item_stock() );
	}

	/**
	 * @testdox check_cart_item_stock uses order_awaiting_payment to exclude the shopper's own hold when it holds a real order id.
	 */
	public function test_check_cart_item_stock_uses_order_awaiting_payment_when_set() {
		list( $product, $holding_order ) = $this->create_last_unit_product_held_by_order();

		WC()->cart->empty_cart();
		WC()->cart->add_to_cart( $product->get_id(), 1 );

		WC()->session->set( 'store_api_draft_order', 0 );
		WC()->session->set( 'order_awaiting_payment', $holding_order->get_id() );

		$this->assertTrue( WC()->cart->check_cart_item_stock() );
	}

	/**
	 * @testdox check_cart_item_stock still blocks when a live hold is NOT identified as the shopper's own (oversell safety: the fix must not relax holds it cannot attribute to this session).
	 */
	public function test_check_cart_item_stock_blocks_when_hold_is_not_the_shoppers_own() {
		list( $product ) = $this->create_last_unit_product_held_by_order();

		WC()->cart->empty_cart();
		WC()->cart->add_to_cart( $product->get_id(), 1 );

		// Session points at neither the holding order nor any awaiting order.
		WC()->session->set( 'store_api_draft_order', 0 );
		WC()->session->set( 'order_awaiting_payment', false );

		$result = WC()->cart->check_cart_item_stock();
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertContains( 'out-of-stock', $result->get_error_codes() );
	}

	/**
	 * @testdox check_cart_item_stock prefers order_awaiting_payment over store_api_draft_order when both point at a live hold (the classic checkout order wins).
	 */
	public function test_check_cart_item_stock_prefers_order_awaiting_payment_over_draft_order() {
		// Three units in stock: the classic checkout order holds two of them, the draft order holds one.
		$product       = $this->create_stock_managed_product( 3 );
		$classic_order = $this->create_order_holding_stock( $product, 2 );
		$draft_order   = $this->create_order_holding_stock( $product, 1 );

		// Sanity check: between them, the two orders hold all three units.
		$this->assertEquals( 3, wc_get_held_stock_quantity( wc_get_product( $product->get_id() ), 0 ) );

		WC()->cart->empty_cart();
		WC()->cart->add_to_cart( $product->get_id(), 2 );

		WC()->session->set( 'order_awaiting_payment', $classic_order->get_id() );
		WC()->session->set( 'store_api_draft_order', $draft_order->get_id() );

		/*
		 * Excluding the classic order leaves one unit held, so the two units in the cart fit into
		 * the three in stock. Excluding the draft order instead would leave two units held and
		 * block the cart, so this assertion only holds while order_awaiting_payment takes priority.
		 */
		$this->assertTrue(
			WC()->cart->check_cart_item_stock(),
			'order_awaiting_payment must take priority over store_api_draft_order when both hold stock.'
		);
	}

	/**
	 * @testdox Should clear the cart after payment when the order cart hash matches.
	 */
	public function test_clear_cart_after_payment_clears_cart_when_order_cart_hash_matches(): void {
		global $wp;

		$previous_query_vars = $wp->query_vars;
		$previous_order_key  = isset( $_GET['key'] ) ? wc_clean( wp_unslash( $_GET['key'] ) ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Preserving request state for test cleanup.
		$order               = null;

		try {
			$product = WC_Helper_Product::create_simple_product();
			WC()->cart->add_to_cart( $product->get_id(), 1 );

			$order = WC_Helper_Order::create_order( 1, $product, array( 'status' => OrderStatus::COMPLETED ) );
			$order->set_cart_hash( WC()->cart->get_cart_hash() );
			$order->save();

			$wp->query_vars['order-received'] = $order->get_id();
			$_GET['key']                      = $order->get_order_key();

			wc_clear_cart_after_payment();

			$this->assertTrue( WC()->cart->is_empty(), 'Cart should be emptied when the paid order matches the current cart hash.' );
		} finally {
			$wp->query_vars = $previous_query_vars;

			if ( null === $previous_order_key ) {
				unset( $_GET['key'] );
			} else {
				$_GET['key'] = $previous_order_key;
			}

			if ( $order instanceof WC_Order ) {
				WC_Helper_Order::delete_order( $order->get_id() );
			}
		}
	}

	/**
	 * @testdox Should not clear the cart after payment when the order cart hash differs.
	 */
	public function test_clear_cart_after_payment_keeps_cart_when_order_cart_hash_differs(): void {
		global $wp;

		$previous_query_vars = $wp->query_vars;
		$previous_order_key  = isset( $_GET['key'] ) ? wc_clean( wp_unslash( $_GET['key'] ) ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Preserving request state for test cleanup.
		$order               = null;

		try {
			$product = WC_Helper_Product::create_simple_product();
			WC()->cart->add_to_cart( $product->get_id(), 1 );

			$order = WC_Helper_Order::create_order( 1, $product, array( 'status' => OrderStatus::COMPLETED ) );
			$order->set_cart_hash( 'different-cart-hash' );
			$order->save();

			$wp->query_vars['order-received'] = $order->get_id();
			$_GET['key']                      = $order->get_order_key();

			wc_clear_cart_after_payment();

			$this->assertFalse( WC()->cart->is_empty(), 'Cart should not be emptied when the paid order does not match the current cart hash.' );
		} finally {
			$wp->query_vars = $previous_query_vars;

			if ( null === $previous_order_key ) {
				unset( $_GET['key'] );
			} else {
				$_GET['key'] = $previous_order_key;
			}

			if ( $order instanceof WC_Order ) {
				WC_Helper_Order::delete_order( $order->get_id() );
			}
		}
	}

	/**
	 * @testdox Should clear the cart after payment_complete() cleared order_awaiting_payment, when the order sent to the gateway moved past payment.
	 */
	public function test_clear_cart_after_payment_reads_the_order_sent_to_gateway(): void {
		$product = WC_Helper_Product::create_simple_product();
		WC()->cart->add_to_cart( $product->get_id(), 1 );

		$order = WC_Helper_Order::create_order( 1, $product, array( 'status' => OrderStatus::PENDING ) );
		$order->set_cart_hash( WC()->cart->get_cart_hash() );
		$order->save();

		PaymentRecovery::remember_order_sent_to_gateway( $order->get_id() );
		WC()->session->set( 'order_awaiting_payment', $order->get_id() );
		$order->payment_complete( 'txn_died_in_transition' );

		wc_clear_cart_after_payment();

		$this->assertTrue( WC()->cart->is_empty(), 'The next page load should empty the cart of an order a card gateway already charged, so a retry cannot place it again.' );
	}

	/**
	 * @testdox Should clear the cart of the order this session sent to the gateway, even when its totals changed after checkout.
	 */
	public function test_clear_cart_after_payment_ignores_totals_for_the_order_sent_to_gateway(): void {
		$product = WC_Helper_Product::create_simple_product();
		$coupon  = WC_Helper_Coupon::create_coupon( 'sent-to-gateway' );
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->apply_coupon( $coupon->get_code() );
		WC()->cart->calculate_totals();

		$order = WC_Helper_Order::create_order( 1, $product, array( 'status' => OrderStatus::PENDING ) );
		$order->set_cart_hash( WC()->cart->get_cart_hash() );
		$order->save();

		PaymentRecovery::remember_order_sent_to_gateway( $order->get_id() );
		$order->payment_complete( 'txn_paid_offsite' );

		// The shopper comes back from the gateway without the coupon, say because it hit its usage limit, so the totals no longer match the order.
		WC()->cart->remove_coupon( $coupon->get_code() );
		WC()->cart->calculate_totals();
		$this->assertFalse( $order->has_cart_hash( WC()->cart->get_cart_hash() ), 'The test needs a cart whose hash no longer matches the order.' );

		wc_clear_cart_after_payment();

		$this->assertTrue( WC()->cart->is_empty(), 'The order came from this cart, so a coupon dropped since checkout should not keep it.' );
	}

	/**
	 * @testdox Should keep items added after checkout, even for the order this session sent to the gateway.
	 */
	public function test_clear_cart_after_payment_keeps_items_added_after_the_order_sent_to_gateway(): void {
		$product = WC_Helper_Product::create_simple_product();
		WC()->cart->add_to_cart( $product->get_id(), 1 );

		$order = WC_Helper_Order::create_order( 1, $product, array( 'status' => OrderStatus::PENDING ) );
		$order->set_cart_hash( WC()->cart->get_cart_hash() );
		$order->save();

		PaymentRecovery::remember_order_sent_to_gateway( $order->get_id() );
		$order->payment_complete( 'txn_paid_offsite' );

		WC()->cart->add_to_cart( WC_Helper_Product::create_simple_product()->get_id(), 1 );

		wc_clear_cart_after_payment();

		$this->assertSame( 2, WC()->cart->get_cart_contents_count(), 'Items added in another tab after checkout are a new purchase.' );
	}

	/**
	 * @testdox Should allow woocommerce_should_clear_cart_after_payment to override the final clear cart value.
	 */
	public function test_clear_cart_after_payment_filter_can_override_final_value(): void {
		global $wp;

		$previous_query_vars = $wp->query_vars;
		$previous_order_key  = isset( $_GET['key'] ) ? wc_clean( wp_unslash( $_GET['key'] ) ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Preserving request state for test cleanup.
		$order               = null;
		$filter              = function ( $should_clear_cart_after_payment ) {
			$this->assertFalse( $should_clear_cart_after_payment, 'The filter should receive the final value after the cart hash check.' );
			return true;
		};

		try {
			$product = WC_Helper_Product::create_simple_product();
			WC()->cart->add_to_cart( $product->get_id(), 1 );

			$order = WC_Helper_Order::create_order( 1, $product, array( 'status' => OrderStatus::COMPLETED ) );
			$order->set_cart_hash( 'different-cart-hash' );
			$order->save();

			$wp->query_vars['order-received'] = $order->get_id();
			$_GET['key']                      = $order->get_order_key();

			add_filter( 'woocommerce_should_clear_cart_after_payment', $filter );

			wc_clear_cart_after_payment();

			$this->assertTrue( WC()->cart->is_empty(), 'Cart should be emptied when the filter overrides the final value.' );
		} finally {
			remove_filter( 'woocommerce_should_clear_cart_after_payment', $filter );
			$wp->query_vars = $previous_query_vars;

			if ( null === $previous_order_key ) {
				unset( $_GET['key'] );
			} else {
				$_GET['key'] = $previous_order_key;
			}

			if ( $order instanceof WC_Order ) {
				WC_Helper_Order::delete_order( $order->get_id() );
			}
		}
	}

	/**
	 * @testdox should clear shipping data from session when the cart is empty
	 */
	public function test_setting_session_should_clear_shipping_data_when_cart_is_empty() {
		$this->simulate_two_packages();

		WC()->session->set_customer_session_cookie( true );
		WC()->session->set( 'shipping_method_counts', array( 123 ) );
		WC()->session->set( 'previous_shipping_methods', array( 123 ) );
		WC()->session->set( 'shipping_for_package_0', array( 123 ) );
		WC()->session->set( 'shipping_for_package_1', array( 123 ) );
		WC()->session->set( 'chosen_shipping_methods', array( 123 ) );
		WC()->session->save_data();

		$shipping_method_counts    = WC()->session->get( 'shipping_method_counts' );
		$previous_shipping_methods = WC()->session->get( 'previous_shipping_methods' );
		$shipping_for_package_0    = WC()->session->get( 'shipping_for_package_0' );
		$shipping_for_package_1    = WC()->session->get( 'shipping_for_package_1' );
		$chosen_shipping_methods   = WC()->session->get( 'chosen_shipping_methods' );
		$this->assertNotEmpty( $shipping_method_counts );
		$this->assertNotEmpty( $previous_shipping_methods );
		$this->assertNotEmpty( $shipping_for_package_0 );
		$this->assertNotEmpty( $shipping_for_package_1 );
		$this->assertNotEmpty( $chosen_shipping_methods );

		$cart = WC()->cart;
		$cart->set_session();

		$this->assertNull( WC()->session->get( 'shipping_method_counts' ) );
		$this->assertNull( WC()->session->get( 'previous_shipping_methods' ) );
		$this->assertNull( WC()->session->get( 'shipping_for_package_0' ) );
		$this->assertNull( WC()->session->get( 'shipping_for_package_1' ) );
		$this->assertNull( WC()->session->get( 'chosen_shipping_methods' ) );
	}

	/**
	 * @testdox should clear shipping data from session when cart products are not shippable
	 */
	public function test_setting_session_should_clear_shipping_data_when_cart_products_are_not_shippable() {
		$this->simulate_two_packages();

		WC()->session->set_customer_session_cookie( true );
		WC()->session->set( 'shipping_method_counts', array( 123 ) );
		WC()->session->set( 'previous_shipping_methods', array( 123 ) );
		WC()->session->set( 'shipping_for_package_0', array( 123 ) );
		WC()->session->set( 'shipping_for_package_1', array( 123 ) );
		WC()->session->set( 'chosen_shipping_methods', array( 123 ) );
		WC()->session->save_data();

		$shipping_method_counts    = WC()->session->get( 'shipping_method_counts' );
		$previous_shipping_methods = WC()->session->get( 'previous_shipping_methods' );
		$shipping_for_package_0    = WC()->session->get( 'shipping_for_package_0' );
		$shipping_for_package_1    = WC()->session->get( 'shipping_for_package_1' );
		$chosen_shipping_methods   = WC()->session->get( 'chosen_shipping_methods' );
		$this->assertNotEmpty( $shipping_method_counts );
		$this->assertNotEmpty( $previous_shipping_methods );
		$this->assertNotEmpty( $shipping_for_package_0 );
		$this->assertNotEmpty( $shipping_for_package_1 );
		$this->assertNotEmpty( $chosen_shipping_methods );

		$virtual_product = WC_Helper_Product::create_simple_product( true, array( 'virtual' => true ) );

		$cart = WC()->cart;
		$cart->add_to_cart( $virtual_product->get_id() );

		$cart->set_session();

		$this->assertNull( WC()->session->get( 'shipping_method_counts' ) );
		$this->assertNull( WC()->session->get( 'previous_shipping_methods' ) );
		$this->assertNull( WC()->session->get( 'shipping_for_package_0' ) );
		$this->assertNull( WC()->session->get( 'shipping_for_package_1' ) );
		$this->assertNull( WC()->session->get( 'chosen_shipping_methods' ) );
	}

	/**
	 * @testdox should clear shipping data from session when the cart is not empty
	 */
	public function test_setting_session_should_not_clear_shipping_data_when_cart_is_not_empty() {
		$this->simulate_two_packages();

		WC()->session->set( 'shipping_method_counts', array( 123 ) );
		WC()->session->set( 'previous_shipping_methods', array( 123 ) );
		WC()->session->set( 'shipping_for_package_0', array( 123 ) );
		WC()->session->set( 'shipping_for_package_1', array( 123 ) );
		WC()->session->set( 'chosen_shipping_methods', array( 123 ) );

		$product = WC_Helper_Product::create_simple_product();

		$cart = WC()->cart;
		$cart->add_to_cart( $product->get_id() );

		$shipping_method_counts    = WC()->session->get( 'shipping_method_counts' );
		$previous_shipping_methods = WC()->session->get( 'previous_shipping_methods' );
		$shipping_for_package_0    = WC()->session->get( 'shipping_for_package_0' );
		$shipping_for_package_1    = WC()->session->get( 'shipping_for_package_1' );
		$chosen_shipping_methods   = WC()->session->get( 'chosen_shipping_methods' );
		$this->assertNotEmpty( $previous_shipping_methods );
		$this->assertNotEmpty( $shipping_method_counts );
		$this->assertNotEmpty( $shipping_for_package_0 );
		$this->assertNotEmpty( $shipping_for_package_1 );
		$this->assertNotEmpty( $chosen_shipping_methods );

		$cart->set_session();

		$this->assertNotEmpty( WC()->session->get( 'shipping_method_counts' ) );
		$this->assertNotEmpty( WC()->session->get( 'previous_shipping_methods' ) );
		$this->assertNotEmpty( WC()->session->get( 'shipping_for_package_0' ) );
		$this->assertNotEmpty( WC()->session->get( 'shipping_for_package_1' ) );
		$this->assertNotEmpty( WC()->session->get( 'chosen_shipping_methods' ) );
	}

	/**
	 * @testdox should clear shipping data from session when the cart is emptied
	 */
	public function test_emptying_the_cart_should_clear_shipping_data() {
		$this->simulate_two_packages();

		WC()->session->set_customer_session_cookie( true );
		WC()->session->set( 'shipping_method_counts', array( 123 ) );
		WC()->session->set( 'previous_shipping_methods', array( 123 ) );
		WC()->session->set( 'shipping_for_package_0', array( 123 ) );
		WC()->session->set( 'shipping_for_package_1', array( 123 ) );
		WC()->session->set( 'chosen_shipping_methods', array( 123 ) );
		WC()->session->save_data();

		$shipping_method_counts    = WC()->session->get( 'shipping_method_counts' );
		$previous_shipping_methods = WC()->session->get( 'previous_shipping_methods' );
		$shipping_for_package_0    = WC()->session->get( 'shipping_for_package_0' );
		$shipping_for_package_1    = WC()->session->get( 'shipping_for_package_1' );
		$chosen_shipping_methods   = WC()->session->get( 'chosen_shipping_methods' );
		$this->assertNotEmpty( $chosen_shipping_methods );
		$this->assertNotEmpty( $shipping_method_counts );
		$this->assertNotEmpty( $previous_shipping_methods );
		$this->assertNotEmpty( $shipping_for_package_0 );
		$this->assertNotEmpty( $shipping_for_package_1 );

		$cart = WC()->cart;
		$cart->empty_cart();

		$this->assertNull( WC()->session->get( 'shipping_method_counts' ) );
		$this->assertNull( WC()->session->get( 'previous_shipping_methods' ) );
		$this->assertNull( WC()->session->get( 'shipping_for_package_0' ) );
		$this->assertNull( WC()->session->get( 'shipping_for_package_1' ) );
		$this->assertNull( WC()->session->get( 'chosen_shipping_methods' ) );
	}

	/**
	 * Simulate two shipping packages.
	 */
	private function simulate_two_packages() {
		add_filter(
			'woocommerce_cart_shipping_packages',
			function ( $packages ) {
				$packages[] = $packages[0];
				return $packages;
			}
		);
	}

	/**
	 * @testdox Test that modified products are removed from persistent cart to prevent repeated removal messages
	 */
	public function test_modified_product_removed_from_persistent_cart() {
		// Create a logged-in user to enable persistent cart functionality.
		$user_id = $this->factory->user->create();
		wp_set_current_user( $user_id );

		// Initialize session for the user.
		WC()->session = new WC_Session_Handler();
		WC()->session->init();
		WC()->session->set_customer_session_cookie( true );

		// Clear any existing cart and notices.
		WC()->cart->empty_cart();
		WC()->session->set( 'wc_notices', null );

		// Create a simple product.
		$product    = WC_Helper_Product::create_simple_product();
		$product_id = $product->get_id();

		// Add the product to the cart.
		$cart_item_key = WC()->cart->add_to_cart( $product_id, 1 );
		$this->assertNotFalse( $cart_item_key, 'Product should be added to cart successfully' );

		// Get the cart session handler.
		$cart_session = new WC_Cart_Session( WC()->cart );

		// Save the cart to the persistent cart (this happens on shutdown normally).
		$cart_session->persistent_cart_update();

		// Verify the product is in the persistent cart.
		$saved_cart_meta = get_user_meta( $user_id, '_woocommerce_persistent_cart_' . get_current_blog_id(), true );
		$this->assertIsArray( $saved_cart_meta );
		$this->assertArrayHasKey( 'cart', $saved_cart_meta );
		$this->assertArrayHasKey( $cart_item_key, $saved_cart_meta['cart'] );

		// Get the cart data with original data hash.
		$cart_data = WC()->session->get( 'cart' );

		// Simulate product modification by manually altering the data_hash in the saved cart
		// This simulates what happens when a product type changes (e.g., simple to variable)
		// We'll set an incorrect data hash to trigger the mismatch.
		$saved_cart_meta = get_user_meta( $user_id, '_woocommerce_persistent_cart_' . get_current_blog_id(), true );
		if ( isset( $saved_cart_meta['cart'][ $cart_item_key ] ) ) {
			$saved_cart_meta['cart'][ $cart_item_key ]['data_hash'] = 'modified_hash_' . time();
			update_user_meta( $user_id, '_woocommerce_persistent_cart_' . get_current_blog_id(), $saved_cart_meta );
		}

		// Clear session cart but keep persistent cart.
		WC()->session->set( 'cart', null );
		WC()->cart->empty_cart( false );

		// Clear notices before reloading cart.
		wc_clear_notices();

		// Reload cart from session - this should trigger the modified product removal.
		$cart_session->get_cart_from_session();

		// Check that a notice was added about the product being removed.
		$all_notices = wc_get_notices();
		$this->assertNotEmpty( $all_notices, 'Expected notices to be added when product is modified' );

		$found_removal_notice = false;
		foreach ( $all_notices as $type => $type_notices ) {
			foreach ( $type_notices as $notice ) {
				// Handle both string and array notice formats.
				$notice_text = is_array( $notice ) && isset( $notice['notice'] ) ? $notice['notice'] : (string) $notice;
				if ( strpos( $notice_text, 'has been removed from your cart because it has since been modified' ) !== false ) {
					$found_removal_notice = true;
					break 2;
				}
			}
		}
		$this->assertTrue( $found_removal_notice, 'Should find the product modification removal notice' );

		// Verify the cart is empty.
		$this->assertCount( 0, WC()->cart->get_cart_contents(), 'Cart should be empty after modified product removal' );

		// Verify the persistent cart is also updated (no longer contains the product).
		$saved_cart_meta_after = get_user_meta( $user_id, '_woocommerce_persistent_cart_' . get_current_blog_id(), true );
		if ( is_array( $saved_cart_meta_after ) && isset( $saved_cart_meta_after['cart'] ) ) {
			$this->assertArrayNotHasKey( $cart_item_key, $saved_cart_meta_after['cart'], 'Persistent cart should not contain the removed product' );
			$this->assertEmpty( $saved_cart_meta_after['cart'], 'Persistent cart should be empty after product removal' );
		}

		// Clear notices again.
		WC()->session->set( 'wc_notices', null );

		// Reload cart from session again - this should NOT trigger another removal notice.
		$cart_session->get_cart_from_session();

		// Verify no new notices are added (the bug would cause repeated notices).
		$notices_after_reload = wc_get_notices();
		foreach ( $notices_after_reload as $type => $type_notices ) {
			foreach ( $type_notices as $notice ) {
				// Handle both string and array notice formats.
				$notice_text = is_array( $notice ) && isset( $notice['notice'] ) ? $notice['notice'] : (string) $notice;
				$this->assertStringNotContainsString(
					'has been removed from your cart because it has since been modified',
					$notice_text,
					'Should not see removal notice on subsequent page loads'
				);
			}
		}

		// Clean up.
		$product->delete( true );
		wp_delete_user( $user_id );
	}

	/**
	 * @testdox Test that unpurchasable products are removed from persistent cart
	 */
	public function test_unpurchasable_product_removed_from_persistent_cart() {
		// Create a logged-in user to enable persistent cart functionality.
		$user_id = $this->factory->user->create();
		wp_set_current_user( $user_id );

		// Initialize session for the user.
		WC()->session = new WC_Session_Handler();
		WC()->session->init();
		WC()->session->set_customer_session_cookie( true );

		// Clear any existing cart and notices.
		WC()->cart->empty_cart();
		WC()->session->set( 'wc_notices', null );

		// Create a simple product.
		$product    = WC_Helper_Product::create_simple_product();
		$product_id = $product->get_id();

		// Add the product to the cart.
		$cart_item_key = WC()->cart->add_to_cart( $product_id, 1 );
		$this->assertNotFalse( $cart_item_key, 'Product should be added to cart successfully' );

		// Get the cart session handler.
		$cart_session = new WC_Cart_Session( WC()->cart );

		// Save the cart to the persistent cart.
		$cart_session->persistent_cart_update();

		// Verify the product is in the persistent cart.
		$saved_cart_meta = get_user_meta( $user_id, '_woocommerce_persistent_cart_' . get_current_blog_id(), true );
		$this->assertIsArray( $saved_cart_meta );
		$this->assertArrayHasKey( 'cart', $saved_cart_meta );
		$this->assertArrayHasKey( $cart_item_key, $saved_cart_meta['cart'] );

		// Make the product unpurchasable by removing its price (is_purchasable() returns false when price is empty).
		$product->set_price( '' );
		$product->set_regular_price( '' );
		$product->save();

		// Clear session cart but keep persistent cart.
		WC()->session->set( 'cart', null );
		WC()->cart->empty_cart( false );

		// Clear notices before reloading cart.
		WC()->session->set( 'wc_notices', null );

		// Reload cart from session - this should trigger the unpurchasable product removal.
		$cart_session->get_cart_from_session();

		// Check that an error notice was added about the product being removed.
		$notices = wc_get_notices();
		$this->assertNotEmpty( $notices, 'Expected notices to be added when product becomes unpurchasable' );

		$found_removal_notice = false;
		foreach ( $notices as $type => $type_notices ) {
			foreach ( $type_notices as $notice ) {
				// Handle both string and array notice formats.
				$notice_text = is_array( $notice ) && isset( $notice['notice'] ) ? $notice['notice'] : (string) $notice;
				if ( strpos( $notice_text, 'has been removed from your cart because it can no longer be purchased' ) !== false ) {
					$found_removal_notice = true;
					break 2;
				}
			}
		}
		$this->assertTrue( $found_removal_notice, 'Should find the unpurchasable product removal notice' );

		// Verify the cart is empty.
		$this->assertCount( 0, WC()->cart->get_cart_contents(), 'Cart should be empty after unpurchasable product removal' );

		// Verify the persistent cart is also updated.
		$saved_cart_meta_after = get_user_meta( $user_id, '_woocommerce_persistent_cart_' . get_current_blog_id(), true );
		if ( is_array( $saved_cart_meta_after ) && isset( $saved_cart_meta_after['cart'] ) ) {
			$this->assertArrayNotHasKey( $cart_item_key, $saved_cart_meta_after['cart'], 'Persistent cart should not contain the removed product' );
			$this->assertEmpty( $saved_cart_meta_after['cart'], 'Persistent cart should be empty after product removal' );
		}

		// Clear notices again.
		WC()->session->set( 'wc_notices', null );

		// Reload cart from session again - this should NOT trigger another removal notice.
		$cart_session->get_cart_from_session();

		// Verify no new notices are added.
		$notices_after_reload = wc_get_notices();
		foreach ( $notices_after_reload as $type => $type_notices ) {
			foreach ( $type_notices as $notice ) {
				// Handle both string and array notice formats.
				$notice_text = is_array( $notice ) && isset( $notice['notice'] ) ? $notice['notice'] : (string) $notice;
				$this->assertStringNotContainsString(
					'has been removed from your cart because it can no longer be purchased',
					$notice_text,
					'Should not see removal notice on subsequent page loads'
				);
			}
		}

		// Clean up.
		$product->delete( true );
		wp_delete_user( $user_id );
	}

	/**
	 * @testdox Should fire internal_woocommerce_cart_item_updated_from_user_request when cart item quantity is updated via form.
	 */
	public function test_update_cart_action_fires_update_quantity_action(): void {
		$product = WC_Helper_Product::create_simple_product();
		WC()->cart->add_to_cart( $product->get_id(), 2 );

		$cart_items    = WC()->cart->get_cart();
		$cart_item_key = array_key_first( $cart_items );

		$nonce = wp_create_nonce( 'woocommerce-cart' );

		$_POST['_wpnonce']       = $nonce;
		$_REQUEST['_wpnonce']    = $nonce;
		$_POST['update_cart']    = 'Update Cart';
		$_REQUEST['update_cart'] = 'Update Cart';
		$_POST['cart']           = array(
			$cart_item_key => array( 'qty' => 5 ),
		);

		$captured_args = array();
		// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		$callback = function ( $cart_item_key, $quantity, $old_quantity, $cart ) use ( &$captured_args ) {
			$captured_args = compact( 'cart_item_key', 'quantity', 'old_quantity', 'cart' );
		};

		add_action( 'internal_woocommerce_cart_item_updated_from_user_request', $callback, 10, 4 );

		WC_Form_Handler::update_cart_action();

		$this->assertNotEmpty( $captured_args, 'The update quantity action should have been fired' );
		$this->assertSame( $cart_item_key, $captured_args['cart_item_key'] );
		$this->assertEquals( 5, $captured_args['quantity'] );
		$this->assertEquals( 2, $captured_args['old_quantity'] );
		$this->assertInstanceOf( WC_Cart::class, $captured_args['cart'] );

		remove_action( 'internal_woocommerce_cart_item_updated_from_user_request', $callback );

		unset( $_POST['_wpnonce'], $_REQUEST['_wpnonce'], $_POST['update_cart'], $_REQUEST['update_cart'], $_POST['cart'] );
		$product->delete( true );
	}

	/**
	 * @testdox Should not fire internal_woocommerce_cart_item_updated_from_user_request when quantity is unchanged.
	 */
	public function test_update_cart_action_does_not_fire_update_quantity_action_when_unchanged(): void {
		$product = WC_Helper_Product::create_simple_product();
		WC()->cart->add_to_cart( $product->get_id(), 2 );

		$cart_items    = WC()->cart->get_cart();
		$cart_item_key = array_key_first( $cart_items );

		$nonce = wp_create_nonce( 'woocommerce-cart' );

		$_POST['_wpnonce']       = $nonce;
		$_REQUEST['_wpnonce']    = $nonce;
		$_POST['update_cart']    = 'Update Cart';
		$_REQUEST['update_cart'] = 'Update Cart';
		$_POST['cart']           = array(
			$cart_item_key => array( 'qty' => 2 ),
		);

		$hook_fired = false;
		$callback   = function () use ( &$hook_fired ) {
			$hook_fired = true;
		};

		add_action( 'internal_woocommerce_cart_item_updated_from_user_request', $callback, 10, 4 );

		WC_Form_Handler::update_cart_action();

		$this->assertFalse( $hook_fired, 'The update quantity action should not fire when the quantity is unchanged' );

		remove_action( 'internal_woocommerce_cart_item_updated_from_user_request', $callback );

		unset( $_POST['_wpnonce'], $_REQUEST['_wpnonce'], $_POST['update_cart'], $_REQUEST['update_cart'], $_POST['cart'] );
		$product->delete( true );
	}

	/**
	 * @testdox Should fire internal_woocommerce_cart_item_removed_from_user_request when cart item is removed via form.
	 */
	public function test_update_cart_action_fires_remove_item_action(): void {
		$product = WC_Helper_Product::create_simple_product();
		WC()->cart->add_to_cart( $product->get_id(), 1 );

		$cart_items    = WC()->cart->get_cart();
		$cart_item_key = array_key_first( $cart_items );

		$nonce = wp_create_nonce( 'woocommerce-cart' );

		$_REQUEST['_wpnonce']    = $nonce;
		$_GET['remove_item']     = $cart_item_key;
		$_REQUEST['remove_item'] = $cart_item_key;

		$captured_args = array();
		// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		$callback = function ( $cart_item_key, $cart ) use ( &$captured_args ) {
			$captured_args = compact( 'cart_item_key', 'cart' );
		};

		add_action( 'internal_woocommerce_cart_item_removed_from_user_request', $callback, 10, 2 );

		$intercept_redirect = static function () {
			throw new RuntimeException( 'redirect' );
		};
		add_filter( 'wp_redirect', $intercept_redirect );
		try {
			WC_Form_Handler::update_cart_action();
		} catch ( RuntimeException $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- The handler redirects and exits after removing; the intercept stops it there.
		} finally {
			remove_filter( 'wp_redirect', $intercept_redirect );
		}

		$this->assertNotEmpty( $captured_args, 'The remove item action should have been fired' );
		$this->assertSame( $cart_item_key, $captured_args['cart_item_key'] );
		$this->assertInstanceOf( WC_Cart::class, $captured_args['cart'] );

		remove_action( 'internal_woocommerce_cart_item_removed_from_user_request', $callback );

		unset( $_REQUEST['_wpnonce'], $_GET['remove_item'], $_REQUEST['remove_item'] );
		$product->delete( true );
	}

	/**
	 * @testdox Should fire internal_woocommerce_cart_item_added_from_user_request when a simple product is added via the shortcode form.
	 */
	public function test_add_to_cart_action_fires_cart_item_added_from_user_request(): void {
		$product = WC_Helper_Product::create_simple_product();

		$_REQUEST['add-to-cart'] = $product->get_id();
		$_REQUEST['quantity']    = 3;
		$_POST['quantity']       = 3;

		$captured_args = array();
		$callback      = function ( $product_id, $quantity ) use ( &$captured_args ) {
			$captured_args = array(
				'product_id' => $product_id,
				'quantity'   => $quantity,
			);
		};

		add_action( 'internal_woocommerce_cart_item_added_from_user_request', $callback, 10, 2 );

		WC_Form_Handler::add_to_cart_action( false );

		$this->assertNotEmpty( $captured_args, 'The action should have been fired' );
		$this->assertSame( $product->get_id(), $captured_args['product_id'] );
		$this->assertEquals( 3, $captured_args['quantity'] );

		remove_action( 'internal_woocommerce_cart_item_added_from_user_request', $callback );

		unset( $_REQUEST['add-to-cart'], $_REQUEST['quantity'], $_POST['quantity'] );
		$product->delete( true );
	}

	/**
	 * @testdox Should fire internal_woocommerce_cart_item_added_from_user_request with the variation ID when a variable product is added via the shortcode form.
	 */
	public function test_add_to_cart_action_fires_cart_item_added_from_user_request_for_variable_product(): void {
		$product = new WC_Product_Variable();
		$product->set_name( 'Test Variable Product' );
		$attribute = WC_Helper_Product::create_product_attribute_object( 'color', array( 'blue' ) );
		$product->set_attributes( array( $attribute ) );
		$product->save();

		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $product->get_id() );
		$variation->set_attributes( array( 'pa_color' => 'blue' ) );
		$variation->set_regular_price( 10 );
		$variation->save();

		$_REQUEST['add-to-cart']        = $product->get_id();
		$_REQUEST['variation_id']       = $variation->get_id();
		$_REQUEST['quantity']           = 2;
		$_POST['quantity']              = 2;
		$_REQUEST['attribute_pa_color'] = 'blue';

		$captured_args = array();
		$callback      = function ( $product_id, $quantity ) use ( &$captured_args ) {
			$captured_args = array(
				'product_id' => $product_id,
				'quantity'   => $quantity,
			);
		};

		add_action( 'internal_woocommerce_cart_item_added_from_user_request', $callback, 10, 2 );

		WC_Form_Handler::add_to_cart_action( false );

		$this->assertNotEmpty( $captured_args, 'The action should have been fired' );
		$this->assertSame( $variation->get_id(), $captured_args['product_id'], 'The product_id should be the variation ID, not the parent product ID' );
		$this->assertEquals( 2, $captured_args['quantity'] );

		remove_action( 'internal_woocommerce_cart_item_added_from_user_request', $callback );

		unset( $_REQUEST['add-to-cart'], $_REQUEST['variation_id'], $_REQUEST['quantity'], $_POST['quantity'], $_REQUEST['attribute_pa_color'] );
		$variation->delete( true );
		$product->delete( true );
	}


	/**
	 * Capture all arguments passed to the filter without modifying the quantity.
	 *
	 * @param int $quantity       The quantity to add to cart.
	 * @param int $product_id     The parent product ID.
	 * @param int $variation_id   The variation ID being added.
	 *
	 * @return int
	 */
	public function capture_add_to_cart_quantity_filter_args( $quantity, $product_id, $variation_id ) {
		$this->add_to_cart_quantity_filter_args = func_get_args();
		return $quantity;
	}

	/**
	 * @testdox woocommerce_add_to_cart_quantity filter should receive variation_id when a variable product is added to cart.
	 */
	public function test_add_to_cart_quantity_filter_receives_variation_id() {
		add_filter( 'woocommerce_add_to_cart_quantity', array( $this, 'capture_add_to_cart_quantity_filter_args' ), 10, 3 );

		// Create a variable product and pick the first available variation to add.
		$product    = WC_Helper_Product::create_variation_product();
		$variations = $product->get_available_variations();
		$variation  = $variations[0];

		WC()->cart->add_to_cart(
			$product->get_id(),
			1,
			$variation['variation_id'],
			$variation['attributes']
		);

		// Ensure all 3 arguments were passed before accessing individual indexes.
		$this->assertCount( 3, $this->add_to_cart_quantity_filter_args, 'Filter should receive exactly 3 arguments.' );

		$this->assertEquals( 1, $this->add_to_cart_quantity_filter_args[0] );
		$this->assertEquals( $product->get_id(), $this->add_to_cart_quantity_filter_args[1] );
		$this->assertEquals( $variation['variation_id'], $this->add_to_cart_quantity_filter_args[2] );
	}

	/**
	 * @testdox Adding a variation to the cart keeps only the attributes its parent uses for variations.
	 * @dataProvider parent_variation_attribute_provider
	 *
	 * @param bool  $used_for_variations Whether the parent's Color attribute is ticked "Used for variations".
	 * @param array $expected            The variation data the cart item should keep.
	 */
	public function test_add_to_cart_keeps_only_parent_variation_attributes( bool $used_for_variations, array $expected ): void {
		$attribute = new WC_Product_Attribute();
		$attribute->set_name( 'Color' );
		$attribute->set_options( array( 'Red', 'Blue' ) );
		$attribute->set_variation( true );

		$product = new WC_Product_Variable();
		$product->set_attributes( array( $attribute ) );
		$product->save();

		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $product->get_id() );
		$variation->set_attributes( array( 'color' => 'Red' ) );
		$variation->set_regular_price( '10' );
		$variation->save();

		// Save the parent again with the box ticked or unticked. Unticking it leaves the variation published and for sale.
		$attribute = clone $attribute;
		$attribute->set_variation( $used_for_variations );
		$product->set_attributes( array( $attribute ) );
		$product->save();

		$cart_item_key = WC()->cart->add_to_cart(
			$variation->get_id(),
			1,
			0,
			array(
				'attribute_color' => 'Red',
				'attribute_x'     => 'not an option of this product',
			)
		);

		$this->assertNotFalse( $cart_item_key );
		$this->assertSame( $expected, WC()->cart->get_cart_item( $cart_item_key )['variation'] );
	}

	/**
	 * Provides whether the parent uses Color for variations, and the variation data the cart should keep.
	 *
	 * @return array<string, array{bool, array<string, string>}>
	 */
	public static function parent_variation_attribute_provider(): array {
		return array(
			'parent uses Color for variations'        => array( true, array( 'attribute_color' => 'Red' ) ),
			'parent uses no attribute for variations' => array( false, array() ),
		);
	}

	/**
	 * @testdox woocommerce_add_to_cart_quantity filter should receive 0 as variation_id when a simple product is added to cart.
	 */
	public function test_add_to_cart_quantity_filter_receives_zero_variation_id_for_simple_product() {
		add_filter( 'woocommerce_add_to_cart_quantity', array( $this, 'capture_add_to_cart_quantity_filter_args' ), 10, 3 );

		$product = WC_Helper_Product::create_simple_product();

		WC()->cart->add_to_cart( $product->get_id(), 1 );

		$this->assertCount( 3, $this->add_to_cart_quantity_filter_args, 'Filter should receive exactly 3 arguments.' );

		$this->assertEquals( 1, $this->add_to_cart_quantity_filter_args[0] );
		$this->assertEquals( $product->get_id(), $this->add_to_cart_quantity_filter_args[1] );
		$this->assertEquals( 0, $this->add_to_cart_quantity_filter_args[2] );
	}

	/**
	 * Applying the same coupon a second time returns false and leaves the discount total unchanged.
	 */
	public function test_apply_same_coupon_twice_returns_false() {
		update_option( 'woocommerce_calc_taxes', 'no' );
		WC()->cart->empty_cart();

		$product = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 20 ) );
		$coupon  = WC_Helper_Coupon::create_coupon(
			'dup-coupon',
			array(
				'discount_type' => 'fixed_cart',
				'coupon_amount' => '5',
			)
		);

		WC()->cart->add_to_cart( $product->get_id(), 1 );

		$first = WC()->cart->apply_coupon( $coupon->get_code() );
		WC()->cart->calculate_totals();
		$discount_after_first = WC()->cart->get_discount_total();

		$second = WC()->cart->apply_coupon( $coupon->get_code() );
		WC()->cart->calculate_totals();

		$this->assertTrue( $first, 'first application should succeed' );
		$this->assertFalse( $second, 'second application of same coupon should be rejected' );
		$this->assertEqualsWithDelta( $discount_after_first, WC()->cart->get_discount_total(), 0.001, 'discount total should be unchanged after rejected re-application' );

		WC()->cart->empty_cart();
		$product->delete( true );
		$coupon->delete( true );
	}

	/**
	 * @testdox remove_coupon() removes an auto-apply coupon for code that calls it directly, such as a cloned renewal cart.
	 */
	public function test_remove_coupon_removes_auto_apply_coupon_from_cloned_cart() {
		update_option( 'woocommerce_calc_taxes', 'no' );
		WC()->cart->empty_cart();

		$product = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 20 ) );
		$coupon  = WC_Helper_Coupon::create_coupon(
			'auto-apply-coupon',
			array(
				'discount_type'  => 'fixed_cart',
				'coupon_amount'  => '5',
				'_wc_auto_apply' => 'yes',
			)
		);

		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->calculate_totals();
		$this->assertTrue( WC()->cart->has_discount( 'auto-apply-coupon' ), 'precondition: the coupon is auto-applied' );

		// WooCommerce Subscriptions clones the cart for each recurring cart and strips one-off coupons from the clone.
		$recurring_cart = clone WC()->cart;

		$this->assertTrue( $recurring_cart->remove_coupon( 'auto-apply-coupon' ), 'remove_coupon() reports the removal' );
		$recurring_cart->calculate_totals();

		$this->assertFalse( $recurring_cart->has_discount( 'auto-apply-coupon' ), 'the recurring cart keeps no discount' );
		$this->assertEqualsWithDelta( 0.0, (float) $recurring_cart->get_discount_total(), 0.001, 'the recurring cart is not discounted' );
		$this->assertTrue( WC()->cart->has_discount( 'auto-apply-coupon' ), 'the main cart keeps its coupon' );

		WC()->cart->empty_cart();
		$product->delete( true );
		$coupon->delete( true );
	}

	/**
	 * @testdox A coupon that stops being auto-apply while it is on the cart stays as an ordinary, removable coupon.
	 */
	public function test_coupon_switched_off_auto_apply_stays_as_removable_coupon() {
		update_option( 'woocommerce_calc_taxes', 'no' );
		WC()->cart->empty_cart();

		$product = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 20 ) );
		$coupon  = WC_Helper_Coupon::create_coupon(
			'auto-switched-off',
			array(
				'discount_type'  => 'fixed_cart',
				'coupon_amount'  => '5',
				'_wc_auto_apply' => 'yes',
			)
		);

		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->calculate_totals();
		$this->assertTrue( WC()->cart->is_auto_applied_coupon( 'auto-switched-off' ), 'precondition: the coupon is auto-applied' );

		$coupon->set_auto_apply( false );
		$coupon->save();
		WC()->cart->calculate_totals();

		$this->assertTrue( WC()->cart->has_discount( 'auto-switched-off' ), 'the coupon stays on the cart' );
		$this->assertFalse( WC()->cart->is_auto_applied_coupon( 'auto-switched-off' ), 'the customer can now remove it' );

		WC()->cart->empty_cart();
		$product->delete( true );
		$coupon->delete( true );
	}

	/**
	 * @testdox An auto-apply coupon a guest has used up is taken off at checkout and stays off for that billing email.
	 */
	public function test_guest_used_up_auto_apply_coupon_stays_off_for_that_email() {
		update_option( 'woocommerce_calc_taxes', 'no' );
		wp_set_current_user( 0 );
		WC()->cart->empty_cart();

		$product = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 20 ) );
		$coupon  = WC_Helper_Coupon::create_coupon(
			'auto-once-per-guest',
			array(
				'discount_type'        => 'fixed_cart',
				'coupon_amount'        => '5',
				'_wc_auto_apply'       => 'yes',
				'usage_limit_per_user' => '1',
			)
		);
		add_post_meta( $coupon->get_id(), '_used_by', 'repeat-guest@example.com' );

		$customer       = WC()->cart->get_customer();
		$original_email = $customer->get_billing_email();

		try {
			// The classic checkout copies the posted email onto the customer before validating.
			$customer->set_billing_email( 'repeat-guest@example.com' );
			WC()->cart->add_to_cart( $product->get_id(), 1 );
			WC()->cart->calculate_totals();
			$this->assertTrue( WC()->cart->has_discount( 'auto-once-per-guest' ), 'precondition: is_valid() lets the guest have it' );

			wc_clear_notices();
			WC()->cart->check_customer_coupons( array( 'billing_email' => 'repeat-guest@example.com' ) );

			$this->assertStringContainsString( 'Usage limit for coupon', implode( ' ', wp_list_pluck( wc_get_notices( 'error' ), 'notice' ) ), 'the guest is told why' );
			$this->assertFalse( WC()->cart->has_discount( 'auto-once-per-guest' ), 'the coupon is taken off' );

			// Without remembering the rejection, the next recalculation re-applies it and every Place Order click fails.
			WC()->cart->calculate_totals();
			$this->assertFalse( WC()->cart->has_discount( 'auto-once-per-guest' ), 'the coupon stays off for the same email' );

			$customer->set_billing_email( 'new-guest@example.com' );
			WC()->cart->calculate_totals();
			$this->assertTrue( WC()->cart->has_discount( 'auto-once-per-guest' ), 'a different email gets it again' );
		} finally {
			$customer->set_billing_email( $original_email );
			WC()->session->set( 'rejected_auto_apply_coupons', null );
			wc_clear_notices();
			WC()->cart->empty_cart();
			$product->delete( true );
			$coupon->delete( true );
		}
	}

	/**
	 * @testdox Removing all coupons leaves auto-apply coupons to be applied again on the next recalculation.
	 */
	public function test_remove_coupons_lets_auto_apply_coupons_come_back() {
		update_option( 'woocommerce_calc_taxes', 'no' );
		WC()->cart->empty_cart();

		$product = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 20 ) );
		$auto    = WC_Helper_Coupon::create_coupon(
			'auto-after-clear',
			array(
				'discount_type'  => 'fixed_cart',
				'coupon_amount'  => '5',
				'_wc_auto_apply' => 'yes',
			)
		);
		$manual  = WC_Helper_Coupon::create_coupon(
			'manual-after-clear',
			array(
				'discount_type' => 'fixed_cart',
				'coupon_amount' => '3',
			)
		);

		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->apply_coupon( 'manual-after-clear' );
		WC()->cart->calculate_totals();

		WC()->cart->remove_coupons();
		$this->assertSame( array(), WC()->cart->get_applied_coupons(), 'remove_coupons() clears every coupon' );

		WC()->cart->calculate_totals();
		$this->assertSame( array( 'auto-after-clear' ), array_values( WC()->cart->get_applied_coupons() ), 'only the auto-apply coupon comes back' );

		WC()->cart->empty_cart();
		$product->delete( true );
		$auto->delete( true );
		$manual->delete( true );
	}

	/**
	 * @testdox An email-restricted auto-apply coupon is applied for the matching account, not for a billing email a guest typed.
	 */
	public function test_email_restricted_auto_apply_coupon_needs_matching_account() {
		update_option( 'woocommerce_calc_taxes', 'no' );
		wp_set_current_user( 0 );
		WC()->cart->empty_cart();

		$product = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 20 ) );
		$coupon  = WC_Helper_Coupon::create_coupon(
			'auto-for-vip',
			array(
				'discount_type'  => 'fixed_cart',
				'coupon_amount'  => '5',
				'_wc_auto_apply' => 'yes',
				'customer_email' => array( 'vip@example.com' ),
			)
		);
		$user_id = wp_insert_user(
			array(
				'user_login' => 'auto-apply-vip',
				'user_pass'  => 'password',
				'user_email' => 'vip@example.com',
			)
		);

		$customer       = WC()->cart->get_customer();
		$original_email = $customer->get_billing_email();

		try {
			$customer->set_billing_email( 'vip@example.com' );
			WC()->cart->add_to_cart( $product->get_id(), 1 );
			WC()->cart->calculate_totals();
			$this->assertFalse( WC()->cart->has_discount( 'auto-for-vip' ), 'a guest typing the email does not get the coupon' );

			wp_set_current_user( $user_id );
			$customer->set_billing_email( 'someone-else@example.com' );
			WC()->cart->calculate_totals();
			$this->assertTrue( WC()->cart->has_discount( 'auto-for-vip' ), 'the account holder gets it' );
		} finally {
			wp_set_current_user( 0 );
			$customer->set_billing_email( $original_email );
			WC()->cart->empty_cart();
			$product->delete( true );
			$coupon->delete( true );
			wp_delete_user( $user_id );
		}
	}

	/**
	 * @testdox An auto-apply coupon checkout could not hold is retried once the hold would have expired.
	 */
	public function test_auto_apply_coupon_that_could_not_be_held_is_retried_later() {
		update_option( 'woocommerce_calc_taxes', 'no' );
		WC()->cart->empty_cart();

		$product = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 20 ) );
		$coupon  = WC_Helper_Coupon::create_coupon(
			'auto-held-elsewhere',
			array(
				'discount_type'  => 'fixed_cart',
				'coupon_amount'  => '5',
				'_wc_auto_apply' => 'yes',
			)
		);

		try {
			WC()->cart->add_to_cart( $product->get_id(), 1 );
			WC()->cart->calculate_totals();
			$this->assertTrue( WC()->cart->has_discount( 'auto-held-elsewhere' ), 'precondition: the coupon is auto-applied' );

			WC()->cart->remove_coupon_rejected_at_checkout( 'auto-held-elsewhere', true );
			WC()->cart->calculate_totals();
			$this->assertFalse( WC()->cart->has_discount( 'auto-held-elsewhere' ), 'the coupon stays off while the hold lasts' );

			$rejected = WC()->session->get( 'rejected_auto_apply_coupons' );
			$this->assertGreaterThan( time(), $rejected['codes']['auto-held-elsewhere'], 'the rejection expires' );

			$rejected['codes']['auto-held-elsewhere'] = time() - 1;
			WC()->session->set( 'rejected_auto_apply_coupons', $rejected );
			WC()->cart->calculate_totals();
			$this->assertTrue( WC()->cart->has_discount( 'auto-held-elsewhere' ), 'the coupon comes back once the hold has expired' );
		} finally {
			WC()->session->set( 'rejected_auto_apply_coupons', null );
			WC()->cart->empty_cart();
			$product->delete( true );
			$coupon->delete( true );
		}
	}

	/**
	 * @testdox Auto-apply calculates totals once after applying several coupons, not once per coupon.
	 */
	public function test_auto_apply_calculates_totals_once_for_several_coupons() {
		update_option( 'woocommerce_calc_taxes', 'no' );
		WC()->cart->empty_cart();

		$product = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 20 ) );
		WC()->cart->add_to_cart( $product->get_id(), 1 );

		// Created after the product is added, since adding it already recalculates totals.
		$coupons = array();
		foreach ( array( 'auto-first', 'auto-second', 'auto-third' ) as $code ) {
			$coupons[] = WC_Helper_Coupon::create_coupon(
				$code,
				array(
					'discount_type'  => 'fixed_cart',
					'coupon_amount'  => '1',
					'_wc_auto_apply' => 'yes',
				)
			);
		}

		$calculations = 0;
		$count        = function () use ( &$calculations ) {
			++$calculations;
		};

		try {
			add_action( 'woocommerce_before_calculate_totals', $count );
			WC()->cart->calculate_totals();

			$this->assertCount( 3, WC()->cart->get_applied_coupons(), 'every auto-apply coupon is applied' );
			$this->assertSame( 2, $calculations, 'the requested calculation, then one after auto-apply' );
			$this->assertEquals( 3, WC()->cart->get_discount_total(), 'the totals include every coupon' );
		} finally {
			remove_action( 'woocommerce_before_calculate_totals', $count );
			WC()->cart->empty_cart();
			$product->delete( true );
			foreach ( $coupons as $coupon ) {
				$coupon->delete( true );
			}
		}
	}

	/**
	 * @testdox auto_apply_coupons() should still remove its own auto-apply coupon once it becomes invalid.
	 */
	public function test_auto_apply_coupons_can_remove_its_own_invalid_coupon() {
		update_option( 'woocommerce_calc_taxes', 'no' );
		WC()->cart->empty_cart();

		$product = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 10 ) );
		$coupon  = WC_Helper_Coupon::create_coupon(
			'auto-apply-min-spend',
			array(
				'discount_type'  => 'fixed_cart',
				'coupon_amount'  => '5',
				'_wc_auto_apply' => 'yes',
				'minimum_amount' => '15',
			)
		);

		$cart_item_key = WC()->cart->add_to_cart( $product->get_id(), 2 );
		WC()->cart->calculate_totals();

		$this->assertTrue( WC()->cart->has_discount( $coupon->get_code() ), 'coupon should auto-apply once minimum spend ($20) is met' );

		// Drop quantity to 1 ($10, below the $15 minimum spend), without emptying the cart.
		WC()->cart->set_quantity( $cart_item_key, 1 );
		WC()->cart->calculate_totals();

		$this->assertFalse( WC()->cart->has_discount( $coupon->get_code() ), 'coupon should be auto-removed once cart drops below minimum spend' );

		WC()->cart->empty_cart();
		$product->delete( true );
		$coupon->delete( true );
	}

	/**
	 * @testdox An individual-use auto-apply coupon yields to the coupon a customer applies themselves.
	 */
	public function test_individual_use_auto_apply_coupon_yields_to_customer_coupon() {
		update_option( 'woocommerce_calc_taxes', 'no' );
		WC()->cart->empty_cart();

		$product = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 100 ) );
		$auto    = WC_Helper_Coupon::create_coupon(
			'auto-indiv',
			array(
				'discount_type'  => 'fixed_cart',
				'coupon_amount'  => '7',
				'_wc_auto_apply' => 'yes',
				'individual_use' => 'yes',
			)
		);
		$manual  = WC_Helper_Coupon::create_coupon(
			'customer-choice',
			array(
				'discount_type' => 'fixed_cart',
				'coupon_amount' => '30',
			)
		);

		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->calculate_totals();

		$this->assertTrue( WC()->cart->has_discount( 'auto-indiv' ), 'precondition: the auto-apply coupon is applied' );

		// Without the yield the customer would be told the auto-apply coupon "cannot be used in
		// conjunction with other coupons", with no way to remove it and no way to use their own.
		WC()->cart->apply_coupon( 'customer-choice' );
		WC()->cart->calculate_totals();

		$this->assertTrue( WC()->cart->has_discount( 'customer-choice' ), "the customer's own coupon should apply" );
		$this->assertFalse( WC()->cart->has_discount( 'auto-indiv' ), 'the individual-use auto-apply coupon should have yielded' );
		$this->assertEqualsWithDelta( 30.0, WC()->cart->get_discount_total(), 0.001, 'only the customer coupon should discount the cart' );

		// It must not come back while the customer's coupon is on the cart.
		WC()->cart->calculate_totals();
		$this->assertFalse( WC()->cart->has_discount( 'auto-indiv' ), 'the auto-apply coupon should stay off across recalculations' );

		// ...and must return once the customer removes theirs.
		WC()->cart->remove_coupon( 'customer-choice' );
		WC()->cart->calculate_totals();
		$this->assertTrue( WC()->cart->has_discount( 'auto-indiv' ), 'the auto-apply coupon should return once the cart is free again' );

		WC()->cart->empty_cart();
		$product->delete( true );
		$auto->delete( true );
		$manual->delete( true );
	}

	/**
	 * @testdox An auto-apply coupon yields to an individual-use coupon the customer applies.
	 */
	public function test_auto_apply_coupon_yields_to_individual_use_customer_coupon() {
		update_option( 'woocommerce_calc_taxes', 'no' );
		WC()->cart->empty_cart();

		$product = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 100 ) );
		$auto    = WC_Helper_Coupon::create_coupon(
			'auto-plain',
			array(
				'discount_type'  => 'fixed_cart',
				'coupon_amount'  => '10',
				'_wc_auto_apply' => 'yes',
			)
		);
		$indiv   = WC_Helper_Coupon::create_coupon(
			'customer-indiv',
			array(
				'discount_type'  => 'fixed_cart',
				'coupon_amount'  => '25',
				'individual_use' => 'yes',
			)
		);

		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->calculate_totals();
		WC()->cart->apply_coupon( 'customer-indiv' );
		WC()->cart->calculate_totals();

		$this->assertTrue( WC()->cart->has_discount( 'customer-indiv' ), 'the individual-use coupon should apply' );
		$this->assertFalse( WC()->cart->has_discount( 'auto-plain' ), 'individual use must exclude the auto-apply coupon' );
		$this->assertEqualsWithDelta( 25.0, WC()->cart->get_discount_total(), 0.001, 'the discounts must not stack' );

		WC()->cart->empty_cart();
		$product->delete( true );
		$auto->delete( true );
		$indiv->delete( true );
	}

	/**
	 * @testdox An auto-apply coupon still stacks with an ordinary coupon the customer applies.
	 */
	public function test_auto_apply_coupon_stacks_with_ordinary_customer_coupon() {
		update_option( 'woocommerce_calc_taxes', 'no' );
		WC()->cart->empty_cart();

		$product = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 100 ) );
		$auto    = WC_Helper_Coupon::create_coupon(
			'auto-stacks',
			array(
				'discount_type'  => 'fixed_cart',
				'coupon_amount'  => '10',
				'_wc_auto_apply' => 'yes',
			)
		);
		$manual  = WC_Helper_Coupon::create_coupon(
			'customer-stacks',
			array(
				'discount_type' => 'fixed_cart',
				'coupon_amount' => '30',
			)
		);

		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->calculate_totals();
		WC()->cart->apply_coupon( 'customer-stacks' );
		WC()->cart->calculate_totals();

		$this->assertEqualsWithDelta( 40.0, WC()->cart->get_discount_total(), 0.001, 'both coupons should discount the cart' );

		WC()->cart->empty_cart();
		$product->delete( true );
		$auto->delete( true );
		$manual->delete( true );
	}

	/**
	 * @testdox is_auto_applied_coupon() reports only coupons the store applied and that are on the cart.
	 */
	public function test_is_auto_applied_coupon_reports_only_applied_auto_apply_coupons() {
		update_option( 'woocommerce_calc_taxes', 'no' );
		WC()->cart->empty_cart();

		$product = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 100 ) );
		$auto    = WC_Helper_Coupon::create_coupon(
			'auto-reported',
			array(
				'discount_type'  => 'fixed_cart',
				'coupon_amount'  => '10',
				'_wc_auto_apply' => 'yes',
			)
		);
		$manual  = WC_Helper_Coupon::create_coupon(
			'manual-reported',
			array(
				'discount_type' => 'fixed_cart',
				'coupon_amount' => '5',
			)
		);

		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->calculate_totals();
		WC()->cart->apply_coupon( 'manual-reported' );
		WC()->cart->calculate_totals();

		$this->assertTrue( WC()->cart->has_discount( 'manual-reported' ), 'precondition: the ordinary coupon is applied' );
		$this->assertTrue( WC()->cart->is_auto_applied_coupon( 'auto-reported' ), 'an applied auto-apply coupon is reported' );
		$this->assertFalse( WC()->cart->is_auto_applied_coupon( 'manual-reported' ), 'an applied ordinary coupon is not reported' );

		WC()->cart->empty_cart();
		$this->assertFalse( WC()->cart->is_auto_applied_coupon( 'auto-reported' ), 'a coupon that is not applied is not reported' );

		$product->delete( true );
		$auto->delete( true );
		$manual->delete( true );
	}

	/**
	 * @testdox A virtual coupon declaring auto_apply as a yes/no string is read as a boolean.
	 */
	public function test_virtual_coupon_auto_apply_string_is_converted_to_boolean() {
		// The conversion deliberately warns, the same way it does for the other boolean props.
		$this->setExpectedIncorrectUsage( 'auto_apply' );

		$filter = function () {
			return array(
				'discount_type' => 'fixed_cart',
				'amount'        => '5',
				// The legacy yes/no form third parties use. Without conversion, (bool) 'no' is
				// true and the coupon is treated as auto-applied: no remove link, and removal
				// refused on the cart and over the Store API.
				'auto_apply'    => 'no',
			);
		};
		add_filter( 'woocommerce_get_shop_coupon_data', $filter );

		try {
			$coupon = new WC_Coupon( 'virtual-not-auto' );
			$this->assertFalse( $coupon->get_auto_apply(), "'no' should read as false" );
		} finally {
			remove_filter( 'woocommerce_get_shop_coupon_data', $filter, 10 );
		}
	}

	/**
	 * @testdox Auto-apply does nothing while coupons are switched off store-wide.
	 */
	public function test_auto_apply_is_skipped_when_coupons_are_disabled() {
		update_option( 'woocommerce_calc_taxes', 'no' );
		$default = get_option( 'woocommerce_enable_coupons', 'yes' );
		WC()->cart->empty_cart();

		$product = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 100 ) );
		$coupon  = WC_Helper_Coupon::create_coupon(
			'auto-while-disabled',
			array(
				'discount_type'  => 'fixed_cart',
				'coupon_amount'  => '10',
				'_wc_auto_apply' => 'yes',
			)
		);

		update_option( 'woocommerce_enable_coupons', 'no' );

		try {
			WC()->cart->add_to_cart( $product->get_id(), 1 );
			WC()->cart->calculate_totals();

			$this->assertFalse( WC()->cart->has_discount( 'auto-while-disabled' ), 'nothing should auto-apply while coupons are disabled' );
		} finally {
			update_option( 'woocommerce_enable_coupons', $default );
			WC()->cart->empty_cart();
			$product->delete( true );
			$coupon->delete( true );
		}
	}

	/**
	 * @testdox Cart validation removes an auto-apply coupon that is no longer valid.
	 */
	public function test_cart_validation_removes_invalid_auto_apply_coupon() {
		update_option( 'woocommerce_calc_taxes', 'no' );
		WC()->cart->empty_cart();

		$product = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 100 ) );
		$coupon  = WC_Helper_Coupon::create_coupon(
			'auto-goes-invalid',
			array(
				'discount_type'  => 'fixed_cart',
				'coupon_amount'  => '10',
				'_wc_auto_apply' => 'yes',
			)
		);

		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->calculate_totals();
		$this->assertTrue( WC()->cart->has_discount( 'auto-goes-invalid' ), 'precondition: the coupon is applied' );

		// Expire it while it is on the cart, so check_cart_coupons() finds it invalid.
		$coupon->set_date_expires( time() - DAY_IN_SECONDS );
		$coupon->save();

		WC()->cart->check_cart_coupons();

		$this->assertFalse( WC()->cart->has_discount( 'auto-goes-invalid' ), 'the invalid coupon should have been removed' );

		WC()->cart->empty_cart();
		$product->delete( true );
		$coupon->delete( true );
	}

	/**
	 * @testdox Checkout validation removes an auto-apply coupon the customer is not entitled to.
	 */
	public function test_checkout_validation_removes_ineligible_auto_apply_coupon() {
		update_option( 'woocommerce_calc_taxes', 'no' );
		WC()->cart->empty_cart();

		$product = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 100 ) );
		$coupon  = WC_Helper_Coupon::create_coupon(
			'auto-email-restricted',
			array(
				'discount_type'  => 'fixed_cart',
				'coupon_amount'  => '10',
				'_wc_auto_apply' => 'yes',
			)
		);

		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->calculate_totals();
		$this->assertTrue( WC()->cart->has_discount( 'auto-email-restricted' ), 'precondition: the coupon is applied' );

		// The coupon has to stay valid for the customer on the session, since that is the guard
		// check_customer_coupons() applies before it looks at the posted address. The reachable
		// case is a customer whose own email is allowed typing a different one at checkout.
		$coupon->set_email_restrictions( array( 'allowed@example.com' ) );
		$coupon->save();

		$original_billing_email = WC()->cart->get_customer()->get_billing_email();
		WC()->cart->get_customer()->set_billing_email( 'allowed@example.com' );

		try {
			WC()->cart->check_customer_coupons( array( 'billing_email' => 'someone-else@example.com' ) );

			$this->assertFalse( WC()->cart->has_discount( 'auto-email-restricted' ), 'the coupon should have been removed' );
		} finally {
			// The customer object outlives the test, and an address left on it decides whether
			// email-restricted coupons validate in whatever runs next.
			WC()->cart->get_customer()->set_billing_email( $original_billing_email );
			WC()->cart->empty_cart();
			$product->delete( true );
			$coupon->delete( true );
		}
	}

	/**
	 * @testdox The mini-cart template renders selected Any values in the name exactly once.
	 */
	public function test_mini_cart_template_renders_selected_any_values_once(): void {
		list( $product, $variation ) = WC_Helper_Product::create_variation_product_with_global_attributes(
			'Mini Cart Any Product',
			array(
				'pa_size'   => 'huge',
				'pa_number' => '',
			)
		);

		try {
			$this->add_variation_to_cart( $product, $variation );

			ob_start();
			woocommerce_mini_cart();
			$html = ob_get_clean();

			$this->assertStringContainsString( 'Mini Cart Any Product - huge, 1', $html, 'The merged name must render.' );
			$this->assertStringNotContainsString( '<dl class="variation"', $html, 'No variation meta list must render for values already in the name.' );
		} finally {
			$variation->delete( true );
			$product->delete( true );
		}
	}

	/**
	 * Adds a variation to the cart, asserting success.
	 *
	 * @param WC_Product $product    Variable product.
	 * @param WC_Product $variation  Variation to add.
	 * @param array      $attributes Selected variation attributes.
	 * @return array The cart item key and cart item: array( string, array ).
	 */
	private function add_variation_to_cart( $product, $variation, array $attributes = array(
		'attribute_pa_size'   => 'huge',
		'attribute_pa_number' => '1',
	) ): array {
		$cart_item_key = WC()->cart->add_to_cart( $product->get_id(), 1, $variation->get_id(), $attributes );
		$this->assertNotFalse( $cart_item_key, 'The variation should be added to the cart.' );

		return array( (string) $cart_item_key, WC()->cart->get_cart_item( (string) $cart_item_key ) );
	}

	/**
	 * @testdox Should add only selected grouped children with their submitted quantities.
	 */
	public function test_add_to_cart_action_handles_grouped_product_quantities(): void {
		$first_child = WC_Helper_Product::create_simple_product();
		$first_child->set_name( 'First grouped child' );
		$first_child->save();

		$skipped_child = WC_Helper_Product::create_simple_product();
		$skipped_child->set_name( 'Skipped grouped child' );
		$skipped_child->save();

		$single_child = WC_Helper_Product::create_simple_product();
		$single_child->set_name( 'Sold individually grouped child' );
		$single_child->set_sold_individually( true );
		$single_child->save();

		$grouped_product = new WC_Product_Grouped();
		$grouped_product->set_name( 'Grouped request product' );
		$grouped_product->set_children(
			array(
				$first_child->get_id(),
				$skipped_child->get_id(),
				$single_child->get_id(),
			)
		);
		$grouped_product->save();

		$original_redirect = get_option( 'woocommerce_cart_redirect_after_add' );

		try {
			update_option( 'woocommerce_cart_redirect_after_add', 'no' );
			WC()->cart->empty_cart();

			$grouped_quantities = array(
				$first_child->get_id()   => 2,
				$skipped_child->get_id() => 0,
				$single_child->get_id()  => 1,
			);

			$_REQUEST['add-to-cart'] = $grouped_product->get_id();
			$_REQUEST['quantity']    = $grouped_quantities;
			$_POST['quantity']       = $grouped_quantities;

			WC_Form_Handler::add_to_cart_action( false );

			$cart_quantities = array();
			foreach ( WC()->cart->get_cart() as $cart_item ) {
				$cart_quantities[ $cart_item['product_id'] ] = (int) $cart_item['quantity'];
			}

			$this->assertSame(
				array(
					$first_child->get_id()  => 2,
					$single_child->get_id() => 1,
				),
				$cart_quantities,
				'Only positive grouped child quantities should be added to the cart.'
			);
			$this->assertArrayNotHasKey( $skipped_child->get_id(), $cart_quantities, 'A zero-quantity grouped child should be skipped.' );
			$this->assertArrayNotHasKey( $grouped_product->get_id(), $cart_quantities, 'The grouped parent should not become a cart line.' );
		} finally {
			unset( $_REQUEST['add-to-cart'], $_REQUEST['quantity'], $_POST['quantity'] );
			update_option( 'woocommerce_cart_redirect_after_add', $original_redirect );
			WC()->cart->empty_cart();
			$grouped_product->delete( true );
			$single_child->delete( true );
			$skipped_child->delete( true );
			$first_child->delete( true );
		}
	}

	/**
	 * @testdox Add to cart rejects a variation when an earlier variation matches.
	 */
	public function test_add_to_cart_rejects_a_variation_when_an_earlier_variation_matches(): void {
		$product   = new WC_Product_Variable();
		$attribute = new WC_Product_Attribute();
		$attribute->set_name( 'Color' );
		$attribute->set_options( array( 'Red' ) );
		$attribute->set_variation( true );
		$product->set_attributes( array( $attribute ) );
		$product->save();

		$red = new WC_Product_Variation();
		$red->set_parent_id( $product->get_id() );
		$red->set_attributes( array( 'color' => 'Red' ) );
		$red->set_regular_price( '10' );
		$red->set_menu_order( 0 );
		$red->save();

		$any = new WC_Product_Variation();
		$any->set_parent_id( $product->get_id() );
		$any->set_attributes( array( 'color' => '' ) );
		$any->set_regular_price( '5' );
		$any->set_menu_order( 1 );
		$any->save();

		wc_clear_notices();
		$cart_item_key = WC()->cart->add_to_cart(
			$product->get_id(),
			1,
			$any->get_id(),
			array(
				'attribute_color' => 'Red',
			)
		);

		$this->assertFalse( $cart_item_key, 'Add to cart should reject a variation when an earlier variation matches.' );
		$this->assertSame( 'The selected options belong to a different variation of this product.', wc_get_notices( 'error' )[0]['notice'] );
	}

	/**
	 * @testdox set_quantity() returns false and leaves the cart unchanged when the item key is not in the cart.
	 */
	public function test_set_quantity_returns_false_for_unknown_cart_item_key(): void {
		$product  = WC_Helper_Product::create_simple_product();
		$item_key = WC()->cart->add_to_cart( $product->get_id(), 1 );

		$result = WC()->cart->set_quantity( 'not-a-cart-item-key', 2 );

		$this->assertFalse( $result, 'set_quantity() should return false for an unknown cart item key.' );
		$this->assertSame( array( $item_key ), array_keys( WC()->cart->get_cart_contents() ), 'No cart entry should be added for an unknown key.' );
		$this->assertSame( 1, WC()->cart->get_cart_item( $item_key )['quantity'], 'The existing item quantity should not change.' );
	}

	/**
	 * Run the classic checkout's per-user check for a guest and return the error notices it added.
	 *
	 * @param string $code          Coupon code.
	 * @param string $billing_email Posted billing email.
	 * @return string[]
	 */
	private function get_guest_coupon_check_errors( string $code, string $billing_email ): array {
		wp_set_current_user( 0 );
		WC()->cart->empty_cart();
		WC()->cart->add_to_cart( WC_Helper_Product::create_simple_product()->get_id() );
		WC()->cart->set_applied_coupons( array( $code ) );
		wc_clear_notices();

		WC()->cart->check_customer_coupons( array( 'billing_email' => $billing_email ) );

		return wp_list_pluck( wc_get_notices( 'error' ), 'notice' );
	}

	/**
	 * @testdox The classic checkout refuses a guest a per-user coupon that the account owning the billing email already used.
	 */
	public function test_check_customer_coupons_counts_use_of_account_that_owns_guest_email(): void {
		$user_id = $this->factory->user->create( array( 'user_email' => 'cart-owner@example.com' ) );
		WC_Helper_Coupon::create_coupon( 'cart_owner_use', array( 'usage_limit_per_user' => '1' ) );
		add_post_meta( ( new WC_Coupon( 'cart_owner_use' ) )->get_id(), '_used_by', (string) $user_id );

		$errors = $this->get_guest_coupon_check_errors( 'cart_owner_use', 'cart-owner@example.com' );

		$this->assertStringContainsString( 'Usage limit for coupon', implode( ' ', $errors ), 'A use stored under the owner ID, with no email record, is found by email' );
		$this->assertSame( array(), $this->get_guest_coupon_check_errors( 'cart_owner_use', 'cart-other@example.com' ), 'An unrelated guest keeps their allowance' );
	}

	/**
	 * @testdox The classic checkout keeps the usage count of a custom coupon data store that overrides get_usage_by_email().
	 */
	public function test_check_customer_coupons_keeps_custom_store_email_usage_count(): void {
		WC_Helper_Coupon::create_coupon( 'cart_custom_store', array( 'usage_limit_per_user' => '1' ) );
		$store  = new class() extends WC_Coupon_Data_Store_CPT {
			/**
			 * Report one use for every email.
			 *
			 * @param WC_Coupon $coupon Coupon object.
			 * @param string    $email  Email address.
			 * @return int
			 */
			public function get_usage_by_email( &$coupon, $email ) {
				return 1;
			}
		};
		$filter = fn() => $store;
		add_filter( 'woocommerce_coupon_data_store', $filter );

		$errors = $this->get_guest_coupon_check_errors( 'cart_custom_store', 'cart-custom@example.com' );
		remove_filter( 'woocommerce_coupon_data_store', $filter );

		$this->assertStringContainsString( 'Usage limit for coupon', implode( ' ', $errors ), 'The custom count is used' );
	}

	/**
	 * @testdox The classic checkout counts a guest's earlier use once when the coupon allows two uses per user.
	 */
	public function test_check_customer_coupons_counts_guest_use_once(): void {
		WC_Helper_Coupon::create_coupon( 'cart_two_uses', array( 'usage_limit_per_user' => '2' ) );
		add_post_meta( ( new WC_Coupon( 'cart_two_uses' ) )->get_id(), '_used_by', 'cart-two@example.com' );

		$this->assertSame( array(), $this->get_guest_coupon_check_errors( 'cart_two_uses', 'cart-two@example.com' ), 'One of two uses is left' );
	}

	/**
	 * @testdox The classic checkout tells a guest to try again later when the account owning the billing email holds the coupon.
	 */
	public function test_check_customer_coupons_shows_try_again_message_for_owner_hold(): void {
		$user_id = $this->factory->user->create( array( 'user_email' => 'cart-held@example.com' ) );
		WC_Helper_Coupon::create_coupon( 'cart_owner_hold', array( 'usage_limit_per_user' => '1' ) );
		$coupon = new WC_Coupon( 'cart_owner_hold' );
		WC_Data_Store::load( 'coupon' )->check_and_hold_coupon_for_user( $coupon, array( $user_id ), $user_id );

		$errors = $this->get_guest_coupon_check_errors( 'cart_owner_hold', 'cart-held@example.com' );

		$this->assertStringContainsString( 'Please try again after some time', implode( ' ', $errors ) );
	}

	/**
	 * @testdox The classic checkout refuses a guest a per-user coupon with an email whose owner used it, after the owner changes their account email.
	 */
	public function test_check_customer_coupons_counts_use_after_account_email_change(): void {
		$user_id = $this->factory->user->create( array( 'user_email' => 'cart-before@example.com' ) );
		WC_Helper_Coupon::create_coupon( 'cart_email_change', array( 'usage_limit_per_user' => '1' ) );
		( new WC_Coupon( 'cart_email_change' ) )->increase_usage_count( (string) $user_id );
		wp_update_user(
			array(
				'ID'         => $user_id,
				'user_email' => 'cart-after@example.com',
			)
		);

		$this->assertStringContainsString( 'Usage limit for coupon', implode( ' ', $this->get_guest_coupon_check_errors( 'cart_email_change', 'cart-before@example.com' ) ), 'The use is found through the email recorded with it' );
	}

	/**
	 * @testdox get_shipping_packages() sums the line totals that exist and reads no missing line_total.
	 */
	public function test_get_shipping_packages_contents_cost_skips_lines_without_line_total(): void {
		$cart      = WC()->cart;
		$first_key = $cart->add_to_cart( WC_Helper_Product::create_simple_product()->get_id() );
		$new_key   = $cart->add_to_cart( WC_Helper_Product::create_simple_product()->get_id(), 2 );
		// A line added during the totals calculation has no line_total until the calculation sets it.
		unset( $cart->cart_contents[ $new_key ]['line_total'] );

		$packages = $cart->get_shipping_packages();

		$this->assertEquals( $cart->cart_contents[ $first_key ]['line_total'], $packages[0]['contents_cost'] );
	}

	/**
	 * @testdox A coupon renamed to a spelling the database collation treats as equal should not be applied twice.
	 */
	public function test_renamed_coupon_is_not_applied_twice_under_old_and_new_spelling(): void {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( 10 );
		$product->save();

		$coupon = WC_Helper_Coupon::create_coupon( 'ete20' );
		$coupon->set_discount_type( 'percent' );
		$coupon->set_amount( 50 );
		$coupon->save();

		WC()->cart->add_to_cart( $product->get_id(), 1 );
		$this->assertTrue( WC()->cart->apply_coupon( 'ete20' ), 'The coupon should apply under its original code' );

		$coupon->set_code( 'été20' );
		$coupon->save();

		global $wpdb;
		if ( ! $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID = %d AND LOWER(post_title) = LOWER(%s)", $coupon->get_id(), 'ete20' ) ) ) {
			$this->markTestSkipped( 'The database collation of this test environment treats ete20 and été20 as different, so the old spelling cannot find the renamed coupon.' );
		}

		WC()->cart->apply_coupon( 'été20' );
		WC()->cart->calculate_totals();

		$this->assertSame( 5.0, (float) WC()->cart->get_discount_total(), 'The 50% coupon should only take 5.00 off the 10.00 cart' );
	}
}
