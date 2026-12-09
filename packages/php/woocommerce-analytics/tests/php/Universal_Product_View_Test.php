<?php
/**
 * Tests for the product_view event in the Universal class.
 *
 * @package automattic/woocommerce-analytics
 */

namespace Automattic\Woocommerce_Analytics;

use Automattic\WooCommerce\Internal\ComingSoon\ComingSoonRequestHandler;
use WC_Product;
use WorDBless\BaseTestCase;

/**
 * Tests for the product_view event in the Universal class.
 */
class Universal_Product_View_Test extends BaseTestCase {

	/**
	 * Product ID of the single product page under test.
	 */
	const MAIN_PRODUCT_ID = 10;

	/**
	 * Universal with enqueue_event() recording its calls.
	 *
	 * @var Universal
	 */
	private $universal;

	/**
	 * Set up a single product page for MAIN_PRODUCT_ID.
	 */
	public function set_up(): void {
		parent::set_up();
		global $wc_is_product, $wp_query;
		$wc_is_product = true;

		$wp_query                    = new \WP_Query();
		$wp_query->queried_object    = (object) array( 'ID' => self::MAIN_PRODUCT_ID );
		$wp_query->queried_object_id = self::MAIN_PRODUCT_ID;

		$this->universal = new class() extends Universal {
			/**
			 * Calls to enqueue_event(), as array( event name, product ID ).
			 *
			 * @var array
			 */
			public $queued = array();

			/**
			 * Record the event instead of queueing it.
			 *
			 * @param string   $event_name Event name.
			 * @param array    $properties Event properties.
			 * @param int|null $product_id Product ID.
			 */
			public function enqueue_event( $event_name, $properties = array(), $product_id = null ) {
				$this->queued[] = array( $event_name, $product_id );
			}

			/**
			 * Skip the cart and checkout page lookup, which needs WooCommerce.
			 */
			public function find_cart_checkout_content_sources() {}
		};
	}

	/**
	 * Reset the page globals.
	 */
	public function tear_down(): void {
		global $wc_is_product, $product, $wp_query;
		$wc_is_product = false;
		$product       = null;
		$wp_query      = new \WP_Query();
		parent::tear_down();
	}

	/**
	 * @testdox Registers the footer fallback before the event queue is printed.
	 */
	public function test_footer_fallback_runs_before_queue_is_printed(): void {
		$this->universal->init_hooks();

		$fallback_priority = has_action( 'wp_footer', array( $this->universal, 'capture_product_page_view' ) );

		$this->assertIsInt( $fallback_priority );
		$this->assertLessThan( has_action( 'wp_footer', array( $this->universal, 'inject_analytics_data' ) ), $fallback_priority );
	}

	/**
	 * @testdox Queues product_view for the page's product when the template never ran the single product hook.
	 */
	public function test_footer_queues_product_view_when_template_skips_hook(): void {
		$this->universal->capture_product_page_view();

		$this->assertSame( array( array( 'product_view', self::MAIN_PRODUCT_ID ) ), $this->universal->queued );
	}

	/**
	 * @testdox Queues one product_view when the template ran the single product hook for the page's product.
	 */
	public function test_footer_does_not_duplicate_product_view_from_hook(): void {
		global $product;
		$product = new WC_Product( self::MAIN_PRODUCT_ID );

		$this->universal->capture_product_view();
		$this->universal->capture_product_page_view();

		$this->assertSame( array( array( 'product_view', self::MAIN_PRODUCT_ID ) ), $this->universal->queued );
	}

	/**
	 * @testdox Queues the page's product, not the global product a related products loop left behind.
	 */
	public function test_footer_uses_queried_product_not_global_product(): void {
		global $product;
		$product = new WC_Product( 42 );

		$this->universal->capture_product_page_view();

		$this->assertSame( array( array( 'product_view', self::MAIN_PRODUCT_ID ) ), $this->universal->queued );
	}

	/**
	 * @testdox Still queues the page's product when the hook ran only for another product.
	 */
	public function test_footer_queues_main_product_when_hook_ran_for_another_product(): void {
		global $product;
		$product = new WC_Product( 42 );

		$this->universal->capture_product_view();
		$this->universal->capture_product_page_view();

		$this->assertSame(
			array(
				array( 'product_view', 42 ),
				array( 'product_view', self::MAIN_PRODUCT_ID ),
			),
			$this->universal->queued
		);
	}

	/**
	 * @testdox Queues nothing from the footer outside a single product page.
	 */
	public function test_footer_queues_nothing_off_product_pages(): void {
		global $wc_is_product;
		$wc_is_product = false;

		$this->universal->capture_product_page_view();

		$this->assertSame( array(), $this->universal->queued );
	}

	/**
	 * @testdox Queues nothing from the footer when WooCommerce shows the coming soon page instead of the product.
	 */
	public function test_footer_queues_nothing_when_coming_soon_page_is_shown(): void {
		require_once __DIR__ . '/mocks/class-coming-soon-request-handler.php';
		update_option( 'woocommerce_coming_soon', 'yes' );
		ComingSoonRequestHandler::$showing = true;

		$this->universal->capture_product_page_view();

		ComingSoonRequestHandler::$showing = false;
		delete_option( 'woocommerce_coming_soon' );
		$this->assertSame( array(), $this->universal->queued );
	}

	/**
	 * @testdox Queues product_view in coming soon mode for a visitor WooCommerce shows the product to, such as an admin or a private link holder.
	 */
	public function test_footer_queues_product_view_when_coming_soon_lets_visitor_see_product(): void {
		require_once __DIR__ . '/mocks/class-coming-soon-request-handler.php';
		update_option( 'woocommerce_coming_soon', 'yes' );

		$this->universal->capture_product_page_view();

		delete_option( 'woocommerce_coming_soon' );
		$this->assertSame( array( array( 'product_view', self::MAIN_PRODUCT_ID ) ), $this->universal->queued );
	}

	/**
	 * @testdox Queues nothing from the footer in coming soon mode on WooCommerce without the per-request coming soon check.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_footer_queues_nothing_in_coming_soon_mode_on_older_woocommerce(): void {
		update_option( 'woocommerce_coming_soon', 'yes' );

		$this->universal->capture_product_page_view();

		// An isolated test serializes itself on failure, and an anonymous class cannot be serialized.
		$queued          = $this->universal->queued;
		$this->universal = null;
		$this->assertFalse( class_exists( ComingSoonRequestHandler::class ) );
		$this->assertSame( array(), $queued );
	}

	/**
	 * @testdox Queues nothing from the footer for a password-protected product, like the classic template.
	 */
	public function test_footer_queues_nothing_for_password_protected_product(): void {
		global $wp_query;
		$protected_id = wp_insert_post(
			array(
				'post_type'     => 'post',
				'post_status'   => 'publish',
				'post_title'    => 'Protected',
				'post_password' => 'secret',
			)
		);
		$wp_query->queried_object    = get_post( $protected_id );
		$wp_query->queried_object_id = $protected_id;

		$this->universal->capture_product_page_view();

		$this->assertSame( array(), $this->universal->queued );
	}
}
