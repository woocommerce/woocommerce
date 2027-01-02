<?php
/**
 * Unit tests for the WC_Product_CSV_Exporter_Test class.
 *
 * @package WooCommerce\Tests\Exporter.
 */

use Automattic\WooCommerce\Enums\ProductStatus;
use Automattic\WooCommerce\Enums\ProductType;

/**
 * Class WC_Product_CSV_Exporter_Test
 */
class WC_Product_CSV_Exporter_Test extends \WC_Unit_Test_Case {

	/**
	 * Product IDs.
	 *
	 * @var array
	 */
	public $product_ids = array();

	/**
	 * Load up the exporter classes since they aren't loaded by default.
	 */
	public function setUp(): void {
		parent::setUp();

		$bootstrap = \WC_Unit_Tests_Bootstrap::instance();
		require_once $bootstrap->plugin_dir . '/includes/export/class-wc-product-csv-exporter.php';
	}

	/**
	 * Helper to set product export query args.
	 *
	 * @param array $args Query args.
	 * @return array
	 */
	public function set_export_product_query_args( $args ) {
		$args['include'] = $this->product_ids;
		return $args;
	}

	/**
	 * Get prepared export row data via reflection.
	 *
	 * @param WC_Product_CSV_Exporter $exporter Exporter instance.
	 * @return array
	 */
	private function get_exported_data( WC_Product_CSV_Exporter $exporter ): array {
		$reflected_exporter = new ReflectionClass( WC_Product_CSV_Exporter::class );
		$get_data_to_export = $reflected_exporter->getMethod( 'get_data_to_export' );
		$get_data_to_export->setAccessible( true );

		return $get_data_to_export->invoke( $exporter );
	}

	/**
	 * Create a variable product assigned to a product category.
	 *
	 * @param string $category_name Category name.
	 * @return array{product: WC_Product_Variable, category_slug: string, category_id: int}
	 */
	private function create_categorized_variation_product( string $category_name = 'Export Test Category' ): array {
		$term = wp_insert_term( $category_name, 'product_cat' );
		$this->assertIsArray( $term, 'Failed to create product category for export test.' );

		$product = WC_Helper_Product::create_variation_product();
		$product->set_category_ids( array( $term['term_id'] ) );
		$product->save();

		$category = get_term( $term['term_id'], 'product_cat' );

		return array(
			'product'       => $product,
			'category_slug' => $category->slug,
			'category_id'   => (int) $category->term_id,
		);
	}

	/**
	 * @testdox CSV exports include the MPN header and saved product or variation value.
	 * @testWith ["simple"]
	 *           ["variation"]
	 *
	 * @param string $type Product type.
	 */
	public function test_mpn_csv_export( string $type ): void {
		$class   = WC_Product_Factory::get_product_classname( 0, $type );
		$product = new $class();
		$product->set_name( 'MPN test product' );
		$product->set_status( ProductStatus::PUBLISH );
		$product->set_regular_price( '10' );
		if ( ProductType::VARIATION === $type ) {
			$parent = new WC_Product_Variable();
			$parent->save();
			$product->set_parent_id( $parent->get_id() );
		}
		$product->set_mpn( 'PART-CSV' );
		$product->save();

		$csv  = $this->export_mpn_csv( $product );
		$rows = array_map( 'str_getcsv', explode( "\n", trim( $csv ) ) );

		$this->assertSame( array( 'ID', 'MPN' ), $rows[0] );
		$this->assertSame( array( (string) $product->get_id(), 'PART-CSV' ), $rows[1] );
	}

	/**
	 * Export the ID and MPN columns for a single product or variation.
	 *
	 * @param WC_Product $product Product to export.
	 * @return string
	 */
	private function export_mpn_csv( WC_Product $product ): string {
		$sut = new WC_Product_CSV_Exporter();
		$sut->set_product_ids_to_export( array( $product->get_id() ) );
		$sut->set_column_names(
			array(
				'id'  => 'ID',
				'mpn' => 'MPN',
			)
		);
		$sut->set_columns_to_export( array( 'id', 'mpn' ) );
		add_filter(
			'woocommerce_product_export_product_query_args',
			static function ( $args ) use ( $product ) {
				$args['type'] = $product->get_type();
				return $args;
			}
		);
		$sut->prepare_data_to_export();

		$headers = new ReflectionMethod( $sut, 'export_column_headers' );
		$headers->setAccessible( true );
		$data = new ReflectionMethod( $sut, 'get_csv_data' );
		$data->setAccessible( true );

		return $headers->invoke( $sut ) . $data->invoke( $sut );
	}

	/**
	 * Write the current page the way file generation does, so the completion percentage includes its rows.
	 *
	 * @param WC_Product_CSV_Exporter $exporter Exporter instance.
	 */
	private function export_current_page( WC_Product_CSV_Exporter $exporter ): void {
		$exporter->prepare_data_to_export();

		$export_rows = ( new ReflectionClass( WC_Product_CSV_Exporter::class ) )->getMethod( 'export_rows' );
		$export_rows->setAccessible( true );
		$export_rows->invoke( $exporter );
	}

	/**
	 * @testdox Image alt text exports in the order of the Images column, separated by |, with a | inside text escaped.
	 */
	public function test_get_column_value_image_alt_text(): void {
		$image_ids = array();
		foreach ( array( 'front', 'back', 'side' ) as $name ) {
			$image_ids[ $name ] = wp_insert_attachment(
				array(
					'post_title'     => $name,
					'post_mime_type' => 'image/jpeg',
					'post_status'    => 'inherit',
				)
			);
			update_post_meta( $image_ids[ $name ], '_wp_attached_file', "2026/12/{$name}.jpg" );
		}
		update_post_meta( $image_ids['front'], '_wp_attachment_image_alt', 'Red shirt, "front" view' );
		update_post_meta( $image_ids['side'], '_wp_attachment_image_alt', 'Side | folded' );
		$missing_id = wp_insert_attachment( array( 'post_mime_type' => 'image/jpeg' ) );

		$product = WC_Helper_Product::create_simple_product();
		$product->set_image_id( $image_ids['front'] );
		$product->set_gallery_image_ids( array( $missing_id, $image_ids['back'], $image_ids['side'] ) );
		$product->save();

		$exporter = new WC_Product_CSV_Exporter();
		$method   = new ReflectionMethod( $exporter, 'get_column_value_image_alt_text' );
		$method->setAccessible( true );

		$this->assertSame( 'Red shirt, "front" view |  | Side \| folded', $method->invoke( $exporter, $product ), 'Alt texts should follow the images the Images column lists, skipping an image without a file.' );

		$exporter->set_columns_to_export( array( 'sku', 'image_alt_text' ) );
		$this->assertSame( '', $method->invoke( $exporter, $product ), 'Without the Images column, the alt text could not be matched to images on import.' );
		$exporter->set_columns_to_export( array() );

		add_filter( 'woocommerce_product_export_product_column_images', fn() => 'https://cdn.example/side.jpg' );
		$this->assertSame( '', $method->invoke( $exporter, $product ), 'When an extension rewrites the Images column, alt text could not be matched to its images.' );
		remove_all_filters( 'woocommerce_product_export_product_column_images' );

		$without_images = static fn( array $columns ): array => array_diff_key( $columns, array( 'images' => true ) );
		add_filter( 'woocommerce_product_export_column_names', $without_images );
		$this->assertSame( '', $method->invoke( $exporter, $product ), 'When an extension removes the Images column, alt text could not be matched to images on import.' );
		remove_filter( 'woocommerce_product_export_column_names', $without_images );

		$exporter->set_column_names( $without_images( $exporter->get_default_column_names() ) );
		$this->assertSame( '', $method->invoke( $exporter, $product ), 'Column names set without Images should leave alt text out too.' );
		$exporter->set_column_names( $exporter->get_default_column_names() );

		delete_post_meta( $image_ids['front'], '_wp_attachment_image_alt' );
		delete_post_meta( $image_ids['side'], '_wp_attachment_image_alt' );
		$this->assertSame( '', $method->invoke( $exporter, $product ), 'Images without alt text should export an empty cell.' );
	}

	/**
	 * @testdox variations should use draft status from parent product
	 */
	public function test_get_column_value_published() {
		$product = new WC_Product_Variable();
		$product->set_status( ProductStatus::DRAFT );
		// Create variations after setting the parent status so cached variations also see the draft parent.
		$product = WC_Helper_Product::create_variation_product( $product );

		$this->product_ids = array_merge( array( $product->get_id() ), $product->get_children( 'edit' ) );

		add_filter( 'woocommerce_product_export_product_query_args', array( $this, 'set_export_product_query_args' ) );

		$exporter = new WC_Product_CSV_Exporter();
		$exporter->prepare_data_to_export();
		$data = $this->get_exported_data( $exporter );

		foreach ( $data as $row ) {
			$this->assertEquals( -1, $row['published'] );
		}
	}

	/**
	 * @testdox pending review products should export with a distinct published value.
	 */
	public function test_get_column_value_published_for_pending_product() {
		$product = new WC_Product_Simple();
		$product->set_status( ProductStatus::PENDING );
		$product->save();

		$this->product_ids = array( $product->get_id() );

		add_filter( 'woocommerce_product_export_product_query_args', array( $this, 'set_export_product_query_args' ) );

		$exporter = new WC_Product_CSV_Exporter();
		$exporter->prepare_data_to_export();
		$data = $this->get_exported_data( $exporter );

		$this->assertNotEmpty( $data, 'Pending review product should be included in the export.' );
		foreach ( $data as $row ) {
			$this->assertEquals( 2, $row['published'], 'Pending review products should not export as draft (-1).' );
		}
	}

	/**
	 * @testdox exporting variable products with a category filter should not auto-include variations.
	 *
	 * See: https://github.com/woocommerce/woocommerce/issues/53155
	 */
	public function test_category_export_with_variable_type_excludes_variations(): void {
		$fixture = $this->create_categorized_variation_product();
		$product = $fixture['product'];

		$exporter = new WC_Product_CSV_Exporter();
		$exporter->set_product_types_to_export( array( ProductType::VARIABLE ) );
		$exporter->set_product_category_to_export( array( $fixture['category_slug'] ) );
		$exporter->prepare_data_to_export();

		$exported_ids = wp_list_pluck( $this->get_exported_data( $exporter ), 'id' );

		$this->assertContains(
			$product->get_id(),
			$exported_ids,
			'Variable parent should be included when exporting variable products by category.'
		);
		$this->assertCount(
			1,
			$exported_ids,
			'Only the variable parent should be exported when variation is excluded from the type filter.'
		);
		foreach ( $product->get_children( 'edit' ) as $variation_id ) {
			$this->assertNotContains(
				$variation_id,
				$exported_ids,
				'Variations should not be auto-included when the type filter is variable only.'
			);
		}
	}

	/**
	 * @testdox Category export includes variable products and their variations without changing the completion percentage.
	 */
	public function test_appended_variations_do_not_change_category_export_completion(): void {
		$first  = $this->create_categorized_variation_product( 'Export Paged Progress Category' );
		$second = WC_Helper_Product::create_variation_product();
		$second->set_category_ids( array( $first['category_id'] ) );
		$second->save();
		$this->create_categorized_variation_product( 'Export Other Progress Category' );

		$products    = array(
			1 => $first['product'],
			2 => $second,
		);
		$percentages = array(
			1 => 50,
			2 => 100,
		);

		foreach ( $products as $page => $product ) {
			$exporter = new WC_Product_CSV_Exporter();
			$exporter->set_limit( 1 );
			$exporter->set_page( $page );
			$exporter->set_product_types_to_export( array( ProductType::VARIABLE, ProductType::VARIATION ) );
			$exporter->set_product_category_to_export( array( $first['category_slug'] ) );
			$this->export_current_page( $exporter );

			$exported_ids = array_map( 'intval', wp_list_pluck( $this->get_exported_data( $exporter ), 'id' ) );
			$expected_ids = array_map(
				'intval',
				array_merge(
					array( $product->get_id() ),
					$product->get_children( 'edit' )
				)
			);
			sort( $exported_ids );
			sort( $expected_ids );

			$this->assertGreaterThan( $exporter->get_limit(), count( $exported_ids ), 'The page should include the parent and its appended variations.' );
			$this->assertSame( $expected_ids, $exported_ids, 'The page should include that variable product and its variations, and exclude the other category.' );
			$this->assertSame( $percentages[ $page ], $exporter->get_percent_complete() );
		}
	}

	/**
	 * @testdox Selected product IDs restrict the export to those products and their variations.
	 */
	public function test_selected_product_ids_restrict_export_rows(): void {
		$simple_product_ids = array();
		$variable_product   = new WC_Product_Variable();

		try {
			$simple_product       = WC_Helper_Product::create_simple_product();
			$simple_product_ids[] = $simple_product->get_id();

			WC_Helper_Product::create_variation_product( $variable_product );
			$variation_ids = $variable_product->get_children( 'edit' );

			$unrelated_product    = WC_Helper_Product::create_simple_product();
			$simple_product_ids[] = $unrelated_product->get_id();

			$exporter = new WC_Product_CSV_Exporter();
			$exporter->set_product_ids_to_export( array( $simple_product->get_id(), $variable_product->get_id() ) );
			$exporter->prepare_data_to_export();

			$exported_ids = array_map( 'intval', wp_list_pluck( $this->get_exported_data( $exporter ), 'id' ) );
			$expected_ids = array_merge(
				array( $simple_product->get_id(), $variable_product->get_id() ),
				$variation_ids
			);
			sort( $exported_ids );
			sort( $expected_ids );

			$this->assertSame( $expected_ids, $exported_ids );
			$this->assertCount( count( $expected_ids ), $exported_ids );
			$this->assertNotContains( $unrelated_product->get_id(), $exported_ids );
		} finally {
			if ( $variable_product->get_id() ) {
				$variation_ids = (array) wc_get_products(
					array(
						'parent' => $variable_product->get_id(),
						'type'   => ProductType::VARIATION,
						'return' => 'ids',
						'limit'  => -1,
					)
				);
				foreach ( $variation_ids as $variation_id ) {
					WC_Helper_Product::delete_product( $variation_id );
				}
				WC_Helper_Product::delete_product( $variable_product->get_id() );
			}

			foreach ( array_reverse( $simple_product_ids ) as $product_id ) {
				WC_Helper_Product::delete_product( $product_id );
			}
		}
	}

	/**
	 * @testdox CSV data is written with an append-only fopen mode so write-only stream wrappers are supported.
	 */
	public function test_write_csv_data_uses_append_only_fopen_mode(): void {
		$exporter = new WC_Product_CSV_Exporter();
		$exporter->set_filename( 'wc-csv-exporter-fopen-mode-test' );

		// Creates the file so write_csv_data() gets past its writability check.
		$exporter->get_file();

		$captured_mode = null;
		$capture_mode  = function ( $fopen_mode ) use ( &$captured_mode ) {
			$captured_mode = $fopen_mode;
			return $fopen_mode;
		};

		add_filter( 'woocommerce_csv_exporter_fopen_mode', $capture_mode );

		$reflected_exporter = new ReflectionClass( WC_Product_CSV_Exporter::class );
		$write_csv_data     = $reflected_exporter->getMethod( 'write_csv_data' );
		$write_csv_data->setAccessible( true );
		$get_file_path = $reflected_exporter->getMethod( 'get_file_path' );
		$get_file_path->setAccessible( true );
		$get_headers_row_file_path = $reflected_exporter->getMethod( 'get_headers_row_file_path' );
		$get_headers_row_file_path->setAccessible( true );

		try {
			$write_csv_data->invoke( $exporter, "sku,name\n" );

			$this->assertSame( 'a', $captured_mode, 'The default fopen mode must be append-only; "a+" is rejected by stream wrappers that cannot seek.' );
			$this->assertStringContainsString( "sku,name\n", $exporter->get_file(), 'Data passed to write_csv_data() should reach the export file.' );
		} finally {
			remove_filter( 'woocommerce_csv_exporter_fopen_mode', $capture_mode );

			foreach ( array( $get_file_path->invoke( $exporter ), $get_headers_row_file_path->invoke( $exporter ) ) as $path ) {
				if ( file_exists( $path ) ) {
					wp_delete_file( $path );
				}
			}
		}
	}

	/**
	 * @testdox Writing CSV data reports whether the data reached the export file.
	 */
	public function test_write_csv_data_reports_whether_the_data_was_written(): void {
		$exporter = new WC_Product_CSV_Exporter();
		$exporter->set_filename( 'wc-csv-exporter-failed-write-test' );
		$exporter->get_file();

		$reflected_exporter = new ReflectionClass( WC_Product_CSV_Exporter::class );
		$write_csv_data     = $reflected_exporter->getMethod( 'write_csv_data' );
		$write_csv_data->setAccessible( true );
		$get_file_path = $reflected_exporter->getMethod( 'get_file_path' );
		$get_file_path->setAccessible( true );

		$read_only_mode = static function () {
			return 'r';
		};

		try {
			$this->assertTrue( $write_csv_data->invoke( $exporter, "sku,name\n" ) );

			// fwrite() fails on a read-only handle, and raises a notice.
			add_filter( 'woocommerce_csv_exporter_fopen_mode', $read_only_mode );
			set_error_handler( '__return_true', E_NOTICE ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Keeps the notice from failing the test.

			try {
				$written = $write_csv_data->invoke( $exporter, "sku,name\n" );
			} finally {
				restore_error_handler();
			}

			$this->assertFalse( $written, 'A failed write must be reported, so a caller can stop instead of serving an incomplete file.' );
		} finally {
			remove_filter( 'woocommerce_csv_exporter_fopen_mode', $read_only_mode );
			wp_delete_file( $get_file_path->invoke( $exporter ) );
		}
	}

	/**
	 * @testdox Exporting a product loaded before its global attribute is deleted leaves the value empty without a warning.
	 */
	public function test_export_row_for_product_loaded_before_its_global_attribute_is_deleted(): void {
		$attribute = WC_Helper_Product::create_product_attribute_object( 'Stale Finish', array( 'Matte' ) );
		$product   = new WC_Product_Simple();
		$product->set_attributes( array( $attribute ) );
		$product->save();
		$product = wc_get_product( $product->get_id() );

		wc_delete_attribute( $attribute->get_id() );

		$exporter          = new WC_Product_CSV_Exporter();
		$generate_row_data = ( new ReflectionClass( WC_Product_CSV_Exporter::class ) )->getMethod( 'generate_row_data' );
		$generate_row_data->setAccessible( true );
		$warnings = array();
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Capturing the warning is the assertion; PHPUnit would otherwise convert it to an exception.
		set_error_handler(
			static function ( int $errno, string $errstr ) use ( &$warnings ): bool {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting -- Reads the level only, to skip warnings silenced with @.
				if ( error_reporting() & $errno ) {
					$warnings[] = $errstr;
				}
				return true;
			}
		);
		try {
			$row = $generate_row_data->invoke( $exporter, $product );
		} finally {
			restore_error_handler();
		}

		$this->assertSame( array(), $warnings, 'Exporting the product should not raise warnings.' );
		$this->assertSame( '', $row['attributes:value1'] );
		$this->assertSame( 1, $row['attributes:taxonomy1'] );
	}

	/**
	 * @testdox Customs CSV exports use translated labels and only a variation's own overrides.
	 */
	public function test_customs_export_uses_labels_and_variation_overrides(): void {
		$parent = WC_Helper_Product::create_variation_product();
		$parent->set_props(
			array(
				'customs_commodity_code'    => '010121',
				'customs_country_of_origin' => 'RO',
				'customs_description'       => 'Cotton shirt',
			)
		);
		$parent->save();
		$children  = $parent->get_children();
		$variation = wc_get_product( $children[0] );
		$variation->set_customs_country_of_origin( 'US' );
		$variation->save();

		$sut = new WC_Product_CSV_Exporter();
		$sut->set_product_ids_to_export( array( $parent->get_id() ) );
		$sut->set_columns_to_export( array( 'id', 'type', 'name', 'customs_commodity_code', 'customs_country_of_origin', 'customs_description' ) );
		$sut->prepare_data_to_export();
		$rows    = array_column( $this->get_exported_data( $sut ), null, 'id' );
		$columns = $sut->get_default_column_names();

		$this->assertSame( 'Commodity code (HS code)', $columns['customs_commodity_code'], 'The commodity CSV header should use the translated label.' );
		$this->assertSame( 'Country of origin', $columns['customs_country_of_origin'], 'The origin CSV header should use the translated label.' );
		$this->assertSame( 'Customs description', $columns['customs_description'], 'The description CSV header should use the translated label.' );
		$this->assertSame( '010121', $rows[ $parent->get_id() ]['customs_commodity_code'], 'Export must retain leading zeros.' );
		$this->assertNull( $rows[ $variation->get_id() ]['customs_commodity_code'], 'An inherited commodity code must export as an empty override.' );
		$this->assertSame( 'US', $rows[ $variation->get_id() ]['customs_country_of_origin'], 'A variation origin override should export its own value.' );
		$this->assertNull( $rows[ $variation->get_id() ]['customs_description'], 'An inherited description must export as an empty override.' );
	}

	/**
	 * @testdox Exporting a variation, whose attributes are strings, raises no deprecation.
	 */
	public function test_variation_export_raises_no_deprecation(): void {
		$product   = WC_Helper_Product::create_variation_product();
		$variation = wc_get_product( $product->get_children()[0] );

		$generate_row_data = new ReflectionMethod( WC_Product_CSV_Exporter::class, 'generate_row_data' );
		$generate_row_data->setAccessible( true );

		$deprecations = array();
		// The test bootstrap hides deprecations, and PHP 8.6 deprecates is_a() with a string unless $allow_string is true.
		set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
			static function ( int $severity, string $message ) use ( &$deprecations ): bool {
				unset( $severity ); // Avoid parameter not used PHPCS errors.
				$deprecations[] = $message;
				return true;
			},
			E_DEPRECATED
		);

		try {
			$row = $generate_row_data->invoke( new WC_Product_CSV_Exporter(), $variation );
		} finally {
			restore_error_handler();
		}

		$this->assertSame( 'small', $row['attributes:value1'] );
		$this->assertSame( array(), $deprecations );
	}

	/**
	 * @testdox Setting a delimiter of $input writes the CSV with $expected.
	 * @testWith [";", ";"]
	 *           ["|", "|"]
	 *           ["0", "0"]
	 *           [" ", " "]
	 *           ["<", "<"]
	 *           ["\t", ","]
	 *           ["\n", ","]
	 *           ["", ","]
	 *           ["||", ","]
	 *           ["\"", ","]
	 *           ["€", ","]
	 *           [["a"], ","]
	 *
	 * @param mixed  $input    Delimiter passed to the exporter.
	 * @param string $expected Delimiter the exported header row should use.
	 */
	public function test_set_delimiter_is_used_in_the_exported_csv( $input, string $expected ): void {
		$exporter = new WC_Product_CSV_Exporter();
		$exporter->set_column_names(
			array(
				'id'  => 'ID',
				'sku' => 'SKU',
			)
		);
		$exporter->set_columns_to_export( array( 'id', 'sku' ) );
		$exporter->set_delimiter( $input );

		$export_column_headers = new ReflectionMethod( WC_Product_CSV_Exporter::class, 'export_column_headers' );
		$export_column_headers->setAccessible( true );

		$this->assertSame( "ID{$expected}SKU", trim( $export_column_headers->invoke( $exporter ) ) );
	}

	/**
	 * @testdox The export delimiter filter still overrides the delimiter that was set.
	 */
	public function test_delimiter_filter_overrides_set_delimiter(): void {
		add_filter(
			'woocommerce_product_export_delimiter',
			static function (): string {
				return '|';
			}
		);

		$exporter = new WC_Product_CSV_Exporter();
		$exporter->set_delimiter( ';' );

		$this->assertSame( '|', $exporter->get_delimiter() );
	}
}
