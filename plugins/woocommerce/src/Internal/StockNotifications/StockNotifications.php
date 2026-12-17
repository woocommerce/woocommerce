<?php

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\StockNotifications;

use Automattic\Jetpack\Constants;
use Automattic\WooCommerce\Internal\DataStores\StockNotifications\StockNotificationsDataStore;
use Automattic\WooCommerce\Internal\Features\FeaturesController;
use Automattic\WooCommerce\Internal\RegisterHooksInterface;
use Automattic\WooCommerce\Internal\StockNotifications\Emails\EmailActionController;
use Automattic\WooCommerce\Internal\StockNotifications\StockSyncController;
use Automattic\WooCommerce\Internal\StockNotifications\Privacy\PrivacyEraser;
use Automattic\WooCommerce\Internal\StockNotifications\Emails\EmailManager;
use Automattic\WooCommerce\Internal\StockNotifications\AsyncTasks\JobManager;
use Automattic\WooCommerce\Internal\StockNotifications\AsyncTasks\NotificationsProcessor;
use Automattic\WooCommerce\Internal\StockNotifications\Admin\AdminManager;
use Automattic\WooCommerce\Internal\StockNotifications\Admin\SettingsController;
use Automattic\WooCommerce\Internal\StockNotifications\Frontend\MyAccountEndpoint;
use Automattic\WooCommerce\Internal\StockNotifications\Frontend\ProductPageIntegration;
use Automattic\WooCommerce\Internal\StockNotifications\Frontend\FormHandlerService;
use Automattic\WooCommerce\Internal\StockNotifications\Frontend\NotificationManagementService;

/**
 * The controller for the stock notifications.
 */
class StockNotifications implements RegisterHooksInterface {

	/**
	 * The feature that gates the whole Back in Stock Notifications experience.
	 */
	public const FEATURE_NAME = 'customer_stock_notifications';

	/**
	 * The option that stores the feature's on/off state.
	 *
	 * Declared as `option_key` in the feature definition, so this constant is the
	 * single source of truth rather than a copy of a derived name.
	 */
	public const ENABLE_OPTION_NAME = 'woocommerce_feature_customer_stock_notifications_enabled';

	/**
	 * The first Back In Stock Notifications extension version that moves its sign-ups to WooCommerce.
	 */
	public const MIN_BIS_EXTENSION_VERSION = '3.4.0';

	/**
	 * Register the hooks that must exist regardless of the feature's state.
	 *
	 * The services are wired up in `maybe_init_services()`, behind the feature check.
	 * The feature-change listener cannot live there: during the request that turns the
	 * feature on it is still off, so it would never observe its own activation.
	 *
	 * @internal
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'maybe_init_services' ), 1 );
		add_action( 'woocommerce_installed', array( $this, 'on_install_or_update' ) );
		add_action( FeaturesController::FEATURE_ENABLED_CHANGED_ACTION, array( $this, 'on_feature_enabled_changed' ), 10, 2 );
		add_filter( 'woocommerce_inventory_settings', array( $this, 'add_inventory_settings' ) );
		add_filter( 'sanitize_option_' . self::ENABLE_OPTION_NAME, array( $this, 'handle_sanitize_option_feature' ) );
		add_action( 'admin_notices', array( $this, 'handle_admin_notices' ) );
	}

	/**
	 * Add the back in stock notifications section to Products > Inventory, after the Inventory options.
	 *
	 * Hooked here rather than in the settings controller, since the enable checkbox must show
	 * while the feature is off so it can be switched on.
	 *
	 * @internal
	 *
	 * @param mixed $settings The Inventory section settings.
	 * @return mixed
	 */
	public function add_inventory_settings( $settings ) {
		if ( ! is_array( $settings ) ) {
			return $settings;
		}

		return array_merge( $settings, SettingsController::get_inventory_settings() );
	}

	/**
	 * Keep the feature off while an older Back In Stock Notifications extension is active.
	 *
	 * Older versions can't move their sign-ups, so turning the feature on would run two sign-up forms
	 * and two senders side by side. Newer versions handle the switch themselves.
	 *
	 * @internal
	 *
	 * @since 11.5.0
	 *
	 * @param mixed $value The value about to be saved.
	 * @return mixed
	 */
	public function handle_sanitize_option_feature( $value ) {
		if ( 'yes' !== $value || 'yes' === get_option( self::ENABLE_OPTION_NAME, 'no' ) || ! self::is_older_extension_active() ) {
			return $value;
		}

		$message = sprintf(
			/* translators: %s: Back In Stock Notifications extension version, e.g. 3.4.0 */
			__( 'To turn on WooCommerce\'s stock notifications, first update Back In Stock Notifications to version %s or later. The update moves your sign-ups to WooCommerce.', 'woocommerce' ),
			self::MIN_BIS_EXTENSION_VERSION
		);

		if ( class_exists( 'WC_Admin_Settings' ) ) {
			\WC_Admin_Settings::add_error( $message );
		}

		return 'no';
	}

	/**
	 * Tell the merchant why stock notifications are paused while an older Back In Stock Notifications extension is active.
	 *
	 * @internal
	 *
	 * @since 11.5.0
	 */
	public function handle_admin_notices(): void {
		if ( 'yes' !== get_option( self::ENABLE_OPTION_NAME, 'no' ) || ! self::is_older_extension_active() || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		printf(
			'<div class="notice notice-warning"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: %s: Back In Stock Notifications extension version, e.g. 3.4.0 */
					__( 'WooCommerce\'s stock notifications are paused so shoppers don\'t get emailed twice. Update Back In Stock Notifications to version %s or later to move your sign-ups to WooCommerce, or deactivate it.', 'woocommerce' ),
					self::MIN_BIS_EXTENSION_VERSION
				)
			)
		);
	}

	/**
	 * Check whether a Back In Stock Notifications extension too old to move its sign-ups is active.
	 *
	 * @return bool
	 */
	private static function is_older_extension_active(): bool {
		$extension_version = Constants::get_constant( 'WC_BIS_VERSION' );

		return is_string( $extension_version ) && version_compare( $extension_version, self::MIN_BIS_EXTENSION_VERSION, '<' );
	}

	/**
	 * Set up the data retention tasks when WooCommerce is installed or updated.
	 */
	public function on_install_or_update() {
		if ( ! self::is_enabled_before_init() ) {
			return;
		}

		wc_get_container()->get( DataRetentionController::class )->on_woo_install_or_update();
	}

	/**
	 * Set up or tear down the feature's side effects when it is toggled.
	 *
	 * Toggling the setting fires no install event, so the daily data retention task,
	 * the rewrite rules and the queued notification jobs have to be handled here.
	 *
	 * Params are untyped and coerced in the body because any third-party code can
	 * fire this action with fewer or differently-typed arguments.
	 *
	 * @param mixed $feature_id The feature that changed.
	 * @param mixed $enabled    Whether the feature is now enabled.
	 *
	 * @internal
	 */
	public function on_feature_enabled_changed( $feature_id, $enabled = false ): void {
		if ( self::FEATURE_NAME !== $feature_id ) {
			return;
		}

		$enabled = filter_var( $enabled, FILTER_VALIDATE_BOOLEAN );

		// The My Account endpoint appears or disappears with the feature.
		update_option( 'woocommerce_queue_flush_rewrite_rules', 'yes' );

		$data_retention_controller = wc_get_container()->get( DataRetentionController::class );

		if ( $enabled ) {
			$data_retention_controller->on_woo_install_or_update();
		} else {
			$data_retention_controller->clear_daily_task();
			WC()->queue()->cancel_all( '', array(), JobManager::AS_JOB_GROUP );
		}
	}

	/**
	 * Wire up the services, unless the feature is disabled.
	 *
	 * Runs on `init` priority 1: after the textdomain is loaded, and before
	 * `WC_Install::check_version()` (priority 5) fires `woocommerce_installed`.
	 *
	 * @internal
	 */
	public function maybe_init_services(): void {
		if ( ! self::is_enabled_before_init() ) {
			return;
		}

		add_filter( 'woocommerce_data_stores', array( $this, 'register_data_stores' ) );

		$container = wc_get_container();
		$container->get( EmailManager::class );
		$container->get( StockSyncController::class );
		$container->get( NotificationsProcessor::class );
		$container->get( PrivacyEraser::class );
		$container->get( DataRetentionController::class );
		$container->get( Telemetry::class );
		$container->get( StockNotificationsRestController::class )->register();
		$container->get( StockReportColumns::class );

		$container->get( NotificationManagementService::class );
		$container->get( MyAccountEndpoint::class );

		// The settings filters must attach outside admin too, or the REST settings
		// API (`is_admin()` is false there) never sees the feature's settings.
		$container->get( SettingsController::class );

		if ( is_admin() ) {
			$container->get( AdminManager::class );
		}

		// Frontend only.
		if ( ! is_admin() || wp_doing_ajax() ) {
			$container->get( EmailActionController::class );
			$container->get( ProductPageIntegration::class );
			$container->get( FormHandlerService::class );
		}
	}

	/**
	 * Register hooks and services.
	 *
	 * Declared without a native return type on purpose: the method it restores had
	 * none, and adding one would fatal any subclass that overrides it.
	 *
	 * @deprecated 11.2.0 Replaced by maybe_init_services().
	 *
	 * @internal
	 *
	 * @return void
	 */
	public function init_hooks() {
		wc_deprecated_function( __METHOD__, '11.2.0', __CLASS__ . '::maybe_init_services()' );

		if ( did_action( 'init' ) ) {
			$this->maybe_init_services();
			return;
		}

		// Alpha-era callers ran this on plugins_loaded. Defer so the feature check
		// runs after the textdomain is loaded, or the feature definitions would be
		// built untranslated and WordPress would flag the early translation call.
		add_action( 'init', array( $this, 'maybe_init_services' ), 1 );
	}

	/**
	 * Register the data stores, unless the feature is disabled.
	 *
	 * @param array $data_stores Data stores.
	 * @return array
	 */
	public function register_data_stores( $data_stores ) {
		// WC_Data_Store::__construct() re-applies this filter on every data store load,
		// so re-check the feature: it can be switched off after this callback was
		// attached at `init`.
		if ( ! self::is_enabled_before_init() ) {
			return $data_stores;
		}

		if ( ! is_array( $data_stores ) ) {
			return $data_stores;
		}

		$data_stores['stock_notification'] = wc_get_container()->get( StockNotificationsDataStore::class );
		return $data_stores;
	}

	/**
	 * Check whether the feature is enabled, without going through the features controller.
	 *
	 * Reads the feature option directly, so it is safe in callbacks that can run before
	 * `init`, such as `woocommerce_data_stores`: feature_is_enabled() would build the
	 * translated feature definitions too early. Also honours the alpha constant, so it is
	 * the single gate for code outside this class, such as the Analytics report routes,
	 * menu item and data stores. Off while an older Back In Stock Notifications extension is active.
	 *
	 * @internal
	 * @return bool
	 */
	public static function is_enabled_before_init(): bool {
		return ( 'yes' === get_option( self::ENABLE_OPTION_NAME, 'no' ) || self::is_alpha_enabled() ) && ! self::is_older_extension_active();
	}

	/**
	 * Check whether the site opted in through the alpha constant.
	 *
	 * Only bridges the gap until wc_update_1120_migrate_stock_notifications_alpha_constant()
	 * has copied the constant into the feature option. The database version is bumped
	 * after every 11.2.0 callback has run, so once it reaches 11.2.0 the Inventory setting
	 * is the only switch.
	 *
	 * @return bool
	 */
	private static function is_alpha_enabled(): bool {
		if ( ! Constants::is_true( 'WOOCOMMERCE_BIS_ALPHA_ENABLED' ) ) {
			return false;
		}

		return version_compare( (string) get_option( 'woocommerce_db_version', '0' ), '11.2.0', '<' );
	}
}
