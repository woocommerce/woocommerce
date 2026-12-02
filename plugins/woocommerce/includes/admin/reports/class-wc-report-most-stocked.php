<?php
/**
	 * Get Products matching stock criteria.
	 *
	 * @param int $current_page Current page number.
	 * @param int $per_page Number of items to show per page.
	 */
	public function get_items( $current_page, $per_page ) {
		global $wpdb;

		$this->max_items = 0;
		$this->items     = array();

		// Get products using criteria.
		$query_from = apply_filters(
			'woocommerce_report_most_stocked_query_from',
			" FROM {$wpdb->posts} as posts
			INNER JOIN {$wpdb->wc_product_meta_lookup} AS lookup ON posts.ID = lookup.product_id
			WHERE 1=1
			AND posts.post_type IN ( 'product', 'product_variation' )
			AND posts.post_status = 'publish'
			AND lookup.stock_quantity > 0
			"
		);

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$items_sql = $wpdb->prepare(
			"SELECT posts.ID as id, posts.post_parent as parent {$query_from} ORDER BY lookup.stock_quantity DESC, id ASC LIMIT %d, %d;",
			( $current_page - 1 ) * $per_page,
			$per_page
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
