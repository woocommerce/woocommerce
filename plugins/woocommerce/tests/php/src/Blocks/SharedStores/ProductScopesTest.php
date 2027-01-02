<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\SharedStores;

use Automattic\WooCommerce\Blocks\SharedStores\ProductDataView;
use Automattic\WooCommerce\Blocks\SharedStores\ProductScopes;
use Automattic\WooCommerce\Blocks\SharedStores\ProductsStore;
use Automattic\WooCommerce\Blocks\Utils\BlocksSharedState;
use Automattic\WooCommerce\Internal\Utilities\InCartQuantity;

/**
 * Tests for the server resolver of product scopes, through directive processing.
 *
 * The fixture is the one the client store's tests use, so both sides are checked
 * against the same products, variations and cart lines.
 */
class ProductScopesTest extends \WC_Unit_Test_Case {

	/**
	 * The products, variations and cart lines of the use cases.
	 *
	 * @var array
	 */
	private array $fixture;

	/**
	 * The scopes the `probe` binding read, in render order.
	 *
	 * @var array
	 */
	private array $read = array();

	/**
	 * Load the fixture and start each test from empty interactivity state.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->fixture = json_decode(
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local fixture file.
			(string) file_get_contents( dirname( __DIR__, 5 ) . '/tests/e2e/test-plugins/blocks/product-scopes.json' ),
			true
		);
		$this->reset_interactivity_state();
		$this->seed();
	}

	/**
	 * Leave no interactivity state for the next test.
	 */
	public function tearDown(): void {
		$this->reset_interactivity_state();
		$this->reset_blocks_shared_state();
		$this->reset_products_store();
		parent::tearDown();
	}

	/**
	 * @testdox Use case 1: the catalog half resolves the selected variation, and the cart half keeps the line's prices.
	 */
	public function test_single_product_resolves_catalog_and_cart_halves(): void {
		$this->seed( array( $this->line( 'tshirt-blue-m' ) ) );

		$html = $this->render( $this->declare( $this->scope( 22, $this->blue_m(), 'single-product-22' ), '<span data-wp-text="state.productScope.product.prices.price"></span><span data-wp-text="state.productScope.cartItem.prices.price"></span>' ) );

		$scope = $this->read[0];
		$this->assertSame( 22, $scope['baseProduct']['id'] );
		$this->assertSame( 101, $scope['productVariation']['id'] );
		$this->assertSame( $scope['productVariation'], $scope['product'] );
		$this->assertStringContainsString( '>2000</span><span data-wp-text="state.productScope.cartItem.prices.price">1800<', $html, 'The product shows the catalog price and the cart item the line price.' );
	}

	/**
	 * @testdox Use case 1: a seeded record wins over the declaration, and its draft keeps its quantity.
	 */
	public function test_seeded_record_wins_over_the_declaration(): void {
		$this->seed_records(
			array(
				'single-product-22' => array(
					'draftCartItem' => array(
						'id'        => 22,
						'variation' => $this->blue_s(),
						'quantity'  => 2,
					),
				),
			)
		);

		$this->render( $this->declare( $this->scope( 22, $this->blue_m(), 'single-product-22' ) ) );

		$this->assertSame( 104, $this->read[0]['product']['id'] );
		$this->assertSame(
			array(
				'id'        => 22,
				'variation' => $this->blue_s(),
				'quantity'  => 2,
			),
			$this->read[0]['draftCartItem']
		);
	}

	/**
	 * @testdox Use case 2: a form and a bar that declare nothing, or the template's name, render the template's product and share its record.
	 */
	public function test_template_surfaces_share_the_template_record(): void {
		wp_interactivity_state(
			'woocommerce',
			array(
				'template' => array(
					'productId' => 22,
					'variation' => $this->blue_m(),
					'scopeName' => 't-shirt-page',
				),
			)
		);
		$this->seed_records(
			array(
				't-shirt-page' => array(
					'draftCartItem' => array(
						'id'        => 22,
						'variation' => $this->blue_s(),
						'quantity'  => 3,
					),
				),
			)
		);

		$this->render( $this->declare( null ) . $this->declare( $this->scope( null, null, 't-shirt-page' ) ) );

		$this->assertCount( 2, $this->read );
		foreach ( $this->read as $scope ) {
			$this->assertSame( 't-shirt-page', $scope['scopeName'] );
			$this->assertSame( 104, $scope['product']['id'] );
			$this->assertSame( 3, $scope['draftCartItem']['quantity'] );
		}
	}

	/**
	 * @testdox Use case 3: a grouped product's rows read their own records with findProductScope.
	 */
	public function test_grouped_rows_read_their_own_records(): void {
		$this->seed_records(
			array(
				'logo-collection/24' => array(
					'draftCartItem' => array(
						'id'        => 24,
						'variation' => $this->red(),
						'quantity'  => 2,
					),
				),
				'logo-collection/25' => array(
					'draftCartItem' => array(
						'id'        => 25,
						'variation' => null,
						'quantity'  => 3,
					),
				),
				'winter-set/24'      => array(
					'draftCartItem' => array(
						'id'        => 24,
						'variation' => $this->red(),
						'quantity'  => 5,
					),
				),
			)
		);
		$find = wp_interactivity_state( 'woocommerce' )['findProductScope'];

		$logo_drafts = array(
			$find( $this->scope( 24, $this->red(), 'logo-collection/24' ) )['draftCartItem'],
			$find( $this->scope( 25, null, 'logo-collection/25' ) )['draftCartItem'],
		);

		$this->assertSame(
			array(
				array(
					'id'        => 24,
					'variation' => $this->red(),
					'quantity'  => 2,
				),
				array(
					'id'        => 25,
					'variation' => null,
					'quantity'  => 3,
				),
			),
			$logo_drafts
		);
		$this->assertSame( 121, $find( $this->scope( 24, $this->red(), 'logo-collection/24' ) )['productVariation']['id'] );
	}

	/**
	 * @testdox A ref with no name resolves its product, variation and lines, and reads no record.
	 */
	public function test_unnamed_ref_reads_no_record(): void {
		$this->seed_records(
			array(
				'single-product-22' => array(
					'draftCartItem' => array(
						'id'       => 22,
						'quantity' => 3,
					),
				),
			)
		);
		$find = wp_interactivity_state( 'woocommerce' )['findProductScope'];

		$scope = $find( $this->scope( 22, $this->blue_m() ) );
		$this->assertSame( 1, $find( $this->scope( 22 ) )['draftCartItem']['quantity'] );
		$this->assertSame( 1, $scope['draftCartItem']['quantity'] );
		$this->assertSame( 101, $scope['productVariation']['id'] );
		$this->assertSame( array( 'tshirt-blue-m', 'tshirt-blue-m-gift' ), array_column( $scope['cartItems'], 'key' ) );
		$this->assertSame( 3, $find( $this->scope( 22, $this->blue_m(), 'single-product-22' ) )['draftCartItem']['quantity'] );
	}

	/**
	 * @testdox A seeded quantity leaves the preselection of a form nested in a tile under the same name.
	 */
	public function test_record_without_selection_keeps_each_declared_selection(): void {
		$this->seed_records(
			array(
				'collection/22' => array(
					'draftCartItem' => array(
						'id'       => 22,
						'quantity' => 3,
					),
				),
			)
		);

		$this->render( $this->declare( $this->scope( 22, null, 'collection/22' ), $this->declare( $this->scope( 22, $this->blue_m(), 'collection/22' ) ) ) );

		$this->assertNull( $this->read[0]['variation'] );
		$this->assertSame( 3, $this->read[0]['draftCartItem']['quantity'] );
		$this->assertSame( 101, $this->read[1]['product']['id'] );
		$this->assertSame(
			array(
				'id'        => 22,
				'quantity'  => 3,
				'variation' => $this->blue_m(),
			),
			$this->read[1]['draftCartItem']
		);
	}

	/**
	 * @testdox The selection a scope declares, or the template gives, does not apply to a record of another product.
	 */
	public function test_record_of_another_product_has_no_declared_selection(): void {
		wp_interactivity_state(
			'woocommerce',
			array(
				'template' => array(
					'productId' => 22,
					'variation' => $this->blue_s(),
					'scopeName' => 'shared',
				),
			)
		);
		$this->seed_records(
			array(
				'shared' => array(
					'draftCartItem' => array(
						'id'       => 23,
						'quantity' => 2,
					),
				),
			)
		);

		$this->render( $this->declare( $this->scope( 22, $this->blue_s(), 'shared' ) ) . $this->declare( null ) );

		$this->assertCount( 2, $this->read );
		foreach ( $this->read as $scope ) {
			$this->assertSame( 23, $scope['productId'] );
			$this->assertNull( $scope['variation'] );
			$this->assertNull( $scope['productVariation'] );
			$this->assertSame(
				array(
					'id'        => 23,
					'quantity'  => 2,
					'variation' => null,
				),
				$scope['draftCartItem']
			);
		}
	}

	/**
	 * @testdox A record with null as its product gives every scope of the name no product, and one with only a quantity keeps the declared product and selection.
	 */
	public function test_record_with_a_null_product_has_no_product(): void {
		wp_interactivity_state(
			'woocommerce',
			array(
				'template' => array(
					'productId' => 22,
					'variation' => $this->blue_m(),
					'scopeName' => 'empty',
				),
			)
		);
		$this->seed_records(
			array(
				'empty' => array(
					'draftCartItem' => array(
						'id'        => null,
						'variation' => $this->blue_m(),
						'quantity'  => 3,
					),
				),
				'typed' => array( 'draftCartItem' => array( 'quantity' => 3 ) ),
			)
		);

		$this->render(
			$this->declare( $this->scope( 22, $this->blue_m(), 'typed' ) )
			. $this->declare( $this->scope( 22, $this->blue_m(), 'empty' ) )
			. $this->declare( $this->scope( 22, $this->blue_m(), 'empty', 'tshirt-blue-m-gift' ) )
			. $this->declare( null )
		);

		$typed = array_shift( $this->read );
		$this->assertSame( 101, $typed['product']['id'] );
		$this->assertSame( $this->blue_m(), $typed['draftCartItem']['variation'] );
		$this->assertSame( 3, $typed['draftCartItem']['quantity'] );

		$this->assertCount( 3, $this->read );
		foreach ( $this->read as $scope ) {
			foreach ( array( 'productId', 'variation', 'baseProduct', 'productVariation', 'product', 'cartItem' ) as $property ) {
				$this->assertNull( $scope[ $property ], "$property should be null." );
			}
			$this->assertSame( array(), $scope['cartItems'] );
			$this->assertSame(
				array(
					'id'        => null,
					'variation' => null,
					'quantity'  => 3,
				),
				$scope['draftCartItem']
			);
		}
	}

	/**
	 * @testdox An id given as text is read as its number, with and without a record.
	 */
	public function test_text_id_is_read_as_its_number(): void {
		$this->seed_records(
			array(
				'typed' => array(
					'draftCartItem' => array(
						'id'       => 22,
						'quantity' => 2,
					),
				),
			)
		);
		$with_record    = $this->scope( 22, $this->blue_m(), 'typed' );
		$without_record = $this->scope( 22, $this->blue_m(), 'other' );

		$with_record['productId']    = '22';
		$without_record['productId'] = '22';

		$this->render( $this->declare( $with_record ) . $this->declare( $without_record ) );
		$find   = wp_interactivity_state( 'woocommerce' )['findProductScope'];
		$scopes = array( ...$this->read, $find( $with_record ), $find( $without_record ) );

		$this->assertSame( array( 22, 22, 22, 22 ), array_column( $scopes, 'productId' ) );
		$this->assertSame( array( 22, 22, 22, 22 ), array_column( array_column( $scopes, 'draftCartItem' ), 'id' ) );
		$this->assertSame( array( 2, 1, 2, 1 ), array_column( array_column( $scopes, 'draftCartItem' ), 'quantity' ) );
		$this->assertSame( array( 101, 101, 101, 101 ), array_column( array_column( $scopes, 'product' ), 'id' ) );
	}

	/**
	 * @testdox A selection printed as an object, or with an empty entry, reads as the list of its entries wherever it comes from.
	 *
	 * @testWith [{"0":{"attribute":"Color","value":"blue"},"2":{"attribute":"Size","value":"m"}}]
	 *           [[{"attribute":"Color","value":"blue"},null,{"attribute":"Size","value":"m"}]]
	 *
	 * @param array $selection The selection, as the page gives it.
	 */
	public function test_selection_that_is_not_a_plain_list_reads_as_its_entries( array $selection ): void {
		$scopes = $this->read_selection_from_every_place( $selection );

		$this->assertCount( 4, $scopes );
		foreach ( $scopes as $scope ) {
			$this->assertSame( $this->blue_m(), $scope['variation'] );
			$this->assertSame( $this->blue_m(), $scope['draftCartItem']['variation'] );
			$this->assertSame( 101, $scope['product']['id'] );
			$this->assertSame( array( 'tshirt-blue-m', 'tshirt-blue-m-gift' ), array_column( $scope['cartItems'], 'key' ) );
		}
	}

	/**
	 * @testdox A selection's entries under whole-number keys come first, by key, then the others as printed, as in the browser.
	 *
	 * @testWith [{"2":{"attribute":"Size","value":"m"},"0":{"attribute":"Color","value":"blue"}}]
	 *           [{"size":{"attribute":"Size","value":"m"},"3":{"attribute":"Color","value":"blue"}}]
	 *           [{"-1":{"attribute":"Size","value":"m"},"3":{"attribute":"Color","value":"blue"}}]
	 *
	 * @param array $selection The selection, as the page gives it.
	 */
	public function test_selection_with_unordered_keys_reads_in_the_browser_order( array $selection ): void {
		$scopes = $this->read_selection_from_every_place( $selection );

		$this->assertCount( 4, $scopes );
		foreach ( $scopes as $scope ) {
			$this->assertSame( $this->blue_m(), $scope['variation'] );
			$this->assertSame( 101, $scope['product']['id'] );
		}
	}

	/**
	 * @testdox A value given as a number is read as its text wherever the selection comes from: Size 8 of $product_name.
	 *
	 * @testWith ["black", "Socks - Black", ["socks-black-8"]]
	 *           ["white", "Socks - White, 8", []]
	 *
	 * @param string $color        The selected color; black accepts any size, and white names size 8.
	 * @param string $product_name The variation's name.
	 * @param array  $line_keys    The keys of the variation's cart lines.
	 */
	public function test_number_as_a_value_is_read_as_its_text( string $color, string $product_name, array $line_keys ): void {
		$scopes = $this->read_selection_from_every_place( $this->color_and_size( $color, 8 ), 27 );

		$this->assertCount( 4, $scopes );
		foreach ( $scopes as $scope ) {
			$this->assertSame( $this->color_and_size( $color, '8' ), $scope['variation'] );
			$this->assertSame( $scope['variation'], $scope['draftCartItem']['variation'] );
			$this->assertSame( $product_name, $scope['product']['name'] );
			$this->assertSame( $line_keys, array_column( $scope['cartItems'], 'key' ) );
		}
	}

	/**
	 * @testdox A value that is neither a text nor a number is no value wherever the selection comes from.
	 *
	 * @testWith [true]
	 *           [["8"]]
	 *
	 * @param mixed $value The value.
	 */
	public function test_other_shapes_of_a_value_are_no_value( $value ): void {
		$scopes = $this->read_selection_from_every_place( $this->color_and_size( 'black', $value ), 27 );

		$this->assertCount( 4, $scopes );
		foreach ( $scopes as $scope ) {
			$this->assertSame( $this->color_and_size( 'black', null ), $scope['variation'] );
			$this->assertSame( 'Socks', $scope['product']['name'] );
			$this->assertSame( array(), $scope['cartItems'] );
		}
	}

	/**
	 * @testdox A selection with no value for one of two attributes with the same name counts no cart line.
	 */
	public function test_selection_with_a_missing_value_counts_no_line(): void {
		$this->render( $this->declare( $this->scope( 28, $this->two_sizes( '8', null ) ) ) );

		$this->assertSame( 151, $this->read[0]['product']['id'] );
		$this->assertSame( array(), $this->read[0]['cartItems'] );
		$this->assertNull( $this->read[0]['cartItem'] );
	}

	/**
	 * @testdox A selection with no value for an attribute counts the line whose value for it is empty.
	 */
	public function test_selection_with_a_missing_value_counts_the_line_with_an_empty_one(): void {
		$line = $this->line( 'skates-8-9' );
		// As "Order again" leaves an attribute the order has no value for.
		$line['variation'][1]['value'] = '';
		$this->seed( array( $line ) );

		$this->render( $this->declare( $this->scope( 28, $this->two_sizes( '8', null ) ) ) );

		$this->assertSame( array( $line ), $this->read[0]['cartItems'] );
		$this->assertSame( $line, $this->read[0]['cartItem'] );
	}

	/**
	 * @testdox A text in place of a selection is no selection wherever it comes from.
	 */
	public function test_text_in_place_of_a_selection_is_no_selection(): void {
		$scopes = $this->read_selection_from_every_place( 'blue' );

		$this->assertCount( 4, $scopes );
		foreach ( $scopes as $scope ) {
			$this->assertNull( $scope['variation'] );
			$this->assertSame( 22, $scope['product']['id'] );
		}
	}

	/**
	 * @testdox Use case 4: a tile without a selector shows the product, and a tile with one the selected variation.
	 */
	public function test_collection_tiles_resolve_their_product(): void {
		$this->render( $this->declare( $this->scope( 22, null, 'collection/22' ) ) . $this->declare( $this->scope( 22, $this->blue_m(), 'collection/22-selector' ) ) );

		$this->assertSame( 22, $this->read[0]['product']['id'] );
		$this->assertNull( $this->read[0]['productVariation'] );
		$this->assertSame( 101, $this->read[1]['product']['id'] );
	}

	/**
	 * @testdox Use case 5: a product in the cart twice has no cart item, and a bundle's child line is left out.
	 */
	public function test_in_cart_lines_of_a_tile(): void {
		$this->render( $this->declare( $this->scope( 22, $this->blue_m() ) ) . $this->declare( $this->scope( 24, $this->red() ) ) . $this->declare( $this->scope( 22, $this->blue_m(), null, 'tshirt-blue-m-gift' ) ) );

		$this->assertNull( $this->read[0]['cartItem'] );
		$this->assertSame( array( 'tshirt-blue-m', 'tshirt-blue-m-gift' ), array_column( $this->read[0]['cartItems'], 'key' ) );
		$this->assertSame( 'beanie-red', $this->read[1]['cartItem']['key'] );
		$this->assertSame( array( 'beanie-red' ), array_column( $this->read[1]['cartItems'], 'key' ) );
		$this->assertSame( 'tshirt-blue-m-gift', $this->read[2]['cartItem']['key'] );
		$this->assertFalse( $this->read[2]['isCartRow'] );
	}

	/**
	 * @testdox Use case 5: the quantities of cartItems sum to InCartQuantity for $product_id.
	 *
	 * @testWith [22, [{"attribute":"Color","value":"blue"},{"attribute":"Size","value":"m"}], 101]
	 *           [24, [{"attribute":"Color","value":"red"}], 121]
	 *           [25, null, 25]
	 *           [22, null, 22]
	 *
	 * @param int        $product_id The declared product.
	 * @param array|null $variation  The declared selection.
	 * @param int        $counted_id The ID the Product Button counts.
	 */
	public function test_cart_items_sum_to_the_product_button_count( int $product_id, ?array $variation, int $counted_id ): void {
		$this->render( $this->declare( $this->scope( $product_id, $variation ) ) );

		$this->assertSame( InCartQuantity::for_product( $counted_id ), array_sum( array_column( $this->read[0]['cartItems'], 'quantity' ) ) );
	}

	/**
	 * @testdox A selection that names a label unlike the slug, as a cart row gives it, resolves its variation and lines.
	 */
	public function test_selection_named_by_label_resolves(): void {
		$this->render( $this->declare( $this->scope( null, null, null, 'mug-pequeno' ) ) );
		$this->render( $this->declare( $this->scope( $this->read[0]['productId'], $this->read[0]['variation'] ) ) );

		$this->assertSame( $this->pequeno(), $this->read[0]['variation'] );
		$this->assertSame( 131, $this->read[1]['product']['id'] );
		$this->assertSame( 'mug-pequeno', $this->read[1]['cartItem']['key'] );
	}

	/**
	 * @testdox Use case 6: a scope nested in another reads only its own declaration, with the reset declaration form.
	 */
	public function test_nested_scopes_read_their_own_declaration(): void {
		$inner = $this->declare( $this->scope( 23, null, 'look/23' ) )
			. $this->declare( $this->scope( 23, $this->red(), 'look/23-red' ), '<span data-wp-text="state.productScope.variation.1.value"></span><span data-wp-text="state.productScope.product.prices.price"></span>' )
			. $this->declare( $this->scope( 24, $this->red(), 'look/24' ) );

		$html = $this->render( $this->declare( $this->scope( 22, $this->blue_m(), 'single-product-22' ), $inner ) );

		$this->assertSame( 101, $this->read[0]['product']['id'], 'The enclosing scope reads its own declaration.' );
		$this->assertSame( 23, $this->read[1]['productId'] );
		$this->assertNull( $this->read[1]['variation'] );
		$this->assertNull( $this->read[1]['productVariation'] );
		$this->assertSame( $this->red(), $this->read[2]['variation'] );
		$this->assertNull( $this->read[2]['productVariation'] );
		$this->assertSame( 121, $this->read[3]['product']['id'] );
		$this->assertStringContainsString( '<span data-wp-text="state.productScope.variation.1.value"></span><span data-wp-text="state.productScope.product.prices.price">4000</span>', $html );
	}

	/**
	 * @testdox Use case 7: rows of a list of declarations read their own records.
	 */
	public function test_list_of_declarations_reads_each_record(): void {
		$this->seed_records(
			array(
				'search/22' => array(
					'draftCartItem' => array(
						'id'        => 22,
						'variation' => $this->blue_m(),
						'quantity'  => 2,
					),
				),
			)
		);
		wp_interactivity_state(
			'woocommerce',
			array(
				'searchResults' => array(
					$this->scope( 22, null, 'search/22' ),
					$this->scope( 24, null, 'search/24' ),
				),
			)
		);

		$this->render( '<ul data-wp-context=\'{"productScope":null}\'><template data-wp-each--product-scope="state.searchResults"><li data-wp-text="state.probe"></li></template></ul>' );

		$this->assertSame( 101, $this->read[0]['product']['id'] );
		$this->assertSame( 2, $this->read[0]['draftCartItem']['quantity'] );
		$this->assertSame( 24, $this->read[1]['productId'] );
		$this->assertSame( 1, $this->read[1]['draftCartItem']['quantity'] );
	}

	/**
	 * @testdox Use case 8: cart rows listed inside the template's page and a product's scope resolve their own lines.
	 */
	public function test_cart_rows_resolve_their_own_lines(): void {
		wp_interactivity_state(
			'woocommerce',
			array(
				'template' => array(
					'productId' => 22,
					'variation' => $this->blue_s(),
					'scopeName' => 't-shirt-page',
				),
			)
		);
		$rows = '<template data-wp-each--product-scope="state.cartItemScopes"><li data-wp-text="state.probe"></li></template>';

		$this->render( $this->declare( $this->scope( 22, $this->blue_s(), 'single-product-22' ), '<ul>' . $rows . '</ul>' ) );

		$this->assertSame(
			array(
				array( 'tshirt-blue-m', 22, $this->blue_m(), 101, null, true ),
				array( 'tshirt-blue-m-gift', 22, $this->blue_m(), 101, null, true ),
				array( 'cap', 25, null, 25, null, true ),
				array( 'beanie-red', 24, $this->red(), 121, null, true ),
				array( 'bundle', 40, null, null, null, true ),
				array( 'beanie-red-child', 24, $this->red(), 121, null, true ),
				array( 'mug-pequeno', 26, $this->pequeno(), 131, null, true ),
				array( 'socks-black-8', 27, $this->color_and_size( 'black', '8' ), 141, null, true ),
				array( 'skates-8-9', 28, $this->two_sizes( '8', '9' ), 151, null, true ),
			),
			array_map(
				static fn( array $scope ): array => array(
					$scope['cartItem']['key'],
					$scope['productId'],
					$scope['variation'],
					$scope['product']['id'] ?? null,
					$scope['scopeName'],
					$scope['isCartRow'],
				),
				array_slice( $this->read, 1 )
			)
		);
	}

	/**
	 * @testdox Use case 8: the rows list has one declaration per keyed line, and a key that names no line resolves nothing.
	 */
	public function test_cart_rows_list_and_missing_line(): void {
		$items = array_merge(
			array(
				array(
					'id'       => 25,
					'quantity' => 1,
				),
			),
			$this->fixture['cartItems']
		);
		$this->seed( $items );
		wp_interactivity_state( 'woocommerce', array( 'template' => array( 'productId' => 22 ) ) );

		$scopes = wp_interactivity_state( 'woocommerce' )['cartItemScopes']();
		$this->render( $this->declare( $this->scope( null, null, null, 'removed' ) ) );

		$this->assertSame(
			array_map(
				fn( array $line ): array => $this->scope( null, null, null, $line['key'] ),
				$this->fixture['cartItems']
			),
			$scopes
		);
		foreach ( array( 'productId', 'variation', 'product', 'baseProduct', 'productVariation', 'cartItem', 'draftCartItem' ) as $property ) {
			$this->assertNull( $this->read[0][ $property ], "$property should be null." );
		}
		$this->assertSame( array(), $this->read[0]['cartItems'] );
	}

	/**
	 * @testdox Use case 8: a cart row has no draft, and directives bound to one print nothing.
	 */
	public function test_cart_row_has_no_draft(): void {
		$html = $this->render( $this->declare( $this->scope( null, null, null, 'cap' ), '<input value="9" data-wp-bind--value="state.productScope.draftCartItem.quantity"><b data-wp-text="state.productScope.draftCartItem.quantity">9</b>' ) );

		$this->assertNull( $this->read[0]['draftCartItem'] );
		$this->assertStringNotContainsString( ' value=', $html );
		$this->assertStringContainsString( 'draftCartItem.quantity"></b>', $html );
	}

	/**
	 * @testdox Use case 8: a variation line's product comes from the product listing it when the variation is not loaded.
	 */
	public function test_cart_row_product_from_the_listing_product(): void {
		$this->reset_interactivity_state();
		$this->fixture['productVariations'] = array();
		$this->seed();

		$this->render( $this->declare( $this->scope( null, null, null, 'beanie-red' ) ) );

		$this->assertSame( 24, $this->read[0]['productId'] );
		$this->assertSame( $this->red(), $this->read[0]['variation'] );
		$this->assertSame( 24, $this->read[0]['product']['id'] );
	}

	/**
	 * @testdox Use case 9: a product switcher renders the declared product with its own record.
	 */
	public function test_product_switcher_renders_the_declared_product(): void {
		$this->seed_records(
			array(
				'switcher/22' => array(
					'draftCartItem' => array(
						'id'        => 22,
						'variation' => $this->blue_m(),
						'quantity'  => 2,
					),
				),
			)
		);

		$this->render( $this->declare( $this->scope( 23, null, 'switcher/23' ) ) . $this->declare( $this->scope( 22, $this->blue_m(), 'switcher/22' ) ) );

		$this->assertSame( 23, $this->read[0]['product']['id'] );
		$this->assertSame( 1, $this->read[0]['draftCartItem']['quantity'] );
		$this->assertSame( 2, $this->read[1]['draftCartItem']['quantity'] );
	}

	/**
	 * @testdox Use case 10: two variations, a gift message, a product selector and navigation sync render from their records.
	 */
	public function test_original_proposal_cases_render_from_their_records(): void {
		$green_m = array(
			array(
				'attribute' => 'Color',
				'value'     => 'green',
			),
			array(
				'attribute' => 'Size',
				'value'     => 'm',
			),
		);
		$this->seed_records(
			array(
				'gift'     => array(
					'draftCartItem' => array(
						'id'           => 22,
						'variation'    => $this->blue_m(),
						'gift_message' => 'Happy birthday',
					),
				),
				'selector' => array(
					'draftCartItem' => array(
						'id'        => 23,
						'variation' => null,
						'quantity'  => 2,
					),
				),
				'synced'   => array(
					'draftCartItem' => array(
						'id'        => 22,
						'variation' => $this->blue_s(),
					),
				),
			)
		);

		$this->render(
			$this->declare( $this->scope( 22, $this->blue_m(), 'variation-a' ) )
			. $this->declare( $this->scope( 22, $green_m, 'variation-b' ) )
			. $this->declare( $this->scope( 22, $this->blue_m(), 'gift' ) )
			. $this->declare( $this->scope( 22, $this->blue_m(), 'selector' ) )
			. $this->declare( $this->scope( 23, null, 'synced' ) )
		);

		$this->assertSame( array( 101, 102 ), array( $this->read[0]['product']['id'], $this->read[1]['product']['id'] ) );
		$this->assertSame(
			array(
				'id'           => 22,
				'variation'    => $this->blue_m(),
				'gift_message' => 'Happy birthday',
				'quantity'     => 1,
			),
			$this->read[2]['draftCartItem']
		);
		$this->assertSame( array( 23, null, 2 ), array( $this->read[3]['productId'], $this->read[3]['variation'], $this->read[3]['draftCartItem']['quantity'] ) );
		$this->assertSame( array( 22, $this->blue_s() ), array( $this->read[4]['productId'], $this->read[4]['variation'] ) );
	}

	/**
	 * @testdox Loading only the cart registers the scopes and the rows list, and adds no product data to the printed state.
	 */
	public function test_loading_the_cart_registers_scopes_without_product_data(): void {
		$this->reset_interactivity_state();
		$this->reset_blocks_shared_state();
		$product = \WC_Helper_Product::create_simple_product();
		WC()->cart->add_to_cart( $product->get_id() );

		BlocksSharedState::load_cart_state( 'I acknowledge that using private APIs means my theme or plugin will inevitably break in the next version of WooCommerce' );
		$state = wp_interactivity_state( 'woocommerce' );
		$data  = wp_interactivity()->filter_script_module_interactivity_data( array() );

		$this->assertInstanceOf( \Closure::class, $state['productScope'] );
		$this->assertCount( 1, $state['cartItemScopes']() );
		$this->assertArrayNotHasKey( 'products', $data['state']['woocommerce'] );
		$this->assertArrayNotHasKey( 'productVariations', $data['state']['woocommerce'] );
		$this->assertArrayNotHasKey( 'woocommerce/products', $data['state'] );

		WC()->cart->empty_cart();
	}

	/**
	 * @testdox A selection and a variation line's row resolve on product data and a cart as the loaders store them.
	 */
	public function test_scopes_resolve_on_loaded_product_data(): void {
		$this->reset_interactivity_state();
		$this->reset_blocks_shared_state();
		$this->reset_products_store();
		$consent                 = 'I acknowledge that using experimental APIs means my theme or plugin will inevitably break in the next version of WooCommerce';
		list( $tee, $variation ) = \WC_Helper_Product::create_variation_product_with_global_attributes(
			'Tee',
			array(
				'pa_size'   => 'huge',
				'pa_number' => '1',
			)
		);
		$cart_item_key           = WC()->cart->add_to_cart( $tee->get_id(), 2, $variation->get_id(), $variation->get_variation_attributes() );
		BlocksSharedState::load_cart_state( 'I acknowledge that using private APIs means my theme or plugin will inevitably break in the next version of WooCommerce' );
		$this->register_probe();
		$row       = $this->declare( $this->scope( null, null, null, $cart_item_key ) );
		$selection = array(
			array(
				'attribute' => 'size',
				'value'     => 'huge',
			),
			array(
				'attribute' => 'number',
				'value'     => '1',
			),
		);

		ProductsStore::load_product( $consent, $tee->get_id() );
		$this->render( $row );
		ProductsStore::load_variations( $consent, $tee->get_id() );
		$this->render( $row . $this->declare( $this->scope( $tee->get_id(), $selection ) ) );

		$this->assertCount( 3, $this->read, 'Every scope should resolve.' );
		list( $listed_row, $loaded_row, $tile ) = $this->read;
		$this->assertSame( $tee->get_id(), $listed_row['productId'], 'The listing product names a line whose variation is not loaded.' );
		$this->assertSame( $variation->get_id(), $loaded_row['product']['id'] );
		$this->assertEqualsCanonicalizing( $selection, $loaded_row['variation'] );
		$this->assertSame( $variation->get_id(), $tile['productVariation']['id'] );
		$this->assertSame( array( $cart_item_key ), array_column( $tile['cartItems'], 'key' ) );
	}

	/**
	 * Register the `probe` derived state, which records the scope of the element that binds it.
	 */
	private function register_probe(): void {
		wp_interactivity_state(
			'woocommerce',
			array(
				'probe' => function (): string {
					$this->read[] = wp_interactivity_state( 'woocommerce' )['productScope']();

					return '';
				},
			)
		);
	}

	/**
	 * Put the fixture's product data and the given cart lines in state, as the loaders do, and register the scopes.
	 *
	 * @param array|null $items The cart lines; the fixture's when null.
	 */
	private function seed( ?array $items = null ): void {
		$this->reset_interactivity_state();
		wp_interactivity_state(
			'woocommerce/products',
			array(
				'products'          => $this->fixture['products'],
				'productVariations' => $this->fixture['productVariations'],
			)
		);
		wp_interactivity_state(
			'woocommerce',
			array(
				'products'          => new ProductDataView( 'products' ),
				'productVariations' => new ProductDataView( 'productVariations' ),
				'cart'              => array( 'items' => $items ?? $this->fixture['cartItems'] ),
			)
		);
		$this->register_probe();
		ProductScopes::register();
	}

	/**
	 * Seed records in `state.productScopes`, as a server does.
	 *
	 * @param array $records Records by scope name.
	 */
	private function seed_records( array $records ): void {
		wp_interactivity_state( 'woocommerce', array( 'productScopes' => $records ) );
	}

	/**
	 * Resolve scopes of a product that take a selection from an element's declaration, the template, a record and a ref.
	 *
	 * @param mixed $selection  The selection.
	 * @param int   $product_id The product; the T-shirt by default.
	 * @return array The scopes.
	 */
	private function read_selection_from_every_place( $selection, int $product_id = 22 ): array {
		wp_interactivity_state(
			'woocommerce',
			array(
				'template' => array(
					'productId' => $product_id,
					'variation' => $selection,
					'scopeName' => 'template',
				),
			)
		);
		$this->seed_records(
			array(
				'seeded' => array(
					'draftCartItem' => array(
						'id'        => $product_id,
						'variation' => $selection,
					),
				),
			)
		);
		$declaration              = $this->scope( $product_id );
		$declaration['variation'] = $selection;

		$this->render( $this->declare( $declaration ) . $this->declare( null ) . $this->declare( $this->scope( $product_id, null, 'seeded' ) ) );

		return array( ...$this->read, wp_interactivity_state( 'woocommerce' )['findProductScope']( $declaration ) );
	}

	/**
	 * Markup that declares a scope in the reset form, reads it through the `probe` binding, then renders its content.
	 *
	 * @param array|null $declaration The declaration, or null to declare nothing.
	 * @param string     $content     The element's content.
	 * @return string
	 */
	private function declare( ?array $declaration, string $content = '' ): string {
		$attributes = null === $declaration
			? ''
			: ' data-wp-context=\'{"productScope":null}\' data-wp-context---product-scope=\'' . wp_json_encode( array( 'productScope' => $declaration ) ) . '\'';

		return '<div' . $attributes . '><i data-wp-text="state.probe"></i>' . $content . '</div>';
	}

	/**
	 * Process the markup's directives in the `woocommerce` namespace.
	 *
	 * @param string $markup The markup.
	 * @return string The processed markup.
	 */
	private function render( string $markup ): string {
		return wp_interactivity_process_directives( '<div data-wp-interactive="woocommerce">' . $markup . '</div>' );
	}

	/**
	 * A declaration with every key.
	 *
	 * @param int|null    $product_id    The product.
	 * @param array|null  $variation     The selection.
	 * @param string|null $scope_name    The scope name.
	 * @param string|null $cart_item_key The cart item key.
	 * @return array
	 */
	private function scope( ?int $product_id, ?array $variation = null, ?string $scope_name = null, ?string $cart_item_key = null ): array {
		return array(
			'productId'   => $product_id,
			'variation'   => $variation,
			'scopeName'   => $scope_name,
			'cartItemKey' => $cart_item_key,
		);
	}

	/**
	 * The fixture's cart line with this key.
	 *
	 * @param string $key The cart item key.
	 * @return array
	 */
	private function line( string $key ): array {
		return current( wp_list_filter( $this->fixture['cartItems'], array( 'key' => $key ) ) );
	}

	/**
	 * A selection of a color and a size.
	 *
	 * @param string $color The color's slug.
	 * @param mixed  $size  The size's value.
	 * @return array
	 */
	private function color_and_size( string $color, $size ): array {
		return array(
			array(
				'attribute' => 'Color',
				'value'     => $color,
			),
			array(
				'attribute' => 'Size',
				'value'     => $size,
			),
		);
	}

	/**
	 * A selection of the Skates' two attributes, both named Size.
	 *
	 * @param string|null $boot  The boot's size.
	 * @param string|null $blade The blade's size.
	 * @return array
	 */
	private function two_sizes( ?string $boot, ?string $blade ): array {
		return array(
			array(
				'attribute' => 'Size',
				'value'     => $boot,
			),
			array(
				'attribute' => 'Size',
				'value'     => $blade,
			),
		);
	}

	/**
	 * The T-shirt's Blue/M selection.
	 *
	 * @return array
	 */
	private function blue_m(): array {
		return array(
			array(
				'attribute' => 'Color',
				'value'     => 'blue',
			),
			array(
				'attribute' => 'Size',
				'value'     => 'm',
			),
		);
	}

	/**
	 * The T-shirt's Blue/S selection.
	 *
	 * @return array
	 */
	private function blue_s(): array {
		return array(
			array(
				'attribute' => 'Color',
				'value'     => 'blue',
			),
			array(
				'attribute' => 'Size',
				'value'     => 's',
			),
		);
	}

	/**
	 * The Red selection.
	 *
	 * @return array
	 */
	private function red(): array {
		return array(
			array(
				'attribute' => 'Color',
				'value'     => 'red',
			),
		);
	}

	/**
	 * The Mug's small size, whose attribute label differs from its slug, `pa_tamano`.
	 *
	 * @return array
	 */
	private function pequeno(): array {
		return array(
			array(
				'attribute' => 'Tamaño',
				'value'     => 'pequeno',
			),
		);
	}

	/**
	 * Clear the interactivity state, which WordPress offers no public way to reset.
	 */
	private function reset_interactivity_state(): void {
		$api        = wp_interactivity();
		$reflection = new \ReflectionClass( $api );
		foreach ( array( 'state_data', 'config_data', 'derived_state_closures' ) as $name ) {
			$property = $reflection->getProperty( $name );
			$property->setAccessible( true );
			$property->setValue( $api, array() );
		}
	}

	/**
	 * Let BlocksSharedState load the cart again.
	 */
	private function reset_blocks_shared_state(): void {
		$property = ( new \ReflectionClass( BlocksSharedState::class ) )->getProperty( 'blocks_shared_cart_state' );
		$property->setAccessible( true );
		$property->setValue( null, null );
	}

	/**
	 * Let ProductsStore load products again.
	 */
	private function reset_products_store(): void {
		$reflection = new \ReflectionClass( ProductsStore::class );
		foreach ( array(
			'products'                 => array(),
			'product_variations'       => array(),
			'loaded_variation_parents' => array(),
			'getters_registered'       => false,
		) as $name => $value ) {
			$property = $reflection->getProperty( $name );
			$property->setAccessible( true );
			$property->setValue( null, $value );
		}
	}
}
