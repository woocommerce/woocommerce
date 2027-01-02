<?php

use Automattic\WooCommerce\Enums\ProductStatus;
use Automattic\WooCommerce\Internal\CostOfGoodsSold\CogsAwareUnitTestSuiteTrait;
use Automattic\WooCommerce\Internal\ProductDownloads\ApprovedDirectories\Register as Download_Directories;

// phpcs:disable Squiz.Classes.ClassFileName.NoMatch, Squiz.Classes.ValidClassName.NotCamelCaps -- Backward compatibility.
/**
 * Tests relating to the WC_Abstract_Product class.
 */
class WC_Abstract_Product_Test extends WC_Unit_Test_Case {
	use CogsAwareUnitTestSuiteTrait;

	/**
	 * Runs after each test.
	 */
	public function tearDown(): void {
		parent::tearDown();
		self::disable_direct_product_attribute_lookup_updates();
	}

	/**
	 * @var int
	 */
	private $admin_user;

	/**
	 * @var Download_Directories $download_directories
	 */
	private $download_directories;

	/**
	 * @var WC_Product_Simple
	 */
	private $product;

	/**
	 * @var int
	 */
	private $shop_manager_user;

	/**
	 * Setup items we need repeatedly across tests in this class.
	 */
	public function set_up() {
		parent::set_up();

		self::enable_direct_product_attribute_lookup_updates();
		$this->admin_user           = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->shop_manager_user    = self::factory()->user->create( array( 'role' => 'shop_manager' ) );
		$this->download_directories = wc_get_container()->get( Download_Directories::class );

		// Start from exactly these two enabled rules. Deleting and adding rules also clears the
		// valid-path cache Register keeps for the whole process, which the rollback leaves behind:
		// a test that disables a rule would otherwise make later tests reject this product's files.
		$this->download_directories->set_mode( Download_Directories::MODE_ENABLED );
		$this->download_directories->delete_all();
		$this->download_directories->add_approved_directory( 'https://always.trusted/' );
		$this->download_directories->add_approved_directory( 'https://new.supplier/' );

		$this->product = WC_Helper_Product::create_downloadable_product(
			array(
				array(
					'name' => 'Book 1',
					'file' => 'https://always.trusted/123.pdf',
				),
				array(
					'name' => 'Book 2',
					'file' => 'https://new.supplier/456.pdf',
				),
			)
		);
	}

	/**
	 * @testdox get_image() hands WordPress an integer attachment ID even when the product was loaded from the database.
	 */
	public function test_get_image_passes_an_integer_attachment_id_to_wordpress() {
		$image_id = self::factory()->post->create( array( 'post_type' => 'attachment' ) );
		$product  = WC_Helper_Product::create_simple_product( false );
		$product->set_image_id( $image_id );
		$product = wc_get_product( $product->save() );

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

		$product->get_image( 'woocommerce_thumbnail', array(), false );

		$this->assertSame( $image_id, $received_id, 'The attachment ID passed to WordPress should be an integer.' );
	}

	/**
	 * @testdox Saving a product with an integer zero image ID leaves no stored thumbnail meta.
	 */
	public function test_saving_without_an_image_leaves_no_thumbnail_meta() {
		$image_id = self::factory()->post->create( array( 'post_type' => 'attachment' ) );
		$product  = WC_Helper_Product::create_simple_product( false );
		$product->set_image_id( $image_id );
		$product_id = $product->save();

		$this->assertSame( (string) $image_id, get_post_meta( $product_id, '_thumbnail_id', true ), 'A product with an image should store the attachment ID.' );

		$product->set_image_id( 0 );
		$product->save();

		$this->assertFalse( metadata_exists( 'post', $product_id, '_thumbnail_id' ), 'Clearing the image with integer zero should remove the thumbnail meta row, not store "0".' );
	}

	/**
	 * @testdox Ensure that individual Downloadable Products follow the rules regarding Approved Download Directories.
	 */
	public function test_fetching_of_approved_downloads() {
		$this->assertCount(
			2,
			wc_get_product( $this->product->get_id() )->get_downloads(),
			'If we load the downloadable product and all of its downloads are stored in trusted directories, we expect to fetch all of them.'
		);

		$this->download_directories->disable_by_id( $this->download_directories->get_by_url( 'https://new.supplier/' )->get_id() );

		// Approved Download Directory rule changes don't invalidate the product object cache, so
		// flush to force a fresh read that reflects the updated rules.
		wp_cache_flush();

		$product_downloads = wc_get_product( $this->product->get_id() )->get_downloads();

		$this->assertCount(
			2,
			$product_downloads,
			'If a trusted download directory rule is disabled, we still expect it to be fetched.'
		);

		$this->assertFalse(
			next( $product_downloads )->get_enabled(),
			'If a trusted download directory rule is disabled, corresponding product downloads will also be marked as disabled.'
		);

		$this->download_directories->set_mode( Download_Directories::MODE_DISABLED );
		wp_cache_flush();

		$this->assertCount(
			2,
			wc_get_product( $this->product->get_id() )->get_downloads(),
			'Disabling the Approved Download Directories system entirely does not impact our ability to fetch product downloads.'
		);
	}

	/**
	 * @testdox Confirm admin-level users can update product downloads, even if the new path is initially unapproved.
	 */
	public function test_updating_of_product_downloads_by_admin_user() {
		// Only super admins can add new download directories on multisite.
		wp_set_current_user( self::create_super_admin() );
		$downloads   = $this->product->get_downloads();
		$downloads[] = array(
			'id'   => '',
			'file' => 'https://not.yet.added/file.pdf',
			'name' => 'A file',
		);

		$this->product->set_downloads( $downloads );
		$this->product->save();
		$this->assertCount(
			3,
			$this->product->get_downloads(),
			'Administrators can add new downloadable files and a matching download directory rule will automatically be generated if necessary.'
		);
	}

	/**
	 * @testdox Confirm that attempts (by a shop manager) to add an invalid downloadable file to a product are rejected.
	 */
	public function test_addition_of_invalid_product_downloads_by_shop_manager() {
		wp_set_current_user( $this->shop_manager_user );
		$downloads   = $this->product->get_downloads();
		$downloads[] = array(
			'id'   => '',
			'file' => 'https://also.not.yet.added/file.pdf',
			'name' => 'Another file',
		);

		$this->expectException( WC_Data_Exception::class );
		$this->product->set_downloads( $downloads );
		$this->product->save();
	}

	/**
	 * @testdox Confirm that attempts (by a shop manager) to update a downloadable file to an invalid path are rejected.
	 */
	public function test_invalid_update_of_product_downloads_by_shop_manager() {
		$downloads                       = $this->product->get_downloads();
		$existing_file_key               = key( $downloads );
		$downloads[ $existing_file_key ] = array(
			'id'   => $existing_file_key,
			'file' => 'https://another.bad.location/file.pdf',
			'name' => 'Yet another file',
		);

		$this->expectException( WC_Data_Exception::class );
		$this->product->set_downloads( $downloads );
		$this->product->save();
	}

	/**
	 * @testdox Confirm that attempts (by a shop manager) to update a downloadable file to a different but valid path work as expected.
	 */
	public function test_valid_update_of_product_downloads_by_shop_manager() {
		$downloads                       = $this->product->get_downloads();
		$existing_file_key               = key( $downloads );
		$downloads[ $existing_file_key ] = array(
			'id'   => $existing_file_key,
			'file' => 'https://always.trusted/why-we-test-code.pdf',
			'name' => 'And one more file',
		);

		$this->product->set_downloads( $downloads );
		$this->product->save();

		$this->assertCount(
			3,
			$this->product->get_downloads(),
			'If a shop manager attempts to change an existing downloadable file to a valid path (that is covered by an approved directory rule) that is okay.'
		);
	}

	/**
	 * @testDox By default, product is not on sale.
	 */
	public function test_on_sale() {
		$product = WC_Helper_Product::create_simple_product();
		$this->assertFalse( $product->is_on_sale() );
		$this->assertEquals( $product->get_regular_price(), $product->get_price() );
	}

	/**
	 * @testDox Product is on sale when sale price is set and less than regular price, even without a sale schedule.
	 */
	public function test_on_sale_sale_price_is_set() {
		$product = WC_Helper_Product::create_simple_product( true, array( 'sale_price' => 5 ) );
		$this->assertTrue( $product->is_on_sale() );
		$this->assertEquals( 5, $product->get_price() );
	}

	/**
	 * @testDox Product is on sale when schedule is set and current date is within schedule.
	 */
	public function test_on_sale_scheduled() {
		$product = WC_Helper_Product::create_simple_product( true, array( 'sale_price' => 5 ) );
		$product->set_date_on_sale_from( gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) );
		$product->set_date_on_sale_to( gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) );
		$product->save();

		$this->assertTrue( $product->is_on_sale() );
		$this->assertEquals( 5, $product->get_price() );
	}

	/**
	 * @testDox Product is not on sale when past schedule is set.
	 */
	public function test_on_sale_past_schedule() {
		$product = WC_Helper_Product::create_simple_product( true, array( 'sale_price' => 5 ) );
		$product->set_date_on_sale_from( gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS * 2 ) );
		$product->set_date_on_sale_to( gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) );
		$product->save();

		$this->assertFalse( $product->is_on_sale() );
		$this->assertEquals( $product->get_regular_price(), $product->get_price() );
	}

	/**
	 * @testDox Product is not on sale when future schedule is set.
	 */
	public function test_on_sale_future_schedule() {
		$product = WC_Helper_Product::create_simple_product( true, array( 'sale_price' => 5 ) );
		$product->set_date_on_sale_from( gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) );
		$product->set_date_on_sale_to( gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS * 2 ) );
		$product->save();

		$this->assertFalse( $product->is_on_sale() );
		$this->assertEquals( $product->get_regular_price(), $product->get_price() );
	}

	/**
	 * @testdox The Cost of Goods Sold value can be set and retrieved when the COGS feature is enabled.
	 */
	public function test_cogs_value_with_feature_enabled() {
		$this->enable_cogs_feature();

		$product = WC_Helper_Product::create_simple_product();

		$this->assertEquals( 0, $product->get_cogs_value() );
		$this->assertEquals( 0, $product->get_cogs_effective_value() );
		$this->assertEquals( 0, $product->get_cogs_total_value() );

		$product->set_cogs_value( 12.34 );

		$this->assertEquals( 12.34, $product->get_cogs_value() );
		$this->assertEquals( 12.34, $product->get_cogs_effective_value() );
		$this->assertEquals( 12.34, $product->get_cogs_total_value() );
	}

	/**
	 * @testdox The Cost of Goods Sold value can't be set and retrieved when the COGS feature is disabled.
	 */
	public function test_cogs_value_with_cogs_disabled() {
		$error_message = '';
		$count         = 0;

		$this->register_legacy_proxy_function_mocks(
			array(
				'wc_doing_it_wrong' => function ( $function_name, $message ) use ( &$error_message, &$count ) {
					$error_message = $message;
					$count++;},
			)
		);

		$product = WC_Helper_Product::create_simple_product();

		$this->assertEquals( 0, $product->get_cogs_value() );
		$this->assertMatchesRegularExpression( '/The Cost of Goods sold feature is disabled, thus the method called will do nothing and will return dummy data/', $error_message );

		$this->assertEquals( 0, $product->get_cogs_effective_value() );
		$this->assertEquals( 0, $product->get_cogs_total_value() );

		$product->set_cogs_value( 12.34 );

		$this->assertEquals( 0, $product->get_cogs_value() );
		$this->assertEquals( 0, $product->get_cogs_effective_value() );
		$this->assertEquals( 0, $product->get_cogs_total_value() );

		$this->assertEquals( 7, $count );
	}

	/**
	 * @testdox The Cost of Goods Sold value for a product is null by default.
	 */
	public function test_cogs_value_defaults_to_null() {
		$this->enable_cogs_feature();

		$product = new WC_Product_Simple();
		$this->assertNull( $product->get_cogs_value() );
	}

	/**
	 * @testdox The total Cost of Goods Sold value van be modified using the woocommerce_get_cogs_total_value filter.
	 */
	public function test_cogs_total_value_can_be_altered_via_filter() {
		$this->enable_cogs_feature();

		$product = WC_Helper_Product::create_simple_product();
		$product->set_cogs_value( 12.34 );

		add_filter( 'woocommerce_get_product_cogs_total_value', fn( $value, $product ) => $value + $product->get_id(), 10, 2 );

		$this->assertEquals( 12.34 + $product->get_id(), $product->get_cogs_total_value() );
	}

	/**
	 * @testdox The Cost of Goods Sold value for a product can be set to zero, but it will be actually set to null.
	 */
	public function test_cogs_can_be_set_to_zero_but_reads_back_as_null() {
		$this->enable_cogs_feature();

		$product = WC_Helper_Product::create_simple_product();
		$product->set_cogs_value( 0 );

		$this->assertNull( $product->get_cogs_value() );
	}

	/**
	 * @testdox The "zero Cost of Goods Sold value is converted to null" behavior can be modified in derived classes.
	 */
	public function test_adjust_cogs_value_before_set() {
		$this->enable_cogs_feature();

		// phpcs:disable Squiz.Commenting
		$product = new class() extends WC_Product {
			protected function adjust_cogs_value_before_set( ?float $value ): ?float {
				return $value * 10;
			}
		};
		// phpcs:enable Squiz.Commenting

		$product->set_cogs_value( 12.34 );
		$this->assertEquals( 123.4, $product->get_cogs_value() );
	}

	/**
	 * @testdox validate_props() keeps a product in stock when stock quantity is a positive float below 1 and the woocommerce_stock_amount filter is set to floatval.
	 *
	 * See https://github.com/woocommerce/woocommerce/issues/41676 for more details.
	 */
	public function test_validate_props_preserves_in_stock_for_float_stock_quantity() {
		remove_filter( 'woocommerce_stock_amount', 'intval' );
		add_filter( 'woocommerce_stock_amount', 'floatval' );

		$product = new WC_Product_Simple();
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 0.5 );
		$product->set_stock_status( 'instock' );

		$product->validate_props();

		$this->assertSame( 0.5, $product->get_stock_quantity() );
		$this->assertSame( 'instock', $product->get_stock_status() );

		remove_filter( 'woocommerce_stock_amount', 'floatval' );
		add_filter( 'woocommerce_stock_amount', 'intval' );
	}

	/**
	 * @testdox validate_props() compares fractional stock against a non-default woocommerce_notify_no_stock_amount threshold using a float comparison.
	 *
	 * See https://github.com/woocommerce/woocommerce/issues/41676 for more details.
	 */
	public function test_validate_props_respects_non_default_no_stock_threshold_for_float_stock_quantity() {
		update_option( 'woocommerce_notify_no_stock_amount', 5 );
		remove_filter( 'woocommerce_stock_amount', 'intval' );
		add_filter( 'woocommerce_stock_amount', 'floatval' );

		$above_threshold = new WC_Product_Simple();
		$above_threshold->set_manage_stock( true );
		$above_threshold->set_stock_quantity( 5.5 );
		$above_threshold->set_stock_status( 'instock' );

		$above_threshold->validate_props();

		$this->assertSame( 5.5, $above_threshold->get_stock_quantity() );
		$this->assertSame( 'instock', $above_threshold->get_stock_status(), 'A fractional stock quantity above the threshold should stay in stock.' );

		$at_threshold = new WC_Product_Simple();
		$at_threshold->set_manage_stock( true );
		$at_threshold->set_stock_quantity( 4.5 );
		$at_threshold->set_stock_status( 'instock' );

		$at_threshold->validate_props();

		$this->assertSame( 4.5, $at_threshold->get_stock_quantity() );
		$this->assertSame( 'outofstock', $at_threshold->get_stock_status(), 'A fractional stock quantity below the threshold should flip to out of stock.' );

		remove_filter( 'woocommerce_stock_amount', 'floatval' );
		add_filter( 'woocommerce_stock_amount', 'intval' );
	}

	/**
	 * @testdox validate_props() treats a negative woocommerce_notify_no_stock_amount threshold by its magnitude (absolute value), matching the pre-#37855 absint() behaviour.
	 *
	 * Without the abs() wrap, a negative threshold would let every positive stock value compare as "above threshold"
	 * and stay in stock. With abs(), the threshold is compared by magnitude, so -5 behaves like 5.
	 */
	public function test_validate_props_treats_negative_no_stock_threshold_by_magnitude() {
		update_option( 'woocommerce_notify_no_stock_amount', -5 );
		remove_filter( 'woocommerce_stock_amount', 'intval' );
		add_filter( 'woocommerce_stock_amount', 'floatval' );

		$below_magnitude = new WC_Product_Simple();
		$below_magnitude->set_manage_stock( true );
		$below_magnitude->set_stock_quantity( 3.5 );
		$below_magnitude->set_stock_status( 'instock' );

		$below_magnitude->validate_props();

		$this->assertSame( 3.5, $below_magnitude->get_stock_quantity() );
		$this->assertSame( 'outofstock', $below_magnitude->get_stock_status(), 'A stock quantity below the threshold magnitude (3.5 vs abs(-5)=5) should flip to out of stock.' );

		$above_magnitude = new WC_Product_Simple();
		$above_magnitude->set_manage_stock( true );
		$above_magnitude->set_stock_quantity( 5.5 );
		$above_magnitude->set_stock_status( 'instock' );

		$above_magnitude->validate_props();

		$this->assertSame( 5.5, $above_magnitude->get_stock_quantity() );
		$this->assertSame( 'instock', $above_magnitude->get_stock_status(), 'A stock quantity above the threshold magnitude (5.5 vs abs(-5)=5) should stay in stock.' );

		remove_filter( 'woocommerce_stock_amount', 'floatval' );
		add_filter( 'woocommerce_stock_amount', 'intval' );
	}

	/**
	 * @testdox validate_props() marks a product as out of stock when the stock quantity drops to zero.
	 */
	public function test_validate_props_marks_zero_stock_as_out_of_stock() {
		$product = new WC_Product_Simple();
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 0 );
		$product->set_stock_status( 'instock' );

		$product->validate_props();

		$this->assertSame( 'outofstock', $product->get_stock_status() );
	}

	/**
	 * @testdox A published product is viewable by anyone, with or without capability checks.
	 */
	public function test_is_viewable_published_product() {
		$product = WC_Helper_Product::create_simple_product();

		wp_set_current_user( 0 );
		$this->assertTrue( $product->is_viewable(), 'Published products are viewable when logged out.' );
		$this->assertTrue( $product->is_publicly_viewable(), 'Published products are publicly viewable.' );

		wp_set_current_user( $this->admin_user );
		$this->assertTrue( $product->is_viewable(), 'Published products are viewable by admins.' );
	}

	/**
	 * @testdox A non-published product is hidden from the public but viewable by users who can edit it, unless capability checks are disabled.
	 * @testWith ["draft"]
	 *           ["pending"]
	 *           ["private"]
	 * @param string $status A non-published product status.
	 */
	public function test_is_viewable_non_published_product( $status ) {
		$customer = self::factory()->user->create( array( 'role' => 'customer' ) );
		$product  = WC_Helper_Product::create_simple_product();
		$product->set_status( $status );
		$product->save();

		wp_set_current_user( 0 );
		$this->assertFalse( $product->is_viewable(), "A $status product is not viewable when logged out." );

		wp_set_current_user( $customer );
		$this->assertFalse( $product->is_viewable(), "A $status product is not viewable by customers." );

		wp_set_current_user( $this->shop_manager_user );
		$this->assertTrue( $product->is_viewable(), "A $status product is viewable by shop managers." );

		wp_set_current_user( $this->admin_user );
		$this->assertTrue( $product->is_viewable(), "A $status product is viewable by admins." );
		$this->assertFalse( $product->is_publicly_viewable(), "A $status product is never publicly viewable, even for admins." );
	}

	/**
	 * @testdox A missing or non-product parent doesn't affect visibility, but an unpublished product parent hides the product from the public.
	 * @testWith ["missing", true]
	 *           ["draft_page", true]
	 *           ["draft_product", false]
	 *           ["published_product", true]
	 * @param string $parent_kind        Kind of post the parent ID points at.
	 * @param bool   $visible_logged_out Whether the product should be visible to a logged-out user.
	 */
	public function test_is_viewable_with_parent( $parent_kind, $visible_logged_out ) {
		switch ( $parent_kind ) {
			case 'missing':
				$parent_id = 987654321;
				break;
			case 'draft_page':
				$parent_id = self::factory()->post->create(
					array(
						'post_type'   => 'page',
						'post_status' => 'draft',
					)
				);
				break;
			case 'draft_product':
			case 'published_product':
				$parent = WC_Helper_Product::create_simple_product();
				$parent->set_status( 'draft_product' === $parent_kind ? ProductStatus::DRAFT : ProductStatus::PUBLISH );
				$parent->save();
				$parent_id = $parent->get_id();
				break;
			default:
				$this->fail( "Unhandled parent kind: $parent_kind." );
		}

		$product = WC_Helper_Product::create_simple_product();
		$product->set_parent_id( $parent_id );
		$product->save();

		wp_set_current_user( 0 );
		$this->assertSame( $visible_logged_out, $product->is_viewable(), "A product with a $parent_kind parent has unexpected is_viewable() when logged out." );
		$this->assertSame( $visible_logged_out, $product->is_publicly_viewable(), "A product with a $parent_kind parent has unexpected is_publicly_viewable()." );
		$this->assertSame( $visible_logged_out, $product->is_visible(), "A product with a $parent_kind parent has unexpected is_visible() when logged out." );
		$this->assertSame( $visible_logged_out, $product->is_purchasable(), "A product with a $parent_kind parent has unexpected is_purchasable() when logged out." );

		wp_set_current_user( $this->admin_user );
		$this->assertTrue( $product->is_viewable(), "A product with a $parent_kind parent is viewable by admins." );
	}

	/**
	 * @testdox Should persist normalized customs values as internal product data and remove cleared metadata.
	 * @testWith ["customs_commodity_code", "01.02-03", "010203"]
	 *           ["customs_country_of_origin", " ro ", "RO"]
	 *           ["customs_description", " Cotton  shirt ", "Cotton shirt"]
	 * @param string $field Property name.
	 * @param string $input Input value.
	 * @param string $expected Stored value.
	 */
	public function test_customs_properties_persist_and_clear( string $field, string $input, string $expected ): void {
		$sut = new WC_Product_Simple();
		$this->assertNull( $sut->{"get_$field"}(), 'New products should not have customs data.' );
		$sut->{"set_$field"}( $input );
		$product_id = $sut->save();
		$sut        = new WC_Product_Simple( $product_id );

		$this->assertSame( $expected, $sut->{"get_$field"}( 'edit' ), 'Customs data should round-trip through the product data store.' );
		$this->assertSame( $expected, get_post_meta( $product_id, '_' . $field, true ), 'The underscore-prefixed metadata should contain the normalized value.' );
		$this->assertNotContains( '_' . $field, wp_list_pluck( $sut->get_meta_data(), 'key' ), 'Customs fields should be internal metadata.' );

		$sut->{"set_$field"}( null );
		$sut->save();
		$sut = new WC_Product_Simple( $product_id );

		$this->assertNull( $sut->{"get_$field"}( 'edit' ), 'Cleared customs properties should reload as null.' );
		$this->assertFalse( metadata_exists( 'post', $product_id, '_' . $field ), 'Clearing customs data should remove its metadata row.' );
	}

	/**
	 * @testdox Should preserve a product value when a customs setter receives invalid data.
	 * @testWith ["customs_country_of_origin", "RO", "ZZ"]
	 *           ["customs_description", "Cotton shirt", "Size<M shirt"]
	 * @param string $field Property name.
	 * @param string $valid Original value.
	 * @param string $invalid Invalid value.
	 */
	public function test_customs_setters_reject_invalid_updates( string $field, string $valid, string $invalid ): void {
		$sut = new WC_Product_Simple();
		$sut->{"set_$field"}( $valid );

		try {
			$sut->{"set_$field"}( $invalid );
			$this->fail( 'An invalid update should throw a data exception.' );
		} catch ( WC_Data_Exception $exception ) {
			$this->assertSame( $valid, $sut->{"get_$field"}( 'edit' ), 'Validation should happen before changing the product.' );
		}
	}

	/**
	 * @testdox Should load invalid stored customs metadata as-is.
	 */
	public function test_customs_invalid_stored_values_are_read_without_validation(): void {
		$description = str_repeat( 'a', 40 );
		$product_id  = ( new WC_Product_Simple() )->save();
		update_post_meta( $product_id, '_customs_country_of_origin', 'ZZ' );
		update_post_meta( $product_id, '_customs_description', $description );

		$sut = new WC_Product_Simple( $product_id );

		$this->assertSame( 'ZZ', $sut->get_customs_country_of_origin( 'edit' ), 'An invalid stored country should be read without throwing.' );
		$this->assertSame( $description, $sut->get_customs_description( 'edit' ), 'An over-long stored description should be read without throwing.' );
	}

	/**
	 * @testdox Shows a price without tax as the cart line splits it, wherever it's shown.
	 */
	public function test_prices_without_tax_match_the_cart_line(): void {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'yes' );
		update_option( 'woocommerce_tax_display_shop', 'excl' );
		update_option( 'woocommerce_tax_display_cart', 'excl' );
		WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => '',
				'tax_rate'          => '20.0000',
				'tax_rate_name'     => 'VAT',
				'tax_rate_priority' => '1',
				'tax_rate_order'    => '1',
				'tax_rate_class'    => '',
			)
		);
		// The cart splits 1.41 at 20% VAT into 1.17 + 0.24 (0.235 rounded half up).
		$product = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => '1.41' ) );
		$on_sale = WC_Helper_Product::create_simple_product(
			true,
			array(
				'regular_price' => '1.50',
				'sale_price'    => '1.41',
			)
		);

		$price_html = $product->get_price_html();
		$sale_html  = $on_sale->get_price_html();
		$cart_price = WC()->cart->get_product_price( $product );
		$cart_row   = WC()->cart->get_product_subtotal( $product, 1 );
		update_option( 'woocommerce_price_display_suffix', '{price_excluding_tax}' );
		$suffix = $product->get_price_suffix();

		update_option( 'woocommerce_price_display_suffix', '' );
		update_option( 'woocommerce_calc_taxes', 'no' );
		update_option( 'woocommerce_prices_include_tax', 'no' );

		$this->assertSame( wc_price( 1.17 ), $price_html, 'Product page price' );
		$this->assertSame( wc_format_sale_price( 1.25, 1.17 ), $sale_html, 'Product page sale price' );
		$this->assertSame( wc_price( 1.17 ), $cart_price, 'Cart unit price' );
		$this->assertSame( wc_price( 1.17 ), $cart_row, 'Cart row total for 1' );
		$this->assertSame( ' <small class="woocommerce-price-suffix">' . wc_price( 1.17 ) . '</small>', $suffix, 'Price suffix' );
	}

	/**
	 * @testdox Deleting a product that was never saved returns false.
	 */
	public function test_delete_returns_false_for_unsaved_product(): void {
		$product = new WC_Product_Simple();

		$this->assertFalse( $product->delete(), 'Trashing an unsaved product should report failure.' );
		$this->assertFalse( $product->delete( true ), 'Permanently deleting an unsaved product should report failure.' );
	}

	/**
	 * @testdox Permanently deleting a product through the object that trashed it returns false and leaves the product in the trash.
	 */
	public function test_force_delete_after_trash_returns_false(): void {
		$product = WC_Helper_Product::create_simple_product();
		$id      = $product->get_id();

		$this->assertTrue( $product->delete(), 'Trashing should succeed.' );
		$this->assertSame( 0, $product->get_id(), 'Trashing should clear the object ID.' );

		$this->assertFalse( $product->delete( true ), 'Deleting through an object without an ID should report failure.' );
		$this->assertSame( ProductStatus::TRASH, get_post_status( $id ), 'The product should stay in the trash.' );
	}

	/**
	 * @testdox A trashed product can be permanently deleted after loading it again.
	 */
	public function test_force_delete_after_trash_with_reloaded_product(): void {
		$product = WC_Helper_Product::create_simple_product();
		$id      = $product->get_id();
		$product->delete();

		$this->assertTrue( wc_get_product( $id )->delete( true ), 'Permanently deleting the reloaded product should succeed.' );
		$this->assertNull( get_post( $id ), 'The product should no longer exist.' );
	}
}
