<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\SharedStores;

use Automattic\WooCommerce\Blocks\Domain\Services\Hydration;
use Automattic\WooCommerce\Blocks\Package;
use Automattic\WooCommerce\Blocks\SharedStores\ProductsStore as TestedProductsStore;
use Automattic\WooCommerce\Blocks\Utils\BlocksSharedState;
use WC_Helper_Product;
use WC_Product_Grouped;

/**
 * Tests for the ProductsStore shared store.
 */
class ProductsStore extends \WC_Unit_Test_Case {

	/**
	 * Consent string required by the ProductsStore API.
	 *
	 * @var string
	 */
	protected $consent = 'I acknowledge that using experimental APIs means my theme or plugin will inevitably break in the next version of WooCommerce';

	/**
	 * The Interactivity API store namespace under test.
	 *
	 * @var string
	 */
	protected $store_namespace = 'woocommerce/products';

	/**
	 * Captured original Hydration registry entry for restoration in tearDown.
	 *
	 * @var mixed
	 */
	protected $original_hydration_registry_entry = null;

	/**
	 * Start from empty ProductsStore statics, since block renders in other test classes fill them.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->reset_products_store_static_state();
	}

	/**
	 * Reset static state on the ProductsStore and the global
	 * WP_Interactivity_API instance between tests so state does not bleed.
	 */
	public function tearDown(): void {
		$this->reset_products_store_static_state();
		$this->reset_interactivity_state();
		$this->restore_hydration_container_entry();
		parent::tearDown();
	}

	/**
	 * @testdox load_product() rejects calls without the consent string.
	 */
	public function test_load_product_throws_without_consent(): void {
		$this->expectException( \InvalidArgumentException::class );

		TestedProductsStore::load_product( 'nope', 123 );
	}

	/**
	 * @testdox load_variations() rejects calls without the consent string.
	 */
	public function test_load_variations_throws_without_consent(): void {
		$this->expectException( \InvalidArgumentException::class );

		TestedProductsStore::load_variations( 'nope', 123 );
	}

	/**
	 * @testdox load_purchasable_child_products() rejects calls without the consent string.
	 */
	public function test_load_purchasable_child_products_throws_without_consent(): void {
		$this->expectException( \InvalidArgumentException::class );

		TestedProductsStore::load_purchasable_child_products( 'nope', 123 );
	}

	/**
	 * @testdox load_product() hydrates interactivity state with the product payload.
	 */
	public function test_load_product_populates_state(): void {
		$product = WC_Helper_Product::create_simple_product();

		$result = TestedProductsStore::load_product( $this->consent, $product->get_id() );

		$state = wp_interactivity_state( $this->store_namespace );

		$this->assertArrayHasKey( 'products', $state );
		$this->assertArrayHasKey( $product->get_id(), $state['products'] );
		$this->assertSame( $product->get_name(), $state['products'][ $product->get_id() ]['name'] );
		$this->assertSame( $product->get_name(), $result['name'], 'Return value should contain the product data.' );

		$product->delete( true );
	}

	/**
	 * @testdox load_product() fetches each product ID from REST only once.
	 */
	public function test_load_product_is_memoized_per_id(): void {
		$product = WC_Helper_Product::create_simple_product();

		$fake_hydration = $this->create_counting_hydration(
			array(
				'body' => array(
					'id'   => $product->get_id(),
					'name' => 'Fake Product',
				),
			)
		);
		$this->inject_hydration( $fake_hydration );

		TestedProductsStore::load_product( $this->consent, $product->get_id() );
		TestedProductsStore::load_product( $this->consent, $product->get_id() );

		$this->assertSame( 1, $fake_hydration->call_count, 'Should fetch only once per product ID.' );

		$product->delete( true );
	}

	/**
	 * @testdox load_variations() hydrates interactivity state with every child variation.
	 */
	public function test_load_variations_populates_state(): void {
		$product       = WC_Helper_Product::create_variation_product();
		$variation_ids = $product->get_children();

		$result = TestedProductsStore::load_variations( $this->consent, $product->get_id() );

		$state = wp_interactivity_state( $this->store_namespace );

		$this->assertArrayHasKey( 'productVariations', $state );
		$this->assertNotEmpty( $result, 'Should return loaded variations.' );

		foreach ( $variation_ids as $variation_id ) {
			$this->assertArrayHasKey(
				$variation_id,
				$state['productVariations'],
				"Variation {$variation_id} should be in state."
			);
		}

		$product->delete( true );
	}

	/**
	 * @testdox load_variations() does not hydrate descriptions protected by the parent product password.
	 */
	public function test_load_variations_omits_parent_password_protected_descriptions(): void {
		$product      = WC_Helper_Product::create_variation_product();
		$variation_id = $product->get_children()[0];
		$variation    = wc_get_product( $variation_id );
		$variation->set_description( 'Protected variation description' );
		$variation->save();
		$product->set_post_password( 'secret' );
		$product->save();

		$result = TestedProductsStore::load_variations( $this->consent, $product->get_id() );

		$this->assertSame(
			'',
			$result[ $variation_id ]['description'],
			'Variation descriptions should be omitted until the parent product password is entered.'
		);

		$product->delete( true );
	}

	/**
	 * @testdox load_variations() fetches each parent product from REST only once.
	 */
	public function test_load_variations_is_memoized_per_parent(): void {
		$product = WC_Helper_Product::create_variation_product();

		$fake_hydration = $this->create_counting_hydration(
			array(
				'body' => array(
					array(
						'id'     => 999,
						'parent' => $product->get_id(),
						'name'   => 'Fake Variation',
					),
				),
			)
		);
		$this->inject_hydration( $fake_hydration );

		TestedProductsStore::load_variations( $this->consent, $product->get_id() );
		$second = TestedProductsStore::load_variations( $this->consent, $product->get_id() );

		$this->assertSame( 1, $fake_hydration->call_count, 'Should fetch only once per parent.' );
		$this->assertArrayHasKey( 999, $second, 'Second call should return the cached variations for the parent.' );

		$reflection = new \ReflectionClass( TestedProductsStore::class );
		$latch      = $reflection->getProperty( 'loaded_variation_parents' );
		$latch->setAccessible( true );
		$loaded = $latch->getValue();
		$this->assertArrayHasKey(
			$product->get_id(),
			$loaded,
			'loaded_variation_parents should record the parent ID.'
		);

		$product->delete( true );
	}

	/**
	 * @testdox load_variations() returns only the variations belonging to the requested parent.
	 */
	public function test_load_variations_second_call_filters_by_parent(): void {
		$reflection = new \ReflectionClass( TestedProductsStore::class );
		$variations = $reflection->getProperty( 'product_variations' );
		$variations->setAccessible( true );
		$loaded = $reflection->getProperty( 'loaded_variation_parents' );
		$loaded->setAccessible( true );

		$variations->setValue(
			null,
			array(
				10 => array(
					'id'     => 10,
					'parent' => 1,
				),
				20 => array(
					'id'     => 20,
					'parent' => 2,
				),
				30 => array(
					'id'     => 30,
					'parent' => 1,
				),
			)
		);
		$loaded->setValue( null, array( 1 => true ) );

		$result = TestedProductsStore::load_variations( $this->consent, 1 );

		$this->assertCount( 2, $result );
		$this->assertArrayHasKey( 10, $result );
		$this->assertArrayHasKey( 30, $result );
		$this->assertArrayNotHasKey( 20, $result );
	}

	/**
	 * @testdox load_purchasable_child_products() returns an empty array for an unknown parent ID.
	 */
	public function test_load_purchasable_child_products_returns_empty_for_bogus_id(): void {
		$result = TestedProductsStore::load_purchasable_child_products( $this->consent, 999999999 );

		$this->assertSame( array(), $result );
	}

	/**
	 * @testdox load_purchasable_child_products() returns an empty array for a grouped product with no children.
	 */
	public function test_load_purchasable_child_products_returns_empty_for_childless_parent(): void {
		$grouped = new WC_Product_Grouped();
		$grouped->set_name( 'Empty Grouped' );
		$grouped->save();

		$result = TestedProductsStore::load_purchasable_child_products( $this->consent, $grouped->get_id() );

		$this->assertSame( array(), $result );

		$grouped->delete( true );
	}

	/**
	 * @testdox load_purchasable_child_products() excludes non-purchasable children.
	 */
	public function test_load_purchasable_child_products_filters_non_purchasable(): void {
		$purchasable     = WC_Helper_Product::create_simple_product();
		$non_purchasable = WC_Helper_Product::create_simple_product();

		$grouped = new WC_Product_Grouped();
		$grouped->set_name( 'Grouped With Mixed Children' );
		$grouped->set_children( array( $purchasable->get_id(), $non_purchasable->get_id() ) );
		$grouped->save();

		$fake_hydration = $this->create_counting_hydration(
			array(
				'body' => array(
					array(
						'id'             => $purchasable->get_id(),
						'name'           => 'Purchasable',
						'is_purchasable' => true,
					),
					array(
						'id'             => $non_purchasable->get_id(),
						'name'           => 'Not Purchasable',
						'is_purchasable' => false,
					),
				),
			)
		);
		$this->inject_hydration( $fake_hydration );

		$result = TestedProductsStore::load_purchasable_child_products( $this->consent, $grouped->get_id() );

		$this->assertCount( 1, $result, 'Only purchasable children should be returned.' );
		$this->assertArrayHasKey( $purchasable->get_id(), $result );
		$this->assertArrayNotHasKey( $non_purchasable->get_id(), $result );

		$grouped->delete( true );
		$purchasable->delete( true );
		$non_purchasable->delete( true );
	}

	/**
	 * @testdox register_getters() registers the derived state closures exactly once.
	 */
	public function test_register_getters_is_idempotent(): void {
		$product = WC_Helper_Product::create_simple_product();

		$reflection = new \ReflectionClass( TestedProductsStore::class );
		$flag       = $reflection->getProperty( 'getters_registered' );
		$flag->setAccessible( true );

		$this->assertFalse( $flag->getValue() );

		TestedProductsStore::load_product( $this->consent, $product->get_id() );
		$this->assertTrue( $flag->getValue() );

		TestedProductsStore::load_product( $this->consent, $product->get_id() );
		TestedProductsStore::load_variations( $this->consent, $product->get_id() );

		$this->assertTrue( $flag->getValue(), 'getters_registered should remain true.' );

		$state = wp_interactivity_state( $this->store_namespace );
		$this->assertArrayHasKey( 'mainProductInContext', $state );
		$this->assertArrayHasKey( 'productVariationInContext', $state );
		$this->assertArrayHasKey( 'productInContext', $state );
		$this->assertInstanceOf( \Closure::class, $state['mainProductInContext'] );
		$this->assertInstanceOf( \Closure::class, $state['productVariationInContext'] );
		$this->assertInstanceOf( \Closure::class, $state['productInContext'] );

		$product->delete( true );
	}

	/**
	 * @testdox state.mainProductInContext resolves to the hydrated product matching state.productId.
	 */
	public function test_product_getter_reads_from_state(): void {
		$this->setExpectedIncorrectUsage( 'WP_Interactivity_API::get_context' );

		$product = WC_Helper_Product::create_simple_product();

		TestedProductsStore::load_product( $this->consent, $product->get_id() );

		wp_interactivity_state(
			$this->store_namespace,
			array( 'productId' => $product->get_id() )
		);

		$state   = wp_interactivity_state( $this->store_namespace );
		$closure = $state['mainProductInContext'];
		$this->assertInstanceOf( \Closure::class, $closure );

		$resolved = $closure();

		$this->assertIsArray( $resolved );
		$this->assertSame( $product->get_name(), $resolved['name'] );

		$product->delete( true );
	}

	/**
	 * @testdox state.productVariationInContext resolves to the hydrated variation matching state.variationId.
	 */
	public function test_selected_variation_getter_reads_from_state(): void {
		$this->setExpectedIncorrectUsage( 'WP_Interactivity_API::get_context' );

		$product       = WC_Helper_Product::create_variation_product();
		$variation_ids = $product->get_children();
		$variation_id  = (int) $variation_ids[0];

		TestedProductsStore::load_variations( $this->consent, $product->get_id() );

		wp_interactivity_state(
			$this->store_namespace,
			array( 'variationId' => $variation_id )
		);

		$state   = wp_interactivity_state( $this->store_namespace );
		$closure = $state['productVariationInContext'];
		$this->assertInstanceOf( \Closure::class, $closure );

		$resolved = $closure();

		$this->assertIsArray( $resolved );
		$this->assertSame( $variation_id, $resolved['id'] );

		$product->delete( true );
	}

	/**
	 * @testdox state.productInContext unwraps closure getters and falls back to the product when no variation is selected.
	 */
	public function test_product_in_context_unwraps_closure_selected_variation(): void {
		$this->setExpectedIncorrectUsage( 'WP_Interactivity_API::get_context' );

		$product = WC_Helper_Product::create_simple_product();

		TestedProductsStore::load_product( $this->consent, $product->get_id() );

		wp_interactivity_state(
			$this->store_namespace,
			array( 'productId' => $product->get_id() )
		);

		$state = wp_interactivity_state( $this->store_namespace );

		$this->assertInstanceOf(
			\Closure::class,
			$state['productVariationInContext'],
			'productVariationInContext should still be a Closure at the point productInContext unwraps it.'
		);

		$resolved = $state['productInContext']();

		$this->assertIsArray(
			$resolved,
			'productInContext should unwrap the closures and fall through to the product branch when no variation is selected.'
		);
		$this->assertSame( $product->get_name(), $resolved['name'] );

		$product->delete( true );
	}

	/**
	 * @testdox The woocommerce store's products and productVariations return the record a loader loaded under each ID.
	 */
	public function test_woocommerce_store_reads_loaded_product_data_by_id(): void {
		$product      = WC_Helper_Product::create_variation_product();
		$variation_id = $product->get_children()[0];

		$loaded_product    = TestedProductsStore::load_product( $this->consent, $product->get_id() );
		$loaded_variations = TestedProductsStore::load_variations( $this->consent, $product->get_id() );

		$state = wp_interactivity_state( 'woocommerce' );

		$this->assertTrue( isset( $state['products'][ $product->get_id() ] ) );
		$this->assertSame( $loaded_product['name'], $state['products'][ $product->get_id() ]['name'] ?? null );
		$this->assertTrue( isset( $state['productVariations'][ $variation_id ] ) );
		$this->assertSame( $loaded_variations[ $variation_id ]['sku'], $state['productVariations'][ $variation_id ]['sku'] ?? null );
		$this->assertNull( $state['products'][999999] ?? null, 'An ID no loader loaded should read as null.' );
		$this->assertFalse( isset( $state['productVariations'][999999] ) );
	}

	/**
	 * @testdox Directives bound to the woocommerce store's product data render the loaded values on the server.
	 */
	public function test_woocommerce_store_product_data_renders_in_directives(): void {
		$product      = WC_Helper_Product::create_variation_product();
		$variation_id = $product->get_children()[0];

		TestedProductsStore::load_product( $this->consent, $product->get_id() );
		TestedProductsStore::load_variations( $this->consent, $product->get_id() );

		$html = wp_interactivity_process_directives(
			sprintf(
				'<div data-wp-interactive="woocommerce"><span id="product" data-wp-text="state.products.%d.name"></span><span id="variation" data-wp-text="state.productVariations.%d.sku"></span><span id="absent" data-wp-text="state.products.999999.name"></span></div>',
				$product->get_id(),
				$variation_id
			)
		);

		$this->assertStringContainsString( '<span id="product" data-wp-text="state.products.' . $product->get_id() . '.name">' . $product->get_name() . '</span>', $html );
		$this->assertStringContainsString( '>' . wc_get_product( $variation_id )->get_sku() . '</span>', $html );
		$this->assertStringContainsString( '<span id="absent" data-wp-text="state.products.999999.name"></span>', $html );
	}

	/**
	 * @testdox Directives bound to state.productScope render the seed's, the product's and the cart line's values once product data is loaded, and no seed for a scope without a name.
	 */
	public function test_product_scope_directives_render_seed_product_and_cart_line(): void {
		$this->reset_interactivity_state();
		$variable     = WC_Helper_Product::create_variation_product();
		$simple       = WC_Helper_Product::create_simple_product();
		$attributes   = array(
			'attribute_pa_size'   => 'huge',
			'attribute_pa_colour' => 'red',
			'attribute_pa_number' => '2',
		);
		$variation_id = ( new \WC_Product_Data_Store_CPT() )->find_matching_product_variation( $variable, $attributes );
		// The cart line then names the term "Bright Red" where the selection carries its slug, "red".
		wp_update_term( get_term_by( 'slug', 'red', 'pa_colour' )->term_id, 'pa_colour', array( 'name' => 'Bright Red' ) );
		WC()->cart->add_to_cart( $variable->get_id(), 2, $variation_id, $attributes );

		$this->assertArrayNotHasKey( 'productScope', wp_interactivity_state( 'woocommerce' ), 'A page that loads no product data should get no productScope.' );

		try {
			$this->reset_cart_state();
			BlocksSharedState::load_cart_state( 'I acknowledge that using private APIs means my theme or plugin will inevitably break in the next version of WooCommerce' );
			TestedProductsStore::load_product( $this->consent, $variable->get_id() );
			TestedProductsStore::load_variations( $this->consent, $variable->get_id() );
			TestedProductsStore::load_product( $this->consent, $simple->get_id() );
			$selection = array(
				array(
					'attribute' => 'attribute_pa_size',
					'value'     => 'huge',
				),
				array(
					'attribute' => 'Colour',
					'value'     => 'red',
				),
				array(
					'attribute' => 'number',
					'value'     => '2',
				),
			);
			wp_interactivity_state(
				'woocommerce',
				array(
					'template'      => array(
						'productId' => $simple->get_id(),
						'variation' => null,
					),
					'productScopes' => array(
						'form' => array(
							'draftCartItem' => array(
								'id'        => $variable->get_id(),
								'variation' => $selection,
								'quantity'  => 4,
							),
						),
						'wc:'  => array(
							'draftCartItem' => array(
								'id'       => $simple->get_id(),
								'quantity' => 9,
							),
						),
					),
				)
			);

			$bindings = '<i class="id" data-wp-text="state.productScope.productId"></i>'
				. '<i class="product" data-wp-text="state.productScope.product.id"></i>'
				. '<i class="base" data-wp-text="state.productScope.baseProduct.name"></i>'
				. '<i class="quantity" data-wp-text="state.productScope.draftCartItem.quantity"></i>'
				. '<i class="in-cart" data-wp-text="state.productScope.cartItem.quantity"></i>'
				. '<i class="scope" data-wp-text="state.productScope.scopeName"></i>'
				. '<button data-wp-bind--disabled="!state.productScope.productVariation"></button>';
			$html     = wp_interactivity_process_directives(
				'<div data-wp-interactive="woocommerce">'
				. '<p data-wp-context=\'{ "productId": ' . $variable->get_id() . ', "scopeName": "form" }\'>' . $bindings . '</p>'
				. '<p data-wp-context=\'{ "scopeName": "page" }\'>' . $bindings . '</p>'
				. '<p data-wp-context=\'' . wp_json_encode(
					array(
						'productId' => $variable->get_id(),
						'variation' => $selection,
					)
				) . '\'>' . $bindings . '</p>'
				. '<p data-wp-context=\'{ "scopeName": "form" }\'><b data-wp-context=\'{ "cartItemKey": null }\'>' . $bindings . '</b></p>'
				. '<em data-wp-text="state.template.productId"></em>'
				. '</div>'
			);
		} finally {
			$this->reset_cart_state();
		}

		list( , $seeded_scope, $template_scope, $unnamed_scope, $nested_scope ) = explode( '<p ', $html );

		$this->assertSame(
			array( (string) $variable->get_id(), (string) $variation_id, $variable->get_name(), '4', '2', 'form' ),
			$this->get_bound_texts( $seeded_scope ),
			'A seeded scope should render its seed, the variation its selection matches, and that variation\'s cart line.'
		);
		$this->assertStringContainsString( '<button data-wp-bind--disabled', $seeded_scope, 'A scope with a matching variation should not disable the button.' );
		$this->assertSame(
			array( (string) $simple->get_id(), (string) $simple->get_id(), $simple->get_name(), '1', '', 'page' ),
			$this->get_bound_texts( $template_scope ),
			'A scope that declares no product should render the template\'s product, quantity 1 and no cart line.'
		);
		$this->assertStringContainsString( '<button disabled data-wp-bind--disabled', $template_scope, 'A scope without a variation should disable the button.' );
		$this->assertSame(
			array( (string) $variable->get_id(), (string) $variation_id, $variable->get_name(), '1', '2', '' ),
			$this->get_bound_texts( $unnamed_scope ),
			'A scope without a name should render its declared product and selection, quantity 1 and no name, whatever the seeds hold.'
		);
		$this->assertSame(
			array( (string) $variable->get_id(), (string) $variation_id, $variable->get_name(), '4', '2', 'form' ),
			$this->get_bound_texts( $nested_scope ),
			'A scope that inherits its name should render the seed at that name.'
		);
		$this->assertStringContainsString( '>' . $simple->get_id() . '</em>', $html );
	}

	/**
	 * @testdox state.productScope reads a field from the seed, then from the context, and resolves malformed input to nothing.
	 */
	public function test_product_scope_reads_seed_then_context_and_tolerates_malformed_input(): void {
		$variable = WC_Helper_Product::create_variation_product();
		$simple   = WC_Helper_Product::create_simple_product();
		TestedProductsStore::load_product( $this->consent, $variable->get_id() );
		TestedProductsStore::load_variations( $this->consent, $variable->get_id() );
		TestedProductsStore::load_product( $this->consent, $simple->get_id() );
		wp_interactivity_state(
			'woocommerce',
			array(
				'productScopes' => array(
					'seeded' => array( 'draftCartItem' => array( 'id' => $simple->get_id() ) ),
					'no-id'  => array( 'draftCartItem' => array( 'id' => null ) ),
					'broken' => 'not a record',
				),
			)
		);

		$bindings = '<i class="id" data-wp-text="state.productScope.productId"></i>'
			. '<i class="product" data-wp-text="state.productScope.product.name"></i>'
			. '<i class="scope" data-wp-text="state.productScope.scopeName"></i>';
		$html     = wp_interactivity_process_directives(
			'<div data-wp-interactive="woocommerce">'
			. '<p data-wp-context=\'{ "productId": ' . $variable->get_id() . ', "scopeName": "seeded" }\'>' . $bindings . '</p>'
			// A selection that leaves attributes of every "huge" variation unselected matches none.
			. '<p data-wp-context=\'{ "productId": ' . $variable->get_id() . ', "variation": [ { "attribute": "size", "value": "huge" } ] }\'>' . $bindings . '</p>'
			. '<p data-wp-context=\'{ "productId": [ 1 ], "variation": "red", "scopeName": "broken", "cartItemKey": 5 }\'>' . $bindings . '</p>'
			. '<p data-wp-context=\'{ "productId": ' . $simple->get_id() . ', "scopeName": "no-id" }\'>' . $bindings . '</p>'
			. '</div>'
		);

		list( , $seeded_scope, $declared_scope, $malformed_scope, $no_id_scope ) = explode( '<p ', $html );

		$this->assertSame( array( (string) $simple->get_id(), $simple->get_name(), 'seeded' ), $this->get_bound_texts( $seeded_scope ), 'A seed\'s product should win over the declared one.' );
		$this->assertSame( array( (string) $variable->get_id(), $variable->get_name(), '' ), $this->get_bound_texts( $declared_scope ), 'An incomplete selection should resolve to the parent product.' );
		$this->assertSame( array( '', '', 'broken' ), $this->get_bound_texts( $malformed_scope ), 'Malformed input should resolve to no product.' );
		$this->assertSame( array( (string) $simple->get_id(), $simple->get_name(), 'no-id' ), $this->get_bound_texts( $no_id_scope ), 'A seed without a product should leave the declared one.' );
	}

	/**
	 * The texts that data-wp-text directives rendered in the `<i>` elements of a piece of HTML, in order.
	 *
	 * @param string $html The processed HTML.
	 * @return string[]
	 */
	private function get_bound_texts( string $html ): array {
		preg_match_all( '#<i [^>]*>([^<]*)</i>#', $html, $matches );

		return $matches[1];
	}

	/**
	 * Make BlocksSharedState forget the cart it published, so the next load reads the current cart.
	 */
	private function reset_cart_state(): void {
		$property = new \ReflectionProperty( BlocksSharedState::class, 'blocks_shared_cart_state' );
		$property->setAccessible( true );
		$property->setValue( null, null );
	}

	/**
	 * Create an anonymous Hydration stand-in that counts how many times
	 * get_rest_api_response_data was called and returns a canned response.
	 *
	 * @param array $response The response to return from get_rest_api_response_data.
	 * @return object A fake Hydration with public `$call_count`.
	 */
	private function create_counting_hydration( array $response ): object {
		return new class( $response ) {
			/**
			 * The canned response.
			 *
			 * @var array
			 */
			private array $response;

			/**
			 * How many times get_rest_api_response_data was called.
			 *
			 * @var int
			 */
			public int $call_count = 0;

			/**
			 * Constructor.
			 *
			 * @param array $response The canned response.
			 */
			public function __construct( array $response ) {
				$this->response = $response;
			}

			/**
			 * Mimic Hydration::get_rest_api_response_data.
			 *
			 * @param string $path The REST path (ignored).
			 * @return array The canned response.
			 */
			public function get_rest_api_response_data( string $path ): array {
				// Avoid parameter not used PHPCS errors.
				unset( $path );
				++$this->call_count;
				return $this->response;
			}
		};
	}

	/**
	 * Swap the Hydration entry in the Blocks DI container with a fake. Also
	 * captures the original entry so tearDown() can restore it.
	 *
	 * @param object $fake The fake Hydration instance.
	 */
	private function inject_hydration( object $fake ): void {
		$container            = Package::container();
		$container_reflection = new \ReflectionClass( $container );
		$registry_property    = $container_reflection->getProperty( 'registry' );
		$registry_property->setAccessible( true );
		$registry = $registry_property->getValue( $container );

		if ( null === $this->original_hydration_registry_entry ) {
			$this->original_hydration_registry_entry = $registry[ Hydration::class ] ?? false;
		}

		$shared_type_class            = 'Automattic\\WooCommerce\\Blocks\\Registry\\SharedType';
		$registry[ Hydration::class ] = new $shared_type_class(
			function () use ( $fake ) {
				return $fake;
			}
		);

		$registry_property->setValue( $container, $registry );
	}

	/**
	 * Restore the original Hydration entry in the container registry, if we
	 * swapped it during a test.
	 */
	private function restore_hydration_container_entry(): void {
		if ( null === $this->original_hydration_registry_entry ) {
			return;
		}

		$container            = Package::container();
		$container_reflection = new \ReflectionClass( $container );
		$registry_property    = $container_reflection->getProperty( 'registry' );
		$registry_property->setAccessible( true );
		$registry = $registry_property->getValue( $container );

		if ( false === $this->original_hydration_registry_entry ) {
			unset( $registry[ Hydration::class ] );
		} else {
			$registry[ Hydration::class ] = $this->original_hydration_registry_entry;
		}

		$registry_property->setValue( $container, $registry );
		$this->original_hydration_registry_entry = null;
	}

	/**
	 * Reset the four private static properties on ProductsStore.
	 */
	private function reset_products_store_static_state(): void {
		$reflection = new \ReflectionClass( TestedProductsStore::class );

		foreach ( array( 'products', 'product_variations', 'loaded_variation_parents' ) as $name ) {
			$property = $reflection->getProperty( $name );
			$property->setAccessible( true );
			$property->setValue( null, array() );
		}

		$flag = $reflection->getProperty( 'getters_registered' );
		$flag->setAccessible( true );
		$flag->setValue( null, false );
	}

	/**
	 * Clear the global WP_Interactivity_API state store so tests do not bleed
	 * state into each other. WordPress core does not expose a public reset
	 * helper, so we reach in via reflection.
	 */
	private function reset_interactivity_state(): void {
		if ( ! function_exists( 'wp_interactivity' ) ) {
			return;
		}

		$api = wp_interactivity();
		if ( ! is_object( $api ) ) {
			return;
		}

		$reflection = new \ReflectionClass( $api );
		foreach ( array( 'state_data', 'config_data', 'derived_state_closures' ) as $name ) {
			if ( ! $reflection->hasProperty( $name ) ) {
				continue;
			}
			$property = $reflection->getProperty( $name );
			$property->setAccessible( true );
			$property->setValue( $api, array() );
		}
	}
}
