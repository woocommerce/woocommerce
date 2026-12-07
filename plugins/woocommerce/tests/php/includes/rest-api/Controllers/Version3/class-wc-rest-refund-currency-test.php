<?php
declare( strict_types = 1 );

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Enums\PaymentGatewayFeature;

/** Refund precision integration tests. */
class WC_REST_Refund_Currency_Test extends WC_REST_Unit_Test_Case {
	/** @var array Gateway amounts. */
	private $gateway_amounts = array();

	/** Set up a recording gateway. */
	public function setUp(): void {
		parent::setUp();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$gateway           = $this->getMockBuilder( WC_Payment_Gateway::class )->onlyMethods( array( 'process_refund' ) )->getMock();
		$gateway->id       = 'currency_test';
		$gateway->supports = array( PaymentGatewayFeature::REFUNDS );
		$gateway->method( 'process_refund' )->willReturnCallback(
			function ( $order_id, $amount ) {
				unset( $order_id );
				$this->gateway_amounts[] = (float) $amount;
				return true;
			}
		);
		add_filter(
			'woocommerce_payment_gateways',
			static function () use ( $gateway ) {
				return array( $gateway );
			}
		);
		WC()->payment_gateways()->init();
	}

	/** Restore the gateway singleton after hook cleanup. */
	public function tearDown(): void {
		parent::tearDown();
		WC()->payment_gateways()->init();
	}

	/**
	 * Currency contexts and store-currency controls.
	 * @return array
	 */
	public function currencies(): array {
		return array(
			'USD on JPY' => array( 'JPY', 0, 'USD' ),
			'JPY on JPY' => array( 'JPY', 0, 'JPY' ),
			'USD on USD' => array( 'USD', 2, 'USD' ),
		);
	}

	/**
	 * Persist checkout-like totals before restoring the configured store precision.
	 * @param string $store Store currency.
	 * @param int    $dp Store decimals.
	 * @param string $currency Order currency.
	 * @param float  $total Line and order total.
	 * @return WC_Order
	 */
	private function order_fixture( string $store, int $dp, string $currency, float $total = 18.0 ): WC_Order {
		update_option( 'woocommerce_currency', $store );
		update_option( 'woocommerce_price_num_decimals', 2 );
		$order = new WC_Order();
		$order->set_currency( $currency );
		$order->set_status( OrderStatus::PROCESSING );
		$order->set_payment_method( 'currency_test' );
		$order->set_date_paid( time() );
		$item = new WC_Order_Item_Product();
		$item->set_name( 'Currency precision fixture' );
		$item->set_quantity( 1 );
		$item->set_subtotal( $total );
		$item->set_total( $total );
		$order->add_item( $item );
		$order->set_total( $total );
		$order->save();
		update_option( 'woocommerce_price_num_decimals', $dp );
		return wc_get_order( $order->get_id() );
	}

	/**
	 * Snapshot independent monetary outputs.
	 * @param WC_Order        $order Order.
	 * @param WC_Order_Refund $refund Refund.
	 * @return array
	 */
	private function amounts( WC_Order $order, WC_Order_Refund $refund ): array {
		$refund = wc_get_order( $refund->get_id() );
		$order  = wc_get_order( $order->get_id() );
		return array(
			'amount'    => (float) $refund->get_amount(),
			'total'     => (float) $refund->get_total(),
			'gateway'   => end( $this->gateway_amounts ),
			'refunded'  => (float) $order->get_total_refunded(),
			'remaining' => (float) $order->get_remaining_refund_amount(),
		);
	}

	/**
	 * @testdox Direct refunds keep cents for foreign currencies and existing rounding for the store currency.
	 * @param string $store Store currency.
	 * @param int    $dp Store decimals.
	 * @param string $currency Order currency.
	 * @dataProvider currencies
	 */
	public function test_direct_refund( string $store, int $dp, string $currency ): void {
		$order  = $this->order_fixture( $store, $dp, $currency );
		$refund = wc_create_refund(
			array(
				'order_id'       => $order->get_id(),
				'amount'         => 5.25,
				'refund_payment' => true,
			)
		);
		$this->assertInstanceOf( WC_Order_Refund::class, $refund );
		// Existing store-currency behavior: the refund total rounds to the store's whole yen while
		// the gateway and refund amount keep 5.25. HPOS sums refund totals, legacy storage sums amounts.
		$total    = 'JPY' === $currency ? 5.0 : 5.25;
		$refunded = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ? $total : 5.25;
		$this->assertEquals(
			array(
				'amount'    => 5.25,
				'total'     => -$total,
				'gateway'   => 5.25,
				'refunded'  => $refunded,
				'remaining' => 18 - $total,
			),
			$this->amounts( $order, $refund )
		);
	}

	/**
	 * @testdox A REST refund by amount can refund a total that store precision would round down.
	 * @param string $store Store currency.
	 * @param int    $dp Store decimals.
	 * @testWith ["JPY", 0]
	 *           ["USD", 2]
	 */
	public function test_rest_amount_refund_of_full_total( string $store, int $dp ): void {
		$order   = $this->order_fixture( $store, $dp, 'USD', 18.25 );
		$request = new WP_REST_Request( 'POST', '/wc/v3/orders/' . $order->get_id() . '/refunds' );
		$request->set_body_params( array( 'amount' => '18.25' ) );

		$response = $this->server->dispatch( $request );

		$this->assertSame( 201, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( 18.25 ), $this->gateway_amounts );
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 18.25, (float) $order->get_total_refunded() );
		$this->assertSame( 0.0, (float) $order->get_remaining_refund_amount() );
	}

	/**
	 * @testdox A line refund the engine rounds above the remaining amount is rejected before it reaches the gateway.
	 * @param string $store Store currency.
	 * @param int    $dp Store decimals.
	 * @param int    $preview_status Expected preview status.
	 * @param int    $create_status Expected creation status.
	 * @testWith ["JPY", 0, 422, 422]
	 *           ["USD", 2, 200, 201]
	 */
	public function test_rest_line_refund_rounded_above_remaining( string $store, int $dp, int $preview_status, int $create_status ): void {
		$order   = $this->order_fixture( $store, $dp, 'USD', 9.75 );
		$item_id = current( $order->get_items() )->get_id();

		$preview_request = new WP_REST_Request( 'POST', '/wc/v3/orders/' . $order->get_id() . '/refunds/preview' );
		$preview_request->set_body_params(
			array(
				'line_items' => array(
					array(
						'line_item_id' => $item_id,
						'quantity'     => 1,
					),
				),
			)
		);
		$preview = $this->server->dispatch( $preview_request );
		$request = new WP_REST_Request( 'POST', '/wc/v3/orders/' . $order->get_id() . '/refunds' );
		$request->set_body_params(
			array(
				'compute_totals' => true,
				'line_items'     => array(
					array(
						'id'       => $item_id,
						'quantity' => 1,
					),
				),
			)
		);
		$response = $this->server->dispatch( $request );

		$this->assertSame( $preview_status, $preview->get_status(), wp_json_encode( $preview->get_data() ) );
		$this->assertSame( $create_status, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$order = wc_get_order( $order->get_id() );
		if ( 201 === $create_status ) {
			$this->assertSame( '9.75', $preview->get_data()['max_refundable'] );
			$this->assertSame( array( 9.75 ), $this->gateway_amounts );
			$this->assertSame( 0.0, (float) $order->get_remaining_refund_amount() );
			return;
		}
		$this->assertSame( 'woocommerce_rest_preview_exceeds_max_refundable', $preview->get_data()['code'] );
		$this->assertSame( 'woocommerce_rest_refund_exceeds_remaining', $response->get_data()['code'] );
		$this->assertStringContainsString( '(9.75)', $response->get_data()['message'] );
		$this->assertSame( array(), $this->gateway_amounts );
		$this->assertCount( 0, $order->get_refunds() );
		$this->assertSame( 9.75, (float) $order->get_remaining_refund_amount() );
	}
}
