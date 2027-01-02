<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\ComingSoon;

use Automattic\WooCommerce\Internal\ComingSoon\ComingSoonCacheInvalidator;

/**
 * Tests for the coming soon cache invalidator class.
 */
class ComingSoonCacheInvalidatorTest extends \WC_Unit_Test_Case {

	/**
	 * System under test.
	 *
	 * @var ComingSoonCacheInvalidator;
	 */
	private $sut;

	/**
	 * Setup.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->sut = wc_get_container()->get( ComingSoonCacheInvalidator::class );
	}

	/**
	 * @testdox Test cache invalidation when coming soon option is changed to yes.
	 */
	public function test_cache_invalidated_when_coming_soon_option_is_changed_yes() {
		update_option( 'woocommerce_coming_soon', 'no' );
		wp_cache_set( 'test_foo', 'bar' );
		update_option( 'woocommerce_coming_soon', 'yes' );

		$this->assertFalse( wp_cache_get( 'test_foo' ) );
	}

	/**
	 * @testdox Test cache invalidation when coming soon option is changed to no.
	 */
	public function test_cache_invalidated_when_coming_soon_option_is_changed_no() {
		update_option( 'woocommerce_coming_soon', 'yes' );
		wp_cache_set( 'test_foo', 'bar' );
		update_option( 'woocommerce_coming_soon', 'no' );

		$this->assertFalse( wp_cache_get( 'test_foo' ) );
	}

	/**
	 * @testdox Test cache invalidation when store pages only option is changed to yes.
	 */
	public function test_cache_invalidated_when_store_pages_only_option_is_changed_yes() {
		update_option( 'woocommerce_store_pages_only', 'no' );
		wp_cache_set( 'test_foo', 'bar' );
		update_option( 'woocommerce_store_pages_only', 'yes' );

		$this->assertFalse( wp_cache_get( 'test_foo' ) );
	}

	/**
	 * @testdox Test cache invalidation when store pages only option is changed to no.
	 */
	public function test_cache_invalidated_when_store_pages_only_option_is_changed_no() {
		update_option( 'woocommerce_store_pages_only', 'yes' );
		wp_cache_set( 'test_foo', 'bar' );
		update_option( 'woocommerce_store_pages_only', 'no' );

		$this->assertFalse( wp_cache_get( 'test_foo' ) );
	}

	/**
	 * @testdox Should invalidate caches when a missing option is added only if the value changes what visitors see.
	 * @testWith ["woocommerce_coming_soon", "yes", true]
	 *           ["woocommerce_coming_soon", "no", false]
	 *           ["woocommerce_store_pages_only", "yes", true]
	 *           ["woocommerce_store_pages_only", "no", false]
	 *
	 * @param string $option        Option name.
	 * @param string $value         Added value.
	 * @param bool   $is_invalidated Whether the caches are expected to be cleared.
	 */
	public function test_cache_invalidation_when_missing_option_is_added( string $option, string $value, bool $is_invalidated ): void {
		delete_option( $option );
		wp_cache_set( 'test_foo', 'bar' );

		update_option( $option, $value );

		$this->assertSame( $value, get_option( $option ) );
		$this->assertSame( $is_invalidated ? false : 'bar', wp_cache_get( 'test_foo' ) );
	}

	/**
	 * @testdox Should keep caches when a new install adds the options.
	 */
	public function test_cache_kept_when_new_install_adds_options(): void {
		delete_option( 'woocommerce_coming_soon' );
		delete_option( 'woocommerce_store_pages_only' );
		remove_all_actions( 'woocommerce_newly_installed' );
		add_action( 'woocommerce_newly_installed', array( \WC_Install::class, 'add_coming_soon_option' ) );
		wp_cache_set( 'test_foo', 'bar' );

		// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Running the install step under test.
		do_action( 'woocommerce_newly_installed' );

		$this->assertSame( 'yes', get_option( 'woocommerce_coming_soon' ) );
		$this->assertSame( 'yes', get_option( 'woocommerce_store_pages_only' ) );
		$this->assertSame( 'bar', wp_cache_get( 'test_foo' ) );
	}
}
