<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\SharedStores;

use Automattic\WooCommerce\Blocks\SharedStores\ProductScopes;
use WC_Helper_Product;
use WC_Unit_Test_Case;

/**
 * Tests for the ProductScopes class.
 */
class ProductScopesTest extends WC_Unit_Test_Case {

	/**
	 * The product post type's archive and rewrite settings before the test changed them.
	 *
	 * @var array|null
	 */
	private $product_post_type_settings = null;

	/**
	 * Put back the product post type the tests change.
	 */
	public function tearDown(): void {
		try {
			if ( null !== $this->product_post_type_settings ) {
				$post_type              = get_post_type_object( 'product' );
				$post_type->has_archive = $this->product_post_type_settings['has_archive'];
				$post_type->rewrite     = $this->product_post_type_settings['rewrite'];
				$GLOBALS['wp_rewrite']->remove_permastruct( 'product' );
			}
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
		$shop   = get_post_type_archive_link( 'product' );
		$pretty = '' !== $permalink_structure;
		$pages  = array(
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
				add_query_arg(
					array(
						'min_price'           => 10,
						'max_price'           => 50,
						'rating_filter'       => 4,
						'filter_stock_status' => 'instock',
					),
					$shop
				),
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
	 * @testdox A form name gets one name wherever on the page it is asked for, whatever else is named, and another form name gets another.
	 */
	public function test_name_depends_only_on_the_form_name(): void {
		$product = WC_Helper_Product::create_simple_product();
		$tile    = WC_Helper_Product::create_simple_product();
		$this->go_to( get_permalink( self::factory()->post->create( array( 'post_type' => 'page' ) ) ) );
		$names = array();
		add_filter(
			'render_block_context',
			static function ( $context, $parsed_block ) use ( &$names ) {
				if ( in_array( $parsed_block['blockName'], array( 'woocommerce/single-product', 'core/post-title' ), true ) ) {
					$names[] = array( $parsed_block['blockName'], ProductScopes::get_scope_name( 'form' ), ProductScopes::get_scope_name( 'other-form' ) );
				}
				return $context;
			},
			10,
			2
		);
		$outside = ProductScopes::get_scope_name( 'form' );

		do_blocks( $this->get_single_product_with_collection( $product->get_id(), $tile->get_id() ) );

		$this->assertSame( array( 'woocommerce/single-product', 'core/post-title' ), array_column( $names, 0 ), 'The form should be named inside a Single Product block and inside a tile within it.' );
		$this->assertSame( array( $outside, $outside ), array_column( $names, 1 ), 'A form name should give the name it gets outside any block, inside a Single Product block and inside a tile.' );
		$this->assertSame( $outside, ProductScopes::get_scope_name( 'form' ), 'Naming other forms first should leave the name unchanged.' );
		$this->assertNotSame( $outside, $names[0][2], 'Another form name should give another name.' );
		$this->assertSame( $names[0][2], $names[1][2] );
	}

	/**
	 * Switch to a permalink structure, with pretty URLs for products and the shop when it has a structure.
	 *
	 * @param string $structure The permalink structure, or an empty string for plain permalinks.
	 */
	private function use_permalinks( string $structure ): void {
		$post_type                        = get_post_type_object( 'product' );
		$this->product_post_type_settings = array(
			'has_archive' => $post_type->has_archive,
			'rewrite'     => $post_type->rewrite,
		);
		$post_type->has_archive           = 'shop';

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
	private function get_single_product_with_collection( int $product_id, int $tile_id ): string {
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
}
