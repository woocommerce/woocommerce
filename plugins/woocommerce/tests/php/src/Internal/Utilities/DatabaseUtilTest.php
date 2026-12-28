<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Utilities;

use Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer;
use Automattic\WooCommerce\Internal\Utilities\DatabaseUtil;

/**
 * Tests relating to DatabaseUtil.
 */
class DatabaseUtilTest extends \WC_Unit_Test_Case {

	/**
	 * @var DatabaseUtil
	 */
	private $sut;

	/**
	 * Set-up subject under test.
	 */
	public function set_up() {
		$this->sut = wc_get_container()->get( DatabaseUtil::class );
		parent::set_up();
	}

	/**
	 * @testdox Test that get_index_columns() will default to return the primary key index columns.
	 */
	public function test_get_index_columns_returns_primary_index_by_default() {
		global $wpdb;

		$this->assertEquals(
			array( 'product_id' ),
			$this->sut->get_index_columns( $wpdb->prefix . 'wc_product_meta_lookup' )
		);
	}

	/**
	 * @testdox Test that get_index_columns() will return an array containing all columns of a multi-column index.
	 */
	public function test_get_index_columns_returns_multicolumn_index() {
		global $wpdb;

		$this->assertEquals(
			array( 'min_price', 'max_price' ),
			$this->sut->get_index_columns( $wpdb->prefix . 'wc_product_meta_lookup', 'min_max_price' )
		);
	}

	/**
	 * @testdox Test that giving a non-existent index name to get_index_columns() will return an empty array.
	 */
	public function test_get_index_columns_returns_empty_for_invalid_index() {
		global $wpdb;

		$this->assertEmpty(
			$this->sut->get_index_columns( $wpdb->prefix . 'wc_product_meta_lookup', 'invalid_index_name' )
		);
	}

	/**
	 * @test Test that we are able to create FTS index on order address table.
	 *
	 * @ddlInTransaction Creating the full-text index is the subject.
	 */
	public function test_create_fts_index_order_address_table() {
		$db = wc_get_container()->get( DataSynchronizer::class );
		// Remove the Test Suite’s use of temporary tables https://wordpress.stackexchange.com/a/220308.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$db->create_database_tables();
		// Add back removed filter.
		add_filter( 'query', array( $this, '_create_temporary_tables' ) );
		add_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		if ( ! $this->sut->fts_index_on_order_item_table_exists() ) {
			$this->sut->create_fts_index_order_address_table();
		}
		$this->assertTrue( $this->sut->fts_index_on_order_address_table_exists() );
	}

	/**
	 * @test Test that we are able to create FTS index on order item table.
	 *
	 * @ddlInTransaction Creating the full-text index is the subject.
	 */
	public function test_create_fts_index_order_item_table() {
		if ( ! $this->sut->fts_index_on_order_item_table_exists() ) {
			$this->sut->create_fts_index_order_item_table();
		}
		$this->assertTrue( $this->sut->fts_index_on_order_item_table_exists() );
	}

	/**
	 * @testDox Insert or update works as expected.
	 */
	public function test_insert_or_update() {
		global $wpdb;
		$table_name   = $wpdb->posts;
		$data         = array(
			'post_title'   => 'Test Post',
			'post_content' => 'Test Content',
			'post_name'    => 'test-post',
		);
		$where        = array(
			'post_title' => 'Test Post',
			'post_name'  => 'test-post',
		);
		$format       = array( '%s', '%s', '%s' );
		$format_where = array( '%s', '%s' );

		$count_query   = "SELECT COUNT(*) FROM $table_name WHERE post_title = 'Test Post' AND post_name = 'test-post'";
		$content_query = "SELECT post_content FROM $table_name WHERE post_title = 'Test Post' AND post_name = 'test-post'";

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Hardcoded query.
		$this->assertEquals( 0, $wpdb->get_var( $count_query ) );

		$result = $this->sut->insert_or_update( $table_name, $data, $where, $format, $format_where );
		$this->assertEquals( 1, $result );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Hardcoded query.
		$this->assertEquals( 'Test Content', $wpdb->get_var( $content_query ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Hardcoded query.
		$this->assertEquals( 1, $wpdb->get_var( $count_query ) );

		$data['post_content'] = 'Updated Content';
		$result               = $this->sut->insert_or_update( $table_name, $data, $where, $format, $format_where );
		$this->assertEquals( 1, $result );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Hardcoded query.
		$this->assertEquals( 'Updated Content', $wpdb->get_var( $content_query ) );

		$result = $this->sut->insert_or_update( $table_name, $data, $where, $format, $format_where );
		$this->assertEquals( 0, $result ); // No row updated.
		$this->assertTrue( false !== $result ); // Ensure boolean false.
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Hardcoded query.
		$this->assertEquals( 'Updated Content', $wpdb->get_var( $content_query ) );
	}

	/**
	 * @testDox Test that sanitise_boolean_fts_search_term() works as expected.
	 */
	public function test_sanitise_boolean_fts_search_term(): void {
		$terms_sanitized_mapping = array(
			// Normal terms are suffixed with wildcard.
			'abc'             => 'abc*',
			'abc def'         => 'abc* def*',
			// Terms containing operators are quoted.
			'+abc -def'       => '"+abc -def"',
			'++abc-def'       => '"++abc-def"',
			'abc (>def <fgh)' => '"abc (>def <fgh)"',
			'"abc" def'       => '"abc def"',
			'abc*'            => '"abc*"',
			// Some edge cases.
			''                => '*',
			'"'               => '""',
		);

		foreach ( $terms_sanitized_mapping as $term => $expected ) {
			$this->assertEquals( $expected, $this->sut->sanitise_boolean_fts_search_term( $term ) );
		}
	}

	/**
	 * @testdox delete_transients_by_prefix() deletes the value and timeout rows of transients whose name starts with a prefix, and ignores empty prefixes.
	 */
	public function test_delete_transients_by_prefix(): void {
		global $wpdb;

		set_transient( 'wc_test_one_1', 'deleted', DAY_IN_SECONDS );
		set_transient( 'wc_test_two_abc', 'deleted', DAY_IN_SECONDS );
		set_transient( 'wc_testXone_1', 'kept, as the underscores in a prefix are not wildcards', DAY_IN_SECONDS );
		set_transient( 'wc_test_three_1', 'kept', DAY_IN_SECONDS );

		$this->sut->delete_transients_by_prefix( array( 'wc_test_one_', '', 'wc_test_two_' ) );

		$this->assertEqualsCanonicalizing(
			array(
				'_transient_wc_testXone_1',
				'_transient_timeout_wc_testXone_1',
				'_transient_wc_test_three_1',
				'_transient_timeout_wc_test_three_1',
			),
			$wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", '%' . $wpdb->esc_like( 'wc_test' ) . '%' ) ),
			'Only the transients starting with a given prefix should be deleted'
		);
	}

	/**
	 * @testdox Only MySQL 8.0.19 and later count as supporting the row alias.
	 *
	 * @testWith ["8.4.13", true]
	 *           ["8.0.19", true]
	 *           ["8.0.36-0ubuntu0.22.04.1", true]
	 *           ["8.0.18", false]
	 *           ["5.7.44-log", false]
	 *           ["11.8.9-MariaDB-ubu2404-log", false]
	 *           ["5.5.5-10.11.6-MariaDB", false]
	 *           ["", false]
	 *
	 * @param string $server_info Server version string.
	 * @param bool   $expected    Whether the server supports the row alias.
	 */
	public function test_is_row_alias_server( string $server_info, bool $expected ): void {
		$method = new \ReflectionMethod( DatabaseUtil::class, 'is_row_alias_server' );
		if ( PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}

		$this->assertSame( $expected, $method->invoke( null, $server_info ), "Unexpected result for server '{$server_info}'" );
	}

	/**
	 * @testdox A wpdb drop-in keeps the VALUES() function, even on MySQL 8.
	 */
	public function test_wpdb_drop_in_keeps_values_function(): void {
		global $wpdb;

		$original_wpdb = $wpdb;
		$wpdb          = $this->getMockBuilder( \wpdb::class )->disableOriginalConstructor()->onlyMethods( array( 'db_server_info' ) )->getMock(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$wpdb->method( 'db_server_info' )->willReturn( '8.4.13' );
		$wpdb->dbh = $original_wpdb->dbh;

		try {
			$sut = new DatabaseUtil();
			$this->assertSame( '', $sut->get_insert_row_alias_clause(), 'A drop-in should get no row alias' );
			$this->assertSame( 'VALUES( `col` )', $sut->get_inserted_value( 'col' ), 'A drop-in should keep VALUES()' );
		} finally {
			$wpdb = $original_wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}
	}

	/**
	 * @testdox Core wpdb without an open connection keeps the VALUES() function.
	 */
	public function test_wpdb_without_connection_keeps_values_function(): void {
		global $wpdb;

		$original_wpdb = $wpdb;
		$wpdb          = ( new \ReflectionClass( \wpdb::class ) )->newInstanceWithoutConstructor(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		try {
			$sut = new DatabaseUtil();
			$this->assertSame( 'VALUES( `col` )', $sut->get_inserted_value( 'col' ), 'A closed connection should keep VALUES() instead of reading the server version' );
		} finally {
			$wpdb = $original_wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}
	}

	/**
	 * @testdox generate_on_duplicate_statement_clause() keeps using VALUES() unless the row alias is asked for.
	 */
	public function test_generate_on_duplicate_statement_clause_defaults_to_values_function(): void {
		$this->assertSame(
			'ON DUPLICATE KEY UPDATE `a` = VALUES( `a` ), `b` = VALUES( `b` )',
			$this->sut->generate_on_duplicate_statement_clause( array( 'a', 'b' ) ),
			'The default clause is what MigrationHelper returns to third-party callers'
		);
	}

	/**
	 * @testdox insert_on_duplicate_key_update() updates an existing row without a VALUES() deprecation warning.
	 */
	public function test_insert_on_duplicate_key_update_updates_row_without_deprecation_warning(): void {
		global $wpdb;

		$table = $wpdb->prefix . 'wc_product_meta_lookup';
		foreach ( array( 'first', 'second' ) as $sku ) {
			$this->sut->insert_on_duplicate_key_update(
				$table,
				array(
					'product_id' => 999999,
					'sku'        => $sku,
				),
				array( '%d', '%s' )
			);
		}
		$warnings = $wpdb->get_col( 'SHOW WARNINGS', 1 );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Hardcoded table name.
		$this->assertSame( 'second', $wpdb->get_var( "SELECT sku FROM $table WHERE product_id = 999999" ), 'The second call should update the existing row' );
		$this->assertNotContains( '1287', $warnings, 'The upsert should not use the deprecated VALUES() function' );
	}
}
