<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\POS\StoreApi;

use Automattic\WooCommerce\Checkout\Helpers\ReserveStock;
use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Internal\POS\StoreApi\AbandonedCheckouts;
use Automattic\WooCommerce\Internal\POS\StoreApi\IdempotencyKey;
use Automattic\WooCommerce\Internal\POS\StoreApi\OperatorSwap;
use Automattic\WooCommerce\RestApi\UnitTests\LoggerSpyTrait;
use Automattic\WooCommerce\Tests\Blocks\Helpers\FixtureData;
use Automattic\WooCommerce\Utilities\OrderUtil;

/**
 * Tests for the AbandonedCheckouts class.
 */
class AbandonedCheckoutsTest extends PosStoreApiTestCase {
	use LoggerSpyTrait;

	/**
	 * A pending order as the POS checkout route leaves it, last changed some time ago.
	 *
	 * @param int                  $age   Seconds since the order last changed.
	 * @param array<string, mixed> $props Order props that differ from an abandoned POS order's.
	 * @param bool                 $with_operator Whether the order has the operator meta the checkout route stores.
	 */
	private function create_order( int $age = DAY_IN_SECONDS, array $props = array(), bool $with_operator = true ): \WC_Order {
		$order = new \WC_Order();
		$order->set_props(
			array_merge(
				array(
					'status'      => OrderStatus::PENDING,
					'created_via' => 'pos-rest-api',
				),
				$props
			)
		);
		if ( $with_operator ) {
			$order->update_meta_data( OperatorSwap::ORDER_META_KEY, '1' );
		}
		$order->save();

		return $this->age_order( $order, $age );
	}

	/**
	 * Move the last change of an order into the past.
	 *
	 * @param \WC_Order $order Order.
	 * @param int       $age   Seconds since the order last changed.
	 */
	private function age_order( \WC_Order $order, int $age ): \WC_Order {
		global $wpdb;

		// Written to the database directly: saving the order sets the modified date of its post back to now.
		$modified = gmdate( 'Y-m-d H:i:s', time() - $age );
		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$wpdb->update( OrderUtil::get_table_for_orders(), array( 'date_updated_gmt' => $modified ), array( 'id' => $order->get_id() ) );
		} else {
			$wpdb->update(
				$wpdb->posts,
				array(
					'post_modified'     => get_date_from_gmt( $modified ),
					'post_modified_gmt' => $modified,
				),
				array( 'ID' => $order->get_id() )
			);
		}
		wp_cache_flush();

		return wc_get_order( $order->get_id() );
	}

	/**
	 * @testdox Should move an old unpaid order of a POS checkout to the trash, give its coupon and stock hold back and send no email.
	 */
	public function test_cleanup_removes_an_abandoned_checkout(): void {
		global $wpdb;
		$coupon  = ( new FixtureData() )->get_coupon(
			array(
				'code'        => 'once',
				'amount'      => 1,
				'usage_limit' => 1,
			)
		);
		$product = ( new FixtureData() )->get_simple_product(
			array(
				'regular_price'  => 10,
				'manage_stock'   => true,
				'stock_quantity' => 5,
			)
		);
		$this->log_in_as_operator();
		$order_id = $this->check_out_with_coupon( $product, 'once' )->get_data()['order_id'];
		// A POS order holds no stock by itself; this stands for a hold an extension placed.
		$wpdb->insert(
			$wpdb->prefix . 'wc_reserved_stock',
			array(
				'order_id'       => $order_id,
				'product_id'     => $product->get_id(),
				'stock_quantity' => 1,
				'timestamp'      => current_time( 'mysql', true ),
				'expires'        => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
			)
		);
		$usage_before    = ( new \WC_Coupon( $coupon->get_id() ) )->get_usage_count();
		$reserved_before = ( new ReserveStock() )->get_reserved_stock( $product );
		$refused         = $this->check_out_with_coupon( $product, 'once' );
		$this->age_order( wc_get_order( $order_id ), DAY_IN_SECONDS );
		\WC_Emails::init_transactional_emails();
		// The email classes hook themselves when created; a test that ran earlier may have created them, and its hooks are gone.
		WC()->mailer()->init();
		reset_phpmailer_instance();

		AbandonedCheckouts::handle_cleanup();

		$this->assertSame( 1, $usage_before, 'The unpaid order must count against the coupon for this test to mean anything.' );
		$this->assertSame( 1, $reserved_before, 'The stock hold must count for this test to mean anything.' );
		$this->assertSame( array(), wc_get_order( $refused->get_data()['order_id'] )->get_coupon_codes(), 'The coupon must be used up while the unpaid order exists.' );
		$this->assertSame( OrderStatus::TRASH, wc_get_order( $order_id )->get_status() );
		$this->assertFalse( tests_retrieve_phpmailer_instance()->get_sent(), 'No email must be sent.' );
		$this->assertSame( 0, ( new \WC_Coupon( $coupon->get_id() ) )->get_usage_count() );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_reserved_stock WHERE order_id = %d", $order_id ) ) );
		$this->assertSame( 0, ( new ReserveStock() )->get_reserved_stock( $product ) );
		$again = $this->check_out_with_coupon( $product, 'once' );
		$this->assertSame( 200, $again->get_status(), 'The coupon must be usable again.' );
		$this->assertSame( array( 'once' ), wc_get_order( $again->get_data()['order_id'] )->get_coupon_codes() );
	}

	/**
	 * Check out a new POS cart holding one product and one coupon.
	 *
	 * @param \WC_Product $product Product.
	 * @param string      $code    Coupon code.
	 */
	private function check_out_with_coupon( \WC_Product $product, string $code ): \WP_REST_Response {
		$token = $this->pos_add_item( $product );
		$this->pos_request( 'POST', '/cart/apply-coupon', $token, array( 'code' => $code ) );

		return $this->pos_checkout( $token );
	}

	/**
	 * @testdox Should leave alone an order that is $_dataName.
	 * @dataProvider provide_orders_to_keep
	 *
	 * @param int                  $age           Seconds since the order last changed.
	 * @param array<string, mixed> $props         Order props.
	 * @param bool                 $with_operator Whether the order has the operator meta.
	 */
	public function test_cleanup_keeps_other_orders( int $age, array $props, bool $with_operator ): void {
		$order = $this->create_order( $age, $props, $with_operator );

		AbandonedCheckouts::handle_cleanup();

		$kept = wc_get_order( $order->get_id() );
		$this->assertInstanceOf( \WC_Order::class, $kept );
		$this->assertSame( $props['status'] ?? OrderStatus::PENDING, $kept->get_status() );
	}

	/**
	 * Orders the cleanup must not touch.
	 *
	 * @return array<string, array{int, array<string, mixed>, bool}>
	 */
	public function provide_orders_to_keep(): array {
		return array(
			'changed within the timeout'             => array( AbandonedCheckouts::DEFAULT_TIMEOUT - MINUTE_IN_SECONDS, array(), true ),
			'paid'                                   => array( DAY_IN_SECONDS, array( 'date_paid' => time() - DAY_IN_SECONDS ), true ),
			'pending with a transaction id'          => array( DAY_IN_SECONDS, array( 'transaction_id' => 'ch_123' ), true ),
			'processing'                             => array( DAY_IN_SECONDS, array( 'status' => OrderStatus::PROCESSING ), true ),
			'on hold'                                => array( DAY_IN_SECONDS, array( 'status' => OrderStatus::ON_HOLD ), true ),
			'a web Store API order'                  => array( DAY_IN_SECONDS, array( 'created_via' => 'store-api' ), true ),
			'a POS order made through another route' => array( DAY_IN_SECONDS, array(), false ),
		);
	}

	/**
	 * @testdox Should follow the filtered timeout, but never go below the minimum.
	 */
	public function test_timeout_is_filterable_with_a_floor(): void {
		$older   = $this->create_order( AbandonedCheckouts::MINIMUM_TIMEOUT + MINUTE_IN_SECONDS );
		$younger = $this->create_order( AbandonedCheckouts::MINIMUM_TIMEOUT - MINUTE_IN_SECONDS );
		add_filter( 'woocommerce_pos_abandoned_checkout_timeout', '__return_zero' );

		AbandonedCheckouts::handle_cleanup();

		$this->assert_removed( $older->get_id() );
		$this->assertInstanceOf( \WC_Order::class, wc_get_order( $younger->get_id() ) );
	}

	/**
	 * @testdox Should remove one batch per run, oldest first, and queue another run when the batch was full.
	 */
	public function test_cleanup_works_in_batches(): void {
		$order_ids = array();
		for ( $i = 0; $i < 21; $i++ ) {
			$order_ids[] = $this->create_order( DAY_IN_SECONDS + ( 21 - $i ) * MINUTE_IN_SECONDS )->get_id();
		}

		AbandonedCheckouts::handle_cleanup();

		$remaining = array_values( array_filter( $order_ids, array( $this, 'is_pending' ) ) );
		$this->assertSame( array( $order_ids[20] ), $remaining );
		$this->assertTrue( as_has_scheduled_action( AbandonedCheckouts::CLEANUP_HOOK ), 'A full batch must queue the next run.' );
	}

	/**
	 * @testdox Should schedule the recurring cleanup once.
	 */
	public function test_cleanup_is_scheduled_once(): void {
		as_unschedule_all_actions( AbandonedCheckouts::CLEANUP_HOOK );

		AbandonedCheckouts::handle_ensure_recurring_actions();
		AbandonedCheckouts::handle_ensure_recurring_actions();

		$scheduled = as_get_scheduled_actions(
			array(
				'hook'   => AbandonedCheckouts::CLEANUP_HOOK,
				'status' => \ActionScheduler_Store::STATUS_PENDING,
			),
			'ids'
		);
		$this->assertCount( 1, $scheduled );
	}

	/**
	 * @testdox Should reach an abandoned order behind a full batch of older orders it must keep, without loading those or queueing a run.
	 */
	public function test_cleanup_is_not_stalled_by_older_orders_it_keeps(): void {
		$kept_ids = array();
		for ( $i = 0; $i < 20; $i++ ) {
			$kept_ids[] = $this->create_order( 2 * DAY_IN_SECONDS, array( 'transaction_id' => 'ch_' . $i ) )->get_id();
		}
		$abandoned  = $this->create_order();
		$loaded_ids = $this->record_loaded_order_ids();
		as_unschedule_all_actions( AbandonedCheckouts::CLEANUP_HOOK );

		AbandonedCheckouts::handle_cleanup();

		$this->assert_removed( $abandoned->get_id() );
		$this->assertSame( $kept_ids, array_values( array_filter( $kept_ids, array( $this, 'is_pending' ) ) ) );
		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$this->assertSame( array(), array_intersect( $kept_ids, $loaded_ids->getArrayCopy() ), 'The query must leave out the orders that are not abandoned.' );
		}
		$this->assertFalse( as_has_scheduled_action( AbandonedCheckouts::CLEANUP_HOOK ), 'Nothing is left to remove, so no run must be queued.' );
	}

	/**
	 * @testdox Should log an order whose removal throws and go on to the orders behind it.
	 */
	public function test_cleanup_continues_after_a_removal_that_throws(): void {
		$failing_ids = array();
		for ( $i = 0; $i < 20; $i++ ) {
			$failing_ids[] = $this->create_order( 2 * DAY_IN_SECONDS )->get_id();
		}
		$abandoned = $this->create_order();
		$this->fail_removal_of( $failing_ids );
		as_unschedule_all_actions( AbandonedCheckouts::CLEANUP_HOOK );

		AbandonedCheckouts::handle_cleanup();

		$this->assert_removed( $abandoned->get_id() );
		$this->assertCount( 20, array_filter( $failing_ids, array( $this, 'is_pending' ) ) );
		$this->assertCount( 20, $this->get_logs_by_level( 'error' ) );
		$this->assertLogged( 'error', 'The order cannot be removed.', array( 'order_id' => $failing_ids[0] ) );
		$this->assertFalse( as_has_scheduled_action( AbandonedCheckouts::CLEANUP_HOOK ) );
	}

	/**
	 * @testdox Should take the idempotency key off orders older than keys are remembered for, paid or in the trash, and leave it on newer ones.
	 */
	public function test_cleanup_forgets_expired_idempotency_keys(): void {
		$orders = array();
		foreach ( array( 'new', 'old', 'old paid', 'old trashed' ) as $name ) {
			$order = wc_create_order();
			$order->update_meta_data( IdempotencyKey::ORDER_META_KEY, 'key-of-the-' . str_replace( ' ', '-', $name ) . '-order' );
			$order->update_meta_data( IdempotencyKey::CART_FINGERPRINT_META_KEY, 'cart' );
			$order->update_meta_data( IdempotencyKey::BATCH_FINGERPRINT_META_KEY, 'batch' );
			if ( 'new' !== $name ) {
				$order->set_date_created( time() - IdempotencyKey::LIFETIME - HOUR_IN_SECONDS );
			}
			if ( 'old paid' === $name ) {
				$order->set_status( OrderStatus::COMPLETED );
			}
			$orders[ $name ] = $order->save();
			if ( 'old trashed' === $name ) {
				$order->delete( false );
			}
		}

		AbandonedCheckouts::handle_cleanup();

		$keys = array_map(
			static fn( int $order_id ) => wc_get_order( $order_id )->get_meta( IdempotencyKey::ORDER_META_KEY ) . wc_get_order( $order_id )->get_meta( IdempotencyKey::CART_FINGERPRINT_META_KEY ) . wc_get_order( $order_id )->get_meta( IdempotencyKey::BATCH_FINGERPRINT_META_KEY ),
			$orders
		);
		$this->assertSame(
			array(
				'new'         => 'key-of-the-new-ordercartbatch',
				'old'         => '',
				'old paid'    => '',
				'old trashed' => '',
			),
			$keys
		);
		$this->assertInstanceOf( \WC_Order::class, IdempotencyKey::find_order( 'key-of-the-new-order' ) );
		$this->assertSame( OrderStatus::COMPLETED, wc_get_order( $orders['old paid'] )->get_status(), 'Only the key is removed.' );
	}

	/**
	 * @testdox Should stop after a bounded number of queries and queue no run when it could remove nothing.
	 */
	public function test_cleanup_that_removes_nothing_does_not_queue_another_run(): void {
		$failing_ids = array();
		for ( $i = 0; $i < 101; $i++ ) {
			$failing_ids[] = $this->create_order()->get_id();
		}
		$this->fail_removal_of( $failing_ids );
		$queries = 0;
		add_filter(
			'woocommerce_order_query',
			static function ( $results, $args ) use ( &$queries ) {
				$queries += 'pos-rest-api' === ( $args['created_via'] ?? '' ) ? 1 : 0;

				return $results;
			},
			10,
			2
		);
		as_unschedule_all_actions( AbandonedCheckouts::CLEANUP_HOOK );

		AbandonedCheckouts::handle_cleanup();

		$this->assertSame( 5, $queries );
		$this->assertCount( 100, $this->get_logs_by_level( 'error' ), 'Each query must skip the orders the run already failed to remove.' );
		$this->assertFalse( as_has_scheduled_action( AbandonedCheckouts::CLEANUP_HOOK ), 'A run that removed nothing must not queue another one.' );
	}

	/**
	 * Make the removal of the given orders throw.
	 *
	 * @param int[] $order_ids Order ids.
	 */
	private function fail_removal_of( array $order_ids ): void {
		add_filter(
			'woocommerce_pre_delete_order',
			static function ( $check, $order ) use ( $order_ids ) {
				if ( in_array( $order->get_id(), $order_ids, true ) ) {
					throw new \RuntimeException( 'The order cannot be removed.' );
				}

				return $check;
			},
			10,
			2
		);
	}

	/**
	 * Record the ids of the orders every order query loads from now on.
	 *
	 * @return \ArrayObject<int, int>
	 */
	private function record_loaded_order_ids(): \ArrayObject {
		$loaded_ids = new \ArrayObject();
		add_filter(
			'woocommerce_order_query',
			static function ( $results ) use ( $loaded_ids ) {
				foreach ( (array) $results as $order ) {
					if ( $order instanceof \WC_Order ) {
						$loaded_ids->append( $order->get_id() );
					}
				}

				return $results;
			}
		);

		return $loaded_ids;
	}

	/**
	 * Whether the order is still there and pending.
	 *
	 * @param int $order_id Order id.
	 */
	private function is_pending( int $order_id ): bool {
		$order = wc_get_order( $order_id );

		return $order instanceof \WC_Order && $order->has_status( OrderStatus::PENDING );
	}

	/**
	 * Assert the cleanup moved the order to the trash.
	 *
	 * @param int $order_id Order id.
	 */
	private function assert_removed( int $order_id ): void {
		$order = wc_get_order( $order_id );
		$this->assertInstanceOf( \WC_Order::class, $order );
		$this->assertSame( OrderStatus::TRASH, $order->get_status() );
	}
}
