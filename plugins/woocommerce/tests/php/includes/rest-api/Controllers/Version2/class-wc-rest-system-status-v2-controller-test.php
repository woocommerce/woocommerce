<?php
declare( strict_types = 1 );

use Automattic\Jetpack\Constants;
use Automattic\Jetpack\Status\Cache as StatusCache;
use Automattic\WooCommerce\Enums\{ DefaultCustomerAddress, TaxBasedOn, TaxDisplayMode };
use Automattic\WooCommerce\Internal\Utilities\ActionSchedulerUtil;

/**
 * Tests for WC_REST_System_Status_V2_Controller.
 *
 * @since 10.6.0
 */
class WC_REST_System_Status_V2_Controller_Test extends WC_REST_Unit_Test_Case {

	/**
	 * The System Under Test.
	 *
	 * @var WC_REST_System_Status_V2_Controller
	 */
	private $sut;

	/**
	 * Plugin installed from the sample-woo-plugin.zip test fixture.
	 *
	 * @var string
	 */
	private const TEST_PLUGIN_FILE = 'sample-woo-plugin/sample-woo-plugin.php';

	/**
	 * Directory name, inside WP_PLUGIN_DIR, of the fake plugin that bundles a simulated Action Scheduler copy.
	 *
	 * @var string
	 */
	private const FAKE_PLUGIN_DIR = 'wc-ssr-test-plugin';

	/**
	 * Fake Action Scheduler plugin file written by a test, or null.
	 *
	 * @var string|null
	 */
	private ?string $fake_action_scheduler_file = null;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->http_responder = array( $this, 'mock_status_http_responses' );

		remove_action( 'upgrader_process_complete', 'wp_version_check' );
		remove_action( 'upgrader_process_complete', 'wp_update_plugins' );
		remove_action( 'upgrader_process_complete', 'wp_update_themes' );
		$this->sut = new WC_REST_System_Status_V2_Controller();
		delete_transient( 'wc_system_status_theme_info' );
		ActionSchedulerUtil::reset_cache();
		StatusCache::clear();
	}

	/**
	 * Tear down test fixtures.
	 */
	public function tearDown(): void {
		try {
			delete_transient( 'wc_system_status_theme_info' );
			ActionSchedulerUtil::reset_cache();
			StatusCache::clear();
			$this->reset_legacy_proxy_mocks();

			if ( null !== $this->fake_action_scheduler_file ) {
				wp_delete_file( $this->fake_action_scheduler_file );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
				rmdir( dirname( $this->fake_action_scheduler_file ) );
				$this->fake_action_scheduler_file = null;
			}

			if ( file_exists( WP_PLUGIN_DIR . '/' . self::TEST_PLUGIN_FILE ) ) {
				delete_plugins( array( self::TEST_PLUGIN_FILE ) );
			}
		} finally {
			parent::tearDown();
		}
	}

	/**
	 * @testdox Should detect template override via wc_get_template filter.
	 */
	public function test_get_theme_info_detects_wc_get_template_filter_override(): void {
		$template_to_override = 'cart/cart.php';
		$override_path        = WC()->plugin_path() . '/includes/class-woocommerce.php';

		add_filter(
			'wc_get_template',
			function ( $template, $template_name ) use ( $template_to_override, $override_path ) {
				if ( $template_to_override === $template_name ) {
					return $override_path;
				}
				return $template;
			},
			10,
			2
		);

		$theme_info = $this->sut->get_theme_info();

		$override_files = array_column( $theme_info['overrides'], 'file' );
		$this->assertContains(
			str_replace( ABSPATH, '', $override_path ),
			$override_files,
			'Template overridden via wc_get_template filter should appear in overrides'
		);
	}

	/**
	 * @testdox Should report the latest theme version as the string '0' when WordPress.org can't tell it.
	 */
	public function test_get_theme_info_reports_an_unknown_latest_theme_version_as_the_string_zero(): void {
		add_filter( 'themes_api', fn() => new WP_Error( 'themes_api_failed', 'An unexpected error occurred.' ) );

		$theme_info = $this->sut->get_theme_info();

		$this->assertSame( '0', $theme_info['version_latest'], 'An unknown latest version keeps the "0" sentinel, as a string as the schema says' );
	}

	/**
	 * @testdox Should return tax settings used for troubleshooting.
	 */
	public function test_get_settings_returns_tax_settings(): void {
		global $wpdb;

		update_option( 'woocommerce_calc_taxes', 'no' );
		update_option( 'woocommerce_prices_include_tax', 'yes' );
		update_option( 'woocommerce_tax_based_on', TaxBasedOn::BILLING );
		update_option( 'woocommerce_tax_round_at_subtotal', 'yes' );
		update_option( 'woocommerce_tax_display_shop', TaxDisplayMode::INCLUSIVE );
		update_option( 'woocommerce_tax_display_cart', TaxDisplayMode::EXCLUSIVE );
		update_option( 'woocommerce_price_display_suffix', 'including tax' );
		update_option( 'woocommerce_tax_total_display', 'single' );
		update_option( 'woocommerce_default_country', 'IN:MH' );
		update_option( 'woocommerce_default_customer_address', DefaultCustomerAddress::GEOLOCATION_AJAX );
		add_filter( 'wc_tax_enabled', '__return_true' );
		add_filter( 'woocommerce_prices_include_tax', '__return_false' );

		$tax_class = WC_Tax::create_tax_class( 'Diagnostic rate' );
		if ( is_wp_error( $tax_class ) ) {
			$this->fail( 'The diagnostic tax class should be created.' );
		}
		$tax_class_slug = $tax_class['slug'];
		update_option( 'woocommerce_shipping_tax_class', $tax_class_slug );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$tax_rate_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}woocommerce_tax_rates" );
		WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'IN',
				'tax_rate_state'    => 'MH',
				'tax_rate'          => '18.0000',
				'tax_rate_name'     => 'GST',
				'tax_rate_priority' => 1,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate_order'    => 1,
				'tax_rate_class'    => $tax_class_slug,
			)
		);

		$settings = $this->sut->get_settings();

		$this->assertTrue( $settings['taxes_enabled'] );
		$this->assertFalse( $settings['prices_include_tax'] );
		$this->assertSame( TaxBasedOn::BILLING, $settings['tax_based_on'] );
		$this->assertSame( $tax_class_slug, $settings['shipping_tax_class'] );
		$this->assertTrue( $settings['tax_round_at_subtotal'] );
		$this->assertContains( 'Diagnostic rate', $settings['additional_tax_classes'] );
		$this->assertSame( TaxDisplayMode::INCLUSIVE, $settings['tax_display_shop'] );
		$this->assertSame( TaxDisplayMode::EXCLUSIVE, $settings['tax_display_cart'] );
		$this->assertSame( 'including tax', $settings['price_display_suffix'] );
		$this->assertSame( 'single', $settings['tax_total_display'] );
		$this->assertSame( $tax_rate_count + 1, $settings['tax_rate_count'] );
		$this->assertSame( 'IN', $settings['store_base_country'] );
		$this->assertSame( 'MH', $settings['store_base_state'] );
		$this->assertSame( DefaultCustomerAddress::GEOLOCATION_AJAX, $settings['default_customer_location'] );
	}

	/**
	 * @testdox Should not list a plugin in inactive_plugins after it has been deleted.
	 */
	public function test_get_inactive_plugins_excludes_deleted_plugin(): void {
		$this->login_as_administrator();
		$this->install_test_plugin();

		$this->assertContains(
			self::TEST_PLUGIN_FILE,
			$this->get_inactive_plugin_files_from_endpoint(),
			'Precondition: the installed but inactive plugin should be listed'
		);

		$this->assertTrue( delete_plugins( array( self::TEST_PLUGIN_FILE ) ), 'Precondition: the plugin should be deleted' );
		// The non-persistent `plugins` cache group would be empty on the next real request.
		wp_clean_plugins_cache( false );

		$this->assertNotContains(
			self::TEST_PLUGIN_FILE,
			$this->get_inactive_plugin_files_from_endpoint(),
			'A deleted plugin should not be served from the cached inactive plugins list'
		);
	}

	/**
	 * @testdox Should list a plugin in inactive_plugins after it has been installed.
	 */
	public function test_get_inactive_plugins_includes_newly_installed_plugin(): void {
		$this->login_as_administrator();

		$this->assertNotContains(
			self::TEST_PLUGIN_FILE,
			$this->get_inactive_plugin_files_from_endpoint(),
			'Precondition: the plugin should not be listed before it is installed'
		);

		$this->install_test_plugin();

		$this->assertContains(
			self::TEST_PLUGIN_FILE,
			$this->get_inactive_plugin_files_from_endpoint(),
			'A newly installed plugin should not be missing from the cached inactive plugins list'
		);
	}

	/**
	 * Install the sample-woo-plugin.zip fixture through the plugin upgrader.
	 */
	private function install_test_plugin(): void {
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

		$upgrader = new Plugin_Upgrader( new Automatic_Upgrader_Skin() );
		$result   = $upgrader->install( WC_Unit_Tests_Bootstrap::instance()->tests_dir . '/data/sample-woo-plugin.zip' );

		$this->assertTrue( $result, 'Precondition: the test plugin should be installed' );
	}

	/**
	 * Fetch the inactive plugin files reported by the system status endpoint.
	 *
	 * @return string[]
	 */
	private function get_inactive_plugin_files_from_endpoint(): array {
		$response = $this->do_rest_get_request( 'system_status', array( '_fields' => 'inactive_plugins' ) );
		$this->assertSame( 200, $response->get_status() );

		return array_column( $response->get_data()['inactive_plugins'], 'plugin' );
	}

	/**
	 * @testdox Should report the PHP memory limit in bytes, using 32 GB when PHP has no limit.
	 *
	 * @testWith ["-1", 34359738368]
	 *           ["2G", 2147483648]
	 *           ["268435456", 268435456]
	 *
	 * @param string $php_memory_limit The PHP memory_limit ini value.
	 * @param int    $expected         The expected reported memory limit in bytes.
	 */
	public function test_get_environment_info_reports_php_memory_limit( string $php_memory_limit, int $expected ): void {
		$this->register_legacy_proxy_function_mocks(
			array(
				'ini_get' => fn() => $php_memory_limit,
			)
		);

		$environment = $this->sut->get_environment_info_per_fields( array() );

		$this->assertSame( $expected, $environment['wp_memory_limit'] );
	}

	/**
	 * @testdox Should name the host the site runs on, and report an empty name when it is unknown.
	 *
	 * @testWith [{"ATOMIC_SITE_ID": 1, "ATOMIC_CLIENT_ID": 2, "WPCOMSH__PLUGIN_FILE": "wpcomsh.php"}, "WordPress.com"]
	 *           [{"IS_WPCOM": true}, "WordPress.com"]
	 *           [{"ATOMIC_SITE_ID": 1, "ATOMIC_CLIENT_ID": 3}, "WP Cloud"]
	 *           [{"WPCOM_IS_VIP_ENV": true}, "WordPress VIP"]
	 *           [{"WPCOM_IS_VIP_ENV": true, "NEWSPACK_PLUGIN_FILE": "newspack.php"}, "WordPress VIP"]
	 *           [{"IS_WPCOM": true, "NEWSPACK_PLUGIN_FILE": "newspack.php"}, "WordPress.com"]
	 *           [{"NEWSPACK_PLUGIN_FILE": "newspack.php"}, ""]
	 *           [{}, ""]
	 *
	 * @param array  $constants Constants the host defines.
	 * @param string $expected  The expected name.
	 */
	public function test_get_environment_info_reports_the_hosting_environment( array $constants, string $expected ): void {
		foreach ( $constants as $name => $value ) {
			Constants::set_constant( $name, $value );
		}

		$environment = $this->sut->get_environment_info_per_fields( array() );

		$this->assertSame( $expected, $environment['hosting_environment'] );
	}

	/**
	 * @testdox Should let a host name itself, and ignore a filtered value that is not a string.
	 *
	 * @testWith ["Example Host", "Example Host"]
	 *           ["", ""]
	 *           [["Example Host"], "WordPress VIP"]
	 *
	 * @param mixed  $filtered The value a filter callback returns.
	 * @param string $expected The expected name.
	 */
	public function test_hosting_environment_can_be_filtered( $filtered, string $expected ): void {
		Constants::set_constant( 'WPCOM_IS_VIP_ENV', true );
		add_filter( 'woocommerce_system_status_hosting_environment', fn() => $filtered );

		$environment = $this->sut->get_environment_info_per_fields( array() );

		$this->assertSame( $expected, $environment['hosting_environment'] );
	}

	/**
	 * Supply captured public responses while retaining real status report parsing.
	 *
	 * @param array  $request HTTP request arguments.
	 * @param string $url HTTP request URL.
	 * @return array|false Fixture response, or false for another request.
	 */
	protected function mock_status_http_responses( $request, $url ) {
		$host   = wp_parse_url( $url, PHP_URL_HOST );
		$path   = wp_parse_url( $url, PHP_URL_PATH );
		$method = $request['method'] ?? 'GET';

		if ( 'api.wordpress.org' === $host && '/themes/info/1.2/' === $path && 'GET' === $method ) {
			return array(
				'headers'  => array(
					'cache-for'    => '',
					'content-type' => 'application/json; charset=UTF-8',
				),
				'body'     => '{"name":"Default","slug":"default","version":"1.7.2","preview_url":"https://wp-themes.com/default/","author":{"user_nicename":"wordpressdotorg","profile":"https://profiles.wordpress.org/wordpressdotorg/","avatar":"https://secure.gravatar.com/avatar/178f40079143ff7464125e4fbc88e62024a16442920a6a3d6dfa3d7e626be20d?s=96&d=monsterid&r=g","display_name":"WordPress.org","author":false,"author_url":"http://binarybonsai.com/"},"screenshot_url":"//ts.w.org/wp-content/themes/default/screenshot.png?ver=1.7.2","rating":100,"num_ratings":3,"reviews_url":"https://wordpress.org/support/theme/default/reviews/","downloaded":592381,"last_updated":"2010-06-14","last_updated_time":"2010-06-14 22:06:29","creation_time":"2010-03-26 20:14:43","homepage":"https://wordpress.org/themes/default/","download_link":"https://downloads.wordpress.org/theme/default.1.7.2.zip","requires":false,"requires_php":false,"is_commercial":false,"external_support_url":false,"is_community":true,"external_repository_url":""}',
				'response' => array(
					'code' => 200,
				),
			);
		}

		return false;
	}

	/**
	 * @testdox Should run each remote check once when it fails, even with transients stored in a persistent object cache.
	 */
	public function test_failed_remote_checks_are_not_repeated_on_every_call(): void {
		$requested_hosts      = array();
		$this->http_responder = function ( $request, $url ) use ( &$requested_hosts ) {
			$requested_hosts[] = wp_parse_url( $url, PHP_URL_HOST );
			return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
		};

		// A persistent object cache keeps transients there, where a stored false reads back as a miss.
		$was_using_ext_object_cache = wp_using_ext_object_cache( true );
		delete_transient( 'woocommerce_test_remote_post' );
		delete_transient( 'woocommerce_test_remote_get' );

		try {
			$this->sut->get_environment_info_per_fields( array( 'environment' ) );
			$environment = $this->sut->get_environment_info_per_fields( array( 'environment' ) );
		} finally {
			delete_transient( 'woocommerce_test_remote_post' );
			delete_transient( 'woocommerce_test_remote_get' );
			wp_using_ext_object_cache( $was_using_ext_object_cache );
		}

		$this->assertSame( array( 'ipnpb.paypal.com', 'woocommerce.com' ), $requested_hosts, 'Each check should run once, then be remembered.' );
		$this->assertFalse( $environment['remote_post_successful'] );
		$this->assertSame( 'cURL error 28: Operation timed out', $environment['remote_post_response'], 'The report should say why the check failed.' );
		$this->assertFalse( $environment['remote_get_successful'] );
		$this->assertSame( 'cURL error 28: Operation timed out', $environment['remote_get_response'] );
	}

	/**
	 * @testdox Should report the bundled Action Scheduler copy as loaded from WooCommerce and not risky.
	 */
	public function test_get_environment_info_reports_the_bundled_action_scheduler_copy(): void {
		$environment = $this->sut->get_environment_info_per_fields( array() );

		$this->assertSame( ActionSchedulerUtil::get_bundled_version(), $environment['action_scheduler']['loaded_version'] );
		$this->assertSame( ActionSchedulerUtil::get_highest_registered_version(), $environment['action_scheduler']['registered_version'] );
		$this->assertSame( 'woocommerce', $environment['action_scheduler']['source_type'] );
		$this->assertSame( 'WooCommerce', $environment['action_scheduler']['source_name'] );
		$this->assertSame( trailingslashit( wp_normalize_path( ActionScheduler::plugin_path( '' ) ) ), $environment['action_scheduler']['source_path'] );
		$this->assertFalse( $environment['action_scheduler']['is_risky'] );
	}

	/**
	 * @testdox Should report the version, plugin and path of an older loaded Action Scheduler copy, and flag it as risky.
	 */
	public function test_get_environment_info_reports_an_older_loaded_action_scheduler_copy(): void {
		$path = $this->simulate_loaded_action_scheduler( '3.2.0' );
		$this->register_legacy_proxy_function_mocks(
			array( 'get_plugins' => fn( string $folder ) => '/' . self::FAKE_PLUGIN_DIR === $folder ? array( 'some-plugin.php' => array( 'Name' => 'Some Plugin' ) ) : array() )
		);

		$environment = $this->sut->get_environment_info_per_fields( array() );

		$this->assertSame( '3.2.0', $environment['action_scheduler']['loaded_version'] );
		$this->assertSame( ActionSchedulerUtil::get_bundled_version(), $environment['action_scheduler']['registered_version'], 'The registry still reports the bundled copy as the highest version' );
		$this->assertSame( 'plugin', $environment['action_scheduler']['source_type'] );
		$this->assertSame( 'Some Plugin', $environment['action_scheduler']['source_name'] );
		$this->assertSame( trailingslashit( wp_normalize_path( $path ) ), $environment['action_scheduler']['source_path'] );
		$this->assertTrue( $environment['action_scheduler']['is_risky'] );
	}

	/**
	 * @testdox Should report null Action Scheduler details and a risky state when no copy is loaded.
	 */
	public function test_get_environment_info_reports_no_action_scheduler_when_none_is_loaded(): void {
		$this->register_legacy_proxy_function_mocks(
			array( 'function_exists' => fn( string $name ) => 0 !== strpos( $name, 'as_' ) && 0 !== strpos( $name, 'wc_schedule' ) && function_exists( $name ) )
		);

		$environment = $this->sut->get_environment_info_per_fields( array() );

		$this->assertNull( $environment['action_scheduler']['loaded_version'] );
		$this->assertNull( $environment['action_scheduler']['source_type'] );
		$this->assertNull( $environment['action_scheduler']['source_name'] );
		$this->assertNull( $environment['action_scheduler']['source_path'] );
		$this->assertTrue( $environment['action_scheduler']['is_risky'] );
	}

	/**
	 * Make ActionSchedulerUtil see a loaded Action Scheduler copy of the given version, bundled by a plugin.
	 *
	 * Writes a plugin file with that version header to a temp directory, reports that directory as the
	 * loaded path, and registers it as the real path of a plugin directory, as WordPress does for a
	 * symlinked plugin, so the source resolves to that plugin. The feature probes still see the bundled
	 * functions; a version header before 4.0.0 is enough to make the copy risky.
	 *
	 * @param string $version The version to simulate.
	 *
	 * @return string The directory of the simulated copy, without a trailing slash.
	 */
	private function simulate_loaded_action_scheduler( string $version ): string {
		$dir = untrailingslashit( get_temp_dir() ) . '/wc-ssr-as-' . wp_generate_password( 8, false );
		wp_mkdir_p( $dir );
		$this->fake_action_scheduler_file = $dir . '/action-scheduler.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $this->fake_action_scheduler_file, "<?php\n/**\n * Plugin Name: Action Scheduler\n * Version: {$version}\n */\n" );

		$this->register_legacy_proxy_static_mocks( array( 'ActionScheduler' => array( 'plugin_path' => fn( string $relative ) => $relative ? "$dir/$relative" : $dir ) ) );
		$this->register_legacy_proxy_global_mocks( array( 'wp_plugin_paths' => array( wp_normalize_path( WP_PLUGIN_DIR ) . '/' . self::FAKE_PLUGIN_DIR => $dir ) ) );
		ActionSchedulerUtil::reset_cache();

		return $dir;
	}
}
