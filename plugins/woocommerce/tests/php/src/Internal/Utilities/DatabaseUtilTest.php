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
		$sut = $this->get_sut_with_fts_settings( array() );

		$terms_sanitized_mapping = array(
			// Normal terms are suffixed with wildcard, and required when there are several.
			'abc'             => 'abc*',
			'abc def'         => '+abc* +def*',
			// Terms containing operators are quoted.
			'+abc -def'       => '"+abc -def"',
			'++abc-def'       => '"++abc-def"',
			'abc (>def <fgh)' => '"abc (>def <fgh)"',
			'"abc" def'       => '"abc def"',
			'abc*'            => '"abc*"',
			// Some edge cases.
			''                => '',
			'John '           => 'John*',
			' abc def '       => '+abc* +def*',
			'"'               => '""',
		);

		foreach ( $terms_sanitized_mapping as $term => $expected ) {
			$this->assertEquals( $expected, $sut->sanitise_boolean_fts_search_term( $term ) );
		}
	}

	/**
	 * @testdox sanitise_boolean_fts_search_term() leaves words that the full-text index skips optional.
	 *
	 * @testWith ["Ti Nguyen", {}, "Ti* +Nguyen*"]
	 *           ["Hoodie with Logo", {}, "+Hoodie* with* +Logo*"]
	 *           ["THE Theater", {}, "THE* +Theater*"]
	 *           ["Wil Smith", {}, "Wil* +Smith*"]
	 *           ["Él Øst ヤマダ 山田", {}, "Él* +Øst* +ヤマダ* 山田*"]
	 *           ["WİLL Wíll Smith", {}, "WİLL* Wíll* +Smith*"]
	 *           ["acme_corp London", {}, "acme_corp* +London*"]
	 *           ["𠮷野家 Tokyo", {}, "𠮷野家* +Tokyo*"]
	 *           ["HAUPTSTRAẞE Berlin", {}, "HAUPTSTRAẞE* +Berlin*"]
	 *           ["aᲗb Smith", {}, "aᲗb* +Smith*"]
	 *           ["Nguyễn Văn", {}, "+Nguyễn* +Văn*"]
	 *           ["Ελένη Παππά", {}, "+Ελένη* +Παππά*"]
	 *           ["Ann Smith", {"min_token_size": 4}, "Ann* +Smith*"]
	 *           ["Ti Nguyen", {"min_token_size": 2}, "+Ti* +Nguyen*"]
	 *           ["Nguyen Smith", {"max_token_size": 5}, "Nguyen* +Smith*"]
	 *
	 * @param string $term     Search term.
	 * @param array  $settings Detected full-text settings that differ from the defaults.
	 * @param string $expected Expected boolean search term.
	 */
	public function test_sanitise_boolean_fts_search_term_keeps_unindexed_words_optional( string $term, array $settings, string $expected ): void {
		$this->assertSame( $expected, $this->get_sut_with_fts_settings( $settings )->sanitise_boolean_fts_search_term( $term ) );
	}

	/**
	 * @testdox sanitise_boolean_fts_search_term() requires no word when the server may skip words the default rules can't predict.
	 *
	 * @testWith [{"enable_stopword": 0}]
	 *           [{"server_stopword_table": "db/stopwords"}]
	 *           [{"user_stopword_table": "db/stopwords"}]
	 *           [{"innodb_tables": 1}]
	 *           [null]
	 *
	 * @param array|null $settings Detected full-text settings that differ from the defaults, or null when detection fails.
	 */
	public function test_sanitise_boolean_fts_search_term_falls_back_to_optional_words( ?array $settings ): void {
		$this->assertSame( 'John* Smith*', $this->get_sut_with_fts_settings( $settings )->sanitise_boolean_fts_search_term( 'John Smith' ) );
	}

	/**
	 * @testdox sanitise_boolean_fts_search_term() detects the full-text settings once, and only for multi-word terms.
	 */
	public function test_sanitise_boolean_fts_search_term_detects_settings_once(): void {
		$detections = 0;
		add_filter(
			'query',
			static function ( $sql ) use ( &$detections ) {
				$detections += false !== strpos( $sql, '@@innodb_ft_min_token_size' ) ? 1 : 0;
				return $sql;
			}
		);
		$sut = $this->get_sut_with_fts_settings( array() );

		$this->assertSame( 'John*', $sut->sanitise_boolean_fts_search_term( 'John' ) );
		$this->assertSame( 0, $detections, 'A single word should not need the full-text settings.' );

		$this->assertSame( '+John* +Smith*', $sut->sanitise_boolean_fts_search_term( 'John Smith' ) );
		$this->assertSame( '+Anna* +Smith*', $sut->sanitise_boolean_fts_search_term( 'Anna Smith' ) );
		$this->assertSame( 1, $detections, 'The full-text settings should be detected once.' );
	}

	/**
	 * Get a new DatabaseUtil that detects the given full-text settings instead of the server's.
	 *
	 * @param array|null $overrides Settings that differ from the InnoDB defaults, or null to make detection fail.
	 * @return DatabaseUtil
	 */
	private function get_sut_with_fts_settings( ?array $overrides ): DatabaseUtil {
		$settings = array_merge(
			array(
				'min_token_size'        => 3,
				'max_token_size'        => 84,
				'enable_stopword'       => 1,
				'server_stopword_table' => null,
				'user_stopword_table'   => null,
				'innodb_tables'         => 2,
			),
			$overrides ?? array()
		);
		$columns  = array();
		foreach ( $settings as $name => $value ) {
			$columns[] = ( null === $value ? 'NULL' : "'" . esc_sql( (string) $value ) . "'" ) . " AS $name";
		}
		$replacement = null === $overrides ? 'SELECT @@innodb_ft_no_such_setting' : 'SELECT ' . implode( ', ', $columns );

		add_filter(
			'query',
			static fn( $sql ) => false !== strpos( $sql, '@@innodb_ft_min_token_size' ) ? $replacement : $sql
		);

		return new DatabaseUtil();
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
