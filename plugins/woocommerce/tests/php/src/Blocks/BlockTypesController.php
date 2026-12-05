<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks;

use Automattic\WooCommerce\Blocks\Assets\Api;
use Automattic\WooCommerce\Blocks\BlockTypesController as TestedBlockTypesController;
use Automattic\WooCommerce\Blocks\Package;
use Automattic\WooCommerce\Tests\Blocks\Mocks\AssetDataRegistryMock;
use WC_Unit_Test_Case;

/**
 * Unit tests for the BlockTypesController class.
 */
class BlockTypesController extends WC_Unit_Test_Case {

	/**
	 * Holds the BlockTypesController under test.
	 *
	 * @var TestedBlockTypesController The BlockTypesController under test.
	 */
	private $block_types_controller;

	/**
	 * Sets up a new TestedBlockTypesController so it can be tested.
	 *
	 * @return void
	 * @throws \Exception If there is no dependency for the given identifier in the container the setup will fail.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->block_types_controller = new TestedBlockTypesController(
			Package::container()->get( Api::class ),
			new AssetDataRegistryMock( Package::container()->get( API::class ) )
		);
	}

	/**
	 * @testdox Should identify blocks that should have data attributes.
	 */
	public function test_block_should_have_data_attributes(): void {

		// A block that will not be allowed data attributes.
		register_block_type(
			'unrelated-namespace/unrelated-block-name',
		);

		// A block that will be allowed explicitly by full name.
		register_block_type(
			'namespace/allowed-block-name',
		);

		// A block that will be allowed explicitly by full name.
		register_block_type(
			'allowed-namespace/block-name',
			[
				'parent' => [ 'core/paragraph' ],
			]
		);

		// A block that will be allowed because it has a parent with a woocommerce namespace.
		register_block_type(
			'child-of-woo/block-name',
			[
				'parent' => [ 'woocommerce/checkout-contact-information-block' ],
			]
		);

		$answer = $this->block_types_controller->block_should_have_data_attributes( 'unrelated-namespace/unrelated-block-name' );
		$this->assertFalse( $answer );

		add_filter(
			'__experimental_woocommerce_blocks_add_data_attributes_to_block',
			function ( $blocks ) {
				$blocks[] = 'namespace/allowed-block-name';
				return $blocks;
			}
		);
		$answer = $this->block_types_controller->block_should_have_data_attributes( 'namespace/allowed-block-name' );
		$this->assertTrue( $answer );

		add_filter(
			'__experimental_woocommerce_blocks_add_data_attributes_to_namespace',
			function ( $namespaces ) {
				$namespaces[] = 'allowed-namespace';
				return $namespaces;
			}
		);
		$answer = $this->block_types_controller->block_should_have_data_attributes( 'allowed-namespace/block-name' );
		$this->assertTrue( $answer );

		$answer = $this->block_types_controller->block_should_have_data_attributes( 'child-of-woo/block-name' );
		$this->assertTrue( $answer );
	}

	/**
	 * @testdox register_block_patterns() registers the patterns referenced by the installed Cart page.
	 */
	public function test_register_block_patterns_registers_installed_cart_page_patterns(): void {
		$registry = \WP_Block_Patterns_Registry::get_instance();

		// The default Cart page created at install references these patterns
		// (see WC_Install::get_cart_block_content()). Registering them here rather than
		// in the Cart block type means the page can still resolve the references when
		// the Cart block itself is not registered.
		$slugs = array( 'woocommerce/cart-empty-message', 'woocommerce/cart-new-in-store-message', 'woocommerce/cart-cross-sells-message' );

		foreach ( $slugs as $slug ) {
			if ( $registry->is_registered( $slug ) ) {
				unregister_block_pattern( $slug );
			}
		}

		$this->block_types_controller->register_block_patterns();

		foreach ( $slugs as $slug ) {
			$this->assertTrue(
				$registry->is_registered( $slug ),
				"BlockTypesController::register_block_patterns() should register {$slug}; the installed Cart page depends on it."
			);
		}
	}

	/**
	 * @testdox Should use the WooCommerce version when a bundled block.json omits one.
	 */
	public function test_block_json_style_without_version_uses_woocommerce_version(): void {
		$metadata = array(
			'name' => 'woocommerce/product-filter-chips',
			'file' => WC_ABSPATH . 'assets/client/blocks/product-filter-chips/block.json',
		);

		$result = $this->block_types_controller->handle_block_type_metadata( $metadata );

		$this->assertSame( 'wc-' . WC_VERSION, $result['version'] );
	}

	/**
	 * @testdox Should keep a version a bundled block.json already declares.
	 */
	public function test_block_json_keeps_explicit_version(): void {
		$metadata = array(
			'name'    => 'woocommerce/mini-cart',
			'file'    => WC_ABSPATH . 'assets/client/blocks/mini-cart/block.json',
			'version' => '1.0.0',
		);

		$result = $this->block_types_controller->handle_block_type_metadata( $metadata );

		$this->assertSame( '1.0.0', $result['version'] );
	}

	/**
	 * @testdox Should leave block metadata from outside WooCommerce unchanged.
	 */
	public function test_block_json_outside_woocommerce_keeps_omitted_version(): void {
		$metadata = array(
			'name' => 'example/block',
			'file' => '/tmp/example/block.json',
		);

		$result = $this->block_types_controller->handle_block_type_metadata( $metadata );

		$this->assertArrayNotHasKey( 'version', $result );
	}

	/**
	 * @testdox Should output a hidden redirect field on the login and registration forms when redirect_to is set.
	 *
	 * @dataProvider redirect_to_form_hooks_provider
	 *
	 * @param string $hook The form hook to fire.
	 */
	public function test_redirect_to_field_outputs_hidden_input( string $hook ): void {
		$_GET['redirect_to'] = 'https://example.com/product/?a=1&b=2';

		try {
			ob_start();
			// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Firing the form hook under test.
			do_action( $hook );
			$output = ob_get_clean();
		} finally {
			unset( $_GET['redirect_to'] );
		}

		$this->assertStringContainsString( '<input type="hidden" name="redirect" value="https://example.com/product/?a=1&amp;b=2" />', $output );
	}

	/**
	 * @testdox Should output nothing on the login and registration forms when redirect_to is empty.
	 *
	 * @dataProvider redirect_to_form_hooks_provider
	 *
	 * @param string $hook The form hook to fire.
	 */
	public function test_redirect_to_field_outputs_nothing_without_redirect_to( string $hook ): void {
		unset( $_GET['redirect_to'] );

		ob_start();
		// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Firing the form hook under test.
		do_action( $hook );
		$output = ob_get_clean();

		$this->assertSame( '', $output );
	}

	/**
	 * Form hooks that should receive the hidden redirect field.
	 *
	 * @return array<string, array{string}>
	 */
	public function redirect_to_form_hooks_provider(): array {
		return array(
			'login form'        => array( 'woocommerce_login_form_end' ),
			'registration form' => array( 'woocommerce_register_form_end' ),
		);
	}

	/**
	 * @testdox Full-page client-side navigation loads a page in full only when it has a WooCommerce block that does not support it.
	 *
	 * @dataProvider client_navigation_pages_provider
	 *
	 * @param string $content   The page content.
	 * @param bool   $full_page Whether the full-page router is on the page.
	 * @param bool   $expected  Whether the page should load in full.
	 */
	public function test_disable_full_page_client_navigation( string $content, bool $full_page, bool $expected ): void {
		wp_interactivity_config( 'core/router', array( 'clientNavigationDisabled' => false ) );
		if ( 'checkout page' === $content ) {
			// Order received is a checkout endpoint, so is_checkout() is true there too.
			add_filter( 'woocommerce_is_checkout', '__return_true' );
			$content = '<!-- wp:woocommerce/order-confirmation-status /-->';
		}
		if ( ! $expected && ( is_cart() || is_checkout() ) ) {
			$this->markTestSkipped( 'An earlier test defined WOOCOMMERCE_CART or WOOCOMMERCE_CHECKOUT, so every page counts as a cart or checkout page.' );
		}
		if ( $full_page ) {
			wp_enqueue_script_module( '@wordpress/interactivity-router/full-page' );
		}

		try {
			do_blocks( $content );
			$this->block_types_controller->disable_full_page_client_navigation();
		} finally {
			wp_dequeue_script_module( '@wordpress/interactivity-router/full-page' );
		}

		$this->assertSame( $expected, wp_interactivity_config( 'core/router' )['clientNavigationDisabled'] );
	}

	/**
	 * Pages for the full-page client-side navigation check.
	 *
	 * @return array<string, array{string, bool, bool}>
	 */
	public function client_navigation_pages_provider(): array {
		return array(
			'Cart block, a React block'                  => array( '<!-- wp:woocommerce/cart /-->', true, true ),
			'All Reviews block, a React block'           => array( '<!-- wp:woocommerce/all-reviews /-->', true, true ),
			'Order status block, plain HTML'             => array( '<!-- wp:woocommerce/order-confirmation-status /-->', true, false ),
			'Order received page, a checkout page'       => array( 'checkout page', true, true ),
			'Cart block without the full-page router'    => array( '<!-- wp:woocommerce/cart /-->', false, false ),
			'A block from another plugin is not checked' => array( '<!-- wp:core/shortcode -->[gallery]<!-- /wp:core/shortcode -->', true, false ),
		);
	}
}
