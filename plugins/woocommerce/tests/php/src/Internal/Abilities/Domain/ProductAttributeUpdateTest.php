<?php
/**
 * Product attribute update ability tests.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Internal\Abilities\Domain;

use Automattic\WooCommerce\Abilities\ExtensibleAbilities;
use Automattic\WooCommerce\Internal\Abilities\Domain\ProductAttributeUpdate;
use Automattic\WooCommerce\Tests\Internal\Abilities\ExtensibleAbilitiesTestTrait;
use WC_Unit_Test_Case;

/**
 * Tests global attribute updates through the registered ability.
 */
class ProductAttributeUpdateTest extends WC_Unit_Test_Case {

	use ExtensibleAbilitiesTestTrait;

	/**
	 * The System Under Test.
	 *
	 * @var ProductAttributeUpdate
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
		$this->sut = new ProductAttributeUpdate( ProductAttributeUpdate::ABILITY_NAME, ProductAttributeUpdate::get_registration_args() );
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
	 * @testdox Should rename an attribute, keep its slug and return the previous name.
	 */
	public function test_renames_and_keeps_slug(): void {
		$id = $this->create_attribute( 'Colour', 'colour' );

		$result = $this->sut->execute(
			array(
				'id'   => $id,
				'name' => 'Color',
			)
		);

		$this->assertIsArray( $result );
		$this->assertSame( 'Color', $result['attribute']['name'] );
		$this->assertSame( 'pa_colour', $result['attribute']['slug'] );
		$this->assertSame( array( 'name' => 'Colour' ), $result['previous'] );
		$this->assertSame( 'Color', wc_get_attribute( $id )->name );
	}

	/**
	 * @testdox Should keep backslashes in a new name.
	 */
	public function test_keeps_backslashes_in_name(): void {
		$id = $this->create_attribute( 'Size', 'size' );

		$result = $this->sut->execute(
			array(
				'id'   => $id,
				'name' => 'Size \\ Fit',
			)
		);

		$this->assertIsArray( $result );
		$this->assertSame( 'Size \\ Fit', wc_get_attribute( $id )->name );
	}

	/**
	 * @testdox Should rename an attribute whose slug another attribute's label already matches.
	 */
	public function test_renames_despite_an_existing_clash(): void {
		$id = $this->create_attribute( 'Color', 'colour' );
		$this->create_attribute( 'Colour', 'colour-2' );

		$result = $this->sut->execute(
			array(
				'id'   => $id,
				'name' => 'Hue',
			)
		);

		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_code() : '' );
		$this->assertSame( 'Hue', wc_get_attribute( $id )->name );
	}

	/**
	 * @testdox Should change the type, sort order and archives, and return only the fields that changed.
	 */
	public function test_updates_settings(): void {
		$id = $this->create_attribute( 'Size', 'size' );

		$result = $this->sut->execute(
			array(
				'id'           => $id,
				'name'         => 'Size',
				'order_by'     => 'name_num',
				'has_archives' => true,
			)
		);

		$this->assertIsArray( $result );
		$this->assertSame( 'name_num', $result['attribute']['order_by'] );
		$this->assertTrue( $result['attribute']['has_archives'] );
		$this->assertSame(
			array(
				'order_by'     => 'menu_order',
				'has_archives' => false,
			),
			$result['previous']
		);
	}

	/**
	 * @testdox Should succeed without a change, and without previous, when the call sends the stored values.
	 */
	public function test_repeat_changes_nothing(): void {
		$id = $this->create_attribute( 'Size', 'size' );

		$result = $this->sut->execute(
			array(
				'id'           => $id,
				'name'         => 'Size',
				'slug'         => 'pa_size',
				'has_archives' => false,
			)
		);

		$this->assertIsArray( $result );
		$this->assertArrayNotHasKey( 'previous', $result );
		$this->assertSame( 'Size', $result['attribute']['name'] );
	}

	/**
	 * @testdox Should refuse a slug change the call did not confirm, change nothing and report the products that use it.
	 */
	public function test_refuses_unconfirmed_slug_change(): void {
		$id = $this->create_attribute( 'Colour', 'colour' );
		$this->create_variable_product( 'pa_colour', array( 'red', 'blue' ) );

		$result = $this->sut->execute(
			array(
				'id'   => $id,
				'slug' => 'color',
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_ability_product_attribute_slug_change_unconfirmed', $result->get_error_code() );
		$this->assertSame( 409, $result->get_error_data()['status'] );
		$this->assertSame(
			array(
				'products'   => 1,
				'variations' => 2,
			),
			$result->get_error_data()['usage']
		);
		$this->assertSame( 'pa_colour', wc_get_attribute( $id )->slug );
	}

	/**
	 * @testdox Should move terms, product attributes and variation values to a confirmed new slug, and undo it with previous.
	 */
	public function test_confirmed_slug_change_moves_products_and_undoes(): void {
		global $wpdb;

		$id         = $this->create_attribute( 'Colour', 'colour' );
		$product_id = $this->create_variable_product( 'pa_colour', array( 'red', 'blue' ) );

		$result = $this->sut->execute(
			array(
				'id'                  => $id,
				'slug'                => 'color',
				'confirm_slug_change' => true,
			)
		);

		$this->assertIsArray( $result );
		$this->assertSame( 'pa_color', $result['attribute']['slug'] );
		$this->assertSame( array( 'slug' => 'pa_colour' ), $result['previous'] );
		$this->assertEqualsCanonicalizing(
			array( 'red', 'blue' ),
			get_terms(
				array(
					'taxonomy'   => 'pa_color',
					'hide_empty' => false,
					'fields'     => 'id=>slug',
				)
			)
		);
		$this->assertArrayHasKey( 'pa_color', get_post_meta( $product_id, '_product_attributes', true ) );
		$this->assertSame( '2', $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = 'attribute_pa_color'" ) );

		$undo = $this->sut->execute(
			array(
				'id'                  => $id,
				'confirm_slug_change' => true,
			) + $result['previous']
		);

		$this->assertIsArray( $undo );
		$this->assertSame( 'pa_colour', $undo['attribute']['slug'] );
		$this->assertArrayHasKey( 'pa_colour', get_post_meta( $product_id, '_product_attributes', true ) );
	}

	/**
	 * @testdox Should accept an attribute type that an extension registers.
	 */
	public function test_accepts_extension_type(): void {
		add_filter( 'product_attributes_type_selector', array( $this, 'add_color_type' ) );
		$this->sut = new ProductAttributeUpdate( ProductAttributeUpdate::ABILITY_NAME, ProductAttributeUpdate::get_registration_args() );
		$id        = $this->create_attribute( 'Color', 'color' );

		$result = $this->sut->execute(
			array(
				'id'   => $id,
				'type' => 'color',
			)
		);

		$this->assertIsArray( $result );
		$this->assertSame( 'color', $result['attribute']['type'] );
		$this->assertSame( array( 'type' => 'select' ), $result['previous'] );
	}

	/**
	 * @testdox Should refuse to change an attribute whose type no active plugin provides, unless the call sends a type.
	 */
	public function test_refuses_to_reset_unavailable_type(): void {
		add_filter( 'product_attributes_type_selector', array( $this, 'add_color_type' ) );
		$id = $this->create_attribute( 'Color', 'color', 'color' );
		remove_filter( 'product_attributes_type_selector', array( $this, 'add_color_type' ) );

		$refused = $this->sut->execute(
			array(
				'id'   => $id,
				'name' => 'Colour',
			)
		);
		$this->assertWPError( $refused );
		$this->assertSame( 'woocommerce_ability_product_attribute_type_unavailable', $refused->get_error_code() );
		$this->assertSame( 'color', wc_get_attribute( $id )->type );

		$replaced = $this->sut->execute(
			array(
				'id'   => $id,
				'name' => 'Colour',
				'type' => 'select',
			)
		);
		$this->assertIsArray( $replaced );
		$this->assertSame( 'select', $replaced['attribute']['type'] );
	}

	/**
	 * @testdox Should refuse an update it cannot store, with an ability error code, and change nothing.
	 * @testWith [{"slug": "size"}, "woocommerce_ability_product_attribute_slug_exists"]
	 *           [{"slug": "type"}, "woocommerce_ability_product_attribute_slug_reserved"]
	 *           [{"slug": "abcdefghijklmnopqrstuvwxyz0123"}, "woocommerce_ability_product_attribute_slug_too_long"]
	 *           [{"slug": "!!!"}, "woocommerce_ability_product_attribute_slug_empty"]
	 *           [{"name": "SIZE"}, "woocommerce_ability_product_attribute_name_exists"]
	 *           [{"name": "Size!"}, "woocommerce_ability_product_attribute_name_ambiguous"]
	 *           [{"name": "<b></b>"}, "woocommerce_ability_product_attribute_name_empty"]
	 * @param array  $change Fields to send.
	 * @param string $code   Expected error code.
	 */
	public function test_refuses_invalid_update( array $change, string $code ): void {
		$this->create_attribute( 'Size', 'size' );
		$id = $this->create_attribute( 'Colour', 'colour' );

		$result = $this->sut->execute(
			array(
				'id'                  => $id,
				'confirm_slug_change' => true,
			) + $change
		);

		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
		$this->assertSame( 'Colour', wc_get_attribute( $id )->name );
		$this->assertSame( 'pa_colour', wc_get_attribute( $id )->slug );
	}

	/**
	 * @testdox Should refuse a call that sends no field to change, or names a missing attribute.
	 */
	public function test_refuses_empty_and_missing(): void {
		$id = $this->create_attribute( 'Size', 'size' );

		$empty = $this->sut->execute( array( 'id' => $id ) );
		$this->assertWPError( $empty );
		$this->assertSame( 'woocommerce_ability_product_attribute_no_fields', $empty->get_error_code() );

		$missing = $this->sut->execute(
			array(
				'id'   => $id + 100,
				'name' => 'Other',
			)
		);
		$this->assertWPError( $missing );
		$this->assertSame( 'woocommerce_ability_product_attribute_not_found', $missing->get_error_code() );
		$this->assertSame( 404, $missing->get_error_data()['status'] );
	}

	/**
	 * @testdox Should accept a call that sends only extension fields, and write them without changing the attribute.
	 */
	public function test_writes_only_extension_fields(): void {
		$this->register_swatch_field( false );
		$id  = $this->create_attribute( 'Color', 'color' );
		$sut = new ProductAttributeUpdate( ProductAttributeUpdate::ABILITY_NAME, ProductAttributeUpdate::get_registration_args() );

		$result = $sut->execute(
			array(
				'id'         => $id,
				'extensions' => array( 'test-ext' => array( 'swatch' => 'round' ) ),
			)
		);

		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertSame( 'round', $result['attribute']['extensions']['test-ext']['swatch'] );
		$this->assertSame( 'round', get_option( 'test_swatch_' . $id ) );
		$this->assertArrayNotHasKey( 'previous', $result );
	}

	/**
	 * @testdox Should save a core value that a field's stage callback sets, and report it in previous.
	 */
	public function test_saves_a_value_a_stage_callback_sets(): void {
		$this->register_swatch_field( true );
		$id  = $this->create_attribute( 'Color', 'color' );
		$sut = new ProductAttributeUpdate( ProductAttributeUpdate::ABILITY_NAME, ProductAttributeUpdate::get_registration_args() );

		$result = $sut->execute(
			array(
				'id'         => $id,
				'extensions' => array( 'test-ext' => array( 'swatch' => 'round' ) ),
			)
		);

		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertSame( 'name', wc_get_attribute( $id )->order_by );
		$this->assertSame( array( 'order_by' => 'menu_order' ), $result['previous'] );
	}

	/**
	 * @testdox Should keep the old slug, taxonomy and terms when an after-save callback refuses a slug change.
	 */
	public function test_a_refused_after_save_rolls_the_slug_change_back(): void {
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
		$id = $this->create_attribute( 'Colour', 'colour' );
		wp_insert_term( 'Red', 'pa_colour', array( 'slug' => 'red' ) );
		$sut = new ProductAttributeUpdate( ProductAttributeUpdate::ABILITY_NAME, ProductAttributeUpdate::get_registration_args() );

		$result = $sut->execute(
			array(
				'id'                  => $id,
				'slug'                => 'color',
				'confirm_slug_change' => true,
			)
		);

		$this->assertWPError( $result );
		$this->assertStringEndsWith( 'test_refused', $result->get_error_code() );
		$this->assertSame( 'pa_colour', wc_get_attribute( $id )->slug );
		$this->assertTrue( taxonomy_exists( 'pa_colour' ) );
		$this->assertFalse( taxonomy_exists( 'pa_color' ), 'The rollback drops the taxonomy of the new slug.' );
		$this->assertInstanceOf( \WP_Term::class, get_term_by( 'slug', 'red', 'pa_colour' ) );
	}

	/**
	 * @testdox Should let a shop manager update an attribute and refuse a customer.
	 */
	public function test_permissions(): void {
		$id = $this->create_attribute( 'Size', 'size' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		$this->assertIsArray(
			$this->sut->execute(
				array(
					'id'   => $id,
					'name' => 'Sizes',
				)
			)
		);

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'customer' ) ) );
		$refused = $this->sut->execute(
			array(
				'id'   => $id,
				'name' => 'Forbidden',
			)
		);
		$this->assertWPError( $refused );
		$this->assertSame( 'ability_invalid_permissions', $refused->get_error_code() );
		$this->assertSame( 'Sizes', wc_get_attribute( $id )->name );
	}

	/**
	 * Add a swatch type, as Variation Swatches does.
	 *
	 * @param array $types Attribute types.
	 * @return array
	 */
	public function add_color_type( $types ): array {
		return array_merge( (array) $types, array( 'color' => 'Color' ) );
	}

	/**
	 * Turn the feature on with a writable `test-ext.swatch` field, kept in an option per attribute.
	 *
	 * @param bool $sets_order Whether the stage callback also sorts the terms by name.
	 */
	private function register_swatch_field( bool $sets_order ): void {
		$this->enable_extensible_abilities(
			static function () use ( $sets_order ): void {
				$args = array(
					'resource'            => 'product_attribute',
					'namespace'           => 'test-ext',
					'field'               => 'swatch',
					'input_schema'        => array( 'type' => 'string' ),
					'output_schema'       => array( 'type' => 'string' ),
					'after_save_callback' => static function ( \stdClass $attribute, $value ) {
						update_option( 'test_swatch_' . $attribute->id, $value );
						return null;
					},
					'get_callback'        => static fn( \stdClass $attribute ) => get_option( 'test_swatch_' . $attribute->id, null ),
				);
				if ( $sets_order ) {
					$args['stage_callback'] = static function ( \stdClass $attribute ) {
						$attribute->order_by = 'name';
						return null;
					};
				}
				ExtensibleAbilities::register_field( $args );
			}
		);
	}

	/**
	 * Create a global attribute.
	 *
	 * @param string $name Attribute name.
	 * @param string $slug Slug without the pa_ prefix.
	 * @param string $type Attribute type.
	 * @return int
	 */
	private function create_attribute( string $name, string $slug, string $type = 'select' ): int {
		$id = wc_create_attribute(
			array(
				'name' => $name,
				'slug' => $slug,
				'type' => $type,
			)
		);
		$this->assertIsInt( $id );

		return $id;
	}

	/**
	 * Create a variable product with one variation per term of an attribute.
	 *
	 * @param string   $taxonomy Attribute taxonomy.
	 * @param string[] $slugs    Term slugs.
	 * @return int Product ID.
	 */
	private function create_variable_product( string $taxonomy, array $slugs ): int {
		$term_ids = array();
		foreach ( $slugs as $slug ) {
			$term       = wp_insert_term( ucfirst( $slug ), $taxonomy, array( 'slug' => $slug ) );
			$term_ids[] = $term['term_id'];
		}

		$attribute = new \WC_Product_Attribute();
		$attribute->set_id( wc_attribute_taxonomy_id_by_name( $taxonomy ) );
		$attribute->set_name( $taxonomy );
		$attribute->set_options( $term_ids );
		$attribute->set_variation( true );

		$product = new \WC_Product_Variable();
		$product->set_name( 'Shirt' );
		$product->set_attributes( array( $attribute ) );
		$product->save();

		foreach ( $slugs as $slug ) {
			$variation = new \WC_Product_Variation();
			$variation->set_parent_id( $product->get_id() );
			$variation->set_attributes( array( $taxonomy => $slug ) );
			$variation->set_regular_price( '10' );
			$variation->save();
		}

		return $product->get_id();
	}
}
