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
			// Normal terms are required and suffixed with wildcard.
			'abc'             => '+abc*',
			'abc def'         => '+abc* +def*',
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
	 * @testdox sanitise_boolean_fts_search_term() leaves words that the full-text index skips optional.
	 *
	 * @testWith ["Ti Nguyen", "Ti* +Nguyen*"]
	 *           ["Hoodie with Logo", "+Hoodie* with* +Logo*"]
	 *           ["THE Theater", "THE* +Theater*"]
	 *           ["Wil Smith", "Wil* +Smith*"]
	 *           ["Él Øst ヤマダ 山田", "Él* +Øst* +ヤマダ* 山田*"]
	 *
	 * @param string $term     Search term.
	 * @param string $expected Expected boolean search term.
	 */
	public function test_sanitise_boolean_fts_search_term_keeps_unindexed_words_optional( string $term, string $expected ): void {
		$this->assertSame( $expected, $this->sut->sanitise_boolean_fts_search_term( $term ) );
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
}
