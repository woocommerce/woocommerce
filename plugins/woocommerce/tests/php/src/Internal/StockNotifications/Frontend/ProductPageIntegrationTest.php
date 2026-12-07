<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\StockNotifications\Frontend;

use Automattic\WooCommerce\Enums\ProductStockStatus;
use Automattic\WooCommerce\Internal\StockNotifications\Frontend\ProductPageIntegration;
use Automattic\WooCommerce\Tests\Blocks\Helpers\BlockTypeRegistryTrait;
use Automattic\WooCommerce\Tests\Blocks\Helpers\FixtureData;
use Automattic\WooCommerce\Tests\Blocks\Mocks\AddToCartWithOptionsMocks;
use Automattic\WooCommerce\Tests\Internal\StockNotifications\StockNotificationsFeatureTrait;
use WC_Unit_Test_Case;

/**
 * Tests for the ProductPageIntegration class.
 */
class ProductPageIntegrationTest extends WC_Unit_Test_Case {

	use BlockTypeRegistryTrait;
	use StockNotificationsFeatureTrait;

	/**
	 * The System Under Test.
	 *
	 * @var ProductPageIntegration
	 */
	private $sut;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();

		// The blocks are not registered on `init`, because `init` runs with a classic theme.
		$this->replace_block_types(
			AddToCartWithOptionsMocks::get_mock_classes(
				'add-to-cart-with-options',
				'add-to-cart-with-options-quantity-selector',
				'add-to-cart-with-options-variation-selector',
				'add-to-cart-with-options-variation-selector-attribute',
				'add-to-cart-with-options-variation-selector-attribute-name'
			)
		);

		update_option( 'woocommerce_customer_stock_notifications_allow_signups', 'yes' );

		// The container caches the instance and the hooks it added in an earlier test are gone
		// after that test tore down, so re-resolve the services to hook the product page again.
		$this->enable_stock_notifications_feature();
		$this->init_stock_notifications_services();

		$this->sut = wc_get_container()->get( ProductPageIntegration::class );
	}

	/**
	 * Tear down test fixtures.
	 */
	public function tearDown(): void {
		try {
			$this->restore_stock_notifications_feature_option();
		} finally {
			parent::tearDown();
		}
	}

	/**
	 * Create a variable product with an out of stock variation and load its single product page.
	 *
	 * @return int The product ID.
	 */
	private function create_and_visit_variable_product(): int {
		$fixtures         = new FixtureData();
		$variable_product = $fixtures->get_variable_product(
			array(),
			array( $fixtures->get_product_attribute( 'color', array( 'red', 'blue' ) ) )
		);
		$product_id       = $variable_product->get_id();

		// Keep one variation purchasable so the block fires its template hooks.
		$fixtures->get_variation_product(
			$product_id,
			array( 'pa_color' => 'red-slug' ),
			array(
				'regular_price' => 10,
				'stock_status'  => ProductStockStatus::IN_STOCK,
			)
		);
		$fixtures->get_variation_product(
			$product_id,
			array( 'pa_color' => 'blue-slug' ),
			array(
				'regular_price' => 10,
				'stock_status'  => ProductStockStatus::OUT_OF_STOCK,
			)
		);

		// Sync the parent stock status from its variations so the block treats it as purchasable.
		\WC_Product_Variable::sync( $product_id );

		$this->go_to( get_permalink( $product_id ) );

		// `go_to()` overwrites the global with the query var, so set it again for the hook callbacks.
		$GLOBALS['product'] = wc_get_product( $product_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		return $product_id;
	}

	/**
	 * Create an out of stock simple product and load its single product page.
	 *
	 * @return int The product ID.
	 */
	private function create_and_visit_out_of_stock_simple_product(): int {
		$fixtures   = new FixtureData();
		$product_id = $fixtures->get_simple_product(
			array(
				'regular_price' => 10,
				'stock_status'  => ProductStockStatus::OUT_OF_STOCK,
			)
		)->get_id();

		$this->go_to( get_permalink( $product_id ) );
		$GLOBALS['product'] = wc_get_product( $product_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		return $product_id;
	}

	/**
	 * @testdox Should render an interactive form after the Add to Cart + Options block so it keeps its Interactivity API form.
	 */
	public function test_interactive_form_is_rendered_after_add_to_cart_with_options_block(): void {
		$product_id = $this->create_and_visit_variable_product();

		$markup = do_blocks( '<!-- wp:woocommerce/single-product {"productId":' . $product_id . '} --><!-- wp:woocommerce/add-to-cart-with-options /--><!-- /wp:woocommerce/single-product -->' );

		$this->assertStringContainsString( 'data-wp-on--submit', $markup, 'The Add to Cart + Options block should keep its Interactivity API form when sign-ups are enabled.' );
		$this->assertSame( 1, substr_count( $markup, 'class="wc_bis_form"' ), 'The Back in Stock form should render once.' );
		$this->assertGreaterThan( strpos( $markup, '</form>' ), strpos( $markup, 'class="wc_bis_form"' ), 'The Back in Stock form should render outside the block form.' );

		// The attribute inputs sit inside the block form, to read its selected attributes.
		$block_form = new \WP_HTML_Tag_Processor( substr( $markup, 0, strpos( $markup, '</form>' ) ) );
		$this->assertTrue( $block_form->next_tag( array( 'class_name' => 'wc-block-add-to-cart-with-options' ) ), 'The block form should render.' );
		$attribute_input = null;
		while ( $block_form->next_tag( 'input' ) ) {
			if ( 'attribute_pa_color' === $block_form->get_attribute( 'name' ) ) {
				$attribute_input = array(
					'form'  => $block_form->get_attribute( 'form' ),
					'value' => $block_form->get_attribute( 'data-wp-bind--value' ),
				);
			}
		}
		$this->assertSame( 'state.selectedAttributeValue', $attribute_input['value'] ?? null, 'The block form should hold the chosen attributes.' );

		$html = new \WP_HTML_Tag_Processor( $markup );
		$html->next_tag( array( 'class_name' => 'wc_bis_form' ) );
		$this->assertNotNull( $html->get_attribute( 'hidden' ), 'The form should stay hidden until an out of stock variation is chosen.' );
		$this->assertSame( 'woocommerce/back-in-stock-form', $html->get_attribute( 'data-wp-interactive' ), 'The form should be driven by the Interactivity API.' );

		$html->next_tag( 'form' );
		$this->assertSame( $html->get_attribute( 'id' ), $attribute_input['form'] ?? '', 'The attribute inputs should be posted with the Back in Stock form.' );

		$bound_inputs = array();
		while ( $html->next_tag( 'input' ) ) {
			$bound_inputs[ $html->get_attribute( 'name' ) ] = $html->get_attribute( 'data-wp-bind--value' );
		}
		$this->assertSame( 'woocommerce/products::state.productInContext.id', $bound_inputs['wc_bis_product_id'] ?? null, 'The form should target the chosen variation.' );
	}

	/**
	 * @testdox Should render the form when the classic template hook fires outside the Add to Cart + Options block.
	 */
	public function test_form_is_rendered_by_classic_template_hook(): void {
		$this->create_and_visit_variable_product();

		ob_start();
		do_action( 'woocommerce_after_add_to_cart_form' );
		$markup = ob_get_clean();

		$this->assertStringContainsString( 'wc_bis_form', $markup, 'The Back in Stock form should render when the hook fires from a classic template.' );
		$this->assertStringNotContainsString( 'data-wp-', $markup, 'The classic form should not carry Interactivity API directives.' );
	}

	/**
	 * @testdox Should render a form with its own IDs after each classic add-to-cart form of a variable product.
	 */
	public function test_form_is_rendered_after_each_classic_add_to_cart_form(): void {
		// Guests get the email field, whose label needs its own ID too.
		wp_set_current_user( 0 );
		$this->create_and_visit_variable_product();

		ob_start();
		woocommerce_template_single_add_to_cart();
		woocommerce_template_single_add_to_cart();
		$markup = ob_get_clean();

		$this->assertSame( 2, substr_count( $markup, 'class="wc_bis_form"' ), 'Each add-to-cart form should get its own Back in Stock form.' );
		$this->assertGreaterThan( strpos( $markup, 'class="variations_form' ), strpos( $markup, 'class="wc_bis_form"' ), 'The first Back in Stock form should follow the first add-to-cart form.' );
		$this->assertGreaterThan( strrpos( $markup, 'class="variations_form' ), strrpos( $markup, 'class="wc_bis_form"' ), 'The second Back in Stock form should follow the second add-to-cart form.' );

		preg_match_all( '/\sid="(wc_bis_(?:form_heading|email)_[^"]+)"/', $markup, $ids );
		preg_match_all( '/\s(?:aria-labelledby|for)="(wc_bis_(?:form_heading|email)_[^"]+)"/', $markup, $references );
		$this->assertCount( 4, array_unique( $ids[1] ), 'Each Back in Stock form should have its own heading and email field IDs.' );
		$this->assertSame( $ids[1], $references[1], 'Each heading and label should point at the elements of its own form.' );
	}

	/**
	 * @testdox Should render one form per add-to-cart form of a simple product, though both its hooks fire.
	 */
	public function test_form_is_rendered_once_per_simple_add_to_cart_form(): void {
		$this->create_and_visit_out_of_stock_simple_product();

		ob_start();
		for ( $i = 0; $i < 2; $i++ ) {
			do_action( 'woocommerce_before_add_to_cart_form' );
			do_action( 'woocommerce_after_add_to_cart_form' );
			do_action( 'woocommerce_simple_add_to_cart' );
		}
		$markup = ob_get_clean();

		$this->assertSame( 2, substr_count( $markup, 'class="wc_bis_form"' ), 'Each add-to-cart form should get exactly one Back in Stock form.' );
	}

	/**
	 * @testdox Should not render a second form after the Add to Cart + Options block when a classic form of a variable product rendered one first.
	 */
	public function test_form_is_not_rendered_after_block_when_classic_form_rendered_it_first(): void {
		$product_id = $this->create_and_visit_variable_product();

		ob_start();
		woocommerce_template_single_add_to_cart();
		$classic_markup = ob_get_clean();

		$block_markup = do_blocks( '<!-- wp:woocommerce/single-product {"productId":' . $product_id . '} --><!-- wp:woocommerce/add-to-cart-with-options /--><!-- /wp:woocommerce/single-product -->' );

		$this->assertStringContainsString( 'wc_bis_form', $classic_markup, 'The classic form should render the Back in Stock form.' );
		$this->assertStringContainsString( 'data-wp-on--submit', $block_markup, 'The Add to Cart + Options block should render.' );
		$this->assertStringNotContainsString( 'wc_bis_form', $block_markup, 'The block should still not render a second form for the same product.' );
	}

	/**
	 * @testdox Should render a visible form for an out of stock simple product after the Add to Cart + Options block.
	 */
	public function test_form_is_rendered_for_simple_product_after_add_to_cart_with_options_block(): void {
		$product_id = $this->create_and_visit_out_of_stock_simple_product();

		$markup = do_blocks( '<!-- wp:woocommerce/single-product {"productId":' . $product_id . '} --><!-- wp:woocommerce/add-to-cart-with-options /--><!-- /wp:woocommerce/single-product -->' );

		$this->assertStringContainsString( 'data-wp-on--submit', $markup, 'The Add to Cart + Options block should keep its Interactivity API form for an out of stock simple product.' );
		$this->assertGreaterThan( strpos( $markup, '</form>' ), strpos( $markup, 'class="wc_bis_form"' ), 'The Back in Stock form should render outside the block form.' );

		$form = substr( $markup, strpos( $markup, '<div class="wc_bis_form"' ) );
		$html = new \WP_HTML_Tag_Processor( $form );
		$this->assertTrue( $html->next_tag( array( 'class_name' => 'wc_bis_form' ) ), 'The Back in Stock form should render.' );
		$this->assertNull( $html->get_attribute( 'hidden' ), 'The form should be visible.' );
		$this->assertStringNotContainsString( 'woocommerce/back-in-stock-form', $form, 'A simple product form needs no Interactivity API store.' );
	}

	/**
	 * @testdox Should render a visible form for the parent product when no variation can be bought, as the block shows no variation selector.
	 */
	public function test_form_is_rendered_for_parent_when_no_variation_can_be_bought(): void {
		$fixtures         = new FixtureData();
		$variable_product = $fixtures->get_variable_product(
			array(),
			array( $fixtures->get_product_attribute( 'color', array( 'red', 'blue' ) ) )
		);
		$product_id       = $variable_product->get_id();
		foreach ( array( 'red-slug', 'blue-slug' ) as $color ) {
			$fixtures->get_variation_product(
				$product_id,
				array( 'pa_color' => $color ),
				array(
					'regular_price' => 10,
					'stock_status'  => ProductStockStatus::OUT_OF_STOCK,
				)
			);
		}
		\WC_Product_Variable::sync( $product_id );
		$this->go_to( get_permalink( $product_id ) );
		$GLOBALS['product'] = wc_get_product( $product_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$markup = do_blocks( '<!-- wp:woocommerce/single-product {"productId":' . $product_id . '} --><!-- wp:woocommerce/add-to-cart-with-options /--><!-- /wp:woocommerce/single-product -->' );

		$this->assertSame( 1, substr_count( $markup, 'class="wc_bis_form"' ), 'The Back in Stock form should render once.' );
		$this->assertStringNotContainsString( 'form="wc-bis-form-', $markup, 'Without a variation selector there are no attributes to post.' );

		$html = new \WP_HTML_Tag_Processor( $markup );
		$html->next_tag( array( 'class_name' => 'wc_bis_form' ) );
		$this->assertNull( $html->get_attribute( 'hidden' ), 'The form should be visible.' );
		$this->assertNull( $html->get_attribute( 'data-wp-interactive' ), 'The form needs no Interactivity API store.' );

		$posted_product_id = null;
		while ( $html->next_tag( 'input' ) ) {
			if ( 'wc_bis_product_id' === $html->get_attribute( 'name' ) ) {
				$posted_product_id = $html->get_attribute( 'value' );
			}
		}
		$this->assertSame( (string) $product_id, $posted_product_id, 'The sign-up should be for the parent product.' );
	}

	/**
	 * @testdox Should not render the form for an Add to Cart + Options block of another product than the one being viewed.
	 */
	public function test_form_is_not_rendered_for_add_to_cart_with_options_block_of_another_product(): void {
		$this->create_and_visit_out_of_stock_simple_product();
		$other_product_id = ( new FixtureData() )->get_simple_product(
			array(
				'regular_price' => 10,
				'stock_status'  => ProductStockStatus::OUT_OF_STOCK,
			)
		)->get_id();

		$markup = do_blocks( '<!-- wp:woocommerce/single-product {"productId":' . $other_product_id . '} --><!-- wp:woocommerce/add-to-cart-with-options /--><!-- /wp:woocommerce/single-product -->' );

		$this->assertStringNotContainsString( 'wc_bis_form', $markup, 'Blocks for other products, e.g. in related products, should not get a Back in Stock form.' );
	}

	/**
	 * @testdox Should not render a second form after the Add to Cart + Options block when the classic hook already rendered one.
	 */
	public function test_form_is_not_rendered_twice_when_classic_hook_rendered_it_first(): void {
		$product_id = $this->create_and_visit_out_of_stock_simple_product();

		ob_start();
		do_action( 'woocommerce_simple_add_to_cart' );
		$classic_markup = ob_get_clean();

		$block_markup = do_blocks( '<!-- wp:woocommerce/single-product {"productId":' . $product_id . '} --><!-- wp:woocommerce/add-to-cart-with-options /--><!-- /wp:woocommerce/single-product -->' );

		$this->assertStringContainsString( 'wc_bis_form', $classic_markup, 'The classic hook should render the form.' );
		$this->assertStringNotContainsString( 'wc_bis_form', $block_markup, 'The block should not render a second form for the same product.' );
	}

	/**
	 * @testdox Should render the form when the simple product hook fires outside the Add to Cart + Options block.
	 */
	public function test_form_is_rendered_by_simple_product_hook(): void {
		$this->create_and_visit_out_of_stock_simple_product();

		ob_start();
		do_action( 'woocommerce_simple_add_to_cart' );
		$markup = ob_get_clean();

		$this->assertStringContainsString( 'wc_bis_form', $markup, 'The Back in Stock form should render when the simple product hook fires from a classic template.' );
	}

	/**
	 * @testdox Should send guests back to the product after logging in when an account is required.
	 */
	public function test_login_link_returns_guest_to_the_product_when_account_is_required(): void {
		update_option( 'woocommerce_customer_stock_notifications_require_account', 'yes' );
		wp_set_current_user( 0 );
		$product_id = $this->create_and_visit_out_of_stock_simple_product();

		try {
			ob_start();
			do_action( 'woocommerce_simple_add_to_cart' );
			$markup = ob_get_clean();
		} finally {
			delete_option( 'woocommerce_customer_stock_notifications_require_account' );
		}

		$expected_url = add_query_arg( 'redirect_to', rawurlencode( get_permalink( $product_id ) ), wc_get_page_permalink( 'myaccount' ) );

		$this->assertStringContainsString( 'Please <a href="' . esc_url( $expected_url ) . '">log in</a> to sign up for stock notifications.', $markup, 'The login link should return the shopper to the product page after logging in.' );
		$this->assertStringNotContainsString( 'wc_bis_form', $markup, 'The Back in Stock form should not render for a guest when an account is required.' );
	}

	/**
	 * @testdox Should render the form inside the legacy Add to Cart Form block.
	 */
	public function test_form_is_rendered_inside_legacy_add_to_cart_form_block(): void {
		$variable_product_id = $this->create_and_visit_variable_product();
		$markup              = do_blocks( '<!-- wp:woocommerce/single-product {"productId":' . $variable_product_id . '} --><!-- wp:woocommerce/add-to-cart-form /--><!-- /wp:woocommerce/single-product -->' );

		$this->assertStringContainsString( 'wc_bis_form', $markup, 'The Back in Stock form should render inside the legacy Add to Cart Form block for a variable product.' );

		$simple_product_id = $this->create_and_visit_out_of_stock_simple_product();
		$markup            = do_blocks( '<!-- wp:woocommerce/single-product {"productId":' . $simple_product_id . '} --><!-- wp:woocommerce/add-to-cart-form /--><!-- /wp:woocommerce/single-product -->' );

		$this->assertStringContainsString( 'wc_bis_form', $markup, 'The Back in Stock form should render inside the legacy Add to Cart Form block for an out of stock simple product.' );
	}
}
