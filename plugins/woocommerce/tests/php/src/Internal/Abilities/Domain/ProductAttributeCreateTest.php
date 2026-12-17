<?php
/**
 * Product attribute create ability tests.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Internal\Abilities\Domain;

use Automattic\WooCommerce\Abilities\ExtensibleAbilities;
use Automattic\WooCommerce\Abilities\ValidationContext;
use Automattic\WooCommerce\Internal\Abilities\Ability;
use Automattic\WooCommerce\Internal\Abilities\Domain\ProductAttributeCreate;
use Automattic\WooCommerce\Internal\Abilities\Domain\ProductCreate;
use Automattic\WooCommerce\Internal\Abilities\Domain\ProductAttributesQuery;
use Automattic\WooCommerce\Tests\Internal\Abilities\ExtensibleAbilitiesTestTrait;
use WC_Unit_Test_Case;

/**
 * Tests global attribute creation through the registered ability.
 */
class ProductAttributeCreateTest extends WC_Unit_Test_Case {

	use ExtensibleAbilitiesTestTrait;

	/**
	 * The System Under Test.
	 *
	 * @var ProductAttributeCreate
	 */
	private $sut;

	/**
	 * Taxonomies registered before the test, so the ones it registers can be removed.
	 *
	 * @var string[]
	 */
	private array $taxonomies_before;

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
	 * Set up the ability and an administrator.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->taxonomies_before = get_taxonomies();
		$this->isolate_extensible_abilities();
		update_option( 'woocommerce_feature_extensible_abilities_enabled', 'no' );
		$this->sut = new ProductAttributeCreate( ProductAttributeCreate::ABILITY_NAME, ProductAttributeCreate::get_registration_args() );
		wp_set_current_user( self::$administrator_id );
	}

	/**
	 * Unregister the taxonomies the test registered, which the database rollback leaves behind.
	 */
	public function tearDown(): void {
		global $wc_product_attributes;
		foreach ( array_diff( get_taxonomies(), $this->taxonomies_before ) as $taxonomy ) {
			unregister_taxonomy( $taxonomy );
			unset( $wc_product_attributes[ $taxonomy ] );
		}
		parent::tearDown();
	}

	/**
	 * @testdox Should create an attribute with the defaults of the wc/v3 attribute create.
	 */
	public function test_creates_with_defaults(): void {
		$result = $this->sut->execute( array( 'name' => 'Color' ) );

		$this->assertIsArray( $result );
		$attribute = $result['attribute'];
		$this->assertGreaterThan( 0, $attribute['id'] );
		$this->assertSame( 'Color', $attribute['name'] );
		$this->assertSame( 'pa_color', $attribute['slug'] );
		$this->assertSame( 'select', $attribute['type'] );
		$this->assertSame( 'menu_order', $attribute['order_by'] );
		$this->assertFalse( $attribute['has_archives'] );
		$this->assertSame( array(), $attribute['terms'] );
		$this->assertSame( $attribute['id'], wc_attribute_taxonomy_id_by_name( 'color' ) );
		$this->assertTrue( taxonomy_exists( 'pa_color' ), 'Later writes in this request can assign its terms.' );
	}

	/**
	 * @testdox A term added at init priority 4 survives WooCommerce's taxonomy registration at priority 5.
	 */
	public function test_early_attribute_term_survives_taxonomy_registration(): void {
		global $wp_actions;

		// The test suite has already run init. Replay only the callbacks needed for this test.
		remove_all_actions( 'init' );
		unset( $wp_actions['init'], $wp_actions['woocommerce_after_register_taxonomy'] );
		unregister_taxonomy( 'product_type' );

		$term = null;
		add_action(
			'init',
			function () use ( &$term ) {
				$this->assertIsArray( $this->sut->execute( array( 'name' => 'Early color' ) ) );
				$term = wp_insert_term( 'Red', 'pa_early-color' );
				$this->assertNotWPError( $term );
			},
			4
		);
		add_action( 'init', array( \WC_Post_Types::class, 'register_taxonomies' ), 5 );

		do_action( 'init' );

		$this->assertSame( 2, did_action( 'registered_taxonomy_pa_early-color' ) );
		$this->assertTrue( is_object_in_taxonomy( 'product', 'pa_early-color' ) );
		$this->assertSame( $term['term_id'], get_term_by( 'slug', 'red', 'pa_early-color' )->term_id );
	}

	/**
	 * @testdox Should store the slug, sort order and archives it is given, without a pa_ prefix on the slug.
	 */
	public function test_creates_with_given_fields(): void {
		$result = $this->sut->execute(
			array(
				'name'         => 'Shoe size',
				'slug'         => 'pa_shoe-size',
				'order_by'     => 'name_num',
				'has_archives' => true,
			)
		);

		$this->assertIsArray( $result );
		$this->assertSame( 'pa_shoe-size', $result['attribute']['slug'] );
		$this->assertSame( 'name_num', $result['attribute']['order_by'] );
		$this->assertTrue( $result['attribute']['has_archives'] );
	}

	/**
	 * @testdox Should refuse an input it cannot store, with an ability error code.
	 * @testWith ["Other", "test-colour", "woocommerce_ability_product_attribute_slug_exists"]
	 *           ["Other", "pa_test-colour", "woocommerce_ability_product_attribute_slug_exists"]
	 *           ["TEST COLOR", "other-color", "woocommerce_ability_product_attribute_name_exists"]
	 *           ["Shade", "test-color", "woocommerce_ability_product_attribute_name_ambiguous"]
	 *           ["Test Colour", "shade", "woocommerce_ability_product_attribute_name_ambiguous"]
	 *           ["Test Color!", "!!!", "woocommerce_ability_product_attribute_name_ambiguous"]
	 *           ["!!!", "???", "woocommerce_ability_product_attribute_slug_empty"]
	 *           ["Type", "type", "woocommerce_ability_product_attribute_slug_reserved"]
	 *           ["Long", "abcdefghijklmnopqrstuvwxyz0123", "woocommerce_ability_product_attribute_slug_too_long"]
	 *           ["<b></b>", "blank", "woocommerce_ability_product_attribute_name_empty"]
	 * @param string $name Attribute name.
	 * @param string $slug Attribute slug.
	 * @param string $code Expected error code.
	 */
	public function test_refuses_invalid_attribute( string $name, string $slug, string $code ): void {
		$this->assertIsInt(
			wc_create_attribute(
				array(
					'name' => 'Test Color',
					'slug' => 'test-colour',
				)
			)
		);
		$before = count( wc_get_attribute_taxonomies() );

		$result = $this->sut->execute(
			array(
				'name' => $name,
				'slug' => $slug,
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
		$this->assertCount( $before, wc_get_attribute_taxonomies(), 'Nothing is created.' );
	}

	/**
	 * @testdox Should refuse a type that the store does not offer.
	 */
	public function test_refuses_unknown_type(): void {
		$result = $this->sut->execute(
			array(
				'name' => 'Color',
				'type' => 'swatch',
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'ability_invalid_input', $result->get_error_code() );
	}

	/**
	 * @testdox Should refuse a name longer than the 200 characters the attribute table stores.
	 */
	public function test_refuses_too_long_name(): void {
		$before = count( wc_get_attribute_taxonomies() );

		$result = $this->sut->execute(
			array(
				'name' => str_repeat( 'a', 201 ),
				'slug' => 'long',
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'ability_invalid_input', $result->get_error_code() );
		$this->assertCount( $before, wc_get_attribute_taxonomies(), 'Nothing is created.' );
	}

	/**
	 * @testdox Should write and return an extension field of a created attribute, and stage a core value that the field sets.
	 */
	public function test_writes_extension_fields(): void {
		$this->enable_extensible_abilities(
			static function (): void {
				ExtensibleAbilities::register_field(
					array(
						'resource'            => 'product_attribute',
						'namespace'           => 'test-ext',
						'field'               => 'swatch',
						'input_schema'        => array( 'type' => 'string' ),
						'output_schema'       => array( 'type' => 'string' ),
						'stage_callback'      => static function ( \stdClass $attribute, $value ) {
							unset( $value );
							$attribute->order_by = 'name';
							return null;
						},
						'after_save_callback' => static function ( \stdClass $attribute, $value ) {
							update_option( 'test_swatch_' . $attribute->id, $value );
							return null;
						},
						'get_callback'        => static fn( \stdClass $attribute ) => get_option( 'test_swatch_' . $attribute->id, null ),
					)
				);
			}
		);
		$sut = new ProductAttributeCreate( ProductAttributeCreate::ABILITY_NAME, ProductAttributeCreate::get_registration_args() );

		$result = $sut->execute(
			array(
				'name'       => 'Color',
				'extensions' => array( 'test-ext' => array( 'swatch' => 'round' ) ),
			)
		);

		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertSame( 'round', $result['attribute']['extensions']['test-ext']['swatch'] );
		$this->assertSame( 'round', get_option( 'test_swatch_' . $result['attribute']['id'] ) );
		$this->assertSame( 'name', $result['attribute']['order_by'], 'The stage callback set the order, and the save wrote it.' );
		$this->assertSame( 'name', wc_get_attribute( $result['attribute']['id'] )->order_by );
	}

	/**
	 * @testdox Should let a product attribute validator refuse a create, and create nothing.
	 */
	public function test_a_validator_can_refuse_a_create(): void {
		$this->enable_extensible_abilities(
			static function (): void {
				ExtensibleAbilities::register_validator(
					array(
						'resource'  => 'product_attribute',
						'namespace' => 'test-ext',
						'callback'  => static fn( ValidationContext $context ) => 'pa_reserved-by-ext' === $context->object()->slug
							? new \WP_Error( 'test_taken', 'The extension uses this slug.' )
							: null,
					)
				);
			}
		);
		$sut = new ProductAttributeCreate( ProductAttributeCreate::ABILITY_NAME, ProductAttributeCreate::get_registration_args() );

		$result = $sut->execute( array( 'name' => 'Reserved by ext' ) );

		$this->assertWPError( $result );
		$this->assertStringEndsWith( 'test_taken', $result->get_error_code() );
		$this->assertSame( 0, wc_attribute_taxonomy_id_by_name( 'reserved-by-ext' ) );
	}

	/**
	 * @testdox Should remove the attribute and its taxonomy when an after-save callback refuses the create.
	 */
	public function test_a_refused_after_save_rolls_the_create_back(): void {
		$this->enable_extensible_abilities(
			static function (): void {
				ExtensibleAbilities::register_after_save(
					array(
						'resource'  => 'product_attribute',
						'namespace' => 'test-ext',
						'callback'  => static fn() => new \WP_Error( 'test_refused', 'Refused.' ),
					)
				);
			}
		);
		$sut = new ProductAttributeCreate( ProductAttributeCreate::ABILITY_NAME, ProductAttributeCreate::get_registration_args() );

		$result = $sut->execute( array( 'name' => 'Material' ) );

		$this->assertWPError( $result );
		$this->assertStringEndsWith( 'test_refused', $result->get_error_code() );
		$this->assertSame( 0, wc_attribute_taxonomy_id_by_name( 'material' ) );
		$this->assertFalse( taxonomy_exists( 'pa_material' ), 'The rollback drops the taxonomy that the create registered.' );
	}

	/**
	 * @testdox Should refuse a customer.
	 */
	public function test_refuses_customer(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'customer' ) ) );

		$result = $this->sut->execute( array( 'name' => 'Color' ) );

		$this->assertWPError( $result );
		$this->assertSame( 'ability_invalid_permissions', $result->get_error_code() );
		$this->assertSame( 0, wc_attribute_taxonomy_id_by_name( 'color' ) );
	}

	/**
	 * @testdox Should let product-create, in the same request, make a variable product with two new global attributes and four priced variations.
	 */
	public function test_product_create_uses_created_attributes(): void {
		$color      = $this->sut->execute( array( 'name' => 'Test Color' ) )['attribute'];
		$size       = $this->sut->execute( array( 'name' => 'Test Size' ) )['attribute'];
		$prices     = array(
			'red-s'  => '10.00',
			'red-m'  => '11.00',
			'blue-s' => '12.00',
			'blue-m' => '13.00',
		);
		$variations = array();
		foreach ( $prices as $key => $price ) {
			list( $color_option, $size_option ) = explode( '-', $key );
			$variations[]                       = array(
				'attributes'    => array(
					array(
						'id'     => $color['id'],
						'option' => $color_option,
					),
					array(
						'id'     => $size['id'],
						'option' => $size_option,
					),
				),
				'regular_price' => $price,
			);
		}
		$create = new ProductCreate( ProductCreate::ABILITY_NAME, ProductCreate::get_registration_args() );

		$result = $create->execute(
			array(
				'name'       => 'Test Shirt',
				'type'       => 'variable',
				'attributes' => array(
					array(
						'id'      => $color['id'],
						'options' => array( 'Red', 'Blue' ),
					),
					array(
						'name'    => 'Test Size',
						'global'  => true,
						'options' => array( 'S', 'M' ),
					),
				),
				'variations' => $variations,
			)
		);

		$this->assertNotWPError( $result );
		$saved = wc_get_product( $result['product']['id'] );
		$this->assertInstanceOf( \WC_Product_Variable::class, $saved );
		$this->assertCount( 4, $saved->get_children() );
		$this->assertEqualsCanonicalizing( array( 'red', 'blue' ), wc_get_product_terms( $saved->get_id(), $color['slug'], array( 'fields' => 'slugs' ) ) );
		$saved_prices = array();
		foreach ( $saved->get_children() as $child_id ) {
			$variation = wc_get_product( $child_id );
			$key       = $variation->get_attribute( $color['slug'] ) . '-' . $variation->get_attribute( $size['slug'] );
			$saved_prices[ strtolower( (string) $key ) ] = $variation->get_regular_price();
		}
		ksort( $prices );
		ksort( $saved_prices );
		$this->assertSame( $prices, $saved_prices );

		$query = new Ability( ProductAttributesQuery::get_name(), ProductAttributesQuery::get_registration_args() );
		$read  = $query->execute( array( 'include' => array( $color['id'] ) ) );
		$this->assertSame( 2, $read['attributes'][0]['term_count'], 'The product write created the terms.' );
	}

	/**
	 * @testdox Should refuse a product write that names a global attribute that does not exist.
	 */
	public function test_product_create_refuses_unknown_global_attribute(): void {
		$create = new ProductCreate( ProductCreate::ABILITY_NAME, ProductCreate::get_registration_args() );

		$result = $create->execute(
			array(
				'name'       => 'Test Shirt',
				'type'       => 'variable',
				'attributes' => array(
					array(
						'name'    => 'Missing',
						'global'  => true,
						'options' => array( 'A' ),
					),
				),
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_ability_product_attributes_invalid', $result->get_error_code() );
	}
}
