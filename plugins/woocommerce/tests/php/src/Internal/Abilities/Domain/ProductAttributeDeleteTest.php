<?php
/**
 * Product attribute delete ability tests.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Internal\Abilities\Domain;

use Automattic\WooCommerce\Abilities\AfterCompleteContext;
use Automattic\WooCommerce\Abilities\AfterSaveContext;
use Automattic\WooCommerce\Abilities\ExtensibleAbilities;
use Automattic\WooCommerce\Abilities\ValidationContext;
use Automattic\WooCommerce\Internal\Abilities\Domain\ProductAttributeDelete;
use Automattic\WooCommerce\Tests\Internal\Abilities\ExtensibleAbilitiesTestTrait;
use WC_Unit_Test_Case;

/**
 * Tests global attribute deletes through the registered ability.
 */
class ProductAttributeDeleteTest extends WC_Unit_Test_Case {

	use ExtensibleAbilitiesTestTrait;

	/**
	 * The System Under Test.
	 *
	 * @var \WP_Ability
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
		$this->sut = new ProductAttributeDelete( ProductAttributeDelete::ABILITY_NAME, ProductAttributeDelete::get_registration_args() );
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
	 * @testdox Should delete an attribute that no product uses, with its terms, and return it.
	 */
	public function test_deletes_unused_attribute(): void {
		$id = $this->create_attribute( 'Material', 'material' );
		wp_insert_term( 'Cotton', 'pa_material' );

		$result = $this->sut->execute( array( 'id' => $id ) );

		$this->assertIsArray( $result );
		$this->assertSame( 'Material', $result['attribute']['name'] );
		$this->assertSame( 1, $result['attribute']['term_count'] );
		$this->assertSame( 0, $result['usage']['products'] );
		$this->assertSame( 0, $result['usage']['variations'] );
		$this->assertNull( wc_get_attribute( $id ) );
		$this->assertFalse( taxonomy_exists( 'pa_material' ) );
		$this->assertSame( 0, $this->count_terms( 'pa_material' ), 'The terms are deleted too.' );
	}

	/**
	 * @testdox Should refuse to delete an attribute when the products that use it cannot be counted.
	 */
	public function test_refuses_when_usage_count_fails(): void {
		global $wpdb;
		$id = $this->create_attribute( 'Fabric', 'fabric' );
		$this->create_variable_product( 'pa_fabric', array( 'wool' ) );
		$break_count = static fn( $query ) => false !== strpos( $query, 'COUNT( DISTINCT post_id )' ) ? 'SELECT * FROM no_such_table' : $query;
		add_filter( 'query', $break_count );
		$suppress    = $wpdb->suppress_errors( true );

		$result = $this->sut->execute( array( 'id' => $id ) );

		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $break_count );
		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_ability_product_attribute_usage_failed', $result->get_error_code() );
		$this->assertNotNull( wc_get_attribute( $id ) );
	}

	/**
	 * @testdox Should refuse to delete an attribute that products use, report how many, and delete nothing.
	 */
	public function test_refuses_attribute_in_use(): void {
		$id = $this->create_attribute( 'Size', 'size' );
		$this->create_variable_product( 'pa_size', array( 's', 'm', 'l' ) );

		$result = $this->sut->execute( array( 'id' => $id ) );

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_ability_product_attribute_in_use', $result->get_error_code() );
		$this->assertSame( 409, $result->get_error_data()['status'] );
		$this->assertSame( 1, $result->get_error_data()['usage']['products'] );
		$this->assertSame( 3, $result->get_error_data()['usage']['variations'] );
		$this->assertStringContainsString( 'used by 1 product and 3 variations.', $result->get_error_message() );
		$this->assertNotNull( wc_get_attribute( $id ) );
	}

	/**
	 * @testdox Should count a product that lists the attribute without terms as using it.
	 */
	public function test_refuses_attribute_listed_without_terms(): void {
		$id = $this->create_attribute( 'Fit', 'fit' );
		wp_insert_term( 'Slim', 'pa_fit' );
		$attribute = new \WC_Product_Attribute();
		$attribute->set_id( $id );
		$attribute->set_name( 'pa_fit' );
		$attribute->set_options( array() );
		$product = new \WC_Product_Simple();
		$product->set_name( 'Jeans' );
		$product->set_attributes( array( $attribute ) );
		$product->save();
		$this->assertArrayHasKey( 'pa_fit', get_post_meta( $product->get_id(), '_product_attributes', true ) );

		$result = $this->sut->execute( array( 'id' => $id ) );

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_ability_product_attribute_in_use', $result->get_error_code() );
		$this->assertSame( 1, $result->get_error_data()['usage']['products'] );
		$this->assertSame( 0, $result->get_error_data()['usage']['variations'] );
	}

	/**
	 * @testdox Should delete an attribute in use when the call confirms it, and return not found on a repeat.
	 */
	public function test_deletes_confirmed_attribute_in_use(): void {
		$id         = $this->create_attribute( 'Size', 'size' );
		$product_id = $this->create_variable_product( 'pa_size', array( 's', 'm' ) );
		$input      = array(
			'id'             => $id,
			'confirm_in_use' => true,
		);

		$result = $this->sut->execute( $input );

		$this->assertIsArray( $result );
		$this->assertSame( 1, $result['usage']['products'] );
		$this->assertSame( 2, $result['usage']['variations'] );
		$this->assertNull( wc_get_attribute( $id ) );
		$this->assertSame( 0, $this->count_terms( 'pa_size' ), 'The terms are deleted too.' );

		$repeat = $this->sut->execute( $input );

		$this->assertWPError( $repeat );
		$this->assertSame( 'woocommerce_ability_product_attribute_not_found', $repeat->get_error_code() );
		$this->assertSame( 404, $repeat->get_error_data()['status'] );

		$this->create_attribute( 'Size', 'size' );
		$attributes = wc_get_product( $product_id )->get_attributes();
		$this->assertArrayHasKey( 'pa_size', $attributes, 'A new attribute with the same slug shows up on the product again, as the description says.' );
		$this->assertSame( array(), $attributes['pa_size']->get_options() );
	}

	/**
	 * @testdox Should let a product term validator refuse the delete of a term that goes with its attribute, and delete nothing.
	 */
	public function test_a_term_validator_can_refuse_the_delete(): void {
		$checked = array();
		$this->enable_extensible_abilities(
			static function () use ( &$checked ): void {
				ExtensibleAbilities::register_validator(
					array(
						'resource'  => 'product_term',
						'namespace' => 'test-ext',
						'callback'  => static function ( ValidationContext $context ) use ( &$checked ) {
							$checked[] = $context->object()->slug;
							return $context->deleting() && 'keep' === $context->object()->slug ? new \WP_Error( 'test_keep', 'Keep it.' ) : null;
						},
					)
				);
			}
		);
		$id = $this->create_attribute( 'Material', 'material' );
		wp_insert_term( 'Cotton', 'pa_material', array( 'slug' => 'cotton' ) );
		wp_insert_term( 'Keep', 'pa_material', array( 'slug' => 'keep' ) );

		$result = $this->sut->execute( array( 'id' => $id ) );

		$this->assertWPError( $result );
		$this->assertStringEndsWith( 'test_keep', $result->get_error_code() );
		$this->assertEqualsCanonicalizing( array( 'cotton', 'keep' ), $checked );
		$this->assertNotNull( wc_get_attribute( $id ) );
		$this->assertSame( 2, $this->count_terms( 'pa_material' ) );
	}

	/**
	 * @testdox Should give the attribute to the product attribute callbacks and its terms to the product term callbacks.
	 */
	public function test_save_callbacks_get_the_attribute_and_its_terms(): void {
		$seen = array();
		$this->enable_extensible_abilities(
			static function () use ( &$seen ): void {
				ExtensibleAbilities::register_after_save(
					array(
						'resource'  => 'product_attribute',
						'namespace' => 'test-ext',
						'callback'  => static function ( AfterSaveContext $context ) use ( &$seen ) {
							$seen['attribute'] = array_column( $context->deleted(), 'id' );
							$seen['primary']   = $context->primary()->id;
							return null;
						},
					)
				);
				ExtensibleAbilities::register_after_save(
					array(
						'resource'  => 'product_term',
						'namespace' => 'test-ext',
						'callback'  => static function ( AfterSaveContext $context ) use ( &$seen ) {
							$seen['terms'] = array_column( $context->deleted(), 'slug' );
							return null;
						},
					)
				);
				ExtensibleAbilities::register_after_complete(
					array(
						'resource'  => 'product_term',
						'namespace' => 'test-ext',
						'callback'  => static function ( AfterCompleteContext $context ) use ( &$seen ) {
							$seen['completed'] = array_column( $context->deleted(), 'slug' );
						},
					)
				);
			}
		);
		$id = $this->create_attribute( 'Material', 'material' );
		wp_insert_term( 'Cotton', 'pa_material', array( 'slug' => 'cotton' ) );
		wp_insert_term( 'Linen', 'pa_material', array( 'slug' => 'linen' ) );

		$result = $this->sut->execute( array( 'id' => $id ) );

		$this->assertIsArray( $result );
		$this->assertSame( array( $id ), $seen['attribute'] );
		$this->assertSame( $id, $seen['primary'] );
		$this->assertEqualsCanonicalizing( array( 'cotton', 'linen' ), $seen['terms'] );
		$this->assertEqualsCanonicalizing( array( 'cotton', 'linen' ), $seen['completed'] );
	}

	/**
	 * @testdox Should restore the attribute, its taxonomy and its terms when a product term after-save callback refuses the delete.
	 */
	public function test_a_refused_after_save_rolls_the_delete_back(): void {
		$this->enable_extensible_abilities(
			static function (): void {
				ExtensibleAbilities::register_after_save(
					array(
						'resource'  => 'product_term',
						'namespace' => 'test-ext',
						'callback'  => static fn() => new \WP_Error( 'test_refused', 'Refused.' ),
					)
				);
			}
		);
		$id = $this->create_attribute( 'Material', 'material' );
		wp_insert_term( 'Cotton', 'pa_material', array( 'slug' => 'cotton' ) );

		$result = $this->sut->execute( array( 'id' => $id ) );

		$this->assertWPError( $result );
		$this->assertStringEndsWith( 'test_refused', $result->get_error_code() );
		$this->assertNotNull( wc_get_attribute( $id ) );
		$this->assertTrue( taxonomy_exists( 'pa_material' ), 'The rollback registers the taxonomy again.' );
		$this->assertInstanceOf( \WP_Term::class, get_term_by( 'slug', 'cotton', 'pa_material' ) );
	}

	/**
	 * @testdox Should let a shop manager delete an attribute and refuse a customer.
	 */
	public function test_permissions(): void {
		$kept    = $this->create_attribute( 'Kept', 'kept' );
		$deleted = $this->create_attribute( 'Old', 'old' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'customer' ) ) );
		$refused = $this->sut->execute( array( 'id' => $kept ) );
		$this->assertWPError( $refused );
		$this->assertSame( 'ability_invalid_permissions', $refused->get_error_code() );
		$this->assertNotNull( wc_get_attribute( $kept ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		$this->assertIsArray( $this->sut->execute( array( 'id' => $deleted ) ) );
		$this->assertNull( wc_get_attribute( $deleted ) );
	}

	/**
	 * Count the stored terms of a taxonomy, which may no longer be registered.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @return int
	 */
	private function count_terms( string $taxonomy ): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s", $taxonomy ) );
	}

	/**
	 * Create a global attribute.
	 *
	 * @param string $name Attribute name.
	 * @param string $slug Slug without the pa_ prefix.
	 * @return int
	 */
	private function create_attribute( string $name, string $slug ): int {
		$id = wc_create_attribute(
			array(
				'name' => $name,
				'slug' => $slug,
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
			$term       = wp_insert_term( strtoupper( $slug ), $taxonomy, array( 'slug' => $slug ) );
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
