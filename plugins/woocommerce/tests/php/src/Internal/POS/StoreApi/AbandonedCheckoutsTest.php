<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\POS\StoreApi;

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Internal\POS\StoreApi\AbandonedCheckouts;
use Automattic\WooCommerce\Internal\POS\StoreApi\OperatorSwap;
use Automattic\WooCommerce\Tests\Blocks\Helpers\FixtureData;
use Automattic\WooCommerce\Utilities\OrderUtil;

/**
 * Tests for the AbandonedCheckouts class.
 */
class AbandonedCheckoutsTest extends PosStoreApiTestCase {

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
	 * @testdox Should cancel and delete an old unpaid order of a POS checkout, give its coupon back and send no email.
	 */
	public function test_cleanup_removes_an_abandoned_checkout(): void {
		$coupon  = ( new FixtureData() )->get_coupon(
			array(
				'code'        => 'once',
				'amount'      => 1,
				'usage_limit' => 1,
			)
		);
		$product = ( new FixtureData() )->get_simple_product( array( 'regular_price' => 10 ) );
		$this->log_in_as_operator();
		$token = $this->pos_add_item( $product );
		$this->pos_request( 'POST', '/cart/apply-coupon', $token, array( 'code' => 'once' ) );
		$order_id       = $this->pos_checkout( $token )->get_data()['order_id'];
		$usage_before   = ( new \WC_Coupon( $coupon->get_id() ) )->get_usage_count();
		$statuses       = array();
		$emails_enabled = array();
		add_action(
			'woocommerce_order_status_changed',
			static function ( $id, $from, $to ) use ( &$statuses ) {
				$statuses[] = "$from>$to";
			},
			10,
			3
		);
		add_filter(
			'woocommerce_email_enabled_cancelled_order',
			static function ( $enabled ) use ( &$emails_enabled ) {
				$emails_enabled[] = $enabled;

				return $enabled;
			},
			PHP_INT_MAX
		);
		$this->age_order( wc_get_order( $order_id ), DAY_IN_SECONDS );
		\WC_Emails::init_transactional_emails();
		// The email classes hook themselves when created; a test that ran earlier may have created them, and its hooks are gone.
		WC()->mailer()->init();
		reset_phpmailer_instance();

		AbandonedCheckouts::handle_cleanup();

		$this->assertSame( 1, $usage_before, 'The unpaid order must count against the coupon for this test to mean anything.' );
		$this->assertSame( array( 'pending>cancelled' ), $statuses, 'Extensions must see the cancellation.' );
		$this->assertSame( array( false ), array_values( array_unique( $emails_enabled ) ), 'The cancelled order email must have been asked for, and refused.' );
		$this->assertFalse( tests_retrieve_phpmailer_instance()->get_sent(), 'No email must be sent.' );
		$this->assertSame( 0, ( new \WC_Coupon( $coupon->get_id() ) )->get_usage_count() );
		$this->assertFalse( wc_get_order( $order_id ) );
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

		$this->assertFalse( wc_get_order( $older->get_id() ) );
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

		$remaining = array_values( array_filter( $order_ids, 'wc_get_order' ) );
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
	 * @testdox Should leave the cancelled order email of any other cancellation alone.
	 */
	public function test_email_is_not_suppressed_for_other_cancellations(): void {
		$order = $this->create_order();

		$this->assertTrue( AbandonedCheckouts::handle_email_enabled_cancelled_order( true, $order ) );
		$this->assertTrue( AbandonedCheckouts::handle_email_enabled_cancelled_order( true ) );
	}
}
