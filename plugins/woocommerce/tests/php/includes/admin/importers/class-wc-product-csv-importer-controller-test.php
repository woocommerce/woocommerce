<?php

use Automattic\WooCommerce\Internal\Admin\ImportExport\Product\ProductImportLock;

/**
 * Class WC_Product_CSV_Importer_Controller_Test
 *
 * Tests to ensure that the CSV product importer works as expected.
 */
class WC_Product_CSV_Importer_Controller_Test extends WC_Unit_Test_Case {

	/**
	 * A variable product and a variation that references it by CSV ID.
	 */
	private const MARKER_CSV = "ID,Type,SKU,Name,Parent\n4242,variable,marker-parent,Marker parent,\n4243,variation,marker-variation,Marker variation,id:4242\n";

	/**
	 * Lock token the last successful request returned, sent back like the import screen does.
	 *
	 * @var string
	 */
	private $lock_token = '';

	/**
	 * Load up the importer classes since they aren't loaded by default.
	 */
	public function setUp(): void {
		parent::setUp();

		$bootstrap = WC_Unit_Tests_Bootstrap::instance();
		require_once $bootstrap->plugin_dir . '/includes/import/class-wc-product-csv-importer.php';
		require_once $bootstrap->plugin_dir . '/includes/admin/importers/class-wc-product-csv-importer-controller.php';
	}

	/**
	 * @testdox The CSV importer automatically maps the MPN column.
	 */
	public function test_mpn_csv_header_mapping(): void {
		$sut    = new WC_Product_CSV_Importer_Controller();
		$method = new ReflectionMethod( $sut, 'auto_map_columns' );
		$method->setAccessible( true );

		$mapping = $method->invoke( $sut, array( 'ID', 'MPN' ), false );

		$this->assertSame( 'mpn', $mapping['MPN'] );
	}

	/**
	 * Tests that the automatic mapping is case insensitive so that columns can be matched more easily.
	 */
	public function test_that_auto_mapping_is_case_insensitive() {
		// Allow us to call the protected method.
		$class  = new ReflectionClass( WC_Product_CSV_Importer_Controller::class );
		$method = $class->getMethod( 'auto_map_columns' );
		$method->setAccessible( true );

		$controller = new WC_Product_CSV_Importer_Controller();

		// Test a few different casing formats first.
		$columns = $method->invoke( $controller, array( 'Name', 'Type' ) );
		$this->assertEquals(
			array(
				0 => 'name',
				1 => 'type',
			),
			$columns
		);
		$columns = $method->invoke( $controller, array( 'NAME', 'tYpE' ) );
		$this->assertEquals(
			array(
				0 => 'name',
				1 => 'type',
			),
			$columns
		);

		// Make sure that the case sensitivity doesn't squash the meta keys.
		$columns = $method->invoke( $controller, array( 'Meta: _TESTING', 'Meta: _testing' ) );
		$this->assertEquals(
			array(
				0 => 'meta:_TESTING',
				1 => 'meta:_testing',
			),
			$columns
		);
	}

	/**
	 * @testdox Should map exported global unique ID headers in English and translated stores.
	 * @testWith ["en_US", "GTIN, UPC, EAN, or ISBN"]
	 *           ["es_ES", "GTIN, UPC, EAN o ISBN"]
	 *           ["es_ES", "GTIN, UPC, EAN, or ISBN"]
	 *
	 * @param string $locale Store locale.
	 * @param string $header CSV column header.
	 */
	public function test_auto_mapping_global_unique_id( string $locale, string $header ): void {
		wp_set_current_user( 0 );
		add_filter(
			'locale',
			static function () use ( $locale ) {
				return $locale;
			}
		);
		add_filter(
			'gettext_woocommerce',
			static function ( $translation, $text ) use ( $locale ) {
				return 'es_ES' === $locale && 'GTIN, UPC, EAN, or ISBN' === $text ? 'GTIN, UPC, EAN o ISBN' : $translation;
			},
			10,
			2
		);

		$sut = new WC_Product_CSV_Importer_Controller();
		// Mappings are included once, but the test framework restores hooks between datasets.
		add_filter( 'woocommerce_csv_product_import_mapping_default_columns', 'wc_importer_default_english_mappings', 100 );
		$method = new ReflectionMethod( WC_Product_CSV_Importer_Controller::class, 'auto_map_columns' );
		$method->setAccessible( true );

		$this->assertSame( array( 'global_unique_id' ), $method->invoke( $sut, array( $header ) ), 'The exported identifier column should be selected for import.' );
	}

	/**
	 * @testdox Should URL-encode request-derived values in the next step link so special characters like '+' survive the round trip.
	 */
	public function test_get_next_step_link_url_encodes_request_derived_params(): void {
		$file               = '/tmp/+dir with spaces/import.csv';
		$delimiter          = '+';
		$character_encoding = 'UTF-8+custom';

		$_REQUEST['step']               = 'upload';
		$_REQUEST['file']               = $file;
		$_REQUEST['delimiter']          = $delimiter;
		$_REQUEST['character_encoding'] = $character_encoding;

		try {
			$controller = new WC_Product_CSV_Importer_Controller();
			$url        = $controller->get_next_step_link();
		} finally {
			unset( $_REQUEST['step'], $_REQUEST['file'], $_REQUEST['delimiter'], $_REQUEST['character_encoding'] );
		}

		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $params );

		$this->assertSame( $file, $params['file'], 'The file path should survive the query string round trip unchanged' );
		$this->assertSame( $delimiter, $params['delimiter'], 'The delimiter should survive the query string round trip unchanged' );
		$this->assertSame( $character_encoding, $params['character_encoding'], 'The character encoding should survive the query string round trip unchanged' );
	}

	/**
	 * @testdox Import cleanup should delete placeholders through the product deletion lifecycle.
	 */
	public function test_cleanup_after_import_deletes_importing_products_and_related_data(): void {
		global $wpdb;

		$product = new WC_Product_Variable();
		$product->set_name( 'Import cleanup placeholder' );
		$product->set_sku( 'IMPORT-CLEANUP-PARENT' );
		$product->set_status( 'importing' );
		$product->save();

		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $product->get_id() );
		$variation->set_sku( 'IMPORT-CLEANUP-VARIATION' );
		$variation->set_status( 'publish' );
		$variation->save();

		$term_id = self::factory()->term->create(
			array(
				'taxonomy' => 'product_cat',
				'name'     => 'Import cleanup category',
			)
		);
		wp_set_object_terms( $product->get_id(), array( $term_id ), 'product_cat' );

		$product_id   = $product->get_id();
		$variation_id = $variation->get_id();

		$this->assertSame( 1, $this->get_product_lookup_row_count( $product_id ) );
		$this->assertSame( 1, $this->get_product_lookup_row_count( $variation_id ) );

		$this->invoke_cleanup_after_import();

		$this->assertNull( get_post( $product_id ) );
		$this->assertNull( get_post( $variation_id ) );
		$this->assertSame( 0, $this->get_product_lookup_row_count( $product_id ) );
		$this->assertSame( 0, $this->get_product_lookup_row_count( $variation_id ) );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id IN ( %d, %d )", $product_id, $variation_id ) ) );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->term_relationships} WHERE object_id = %d", $product_id ) ) );
		$this->assertSame( 0, wc_get_product_id_by_sku( 'IMPORT-CLEANUP-PARENT' ) );
		$this->assertSame( 0, wc_get_product_id_by_sku( 'IMPORT-CLEANUP-VARIATION' ) );
	}

	/**
	 * @testdox Import cleanup should delete importing variations whose parent remains.
	 */
	public function test_cleanup_after_import_deletes_remaining_importing_variations(): void {
		$parent = WC_Helper_Product::create_simple_product();

		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$variation->set_sku( 'IMPORT-CLEANUP-REMAINING-VARIATION' );
		$variation->set_status( 'importing' );
		$variation->save();

		$parent_id    = $parent->get_id();
		$variation_id = $variation->get_id();

		$this->invoke_cleanup_after_import();

		$this->assertNotNull( get_post( $parent_id ) );
		$this->assertNull( get_post( $variation_id ) );
		$this->assertSame( 0, $this->get_product_lookup_row_count( $variation_id ) );
	}

	/**
	 * @testdox Import cleanup should preserve a placeholder another process completed after candidate selection.
	 */
	public function test_cleanup_after_import_rechecks_placeholder_status_before_deletion(): void {
		$post_ids                  = array(
			wp_insert_post(
				array(
					'post_type'   => 'product',
					'post_status' => 'importing',
					'post_title'  => 'First import cleanup placeholder',
				)
			),
			wp_insert_post(
				array(
					'post_type'   => 'product',
					'post_status' => 'importing',
					'post_title'  => 'Second import cleanup placeholder',
				)
			),
		);
		$completed_id              = 0;
		$complete_next_placeholder = static function ( $deleted_post_id ) use ( $post_ids, &$completed_id ): void {
			if ( ! in_array( $deleted_post_id, $post_ids, true ) || $completed_id ) {
				return;
			}

			$completed_id = current( array_diff( $post_ids, array( $deleted_post_id ) ) );

			// Suspending invalidation leaves this process holding the stale placeholder, the way a
			// concurrent request completing the placeholder would.
			wp_suspend_cache_invalidation( true );

			try {
				wp_update_post(
					array(
						'ID'          => $completed_id,
						'post_status' => 'publish',
					)
				);
			} finally {
				wp_suspend_cache_invalidation( false );
			}
		};
		add_action( 'delete_post', $complete_next_placeholder, 1 );

		try {
			$this->invoke_cleanup_after_import();
		} finally {
			remove_action( 'delete_post', $complete_next_placeholder, 1 );
		}

		$this->assertNotSame( 0, $completed_id );
		$this->assertNotNull( get_post( $completed_id ) );
		$this->assertSame( 'publish', get_post_status( $completed_id ) );
	}

	/**
	 * @testdox Import cleanup should leave unrelated orphaned data for explicit repair tools.
	 */
	public function test_cleanup_after_import_preserves_unrelated_orphans(): void {
		global $wpdb;

		$missing_post_id = 999999999;
		$variation_id    = wp_insert_post(
			array(
				'post_type'   => 'product_variation',
				'post_status' => 'publish',
				'post_parent' => $missing_post_id,
				'post_title'  => 'Unrelated orphan variation',
			)
		);
		add_post_meta( $variation_id, '_unrelated_orphan_marker', 'preserve' );

		$term_id          = self::factory()->term->create(
			array(
				'taxonomy' => 'product_cat',
				'name'     => 'Unrelated orphan category',
			)
		);
		$term             = get_term( $term_id, 'product_cat' );
		$term_taxonomy_id = $term instanceof WP_Term ? $term->term_taxonomy_id : 0;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- The test deliberately creates orphaned rows that WordPress APIs do not support.
		$wpdb->insert(
			$wpdb->postmeta,
			array(
				'post_id'    => $missing_post_id,
				'meta_key'   => '_unrelated_missing_post_marker',
				'meta_value' => 'preserve',
			)
		);
		$wpdb->insert(
			$wpdb->term_relationships,
			array(
				'object_id'        => $missing_post_id,
				'term_taxonomy_id' => $term_taxonomy_id,
				'term_order'       => 0,
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value

		$this->invoke_cleanup_after_import();

		$this->assertNotNull( get_post( $variation_id ) );
		$this->assertSame( 'preserve', get_post_meta( $variation_id, '_unrelated_orphan_marker', true ) );
		$this->assertSame( 1, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d", $missing_post_id ) ) );
		$this->assertSame( 1, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->term_relationships} WHERE object_id = %d", $missing_post_id ) ) );
	}

	/**
	 * @testdox Import cleanup should clear original ID markers without deleting completed products.
	 */
	public function test_cleanup_after_import_clears_original_id_without_deleting_completed_product(): void {
		global $wpdb;

		$product    = WC_Helper_Product::create_simple_product();
		$product_id = $product->get_id();
		add_post_meta( $product_id, '_original_id', '12345' );

		$this->assertSame( 1, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_original_id'", $product_id ) ) );

		$this->invoke_cleanup_after_import();

		$this->assertNotNull( get_post( $product_id ) );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_original_id'", $product_id ) ) );
	}

	/**
	 * @testdox Import cleanup should delete more placeholders than fit in a single batch.
	 */
	public function test_cleanup_after_import_deletes_more_placeholders_than_one_batch(): void {
		$post_ids = array();

		for ( $index = 0; $index < 101; $index++ ) {
			$post_ids[] = wp_insert_post(
				array(
					'post_type'   => 'product',
					'post_status' => 'importing',
					'post_title'  => 'Import cleanup batch placeholder ' . $index,
				)
			);
		}

		$this->invoke_cleanup_after_import();

		foreach ( $post_ids as $post_id ) {
			$this->assertNull( get_post( $post_id ) );
		}
	}

	/**
	 * @testdox A new import run should release a claim an earlier cleanup did not live to finish.
	 */
	public function test_release_stranded_cleanup_claims_restores_the_placeholder_status(): void {
		$stranded_id  = wp_insert_post(
			array(
				'post_type'   => 'product',
				'post_status' => 'importing-cleanup',
				'post_title'  => 'Import cleanup stranded placeholder',
			)
		);
		$unrelated_id = wp_insert_post(
			array(
				'post_type'   => 'product',
				'post_status' => 'publish',
				'post_title'  => 'Unrelated published product',
			)
		);

		( new \Automattic\WooCommerce\Internal\Admin\ImportExport\Product\ImportPlaceholders() )->release_stranded_cleanup_claims();

		// The importer only treats the placeholder status as absent, so the row has to read that way again.
		$this->assertSame( 'importing', get_post_status( $stranded_id ) );
		$this->assertSame( 'publish', get_post_status( $unrelated_id ) );
	}

	/**
	 * @testdox Import cleanup should keep a placeholder it cannot delete.
	 */
	public function test_cleanup_after_import_keeps_a_placeholder_it_cannot_delete(): void {
		$post_id = wp_insert_post(
			array(
				'post_type'   => 'product',
				'post_status' => 'importing',
				'post_title'  => 'Import cleanup undeletable placeholder',
			)
		);

		$block_deletion = static function () {
			return false;
		};

		add_filter( 'pre_delete_post', $block_deletion );

		try {
			$this->invoke_cleanup_after_import();
		} finally {
			remove_filter( 'pre_delete_post', $block_deletion );
		}

		$this->assertNotNull( get_post( $post_id ) );
		$this->assertSame( 'importing', get_post_status( $post_id ) );
	}

	/**
	 * @testdox Import cleanup should return a resume cursor once its time budget is spent.
	 */
	public function test_cleanup_after_import_returns_a_resume_cursor_when_time_is_exceeded(): void {
		$post_ids = array();

		for ( $index = 0; $index < 3; $index++ ) {
			$post_ids[] = wp_insert_post(
				array(
					'post_type'   => 'product',
					'post_status' => 'importing',
					'post_title'  => 'Import cleanup resumable placeholder ' . $index,
				)
			);
		}

		$spend_budget = static function () {
			return 0;
		};

		add_filter( 'woocommerce_product_importer_default_time_limit', $spend_budget );

		try {
			// A spent budget stops after the first placeholder and reports where to resume.
			$cursor = $this->invoke_cleanup_after_import();

			$this->assertSame( $post_ids[0], $cursor );
			$this->assertNull( get_post( $post_ids[0] ) );
			$this->assertNotNull( get_post( $post_ids[1] ) );

			$cursor = $this->invoke_cleanup_after_import( $cursor );

			$this->assertSame( $post_ids[1], $cursor );
			$this->assertNull( get_post( $post_ids[1] ) );

			$this->assertSame( $post_ids[2], $this->invoke_cleanup_after_import( $cursor ) );
			$this->assertNull( $this->invoke_cleanup_after_import( $post_ids[2] ) );
		} finally {
			remove_filter( 'woocommerce_product_importer_default_time_limit', $spend_budget );
		}

		foreach ( $post_ids as $post_id ) {
			$this->assertNull( get_post( $post_id ) );
		}
	}

	/**
	 * @testdox Import cleanup should keep a placeholder a filter only claims to have deleted.
	 */
	public function test_cleanup_after_import_keeps_a_placeholder_a_filter_claims_to_have_deleted(): void {
		$post_id = wp_insert_post(
			array(
				'post_type'   => 'product',
				'post_status' => 'importing',
				'post_title'  => 'Import cleanup falsely deleted placeholder',
			)
		);

		// wp_delete_post() returns whatever this filter returns, so a post here reads as a deletion.
		$report_deleted = static function ( $check, $post ) {
			return $post;
		};

		add_filter( 'pre_delete_post', $report_deleted, 10, 2 );

		try {
			$this->assertNull( $this->invoke_cleanup_after_import() );
		} finally {
			remove_filter( 'pre_delete_post', $report_deleted, 10 );
		}

		$this->assertNotNull( get_post( $post_id ) );
		$this->assertSame( 'importing', get_post_status( $post_id ) );
	}

	/**
	 * @testdox Import cleanup should delete placeholders queued behind one it cannot delete.
	 */
	public function test_cleanup_after_import_continues_past_a_placeholder_it_cannot_delete(): void {
		$blocked_id = wp_insert_post(
			array(
				'post_type'   => 'product',
				'post_status' => 'importing',
				'post_title'  => 'Import cleanup blocked placeholder',
			)
		);
		$queued_id  = wp_insert_post(
			array(
				'post_type'   => 'product',
				'post_status' => 'importing',
				'post_title'  => 'Import cleanup queued placeholder',
			)
		);

		$block_first = static function ( $check, $post ) use ( $blocked_id ) {
			return $post->ID === $blocked_id ? false : $check;
		};

		add_filter( 'pre_delete_post', $block_first, 10, 2 );

		try {
			$this->invoke_cleanup_after_import();
		} finally {
			remove_filter( 'pre_delete_post', $block_first, 10 );
		}

		$this->assertNotNull( get_post( $blocked_id ) );
		$this->assertNull( get_post( $queued_id ) );
	}

	/**
	 * @testdox The last import batch should clear mapping markers before handing over to cleanup.
	 */
	public function test_last_import_batch_clears_markers_before_cleanup(): void {
		global $wpdb;

		$response     = $this->dispatch_import_request( '0' );
		$parent_id    = wc_get_product_id_by_sku( 'marker-parent' );
		$variation_id = wc_get_product_id_by_sku( 'marker-variation' );

		$this->assertSame( 'cleanup:0', $response['data']['position'] );
		$this->assertSame( 1, $response['data']['imported'] );
		$this->assertSame( 1, $response['data']['imported_variations'] );
		$this->assertSame( $parent_id, wp_get_post_parent_id( $variation_id ) );
		$this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_original_id'" ) );
	}

	/**
	 * @testdox A cleanup request should delete placeholders and finish the import.
	 */
	public function test_cleanup_request_deletes_placeholders_and_finishes(): void {
		$placeholder = new WC_Product_Simple();
		$placeholder->set_status( 'importing' );
		$placeholder->save();

		$import_lock = wc_get_container()->get( ProductImportLock::class );
		$import_lock->acquire( ProductImportLock::HOLDER_ADMIN );
		$this->lock_token = (string) $import_lock->get_token();

		$response = $this->dispatch_import_request( 'cleanup:0' );

		$this->assertSame( 'done', $response['data']['position'] );
		$this->assertArrayHasKey( 'url', $response['data'] );
		$this->assertNull( get_post( $placeholder->get_id() ) );
	}

	/**
	 * @testdox A resumed request should leave the markers of the run in progress alone.
	 */
	public function test_resumed_request_keeps_the_markers_of_the_run_in_progress(): void {
		add_filter( 'woocommerce_product_import_batch_size', array( $this, 'return_one' ) );

		$response = $this->dispatch_import_request( '0' );

		// A batch size of one leaves the second row for a resumed request.
		$this->assertIsNumeric( $response['data']['position'] );

		$parent_id = wc_get_product_id_by_sku( 'marker-parent' );
		$this->assertSame( 1, $response['data']['imported'] );
		$this->assertSame( '4242', get_post_meta( $parent_id, '_original_id', true ) );

		$response     = $this->dispatch_import_request( (string) $response['data']['position'] );
		$variation_id = wc_get_product_id_by_sku( 'marker-variation' );

		$this->assertSame( 1, $response['data']['imported_variations'] );
		$this->assertSame( $parent_id, wp_get_post_parent_id( $variation_id ) );
	}

	/**
	 * @testdox The import summary names image alt text warnings instead of calling every warning a skipped linked field.
	 */
	public function test_import_summary_names_image_alt_text_warnings(): void {
		$warning = new WP_Error( 'woocommerce_product_importer_image_alt_text_replaced', 'Replaced the alt text of image front.jpg.' );
		$warning->add_data(
			array(
				'row'      => 'Shirt, SKU ALT-1',
				'severity' => 'warning',
			)
		);

		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->assertIsInt( $user_id );
		wp_set_current_user( $user_id );
		update_user_option( $user_id, 'product_import_error_log', array( $warning ) );

		$sut                  = new WC_Product_CSV_Importer_Controller();
		$done                 = new ReflectionMethod( $sut, 'done' );
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'woocommerce-csv-importer' );
		$done->setAccessible( true );
		ob_start();
		try {
			$done->invoke( $sut );
		} finally {
			$html = (string) ob_get_clean();
			unset( $_REQUEST['_wpnonce'] );
		}

		$this->assertStringContainsString( 'Some image alt text was replaced', $html );
		$this->assertStringNotContainsString( 'Some linked product fields were skipped', $html, 'An alt text warning is not about linked products.' );
		$this->assertStringContainsString( 'Replaced the alt text of image front.jpg.', $html, 'The log should list the warning.' );
	}

	/**
	 * @testdox The import log shows warnings from earlier batches without counting the rows as skipped.
	 */
	public function test_import_log_shows_warnings_for_updated_products(): void {
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->assertIsInt( $user_id );
		wp_set_current_user( $user_id );

		$first  = WC_Helper_Product::create_simple_product();
		$second = WC_Helper_Product::create_simple_product();
		$csv    = "ID,Name,Upsells\n{$first->get_id()},First update,missing-upsell\n{$second->get_id()},Second update,\n";

		add_filter( 'woocommerce_product_import_batch_size', array( $this, 'return_one' ) );
		$response = $this->dispatch_import_request( '0', $csv, true );
		$this->assertSame( 1, $response['data']['updated'] );
		$this->assertSame( 0, $response['data']['skipped'] );

		$response = $this->dispatch_import_request( (string) $response['data']['position'], $csv, true );
		$this->assertSame( 'cleanup:0', $response['data']['position'] );
		$this->assertSame( 1, $response['data']['updated'] );
		$this->assertSame( 0, $response['data']['skipped'] );

		$sut                  = new WC_Product_CSV_Importer_Controller();
		$done                 = new ReflectionMethod( $sut, 'done' );
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'woocommerce-csv-importer' );
		$done->setAccessible( true );
		ob_start();
		try {
			$done->invoke( $sut );
		} finally {
			$html = (string) ob_get_clean();
			unset( $_REQUEST['_wpnonce'] );
		}

		$this->assertStringContainsString( 'Some linked product fields were skipped', $html );
		$this->assertStringContainsString( 'View import log', $html );
		$this->assertStringContainsString( 'First update, ID ' . $first->get_id(), $html );
		$this->assertStringContainsString( 'missing-upsell', $html );
	}

	/**
	 * @testdox Retrying an abandoned run with the same CSV should skip rows without a SKU that the abandoned run imported.
	 */
	public function test_retrying_an_abandoned_run_does_not_duplicate_rows_without_a_sku(): void {
		$csv = "ID,Type,SKU,Name,Parent\n5001,simple,,Retry first,\n5002,simple,,Retry second,\n";

		add_filter( 'woocommerce_product_import_batch_size', array( $this, 'return_one' ) );

		try {
			$response = $this->dispatch_import_request( '0', $csv );
		} finally {
			remove_filter( 'woocommerce_product_import_batch_size', array( $this, 'return_one' ) );
		}

		// The run is abandoned here, before the second row and the cleanup requests.
		$this->assertIsNumeric( $response['data']['position'] );
		$this->assertSame( 1, $response['data']['imported'] );

		$this->age_import_lock( 2 * MINUTE_IN_SECONDS + 1 );

		$response = $this->dispatch_import_request( '0', $csv );

		$first_products = wc_get_products(
			array(
				'name'   => 'Retry first',
				'return' => 'ids',
			)
		);

		$this->assertSame( 1, $response['data']['skipped'], 'The row the abandoned run imported should be skipped.' );
		$this->assertSame( 1, $response['data']['imported'], 'Only the row the abandoned run did not reach should be imported.' );
		$this->assertCount( 1, $first_products, 'The retry should not duplicate the product.' );
	}

	/**
	 * @testdox The first import batch should take the import lock and keep it until cleanup hands over.
	 */
	public function test_first_batch_takes_the_import_lock(): void {
		$this->dispatch_import_request( '0' );

		$this->assertNotNull( wc_get_container()->get( ProductImportLock::class )->get_age() );
	}

	/**
	 * @testdox An admin import should not start while a CLI import holds the lock, and should say how long until it can take the lock over, rounded up.
	 * @testWith [180, "7 minutes"]
	 *           [250, "6 minutes"]
	 *           [570, "1 minute"]
	 *
	 * @param int    $age  How long ago the CLI lock was last refreshed.
	 * @param string $wait The wait the message should state.
	 */
	public function test_first_batch_is_refused_while_a_cli_import_holds_the_lock( int $age, string $wait ): void {
		$this->assertTrue( wc_get_container()->get( ProductImportLock::class )->acquire( ProductImportLock::HOLDER_CLI ) );
		$this->age_import_lock( $age );

		$response = $this->send_import_request( '0' );

		$this->assertFalse( $response['success'] );
		$this->assertSame(
			"Another product import is running. Wait for it to finish, or if it has stopped, try again in {$wait}.",
			$response['data']['message']
		);
		$this->assertSame( 0, wc_get_product_id_by_sku( 'marker-parent' ) );
		$this->assertNotNull( wc_get_container()->get( ProductImportLock::class )->get_age() );
	}

	/**
	 * @testdox A first batch that fails should release the lock it took, so the merchant can retry straight away.
	 */
	public function test_failed_first_batch_releases_the_import_lock(): void {
		$fail_batch = static function (): void {
			throw new \Exception( 'Batch failed' );
		};
		add_action( 'woocommerce_product_import_before_import', $fail_batch );

		try {
			$response = $this->send_import_request( '0' );
		} finally {
			remove_action( 'woocommerce_product_import_before_import', $fail_batch );
		}

		$this->assertFalse( $response['success'] );
		$this->assertSame( 'Batch failed', $response['data']['message'] );
		$this->assertNull( wc_get_container()->get( ProductImportLock::class )->get_age() );
	}

	/**
	 * @testdox A refused import should report its message as plain text, because the import screen does not decode HTML entities.
	 */
	public function test_refused_batch_reports_a_plain_text_message(): void {
		$this->assertTrue( wc_get_container()->get( ProductImportLock::class )->acquire( ProductImportLock::HOLDER_CLI ) );

		$translate = static function ( $translation, $text ) {
			return 0 === strpos( $text, 'Another product import' ) ? "Can't start" : $translation;
		};
		add_filter( 'ngettext', $translate, 10, 2 );

		try {
			$response = $this->send_import_request( '0' );
		} finally {
			remove_filter( 'ngettext', $translate, 10 );
		}

		$this->assertSame( "Can't start", $response['data']['message'] );
	}

	/**
	 * @testdox An admin import should not start while another admin import holds the lock, so two runs cannot overlap.
	 */
	public function test_first_batch_is_refused_while_an_admin_import_holds_the_lock(): void {
		$this->assertTrue( wc_get_container()->get( ProductImportLock::class )->acquire( ProductImportLock::HOLDER_ADMIN ) );

		$response = $this->send_import_request( '0' );

		$this->assertFalse( $response['success'] );
		$this->assertSame( 0, wc_get_product_id_by_sku( 'marker-parent' ) );
	}

	/**
	 * @testdox An admin import should start over an abandoned admin import's lock after 2 minutes, so a merchant can retry after closing the tab.
	 */
	public function test_first_batch_takes_over_an_abandoned_admin_lock(): void {
		$this->assertTrue( wc_get_container()->get( ProductImportLock::class )->acquire( ProductImportLock::HOLDER_ADMIN ) );
		$this->age_import_lock( 2 * MINUTE_IN_SECONDS + 1 );

		$this->dispatch_import_request( '0' );

		$this->assertNotSame( 0, wc_get_product_id_by_sku( 'marker-parent' ) );
	}

	/**
	 * @testdox An admin import should take over a stale CLI lock.
	 */
	public function test_first_batch_takes_over_a_stale_cli_lock(): void {
		$import_lock = wc_get_container()->get( ProductImportLock::class );
		$this->assertTrue( $import_lock->acquire( ProductImportLock::HOLDER_CLI ) );
		$this->age_import_lock( 11 * MINUTE_IN_SECONDS );

		$this->dispatch_import_request( '0' );

		$this->assertLessThan( MINUTE_IN_SECONDS, $import_lock->get_age() );
	}

	/**
	 * @testdox A batch should refresh the import lock between rows, so a slow batch is not seen as abandoned.
	 */
	public function test_batch_refreshes_the_import_lock_between_rows(): void {
		$age_lock = function (): void {
			$this->age_import_lock( 2 * MINUTE_IN_SECONDS );
		};
		add_action( 'woocommerce_product_import_before_import', $age_lock, 5 );

		try {
			$this->dispatch_import_request( '0' );
		} finally {
			remove_action( 'woocommerce_product_import_before_import', $age_lock, 5 );
		}

		$this->assertLessThan( MINUTE_IN_SECONDS, wc_get_container()->get( ProductImportLock::class )->get_age() );
		$this->assertFalse( has_action( 'woocommerce_product_import_before_import' ) );
	}

	/**
	 * @testdox A resumed batch should refresh the import lock so a long import is not seen as stale.
	 */
	public function test_resumed_batch_refreshes_the_import_lock(): void {
		add_filter( 'woocommerce_product_import_batch_size', array( $this, 'return_one' ) );

		try {
			$response = $this->dispatch_import_request( '0' );
			$this->age_import_lock( 5 * MINUTE_IN_SECONDS );

			$this->dispatch_import_request( (string) $response['data']['position'] );

			$this->assertLessThan( MINUTE_IN_SECONDS, wc_get_container()->get( ProductImportLock::class )->get_age() );
		} finally {
			remove_filter( 'woocommerce_product_import_batch_size', array( $this, 'return_one' ) );
		}
	}

	/**
	 * @testdox The final cleanup request should release the import lock.
	 */
	public function test_final_cleanup_request_releases_the_import_lock(): void {
		$response = $this->dispatch_import_request( '0' );

		$response = $this->dispatch_import_request( $response['data']['position'] );

		$this->assertSame( 'done', $response['data']['position'] );
		$this->assertNull( wc_get_container()->get( ProductImportLock::class )->get_age() );
	}

	/**
	 * @testdox A later batch should stop, and leave the lock alone, once another import has taken the lock over.
	 */
	public function test_resumed_batch_stops_after_another_import_takes_over(): void {
		add_filter( 'woocommerce_product_import_batch_size', array( $this, 'return_one' ) );

		try {
			$response = $this->dispatch_import_request( '0' );
			$this->age_import_lock( 2 * MINUTE_IN_SECONDS + 1 );

			$other_run = new ProductImportLock();
			$this->assertTrue( $other_run->acquire( ProductImportLock::HOLDER_ADMIN ) );

			$response = $this->send_import_request( (string) $response['data']['position'] );
		} finally {
			remove_filter( 'woocommerce_product_import_batch_size', array( $this, 'return_one' ) );
		}

		$this->assertFalse( $response['success'] );
		$this->assertStringContainsString( 'another product import took over', $response['data']['message'] );
		$this->assertSame( 0, wc_get_product_id_by_sku( 'marker-variation' ) );
		$this->assertTrue( $other_run->refresh(), 'The other run should still hold the lock' );
	}

	/**
	 * @testdox A cleanup request from a run that lost the lock should neither delete placeholders nor release the other run's lock.
	 */
	public function test_cleanup_request_stops_after_another_import_takes_over(): void {
		$placeholder = new WC_Product_Simple();
		$placeholder->set_status( 'importing' );
		$placeholder->save();

		$other_run = new ProductImportLock();
		$this->assertTrue( $other_run->acquire( ProductImportLock::HOLDER_CLI ) );
		$this->lock_token = 'a-run-that-lost-the-lock';

		$response = $this->send_import_request( 'cleanup:0' );

		$this->assertFalse( $response['success'] );
		$this->assertNotNull( get_post( $placeholder->get_id() ) );
		$this->assertTrue( $other_run->refresh(), 'The other run should still hold the lock' );
	}

	/**
	 * @testdox A later batch that fails should release the run's lock, so the merchant can retry straight away.
	 */
	public function test_failed_later_batch_releases_the_import_lock(): void {
		$fail_batch = static function (): void {
			throw new \Exception( 'Batch failed' );
		};
		add_filter( 'woocommerce_product_import_batch_size', array( $this, 'return_one' ) );

		try {
			$response = $this->dispatch_import_request( '0' );
			add_action( 'woocommerce_product_import_before_import', $fail_batch );
			$response = $this->send_import_request( (string) $response['data']['position'] );
		} finally {
			remove_action( 'woocommerce_product_import_before_import', $fail_batch );
			remove_filter( 'woocommerce_product_import_batch_size', array( $this, 'return_one' ) );
		}

		$this->assertFalse( $response['success'] );
		$this->assertSame( 'Batch failed', $response['data']['message'] );
		$this->assertNull( wc_get_container()->get( ProductImportLock::class )->get_age() );
	}

	/**
	 * @testdox A batch should stop before its next row once the run's lock is taken over or deleted mid-batch.
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $take_over Whether another run takes the lock over, rather than the lock being deleted.
	 */
	public function test_batch_stops_when_the_lock_is_lost_mid_batch( bool $take_over ): void {
		global $wpdb;

		$rows      = 0;
		$new_value = time() . ':admin:another-run';
		$lose_lock = static function () use ( &$rows, $take_over, $new_value, $wpdb ): void {
			if ( 2 !== ++$rows ) {
				return;
			}

			if ( $take_over ) {
				$wpdb->update( $wpdb->options, array( 'option_value' => $new_value ), array( 'option_name' => 'wc_product_importing' ) );
			} else {
				$wpdb->delete( $wpdb->options, array( 'option_name' => 'wc_product_importing' ) );
			}
		};
		add_action( 'woocommerce_product_import_before_import', $lose_lock, 5 );

		try {
			$response = $this->send_import_request( '0' );
		} finally {
			remove_action( 'woocommerce_product_import_before_import', $lose_lock, 5 );
		}

		$this->assertFalse( $response['success'] );
		$this->assertStringContainsString( 'another product import took over', $response['data']['message'] );
		$this->assertSame( 'publish', get_post_status( wc_get_product_id_by_sku( 'marker-parent' ) ) );
		$this->assertSame( 'importing', get_post_status( wc_get_product_id_by_sku( 'marker-variation' ) ), 'The row after the lock was lost should not be imported' );
		$this->assertSame( $take_over ? $new_value : null, $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'wc_product_importing'" ) );
	}

	/**
	 * @testdox A first batch that hits a PHP error should still release the lock it took.
	 */
	public function test_first_batch_error_releases_the_import_lock(): void {
		$fail_batch = static function (): void {
			throw new Error( 'Batch crashed' );
		};
		add_action( 'woocommerce_product_import_before_import', $fail_batch );

		try {
			$this->send_import_request( '0' );
			$this->fail( 'The error should reach the caller' );
		} catch ( Error $e ) {
			$this->assertSame( 'Batch crashed', $e->getMessage() );
		} finally {
			remove_action( 'woocommerce_product_import_before_import', $fail_batch );
		}

		$this->assertNull( wc_get_container()->get( ProductImportLock::class )->get_age() );
	}

	/**
	 * Rewrite the import lock so it looks like it was last refreshed in the past, keeping its holder and token.
	 *
	 * @param int $seconds How long ago the lock should appear to have been refreshed.
	 */
	private function age_import_lock( int $seconds ): void {
		global $wpdb;

		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = CONCAT( %d, SUBSTRING( option_value, LOCATE( ':', option_value ) ) ) WHERE option_name = 'wc_product_importing'",
				time() - $seconds
			)
		);
	}

	/**
	 * Filter callback that shrinks the import batch to a single row.
	 *
	 * @return int
	 */
	public function return_one(): int {
		return 1;
	}

	/**
	 * Run one import request that must succeed and return the decoded response.
	 *
	 * @param string $position        Import position to request.
	 * @param string $csv             CSV contents to import.
	 * @param bool   $update_existing Whether to update existing products.
	 * @return array
	 */
	private function dispatch_import_request( string $position, string $csv = self::MARKER_CSV, bool $update_existing = false ): array {
		$decoded = $this->send_import_request( $position, $csv, $update_existing );

		$this->assertTrue( $decoded['success'], (string) wp_json_encode( $decoded ) );
		$this->assertSame( 0, $decoded['data']['failed'], (string) wp_json_encode( $decoded ) );

		return $decoded;
	}

	/**
	 * Run one import request against the test CSV and return the decoded response.
	 *
	 * The AJAX wp_die() handler throws an Error because dispatch_ajax() catches Exception.
	 *
	 * @param string $position        Import position to request.
	 * @param string $csv             CSV contents to import.
	 * @param bool   $update_existing Whether to update existing products.
	 * @return array
	 */
	private function send_import_request( string $position, string $csv = self::MARKER_CSV, bool $update_existing = false ): array {
		// A fresh lock instance per request, like a real AJAX request, so the run must resume from $_POST['lock'].
		wc_get_container()->reset_all_resolved();

		$nonce = wp_create_nonce( 'wc-product-import' );
		$file  = $this->write_import_csv( $csv );

		$_REQUEST['security']     = $nonce;
		$_POST['security']        = $nonce;
		$_POST['file']            = $file;
		$_POST['position']        = $position;
		$_POST['update_existing'] = $update_existing;
		$_POST['lock']            = $this->lock_token;
		$_POST['mapping']         = array(
			'from' => array( 'ID', 'Type', 'SKU', 'Name', 'Parent', 'Upsells' ),
			'to'   => array( 'id', 'type', 'sku', 'name', 'parent_id', 'upsell_ids' ),
		);

		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', array( $this, 'get_throwing_die_handler' ) );

		ob_start();

		try {
			WC_Product_CSV_Importer_Controller::dispatch_ajax();
		} catch ( Error $e ) {
			if ( 'wp_die' !== $e->getMessage() ) {
				throw $e;
			}
		} finally {
			$response = (string) ob_get_clean();

			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_filter( 'wp_die_ajax_handler', array( $this, 'get_throwing_die_handler' ) );

			wp_delete_file( $file );
			unset( $_POST['file'], $_POST['position'], $_POST['mapping'], $_POST['security'], $_POST['update_existing'], $_POST['lock'], $_REQUEST['security'] );
		}

		$decoded = json_decode( $response, true );
		$this->assertIsArray( $decoded, $response );

		if ( ! empty( $decoded['data']['lock'] ) ) {
			$this->lock_token = $decoded['data']['lock'];
		}

		return $decoded;
	}

	/**
	 * Filter callback returning a wp_die() handler that throws instead of exiting.
	 *
	 * @return callable
	 */
	public function get_throwing_die_handler(): callable {
		return function () {
			throw new Error( 'wp_die' );
		};
	}

	/**
	 * Write the test CSV to the uploads directory, the only place the importer accepts a file from.
	 *
	 * @param string $csv CSV contents to write.
	 * @return string
	 */
	private function write_import_csv( string $csv ): string {
		$uploads = wp_upload_dir();
		$path    = trailingslashit( $uploads['basedir'] ) . 'wc-product-import-marker-test.csv';

		file_put_contents( $path, $csv ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Writing a fixture for this test.

		return $path;
	}

	/**
	 * Invoke the import cleanup routine.
	 *
	 * @param int $cursor Highest placeholder ID earlier cleanup requests have examined.
	 * @return int|null ID to resume from, or null once no placeholders are left.
	 */
	private function invoke_cleanup_after_import( int $cursor = 0 ): ?int {
		return ( new \Automattic\WooCommerce\Internal\Admin\ImportExport\Product\ImportPlaceholders() )->cleanup_after_import( $cursor );
	}

	/**
	 * Get the number of product lookup rows for a product.
	 *
	 * @param int $product_id Product ID.
	 * @return int
	 */
	private function get_product_lookup_row_count( int $product_id ): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->wc_product_meta_lookup} WHERE product_id = %d", $product_id ) );
	}

	/**
	 * @testdox Customs CSV headers map to product properties regardless of case.
	 */
	public function test_customs_headers_are_mapped(): void {
		$method = new ReflectionMethod( WC_Product_CSV_Importer_Controller::class, 'auto_map_columns' );
		$method->setAccessible( true );
		$sut = new WC_Product_CSV_Importer_Controller();

		$expected = array( 'customs_commodity_code', 'customs_country_of_origin', 'customs_description' );

		$this->assertSame(
			$expected,
			$method->invoke( $sut, array( 'Commodity code (HS code)', 'COUNTRY OF ORIGIN', 'Customs description' ) ),
			'Exported customs labels should map to the customs setters.'
		);
		$this->assertSame(
			$expected,
			$method->invoke( $sut, array( 'CUSTOMS_COMMODITY_CODE', 'Customs_Country_Of_Origin', 'customs_description' ) ),
			'Canonical customs headers should map to the customs setters.'
		);

		// The controller has loaded the mappings; an empty list skips the en_US early return.
		$english = wc_importer_default_english_mappings( array() );
		foreach ( array( 'Commodity code (HS code)', 'Country of origin', 'Customs description' ) as $index => $label ) {
			$this->assertSame( $expected[ $index ], $english[ $label ] ?? null, "Translated stores should still map the English {$label} header." );
		}
	}

	/**
	 * @testdox Customs fields are available in the CSV mapping selector.
	 */
	public function test_customs_fields_are_mapping_options(): void {
		$method = new ReflectionMethod( WC_Product_CSV_Importer_Controller::class, 'get_mapping_options' );
		$method->setAccessible( true );
		$options = $method->invoke( new WC_Product_CSV_Importer_Controller() );

		foreach ( array( 'customs_commodity_code', 'customs_country_of_origin', 'customs_description' ) as $property ) {
			$this->assertArrayHasKey( $property, $options, 'Merchants should be able to map each customs field manually.' );
		}
		$this->assertSame( 'Commodity code (HS code)', $options['customs_commodity_code'], 'The commodity code option should match the export label.' );
	}

	/**
	 * Path to the sample CSV used by the server-path tests.
	 *
	 * @return string
	 */
	private function sample_csv(): string {
		return WC_Unit_Tests_Bootstrap::instance()->plugin_dir . '/tests/php/includes/importer/sample.csv';
	}

	/**
	 * Test importing a file located in the uploads directory by entering a path
	 * relative to the uploads directory (e.g. on hosts where wp-content lives
	 * outside of ABSPATH).
	 *
	 * @return void
	 */
	public function test_server_file_in_uploads_dir() {
		$upload_dir = wp_get_upload_dir();
		$file       = trailingslashit( $upload_dir['basedir'] ) . 'sample-53676.csv';
		self::file_copy( $this->sample_csv(), $file );

		$_POST['file_url'] = 'sample-53676.csv';
		$import_controller = new WC_Product_CSV_Importer_Controller();
		try {
			$this->assertEquals( $file, $import_controller->handle_upload() );
		} finally {
			wp_delete_file( $file );
		}
	}

	/**
	 * Test importing a file by entering its absolute path.
	 *
	 * @return void
	 */
	public function test_server_file_absolute_path() {
		$upload_dir = wp_get_upload_dir();
		$file       = trailingslashit( $upload_dir['basedir'] ) . 'sample-53676-absolute.csv';
		self::file_copy( $this->sample_csv(), $file );

		$_POST['file_url'] = $file;
		$import_controller = new WC_Product_CSV_Importer_Controller();
		try {
			$this->assertEquals( $file, $import_controller->handle_upload() );
		} finally {
			wp_delete_file( $file );
		}
	}

	/**
	 * Test that an absolute path outside of ABSPATH and the uploads directory is rejected.
	 *
	 * @return void
	 */
	public function test_server_file_absolute_path_outside_allowed_locations() {
		$file = sys_get_temp_dir() . '/sample-53676-outside.csv';
		self::file_copy( $this->sample_csv(), $file );

		$_POST['file_url'] = $file;
		$import_controller = new WC_Product_CSV_Importer_Controller();
		try {
			$import_result = $import_controller->handle_upload();

			$this->assertTrue( is_wp_error( $import_result ) );
			$this->assertEquals( 'woocommerce_product_csv_importer_upload_invalid_file', $import_result->get_error_code() );
		} finally {
			wp_delete_file( $file );
		}
	}

	/**
	 * Test that a non-string file_url value is treated as empty rather than resolved.
	 *
	 * @return void
	 */
	public function test_server_file_non_string_file_url() {
		$_POST['file_url'] = array( 'sample.csv' );
		$import_controller = new WC_Product_CSV_Importer_Controller();
		$import_result     = $import_controller->handle_upload();

		$this->assertTrue( is_wp_error( $import_result ) );
		$this->assertEquals( 'woocommerce_product_csv_importer_upload_invalid_file', $import_result->get_error_code() );
	}

	/**
	 * @testdox A single ASCII character should import the file when used as the delimiter.
	 * @testWith [","]
	 *           [";"]
	 *           ["|"]
	 *           ["0"]
	 *           [" "]
	 *           ["<"]
	 *           ["&"]
	 *           ["\t"]
	 *           ["\u0001"]
	 *           ["\\"]
	 *
	 * @param string $delimiter Submitted delimiter.
	 */
	public function test_ajax_import_uses_submitted_delimiter( string $delimiter ): void {
		$_POST['delimiter'] = wp_slash( $delimiter );

		$response = $this->send_import_request( '0', "SKU{$delimiter}Name\ndelim-sku{$delimiter}Widget\n" );

		$this->assertTrue( $response['success'], wp_json_encode( $response ) );
		$this->assertSame( 1, $response['data']['imported'], 'The row should be split on the submitted delimiter.' );
		$this->assertSame( 'Widget', wc_get_product( wc_get_product_id_by_sku( 'delim-sku' ) )->get_name() );
	}

	/**
	 * @testdox Spaces around a delimiter are ignored, as they were before the value was validated.
	 * @testWith ["; "]
	 *           [" ;"]
	 *
	 * @param string $delimiter Submitted delimiter.
	 */
	public function test_ajax_import_trims_padded_delimiter( string $delimiter ): void {
		$_POST['delimiter'] = wp_slash( $delimiter );

		$response = $this->send_import_request( '0', "SKU;Name\npadded-sku;Widget\n" );

		unset( $_POST['delimiter'] );
		$this->assertTrue( $response['success'], 'A padded delimiter should not stop the import' );
		$this->assertSame( 1, $response['data']['imported'], 'The row should be split on the semicolon' );
	}

	/**
	 * Delimiters the importer does not accept.
	 *
	 * @return array
	 */
	public function data_provider_invalid_delimiters(): array {
		return array(
			'two characters'  => array( ';;' ),
			'literal \t'      => array( '\t' ),
			'double quote'    => array( '"' ),
			'line break'      => array( "\n" ),
			'carriage return' => array( "\r" ),
			'null byte'       => array( "\0" ),
			'high byte'       => array( "\x80" ),
			'multibyte'       => array( 'é' ),
			'array'           => array( array( ';' ) ),
		);
	}

	/**
	 * @testdox An unusable delimiter should stop the AJAX import with a message naming the problem.
	 * @dataProvider data_provider_invalid_delimiters
	 *
	 * @param mixed $delimiter Submitted delimiter.
	 */
	public function test_ajax_import_rejects_invalid_delimiter( $delimiter ): void {
		$_POST['delimiter'] = wp_slash( $delimiter );

		$response = $this->send_import_request( '0' );

		$this->assertFalse( $response['success'] );
		$this->assertStringContainsString( 'CSV delimiter', $response['data']['message'] );

		unset( $_POST['delimiter'] );
		$this->assertTrue( $this->send_import_request( '0' )['success'], 'A rejected request should not hold the import lock.' );
	}

	/**
	 * @testdox The upload step should report an unusable delimiter before handling the file.
	 */
	public function test_upload_form_handler_rejects_invalid_delimiter(): void {
		$_REQUEST['_wpnonce']  = wp_create_nonce( 'woocommerce-csv-importer' );
		$_REQUEST['delimiter'] = ';;';
		$sut                   = new WC_Product_CSV_Importer_Controller();

		$sut->upload_form_handler();

		$errors = new ReflectionProperty( $sut, 'errors' );
		$errors->setAccessible( true );
		$this->assertStringContainsString( 'CSV delimiter', $errors->getValue( $sut )[0]['message'] );
	}

	/**
	 * @testdox The mapping and import steps should report an unusable delimiter from the URL.
	 * @testWith ["mapping_form"]
	 *           ["import"]
	 *
	 * @param string $method Step view method.
	 */
	public function test_step_views_reject_invalid_delimiter( string $method ): void {
		$_REQUEST['_wpnonce']  = wp_create_nonce( 'woocommerce-csv-importer' );
		$_REQUEST['delimiter'] = ';;';
		$file                  = $this->write_import_csv( self::MARKER_CSV );
		$_REQUEST['file']      = $file;
		$sut                   = new WC_Product_CSV_Importer_Controller();
		$view                  = new ReflectionMethod( $sut, $method );
		$view->setAccessible( true );

		$this->expectExceptionMessage( 'CSV delimiter' );

		try {
			$view->invoke( $sut );
		} finally {
			wp_delete_file( $file );
		}
	}

	/**
	 * @testdox A "0" delimiter should be carried to the next step instead of becoming a comma.
	 */
	public function test_next_step_link_keeps_zero_delimiter(): void {
		$_REQUEST['delimiter'] = '0';

		$link = ( new WC_Product_CSV_Importer_Controller() )->get_next_step_link( 'upload' );

		$this->assertStringContainsString( 'delimiter=0', $link );
	}
}
