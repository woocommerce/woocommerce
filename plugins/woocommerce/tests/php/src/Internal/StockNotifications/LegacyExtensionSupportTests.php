<?php

declare( strict_types = 1 );
namespace Automattic\WooCommerce\Tests\Internal\StockNotifications;

use Automattic\Jetpack\Constants;
use Automattic\WooCommerce\Internal\StockNotifications\Enums\NotificationStatus;
use Automattic\WooCommerce\Internal\StockNotifications\Factory;
use Automattic\WooCommerce\Internal\StockNotifications\LegacyExtensionSupport;
use Automattic\WooCommerce\Internal\StockNotifications\Notification;
use Automattic\WooCommerce\Internal\StockNotifications\StockNotifications;
use WC_Helper_Product;

/**
 * LegacyExtensionSupport tests.
 */
class LegacyExtensionSupportTests extends \WC_Unit_Test_Case {
	use StockNotificationsFeatureTrait;

	/**
	 * The System Under Test.
	 *
	 * @var LegacyExtensionSupport
	 */
	private $sut;

	/**
	 * Set up before each test.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->enable_stock_notifications_feature();
		$this->sut = wc_get_container()->get( LegacyExtensionSupport::class );
	}

	/**
	 * Clean up after tests.
	 */
	public function tearDown(): void {
		$this->restore_stock_notifications_feature_option();
		parent::tearDown();
	}

	/**
	 * `wp_redirect` filter callback that throws, so the trailing `exit;` never runs.
	 *
	 * @param string $location Redirect target.
	 * @return never
	 * @throws \RuntimeException Always.
	 */
	public function intercept_redirect( string $location ): void {
		throw new \RuntimeException( 'wp_redirect intercepted: ' . esc_url_raw( $location ) );
	}

	/**
	 * Run a legacy email link request with the given query args.
	 *
	 * @param array $query Query args of the extension's email link.
	 * @return bool Whether the request ended in a redirect.
	 */
	private function run_legacy_request( array $query ): bool {
		$_GET = $query;
		try {
			$this->sut->handle_template_redirect();
			return false;
		} catch ( \RuntimeException $e ) {
			return true;
		} finally {
			$_GET = array();
		}
	}

	/**
	 * @testdox While an older Back In Stock Notifications extension is active, the feature can't be turned on and stays paused if already on.
	 */
	public function test_older_extension_pauses_the_feature(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		Constants::set_constant( 'WC_BIS_VERSION', '3.3.6' );

		try {
			$this->assertFalse( StockNotifications::is_enabled_before_init() );
			$this->init_stock_notifications_services();
			$this->assertArrayNotHasKey( 'stock-notifications', wc_get_account_menu_items() );

			ob_start();
			$this->sut->handle_admin_notices();
			$this->assertNotEmpty( ob_get_clean() );

			update_option( StockNotifications::ENABLE_OPTION_NAME, 'no' );
			update_option( StockNotifications::ENABLE_OPTION_NAME, 'yes' );
			$this->assertSame( 'no', get_option( StockNotifications::ENABLE_OPTION_NAME ) );
		} finally {
			Constants::clear_single_constant( 'WC_BIS_VERSION' );
		}
	}

	/**
	 * @testdox While an older Back In Stock Notifications extension is active, the admin app sees the feature as off.
	 */
	public function test_older_extension_reports_feature_off_to_admin_app(): void {
		$settings = array( 'features' => array( 'customer_stock_notifications' => array( 'is_enabled' => true ) ) );

		$this->assertTrue( $this->sut->handle_admin_shared_settings( $settings )['features']['customer_stock_notifications']['is_enabled'] );

		Constants::set_constant( 'WC_BIS_VERSION', '3.3.6' );
		try {
			$this->assertFalse( $this->sut->handle_admin_shared_settings( $settings )['features']['customer_stock_notifications']['is_enabled'] );
		} finally {
			Constants::clear_single_constant( 'WC_BIS_VERSION' );
		}
	}

	/**
	 * @testdox The 11.2.0 migration keeps an alpha opt-in while an older extension is active, and the feature stays paused.
	 */
	public function test_alpha_migration_keeps_opt_in_with_older_extension(): void {
		Constants::set_constant( 'WC_BIS_VERSION', '3.3.6' );
		Constants::set_constant( 'WOOCOMMERCE_BIS_ALPHA_ENABLED', true );
		update_option( StockNotifications::ENABLE_OPTION_NAME, 'no' );
		update_option( 'woocommerce_db_version', '11.1.0' );

		include_once WC_ABSPATH . 'includes/wc-update-functions.php';

		try {
			wc_update_1120_migrate_stock_notifications_alpha_constant();
			$this->assertSame( 'yes', get_option( StockNotifications::ENABLE_OPTION_NAME ) );
			$this->assertFalse( StockNotifications::is_enabled_before_init() );
		} finally {
			Constants::clear_single_constant( 'WOOCOMMERCE_BIS_ALPHA_ENABLED' );
			Constants::clear_single_constant( 'WC_BIS_VERSION' );
		}
	}

	/**
	 * @testdox The extension's unsubscribe link cancels the sign-up it moved to WooCommerce, and is ignored for one it didn't move.
	 */
	public function test_legacy_unsubscribe_link(): void {
		add_filter( 'wp_redirect', array( $this, 'intercept_redirect' ) );

		$notification = new Notification();
		$notification->set_product_id( WC_Helper_Product::create_simple_product()->get_id() );
		$notification->set_status( NotificationStatus::ACTIVE );
		$notification->set_user_email( 'test@example.com' );
		$notification->update_meta_data( 'unsubscribe_action_key', wp_fast_hash( 'legacy-hash' ) );
		$notification->update_meta_data( '_wc_bis_core_migration_legacy_id_41', '41' );
		$id    = $notification->save();
		$query = array( 'bis_unsub' => base64_encode( 'legacy-hash' ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode

		$this->assertFalse( $this->run_legacy_request( $query + array( 'bis_unsub_id' => '999' ) ) );
		$this->assertSame( NotificationStatus::ACTIVE, Factory::get_notification( $id )->get_status() );

		$this->assertTrue( $this->run_legacy_request( $query + array( 'bis_unsub_id' => '41' ) ) );
		$this->assertSame( NotificationStatus::CANCELLED, Factory::get_notification( $id )->get_status() );
	}

	/**
	 * @testdox The extension's verification link verifies the sign-up it moved to WooCommerce.
	 */
	public function test_legacy_verify_link(): void {
		add_filter( 'wp_redirect', array( $this, 'intercept_redirect' ) );

		$notification = new Notification();
		$notification->set_product_id( WC_Helper_Product::create_simple_product()->get_id() );
		$notification->set_status( NotificationStatus::PENDING );
		$notification->set_user_email( 'test@example.com' );
		$notification->update_meta_data( 'verification_action_key', time() . ':' . wp_fast_hash( 'legacy-hash' ) );
		$notification->update_meta_data( '_wc_bis_core_migration_legacy_id_42', '42' );
		$id = $notification->save();

		$this->assertTrue(
			$this->run_legacy_request(
				array(
					'bis_ver'    => base64_encode( 'legacy-hash' ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
					'bis_ver_id' => '42',
				)
			)
		);
		$this->assertSame( NotificationStatus::ACTIVE, Factory::get_notification( $id )->get_status() );
	}
}
