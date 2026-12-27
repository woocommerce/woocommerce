<?php
declare( strict_types = 1 );

use Automattic\WooCommerce\Enums\ProductStatus;
use Automattic\WooCommerce\Internal\ProductGallery\ProductMediaGallery;

/**
 * Class WC_Structured_Data_Test.
 */
class WC_Structured_Data_Test extends \WC_Unit_Test_Case {

	/** @var WC_Structured_Data $structured_data */
	public $structured_data;

	/**
	 * Set up test
	 *
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();
		include_once WC_ABSPATH . 'includes/class-wc-structured-data.php';
		$this->structured_data = new WC_Structured_Data();
	}

	/**
	 * Outputs structured data through the footer hook.
	 *
	 * @return string
	 */
	private function output_footer_structured_data(): string {
		// The test bootstrap retains this deprecated core callback, which is unrelated to structured data.
		remove_action( 'wp_footer', 'the_block_template_skip_link' );
		ob_start();
		do_action( 'wp_footer' );
		return ob_get_clean();
	}

	/**
	 * @testdox get_structured_data() preserves scalar @type grouping.
	 */
	public function test_get_structured_data_preserves_scalar_type_grouping(): void {
		$markup = array(
			'@type' => 'Product',
			'name'  => 'Test product',
		);
		$this->structured_data->set_data( $markup );

		$this->assertSame(
			array(
				'@context' => 'https://schema.org/',
				'@type'    => 'Product',
				'name'     => 'Test product',
			),
			$this->structured_data->get_structured_data( array( 'product' ) ),
			'Scalar structured data should retain its existing grouping and output.'
		);
	}

	/**
	 * @testdox set_data() accepts a valid list of @type values.
	 *
	 * @testWith [["Car", "Product"]]
	 *           [["A"]]
	 *           [["ABCDEFGHIJKLMNOPQRST"]]
	 *
	 * @param array $types Structured data types.
	 */
	public function test_set_data_accepts_valid_array_type( array $types ): void {
		$markup = array(
			'@type' => $types,
			'name'  => 'Test product',
		);

		$this->assertTrue(
			$this->structured_data->set_data( $markup ),
			'A valid array @type should be accepted.'
		);
		$this->assertSame(
			array( $markup ),
			$this->structured_data->get_data(),
			'A valid list of @type values should retain its values and order.'
		);
	}

	/**
	 * @testdox set_data() normalizes a non-list @type array before storage.
	 */
	public function test_set_data_normalizes_non_list_array_type(): void {
		$markup = array(
			'@type' => array(
				0 => 'Product',
				2 => 'Book',
			),
			'name'  => 'Test product',
		);

		$this->assertTrue(
			$this->structured_data->set_data( $markup ),
			'A valid non-list @type array should be accepted.'
		);
		$this->assertSame(
			array(
				array(
					'@type' => array( 'Product', 'Book' ),
					'name'  => 'Test product',
				),
			),
			$this->structured_data->get_data(),
			'A non-list @type array should be reindexed so it encodes as a JSON list.'
		);
	}

	/**
	 * @testdox set_data() rejects an invalid array @type.
	 *
	 * @testWith [[]]
	 *           [["Product", ["Review"]]]
	 *           [["Product", "Invalid-Type"]]
	 *           [["Product", "ABCDEFGHIJKLMNOPQRSTU"]]
	 *
	 * @param array $types Structured data types.
	 */
	public function test_set_data_rejects_invalid_array_type( array $types ): void {
		$this->assertFalse(
			$this->structured_data->set_data( array( '@type' => $types ) ),
			'Empty arrays, non-string members, and pattern-invalid members should be rejected.'
		);
	}

	/**
	 * @testdox get_structured_data() emits array @type values for matching or unfiltered requests.
	 *
	 * @testWith [["Car", "Product"], ["product"]]
	 *           [["Thing", "CustomType"], ["customtype"]]
	 *           [["Car", "Product"], []]
	 *
	 * @param string[] $schema_types    Schema types stored in the markup.
	 * @param string[] $requested_types Lower-case output types requested by the caller.
	 */
	public function test_get_structured_data_outputs_array_type( array $schema_types, array $requested_types ): void {
		$markup = array(
			'@type' => $schema_types,
			'name'  => 'Test product',
		);
		$this->structured_data->set_data( $markup );

		$this->assertSame(
			array(
				'@context' => 'https://schema.org/',
				'@type'    => $schema_types,
				'name'     => 'Test product',
			),
			$this->structured_data->get_structured_data( $requested_types ),
			'Array @type markup should survive grouping and page-type filtering.'
		);
	}

	/**
	 * @testdox get_structured_data() groups multi-type nodes by requested type priority.
	 */
	public function test_get_structured_data_groups_array_type_by_requested_priority(): void {
		$this->structured_data->set_data(
			array(
				'@type' => 'Product',
				'name'  => 'Scalar product',
			)
		);
		$this->structured_data->set_data(
			array(
				'@type' => array( 'Review', 'Product' ),
				'name'  => 'Multi-type product',
			)
		);

		$this->assertSame(
			array(
				'@context' => 'https://schema.org/',
				'@graph'   => array(
					array(
						'@type' => 'Product',
						'name'  => 'Scalar product',
					),
					array(
						'@type' => array( 'Review', 'Product' ),
						'name'  => 'Multi-type product',
					),
				),
			),
			$this->structured_data->get_structured_data( array( 'product', 'review' ) ),
			'Multi-type nodes should join the group selected by the requested type order.'
		);
	}

	/**
	 * @testdox woocommerce_structured_data_context receives the string grouping key and complete @type array.
	 */
	public function test_structured_data_context_receives_array_type_and_string_grouping_key(): void {
		$markup           = array(
			'@type' => array( 'Review', 'Product' ),
			'name'  => 'Multi-type product',
		);
		$filter_arguments = array();

		add_filter(
			'woocommerce_structured_data_context',
			static function ( $context, $data, $type, $value ) use ( &$filter_arguments ) {
				$filter_arguments = array(
					'type'  => $type,
					'value' => $value,
				);

				return $context;
			},
			10,
			4
		);

		$this->structured_data->set_data( $markup );
		$this->structured_data->get_structured_data( array( 'product', 'review' ) );

		$this->assertSame(
			array(
				'type'  => 'product',
				'value' => array( $markup ),
			),
			$filter_arguments,
			'The context filter should receive the selected string grouping key and the unmodified multi-type node.'
		);
	}

	/**
	 * @testdox get_structured_data() excludes multi-type nodes without a requested type.
	 */
	public function test_get_structured_data_excludes_array_type_without_requested_match(): void {
		$this->structured_data->set_data(
			array(
				'@type' => array( 'Thing', 'CreativeWork' ),
				'name'  => 'Unrequested node',
			)
		);

		$this->assertSame(
			array(),
			$this->structured_data->get_structured_data( array( 'product' ) ),
			'Multi-type nodes without a requested type should be excluded.'
		);
	}

	/**
	 * @testdox get_structured_data() returns every node when no types are requested.
	 *
	 * @testWith [null]
	 *           [false]
	 *           [""]
	 *           [0]
	 *
	 * @param mixed $requested_types Falsy value standing in for "no type filtering".
	 */
	public function test_get_structured_data_returns_array_type_when_no_types_requested( $requested_types ): void {
		$this->structured_data->set_data(
			array(
				'@type' => array( 'Car', 'Product' ),
				'name'  => 'Multi-type product',
			)
		);

		$this->assertSame(
			array(
				'@context' => 'https://schema.org/',
				'@type'    => array( 'Car', 'Product' ),
				'name'     => 'Multi-type product',
			),
			$this->structured_data->get_structured_data( $requested_types ),
			'A falsy $types means "return everything", the same as it does for scalar @type nodes.'
		);
	}

	/**
	 * @testdox Order structured data looks up the product image with an integer attachment ID.
	 */
	public function test_order_data_passes_an_integer_attachment_id_to_wordpress(): void {
		$image_id = self::factory()->post->create( array( 'post_type' => 'attachment' ) );
		$product  = WC_Helper_Product::create_simple_product( false );
		$product->set_image_id( $image_id );
		$product = wc_get_product( $product->save() );
		$order   = WC_Helper_Order::create_order( 1, $product );

		$received_id = null;
		add_filter(
			'wp_get_attachment_image_src',
			static function ( $image, $attachment_id ) use ( &$received_id ) {
				if ( null === $received_id ) {
					$received_id = $attachment_id;
				}
				return $image;
			},
			10,
			2
		);

		$this->structured_data->generate_order_data( $order );

		$this->assertSame( $image_id, $received_id, 'The attachment ID passed to WordPress should be an integer.' );
	}

	/**
	 * Test is_valid_gtin function
	 *
	 * @return void
	 */
	public function test_is_valid_gtin(): void {

		$valid_gtins = array(
			'12345678',
			'123456789012',
			'1234567890123',
			'12345678901234',
		);

		$invalid_gtins = array(
			'',
			null,
			false,
			12345678,
			123.4e-5,
			+1234567,
			'abcdefgh',
			'-9999999',
			'12-45-66',
			'123',
			'123456789012345',
			'123456789',
			'1234567890',
			'12 34 56 78',
			'12 34 56',
			'+12345678',
			'123.4e-5',
		);

		foreach ( $valid_gtins as $valid_gtin ) {
			$this->assertTrue( $this->structured_data->is_valid_gtin( $valid_gtin ) );
		}

		foreach ( $invalid_gtins as $invalid_gtin ) {
			$this->assertFalse( $this->structured_data->is_valid_gtin( $invalid_gtin ) );
		}
	}

	/**
	 * Test prepare_gtin function
	 *
	 * @return void
	 */
	public function test_prepare_gtin(): void {
		$this->assertEquals( $this->structured_data->prepare_gtin( '123-456-78' ), '12345678' );
		$this->assertEquals( $this->structured_data->prepare_gtin( '-123-456-78' ), '12345678' );
		$this->assertEquals( $this->structured_data->prepare_gtin( 'GTIN: 123-456-78' ), '12345678' );
		$this->assertEquals( $this->structured_data->prepare_gtin( '123 456 78' ), '12345678' );
		$this->assertEquals( $this->structured_data->prepare_gtin( null ), '' );
		$this->assertEquals( $this->structured_data->prepare_gtin( 'GTIN' ), '' );
		$this->assertEquals( $this->structured_data->prepare_gtin( 123 ), '' );
		$this->assertEquals( $this->structured_data->prepare_gtin( array( '123-456-78', '123-456-78' ) ), '' );
		$this->assertEquals( $this->structured_data->prepare_gtin( '+12345678' ), '12345678' );
		$this->assertEquals( $this->structured_data->prepare_gtin( '123.4e-5' ), '12345' );
	}

	/**
	 * @testdox Product structured data is generated when the product template omits the summary action.
	 */
	public function test_output_structured_data_generates_missing_product_data_in_footer(): void {
		$product = WC_Helper_Product::create_simple_product();
		$this->go_to( get_permalink( $product->get_id() ) );

		$this->output_footer_structured_data();

		$this->assertSame(
			'Product',
			$this->structured_data->get_data()[0]['@type'] ?? null,
			'The queried product should have structured data even when the summary action did not run.'
		);
	}

	/**
	 * @testdox Direct output outside the footer does not generate product data.
	 */
	public function test_output_structured_data_does_not_generate_product_data_outside_footer(): void {
		$product = WC_Helper_Product::create_simple_product();
		$this->go_to( get_permalink( $product->get_id() ) );

		ob_start();
		$this->structured_data->output_structured_data();
		$output = ob_get_clean();

		$this->assertSame( array(), $this->structured_data->get_data(), 'Direct output must not generate product data outside the footer.' );
		$this->assertStringNotContainsString( '"Product"', $output, 'Direct output must not include Product schema.' );
	}

	/**
	 * @testdox Password-protected products do not generate structured data from either the summary or the footer.
	 */
	public function test_password_protected_product_does_not_generate_product_data(): void {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_post_password( 'secret' );
		$product->save();
		$this->go_to( get_permalink( $product->get_id() ) );

		$this->structured_data->generate_product_data( $product );
		$this->output_footer_structured_data();

		$this->assertSame( array(), $this->structured_data->get_data(), 'Password-protected products must not expose their details in structured data.' );
	}

	/**
	 * @testdox Removing the product summary callback also disables the footer fallback.
	 */
	public function test_output_structured_data_respects_removed_summary_callback(): void {
		$product = WC_Helper_Product::create_simple_product();
		$this->go_to( get_permalink( $product->get_id() ) );
		remove_action( 'woocommerce_single_product_summary', array( $this->structured_data, 'generate_product_data' ), 60 );

		$this->output_footer_structured_data();

		$this->assertSame( array(), $this->structured_data->get_data(), 'The fallback must respect extensions that disable product schema generation.' );
	}

	/**
	 * @testdox Product structured data is not duplicated when the product summary already generated it.
	 */
	public function test_output_structured_data_does_not_duplicate_existing_product_data(): void {
		$product = WC_Helper_Product::create_simple_product();
		$this->go_to( get_permalink( $product->get_id() ) );
		$this->structured_data->generate_product_data( $product );

		$this->output_footer_structured_data();

		$this->assertCount( 1, $this->structured_data->get_data(), 'The fallback should not duplicate existing product data.' );
	}

	/**
	 * @testdox Product structured data for another product does not prevent generating data for the queried product.
	 */
	public function test_output_structured_data_ignores_other_product_data(): void {
		$product       = WC_Helper_Product::create_simple_product();
		$other_product = WC_Helper_Product::create_simple_product();
		$this->go_to( get_permalink( $product->get_id() ) );
		$this->structured_data->generate_product_data( $other_product );

		$this->output_footer_structured_data();

		$data = $this->structured_data->get_data();
		$this->assertCount( 2, $data, 'The fallback should generate data for the queried product.' );
		$this->assertSame( get_permalink( $product->get_id() ) . '#product', $data[1]['@id'], 'The second Product node should describe the queried product.' );
	}

	/**
	 * @testdox Product schema includes unique gallery images after the featured image.
	 */
	public function test_product_schema_includes_gallery_images(): void {
		$featured  = $this->create_schema_attachment( 'featured.jpg' );
		$gallery   = $this->create_schema_attachment( 'gallery.jpg' );
		$duplicate = $this->create_schema_attachment( 'gallery.jpg' );
		$pdf       = $this->create_schema_attachment( 'document.pdf', 'application/pdf' );
		$invalid   = self::factory()->post->create();

		$product = WC_Helper_Product::create_simple_product();
		$product->set_image_id( $featured );
		$product->set_gallery_image_ids( array( $gallery, $featured, $duplicate, $pdf, $invalid ) );
		$this->structured_data->generate_product_data( $product );

		$this->assertSame(
			array( wp_get_attachment_url( $featured ), wp_get_attachment_url( $gallery ) ),
			$this->structured_data->get_data()[0]['image'],
			'The featured image should precede unique, valid gallery URLs.'
		);
	}

	/**
	 * @testdox Product schema preserves single-image output and supports a gallery without a featured image.
	 * @testWith [true, false]
	 *           [false, true]
	 *           [false, false]
	 *
	 * @param bool $featured Whether to set a featured image.
	 * @param bool $gallery Whether to set a gallery image.
	 */
	public function test_product_schema_with_one_or_no_image( bool $featured, bool $gallery ): void {
		$image   = $this->create_schema_attachment( 'product.jpg' );
		$product = WC_Helper_Product::create_simple_product();
		$product->set_image_id( $featured ? $image : 0 );
		$product->set_gallery_image_ids( $gallery ? array( $image ) : array() );
		$this->structured_data->generate_product_data( $product );

		$data = $this->structured_data->get_data()[0];
		if ( $featured || $gallery ) {
			$this->assertSame( wp_get_attachment_url( $image ), $data['image'] );
		} else {
			$this->assertArrayNotHasKey( 'image', $data );
		}
	}

	/**
	 * Create an attachment for product schema tests.
	 *
	 * @param string $file Attachment file name.
	 * @param string $mime_type Attachment MIME type.
	 * @return int Attachment ID.
	 */
	private function create_schema_attachment( string $file, string $mime_type = 'image/jpeg' ): int {
		$id = self::factory()->post->create(
			array(
				'post_type'      => 'attachment',
				'post_mime_type' => $mime_type,
			)
		);
		update_post_meta( $id, '_wp_attached_file', $file );
		return $id;
	}

	/**
	 * @testdox Product schema includes usable gallery videos in order and omits them when disabled or without thumbnails.
	 */
	public function test_product_gallery_video_structured_data(): void {
		update_option( ProductMediaGallery::ENABLE_OPTION_NAME, 'yes' );
		$uploads = wp_get_upload_dir();
		$image   = wp_insert_attachment(
			array( 'post_mime_type' => 'image/jpeg' ),
			$uploads['basedir'] . '/product.jpg'
		);
		$poster  = wp_insert_attachment(
			array( 'post_mime_type' => 'image/jpeg' ),
			$uploads['basedir'] . '/poster.jpg'
		);
		$first   = wp_insert_attachment(
			array(
				'post_title'     => 'First video',
				'post_mime_type' => 'video/mp4',
				'post_date'      => '2024-01-02 03:04:05',
				'post_date_gmt'  => '2024-01-02 03:04:05',
			),
			$uploads['basedir'] . '/first.mp4'
		);
		$second  = wp_insert_attachment(
			array(
				'post_title'     => 'Second video',
				'post_mime_type' => 'video/mp4',
				'post_date'      => '2024-02-03 04:05:06',
				'post_date_gmt'  => '2024-02-03 04:05:06',
			),
			$uploads['basedir'] . '/second.mp4'
		);
		$product = WC_Helper_Product::create_simple_product();
		$product->set_image_id( $image );
		$product->save();
		ProductMediaGallery::set_stored_video_gallery_items(
			$product,
			array(
				array(
					'id'       => $second,
					'position' => 1,
				),
				array(
					'id'        => $first,
					'position'  => 0,
					'poster_id' => $poster,
				),
			)
		);

		$sut = new WC_Structured_Data();
		$sut->generate_product_data( $product );
		$this->assertSame(
			array(
				array(
					'@type'        => 'VideoObject',
					'name'         => 'First video',
					'contentUrl'   => wp_get_attachment_url( $first ),
					'thumbnailUrl' => wp_get_attachment_image_url( $poster, 'full' ),
					'uploadDate'   => '2024-01-02T03:04:05+00:00',
				),
				array(
					'@type'        => 'VideoObject',
					'name'         => 'Second video',
					'contentUrl'   => wp_get_attachment_url( $second ),
					'thumbnailUrl' => wp_get_attachment_image_url( $image, 'full' ),
					'uploadDate'   => '2024-02-03T04:05:06+00:00',
				),
			),
			$sut->get_data()[0]['subjectOf']
		);

		update_option( ProductMediaGallery::ENABLE_OPTION_NAME, 'no' );
		$sut = new WC_Structured_Data();
		$sut->generate_product_data( $product );
		$this->assertArrayNotHasKey( 'subjectOf', $sut->get_data()[0] );

		update_option( ProductMediaGallery::ENABLE_OPTION_NAME, 'yes' );
		$product->set_image_id( 0 );
		$product->save();
		$sut = new WC_Structured_Data();
		$sut->generate_product_data( $product );
		$this->assertSame( array( 'First video' ), array_column( $sut->get_data()[0]['subjectOf'], 'name' ) );
	}

	/**
	 * @testdox Product schema includes zero MPNs, omits empty values, and preserves extension filters.
	 * @testWith ["0"]
	 *           [""]
	 *
	 * @param string $mpn Manufacturer part number.
	 */
	public function test_mpn_structured_data( string $mpn ): void {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_mpn( $mpn );
		$sut = new WC_Structured_Data();
		$sut->generate_product_data( $product );
		$this->assertSame( '' === $mpn ? null : $mpn, $sut->get_data()[0]['mpn'] ?? null );

		add_filter(
			'woocommerce_structured_data_product',
			static function ( $markup ) {
				$markup['mpn'] = 'EXTENSION-MPN';
				return $markup;
			}
		);
		$sut = new WC_Structured_Data();
		$sut->generate_product_data( $product );
		$this->assertSame( 'EXTENSION-MPN', $sut->get_data()[0]['mpn'] );
	}

	/**
	 * @testdox Product schema follows the breadcrumb category selection and includes its ancestors.
	 */
	public function test_product_category_path(): void {
		$parent  = wp_insert_term( 'Clothing', 'product_cat' );
		$child   = wp_insert_term( 'Hoodies', 'product_cat', array( 'parent' => $parent['term_id'] ) );
		$other   = wp_insert_term( 'Accessories', 'product_cat' );
		$product = WC_Helper_Product::create_simple_product();
		$product->set_category_ids( array( $child['term_id'], $other['term_id'] ) );
		$product->save();

		$sut = new WC_Structured_Data();
		$sut->generate_product_data( $product );
		$this->assertSame( 'Clothing > Hoodies', $sut->get_data()[0]['category'] );

		add_filter(
			'woocommerce_breadcrumb_main_term',
			static function () use ( $other ) {
				return get_term( $other['term_id'], 'product_cat' );
			}
		);
		$sut = new WC_Structured_Data();
		$sut->generate_product_data( $product );
		$this->assertSame( 'Accessories', $sut->get_data()[0]['category'] );
	}

	/**
	 * @testdox Product schema output preserves ampersands in category names.
	 */
	public function test_product_category_output_preserves_ampersands(): void {
		$category = wp_insert_term( 'Food & Drink', 'product_cat' );
		$product  = WC_Helper_Product::create_simple_product();
		$product->set_category_ids( array( $category['term_id'] ) );
		$product->save();
		$this->go_to( get_permalink( $product->get_id() ) );

		$sut = new WC_Structured_Data();
		$sut->generate_product_data( $product );
		ob_start();
		$sut->output_structured_data();
		$output = ob_get_clean();

		$this->assertMatchesRegularExpression( '~^<script type="application/ld\+json">(.*)</script>$~s', $output );
		preg_match( '~^<script type="application/ld\+json">(.*)</script>$~s', $output, $matches );
		$data = json_decode( $matches[1], true );
		$this->assertSame( 'Food & Drink', $data['category'] );
	}

	/**
	 * @testdox Product schema omits an invalid breadcrumb category.
	 */
	public function test_product_with_invalid_category_path(): void {
		$product = WC_Helper_Product::create_simple_product();
		add_filter( 'woocommerce_breadcrumb_main_term', '__return_null' );

		$sut = new WC_Structured_Data();
		$sut->generate_product_data( $product );
		$this->assertArrayNotHasKey( 'category', $sut->get_data()[0] );
	}

	/**
	 * @testdox Product schema uses the selected variation's MPN without inheriting the parent's value.
	 * @testWith ["CHILD-PART", true, "CHILD-PART"]
	 *           ["0", true, "0"]
	 *           ["", true, null]
	 *           ["CHILD-PART", false, "PARENT-PART"]
	 *
	 * @param string      $variation_mpn Variation MPN.
	 * @param bool        $selected Whether the request selects the variation.
	 * @param string|null $expected_mpn Expected MPN, or null when it should be omitted.
	 */
	public function test_mpn_structured_data_for_selected_variation( string $variation_mpn, bool $selected, ?string $expected_mpn ): void {
		$product = WC_Helper_Product::create_variation_product();
		$product->set_mpn( 'PARENT-PART' );
		$product->save();
		$variation = wc_get_product( wc_get_product_id_by_sku( 'DUMMY SKU VARIABLE HUGE RED 0' ) );
		$variation->set_mpn( $variation_mpn );
		$variation->save();
		WC_Product_Variable::sync( $product->get_id() );

		if ( $selected ) {
			$_GET['attribute_pa_size']   = 'huge';
			$_GET['attribute_pa_colour'] = 'red';
			$_GET['attribute_pa_number'] = '0';
		}
		$sut = new WC_Structured_Data();
		$sut->generate_product_data( wc_get_product( $product->get_id() ) );
		$data = $sut->get_data()[0];

		$this->assertSame( $selected ? 'Offer' : 'AggregateOffer', $data['offers'][0]['@type'] );
		if ( null === $expected_mpn ) {
			$this->assertArrayNotHasKey( 'mpn', $data );
		} else {
			$this->assertSame( $expected_mpn, $data['mpn'] );
		}
	}

	/**
	 * @testdox Product measurements use the configured unit codes and map length to depth.
	 * @testWith ["kg", "KGM", "m", "MTR"]
	 *           ["g", "GRM", "cm", "CMT"]
	 *           ["lbs", "LBR", "mm", "MMT"]
	 *           ["oz", "ONZ", "in", "INH"]
	 *           ["kg", "KGM", "yd", "YRD"]
	 *
	 * @param string $weight_unit Weight unit.
	 * @param string $weight_code Expected weight code.
	 * @param string $dimension_unit Dimension unit.
	 * @param string $dimension_code Expected dimension code.
	 */
	public function test_product_measurement_unit_codes( string $weight_unit, string $weight_code, string $dimension_unit, string $dimension_code ): void {
		update_option( 'woocommerce_weight_unit', $weight_unit );
		update_option( 'woocommerce_dimension_unit', $dimension_unit );
		$product = WC_Helper_Product::create_simple_product();
		$product->set_weight( '2.5' );
		$product->set_length( '3' );
		$product->set_width( '4' );
		$product->set_height( '5' );

		$sut = new WC_Structured_Data();
		$sut->generate_product_data( $product );
		$data = $sut->get_data()[0];
		$this->assertSame(
			array(
				'@type'    => 'QuantitativeValue',
				'value'    => 2.5,
				'unitCode' => $weight_code,
			),
			$data['weight']
		);
		$this->assertSame(
			array(
				'@type'    => 'QuantitativeValue',
				'value'    => 3.0,
				'unitCode' => $dimension_code,
			),
			$data['depth']
		);
		$this->assertSame(
			array(
				'@type'    => 'QuantitativeValue',
				'value'    => 4.0,
				'unitCode' => $dimension_code,
			),
			$data['width']
		);
		$this->assertSame(
			array(
				'@type'    => 'QuantitativeValue',
				'value'    => 5.0,
				'unitCode' => $dimension_code,
			),
			$data['height']
		);
	}

	/**
	 * @testdox Empty, non-positive and invalid measurements are omitted from product schema.
	 * @testWith [""]
	 *           ["0"]
	 *           ["-1"]
	 *           ["invalid"]
	 *           ["1e999"]
	 *
	 * @param string $value Measurement returned by a product filter.
	 */
	public function test_invalid_product_measurements_are_omitted( string $value ): void {
		$product = WC_Helper_Product::create_simple_product();
		add_filter(
			'woocommerce_product_get_weight',
			static function () use ( $value ) {
				return $value;
			}
		);
		add_filter(
			'woocommerce_product_get_length',
			static function () use ( $value ) {
				return $value;
			}
		);
		add_filter(
			'woocommerce_product_get_width',
			static function () use ( $value ) {
				return $value;
			}
		);
		add_filter(
			'woocommerce_product_get_height',
			static function () use ( $value ) {
				return $value;
			}
		);
		$sut = new WC_Structured_Data();
		$sut->generate_product_data( $product );
		$data = $sut->get_data()[0];
		foreach ( array( 'weight', 'depth', 'width', 'height' ) as $property ) {
			$this->assertArrayNotHasKey( $property, $data );
		}
	}

	/**
	 * @testdox Unsupported units omit their measurements without affecting other units.
	 * @testWith ["unknown", "cm", false, true]
	 *           ["kg", "unknown", true, false]
	 *
	 * @param string $weight_unit Weight unit.
	 * @param string $dimension_unit Dimension unit.
	 * @param bool   $has_weight Whether weight is expected.
	 * @param bool   $has_dimensions Whether dimensions are expected.
	 */
	public function test_unsupported_measurement_units( string $weight_unit, string $dimension_unit, bool $has_weight, bool $has_dimensions ): void {
		update_option( 'woocommerce_weight_unit', $weight_unit );
		update_option( 'woocommerce_dimension_unit', $dimension_unit );
		$product = WC_Helper_Product::create_simple_product();
		$product->set_weight( '2' );
		$product->set_length( '3' );
		$sut = new WC_Structured_Data();
		$sut->generate_product_data( $product );
		$data = $sut->get_data()[0];
		$this->assertSame( $has_weight, isset( $data['weight'] ) );
		$this->assertSame( $has_dimensions, isset( $data['depth'] ) );
	}

	/**
	 * @testdox Selected variations use their own measurements and inherit missing values from the parent.
	 */
	public function test_selected_variation_measurements(): void {
		update_option( 'woocommerce_weight_unit', 'kg' );
		update_option( 'woocommerce_dimension_unit', 'cm' );
		$product = WC_Helper_Product::create_variation_product();
		$product->set_weight( '2' );
		$product->set_length( '3' );
		$product->set_width( '4' );
		$product->set_height( '5' );
		$product->save();
		$variation = wc_get_product( wc_get_product_id_by_sku( 'DUMMY SKU VARIABLE HUGE RED 0' ) );
		$variation->set_weight( '7' );
		$variation->set_length( '' );
		$variation->set_width( '8' );
		$variation->set_height( '' );
		$variation->save();
		WC_Product_Variable::sync( $product->get_id() );
		$original_get = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Preserve the request state for this test.
		try {
			$_GET['attribute_pa_size']   = 'huge';
			$_GET['attribute_pa_colour'] = 'red';
			$_GET['attribute_pa_number'] = '0';
			$sut                         = new WC_Structured_Data();
			$sut->generate_product_data( wc_get_product( $product->get_id() ) );
			$data = $sut->get_data()[0];
			$this->assertSame(
				array(
					'@type'    => 'QuantitativeValue',
					'value'    => 7.0,
					'unitCode' => 'KGM',
				),
				$data['weight']
			);
			$this->assertSame(
				array(
					'@type'    => 'QuantitativeValue',
					'value'    => 3.0,
					'unitCode' => 'CMT',
				),
				$data['depth']
			);
			$this->assertSame(
				array(
					'@type'    => 'QuantitativeValue',
					'value'    => 8.0,
					'unitCode' => 'CMT',
				),
				$data['width']
			);
			$this->assertSame(
				array(
					'@type'    => 'QuantitativeValue',
					'value'    => 5.0,
					'unitCode' => 'CMT',
				),
				$data['height']
			);
		} finally {
			$_GET = $original_get;
		}
	}

	/**
	 * Test simple product offer structured data includes offer-level price currency.
	 *
	 * @return void
	 */
	public function test_simple_product_offer_includes_offer_level_price_currency(): void {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( '97' );
		$product->set_price( '97' );
		$product->save();

		$this->structured_data->generate_product_data( $product );

		$data  = $this->structured_data->get_data();
		$offer = $data[0]['offers'][0];

		$this->assertEquals( '97.00', $offer['price'] );
		$this->assertEquals( get_woocommerce_currency(), $offer['priceCurrency'] );
		$this->assertEquals( get_woocommerce_currency(), $offer['priceSpecification'][0]['priceCurrency'] );
	}

	/**
	 * @testdox An active sale offer includes the sale price and dates with daylight saving offsets.
	 *
	 * @return void
	 */
	public function test_simple_product_offer_on_sale_uses_sale_price_at_offer_level(): void {
		update_option( 'timezone_string', 'America/New_York' );
		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( '100' );
		$product->set_sale_price( '70' );
		$product->set_price( '70' );
		$product->set_date_on_sale_from( strtotime( '2020-01-01 12:00:00 UTC' ) );
		$product->set_date_on_sale_to( strtotime( '2037-06-01 12:00:00 UTC' ) );
		$product->save();

		$this->structured_data->generate_product_data( $product );

		$data  = $this->structured_data->get_data();
		$offer = $data[0]['offers'][0];

		// The offer-level `price` should reflect the sale price, matching `priceSpecification[0]['price']`.
		$this->assertEquals( '70.00', $offer['price'] );
		$this->assertEquals( '70.00', $offer['priceSpecification'][0]['price'] );
		$this->assertEquals( get_woocommerce_currency(), $offer['priceCurrency'] );
		$this->assertSame( '2020-01-01T07:00:00-05:00', $offer['validFrom'] );
		$this->assertSame( '2037-06-01T08:00:00-04:00', $offer['validThrough'] );
	}

	/**
	 * @testdox Sale dates are emitted only when configured and the sale is active.
	 * @testWith ["active"]
	 *           ["future"]
	 *           ["expired"]
	 *           ["unscheduled"]
	 *
	 * @param string $schedule Sale schedule to check.
	 */
	public function test_sale_offer_dates_with_manual_offset( string $schedule ): void {
		update_option( 'timezone_string', '' );
		update_option( 'gmt_offset', 5.5 );
		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( '100' );
		$product->set_sale_price( '70' );
		$product->set_price( '70' );
		if ( 'unscheduled' !== $schedule ) {
			$product->set_date_on_sale_from( strtotime( 'future' === $schedule ? '+1 day' : '2020-01-01 12:00:00 UTC' ) );
			$product->set_date_on_sale_to( strtotime( 'expired' === $schedule ? '-1 day' : '2037-06-01 12:00:00 UTC' ) );
		}

		$this->structured_data->generate_product_data( $product );
		$offer = $this->structured_data->get_data()[0]['offers'][0];
		if ( 'active' === $schedule ) {
			$this->assertSame( '2020-01-01T17:30:00+05:30', $offer['validFrom'] );
			$this->assertSame( '2037-06-01T17:30:00+05:30', $offer['validThrough'] );
		} else {
			$this->assertArrayNotHasKey( 'validFrom', $offer );
			$this->assertArrayNotHasKey( 'validThrough', $offer );
		}
	}

	/**
	 * Create a variable product with one variation per price pair. The sales end on 2037-05-31 in the store timezone.
	 *
	 * @param array $prices Regular and sale price of each variation. An empty sale price means no sale.
	 * @return array Offer from the product structured data.
	 */
	private function get_variable_product_offer( array $prices ): array {
		update_option( 'timezone_string', 'America/New_York' );
		$product = new WC_Product_Variable();
		$product->save();
		foreach ( $prices as list( $regular_price, $sale_price ) ) {
			$variation = new WC_Product_Variation();
			$variation->set_parent_id( $product->get_id() );
			$variation->set_regular_price( $regular_price );
			if ( '' !== $sale_price ) {
				$variation->set_sale_price( $sale_price );
				$variation->set_date_on_sale_to( strtotime( '2037-05-31 23:59:59 America/New_York' ) );
			}
			$variation->save();
		}
		WC_Product_Variable::sync( $product->get_id() );

		$this->structured_data->generate_product_data( wc_get_product( $product->get_id() ) );
		return $this->structured_data->get_data()[0]['offers'][0];
	}

	/**
	 * @testdox Variations with the same sale price are described like a simple product on sale.
	 */
	public function test_variable_product_offer_with_same_sale_prices(): void {
		$offer = $this->get_variable_product_offer( array( array( '80', '50' ), array( '80', '50' ) ) );

		$this->assertSame( 'Offer', $offer['@type'] );
		$this->assertSame( '50.00', $offer['price'] );
		$this->assertSame( '2037-05-31', $offer['priceValidUntil'] );
		$this->assertCount( 2, $offer['priceSpecification'] );
		$this->assertSame( '50.00', $offer['priceSpecification'][0]['price'] );
		$this->assertSame( '2037-05-31', $offer['priceSpecification'][0]['validThrough'] );
		$this->assertArrayNotHasKey( 'priceType', $offer['priceSpecification'][0] );
		$this->assertSame( '80.00', $offer['priceSpecification'][1]['price'] );
		$this->assertSame( 'https://schema.org/ListPrice', $offer['priceSpecification'][1]['priceType'] );
	}

	/**
	 * @testdox Variations with the same regular price and no sale have no list price.
	 */
	public function test_variable_product_offer_with_same_regular_prices(): void {
		$offer = $this->get_variable_product_offer( array( array( '80', '' ), array( '80', '' ) ) );

		$this->assertSame( '80.00', $offer['price'] );
		$this->assertCount( 1, $offer['priceSpecification'] );
	}

	/**
	 * @testdox The sale price of a price range comes from a variation on sale, not from a cheaper one at its regular price.
	 */
	public function test_variable_product_aggregate_offer_uses_price_of_variation_on_sale(): void {
		$offer = $this->get_variable_product_offer( array( array( '30', '' ), array( '100', '80' ) ) );

		$this->assertSame( 'AggregateOffer', $offer['@type'] );
		$this->assertSame( '30.00', $offer['lowPrice'] );
		$this->assertSame( '80.00', $offer['highPrice'] );
		$this->assertSame( 'https://schema.org/SalePrice', $offer['priceSpecification'][0]['priceType'] );
		$this->assertSame( '80.00', $offer['priceSpecification'][0]['price'] );
		$this->assertSame( '2037-05-31', $offer['priceSpecification'][0]['validThrough'] );
		$this->assertSame( '2037-05-31', $offer['priceValidUntil'] );
	}

	/**
	 * @testdox A variation on sale is used even when its regular and sale price are the same after tax and rounding.
	 */
	public function test_variable_product_aggregate_offer_with_sale_price_rounded_to_regular_price(): void {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'yes' );
		update_option( 'woocommerce_tax_display_shop', 'excl' );
		update_option( 'woocommerce_tax_round_at_subtotal', 'yes' );
		WC_Tax::_insert_tax_rate(
			array(
				'tax_rate'      => '20.0000',
				'tax_rate_name' => 'VAT',
			)
		);

		$offer = $this->get_variable_product_offer( array( array( '100.06', '100.05' ), array( '200', '120' ) ) );

		$this->assertSame( 'https://schema.org/SalePrice', $offer['priceSpecification'][0]['priceType'] );
		$this->assertSame( '83.38', $offer['priceSpecification'][0]['price'] );
	}

	/**
	 * @testdox Grouped product offer ignores child sale prices whose sale has not started.
	 */
	public function test_grouped_product_offer_ignores_scheduled_child_sale_price(): void {
		$product   = WC_Helper_Product::create_grouped_product();
		$children  = $product->get_children();
		$active    = wc_get_product( $children[0] );
		$scheduled = wc_get_product( $children[1] );
		$active->set_props(
			array(
				'regular_price' => '100',
				'sale_price'    => '70',
			)
		);
		$active->save();
		$scheduled->set_props(
			array(
				'regular_price'     => '100',
				'sale_price'        => '63.45',
				'date_on_sale_from' => strtotime( '+1 year' ),
			)
		);
		$scheduled->save();

		$this->structured_data->generate_product_data( wc_get_product( $product->get_id() ) );

		$prices = wp_list_pluck( $this->structured_data->get_data()[0]['offers'][0]['priceSpecification'], 'price' );
		$this->assertContains( '70.00', $prices );
		$this->assertNotContains( '63.45', $prices, 'A child sale that has not started must not be advertised.' );
	}

	/**
	 * @testdox valueAddedTaxIncluded is present in product structured data when taxes are enabled.
	 *
	 * @return void
	 */
	public function test_product_structured_data_includes_vat_when_taxes_enabled(): void {
		// Enable taxes.
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_tax_display_shop', 'incl' );

		// Create a simple product with a price.
		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( 10 );
		$product->save();

		// Generate structured data.
		$this->structured_data->generate_product_data( $product );
		$data = $this->structured_data->get_data();

		// Get the first structured data entry.
		$this->assertNotEmpty( $data );
		$product_data = $data[0];

		// Check that offers exist.
		$this->assertArrayHasKey( 'offers', $product_data );
		$this->assertNotEmpty( $product_data['offers'] );

		// Get the first offer.
		$offer = $product_data['offers'][0];

		// Check that priceSpecification exists and contains valueAddedTaxIncluded.
		$this->assertArrayHasKey( 'priceSpecification', $offer );
		$this->assertNotEmpty( $offer['priceSpecification'] );

		$price_spec = $offer['priceSpecification'][0];
		$this->assertArrayHasKey( 'valueAddedTaxIncluded', $price_spec );
		$this->assertTrue( $price_spec['valueAddedTaxIncluded'] );

		// Clean up.
		$product->delete( true );
	}

	/**
	 * @testdox valueAddedTaxIncluded is not present in product structured data when taxes are disabled.
	 *
	 * @return void
	 */
	public function test_product_structured_data_excludes_vat_when_taxes_disabled(): void {
		// Disable taxes.
		update_option( 'woocommerce_calc_taxes', 'no' );

		// Create a simple product with a price.
		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( 10 );
		$product->save();

		// Generate structured data.
		$this->structured_data->generate_product_data( $product );
		$data = $this->structured_data->get_data();

		// Get the first structured data entry.
		$this->assertNotEmpty( $data );
		$product_data = $data[0];

		// Check that offers exist.
		$this->assertArrayHasKey( 'offers', $product_data );
		$this->assertNotEmpty( $product_data['offers'] );

		// Get the first offer.
		$offer = $product_data['offers'][0];

		// Check that priceSpecification exists.
		$this->assertArrayHasKey( 'priceSpecification', $offer );
		$this->assertNotEmpty( $offer['priceSpecification'] );

		$price_spec = $offer['priceSpecification'][0];

		// valueAddedTaxIncluded should not be present when taxes are disabled.
		$this->assertArrayNotHasKey( 'valueAddedTaxIncluded', $price_spec );

		// Clean up.
		$product->delete( true );
	}

	/**
	 * @testdox valueAddedTaxIncluded is present in order structured data when taxes are enabled.
	 *
	 * @return void
	 */
	public function test_order_structured_data_includes_vat_when_taxes_enabled(): void {
		// Enable taxes with prices inclusive of tax.
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'yes' );

		// Create a simple product and order.
		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( 10 );
		$product->save();

		$order = WC_Helper_Order::create_order( 1, $product );
		$order->save();

		// Generate structured data.
		$this->structured_data->generate_order_data( $order );
		$data = $this->structured_data->get_data();

		// Get the first structured data entry (should be order).
		$this->assertNotEmpty( $data );
		$order_data = $data[0];

		// Check that priceSpecification exists and contains valueAddedTaxIncluded as a boolean.
		$this->assertArrayHasKey( 'priceSpecification', $order_data );
		$this->assertArrayHasKey( 'valueAddedTaxIncluded', $order_data['priceSpecification'] );
		$this->assertIsBool( $order_data['priceSpecification']['valueAddedTaxIncluded'] );
		$this->assertTrue( $order_data['priceSpecification']['valueAddedTaxIncluded'] );

		// Clean up.
		$order->delete( true );
		$product->delete( true );
	}

	/**
	 * @testdox valueAddedTaxIncluded is not present in order structured data when taxes are disabled.
	 *
	 * @return void
	 */
	public function test_order_structured_data_excludes_vat_when_taxes_disabled(): void {
		// Disable taxes.
		update_option( 'woocommerce_calc_taxes', 'no' );

		// Create a simple product and order.
		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( 10 );
		$product->save();

		$order = WC_Helper_Order::create_order( 1, $product );
		$order->save();

		// Generate structured data.
		$this->structured_data->generate_order_data( $order );
		$data = $this->structured_data->get_data();

		// Get the first structured data entry (should be order).
		$this->assertNotEmpty( $data );
		$order_data = $data[0];

		// Check that priceSpecification exists.
		$this->assertArrayHasKey( 'priceSpecification', $order_data );

		// valueAddedTaxIncluded should not be present when taxes are disabled.
		$this->assertArrayNotHasKey( 'valueAddedTaxIncluded', $order_data['priceSpecification'] );

		// Clean up.
		$order->delete( true );
		$product->delete( true );
	}

	/**
	 * @testdox A simple product's structured data links to checkout and respects the offer filter.
	 */
	public function test_simple_product_schema_checkout_link(): void {
		$product = WC_Helper_Product::create_simple_product();
		$this->structured_data->generate_product_data( $product );
		$markup = $this->structured_data->get_data()[0];
		$url    = $markup['offers'][0]['checkoutPageURLTemplate'];

		$this->assertSame( $url, $markup['potentialAction']['target']['urlTemplate'] );
		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$this->assertSame(
			array(
				'checkout-link' => '1',
				'products'      => $product->get_id() . ':1',
			),
			$query
		);

		add_filter(
			'woocommerce_structured_data_product_offer',
			static function ( $offer ) {
				unset( $offer['checkoutPageURLTemplate'] );
				return $offer;
			}
		);
		$sut = new WC_Structured_Data();
		$sut->generate_product_data( $product );
		$markup = $sut->get_data()[0];
		$this->assertArrayNotHasKey( 'checkoutPageURLTemplate', $markup['offers'][0] );
		$this->assertArrayNotHasKey( 'potentialAction', $markup );
	}

	/**
	 * @testdox Only a fixed variation gets a checkout link in structured data.
	 * @testWith ["", false]
	 *           ["Large", true]
	 *
	 * @param string $variation_size Variation size, or an empty string for any size.
	 * @param bool   $has_link       Whether a checkout link is expected.
	 */
	public function test_variation_schema_checkout_link( string $variation_size, bool $has_link ): void {
		$attribute = new WC_Product_Attribute();
		$attribute->set_name( 'Size' );
		$attribute->set_options( array( 'Large' ) );
		$attribute->set_variation( true );

		$product = new WC_Product_Variable();
		$product->set_name( 'Shirt' );
		$product->set_status( ProductStatus::PUBLISH );
		$product->set_attributes( array( $attribute ) );
		$product->save();

		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $product->get_id() );
		$variation->set_attributes( array( 'size' => $variation_size ) );
		$variation->set_regular_price( '20' );
		$variation->set_status( ProductStatus::PUBLISH );
		$variation->save();
		WC_Product_Variable::sync( $product->get_id() );
		$product = wc_get_product( $product->get_id() );

		$previous_get = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		try {
			$_GET = array( 'attribute_size' => 'Large' );
			$this->structured_data->generate_product_data( $product );
			$markup = $this->structured_data->get_data()[0];
			if ( ! $has_link ) {
				$this->assertArrayNotHasKey( 'checkoutPageURLTemplate', $markup['offers'][0] );
				$this->assertArrayNotHasKey( 'potentialAction', $markup );
				return;
			}
			$url = $markup['offers'][0]['checkoutPageURLTemplate'];
			$this->assertSame( $url, $markup['potentialAction']['target']['urlTemplate'] );
			wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
			$this->assertSame( $variation->get_id() . ':1', $query['products'] );
		} finally {
			$_GET = $previous_get;
		}
	}

	/**
	 * When a variable product page is requested for a single, fully-specified variation, the offer
	 * should describe that variation with a single Offer and exact price (no AggregateOffer range),
	 * and reference the parent product group.
	 *
	 * @return void
	 */
	public function test_variable_product_with_selected_variation_uses_single_offer(): void {
		update_option( 'timezone_string', 'UTC' );
		$product = WC_Helper_Product::create_variation_product();
		foreach ( $product->get_children() as $variation_id ) {
			$variation = wc_get_product( $variation_id );
			if ( 'DUMMY SKU VARIABLE HUGE RED 0' === $variation->get_sku() ) {
				$variation->set_sale_price( '12' );
				$variation->set_date_on_sale_from( strtotime( '2020-01-01 12:00:00 UTC' ) );
				$variation->set_date_on_sale_to( strtotime( '2037-06-01 12:00:00 UTC' ) );
				$variation->save();
				break;
			}
		}
		WC_Product_Variable::sync( $product->get_id() );
		$product = wc_get_product( $product->get_id() );

		// Uniquely identifies the "huge / red / 0" variation priced at 16.
		$_GET['attribute_pa_size']   = 'huge';
		$_GET['attribute_pa_colour'] = 'red';
		$_GET['attribute_pa_number'] = '0';

		try {
			$this->structured_data->generate_product_data( $product );
			$data  = $this->structured_data->get_data();
			$offer = $data[0]['offers'][0];

			$this->assertEquals( 'Offer', $offer['@type'] );
			$this->assertEquals( '12.00', $offer['price'] );
			$this->assertSame( '2020-01-01T12:00:00+00:00', $offer['validFrom'] );
			$this->assertSame( '2037-06-01T12:00:00+00:00', $offer['validThrough'] );
			$this->assertArrayNotHasKey( 'lowPrice', $offer );
			$this->assertArrayNotHasKey( 'highPrice', $offer );
			$this->assertEquals( get_woocommerce_currency(), $offer['priceCurrency'] );

			// The variation is grouped under the parent product (Google `item_group_id`).
			$this->assertEquals( $product->get_sku(), $data[0]['inProductGroupWithID'] );
			// The variation's own SKU is used.
			$this->assertEquals( 'DUMMY SKU VARIABLE HUGE RED 0', $data[0]['sku'] );
		} finally {
			unset( $_GET['attribute_pa_size'], $_GET['attribute_pa_colour'], $_GET['attribute_pa_number'] );
		}
	}

	/**
	 * A GTIN uniquely identifies a single trade item, so a selected variation without its own GTIN
	 * must not inherit the parent product's GTIN.
	 *
	 * @return void
	 */
	public function test_variable_product_selected_variation_does_not_inherit_parent_gtin(): void {
		$product = WC_Helper_Product::create_variation_product();
		$product->set_global_unique_id( '12345678' );
		$product->save();
		WC_Product_Variable::sync( $product->get_id() );
		$product = wc_get_product( $product->get_id() );

		// Uniquely identifies the "huge / red / 0" variation, which has no GTIN of its own.
		$_GET['attribute_pa_size']   = 'huge';
		$_GET['attribute_pa_colour'] = 'red';
		$_GET['attribute_pa_number'] = '0';

		try {
			$this->structured_data->generate_product_data( $product );
			$data = $this->structured_data->get_data();

			$this->assertEquals( 'Offer', $data[0]['offers'][0]['@type'] );
			$this->assertArrayNotHasKey( 'gtin', $data[0] );
		} finally {
			unset( $_GET['attribute_pa_size'], $_GET['attribute_pa_colour'], $_GET['attribute_pa_number'] );
		}
	}

	/**
	 * Without a fully-specified variation selection, the variable product keeps the AggregateOffer
	 * price range (no behavior change).
	 *
	 * @return void
	 */
	public function test_variable_product_without_full_selection_uses_aggregate_offer(): void {
		$product   = WC_Helper_Product::create_variation_product();
		$variation = wc_get_product( $product->get_children()[0] );
		$variation->set_sale_price( '8' );
		$variation->set_date_on_sale_from( strtotime( '-1 day' ) );
		$variation->set_date_on_sale_to( strtotime( '+1 day' ) );
		$variation->save();
		WC_Product_Variable::sync( $product->get_id() );
		$product = wc_get_product( $product->get_id() );

		// Only one of the three variation attributes is provided: ambiguous, so fall back to aggregate.
		$_GET['attribute_pa_size'] = 'huge';

		try {
			$this->structured_data->generate_product_data( $product );
			$data  = $this->structured_data->get_data();
			$offer = $data[0]['offers'][0];

			$this->assertEquals( 'AggregateOffer', $offer['@type'] );
			$this->assertArrayHasKey( 'lowPrice', $offer );
			$this->assertArrayHasKey( 'highPrice', $offer );
			$this->assertArrayNotHasKey( 'validFrom', $offer );
			$this->assertArrayNotHasKey( 'validThrough', $offer );
			$this->assertArrayNotHasKey( 'inProductGroupWithID', $data[0] );
		} finally {
			unset( $_GET['attribute_pa_size'] );
		}
	}

	/**
	 * When a fully-specified selection matches more than one variation (a concrete variation and an
	 * overlapping "Any" variation), the price is ambiguous, so the parent AggregateOffer is kept.
	 *
	 * @return void
	 */
	public function test_variable_product_with_ambiguous_selection_uses_aggregate_offer(): void {
		$product = WC_Helper_Product::create_variation_product();
		WC_Product_Variable::sync( $product->get_id() );
		$product = wc_get_product( $product->get_id() );

		// Matches both "huge / blue / 2" and "huge / blue / any number".
		$_GET['attribute_pa_size']   = 'huge';
		$_GET['attribute_pa_colour'] = 'blue';
		$_GET['attribute_pa_number'] = '2';

		try {
			$this->structured_data->generate_product_data( $product );
			$data  = $this->structured_data->get_data();
			$offer = $data[0]['offers'][0];

			$this->assertEquals( 'AggregateOffer', $offer['@type'] );
			$this->assertArrayNotHasKey( 'inProductGroupWithID', $data[0] );
		} finally {
			unset( $_GET['attribute_pa_size'], $_GET['attribute_pa_colour'], $_GET['attribute_pa_number'] );
		}
	}

	/**
	 * A private variation matching the same selection must not block the single Offer for the
	 * published variation, because `find_matching_product_variation()` only resolves published ones.
	 *
	 * @return void
	 */
	public function test_variable_product_ignores_private_variation_when_counting_matches(): void {
		$product = WC_Helper_Product::create_variation_product();

		// Private sibling with the same attributes as the published "huge / red / 0" variation.
		$private_variation = new WC_Product_Variation();
		$private_variation->set_parent_id( $product->get_id() );
		$private_variation->set_attributes(
			array(
				'pa_size'   => 'huge',
				'pa_colour' => 'red',
				'pa_number' => '0',
			)
		);
		$private_variation->set_regular_price( 99 );
		$private_variation->set_status( 'private' );
		$private_variation->save();

		WC_Product_Variable::sync( $product->get_id() );
		$product = wc_get_product( $product->get_id() );

		$_GET['attribute_pa_size']   = 'huge';
		$_GET['attribute_pa_colour'] = 'red';
		$_GET['attribute_pa_number'] = '0';

		try {
			$this->structured_data->generate_product_data( $product );
			$data  = $this->structured_data->get_data();
			$offer = $data[0]['offers'][0];

			// Still a single Offer at the published variation's price, not the private one's.
			$this->assertEquals( 'Offer', $offer['@type'] );
			$this->assertEquals( '16.00', $offer['price'] );
		} finally {
			unset( $_GET['attribute_pa_size'], $_GET['attribute_pa_colour'], $_GET['attribute_pa_number'] );
		}
	}

	/**
	 * @testdox A selected public return-policy page emits only a link, not inferred policy facts.
	 */
	public function test_online_store_links_to_selected_public_return_policy_page(): void {
		$page_id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
			)
		);
		update_option( 'woocommerce_refund_returns_page_id', $page_id );
		$this->go_to( get_permalink( $page_id ) );

		$this->assertSame( 9, has_action( 'wp_footer', array( $this->structured_data, 'generate_online_store_data' ) ), 'Policy data must be generated before the footer output at priority 10.' );
		$this->assertSame( array(), $this->structured_data->get_structured_data( array( 'onlinestore' ) ), 'Policy data should not be generated before the footer (including in emails).' );
		$this->structured_data->generate_online_store_data();
		$this->assertSame(
			array(
				'@context'                => 'https://schema.org/',
				'@type'                   => 'OnlineStore',
				'name'                    => get_bloginfo( 'name' ),
				'url'                     => home_url(),
				'hasMerchantReturnPolicy' => array(
					'@type'              => 'MerchantReturnPolicy',
					'merchantReturnLink' => get_permalink( $page_id ),
				),
			),
			$this->structured_data->get_structured_data( array( 'onlinestore' ) ),
			'The policy page should expose a link-only OnlineStore node.'
		);

		ob_start();
		$this->structured_data->output_structured_data();
		$output = ob_get_clean();
		$this->assertStringContainsString( '"merchantReturnLink":"' . get_permalink( $page_id ) . '"', $output, 'The footer should output the policy link.' );

		remove_all_actions( 'woocommerce_email_order_details' );
		add_action( 'woocommerce_email_order_details', array( $this->structured_data, 'output_email_structured_data' ), 30, 3 );
		ob_start();
		do_action( 'woocommerce_email_order_details', null, false, false );
		$email = ob_get_clean();
		$this->assertStringNotContainsString( 'OnlineStore', $email, 'The policy node must not appear in an order email, even after the footer.' );
	}

	/**
	 * @testdox Product pages output the store return-policy link only while the selected page is public.
	 */
	public function test_product_page_outputs_online_store_return_policy(): void {
		$product = WC_Helper_Product::create_simple_product();
		$page_id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
			)
		);
		update_option( 'woocommerce_refund_returns_page_id', $page_id );
		$this->go_to( get_permalink( $product->get_id() ) );

		$filtered_page = null;
		add_filter(
			'woocommerce_structured_data_online_store',
			static function ( $markup, $page ) use ( &$filtered_page ) {
				$filtered_page  = $page;
				$markup['name'] = 'Filtered store';
				return $markup;
			},
			10,
			2
		);
		$this->structured_data->generate_product_data( $product );
		$this->structured_data->generate_online_store_data();
		ob_start();
		$this->structured_data->output_structured_data();
		$output = ob_get_clean();
		$this->assertStringContainsString( '"@type":"Product"', $output );
		$this->assertStringContainsString( '"@type":"OnlineStore"', $output );
		$this->assertStringContainsString( '"merchantReturnLink":"' . get_permalink( $page_id ) . '"', $output );
		$this->assertStringContainsString( '"name":"Filtered store"', $output );
		$this->assertSame( $page_id, $filtered_page->ID );

		remove_all_actions( 'woocommerce_email_order_details' );
		add_action( 'woocommerce_email_order_details', array( $this->structured_data, 'output_email_structured_data' ), 30, 3 );
		ob_start();
		do_action( 'woocommerce_email_order_details', null, false, false );
		$this->assertStringNotContainsString( 'OnlineStore', ob_get_clean(), 'Order emails must not include the store node.' );

		foreach ( array( 'draft', 'private', 'trash' ) as $status ) {
			wp_update_post(
				array(
					'ID'          => $page_id,
					'post_status' => $status,
				)
			);
			$structured_data = new WC_Structured_Data();
			$structured_data->generate_online_store_data();
			$this->assertSame( array(), $structured_data->get_data(), "{$status} pages must not be advertised." );
		}

		wp_update_post(
			array(
				'ID'            => $page_id,
				'post_status'   => 'publish',
				'post_password' => 'secret',
			)
		);
		$structured_data = new WC_Structured_Data();
		$structured_data->generate_online_store_data();
		$this->assertSame( array(), $structured_data->get_data(), 'Password-protected pages must not be advertised.' );

		wp_update_post(
			array(
				'ID'            => $page_id,
				'post_password' => '',
			)
		);
		$invalid_url = static function () {
			return 'javascript:alert(1)';
		};
		add_filter( 'woocommerce_get_refund_returns_page_permalink', $invalid_url );
		$structured_data = new WC_Structured_Data();
		$structured_data->generate_online_store_data();
		$this->assertSame( array(), $structured_data->get_data(), 'Invalid policy URLs must not be advertised.' );
		remove_filter( 'woocommerce_get_refund_returns_page_permalink', $invalid_url );

		wp_delete_post( $page_id, true );
		$structured_data = new WC_Structured_Data();
		$structured_data->generate_online_store_data();
		$this->assertSame( array(), $structured_data->get_data(), 'Deleted pages must not be advertised.' );
	}

	/**
	 * @testdox No return-policy data is generated on another page or for an unpublished, private, or password-protected page.
	 */
	public function test_online_store_requires_a_public_selected_page(): void {
		$page_id  = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
			)
		);
		$other_id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
			)
		);
		update_option( 'woocommerce_refund_returns_page_id', $page_id );
		$this->go_to( get_permalink( $other_id ) );
		$this->structured_data->generate_online_store_data();
		$this->assertSame( array(), $this->structured_data->get_data(), 'Other pages must not advertise the policy.' );

		$this->go_to( get_permalink( $page_id ) );
		foreach ( array( 'draft', 'private' ) as $status ) {
			wp_update_post(
				array(
					'ID'          => $page_id,
					'post_status' => $status,
				)
			);
			$this->structured_data->generate_online_store_data();
			$this->assertSame( array(), $this->structured_data->get_data(), "{$status} pages must not be advertised." );
		}

		wp_update_post(
			array(
				'ID'            => $page_id,
				'post_status'   => 'publish',
				'post_password' => 'secret',
			)
		);
		$this->structured_data->generate_online_store_data();
		$this->assertSame( array(), $this->structured_data->get_data(), 'Password-protected pages must not be advertised.' );
	}

	/**
	 * @testdox Invalid permalink filters cannot advertise a missing or unsafe URL.
	 */
	public function test_online_store_rejects_invalid_permalink(): void {
		$page_id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
			)
		);
		update_option( 'woocommerce_refund_returns_page_id', $page_id );
		add_filter(
			'woocommerce_get_refund_returns_page_permalink',
			static function () {
				return 'javascript:alert(1)';
			}
		);
		$this->go_to( get_permalink( $page_id ) );

		$this->structured_data->generate_online_store_data();
		$this->assertSame( array(), $this->structured_data->get_data(), 'Invalid URL must not produce policy markup.' );
	}
}
