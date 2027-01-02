<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Abilities\Domain;

use Automattic\WooCommerce\Abilities\ExtensibleAbilities;
use Automattic\WooCommerce\Enums\ProductTaxStatus;
use Automattic\WooCommerce\Internal\Abilities\Domain\ProductsQuery;
use Automattic\WooCommerce\Tests\Internal\Abilities\ExtensibleAbilitiesTestTrait;
use WC_Helper_Product;
use WC_Unit_Test_Case;

/**
 * Tests for the products-query ability.
 */
class ProductsQueryTest extends WC_Unit_Test_Case {

	use ExtensibleAbilitiesTestTrait;

	/**
	 * User with permission to query products.
	 *
	 * @var int
	 */
	private static $shop_manager_id;

	/**
	 * Create the user shared by the read-only queries.
	 *
	 * @param \WP_UnitTest_Factory $factory WordPress unit test factory.
	 */
	public static function wpSetUpBeforeClass( $factory ): void {
		self::$shop_manager_id = $factory->user->create( array( 'role' => 'shop_manager' ) );
	}

	/**
	 * Run queries as a shop manager.
	 */
	public function setUp(): void {
		parent::setUp();
		wp_set_current_user( self::$shop_manager_id );
	}

	/**
	 * @testdox Should pass only readable products to extension prime callbacks.
	 */
	public function test_products_query_primes_only_readable_products(): void {
		$readable_id = WC_Helper_Product::create_simple_product()->get_id();
		$excluded_id = WC_Helper_Product::create_simple_product()->get_id();
		$primed_ids  = array();

		$this->enable_extensible_abilities(
			static function () use ( &$primed_ids ) {
				ExtensibleAbilities::register_prime(
					array(
						'resource'  => 'product',
						'namespace' => 'test-ext',
						'callback'  => static function ( array $products ) use ( &$primed_ids ) {
							foreach ( $products as $product ) {
								$primed_ids[] = $product->get_id();
							}
							return array();
						},
					)
				);
			}
		);

		$can_read = static fn( $allowed, $context, $id, $type ) => $allowed && ! ( 'product' === $type && 'read' === $context && $excluded_id === $id );
		add_filter( 'woocommerce_rest_check_permissions', $can_read, 10, 4 );
		try {
			$result = ProductsQuery::execute( array() );
		} finally {
			remove_filter( 'woocommerce_rest_check_permissions', $can_read );
		}

		$this->assertSame( 2, $result['total'] );
		$this->assertSame( array( $readable_id ), $primed_ids );
	}

	/**
	 * @testdox Should read the meta of an extension field with one query for the whole list.
	 */
	public function test_reads_product_meta_in_one_query(): void {
		$expected = array();
		foreach ( array( 'one', 'two', 'three' ) as $value ) {
			$product = WC_Helper_Product::create_simple_product();
			$product->update_meta_data( '_test_ext_note', $value );
			$product->save();
			$expected[ $product->get_id() ] = $value;
		}
		$this->register_note_field();

		wp_cache_flush();
		$meta_queries = 0;
		$count        = static function ( $query ) use ( &$meta_queries ) {
			$meta_queries += preg_match( '/^\s*SELECT .*\bmeta_id\b.*, meta_key/s', $query );
			return $query;
		};
		add_filter( 'query', $count );
		$result = ProductsQuery::execute( array() );
		remove_filter( 'query', $count );

		$notes = array_map( static fn( $extensions ) => $extensions['test-ext']['note'], array_column( $result['products'], 'extensions', 'id' ) );
		$this->assertEquals( $expected, $notes );
		$this->assertSame( 1, $meta_queries );
	}

	/**
	 * @testdox Should read product meta with the data store of an extension that replaced it.
	 */
	public function test_reads_product_meta_with_replaced_data_store(): void {
		WC_Helper_Product::create_simple_product();
		WC_Helper_Product::create_simple_product();
		$data_store = new class() extends \WC_Product_Data_Store_CPT {
			/**
			 * Read the meta from somewhere else than the post meta table.
			 *
			 * @param \WC_Data $product Product.
			 * @return object[]
			 */
			public function read_meta( &$product ) {
				return array(
					(object) array(
						'meta_id'    => 1,
						'meta_key'   => '_test_ext_note', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Not a query.
						'meta_value' => 'from the extension', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Not a query.
					),
				);
			}
		};
		add_filter( 'woocommerce_product_data_store', static fn() => $data_store );
		$this->register_note_field();

		wp_cache_flush();
		$result = ProductsQuery::execute( array() );

		$notes = array_map( static fn( $extensions ) => $extensions['test-ext']['note'], array_column( $result['products'], 'extensions' ) );
		$this->assertSame( array( 'from the extension', 'from the extension' ), $notes );
	}

	/**
	 * Register an extension field that reads the `_test_ext_note` meta of a product.
	 */
	private function register_note_field(): void {
		$this->enable_extensible_abilities(
			static function () {
				ExtensibleAbilities::register_field(
					array(
						'resource'      => 'product',
						'namespace'     => 'test-ext',
						'field'         => 'note',
						'output_schema' => array( 'type' => 'string' ),
						'get_callback'  => static fn( $product ) => $product->get_meta( '_test_ext_note' ),
					)
				);
			}
		);
	}

	/**
	 * @testdox Should return the categories, tags and brands of each product with decoded names.
	 */
	public function test_returns_product_terms(): void {
		$category = wp_insert_term( 'Hats & Caps', 'product_cat' );
		$tag      = wp_insert_term( 'Summer', 'product_tag' );
		$brand    = wp_insert_term( 'Acme', 'product_brand' );
		$product  = WC_Helper_Product::create_simple_product();
		$product->set_category_ids( array( $category['term_id'] ) );
		$product->set_tag_ids( array( $tag['term_id'] ) );
		$product->set_brand_ids( array( $brand['term_id'] ) );
		$product->save();

		$item = $this->query_single( $product->get_id() );

		$this->assertSame(
			array(
				array(
					'id'   => $category['term_id'],
					'name' => 'Hats & Caps',
					'slug' => 'hats-caps',
				),
			),
			$item['categories'],
			'Term names should be decoded.'
		);
		$this->assertSame( 'summer', $item['tags'][0]['slug'] );
		$this->assertSame( 'Acme', $item['brands'][0]['name'] );
	}

	/**
	 * @testdox Should return only products that match a category, tag or brand filter.
	 *
	 * @testWith ["category", "product_cat", "set_category_ids"]
	 *           ["tag", "product_tag", "set_tag_ids"]
	 *           ["brand", "product_brand", "set_brand_ids"]
	 *
	 * @param string $filter   Input filter.
	 * @param string $taxonomy Taxonomy.
	 * @param string $setter   Product setter.
	 */
	public function test_filters_by_term( string $filter, string $taxonomy, string $setter ): void {
		$term    = wp_insert_term( 'Matching ' . $filter, $taxonomy );
		$matched = WC_Helper_Product::create_simple_product();
		$matched->$setter( array( $term['term_id'] ) );
		$matched->save();
		WC_Helper_Product::create_simple_product();

		$result = ProductsQuery::execute( array( $filter => array( $term['term_id'] ) ) );

		$this->assertIsArray( $result );
		$this->assertSame( array( $matched->get_id() ), array_column( $result['products'], 'id' ) );
	}

	/**
	 * @testdox Should match products in a child term when filtering by its parent category or brand.
	 *
	 * @testWith ["category", "product_cat", "set_category_ids"]
	 *           ["brand", "product_brand", "set_brand_ids"]
	 *
	 * @param string $filter   Input filter.
	 * @param string $taxonomy Hierarchical taxonomy.
	 * @param string $setter   Product setter.
	 */
	public function test_filters_include_child_terms( string $filter, string $taxonomy, string $setter ): void {
		$parent  = wp_insert_term( 'Parent ' . $filter, $taxonomy );
		$child   = wp_insert_term( 'Child ' . $filter, $taxonomy, array( 'parent' => $parent['term_id'] ) );
		$matched = WC_Helper_Product::create_simple_product();
		$matched->$setter( array( $child['term_id'] ) );
		$matched->save();
		WC_Helper_Product::create_simple_product();

		$result = ProductsQuery::execute( array( $filter => array( $parent['term_id'] ) ) );

		$this->assertIsArray( $result );
		$this->assertSame( array( $matched->get_id() ), array_column( $result['products'], 'id' ) );
	}

	/**
	 * @testdox Should return the description, shipping, tax and stock fields of a product.
	 */
	public function test_returns_catalog_fields(): void {
		$shipping_class = wp_insert_term( 'Bulky', 'product_shipping_class' );
		$product        = WC_Helper_Product::create_simple_product(
			true,
			array(
				'description'       => '<p>Long</p>',
				'short_description' => 'Short',
				'weight'            => '1.5',
				'length'            => '10',
				'width'             => '20',
				'height'            => '',
				'shipping_class_id' => $shipping_class['term_id'],
				'tax_status'        => ProductTaxStatus::SHIPPING,
				'tax_class'         => 'reduced-rate',
				'manage_stock'      => true,
				'backorders'        => 'notify',
				'low_stock_amount'  => 3,
			)
		);

		$item = $this->query_single( $product->get_id() );

		$this->assertSame( '<p>Long</p>', $item['description'] );
		$this->assertSame( 'Short', $item['short_description'] );
		$this->assertSame( '1.5', $item['weight'] );
		$this->assertSame(
			array(
				'length' => '10',
				'width'  => '20',
				'height' => '',
			),
			$item['dimensions']
		);
		$this->assertTrue( $item['shipping_required'] );
		$this->assertSame( 'bulky', $item['shipping_class'] );
		$this->assertSame( $shipping_class['term_id'], $item['shipping_class_id'] );
		$this->assertSame( ProductTaxStatus::SHIPPING, $item['tax_status'] );
		$this->assertSame( 'reduced-rate', $item['tax_class'] );
		$this->assertSame( 'notify', $item['backorders'] );
		$this->assertSame( 3, $item['low_stock_amount'] );
	}

	/**
	 * @testdox Should report a product as on sale only while its sale dates include today.
	 *
	 * @testWith ["-1 day", true]
	 *           ["+1 day", false]
	 *
	 * @param string $sale_start Relative start date of the sale.
	 * @param bool   $expected   Expected on_sale value.
	 */
	public function test_on_sale_follows_sale_dates( string $sale_start, bool $expected ): void {
		$product = WC_Helper_Product::create_simple_product(
			true,
			array(
				'regular_price'     => '10',
				'sale_price'        => '5',
				'date_on_sale_from' => gmdate( 'Y-m-d', strtotime( $sale_start ) ),
				'date_on_sale_to'   => gmdate( 'Y-m-d', strtotime( '+1 week' ) ),
			)
		);

		$item = $this->query_single( $product->get_id() );

		$this->assertSame( '5', $item['sale_price'], 'The sale price is set either way.' );
		$this->assertSame( $expected, $item['on_sale'] );
	}

	/**
	 * @testdox Should identify the main image and return each image once in display order.
	 */
	public function test_returns_unique_images_in_display_order(): void {
		$gallery  = $this->create_image( 'gallery.jpg', 'Gallery', '' );
		$featured = $this->create_image( 'featured.jpg', 'Featured', 'Front view' );
		$product  = WC_Helper_Product::create_simple_product();
		$product->set_image_id( $featured );
		$product->set_gallery_image_ids( array( $gallery, $featured ) );
		$product->save();

		$item = $this->query_single( $product->get_id() );

		$this->assertSame( $featured, $item['featured_image']['id'] );
		$this->assertSame( array( $gallery, $featured ), array_column( $item['images'], 'id' ) );
		$this->assertSame( 'Featured', $item['featured_image']['name'] );
		$this->assertSame( 'Front view', $item['featured_image']['alt'] );
		$this->assertStringEndsWith( 'featured.jpg', $item['featured_image']['src'] );
	}

	/**
	 * @testdox Should omit an inherited featured image when reading a variation for editing.
	 */
	public function test_omits_inherited_variation_featured_image(): void {
		$parent_image = $this->create_image( 'shirt.jpg', 'Shirt', '' );
		$parent       = WC_Helper_Product::create_variation_product();
		$parent->set_image_id( $parent_image );
		$parent->save();
		$variation = wc_get_product( $parent->get_children()[0] );

		$this->assertSame( $parent_image, (int) $variation->get_image_id(), 'The storefront inherits the parent image.' );
		$this->assertArrayNotHasKey( 'featured_image', $this->query_single( $variation->get_id() ) );
	}

	/**
	 * @testdox Should return the image title as stored, without texturized quotes and dashes.
	 */
	public function test_returns_plain_image_names(): void {
		$image   = $this->create_image( 'mug.jpg', 'Bob\'s mug -- "x"', '' );
		$product = WC_Helper_Product::create_simple_product();
		$product->set_image_id( $image );
		$product->save();

		$item = $this->query_single( $product->get_id() );

		$this->assertSame( 'Bob\'s mug -- "x"', $item['featured_image']['name'] );
	}

	/**
	 * @testdox Should return no images and omit the low stock amount for a product without them.
	 */
	public function test_returns_empty_values_for_unset_fields(): void {
		$product = WC_Helper_Product::create_simple_product();

		$item = $this->query_single( $product->get_id() );

		$this->assertSame( array(), $item['images'], 'A product without images should get no placeholder.' );
		$this->assertArrayNotHasKey( 'low_stock_amount', $item );
	}

	/**
	 * @testdox Should find products and variations whose GTIN equals any of the GTINs sent, and nothing for GTINs nobody has.
	 */
	public function test_filters_by_global_unique_id(): void {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_global_unique_id( '4006381333931' );
		$product->save();
		$longer = WC_Helper_Product::create_simple_product();
		$longer->set_global_unique_id( '40063813339310' );
		$longer->save();
		$variation = wc_get_product( WC_Helper_Product::create_variation_product()->get_children()[0] );
		$variation->set_global_unique_id( '0012345678912' );
		$variation->save();

		$find = static fn( array $gtins ): array => array_column( ProductsQuery::execute( array( 'global_unique_id' => $gtins ) )['products'], 'id' );

		$this->assertSame( array( $product->get_id() ), $find( array( '4006381333931' ) ), 'A GTIN that only shares a prefix should not match.' );
		$this->assertEqualsCanonicalizing( array( $product->get_id(), $variation->get_id() ), $find( array( '4006381333931', '0012345678912' ) ) );
		$this->assertSame( array( $variation->get_id() ), $find( array( '0012345678912', '9999999999999' ) ) );
		$this->assertSame( array(), $find( array( '9999999999999' ) ) );
	}

	/**
	 * @testdox Should return only the included products and variations, in one page, and refuse include next to id.
	 */
	public function test_filters_by_include(): void {
		$include = array(
			WC_Helper_Product::create_simple_product()->get_id(),
			WC_Helper_Product::create_simple_product()->get_id(),
			WC_Helper_Product::create_simple_product()->get_id(),
			WC_Helper_Product::create_variation_product()->get_children()[0],
		);

		$result = ProductsQuery::execute( array( 'include' => array_slice( $include, 1 ) ) );

		$this->assertEqualsCanonicalizing( array_slice( $include, 1 ), array_column( $result['products'], 'id' ), 'A variation should be found by its ID.' );
		$this->assertSame( 3, $result['total'] );
		$this->assertSame( 1, $result['total_pages'], 'Without per_page, the included products should come back in one page.' );

		$conflict = ProductsQuery::execute(
			array(
				'id'      => $include[0],
				'include' => array( $include[1] ),
			)
		);
		$this->assertWPError( $conflict );
		$this->assertSame( 400, $conflict->get_error_data()['status'] );
	}

	/**
	 * @testdox Should leave out an included product that an extension filter excludes.
	 */
	public function test_include_keeps_extension_exclusions(): void {
		$kept     = WC_Helper_Product::create_simple_product()->get_id();
		$excluded = WC_Helper_Product::create_simple_product()->get_id();
		$this->enable_extensible_abilities(
			static function () {
				ExtensibleAbilities::register_query_filter(
					array(
						'resource'  => 'product',
						'namespace' => 'test-ext',
						'filter'    => 'not',
						'schema'    => array(
							'type'  => 'array',
							'items' => array( 'type' => 'integer' ),
						),
						'callback'  => static fn( array $ids ) => array( 'exclude_ids' => $ids ),
					)
				);
			}
		);

		$query = static fn( array $ids ): array => array_column(
			ProductsQuery::execute(
				array(
					'include' => $ids,
					'filters' => array( 'extensions' => array( 'test-ext' => array( 'not' => array( $excluded ) ) ) ),
				)
			)['products'],
			'id'
		);

		$this->assertSame( array( $kept ), $query( array( $kept, $excluded ) ) );
		$this->assertSame( array(), $query( array( $excluded ) ) );
	}

	/**
	 * @testdox Should return the exact total of matching products on partial, empty and out-of-range pages.
	 */
	public function test_returns_total_across_pages(): void {
		$product_ids = array();
		foreach ( range( 1, 11 ) as $i ) {
			$product_ids[] = WC_Helper_Product::create_simple_product( true, array( 'name' => "Total product {$i}" ) )->get_id();
		}

		$last = ProductsQuery::execute( array( 'page' => 2 ) );
		$this->assertSame( 11, $last['total'] );
		$this->assertSame( 2, $last['total_pages'] );
		$this->assertCount( 1, $last['products'] );

		$beyond = ProductsQuery::execute( array( 'page' => 3 ) );
		$this->assertSame( array(), $beyond['products'] );
		$this->assertSame( 11, $beyond['total'], 'An out-of-range page should keep the matching total.' );
		$this->assertSame( 2, $beyond['total_pages'] );

		$none = ProductsQuery::execute( array( 'search' => 'no-such-product-xyz' ) );
		$this->assertSame( 0, $none['total'] );
		$this->assertSame( 0, $none['total_pages'] );
		$this->assertSame( array(), $none['products'] );
		$none_beyond = ProductsQuery::execute(
			array(
				'search' => 'no-such-product-xyz',
				'page'   => 3,
			)
		);
		$this->assertSame( 0, $none_beyond['total'] );
		$this->assertSame( 0, $none_beyond['total_pages'] );

		$id = ProductsQuery::execute( array( 'id' => $product_ids[0] ) );
		$this->assertSame( 1, $id['total'] );
		$this->assertSame( 1, $id['total_pages'] );

		$schema = ProductsQuery::get_registration_args()['output_schema'];
		$this->assertTrue( rest_validate_value_from_schema( $last, $schema, 'products' ) );
	}

	/**
	 * @testdox Should preserve filtered page sizes on full, partial and empty pages.
	 */
	public function test_pagination_follows_filtered_page_size(): void {
		for ( $i = 0; $i < 11; ++$i ) {
			WC_Helper_Product::create_simple_product();
		}

		$callback = static function ( $args ) {
			if ( 10 === $args['posts_per_page'] ) {
				$args['posts_per_page'] = 5;
			}
			return $args;
		};
		add_filter( 'woocommerce_product_data_store_cpt_get_products_query', $callback );
		try {
			foreach ( array(
				1 => 5,
				3 => 1,
				4 => 0,
			) as $page => $rows ) {
				$result = ProductsQuery::execute(
					array(
						'page'     => $page,
						'per_page' => 10,
					)
				);
				$this->assertCount( $rows, $result['products'] );
				$this->assertSame( 11, $result['total'] );
				$this->assertSame( 3, $result['total_pages'] );
				$this->assertSame( 10, $result['per_page'] );
			}
		} finally {
			remove_filter( 'woocommerce_product_data_store_cpt_get_products_query', $callback );
		}
	}

	/**
	 * @testdox Should narrow the total with extension query filters.
	 */
	public function test_total_follows_extension_query_filter(): void {
		$kept     = WC_Helper_Product::create_simple_product();
		$excluded = WC_Helper_Product::create_simple_product();

		$callback = static function ( $args ) use ( $excluded ) {
			$args['post__not_in'] = array( $excluded->get_id() );
			return $args;
		};
		add_filter( 'woocommerce_product_data_store_cpt_get_products_query', $callback );
		$result = ProductsQuery::execute( array() );
		remove_filter( 'woocommerce_product_data_store_cpt_get_products_query', $callback );

		$this->assertSame( 1, $result['total'] );
		$this->assertSame( $kept->get_id(), $result['products'][0]['id'] );
	}

	/**
	 * @testdox Should match the output schema when listing products.
	 */
	public function test_list_output_matches_schema(): void {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_image_id( $this->create_image( 'schema.jpg', 'Schema', '' ) );
		$product->save();

		$result = ProductsQuery::execute( array() );
		$schema = ProductsQuery::get_registration_args()['output_schema'];

		$this->assertTrue( rest_validate_value_from_schema( $result, $schema, 'products' ) );
	}

	/**
	 * @testdox Should return each product exactly once across pages when products share a creation date.
	 */
	public function test_pages_products_with_the_same_date_once_each(): void {
		$ids = array();
		for ( $i = 0; $i < 7; $i++ ) {
			$product = WC_Helper_Product::create_simple_product();
			$product->set_date_created( '2026-01-01T10:00:00' );
			$product->save();
			$ids[] = $product->get_id();
		}

		$paged = array();
		for ( $page = 1; $page <= 3; $page++ ) {
			$result = ProductsQuery::execute(
				array(
					'page'     => $page,
					'per_page' => 3,
				)
			);
			$paged  = array_merge( $paged, array_column( $result['products'], 'id' ) );
		}

		rsort( $ids );
		$this->assertSame( $ids, $paged, 'Products with the same date should be sorted by ID, newest first.' );
	}

	/**
	 * Query one product by ID and check the result against the output schema.
	 *
	 * @param int $product_id Product ID.
	 * @return array
	 */
	private function query_single( int $product_id ): array {
		$result = ProductsQuery::execute( array( 'id' => $product_id ) );
		$schema = ProductsQuery::get_registration_args()['output_schema'];

		$this->assertIsArray( $result );
		$this->assertTrue( rest_validate_value_from_schema( $result, $schema, 'products' ), 'The result should match the output schema.' );

		return $result['products'][0];
	}

	/**
	 * Create an image attachment.
	 *
	 * @param string $file  File name.
	 * @param string $title Attachment title.
	 * @param string $alt   Alt text.
	 * @return int
	 */
	private function create_image( string $file, string $title, string $alt ): int {
		$attachment_id = self::factory()->attachment->create_object(
			array(
				'file'           => $file,
				'post_title'     => $title,
				'post_mime_type' => 'image/jpeg',
			)
		);
		if ( '' !== $alt ) {
			update_post_meta( $attachment_id, '_wp_attachment_image_alt', $alt );
		}

		return $attachment_id;
	}
}
