<?php

declare( strict_types = 1 );
namespace Automattic\WooCommerce\Tests\Internal\StockNotifications;

use Automattic\Jetpack\Constants;
use Automattic\WooCommerce\Internal\Features\FeaturesController;
use Automattic\WooCommerce\Internal\StockNotifications\AsyncTasks\JobManager;
use Automattic\WooCommerce\Internal\StockNotifications\Config;
use Automattic\WooCommerce\Internal\StockNotifications\DataRetentionController;
use Automattic\WooCommerce\Internal\StockNotifications\Enums\NotificationStatus;
use Automattic\WooCommerce\Internal\StockNotifications\Notification;
use Automattic\WooCommerce\Internal\StockNotifications\NotificationQuery;
use Automattic\WooCommerce\Internal\StockNotifications\StockNotifications;

/**
 * StockNotifications controller tests.
 */
class StockNotificationsTests extends \WC_Unit_Test_Case {
	use StockNotificationsFeatureTrait;

	/**
	 * Database version to restore after a test that changes it.
	 *
	 * @var string|null
	 */
	private ?string $original_db_version = null;

	/**
	 * Set up before each test.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->enable_stock_notifications_feature();
	}

	/**
	 * Clean up after tests.
	 */
	public function tearDown(): void {
		if ( null !== $this->original_db_version ) {
			update_option( 'woocommerce_db_version', $this->original_db_version );
			$this->original_db_version = null;
		}
		wc_get_container()->get( DataRetentionController::class )->clear_daily_task();
		delete_option( 'woocommerce_customer_stock_notifications_unverified_deletions_days_threshold' );
		delete_option( 'woocommerce_queue_flush_rewrite_rules' );
		$this->restore_stock_notifications_feature_option();
		parent::tearDown();
	}

	/**
	 * Fire the feature-changed action the way FeaturesController does.
	 *
	 * @param bool   $enabled    Whether the feature is now enabled.
	 * @param string $feature_id The feature that changed.
	 */
	private function fire_feature_changed( bool $enabled, string $feature_id = StockNotifications::FEATURE_NAME ): void {
		do_action( FeaturesController::FEATURE_ENABLED_CHANGED_ACTION, $feature_id, $enabled );
	}

	/**
	 * @testdox Enabling the feature schedules the daily data retention task.
	 */
	public function test_enabling_the_feature_schedules_the_daily_task(): void {
		update_option( 'woocommerce_customer_stock_notifications_unverified_deletions_days_threshold', 30 );
		wc_get_container()->get( DataRetentionController::class )->clear_daily_task();
		$this->assertFalse( wp_get_schedule( DataRetentionController::DAILY_TASK_HOOK ) );

		$this->fire_feature_changed( true );

		$this->assertSame( 'daily', wp_get_schedule( DataRetentionController::DAILY_TASK_HOOK ) );
	}

	/**
	 * @testdox Disabling the feature clears the daily data retention task.
	 */
	public function test_disabling_the_feature_clears_the_daily_task(): void {
		update_option( 'woocommerce_customer_stock_notifications_unverified_deletions_days_threshold', 30 );
		$this->fire_feature_changed( true );
		$this->assertSame( 'daily', wp_get_schedule( DataRetentionController::DAILY_TASK_HOOK ) );

		$this->fire_feature_changed( false );

		$this->assertFalse( wp_get_schedule( DataRetentionController::DAILY_TASK_HOOK ) );
	}

	/**
	 * @testdox Toggling the feature queues a rewrite rules flush for the My Account endpoint.
	 */
	public function test_toggling_the_feature_queues_a_rewrite_flush(): void {
		foreach ( array( true, false ) as $enabled ) {
			delete_option( 'woocommerce_queue_flush_rewrite_rules' );

			$this->fire_feature_changed( $enabled );

			$this->assertSame(
				'yes',
				get_option( 'woocommerce_queue_flush_rewrite_rules' ),
				'Toggling the feature should queue a rewrite rules flush.'
			);
		}
	}

	/**
	 * Create an active sign-up for a new in-stock product.
	 *
	 * @return array The batch job args for the product.
	 */
	private function create_active_signup(): array {
		$product = \WC_Helper_Product::create_simple_product();

		$notification = new Notification();
		$notification->set_product_id( $product->get_id() );
		$notification->set_user_email( 'shopper@example.com' );
		$notification->set_status( NotificationStatus::ACTIVE );
		$notification->save();

		return array( 'product_id' => $product->get_id() );
	}

	/**
	 * @testdox Disabling cancels queued batches, leaving sign-ups active; re-enabling queues nothing.
	 */
	public function test_disabling_cancels_batches_and_keeps_signups(): void {
		$args            = $this->create_active_signup();
		$notification_id = NotificationQuery::get_notifications( array( 'product_id' => $args['product_id'] ) )[0];
		WC()->queue()->schedule_single( time() + HOUR_IN_SECONDS, JobManager::AS_JOB_SEND_STOCK_NOTIFICATIONS, $args, JobManager::AS_JOB_GROUP );

		update_option( StockNotifications::ENABLE_OPTION_NAME, 'no' );
		$this->assertNull( WC()->queue()->get_next( JobManager::AS_JOB_SEND_STOCK_NOTIFICATIONS, $args, JobManager::AS_JOB_GROUP ), 'Disabling should cancel the queued batch.' );

		update_option( StockNotifications::ENABLE_OPTION_NAME, 'yes' );
		$this->assertNull( WC()->queue()->get_next( JobManager::AS_JOB_SEND_STOCK_NOTIFICATIONS, $args, JobManager::AS_JOB_GROUP ), 'Re-enabling should not queue a batch.' );
		$this->assertSame( NotificationStatus::ACTIVE, ( new Notification( (int) $notification_id ) )->get_status(), 'The sign-up should stay active.' );
	}

	/**
	 * @testdox New installs turn the feature on, with sign-ups and double opt-in but no login required, whatever the stock management setting.
	 *
	 * @testWith ["yes"]
	 *           ["no"]
	 *
	 * @param string $manage_stock The stock management setting at install time.
	 */
	public function test_new_installs_enable_the_feature_and_signups( string $manage_stock ): void {
		update_option( 'woocommerce_manage_stock', $manage_stock );
		delete_option( StockNotifications::ENABLE_OPTION_NAME );
		delete_option( 'woocommerce_customer_stock_notifications_allow_signups' );
		delete_option( 'woocommerce_customer_stock_notifications_require_double_opt_in' );
		delete_option( 'woocommerce_customer_stock_notifications_require_account' );

		\WC_Install::enable_customer_stock_notifications_signups();

		$this->assertSame( 'yes', get_option( StockNotifications::ENABLE_OPTION_NAME ) );
		$this->assertTrue( StockNotifications::is_enabled_before_init() );
		$this->assertSame( 'yes', get_option( 'woocommerce_customer_stock_notifications_allow_signups' ) );
		$this->assertSame( 'yes', get_option( 'woocommerce_customer_stock_notifications_require_double_opt_in' ) );
		$this->assertFalse( get_option( 'woocommerce_customer_stock_notifications_require_account' ), 'Login must not be required, so guests can sign up.' );
	}

	/**
	 * @testdox New installs keep values a host set before the first admin load.
	 */
	public function test_new_installs_keep_preset_values(): void {
		update_option( StockNotifications::ENABLE_OPTION_NAME, 'no' );
		update_option( 'woocommerce_customer_stock_notifications_allow_signups', 'no' );
		update_option( 'woocommerce_customer_stock_notifications_require_double_opt_in', 'no' );

		\WC_Install::enable_customer_stock_notifications_signups();

		$this->assertSame( 'no', get_option( StockNotifications::ENABLE_OPTION_NAME ) );
		$this->assertSame( 'no', get_option( 'woocommerce_customer_stock_notifications_allow_signups' ) );
		$this->assertSame( 'no', get_option( 'woocommerce_customer_stock_notifications_require_double_opt_in' ) );
	}

	/**
	 * @testdox Double opt-in is required when the option was never saved.
	 */
	public function test_double_opt_in_is_required_when_unset(): void {
		delete_option( 'woocommerce_customer_stock_notifications_require_double_opt_in' );

		$this->assertTrue( Config::requires_double_opt_in() );
	}

	/**
	 * @testdox The Inventory settings filter appends the section and keeps the existing rows and keys.
	 */
	public function test_inventory_settings_are_appended_as_a_section(): void {
		$settings = array( 'manage_stock' => array( 'id' => 'woocommerce_manage_stock' ) );

		$result = ( new StockNotifications() )->add_inventory_settings( $settings );
		$ids    = array_column( $result, 'id' );

		$this->assertSame( $settings['manage_stock'], $result['manage_stock'], 'Existing rows and keys should be kept.' );
		$this->assertSame( array( 'woocommerce_manage_stock', 'product_customer_stock_notifications_options', StockNotifications::ENABLE_OPTION_NAME ), array_slice( $ids, 0, 3 ) );
		$this->assertSame( 'sectionend', end( $result )['type'] );
		$this->assertSame( 'not an array', ( new StockNotifications() )->add_inventory_settings( 'not an array' ) );
	}

	/**
	 * @testdox Changes to unrelated features are ignored.
	 */
	public function test_other_features_are_ignored(): void {
		update_option( 'woocommerce_customer_stock_notifications_unverified_deletions_days_threshold', 30 );
		$this->fire_feature_changed( true );
		delete_option( 'woocommerce_queue_flush_rewrite_rules' );

		$this->fire_feature_changed( false, 'some_other_feature' );

		$this->assertSame( 'daily', wp_get_schedule( DataRetentionController::DAILY_TASK_HOOK ) );
		$this->assertFalse( get_option( 'woocommerce_queue_flush_rewrite_rules' ) );
	}

	/**
	 * @testdox Enabling the feature wires the hooks of container-resolved services.
	 */
	public function test_enabling_the_feature_wires_container_resolved_services(): void {
		$this->init_stock_notifications_services();

		$this->assertArrayHasKey( 'stock-notifications', wc_get_account_menu_items() );
	}

	/**
	 * @testdox The stock notification data store is not registered while the feature is disabled.
	 */
	public function test_maybe_init_services_does_nothing_when_the_feature_is_disabled(): void {
		$controller = wc_get_container()->get( StockNotifications::class );

		// Undo what setUp() wired up, then re-run with the feature off.
		remove_filter( 'woocommerce_data_stores', array( $controller, 'register_data_stores' ) );
		update_option( StockNotifications::ENABLE_OPTION_NAME, 'no' );
		$controller->maybe_init_services();

		$this->expectException( \Exception::class );
		$this->expectExceptionMessage( 'Invalid data store.' );

		new \WC_Data_Store( 'stock_notification' );
	}

	/**
	 * @testdox NotificationQuery returns empty results instead of throwing while the feature is disabled.
	 */
	public function test_notification_query_fails_soft_when_the_feature_is_disabled(): void {
		$controller = wc_get_container()->get( StockNotifications::class );

		remove_filter( 'woocommerce_data_stores', array( $controller, 'register_data_stores' ) );
		update_option( StockNotifications::ENABLE_OPTION_NAME, 'no' );

		$this->assertSame( array(), NotificationQuery::get_notifications( array() ) );
		$this->assertSame( 0, NotificationQuery::count_notifications( array() ) );
		$this->assertFalse( NotificationQuery::product_has_active_notifications( array( 1 ) ) );
		$this->assertFalse( NotificationQuery::notification_exists_by_email( 1, 'shopper@example.com' ) );
		$this->assertFalse( NotificationQuery::notification_exists_by_user_id( 1, 1 ) );
	}

	/**
	 * @testdox register_data_stores re-checks the option, so a hooked callback stays inert once the feature is turned off.
	 */
	public function test_register_data_stores_ignores_a_hooked_callback_once_the_feature_is_disabled(): void {
		$controller = wc_get_container()->get( StockNotifications::class );
		$this->assertNotFalse( has_filter( 'woocommerce_data_stores', array( $controller, 'register_data_stores' ) ) );

		update_option( StockNotifications::ENABLE_OPTION_NAME, 'no' );

		$stores = array( 'product' => 'WC_Product_Data_Store_CPT' );

		$this->assertSame( $stores, $controller->register_data_stores( $stores ) );
	}

	/**
	 * @testdox The alpha constant keeps the data store registered while the option is still unset.
	 */
	public function test_register_data_stores_falls_back_to_the_alpha_constant(): void {
		$controller = wc_get_container()->get( StockNotifications::class );

		delete_option( StockNotifications::ENABLE_OPTION_NAME );
		Constants::set_constant( 'WOOCOMMERCE_BIS_ALPHA_ENABLED', true );
		$this->set_db_version( '11.1.0' );

		$this->assertArrayHasKey( 'stock_notification', $controller->register_data_stores( array() ) );
	}

	/**
	 * @testdox The alpha constant is ignored once the database has been migrated to 11.2.0.
	 */
	public function test_alpha_constant_is_ignored_once_the_database_is_migrated(): void {
		$controller = wc_get_container()->get( StockNotifications::class );

		update_option( StockNotifications::ENABLE_OPTION_NAME, 'no' );
		Constants::set_constant( 'WOOCOMMERCE_BIS_ALPHA_ENABLED', true );
		$this->set_db_version( '11.2.0' );

		$this->assertArrayNotHasKey( 'stock_notification', $controller->register_data_stores( array() ) );

		wc_get_container()->reset_all_resolved();
		wc_get_container()->get( StockNotifications::class )->maybe_init_services();

		$this->assertArrayNotHasKey( 'stock-notifications', wc_get_account_menu_items() );
	}

	/**
	 * @testdox maybe_init_services() wires the services for alpha sites until the database is migrated.
	 */
	public function test_maybe_init_services_honors_the_alpha_constant_until_the_database_is_migrated(): void {
		update_option( StockNotifications::ENABLE_OPTION_NAME, 'no' );
		Constants::set_constant( 'WOOCOMMERCE_BIS_ALPHA_ENABLED', true );
		$this->set_db_version( '11.1.0' );

		wc_get_container()->reset_all_resolved();
		wc_get_container()->get( StockNotifications::class )->maybe_init_services();

		$this->assertArrayHasKey( 'stock-notifications', wc_get_account_menu_items() );
	}

	/**
	 * Set the stored database version for the current test, remembering the original.
	 *
	 * @param string $version Database version to store.
	 */
	private function set_db_version( string $version ): void {
		if ( null === $this->original_db_version ) {
			$this->original_db_version = (string) get_option( 'woocommerce_db_version', '' );
		}
		update_option( 'woocommerce_db_version', $version );
	}

	/**
	 * @testdox init_hooks() is deprecated and forwards to maybe_init_services().
	 */
	public function test_init_hooks_is_deprecated_and_forwards_to_maybe_init_services(): void {
		$this->setExpectedDeprecated( StockNotifications::class . '::init_hooks' );

		wc_get_container()->reset_all_resolved();
		wc_get_container()->get( StockNotifications::class )->init_hooks();

		$this->assertArrayHasKey( 'stock-notifications', wc_get_account_menu_items() );
	}

	/**
	 * @testdox init_hooks() defers to init when called before it, instead of building the feature definitions early.
	 */
	public function test_init_hooks_defers_to_init_when_called_early(): void {
		global $wp_actions;

		$this->setExpectedDeprecated( StockNotifications::class . '::init_hooks' );

		$controller = wc_get_container()->get( StockNotifications::class );
		$init_count = $wp_actions['init'] ?? 0;
		$was_hooked = has_action( 'init', array( $controller, 'maybe_init_services' ) );

		remove_filter( 'woocommerce_data_stores', array( $controller, 'register_data_stores' ) );
		remove_action( 'init', array( $controller, 'maybe_init_services' ), 1 );
		// Pretend init has not fired yet; restored in the finally block.
		unset( $wp_actions['init'] ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		try {
			$controller->init_hooks();

			$this->assertSame( 1, has_action( 'init', array( $controller, 'maybe_init_services' ) ), 'maybe_init_services() should be queued on init at priority 1' );
			$this->assertFalse( has_filter( 'woocommerce_data_stores', array( $controller, 'register_data_stores' ) ), 'Nothing should be wired up before init' );
		} finally {
			$wp_actions['init'] = $init_count; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			if ( false === $was_hooked ) {
				remove_action( 'init', array( $controller, 'maybe_init_services' ), 1 );
			}
		}
	}

	/**
	 * @testdox The stock notification data store becomes available once the feature is enabled.
	 */
	public function test_maybe_init_services_registers_the_data_store_when_the_feature_is_enabled(): void {
		$this->init_stock_notifications_services();

		$store = new \WC_Data_Store( 'stock_notification' );

		$this->assertSame( \Automattic\WooCommerce\Internal\DataStores\StockNotifications\StockNotificationsDataStore::class, $store->get_current_class_name() );
	}

	/**
	 * @testdox Turning the feature on is refused while an older Back In Stock Notifications extension is active.
	 */
	public function test_turning_on_the_feature_is_refused_with_an_older_extension(): void {
		update_option( StockNotifications::ENABLE_OPTION_NAME, 'no' );
		Constants::set_constant( 'WC_BIS_VERSION', '3.3.6' );

		try {
			update_option( StockNotifications::ENABLE_OPTION_NAME, 'yes' );

			$this->assertSame( 'no', get_option( StockNotifications::ENABLE_OPTION_NAME ) );
		} finally {
			Constants::clear_single_constant( 'WC_BIS_VERSION' );
		}
	}

	/**
	 * @testdox Turning the feature on is allowed with no extension or one that moves its sign-ups.
	 *
	 * @testWith [null]
	 *           ["3.4.0"]
	 *
	 * @param string|null $extension_version Active extension version, or null when it's not active.
	 */
	public function test_turning_on_the_feature_is_allowed_without_an_older_extension( ?string $extension_version ): void {
		update_option( StockNotifications::ENABLE_OPTION_NAME, 'no' );
		if ( null !== $extension_version ) {
			Constants::set_constant( 'WC_BIS_VERSION', $extension_version );
		}

		try {
			update_option( StockNotifications::ENABLE_OPTION_NAME, 'yes' );

			$this->assertSame( 'yes', get_option( StockNotifications::ENABLE_OPTION_NAME ) );
		} finally {
			Constants::clear_single_constant( 'WC_BIS_VERSION' );
		}
	}

	/**
	 * @testdox The feature stays paused while an older Back In Stock Notifications extension is active, even when it is on.
	 */
	public function test_feature_is_paused_with_an_older_extension(): void {
		Constants::set_constant( 'WC_BIS_VERSION', '3.3.6' );

		try {
			$this->assertSame( 'yes', get_option( StockNotifications::ENABLE_OPTION_NAME ) );
			$this->assertFalse( StockNotifications::is_enabled_before_init() );

			$this->init_stock_notifications_services();
			$this->assertArrayNotHasKey( 'stock-notifications', wc_get_account_menu_items() );
		} finally {
			Constants::clear_single_constant( 'WC_BIS_VERSION' );
		}
	}

	/**
	 * @testdox An admin notice explains the pause only while the feature is on and an older extension is active.
	 *
	 * @testWith ["yes", "3.3.6", true]
	 *           ["no", "3.3.6", false]
	 *           ["yes", "3.4.0", false]
	 *
	 * @param string $feature_option    Stored feature option.
	 * @param string $extension_version Active extension version.
	 * @param bool   $expect_notice     Whether a notice is expected.
	 */
	public function test_admin_notice_explains_the_pause( string $feature_option, string $extension_version, bool $expect_notice ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		update_option( StockNotifications::ENABLE_OPTION_NAME, $feature_option );
		Constants::set_constant( 'WC_BIS_VERSION', $extension_version );

		try {
			ob_start();
			wc_get_container()->get( StockNotifications::class )->handle_admin_notices();
			$output = (string) ob_get_clean();

			$this->assertSame( $expect_notice, '' !== $output );
		} finally {
			Constants::clear_single_constant( 'WC_BIS_VERSION' );
		}
	}
}
