<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Admin;

use Automattic\WooCommerce\Internal\Admin\SiteHealth;
use Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController;
use Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore;
use Automattic\WooCommerce\Internal\ProductDownloads\ApprovedDirectories\Register as Download_Directories;
use Automattic\WooCommerce\Internal\Utilities\FilesystemUtil;
use WC_Admin_Notices;
use WC_Helper_Product;
use WC_Unit_Test_Case;
use WP_Error;
use WP_REST_Request;

/**
 * Tests for the SiteHealth class.
 */
class SiteHealthTest extends WC_Unit_Test_Case {
	/**
	 * The System Under Test.
	 *
	 * @var SiteHealth
	 */
	private SiteHealth $sut;

	/**
	 * Temporary uploads directory created by the current test, if any.
	 *
	 * @var string|null
	 */
	private ?string $temporary_uploads_directory = null;

	/**
	 * Uploaded file paths requested through serve_uploads_directly().
	 *
	 * @var string[]
	 */
	private array $requested_upload_paths = array();

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->sut = new SiteHealth();
		delete_option( 'wc_downloads_approved_directories_mode' );
		WC_Admin_Notices::remove_notice( 'download_directories_sync_complete', true );
	}

	/**
	 * Tear down test fixtures.
	 */
	public function tearDown(): void {
		if ( $this->temporary_uploads_directory ) {
			FilesystemUtil::get_wp_filesystem_direct()->rmdir( $this->temporary_uploads_directory, true );
			$this->temporary_uploads_directory = null;
		}

		delete_option( 'wc_downloads_approved_directories_mode' );
		delete_option( 'woocommerce_file_download_method' );
		WC_Admin_Notices::remove_notice( 'download_directories_sync_complete', true );
		parent::tearDown();
	}

	/**
	 * @testdox Approved download directories check is good when rules are enforced.
	 */
	public function test_approved_download_directories_check_is_good_when_rules_are_enforced(): void {
		wc_get_container()->get( Download_Directories::class )->set_mode( Download_Directories::MODE_ENABLED );

		$result = $this->sut->run_test( 'woocommerce_approved_download_directories_enforcement' );

		$this->assertSame( 'good', $result['status'], 'Enabled approved directory rules should pass the Site Health check.' );
		$this->assertSame( 'WooCommerce approved download directory rules are enforced', $result['label'], 'The result should report that approved directory rules are enforced.' );
	}

	/**
	 * @testdox Approved download directories check recommends enabling rules when they are not enforced.
	 */
	public function test_approved_download_directories_check_recommends_enabling_rules_when_not_enforced(): void {
		$result = $this->sut->run_test( 'woocommerce_approved_download_directories_enforcement' );

		$this->assertSame( 'recommended', $result['status'], 'Disabled approved directory rules should require attention in Site Health.' );
		$this->assertSame( 'WooCommerce approved download directory rules are not enforced', $result['label'], 'The result should report that approved directory rules are not enforced.' );
		$this->assertSame( '<p>Enable approved download directory rules to control which local and remote locations can be used for downloadable product files. This reduces the risk of exposing unintended files or connecting to unapproved remote locations.</p>', $result['description'], 'The result should explain why approved directory rules should be enabled.' );
		$this->assertStringContainsString( 'section=download_urls', $result['actions'], 'The result should link to the approved directory settings.' );
	}

	/**
	 * @testdox Approved download directories check recommends review after synchronization when rules are enforced.
	 */
	public function test_approved_download_directories_check_recommends_review_after_synchronization(): void {
		wc_get_container()->get( Download_Directories::class )->set_mode( Download_Directories::MODE_ENABLED );
		WC_Admin_Notices::add_notice( 'download_directories_sync_complete', true );

		$result = $this->sut->run_test( 'woocommerce_approved_download_directories_sync' );

		$this->assertSame( 'recommended', $result['status'], 'A completed synchronization should require review even when approved directory rules are enforced.' );
		$this->assertSame( 'WooCommerce approved download directories need review', $result['label'], 'The result should prompt the merchant to review synchronized directories.' );
		$this->assertSame( '<p>Approved product download directory synchronization has completed. Review the list to confirm downloadable product files remain protected.</p>', $result['description'], 'The result should describe synchronization completion without claiming that new directories were found.' );
		$this->assertStringContainsString( 'section=download_urls', $result['actions'], 'The result should link to the approved directory settings.' );
		$this->assertStringContainsString( 'wc-hide-notice=download_directories_sync_complete', $result['actions'], 'The result should let the merchant mark the synchronization as reviewed.' );
	}

	/**
	 * @testdox Approved download directories check is good when no synchronization is waiting for review.
	 */
	public function test_approved_download_directories_check_is_good_without_completed_synchronization(): void {
		$result = $this->sut->run_test( 'woocommerce_approved_download_directories_sync' );

		$this->assertSame( 'good', $result['status'], 'No completed synchronization should require review.' );
		$this->assertSame( 'WooCommerce approved download directories do not require review', $result['label'], 'The result should confirm that synchronized directories do not require review.' );
		$this->assertSame( '<p>There is no completed approved download directory synchronization waiting for review.</p>', $result['description'], 'The result should confirm that no synchronization review is pending.' );
	}

	/**
	 * @testdox Order metadata table size check runs during scheduled Site Health checks.
	 */
	public function test_order_meta_table_size_check_runs_during_cron(): void {
		update_option( CustomOrdersTableController::CUSTOM_ORDERS_TABLE_USAGE_ENABLED_OPTION, 'yes' );

		$tests = $this->sut->handle_site_status_tests( array() );

		$this->assertFalse( $tests['direct']['woocommerce_order_meta_table_size']['skip_cron'], 'The order metadata table size check should run during scheduled Site Health checks.' );
		$this->assertTrue( $tests['direct']['woocommerce_template_overrides']['skip_cron'], 'Existing direct checks should remain excluded from scheduled Site Health checks.' );
	}

	/**
	 * @testdox Order metadata table size check uses both the absolute and per-order limits.
	 * @testWith [0, 1000000, "recommended"]
	 *           [5000, 1000000, "recommended"]
	 *           [5000, 4000000, "recommended"]
	 *           [1, 999999, "good"]
	 *           [5001, 1000000, "good"]
	 *           [0, 0, "good"]
	 *
	 * @param int    $order_rows     Estimated rows in the orders table.
	 * @param int    $meta_rows      Estimated rows in the order metadata table.
	 * @param string $expected_status Expected Site Health status.
	 */
	public function test_order_meta_table_size_check_thresholds( int $order_rows, int $meta_rows, string $expected_status ): void {
		update_option( CustomOrdersTableController::CUSTOM_ORDERS_TABLE_USAGE_ENABLED_OPTION, 'yes' );
		$this->use_hpos_table_statistics( $order_rows, $meta_rows );

		$result = $this->sut->run_test( 'woocommerce_order_meta_table_size' );

		$this->assertSame( $expected_status, $result['status'], 'The estimated table row counts should determine the Site Health status.' );
	}

	/**
	 * @testdox Order metadata table size check explains an unusually large table without recommending deletion.
	 */
	public function test_order_meta_table_size_check_explains_unusual_size(): void {
		update_option( CustomOrdersTableController::CUSTOM_ORDERS_TABLE_USAGE_ENABLED_OPTION, 'yes' );
		$this->use_hpos_table_statistics( 44, 49800000 );

		$result = $this->sut->run_test( 'woocommerce_order_meta_table_size' );

		$this->assertSame( 'WooCommerce order metadata table is unusually large', $result['label'], 'The result should describe the table size without claiming duplicate metadata.' );
		$this->assertSame( 'Performance', $result['badge']['label'], 'The result should use the performance badge.' );
		$this->assertSame( '<p>The row counts are 49,800,000 for the order metadata table and 44 for the orders table. These are estimates and may be out of date. Excess order metadata can slow down checkout and order management. Ask your hosting provider or support team to investigate before deleting data.</p>', $result['description'], 'The result should explain the risk and recommend investigation rather than deletion.' );
		$this->assertSame( '', $result['actions'], 'The result should not link to an unsafe generic cleanup action.' );
	}

	/**
	 * @testdox Order metadata table size check is omitted when HPOS is disabled.
	 */
	public function test_order_meta_table_size_check_is_omitted_without_hpos(): void {
		update_option( CustomOrdersTableController::CUSTOM_ORDERS_TABLE_USAGE_ENABLED_OPTION, 'no' );
		$statistics_queries = 0;
		$query_filter       = static function ( $query ) use ( &$statistics_queries ) {
			if ( false !== strpos( $query, 'SHOW TABLE STATUS' ) ) {
				++$statistics_queries;
			}

			return $query;
		};
		add_filter( 'query', $query_filter );

		try {
			$tests  = $this->sut->handle_site_status_tests( array() );
			$result = $this->sut->run_test( 'woocommerce_order_meta_table_size' );
		} finally {
			remove_filter( 'query', $query_filter );
		}

		$this->assertArrayNotHasKey( 'woocommerce_order_meta_table_size', $tests['direct'], 'The HPOS-specific check should be omitted when HPOS is disabled.' );
		$this->assertSame( array(), $result, 'Running the HPOS-specific check should return no result when HPOS is disabled.' );
		$this->assertSame( 0, $statistics_queries, 'The HPOS table statistics query should not run when HPOS is disabled.' );
	}

	/**
	 * @testdox Order metadata table size check is inconclusive when either table's statistics are unavailable.
	 * @testWith [null, null]
	 *           [null, 1000000]
	 *           [1000, null]
	 *
	 * @param int|null $order_rows Estimated rows in the orders table.
	 * @param int|null $meta_rows  Estimated rows in the order metadata table.
	 */
	public function test_order_meta_table_size_check_is_inconclusive_without_statistics( ?int $order_rows, ?int $meta_rows ): void {
		update_option( CustomOrdersTableController::CUSTOM_ORDERS_TABLE_USAGE_ENABLED_OPTION, 'yes' );
		$this->use_hpos_table_statistics( $order_rows, $meta_rows );

		$result = $this->sut->run_test( 'woocommerce_order_meta_table_size' );

		$this->assertSame( 'recommended', $result['status'], 'Unavailable table statistics should be reported as inconclusive.' );
		$this->assertSame( 'WooCommerce could not check the order metadata table size', $result['label'], 'The result should not claim that unavailable statistics were verified.' );
		$this->assertSame( '<p>The database did not return row estimates for the order tables, so WooCommerce could not check the order metadata table size.</p>', $result['description'], 'The result should explain why the table size could not be checked.' );
	}

	/**
	 * @testdox Order metadata table size check is inconclusive when the database returns no status row.
	 */
	public function test_order_meta_table_size_check_is_inconclusive_without_status_row(): void {
		update_option( CustomOrdersTableController::CUSTOM_ORDERS_TABLE_USAGE_ENABLED_OPTION, 'yes' );
		add_filter(
			'query',
			static fn( $query ) => false === strpos( $query, 'SHOW TABLE STATUS' ) ? $query : 'SELECT 1 AS `Rows` FROM DUAL WHERE 1 = 0'
		);

		$result = $this->sut->run_test( 'woocommerce_order_meta_table_size' );

		$this->assertSame( 'recommended', $result['status'], 'A missing status row should be reported as inconclusive.' );
		$this->assertSame( 'WooCommerce could not check the order metadata table size', $result['label'], 'The result should not claim that a missing status row was verified.' );
	}

	/**
	 * @testdox Order metadata table size check ignores other tables matched by the LIKE wildcard.
	 */
	public function test_order_meta_table_size_check_ignores_wildcard_matches(): void {
		update_option( CustomOrdersTableController::CUSTOM_ORDERS_TABLE_USAGE_ENABLED_OPTION, 'yes' );
		$orders_table = OrdersTableDataStore::get_orders_table_name();
		$meta_table   = OrdersTableDataStore::get_meta_table_name();
		$decoy_table  = str_replace( 'wc_orders_meta', 'wc1orders_meta', $meta_table );
		add_filter(
			'query',
			static function ( $query ) use ( $orders_table, $meta_table, $decoy_table ) {
				if ( false === strpos( $query, 'SHOW TABLE STATUS' ) ) {
					return $query;
				}

				if ( false === strpos( $query, 'wc_orders_meta' ) ) {
					return "SELECT '{$orders_table}' AS `Name`, 10 AS `Rows`";
				}

				return "SELECT '{$decoy_table}' AS `Name`, 50000000 AS `Rows` UNION ALL SELECT '{$meta_table}' AS `Name`, 10 AS `Rows`";
			}
		);

		$result = $this->sut->run_test( 'woocommerce_order_meta_table_size' );

		$this->assertSame( 'good', $result['status'], 'Only the row for the exact metadata table should be used.' );
	}

	/**
	 * @testdox Order metadata table size check can read real table statistics.
	 */
	public function test_order_meta_table_size_check_can_read_table_statistics(): void {
		global $wpdb;

		update_option( CustomOrdersTableController::CUSTOM_ORDERS_TABLE_USAGE_ENABLED_OPTION, 'yes' );

		$result = $this->sut->run_test( 'woocommerce_order_meta_table_size' );

		$this->assertSame( '', $wpdb->last_error, 'The table statistics query should be valid for the test database.' );
		$this->assertSame( 'good', $result['status'], 'Real row estimates should be returned and stay under the limits; missing estimates would be reported as inconclusive.' );
	}

	/**
	 * @testdox Upload directory protection check is inconclusive when the HTTP request fails.
	 */
	public function test_uploads_directory_protection_is_inconclusive_for_http_request_error(): void {
		$request_count   = 0;
		$filter_callback = static function ( $_preempt, $_parsed_args, $_url ) use ( &$request_count ) {
			unset( $_preempt, $_parsed_args, $_url );

			++$request_count;

			return new WP_Error( 'http_request_failed', 'Request failed.' );
		};

		add_filter( 'pre_http_request', $filter_callback, 10, 3 );

		$result = $this->sut->run_test( 'woocommerce_uploads_directory_protection' );

		$this->assertSame( 'recommended', $result['status'], 'Request failures should not be reported as a confirmed security failure.' );
		$this->assertSame( 'WooCommerce could not verify uploads directory protection', $result['label'], 'Request failures should report that the result could not be verified.' );

		$first_run_count = $request_count;
		$this->assertGreaterThan( 0, $first_run_count, 'The check should make a request.' );
		$this->sut->run_test( 'woocommerce_uploads_directory_protection' );

		$this->assertSame( 2 * $first_run_count, $request_count, 'Each run should check again instead of reusing an earlier result.' );
	}

	/**
	 * @testdox Upload directory protection check is inconclusive when the HTTP response code is zero.
	 */
	public function test_uploads_directory_protection_is_inconclusive_for_zero_response_code(): void {
		$filter_callback = static function ( $_preempt, $_parsed_args, $_url ) {
			unset( $_preempt, $_parsed_args, $_url );

			return array(
				'headers'  => array(),
				'body'     => '',
				'response' => array(
					'code'    => 0,
					'message' => '',
				),
				'cookies'  => array(),
				'filename' => null,
			);
		};

		add_filter( 'pre_http_request', $filter_callback, 10, 3 );

		$result = $this->sut->run_test( 'woocommerce_uploads_directory_protection' );

		$this->assertSame( 'recommended', $result['status'], 'Missing response codes should not be reported as a confirmed security failure.' );
		$this->assertSame( 'WooCommerce could not verify uploads directory protection', $result['label'], 'Missing response codes should report that the result could not be verified.' );
	}

	/**
	 * @testdox Upload directory protection check links to the manual checks in the web server's guide when it can't verify protection, and only offers them when there is a guide.
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $is_nginx_server Whether the site runs on NGINX, which has a guide, or on a web server without one.
	 */
	public function test_uploads_directory_protection_links_to_manual_checks_when_unverified( bool $is_nginx_server ): void {
		global $is_apache, $is_nginx;

		$was_apache      = $is_apache;
		$was_nginx       = $is_nginx;
		$is_apache       = false; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$is_nginx        = $is_nginx_server; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$filter_callback = static function () {
			return new WP_Error( 'http_request_failed', 'Request failed.' );
		};

		add_filter( 'pre_http_request', $filter_callback );

		try {
			$result = $this->sut->run_test( 'woocommerce_uploads_directory_protection' );
		} finally {
			$is_apache = $was_apache; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			$is_nginx  = $was_nginx; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}

		$this->assertSame( 'WooCommerce could not verify uploads directory protection', $result['label'], 'A failed request should report that the result could not be verified.' );

		if ( $is_nginx_server ) {
			$this->assertStringContainsString( 'using_nginx_server_to_protect_your_uploads_directory/#check-your-configuration', $result['actions'], 'The result should link to the manual checks for NGINX.' );
			$this->assertStringContainsString( 'check it yourself', $result['description'], 'The description should offer the manual checks the link explains.' );
		} else {
			$this->assertStringNotContainsString( 'check it yourself', $result['description'], 'The description should not offer manual checks without a guide that explains them.' );
		}
	}

	/**
	 * @testdox Upload directory protection check is critical when the web server serves uploaded files directly and the store has downloadable products.
	 */
	public function test_uploads_directory_protection_is_critical_when_files_are_served_directly(): void {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_downloadable( true );
		$product->save();

		$directory = $this->use_temporary_uploads_directory();
		$this->serve_uploads_directly();

		$result = $this->sut->run_test( 'woocommerce_uploads_directory_protection' );

		$this->assertSame( 'critical', $result['status'], 'Directly downloadable files should be a confirmed security failure.' );
		$this->assertSame( 'Files in the WooCommerce uploads directory can be accessed directly from the web', $result['label'], 'Directly downloadable files should report that files are exposed.' );
		$this->assertStringStartsWith( $directory . '/woocommerce_uploads/', $this->requested_upload_paths[0], 'The check should request a file in the WooCommerce uploads directory.' );
		$this->assertFileDoesNotExist( $this->requested_upload_paths[0], 'The temporary file should be deleted after the request.' );
	}

	/**
	 * @testdox Upload directory protection check is only critical without downloadable products when the directory holds a file WooCommerce did not add itself.
	 * @testWith [["index.html", ".htaccess", "reports/index.html", "reports/.htaccess", "abc123-GeoLite2-Country.mmdb"], "recommended", "WooCommerce uploads directory is not protected"]
	 *           [["index.html", "reports/wc-customers-report-export-17700000001234.csv"], "critical", "Files in the WooCommerce uploads directory can be accessed directly from the web"]
	 *           [["index.html", "reports/abc123-GeoLite2-Country.mmdb"], "critical", "Files in the WooCommerce uploads directory can be accessed directly from the web"]
	 *
	 * @param string[] $files           Files to put in the WooCommerce uploads directory.
	 * @param string   $expected_status Expected Site Health status.
	 * @param string   $expected_label  Expected Site Health label.
	 */
	public function test_uploads_directory_protection_severity_without_downloadable_products( array $files, string $expected_status, string $expected_label ): void {
		$directory = $this->use_temporary_uploads_directory();

		foreach ( $files as $file ) {
			wp_mkdir_p( dirname( "{$directory}/woocommerce_uploads/{$file}" ) );
			file_put_contents( "{$directory}/woocommerce_uploads/{$file}", 'contents' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}

		$this->serve_uploads_directly();

		$result = $this->sut->run_test( 'woocommerce_uploads_directory_protection' );

		$this->assertSame( $expected_status, $result['status'], 'Severity should depend on whether anything in the directory is at risk.' );
		$this->assertSame( $expected_label, $result['label'], 'The label should match the severity.' );
	}

	/**
	 * @testdox Upload directory protection check explains on Apache that the .htaccess file is probably ignored.
	 */
	public function test_uploads_directory_protection_explains_ignored_htaccess_on_apache(): void {
		global $is_apache;

		$was_apache = $is_apache;
		$is_apache  = true; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$this->serve_uploads_directly();

		try {
			$result = $this->sut->run_test( 'woocommerce_uploads_directory_protection' );
		} finally {
			$is_apache = $was_apache; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}

		$this->assertStringContainsString( 'AllowOverride', $result['description'], 'Apache servers that serve the files should be pointed at their .htaccess setting.' );
		$this->assertStringContainsString( 'using_apache_server_to_protect_your_uploads_directory', $result['actions'], 'Apache servers should get a link to the Apache configuration guide.' );
	}

	/**
	 * @testdox Upload directory protection check asks to check again when it can't tell whether the store has downloadable products.
	 */
	public function test_uploads_directory_protection_asks_to_check_again_while_product_data_is_updated(): void {
		update_option( 'woocommerce_product_lookup_table_is_generating', true );
		$this->use_temporary_uploads_directory();
		$this->serve_uploads_directly();

		$result = $this->sut->run_test( 'woocommerce_uploads_directory_protection' );

		$this->assertSame( 'recommended', $result['status'], 'An empty directory should not be critical while product data is being updated.' );
		$this->assertStringContainsString( 'Check again once the update finishes', $result['description'], 'The description should say why the result may change.' );
	}

	/**
	 * @testdox Upload directory protection check is good when only files in the WooCommerce uploads directory are blocked.
	 * @testWith [403, "Forbidden"]
	 *           [200, "<html><body>Log in</body></html>"]
	 *
	 * @param int    $response_code Response code returned for the file in the WooCommerce uploads directory.
	 * @param string $response_body Response body returned for the file in the WooCommerce uploads directory.
	 */
	public function test_uploads_directory_protection_is_good_when_files_are_not_served( int $response_code, string $response_body ): void {
		$uploads         = wp_get_upload_dir();
		$filter_callback = static function ( $_preempt, $_parsed_args, $url ) use ( $uploads, $response_code, $response_body ) {
			unset( $_preempt, $_parsed_args );

			$is_blocked = false !== strpos( $url, '/woocommerce_uploads/' );

			return array(
				'headers'  => array(),
				'body'     => $is_blocked ? $response_body : file_get_contents( str_replace( $uploads['baseurl'], $uploads['basedir'], $url ) ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				'response' => array(
					'code'    => $is_blocked ? $response_code : 200,
					'message' => '',
				),
				'cookies'  => array(),
				'filename' => null,
			);
		};

		add_filter( 'pre_http_request', $filter_callback, 10, 3 );

		$result = $this->sut->run_test( 'woocommerce_uploads_directory_protection' );

		$this->assertSame( 'good', $result['status'], 'Files that are not served should be reported as protected.' );
		$this->assertStringContainsString( 'Files in the WooCommerce uploads directory cannot be accessed directly from the web.', $result['description'], 'The protected description should refer to file access.' );
	}

	/**
	 * @testdox Upload directory protection check is inconclusive when no uploaded file is served.
	 */
	public function test_uploads_directory_protection_is_inconclusive_when_no_uploads_are_served(): void {
		$uploads         = wp_get_upload_dir();
		$requested_urls  = array();
		$filter_callback = static function ( $_preempt, $_parsed_args, $url ) use ( &$requested_urls ) {
			unset( $_preempt, $_parsed_args );

			$requested_urls[] = $url;

			return array(
				'headers'  => array(),
				'body'     => 'Unauthorized',
				'response' => array(
					'code'    => 401,
					'message' => 'Unauthorized',
				),
				'cookies'  => array(),
				'filename' => null,
			);
		};

		add_filter( 'pre_http_request', $filter_callback, 10, 3 );

		$result = $this->sut->run_test( 'woocommerce_uploads_directory_protection' );

		$this->assertSame( 'recommended', $result['status'], 'A site that blocks every upload should not be reported as protected.' );
		foreach ( $requested_urls as $url ) {
			$this->assertFileDoesNotExist( str_replace( $uploads['baseurl'], $uploads['basedir'], $url ), 'Each temporary file should be deleted after its request.' );
		}
	}

	/**
	 * @testdox Upload directory protection check reports files reached through a rewritten path, like NGINX multisite rules allow.
	 * @testWith ["served", "", "install", 404, "critical"]
	 *           ["served", "/blog", "install", 404, "critical"]
	 *           ["served", "/wp-shop", "install", 404, "critical"]
	 *           ["served", "/wp-shop", "root", 404, "critical"]
	 *           ["wrapped", "", "install", 404, "critical"]
	 *           ["served", "/wp-shop", "install", 404, "critical", "/store"]
	 *           ["served", "", "install", 503, "critical"]
	 *           ["blocked", "", "install", 404, "good"]
	 *           ["blocked", "", "install", 503, "recommended"]
	 *           ["challenged", "", "install", 404, "recommended"]
	 *           ["failed", "", "install", 404, "recommended"]
	 *           ["unavailable", "", "install", 404, "recommended"]
	 *
	 * @param string $rewritten_path  What a path with an extra segment before /wp- does: "served" returns the file, "wrapped" returns it inside other markup, "blocked" returns 404, "failed" fails the request, "unavailable" returns 503, "challenged" returns a 202 firewall challenge.
	 * @param string $install_path    Path WordPress is installed in, or '' for the domain root.
	 * @param string $rewrite_scope   Where the rewrite strips a segment: "install" after the install path, "root" at the start of the path.
	 * @param int    $canonical_code  Response code for the file's own URL in the WooCommerce uploads directory.
	 * @param string $expected_status Expected Site Health status.
	 * @param string $site_path       Path of a network subsite below the install path, whose uploads are in the network's wp-content.
	 */
	public function test_uploads_directory_protection_checks_rewritten_path( string $rewritten_path, string $install_path, string $rewrite_scope, int $canonical_code, string $expected_status, string $site_path = '' ): void {
		if ( '' !== $site_path && ! is_multisite() ) {
			$this->markTestSkipped( 'Only a network has an install path that differs from the site path.' );
		}

		$product = WC_Helper_Product::create_simple_product();
		$product->set_downloadable( true );
		$product->save();

		$this->use_temporary_uploads_directory( 'http://example.org' . $install_path . '/wp-content/uploads' );
		add_filter(
			'site_url',
			static function ( $site_url ) use ( $install_path, $site_path ) {
				return preg_replace( '#^(https?://[^/]+)#', '$1' . $install_path . $site_path, $site_url );
			}
		);
		add_filter(
			'network_site_url',
			static function ( $network_site_url ) use ( $install_path ) {
				return preg_replace( '#^(https?://[^/]+)#', '$1' . $install_path, $network_site_url );
			}
		);
		$uploads         = wp_get_upload_dir();
		$requested_paths = array();
		$filter_callback = static function ( $_preempt, $_parsed_args, $url ) use ( $uploads, $install_path, $rewrite_scope, $rewritten_path, $canonical_code, &$requested_paths ) {
			unset( $_preempt, $_parsed_args );

			// Like `rewrite ^/blog(/[^/]+)?(/wp-.*) /blog$2 last;` or `rewrite ^(/[^/]+)?(/wp-.*) $2 last;`, which bypass an
			// `internal` location. NGINX only applies them to paths that don't exist.
			$rewrite_base  = 'install' === $rewrite_scope ? preg_quote( $install_path, '#' ) : '';
			$rewritten_url = file_exists( str_replace( $uploads['baseurl'], $uploads['basedir'], $url ) )
				? $url
				: preg_replace( '#^(https?://[^/]+' . $rewrite_base . ')/[^/]+(/wp-)#', '$1$2', $url );
			$path          = str_replace( $uploads['baseurl'], $uploads['basedir'], $rewritten_url );
			$is_rewritten  = $rewritten_url !== $url;

			$requested_paths[] = $path;

			if ( $is_rewritten && 'failed' === $rewritten_path ) {
				return new WP_Error( 'http_request_failed', 'Connection failed.' );
			}

			$contents  = file_exists( $path ) ? file_get_contents( $path ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$responses = array(
				'served'      => array( 200, $contents ),
				'wrapped'     => array( 200, "<pre>{$contents}</pre>" ),
				'blocked'     => array( 404, 'Not Found' ),
				'unavailable' => array( 503, 'Service Unavailable' ),
				'challenged'  => array( 202, 'Checking your browser' ),
			);

			if ( $is_rewritten ) {
				list( $code, $body ) = $responses[ $rewritten_path ];
			} elseif ( false !== strpos( $url, '/woocommerce_uploads/' ) ) {
				list( $code, $body ) = array( $canonical_code, 'Error' );
			} else {
				list( $code, $body ) = $responses['served'];
			}

			return array(
				'headers'  => array(),
				'body'     => $body,
				'response' => array(
					'code'    => $code,
					'message' => '',
				),
				'cookies'  => array(),
				'filename' => null,
			);
		};

		add_filter( 'pre_http_request', $filter_callback, 10, 3 );

		$result = $this->sut->run_test( 'woocommerce_uploads_directory_protection' );

		$this->assertSame( $expected_status, $result['status'], 'Files served through a rewritten path should be critical, and a failed or unavailable request for that path should mean the result could not be verified.' );
		if ( 'critical' === $expected_status && 404 === $canonical_code ) {
			$this->assertStringContainsString( 'adding an extra folder name to the URL', $result['description'], 'The description should say the files are reached through a rewritten URL.' );
			$this->assertStringContainsString( '#configurations-with-wordpress-multisite-rewrite-rules', $result['actions'], 'The result should link to the NGINX guide section on multisite rewrite rules.' );
		} elseif ( 'critical' === $expected_status ) {
			$this->assertStringNotContainsString( 'extra folder name', $result['description'], 'A file whose own URL could not be checked should not be described as blocked there.' );
		}
		foreach ( $requested_paths as $path ) {
			$this->assertFileDoesNotExist( $path, 'Each temporary file should be deleted after its requests.' );
		}
	}

	/**
	 * @testdox Upload directory protection check with the redirect download method reports the directory or folders inside it that list their files.
	 * @testWith ["listing", 200, true, 200, "critical"]
	 *           ["Forbidden", 403, true, 200, "good"]
	 *           ["not-found-page", 200, true, 200, "good"]
	 *           ["Forbidden", 403, false, 200, "recommended"]
	 *           ["listing", 503, true, 200, "critical"]
	 *           ["", 0, true, 200, "recommended"]
	 *           ["", 302, true, 200, "recommended"]
	 *           ["", 408, true, 200, "recommended"]
	 *           ["", 425, true, 200, "recommended"]
	 *           ["", 429, true, 200, "recommended"]
	 *           ["listing", 200, true, 0, "critical"]
	 *           ["Forbidden", 403, true, 0, "recommended"]
	 *           ["Forbidden", 403, true, 503, "recommended"]
	 *           ["Forbidden", 403, true, 301, "recommended"]
	 *           ["Forbidden", 403, true, 200, "good", "<html><body>Directory access is forbidden.</body></html>"]
	 *           ["Checking your browser", 200, true, 200, "recommended", "Checking your browser"]
	 *           ["Checking your browser", 203, true, 203, "recommended", "Checking your browser"]
	 *           ["Checking your browser", 202, true, 200, "recommended"]
	 *           ["Forbidden", 403, true, 200, "critical", "listing"]
	 *           ["Forbidden", 403, true, 200, "critical", "files-only listing"]
	 *           ["", 0, true, 200, "critical", "listing"]
	 *
	 * @param string $folder_body     Response body for a folder inside the directory: "listing" lists the folder's contents, "files-only listing" leaves out folders, "not-found-page" is a page naming the requested URL.
	 * @param int    $folder_code     Response code for that folder, or 0 to fail the request.
	 * @param bool   $uploads_served  Whether ordinary uploads, outside the WooCommerce uploads directory, are served.
	 * @param int    $root_code       Response code for the directory itself, or 0 to fail the request.
	 * @param string $expected_status Expected Site Health status.
	 * @param string $root_body       Response body for the directory itself, as for a folder; a replaced index.html, for example.
	 */
	public function test_uploads_directory_protection_checks_folder_listing_with_redirect_method( string $folder_body, int $folder_code, bool $uploads_served, int $root_code, string $expected_status, string $root_body = '' ): void {
		update_option( 'woocommerce_file_download_method', 'redirect' );
		$directory       = $this->use_temporary_uploads_directory();
		$uploads         = wp_get_upload_dir();
		$folder_paths    = array();
		$filter_callback = static function ( $_preempt, $_parsed_args, $url ) use ( $uploads, $folder_body, $folder_code, $uploads_served, $root_code, $root_body, &$folder_paths ) {
			unset( $_preempt, $_parsed_args );

			$path    = str_replace( $uploads['baseurl'], $uploads['basedir'], strtok( $url, '?' ) );
			$is_root = '/woocommerce_uploads/' === substr( $path, -strlen( '/woocommerce_uploads/' ) );

			if ( false === strpos( $url, '/woocommerce_uploads/' ) ) {
				return array(
					'headers'  => array(),
					'body'     => $uploads_served ? file_get_contents( $path ) : 'Forbidden', // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
					'response' => array(
						'code'    => $uploads_served ? 200 : 403,
						'message' => '',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			}

			if ( ! $is_root ) {
				$folder_paths[] = $path;
			}

			$code = $is_root ? $root_code : $folder_code;

			if ( 0 === $code ) {
				return new WP_Error( 'http_request_failed', 'Connection failed.' );
			}

			return array(
				'headers'  => array(),
				'body'     => self::get_folder_response_body( $is_root ? $root_body : $folder_body, $url, $path ),
				'response' => array(
					'code'    => $code,
					'message' => '',
				),
				'cookies'  => array(),
				'filename' => null,
			);
		};

		add_filter( 'pre_http_request', $filter_callback, 10, 3 );

		$result = $this->sut->run_test( 'woocommerce_uploads_directory_protection' );

		$this->assertSame( $expected_status, $result['status'], 'Only a directory or folder response that lists the temporary files should be reported as browsable, and protection should only be confirmed when ordinary uploads are served.' );
		if ( 'critical' === $expected_status ) {
			$this->assertSame( 'WooCommerce uploads directory is browsable from the web', $result['label'], 'A listing should report that the directory is browsable.' );
		}
		$this->assertNotEmpty( $folder_paths, 'The check should request a folder inside the directory.' );
		$this->assertSame( array( 'woocommerce_uploads' ), array_values( array_diff( scandir( $directory ), array( '.', '..' ) ) ), 'The temporary files should be deleted after the requests.' );
		$this->assertSame( array( '.', '..' ), scandir( $directory . '/woocommerce_uploads' ), 'The temporary folder and files should be deleted after the requests.' );
	}

	/**
	 * Build a response body for a folder request in the folder listing test.
	 *
	 * @param string $kind "listing", "files-only listing", "not-found-page", or a literal body.
	 * @param string $url  The requested URL.
	 * @param string $path The folder's path on disk.
	 * @return string
	 */
	private static function get_folder_response_body( string $kind, string $url, string $path ): string {
		if ( 'listing' === $kind ) {
			return implode( "\n", scandir( $path ) );
		}

		if ( 'files-only listing' === $kind ) {
			return implode( "\n", array_filter( scandir( $path ), static fn( $name ) => is_file( $path . $name ) ) );
		}

		return 'not-found-page' === $kind ? "<html><body>Page not found: {$url}</body></html>" : $kind;
	}

	/**
	 * @testdox Upload directory protection check is registered to run asynchronously through the REST API.
	 */
	public function test_uploads_directory_protection_is_registered_as_async_test(): void {
		$tests = $this->sut->handle_site_status_tests( array() );
		$test  = $tests['async']['woocommerce_uploads_directory_protection'] ?? array();

		$this->assertArrayNotHasKey( 'woocommerce_uploads_directory_protection', $tests['direct'], 'The check should not run while the page renders.' );
		$this->assertTrue( $test['has_rest'] ?? false, 'Site Health should run the check through the REST API.' );
		$this->assertSame( rest_url( 'wc-site-health/v1/tests/woocommerce-uploads-directory-protection' ), $test['test'] ?? null, 'The test should point to its REST API route.' );
		$this->assertTrue( $test['skip_cron'] ?? false, 'The scheduled Site Health check should not write test files.' );
	}

	/**
	 * @testdox Upload directory protection REST API route returns the result only to users who can view Site Health checks.
	 */
	public function test_uploads_directory_protection_rest_route_requires_site_health_access(): void {
		$filter_callback = static function () {
			return new WP_Error( 'http_request_failed', 'Request failed.' );
		};
		add_filter( 'pre_http_request', $filter_callback );
		$this->create_rest_server_with_routes( array( array( $this->sut, 'register_async_test_routes' ) ) );

		try {
			$request = new WP_REST_Request( 'GET', '/wc-site-health/v1/tests/woocommerce-uploads-directory-protection' );

			wp_set_current_user( 0 );
			$this->assertSame( 401, rest_do_request( $request )->get_status(), 'Visitors should not be able to run the check.' );

			wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
			$response = rest_do_request( $request );
			$this->assertSame( 200, $response->get_status(), 'Users who can view Site Health checks should get the result.' );
			$this->assertSame( 'woocommerce_uploads_directory_protection', $response->get_data()['test'] ?? null, 'The response should be the Site Health result.' );

			$result_filter = static function ( $result ) {
				$result['label'] = 'Filtered label';
				return $result;
			};
			add_filter( 'site_status_test_result', $result_filter );
			$this->assertSame( 'Filtered label', rest_do_request( $request )->get_data()['label'] ?? null, 'The site_status_test_result filter should still apply.' );
		} finally {
			remove_filter( 'pre_http_request', $filter_callback );
			remove_filter( 'site_status_test_result', $result_filter ?? '__return_null' );
			$this->clear_rest_server();
		}
	}

	/**
	 * @testdox Upload directory protection check is inconclusive when the temporary file or folder cannot be written.
	 * @testWith ["force"]
	 *           ["redirect"]
	 *
	 * @param string $download_method File download method.
	 */
	public function test_uploads_directory_protection_is_inconclusive_when_file_cannot_be_written( string $download_method ): void {
		update_option( 'woocommerce_file_download_method', $download_method );
		$request_count       = 0;
		$http_callback       = static function () use ( &$request_count ) {
			++$request_count;

			// The directory's blank index.html.
			return array(
				'headers'  => array(),
				'body'     => '',
				'response' => array(
					'code'    => 200,
					'message' => '',
				),
				'cookies'  => array(),
				'filename' => null,
			);
		};
		$upload_dir_callback = static function ( $upload_dir ) {
			$upload_dir['basedir'] .= '/wc-missing-directory';

			return $upload_dir;
		};

		add_filter( 'pre_http_request', $http_callback );
		add_filter( 'upload_dir', $upload_dir_callback );

		$result = $this->sut->run_test( 'woocommerce_uploads_directory_protection' );

		$this->assertSame( 'recommended', $result['status'], 'A file that cannot be written should not be reported as a confirmed security failure.' );
		$this->assertSame( 'WooCommerce could not verify uploads directory protection', $result['label'], 'A file that cannot be written should report that the result could not be verified.' );
		$this->assertSame( 0, $request_count, 'No request should be made without a temporary file or folder.' );
	}

	/**
	 * Make loopback requests to uploaded files return their contents, as a server that doesn't block them would.
	 *
	 * Requested file paths are recorded in $requested_upload_paths.
	 */
	private function serve_uploads_directly(): void {
		$uploads         = wp_get_upload_dir();
		$filter_callback = function ( $_preempt, $_parsed_args, $url ) use ( $uploads ) {
			unset( $_preempt, $_parsed_args );

			$path                           = str_replace( $uploads['baseurl'], $uploads['basedir'], $url );
			$this->requested_upload_paths[] = $path;

			return array(
				'headers'  => array(),
				'body'     => file_get_contents( $path ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
				'filename' => null,
			);
		};

		add_filter( 'pre_http_request', $filter_callback, 10, 3 );
	}

	/**
	 * Point the uploads directory at a new, empty temporary directory for the rest of the test.
	 *
	 * @param string $baseurl The uploads base URL.
	 * @return string The temporary uploads base directory.
	 */
	private function use_temporary_uploads_directory( string $baseurl = 'http://example.org/temporary-uploads' ): string {
		$directory = get_temp_dir() . 'wc-site-health-test-' . wp_generate_password( 8, false );
		wp_mkdir_p( $directory . '/woocommerce_uploads' );
		$this->temporary_uploads_directory = $directory;

		add_filter(
			'upload_dir',
			static function ( $uploads ) use ( $directory, $baseurl ) {
				$uploads['basedir'] = $directory;
				$uploads['baseurl'] = $baseurl;

				return $uploads;
			}
		);

		return $directory;
	}

	/**
	 * Replace HPOS table statistics with predictable estimates.
	 *
	 * @param int|null $order_rows Estimated rows in the orders table.
	 * @param int|null $meta_rows  Estimated rows in the order metadata table.
	 */
	private function use_hpos_table_statistics( ?int $order_rows, ?int $meta_rows ): void {
		$order_rows_sql = null === $order_rows ? 'NULL' : (string) $order_rows;
		$meta_rows_sql  = null === $meta_rows ? 'NULL' : (string) $meta_rows;
		$query_filter   = static function ( $query ) use ( $order_rows_sql, $meta_rows_sql ) {
			if ( false === strpos( $query, 'SHOW TABLE STATUS' ) ) {
				return $query;
			}

			$is_meta_query = false !== strpos( $query, 'wc_orders_meta' );
			$table         = $is_meta_query ? OrdersTableDataStore::get_meta_table_name() : OrdersTableDataStore::get_orders_table_name();

			return "SELECT '{$table}' AS `Name`, " . ( $is_meta_query ? $meta_rows_sql : $order_rows_sql ) . ' AS `Rows`';
		};

		add_filter( 'query', $query_filter );
	}
}
