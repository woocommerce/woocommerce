<?php
/**
 * Tests for the Analytics report exporter.
 *
 * @package WooCommerce\Tests\Admin
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Admin;

use Automattic\WooCommerce\Admin\ReportCSVExporter;
use Automattic\WooCommerce\Admin\ReportExporter;
use Automattic\WooCommerce\Testing\Tools\FakeQueue;
use WC_Helper_Product;
use WC_Unit_Test_Case;

/**
 * Tests for retained report exports.
 */
class ReportExporterTest extends WC_Unit_Test_Case {

	/**
	 * Paths written by a test, removed in tear down.
	 *
	 * @var string[]
	 */
	private $paths = array();

	/**
	 * Queue the scheduler records its actions in, for the tests that run an export's pages.
	 *
	 * @var FakeQueue|null
	 */
	private $queue = null;

	/**
	 * Number of the recorded export pages a test has run.
	 *
	 * @var int
	 */
	private $pages_run = 0;

	/**
	 * Remove files, the scheduler queue and the REST server, which the database transaction does not roll back.
	 */
	public function tearDown(): void {
		try {
			// An export creates the REST server, and its report routes load from hooks that the parent removes after each test.
			$this->clear_rest_server();

			foreach ( $this->paths as $path ) {
				if ( file_exists( $path ) ) {
					wp_delete_file( $path );
				}
			}
			$this->paths = array();

			if ( $this->queue ) {
				ReportExporter::set_queue( null );
				$this->queue = null;
			}
		} finally {
			parent::tearDown();
		}
	}

	/**
	 * Queue a stock report export, recording its actions instead of scheduling them.
	 *
	 * The report is exported two rows at a time, so seven products span four pages.
	 *
	 * @param string $export_id  Export ID.
	 * @param bool   $send_email Whether the export is emailed.
	 * @param bool   $signed_in  Whether a merchant is signed in when the export is queued. The email is addressed to them.
	 * @return void
	 */
	private function queue_stock_export( string $export_id, bool $send_email = true, bool $signed_in = true ): void {
		wp_set_current_user( $signed_in ? $this->factory->user->create( array( 'role' => 'administrator' ) ) : 0 );

		for ( $i = 0; $i < 7; $i++ ) {
			WC_Helper_Product::create_simple_product();
		}

		add_filter(
			'woocommerce_admin_stock_report_export_batch_limit',
			static function () {
				return 2;
			}
		);

		$this->queue = new FakeQueue();
		ReportExporter::set_queue( $this->queue );

		ReportExporter::queue_report_export( $export_id, 'stock', array(), $send_email );

		$this->paths[] = $this->export_path( $export_id );
		$this->paths[] = $this->export_path( $export_id ) . '.headers';
	}

	/**
	 * Run the export pages that have been queued and not run yet, in the order they were queued.
	 *
	 * @param int $count Number of pages to run, or 0 to run until no queued page is left.
	 * @return void
	 */
	private function run_queued_pages( int $count = 0 ): void {
		for ( $run = 0; 0 === $count || $run < $count; $run++ ) {
			$pages = $this->recorded_actions( ReportExporter::get_action( 'export_report' ) );

			if ( ! isset( $pages[ $this->pages_run ] ) ) {
				return;
			}

			ReportExporter::export_report( ...$pages[ $this->pages_run++ ] );
		}
	}

	/**
	 * Get the arguments of every action of one hook that the scheduler recorded.
	 *
	 * @param string $hook Action hook name.
	 * @return array[]
	 */
	private function recorded_actions( string $hook ): array {
		$recorded = array();

		foreach ( $this->queue->get_methods_called() as $call ) {
			if ( isset( $call['hook'] ) && $hook === $call['hook'] ) {
				$recorded[] = $call['args'];
			}
		}

		return $recorded;
	}

	/**
	 * Get the path an export's file is written to.
	 *
	 * @param string $export_id Export ID.
	 * @return string
	 */
	private function export_path( string $export_id ): string {
		$exporter = new ReportCSVExporter();
		$exporter->set_filename( "wc-stock-report-export-{$export_id}" );

		return ReportCSVExporter::get_reports_directory() . $exporter->get_filename();
	}

	/**
	 * Read back the SKU of each row an export has written.
	 *
	 * @param string $export_id Export ID.
	 * @return string[]
	 */
	private function exported_skus( string $export_id ): array {
		$path = $this->export_path( $export_id );
		$rows = file_exists( $path ) ? file( $path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) : array();

		return array_map(
			static function ( $row ) {
				return str_getcsv( $row, ',', '"', '\\' )[1];
			},
			(array) $rows
		);
	}

	/**
	 * Get the SKUs of the stock report, in the order one request to the report returns them.
	 *
	 * @return string[]
	 */
	private function report_skus(): array {
		$request = new \WP_REST_Request( 'GET', '/wc-analytics/reports/stock' );
		$request->set_param( 'per_page', 100 );

		return array_column( rest_do_request( $request )->get_data(), 'sku' );
	}

	/**
	 * Write an export to the reports directory.
	 *
	 * @param string $filename Filename without the extension.
	 * @param string $body     Export body.
	 * @param int    $age      How long ago the export was written, in seconds.
	 * @return string Resolved filename, as the download handler and cleanup see it.
	 */
	private function create_export( string $filename, string $body = "1,2\n", int $age = 0 ): string {
		ReportCSVExporter::maybe_create_directory();

		$exporter = new ReportCSVExporter();
		$exporter->set_filename( $filename );
		$resolved = $exporter->get_filename();
		$path     = ReportCSVExporter::get_reports_directory() . $resolved;

		$this->write_file( $path, $body, $age );
		$this->write_file( $path . '.headers', "id,total\n", $age );

		return $resolved;
	}

	/**
	 * Write one file and backdate it.
	 *
	 * @param string $path     File path.
	 * @param string $contents File contents.
	 * @param int    $age      How long ago the file was written, in seconds.
	 * @return void
	 */
	private function write_file( string $path, string $contents, int $age ): void {
		file_put_contents( $path, $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		touch( $path, time() - $age ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch

		$this->paths[] = $path;
	}

	/**
	 * @testdox A revenue export for an excessive interval range is skipped without reading the error as a response.
	 */
	public function test_revenue_export_with_excessive_intervals_is_skipped(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$exporter = new ReportCSVExporter(
			'revenue',
			array(
				'after'    => '1970-01-01T00:00:00Z',
				'before'   => '3000-01-01T00:00:00Z',
				'interval' => 'hour',
				'orderby'  => 'net_revenue',
				'order'    => 'asc',
			)
		);

		$exporter->prepare_data_to_export();

		$this->assertSame( 0, $exporter->get_total_rows() );
	}

	/**
	 * @testdox Downloading an export streams it without consuming it, so the link can be reused.
	 */
	public function test_streaming_an_export_leaves_it_in_place(): void {
		$filename = $this->create_export( 'wc-orders-report-export-repeatable', "42,7\n" );
		$path     = ReportCSVExporter::get_reports_directory() . $filename;

		$exporter = new ReportCSVExporter();
		$exporter->set_filename( $filename );

		ob_start();
		$exporter->stream_export_file();
		$first = ob_get_clean();

		$this->assertStringContainsString( '42,7', $first, 'The export body should be streamed to the client.' );
		$this->assertStringContainsString( 'id,total', $first, 'The stored header row should be streamed ahead of the body.' );
		$this->assertFileExists( $path, 'Serving an export should not delete it.' );

		ob_start();
		$exporter->stream_export_file();
		$second = ob_get_clean();

		$this->assertSame( $first, $second, 'A second download should return the same export.' );
	}

	/**
	 * @testdox An export that is gone reports itself as missing instead of serving an empty report.
	 */
	public function test_missing_export_is_reported_as_missing(): void {
		$filename = $this->create_export( 'wc-orders-report-export-missing' );
		$exporter = new ReportCSVExporter();
		$exporter->set_filename( $filename );

		$this->assertTrue( $exporter->export_file_exists(), 'A generated export should be reported as available.' );

		wp_delete_file( ReportCSVExporter::get_reports_directory() . $filename );

		$this->assertFalse( $exporter->export_file_exists(), 'A deleted export should be reported as unavailable.' );
	}

	/**
	 * @testdox An export that never finished writing reports itself as missing.
	 */
	public function test_incomplete_export_is_reported_as_missing(): void {
		$filename = $this->create_export( 'wc-orders-report-export-incomplete' );
		$exporter = new ReportCSVExporter();
		$exporter->set_filename( $filename );

		// A body with no `.headers` companion is an export that stopped before reaching 100%.
		wp_delete_file( ReportCSVExporter::get_reports_directory() . $filename . '.headers' );

		$this->assertFalse( $exporter->export_file_exists(), 'An unfinished export should be reported as unavailable.' );
	}

	/**
	 * @testdox Daily cleanup deletes only exports past the retention period.
	 */
	public function test_cleanup_deletes_only_expired_exports(): void {
		$reports_dir = ReportCSVExporter::get_reports_directory();
		$expired     = $this->create_export( 'wc-orders-report-export-expired', "1,2\n", ReportExporter::EXPORT_RETENTION_PERIOD + HOUR_IN_SECONDS );
		$fresh       = $this->create_export( 'wc-orders-report-export-fresh', "3,4\n", ReportExporter::EXPORT_RETENTION_PERIOD - HOUR_IN_SECONDS );

		ReportExporter::update_export_percentage_complete( 'orders', 'expired', 100 );
		ReportExporter::update_export_percentage_complete( 'orders', 'fresh', 100 );

		ReportExporter::delete_expired_exports();

		$this->assertFileDoesNotExist( $reports_dir . $expired, 'An expired export should be deleted.' );
		$this->assertFileDoesNotExist( $reports_dir . $expired . '.headers', 'An expired export header row should be deleted too.' );
		$this->assertFalse( ReportExporter::get_export_percentage_complete( 'orders', 'expired' ), 'An expired export should not keep its progress option around.' );
		$this->assertFileExists( $reports_dir . $fresh, 'An export inside the retention period should be kept.' );
		$this->assertFileExists( $reports_dir . $fresh . '.headers', 'An export header row inside the retention period should be kept.' );
		$this->assertSame( 100, ReportExporter::get_export_percentage_complete( 'orders', 'fresh' ), 'An export inside the retention period should keep its progress.' );
		$this->assertFileExists( $reports_dir . '.htaccess', 'Cleanup should not touch the directory guards.' );
		$this->assertFileExists( $reports_dir . 'index.html', 'Cleanup should not touch the directory guards.' );
	}

	/**
	 * @testdox Daily cleanup drops the progress of an expired export of an extension's report type.
	 */
	public function test_cleanup_deletes_the_progress_of_an_extension_report_type(): void {
		$this->create_export( 'wc-stock_notifications-report-export-expired', "1,2\n", ReportExporter::EXPORT_RETENTION_PERIOD + HOUR_IN_SECONDS );
		ReportExporter::update_export_percentage_complete( 'stock_notifications', 'expired', 100 );

		ReportExporter::delete_expired_exports();

		$this->assertFalse( ReportExporter::get_export_percentage_complete( 'stock_notifications', 'expired' ), 'Report types registered by extensions are not limited to letters.' );
	}

	/**
	 * @testdox Daily cleanup deletes the option every export used to share once its exports can no longer be downloaded.
	 */
	public function test_cleanup_deletes_the_shared_status_option_once_its_exports_are_gone(): void {
		$reports_dir = ReportCSVExporter::get_reports_directory();
		$expired     = $this->create_export( 'wc-orders-report-export-legacyexpired', "1,2\n", ReportExporter::EXPORT_RETENTION_PERIOD + HOUR_IN_SECONDS );
		$fresh       = $this->create_export( 'wc-orders-report-export-legacyfresh', "3,4\n", ReportExporter::EXPORT_RETENTION_PERIOD - HOUR_IN_SECONDS );

		update_option(
			ReportExporter::EXPORT_STATUS_OPTION,
			array(
				'orders:legacyexpired' => 100,
				'orders:legacyfresh'   => 100,
				'orders:neverwritten'  => 0,
			)
		);

		ReportExporter::delete_expired_exports();

		$this->assertFileDoesNotExist( $reports_dir . $expired );
		$this->assertFileExists( $reports_dir . $fresh );
		$this->assertSame( 100, ReportExporter::get_export_percentage_complete( 'orders', 'legacyfresh' ), 'The shared option must stay while one of its exports can still be downloaded.' );

		wp_delete_file( $reports_dir . $fresh );
		wp_delete_file( $reports_dir . $fresh . '.headers' );

		ReportExporter::delete_expired_exports();

		$this->assertFalse( get_option( ReportExporter::EXPORT_STATUS_OPTION ), 'The shared option should be deleted once none of its exports has a file left.' );
	}

	/**
	 * @testdox A report's date range is read from the arguments it was exported with.
	 *
	 * @testWith ["2025-06-01T00:00:00", "2025-06-30T23:59:59", "2025-06-01", "2025-06-30"]
	 *           ["2025-06-01", "2025-06-01", "2025-06-01", "2025-06-01"]
	 *           ["2024-02-01T00:00:00", "2024-02-29T23:59:59", "2024-02-01", "2024-02-29"]
	 *
	 * @param string $after           The export's `after` argument.
	 * @param string $before          The export's `before` argument.
	 * @param string $expected_after  Expected first day of the range.
	 * @param string $expected_before Expected last day of the range.
	 */
	public function test_date_range_is_read_from_report_args( string $after, string $before, string $expected_after, string $expected_before ): void {
		$this->assertSame(
			array(
				'after'  => $expected_after,
				'before' => $expected_before,
			),
			ReportExporter::get_export_date_range(
				array(
					'after'  => $after,
					'before' => $before,
				)
			),
			'The range should be the dates the report was run for, as written.'
		);
	}

	/**
	 * @testdox Arguments without a usable date range produce no range.
	 *
	 * A date that does not exist counts as unusable. Left alone it would roll over, so an export
	 * run for June 31 would be labelled and named July 1.
	 *
	 * @testWith [{}]
	 *           [{"after": "2025-06-01T00:00:00"}]
	 *           [{"after": "2025-06-01T00:00:00", "before": ""}]
	 *           [{"after": "2025-06-01T00:00:00", "before": "last month"}]
	 *           [{"after": "2025-06-01T00:00:00", "before": ["2025-06-30"]}]
	 *           [{"after": "2025-06-31T00:00:00", "before": "2025-06-30T23:59:59"}]
	 *           [{"after": "2025-06-01T00:00:00", "before": "2025-13-45T00:00:00"}]
	 *           [{"after": "2025-02-29T00:00:00", "before": "2025-03-01T00:00:00"}]
	 *
	 * @param array $report_args Report parameters the export was queued with.
	 */
	public function test_report_args_without_a_date_range( array $report_args ): void {
		$this->assertSame(
			array(),
			ReportExporter::get_export_date_range( $report_args ),
			'A report that is not limited to a period should report no date range.'
		);
	}

	/**
	 * @testdox The date range is labelled in the store's date format.
	 */
	public function test_date_range_label_uses_the_store_date_format(): void {
		update_option( 'date_format', 'F j, Y' );

		$this->assertSame(
			'June 1, 2025 - June 30, 2025',
			ReportExporter::get_export_date_range_label(
				array(
					'after'  => '2025-06-01T00:00:00',
					'before' => '2025-06-30T23:59:59',
				)
			),
			'The label should read as the merchant picked the range.'
		);
	}

	/**
	 * @testdox The date range is labelled in the store's timezone, not in UTC.
	 *
	 * A date format that names the timezone should name the merchant's own, and the date itself
	 * should read the same whichever timezone the store keeps.
	 *
	 * @testWith ["Europe/Sofia", "Y-m-d T", "2025-06-01 EEST"]
	 *           ["America/Los_Angeles", "Y-m-d T", "2025-06-01 PDT"]
	 *           ["Pacific/Kiritimati", "F j, Y", "June 1, 2025"]
	 *           ["Pacific/Midway", "F j, Y", "June 1, 2025"]
	 *
	 * @param string $timezone Store timezone.
	 * @param string $format   Store date format.
	 * @param string $expected Expected label for a one day report.
	 */
	public function test_date_range_label_uses_the_store_timezone( string $timezone, string $format, string $expected ): void {
		update_option( 'timezone_string', $timezone );
		update_option( 'date_format', $format );

		$this->assertSame(
			$expected,
			ReportExporter::get_export_date_range_label(
				array(
					'after'  => '2025-06-01T00:00:00',
					'before' => '2025-06-01T23:59:59',
				)
			),
			'The label should read in the store timezone rather than UTC.'
		);
	}

	/**
	 * @testdox The date range label goes through the WooCommerce date format, so a store can filter it.
	 */
	public function test_date_range_label_uses_the_woocommerce_date_format(): void {
		update_option( 'date_format', 'F j, Y' );
		add_filter( 'woocommerce_date_format', fn() => 'd/m/Y' );

		$this->assertSame(
			'01/06/2025 - 30/06/2025',
			ReportExporter::get_export_date_range_label(
				array(
					'after'  => '2025-06-01T00:00:00',
					'before' => '2025-06-30T23:59:59',
				)
			),
			'The label should honour woocommerce_date_format like the rest of WooCommerce date output.'
		);
	}

	/**
	 * @testdox A single day range is labelled as one date rather than a range.
	 */
	public function test_single_day_date_range_label(): void {
		update_option( 'date_format', 'F j, Y' );

		$this->assertSame(
			'June 1, 2025',
			ReportExporter::get_export_date_range_label(
				array(
					'after'  => '2025-06-01T00:00:00',
					'before' => '2025-06-01T23:59:59',
				)
			),
			'A one day report should not repeat the same date twice.'
		);
	}

	/**
	 * @testdox An export is downloaded under a name that says which period it covers.
	 */
	public function test_download_is_named_after_the_period_it_covers(): void {
		$filename = $this->create_export( 'wc-products-report-export-1234567890' );

		$exporter = new ReportCSVExporter();
		$exporter->set_filename( $filename );
		$exporter->set_download_suffix( '2025-06-01-to-2025-06-30' );

		$this->assertSame(
			'wc-products-report-export-1234567890-2025-06-01-to-2025-06-30.csv',
			$exporter->get_download_filename(),
			'The download should be named after the period the report covers.'
		);
		$this->assertSame(
			$filename,
			$exporter->get_filename(),
			'Naming the download should leave the stored export name alone.'
		);
		$this->assertTrue(
			$exporter->export_file_exists(),
			'The stored export should still be found under the name it was written with.'
		);
	}

	/**
	 * @testdox A download link that names a date range is served under a name that says so.
	 */
	public function test_download_request_names_the_download_after_the_date_range(): void {
		$this->act_as_reports_user();

		$exporter = $this->request_export( $this->download_request( array( 'date_range' => '2025-06-01-to-2025-06-30' ) ) );

		$this->assertNotNull( $exporter, 'A valid download request should be served.' );
		$this->assertSame(
			'wc-products-report-export-1234567890-2025-06-01-to-2025-06-30.csv',
			$exporter->get_download_filename(),
			'The date range on the link should reach the name the export is downloaded as.'
		);
		$this->assertSame(
			'wc-products-report-export-1234567890.csv',
			$exporter->get_filename(),
			'The date range on the link should never change the name the export is stored under.'
		);
	}

	/**
	 * @testdox A download link without a date range keeps the stored export name.
	 */
	public function test_download_request_without_a_date_range(): void {
		$this->act_as_reports_user();

		$exporter = $this->request_export( $this->download_request() );

		$this->assertNotNull( $exporter, 'A valid download request should be served.' );
		$this->assertSame(
			'wc-products-report-export-1234567890.csv',
			$exporter->get_download_filename(),
			'A link that names no period should download under the stored name, as it did before.'
		);
	}

	/**
	 * @testdox A hostile date range cannot escape the download name or the reports directory.
	 *
	 * @testWith ["../../../../etc/passwd", "wc-products-report-export-1234567890-etcpasswd.csv"]
	 *           ["a\r\nX-Injected: 1", "wc-products-report-export-1234567890-a-X-Injected-1.csv"]
	 *           ["setup.bat", "wc-products-report-export-1234567890-setup.bat_.csv"]
	 *
	 * @param string $date_range Date range as it arrives on the link.
	 * @param string $expected   Expected download name.
	 */
	public function test_download_request_sanitises_the_date_range( string $date_range, string $expected ): void {
		$this->act_as_reports_user();

		$exporter = $this->request_export( $this->download_request( array( 'date_range' => $date_range ) ) );

		$this->assertNotNull( $exporter, 'A valid download request should be served.' );
		$this->assertSame(
			$expected,
			$exporter->get_download_filename(),
			'The date range only names the download, so it must not carry separators or a second extension.'
		);
		$this->assertSame(
			'wc-products-report-export-1234567890.csv',
			$exporter->get_filename(),
			'The date range must never reach the path the export is read from.'
		);
	}

	/**
	 * @testdox A download request is refused without the reports capability.
	 */
	public function test_download_request_requires_the_reports_capability(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'subscriber' ) ) );

		$this->assertNull(
			$this->request_export( $this->download_request() ),
			'A user who cannot view reports should not be served an export.'
		);
	}

	/**
	 * @testdox Requests that do not ask for an export are left alone.
	 *
	 * @testWith [{}]
	 *           [{"action": "edit", "filename": "wc-products-report-export-1234567890"}]
	 *           [{"action": "woocommerce_admin_download_report_csv"}]
	 *           [{"action": "woocommerce_admin_download_report_csv", "filename": ""}]
	 *           [{"action": "woocommerce_admin_download_report_csv", "filename": ["x"]}]
	 *
	 * @param array $request Request parameters, as the download handler reads them.
	 */
	public function test_requests_that_do_not_ask_for_an_export( array $request ): void {
		$this->act_as_reports_user();

		$this->assertNull(
			$this->request_export( $request ),
			'The download handler should leave requests that are not report downloads alone.'
		);
	}

	/**
	 * Sign in as a user allowed to view reports.
	 *
	 * @return void
	 */
	private function act_as_reports_user(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Build the parameters of a valid download link.
	 *
	 * @param array $extra Parameters to add to the request.
	 * @return array
	 */
	private function download_request( array $extra = array() ): array {
		return array_merge(
			array(
				'action'   => ReportExporter::DOWNLOAD_EXPORT_ACTION,
				'filename' => 'wc-products-report-export-1234567890',
			),
			$extra
		);
	}

	/**
	 * Build the exporter that a download request would be served by.
	 *
	 * Reaches the handler's own reading of the request, so that dropping the date range on the way
	 * from the link to the download's name fails a test.
	 *
	 * @param array $request Request parameters, as the download handler reads them from `$_GET`.
	 * @return ReportCSVExporter|null
	 */
	private function request_export( array $request ) {
		$method = new \ReflectionMethod( ReportExporter::class, 'get_requested_export' );
		$method->setAccessible( true );

		return $method->invoke( null, $request );
	}

	/**
	 * @testdox The emailed download link names the period the export covers.
	 */
	public function test_emailed_link_carries_the_date_range(): void {
		$sent = $this->email_completed_export(
			array(
				array(
					'after'  => '2025-06-01T00:00:00',
					'before' => '2025-06-30T23:59:59',
				),
			)
		);

		$this->assertStringContainsString(
			'date_range=2025-06-01-to-2025-06-30',
			$sent['body'],
			'The emailed link should name the period the export covers.'
		);
	}

	/**
	 * @testdox An export queued before the date range was added still emails a working link.
	 */
	public function test_emailed_link_for_an_export_queued_without_report_args(): void {
		// Exports queued by an earlier release carry three arguments, not four.
		$sent = $this->email_completed_export( array() );

		$this->assertStringContainsString(
			'Your Products Report download is ready',
			$sent['subject'],
			'An export queued without report arguments should keep the original subject.'
		);
		$this->assertStringContainsString(
			'action=woocommerce_admin_download_report_csv',
			$sent['body'],
			'An export queued without report arguments should still be emailed a download link.'
		);
		$this->assertStringNotContainsString(
			'date_range=',
			$sent['body'],
			'An export with no known date range should not claim one.'
		);
	}

	/**
	 * @testdox Progress is stored and read back whatever length the export ID has.
	 *
	 * The export ID is filterable and unbounded, while option names are limited to 191 characters.
	 */
	public function test_export_progress_survives_a_long_export_id(): void {
		global $wpdb;

		$export_id = str_repeat( 'jane.doe-orders-2026-01-01-to-2026-03-31-', 5 );

		ReportExporter::update_export_percentage_complete( 'orders', $export_id, 100 );

		$option = ReportExporter::EXPORT_STATUS_OPTION . '_' . md5( 'orders:' . $export_id );

		$this->assertLessThanOrEqual( 191, strlen( $option ) );
		$this->assertSame( '100', $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $option ) ), 'The row should be stored under the full name.' );
		$this->assertSame( 100, ReportExporter::get_export_percentage_complete( 'orders', $export_id ) );
	}

	/**
	 * @testdox An export queued before each export had its own option is still emailed from the shared one.
	 */
	public function test_export_queued_before_per_export_options_is_emailed(): void {
		$user_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		$mailer  = tests_retrieve_phpmailer_instance();

		update_option( ReportExporter::EXPORT_STATUS_OPTION, array( 'products:legacy' => 100 ) );

		$this->assertSame( 100, ReportExporter::get_export_percentage_complete( 'products', 'legacy' ), 'Progress saved in the shared option should still be read.' );
		$this->assertFalse( ReportExporter::get_export_percentage_complete( 'products', 'other' ), 'The shared option should only answer for exports it holds.' );

		ReportExporter::email_report_download_link( $user_id, 'legacy', 'products' );

		$sent = end( $mailer->mock_sent );
		$this->assertIsArray( $sent, 'An export finished before the update should still be emailed after it.' );
		$this->assertStringContainsString( 'filename=wc-products-report-export-legacy', $sent['body'] );
	}

	/**
	 * Email the download link for a finished export and return the message that went out.
	 *
	 * Dispatched through the hook Action Scheduler fires, so the number of arguments a queued
	 * action carries is what decides how the callback is reached.
	 *
	 * @param array $queued_args Arguments the queued action carries after the report type.
	 * @return array The sent message.
	 */
	private function email_completed_export( array $queued_args ): array {
		$user_id   = $this->factory->user->create( array( 'role' => 'administrator' ) );
		$export_id = (string) microtime( true );
		$hook      = ReportExporter::get_action( 'email_report_download_link' );
		$mailer    = tests_retrieve_phpmailer_instance();

		ReportExporter::update_export_percentage_complete( 'products', $export_id, 100 );

		$this->assertNotFalse( has_action( $hook ), 'The export email action should be registered.' );

		do_action_ref_array( $hook, array_merge( array( $user_id, $export_id, 'products' ), $queued_args ) );

		$sent = end( $mailer->mock_sent );

		$this->assertIsArray( $sent, 'A finished export should be emailed to the user who asked for it.' );

		return $sent;
	}

	/**
	 * @testdox Cleanup runs from the daily WooCommerce Admin event.
	 */
	public function test_cleanup_is_hooked_to_the_daily_event(): void {
		$this->assertSame(
			10,
			has_action( 'wc_admin_daily', array( ReportExporter::class, 'delete_expired_exports' ) ),
			'Expired exports should be cleaned up by the daily event rather than on each request.'
		);
		$this->assertSame(
			10,
			has_action( 'admin_init', array( ReportExporter::class, 'download_export_file' ) ),
			'The download handler should be registered.'
		);
	}

	/**
	 * @testdox Export progress is saved outside the autoloaded options.
	 */
	public function test_export_progress_is_not_autoloaded(): void {
		global $wpdb;

		ReportExporter::update_export_percentage_complete( 'orders', 'current', 50 );

		$option = ReportExporter::EXPORT_STATUS_OPTION . '_' . md5( 'orders:current' );

		$this->assertArrayNotHasKey( $option, wp_load_alloptions(), 'A persistent object cache can write stale copies of the autoloaded options back, so export progress must not live there.' );
		$this->assertSame( 'off', $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", $option ) ) );
		$this->assertSame( 50, ReportExporter::get_export_percentage_complete( 'orders', 'current' ) );
	}

	/**
	 * @testdox Each export's progress is stored on its own, so saving one export cannot drop another's.
	 */
	public function test_export_progress_is_stored_per_export(): void {
		ReportExporter::update_export_percentage_complete( 'orders', 'first', 100 );
		ReportExporter::update_export_percentage_complete( 'orders', 'second', 10 );

		// Read back from the database, as the email action and the status endpoint do from their own request.
		wp_cache_delete( ReportExporter::EXPORT_STATUS_OPTION . '_' . md5( 'orders:first' ), 'options' );
		wp_cache_delete( ReportExporter::EXPORT_STATUS_OPTION . '_' . md5( 'orders:second' ), 'options' );

		$this->assertSame( 100, ReportExporter::get_export_percentage_complete( 'orders', 'first' ), 'Saving a later export must leave an earlier export finished.' );
		$this->assertSame( 10, ReportExporter::get_export_percentage_complete( 'orders', 'second' ) );
		$this->assertFalse( ReportExporter::get_export_percentage_complete( 'orders', 'unknown' ), 'An export that was never queued has no progress.' );
		$this->assertFalse( get_option( ReportExporter::EXPORT_STATUS_OPTION ), 'Progress must not be written to the option every export used to share.' );
	}

	/**
	 * @testdox An export queues its pages one at a time, so they run in order and every row is kept in report order.
	 */
	public function test_pages_run_one_at_a_time_in_report_order(): void {
		$this->queue_stock_export( 'chain' );
		$export_hook = ReportExporter::get_action( 'export_report' );

		$this->assertCount( 1, $this->recorded_actions( $export_hook ), 'Only the first page is queued up front.' );

		$progress = array();
		for ( $page = 1; $page <= 4; $page++ ) {
			$this->run_queued_pages( 1 );
			$progress[] = ReportExporter::get_export_percentage_complete( 'stock', 'chain' );
		}

		$this->assertSame( array( 25, 50, 75, 100 ), $progress );
		$this->assertCount( 4, $this->recorded_actions( $export_hook ), 'The last page must not queue another one.' );
		$this->assertSame( $this->report_skus(), $this->exported_skus( 'chain' ), 'Every row must be exported, in report order.' );

		$request = new \WP_REST_Request( 'GET', '/wc-analytics/reports/stock' );
		$request->set_param( 'per_page', 100 );
		$report_ids = array_column( rest_do_request( $request )->get_data(), 'id' );
		$sorted_ids = $report_ids;
		sort( $sorted_ids );
		$this->assertSame( $sorted_ids, $report_ids, 'Products with the same stock status and quantity must be listed by product ID, so every page sees the same order.' );

		$next_pages = wp_list_filter( $this->queue->get_methods_called(), array( 'hook' => $export_hook ) );
		$this->assertSame(
			array( 'schedule_single', 'add', 'add', 'add' ),
			array_values( wp_list_pluck( $next_pages, 'method' ) ),
			'Later pages are queued to run now, so the runner that wrote a page picks up the next one in the same run.'
		);
	}

	/**
	 * @testdox The last page makes the export downloadable and schedules the email once.
	 */
	public function test_last_page_finishes_the_export(): void {
		$this->queue_stock_export( 'finish' );
		$email_hook = ReportExporter::get_action( 'email_report_download_link' );

		$exporter = new ReportCSVExporter();
		$exporter->set_filename( 'wc-stock-report-export-finish' );

		$this->run_queued_pages( 3 );

		$this->assertFalse( $exporter->export_file_exists(), 'An export with a page still to run must not be downloadable.' );
		$this->assertCount( 0, $this->recorded_actions( $email_hook ), 'The email must wait for the last page.' );

		$this->run_queued_pages();

		$this->assertTrue( $exporter->export_file_exists() );
		$this->assertSame(
			array( array( get_current_user_id(), 'finish', 'stock', array() ) ),
			$this->recorded_actions( $email_hook ),
			'The email is addressed to the user who asked for the export, with the arguments the report was queued with.'
		);
	}

	/**
	 * @testdox An export still finishes when rows are added to the report while its pages run.
	 */
	public function test_export_finishes_when_rows_are_added_during_the_export(): void {
		$this->queue_stock_export( 'grew' );

		$this->run_queued_pages( 3 );

		// The last page now counts 9 rows but writes up to row 8, which the parent exporter reads as 88%.
		WC_Helper_Product::create_simple_product();
		WC_Helper_Product::create_simple_product();

		$this->run_queued_pages();

		$exporter = new ReportCSVExporter();
		$exporter->set_filename( 'wc-stock-report-export-grew' );

		$this->assertTrue( $exporter->export_file_exists(), 'The last page must write the headers row file whatever the rows add up to.' );
		$this->assertSame( 100, ReportExporter::get_export_percentage_complete( 'stock', 'grew' ) );
		$this->assertCount( 1, $this->recorded_actions( ReportExporter::get_action( 'email_report_download_link' ) ) );
	}

	/**
	 * @testdox An export that was not asked to be emailed schedules no email.
	 */
	public function test_export_not_asked_to_be_emailed_schedules_no_email(): void {
		$this->queue_stock_export( 'noemail', false );

		$this->run_queued_pages();

		$this->assertSame( 100, ReportExporter::get_export_percentage_complete( 'stock', 'noemail' ) );
		$this->assertCount( 0, $this->recorded_actions( ReportExporter::get_action( 'email_report_download_link' ) ) );
	}

	/**
	 * @testdox An export queued outside a user session is still emailed, to the recipient a filter names.
	 */
	public function test_export_queued_outside_a_user_session_is_emailed_to_the_filtered_recipient(): void {
		add_filter( 'woocommerce_email_recipient_admin_report_export_download', fn() => 'reports@example.org' );
		reset_phpmailer_instance();

		$this->queue_stock_export( 'nouser', true, false );
		$this->run_queued_pages();

		$emails = $this->recorded_actions( ReportExporter::get_action( 'email_report_download_link' ) );

		$this->assertSame( array( array( 0, 'nouser', 'stock', array() ) ), $emails, 'The email action must still be scheduled, or the recipient filter never runs.' );

		ReportExporter::email_report_download_link( ...$emails[0] );

		$mailer = tests_retrieve_phpmailer_instance();

		$this->assertCount( 1, $mailer->mock_sent );
		$this->assertSame( 'reports@example.org', $mailer->get_recipient( 'to' )->address );
	}

	/**
	 * @testdox An export whose file is gone when the last page runs is not marked complete, and is not emailed.
	 */
	public function test_export_with_a_missing_file_is_not_finished(): void {
		$logged = array();
		add_filter(
			'woocommerce_logger_log_message',
			function ( $message, $level ) use ( &$logged ) {
				$logged[] = $level . ': ' . $message;

				return $message;
			},
			10,
			2
		);

		$this->queue_stock_export( 'lostfile' );
		$this->run_queued_pages( 3 );

		wp_delete_file( $this->export_path( 'lostfile' ) );

		$this->run_queued_pages();

		$this->assertFileDoesNotExist( $this->export_path( 'lostfile' ) . '.headers', 'The headers row file marks an export downloadable, so it must not be written for rows that could not be.' );
		$this->assertSame( 75, ReportExporter::get_export_percentage_complete( 'stock', 'lostfile' ) );
		$this->assertCount( 0, $this->recorded_actions( ReportExporter::get_action( 'email_report_download_link' ) ) );
		$this->assertNotEmpty(
			preg_grep( '/^warning: The stock report export lostfile did not finish/', $logged ),
			'The unfinished export must be logged, since the scheduler records its last page as complete.'
		);
	}

	/**
	 * @testdox An export stops at a page whose rows could not be written, so it is not marked complete with rows missing.
	 * @testWith [false]
	 *           [true]
	 *
	 * @param bool $inline Whether the pages run in one request, without Action Scheduler.
	 */
	public function test_export_stops_at_a_page_that_could_not_be_written( bool $inline ): void {
		if ( $inline ) {
			add_filter( 'woocommerce_analytics_disable_action_scheduling', '__return_true' );
		}
		reset_phpmailer_instance();

		// The report is read once to count its rows when the export is queued, then once per page.
		// The file is gone when page 2 is written, and back in time for page 3.
		$path  = $this->export_path( 'failedpage' );
		$reads = 0;
		add_filter(
			'woocommerce_export_report_data_endpoint',
			static function ( $endpoint ) use ( $path, &$reads ) {
				++$reads;

				if ( 3 === $reads ) {
					wp_delete_file( $path );
				} elseif ( 4 === $reads ) {
					file_put_contents( $path, '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				}

				return $endpoint;
			}
		);

		$this->queue_stock_export( 'failedpage' );
		$this->run_queued_pages();

		$this->assertFileDoesNotExist( $path, 'No page may run after the one that could not be written.' );
		$this->assertFileDoesNotExist( $path . '.headers' );
		$this->assertNotSame( 100, ReportExporter::get_export_percentage_complete( 'stock', 'failedpage' ) );
		$this->assertCount( 0, $this->recorded_actions( ReportExporter::get_action( 'email_report_download_link' ) ) );
		$this->assertEmpty( tests_retrieve_phpmailer_instance()->mock_sent );
	}

	/**
	 * @testdox An export is not downloadable before its last page when rows are removed from the report while its pages run.
	 */
	public function test_export_is_not_downloadable_early_when_rows_are_removed_during_the_export(): void {
		$this->queue_stock_export( 'shrank' );
		$this->run_queued_pages( 1 );

		// Page 2 now ends on the last of 4 rows, which the parent exporter reads as 100%.
		$removed = wc_get_products(
			array(
				'limit'  => 3,
				'return' => 'ids',
			)
		);
		foreach ( $removed as $product_id ) {
			wp_delete_post( $product_id, true );
		}

		$this->run_queued_pages( 1 );

		$exporter = new ReportCSVExporter();
		$exporter->set_filename( 'wc-stock-report-export-shrank' );

		$this->assertFalse( $exporter->export_file_exists(), 'Only the last page may write the headers row file.' );
		$this->assertSame( 50, ReportExporter::get_export_percentage_complete( 'stock', 'shrank' ) );

		$this->run_queued_pages();

		$this->assertTrue( $exporter->export_file_exists() );
		$this->assertSame( 100, ReportExporter::get_export_percentage_complete( 'stock', 'shrank' ) );
	}

	/**
	 * @testdox A page queued without report arguments is still written.
	 */
	public function test_page_queued_without_report_args_is_written(): void {
		$this->paths[] = $this->export_path( 'noargs' );
		$this->paths[] = $this->export_path( 'noargs' ) . '.headers';

		$this->act_as_reports_user();
		WC_Helper_Product::create_simple_product();

		ReportExporter::export_report( 1, 'noargs', 'stock', null );

		$this->assertSame( $this->report_skus(), $this->exported_skus( 'noargs' ) );
	}

	/**
	 * @testdox An export runs every page and sends the email in the same request when Action Scheduler is not used.
	 */
	public function test_export_runs_inline_without_action_scheduler(): void {
		add_filter( 'woocommerce_analytics_disable_action_scheduling', '__return_true' );
		reset_phpmailer_instance();

		$stack_depths = array();
		add_filter(
			'woocommerce_csv_exporter_fopen_mode',
			static function ( $mode ) use ( &$stack_depths ) {
				$stack_depths[] = count( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Measures how deep each page is written.

				return $mode;
			}
		);

		$this->queue_stock_export( 'inline' );

		$this->assertSame( $this->report_skus(), $this->exported_skus( 'inline' ) );
		$this->assertSame( 100, ReportExporter::get_export_percentage_complete( 'stock', 'inline' ) );
		$this->assertCount( 1, tests_retrieve_phpmailer_instance()->mock_sent, 'The email must be sent once the last page is written.' );
		$this->assertSame( array(), $this->queue->get_methods_called(), 'Nothing is queued when Action Scheduler is not used.' );
		$this->assertCount( 1, array_unique( $stack_depths ), 'Every page must be written at the same stack depth, or a long export runs out of stack.' );
	}

	/**
	 * @testdox An email queued before 11.3.0 waits while a page of its export is still pending.
	 */
	public function test_email_queued_before_pages_were_chained_waits_for_its_pages(): void {
		$user_id    = $this->factory->user->create( array( 'role' => 'administrator' ) );
		$email_hook = ReportExporter::get_action( 'email_report_download_link' );
		$email_args = array( $user_id, 'waiting', 'stock', array() );
		reset_phpmailer_instance();

		// Before 11.3.0 the pages could run out of order, so a later page can report 100% while page 1 is still pending.
		ReportExporter::update_export_percentage_complete( 'stock', 'waiting', 100 );
		as_schedule_single_action( time(), ReportExporter::get_action( 'export_report' ), array( 1, 'waiting', 'stock', array() ), ReportExporter::$group );

		do_action_ref_array( $email_hook, $email_args );

		$this->assertEmpty( tests_retrieve_phpmailer_instance()->mock_sent, 'The email must not go out while a page of its export is pending.' );
		$this->assertNotFalse( as_next_scheduled_action( $email_hook, $email_args, ReportExporter::$group ), 'The email must be queued again to run after the page.' );
	}

	/**
	 * @testdox A page of an export queued before 11.3.0 writes its rows and reports its own position, and queues nothing.
	 */
	public function test_page_of_an_export_queued_before_pages_were_chained(): void {
		$this->paths[] = $this->export_path( 'preupgrade' );
		$this->paths[] = $this->export_path( 'preupgrade' ) . '.headers';

		$this->queue = new FakeQueue();
		ReportExporter::set_queue( $this->queue );

		WC_Helper_Product::create_simple_product();

		// Four arguments, the way the pages of an export queued before 11.3.0 still call it.
		ReportExporter::export_report( 1, 'preupgrade', 'stock', array() );

		$exporter = new ReportCSVExporter();
		$exporter->set_filename( 'wc-stock-report-export-preupgrade' );

		$this->assertSame( 100, ReportExporter::get_export_percentage_complete( 'stock', 'preupgrade' ) );
		$this->assertTrue( $exporter->export_file_exists(), 'The last page must still write the headers row file, or the emailed link is not downloadable.' );
		$this->assertSame( array(), $this->queue->get_methods_called(), 'Its other pages and its email were queued with it, so it must queue nothing.' );
	}

	/**
	 * @testdox An export that never finished is not emailed, and says so in the log.
	 */
	public function test_unfinished_export_is_not_emailed(): void {
		$user_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		reset_phpmailer_instance();
		$mailer = tests_retrieve_phpmailer_instance();

		$logged = array();
		add_filter(
			'woocommerce_logger_log_message',
			function ( $message, $level ) use ( &$logged ) {
				$logged[] = $level . ': ' . $message;

				return $message;
			},
			10,
			2
		);

		ReportExporter::update_export_percentage_complete( 'stock', 'unfinished', 40 );

		ReportExporter::email_report_download_link( $user_id, 'unfinished', 'stock', array() );

		$this->assertEmpty( $mailer->mock_sent, 'An export that never finished must not be emailed.' );
		$this->assertNotEmpty(
			preg_grep( '/^warning: Not emailing the stock report export unfinished/', $logged ),
			'The skipped email must be logged, since the scheduler records the action as complete.'
		);
	}
}
