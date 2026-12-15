<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\SharedStores;

use Automattic\WooCommerce\Blocks\SharedStores\ProductScopeResolver;
use Automattic\WooCommerce\Blocks\SharedStores\ProductScopes;
use WC_Helper_Product;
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
	 * Clear the counts and the Interactivity API state the tests leave behind.
	 */
	public function tearDown(): void {
		try {
			$this->start_new_request();
			$this->reset_interactivity_state();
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
	 * @testdox Every name is a string other than the store's default name, starting with its wc: prefix, including for input outside the contract.
	 */
	public function test_names_start_with_the_store_prefix(): void {
		$names = array_merge(
			array_values( $this->name_page( array( 27 ), array( 27 ) ) ),
			array(
				ProductScopes::get_scope_name( '' ),
				ProductScopes::get_scope_name( '', array(), '' ),
				ProductScopes::get_scope_name( 'product', array( 1.5, true, null, array( 1 ) ), 'wc:' ),
				ProductScopes::get_scope_name( 'product', array(), 'my-plugin:form' ),
			)
		);

		foreach ( $names as $name ) {
			$this->assertNotSame( 'wc:', $name, 'A name should never be the name of a scope that declares none.' );
			$this->assertStringStartsWith( 'wc:', $name );
		}
	}

	/**
	 * @testdox A name declared as scopeName renders unchanged as state.productScope.scopeName.
	 */
	public function test_declared_name_is_the_scope_the_server_resolves(): void {
		$this->reset_interactivity_state();
		ProductScopeResolver::register();
		$names = array(
			ProductScopes::get_scope_name( 'single-product', array( 27 ) ),
			ProductScopes::get_scope_name( 'single-product', array( 27 ) ),
			ProductScopes::get_scope_name( 'form', array( 'a b/c', '' ), ProductScopes::get_scope_name( 'product', array( 31 ), 'my-plugin:form' ) ),
		);

		$html = '<div data-wp-interactive="woocommerce">';
		foreach ( $names as $name ) {
			$html .= '<p data-wp-context="' . esc_attr( (string) wp_json_encode( array( 'scopeName' => $name ) ) ) . '"><i data-wp-text="state.productScope.scopeName"></i></p>';
		}
		$html = wp_interactivity_process_directives( $html . '</div>' );

		preg_match_all( '#<i [^>]*>([^<]*)</i>#', $html, $matches );
		$this->assertSame( $names, $matches[1], 'The server should resolve each scope to the name it declares.' );
	}

	/**
	 * @testdox Pages whose blocks name scopes render through the REST API, with and without context=edit.
	 */
	public function test_rest_api_renders_pages_that_name_scopes(): void {
		$product = WC_Helper_Product::create_simple_product();
		$tile    = WC_Helper_Product::create_simple_product();
		$block   = sprintf(
			'<!-- wp:woocommerce/single-product {"productId":%1$d} --><div><!-- wp:woocommerce/product-collection %2$s --><div><!-- wp:woocommerce/product-template --><!-- wp:post-title /--><!-- /wp:woocommerce/product-template --></div><!-- /wp:woocommerce/product-collection --></div><!-- /wp:woocommerce/single-product -->',
			$product->get_id(),
			wp_json_encode(
				array(
					'queryId' => 0,
					'query'   => array(
						'isProductCollectionBlock'      => true,
						'woocommerceHandPickedProducts' => array( $tile->get_id() ),
						'postType'                      => 'product',
						'perPage'                       => 1,
						'pages'                         => 0,
						'offset'                        => 0,
						'inherit'                       => false,
					),
				)
			)
		);
		$page_id = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_content' => $block . $block,
			)
		);
		$names   = array();
		add_filter(
			'render_block_woocommerce/single-product',
			static function ( $content, $parsed_block ) use ( &$names ) {
				$names[] = ProductScopes::get_scope_name( 'single-product', array( (int) ( $parsed_block['attrs']['productId'] ?? 0 ) ) );
				return $content;
			},
			10,
			2
		);
		add_filter(
			'render_block_core/post-title',
			static function ( $content, $parsed_block, $instance ) use ( &$names ) {
				unset( $parsed_block ); // Avoid parameter not used PHPCS errors.
				$names[] = ProductScopes::get_scope_name( 'product', array( (int) ( $instance->context['postId'] ?? 0 ) ), 'wc:product-collection(0)' );
				return $content;
			},
			10,
			3
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		foreach ( array( 'view', 'edit' ) as $context ) {
			$names   = array();
			$request = new \WP_REST_Request( 'GET', '/wp/v2/pages/' . $page_id );
			$request->set_param( 'context', $context );

			$response = rest_do_request( $request );

			$this->assertSame( 200, $response->get_status(), "The page should render in the $context context." );
			// In the edit context, WordPress renders the content a second time to insert hooked blocks.
			$this->assertGreaterThanOrEqual( 4, count( $names ), "Both Single Product blocks and both tiles should be named in the $context context." );
		}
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

	/**
	 * Clear the global WP_Interactivity_API state, which WordPress core offers no way to reset.
	 */
	private function reset_interactivity_state(): void {
		$api        = wp_interactivity();
		$reflection = new \ReflectionClass( $api );
		foreach ( array( 'state_data', 'config_data', 'derived_state_closures' ) as $name ) {
			if ( $reflection->hasProperty( $name ) ) {
				$property = $reflection->getProperty( $name );
				$property->setAccessible( true );
				$property->setValue( $api, array() );
			}
		}
	}
}
