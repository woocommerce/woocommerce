<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Admin\API\Reports\Customers;

use Automattic\WooCommerce\Admin\API\Reports\Customers\DataStore as CustomersDataStore;
use WC_Unit_Test_Case;

/**
 * Tests for the Analytics customers data store.
 */
class DataStoreTest extends WC_Unit_Test_Case {

	/**
	 * @testdox Should order customers with the same sort value by customer ID, so pages neither repeat nor skip them.
	 */
	public function test_ties_page_by_customer_id(): void {
		global $wpdb;
		$ids = array();
		for ( $i = 0; $i < 40; $i++ ) {
			$wpdb->insert(
				CustomersDataStore::get_db_table_name(),
				array(
					'first_name' => 'Tie',
					'email'      => "tie-{$i}@example.test",
				)
			);
			$ids[] = (int) $wpdb->insert_id;
		}

		$pages = array();
		for ( $page = 1; $page <= 8; $page++ ) {
			$data  = ( new CustomersDataStore() )->get_data(
				array(
					'customers'    => $ids,
					'orderby'      => 'date_registered',
					'order'        => 'desc',
					'per_page'     => 5,
					'page'         => $page,
					'order_before' => '',
					'order_after'  => '',
					'fields'       => array( 'id' ),
				)
			);
			$pages = array_merge( $pages, array_map( 'intval', array_column( $data->data, 'id' ) ) );
		}
		$this->assertCount( 40, array_unique( $pages ), 'Every customer appears on exactly one page.' );
		$this->assertSame( $ids, $pages, 'None of them has a registration date, so the customer ID decides.' );
	}

	/**
	 * @testdox Should end the sort of the customer query with the customer ID, whatever the sort column.
	 */
	public function test_order_by_ends_with_customer_id(): void {
		global $wpdb;
		$wpdb->insert( CustomersDataStore::get_db_table_name(), array( 'email' => 'sorted@example.test' ) );
		$id = (int) $wpdb->insert_id;

		$order_by = array();
		$capture  = function ( $clauses ) use ( &$order_by ) {
			$order_by = $clauses;
			return $clauses;
		};
		add_filter( 'woocommerce_analytics_clauses_order_by_customers_subquery', $capture );

		( new CustomersDataStore() )->get_data(
			array(
				'customers'           => array( $id ),
				'orderby'             => 'date_registered',
				'order'               => 'desc',
				'order_before'        => '',
				'order_after'         => '',
				'force_cache_refresh' => true,
			)
		);
		remove_filter( 'woocommerce_analytics_clauses_order_by_customers_subquery', $capture );

		$this->assertStringEndsWith( CustomersDataStore::get_db_table_name() . '.customer_id', implode( ' ', $order_by ) );
	}

	/**
	 * @testdox Should leave out the sort, without a stray tie-break, when a subclass supplies no sort clause.
	 */
	public function test_no_order_by_without_sort_clause(): void {
		global $wpdb;
		$wpdb->insert( CustomersDataStore::get_db_table_name(), array( 'email' => 'unsorted@example.test' ) );
		$id = (int) $wpdb->insert_id;

		$order_by = null;
		$capture  = function ( $clauses ) use ( &$order_by ) {
			$order_by = $clauses;
			return $clauses;
		};
		add_filter( 'woocommerce_analytics_clauses_order_by_customers_subquery', $capture );

		$data_store = new class() extends CustomersDataStore {
			// phpcs:ignore Squiz.Commenting.FunctionComment.Missing
			protected function add_order_by_sql_params( $query_args ) {
				$this->clear_sql_clause( 'order_by' );
			}
		};
		$data       = $data_store->get_data(
			array(
				'customers'           => array( $id ),
				'order_before'        => '',
				'order_after'         => '',
				'fields'              => array( 'id' ),
				'force_cache_refresh' => true,
			)
		);
		remove_filter( 'woocommerce_analytics_clauses_order_by_customers_subquery', $capture );

		$this->assertSame( array(), $order_by );
		$this->assertSame( array( $id ), array_map( 'intval', array_column( $data->data, 'id' ) ) );
	}
}
