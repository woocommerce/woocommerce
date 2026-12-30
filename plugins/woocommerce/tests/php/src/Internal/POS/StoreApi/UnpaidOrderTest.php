<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\POS\StoreApi;

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Tests\Blocks\Helpers\FixtureData;

/**
 * Tests for what happens to the auto-draft order of a POS checkout afterwards: payment through the REST API, and
 * the cleanup of the ones nobody pays for.
 */
class UnpaidOrderTest extends PosStoreApiTestCase {

	/**
	 * A product at 10 with 5 in stock.
	 *
	 * @var \WC_Product
	 */
	private \WC_Product $product;

	/**
	 * A coupon that can be used once.
	 *
	 * @var \WC_Coupon
	 */
	private \WC_Coupon $coupon;

	/**
	 * Log in, create the product and the coupon, and add the orders routes of the REST API to the server.
	 */
	public function setUp(): void {
		parent::setUp();

		$fixtures      = new FixtureData();
		$this->product = $fixtures->get_simple_product(
			array(
				'regular_price'  => 10,
				'manage_stock'   => true,
				'stock_quantity' => 5,
			)
		);
		$this->coupon  = $fixtures->get_coupon(
			array(
				'code'        => 'once',
				'amount'      => 1,
				'usage_limit' => 1,
			)
		);
		$this->log_in_as_operator();
		( new \WC_REST_Orders_Controller() )->register_routes();
	}

	/**
	 * Check out a cart holding one of the product, with the coupon.
	 *
	 * @return int The id of the order.
	 */
	private function place_order(): int {
		$token = $this->pos_add_item( $this->product );
		$this->pos_request( 'POST', '/cart/apply-coupon', $token, array( 'code' => 'once' ) );
		$response = $this->pos_checkout( $token );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return $response->get_data()['order_id'];
	}

	/**
	 * Update an order through the REST API, as the app does when the sale is paid for.
	 *
	 * @param int                  $order_id Order id.
	 * @param array<string, mixed> $body     Body of the request.
	 * @return \WP_REST_Response
	 */
	private function update_order_through_rest_api( int $order_id, array $body ): \WP_REST_Response {
		$request = new \WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order_id );
		$request->set_body_params( $body );

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Ids of the orders the REST API lists.
	 *
	 * @return int[]
	 */
	private function get_listed_order_ids(): array {
		return wp_list_pluck( rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/wc/v3/orders' ) )->get_data(), 'id' );
	}

	/**
	 * The number of uses and of holds of the coupon.
	 *
	 * @return array{uses: int, holds: int}
	 */
	private function get_coupon_state(): array {
		global $wpdb;

		return array(
			'uses'  => ( new \WC_Coupon( $this->coupon->get_id() ) )->get_usage_count(),
			'holds' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $wpdb->postmeta WHERE post_id = %d AND meta_key LIKE %s", $this->coupon->get_id(), '_coupon_held_%' ) ),
		);
	}

	/**
	 * @testdox Should hold the coupon without counting it, keep the stock and stay out of the order list until the order is paid.
	 */
	public function test_unpaid_order_holds_the_coupon_and_is_not_listed(): void {
		$order_id = $this->place_order();

		$this->assertSame(
			array(
				'uses'  => 0,
				'holds' => 1,
			),
			$this->get_coupon_state()
		);
		$this->assertSame( 5, wc_get_product( $this->product->get_id() )->get_stock_quantity() );
		$this->assertNotContains( $order_id, $this->get_listed_order_ids() );
		$this->assertSame( array(), wc_get_orders( array( 'return' => 'ids' ) ) );
	}

	/**
	 * @testdox Should pay the order when the REST API moves it to $status: paid date, coupon counted, stock reduced, announced as a new order paid from pending.
	 * @testWith ["completed"]
	 *           ["processing"]
	 *
	 * @param string $status Status the app sets.
	 */
	public function test_rest_api_status_change_pays_the_order( string $status ): void {
		$order_id = $this->place_order();
		$fired    = array();
		foreach ( array( 'woocommerce_new_order', "woocommerce_order_status_pending_to_{$status}", 'woocommerce_order_payment_status_changed' ) as $hook ) {
			add_action(
				$hook,
				static function () use ( &$fired, $hook ) {
					$fired[] = $hook;
				}
			);
		}

		$response = $this->update_order_through_rest_api( $order_id, array( 'status' => $status ) );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$order = wc_get_order( $order_id );
		$this->assertSame( $status, $order->get_status() );
		$this->assertNotNull( $order->get_date_paid() );
		$this->assertSame( 'pos-rest-api', $order->get_created_via() );
		$this->assertSame(
			array(
				'uses'  => 1,
				'holds' => 0,
			),
			$this->get_coupon_state()
		);
		$this->assertSame( 4, wc_get_product( $this->product->get_id() )->get_stock_quantity() );
		$this->assertSame( array( 'woocommerce_new_order', "woocommerce_order_status_pending_to_{$status}", 'woocommerce_order_payment_status_changed' ), $fired );
		$this->assertContains( $order_id, $this->get_listed_order_ids() );
	}

	/**
	 * @testdox Should leave the order an unpaid auto-draft when the REST API request only sets it paid, without a status.
	 */
	public function test_rest_api_set_paid_alone_does_not_pay_the_order(): void {
		$order_id = $this->place_order();

		$response = $this->update_order_through_rest_api( $order_id, array( 'set_paid' => true ) );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$order = wc_get_order( $order_id );
		$this->assertSame( OrderStatus::AUTO_DRAFT, $order->get_status() );
		$this->assertNull( $order->get_date_paid() );
		$this->assertSame( 5, wc_get_product( $this->product->get_id() )->get_stock_quantity() );
	}

	/**
	 * @testdox Should delete an unpaid order older than a week with the daily cleanup of auto-drafts, and keep newer and paid ones.
	 */
	public function test_auto_draft_cleanup_deletes_old_unpaid_orders(): void {
		global $wpdb;
		$week_ago = time() - WEEK_IN_SECONDS - HOUR_IN_SECONDS;
		$ids      = array(
			'old'      => $this->place_order(),
			'old paid' => $this->pos_checkout( $this->pos_add_item( $this->product ) )->get_data()['order_id'],
			'new'      => $this->pos_checkout( $this->pos_add_item( $this->product ) )->get_data()['order_id'],
		);
		foreach ( array( 'old', 'old paid' ) as $key ) {
			$order = wc_get_order( $ids[ $key ] );
			$order->set_date_created( $week_ago );
			$order->save();
		}
		$this->update_order_through_rest_api( $ids['old paid'], array( 'status' => OrderStatus::COMPLETED ) );

		// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Core hook, fired as the daily event does.
		do_action( 'wp_scheduled_auto_draft_delete' );

		$this->assertFalse( wc_get_order( $ids['old'] ) );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}woocommerce_order_items WHERE order_id = %d", $ids['old'] ) ) );
		$this->assertSame( OrderStatus::COMPLETED, wc_get_order( $ids['old paid'] )->get_status() );
		$this->assertSame( OrderStatus::AUTO_DRAFT, wc_get_order( $ids['new'] )->get_status() );
	}
}
