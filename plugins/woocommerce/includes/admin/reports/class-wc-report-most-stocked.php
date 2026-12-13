<?php
/**
 * Most stocked report.
 *
 * @package WooCommerce\Admin\Reports
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WC_Report_Stock' ) ) {
	require_once __DIR__ . '/class-wc-report-stock.php';
}

/**
 * WC_Report_Most_Stocked
 *
 * @package WooCommerce\Admin\Reports
 */
class WC_Report_Most_Stocked extends WC_Report_Stock {

	/**
	 * Get Products matching stock criteria.
	 *
	 * @param int $current_page Current page number.
	 * @param int $per_page     Number of items to show per page.
	 */
	public function get_items( $current_page, $per_page ) {
		global $wpdb;

		$this->max_items = 0;
		$this->items     = array();

		$low_stock_amount = max( 0, (int) get_option( 'woocommerce_notify_low_stock_amount', 0 ) );

		// Get products using criteria.
		$query_from = apply_filters(
			'woocommerce_report_most_stocked_query_from',
			$wpdb->prepare(
				" FROM {$wpdb->posts} as posts
				INNER JOIN {$wpdb->wc_product_meta_lookup} AS lookup ON posts.ID = lookup.product_id
				WHERE 1=1
				AND posts.post_type IN ( 'product', 'product_variation' )
				AND posts.post_status = 'publish'
				AND lookup.stock_quantity > %d
				",
				$low_stock_amount
			)
		);

		if ( ! is_string( $query_from ) || '' === trim( $query_from ) ) {
			return;
		}

		$offset = max( 0, ( (int) $current_page - 1 ) * (int) $per_page );
		$limit  = max( 1, (int) $per_page );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$items_sql = $wpdb->prepare(
			"SELECT posts.ID as id, posts.post_parent as parent {$query_from} ORDER BY lookup.stock_quantity DESC, id ASC LIMIT %d, %d;",
			$offset,
			$limit
		);

		$count_sql = $wpdb->prepare(
			"SELECT COUNT(%d) FROM ( SELECT posts.ID as id, posts.post_parent as parent {$query_from} ) AS matching_products;",
			1
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( ! $items_sql || ! $count_sql ) {
			return;
		}

		$this->items     = $wpdb->get_results( $items_sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$this->max_items = (int) $wpdb->get_var( $count_sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}
}
