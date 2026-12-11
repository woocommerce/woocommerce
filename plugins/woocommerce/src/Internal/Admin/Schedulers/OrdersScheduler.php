<?php
/**
 * Order syncing related functions and actions.
 */

namespace Automattic\WooCommerce\Internal\Admin\Schedulers;

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Admin\API\Reports\Cache as ReportsCache;
use Automattic\WooCommerce\Admin\API\Reports\Coupons\DataStore as CouponsDataStore;
use Automattic\WooCommerce\Admin\API\Reports\Customers\DataStore as CustomersDataStore;
use Automattic\WooCommerce\Admin\API\Reports\Orders\DataStore as OrderDataStore;
use Automattic\WooCommerce\Admin\API\Reports\Orders\Stats\DataStore as OrdersStatsDataStore;
use Automattic\WooCommerce\Admin\API\Reports\Products\DataStore as ProductsDataStore;
use Automattic\WooCommerce\Admin\API\Reports\Taxes\DataStore as TaxesDataStore;
use Automattic\WooCommerce\Admin\Features\Features;
use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Internal\Admin\Analytics;
use Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore;
use Automattic\WooCommerce\Internal\Utilities\ActionSchedulerUtil;
use Automattic\WooCommerce\Utilities\OrderUtil;

/**
 * OrdersScheduler Class.
 */
class OrdersScheduler extends ImportScheduler {
	/**
	 * Slug to identify the scheduler.
	 *
	 * @var string
	 */
	public static $name = 'orders';

	/**
	 * Option name for storing the last processed order modified date.
	 *
	 * This is used as a cursor to track progress through the orders table.
	 * We need both date and ID because multiple orders can have the same
	 * date_updated timestamp (e.g., bulk operations, imports). Without tracking
	 * the ID, we would endlessly reprocess orders at the same timestamp when
	 * the batch size is smaller than the number of orders at that timestamp.
	 *
	 * @var string
	 */
	const LAST_PROCESSED_ORDER_DATE_OPTION = 'woocommerce_admin_scheduler_last_processed_order_modified_date';

	/**
	 * Option name for storing the last processed order ID.
	 *
	 * Used in conjunction with LAST_PROCESSED_ORDER_DATE_OPTION to handle
	 * cases where multiple orders have the same date_updated timestamp.
	 * Query pattern: WHERE (date > last_date) OR (date = last_date AND id > last_id)
	 *
	 * @var string
	 */
	const LAST_PROCESSED_ORDER_ID_OPTION = 'woocommerce_admin_scheduler_last_processed_order_id';

	/**
	 * Option name for storing whether to enable scheduled order import.
	 *
	 * @var string
	 */
	const SCHEDULED_IMPORT_OPTION = 'woocommerce_analytics_scheduled_import';

	/**
	 * Option holding the creation date and ID of the last order or refund a skip-existing import claimed.
	 */
	private const IMPORT_CURSOR_OPTION = 'woocommerce_admin_import_orders_cursor';

	/**
	 * Skip reason: the record is not an order or refund with an ID and creation date.
	 */
	private const SKIP_NOT_TRACKED = 'not_tracked';

	/**
	 * Skip reason: the record is a test order (e.g., WCPay test mode).
	 */
	private const SKIP_TEST_ORDER = 'test_order';

	/**
	 * Skip reason: the `woocommerce_analytics_orders_import_where_clauses` conditions exclude the record.
	 */
	private const SKIP_EXCLUDED = 'excluded';

	/**
	 * Skip reason: the exclusion check failed, so whether the record is excluded is unknown.
	 */
	private const SKIP_EXCLUSION_CHECK_FAILED = 'exclusion_check_failed';

	/**
	 * Skip reason: the record is trashed and Analytics does not hold it yet.
	 */
	private const SKIP_TRASHED = 'trashed';

	/**
	 * Legacy option name before the rename in 10.5.0.
	 *
	 * Used as a fallback during upgrades before the migration routine runs.
	 * The old option stored inverted semantics: 'yes' = immediate, 'no' = scheduled.
	 *
	 * @var string
	 */
	const LEGACY_IMMEDIATE_IMPORT_OPTION = 'woocommerce_analytics_immediate_import';

	/**
	 * Default value for the scheduled import option.
	 *
	 * @var string
	 */
	const SCHEDULED_IMPORT_OPTION_DEFAULT_VALUE = 'no';

	/**
	 * Action name for the order batch import.
	 *
	 * @var string
	 */
	const PROCESS_PENDING_ORDERS_BATCH_ACTION = 'process_pending_batch';

	/**
	 * Option name for storing order IDs that failed analytics import.
	 *
	 * The skip-and-advance behavior in process_pending_batch() means a failing
	 * order is excluded from analytics. The IDs are persisted here so the
	 * "Import historical data" UI can surface them and offer a targeted retry.
	 *
	 * Shape: array( 'ids' => int[], 'overflow' => int ). 'overflow' counts IDs
	 * dropped because the list reached FAILED_ORDER_IMPORTS_CAP.
	 *
	 * Updates to this option are best-effort, not atomic: a concurrent
	 * read-modify-write (e.g. the batch processor recording a failure while a
	 * retry request prunes an ID) can lose one of the writes. This is accepted
	 * because the list is advisory and self-healing — a stale ID is cleared on
	 * the order's next successful import, and every failure is also logged to
	 * the 'wc-analytics-order-import' source. If stronger guarantees are ever
	 * needed, store each failed ID as its own row instead.
	 *
	 * @var string
	 */
	const FAILED_ORDER_IMPORTS_OPTION = 'woocommerce_admin_analytics_failed_order_imports';

	/**
	 * Maximum number of failed order IDs to store.
	 *
	 * @var int
	 */
	const FAILED_ORDER_IMPORTS_CAP = 1000;

	/**
	 * Attach order lookup update hooks.
	 *
	 * @internal
	 */
	public static function init() {
		// Activate WC_Order extension.
		\Automattic\WooCommerce\Admin\Overrides\Order::add_filters();
		\Automattic\WooCommerce\Admin\Overrides\OrderRefund::add_filters();

		if ( self::is_scheduled_import_enabled() ) {
			// Schedule recurring batch processor.
			add_action( 'action_scheduler_ensure_recurring_actions', array( __CLASS__, 'schedule_recurring_batch_processor' ) );
		} else {
			// Schedule import immediately on order create/update/delete.
			add_action( 'woocommerce_update_order', array( __CLASS__, 'possibly_schedule_import' ) );
			add_filter( 'woocommerce_create_order', array( __CLASS__, 'possibly_schedule_import' ) );
			add_action( 'woocommerce_refund_created', array( __CLASS__, 'possibly_schedule_import' ) );
			add_action( 'woocommerce_schedule_import', array( __CLASS__, 'possibly_schedule_import' ) );

			// Trash and untrash bypass woocommerce_update_order. CPT emits both the Woo
			// and the post hooks for one operation, so each handler takes a single store.
			add_action( 'woocommerce_trash_order', array( __CLASS__, 'maybe_schedule_import_on_trash' ) );
			add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'maybe_schedule_import_on_untrash' ), 10, 2 );
			add_action( 'trashed_post', array( __CLASS__, 'maybe_schedule_import_on_post_trash_change' ) );
			add_action( 'untrashed_post', array( __CLASS__, 'maybe_schedule_import_on_post_trash_change' ) );
		}

		// Watch for changes to the scheduled import option.
		add_action( 'add_option_' . self::SCHEDULED_IMPORT_OPTION, array( __CLASS__, 'handle_scheduled_import_option_added' ), 10, 2 );
		add_action( 'update_option_' . self::SCHEDULED_IMPORT_OPTION, array( __CLASS__, 'handle_scheduled_import_option_change' ), 10, 2 );
		add_action( 'delete_option', array( __CLASS__, 'handle_scheduled_import_option_before_delete' ), 10, 1 );

		// Stop the recurring import as soon as Analytics is turned off, nothing handles it after that.
		add_action( 'update_option_' . Analytics::TOGGLE_OPTION_NAME, array( __CLASS__, 'handle_analytics_option_change' ), 10, 2 );
		add_action( 'add_option_' . Analytics::TOGGLE_OPTION_NAME, array( __CLASS__, 'handle_analytics_option_added' ), 10, 2 );

		OrdersStatsDataStore::init();
		CouponsDataStore::init();
		ProductsDataStore::init();
		TaxesDataStore::init();
		OrderDataStore::init();

		parent::init();
	}

	/**
	 * Add customer dependencies.
	 *
	 * @internal
	 * @return array
	 */
	public static function get_dependencies() {
		return array(
			'import_batch_init' => \Automattic\WooCommerce\Internal\Admin\Schedulers\CustomersScheduler::get_action( 'import_batch_init' ),
		);
	}

	/**
	 * Get all available scheduling actions.
	 * Extends parent to add the new batch processor action.
	 *
	 * @internal
	 * @return array
	 */
	public static function get_scheduler_actions() {
		return array_merge(
			parent::get_scheduler_actions(),
			array(
				self::PROCESS_PENDING_ORDERS_BATCH_ACTION => 'wc-admin_process_pending_orders_batch',
			)
		);
	}

	/**
	 * Get batch sizes for OrdersScheduler actions.
	 *
	 * @internal
	 * @return array
	 */
	public static function get_batch_sizes() {
		return array_merge(
			parent::get_batch_sizes(),
			array(
				self::PROCESS_PENDING_ORDERS_BATCH_ACTION => 100,
			)
		);
	}

	/**
	 * Queue the imports into multiple batches, so a skip-existing import starts from the oldest order.
	 *
	 * @internal
	 * @param integer|boolean $days Number of days to import.
	 * @param boolean         $skip_existing Skip existing records.
	 * @return void
	 */
	public static function import_batch_init( $days, $skip_existing ) {
		delete_option( self::IMPORT_CURSOR_OPTION );
		parent::import_batch_init( $days, $skip_existing );
	}

	/**
	 * Get the order/refund IDs and total count that need to be synced.
	 *
	 * @internal
	 * @param int      $limit Number of records to retrieve.
	 * @param int      $page  Page number.
	 * @param int|bool $days Number of days prior to current date to limit search results.
	 * @param bool     $skip_existing Skip already imported orders.
	 */
	public static function get_items( $limit = 10, $page = 1, $days = false, $skip_existing = false ) {
		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			return self::get_items_from_orders_table( $limit, $page, $days, $skip_existing );
		} else {
			return self::get_items_from_posts_table( $limit, $page, $days, $skip_existing );
		}
	}

	/**
	 * Helper method to ger order/refund IDS and total count that needs to be synced.
	 *
	 * @internal
	 * @param int        $limit Number of records to retrieve.
	 * @param int        $page  Page number.
	 * @param int|bool   $days Number of days prior to current date to limit search results.
	 * @param bool       $skip_existing Skip already imported orders.
	 * @param array|null $after Creation date and ID to read after, skipping the count, or null to count the records first.
	 *
	 * @return object{total: int, ids: array, last: array|null} Total count (0 when $after is given), IDs, and the creation date and ID of the last record (null when there are none).
	 */
	private static function get_items_from_posts_table( $limit, $page, $days, $skip_existing, ?array $after = null ) {
		global $wpdb;
		$where_clause = '';
		$offset       = $page > 1 ? ( $page - 1 ) * $limit : 0;

		if ( is_int( $days ) ) {
			$days_ago      = gmdate( 'Y-m-d 00:00:00', time() - ( DAY_IN_SECONDS * $days ) );
			$where_clause .= " AND post_date_gmt >= '{$days_ago}'";
		}

		if ( $skip_existing ) {
			$where_clause .= " AND NOT EXISTS (
				SELECT 1 FROM {$wpdb->prefix}wc_order_stats
				WHERE {$wpdb->prefix}wc_order_stats.order_id = {$wpdb->posts}.ID
			)";
		}

		$where_clause .= self::get_import_where_clause( $wpdb->posts );

		$count = 0;
		if ( null === $after ) {
			$count = absint(
				$wpdb->get_var(
					"SELECT COUNT(*) FROM {$wpdb->posts}
					WHERE post_type IN ( 'shop_order', 'shop_order_refund' )
					AND post_status NOT IN ( 'wc-auto-draft', 'auto-draft', 'trash' )
					{$where_clause}" // phpcs:ignore unprepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared SQL ok.
				)
			);
			if ( self::log_last_db_error( 'Could not count the orders to import' ) ) {
				return self::get_items_result( 0, array() );
			}
		}

		$where_clause .= self::get_after_clause( 'post_date_gmt', 'ID', $after );

		$rows = $count || $after ? $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_date_gmt FROM {$wpdb->posts}
				WHERE post_type IN ( 'shop_order', 'shop_order_refund' )
				AND post_status NOT IN ( 'wc-auto-draft', 'auto-draft', 'trash' )
				{$where_clause}
				ORDER BY post_date_gmt ASC, ID ASC
				LIMIT %d
				OFFSET %d",
				$limit,
				$offset
			),
			ARRAY_N
		) : array(); // phpcs:ignore unprepared SQL ok.
		self::log_last_db_error( 'Could not query orders to import' );

		return self::get_items_result( $count, $rows );
	}

	/**
	 * Helper method to ger order/refund IDS and total count that needs to be synced from HPOS.
	 *
	 * @internal
	 * @param int        $limit Number of records to retrieve.
	 * @param int        $page  Page number.
	 * @param int|bool   $days Number of days prior to current date to limit search results.
	 * @param bool       $skip_existing Skip already imported orders.
	 * @param array|null $after Creation date and ID to read after, skipping the count, or null to count the records first.
	 *
	 * @return object{total: int, ids: array, last: array|null} Total count (0 when $after is given), IDs, and the creation date and ID of the last record (null when there are none).
	 */
	private static function get_items_from_orders_table( $limit, $page, $days, $skip_existing, ?array $after = null ) {
		global $wpdb;
		$where_clause = '';
		$offset       = $page > 1 ? ( $page - 1 ) * $limit : 0;
		$order_table  = OrdersTableDataStore::get_orders_table_name();

		if ( is_int( $days ) ) {
			$days_ago      = gmdate( 'Y-m-d 00:00:00', time() - ( DAY_IN_SECONDS * $days ) );
			$where_clause .= " AND orders.date_created_gmt >= '{$days_ago}'";
		}

		if ( $skip_existing ) {
			$where_clause .= "AND NOT EXiSTS (
					SELECT 1 FROM {$wpdb->prefix}wc_order_stats
					WHERE {$wpdb->prefix}wc_order_stats.order_id = orders.id
					)
				";
		}

		$where_clause .= self::get_import_where_clause( 'orders' );

		$count = 0;
		if ( null === $after ) {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The orders table name comes from the data store.
			$count = absint(
				$wpdb->get_var(
					"
SELECT COUNT(*) FROM {$order_table} AS orders
WHERE type in ( 'shop_order', 'shop_order_refund' )
AND status NOT IN ( 'wc-auto-draft', 'trash', 'auto-draft' )
{$where_clause}
"
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( self::log_last_db_error( 'Could not count the orders to import' ) ) {
				return self::get_items_result( 0, array() );
			}
		}

		$where_clause .= self::get_after_clause( 'orders.date_created_gmt', 'orders.id', $after );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The orders table name comes from the data store.
		$rows = $count || $after ? $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, date_created_gmt FROM {$order_table} AS orders
				WHERE type IN ( 'shop_order', 'shop_order_refund' )
				AND status NOT IN ( 'wc-auto-draft', 'auto-draft', 'trash' )
				{$where_clause}
				ORDER BY date_created_gmt ASC, id ASC
				LIMIT %d
				OFFSET %d",
				$limit,
				$offset
			),
			ARRAY_N
		) : array();
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		self::log_last_db_error( 'Could not query orders to import' );

		return self::get_items_result( $count, $rows );
	}

	/**
	 * Get the SQL condition that keeps the records sorted after a creation date and ID.
	 *
	 * @param string     $date_column Creation date column.
	 * @param string     $id_column   ID column.
	 * @param array|null $after       Creation date and ID, or null for no condition.
	 * @return string
	 */
	private static function get_after_clause( string $date_column, string $id_column, ?array $after ): string {
		global $wpdb;

		if ( null === $after ) {
			return '';
		}

		list( $date, $id ) = $after;
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Column names are fixed by the callers.
		// HPOS creation dates can be NULL, and MySQL sorts NULL first.
		$clause = null === $date
			? $wpdb->prepare( " AND ( {$date_column} IS NOT NULL OR {$id_column} > %d )", $id )
			: $wpdb->prepare( " AND ( {$date_column} > %s OR ( {$date_column} = %s AND {$id_column} > %d ) )", $date, $date, $id );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return $clause;
	}

	/**
	 * Build the get_items() result from the count and the ID and creation date rows.
	 *
	 * @param int   $total Total count.
	 * @param array $rows  ID and creation date of each record, in import order.
	 * @return object{total: int, ids: array, last: array|null}
	 */
	private static function get_items_result( int $total, array $rows ): object {
		$last = end( $rows );

		return (object) array(
			'total' => $total,
			'ids'   => array_column( $rows, 0 ),
			'last'  => $last ? array( $last[1], (int) $last[0] ) : null,
		);
	}

	/**
	 * Get total number of rows imported.
	 *
	 * @internal
	 */
	public static function get_total_imported() {
		global $wpdb;
		return $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_order_stats" );
	}

	/**
	 * Schedule this import if the post is an order or refund.
	 * Note: This method is only called when scheduled import is disabled
	 * (immediate mode). Otherwise, orders are processed in batches periodically.
	 *
	 * @param int $order_id Post ID.
	 *
	 * @internal
	 * @returns int The order id
	 */
	public static function possibly_schedule_import( $order_id ) {
		if ( self::is_scheduled_import_enabled() ) {
			return $order_id;
		}

		if ( ! OrderUtil::is_order( $order_id, array( 'shop_order' ) ) && 'woocommerce_refund_created' !== current_filter() && 'woocommerce_schedule_import' !== current_filter() ) {
			return $order_id;
		}

		self::schedule_action( 'import', array( $order_id ) );
		return $order_id;
	}

	/**
	 * Imports a single order or refund to update lookup tables for.
	 * An order whose stats or tax lookup rows could not be written, or whose exclusion check fails, stays on
	 * the failed imports list.
	 *
	 * @internal
	 * @param int $order_id Order or refund ID.
	 * @return void
	 */
	public static function import( $order_id ) {
		$order = wc_get_order( $order_id );

		// If the order isn't found for some reason, skip the sync.
		if ( ! $order ) {
			return;
		}

		$skip_reason = self::get_import_skip_reason( $order );
		if ( self::SKIP_TEST_ORDER === $skip_reason ) {
			wc_get_logger()->debug(
				sprintf( 'Skipping test order #%d from analytics import.', $order_id ),
				array( 'source' => 'wc-analytics-order-import' )
			);
		} elseif ( self::SKIP_EXCLUSION_CHECK_FAILED === $skip_reason ) {
			// The exclusion is unknown, so neither import the record nor drop it: keep it on the list
			// Analytics settings retries.
			self::record_failed_order_import( $order_id );
		} elseif ( self::SKIP_EXCLUDED === $skip_reason ) {
			// The record is excluded, so drop it from the list Analytics settings retries.
			self::clear_failed_order_import( $order_id );
		}
		if ( null !== $skip_reason ) {
			return;
		}

		$type = $order->get_type();

		$stats_synced = OrdersStatsDataStore::sync_order( $order_id );
		ProductsDataStore::sync_order_products( $order_id );
		CouponsDataStore::sync_order_coupons( $order_id );
		$taxes_synced = TaxesDataStore::sync_order_taxes( $order_id );
		CustomersDataStore::sync_order_customer( $order_id );

		if ( 'shop_order' === $type ) {
			$order_refunds = $order->get_refunds();

			foreach ( $order_refunds as $refund ) {
				OrdersStatsDataStore::sync_order( $refund->get_id() );
			}
		}

		ReportsCache::invalidate();

		// A stats or tax sync that did not land leaves the order holding the rows it came in with,
		// so the import did not finish and the order stays on the list Analytics settings retries
		// over. Only these syncs are read: the other stores return false for writes that changed no
		// rows as well, so their return value does not tell a failure from an order that was
		// already up to date.
		if ( false === $stats_synced || false === $taxes_synced ) {
			self::record_failed_order_import( $order_id );
		} else {
			self::clear_failed_order_import( $order_id );
		}

		/**
		 * Fires after an order or refund has been imported into Analytics lookup tables
		 * and the reports cache has been invalidated.
		 *
		 * @since 10.3.0
		 * @param int $order_id Order or refund ID.
		 */
		do_action( 'woocommerce_order_scheduler_after_import_order', $order_id );
	}

	/**
	 * Get why the import would skip an order or refund, so code that builds Analytics rows outside it applies the same rules.
	 *
	 * @internal
	 *
	 * @since 11.5.0
	 *
	 * @param \WC_Abstract_Order $order Order or refund.
	 * @return string|null The skip reason, or null when the import stores the record.
	 */
	public static function get_import_skip_reason( \WC_Abstract_Order $order ): ?string {
		$type = $order->get_type();
		if ( ( 'shop_order' !== $type && 'shop_order_refund' !== $type ) || ! $order->get_id() || ! $order->get_date_created() ) {
			return self::SKIP_NOT_TRACKED;
		}

		if ( self::is_test_order( $order ) ) {
			return self::SKIP_TEST_ORDER;
		}

		$excluded = self::is_excluded_from_import( (int) $order->get_id() );
		if ( null === $excluded ) {
			return self::SKIP_EXCLUSION_CHECK_FAILED;
		}
		if ( $excluded ) {
			return self::SKIP_EXCLUDED;
		}

		// Importing a trashed record Analytics does not hold yet would create a wc_customer_lookup row via
		// Order::get_report_customer_id() that nothing removes while the order stays trashed. Records trashed
		// after being imported keep their stats row, so their status still syncs.
		if ( OrderStatus::TRASH === $order->get_status() && ! self::has_order_stats_row( (int) $order->get_id() ) ) {
			return self::SKIP_TRASHED;
		}

		return null;
	}

	/**
	 * Claim the next orders and refunds without an order stats row, after the last ones this run claimed.
	 *
	 * Records import() leaves out (test orders, for example) stay behind the claim position. It is read and moved
	 * with direct queries: a long-lived runner's option cache can hold an outdated copy, and the conditional
	 * update lets only one batch claim each position when several runners import at once.
	 *
	 * @since 11.5.0
	 *
	 * @param int      $batch_size Batch size.
	 * @param int|bool $days       Number of days to import.
	 * @return array Order and refund IDs.
	 */
	protected static function get_skip_existing_batch( int $batch_size, $days ): array {
		global $wpdb;

		$attempts = 10;
		for ( $attempt = 0; $attempt < $attempts; $attempt++ ) {
			$stored = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::IMPORT_CURSOR_OPTION ) );
			if ( self::log_last_db_error( 'Could not read the import position' ) ) {
				return array();
			}

			$decoded = is_string( $stored ) ? json_decode( $stored, true ) : null;
			// No stored position reads from the start: a NULL date sorts first and every ID is above 0.
			$after = is_array( $decoded ) && isset( $decoded[1] ) ? array( $decoded[0] ?? null, (int) $decoded[1] ) : array( null, 0 );
			$items = OrderUtil::custom_orders_table_usage_is_enabled()
				? self::get_items_from_orders_table( $batch_size, 1, $days, true, $after )
				: self::get_items_from_posts_table( $batch_size, 1, $days, true, $after );
			if ( ! $items->last ) {
				return array();
			}

			$next    = wp_json_encode( $items->last );
			$claimed = null === $stored
				? $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'off' )", self::IMPORT_CURSOR_OPTION, $next ) )
				: $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $next, self::IMPORT_CURSOR_OPTION, $stored ) );
			if ( 1 === $claimed ) {
				return $items->ids;
			}
			self::log_last_db_error( 'Could not claim the next orders to import' );
		}

		wc_get_logger()->warning(
			sprintf( 'Could not claim the next orders to import after %d attempts. If orders are missing from Analytics, import historical data again.', $attempts ),
			array( 'source' => 'wc-analytics-order-import' )
		);
		return array();
	}

	/**
	 * Check whether an order or refund already has a row in the order stats table.
	 *
	 * @param int $order_id Order or refund ID.
	 * @return bool
	 */
	private static function has_order_stats_row( $order_id ): bool {
		global $wpdb;

		$table_name = OrdersStatsDataStore::get_db_table_name();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT order_id FROM {$table_name} WHERE order_id = %d LIMIT 1", $order_id ) );
	}

	/**
	 * Schedule an analytics import when a CPT-based order is trashed or untrashed.
	 *
	 * The CPT admin UI trashes via wp_trash_post(), which fires no Woo-side signal.
	 * HPOS has its own handlers, so it is skipped here to avoid a duplicate import.
	 *
	 * @internal
	 * @since 11.1.0
	 * @param int $post_id Post ID.
	 */
	public static function maybe_schedule_import_on_post_trash_change( $post_id ): void {
		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			return;
		}

		self::possibly_schedule_import( $post_id );
	}

	/**
	 * Schedule an analytics import when an HPOS order is trashed.
	 *
	 * CPT fires this hook too, on top of trashed_post, so it is handled there instead.
	 *
	 * @internal
	 * @since 11.1.0
	 * @param int $order_id Order ID.
	 */
	public static function maybe_schedule_import_on_trash( $order_id ): void {
		if ( ! OrderUtil::custom_orders_table_usage_is_enabled() ) {
			return;
		}

		self::possibly_schedule_import( $order_id );
	}

	/**
	 * Driven off the status transition rather than woocommerce_untrash_order, which
	 * fires before the restored status is saved — so an import running synchronously
	 * would record wc-trash, and nothing corrects it because the data store suppresses
	 * woocommerce_update_order for trash transitions.
	 *
	 * CPT reaches this via its own save, so it is handled by untrashed_post instead.
	 *
	 * @internal
	 * @since 11.1.0
	 * @param int    $order_id    Order ID.
	 * @param string $from_status Status the order transitioned from.
	 */
	public static function maybe_schedule_import_on_untrash( $order_id, $from_status ): void {
		if ( OrderStatus::TRASH !== $from_status ) {
			return;
		}

		if ( ! OrderUtil::custom_orders_table_usage_is_enabled() ) {
			return;
		}

		self::possibly_schedule_import( $order_id );
	}

	/**
	 * Schedule recurring batch processor for order imports.
	 *
	 * @internal
	 */
	public static function schedule_recurring_batch_processor() {
		$action_hook = self::get_action( self::PROCESS_PENDING_ORDERS_BATCH_ACTION );
		if ( null === $action_hook ) {
			return;
		}
		// Match empty args only: one-off batches (catch-up, continuation) share this hook and must not count as the recurring import.
		if ( ActionSchedulerUtil::has_scheduled_action( $action_hook, array() ) ) {
			return;
		}

		// A queued or running one-off batch already imports up to now. Starting the recurring import too would run two chains on one cursor and import orders twice.
		$interval = self::get_import_interval();
		$start    = self::has_active_one_off_batch() ? time() + $interval : time();

		ActionSchedulerUtil::schedule_recurring( $start, $interval, $action_hook, array(), static::$group ?? '', true );
	}

	/**
	 * Whether a one-off import batch (catch-up or continuation) is queued or running.
	 *
	 * @internal
	 * @since 11.5.0
	 * @return bool
	 */
	public static function has_active_one_off_batch(): bool {
		$action_hook = self::get_action( self::PROCESS_PENDING_ORDERS_BATCH_ACTION );
		if ( null === $action_hook ) {
			return false;
		}

		$active_actions = WC()->queue()->search(
			array(
				'hook'     => $action_hook,
				'status'   => array( \ActionScheduler_Store::STATUS_PENDING, \ActionScheduler_Store::STATUS_RUNNING ),
				'group'    => (string) static::$group,
				'per_page' => 10,
			)
		);
		foreach ( $active_actions as $action ) {
			// Only batches with a cursor count: a (null, null) catch-up queued by an older version runs as the recurring import and would otherwise skip itself.
			if ( isset( $action->get_args()[0] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Unschedule the recurring batch processor for order imports.
	 *
	 * @internal
	 */
	public static function unschedule_recurring_batch_processor(): void {
		$action_hook = self::get_action( self::PROCESS_PENDING_ORDERS_BATCH_ACTION );
		if ( null !== $action_hook ) {
			as_unschedule_all_actions( $action_hook, array(), static::$group ?? '' );
		}
	}

	/**
	 * Unschedule the recurring batch processor when Analytics is disabled, and schedule it again when it is enabled.
	 *
	 * @internal
	 * @param mixed $old_value The old value of the option.
	 * @param mixed $new_value The new value of the option.
	 * @return void
	 */
	public static function handle_analytics_option_change( $old_value, $new_value ): void {
		if ( 'no' === $new_value ) {
			self::unschedule_recurring_batch_processor();
		} elseif ( 'yes' === $new_value && ! Features::is_analytics_disabled_by_legacy_filters() && self::is_scheduled_import_enabled() ) {
			self::schedule_recurring_batch_processor();
		}
	}

	/**
	 * Unschedule the recurring batch processor when Analytics is first saved as disabled.
	 *
	 * A missing option means Analytics is on, so saving 'no' adds the option and skips the update hook.
	 *
	 * @internal
	 * @param string $option The option name.
	 * @param mixed  $value  The option value.
	 * @return void
	 */
	public static function handle_analytics_option_added( $option, $value ): void {
		unset( $option );
		self::handle_analytics_option_change( null, $value );
	}

	/**
	 * Handle changes to the scheduled import option.
	 *
	 * When switching from scheduled to immediate import,
	 * we need to run a final catchup batch to ensure no orders are missed.
	 *
	 * When switching from immediate to scheduled import,
	 * we need to reschedule the recurring batch processor.
	 *
	 * @internal
	 * @param mixed $old_value The old value of the option.
	 * @param mixed $new_value The new value of the option.
	 * @return void
	 */
	public static function handle_scheduled_import_option_change( $old_value, $new_value ) {
		// If switching from scheduled to immediate import.
		if ( 'yes' === $old_value && 'no' === $new_value ) {
			self::unschedule_recurring_batch_processor();

			// Schedule an immediate catchup batch to process all orders up to now.
			// It carries the current cursor: switching back to scheduled resets the cursor, possibly before this batch runs.
			$cursor_date = get_option( self::LAST_PROCESSED_ORDER_DATE_OPTION );
			$cursor      = is_string( $cursor_date ) && '' !== $cursor_date
				? array( $cursor_date, (int) get_option( self::LAST_PROCESSED_ORDER_ID_OPTION, 0 ) )
				: array( self::get_default_cursor_date(), 0 );
			self::schedule_action( self::PROCESS_PENDING_ORDERS_BATCH_ACTION, $cursor );
		} elseif ( 'no' === $old_value && 'yes' === $new_value ) {
			// Switching from immediate to scheduled import.
			// Set the last processed order date to now with 1 minute buffer to ensure no orders are missed.
			self::save_cursor( gmdate( 'Y-m-d H:i:s', time() - MINUTE_IN_SECONDS ), 0 );

			// Schedule the recurring batch processor.
			self::schedule_recurring_batch_processor();
		}
	}

	/**
	 * Handle addition of the scheduled import option.
	 *
	 * @internal
	 * @param string $option_name The name of the option that was added.
	 * @param string $value The value of the option that was added.
	 *
	 * @return void
	 */
	public static function handle_scheduled_import_option_added( $option_name, $value ) {
		if ( self::SCHEDULED_IMPORT_OPTION !== $option_name ) {
			return;
		}

		self::handle_scheduled_import_option_change( self::SCHEDULED_IMPORT_OPTION_DEFAULT_VALUE, $value );
	}

	/**
	 * Handle deletion of the scheduled import option.
	 *
	 * @internal
	 * @param string $option_name The name of the option that was deleted.
	 *
	 * @return void
	 */
	public static function handle_scheduled_import_option_before_delete( $option_name ) {
		if ( self::SCHEDULED_IMPORT_OPTION !== $option_name ) {
			return;
		}

		self::handle_scheduled_import_option_change(
			get_option( self::SCHEDULED_IMPORT_OPTION, self::SCHEDULED_IMPORT_OPTION_DEFAULT_VALUE ),
			self::SCHEDULED_IMPORT_OPTION_DEFAULT_VALUE,
		);
	}

	/**
	 * Process pending orders in batch.
	 *
	 * This method queries for orders updated since the last cursor position
	 * (compound cursor: date + ID) and imports them into the analytics tables.
	 * With a cursor it is a one-off batch (catch-up or continuation), which retries while an import is running;
	 * without one it is the recurring import, which skips while any import or one-off batch is active.
	 *
	 * @internal
	 * @param string|null $cursor_date Cursor date in 'Y-m-d H:i:s' format. Orders after this date will be processed. Null for the recurring import, which reads the cursor from the options.
	 * @param int|null    $cursor_id   Cursor order ID, combined with $cursor_date. Null for the recurring import.
	 * @return void
	 */
	public static function process_pending_batch( $cursor_date = null, $cursor_id = null ) {
		$logger  = wc_get_logger();
		$context = array( 'source' => 'wc-analytics-order-import' );

		// Nothing reruns a one-off batch, so it retries while an import is running rather than skipping. Queued imports do not block it.
		$is_one_off = null !== $cursor_date;
		if ( $is_one_off ? self::has_import_running() : self::is_importing() ) {
			$action_hook = self::get_action( self::PROCESS_PENDING_ORDERS_BATCH_ACTION );
			if ( $is_one_off && null !== $action_hook ) {
				$retry_id = ActionSchedulerUtil::schedule_single( time() + MINUTE_IN_SECONDS, $action_hook, array( $cursor_date, $cursor_id ), static::$group ?? '' );
				if ( 0 === $retry_id ) {
					$logger->error( sprintf( 'Could not schedule a retry of the batch. Orders after %s (ID: %d) were not imported.', $cursor_date, (int) $cursor_id ), $context );
					return;
				}

				$logger->info( 'Import is already in progress, retrying the batch in a minute.', $context );
				return;
			}

			$logger->info( 'Import is already in progress, skipping batch import.', $context );
			return;
		}

		// A pending or running one-off batch covers the same orders, so running now would import them twice.
		if ( ! $is_one_off && self::has_active_one_off_batch() ) {
			$logger->info( 'A catch-up or continuation batch is still importing, skipping this scheduled run.', $context );
			return;
		}

		// Load cursor position from options if not provided.
		// If the cursor date is not provided, use the last 24 hours as the default since `action_scheduler_ensure_recurring_actions` runs daily so 24 hours is enough.
		$default_cursor_date = self::get_default_cursor_date();
		$cursor_date         = $cursor_date ?? get_option( self::LAST_PROCESSED_ORDER_DATE_OPTION, $default_cursor_date );
		$cursor_id           = $cursor_id ?? (int) get_option( self::LAST_PROCESSED_ORDER_ID_OPTION, 0 );

		// Validate cursor date.
		if ( ! $cursor_date || ! strtotime( $cursor_date ) ) {
			$logger->error( 'Invalid cursor date: ' . $cursor_date, $context );
			$cursor_date = $default_cursor_date;
		}

		$batch_size = self::get_batch_size( self::PROCESS_PENDING_ORDERS_BATCH_ACTION );

		$logger->info(
			sprintf( 'Starting batch import. Cursor: %s (ID: %d), batch size: %d', $cursor_date, $cursor_id, $batch_size ),
			$context
		);

		$start_time = microtime( true );

		// Get orders updated since the cursor position.
		$orders = self::get_orders_since( $cursor_date, $cursor_id, $batch_size );

		// A failed query (a broken import conditions filter, say) also returns an empty result.
		// Leave the cursor where it is so the batch is retried once the cause is fixed.
		if ( self::log_last_db_error( 'Could not query orders to import, leaving the cursor unchanged' ) ) {
			return;
		}

		if ( empty( $orders ) ) {
			$logger->info( 'No orders to process', $context );
			// Update the cursor position to the start time of the batch so that the next batch will start from that point.
			self::save_cursor( gmdate( 'Y-m-d H:i:s', (int) $start_time ), 0 );
			return;
		}

		$orders_count    = count( $orders );
		$processed_count = 0;
		foreach ( $orders as $order ) {
			try {
				self::import( $order->id );
				++$processed_count;

				// Advance cursor after each successful import. Since orders are sorted by
				// date ASC, id ASC, we can simply overwrite with the current order's values.
				$cursor_date = $order->date_updated_gmt;
				$cursor_id   = $order->id;
			} catch ( \Throwable $e ) {
				// Log the failure and advance the cursor past the failing order so that
				// it is skipped on the next run rather than blocking the entire pipeline.
				static::log_import_error( $order->id, $e, $context );
				static::record_failed_order_import( $order->id );
				$cursor_date = $order->date_updated_gmt;
				$cursor_id   = $order->id;
			}
		}

		// Save the updated cursor position.
		self::save_cursor( $cursor_date, (int) $cursor_id );

		$elapsed_time = microtime( true ) - $start_time;
		$logger->info(
			sprintf(
				'Batch import completed. Processed: %d/%d orders in %.2f seconds. Cursor: %s (ID: %d)',
				$processed_count,
				$orders_count,
				$elapsed_time,
				$cursor_date,
				$cursor_id
			),
			$context
		);

		// If we fetched a full batch, there might be more orders to process.
		// Use the fetched count rather than successful count so that skipped
		// failing orders do not suppress scheduling of the next batch.
		if ( $orders_count === $batch_size ) {
			$logger->info( 'Full batch processed, scheduling next batch', $context );
			self::schedule_action(
				'process_pending_batch',
				array( $cursor_date, $cursor_id )
			);
		}
	}

	/**
	 * Cursor date used when no import has recorded one yet: the last 24 hours.
	 *
	 * @return string Date in 'Y-m-d H:i:s' format, GMT.
	 */
	private static function get_default_cursor_date(): string {
		return gmdate( 'Y-m-d H:i:s', strtotime( '-24 hours' ) );
	}

	/**
	 * Save the import cursor.
	 *
	 * The ID goes first: a reader between the two writes then gets the old date with the new ID, which at worst re-imports orders, instead of the new date with the old ID, which can skip one.
	 *
	 * @param string $cursor_date Cursor date in 'Y-m-d H:i:s' format, GMT.
	 * @param int    $cursor_id   Cursor order ID.
	 */
	private static function save_cursor( string $cursor_date, int $cursor_id ): void {
		update_option( self::LAST_PROCESSED_ORDER_ID_OPTION, $cursor_id, false );
		update_option( self::LAST_PROCESSED_ORDER_DATE_OPTION, $cursor_date, false );
	}

	/**
	 * Get the import interval.
	 *
	 * @internal
	 * @return int The import interval in seconds.
	 */
	public static function get_import_interval() {
		/**
		 * Filter the analytics import interval.
		 *
		 * @since 10.4.0
		 * @param int $interval The import interval in seconds. Default is 12 hours.
		 */
		$interval = apply_filters( 'woocommerce_analytics_import_interval', 12 * HOUR_IN_SECONDS );
		$seconds  = is_numeric( $interval ) && is_finite( (float) $interval ) && $interval <= PHP_INT_MAX ? (int) $interval : 0;

		if ( $seconds < 1 ) {
			wc_doing_it_wrong( __METHOD__, 'The woocommerce_analytics_import_interval filter must return a positive number of seconds; the 12 hour default was used.', '11.4.0' );
			return 12 * HOUR_IN_SECONDS;
		}

		return $seconds;
	}

	/**
	 * Get orders updated since the specified cursor position.
	 *
	 * Uses a compound cursor (date + ID) to handle cases where multiple orders
	 * have the same timestamp. This ensures we can paginate through orders reliably
	 * even when batch_size < number of orders at the same timestamp.
	 *
	 * @internal
	 * @param string $cursor_date Cursor date in 'Y-m-d H:i:s' format.
	 * @param int    $cursor_id   Cursor order ID.
	 * @param int    $limit       Number of orders to retrieve.
	 * @return array Array of objects with 'id' and 'date_updated_gmt' properties.
	 */
	private static function get_orders_since( $cursor_date, $cursor_id, $limit ) {
		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			return self::get_orders_since_from_orders_table( $cursor_date, $cursor_id, $limit );
		} else {
			return self::get_orders_since_from_posts_table( $cursor_date, $cursor_id, $limit );
		}
	}

	/**
	 * Get orders from HPOS orders table updated since the specified cursor position.
	 *
	 * Query logic uses a compound cursor (date, ID) to handle pagination when multiple
	 * orders share the same timestamp:
	 * - WHERE date > cursor_date: Get orders with newer timestamps
	 * - OR (date = cursor_date AND id > cursor_id): Continue processing same timestamp
	 *
	 * Example: With batch_size=100 and 1000 orders at '2024-01-01 10:00:00',
	 * this processes them across 10 batches without infinite loops or duplicates.
	 *
	 * @internal
	 * @param string $cursor_date Cursor date in 'Y-m-d H:i:s' format.
	 * @param int    $cursor_id   Cursor order ID.
	 * @param int    $limit       Number of orders to retrieve.
	 * @return array Array of objects with 'id' and 'date_updated_gmt' properties.
	 */
	private static function get_orders_since_from_orders_table( $cursor_date, $cursor_id, $limit ) {
		global $wpdb;
		$orders_table = OrdersTableDataStore::get_orders_table_name();
		$import_where = self::get_import_where_clause( 'orders' );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, date_updated_gmt
				FROM {$orders_table} AS orders
				WHERE type IN ('shop_order', 'shop_order_refund')
				AND status NOT IN ('wc-auto-draft', 'auto-draft')
				AND (
					date_updated_gmt > %s
					OR (date_updated_gmt = %s AND id > %d)
				)
				{$import_where}
				ORDER BY date_updated_gmt ASC, id ASC
				LIMIT %d",
				$cursor_date,
				$cursor_date,
				$cursor_id,
				$limit
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Get orders from posts table updated since the specified cursor position.
	 *
	 * Uses the same compound cursor logic as get_orders_since_from_orders_table()
	 * but queries the posts table instead of the HPOS orders table.
	 *
	 * @internal
	 * @param string $cursor_date Cursor date in 'Y-m-d H:i:s' format.
	 * @param int    $cursor_id   Cursor order ID.
	 * @param int    $limit       Number of orders to retrieve.
	 * @return array Array of objects with 'id' and 'date_updated_gmt' properties.
	 */
	private static function get_orders_since_from_posts_table( $cursor_date, $cursor_id, $limit ) {
		global $wpdb;
		$import_where = self::get_import_where_clause( $wpdb->posts );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID as id, post_modified_gmt as date_updated_gmt
				FROM {$wpdb->posts}
				WHERE post_type IN ('shop_order', 'shop_order_refund')
				AND post_status NOT IN ('wc-auto-draft', 'auto-draft')
				AND (
					post_modified_gmt > %s
					OR (post_modified_gmt = %s AND ID > %d)
				)
				{$import_where}
				ORDER BY post_modified_gmt ASC, ID ASC
				LIMIT %d",
				$cursor_date,
				$cursor_date,
				$cursor_id,
				$limit
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Check if an order is a test order that should be excluded from analytics.
	 *
	 * For refunds, the parent order is checked instead, since refunds do not
	 * carry the test mode metadata directly.
	 *
	 * @param \WC_Abstract_Order $order Order object.
	 * @return bool
	 *
	 * @since 10.7.0
	 */
	public static function is_test_order( $order ) {
		if ( ! $order instanceof \WC_Abstract_Order ) {
			return false;
		}

		// For refunds, check the parent order.
		$check_order = $order;
		if ( 'shop_order_refund' === $order->get_type() ) {
			$check_order = wc_get_order( $order->get_parent_id() );
			if ( ! $check_order instanceof \WC_Abstract_Order ) {
				return false;
			}
		}

		$is_test = 'test' === $check_order->get_meta( '_wcpay_mode' );

		/**
		 * Filter whether an order is a test order excluded from analytics.
		 *
		 * Use this filter to customize test order detection beyond the default
		 * WCPay test mode check, e.g., to exclude orders from other payment
		 * gateways' test/sandbox modes.
		 *
		 * @param bool               $is_test Whether the order is a test order.
		 * @param \WC_Abstract_Order $order   The order being checked (for refunds, this is the parent order).
		 *
		 * @since 10.7.0
		 */
		return apply_filters( 'woocommerce_analytics_is_test_order', $is_test, $check_order );
	}

	/**
	 * Build the WHERE fragment that applies the import conditions filter to an Analytics order import query.
	 *
	 * A record is kept when Analytics already holds it, so it keeps syncing, or when it passes the
	 * conditions and, for a refund, its parent is not an excluded order Analytics does not hold.
	 * Every import query shares this fragment, so what is counted is what gets imported.
	 *
	 * @param string $table_alias Table name or alias the query uses for the orders or posts table.
	 * @return string Empty string while the filter adds nothing, or a condition starting with ' AND '.
	 */
	private static function get_import_where_clause( string $table_alias ): string {
		global $wpdb;

		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$table_name = OrdersTableDataStore::get_orders_table_name();
			$columns    = array( 'id', 'type', 'parent_order_id' );
		} else {
			$table_name = $wpdb->posts;
			$columns    = array( 'ID', 'post_type', 'post_parent' );
		}
		list( $id, $type, $parent ) = $columns;

		$conditions = self::get_import_conditions( $table_alias, $table_name );
		if ( '' === $conditions ) {
			return '';
		}

		$parent_conditions = self::get_import_conditions( 'parent_order', $table_name );
		$stats_table       = OrdersStatsDataStore::get_db_table_name();

		// Some callers interpolate this fragment into $wpdb->prepare(), so a literal percent sign
		// (a LIKE pattern, say) must not read as a placeholder. $wpdb->query() restores it.
		// A parent whose conditions come out NULL counts as excluded, as it does in the per-record probe.
		return $wpdb->add_placeholder_escape(
			" AND (
				EXISTS ( SELECT 1 FROM {$stats_table} AS held WHERE held.order_id = {$table_alias}.{$id} )
				OR (
					( {$conditions} )
					AND (
						{$table_alias}.{$type} <> 'shop_order_refund'
						OR NOT EXISTS (
							SELECT 1 FROM {$table_name} AS parent_order
							WHERE parent_order.{$id} = {$table_alias}.{$parent}
							AND NOT COALESCE( ( " . ( '' === $parent_conditions ? '1' : $parent_conditions ) . " ), 0 )
							AND NOT EXISTS ( SELECT 1 FROM {$stats_table} AS parent_held WHERE parent_held.order_id = parent_order.{$id} )
						)
					)
				)
			)"
		);
	}

	/**
	 * Collect the conditions extensions add to the Analytics order import, for one table alias.
	 *
	 * @param string $table_alias Alias to prefix column names with.
	 * @param string $table_name  Table the alias stands for.
	 * @return string Empty string, or the conditions joined with AND.
	 */
	private static function get_import_conditions( string $table_alias, string $table_name ): string {
		/**
		 * Filters the SQL conditions that decide which orders and refunds Analytics imports.
		 *
		 * Each condition is a complete raw SQL expression: bind values with $wpdb->prepare() and prefix columns with
		 * $table_alias. Refund rows are checked too, so guard order-only conditions with the type column. The filter
		 * runs again with the alias `parent_order`, because a refund inherits the exclusion of its parent order.
		 * After changing the conditions, delete and re-import historical data to apply them to past records.
		 *
		 * @since 11.4.0
		 *
		 * @param string[] $clauses     SQL conditions, joined with AND. Empty by default.
		 * @param string   $table_alias Alias to prefix column names with.
		 * @param string   $table_name  The orders table under HPOS, otherwise the posts table.
		 */
		$clauses = apply_filters( 'woocommerce_analytics_orders_import_where_clauses', array(), $table_alias, $table_name );
		$clauses = array_filter(
			array_map( 'trim', array_filter( is_array( $clauses ) ? $clauses : array(), 'is_string' ) ),
			static function ( $clause ) {
				// Keep '0': it is a valid condition that excludes every record.
				return '' !== $clause;
			}
		);

		return $clauses ? '( ' . implode( ' ) AND ( ', $clauses ) . ' )' : '';
	}

	/**
	 * Whether the `woocommerce_analytics_orders_import_where_clauses` filter leaves a record out of the import.
	 *
	 * Applies the same rules as the import queries: a record Analytics already holds is never excluded,
	 * and a refund inherits the exclusion of a parent order Analytics does not hold.
	 *
	 * @internal
	 *
	 * @since 11.4.0
	 *
	 * @param int $order_id Order or refund ID.
	 * @return bool|null Whether the record is excluded, or null when the check failed (the error is logged).
	 */
	public static function is_excluded_from_import( int $order_id ): ?bool {
		global $wpdb;

		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$from        = OrdersTableDataStore::get_orders_table_name() . ' AS orders';
			$table_alias = 'orders';
			$id_column   = 'orders.id';
		} else {
			$from        = $wpdb->posts;
			$table_alias = $wpdb->posts;
			$id_column   = "{$wpdb->posts}.ID";
		}

		$where = self::get_import_where_clause( $table_alias );
		if ( '' === $where ) {
			return false;
		}

		// Evaluate the rules on the record's own row: 1 keeps it, 0 excludes it, and no row means
		// the record is not in this table, so the conditions cannot exclude it.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names and filtered SQL conditions are interpolated; the ID is prepared.
		$kept = $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE( ( 1 {$where} ), 0 ) FROM {$from} WHERE {$id_column} = %d LIMIT 1", $order_id ) );

		if ( self::log_last_db_error( "Could not check whether record #{$order_id} is excluded from the import" ) ) {
			return null;
		}

		return null !== $kept && ! (int) $kept;
	}

	/**
	 * Log the last database error, if there is one, to the import log.
	 *
	 * @param string $message What failed; the database error is appended.
	 * @return bool Whether an error was logged.
	 */
	private static function log_last_db_error( string $message ): bool {
		global $wpdb;

		if ( '' === $wpdb->last_error ) {
			return false;
		}

		wc_get_logger()->error( "{$message}: {$wpdb->last_error}", array( 'source' => 'wc-analytics-order-import' ) );

		return true;
	}

	/**
	 * Get the recorded failed order imports.
	 *
	 * @internal
	 * @since 11.0.0
	 * @return array Array with 'ids' (int[]) and 'overflow' (int) keys.
	 */
	public static function get_failed_order_imports(): array {
		$value = get_option( self::FAILED_ORDER_IMPORTS_OPTION, array() );
		if ( ! is_array( $value ) ) {
			$value = array();
		}

		return array(
			'ids'      => isset( $value['ids'] ) && is_array( $value['ids'] ) ? array_map( 'absint', $value['ids'] ) : array(),
			'overflow' => isset( $value['overflow'] ) ? absint( $value['overflow'] ) : 0,
		);
	}

	/**
	 * Record an order ID that failed analytics import.
	 *
	 * Deduplicates IDs. When the list exceeds FAILED_ORDER_IMPORTS_CAP, the
	 * oldest ID is dropped and the overflow counter is incremented.
	 *
	 * @internal
	 * @since 11.0.0
	 * @param int $order_id Order or refund ID that failed to import.
	 * @return void
	 */
	public static function record_failed_order_import( $order_id ): void {
		$order_id = absint( $order_id );
		if ( ! $order_id ) {
			return;
		}

		$failed = self::get_failed_order_imports();
		if ( in_array( $order_id, $failed['ids'], true ) ) {
			return;
		}

		$failed['ids'][] = $order_id;
		$ids_count       = count( $failed['ids'] );
		while ( $ids_count > self::FAILED_ORDER_IMPORTS_CAP ) {
			array_shift( $failed['ids'] );
			++$failed['overflow'];
			--$ids_count;
		}

		update_option( self::FAILED_ORDER_IMPORTS_OPTION, $failed, false );
	}

	/**
	 * Remove an order ID from the failed imports list.
	 *
	 * Called after a successful import so the list always reflects orders
	 * that have not been imported since their last failure.
	 *
	 * @internal
	 * @since 11.0.0
	 * @param int $order_id Order or refund ID to remove.
	 * @return void
	 */
	public static function clear_failed_order_import( $order_id ): void {
		$order_id = absint( $order_id );
		if ( ! $order_id ) {
			return;
		}

		$failed = self::get_failed_order_imports();
		$index  = array_search( $order_id, $failed['ids'], true );

		if ( false === $index ) {
			return;
		}

		unset( $failed['ids'][ $index ] );
		$failed['ids'] = array_values( $failed['ids'] );

		if ( empty( $failed['ids'] ) && 0 === $failed['overflow'] ) {
			delete_option( self::FAILED_ORDER_IMPORTS_OPTION );
			return;
		}

		update_option( self::FAILED_ORDER_IMPORTS_OPTION, $failed, false );
	}

	/**
	 * Reset the failed order imports overflow counter.
	 *
	 * Called when a full (non-windowed) historical import starts, since that
	 * import covers the orders whose IDs were dropped from the list. Windowed
	 * imports must not reset the counter.
	 *
	 * @internal
	 * @since 11.0.0
	 * @return void
	 */
	public static function reset_failed_order_imports_overflow(): void {
		$failed = self::get_failed_order_imports();
		if ( 0 === $failed['overflow'] ) {
			return;
		}

		$failed['overflow'] = 0;
		if ( empty( $failed['ids'] ) ) {
			delete_option( self::FAILED_ORDER_IMPORTS_OPTION );
			return;
		}

		update_option( self::FAILED_ORDER_IMPORTS_OPTION, $failed, false );
	}

	/**
	 * Delete a batch of orders.
	 *
	 * @internal
	 * @param int $batch_size Number of items to delete.
	 * @return void
	 */
	public static function delete( $batch_size ) {
		global $wpdb;

		$order_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT order_id FROM {$wpdb->prefix}wc_order_stats ORDER BY order_id ASC LIMIT %d",
				$batch_size
			)
		);

		foreach ( $order_ids as $order_id ) {
			OrdersStatsDataStore::delete_order( $order_id );
		}
	}

	/**
	 * Check whether scheduled import is enabled.
	 *
	 * Checks the scheduled import option value.
	 *
	 * @internal
	 * @since 10.5.0 Introduced as a private method.
	 * @since 11.0.0 Made public.
	 * @return bool
	 */
	public static function is_scheduled_import_enabled(): bool {
		$value = get_option( self::SCHEDULED_IMPORT_OPTION, false );

		if ( false !== $value ) {
			return 'yes' === $value;
		}

		// Fall back to the legacy option (pre-10.5.0) which used inverted semantics:
		// 'yes' meant immediate import (= not scheduled), 'no' meant scheduled.
		$legacy_value = get_option( self::LEGACY_IMMEDIATE_IMPORT_OPTION, false );

		if ( false !== $legacy_value ) {
			return 'no' === $legacy_value;
		}

		// Neither option exists — use the default (not scheduled).
		return false;
	}
}
