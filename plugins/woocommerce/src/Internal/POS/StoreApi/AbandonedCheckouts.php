<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\POS\StoreApi;

use Automattic\WooCommerce\Enums\OrderInternalStatus;
use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Internal\Utilities\ActionSchedulerUtil;
use Automattic\WooCommerce\Utilities\OrderUtil;

defined( 'ABSPATH' ) || exit;

/**
 * Removes the unpaid orders that POS checkouts leave behind.
 *
 * The POS checkout route places a pending order before payment, so an abandoned checkout, a lost
 * response or a fallback to another endpoint each leave one. An order the route created that is still
 * pending, was never paid and has not changed for a while is cancelled, which gives back its coupons
 * and stock and tells extensions, and then deleted, so it does not stay in the order list.
 *
 * @since 11.5.0
 * @internal
 */
final class AbandonedCheckouts {

	/**
	 * Action Scheduler hook of the cleanup.
	 */
	public const CLEANUP_HOOK = 'woocommerce_pos_cleanup_abandoned_checkouts';

	/**
	 * Seconds an unpaid order is left alone after its last change, unless filtered.
	 *
	 * Deleting is final, so this is far longer than any payment at the counter takes, and long enough
	 * for an order the cashier set aside to be picked up again within the same working day.
	 */
	public const DEFAULT_TIMEOUT = 12 * HOUR_IN_SECONDS;

	/**
	 * The shortest timeout a filter can set: no payment in progress may lose its order.
	 */
	public const MINIMUM_TIMEOUT = 15 * MINUTE_IN_SECONDS;

	/**
	 * Seconds between two scheduled cleanups.
	 */
	private const INTERVAL = HOUR_IN_SECONDS;

	/**
	 * Orders loaded by one query, and the number of removed orders after which a run stops.
	 */
	private const BATCH_SIZE = 20;

	/**
	 * Queries one run makes at most: each one past the first skips the orders the run could not remove.
	 */
	private const MAX_PAGES = 5;

	/**
	 * Source of the log entries of the cleanup.
	 */
	private const LOG_SOURCE = 'woocommerce-pos';

	/**
	 * Action Scheduler group of the cleanup.
	 */
	private const GROUP = 'woocommerce-pos';

	/**
	 * Id of the order the cleanup is cancelling right now, or 0.
	 *
	 * @var int
	 */
	private static int $cancelling_order_id = 0;

	/**
	 * Register the hooks.
	 *
	 * @since 11.5.0
	 */
	public static function register(): void {
		add_action( self::CLEANUP_HOOK, array( self::class, 'handle_cleanup' ) );
		add_action( 'action_scheduler_ensure_recurring_actions', array( self::class, 'handle_ensure_recurring_actions' ) );
		add_filter( 'woocommerce_email_enabled_cancelled_order', array( self::class, 'handle_email_enabled_cancelled_order' ), PHP_INT_MAX, 2 );

		if ( defined( 'WC_PLUGIN_BASENAME' ) ) {
			add_action( 'deactivate_' . WC_PLUGIN_BASENAME, array( self::class, 'handle_plugin_deactivation' ) );
		}
	}

	/**
	 * Handle the action_scheduler_ensure_recurring_actions hook: keep the cleanup scheduled.
	 *
	 * @internal
	 */
	public static function handle_ensure_recurring_actions(): void {
		ActionSchedulerUtil::schedule_recurring( time() + self::INTERVAL, self::INTERVAL, self::CLEANUP_HOOK, array(), self::GROUP, true );
	}

	/**
	 * Handle WooCommerce being deactivated: stop the cleanup.
	 *
	 * @internal
	 */
	public static function handle_plugin_deactivation(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::CLEANUP_HOOK, array(), self::GROUP );
		}
	}

	/**
	 * Handle the cleanup action: remove abandoned orders, oldest first, and queue another run when more may be left.
	 *
	 * @internal
	 */
	public static function handle_cleanup(): void {
		$skipped_ids = array();
		$removed     = 0;
		$more        = false;

		for ( $page = 0; $page < self::MAX_PAGES && $removed < self::BATCH_SIZE; $page++ ) {
			$orders = wc_get_orders( self::get_query_args( $skipped_ids ) );

			if ( ! is_array( $orders ) ) {
				return;
			}

			foreach ( $orders as $order ) {
				if ( ! $order instanceof \WC_Order ) {
					continue;
				}

				$order_id = $order->get_id();
				if ( self::is_abandoned( $order ) && self::remove( $order ) ) {
					++$removed;
				} else {
					$skipped_ids[] = $order_id;
				}
			}

			$more = count( $orders ) >= self::BATCH_SIZE;
			if ( ! $more ) {
				break;
			}
		}

		// A run that removed nothing would find the same orders again, so it waits for the next scheduled run.
		if ( $more && $removed > 0 ) {
			ActionSchedulerUtil::enqueue_async( self::CLEANUP_HOOK, array(), self::GROUP, true );
		}
	}

	/**
	 * Arguments of the query for one page of orders that look abandoned.
	 *
	 * @param int[] $exclude_ids Orders this run already looked at and left in place.
	 * @return array<string, mixed>
	 */
	private static function get_query_args( array $exclude_ids ): array {
		$args = array(
			'type'          => 'shop_order',
			'status'        => OrderInternalStatus::PENDING,
			'created_via'   => Policies::POS_CREATED_VIA,
			'date_modified' => '<' . ( time() - self::get_timeout() ),
			'orderby'       => array(
				'modified' => 'ASC',
				'ID'       => 'ASC',
			),
			// Only the POS checkout route stores the operator: pending POS orders made through other endpoints are left alone.
			'meta_key'      => OperatorSwap::ORDER_META_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Narrows a query already limited by status, origin, date and batch size.
			'meta_compare'  => 'EXISTS',
			'limit'         => self::BATCH_SIZE,
			'exclude'       => $exclude_ids,
		);

		// The posts store takes neither a field query nor a meta query: there, the run pages past unpaid-looking orders it then keeps.
		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$args['field_query'] = array(
				array(
					'field'   => 'date_paid',
					'compare' => 'NOT EXISTS',
				),
				array(
					'relation' => 'OR',
					array(
						'field'   => 'transaction_id',
						'compare' => 'NOT EXISTS',
					),
					array(
						'field' => 'transaction_id',
						'value' => '',
					),
				),
			);
		}

		return $args;
	}

	/**
	 * Handle the woocommerce_email_enabled_cancelled_order hook: no "Cancelled order" email for the order being cleaned up.
	 *
	 * An abandoned checkout is not a cancellation the merchant needs to hear about, and the order is deleted next.
	 *
	 * @internal
	 *
	 * @param mixed $enabled Whether the email is enabled.
	 * @param mixed $order   The order the email is about.
	 * @return mixed
	 */
	public static function handle_email_enabled_cancelled_order( $enabled, $order = null ) {
		if ( 0 !== self::$cancelling_order_id && $order instanceof \WC_Order && $order->get_id() === self::$cancelling_order_id ) {
			return false;
		}

		return $enabled;
	}

	/**
	 * Seconds an unpaid order is left alone after its last change.
	 */
	private static function get_timeout(): int {
		/**
		 * Filters how long an unpaid order placed by the Point of Sale checkout is kept after its last change, in seconds.
		 *
		 * Values below 15 minutes are raised to 15 minutes, so that an order being paid for is never removed.
		 *
		 * @since 11.5.0
		 *
		 * @param int $timeout Seconds to keep the order. Default 12 hours.
		 */
		$timeout = apply_filters( 'woocommerce_pos_abandoned_checkout_timeout', self::DEFAULT_TIMEOUT );

		return is_numeric( $timeout ) ? max( self::MINIMUM_TIMEOUT, (int) $timeout ) : self::DEFAULT_TIMEOUT;
	}

	/**
	 * Whether the order is one the POS checkout route placed and nobody paid.
	 *
	 * Repeats what the query asked for on the order as it is now, and adds what a query cannot ask.
	 *
	 * @param \WC_Order $order Order to check.
	 */
	private static function is_abandoned( \WC_Order $order ): bool {
		return Policies::POS_CREATED_VIA === $order->get_created_via()
			&& $order->meta_exists( OperatorSwap::ORDER_META_KEY )
			&& $order->has_status( OrderStatus::PENDING )
			&& null === $order->get_date_paid()
			&& '' === $order->get_transaction_id();
	}

	/**
	 * Cancel the order, then delete it for good.
	 *
	 * @param \WC_Order $order Order to remove.
	 * @return bool Whether the order was removed. A failure is logged, so that it does not stop the orders after it.
	 */
	private static function remove( \WC_Order $order ): bool {
		$order_id                  = $order->get_id();
		self::$cancelling_order_id = $order_id;

		try {
			$cancelled = $order->update_status( OrderStatus::CANCELLED, __( 'Unpaid Point of Sale order cancelled: the checkout was abandoned.', 'woocommerce' ) );

			if ( ! $cancelled || ! $order->has_status( OrderStatus::CANCELLED ) ) {
				return false;
			}

			$order->delete( true );

			return ! wc_get_order( $order_id ) instanceof \WC_Order;
		} catch ( \Throwable $e ) {
			wc_get_logger()->error(
				sprintf( 'Could not remove the abandoned Point of Sale checkout order %d: %s', $order_id, $e->getMessage() ),
				array(
					'source'   => self::LOG_SOURCE,
					'order_id' => $order_id,
				)
			);

			return false;
		} finally {
			self::$cancelling_order_id = 0;
		}
	}
}
