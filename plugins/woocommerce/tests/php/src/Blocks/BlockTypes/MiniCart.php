<?php
declare( strict_types = 1 );
namespace Automattic\WooCommerce\Tests\Blocks\BlockTypes;

use Automattic\WooCommerce\Blocks\BlockTypes\MiniCart as MiniCartBlock;
use Automattic\WooCommerce\Blocks\Assets\AssetDataRegistry;
use Automattic\WooCommerce\Blocks\Package;
use Automattic\WooCommerce\Blocks\Utils\BlockTemplateUtils;
use Automattic\WooCommerce\Tests\Blocks\Helpers\BlockTypeRegistryTrait;
use Automattic\WooCommerce\Tests\Blocks\Helpers\FixtureData;
use Automattic\WooCommerce\Enums\ProductStockStatus;
use Automattic\WooCommerce\Tests\Blocks\Mocks\MiniCartMock;

/**
 * Tests for the Checkout block type
 *
 * @since $VID:$
 */
class MiniCart extends \WC_Unit_Test_Case {
	use BlockTypeRegistryTrait;

	/**
	 * Mock instance of the MiniCart block.
	 *
	 * @var MiniCartMock
	 */
	protected $mock;

	/**
	 * The upcoming template for the Mini-Cart block.
	 *
	 * @var string
	 */
	private $upcoming_template = '
			<!-- wp:woocommerce/mini-cart-contents -->
				<!-- wp:woocommerce/filled-mini-cart-contents-block -->
					<!-- wp:woocommerce/mini-cart-title-block -->
						<!-- wp:woocommerce/mini-cart-title-label-block -->
					<!-- /wp:woocommerce/mini-cart-title-label-block -->
					<!-- wp:woocommerce/mini-cart-title-items-counter-block -->
					<!-- /wp:woocommerce/mini-cart-title-items-counter-block -->
				<!-- /wp:woocommerce/mini-cart-title-block -->
				<!-- wp:woocommerce/mini-cart-items-block -->
					<!-- wp:woocommerce/mini-cart-products-table-block -->
					<!-- /wp:woocommerce/mini-cart-products-table-block -->
				<!-- /wp:woocommerce/mini-cart-items-block -->
				<!-- wp:woocommerce/mini-cart-footer-block -->
					<!-- wp:woocommerce/mini-cart-cart-button-block -->
					<!-- /wp:woocommerce/mini-cart-cart-button-block -->
					<!-- wp:woocommerce/mini-cart-checkout-button-block -->
					<!-- /wp:woocommerce/mini-cart-checkout-button-block -->
				<!-- /wp:woocommerce/mini-cart-footer-block -->
			<!-- /wp:woocommerce/filled-mini-cart-contents-block -->
			<!-- wp:woocommerce/empty-mini-cart-contents-block -->
				<!-- wp:pattern {"slug":"woocommerce/mini-cart-empty-cart-message"} /-->
				<!-- wp:woocommerce/mini-cart-shopping-button-block -->
				<!-- /wp:woocommerce/mini-cart-shopping-button-block -->
			<!-- /wp:woocommerce/empty-mini-cart-contents-block -->
		<!-- /wp:woocommerce/mini-cart-contents -->';

	/**
	 * The current template for the Mini-Cart block.
	 *
	 * @var string
	 */
	private $current_template_with_user_edits = '
	<!-- wp:woocommerce/mini-cart-contents -->
		<div class="wp-block-woocommerce-mini-cart-contents">
			<!-- wp:woocommerce/filled-mini-cart-contents-block -->
			<div class="wp-block-woocommerce-filled-mini-cart-contents-block">
				<!-- wp:woocommerce/mini-cart-title-block -->
				<div class="wp-block-woocommerce-mini-cart-title-block">
					<!-- wp:woocommerce/mini-cart-title-label-block -->
					<div class="wp-block-woocommerce-mini-cart-title-label-block">
					</div>
					<!-- /wp:woocommerce/mini-cart-title-label-block -->

					<!-- wp:group -->
						<div class="wp-block-group">
							<!-- wp:woocommerce/mini-cart-title-items-counter-block -->
							<div class="wp-block-woocommerce-mini-cart-title-items-counter-block">
							</div>
							<!-- /wp:woocommerce/mini-cart-title-items-counter-block -->
						</div>
					<!-- /wp:group -->

					<!-- wp:image {"id":123} -->
						<img class="wp-image-block" src="https://example.com/image.jpg" alt="Example Image" />
					<!-- /wp:image -->
				</div>
				<!-- /wp:woocommerce/mini-cart-title-block -->

				<!-- wp:woocommerce/mini-cart-footer-block -->
				<div class="wp-block-woocommerce-mini-cart-footer-block">
					<!-- wp:woocommerce/mini-cart-cart-button-block -->
					<div class="wp-block-woocommerce-mini-cart-cart-button-block"></div>
					<!-- /wp:woocommerce/mini-cart-cart-button-block -->

					<!-- wp:woocommerce/mini-cart-checkout-button-block -->
					<div class="wp-block-woocommerce-mini-cart-checkout-button-block"></div>
					<!-- /wp:woocommerce/mini-cart-checkout-button-block -->
				</div>
				<!-- /wp:woocommerce/mini-cart-footer-block -->
			</div>
			<!-- /wp:woocommerce/filled-mini-cart-contents-block -->
		</div>
		<!-- /wp:woocommerce/mini-cart-contents -->

		<!-- wp:separator -->
			<hr class="wp-block-separator" />
		<!-- /wp:separator -->';


	/**
	 * Setup test product data. Called before every test.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->mock = $this->replace_block_type( 'woocommerce/mini-cart', static fn () => new MiniCartMock() );

		$fixtures       = new FixtureData();
		$this->products = array(
			$fixtures->get_simple_product(
				array(
					'name'          => 'Test Product 1',
					'stock_status'  => ProductStockStatus::IN_STOCK,
					'regular_price' => 10,
					'weight'        => 10,
				)
			),
		);
		WC()->cart->empty_cart();
		add_filter( 'woocommerce_is_rest_api_request', '__return_false', 1 );

		// Earlier tests leave WOOCOMMERCE_CART and WOOCOMMERCE_CHECKOUT defined for the rest of the process, so the real
		// is_cart() and is_checkout() can never return false again here. Start each test on neither page;
		// use_cart_or_checkout_page() switches a test back to the real checks.
		$this->register_legacy_proxy_function_mocks(
			array(
				'is_cart'     => '__return_false',
				'is_checkout' => '__return_false',
			)
		);
	}

	/**
	 * Checks the output of the MiniCart block is correct based on the productCountVisibility attribute when cart is empty.
	 * @return void
	 */
	public function test_product_count_visibility_with_empty_cart() {

		// Test badge is shown when "always" is selected.
		$block  = parse_blocks( '<!-- wp:woocommerce/mini-cart {"productCountVisibility":"always"} /-->' );
		$output = render_block( $block[0] );
		$this->assertTrue( $this->has_mini_cart_badge( $output ) );

		// Tests badge is not shown, because product count is not greater than zero when "greater_than_zero" is selected.
		$block  = parse_blocks( '<!-- wp:woocommerce/mini-cart {"productCountVisibility":"greater_than_zero"} /-->' );
		$output = render_block( $block[0] );
		$this->assertTrue( $this->has_mini_cart_badge( $output ) );

		// Tests badge is not shown when "never" is selected.
		$block  = parse_blocks( '<!-- wp:woocommerce/mini-cart {"productCountVisibility":"never"} /-->' );
		$output = render_block( $block[0] );
		$this->assertFalse( $this->has_mini_cart_badge( $output ) );
	}

	/**
	 * Checks the output of the MiniCart block is correct based on the productCountVisibility attribute when cart has products.
	 * @return void
	 */
	public function test_product_count_visibility_with_products_in_cart() {
		WC()->cart->add_to_cart( $this->products[0]->get_id(), 2 );

		// Tests badge is shown with items in cart when "always" is selected.
		$block  = parse_blocks( '<!-- wp:woocommerce/mini-cart {"productCountVisibility":"always"} /-->' );
		$output = render_block( $block[0] );
		$this->assertTrue( $this->has_mini_cart_badge( $output ) );

		// Tests badge *is* shown, because product count is greater than zero when "greater_than_zero" is selected.
		$block  = parse_blocks( '<!-- wp:woocommerce/mini-cart {"productCountVisibility":"greater_than_zero"} /-->' );
		$output = render_block( $block[0] );
		$this->assertTrue( $this->has_mini_cart_badge( $output ) );

		// Tests badge is not shown with items in cart when "never" is selected.
		$block  = parse_blocks( '<!-- wp:woocommerce/mini-cart {"productCountVisibility":"never"} /-->' );
		$output = render_block( $block[0] );
		$this->assertFalse( $this->has_mini_cart_badge( $output ) );
	}

	/**
	 * Checks that process_template_contents returns exactly the same string if
	 * a template without wrapper divs is used.
	 *
	 * Note: This test has to be replaced when the minicart template part is
	 * substituted by the new template part without wrapper divs.
	 *
	 * @return void
	 */
	public function test_process_template_contents_with_upcoming_template() {
		$this->assertEquals( $this->upcoming_template, $this->mock->call_process_template_contents( $this->upcoming_template ) );
	}

	/**
	 * Checks that process_template_contents removes the wrapper divs from the
	 * current template.
	 *
	 * Note: This test has to be replaced when the minicart template part is
	 * substituted by the new template part without wrapper divs.
	 *
	 * @return void
	 */
	public function test_process_template_contents_with_current_template() {
		$current_template   = file_get_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			Package::get_path() . 'templates/' . BlockTemplateUtils::DIRECTORY_NAMES['TEMPLATE_PARTS'] . '/mini-cart.html'
		);
		$processed_template = $this->mock->call_process_template_contents( $current_template );

		foreach ( MiniCartBlock::MINI_CART_TEMPLATE_BLOCKS as $block_name ) {
			$p                        = new \WP_HTML_Tag_Processor( $processed_template );
			$class_name               = 'wp-block-' . str_replace( '/', '-', $block_name );
			$div_wrapper_still_exists = $p->next_tag(
				array(
					'tag_name'   => 'div',
					'class_name' => $class_name,
				)
			);
			$this->assertFalse( $div_wrapper_still_exists, "The div wrapper with class {$class_name} should have been removed." );
		}
	}

	/**
	 * @testdox Should process legacy wrappers while preserving the pattern rendering lifecycle.
	 */
	public function test_render_pattern_backed_template(): void {
		$pattern_name = 'woocommerce-tests/mini-cart-template-part';
		register_block_pattern(
			$pattern_name,
			array(
				'title'   => 'Mini Cart template part',
				'content' => $this->current_template_with_user_edits,
			)
		);

		$pattern_filter_calls = 0;
		$pattern_filter       = static function ( $content ) use ( &$pattern_filter_calls ) {
			++$pattern_filter_calls;
			return $content . '<span data-pattern-filter-ran></span>';
		};

		add_filter( 'render_block_core/pattern', $pattern_filter, 10, 1 );

		try {
			$method = new \ReflectionMethod( MiniCartBlock::class, 'render_template_part_contents' );
			$method->setAccessible( true );
			$rendered_template = $method->invoke(
				$this->mock,
				'<!-- wp:pattern {"slug":"' . $pattern_name . '"} /-->'
			);
		} finally {
			remove_filter( 'render_block_core/pattern', $pattern_filter, 10 );
			unregister_block_pattern( $pattern_name );
		}

		$this->assertSame( 1, $pattern_filter_calls, 'The core pattern render filter should run exactly once.' );
		$this->assertStringContainsString(
			'data-pattern-filter-ran',
			$rendered_template,
			'The filtered pattern output should be preserved.'
		);

		$p                    = new \WP_HTML_Tag_Processor( $rendered_template );
		$footer_wrapper_count = 0;
		while ( $p->next_tag( array( 'class_name' => 'wp-block-woocommerce-mini-cart-footer-block' ) ) ) {
			++$footer_wrapper_count;
		}

		$this->assertSame( 1, $footer_wrapper_count, 'The rendered template should contain exactly one footer wrapper.' );
	}

	/**
	 * Checks that process_template_contents removes the wrapper divs from the
	 * current template with user edits, but preserves the user edits.
	 *
	 * Note: This test has to be replaced when the minicart template part is
	 * substituted by the new template part without wrapper divs.
	 *
	 * @return void
	 */
	public function test_process_template_contents_with_user_edits() {
		$processed_template = $this->mock->call_process_template_contents( $this->current_template_with_user_edits );

		foreach ( MiniCartBlock::MINI_CART_TEMPLATE_BLOCKS as $block_name ) {
			$p                        = new \WP_HTML_Tag_Processor( $processed_template );
			$class_name               = 'wp-block-' . str_replace( '/', '-', $block_name );
			$div_wrapper_still_exists = $p->next_tag(
				array(
					'tag_name'   => 'div',
					'class_name' => $class_name,
				)
			);
			$this->assertFalse( $div_wrapper_still_exists, "The div wrapper with class {$class_name} should have been removed." );
		}

		$p = new \WP_HTML_Tag_Processor( $processed_template );

		$this->assertTrue(
			$p->next_tag(
				array(
					'tag_name'   => 'div',
					'class_name' => 'wp-block-group',
				)
			),
			'The div with class wp-block-group should be preserved.'
		);

		$this->assertTrue(
			$p->next_tag(
				array(
					'tag_name'   => 'img',
					'class_name' => 'wp-image-block',
				)
			),
			'The img with class wp-image-block should be preserved.'
		);

		$this->assertTrue(
			$p->next_tag(
				array(
					'tag_name'   => 'hr',
					'class_name' => 'wp-block-separator',
				)
			),
			'The hr with class wp-block-separator should be preserved.'
		);
	}

	/**
	 * Helper method to check if mini-cart badge exists in the HTML using WP_HTML_Tag_Processor.
	 *
	 * @param string $html The HTML to search in.
	 * @return bool True if mini-cart badge is found, false otherwise.
	 */
	private function has_mini_cart_badge( string $html ): bool {
		$processor = new \WP_HTML_Tag_Processor( $html );

		return $processor->next_tag(
			array(
				'tag_name'   => 'span',
				'class_name' => 'wc-block-mini-cart__badge',
			)
		);
	}

	/**
	 * Data provider for the displayStyle attribute.
	 *
	 * @return array<string, array{0: string, 1: bool, 2: bool, 3: bool}>
	 */
	public function provider_display_style(): array {
		return array(
			'default (no attribute)' => array( '', true, false, false ),
			'icon_only'              => array( ',"displayStyle":"icon_only"', true, false, false ),
			'text_only'              => array( ',"displayStyle":"text_only"', false, true, true ),
			'icon_and_text'          => array( ',"displayStyle":"icon_and_text"', true, true, false ),
			'invalid value'          => array( ',"displayStyle":"foo"', true, false, false ),
		);
	}

	/**
	 * @testdox Should render the icon and the "Cart" text label according to the displayStyle attribute.
	 *
	 * @dataProvider provider_display_style
	 *
	 * @param string $attrs          Serialized block attributes.
	 * @param bool   $expects_icon   Whether the icon should be rendered.
	 * @param bool   $expects_label  Whether the text label should be rendered.
	 * @param bool   $expects_count  Whether the item count should be rendered as text.
	 */
	public function test_display_style_controls_icon_and_label( string $attrs, bool $expects_icon, bool $expects_label, bool $expects_count ): void {
		$block  = parse_blocks( '<!-- wp:woocommerce/mini-cart {"productCountVisibility":"always"' . $attrs . '} /-->' );
		$output = render_block( $block[0] );

		$icon_processor = new \WP_HTML_Tag_Processor( $output );
		$this->assertSame( $expects_icon, $icon_processor->next_tag( array( 'class_name' => 'wc-block-mini-cart__quantity-badge' ) ), 'Icon visibility should match the display style.' );

		$label_processor = new \WP_HTML_Tag_Processor( $output );
		$this->assertSame( $expects_label, $label_processor->next_tag( array( 'class_name' => 'wc-block-mini-cart__label' ) ), 'Text label visibility should match the display style.' );

		$count_processor = new \WP_HTML_Tag_Processor( $output );
		$this->assertSame( $expects_count, $count_processor->next_tag( array( 'class_name' => 'wc-block-mini-cart__label-count' ) ), 'The item count should be rendered as text only in the text-only display style.' );

		$button_processor = new \WP_HTML_Tag_Processor( $output );
		$button_processor->next_tag( array( 'class_name' => 'wc-block-mini-cart__button' ) );
		$this->assertSame( 'state.buttonAriaLabel', $button_processor->get_attribute( 'data-wp-bind--aria-label' ), 'The button should keep its accessible name.' );
	}

	/**
	 * Test that mini-cart does not render for logged-out users when coming soon mode is enabled for store pages only.
	 *
	 * @return void
	 */
	public function test_mini_cart_does_not_render_for_logged_out_users_when_store_coming_soon() {
		// Set up coming soon mode for store pages only.
		update_option( 'woocommerce_coming_soon', 'yes' );
		update_option( 'woocommerce_store_pages_only', 'yes' );

		// Ensure user is logged out.
		wp_set_current_user( 0 );

		$block  = parse_blocks( '<!-- wp:woocommerce/mini-cart /-->' );
		$output = render_block( $block[0] );

		// Mini-cart should not render (empty output).
		$this->assertEmpty( $output, 'Mini-cart should not render for logged-out users when store is in coming soon mode.' );
	}

	/**
	 * Test that mini-cart renders for logged-in users when coming soon mode is enabled for store pages only.
	 *
	 * @return void
	 */
	public function test_mini_cart_renders_for_logged_in_users_when_store_coming_soon() {
		// Set up coming soon mode for store pages only.
		update_option( 'woocommerce_coming_soon', 'yes' );
		update_option( 'woocommerce_store_pages_only', 'yes' );

		// Create and log in a user.
		$user_id = $this->factory->user->create( array( 'role' => 'customer' ) );
		wp_set_current_user( $user_id );

		$block  = parse_blocks( '<!-- wp:woocommerce/mini-cart /-->' );
		$output = render_block( $block[0] );

		// Mini-cart should render (non-empty output).
		$this->assertNotEmpty( $output, 'Mini-cart should render for logged-in users even when store is in coming soon mode.' );

		// Clean up.
		wp_set_current_user( 0 );
	}

	/**
	 * Test that mini-cart renders for logged-out users when coming soon mode is disabled.
	 *
	 * @return void
	 */
	public function test_mini_cart_renders_for_logged_out_users_when_coming_soon_disabled() {
		// Ensure coming soon mode is disabled.
		update_option( 'woocommerce_coming_soon', 'no' );
		update_option( 'woocommerce_store_pages_only', 'no' );

		// Ensure user is logged out.
		wp_set_current_user( 0 );

		$block  = parse_blocks( '<!-- wp:woocommerce/mini-cart /-->' );
		$output = render_block( $block[0] );

		// Mini-cart should render (non-empty output).
		$this->assertNotEmpty( $output, 'Mini-cart should render for logged-out users when coming soon mode is disabled.' );
	}

	/**
	 * Test that the product count badge includes the configured product count color in its inline style.
	 *
	 * @return void
	 */
	public function test_badge_contains_configured_product_count_color() {
		$color = '#ff0000';

		$block  = parse_blocks( '<!-- wp:woocommerce/mini-cart {"productCountColor":{"color":"' . $color . '"}} /-->' );
		$output = render_block( $block[0] );

		$processor = new \WP_HTML_Tag_Processor( $output );

		$badge_found = false;
		while ( $processor->next_tag(
			array(
				'tag_name'   => 'span',
				'class_name' => 'wc-block-mini-cart__badge',
			)
		) ) {
			$badge_found = true;
			$style       = $processor->get_attribute( 'style' );
			$this->assertStringContainsString( 'background:' . $color, $style, 'Badge inline style should apply the configured color to the background property.' );
		}

		$this->assertTrue( $badge_found, 'Badge element should be present in the rendered output.' );
	}

	/**
	 * Test that the product count badge does not include a background color when no color is configured.
	 *
	 * @return void
	 */
	public function test_badge_has_no_background_color_when_not_configured() {
		$block  = parse_blocks( '<!-- wp:woocommerce/mini-cart /-->' );
		$output = render_block( $block[0] );

		$processor = new \WP_HTML_Tag_Processor( $output );

		$badge_found = false;
		while ( $processor->next_tag(
			array(
				'tag_name'   => 'span',
				'class_name' => 'wc-block-mini-cart__badge',
			)
		) ) {
			$badge_found = true;
			$style       = $processor->get_attribute( 'style' );
			$this->assertStringNotContainsString( 'background:', $style, 'Badge inline style should not contain a background color when none is configured.' );
		}

		$this->assertTrue( $badge_found, 'Badge element should be present in the rendered output.' );
	}

	/**
	 * Test that mini-cart renders for logged-out users when site-wide coming soon mode is enabled (not store pages only).
	 *
	 * @return void
	 */
	public function test_mini_cart_renders_when_site_wide_coming_soon_not_store_only() {
		// Set up site-wide coming soon mode (not store pages only).
		update_option( 'woocommerce_coming_soon', 'yes' );
		update_option( 'woocommerce_store_pages_only', 'no' );

		// Ensure user is logged out.
		wp_set_current_user( 0 );

		$block  = parse_blocks( '<!-- wp:woocommerce/mini-cart /-->' );
		$output = render_block( $block[0] );

		// Mini-cart should render (non-empty output) because the logic only checks for store pages coming soon.
		$this->assertNotEmpty( $output, 'Mini-cart should render when site-wide coming soon is enabled but not store pages only.' );
	}

	/**
	 * @testdox Should not enqueue the view script module when rendered on the cart or checkout page.
	 *
	 * @testWith [ "is_cart" ]
	 *           [ "is_checkout" ]
	 *
	 * @param string $page_check The conditional function for the page: is_cart or is_checkout.
	 */
	public function test_view_script_module_is_not_enqueued_on_cart_and_checkout_pages( string $page_check ): void {
		wp_dequeue_script_module( 'woocommerce/mini-cart' );
		$this->use_cart_or_checkout_page( $page_check );

		$block = parse_blocks( '<!-- wp:woocommerce/mini-cart /-->' );
		render_block( $block[0] );

		$this->assertNotContains( 'woocommerce/mini-cart', $this->get_enqueued_script_module_ids(), 'View script module should not be enqueued on the cart and checkout pages.' );
	}

	/**
	 * @testdox Should not declare a view script module so WordPress never enqueues it automatically.
	 */
	public function test_view_script_module_is_not_declared_on_the_block_type(): void {
		$block_type = \WP_Block_Type_Registry::get_instance()->get_registered( 'woocommerce/mini-cart' );

		$this->assertSame( array(), $block_type->view_script_module_ids, 'The view script module must only be enqueued explicitly from render().' );
	}

	/**
	 * @testdox Should refresh the cart through the woocommerce store's refreshCart action on cart events.
	 */
	public function test_cart_events_call_the_refresh_cart_action(): void {
		$output = $this->render_mini_cart_block();

		$this->assertStringContainsString( 'data-wp-on-document--wc-blocks_added_to_cart="woocommerce::actions.refreshCart"', $output );
		$this->assertStringContainsString( 'data-wp-on-document--wc-blocks_removed_from_cart="woocommerce::actions.refreshCart"', $output );
	}

	/**
	 * @testdox Should keep the closed drawer out of the tab order and the accessibility tree.
	 */
	public function test_closed_drawer_is_inert_and_hidden(): void {
		$this->render_mini_cart_block();

		$this->assertSame( 10, has_action( 'wp_footer', array( $this->mock, 'render_mini_cart_overlay' ) ), 'The overlay should be printed in the footer.' );

		ob_start();
		$this->mock->render_mini_cart_overlay();
		$processor = new \WP_HTML_Tag_Processor( (string) ob_get_clean() );

		$this->assertTrue( $processor->next_tag( array( 'class_name' => 'wc-block-mini-cart__drawer' ) ), 'The drawer should be rendered.' );
		$this->assertTrue( $processor->get_attribute( 'inert' ), 'The closed drawer should be inert so its contents are not focusable.' );
		$this->assertSame( 'true', $processor->get_attribute( 'aria-hidden' ), 'The closed drawer should be hidden from assistive technologies.' );
	}

	/**
	 * @testdox Should not print the drawer overlay in the footer on the cart or checkout page.
	 *
	 * @testWith [ "is_cart" ]
	 *           [ "is_checkout" ]
	 *
	 * @param string $page_check The conditional function for the page: is_cart or is_checkout.
	 */
	public function test_overlay_is_not_printed_on_cart_and_checkout_pages( string $page_check ): void {
		$this->use_cart_or_checkout_page( $page_check );
		$asset_data_registry = $this->createMock( AssetDataRegistry::class );
		$asset_data_registry->expects( $this->never() )->method( 'add' );
		$this->mock = $this->replace_block_type( 'woocommerce/mini-cart', static fn () => new MiniCartMock( $asset_data_registry ) );

		$output = $this->render_mini_cart_block();

		$this->assertFalse( has_action( 'wp_footer', array( $this->mock, 'render_mini_cart_overlay' ) ), 'The overlay should not be printed on the cart and checkout pages.' );
		$this->assert_hidden_mini_cart_markup( $output );
	}

	/**
	 * @testdox Should link the Mini-Cart template part to the Site Editor for users who can edit it.
	 */
	public function test_template_part_edit_uri_points_to_site_editor(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		add_theme_support( 'block-template-parts' );
		$data                = array();
		$asset_data_registry = $this->createMock( AssetDataRegistry::class );
		$asset_data_registry->method( 'add' )->willReturnCallback(
			function ( $key, $value ) use ( &$data ) {
				$data[ $key ] = $value;
			}
		);
		$this->mock = $this->replace_block_type( 'woocommerce/mini-cart', static fn () => new MiniCartMock( $asset_data_registry ) );

		try {
			$this->render_mini_cart_block();
		} finally {
			remove_theme_support( 'block-template-parts' );
		}

		$this->assertArrayHasKey( 'templatePartEditUri', $data, 'The edit URI should be registered.' );
		$this->assertStringStartsWith( admin_url( 'site-editor.php' ), $data['templatePartEditUri'], 'The edit URI should open the Site Editor.' );
		$this->assertStringContainsString( 'postType=wp_template_part', $data['templatePartEditUri'], 'The edit URI should target the template part.' );
	}

	/**
	 * Assert the markup is the hidden, disabled Mini-Cart button rendered on the cart and checkout pages.
	 *
	 * @param string $output Rendered block markup.
	 */
	private function assert_hidden_mini_cart_markup( string $output ): void {
		$processor = new \WP_HTML_Tag_Processor( $output );

		$this->assertTrue( $processor->next_tag( array( 'class_name' => 'wc-block-mini-cart' ) ), 'The Mini-Cart wrapper should be rendered.' );
		$this->assertStringContainsString( 'visibility:hidden', (string) $processor->get_attribute( 'style' ), 'The Mini-Cart should be hidden on the cart and checkout pages.' );
		$this->assertTrue( $processor->next_tag( array( 'class_name' => 'wc-block-mini-cart__button' ) ), 'The Mini-Cart button should be rendered.' );
		$this->assertTrue( $processor->get_attribute( 'disabled' ), 'The Mini-Cart button should be disabled on the cart and checkout pages.' );
	}

	/**
	 * Put the current test on the cart or checkout page.
	 *
	 * Replaces the setUp() stub with the real page check and turns it on through its public filter.
	 *
	 * @param string $page_check The conditional function for the page: is_cart or is_checkout.
	 */
	private function use_cart_or_checkout_page( string $page_check ): void {
		$this->register_legacy_proxy_function_mocks( array( $page_check => $page_check ) );
		add_filter( 'woocommerce_' . $page_check, '__return_true' );
	}

	/**
	 * Render the Mini-Cart block.
	 *
	 * @return string Rendered block markup.
	 */
	private function render_mini_cart_block(): string {
		$block = parse_blocks( '<!-- wp:woocommerce/mini-cart /-->' );
		return render_block( $block[0] );
	}

	/**
	 * Return the identifiers of the currently enqueued script modules.
	 *
	 * @return string[]
	 */
	private function get_enqueued_script_module_ids(): array {
		return wp_script_modules()->get_queue();
	}
}
