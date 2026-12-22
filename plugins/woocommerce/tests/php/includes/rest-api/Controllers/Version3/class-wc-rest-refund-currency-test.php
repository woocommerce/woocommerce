<?php
declare( strict_types = 1 );

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Enums\PaymentGatewayFeature;

/** Refund precision integration tests. */
class WC_REST_Refund_Currency_Test extends WC_REST_Unit_Test_Case {
	/** @var array Gateway amounts. */
	private $gateway_amounts = array();

	/** @var array Gateways registered before the test. */
	private $original_gateways = array();

	/** Set up a recording gateway. */
	public function setUp(): void {
		parent::setUp();
		$this->original_gateways = WC()->payment_gateways()->payment_gateways;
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

	/** Restore the registered gateways without registering new hooks. */
	public function tearDown(): void {
		try {
			WC()->payment_gateways()->payment_gateways = $this->original_gateways;
		} finally {
			parent::tearDown();
		}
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
	 * @testdox Direct refunds of a USD order keep cents on a store with fewer decimals and on a USD store.
	 * @param string $store Store currency.
	 * @param int    $dp Store decimals.
	 * @testWith ["JPY", 0]
	 *           ["USD", 2]
	 */
	public function test_direct_refund( string $store, int $dp ): void {
		$order  = $this->order_fixture( $store, $dp, 'USD' );
		$refund = wc_create_refund(
			array(
				'order_id'       => $order->get_id(),
				'amount'         => 5.25,
				'refund_payment' => true,
			)
		);
		$this->assertInstanceOf( WC_Order_Refund::class, $refund );
		$this->assertSame(
			array(
				'amount'    => 5.25,
				'total'     => -5.25,
				'gateway'   => 5.25,
				'refunded'  => 5.25,
				'remaining' => 12.75,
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
	 * @testdox An order refunded at the store's precision rounds what is left to refund the same way, so the rest can be refunded.
	 */
	public function test_rest_amount_refund_of_the_rest_at_store_precision(): void {
		$order = $this->order_fixture( 'JPY', 0, 'USD' );
		$item  = current( $order->get_items() );
		$item->set_total( '17.6' );
		$item->save();
		wc_create_refund(
			array(
				'order_id' => $order->get_id(),
				'amount'   => 5.25,
			)
		);
		$order = wc_get_order( $order->get_id() );

		$this->assertSame( '13', $order->get_remaining_refund_amount(), 'What is left should be rounded at the store\'s precision, as the refund amounts are.' );

		$request = new WP_REST_Request( 'POST', '/wc/v3/orders/' . $order->get_id() . '/refunds' );
		$request->set_body_params(
			array(
				'amount'         => '12.75',
				'compute_totals' => true,
				'api_refund'     => false,
			)
		);
		$response = $this->server->dispatch( $request );

		$this->assertSame( 201, $response->get_status(), wp_json_encode( $response->get_data() ) );
	}

	/**
	 * @testdox A by-quantity REST refund of a USD order on a JPY store keeps cents, unless the order's total was rounded at the store's precision.
	 * @testWith [1, 9.75, 0, 9.75, 1, "9.75"]
	 *           [2, 9, 0.9, 9.9, 1, "4.95"]
	 *           [1, 9, 0.9, 10, 1, "10"]
	 *
	 * @param int    $qty        Line quantity.
	 * @param float  $net        Line total before tax.
	 * @param float  $tax        Line tax.
	 * @param float  $total      Order total.
	 * @param int    $refund_qty Quantity refunded.
	 * @param string $expected   Expected preview total and refund amount.
	 */
	public function test_rest_line_refund_in_order_currency( int $qty, float $net, float $tax, float $total, int $refund_qty, string $expected ): void {
		$order = $this->order_fixture( 'JPY', 0, 'USD', $total );
		$item  = current( $order->get_items() );
		$item->set_quantity( $qty );
		$item->set_subtotal( $net );
		$item->set_total( $net );
		if ( $tax > 0 ) {
			$rate_id = WC_Tax::_insert_tax_rate( array( 'tax_rate' => '10' ) );
			$item->set_taxes(
				array(
					'total'    => array( $rate_id => $tax ),
					'subtotal' => array( $rate_id => $tax ),
				)
			);
		}
		$item->save();
		$order = wc_get_order( $order->get_id() );

		list( $preview, $response ) = $this->line_refund_by_quantity( $order, $refund_qty );

		$this->assertSame( 200, $preview->get_status(), wp_json_encode( $preview->get_data() ) );
		$this->assertSame( $expected, $preview->get_data()['total'], 'The preview should show what create refunds.' );
		$this->assertSame( 201, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( (float) $expected ), $this->gateway_amounts );
		$this->assertEqualsWithDelta( $total - (float) $expected, (float) wc_get_order( $order->get_id() )->get_remaining_refund_amount(), 0.001 );
	}

	/**
	 * @testdox A by-quantity line refund of a store-currency order is unchanged.
	 */
	public function test_rest_line_refund_in_store_currency(): void {
		$order = $this->order_fixture( 'USD', 2, 'USD', 9.75 );

		list( $preview, $response ) = $this->line_refund_by_quantity( $order );

		$this->assertSame( 200, $preview->get_status(), wp_json_encode( $preview->get_data() ) );
		$this->assertSame( '9.75', $preview->get_data()['max_refundable'] );
		$this->assertSame( 201, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( 9.75 ), $this->gateway_amounts );
		$this->assertSame( 0.0, (float) wc_get_order( $order->get_id() )->get_remaining_refund_amount() );
	}

	/**
	 * Preview and create a refund of the order's only line, by quantity.
	 * @param WC_Order $order    Order.
	 * @param int      $quantity Quantity to refund.
	 * @return WP_REST_Response[] Preview and create responses.
	 */
	private function line_refund_by_quantity( WC_Order $order, int $quantity = 1 ): array {
		$item_id = current( $order->get_items() )->get_id();
		$preview = new WP_REST_Request( 'POST', '/wc/v3/orders/' . $order->get_id() . '/refunds/preview' );
		$line    = array( 'quantity' => $quantity );
		$preview->set_body_params( array( 'line_items' => array( $line + array( 'line_item_id' => $item_id ) ) ) );
		$create = new WP_REST_Request( 'POST', '/wc/v3/orders/' . $order->get_id() . '/refunds' );
		$create->set_body_params(
			array(
				'compute_totals' => true,
				'line_items'     => array( $line + array( 'id' => $item_id ) ),
			)
		);
		return array( $this->server->dispatch( $preview ), $this->server->dispatch( $create ) );
	}
}
