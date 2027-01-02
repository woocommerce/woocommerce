<?php
/**
 * Unit tests for WC_Helper_Updater class
 *
 * @package WooCommerce\Tests\Admin\Helper
 */

declare(strict_types=1);

/**
 * Class WC_Helper_Updater_Test
 */
class WC_Helper_Updater_Test extends WC_Unit_Test_Case {
	/**
	 * The mocked response for 'update-check' API used for the tests.
	 *
	 * @var array
	 */
	private $mocked_updates = array(
		123 => array(
			'version'        => '2.0.0',
			'url'            => 'https://woocommerce.com/products/test',
			'package'        => 'https://woocommerce.com/package.zip',
			'slug'           => 'test-plugin',
			'upgrade_notice' => 'New version available',
		),
	);

	/**
	 * Products sent in the mocked update-check request.
	 *
	 * @var array|null
	 */
	private $mocked_request_products;

	/**
	 * Fixture theme root, when a Woo theme has been mocked.
	 *
	 * @var string|null
	 */
	private $theme_root;

	/**
	 * Set up before each test.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->cleanup_transients();
		WC_Helper::flush_local_woo_products_cache();
	}

	/**
	 * Tear down after each test.
	 */
	public function tearDown(): void {
		try {
			// The fixture theme lives on disk and in a global, neither of which the parent teardown resets.
			$this->cleanup_theme_fixture();
			$this->cleanup_plugins_screen();
		} finally {
			parent::tearDown();
		}
	}

	/**
	 * Tests translation updates with malformed installed or remote revision dates.
	 *
	 * @dataProvider translation_revision_dates
	 * @param string|null $installed_revision Date in the installed PO file, or null when the locale is not installed.
	 * @param string      $remote_revision    Date reported by the update service.
	 * @param bool        $expect_update      Whether the update should be offered.
	 */
	public function test_translation_update_revision_dates( ?string $installed_revision, string $remote_revision, bool $expect_update ): void {
		$plugin   = $this->mock_local_woo_plugin();
		$lang_dir = WP_LANG_DIR . '/plugins/';
		$pack     = $lang_dir . 'woo-test-plugin-fr_FR';
		wp_mkdir_p( $lang_dir );
		wp_delete_file( $pack . '.po' );
		if ( null !== $installed_revision ) {
			file_put_contents( $pack . '.po', "\"PO-Revision-Date: {$installed_revision}\\n\"\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
		}

		$files   = static fn( $files, $path ) => $lang_dir === $path ? array( $pack . '.mo' ) : $files;
		$active  = static fn() => array( $plugin );
		$locales = static fn() => array( 'fr_FR' );
		$opt_in  = static fn() => true;
		$mock    = static function ( $response, $args, $url ) use ( $remote_revision ) {
			if ( 'https://translate.wordpress.com/api/translations-updates/woocommerce' !== $url ) {
				return $response;
			}
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => wp_json_encode(
					array(
						'data' => array(
							'woo-test-plugin' => array(
								array(
									'wp_locale'     => 'fr_FR',
									'last_modified' => $remote_revision,
									'version'       => '1.0.0',
									'package'       => 'https://example.test/fr_FR.zip',
								),
							),
						),
					)
				),
			);
		};

		add_filter( 'pre_get_language_files_from_path', $files, 10, 2 );
		add_filter( 'pre_option_active_plugins', $active );
		add_filter( 'plugins_update_check_locales', $locales );
		add_filter( 'woocommerce_translations_updates_for_woo-test-plugin', $opt_in );
		add_filter( 'pre_http_request', $mock, 10, 3 );

		try {
			$this->assertSame( $installed_revision, wp_get_installed_translations( 'plugins' )['woo-test-plugin']['fr_FR']['PO-Revision-Date'] ?? null );
			$updates = WC_Helper_Updater::get_translations_update_data();
			$this->assertSame( $expect_update ? array( 'fr_FR' ) : array(), array_column( $updates, 'language' ) );
		} finally {
			remove_filter( 'pre_get_language_files_from_path', $files );
			remove_filter( 'pre_option_active_plugins', $active );
			remove_filter( 'plugins_update_check_locales', $locales );
			remove_filter( 'woocommerce_translations_updates_for_woo-test-plugin', $opt_in );
			remove_filter( 'pre_http_request', $mock );
			wp_delete_file( $pack . '.po' );
		}
	}

	/**
	 * Supplies installed and remote translation revision dates.
	 *
	 * @return array
	 */
	public function translation_revision_dates(): array {
		return array(
			'replace invalid installed date' => array( '2018-MO-DA HO:MI+ZONE', '2026-02-01 00:00+0000', true ),
			'skip invalid remote date'       => array( '2026-01-01 00:00+0000', 'invalid', false ),
			'offer newer update'             => array( '2026-01-01 00:00+0000', '2026-02-01 00:00+0000', true ),
			'keep newer installed pack'      => array( '2026-02-01 00:00+0000', '2026-01-01 00:00+0000', false ),
			'replace empty installed date'   => array( '', '2026-02-01 00:00+0000', true ),
			'skip empty remote date'         => array( '2026-01-01 00:00+0000', '', false ),
			'install without remote date'    => array( null, '', true ),
			'install with invalid remote'    => array( null, 'invalid', true ),
		);
	}

	/**
	 * Unregister and delete the fixture theme, when one was created.
	 */
	private function cleanup_theme_fixture() {
		if ( null === $this->theme_root ) {
			return;
		}

		// register_theme_directory() has no counterpart, so the fixture root is removed by hand.
		global $wp_theme_directories;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Unregistering the fixture theme root.
		$wp_theme_directories = array_values( array_diff( (array) $wp_theme_directories, array( $this->theme_root ) ) );
		wp_clean_themes_cache();

		$theme_dir = $this->theme_root . '/woo-test-theme';
		foreach ( array( $theme_dir . '/style.css', $theme_dir . '/index.php' ) as $file ) {
			if ( file_exists( $file ) ) {
				wp_delete_file( $file );
			}
		}
		foreach ( array( $theme_dir, $this->theme_root ) as $dir ) {
			if ( is_dir( $dir ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test fixture in the temp directory.
				rmdir( $dir );
			}
		}

		$this->theme_root = null;
	}

	/**
	 * Clean up transients used by WC_Helper_Updater.
	 */
	private function cleanup_transients() {
		delete_transient( '_woocommerce_helper_updates' );
		delete_transient( '_woocommerce_helper_updates_count' );
		delete_transient( '_woocommerce_helper_subscriptions' );
		delete_transient( WC_Helper_API_Backoff::TRANSIENT_PREFIX . WC_Helper_API_Backoff::REQUEST_TYPE_UPDATE_CHECK );
	}

	/**
	 * Helper method to call private _update_check method via reflection.
	 *
	 * @param array $payload The payload to pass to _update_check.
	 * @return array The result from _update_check.
	 */
	private function call_update_check( $payload ) {
		$reflection = new ReflectionClass( 'WC_Helper_Updater' );
		$method     = $reflection->getMethod( '_update_check' );
		$method->setAccessible( true );

		return $method->invoke( null, $payload );
	}

	/**
	 * @testdox Update-data entry points skip malformed subscription records.
	 *
	 * @dataProvider malformed_subscription_entry_points
	 *
	 * @param string $entry_point Updater method to test.
	 */
	public function test_update_data_entry_points_skip_malformed_subscriptions( string $entry_point ): void {
		set_transient(
			'_woocommerce_helper_subscriptions',
			array(
				'corrupted',
				array( 'product_key' => 'missing-id' ),
				array( 'product_id' => array( 456 ) ),
				array( 'product_id' => 0 ),
				array( 'product_id' => -10 ),
				array( 'product_id' => 900001.9 ),
				array( 'product_id' => '900002.9' ),
				array( 'product_id' => '9e5' ),
				array( 'product_id' => '+900003' ),
				array( 'product_id' => ' 900004 ' ),
				array( 'product_id' => true ),
				array( 'product_id' => 900005 ),
				array(
					'product_id'  => 900006,
					'connections' => 'corrupted',
				),
				array(
					'product_id'  => 123,
					'connections' => array(),
				),
				array(
					'product_id'  => '456',
					'connections' => array(),
				),
			),
			HOUR_IN_SECONDS
		);
		add_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ), 10, 3 );

		try {
			$result = call_user_func( array( WC_Helper_Updater::class, $entry_point ) );
		} finally {
			remove_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ) );
		}

		$this->assertSame( $this->mocked_updates, $result, 'Malformed subscriptions should not interrupt the update check' );
		$this->assertIsArray( $this->mocked_request_products, 'The valid subscription should trigger an update-check request' );
		$this->assertSame(
			array( 123, 456 ),
			array_values(
				array_intersect(
					array( 123, 456, 900000, 900001, 900002, 900003, 900004, 900005, 900006 ),
					array_keys( $this->mocked_request_products )
				)
			),
			'Only valid test subscription IDs should be included in the request'
		);
		$this->assertSame(
			456,
			$this->mocked_request_products[456]['product_id'],
			'String subscription IDs should be normalized to integers in the update request'
		);
	}

	/**
	 * Data provider for subscription update entry points.
	 *
	 * @return array
	 */
	public function malformed_subscription_entry_points() {
		return array(
			'available extension downloads' => array( 'get_available_extensions_downloads_data' ),
			'all extension updates'         => array( 'get_update_data' ),
		);
	}

	/**
	 * Helper method to call private should_use_cached_update_data method via reflection.
	 *
	 * @param mixed  $data The cached data to validate.
	 * @param string $hash The expected hash.
	 * @return bool The result from should_use_cached_update_data.
	 */
	private function call_should_use_cached_update_data( $data, $hash ) {
		$reflection = new ReflectionClass( 'WC_Helper_Updater' );
		$method     = $reflection->getMethod( 'should_use_cached_update_data' );
		$method->setAccessible( true );

		return $method->invoke( null, $data, $hash );
	}

	/**
	 * Test that _update_check handles malformed transient data (i.e. string instead of array).
	 */
	public function test_update_check_handles_malformed_string_transient() {
		set_transient( '_woocommerce_helper_updates', 'malformed_string_data', HOUR_IN_SECONDS );

		// Mock WC_Helper and WC_Helper_API to avoid external dependencies.
		add_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ), 10, 3 );

		$payload = array(
			123 => array(
				'product_id' => 123,
				'file_id'    => 'abc123',
			),
		);

		$result = $this->call_update_check( $payload );

		remove_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ) );

		$this->assertIsArray( $result, 'Result should be an array even when transient was malformed' );
		$this->assertEquals( $this->mocked_updates, $result, 'Result should match mocked updates' );
	}

	/**
	 * Test that _update_check handles valid cached data with matching hash.
	 */
	public function test_update_check_returns_cached_data_with_matching_hash() {
		$payload = array(
			123 => array(
				'product_id' => 123,
				'file_id'    => 'abc123',
			),
		);

		ksort( $payload );
		$hash = md5( wp_json_encode( array( $payload, WC()->version ) ) );

		$cached_data = array(
			'hash'     => $hash,
			'updated'  => time(),
			'products' => array(
				123 => array(
					'version'        => '1.2.3',
					'url'            => 'https://woocommerce.com/products/test',
					'package'        => 'https://woocommerce.com/package.zip',
					'slug'           => 'test-plugin',
					'upgrade_notice' => 'Test upgrade notice',
				),
			),
			'errors'   => array(),
		);

		set_transient( '_woocommerce_helper_updates', $cached_data, HOUR_IN_SECONDS );

		// Should return cached products without making API call.
		$result = $this->call_update_check( $payload );

		$this->assertEquals( $cached_data['products'], $result, 'Result should match cached version' );
	}

	/**
	 * @testdox Cached update data should be reused only while its presigned package links are still valid.
	 *
	 * @testWith [10, 0]
	 *           [11.5, 1]
	 *
	 * @param float $age_in_hours      How long ago the cached update check was made.
	 * @param int   $expected_requests How many update-check requests are expected.
	 */
	public function test_update_check_reuses_cache_only_within_package_link_lifetime( float $age_in_hours, int $expected_requests ): void {
		$payload = array(
			123 => array(
				'product_id' => 123,
				'file_id'    => 'abc123',
			),
		);

		ksort( $payload );

		set_transient(
			'_woocommerce_helper_updates',
			array(
				'hash'     => md5( wp_json_encode( array( $payload, WC()->version ) ) ),
				'updated'  => time() - (int) ( $age_in_hours * HOUR_IN_SECONDS ),
				'products' => array( 123 => array( 'version' => '1.2.3' ) ),
				'errors'   => array(),
			),
			WEEK_IN_SECONDS
		);

		$requests  = 0;
		$http_mock = static function () use ( &$requests ) {
			++$requests;
			return array(
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'body'     => wp_json_encode( array( 123 => array( 'version' => '1.3.0' ) ) ),
			);
		};
		add_filter( 'pre_http_request', $http_mock );

		try {
			$this->call_update_check( $payload );
		} finally {
			remove_filter( 'pre_http_request', $http_mock );
		}

		$this->assertSame( $expected_requests, $requests );
	}

	/**
	 * @testdox A rate-limited update check should keep the cached products instead of caching the empty result.
	 */
	public function test_update_check_preserves_cache_when_rate_limited(): void {
		$cached_data = array(
			'hash'     => 'a-stale-hash',
			'updated'  => time(),
			'products' => array(
				123 => array(
					'version' => '1.2.3',
					'slug'    => 'test-plugin',
				),
			),
			'errors'   => array(),
		);

		set_transient( '_woocommerce_helper_updates', $cached_data, HOUR_IN_SECONDS );

		$http_mock = static function () {
			return array(
				'headers'  => array( 'retry-after' => '60' ),
				'response' => array(
					'code'    => 429,
					'message' => 'Too Many Requests',
				),
				'body'     => '{"code":"wccom_rest_limit_reached","data":{"status":429}}',
			);
		};
		add_filter( 'pre_http_request', $http_mock );

		try {
			$result = $this->call_update_check(
				array(
					123 => array(
						'product_id' => 123,
						'file_id'    => 'abc123',
					),
				)
			);
		} finally {
			remove_filter( 'pre_http_request', $http_mock );
		}

		$this->assertSame( $cached_data['products'], $result, 'A rate-limited check should serve the previously cached products' );
		$this->assertSame(
			$cached_data,
			get_transient( '_woocommerce_helper_updates' ),
			'A 429 should leave the cached update data untouched rather than replacing it with an empty result'
		);
		$this->assertNotFalse(
			get_transient( WC_Helper_API_Backoff::TRANSIENT_PREFIX . WC_Helper_API_Backoff::REQUEST_TYPE_UPDATE_CHECK ),
			'A 429 should record a backoff window for the update-check endpoint'
		);
	}

	/**
	 * @testdox A failed update check should keep the cached products, without their forced auto-update, and back off for a short window.
	 *
	 * @testWith [500]
	 *           [408]
	 *           [200]
	 *           [0]
	 *
	 * @param int $status HTTP status of the response (with a non-JSON body), or 0 for a transport error.
	 */
	public function test_update_check_preserves_cache_when_request_fails( int $status ): void {
		$cached_data = array(
			'hash'     => 'a-stale-hash',
			'updated'  => time(),
			'products' => array(
				123 => array(
					'version'    => '1.2.3',
					'slug'       => 'test-plugin',
					'autoupdate' => true,
				),
			),
			'errors'   => array(),
		);
		set_transient( '_woocommerce_helper_updates', $cached_data, HOUR_IN_SECONDS );

		$requests  = 0;
		$http_mock = static function () use ( $status, &$requests ) {
			++$requests;
			return 0 === $status
				? new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' )
				: array(
					'response' => array(
						'code'    => $status,
						'message' => get_status_header_desc( $status ),
					),
					'body'     => '<html><body>Bad gateway</body></html>',
				);
		};
		add_filter( 'pre_http_request', $http_mock );

		try {
			$result       = $this->call_update_check(
				array(
					123 => array(
						'product_id' => 123,
						'file_id'    => 'abc123',
						'version'    => '1.0.0',
					),
				)
			);
			$second_check = $this->call_update_check(
				array(
					123 => array(
						'product_id' => 123,
						'file_id'    => 'abc123',
						'version'    => '1.1.0',
					),
				)
			);
		} finally {
			remove_filter( 'pre_http_request', $http_mock );
		}

		$expected_products = array(
			123 => array(
				'version' => '1.2.3',
				'slug'    => 'test-plugin',
			),
		);
		$backoff_until     = (int) get_transient( WC_Helper_API_Backoff::TRANSIENT_PREFIX . WC_Helper_API_Backoff::REQUEST_TYPE_UPDATE_CHECK );
		$this->assertSame( $expected_products, $result, 'A failed check should serve the cached products, without a forced auto-update decided for another version' );
		$this->assertSame( $cached_data, get_transient( '_woocommerce_helper_updates' ), 'A failed check should leave the cached update data untouched' );
		$this->assertSame( $expected_products, $second_check, 'A check inside the backoff window should serve the cached products' );
		$this->assertSame( 1, $requests, 'A check inside the backoff window should not call the API, even after the installed version changed' );
		$this->assertGreaterThan( time(), $backoff_until, 'A failed check should record a backoff window' );
		$this->assertLessThanOrEqual( time() + 15 * MINUTE_IN_SECONDS, $backoff_until, 'The backoff after a failed check should be short' );
	}

	/**
	 * @testdox A failed update check should keep the forced auto-update only while the cached data is fresh, as the flag and the package links come from the same response.
	 *
	 * @testWith [10, true]
	 *           [11.5, false]
	 *
	 * @param float $age_in_hours       How long ago the cached update check was made.
	 * @param bool  $expect_autoupdate Whether the forced auto-update is expected to be kept.
	 */
	public function test_update_check_failure_keeps_forced_autoupdate_only_while_cache_is_fresh( float $age_in_hours, bool $expect_autoupdate ): void {
		$payload = array(
			123 => array(
				'product_id' => 123,
				'file_id'    => 'abc123',
			),
		);

		ksort( $payload );

		set_transient(
			'_woocommerce_helper_updates',
			array(
				'hash'     => md5( wp_json_encode( array( $payload, WC()->version ) ) ),
				'updated'  => time() - (int) ( $age_in_hours * HOUR_IN_SECONDS ),
				'products' => array(
					123 => array(
						'version'    => '1.2.3',
						'autoupdate' => true,
					),
				),
				'errors'   => array(),
			),
			WEEK_IN_SECONDS
		);

		$http_mock = static function () {
			return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
		};
		add_filter( 'pre_http_request', $http_mock );

		try {
			$result = $this->call_update_check( $payload );
		} finally {
			remove_filter( 'pre_http_request', $http_mock );
		}

		$expected = array( 123 => array( 'version' => '1.2.3' ) );
		if ( $expect_autoupdate ) {
			$expected[123]['autoupdate'] = true;
		}

		$this->assertSame( $expected, $result );
	}

	/**
	 * @testdox A failed update check with nothing cached should return no products and not cache the empty result.
	 */
	public function test_update_check_without_cache_returns_nothing_when_request_fails(): void {
		$http_mock = static function () {
			return new WP_Error( 'http_request_failed', 'cURL error 6: Could not resolve host' );
		};
		add_filter( 'pre_http_request', $http_mock );

		try {
			$result = $this->call_update_check(
				array(
					123 => array(
						'product_id' => 123,
						'file_id'    => 'abc123',
					),
				)
			);
		} finally {
			remove_filter( 'pre_http_request', $http_mock );
		}

		$this->assertSame( array(), $result, 'With nothing cached there are no products to serve' );
		$this->assertFalse( get_transient( '_woocommerce_helper_updates' ), 'The empty result should not be cached' );
	}

	/**
	 * @testdox A failed update check after the cache went stale should keep serving it for a week, without its forced auto-updates.
	 */
	public function test_update_check_serves_stale_cache_when_request_fails(): void {
		$payload  = array(
			123 => array(
				'product_id' => 123,
				'file_id'    => 'abc123',
			),
		);
		$products = array(
			123 => array(
				'version'    => '1.2.3',
				'autoupdate' => true,
			),
		);
		$fail     = false;

		$http_mock = static function () use ( &$fail, $products ) {
			return $fail
				? new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' )
				: array(
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'body'     => wp_json_encode( $products ),
				);
		};
		add_filter( 'pre_http_request', $http_mock );

		try {
			$fresh             = $this->call_update_check( $payload );
			$cache_ttl         = (int) get_option( '_transient_timeout__woocommerce_helper_updates' ) - time();
			$stale             = get_transient( '_woocommerce_helper_updates' );
			$stale['updated'] -= 13 * HOUR_IN_SECONDS;
			set_transient( '_woocommerce_helper_updates', $stale, WEEK_IN_SECONDS );
			$fail           = true;
			$after_failure  = $this->call_update_check( $payload );
			$inside_backoff = $this->call_update_check( $payload );
		} finally {
			remove_filter( 'pre_http_request', $http_mock );
		}

		$expected = array( 123 => array( 'version' => '1.2.3' ) );
		$this->assertSame( $products, $fresh, 'A fresh check should keep the forced auto-update' );
		$this->assertGreaterThan( DAY_IN_SECONDS, $cache_ttl, 'A successful check should be kept longer than it is fresh' );
		$this->assertSame( $expected, $after_failure, 'A failed check should serve the stale cache, without forcing auto-updates' );
		$this->assertSame( $expected, $inside_backoff, 'A check inside the backoff should serve the stale cache too' );
		$this->assertSame( $stale, get_transient( '_woocommerce_helper_updates' ), 'A failed check should not write the cache' );
	}

	/**
	 * @testdox A rejected update check should cache the empty result as before, without a backoff.
	 *
	 * @testWith [401]
	 *           [403]
	 *           [0]
	 *
	 * @param int $status HTTP status of the response, or 0 for a WP_Error about missing local credentials.
	 */
	public function test_update_check_caches_empty_result_when_connection_is_rejected( int $status ): void {
		set_transient(
			'_woocommerce_helper_updates',
			array(
				'hash'     => 'a-stale-hash',
				'updated'  => time(),
				'products' => array( 123 => array( 'version' => '1.2.3' ) ),
				'errors'   => array(),
			),
			HOUR_IN_SECONDS
		);

		$http_mock = static function () use ( $status ) {
			return 0 === $status
				? new WP_Error( 'authentication', 'Authentication failed.', 401 )
				: array(
					'response' => array(
						'code'    => $status,
						'message' => get_status_header_desc( $status ),
					),
					'body'     => '',
				);
		};
		add_filter( 'pre_http_request', $http_mock );

		try {
			$result = $this->call_update_check(
				array(
					123 => array(
						'product_id' => 123,
						'file_id'    => 'abc123',
					),
				)
			);
		} finally {
			remove_filter( 'pre_http_request', $http_mock );
		}

		$stored = get_transient( '_woocommerce_helper_updates' );
		$this->assertSame( array(), $result, 'A rejected check should not serve updates the server refused' );
		$this->assertSame( array(), $stored['products'], 'A rejected check should cache the empty result' );
		$this->assertSame( array( 'http-error' ), $stored['errors'], 'A rejected check should be recorded as an error' );
		$this->assertFalse(
			WC_Helper_API_Backoff::is_rate_limited( WC_Helper_API_Backoff::REQUEST_TYPE_UPDATE_CHECK ),
			'A rejected check should not start the outage backoff'
		);
	}

	/**
	 * @testdox A manual refresh should force a fresh update check but keep serving the cached products if it fails.
	 */
	public function test_refresh_keeps_cached_products_when_the_forced_check_fails(): void {
		$payload = array(
			123 => array(
				'product_id' => 123,
				'file_id'    => 'abc123',
			),
		);
		ksort( $payload );
		$hash     = md5( wp_json_encode( array( $payload, WC()->version ) ) );
		$products = array(
			123 => array(
				'version'    => '1.2.3',
				'autoupdate' => true,
			),
		);
		set_transient(
			'_woocommerce_helper_updates',
			array(
				'hash'     => $hash,
				'updated'  => time(),
				'products' => $products,
				'errors'   => array(),
			),
			HOUR_IN_SECONDS
		);

		$update_checks = 0;
		$http_mock     = static function ( $pre, $args, $url ) use ( &$update_checks ) {
			if ( false !== strpos( $url, 'update-check' ) ) {
				++$update_checks;
			}
			return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
		};
		add_filter( 'pre_http_request', $http_mock, 10, 3 );

		try {
			WC_Helper::refresh_helper_subscriptions();
			$result = $this->call_update_check( $payload );
		} finally {
			remove_filter( 'pre_http_request', $http_mock, 10 );
		}

		$this->assertSame( 1, $update_checks, 'A refresh should force a fresh update check' );
		$this->assertSame( $products, $result, 'A failed check after a refresh should serve the cached products, keeping the forced auto-update made for this payload' );
		$this->assertSame( $hash, get_transient( '_woocommerce_helper_updates' )['hash'], 'A refresh should keep the hash of the cached payload' );
	}

	/**
	 * Test that _update_check refreshes cache when hash doesn't match.
	 */
	public function test_update_check_refreshes_cache_with_mismatched_hash() {
		$old_payload = array(
			456 => array(
				'product_id' => 456,
				'file_id'    => 'old456',
			),
		);

		ksort( $old_payload );
		$old_hash = md5( wp_json_encode( $old_payload ) );

		$cached_data = array(
			'hash'     => $old_hash,
			'updated'  => time(),
			'products' => array(
				456 => array(
					'version' => '1.0.0',
				),
			),
			'errors'   => array(),
		);

		set_transient( '_woocommerce_helper_updates', $cached_data, HOUR_IN_SECONDS );

		// Mock API response for new payload.
		add_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ), 10, 3 );

		$new_payload = array(
			123 => array(
				'product_id' => 123,
				'file_id'    => 'abc123',
			),
		);

		$result = $this->call_update_check( $new_payload );

		remove_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ) );

		// Should have made new API call and returned fresh data.
		$this->assertEquals( $this->mocked_updates, $result, 'Result should match mocked updates' );
	}

	/**
	 * Test that _update_check handles false transient (cache miss).
	 */
	public function test_update_check_handles_false_transient() {
		// Ensure transient is false (cache miss).
		delete_transient( '_woocommerce_helper_updates' );

		add_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ), 10, 3 );

		$payload = array(
			123 => array(
				'product_id' => 123,
				'file_id'    => 'abc123',
			),
		);

		$result = $this->call_update_check( $payload );

		remove_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ) );

		// Should have made new API call and returned fresh data.
		$this->assertEquals( $this->mocked_updates, $result, 'Result should match mocked updates' );
	}

	/**
	 * Test that _update_check handles empty payload.
	 */
	public function test_update_check_handles_empty_payload() {
		$result = $this->call_update_check( array() );

		$this->assertIsArray( $result, 'Result should be an array' );
		$this->assertEmpty( $result, 'Result should be empty for empty payload' );
	}

	/**
	 * Test that _update_check handles numeric transient data (edge case).
	 */
	public function test_update_check_handles_numeric_transient() {
		// Set up transient with numeric value.
		set_transient( '_woocommerce_helper_updates', 12345, HOUR_IN_SECONDS );

		add_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ), 10, 3 );

		$payload = array(
			123 => array(
				'product_id' => 123,
				'file_id'    => 'abc123',
			),
		);

		// Should not throw error.
		$result = $this->call_update_check( $payload );

		remove_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ) );

		// Should have made new API call and returned fresh data.
		$this->assertEquals( $this->mocked_updates, $result, 'Result should match mocked updates' );
	}

	/**
	 * Test that _update_check handles null transient data (edge case).
	 */
	public function test_update_check_handles_null_transient() {
		// Set up transient with null value (though WordPress would typically convert to false).
		set_transient( '_woocommerce_helper_updates', null, HOUR_IN_SECONDS );

		add_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ), 10, 3 );

		$payload = array(
			123 => array(
				'product_id' => 123,
				'file_id'    => 'abc123',
			),
		);

		// Should not throw error.
		$result = $this->call_update_check( $payload );

		remove_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ) );

		// Should have made new API call and returned fresh data.
		$this->assertEquals( $this->mocked_updates, $result, 'Result should match mocked updates' );
	}

	/**
	 * Test that flush_updates_cache clears all relevant transients.
	 */
	public function test_flush_updates_cache_clears_transients() {
		// Set up transients.
		set_transient( '_woocommerce_helper_updates', array( 'test' => 'data' ), HOUR_IN_SECONDS );
		set_transient( '_woocommerce_helper_updates_count', 5, HOUR_IN_SECONDS );

		// Verify transients are set.
		$this->assertNotFalse( get_transient( '_woocommerce_helper_updates' ), 'Updates transient should be set' );
		$this->assertNotFalse( get_transient( '_woocommerce_helper_updates_count' ), 'Count transient should be set' );

		// Flush cache.
		WC_Helper_Updater::flush_updates_cache();

		// Verify transients are cleared.
		$this->assertFalse( get_transient( '_woocommerce_helper_updates' ), 'Updates transient should be cleared' );
		$this->assertFalse( get_transient( '_woocommerce_helper_updates_count' ), 'Count transient should be cleared' );
	}

	/**
	 * Test that upgrader_process_complete clears the count transient.
	 */
	public function test_upgrader_process_complete_clears_count_transient() {
		// Set up count transient.
		set_transient( '_woocommerce_helper_updates_count', 5, HOUR_IN_SECONDS );

		$this->assertNotFalse( get_transient( '_woocommerce_helper_updates_count' ), 'Count transient should be set' );

		// Trigger upgrader complete.
		WC_Helper_Updater::upgrader_process_complete();

		// Verify count transient is cleared.
		$this->assertFalse( get_transient( '_woocommerce_helper_updates_count' ), 'Count transient should be cleared after upgrade' );
	}

	/**
	 * @testdox The updates count should come from cached data an update check wouldn't reuse, without making the check.
	 */
	public function test_updates_count_reads_stale_cache_without_a_request(): void {
		$plugin_file = $this->mock_local_woo_plugin();
		update_option( 'active_plugins', array( $plugin_file ) );
		$this->set_subscriptions( array( $this->subscription() ) );
		set_transient(
			'_woocommerce_helper_updates',
			array(
				'hash'     => 'a-stale-hash',
				'updated'  => time() - 13 * HOUR_IN_SECONDS,
				'products' => array( 123 => array( 'version' => '2.0.0' ) ),
				'errors'   => array(),
			),
			WEEK_IN_SECONDS
		);

		$requests  = 0;
		$http_mock = static function () use ( &$requests ) {
			++$requests;
			return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
		};
		add_filter( 'pre_http_request', $http_mock );

		try {
			$count = WC_Helper_Updater::get_updates_count();
		} finally {
			remove_filter( 'pre_http_request', $http_mock );
		}

		$this->assertSame( 1, $count, 'The active plugin behind the cached version should be counted' );
		$this->assertSame( 0, $requests, 'Counting updates should not call WooCommerce.com' );
	}

	/**
	 * @testdox The updates count should be 0 when the cached update data is malformed.
	 */
	public function test_updates_count_is_zero_for_malformed_cached_data(): void {
		$plugin_file = $this->mock_local_woo_plugin();
		update_option( 'active_plugins', array( $plugin_file ) );
		$this->set_subscriptions( array( $this->subscription() ) );
		set_transient( '_woocommerce_helper_updates', array( 'products' => 'not-an-array' ), WEEK_IN_SECONDS );

		$this->assertSame( 0, WC_Helper_Updater::get_updates_count() );
	}

	/**
	 * @testdox A successful update check should reset the cached updates count.
	 */
	public function test_update_check_resets_updates_count(): void {
		set_transient( '_woocommerce_helper_updates_count', 5, 12 * HOUR_IN_SECONDS );
		add_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ), 10, 3 );

		try {
			$this->call_update_check(
				array(
					123 => array(
						'product_id' => 123,
						'file_id'    => 'abc123',
					),
				)
			);
		} finally {
			remove_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ) );
		}

		$this->assertNotFalse( get_transient( '_woocommerce_helper_updates' ), 'The update check should cache its result' );
		$this->assertFalse( get_transient( '_woocommerce_helper_updates_count' ), 'A new cache should reset the count computed from the old one' );
	}

	/**
	 * Test should_use_cached_update_data returns false when data is not an array.
	 */
	public function test_should_use_cached_update_data_rejects_non_array() {
		$hash = 'test_hash';

		$this->assertFalse( $this->call_should_use_cached_update_data( 'string', $hash ), 'Should reject string data' );
		$this->assertFalse( $this->call_should_use_cached_update_data( 123, $hash ), 'Should reject numeric data' );
		$this->assertFalse( $this->call_should_use_cached_update_data( null, $hash ), 'Should reject null data' );
		$this->assertFalse( $this->call_should_use_cached_update_data( false, $hash ), 'Should reject false data' );
		$this->assertFalse( $this->call_should_use_cached_update_data( true, $hash ), 'Should reject boolean data' );
	}

	/**
	 * Test should_use_cached_update_data returns false when required keys are missing.
	 */
	public function test_should_use_cached_update_data_rejects_missing_keys() {
		$hash = 'test_hash';

		// Missing both keys.
		$this->assertFalse( $this->call_should_use_cached_update_data( array(), $hash ), 'Should reject empty array' );

		// Missing 'hash' key.
		$data = array( 'products' => array() );
		$this->assertFalse( $this->call_should_use_cached_update_data( $data, $hash ), 'Should reject data without hash key' );

		// Missing 'products' key.
		$data = array( 'hash' => $hash );
		$this->assertFalse( $this->call_should_use_cached_update_data( $data, $hash ), 'Should reject data without products key' );
	}

	/**
	 * Test should_use_cached_update_data returns false when hash is not a string.
	 */
	public function test_should_use_cached_update_data_rejects_non_string_hash() {
		$data = array(
			'hash'     => 123, // Not a string.
			'products' => array(),
		);

		$this->assertFalse( $this->call_should_use_cached_update_data( $data, 'test_hash' ), 'Should reject numeric hash' );

		$data['hash'] = null;
		$this->assertFalse( $this->call_should_use_cached_update_data( $data, 'test_hash' ), 'Should reject null hash' );

		$data['hash'] = array( 'hash' );
		$this->assertFalse( $this->call_should_use_cached_update_data( $data, 'test_hash' ), 'Should reject array hash' );
	}

	/**
	 * Test should_use_cached_update_data returns false when products is not an array.
	 */
	public function test_should_use_cached_update_data_rejects_non_array_products() {
		$hash = 'test_hash';

		$data = array(
			'hash'     => $hash,
			'products' => 'string', // Not an array.
		);
		$this->assertFalse( $this->call_should_use_cached_update_data( $data, $hash ), 'Should reject string products' );

		$data['products'] = 123;
		$this->assertFalse( $this->call_should_use_cached_update_data( $data, $hash ), 'Should reject numeric products' );

		$data['products'] = null;
		$this->assertFalse( $this->call_should_use_cached_update_data( $data, $hash ), 'Should reject null products' );
	}

	/**
	 * Test should_use_cached_update_data returns false when hash doesn't match.
	 */
	public function test_should_use_cached_update_data_rejects_mismatched_hash() {
		$data = array(
			'hash'     => 'cached_hash',
			'products' => array(
				123 => array( 'version' => '1.0.0' ),
			),
		);

		$this->assertFalse(
			$this->call_should_use_cached_update_data( $data, 'different_hash' ),
			'Should reject data with mismatched hash'
		);
	}

	/**
	 * Test should_use_cached_update_data returns true when all validation passes.
	 */
	public function test_should_use_cached_update_data_accepts_valid_data() {
		$hash = 'matching_hash';
		$data = array(
			'hash'     => $hash,
			'products' => array(
				123 => array(
					'version' => '2.0.0',
					'url'     => 'https://woocommerce.com/products/test',
				),
			),
			'updated'  => time(),
			'errors'   => array(),
		);

		$this->assertTrue(
			$this->call_should_use_cached_update_data( $data, $hash ),
			'Should accept valid data with matching hash'
		);
	}

	/**
	 * Test should_use_cached_update_data accepts valid data even with extra keys.
	 */
	public function test_should_use_cached_update_data_accepts_data_with_extra_keys() {
		$hash = 'test_hash';
		$data = array(
			'hash'        => $hash,
			'products'    => array(),
			'updated'     => time(),
			'errors'      => array(),
			'extra_field' => 'extra_value', // Extra key should not cause rejection.
		);

		$this->assertTrue(
			$this->call_should_use_cached_update_data( $data, $hash ),
			'Should accept valid data with extra keys'
		);
	}

	/**
	 * Plugin list entry for a WooCommerce.com hosted plugin.
	 *
	 * @var array
	 */
	private $woo_plugin_file = 'test-woo-extension/test-woo-extension.php';

	/**
	 * @testdox Connect notice renders on a Woo plugin row that has no pending update.
	 */
	public function test_connect_notice_renders_without_pending_update(): void {
		$this->prepare_plugins_screen();
		delete_site_transient( 'update_plugins' );

		$output = $this->render_connect_notice( $this->woo_plugin_file, $this->woo_plugin_data() );

		$this->assertStringContainsString( 'woo-connect-notice', $output, 'The notice row should be rendered.' );
		$this->assertStringContainsString( 'woocommerce-connect-your-store', $output, 'The notice should link to the connect page.' );
		$this->assertStringContainsString( '>Connect your store</a> for security updates, product improvements, and support.', $output );
	}

	/**
	 * @testdox Connect notice is skipped when Core already renders an update row for the plugin.
	 */
	public function test_connect_notice_is_skipped_when_core_renders_an_update_row(): void {
		$this->mock_plugin_row_update_check();
		$this->prepare_plugins_screen();

		$transient                                     = new stdClass();
		$transient->response                           = array();
		$transient->response[ $this->woo_plugin_file ] = (object) array(
			'id'          => 'woocommerce-com-123',
			'new_version' => '2.0.0',
			'package'     => '',
		);
		set_site_transient( 'update_plugins', $transient );

		$output = $this->render_connect_notice( $this->woo_plugin_file, $this->woo_plugin_data() );

		$this->assertSame( '', $output, 'Core already carries the connect prompt on its update row.' );
	}

	/**
	 * @testdox Connect notice is skipped for plugins that are not hosted on WooCommerce.com.
	 */
	public function test_connect_notice_is_skipped_for_non_woo_plugins(): void {
		$this->prepare_plugins_screen();
		delete_site_transient( 'update_plugins' );

		$output = $this->render_connect_notice(
			'some-other-plugin/some-other-plugin.php',
			array(
				'Name'    => 'Some Other Plugin',
				'Version' => '1.0.0',
				'Woo'     => '',
			)
		);

		$this->assertSame( '', $output, 'Only WooCommerce.com hosted plugins should get the notice.' );
	}

	/**
	 * @testdox Connect notice is skipped for users who cannot update plugins.
	 */
	public function test_connect_notice_is_skipped_without_the_update_plugins_capability(): void {
		$this->prepare_plugins_screen();
		delete_site_transient( 'update_plugins' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'customer' ) ) );

		$output = $this->render_connect_notice( $this->woo_plugin_file, $this->woo_plugin_data() );

		$this->assertSame( '', $output, 'Core renders no update row for these users either.' );
	}

	/**
	 * @testdox Row notices are skipped on a multisite sub-site, where Core renders no update rows.
	 */
	public function test_row_notices_are_skipped_on_a_multisite_sub_site(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Sub-site Plugins screens only exist on multisite.' );
		}

		$this->prepare_plugins_screen();
		set_current_screen( 'plugins' );
		delete_site_transient( 'update_plugins' );
		$this->set_subscriptions( array() );

		$this->assertFalse( is_network_admin(), 'Without a network screen this is a sub-site request.' );
		$this->assertSame( '', $this->render_connect_notice( $this->woo_plugin_file, $this->woo_plugin_data() ) );
		$this->assertSame( '', $this->render_subscription_notice( $this->woo_plugin_file, $this->woo_plugin_data() ) );
	}

	/**
	 * @testdox Connect notice is skipped on the Woo Update Manager row.
	 */
	public function test_connect_notice_is_skipped_for_the_woo_update_manager(): void {
		$this->prepare_plugins_screen();
		delete_site_transient( 'update_plugins' );

		$output = $this->render_connect_notice(
			WC_Woo_Update_Manager_Plugin::WOO_UPDATE_MANAGER_PLUGIN_MAIN_FILE,
			array(
				'Name'    => 'WooCommerce.com Update Manager',
				'Version' => '1.0.3',
				'Woo'     => '18734003407318:abcdef',
			)
		);

		$this->assertSame( '', $output, 'The Update Manager delivers these updates, so it gets no prompt of its own.' );
	}

	/**
	 * @testdox Purchase notice links to the product page when the connected account holds no subscription.
	 */
	public function test_purchase_notice_renders_without_a_subscription(): void {
		$this->mock_plugin_row_update_check();
		$this->prepare_plugins_screen();
		$this->set_subscriptions( array() );

		$transient                                      = new stdClass();
		$transient->response                            = array();
		$transient->no_update                           = array();
		$transient->no_update[ $this->woo_plugin_file ] = (object) array(
			'id'  => 'woocommerce-com-123',
			'url' => 'https://woocommerce.com/products/test-woo-extension/',
		);
		set_site_transient( 'update_plugins', $transient );

		$output = $this->render_subscription_notice( $this->woo_plugin_file, $this->woo_plugin_data() );

		$this->assertStringContainsString( 'woo-subscription-notice', $output, 'The notice row should be rendered.' );
		$this->assertStringContainsString( 'products/test-woo-extension', $output, 'The link should point at the product page.' );
		$this->assertStringContainsString( 'utm_campaign=pu_plugin_row_purchase', $output, 'The link should carry the campaign parameters.' );
		$this->assertStringContainsString( 'woocommerce-purchase-subscription', $output, 'The link should carry the tracked class.' );
		$this->assertStringNotContainsString( 'target=', $output, 'Links in the notices stay in the admin tab.' );
		$this->assertStringContainsString( '>Subscribe</a> now for security updates, product improvements, and support.', $output );
	}

	/**
	 * @testdox Purchase notice falls back to the cart when the update data carries no product URL.
	 */
	public function test_purchase_notice_falls_back_to_the_cart_without_a_product_url(): void {
		$this->prepare_plugins_screen();
		delete_site_transient( 'update_plugins' );
		$this->set_subscriptions( array() );

		$output = $this->render_subscription_notice( $this->woo_plugin_file, $this->woo_plugin_data() );

		$this->assertStringContainsString( 'add-to-cart=123', $output, 'The link should add the product to the WooCommerce.com cart.' );
	}

	/**
	 * @testdox Subscription notice is skipped while the last subscriptions fetch is still failing.
	 */
	public function test_subscription_notice_is_skipped_while_the_api_is_failing(): void {
		$this->prepare_plugins_screen();
		delete_site_transient( 'update_plugins' );
		$this->set_subscriptions( array() );
		set_transient(
			'_woocommerce_helper_subscriptions_api_error',
			array(
				'code'    => 500,
				'message' => 'Server error',
			),
			HOUR_IN_SECONDS
		);

		$output = $this->render_subscription_notice( $this->woo_plugin_file, $this->woo_plugin_data() );

		$this->assertSame( '', $output, 'An empty list after a failed fetch is not proof that no subscription exists.' );
	}

	/**
	 * @testdox Update-row notices are skipped while the last subscriptions fetch is still failing.
	 */
	public function test_update_row_notices_are_skipped_while_the_api_is_failing(): void {
		$this->prepare_plugins_screen();
		$this->set_subscriptions( array() );
		set_transient(
			'_woocommerce_helper_subscriptions_api_error',
			array(
				'code'    => 500,
				'message' => 'Server error',
			),
			HOUR_IN_SECONDS
		);
		$response = (object) array( 'id' => 'woocommerce-com-123' );

		ob_start();
		WC_Helper_Updater::display_notice_for_plugins_without_subscription( $this->woo_plugin_data(), $response );
		WC_Helper_Updater::display_notice_for_expired_and_expiring_subscriptions( $this->woo_plugin_data(), $response );
		$output = ob_get_clean();

		$this->assertSame( '', $output, 'The update row must not claim a subscription is missing on a stale list.' );
	}

	/**
	 * @testdox One plugin row reads the subscription list once.
	 */
	public function test_subscription_notice_reads_the_subscription_list_once(): void {
		$this->prepare_plugins_screen();
		$this->set_subscriptions( array( $this->subscription( array( 'expired' => true ) ) ) );

		$reads   = 0;
		$counter = function ( $pre ) use ( &$reads ) {
			++$reads;
			return $pre;
		};

		add_filter( 'pre_transient__woocommerce_helper_subscriptions', $counter );
		try {
			$output = $this->render_subscription_notice( $this->woo_plugin_file, $this->woo_plugin_data() );
		} finally {
			remove_filter( 'pre_transient__woocommerce_helper_subscriptions', $counter );
		}

		$this->assertStringContainsString( 'Your subscription for this extension has expired.', $output, 'The row still renders its notice.' );
		$this->assertSame( 1, $reads, 'Filtering the whole list twice per row is wasted work on a screen full of extensions.' );
	}

	/**
	 * @testdox Subscription notice is skipped for a subscription that needs no action.
	 */
	public function test_subscription_notice_is_skipped_for_a_healthy_subscription(): void {
		$this->prepare_plugins_screen();
		delete_site_transient( 'update_plugins' );
		$this->set_subscriptions( array( $this->subscription() ) );

		$output = $this->render_subscription_notice( $this->woo_plugin_file, $this->woo_plugin_data() );

		$this->assertSame( '', $output, 'Nothing to say about a current subscription.' );
	}

	/**
	 * @testdox Renewal notice renders when the subscription has expired.
	 */
	public function test_subscription_notice_renders_renewal_for_an_expired_subscription(): void {
		$this->prepare_plugins_screen();
		delete_site_transient( 'update_plugins' );
		$this->set_subscriptions(
			array(
				$this->subscription(
					array(
						'expired'               => true,
						'product_regular_price' => '&#36;59',
					)
				),
			)
		);

		$output = $this->render_subscription_notice( $this->woo_plugin_file, $this->woo_plugin_data() );

		$this->assertStringContainsString( 'Your subscription for this extension has expired.', $output );
		$this->assertStringContainsString( '>Renew your subscription</a> for security updates, product improvements, and support.', $output );
		// wp_kses() pads the currency entity, so a rendered price reads &#036;59 whatever the record held.
		$this->assertStringNotContainsString( '&#036;59', $output, 'The price is no longer part of the message.' );
		$this->assertStringContainsString( 'renew_product=123', $output, 'Renewal should renew the subscription, not buy a new one.' );
		$this->assertStringContainsString( 'product_key=key', $output, 'The link should name the subscription being renewed.' );
		$this->assertStringContainsString( 'order_id=456', $output, 'The link should name the order being renewed.' );
		$this->assertStringNotContainsString( 'add-to-cart', $output );
		$this->assertStringContainsString( 'woocommerce-renew-subscription', $output, 'The link should carry the tracked class.' );
		$this->assertStringNotContainsString( 'target=', $output, 'Links in the notices stay in the admin tab.' );
	}

	/**
	 * @testdox Renewal falls back to adding the product to the cart when the record cannot name the subscription.
	 *
	 * @dataProvider provider_records_missing_a_renewal_identifier
	 *
	 * @param array $overrides Fields to change on the expired subscription record.
	 */
	public function test_subscription_notice_falls_back_to_the_cart_without_renewal_identifiers( array $overrides ): void {
		$this->prepare_plugins_screen();
		delete_site_transient( 'update_plugins' );
		$this->set_subscriptions( array( $this->subscription( array_merge( array( 'expired' => true ), $overrides ) ) ) );

		$output = $this->render_subscription_notice( $this->woo_plugin_file, $this->woo_plugin_data() );

		$this->assertStringContainsString( 'Your subscription for this extension has expired.', $output, 'The merchant still learns the subscription expired.' );
		$this->assertStringContainsString( 'add-to-cart=123', $output, 'A link that buys the product beats one that renews nothing.' );
		$this->assertStringNotContainsString( 'renew_product', $output );
		$this->assertStringContainsString( 'utm_campaign=pu_plugin_row_renew', $output );
	}

	/**
	 * @testdox Renewal accepts an order ID sent as a digit string.
	 */
	public function test_subscription_notice_renews_with_a_digit_string_order_id(): void {
		$this->prepare_plugins_screen();
		delete_site_transient( 'update_plugins' );
		$this->set_subscriptions(
			array(
				$this->subscription(
					array(
						'expired'  => true,
						'order_id' => '456',
					)
				),
			)
		);

		$output = $this->render_subscription_notice( $this->woo_plugin_file, $this->woo_plugin_data() );

		$this->assertStringContainsString( 'renew_product=123', $output );
		$this->assertStringContainsString( 'order_id=456', $output );
	}

	/**
	 * Expired records that cannot be renewed by reference.
	 *
	 * @return array[]
	 */
	public function provider_records_missing_a_renewal_identifier(): array {
		return array(
			'no product key'         => array( array( 'product_key' => '' ) ),
			'product key is false'   => array( array( 'product_key' => false ) ),
			'product key is a list'  => array( array( 'product_key' => array( 'key' ) ) ),
			'no order ID'            => array( array( 'order_id' => '' ) ),
			'order ID absent'        => array( array( 'order_id' => null ) ),
			'order ID is zero'       => array( array( 'order_id' => 0 ) ),
			'order ID is false'      => array( array( 'order_id' => false ) ),
			'order ID is a list'     => array( array( 'order_id' => array( 456 ) ) ),
			'order ID is not digits' => array( array( 'order_id' => '45a6' ) ),
		);
	}

	/**
	 * @testdox The update-row message renews the exact expired subscription too.
	 */
	public function test_update_row_notice_renews_the_expired_subscription(): void {
		$this->prepare_plugins_screen();
		$this->set_subscriptions( array( $this->subscription( array( 'expired' => true ) ) ) );

		ob_start();
		WC_Helper_Updater::display_notice_for_expired_and_expiring_subscriptions(
			$this->woo_plugin_data(),
			(object) array( 'id' => 'woocommerce-com-123' )
		);
		$output = ob_get_clean();

		$this->assertStringContainsString( 'renew_product=123', $output );
		$this->assertStringContainsString( 'product_key=key', $output );
		$this->assertStringContainsString( 'order_id=456', $output );
		$this->assertStringContainsString( 'utm_campaign=pu_plugin_screen_renew', $output );
		$this->assertStringNotContainsString( 'add-to-cart', $output );
	}

	/**
	 * @testdox Auto-renew notice renders for a subscription lapsing without auto-renew.
	 */
	public function test_subscription_notice_renders_autorenew_for_an_expiring_subscription(): void {
		$this->prepare_plugins_screen();
		delete_site_transient( 'update_plugins' );
		$this->set_subscriptions(
			array(
				$this->subscription(
					array(
						'expiring'  => true,
						'autorenew' => false,
					)
				),
			)
		);

		$output = $this->render_subscription_notice( $this->woo_plugin_file, $this->woo_plugin_data() );

		$this->assertStringContainsString( 'woocommerce-enable-autorenew', $output, 'The link should point at auto-renew.' );
		$this->assertStringContainsString( 'my-subscriptions', $output, 'Auto-renew is enabled from the My Subscriptions page.' );
	}

	/**
	 * @testdox Auto-renew notice is skipped when the lapsing subscription already auto-renews.
	 */
	public function test_subscription_notice_is_skipped_when_autorenew_is_on(): void {
		$this->prepare_plugins_screen();
		delete_site_transient( 'update_plugins' );
		$this->set_subscriptions(
			array(
				$this->subscription(
					array(
						'expiring'  => true,
						'autorenew' => true,
					)
				),
			)
		);

		$output = $this->render_subscription_notice( $this->woo_plugin_file, $this->woo_plugin_data() );

		$this->assertSame( '', $output, 'Auto-renew already covers this subscription.' );
	}

	/**
	 * @testdox Renewal notice renders for an expired subscription attached to another store.
	 */
	public function test_subscription_notice_renders_renewal_for_a_subscription_expired_elsewhere(): void {
		$this->prepare_plugins_screen();
		$this->set_subscriptions(
			array(
				$this->subscription(
					array(
						'expired'     => true,
						'connections' => array( 999 ),
					)
				),
			)
		);

		$output = $this->render_subscription_notice( $this->woo_plugin_file, $this->woo_plugin_data() );

		$this->assertStringContainsString( 'Your subscription for this extension has expired.', $output, 'Renewing can be started from any store.' );
		$this->assertStringContainsString( 'renew_product=123', $output );
	}

	/**
	 * @testdox Renewal notice is skipped while another subscription still covers the product.
	 */
	public function test_subscription_notice_is_skipped_when_another_subscription_is_active(): void {
		$this->prepare_plugins_screen();
		$this->set_subscriptions(
			array(
				$this->subscription( array( 'expired' => true ) ),
				$this->subscription( array( 'connections' => array( 45 ) ) ),
			)
		);

		$output = $this->render_subscription_notice( $this->woo_plugin_file, $this->woo_plugin_data() );

		$this->assertSame( '', $output, 'The product is still covered, so the expired one needs no action.' );
	}

	/**
	 * @testdox A lifetime subscription keeps the product covered.
	 */
	public function test_subscription_notice_is_skipped_for_a_lifetime_subscription(): void {
		$this->prepare_plugins_screen();
		$this->set_subscriptions(
			array(
				$this->subscription(
					array(
						'expired'  => true,
						'lifetime' => true,
					)
				),
			)
		);

		$output = $this->render_subscription_notice( $this->woo_plugin_file, $this->woo_plugin_data() );

		$this->assertSame( '', $output, 'A lifetime subscription never lapses.' );
	}

	/**
	 * @testdox Auto-renew notice is skipped while another subscription outlives the lapsing one.
	 */
	public function test_subscription_notice_is_skipped_when_another_subscription_outlives_the_lapsing_one(): void {
		$this->prepare_plugins_screen();
		$this->set_subscriptions(
			array(
				$this->subscription(
					array(
						'expiring'  => true,
						'autorenew' => false,
					)
				),
				$this->subscription( array( 'connections' => array( 45 ) ) ),
			)
		);

		$output = $this->render_subscription_notice( $this->woo_plugin_file, $this->woo_plugin_data() );

		$this->assertSame( '', $output, 'Coverage continues after the lapsing subscription ends.' );
	}

	/**
	 * @testdox Auto-renew notice renders when every subscription is lapsing.
	 */
	public function test_subscription_notice_renders_autorenew_when_every_subscription_is_lapsing(): void {
		$this->prepare_plugins_screen();
		update_option( 'date_format', 'F j, Y' );
		$this->set_subscriptions(
			array(
				$this->subscription(
					array(
						'expiring'  => true,
						'autorenew' => false,
						'expires'   => strtotime( '2030-03-03' ),
					)
				),
				$this->subscription(
					array(
						'expiring'    => true,
						'autorenew'   => false,
						'connections' => array( 999 ),
					)
				),
			)
		);

		$output = $this->render_subscription_notice( $this->woo_plugin_file, $this->woo_plugin_data() );

		$this->assertStringContainsString( 'Your subscription for this extension expires on March 3, 2030.', $output );
		$this->assertStringContainsString( 'woocommerce-enable-autorenew', $output );
	}

	/**
	 * @testdox The update-row message renews a subscription attached to another store too.
	 */
	public function test_update_row_notice_renews_a_subscription_expired_elsewhere(): void {
		$this->prepare_plugins_screen();
		$this->set_subscriptions(
			array(
				$this->subscription(
					array(
						'expired'     => true,
						'connections' => array( 999 ),
					)
				),
			)
		);

		ob_start();
		WC_Helper_Updater::display_notice_for_expired_and_expiring_subscriptions(
			$this->woo_plugin_data(),
			(object) array( 'id' => 'woocommerce-com-123' )
		);
		$output = ob_get_clean();

		$this->assertStringContainsString( 'Your subscription for this extension has expired.', $output );
	}

	/**
	 * @testdox The expiry date follows the store's date format and time zone.
	 */
	public function test_expiry_date_uses_the_store_date_format_and_time_zone(): void {
		$this->prepare_plugins_screen();
		update_option( 'date_format', 'j F Y' );
		update_option( 'timezone_string', 'Pacific/Auckland' );
		$this->set_subscriptions(
			array(
				$this->subscription(
					array(
						'expiring'  => true,
						'autorenew' => false,
						// Late on 3 March in UTC is already 4 March in Auckland.
						'expires'   => strtotime( '2030-03-03 23:30:00 UTC' ),
					)
				),
			)
		);

		$output = $this->render_subscription_notice( $this->woo_plugin_file, $this->woo_plugin_data() );

		$this->assertStringContainsString( 'expires on 4 March 2030.', $output, 'The date is the store\'s, in the store\'s format.' );
	}

	/**
	 * @testdox Auto-renew notice drops the date, not the prompt, for a record with no usable expiry.
	 *
	 * @dataProvider provider_unusable_expiry_values
	 *
	 * @param mixed $expires The expiry value on the subscription record.
	 */
	public function test_subscription_notice_omits_the_date_without_a_usable_expiry( $expires ): void {
		$this->prepare_plugins_screen();
		$this->set_subscriptions(
			array(
				$this->subscription(
					array(
						'expiring'  => true,
						'autorenew' => false,
						'expires'   => $expires,
					)
				),
			)
		);

		$output = $this->render_subscription_notice( $this->woo_plugin_file, $this->woo_plugin_data() );

		$this->assertStringContainsString( 'Your subscription for this extension expires soon.', $output, 'Auto-renew still needs turning on.' );
		$this->assertStringContainsString( '>Enable auto-renew</a> to keep getting updates and support.', $output );
		$this->assertStringContainsString( 'woocommerce-enable-autorenew', $output, 'The link keeps its tracked class.' );
		$this->assertStringNotContainsString( 'expires on', $output, 'A date that is not known must not be named.' );
	}

	/**
	 * Expiry values that name no day.
	 *
	 * @return array[]
	 */
	public function provider_unusable_expiry_values(): array {
		return array(
			'absent'      => array( null ),
			'empty'       => array( '' ),
			'not a date'  => array( 'not a timestamp' ),
			'is an array' => array( array( 123 ) ),
			'is a bool'   => array( true ),
		);
	}

	/**
	 * @testdox A record carrying only the guaranteed fields reads no field that is missing.
	 *
	 * filter_valid_subscriptions() guarantees product_id and connections and nothing else, and
	 * phpunit.xml converts warnings into failures, so reading a missing field fails this test.
	 *
	 * @dataProvider provider_sparse_subscription_records
	 *
	 * @param array  $subscription Subscription record holding only the fields it names.
	 * @param string $expected     Text both placements must contain, or an empty string when
	 *                             neither has anything to say.
	 */
	public function test_sparse_subscription_record_reads_no_missing_field( array $subscription, string $expected ): void {
		$this->prepare_plugins_screen();
		$this->set_subscriptions( array( $subscription ) );
		$response = (object) array( 'id' => 'woocommerce-com-123' );

		$plugin_row = $this->render_subscription_notice( $this->woo_plugin_file, $this->woo_plugin_data() );

		ob_start();
		WC_Helper_Updater::display_notice_for_expired_and_expiring_subscriptions( $this->woo_plugin_data(), $response );
		WC_Helper_Updater::display_notice_for_plugins_without_subscription( $this->woo_plugin_data(), $response );
		$update_row = ob_get_clean();

		if ( '' === $expected ) {
			$this->assertSame( '', $plugin_row, 'Nothing about this subscription is known to need attention.' );
			$this->assertSame( '', $update_row );
			return;
		}

		$this->assertStringContainsString( $expected, $plugin_row );
		$this->assertStringContainsString( $expected, $update_row, 'Both placements read the same record.' );
	}

	/**
	 * Records holding only what filter_valid_subscriptions() guarantees, plus the one field that
	 * drives each message. Everything the message code reads beyond that is absent: lifetime,
	 * autorenew, expires, product_key and order_id.
	 *
	 * @return array[]
	 */
	public function provider_sparse_subscription_records(): array {
		return array(
			'expired, with no lifetime, product key or order ID' => array(
				array(
					'product_id'  => 123,
					'connections' => array(),
					'expired'     => true,
				),
				'Your subscription for this extension has expired.',
			),
			'lapsing, with no auto-renew flag or expiry' => array(
				array(
					'product_id'  => 123,
					'connections' => array(),
					'expiring'    => true,
				),
				'Your subscription for this extension expires soon.',
			),
			'nothing beyond the guaranteed fields'       => array(
				array(
					'product_id'  => 123,
					'connections' => array(),
				),
				'',
			),
		);
	}

	/**
	 * A subscription record as the WooCommerce.com API returns it.
	 *
	 * @param array $overrides Fields to override on the default record.
	 * @return array
	 */
	private function subscription( array $overrides = array() ): array {
		return array_merge(
			array(
				'product_id'  => 123,
				'product_key' => 'key',
				'order_id'    => 456,
				'expired'     => false,
				'expiring'    => false,
				'lifetime'    => false,
				'autorenew'   => true,
				'expires'     => time() + DAY_IN_SECONDS,
				'connections' => array(),
			),
			$overrides
		);
	}

	/**
	 * Stand in a subscriptions payload, which WC_Helper reads from its transient.
	 *
	 * @param array $subscriptions Subscription records.
	 * @return void
	 */
	private function set_subscriptions( array $subscriptions ): void {
		WC_Helper_Options::update( 'auth', array( 'site_id' => 45 ) );
		set_transient( '_woocommerce_helper_subscriptions', $subscriptions, HOUR_IN_SECONDS );
	}

	/**
	 * @testdox Subscription notice is skipped when Core already renders an update row for the plugin.
	 */
	public function test_subscription_notice_is_skipped_when_core_renders_an_update_row(): void {
		$this->mock_plugin_row_update_check();
		$this->prepare_plugins_screen();
		$this->set_subscriptions( array() );

		$transient                                     = new stdClass();
		$transient->response                           = array();
		$transient->response[ $this->woo_plugin_file ] = (object) array(
			'id'          => 'woocommerce-com-123',
			'new_version' => '2.0.0',
			'package'     => '',
		);
		set_site_transient( 'update_plugins', $transient );

		$output = $this->render_subscription_notice( $this->woo_plugin_file, $this->woo_plugin_data() );

		$this->assertSame( '', $output, 'display_notice_for_plugins_without_subscription() covers that row.' );
	}

	/**
	 * @testdox Update-row notices ignore a response whose ID is not one WooCommerce wrote.
	 *
	 * @dataProvider provider_foreign_update_response_ids
	 *
	 * @param mixed $id The response ID, or null for a response without one.
	 */
	public function test_update_row_notices_ignore_foreign_response_ids( $id ): void {
		$this->prepare_plugins_screen();
		$this->set_subscriptions( array( $this->subscription( array( 'expired' => true ) ) ) );

		$response = is_null( $id ) ? new stdClass() : (object) array( 'id' => $id );

		ob_start();
		WC_Helper_Updater::display_notice_for_expired_and_expiring_subscriptions( $this->woo_plugin_data(), $response );
		WC_Helper_Updater::display_notice_for_plugins_without_subscription( $this->woo_plugin_data(), $response );
		$output = ob_get_clean();

		$this->assertSame( '', $output, 'Digits must not be scraped out of an ID that is not ours.' );
	}

	/**
	 * Response IDs that must not resolve to product 123.
	 *
	 * @return array[]
	 */
	public function provider_foreign_update_response_ids(): array {
		return array(
			'missing'                => array( null ),
			'empty'                  => array( '' ),
			'not a string'           => array( 123 ),
			'WordPress.org plugin'   => array( 'w.org/plugins/some-plugin' ),
			'digits in the wrong id' => array( 'woocommerce-com-12foo3' ),
			'prefix only'            => array( 'woocommerce-com-' ),
			'trailing characters'    => array( 'woocommerce-com-123-beta' ),
		);
	}

	/**
	 * @testdox The no-subscription update-row notice renders for an ID WooCommerce wrote.
	 */
	public function test_update_row_notice_renders_for_a_product_without_a_subscription(): void {
		$this->prepare_plugins_screen();
		$this->set_subscriptions( array() );

		ob_start();
		WC_Helper_Updater::display_notice_for_plugins_without_subscription(
			$this->woo_plugin_data(),
			(object) array( 'id' => 'woocommerce-com-123' )
		);
		$output = ob_get_clean();

		$this->assertStringContainsString( 'add-to-cart=123', $output );
		$this->assertStringContainsString( 'woocommerce-purchase-subscription', $output );
		$this->assertStringContainsString( 'utm_campaign=pu_plugin_screen_purchase', $output );
	}

	/**
	 * @testdox The no-subscription update-row notice says the same thing as the plugin-row notice.
	 */
	public function test_update_row_purchase_notice_shares_the_plugin_row_wording(): void {
		$this->prepare_plugins_screen();
		$this->set_subscriptions( array() );

		ob_start();
		WC_Helper_Updater::display_notice_for_plugins_without_subscription(
			$this->woo_plugin_data(),
			(object) array(
				'id'  => 'woocommerce-com-123',
				'url' => 'https://woocommerce.com/products/test-woo-extension/',
			)
		);
		$output = ob_get_clean();

		$this->assertStringStartsWith( ' ', $output, 'Core has already printed its own sentence on the row.' );
		$this->assertStringContainsString( "You don't have an active subscription for this product.", $output );
		$this->assertStringContainsString( '>Subscribe</a> now for security updates, product improvements, and support.', $output );
		$this->assertStringContainsString( 'products/test-woo-extension', $output, 'The update row links to the product page like the plugin row does.' );
		$this->assertStringNotContainsString( 'add-to-cart', $output );
	}

	/**
	 * @testdox The expired update-row notice says the same thing as the plugin-row notice.
	 */
	public function test_update_row_expired_notice_shares_the_plugin_row_wording(): void {
		$this->prepare_plugins_screen();
		$this->set_subscriptions(
			array(
				$this->subscription(
					array(
						'expired'               => true,
						'product_regular_price' => '&#36;59',
					)
				),
			)
		);

		ob_start();
		WC_Helper_Updater::display_notice_for_expired_and_expiring_subscriptions(
			$this->woo_plugin_data(),
			(object) array( 'id' => 'woocommerce-com-123' )
		);
		$output = ob_get_clean();

		$this->assertStringStartsWith( ' ', $output, 'Core has already printed its own sentence on the row.' );
		$this->assertStringContainsString( 'Your subscription for this extension has expired.', $output );
		$this->assertStringContainsString( '>Renew your subscription</a> for security updates, product improvements, and support.', $output );
		// wp_kses() pads the currency entity, so a rendered price reads &#036;59 whatever the record held.
		$this->assertStringNotContainsString( '&#036;59', $output, 'The price no longer appears in the link text.' );
	}

	/**
	 * @testdox The expiring update-row notice says the same thing as the plugin-row notice.
	 */
	public function test_update_row_expiring_notice_shares_the_plugin_row_wording(): void {
		$this->prepare_plugins_screen();
		update_option( 'date_format', 'F j, Y' );
		$this->set_subscriptions(
			array(
				$this->subscription(
					array(
						'expiring'  => true,
						'autorenew' => false,
						'expires'   => strtotime( '2030-03-03' ),
					)
				),
			)
		);

		ob_start();
		WC_Helper_Updater::display_notice_for_expired_and_expiring_subscriptions(
			$this->woo_plugin_data(),
			(object) array( 'id' => 'woocommerce-com-123' )
		);
		$output = ob_get_clean();

		$this->assertStringContainsString( 'Your subscription for this extension expires on March 3, 2030.', $output );
		$this->assertStringContainsString( '>Enable auto-renew</a> to keep getting updates and support.', $output );
		$this->assertStringContainsString( 'utm_campaign=pu_plugin_screen_enable_autorenew', $output );
	}

	/**
	 * @testdox The connect update-row notice says the same thing as the plugin-row notice.
	 */
	public function test_update_row_connect_notice_shares_the_plugin_row_wording(): void {
		ob_start();
		WC_Helper_Updater::add_connect_woocom_plugin_message();
		$output = ob_get_clean();

		$this->assertStringStartsWith( ' Extension distributed via WooCommerce.com.', $output );
		$this->assertStringContainsString( '>Connect your store</a> for security updates, product improvements, and support.', $output );
		$this->assertStringContainsString( 'utm_campaign=pu_plugin_screen_connect', $output );
		$this->assertStringContainsString( 'tab=my-subscriptions', $output );
	}

	/**
	 * Capture what the subscription notice callback prints for a plugin row.
	 *
	 * @param string $plugin_file Path to the plugin file relative to the plugins directory.
	 * @param array  $plugin_data An array of plugin metadata.
	 * @return string
	 */
	private function render_subscription_notice( string $plugin_file, array $plugin_data ): string {
		ob_start();
		WC_Helper_Updater::display_subscription_notice_for_woo_plugins( $plugin_file, $plugin_data );

		return ob_get_clean();
	}

	/**
	 * Plugin metadata for the WooCommerce.com hosted plugin used by these tests.
	 *
	 * @return array
	 */
	private function woo_plugin_data(): array {
		return array(
			'Name'    => 'Test Woo Extension',
			'Version' => '1.0.0',
			'Woo'     => '123:abcdef',
		);
	}

	/**
	 * Set up the plugins screen state that the after_plugin_row callback reads from.
	 *
	 * get_plugins() returns whatever is in the 'plugins' cache group, which lets these tests
	 * stand in a plugin list without touching the filesystem.
	 *
	 * @return void
	 */
	private function prepare_plugins_screen(): void {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';

		$admin_id = self::create_super_admin();
		$admin    = new WP_User( $admin_id );
		$admin->add_cap( 'update_plugins' );
		wp_set_current_user( $admin_id );

		// On multisite, Core renders plugin update rows only on the network Plugins screen.
		if ( is_multisite() ) {
			set_current_screen( 'plugins-network' );
		}

		wp_cache_set(
			'plugins',
			array(
				'' => array(
					$this->woo_plugin_file => $this->woo_plugin_data(),
					'some-other-plugin/some-other-plugin.php' => array(
						'Name'    => 'Some Other Plugin',
						'Version' => '1.0.0',
						'Woo'     => '',
					),
				),
			),
			'plugins'
		);

		$list_table = $this->getMockBuilder( stdClass::class )
			->addMethods( array( 'get_column_count' ) )
			->getMock();
		$list_table->method( 'get_column_count' )->willReturn( 4 );

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Stands in for the plugins screen list table; cleanup_plugins_screen() unsets it.
		$GLOBALS['wp_list_table'] = $list_table;
	}

	/**
	 * Capture what the after_plugin_row callback prints for a plugin row.
	 *
	 * @param string $plugin_file Path to the plugin file relative to the plugins directory.
	 * @param array  $plugin_data An array of plugin metadata.
	 * @return string
	 */
	private function render_connect_notice( string $plugin_file, array $plugin_data ): string {
		ob_start();
		WC_Helper_Updater::display_connect_notice_for_woo_plugins( $plugin_file, $plugin_data );

		return ob_get_clean();
	}

	/**
	 * Clean up the plugins screen state set up by prepare_plugins_screen().
	 *
	 * @return void
	 */
	private function cleanup_plugins_screen(): void {
		WC_Helper_Options::update( 'auth', array() );
		delete_transient( '_woocommerce_helper_subscriptions' );
		delete_transient( '_woocommerce_helper_subscriptions_api_error' );
		wp_cache_delete( 'plugins', 'plugins' );
		delete_site_transient( 'update_plugins' );
		unset( $GLOBALS['wp_list_table'] );
		wp_set_current_user( 0 );
	}

	/**
	 * @testdox A forced auto-update flag reaches the plugin update item only when the package can be installed.
	 * @testWith [true, "https://woocommerce.com/package.zip", true]
	 *           [true, "", false]
	 *           [true, "woocommerce-com-expired-123", false]
	 *           [false, "https://woocommerce.com/package.zip", false]
	 *
	 * @param bool   $forced   Whether the update-check response flags the product for a forced auto-update.
	 * @param string $package  Package the update_woo_com_subscription_details filter supplies, as Woo Update Manager does.
	 * @param bool   $expected Whether the update item should carry the autoupdate flag.
	 */
	public function test_transient_update_plugins_forced_autoupdate( bool $forced, string $package, bool $expected ): void {
		$filename = $this->mock_local_woo_plugin();
		$this->mock_update_check_products( 123, $forced );
		$this->mock_update_package( $package );

		add_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ), 10, 3 );
		$transient = WC_Helper_Updater::transient_update_plugins(
			(object) array(
				'response'  => array(),
				'no_update' => array(),
			)
		);
		remove_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ) );

		$item = (array) $transient->response[ $filename ];

		$this->assertSame( $expected, ! empty( $item['autoupdate'] ), 'The plugin update item carries the wrong forced auto-update state' );
	}

	/**
	 * @testdox Only an autoupdate value that reads as boolean true forces an update.
	 *
	 * @dataProvider autoupdate_flag_values
	 *
	 * @param mixed $flag     Raw value the update-check response reports for autoupdate.
	 * @param bool  $expected Whether the update item should carry the autoupdate flag.
	 */
	public function test_transient_update_plugins_validates_autoupdate_flag( $flag, bool $expected ): void {
		$filename = $this->mock_local_woo_plugin();
		$this->mock_update_check_autoupdate_flag( 123, $flag );
		$this->mock_update_package( 'https://woocommerce.com/package.zip' );

		add_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ), 10, 3 );
		try {
			$transient = WC_Helper_Updater::transient_update_plugins(
				(object) array(
					'response'  => array(),
					'no_update' => array(),
				)
			);
		} finally {
			remove_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ) );
		}

		$item = (array) $transient->response[ $filename ];

		$this->assertSame( $expected, ! empty( $item['autoupdate'] ), 'A non-boolean autoupdate value was read as the wrong forced auto-update state' );
	}

	/**
	 * Values the update-check response could report for autoupdate, and whether each forces an update.
	 *
	 * Shapes are what survives a JSON round trip, since the response is decoded as an array.
	 *
	 * @return array
	 */
	public function autoupdate_flag_values(): array {
		return array(
			'boolean true'   => array( true, true ),
			'string "true"'  => array( 'true', true ),
			'string "1"'     => array( '1', true ),
			'integer 1'      => array( 1, true ),
			'boolean false'  => array( false, false ),
			'string "false"' => array( 'false', false ),
			'string "0"'     => array( '0', false ),
			'integer 0'      => array( 0, false ),
			'empty string'   => array( '', false ),
			'null'           => array( null, false ),
			'empty array'    => array( array(), false ),
			'list'           => array( array( 'yes' ), false ),
			'object'         => array( array( 'forced' => true ), false ),
		);
	}

	/**
	 * @testdox The update-check request reports the installed version of each local Woo extension.
	 */
	public function test_update_check_request_includes_installed_version(): void {
		$this->mock_local_woo_plugin();

		add_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ), 10, 3 );
		WC_Helper_Updater::get_update_data();
		remove_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ) );

		$this->assertSame(
			array(
				'product_id' => 123,
				'file_id'    => 'abc123',
				'version'    => '1.0.0',
			),
			$this->mocked_request_products[123],
			'The requested product should report the version installed on the site'
		);
	}

	/**
	 * @testdox The downloads data reports an installed theme's file ID and version too.
	 */
	public function test_downloads_data_reports_installed_theme_version(): void {
		$this->mock_local_woo_theme();

		add_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ), 10, 3 );
		try {
			WC_Helper_Updater::get_available_extensions_downloads_data();
		} finally {
			remove_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ) );
		}

		$this->assertSame(
			array(
				'product_id' => 456,
				'file_id'    => 'def456',
				'version'    => '1.0.0',
			),
			$this->mocked_request_products[456],
			'A theme must be reported the same way here as by get_update_data()'
		);
	}

	/**
	 * @testdox Both update entry points send the same payload, so they share one cached response.
	 */
	public function test_update_entry_points_send_the_same_payload(): void {
		$this->mock_local_woo_plugin();
		$this->mock_local_woo_theme();

		add_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ), 10, 3 );
		try {
			WC_Helper_Updater::get_update_data();
			$from_update_data = $this->mocked_request_products;

			// Drop the cached response so the second entry point has to ask the server too.
			delete_transient( '_woocommerce_helper_updates' );
			$this->mocked_request_products = null;

			WC_Helper_Updater::get_available_extensions_downloads_data();
			$from_downloads_data = $this->mocked_request_products;
		} finally {
			remove_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ) );
		}

		$this->assertNotNull( $from_downloads_data, 'The second call should have gone to the server' );
		$this->assertSame( $from_update_data, $from_downloads_data );
	}

	/**
	 * @testdox The installed version is part of the update-check cache key.
	 */
	public function test_update_check_cache_key_includes_installed_version(): void {
		// A response cached while 2.0.0 was installed, with the autoupdate decision made for it.
		$cached_data = array(
			'hash'     => md5(
				wp_json_encode(
					array(
						array(
							123 => array(
								'product_id' => 123,
								'file_id'    => 'abc123',
								'version'    => '2.0.0',
							),
						),
						WC()->version,
					)
				)
			),
			'updated'  => time(),
			'products' => array(
				123 => array(
					'version'    => '2.0.0',
					'autoupdate' => false,
				),
			),
			'errors'   => array(),
		);

		set_transient( '_woocommerce_helper_updates', $cached_data, HOUR_IN_SECONDS );

		add_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ), 10, 3 );
		try {
			// The site has since rolled back to 1.5.0.
			$result = $this->call_update_check(
				array(
					123 => array(
						'product_id' => 123,
						'file_id'    => 'abc123',
						'version'    => '1.5.0',
					),
				)
			);
		} finally {
			remove_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ) );
		}

		$this->assertSame( '1.5.0', $this->mocked_request_products[123]['version'] ?? null, 'A rollback must ask the server again, since the autoupdate flag was decided for the build that was installed at the time' );
		$this->assertNotSame( $cached_data['products'], $result, 'The stale decision must not be served for a different build' );
	}

	/**
	 * @testdox A forced auto-update flag reaches the theme update item only when the package can be installed.
	 * @testWith [true, "https://woocommerce.com/package.zip", true]
	 *           [true, "", false]
	 *           [true, "woocommerce-com-expired-456", false]
	 *           [false, "https://woocommerce.com/package.zip", false]
	 *
	 * @param bool   $forced   Whether the update-check response flags the product for a forced auto-update.
	 * @param string $package  Package the update_woo_com_subscription_details filter supplies, as Woo Update Manager does.
	 * @param bool   $expected Whether the update item should carry the autoupdate flag.
	 */
	public function test_transient_update_themes_forced_autoupdate( bool $forced, string $package, bool $expected ): void {
		$stylesheet = $this->mock_local_woo_theme();
		$this->mock_update_check_products( 456, $forced );
		$this->mock_update_package( $package );

		add_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ), 10, 3 );
		try {
			$transient = WC_Helper_Updater::transient_update_themes(
				(object) array(
					'response' => array(),
					'checked'  => array(),
				)
			);
		} finally {
			remove_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ) );
		}

		$item = $transient->response[ $stylesheet ];

		$this->assertSame( $expected, ! empty( $item['autoupdate'] ), 'The theme update item carries the wrong forced auto-update state' );
	}

	/**
	 * @testdox A theme update item reports the PHP requirement the update-check response carries.
	 * @testWith ["8.2"]
	 *           [null]
	 *
	 * @param string|null $requires_php PHP requirement reported for the product, or null when it reports none.
	 */
	public function test_transient_update_themes_passes_requires_php( ?string $requires_php ): void {
		$stylesheet = $this->mock_local_woo_theme();

		$product = array(
			'version'        => '2.0.0',
			'url'            => 'https://woocommerce.com/products/test-theme',
			'package'        => '',
			'slug'           => 'woo-test-theme',
			'upgrade_notice' => '',
		);

		if ( null !== $requires_php ) {
			$product['requires_php'] = $requires_php;
		}

		$this->mocked_updates = array( 456 => $product );

		add_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ), 10, 3 );
		try {
			$transient = WC_Helper_Updater::transient_update_themes(
				(object) array(
					'response' => array(),
					'checked'  => array(),
				)
			);
		} finally {
			remove_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ) );
		}

		$this->assertArrayHasKey( $stylesheet, $transient->response, 'The theme should have been offered an update' );

		$this->assertSame(
			$requires_php,
			$transient->response[ $stylesheet ]['requires_php'] ?? null,
			'The theme update item should report the PHP requirement, so WP_Automatic_Updater::should_update() can enforce it'
		);
	}

	/**
	 * Values the update-check response could report for requires, and what the update item should carry.
	 *
	 * @return array
	 */
	public function requires_values(): array {
		return array(
			'major.minor'       => array( '7.2', '7.2' ),
			'major.minor.patch' => array( '6.8.1', '6.8.1' ),
			'padded'            => array( ' 7.0 ', '7.0' ),
			'number'            => array( 7, '7' ),
			'missing'           => array( null, null ),
			'empty string'      => array( '', null ),
			'pre-release'       => array( '7.2-RC1', '7.2-RC1' ),
			'empty suffix'      => array( '7.2-', null ),
			'not a version'     => array( 'latest', null ),
			'array'             => array( array( '7.0' ), null ),
		);
	}

	/**
	 * @testdox A plugin update item reports the WordPress requirement the update-check response carries: $_dataName.
	 * @dataProvider requires_values
	 *
	 * @param mixed       $requires Raw value the update-check response reports for requires, or null when it reports none.
	 * @param string|null $expected The requires value the update item should carry, or null for none.
	 */
	public function test_transient_update_plugins_passes_requires( $requires, ?string $expected ): void {
		$filename = $this->mock_local_woo_plugin();
		$this->mock_update_check_products( 123, false );
		if ( null !== $requires ) {
			$this->mocked_updates[123]['requires'] = $requires;
		}

		add_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ), 10, 3 );
		try {
			$transient = WC_Helper_Updater::transient_update_plugins(
				(object) array(
					'response'  => array(),
					'no_update' => array(),
				)
			);
		} finally {
			remove_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ) );
		}

		$this->assertSame(
			$expected,
			( (array) $transient->response[ $filename ] )['requires'] ?? null,
			'The plugin update item should carry only a valid WordPress requirement'
		);
	}

	/**
	 * @testdox A theme update item reports the WordPress requirement, so core's theme screens can withhold the update.
	 */
	public function test_transient_update_themes_passes_requires(): void {
		$stylesheet = $this->mock_local_woo_theme();
		$this->mock_update_check_products( 456, false );
		$this->mocked_updates[456]['requires'] = '7.2';

		add_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ), 10, 3 );
		try {
			$transient = WC_Helper_Updater::transient_update_themes(
				(object) array(
					'response' => array(),
					'checked'  => array(),
				)
			);
		} finally {
			remove_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ) );
		}

		$this->assertSame( '7.2', $transient->response[ $stylesheet ]['requires'] ?? null );
	}

	/**
	 * Auto-update decisions for a plugin update offer, and what the filters should leave.
	 *
	 * @return array
	 */
	public function auto_update_offers(): array {
		return array(
			'Woo update needing a newer WordPress'     => array( true, true, '99.0', false ),
			'Woo update needing a WordPress RC'        => array( true, true, '99.0-RC1', false ),
			'Woo update the site meets'                => array( true, true, '1.0', true ),
			'Woo update without a requirement'         => array( true, true, null, true ),
			'another plugin needing a newer WordPress' => array( false, true, '99.0', true ),
			'undecided Woo update needing a newer WordPress' => array( true, null, '99.0', null ),
			'Woo update already turned off'            => array( true, false, '99.0', false ),
		);
	}

	/**
	 * @testdox An auto-update to a WooCommerce.com plugin version that needs a newer WordPress is skipped: $_dataName.
	 * @dataProvider auto_update_offers
	 *
	 * @param bool        $is_woo   Whether the offer is for the local WooCommerce.com plugin.
	 * @param bool|null   $update   Decision passed into the filter.
	 * @param string|null $requires WordPress version the offer needs, or null for none.
	 * @param bool|null   $expected Decision expected after the filters.
	 */
	public function test_auto_update_plugin_skips_update_needing_newer_wp( bool $is_woo, ?bool $update, ?string $requires, ?bool $expected ): void {
		$filename = $this->mock_local_woo_plugin();

		$item = (object) array(
			'plugin'      => $is_woo ? $filename : 'another-plugin/another-plugin.php',
			'new_version' => '2.0.0',
			'autoupdate'  => true,
		);
		if ( null !== $requires ) {
			$item->requires = $requires;
		}

		$this->assertSame( $expected, WC_Helper_Updater::skip_auto_update_needing_newer_wp( $update, $item ) );
	}

	/**
	 * @testdox Another auto_update_plugin callback can't switch back on an update that needs a newer WordPress.
	 */
	public function test_auto_update_plugin_skip_runs_after_other_callbacks(): void {
		$item = (object) array(
			'plugin'      => $this->mock_local_woo_plugin(),
			'new_version' => '2.0.0',
			'requires'    => '99.0',
			'autoupdate'  => true,
		);

		add_filter( 'auto_update_plugin', '__return_true', 999 );
		try {
			$this->assertFalse( apply_filters( 'auto_update_plugin', true, $item ) );
		} finally {
			remove_filter( 'auto_update_plugin', '__return_true', 999 );
		}
	}

	/**
	 * @testdox An auto-update to a WooCommerce.com theme version that needs a newer WordPress is skipped.
	 */
	public function test_auto_update_theme_skips_update_needing_newer_wp(): void {
		$stylesheet = $this->mock_local_woo_theme();

		$item = (object) array(
			'theme'       => $stylesheet,
			'new_version' => '2.0.0',
			'requires'    => '99.0',
		);

		$this->assertFalse( apply_filters( 'auto_update_theme', true, $item ) );
	}

	/**
	 * @testdox The plugin update row explains an update that needs a newer WordPress, with a link for users who can update it.
	 * @testWith ["administrator", true]
	 *           ["editor", false]
	 *
	 * @param string $role      Role of the current user.
	 * @param bool   $with_link Whether the Update WordPress link is expected.
	 */
	public function test_update_row_explains_update_needing_newer_wp( string $role, bool $with_link ): void {
		$user_id = self::factory()->user->create( array( 'role' => $role ) );
		if ( is_multisite() && 'administrator' === $role ) {
			grant_super_admin( $user_id ); // Only super admins have update_core on multisite.
		}
		wp_set_current_user( $user_id );

		ob_start();
		WC_Helper_Updater::display_notice_for_update_needing_newer_wp( array(), (object) array( 'requires' => '99.0' ) );
		$output = ob_get_clean();

		$this->assertStringContainsString( 'This update needs WordPress 99.0 or later, and this site runs WordPress ' . wp_get_wp_version() . '.', $output );
		$this->assertSame( $with_link, str_contains( $output, 'update-core.php' ), 'Only users who can update WordPress should get the link' );
	}

	/**
	 * @testdox The plugin update row adds nothing when the site meets the update's WordPress requirement.
	 * @testWith ["1.0"]
	 *           [""]
	 *
	 * @param string $requires WordPress version the update needs.
	 */
	public function test_update_row_is_quiet_when_wp_requirement_is_met( string $requires ): void {
		ob_start();
		WC_Helper_Updater::display_notice_for_update_needing_newer_wp( array(), (object) array( 'requires' => $requires ) );

		$this->assertSame( '', ob_get_clean() );
	}

	/**
	 * Update downloads for a plugin offer, and whether the download should be stopped.
	 *
	 * @return array
	 */
	public function pre_download_offers(): array {
		return array(
			'Woo update needing a newer WordPress'     => array( true, '99.0', true ),
			'Woo update the site meets'                => array( true, '1.0', false ),
			'Woo update without a requirement'         => array( true, null, false ),
			'another plugin needing a newer WordPress' => array( false, '99.0', false ),
		);
	}

	/**
	 * @testdox Downloading a WooCommerce.com plugin update that needs a newer WordPress is stopped, whichever path runs it: $_dataName.
	 * @dataProvider pre_download_offers
	 *
	 * @param bool        $is_woo       Whether the offer is for the local WooCommerce.com plugin.
	 * @param string|null $requires     WordPress version the offer needs, or null for none.
	 * @param bool        $expect_error Whether the download should be stopped with an error.
	 */
	public function test_pre_download_blocks_plugin_update_needing_newer_wp( bool $is_woo, ?string $requires, bool $expect_error ): void {
		$woo_filename   = $this->mock_local_woo_plugin();
		$other_filename = 'another-plugin/another-plugin.php';
		$this->mock_update_check_products( 123, false );
		if ( null !== $requires ) {
			$this->mocked_updates[123]['requires'] = $requires;
		}

		add_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ), 10, 3 );
		try {
			set_site_transient(
				'update_plugins',
				(object) array(
					'response'  => array(
						$other_filename => (object) array(
							'plugin'      => $other_filename,
							'new_version' => '2.0.0',
							'requires'    => $requires,
						),
					),
					'no_update' => array(),
				)
			);
		} finally {
			remove_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ) );
		}

		$reply = apply_filters( 'upgrader_pre_download', false, '', null, array( 'plugin' => $is_woo ? $woo_filename : $other_filename ) );

		if ( $expect_error ) {
			$this->assertWPError( $reply );
			$this->assertSame( 'woocommerce_update_needs_newer_wp', $reply->get_error_code() );
			$this->assertStringContainsString( 'This update needs WordPress 99.0 or later', $reply->get_error_message() );
		} else {
			$this->assertFalse( $reply );
		}
	}

	/**
	 * @testdox Downloading a WooCommerce.com theme update that needs a newer WordPress is stopped with a plain-text error.
	 */
	public function test_pre_download_blocks_theme_update_needing_newer_wp(): void {
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $user_id ); // Only super admins have update_core on multisite.
		}
		wp_set_current_user( $user_id );

		$stylesheet = $this->mock_local_woo_theme();
		$this->mock_update_check_products( 456, false );
		$this->mocked_updates[456]['requires'] = '99.0';

		add_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ), 10, 3 );
		try {
			set_site_transient(
				'update_themes',
				(object) array(
					'response' => array(),
					'checked'  => array(),
				)
			);
		} finally {
			remove_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ) );
		}

		$reply = apply_filters( 'upgrader_pre_download', false, '', null, array( 'theme' => $stylesheet ) );

		$this->assertWPError( $reply );
		$this->assertSame( 'woocommerce_update_needs_newer_wp', $reply->get_error_code() );
		$this->assertSame(
			sprintf( 'This update needs WordPress 99.0 or later, and this site runs WordPress %s. Update WordPress first.', wp_get_wp_version() ),
			$reply->get_error_message(),
			'The error is plain text, since callers may show it as text.'
		);
	}

	/**
	 * @testdox An update that needs a newer WordPress is stopped even when another callback serves the package first.
	 */
	public function test_pre_download_blocks_update_before_early_package_callback(): void {
		$stylesheet = $this->mock_local_woo_theme();
		$this->mock_update_check_products( 456, false );
		$this->mocked_updates[456]['requires'] = '99.0';

		add_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ), 10, 3 );
		try {
			set_site_transient(
				'update_themes',
				(object) array(
					'response' => array(),
					'checked'  => array(),
				)
			);
		} finally {
			remove_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ) );
		}

		$serve_package = static function ( $reply ) {
			return false === $reply ? '/tmp/served-package.zip' : $reply;
		};
		add_filter( 'upgrader_pre_download', $serve_package, 5 );
		try {
			$reply = apply_filters( 'upgrader_pre_download', false, '', null, array( 'theme' => $stylesheet ) );
		} finally {
			remove_filter( 'upgrader_pre_download', $serve_package, 5 );
		}

		$this->assertWPError( $reply );
		$this->assertSame( 'woocommerce_update_needs_newer_wp', $reply->get_error_code() );
	}

	/**
	 * @testdox A download that isn't a plugin or theme update, or that another callback already answered, is left alone.
	 */
	public function test_pre_download_leaves_other_downloads_alone(): void {
		$earlier_error = new WP_Error( 'earlier', 'Set by another callback.' );

		$this->assertFalse( WC_Helper_Updater::block_update_needing_newer_wp( false, 'https://example.com/package.zip', null, array( 'type' => 'plugin' ) ) );
		$this->assertSame( $earlier_error, WC_Helper_Updater::block_update_needing_newer_wp( $earlier_error, 'https://example.com/package.zip', null, array( 'plugin' => 'any/any.php' ) ) );
	}

	/**
	 * WooCommerce versions a store could run, the requirement an update reports, and what's unmet.
	 *
	 * @return array
	 */
	public function wc_requirement_cases(): array {
		return array(
			'older store'                      => array( '10.2.0', '10.3', '10.3' ),
			'store on the required version'    => array( '10.3.0', '10.3', '' ),
			'store on a newer version'         => array( '10.10.0', '10.9', '' ),
			'store on a beta of the required'  => array( '10.3.0-beta.1', '10.3', '' ),
			'store on a dev build of required' => array( '10.3.0-dev', '10.3.0', '' ),
			'requirement is a pre-release'     => array( '10.2.0', '10.3-RC1', '10.3-RC1' ),
			'padded requirement'               => array( '10.2.0', ' 10.3 ', '10.3' ),
			'number requirement'               => array( '10.2.0', 11, '11' ),
			'no requirement'                   => array( '10.2.0', null, '' ),
			'empty requirement'                => array( '10.2.0', '', '' ),
			'not a version'                    => array( '10.2.0', 'latest', '' ),
			'version with text'                => array( '10.2.0', '10.3 or later', '' ),
			'array'                            => array( '10.2.0', array( '10.3' ), '' ),
		);
	}

	/**
	 * @testdox The WooCommerce requirement an update reports is unmet only when the store runs an older WooCommerce: $_dataName.
	 * @dataProvider wc_requirement_cases
	 *
	 * @param string $store_version WooCommerce version the store runs.
	 * @param mixed  $requires_wc   Raw value the update reports for requires_wc, or null for none.
	 * @param string $expected      The unmet requirement, or an empty string.
	 */
	public function test_get_unmet_wc_requirement( string $store_version, $requires_wc, string $expected ): void {
		$data = null === $requires_wc ? array() : array( 'requires_wc' => $requires_wc );

		$this->with_wc_version(
			$store_version,
			function () use ( $data, $expected ) {
				$this->assertSame( $expected, WC_Helper_Updater::get_unmet_wc_requirement( $data ), 'Update-check data' );
				$this->assertSame( $expected, WC_Helper_Updater::get_unmet_wc_requirement( (object) $data ), 'A plugin update offer' );
			}
		);
	}

	/**
	 * @testdox A plugin update that needs a newer WooCommerce carries the requirement but no package, so it can't be installed or forced.
	 */
	public function test_transient_update_plugins_withholds_package_needing_newer_wc(): void {
		$filename = $this->mock_local_woo_plugin();
		$this->mock_update_check_products( 123, true );
		$this->mocked_updates[123]['requires_wc'] = '99.0';
		$this->mock_update_package( 'https://woocommerce.com/package.zip' );

		$item = (array) $this->build_plugin_update_transient()->response[ $filename ];

		$this->assertSame( '99.0', $item['requires_wc'] ?? null );
		$this->assertSame( '', $item['package'], 'Without a package, core offers no "update now" link' );
		$this->assertTrue( $item['requires_wc_unmet'] ?? false, 'A held-back update is marked, so it can be found after a WooCommerce update' );
		$this->assertArrayNotHasKey( 'autoupdate', $item, 'An update that needs a newer WooCommerce must not be forced' );
	}

	/**
	 * @testdox A plugin update whose WooCommerce requirement the store meets, or that has none, keeps its package.
	 * @testWith ["1.0"]
	 *           [null]
	 *
	 * @param string|null $requires_wc WooCommerce version the update needs, or null for none.
	 */
	public function test_transient_update_plugins_keeps_package_when_wc_requirement_is_met( ?string $requires_wc ): void {
		$filename = $this->mock_local_woo_plugin();
		$this->mock_update_check_products( 123, true );
		if ( null !== $requires_wc ) {
			$this->mocked_updates[123]['requires_wc'] = $requires_wc;
		}
		$this->mock_update_package( 'https://woocommerce.com/package.zip' );

		$item = (array) $this->build_plugin_update_transient()->response[ $filename ];

		$this->assertSame( $requires_wc, $item['requires_wc'] ?? null );
		$this->assertSame( 'https://woocommerce.com/package.zip', $item['package'] );
		$this->assertArrayNotHasKey( 'requires_wc_unmet', $item );
		$this->assertTrue( $item['autoupdate'] ?? false, 'A forced update the store can run should stay forced' );
	}

	/**
	 * @testdox A theme update that needs a newer WooCommerce carries the requirement but no package.
	 */
	public function test_transient_update_themes_withholds_package_needing_newer_wc(): void {
		$stylesheet = $this->mock_local_woo_theme();
		$this->mock_update_check_products( 456, true );
		$this->mocked_updates[456]['requires_wc'] = '99.0';
		$this->mock_update_package( 'https://woocommerce.com/package.zip' );

		add_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ), 10, 3 );
		try {
			$transient = WC_Helper_Updater::transient_update_themes(
				(object) array(
					'response' => array(),
					'checked'  => array(),
				)
			);
		} finally {
			remove_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ) );
		}

		$item = $transient->response[ $stylesheet ];

		$this->assertSame( '99.0', $item['requires_wc'] ?? null );
		$this->assertSame( '', $item['package'] );
		$this->assertArrayNotHasKey( 'autoupdate', $item );
	}

	/**
	 * Auto-update decisions for a plugin update offer that has a WooCommerce requirement, and what the filters should leave.
	 *
	 * @return array
	 */
	public function auto_update_offers_with_wc_requirement(): array {
		return array(
			'Woo update needing a newer WooCommerce'     => array( true, true, '99.0', false ),
			'Woo update the store meets'                 => array( true, true, '1.0', true ),
			'Woo update without a requirement'           => array( true, true, null, true ),
			'another plugin needing a newer WooCommerce' => array( false, true, '99.0', true ),
			'undecided Woo update needing a newer WooCommerce' => array( true, null, '99.0', null ),
			'Woo update already turned off'              => array( true, false, '99.0', false ),
		);
	}

	/**
	 * @testdox An auto-update to a WooCommerce.com plugin version that needs a newer WooCommerce is skipped: $_dataName.
	 * @dataProvider auto_update_offers_with_wc_requirement
	 *
	 * @param bool        $is_woo      Whether the offer is for the local WooCommerce.com plugin.
	 * @param bool|null   $update      Decision passed into the filter.
	 * @param string|null $requires_wc WooCommerce version the offer needs, or null for none.
	 * @param bool|null   $expected    Decision expected after the filter.
	 */
	public function test_auto_update_plugin_skips_update_needing_newer_wc( bool $is_woo, ?bool $update, ?string $requires_wc, ?bool $expected ): void {
		$filename = $this->mock_local_woo_plugin();

		$item = (object) array(
			'plugin'      => $is_woo ? $filename : 'another-plugin/another-plugin.php',
			'new_version' => '2.0.0',
			'autoupdate'  => true,
		);
		if ( null !== $requires_wc ) {
			$item->requires_wc = $requires_wc;
		}

		$this->assertSame( $expected, WC_Helper_Updater::skip_auto_update_needing_newer_wc( $update, $item ) );
	}

	/**
	 * @testdox Another auto-update callback can't switch back on a plugin or theme update that needs a newer WooCommerce.
	 */
	public function test_auto_update_skip_for_wc_requirement_runs_after_other_callbacks(): void {
		$plugin = (object) array(
			'plugin'      => $this->mock_local_woo_plugin(),
			'new_version' => '2.0.0',
			'requires_wc' => '99.0',
		);
		$theme  = (object) array(
			'theme'       => $this->mock_local_woo_theme(),
			'new_version' => '2.0.0',
			'requires_wc' => '99.0',
		);

		add_filter( 'auto_update_plugin', '__return_true', 999 );
		add_filter( 'auto_update_theme', '__return_true', 999 );
		try {
			$this->assertFalse( apply_filters( 'auto_update_plugin', true, $plugin ) );
			$this->assertFalse( apply_filters( 'auto_update_theme', true, $theme ) );
		} finally {
			remove_filter( 'auto_update_plugin', '__return_true', 999 );
			remove_filter( 'auto_update_theme', '__return_true', 999 );
		}
	}

	/**
	 * @testdox The plugin update row explains an update that needs a newer WooCommerce, with a link for users who can update it.
	 * @testWith ["administrator", true]
	 *           ["editor", false]
	 *
	 * @param string $role      Role of the current user.
	 * @param bool   $with_link Whether the Update WooCommerce link is expected.
	 */
	public function test_update_row_explains_update_needing_newer_wc( string $role, bool $with_link ): void {
		$user_id = self::factory()->user->create( array( 'role' => $role ) );
		if ( is_multisite() && 'administrator' === $role ) {
			grant_super_admin( $user_id ); // Only super admins have update_plugins on multisite.
		}
		wp_set_current_user( $user_id );

		ob_start();
		WC_Helper_Updater::display_notice_for_update_needing_newer_wc( array(), (object) array( 'requires_wc' => '99.0' ) );
		$output = ob_get_clean();

		$this->assertStringContainsString( 'This update needs WooCommerce 99.0 or later, and this store runs WooCommerce ' . WC()->version . '.', $output );
		$this->assertSame( $with_link, str_contains( $output, 'update-core.php' ), 'Only users who can update plugins should get the link' );
	}

	/**
	 * @testdox The plugin update row adds nothing when the store meets the update's WooCommerce requirement.
	 * @testWith ["1.0"]
	 *           [""]
	 *
	 * @param string $requires_wc WooCommerce version the update needs.
	 */
	public function test_update_row_is_quiet_when_wc_requirement_is_met( string $requires_wc ): void {
		ob_start();
		WC_Helper_Updater::display_notice_for_update_needing_newer_wc( array(), (object) array( 'requires_wc' => $requires_wc ) );

		$this->assertSame( '', ob_get_clean() );
	}

	/**
	 * Update downloads for a plugin offer with a WooCommerce requirement, and whether the download should be stopped.
	 *
	 * @return array
	 */
	public function pre_download_offers_with_wc_requirement(): array {
		return array(
			'Woo update needing a newer WooCommerce'     => array( true, '99.0', true ),
			'Woo update the store meets'                 => array( true, '1.0', false ),
			'Woo update without a requirement'           => array( true, null, false ),
			'another plugin needing a newer WooCommerce' => array( false, '99.0', false ),
		);
	}

	/**
	 * @testdox Downloading a WooCommerce.com plugin update that needs a newer WooCommerce is stopped with a plain-text error: $_dataName.
	 * @dataProvider pre_download_offers_with_wc_requirement
	 *
	 * @param bool        $is_woo       Whether the offer is for the local WooCommerce.com plugin.
	 * @param string|null $requires_wc  WooCommerce version the offer needs, or null for none.
	 * @param bool        $expect_error Whether the download should be stopped with an error.
	 */
	public function test_pre_download_blocks_plugin_update_needing_newer_wc( bool $is_woo, ?string $requires_wc, bool $expect_error ): void {
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $user_id );
		}
		wp_set_current_user( $user_id );

		$woo_filename   = $this->mock_local_woo_plugin();
		$other_filename = 'another-plugin/another-plugin.php';
		$this->mock_update_check_products( 123, false );
		if ( null !== $requires_wc ) {
			$this->mocked_updates[123]['requires_wc'] = $requires_wc;
		}

		add_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ), 10, 3 );
		try {
			set_site_transient(
				'update_plugins',
				(object) array(
					'response'  => array(
						$other_filename => (object) array(
							'plugin'      => $other_filename,
							'new_version' => '2.0.0',
							'requires_wc' => $requires_wc,
						),
					),
					'no_update' => array(),
				)
			);
		} finally {
			remove_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ) );
		}

		$reply = apply_filters( 'upgrader_pre_download', false, '', null, array( 'plugin' => $is_woo ? $woo_filename : $other_filename ) );

		if ( $expect_error ) {
			$this->assertWPError( $reply );
			$this->assertSame( 'incompatible_wc_required_version', $reply->get_error_code() );
			$this->assertSame(
				sprintf( 'This update needs WooCommerce 99.0 or later, and this store runs WooCommerce %s. Update WooCommerce first.', WC()->version ),
				$reply->get_error_message(),
				'The error is plain text, since callers may show it as text.'
			);
		} else {
			$this->assertFalse( $reply );
		}
	}

	/**
	 * @testdox Downloading a WooCommerce.com theme update that needs a newer WooCommerce is stopped.
	 */
	public function test_pre_download_blocks_theme_update_needing_newer_wc(): void {
		$stylesheet = $this->mock_local_woo_theme();
		$this->mock_update_check_products( 456, false );
		$this->mocked_updates[456]['requires_wc'] = '99.0';

		add_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ), 10, 3 );
		try {
			set_site_transient(
				'update_themes',
				(object) array(
					'response' => array(),
					'checked'  => array(),
				)
			);
		} finally {
			remove_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ) );
		}

		$reply = apply_filters( 'upgrader_pre_download', false, '', null, array( 'theme' => $stylesheet ) );

		$this->assertWPError( $reply );
		$this->assertSame( 'incompatible_wc_required_version', $reply->get_error_code() );
	}

	/**
	 * @testdox The Themes screen explains a WooCommerce.com theme update that needs a newer WooCommerce, and leaves other themes alone.
	 */
	public function test_themes_screen_explains_update_needing_newer_wc(): void {
		$stylesheet = $this->mock_local_woo_theme();
		$this->mock_update_check_products( 456, false );
		$this->mocked_updates[456]['requires_wc'] = '99.0';

		add_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ), 10, 3 );
		try {
			set_site_transient(
				'update_themes',
				(object) array(
					'response' => array(
						'other-theme' => array(
							'theme'       => 'other-theme',
							'requires_wc' => '99.0',
						),
					),
					'checked'  => array(),
				)
			);
		} finally {
			remove_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ) );
		}

		$themes = apply_filters(
			'wp_prepare_themes_for_js',
			array(
				$stylesheet   => array( 'update' => '<p>Core text.</p>' ),
				'other-theme' => array( 'update' => '<p>Core text.</p>' ),
			)
		);

		$this->assertStringStartsWith( '<p>Core text.</p><p>This update needs WooCommerce 99.0 or later', $themes[ $stylesheet ]['update'] );
		$this->assertSame( '<p>Core text.</p>', $themes['other-theme']['update'], 'A theme that is not from WooCommerce.com should be left alone' );
	}

	/**
	 * Update offers, and the text the auto-updates column should show for each.
	 *
	 * @return array
	 */
	public function auto_update_time_offers(): array {
		$scheduled  = 'Automatic update scheduled in 5 hours.';
		$needs_wp   = 'Automatic update on hold until WordPress is updated.';
		$needs_wc   = 'Automatic update on hold until WooCommerce is updated.';
		$needs_both = 'Automatic update on hold until WordPress and WooCommerce are updated.';

		return array(
			'Woo update needing a newer WordPress'     => array( true, array( 'requires' => '99.0' ), $needs_wp ),
			'Woo update needing a newer WooCommerce'   => array( true, array( 'requires_wc' => '99.0' ), $needs_wc ),
			'Woo update needing both'                  => array(
				true,
				array(
					'requires'    => '99.0',
					'requires_wc' => '99.0',
				),
				$needs_both,
			),
			'Woo update the site meets'                => array(
				true,
				array(
					'requires'    => '1.0',
					'requires_wc' => '1.0',
				),
				$scheduled,
			),
			'Woo update without a requirement'         => array( true, array(), $scheduled ),
			'another plugin needing a newer WordPress' => array( false, array( 'requires' => '99.0' ), $scheduled ),
		);
	}

	/**
	 * @testdox The Plugins screen says when a WooCommerce.com auto-update is on hold, and keeps the rest of the cell: $_dataName.
	 * @dataProvider auto_update_time_offers
	 *
	 * @param bool   $is_woo   Whether the cell is for the local WooCommerce.com plugin.
	 * @param array  $offer    Keys the update offer adds to the plugin data.
	 * @param string $expected Text expected in the cell.
	 */
	public function test_plugins_screen_says_when_auto_update_is_on_hold( bool $is_woo, array $offer, string $expected ): void {
		$this->let_auto_updates_run();
		$woo_plugin  = $this->mock_local_woo_plugin();
		$plugin_file = $is_woo ? $woo_plugin : 'another-plugin/another-plugin.php';
		$cell        = '<a href="plugins.php?action=enable-auto-update" class="toggle-auto-update"><span class="label">Enable auto-updates</span></a><div class="auto-update-time hidden">%s</div>';

		$html = apply_filters( 'plugin_auto_update_setting_html', sprintf( $cell, 'Automatic update scheduled in 5 hours.' ), $plugin_file, $offer );

		$this->assertSame( sprintf( $cell, $expected ), $html );
	}

	/**
	 * @testdox The network and single-site Themes screens get the on-hold text for a WooCommerce.com theme, and not for another theme.
	 * @testWith [{"requires": "99.0"}, "Automatic update on hold until WordPress is updated."]
	 *           [{"requires_wc": "99.0"}, "Automatic update on hold until WooCommerce is updated."]
	 *
	 * @param array  $offer    Requirement in the update offer.
	 * @param string $expected Text expected for the WooCommerce.com theme.
	 */
	public function test_themes_screens_say_when_auto_update_is_on_hold( array $offer, string $expected ): void {
		$this->let_auto_updates_run();
		$stylesheet = $this->mock_local_woo_theme();
		$cell       = '<div class="auto-update-time">%s</div>';
		$core_cell  = sprintf( $cell, 'Automatic update scheduled in 5 hours.' );

		add_filter(
			'pre_site_transient_update_themes',
			static function () use ( $stylesheet, $offer ) {
				return (object) array(
					'response' => array(
						$stylesheet   => $offer,
						'other-theme' => $offer,
					),
				);
			}
		);

		$this->assertSame( sprintf( $cell, $expected ), apply_filters( 'theme_auto_update_setting_html', $core_cell, $stylesheet, wp_get_theme( $stylesheet ) ) );
		$this->assertSame( $core_cell, apply_filters( 'theme_auto_update_setting_html', $core_cell, 'other-theme', wp_get_theme( 'other-theme' ) ) );

		$themes = apply_filters(
			'wp_prepare_themes_for_js',
			array(
				$stylesheet   => array( 'id' => $stylesheet ),
				'other-theme' => array( 'id' => 'other-theme' ),
			)
		);

		$this->assertSame( $expected, $themes[ $stylesheet ]['wcAutoUpdateOnHold'] ?? null );
		$this->assertArrayNotHasKey( 'wcAutoUpdateOnHold', $themes['other-theme'] );
	}

	/**
	 * @testdox WordPress's message that automatic updates can't run on the site isn't replaced.
	 * @testWith ["automatic_updates_is_vcs_checkout", true, 1]
	 *           ["request_filesystem_credentials", false, 4]
	 *
	 * @param string $filter      Filter that decides whether the site can run automatic updates.
	 * @param bool   $value       Value that stops them.
	 * @param int    $context_arg Position of the checked directory in the filter's arguments.
	 */
	public function test_message_that_auto_updates_cannot_run_is_kept( string $filter, bool $value, int $context_arg ): void {
		if ( version_compare( get_bloginfo( 'version' ), '7.2', '<' ) ) {
			$this->markTestSkipped( 'WordPress shows these messages since 7.2.' );
		}

		$this->let_auto_updates_run();
		$contexts = array();
		add_filter(
			$filter,
			static function ( ...$args ) use ( &$contexts, $value, $context_arg ) {
				$contexts[] = $args[ $context_arg ];
				return $value;
			},
			20,
			$context_arg + 1
		);

		$stylesheet = $this->mock_local_woo_theme();
		$offer      = array( 'requires_wc' => '99.0' );
		$cell       = '<div class="auto-update-time">Automatic update will not run.</div>';
		add_filter(
			'pre_site_transient_update_themes',
			static function () use ( $stylesheet, $offer ) {
				return (object) array( 'response' => array( $stylesheet => $offer ) );
			}
		);

		$this->assertSame( $cell, apply_filters( 'plugin_auto_update_setting_html', $cell, $this->mock_local_woo_plugin(), $offer ) );
		$this->assertSame( $cell, apply_filters( 'theme_auto_update_setting_html', $cell, $stylesheet, wp_get_theme( $stylesheet ) ) );

		$template = '<span class="auto-update-time hidden"><# } #><br />Automatic update will not run.</span>';
		$this->assertSame( $template, apply_filters( 'theme_auto_update_setting_template', $template ) );

		$this->assertSame( array( WP_PLUGIN_DIR, get_theme_root(), get_theme_root() ), $contexts );
	}

	/**
	 * @testdox WordPress still prints the update time in the element the on-hold text replaces.
	 * @testWith ["class-wp-plugins-list-table.php"]
	 *           ["class-wp-ms-themes-list-table.php"]
	 *
	 * @param string $file List table file.
	 */
	public function test_wordpress_prints_update_time_in_expected_element( string $file ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local WordPress file.
		$this->assertStringContainsString( '<div class="auto-update-time%s">%s</div>', file_get_contents( ABSPATH . 'wp-admin/includes/' . $file ) );
	}

	/**
	 * Makes the site look able to run automatic updates, whatever the test environment's file owner and checkout are.
	 */
	private function let_auto_updates_run(): void {
		add_filter( 'automatic_updates_is_vcs_checkout', '__return_false' );
		add_filter( 'request_filesystem_credentials', '__return_true' );
	}

	/**
	 * @testdox The theme details template prints a theme's on-hold text, and WordPress's own text for a theme without one.
	 */
	public function test_theme_template_prints_auto_update_on_hold_text(): void {
		$this->let_auto_updates_run();

		// The function that returns the template can't be loaded without rendering the screen, so this filters its source.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local WordPress file.
		$source = file_get_contents( ABSPATH . 'wp-admin/themes.php' );
		$this->assertSame( 1, preg_match( '~<br />(.*wp_get_auto_update_message\(.*)</span>~', $source, $matches ), 'WordPress should print the update time in the template' );
		$message = $matches[1];

		$this->assertSame(
			str_replace( $message, "<# if ( data.wcAutoUpdateOnHold ) { #>{{ data.wcAutoUpdateOnHold }}<# } else { #>{$message}<# } #>", $source ),
			apply_filters( 'theme_auto_update_setting_template', $source )
		);
	}

	/**
	 * @testdox Auto-update markup without the expected element, or that isn't a string, is left alone.
	 * @testWith ["<p class=\"custom\">Managed by your host.</p>"]
	 *           ["<div class=\"auto-update-time\"> <span>Managed by your host.</span></div>"]
	 *           ["<span class=\"auto-update-time hidden\"><# } #><br /></span>Managed by your host."]
	 *           ["<span class=\"auto-update-time hidden\"><# } #><br /> <span>Managed by your host.</span></span>"]
	 *           [null]
	 *
	 * @param mixed $markup Value another callback returned.
	 */
	public function test_unexpected_auto_update_markup_is_left_alone( $markup ): void {
		$this->let_auto_updates_run();
		$plugin_file = $this->mock_local_woo_plugin();

		$this->assertSame( $markup, apply_filters( 'plugin_auto_update_setting_html', $markup, $plugin_file, array( 'requires' => '99.0' ) ) );
		$this->assertSame( $markup, apply_filters( 'theme_auto_update_setting_template', $markup ) );
	}

	/**
	 * @testdox The plugin row doesn't ask for the Update Manager when the update needs a newer WooCommerce.
	 */
	public function test_plugin_row_skips_update_manager_message_for_update_needing_newer_wc(): void {
		ob_start();
		WC_Helper_Updater::add_install_marketplace_plugin_message(
			array(),
			(object) array(
				'package'     => '',
				'requires_wc' => '99.0',
			)
		);

		$this->assertSame( '', ob_get_clean() );
	}

	/**
	 * @testdox The WooCommerce version is part of the update-check cache key, so updating WooCommerce asks the server again.
	 */
	public function test_update_check_cache_key_includes_wc_version(): void {
		$payload = array(
			123 => array(
				'product_id' => 123,
				'file_id'    => 'abc123',
				'version'    => '1.0.0',
			),
		);

		// A response cached while the store ran an older WooCommerce, which WooCommerce.com may have filtered for it.
		$cached_data = array(
			'hash'     => md5( wp_json_encode( array( $payload, '1.0.0' ) ) ),
			'updated'  => time(),
			'products' => array(),
			'errors'   => array(),
		);
		set_transient( '_woocommerce_helper_updates', $cached_data, HOUR_IN_SECONDS );

		$this->mock_update_check_products( 123, false );
		add_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ), 10, 3 );
		try {
			$result = $this->call_update_check( $payload );
		} finally {
			remove_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ) );
		}

		$this->assertArrayHasKey( 123, $result, 'A response cached for another WooCommerce version must not be served' );
	}

	/**
	 * Builds the plugin update transient with the mocked update-check response.
	 *
	 * @return object The transient.
	 */
	private function build_plugin_update_transient() {
		add_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ), 10, 3 );
		try {
			return WC_Helper_Updater::transient_update_plugins(
				(object) array(
					'response'  => array(),
					'no_update' => array(),
				)
			);
		} finally {
			remove_filter( 'pre_http_request', array( $this, 'mock_helper_api_response' ) );
		}
	}

	/**
	 * Runs a callback while WC()->version reports another version.
	 *
	 * @param string   $version  The WooCommerce version to report.
	 * @param callable $callback The callback to run.
	 */
	private function with_wc_version( string $version, callable $callback ): void {
		$original     = WC()->version;
		WC()->version = $version;
		try {
			$callback();
		} finally {
			WC()->version = $original;
		}
	}

	/**
	 * Makes WC_Helper::get_local_woo_plugins() report a single Woo plugin, without touching the filesystem.
	 *
	 * @return string The plugin file name.
	 */
	private function mock_local_woo_plugin(): string {
		$filename = 'woo-test-plugin/woo-test-plugin.php';

		wp_cache_set(
			'plugins',
			array(
				'' => array(
					$filename => array(
						'Name'    => 'Woo Test Plugin',
						'Version' => '1.0.0',
						'Woo'     => '123:abc123',
					),
				),
			),
			'plugins'
		);

		return $filename;
	}

	/**
	 * Makes WC_Helper::get_local_woo_themes() report a single Woo theme, from a fixture theme root.
	 *
	 * @return string The theme stylesheet.
	 */
	private function mock_local_woo_theme(): string {
		$stylesheet       = 'woo-test-theme';
		$this->theme_root = untrailingslashit( get_temp_dir() ) . '/wc-helper-updater-themes';

		wp_mkdir_p( $this->theme_root . '/' . $stylesheet );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture written to the temp directory.
		file_put_contents(
			$this->theme_root . '/' . $stylesheet . '/style.css',
			"/*\nTheme Name: Woo Test Theme\nVersion: 1.0.0\nWoo: 456:def456\n*/\n"
		);

		// WP_Theme reports a theme without an index.php as broken, and wp_get_themes() then skips it.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture written to the temp directory.
		file_put_contents( $this->theme_root . '/' . $stylesheet . '/index.php', "<?php\n" );

		register_theme_directory( $this->theme_root );
		wp_clean_themes_cache();

		return $stylesheet;
	}

	/**
	 * Sets the products the mocked update-check response returns.
	 *
	 * @param int  $product_id The Woo product id to return an update for.
	 * @param bool $forced     Whether the product is flagged for a forced auto-update.
	 */
	private function mock_update_check_products( int $product_id, bool $forced ): void {
		$product = array(
			'version'        => '2.0.0',
			'url'            => 'https://woocommerce.com/products/test',
			'package'        => '',
			'slug'           => 'test-plugin',
			'upgrade_notice' => '',
		);

		if ( $forced ) {
			$product['autoupdate'] = true;
		}

		$this->mocked_updates = array( $product_id => $product );
	}

	/**
	 * Sets the raw value the mocked update-check response reports for autoupdate.
	 *
	 * @param int   $product_id The Woo product id to return an update for.
	 * @param mixed $flag       Raw value reported for autoupdate.
	 */
	private function mock_update_check_autoupdate_flag( int $product_id, $flag ): void {
		$this->mock_update_check_products( $product_id, false );
		$this->mocked_updates[ $product_id ]['autoupdate'] = $flag;
	}

	/**
	 * Sets the package on the update item, the way the Woo Update Manager plugin does.
	 *
	 * @param string $package The package to set.
	 */
	private function mock_update_package( string $package ): void {
		add_filter(
			'update_woo_com_subscription_details',
			function ( $item ) use ( $package ) {
				$item['package'] = $package;

				return $item;
			}
		);
	}

	/**
	 * Keep fixture transient writes from contacting the public update service.
	 */
	private function mock_plugin_row_update_check(): void {
		$this->http_responder = static function ( $request, $url ) {
			if ( 'POST' !== ( $request['method'] ?? '' ) || 'https://woocommerce.com/wp-json/helper/1.0/update-check-public' !== $url ) {
				return false;
			}

			return array(
				'response' => array( 'code' => 200 ),
				'body'     => wp_json_encode( array() ),
			);
		};
	}

	/**
	 * Mock WC_Helper_API response for testing.
	 *
	 * @param false|array|WP_Error $preempt A preemptive return value of an HTTP request.
	 * @param array                $args HTTP request arguments.
	 * @param string               $url The request URL.
	 * @return array Mocked response.
	 */
	public function mock_helper_api_response( $preempt, $args, $url ) {
		// Only mock WooCommerce.com API calls.
		if ( strpos( $url, 'woocommerce.com' ) === false && strpos( $url, 'api.woocommerce.com' ) === false ) {
			return $preempt;
		}

		$request_body                  = json_decode( $args['body'] ?? '', true );
		$this->mocked_request_products = $request_body['products'] ?? null;

		return array(
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'body'     => wp_json_encode( $this->mocked_updates ),
		);
	}

	/**
	 * @testdox Plugins without a subscription lists an active Woo plugin the account holds no subscription for.
	 */
	public function test_plugins_without_subscription_lists_unsubscribed_plugin(): void {
		$plugin_file = $this->mock_active_woo_plugin();
		$this->set_connected_subscriptions( array( $this->subscription( array( 'product_id' => 999 ) ) ) );

		$plugins = WC_Helper_Updater::get_plugins_without_subscription();

		$this->assertSame( array( $plugin_file ), array_keys( $plugins ), 'A plugin with no subscription for its product should be listed.' );
	}

	/**
	 * @testdox Plugins without a subscription skips a plugin the account holds any subscription for, even an expired one.
	 * @testWith [false]
	 *           [true]
	 *
	 * @param bool $expired Whether the subscription has expired.
	 */
	public function test_plugins_without_subscription_skips_subscribed_plugin( bool $expired ): void {
		$this->mock_active_woo_plugin();
		$this->set_connected_subscriptions( array( $this->subscription( array( 'expired' => $expired ) ) ) );

		$this->assertSame( array(), WC_Helper_Updater::get_plugins_without_subscription(), 'A plugin with a subscription should not be listed.' );
	}

	/**
	 * @testdox Plugins without a subscription skips inactive plugins.
	 */
	public function test_plugins_without_subscription_skips_inactive_plugin(): void {
		$this->mock_local_woo_plugin();
		update_option( 'active_plugins', array() );
		$this->set_connected_subscriptions( array() );

		$this->assertSame( array(), WC_Helper_Updater::get_plugins_without_subscription(), 'An inactive plugin should not be listed.' );
	}

	/**
	 * @testdox Plugins without a subscription skips the Woo Update Manager.
	 */
	public function test_plugins_without_subscription_skips_update_manager(): void {
		$plugin_file = WC_Woo_Update_Manager_Plugin::WOO_UPDATE_MANAGER_PLUGIN_MAIN_FILE;
		wp_cache_set(
			'plugins',
			array(
				'' => array(
					$plugin_file => array(
						'Name'    => 'WooCommerce.com Update Manager',
						'Version' => '1.0.0',
						'Woo'     => '18734002369816:abc123',
					),
				),
			),
			'plugins'
		);
		update_option( 'active_plugins', array( $plugin_file ) );
		$this->set_connected_subscriptions( array() );

		$this->assertSame( array(), WC_Helper_Updater::get_plugins_without_subscription(), 'The Update Manager delivers updates and should never be listed.' );
	}

	/**
	 * @testdox Plugins without a subscription lists every active Woo plugin when the store is not connected.
	 */
	public function test_plugins_without_subscription_lists_all_when_disconnected(): void {
		$plugin_file = $this->mock_active_woo_plugin();
		$this->set_subscriptions( array( $this->subscription() ) );

		$plugins = WC_Helper_Updater::get_plugins_without_subscription();

		$this->assertSame( array( $plugin_file ), array_keys( $plugins ), 'A store that is not connected has no subscription for any extension.' );
	}

	/**
	 * @testdox Plugins without a subscription is null while a connected store's last subscriptions fetch is failing.
	 * @testWith [429]
	 *           [500]
	 *
	 * @param int $code HTTP status of the failed fetch.
	 */
	public function test_plugins_without_subscription_is_null_while_the_api_is_failing( int $code ): void {
		$this->mock_active_woo_plugin();
		$this->set_connected_subscriptions( array() );
		set_transient(
			'_woocommerce_helper_subscriptions_api_error',
			array(
				'code'    => $code,
				'message' => 'Error',
			),
			HOUR_IN_SECONDS
		);

		$this->assertNull( WC_Helper_Updater::get_plugins_without_subscription(), 'An empty list after a failed fetch is not proof that no subscription exists.' );
	}

	/**
	 * @testdox Plugins without a subscription is empty when no Woo plugin is active, even while the API is failing.
	 */
	public function test_plugins_without_subscription_is_empty_without_active_plugins_while_the_api_is_failing(): void {
		$this->mock_local_woo_plugin();
		update_option( 'active_plugins', array() );
		$this->set_connected_subscriptions( array() );
		set_transient(
			'_woocommerce_helper_subscriptions_api_error',
			array(
				'code'    => 429,
				'message' => 'Error',
			),
			HOUR_IN_SECONDS
		);

		$this->assertSame( array(), WC_Helper_Updater::get_plugins_without_subscription(), 'With no active plugin to check, the empty list does not depend on the API.' );
	}

	/**
	 * @testdox Plugins without a subscription is null when fetching is not allowed and the list isn't cached.
	 */
	public function test_plugins_without_subscription_is_null_without_cache_when_fetching_is_not_allowed(): void {
		$this->mock_active_woo_plugin();
		WC_Helper_Options::update(
			'auth',
			array(
				'site_id'             => 45,
				'access_token'        => 'token',
				'access_token_secret' => 'secret',
			)
		);
		delete_transient( '_woocommerce_helper_subscriptions' );
		$fail = function () {
			$this->fail( 'No request should be made when fetching is not allowed.' );
		};
		add_filter( 'pre_http_request', $fail );

		$this->assertNull( WC_Helper_Updater::get_plugins_without_subscription( false ), 'Without the list the answer is unknown.' );
	}

	/**
	 * @testdox Plugins without a subscription reads the cached list when fetching is not allowed.
	 */
	public function test_plugins_without_subscription_reads_the_cache_when_fetching_is_not_allowed(): void {
		$plugin_file = $this->mock_active_woo_plugin();
		$this->set_connected_subscriptions( array() );

		$plugins = WC_Helper_Updater::get_plugins_without_subscription( false );

		$this->assertSame( array( $plugin_file ), array_keys( $plugins ), 'A cached list answers without a request.' );
	}

	/**
	 * Makes WC_Helper::get_local_woo_plugins() report a single active Woo plugin.
	 *
	 * @return string The plugin file name.
	 */
	private function mock_active_woo_plugin(): string {
		$plugin_file = $this->mock_local_woo_plugin();
		update_option( 'active_plugins', array( $plugin_file ) );

		return $plugin_file;
	}

	/**
	 * Stand in a subscriptions payload for a store connected to WooCommerce.com.
	 *
	 * @param array $subscriptions Subscription records.
	 * @return void
	 */
	private function set_connected_subscriptions( array $subscriptions ): void {
		$this->set_subscriptions( $subscriptions );
		WC_Helper_Options::update(
			'auth',
			array(
				'site_id'      => 45,
				'access_token' => 'token',
			)
		);
	}

	/**
	 * @testdox The plugin row asks for a download on a local store connected to production WooCommerce.com, and for a one-click install otherwise.
	 *
	 * @testWith ["http://localhost:8888", "https://woocommerce.com/wp-json/helper/1.0", "upload it to update"]
	 *           ["http://localhost:8888", "https://woocommerce.test/wp-json/helper/1.0", "Install WooCommerce.com Update Manager"]
	 *
	 * @param string $home     Store home URL.
	 * @param string $api_base Helper API base URL.
	 * @param string $expected Text the plugin row should contain.
	 */
	public function test_plugin_row_message_offers_download_on_manual_install( string $home, string $api_base, string $expected ): void {
		if ( WC_Woo_Update_Manager_Plugin::is_plugin_installed() ) {
			$this->markTestSkipped( 'The Update Manager is installed in this environment.' );
		}

		$output = $this->with_store_urls(
			$home,
			$api_base,
			static function () {
				ob_start();
				WC_Helper_Updater::add_install_marketplace_plugin_message( array(), (object) array( 'package' => '' ) );
				return ob_get_clean();
			}
		);

		$this->assertStringContainsString( $expected, $output );
	}

	/**
	 * Run a callback with the given home URL and Helper API base.
	 *
	 * @param string   $home     Store home URL.
	 * @param string   $api_base Helper API base URL.
	 * @param callable $callback Code to run.
	 * @return mixed The callback's return value.
	 */
	private function with_store_urls( string $home, string $api_base, callable $callback ) {
		// wp-env defines WP_HOME, so the home option alone doesn't change home_url().
		add_filter(
			'home_url',
			static function () use ( $home ) {
				return $home;
			}
		);
		$api_base_filter = static function () use ( $api_base ) {
			return $api_base;
		};
		add_filter( 'woocommerce_helper_api_base', $api_base_filter );
		WC_Helper_API::load();

		try {
			return $callback();
		} finally {
			// The static API base outlives the hook restore, so reload it without the test's filter.
			remove_filter( 'woocommerce_helper_api_base', $api_base_filter );
			WC_Helper_API::load();
		}
	}
}
