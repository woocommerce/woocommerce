<?php
/**
 * Class WC_Product_CSV_Importer unit tests.
 *
 * @package WooCommerce\Tests\Importer
 */

use Automattic\WooCommerce\Enums\ProductStatus;
use Automattic\WooCommerce\Enums\ProductStockStatus;
use Automattic\WooCommerce\Enums\ProductTaxStatus;
use Automattic\WooCommerce\Enums\ProductType;
use Automattic\WooCommerce\Enums\CatalogVisibility;

/**
 * Test class for WC_Product_CSV_Importer.
 */
class WC_Tests_Product_CSV_Importer extends WC_Unit_Test_Case {

	/**
	 * Test CSV file path.
	 *
	 * @var string
	 */
	protected $csv_file = '';

	/**
	 * Attachment IDs created by the current test.
	 *
	 * @var int[]
	 */
	private $created_attachment_ids = array();

	/**
	 * Load up the importer classes since they aren't loaded by default.
	 */
	public function setUp(): void {
		parent::setUp();
		add_action( 'add_attachment', array( $this, 'track_created_attachment' ) );

		$bootstrap = WC_Unit_Tests_Bootstrap::instance();
		require_once $bootstrap->plugin_dir . '/includes/import/class-wc-product-csv-importer.php';
		require_once $bootstrap->plugin_dir . '/includes/admin/importers/class-wc-product-csv-importer-controller.php';

		// Register the brand taxonomy. WC_Brands_Import_Export registers the brand import hooks at bootstrap.
		require_once $bootstrap->plugin_dir . '/includes/class-wc-brands.php';
		WC_Brands::init_taxonomy();

		// Callback used by WP_HTTP_TestCase to decide whether to perform HTTP requests or to provide a mocked response.
		$this->http_responder = array( $this, 'mock_http_responses' );
		$this->csv_file       = dirname( __FILE__ ) . '/sample.csv';
	}

	/**
	 * Remove physical files for attachments created by the current test.
	 */
	public function tearDown(): void {
		foreach ( array_unique( $this->created_attachment_ids ) as $attachment_id ) {
			wp_delete_attachment( $attachment_id, true );
		}
		$this->created_attachment_ids = array();

		parent::tearDown();
	}

	/**
	 * Track an attachment created by the current test.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public function track_created_attachment( $attachment_id ): void {
		$this->created_attachment_ids[] = (int) $attachment_id;
	}

	/**
	 * Create the importer used by the full import tests.
	 *
	 * @return WC_Product_CSV_Importer
	 */
	private function get_importer() {
		wc_get_container()->get( \Automattic\WooCommerce\Internal\ProductDownloads\ApprovedDirectories\Register::class )->delete_all();

		return new WC_Product_CSV_Importer(
			$this->csv_file,
			array(
				'mapping'          => $this->get_csv_mapped_items(),
				'lines'            => 2,
				'parse'            => true,
				'prevent_timeouts' => false,
			)
		);
	}

	/**
	 * Get CSV mapped items.
	 *
	 * @since 3.1.0
	 * @return array
	 */
	private function get_csv_mapped_items() {
		return array(
			'Type'                    => 'type',
			'SKU'                     => 'sku',
			'Name'                    => 'name',
			'Published'               => 'published',
			'Is featured?'            => 'featured',
			'Visibility in catalog'   => 'catalog_visibility',
			'Short description'       => 'short_description',
			'Description'             => 'description',
			'Date sale price starts'  => 'date_on_sale_from',
			'Date sale price ends'    => 'date_on_sale_to',
			'Tax status'              => 'tax_status',
			'Tax class'               => 'tax_class',
			'In stock?'               => 'stock_status',
			'Stock'                   => 'stock_quantity',
			'Backorders allowed?'     => 'backorders',
			'Sold individually?'      => 'sold_individually',
			'Weight (kg)'             => 'weight',
			'Length (cm)'             => 'length',
			'Width (cm)'              => 'width',
			'Height (cm)'             => 'height',
			'Allow customer reviews?' => 'reviews_allowed',
			'Purchase note'           => 'purchase_note',
			'Sale price'              => 'sale_price',
			'Regular price'           => 'regular_price',
			'Categories'              => 'category_ids',
			'Tags'                    => 'tag_ids',
			'Brands'                  => 'brand_ids',
			'Shipping class'          => 'shipping_class_id',
			'Images'                  => 'images',
			'Download limit'          => 'download_limit',
			'Download expiry days'    => 'download_expiry',
			'Parent'                  => 'parent_id',
			'Upsells'                 => 'upsell_ids',
			'Cross-sells'             => 'cross_sell_ids',
			'Grouped products'        => 'grouped_products',
			'External URL'            => 'product_url',
			'BUTTON TEXT'             => 'button_text',
			'Position'                => 'menu_order',
			'Attribute 1 Name'        => 'attributes:name1',
			'Attribute 1 Value(s)'    => 'attributes:value2',
			'Attribute 2 name'        => 'attributes:name2',
			'Attribute 2 value(s)'    => 'attributes:value2',
			'Attribute 1 default'     => 'attributes:default1',
			'Attribute 2 default'     => 'attributes:default2',
			'Download 1 ID'           => 'downloads:id1',
			'Download 1 name'         => 'downloads:name1',
			'Download 1 URL'          => 'downloads:url1',
		);
	}

	/**
	 * @testdox Test import as triggered by an admin user.
	 */
	public function test_import_for_admin_users() {
		// In most cases, an admin user will run the import.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$results = $this->get_importer()->import();

		$this->assertEquals( 0, count( $results['failed'] ) );
		$this->assertEquals( 0, count( $results['updated'] ) );
		$this->assertEquals( 0, count( $results['skipped'] ) );
		$this->assertEquals(
			2,
			count( $results['imported'] ) + count( $results['imported_variations'] ),
			'One import item references a downloadable file stored in an unapproved location: if the import is triggered by an admin user, that location will be automatically approved.'
		);
		$this->assertTrue(
			wc_get_container()->get( \Automattic\WooCommerce\Internal\ProductDownloads\ApprovedDirectories\Register::class )->is_valid_path( 'http://woo.dev/albums/album.flac' )
		);
	}

	/**
	 * @testdox Test import as triggered by a shop manager (or other non-admin user).
	 */
	public function test_import_for_shop_managers() {
		// In some cases, a shop manager may run the import.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		$results = $this->get_importer()->import();

		$this->assertEquals( 0, count( $results['updated'] ) );
		$this->assertEquals( 0, count( $results['skipped'] ) );
		$this->assertEquals( 1, count( $results['imported'] ) + count( $results['imported_variations'] ) );
		$this->assertEquals(
			1,
			count( $results['failed'] ),
			'One import item references a downloadable file stored in an unapproved location: if the import is triggered by a non-admin, that item cannot be imported.'
		);
		$this->assertFalse(
			wc_get_container()->get( \Automattic\WooCommerce\Internal\ProductDownloads\ApprovedDirectories\Register::class )->is_valid_path( 'http://woo.dev/albums/album.flac' )
		);
	}

	/**
	 * Test import should update product price and skip products with empty SKU
	 * (see https://github.com/woocommerce/woocommerce/issues/23257).
	 */
	public function test_import_should_update_product() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_price( 15 );
		$product->set_sku( 'wp-pennant' );
		$product->save();

		$args = array(
			'mapping'         => $this->get_csv_mapped_items(),
			'parse'           => true,
			'update_existing' => true,
		);

		$csv_file = dirname( __FILE__ ) . '/sample_update_product.csv';

		$importer = new WC_Product_CSV_Importer( $csv_file, $args );
		$results  = $importer->import();

		$this->assertEquals( 0, count( $results['imported'] ) );
		$this->assertEquals( 0, count( $results['failed'] ) );
		$this->assertEquals( 1, count( $results['updated'] ) );
		$this->assertEquals( 2, count( $results['skipped'] ) );

		$updated_product = wc_get_product( $product->get_id() );
		$this->assertEquals( 20, $updated_product->get_price() );
	}

	/**
	 * @testdox Reducing the number of images in a CSV clears previously imported gallery images.
	 *
	 * Regression test for https://github.com/woocommerce/woocommerce/issues/34839: replacing a
	 * product's two images with a single image left the removed gallery image in place instead
	 * of clearing it.
	 */
	public function test_reducing_images_clears_removed_gallery_images() {
		$featured_url = 'http://example.com/featured.jpg';
		$gallery_url  = 'http://example.com/gallery.jpg';
		$new_url      = 'http://example.com/new.jpg';

		$featured_id = $this->create_sourced_attachment( $featured_url );
		$gallery_id  = $this->create_sourced_attachment( $gallery_url );
		$new_id      = $this->create_sourced_attachment( $new_url );

		$product = WC_Helper_Product::create_simple_product();
		$product->set_image_id( $featured_id );
		$product->set_gallery_image_ids( array( $gallery_id ) );
		$product->save();

		$importer = $this->get_importer();
		$expanded = $this->invoke_protected( $importer, 'expand_data', array( array( 'images' => array( $new_url ) ) ) );
		$this->invoke_protected( $importer, 'set_image_data', array( &$product, $expanded ) );

		$this->assertEquals( $new_id, $product->get_image_id(), 'Featured image should be replaced with the new image.' );
		$this->assertEquals( array(), $product->get_gallery_image_ids(), 'Removed gallery images should be cleared.' );
	}

	/**
	 * @testdox An empty images column leaves the existing featured image and gallery untouched.
	 *
	 * Guards against over-clearing: a blank or absent Images value must not wipe images that
	 * were previously set on the product. See https://github.com/woocommerce/woocommerce/issues/34839.
	 */
	public function test_empty_images_column_preserves_existing_images() {
		$featured_id = $this->create_sourced_attachment( 'http://example.com/featured.jpg' );
		$gallery_id  = $this->create_sourced_attachment( 'http://example.com/gallery.jpg' );

		$product = WC_Helper_Product::create_simple_product();
		$product->set_image_id( $featured_id );
		$product->set_gallery_image_ids( array( $gallery_id ) );
		$product->save();

		$importer = $this->get_importer();
		$expanded = $this->invoke_protected( $importer, 'expand_data', array( array( 'images' => array() ) ) );
		$this->invoke_protected( $importer, 'set_image_data', array( &$product, $expanded ) );

		$this->assertEquals( $featured_id, $product->get_image_id(), 'Featured image should be preserved.' );
		$this->assertEquals( array( $gallery_id ), $product->get_gallery_image_ids(), 'Existing gallery should be preserved.' );
	}

	/**
	 * @testdox A leading empty value in the images column still imports the remaining gallery images.
	 *
	 * Regression test for https://github.com/woocommerce/woocommerce/issues/66583: an Images cell
	 * like ",gallery.jpg" parses to an empty featured-image value followed by gallery URLs. The
	 * gallery URLs must still be imported (and replace the existing gallery) even though the
	 * featured-image slot is empty.
	 */
	public function test_leading_empty_image_value_still_imports_gallery_images() {
		$gallery_url = 'http://example.com/gallery.jpg';
		$gallery_id  = $this->create_sourced_attachment( $gallery_url );
		$stale_id    = $this->create_sourced_attachment( 'http://example.com/stale.jpg' );

		$product = WC_Helper_Product::create_simple_product();
		$product->set_image_id( $this->create_sourced_attachment( 'http://example.com/featured.jpg' ) );
		$product->set_gallery_image_ids( array( $stale_id ) );
		$product->save();

		$importer = $this->get_importer();
		$expanded = $this->invoke_protected( $importer, 'expand_data', array( array( 'images' => array( '', $gallery_url ) ) ) );
		$this->invoke_protected( $importer, 'set_image_data', array( &$product, $expanded ) );

		$this->assertEmpty( $product->get_image_id(), 'An empty featured-image value should clear the featured image.' );
		$this->assertEquals( array( $gallery_id ), $product->get_gallery_image_ids(), 'Gallery images after a leading empty value should replace the existing gallery.' );
	}

	/**
	 * @testdox An images cell containing only separators leaves the existing gallery untouched.
	 *
	 * An Images cell like "," parses to an array of empty strings. It carries no image values,
	 * so it must behave like a fully empty cell and not wipe the existing gallery.
	 */
	public function test_separators_only_images_cell_preserves_existing_gallery() {
		$gallery_id = $this->create_sourced_attachment( 'http://example.com/gallery.jpg' );

		$product = WC_Helper_Product::create_simple_product();
		$product->set_image_id( $this->create_sourced_attachment( 'http://example.com/featured.jpg' ) );
		$product->set_gallery_image_ids( array( $gallery_id ) );
		$product->save();

		$importer = $this->get_importer();
		$expanded = $this->invoke_protected( $importer, 'expand_data', array( array( 'images' => array( '', '' ) ) ) );
		$this->invoke_protected( $importer, 'set_image_data', array( &$product, $expanded ) );

		$this->assertEquals( array( $gallery_id ), $product->get_gallery_image_ids(), 'A separators-only images cell should leave the existing gallery untouched.' );
	}

	/**
	 * Import CSV text, mapping the columns these tests use.
	 *
	 * @param string $csv             CSV text, header row included.
	 * @param bool   $update_existing Whether to update existing products.
	 * @return array Import results.
	 */
	private function import_csv( string $csv, bool $update_existing = false ): array {
		$file = get_temp_dir() . wp_unique_filename( get_temp_dir(), 'alt-text.csv' );
		file_put_contents( $file, $csv ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		try {
			$importer = new WC_Product_CSV_Importer(
				$file,
				array(
					'mapping'          => array(
						'Type'           => 'type',
						'SKU'            => 'sku',
						'Name'           => 'name',
						'Regular price'  => 'regular_price',
						'Images'         => 'images',
						'Image alt text' => 'image_alt_text',
					),
					'parse'            => true,
					'update_existing'  => $update_existing,
					'prevent_timeouts' => false,
				)
			);

			return $importer->import();
		} finally {
			wp_delete_file( $file );
		}
	}

	/**
	 * @testdox Image alt text pairs with the Images cell by position, keeping gaps, with commas, quotes and escaped pipes as plain text.
	 */
	public function test_import_sets_image_alt_text_by_position(): void {
		$image_ids = array();
		foreach ( array( 'front', 'back', 'side' ) as $name ) {
			$image_ids[ $name ] = $this->create_sourced_attachment( "http://example.com/{$name}.jpg" );
		}

		$results = $this->import_csv(
			"Type,SKU,Name,Images,Image alt text\n" .
			'simple,ALT-1,Shirt,"http://example.com/front.jpg, , http://example.com/back.jpg, http://example.com/side.jpg","Red shirt, ""front"" view | | | Side \| folded"' . "\n"
		);

		$this->assertCount( 1, $results['imported'], 'The row should import.' );
		$this->assertArrayNotHasKey( 'warnings', $results, 'Filling empty alt text should not warn.' );
		$this->assertSame( 'Red shirt, "front" view', get_post_meta( $image_ids['front'], '_wp_attachment_image_alt', true ), 'Commas and quotes are part of the text.' );
		$this->assertSame( '', get_post_meta( $image_ids['back'], '_wp_attachment_image_alt', true ), 'An empty alt text should leave its image alone.' );
		$this->assertSame( 'Side | folded', get_post_meta( $image_ids['side'], '_wp_attachment_image_alt', true ), 'Each alt text should keep the position of its image, gaps included.' );
	}

	/**
	 * Rows importing alt text for an image that may already have some.
	 *
	 * @return array<string, array{string, bool, string, string, string|null}>
	 */
	public function data_provider_existing_image_alt_text(): array {
		$row = "Type,SKU,Name,Images,Image alt text\nsimple,ALT-2,Shirt,http://example.com/shared.jpg,";

		return array(
			'a new import keeps it'                 => array( 'Existing text', false, $row . "CSV text\n", 'Existing text', 'woocommerce_product_importer_image_alt_text_kept' ),
			'a new import fills spaces-only text'   => array( '   ', false, $row . "CSV text\n", 'CSV text', null ),
			'an update replaces it'                 => array( 'Existing text', true, $row . "CSV text\n", 'CSV text', 'woocommerce_product_importer_image_alt_text_replaced' ),
			'an update without the column'          => array( 'Existing text', true, "SKU,Regular price\nALT-2,20\n", 'Existing text', null ),
			'an update with an empty cell'          => array( 'Existing text', true, $row . "\n", 'Existing text', null ),
			'an update with only no-break spaces'   => array( 'Existing text', true, $row . "\u{00A0}\u{00A0}\n", 'Existing text', null ),
			'an update with the same text'          => array( 'Existing text', true, $row . "Existing text\n", 'Existing text', null ),
			'an update with the same text, cleaned' => array( "Red  shirt\n", true, $row . "Red shirt\n", "Red  shirt\n", null ),
		);
	}

	/**
	 * @testdox Existing image alt text: $_dataName.
	 *
	 * @dataProvider data_provider_existing_image_alt_text
	 *
	 * @param string      $existing_alt    Alt text the image has before the import.
	 * @param bool        $update_existing Whether to update the existing product.
	 * @param string      $csv             CSV text, header row included.
	 * @param string      $expected_alt    Alt text the image should have after the import.
	 * @param string|null $expected_code   Code of the expected warning, or null when nothing should be reported.
	 */
	public function test_import_existing_image_alt_text( string $existing_alt, bool $update_existing, string $csv, string $expected_alt, ?string $expected_code ): void {
		$image_id = $this->create_sourced_attachment( 'http://example.com/shared.jpg' );
		update_post_meta( $image_id, '_wp_attached_file', '2026/12/shared.jpg' );
		update_post_meta( $image_id, '_wp_attachment_image_alt', $existing_alt );

		if ( $update_existing ) {
			$product = WC_Helper_Product::create_simple_product();
			$product->set_sku( 'ALT-2' );
			$product->set_image_id( $image_id );
			$product->save();
		}

		$results  = $this->import_csv( $csv, $update_existing );
		$warnings = $results['warnings'] ?? array();

		$this->assertCount( 1, $results[ $update_existing ? 'updated' : 'imported' ], 'The row should be saved.' );
		$this->assertSame( $expected_alt, get_post_meta( $image_id, '_wp_attachment_image_alt', true ) );
		$this->assertSame( $expected_code ? array( $expected_code ) : array(), array_map( fn( WP_Error $warning ) => $warning->get_error_code(), $warnings ) );

		if ( $expected_code ) {
			$this->assertStringContainsString( 'shared.jpg', $warnings[0]->get_error_message(), 'The warning should name the image.' );
			$this->assertSame( 'Shirt, SKU ALT-2', $warnings[0]->get_error_data()['row'] ?? null, 'The warning should name the CSV row.' );
		}
	}

	/**
	 * @testdox A row with alt text for a position that has no image in its Images cell sets none of it and warns.
	 *
	 * @testWith ["Type,SKU,Name,Images,Image alt text\nsimple,ALT-3,Shirt,\"http://example.com/a.jpg, http://example.com/b.jpg\",A | B | C\n"]
	 *           ["Type,SKU,Name,Images,Image alt text\nsimple,ALT-3,Shirt,\"http://example.com/a.jpg, , http://example.com/b.jpg\",A | B\n"]
	 *           ["Type,SKU,Name,Images,Image alt text\nsimple,ALT-3,Shirt,\", http://example.com/a.jpg\",Front | Back\n"]
	 *           ["Type,SKU,Name,Images,Image alt text\nsimple,ALT-3,Shirt,,Front view\n"]
	 *           ["Type,SKU,Name,Image alt text\nsimple,ALT-3,Shirt,Front view\n"]
	 *
	 * @param string $csv CSV text, header row included.
	 */
	public function test_import_skips_image_alt_text_without_matching_image( string $csv ): void {
		$image_ids = array(
			$this->create_sourced_attachment( 'http://example.com/a.jpg' ),
			$this->create_sourced_attachment( 'http://example.com/b.jpg' ),
		);

		$results  = $this->import_csv( $csv );
		$warnings = $results['warnings'] ?? array();

		$this->assertCount( 1, $results['imported'], 'The rest of the row should still import.' );
		$this->assertSame( array( 'woocommerce_product_importer_image_alt_text_skipped' ), array_map( fn( WP_Error $warning ) => $warning->get_error_code(), $warnings ) );
		$this->assertSame( wp_unslash( $warnings[0]->get_error_message() ), $warnings[0]->get_error_message(), 'The message should survive the import log, which is saved unslashed.' );
		foreach ( $image_ids as $image_id ) {
			$this->assertSame( '', get_post_meta( $image_id, '_wp_attachment_image_alt', true ), 'No alt text from the row should be set.' );
		}
	}

	/**
	 * @testdox A row that fails to save leaves image alt text unchanged, and the next row does not write it either.
	 */
	public function test_failed_row_leaves_image_alt_text_unchanged(): void {
		$image_id = $this->create_sourced_attachment( 'http://example.com/failed.jpg' );

		foreach ( array( 'ALT-4', 'ALT-5' ) as $sku ) {
			$product = WC_Helper_Product::create_simple_product();
			$product->set_sku( $sku );
			$product->set_image_id( $image_id );
			$product->save();
		}

		add_filter(
			'woocommerce_product_import_pre_insert_product_object',
			static function ( $product ) {
				if ( 'ALT-4' === $product->get_sku() ) {
					throw new Exception( 'Save refused.' );
				}
				return $product;
			}
		);

		$results = $this->import_csv( "SKU,Images,Image alt text\nALT-4,http://example.com/failed.jpg,CSV text\nALT-5,,\n", true );

		$this->assertCount( 1, $results['failed'], 'The first row should fail.' );
		$this->assertCount( 1, $results['updated'], 'The second row should update its product.' );
		$this->assertSame( '', get_post_meta( $image_id, '_wp_attachment_image_alt', true ), 'The image is shared, so a failed row should not change its alt text.' );
		$this->assertArrayNotHasKey( 'warnings', $results, 'No alt text was changed, so nothing should be reported.' );
	}

	/**
	 * @testdox An alt text write that fails is not reported as a replacement.
	 */
	public function test_failed_image_alt_text_write_is_not_reported(): void {
		$image_id = $this->create_sourced_attachment( 'http://example.com/locked.jpg' );
		update_post_meta( $image_id, '_wp_attachment_image_alt', 'Existing text' );

		$product = WC_Helper_Product::create_simple_product();
		$product->set_sku( 'ALT-7' );
		$product->set_image_id( $image_id );
		$product->save();

		add_filter(
			'update_post_metadata',
			static fn( $check, $object_id, $meta_key ) => '_wp_attachment_image_alt' === $meta_key ? false : $check,
			10,
			3
		);

		$results = $this->import_csv( "SKU,Images,Image alt text\nALT-7,http://example.com/locked.jpg,CSV text\n", true );

		$this->assertCount( 1, $results['updated'], 'The row should still update its product.' );
		$this->assertSame( 'Existing text', get_post_meta( $image_id, '_wp_attachment_image_alt', true ) );
		$this->assertArrayNotHasKey( 'warnings', $results, 'Alt text that was not written should not be reported as replaced.' );
	}

	/**
	 * @testdox A new product that fails to insert without an exception leaves image alt text unchanged.
	 */
	public function test_unsaved_product_leaves_image_alt_text_unchanged(): void {
		$image_id = $this->create_sourced_attachment( 'http://example.com/unsaved.jpg' );

		add_filter(
			'wp_insert_post_empty_content',
			static fn( $maybe_empty, $postarr ) => 'product' === ( $postarr['post_type'] ?? '' ) ? true : $maybe_empty,
			10,
			2
		);

		$this->import_csv( "Type,SKU,Name,Images,Image alt text\nsimple,ALT-6,Shirt,http://example.com/unsaved.jpg,CSV text\n" );

		$this->assertSame( '', get_post_meta( $image_id, '_wp_attachment_image_alt', true ), 'The image is shared, so a product that was not saved should not change its alt text.' );
	}

	/**
	 * Create an attachment whose source URL is recorded, so the importer can resolve it by URL.
	 *
	 * @param string $url Source URL of the image.
	 * @return int Attachment ID.
	 */
	private function create_sourced_attachment( $url ) {
		$attachment_id = wp_insert_attachment(
			array(
				'post_title'     => basename( $url ),
				'post_mime_type' => 'image/jpeg',
				'post_status'    => 'inherit',
			)
		);
		update_post_meta( $attachment_id, '_wc_attachment_source', $url );

		return $attachment_id;
	}

	/**
	 * Invoke a protected method on an object via reflection.
	 *
	 * @param object $target      Object to invoke the method on.
	 * @param string $method_name Method name.
	 * @param array  $args        Arguments to pass to the method.
	 * @return mixed Return value of the method.
	 */
	private function invoke_protected( $target, $method_name, $args ) {
		$method = new ReflectionMethod( $target, $method_name );
		$method->setAccessible( true );

		return $method->invokeArgs( $target, $args );
	}

	/**
	 * Test importing file located on another location on server.
	 *
	 * @return void
	 */
	public function test_server_file() {
		self::file_copy( $this->csv_file, ABSPATH . '/sample.csv' );
		$_POST['file_url'] = 'sample.csv';
		$import_controller = new WC_Product_CSV_Importer_Controller();
		$this->assertEquals( ABSPATH . 'sample.csv', $import_controller->handle_upload() );
	}

	/**
	 * Test get_raw_keys.
	 * @since 3.1.0
	 */
	public function test_get_raw_keys() {
		$importer = new WC_Product_CSV_Importer( $this->csv_file, array( 'lines' => 1 ) );
		$raw_keys = array_keys( $this->get_csv_mapped_items() );

		$this->assertEquals( $raw_keys, $importer->get_raw_keys() );
	}

	/**
	 * Test get_mapped_keys.
	 * @since 3.1.0
	 */
	public function test_get_mapped_keys() {
		$args = array(
			'mapping' => $this->get_csv_mapped_items(),
			'lines'   => 1,
		);

		$importer = new WC_Product_CSV_Importer( $this->csv_file, $args );

		$this->assertEquals( array_values( $args['mapping'] ), $importer->get_mapped_keys() );
	}

	/**
	 * @testdox Special column formatting callbacks are only applied to columns whose name starts with the special prefix.
	 */
	public function test_get_formatting_callback_matches_special_columns_by_prefix() {
		$importer = new WC_Product_CSV_Importer( $this->csv_file, array( 'lines' => 1 ) );

		$mapped_keys = array(
			// Canonical special columns.
			'attributes:value1'    => array( $importer, 'parse_comma_field' ),
			'attributes:visible1'  => array( $importer, 'parse_bool_field' ),
			'attributes:taxonomy1' => array( $importer, 'parse_bool_field' ),
			'attributes:default1'  => array( $importer, 'parse_attribute_default_field' ),
			'downloads:url1'       => array( $importer, 'parse_download_file_field' ),
			'meta:_my_field'       => 'wp_kses_post',
			// Columns that merely contain a special name must fall back to wc_clean.
			'metamask'             => 'wc_clean',
			'hellometa:'           => 'wc_clean',
			'product_metadata'     => 'wc_clean',
			'my attributes:value'  => 'wc_clean',
			'a downloads:url1'     => 'wc_clean',
			// Special columns handled elsewhere still get the default callback.
			'attributes:name1'     => 'wc_clean',
			'downloads:name1'      => 'wc_clean',
		);

		$reflected_keys = new ReflectionProperty( $importer, 'mapped_keys' );
		$reflected_keys->setAccessible( true );
		$reflected_keys->setValue( $importer, array_keys( $mapped_keys ) );

		$callbacks = $this->invoke_protected( $importer, 'get_formatting_callback', array() );

		$this->assertEquals( array_values( $mapped_keys ), $callbacks );
	}

	/**
	 * Test get_raw_data.
	 * @since 3.1.0
	 */
	public function test_get_raw_data() {
		$importer = new WC_Product_CSV_Importer(
			$this->csv_file,
			array(
				'parse' => false,
				'lines' => 2,
			)
		);
		$items    = array(
			array(
				ProductType::SIMPLE,
				'WOOLOGO',
				'Woo Logo',
				'1',
				'',
				'visible',
				'Lorem ipsum dolor sit amet, at exerci civibus appetere sit, iuvaret hendrerit mea no. Eam integre feugait liberavisse an.',
				'Lorem ipsum dolor sit amet, at exerci civibus appetere sit, iuvaret hendrerit mea no. Eam integre feugait liberavisse an.',
				'2017-01-01',
				'2030-01-01 0:00:00',
				ProductTaxStatus::TAXABLE,
				'standard',
				'1',
				'5',
				'notify',
				'1',
				'1',
				'1',
				'20',
				'40',
				'1',
				'Lorem ipsum dolor sit amet.',
				'18',
				'20',
				'Clothing, Clothing > T-shirts',
				'',
				'TopBrand, TopBrand > KidCakes',
				'',
				'http://demo.woothemes.com/woocommerce/wp-content/uploads/sites/56/2013/06/T_1_front.jpg, http://demo.woothemes.com/woocommerce/wp-content/uploads/sites/56/2013/06/T_1_back.jpg',
				'',
				'',
				'',
				'WOOALBUM',
				'WOOALBUM',
				'',
				'',
				'',
				'0',
				'Color',
				'Red',
				'',
				'',
				'',
				'',
				'',
				'',
				'',
			),
			array(
				'simple, downloadable, virtual',
				'WOOALBUM',
				'Woo Album #1',
				'1',
				'1',
				'visible',
				'Lorem ipsum dolor sit amet, at exerci civibus appetere sit, iuvaret hendrerit mea no. Eam integre feugait liberavisse an.',
				'Lorem ipsum dolor sit amet, at exerci civibus appetere sit, iuvaret hendrerit mea no. Eam integre feugait liberavisse an.',
				'Jul 8, 2023',
				'1689239400',
				ProductTaxStatus::TAXABLE,
				'standard',
				'1',
				'',
				'',
				'',
				'',
				'',
				'',
				'',
				'1',
				'Lorem ipsum dolor sit amet.',
				'4',
				'5',
				'Music > Albums, Music',
				'Woo',
				'TopBrand > Slice, TopBrand',
				'',
				'http://demo.woothemes.com/woocommerce/wp-content/uploads/sites/56/2013/06/cd_1_angle.jpg, http://demo.woothemes.com/woocommerce/wp-content/uploads/sites/56/2013/06/cd_1_flat.jpg',
				'10',
				'90',
				'',
				'WOOLOGO',
				'WOOLOGO',
				'',
				'',
				'',
				'1',
				'Label',
				'WooCommerce',
				'Vinyl',
				'180-Gram',
				'',
				'',
				'4ff604c2-97bd-4869-938b-7798ba6648ab',
				'Album flac',
				'http://woo.dev/albums/album.flac',
			),
		);

		$this->assertEquals( $items, $importer->get_raw_data() );
	}

	/**
	 * Test get_parsed_data.
	 * @since 3.1.0
	 */
	public function test_get_parsed_data() {
		$args = array(
			'mapping' => $this->get_csv_mapped_items(),
			'parse'   => true,
		);

		$importer = new WC_Product_CSV_Importer( $this->csv_file, $args );
		$items    = array(
			array(
				'type'                  => ProductType::SIMPLE,
				'sku'                   => 'WOOLOGO',
				'name'                  => 'Woo Logo',
				'featured'              => '',
				'catalog_visibility'    => CatalogVisibility::VISIBLE,
				'short_description'     => 'Lorem ipsum dolor sit amet, at exerci civibus appetere sit, iuvaret hendrerit mea no. Eam integre feugait liberavisse an.',
				'description'           => 'Lorem ipsum dolor sit amet, at exerci civibus appetere sit, iuvaret hendrerit mea no. Eam integre feugait liberavisse an.',
				'date_on_sale_from'     => '2017-01-01',
				'date_on_sale_to'       => '2030-01-01 0:00:00',
				'tax_status'            => ProductTaxStatus::TAXABLE,
				'tax_class'             => 'standard',
				'stock_status'          => ProductStockStatus::IN_STOCK,
				'stock_quantity'        => 5,
				'backorders'            => 'notify',
				'sold_individually'     => true,
				'weight'                => 1.0,
				'length'                => 1.0,
				'width'                 => 20.0,
				'height'                => 40.0,
				'reviews_allowed'       => true,
				'purchase_note'         => 'Lorem ipsum dolor sit amet.',
				'sale_price'            => '18',
				'regular_price'         => '20',
				'shipping_class_id'     => 0,
				'download_limit'        => '',
				'download_expiry'       => '',
				'product_url'           => '',
				'button_text'           => '',
				'status'                => ProductStatus::PUBLISH,
				'raw_image_id'          => 'http://demo.woothemes.com/woocommerce/wp-content/uploads/sites/56/2013/06/T_1_front.jpg',
				'raw_gallery_image_ids' => array( 'http://demo.woothemes.com/woocommerce/wp-content/uploads/sites/56/2013/06/T_1_back.jpg' ),
				'virtual'               => '',
				'downloadable'          => '',
				'manage_stock'          => true,
				'virtual'               => false,
				'downloadable'          => false,
				'raw_attributes'        => array(
					array(
						'name' => 'Color',
					),
				),
				'menu_order'            => 0,
			),
			array(
				'type'                  => ProductType::SIMPLE,
				'sku'                   => 'WOOALBUM',
				'name'                  => 'Woo Album #1',
				'featured'              => true,
				'catalog_visibility'    => CatalogVisibility::VISIBLE,
				'short_description'     => 'Lorem ipsum dolor sit amet, at exerci civibus appetere sit, iuvaret hendrerit mea no. Eam integre feugait liberavisse an.',
				'description'           => 'Lorem ipsum dolor sit amet, at exerci civibus appetere sit, iuvaret hendrerit mea no. Eam integre feugait liberavisse an.',
				'date_on_sale_from'     => 'Jul 8, 2023',
				'date_on_sale_to'       => '2023-07-13T09:10:00Z',
				'tax_status'            => ProductTaxStatus::TAXABLE,
				'tax_class'             => 'standard',
				'stock_status'          => ProductStockStatus::IN_STOCK,
				'stock_quantity'        => '',
				'backorders'            => 'no',
				'sold_individually'     => '',
				'weight'                => '',
				'length'                => '',
				'width'                 => '',
				'height'                => '',
				'reviews_allowed'       => true,
				'purchase_note'         => 'Lorem ipsum dolor sit amet.',
				'sale_price'            => '4',
				'regular_price'         => '5',
				'shipping_class_id'     => 0,
				'download_limit'        => 10,
				'download_expiry'       => 90,
				'product_url'           => '',
				'button_text'           => '',
				'status'                => ProductStatus::PUBLISH,
				'raw_image_id'          => 'http://demo.woothemes.com/woocommerce/wp-content/uploads/sites/56/2013/06/cd_1_angle.jpg',
				'raw_gallery_image_ids' => array( 'http://demo.woothemes.com/woocommerce/wp-content/uploads/sites/56/2013/06/cd_1_flat.jpg' ),
				'virtual'               => true,
				'downloadable'          => true,
				'manage_stock'          => false,
				'raw_attributes'        => array(
					array(
						'name' => 'Label',
					),
					array(
						'value' => array( '180-Gram' ),
						'name'  => 'Vinyl',
					),
				),
				'downloads'             => array(
					array(
						'name'        => 'Album flac',
						'file'        => 'http://woo.dev/albums/album.flac',
						'download_id' => '4ff604c2-97bd-4869-938b-7798ba6648ab',
					),
				),
				'menu_order'            => 1,
			),
			array(
				'type'               => ProductType::EXTERNAL,
				'sku'                => '',
				'name'               => 'WooCommerce Product CSV Suite',
				'featured'           => '',
				'catalog_visibility' => CatalogVisibility::VISIBLE,
				'short_description'  => 'Lorem ipsum dolor sit amet, at exerci civibus appetere sit, iuvaret hendrerit mea no. Eam integre feugait liberavisse an.',
				'description'        => 'Lorem ipsum dolor sit amet, at exerci civibus appetere sit, iuvaret hendrerit mea no. Eam integre feugait liberavisse an.',
				'date_on_sale_from'  => '2023-07-08 05:10:15',
				'date_on_sale_to'    => '2023-07-13 23:59:59',
				'tax_status'         => ProductTaxStatus::TAXABLE,
				'tax_class'          => 'standard',
				'stock_status'       => ProductStockStatus::IN_STOCK,
				'stock_quantity'     => '',
				'backorders'         => 'no',
				'sold_individually'  => '',
				'weight'             => '',
				'length'             => '',
				'width'              => '',
				'height'             => '',
				'reviews_allowed'    => false,
				'purchase_note'      => 'Lorem ipsum dolor sit amet.',
				'sale_price'         => '180',
				'regular_price'      => '199',
				'shipping_class_id'  => 0,
				'download_limit'     => '',
				'download_expiry'    => '',
				'product_url'        => 'https://woocommerce.com/products/product-csv-import-suite/',
				'button_text'        => 'Buy on WooCommerce.com',
				'status'             => ProductStatus::PUBLISH,
				'raw_image_id'       => null,
				'virtual'            => false,
				'downloadable'       => false,
				'manage_stock'       => false,
				'menu_order'         => 2,
			),
			array(
				'type'                  => ProductType::VARIABLE,
				'sku'                   => 'WOOIDEA',
				'name'                  => 'Ship Your Idea',
				'featured'              => '',
				'catalog_visibility'    => CatalogVisibility::VISIBLE,
				'short_description'     => 'Lorem ipsum dolor sit amet, at exerci civibus appetere sit, iuvaret hendrerit mea no. Eam integre feugait liberavisse an.',
				'description'           => 'Lorem ipsum dolor sit amet, at exerci civibus appetere sit, iuvaret hendrerit mea no. Eam integre feugait liberavisse an.',
				'date_on_sale_from'     => null,
				'date_on_sale_to'       => null,
				'tax_status'            => '',
				'tax_class'             => '',
				'stock_status'          => ProductStockStatus::OUT_OF_STOCK,
				'stock_quantity'        => '',
				'backorders'            => 'no',
				'sold_individually'     => '',
				'weight'                => '',
				'length'                => '',
				'width'                 => '',
				'height'                => '',
				'reviews_allowed'       => true,
				'purchase_note'         => 'Lorem ipsum dolor sit amet.',
				'sale_price'            => '',
				'regular_price'         => '',
				'shipping_class_id'     => 0,
				'download_limit'        => '',
				'download_expiry'       => '',
				'product_url'           => '',
				'button_text'           => '',
				'status'                => ProductStatus::PUBLISH,
				'raw_image_id'          => 'http://demo.woothemes.com/woocommerce/wp-content/uploads/sites/56/2013/06/T_4_front.jpg',
				'raw_gallery_image_ids' => array(
					'http://demo.woothemes.com/woocommerce/wp-content/uploads/sites/56/2013/06/T_4_back.jpg',
					'http://demo.woothemes.com/woocommerce/wp-content/uploads/sites/56/2013/06/T_3_front.jpg',
					'http://demo.woothemes.com/woocommerce/wp-content/uploads/sites/56/2013/06/T_3_back.jpg',
				),
				'virtual'               => false,
				'downloadable'          => false,
				'manage_stock'          => false,
				'raw_attributes'        => array(
					array(
						'name'    => 'Color',
						'default' => 'Green',
					),
					array(
						'value'   => array( 'M', 'L' ),
						'name'    => 'Size',
						'default' => 'L',
					),
				),
				'menu_order'            => 3,
			),
			array(
				'type'                  => ProductType::VARIATION,
				'sku'                   => '',
				'name'                  => '',
				'featured'              => '',
				'catalog_visibility'    => CatalogVisibility::VISIBLE,
				'short_description'     => '',
				'description'           => 'Lorem ipsum dolor sit amet, at exerci civibus appetere sit, iuvaret hendrerit mea no. Eam integre feugait liberavisse an.',
				'date_on_sale_from'     => null,
				'date_on_sale_to'       => null,
				'tax_status'            => ProductTaxStatus::TAXABLE,
				'tax_class'             => 'standard',
				'stock_status'          => ProductStockStatus::IN_STOCK,
				'stock_quantity'        => 6,
				'backorders'            => 'no',
				'sold_individually'     => '',
				'weight'                => 1.0,
				'length'                => 2.0,
				'width'                 => 25.0,
				'height'                => 55.0,
				'reviews_allowed'       => '',
				'purchase_note'         => '',
				'sale_price'            => '',
				'regular_price'         => '20',
				'shipping_class_id'     => 0,
				'download_limit'        => '',
				'download_expiry'       => '',
				'product_url'           => '',
				'button_text'           => '',
				'status'                => ProductStatus::PUBLISH,
				'raw_image_id'          => 'http://demo.woothemes.com/woocommerce/wp-content/uploads/sites/56/2013/06/T_4_front.jpg',
				'raw_gallery_image_ids' => array(),
				'virtual'               => false,
				'downloadable'          => false,
				'manage_stock'          => true,
				'raw_attributes'        => array(
					array(
						'name' => 'Color',
					),
					array(
						'value' => array( 'M' ),
						'name'  => 'Size',
					),
				),
				'menu_order'            => 1,
			),
			array(
				'type'                  => ProductType::VARIATION,
				'sku'                   => '',
				'name'                  => '',
				'featured'              => '',
				'catalog_visibility'    => CatalogVisibility::VISIBLE,
				'short_description'     => '',
				'description'           => 'Lorem ipsum dolor sit amet, at exerci civibus appetere sit, iuvaret hendrerit mea no. Eam integre feugait liberavisse an.',
				'date_on_sale_from'     => null,
				'date_on_sale_to'       => null,
				'tax_status'            => ProductTaxStatus::TAXABLE,
				'tax_class'             => 'standard',
				'stock_status'          => ProductStockStatus::IN_STOCK,
				'stock_quantity'        => 10,
				'backorders'            => 'yes',
				'sold_individually'     => '',
				'weight'                => 1.0,
				'length'                => 2.0,
				'width'                 => 25.0,
				'height'                => 55.0,
				'reviews_allowed'       => '',
				'purchase_note'         => '',
				'sale_price'            => '17.99',
				'regular_price'         => '20',
				'shipping_class_id'     => 0,
				'download_limit'        => '',
				'download_expiry'       => '',
				'product_url'           => '',
				'button_text'           => '',
				'status'                => ProductStatus::PUBLISH,
				'raw_image_id'          => 'http://demo.woothemes.com/woocommerce/wp-content/uploads/sites/56/2013/06/T_3_front.jpg',
				'raw_gallery_image_ids' => array(),
				'virtual'               => false,
				'downloadable'          => false,
				'manage_stock'          => true,
				'raw_attributes'        => array(
					array(
						'name' => 'Color',
					),
					array(
						'value' => array( 'L' ),
						'name'  => 'Size',
					),
				),
				'menu_order'            => 2,
			),
			array(
				'type'                  => ProductType::GROUPED,
				'sku'                   => '',
				'name'                  => 'Best Woo Products',
				'featured'              => true,
				'catalog_visibility'    => CatalogVisibility::VISIBLE,
				'short_description'     => 'Lorem ipsum dolor sit amet, at exerci civibus appetere sit, iuvaret hendrerit mea no. Eam integre feugait liberavisse an.',
				'description'           => 'Lorem ipsum dolor sit amet, at exerci civibus appetere sit, iuvaret hendrerit mea no. Eam integre feugait liberavisse an.',
				'date_on_sale_from'     => null,
				'date_on_sale_to'       => null,
				'tax_status'            => '',
				'tax_class'             => '',
				'stock_status'          => ProductStockStatus::IN_STOCK,
				'stock_quantity'        => '',
				'backorders'            => 'no',
				'sold_individually'     => '',
				'weight'                => '',
				'length'                => '',
				'width'                 => '',
				'height'                => '',
				'reviews_allowed'       => '',
				'purchase_note'         => '',
				'sale_price'            => '',
				'regular_price'         => '',
				'shipping_class_id'     => 0,
				'download_limit'        => '',
				'download_expiry'       => '',
				'product_url'           => '',
				'button_text'           => '',
				'status'                => ProductStatus::PUBLISH,
				'raw_image_id'          => 'http://demo.woothemes.com/woocommerce/wp-content/uploads/sites/56/2013/06/T_1_front.jpg',
				'raw_gallery_image_ids' => array( 'http://demo.woothemes.com/woocommerce/wp-content/uploads/sites/56/2013/06/cd_1_angle.jpg' ),
				'virtual'               => false,
				'downloadable'          => false,
				'manage_stock'          => false,
				'menu_order'            => 4,
			),
		);

		$parsed_data = $importer->get_parsed_data();

		// Remove fields that depends on product ID or term ID.
		foreach ( $parsed_data as &$data ) {
			unset( $data['parent_id'], $data['upsell_ids'], $data['cross_sell_ids'], $data['children'], $data['category_ids'], $data['tag_ids'], $data['brand_ids'] );
		}

		$this->assertEquals( $items, $parsed_data );
	}

	/**
	 * Test get_parsed_data with brands.
	 *
	 * @since 10.3.5
	 */
	public function test_get_parsed_data_brands() {

		// Set admin user to allow term creation.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$args = array(
			'mapping' => $this->get_csv_mapped_items(),
			'parse'   => true,
		);

		// Expected brand strings for each product from CSV.
		// Note: Hierarchical terms store only the leaf name, not the full path.
		$expected_brands = array(
			array( 'TopBrand', 'KidCakes' ),                  // Woo Logo: "TopBrand, TopBrand > KidCakes".
			array( 'Slice', 'TopBrand' ),                     // Woo Album #1: "TopBrand > Slice, TopBrand".
			array( 'Another Brand' ),                         // WooCommerce Product CSV Suite: "Another Brand".
			array( 'TopBrand', 'KidCakes' ),                  // Ship Your Idea: "TopBrand, TopBrand > KidCakes".
			array(),                                          // Variation 1: No brands.
			array(),                                          // Variation 2: No brands.
			array( 'TopBrand', 'KidCakes', 'Slice' ),         // Best Woo Products: "TopBrand, TopBrand > KidCakes, TopBrand > Slice".
		);

		$importer    = new WC_Product_CSV_Importer( $this->csv_file, $args );
		$parsed_data = $importer->get_parsed_data();

		// Verify that each product in parsed_data has the correct brand_ids assigned.
		foreach ( $parsed_data as $index => $data ) {
			// Get the expected brand term IDs for this product.
			$expected_brand_ids = array();
			foreach ( $expected_brands[ $index ] as $brand_name ) {
				$brand = get_term_by( 'name', $brand_name, 'product_brand' );
				if ( $brand && ! is_wp_error( $brand ) ) {
					$expected_brand_ids[] = $brand->term_id;
				}
			}

			// Get actual brand IDs from parsed data.
			$actual_brand_ids = isset( $data['brand_ids'] ) ? $data['brand_ids'] : array();

			// Ensure it's an array (handle cases where it might be a string).
			if ( ! is_array( $actual_brand_ids ) ) {
				$actual_brand_ids = array();
			}

			// Sort both arrays for consistent comparison.
			sort( $expected_brand_ids );
			sort( $actual_brand_ids );

			$this->assertEquals(
				$expected_brand_ids,
				$actual_brand_ids,
				sprintf( 'Product at index %d should have correct brand_ids', $index )
			);
		}

		// Verify hierarchical relationships.
		$topbrand      = get_term_by( 'name', 'TopBrand', 'product_brand' );
		$kidcakes      = get_term_by( 'name', 'KidCakes', 'product_brand' );
		$slice         = get_term_by( 'name', 'Slice', 'product_brand' );
		$another_brand = get_term_by( 'name', 'Another Brand', 'product_brand' );

		// Assert that terms exist.
		$this->assertNotFalse( $topbrand, 'TopBrand term should exist' );
		$this->assertNotFalse( $kidcakes, 'KidCakes term should exist' );
		$this->assertNotFalse( $slice, 'Slice term should exist' );
		$this->assertNotFalse( $another_brand, 'Another Brand term should exist' );

		// Assert hierarchical relationships: KidCakes and Slice should be children of TopBrand.
		$this->assertEquals( 0, $topbrand->parent, 'TopBrand should be a top-level term' );
		$this->assertEquals( $topbrand->term_id, $kidcakes->parent, 'KidCakes should be a child of TopBrand' );
		$this->assertEquals( $topbrand->term_id, $slice->parent, 'Slice should be a child of TopBrand' );
		$this->assertEquals( 0, $another_brand->parent, 'Another Brand should be a top-level term' );
	}

	/**
	 * Test that an escaped comma stays in the brand name while a plain comma still separates brands.
	 *
	 * @since 11.5.0
	 */
	public function test_get_parsed_data_brands_with_escaped_comma() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$csv_file = get_temp_dir() . 'wc-brands-escaped-comma.csv';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Writes a test fixture.
		file_put_contents( $csv_file, "Brands\n\"Acme\\, Inc, Other\"\n" );

		$importer    = new WC_Product_CSV_Importer(
			$csv_file,
			array(
				'mapping' => array( 'Brands' => 'brand_ids' ),
				'parse'   => true,
			)
		);
		$parsed_data = $importer->get_parsed_data();
		wp_delete_file( $csv_file );

		$brand_names = array_map(
			fn( $brand_id ) => get_term( $brand_id, 'product_brand' )->name,
			$parsed_data[0]['brand_ids']
		);
		$this->assertSame( array( 'Acme, Inc', 'Other' ), $brand_names );
	}

	/**
	 * Provides a mocked response for all images that are imported together with the products.
	 * This way it is not necessary to perform a regular request to an external server which would
	 * significantly slow down the tests.
	 *
	 * This function is called by WP_HTTP_TestCase::http_request_listener().
	 *
	 * @param array  $request Request arguments.
	 * @param string $url URL of the request.
	 *
	 * @return array|false mocked response or false to let WP perform a regular request.
	 */
	protected function mock_http_responses( $request, $url ) {
		$mocked_response = false;

		if ( false !== strpos( $url, 'http://demo.woothemes.com' ) ) {

			if ( ! empty( $request['filename'] ) ) {
				self::file_copy( WC_Unit_Tests_Bootstrap::instance()->tests_dir . '/data/Dr1Bczxq4q.png', $request['filename'] );
			}

			$mocked_response = array(
				'body'     => 'Mocked response',
				'response' => array( 'code' => 200 ),
			);
		}

		return $mocked_response;
	}

	/**
	 * Test WC_Product_CSV_Importer_Controller::is_file_valid_csv.
	 */
	public function test_is_file_valid_csv() {
		$this->assertTrue( WC_Product_CSV_Importer_Controller::is_file_valid_csv( 'C:/wamp64/www/test.local/wp-content/uploads/2018/10/products_all_gg-1.csv' ) );
		$this->assertTrue( WC_Product_CSV_Importer_Controller::is_file_valid_csv( '/srv/www/woodev/wp-content/uploads/2018/10/1098488_single.csv' ) );
		$this->assertFalse( WC_Product_CSV_Importer_Controller::is_file_valid_csv( '/srv/www/woodev/wp-content/uploads/2018/10/img.jpg' ) );
		$this->assertFalse( WC_Product_CSV_Importer_Controller::is_file_valid_csv( 'file:///srv/www/woodev/wp-content/uploads/2018/10/1098488_single.csv' ) );
	}

	/**
	 * Test that directory traversal is prevented.
	 */
	public function test_server_path_traversal() {
		if ( ! file_exists( ABSPATH . '../sample.csv' ) ) {
			self::file_copy( $this->csv_file, ABSPATH . '../sample.csv' );
		}

		$_POST['file_url'] = '../sample.csv';
		$import_controller = new WC_Product_CSV_Importer_Controller();
		$import_result     = $import_controller->handle_upload();

		$this->assertTrue( is_wp_error( $import_result ) );
		$this->assertEquals( $import_result->get_error_code(), 'woocommerce_product_csv_importer_upload_invalid_file' );
	}
}
