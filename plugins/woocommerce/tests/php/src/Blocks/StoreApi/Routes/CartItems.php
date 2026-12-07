<?php
/**
 * Controller Tests.
 */

namespace Automattic\WooCommerce\Tests\Blocks\StoreApi\Routes;

use Automattic\WooCommerce\Tests\Blocks\StoreApi\Routes\ControllerTestCase;
use Automattic\WooCommerce\Tests\Blocks\Helpers\FixtureData;
use Automattic\WooCommerce\Tests\Blocks\Helpers\ValidateSchema;
use Automattic\WooCommerce\StoreApi\Schemas\V1\CartItemSchema;
use Automattic\WooCommerce\StoreApi\Schemas\V1\ProductSchema;
use WC_Logger;
use WC_Logger_Interface;
use Automattic\WooCommerce\Enums\ProductStockStatus;

/**
 * Cart Controller Tests.
 */
class CartItems extends ControllerTestCase {
	/**
	 * Product IDs shared by the class.
	 *
	 * @var int[]
	 */
	private static $product_ids = array();

	/**
	 * Variation ID shared by the class.
	 *
	 * @var int
	 */
	private static $variation_id;

	/**
	 * All product IDs owned by the class.
	 *
	 * @var int[]
	 */
	private static $owned_product_ids = array();

	/**
	 * Attribute taxonomy IDs owned by the class.
	 *
	 * @var int[]
	 */
	private static $attribute_ids = array();

	/**
	 * Whether an attribute deletion rewrite flush was already scheduled.
	 *
	 * @var bool
	 */
	private static $had_scheduled_rewrite_flush;

	/**
	 * Create the immutable cart catalog shared by all test methods.
	 */
	public static function wpSetUpBeforeClass(): void {
		$existing_attribute_ids            = wp_list_pluck( wc_get_attribute_taxonomies(), 'attribute_id' );
		self::$had_scheduled_rewrite_flush = false !== wp_next_scheduled( 'woocommerce_flush_rewrite_rules' );

		$fixtures = self::with_direct_product_attribute_lookup_updates(
			static function () {
				$fixture_data = new FixtureData();
				$color        = $fixture_data->get_product_attribute( 'color', array( 'red', 'green', 'blue' ) );
				$size         = $fixture_data->get_product_attribute( 'size', array( 'small', 'medium', 'large' ) );

				foreach ( array( $color, $size ) as $attribute ) {
					foreach ( $attribute['term_ids'] as $term_id ) {
						$term = get_term( $term_id, $attribute['attribute_taxonomy'] );
						wp_update_term( $term_id, $attribute['attribute_taxonomy'], array( 'slug' => sanitize_title( $term->name ) ) );
					}
				}

				$simple    = $fixture_data->get_simple_product(
					array(
						'name'          => 'Test Product 1',
						'stock_status'  => ProductStockStatus::IN_STOCK,
						'regular_price' => 10,
						'weight'        => 10,
					)
				);
				$variable  = $fixture_data->get_variable_product(
					array(
						'name'          => 'Test Product 2',
						'stock_status'  => ProductStockStatus::IN_STOCK,
						'regular_price' => 10,
						'weight'        => 10,
					),
					array(
						$color,
						$size,
					)
				);
				$variation = $fixture_data->get_variation_product(
					$variable->get_id(),
					array(
						'pa_color' => 'red',
						'pa_size'  => 'small',
					)
				);

				return array( $simple, $variable, $variation );
			}
		);

		self::$product_ids       = array( $fixtures[0]->get_id(), $fixtures[1]->get_id() );
		self::$variation_id      = $fixtures[2]->get_id();
		self::$owned_product_ids = array( $fixtures[0]->get_id(), $fixtures[2]->get_id(), $fixtures[1]->get_id() );
		self::$attribute_ids     = array_values( array_diff( wp_list_pluck( wc_get_attribute_taxonomies(), 'attribute_id' ), $existing_attribute_ids ) );
	}

	/**
	 * Delete the class-owned catalog and global attributes.
	 */
	public static function wpTearDownAfterClass(): void {
		global $wc_product_attributes;

		self::delete_class_fixture_products( self::$owned_product_ids );

		foreach ( self::$attribute_ids as $attribute_id ) {
			$attribute = wc_get_attribute( $attribute_id );
			$taxonomy  = $attribute ? $attribute->slug : '';

			wc_delete_attribute( $attribute_id );

			if ( $taxonomy && taxonomy_exists( $taxonomy ) ) {
				unregister_taxonomy( $taxonomy );
			}
			unset( $wc_product_attributes[ $taxonomy ] );
		}

		if ( ! self::$had_scheduled_rewrite_flush ) {
			wp_clear_scheduled_hook( 'woocommerce_flush_rewrite_rules' );
		}
	}

	/**
	 * The mock logger.
	 *
	 * @var WC_Logger_Interface|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $mock_logger;

	/**
	 * Setup test product data. Called before every test.
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->products = array_map( 'wc_get_product', self::$product_ids );
		$variation      = wc_get_product( self::$variation_id );

		wc_empty_cart();
		$this->keys   = array();
		$this->keys[] = wc()->cart->add_to_cart( $this->products[0]->get_id(), 2 );
		$this->keys[] = wc()->cart->add_to_cart(
			$this->products[1]->get_id(),
			1,
			$variation->get_id(),
			array(
				'attribute_pa_color' => 'red',
				'attribute_pa_size'  => 'small',
			)
		);

		// Have a mock logger used by the suggestions rule evaluator.
		$this->mock_logger = $this->getMockBuilder( 'WC_Logger_Interface' )->getMock();
		add_filter( 'woocommerce_logging_class', array( $this, 'override_wc_logger' ) );
	}

	/**
	 * Test getting cart.
	 */
	public function test_get_items() {
		$this->assertAPIResponse(
			'/wc/store/v1/cart/items',
			200,
			array(
				0 => array(
					'key'       => $this->keys[0],
					'id'        => $this->products[0]->get_id(),
					'type'      => $this->products[0]->get_type(),
					'name'      => $this->products[0]->get_name(),
					'sku'       => $this->products[0]->get_sku(),
					'permalink' => $this->products[0]->get_permalink(),
					'quantity'  => 2,
					'totals'    => array(
						'line_subtotal' => '2000',
						'line_total'    => '2000',
					),
				),
				1 => array(
					'key'      => $this->keys[1],
					'quantity' => 1,
					'totals'   => array(
						'line_subtotal' => '1000',
						'line_total'    => '1000',
					),
				),
			)
		);
	}

	/**
	 * Test getting cart item by key.
	 */
	public function test_get_item() {
		$this->assertAPIResponse(
			'/wc/store/v1/cart/items/' . $this->keys[0],
			200,
			array(
				'key'       => $this->keys[0],
				'id'        => $this->products[0]->get_id(),
				'type'      => $this->products[0]->get_type(),
				'name'      => $this->products[0]->get_name(),
				'sku'       => $this->products[0]->get_sku(),
				'permalink' => $this->products[0]->get_permalink(),
				'quantity'  => 2,
				'totals'    => array(
					'line_subtotal' => '2000',
					'line_total'    => '2000',
				),
			)
		);
	}

	/**
	 * Test add to cart.
	 */
	public function test_create_item() {
		wc_empty_cart();

		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/items' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'id'       => $this->products[0]->get_id(),
				'quantity' => '10',
			)
		);

		$this->assertAPIResponse(
			$request,
			201,
			array(
				'id'       => $this->products[0]->get_id(),
				'quantity' => 10,
			)
		);

		$this->assertAPIResponse(
			$request,
			201,
			array(
				'id'       => $this->products[0]->get_id(),
				'quantity' => 20,
			)
		);
	}

	/**
	 * Test add to cart does not allow invalid items.
	 */
	public function test_invalid_create_item() {
		wc_empty_cart();

		$fixtures        = new FixtureData();
		$invalid_product = $fixtures->get_simple_product(
			array(
				'name'          => 'Invalid Product',
				'regular_price' => '',
			)
		);

		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/items' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'id'       => $invalid_product->get_id(),
				'quantity' => '10',
			)
		);
		$this->assertAPIResponse(
			$request,
			400
		);
	}

	/**
	 * Test updating an item.
	 */
	public function test_update_item() {
		$request = new \WP_REST_Request( 'PUT', '/wc/store/v1/cart/items/' . $this->keys[0] );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'quantity' => '10',
			)
		);
		$response = rest_get_server()->dispatch( $request );
		$data     = $response->get_data();

		$this->assertEquals( 200, $response->get_status() );
		$this->assertEquals( 10, $data['quantity'] );
	}

	/**
	 * Test updating an item with a quantity that is not a number is rejected and leaves the cart unchanged.
	 */
	public function test_update_item_rejects_non_numeric_quantity() {
		$request = new \WP_REST_Request( 'PUT', '/wc/store/v1/cart/items/' . $this->keys[0] );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'quantity' => '1abc',
			)
		);

		$this->assertAPIResponse( $request, 400, array( 'code' => 'rest_invalid_param' ) );
		$this->assertSame( 2, wc()->cart->get_cart_item( $this->keys[0] )['quantity'] );
	}

	/**
	 * Test delete item.
	 */
	public function test_delete_item() {
		$request = new \WP_REST_Request( 'DELETE', '/wc/store/v1/cart/items/' . $this->keys[0] );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$this->assertAPIResponse(
			$request,
			204,
			array()
		);

		$request = new \WP_REST_Request( 'DELETE', '/wc/store/v1/cart/items/' . $this->keys[0] );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$this->assertAPIResponse(
			$request,
			409
		);
	}

	/**
	 * Test delete all items.
	 */
	public function test_delete_items() {
		$request = new \WP_REST_Request( 'DELETE', '/wc/store/v1/cart/items' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$response = rest_get_server()->dispatch( $request );
		$data     = $response->get_data();

		$this->assertEquals( 200, $response->get_status() );
		$this->assertEquals( array(), $data );

		$response = rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/wc/store/v1/cart/items' ) );
		$data     = $response->get_data();

		$this->assertEquals( 200, $response->get_status() );
		$this->assertEquals( 0, count( $data ) );
	}

	/**
	 * Test conversion of cart item to rest response.
	 */
	public function test_prepare_item() {
		$routes     = new \Automattic\WooCommerce\StoreApi\RoutesController( new \Automattic\WooCommerce\StoreApi\SchemaController( $this->mock_extend ) );
		$controller = $routes->get( 'cart-items', 'v1' );
		$cart       = wc()->cart->get_cart();
		$response   = $controller->prepare_item_for_response( current( $cart ), new \WP_REST_Request() );
		$data       = $response->get_data();

		$this->assertArrayHasKey( 'key', $data );
		$this->assertArrayHasKey( 'id', $data );
		$this->assertArrayHasKey( 'type', $data );
		$this->assertArrayHasKey( 'quantity', $data );
		$this->assertArrayHasKey( 'name', $data );
		$this->assertArrayHasKey( 'sku', $data );
		$this->assertArrayHasKey( 'permalink', $data );
		$this->assertArrayHasKey( 'images', $data );
		$this->assertArrayHasKey( 'totals', $data );
		$this->assertArrayHasKey( 'variation', $data );
		$this->assertArrayHasKey( 'item_data', $data );
		$this->assertArrayHasKey( 'low_stock_remaining', $data );
		$this->assertArrayHasKey( 'backorders_allowed', $data );
		$this->assertArrayHasKey( 'show_backorder_badge', $data );
		$this->assertArrayHasKey( 'short_description', $data );
		$this->assertArrayHasKey( 'catalog_visibility', $data );
	}

	/**
	 * @testdox Cart item prices do not expose a sale price before the scheduled sale starts.
	 */
	public function test_cart_item_sale_price_is_hidden_until_scheduled_sale_starts(): void {
		$product = ( new FixtureData() )->get_simple_product(
			array(
				'regular_price'     => 100,
				'sale_price'        => 63.45,
				'date_on_sale_from' => strtotime( '+1 year' ),
			)
		);
		wc_empty_cart();
		$key = wc()->cart->add_to_cart( $product->get_id() );

		$response = rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/wc/store/v1/cart/items/' . $key ) );
		$prices   = $response->get_data()['prices'];

		$this->assertSame( '10000', $prices->sale_price );
		$this->assertSame( $prices->raw_prices['price'], $prices->raw_prices['sale_price'] );
	}

	/**
	 * @testdox Cart item prices shown as entered keep their decimals, with the minor unit to match; totals stay at the store's.
	 * @testWith ["yes", "incl", "GB", "0.207", "", 2, "207", "207", "207", 3, 41, "207000"]
	 *           ["yes", "incl", "GB", "2.10", "1.995", 2, "1995", "2100", "1995", 3, 399, "1995000"]
	 *           ["no", "incl", "GB", "1.66", "", 3, "199", "199", "199", 2, 598, "1992000"]
	 *           ["yes", "incl", "NL", "0.207", "", 2, "21", "21", "21", 2, 42, "208725"]
	 *
	 * @param string $prices_include_tax    Whether prices are entered including tax (yes/no).
	 * @param string $display               Cart tax display (incl/excl).
	 * @param string $country               Customer country (GB 20%, NL 21%).
	 * @param string $regular_price         Regular price as entered.
	 * @param string $sale_price            Sale price as entered.
	 * @param int    $quantity              Quantity in the cart.
	 * @param string $price                 Expected price.
	 * @param string $regular               Expected regular price.
	 * @param string $sale                  Expected sale price.
	 * @param int    $minor_unit            Expected minor unit of the prices.
	 * @param int    $line_total            Expected line total with tax, in the store's minor unit.
	 * @param string $raw_price             Expected raw price, precision 6.
	 */
	public function test_cart_item_prices_keep_entered_decimals( string $prices_include_tax, string $display, string $country, string $regular_price, string $sale_price, int $quantity, string $price, string $regular, string $sale, int $minor_unit, int $line_total, string $raw_price ): void {
		$customer_country = WC()->customer->get_billing_country();
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_default_country', 'GB' );
		update_option( 'woocommerce_tax_based_on', 'billing' );
		update_option( 'woocommerce_prices_include_tax', $prices_include_tax );
		update_option( 'woocommerce_tax_display_cart', $display );
		$rates = array(
			'GB' => '20.0000',
			'NL' => '21.0000',
		);
		foreach ( $rates as $rate_country => $rate ) {
			\WC_Tax::_insert_tax_rate(
				array(
					'tax_rate_country'  => $rate_country,
					'tax_rate'          => $rate,
					'tax_rate_name'     => 'VAT',
					'tax_rate_priority' => '1',
					'tax_rate_order'    => '1',
				)
			);
		}
		WC()->customer->set_billing_country( $country );

		$product = ( new FixtureData() )->get_simple_product(
			array(
				'regular_price' => $regular_price,
				'sale_price'    => $sale_price,
			)
		);
		wc_empty_cart();
		$key = wc()->cart->add_to_cart( $product->get_id(), $quantity );

		$data = rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/wc/store/v1/cart/items/' . $key ) )->get_data();
		WC()->customer->set_billing_country( $customer_country );

		$this->assertSame( $price, $data['prices']->price, 'Price' );
		$this->assertSame( $regular, $data['prices']->regular_price, 'Regular price' );
		$this->assertSame( $sale, $data['prices']->sale_price, 'Sale price' );
		$this->assertSame( $minor_unit, $data['prices']->currency_minor_unit, 'Prices minor unit' );
		$this->assertSame( $raw_price, $data['prices']->raw_prices['price'], 'Raw price' );
		$this->assertSame( 6, $data['prices']->raw_prices['precision'], 'Raw prices precision' );
		$this->assertSame( $line_total, (int) $data['totals']->line_subtotal + (int) $data['totals']->line_subtotal_tax, 'Line total' );
		$this->assertSame( 2, $data['totals']->currency_minor_unit, 'Totals minor unit' );
	}

	/**
	 * @testdox Cart lines include a null parent item key by default, declared in the schema as a readonly string or null.
	 */
	public function test_parent_item_key_is_null_by_default() {
		$routes     = new \Automattic\WooCommerce\StoreApi\RoutesController( new \Automattic\WooCommerce\StoreApi\SchemaController( $this->mock_extend ) );
		$controller = $routes->get( 'cart-items', 'v1' );
		$data       = $controller->prepare_item_for_response( current( WC()->cart->get_cart() ), new \WP_REST_Request() )->get_data();
		$property   = $controller->get_item_schema()['properties']['parent_item_key'];

		$this->assertArrayHasKey( 'parent_item_key', $data );
		$this->assertNull( $data['parent_item_key'] );
		$this->assertSame( array( 'string', 'null' ), $property['type'] );
		$this->assertTrue( $property['readonly'] );
	}

	/**
	 * @testdox The parent item key filter receives null, the raw cart line, and its key.
	 */
	public function test_parent_item_key_filter_receives_arguments() {
		$routes     = new \Automattic\WooCommerce\StoreApi\RoutesController( new \Automattic\WooCommerce\StoreApi\SchemaController( $this->mock_extend ) );
		$controller = $routes->get( 'cart-items', 'v1' );
		$cart_item  = current( WC()->cart->get_cart() );
		$calls      = array();

		add_filter(
			'woocommerce_store_api_cart_item_parent_item_key',
			function ( $parent_item_key, $cart_item, $cart_item_key ) use ( &$calls ) {
				$calls[] = array( $parent_item_key, $cart_item, $cart_item_key );
				return $parent_item_key;
			},
			10,
			3
		);

		$controller->prepare_item_for_response( $cart_item, new \WP_REST_Request() );

		$this->assertSame( array( array( null, $cart_item, $cart_item['key'] ) ), $calls );
	}

	/**
	 * @testdox Cart-item routes return null when the declared parent key is not in the cart.
	 */
	public function test_parent_item_key_is_null_when_key_is_not_in_cart() {
		$parent_item_key_filter = static function () {
			return 'not-a-cart-line-key';
		};
		add_filter( 'woocommerce_store_api_cart_item_parent_item_key', $parent_item_key_filter );

		$cart_response = rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/wc/store/v1/cart' ) );
		$this->assertSame( 200, $cart_response->get_status() );
		$cart_items = array_column( $cart_response->get_data()['items'], null, 'key' );
		$this->assertArrayHasKey( $this->keys[0], $cart_items );
		$this->assertNull( $cart_items[ $this->keys[0] ]['parent_item_key'] );

		$items_response = rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/wc/store/v1/cart/items' ) );
		$this->assertSame( 200, $items_response->get_status() );
		$items = array_column( $items_response->get_data(), null, 'key' );
		$this->assertArrayHasKey( $this->keys[0], $items );
		$this->assertNull( $items[ $this->keys[0] ]['parent_item_key'] );

		$item_response = rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/wc/store/v1/cart/items/' . $this->keys[0] ) );
		$this->assertSame( 200, $item_response->get_status() );
		$this->assertArrayHasKey( 'parent_item_key', $item_response->get_data() );
		$this->assertNull( $item_response->get_data()['parent_item_key'] );
	}

	/**
	 * @testdox Cart-item responses use a null parent key when the session cart is unavailable.
	 */
	public function test_parent_item_key_is_null_when_session_cart_is_unavailable() {
		$routes     = new \Automattic\WooCommerce\StoreApi\RoutesController( new \Automattic\WooCommerce\StoreApi\SchemaController( $this->mock_extend ) );
		$controller = $routes->get( 'cart-items', 'v1' );
		$cart       = WC()->cart;
		$cart_item  = current( $cart->get_cart() );
		$filter     = function () {
			return $this->keys[1];
		};

		add_filter( 'woocommerce_store_api_cart_item_parent_item_key', $filter );
		WC()->cart = null;

		try {
			$response = $controller->prepare_item_for_response( $cart_item, new \WP_REST_Request() );
			$this->assertNull( $response->get_data()['parent_item_key'] );
		} finally {
			WC()->cart = $cart;
		}
	}

	/**
	 * @testdox The parent item key filter normalizes empty strings and non-string values to null.
	 * @testWith ["", null]
	 *           [42, null]
	 *
	 * @param mixed $filtered_value Value returned by the filter.
	 * @param mixed $expected_value Value expected in the response.
	 */
	public function test_parent_item_key_filter_normalizes_empty_and_non_string_values( $filtered_value, $expected_value ) {
		$routes     = new \Automattic\WooCommerce\StoreApi\RoutesController( new \Automattic\WooCommerce\StoreApi\SchemaController( $this->mock_extend ) );
		$controller = $routes->get( 'cart-items', 'v1' );

		add_filter(
			'woocommerce_store_api_cart_item_parent_item_key',
			static function () use ( $filtered_value ) {
				return $filtered_value;
			}
		);

		$response = $controller->prepare_item_for_response( current( WC()->cart->get_cart() ), new \WP_REST_Request() );

		$this->assertSame( $expected_value, $response->get_data()['parent_item_key'] );
	}

	/**
	 * @testdox The parent item key filter cannot declare a cart line as its own parent.
	 */
	public function test_parent_item_key_is_null_when_key_is_the_line_own_key(): void {
		$routes     = new \Automattic\WooCommerce\StoreApi\RoutesController( new \Automattic\WooCommerce\StoreApi\SchemaController( $this->mock_extend ) );
		$controller = $routes->get( 'cart-items', 'v1' );
		$cart_item  = current( WC()->cart->get_cart() );

		add_filter(
			'woocommerce_store_api_cart_item_parent_item_key',
			static function ( $parent_item_key, $cart_item, $cart_item_key ) {
				unset( $parent_item_key, $cart_item ); // Avoid parameter not used PHPCS errors.
				return $cart_item_key;
			},
			10,
			3
		);

		$response = $controller->prepare_item_for_response( $cart_item, new \WP_REST_Request() );

		$this->assertNull( $response->get_data()['parent_item_key'] );
	}

	/**
	 * `raw_key` gives extensions a name to match on that is never translated.
	 *
	 * @testdox Cart item_data publishes raw_key and it matches the schema.
	 */
	public function test_item_data_raw_key_is_published_and_matches_the_schema() {
		$filter = function ( $item_data ) {
			$item_data[] = array(
				'raw_key' => 'gift_message',
				'name'    => 'Gift message',
				'value'   => 'Happy birthday',
				'display' => 'Happy birthday!',
			);

			return $item_data;
		};
		add_filter( 'woocommerce_get_item_data', $filter );

		$routes     = new \Automattic\WooCommerce\StoreApi\RoutesController( new \Automattic\WooCommerce\StoreApi\SchemaController( $this->mock_extend ) );
		$controller = $routes->get( 'cart-items', 'v1' );
		$cart       = WC()->cart->get_cart();
		$response   = $controller->prepare_item_for_response( current( $cart ), new \WP_REST_Request() );

		$entry = $response->get_data()['item_data'][0];
		$this->assertSame( 'gift_message', $entry['raw_key'] );
		$this->assertSame( 'Gift message', $entry['name'], 'The display label must be left alone.' );

		$validate = new ValidateSchema( $controller->get_item_schema() );
		$diff     = $validate->get_diff_from_object( $response->get_data() );
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r
		$this->assertEmpty( $diff, print_r( $diff, true ) );
	}

	/**
	 * Extensions are told to keep `raw_key` to lowercase letters, digits, `_`, `-` and `/`.
	 * This pins what they get if they do not.
	 *
	 * @testdox Cart item_data raw_key is entity-encoded like every other value.
	 */
	public function test_item_data_raw_key_is_entity_encoded() {
		$filter = function ( $item_data ) {
			$item_data[] = array(
				'raw_key' => 'acme&co_gift',
				'name'    => 'Gift message',
				'value'   => 'Happy birthday',
				'display' => 'Happy birthday!',
			);

			return $item_data;
		};
		add_filter( 'woocommerce_get_item_data', $filter );

		$routes     = new \Automattic\WooCommerce\StoreApi\RoutesController( new \Automattic\WooCommerce\StoreApi\SchemaController( $this->mock_extend ) );
		$controller = $routes->get( 'cart-items', 'v1' );
		$cart       = WC()->cart->get_cart();
		$response   = $controller->prepare_item_for_response( current( $cart ), new \WP_REST_Request() );

		$this->assertSame( 'acme&amp;co_gift', $response->get_data()['item_data'][0]['raw_key'] );
	}

	/**
	 * Entries written before `raw_key` existed must keep working. No schema validation
	 * here on purpose: the validator reports the fields such an entry omits.
	 *
	 * @testdox Cart item_data still passes through entries that set no raw_key.
	 */
	public function test_item_data_without_raw_key_is_unchanged() {
		$filter = function ( $item_data ) {
			$item_data[] = array(
				'name'   => 'gifting_to_hidden',
				'value'  => 'recipient@example.com',
				'hidden' => true,
			);

			return $item_data;
		};
		add_filter( 'woocommerce_get_item_data', $filter );

		$routes     = new \Automattic\WooCommerce\StoreApi\RoutesController( new \Automattic\WooCommerce\StoreApi\SchemaController( $this->mock_extend ) );
		$controller = $routes->get( 'cart-items', 'v1' );
		$cart       = WC()->cart->get_cart();
		$response   = $controller->prepare_item_for_response( current( $cart ), new \WP_REST_Request() );

		$entry = $response->get_data()['item_data'][0];
		$this->assertArrayNotHasKey( 'raw_key', $entry, 'raw_key must not be invented.' );
		$this->assertSame( 'gifting_to_hidden', $entry['name'] );
		$this->assertSame( 'recipient@example.com', $entry['value'] );
		$this->assertSame( '1', $entry['hidden'], 'hidden is string-coerced by wp_kses_post().' );
	}

	/**
	 * Test schema matches responses.
	 *
	 * Tests schema of both products in cart to cover as much schema as possible.
	 */
	public function test_get_item_schema() {
		// Give the simple product an image so the nested image schema is validated too.
		$image_id = $this->add_image_to_product();

		$routes     = new \Automattic\WooCommerce\StoreApi\RoutesController( new \Automattic\WooCommerce\StoreApi\SchemaController( $this->mock_extend ) );
		$controller = $routes->get( 'cart-items', 'v1' );
		$schema     = $controller->get_item_schema();
		$cart       = wc()->cart->get_cart();
		$validate   = new ValidateSchema( $schema );

		// Simple product.
		$response = $controller->prepare_item_for_response( current( $cart ), new \WP_REST_Request() );
		$this->assertNotEmpty( $response->get_data()['images'], 'The simple product response must include an image so its schema is exercised.' );
		$diff = $validate->get_diff_from_object( $response->get_data() );
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r
		$this->assertEmpty( $diff, print_r( $diff, true ) );

		// Variable product.
		$response = $controller->prepare_item_for_response( end( $cart ), new \WP_REST_Request() );
		$diff     = $validate->get_diff_from_object( $response->get_data() );
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r
		$this->assertEmpty( $diff, print_r( $diff, true ) );

		wp_delete_attachment( $image_id, true );
	}

	/**
	 * The cart item schema must advertise cart-item extensions. It inherits the property from
	 * ItemSchema, which sits below ProductSchema and so can pick up the wrong identifier.
	 */
	public function test_get_item_schema_advertises_cart_item_extensions() {
		$this->mock_extend->register_endpoint_data(
			array(
				'endpoint'        => CartItemSchema::IDENTIFIER,
				'namespace'       => 'cart_item_extension_namespace',
				'schema_callback' => function () {
					return array(
						'cart_item_extension_key' => array(
							'description' => 'Test key',
							'type'        => 'boolean',
						),
					);
				},
			)
		);
		$this->mock_extend->register_endpoint_data(
			array(
				'endpoint'        => ProductSchema::IDENTIFIER,
				'namespace'       => 'product_extension_namespace',
				'schema_callback' => function () {
					return array(
						'product_extension_key' => array(
							'description' => 'Test key',
							'type'        => 'boolean',
						),
					);
				},
			)
		);

		$routes     = new \Automattic\WooCommerce\StoreApi\RoutesController( new \Automattic\WooCommerce\StoreApi\SchemaController( $this->mock_extend ) );
		$controller = $routes->get( 'cart-items', 'v1' );
		$schema     = $controller->get_item_schema();
		$extensions = (array) $schema['properties']['extensions']['properties'];

		$this->assertArrayHasKey( 'cart_item_extension_namespace', $extensions, 'The cart item schema must advertise extensions registered against the cart-item endpoint.' );
		$this->assertArrayNotHasKey( 'product_extension_namespace', $extensions, 'The cart item schema must not advertise extensions registered against the product endpoint.' );
	}

	/**
	 * Test filtering cart item images.
	 *
	 * @return void
	 * @throws \Exception When the images are not filtered correctly.
	 */
	public function test_cart_item_image_filtering() {
		$image_id   = $this->add_image_to_product();
		$routes     = new \Automattic\WooCommerce\StoreApi\RoutesController( new \Automattic\WooCommerce\StoreApi\SchemaController( $this->mock_extend ) );
		$controller = $routes->get( 'cart-items', 'v1' );
		$cart       = WC()->cart->get_cart();

		add_filter(
			'woocommerce_store_api_cart_item_images',
			function ( $images ) {
				foreach ( $images as $image ) {
					$image->src       = 'https://example.com/image-1.jpg';
					$image->thumbnail = 'https://example.com/image-1-thumbnail.jpg';
				}

				return $images;
			},
			10,
			1
		);

		$response = $controller->prepare_item_for_response( current( $cart ), new \WP_REST_Request() );
		$image    = $response->get_data()['images'][0];
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r
		$this->assertEquals( $image->src, 'https://example.com/image-1.jpg' );
		$this->assertEquals( $image->thumbnail, 'https://example.com/image-1-thumbnail.jpg' );
		remove_all_filters( 'woocommerce_store_api_cart_item_images' );
		wp_delete_attachment( $image_id, true );
	}

	/**
	 * Test error logging while filtering cart item images.
	 *
	 * @return void
	 * @throws \Exception When the errors are not logged correctly.
	 */
	public function test_cart_item_image_filtering_logging() {
		$image_id   = $this->add_image_to_product();
		$routes     = new \Automattic\WooCommerce\StoreApi\RoutesController( new \Automattic\WooCommerce\StoreApi\SchemaController( $this->mock_extend ) );
		$controller = $routes->get( 'cart-items', 'v1' );
		$cart       = WC()->cart->get_cart();
		$image_id   = $this->products[0]->get_image_id();

		// Capture warnings in the order they are logged so we can assert on them
		// without relying on the deprecated at() matcher.
		$logged_warnings = array();
		$this->mock_logger
			->method( 'warning' )
			->willReturnCallback(
				function ( $message ) use ( &$logged_warnings ) {
					$logged_warnings[] = $message;
				}
			);

		// Ensure warning is logged when image has invalid src.
		add_filter(
			'woocommerce_store_api_cart_item_images',
			function ( $images ) {
				foreach ( $images as $image ) {
					$image->src = 'invalid';
				}
				return $images;
			},
			10,
			1
		);

		$controller->prepare_item_for_response( current( $cart ), new \WP_REST_Request() );
		remove_all_filters( 'woocommerce_store_api_cart_item_images' );

		$this->assertContains(
			sprintf( 'After passing through woocommerce_cart_item_images filter, image with id %s did not have a valid src property.', $image_id ),
			$logged_warnings,
			'Expected a warning to be logged when the filtered image has an invalid src.'
		);

		// Ensure warning is logged when image has invalid thumbnail.
		add_filter(
			'woocommerce_store_api_cart_item_images',
			function ( $images ) {
				foreach ( $images as $image ) {
					$image->thumbnail = 'invalid';
				}
				return $images;
			},
			10,
			1
		);

		$controller->prepare_item_for_response( current( $cart ), new \WP_REST_Request() );
		remove_all_filters( 'woocommerce_store_api_cart_item_images' );

		$this->assertContains(
			sprintf( 'After passing through woocommerce_cart_item_images filter, image with id %s did not have a valid thumbnail property.', $image_id ),
			$logged_warnings,
			'Expected a warning to be logged when the filtered image has an invalid thumbnail.'
		);

		// Ensure original images are returned if filter returns a non-array.
		add_filter(
			'woocommerce_store_api_cart_item_images',
			function () {
				return null;
			},
			10,
			0
		);
		$response       = $controller->prepare_item_for_response( current( $cart ), new \WP_REST_Request() );
		$image          = $response->get_data()['images'][0];
		$expected_image = wp_get_attachment_image_url( $this->products[0]->get_image_id(), 'full' );
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r
		$this->assertEquals( $image->src, $expected_image );
		$this->assertEquals( $image->thumbnail, $expected_image );
		wp_delete_attachment( $image_id, true );
	}

	/**
	 * @testdox Cart item raw prices are exact, before rounding to the store's decimals: £1.66 + 20% VAT is 1.992.
	 */
	public function test_cart_item_raw_prices_are_exact(): void {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'no' );
		update_option( 'woocommerce_tax_display_cart', 'incl' );
		\WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => '',
				'tax_rate'          => '20.0000',
				'tax_rate_name'     => 'VAT',
				'tax_rate_priority' => '1',
				'tax_rate_order'    => '1',
			)
		);

		$product = ( new FixtureData() )->get_simple_product( array( 'regular_price' => '1.66' ) );
		wc_empty_cart();
		$key = wc()->cart->add_to_cart( $product->get_id(), 1 );

		$data = rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/wc/store/v1/cart/items/' . $key ) )->get_data();

		$this->assertSame( '1992000', $data['prices']->raw_prices['price'] );
		$this->assertSame( 6, $data['prices']->raw_prices['precision'] );
	}

	/**
	 * @testdox Cart item totals add up to the line total charged when tax is rounded at subtotal level and lands on a half penny.
	 * @testWith ["1.05", 105]
	 *           ["9.99", 999]
	 *
	 * Only the sum is checked: how the amount before tax rounds (8.325 as 832 or 833) depends on the PHP version.
	 *
	 * @param string $price Price entered with tax.
	 * @param int    $line  Line total charged, in pence.
	 */
	public function test_cart_item_totals_add_up_to_line_charged( string $price, int $line ): void {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'yes' );
		update_option( 'woocommerce_tax_display_cart', 'incl' );
		update_option( 'woocommerce_tax_round_at_subtotal', 'yes' );
		\WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => '',
				'tax_rate'          => '20.0000',
				'tax_rate_name'     => 'VAT',
				'tax_rate_priority' => '1',
				'tax_rate_order'    => '1',
			)
		);

		$product = ( new FixtureData() )->get_simple_product( array( 'regular_price' => $price ) );
		wc_empty_cart();
		$key = wc()->cart->add_to_cart( $product->get_id(), 1 );
		wc()->cart->calculate_totals();

		$totals = rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/wc/store/v1/cart/items/' . $key ) )->get_data()['totals'];

		$this->assertSame( $line, (int) $totals->line_subtotal + (int) $totals->line_subtotal_tax, 'Subtotal' );
		$this->assertSame( $line, (int) $totals->line_total + (int) $totals->line_total_tax, 'Total' );
	}

	/**
	 * Add an image to the simple product used by image-filter tests.
	 *
	 * @return int Attachment ID.
	 */
	private function add_image_to_product(): int {
		$fixtures = new FixtureData();
		$image_id = $fixtures->create_image_attachment( $this->products[0]->get_id() );
		$this->products[0]->set_image_id( $image_id );
		$this->products[0]->save();
		$cart_item = WC()->cart->get_cart_item( $this->keys[0] );
		$cart_item['data']->set_image_id( $image_id );

		return $image_id;
	}

	/**
	 * Overrides the WC logger.
	 *
	 * @return mixed
	 */
	public function override_wc_logger() {
		return $this->mock_logger;
	}
}
