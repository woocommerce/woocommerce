<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks;

use Automattic\WooCommerce\Blocks\BlockTypesController;
use Automattic\WooCommerce\Blocks\BlockTypesLazyController;
use Automattic\WooCommerce\Enums\BlockUsageIndexStatus;
use Automattic\WooCommerce\Internal\Blocks\BlockUsageIndex;
use Automattic\WooCommerce\Blocks\Package;
use WC_Unit_Test_Case;
use WP_Block_Type_Registry;

/**
 * Tests for registering only the block types saved content uses on classic-theme front-end requests, and for the
 * render-time safety net that registers any other WooCommerce block when one renders anyway.
 */
class BlockTypesControllerDeferredRegistrationTest extends WC_Unit_Test_Case {

	/**
	 * A WooCommerce block that register_blocks() always registers.
	 *
	 * @var string
	 */
	private const SAMPLE_BLOCK = 'woocommerce/product-price';

	/**
	 * Another WooCommerce block that register_blocks() always registers.
	 *
	 * @var string
	 */
	private const OTHER_BLOCK = 'woocommerce/mini-cart';

	/**
	 * The System Under Test.
	 *
	 * @var BlockTypesController
	 */
	private BlockTypesController $sut;

	/**
	 * Start each test like a request whose block types have not been registered yet. The base class puts the
	 * unregistered block types back after the test.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->sut = Package::container()->get( BlockTypesController::class );
		delete_option( BlockUsageIndex::OPTION_NAME );
		delete_option( BlockUsageIndex::SOURCES_OPTION_NAME );
		delete_option( BlockTypesController::BLOCK_CLASS_MAP_OPTION );
		$this->start_new_request();
	}

	/**
	 * Restore the static registration state, which is process state the base class does not reset.
	 */
	public function tearDown(): void {
		$this->set_static( 'register_blocks_has_run', true );
		$this->set_static( 'registered_block_classes', array() );
		$this->set_static( 'block_class_map', null );
		$this->set_static( 'record_block_class_map', false );
		parent::tearDown();
	}

	/**
	 * Unregister WooCommerce block types and reset the controller's per-request state.
	 */
	private function start_new_request(): void {
		$registry = WP_Block_Type_Registry::get_instance();
		foreach ( array_keys( $registry->get_all_registered() ) as $name ) {
			if ( 0 === strpos( (string) $name, 'woocommerce/' ) ) {
				$registry->unregister( $name );
			}
		}

		$this->set_static( 'register_blocks_has_run', false );
		$this->set_static( 'registered_block_classes', array() );
		$this->set_static( 'block_class_map', null );
		$this->set_static( 'record_block_class_map', false );
		remove_all_filters( 'woocommerce_defer_block_registration' );

		// Let the lazy controller register its blocks again, as it would in a new request.
		$lazy_property = new \ReflectionProperty( BlockTypesController::class, 'lazy_blocks_controller' );
		$lazy_property->setAccessible( true );
		$lazy_registered = new \ReflectionProperty( BlockTypesLazyController::class, 'registered_blocks' );
		$lazy_registered->setAccessible( true );
		$lazy_registered->setValue( $lazy_property->getValue( $this->sut ), array() );
		remove_filter( 'the_content', array( $this->sut, 'register_blocks_for_content' ), 7 );
		remove_filter( 'widget_block_content', array( $this->sut, 'register_blocks_for_content' ), 7 );
		remove_filter( 'pre_render_block', array( $this->sut, 'register_blocks_for_rendered_block' ), 1 );
	}

	/**
	 * Set a static property on BlockTypesController.
	 *
	 * @param string $name  Property name.
	 * @param mixed  $value Value to set.
	 */
	private function set_static( string $name, $value ): void {
		$property = new \ReflectionProperty( BlockTypesController::class, $name );
		$property->setAccessible( true );
		$property->setValue( null, $value );
	}

	/**
	 * Record the block class map the way the first narrowed-down request does, then start a new request.
	 */
	private function record_block_class_map(): void {
		$this->set_static( 'record_block_class_map', true );
		$this->sut->register_blocks();
		$this->start_new_request();
	}

	/**
	 * Store a finished index with the given sources.
	 *
	 * @param array<string, string[]> $sources Block names per source.
	 */
	private function store_index( array $sources ): void {
		$blocks = array();
		foreach ( $sources as $names ) {
			$blocks = array_merge( $blocks, $names );
		}
		update_option( BlockUsageIndex::SOURCES_OPTION_NAME, $sources );
		update_option(
			BlockUsageIndex::OPTION_NAME,
			array(
				'version'    => BlockUsageIndex::VERSION,
				'wc_version' => WC_VERSION,
				'status'     => BlockUsageIndexStatus::COMPLETE,
				'blocks'     => array_values( array_unique( $blocks ) ),
				'attempts'   => 0,
			)
		);
	}

	/**
	 * Whether a block type is registered.
	 *
	 * @param string $name Block name.
	 * @return bool
	 */
	private function is_registered( string $name ): bool {
		return WP_Block_Type_Registry::get_instance()->is_registered( $name );
	}

	/**
	 * Run init's registration step with deferral forced on.
	 */
	private function init_with_registration_deferred(): void {
		add_filter( 'woocommerce_defer_block_registration', '__return_true' );
		$this->sut->register_blocks_on_init();
	}

	/**
	 * Store a finished index with no sources, as on a site whose content uses no WooCommerce blocks.
	 */
	private function store_empty_index(): void {
		$this->store_index( array() );
	}

	/**
	 * @testdox Init should register block types when registration is not deferred.
	 */
	public function test_init_registers_when_not_deferred(): void {
		add_filter( 'woocommerce_defer_block_registration', '__return_false' );

		$this->sut->register_blocks_on_init();

		$this->assertTrue( $this->is_registered( self::SAMPLE_BLOCK ) );
	}

	/**
	 * @testdox Init should leave block types unregistered, and hook the safety net before do_blocks, when deferred.
	 */
	public function test_init_defers_and_hooks_the_safety_net(): void {
		$this->store_empty_index();
		$this->init_with_registration_deferred();

		$this->assertFalse( $this->is_registered( self::SAMPLE_BLOCK ) );
		$this->assertSame( 7, has_filter( 'the_content', array( $this->sut, 'register_blocks_for_content' ) ), 'Must run before block hooks (8) and do_blocks (9).' );
		$this->assertSame( 7, has_filter( 'widget_block_content', array( $this->sut, 'register_blocks_for_content' ) ), 'Must run before do_blocks (9).' );
		$this->assertSame( 1, has_filter( 'pre_render_block', array( $this->sut, 'register_blocks_for_rendered_block' ) ), 'Must run before the pre_render_block callbacks of the blocks it registers.' );
	}

	/**
	 * @testdox Content without WooCommerce blocks should not trigger registration.
	 */
	public function test_plain_content_keeps_registration_deferred(): void {
		$this->store_empty_index();
		$this->init_with_registration_deferred();

		apply_filters( 'the_content', '<!-- wp:paragraph --><p>Hi</p><!-- /wp:paragraph -->' );
		do_blocks( '<!-- wp:paragraph --><p>Hi</p><!-- /wp:paragraph -->' );

		$this->assertFalse( $this->is_registered( self::SAMPLE_BLOCK ) );
	}

	/**
	 * @testdox Post content with a nested WooCommerce block should register block types before do_blocks runs.
	 */
	public function test_content_with_a_nested_woocommerce_block_registers_and_renders(): void {
		$this->store_empty_index();
		$this->init_with_registration_deferred();
		\WC_Helper_Product::create_simple_product();

		$html = apply_filters(
			'the_content',
			'<!-- wp:group --><div class="wp-block-group"><!-- wp:woocommerce/product-new {"columns":1,"rows":1} /--></div><!-- /wp:group -->'
		);

		$this->assertTrue( $this->is_registered( 'woocommerce/product-new' ) );
		$this->assertStringContainsString( 'wc-block-grid', $html, 'The nested block should render, not come out empty.' );
		$this->assertFalse( has_filter( 'the_content', array( $this->sut, 'register_blocks_for_content' ) ), 'Without a class map every block is registered, and the safety net unhooks itself.' );
	}

	/**
	 * @testdox With a class map, the safety net should register only the blocks about to render, and stay hooked.
	 */
	public function test_safety_net_registers_only_the_blocks_in_the_content(): void {
		$this->record_block_class_map();
		$this->store_empty_index();
		$this->init_with_registration_deferred();
		\WC_Helper_Product::create_simple_product();

		$html = apply_filters( 'the_content', '<!-- wp:group --><div class="wp-block-group"><!-- wp:woocommerce/product-new {"columns":1,"rows":1} /--></div><!-- /wp:group -->' );

		$this->assertStringContainsString( 'wc-block-grid', $html );
		$this->assertTrue( $this->is_registered( 'woocommerce/product-new' ) );
		$this->assertFalse( $this->is_registered( self::OTHER_BLOCK ) );
		$this->assertSame( 7, has_filter( 'the_content', array( $this->sut, 'register_blocks_for_content' ) ) );

		do_blocks( '<!-- wp:woocommerce/mini-cart /-->' );
		$this->assertTrue( $this->is_registered( self::OTHER_BLOCK ), 'A later block should still be caught.' );
	}

	/**
	 * @testdox Blocks hooked to a block in use (blockHooks), such as Saved for Later after Cart, should be registered.
	 */
	public function test_hooked_blocks_are_registered_with_their_anchor(): void {
		$this->record_block_class_map();
		$this->store_index( array( 'post:1' => array( 'woocommerce/cart' ) ) );

		$this->init_with_registration_deferred();

		$this->assertTrue( $this->is_registered( 'woocommerce/cart' ) );
		$this->assertTrue( $this->is_registered( 'woocommerce/saved-for-later' ) );
		$this->assertFalse( $this->is_registered( self::OTHER_BLOCK ) );
	}

	/**
	 * @testdox A block whose stylesheet another block type registers should get that block type registered too.
	 */
	public function test_block_types_that_register_shared_assets_are_registered(): void {
		foreach ( array_keys( wp_styles()->registered ) as $handle ) {
			if ( 0 === strpos( $handle, 'wc-blocks-style-' ) ) {
				wp_deregister_style( $handle );
			}
		}
		$this->record_block_class_map();
		wp_deregister_style( 'wc-blocks-style-all-products' );
		$this->store_index( array( 'post:1' => array( 'woocommerce/product-new' ) ) );

		$this->init_with_registration_deferred();

		$this->assertTrue( $this->is_registered( 'woocommerce/product-new' ) );
		$this->assertTrue( wp_style_is( 'wc-blocks-style-all-products', 'registered' ), 'The product grid stylesheet should be registered.' );
		$this->assertFalse( $this->is_registered( self::OTHER_BLOCK ) );
	}

	/**
	 * @testdox Init should register only the blocks saved content uses once the class map is recorded.
	 */
	public function test_init_registers_only_the_used_blocks(): void {
		$this->store_index( array( 'post:1' => array( self::SAMPLE_BLOCK ) ) );

		$this->init_with_registration_deferred();
		$this->assertTrue( $this->is_registered( self::OTHER_BLOCK ), 'The first request has no class map, so it registers every block and records one.' );
		$this->assertNotEmpty( get_option( BlockTypesController::BLOCK_CLASS_MAP_OPTION ) );

		$this->start_new_request();
		$this->init_with_registration_deferred();
		$this->assertTrue( $this->is_registered( self::SAMPLE_BLOCK ) );
		$this->assertFalse( $this->is_registered( self::OTHER_BLOCK ) );
	}

	/**
	 * @testdox A class map recorded for another block type list should be ignored and recorded again.
	 */
	public function test_class_map_for_another_block_type_list_is_ignored(): void {
		$this->record_block_class_map();
		$this->store_index( array( 'post:1' => array( self::SAMPLE_BLOCK ) ) );
		$add_type = static function ( $types ) {
			$types[] = 'ProductPrice';
			return $types;
		};
		add_filter( 'woocommerce_get_block_types', $add_type );

		try {
			$this->init_with_registration_deferred();
		} finally {
			remove_filter( 'woocommerce_get_block_types', $add_type );
		}

		$this->assertTrue( $this->is_registered( self::OTHER_BLOCK ), 'A changed block type list (an extension, or a feature such as the wishlist) should mean a full registration.' );
	}

	/**
	 * @testdox Requests with different block type lists should each keep their own class map.
	 */
	public function test_class_maps_for_different_block_type_lists_are_kept(): void {
		$this->record_block_class_map();
		$remove_type = static function ( $types ) {
			return array_values( array_diff( $types, array( 'MiniCart' ) ) );
		};
		add_filter( 'woocommerce_get_block_types', $remove_type );
		$this->record_block_class_map();
		remove_filter( 'woocommerce_get_block_types', $remove_type );

		$this->assertCount( 2, get_option( BlockTypesController::BLOCK_CLASS_MAP_OPTION ) );

		$this->store_index( array( 'post:1' => array( self::SAMPLE_BLOCK ) ) );
		$this->init_with_registration_deferred();
		$this->assertFalse( $this->is_registered( self::OTHER_BLOCK ), 'The map for the unfiltered list should still be there.' );
	}

	/**
	 * @testdox A class map that sends a name to the wrong class should fall back to every block and be dropped.
	 */
	public function test_wrong_class_map_entry_falls_back_to_every_block(): void {
		$this->record_block_class_map();
		$maps = get_option( BlockTypesController::BLOCK_CLASS_MAP_OPTION );
		$key  = array_key_first( $maps );

		$maps[ $key ]['classes'][ self::SAMPLE_BLOCK ] = 'MiniCart';
		update_option( BlockTypesController::BLOCK_CLASS_MAP_OPTION, $maps );
		$this->store_index( array( 'post:1' => array( self::SAMPLE_BLOCK ) ) );

		$this->init_with_registration_deferred();

		$this->assertTrue( $this->is_registered( self::SAMPLE_BLOCK ), 'The requested block must end up registered.' );
		$this->assertArrayNotHasKey( $key, get_option( BlockTypesController::BLOCK_CLASS_MAP_OPTION ), 'The wrong map should be dropped so the next request records a new one.' );
	}

	/**
	 * @testdox The safety net should register blocks that a block renders itself, such as the sale badge.
	 */
	public function test_safety_net_registers_implied_blocks(): void {
		$this->record_block_class_map();
		$this->store_empty_index();
		$this->init_with_registration_deferred();

		do_blocks( '<!-- wp:woocommerce/product-image /-->' );

		$this->assertTrue( $this->is_registered( 'woocommerce/product-sale-badge' ) );
	}

	/**
	 * @testdox The cache of blocks with WooCommerce parents should include blocks the safety net registers later.
	 */
	public function test_parent_cache_is_refreshed_after_late_registration(): void {
		$this->record_block_class_map();
		$this->store_empty_index();
		$this->init_with_registration_deferred();
		$this->assertArrayNotHasKey( 'woocommerce/filled-cart-block', $this->sut->get_registered_blocks_with_woocommerce_parent() );

		do_blocks( '<!-- wp:woocommerce/cart --><div><!-- wp:woocommerce/filled-cart-block --><div></div><!-- /wp:woocommerce/filled-cart-block --></div><!-- /wp:woocommerce/cart -->' );

		$this->assertArrayHasKey( 'woocommerce/filled-cart-block', $this->sut->get_registered_blocks_with_woocommerce_parent() );
	}

	/**
	 * @testdox The safety net should register the Products (Beta) block for a core/query block with its namespace.
	 */
	public function test_safety_net_registers_the_product_query_variation(): void {
		$this->record_block_class_map();
		$this->store_empty_index();
		$this->init_with_registration_deferred();

		do_blocks( '<!-- wp:query {"queryId":0,"query":{"postType":"product"},"namespace":"woocommerce/product-query"} --><div class="wp-block-query"></div><!-- /wp:query -->' );

		$this->assertTrue( $this->is_registered( 'woocommerce/product-query' ) );
		$this->assertFalse( $this->is_registered( self::OTHER_BLOCK ) );
	}

	/**
	 * @testdox A block name the class map doesn't know should register every block, to be safe.
	 */
	public function test_unknown_block_names_register_every_block(): void {
		$this->record_block_class_map();
		$this->store_index( array( 'post:1' => array( 'woocommerce/removed-block', self::SAMPLE_BLOCK ) ) );

		$this->init_with_registration_deferred();

		$this->assertTrue( $this->is_registered( self::OTHER_BLOCK ) );
	}

	/**
	 * @testdox A WooCommerce pattern in saved content should register every block.
	 */
	public function test_woocommerce_pattern_registers_every_block(): void {
		$this->record_block_class_map();
		$this->store_index( array( 'post:1' => array( BlockUsageIndex::ALL_BLOCKS ) ) );

		$this->init_with_registration_deferred();

		$this->assertTrue( $this->is_registered( self::OTHER_BLOCK ) );
	}

	/**
	 * @testdox A WooCommerce block rendered by code through do_blocks() should register block types first.
	 */
	public function test_do_blocks_with_a_nested_woocommerce_block_registers(): void {
		$this->store_empty_index();
		$this->init_with_registration_deferred();

		do_blocks( '<!-- wp:group --><div class="wp-block-group"><!-- wp:woocommerce/product-price /--></div><!-- /wp:group -->' );

		$this->assertTrue( $this->is_registered( self::SAMPLE_BLOCK ) );
	}

	/**
	 * @testdox The safety net should record the blocks it registered, so later requests register them at init.
	 */
	public function test_safety_net_records_a_runtime_use(): void {
		$this->record_block_class_map();
		$this->store_empty_index();
		$this->init_with_registration_deferred();

		apply_filters( 'widget_block_content', '<!-- wp:woocommerce/mini-cart /-->' );

		$runtime = get_option( BlockUsageIndex::SOURCES_OPTION_NAME )['runtime'];
		$this->assertContains( self::OTHER_BLOCK, $runtime );
		$this->assertContains( 'woocommerce/mini-cart-contents', $runtime, 'Blocks the mini cart renders from its own template should be caught too.' );
		$this->assertNotContains( self::SAMPLE_BLOCK, $runtime );
	}

	/**
	 * Build the index from the current content, record the class map, and pretend a GET request for a URL.
	 *
	 * @param string $url   Full URL being requested.
	 * @param array  $query Query string arguments.
	 */
	private function request_url( string $url, array $query = array() ): void {
		$this->set_permalink_structure( '/%postname%/' );
		Package::container()->get( BlockUsageIndex::class )->build();
		$this->record_block_class_map();
		$parts                     = wp_parse_url( $url );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_SERVER['HTTP_HOST']      = $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
		$_SERVER['REQUEST_URI']    = ( $parts['path'] ?? '/' ) . ( empty( $query ) ? '' : '?' . http_build_query( $query ) );
		$_GET                      = $query;
	}

	/**
	 * Create a published page with the given content.
	 *
	 * @param string $content Page content.
	 * @return int Page ID.
	 */
	private function create_page( string $content ): int {
		return self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_content' => $content,
			)
		);
	}

	/**
	 * Put back the request globals the per-page tests change.
	 */
	private function reset_request(): void {
		unset( $_SERVER['REQUEST_METHOD'], $_SERVER['HTTP_HOST'], $_SERVER['REQUEST_URI'] );
		$_GET = array();
	}

	/**
	 * @testdox A request for one page should register only that page's blocks, not those of other pages.
	 */
	public function test_per_page_registers_only_the_blocks_of_the_requested_page(): void {
		$page = $this->create_page( '<!-- wp:woocommerce/product-price /-->' );
		$this->create_page( '<!-- wp:woocommerce/mini-cart /-->' );
		$this->set_permalink_structure( '/%postname%/' );
		$this->request_url( get_permalink( $page ) );

		try {
			$this->init_with_registration_deferred();
		} finally {
			$this->reset_request();
		}

		$this->assertTrue( $this->is_registered( self::SAMPLE_BLOCK ) );
		$this->assertFalse( $this->is_registered( self::OTHER_BLOCK ) );
	}

	/**
	 * @testdox Site-wide sources such as block widgets should be registered on every page.
	 */
	public function test_per_page_includes_widget_blocks(): void {
		$page = $this->create_page( '<!-- wp:paragraph --><p>Hi</p><!-- /wp:paragraph -->' );
		$this->create_page( '<!-- wp:woocommerce/product-price /-->' );
		update_option(
			'widget_block',
			array(
				2              => array( 'content' => '<!-- wp:woocommerce/mini-cart /-->' ),
				'_multiwidget' => 1,
			)
		);
		$this->set_permalink_structure( '/%postname%/' );
		$this->request_url( get_permalink( $page ) );

		try {
			$this->init_with_registration_deferred();
		} finally {
			$this->reset_request();
		}

		$this->assertTrue( $this->is_registered( self::OTHER_BLOCK ) );
		$this->assertFalse( $this->is_registered( self::SAMPLE_BLOCK ) );
	}

	/**
	 * @testdox A synced pattern included in the page should bring its blocks.
	 */
	public function test_per_page_follows_synced_patterns(): void {
		$synced = self::factory()->post->create(
			array(
				'post_type'    => 'wp_block',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:woocommerce/product-price /-->',
			)
		);
		$page   = $this->create_page( '<!-- wp:block {"ref":' . $synced . '} /-->' );
		$this->create_page( '<!-- wp:woocommerce/mini-cart /-->' );
		$this->set_permalink_structure( '/%postname%/' );
		$this->request_url( get_permalink( $page ) );

		try {
			$this->init_with_registration_deferred();
		} finally {
			$this->reset_request();
		}

		$this->assertTrue( $this->is_registered( self::SAMPLE_BLOCK ) );
		$this->assertFalse( $this->is_registered( self::OTHER_BLOCK ) );
	}

	/**
	 * Requests that should not be narrowed down to one page.
	 *
	 * @return array<string, array{string, array}>
	 */
	public function site_wide_request_provider(): array {
		return array(
			'query string'      => array( 'page', array( 'add-to-cart' => '1' ) ),
			'pattern reference' => array( 'pattern', array() ),
			'unknown url'       => array( 'unknown', array() ),
			'filter turned off' => array( 'filter', array() ),
		);
	}

	/**
	 * @testdox Requests that can't be tied to one page for sure should register every block saved content uses.
	 * @dataProvider site_wide_request_provider
	 *
	 * @param string $kind  What makes the request site-wide.
	 * @param array  $query Query string arguments.
	 */
	public function test_requests_that_fall_back_to_site_wide_blocks( string $kind, array $query ): void {
		$content = 'pattern' === $kind
			? '<!-- wp:woocommerce/product-price /--><!-- wp:pattern {"slug":"my-theme/hero"} /-->'
			: '<!-- wp:woocommerce/product-price /-->';
		$page    = $this->create_page( $content );
		$this->create_page( '<!-- wp:woocommerce/mini-cart /-->' );
		$this->set_permalink_structure( '/%postname%/' );
		$this->request_url( 'unknown' === $kind ? home_url( '/no-such-page-here/' ) : get_permalink( $page ), $query );
		if ( 'filter' === $kind ) {
			add_filter( 'woocommerce_block_registration_per_page', '__return_false' );
		}

		try {
			$this->init_with_registration_deferred();
		} finally {
			$this->reset_request();
			remove_filter( 'woocommerce_block_registration_per_page', '__return_false' );
		}

		$this->assertTrue( $this->is_registered( self::SAMPLE_BLOCK ) );
		$this->assertTrue( $this->is_registered( self::OTHER_BLOCK ), 'Every block saved content uses should be registered.' );
	}

	/**
	 * @testdox The static front page should be tied to its page.
	 */
	public function test_static_front_page_is_narrowed_down(): void {
		$page = $this->create_page( '<!-- wp:woocommerce/product-price /-->' );
		$this->create_page( '<!-- wp:woocommerce/mini-cart /-->' );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $page );
		$this->request_url( home_url( '/' ) );

		try {
			$this->init_with_registration_deferred();
		} finally {
			$this->reset_request();
		}

		$this->assertTrue( $this->is_registered( self::SAMPLE_BLOCK ) );
		$this->assertFalse( $this->is_registered( self::OTHER_BLOCK ) );
	}

	/**
	 * @testdox Admin requests should register block types even when no saved content uses them.
	 */
	public function test_admin_requests_do_not_defer(): void {
		$this->store_empty_index();
		set_current_screen( 'edit-post' );

		try {
			$this->sut->register_blocks_on_init();
		} finally {
			set_current_screen( 'front' );
		}

		$this->assertTrue( $this->is_registered( self::SAMPLE_BLOCK ) );
	}

	/**
	 * @testdox Front-end requests should register block types while the index has not been built yet.
	 */
	public function test_front_end_requests_do_not_defer_without_an_index(): void {
		$this->sut->register_blocks_on_init();

		$this->assertTrue( $this->is_registered( self::SAMPLE_BLOCK ) );
	}
}
