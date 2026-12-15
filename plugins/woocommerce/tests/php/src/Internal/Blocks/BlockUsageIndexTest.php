<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Blocks;

use Automattic\WooCommerce\Enums\BlockUsageIndexStatus;
use Automattic\WooCommerce\Internal\Blocks\BlockUsageIndex;
use WC_Unit_Test_Case;

/**
 * Unit tests for the BlockUsageIndex class.
 */
class BlockUsageIndexTest extends WC_Unit_Test_Case {

	/**
	 * The System Under Test.
	 *
	 * @var BlockUsageIndex
	 */
	private BlockUsageIndex $sut;

	/**
	 * Start every test without an index (the test bootstrap may have scheduled one) and with fresh save hooks.
	 */
	public function setUp(): void {
		parent::setUp();
		delete_option( BlockUsageIndex::OPTION_NAME );
		delete_option( BlockUsageIndex::SOURCES_OPTION_NAME );
		delete_option( 'widget_block' );
		$this->sut = new BlockUsageIndex();
		$this->sut->register_hooks();
	}

	/**
	 * The sources currently stored in the index.
	 *
	 * @return array<string, string[]>
	 */
	private function get_sources(): array {
		return get_option( BlockUsageIndex::SOURCES_OPTION_NAME, array() );
	}

	/**
	 * The block names the index reports as used, sorted.
	 *
	 * @return string[]
	 */
	private function get_used(): array {
		$names = $this->sut->get_used_block_names();
		sort( $names );
		return $names;
	}

	/**
	 * Block markup and the WooCommerce block names in it.
	 *
	 * @return array<string, array{string, string[]}>
	 */
	public function content_provider(): array {
		return array(
			'plain text'                  => array( 'Hello world', array() ),
			'core blocks only'            => array( '<!-- wp:paragraph --><p>Hi</p><!-- /wp:paragraph -->', array() ),
			'woocommerce block'           => array( '<!-- wp:woocommerce/product-price /-->', array( 'woocommerce/product-price' ) ),
			'block with attributes'       => array( '<!-- wp:woocommerce/product-new {"rows":1} /-->', array( 'woocommerce/product-new' ) ),
			'nested and repeated blocks'  => array( '<!-- wp:group --><div><!-- wp:woocommerce/cart --><div><!-- wp:woocommerce/filled-cart-block --><div></div><!-- /wp:woocommerce/filled-cart-block --></div><!-- /wp:woocommerce/cart --></div><!-- /wp:group --><!-- wp:woocommerce/cart /-->', array( 'woocommerce/cart', 'woocommerce/filled-cart-block' ) ),
			'newline after opener'        => array( "<!--\nwp:woocommerce/product-price /-->", array( 'woocommerce/product-price' ) ),
			'unregistered wc pattern'     => array( '<!-- wp:pattern {"slug":"woocommerce/not-a-registered-pattern"} /-->', array( BlockUsageIndex::ALL_BLOCKS ) ),
			'pattern with nested attrs'   => array( '<!-- wp:pattern {"style":{"spacing":{"margin":"0"}},"slug":"woocommerce/not-a-registered-pattern"} /-->', array( BlockUsageIndex::ALL_BLOCKS ) ),
			'block that renders another'  => array( '<!-- wp:woocommerce/product-image /-->', array( 'woocommerce/product-image', 'woocommerce/product-sale-badge' ) ),
			'products (beta) query'       => array( '<!-- wp:query {"queryId":0,"query":{"postType":"product"},"namespace":"woocommerce/product-query"} --><div></div><!-- /wp:query -->', array( BlockUsageIndex::PRODUCT_QUERY_BLOCK ) ),
			'plain core query'            => array( '<!-- wp:query {"queryId":0,"query":{"postType":"post"}} --><div></div><!-- /wp:query -->', array() ),
			'other plugin pattern'        => array( '<!-- wp:pattern {"slug":"my-theme/hero"} /-->', array() ),
			'similarly named namespace'   => array( '<!-- wp:woocommerce-extension/thing /-->', array() ),
			'woocommerce text in content' => array( '<p>We use wp:woocommerce/cart on the cart page</p>', array() ),
		);
	}

	/**
	 * @testdox Should list the WooCommerce blocks in block markup, and every block for a WooCommerce pattern.
	 * @dataProvider content_provider
	 *
	 * @param string   $content  Block markup.
	 * @param string[] $expected The WooCommerce block names in it.
	 */
	public function test_get_block_names_in_content( string $content, array $expected ): void {
		$names = BlockUsageIndex::get_block_names_in_content( $content );
		sort( $names );
		$this->assertSame( $expected, $names );
	}

	/**
	 * @testdox Registered patterns, including other plugins' and themes', should be looked into.
	 */
	public function test_registered_patterns_are_resolved(): void {
		register_block_pattern(
			'my-theme/shop-hero',
			array(
				'title'   => 'Shop hero',
				'content' => '<!-- wp:group --><div><!-- wp:pattern {"slug":"woocommerce/test-nested"} /--></div><!-- /wp:group -->',
			)
		);
		register_block_pattern(
			'woocommerce/test-nested',
			array(
				'title'   => 'Nested',
				'content' => '<!-- wp:woocommerce/product-price /-->',
			)
		);
		register_block_pattern(
			'woocommerce/test-core-only',
			array(
				'title'   => 'Core only',
				'content' => '<!-- wp:paragraph --><p>Hi</p><!-- /wp:paragraph -->',
			)
		);

		try {
			$this->assertSame( array( 'woocommerce/product-price' ), BlockUsageIndex::get_block_names_in_content( '<!-- wp:pattern {"slug":"my-theme/shop-hero"} /-->' ) );
			$this->assertSame( array(), BlockUsageIndex::get_block_names_in_content( '<!-- wp:pattern {"slug":"woocommerce/test-core-only"} /-->' ), 'A WooCommerce pattern of core blocks should not mean every block.' );
		} finally {
			unregister_block_pattern( 'my-theme/shop-hero' );
			unregister_block_pattern( 'woocommerce/test-nested' );
			unregister_block_pattern( 'woocommerce/test-core-only' );
		}
	}

	/**
	 * @testdox Every WooCommerce block that a block type builds and renders itself should be listed as implied.
	 */
	public function test_blocks_rendered_by_other_blocks_are_implied(): void {
		$implied = array_merge( ...array_values( BlockUsageIndex::IMPLIED_BLOCKS ) );
		$files   = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( WC_ABSPATH . 'src/Blocks/BlockTypes' ) );
		foreach ( $files as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading a local source file.
			$source = (string) file_get_contents( $file->getPathname() );
			preg_match_all( "/'blockName'\\s*=>[^;]*?'(woocommerce\\/[a-z0-9-]+)'/", $source, $matches );
			foreach ( $matches[1] as $name ) {
				$this->assertContains( $name, $implied, "{$file->getFilename()} builds $name itself; add it to BlockUsageIndex::IMPLIED_BLOCKS." );
			}
		}
	}

	/**
	 * @testdox Should not be ready, and should schedule one build, when the site has no index yet.
	 */
	public function test_missing_index_is_not_ready_and_schedules_a_build(): void {
		$this->assertFalse( $this->sut->is_ready() );
		$this->assertSame( array( BlockUsageIndex::ALL_BLOCKS ), $this->get_used(), 'A missing index must err on the side of registering.' );
		$this->assertTrue( as_has_scheduled_action( BlockUsageIndex::BUILD_ACTION ) );

		$this->sut->is_ready();
		$this->assertCount(
			1,
			as_get_scheduled_actions(
				array(
					'hook'   => BlockUsageIndex::BUILD_ACTION,
					'status' => \ActionScheduler_Store::STATUS_PENDING,
				),
				'ids'
			)
		);
	}

	/**
	 * @testdox A full build should find posts of any type that use WooCommerce blocks, and skip the rest.
	 */
	public function test_build_finds_posts_that_use_woocommerce_blocks(): void {
		$page    = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_content' => '<!-- wp:woocommerce/product-price /-->',
			)
		);
		$product = self::factory()->post->create(
			array(
				'post_type'    => 'product',
				'post_excerpt' => '<!-- wp:woocommerce/product-price /-->',
			)
		);
		$pattern = self::factory()->post->create(
			array(
				'post_type'    => 'wp_block',
				'post_content' => '<!-- wp:woocommerce/product-new /-->',
			)
		);
		$plain   = self::factory()->post->create( array( 'post_content' => '<!-- wp:paragraph --><p>Hi</p><!-- /wp:paragraph -->' ) );
		$trashed = self::factory()->post->create(
			array(
				'post_status'  => 'trash',
				'post_content' => '<!-- wp:woocommerce/product-price /-->',
			)
		);

		$this->sut->build();

		$this->assertTrue( $this->sut->is_ready() );
		$this->assertSame( array( 'woocommerce/product-new', 'woocommerce/product-price' ), $this->get_used() );
		$sources = $this->get_sources();
		$this->assertArrayHasKey( "post:$page", $sources );
		$this->assertArrayHasKey( "post:$product", $sources, 'A block in a product short description should count.' );
		$this->assertArrayHasKey( "post:$pattern", $sources, 'A synced pattern should count.' );
		$this->assertArrayNotHasKey( "post:$plain", $sources );
		$this->assertArrayNotHasKey( "post:$trashed", $sources );
	}

	/**
	 * @testdox A full build on a site without WooCommerce blocks should leave the index ready and empty.
	 */
	public function test_build_without_woocommerce_blocks(): void {
		self::factory()->post->create( array( 'post_content' => 'Plain content' ) );

		$this->sut->build();

		$this->assertTrue( $this->sut->is_ready() );
		$this->assertSame( array(), $this->get_used() );
	}

	/**
	 * @testdox Saving, editing, trashing and deleting a post should keep the index up to date.
	 */
	public function test_post_changes_update_the_index(): void {
		$this->sut->build();

		$post_id = self::factory()->post->create( array( 'post_content' => '<!-- wp:woocommerce/product-price /-->' ) );
		$this->assertSame( array( 'woocommerce/product-price' ), $this->get_used(), 'Saving a post with a WooCommerce block should add it.' );

		wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => '<!-- wp:woocommerce/product-new /-->',
			)
		);
		$this->assertSame( array( 'woocommerce/product-new' ), $this->get_used(), 'Swapping the block should replace it.' );

		wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => 'Plain content',
			)
		);
		$this->assertSame( array(), $this->get_used(), 'Editing the block out should remove it.' );

		wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => '<!-- wp:woocommerce/product-price /-->',
			)
		);
		wp_trash_post( $post_id );
		$this->assertSame( array(), $this->get_used(), 'A trashed post does not render, so it should be removed.' );

		wp_untrash_post( $post_id );
		$this->assertSame( array( 'woocommerce/product-price' ), $this->get_used(), 'Restoring the post should add it back.' );

		wp_delete_post( $post_id, true );
		$this->assertSame( array(), $this->get_used(), 'Deleting the post should remove it.' );
	}

	/**
	 * @testdox Saving block widgets should keep the index up to date.
	 */
	public function test_widget_changes_update_the_index(): void {
		$this->sut->build();

		update_option(
			'widget_block',
			array(
				2              => array( 'content' => '<!-- wp:woocommerce/mini-cart /-->' ),
				'_multiwidget' => 1,
			)
		);
		$this->assertSame( array( 'woocommerce/mini-cart' ), $this->get_sources()['widgets'] );

		update_option(
			'widget_block',
			array(
				2              => array( 'content' => '<!-- wp:paragraph --><p>Hi</p><!-- /wp:paragraph -->' ),
				'_multiwidget' => 1,
			)
		);
		$this->assertArrayNotHasKey( 'widgets', $this->get_sources() );
	}

	/**
	 * @testdox A full build should pick up block widgets.
	 */
	public function test_build_finds_block_widgets(): void {
		update_option(
			'widget_block',
			array(
				2              => array( 'content' => '<!-- wp:woocommerce/mini-cart /-->' ),
				'_multiwidget' => 1,
			)
		);

		$this->sut->build();

		$this->assertArrayHasKey( 'widgets', $this->get_sources() );
	}

	/**
	 * @testdox Saving content while a build is pending should not mark the index ready.
	 */
	public function test_saves_before_the_first_build_leave_the_index_pending(): void {
		$this->sut->schedule_build();

		self::factory()->post->create( array( 'post_content' => '<!-- wp:woocommerce/product-price /-->' ) );

		$this->assertFalse( $this->sut->is_ready() );
		$this->assertSame( array( BlockUsageIndex::ALL_BLOCKS ), $this->get_used() );
	}

	/**
	 * @testdox Recording a runtime use should add those blocks until the next build.
	 */
	public function test_record_runtime_use(): void {
		self::factory()->post->create( array( 'post_content' => '<!-- wp:woocommerce/product-price /-->' ) );
		$this->sut->build();

		$this->sut->record_runtime_use( array( 'woocommerce/mini-cart' ) );
		$this->sut->record_runtime_use( array( 'woocommerce/cart' ) );
		$this->assertSame( array( 'woocommerce/cart', 'woocommerce/mini-cart', 'woocommerce/product-price' ), $this->get_used() );

		$this->sut->record_runtime_use( array( BlockUsageIndex::ALL_BLOCKS ) );
		$this->assertSame( array( BlockUsageIndex::ALL_BLOCKS ), $this->get_used(), 'Every block should win over a list.' );

		$this->sut->build();
		$this->assertSame( array( 'woocommerce/product-price' ), $this->get_used() );
	}

	/**
	 * @testdox A build that never finished should be scheduled again.
	 */
	public function test_pending_index_without_a_scheduled_build_is_rescheduled(): void {
		$this->sut->schedule_build();
		as_unschedule_all_actions( BlockUsageIndex::BUILD_ACTION );

		$this->assertFalse( $this->sut->is_ready() );
		$this->assertTrue( as_has_scheduled_action( BlockUsageIndex::BUILD_ACTION ) );
	}

	/**
	 * @testdox A full build should find a Products (Beta) block.
	 */
	public function test_build_finds_the_product_query_variation(): void {
		$page = self::factory()->post->create( array( 'post_content' => '<!-- wp:query {"queryId":0,"query":{"postType":"product"},"namespace":"woocommerce/product-query"} --><div></div><!-- /wp:query -->' ) );

		$this->sut->build();

		$this->assertSame( array( BlockUsageIndex::PRODUCT_QUERY_BLOCK ), $this->get_sources()[ "post:$page" ] );
	}

	/**
	 * @testdox A build that keeps failing should stop being scheduled.
	 */
	public function test_build_attempts_are_limited(): void {
		for ( $i = 0; $i < BlockUsageIndex::MAX_BUILD_ATTEMPTS + 2; $i++ ) {
			$this->sut->is_ready();
			as_unschedule_all_actions( BlockUsageIndex::BUILD_ACTION );
		}

		$this->sut->is_ready();
		$this->assertFalse( as_has_scheduled_action( BlockUsageIndex::BUILD_ACTION ) );
		$this->assertSame( BlockUsageIndex::MAX_BUILD_ATTEMPTS, get_option( BlockUsageIndex::OPTION_NAME )['attempts'] );
	}

	/**
	 * @testdox Background rebuilds that never finish should stop being scheduled, until a build finishes.
	 */
	public function test_rebuild_attempts_are_limited(): void {
		$this->sut->build();
		for ( $i = 0; $i < BlockUsageIndex::MAX_BUILD_ATTEMPTS; $i++ ) {
			as_unschedule_all_actions( BlockUsageIndex::BUILD_ACTION );
			$this->sut->schedule_rebuild();
			$this->assertTrue( $this->build_is_scheduled() );
		}
		as_unschedule_all_actions( BlockUsageIndex::BUILD_ACTION );
		$this->sut->schedule_rebuild();
		$this->assertFalse( $this->build_is_scheduled() );
		$this->assertSame( BlockUsageIndex::MAX_BUILD_ATTEMPTS, get_option( BlockUsageIndex::OPTION_NAME )['rebuild_attempts'] );

		$this->sut->build();
		$this->sut->schedule_rebuild();
		$this->assertTrue( $this->build_is_scheduled(), 'A finished build should reset the count.' );
		$this->assertTrue( $this->sut->is_ready(), 'The current index should stay in use meanwhile.' );
	}

	/**
	 * @testdox A build whose database read fails should keep the current index.
	 */
	public function test_failed_build_query_keeps_the_index(): void {
		global $wpdb;
		$post_id = self::factory()->post->create( array( 'post_content' => '<!-- wp:woocommerce/product-price /-->' ) );
		$this->sut->build();
		$built_at = get_option( BlockUsageIndex::OPTION_NAME )['built_at'];
		// Written without the save hooks, so only a build that reads the posts would notice it.
		$wpdb->update( $wpdb->posts, array( 'post_content' => '<!-- wp:woocommerce/mini-cart /-->' ), array( 'ID' => $post_id ) );
		clean_post_cache( $post_id );
		$break    = static fn( $query ) => false !== strpos( $query, 'SELECT ID, post_type, post_status' ) ? 'SELECT broken FROM' : $query;
		add_filter( 'query', $break );
		$suppress = $wpdb->suppress_errors( true );

		try {
			$this->sut->build();
		} finally {
			remove_filter( 'query', $break );
			$wpdb->suppress_errors( $suppress );
		}

		$this->assertSame( array( 'woocommerce/product-price' ), $this->get_used() );
		$this->assertSame( $built_at, get_option( BlockUsageIndex::OPTION_NAME )['built_at'] );
	}

	/**
	 * @testdox A post saved while a build reads the posts should end up in the index.
	 */
	public function test_post_saved_during_a_build_is_kept(): void {
		global $wpdb;
		$post_id = self::factory()->post->create( array( 'post_content' => '<!-- wp:woocommerce/product-price /-->' ) );
		$saved   = false;
		$save    = static function ( $query ) use ( &$saved, $post_id, $wpdb ) {
			if ( ! $saved && false !== strpos( $query, 'SELECT ID, post_type, post_status' ) ) {
				$saved = true;
				// Saved right after the build read the post list, without the save hooks seeing a finished index.
				$wpdb->update(
					$wpdb->posts,
					array(
						'post_content'      => '<!-- wp:woocommerce/mini-cart /-->',
						'post_modified_gmt' => gmdate( 'Y-m-d H:i:s' ),
					),
					array( 'ID' => $post_id )
				);
			}
			return $query;
		};
		add_filter( 'query', $save );

		try {
			$this->sut->build();
		} finally {
			remove_filter( 'query', $save );
		}

		$this->assertSame( array( 'woocommerce/mini-cart' ), $this->get_used() );
	}

	/**
	 * @testdox A save that finds the sources locked by another request should schedule a rebuild instead.
	 */
	public function test_locked_sources_schedule_a_rebuild(): void {
		global $wpdb;
		$this->sut->build();
		as_unschedule_all_actions( BlockUsageIndex::BUILD_ACTION );
		$wpdb->insert(
			$wpdb->options,
			array(
				'option_name'  => BlockUsageIndex::LOCK_OPTION_NAME,
				'option_value' => (string) time(),
				'autoload'     => 'off',
			)
		);

		try {
			self::factory()->post->create( array( 'post_content' => '<!-- wp:woocommerce/product-price /-->' ) );
		} finally {
			$wpdb->delete( $wpdb->options, array( 'option_name' => BlockUsageIndex::LOCK_OPTION_NAME ) );
		}

		$this->assertSame( array(), $this->get_used() );
		$this->assertTrue( $this->build_is_scheduled() );
	}

	/**
	 * @testdox A lock that was never released should be taken over once it is old.
	 */
	public function test_abandoned_lock_is_taken_over(): void {
		global $wpdb;
		$this->sut->build();
		$wpdb->insert(
			$wpdb->options,
			array(
				'option_name'  => BlockUsageIndex::LOCK_OPTION_NAME,
				'option_value' => (string) ( time() - BlockUsageIndex::LOCK_TIMEOUT - 5 ),
				'autoload'     => 'off',
			)
		);

		self::factory()->post->create( array( 'post_content' => '<!-- wp:woocommerce/product-price /-->' ) );

		$this->assertSame( array( 'woocommerce/product-price' ), $this->get_used() );
		$this->assertNull( $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", BlockUsageIndex::LOCK_OPTION_NAME ) ), 'The lock should be released.' );
	}

	/**
	 * @testdox The autoloaded option should hold only the block names in use, not every source.
	 */
	public function test_autoloaded_option_holds_only_the_block_names(): void {
		self::factory()->post->create( array( 'post_content' => '<!-- wp:woocommerce/product-price /-->' ) );
		self::factory()->post->create( array( 'post_content' => '<!-- wp:woocommerce/product-price /-->' ) );

		$this->sut->build();

		$index = get_option( BlockUsageIndex::OPTION_NAME );
		$this->assertSame( array( 'woocommerce/product-price' ), $index['blocks'] );
		$this->assertArrayNotHasKey( 'sources', $index );
		$this->assertCount( 2, $this->get_sources() );
	}

	/**
	 * @testdox An index from another WooCommerce version should be rebuilt, since bundled patterns may have changed.
	 */
	public function test_index_from_another_woocommerce_version_is_rebuilt(): void {
		$this->sut->build();
		$index               = get_option( BlockUsageIndex::OPTION_NAME );
		$index['wc_version'] = '1.0.0';
		update_option( BlockUsageIndex::OPTION_NAME, $index );

		$this->assertFalse( $this->sut->is_ready() );
		$this->assertTrue( as_has_scheduled_action( BlockUsageIndex::BUILD_ACTION ) );
	}

	/**
	 * Whether a build is scheduled.
	 *
	 * @return bool
	 */
	private function build_is_scheduled(): bool {
		return as_has_scheduled_action( BlockUsageIndex::BUILD_ACTION );
	}

	/**
	 * @testdox An index older than a week should stay in use and be rebuilt in the background, asked for once a day.
	 */
	public function test_old_index_is_rebuilt_in_the_background(): void {
		$this->sut->build();
		$index             = get_option( BlockUsageIndex::OPTION_NAME );
		$index['built_at'] = time() - BlockUsageIndex::REBUILD_INTERVAL - 10;
		update_option( BlockUsageIndex::OPTION_NAME, $index );
		as_unschedule_all_actions( BlockUsageIndex::BUILD_ACTION );

		$this->assertTrue( $this->sut->is_ready(), 'The old index should stay in use.' );
		$this->assertTrue( $this->build_is_scheduled() );

		as_unschedule_all_actions( BlockUsageIndex::BUILD_ACTION );
		$this->sut->is_ready();
		$this->assertFalse( $this->build_is_scheduled(), 'A rebuild should be asked for at most once a day.' );
	}

	/**
	 * @testdox A rebuild should pick up content written without the save hooks and drop stale runtime entries.
	 */
	public function test_rebuild_catches_direct_database_changes(): void {
		global $wpdb;
		$post_id = self::factory()->post->create( array( 'post_content' => 'Plain content' ) );
		$this->sut->build();
		$this->sut->record_runtime_use( array( 'woocommerce/mini-cart' ) );
		$wpdb->update( $wpdb->posts, array( 'post_content' => '<!-- wp:woocommerce/product-price /-->' ), array( 'ID' => $post_id ) );

		$this->sut->build();

		$this->assertSame( array( 'woocommerce/product-price' ), $this->get_used() );
	}

	/**
	 * @testdox Switching or updating themes and plugins, and toggling other plugins, should schedule a rebuild.
	 */
	public function test_theme_and_plugin_changes_schedule_a_rebuild(): void {
		$this->sut->build();

		as_unschedule_all_actions( BlockUsageIndex::BUILD_ACTION );
		switch_theme( get_stylesheet() );
		$this->assertTrue( $this->build_is_scheduled(), 'Switching themes should schedule a rebuild.' );
		$this->assertSame( 10, has_action( 'upgrader_process_complete', array( $this->sut, 'schedule_rebuild' ) ), 'Updating themes and plugins should schedule a rebuild.' );

		as_unschedule_all_actions( BlockUsageIndex::BUILD_ACTION );
		do_action( 'activated_plugin', 'some-plugin/some-plugin.php', false );
		$this->assertTrue( $this->build_is_scheduled() );

		as_unschedule_all_actions( BlockUsageIndex::BUILD_ACTION );
		do_action( 'deactivated_plugin', plugin_basename( WC_PLUGIN_FILE ), false );
		$this->assertFalse( $this->build_is_scheduled(), 'Deactivating WooCommerce itself should not.' );

		$this->assertTrue( $this->sut->is_ready(), 'The current index should stay in use meanwhile.' );
	}

	/**
	 * @testdox WooCommerce's own patterns should be registered and read when the request skipped registering them.
	 */
	public function test_woocommerce_patterns_are_registered_when_missing(): void {
		$registry = \WP_Block_Patterns_Registry::get_instance();
		if ( $registry->is_registered( 'woocommerce/cart-empty-message' ) ) {
			$registry->unregister( 'woocommerce/cart-empty-message' );
		}

		$flag = new \ReflectionProperty( BlockUsageIndex::class, 'patterns_registered' );
		$flag->setAccessible( true );
		$flag->setValue( null, false );

		$names = BlockUsageIndex::get_block_names_in_content( '<!-- wp:pattern {"slug":"woocommerce/cart-empty-message"} /-->' );

		$this->assertTrue( $registry->is_registered( 'woocommerce/cart-empty-message' ) );
		$this->assertNotContains( BlockUsageIndex::ALL_BLOCKS, $names );
	}

	/**
	 * @testdox Site-wide block names should come from widgets and runtime use, not from posts.
	 */
	public function test_global_block_names(): void {
		self::factory()->post->create( array( 'post_content' => '<!-- wp:woocommerce/product-price /-->' ) );
		update_option(
			'widget_block',
			array(
				2              => array( 'content' => '<!-- wp:woocommerce/mini-cart /-->' ),
				'_multiwidget' => 1,
			)
		);
		$this->sut->build();
		$this->sut->record_runtime_use( array( 'woocommerce/cart' ) );

		$this->assertSame( array( 'woocommerce/cart', 'woocommerce/mini-cart' ), $this->sut->get_global_block_names() );
	}

	/**
	 * @testdox A post's block names should be read from its content, excerpt and synced patterns, or null if unsure.
	 */
	public function test_get_block_names_for_post(): void {
		$synced  = self::factory()->post->create(
			array(
				'post_type'    => 'wp_block',
				'post_content' => '<!-- wp:woocommerce/mini-cart /-->',
			)
		);
		$product = self::factory()->post->create(
			array(
				'post_type'    => 'product',
				'post_content' => '<!-- wp:block {"ref":' . $synced . '} /-->',
				'post_excerpt' => '<!-- wp:woocommerce/product-price /-->',
			)
		);
		$pattern = self::factory()->post->create( array( 'post_content' => '<!-- wp:pattern {"slug":"my-theme/hero"} /-->' ) );
		$draft   = self::factory()->post->create(
			array(
				'post_status'  => 'draft',
				'post_content' => '<!-- wp:woocommerce/cart /-->',
			)
		);

		$names = $this->sut->get_block_names_for_post( $product );
		sort( $names );
		$this->assertSame( array( 'woocommerce/mini-cart', 'woocommerce/product-price' ), $names );
		$this->assertNull( $this->sut->get_block_names_for_post( $pattern ), 'A pattern reference should not be narrowed down.' );
		$this->assertNull( $this->sut->get_block_names_for_post( $draft ) );
		$this->assertNull( $this->sut->get_block_names_for_post( 999999 ) );
	}

	/**
	 * @testdox An index from an older format should be treated as missing.
	 */
	public function test_older_index_format_is_rebuilt(): void {
		update_option(
			BlockUsageIndex::OPTION_NAME,
			array(
				'version'    => BlockUsageIndex::VERSION - 1,
				'wc_version' => WC_VERSION,
				'status'     => BlockUsageIndexStatus::COMPLETE,
				'blocks'     => array(),
			)
		);

		$this->assertFalse( $this->sut->is_ready() );
		$this->assertTrue( as_has_scheduled_action( BlockUsageIndex::BUILD_ACTION ) );
	}
}
