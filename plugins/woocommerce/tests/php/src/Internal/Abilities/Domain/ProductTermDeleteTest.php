<?php
/**
 * Product term delete ability tests.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Internal\Abilities\Domain;

use Automattic\WooCommerce\Abilities\AfterSaveContext;
use Automattic\WooCommerce\Abilities\ExtensibleAbilities;
use Automattic\WooCommerce\Abilities\ValidationContext;
use Automattic\WooCommerce\Internal\Abilities\Ability;
use Automattic\WooCommerce\Internal\Abilities\Domain\ProductAttributeCreate;
use Automattic\WooCommerce\Internal\Abilities\Domain\ProductTermDelete;
use Automattic\WooCommerce\Internal\Abilities\Domain\ProductTermsQuery;
use Automattic\WooCommerce\Internal\AssignDefaultCategory;
use Automattic\WooCommerce\Tests\Internal\Abilities\ExtensibleAbilitiesTestTrait;
use WC_Helper_Product;
use WC_Unit_Test_Case;

/**
 * Tests the product term delete ability.
 */
class ProductTermDeleteTest extends WC_Unit_Test_Case {

	use ExtensibleAbilitiesTestTrait;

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
	 * Set up an administrator with extension fields switched off.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->isolate_extensible_abilities();
		$this->taxonomies_before = get_taxonomies();
		wp_set_current_user( self::$administrator_id );
	}

	/**
	 * Unregister the attribute taxonomies the test registered.
	 */
	public function tearDown(): void {
		global $wc_product_attributes;
		try {
			foreach ( array_diff( get_taxonomies(), $this->taxonomies_before ) as $taxonomy ) {
				unregister_taxonomy( $taxonomy );
				unset( $wc_product_attributes[ $taxonomy ] );
			}
		} finally {
			parent::tearDown();
		}
	}

	/**
	 * @testdox Should delete a term and return it as the term query returned it before the delete.
	 * @testWith ["product_cat"]
	 *           ["product_tag"]
	 *           ["product_brand"]
	 * @param string $taxonomy Taxonomy.
	 */
	public function test_deletes_term( string $taxonomy ): void {
		$id     = self::factory()->term->create(
			array(
				'taxonomy'    => $taxonomy,
				'name'        => 'Tom & Jerry',
				'description' => 'Cartoon classics',
			)
		);
		$before = ( new Ability( ProductTermsQuery::get_name(), ProductTermsQuery::get_registration_args() ) )->execute(
			array(
				'taxonomy' => $taxonomy,
				'include'  => array( $id ),
			)
		);

		$result = $this->delete( $taxonomy, $id );

		$this->assertIsArray( $result );
		$this->assertSame( $before['terms'][0], $result['term'] );
		$this->assertNull( term_exists( $id, $taxonomy ), 'The term should be gone.' );
	}

	/**
	 * @testdox Should move a deleted category's child up and give its products the default category.
	 */
	public function test_deletes_category_with_products_and_child(): void {
		$default = self::factory()->term->create( array( 'taxonomy' => 'product_cat' ) );
		update_option( 'default_product_cat', $default );
		$parent  = self::factory()->term->create( array( 'taxonomy' => 'product_cat' ) );
		$deleted = self::factory()->term->create(
			array(
				'taxonomy' => 'product_cat',
				'parent'   => $parent,
			)
		);
		$child   = self::factory()->term->create(
			array(
				'taxonomy' => 'product_cat',
				'parent'   => $deleted,
			)
		);
		$product = WC_Helper_Product::create_simple_product();
		$product->set_category_ids( array( $deleted ) );
		$product->save();

		$result = $this->delete( 'product_cat', $deleted );

		$this->assertIsArray( $result );
		$this->assertSame( $parent, get_term( $child, 'product_cat' )->parent, 'The child should move up to the deleted category\'s parent.' );
		$this->assertNotFalse(
			WC()->queue()->get_next( 'wc_schedule_update_product_default_cat', array(), 'wc_update_product_default_cat' ),
			'The default category assignment should be scheduled.'
		);
		wc_get_container()->get( AssignDefaultCategory::class )->maybe_assign_default_product_cat();
		$this->assertSame( array( $default ), wc_get_product_cat_ids( $product->get_id() ) );
	}

	/**
	 * @testdox Should delete a brand and leave its logo in the media library.
	 */
	public function test_deletes_brand_and_keeps_its_logo(): void {
		$id   = self::factory()->term->create( array( 'taxonomy' => 'product_brand' ) );
		$logo = self::factory()->attachment->create( array( 'post_mime_type' => 'image/jpeg' ) );
		update_term_meta( $id, 'thumbnail_id', $logo );

		$result = $this->delete( 'product_brand', $id );

		$this->assertIsArray( $result );
		$this->assertNull( term_exists( $id, 'product_brand' ) );
		$this->assertInstanceOf( \WP_Post::class, get_post( $logo ), 'The logo should stay in the media library.' );
	}

	/**
	 * @testdox Should delete a global attribute term and remove it from the products that use it.
	 */
	public function test_deletes_attribute_term(): void {
		$attribute = ( new ProductAttributeCreate( ProductAttributeCreate::ABILITY_NAME, ProductAttributeCreate::get_registration_args() ) )->execute( array( 'name' => 'Color' ) );
		$this->assertIsArray( $attribute );
		$teal    = self::factory()->term->create(
			array(
				'taxonomy' => 'pa_color',
				'name'     => 'Teal',
			)
		);
		$product = WC_Helper_Product::create_simple_product();
		wp_set_object_terms( $product->get_id(), array( $teal ), 'pa_color' );

		$result = $this->delete( 'pa_color', $teal );

		$this->assertIsArray( $result );
		$this->assertNull( term_exists( $teal, 'pa_color' ) );
		$this->assertSame( array(), wp_get_object_terms( $product->get_id(), 'pa_color', array( 'fields' => 'ids' ) ) );
	}

	/**
	 * @testdox Should refuse to delete the default category and leave it in place.
	 */
	public function test_refuses_default_category(): void {
		$default = self::factory()->term->create( array( 'taxonomy' => 'product_cat' ) );
		update_option( 'default_product_cat', $default );

		$result = $this->delete( 'product_cat', $default );

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_ability_product_term_default_category', $result->get_error_code() );
		$this->assertSame( 409, $result->get_error_data()['status'] );
		$this->assertNotNull( term_exists( $default, 'product_cat' ) );
	}

	/**
	 * @testdox Should report a term that does not exist, including on a repeated delete.
	 */
	public function test_refuses_missing_term(): void {
		$id = self::factory()->term->create( array( 'taxonomy' => 'product_tag' ) );
		$this->assertIsArray( $this->delete( 'product_tag', $id ) );

		$repeat = $this->delete( 'product_tag', $id );

		$this->assertWPError( $repeat );
		$this->assertSame( 'woocommerce_ability_product_term_not_found', $repeat->get_error_code() );
		$this->assertSame( 404, $repeat->get_error_data()['status'] );
	}

	/**
	 * @testdox Should refuse a pa_ taxonomy that is not a global attribute, and leave its term alone.
	 */
	public function test_refuses_pa_taxonomy_that_is_not_an_attribute(): void {
		register_taxonomy( 'pa_other_plugin', 'product' );
		$id = self::factory()->term->create( array( 'taxonomy' => 'pa_other_plugin' ) );

		$result = $this->delete( 'pa_other_plugin', $id );

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_ability_product_term_taxonomy_unknown', $result->get_error_code() );
		$this->assertNotNull( term_exists( $id, 'pa_other_plugin' ) );
	}

	/**
	 * @testdox Should refuse a customer and leave the term in place.
	 */
	public function test_refuses_customer(): void {
		$id = self::factory()->term->create( array( 'taxonomy' => 'product_cat' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'customer' ) ) );

		$result = $this->delete( 'product_cat', $id );

		$this->assertWPError( $result );
		$this->assertSame( 'ability_invalid_permissions', $result->get_error_code() );
		$this->assertNotNull( term_exists( $id, 'product_cat' ) );
	}

	/**
	 * @testdox Should let a validator refuse the delete, and pass the deleted term to after-save callbacks.
	 */
	public function test_runs_validators_and_after_save_callbacks(): void {
		$deleted = array();
		$this->enable_extensible_abilities(
			static function () use ( &$deleted ) {
				ExtensibleAbilities::register_validator(
					array(
						'resource'  => 'product_term',
						'namespace' => 'test-ext',
						'callback'  => static fn( ValidationContext $context ) => $context->deleting() && 'Locked' === $context->object()->name ? new \WP_Error( 'locked', 'This term is locked.' ) : null,
					)
				);
				ExtensibleAbilities::register_after_save(
					array(
						'resource'  => 'product_term',
						'namespace' => 'test-ext',
						'callback'  => static function ( AfterSaveContext $context ) use ( &$deleted ) {
							foreach ( $context->deleted() as $term ) {
								$deleted[] = $term->term_id;
							}
							return null;
						},
					)
				);
			}
		);
		$locked = self::factory()->term->create(
			array(
				'taxonomy' => 'product_tag',
				'name'     => 'Locked',
			)
		);
		$open   = self::factory()->term->create(
			array(
				'taxonomy' => 'product_tag',
				'name'     => 'Open',
			)
		);

		$refused = $this->delete( 'product_tag', $locked );
		$this->assertIsArray( $this->delete( 'product_tag', $open ) );

		$this->assertWPError( $refused );
		$this->assertSame( 'test-ext:locked', $refused->get_error_code() );
		$this->assertNotNull( term_exists( $locked, 'product_tag' ) );
		$this->assertSame( array( $open ), $deleted );
	}

	/**
	 * @testdox Should restore the category of a product and the parent of its child category when an after-save callback that read the product's categories rolls the delete back.
	 */
	public function test_rollback_restores_cached_product_terms(): void {
		$grandparent = self::factory()->term->create( array( 'taxonomy' => 'product_cat' ) );
		$category    = self::factory()->term->create(
			array(
				'taxonomy' => 'product_cat',
				'parent'   => $grandparent,
			)
		);
		$child       = self::factory()->term->create(
			array(
				'taxonomy' => 'product_cat',
				'parent'   => $category,
			)
		);
		$product     = WC_Helper_Product::create_simple_product();
		$product->set_category_ids( array( $category ) );
		$product->save();
		$product_id = $product->get_id();
		$this->enable_extensible_abilities(
			static function () use ( $product_id ) {
				ExtensibleAbilities::register_after_save(
					array(
						'resource'  => 'product_term',
						'namespace' => 'test-ext',
						'callback'  => static function () use ( $product_id ) {
							get_the_terms( $product_id, 'product_cat' );
							return new \WP_Error( 'sync_failed', 'The after-save callback failed.' );
						},
					)
				);
			}
		);

		$result = $this->delete( 'product_cat', $category );

		$this->assertWPError( $result );
		$this->assertNotNull( term_exists( $category, 'product_cat' ) );
		$this->assertSame( array( $category ), wp_list_pluck( get_the_terms( $product_id, 'product_cat' ), 'term_id' ) );
		$this->assertSame( $category, get_term( $child, 'product_cat' )->parent );
		$this->assertSame( array( $child ), get_term_children( $category, 'product_cat' ) );
	}

	/**
	 * Run the delete ability.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @param int    $id       Term ID.
	 * @return mixed
	 */
	private function delete( string $taxonomy, int $id ) {
		return ( new ProductTermDelete( ProductTermDelete::ABILITY_NAME, ProductTermDelete::get_registration_args() ) )->execute(
			array(
				'taxonomy' => $taxonomy,
				'id'       => $id,
			)
		);
	}
}
