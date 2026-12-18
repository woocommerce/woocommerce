<?php
/**
 * Tests for the Universal class.
 *
 * @package automattic/woocommerce-analytics
 */

namespace Automattic\Woocommerce_Analytics;

use WC_Order;
use WorDBless\BaseTestCase;

/**
 * Tests for the Universal class.
 */
class Universal_Test extends BaseTestCase {

	/**
	 * Reset global mocks before each test.
	 */
	public function set_up(): void {
		parent::set_up();
		global $wc_get_order_calls, $wc_get_order_mock_return;
		$wc_get_order_calls       = array();
		$wc_get_order_mock_return = false;
	}

	/**
	 * Drop the visitor cookie and any queued pixels a test left behind.
	 */
	public function tear_down(): void {
		unset( $_COOKIE['tk_ai'] );
		$this->reset_pixel_batch_queue();
		parent::tear_down();
	}

	/**
	 * @testdox Collects additional blocks outside the main WooCommerce block.
	 *
	 * @param string   $page             Page to scan.
	 * @param bool     $has_extra_blocks Whether the page has additional blocks.
	 * @param string[] $expected         Expected block names in document order.
	 *
	 * @testWith ["cart", false, []]
	 *           ["checkout", false, []]
	 *           ["cart", true, ["core/group", "core/paragraph", "core/spacer"]]
	 *           ["checkout", true, ["core/group", "core/paragraph", "core/spacer"]]
	 */
	public function test_get_additional_blocks_on_page( string $page, bool $has_extra_blocks, array $expected ): void {
		$content = sprintf(
			'<!-- wp:woocommerce/%1$s --><!-- wp:core/buttons /--><!-- /wp:woocommerce/%1$s --><!-- wp:core/shortcode /--><!-- wp:woocommerce/classic-shortcode /-->',
			$page
		);

		if ( $has_extra_blocks ) {
			$content .= '<!-- wp:group --><div><!-- wp:paragraph --><p>Hello</p><!-- /wp:paragraph --></div><!-- /wp:group --><!-- wp:spacer /-->';
		}

		$sut = new class( $page, $content ) extends Universal {
			/**
			 * Set the content source for the page under test.
			 *
			 * @param string $page    Page to scan.
			 * @param string $content Page block markup.
			 */
			public function __construct( string $page, string $content ) {
				if ( 'cart' === $page ) {
					$this->cart_content_source = $content;
				} else {
					$this->checkout_content_source = $content;
				}
			}
		};

		$this->assertSame( $expected, $sut->get_additional_blocks_on_page( $page ), 'The scan should report only blocks outside the ignored blocks.' );
	}

	/**
	 * @testdox checkout_view and product_checkout report the checkout that rendered, else the checkout page content.
	 *
	 * @param string   $content   Checkout page content.
	 * @param string[] $rendered  Checkout render hooks fired on the request.
	 * @param bool     $pay_page  Whether the request is the order-pay page.
	 * @param string[] $events    Expected event names, in queue order.
	 * @param string   $block     Expected checkout_page_contains_checkout_block.
	 * @param string   $shortcode Expected checkout_page_contains_checkout_shortcode.
	 *
	 * @testWith ["<!-- wp:woocommerce/checkout /-->", [], false, ["checkout_view"], "1", "0"]
	 *           ["<!-- wp:shortcode -->[woocommerce_checkout]<!-- /wp:shortcode -->", [], false, ["checkout_view"], "0", "1"]
	 *           ["<!-- wp:woocommerce/classic-shortcode {\"shortcode\":\"checkout\"} /-->", [], false, ["checkout_view"], "0", "1"]
	 *           ["[woocommerce_checkout]", ["woocommerce_blocks_enqueue_checkout_block_scripts_after"], false, ["product_checkout", "checkout_view"], "1", "0"]
	 *           ["<!-- wp:woocommerce/checkout /-->", ["woocommerce_before_checkout_form_cart_notices", "woocommerce_before_checkout_form", "woocommerce_after_checkout_form"], false, ["product_checkout", "checkout_view"], "0", "1"]
	 *           ["<!-- wp:woocommerce/checkout /-->", ["woocommerce_before_checkout_form_cart_notices", "woocommerce_before_checkout_form"], false, ["checkout_view"], "0", "1"]
	 *           ["<!-- wp:woocommerce/checkout /-->", ["woocommerce_before_checkout_form_cart_notices"], false, ["checkout_view"], "0", "1"]
	 *           ["<!-- wp:woocommerce/checkout /-->", ["woocommerce_after_checkout_form"], false, ["product_checkout", "checkout_view"], "0", "1"]
	 *           ["<!-- wp:woocommerce/checkout /-->", ["woocommerce_blocks_enqueue_checkout_block_scripts_after"], true, ["product_checkout", "checkout_view"], "0", "1"]
	 *           ["<!-- wp:woocommerce/classic-shortcode {\"shortcode\":\"checkout\",\"align\":\"full\"} /-->", [], true, ["checkout_view"], "0", "1"]
	 */
	public function test_checkout_events_report_the_checkout_type( string $content, array $rendered, bool $pay_page, array $events, string $block, string $shortcode ): void {
		global $post, $wc_cart_mock, $wc_products_mock, $wc_is_checkout_pay_page;
		$wc_is_checkout_pay_page = $pay_page;
		$post         = new \WP_Post( (object) array( 'ID' => 7 ) ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$wc_cart_mock = $this->cart_mock();
		$wc_cart_mock->cart_contents = array(
			'key1' => array(
				'data'     => new \WC_Product( 5 ),
				'quantity' => 1,
			),
		);
		$wc_products_mock = array( 5 => new \WC_Product( 5 ) );
		add_filter( 'woocommerce_is_checkout', '__return_true' );

		$sut = new class( $content ) extends Universal {
			/**
			 * Set the checkout page content.
			 *
			 * @param string $content Checkout page content.
			 */
			public function __construct( string $content ) {
				$this->checkout_content_source = $content;
			}

			/**
			 * Skip the payment gateway lookup, which the WooCommerce mocks do not provide.
			 *
			 * @return array
			 */
			protected function get_cart_checkout_shared_data() {
				return array();
			}

			/**
			 * Skip the product lookups, which the product mock does not provide.
			 *
			 * @param \WC_Product $product Product.
			 * @return array
			 */
			public function get_product_details( $product ) { // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable
				return array();
			}
		};

		add_action( 'woocommerce_after_checkout_form', array( $sut, 'checkout_process' ) );
		add_action( 'woocommerce_blocks_enqueue_checkout_block_scripts_after', array( $sut, 'checkout_process' ) );

		try {
			array_map( 'do_action', $rendered );
			$sut->capture_checkout_view();
			$queue = WC_Analytics_Tracking::get_event_queue();
		} finally {
			$post                    = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			$wc_cart_mock            = null;
			$wc_products_mock        = array();
			$wc_is_checkout_pay_page = false;
			$reflection       = new \ReflectionClass( WC_Analytics_Tracking::class );
			$property         = $reflection->getProperty( 'event_queue' );
			$property->setAccessible( true );
			$property->setValue( null, array() );
		}

		$this->assertSame( $events, array_column( $queue, 'eventName' ) );
		foreach ( $queue as $event ) {
			$this->assertSame( $block, $event['props']['checkout_page_contains_checkout_block'], $event['eventName'] );
			$this->assertSame( $shortcode, $event['props']['checkout_page_contains_checkout_shortcode'], $event['eventName'] );
		}
	}

	/**
	 * Test that order_process calls wc_get_order with an integer order ID.
	 */
	public function test_order_process_handles_integer_order_id(): void {
		global $wc_get_order_calls, $wc_get_order_mock_return;

		// Set up mock to return false (order not found).
		$wc_get_order_mock_return = false;

		$universal = new Universal();
		$universal->order_process( 12345 );

		$this->assertCount( 1, $wc_get_order_calls, 'wc_get_order should be called once.' );
		$this->assertSame( 12345, $wc_get_order_calls[0], 'wc_get_order should receive the integer order ID.' );
	}

	/**
	 * Test that order_process calls wc_get_order with a string order ID.
	 */
	public function test_order_process_handles_string_order_id(): void {
		global $wc_get_order_calls, $wc_get_order_mock_return;

		// Set up mock to return false (order not found).
		$wc_get_order_mock_return = false;

		$universal = new Universal();
		$universal->order_process( '12345' );

		$this->assertCount( 1, $wc_get_order_calls, 'wc_get_order should be called once.' );
		$this->assertSame( '12345', $wc_get_order_calls[0], 'wc_get_order should receive the string order ID.' );
	}

	/**
	 * Test that order_process calls wc_get_order with a WC_Order object.
	 */
	public function test_order_process_handles_wc_order_object(): void {
		global $wc_get_order_calls, $wc_get_order_mock_return;

		// Set up mock to return false (order not found).
		$wc_get_order_mock_return = false;

		$order = new WC_Order();

		$universal = new Universal();
		$universal->order_process( $order );

		$this->assertCount( 1, $wc_get_order_calls, 'wc_get_order should be called once.' );
		$this->assertSame( $order, $wc_get_order_calls[0], 'wc_get_order should receive the WC_Order object.' );
	}

	/**
	 * Test that order_process returns early when wc_get_order returns false.
	 */
	public function test_order_process_returns_early_when_order_not_found(): void {
		global $wc_get_order_mock_return;

		// Set up mock to return false.
		$wc_get_order_mock_return = false;

		$universal = new Universal();
		$universal->order_process( 12345 );

		// If we get here without errors, the method completed without processing a non-existent order.
		$this->assertTrue( true, 'order_process should handle a missing order without throwing an exception.' );
	}

	/**
	 * capture_remove_from_cart should return early — without raising a PHP
	 * warning or queueing a pixel — when the cart key is not present in
	 * removed_cart_contents. Reproduces the warnings reported on
	 * line 141/142 of class-universal.php where third-party code fires the
	 * woocommerce_cart_item_removed action with a key that was never copied
	 * into removed_cart_contents.
	 */
	public function test_capture_remove_from_cart_skips_when_item_missing(): void {
		$cart                        = new \stdClass();
		$cart->removed_cart_contents = array();

		$this->reset_pixel_batch_queue();

		$universal = new Universal();
		$universal->capture_remove_from_cart( 'unknown_key', $cart );

		$this->assertSame( array(), $this->get_pixel_batch_queue(), 'No pixel should be queued when the removed cart item is missing.' );
	}

	/**
	 * capture_remove_from_cart should also bail when the entry exists but is
	 * missing the product_id/quantity keys the event payload requires.
	 */
	public function test_capture_remove_from_cart_skips_when_item_missing_keys(): void {
		$cart                        = new \stdClass();
		$cart->removed_cart_contents = array(
			'partial_key' => array( 'product_id' => 5 ), // No quantity key.
		);

		$this->reset_pixel_batch_queue();

		$universal = new Universal();
		$universal->capture_remove_from_cart( 'partial_key', $cart );

		$this->assertSame( array(), $this->get_pixel_batch_queue(), 'No pixel should be queued when the removed cart item lacks required keys.' );
	}

	/**
	 * capture_cart_quantity_update should return early — without raising a
	 * PHP warning or queueing a pixel — when the cart key is not present in
	 * cart_contents. Reproduces the warning reported on line 159 of
	 * class-universal.php.
	 */
	public function test_capture_cart_quantity_update_skips_when_item_missing(): void {
		$cart                = new \stdClass();
		$cart->cart_contents = array();

		$this->reset_pixel_batch_queue();

		$universal = new Universal();
		$universal->capture_cart_quantity_update( 'unknown_key', 2, 1, $cart );

		$this->assertSame( array(), $this->get_pixel_batch_queue(), 'No pixel should be queued when the cart item is missing.' );
	}

	/**
	 * A grouped product form or Store API batch that adds A (already in the cart) and then B
	 * in one request must record add_to_cart for both.
	 */
	public function test_add_to_cart_after_another_items_quantity_increase_is_recorded(): void {
		$cart                = new \stdClass();
		$cart->cart_contents = array( 'key_a' => array( 'product_id' => 10 ) );

		$_COOKIE['tk_ai'] = 'test-visitor-id-1234567890ab';
		$this->reset_pixel_batch_queue();

		$universal = new Universal();
		$universal->capture_cart_quantity_update( 'key_a', 2, 1, $cart );
		$this->add_to_cart( $universal, 'key_a', 10 );
		$this->add_to_cart( $universal, 'key_b', 20 );

		$this->assertSame( array( '10', '20' ), $this->get_queued_add_to_cart_product_ids() );
	}

	/**
	 * WC_Cart::add_to_cart() fires one add per quantity increase, so only that one add is skipped.
	 */
	public function test_add_to_cart_is_recorded_once_the_skip_for_its_increase_is_used_up(): void {
		$cart                = new \stdClass();
		$cart->cart_contents = array( 'key_a' => array( 'product_id' => 10 ) );

		$_COOKIE['tk_ai'] = 'test-visitor-id-1234567890ab';
		$this->reset_pixel_batch_queue();

		$universal = new Universal();
		$universal->capture_cart_quantity_update( 'key_a', 2, 1, $cart );
		$this->add_to_cart( $universal, 'key_a', 10 );
		$this->add_to_cart( $universal, 'key_a', 10 );

		$this->assertSame( array( '10', '10' ), $this->get_queued_add_to_cart_product_ids() );
	}

	/**
	 * A Store API add of an item already in the cart fires only the quantity update. Emptying the
	 * cart and adding the product again in the same request must still count as a new add.
	 */
	public function test_add_to_cart_after_a_quantity_increase_and_empty_cart_is_recorded(): void {
		$cart                = new \stdClass();
		$cart->cart_contents = array( 'key_a' => array( 'product_id' => 10 ) );

		$_COOKIE['tk_ai'] = 'test-visitor-id-1234567890ab';
		$this->reset_pixel_batch_queue();

		set_transient(
			'jetpack_woocommerce_analytics_cart_checkout_content_sources',
			array(
				'cart_content_source'     => '<!-- wp:woocommerce/cart /-->',
				'checkout_content_source' => '<!-- wp:woocommerce/checkout /-->',
			)
		);
		set_transient( 'jetpack_woocommerce_analytics_additional_blocks_on_cart_page', array() );
		set_transient( 'jetpack_woocommerce_analytics_additional_blocks_on_checkout_page', array() );

		$universal = new Universal();
		$universal->init_hooks();
		$universal->capture_cart_quantity_update( 'key_a', 2, 1, $cart );
		do_action( 'woocommerce_cart_emptied', true );
		$this->add_to_cart( $universal, 'key_a', 10 );

		$this->assertSame( array( '10', '10' ), $this->get_queued_add_to_cart_product_ids() );
	}

	/**
	 * After a quantity increase, removing the item and adding it back in the same request is a
	 * new add, even though the cart item key is the same.
	 */
	public function test_add_to_cart_after_the_increased_item_is_removed_is_recorded(): void {
		$cart                        = new \stdClass();
		$cart->cart_contents         = array( 'key_a' => array( 'product_id' => 10 ) );
		$cart->removed_cart_contents = array(
			'key_a' => array(
				'product_id' => 10,
				'quantity'   => 2,
			),
		);

		$_COOKIE['tk_ai'] = 'test-visitor-id-1234567890ab';
		$this->reset_pixel_batch_queue();

		$universal = new Universal();
		$universal->capture_cart_quantity_update( 'key_a', 2, 1, $cart );
		$universal->capture_remove_from_cart( 'key_a', $cart );
		$this->add_to_cart( $universal, 'key_a', 10 );

		$this->assertSame( array( '10', '10' ), $this->get_queued_add_to_cart_product_ids() );
	}

	/**
	 * A woocommerce_add_to_cart callback that runs before ours and removes the re-added item, or
	 * empties the cart, must not make that re-add count twice.
	 *
	 * @testWith ["remove"]
	 *           ["empty"]
	 *
	 * @param string $change How the earlier callback takes the item out of the cart.
	 */
	public function test_add_to_cart_whose_item_is_removed_by_an_earlier_callback_is_recorded_once( string $change ): void {
		$cart                        = new \stdClass();
		$cart->cart_contents         = array( 'key_a' => array( 'product_id' => 10 ) );
		$cart->removed_cart_contents = array(
			'key_a' => array(
				'product_id' => 10,
				'quantity'   => 2,
			),
		);

		$_COOKIE['tk_ai'] = 'test-visitor-id-1234567890ab';
		$this->reset_pixel_batch_queue();

		$universal = new Universal();
		$take_out  = function () use ( $universal, $cart, $change ) {
			if ( 'empty' === $change ) {
				$universal->clear_pending_add_to_cart_skips();
			} else {
				$universal->capture_remove_from_cart( 'key_a', $cart );
			}
		};
		add_action( 'woocommerce_add_to_cart', array( $universal, 'claim_add_to_cart_skip' ), PHP_INT_MIN, 1 );
		add_action( 'woocommerce_add_to_cart', $take_out, 5 );
		add_action( 'woocommerce_add_to_cart', array( $universal, 'capture_add_to_cart' ), 10, 6 );

		try {
			$universal->capture_cart_quantity_update( 'key_a', 2, 1, $cart );
			do_action( 'woocommerce_add_to_cart', 'key_a', 10, 1, 0, array(), array() );
		} finally {
			remove_action( 'woocommerce_add_to_cart', array( $universal, 'claim_add_to_cart_skip' ), PHP_INT_MIN );
			remove_action( 'woocommerce_add_to_cart', $take_out, 5 );
			remove_action( 'woocommerce_add_to_cart', array( $universal, 'capture_add_to_cart' ), 10 );
		}

		$this->assertSame( array( '10' ), $this->get_queued_add_to_cart_product_ids() );
	}

	/**
	 * A Store API add of B (already in the cart) leaves a skip no add uses. A callback that removes
	 * B, or empties the cart, while A is added must clear it, so adding B back is recorded.
	 *
	 * @testWith ["remove"]
	 *           ["empty"]
	 *
	 * @param string $change How the callback takes B out of the cart.
	 */
	public function test_add_to_cart_of_an_item_removed_during_another_add_is_recorded( string $change ): void {
		$cart                        = new \stdClass();
		$cart->cart_contents         = array(
			'key_a' => array( 'product_id' => 10 ),
			'key_b' => array( 'product_id' => 20 ),
		);
		$cart->removed_cart_contents = array(
			'key_b' => array(
				'product_id' => 20,
				'quantity'   => 2,
			),
		);

		$_COOKIE['tk_ai'] = 'test-visitor-id-1234567890ab';
		$this->reset_pixel_batch_queue();

		$universal = new Universal();
		$take_out  = function ( $cart_item_key ) use ( $universal, $cart, $change ) {
			if ( 'key_a' !== $cart_item_key ) {
				return;
			}
			if ( 'empty' === $change ) {
				$universal->clear_pending_add_to_cart_skips();
			} else {
				$universal->capture_remove_from_cart( 'key_b', $cart );
			}
		};
		add_action( 'woocommerce_add_to_cart', array( $universal, 'claim_add_to_cart_skip' ), PHP_INT_MIN, 1 );
		add_action( 'woocommerce_add_to_cart', $take_out, 5 );
		add_action( 'woocommerce_add_to_cart', array( $universal, 'capture_add_to_cart' ), 10, 6 );

		try {
			$universal->capture_cart_quantity_update( 'key_b', 2, 1, $cart );
			do_action( 'woocommerce_add_to_cart', 'key_a', 10, 1, 0, array(), array() );
			do_action( 'woocommerce_add_to_cart', 'key_b', 20, 1, 0, array(), array() );
		} finally {
			remove_action( 'woocommerce_add_to_cart', array( $universal, 'claim_add_to_cart_skip' ), PHP_INT_MIN );
			remove_action( 'woocommerce_add_to_cart', $take_out, 5 );
			remove_action( 'woocommerce_add_to_cart', array( $universal, 'capture_add_to_cart' ), 10 );
		}

		$this->assertSame( array( '20', '10', '20' ), $this->get_queued_add_to_cart_product_ids() );
	}

	/**
	 * Another plugin's woocommerce_add_to_cart callback that runs before ours and adds a product
	 * (a gift, a bundled child) must not make the outer re-add count twice.
	 *
	 * @testWith ["new"]
	 *           ["already in cart"]
	 *
	 * @param string $nested_item Whether the nested product is new or already in the cart.
	 */
	public function test_add_to_cart_nested_in_another_add_is_recorded_once_each( string $nested_item ): void {
		$cart                = new \stdClass();
		$cart->cart_contents = array(
			'key_a' => array( 'product_id' => 10 ),
			'key_c' => array( 'product_id' => 30 ),
		);

		$_COOKIE['tk_ai'] = 'test-visitor-id-1234567890ab';
		$this->reset_pixel_batch_queue();

		$universal = new Universal();
		$universal->capture_cart_quantity_update( 'key_a', 2, 1, $cart );
		$universal->claim_add_to_cart_skip( 'key_a' );
		if ( 'already in cart' === $nested_item ) {
			$universal->capture_cart_quantity_update( 'key_c', 2, 1, $cart );
		}
		$this->add_to_cart( $universal, 'key_c', 30 );
		$universal->capture_add_to_cart( 'key_a', 10, 1, 0, array(), array() );

		$this->assertSame( array( '10', '30' ), $this->get_queued_add_to_cart_product_ids() );
	}

	/**
	 * A plugin that re-adds the same product from its woocommerce_add_to_cart callback makes two
	 * adds of one cart item, each recorded once by its quantity update.
	 */
	public function test_add_to_cart_nested_for_the_same_item_is_recorded_once_per_add(): void {
		$cart                = new \stdClass();
		$cart->cart_contents = array( 'key_a' => array( 'product_id' => 10 ) );

		$_COOKIE['tk_ai'] = 'test-visitor-id-1234567890ab';
		$this->reset_pixel_batch_queue();

		$universal = new Universal();
		$universal->capture_cart_quantity_update( 'key_a', 2, 1, $cart );
		$universal->claim_add_to_cart_skip( 'key_a' );
		$universal->capture_cart_quantity_update( 'key_a', 3, 2, $cart );
		$this->add_to_cart( $universal, 'key_a', 10 );
		$universal->capture_add_to_cart( 'key_a', 10, 1, 0, array(), array() );

		$this->assertSame( array( '10', '10' ), $this->get_queued_add_to_cart_product_ids() );
	}

	/**
	 * Universal consumes Woo_Analytics_Trait, whose get_common_properties()
	 * and get_page_common_properties() both fire
	 * jetpack_woocommerce_analytics_event_props with three arguments. A
	 * callback registered with accepted_args = 3 used to fatal with an
	 * ArgumentCountError because both call sites passed only one argument;
	 * this pins the fix and the exact values passed ('' for the event name,
	 * since neither call builds properties for a specific event, and false
	 * for is_client_supplied, since neither is on the proxy path).
	 */
	public function test_trait_filter_call_sites_pass_empty_event_name_and_false_client_flag(): void {
		$seen     = array();
		$callback = function ( $props, $event_name, $is_client_supplied ) use ( &$seen ) {
			$seen[] = array( $event_name, $is_client_supplied );
			return $props;
		};
		add_filter( 'jetpack_woocommerce_analytics_event_props', $callback, 10, 3 );

		try {
			$universal = new Universal();
			$universal->get_common_properties();
			$universal->get_page_common_properties();
		} finally {
			remove_filter( 'jetpack_woocommerce_analytics_event_props', $callback, 10 );
		}

		$this->assertSame(
			array(
				array( '', false ),
				array( '', false ),
			),
			$seen,
			'Both trait call sites must invoke the filter with an empty-string event name and a false client-supplied flag, without fataling.'
		);
	}

	/**
	 * An order with two line items that order_process() will load.
	 *
	 * @return WC_Order
	 */
	private function two_item_order(): WC_Order {
		global $wc_get_order_mock_return;
		$item = static function ( $product_id ) {
			return new class( $product_id ) {
				/**
				 * Product id.
				 *
				 * @var int
				 */
				private $product_id;

				/**
				 * Constructor.
				 *
				 * @param int $product_id Product id.
				 */
				public function __construct( $product_id ) {
					$this->product_id = $product_id;
				}

				/**
				 * Product id.
				 *
				 * @return int
				 */
				public function get_product_id() {
					return $this->product_id;
				}

				/**
				 * Quantity.
				 *
				 * @return int
				 */
				public function get_quantity() {
					return 1;
				}
			};
		};

		$order = new WC_Order();
		$order->set_id( 77 );
		$order->set_items( array( $item( 5 ), $item( 6 ) ) );
		$wc_get_order_mock_return = $order;

		return $order;
	}

	/**
	 * A cart line quantity change sends the units added or removed, not the quantity left in the cart.
	 *
	 * @testWith [1, 2, "woocommerceanalytics_add_to_cart", "1"]
	 *           [2, 5, "woocommerceanalytics_add_to_cart", "3"]
	 *           [3, 1, "woocommerceanalytics_remove_from_cart", "2"]
	 *           [5, 4, "woocommerceanalytics_remove_from_cart", "1"]
	 *           [99.8, 99.9, "woocommerceanalytics_add_to_cart", "0.1"]
	 *           [1000.01, 1000, "woocommerceanalytics_remove_from_cart", "0.01"]
	 *
	 * @param float  $old_quantity Quantity before the change.
	 * @param float  $quantity     Quantity after the change.
	 * @param string $event        Expected event name.
	 * @param string $pq           Expected `pq`.
	 */
	public function test_capture_cart_quantity_update_sends_the_quantity_change( float $old_quantity, float $quantity, string $event, string $pq ): void {
		$cart                = new \stdClass();
		$cart->cart_contents = array( 'key_a' => array( 'product_id' => 10 ) );

		$_COOKIE['tk_ai'] = 'test-visitor-id-1234567890ab';
		$this->reset_pixel_batch_queue();

		try {
			( new Universal() )->capture_cart_quantity_update( 'key_a', $quantity, $old_quantity, $cart );
			$props = $this->queued_pixel_props();
		} finally {
			unset( $_COOKIE['tk_ai'] );
			$this->reset_pixel_batch_queue();
		}

		$this->assertCount( 1, $props );
		$this->assertSame( $event, $props[0]['_en'] );
		$this->assertSame( $pq, $props[0]['pq'] );
	}

	/**
	 * Core fires the quantity update action even when the quantity stays the same.
	 */
	public function test_capture_cart_quantity_update_sends_nothing_when_the_quantity_is_unchanged(): void {
		$cart                = new \stdClass();
		$cart->cart_contents = array( 'key_a' => array( 'product_id' => 10 ) );

		$_COOKIE['tk_ai'] = 'test-visitor-id-1234567890ab';
		$this->reset_pixel_batch_queue();

		try {
			( new Universal() )->capture_cart_quantity_update( 'key_a', 2, 2, $cart );
			$props = $this->queued_pixel_props();
		} finally {
			unset( $_COOKIE['tk_ai'] );
			$this->reset_pixel_batch_queue();
		}

		$this->assertSame( array(), $props );
	}

	/**
	 * Query params of each queued pixel, only of pixels to the given URL when one is given.
	 *
	 * @param string $pixel_url Pixel URL the queued URL starts with, or empty for all.
	 * @return array[]
	 */
	private function queued_pixel_props( string $pixel_url = '' ): array {
		$urls = array_filter(
			$this->get_pixel_batch_queue(),
			static function ( $url ) use ( $pixel_url ) {
				return '' === $pixel_url || 0 === strpos( (string) $url, $pixel_url );
			}
		);

		return array_values(
			array_map(
				static function ( $url ) {
					$props = array();
					parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $props );
					return $props;
				},
				$urls
			)
		);
	}

	/**
	 * Every purchase line of an order carries the order's reference, and a second run reuses it.
	 */
	public function test_order_process_sends_the_same_order_reference_on_every_line(): void {
		$_COOKIE['tk_ai'] = 'test-visitor-id-1234567890ab';
		$this->reset_pixel_batch_queue();
		$order = $this->two_item_order();

		try {
			( new Universal() )->order_process( 77 );
			( new Universal() )->order_process( 77 );
			$props = $this->queued_pixel_props();
		} finally {
			unset( $_COOKIE['tk_ai'] );
			$this->reset_pixel_batch_queue();
		}

		$reference = $order->get_meta( Order_Reference::META_KEY );
		$this->assertMatchesRegularExpression( '/^[1-9]\d{0,15}$/', $reference );
		$this->assertCount( 4, $props );
		foreach ( $props as $line ) {
			$this->assertSame( 'woocommerceanalytics_product_purchase', $line['_en'] );
			$this->assertSame( $reference, $line['order_id'] );
			$this->assertSame( '123', $line['oi'], '`oi` is unchanged.' );
		}
	}

	/**
	 * The event props filter sees the reference already set and can replace it, as Woo Ads does.
	 */
	public function test_order_process_lets_the_event_props_filter_replace_the_order_reference(): void {
		$_COOKIE['tk_ai'] = 'test-visitor-id-1234567890ab';
		$this->reset_pixel_batch_queue();
		$order   = $this->two_item_order();
		$seen    = array();
		$replace = static function ( $props, $event_name ) use ( &$seen ) {
			if ( 'woocommerceanalytics_product_purchase' === $event_name ) {
				$seen[]            = $props['order_id'] ?? null;
				$props['order_id'] = '42';
			}
			return $props;
		};
		add_filter( 'jetpack_woocommerce_analytics_event_props', $replace, 10, 2 );

		try {
			( new Universal() )->order_process( 77 );
			$props = $this->queued_pixel_props();
		} finally {
			remove_filter( 'jetpack_woocommerce_analytics_event_props', $replace, 10 );
			unset( $_COOKIE['tk_ai'] );
			$this->reset_pixel_batch_queue();
		}

		$reference = $order->get_meta( Order_Reference::META_KEY );
		$this->assertNotSame( '', $reference );
		$this->assertSame( array( $reference, $reference ), $seen, 'The filter sees the reference already set.' );
		$this->assertSame( array( '42', '42' ), array_column( $props, 'order_id' ) );
	}

	/**
	 * Each purchase line sends the page stored on its cart item, read when checkout fires the event.
	 */
	public function test_order_process_sends_each_lines_found_from_page_from_the_cart(): void {
		global $wc_get_order_mock_return, $wc_cart_mock;
		$_COOKIE['tk_ai'] = 'test-visitor-id-1234567890ab';
		add_filter( 'woocommerce_analytics_clickhouse_enabled', '__return_true' );
		$this->reset_pixel_batch_queue();
		$line = static function ( $product_id ) {
			return new class( $product_id ) {
				/**
				 * Product id.
				 *
				 * @var int
				 */
				private $product_id;

				/**
				 * Constructor.
				 *
				 * @param int $product_id Product id.
				 */
				public function __construct( $product_id ) {
					$this->product_id = $product_id;
				}

				/**
				 * Product id.
				 *
				 * @return int
				 */
				public function get_product_id() {
					return $this->product_id;
				}

				/**
				 * Variation id.
				 *
				 * @return int
				 */
				public function get_variation_id() {
					return 0;
				}

				/**
				 * Quantity.
				 *
				 * @return int
				 */
				public function get_quantity() {
					return 1;
				}
			};
		};
		$order = new WC_Order();
		$order->set_id( 78 );
		$order->set_items( array( $line( 5 ), $line( 6 ) ) );
		$order->set_cart_hash( 'cart-hash' );
		$wc_get_order_mock_return    = $order;
		$wc_cart_mock                = $this->cart_mock();
		$wc_cart_mock->cart_contents = array(
			'key1' => array(
				'product_id'              => 5,
				Found_From::CART_ITEM_KEY => 'term:45',
			),
			'key2' => array( 'product_id' => 6 ),
		);

		try {
			( new Universal() )->order_process( 78 );
			$props = $this->queued_pixel_props( Pixel_Builder::CH_PIXEL_URL );
		} finally {
			$wc_cart_mock = null;
			remove_all_filters( 'woocommerce_analytics_clickhouse_enabled' );
			unset( $_COOKIE['tk_ai'] );
			$this->reset_pixel_batch_queue();
		}

		$this->assertSame( array( 'term:45', '' ), array_column( $props, 'found_from' ) );
	}

	/**
	 * Adding to the cart, or raising a quantity on the cart page, sends the page stored on the cart item.
	 */
	public function test_add_to_cart_events_send_the_cart_items_found_from_page(): void {
		global $wc_cart_mock;
		$_COOKIE['tk_ai'] = 'test-visitor-id-1234567890ab';
		add_filter( 'woocommerce_analytics_clickhouse_enabled', '__return_true' );
		$this->reset_pixel_batch_queue();
		$wc_cart_mock                = $this->cart_mock();
		$wc_cart_mock->cart_contents = array(
			'key1' => array(
				'product_id'               => 5,
				Found_From::CART_ITEM_KEY => 'shop',
			),
			'key2' => array( 'product_id' => 6 ),
		);

		try {
			( new Universal() )->capture_add_to_cart( 'key1', 5, 1, 0, array(), array() );
			( new Universal() )->capture_add_to_cart( 'key2', 6, 1, 0, array(), array() );
			( new Universal() )->capture_cart_quantity_update( 'key1', 3, 2, $wc_cart_mock );
			$props = $this->queued_pixel_props( Pixel_Builder::CH_PIXEL_URL );
		} finally {
			$wc_cart_mock = null;
			remove_all_filters( 'woocommerce_analytics_clickhouse_enabled' );
			unset( $_COOKIE['tk_ai'] );
			$this->reset_pixel_batch_queue();
		}

		$this->assertSame( array( 'woocommerceanalytics_add_to_cart' ), array_unique( array_column( $props, '_en' ) ) );
		$this->assertSame( array( 'shop', '', 'shop' ), array_column( $props, 'found_from' ) );
	}

	/**
	 * Through the tracker's own hooks, a new cart item stores the page and the add to cart event sends it, while an
	 * item already in the cart without one keeps none, so its add and its purchase agree.
	 */
	public function test_add_to_cart_hooks_store_the_page_on_new_items_only(): void {
		global $wc_cart_mock;
		$wc_cart_mock                = $this->cart_mock();
		$wc_cart_mock->cart_contents = array( 'old' => array( 'product_id' => 6 ) );
		$_COOKIE['tk_ai']            = 'test-visitor-id-1234567890ab';
		$_SERVER['HTTP_REFERER']     = home_url( '/shop/' );
		$hash                        = ( new \ReflectionClass( Found_From::class ) )->getMethod( 'hash' );
		$hash->setAccessible( true );
		$_COOKIE[ Found_From::RECENT_PAGES_COOKIE ] = $hash->invoke( null, Page_Name::site() . ' ' . home_url( '/shop/' ) ) . '~shop~front';
		add_filter( 'woocommerce_analytics_clickhouse_enabled', '__return_true' );
		$this->reset_pixel_batch_queue();

		try {
			$this->with_tracker_hooks(
				static function () use ( $wc_cart_mock ) {
					// As WC_Cart::add_to_cart() and the Store API add a new item.
					$wc_cart_mock->cart_contents['key1'] = apply_filters( 'woocommerce_add_cart_item', array( 'product_id' => 5 ), 'key1' );
					do_action( 'woocommerce_add_to_cart', 'key1', 5, 1, 0, array(), array() );

					// As WC_Cart::add_to_cart() adds to an item already in the cart: no woocommerce_add_cart_item.
					do_action( 'woocommerce_add_to_cart', 'old', 6, 1, 0, array(), array() );
				}
			);
			$props = $this->queued_pixel_props( Pixel_Builder::CH_PIXEL_URL );
			$items = $wc_cart_mock->cart_contents;
		} finally {
			$wc_cart_mock = null;
			remove_all_filters( 'woocommerce_analytics_clickhouse_enabled' );
			unset( $_COOKIE['tk_ai'], $_COOKIE[ Found_From::RECENT_PAGES_COOKIE ], $_SERVER['HTTP_REFERER'] );
			$this->reset_pixel_batch_queue();
		}

		$this->assertSame( 'shop', $items['key1'][ Found_From::CART_ITEM_KEY ] );
		$this->assertArrayNotHasKey( Found_From::CART_ITEM_KEY, $items['old'] );
		$this->assertSame( array( 'shop', '' ), array_column( $props, 'found_from' ) );
	}

	/**
	 * Run a callback with the tracker's hooks registered. BaseTestCase restores the hooks after each test.
	 *
	 * @param callable $callback Callback.
	 */
	private function with_tracker_hooks( callable $callback ): void {
		// Cached cart and checkout scans, so registering the hooks does not look the pages up.
		$transients = array(
			'jetpack_woocommerce_analytics_cart_checkout_content_sources' => array(
				'cart_content_source'     => '<!-- wp:woocommerce/cart /-->',
				'checkout_content_source' => '<!-- wp:woocommerce/checkout /-->',
			),
			'jetpack_woocommerce_analytics_additional_blocks_on_cart_page' => array(),
			'jetpack_woocommerce_analytics_additional_blocks_on_checkout_page' => array(),
		);
		foreach ( $transients as $name => $value ) {
			set_transient( $name, $value );
		}

		try {
			( new Universal() )->init_hooks();
			$callback();
		} finally {
			array_map( 'delete_transient', array_keys( $transients ) );
		}
	}

	/**
	 * A cart mock whose totals all read as zero.
	 *
	 * @return object
	 */
	private function cart_mock(): object {
		return new class() {
			/**
			 * Cart items, by key.
			 *
			 * @var array
			 */
			public $cart_contents = array();

			/**
			 * Cart items.
			 *
			 * @return array
			 */
			public function get_cart() {
				return $this->cart_contents;
			}

			/**
			 * Cart hash.
			 *
			 * @return string
			 */
			public function get_cart_hash() {
				return 'cart-hash';
			}

			/**
			 * Totals the event properties read, all zero.
			 *
			 * @param string $name      Method name.
			 * @param array  $arguments Arguments.
			 * @return int
			 */
			public function __call( $name, $arguments ) { // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable
				return 0;
			}
		};
	}

	/**
	 * Without a visitor id no event goes out, so the order gets no reference.
	 */
	public function test_order_process_writes_no_reference_when_no_event_is_sent(): void {
		$this->reset_pixel_batch_queue();
		$order = $this->two_item_order();

		( new Universal() )->order_process( 77 );

		$this->assertSame( array(), $this->get_pixel_batch_queue() );
		$this->assertSame( '', $order->get_meta( Order_Reference::META_KEY ) );
		$this->assertSame( 0, $order->meta_saves );
	}

	/**
	 * Under proxy tracking a checkout without `tk_ai` has an IP-hash visitor id, but still sends no event and writes no reference.
	 */
	public function test_order_process_writes_no_reference_without_cookie_under_proxy_tracking(): void {
		$this->reset_pixel_batch_queue();
		add_filter( 'woocommerce_analytics_experimental_proxy_tracking_enabled', '__return_true' );
		$server                 = $_SERVER;
		$_SERVER['REMOTE_ADDR'] = '8.8.8.8';
		$order                  = $this->two_item_order();

		try {
			( new Universal() )->order_process( 77 );
		} finally {
			$_SERVER = $server;
			remove_filter( 'woocommerce_analytics_experimental_proxy_tracking_enabled', '__return_true' );
		}

		$this->assertSame( array(), $this->get_pixel_batch_queue() );
		$this->assertSame( '', $order->get_meta( Order_Reference::META_KEY ) );
		$this->assertSame( 0, $order->meta_saves );
	}

	/**
	 * A shopper who denied statistics gets no event and no reference on their order.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_order_process_writes_no_reference_without_consent(): void {
		require_once __DIR__ . '/mocks/wp-has-consent-function.php';
		$_COOKIE['tk_ai'] = 'test-visitor-id-1234567890ab';
		$order            = $this->two_item_order();

		( new Universal() )->order_process( 77 );

		$this->assertSame( array(), $this->get_pixel_batch_queue() );
		$this->assertSame( '', $order->get_meta( Order_Reference::META_KEY ) );
	}

	/**
	 * Each cart event names the entry point that changed the cart. A separate process per row,
	 * because REST_REQUEST cannot be undefined once a row defines it.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @dataProvider provide_cart_trigger_requests
	 *
	 * @param string      $method     Request method.
	 * @param array       $get        Query args.
	 * @param string|null $rest_route REST route, or null for a non-REST request.
	 * @param bool        $ajax       Whether the request is an AJAX request.
	 * @param string      $expected   Expected `cart_trigger`.
	 * @param string|null $expected_removal Expected `cart_trigger` on removals, when it differs.
	 */
	public function test_cart_events_carry_the_trigger( string $method, array $get, ?string $rest_route, bool $ajax, string $expected, ?string $expected_removal = null ): void {
		$_COOKIE['tk_ai']          = 'test-visitor-id-1234567890ab';
		$_SERVER['REQUEST_METHOD'] = $method;
		$_GET                      = $get;
		if ( null !== $rest_route ) {
			define( 'REST_REQUEST', true );
			$GLOBALS['wp']->query_vars['rest_route'] = $rest_route;
		}
		if ( $ajax ) {
			add_filter( 'wp_doing_ajax', '__return_true' );
		}
		$this->reset_pixel_batch_queue();

		$cart                        = new \stdClass();
		$cart->cart_contents         = array( 'key' => array( 'product_id' => 5 ) );
		$cart->removed_cart_contents = array(
			'gone' => array(
				'product_id' => 6,
				'quantity'   => 1,
			),
		);

		$universal = new Universal();
		$universal->capture_add_to_cart( 'key', 5, 1, 0, array(), array() );
		$universal->capture_remove_from_cart( 'gone', $cart );
		$universal->capture_cart_quantity_update( 'key', 1, 3, $cart );
		$universal->capture_cart_quantity_update( 'key', 4, 1, $cart );
		$props = $this->queued_pixel_props();

		$this->assertSame(
			array(
				'woocommerceanalytics_add_to_cart',
				'woocommerceanalytics_remove_from_cart',
				'woocommerceanalytics_remove_from_cart',
				'woocommerceanalytics_add_to_cart',
			),
			array_column( $props, '_en' )
		);
		$expected_removal = $expected_removal ?? $expected;
		$this->assertSame( array( $expected, $expected_removal, $expected_removal, $expected ), array_column( $props, 'cart_trigger' ) );
	}

	/**
	 * Request shapes for test_cart_events_carry_the_trigger().
	 *
	 * @return array[]
	 */
	public function provide_cart_trigger_requests(): array {
		return array(
			'add-to-cart link'        => array( 'GET', array( 'add-to-cart' => '5' ), null, false, 'link', 'other' ),
			'add-to-cart link (HEAD)' => array( 'HEAD', array( 'add-to-cart' => '5' ), null, false, 'link', 'other' ),
			'classic cart remove'     => array( 'GET', array( 'remove_item' => 'gone' ), null, false, 'other' ),
			'remove URL with add-to-cart' => array(
				'GET',
				array(
					'remove_item' => 'gone',
					'add-to-cart' => '5',
				),
				null,
				false,
				'link',
				'other',
			),
			'add-to-cart form'        => array( 'POST', array(), null, false, 'form' ),
			'wc-ajax add to cart'     => array( 'POST', array( 'wc-ajax' => 'add_to_cart' ), null, true, 'ajax' ),
			'Store API add item'      => array( 'POST', array(), '/wc/store/v1/cart/add-item', false, 'store_api' ),
			'Store API batch'         => array( 'POST', array(), '/wc/store/v1/batch', false, 'store_api' ),
			'other REST route'        => array( 'POST', array(), '/wc/v3/orders', false, 'other' ),
			'GET without a cart link' => array( 'GET', array(), null, false, 'other' ),
		);
	}

	/**
	 * Reset the WC_Analytics_Tracking::$pixel_batch_queue static so each
	 * test starts from a known-empty state, along with the cached visitor id.
	 */
	private function reset_pixel_batch_queue(): void {
		$reflection = new \ReflectionClass( WC_Analytics_Tracking::class );
		$queue      = $reflection->getProperty( 'pixel_batch_queue' );
		$queue->setAccessible( true );
		$queue->setValue( null, array() );

		$visitor = $reflection->getProperty( 'cached_visitor_id' );
		$visitor->setAccessible( true );
		$visitor->setValue( null, null );

		$ip = $reflection->getProperty( 'cached_ip' );
		$ip->setAccessible( true );
		$ip->setValue( null, null );
	}

	/**
	 * Read WC_Analytics_Tracking::$pixel_batch_queue via reflection to
	 * verify whether a pixel was queued.
	 *
	 * @return array
	 */
	private function get_pixel_batch_queue(): array {
		$reflection = new \ReflectionClass( WC_Analytics_Tracking::class );
		$property   = $reflection->getProperty( 'pixel_batch_queue' );
		$property->setAccessible( true );
		return $property->getValue();
	}

	/**
	 * Run Universal's woocommerce_add_to_cart callbacks in hook order, with nothing else in between.
	 *
	 * @param Universal $universal     The instance under test.
	 * @param string    $cart_item_key Cart item key.
	 * @param int       $product_id    Product id.
	 */
	private function add_to_cart( Universal $universal, string $cart_item_key, int $product_id ): void {
		$universal->claim_add_to_cart_skip( $cart_item_key );
		$universal->capture_add_to_cart( $cart_item_key, $product_id, 1, 0, array(), array() );
	}

	/**
	 * Product ids of the queued add_to_cart pixels, in the order they were recorded.
	 *
	 * @return string[]
	 */
	private function get_queued_add_to_cart_product_ids(): array {
		$add_to_cart = array_filter(
			$this->queued_pixel_props(),
			static function ( $props ) {
				return 'woocommerceanalytics_add_to_cart' === ( $props['_en'] ?? '' );
			}
		);
		return array_values( array_column( $add_to_cart, 'pi' ) );
	}
}
