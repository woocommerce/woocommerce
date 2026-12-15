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
	 * The permalink structure and the product post type's archive and rewrite settings before the test changed them.
	 *
	 * @var array|null
	 */
	private $permalink_settings = null;

	/**
	 * Put back the permalinks, the product post type and the Interactivity API state the tests change.
	 */
	public function tearDown(): void {
		try {
			if ( null !== $this->permalink_settings ) {
				$post_type              = get_post_type_object( 'product' );
				$post_type->has_archive = $this->permalink_settings['has_archive'];
				$post_type->rewrite     = $this->permalink_settings['rewrite'];
				$GLOBALS['wp_rewrite']->remove_permastruct( 'product' );
				// WordPress's test case resets the permalink structure only for its own core tests.
				$this->set_permalink_structure( $this->permalink_settings['structure'] );
			}
			$this->reset_interactivity_state();
		} finally {
			parent::tearDown();
		}
	}

	/**
	 * @testdox A name for one page stays the same on every render WooCommerce's client-side navigations reach.
	 * @testWith ["/%postname%/"]
	 *           [""]
	 * @param string $permalink_structure The permalink structure.
	 */
	public function test_page_name_survives_navigations( string $permalink_structure ): void {
		$product = WC_Helper_Product::create_simple_product();
		$page_id = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->use_permalinks( $permalink_structure );
		$shop    = get_post_type_archive_link( 'product' );
		$pretty  = '' !== $permalink_structure;
		$filters = array(
			'min_price'           => 10,
			'max_price'           => 50,
			'rating_filter'       => 4,
			'filter_stock_status' => 'instock',
		);
		$pages   = array(
			'page'    => array(
				get_permalink( $page_id ),
				add_query_arg( 'query-0-page', 2, get_permalink( $page_id ) ),
				add_query_arg( 'query-0-page', 1, get_permalink( $page_id ) ),
				add_query_arg( 'wc-cache-bust', 123, get_permalink( $page_id ) ),
			),
			'shop'    => array(
				$shop,
				$pretty ? $shop . 'page/2/' : add_query_arg( 'paged', 2, $shop ),
				add_query_arg(
					array(
						'orderby' => 'price',
						'paged'   => 1,
					),
					$shop
				),
				add_query_arg( $filters, $shop ),
			),
			'product' => array(
				get_permalink( $product->get_id() ),
				add_query_arg( 'cpage', 2, get_permalink( $product->get_id() ) ),
				$pretty ? get_permalink( $product->get_id() ) . 'comment-page-2/' : add_query_arg( 'cpage', 3, get_permalink( $product->get_id() ) ),
			),
		);

		foreach ( $pages as $label => $urls ) {
			$names = array();
			foreach ( $urls as $url ) {
				$this->go_to( $url );
				$names[ $url ] = ProductScopes::get_scope_name( 'form' );
			}

			$this->assertCount( 1, array_unique( $names ), "Every render of the $label page should give one name: " . wp_json_encode( $names ) );
		}

		$this->assertSame( array(), array_diff( array_keys( $filters ), $GLOBALS['wp']->public_query_vars ), 'The filter parameters should be public query variables, or the shop renders would not exercise leaving them out.' );
	}

	/**
	 * @testdox A name for one page differs between two different pages.
	 * @testWith ["/%postname%/"]
	 *           [""]
	 * @param string $permalink_structure The permalink structure.
	 */
	public function test_page_name_differs_between_pages( string $permalink_structure ): void {
		$products   = array( WC_Helper_Product::create_simple_product(), WC_Helper_Product::create_simple_product() );
		$categories = array( self::factory()->term->create( array( 'taxonomy' => 'product_cat' ) ), self::factory()->term->create( array( 'taxonomy' => 'product_cat' ) ) );
		$page_ids   = self::factory()->post->create_many( 2, array( 'post_type' => 'page' ) );
		$this->use_permalinks( $permalink_structure );
		$urls = array(
			get_permalink( $products[0]->get_id() ),
			get_permalink( $products[1]->get_id() ),
			get_post_type_archive_link( 'product' ),
			get_term_link( $categories[0], 'product_cat' ),
			get_term_link( $categories[1], 'product_cat' ),
			get_permalink( $page_ids[0] ),
			get_permalink( $page_ids[1] ),
			home_url( '/?s=hoodie&post_type=product' ),
			home_url( '/?s=beanie&post_type=product' ),
		);

		$names = array();
		foreach ( $urls as $url ) {
			$this->go_to( $url );
			$names[ $url ] = ProductScopes::get_scope_name( 'form' );
		}

		$this->assertCount( count( $urls ), array_unique( $names ), 'Every page should give its own name: ' . wp_json_encode( $names ) );
	}

	/**
	 * @testdox A name for every page is the same on two pages and differs from the same form name's name for either page.
	 */
	public function test_every_page_name_is_shared_by_pages(): void {
		$page_ids = self::factory()->post->create_many( 2, array( 'post_type' => 'page' ) );

		$names = array();
		foreach ( $page_ids as $page_id ) {
			$this->go_to( get_permalink( $page_id ) );
			$names[] = ProductScopes::get_scope_name( 'form', false );
			$names[] = ProductScopes::get_scope_name( 'form' );
		}

		$this->assertSame( $names[0], $names[2], 'A name for every page should be the same on both pages.' );
		$this->assertNotContains( $names[0], array( $names[1], $names[3] ), 'A name for every page should differ from the names for one page.' );
	}

	/**
	 * @testdox A form name gets the same name outside any block, in a Single Product block and in a tile inside it, and another form name gets another.
	 */
	public function test_name_depends_only_on_the_form_name(): void {
		$product = WC_Helper_Product::create_simple_product();
		$tile    = WC_Helper_Product::create_simple_product();
		$this->go_to( get_permalink( self::factory()->post->create( array( 'post_type' => 'page' ) ) ) );
		$outside = array( ProductScopes::get_scope_name( 'form' ), ProductScopes::get_scope_name( 'other-form' ) );
		$names   = $this->name_scopes_while_rendering(
			static function () use ( $product, $tile ) {
				do_blocks( self::get_single_product_with_collection( $product->get_id(), $tile->get_id() ) );
			}
		);

		$this->assertSame( array( 'woocommerce/single-product', 'core/post-title' ), array_keys( $names ), 'The forms should be named inside a Single Product block and inside a tile within it.' );
		$this->assertSame( array_fill_keys( array_keys( $names ), $outside ), $names, 'Each form name should give the name it gets outside any block.' );
		$this->assertNotSame( $outside[0], $outside[1], 'Another form name should give another name.' );
	}

	/**
	 * @testdox Every name starts with wc:, is never wc: itself, and differs for every other form name and choice.
	 */
	public function test_names_are_distinct_and_prefixed(): void {
		$this->go_to( home_url( '/' ) );
		$form_names = array( 'form', 'Form', 'form ', '', ' ', '!', 'a@b', 'a%40b', 'wc:!', ProductScopes::get_scope_name( 'form', false ), ProductScopes::get_scope_name( 'form' ) );

		$names = array();
		foreach ( $form_names as $form_name ) {
			$names[] = ProductScopes::get_scope_name( $form_name );
			$names[] = ProductScopes::get_scope_name( $form_name, false );
		}

		$this->assertCount( count( $names ), array_unique( $names ), 'Every form name and choice should get its own name: ' . wp_json_encode( $names ) );
		foreach ( $names as $name ) {
			$this->assertNotSame( 'wc:', $name, 'A name should never be the name of a scope that declares none.' );
			$this->assertStringStartsWith( 'wc:', $name );
		}
	}

	/**
	 * @testdox A name for one page is given without a parsed request, as in WP-CLI or cron.
	 */
	public function test_page_name_without_a_parsed_request(): void {
		$wp = $GLOBALS['wp'];
		unset( $GLOBALS['wp'] );

		try {
			$name = ProductScopes::get_scope_name( 'form' );
		} finally {
			$GLOBALS['wp'] = $wp; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the request the test removed.
		}

		$this->assertStringStartsWith( 'wc:form@', $name );
	}

	/**
	 * @testdox A name declared as scopeName renders unchanged as state.productScope.scopeName.
	 */
	public function test_declared_name_is_the_scope_the_server_resolves(): void {
		$this->reset_interactivity_state();
		ProductScopeResolver::register();
		$names = array(
			ProductScopes::get_scope_name( 'hoodie-form' ),
			ProductScopes::get_scope_name( 'hoodie-form', false ),
			ProductScopes::get_scope_name( 'a "quoted" <form> & more' ),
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
	 * @testdox A page whose blocks name scopes renders through the REST API, with and without context=edit, and every block gets the form's name.
	 */
	public function test_rest_api_renders_pages_that_name_scopes(): void {
		$product  = WC_Helper_Product::create_simple_product();
		$tile     = WC_Helper_Product::create_simple_product();
		$page_id  = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_content' => self::get_single_product_with_collection( $product->get_id(), $tile->get_id() ),
			)
		);
		$expected = array( ProductScopes::get_scope_name( 'form' ), ProductScopes::get_scope_name( 'other-form' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		foreach ( array( 'view', 'edit' ) as $context ) {
			$request = new \WP_REST_Request( 'GET', '/wp/v2/pages/' . $page_id );
			$request->set_param( 'context', $context );
			$status = null;

			$names = $this->name_scopes_while_rendering(
				static function () use ( $request, &$status ) {
					$status = rest_do_request( $request )->get_status();
				}
			);

			$this->assertSame( 200, $status, "The page should render in the $context context." );
			$this->assertSame(
				array(
					'woocommerce/single-product' => $expected,
					'core/post-title'            => $expected,
				),
				$names,
				"The Single Product block and its tile should get the form's names in the $context context."
			);
		}
	}

	/**
	 * Name the forms `form` and `other-form` in every Single Product block and collection tile that renders.
	 *
	 * @param callable $render Renders the blocks.
	 * @return array<string, array> By the block that asked: the two names, or every call's two names when they differ between calls.
	 */
	private function name_scopes_while_rendering( callable $render ): array {
		$names    = array();
		$callback = static function ( $context, $parsed_block ) use ( &$names ) {
			if ( in_array( $parsed_block['blockName'], array( 'woocommerce/single-product', 'core/post-title' ), true ) ) {
				$names[ $parsed_block['blockName'] ][] = array( ProductScopes::get_scope_name( 'form' ), ProductScopes::get_scope_name( 'other-form' ) );
			}
			return $context;
		};
		add_filter( 'render_block_context', $callback, 10, 2 );

		try {
			$render();
		} finally {
			remove_filter( 'render_block_context', $callback, 10 );
		}

		return array_map(
			fn( array $calls ) => 1 === count( array_unique( $calls, SORT_REGULAR ) ) ? $calls[0] : $calls,
			$names
		);
	}

	/**
	 * Switch to a permalink structure, with pretty URLs for products and the shop when it has a structure.
	 *
	 * @param string $structure The permalink structure, or an empty string for plain permalinks.
	 */
	private function use_permalinks( string $structure ): void {
		$post_type                = get_post_type_object( 'product' );
		$this->permalink_settings = array(
			'structure'   => $GLOBALS['wp_rewrite']->permalink_structure,
			'has_archive' => $post_type->has_archive,
			'rewrite'     => $post_type->rewrite,
		);
		$post_type->has_archive   = 'shop';

		$this->set_permalink_structure( $structure );
		if ( '' !== $structure ) {
			// The product post type was registered under plain permalinks, so it has no rewrite rules yet.
			$post_type->rewrite = wp_parse_args(
				$post_type->rewrite,
				array(
					'pages'   => true,
					'ep_mask' => EP_PERMALINK,
				)
			);
			$post_type->add_rewrite_rules();
			flush_rewrite_rules( false );
		}
	}

	/**
	 * The markup of a Single Product block holding a Product Collection with one tile.
	 *
	 * @param int $product_id The Single Product block's product.
	 * @param int $tile_id    The collection's product.
	 * @return string Block markup.
	 */
	private static function get_single_product_with_collection( int $product_id, int $tile_id ): string {
		return sprintf(
			'<!-- wp:woocommerce/single-product {"productId":%1$d} --><div><!-- wp:woocommerce/product-collection %2$s --><div><!-- wp:woocommerce/product-template --><!-- wp:post-title /--><!-- /wp:woocommerce/product-template --></div><!-- /wp:woocommerce/product-collection --></div><!-- /wp:woocommerce/single-product -->',
			$product_id,
			wp_json_encode(
				array(
					'queryId' => 0,
					'query'   => array(
						'isProductCollectionBlock'      => true,
						'woocommerceHandPickedProducts' => array( $tile_id ),
						'postType'                      => 'product',
						'perPage'                       => 1,
						'pages'                         => 0,
						'offset'                        => 0,
						'inherit'                       => false,
					),
				)
			)
		);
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
