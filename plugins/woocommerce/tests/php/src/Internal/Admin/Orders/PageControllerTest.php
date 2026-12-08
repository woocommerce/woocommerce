<?php

namespace Automattic\WooCommerce\Tests\Internal\Admin\Orders {

	use Automattic\WooCommerce\Internal\Admin\Orders\PageController;
	use Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore;
	use Automattic\WooCommerce\RestApi\UnitTests\HPOSToggleTrait;
	use Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper;
	use Automattic\WooCommerce\Utilities\OrderUtil;

	/**
	 * Tests related to the HPOS orders admin pages controller.
	 */
	class PageControllerTest extends \WC_Unit_Test_Case {
		use HPOSToggleTrait;

		/**
		 * Previous HPOS state.
		 *
		 * @var bool
		 */
		private static bool $hpos_prev_state;

		/**
		 * @var int ID of test admin user.
		 */
		private $user_admin;

		/**
		 * Set up class fixtures.
		 */
		public static function setUpBeforeClass(): void {
			parent::setUpBeforeClass();

			self::$hpos_prev_state = OrderUtil::custom_orders_table_usage_is_enabled();
			OrderHelper::create_order_custom_table_if_not_exist();

			// Only around the storage switch: a hook added here stays for the whole run when this class runs first.
			add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
			if ( self::$hpos_prev_state ) {
				OrderHelper::toggle_cot_feature_and_usage( false );
			}
			remove_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		}

		/**
		 * Tear down class fixtures.
		 */
		public static function tearDownAfterClass(): void {
			// The tests switch storage inside a transaction, so the rolled back option value stays in
			// the object cache. Flush it first, or update_option() compares against the cached value
			// and skips the write, then restore unconditionally.
			wp_cache_flush();
			add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
			OrderHelper::toggle_cot_feature_and_usage( self::$hpos_prev_state );
			remove_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );

			parent::tearDownAfterClass();
		}

		/**
		 * Set up before each test.
		 *
		 * @return void
		 */
		public function setUp(): void {
			parent::setUp();
			$this->toggle_cot_feature_and_usage( false );

			$this->user_admin = $this->factory->user->create( array( 'role' => 'administrator' ) );
			wp_set_current_user( $this->user_admin );

			global $mock_filter_input;
			$mock_filter_input = false;
		}

		/**
		 * @testDox Basic order screen detection works.
		 */
		public function test_is_order_screen_any() {
			set_current_screen();

			$controller = new PageController();
			$screen     = get_current_screen();

			$screen->post_type = 'shop_order';
			$this->assertTrue( $controller->is_order_screen() );

			$screen->post_type = 'post';
			$this->assertFalse( $controller->is_order_screen() );

			$this->toggle_cot_feature_and_usage( true );
			global $pagenow, $plugin_page;

			$controller  = new PageController();
			$pagenow     = 'admin.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			$plugin_page = 'wc-orders'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			$controller->setup();
			$this->assertTrue( $controller->is_order_screen() );

			$controller = new PageController();
			$pagenow    = 'edit.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			$controller->setup();
			$this->assertFalse( $controller->is_order_screen() );
		}

		/**
		 * @testDox Order list table screen detection works.
		 */
		public function test_is_order_screen_list() {
			set_current_screen();

			$controller = new PageController();
			$screen     = get_current_screen();

			$screen->post_type = 'shop_order';
			$screen->base      = 'edit';
			$this->assertTrue( $controller->is_order_screen( 'shop_order', 'list' ) );

			$screen->base = 'post';
			$this->assertFalse( $controller->is_order_screen( 'shop_order', 'list' ) );

			$this->toggle_cot_feature_and_usage( true );
			global $pagenow, $plugin_page;

			$controller     = new PageController();
			$pagenow        = 'admin.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			$plugin_page    = 'wc-orders'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			$_GET['action'] = '';
			$controller->setup();
			$this->assertTrue( $controller->is_order_screen( 'shop_order', 'list' ) );

			$controller     = new PageController();
			$_GET['action'] = 'edit';
			$controller->setup();
			$this->assertFalse( $controller->is_order_screen( 'shop_order', 'list' ) );
		}

		/**
		 * @testDox Edit Order screen detection works.
		 */
		public function test_is_order_screen_edit() {
			global $mock_filter_input, $mock_return;
			$mock_filter_input = true;
			set_current_screen();

			$controller = new PageController();
			$screen     = get_current_screen();

			$screen->post_type = 'shop_order';
			$screen->base      = 'post';
			$mock_return       = 123;
			$this->assertTrue( $controller->is_order_screen( 'shop_order', 'edit' ) );

			$mock_filter_input = false;
			$this->assertFalse( $controller->is_order_screen( 'shop_order', 'edit' ) );

			$this->toggle_cot_feature_and_usage( true );
			global $pagenow, $plugin_page;

			$controller     = new PageController();
			$pagenow        = 'admin.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			$plugin_page    = 'wc-orders'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			$_GET['action'] = 'edit';
			$controller->setup();
			$this->assertTrue( $controller->is_order_screen( 'shop_order', 'edit' ) );

			$controller     = new PageController();
			$_GET['action'] = 'new';
			$controller->setup();
			$this->assertFalse( $controller->is_order_screen( 'shop_order', 'edit' ) );
		}

		/**
		 * @testDox Add New Order screen detection works.
		 */
		public function test_is_order_screen_new() {
			set_current_screen();

			$controller = new PageController();
			$screen     = get_current_screen();

			$screen->post_type = 'shop_order';
			$screen->base      = 'post';
			$screen->action    = 'add';
			$this->assertTrue( $controller->is_order_screen( 'shop_order', 'new' ) );

			$screen->action = '';
			$this->assertFalse( $controller->is_order_screen( 'shop_order', 'new' ) );

			$this->toggle_cot_feature_and_usage( true );
			global $pagenow, $plugin_page;

			$controller     = new PageController();
			$pagenow        = 'admin.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			$plugin_page    = 'wc-orders'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			$_GET['action'] = 'new';
			$controller->setup();
			$this->assertTrue( $controller->is_order_screen( 'shop_order', 'new' ) );

			$controller     = new PageController();
			$_GET['action'] = 'edit';
			$controller->setup();
			$this->assertFalse( $controller->is_order_screen( 'shop_order', 'new' ) );
		}

		/**
		 * @testDox HPOS admin creation persists the store tax-mode setting on the order.
		 * @dataProvider provide_store_tax_modes
		 *
		 * @param string $tax_mode Store tax-mode setting.
		 * @param bool   $expected Expected order tax mode.
		 */
		public function test_new_order_persists_prices_include_tax_setting( string $tax_mode, bool $expected ): void {
			global $pagenow, $plugin_page, $theorder, $wpdb;

			$had_pagenow       = array_key_exists( 'pagenow', $GLOBALS );
			$had_plugin_page   = array_key_exists( 'plugin_page', $GLOBALS );
			$had_theorder      = array_key_exists( 'theorder', $GLOBALS );
			$previous_pagenow  = $pagenow ?? null;
			$previous_page     = $plugin_page ?? null;
			$previous_theorder = $theorder ?? null;
			$previous_get      = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$previous_tax_mode = get_option( 'woocommerce_prices_include_tax' );
			$previous_calc_tax = get_option( 'woocommerce_calc_taxes' );
			$previous_currency = get_option( 'woocommerce_currency' );
			$order_id          = 0;

			try {
				$this->toggle_cot_feature_and_usage( true );
				update_option( 'woocommerce_calc_taxes', 'yes' );
				update_option( 'woocommerce_prices_include_tax', $tax_mode );
				update_option( 'woocommerce_currency', 'EUR' );
				set_current_screen();

				$pagenow        = 'admin.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				$plugin_page    = 'wc-orders'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				$_GET['action'] = 'new';

				$controller = new PageController();
				$controller->setup();
				$controller->handle_load_page_action();

				$order_id = $theorder->get_id();

				$stored_tax_mode = $wpdb->get_var(
					$wpdb->prepare(
						'SELECT prices_include_tax FROM ' . OrdersTableDataStore::get_operational_data_table_name() . ' WHERE order_id = %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
						$order_id
					)
				);
				$this->assertSame( $expected ? '1' : '0', $stored_tax_mode, 'The HPOS operational table should contain the creation-time tax mode.' );

				update_option( 'woocommerce_prices_include_tax', 'yes' === $tax_mode ? 'no' : 'yes' );
				update_option( 'woocommerce_currency', 'USD' );
				wp_cache_flush();

				$read_order = wc_get_order( $order_id );

				$this->assertSame(
					$expected,
					$read_order->get_prices_include_tax(),
					'The saved order should keep its creation-time setting after the store setting changes.'
				);
				$this->assertSame( 'EUR', $read_order->get_currency(), 'The saved order should keep its creation-time currency.' );
				$this->assertSame( 'admin', $read_order->get_created_via() );
				$this->assertSame( 'auto-draft', $read_order->get_status() );
			} finally {
				if ( $order_id ) {
					$created_order = wc_get_order( $order_id );
					if ( $created_order ) {
						$created_order->delete( true );
					}
				}

				update_option( 'woocommerce_prices_include_tax', $previous_tax_mode );
				update_option( 'woocommerce_calc_taxes', $previous_calc_tax );
				update_option( 'woocommerce_currency', $previous_currency );

				if ( $had_pagenow ) {
					$pagenow = $previous_pagenow; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				} else {
					unset( $GLOBALS['pagenow'] );
				}
				if ( $had_plugin_page ) {
					$plugin_page = $previous_page; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				} else {
					unset( $GLOBALS['plugin_page'] );
				}
				if ( $had_theorder ) {
					$theorder = $previous_theorder;
				} else {
					unset( $GLOBALS['theorder'] );
				}
				$_GET = $previous_get; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			}
		}

		/**
		 * Provides store tax modes.
		 *
		 * @return array<string, array{string, bool}>
		 */
		public static function provide_store_tax_modes(): array {
			return array(
				'prices entered inclusive of tax' => array( 'yes', true ),
				'prices entered exclusive of tax' => array( 'no', false ),
			);
		}

		/**
		 * @testDox Setup returns HTTP 403 with an error message for users without order capabilities.
		 */
		public function test_setup_returns_403_for_user_without_order_capabilities(): void {
			global $pagenow, $plugin_page;

			$had_pagenow     = isset( $GLOBALS['pagenow'] );
			$previous_pagenow = $had_pagenow ? $pagenow : null;
			$had_plugin_page = isset( $GLOBALS['plugin_page'] );
			$previous_page   = $had_plugin_page ? $plugin_page : null;

			$this->toggle_cot_feature_and_usage( true );

			$customer_id = $this->factory->user->create( array( 'role' => 'customer' ) );
			wp_set_current_user( $customer_id );

			$pagenow     = 'admin.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			$plugin_page = 'wc-orders'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

			$captured_message = '';
			$captured_args    = array();
			$die_handler      = static function () use ( &$captured_message, &$captured_args ) {
				return static function ( $message, $title = '', $args = array() ) use ( &$captured_message, &$captured_args ) {
					$captured_message = $message;
					$captured_args    = is_array( $args ) ? $args : array();
					throw new \WPDieException( $message );
				};
			};
			add_filter( 'wp_die_handler', $die_handler );

			$caught = false;

			try {
				$controller = new PageController();
				$controller->setup();
			} catch ( \WPDieException $e ) {
				$caught = true;
			} finally {
				remove_filter( 'wp_die_handler', $die_handler );
				wp_set_current_user( $this->user_admin );

				if ( $had_pagenow ) {
					$pagenow = $previous_pagenow; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				} else {
					unset( $GLOBALS['pagenow'] );
				}
				if ( $had_plugin_page ) {
					$plugin_page = $previous_page; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				} else {
					unset( $GLOBALS['plugin_page'] );
				}
			}

			$this->assertTrue( $caught, 'Expected WPDieException was not thrown.' );
			$this->assertSame( 403, $captured_args['response'] ?? null );
			$this->assertStringContainsString( 'Sorry, you are not allowed to access this page.', $captured_message );
		}
	}
}

/**
 * Mocks for global functions used in PageController
 */
namespace Automattic\WooCommerce\Internal\Admin\Orders {
	/**
	 * The filter_input function will return NULL if we change the $_GET or $_POST variables at runtime, so we
	 * need to override it in PageController's namespace when we want it to return a specific value for testing.
	 *
	 * @return mixed
	 */
	function filter_input() {
		global $mock_filter_input, $mock_return;

		if ( true === $mock_filter_input ) {
			return $mock_return;
		} else {
			return call_user_func_array( '\filter_input', func_get_args() );
		}
	}
}
