<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Internal\Admin\Reports;

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Internal\Admin\Reports\HposLegacyOrderReportQueryBuilder;
use Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper;
use Automattic\WooCommerce\Utilities\OrderUtil;
use WC_Unit_Test_Case;

/**
 * Tests for the HPOS-backed legacy order report query builder.
 */
class HposLegacyOrderReportQueryBuilderTest extends WC_Unit_Test_Case {

	/**
	 * Original HPOS usage state.
	 *
	 * @var bool
	 */
	private $original_hpos_usage;

	/**
	 * Original GMT offset.
	 *
	 * @var string
	 */
	private $original_gmt_offset;

	/**
	 * Original timezone string.
	 *
	 * @var string
	 */
	private $original_timezone_string;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->original_hpos_usage      = OrderUtil::custom_orders_table_usage_is_enabled();
		$this->original_gmt_offset      = (string) get_option( 'gmt_offset' );
		$this->original_timezone_string = (string) get_option( 'timezone_string' );
		// Tests switch storage with unsynced orders in place; without this, switching back
		// in tearDown() throws when HPOS is not the default storage.
		add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
	}

	/**
	 * Restore test fixtures.
	 */
	public function tearDown(): void {
		OrderHelper::toggle_cot_feature_and_usage( $this->original_hpos_usage );
		update_option( 'gmt_offset', $this->original_gmt_offset );
		update_option( 'timezone_string', $this->original_timezone_string );
		parent::tearDown();
	}

	/**
	 * @testdox Should select currency codes without numeric formatting (WOOEUVA-141).
	 * @testWith ["meta", "orders"]
	 *           ["parent_meta", "parent_orders"]
	 * @param string $type Data source type.
	 * @param string $alias Expected orders table alias.
	 */
	public function test_currency_selection_preserves_code( string $type, string $alias ): void {
		OrderHelper::toggle_cot_feature_and_usage( true );
		$query = ( new HposLegacyOrderReportQueryBuilder() )->build_query(
			array(
				'data' => array(
					'_order_currency' => array(
						'type'     => $type,
						'function' => '',
						'name'     => 'currency',
					),
					'_order_total'    => array(
						'type'     => $type,
						'function' => '',
						'name'     => 'total',
					),
				),
			),
			0,
			0
		);

		$this->assertStringContainsString( "{$alias}.currency as currency", $query['select'] );
		$this->assertStringNotContainsString( "ROUND({$alias}.currency", $query['select'], 'Currency codes must not be rounded as money.' );
		$this->assertStringContainsString( "ROUND({$alias}.total_amount", $query['select'], 'Money columns should retain their numeric formatting.' );
		$this->assertStringNotContainsString( 'meta__order_currency', $query['join'] );
	}

	/**
	 * @testdox Should include completed B2B orders in grouped currency reports (WOOEUVA-141).
	 * @testWith ["_billing_vat_number"]
	 *           ["_vat_number"]
	 * @param string $vat_key Current or legacy VAT metadata key.
	 */
	public function test_ec_sales_report_returns_hpos_orders( string $vat_key ): void {
		global $wpdb;
		OrderHelper::toggle_cot_feature_and_usage( true );
		update_option( 'timezone_string', 'UTC' );

		foreach ( array( 'FI23365096', 'FI23365096', '' ) as $vat_number ) {
			$order = new \WC_Order();
			$order->set_status( OrderStatus::COMPLETED );
			$order->set_date_created( '2026-11-01 12:00:00' );
			$order->set_billing_country( 'FI' );
			$order->set_currency( 'EUR' );
			$order->set_total( '100' );
			$order->update_meta_data( $vat_key, $vat_number );
			$order->save();
		}

		$data = array(
			'_order_total' => array(
				'type'     => 'meta',
				'function' => 'SUM',
				'name'     => 'total_sales',
			),
		);
		foreach ( array( $vat_key, '_billing_country', '_shipping_country', '_order_currency' ) as $key ) {
			$data[ $key ] = array(
				'type'      => 'meta',
				'function'  => '',
				'name'      => $key,
				'join_type' => '_shipping_country' === $key ? 'LEFT' : 'INNER',
			);
		}

		$query = ( new HposLegacyOrderReportQueryBuilder() )->build_query(
			array(
				'data'         => $data,
				'where'        => array(
					array(
						'key'      => "meta_{$vat_key}.meta_value",
						'value'    => '',
						'operator' => '!=',
					),
				),
				'group_by'     => $vat_key,
				'order_by'     => "{$vat_key} ASC",
				'order_status' => array( OrderStatus::COMPLETED ),
				'filter_range' => true,
			),
			strtotime( '2026-10-01' ),
			strtotime( '2026-12-31' )
		);

		$rows = $wpdb->get_results( implode( ' ', $query ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- SQL is prepared by the report builder.

		$this->assertCount( 1, $rows, 'The two B2B orders should form one VAT-number group.' );
		$this->assertSame( 'FI23365096', $rows[0]->{$vat_key} );
		$this->assertSame( 'EUR', $rows[0]->_order_currency );
		$this->assertSame( 'FI', $rows[0]->_billing_country );
		$this->assertEquals( 200, $rows[0]->total_sales );
	}

	/**
	 * @testdox Should filter by the stored order currency without requiring metadata (WOOEUVA-141).
	 */
	public function test_currency_filter_uses_hpos_column(): void {
		global $wpdb;
		OrderHelper::toggle_cot_feature_and_usage( true );
		foreach ( array( 'EUR', 'USD' ) as $currency ) {
			$order = new \WC_Order();
			$order->set_status( OrderStatus::COMPLETED );
			$order->set_currency( $currency );
			$order->save();
		}

		$query = ( new HposLegacyOrderReportQueryBuilder() )->build_query(
			array(
				'data'       => array(
					'_order_currency' => array(
						'type'     => 'meta',
						'function' => '',
						'name'     => 'currency',
					),
				),
				'where_meta' => array(
					// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Exercise the legacy report input contract.
					array(
						'meta_key'   => '_order_currency',
						'meta_value' => 'EUR',
						'operator'   => '=',
					),
					// phpcs:enable
				),
			),
			0,
			0
		);

		$rows = $wpdb->get_results( implode( ' ', $query ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- SQL is prepared by the report builder.

		$this->assertCount( 1, $rows, 'Only the EUR order should match the currency filter.' );
		$this->assertSame( 'EUR', $rows[0]->currency );
	}

	/**
	 * @testdox Should preserve legacy currency references in report filters, grouping and sorting.
	 * @testWith ["meta", true, true]
	 *           ["parent_meta", true, true]
	 *           ["meta", false, true]
	 *           ["parent_meta", false, true]
	 *           ["meta", true, false]
	 *           ["parent_meta", true, false]
	 *           ["meta", false, false]
	 *           ["parent_meta", false, false]
	 * @param string $type Data source type.
	 * @param bool   $hpos Whether HPOS is authoritative.
	 * @param bool   $select_currency Whether currency is selected or only used in the filter.
	 */
	public function test_currency_aliases_work_in_report_clauses( string $type, bool $hpos, bool $select_currency ): void {
		global $wpdb;
		OrderHelper::toggle_cot_feature_and_usage( $hpos );
		require_once WC_ABSPATH . 'includes/admin/reports/class-wc-admin-report.php';

		foreach ( array( 'EUR', 'EUR', 'USD', 'GBP' ) as $currency ) {
			$order = new \WC_Order();
			$order->set_status( OrderStatus::COMPLETED );
			$order->set_currency( $currency );
			$order->save();

			if ( 'parent_meta' === $type ) {
				$child = new \WC_Order();
				$child->set_parent_id( $order->get_id() );
				$child->set_status( OrderStatus::COMPLETED );
				$child->set_currency( 'CAD' );
				$child->save();
			}
		}

		$currency_column = "{$type}__order_currency.meta_value";
		$args            = array(
			'data'       => array(
				'ID' => array(
					'type'     => 'post_data',
					'function' => 'COUNT',
					'name'     => 'total_orders',
				),
			),
			'where'      => array(
				'_order_currency' => array(
					'type'     => $type,
					'key'      => $currency_column,
					'operator' => 'IN',
					'value'    => array( 'EUR', 'USD' ),
				),
			),
			'group_by'   => $currency_column,
			'order_by'   => "{$currency_column} ASC",
			'query_type' => 'get_results',
			'nocache'    => true,
		);
		if ( $select_currency ) {
			$args['data']['_order_currency'] = array(
				'type'     => $type,
				'function' => '',
				'name'     => 'currency',
			);
		}

		$sut  = new \WC_Admin_Report();
		$rows = $sut->get_order_report_data( $args );

		$this->assertSame( '', $wpdb->last_error );
		$this->assertCount( 2, $rows );
		$this->assertEquals( 2, $rows[0]->total_orders, 'EUR orders should be grouped first.' );
		$this->assertEquals( 1, $rows[1]->total_orders, 'USD orders should be grouped second.' );
		if ( $select_currency ) {
			$this->assertSame( 'EUR', $rows[0]->currency );
			$this->assertSame( 'USD', $rows[1]->currency );
		}
	}

	/**
	 * @testdox Should translate currency columns without changing literals or unrelated identifiers.
	 * @testWith ["meta__order_currency.meta_value", "orders.currency"]
	 *           ["parent_meta__order_currency.meta_value", "parent_orders.currency"]
	 *           ["`meta__order_currency`.`meta_value`", "orders.currency"]
	 *           ["`parent_meta__order_currency` . `meta_value`", "parent_orders.currency"]
	 *           ["COALESCE(meta__order_currency.meta_value, 'meta__order_currency.meta_value')", "COALESCE(orders.currency, 'meta__order_currency.meta_value')"]
	 *           ["'prefix meta__order_currency.meta_value'", "'prefix meta__order_currency.meta_value'"]
	 *           ["\"prefix parent_meta__order_currency.meta_value\"", "\"prefix parent_meta__order_currency.meta_value\""]
	 *           ["`meta__order_currency.meta_value`", "`meta__order_currency.meta_value`"]
	 *           ["`prefix meta__order_currency.meta_value suffix`", "`prefix meta__order_currency.meta_value suffix`"]
	 *           ["`a parent_meta__order_currency.meta_value b` DESC, meta__order_currency.meta_value ASC", "`a parent_meta__order_currency.meta_value b` DESC, orders.currency ASC"]
	 *           ["meta__order_currency.META_VALUE", "orders.currency"]
	 *           ["parent_meta__order_currency.Meta_Value", "parent_orders.currency"]
	 *           ["`meta__order_currency`.`META_VALUE`", "orders.currency"]
	 *           ["'meta__order_currency.META_VALUE'", "'meta__order_currency.META_VALUE'"]
	 *           ["CONCAT('a\\\nb', meta__order_currency.meta_value, 'x')", "CONCAT('a\\\nb', orders.currency, 'x')"]
	 *           ["CONCAT(\"a\\\nb\", parent_meta__order_currency.meta_value, \"x\")", "CONCAT(\"a\\\nb\", parent_orders.currency, \"x\")"]
	 *           ["'a\\\nmeta__order_currency.meta_value'", "'a\\\nmeta__order_currency.meta_value'"]
	 *           ["custom_meta__order_currency.meta_value", "custom_meta__order_currency.meta_value"]
	 *           ["custom$meta__order_currency.meta_value", "custom$meta__order_currency.meta_value"]
	 *           ["meta__order_currency.meta_value$suffix", "meta__order_currency.meta_value$suffix"]
	 *           ["order_item_meta__order_currency.meta_value", "order_item_meta__order_currency.meta_value"]
	 *           ["meta__order_currency.meta_value_suffix", "meta__order_currency.meta_value_suffix"]
	 * @param string $fragment Legacy SQL fragment.
	 * @param string $expected Expected translated SQL fragment.
	 */
	public function test_currency_reference_translation_preserves_other_tokens( string $fragment, string $expected ): void {
		OrderHelper::toggle_cot_feature_and_usage( true );
		$sut   = wc_get_container()->get( HposLegacyOrderReportQueryBuilder::class );
		$query = $sut->build_query( array( 'order_by' => $fragment ), 0, 0 );

		$this->assertSame( 'ORDER BY ' . $expected, $query['order_by'] );
	}

	/**
	 * @testdox Should translate currency references next to quoted content too long for the PCRE JIT stack.
	 * @testWith ["'"]
	 *           ["\""]
	 *           ["`"]
	 * @param string $quote Quote character wrapping the long content.
	 */
	public function test_currency_reference_translation_handles_long_quoted_content( string $quote ): void {
		OrderHelper::toggle_cot_feature_and_usage( true );
		$quoted = $quote . str_repeat( 'a', 50000 ) . $quote;
		$sut    = wc_get_container()->get( HposLegacyOrderReportQueryBuilder::class );
		$query  = $sut->build_query( array( 'order_by' => "FIELD(meta__order_currency.meta_value, {$quoted})" ), 0, 0 );

		$this->assertSame( "ORDER BY FIELD(orders.currency, {$quoted})", $query['order_by'] );
	}

	/**
	 * @testdox Should build HPOS-backed clauses with the expected columns, joins and date bounds.
	 */
	public function test_build_query_uses_hpos_clauses(): void {
		OrderHelper::toggle_cot_feature_and_usage( true );
		update_option( 'timezone_string', '' );
		update_option( 'gmt_offset', 2 );

		$query = ( new HposLegacyOrderReportQueryBuilder() )->build_query(
			array(
				'data'                => array(
					'_order_total'    => array(
						'type'     => 'meta',
						'function' => 'SUM',
						'name'     => 'total_sales',
					),
					'_order_shipping' => array(
						'type'     => 'meta',
						'function' => 'SUM',
						'name'     => 'total_shipping',
					),
					'_refund_amount'  => array(
						'type'     => 'meta',
						'function' => 'SUM',
						'name'     => 'refund_amount',
					),
					'post_date'       => array(
						'type'     => 'post_data',
						'function' => null,
						'name'     => 'post_date',
					),
				),
				'where'               => array(
					array(
						'key'      => 'posts.ID',
						'value'    => array( '123' ),
						'operator' => 'IN',
					),
				),
				'where_meta'          => array(
					// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					array(
						'meta_key'   => '_customer_user',
						'meta_value' => '0',
						'operator'   => '>',
					),
					// phpcs:enable
				),
				'group_by'            => 'YEAR(posts.post_date), MONTH(posts.post_date), DAY(posts.post_date), ID',
				'order_by'            => 'posts.post_date ASC',
				'limit'               => '',
				'filter_range'        => true,
				'order_types'         => array( 'shop_order' ),
				'order_status'        => array( OrderStatus::COMPLETED ),
				'parent_order_status' => false,
			),
			strtotime( '2026-06-01 00:00:00' ),
			strtotime( '2026-06-30 00:00:00' )
		);

		$local_date_expression = 'DATE_ADD(orders.date_created_gmt, INTERVAL 7200 SECOND)';

		$this->assertStringContainsString( 'wc_orders AS orders', $query['from'] );
		// Aggregated money columns stay unwrapped: rounding inside SUM() would drift
		// from the CPT path, which sums the unrounded meta values.
		$this->assertStringContainsString( 'SUM( orders.total_amount)', $query['select'] );
		$this->assertStringContainsString( 'SUM( op_data.shipping_total_amount)', $query['select'] );
		$this->assertStringNotContainsString( 'ROUND', $query['select'] );
		$this->assertStringContainsString( 'meta__refund_amount.meta_value', $query['select'] );
		$this->assertStringContainsString( 'wc_order_operational_data AS op_data', $query['join'] );
		$this->assertStringContainsString( 'wc_orders_meta AS meta__refund_amount', $query['join'] );
		$this->assertStringNotContainsString( 'meta__order_total', $query['join'] );
		$this->assertStringNotContainsString( 'meta__customer_user', $query['join'] );
		$this->assertStringContainsString( 'orders.customer_id > \'0\'', $query['where'] );
		$this->assertStringContainsString( 'orders.id IN (\'123\')', $query['where'] );
		$this->assertStringContainsString( "orders.date_created_gmt >= '2026-05-31 22:00:00'", $query['where'] );
		$this->assertStringContainsString( "orders.date_created_gmt < '2026-06-30 22:00:00'", $query['where'] );
		$this->assertSame(
			"GROUP BY YEAR({$local_date_expression}), MONTH({$local_date_expression}), DAY({$local_date_expression}), orders.id",
			$query['group_by']
		);
		$this->assertSame( "ORDER BY {$local_date_expression} ASC", $query['order_by'] );
	}

	/**
	 * @testdox Should resolve date bounds and row buckets with the DST offset for the report dates, not the current offset.
	 */
	public function test_build_query_is_dst_aware_for_named_timezones(): void {
		OrderHelper::toggle_cot_feature_and_usage( true );
		// Europe/Berlin is UTC+1 in winter and UTC+2 in summer, so a single cached offset is wrong
		// for at least one of the two ranges below.
		update_option( 'timezone_string', 'Europe/Berlin' );

		$builder = new HposLegacyOrderReportQueryBuilder();

		$base_args = array(
			'data'         => array(
				'post_date' => array(
					'type'     => 'post_data',
					'function' => null,
					'name'     => 'post_date',
				),
			),
			'group_by'     => 'YEAR(posts.post_date), MONTH(posts.post_date), DAY(posts.post_date)',
			'filter_range' => true,
			'order_types'  => array( 'shop_order' ),
		);

		// Winter range: Berlin is UTC+1, so local midnight maps back one hour.
		$winter = $builder->build_query(
			$base_args,
			strtotime( '2026-01-01 00:00:00' ),
			strtotime( '2026-01-31 00:00:00' )
		);
		$this->assertStringContainsString( "orders.date_created_gmt >= '2025-12-31 23:00:00'", $winter['where'] );
		$this->assertStringContainsString( "orders.date_created_gmt < '2026-01-31 23:00:00'", $winter['where'] );

		// Summer range: Berlin is UTC+2, so the same local midnight maps back two hours.
		$summer = $builder->build_query(
			$base_args,
			strtotime( '2026-07-01 00:00:00' ),
			strtotime( '2026-07-31 00:00:00' )
		);
		$this->assertStringContainsString( "orders.date_created_gmt >= '2026-06-30 22:00:00'", $summer['where'] );
		$this->assertStringContainsString( "orders.date_created_gmt < '2026-07-31 22:00:00'", $summer['where'] );

		// Row bucketing converts per row with CONVERT_TZ so DST is honoured (with a fixed-offset
		// fallback for servers without timezone tables), rather than a single fixed shift.
		$this->assertStringContainsString( "IFNULL(CONVERT_TZ(orders.date_created_gmt, '+00:00', 'Europe/Berlin')", $summer['group_by'] );
	}

	/**
	 * @testdox Should build order-item joins and predicates for the taxes-report shape (order_item_meta data plus array meta_key where_meta).
	 */
	public function test_build_query_translates_order_item_meta_joins_and_predicates(): void {
		OrderHelper::toggle_cot_feature_and_usage( true );

		$query = ( new HposLegacyOrderReportQueryBuilder() )->build_query(
			array(
				'data'         => array(
					'tax_amount' => array(
						'type'            => 'order_item_meta',
						'order_item_type' => 'tax',
						'function'        => 'SUM',
						'name'            => 'tax_amount',
					),
				),
				'where_meta'   => array(
					// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					array(
						'type'       => 'order_item_meta',
						'meta_key'   => array( '_line_tax', '_line_subtotal' ),
						'meta_value' => '0',
						'operator'   => '!=',
					),
					// phpcs:enable
				),
				'filter_range' => false,
				'order_types'  => array( 'shop_order' ),
			),
			0,
			0
		);

		$this->assertStringContainsString( 'woocommerce_order_items AS order_items', $query['join'] );
		$this->assertStringContainsString( 'woocommerce_order_itemmeta AS order_item_meta_tax_amount', $query['join'] );
		$this->assertStringContainsString( 'orders.id = order_items.order_id', $query['join'] );
		$this->assertStringContainsString( "order_item_meta__line_tax_array.meta_key   IN ('_line_tax','_line_subtotal')", $query['where'] );
		$this->assertStringContainsString( "order_item_meta__line_tax_array.meta_value != '0'", $query['where'] );
	}

	/**
	 * @testdox Should build the coupon-usage shape: order_item data entry with a bare order_item_type where key passed through untranslated.
	 */
	public function test_build_query_translates_coupon_usage_shape(): void {
		OrderHelper::toggle_cot_feature_and_usage( true );

		$query = ( new HposLegacyOrderReportQueryBuilder() )->build_query(
			array(
				'data'         => array(
					'order_item_id' => array(
						'type'            => 'order_item',
						'order_item_type' => 'coupon',
						'function'        => 'COUNT',
						'name'            => 'order_coupon_count',
					),
				),
				'where'        => array(
					array(
						'key'      => 'order_item_type',
						'value'    => 'coupon',
						'operator' => '=',
					),
				),
				'filter_range' => false,
				'order_types'  => array( 'shop_order' ),
			),
			0,
			0
		);

		$this->assertStringContainsString( 'COUNT( order_items.order_item_id) as order_coupon_count', $query['select'] );
		$this->assertStringContainsString( 'woocommerce_order_items AS order_items', $query['join'] );
		$this->assertStringContainsString( "AND order_item_type = 'coupon'", $query['where'] );
	}

	/**
	 * @testdox Should map parent_meta order totals to the parent orders table and honour parent_order_status.
	 */
	public function test_build_query_translates_refund_lines_shape(): void {
		OrderHelper::toggle_cot_feature_and_usage( true );

		$builder = new HposLegacyOrderReportQueryBuilder();

		$args = array(
			'data'                => array(
				'_order_total' => array(
					'type'     => 'parent_meta',
					'function' => '',
					'name'     => 'parent_total',
				),
				'ID'           => array(
					'type'     => 'post_data',
					'function' => 'COUNT',
					'name'     => 'total_refunds',
					'distinct' => true,
				),
			),
			'filter_range'        => false,
			'order_types'         => array( 'shop_order_refund' ),
			'order_status'        => false,
			'parent_order_status' => array( OrderStatus::COMPLETED, OrderStatus::PROCESSING ),
		);

		$query = $builder->build_query( $args, 0, 0 );

		$this->assertStringContainsString( 'ROUND(parent_orders.total_amount, 2) as parent_total', $query['select'] );
		$this->assertStringContainsString( 'COUNT(DISTINCT orders.id) as total_refunds', $query['select'] );
		$this->assertStringContainsString( 'AS parent_orders ON orders.parent_order_id = parent_orders.id', $query['join'] );
		$this->assertStringContainsString( "orders.type 	IN ( 'shop_order_refund' )", $query['where'] );
		// With no own-status filter the parent status must match strictly (no IS NULL escape).
		$this->assertStringContainsString( "parent_orders.status IN ( 'wc-completed','wc-processing' )", $query['where'] );
		$this->assertStringNotContainsString( 'parent_orders.id IS NULL', $query['where'] );

		// With an own-status filter, parentless orders are allowed through.
		$args['order_status'] = array( OrderStatus::COMPLETED );
		$query                = $builder->build_query( $args, 0, 0 );
		$this->assertStringContainsString( 'OR parent_orders.id IS NULL', $query['where'] );
	}

	/**
	 * @testdox Should map billing/shipping meta keys to the HPOS addresses table for selects and where_meta predicates.
	 */
	public function test_build_query_maps_address_meta_to_hpos_address_table(): void {
		OrderHelper::toggle_cot_feature_and_usage( true );

		$query = ( new HposLegacyOrderReportQueryBuilder() )->build_query(
			array(
				'data'         => array(
					'_billing_first_name' => array(
						'type'     => 'meta',
						'function' => null,
						'name'     => 'customer_name',
					),
				),
				'where_meta'   => array(
					// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					array(
						'meta_key'   => '_shipping_country',
						'meta_value' => 'NL',
						'operator'   => '=',
					),
					// phpcs:enable
				),
				'filter_range' => false,
				'order_types'  => array( 'shop_order' ),
			),
			0,
			0
		);

		$this->assertStringContainsString( 'address_billing.first_name as customer_name', $query['select'] );
		$this->assertStringContainsString( "wc_order_addresses AS address_billing ON ( orders.id = address_billing.order_id AND address_billing.address_type = 'billing' )", $query['join'] );
		$this->assertStringContainsString( "wc_order_addresses AS address_shipping ON ( orders.id = address_shipping.order_id AND address_shipping.address_type = 'shipping' )", $query['join'] );
		$this->assertStringContainsString( "address_shipping.country = 'NL'", $query['where'] );
		// Address fields must not fall back to order-meta joins (the meta rows don't exist under HPOS).
		$this->assertStringNotContainsString( 'wc_orders_meta', $query['join'] );
	}

	/**
	 * @testdox Should build a DST-transition-aware CASE fallback for named timezones when CONVERT_TZ is unavailable.
	 */
	public function test_build_query_timezone_fallback_is_dst_transition_aware(): void {
		OrderHelper::toggle_cot_feature_and_usage( true );
		update_option( 'timezone_string', 'Europe/Berlin' );
		// A stale cached offset must not leak into the fallback.
		update_option( 'gmt_offset', 0 );

		$builder = new HposLegacyOrderReportQueryBuilder();

		$base_args = array(
			'data'         => array(
				'post_date' => array(
					'type'     => 'post_data',
					'function' => null,
					'name'     => 'post_date',
				),
			),
			'group_by'     => 'YEAR(posts.post_date)',
			'filter_range' => true,
			'order_types'  => array( 'shop_order' ),
		);

		// Range spanning the 2026-03-29 01:00 UTC spring transition: rows are shifted by
		// the offset in effect when they were created (UTC+1 before, UTC+2 after).
		$query = $builder->build_query(
			$base_args,
			strtotime( '2026-03-15 00:00:00' ),
			strtotime( '2026-04-15 00:00:00' )
		);
		$this->assertStringContainsString(
			"CASE WHEN orders.date_created_gmt < '2026-03-29 01:00:00' " .
			'THEN DATE_ADD(orders.date_created_gmt, INTERVAL 3600 SECOND) ' .
			'ELSE DATE_ADD(orders.date_created_gmt, INTERVAL 7200 SECOND) END',
			$query['group_by']
		);

		// No transition inside the range: a single shift with the range's offset (winter,
		// UTC+1), not the current gmt_offset option (set to 0 above).
		$query = $builder->build_query(
			$base_args,
			strtotime( '2026-01-01 00:00:00' ),
			strtotime( '2026-01-31 00:00:00' )
		);
		$this->assertStringContainsString( 'IFNULL(CONVERT_TZ', $query['group_by'] );
		$this->assertStringContainsString( 'DATE_ADD(orders.date_created_gmt, INTERVAL 3600 SECOND)', $query['group_by'] );
		$this->assertStringNotContainsString( 'CASE', $query['group_by'] );
		$this->assertStringNotContainsString( 'INTERVAL 0 SECOND', $query['group_by'] );

		// With filter_range off the passed dates only describe the report page's selection,
		// not the rows the query fetches (e.g. sparklines always read recent orders), so the
		// fallback must use the trailing-year window: for Berlin that always spans both DST
		// transitions and yields a CASE, never the winter-pinned single shift above.
		$base_args['filter_range'] = false;
		$query                     = $builder->build_query(
			$base_args,
			strtotime( '2026-01-01 00:00:00' ),
			strtotime( '2026-01-31 00:00:00' )
		);
		$this->assertStringContainsString( 'CASE WHEN orders.date_created_gmt', $query['group_by'] );
	}

	/**
	 * @testdox Should build joins required by typed where rows even without a matching data entry, like the CPT path.
	 */
	public function test_build_query_builds_joins_from_where_rows(): void {
		OrderHelper::toggle_cot_feature_and_usage( true );

		$query = ( new HposLegacyOrderReportQueryBuilder() )->build_query(
			array(
				'data'         => array(
					'ID' => array(
						'type'     => 'post_data',
						'function' => 'COUNT',
						'name'     => 'total_orders',
					),
				),
				'where'        => array(
					array(
						'type'     => 'order_item',
						'key'      => 'order_items.order_item_type',
						'value'    => 'coupon',
						'operator' => '=',
					),
				),
				'filter_range' => false,
				'order_types'  => array( 'shop_order' ),
			),
			0,
			0
		);

		$this->assertStringContainsString( 'woocommerce_order_items AS order_items ON orders.id = order_items.order_id', $query['join'] );
		$this->assertStringContainsString( "AND order_items.order_item_type = 'coupon'", $query['where'] );
		$this->assertStringNotContainsString( 'order_items', $query['select'] );
	}

	/**
	 * @testdox Should compare plain post_date where predicates against the GMT column so the date index stays usable.
	 */
	public function test_build_query_where_post_date_predicate_compares_gmt_column(): void {
		OrderHelper::toggle_cot_feature_and_usage( true );
		update_option( 'timezone_string', 'Europe/Berlin' );

		$builder = new HposLegacyOrderReportQueryBuilder();

		// Sparkline shape: no filter_range, `post_date >` is the only date bound.
		$sparkline_args = array(
			'data'         => array(
				'_order_total' => array(
					'type'     => 'meta',
					'function' => 'SUM',
					'name'     => 'sparkline_value',
				),
				'post_date'    => array(
					'type'     => 'post_data',
					'function' => '',
					'name'     => 'post_date',
				),
			),
			'where'        => array(
				array(
					'key'      => 'post_date',
					'value'    => '2026-07-14',
					'operator' => '>',
				),
			),
			'group_by'     => 'YEAR(posts.post_date), MONTH(posts.post_date), DAY(posts.post_date)',
			'filter_range' => false,
			'order_types'  => array( 'shop_order' ),
		);

		$query = $builder->build_query( $sparkline_args, 0, 0 );

		// Berlin is UTC+2 on that date, so local midnight maps back two hours.
		$this->assertStringContainsString( "orders.date_created_gmt > '2026-07-13 22:00:00'", $query['where'] );
		$this->assertStringNotContainsString( 'CONVERT_TZ', $query['where'] );
		$this->assertStringNotContainsString( 'DATE_ADD', $query['where'] );
		// Row bucketing still converts per row.
		$this->assertStringContainsString( 'CONVERT_TZ', $query['group_by'] );

		// Values that are not plain date/datetime strings keep the translated per-row expression.
		$sparkline_args['where'][0]['value'] = 'abc';

		$query = $builder->build_query( $sparkline_args, 0, 0 );

		$this->assertStringContainsString( 'CONVERT_TZ', $query['where'] );
		$this->assertStringContainsString( "> 'abc'", $query['where'] );
	}

	/**
	 * @testdox Should skip where predicates with an empty IN list instead of emitting broken SQL.
	 */
	public function test_build_query_skips_empty_in_predicates(): void {
		OrderHelper::toggle_cot_feature_and_usage( true );

		$query = ( new HposLegacyOrderReportQueryBuilder() )->build_query(
			array(
				'data'         => array(
					'ID' => array(
						'type'     => 'post_data',
						'function' => 'COUNT',
						'name'     => 'total_orders',
					),
				),
				'where'        => array(
					array(
						'key'      => 'posts.ID',
						'value'    => array(),
						'operator' => 'IN',
					),
				),
				'where_meta'   => array(
					// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					array(
						'meta_key'   => '_some_meta',
						'meta_value' => array(),
						'operator'   => 'NOT IN',
					),
					// phpcs:enable
				),
				'filter_range' => false,
				'order_types'  => array( 'shop_order' ),
			),
			0,
			0
		);

		$this->assertStringNotContainsString( 'IN ()', $query['where'] );
		$this->assertStringNotContainsString( 'orders.id IN', $query['where'] );
		$this->assertStringNotContainsString( '_some_meta', $query['where'] );
	}

	/**
	 * Legacy report consumers often leave `post_data` columns unqualified (e.g. WooCommerce
	 * Subscriptions before 7.8.0 passed a bare `post_status` where-key), which used to reach
	 * SQL untranslated against a column `wc_orders` does not have.
	 *
	 * @testdox Should translate bare post_status, post_parent and post_type where keys to HPOS columns.
	 */
	public function test_build_query_translates_bare_post_column_where_keys(): void {
		OrderHelper::toggle_cot_feature_and_usage( true );

		$query = ( new HposLegacyOrderReportQueryBuilder() )->build_query(
			array(
				'data'         => array(
					'ID' => array(
						'type'     => 'post_data',
						'function' => 'COUNT',
						'name'     => 'count',
						'distinct' => true,
					),
				),
				'where'        => array(
					array(
						'key'      => 'post_status',
						'operator' => 'NOT IN',
						'value'    => array( 'trash', 'auto-draft' ),
					),
					array(
						'key'      => 'post_parent',
						'operator' => '>',
						'value'    => 0,
					),
					array(
						'key'      => 'post_type',
						'operator' => '=',
						'value'    => 'shop_subscription',
					),
				),
				'filter_range' => false,
				'order_types'  => array( 'shop_subscription' ),
			),
			0,
			0
		);

		$this->assertStringContainsString( "orders.status NOT IN ('trash', 'auto-draft')", $query['where'] );
		$this->assertStringContainsString( 'orders.parent_order_id >', $query['where'] );
		$this->assertStringContainsString( "orders.type = 'shop_subscription'", $query['where'] );

		// No bare legacy token survives into SQL that runs against `wc_orders`.
		$this->assertDoesNotMatchRegularExpression( '/\bpost_status\b/', $query['where'] );
		$this->assertDoesNotMatchRegularExpression( '/\bpost_parent\b/', $query['where'] );
		$this->assertDoesNotMatchRegularExpression( '/\bpost_type\b/', $query['where'] );
	}

	/**
	 * @testdox Should translate bare post_status and post_type tokens in group_by and order_by fragments.
	 */
	public function test_build_query_translates_bare_post_column_group_and_order_fragments(): void {
		OrderHelper::toggle_cot_feature_and_usage( true );

		$query = ( new HposLegacyOrderReportQueryBuilder() )->build_query(
			array(
				'data'         => array(
					'ID' => array(
						'type'     => 'post_data',
						'function' => 'COUNT',
						'name'     => 'count',
					),
				),
				'group_by'     => 'post_status, post_type',
				'order_by'     => 'post_status ASC',
				'filter_range' => false,
				'order_types'  => array( 'shop_order' ),
			),
			0,
			0
		);

		$this->assertSame( 'GROUP BY orders.status, orders.type', $query['group_by'] );
		$this->assertSame( 'ORDER BY orders.status ASC', $query['order_by'] );
	}

	/**
	 * @testdox Should translate only word-bounded legacy tokens, leaving longer identifiers and other table aliases untouched.
	 */
	public function test_translate_legacy_sql_fragment_respects_word_boundaries(): void {
		OrderHelper::toggle_cot_feature_and_usage( true );
		update_option( 'timezone_string', '' );
		update_option( 'gmt_offset', 0 );

		$query = ( new HposLegacyOrderReportQueryBuilder() )->build_query(
			array(
				'data'         => array(
					'ID' => array(
						'type'     => 'post_data',
						'function' => null,
						'name'     => 'id',
					),
				),
				'where'        => array(
					array(
						'key'      => 'product_posts.post_status',
						'operator' => '=',
						'value'    => 'publish',
					),
				),
				'group_by'     => "posts.post_date_gmt, product_ID, p.post_type, p.ID, `post_status`, FIELD(kind, 'post_type'), ID, YEAR(posts.post_date)",
				'order_by'     => 'posts.ID DESC',
				'filter_range' => false,
				'order_types'  => array( 'shop_order' ),
			),
			0,
			0
		);

		$local_date_expression = 'DATE_ADD(orders.date_created_gmt, INTERVAL 0 SECOND)';

		// Tokens embedded in longer identifiers survive untranslated.
		$this->assertStringContainsString( 'posts.post_date_gmt', $query['group_by'] );
		$this->assertStringContainsString( 'product_ID', $query['group_by'] );
		// Columns qualified by another table alias (e.g. one joined via a query filter) survive too.
		$this->assertStringContainsString( ' p.post_type, p.ID,', $query['group_by'] );
		$this->assertStringContainsString( "product_posts.post_status = 'publish'", $query['where'] );
		// Quoted identifiers and string literals survive too.
		$this->assertStringContainsString( " `post_status`, FIELD(kind, 'post_type'),", $query['group_by'] );
		// Word-bounded tokens translate as before.
		$this->assertStringContainsString( "YEAR({$local_date_expression})", $query['group_by'] );
		$this->assertStringContainsString( ' orders.id,', $query['group_by'] );
		$this->assertSame( 'ORDER BY orders.id DESC', $query['order_by'] );
	}
}
