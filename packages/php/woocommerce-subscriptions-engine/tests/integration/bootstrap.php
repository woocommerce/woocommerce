<?php
/**
 * Integration-test bootstrap for the WooCommerce Subscriptions Engine.
 *
 * Loads the WordPress test framework, boots the engine package as a library,
 * and installs the baseline schema once up front so per-test transaction
 * rollback (provided by WP_UnitTestCase) keeps each test isolated without
 * re-running DDL.
 *
 * @package Automattic\WooCommerce\SubscriptionsEngine
 */

declare( strict_types=1 );

use Automattic\WooCommerce\SubscriptionsEngine\Integration\Storage\SchemaInstaller;
use Automattic\WooCommerce\SubscriptionsEngine\Package;

// phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed -- Bootstrap file mixes a class and procedural setup.

/**
 * Bootstrap runner for the integration suite.
 */
class SubscriptionsEngineTestsBootstrap {

	/**
	 * Singleton instance.
	 *
	 * @var SubscriptionsEngineTestsBootstrap|null
	 */
	protected static $instance = null;

	/**
	 * Path to the WordPress tests directory.
	 *
	 * @var string
	 */
	public $wp_tests_dir;

	/**
	 * Path to this tests directory.
	 *
	 * @var string
	 */
	public $tests_dir;

	/**
	 * Path to the package root.
	 *
	 * @var string
	 */
	public $plugin_dir;

	/**
	 * Set up the integration testing environment.
	 */
	public function __construct() {
		$this->tests_dir  = __DIR__;
		$this->plugin_dir = dirname( dirname( $this->tests_dir ) );

		$this->wp_tests_dir = getenv( 'WP_TESTS_DIR' ) ? getenv( 'WP_TESTS_DIR' ) : sys_get_temp_dir() . '/wordpress-tests-lib';

		require_once $this->wp_tests_dir . '/includes/functions.php';

		tests_add_filter( 'muplugins_loaded', array( $this, 'load_dependencies' ) );
		tests_add_filter( 'setup_theme', array( $this, 'install_woocommerce' ) );

		if ( ! defined( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH' ) ) {
			define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', __DIR__ . '/../../vendor/yoast/phpunit-polyfills/phpunitpolyfills-autoload.php' );
		}

		require_once $this->wp_tests_dir . '/includes/bootstrap.php';

		// Install once, outside any test transaction, so the init-hook installer
		// short-circuits during tests and DDL never breaks rollback isolation.
		SchemaInstaller::install();

		require_once $this->plugin_dir . '/tests/integration/EngineIntegrationTestCase.php';
	}

	/**
	 * Load WooCommerce, then boot the engine as a library.
	 */
	public function load_dependencies(): void {
		// WooCommerce first: the engine's integration layer depends on WC (orders,
		// gateways, logger). Guarded so the bootstrap does not fatal in an
		// environment that has not mounted WooCommerce.
		$woocommerce = WP_PLUGIN_DIR . '/woocommerce/woocommerce.php';
		if ( file_exists( $woocommerce ) ) {
			require_once $woocommerce;
		}

		// The engine is a library, not a standalone plugin: load it through its
		// Composer autoloader and boot it the way real consumers do, instead of
		// activating it as a WordPress plugin.
		require_once $this->plugin_dir . '/vendor/autoload.php';
		Package::init();
	}

	/**
	 * Install WooCommerce so its tables, roles and runtime (order classes, logger) are
	 * available to the engine's integration layer.
	 *
	 * Runs on `setup_theme`, during the WordPress test bootstrap, the same way WooCommerce's
	 * own test suite installs it. Installing after the bootstrap leaves the test users
	 * without the WooCommerce roles and capabilities on WordPress 7.2.
	 */
	public function install_woocommerce(): void {
		if ( ! class_exists( \WC_Install::class ) ) {
			return;
		}

		\WC_Install::install();

		// Reload the roles so the capabilities added by the install apply, see https://core.trac.wordpress.org/ticket/28374.
		$GLOBALS['wp_roles'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		wp_roles();
	}

	/**
	 * Get the singleton instance.
	 *
	 * @return SubscriptionsEngineTestsBootstrap
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}
}

SubscriptionsEngineTestsBootstrap::instance();
