<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\ComingSoon;

use Automattic\WooCommerce\Internal\ComingSoon\ComingSoonRequestHandler;

/**
 * Tests automatic navigation while only the store is in Coming Soon mode.
 */
class ComingSoonNavigationTest extends \WC_Unit_Test_Case {

	/**
	 * @testdox Only visitors to a store-only Coming Soon site should lose automatic store navigation.
	 * @testWith ["yes", "yes", false, false]
	 *           ["yes", "yes", true, true]
	 *           ["yes", "no", false, true]
	 *           ["no", "yes", false, true]
	 *
	 * @param string $coming_soon Whether Coming Soon mode is enabled.
	 * @param string $store_only Whether only the store is hidden.
	 * @param bool   $signed_in Whether the visitor is signed in.
	 * @param bool   $visible Whether to expect automatic store links.
	 */
	public function test_automatic_store_navigation( string $coming_soon, string $store_only, bool $signed_in, bool $visible ): void {
		update_option( 'woocommerce_coming_soon', $coming_soon );
		update_option( 'woocommerce_store_pages_only', $store_only );
		update_option( 'woocommerce_hooked_blocks_version', '8.4.0' );
		wp_set_current_user( $signed_in ? $this->factory->user->create() : 0 );

		wc_get_container()->get( ComingSoonRequestHandler::class )->register_navigation_filters();

		$header          = new \WP_Block_Template();
		$header->area    = 'header';
		$header->type    = 'wp_template_part';
		$header->slug    = 'header';
		$header->content = '<!-- wp:navigation /-->';
		$account         = 'woocommerce/customer-account';
		$this->assertSame( $visible, has_block( $account, apply_block_hooks_to_content( $header->content, $header ) ) );

		$header->content .= '<!-- wp:woocommerce/customer-account /-->';
		$this->assertTrue( has_block( $account, apply_block_hooks_to_content( $header->content, $header ) ) );
	}

	/**
	 * @testdox Automatic page lists should omit store pages without affecting other page queries.
	 */
	public function test_coming_soon_page_lists(): void {
		wp_set_current_user( 0 );
		update_option( 'woocommerce_coming_soon', 'yes' );
		update_option( 'woocommerce_store_pages_only', 'yes' );
		$pages = array();
		foreach ( array( 'shop', 'cart', 'checkout', 'myaccount', 'about' ) as $slug ) {
			$pages[ $slug ] = $this->factory->post->create(
				array(
					'post_type'  => 'page',
					'post_title' => "Test page $slug",
				)
			);
			if ( 'about' !== $slug ) {
				update_option( "woocommerce_{$slug}_page_id", $pages[ $slug ] );
			}
		}

		wc_get_container()->get( ComingSoonRequestHandler::class )->register_navigation_filters();
		$page_list = new \WP_Block_Type( 'core/page-list', array( 'render_callback' => 'render_block_core_page_list' ) );
		$block     = new \WP_Block( array( 'blockName' => 'core/page-list' ) );
		$markup    = call_user_func( $page_list->render_callback, array(), '', $block );
		$classic   = wp_list_pages( array( 'echo' => false ) );

		foreach ( array( $markup, $classic ) as $list ) {
			$this->assertStringContainsString( 'Test page about', $list );
			foreach ( array( 'shop', 'cart', 'checkout', 'myaccount' ) as $slug ) {
				$this->assertStringNotContainsString( "Test page $slug", $list );
			}
		}
		$this->assertContains( $pages['cart'], wp_list_pluck( (array) get_pages(), 'ID' ) );
	}
}
