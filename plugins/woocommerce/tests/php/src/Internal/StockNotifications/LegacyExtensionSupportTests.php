<?php

declare( strict_types = 1 );
namespace Automattic\WooCommerce\Tests\Internal\StockNotifications;

use Automattic\Jetpack\Constants;
use Automattic\WooCommerce\Enums\ProductStockStatus;
use Automattic\WooCommerce\Internal\StockNotifications\Enums\NotificationStatus;
use Automattic\WooCommerce\Internal\StockNotifications\Factory;
use Automattic\WooCommerce\Internal\StockNotifications\Frontend\MyAccountEndpoint;
use Automattic\WooCommerce\Internal\StockNotifications\Frontend\ProductPageIntegration;
use Automattic\WooCommerce\Internal\StockNotifications\LegacyExtensionSupport;
use Automattic\WooCommerce\Internal\StockNotifications\Notification;
use Automattic\WooCommerce\Internal\StockNotifications\StockNotifications;
use WC_Helper_Product;

/**
 * LegacyExtensionSupport tests.
 */
class LegacyExtensionSupportTests extends \WC_Unit_Test_Case {
	use StockNotificationsFeatureTrait;

	private const FORM_TEMPLATE = 'single-product/back-in-stock-form.php';

	/**
	 * Theme overrides to delete after the test.
	 *
	 * @var string[]
	 */
	private array $overrides = array();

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
		array_map( 'wp_delete_file', $this->overrides );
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
	 * Create a sign-up, optionally one moved from the extension.
	 *
	 * @param string $status    Sign-up status.
	 * @param string $email     Shopper email, or '' for none.
	 * @param int    $legacy_id The extension's sign-up id, or 0 when it wasn't moved.
	 * @param int    $user_id   User ID.
	 * @return int
	 */
	private function create_signup( string $status, string $email, int $legacy_id = 0, int $user_id = 0 ): int {
		$notification = new Notification();
		$notification->set_product_id( WC_Helper_Product::create_simple_product()->get_id() );
		$notification->set_status( $status );
		$notification->set_user_email( $email );
		$notification->set_user_id( $user_id );
		if ( $legacy_id ) {
			$notification->update_meta_data( 'unsubscribe_action_key', wp_fast_hash( 'legacy-hash' ) );
			$notification->update_meta_data( '_wc_bis_core_migration_legacy_id_' . $legacy_id, (string) $legacy_id );
		}
		return $notification->save();
	}

	/**
	 * Open the unsubscribe link of one of the extension's emails.
	 *
	 * @param int    $legacy_id The extension's sign-up id.
	 * @param string $key       The key in the link.
	 * @param string $ref       The email the link is in: 'notification' (restock) or 'confirmation'.
	 */
	private function open_unsubscribe_link( int $legacy_id, string $key = 'legacy-hash', string $ref = 'notification' ): void {
		$this->assertTrue(
			$this->run_legacy_request(
				array(
					'bis_unsub'     => base64_encode( $key ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
					'bis_unsub_ref' => $ref,
					'bis_unsub_id'  => (string) $legacy_id,
				)
			)
		);
	}

	/**
	 * @testdox The unsubscribe link in the extension's restock emails cancels all of a guest's open sign-ups.
	 */
	public function test_restock_unsubscribe_link_cancels_all_guest_signups(): void {
		add_filter( 'wp_redirect', array( $this, 'intercept_redirect' ) );

		$sent    = $this->create_signup( NotificationStatus::SENT, 'guest@example.com', 41 );
		$active  = $this->create_signup( NotificationStatus::ACTIVE, 'guest@example.com' );
		$pending = $this->create_signup( NotificationStatus::PENDING, 'guest@example.com' );
		$other   = $this->create_signup( NotificationStatus::ACTIVE, 'other@example.com' );

		$this->open_unsubscribe_link( 41, 'wrong-key' );
		$this->assertSame( NotificationStatus::ACTIVE, Factory::get_notification( $active )->get_status() );

		$this->open_unsubscribe_link( 41 );
		$this->assertSame( NotificationStatus::SENT, Factory::get_notification( $sent )->get_status() );
		$this->assertSame( NotificationStatus::CANCELLED, Factory::get_notification( $active )->get_status() );
		$this->assertSame( NotificationStatus::CANCELLED, Factory::get_notification( $pending )->get_status() );
		$this->assertSame( NotificationStatus::ACTIVE, Factory::get_notification( $other )->get_status() );
	}

	/**
	 * @testdox The unsubscribe link in the extension's confirmation emails cancels only its own sign-up.
	 */
	public function test_confirmation_unsubscribe_link_cancels_only_its_signup(): void {
		add_filter( 'wp_redirect', array( $this, 'intercept_redirect' ) );

		$own   = $this->create_signup( NotificationStatus::ACTIVE, 'guest@example.com', 41 );
		$other = $this->create_signup( NotificationStatus::ACTIVE, 'guest@example.com' );

		$this->open_unsubscribe_link( 41, 'legacy-hash', 'confirmation' );
		$this->assertSame( NotificationStatus::CANCELLED, Factory::get_notification( $own )->get_status() );
		$this->assertSame( NotificationStatus::ACTIVE, Factory::get_notification( $other )->get_status() );
	}

	/**
	 * @testdox The unsubscribe link in the extension's restock emails sends registered customers to My Account.
	 */
	public function test_restock_unsubscribe_link_sends_customers_to_my_account(): void {
		$user_id = self::factory()->user->create( array( 'user_email' => 'customer@example.com' ) );
		$active  = $this->create_signup( NotificationStatus::ACTIVE, 'customer@example.com', 41, $user_id );

		$location = '';
		add_filter(
			'wp_redirect',
			function ( $url ) use ( &$location ) {
				$location = $url;
				$this->intercept_redirect( $url );
			}
		);

		$this->open_unsubscribe_link( 41 );
		$this->assertSame( MyAccountEndpoint::get_endpoint_url(), $location );
		$this->assertSame( NotificationStatus::ACTIVE, Factory::get_notification( $active )->get_status() );
	}

	/**
	 * @testdox The unsubscribe link of a sign-up without an email leaves other shoppers' sign-ups alone.
	 */
	public function test_restock_unsubscribe_link_without_email_cancels_only_its_signup(): void {
		add_filter( 'wp_redirect', array( $this, 'intercept_redirect' ) );

		$own   = $this->create_signup( NotificationStatus::ACTIVE, '', 41, self::factory()->user->create() );
		$other = $this->create_signup( NotificationStatus::ACTIVE, 'other@example.com' );

		$this->open_unsubscribe_link( 41 );
		$this->assertSame( NotificationStatus::CANCELLED, Factory::get_notification( $own )->get_status() );
		$this->assertSame( NotificationStatus::ACTIVE, Factory::get_notification( $other )->get_status() );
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

	/**
	 * Make a theme override of the sign-up form with the given contents.
	 *
	 * @param string $contents Template contents.
	 * @return string The override's path.
	 */
	private function override_form( string $contents ): string {
		$path = get_temp_dir() . wp_unique_id( 'bis-form-' ) . '.php';
		file_put_contents( $path, $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$this->overrides[] = $path;

		add_filter(
			'wc_get_template',
			static function ( $template, $name ) use ( $path ) {
				return self::FORM_TEMPLATE === $name ? $path : $template;
			},
			10,
			2
		);

		return $path;
	}

	/**
	 * @testdox Old email links are handled only on requests that carry one, and theme forms only when the form is rendered.
	 */
	public function test_frontend_hooks_are_added_only_when_needed(): void {
		$this->sut->register();

		$this->assertFalse( has_action( 'template_redirect', array( $this->sut, 'handle_template_redirect' ) ) );
		$this->assertFalse( has_filter( 'wc_get_template', array( $this->sut, 'handle_wc_get_template' ) ) );

		foreach ( array( 'bis_ver', 'bis_unsub' ) as $key_arg ) {
			$_GET = array( $key_arg => 'key' );
			try {
				$this->sut->register();
				$this->assertSame( 9, has_action( 'template_redirect', array( $this->sut, 'handle_template_redirect' ) ), $key_arg );
			} finally {
				$_GET = array();
				remove_action( 'template_redirect', array( $this->sut, 'handle_template_redirect' ), 9 );
			}
		}
	}

	/**
	 * @testdox WooCommerce's own form replaces a theme's copy of the extension's form, which can't run without the extension.
	 *
	 * @testWith ["<div id='wc_bis_product_form' data-bis-product-id='<?php echo $product->get_id(); ?>'></div>", false]
	 *           ["<?php include __DIR__ . '/parts/form.php';", true]
	 *           ["", true]
	 *
	 * @param string $contents      Template contents.
	 * @param bool   $was_installed Whether the extension was ever installed.
	 */
	public function test_extension_form_override_is_replaced( string $contents, bool $was_installed ): void {
		if ( $was_installed ) {
			// Not autoloaded, as an options cleanup can leave it.
			update_option( 'wc_bis_version', '3.3.6', false );
		}
		update_option( 'woocommerce_customer_stock_notifications_allow_signups', 'yes' );
		$this->init_stock_notifications_services();
		$this->override_form( $contents );

		$product = WC_Helper_Product::create_simple_product( true, array( 'stock_status' => ProductStockStatus::OUT_OF_STOCK ) );
		$this->go_to( get_permalink( $product->get_id() ) );
		$GLOBALS['product'] = $product; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		ob_start();
		wc_get_container()->get( ProductPageIntegration::class )->maybe_render_form();
		$html = ob_get_clean();

		$this->assertStringContainsString( 'name="wc_bis_register"', $html );
		$this->assertFalse( has_filter( 'wc_get_template', array( wc_get_container()->get( LegacyExtensionSupport::class ), 'handle_wc_get_template' ) ), 'The filter is removed once the form is rendered' );
	}

	/**
	 * @testdox A theme's override of WooCommerce's form is kept, including one without the form's field on a store that never had the extension.
	 *
	 * @testWith ["<form class='wc_bis_form'><button name='wc_bis_register'>Custom</button></form>"]
	 *           ["<?php if ( ! isset( $product_id ) ) { echo '<div id=\"wc_bis_product_form\"></div>'; return; } ?><button name='wc_bis_register'>Custom</button>"]
	 *           ["<?php include __DIR__ . '/parts/form.php';"]
	 *           [""]
	 *
	 * @param string $contents Template contents.
	 */
	public function test_woocommerce_form_override_is_kept( string $contents ): void {
		$path = $this->override_form( $contents );

		$this->assertSame( $path, $this->sut->handle_wc_get_template( $path, self::FORM_TEMPLATE ) );
	}

	/**
	 * @testdox The extension's form is kept for callers with their own default path, and while the feature is off or paused.
	 */
	public function test_extension_form_is_kept_outside_woocommerce_render(): void {
		$path = $this->override_form( '<div id="wc_bis_product_form"></div>' );

		$this->assertSame( $path, $this->sut->handle_wc_get_template( $path, self::FORM_TEMPLATE, array(), '', '/extension/templates/' ), 'A caller with its own default path keeps its template' );

		Constants::set_constant( 'WC_BIS_VERSION', '3.3.6' );
		$this->assertSame( $path, $this->sut->handle_wc_get_template( $path, self::FORM_TEMPLATE ), 'An older active extension keeps its template' );
		Constants::clear_single_constant( 'WC_BIS_VERSION' );

		update_option( StockNotifications::ENABLE_OPTION_NAME, 'no' );
		$this->assertSame( $path, $this->sut->handle_wc_get_template( $path, self::FORM_TEMPLATE ), 'Nothing is replaced while the feature is off' );
	}
}
