<?php declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Admin\Features\Fulfillments\Importer;

require_once __DIR__ . '/FulfillmentsCsvReadTracker.php';

use Automattic\WooCommerce\Admin\Features\Fulfillments\Fulfillment;
use Automattic\WooCommerce\Admin\Features\Fulfillments\FulfillmentException;
use Automattic\WooCommerce\Admin\Features\Fulfillments\FulfillmentOrderLock;
use Automattic\WooCommerce\Admin\Features\Fulfillments\Importer\FulfillmentsCsvImporter;
use Automattic\WooCommerce\Admin\Features\Fulfillments\Importer\ImportSession;
use Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper;
use Automattic\WooCommerce\Tests\Admin\Features\Fulfillments\Helpers\FulfillmentsHelper;
use WC_Data_Store;
use WC_Order;

/**
 * Tests for the Fulfillments CSV importer service.
 */
class FulfillmentsCsvImporterTest extends \WC_Unit_Test_Case {

	/**
	 * Column mapping the import tests use; their CSVs list the columns in this order.
	 */
	private const IMPORT_MAPPING = array(
		0 => FulfillmentsCsvImporter::COL_ORDER_NUMBER,
		1 => FulfillmentsCsvImporter::COL_TRACKING_NUMBER,
		2 => FulfillmentsCsvImporter::COL_PROVIDER,
		3 => FulfillmentsCsvImporter::COL_TRACKING_URL,
		4 => FulfillmentsCsvImporter::COL_ITEMS,
	);

	/**
	 * Paths to temporary CSV files created by tests; cleaned up in tearDown.
	 *
	 * @var array<int, string>
	 */
	private array $temp_files = array();

	/**
	 * Register the CSV read tracker and create the fulfillments tables.
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		if ( ! in_array( 'wcimp', stream_get_wrappers(), true ) ) {
			stream_wrapper_register( 'wcimp', FulfillmentsCsvReadTracker::class );
		}
		FulfillmentsHelper::create_tables();
	}

	/**
	 * Retry delay of the order lock before the test, put back in tearDown.
	 *
	 * @var int
	 */
	private int $lock_retry_delay;

	/**
	 * Turn the fulfillments feature on for each test, and make the order lock retry without waiting.
	 */
	public function setUp(): void {
		parent::setUp();
		FulfillmentsHelper::enable_fulfillments();
		$this->lock_retry_delay = $this->lock_retry_delay_property()->getValue();
		$this->lock_retry_delay_property()->setValue( null, 0 );
	}

	/**
	 * Clean up any temp files between tests and put the lock retry delay back.
	 */
	public function tearDown(): void {
		try {
			foreach ( $this->temp_files as $path ) {
				if ( file_exists( $path ) ) {
					wp_delete_file( $path );
				}
			}
			$this->temp_files = array();
			$this->lock_retry_delay_property()->setValue( null, $this->lock_retry_delay );
		} finally {
			parent::tearDown();
		}
	}

	/**
	 * The private static property that holds the retry delay of the order lock.
	 *
	 * @return \ReflectionProperty
	 */
	private function lock_retry_delay_property(): \ReflectionProperty {
		$property = new \ReflectionProperty( FulfillmentOrderLock::class, 'retry_delay' );
		$property->setAccessible( true );
		return $property;
	}

	/**
	 * Run a callback with database errors suppressed, putting the setting back afterwards.
	 *
	 * @param callable $callback Callback.
	 * @return mixed What the callback returned.
	 */
	private function without_db_errors( callable $callback ) {
		global $wpdb;
		$suppressed = $wpdb->suppress_errors( true );
		try {
			return $callback();
		} finally {
			$wpdb->suppress_errors( $suppressed );
		}
	}

	/**
	 * Make the logger record warnings and errors.
	 *
	 * @return \stdClass With `warnings` and `errors`, lists of logged messages.
	 */
	private function record_log(): \stdClass {
		$log    = (object) array(
			'warnings' => array(),
			'errors'   => array(),
		);
		$logger = $this->createMock( \WC_Logger_Interface::class );
		$logger->method( 'warning' )->willReturnCallback(
			function ( $message ) use ( $log ) {
				$log->warnings[] = $message;
			}
		);
		$logger->method( 'error' )->willReturnCallback(
			function ( $message ) use ( $log ) {
				$log->errors[] = $message;
			}
		);
		add_filter(
			'woocommerce_logging_class',
			function () use ( $logger ) {
				return $logger;
			}
		);
		return $log;
	}

	/**
	 * Write the given CSV content to a temp file and return its path.
	 *
	 * @param string $content CSV content.
	 * @return string
	 */
	private function make_csv( string $content ): string {
		$path = wp_tempnam( 'wc-fulfillments-import-' );
		file_put_contents( $path, $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture write.
		$this->temp_files[] = $path;
		return $path;
	}

	/**
	 * Import a CSV the way the import run does: a new importer per chunk, each resuming from the last result.
	 *
	 * @param string               $csv     CSV content with its columns in the order of IMPORT_MAPPING.
	 * @param array<string, mixed> $options Importer options.
	 * @param int                  $limit   Data rows per chunk.
	 * @return array{counts: array<string, int>, rows: array<int, array<string, mixed>>}
	 */
	private function import_csv( string $csv, array $options = array(), int $limit = 200 ): array {
		$file   = $this->make_csv( $csv );
		$state  = array();
		$counts = array_fill_keys(
			array_merge(
				array( FulfillmentsCsvImporter::STATUS_CREATED, FulfillmentsCsvImporter::STATUS_UPDATED, FulfillmentsCsvImporter::STATUS_SKIPPED, FulfillmentsCsvImporter::STATUS_FAILED, 'notified' ),
				array_values( FulfillmentsCsvImporter::SKIP_COUNT_KEYS )
			),
			0
		);
		$rows   = array();
		$chunks = 0;
		do {
			$chunk = ( new FulfillmentsCsvImporter( $file, $options ) )->import_chunk( $limit, self::IMPORT_MAPPING, $state );
			$this->assertArrayNotHasKey( 'error', $chunk );
			foreach ( $chunk['counts'] as $key => $count ) {
				$counts[ $key ] += $count;
			}
			$rows  = array_merge( $rows, $chunk['rows'] );
			$state = $chunk;
			++$chunks;
		} while ( ! $chunk['eof'] && $chunks < 20 );

		return array(
			'counts' => $counts,
			'rows'   => $rows,
		);
	}

	/**
	 * Assert fulfillment items one field at a time.
	 *
	 * @param array<int, int>                  $expected Order item ID => quantity, in the stored order.
	 * @param array<int, array<string, mixed>> $items    Fulfillment items.
	 * @param string                           $message  Assertion message.
	 */
	private function assert_items( array $expected, array $items, string $message = '' ): void {
		$this->assertCount( count( $expected ), $items, $message );
		foreach ( array_keys( $expected ) as $index => $item_id ) {
			$this->assertSame( $item_id, $items[ $index ]['item_id'], $message );
			$this->assertSame( $expected[ $item_id ], $items[ $index ]['qty'], $message );
		}
	}

	/**
	 * Fulfillments of an order that are not deleted.
	 *
	 * @param WC_Order $order Order.
	 * @return array<int, Fulfillment>
	 */
	private function fulfillments_of( WC_Order $order ): array {
		return WC_Data_Store::load( 'order-fulfillment' )->read_fulfillments( WC_Order::class, (string) $order->get_id() );
	}

	/**
	 * @testdox Header aliases (e.g. "Tracking" / "Carrier") are normalized to the canonical columns.
	 */
	public function test_header_aliases_are_accepted(): void {
		$csv  = "Order,Tracking,Carrier\n1,ALIAS-1,ups\n";
		$file = $this->make_csv( $csv );

		$parsed = ( new FulfillmentsCsvImporter( $file ) )->parse_headers();

		$this->assertArrayNotHasKey( 'error', $parsed );
		$this->assertSame(
			array(
				0 => FulfillmentsCsvImporter::COL_ORDER_NUMBER,
				1 => FulfillmentsCsvImporter::COL_TRACKING_NUMBER,
				2 => FulfillmentsCsvImporter::COL_PROVIDER,
			),
			$parsed['detected_mapping']
		);
	}

	/**
	 * @testdox Canonical keys the importer does not know are dropped from the column-aliases filter.
	 */
	public function test_alias_filter_ignores_unknown_canonical_keys(): void {
		$filter = function ( $aliases ) {
			$aliases['warehouse_bay'] = array( 'bay' );
			return $aliases;
		};
		add_filter( 'woocommerce_fulfillments_csv_importer_column_aliases', $filter );

		try {
			$csv    = "order_number,tracking_number,shipment_provider,bay\n1,UNKNOWN-KEY,ups,A1\n";
			$sut    = new FulfillmentsCsvImporter( $this->make_csv( $csv ) );
			$parsed = $sut->parse_headers();
		} finally {
			remove_filter( 'woocommerce_fulfillments_csv_importer_column_aliases', $filter );
		}

		// An unknown key would be auto-detected here even though the importer can never import it.
		$this->assertNotContains( 'warehouse_bay', $parsed['detected_mapping'] );
	}

	/**
	 * @testdox Malformed values from the column-aliases filter are dropped instead of fataling the import.
	 */
	public function test_malformed_alias_filter_output_is_tolerated(): void {
		$filter = function ( $aliases ) {
			// A misbehaving callback: non-array alias list, non-string entries, junk key.
			$aliases[ FulfillmentsCsvImporter::COL_TRACKING_URL ] = 'not-an-array';
			$aliases[ FulfillmentsCsvImporter::COL_ITEMS ]        = array( 42, null, 'items' );
			$aliases[0] = array( 'zero' );
			return $aliases;
		};
		add_filter( 'woocommerce_fulfillments_csv_importer_column_aliases', $filter );

		try {
			$csv    = "order_number,tracking_number,shipment_provider,items\n1,ALIAS-BAD,ups,\n";
			$parsed = ( new FulfillmentsCsvImporter( $this->make_csv( $csv ) ) )->parse_headers();
		} finally {
			remove_filter( 'woocommerce_fulfillments_csv_importer_column_aliases', $filter );
		}

		$this->assertArrayNotHasKey( 'error', $parsed );
		$this->assertSame(
			array(
				0 => FulfillmentsCsvImporter::COL_ORDER_NUMBER,
				1 => FulfillmentsCsvImporter::COL_TRACKING_NUMBER,
				2 => FulfillmentsCsvImporter::COL_PROVIDER,
				3 => FulfillmentsCsvImporter::COL_ITEMS,
			),
			$parsed['detected_mapping'],
			'Valid alias entries must keep working when the filter returns junk for others'
		);
	}

	/**
	 * @testdox parse_headers returns headers, sample row, total and auto-detected mapping.
	 */
	public function test_parse_headers_returns_metadata_and_mapping(): void {
		$csv  = "Order ID,Tracking,Carrier,URL,Items\n"
			. "12345,1Z999AA,UPS,https://example.com,SKU-A:1\n"
			. "67890,1Z000AA,UPS,https://example.com,SKU-B:1\n";
		$file = $this->make_csv( $csv );

		$sut    = new FulfillmentsCsvImporter( $file );
		$parsed = $sut->parse_headers();

		$this->assertArrayNotHasKey( 'error', $parsed );
		$this->assertSame( array( 'Order ID', 'Tracking', 'Carrier', 'URL', 'Items' ), $parsed['headers'] );
		$this->assertSame( array( '12345', '1Z999AA', 'UPS', 'https://example.com', 'SKU-A:1' ), $parsed['sample'] );
		$this->assertSame( 2, $parsed['total'] );
		$this->assertFalse( $parsed['total_capped'], 'A file under the cap has an exact total' );
		$this->assertSame( ',', $parsed['delimiter'] );

		$mapping = $parsed['detected_mapping'];
		$this->assertSame( FulfillmentsCsvImporter::COL_ORDER_NUMBER, $mapping[0] );
		$this->assertSame( FulfillmentsCsvImporter::COL_TRACKING_NUMBER, $mapping[1] );
		$this->assertSame( FulfillmentsCsvImporter::COL_PROVIDER, $mapping[2] );
		$this->assertSame( FulfillmentsCsvImporter::COL_TRACKING_URL, $mapping[3] );
		$this->assertSame( FulfillmentsCsvImporter::COL_ITEMS, $mapping[4] );
	}

	/**
	 * @testdox parse_headers honors an explicit non-comma delimiter.
	 */
	public function test_parse_headers_honors_explicit_delimiter(): void {
		$csv  = "order_number;tracking_number;shipment_provider\n1;TRACK-1;ups\n";
		$file = $this->make_csv( $csv );

		$parsed = ( new FulfillmentsCsvImporter( $file, array( 'delimiter' => ';' ) ) )->parse_headers();

		$this->assertArrayNotHasKey( 'error', $parsed );
		$this->assertSame( ';', $parsed['delimiter'] );
		$this->assertSame( array( 'order_number', 'tracking_number', 'shipment_provider' ), $parsed['headers'] );
	}

	/**
	 * @testdox An empty delimiter option falls back to comma.
	 */
	public function test_empty_delimiter_falls_back_to_comma(): void {
		$csv  = "order_number,tracking_number,shipment_provider\n1,TRACK-1,ups\n";
		$file = $this->make_csv( $csv );

		$parsed = ( new FulfillmentsCsvImporter( $file, array( 'delimiter' => '' ) ) )->parse_headers();

		$this->assertArrayNotHasKey( 'error', $parsed );
		$this->assertSame( ',', $parsed['delimiter'] );
	}

	/**
	 * @testdox A multi-character delimiter is clamped to its first byte so fgetcsv() does not throw.
	 */
	public function test_multi_character_delimiter_is_clamped_to_single_byte(): void {
		$csv  = "order_number;tracking_number;shipment_provider\n1;TRACK-1;ups\n";
		$file = $this->make_csv( $csv );

		$parsed = ( new FulfillmentsCsvImporter( $file, array( 'delimiter' => ';;' ) ) )->parse_headers();

		$this->assertArrayNotHasKey( 'error', $parsed );
		$this->assertSame( ';', $parsed['delimiter'] );
	}

	/**
	 * @testdox An enclosure fgetcsv() cannot take falls back to the double quote instead of throwing.
	 *
	 * @testWith ["ab"]
	 *           [""]
	 *           [["\""]]
	 *
	 * @param mixed $enclosure Enclosure option.
	 */
	public function test_invalid_enclosure_falls_back_to_double_quote( $enclosure ): void {
		$csv  = "\"order_number\",\"tracking_number\",\"shipment_provider\"\n\"1\",\"TRACK, 1\",\"ups\"\n";
		$file = $this->make_csv( $csv );

		$parsed = ( new FulfillmentsCsvImporter( $file, array( 'enclosure' => $enclosure ) ) )->parse_headers();

		$this->assertArrayNotHasKey( 'error', $parsed, 'An unusable enclosure must not fail the parse' );
		$this->assertSame( array( 'order_number', 'tracking_number', 'shipment_provider' ), $parsed['headers'], 'Headers must be read with the default enclosure' );
		$this->assertSame( array( '1', 'TRACK, 1', 'ups' ), $parsed['sample'], 'The enclosed comma must stay inside its field' );
	}

	/**
	 * @testdox A multibyte delimiter falls back to comma instead of a truncated byte fragment.
	 */
	public function test_multibyte_delimiter_falls_back_to_comma(): void {
		// Em dash and left double quotation mark, written as UTF-8 byte sequences.
		$this->assertSame( ',', FulfillmentsCsvImporter::normalize_delimiter( "\xE2\x80\x94" ) );
		$this->assertSame( ',', FulfillmentsCsvImporter::normalize_delimiter( "\xE2\x80\x9C" ) );
		$this->assertSame( "\t", FulfillmentsCsvImporter::normalize_delimiter( "\t" ), 'ASCII control delimiters like tab must be preserved' );
		$this->assertSame( '|', FulfillmentsCsvImporter::normalize_delimiter( '|' ) );
	}

	/**
	 * @testdox The spelled-out tab forms map to a tab character.
	 *
	 * @testWith ["\\t"]
	 *           ["\\\\t"]
	 *           ["tab"]
	 *           ["TAB"]
	 *
	 * @param string $spelling Delimiter input.
	 */
	public function test_tab_spellings_map_to_tab( string $spelling ): void {
		$this->assertSame( "\t", FulfillmentsCsvImporter::normalize_delimiter( $spelling ) );
		$this->assertTrue( FulfillmentsCsvImporter::is_tab_spelling( $spelling ) );
	}

	/**
	 * @testdox Line breaks and the enclosure character fall back to comma.
	 *
	 * @testWith ["\n"]
	 *           ["\r"]
	 *           ["\""]
	 *
	 * @param string $delimiter Delimiter input.
	 */
	public function test_unusable_delimiters_fall_back_to_comma( string $delimiter ): void {
		$this->assertSame( ',', FulfillmentsCsvImporter::normalize_delimiter( $delimiter ) );
		$this->assertFalse( FulfillmentsCsvImporter::is_tab_spelling( $delimiter ) );
	}

	/**
	 * @testdox parse_headers reads a tab-separated file when the delimiter is spelled out.
	 */
	public function test_parse_headers_honors_spelled_out_tab_delimiter(): void {
		$file = $this->make_csv( "order_number\ttracking_number\tshipment_provider\n1\tTAB-1\tups\n" );

		$parsed = ( new FulfillmentsCsvImporter( $file ) )->parse_headers( 'tab' );

		$this->assertArrayNotHasKey( 'error', $parsed );
		$this->assertSame( "\t", $parsed['delimiter'] );
		$this->assertSame( array( 'order_number', 'tracking_number', 'shipment_provider' ), $parsed['headers'] );
		$this->assertSame( array( '1', 'TAB-1', 'ups' ), $parsed['sample'] );
	}

	/**
	 * @testdox parse_headers strips a UTF-8 BOM from the first header cell.
	 */
	public function test_parse_headers_strips_bom(): void {
		$file = $this->make_csv( "\xEF\xBB\xBForder_number,tracking_number,shipment_provider\n1,BOM-1,ups\n" );

		$parsed = ( new FulfillmentsCsvImporter( $file ) )->parse_headers();

		$this->assertArrayNotHasKey( 'error', $parsed );
		$this->assertSame( 'order_number', $parsed['headers'][0] );
		$this->assertSame( FulfillmentsCsvImporter::COL_ORDER_NUMBER, $parsed['detected_mapping'][0] );
	}

	/**
	 * @testdox parse_headers reports zero rows and no sample for a header-only file.
	 */
	public function test_parse_headers_reports_zero_rows_for_header_only_file(): void {
		$file = $this->make_csv( "order_number,tracking_number,shipment_provider\n" );

		$parsed = ( new FulfillmentsCsvImporter( $file ) )->parse_headers();

		$this->assertArrayNotHasKey( 'error', $parsed );
		$this->assertSame( 0, $parsed['total'] );
		$this->assertSame( array(), $parsed['sample'] );
		$this->assertSame( array( 'order_number', 'tracking_number', 'shipment_provider' ), $parsed['headers'] );
	}

	/**
	 * @testdox parse_headers skips blank lines before the header.
	 */
	public function test_parse_headers_skips_leading_blank_lines(): void {
		$file = $this->make_csv( "\n\norder_number,tracking_number,shipment_provider\n1,BLANK-1,ups\n" );

		$parsed = ( new FulfillmentsCsvImporter( $file ) )->parse_headers();

		$this->assertArrayNotHasKey( 'error', $parsed );
		$this->assertSame( array( 'order_number', 'tracking_number', 'shipment_provider' ), $parsed['headers'] );
		$this->assertSame( 1, $parsed['total'] );
		$this->assertSame( array( '1', 'BLANK-1', 'ups' ), $parsed['sample'] );
	}

	/**
	 * @testdox parse_headers reports an empty CSV when the file holds only blank lines.
	 */
	public function test_parse_headers_reports_empty_csv_for_blank_lines_only(): void {
		$file = $this->make_csv( "\n\n,,\n" );

		$parsed = ( new FulfillmentsCsvImporter( $file ) )->parse_headers();

		$this->assertArrayHasKey( 'error', $parsed );
		$this->assertSame( 'empty_csv', $parsed['error']['code'] );
	}

	/**
	 * @testdox parse_headers does not count blank data lines towards the total.
	 */
	public function test_parse_headers_ignores_blank_data_lines(): void {
		$file = $this->make_csv( "order_number,tracking_number,shipment_provider\n\n1,ROW-1,ups\n,,\n   \n2,ROW-2,ups\n\n" );

		$parsed = ( new FulfillmentsCsvImporter( $file ) )->parse_headers();

		$this->assertArrayNotHasKey( 'error', $parsed );
		$this->assertSame( 2, $parsed['total'] );
		$this->assertSame( array( '1', 'ROW-1', 'ups' ), $parsed['sample'] );
	}

	/**
	 * @testdox A file larger than the cap stops at 5,001 rows and does not read the rest.
	 */
	public function test_parse_headers_stops_before_the_rest_of_an_over_cap_file(): void {
		$prefix = "order_number,tracking_number,shipment_provider\n";
		for ( $i = 1; $i <= FulfillmentsCsvImporter::MAX_IMPORT_ROWS + 2; $i++ ) {
			$prefix .= "1,OVER-{$i},ups\n";
		}
		$tail = str_repeat( "9,TAIL,ups\n", 200000 );
		$path = $this->make_csv( $prefix . $tail );

		FulfillmentsCsvReadTracker::$max_position = 0;
		$parsed                                   = ( new FulfillmentsCsvImporter( 'wcimp://' . $path ) )->parse_headers();

		$this->assertSame( FulfillmentsCsvImporter::MAX_IMPORT_ROWS + 1, $parsed['total'] );
		$this->assertTrue( $parsed['total_capped'], 'MAX+2 data rows must set the sentinel and stop' );
		$this->assertLessThan( filesize( $path ), FulfillmentsCsvReadTracker::$max_position, 'The tail past the cap must not be read' );
		$this->assertLessThan( strlen( $prefix ) + 65536, FulfillmentsCsvReadTracker::$max_position, 'Reading must stop within one read-ahead of the proving row' );
	}

	/**
	 * @testdox A file with exactly one row past the cap still reports that exact total.
	 */
	public function test_parse_headers_exact_total_one_row_past_the_cap_is_not_a_sentinel(): void {
		$csv = "order_number,tracking_number,shipment_provider\n";
		for ( $i = 1; $i <= FulfillmentsCsvImporter::MAX_IMPORT_ROWS + 1; $i++ ) {
			$csv .= "1,EXACT-{$i},ups\n";
		}
		$csv .= "\n,,,\n";

		$parsed = ( new FulfillmentsCsvImporter( $this->make_csv( $csv ) ) )->parse_headers();

		$this->assertSame( FulfillmentsCsvImporter::MAX_IMPORT_ROWS + 1, $parsed['total'] );
		$this->assertFalse( $parsed['total_capped'], 'Exactly 5,001 data rows is a real total, not the over-cap sentinel' );
	}

	/**
	 * @testdox Blank rows do not count toward the import cap.
	 */
	public function test_parse_headers_does_not_count_blank_rows_toward_the_cap(): void {
		$csv = "order_number,tracking_number,shipment_provider\n";
		for ( $i = 1; $i <= FulfillmentsCsvImporter::MAX_IMPORT_ROWS; $i++ ) {
			$csv .= "1,CAP-{$i},ups\n,,,\n";
		}

		$parsed = ( new FulfillmentsCsvImporter( $this->make_csv( $csv ) ) )->parse_headers();

		$this->assertSame( FulfillmentsCsvImporter::MAX_IMPORT_ROWS, $parsed['total'] );
		$this->assertFalse( $parsed['total_capped'], 'Blank rows between data rows must not push the file over the cap' );
	}

	/**
	 * @testdox The first of two headers mapping to the same canonical column wins.
	 */
	public function test_parse_headers_first_duplicate_header_wins(): void {
		$file = $this->make_csv( "tracking_number,tracking,order_number,shipment_provider\nT-1,T-2,1,ups\n" );

		$parsed = ( new FulfillmentsCsvImporter( $file ) )->parse_headers();

		$this->assertSame( FulfillmentsCsvImporter::COL_TRACKING_NUMBER, $parsed['detected_mapping'][0] );
		$this->assertArrayNotHasKey( 1, $parsed['detected_mapping'] );
		$this->assertSame( FulfillmentsCsvImporter::COL_ORDER_NUMBER, $parsed['detected_mapping'][2] );
	}

	/**
	 * @testdox parse_headers handles CRLF line endings without leaking the carriage return into cells.
	 */
	public function test_parse_headers_handles_crlf_line_endings(): void {
		$file = $this->make_csv( "order_number,tracking_number,shipment_provider\r\n1,CRLF-1,ups\r\n2,CRLF-2,ups\r\n" );

		$parsed = ( new FulfillmentsCsvImporter( $file ) )->parse_headers();

		$this->assertArrayNotHasKey( 'error', $parsed );
		$this->assertSame( array( 'order_number', 'tracking_number', 'shipment_provider' ), $parsed['headers'] );
		$this->assertSame( array( '1', 'CRLF-1', 'ups' ), $parsed['sample'] );
		$this->assertSame( 2, $parsed['total'] );
	}

	/**
	 * @testdox An alias added through the filter is matched regardless of its casing and punctuation.
	 */
	public function test_alias_filter_entries_are_normalized(): void {
		$filter = function ( $aliases ) {
			$aliases[ FulfillmentsCsvImporter::COL_ORDER_NUMBER ][] = 'PO Number';
			return $aliases;
		};
		add_filter( 'woocommerce_fulfillments_csv_importer_column_aliases', $filter );

		try {
			$file   = $this->make_csv( "po_number,tracking_number,shipment_provider\n1,PO-1,ups\n" );
			$parsed = ( new FulfillmentsCsvImporter( $file ) )->parse_headers();
		} finally {
			remove_filter( 'woocommerce_fulfillments_csv_importer_column_aliases', $filter );
		}

		$this->assertSame( FulfillmentsCsvImporter::COL_ORDER_NUMBER, $parsed['detected_mapping'][0] );
	}

	/**
	 * @testdox The default aliases are used when the filter leaves nothing usable.
	 */
	public function test_alias_filter_without_usable_entries_falls_back_to_defaults(): void {
		$filter = function () {
			return array( FulfillmentsCsvImporter::COL_ORDER_NUMBER => array( 42, '', '  ' ) );
		};
		add_filter( 'woocommerce_fulfillments_csv_importer_column_aliases', $filter );

		try {
			$file   = $this->make_csv( "order_number,tracking_number,shipment_provider\n1,DEF-1,ups\n" );
			$parsed = ( new FulfillmentsCsvImporter( $file ) )->parse_headers();
		} finally {
			remove_filter( 'woocommerce_fulfillments_csv_importer_column_aliases', $filter );
		}

		$this->assertSame(
			array(
				0 => FulfillmentsCsvImporter::COL_ORDER_NUMBER,
				1 => FulfillmentsCsvImporter::COL_TRACKING_NUMBER,
				2 => FulfillmentsCsvImporter::COL_PROVIDER,
			),
			$parsed['detected_mapping']
		);
	}

	/**
	 * @testdox parse_headers reports an error when the file is empty.
	 */
	public function test_parse_headers_reports_empty_csv(): void {
		$file   = $this->make_csv( '' );
		$parsed = ( new FulfillmentsCsvImporter( $file ) )->parse_headers( ',' );

		$this->assertArrayHasKey( 'error', $parsed );
		$this->assertSame( 'empty_csv', $parsed['error']['code'] );
	}

	/**
	 * @testdox parse_headers reports an error when the file is missing.
	 */
	public function test_parse_headers_reports_missing_file(): void {
		$parsed = ( new FulfillmentsCsvImporter( '/nonexistent/path/missing.csv' ) )->parse_headers( ',' );

		$this->assertArrayHasKey( 'error', $parsed );
		$this->assertSame( 'file_not_readable', $parsed['error']['code'] );
	}

	/**
	 * @testdox Rows whose cells all trim to empty are blank, including ",,," and whitespace.
	 */
	public function test_blank_rows_include_empty_fields_and_whitespace(): void {
		$file = $this->make_csv( ",,,\n   \norder_number,tracking_number,shipment_provider\n , , \n1,ROW-1,ups\n\t\t\t\n0,0,ups\n,,,\n" );

		$parsed = ( new FulfillmentsCsvImporter( $file ) )->parse_headers();
		$read   = ( new FulfillmentsCsvImporter( $file ) )->read_data_rows( 0, 10 );

		$this->assertArrayNotHasKey( 'error', $parsed );
		$this->assertSame( array( 'order_number', 'tracking_number', 'shipment_provider' ), $parsed['headers'] );
		$this->assertSame( 2, $parsed['total'], 'Only the two non-blank data rows count' );
		$this->assertSame( array( '1', 'ROW-1', 'ups' ), $parsed['sample'] );
		$this->assertSame( $parsed['total'], $read['consumed'] );
		$this->assertSame(
			array(
				array(
					'row_number' => 5,
					'cells'      => array( '1', 'ROW-1', 'ups' ),
				),
				array(
					'row_number' => 7,
					'cells'      => array( '0', '0', 'ups' ),
				),
			),
			$read['rows'],
			'Physical record numbers keep the leading blanks, the header, and the blank data rows'
		);
		$this->assertSame( 3, $read['header_row_number'] );
		$this->assertTrue( $read['eof'] );
	}

	/**
	 * @testdox Offset fast-forward and a resumed byte offset both count only real data rows.
	 */
	public function test_read_data_rows_skips_and_resumes_on_real_data_rows(): void {
		$file = $this->make_csv( "\norder_number,tracking_number,shipment_provider\n\n1,ONE,ups\n,,,\n , , \n2,TWO,ups\n\n3,THREE,ups\n" );
		$sut  = new FulfillmentsCsvImporter( $file );

		$first = $sut->read_data_rows( 0, 1 );
		$this->assertSame( 4, $first['rows'][0]['row_number'], 'The first data row keeps its physical record number' );
		$this->assertSame( array( '1', 'ONE', 'ups' ), $first['rows'][0]['cells'] );
		$this->assertSame( 1, $first['consumed'] );
		$this->assertSame( 0, $first['skipped'] );
		$this->assertFalse( $first['eof'] );
		$this->assertSame( 7, $first['next_record_number'], 'The saved record number moves past the blank rows after the first data row' );

		$resumed = $sut->read_data_rows(
			0,
			1,
			array(
				'byte_offset'   => $first['byte_offset'],
				'record_number' => $first['next_record_number'],
			)
		);
		$this->assertSame( array( '2', 'TWO', 'ups' ), $resumed['rows'][0]['cells'] );
		$this->assertSame( 7, $resumed['rows'][0]['row_number'] );

		$skipped = $sut->read_data_rows( 1, 1 );
		$this->assertSame( $resumed['rows'], $skipped['rows'], 'Skipping one data row lands on the same record as the byte offset' );
		$this->assertSame( 1, $skipped['skipped'] );
		$this->assertSame( 1, $skipped['consumed'] );
		$this->assertFalse( $skipped['eof'] );

		$rest = $sut->read_data_rows(
			0,
			10,
			array(
				'byte_offset'   => $resumed['byte_offset'],
				'record_number' => $resumed['next_record_number'],
			)
		);
		$this->assertSame( array( '3', 'THREE', 'ups' ), $rest['rows'][0]['cells'] );
		$this->assertTrue( $rest['eof'], 'Trailing blank rows are not another data row' );
		$this->assertSame( 1, $rest['consumed'] );
	}

	/**
	 * @testdox A CR-only file is rejected and the merchant is told to re-save it as CSV.
	 */
	public function test_cr_only_line_endings_are_rejected(): void {
		$file   = $this->make_csv( "order_number,tracking_number,shipment_provider\r1,CR-1,ups\r2,CR-2,ups\r" );
		$parsed = ( new FulfillmentsCsvImporter( $file ) )->parse_headers();
		$read   = ( new FulfillmentsCsvImporter( $file ) )->read_data_rows( 0, 10 );

		$this->assertSame( 'cr_line_endings', $parsed['error']['code'] );
		$this->assertStringContainsString( 'Re-save', $parsed['error']['message'] );
		$this->assertStringContainsString( 'CSV', $parsed['error']['message'] );
		$this->assertSame( 'cr_line_endings', $read['error']['code'] );
	}

	/**
	 * @testdox Windows-1252 cells are converted at the shared read boundary, and valid UTF-8 cells are left unchanged.
	 *
	 * Each cell is checked for well-formed UTF-8 on its own. Conversion uses
	 * mb_convert_encoding when that exists, otherwise iconv. This environment
	 * has mbstring, so the iconv-only branch and the neither-available branch
	 * are not executed. When neither converter exists, an invalid cell returns
	 * unsupported_encoding instead of the raw bytes.
	 */
	public function test_character_encoding_is_normalized_for_prepare_and_row_reads(): void {
		$utf8_file = $this->make_csv( "caf\xC3\xA9,tracking_number,shipment_provider\n1,Spediteur M\xC3\xBCller,ups\n" );
		$utf8      = ( new FulfillmentsCsvImporter( $utf8_file ) )->parse_headers();
		$this->assertSame( 'café', $utf8['headers'][0], 'Valid UTF-8 headers must not be reinterpreted as Windows-1252' );
		$this->assertSame( 'Spediteur Müller', $utf8['sample'][1] );

		$euro    = "\xE2\x82\xAC";
		$padding = str_repeat( 'a', 9000 );
		$long    = ( new FulfillmentsCsvImporter( $this->make_csv( "order_number,tracking_number,shipment_provider\n1,{$padding}{$euro}{$padding},ups\n" ) ) )->parse_headers();
		$this->assertSame( $padding . $euro . $padding, $long['sample'][1], 'A multibyte character past a read boundary must stay valid UTF-8' );

		$legacy_file = $this->make_csv( "order_number,tracking_number,shipment_provider\n1,\xC3\xA9,Spediteur M\xFCller\n" );
		$legacy      = ( new FulfillmentsCsvImporter( $legacy_file ) )->parse_headers();
		$can_convert = function_exists( 'mb_convert_encoding' ) || function_exists( 'iconv' );
		if ( ! $can_convert ) {
			$this->assertSame( 'unsupported_encoding', $legacy['error']['code'], 'Invalid text must not be returned raw when it cannot be converted' );
			return;
		}

		$legacy_rows = ( new FulfillmentsCsvImporter( $legacy_file ) )->read_data_rows( 0, 1 );
		$this->assertSame( 'é', $legacy['sample'][1], 'A valid UTF-8 cell is kept even when another cell in the row is Windows-1252' );
		$this->assertSame( 'Spediteur Müller', $legacy['sample'][2], 'A Windows-1252 cell is converted on its own' );
		$this->assertSame( $legacy['sample'], $legacy_rows['rows'][0]['cells'], 'Prepare and the row reader must decode the same text' );
	}

	/**
	 * @testdox A resumed read keeps BOM-stripped offsets and decodes each cell on its own.
	 */
	public function test_read_data_rows_resume_keeps_bom_offset_and_encoding(): void {
		if ( ! function_exists( 'mb_convert_encoding' ) && ! function_exists( 'iconv' ) ) {
			$this->markTestSkipped( 'Windows-1252 conversion is unavailable in this environment.' );
		}

		$file = $this->make_csv( "\xEF\xBB\xBForder_number,tracking_number,shipment_provider\n1,ONE,M\xFCller\n2,\xC3\xA9,TWO\n" );
		$sut  = new FulfillmentsCsvImporter( $file );

		$first = $sut->read_data_rows( 0, 1 );
		$this->assertSame( 'order_number', $first['headers'][0], 'The BOM must not remain on the header' );
		$this->assertSame( 'Müller', $first['rows'][0]['cells'][2] );

		$second = $sut->read_data_rows(
			0,
			1,
			array(
				'byte_offset'   => $first['byte_offset'],
				'record_number' => $first['next_record_number'],
			)
		);
		$this->assertSame( 'order_number', $second['headers'][0], 'Resuming must strip the BOM before seeking' );
		$this->assertSame( 'é', $second['rows'][0]['cells'][1], 'A valid UTF-8 cell in a later row is kept as it is' );
		$this->assertSame( 'TWO', $second['rows'][0]['cells'][2] );
		$this->assertSame( $first['next_record_number'], $second['rows'][0]['row_number'] );
	}

	/**
	 * @testdox An enclosure fgetcsv() would misread falls back to the double quote.
	 */
	public function test_unusable_enclosure_values_fall_back_to_double_quote(): void {
		$csv = "order_number,tracking_number,shipment_provider\n1042,\"1Z999,AA\",\"Acme, Inc\"\n";
		foreach ( array( "\n", "\r", ',', "\x80" ) as $enclosure ) {
			$parsed = ( new FulfillmentsCsvImporter( $this->make_csv( $csv ), array( 'enclosure' => $enclosure ) ) )->parse_headers();
			$this->assertSame( array( '1042', '1Z999,AA', 'Acme, Inc' ), $parsed['sample'], 'A line break, the delimiter, or a non-ASCII enclosure must not split quoted fields' );
		}

		$this->assertSame( '"', FulfillmentsCsvImporter::normalize_enclosure( ';', ';' ) );
		$semicolon = "\"order_number\";\"tracking_number\";\"shipment_provider\"\n\"1\";\"TRACK; 1\";\"ups\"\n";
		$parsed    = ( new FulfillmentsCsvImporter(
			$this->make_csv( $semicolon ),
			array(
				'delimiter' => ';',
				'enclosure' => ';',
			)
		) )->parse_headers();
		$this->assertSame( ';', $parsed['delimiter'] );
		$this->assertSame( array( '1', 'TRACK; 1', 'ups' ), $parsed['sample'] );
	}

	/**
	 * @testdox A one-byte enclosure other than the delimiter is kept.
	 */
	public function test_single_quote_enclosure_is_preserved(): void {
		$csv    = "'order_number','tracking_number','shipment_provider'\n'1','TRACK, 1','ups'\n";
		$parsed = ( new FulfillmentsCsvImporter( $this->make_csv( $csv ), array( 'enclosure' => "'" ) ) )->parse_headers();

		$this->assertSame( array( 'order_number', 'tracking_number', 'shipment_provider' ), $parsed['headers'] );
		$this->assertSame( array( '1', 'TRACK, 1', 'ups' ), $parsed['sample'] );
	}

	/**
	 * @testdox mapping_to_header_map keeps the first column for a repeated canonical key.
	 */
	public function test_mapping_to_header_map_keeps_the_first_duplicate_canonical_key(): void {
		$map = FulfillmentsCsvImporter::mapping_to_header_map(
			array(
				0   => 'order_number',
				1   => 'order_number',
				2   => '',
				3   => ' tracking_number ',
				'4' => 'shipment_provider',
				5   => 12,
			)
		);

		$this->assertSame(
			array(
				'order_number'      => 0,
				'tracking_number'   => 3,
				'shipment_provider' => 4,
			),
			$map,
			'Empty and non-string targets are ignored, and the first duplicate canonical key wins'
		);
	}

	/**
	 * @testdox find_missing_required_columns reports order number, tracking number, and shipment provider.
	 */
	public function test_find_missing_required_columns_reports_the_required_set(): void {
		$this->assertSame(
			array(),
			FulfillmentsCsvImporter::find_missing_required_columns(
				array(
					'order_number'      => 0,
					'tracking_number'   => 1,
					'shipment_provider' => 2,
					'tracking_url'      => 3,
					'items'             => 4,
				)
			)
		);
		$this->assertSame(
			array( 'order_number', 'shipment_provider' ),
			FulfillmentsCsvImporter::find_missing_required_columns(
				array(
					'tracking_number' => 1,
					'tracking_url'    => 3,
					'items'           => 4,
				)
			),
			'Optional columns do not satisfy a missing required column'
		);
	}

	/**
	 * @testdox The prepare total and a chunked read agree on every blank-line shape and every chunk size.
	 */
	public function test_prepare_total_matches_a_chunked_read_across_blank_line_shapes(): void {
		$csv  = "\n";
		$csv .= ",,,\n";
		$csv .= "order_number,tracking_number,shipment_provider\n";
		$csv .= "1,ONE,ups\n";
		$csv .= "\n";
		$csv .= "2,TWO,ups\n";
		$csv .= ",,,\n";
		$csv .= "3,THREE,ups\n";
		$csv .= "4,FOUR,ups\n";
		$csv .= " , , \n";
		$csv .= "\n";
		$csv .= "5,FIVE,ups\n";
		$csv .= "6,SIX,ups\n";
		$csv .= "\n\n";
		$file = $this->make_csv( $csv );
		$sut  = new FulfillmentsCsvImporter( $file );

		$parsed = $sut->parse_headers();
		$this->assertSame( 6, $parsed['total'], 'Six real data rows, blank records excluded' );

		$whole = $sut->read_data_rows( 0, 100 );
		$this->assertSame( array( 4, 6, 8, 9, 12, 13 ), array_column( $whole['rows'], 'row_number' ), 'Row numbers are the physical record numbers in the file' );
		$this->assertSame( 3, $whole['header_row_number'] );

		for ( $chunk = 1; $chunk <= 8; $chunk++ ) {
			$rows    = array();
			$options = array();
			$calls   = 0;
			do {
				$result = $sut->read_data_rows( 0, $chunk, $options );
				$this->assertArrayNotHasKey( 'error', $result, "Chunk size {$chunk} must read cleanly" );
				$rows    = array_merge( $rows, $result['rows'] );
				$options = array(
					'byte_offset'   => $result['byte_offset'],
					'record_number' => $result['next_record_number'],
				);
				++$calls;
			} while ( ! $result['eof'] && $calls < 50 );

			$this->assertSame( $parsed['total'], count( $rows ), "Chunk size {$chunk} must return exactly the prepare total" );
			$this->assertSame( $whole['rows'], $rows, "Chunk size {$chunk} must return the same rows and row numbers as one read" );
		}
	}

	/**
	 * @testdox A blank record on the chunk boundary is neither returned nor counted on resume.
	 */
	public function test_blank_record_on_a_chunk_boundary_is_skipped_once(): void {
		$file = $this->make_csv( "order_number,tracking_number,shipment_provider\n1,ONE,ups\n2,TWO,ups\n,,,\n\n3,THREE,ups\n" );
		$sut  = new FulfillmentsCsvImporter( $file );

		$first = $sut->read_data_rows( 0, 2 );
		$this->assertSame( array( 2, 3 ), array_column( $first['rows'], 'row_number' ) );
		$this->assertFalse( $first['eof'], 'A real row remains after the blank records' );
		$this->assertSame( 6, $first['next_record_number'], 'The resume point is the next real row, past both blank records' );

		$second = $sut->read_data_rows(
			0,
			2,
			array(
				'byte_offset'   => $first['byte_offset'],
				'record_number' => $first['next_record_number'],
			)
		);
		$this->assertSame(
			array(
				array(
					'row_number' => 6,
					'cells'      => array( '3', 'THREE', 'ups' ),
				),
			),
			$second['rows']
		);
		$this->assertSame( 1, $second['consumed'] );
		$this->assertTrue( $second['eof'] );
	}

	/**
	 * @testdox Cells are decoded one at a time, so UTF-8 and Windows-1252 text in the same file both come out right.
	 */
	public function test_mixed_encoding_file_decodes_each_cell_on_its_own(): void {
		if ( ! function_exists( 'mb_convert_encoding' ) && ! function_exists( 'iconv' ) ) {
			$this->markTestSkipped( 'Windows-1252 conversion is unavailable in this environment.' );
		}

		$file = $this->make_csv( "order_number,tracking_number,shipment_provider\n101,1Z1,Spediteur M\xC3\xBCller\n102,1Z2,Caf\xE9\n" );

		$parsed = ( new FulfillmentsCsvImporter( $file ) )->parse_headers();
		$this->assertSame( 'Spediteur Müller', $parsed['sample'][2], 'A valid UTF-8 cell must not be re-decoded because another row is Windows-1252' );

		$rows = ( new FulfillmentsCsvImporter( $file ) )->read_data_rows( 0, 2 );
		$this->assertSame( 'Spediteur Müller', $rows['rows'][0]['cells'][2] );
		$this->assertSame( 'Café', $rows['rows'][1]['cells'][2], 'A Windows-1252 cell is converted on its own' );
	}

	/**
	 * @testdox A UTF-16 file is rejected with or without a BOM and the merchant is told to re-save it as UTF-8.
	 */
	public function test_utf16_files_are_rejected(): void {
		$text  = "order_number,tracking_number,shipment_provider\n101,1Z1,ups\n";
		$utf16 = '';
		foreach ( str_split( $text ) as $char ) {
			$utf16 .= $char . "\0";
		}

		foreach ( array( "\xFF\xFE" . $utf16, $utf16, "\xFE\xFF" . strrev( $utf16 ) ) as $content ) {
			$file   = $this->make_csv( $content );
			$parsed = ( new FulfillmentsCsvImporter( $file ) )->parse_headers();
			$read   = ( new FulfillmentsCsvImporter( $file ) )->read_data_rows( 0, 10 );

			$this->assertSame( 'utf16_encoding', $parsed['error']['code'] ?? null, 'UTF-16 must be rejected instead of parsed into unmappable headers' );
			$this->assertStringContainsString( 'UTF-8', $parsed['error']['message'] );
			$this->assertSame( 'utf16_encoding', $read['error']['code'] ?? null, 'The row reader must reject the same file' );
		}
	}

	/**
	 * @testdox Stream paths without a readable file are rejected like any other unreadable path.
	 */
	public function test_unreadable_stream_paths_are_rejected(): void {
		foreach ( array( 'php://memory', 'data://text/plain,order_number%0A1%0A' ) as $path ) {
			$parsed = ( new FulfillmentsCsvImporter( $path ) )->parse_headers();
			$this->assertSame( 'file_not_readable', $parsed['error']['code'] ?? null, "{$path} must not bypass the readability check" );
		}
	}

	/**
	 * @testdox A data row shorter than the header is padded with empty strings in the sample and in read rows.
	 */
	public function test_short_rows_are_padded_to_the_header_width(): void {
		$file = $this->make_csv(
			"order_number,tracking_number,shipment_provider,tracking_url\n"
			. "1042,1Z999\n"
			. "1043,1Z998,ups,https://example.com/t,extra\n"
			. "1044\n"
		);

		$parsed = ( new FulfillmentsCsvImporter( $file ) )->parse_headers();
		$this->assertSame( array( '1042', '1Z999', '', '' ), $parsed['sample'], 'The sample must have one entry per header cell' );
		$this->assertSame( 3, $parsed['total'] );

		$read = ( new FulfillmentsCsvImporter( $file ) )->read_data_rows( 0, 10 );
		$this->assertCount( 3, $read['rows'] );
		$this->assertSame( array( '1042', '1Z999', '', '' ), $read['rows'][0]['cells'], 'A two-cell row must be padded to four cells' );
		$this->assertSame( array( '1043', '1Z998', 'ups', 'https://example.com/t', 'extra' ), $read['rows'][1]['cells'], 'A longer row keeps its extra cell' );
		$this->assertSame( array( '1044', '', '', '' ), $read['rows'][2]['cells'], 'A one-cell row must be padded to four cells' );

		$header_map = FulfillmentsCsvImporter::mapping_to_header_map( $parsed['detected_mapping'] );
		foreach ( $read['rows'] as $row ) {
			foreach ( $header_map as $canonical => $index ) {
				$this->assertIsString( $row['cells'][ $index ], "Row {$row['row_number']} must have a string at the {$canonical} index" );
			}
		}

		$first   = ( new FulfillmentsCsvImporter( $file ) )->read_data_rows( 0, 1 );
		$resumed = ( new FulfillmentsCsvImporter( $file ) )->read_data_rows(
			0,
			10,
			array(
				'byte_offset'   => $first['byte_offset'],
				'record_number' => $first['next_record_number'],
			)
		);
		$this->assertSame( array( '1044', '', '', '' ), $resumed['rows'][1]['cells'], 'Padding must apply on the resume path too' );
	}

	/**
	 * @testdox Header and data cells are trimmed on both the prepare and the row-read path.
	 */
	public function test_cells_are_trimmed_in_headers_sample_and_rows(): void {
		$file = $this->make_csv(
			" order_number , Tracking ,Carrier\n"
			. "1042, 1Z999 , ups \n"
			. "\t1043 ,\" 1Z998 \",\"usps\"\n"
		);

		$parsed = ( new FulfillmentsCsvImporter( $file ) )->parse_headers();
		$this->assertSame( array( 'order_number', 'Tracking', 'Carrier' ), $parsed['headers'], 'Header cells must be trimmed' );
		$this->assertSame( array( '1042', '1Z999', 'ups' ), $parsed['sample'], 'Sample cells must be trimmed' );
		$this->assertSame(
			array(
				0 => 'order_number',
				1 => 'tracking_number',
				2 => 'shipment_provider',
			),
			$parsed['detected_mapping']
		);

		$read = ( new FulfillmentsCsvImporter( $file ) )->read_data_rows( 0, 10 );
		$this->assertSame( array( '1042', '1Z999', 'ups' ), $read['rows'][0]['cells'] );
		$this->assertSame( array( '1043', '1Z998', 'usps' ), $read['rows'][1]['cells'], 'Whitespace inside a quoted cell and a leading tab are trimmed too' );
		$this->assertSame( $parsed['headers'], $read['headers'], 'Both paths must return the same trimmed headers' );
	}

	/**
	 * @testdox resolve_chunk_size() keeps the filtered size between 1 and 1000, and at most 25 while notifying.
	 * @testWith [null, false, 200]
	 *           [50, false, 50]
	 *           ["75", false, 75]
	 *           [0, false, 200]
	 *           ["junk", false, 200]
	 *           [5000, false, 1000]
	 *           [[500], false, 200]
	 *           [null, true, 25]
	 *           [10, true, 10]
	 *           [500, true, 25]
	 *
	 * @param mixed $filtered Value the filter returns; null leaves the default.
	 * @param bool  $notify   Whether the import notifies customers.
	 * @param int   $expected Expected chunk size.
	 */
	public function test_resolve_chunk_size_clamps_the_filtered_value( $filtered, bool $notify, int $expected ): void {
		$received = array();
		add_filter(
			'woocommerce_fulfillments_csv_importer_chunk_size',
			function ( $size, $notify_customer ) use ( $filtered, &$received ) {
				$received = array( $size, $notify_customer );
				return $filtered ?? $size;
			},
			10,
			2
		);

		$this->assertSame( $expected, FulfillmentsCsvImporter::resolve_chunk_size( $notify ) );
		$this->assertSame( array( 200, $notify ), $received, 'The filter receives the default size and the notify flag' );
	}

	/**
	 * @testdox A valid row creates a fulfilled fulfillment covering every order item at its ordered quantity.
	 */
	public function test_valid_row_creates_a_fulfilled_fulfillment_with_every_order_item(): void {
		$order = OrderHelper::create_order();
		$id    = $order->get_id();
		$zero  = new \WC_Order_Item_Product();
		$zero->set_quantity( 0 );
		$order->add_item( $zero );
		$order->save();

		$result = $this->import_csv( "order_number,tracking_number,shipment_provider,tracking_url\n{$id},TRK-1,ups,https://example.com/t/<b>TRK-1\n" );

		$this->assertSame( 1, $result['counts'][ FulfillmentsCsvImporter::STATUS_CREATED ] );
		$fulfillments = $this->fulfillments_of( $order );
		$this->assertCount( 1, $fulfillments );
		$fulfillment = $fulfillments[0];
		$row         = $result['rows'][0];
		foreach ( array( 'row', 'order_number', 'status', 'message', 'order_id', 'fulfillment_id', 'notified' ) as $key ) {
			$this->assertArrayHasKey( $key, $row, 'The import client reads this key' );
		}
		$this->assertSame( 2, $row['row'] );
		$this->assertSame( FulfillmentsCsvImporter::STATUS_CREATED, $row['status'] );
		$this->assertSame( $id, $row['order_id'] );
		$this->assertSame( $fulfillment->get_id(), $row['fulfillment_id'] );
		$this->assertFalse( $row['notified'] );
		$this->assertTrue( $fulfillment->get_is_fulfilled() );
		$this->assertSame( 'TRK-1', $fulfillment->get_tracking_number() );
		$this->assertSame( 'ups', $fulfillment->get_shipment_provider() );
		$this->assertSame( 'https://example.com/t/bTRK-1', $fulfillment->get_tracking_url(), 'The URL is sanitized before it is stored' );
		$this->assert_items( array( current( $order->get_items() )->get_id() => 4 ), $fulfillment->get_items(), 'A row without an items cell fulfills every line item with a quantity' );
	}

	/**
	 * @testdox Each invalid row fails with its own code while the valid rows of the file still import.
	 */
	public function test_invalid_rows_fail_with_a_code_while_the_rest_imports(): void {
		$order    = OrderHelper::create_order();
		$id       = $order->get_id();
		$no_items = wc_create_order()->get_id();
		$trashed  = OrderHelper::create_order();
		$trashed->delete( false );
		$draft = OrderHelper::create_order();
		$draft->set_status( 'checkout-draft' );
		$draft->save();
		add_filter(
			'woocommerce_fulfillment_before_create',
			function ( $fulfillment ) {
				if ( 'TRK-BLOCKED' === $fulfillment->get_tracking_number() ) {
					throw new FulfillmentException( 'Blocked by an extension.' );
				}
				if ( 'TRK-CRASH' === $fulfillment->get_tracking_number() ) {
					throw new \RuntimeException( 'Database gone away.' );
				}
				return $fulfillment;
			}
		);

		$result = $this->import_csv(
			"order_number,tracking_number,shipment_provider,tracking_url\n"
			. ",TRK-A,ups,\n{$id},,ups,\n{$id},TRK-B,,\n999999999,TRK-C,ups,\nINV-1,TRK-D,ups,\n"
			. "{$id},TRK-E,ups,javascript:alert(1)\n{$id},TRK-F,ups,//example.com/t\n{$id},TRK-G,ups,/wp-admin/\n{$id},TRK-H,ups,ftp://example.com/t\n"
			. "{$no_items},TRK-I,ups,\n{$id},TRK-BLOCKED,ups,\n{$id},TRK-CRASH,ups,\n"
			. "{$trashed->get_id()},TRK-T,ups,\n{$draft->get_id()},TRK-DR,ups,\n{$id}x,TRK-X,ups,\n{$id},TRK-OK,ups,http://example.com/t\n"
		);

		$this->assertSame(
			array( FulfillmentsCsvImporter::CODE_MISSING_ORDER_NUMBER, FulfillmentsCsvImporter::CODE_MISSING_TRACKING_NUMBER, FulfillmentsCsvImporter::CODE_MISSING_PROVIDER, FulfillmentsCsvImporter::CODE_ORDER_NOT_FOUND, FulfillmentsCsvImporter::CODE_ORDER_NOT_FOUND, FulfillmentsCsvImporter::CODE_INVALID_TRACKING_URL, FulfillmentsCsvImporter::CODE_INVALID_TRACKING_URL, FulfillmentsCsvImporter::CODE_INVALID_TRACKING_URL, FulfillmentsCsvImporter::CODE_INVALID_TRACKING_URL, FulfillmentsCsvImporter::CODE_NO_ITEMS, FulfillmentsCsvImporter::CODE_SAVE_FAILED, FulfillmentsCsvImporter::CODE_SAVE_FAILED, FulfillmentsCsvImporter::CODE_ORDER_NOT_FOUND, FulfillmentsCsvImporter::CODE_ORDER_NOT_FOUND, FulfillmentsCsvImporter::CODE_ORDER_NOT_FOUND, null ),
			array_map(
				static function ( $row ) {
					return $row['code'] ?? null;
				},
				$result['rows']
			)
		);
		$this->assertSame( 1, $result['counts'][ FulfillmentsCsvImporter::STATUS_CREATED ] );
		$this->assertSame( 15, $result['counts'][ FulfillmentsCsvImporter::STATUS_FAILED ] );
		$this->assertSame( range( 2, 17 ), array_column( $result['rows'], 'row' ) );
		foreach ( array( 'row', 'order_number', 'status', 'code', 'message' ) as $key ) {
			$this->assertArrayHasKey( $key, $result['rows'][1] );
			$this->assertArrayHasKey( $key, $result['rows'][9] );
		}
		$this->assertArrayNotHasKey( 'order_id', $result['rows'][1], 'A row that fails before its order resolves has no order_id' );
		$this->assertSame( (string) $id, $result['rows'][1]['order_number'] );
		$this->assertSame( $no_items, $result['rows'][9]['order_id'] );
		$this->assertSame( 'Blocked by an extension.', $result['rows'][10]['message'], 'An extension message from a blocked save reaches the merchant' );
		$this->assertSame( 'Could not save the fulfillment.', $result['rows'][11]['message'], 'Other save errors are not shown to the merchant' );
		$this->assertSame( 'INV-1', $result['rows'][4]['order_number'], 'A failed row still names the order number from the file' );
		$fulfillments = $this->fulfillments_of( $order );
		$this->assertCount( 1, $fulfillments );
		$this->assertSame( 'http://example.com/t', $fulfillments[0]->get_tracking_url() );
	}

	/**
	 * @testdox CSV values echoed in a row result are cut to 100 characters.
	 */
	public function test_echoed_csv_values_are_shortened(): void {
		$order = OrderHelper::create_order();
		$long  = str_repeat( 'x', 101 );
		$short = str_repeat( 'x', 100 ) . '...';
		$fits  = str_repeat( 'y', 100 );

		$result = $this->import_csv( "order_number,tracking_number,shipment_provider,tracking_url,items\n{$long},TRK-1,ups,,\n{$order->get_id()},TRK-2,ups,,{$long}\n{$fits},TRK-3,ups,,\n" );

		$this->assertSame( $short, $result['rows'][0]['order_number'] );
		$this->assertSame( "Order not found for order number \"{$short}\".", $result['rows'][0]['message'] );
		$this->assertSame( "Invalid items entry: {$short}.", $result['rows'][1]['message'] );
		$this->assertSame( $fits, $result['rows'][2]['order_number'] );
	}

	/**
	 * @testdox A tracking URL must start with http:// or https:// and keep a host after sanitizing.
	 * @testWith ["N/A", null]
	 *           ["http:example.com", null]
	 *           ["https:/example.com", null]
	 *           ["http:///path", null]
	 *           ["HTTPS://Host/x", "https://Host/x"]
	 *
	 * @param string      $cell   Tracking URL cell.
	 * @param string|null $stored Expected stored URL, or null when the row fails.
	 */
	public function test_tracking_url_needs_an_http_scheme_and_a_host( string $cell, ?string $stored ): void {
		$order = OrderHelper::create_order();

		$result = $this->import_csv( "order_number,tracking_number,shipment_provider,tracking_url\n{$order->get_id()},TRK-1,ups,{$cell}\n" );

		$this->assertSame( null === $stored ? FulfillmentsCsvImporter::CODE_INVALID_TRACKING_URL : null, $result['rows'][0]['code'] ?? null );
		$this->assertSame( $stored, null === $stored ? null : $this->fulfillments_of( $order )[0]->get_tracking_url() );
	}

	/**
	 * @testdox A provider cell maps to a known provider by key or name ignoring case, and anything else is stored as a custom provider.
	 * @testWith ["UPS", "ups", ""]
	 *           ["royal mail", "royal-mail", ""]
	 *           ["Royal-Mail", "royal-mail", ""]
	 *           ["Acme Freight", "other", "Acme Freight"]
	 *
	 * @param string $cell     Provider cell.
	 * @param string $provider Expected _shipment_provider.
	 * @param string $name     Expected _provider_name.
	 */
	public function test_provider_cell_maps_to_a_known_or_custom_provider( string $cell, string $provider, string $name ): void {
		$order = OrderHelper::create_order();

		$this->import_csv( "order_number,tracking_number,shipment_provider\n{$order->get_id()},TRK-1,{$cell}\n" );

		$fulfillment = $this->fulfillments_of( $order )[0];
		$this->assertSame( $provider, $fulfillment->get_shipment_provider() );
		$this->assertSame( $name, (string) $fulfillment->get_meta( '_provider_name', true ) );
	}

	/**
	 * @testdox A listener that changes the fulfillment and throws after the write leaves the row imported and notified, keeps a later row from duplicating it and does not block later order updates.
	 * @testWith ["woocommerce_fulfillment_after_create", "created"]
	 *           ["woocommerce_fulfillment_after_update", "updated"]
	 *
	 * @param string $hook   Action whose listener throws once.
	 * @param string $status Expected status of the first row.
	 */
	public function test_listener_throwing_after_the_write_keeps_the_row_imported( string $hook, string $status ): void {
		$order = OrderHelper::create_order();
		$other = OrderHelper::create_order();
		$id    = $order->get_id();
		if ( FulfillmentsCsvImporter::STATUS_UPDATED === $status ) {
			$this->import_csv( "order_number,tracking_number,shipment_provider\n{$id},TRK-1,fedex\n" );
		} else {
			$item = current( $order->get_items() )->get_id();
			$this->import_csv( "order_number,tracking_number,shipment_provider,tracking_url,items\n{$id},TRK-0,ups,,{$item}:1\n" );
		}
		$throws = 1;
		add_action(
			$hook,
			function ( $fulfillment ) use ( &$throws ) {
				if ( $throws-- > 0 ) {
					$fulfillment->set_tracking_url( 'https://example.com/listener' );
					$fulfillment->set_status( 'unfulfilled' );
					throw new \RuntimeException( 'Listener failed.' );
				}
			},
			5
		);
		$notified = array();
		$collect  = function ( $order_id, $fulfillment ) use ( &$notified, $id ) {
			if ( $id === $order_id ) {
				$notified[] = $fulfillment->get_status() . '|' . $fulfillment->get_tracking_url();
			}
		};
		add_action( 'woocommerce_fulfillment_created_notification', $collect, 10, 2 );
		add_action( 'woocommerce_fulfillment_updated_notification', $collect, 10, 2 );

		$result = $this->import_csv( "order_number,tracking_number,shipment_provider\n{$id},TRK-1,ups\n{$id},TRK-1,dhl\n{$other->get_id()},TRK-2,ups\n{$id},TRK-3,ups\n", array( 'notify_customer' => true ) );

		$this->assertSame( array( $status, FulfillmentsCsvImporter::STATUS_SKIPPED, FulfillmentsCsvImporter::STATUS_CREATED, FulfillmentsCsvImporter::STATUS_FAILED ), array_column( $result['rows'], 'status' ) );
		$this->assertTrue( $result['rows'][0]['notified'], 'The written row is notified' );
		$this->assertSame( array( 'fulfilled|' ), $notified, 'The notification gets the stored fulfillment, without the unsaved listener changes' );
		$this->assertSame( FulfillmentsCsvImporter::CODE_NO_ITEMS, $result['rows'][3]['code'], 'The saved row counts as fulfilled for a later row' );
		$this->assertCount( FulfillmentsCsvImporter::STATUS_UPDATED === $status ? 1 : 2, $this->fulfillments_of( $order ) );
		$this->assertFalse( doing_action( $hook ), 'The interrupted action is taken off the filter stack' );
		$this->assertSame( 'fulfilled', wc_get_order( $other->get_id() )->get_meta( '_fulfillment_status' ), 'A later row still updates its order' );
	}

	/**
	 * @testdox A save that fails before the write is failed even when a listener saved another fulfillment first.
	 * @testWith ["woocommerce_fulfillment_before_create", "created"]
	 *           ["woocommerce_fulfillment_before_update", "updated"]
	 *
	 * @param string $hook   Filter whose callback saves another fulfillment and then throws once.
	 * @param string $status Expected status of the retried row.
	 */
	public function test_nested_save_does_not_mark_a_failed_row_as_written( string $hook, string $status ): void {
		$order = OrderHelper::create_order();
		$id    = $order->get_id();
		if ( FulfillmentsCsvImporter::STATUS_UPDATED === $status ) {
			$this->import_csv( "order_number,tracking_number,shipment_provider\n{$id},TRK-A,fedex\n" );
		}
		$other  = FulfillmentsHelper::create_fulfillment( array( 'entity_id' => (string) OrderHelper::create_order()->get_id() ) );
		$throws = 1;
		add_filter(
			$hook,
			function ( $fulfillment ) use ( &$throws, $other, $status ) {
				if ( 'TRK-A' === $fulfillment->get_tracking_number() && $throws-- > 0 ) {
					// The nested save fires the same after-write action the row's own save would.
					if ( FulfillmentsCsvImporter::STATUS_CREATED === $status ) {
						FulfillmentsHelper::create_fulfillment( array( 'entity_id' => $other->get_entity_id() ) );
					} else {
						$other->set_status( 'fulfilled' );
						$other->save();
					}
					throw new \RuntimeException( 'Blocked after a nested save.' );
				}
				return $fulfillment;
			}
		);

		$result = $this->import_csv( "order_number,tracking_number,shipment_provider\n{$id},TRK-A,ups\n{$id},TRK-A,ups\n" );

		$this->assertSame( array( FulfillmentsCsvImporter::STATUS_FAILED, $status ), array_column( $result['rows'], 'status' ) );
		$this->assertCount( 1, $this->fulfillments_of( $order ) );
		$this->assertArrayNotHasKey( PHP_INT_MIN, $GLOBALS['wp_filter'][ str_replace( 'before', 'after', $hook ) ]->callbacks, 'The write listener is removed' );
	}

	/**
	 * @testdox A blocked update leaves none of its values behind for a later row of the same fulfillment.
	 */
	public function test_blocked_update_does_not_leak_its_values_into_a_later_row(): void {
		$order = OrderHelper::create_order();
		$id    = $order->get_id();
		$this->import_csv( "order_number,tracking_number,shipment_provider,tracking_url\n{$id},TRK-1,ups,https://example.com/1\n" );
		$blocks = 1;
		add_filter(
			'woocommerce_fulfillment_before_update',
			function ( $fulfillment ) use ( &$blocks ) {
				if ( $blocks-- > 0 ) {
					throw new FulfillmentException( 'Blocked once.' );
				}
				return $fulfillment;
			}
		);

		$result = $this->import_csv( "order_number,tracking_number,shipment_provider,tracking_url\n{$id},TRK-1,fedex,https://example.com/bad\n{$id},TRK-1,dhl,\n" );

		$this->assertSame( array( FulfillmentsCsvImporter::STATUS_FAILED, FulfillmentsCsvImporter::STATUS_UPDATED ), array_column( $result['rows'], 'status' ) );
		$stored = $this->fulfillments_of( $order )[0];
		$this->assertSame( 'dhl', $stored->get_shipment_provider() );
		$this->assertSame( 'https://example.com/1', $stored->get_tracking_url() );
	}

	/**
	 * @testdox A row that throws after changing a stored fulfillment in memory leaves nothing behind for a later row.
	 */
	public function test_row_that_throws_before_the_save_leaves_no_values_behind(): void {
		$order = OrderHelper::create_order();
		$id    = $order->get_id();
		$item  = current( $order->get_items() )->get_id();
		$this->import_csv( "order_number,tracking_number,shipment_provider,tracking_url,items\n{$id},TRK-1,ups,,{$item}:1\n" );
		$throws = 1;
		add_filter(
			'woocommerce_fulfillment_shipping_providers',
			function ( $providers ) use ( &$throws ) {
				if ( $throws-- > 0 ) {
					throw new \RuntimeException( 'Provider service down.' );
				}
				return $providers;
			},
			1
		);

		$result = $this->import_csv( "order_number,tracking_number,shipment_provider,tracking_url,items\n{$id},TRK-1,ups,,{$item}:2\n{$id},TRK-1,UPS,,\n" );

		$this->assertSame( FulfillmentsCsvImporter::CODE_ROW_FAILED, $result['rows'][0]['code'] );
		$this->assertSame( 1, $this->fulfillments_of( $order )[0]->get_items()[0]['qty'], 'The failed row quantity is not saved by a later row' );
	}

	/**
	 * @testdox The provider lookup runs again after it throws once.
	 */
	public function test_provider_lookup_is_retried_after_it_throws(): void {
		$first  = OrderHelper::create_order();
		$second = OrderHelper::create_order();
		$throws = 1;
		add_filter(
			'woocommerce_fulfillment_shipping_providers',
			function ( $providers ) use ( &$throws ) {
				if ( $throws-- > 0 ) {
					throw new \RuntimeException( 'Provider service down.' );
				}
				return $providers;
			},
			1
		);

		$result = $this->import_csv( "order_number,tracking_number,shipment_provider\n{$first->get_id()},TRK-1,UPS\n{$second->get_id()},TRK-2,UPS\n" );

		$this->assertSame( FulfillmentsCsvImporter::CODE_ROW_FAILED, $result['rows'][0]['code'] );
		$this->assertSame( 'ups', $this->fulfillments_of( $second )[0]->get_shipment_provider() );
	}

	/**
	 * @testdox A repeated order and tracking number pair is skipped across chunks, and a row that failed to save does not count as seen.
	 */
	public function test_duplicate_pairs_are_skipped_after_the_first_imported_row(): void {
		$order  = OrderHelper::create_order();
		$other  = OrderHelper::create_order();
		$id     = $order->get_id();
		$blocks = 1;
		add_filter(
			'woocommerce_fulfillment_before_create',
			function ( $fulfillment ) use ( &$blocks ) {
				if ( $blocks-- > 0 ) {
					throw new FulfillmentException( 'Blocked once.' );
				}
				return $fulfillment;
			}
		);

		$result = $this->import_csv(
			"order_number,tracking_number,shipment_provider,tracking_url\n{$id},TRK-1,ups,\n{$id},trk-1,ups,\n{$id},TRK-1,fedex,\n{$other->get_id()},TRK-1,ups,\n0{$id},TRK-1,ups,\n",
			array(),
			1
		);

		$this->assertSame( array( FulfillmentsCsvImporter::STATUS_FAILED, FulfillmentsCsvImporter::STATUS_CREATED, FulfillmentsCsvImporter::STATUS_SKIPPED, FulfillmentsCsvImporter::STATUS_CREATED, FulfillmentsCsvImporter::STATUS_SKIPPED ), array_column( $result['rows'], 'status' ), 'The pair is keyed by the resolved order, so 0123 repeats 123' );
		$this->assertSame( 'Duplicate order and tracking number in this file.', $result['rows'][2]['message'] );
		$fulfillments = $this->fulfillments_of( $order );
		$this->assertCount( 1, $fulfillments );
		$this->assertSame( 'ups', $fulfillments[0]->get_shipment_provider(), 'The skipped duplicate must not change the imported row' );
		$this->assertCount( 1, $this->fulfillments_of( $other ) );
	}

	/**
	 * @testdox A row whose tracking number matches a stored fulfillment of the order, in any case, updates it and keeps its URL when the cell is blank.
	 */
	public function test_existing_fulfillment_with_the_same_tracking_number_is_updated(): void {
		$order = OrderHelper::create_order();
		$id    = $order->get_id();
		$this->import_csv( "order_number,tracking_number,shipment_provider,tracking_url\n{$id},TRK-1,ups,https://example.com/1\n" );
		add_filter(
			'woocommerce_fulfillment_fulfillment_statuses',
			fn( $statuses ) => $statuses + array(
				'delivered' => array(
					'label'        => 'Delivered',
					'is_fulfilled' => true,
				),
			)
		);
		$stored = $this->fulfillments_of( $order )[0];
		$stored->set_status( 'delivered' );
		$stored->save();
		$stored_id = $stored->get_id();

		$result = $this->import_csv( "order_number,tracking_number,shipment_provider,tracking_url\n{$id},trk-1,fedex,\n" );

		$this->assertSame( 1, $result['counts'][ FulfillmentsCsvImporter::STATUS_UPDATED ] );
		$this->assertSame( 'Fulfillment updated.', $result['rows'][0]['message'] );
		$this->assertSame( $stored_id, $result['rows'][0]['fulfillment_id'] );
		$fulfillments = $this->fulfillments_of( $order );
		$this->assertCount( 1, $fulfillments );
		$this->assertSame( 'trk-1', $fulfillments[0]->get_tracking_number() );
		$this->assertSame( 'fedex', $fulfillments[0]->get_shipment_provider() );
		$this->assertSame( 'https://example.com/1', $fulfillments[0]->get_tracking_url() );
		$this->assertSame( 'delivered', $fulfillments[0]->get_status(), 'A status that is already fulfilled is kept' );
	}

	/**
	 * @testdox A row whose mapped values match the stored fulfillment is skipped without a save or a notification.
	 */
	public function test_unchanged_update_is_skipped_without_a_save_or_notification(): void {
		$order   = OrderHelper::create_order();
		$item    = current( $order->get_items() )->get_id();
		$csv     = "order_number,tracking_number,shipment_provider,tracking_url,items\n{$order->get_id()},TRK-1,UPS,HTTPS://example.com/t,{$item}:1\n{$order->get_id()},TRK-2,Acme Freight,,{$item}:1\n";
		$options = array(
			'notify_customer' => true,
			'update_existing' => true,
		);
		$this->import_csv( $csv, $options );
		$updates = did_action( 'woocommerce_fulfillment_after_update' );
		$emails  = did_action( 'woocommerce_fulfillment_updated_notification' );

		$result = $this->import_csv( $csv, $options );

		$this->assertSame( array( FulfillmentsCsvImporter::STATUS_SKIPPED, FulfillmentsCsvImporter::STATUS_SKIPPED ), array_column( $result['rows'], 'status' ) );
		$this->assertSame( 'Fulfillment unchanged.', $result['rows'][0]['message'] );
		$this->assertSame( 0, $result['counts']['notified'] );
		$this->assertSame( $updates, did_action( 'woocommerce_fulfillment_after_update' ), 'An unchanged row is not saved' );
		$this->assertSame( $emails, did_action( 'woocommerce_fulfillment_updated_notification' ) );
	}

	/**
	 * @testdox A deleted fulfillment with the row's tracking number is not updated; the row creates a new one.
	 */
	public function test_deleted_fulfillment_is_not_matched(): void {
		$order = OrderHelper::create_order();
		$csv   = "order_number,tracking_number,shipment_provider\n{$order->get_id()},TRK-1,ups\n";
		$this->import_csv( $csv );
		$deleted = $this->fulfillments_of( $order )[0];
		$deleted->delete();

		$result = $this->import_csv( $csv );

		$this->assertSame( FulfillmentsCsvImporter::STATUS_CREATED, $result['rows'][0]['status'] );
		$this->assertNotSame( $deleted->get_id(), $result['rows'][0]['fulfillment_id'] );
	}

	/**
	 * @testdox A matching fulfillment is left alone when updates are off or when it is locked.
	 * @testWith [false, false, "skipped", "tracking_exists"]
	 *           [true, true, "failed", "fulfillment_locked"]
	 *
	 * @param bool        $update_existing Importer update_existing option.
	 * @param bool        $locked          Whether the stored fulfillment is locked.
	 * @param string      $status          Expected row status.
	 * @param string|null $code            Expected row code.
	 */
	public function test_matching_fulfillment_is_kept_when_updates_are_off_or_it_is_locked( bool $update_existing, bool $locked, string $status, ?string $code ): void {
		$order = OrderHelper::create_order();
		$id    = $order->get_id();
		$this->import_csv( "order_number,tracking_number,shipment_provider\n{$id},TRK-1,ups\n" );
		$stored = $this->fulfillments_of( $order )[0];
		$stored->set_locked( $locked );
		$stored->save();

		$result = $this->import_csv( "order_number,tracking_number,shipment_provider\n{$id},TRK-1,fedex\n", array( 'update_existing' => $update_existing ) );

		$this->assertSame( $status, $result['rows'][0]['status'] );
		$this->assertSame( $code, $result['rows'][0]['code'] ?? null );
		$this->assertSame( 'ups', $this->fulfillments_of( $order )[0]->get_shipment_provider() );
	}

	/**
	 * @testdox Each reason a row was skipped is counted on its own key, and the three account for the skipped total.
	 * @testWith ["skipped_duplicate", "{fresh},TRK-9,ups\n{fresh},TRK-9,ups\n", true, "duplicate_in_file"]
	 *           ["skipped_existing", "{imported},TRK-1,fedex\n", false, "tracking_exists"]
	 *           ["skipped_unchanged", "{imported},TRK-1,ups\n", true, "unchanged"]
	 *
	 * @param string $key             Count key expected to hold the skip.
	 * @param string $body            Data rows to import, with {imported} and {fresh} standing for the two order IDs.
	 * @param bool   $update_existing Importer update_existing option.
	 * @param string $code            Expected code on the skipped row.
	 */
	public function test_each_skip_reason_is_counted_on_its_own_key( string $key, string $body, bool $update_existing, string $code ): void {
		// A duplicate row needs an order with its items still free, so the fulfillment
		// the other two reasons match is imported onto a second order.
		$imported = OrderHelper::create_order();
		$fresh    = OrderHelper::create_order();
		$header   = "order_number,tracking_number,shipment_provider\n";
		$this->import_csv( $header . "{$imported->get_id()},TRK-1,ups\n" );

		$result = $this->import_csv(
			$header . strtr(
				$body,
				array(
					'{imported}' => (string) $imported->get_id(),
					'{fresh}'    => (string) $fresh->get_id(),
				)
			),
			array( 'update_existing' => $update_existing )
		);

		$skipped = array_values( array_filter( $result['rows'], fn( $row ) => FulfillmentsCsvImporter::STATUS_SKIPPED === $row['status'] ) );
		$this->assertCount( 1, $skipped );
		$this->assertSame( $code, $skipped[0]['code'] );

		$expected         = array_fill_keys( array_values( FulfillmentsCsvImporter::SKIP_COUNT_KEYS ), 0 );
		$expected[ $key ] = 1;
		$this->assertSame( $expected, array_intersect_key( $result['counts'], $expected ) );
		$this->assertSame(
			$result['counts'][ FulfillmentsCsvImporter::STATUS_SKIPPED ],
			array_sum( array_intersect_key( $result['counts'], $expected ) ),
			'Every skipped row carries one of the counted codes'
		);
	}

	/**
	 * @testdox The resolve-order filter maps custom order numbers, runs for primed orders, and a non-order result fails the row.
	 */
	public function test_resolve_order_filter_decides_the_order(): void {
		$order = OrderHelper::create_order();
		$other = OrderHelper::create_order();
		$calls = array();
		add_filter(
			'woocommerce_fulfillments_csv_importer_resolve_order',
			function ( $resolved, $order_number ) use ( $order, $other, &$calls ) {
				$calls[] = $order_number;
				if ( 'INV-7' === $order_number ) {
					return $order;
				}
				return (string) $other->get_id() === $order_number ? 'not an order' : $resolved;
			},
			10,
			2
		);

		$item   = current( $order->get_items() )->get_id();
		$result = $this->import_csv( "order_number,tracking_number,shipment_provider,tracking_url,items\nINV-7,TRK-1,ups,,{$item}:1\n{$other->get_id()},TRK-2,ups\n{$order->get_id()},TRK-3,ups,,{$item}:1\nINV-7,TRK-4,ups,,{$item}:1\n" );

		$this->assertSame( array( FulfillmentsCsvImporter::STATUS_CREATED, FulfillmentsCsvImporter::STATUS_FAILED, FulfillmentsCsvImporter::STATUS_CREATED, FulfillmentsCsvImporter::STATUS_CREATED ), array_column( $result['rows'], 'status' ) );
		$this->assertSame( $order->get_id(), $result['rows'][0]['order_id'] );
		$this->assertSame( FulfillmentsCsvImporter::CODE_ORDER_NOT_FOUND, $result['rows'][1]['code'] );
		$this->assertSame( array( 'INV-7', (string) $other->get_id(), (string) $order->get_id() ), $calls, 'The filter runs once per order number in a chunk' );
		$this->assertCount( 0, $this->fulfillments_of( $other ) );
	}

	/**
	 * @testdox A row that throws outside the save fails on its own and the rest of the chunk still imports.
	 */
	public function test_row_that_throws_fails_alone(): void {
		$first  = OrderHelper::create_order();
		$second = OrderHelper::create_order();
		add_filter(
			'woocommerce_fulfillments_csv_importer_resolve_order',
			function ( $order, $order_number ) {
				if ( 'BOOM' === $order_number ) {
					throw new \RuntimeException( 'Lookup service down.' );
				}
				return $order;
			},
			10,
			2
		);

		$result = $this->import_csv( "order_number,tracking_number,shipment_provider\n{$first->get_id()},TRK-1,ups\nBOOM,TRK-2,ups\n{$second->get_id()},TRK-3,ups\n" );

		$this->assertSame( array( FulfillmentsCsvImporter::STATUS_CREATED, FulfillmentsCsvImporter::STATUS_FAILED, FulfillmentsCsvImporter::STATUS_CREATED ), array_column( $result['rows'], 'status' ) );
		$this->assertSame( FulfillmentsCsvImporter::CODE_ROW_FAILED, $result['rows'][1]['code'] );
		$this->assertSame( 'BOOM', $result['rows'][1]['order_number'] );
		$this->assertFalse( doing_filter( 'woocommerce_fulfillments_csv_importer_resolve_order' ) );
	}

	/**
	 * @testdox Each chunk loads the orders it names by ID in one query, uses them, and checks the filtered query result.
	 */
	public function test_chunk_orders_are_loaded_in_one_query(): void {
		$first   = OrderHelper::create_order();
		$second  = OrderHelper::create_order();
		$item    = current( $second->get_items() )->get_id();
		$queries = array();
		$primed  = array();
		add_filter(
			'woocommerce_order_query_args',
			function ( $args ) use ( &$queries ) {
				if ( isset( $args['post__in'] ) ) {
					$queries[] = array( $args['post__in'], $args['limit'] );
				}
				return $args;
			}
		);
		add_filter(
			'woocommerce_order_query',
			function ( $orders, $args ) use ( &$queries ) {
				if ( ! isset( $args['post__in'] ) ) {
					return $orders;
				}
				// The first priming query gets a junk entry, the second returns a non-array.
				if ( 1 === count( $queries ) ) {
					foreach ( $orders as $order ) {
						$order->add_meta_data( '_test_primed', 'yes' );
					}
					$orders[] = 'junk';
					return $orders;
				}
				return 'not an array';
			},
			10,
			2
		);
		add_filter(
			'woocommerce_fulfillments_csv_importer_resolve_order',
			function ( $order ) use ( &$primed ) {
				$primed[] = $order ? $order->get_meta( '_test_primed' ) : null;
				return $order;
			}
		);

		$result = $this->import_csv(
			"order_number,tracking_number,shipment_provider\nINV-1,TRK-1,ups\nINV-2,TRK-2,ups\n{$second->get_id()},TRK-3,ups,,{$item}:1\n{$second->get_id()},TRK-4,ups,,{$item}:1\n{$first->get_id()},TRK-5,ups\n",
			array(),
			2
		);

		$this->assertSame(
			array(
				array( array( $second->get_id() ), 1 ),
				array( array( $first->get_id() ), 1 ),
			),
			$queries,
			'A chunk without numeric order numbers runs no query, and IDs are not repeated'
		);
		$this->assertSame( array( null, null, 'yes', null ), $primed, 'The primed order is used, and a non-array query result finds nothing' );
		$this->assertSame( array( FulfillmentsCsvImporter::STATUS_FAILED, FulfillmentsCsvImporter::STATUS_FAILED, FulfillmentsCsvImporter::STATUS_CREATED, FulfillmentsCsvImporter::STATUS_CREATED, FulfillmentsCsvImporter::STATUS_FAILED ), array_column( $result['rows'], 'status' ) );
	}

	/**
	 * @testdox A row whose order fulfillments cannot be read fails without caching the failure.
	 */
	public function test_unreadable_fulfillments_fail_the_row(): void {
		global $wpdb;

		$order           = OrderHelper::create_order();
		$reads           = 0;
		$logger          = new \WC_Logger( array( new \WC_Log_Handler_DB() ) );
		$previous_logger = wc_get_logger();
		$use_test_logger = static fn() => $logger;

		try {
			add_filter( 'woocommerce_logging_class', $use_test_logger, PHP_INT_MAX );

			add_filter(
				'query',
				function ( $query ) use ( &$reads ) {
					if ( false !== strpos( $query, 'wc_order_fulfillments WHERE entity_type' ) ) {
						++$reads;
						return str_replace( 'wc_order_fulfillments', 'wc_order_fulfillments_missing', $query );
					}
					return $query;
				}
			);

			$result = $this->without_db_errors( fn() => $this->import_csv( "order_number,tracking_number,shipment_provider\n{$order->get_id()},TRK-1,ups\n{$order->get_id()},TRK-2,ups\n" ) );

			$this->assertSame( array( FulfillmentsCsvImporter::CODE_STORE_READ_FAILED, FulfillmentsCsvImporter::CODE_STORE_READ_FAILED ), array_column( $result['rows'], 'code' ) );
			$this->assertSame( 2, $reads, 'Every row reads the fulfillments of its order' );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the entries just written by the database log handler.
			$messages = $wpdb->get_col( $wpdb->prepare( "SELECT message FROM {$wpdb->prefix}woocommerce_log WHERE source = %s", 'fulfillments-importer' ) );
			$this->assertCount( 2, $messages, 'Each failed read writes an importer log entry' );
			foreach ( $messages as $message ) {
				$this->assertStringStartsWith( 'Fulfillments import could not read the fulfillments of order ' . $order->get_id() . ': ', $message );
				$this->assertStringContainsString( $wpdb->prefix . 'wc_order_fulfillments_missing', $message, 'The importer log includes the database error' );
			}
		} finally {
			remove_filter( 'woocommerce_logging_class', $use_test_logger, PHP_INT_MAX );

			// The cached test logger also matches the default WC_Logger class.
			$restore_logger = static fn() => $previous_logger;
			add_filter( 'woocommerce_logging_class', $restore_logger, PHP_INT_MAX );
			wc_get_logger();
			remove_filter( 'woocommerce_logging_class', $restore_logger, PHP_INT_MAX );
		}
	}

	/**
	 * @testdox A run resumed through the session at any chunk size imports the same rows as one chunk and refuses a replay.
	 * @testWith [1]
	 *           [2]
	 *           [3]
	 *           [4]
	 *           [5]
	 *           [6]
	 *
	 * @param int $limit Data rows per chunk.
	 */
	public function test_run_resumed_through_the_session_matches_one_chunk( int $limit ): void {
		$ids     = array_map( fn() => (string) OrderHelper::create_order()->get_id(), range( 1, 4 ) );
		$file    = $this->make_csv( "order_number,tracking_number,shipment_provider\n\n{$ids[0]},TRK-1,ups\n{$ids[1]},TRK-2,\"ups, ground\"\n\n,,\n{$ids[2]},TRK-3,ups\n{$ids[2]},trk-3,ups\nINV-9,TRK-4,ups\n{$ids[3]},TRK-5,ups\n" );
		$parsed  = ( new FulfillmentsCsvImporter( $file ) )->parse_headers();
		$session = ImportSession::create( 1, $file, ',', $parsed['headers'], $parsed['total'], false, true );
		$session->freeze_run_settings( self::IMPORT_MAPPING, false, true );
		$rows     = array();
		$consumed = 0;
		$guard    = 0;
		do {
			$session = ImportSession::load( 1, $session->token() );
			$offset  = $session->processed();
			$chunk   = ( new FulfillmentsCsvImporter( $file, array( 'update_existing' => $session->update_existing() ) ) )->import_chunk(
				$limit,
				$session->frozen_mapping(),
				array(
					'byte_offset'         => $session->byte_offset(),
					'next_record_number'  => $session->next_record_number(),
					'seen_tracking_pairs' => $session->seen_tracking_pairs(),
				)
			);
			$this->assertTrue( $session->record_chunk( $offset, $chunk ) );
			$this->assertFalse( ImportSession::load( 1, $session->token() )->record_chunk( $offset, $chunk ), 'A replay of the chunk is refused' );
			$rows      = array_merge( $rows, $chunk['rows'] );
			$consumed += $chunk['consumed'];
		} while ( ! $chunk['eof'] && ++$guard < 20 );
		$session = ImportSession::load( 1, $session->token() );
		foreach ( $ids as $id ) {
			WC_Data_Store::load( 'order-fulfillment' )->delete_by_entity( WC_Order::class, $id );
		}
		$single = ( new FulfillmentsCsvImporter( $file ) )->import_chunk( 200, self::IMPORT_MAPPING );

		$strip = fn( $row ) => array_diff_key( $row, array( 'fulfillment_id' => 0 ) );
		$this->assertSame( array_map( $strip, $single['rows'] ), array_map( $strip, $rows ) );
		$this->assertSame( array( 3, 4, 7, 8, 9, 10 ), array_column( $rows, 'row' ), 'Physical row numbers survive blank lines and chunk edges' );
		$this->assertSame( FulfillmentsCsvImporter::STATUS_SKIPPED, $rows[3]['status'], 'The dedupe set is carried by the session' );
		$this->assertSame( $parsed['total'], $consumed );
		$this->assertSame( $parsed['total'], $session->processed() );
		$this->assertSame( $single['counts'], $session->counts() );
	}

	/**
	 * @testdox The chunk limit falls back to and is capped by the resolved chunk size.
	 * @testWith [100, 2]
	 *           [0, 2]
	 *           [1, 1]
	 *
	 * @param int $limit    Requested limit.
	 * @param int $consumed Expected rows consumed.
	 */
	public function test_chunk_limit_is_capped_by_the_resolved_chunk_size( int $limit, int $consumed ): void {
		add_filter( 'woocommerce_fulfillments_csv_importer_chunk_size', fn() => 2 );
		$id  = OrderHelper::create_order()->get_id();
		$sut = new FulfillmentsCsvImporter( $this->make_csv( "order_number,tracking_number,shipment_provider\n{$id},T-1,ups\n{$id},T-2,ups\n{$id},T-3,ups\n" ) );

		$chunk = $sut->import_chunk( $limit, self::IMPORT_MAPPING );

		$this->assertSame( $consumed, $chunk['consumed'] );
		$this->assertCount( $consumed, $chunk['rows'] );
		$this->assertFalse( $chunk['eof'] );
	}

	/**
	 * @testdox A chunk-level problem returns an error and writes nothing.
	 */
	public function test_chunk_errors_write_nothing(): void {
		$order = OrderHelper::create_order();
		$sut   = new FulfillmentsCsvImporter( $this->make_csv( "order_number,tracking_number,shipment_provider\n{$order->get_id()},T-1,ups\n" ) );

		$missing_column = $sut->import_chunk( 10, array_slice( self::IMPORT_MAPPING, 0, 2, true ) );
		$missing_file   = ( new FulfillmentsCsvImporter( '/path/that/does/not/exist.csv' ) )->import_chunk( 10, self::IMPORT_MAPPING );

		$this->assertSame( array( 'error' ), array_keys( $missing_column ) );
		$this->assertSame( 'missing_required_columns', $missing_column['error']['code'] );
		$this->assertStringContainsString( 'shipment_provider', $missing_column['error']['message'] );
		$this->assertSame( 'file_not_readable', $missing_file['error']['code'] );
		$this->assertCount( 0, $this->fulfillments_of( $order ) );
	}

	/**
	 * Create an order with item "a" (quantity 4, SKU "DUMMY SKU"), item "b" (quantity 2, SKU "SKU-B")
	 * and a third item whose product was deleted.
	 *
	 * @return array{0: WC_Order, 1: int, 2: int} The order and the IDs of items a and b.
	 */
	private function make_two_item_order(): array {
		$order     = OrderHelper::create_order();
		$product_b = \WC_Helper_Product::create_simple_product();
		$product_b->set_sku( 'SKU-B' );
		$product_b->save();
		$item_b  = $order->add_product( $product_b, 2 );
		$deleted = \WC_Helper_Product::create_simple_product();
		$order->add_product( $deleted, 1 );
		$order->save();
		$deleted->delete( true );
		return array( $order, (int) current( $order->get_items() )->get_id(), (int) $item_b );
	}

	/**
	 * @testdox The items cell takes item IDs and SKUs, skips empty entries and adds up a repeated item up to the ordered quantity.
	 */
	public function test_items_cell_selects_items_by_id_and_sku(): void {
		list( $order, $item_a, $item_b ) = $this->make_two_item_order();

		$result = $this->import_csv( "order_number,tracking_number,shipment_provider,tracking_url,items\n{$order->get_id()},TRK-1,ups,,\"{$item_a}:1| |SKU:Sku-B:1; {$item_a} : 3\"\n" );

		$this->assertSame( FulfillmentsCsvImporter::STATUS_CREATED, $result['rows'][0]['status'] );
		$this->assert_items(
			array(
				$item_a => 4,
				$item_b => 1,
			),
			$this->fulfillments_of( $order )[0]->get_items()
		);
	}

	/**
	 * @testdox An invalid items cell fails the row with invalid_items and a message saying why.
	 * @testWith ["{a}:5", "Item quantity 5 exceeds the quantity left to fulfill 4."]
	 *           ["{a}:3|{a}:2", "Item quantity 5 exceeds the quantity left to fulfill 4."]
	 *           ["{b}:3", "Item quantity 3 exceeds the quantity left to fulfill 2."]
	 *           ["99999999:1", "Item ID 99999999 is not part of this order."]
	 *           ["{a}:1.5", "Item quantity must be a positive integer."]
	 *           ["{a}:0", "Item quantity must be a positive integer."]
	 *           ["{a}", "Invalid items entry: {a}."]
	 *           ["{a}abc:1", "Item ID {a}abc is not part of this order."]
	 *           ["sku:NOPE:1", "SKU NOPE was not found on the order."]
	 *           ["sku:SKU-B", "Invalid items entry: sku:SKU-B."]
	 *           ["{a}:1:2", "Invalid items entry: {a}:1:2."]
	 *           ["0", "Invalid items entry: 0."]
	 *           ["sku::1", "SKU  was not found on the order."]
	 *           ["|;", "The items cell has no item entries."]
	 *
	 * @param string $cell    Items cell; {a} and {b} stand for the item IDs.
	 * @param string $message Expected message.
	 */
	public function test_invalid_items_cell_fails_the_row( string $cell, string $message ): void {
		list( $order, $item_a, $item_b ) = $this->make_two_item_order();
		$replace                         = array(
			'{a}' => $item_a,
			'{b}' => $item_b,
		);

		$result = $this->import_csv( "order_number,tracking_number,shipment_provider,tracking_url,items\n{$order->get_id()},TRK-1,ups,,\"" . strtr( $cell, $replace ) . "\"\n" );

		$this->assertSame( FulfillmentsCsvImporter::CODE_INVALID_ITEMS, $result['rows'][0]['code'] ?? null );
		$this->assertSame( strtr( $message, $replace ), $result['rows'][0]['message'] );
		$this->assertCount( 0, $this->fulfillments_of( $order ) );
	}

	/**
	 * @testdox Items default to and are capped by what is left to fulfill after refunds and the order's other fulfillments.
	 * @testWith ["{a}:1", "TRK-NEW", "", "{a}:3|{b}:1|{c}:1"]
	 *           ["{a}:1", "TRK-NEW", "{a}:3", "{a}:3"]
	 *           ["{a}:1", "TRK-NEW", "{a}:4", "Item quantity 4 exceeds the quantity left to fulfill 3."]
	 *           ["{a}:1", "TRK-NEW", "{b}:2", "Item quantity 2 exceeds the quantity left to fulfill 1."]
	 *           ["{a}:1", "TRK-OLD", "{a}:4", "{a}:4"]
	 *           ["{a}:4|{b}:1|{c}:1", "TRK-NEW", "", "This order has no items left to fulfill."]
	 *           ["{a}:4", "TRK-NEW", "{a}:1", "Item quantity 1 exceeds the quantity left to fulfill 0."]
	 *
	 * @param string $stored   Items of the stored fulfillment TRK-OLD.
	 * @param string $tracking Tracking number of the row.
	 * @param string $cell     Items cell of the row.
	 * @param string $expected Items of the imported fulfillment, or the failure message.
	 */
	public function test_items_are_limited_to_what_is_left_to_fulfill( string $stored, string $tracking, string $cell, string $expected ): void {
		list( $order, $item_a, $item_b ) = $this->make_two_item_order();
		$replace                         = array(
			'{a}' => $item_a,
			'{b}' => $item_b,
			'{c}' => array_keys( $order->get_items() )[2],
		);
		$to_items                        = static function ( string $entries ) use ( $replace ): array {
			return array_map(
				static function ( $entry ) {
					list( $item_id, $qty ) = array_map( 'intval', explode( ':', $entry ) );
					return array(
						'item_id' => $item_id,
						'qty'     => $qty,
					);
				},
				explode( '|', strtr( $entries, $replace ) )
			);
		};
		FulfillmentsHelper::create_fulfillment(
			array(
				'entity_id' => (string) $order->get_id(),
				'status'    => 'fulfilled',
			),
			array(
				'_tracking_number' => 'TRK-OLD',
				'_items'           => $to_items( $stored ),
			)
		);
		wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => 1,
				'line_items' => array(
					$item_b => array(
						'qty'          => 1,
						'refund_total' => 1,
					),
				),
			)
		);

		$result = $this->import_csv( "order_number,tracking_number,shipment_provider,tracking_url,items\n{$order->get_id()},{$tracking},ups,,\"" . strtr( $cell, $replace ) . "\"\n", array( 'update_existing' => true ) );

		$items = array();
		foreach ( $this->fulfillments_of( $order ) as $fulfillment ) {
			$items = $tracking === $fulfillment->get_tracking_number() ? $fulfillment->get_items() : $items;
		}
		if ( '{' === $expected[0] ) {
			$this->assertNotSame( FulfillmentsCsvImporter::STATUS_FAILED, $result['rows'][0]['status'] );
			$this->assert_items( array_column( $to_items( $expected ), 'qty', 'item_id' ), $items );
		} else {
			$this->assertSame( $expected, $result['rows'][0]['message'] );
			$this->assertCount( 1, $this->fulfillments_of( $order ) );
		}
	}

	/**
	 * @testdox A SKU shared by two line items of the order fails the row instead of picking one.
	 */
	public function test_sku_shared_by_two_line_items_fails_the_row(): void {
		list( $order, , $item_b ) = $this->make_two_item_order();
		$order->add_product( $order->get_item( $item_b )->get_product(), 1 );
		$order->save();

		$result = $this->import_csv( "order_number,tracking_number,shipment_provider,tracking_url,items\n{$order->get_id()},TRK-1,ups,,sku:sku-b:1\n" );

		$this->assertSame( FulfillmentsCsvImporter::CODE_INVALID_ITEMS, $result['rows'][0]['code'] ?? null );
		$this->assertSame( 'SKU sku-b matches more than one item of this order. Use the item ID instead.', $result['rows'][0]['message'] );
	}

	/**
	 * @testdox A SKU entry matches the product SKU ignoring case for non-ASCII letters too.
	 */
	public function test_sku_entry_matches_a_non_ascii_sku_ignoring_case(): void {
		list( $order, , $item_b ) = $this->make_two_item_order();
		$product                  = $order->get_item( $item_b )->get_product();
		$product->set_sku( "CAF\u{00C9}-1" );
		$product->save();

		$result = $this->import_csv( "order_number,tracking_number,shipment_provider,tracking_url,items\n{$order->get_id()},TRK-1,ups,,sku:caf\u{00E9}-1:1\n" );

		$this->assertSame( FulfillmentsCsvImporter::STATUS_CREATED, $result['rows'][0]['status'], $result['rows'][0]['message'] );
		$this->assert_items( array( $item_b => 1 ), $this->fulfillments_of( $order )[0]->get_items() );
	}

	/**
	 * @testdox On an update a blank items cell keeps the stored items and a filled one replaces them.
	 */
	public function test_items_on_update_are_kept_when_blank_and_replaced_when_given(): void {
		list( $order, $item_a, $item_b ) = $this->make_two_item_order();
		$id                              = $order->get_id();
		$this->import_csv( "order_number,tracking_number,shipment_provider,tracking_url,items\n{$id},TRK-1,ups,,{$item_b}:1\n" );

		$this->import_csv( "order_number,tracking_number,shipment_provider,tracking_url,items\n{$id},TRK-1,fedex,,\n" );
		$kept = $this->fulfillments_of( $order )[0]->get_items();
		$this->import_csv( "order_number,tracking_number,shipment_provider,tracking_url,items\n{$id},TRK-1,fedex,,{$item_a}:2\n" );

		$this->assert_items( array( $item_b => 1 ), $kept, 'A blank items cell must not widen a partial fulfillment to every item' );
		$this->assert_items( array( $item_a => 2 ), $this->fulfillments_of( $order )[0]->get_items() );
	}

	/**
	 * @testdox With notify_customer on, a newly fulfilled row fires the created notification and an update of a fulfilled one the updated notification.
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $notify Importer notify_customer option.
	 */
	public function test_notify_customer_fires_the_fulfillment_notifications( bool $notify ): void {
		$order = OrderHelper::create_order();
		$id    = $order->get_id();
		$item  = current( $order->get_items() )->get_id();
		FulfillmentsHelper::create_fulfillment(
			array(
				'entity_id' => (string) $id,
				'status'    => 'unfulfilled',
			),
			array(
				'_tracking_number' => 'TRK-2',
				'_items'           => array(
					array(
						'item_id' => $item,
						'qty'     => 1,
					),
				),
			)
		);
		$fired = array();
		add_action(
			'woocommerce_fulfillment_created_notification',
			function ( $order_id, $fulfillment, $notified_order ) use ( &$fired ) {
				$fired[] = array( 'created', $order_id, $fulfillment->get_tracking_number(), $notified_order->get_id() );
			},
			10,
			3
		);
		add_action(
			'woocommerce_fulfillment_updated_notification',
			function ( $order_id, $fulfillment, $notified_order, $note ) use ( &$fired ) {
				$fired[] = array( 'updated', $order_id, $fulfillment->get_tracking_number(), $notified_order->get_id(), $note );
			},
			10,
			4
		);

		$first  = $this->import_csv( "order_number,tracking_number,shipment_provider\n{$id},TRK-1,ups\n{$id},TRK-2,ups\n", array( 'notify_customer' => $notify ) );
		$second = $this->import_csv( "order_number,tracking_number,shipment_provider\n{$id},TRK-1,fedex\n", array( 'notify_customer' => $notify ) );

		$expected = array(
			array( 'created', $id, 'TRK-1', $id ),
			array( 'created', $id, 'TRK-2', $id ),
			array( 'updated', $id, 'TRK-1', $id, '' ),
		);
		$this->assertSame( $notify ? $expected : array(), $fired );
		$this->assertSame( $notify ? 2 : 0, $first['counts']['notified'] );
		$this->assertSame( $notify ? 1 : 0, $second['counts']['notified'] );
		$this->assertSame( array( FulfillmentsCsvImporter::STATUS_CREATED, FulfillmentsCsvImporter::STATUS_UPDATED, FulfillmentsCsvImporter::STATUS_UPDATED ), array_column( array_merge( $first['rows'], $second['rows'] ), 'status' ) );
		$this->assertSame( array( $notify, $notify, $notify ), array_column( array_merge( $first['rows'], $second['rows'] ), 'notified' ) );
		foreach ( $this->fulfillments_of( $order ) as $fulfillment ) {
			$this->assertTrue( $fulfillment->get_is_fulfilled(), 'An update fulfills a fulfillment that was not fulfilled' );
		}
	}

	/**
	 * @testdox No notification fires for a row that a listener saved as not fulfilled.
	 */
	public function test_no_notification_for_a_fulfillment_saved_as_not_fulfilled(): void {
		$order = OrderHelper::create_order();
		add_filter(
			'woocommerce_fulfillment_before_create',
			function ( $fulfillment ) {
				$fulfillment->set_status( 'unfulfilled' );
				return $fulfillment;
			}
		);
		$fired = did_action( 'woocommerce_fulfillment_created_notification' );

		$result = $this->import_csv( "order_number,tracking_number,shipment_provider\n{$order->get_id()},TRK-1,ups\n", array( 'notify_customer' => true ) );

		$this->assertSame( FulfillmentsCsvImporter::STATUS_CREATED, $result['rows'][0]['status'] );
		$this->assertFalse( $result['rows'][0]['notified'] );
		$this->assertSame( $fired, did_action( 'woocommerce_fulfillment_created_notification' ) );
	}

	/**
	 * @testdox A notification listener that changes the fulfillment and throws leaves nothing behind for a later row.
	 */
	public function test_failing_notification_does_not_leak_its_changes_into_a_later_row(): void {
		$order  = OrderHelper::create_order();
		$id     = $order->get_id();
		$item   = current( $order->get_items() )->get_id();
		$throws = 1;
		add_action(
			'woocommerce_fulfillment_created_notification',
			function ( $order_id, $fulfillment ) use ( &$throws ) {
				if ( $throws-- > 0 ) {
					$fulfillment->set_tracking_number( 'TRK-2' );
					throw new \Exception( 'Mail server down' );
				}
			},
			10,
			2
		);

		$result = $this->import_csv( "order_number,tracking_number,shipment_provider,tracking_url,items\n{$id},TRK-1,ups,,{$item}:1\n{$id},TRK-2,ups,,{$item}:1\n", array( 'notify_customer' => true ) );

		$this->assertSame( array( FulfillmentsCsvImporter::STATUS_CREATED, FulfillmentsCsvImporter::STATUS_CREATED ), array_column( $result['rows'], 'status' ) );
		$this->assertCount( 2, $this->fulfillments_of( $order ) );
	}

	/**
	 * @testdox A notification listener that throws leaves the row imported and not counted as notified.
	 */
	public function test_failing_notification_keeps_the_row_imported(): void {
		$order  = OrderHelper::create_order();
		$other  = OrderHelper::create_order();
		$throws = 1;
		add_action(
			'woocommerce_fulfillment_created_notification',
			function () use ( &$throws ) {
				if ( $throws-- > 0 ) {
					throw new \Exception( 'Mail server down' );
				}
			}
		);

		$result = $this->import_csv( "order_number,tracking_number,shipment_provider\n{$order->get_id()},TRK-1,ups\n{$other->get_id()},TRK-2,ups\n", array( 'notify_customer' => true ) );

		$this->assertSame( 2, $result['counts'][ FulfillmentsCsvImporter::STATUS_CREATED ] );
		$this->assertSame( array( false, true ), array_column( $result['rows'], 'notified' ), 'A later row is notified normally' );
		$this->assertFalse( doing_action( 'woocommerce_fulfillment_created_notification' ), 'The interrupted action is taken off the filter stack' );
		$this->assertCount( 1, $this->fulfillments_of( $order ) );
	}

	/**
	 * @testdox import_chunk() imports nothing when the file ends before the rows the caller still expects.
	 *
	 * @testWith [2, true]
	 *           [3, false]
	 *
	 * @param int  $remaining_rows Rows the caller expects, of the two in the file.
	 * @param bool $imports        Whether the chunk is imported.
	 */
	public function test_import_chunk_refuses_a_file_that_ends_before_the_expected_rows( int $remaining_rows, bool $imports ): void {
		$first  = OrderHelper::create_order();
		$second = OrderHelper::create_order();
		$file   = $this->make_csv( "order_number,tracking_number,shipment_provider\n{$first->get_id()},EOF-1,ups\n{$second->get_id()},EOF-2,ups\n" );

		$chunk = ( new FulfillmentsCsvImporter( $file ) )->import_chunk( 10, self::IMPORT_MAPPING, array( 'remaining_rows' => $remaining_rows ) );

		$this->assertSame( $imports ? null : 'unexpected_eof', $chunk['error']['code'] ?? null );
		$this->assertCount( $imports ? 1 : 0, $this->fulfillments_of( $first ), 'A chunk that ended early writes none of its rows' );
		$this->assertCount( $imports ? 1 : 0, $this->fulfillments_of( $second ), 'Its last row is not written either' );
	}

	/**
	 * @testdox import_chunk() imports nothing when the stream stops inside a row.
	 */
	public function test_import_chunk_writes_nothing_when_the_stream_stops_inside_a_row(): void {
		$first   = OrderHelper::create_order();
		$second  = OrderHelper::create_order();
		$header  = "order_number,tracking_number,shipment_provider\n";
		$row_one = "{$first->get_id()},CUT-1,ups\n";
		$path    = $this->make_csv( $header . $row_one . "{$second->get_id()},CUT-2,ups\n" );

		// The stream ends a few bytes into the second row, which then reads as a shorter row.
		FulfillmentsCsvReadTracker::$fail_after = strlen( $header . $row_one ) + strlen( (string) $second->get_id() ) + 3;
		try {
			$chunk = ( new FulfillmentsCsvImporter( 'wcimp://' . $path ) )->import_chunk( 10, self::IMPORT_MAPPING, array( 'remaining_rows' => 2 ) );
		} finally {
			FulfillmentsCsvReadTracker::$fail_after = null;
		}

		$this->assertSame( 'unexpected_eof', $chunk['error']['code'] ?? null, 'A read that stops before the expected rows is an error' );
		$this->assertCount( 0, $this->fulfillments_of( $first ), 'The complete row before the cut is not written either' );
		$this->assertCount( 0, $this->fulfillments_of( $second ), 'The cut row is not written' );
	}

	/**
	 * Read the lock row of an order.
	 *
	 * @param int $order_id Order ID.
	 * @return string|null Null when no import holds the lock.
	 */
	private function order_lock_value( int $order_id ): ?string {
		global $wpdb;
		return $wpdb->get_var(
			$wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'woocommerce_fulfillment_order_lock_' . $order_id )
		);
	}

	/**
	 * Write the lock row of an order, as another import holding the lock would.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $value    Lock value.
	 */
	private function set_order_lock( int $order_id, string $value ): void {
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)",
				'woocommerce_fulfillment_order_lock_' . $order_id,
				$value
			)
		);
	}

	/**
	 * @testdox A row whose order another import has locked fails as busy and writes nothing.
	 */
	public function test_row_of_an_order_locked_by_another_import_fails_as_busy(): void {
		$order = OrderHelper::create_order();
		$other = ( time() + 60 ) . ':00000000-0000-4000-8000-000000000000';
		$this->set_order_lock( $order->get_id(), $other );

		$result = $this->import_csv( "order_number,tracking_number,shipment_provider\n{$order->get_id()},TRK-1,ups\n" );

		$this->assertSame( FulfillmentsCsvImporter::STATUS_FAILED, $result['rows'][0]['status'] );
		$this->assertSame( 'order_busy', $result['rows'][0]['code'] ?? null );
		$this->assertSame( 'Another import or request was changing this order, or saving this row took too long. Import this row again in a few minutes.', $result['rows'][0]['message'] );
		$this->assertSame( $order->get_id(), $result['rows'][0]['order_id'] );
		$this->assertCount( 0, $this->fulfillments_of( $order ) );
		$this->assertSame( $other, $this->order_lock_value( $order->get_id() ), 'The lock of the other import is left alone' );
	}

	/**
	 * Record the lock row of an order each time the fulfillments of that order are read.
	 *
	 * @param int                     $order_id Order ID.
	 * @param array<int, string|null> $seen     Receives the lock value at each read, null when the order was not locked.
	 */
	private function watch_lock_at_fulfillments_read( int $order_id, array &$seen ): void {
		add_filter(
			'query',
			function ( $query ) use ( $order_id, &$seen ) {
				if ( false !== strpos( $query, 'wc_order_fulfillments WHERE entity_type' ) && false !== strpos( $query, "entity_id = '{$order_id}'" ) ) {
					$seen[] = $this->order_lock_value( $order_id );
				}
				return $query;
			}
		);
	}

	/**
	 * @testdox A row takes the order lock before it reads the fulfillments of the order.
	 */
	public function test_order_lock_is_held_when_the_order_fulfillments_are_read(): void {
		$order = OrderHelper::create_order();
		$seen  = array();
		$this->watch_lock_at_fulfillments_read( $order->get_id(), $seen );

		$result = $this->import_csv( "order_number,tracking_number,shipment_provider\n{$order->get_id()},TRK-1,ups\n" );

		$this->assertSame( FulfillmentsCsvImporter::STATUS_CREATED, $result['rows'][0]['status'] );
		$this->assertNotEmpty( $seen, 'The row read the fulfillments of the order' );
		$this->assertNotContains( null, $seen, 'Every read of the order fulfillments happens under the lock' );
	}

	/**
	 * @testdox The order lock is taken and then released for a created, updated, skipped, failed or throwing row.
	 */
	public function test_order_lock_is_released_after_every_row_outcome(): void {
		$order = OrderHelper::create_order();
		$id    = $order->get_id();
		$item  = current( $order->get_items() )->get_id();
		$csv   = "order_number,tracking_number,shipment_provider,tracking_url,items\n";
		$seen  = array();
		$this->watch_lock_at_fulfillments_read( $id, $seen );

		$created = $this->import_csv( "{$csv}{$id},TRK-1,ups,,{$item}:1\n" );
		$this->assertSame( FulfillmentsCsvImporter::STATUS_CREATED, $created['rows'][0]['status'] );
		$this->assertNotNull( $seen[0] ?? null, 'Held during a created row' );
		$this->assertNull( $this->order_lock_value( $id ), 'Released after a created row' );

		$seen    = array();
		$updated = $this->import_csv( "{$csv}{$id},TRK-1,fedex,,\n" );
		$this->assertSame( FulfillmentsCsvImporter::STATUS_UPDATED, $updated['rows'][0]['status'] );
		$this->assertNotNull( $seen[0] ?? null, 'Held during an updated row' );
		$this->assertNull( $this->order_lock_value( $id ), 'Released after an updated row' );

		$seen    = array();
		$skipped = $this->import_csv( "{$csv}{$id},TRK-1,dhl,,\n", array( 'update_existing' => false ) );
		$this->assertSame( FulfillmentsCsvImporter::STATUS_SKIPPED, $skipped['rows'][0]['status'] );
		$this->assertNotNull( $seen[0] ?? null, 'Held during a skipped row' );
		$this->assertNull( $this->order_lock_value( $id ), 'Released after a skipped row' );

		$seen   = array();
		$failed = $this->import_csv( "{$csv}{$id},TRK-2,ups,,999999999:1\n" );
		$this->assertSame( FulfillmentsCsvImporter::CODE_INVALID_ITEMS, $failed['rows'][0]['code'] ?? null );
		$this->assertNotNull( $seen[0] ?? null, 'Held during a failed row' );
		$this->assertNull( $this->order_lock_value( $id ), 'Released after a failed row' );

		$throws = 1;
		add_filter(
			'woocommerce_fulfillment_shipping_providers',
			function ( $providers ) use ( &$throws ) {
				if ( $throws-- > 0 ) {
					throw new \RuntimeException( 'Provider service down.' );
				}
				return $providers;
			},
			1
		);
		$seen   = array();
		$thrown = $this->import_csv( "{$csv}{$id},TRK-3,ups,,{$item}:1\n" );
		$this->assertSame( FulfillmentsCsvImporter::CODE_ROW_FAILED, $thrown['rows'][0]['code'] ?? null );
		$this->assertNotNull( $seen[0] ?? null, 'Held during a row that threw' );
		$this->assertNull( $this->order_lock_value( $id ), 'Released after a row that threw under the lock' );

		add_action(
			'woocommerce_fulfillment_after_create',
			function () {
				throw new \RuntimeException( 'Listener failed.' );
			},
			5
		);
		$seen     = array();
		$listener = $this->import_csv( "{$csv}{$id},TRK-4,ups,,{$item}:1\n" );
		$this->assertSame( FulfillmentsCsvImporter::STATUS_CREATED, $listener['rows'][0]['status'] );
		$this->assertNotNull( $seen[0] ?? null, 'Held during a row whose after-create listener threw' );
		$this->assertNull( $this->order_lock_value( $id ), 'Released after a row whose after-create listener threw' );
	}

	/**
	 * @testdox The fulfillments of an order are read again for every row, so one another import saved after an earlier row is matched, not created twice.
	 * @testWith [true, "updated"]
	 *           [false, "skipped"]
	 *
	 * @param bool   $update_existing Importer update_existing option.
	 * @param string $status          Expected status of the second row.
	 */
	public function test_order_fulfillments_are_read_again_for_every_row( bool $update_existing, string $status ): void {
		$order = OrderHelper::create_order();
		$id    = $order->get_id();
		$item  = current( $order->get_items() )->get_id();
		// The second row names the order as "0<id>", so the resolve-order filter runs for it after the
		// first row read the fulfillments of the order. The callback saves a fulfillment the way a
		// second import of the same order would, between that earlier read and the second row.
		add_filter(
			'woocommerce_fulfillments_csv_importer_resolve_order',
			function ( $resolved, $order_number ) use ( $id, $item ) {
				if ( "0{$id}" === $order_number ) {
					$competing = new Fulfillment();
					$competing->set_entity_type( WC_Order::class );
					$competing->set_entity_id( (string) $id );
					$competing->set_status( 'fulfilled' );
					$competing->set_tracking_number( 'TRK-B' );
					$competing->set_shipment_provider( 'ups' );
					$competing->set_items(
						array(
							array(
								'item_id' => $item,
								'qty'     => 1,
							),
						)
					);
					$competing->save();
				}
				return $resolved;
			},
			10,
			2
		);

		$result = $this->import_csv(
			"order_number,tracking_number,shipment_provider,tracking_url,items\n{$id},TRK-A,ups,,{$item}:1\n0{$id},TRK-B,fedex,,\n",
			array( 'update_existing' => $update_existing )
		);

		$this->assertSame( array( FulfillmentsCsvImporter::STATUS_CREATED, $status ), array_column( $result['rows'], 'status' ) );
		$with_b = array_filter(
			$this->fulfillments_of( $order ),
			static function ( $fulfillment ) {
				return 'TRK-B' === $fulfillment->get_tracking_number();
			}
		);
		$this->assertCount( 1, $with_b, 'The order keeps one fulfillment with the tracking number' );
		$fulfilled = 0;
		foreach ( $this->fulfillments_of( $order ) as $fulfillment ) {
			$fulfilled += (int) array_sum( array_column( $fulfillment->get_items(), 'qty' ) );
		}
		$this->assertSame( 2, $fulfilled, 'No more is fulfilled than the two rows that landed' );
	}

	/**
	 * @testdox A row whose order lock is taken over before the write fails as busy and writes nothing.
	 * @testWith ["woocommerce_fulfillment_before_create"]
	 *           ["woocommerce_fulfillment_before_update"]
	 *
	 * @param string $hook Filter that runs inside the lock, before the write.
	 */
	public function test_row_that_loses_the_order_lock_before_the_write_fails_as_busy( string $hook ): void {
		$order = OrderHelper::create_order();
		$id    = $order->get_id();
		if ( 'woocommerce_fulfillment_before_update' === $hook ) {
			$this->import_csv( "order_number,tracking_number,shipment_provider\n{$id},TRK-1,ups\n" );
		}
		$other = ( time() + 60 ) . ':00000000-0000-4000-8000-000000000000';
		add_filter(
			$hook,
			function ( $fulfillment ) use ( $id, $other ) {
				$this->set_order_lock( $id, $other );
				return $fulfillment;
			}
		);

		$result = $this->import_csv( "order_number,tracking_number,shipment_provider\n{$id},TRK-1,fedex\n" );

		$this->assertSame( 'order_busy', $result['rows'][0]['code'] ?? null );
		$fulfillments = $this->fulfillments_of( $order );
		$this->assertCount( 'woocommerce_fulfillment_before_update' === $hook ? 1 : 0, $fulfillments, 'Nothing is written' );
		if ( 'woocommerce_fulfillment_before_update' === $hook ) {
			$this->assertSame( 'ups', $fulfillments[0]->get_shipment_provider(), 'The stored fulfillment is not updated' );
		}
		$this->assertSame( $other, $this->order_lock_value( $id ), 'The lock of the import that took it over is left alone' );
	}

	/**
	 * @testdox A row whose own order lock has less than the margin left before the write fails as busy and writes nothing.
	 */
	public function test_row_whose_order_lock_is_close_to_its_expiry_fails_as_busy(): void {
		$order = OrderHelper::create_order();
		$id    = $order->get_id();
		$held  = new \ReflectionProperty( FulfillmentOrderLock::class, 'held' );
		$held->setAccessible( true );
		$snapshot = $held->getValue();
		// Runs before the importer's lock check at PHP_INT_MAX. The row and the tracked lock both get
		// an expiry 5 seconds away, so the lock is still this row's but has too little time left.
		$expire_soon = function ( $fulfillment ) use ( $id, $held ) {
			$locks = $held->getValue();
			foreach ( $locks as $key => $lock ) {
				if ( 'woocommerce_fulfillment_order_lock_' . $id === $lock['name'] ) {
					$value                  = ( time() + 5 ) . substr( $lock['value'], (int) strpos( $lock['value'], ':' ) );
					$locks[ $key ]['value'] = $value;
					$this->set_order_lock( $id, $value );
				}
			}
			$held->setValue( null, $locks );
			return $fulfillment;
		};
		add_filter( 'woocommerce_fulfillment_before_create', $expire_soon );

		try {
			$result = $this->import_csv( "order_number,tracking_number,shipment_provider\n{$id},TRK-1,ups\n" );
		} finally {
			remove_filter( 'woocommerce_fulfillment_before_create', $expire_soon );
			// release() removes the row but drops the tracked entry under its new value, not its old key.
			$held->setValue( null, $snapshot );
		}

		$this->assertSame( FulfillmentsCsvImporter::STATUS_FAILED, $result['rows'][0]['status'] );
		$this->assertSame( 'order_busy', $result['rows'][0]['code'] ?? null );
		$this->assertCount( 0, $this->fulfillments_of( $order ), 'Nothing is written' );
		$this->assertNull( $this->order_lock_value( $id ), 'The row releases its lock' );
	}

	/**
	 * @testdox A row fails and writes nothing when the order lock cannot be taken because of a database error.
	 */
	public function test_row_fails_when_the_order_lock_query_fails(): void {
		$order = OrderHelper::create_order();
		$log   = $this->record_log();
		add_filter(
			'query',
			function ( $query ) {
				return false !== strpos( $query, 'woocommerce_fulfillment_order_lock_' ) ? 'SELECT 1 FROM wc_no_such_table' : $query;
			}
		);

		$result = $this->without_db_errors( fn() => $this->import_csv( "order_number,tracking_number,shipment_provider\n{$order->get_id()},TRK-1,ups\n" ) );

		$this->assertSame( FulfillmentsCsvImporter::STATUS_FAILED, $result['rows'][0]['status'] );
		$this->assertSame( 'order_lock_failed', $result['rows'][0]['code'] ?? null );
		$this->assertCount( 0, $this->fulfillments_of( $order ) );
		$this->assertCount( 1, $log->errors );
		$this->assertStringContainsString( "could not lock order {$order->get_id()}", $log->errors[0] );
		$this->assertStringContainsString( 'wc_no_such_table', $log->errors[0], 'The database error is logged' );
	}

	/**
	 * @testdox The customer is notified after the order lock is released.
	 */
	public function test_customer_is_notified_after_the_order_lock_is_released(): void {
		$order   = OrderHelper::create_order();
		$id      = $order->get_id();
		$locks   = array();
		$at_save = array();
		add_action(
			'woocommerce_fulfillment_after_create',
			function () use ( &$at_save, $id ) {
				$at_save[] = $this->order_lock_value( $id );
			}
		);
		add_action(
			'woocommerce_fulfillment_created_notification',
			function () use ( &$locks, $id ) {
				$locks[] = $this->order_lock_value( $id );
			}
		);

		$result = $this->import_csv( "order_number,tracking_number,shipment_provider\n{$id},TRK-1,ups\n", array( 'notify_customer' => true ) );

		$this->assertTrue( $result['rows'][0]['notified'] );
		$this->assertCount( 1, $at_save );
		$this->assertNotNull( $at_save[0], 'The lock is held while the fulfillment is saved' );
		$this->assertSame( array( null ), $locks, 'Mail can be slow, so it is sent without holding the order' );
	}

	/**
	 * @testdox A row fails as a lock error, not as busy, when the order lock cannot be checked before the write.
	 */
	public function test_row_fails_when_the_order_lock_cannot_be_checked_before_the_write(): void {
		$order = OrderHelper::create_order();
		// Taking a free lock needs no read, so the first read of the lock row is the check before the write.
		$fail_lock_read = function ( $query ) {
			$is_lock_read = 0 === strpos( $query, 'SELECT' ) && false !== strpos( $query, 'woocommerce_fulfillment_order_lock_' );
			return $is_lock_read ? 'SELECT 1 FROM wc_no_such_table' : $query;
		};
		add_filter( 'query', $fail_lock_read );

		$result = $this->without_db_errors( fn() => $this->import_csv( "order_number,tracking_number,shipment_provider\n{$order->get_id()},TRK-1,ups\n" ) );

		remove_filter( 'query', $fail_lock_read );
		$this->assertSame( 'order_lock_failed', $result['rows'][0]['code'] ?? null );
		$this->assertCount( 0, $this->fulfillments_of( $order ) );
		$this->assertNull( $this->order_lock_value( $order->get_id() ), 'The lock is released' );
	}

	/**
	 * @testdox The lock check before the write leaves a nested save of another fulfillment alone.
	 */
	public function test_lock_check_leaves_a_nested_save_of_another_fulfillment_alone(): void {
		$order     = OrderHelper::create_order();
		$id        = $order->get_id();
		$unrelated = OrderHelper::create_order();
		$runs      = 0;
		add_action(
			'woocommerce_fulfillment_after_create',
			function () use ( $id, $unrelated, &$runs ) {
				if ( $runs++ > 0 ) {
					return;
				}
				// The row's own write is done; a lock change now must not block what a listener saves.
				$this->set_order_lock( $id, ( time() + 60 ) . ':00000000-0000-4000-8000-000000000000' );
				FulfillmentsHelper::create_fulfillment( array( 'entity_id' => (string) $unrelated->get_id() ) );
			},
			5
		);

		$result = $this->import_csv( "order_number,tracking_number,shipment_provider\n{$id},TRK-1,ups\n" );

		$this->assertSame( FulfillmentsCsvImporter::STATUS_CREATED, $result['rows'][0]['status'] );
		$this->assertCount( 1, $this->fulfillments_of( $order ) );
		$this->assertCount( 1, $this->fulfillments_of( $unrelated ), 'The nested save of the other fulfillment succeeds' );
	}

	/**
	 * @testdox The lock check before the write leaves alone a save of another fulfillment that a before-save listener starts.
	 */
	public function test_lock_check_leaves_a_nested_save_before_the_write_alone(): void {
		$order     = OrderHelper::create_order();
		$id        = $order->get_id();
		$unrelated = OrderHelper::create_order();
		$runs      = 0;
		add_filter(
			'woocommerce_fulfillment_before_create',
			function ( $fulfillment ) use ( $id, $unrelated, &$runs ) {
				if ( 0 === $runs++ ) {
					$this->set_order_lock( $id, ( time() + 60 ) . ':00000000-0000-4000-8000-000000000000' );
					FulfillmentsHelper::create_fulfillment( array( 'entity_id' => (string) $unrelated->get_id() ) );
				}
				return $fulfillment;
			}
		);

		$result = $this->import_csv( "order_number,tracking_number,shipment_provider\n{$id},TRK-1,ups\n" );

		$this->assertSame( 'order_busy', $result['rows'][0]['code'] ?? null, 'The row itself still finds its lock taken over' );
		$this->assertCount( 0, $this->fulfillments_of( $order ) );
		$this->assertCount( 1, $this->fulfillments_of( $unrelated ), 'The save the listener started is not blocked' );
	}

	/**
	 * @testdox A second import of an order that the first import holds fails as busy, tries the lock once per order, and the order is fulfilled once.
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $update_existing Importer update_existing option of both imports.
	 */
	public function test_second_import_of_a_locked_order_fails_as_busy( bool $update_existing ): void {
		$order   = OrderHelper::create_order();
		$id      = $order->get_id();
		$options = array( 'update_existing' => $update_existing );
		$inner   = $this->make_csv( "order_number,tracking_number,shipment_provider\n{$id},TRK-1,ups\n{$id},TRK-2,ups\n" );
		$second  = null;
		$started = false;
		$inserts = 0;
		add_filter(
			'query',
			function ( $query ) use ( $id, &$inserts ) {
				if ( 0 === strpos( $query, 'INSERT IGNORE' ) && false !== strpos( $query, "woocommerce_fulfillment_order_lock_{$id}'" ) ) {
					++$inserts;
				}
				return $query;
			}
		);
		// Runs inside the first import's locked section, before its write.
		add_filter(
			'woocommerce_fulfillment_before_create',
			function ( $fulfillment ) use ( $inner, $options, &$second, &$started, &$inserts ) {
				// Set before the inner import runs, so a broken lock fails this test instead of starting imports without end.
				if ( ! $started ) {
					$started = true;
					$inserts = 0;
					$second  = ( new FulfillmentsCsvImporter( $inner, $options ) )->import_chunk( 10, self::IMPORT_MAPPING );
				}
				return $fulfillment;
			}
		);

		$first = $this->import_csv( "order_number,tracking_number,shipment_provider\n{$id},TRK-1,ups\n", $options );

		$this->assertSame( FulfillmentsCsvImporter::STATUS_CREATED, $first['rows'][0]['status'] );
		$this->assertSame( array( 'order_busy', 'order_busy' ), array_column( $second['rows'], 'code' ), 'The same tracking number and a competitor with another one both fail' );
		$this->assertSame( 'Another import or request was changing this order, or saving this row took too long. Import this row again in a few minutes.', $second['rows'][0]['message'] );
		$this->assertSame( $id, $second['rows'][1]['order_id'] );
		$this->assertSame( 5, $inserts, 'The first busy row tries the lock five times; the next row of the order does not try again' );
		$fulfillments = $this->fulfillments_of( $order );
		$this->assertCount( 1, $fulfillments );
		$this->assertSame( 4, (int) array_sum( array_column( $fulfillments[0]->get_items(), 'qty' ) ), 'No more is fulfilled than the order has' );
	}

	/**
	 * @testdox The lock is checked even when a before-save filter returns a copy of the fulfillment.
	 * @testWith [true, "created", 1]
	 *           [false, "failed", 0]
	 *
	 * @param bool   $held   Whether the order lock is still held when the filter returns the copy.
	 * @param string $status Expected row status.
	 * @param int    $count  Expected fulfillments of the order.
	 */
	public function test_lock_is_checked_when_a_filter_returns_a_copy( bool $held, string $status, int $count ): void {
		$order = OrderHelper::create_order();
		$id    = $order->get_id();
		add_filter(
			'woocommerce_fulfillment_before_create',
			function ( $fulfillment ) use ( $held, $id ) {
				if ( ! $held ) {
					$this->set_order_lock( $id, ( time() + 60 ) . ':00000000-0000-4000-8000-000000000000' );
				}
				return clone $fulfillment;
			}
		);

		$result = $this->import_csv( "order_number,tracking_number,shipment_provider\n{$id},TRK-1,ups\n" );

		$this->assertSame( $status, $result['rows'][0]['status'] );
		$this->assertSame( $held ? null : 'order_busy', $result['rows'][0]['code'] ?? null );
		$fulfillments = $this->fulfillments_of( $order );
		$this->assertCount( $count, $fulfillments );
		if ( $held ) {
			$this->assertSame( $fulfillments[0]->get_id(), $result['rows'][0]['fulfillment_id'], 'The row reports the fulfillment that was stored' );
		}
	}

	/**
	 * @testdox A row whose order lock is taken over during the before-fulfill filter fails as busy and writes nothing.
	 */
	public function test_row_that_loses_the_order_lock_in_before_fulfill_fails_as_busy(): void {
		$order = OrderHelper::create_order();
		$id    = $order->get_id();
		add_filter(
			'woocommerce_fulfillment_before_fulfill',
			function ( $fulfillment ) use ( $id ) {
				$this->set_order_lock( $id, ( time() + 60 ) . ':00000000-0000-4000-8000-000000000000' );
				return $fulfillment;
			}
		);

		$result = $this->import_csv( "order_number,tracking_number,shipment_provider\n{$id},TRK-1,ups\n" );

		$this->assertSame( 'order_busy', $result['rows'][0]['code'] ?? null );
		$this->assertCount( 0, $this->fulfillments_of( $order ) );
	}

	/**
	 * @testdox A saved row whose order lock was taken over during the write logs a warning with the order ID.
	 */
	public function test_saved_row_that_lost_the_order_lock_logs_a_warning(): void {
		$order = OrderHelper::create_order();
		$id    = $order->get_id();
		$log   = $this->record_log();
		add_action(
			'woocommerce_fulfillment_after_create',
			function () use ( $id ) {
				$this->set_order_lock( $id, ( time() + 60 ) . ':00000000-0000-4000-8000-000000000000' );
			}
		);

		$result = $this->import_csv( "order_number,tracking_number,shipment_provider\n{$id},TRK-1,ups\n" );

		$this->assertSame( FulfillmentsCsvImporter::STATUS_CREATED, $result['rows'][0]['status'] );
		$this->assertCount( 1, $log->warnings );
		$this->assertStringContainsString( "order {$id}", $log->warnings[0] );
	}

	/**
	 * @testdox The lock check of a row that failed to save does not run for a later row.
	 */
	public function test_lock_check_of_a_failed_row_does_not_run_for_a_later_row(): void {
		$first  = OrderHelper::create_order();
		$second = OrderHelper::create_order();
		$blocks = 1;
		add_filter(
			'woocommerce_fulfillment_before_create',
			function ( $fulfillment ) use ( &$blocks ) {
				if ( $blocks-- > 0 ) {
					throw new FulfillmentException( 'Blocked once.' );
				}
				return $fulfillment;
			}
		);

		$result = $this->import_csv( "order_number,tracking_number,shipment_provider\n{$first->get_id()},TRK-1,ups\n{$second->get_id()},TRK-2,ups\n" );

		$this->assertSame( array( FulfillmentsCsvImporter::STATUS_FAILED, FulfillmentsCsvImporter::STATUS_CREATED ), array_column( $result['rows'], 'status' ) );
		$this->assertCount( 1, $this->fulfillments_of( $second ) );
	}

	/**
	 * @testdox A notification listener that saves the updated fulfillment again after the lock is released succeeds.
	 */
	public function test_notification_listener_can_save_the_updated_fulfillment(): void {
		$order = OrderHelper::create_order();
		$id    = $order->get_id();
		$this->import_csv( "order_number,tracking_number,shipment_provider\n{$id},TRK-1,ups\n" );
		add_action(
			'woocommerce_fulfillment_updated_notification',
			function ( $order_id, $fulfillment ) {
				unset( $order_id );
				$fulfillment->set_tracking_url( 'https://example.com/listener' );
				$fulfillment->save();
			},
			10,
			2
		);

		$result = $this->import_csv( "order_number,tracking_number,shipment_provider\n{$id},TRK-1,fedex\n", array( 'notify_customer' => true ) );

		$this->assertSame( FulfillmentsCsvImporter::STATUS_UPDATED, $result['rows'][0]['status'] );
		$this->assertTrue( $result['rows'][0]['notified'] );
		$this->assertSame( 'https://example.com/listener', $this->fulfillments_of( $order )[0]->get_tracking_url() );
	}
}
