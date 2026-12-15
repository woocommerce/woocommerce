<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\SharedStores;

use Automattic\WooCommerce\Blocks\SharedStores\ProductScopes;
use WC_Unit_Test_Case;

/**
 * Tests for the ProductScopes class.
 */
class ProductScopesTest extends WC_Unit_Test_Case {

	/**
	 * Start each test as a new request would.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->start_new_request();
	}

	/**
	 * Clear the counts the tests leave behind.
	 */
	public function tearDown(): void {
		try {
			$this->start_new_request();
		} finally {
			parent::tearDown();
		}
	}

	/**
	 * @testdox Every place gets the same name on another render of the page, including identical places and nested forms.
	 */
	public function test_names_repeat_on_every_render(): void {
		$first_render = $this->name_page( array( 27, 31, 32 ), array( 27, 31, 32 ) );
		$this->start_new_request();
		$second_render = $this->name_page( array( 27, 31, 32 ), array( 27, 31, 32 ) );

		$this->assertSame( $first_render, $second_render, 'A render that names the same places should give the same names.' );

		$this->start_new_request();
		$tile = ProductScopes::get_scope_name( 'product', array( 27 ), $first_render['single product'] );
		$this->start_new_request();
		$this->assertSame( $tile, ProductScopes::get_scope_name( 'product', array( '27' ), $first_render['single product'] ), 'A product ID read as a string should name the same place.' );
	}

	/**
	 * @testdox A place keeps its name when places of other identities appear, disappear or reorder around it.
	 */
	public function test_names_do_not_depend_on_other_places(): void {
		$before = $this->name_page( array( 27, 31, 32 ), array( 27, 31, 32 ) );
		$this->start_new_request();
		// Products 27 and 31 drop out of the first copy and 33 appears, while the second copy reorders.
		$after = $this->name_page( array( 32, 33 ), array( 31, 27, 32 ) );

		$shared = array_intersect_key( $before, $after );
		$kept   = array_intersect_key( $after, $before );
		ksort( $shared );
		ksort( $kept );

		$this->assertArrayHasKey( 'copy 1 tile 27', $shared, 'The second copy\'s tile for a product that left the first copy should be compared.' );
		$this->assertArrayHasKey( 'copy 0 form 32', $shared );
		$this->assertSame( $shared, $kept, 'Every place rendered both times should keep its name.' );
	}

	/**
	 * @testdox Different places get different names, and so do identical places and the same place nested in different places.
	 */
	public function test_names_are_distinct(): void {
		$page = $this->name_page( array( 27, 31 ), array( 27, 31 ) );

		$this->assertSame( count( $page ), count( array_unique( $page ) ), 'Every place on the page should get its own name.' );

		$this->start_new_request();
		$names = array(
			ProductScopes::get_scope_name( 'product' ),
			ProductScopes::get_scope_name( 'product', array( '' ) ),
			ProductScopes::get_scope_name( 'product', array( 'a,b' ) ),
			ProductScopes::get_scope_name( 'product', array( 'a', 'b' ) ),
			ProductScopes::get_scope_name( 'product', array( '5#2' ) ),
			ProductScopes::get_scope_name( 'product', array( 5 ) ),
			ProductScopes::get_scope_name( 'product', array( 5 ) ),
			ProductScopes::get_scope_name( 'product(5)' ),
			ProductScopes::get_scope_name( 'product', array(), 'wc:x' ),
			ProductScopes::get_scope_name( 'product', array(), 'x' ),
			ProductScopes::get_scope_name( 'product', array(), 'wc:product()' ),
			ProductScopes::get_scope_name( 'product()/product' ),
		);

		$this->assertSame( count( $names ), count( array_unique( $names ) ), 'Identities that differ only in how their parts would read when joined should get different names.' );
	}

	/**
	 * Name the scopes of a page as WooCommerce's blocks would: two identical Single Product blocks for
	 * one product, the second holding a collection; two copies of one collection; a legacy Products item;
	 * and two grouped products that share a child.
	 *
	 * @param int[] $first_copy_products  The products of the first collection copy's tiles, in render order.
	 * @param int[] $second_copy_products The products of the second collection copy's tiles, in render order.
	 * @return array<string, string> Each place's name, by a label for the place.
	 */
	private function name_page( array $first_copy_products, array $second_copy_products ): array {
		$names = array();

		$names['single product']                = ProductScopes::get_scope_name( 'single-product', array( 27 ) );
		$names['form in single product']        = ProductScopes::get_scope_name( 'add-to-cart-form', array( 27 ), $names['single product'] );
		$names['second form in single product'] = ProductScopes::get_scope_name( 'add-to-cart-form', array( 27 ), $names['single product'] );
		$names['single product copy']           = ProductScopes::get_scope_name( 'single-product', array( 27 ) );
		$collection                             = ProductScopes::get_scope_name( 'product-collection', array( 0 ), $names['single product copy'] );
		$names['tile in single product']        = ProductScopes::get_scope_name( 'product', array( 27 ), $collection );
		$names['form in single product tile']   = ProductScopes::get_scope_name( 'add-to-cart-form', array( 27 ), $names['tile in single product'] );

		foreach ( array( $first_copy_products, $second_copy_products ) as $copy => $products ) {
			$collection = ProductScopes::get_scope_name( 'product-collection', array( 0 ) );
			foreach ( $products as $product_id ) {
				$names[ "copy $copy tile $product_id" ] = ProductScopes::get_scope_name( 'product', array( $product_id ), $collection );
				$names[ "copy $copy form $product_id" ] = ProductScopes::get_scope_name( 'add-to-cart-form', array( $product_id ), $names[ "copy $copy tile $product_id" ] );
			}
		}

		$names['legacy item'] = ProductScopes::get_scope_name( 'legacy-product', array( 27 ) );

		foreach ( array( 40, 41 ) as $grouped_id ) {
			$names[ "grouped $grouped_id" ] = ProductScopes::get_scope_name( 'single-product', array( $grouped_id ) );
			foreach ( array( 50, 51 ) as $child_id ) {
				$names[ "grouped $grouped_id row $child_id" ] = ProductScopes::get_scope_name( 'grouped-product-row', array( $child_id ), $names[ "grouped $grouped_id" ] );
			}
		}

		return $names;
	}

	/**
	 * Forget the places named so far, as a new request does.
	 */
	private function start_new_request(): void {
		$property = new \ReflectionProperty( ProductScopes::class, 'counts' );
		$property->setAccessible( true );
		$property->setValue( null, array() );
	}
}
