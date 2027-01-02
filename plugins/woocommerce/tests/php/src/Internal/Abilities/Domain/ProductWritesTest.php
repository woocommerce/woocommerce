<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Abilities\Domain;

use Automattic\WooCommerce\Abilities\AfterCompleteContext;
use Automattic\WooCommerce\Abilities\AfterSaveContext;
use Automattic\WooCommerce\Abilities\ExtensibleAbilities;
use Automattic\WooCommerce\Enums\ProductTaxStatus;
use Automattic\WooCommerce\Enums\ProductType;
use Automattic\WooCommerce\Internal\Abilities\Domain\ProductUpdate;
use Automattic\WooCommerce\Tests\Internal\Abilities\ExtensibleAbilitiesTestTrait;
use WC_Helper_Product;
use WC_Unit_Test_Case;

/**
 * Tests for the catalog fields of the product-create and product-update abilities.
 */
class ProductWritesTest extends WC_Unit_Test_Case {

	use ExtensibleAbilitiesTestTrait;

	/**
	 * An administrator that every test acts as.
	 *
	 * @var int
	 */
	private static $administrator_id;

	/**
	 * Create the fixtures that no test changes beyond its own transaction.
	 *
	 * @param \WP_UnitTest_Factory $factory WordPress unit test factory.
	 */
	public static function wpSetUpBeforeClass( $factory ): void {
		self::$administrator_id = $factory->user->create( array( 'role' => 'administrator' ) );
	}

	/**
	 * Log in as an administrator, who may create, edit and publish products.
	 */
	public function setUp(): void {
		parent::setUp();

		wp_set_current_user( self::$administrator_id );
	}

	/**
	 * @testdox Should set a store tax class and restore standard rates without silently accepting an unknown slug.
	 */
	public function test_product_tax_class(): void {
		$created = $this->execute(
			'woocommerce/product-create',
			array(
				'name'      => 'Book',
				'tax_class' => 'reduced-rate',
			)
		)['product'];
		$this->assertSame( 'reduced-rate', $created['tax_class'] );

		$id    = array( 'id' => $created['id'] );
		$error = wp_get_ability( 'woocommerce/product-update' )->execute( $id + array( 'tax_class' => 'missing' ) );
		$this->assertWPError( $error );
		$this->assertSame( 400, $error->get_error_data()['status'] );
		$this->assertStringContainsString( 'tax_class', $error->get_error_message() );
		$this->assertStringContainsString( '"parent"', $error->get_error_message() );
		$this->assertStringContainsString( '"standard"', $error->get_error_message() );
		$this->assertSame( 'reduced-rate', $this->query_product( $created['id'] )['tax_class'] );

		$this->execute( 'woocommerce/product-update', $id + array( 'tax_class' => '' ) );
		$this->assertSame( '', $this->query_product( $created['id'] )['tax_class'] );
	}

	/**
	 * @testdox Should identify a field that the product type does not support.
	 *
	 * @testWith ["grouped", "tax_class", "reduced-rate"]
	 *           ["external", "backorders", "yes"]
	 *           ["grouped", "low_stock_amount", 2]
	 *           ["simple", "default_attributes", []]
	 *
	 * @param string $type  Product type.
	 * @param string $field Input field.
	 * @param mixed  $value Field value.
	 */
	public function test_unsupported_product_field( string $type, string $field, $value ): void {
		$error = wp_get_ability( 'woocommerce/product-create' )->execute(
			array(
				'name' => 'Shirt',
				'type' => $type,
				$field => $value,
			)
		);

		$this->assertWPError( $error );
		$this->assertSame( 'woocommerce_product_field_unsupported', $error->get_error_code() );
		$this->assertStringContainsString( $field, $error->get_error_message() );
	}

	/**
	 * @testdox Should preselect any subset of variation options before variations exist, replace it, and clear it.
	 */
	public function test_product_default_attributes(): void {
		$color   = WC_Helper_Product::create_attribute( 'color', array( 'red', 'blue' ) );
		$size    = array(
			'name'   => 'Size',
			'option' => 'M',
		);
		$created = $this->execute(
			'woocommerce/product-create',
			array(
				'name'               => 'Shirt',
				'type'               => 'variable',
				'default_attributes' => array( $size ),
				'attributes'         => array(
					array(
						'name'    => 'Size',
						'options' => array( 'S', 'M' ),
					),
					array(
						'id'      => $color['attribute_id'],
						'options' => array( 'red' ),
					),
				),
			)
		)['product'];

		$id      = array( 'id' => $created['id'] );
		$default = $this->query_product( $created['id'] )['default_attributes'][0];
		$this->assertSame( 0, $default['id'] );
		$this->assertSame( 'Size', $default['name'] );
		$this->assertSame( 'M', $default['option'] );

		$pick  = array(
			'id'     => $color['attribute_id'],
			'option' => 'blue',
		);
		$error = wp_get_ability( 'woocommerce/product-update' )->execute( $id + array( 'default_attributes' => array( $pick ) ) );
		$this->assertWPError( $error );
		$this->assertSame( 400, $error->get_error_data()['status'] );
		$this->assertStringContainsString( 'default_attributes', $error->get_error_message() );
		$this->assertSame( 'M', $this->query_product( $created['id'] )['default_attributes'][0]['option'] );

		$pick['option'] = 'red';
		$updated        = $this->execute( 'woocommerce/product-update', $id + array( 'default_attributes' => array( $pick ) ) );
		$defaults       = $updated['product']['default_attributes'];
		$this->assertCount( 1, $defaults );
		$this->assertSame( $color['attribute_id'], $defaults[0]['id'] );
		$this->assertSame( 'red', $defaults[0]['option'] );

		$this->execute(
			'woocommerce/product-update',
			$id + array(
				'default_attributes' => array(),
				'variations'         => array(
					array(
						'attributes' => array( $size, $pick ),
					),
				),
			)
		);
		$this->assertSame( array(), $this->query_product( $created['id'] )['default_attributes'] );
	}

	/**
	 * @testdox Should omit an unavailable default after an attributes-only update and keep other selections.
	 *
	 * @testWith [["S"], true]
	 *           [["S", "M"], false]
	 *
	 * @param string[] $options   Remaining size options.
	 * @param bool     $variation Whether variations still use Size.
	 */
	public function test_unavailable_default_attributes( array $options, bool $variation ): void {
		$color   = array(
			'name'    => 'Color',
			'options' => array( 'Red', 'Blue' ),
		);
		$size    = array(
			'name'    => 'Size',
			'options' => array( 'S', 'M' ),
		);
		$created = $this->execute(
			'woocommerce/product-create',
			array(
				'name'               => 'Shirt',
				'type'               => 'variable',
				'attributes'         => array( $size, $color ),
				'default_attributes' => array(
					array(
						'name'   => 'Size',
						'option' => 'M',
					),
					array(
						'name'   => 'Color',
						'option' => 'Red',
					),
				),
			)
		)['product'];
		$this->assertCount( 2, $created['default_attributes'] );

		$size['options']   = $options;
		$size['variation'] = $variation;
		$updated           = $this->execute(
			'woocommerce/product-update',
			array(
				'id'         => $created['id'],
				'attributes' => array( $size, $color ),
			)
		)['product'];

		foreach ( array( $updated, $this->query_product( $created['id'] ) ) as $product ) {
			$this->assertCount( 1, $product['default_attributes'] );
			$this->assertSame( 'Color', $product['default_attributes'][0]['name'] );
			$this->assertSame( 'Red', $product['default_attributes'][0]['option'] );
		}
	}

	/**
	 * @testdox Should accept a stored encoded local option as a default without changing it.
	 */
	public function test_encoded_default_attribute(): void {
		$attribute = new \WC_Product_Attribute();
		$attribute->set_name( 'Size' );
		$attribute->set_options( array( 'M%20Tall' ) );
		$attribute->set_variation( true );
		$product = new \WC_Product_Variable();
		$product->set_name( 'Shirt' );
		$product->set_attributes( array( $attribute ) );
		$product->save();

		$read    = $this->query_product( $product->get_id() );
		$option  = $read['attributes'][0]['options'][0];
		$updated = $this->execute(
			'woocommerce/product-update',
			array(
				'id'                 => $product->get_id(),
				'default_attributes' => array(
					array(
						'name'   => 'Size',
						'option' => $option,
					),
				),
			)
		);

		$this->assertSame( 'M%20Tall', $updated['product']['default_attributes'][0]['option'] );
		$this->assertSame( 'M%20Tall', wc_get_product( $product->get_id() )->get_default_attributes( 'edit' )['size'] );
		$error = wp_get_ability( 'woocommerce/product-update' )->execute(
			array(
				'id'                 => $product->get_id(),
				'default_attributes' => array(
					array(
						'name'   => 'Size',
						'option' => 'M%20Unknown',
					),
				),
			)
		);
		$this->assertWPError( $error );
		$this->assertSame( 400, $error->get_error_data()['status'] );
		$this->assertStringContainsString( 'default_attributes', $error->get_error_message() );
	}

	/**
	 * @testdox Should skip a scalar attribute when formatting defaults while preserving other filtered selections.
	 * @testWith ["woocommerce/products-query"]
	 *           ["woocommerce/product-update"]
	 * @param string $ability Ability to call.
	 */
	public function test_filtered_default_attributes( string $ability ): void {
		$size    = WC_Helper_Product::create_attribute( 'size', array( 's', 'm' ) );
		$created = $this->execute(
			'woocommerce/product-create',
			array(
				'name'               => 'Shirt',
				'type'               => 'variable',
				'attributes'         => array(
					array(
						'id'      => $size['attribute_id'],
						'options' => array( 's', 'm' ),
					),
					array(
						'name'    => 'Color',
						'options' => array( 'Red', 'Blue' ),
					),
				),
				'default_attributes' => array(
					array(
						'id'     => $size['attribute_id'],
						'option' => 'm',
					),
					array(
						'name'   => 'Color',
						'option' => 'Red',
					),
				),
			)
		)['product'];
		add_filter(
			'woocommerce_product_get_attributes',
			static function ( $attributes ) {
				$attributes['pa_size'] = 'm';
				return $attributes;
			}
		);
		add_filter(
			'woocommerce_product_get_default_attributes',
			static function ( $defaults ) {
				$defaults['color'] = 'Blue';
				return $defaults;
			}
		);

		$input = array( 'id' => $created['id'] );
		if ( 'woocommerce/product-update' === $ability ) {
			$input['name'] = 'Updated shirt';
		}
		$result   = $this->execute( $ability, $input );
		$response = $result['product'] ?? $result['products'][0];

		$this->assertCount( 1, $response['default_attributes'] );
		$this->assertSame( 'Color', $response['default_attributes'][0]['name'] );
		$this->assertSame( 'Blue', $response['default_attributes'][0]['option'] );
		$this->assertSame( $input['name'] ?? 'Shirt', wc_get_product( $created['id'] )->get_name() );
	}

	/**
	 * @testdox Should give extension callbacks replacement defaults after every parent sync path.
	 *
	 * @testWith [false, false, false]
	 *           [false, false, true]
	 *           [false, true, false]
	 *           [false, true, true]
	 *           [true, false, false]
	 *           [true, false, true]
	 *           [true, true, false]
	 *           [true, true, true]
	 *
	 * @param bool $changes_type Whether the product changes from simple to variable.
	 * @param bool $saves_variation Whether a nested variation is created.
	 * @param bool $keeps_size Whether one default remains instead of clearing all.
	 */
	public function test_replacement_defaults_in_callbacks( bool $changes_type, bool $saves_variation, bool $keeps_size ): void {
		$created = $this->execute(
			'woocommerce/product-create',
			array(
				'name'       => 'Shirt',
				'type'       => 'variable',
				'attributes' => array(
					array(
						'name'    => 'Size',
						'options' => array( 'M' ),
					),
					array(
						'name'    => 'Color',
						'options' => array( 'Red' ),
					),
				),
			)
		)['product'];
		$product = $changes_type ? new \WC_Product_Simple( $created['id'] ) : wc_get_product( $created['id'] );
		$product->set_default_attributes(
			array(
				'size'  => 'M',
				'color' => 'Red',
			)
		);
		$product->save();
		$seen = array();
		$this->enable_extensible_abilities(
			static function () use ( &$seen ) {
				ExtensibleAbilities::register_after_save(
					array(
						'resource'  => 'product',
						'namespace' => 'test-ext',
						'callback'  => static function ( AfterSaveContext $context ) use ( &$seen ) {
							$seen['save'] = $context->primary()->get_default_attributes( 'edit' );
							return null;
						},
					)
				);
				ExtensibleAbilities::register_after_complete(
					array(
						'resource'  => 'product',
						'namespace' => 'test-ext',
						'callback'  => static function ( AfterCompleteContext $context ) use ( &$seen ) {
							$seen['complete'] = $context->primary()->get_default_attributes( 'edit' );
						},
					)
				);
			}
		);
		$input = array(
			'id'                 => $created['id'],
			'type'               => 'variable',
			'default_attributes' => $keeps_size ? array(
				array(
					'name'   => 'Size',
					'option' => 'M',
				),
			) : array(),
		);
		if ( $saves_variation ) {
			$input['variations'] = array(
				array(
					'attributes' => array(
						array(
							'name'   => 'Size',
							'option' => 'M',
						),
						array(
							'name'   => 'Color',
							'option' => 'Red',
						),
					),
				),
			);
		}
		$updated  = $this->execute( 'woocommerce/product-update', $input );
		$expected = $keeps_size ? array( 'size' => 'M' ) : array();

		$this->assertSame( $expected, wc_get_product( $created['id'] )->get_default_attributes( 'edit' ) );
		$this->assertCount( $keeps_size ? 1 : 0, $updated['product']['default_attributes'] );
		$this->assertSame(
			array(
				'save'     => $expected,
				'complete' => $expected,
			),
			$seen
		);
	}

	/**
	 * @testdox Should read back every catalog field that product-create writes.
	 */
	public function test_create_round_trips_catalog_fields(): void {
		$category       = wp_insert_term( 'Hoodies', 'product_cat' )['term_id'];
		$tag            = wp_insert_term( 'Winter', 'product_tag' )['term_id'];
		$brand          = wp_insert_term( 'Acme', 'product_brand' )['term_id'];
		$shipping_class = wp_insert_term( 'Bulky', 'product_shipping_class' )['term_id'];
		$front_image    = $this->create_image( 'front.jpg' );
		$back_image     = $this->create_image( 'back.jpg' );

		$created = $this->execute(
			'woocommerce/product-create',
			array(
				'name'               => 'Hoodie',
				'regular_price'      => '60',
				'sale_price'         => '40',
				'categories'         => array( $category ),
				'tags'               => array( $tag ),
				'brands'             => array( $brand ),
				'images'             => array( $back_image, $front_image ),
				'catalog_visibility' => 'search',
				'featured'           => true,
				'date_on_sale_from'  => '2030-01-01',
				'date_on_sale_to'    => '2030-01-31T18:30:00',
				'tax_status'         => ProductTaxStatus::SHIPPING,
				'sold_individually'  => true,
				'weight'             => '0.8',
				'dimensions'         => array(
					'length' => '30',
					'width'  => '20',
					'height' => '5',
				),
				'shipping_class'     => 'bulky',
			)
		);

		$product = $this->query_product( $created['product']['id'] );

		$this->assertSame( array( $category ), array_column( $product['categories'], 'id' ) );
		$this->assertSame( array( $tag ), array_column( $product['tags'], 'id' ) );
		$this->assertSame( array( $brand ), array_column( $product['brands'], 'id' ) );
		$this->assertArrayNotHasKey( 'featured_image', $product );
		$this->assertSame( array( $back_image, $front_image ), array_column( $product['images'], 'id' ) );
		$this->assertSame( 'search', $product['catalog_visibility'] );
		$this->assertTrue( $product['featured'] );
		$this->assertSame( '2030-01-01T00:00:00+00:00', $product['date_on_sale_from'] );
		$this->assertSame( '2030-01-31T18:30:00+00:00', $product['date_on_sale_to'] );
		$this->assertFalse( $product['on_sale'], 'The sale has not started yet.' );
		$this->assertSame( ProductTaxStatus::SHIPPING, $product['tax_status'] );
		$this->assertTrue( $product['sold_individually'] );
		$this->assertSame( '0.8', $product['weight'] );
		$this->assertSame( '30', $product['dimensions']['length'] );
		$this->assertSame( '20', $product['dimensions']['width'] );
		$this->assertSame( '5', $product['dimensions']['height'] );
		$this->assertSame( 'bulky', $product['shipping_class'] );
		$this->assertSame( $shipping_class, $product['shipping_class_id'] );
	}

	/**
	 * @testdox Should set terms, images, visibility and featured when updating an external product.
	 */
	public function test_update_sets_common_catalog_fields_on_external_product(): void {
		$product  = WC_Helper_Product::create_external_product();
		$category = wp_insert_term( 'Gadgets', 'product_cat' )['term_id'];
		$image    = $this->create_image( 'gadget.jpg' );

		$updated = $this->execute(
			'woocommerce/product-update',
			array(
				'id'                 => $product->get_id(),
				'categories'         => array( $category ),
				'images'             => array( $image ),
				'catalog_visibility' => 'hidden',
				'featured'           => true,
			)
		)['product'];

		$this->assertSame( array( $category ), array_column( $updated['categories'], 'id' ) );
		$this->assertSame( array( $image ), array_column( $updated['images'], 'id' ) );
		$this->assertSame( 'hidden', $updated['catalog_visibility'] );
		$this->assertTrue( $updated['featured'] );
	}

	/**
	 * @testdox Should clear the visible gallery, keep the main image and fall back to the default category when sent empty lists.
	 */
	public function test_update_with_empty_lists_clears_gallery_and_categories(): void {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_category_ids( array( wp_insert_term( 'Old', 'product_cat' )['term_id'] ) );
		$main = $this->create_image( 'old.jpg' );
		$product->set_image_id( $main );
		$product->set_gallery_image_ids( array( $this->create_image( 'older.jpg' ) ) );
		$product->save();

		$updated = $this->execute(
			'woocommerce/product-update',
			array(
				'id'         => $product->get_id(),
				'categories' => array(),
				'images'     => array(),
			)
		)['product'];

		$this->assertSame( $main, $updated['featured_image']['id'] );
		$this->assertSame( array(), array_column( $updated['images'], 'id' ) );
		$this->assertSame( array( (int) get_option( 'default_product_cat' ) ), array_column( $updated['categories'], 'id' ) );
	}

	/**
	 * @testdox Should keep a gallery-only product without a main image when its featured_image_id and images are written back as read.
	 */
	public function test_update_round_trips_gallery_without_main_image(): void {
		$first   = $this->create_image( 'first.jpg' );
		$second  = $this->create_image( 'second.jpg' );
		$product = WC_Helper_Product::create_simple_product();
		$product->set_gallery_image_ids( array( $second, $first ) );
		$product->save();

		$read = $this->execute( 'woocommerce/products-query', array( 'id' => $product->get_id() ) )['products'][0];

		$this->assertArrayNotHasKey( 'featured_image', $read );

		$updated = $this->execute(
			'woocommerce/product-update',
			array(
				'id'                => $product->get_id(),
				'featured_image_id' => $read['featured_image']['id'] ?? 0,
				'images'            => array_column( $read['images'], 'id' ),
			)
		)['product'];

		$stored = wc_get_product( $product->get_id() );
		$this->assertArrayNotHasKey( 'featured_image', $updated );
		$this->assertSame( 0, (int) $stored->get_image_id() );
		$this->assertSame( array( $second, $first ), array_map( 'intval', $stored->get_gallery_image_ids() ) );
	}

	/**
	 * @testdox Should change only the main image when sent featured_image_id without images, and remove it when sent 0.
	 */
	public function test_update_sets_main_image_without_touching_gallery(): void {
		$main    = $this->create_image( 'main.jpg' );
		$gallery = $this->create_image( 'gallery.jpg' );
		$product = WC_Helper_Product::create_simple_product();
		$product->set_gallery_image_ids( array( $gallery ) );
		$product->save();

		$updated = $this->execute(
			'woocommerce/product-update',
			array(
				'id'                => $product->get_id(),
				'featured_image_id' => $main,
			)
		)['product'];

		$this->assertSame( $main, $updated['featured_image']['id'] );
		$this->assertSame( array( $gallery ), array_column( $updated['images'], 'id' ) );

		$removed = $this->execute(
			'woocommerce/product-update',
			array(
				'id'                => $product->get_id(),
				'featured_image_id' => 0,
			)
		)['product'];

		$this->assertArrayNotHasKey( 'featured_image', $removed );
		$this->assertSame( array( $gallery ), array_column( $removed['images'], 'id' ) );

		$document = self::factory()->attachment->create_object(
			array(
				'file'           => 'manual.pdf',
				'post_mime_type' => 'application/pdf',
			)
		);
		$refused  = wp_get_ability( 'woocommerce/product-update' )->execute(
			array(
				'id'                => $product->get_id(),
				'featured_image_id' => $document,
			)
		);
		$this->assertWPError( $refused );
		$this->assertSame( 'woocommerce_product_image_invalid', $refused->get_error_code() );
	}

	/**
	 * @testdox Should reorder the storefront gallery without changing the main image when only images is sent.
	 */
	public function test_update_reorders_gallery_with_images_alone(): void {
		$main    = $this->create_image( 'main.jpg' );
		$first   = $this->create_image( 'first.jpg' );
		$second  = $this->create_image( 'second.jpg' );
		$product = WC_Helper_Product::create_simple_product();
		$product->set_image_id( $main );
		$product->set_gallery_image_ids( array( $first, $second ) );
		$product->save();

		$this->execute(
			'woocommerce/product-update',
			array(
				'id'     => $product->get_id(),
				'images' => array( $second, $first ),
			)
		);

		$read = $this->query_product( $product->get_id() );
		$this->assertSame( $main, $read['featured_image']['id'] );
		$this->assertSame( array( $second, $first ), array_column( $read['images'], 'id' ) );
		$this->assertSame( array( $second, $first ), array_map( 'intval', wc_get_product( $product->get_id() )->get_gallery_image_ids() ) );
	}

	/**
	 * @testdox Should promote the requested gallery image and keep the old main image when it is included in images.
	 */
	public function test_update_promotes_gallery_image_and_keeps_requested_order(): void {
		$old_main = $this->create_image( 'old-main.jpg' );
		$gallery  = $this->create_image( 'gallery.jpg' );
		$new_main = $this->create_image( 'new-main.jpg' );
		$product  = WC_Helper_Product::create_simple_product();
		$product->set_image_id( $old_main );
		$product->set_gallery_image_ids( array( $new_main, $gallery ) );
		$product->save();

		$updated = $this->execute(
			'woocommerce/product-update',
			array(
				'id'                => $product->get_id(),
				'images'            => array( $gallery, $old_main, $new_main ),
				'featured_image_id' => $new_main,
			)
		)['product'];

		$this->assertSame( $new_main, $updated['featured_image']['id'] );
		$this->assertSame( array( $gallery, $old_main, $new_main ), array_column( $updated['images'], 'id' ) );
		$this->assertSame( array( $gallery, $old_main, $new_main ), array_map( 'intval', wc_get_product( $product->get_id() )->get_gallery_image_ids() ) );
	}

	/**
	 * @testdox Should keep a main image that is also in the gallery when the query result is written back, so clearing the main image keeps it in the gallery.
	 */
	public function test_update_round_trips_main_image_picked_from_gallery(): void {
		$first   = $this->create_image( 'first.jpg' );
		$second  = $this->create_image( 'second.jpg' );
		$product = WC_Helper_Product::create_simple_product();
		$product->set_gallery_image_ids( array( $second, $first ) );
		$product->save();

		$this->execute(
			'woocommerce/product-update',
			array(
				'id'                => $product->get_id(),
				'featured_image_id' => $first,
			)
		);
		$read = $this->execute( 'woocommerce/products-query', array( 'id' => $product->get_id() ) )['products'][0];
		$this->execute(
			'woocommerce/product-update',
			array(
				'id'                => $product->get_id(),
				'featured_image_id' => $read['featured_image']['id'] ?? 0,
				'images'            => array_column( $read['images'], 'id' ),
			)
		);

		$stored = wc_get_product( $product->get_id() );
		$this->assertSame( $first, (int) $stored->get_image_id() );
		$this->assertSame( array( $second, $first ), array_map( 'intval', $stored->get_gallery_image_ids() ) );

		$cleared = $this->execute(
			'woocommerce/product-update',
			array(
				'id'                => $product->get_id(),
				'featured_image_id' => 0,
			)
		)['product'];

		$this->assertSame( array( $second, $first ), array_column( $cleared['images'], 'id' ) );
	}

	/**
	 * @testdox Should keep a main image whose full-size source is unavailable when the query result is written back.
	 */
	public function test_update_round_trips_main_image_without_full_size_source(): void {
		$main    = $this->create_image( 'main.jpg' );
		$gallery = $this->create_image( 'gallery.jpg' );
		$product = WC_Helper_Product::create_simple_product();
		$product->set_image_id( $main );
		$product->set_gallery_image_ids( array( $gallery ) );
		$product->save();

		$hide_main_source = static fn( $image, $attachment_id ) => $main === (int) $attachment_id ? false : $image;
		add_filter( 'wp_get_attachment_image_src', $hide_main_source, 10, 2 );
		$read             = $this->execute( 'woocommerce/products-query', array( 'id' => $product->get_id() ) )['products'][0];
		remove_filter( 'wp_get_attachment_image_src', $hide_main_source, 10 );

		$this->assertSame( $main, $read['featured_image']['id'] );
		$this->assertArrayNotHasKey( 'src', $read['featured_image'] );

		$this->execute(
			'woocommerce/product-update',
			array(
				'id'                => $product->get_id(),
				'featured_image_id' => $read['featured_image']['id'] ?? 0,
				'images'            => array_column( $read['images'], 'id' ),
			)
		);

		$stored = wc_get_product( $product->get_id() );
		$this->assertSame( $main, (int) $stored->get_image_id() );
		$this->assertSame( array( $gallery ), array_map( 'intval', $stored->get_gallery_image_ids() ) );
	}

	/**
	 * @testdox Should keep a main image that is also in the gallery when its full-size source is unavailable and the query result is written back.
	 */
	public function test_update_round_trips_main_image_from_gallery_without_full_size_source(): void {
		$first   = $this->create_image( 'first.jpg' );
		$second  = $this->create_image( 'second.jpg' );
		$product = WC_Helper_Product::create_simple_product();
		$product->set_image_id( $first );
		$product->set_gallery_image_ids( array( $first, $second ) );
		$product->save();

		$hide_first_source = static fn( $image, $attachment_id ) => $first === (int) $attachment_id ? false : $image;
		add_filter( 'wp_get_attachment_image_src', $hide_first_source, 10, 2 );
		$read              = $this->execute( 'woocommerce/products-query', array( 'id' => $product->get_id() ) )['products'][0];
		$this->execute(
			'woocommerce/product-update',
			array(
				'id'                => $product->get_id(),
				'featured_image_id' => $read['featured_image']['id'] ?? 0,
				'images'            => array_column( $read['images'], 'id' ),
			)
		);
		remove_filter( 'wp_get_attachment_image_src', $hide_first_source, 10 );

		$this->assertSame( $first, $read['featured_image']['id'] );
		$this->assertSame( array( $first, $second ), array_column( $read['images'], 'id' ) );

		$stored = wc_get_product( $product->get_id() );
		$this->assertSame( $first, (int) $stored->get_image_id() );
		$this->assertSame( array( $first, $second ), array_map( 'intval', $stored->get_gallery_image_ids() ) );
	}

	/**
	 * @testdox Should keep a main image in the gallery when an image is added, so clearing the main image later keeps it.
	 */
	public function test_update_adding_an_image_keeps_main_image_in_gallery(): void {
		$first   = $this->create_image( 'first.jpg' );
		$second  = $this->create_image( 'second.jpg' );
		$added   = $this->create_image( 'added.jpg' );
		$product = WC_Helper_Product::create_simple_product();
		$product->set_image_id( $first );
		$product->set_gallery_image_ids( array( $first, $second ) );
		$product->save();

		$read = $this->execute( 'woocommerce/products-query', array( 'id' => $product->get_id() ) )['products'][0];
		$this->execute(
			'woocommerce/product-update',
			array(
				'id'                => $product->get_id(),
				'featured_image_id' => $read['featured_image']['id'] ?? 0,
				'images'            => array_merge( array_column( $read['images'], 'id' ), array( $added ) ),
			)
		);
		$cleared = $this->execute(
			'woocommerce/product-update',
			array(
				'id'                => $product->get_id(),
				'featured_image_id' => 0,
			)
		)['product'];

		$this->assertSame( array( $first, $second, $added ), array_column( $cleared['images'], 'id' ) );
	}

	/**
	 * @testdox Should keep a gallery image whose full-size source is unavailable when an image is added.
	 */
	public function test_update_adding_an_image_keeps_gallery_image_without_full_size_source(): void {
		$main    = $this->create_image( 'main.jpg' );
		$hidden  = $this->create_image( 'hidden.jpg' );
		$shown   = $this->create_image( 'shown.jpg' );
		$added   = $this->create_image( 'added.jpg' );
		$product = WC_Helper_Product::create_simple_product();
		$product->set_image_id( $main );
		$product->set_gallery_image_ids( array( $hidden, $shown ) );
		$product->save();

		$hide_source = static fn( $image, $attachment_id ) => $hidden === (int) $attachment_id ? false : $image;
		add_filter( 'wp_get_attachment_image_src', $hide_source, 10, 2 );
		$read        = $this->execute( 'woocommerce/products-query', array( 'id' => $product->get_id() ) )['products'][0];
		$this->execute(
			'woocommerce/product-update',
			array(
				'id'                => $product->get_id(),
				'featured_image_id' => $read['featured_image']['id'] ?? 0,
				'images'            => array_merge( array_column( $read['images'], 'id' ), array( $added ) ),
			)
		);
		remove_filter( 'wp_get_attachment_image_src', $hide_source, 10 );

		$this->assertSame( array( $hidden, $shown ), array_column( $read['images'], 'id' ) );

		$stored = wc_get_product( $product->get_id() );
		$this->assertSame( $main, (int) $stored->get_image_id() );
		$this->assertSame( array( $hidden, $shown, $added ), array_map( 'intval', $stored->get_gallery_image_ids() ) );
	}

	/**
	 * @testdox Should accept featured_image_id for a product type exactly when its filtered field list takes images.
	 */
	public function test_featured_image_id_follows_images_in_the_product_type_fields_filter(): void {
		$image   = $this->create_image( 'main.jpg' );
		$product = WC_Helper_Product::create_simple_product();
		$input   = array(
			'id'                => $product->get_id(),
			'featured_image_id' => $image,
		);

		$own_list = static fn( $fields, $type ) => ProductType::SIMPLE === $type ? array( 'name', 'images' ) : $fields;
		add_filter( 'woocommerce_ability_product_type_fields', $own_list, 10, 2 );
		try {
			$accepted = wp_get_ability( 'woocommerce/product-update' )->execute( $input );
		} finally {
			remove_filter( 'woocommerce_ability_product_type_fields', $own_list, 10 );
		}

		$no_images = static fn( $fields, $type ) => ProductType::SIMPLE === $type ? array_values( array_diff( $fields, array( 'images' ) ) ) : $fields;
		add_filter( 'woocommerce_ability_product_type_fields', $no_images, 10, 2 );
		try {
			$refused = wp_get_ability( 'woocommerce/product-update' )->execute( array_merge( $input, array( 'featured_image_id' => 0 ) ) );
		} finally {
			remove_filter( 'woocommerce_ability_product_type_fields', $no_images, 10 );
		}

		$this->assertNotWPError( $accepted );
		$this->assertSame( $image, $accepted['product']['featured_image']['id'] );
		$this->assertWPError( $refused );
		$this->assertSame( 'woocommerce_ability_field_unsupported', $refused->get_error_code() );
		$this->assertSame( $image, (int) wc_get_product( $product->get_id() )->get_image_id() );
	}

	/**
	 * @testdox Should change only the dimensions sent and remove a shipping class sent as an empty slug.
	 */
	public function test_update_changes_only_sent_dimensions(): void {
		$product = WC_Helper_Product::create_simple_product(
			true,
			array(
				'length'            => '10',
				'width'             => '20',
				'height'            => '30',
				'shipping_class_id' => wp_insert_term( 'Small', 'product_shipping_class' )['term_id'],
			)
		);

		$updated = $this->execute(
			'woocommerce/product-update',
			array(
				'id'             => $product->get_id(),
				'dimensions'     => array(
					'width'  => '25',
					'height' => '',
				),
				'shipping_class' => '',
			)
		)['product'];

		$this->assertSame( '10', $updated['dimensions']['length'] );
		$this->assertSame( '25', $updated['dimensions']['width'] );
		$this->assertSame( '', $updated['dimensions']['height'] );
		$this->assertSame( '', $updated['shipping_class'] );
	}

	/**
	 * @testdox Should end a sale at the end of the day in store time when the end date has no time.
	 */
	public function test_date_only_sale_end_lasts_the_whole_day(): void {
		update_option( 'timezone_string', 'Europe/Berlin' );

		$created = $this->execute(
			'woocommerce/product-create',
			array(
				'name'            => 'Sale tee',
				'regular_price'   => '20',
				'sale_price'      => '15',
				'date_on_sale_to' => '2030-06-30',
			)
		);

		$this->assertSame( '2030-06-30T23:59:59+02:00', $created['product']['date_on_sale_to'] );
	}

	/**
	 * @testdox Should accept the sale dates products-query returns, with their UTC offset, and keep the same instants.
	 */
	public function test_sale_dates_round_trip_with_offset(): void {
		update_option( 'timezone_string', 'Europe/Berlin' );

		$created = $this->execute(
			'woocommerce/product-create',
			array(
				'name'              => 'Sale tee',
				'regular_price'     => '20',
				'sale_price'        => '15',
				'date_on_sale_from' => '2030-01-01T09:00:00Z',
				'date_on_sale_to'   => '2030-01-31T23:59:59-05:00',
			)
		);
		$queried = $this->query_product( $created['product']['id'] );
		$updated = $this->execute(
			'woocommerce/product-update',
			array(
				'id'                => $created['product']['id'],
				'date_on_sale_from' => $queried['date_on_sale_from'],
				'date_on_sale_to'   => $queried['date_on_sale_to'],
			)
		);

		$this->assertSame( '2030-01-01T10:00:00+01:00', $queried['date_on_sale_from'] );
		$this->assertSame( '2030-02-01T05:59:59+01:00', $queried['date_on_sale_to'] );
		$this->assertSame( $queried['date_on_sale_from'], $updated['product']['date_on_sale_from'] );
		$this->assertSame( $queried['date_on_sale_to'], $updated['product']['date_on_sale_to'] );
	}

	/**
	 * @testdox Should remove the sale dates when an update sends them empty.
	 */
	public function test_empty_sale_dates_remove_them(): void {
		$created = $this->execute(
			'woocommerce/product-create',
			array(
				'name'              => 'Sale tee',
				'regular_price'     => '20',
				'sale_price'        => '15',
				'date_on_sale_from' => '2030-01-01',
				'date_on_sale_to'   => '2030-01-31',
			)
		);
		$this->execute(
			'woocommerce/product-update',
			array(
				'id'                => $created['product']['id'],
				'date_on_sale_from' => '',
				'date_on_sale_to'   => '',
			)
		);

		$stored = wc_get_product( $created['product']['id'] );
		$this->assertNull( $stored->get_date_on_sale_from() );
		$this->assertNull( $stored->get_date_on_sale_to() );
	}

	/**
	 * @testdox Should set catalog fields on a variable product and the fields its variations inherit.
	 */
	public function test_variable_product_fields(): void {
		$category       = wp_insert_term( 'Shirts', 'product_cat' )['term_id'];
		$shipping_class = wp_insert_term( 'Bulky', 'product_shipping_class' )['term_id'];
		$image          = $this->create_image( 'shirt.jpg' );

		$created = $this->execute(
			'woocommerce/product-create',
			array(
				'name'              => 'Shirt',
				'type'              => 'variable',
				'categories'        => array( $category ),
				'images'            => array( $image ),
				'featured'          => true,
				'tax_status'        => ProductTaxStatus::NONE,
				'tax_class'         => 'reduced-rate',
				'sold_individually' => true,
				'weight'            => '0.3',
				'shipping_class'    => 'bulky',
				'attributes'        => array(
					array(
						'name'    => 'Size',
						'options' => array( 'S', 'M' ),
					),
				),
				'variations'        => array(
					array(
						'attributes'    => array(
							array(
								'name'   => 'Size',
								'option' => 'S',
							),
						),
						'regular_price' => '10',
						'tax_class'     => 'zero-rate',
					),
				),
			)
		)['product'];

		$this->assertSame( array( $category ), array_column( $created['categories'], 'id' ) );
		$this->assertSame( array( $image ), array_column( $created['images'], 'id' ) );
		$this->assertTrue( $created['featured'] );
		$this->assertSame( ProductTaxStatus::NONE, $created['tax_status'] );

		$variation = wc_get_product( $created['variation_ids'][0] );

		$this->assertSame( 'zero-rate', $variation->get_tax_class( 'edit' ) );
		$this->assertSame( 'zero-rate', $variation->get_tax_class() );
		$updated = $this->execute(
			'woocommerce/product-update',
			array(
				'id'         => $created['id'],
				'variations' => array(
					array(
						'id'        => $variation->get_id(),
						'tax_class' => 'parent',
					),
				),
			)
		);
		$this->assertSame( 'parent', $updated['variations'][0]['tax_class'] );
		$variation = wc_get_product( $variation->get_id() );
		$this->assertSame( 'parent', $variation->get_tax_class( 'edit' ) );
		$this->assertSame( 'reduced-rate', $variation->get_tax_class() );
		$updated = $this->execute(
			'woocommerce/product-update',
			array(
				'id'        => $variation->get_id(),
				'tax_class' => 'zero-rate',
			)
		);
		$this->assertSame( 'zero-rate', $updated['product']['tax_class'] );
		$variation = wc_get_product( $variation->get_id() );
		$this->assertSame( 'zero-rate', $variation->get_tax_class( 'edit' ) );
		$this->assertSame( 'zero-rate', $variation->get_tax_class() );
		$updated = $this->execute(
			'woocommerce/product-update',
			array(
				'id'        => $variation->get_id(),
				'tax_class' => 'parent',
			)
		);
		$this->assertSame( 'parent', $updated['product']['tax_class'] );
		$this->assertSame( 'parent', $this->query_product( $variation->get_id() )['tax_class'] );
		$variation = wc_get_product( $variation->get_id() );
		$this->assertSame( 'parent', $variation->get_tax_class( 'edit' ) );
		$this->assertSame( 'reduced-rate', $variation->get_tax_class() );
		$this->assertSame( ProductTaxStatus::NONE, $variation->get_tax_status(), 'A variation reads its tax status from the parent.' );
		$this->assertTrue( $variation->get_sold_individually() );
		$this->assertSame( '0.3', $variation->get_weight() );
		$this->assertSame( $shipping_class, $variation->get_shipping_class_id() );
	}

	/**
	 * @testdox Should set and clear a variation's featured image directly or through its parent while preserving its gallery.
	 */
	public function test_edit_variation_featured_image(): void {
		$parent_image = $this->create_image( 'shirt.jpg' );
		$blue_image   = $this->create_image( 'blue.jpg' );
		$gallery      = $this->create_image( 'back.jpg' );
		$created      = $this->execute(
			'woocommerce/product-create',
			array(
				'type'              => 'variable',
				'name'              => 'Shirt',
				'featured_image_id' => $parent_image,
				'attributes'        => array(
					array(
						'name'    => 'Color',
						'options' => array( 'Blue' ),
					),
				),
				'variations'        => array(
					array(
						'attributes'        => array(
							array(
								'name'   => 'Color',
								'option' => 'Blue',
							),
						),
						'featured_image_id' => $blue_image,
					),
				),
			)
		);
		$variation_id = $created['variations'][0]['id'];
		$this->assertSame( $blue_image, $created['variations'][0]['featured_image']['id'] );

		$variation = wc_get_product( $variation_id );
		$variation->set_gallery_image_ids( array( $gallery ) );
		$variation->save();
		$updated = $this->execute(
			'woocommerce/product-update',
			array(
				'id'            => $variation_id,
				'regular_price' => '10',
			)
		);
		$this->assertSame( $blue_image, $updated['product']['featured_image']['id'] );

		$cleared = $this->execute(
			'woocommerce/product-update',
			array(
				'id'         => $created['product']['id'],
				'variations' => array(
					array(
						'id'                => $variation_id,
						'featured_image_id' => 0,
					),
				),
			)
		);
		$this->assertArrayNotHasKey( 'featured_image', $cleared['variations'][0] );
		$this->assertSame( array( $gallery ), array_column( $cleared['variations'][0]['images'], 'id' ) );
		$this->assertSame( $parent_image, (int) wc_get_product( $variation_id )->get_image_id() );

		$updated = $this->execute(
			'woocommerce/product-update',
			array(
				'id'                => $variation_id,
				'featured_image_id' => $parent_image,
			)
		);
		$this->assertSame( $parent_image, $updated['product']['featured_image']['id'], 'A variation can explicitly select the same image as its parent.' );
		$this->assertSame( array( $gallery ), array_column( $this->query_product( $variation_id )['images'], 'id' ) );
	}

	/**
	 * @testdox Should require read access to newly assigned product or variation images.
	 */
	public function test_image_writes_require_read_access_to_the_attachment(): void {
		$featured  = $this->create_image( 'front.jpg' );
		$gallery   = $this->create_image( 'back.jpg' );
		$private   = self::factory()->attachment->create_object(
			array(
				'file'           => 'private.jpg',
				'post_mime_type' => 'image/jpeg',
				'post_status'    => 'private',
				'post_author'    => self::$administrator_id,
			)
		);
		$parent    = WC_Helper_Product::create_variation_product();
		$variation = wc_get_product( $parent->get_children()[0] );
		foreach ( array( $parent, $variation ) as $product ) {
			$product->set_image_id( $featured );
			$product->set_gallery_image_ids( array( $gallery ) );
			$product->save();
		}

		$manager = self::factory()->user->create_and_get( array( 'role' => 'shop_manager' ) );
		$manager->add_cap( 'read_private_posts', false );
		wp_set_current_user( $manager->ID );
		$this->assertTrue( current_user_can( 'edit_post', $parent->get_id() ) );
		$this->assertFalse( current_user_can( 'read_post', $private ) );
		$this->assertTrue( current_user_can( 'read_post', $gallery ) );

		$parent_input     = array( 'id' => $parent->get_id() );
		$variation_input  = array( 'id' => $variation->get_id() );
		$restricted_field = array( 'featured_image_id' => $private );
		$inputs           = array(
			$variation_input + $restricted_field,
			$parent_input + array( 'variations' => array( $variation_input + $restricted_field ) ),
			$parent_input + $restricted_field,
			$parent_input + array( 'images' => array( $featured, $private ) ),
		);
		foreach ( $inputs as $input ) {
			$result = wp_get_ability( 'woocommerce/product-update' )->execute( $input );
			$this->assertWPError( $result );
			$this->assertSame( 'woocommerce_product_image_invalid', $result->get_error_code() );
		}
		foreach ( array( $parent, $variation ) as $product ) {
			$stored = wc_get_product( $product->get_id() );
			$this->assertSame( $featured, (int) $stored->get_image_id( 'edit' ) );
			$this->assertSame( array( $gallery ), array_map( 'intval', $stored->get_gallery_image_ids( 'edit' ) ) );
		}

		$updated = $this->execute( 'woocommerce/product-update', $variation_input + array( 'featured_image_id' => $gallery ) );
		$this->assertSame( $gallery, $updated['product']['featured_image']['id'] );
		$cleared = $this->execute( 'woocommerce/product-update', $variation_input + array( 'featured_image_id' => 0 ) );
		$this->assertArrayNotHasKey( 'featured_image', $cleared['product'] );
		$this->assertSame( array( $gallery ), array_column( $cleared['product']['images'], 'id' ) );
	}

	/**
	 * @testdox A product editor can reorder or swap images already assigned to the same product.
	 */
	public function test_existing_image_permissions_are_scoped_to_the_product(): void {
		$parent = WC_Helper_Product::create_variation_product();
		$parent->set_status( 'draft' );
		$parent->save();

		$attachment = array(
			'post_mime_type' => 'image/jpeg',
			'post_parent'    => $parent->get_id(),
			'post_status'    => 'inherit',
			'post_author'    => self::$administrator_id,
		);
		$featured   = self::factory()->attachment->create_object( array( 'file' => 'featured.jpg' ) + $attachment );
		$gallery    = self::factory()->attachment->create_object( array( 'file' => 'gallery.jpg' ) + $attachment );
		$public     = $this->create_image( 'public.jpg' );
		$parent->set_image_id( $featured );
		$parent->set_gallery_image_ids( array( $gallery, $public ) );
		$parent->save();

		$manager = self::factory()->user->create_and_get( array( 'role' => 'shop_manager' ) );
		$manager->add_cap( 'edit_others_posts', false );
		wp_set_current_user( $manager->ID );
		$this->assertTrue( current_user_can( 'edit_post', $parent->get_id() ) );
		$this->assertFalse( current_user_can( 'read_post', $featured ) );
		$this->assertFalse( current_user_can( 'read_post', $gallery ) );

		$input     = array( 'id' => $parent->get_id() );
		$product   = $this->query_product( $parent->get_id() );
		$reordered = array_reverse( array_column( $product['images'], 'id' ) );
		$this->execute(
			'woocommerce/product-update',
			$input + array(
				'featured_image_id' => $product['featured_image']['id'],
				'images'            => $reordered,
			)
		);
		$stored = wc_get_product( $parent->get_id() );
		$this->assertSame( $featured, (int) $stored->get_image_id( 'edit' ) );
		$this->assertSame( array( $public, $gallery ), array_map( 'intval', $stored->get_gallery_image_ids( 'edit' ) ) );

		$variation_id = $parent->get_children()[0];
		$variation    = wc_get_product( $variation_id );
		$this->assertSame( $featured, (int) $variation->get_image_id() );
		$this->assertSame( 0, (int) $variation->get_image_id( 'edit' ) );
		$child_input = array(
			'id'                => $variation_id,
			'featured_image_id' => $featured,
		);
		foreach ( array(
			$child_input,
			$input + array( 'variations' => array( $child_input ) ),
		) as $update ) {
			$result = wp_get_ability( 'woocommerce/product-update' )->execute( $update );
			$this->assertWPError( $result );
			$this->assertSame( 'woocommerce_product_image_invalid', $result->get_error_code() );
		}

		$this->execute(
			'woocommerce/product-update',
			$input + array(
				'featured_image_id' => $gallery,
				'images'            => array( $public, $featured ),
			)
		);
		$stored = wc_get_product( $parent->get_id() );
		$this->assertSame( $gallery, (int) $stored->get_image_id( 'edit' ) );
		$this->assertSame( array( $public, $featured ), array_map( 'intval', $stored->get_gallery_image_ids( 'edit' ) ) );
	}

	/**
	 * @testdox Should set and read back the GTIN of a product and of its variations.
	 */
	public function test_global_unique_id_round_trips(): void {
		$created = $this->execute(
			'woocommerce/product-create',
			array(
				'name'             => 'Mug',
				'global_unique_id' => '4006381333931',
			)
		)['product'];

		$this->assertSame( '4006381333931', $this->query_product( $created['id'] )['global_unique_id'] );

		$updated = $this->execute(
			'woocommerce/product-update',
			array(
				'id'               => $created['id'],
				'global_unique_id' => '978-3-16-148410-X',
			)
		)['product'];

		$this->assertSame( '978-3-16-148410-X', $updated['global_unique_id'] );

		$variable = $this->execute(
			'woocommerce/product-create',
			array(
				'name'             => 'Cap',
				'type'             => 'variable',
				'global_unique_id' => '0012345678905',
				'attributes'       => array(
					array(
						'name'    => 'Size',
						'options' => array( 'S', 'M' ),
					),
				),
				'variations'       => array(
					array(
						'attributes'       => array(
							array(
								'name'   => 'Size',
								'option' => 'S',
							),
						),
						'global_unique_id' => '0012345678912',
					),
				),
			)
		)['product'];

		$this->assertSame( '0012345678905', $variable['global_unique_id'] );
		$this->assertSame( '0012345678912', $this->query_product( $variable['variation_ids'][0] )['global_unique_id'] );
	}

	/**
	 * @testdox Should set, read back and clear the MPN of a product and of its variations, without uniqueness or inheritance.
	 */
	public function test_mpn_round_trips(): void {
		$variation = static fn( string $option, array $fields ): array => array_merge(
			array(
				'attributes' => array(
					array(
						'name'   => 'Size',
						'option' => $option,
					),
				),
			),
			$fields
		);
		$product   = $this->execute(
			'woocommerce/product-create',
			array(
				'name'       => 'Cap',
				'type'       => 'variable',
				'mpn'        => 'Cap/X-1',
				'attributes' => array(
					array(
						'name'    => 'Size',
						'options' => array( 'S', 'M' ),
					),
				),
				'variations' => array(
					$variation( 'S', array( 'mpn' => 'Cap/X-1' ) ),
					$variation( 'M', array() ),
				),
			)
		)['product'];

		$ids      = array( $product['id'], ...$product['variation_ids'] );
		$expected = array_combine( $ids, array( 'Cap/X-1', 'Cap/X-1', '' ) );
		$get_mpns = fn(): array => array_combine( $ids, array_map( fn( int $id ): string => $this->query_product( $id )['mpn'], $ids ) );
		$this->assertSame( 'Cap/X-1', $product['mpn'] );
		$this->assertSame( $expected, $get_mpns() );

		foreach ( array_slice( $ids, 0, 2 ) as $id ) {
			foreach ( array( 'Cap/X-2', '' ) as $mpn ) {
				$updated = $this->execute(
					'woocommerce/product-update',
					array(
						'id'  => $id,
						'mpn' => $mpn,
					)
				)['product'];

				$expected[ $id ] = $mpn;
				$this->assertSame( $mpn, $updated['mpn'] );
				$this->assertSame( $expected, $get_mpns() );
			}
		}
	}

	/**
	 * @testdox Should refuse a GTIN that another product has, that a variation repeats, or that has letters.
	 */
	public function test_rejects_duplicate_or_invalid_global_unique_id(): void {
		$taken = WC_Helper_Product::create_simple_product();
		$taken->set_global_unique_id( '4006381333931' );
		$taken->save();
		$product = WC_Helper_Product::create_simple_product();

		$duplicate = wp_get_ability( 'woocommerce/product-update' )->execute(
			array(
				'id'               => $product->get_id(),
				'global_unique_id' => '4006381333931',
			)
		);

		$this->assertWPError( $duplicate );
		$this->assertSame( 'product_invalid_global_unique_id', $duplicate->get_error_code() );
		$this->assertSame( '', wc_get_product( $product->get_id() )->get_global_unique_id() );

		$letters = wp_get_ability( 'woocommerce/product-update' )->execute(
			array(
				'id'               => $product->get_id(),
				'global_unique_id' => 'ABC123',
			)
		);

		$this->assertWPError( $letters );

		$misplaced_x = wp_get_ability( 'woocommerce/product-update' )->execute(
			array(
				'id'               => $product->get_id(),
				'global_unique_id' => '08044X2957',
			)
		);

		$this->assertWPError( $misplaced_x );
		$this->assertSame( 'product_invalid_global_unique_id_format', $misplaced_x->get_error_code() );

		$product->set_global_unique_id( '5901234123457' );
		$product->save();
		foreach ( array( "\n", "5901234123464\n" ) as $newline ) {
			$result = wp_get_ability( 'woocommerce/product-update' )->execute(
				array(
					'id'               => $product->get_id(),
					'global_unique_id' => $newline,
				)
			);

			$this->assertWPError( $result );
			$this->assertSame( '5901234123457', wc_get_product( $product->get_id() )->get_global_unique_id() );
		}

		$size      = static fn( string $option ): array => array(
			array(
				'name'   => 'Size',
				'option' => $option,
			),
		);
		$repeating = wp_get_ability( 'woocommerce/product-create' )->execute(
			array(
				'name'             => 'Cap',
				'type'             => 'variable',
				'global_unique_id' => '0012345678905',
				'attributes'       => array(
					array(
						'name'    => 'Size',
						'options' => array( 'S', 'M' ),
					),
				),
				'variations'       => array(
					array(
						'attributes'       => $size( 'S' ),
						'global_unique_id' => '0012345678912',
					),
					array(
						'attributes'       => $size( 'M' ),
						'global_unique_id' => '0012345678905',
					),
				),
			)
		);

		$this->assertWPError( $repeating );
		$this->assertSame( 'woocommerce_product_variation_global_unique_id_duplicate', $repeating->get_error_code() );

		$mixed_case = wp_get_ability( 'woocommerce/product-create' )->execute(
			array(
				'name'       => 'Book',
				'type'       => 'variable',
				'attributes' => array(
					array(
						'name'    => 'Size',
						'options' => array( 'S', 'M' ),
					),
				),
				'variations' => array(
					array(
						'attributes'       => $size( 'S' ),
						'global_unique_id' => '080442957X',
					),
					array(
						'attributes'       => $size( 'M' ),
						'global_unique_id' => '080442957x',
					),
				),
			)
		);

		$this->assertWPError( $mixed_case, 'An ISBN-10 check digit X is the same in either case.' );
		$this->assertSame( 'woocommerce_product_variation_global_unique_id_duplicate', $mixed_case->get_error_code() );
	}

	/**
	 * @testdox Should turn a simple product into a variable one with global attributes and priced variations, and keep its ID.
	 */
	public function test_update_turns_a_simple_product_into_a_variable_one(): void {
		$product = WC_Helper_Product::create_simple_product( true, array( 'sku' => 'tee' ) );
		$size    = WC_Helper_Product::create_attribute( 'size', array( 'small', 'large' ) );
		$color   = WC_Helper_Product::create_attribute( 'color', array( 'red', 'blue' ) );
		$items   = array();
		$prices  = array( '11.00', '12.00', '13.00', '14.00' );
		foreach ( array( 'small', 'large' ) as $size_slug ) {
			foreach ( array( 'red', 'blue' ) as $color_slug ) {
				$items[] = array(
					'attributes'    => array(
						array(
							'id'     => $size['attribute_id'],
							'option' => $size_slug,
						),
						array(
							'id'     => $color['attribute_id'],
							'option' => $color_slug,
						),
					),
					'regular_price' => $prices[ count( $items ) ],
				);
			}
		}

		$updated = $this->execute(
			'woocommerce/product-update',
			array(
				'id'         => $product->get_id(),
				'type'       => 'variable',
				'attributes' => array(
					array(
						'id'      => $size['attribute_id'],
						'options' => array( 'small', 'large' ),
					),
					array(
						'id'      => $color['attribute_id'],
						'options' => array( 'red', 'blue' ),
					),
				),
				'variations' => $items,
			)
		)['product'];

		$this->assertSame( $product->get_id(), $updated['id'] );
		$this->assertSame( 'variable', $updated['type'] );
		$this->assertCount( 4, $updated['variation_ids'] );
		$this->assertSame( 'tee', $updated['sku'] );

		$variable = wc_get_product( $product->get_id() );
		$this->assertInstanceOf( \WC_Product_Variable::class, $variable );
		$this->assertSame( array( '11.00', '12.00', '13.00', '14.00' ), array_values( $variable->get_variation_prices()['regular_price'] ) );
		$this->assertSame( '', get_post_meta( $product->get_id(), '_regular_price', true ), 'The old price of the simple product should be gone.' );
		$this->assertSame( array( '11.00', '12.00', '13.00', '14.00' ), get_post_meta( $product->get_id(), '_price', false ) );
	}

	/**
	 * @testdox Should turn a $source product into a variable one with a variation, and keep its ID.
	 *
	 * @testWith ["grouped"]
	 *           ["external"]
	 *
	 * @param string $source Product type before the change.
	 */
	public function test_update_turns_a_grouped_or_external_product_into_a_variable_one( string $source ): void {
		$product = 'grouped' === $source ? WC_Helper_Product::create_grouped_product() : WC_Helper_Product::create_external_product();

		$updated = $this->execute(
			'woocommerce/product-update',
			array(
				'id'         => $product->get_id(),
				'type'       => 'variable',
				'attributes' => array(
					array(
						'name'    => 'Size',
						'options' => array( 'S', 'M' ),
					),
				),
				'variations' => array(
					array(
						'attributes'    => array(
							array(
								'name'   => 'Size',
								'option' => 'S',
							),
						),
						'regular_price' => '20',
					),
				),
			)
		)['product'];

		$this->assertSame( $product->get_id(), $updated['id'] );
		$this->assertSame( 'variable', $updated['type'] );
		$this->assertCount( 1, $updated['variation_ids'] );
		$this->assertSame( array( '20' ), get_post_meta( $product->get_id(), '_price', false ) );
	}

	/**
	 * @testdox Should clear the old price and sale dates when a simple product becomes variable without variations.
	 */
	public function test_update_to_variable_without_variations_clears_the_old_price(): void {
		global $wpdb;

		$product = WC_Helper_Product::create_simple_product(
			true,
			array(
				'regular_price'     => '10',
				'sale_price'        => '8',
				'date_on_sale_from' => '2020-01-01',
				'date_on_sale_to'   => '2040-01-01',
			)
		);

		$updated = $this->execute(
			'woocommerce/product-update',
			array(
				'id'   => $product->get_id(),
				'type' => 'variable',
			)
		)['product'];

		$this->assertSame( 'variable', $updated['type'] );
		foreach ( array( '_price', '_regular_price', '_sale_price' ) as $meta_key ) {
			$this->assertFalse( metadata_exists( 'post', $product->get_id(), $meta_key ), "$meta_key should be gone." );
		}
		$this->assertEmpty( get_post_meta( $product->get_id(), '_sale_price_dates_from', true ) );
		$this->assertEmpty( get_post_meta( $product->get_id(), '_sale_price_dates_to', true ) );
		$lookup = $wpdb->get_row( $wpdb->prepare( "SELECT min_price, max_price FROM {$wpdb->wc_product_meta_lookup} WHERE product_id = %d", $product->get_id() ), ARRAY_A );
		$this->assertArrayHasKey( 'min_price', $lookup );
		$this->assertArrayHasKey( 'max_price', $lookup );
		$this->assertNull( $lookup['min_price'] );
		$this->assertNull( $lookup['max_price'] );
	}

	/**
	 * @testdox Should turn a variable product into a simple one, keep its ID and delete its variations.
	 */
	public function test_update_turns_a_variable_product_into_a_simple_one(): void {
		$variable   = WC_Helper_Product::create_variation_product();
		$variations = $variable->get_children();

		$updated = $this->execute(
			'woocommerce/product-update',
			array(
				'id'            => $variable->get_id(),
				'type'          => 'simple',
				'regular_price' => '15',
			)
		);

		$this->assertGreaterThanOrEqual( 2, count( $variations ) );
		$this->assertSame( $variable->get_id(), $updated['product']['id'] );
		$this->assertSame( 'simple', $updated['product']['type'] );
		$this->assertSame( '15', $updated['product']['regular_price'] );
		$this->assertSame( array(), $updated['product']['variation_ids'] );
		$this->assertSame( array(), $updated['variations'] );
		foreach ( $variations as $variation_id ) {
			$this->assertNull( get_post( $variation_id ), "Variation $variation_id should be deleted." );
		}
	}

	/**
	 * @testdox Should drop the variation prices from the price lookup when a variable product becomes $type without a price.
	 *
	 * @testWith ["simple"]
	 *           ["external"]
	 *           ["grouped"]
	 *
	 * @param string $type New product type.
	 */
	public function test_change_out_of_variable_drops_the_variation_prices( string $type ): void {
		global $wpdb;

		$items  = array();
		$prices = array(
			'S' => '11',
			'M' => '12',
		);
		foreach ( $prices as $option => $price ) {
			$items[] = array(
				'attributes'    => array(
					array(
						'name'   => 'Size',
						'option' => $option,
					),
				),
				'regular_price' => $price,
			);
		}
		$created  = $this->execute(
			'woocommerce/product-create',
			array(
				'name'       => 'Shirt',
				'type'       => 'variable',
				'attributes' => array(
					array(
						'name'    => 'Size',
						'options' => array( 'S', 'M' ),
					),
				),
				'variations' => $items,
			)
		);
		$variable = wc_get_product( $created['product']['id'] );

		$this->execute(
			'woocommerce/product-update',
			array(
				'id'   => $variable->get_id(),
				'type' => $type,
			)
		);

		$this->assertEmpty( array_filter( get_post_meta( $variable->get_id(), '_price', false ), 'strlen' ) );
		$this->assertLessThanOrEqual( 1, count( get_post_meta( $variable->get_id(), '_price', false ) ) );
		$lookup = $wpdb->get_row( $wpdb->prepare( "SELECT min_price, max_price FROM {$wpdb->wc_product_meta_lookup} WHERE product_id = %d", $variable->get_id() ), ARRAY_A );
		$this->assertEmpty( (float) $lookup['min_price'] );
		$this->assertEmpty( (float) $lookup['max_price'] );
	}

	/**
	 * @testdox Should take the grouped prices from the children when a grouped product goes to variable and back.
	 */
	public function test_grouped_to_variable_and_back_syncs_the_grouped_prices(): void {
		global $wpdb;

		$grouped = WC_Helper_Product::create_grouped_product();
		$prices  = array_map( static fn( int $id ) => (float) wc_get_product( $id )->get_price(), $grouped->get_children() );

		$this->execute(
			'woocommerce/product-update',
			array(
				'id'         => $grouped->get_id(),
				'type'       => 'variable',
				'attributes' => array(
					array(
						'name'    => 'Size',
						'options' => array( 'S' ),
					),
				),
				'variations' => array(
					array(
						'attributes'    => array(
							array(
								'name'   => 'Size',
								'option' => 'S',
							),
						),
						'regular_price' => '99',
					),
				),
			)
		);
		$this->execute(
			'woocommerce/product-update',
			array(
				'id'   => $grouped->get_id(),
				'type' => 'grouped',
			)
		);

		$lookup = $wpdb->get_row( $wpdb->prepare( "SELECT min_price, max_price FROM {$wpdb->wc_product_meta_lookup} WHERE product_id = %d", $grouped->get_id() ), ARRAY_A );
		$this->assertSame( min( $prices ), (float) $lookup['min_price'] );
		$this->assertSame( max( $prices ), (float) $lookup['max_price'] );
	}

	/**
	 * @testdox Should answer the permission check without an error for a variation ID or a type that is not a string.
	 */
	public function test_permission_check_with_a_variation_id_or_a_bad_type(): void {
		$variable  = $this->create_single_variation_product();
		$variation = $variable->get_children()[0];
		$deny      = static fn( $caps, $cap ) => 'delete_post' === $cap ? array( 'do_not_allow' ) : $caps;

		add_filter( 'map_meta_cap', $deny, 10, 2 );
		$from_variation = ProductUpdate::can_update_product(
			array(
				'id'   => $variation,
				'type' => 'simple',
			)
		);
		$bad_type       = ProductUpdate::can_update_product(
			array(
				'id'   => $variable->get_id(),
				'type' => array( 'simple' ),
			)
		);
		remove_filter( 'map_meta_cap', $deny, 10 );

		$this->assertTrue( $from_variation, 'load() refuses the type change of a variation, so the check needs no delete permission.' );
		$this->assertTrue( $bad_type, 'The schema refuses a type that is not a string.' );
	}

	/**
	 * @testdox Should require the delete permission for a type change that deletes variations.
	 */
	public function test_type_change_that_deletes_variations_requires_the_delete_permission(): void {
		$variable = $this->create_single_variation_product();
		$simple   = WC_Helper_Product::create_simple_product();
		$deny     = static fn( $caps, $cap ) => 'delete_post' === $cap ? array( 'do_not_allow' ) : $caps;

		add_filter( 'map_meta_cap', $deny, 10, 2 );
		$refused = wp_get_ability( 'woocommerce/product-update' )->execute(
			array(
				'id'   => $variable->get_id(),
				'type' => 'simple',
			)
		);
		$allowed = ProductUpdate::can_update_product(
			array(
				'id'   => $simple->get_id(),
				'type' => 'external',
			)
		);
		remove_filter( 'map_meta_cap', $deny, 10 );

		$this->assertWPError( $refused );
		$this->assertSame( 'ability_invalid_permissions', $refused->get_error_code() );
		$this->assertTrue( $allowed, 'A type change that deletes nothing needs only the edit permission.' );
		$this->assertSame( 'variable', wc_get_product( $variable->get_id() )->get_type() );
		$this->assertNotEmpty( wc_get_product( $variable->get_id() )->get_children() );
	}

	/**
	 * @testdox Should keep the variations when the save of a type change fails.
	 */
	public function test_failed_type_change_keeps_the_variations(): void {
		$variable   = WC_Helper_Product::create_variation_product();
		$variations = $variable->get_children();
		$fail       = static function () {
			throw new \Exception( 'Save failed.' );
		};

		add_action( 'woocommerce_product_type_changed', $fail, 20 );
		$failed = wp_get_ability( 'woocommerce/product-update' )->execute(
			array(
				'id'   => $variable->get_id(),
				'type' => 'simple',
			)
		);
		remove_action( 'woocommerce_product_type_changed', $fail, 20 );

		$this->assertWPError( $failed );
		$this->assertSame( 'woocommerce_product_update_failed', $failed->get_error_code() );
		$this->assertSame( 'variable', wc_get_product( $variable->get_id() )->get_type() );
		foreach ( $variations as $variation_id ) {
			$this->assertInstanceOf( \WC_Product_Variation::class, wc_get_product( $variation_id ) );
		}
	}

	/**
	 * @testdox Should roll back a type change when WordPress refuses to delete a variation.
	 */
	public function test_type_change_rolls_back_when_a_variation_delete_is_refused(): void {
		$variable   = WC_Helper_Product::create_variation_product();
		$variations = $variable->get_children();
		add_filter( 'pre_delete_post', '__return_false' );

		$failed = wp_get_ability( 'woocommerce/product-update' )->execute(
			array(
				'id'   => $variable->get_id(),
				'type' => 'simple',
			)
		);

		$this->assertWPError( $failed );
		$this->assertSame( 'woocommerce_product_update_failed', $failed->get_error_code() );
		$this->assertSame( 'variable', wc_get_product( $variable->get_id() )->get_type() );
		$this->assertSame( $variations, wc_get_product( $variable->get_id() )->get_children() );
	}

	/**
	 * @testdox Should refuse a type change of a variation, variations sent with a change that deletes them, and a simple-product price on a variable product.
	 */
	public function test_update_refuses_type_changes_that_cannot_work(): void {
		$variable = $this->create_single_variation_product();
		$simple   = WC_Helper_Product::create_simple_product();
		$ability  = wp_get_ability( 'woocommerce/product-update' );

		$from_variation = $ability->execute(
			array(
				'id'   => $variable->get_children()[0],
				'type' => 'simple',
			)
		);
		$with_items     = $ability->execute(
			array(
				'id'         => $variable->get_id(),
				'type'       => 'simple',
				'variations' => array( array( 'regular_price' => '1' ) ),
			)
		);
		$price          = $ability->execute(
			array(
				'id'            => $simple->get_id(),
				'type'          => 'variable',
				'regular_price' => '20',
			)
		);

		$this->assertSame( 'woocommerce_product_type_unsupported', $from_variation->get_error_code() );
		$this->assertSame( 'woocommerce_product_type_unsupported', $with_items->get_error_code() );
		$this->assertSame( 'woocommerce_ability_field_unsupported', $price->get_error_code() );
		$this->assertSame( 'simple', wc_get_product( $simple->get_id() )->get_type() );
		$this->assertNotEmpty( wc_get_product( $variable->get_id() )->get_children() );
	}

	/**
	 * @testdox Should change backorders and the low stock threshold, distinguishing zero from the store default.
	 */
	public function test_product_stock_settings(): void {
		$created = $this->execute(
			'woocommerce/product-create',
			array(
				'name'             => 'Shirt',
				'manage_stock'     => true,
				'backorders'       => 'notify',
				'low_stock_amount' => 5,
			)
		)['product'];
		$this->assertSame( 'notify', $created['backorders'] );
		$this->assertSame( 5, $created['low_stock_amount'] );

		$id = array( 'id' => $created['id'] );
		$this->execute(
			'woocommerce/product-update',
			$id + array(
				'backorders'       => 'yes',
				'low_stock_amount' => 0,
			)
		);
		$stored = $this->query_product( $created['id'] );
		$this->assertSame( 'yes', $stored['backorders'] );
		$this->assertSame( 0, $stored['low_stock_amount'] );

		$this->execute( 'woocommerce/product-update', $id + array( 'low_stock_amount' => null ) );
		$this->assertArrayNotHasKey( 'low_stock_amount', $this->query_product( $created['id'] ) );
	}

	/**
	 * @testdox Should allow clearing a saved threshold after the store stops tracking stock.
	 */
	public function test_clear_low_stock_amount_without_tracking(): void {
		$product = WC_Helper_Product::create_simple_product(
			true,
			array(
				'manage_stock'     => true,
				'low_stock_amount' => 5,
			)
		);
		update_option( 'woocommerce_manage_stock', 'no' );

		$id = array( 'id' => $product->get_id() );
		$this->assertSame( 5, $this->query_product( $product->get_id() )['low_stock_amount'] );
		$error = wp_get_ability( 'woocommerce/product-update' )->execute( $id + array( 'low_stock_amount' => 0 ) );
		$this->assertWPError( $error );
		$this->assertSame( 'woocommerce_ability_product_stock_management_required', $error->get_error_code() );

		$this->execute( 'woocommerce/product-update', $id + array( 'low_stock_amount' => null ) );
		$this->assertArrayNotHasKey( 'low_stock_amount', $this->query_product( $product->get_id() ) );
	}

	/**
	 * @testdox Should reject negative thresholds without clearing the saved threshold.
	 */
	public function test_negative_low_stock_amount_is_invalid(): void {
		$product = WC_Helper_Product::create_simple_product(
			true,
			array(
				'manage_stock'     => true,
				'low_stock_amount' => 5,
			)
		);
		$error   = wp_get_ability( 'woocommerce/product-update' )->execute(
			array(
				'id'               => $product->get_id(),
				'low_stock_amount' => -1,
			)
		);

		$this->assertWPError( $error );
		$this->assertStringContainsString( 'low_stock_amount', $error->get_error_message() );
		$this->assertSame( 5, $this->query_product( $product->get_id() )['low_stock_amount'] );
	}

	/**
	 * @testdox Should explain which stock field needs stock tracking.
	 *
	 * @testWith ["backorders", "notify"]
	 *           ["low_stock_amount", 5]
	 *
	 * @param string $field Stock field.
	 * @param mixed  $value Field value.
	 */
	public function test_stock_settings_require_tracking( string $field, $value ): void {
		$error = wp_get_ability( 'woocommerce/product-create' )->execute(
			array(
				'name' => 'Shirt',
				$field => $value,
			)
		);
		$this->assertWPError( $error );
		$this->assertSame( 400, $error->get_error_data()['status'] );
		$this->assertStringContainsString( $field, $error->get_error_message() );
		$this->assertStringContainsString( 'manage_stock', $error->get_error_message() );
	}

	/**
	 * @testdox Should set the stock of a variable product, which its variations use, and refuse a stock status for it.
	 */
	public function test_variable_product_stock_fields(): void {
		$created = $this->execute(
			'woocommerce/product-create',
			array(
				'name'           => 'Shirt',
				'type'           => 'variable',
				'manage_stock'   => true,
				'stock_quantity' => 5,
				'attributes'     => array(
					array(
						'name'    => 'Size',
						'options' => array( 'S' ),
					),
				),
				'variations'     => array(
					array(
						'attributes'    => array(
							array(
								'name'   => 'Size',
								'option' => 'S',
							),
						),
						'regular_price' => '10',
					),
				),
			)
		)['product'];

		$this->assertTrue( $created['manage_stock'] );
		$this->assertSame( 5, $created['stock_quantity'] );

		$updated = $this->execute(
			'woocommerce/product-update',
			array(
				'id'             => $created['id'],
				'stock_quantity' => 0,
			)
		)['product'];

		$variation = wc_get_product( $created['variation_ids'][0] );
		$this->assertSame( 0, $updated['stock_quantity'] );
		$this->assertSame( 'outofstock', $updated['stock_status'] );
		$this->assertSame( 0, $variation->get_stock_quantity(), 'A variation without its own stock uses the stock of the product.' );
		$this->assertFalse( $variation->is_in_stock() );

		$input = array(
			'id'         => $variation->get_id(),
			'backorders' => 'yes',
		);
		$error = wp_get_ability( 'woocommerce/product-update' )->execute( $input );
		$this->assertWPError( $error );
		$this->assertStringContainsString( 'manage_stock', $error->get_error_message() );

		$updated = $this->execute( 'woocommerce/product-update', $input + array( 'manage_stock' => true ) );
		$this->assertSame( 'yes', $updated['product']['backorders'] );

		$status = wp_get_ability( 'woocommerce/product-update' )->execute(
			array(
				'id'           => $created['id'],
				'stock_status' => 'instock',
			)
		);
		$this->assertWPError( $status );
		$this->assertSame( 'woocommerce_ability_field_unsupported', $status->get_error_code() );
	}

	/**
	 * @testdox Should accept sale dates and the tax status on external products, but not sold individually.
	 */
	public function test_external_product_fields(): void {
		$created = $this->execute(
			'woocommerce/product-create',
			array(
				'name'              => 'Affiliate tee',
				'type'              => 'external',
				'external_url'      => 'https://example.com/tee',
				'date_on_sale_from' => '2030-01-01',
				'tax_status'        => ProductTaxStatus::NONE,
			)
		);

		$this->assertSame( '2030-01-01T00:00:00+00:00', $created['product']['date_on_sale_from'] );
		$this->assertArrayNotHasKey( 'date_on_sale_to', $created['product'], 'A sale without an end date should omit it.' );
		$this->assertSame( ProductTaxStatus::NONE, $created['product']['tax_status'] );

		$rejected = wp_get_ability( 'woocommerce/product-create' )->execute(
			array(
				'name'              => 'Affiliate tee',
				'type'              => 'external',
				'sold_individually' => true,
			)
		);

		$this->assertWPError( $rejected );
		$this->assertSame( 'woocommerce_ability_field_unsupported', $rejected->get_error_code() );
	}

	/**
	 * @testdox Should reject shipping fields on an external product.
	 *
	 * @testWith ["weight", "1"]
	 *           ["shipping_class", "bulky"]
	 *
	 * @param string $field Shipping field.
	 * @param string $value Field value.
	 */
	public function test_external_product_rejects_shipping_fields( string $field, string $value ): void {
		$result = wp_get_ability( 'woocommerce/product-create' )->execute(
			array(
				'name' => 'Affiliate tee',
				'type' => 'external',
				$field => $value,
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_ability_field_unsupported', $result->get_error_code() );
	}

	/**
	 * @testdox Should reject unknown terms, non-image attachments, unknown shipping classes and impossible dates without saving.
	 */
	public function test_rejects_unknown_references(): void {
		$product = WC_Helper_Product::create_simple_product();
		$image   = $this->create_image( 'kept.jpg' );
		$product->set_image_id( $image );
		$product->save();
		$document = self::factory()->attachment->create_object(
			array(
				'file'           => 'manual.pdf',
				'post_mime_type' => 'application/pdf',
			)
		);

		$cases = array(
			'woocommerce_product_term_not_found'           => array( 'tags' => array( 999999 ) ),
			'woocommerce_product_image_invalid'            => array( 'images' => array( $document ) ),
			'woocommerce_product_shipping_class_not_found' => array( 'shipping_class' => 'missing' ),
			'woocommerce_product_date_invalid'             => array( 'date_on_sale_from' => '2030-02-30' ),
		);

		foreach ( $cases as $error_code => $input ) {
			$result = wp_get_ability( 'woocommerce/product-update' )->execute( array( 'id' => $product->get_id() ) + $input );

			$this->assertWPError( $result );
			$this->assertSame( $error_code, $result->get_error_code() );
		}

		$unknown_class = wp_get_ability( 'woocommerce/product-update' )->execute(
			array(
				'id'             => $product->get_id(),
				'shipping_class' => 'missing',
			)
		);
		$this->assertStringContainsString( '"missing"', $unknown_class->get_error_message() );

		$out_of_range_time = wp_get_ability( 'woocommerce/product-update' )->execute(
			array(
				'id'              => $product->get_id(),
				'date_on_sale_to' => '2030-01-31T24:00:00',
			)
		);
		$this->assertWPError( $out_of_range_time );

		$stored = wc_get_product( $product->get_id() );

		$this->assertSame( array(), $stored->get_tag_ids() );
		$this->assertSame( $image, (int) $stored->get_image_id() );
		$this->assertSame( 0, $stored->get_shipping_class_id() );
		$this->assertNull( $stored->get_date_on_sale_from() );
	}

	/**
	 * @testdox Should refuse to delete a product created at the ID after the permission check.
	 * @testWith [false]
	 *           [true]
	 *
	 * @param bool $force Whether to delete permanently.
	 */
	public function test_delete_refuses_product_created_after_permission_check( bool $force ): void {
		$product_id = $this->create_product_on_permission_check();
		wp_set_current_user( $this->create_user_with_caps( array( 'read_private_products', 'delete_products', 'delete_others_products' ) ) );

		$result = wp_get_ability( 'woocommerce/product-delete' )->execute(
			array(
				'id'    => $product_id,
				'force' => $force,
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_product_forbidden', $result->get_error_code() );
		$this->assertSame( 'publish', get_post_status( $product_id ), 'The product should be neither trashed nor deleted.' );
	}

	/**
	 * @testdox Should refuse to update a product created at the ID after the permission check.
	 */
	public function test_update_refuses_product_created_after_permission_check(): void {
		$product_id = $this->create_product_on_permission_check();
		wp_set_current_user( $this->create_user_with_caps( array( 'read_private_products', 'edit_products', 'edit_others_products' ) ) );

		$result = wp_get_ability( 'woocommerce/product-update' )->execute(
			array(
				'id'   => $product_id,
				'name' => 'Changed',
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_product_forbidden', $result->get_error_code() );
		$this->assertSame( 'Raced', get_the_title( $product_id ), 'The product should not be changed.' );
	}

	/**
	 * @testdox Should require the delete permission for a type change on a product created at the ID after the permission check.
	 */
	public function test_update_type_change_refuses_product_created_after_permission_check(): void {
		$product_id = $this->create_product_on_permission_check( 'variable' );
		wp_set_current_user( $this->create_user_with_caps( array( 'read_private_products', 'edit_products', 'edit_others_products', 'edit_published_products' ) ) );

		$result = wp_get_ability( 'woocommerce/product-update' )->execute(
			array(
				'id'   => $product_id,
				'type' => 'simple',
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_product_forbidden', $result->get_error_code() );
		$this->assertStringContainsString( 'delete', $result->get_error_message() );
		$this->assertSame( 'variable', wc_get_product( $product_id )->get_type(), 'The product should keep its type.' );
		$this->assertCount( 1, wc_get_product( $product_id )->get_children(), 'The variation should not be deleted.' );
	}

	/**
	 * @testdox Should require the delete permission for variation deletes on a product created at the ID after the permission check.
	 */
	public function test_update_variation_delete_refuses_product_created_after_permission_check(): void {
		$product_id = $this->create_product_on_permission_check( 'variable' );
		wp_set_current_user( $this->create_user_with_caps( array( 'read_private_products', 'edit_products', 'edit_others_products', 'edit_published_products', 'delete_products', 'delete_others_products' ) ) );

		$result = wp_get_ability( 'woocommerce/product-update' )->execute(
			array(
				'id'         => $product_id,
				'variations' => array(
					array(
						'id'     => $product_id + 1,
						'delete' => true,
					),
				),
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_product_forbidden', $result->get_error_code() );
		$this->assertStringContainsString( 'delete', $result->get_error_message() );
		$this->assertCount( 1, wc_get_product( $product_id )->get_children(), 'The variation should not be deleted.' );
	}

	/**
	 * @testdox Should refuse to add a variation to a parent created at the ID after the permission check.
	 */
	public function test_create_variation_refuses_parent_created_after_permission_check(): void {
		$parent_id = $this->create_product_on_permission_check( 'variable' );
		wp_set_current_user( $this->create_user_with_caps( array( 'read_private_products', 'edit_products', 'edit_others_products', 'publish_products' ) ) );

		$result = wp_get_ability( 'woocommerce/product-create' )->execute(
			array(
				'type'      => 'variation',
				'parent_id' => $parent_id,
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_product_forbidden', $result->get_error_code() );
		$this->assertCount( 1, wc_get_product( $parent_id )->get_children(), 'The parent should get no new variation.' );
	}

	/**
	 * @testdox Should check a variation update against its parent after loading it.
	 */
	public function test_update_rechecks_a_variation_against_its_parent(): void {
		$user_id   = $this->create_user_with_caps( array( 'read_private_products', 'edit_products', 'edit_published_products' ) );
		$variable  = WC_Helper_Product::create_variation_product();
		$variation = $variable->get_children()[0];
		wp_update_post(
			array(
				'ID'          => $variable->get_id(),
				'post_author' => $user_id,
			)
		);
		wp_update_post(
			array(
				'ID'          => $variation,
				'post_author' => self::$administrator_id,
			)
		);
		wp_set_current_user( $user_id );

		$this->execute(
			'woocommerce/product-update',
			array(
				'id'            => $variation,
				'regular_price' => '12',
			)
		);

		$this->assertSame( '12', wc_get_product( $variation )->get_regular_price() );
	}

	/**
	 * @testdox Should recheck a variation whose post parent is not a product against the variation itself.
	 */
	public function test_update_rechecks_a_variation_with_a_non_product_parent_against_itself(): void {
		$user_id   = $this->create_user_with_caps( array( 'read_private_products', 'edit_products', 'edit_published_products', 'edit_pages', 'edit_published_pages' ) );
		$page_id   = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_author' => $user_id,
			)
		);
		$variation = new \WC_Product_Variation();
		$variation->set_regular_price( '10' );
		$variation = $variation->save();
		wp_update_post(
			array(
				'ID'          => $variation,
				'post_parent' => $page_id,
				'post_author' => self::$administrator_id,
			)
		);
		wp_set_current_user( $user_id );

		$result = wp_get_ability( 'woocommerce/product-update' )->execute(
			array(
				'id'            => $variation,
				'regular_price' => '12',
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_product_forbidden', $result->get_error_code() );
		$this->assertSame( '10', wc_get_product( $variation )->get_regular_price(), 'The variation should not be changed.' );
	}

	/**
	 * Reserve an ID that is no product yet, and create a published product of
	 * another author there once the permission check has passed. A variable
	 * product gets one variation, at the next ID.
	 *
	 * @param string $type Product type.
	 * @return int The reserved ID.
	 */
	private function create_product_on_permission_check( string $type = 'simple' ): int {
		$product_id = (int) self::factory()->post->create() + 1000;
		add_action(
			'wp_before_execute_ability',
			static function () use ( $product_id, $type ) {
				wp_insert_post(
					array(
						'import_id'   => $product_id,
						'post_type'   => 'product',
						'post_status' => 'publish',
						'post_title'  => 'Raced',
						'post_author' => self::$administrator_id,
					)
				);
				wp_set_object_terms( $product_id, $type, 'product_type' );
				if ( 'variable' === $type ) {
					wp_insert_post(
						array(
							'import_id'   => $product_id + 1,
							'post_type'   => 'product_variation',
							'post_status' => 'publish',
							'post_parent' => $product_id,
							'post_author' => self::$administrator_id,
						)
					);
				}
			}
		);

		return $product_id;
	}

	/**
	 * Term fields of the product abilities, with their taxonomy and whether the value clears the terms.
	 *
	 * @return array<string, array{0: string, 1: string, 2: bool}>
	 */
	public function provide_term_fields(): array {
		return array(
			'categories'              => array( 'categories', 'product_cat', false ),
			'tags'                    => array( 'tags', 'product_tag', false ),
			'brands'                  => array( 'brands', 'product_brand', false ),
			'shipping class'          => array( 'shipping_class', 'product_shipping_class', false ),
			'clearing categories'     => array( 'categories', 'product_cat', true ),
			'clearing shipping class' => array( 'shipping_class', 'product_shipping_class', true ),
		);
	}

	/**
	 * @testdox Should refuse to update a product's terms for a user who may edit it but not assign terms.
	 * @dataProvider provide_term_fields
	 *
	 * @param string $field    Input field.
	 * @param string $taxonomy Taxonomy of the field.
	 * @param bool   $clear    Whether the value clears the terms.
	 */
	public function test_update_requires_the_assign_terms_permission_for_term_fields( string $field, string $taxonomy, bool $clear ): void {
		$product = WC_Helper_Product::create_simple_product();
		$term    = get_term( wp_insert_term( 'Assigned', $taxonomy )['term_id'], $taxonomy );
		wp_set_object_terms( $product->get_id(), array( $term->term_id ), $taxonomy );
		if ( $clear ) {
			$value = 'shipping_class' === $field ? '' : array();
		} else {
			$other = get_term( wp_insert_term( 'Other', $taxonomy )['term_id'], $taxonomy );
			$value = 'shipping_class' === $field ? $other->slug : array( $other->term_id );
		}
		wp_set_current_user( $this->create_user_with_caps( array( 'read_private_products', 'edit_products', 'edit_others_products', 'edit_published_products' ) ) );

		$result = wp_get_ability( 'woocommerce/product-update' )->execute(
			array(
				'id'   => $product->get_id(),
				$field => $value,
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_product_term_assign_forbidden', $result->get_error_code() );
		$this->assertSame( array( $field ), $result->get_error_data()['fields'], 'The error should name the refused field.' );
		$this->assertSame( array( $term->term_id ), wp_get_object_terms( $product->get_id(), $taxonomy, array( 'fields' => 'ids' ) ), 'The product should keep its terms.' );
	}

	/**
	 * @testdox Should let a user who may edit a product but not assign terms change its other fields.
	 */
	public function test_update_without_term_fields_needs_no_assign_terms_permission(): void {
		$product = WC_Helper_Product::create_simple_product();
		wp_set_current_user( $this->create_user_with_caps( array( 'read_private_products', 'edit_products', 'edit_others_products', 'edit_published_products' ) ) );

		$result = $this->execute(
			'woocommerce/product-update',
			array(
				'id'   => $product->get_id(),
				'name' => 'Renamed',
			)
		);

		$this->assertSame( 'Renamed', $result['product']['name'] );
	}

	/**
	 * @testdox Should let a user who may edit a product and assign terms update its categories.
	 */
	public function test_update_term_fields_with_the_assign_terms_permission(): void {
		$product  = WC_Helper_Product::create_simple_product();
		$category = wp_insert_term( 'Hoodies', 'product_cat' )['term_id'];
		wp_set_current_user( $this->create_user_with_caps( array( 'read_private_products', 'edit_products', 'edit_others_products', 'edit_published_products', 'assign_product_terms' ) ) );

		$this->execute(
			'woocommerce/product-update',
			array(
				'id'         => $product->get_id(),
				'categories' => array( $category ),
			)
		);

		$this->assertSame( array( $category ), wc_get_product( $product->get_id() )->get_category_ids() );
	}

	/**
	 * @testdox Should refuse to assign a term that a map_meta_cap filter keeps the user from assigning.
	 */
	public function test_update_honours_a_per_term_assign_restriction(): void {
		$product    = WC_Helper_Product::create_simple_product();
		$allowed    = wp_insert_term( 'Hoodies', 'product_cat' )['term_id'];
		$restricted = wp_insert_term( 'Clearance', 'product_cat' )['term_id'];
		$restrict   = static fn( $caps, $cap, $user_id, $args ) => 'assign_term' === $cap && isset( $args[0] ) && $restricted === $args[0] ? array( 'do_not_allow' ) : $caps;
		add_filter( 'map_meta_cap', $restrict, 10, 4 );

		$refused = wp_get_ability( 'woocommerce/product-update' )->execute(
			array(
				'id'         => $product->get_id(),
				'categories' => array( $allowed, $restricted ),
			)
		);
		$this->execute(
			'woocommerce/product-update',
			array(
				'id'         => $product->get_id(),
				'categories' => array( $allowed ),
			)
		);

		$this->assertWPError( $refused );
		$this->assertSame( 'woocommerce_product_term_assign_forbidden', $refused->get_error_code() );
		$this->assertSame( array( $allowed ), wc_get_product( $product->get_id() )->get_category_ids(), 'Only the call without the restricted term should save.' );
	}

	/**
	 * @testdox Should refuse to assign a shipping class that a map_meta_cap filter keeps the user from assigning.
	 */
	public function test_update_honours_a_per_term_assign_restriction_on_the_shipping_class(): void {
		$product    = WC_Helper_Product::create_simple_product();
		$restricted = get_term( wp_insert_term( 'Freight', 'product_shipping_class' )['term_id'], 'product_shipping_class' );
		$allowed    = get_term( wp_insert_term( 'Bulky', 'product_shipping_class' )['term_id'], 'product_shipping_class' );
		$restrict   = static fn( $caps, $cap, $user_id, $args ) => 'assign_term' === $cap && isset( $args[0] ) && $restricted->term_id === $args[0] ? array( 'do_not_allow' ) : $caps;
		add_filter( 'map_meta_cap', $restrict, 10, 4 );

		$refused = wp_get_ability( 'woocommerce/product-update' )->execute(
			array(
				'id'             => $product->get_id(),
				'shipping_class' => $restricted->slug,
			)
		);
		$this->execute(
			'woocommerce/product-update',
			array(
				'id'             => $product->get_id(),
				'shipping_class' => $allowed->slug,
			)
		);

		$this->assertWPError( $refused );
		$this->assertSame( 'woocommerce_product_term_assign_forbidden', $refused->get_error_code() );
		$this->assertSame( $allowed->term_id, wc_get_product( $product->get_id() )->get_shipping_class_id(), 'Only the call with the allowed shipping class should save.' );
	}

	/**
	 * @testdox Should refuse to create a product with categories for a user who may create products but not assign terms.
	 */
	public function test_create_requires_the_assign_terms_permission_for_term_fields(): void {
		$category = wp_insert_term( 'Hoodies', 'product_cat' )['term_id'];
		wp_set_current_user( $this->create_user_with_caps( array( 'read_private_products', 'edit_products', 'edit_others_products', 'publish_products' ) ) );

		$result = wp_get_ability( 'woocommerce/product-create' )->execute(
			array(
				'name'       => 'Hoodie',
				'categories' => array( $category ),
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_product_term_assign_forbidden', $result->get_error_code() );
		$this->assertSame( 0, get_term( $category, 'product_cat' )->count, 'No product should get the category.' );
	}

	/**
	 * @testdox Should let a user who may create products but not assign terms send empty term fields, which change nothing on create.
	 */
	public function test_create_accepts_empty_term_fields_without_the_assign_terms_permission(): void {
		wp_set_current_user( $this->create_user_with_caps( array( 'read_private_products', 'edit_products', 'edit_others_products', 'publish_products' ) ) );

		$created = $this->execute(
			'woocommerce/product-create',
			array(
				'name'           => 'Hoodie',
				'categories'     => array(),
				'tags'           => array(),
				'brands'         => array(),
				'shipping_class' => '',
			)
		)['product'];

		$this->assertSame( array( (int) get_option( 'default_product_cat' ) ), wc_get_product( $created['id'] )->get_category_ids(), 'The product should get the default category, as when categories is left out.' );
	}

	/**
	 * @testdox Should refuse a global attribute option that a map_meta_cap filter keeps the user from assigning.
	 */
	public function test_create_honours_a_per_term_assign_restriction_on_attribute_options(): void {
		$color      = WC_Helper_Product::create_attribute( 'color', array( 'red', 'blue' ) );
		$restricted = get_term_by( 'slug', 'red', 'pa_color' )->term_id;
		$restrict   = static fn( $caps, $cap, $user_id, $args ) => 'assign_term' === $cap && isset( $args[0] ) && $restricted === $args[0] ? array( 'do_not_allow' ) : $caps;
		add_filter( 'map_meta_cap', $restrict, 10, 4 );

		$result = wp_get_ability( 'woocommerce/product-create' )->execute(
			array(
				'name'       => 'Tee',
				'type'       => 'variable',
				'attributes' => array(
					array(
						'id'      => $color['attribute_id'],
						'options' => array( 'red', 'blue' ),
					),
				),
				'variations' => array(
					array(
						'attributes'    => array(
							array(
								'id'     => $color['attribute_id'],
								'option' => 'blue',
							),
						),
						'regular_price' => '10',
					),
				),
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_product_term_assign_forbidden', $result->get_error_code() );
		$this->assertSame( array( 'attributes' ), $result->get_error_data()['fields'] );
		$this->assertSame( 0, get_term( $restricted, 'pa_color' )->count, 'No product should get the restricted term.' );
	}

	/**
	 * @testdox Product update reports an unknown term ID as not found, not as a refused clear, for a user who may not assign terms.
	 */
	public function test_update_reports_an_unknown_term_id_as_not_found_without_the_assign_terms_permission(): void {
		$product = WC_Helper_Product::create_simple_product();
		wp_set_current_user( $this->create_user_with_caps( array( 'read_private_products', 'edit_products', 'edit_others_products', 'edit_published_products' ) ) );

		$result = wp_get_ability( 'woocommerce/product-update' )->execute(
			array(
				'id'         => $product->get_id(),
				'categories' => array( 999999 ),
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_product_term_not_found', $result->get_error_code() );
	}

	/**
	 * @testdox Should refuse a global attribute option that the save would create as a term for a user who may not assign terms.
	 */
	public function test_update_requires_the_assign_terms_permission_for_a_new_attribute_option(): void {
		$product = WC_Helper_Product::create_simple_product();
		$color   = WC_Helper_Product::create_attribute( 'color', array( 'red' ) );
		wp_set_current_user( $this->create_user_with_caps( array( 'read_private_products', 'edit_products', 'edit_others_products', 'edit_published_products' ) ) );

		$result = wp_get_ability( 'woocommerce/product-update' )->execute(
			array(
				'id'         => $product->get_id(),
				'type'       => 'variable',
				'attributes' => array(
					array(
						'id'      => $color['attribute_id'],
						'options' => array( 'green' ),
					),
				),
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_product_term_assign_forbidden', $result->get_error_code() );
		$this->assertFalse( get_term_by( 'slug', 'green', 'pa_color' ), 'The option should not become a term.' );
	}

	/**
	 * @testdox Product update refuses to drop a global attribute, which clears its terms, without the assign terms permission.
	 */
	public function test_update_requires_the_assign_terms_permission_to_drop_a_global_attribute(): void {
		list( $product, $term_ids ) = $this->create_variable_product_with_color();
		wp_set_current_user( $this->create_user_with_caps( array( 'read_private_products', 'edit_products', 'edit_others_products', 'edit_published_products' ) ) );

		$result = wp_get_ability( 'woocommerce/product-update' )->execute( $this->get_drop_color_input( $product ) );

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_product_term_assign_forbidden', $result->get_error_code() );
		$this->assertSame( array( 'attributes' ), $result->get_error_data()['fields'] );
		$this->assertSame( $term_ids, wp_get_object_terms( $product->get_id(), 'pa_color', array( 'fields' => 'ids' ) ) );
	}

	/**
	 * @testdox Product update drops a global attribute and clears its terms with the assign terms permission.
	 */
	public function test_update_drops_a_global_attribute_with_the_assign_terms_permission(): void {
		list( $product ) = $this->create_variable_product_with_color();
		wp_set_current_user( $this->create_user_with_caps( array( 'read_private_products', 'edit_products', 'edit_others_products', 'edit_published_products', 'assign_product_terms' ) ) );

		$this->execute( 'woocommerce/product-update', $this->get_drop_color_input( $product ) );

		$this->assertSame( array(), wp_get_object_terms( $product->get_id(), 'pa_color', array( 'fields' => 'ids' ) ) );
	}

	/**
	 * Product taxonomies a local attribute can be named after.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function provide_taxonomies_named_by_local_attributes(): array {
		return array(
			'categories' => array( 'product_cat' ),
			'tags'       => array( 'product_tag' ),
			'visibility' => array( 'product_visibility' ),
		);
	}

	/**
	 * @testdox Product update refuses to drop a local attribute named after a product taxonomy, which clears its terms, without the assign terms permission.
	 * @dataProvider provide_taxonomies_named_by_local_attributes
	 *
	 * @param string $taxonomy Taxonomy the attribute is named after.
	 */
	public function test_update_requires_the_assign_terms_permission_to_drop_a_local_attribute_named_after_a_taxonomy( string $taxonomy ): void {
		list( $product, $term_ids ) = $this->create_variable_product_with_local_attribute( $taxonomy );
		wp_set_current_user( $this->create_user_with_caps( array( 'read_private_products', 'edit_products', 'edit_others_products', 'edit_published_products' ) ) );

		$result = wp_get_ability( 'woocommerce/product-update' )->execute( $this->get_drop_color_input( $product ) );

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_product_term_assign_forbidden', $result->get_error_code() );
		$this->assertSame( array( 'attributes' ), $result->get_error_data()['fields'] );
		$this->assertEqualsCanonicalizing( $term_ids, wp_get_object_terms( $product->get_id(), $taxonomy, array( 'fields' => 'ids' ) ) );
	}

	/**
	 * @testdox Product update keeps a local attribute named after a product taxonomy without the assign terms permission.
	 * @dataProvider provide_taxonomies_named_by_local_attributes
	 *
	 * @param string $taxonomy Taxonomy the attribute is named after.
	 */
	public function test_update_keeps_a_local_attribute_named_after_a_taxonomy_without_the_assign_terms_permission( string $taxonomy ): void {
		list( $product, $term_ids ) = $this->create_variable_product_with_local_attribute( $taxonomy );
		wp_set_current_user( $this->create_user_with_caps( array( 'read_private_products', 'edit_products', 'edit_others_products', 'edit_published_products' ) ) );

		$this->execute(
			'woocommerce/product-update',
			array(
				'id'         => $product->get_id(),
				'attributes' => array(
					array(
						'name'    => $taxonomy,
						'options' => array( 'Big' ),
					),
				),
			)
		);

		$this->assertEqualsCanonicalizing( $term_ids, wp_get_object_terms( $product->get_id(), $taxonomy, array( 'fields' => 'ids' ) ) );
	}

	/**
	 * @testdox Product update drops a local attribute named after a taxonomy products don't use without that taxonomy's assign terms permission.
	 */
	public function test_update_drops_a_local_attribute_named_after_a_non_product_taxonomy(): void {
		$attribute = new \WC_Product_Attribute();
		$attribute->set_name( 'Category' );
		$attribute->set_options( array( 'Small' ) );
		$product = new \WC_Product_Variable();
		$product->set_name( 'Shirt' );
		$product->set_attributes( array( $attribute ) );
		$product->save();
		wp_set_current_user( $this->create_user_with_caps( array( 'read_private_products', 'edit_products', 'edit_others_products', 'edit_published_products', 'assign_product_terms' ) ) );

		$this->execute( 'woocommerce/product-update', $this->get_drop_color_input( $product ) );

		$this->assertSame( array( 'material' ), array_keys( wc_get_product( $product->get_id() )->get_attributes() ) );
	}

	/**
	 * @testdox Product update refuses to drop a global attribute with a non-Latin name, stored under an encoded key, without the assign terms permission.
	 */
	public function test_update_requires_the_assign_terms_permission_to_drop_a_non_latin_global_attribute(): void {
		list( $product, $term_ids, $taxonomy ) = $this->create_variable_product_with_global_attribute( 'размер' );
		wp_set_current_user( $this->create_user_with_caps( array( 'read_private_products', 'edit_products', 'edit_others_products', 'edit_published_products' ) ) );

		$result = wp_get_ability( 'woocommerce/product-update' )->execute( $this->get_drop_color_input( $product ) );

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_product_term_assign_forbidden', $result->get_error_code() );
		$this->assertSame( $term_ids, wp_get_object_terms( $product->get_id(), $taxonomy, array( 'fields' => 'ids' ) ) );
	}

	/**
	 * @testdox Product update keeps a global attribute with a non-Latin name for a user who may assign its terms one by one.
	 */
	public function test_update_keeps_a_non_latin_global_attribute_with_the_assign_term_permission(): void {
		list( $product, $term_ids, $taxonomy ) = $this->create_variable_product_with_global_attribute( 'размер' );
		wp_set_current_user( $this->create_user_with_caps( array( 'read_private_products', 'edit_products', 'edit_others_products', 'edit_published_products' ) ) );
		add_filter( 'map_meta_cap', static fn( array $caps, string $cap ) => 'assign_term' === $cap ? array( 'exist' ) : $caps, 10, 2 );

		$this->execute(
			'woocommerce/product-update',
			array(
				'id'         => $product->get_id(),
				'attributes' => array(
					array(
						'id'      => wc_attribute_taxonomy_id_by_name( $taxonomy ),
						'options' => array( get_term( $term_ids[0] )->slug ),
					),
				),
			)
		);

		$this->assertSame( $term_ids, wp_get_object_terms( $product->get_id(), $taxonomy, array( 'fields' => 'ids' ) ) );
	}

	/**
	 * A variable product with a global attribute set to its one term.
	 *
	 * @param string $name Attribute name.
	 * @return array{0: \WC_Product_Variable, 1: int[], 2: string} The product, the attribute's term IDs and its taxonomy.
	 */
	private function create_variable_product_with_global_attribute( string $name ): array {
		$created   = WC_Helper_Product::create_attribute( $name, array( 'one' ) );
		$attribute = new \WC_Product_Attribute();
		$attribute->set_id( $created['attribute_id'] );
		$attribute->set_name( $created['attribute_taxonomy'] );
		$attribute->set_options( $created['term_ids'] );
		$product = new \WC_Product_Variable();
		$product->set_name( 'Shirt' );
		$product->set_attributes( array( $attribute ) );
		$product->save();

		return array( $product, $created['term_ids'], $created['attribute_taxonomy'] );
	}

	/**
	 * A variable product with a local attribute named after a product taxonomy, and terms in that taxonomy.
	 *
	 * @param string $taxonomy `product_cat`, `product_tag` or `product_visibility`.
	 * @return array{0: \WC_Product_Variable, 1: int[]} The product and its term IDs in the taxonomy.
	 */
	private function create_variable_product_with_local_attribute( string $taxonomy ): array {
		$attribute = new \WC_Product_Attribute();
		$attribute->set_name( $taxonomy );
		$attribute->set_options( array( 'Small' ) );
		$product = new \WC_Product_Variable();
		$product->set_name( 'Shirt' );
		$product->set_attributes( array( $attribute ) );
		if ( 'product_visibility' === $taxonomy ) {
			$product->set_featured( true );
			$product->set_catalog_visibility( 'hidden' );
		} else {
			$term_ids = array( self::factory()->term->create( array( 'taxonomy' => $taxonomy ) ) );
			'product_cat' === $taxonomy ? $product->set_category_ids( $term_ids ) : $product->set_tag_ids( $term_ids );
		}
		$product->save();

		$term_ids = wp_get_object_terms( $product->get_id(), $taxonomy, array( 'fields' => 'ids' ) );
		$this->assertNotEmpty( $term_ids );

		return array( $product, $term_ids );
	}

	/**
	 * A variable product without variations, with the global attribute `pa_color` set to `red`.
	 *
	 * @return array{0: \WC_Product_Variable, 1: int[]} The product and the attribute's term IDs.
	 */
	private function create_variable_product_with_color(): array {
		$color     = WC_Helper_Product::create_attribute( 'color', array( 'red' ) );
		$attribute = new \WC_Product_Attribute();
		$attribute->set_id( $color['attribute_id'] );
		$attribute->set_name( 'pa_color' );
		$attribute->set_options( $color['term_ids'] );
		$attribute->set_variation( true );
		$product = new \WC_Product_Variable();
		$product->set_name( 'Shirt' );
		$product->set_attributes( array( $attribute ) );
		$product->save();

		return array( $product, $color['term_ids'] );
	}

	/**
	 * Input that replaces the product's attributes with a local one, dropping `pa_color`.
	 *
	 * @param \WC_Product $product Product to update.
	 * @return array
	 */
	private function get_drop_color_input( \WC_Product $product ): array {
		return array(
			'id'         => $product->get_id(),
			'attributes' => array(
				array(
					'name'    => 'Material',
					'options' => array( 'Cotton' ),
				),
			),
		);
	}

	/**
	 * Create a user with only the given capabilities.
	 *
	 * @param string[] $capabilities Capabilities.
	 * @return int
	 */
	private function create_user_with_caps( array $capabilities ): int {
		$user = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		foreach ( $capabilities as $capability ) {
			$user->add_cap( $capability );
		}

		return $user->ID;
	}

	/**
	 * Create a variable product with one variation, for tests that need a variation but not several.
	 *
	 * @return \WC_Product_Variable
	 */
	private function create_single_variation_product(): \WC_Product_Variable {
		list( $variable ) = WC_Helper_Product::create_variation_product_with_global_attributes(
			'Variable product',
			array( 'pa_size' => 'small' ),
			array( 'size' => array( 'small' ) )
		);

		return wc_get_product( $variable->get_id() );
	}

	/**
	 * Execute an ability and check it succeeded.
	 *
	 * @param string $ability Ability name.
	 * @param array  $input   Ability input.
	 * @return array
	 */
	private function execute( string $ability, array $input ): array {
		$result = wp_get_ability( $ability )->execute( $input );

		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );

		return $result;
	}

	/**
	 * Read a product through products-query, as an agent would after a write.
	 *
	 * @param int $product_id Product ID.
	 * @return array
	 */
	private function query_product( int $product_id ): array {
		return $this->execute( 'woocommerce/products-query', array( 'id' => $product_id ) )['products'][0];
	}

	/**
	 * Create an image attachment.
	 *
	 * @param string $file File name.
	 * @return int
	 */
	private function create_image( string $file ): int {
		return self::factory()->attachment->create_object(
			array(
				'file'           => $file,
				'post_mime_type' => 'image/jpeg',
			)
		);
	}
}
