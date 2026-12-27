<?php
/**
 * Unit tests for the WC_Product_CSV_Importer_Test class.
 *
 * @package WooCommerce\Tests\Importer.
 */

declare( strict_types=1 );

use Automattic\WooCommerce\Enums\ProductStatus;
use Automattic\WooCommerce\Enums\ProductType;

/**
 * Class WC_Product_CSV_Importer_Test
 */
class WC_Product_CSV_Importer_Test extends \WC_Unit_Test_Case {

	/**
	 * Load up the importer classes since they aren't loaded by default.
	 */
	public function setUp(): void {
		parent::setUp();

		$bootstrap = \WC_Unit_Tests_Bootstrap::instance();
		require_once $bootstrap->plugin_dir . '/includes/import/class-wc-product-csv-importer.php';
		require_once $bootstrap->plugin_dir . '/includes/admin/importers/class-wc-product-csv-importer-controller.php';
	}

	/**
	 * @testdox An update import resolves relationship SKUs saved by earlier rows in the same import.
	 * @testWith [-1]
	 *           [1]
	 *
	 * @param int $batch_size Rows per request, or -1 to read the entire file.
	 */
	public function test_import_updates_skus_and_relationships_together( int $batch_size ): void {
		$parent = new WC_Product_Variable();
		$parent->set_sku( 'parent-before-import' );
		$parent->save();
		$variation = new WC_Product_Variation();
		$variation->set_sku( 'variation-before-import' );
		$variation->set_parent_id( $parent->get_id() );
		$variation->save();
		$linked = WC_Helper_Product::create_simple_product();
		$group  = new WC_Product_Grouped();
		$group->save();

		$csv = "id,type,sku,parent_id,grouped_products,upsell_ids,cross_sell_ids\n"
			. "{$parent->get_id()},variable,parent-after-import,,,,\n"
			. "{$variation->get_id()},variation,variation-after-import,parent-after-import,,,\n"
			. "{$linked->get_id()},simple,linked-after-import,,,,\n"
			. "{$group->get_id()},grouped,group-after-import,,linked-after-import,\"parent-after-import,id:{$linked->get_id()}\",linked-after-import\n";

		add_filter(
			'woocommerce_product_importer_parsed_data',
			static function ( $row ) {
				if ( isset( $row['upsell_ids'] ) ) {
					$row['upsell_ids'] = array_values( array_map( 'absint', $row['upsell_ids'] ) );
				}
				return $row;
			}
		);

		$result = $this->import_relationship_updates( $csv, $batch_size );

		$this->assertEmpty( $result['failed'], wp_json_encode( $result['failed'] ) );
		$this->assertSame( array( $parent->get_id(), $variation->get_id(), $linked->get_id(), $group->get_id() ), $result['updated'] );
		$this->assertSame( 'parent-after-import', wc_get_product( $parent->get_id() )->get_sku() );
		$updated_variation = wc_get_product( $variation->get_id() );
		$this->assertSame( 'variation-after-import', $updated_variation->get_sku() );
		$this->assertSame( $parent->get_id(), $updated_variation->get_parent_id() );
		$updated_group = wc_get_product( $group->get_id() );
		$this->assertSame( array( $linked->get_id() ), $updated_group->get_children() );
		$this->assertSame( array( $parent->get_id(), $linked->get_id() ), $updated_group->get_upsell_ids() );
		$this->assertSame( array( $linked->get_id() ), $updated_group->get_cross_sell_ids() );
	}

	/**
	 * @testdox An update skips an unresolved relationship field and saves the rest of the row.
	 * @testWith ["grouped_products", "children", "Grouped products"]
	 *           ["upsell_ids", "upsell_ids", "Upsells"]
	 *           ["cross_sell_ids", "cross_sell_ids", "Cross-sells"]
	 *
	 * @param string $column   Mapped CSV column.
	 * @param string $property Product property written by that column.
	 * @param string $label    Column label shown in the warning.
	 */
	public function test_import_preserves_relationships_when_linked_sku_is_unresolved( string $column, string $property, string $label ): void {
		$original    = WC_Helper_Product::create_simple_product();
		$replacement = WC_Helper_Product::create_simple_product();
		$group       = new WC_Product_Grouped();
		$group->set_props( array( $property => array( $original->get_id() ) ) );
		$group->save();

		$csv    = "id,sku,{$column}\n"
			. "{$group->get_id()},group-after-import,\"id:{$replacement->get_id()},later-sku\"\n"
			. "{$replacement->get_id()},later-sku,\n";
		$result = $this->import_relationship_updates( $csv );

		$this->assertEmpty( $result['failed'] );
		$this->assertSame( array( $group->get_id(), $replacement->get_id() ), $result['updated'] );
		$this->assertCount( 1, $result['warnings'] );
		$this->assertStringContainsString( $label, $result['warnings'][0]->get_error_message() );
		$this->assertStringContainsString( 'later-sku', $result['warnings'][0]->get_error_message() );
		$this->assertSame( $replacement->get_id(), wc_get_product_id_by_sku( 'later-sku' ), 'An unresolved link must not take the SKU from the later row.' );
		$updated_group = wc_get_product( $group->get_id() );
		$this->assertInstanceOf( WC_Product_Grouped::class, $updated_group );
		$this->assertSame( array( $original->get_id() ), $updated_group->{ 'get_' . $property }() );
		$this->assertSame( 'group-after-import', $updated_group->get_sku() );
	}

	/**
	 * @testdox An update saves a new price and keeps an existing upsell when its SKU is in the trash.
	 */
	public function test_import_updates_price_with_trashed_upsell_sku(): void {
		$upsell = WC_Helper_Product::create_simple_product( true, array( 'sku' => 'trashed-upsell' ) );
		$source = WC_Helper_Product::create_simple_product(
			true,
			array(
				'regular_price' => '10',
				'upsell_ids'    => array( $upsell->get_id() ),
			)
		);
		wp_trash_post( $upsell->get_id() );
		$this->assertSame( ProductStatus::TRASH, get_post_status( $upsell->get_id() ) );

		$cross_sell = WC_Helper_Product::create_simple_product();
		$result     = $this->import_relationship_updates( "id,regular_price,upsell_ids,cross_sell_ids\n{$source->get_id()},20,trashed-upsell,id:{$cross_sell->get_id()}\n" );

		$this->assertSame( array( $source->get_id() ), $result['updated'] );
		$this->assertEmpty( $result['failed'] );
		$this->assertCount( 1, $result['warnings'] );
		$this->assertStringContainsString( 'trashed-upsell', $result['warnings'][0]->get_error_message() );
		$this->assertSame( 0, wc_get_product_id_by_sku( 'trashed-upsell' ), 'The import must not create a placeholder for the trashed SKU.' );
		$updated_source = wc_get_product( $source->get_id() );
		$this->assertInstanceOf( WC_Product_Simple::class, $updated_source );
		$this->assertSame( array( $upsell->get_id() ), $updated_source->get_upsell_ids() );
		$this->assertSame( array( $cross_sell->get_id() ), $updated_source->get_cross_sell_ids() );
		$this->assertSame( '20', $updated_source->get_regular_price() );
	}

	/**
	 * @testdox A parsed-data filter can supply a replacement for an unresolved relationship.
	 */
	public function test_import_respects_filtered_relationship(): void {
		$source = WC_Helper_Product::create_simple_product();
		$target = WC_Helper_Product::create_simple_product();
		add_filter(
			'woocommerce_product_importer_parsed_data',
			static function ( $row ) use ( $target ) {
				$row['upsell_ids'] = array( $target->get_id() );
				return $row;
			}
		);

		$result = $this->import_relationship_updates( "id,upsell_ids\n{$source->get_id()},missing-sku\n" );

		$this->assertEmpty( $result['failed'] );
		$this->assertSame( array( $source->get_id() ), $result['updated'] );
		$this->assertSame( array( $target->get_id() ), wc_get_product( $source->get_id() )->get_upsell_ids() );
	}

	/**
	 * Import a fixture using the same file cursor as the AJAX controller.
	 *
	 * @param string $csv        CSV contents with mapped column names.
	 * @param int    $batch_size Rows per request, or -1 for an unlimited batch.
	 * @return array Updated IDs, failed rows, and warnings.
	 */
	private function import_relationship_updates( string $csv, int $batch_size = -1 ): array {
		$file = trailingslashit( get_temp_dir() ) . wp_generate_uuid4() . '.csv';
		file_put_contents( $file, $csv ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write a temporary CSV fixture.

		try {
			$results = array(
				'updated'  => array(),
				'failed'   => array(),
				'warnings' => array(),
			);
			$args    = array(
				'parse'            => true,
				'update_existing'  => true,
				'prevent_timeouts' => false,
				'lines'            => $batch_size,
				'start_pos'        => 0,
			);
			do {
				$sut    = new WC_Product_CSV_Importer( $file, $args );
				$result = $sut->import();
				foreach ( $results as $key => $items ) {
					$results[ $key ] = array_merge( $items, $result[ $key ] ?? array() );
				}
				$this->assertGreaterThan( $args['start_pos'], $sut->get_file_position(), 'Every batch should consume more of the CSV.' );
				$args['start_pos'] = $sut->get_file_position();
			} while ( 100 !== $sut->get_percent_complete() );

			return $results;
		} finally {
			wp_delete_file( $file );
		}
	}

	/**
	 * @testdox CSV imports update MPNs and allow zero and explicit clearing.
	 * @testWith ["simple", "PART-IMPORTED"]
	 *           ["simple", "0"]
	 *           ["simple", ""]
	 *           ["variation", "PART-IMPORTED"]
	 *           ["variation", "0"]
	 *           ["variation", ""]
	 *
	 * @param string $type Product type.
	 * @param string $mpn MPN to import.
	 */
	public function test_mpn_csv_import( string $type, string $mpn ): void {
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
		$product->set_mpn( 'ORIGINAL' );
		$product->save();
		$csv = "ID,MPN\n{$product->get_id()},{$mpn}\n";

		$temporary_file = wp_tempnam( 'mpn' );
		$file           = $temporary_file . '.csv';
		rename( $temporary_file, $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- The importer requires a CSV extension on the temporary fixture.
		try {
			file_put_contents( $file, $csv ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write an isolated temporary CSV fixture.
			$sut    = new WC_Product_CSV_Importer(
				$file,
				array(
					'mapping'         => array(
						'ID'  => 'id',
						'MPN' => 'mpn',
					),
					'update_existing' => true,
					'parse'           => true,
				)
			);
			$result = $sut->import();

			$this->assertSame( array( $product->get_id() ), $result['updated'], wp_json_encode( $result ) );
			$this->assertSame( $mpn, wc_get_product( $product->get_id() )->get_mpn() );
		} finally {
			wp_delete_file( $file );
		}
	}

	/**
	 * @testdox variations need to set the status back to published if parent product is a draft
	 */
	public function test_expand_data_with_draft_variable() {
		$csv_file = __DIR__ . '/sample.csv';
		$raw_data = array(
			array(
				'type'      => ProductType::VARIABLE,
				'published' => -1,
			),
			array(
				'type'      => ProductType::VARIATION,
				'published' => -1,
			),
		);

		$reflected_importer = new ReflectionClass( WC_Product_CSV_Importer::class );
		$expand_data        = $reflected_importer->getMethod( 'expand_data' );
		$expand_data->setAccessible( true );

		$importer  = new WC_Product_CSV_Importer( $csv_file );
		$variable  = $expand_data->invoke(
			$importer,
			array(
				'type'      => array( ProductType::VARIABLE ),
				'published' => -1,
			)
		);
		$variation = $expand_data->invoke(
			$importer,
			array(
				'type'      => array( ProductType::VARIATION ),
				'published' => -1,
			)
		);

		$this->assertEquals( ProductStatus::DRAFT, $variable['status'] );
		$this->assertEquals( ProductStatus::PUBLISH, $variation['status'] );
	}

	/**
	 * @testdox published value of 2 maps to the pending review status on import.
	 */
	public function test_expand_data_maps_published_to_pending() {
		$csv_file = __DIR__ . '/sample.csv';

		$reflected_importer = new ReflectionClass( WC_Product_CSV_Importer::class );
		$expand_data        = $reflected_importer->getMethod( 'expand_data' );
		$expand_data->setAccessible( true );

		$importer = new WC_Product_CSV_Importer( $csv_file );
		$parsed   = $expand_data->invoke(
			$importer,
			array(
				'type'      => array( ProductType::SIMPLE ),
				'published' => 2,
			)
		);

		$this->assertEquals( ProductStatus::PENDING, $parsed['status'] );
	}

	/**
	 * @testdox Test that the importer calculates the percent complete as 99 when it's >= 99.5% through the file.
	 */
	public function test_import_completion_issue_36618_lines_remaining() {
		$csv_file = __DIR__ . '/sample2.csv';
		$args     = array(
			'lines' => 200,
		);

		$importer = new WC_Product_CSV_Importer( $csv_file, $args );

		$this->assertEquals( 99, $importer->get_percent_complete() );
	}

	/**
	 * @testdox Test that the importer calculates the percent complete as 100 when it's at the end of the file.
	 */
	public function test_import_completion_issue_36618_end_of_file() {
		$csv_file = __DIR__ . '/sample2.csv';
		$args     = array(
			'lines' => 201,
		);

		$importer = new WC_Product_CSV_Importer( $csv_file, $args );

		$this->assertEquals( 100, $importer->get_percent_complete() );
	}

	/**
	 * @testdox Resolved original IDs are reused consistently without repeated lookups
	 */
	public function test_original_id_mapping_is_reused_within_an_import() {
		$original_id      = 987654321;
		$importer         = new WC_Product_CSV_Importer( __DIR__ . '/sample.csv' );
		$existing_product = WC_Helper_Product::create_simple_product();
		$query_count      = 0;
		$count_query      = static function ( $query ) use ( &$query_count ) {
			if ( false !== strpos( $query, 'SELECT post_id' ) && false !== strpos( $query, "meta_key = '_original_id'" ) ) {
				++$query_count;
			}

			return $query;
		};

		$referenced_product_id = 0;

		add_filter( 'query', $count_query );

		try {
			$referenced_product_id = $importer->parse_relative_field( 'id:' . $original_id );
			$row_product_id        = $importer->parse_id_field( (string) $original_id );
			$duplicate_product_id  = $importer->parse_id_field( (string) $original_id );

			$first_existing_product_id = $importer->parse_relative_field( 'id:' . $existing_product->get_id() );
			$next_existing_product_id  = $importer->parse_relative_field( 'id:' . $existing_product->get_id() );

			$this->assertGreaterThan( 0, $referenced_product_id );
			$this->assertSame( $referenced_product_id, $row_product_id );
			$this->assertSame( $referenced_product_id, $duplicate_product_id );
			$this->assertSame( $existing_product->get_id(), $first_existing_product_id );
			$this->assertSame( $existing_product->get_id(), $next_existing_product_id );
			$this->assertSame( 3, $query_count, 'Only mappings backed by _original_id meta are cached; references to existing products still query.' );
		} finally {
			remove_filter( 'query', $count_query );
			WC_Helper_Product::delete_product( $existing_product->get_id() );
			if ( $referenced_product_id ) {
				WC_Helper_Product::delete_product( $referenced_product_id );
			}
		}
	}

	/**
	 * @testdox A reference to an existing product does not map a later row with the same ID onto that product
	 */
	public function test_reference_to_existing_product_does_not_map_later_row_with_same_id() {
		$existing_product = WC_Helper_Product::create_simple_product();
		$existing_id      = $existing_product->get_id();
		$importer         = new WC_Product_CSV_Importer( __DIR__ . '/sample.csv', array( 'update_existing' => false ) );
		$placeholder_id   = 0;

		try {
			$this->assertSame( $existing_id, $importer->parse_relative_field( 'id:' . $existing_id ) );

			$placeholder_id = $importer->parse_id_field( (string) $existing_id );
			$placeholder    = wc_get_product( $placeholder_id );

			$this->assertNotSame( $existing_id, $placeholder_id );
			$this->assertSame( 'importing', $placeholder->get_status() );
			$this->assertEquals( $existing_id, $placeholder->get_meta( '_original_id' ) );
			$this->assertSame( $placeholder_id, $importer->parse_relative_field( 'id:' . $existing_id ) );
		} finally {
			WC_Helper_Product::delete_product( $existing_id );
			if ( $placeholder_id ) {
				WC_Helper_Product::delete_product( $placeholder_id );
			}
		}
	}

	/**
	 * @testdox An original-ID lookup that initially misses can resolve a mapping created later in the import
	 */
	public function test_original_id_lookup_does_not_cache_misses() {
		$original_id = 987654322;
		$importer    = new WC_Product_CSV_Importer(
			__DIR__ . '/sample.csv',
			array( 'update_existing' => true )
		);

		$this->assertSame( $original_id, $importer->parse_relative_field( 'id:' . $original_id ) );

		$product = WC_Helper_Product::create_simple_product();
		$product->add_meta_data( '_original_id', $original_id, true );
		$product->save();

		try {
			$this->assertSame( $product->get_id(), $importer->parse_id_field( (string) $original_id ) );
		} finally {
			WC_Helper_Product::delete_product( $product->get_id() );
		}
	}

	/**
	 * @testdox Test that the importer skips updating products with the same SKU.
	 */
	public function test_import_skipping_existing_product_sku_46505() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_sku( '46505-sku' );
		$product->save();

		$csv_file = __DIR__ . '/import-skipping-existing-products-46505-data.csv';
		$args     = array(
			'parse'   => true,
			'mapping' => array(
				'ID'  => 'id',
				'SKU' => 'sku',
			),
		);
		$importer = new WC_Product_CSV_Importer( $csv_file, $args );
		$data     = $importer->import();
		WC_Helper_Product::delete_product( $product->get_id() );
		$this->assertEmpty( $data['updated'], 'Expected 0 updated products, got ' . count( $data['updated'] ) );
		$this->assertEmpty( $data['imported'], 'Expected 0 imported products, got ' . count( $data['imported'] ) );
		$this->assertEmpty( $data['failed'], 'Expected 0 failed products, got ' . count( $data['failed'] ) );
		$this->assertEquals( 1, count( $data['skipped'] ), 'Expected 1 skipped product, got ' . count( $data['skipped'] ) );

		$error = $data['skipped'][0];
		$this->assertInstanceOf( WP_Error::class, $error );
		$this->assertEquals( 'A product with this SKU already exists.', $error->get_error_message() );
	}

	/**
	 * @testdox Existing products and variations can be updated by Global Unique ID when no ID or SKU is provided.
	 */
	public function test_import_updates_existing_products_by_global_unique_id() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_name( 'Original product name' );
		$product->set_global_unique_id( '1234567890123' );
		$product->save();

		$parent        = WC_Helper_Product::create_variation_product();
		$variation_ids = $parent->get_children();
		$variation     = wc_get_product( reset( $variation_ids ) );
		$variation->set_name( 'Original variation name' );
		$variation->set_regular_price( '10' );
		$variation->set_global_unique_id( '9781234567890' );
		$variation->save();

		$csv_file = trailingslashit( get_temp_dir() ) . 'import-products-by-global-unique-id.csv';
		file_put_contents( $csv_file, "Type,GTIN,Name,Regular price\nsimple,123 456 789 0123,Updated product name,15\nvariation,978 123 456 7890,Updated variation name,25\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture written to the temp dir.

		$importer = new WC_Product_CSV_Importer(
			$csv_file,
			array(
				'parse'           => true,
				'update_existing' => true,
				'mapping'         => array(
					'Type'          => 'type',
					'GTIN'          => 'global_unique_id',
					'Name'          => 'name',
					'Regular price' => 'regular_price',
				),
			)
		);
		$data     = $importer->import();

		wp_delete_file( $csv_file );

		$this->assertSame( array( $product->get_id(), $variation->get_id() ), $data['updated'] );
		$this->assertEmpty( $data['imported'] );
		$this->assertEmpty( $data['imported_variations'] );
		$this->assertEmpty( $data['failed'] );
		$this->assertEmpty( $data['skipped'] );
		$this->assertSame( 'Updated product name', wc_get_product( $product->get_id() )->get_name() );
		$this->assertSame( '25', wc_get_product( $variation->get_id() )->get_regular_price() );

		WC_Helper_Product::delete_product( $parent->get_id() );
		WC_Helper_Product::delete_product( $product->get_id() );
	}

	/**
	 * @testdox An unmatched Global Unique ID is skipped when updating existing products.
	 */
	public function test_import_skips_unmatched_global_unique_id_when_updating_existing_products() {
		$csv_file = trailingslashit( get_temp_dir() ) . 'import-unmatched-global-unique-id.csv';
		file_put_contents( $csv_file, "GTIN,Name\n3210987654321,Product that should not be created\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture written to the temp dir.

		$importer = new WC_Product_CSV_Importer(
			$csv_file,
			array(
				'parse'           => true,
				'update_existing' => true,
				'mapping'         => array(
					'GTIN' => 'global_unique_id',
					'Name' => 'name',
				),
			)
		);
		$data     = $importer->import();

		wp_delete_file( $csv_file );

		$this->assertEmpty( $data['updated'] );
		$this->assertEmpty( $data['imported'] );
		$this->assertEmpty( $data['imported_variations'] );
		$this->assertEmpty( $data['failed'] );
		$this->assertCount( 1, $data['skipped'] );
		$this->assertSame( 'No matching product exists to update.', $data['skipped'][0]->get_error_message() );
		$this->assertStringContainsString( '3210987654321', $data['skipped'][0]->get_error_data()['row'] );
		$this->assertSame( 0, wc_get_product_id_by_global_unique_id( '3210987654321' ) );
	}

	/**
	 * @testdox A blank Global Unique ID cell creates a product while a matching one updates it when updating existing products.
	 */
	public function test_import_creates_products_with_blank_global_unique_id_when_updating_existing_products() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_name( 'Original product name' );
		$product->set_global_unique_id( '2223334445556' );
		$product->save();

		$csv_file = trailingslashit( get_temp_dir() ) . 'import-blank-global-unique-id.csv';
		file_put_contents( $csv_file, "GTIN,Name\n2223334445556,Updated product name\n,Product without an identifier\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture written to the temp dir.

		$importer = new WC_Product_CSV_Importer(
			$csv_file,
			array(
				'parse'           => true,
				'update_existing' => true,
				'mapping'         => array(
					'GTIN' => 'global_unique_id',
					'Name' => 'name',
				),
			)
		);
		$data     = $importer->import();

		wp_delete_file( $csv_file );

		$this->assertSame( array( $product->get_id() ), $data['updated'] );
		$this->assertCount( 1, $data['imported'] );
		$this->assertEmpty( $data['failed'] );
		$this->assertEmpty( $data['skipped'] );
		$this->assertSame( 'Updated product name', wc_get_product( $product->get_id() )->get_name() );
		$this->assertSame( 'Product without an identifier', wc_get_product( $data['imported'][0] )->get_name() );
		$this->assertSame( '', wc_get_product( $data['imported'][0] )->get_global_unique_id() );

		WC_Helper_Product::delete_product( $data['imported'][0] );
		WC_Helper_Product::delete_product( $product->get_id() );
	}

	/**
	 * @testdox A Global Unique ID that strips to nothing creates a product, like a blank cell, when updating existing products.
	 */
	public function test_import_creates_products_whose_global_unique_id_strips_to_nothing() {
		// "ABC" is saved as a blank Global Unique ID, so the row supplies no match key at all.
		$csv_file = trailingslashit( get_temp_dir() ) . 'import-invalid-global-unique-id.csv';
		file_put_contents( $csv_file, "GTIN,Name\nABC,Product without a usable identifier\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture written to the temp dir.

		$importer = new WC_Product_CSV_Importer(
			$csv_file,
			array(
				'parse'           => true,
				'update_existing' => true,
				'mapping'         => array(
					'GTIN' => 'global_unique_id',
					'Name' => 'name',
				),
			)
		);
		$data     = $importer->import();

		wp_delete_file( $csv_file );

		$this->assertEmpty( $data['updated'] );
		$this->assertCount( 1, $data['imported'] );
		$this->assertEmpty( $data['failed'] );
		$this->assertEmpty( $data['skipped'] );
		$this->assertSame( 'Product without a usable identifier', wc_get_product( $data['imported'][0] )->get_name() );
		$this->assertSame( '', wc_get_product( $data['imported'][0] )->get_global_unique_id() );

		WC_Helper_Product::delete_product( $data['imported'][0] );
	}

	/**
	 * @testdox A Global Unique ID that matches a product of a different type fails the row instead of converting the product.
	 */
	public function test_import_fails_global_unique_id_rows_that_match_a_different_product_type() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_name( 'Original product name' );
		$product->set_global_unique_id( '5556667778889' );
		$product->save();
		$category_ids = wp_set_object_terms( $product->get_id(), 'GTIN category', 'product_cat' );

		$csv_file = trailingslashit( get_temp_dir() ) . 'import-global-unique-id-type-mismatch.csv';
		file_put_contents( $csv_file, "Type,GTIN,Name\nvariation,5556667778889,Updated product name\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture written to the temp dir.

		$importer = new WC_Product_CSV_Importer(
			$csv_file,
			array(
				'parse'           => true,
				'update_existing' => true,
				'mapping'         => array(
					'Type' => 'type',
					'GTIN' => 'global_unique_id',
					'Name' => 'name',
				),
			)
		);
		$data     = $importer->import();

		wp_delete_file( $csv_file );

		$this->assertEmpty( $data['updated'] );
		$this->assertEmpty( $data['imported'] );
		$this->assertEmpty( $data['imported_variations'] );
		$this->assertEmpty( $data['skipped'] );
		$this->assertCount( 1, $data['failed'] );
		$this->assertSame( 'The Global Unique ID matches a product of a different type.', $data['failed'][0]->get_error_message() );
		$this->assertSame( 'product', get_post_type( $product->get_id() ) );
		$this->assertSame( 'Original product name', wc_get_product( $product->get_id() )->get_name() );
		$this->assertSame( $category_ids, wp_get_object_terms( $product->get_id(), 'product_cat', array( 'fields' => 'ids' ) ) );

		WC_Helper_Product::delete_product( $product->get_id() );
	}

	/**
	 * @testdox A new product row whose GTIN belongs to another product fails without creating a product.
	 */
	public function test_import_fails_new_product_rows_with_a_duplicated_global_unique_id() {
		$existing = WC_Helper_Product::create_simple_product();
		$existing->set_global_unique_id( '0012345678905' );
		$existing->save();

		$csv_file = trailingslashit( get_temp_dir() ) . 'import-duplicated-global-unique-id-new.csv';
		file_put_contents( $csv_file, "SKU,\"GTIN, UPC, EAN, or ISBN\",Name\nnew-sku,0012345678905,Copied product\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture written to the temp dir.

		$importer = new WC_Product_CSV_Importer(
			$csv_file,
			array(
				'parse'   => true,
				'mapping' => array(
					'SKU'                     => 'sku',
					'GTIN, UPC, EAN, or ISBN' => 'global_unique_id',
					'Name'                    => 'name',
				),
			)
		);
		$data     = $importer->import();

		wp_delete_file( $csv_file );

		$this->assertEmpty( $data['imported'], 'A row with a duplicated GTIN should not create a product.' );
		$this->assertCount( 1, $data['failed'] );
		$this->assertSame( 'Invalid or duplicated GTIN, UPC, EAN or ISBN.', $data['failed'][0]->get_error_message() );
		$this->assertSame( 0, wc_get_product_id_by_sku( 'new-sku' ), 'No product should be saved for the failed row.' );
		$this->assertSame( $existing->get_id(), wc_get_product_id_by_global_unique_id( '0012345678905' ), 'The GTIN should stay with the original product.' );

		WC_Helper_Product::delete_product( $existing->get_id() );
	}

	/**
	 * @testdox Updating a product with another product's GTIN fails the row and leaves the product unchanged.
	 */
	public function test_import_fails_update_rows_with_a_duplicated_global_unique_id() {
		$owner = WC_Helper_Product::create_simple_product();
		$owner->set_global_unique_id( '0012345678905' );
		$owner->save();

		$target = WC_Helper_Product::create_simple_product();
		$target->set_name( 'Original name' );
		$target->save();

		$csv_file = trailingslashit( get_temp_dir() ) . 'import-duplicated-global-unique-id-update.csv';
		file_put_contents( $csv_file, sprintf( "ID,\"GTIN, UPC, EAN, or ISBN\",Name\n%d,0012345678905,Updated name\n", $target->get_id() ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture written to the temp dir.

		$importer = new WC_Product_CSV_Importer(
			$csv_file,
			array(
				'parse'           => true,
				'update_existing' => true,
				'mapping'         => array(
					'ID'                      => 'id',
					'GTIN, UPC, EAN, or ISBN' => 'global_unique_id',
					'Name'                    => 'name',
				),
			)
		);
		$data     = $importer->import();

		wp_delete_file( $csv_file );

		$this->assertEmpty( $data['updated'] );
		$this->assertCount( 1, $data['failed'] );
		$this->assertSame( 'Invalid or duplicated GTIN, UPC, EAN or ISBN.', $data['failed'][0]->get_error_message() );

		$target = wc_get_product( $target->get_id() );
		$this->assertSame( 'Original name', $target->get_name(), 'Other fields in the failed row should not be saved.' );
		$this->assertSame( '', $target->get_global_unique_id() );
		$this->assertSame( $owner->get_id(), wc_get_product_id_by_global_unique_id( '0012345678905' ) );

		WC_Helper_Product::delete_product( $owner->get_id() );
		WC_Helper_Product::delete_product( $target->get_id() );
	}

	/**
	 * @testdox A Global Unique ID that matches a variable product fails a row whose blank Type defaults to simple.
	 */
	public function test_import_fails_global_unique_id_rows_that_would_change_the_product_type() {
		$product = WC_Helper_Product::create_variation_product();
		$product->set_name( 'Original variable product name' );
		$product->set_global_unique_id( '6667778889990' );
		$product->save();

		$csv_file = trailingslashit( get_temp_dir() ) . 'import-global-unique-id-blank-type.csv';
		file_put_contents( $csv_file, "Type,GTIN,Name\n,6667778889990,Updated product name\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture written to the temp dir.

		$importer = new WC_Product_CSV_Importer(
			$csv_file,
			array(
				'parse'           => true,
				'update_existing' => true,
				'mapping'         => array(
					'Type' => 'type',
					'GTIN' => 'global_unique_id',
					'Name' => 'name',
				),
			)
		);
		$data     = $importer->import();

		wp_delete_file( $csv_file );

		$this->assertEmpty( $data['updated'] );
		$this->assertEmpty( $data['imported'] );
		$this->assertEmpty( $data['skipped'] );
		$this->assertCount( 1, $data['failed'] );
		$this->assertSame( 'The Global Unique ID matches a product of a different type.', $data['failed'][0]->get_error_message() );
		$this->assertSame( ProductType::VARIABLE, WC_Product_Factory::get_product_type( $product->get_id() ) );
		$this->assertSame( 'Original variable product name', wc_get_product( $product->get_id() )->get_name() );

		WC_Helper_Product::delete_product( $product->get_id() );
	}

	/**
	 * @testdox An unmatched SKU is not matched by Global Unique ID when updating existing products.
	 */
	public function test_import_does_not_fall_back_to_global_unique_id_when_the_sku_is_unmatched() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_name( 'Original product name' );
		$product->set_global_unique_id( '4443332221110' );
		$product->save();

		$csv_file = trailingslashit( get_temp_dir() ) . 'import-unmatched-sku-with-global-unique-id.csv';
		file_put_contents( $csv_file, "SKU,GTIN,Name\nNEW-SKU-4443332221110,4443332221110,Updated product name\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture written to the temp dir.

		$importer = new WC_Product_CSV_Importer(
			$csv_file,
			array(
				'parse'           => true,
				'update_existing' => true,
				'mapping'         => array(
					'SKU'  => 'sku',
					'GTIN' => 'global_unique_id',
					'Name' => 'name',
				),
			)
		);
		$data     = $importer->import();

		wp_delete_file( $csv_file );

		$this->assertEmpty( $data['updated'] );
		$this->assertEmpty( $data['imported'] );
		$this->assertEmpty( $data['failed'] );
		$this->assertCount( 1, $data['skipped'] );
		$this->assertSame( 'No matching product exists to update.', $data['skipped'][0]->get_error_message() );
		$this->assertSame( 'Original product name', wc_get_product( $product->get_id() )->get_name() );

		WC_Helper_Product::delete_product( $product->get_id() );
	}

	/**
	 * @testdox Without update existing, an unmatched Global Unique ID creates a product and a match does not update one.
	 */
	public function test_import_does_not_update_by_global_unique_id_when_updates_are_disabled() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_name( 'Original product name' );
		$product->set_global_unique_id( '7654321098765' );
		$product->save();

		$csv_file = trailingslashit( get_temp_dir() ) . 'import-existing-global-unique-id-with-updates-disabled.csv';
		file_put_contents( $csv_file, "GTIN,Name\n7654321098765,Updated product name\n1112223334445,New product name\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture written to the temp dir.

		$importer = new WC_Product_CSV_Importer(
			$csv_file,
			array(
				'parse'   => true,
				'mapping' => array(
					'GTIN' => 'global_unique_id',
					'Name' => 'name',
				),
			)
		);
		$data     = $importer->import();

		wp_delete_file( $csv_file );

		$this->assertEmpty( $data['updated'] );
		$this->assertCount( 1, $data['imported'] );
		$this->assertEmpty( $data['imported_variations'] );
		$this->assertCount( 1, $data['failed'] );
		$this->assertEmpty( $data['skipped'] );
		$this->assertSame( 'Original product name', wc_get_product( $product->get_id() )->get_name() );
		$this->assertSame( 'New product name', wc_get_product( $data['imported'][0] )->get_name() );
		$this->assertSame( '1112223334445', wc_get_product( $data['imported'][0] )->get_global_unique_id() );

		WC_Helper_Product::delete_product( $data['imported'][0] );
		WC_Helper_Product::delete_product( $product->get_id() );
	}

	/**
	 * @testdox Test that new variations of an existing variable product are created when updating existing products.
	 */
	public function test_import_creates_new_variations_of_existing_products_26256() {
		$attribute = new WC_Product_Attribute();
		$attribute->set_name( 'Size' );
		$attribute->set_options( array( 'S', 'M' ) );
		$attribute->set_variation( true );

		$product = new WC_Product_Variable();
		$product->set_name( 'Import 26256 Tee' );
		$product->set_sku( 'IMPORT-26256-PARENT' );
		$product->set_attributes( array( $attribute ) );
		$product->save();

		$csv_file = __DIR__ . '/import-adding-variations-26256-data.csv';
		$args     = array(
			'parse'           => true,
			'update_existing' => true,
			'mapping'         => array(
				'Type'                 => 'type',
				'SKU'                  => 'sku',
				'Name'                 => 'name',
				'Parent'               => 'parent_id',
				'Attribute 1 name'     => 'attributes:name1',
				'Attribute 1 value(s)' => 'attributes:value1',
				'Attribute 1 global'   => 'attributes:taxonomy1',
				'Regular price'        => 'regular_price',
			),
		);
		$importer = new WC_Product_CSV_Importer( $csv_file, $args );
		$data     = $importer->import();

		$this->assertEquals( array( $product->get_id() ), $data['updated'], 'Expected the existing parent product to be updated' );
		$this->assertCount( 1, $data['imported_variations'], 'Expected 1 imported variation, got ' . count( $data['imported_variations'] ) );
		$this->assertEmpty( $data['failed'], 'Expected 0 failed products, got ' . count( $data['failed'] ) );
		$this->assertCount( 1, $data['skipped'], 'Expected 1 skipped product, got ' . count( $data['skipped'] ) );
		$this->assertEquals( 'No matching product exists to update.', $data['skipped'][0]->get_error_message() );

		$variation = wc_get_product( $data['imported_variations'][0] );
		$this->assertEquals( $product->get_id(), $variation->get_parent_id(), 'Expected the new variation to belong to the existing parent' );
		$this->assertEquals( 'IMPORT-26256-L', $variation->get_sku() );
		$this->assertEquals( array( 'size' => 'L' ), $variation->get_attributes() );

		WC_Helper_Product::delete_product( $variation->get_id() );
		WC_Helper_Product::delete_product( $product->get_id() );
	}

	/**
	 * @testdox Test that new variations are still skipped when updating existing products if the filter disables their creation.
	 */
	public function test_import_skips_new_variations_when_creation_is_disabled_via_filter_26256() {
		$attribute = new WC_Product_Attribute();
		$attribute->set_name( 'Size' );
		$attribute->set_options( array( 'S', 'M' ) );
		$attribute->set_variation( true );

		$product = new WC_Product_Variable();
		$product->set_name( 'Import 26256 Tee' );
		$product->set_sku( 'IMPORT-26256-PARENT' );
		$product->set_attributes( array( $attribute ) );
		$product->save();

		add_filter( 'woocommerce_product_import_create_variation_of_existing_product', '__return_false' );

		$csv_file = __DIR__ . '/import-adding-variations-26256-data.csv';
		$args     = array(
			'parse'           => true,
			'update_existing' => true,
			'mapping'         => array(
				'Type'                 => 'type',
				'SKU'                  => 'sku',
				'Name'                 => 'name',
				'Parent'               => 'parent_id',
				'Attribute 1 name'     => 'attributes:name1',
				'Attribute 1 value(s)' => 'attributes:value1',
				'Attribute 1 global'   => 'attributes:taxonomy1',
				'Regular price'        => 'regular_price',
			),
		);
		$importer = new WC_Product_CSV_Importer( $csv_file, $args );
		$data     = $importer->import();

		remove_filter( 'woocommerce_product_import_create_variation_of_existing_product', '__return_false' );

		$this->assertEquals( array( $product->get_id() ), $data['updated'], 'Expected the existing parent product to be updated' );
		$this->assertEmpty( $data['imported_variations'], 'Expected 0 imported variations, got ' . count( $data['imported_variations'] ) );
		$this->assertCount( 2, $data['skipped'], 'Expected 2 skipped products, got ' . count( $data['skipped'] ) );

		WC_Helper_Product::delete_product( $product->get_id() );
	}

	/**
	 * @testdox Test that new variations are not created for a trashed parent product when updating existing products, even if the filter tries to force them.
	 */
	public function test_import_skips_new_variations_of_trashed_parents_26256() {
		$product = new WC_Product_Variable();
		$product->set_name( 'Import 26256 Tee' );
		$product->set_sku( 'IMPORT-26256-PARENT' );
		$product->save();
		wp_trash_post( $product->get_id() );

		add_filter( 'woocommerce_product_import_create_variation_of_existing_product', '__return_true' );

		$csv_file = trailingslashit( get_temp_dir() ) . 'import-26256-trashed-parent.csv';
		file_put_contents( $csv_file, "Type,SKU,Name,Parent\nvariation,IMPORT-26256-L,Import 26256 Tee - L,IMPORT-26256-PARENT\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture written to the temp dir.

		$args     = array(
			'parse'           => true,
			'update_existing' => true,
			'mapping'         => array(
				'Type'   => 'type',
				'SKU'    => 'sku',
				'Name'   => 'name',
				'Parent' => 'parent_id',
			),
		);
		$importer = new WC_Product_CSV_Importer( $csv_file, $args );
		$data     = $importer->import();
		wp_delete_file( $csv_file );

		remove_filter( 'woocommerce_product_import_create_variation_of_existing_product', '__return_true' );

		$this->assertEmpty( $data['imported_variations'], 'Expected 0 imported variations, got ' . count( $data['imported_variations'] ) );
		$this->assertCount( 1, $data['skipped'], 'Expected 1 skipped product, got ' . count( $data['skipped'] ) );
		$this->assertFalse( wc_get_product_id_by_sku( 'IMPORT-26256-L' ) > 0, 'Expected no variation to be created for a trashed parent' );

		WC_Helper_Product::delete_product( $product->get_id() );
	}

	/**
	 * @testdox Test that variation rows are skipped when the parent is not a variable product, even if the filter tries to force them.
	 */
	public function test_import_skips_new_variations_of_non_variable_parents_26256() {
		$product = new WC_Product_Simple();
		$product->set_name( 'Import 26256 Simple' );
		$product->set_sku( 'IMPORT-26256-PARENT' );
		$product->save();

		add_filter( 'woocommerce_product_import_create_variation_of_existing_product', '__return_true' );

		$csv_file = trailingslashit( get_temp_dir() ) . 'import-26256-simple-parent.csv';
		file_put_contents( $csv_file, "Type,SKU,Name,Parent\nvariation,IMPORT-26256-L,Import 26256 Simple - L,IMPORT-26256-PARENT\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture written to the temp dir.

		$args     = array(
			'parse'           => true,
			'update_existing' => true,
			'mapping'         => array(
				'Type'   => 'type',
				'SKU'    => 'sku',
				'Name'   => 'name',
				'Parent' => 'parent_id',
			),
		);
		$importer = new WC_Product_CSV_Importer( $csv_file, $args );
		$data     = $importer->import();
		wp_delete_file( $csv_file );

		remove_filter( 'woocommerce_product_import_create_variation_of_existing_product', '__return_true' );

		$this->assertEmpty( $data['imported_variations'], 'Expected 0 imported variations, got ' . count( $data['imported_variations'] ) );
		$this->assertCount( 1, $data['skipped'], 'Expected 1 skipped product, got ' . count( $data['skipped'] ) );
		$this->assertFalse( wc_get_product_id_by_sku( 'IMPORT-26256-L' ) > 0, 'Expected no variation to be created for a non-variable parent' );

		WC_Helper_Product::delete_product( $product->get_id() );
	}

	/**
	 * @testdox Test that variation rows without a SKU are skipped when updating existing products, since re-importing them would duplicate the variation.
	 */
	public function test_import_skips_new_variations_without_a_sku_26256() {
		$attribute = new WC_Product_Attribute();
		$attribute->set_name( 'Size' );
		$attribute->set_options( array( 'S', 'M' ) );
		$attribute->set_variation( true );

		$product = new WC_Product_Variable();
		$product->set_name( 'Import 26256 Tee' );
		$product->set_sku( 'IMPORT-26256-PARENT' );
		$product->set_attributes( array( $attribute ) );
		$product->save();

		add_filter( 'woocommerce_product_import_create_variation_of_existing_product', '__return_true' );

		$csv_file = trailingslashit( get_temp_dir() ) . 'import-26256-no-sku.csv';
		file_put_contents( $csv_file, "ID,Type,SKU,Name,Parent\n,variation,,Import 26256 Tee - L,IMPORT-26256-PARENT\n999999999,variation,,Import 26256 Tee - M,IMPORT-26256-PARENT\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture written to the temp dir.

		$args     = array(
			'parse'           => true,
			'update_existing' => true,
			'mapping'         => array(
				'ID'     => 'id',
				'Type'   => 'type',
				'SKU'    => 'sku',
				'Name'   => 'name',
				'Parent' => 'parent_id',
			),
		);
		$importer = new WC_Product_CSV_Importer( $csv_file, $args );
		$data     = $importer->import();
		wp_delete_file( $csv_file );

		remove_filter( 'woocommerce_product_import_create_variation_of_existing_product', '__return_true' );

		$this->assertEmpty( $data['imported_variations'], 'Expected 0 imported variations, got ' . count( $data['imported_variations'] ) );
		$this->assertCount( 2, $data['skipped'], 'Expected 2 skipped products, got ' . count( $data['skipped'] ) );
		$variations = wc_get_products(
			array(
				'type'   => ProductType::VARIATION,
				'parent' => $product->get_id(),
			)
		);
		$this->assertCount( 0, $variations, 'Expected no variations to be created for rows without a SKU' );

		WC_Helper_Product::delete_product( $product->get_id() );
	}

	/**
	 * @testdox Test that a variation row with a Global Unique ID but no SKU is created and then matched again on re-import.
	 */
	public function test_import_creates_new_variations_identified_only_by_a_global_unique_id() {
		$attribute = new WC_Product_Attribute();
		$attribute->set_name( 'Size' );
		$attribute->set_options( array( 'S', 'M' ) );
		$attribute->set_variation( true );

		$product = new WC_Product_Variable();
		$product->set_name( 'Import GTIN Tee' );
		$product->set_sku( 'IMPORT-GTIN-PARENT' );
		$product->set_attributes( array( $attribute ) );
		$product->save();

		$csv_file = trailingslashit( get_temp_dir() ) . 'import-variation-by-global-unique-id.csv';
		file_put_contents( $csv_file, "Type,GTIN,Name,Parent,Attribute 1 name,Attribute 1 value(s),Regular price\nvariation,4001234567890,Import GTIN Tee - S,IMPORT-GTIN-PARENT,Size,S,10\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture written to the temp dir.

		$args = array(
			'parse'           => true,
			'update_existing' => true,
			'mapping'         => array(
				'Type'                 => 'type',
				'GTIN'                 => 'global_unique_id',
				'Name'                 => 'name',
				'Parent'               => 'parent_id',
				'Attribute 1 name'     => 'attributes:name1',
				'Attribute 1 value(s)' => 'attributes:value1',
				'Regular price'        => 'regular_price',
			),
		);

		$importer = new WC_Product_CSV_Importer( $csv_file, $args );
		$data     = $importer->import();

		$this->assertCount( 1, $data['imported_variations'], 'Expected 1 imported variation, got ' . count( $data['imported_variations'] ) );
		$this->assertEmpty( $data['skipped'], 'Expected 0 skipped rows, got ' . count( $data['skipped'] ) );
		$this->assertEmpty( $data['failed'], 'Expected 0 failed rows, got ' . count( $data['failed'] ) );

		$variation_id = $data['imported_variations'][0];
		$variation    = wc_get_product( $variation_id );
		$this->assertSame( '4001234567890', $variation->get_global_unique_id(), 'Expected the new variation to keep the Global Unique ID it was created with' );
		$this->assertSame( '', $variation->get_sku( 'edit' ), 'Expected the new variation to have no SKU of its own' );

		// The same file again: the row must now match the variation it created rather than duplicate it.
		file_put_contents( $csv_file, "Type,GTIN,Name,Parent,Attribute 1 name,Attribute 1 value(s),Regular price\nvariation,4001234567890,Import GTIN Tee - S,IMPORT-GTIN-PARENT,Size,S,25\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture written to the temp dir.

		$reimporter = new WC_Product_CSV_Importer( $csv_file, $args );
		$reimported = $reimporter->import();
		wp_delete_file( $csv_file );

		$this->assertSame( array( $variation_id ), $reimported['updated'], 'Expected the re-imported row to update the variation it created' );
		$this->assertEmpty( $reimported['imported_variations'], 'Expected the re-import to create no further variations' );
		$this->assertSame( '25', wc_get_product( $variation_id )->get_regular_price(), 'Expected the re-import to update the variation price' );

		$variations = wc_get_products(
			array(
				'type'   => ProductType::VARIATION,
				'parent' => $product->get_id(),
			)
		);
		$this->assertCount( 1, $variations, 'Expected the two imports to leave a single variation' );

		WC_Helper_Product::delete_product( $variation_id );
		WC_Helper_Product::delete_product( $product->get_id() );
	}

	/**
	 * @testdox Test that a variation row with a blank SKU is skipped when its Global Unique ID strips to nothing.
	 */
	public function test_import_skips_new_variations_whose_global_unique_id_strips_to_nothing() {
		$attribute = new WC_Product_Attribute();
		$attribute->set_name( 'Size' );
		$attribute->set_options( array( 'S', 'M' ) );
		$attribute->set_variation( true );

		$product = new WC_Product_Variable();
		$product->set_name( 'Import GTIN Tee' );
		$product->set_sku( 'IMPORT-GTIN-PARENT' );
		$product->set_attributes( array( $attribute ) );
		$product->save();

		// "n/a" is saved as a blank Global Unique ID, so it is no more of a re-import key than the blank SKU is.
		$csv_file = trailingslashit( get_temp_dir() ) . 'import-variation-unusable-global-unique-id.csv';
		file_put_contents( $csv_file, "Type,SKU,GTIN,Name,Parent,Attribute 1 name,Attribute 1 value(s)\nvariation,,n/a,Import GTIN Tee - S,IMPORT-GTIN-PARENT,Size,S\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture written to the temp dir.

		$importer = new WC_Product_CSV_Importer(
			$csv_file,
			array(
				'parse'           => true,
				'update_existing' => true,
				'mapping'         => array(
					'Type'                 => 'type',
					'SKU'                  => 'sku',
					'GTIN'                 => 'global_unique_id',
					'Name'                 => 'name',
					'Parent'               => 'parent_id',
					'Attribute 1 name'     => 'attributes:name1',
					'Attribute 1 value(s)' => 'attributes:value1',
				),
			)
		);
		$data     = $importer->import();
		wp_delete_file( $csv_file );

		$this->assertEmpty( $data['imported_variations'], 'Expected 0 imported variations, got ' . count( $data['imported_variations'] ) );
		$this->assertCount( 1, $data['skipped'], 'Expected 1 skipped row, got ' . count( $data['skipped'] ) );
		$this->assertSame( 'A new variation cannot be created without a SKU or a GTIN, UPC, EAN, or ISBN.', $data['skipped'][0]->get_error_message() );

		$variations = wc_get_products(
			array(
				'type'   => ProductType::VARIATION,
				'parent' => $product->get_id(),
			)
		);
		$this->assertCount( 0, $variations, 'Expected no variation to be created for a row with no usable key' );

		WC_Helper_Product::delete_product( $product->get_id() );
	}

	/**
	 * @testdox Test that a variation row whose ID belongs to an existing post of another type is skipped when updating existing products, even if the filter tries to force it.
	 */
	public function test_import_skips_new_variations_with_a_foreign_post_id_26256() {
		$attribute = new WC_Product_Attribute();
		$attribute->set_name( 'Size' );
		$attribute->set_options( array( 'S', 'M' ) );
		$attribute->set_variation( true );

		$product = new WC_Product_Variable();
		$product->set_name( 'Import 26256 Tee' );
		$product->set_sku( 'IMPORT-26256-PARENT' );
		$product->set_attributes( array( $attribute ) );
		$product->save();

		$page_id = wp_insert_post(
			array(
				'post_type'   => 'page',
				'post_title'  => 'Import 26256 Page',
				'post_status' => 'publish',
			)
		);

		add_filter( 'woocommerce_product_import_create_variation_of_existing_product', '__return_true' );

		$csv_file = trailingslashit( get_temp_dir() ) . 'import-26256-foreign-id.csv';
		file_put_contents( $csv_file, "ID,Type,SKU,Name,Parent\n{$page_id},variation,IMPORT-26256-L,Import 26256 Tee - L,IMPORT-26256-PARENT\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture written to the temp dir.

		$args     = array(
			'parse'           => true,
			'update_existing' => true,
			'mapping'         => array(
				'ID'     => 'id',
				'Type'   => 'type',
				'SKU'    => 'sku',
				'Name'   => 'name',
				'Parent' => 'parent_id',
			),
		);
		$importer = new WC_Product_CSV_Importer( $csv_file, $args );
		$data     = $importer->import();
		wp_delete_file( $csv_file );

		remove_filter( 'woocommerce_product_import_create_variation_of_existing_product', '__return_true' );

		$this->assertEmpty( $data['imported_variations'], 'Expected 0 imported variations, got ' . count( $data['imported_variations'] ) );
		$this->assertCount( 1, $data['skipped'], 'Expected 1 skipped product, got ' . count( $data['skipped'] ) );
		$this->assertEquals( 'page', get_post( $page_id )->post_type, 'Expected the existing page to keep its post type' );

		wp_delete_post( $page_id, true );
		WC_Helper_Product::delete_product( $product->get_id() );
	}

	/**
	 * @testdox Test that a variation row whose ID does not belong to any post is skipped when updating existing products, even if the filter tries to force it.
	 */
	public function test_import_skips_new_variations_with_a_nonexistent_post_id_26256() {
		$attribute = new WC_Product_Attribute();
		$attribute->set_name( 'Size' );
		$attribute->set_options( array( 'S', 'M' ) );
		$attribute->set_variation( true );

		$product = new WC_Product_Variable();
		$product->set_name( 'Import 26256 Tee' );
		$product->set_sku( 'IMPORT-26256-PARENT' );
		$product->set_attributes( array( $attribute ) );
		$product->save();

		$nonexistent_id = $product->get_id() + 1000;

		add_filter( 'woocommerce_product_import_create_variation_of_existing_product', '__return_true' );

		$csv_file = trailingslashit( get_temp_dir() ) . 'import-26256-nonexistent-id.csv';
		file_put_contents( $csv_file, "ID,Type,SKU,Name,Parent\n{$nonexistent_id},variation,IMPORT-26256-L,Import 26256 Tee - L,IMPORT-26256-PARENT\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture written to the temp dir.

		$args     = array(
			'parse'           => true,
			'update_existing' => true,
			'mapping'         => array(
				'ID'     => 'id',
				'Type'   => 'type',
				'SKU'    => 'sku',
				'Name'   => 'name',
				'Parent' => 'parent_id',
			),
		);
		$importer = new WC_Product_CSV_Importer( $csv_file, $args );
		$data     = $importer->import();
		wp_delete_file( $csv_file );

		remove_filter( 'woocommerce_product_import_create_variation_of_existing_product', '__return_true' );

		$this->assertEmpty( $data['imported_variations'], 'Expected 0 imported variations, got ' . count( $data['imported_variations'] ) );
		$this->assertCount( 1, $data['skipped'], 'Expected 1 skipped product, got ' . count( $data['skipped'] ) );
		$this->assertFalse( wc_get_product_id_by_sku( 'IMPORT-26256-L' ) > 0, 'Expected no variation to be created for a row with a nonexistent ID' );

		WC_Helper_Product::delete_product( $product->get_id() );
	}

	/**
	 * @testdox Test that the filter enabling variation creation cannot cause non-variation rows to be imported when updating existing products.
	 */
	public function test_import_filter_does_not_create_non_variation_rows_26256() {
		$attribute = new WC_Product_Attribute();
		$attribute->set_name( 'Size' );
		$attribute->set_options( array( 'S', 'M' ) );
		$attribute->set_variation( true );

		$product = new WC_Product_Variable();
		$product->set_name( 'Import 26256 Tee' );
		$product->set_sku( 'IMPORT-26256-PARENT' );
		$product->set_attributes( array( $attribute ) );
		$product->save();

		add_filter( 'woocommerce_product_import_create_variation_of_existing_product', '__return_true' );

		$csv_file = __DIR__ . '/import-adding-variations-26256-data.csv';
		$args     = array(
			'parse'           => true,
			'update_existing' => true,
			'mapping'         => array(
				'Type'                 => 'type',
				'SKU'                  => 'sku',
				'Name'                 => 'name',
				'Parent'               => 'parent_id',
				'Attribute 1 name'     => 'attributes:name1',
				'Attribute 1 value(s)' => 'attributes:value1',
				'Attribute 1 global'   => 'attributes:taxonomy1',
				'Regular price'        => 'regular_price',
			),
		);
		$importer = new WC_Product_CSV_Importer( $csv_file, $args );
		$data     = $importer->import();

		remove_filter( 'woocommerce_product_import_create_variation_of_existing_product', '__return_true' );

		$this->assertCount( 1, $data['imported_variations'], 'Expected 1 imported variation, got ' . count( $data['imported_variations'] ) );
		$this->assertEmpty( $data['imported'], 'Expected 0 imported products, got ' . count( $data['imported'] ) );
		$this->assertCount( 1, $data['skipped'], 'Expected the non-variation row to be skipped despite the filter' );

		WC_Helper_Product::delete_product( $data['imported_variations'][0] );
		WC_Helper_Product::delete_product( $product->get_id() );
	}

	/**
	 * Run an import with "update existing products" against an already existing parent.
	 *
	 * @param string $csv_body  CSV contents, header row included. Usually a lone variation row, but a
	 *                          parent row can be included to cover ordering between the two.
	 * @param string $file_name Temp file name to write the CSV to.
	 * @return array Import results.
	 */
	private function import_with_update_existing( $csv_body, $file_name ) {
		$csv_file = trailingslashit( get_temp_dir() ) . $file_name;
		file_put_contents( $csv_file, $csv_body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture written to the temp dir.

		$args = array(
			'parse'           => true,
			'update_existing' => true,
			'mapping'         => array(
				'Type'                 => 'type',
				'SKU'                  => 'sku',
				'Name'                 => 'name',
				'Parent'               => 'parent_id',
				'Attribute 1 name'     => 'attributes:name1',
				'Attribute 1 value(s)' => 'attributes:value1',
				'Attribute 1 global'   => 'attributes:taxonomy1',
				'Regular price'        => 'regular_price',
			),
		);

		$importer = new WC_Product_CSV_Importer( $csv_file, $args );
		$data     = $importer->import();
		wp_delete_file( $csv_file );

		return $data;
	}

	/**
	 * @testdox Test that a variation row carrying an attribute value the parent does not offer is skipped, since the storefront could never select it.
	 */
	public function test_import_skips_new_variations_with_a_value_the_parent_does_not_offer() {
		$attribute = new WC_Product_Attribute();
		$attribute->set_name( 'Size' );
		$attribute->set_options( array( 'S', 'M' ) );
		$attribute->set_variation( true );

		$product = new WC_Product_Variable();
		$product->set_name( 'Import Tee' );
		$product->set_sku( 'IMPORT-VALUE-PARENT' );
		$product->set_attributes( array( $attribute ) );
		$product->save();

		$data = $this->import_with_update_existing(
			"Type,SKU,Name,Parent,Attribute 1 name,Attribute 1 value(s),Attribute 1 global,Regular price\nvariation,IMPORT-VALUE-L,Import Tee - L,IMPORT-VALUE-PARENT,Size,L,0,12\n",
			'import-unknown-value.csv'
		);

		$this->assertEmpty( $data['imported_variations'], 'Expected 0 imported variations, got ' . count( $data['imported_variations'] ) );
		$this->assertCount( 1, $data['skipped'], 'Expected 1 skipped product, got ' . count( $data['skipped'] ) );
		$this->assertSame(
			'A new variation cannot be created because "L" is not an option of the parent product\'s "Size" attribute.',
			html_entity_decode( $data['skipped'][0]->get_error_message(), ENT_QUOTES ),
			'Expected the skip message to name the unavailable value and its attribute'
		);
		$this->assertSame( 0, wc_get_product_id_by_sku( 'IMPORT-VALUE-L' ), 'Expected no variation to be created for a value the parent does not offer' );

		WC_Helper_Product::delete_product( $product->get_id() );
	}

	/**
	 * @testdox Test that a variation row carrying a global attribute term the parent does not offer is skipped.
	 */
	public function test_import_skips_new_variations_with_a_taxonomy_value_the_parent_does_not_offer() {
		$attribute_data = WC_Helper_Product::create_attribute( 'size-airr19', array( 'S', 'M', 'L' ) );
		$taxonomy       = $attribute_data['attribute_taxonomy'];
		$small          = get_term_by( 'name', 'S', $taxonomy );

		$attribute = new WC_Product_Attribute();
		$attribute->set_id( $attribute_data['attribute_id'] );
		$attribute->set_name( $taxonomy );
		$attribute->set_options( array( $small->term_id ) );
		$attribute->set_variation( true );

		$product = new WC_Product_Variable();
		$product->set_name( 'Import Global Tee' );
		$product->set_sku( 'IMPORT-TAX-PARENT' );
		$product->set_attributes( array( $attribute ) );
		$product->save();

		$data = $this->import_with_update_existing(
			"Type,SKU,Name,Parent,Attribute 1 name,Attribute 1 value(s),Attribute 1 global,Regular price\nvariation,IMPORT-TAX-L,Import Global Tee - L,IMPORT-TAX-PARENT,size-airr19,L,1,12\n",
			'import-unknown-taxonomy-value.csv'
		);

		$this->assertEmpty( $data['imported_variations'], 'Expected 0 imported variations, got ' . count( $data['imported_variations'] ) );
		$this->assertCount( 1, $data['skipped'], 'Expected 1 skipped product, got ' . count( $data['skipped'] ) );
		// Asserted in full so this cannot pass because the global attribute failed to resolve at all,
		// which would report the "parent has no such attribute" refusal instead.
		$this->assertSame(
			sprintf(
				'A new variation cannot be created because "L" is not an option of the parent product\'s "%s" attribute.',
				wc_attribute_label( $taxonomy )
			),
			html_entity_decode( $data['skipped'][0]->get_error_message(), ENT_QUOTES ),
			'Expected the refusal to name the term and the global attribute, not an unresolved attribute'
		);
		$this->assertSame( 0, wc_get_product_id_by_sku( 'IMPORT-TAX-L' ), 'Expected no variation to be created for a term the parent does not offer' );

		WC_Helper_Product::delete_product( $product->get_id() );
		WC_Helper_Product::delete_attribute( $attribute_data['attribute_id'] );
	}

	/**
	 * @testdox Test that a variation row using a global attribute term the parent already offers is still created.
	 */
	public function test_import_creates_new_variations_with_a_taxonomy_value_the_parent_offers() {
		$attribute_data = WC_Helper_Product::create_attribute( 'size-airr19-ok', array( 'S', 'L' ) );
		$taxonomy       = $attribute_data['attribute_taxonomy'];

		$attribute = new WC_Product_Attribute();
		$attribute->set_id( $attribute_data['attribute_id'] );
		$attribute->set_name( $taxonomy );
		$attribute->set_options( $attribute_data['term_ids'] );
		$attribute->set_variation( true );

		$product = new WC_Product_Variable();
		$product->set_name( 'Import Global Tee' );
		$product->set_sku( 'IMPORT-TAX-OK-PARENT' );
		$product->set_attributes( array( $attribute ) );
		$product->save();

		$data = $this->import_with_update_existing(
			"Type,SKU,Name,Parent,Attribute 1 name,Attribute 1 value(s),Attribute 1 global,Regular price\nvariation,IMPORT-TAX-OK-L,Import Global Tee - L,IMPORT-TAX-OK-PARENT,size-airr19-ok,L,1,12\n",
			'import-known-taxonomy-value.csv'
		);

		$this->assertCount( 1, $data['imported_variations'], 'Expected 1 imported variation, got ' . count( $data['imported_variations'] ) );
		$this->assertEmpty( $data['skipped'], 'Expected 0 skipped products, got ' . count( $data['skipped'] ) );

		$variation = wc_get_product( $data['imported_variations'][0] );
		$this->assertEquals( array( $taxonomy => 'l' ), $variation->get_attributes() );

		WC_Helper_Product::delete_product( $variation->get_id() );
		WC_Helper_Product::delete_product( $product->get_id() );
		WC_Helper_Product::delete_attribute( $attribute_data['attribute_id'] );
	}

	/**
	 * @testdox Test that a variation row is created when an earlier parent row in the same CSV adds the global attribute term it uses.
	 */
	public function test_import_creates_new_variations_when_an_earlier_parent_row_adds_the_taxonomy_value() {
		$attribute_data = WC_Helper_Product::create_attribute( 'size-airr19-widen', array( 'S', 'L' ) );
		$taxonomy       = $attribute_data['attribute_taxonomy'];
		$small          = get_term_by( 'name', 'S', $taxonomy );

		$attribute = new WC_Product_Attribute();
		$attribute->set_id( $attribute_data['attribute_id'] );
		$attribute->set_name( $taxonomy );
		$attribute->set_options( array( $small->term_id ) );
		$attribute->set_variation( true );

		$product = new WC_Product_Variable();
		$product->set_name( 'Import Widen Tee' );
		$product->set_sku( 'IMPORT-WIDEN-PARENT' );
		$product->set_attributes( array( $attribute ) );
		$product->save();

		// Parent row first, as WooCommerce exports it: the variation must see the widened term list.
		$data = $this->import_with_update_existing(
			"Type,SKU,Name,Parent,Attribute 1 name,Attribute 1 value(s),Attribute 1 global,Regular price\n"
			. "variable,IMPORT-WIDEN-PARENT,Import Widen Tee,,size-airr19-widen,\"S, L\",1,\n"
			. "variation,IMPORT-WIDEN-L,Import Widen Tee - L,IMPORT-WIDEN-PARENT,size-airr19-widen,L,1,12\n",
			'import-parent-widens-taxonomy.csv'
		);

		$this->assertCount( 1, $data['imported_variations'], 'Expected the variation to be created after the parent row added the term' );
		$this->assertEmpty( $data['skipped'], 'Expected 0 skipped products, got ' . count( $data['skipped'] ) );

		WC_Helper_Product::delete_product( $data['imported_variations'][0] );
		WC_Helper_Product::delete_product( $product->get_id() );
		WC_Helper_Product::delete_attribute( $attribute_data['attribute_id'] );
	}

	/**
	 * @testdox Test that a variation row naming an attribute the parent does not have is skipped, instead of being saved as an "any" variation.
	 */
	public function test_import_skips_new_variations_with_an_attribute_the_parent_does_not_have() {
		$attribute = new WC_Product_Attribute();
		$attribute->set_name( 'Size' );
		$attribute->set_options( array( 'S', 'M' ) );
		$attribute->set_variation( true );

		$product = new WC_Product_Variable();
		$product->set_name( 'Import Tee' );
		$product->set_sku( 'IMPORT-ATTR-PARENT' );
		$product->set_attributes( array( $attribute ) );
		$product->save();

		$data = $this->import_with_update_existing(
			"Type,SKU,Name,Parent,Attribute 1 name,Attribute 1 value(s),Attribute 1 global,Regular price\nvariation,IMPORT-ATTR-RED,Import Tee - Red,IMPORT-ATTR-PARENT,Colour,Red,0,12\n",
			'import-unknown-attribute.csv'
		);

		$this->assertEmpty( $data['imported_variations'], 'Expected 0 imported variations, got ' . count( $data['imported_variations'] ) );
		$this->assertCount( 1, $data['skipped'], 'Expected 1 skipped product, got ' . count( $data['skipped'] ) );
		$this->assertSame(
			'A new variation cannot be created because the parent product has no "Colour" attribute.',
			html_entity_decode( $data['skipped'][0]->get_error_message(), ENT_QUOTES ),
			'Expected the skip message to name the missing attribute'
		);
		$this->assertSame( 0, wc_get_product_id_by_sku( 'IMPORT-ATTR-RED' ), 'Expected no variation to be created for an attribute the parent does not have' );

		WC_Helper_Product::delete_product( $product->get_id() );
	}

	/**
	 * @testdox Test that a variation row is still created when the parent has the attribute but does not yet use it for variations.
	 */
	public function test_import_creates_new_variations_when_the_parent_attribute_is_not_yet_used_for_variations() {
		$attribute = new WC_Product_Attribute();
		$attribute->set_name( 'Size' );
		$attribute->set_options( array( 'S', 'M', 'L' ) );
		$attribute->set_variation( false );

		$product = new WC_Product_Variable();
		$product->set_name( 'Import Tee' );
		$product->set_sku( 'IMPORT-PROMOTE-PARENT' );
		$product->set_attributes( array( $attribute ) );
		$product->save();

		$data = $this->import_with_update_existing(
			"Type,SKU,Name,Parent,Attribute 1 name,Attribute 1 value(s),Attribute 1 global,Regular price\nvariation,IMPORT-PROMOTE-L,Import Tee - L,IMPORT-PROMOTE-PARENT,Size,L,0,12\n",
			'import-promoted-attribute.csv'
		);

		$this->assertCount( 1, $data['imported_variations'], 'Expected the row to be created once the parent attribute is promoted for variations' );
		$this->assertEmpty( $data['skipped'], 'Expected 0 skipped products, got ' . count( $data['skipped'] ) );

		WC_Helper_Product::delete_product( $data['imported_variations'][0] );
		WC_Helper_Product::delete_product( $product->get_id() );
	}

	/**
	 * @testdox Test that a global-flagged variation row whose global attribute does not exist resolves to the parent's same-named custom attribute, instead of being saved as an "any" variation alongside a stray global attribute.
	 */
	public function test_import_creates_new_variations_when_a_global_flagged_row_matches_a_custom_parent_attribute() {
		$attribute = new WC_Product_Attribute();
		$attribute->set_name( 'Size' );
		$attribute->set_options( array( 'S', 'M' ) );
		$attribute->set_variation( true );

		$product = new WC_Product_Variable();
		$product->set_name( 'Import Tee' );
		$product->set_sku( 'IMPORT-GLBFLAG-PARENT' );
		$product->set_attributes( array( $attribute ) );
		$product->save();

		$data = $this->import_with_update_existing(
			"Type,SKU,Name,Parent,Attribute 1 name,Attribute 1 value(s),Attribute 1 global,Regular price\nvariation,IMPORT-GLBFLAG-S,Import Tee - S,IMPORT-GLBFLAG-PARENT,Size,S,1,12\n",
			'import-global-flagged-custom-attribute.csv'
		);

		$this->assertCount( 1, $data['imported_variations'], 'Expected the row to be created against the parent\'s custom attribute' );
		$this->assertEmpty( $data['skipped'], 'Expected 0 skipped products, got ' . count( $data['skipped'] ) );

		$variation = wc_get_product( $data['imported_variations'][0] );
		$this->assertSame( array( 'size' => 'S' ), $variation->get_attributes(), 'Expected the variation to store the custom attribute value instead of matching any value' );
		$this->assertSame( 0, (int) wc_attribute_taxonomy_id_by_name( 'size' ), 'Expected no global "size" attribute to be created by the import' );

		WC_Helper_Product::delete_product( $variation->get_id() );
		WC_Helper_Product::delete_product( $product->get_id() );
	}

	/**
	 * @testdox Test that a global-flagged variation row whose global attribute does not exist still promotes the parent's same-named custom attribute for variations.
	 */
	public function test_import_promotes_a_custom_parent_attribute_matched_by_a_global_flagged_row() {
		$attribute = new WC_Product_Attribute();
		$attribute->set_name( 'Size' );
		$attribute->set_options( array( 'S', 'M' ) );
		$attribute->set_variation( false );

		$product = new WC_Product_Variable();
		$product->set_name( 'Import Tee' );
		$product->set_sku( 'IMPORT-GLBPROMOTE-PARENT' );
		$product->set_attributes( array( $attribute ) );
		$product->save();

		$data = $this->import_with_update_existing(
			"Type,SKU,Name,Parent,Attribute 1 name,Attribute 1 value(s),Attribute 1 global,Regular price\nvariation,IMPORT-GLBPROMOTE-S,Import Tee - S,IMPORT-GLBPROMOTE-PARENT,Size,S,1,12\n",
			'import-global-flagged-promoted-attribute.csv'
		);

		$this->assertCount( 1, $data['imported_variations'], 'Expected the row to be created once the parent attribute is promoted for variations' );
		$this->assertEmpty( $data['skipped'], 'Expected 0 skipped products, got ' . count( $data['skipped'] ) );

		$variation         = wc_get_product( $data['imported_variations'][0] );
		$parent_attributes = wc_get_product( $product->get_id() )->get_attributes();
		$this->assertSame( array( 'size' => 'S' ), $variation->get_attributes(), 'Expected the variation to store the custom attribute value instead of matching any value' );
		$this->assertTrue( $parent_attributes['size']->get_variation(), 'Expected the parent\'s custom attribute to be promoted for variations' );
		$this->assertSame( 0, (int) wc_attribute_taxonomy_id_by_name( 'size' ), 'Expected no global "size" attribute to be created by the import' );

		WC_Helper_Product::delete_product( $variation->get_id() );
		WC_Helper_Product::delete_product( $product->get_id() );
	}

	/**
	 * @testdox Test that re-importing an existing variation with a global-flagged row whose global attribute does not exist keeps the stored custom attribute, instead of wiping it into an "any" variation.
	 */
	public function test_import_updates_an_existing_variation_from_a_global_flagged_row_without_wiping_its_attribute() {
		$attribute = new WC_Product_Attribute();
		$attribute->set_name( 'Size' );
		$attribute->set_options( array( 'S', 'M' ) );
		$attribute->set_variation( true );

		$product = new WC_Product_Variable();
		$product->set_name( 'Import Tee' );
		$product->set_sku( 'IMPORT-GLBUPDATE-PARENT' );
		$product->set_attributes( array( $attribute ) );
		$product->save();

		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $product->get_id() );
		$variation->set_sku( 'IMPORT-GLBUPDATE-S' );
		$variation->set_attributes( array( 'size' => 'S' ) );
		$variation->save();

		$data = $this->import_with_update_existing(
			"Type,SKU,Name,Parent,Attribute 1 name,Attribute 1 value(s),Attribute 1 global,Regular price\nvariation,IMPORT-GLBUPDATE-S,Import Tee - M,IMPORT-GLBUPDATE-PARENT,Size,M,1,15\n",
			'import-global-flagged-update-existing.csv'
		);

		$this->assertContains( $variation->get_id(), $data['updated'], 'Expected the existing variation to be updated' );
		$this->assertEmpty( $data['skipped'], 'Expected 0 skipped products, got ' . count( $data['skipped'] ) );
		$this->assertSame( array( 'size' => 'M' ), wc_get_product( $variation->get_id() )->get_attributes(), 'Expected the row\'s value to be stored instead of the attribute being wiped into matching any value' );
		$this->assertSame( 0, (int) wc_attribute_taxonomy_id_by_name( 'size' ), 'Expected no global "size" attribute to be created by the import' );

		WC_Helper_Product::delete_product( $variation->get_id() );
		WC_Helper_Product::delete_product( $product->get_id() );
	}

	/**
	 * @testdox Test that a variation row listed before the parent row that would widen the attribute is skipped, since rows are validated against the parent as it stands when the row is reached.
	 */
	public function test_import_skips_new_variations_listed_before_the_parent_row_that_adds_their_value() {
		$attribute = new WC_Product_Attribute();
		$attribute->set_name( 'Size' );
		$attribute->set_options( array( 'S', 'M' ) );
		$attribute->set_variation( true );

		$product = new WC_Product_Variable();
		$product->set_name( 'Import Tee' );
		$product->set_sku( 'IMPORT-ORDER-PARENT' );
		$product->set_attributes( array( $attribute ) );
		$product->save();

		// The variation row comes first, so the parent still offers only S and M when it is validated.
		$data = $this->import_with_update_existing(
			"Type,SKU,Name,Parent,Attribute 1 name,Attribute 1 value(s),Attribute 1 global,Regular price\n"
			. "variation,IMPORT-ORDER-L,Import Tee - L,IMPORT-ORDER-PARENT,Size,L,0,12\n"
			. "variable,IMPORT-ORDER-PARENT,Import Tee,,Size,\"S, M, L\",0,\n",
			'import-variation-before-parent.csv'
		);

		$this->assertEmpty( $data['imported_variations'], 'Expected the variation row to be skipped, got ' . count( $data['imported_variations'] ) );
		$this->assertCount( 1, $data['skipped'], 'Expected 1 skipped product, got ' . count( $data['skipped'] ) );
		$this->assertCount( 1, $data['updated'], 'Expected the parent row to still be updated' );

		// The parent row widened the options, so the same import creates the variation on a second run.
		$product = wc_get_product( $product->get_id() );
		$this->assertEquals( array( 'S', 'M', 'L' ), $product->get_attributes()['size']->get_options() );

		$rerun = $this->import_with_update_existing(
			"Type,SKU,Name,Parent,Attribute 1 name,Attribute 1 value(s),Attribute 1 global,Regular price\n"
			. "variation,IMPORT-ORDER-L,Import Tee - L,IMPORT-ORDER-PARENT,Size,L,0,12\n"
			. "variable,IMPORT-ORDER-PARENT,Import Tee,,Size,\"S, M, L\",0,\n",
			'import-variation-before-parent-rerun.csv'
		);

		$this->assertCount( 1, $rerun['imported_variations'], 'Expected the variation to be created on the second run' );
		$this->assertEmpty( $rerun['skipped'], 'Expected 0 skipped products on the second run, got ' . count( $rerun['skipped'] ) );

		WC_Helper_Product::delete_product( $rerun['imported_variations'][0] );
		WC_Helper_Product::delete_product( $product->get_id() );
	}

	/**
	 * @testdox Test that attributes with non-ASCII characters are correctly set to "Used for Variations" during import.
	 */
	public function test_variable_product_attributes_with_non_ascii_characters_set_to_used_for_variations() {
		// Set admin user to allow term creation.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		// Create a CSV importer instance to access protected methods.
		$csv_file = __DIR__ . '/sample.csv';
		$importer = new WC_Product_CSV_Importer( $csv_file );

		// Create a variable product with non-ASCII attributes (Chinese characters).
		$product = new WC_Product_Variable();
		$product->set_name( 'Test Product with Chinese Attributes' );
		$product->set_sku( 'test-non-ascii-attr' );
		$product->save();

		// Create global attributes with Chinese names.
		$color_attr_id = wc_create_attribute(
			array(
				'name'         => '颜色',
				'type'         => 'select',
				'order_by'     => 'menu_order',
				'has_archives' => false,
			)
		);
		$size_attr_id  = wc_create_attribute(
			array(
				'name'         => '尺寸',
				'type'         => 'select',
				'order_by'     => 'menu_order',
				'has_archives' => false,
			)
		);

		// Register taxonomies.
		$color_taxonomy = wc_attribute_taxonomy_name_by_id( $color_attr_id );
		$size_taxonomy  = wc_attribute_taxonomy_name_by_id( $size_attr_id );
		register_taxonomy( $color_taxonomy, 'product' );
		register_taxonomy( $size_taxonomy, 'product' );

		// Create terms for the attributes.
		wp_insert_term( '红色', $color_taxonomy );
		wp_insert_term( '绿色', $color_taxonomy );
		wp_insert_term( '大码', $size_taxonomy );
		wp_insert_term( '小码', $size_taxonomy );

		// Set attributes on the product (initially NOT set to "Used for Variations").
		$color_attribute = new WC_Product_Attribute();
		$color_attribute->set_id( $color_attr_id );
		$color_attribute->set_name( $color_taxonomy );
		$color_attribute->set_options( array( '红色', '绿色' ) );
		$color_attribute->set_visible( true );
		$color_attribute->set_variation( false ); // Initially false.

		$size_attribute = new WC_Product_Attribute();
		$size_attribute->set_id( $size_attr_id );
		$size_attribute->set_name( $size_taxonomy );
		$size_attribute->set_options( array( '大码', '小码' ) );
		$size_attribute->set_visible( true );
		$size_attribute->set_variation( false ); // Initially false.

		$product->set_attributes( array( $color_attribute, $size_attribute ) );
		$product->save();

		// Verify attributes are initially NOT set to "Used for Variations".
		$attributes_before = $product->get_attributes();
		$this->assertFalse( $attributes_before[ sanitize_title( $color_taxonomy ) ]->get_variation(), 'Color attribute should initially NOT be set to "Used for Variations"' );
		$this->assertFalse( $attributes_before[ sanitize_title( $size_taxonomy ) ]->get_variation(), 'Size attribute should initially NOT be set to "Used for Variations"' );

		// Simulate variation import data (as would come from CSV).
		$variation_attributes = array(
			array(
				'name'     => '颜色',
				'taxonomy' => true,
			),
			array(
				'name'     => '尺寸',
				'taxonomy' => true,
			),
		);

		// Use reflection to call the protected method.
		$reflection = new ReflectionClass( $importer );
		$method     = $reflection->getMethod( 'get_variation_parent_attributes' );
		$method->setAccessible( true );

		// Call the method (this should set "Used for Variations" to true).
		$method->invoke( $importer, $variation_attributes, $product );

		// Reload product to get updated attributes.
		$product          = wc_get_product( $product->get_id() );
		$attributes_after = $product->get_attributes();

		// Verify attributes are now set to "Used for Variations".
		$this->assertTrue( $attributes_after[ sanitize_title( $color_taxonomy ) ]->get_variation(), 'Color attribute should be set to "Used for Variations" after processing variations' );
		$this->assertTrue( $attributes_after[ sanitize_title( $size_taxonomy ) ]->get_variation(), 'Size attribute should be set to "Used for Variations" after processing variations' );

		// Clean up.
		WC_Helper_Product::delete_product( $product->get_id() );
		wc_delete_attribute( $color_attr_id );
		wc_delete_attribute( $size_attr_id );
	}

	/**
	 * @testdox Variations imported from a CSV that includes IDs do not inherit the default product category (issue #31815).
	 */
	public function test_imported_variations_do_not_inherit_default_product_category_31815() {
		// Term creation during import requires the manage_product_terms capability.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		// A default product category must be configured so that the simple-product
		// placeholders created for the ID-bearing rows would otherwise be assigned it.
		$inserted    = wp_insert_term( 'Uncategorized', 'product_cat' );
		$default_cat = is_wp_error( $inserted )
			? (int) $inserted->get_error_data( 'term_exists' )
			: $inserted['term_id'];

		update_option( 'default_product_cat', $default_cat );

		$imported_ids = array();

		try {
			// Build the header-to-field mapping the way the admin import UI does.
			$csv_file   = __DIR__ . '/variation-category-31815.csv';
			$headers    = ( new WC_Product_CSV_Importer( $csv_file, array( 'parse' => false ) ) )->get_raw_keys();
			$controller = new WC_Product_CSV_Importer_Controller();
			$auto_map   = new ReflectionMethod( $controller, 'auto_map_columns' );
			$auto_map->setAccessible( true );
			$mapping = array_combine( $headers, $auto_map->invoke( $controller, $headers ) );

			$importer     = new WC_Product_CSV_Importer(
				$csv_file,
				array(
					'parse'   => true,
					'mapping' => $mapping,
				)
			);
			$data         = $importer->import();
			$imported_ids = array_merge( $data['imported'], $data['imported_variations'] );

			$this->assertCount( 2, $data['imported_variations'], 'Expected 2 variations to be imported.' );

			foreach ( $data['imported_variations'] as $variation_id ) {
				$variation = wc_get_product( $variation_id );
				$this->assertInstanceOf( WC_Product_Variation::class, $variation );
				$this->assertEmpty(
					wp_get_object_terms( $variation_id, 'product_cat', array( 'fields' => 'ids' ) ),
					'Imported variations must not be assigned any product category.'
				);
				$this->assertEmpty(
					wp_get_object_terms( $variation_id, 'product_tag', array( 'fields' => 'ids' ) ),
					'Imported variations must not be assigned any product tag.'
				);
			}
		} finally {
			foreach ( $imported_ids as $id ) {
				WC_Helper_Product::delete_product( $id );
			}
		}
	}

	/**
	 * @testdox Re-importing an existing variation with update_existing enabled preserves taxonomy terms attached to it.
	 */
	public function test_reimporting_existing_variation_preserves_attached_terms() {
		// Term creation during import requires the manage_product_terms capability.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$imported_ids = array();
		$term_id      = 0;

		try {
			// Build the header-to-field mapping the way the admin import UI does.
			$csv_file   = __DIR__ . '/variation-category-31815.csv';
			$headers    = ( new WC_Product_CSV_Importer( $csv_file, array( 'parse' => false ) ) )->get_raw_keys();
			$controller = new WC_Product_CSV_Importer_Controller();
			$auto_map   = new ReflectionMethod( $controller, 'auto_map_columns' );
			$auto_map->setAccessible( true );
			$mapping = array_combine( $headers, $auto_map->invoke( $controller, $headers ) );

			$data = ( new WC_Product_CSV_Importer(
				$csv_file,
				array(
					'parse'   => true,
					'mapping' => $mapping,
				)
			) )->import();

			$imported_ids = array_merge( $data['imported'], $data['imported_variations'] );
			$this->assertCount( 2, $data['imported_variations'], 'Expected 2 variations to be imported.' );

			// Simulate an extension attaching a category to an existing variation.
			$inserted     = wp_insert_term( 'Variation Extension Category', 'product_cat' );
			$term_id      = is_wp_error( $inserted ) ? (int) $inserted->get_error_data( 'term_exists' ) : $inserted['term_id'];
			$variation_id = $data['imported_variations'][0];
			wp_set_object_terms( $variation_id, array( $term_id ), 'product_cat' );

			$update = ( new WC_Product_CSV_Importer(
				$csv_file,
				array(
					'parse'           => true,
					'mapping'         => $mapping,
					'update_existing' => true,
				)
			) )->import();

			$this->assertContains( $variation_id, $update['updated'], 'Expected the existing variation to be updated by the re-import.' );
			$this->assertSame(
				array( $term_id ),
				wp_get_object_terms( $variation_id, 'product_cat', array( 'fields' => 'ids' ) ),
				'Terms attached to an existing variation must survive a re-import that updates it.'
			);
		} finally {
			foreach ( $imported_ids as $id ) {
				WC_Helper_Product::delete_product( $id );
			}
			if ( $term_id ) {
				wp_delete_term( $term_id, 'product_cat' );
			}
		}
	}

	/**
	 * @testdox parse_float_field should respect the store's decimal separator setting (issue #38116).
	 * @dataProvider provider_parse_float_field_decimal_separator
	 *
	 * @param string $decimal_sep The store's decimal separator setting.
	 * @param string $value       The raw CSV value to parse.
	 * @param float  $expected    The expected parsed float.
	 */
	public function test_parse_float_field_respects_decimal_separator( string $decimal_sep, string $value, float $expected ) {
		add_filter( 'wc_get_price_decimal_separator', fn() => $decimal_sep );

		$importer = new WC_Product_CSV_Importer( __DIR__ . '/sample.csv' );
		$result   = $importer->parse_float_field( $value );

		$this->assertSame( $expected, $result, "Expected '{$value}' to parse to {$expected} with '{$decimal_sep}' as the decimal separator." );
	}

	/**
	 * Data provider for test_parse_float_field_respects_decimal_separator.
	 *
	 * @return array
	 */
	public function provider_parse_float_field_decimal_separator(): array {
		return array(
			'comma separator, comma value'   => array( ',', '1,5', 1.5 ),
			'comma separator, sub-one value' => array( ',', '0,5', 0.5 ),
			'period separator, period value' => array( '.', '1.5', 1.5 ),
			'comma separator, integer value' => array( ',', '10', 10.0 ),

			// With a period separator the comma is treated as a grouping separator and
			// stripped, mirroring how price fields (which also use wc_format_decimal) behave.
			// A comma-decimal CSV therefore requires the store's separator to be set to comma.
			'period separator, comma value'  => array( '.', '0,5', 5.0 ),
			'period separator, comma+int'    => array( '.', '1,5', 15.0 ),
		);
	}

	/**
	 * @testdox Attribute names with special characters should match existing global attributes on import instead of creating duplicates (issue #28172).
	 */
	public function test_import_matches_existing_attribute_with_special_characters_in_name_28172() {
		// Set admin user to allow term creation.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$attribute_id = wc_create_attribute(
			array(
				'name' => 'ARC Flash > Gloves > CE Category',
				'slug' => 'arc-glove-ce',
			)
		);
		$taxonomy     = wc_attribute_taxonomy_name_by_id( $attribute_id );
		register_taxonomy( $taxonomy, 'product' );
		wp_insert_term( 'Meeny', $taxonomy );

		$csv_file = __DIR__ . '/import-attribute-special-chars-28172-data.csv';
		$args     = array(
			'parse'   => true,
			'mapping' => array(
				'Name'                 => 'name',
				'Type'                 => 'type',
				'Attribute 1 name'     => 'attributes:name1',
				'Attribute 1 value(s)' => 'attributes:value1',
				'Attribute 1 visible'  => 'attributes:visible1',
				'Attribute 1 global'   => 'attributes:taxonomy1',
			),
		);
		$importer = new WC_Product_CSV_Importer( $csv_file, $args );

		$parsed = $importer->get_parsed_data();
		$this->assertSame( 'ARC Flash > Gloves > CE Category', $parsed[0]['raw_attributes'][0]['name'], 'The attribute name should not be HTML-encoded during parsing' );

		$data = $importer->import();
		$this->assertCount( 1, $data['imported'], 'Expected 1 imported product' );
		$this->assertEmpty( $data['failed'], 'Expected 0 failed products' );

		$this->assertSame( 0, wc_attribute_taxonomy_id_by_name( 'arc-flash-gloves-ce-category' ), 'A duplicate attribute should not be created' );

		$product = wc_get_product( $data['imported'][0] );
		$this->assertArrayHasKey( 'pa_arc-glove-ce', $product->get_attributes(), 'The product should use the existing attribute' );

		WC_Helper_Product::delete_product( $product->get_id() );
		wc_delete_attribute( $attribute_id );
	}

	/**
	 * @testdox parse_float_field should return an empty string unchanged.
	 */
	public function test_parse_float_field_returns_empty_string_unchanged() {
		$importer = new WC_Product_CSV_Importer( __DIR__ . '/sample.csv' );

		$this->assertSame( '', $importer->parse_float_field( '' ), 'Empty values should be returned unchanged.' );
	}

	/**
	 * @testdox Date-only "date on sale to" values are stored as end-of-day to match admin behaviour (#35321).
	 */
	public function test_parse_date_on_sale_to_field_date_only_is_end_of_day() {
		$csv_file = __DIR__ . '/sample.csv';
		$importer = new WC_Product_CSV_Importer( $csv_file );

		$this->assertSame( '2099-01-26 23:59:59', $importer->parse_date_on_sale_to_field( '2099-01-26' ) );
		$this->assertSame( '2022-10-25 23:59:59', $importer->parse_date_on_sale_to_field( '2022-10-25' ) );
	}

	/**
	 * @testdox "date on sale to" values that already include a time component are preserved.
	 */
	public function test_parse_date_on_sale_to_field_preserves_time_component() {
		$csv_file = __DIR__ . '/sample.csv';
		$importer = new WC_Product_CSV_Importer( $csv_file );

		$this->assertSame( '2099-01-26 10:30:00', $importer->parse_date_on_sale_to_field( '2099-01-26 10:30:00' ) );
		$this->assertSame( '2099-01-26 10:30', $importer->parse_date_on_sale_to_field( '2099-01-26 10:30' ) );
		$this->assertSame( '2099-01-26T10:30:00Z', $importer->parse_date_on_sale_to_field( '2099-01-26T10:30:00Z' ) );
	}

	/**
	 * @testdox "date on sale to" date-only values that carry a timezone are preserved.
	 */
	public function test_parse_date_on_sale_to_field_preserves_timezone_qualified_date() {
		$csv_file = __DIR__ . '/sample.csv';
		$importer = new WC_Product_CSV_Importer( $csv_file );

		$this->assertSame( '2099-01-26Z', $importer->parse_date_on_sale_to_field( '2099-01-26Z' ) );
		$this->assertSame( '2099-01-26 +02:00', $importer->parse_date_on_sale_to_field( '2099-01-26 +02:00' ) );
	}

	/**
	 * @testdox "date on sale to" values with a colonless time component are preserved.
	 */
	public function test_parse_date_on_sale_to_field_preserves_colonless_time_component() {
		$csv_file = __DIR__ . '/sample.csv';
		$importer = new WC_Product_CSV_Importer( $csv_file );

		$this->assertSame( '20990126T103000', $importer->parse_date_on_sale_to_field( '20990126T103000' ) );
		$this->assertSame( 'January 26, 2099 10am', $importer->parse_date_on_sale_to_field( 'January 26, 2099 10am' ) );
		$this->assertSame( '2099-01-26 10.30', $importer->parse_date_on_sale_to_field( '2099-01-26 10.30' ) );
		// Epoch syntax parses as a relative expression.
		$this->assertSame( '@4073068800', $importer->parse_date_on_sale_to_field( '@4073068800' ) );
	}

	/**
	 * @testdox Relative "date on sale to" expressions are never bumped to end-of-day.
	 */
	public function test_parse_date_on_sale_to_field_preserves_relative_expressions() {
		$csv_file = __DIR__ . '/sample.csv';
		$importer = new WC_Product_CSV_Importer( $csv_file );

		$this->assertSame( 'now', $importer->parse_date_on_sale_to_field( 'now' ) );
		$this->assertSame( '+1 week', $importer->parse_date_on_sale_to_field( '+1 week' ) );
		$this->assertSame( 'tomorrow', $importer->parse_date_on_sale_to_field( 'tomorrow' ) );
	}

	/**
	 * @testdox Date-only "date on sale to" values in non-Y-m-d formats are normalised to Y-m-d end-of-day.
	 */
	public function test_parse_date_on_sale_to_field_alternate_date_formats() {
		$csv_file = __DIR__ . '/sample.csv';
		$importer = new WC_Product_CSV_Importer( $csv_file );

		$this->assertSame( '2099-01-26 23:59:59', $importer->parse_date_on_sale_to_field( '26-01-2099' ) );
		$this->assertSame( '2099-01-26 23:59:59', $importer->parse_date_on_sale_to_field( '2099/01/26' ) );
		$this->assertSame( '2099-01-26 23:59:59', $importer->parse_date_on_sale_to_field( 'January 26, 2099' ) );
	}

	/**
	 * @testdox Date-only "date on sale to" values with a leading weekday name (Excel "Long Date") are bumped to end-of-day.
	 */
	public function test_parse_date_on_sale_to_field_weekday_prefixed_date_only_is_end_of_day() {
		$csv_file = __DIR__ . '/sample.csv';
		$importer = new WC_Product_CSV_Importer( $csv_file );

		$this->assertSame( '2099-01-26 23:59:59', $importer->parse_date_on_sale_to_field( 'Monday, January 26, 2099' ) );
		$this->assertSame( '2099-01-26 23:59:59', $importer->parse_date_on_sale_to_field( 'Mon 26 Jan 2099' ) );
		$this->assertSame( '2099-01-26 23:59:59', $importer->parse_date_on_sale_to_field( 'Monday 26 January 2099' ) );
	}

	/**
	 * @testdox Weekday-prefixed "date on sale to" values with a time, and bare or relative weekdays, are preserved.
	 */
	public function test_parse_date_on_sale_to_field_weekday_prefixed_values_with_time_or_relative_are_preserved() {
		$csv_file = __DIR__ . '/sample.csv';
		$importer = new WC_Product_CSV_Importer( $csv_file );

		$this->assertSame( 'Monday, January 26, 2099 00:00:00', $importer->parse_date_on_sale_to_field( 'Monday, January 26, 2099 00:00:00' ) );
		$this->assertSame( 'Monday, January 26, 2099 10:00', $importer->parse_date_on_sale_to_field( 'Monday, January 26, 2099 10:00' ) );
		$this->assertSame( 'next monday', $importer->parse_date_on_sale_to_field( 'next monday' ) );
		$this->assertSame( 'monday', $importer->parse_date_on_sale_to_field( 'monday' ) );
	}

	/**
	 * @testdox "date on sale to" Unix timestamps are normalised to ISO8601 without being shifted to end-of-day.
	 */
	public function test_parse_date_on_sale_to_field_unix_timestamp_preserved() {
		$csv_file = __DIR__ . '/sample.csv';
		$importer = new WC_Product_CSV_Importer( $csv_file );

		// The Unix timestamp 4073068800 corresponds to 2099-01-26 00:00:00 UTC.
		$this->assertSame( '2099-01-26T00:00:00Z', $importer->parse_date_on_sale_to_field( '4073068800' ) );
	}

	/**
	 * @testdox Empty / invalid "date on sale to" values are returned as null.
	 */
	public function test_parse_date_on_sale_to_field_empty_and_invalid() {
		$csv_file = __DIR__ . '/sample.csv';
		$importer = new WC_Product_CSV_Importer( $csv_file );

		$this->assertNull( $importer->parse_date_on_sale_to_field( '' ) );
		$this->assertNull( $importer->parse_date_on_sale_to_field( 'not-a-date' ) );
	}

	/**
	 * @testdox Blank sale date cells clear the sale dates, so a scheduled sale price applies now.
	 * @testWith ["", "", "", true, true, "10"]
	 *           [null, "", "", true, true, "5"]
	 *           ["5.00", "", "", true, true, "5.00"]
	 *           ["0", "", "", true, true, "0"]
	 *           ["", "not-a-date", " ", false, true, "10"]
	 *           ["5", "\u3000", "\u00a0\f", true, true, "5"]
	 *           ["", "", "", false, true, "10", true]
	 *
	 * @param string|null $sale_price   Sale price cell, or null to omit the column.
	 * @param string      $start_cell   Sale start cell.
	 * @param string      $end_cell     Sale end cell.
	 * @param bool        $clears_start Whether the existing start date is cleared.
	 * @param bool        $clears_end   Whether the existing end date is cleared.
	 * @param string      $price        Expected active price.
	 * @param bool        $custom_start Whether a custom formatter supplies the start date.
	 */
	public function test_import_clears_blank_sale_dates( ?string $sale_price, string $start_cell, string $end_cell, bool $clears_start, bool $clears_end, string $price, bool $custom_start = false ): void {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( '10' );
		$product->set_sale_price( '5' );
		$product->set_date_on_sale_from( '2099-01-01' );
		$product->set_date_on_sale_to( '2099-02-01' );
		$product->save();

		$mapping = array(
			'ID'                     => 'id',
			'Date sale price starts' => 'date_on_sale_from',
			'Date sale price ends'   => 'date_on_sale_to',
		);
		$row     = array( $product->get_id(), $start_cell, $end_cell );
		if ( null !== $sale_price ) {
			$mapping['Sale price'] = 'sale_price';
			$row[]                 = $sale_price;
		}
		$csv = implode( ',', array_keys( $mapping ) ) . "\n\n" . implode( ',', $row ) . "\n";

		$formatter = static function ( $callbacks, $importer ) {
			$column               = array_search( 'date_on_sale_from', $importer->get_mapped_keys(), true );
			$callbacks[ $column ] = static function () {
				return '2099-01-01';
			};
			return $callbacks;
		};
		if ( $custom_start ) {
			add_filter( 'woocommerce_product_importer_formatting_callbacks', $formatter, 10, 2 );
		}
		try {
			for ( $attempt = 0; $attempt < 2; ++$attempt ) {
				$result  = $this->import_csv_rows( $csv, $mapping );
				$updated = wc_get_product( $product->get_id() );

				$this->assertCount( 1, $result['updated'] );
				$this->assertEquals( $clears_start ? null : $product->get_date_on_sale_from( 'edit' ), $updated->get_date_on_sale_from( 'edit' ) );
				$this->assertEquals( $clears_end ? null : $product->get_date_on_sale_to( 'edit' ), $updated->get_date_on_sale_to( 'edit' ) );
				$this->assertSame( $sale_price ?? '5', $updated->get_sale_price( 'edit' ) );
				$this->assertSame( $price, $updated->get_price( 'edit' ) );
			}
		} finally {
			if ( $custom_start ) {
				remove_filter( 'woocommerce_product_importer_formatting_callbacks', $formatter );
			}
		}
	}

	/**
	 * @testdox Blank sale dates still reach overridden date parsers.
	 */
	public function test_import_blank_sale_date_uses_subclass_formatter(): void {
		$file = get_temp_dir() . 'sale-date-import-' . wp_generate_uuid4() . '.csv';
		file_put_contents( $file, "id,sale_price,date_on_sale_from\n1,,\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Temporary CSV fixture.
		try {
			$importer = new class( $file, array( 'parse' => true ) ) extends WC_Product_CSV_Importer {
				/**
				 * Supply a default start date for an empty cell.
				 *
				 * @param string $value CSV field value.
				 * @return string|null
				 */
				public function parse_datetime_field( $value ) {
					return '' === $value ? '2099-03-01' : parent::parse_datetime_field( $value );
				}
			};
			$this->assertSame( '2099-03-01', $importer->get_parsed_data()[0]['date_on_sale_from'] );

			file_put_contents( $file, "id,sale_price,date_on_sale_to\n1,, \n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Temporary CSV fixture.
			$stock = new WC_Product_CSV_Importer( $file, array( 'parse' => true ) );
			$this->assertSame( $stock->parse_date_on_sale_to_field( $stock->get_raw_data()[0][2] ), $stock->get_parsed_data()[0]['date_on_sale_to'], 'Parsed data keeps what the date parser returned.' );
		} finally {
			wp_delete_file( $file );
		}
	}

	/**
	 * @testdox Blank sale date cells also clear the dates through an importer subclass.
	 */
	public function test_import_clears_blank_sale_dates_in_subclass(): void {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( '10' );
		$product->set_sale_price( '5' );
		$product->set_date_on_sale_from( '2099-01-01' );
		$product->set_date_on_sale_to( '2099-02-01' );
		$product->save();

		$file = get_temp_dir() . 'sale-date-import-' . wp_generate_uuid4() . '.csv';
		file_put_contents( $file, "ID,Date sale price starts,Date sale price ends\n" . $product->get_id() . ",,\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Temporary CSV fixture.
		try {
			$importer = new class( $file, array(
				'parse'           => true,
				'update_existing' => true,
				'mapping'         => array(
					'ID'                     => 'id',
					'Date sale price starts' => 'date_on_sale_from',
					'Date sale price ends'   => 'date_on_sale_to',
				),
			) ) extends WC_Product_CSV_Importer {};
			$importer->import();
		} finally {
			wp_delete_file( $file );
		}

		$updated = wc_get_product( $product->get_id() );
		$this->assertNull( $updated->get_date_on_sale_from( 'edit' ) );
		$this->assertNull( $updated->get_date_on_sale_to( 'edit' ) );
		$this->assertSame( '5', $updated->get_price( 'edit' ) );
	}

	/**
	 * @testdox Blank sale date cells do not clear dates that an import filter supplies, or dates on a replacement product.
	 * @testWith ["woocommerce_product_importer_parsed_data"]
	 *           ["woocommerce_product_import_process_item_data"]
	 *           ["woocommerce_product_import_pre_insert_product_object"]
	 *           ["woocommerce_product_import_pre_insert_product_object", false, true]
	 *           ["woocommerce_product_import_pre_insert_product_object", true]
	 *
	 * @param string $hook            Import filter to exercise.
	 * @param bool   $replace_product Whether the filter returns a freshly loaded product.
	 * @param bool   $save_in_filter  Whether the filter saves the product itself.
	 */
	public function test_import_keeps_sale_dates_supplied_by_filters( string $hook, bool $replace_product = false, bool $save_in_filter = false ): void {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( '10' );
		$product->set_sale_price( '5' );
		$product->set_date_on_sale_from( '2099-01-01' );
		$product->set_date_on_sale_to( '2099-02-01' );
		$product->save();

		$filter = static function ( $data ) use ( $replace_product, $save_in_filter ) {
			if ( $data instanceof WC_Product ) {
				if ( $replace_product ) {
					return wc_get_product( $data->get_id() );
				}
				$data->set_date_on_sale_from( '2099-03-01' );
				$data->set_date_on_sale_to( '2099-04-01' );
				if ( $save_in_filter ) {
					$data->save();
				}
				return $data;
			}
			$data['date_on_sale_from'] = '2099-03-01';
			$data['date_on_sale_to']   = '2099-04-01';
			return $data;
		};
		add_filter( $hook, $filter );
		try {
			$this->import_csv_rows(
				"ID,Sale price,Date sale price starts,Date sale price ends\n" . $product->get_id() . ",,,\n",
				array(
					'ID'                     => 'id',
					'Sale price'             => 'sale_price',
					'Date sale price starts' => 'date_on_sale_from',
					'Date sale price ends'   => 'date_on_sale_to',
				)
			);
		} finally {
			remove_filter( $hook, $filter );
		}

		$updated = wc_get_product( $product->get_id() );
		$this->assertSame( $replace_product ? '2099-01-01' : '2099-03-01', $updated->get_date_on_sale_from( 'edit' )->date( 'Y-m-d' ) );
		$this->assertSame( $replace_product ? '2099-02-01' : '2099-04-01', $updated->get_date_on_sale_to( 'edit' )->date( 'Y-m-d' ) );
	}

	/**
	 * @testdox Importing a CSV with a date-only "date sale price ends" stores end-of-day, matching admin (#35321).
	 */
	public function test_import_date_on_sale_to_date_only_is_end_of_day() {
		// Non-UTC zone so any day drift shows up.
		update_option( 'timezone_string', 'Pacific/Auckland' );

		$product = WC_Helper_Product::create_simple_product();
		$product->set_sku( 'issue-35321-sku' );
		$product->set_regular_price( '10.00' );
		$product->save();

		$timed_product = WC_Helper_Product::create_simple_product();
		$timed_product->set_sku( 'issue-35321-timed-sku' );
		$timed_product->set_regular_price( '10.00' );
		$timed_product->save();

		$excel_product = WC_Helper_Product::create_simple_product();
		$excel_product->set_sku( 'issue-35321-excel-sku' );
		$excel_product->set_regular_price( '10.00' );
		$excel_product->save();

		// wp_tempnam() always appends .tmp; the importer requires a .csv/.txt extension.
		$tmp_path = wp_tempnam( 'wc-csv' );
		$csv_path = $tmp_path . '.csv';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Tests rename a tmp file we control.
		rename( $tmp_path, $csv_path );
		$lines = array(
			'"ID","date sale price starts","date sale price ends","Sale price"',
			sprintf( '%d,"2022-10-25","2099-01-26","2.00"', $product->get_id() ),
			sprintf( '%d,"2022-10-25 09:00:00","2099-01-26 10:30:00","2.00"', $timed_product->get_id() ),
			// Excel "Long Date" cell format.
			sprintf( '%d,"Tuesday, October 25, 2022","Monday, January 26, 2099","2.00"', $excel_product->get_id() ),
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Tests write to a tmp file we control.
		file_put_contents( $csv_path, implode( "\n", $lines ) . "\n" );

		$importer = new WC_Product_CSV_Importer(
			$csv_path,
			array(
				'update_existing' => true,
				'parse'           => true,
				'mapping'         => array(
					'ID'                     => 'id',
					'date sale price starts' => 'date_on_sale_from',
					'date sale price ends'   => 'date_on_sale_to',
					'Sale price'             => 'sale_price',
				),
			)
		);
		$importer->import();

		$updated   = wc_get_product( $product->get_id() );
		$date_to   = $updated->get_date_on_sale_to();
		$date_from = $updated->get_date_on_sale_from();

		$this->assertNotNull( $date_to, 'date_on_sale_to should be set' );
		$this->assertNotNull( $date_from, 'date_on_sale_from should be set' );
		$this->assertSame( '23:59:59', $date_to->date( 'H:i:s' ), 'date_on_sale_to should be end-of-day (site-local) to match admin' );
		$this->assertSame( '2099-01-26', $date_to->date( 'Y-m-d' ), 'date_on_sale_to calendar day must not drift in a non-UTC site timezone' );
		$this->assertSame( '00:00:00', $date_from->date( 'H:i:s' ), 'date_on_sale_from should remain start-of-day' );
		$this->assertSame( '2022-10-25', $date_from->date( 'Y-m-d' ) );

		$updated_timed   = wc_get_product( $timed_product->get_id() );
		$timed_date_to   = $updated_timed->get_date_on_sale_to();
		$timed_date_from = $updated_timed->get_date_on_sale_from();

		$this->assertNotNull( $timed_date_to, 'timed date_on_sale_to should be set' );
		$this->assertNotNull( $timed_date_from, 'timed date_on_sale_from should be set' );
		$this->assertSame( '2099-01-26 10:30:00', $timed_date_to->date( 'Y-m-d H:i:s' ), 'explicit end time must be preserved site-local, not bumped to end-of-day' );
		$this->assertSame( '2022-10-25 09:00:00', $timed_date_from->date( 'Y-m-d H:i:s' ), 'explicit start time must be preserved site-local' );

		$updated_excel = wc_get_product( $excel_product->get_id() );
		$this->assertSame( '2099-01-26 23:59:59', $updated_excel->get_date_on_sale_to()->date( 'Y-m-d H:i:s' ), 'weekday-prefixed date-only end date must be bumped to end-of-day' );
		$this->assertSame( '2022-10-25 00:00:00', $updated_excel->get_date_on_sale_from()->date( 'Y-m-d H:i:s' ) );

		WC_Helper_Product::delete_product( $product->get_id() );
		WC_Helper_Product::delete_product( $timed_product->get_id() );
		WC_Helper_Product::delete_product( $excel_product->get_id() );
		wp_delete_file( $csv_path );
	}

	/**
	 * @testdox Re-importing the same CSV leaves the sale-end timestamp and the pending end-sale action unchanged.
	 */
	public function test_import_date_on_sale_to_reimport_is_idempotent() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_sku( 'issue-35321-idempotent-sku' );
		$product->set_regular_price( '10.00' );
		$product->save();

		// wp_tempnam() always appends .tmp; the importer requires a .csv/.txt extension.
		$tmp_path = wp_tempnam( 'wc-csv' );
		$csv_path = $tmp_path . '.csv';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Tests rename a tmp file we control.
		rename( $tmp_path, $csv_path );
		$lines = array(
			'"ID","date sale price starts","date sale price ends","Sale price"',
			sprintf( '%d,"2022-10-25","2099-01-26","2.00"', $product->get_id() ),
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Tests write to a tmp file we control.
		file_put_contents( $csv_path, implode( "\n", $lines ) . "\n" );

		$make_importer = function () use ( $csv_path ) {
			return new WC_Product_CSV_Importer(
				$csv_path,
				array(
					'update_existing' => true,
					'parse'           => true,
					'mapping'         => array(
						'ID'                     => 'id',
						'date sale price starts' => 'date_on_sale_from',
						'date sale price ends'   => 'date_on_sale_to',
						'Sale price'             => 'sale_price',
					),
				)
			);
		};

		// Args and group per wc_schedule_product_sale_events() in wc-product-functions.php.
		$pending_end_actions = function () use ( $product ) {
			return as_get_scheduled_actions(
				array(
					'hook'     => 'wc_product_end_scheduled_sale',
					'args'     => array( 'product_id' => $product->get_id() ),
					'group'    => 'woocommerce-sales',
					'status'   => ActionScheduler_Store::STATUS_PENDING,
					'per_page' => 10,
				),
				'ids'
			);
		};

		$make_importer()->import();
		$first = wc_get_product( $product->get_id() )->get_date_on_sale_to();

		$this->assertNotNull( $first, 'date_on_sale_to should be set after the first import' );
		$this->assertSame( '23:59:59', $first->date( 'H:i:s' ) );
		$first_timestamp = $first->getTimestamp();
		$this->assertCount( 1, $pending_end_actions(), 'exactly one pending end-sale action after the first import' );

		$make_importer()->import();
		$second = wc_get_product( $product->get_id() )->get_date_on_sale_to();

		$this->assertSame( $first_timestamp, $second->getTimestamp(), 're-import must not change the stored sale-end timestamp' );
		$this->assertSame( '23:59:59', $second->date( 'H:i:s' ), 'the end-of-day bump must not compound on re-import' );
		$this->assertCount( 1, $pending_end_actions(), 'still exactly one pending end-sale action after re-import' );

		WC_Helper_Product::delete_product( $product->get_id() );
		wp_delete_file( $csv_path );
	}

	/**
	 * @testdox Re-importing a date-only value stored as midnight before the fix moves it to 23:59:59 and reschedules the end-sale action (#35321).
	 */
	public function test_import_date_on_sale_to_first_reimport_after_upgrade_is_not_a_noop() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_sku( 'issue-35321-upgrade-sku' );
		$product->set_regular_price( '10.00' );
		// Midnight is what the importer stored for a date-only value before the fix.
		$product->set_date_on_sale_to( '2099-01-26 00:00:00' );
		$product->save();

		$pending_end_actions = function () use ( $product ) {
			return as_get_scheduled_actions(
				array(
					'hook'     => 'wc_product_end_scheduled_sale',
					'args'     => array( 'product_id' => $product->get_id() ),
					'group'    => 'woocommerce-sales',
					'status'   => ActionScheduler_Store::STATUS_PENDING,
					'per_page' => 10,
				),
				'ids'
			);
		};

		$before = wc_get_product( $product->get_id() )->get_date_on_sale_to();
		$this->assertSame( '00:00:00', $before->date( 'H:i:s' ), 'the pre-upgrade value should start at midnight' );

		// wp_tempnam() always appends .tmp; the importer requires a .csv/.txt extension.
		$tmp_path = wp_tempnam( 'wc-csv' );
		$csv_path = $tmp_path . '.csv';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Tests rename a tmp file we control.
		rename( $tmp_path, $csv_path );
		$lines = array(
			'"ID","date sale price ends","Sale price"',
			sprintf( '%d,"2099-01-26","2.00"', $product->get_id() ),
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Tests write to a tmp file we control.
		file_put_contents( $csv_path, implode( "\n", $lines ) . "\n" );

		$importer = new WC_Product_CSV_Importer(
			$csv_path,
			array(
				'update_existing' => true,
				'parse'           => true,
				'mapping'         => array(
					'ID'                   => 'id',
					'date sale price ends' => 'date_on_sale_to',
					'Sale price'           => 'sale_price',
				),
			)
		);
		$importer->import();

		$after = wc_get_product( $product->get_id() )->get_date_on_sale_to();

		$this->assertNotNull( $after, 'date_on_sale_to should still be set after the re-import' );
		$this->assertSame( '23:59:59', $after->date( 'H:i:s' ), 'the same date-only value re-imported after upgrade should move to end-of-day' );
		$this->assertSame( '2099-01-26', $after->date( 'Y-m-d' ), 'the calendar day should not change' );
		$this->assertNotSame( $before->getTimestamp(), $after->getTimestamp(), 'the stored timestamp must change: this re-import is not a no-op' );
		$this->assertCount( 1, $pending_end_actions(), 'exactly one pending end-sale action after the re-import, rescheduled for the new end-of-day time' );

		WC_Helper_Product::delete_product( $product->get_id() );
		wp_delete_file( $csv_path );
	}

	/**
	 * @testdox Constructing the importer with a CSV file that cannot be opened should fail with a clear error.
	 */
	public function test_unopenable_csv_file_fails_with_clear_error() {
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'Unable to open the CSV file, please try again with a new file.' );

		new WC_Product_CSV_Importer( __DIR__ . '/does-not-exist.csv' );
	}

	/**
	 * @testdox Importing an empty CSV file should yield empty keys and data instead of fataling.
	 */
	public function test_empty_csv_file_yields_empty_keys_and_data() {
		$empty_csv = sys_get_temp_dir() . '/empty-import.csv';
		file_put_contents( $empty_csv, '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.

		try {
			$importer = new WC_Product_CSV_Importer( $empty_csv );

			$this->assertSame( array(), $importer->get_raw_keys(), 'An empty CSV file should produce no raw keys' );
			$this->assertSame( array(), $importer->get_raw_data(), 'An empty CSV file should produce no raw data' );
		} finally {
			unlink( $empty_csv ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- test fixture.
		}
	}

	/**
	 * @testdox adjust_character_encoding should convert values from the configured encoding to UTF-8 (issue #38541).
	 * @dataProvider provider_adjust_character_encoding
	 *
	 * @param string $encoding The configured character encoding.
	 * @param string $value    The raw value expressed in that encoding.
	 * @param string $expected The expected UTF-8 value.
	 */
	public function test_adjust_character_encoding_converts_to_utf8( string $encoding, string $value, string $expected ) {
		if ( ! function_exists( 'mb_convert_encoding' ) ) {
			$this->markTestSkipped( 'The mbstring extension is required for this test.' );
		}

		$importer = new WC_Product_CSV_Importer( __DIR__ . '/sample.csv', array( 'character_encoding' => $encoding ) );

		$method = new ReflectionMethod( WC_Product_CSV_Importer::class, 'adjust_character_encoding' );
		$method->setAccessible( true );

		$this->assertSame(
			$expected,
			$method->invoke( $importer, $value ),
			"Expected a '{$encoding}' value to be converted to UTF-8."
		);
	}

	/**
	 * Data provider for test_adjust_character_encoding_converts_to_utf8.
	 *
	 * The é character is the single byte 0xE9 in both ISO-8859-1 and Windows-1252, and the
	 * two-byte sequence 0xC3 0xA9 in UTF-8.
	 *
	 * @return array
	 */
	public function provider_adjust_character_encoding(): array {
		return array(
			'UTF-8 is returned unchanged' => array( 'UTF-8', 'Café', 'Café' ),
			'ISO-8859-1 is converted'     => array( 'ISO-8859-1', "Caf\xE9", 'Café' ),
			'Windows-1252 is converted'   => array( 'Windows-1252', "Caf\xE9", 'Café' ),
		);
	}

	/**
	 * @testdox CSV import creates products with normalized customs values.
	 */
	public function test_import_creates_customs_values(): void {
		$result = $this->import_customs_csv( "Type,SKU,Name,commodity_code,country_of_origin,customs_description\nsimple,customs-create,Customs product,0901%210010,ro,\"Salt & pepper, 20%Acrylic\"\n" );

		$this->assertEmpty( $result['failed'], 'Valid customs values should be imported.' );
		$this->assertCount( 1, $result['imported'], 'The customs row should create one product.' );
		$product = wc_get_product( $result['imported'][0] );
		$this->assertSame( '0901210010', $product->get_customs_commodity_code( 'edit' ), 'Commodity codes should keep every digit and remove punctuation.' );
		$this->assertSame( 'RO', $product->get_customs_country_of_origin( 'edit' ), 'Origin codes should be normalized.' );
		$this->assertSame( 'Salt & pepper, 20%Acrylic', $product->get_customs_description( 'edit' ), 'The description should not be entity-encoded or lose percent sequences.' );
	}

	/**
	 * @testdox Customs formatting callbacks can change the commodity code before it is validated.
	 */
	public function test_customs_formatting_callback_can_change_code(): void {
		$received_code = null;
		add_filter(
			'woocommerce_product_importer_formatting_callbacks',
			static function ( $callbacks, $importer ) use ( &$received_code ) {
				$index               = array_search( 'customs_commodity_code', $importer->get_mapped_keys(), true );
				$callbacks[ $index ] = static function ( $value ) use ( &$received_code ) {
					$received_code = $value;
					return '0201.10';
				};
				return $callbacks;
			},
			10,
			2
		);

		$result = $this->import_customs_csv( "Type,SKU,Name,commodity_code\nsimple,customs-filtered,Customs product,0901%210010\n" );

		$this->assertSame( '0901%210010', $received_code, 'Formatting callbacks should receive the raw cell value.' );
		$this->assertEmpty( $result['failed'], 'A valid formatting callback result should be imported.' );
		$this->assertCount( 1, $result['imported'], 'The filtered customs row should create one product.' );
		$this->assertSame( '020110', wc_get_product( $result['imported'][0] )->get_customs_commodity_code( 'edit' ), 'The formatting callback result should still be honored and validated.' );
	}

	/**
	 * @testdox Omitted CSV customs columns leave existing values unchanged.
	 */
	public function test_import_preserves_omitted_customs_values(): void {
		$product = $this->create_product_with_customs();

		$result = $this->import_customs_csv( "ID,Name,country_of_origin\n{$product->get_id()},Updated name,\n", array( 'update_existing' => true ) );

		$this->assertSame( array( $product->get_id() ), $result['updated'], 'The row should update the existing product.' );
		$product = wc_get_product( $product->get_id() );
		$this->assertSame( 'Updated name', $product->get_name(), 'The row should update the product name.' );
		$this->assertSame( '010121', $product->get_customs_commodity_code( 'edit' ), 'An omitted commodity code column must not change the stored value.' );
		$this->assertNull( $product->get_customs_country_of_origin( 'edit' ), 'The blank mapped origin cell should clear the stored value.' );
		$this->assertSame( 'Cotton shirt', $product->get_customs_description( 'edit' ), 'An omitted description column must not change the stored value.' );
	}

	/**
	 * @testdox CSV customs descriptions escaped by the exporter are unescaped on import.
	 */
	public function test_import_unescapes_customs_description(): void {
		$result = $this->import_customs_csv( "Type,SKU,Name,customs_description\nsimple,customs-escaped,Customs product,'-Cotton shirt\n" );

		$this->assertEmpty( $result['failed'], 'The escaped description should be imported.' );
		$this->assertCount( 1, $result['imported'], 'The row should create one product.' );
		$this->assertSame( '-Cotton shirt', wc_get_product( $result['imported'][0] )->get_customs_description( 'edit' ), 'The exporter escape prefix should be removed.' );
	}

	/**
	 * @testdox Invalid customs data rejects the entire product update.
	 * @testWith ["country_of_origin", "XX"]
	 *
	 * @param string $header Invalid customs column.
	 * @param string $value Invalid value.
	 */
	public function test_invalid_customs_rejects_product_update( string $header, string $value ): void {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_name( 'Original name' );
		$product->save();

		$result = $this->import_customs_csv( "ID,Name,{$header}\n{$product->get_id()},Changed name,{$value}\n", array( 'update_existing' => true ) );

		$this->assertEmpty( $result['updated'], 'An invalid customs row must not update the product.' );
		$this->assertCount( 1, $result['failed'], 'Each invalid row should have an import error.' );
		$this->assertNotEmpty( $result['failed'][0]->get_error_message(), 'The failed row should explain its invalid value.' );
		$this->assertStringContainsString( (string) $product->get_id(), $result['failed'][0]->get_error_data()['row'], 'The error should identify the failed row.' );
		$this->assertSame( 'Original name', wc_get_product( $product->get_id() )->get_name(), 'Other submitted fields must remain unchanged.' );
	}

	/**
	 * @testdox Invalid customs rows are not saved and do not stop following valid rows.
	 */
	public function test_invalid_customs_row_does_not_stop_import(): void {
		$result = $this->import_customs_csv( "Type,SKU,Name,commodity_code\nsimple,customs-invalid,Invalid customs,ABC123\nsimple,customs-valid,Valid customs,010121\n" );

		$this->assertCount( 1, $result['failed'], 'The invalid row should be reported.' );
		$this->assertCount( 1, $result['imported'], 'The following valid row should still import.' );
		$this->assertSame( 0, wc_get_product_id_by_sku( 'customs-invalid' ), 'The invalid row must not be saved.' );
	}

	/**
	 * @testdox Invalid customs values added by the process item data filter reject the row.
	 */
	public function test_filtered_invalid_customs_rejects_row(): void {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_name( 'Original product' );
		$product->save();
		add_filter(
			'woocommerce_product_import_process_item_data',
			static function ( $data ) {
				$data['customs_country_of_origin'] = 'XX';
				return $data;
			}
		);

		$result = $this->import_customs_csv( "ID,Name,country_of_origin\n{$product->get_id()},Changed product,US\n", array( 'update_existing' => true ) );

		$this->assertCount( 1, $result['failed'], 'Invalid filtered customs data should reject the row.' );
		$this->assertSame( 'Original product', wc_get_product( $product->get_id() )->get_name(), 'The original product name should remain unchanged.' );
	}

	/**
	 * Create a simple product with every customs field set.
	 *
	 * @return WC_Product
	 */
	private function create_product_with_customs(): WC_Product {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_props(
			array(
				'customs_commodity_code'    => '010121',
				'customs_country_of_origin' => 'RO',
				'customs_description'       => 'Cotton shirt',
			)
		);
		$product->save();

		return $product;
	}

	/**
	 * Import a temporary CSV using the customs column mappings.
	 *
	 * @param string $csv CSV contents.
	 * @param array  $args Import options.
	 * @return array Import results.
	 */
	private function import_customs_csv( string $csv, array $args = array() ): array {
		$file = get_temp_dir() . 'customs-import-' . wp_generate_uuid4() . '.csv';
		file_put_contents( $file, $csv ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Temporary CSV fixture.

		try {
			$sut = new WC_Product_CSV_Importer(
				$file,
				array_merge(
					array(
						'parse'   => true,
						'mapping' => array(
							'ID'                  => 'id',
							'Type'                => 'type',
							'SKU'                 => 'sku',
							'Name'                => 'name',
							'commodity_code'      => 'customs_commodity_code',
							'country_of_origin'   => 'customs_country_of_origin',
							'customs_description' => 'customs_description',
						),
					),
					$args
				)
			);
			return $sut->import();
		} finally {
			wp_delete_file( $file );
		}
	}

	/**
	 * Import temporary CSV contents, by default with "Update existing products" enabled.
	 *
	 * @param string     $csv             CSV contents.
	 * @param array|null $mapping         Column mapping, or null for ID, Type, SKU and Name.
	 * @param bool       $update_existing Whether existing products are updated.
	 * @return array Import results.
	 */
	private function import_csv_rows( string $csv, ?array $mapping = null, bool $update_existing = true ): array {
		$file = get_temp_dir() . 'product-import-' . wp_generate_uuid4() . '.csv';
		file_put_contents( $file, $csv ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Temporary CSV fixture.

		try {
			$importer = new WC_Product_CSV_Importer(
				$file,
				array(
					'parse'           => true,
					'update_existing' => $update_existing,
					'mapping'         => $mapping ?? array(
						'ID'   => 'id',
						'Type' => 'type',
						'SKU'  => 'sku',
						'Name' => 'name',
					),
				)
			);

			return $importer->import();
		} finally {
			wp_delete_file( $file );
		}
	}

	/**
	 * @testdox Should update the product matched by SKU when a row's ID does not exist on the site and existing products are being updated.
	 */
	public function test_import_falls_back_to_sku_when_id_does_not_exist_40274(): void {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_sku( 'IMPORT-40274-A' );
		$product->set_name( 'Original name' );
		$product->save();

		$missing_id = $product->get_id() + 1000;
		$csv        = "ID,Type,SKU,Name\n{$missing_id},simple,IMPORT-40274-A,Updated by SKU\n" . ( $missing_id + 1 ) . ",simple,IMPORT-40274-NONE,Row with no match\n";

		$data = $this->import_csv_rows( $csv );

		$this->assertSame( array( $product->get_id() ), $data['updated'], 'The row with a missing ID updates the product matched by SKU' );
		$this->assertEmpty( $data['failed'], 'A row whose ID is missing but whose SKU exists must not fail' );
		$this->assertEmpty( $data['imported'], 'An update import never creates products' );
		$this->assertCount( 1, $data['skipped'], 'A row matching neither ID nor SKU is still skipped' );
		$this->assertSame( 'No matching product exists to update.', $data['skipped'][0]->get_error_message(), 'The skipped row says nothing matched' );
		$this->assertSame( 'Updated by SKU', wc_get_product( $product->get_id() )->get_name(), 'The matched product gets the row\'s data' );
		$this->assertSame( 0, wc_get_product_id_by_sku( 'IMPORT-40274-NONE' ), 'The unmatched row creates no product' );
	}

	/**
	 * @testdox Should explain the conflict when a row's ID and SKU point at two different existing products.
	 */
	public function test_import_explains_id_and_sku_conflict_40274(): void {
		$matched_by_id = WC_Helper_Product::create_simple_product();
		$matched_by_id->set_sku( 'IMPORT-40274-B' );
		$matched_by_id->save();

		$owns_sku = WC_Helper_Product::create_simple_product();
		$owns_sku->set_sku( 'IMPORT-40274-C' );
		$owns_sku->save();

		$csv = "ID,Type,SKU,Name\n{$matched_by_id->get_id()},simple,IMPORT-40274-C,Conflicting row\n";

		$data = $this->import_csv_rows( $csv );

		$this->assertEmpty( $data['updated'], 'A conflicting row updates nothing' );
		$this->assertCount( 1, $data['failed'], 'A conflicting row fails' );
		$message = $data['failed'][0]->get_error_message();
		$this->assertStringContainsString( 'Invalid or duplicated SKU.', $message, 'The original error is kept' );
		$this->assertStringContainsString( sprintf( 'matches product #%d', $matched_by_id->get_id() ), $message, 'The hint names the product matched by ID' );
		$this->assertStringContainsString( sprintf( 'belongs to product #%d', $owns_sku->get_id() ), $message, 'The hint names the product that owns the SKU' );
		$this->assertSame( 'IMPORT-40274-B', wc_get_product( $matched_by_id->get_id() )->get_sku(), 'The product matched by ID keeps its own SKU' );
	}

	/**
	 * @testdox Should update a variation matched by SKU when its ID does not exist and its parent resolves.
	 */
	public function test_import_falls_back_to_sku_for_variation_rows_40274(): void {
		$parent = WC_Helper_Product::create_variation_product();
		$parent->set_sku( 'IMPORT-40274-PARENT' );
		$parent->save();
		$variation = wc_get_product( $parent->get_children()[0] );
		$variation->set_sku( 'IMPORT-40274-VAR' );
		$variation->save();

		$missing_id = $variation->get_id() + 1000;
		$csv        = "ID,Type,SKU,Regular price,Parent\n{$missing_id},variation,IMPORT-40274-VAR,42,IMPORT-40274-PARENT\n";

		$data = $this->import_csv_rows(
			$csv,
			array(
				'ID'            => 'id',
				'Type'          => 'type',
				'SKU'           => 'sku',
				'Regular price' => 'regular_price',
				'Parent'        => 'parent_id',
			)
		);

		$this->assertSame( array( $variation->get_id() ), $data['updated'], 'The variation row updates the variation matched by SKU' );
		$this->assertEmpty( $data['failed'], 'A variation row with a valid parent does not fail' );
		$updated = wc_get_product( $variation->get_id() );
		$this->assertSame( '42', $updated->get_regular_price(), 'The matched variation gets the row\'s price' );
		$this->assertSame( $parent->get_id(), $updated->get_parent_id(), 'The variation must stay attached to its parent' );
	}

	/**
	 * @testdox Should fail a variation row whose parent cannot be found instead of detaching the variation.
	 */
	public function test_import_fails_variation_row_with_missing_parent_40274(): void {
		$parent = WC_Helper_Product::create_variation_product();
		$parent->set_sku( 'IMPORT-40274-PARENT-B' );
		$parent->save();
		$variation = wc_get_product( $parent->get_children()[0] );
		$variation->set_sku( 'IMPORT-40274-VAR-B' );
		$variation->save();
		$original_name = $variation->get_name();

		$missing_id = $variation->get_id() + 1000;
		$csv        = "ID,Type,SKU,Name,Parent\n{$missing_id},variation,IMPORT-40274-VAR-B,Renamed variation,id:" . ( $missing_id + 1 ) . "\n";

		$data = $this->import_csv_rows(
			$csv,
			array(
				'ID'     => 'id',
				'Type'   => 'type',
				'SKU'    => 'sku',
				'Name'   => 'name',
				'Parent' => 'parent_id',
			)
		);

		$this->assertEmpty( $data['updated'], 'A row with a missing parent updates nothing' );
		$this->assertCount( 1, $data['failed'], 'A row with a missing parent fails' );
		$this->assertStringContainsString( 'parent does not exist', $data['failed'][0]->get_error_message(), 'The failure names the missing parent' );
		$unchanged = wc_get_product( $variation->get_id() );
		$this->assertSame( $parent->get_id(), $unchanged->get_parent_id(), 'A failed row must not change the parent' );
		$this->assertSame( $original_name, $unchanged->get_name(), 'A failed row must not change the name' );
	}

	/**
	 * @testdox Should not match a row to a product of the other post type by SKU, so nothing is converted.
	 */
	public function test_import_sku_fallback_refuses_variation_to_simple_match_40274(): void {
		$simple = WC_Helper_Product::create_simple_product();
		$simple->set_sku( 'IMPORT-40274-SIMPLE' );
		$simple->save();

		$missing_id = $simple->get_id() + 1000;
		$csv        = "ID,Type,SKU,Name\n{$missing_id},variation,IMPORT-40274-SIMPLE,Should stay a simple product\n";

		$data = $this->import_csv_rows( $csv );

		$this->assertEmpty( $data['updated'], 'A variation row must not update a simple product' );
		$this->assertCount( 1, $data['failed'], 'A variation row for a simple product fails' );
		$this->assertStringContainsString( 'Invalid or duplicated SKU.', $data['failed'][0]->get_error_message(), 'The row fails on the SKU the simple product owns' );
		$this->assertSame( 'product', get_post_type( $simple->get_id() ), 'The simple product must not be converted to a variation' );
	}

	/**
	 * @testdox Should not match by SKU when the type the row would save differs from the matched product's type.
	 */
	public function test_import_sku_fallback_refuses_other_saved_types_40274(): void {
		$parent = WC_Helper_Product::create_variation_product();
		$parent->set_sku( 'IMPORT-40274-TYPE-PARENT' );
		$parent->save();
		$variation = wc_get_product( $parent->get_children()[0] );
		$variation->set_sku( 'IMPORT-40274-TYPE-VAR' );
		$variation->save();

		$missing_id = $variation->get_id() + 1000;
		$csv        = "ID,Type,SKU,Name\n" .
			"{$missing_id},,IMPORT-40274-TYPE-VAR,Empty type saves as simple\n" .
			( $missing_id + 1 ) . ",simple,IMPORT-40274-TYPE-PARENT,Simple row for a variable product\n";

		$data = $this->import_csv_rows( $csv );

		$this->assertEmpty( $data['updated'], 'Neither row may update the product matched by SKU' );
		$this->assertCount( 2, $data['failed'], 'Both rows fail' );
		$this->assertSame( 'Invalid product.', $data['failed'][0]->get_error_message(), 'The empty-type row fails on its missing ID' );
		$this->assertSame( 'Invalid product.', $data['failed'][1]->get_error_message(), 'The simple row fails on its missing ID' );
		$this->assertSame( 'product_variation', get_post_type( $variation->get_id() ), 'The variation must not be converted to a simple product' );
		$this->assertSame( ProductType::VARIABLE, WC_Product_Factory::get_product_type( $parent->get_id() ), 'The variable product must not be converted to a simple product' );
	}

	/**
	 * @testdox Should not use the first column as the SKU when the file has no SKU column.
	 */
	public function test_import_without_sku_column_does_not_use_first_column_as_sku_40274(): void {
		$csv = "ID,Type,Name\n987654,simple,Product without a SKU column\n";

		$data = $this->import_csv_rows(
			$csv,
			array(
				'ID'   => 'id',
				'Type' => 'type',
				'Name' => 'name',
			),
			false
		);

		$this->assertCount( 1, $data['imported'], 'The row is imported as a new product' );
		$this->assertSame( '', wc_get_product( $data['imported'][0] )->get_sku(), 'The ID must not be saved as the SKU' );
	}

	/**
	 * @testdox Should match by SKU when the SKU cell has surrounding spaces, as the saved SKU is trimmed too.
	 */
	public function test_import_sku_fallback_trims_the_row_sku_40274(): void {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_sku( 'IMPORT-40274-TRIM' );
		$product->save();

		$missing_id = $product->get_id() + 1000;
		$csv        = "ID,Type,SKU,Name\n{$missing_id},simple,\" IMPORT-40274-TRIM \",Updated by trimmed SKU\n";

		$data = $this->import_csv_rows( $csv );

		$this->assertSame( array( $product->get_id() ), $data['updated'], 'The padded SKU matches the product' );
		$this->assertSame( 'Updated by trimmed SKU', wc_get_product( $product->get_id() )->get_name(), 'The matched product gets the row\'s data' );
	}

	/**
	 * @testdox Should match each row by its own SKU when the file repeats a missing ID, so one product is not updated twice.
	 */
	public function test_import_sku_fallback_does_not_reuse_mapping_for_repeated_ids_40274(): void {
		$product_a = WC_Helper_Product::create_simple_product();
		$product_a->set_sku( 'IMPORT-40274-REPEAT-A' );
		$product_a->set_name( 'Original A' );
		$product_a->save();

		$product_c = WC_Helper_Product::create_simple_product();
		$product_c->set_sku( 'IMPORT-40274-REPEAT-C' );
		$product_c->save();
		wp_set_object_terms( $product_c->get_id(), 'import-40274-kept-tag', 'product_tag' );

		$id_one = $product_c->get_id() + 1000;
		$id_two = $id_one + 1;
		$csv    = "ID,Type,SKU,Name\n" .
			"{$id_one},simple,IMPORT-40274-REPEAT-A,Title A\n" .
			"{$id_one},simple,IMPORT-40274-REPEAT-B,Title B\n" .
			"{$id_two},simple,IMPORT-40274-REPEAT-C,Title C\n" .
			"{$id_two},variation,IMPORT-40274-REPEAT-C,Title C\n";

		$data = $this->import_csv_rows( $csv );

		$this->assertSame( array( $product_a->get_id(), $product_c->get_id() ), $data['updated'], 'Only the rows whose own SKU matches update a product' );
		$this->assertCount( 1, $data['skipped'], 'The repeated ID with an unknown SKU is skipped' );
		$this->assertSame( 'No matching product exists to update.', $data['skipped'][0]->get_error_message(), 'The unknown SKU matches nothing' );
		$this->assertCount( 1, $data['failed'], 'The repeated ID with a variation type is refused' );
		$updated_a = wc_get_product( $product_a->get_id() );
		$this->assertSame( 'Title A', $updated_a->get_name(), 'Product A keeps the first row\'s name' );
		$this->assertSame( 'IMPORT-40274-REPEAT-A', $updated_a->get_sku(), 'Product A keeps its SKU' );
		$this->assertSame( 'product', get_post_type( $product_c->get_id() ), 'The simple product must not be converted to a variation' );
		$this->assertTrue( has_term( 'import-40274-kept-tag', 'product_tag', $product_c->get_id() ), 'The simple product keeps its tags' );
	}

	/**
	 * @testdox Should fail a variation row with an unusable parent, or an ID that is not a product, before converting the post its ID points at.
	 */
	public function test_import_checks_variation_parent_before_converting_the_product_40274(): void {
		$simple = WC_Helper_Product::create_simple_product();
		$simple->set_sku( 'IMPORT-40274-PARENT-CHECK' );
		$simple->save();
		wp_set_object_terms( $simple->get_id(), 'import-40274-parent-check-tag', 'product_tag' );
		$blank_parent = WC_Helper_Product::create_simple_product();
		$page         = self::factory()->post->create( array( 'post_type' => 'page' ) );

		$csv = "ID,Type,SKU,Name,Parent\n" .
			"{$simple->get_id()},variation,,Should stay simple,id:" . ( $simple->get_id() + 1000 ) . "\n" .
			"{$blank_parent->get_id()},variation,,Should stay simple too,\n" .
			"{$page},variation,IMPORT-40274-PARENT-CHECK,Should stay a page,\n";

		$data = $this->import_csv_rows(
			$csv,
			array(
				'ID'     => 'id',
				'Type'   => 'type',
				'SKU'    => 'sku',
				'Name'   => 'name',
				'Parent' => 'parent_id',
			)
		);

		$this->assertCount( 3, $data['failed'], 'Each variation row fails' );
		$this->assertSame( 'woocommerce_product_importer_missing_variation_parent_id', $data['failed'][0]->get_error_code(), 'The row fails on its missing parent' );
		$this->assertSame( 'woocommerce_product_importer_missing_variation_parent_id', $data['failed'][1]->get_error_code(), 'A product turning into a variation needs a parent' );
		$this->assertSame( 'woocommerce_product_csv_importer_invalid_id', $data['failed'][2]->get_error_code(), 'A post that is not a product is refused' );
		$this->assertSame( 'product', get_post_type( $simple->get_id() ), 'The product must not be converted to a variation' );
		$this->assertSame( 'product', get_post_type( $blank_parent->get_id() ), 'The product with a blank Parent cell must not be converted' );
		$this->assertSame( 'page', get_post_type( $page ), 'The page must not be converted to a variation' );
		$this->assertTrue( has_term( 'import-40274-parent-check-tag', 'product_tag', $simple->get_id() ), 'The product keeps its tags' );
	}

	/**
	 * @testdox Should fail an update row whose parent is not an existing variable product instead of moving the variation.
	 */
	public function test_import_update_requires_an_existing_variable_parent_40274(): void {
		$parent = WC_Helper_Product::create_variation_product();
		$parent->set_sku( 'IMPORT-40274-REAL-PARENT' );
		$parent->save();
		$children = $parent->get_children();

		$simple = WC_Helper_Product::create_simple_product();
		$simple->set_sku( 'IMPORT-40274-SIMPLE-PARENT' );
		$simple->save();

		$placeholder = WC_Helper_Product::create_variation_product();
		wp_update_post(
			array(
				'ID'          => $placeholder->get_id(),
				'post_status' => 'importing',
			)
		);

		$first  = wc_get_product( $children[0] );
		$second = wc_get_product( $children[1] );
		$third  = wc_get_product( $children[2] );
		$csv    = "ID,Type,SKU,Name,Parent\n" .
			"{$first->get_id()},variation,{$first->get_sku()},Unknown parent,IMPORT-40274-NO-SUCH-PARENT\n" .
			"{$second->get_id()},variation,{$second->get_sku()},Simple parent,IMPORT-40274-SIMPLE-PARENT\n" .
			"{$third->get_id()},variation,{$third->get_sku()},Importing parent,id:{$placeholder->get_id()}\n" .
			",variation,IMPORT-40274-NEW-VARIATION,New variation,IMPORT-40274-NO-SUCH-PARENT\n";

		$data = $this->import_csv_rows(
			$csv,
			array(
				'ID'     => 'id',
				'Type'   => 'type',
				'SKU'    => 'sku',
				'Name'   => 'name',
				'Parent' => 'parent_id',
			)
		);

		$this->assertEmpty( $data['updated'], 'No variation may be moved' );
		$this->assertCount( 3, $data['failed'], 'Each row fails' );
		$this->assertSame( 'woocommerce_product_importer_variation_parent_not_variable', $data['failed'][0]->get_error_code(), 'An unknown parent SKU is refused' );
		$this->assertSame( 'woocommerce_product_importer_variation_parent_not_variable', $data['failed'][1]->get_error_code(), 'A simple parent is refused' );
		$this->assertSame( 'woocommerce_product_importer_variation_parent_not_variable', $data['failed'][2]->get_error_code(), 'A variable parent still being imported is refused' );
		$this->assertCount( 1, $data['skipped'], 'A new variation with an unresolved parent SKU is skipped.' );
		$this->assertStringContainsString( 'IMPORT-40274-NO-SUCH-PARENT', $data['skipped'][0]->get_error_message(), 'The reason names the unresolved SKU.' );
		$this->assertSame( $parent->get_id(), wc_get_product( $first->get_id() )->get_parent_id(), 'The first variation keeps its parent' );
		$this->assertSame( $parent->get_id(), wc_get_product( $second->get_id() )->get_parent_id(), 'The second variation keeps its parent' );
		$this->assertSame( $parent->get_id(), wc_get_product( $third->get_id() )->get_parent_id(), 'The third variation keeps its parent' );
	}

	/**
	 * @testdox Should keep a variation's parent and apply its attributes when its Parent cell is blank, and check the parent of rows without a Type column.
	 */
	public function test_import_blank_parent_keeps_parent_and_untyped_rows_are_checked_40274(): void {
		$parent   = WC_Helper_Product::create_variation_product();
		$children = $parent->get_children();
		$csv      = "ID,Name,Parent,Attribute 1 name,Attribute 1 value(s),Attribute 1 global\n" .
			"{$children[0]},Blank parent,,size,large,1\n" .
			"{$children[1]},Missing parent,id:" . ( max( $children ) + 1000 ) . ",size,large,1\n";

		$data = $this->import_csv_rows(
			$csv,
			array(
				'ID'                   => 'id',
				'Name'                 => 'name',
				'Parent'               => 'parent_id',
				'Attribute 1 name'     => 'attributes:name1',
				'Attribute 1 value(s)' => 'attributes:value1',
				'Attribute 1 global'   => 'attributes:taxonomy1',
			)
		);

		$this->assertSame( array( $children[0] ), $data['updated'], 'The row with a blank Parent cell is updated' );
		$this->assertSame( $parent->get_id(), wc_get_product( $children[0] )->get_parent_id(), 'A blank Parent cell keeps the parent' );
		$this->assertSame( 'large', wc_get_product( $children[0] )->get_attribute( 'pa_size' ), 'The row\'s attributes still apply' );
		$this->assertCount( 1, $data['failed'], 'The row naming a missing parent fails' );
		$this->assertSame( 'woocommerce_product_importer_missing_variation_parent_id', $data['failed'][0]->get_error_code(), 'The untyped row fails on its parent' );
		$this->assertSame( $parent->get_id(), wc_get_product( $children[1] )->get_parent_id(), 'The failed row keeps the parent' );
	}

	/**
	 * @testdox Should not add the SKU hint to a failure about the row's own type.
	 */
	public function test_import_does_not_add_sku_hint_to_invalid_type_errors_40274(): void {
		$matched_by_id = WC_Helper_Product::create_simple_product();
		$owns_sku      = WC_Helper_Product::create_simple_product();
		$owns_sku->set_sku( 'IMPORT-40274-HINT' );
		$owns_sku->save();

		$data = $this->import_csv_rows( "ID,Type,SKU,Name\n{$matched_by_id->get_id()},not-a-type,IMPORT-40274-HINT,Bad type\n" );

		$this->assertCount( 1, $data['failed'], 'A row with an unknown type fails' );
		$this->assertSame( 'Invalid product type.', $data['failed'][0]->get_error_message(), 'The type error is shown on its own' );
	}

	/**
	 * @testdox Should match SKUs and SKU references that the exporter escaped with a leading apostrophe.
	 */
	public function test_import_unescapes_exported_skus_40274(): void {
		$parent = WC_Helper_Product::create_variation_product();
		$parent->set_sku( '-IMPORT-40274-DASH-PARENT' );
		$parent->save();
		$variation = wc_get_product( $parent->get_children()[0] );
		$variation->set_sku( '=IMPORT-40274-DASH-VAR' );
		$variation->save();

		$missing_id = $variation->get_id() + 1000;
		$csv        = "ID,Type,SKU,Regular price,Parent\n{$missing_id},variation,'=IMPORT-40274-DASH-VAR,42,'-IMPORT-40274-DASH-PARENT\n";

		$data = $this->import_csv_rows(
			$csv,
			array(
				'ID'            => 'id',
				'Type'          => 'type',
				'SKU'           => 'sku',
				'Regular price' => 'regular_price',
				'Parent'        => 'parent_id',
			)
		);

		$this->assertSame( array( $variation->get_id() ), $data['updated'], 'The escaped SKU matches the variation' );
		$updated = wc_get_product( $variation->get_id() );
		$this->assertSame( '=IMPORT-40274-DASH-VAR', $updated->get_sku(), 'The SKU is saved without the apostrophe' );
		$this->assertSame( $parent->get_id(), $updated->get_parent_id(), 'The escaped parent SKU resolves to the parent' );
	}

	/**
	 * @testdox Should match by SKU a variation whose class reports an extension's variation subtype.
	 */
	public function test_import_sku_fallback_matches_extension_variation_subtypes_40274(): void {
		$subtype_class = get_class(
			new class() extends WC_Product_Variation {
				/**
				 * Get the extension's variation subtype.
				 *
				 * @return string
				 */
				public function get_type() {
					return 'import-40274-sub-variation';
				}
			}
		);

		$parent       = WC_Helper_Product::create_variation_product();
		$variation_id = $parent->get_children()[0];
		$variation    = wc_get_product( $variation_id );
		$variation->set_sku( 'IMPORT-40274-SUBTYPE' );
		$variation->save();

		$use_subtype = function ( $classname, $product_type, $context, $product_id ) use ( $subtype_class, $variation_id ) {
			return ( 'import-40274-sub-variation' === $product_type || $variation_id === (int) $product_id ) ? $subtype_class : $classname;
		};
		$export_type = function ( $types ) {
			return $types + array( 'import-40274-sub-variation' => 'Subtype variations' );
		};
		$data_store  = function ( $stores ) {
			return $stores + array( 'product-import-40274-sub-variation' => 'WC_Product_Variation_Data_Store_CPT' );
		};
		add_filter( 'woocommerce_product_class', $use_subtype, 10, 4 );
		add_filter( 'woocommerce_exporter_product_types', $export_type );
		add_filter( 'woocommerce_data_stores', $data_store );

		$data = $this->import_csv_rows( "ID,Type,SKU,Name\n" . ( $variation_id + 1000 ) . ",import-40274-sub-variation,IMPORT-40274-SUBTYPE,Subtype row\n" );

		$this->assertSame( array( $variation_id ), $data['updated'], 'The subtype row updates the variation matched by SKU' );
		$this->assertSame( 'product_variation', get_post_type( $variation_id ), 'The variation stays a variation' );
	}

	/**
	 * @testdox Should not match by SKU a row that refers to other products by IDs from the site its own ID came from.
	 */
	public function test_import_sku_fallback_refuses_rows_with_id_references_40274(): void {
		$parent    = WC_Helper_Product::create_variation_product();
		$variation = wc_get_product( $parent->get_children()[0] );
		$variation->set_sku( 'IMPORT-40274-ID-REF' );
		$variation->save();
		$unrelated = WC_Helper_Product::create_variation_product();

		$csv = "ID,Type,SKU,Name,Parent\n" . ( $unrelated->get_id() + 1000 ) . ",variation,IMPORT-40274-ID-REF,From another site,id:{$unrelated->get_id()}\n";

		$data = $this->import_csv_rows(
			$csv,
			array(
				'ID'     => 'id',
				'Type'   => 'type',
				'SKU'    => 'sku',
				'Name'   => 'name',
				'Parent' => 'parent_id',
			)
		);

		$this->assertEmpty( $data['updated'], 'The row must not update the variation matched by SKU' );
		$this->assertCount( 1, $data['failed'], 'The row fails' );
		$this->assertSame( $parent->get_id(), wc_get_product( $variation->get_id() )->get_parent_id(), 'The variation keeps its parent' );
	}

	/**
	 * @testdox Should match a variation by SKU when the file has no Type column.
	 */
	public function test_import_sku_fallback_without_type_column_40274(): void {
		$parent    = WC_Helper_Product::create_variation_product();
		$variation = wc_get_product( $parent->get_children()[0] );
		$variation->set_sku( 'IMPORT-40274-NO-TYPE' );
		$variation->save();

		$data = $this->import_csv_rows(
			"ID,SKU,Regular price\n" . ( $variation->get_id() + 1000 ) . ",IMPORT-40274-NO-TYPE,31\n",
			array(
				'ID'            => 'id',
				'SKU'           => 'sku',
				'Regular price' => 'regular_price',
			)
		);

		$this->assertSame( array( $variation->get_id() ), $data['updated'], 'The row updates the variation matched by SKU' );
		$this->assertSame( '31', wc_get_product( $variation->get_id() )->get_regular_price(), 'The variation gets the row\'s price' );
		$this->assertSame( $parent->get_id(), wc_get_product( $variation->get_id() )->get_parent_id(), 'The variation keeps its parent' );
	}

	/**
	 * @testdox Should resolve a SKU reference to a product whose stored SKU keeps characters the import would clean.
	 */
	public function test_import_resolves_references_to_raw_stored_skus_40274(): void {
		$parent = WC_Helper_Product::create_variation_product();
		$parent->set_sku( 'IMPORT-40274  RAW' );
		$parent->save();
		$variation_id = $parent->get_children()[0];

		$data = $this->import_csv_rows(
			"ID,Type,Parent,Regular price\n{$variation_id},variation,IMPORT-40274  RAW,29\n",
			array(
				'ID'            => 'id',
				'Type'          => 'type',
				'Parent'        => 'parent_id',
				'Regular price' => 'regular_price',
			)
		);

		$this->assertSame( array( $variation_id ), $data['updated'], 'The row with the raw parent SKU is updated' );
		$this->assertSame( $parent->get_id(), wc_get_product( $variation_id )->get_parent_id(), 'The reference resolves to the parent' );
	}

	/**
	 * @testdox Should find a product by its stored SKU when creating products, even if the import would clean that SKU.
	 */
	public function test_import_create_finds_products_by_raw_stored_sku_40274(): void {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_sku( 'IMPORT-40274  STORED' );
		$product->save();

		$data = $this->import_csv_rows( "ID,Type,SKU,Name\n" . ( $product->get_id() + 1000 ) . ",simple,IMPORT-40274  STORED,Not a duplicate\n", null, false );

		$this->assertEmpty( $data['imported'], 'No duplicate product is created' );
		$this->assertCount( 1, $data['skipped'], 'The row is skipped' );
		$this->assertSame( 'A product with this ID already exists.', $data['skipped'][0]->get_error_message(), 'The row resolves to the existing product' );
	}

	/**
	 * @testdox Should fail a variation row for an existing product when the file has no Parent column.
	 */
	public function test_import_variation_row_without_parent_column_does_not_convert_a_product_40274(): void {
		$simple = WC_Helper_Product::create_simple_product();

		$data = $this->import_csv_rows(
			"ID,Type,Name\n{$simple->get_id()},variation,Should stay simple\n",
			array(
				'ID'   => 'id',
				'Type' => 'type',
				'Name' => 'name',
			)
		);

		$this->assertCount( 1, $data['failed'], 'The row fails' );
		$this->assertSame( 'woocommerce_product_importer_missing_variation_parent_id', $data['failed'][0]->get_error_code(), 'The row fails on its missing parent' );
		$this->assertSame( 'product', get_post_type( $simple->get_id() ), 'The product must not be converted to a variation' );
	}

	/**
	 * @testdox Should not match by SKU a product whose stored type is not registered, so the type is not rewritten.
	 */
	public function test_import_sku_fallback_keeps_unregistered_stored_types_40274(): void {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_sku( 'IMPORT-40274-UNREGISTERED' );
		$product->save();
		wp_set_object_terms( $product->get_id(), 'import-40274-unregistered', 'product_type' );

		$data = $this->import_csv_rows( "ID,Type,SKU,Name\n" . ( $product->get_id() + 1000 ) . ",simple,IMPORT-40274-UNREGISTERED,Renamed\n" );

		$this->assertEmpty( $data['updated'], 'The row must not update the product' );
		$this->assertTrue( has_term( 'import-40274-unregistered', 'product_type', $product->get_id() ), 'The stored type is kept' );
	}

	/**
	 * @testdox Should let code outside the importer call the SKU formatting callback.
	 */
	public function test_import_sku_callback_is_callable_from_outside_the_importer_40274(): void {
		$wrap_callbacks = function ( $callbacks ) {
			return array_map(
				function ( $callback ) {
					return function ( $value ) use ( $callback ) {
						return call_user_func( $callback, $value );
					};
				},
				$callbacks
			);
		};
		add_filter( 'woocommerce_product_importer_formatting_callbacks', $wrap_callbacks );

		$data = $this->import_csv_rows( "Type,SKU,Name\nsimple,'-IMPORT-40274-WRAPPED,Wrapped callbacks\n", null, false );

		$this->assertCount( 1, $data['imported'], 'The row is imported' );
		$this->assertSame( '-IMPORT-40274-WRAPPED', wc_get_product( $data['imported'][0] )->get_sku(), 'The SKU callback ran' );
	}

	/**
	 * @testdox Should fail a variation row with a blank Parent cell when the variation's current parent can no longer hold it.
	 */
	public function test_import_blank_parent_checks_the_current_parent_40274(): void {
		$parent       = WC_Helper_Product::create_variation_product();
		$variation_id = $parent->get_children()[0];
		wp_update_post(
			array(
				'ID'          => $parent->get_id(),
				'post_status' => 'trash',
			)
		);

		$data = $this->import_csv_rows(
			"ID,Name,Parent,Attribute 1 name,Attribute 1 value(s),Attribute 1 global\n{$variation_id},Trashed parent,,size,large,1\n",
			array(
				'ID'                   => 'id',
				'Name'                 => 'name',
				'Parent'               => 'parent_id',
				'Attribute 1 name'     => 'attributes:name1',
				'Attribute 1 value(s)' => 'attributes:value1',
				'Attribute 1 global'   => 'attributes:taxonomy1',
			)
		);

		$this->assertEmpty( $data['updated'], 'The row must not be reported as updated' );
		$this->assertSame( 'woocommerce_product_importer_variation_parent_not_variable', $data['failed'][0]->get_error_code(), 'The row fails on its trashed parent' );
		$this->assertSame( 'small', wc_get_product( $variation_id )->get_attribute( 'pa_size' ), 'The attributes are unchanged' );
	}

	/**
	 * @testdox Should keep double-quoted values together and leave other values untouched when splitting comma-separated fields.
	 * @dataProvider provider_parse_comma_field_quoted_values
	 *
	 * @param string $value    Raw CSV cell value.
	 * @param array  $expected Expected list of values.
	 */
	public function test_parse_comma_field_handles_quoted_values( string $value, array $expected ): void {
		$importer = new WC_Product_CSV_Importer( __DIR__ . '/sample.csv' );

		$this->assertSame( $expected, $importer->parse_comma_field( $value ) );
	}

	/**
	 * Data provider for test_parse_comma_field_handles_quoted_values.
	 *
	 * @return array[]
	 */
	public function provider_parse_comma_field_quoted_values(): array {
		return array(
			'quoted value with commas'    => array( 'Red, "Blue, navy", Green', array( 'Red', 'Blue, navy', 'Green' ) ),
			'two quoted groups'           => array( '"Blue, navy", "Red, dark"', array( 'Blue, navy', 'Red, dark' ) ),
			'whole cell quoted'           => array( '"New, no box. Multiple quantity, minor shelf wear."', array( 'New, no box. Multiple quantity, minor shelf wear.' ) ),
			'backslash-escaped comma'     => array( 'Red\\, Green, Blue', array( 'Red, Green', 'Blue' ) ),
			'escaped comma inside quotes' => array( '"Red\\, Green, Blue", Black', array( 'Red, Green, Blue', 'Black' ) ),
			'quote inside a value'        => array( 'Red, 5" Wheel, Green', array( 'Red', '5" Wheel', 'Green' ) ),
			'quote not closing a segment' => array( '"Large" size, Small', array( '"Large" size', 'Small' ) ),
			'closed quote then inch mark' => array( '"Large" size, 15"', array( '"Large" size', '15"' ) ),
			'balanced quotes in both'     => array( '"Pro" edition, Small "S"', array( '"Pro" edition', 'Small "S"' ) ),
			'quotes inside a group'       => array( '"a, "b", c"', array( 'a, "b", c' ) ),
			'quoted words in one value'   => array( '"Pro" or "Max", Small', array( '"Pro" or "Max"', 'Small' ) ),
			'nested quotes in one value'  => array( '"Pro "P" edition"', array( '"Pro "P" edition"' ) ),
			'lone quote segments'         => array( 'a, ", b, "', array( 'a', '"', 'b', '"' ) ),
			'empty quoted value'          => array( '""', array( '' ) ),
			'unterminated quote'          => array( 'Red, "Blue', array( 'Red', '"Blue' ) ),
			'several unterminated quotes' => array( '"a, "b, c', array( '"a', '"b', 'c' ) ),
			'plain list'                  => array( 'Red, Green', array( 'Red', 'Green' ) ),
		);
	}

	/**
	 * @testdox Should keep a double-quoted tag together when tags are separated by spaces.
	 */
	public function test_parse_tags_spaces_field_handles_quoted_values(): void {
		$importer = new WC_Product_CSV_Importer( __DIR__ . '/sample.csv' );

		$term_ids = $importer->parse_tags_spaces_field( '"New York" Boston 15"' );

		$this->assertSame( array( 'New York', 'Boston', '15"' ), array_map( fn( $id ) => get_term( $id, 'product_tag' )->name, $term_ids ) );
	}

	/**
	 * @testdox Should parse an attribute default like a single attribute value.
	 * @testWith ["\"Premium\"", "Premium"]
	 *           ["\"Blue, navy\"", "Blue, navy"]
	 *           ["Blue, navy", "Blue, navy"]
	 *           ["Basic", "Basic"]
	 *           ["'=Blue, navy", "=Blue, navy"]
	 *           ["", ""]
	 *
	 * @param string $value    Raw CSV cell value.
	 * @param string $expected Expected default.
	 */
	public function test_parse_attribute_default_field( string $value, string $expected ): void {
		$importer = new WC_Product_CSV_Importer( __DIR__ . '/sample.csv' );

		$this->assertSame( $expected, $importer->parse_attribute_default_field( $value ) );
	}

	/**
	 * @testdox Should keep a quoted attribute default matched to its unquoted option when importing a variable product.
	 */
	public function test_import_keeps_quoted_attribute_default(): void {
		$csv_file = trailingslashit( get_temp_dir() ) . 'import-quoted-attribute-default.csv';
		file_put_contents( $csv_file, "SKU,Type,Name,Attribute 1 name,Attribute 1 value(s),Attribute 1 default,Attribute 1 visible,Attribute 1 global\nIMPORT-QUOTED-DEFAULT,variable,Quoted default,Edition,\"\"\"Premium\"\", Basic\",\"\"\"Premium\"\"\",1,0\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture written to the temp dir.

		$importer = new WC_Product_CSV_Importer(
			$csv_file,
			array(
				'parse'   => true,
				'mapping' => array(
					'SKU'                  => 'sku',
					'Type'                 => 'type',
					'Name'                 => 'name',
					'Attribute 1 name'     => 'attributes:name1',
					'Attribute 1 value(s)' => 'attributes:value1',
					'Attribute 1 default'  => 'attributes:default1',
					'Attribute 1 visible'  => 'attributes:visible1',
					'Attribute 1 global'   => 'attributes:taxonomy1',
				),
			)
		);
		$data     = $importer->import();

		wp_delete_file( $csv_file );

		$this->assertCount( 1, $data['imported'] );
		$product = wc_get_product( $data['imported'][0] );
		$this->assertSame( array( 'Premium', 'Basic' ), $product->get_attributes()['edition']->get_options() );
		$this->assertSame( array( 'edition' => 'Premium' ), $product->get_default_attributes() );
	}

	/**
	 * @testdox Only recognised product fields from the column mapping are applied to the imported product.
	 * @testWith ["post_type"]
	 *           ["post_author"]
	 *           ["ID"]
	 *           ["unknown_prop"]
	 *
	 * @param string $key Unrecognised key the first column is mapped to.
	 */
	public function test_import_applies_only_recognised_product_fields( string $key ): void {
		$page_id = self::factory()->post->create(
			array(
				'post_type'  => 'page',
				'post_title' => 'About us',
			)
		);

		$file = get_temp_dir() . 'product-import-' . wp_generate_uuid4() . '.csv';
		file_put_contents( $file, "target,name\n{$page_id},Imported name\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Temporary CSV fixture.

		try {
			$importer = new WC_Product_CSV_Importer(
				$file,
				array(
					'parse'           => true,
					'update_existing' => false,
					'mapping'         => array(
						'target' => $key,
						'name'   => 'name',
					),
				)
			);
			$data     = $importer->import();
		} finally {
			wp_delete_file( $file );
		}

		$this->assertCount( 1, $data['imported'], 'The row should import as its own product' );
		$this->assertEmpty( $data['failed'] );
		$this->assertNotContains( $page_id, $data['imported'], 'The imported product should not reuse the page ID' );
		$this->assertSame( 'About us', get_the_title( $page_id ), 'The page title should be unchanged' );
		$this->assertSame( 'page', get_post_type( $page_id ), 'The page should keep its post type' );
	}

	/**
	 * @testdox get_product_object() only treats an existing product or variation as the variation to update.
	 */
	public function test_get_product_object_requires_product_id_for_variation(): void {
		$page_id  = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$importer = new class( __DIR__ . '/sample.csv' ) extends WC_Product_CSV_Importer {
			/**
			 * Expose the protected method under test.
			 *
			 * @param array $data Row data.
			 * @return WC_Product|WP_Error
			 */
			public function product_object_for( array $data ) {
				return $this->get_product_object( $data );
			}
		};

		$result = $importer->product_object_for(
			array(
				'type' => ProductType::VARIATION,
				'id'   => $page_id,
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_product_csv_importer_invalid_id', $result->get_error_code() );
		$this->assertSame( 'page', get_post_type( $page_id ), 'The page should keep its post type' );
	}

	/**
	 * @testdox Importing keeps backslashes in names and descriptions, and turns only escaped newlines into line breaks.
	 */
	public function test_import_keeps_backslashes_in_name_and_descriptions(): void {
		$importer = new WC_Product_CSV_Importer(
			__DIR__ . '/import-description-backslashes-69755-data.csv',
			array(
				'parse'   => true,
				'mapping' => array(
					'Type'              => 'type',
					'Name'              => 'name',
					'Description'       => 'description',
					'Short description' => 'short_description',
				),
			)
		);
		$data     = $importer->import();

		$this->assertCount( 1, $data['imported'], 'The product should be imported.' );
		$post = get_post( $data['imported'][0] );
		$this->assertSame( 'Cable 1\\2 inch', $post->post_title, 'The name should keep its backslash.' );
		$this->assertSame( 'Path C:\\temp\\nliteral', $post->post_content, 'The description should keep its backslash and the literal \\n text.' );
		$this->assertSame( "Line one\nLine two", $post->post_excerpt, 'An escaped newline should become a line break.' );
	}

	/**
	 * Imports a single CSV row with one custom attribute and returns the import result.
	 *
	 * @param string $csv_row         CSV row after the header.
	 * @param bool   $update_existing Whether the row updates an existing product.
	 * @return array Import result.
	 */
	private function import_row_with_used_for_variations_column( string $csv_row, bool $update_existing = true ): array {
		$csv_file = trailingslashit( get_temp_dir() ) . 'import-attribute-used-for-variations.csv';
		file_put_contents( $csv_file, "ID,Type,SKU,Name,Attribute 1 name,Attribute 1 value(s),Attribute 1 visible,Attribute 1 used for variations,Attribute 1 global,Attribute 1 default\n" . $csv_row . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture written to the temp dir.

		$importer = new WC_Product_CSV_Importer(
			$csv_file,
			array(
				'parse'           => true,
				'update_existing' => $update_existing,
				'mapping'         => array(
					'ID'                              => 'id',
					'Type'                            => 'type',
					'SKU'                             => 'sku',
					'Name'                            => 'name',
					'Attribute 1 name'                => 'attributes:name1',
					'Attribute 1 value(s)'            => 'attributes:value1',
					'Attribute 1 visible'             => 'attributes:visible1',
					'Attribute 1 used for variations' => 'attributes:variation1',
					'Attribute 1 global'              => 'attributes:taxonomy1',
					'Attribute 1 default'             => 'attributes:default1',
				),
			)
		);
		$data     = $importer->import();

		wp_delete_file( $csv_file );

		return $data;
	}

	/**
	 * Returns the "Color" attribute of a product.
	 *
	 * @param int $product_id Product ID.
	 * @return WC_Product_Attribute
	 */
	private function get_color_attribute( int $product_id ): WC_Product_Attribute {
		$attributes = wc_get_product( $product_id )->get_attributes();

		return array_values( $attributes )[0];
	}

	/**
	 * @testdox The "Used for variations" column sets the attribute flag on a new product without variation rows.
	 * @testWith [0, 1, ""]
	 *           [1, 1, ""]
	 *           [0, 0, "Red"]
	 *           [1, 0, "Red"]
	 *           [0, 1, "Red"]
	 *           [1, 1, "Red"]
	 *
	 * @param int    $is_global    Whether the attribute is global.
	 * @param int    $variation Whether the attribute is used for variations.
	 * @param string $default_value   Default attribute value.
	 */
	public function test_import_sets_used_for_variations_from_column( int $is_global, int $variation, string $default_value ): void {
		if ( $is_global ) {
			WC_Helper_Product::create_attribute( 'Color', array( 'Red', 'Blue' ) );
		}
		$data = $this->import_row_with_used_for_variations_column( ',variable,used-for-variations-29903,Shirt,Color,"Red, Blue",1,' . $variation . ',' . $is_global . ',' . $default_value, false );

		$this->assertCount( 1, $data['imported'] );
		$attribute = $this->get_color_attribute( $data['imported'][0] );
		$this->assertSame( (bool) $variation, $attribute->get_variation() );
		$this->assertTrue( $attribute->get_visible() );
		$this->assertSame( (bool) $is_global, $attribute->is_taxonomy() );
		$default_values = wc_get_product( $data['imported'][0] )->get_default_attributes();
		if ( $variation && '' !== $default_value ) {
			$this->assertSame( $is_global ? 'red' : 'Red', $default_values[ sanitize_title( $attribute->get_name() ) ] );
		} else {
			$this->assertEmpty( $default_values, 'An attribute disabled for variations must not have a default selection.' );
		}
	}

	/**
	 * @testdox The "Used for variations" column can turn the flag off on an existing product, and an empty cell keeps it.
	 */
	public function test_import_updates_used_for_variations_from_column(): void {
		$attribute = new WC_Product_Attribute();
		$attribute->set_name( 'Color' );
		$attribute->set_options( array( 'Red', 'Blue' ) );
		$attribute->set_variation( true );
		$attribute->set_visible( true );

		$product = new WC_Product_Variable();
		$product->set_name( 'Shirt' );
		$product->set_attributes( array( $attribute ) );
		$product->save();

		$this->import_row_with_used_for_variations_column( $product->get_id() . ',variable,,Shirt,Color,"Red, Blue",1,' );
		$this->assertTrue( $this->get_color_attribute( $product->get_id() )->get_variation(), 'An empty cell should keep the existing setting.' );

		$this->import_row_with_used_for_variations_column( $product->get_id() . ',variable,,Shirt,Color,"Red, Blue",1,enabled' );
		$this->assertTrue( $this->get_color_attribute( $product->get_id() )->get_variation(), 'An invalid value should keep the existing setting.' );

		$this->import_row_with_used_for_variations_column( $product->get_id() . ',variable,,Shirt,Color,"Red, Blue",1,0' );
		$this->assertFalse( $this->get_color_attribute( $product->get_id() )->get_variation(), 'A 0 should turn the setting off.' );
	}

	/**
	 * @testdox A variation row in the same file turns "Used for variations" back on, even when the parent row sets 0.
	 */
	public function test_import_variation_row_enables_used_for_variations_on_parent(): void {
		$csv_file = trailingslashit( get_temp_dir() ) . 'import-used-for-variations-with-variation.csv';
		$csv      = "Type,SKU,Parent,Name,Attribute 1 name,Attribute 1 value(s),Attribute 1 visible,Attribute 1 used for variations,Attribute 1 global\n"
			. "variable,used-for-variations-parent-29903,,Shirt,Color,\"Red, Blue\",1,0,0\n"
			. "variation,used-for-variations-child-29903,used-for-variations-parent-29903,Shirt - Red,Color,Red,,,0\n";
		file_put_contents( $csv_file, $csv ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture written to the temp dir.

		$importer = new WC_Product_CSV_Importer(
			$csv_file,
			array(
				'parse'   => true,
				'mapping' => array(
					'Type'                            => 'type',
					'SKU'                             => 'sku',
					'Parent'                          => 'parent_id',
					'Name'                            => 'name',
					'Attribute 1 name'                => 'attributes:name1',
					'Attribute 1 value(s)'            => 'attributes:value1',
					'Attribute 1 visible'             => 'attributes:visible1',
					'Attribute 1 used for variations' => 'attributes:variation1',
					'Attribute 1 global'              => 'attributes:taxonomy1',
				),
			)
		);
		$data     = $importer->import();
		wp_delete_file( $csv_file );

		$this->assertCount( 1, $data['imported'], 'The parent should be imported.' );
		$this->assertCount( 1, $data['imported_variations'], 'The variation should be imported.' );
		$parent_id = wc_get_product_id_by_sku( 'used-for-variations-parent-29903' );
		$this->assertTrue( $this->get_color_attribute( $parent_id )->get_variation(), 'A variation that uses the attribute needs it enabled for variations.' );

		$variation = wc_get_product( wc_get_product_id_by_sku( 'used-for-variations-child-29903' ) );
		$this->assertSame( 'Red', $variation->get_attribute( 'color' ) );
	}
}
