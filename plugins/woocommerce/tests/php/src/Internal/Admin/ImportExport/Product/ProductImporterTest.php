<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Admin\ImportExport\Product;

use Automattic\WooCommerce\Internal\Admin\ImportExport\Product\ProductImportLock;
use Automattic\WooCommerce\Internal\Admin\ImportExport\Product\ImportPlaceholders;
use Automattic\WooCommerce\Internal\Admin\ImportExport\ImportLockedException;
use Automattic\WooCommerce\Internal\Admin\ImportExport\Product\ProductImporter;
use Automattic\WooCommerce\Internal\Admin\ImportExport\Product\MappingResolver;
use Automattic\WooCommerce\Internal\ProductFeed\Utils\MemoryManager;
use WC_Unit_Test_Case;
use WC_Unit_Tests_Bootstrap;

/**
 * Tests for the ProductImporter class.
 */
class ProductImporterTest extends WC_Unit_Test_Case {

	/**
	 * The System Under Test.
	 *
	 * @var ProductImporter
	 */
	private $sut;

	/**
	 * Files created by tests that should be deleted during tear down.
	 *
	 * @var string[]
	 */
	private $files_to_delete = array();

	/**
	 * The site-wide product import lock, used directly by tests to simulate a concurrent import.
	 *
	 * @var ProductImportLock
	 */
	private $import_lock;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();

		$bootstrap = WC_Unit_Tests_Bootstrap::instance();
		require_once $bootstrap->plugin_dir . '/includes/import/class-wc-product-csv-importer.php';
		require_once $bootstrap->plugin_dir . '/includes/admin/importers/class-wc-product-csv-importer-controller.php';

		$this->import_lock = new ProductImportLock();

		$this->sut = new ProductImporter();
		$this->sut->init( new MappingResolver(), $this->import_lock, new ImportPlaceholders(), new MemoryManager() );
	}

	/**
	 * Tear down test fixtures.
	 */
	public function tearDown(): void {
		try {
			foreach ( $this->files_to_delete as $file ) {
				wp_delete_file( $file );
			}
			$this->files_to_delete = array();
		} finally {
			parent::tearDown();
		}
	}

	/**
	 * @testdox Should throw ImportLockedException when another run already holds the import lock.
	 */
	public function test_run_throws_when_the_import_lock_is_held(): void {
		$this->assertTrue( $this->import_lock->acquire( ProductImportLock::HOLDER_CLI ) );

		$file = $this->write_csv( "Type,SKU,Name\nsimple,IMPORT-RUNNER-LOCKED,Locked Product\n" );

		$this->expectException( ImportLockedException::class );

		$this->sut->run(
			$file,
			array(
				'mapping' => array(
					'Type' => 'type',
					'SKU'  => 'sku',
					'Name' => 'name',
				),
			)
		);
	}

	/**
	 * @testdox Should not create the product for a run refused because the lock is held.
	 */
	public function test_run_does_not_import_when_the_import_lock_is_held(): void {
		$this->import_lock->acquire( ProductImportLock::HOLDER_CLI );

		$file = $this->write_csv( "Type,SKU,Name\nsimple,IMPORT-RUNNER-LOCKED-2,Locked Product\n" );

		try {
			$this->sut->run(
				$file,
				array(
					'mapping' => array(
						'Type' => 'type',
						'SKU'  => 'sku',
						'Name' => 'name',
					),
				)
			);
			$this->fail( 'Expected ImportLockedException to be thrown.' );
		} catch ( ImportLockedException $exception ) {
			$this->assertSame( 0, wc_get_product_id_by_sku( 'IMPORT-RUNNER-LOCKED-2' ) );
		}
	}

	/**
	 * @testdox Should take over a CLI lock that has been inactive for longer than the stale time, and import.
	 */
	public function test_run_takes_over_a_stale_cli_lock(): void {
		$this->assertTrue( $this->import_lock->acquire( ProductImportLock::HOLDER_CLI ) );
		$this->age_lock( 11 * MINUTE_IN_SECONDS );

		$results = $this->sut->run(
			$this->write_csv( "Type,SKU,Name\nsimple,IMPORT-RUNNER-STALE-LOCK,Stale Lock Product\n" ),
			array( 'mapping' => $this->get_simple_mapping() )
		);

		$this->assertSame( 1, $results['imported'] );
		$this->assertGreaterThan( 0, wc_get_product_id_by_sku( 'IMPORT-RUNNER-STALE-LOCK' ) );
	}

	/**
	 * @testdox Should refresh the lock before a row once the refresh interval has passed.
	 */
	public function test_run_refreshes_the_lock_during_a_batch_when_due(): void {
		$age = $this->get_lock_age_seen_by_first_row( 5 * MINUTE_IN_SECONDS );

		$this->assertLessThan( MINUTE_IN_SECONDS, $age );
	}

	/**
	 * @testdox Should not write the lock before a row while the last refresh is recent.
	 */
	public function test_run_does_not_refresh_the_lock_before_the_interval_has_passed(): void {
		$age = $this->get_lock_age_seen_by_first_row( 30 );

		$this->assertGreaterThanOrEqual( 30, $age );
	}

	/**
	 * @testdox Should remove its lock refresh callback when a batch throws.
	 */
	public function test_run_removes_the_lock_refresh_callback_when_a_batch_throws(): void {
		$hook  = 'woocommerce_product_import_before_import';
		$count = static function () use ( $hook ): int {
			global $wp_filter;
			return count( $wp_filter[ $hook ]->callbacks[10] ?? array() );
		};

		$before = $count();
		$throw  = static function (): void {
			throw new \RuntimeException( 'Batch failed' );
		};
		add_action( $hook, $throw, 5 );

		try {
			$this->sut->run( $this->write_csv( "Type,SKU,Name\nsimple,IMPORT-RUNNER-THROW,Throwing\n" ), array( 'mapping' => $this->get_simple_mapping() ) );
			$this->fail( 'Expected the batch to throw.' );
		} catch ( \RuntimeException $exception ) {
			$this->assertSame( 'Batch failed', $exception->getMessage() );
		} finally {
			remove_action( $hook, $throw, 5 );
		}

		$this->assertSame( $before, $count() );
	}

	/**
	 * @testdox Should leave term counting deferred and cache addition suspended when they were before the import.
	 */
	public function test_run_restores_the_previous_term_counting_and_cache_states(): void {
		wp_defer_term_counting( true );
		wp_suspend_cache_addition( true );

		try {
			$this->sut->run( $this->write_csv( "Type,SKU,Name\nsimple,IMPORT-RUNNER-STATE,State\n" ), array( 'mapping' => $this->get_simple_mapping() ) );
			$this->assertTrue( wp_defer_term_counting() );
			$this->assertTrue( wp_suspend_cache_addition() );
		} finally {
			wp_suspend_cache_addition( false );
			wp_defer_term_counting( false );
		}
	}

	/**
	 * @testdox Should refuse a mapping with no id, sku, GTIN or name column, so a wrong delimiter cannot create blank products.
	 */
	public function test_run_refuses_a_mapping_without_an_identifying_column(): void {
		$before = wp_count_posts( 'product' )->publish;

		try {
			$this->sut->run(
				$this->write_csv( "Type;SKU;Name\nsimple;IMPORT-RUNNER-SEMI;Semicolon\n" ),
				array( 'mapping' => array( 'Type;SKU;Name' => '' ) )
			);
			$this->fail( 'Expected the run to refuse the mapping.' );
		} catch ( \InvalidArgumentException $exception ) {
			$this->assertStringContainsString( 'No column maps to id, sku, global_unique_id or name', $exception->getMessage() );
		}

		$this->assertSame( $before, wp_count_posts( 'product' )->publish );
		$this->assertNull( $this->import_lock->get_age() );
	}

	/**
	 * @testdox Should report leftover placeholders while it holds the lock.
	 */
	public function test_run_reports_pending_placeholders_while_holding_the_lock(): void {
		$this->create_placeholder();

		$reported_count = null;
		$lock_age       = null;

		$this->sut->run(
			$this->write_csv( "Type,SKU,Name\nsimple,IMPORT-RUNNER-PENDING,Pending Product\n" ),
			array( 'mapping' => $this->get_simple_mapping() ),
			null,
			function ( int $count ) use ( &$reported_count, &$lock_age ): void {
				$reported_count = $count;
				$lock_age       = $this->import_lock->get_age();
			}
		);

		$this->assertSame( 1, $reported_count );
		$this->assertNotNull( $lock_age );
	}

	/**
	 * @testdox Should not report placeholders when none were left behind.
	 */
	public function test_run_does_not_report_pending_placeholders_when_there_are_none(): void {
		$reported = false;

		$this->sut->run(
			$this->write_csv( "Type,SKU,Name\nsimple,IMPORT-RUNNER-NONE,No Placeholders\n" ),
			array( 'mapping' => $this->get_simple_mapping() ),
			null,
			static function () use ( &$reported ): void {
				$reported = true;
			}
		);

		$this->assertFalse( $reported );
	}

	/**
	 * @testdox Should release the lock and keep the placeholders when the placeholder callback aborts the run.
	 */
	public function test_run_releases_the_lock_when_the_placeholder_callback_aborts(): void {
		$placeholder_id = $this->create_placeholder();

		try {
			$this->sut->run(
				$this->write_csv( "Type,SKU,Name\nsimple,IMPORT-RUNNER-ABORT,Aborted\n" ),
				array( 'mapping' => $this->get_simple_mapping() ),
				null,
				static function (): void {
					throw new \InvalidArgumentException( 'Aborted' );
				}
			);
			$this->fail( 'Expected the callback to abort the run.' );
		} catch ( \InvalidArgumentException $exception ) {
			$this->assertSame( 'Aborted', $exception->getMessage() );
		}

		$this->assertNull( $this->import_lock->get_age() );
		$this->assertSame( 0, wc_get_product_id_by_sku( 'IMPORT-RUNNER-ABORT' ) );
		$this->assertNotNull( get_post( $placeholder_id ) );
	}

	/**
	 * @testdox Should stop without importing or touching the new lock when another import takes the lock over during the placeholder prompt.
	 */
	public function test_run_stops_when_the_lock_is_taken_over_during_the_placeholder_prompt(): void {
		global $wpdb;

		$this->create_placeholder();
		$other_run = new ProductImportLock();

		try {
			$this->sut->run(
				$this->write_csv( "Type,SKU,Name\nsimple,IMPORT-RUNNER-TAKEOVER,Taken Over\n" ),
				array( 'mapping' => $this->get_simple_mapping() ),
				null,
				function () use ( $wpdb, $other_run ): void {
					// Simulate a prompt left open past the stale timeout, then an admin import taking over.
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$wpdb->query( "UPDATE {$wpdb->options} SET option_value = CONCAT( 1, SUBSTRING( option_value, LOCATE( ':', option_value ) ) ) WHERE option_name = 'wc_product_importing'" );
					$this->assertTrue( $other_run->acquire( ProductImportLock::HOLDER_ADMIN ) );
				}
			);
			$this->fail( 'Expected the run to stop once it lost the lock.' );
		} catch ( ImportLockedException $exception ) {
			$this->assertStringContainsString( 'took over', $exception->getMessage() );
		}

		$this->assertSame( 0, wc_get_product_id_by_sku( 'IMPORT-RUNNER-TAKEOVER' ) );
		$this->assertTrue( $other_run->refresh(), 'The other run should still hold the lock' );
	}

	/**
	 * @testdox Should stop before the next row, and leave the new lock alone, when another import takes the lock over mid-batch.
	 */
	public function test_run_stops_mid_batch_when_the_lock_is_taken_over(): void {
		$other_run = new ProductImportLock();
		$row       = 0;
		$take_over = function () use ( $other_run, &$row ): void {
			if ( 2 === ++$row ) {
				$this->age_lock( 11 * MINUTE_IN_SECONDS );
				$this->assertTrue( $other_run->acquire( ProductImportLock::HOLDER_ADMIN ) );
			}
		};
		add_action( 'woocommerce_product_import_before_import', $take_over, 5 );

		try {
			$this->sut->run(
				$this->write_csv( "Type,SKU,Name\nsimple,IMPORT-RUNNER-MID-1,One\nsimple,IMPORT-RUNNER-MID-2,Two\nsimple,IMPORT-RUNNER-MID-3,Three\n" ),
				array( 'mapping' => $this->get_simple_mapping() )
			);
			$this->fail( 'Expected the run to stop once it lost the lock.' );
		} catch ( ImportLockedException $exception ) {
			$this->assertStringContainsString( 'took over', $exception->getMessage() );
		}

		$this->assertGreaterThan( 0, wc_get_product_id_by_sku( 'IMPORT-RUNNER-MID-1' ) );
		$this->assertSame( 0, wc_get_product_id_by_sku( 'IMPORT-RUNNER-MID-2' ) );
		$this->assertSame( 0, wc_get_product_id_by_sku( 'IMPORT-RUNNER-MID-3' ) );
		$this->assertTrue( $other_run->refresh(), 'The other run should still hold the lock' );
	}

	/**
	 * @testdox Should import every row of a file that spans several batches.
	 */
	public function test_run_imports_across_several_batches(): void {
		$batches      = 0;
		$imported_ids = array();

		$results = $this->sut->run(
			$this->write_csv( "Type,SKU,Name\nsimple,IMPORT-RUNNER-BATCH-1,One\nsimple,IMPORT-RUNNER-BATCH-2,Two\nsimple,IMPORT-RUNNER-BATCH-3,Three\n" ),
			array(
				'mapping'    => $this->get_simple_mapping(),
				'batch_size' => 1,
			),
			static function ( int $position, array $batch_results ) use ( &$batches, &$imported_ids ): void {
				unset( $position ); // Avoid parameter not used PHPCS errors.
				++$batches;
				array_push( $imported_ids, ...$batch_results['imported_ids'] );
			}
		);

		$this->assertSame( 3, $results['imported'] );
		$this->assertCount( 3, $imported_ids, 'Each batch should pass its imported IDs to the callback' );
		$this->assertArrayNotHasKey( 'imported_ids', $results, 'The run totals should not keep every ID' );
		$this->assertGreaterThanOrEqual( 3, $batches );
	}

	/**
	 * @testdox Should keep autoloaded options cached after the caches are flushed between batches.
	 */
	public function test_run_keeps_autoloaded_options_cached_between_batches(): void {
		$cached = null;
		$row    = 0;
		$check  = static function () use ( &$cached, &$row ): void {
			if ( 2 === ++$row ) {
				$cached = false !== wp_cache_get( 'alloptions', 'options' );
			}
		};
		add_action( 'woocommerce_product_import_before_import', $check );

		$this->sut->run(
			$this->write_csv( "Type,SKU,Name\nsimple,IMPORT-RUNNER-OPTS-1,One\nsimple,IMPORT-RUNNER-OPTS-2,Two\n" ),
			array(
				'mapping'    => $this->get_simple_mapping(),
				'batch_size' => 1,
			)
		);

		$this->assertTrue( $cached );
	}

	/**
	 * @testdox Should update the term counts of earlier batches before the run ends.
	 */
	public function test_run_updates_term_counts_after_each_batch(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$count = null;
		$row   = 0;
		$check = static function () use ( &$count, &$row ): void {
			if ( 2 === ++$row ) {
				$count = (int) get_term_by( 'name', 'Batch Count Category', 'product_cat' )->count;
			}
		};
		add_action( 'woocommerce_product_import_before_import', $check );

		$this->sut->run(
			$this->write_csv( "Type,SKU,Name,Categories\nsimple,IMPORT-RUNNER-TERMS-1,One,Batch Count Category\nsimple,IMPORT-RUNNER-TERMS-2,Two,\n" ),
			array(
				'mapping'    => array_merge( $this->get_simple_mapping(), array( 'Categories' => 'category_ids' ) ),
				'batch_size' => 1,
			)
		);

		$this->assertSame( 1, $count );
	}

	/**
	 * @testdox Should assign the brands from a Brands column, creating missing brand terms.
	 */
	public function test_run_assigns_brands_from_a_brands_column(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$results = $this->sut->run(
			$this->write_csv( "Type,SKU,Name,Brands\nsimple,IMPORT-RUNNER-BRANDS,Branded,\"Runner Brand, Runner Brand > Runner Sub\"\n" ),
			array( 'mapping' => array_merge( $this->get_simple_mapping(), array( 'Brands' => 'brand_ids' ) ) )
		);

		$this->assertSame( 1, $results['imported'] );

		$brands = wp_get_post_terms( wc_get_product_id_by_sku( 'IMPORT-RUNNER-BRANDS' ), 'product_brand', array( 'fields' => 'names' ) );
		sort( $brands );
		$this->assertSame( array( 'Runner Brand', 'Runner Sub' ), $brands );

		$child = get_term_by( 'name', 'Runner Sub', 'product_brand' );
		$this->assertSame( get_term_by( 'name', 'Runner Brand', 'product_brand' )->term_id, $child->parent );
	}

	/**
	 * @testdox Should parse every column mapped to brands, not only the first.
	 */
	public function test_run_parses_every_column_mapped_to_brands(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$results = $this->sut->run(
			$this->write_csv( "Type,SKU,Name,Brands,More brands\nsimple,IMPORT-RUNNER-TWO-BRANDS,Branded,First Brand,Second Brand\n" ),
			array(
				'mapping' => array_merge(
					$this->get_simple_mapping(),
					array(
						'Brands'      => 'brand_ids',
						'More brands' => 'brand_ids',
					)
				),
			)
		);

		$this->assertSame( 1, $results['imported'] );
		$this->assertSame(
			array( 'Second Brand' ),
			wp_get_post_terms( wc_get_product_id_by_sku( 'IMPORT-RUNNER-TWO-BRANDS' ), 'product_brand', array( 'fields' => 'names' ) )
		);
	}

	/**
	 * @testdox Should accept a GTIN column as the only identifying column.
	 */
	public function test_run_accepts_a_gtin_column_as_the_identifier(): void {
		$results = $this->sut->run(
			$this->write_csv( "Type,GTIN\nsimple,4006381333931\n" ),
			array(
				'mapping' => array(
					'Type' => 'type',
					'GTIN' => 'global_unique_id',
				),
			)
		);

		$this->assertSame( 1, $results['imported'] );
	}

	/**
	 * @testdox Should report row warnings with decoded quotes, without counting them as failures.
	 */
	public function test_run_reports_warnings_without_counting_them_as_failures(): void {
		\WC_Helper_Product::create_simple_product( true, array( 'sku' => 'IMPORT-RUNNER-WARN' ) );

		$results = $this->sut->run(
			$this->write_csv( "Type,SKU,Name,Upsells\nsimple,IMPORT-RUNNER-WARN,Warned,IMPORT-RUNNER-MISSING\n" ),
			array(
				'mapping'         => array_merge( $this->get_simple_mapping(), array( 'Upsells' => 'upsell_ids' ) ),
				'update_existing' => true,
			)
		);

		$this->assertSame( 1, $results['updated'] );
		$this->assertSame( 0, $results['failed'] );
		$this->assertCount( 1, $results['errors'] );
		$this->assertStringContainsString( '"Upsells"', $results['errors'][0]['message'] );
	}

	/**
	 * @testdox Should count row errors without keeping them when collect_errors is false.
	 */
	public function test_run_does_not_keep_errors_when_collect_errors_is_false(): void {
		\WC_Helper_Product::create_simple_product( true, array( 'sku' => 'IMPORT-RUNNER-NO-ERRORS' ) );

		$results = $this->sut->run(
			$this->write_csv( "Type,SKU,Name\nsimple,IMPORT-RUNNER-NO-ERRORS,Existing\n" ),
			array(
				'mapping'        => $this->get_simple_mapping(),
				'collect_errors' => false,
			)
		);

		$this->assertSame( 1, $results['skipped'] );
		$this->assertSame( array(), $results['errors'] );
	}

	/**
	 * @testdox Should delete placeholders left behind by an earlier import once the run finishes.
	 */
	public function test_run_deletes_leftover_placeholders(): void {
		$placeholder_id = $this->create_placeholder();

		$this->sut->run(
			$this->write_csv( "Type,SKU,Name\nsimple,IMPORT-RUNNER-CLEANUP,Cleanup\n" ),
			array( 'mapping' => $this->get_simple_mapping() )
		);

		$this->assertNull( get_post( $placeholder_id ) );
	}

	/**
	 * @testdox Should leave no placeholder-status posts behind after a variation's forward parent SKU reference resolves.
	 */
	public function test_run_leaves_no_placeholders_for_a_forward_parent_reference(): void {
		// The variation's row comes before its parent's row, so the parent is first created
		// as a placeholder that the parent row below must turn into the real product.
		$file = $this->write_csv(
			"Type,SKU,Name,Parent\n" .
			"variation,IMPORT-RUNNER-CHILD,,IMPORT-RUNNER-PARENT\n" .
			"variable,IMPORT-RUNNER-PARENT,Forward Reference Parent,\n"
		);

		$results = $this->sut->run(
			$file,
			array(
				'mapping' => array(
					'Type'   => 'type',
					'SKU'    => 'sku',
					'Name'   => 'name',
					'Parent' => 'parent_id',
				),
			)
		);

		$this->assertSame( array(), $results['errors'], 'Neither row should fail' );

		$parent_id = wc_get_product_id_by_sku( 'IMPORT-RUNNER-PARENT' );
		$child_id  = wc_get_product_id_by_sku( 'IMPORT-RUNNER-CHILD' );

		$this->assertNotSame( 0, $parent_id, 'The parent product should have been created' );
		$this->assertNotSame( 0, $child_id, 'The variation should have been created' );
		$this->assertSame( 'publish', get_post_status( $parent_id ), 'The placeholder parent should have been turned into a published product' );
		$this->assertSame( $parent_id, wp_get_post_parent_id( $child_id ), "The variation's parent should be the resolved parent product" );
		$this->assertSame( 0, ( new ImportPlaceholders() )->count_pending_placeholders(), 'No placeholder products should remain once cleanup has run' );
	}

	/**
	 * @testdox Should finish a run on an empty file instead of looping forever.
	 */
	public function test_run_finishes_on_an_empty_file(): void {
		$results = $this->sut->run( $this->write_csv( '' ), array( 'mapping' => array() ) );

		$this->assertSame( 0, $results['imported'] );
		$this->assertSame( 0, $results['failed'] );
	}

	/**
	 * @testdox Should finish a run on a file of only blank lines.
	 */
	public function test_run_finishes_on_a_blank_line_file(): void {
		$results = $this->sut->run( $this->write_csv( "\n\n\n" ), array( 'mapping' => array() ) );

		$this->assertSame( 0, $results['imported'] );
	}

	/**
	 * @testdox Should report a batch as done when it does not advance past the start position.
	 */
	public function test_run_batch_is_done_for_a_zero_byte_file(): void {
		$batch = $this->sut->run_batch( $this->write_csv( '' ), array( 'mapping' => array() ), 0 );

		$this->assertTrue( $batch['done'] );
		$this->assertSame( 0, $batch['position'] );
	}

	/**
	 * @testdox Should read no headers from a zero-byte file.
	 */
	public function test_read_headers_returns_no_headers_for_a_zero_byte_file(): void {
		$read = $this->sut->read_headers( $this->write_csv( '' ), ',', 'UTF-8' );

		$this->assertSame( array(), $read['headers'] );
	}

	/**
	 * @testdox Should finish a header-only file with nothing imported.
	 */
	public function test_run_finishes_a_header_only_file_with_zero_imported(): void {
		$results = $this->sut->run(
			$this->write_csv( "Type,SKU,Name\n" ),
			array(
				'mapping' => array(
					'Type' => 'type',
					'SKU'  => 'sku',
					'Name' => 'name',
				),
			)
		);

		$this->assertSame( 0, $results['imported'] );
		$this->assertSame( array(), $results['errors'] );
	}

	/**
	 * @testdox Should pass the IDs of imported variations to the batch callback.
	 */
	public function test_run_reports_imported_variation_ids_per_batch(): void {
		$variation_ids = array();

		$file = $this->write_csv(
			"Type,SKU,Name,Parent\n" .
			"variable,IMPORT-RUNNER-VAR-PARENT,Variable Parent,\n" .
			"variation,IMPORT-RUNNER-VAR-CHILD,,IMPORT-RUNNER-VAR-PARENT\n"
		);

		$results = $this->sut->run(
			$file,
			array(
				'mapping' => array(
					'Type'   => 'type',
					'SKU'    => 'sku',
					'Name'   => 'name',
					'Parent' => 'parent_id',
				),
			),
			static function ( int $position, array $batch_results ) use ( &$variation_ids ): void {
				unset( $position ); // Avoid parameter not used PHPCS errors.
				array_push( $variation_ids, ...$batch_results['imported_variation_ids'] );
			}
		);

		$child_id = wc_get_product_id_by_sku( 'IMPORT-RUNNER-VAR-CHILD' );

		$this->assertSame( 1, $results['imported_variations'] );
		$this->assertSame( array( $child_id ), $variation_ids );
	}

	/**
	 * @testdox Should import a CSV whose columns are named from and to.
	 */
	public function test_run_imports_a_csv_with_from_and_to_columns(): void {
		$file = $this->write_csv( "Type,SKU,Name,from,to\nsimple,IMPORT-RUNNER-FROM-TO,From To Product,a,b\n" );

		$results = $this->sut->run(
			$file,
			array(
				'mapping' => array_merge(
					$this->get_simple_mapping(),
					array(
						'from' => 'meta:from',
						'to'   => 'meta:to',
					)
				),
			)
		);

		$this->assertSame( 1, $results['imported'] );
		$this->assertSame( 'a', wc_get_product( wc_get_product_id_by_sku( 'IMPORT-RUNNER-FROM-TO' ) )->get_meta( 'from' ) );
	}

	/**
	 * Get a mapping for the `Type,SKU,Name` CSV columns.
	 *
	 * @return array<string, string>
	 */
	private function get_simple_mapping(): array {
		return array(
			'Type' => 'type',
			'SKU'  => 'sku',
			'Name' => 'name',
		);
	}

	/**
	 * Import one row with the lock aged as given, and report the lock's age right after the importer's own callback runs.
	 *
	 * @param int $lock_age How long ago the lock should appear to have been refreshed, in seconds.
	 *
	 * @return int The lock's age in seconds, as seen while the row is being imported.
	 */
	private function get_lock_age_seen_by_first_row( int $lock_age ): int {
		$hook = 'woocommerce_product_import_before_import';
		$age  = -1;

		$arrange = function () use ( $lock_age ): void {
			$this->age_lock( $lock_age );
		};
		$observe = function () use ( &$age ): void {
			$age = (int) $this->import_lock->get_age();
		};

		add_action( $hook, $arrange, 5 );
		add_action( $hook, $observe, 20 );

		try {
			$this->sut->run( $this->write_csv( "Type,SKU,Name\nsimple,IMPORT-RUNNER-REFRESH,Refreshing\n" ), array( 'mapping' => $this->get_simple_mapping() ) );
		} finally {
			remove_action( $hook, $arrange, 5 );
			remove_action( $hook, $observe, 20 );
		}

		return $age;
	}

	/**
	 * Make the import lock look last refreshed the given number of seconds ago, keeping its holder and token.
	 *
	 * @param int $seconds How long ago the lock should appear to have been refreshed.
	 */
	private function age_lock( int $seconds ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = CONCAT( %d, SUBSTRING( option_value, LOCATE( ':', option_value ) ) ) WHERE option_name = 'wc_product_importing'",
				time() - $seconds
			)
		);
	}

	/**
	 * Create a placeholder product, as an interrupted import would leave behind.
	 *
	 * @return int The placeholder's post ID.
	 */
	private function create_placeholder(): int {
		return (int) wp_insert_post(
			array(
				'post_type'   => 'product',
				'post_status' => 'importing',
				'post_title'  => 'Leftover placeholder',
			)
		);
	}

	/**
	 * Write CSV content to a new temporary file with a `.csv` extension and mark it for clean up.
	 *
	 * @param string $content CSV file content.
	 *
	 * @return string Path to the file.
	 */
	private function write_csv( string $content ): string {
		$temp_file = wp_tempnam( 'wc-product-importer-test' );
		$csv_file  = $temp_file . '.csv';

		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- local test fixture file.
		rename( $temp_file, $csv_file );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- writing a local test fixture file.
		file_put_contents( $csv_file, $content );

		$this->files_to_delete[] = $csv_file;

		return $csv_file;
	}
}
