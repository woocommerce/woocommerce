<?php

/**
 * Class WC_REST_Order_Refunds_Controller_Test.
 */

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Tests\Helpers\MetaDataAssertionTrait;

/**
 * Tests for the V2 Order Refunds REST API controller.
 */
class WC_REST_Order_Refunds_V2_Controller_Test extends WC_REST_Unit_Test_Case {
	use MetaDataAssertionTrait;

	/**
	 * @testdox Refund endpoints preserve the refund ID and payment outcome when a later callback fails.
	 *
	 * @dataProvider data_provider_refund_failure_endpoints
	 * @param string $version        REST API version.
	 * @param bool   $compute_totals Whether to compute line totals.
	 */
	public function test_create_refund_preserves_post_payment_error( string $version, bool $compute_totals ): void {
		wp_set_current_user( 1 );
		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( 'issue_71705' );
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();

		$gateway           = $this->getMockBuilder( WC_Payment_Gateway::class )->disableOriginalConstructor()->onlyMethods( array( 'supports', 'process_refund' ) )->getMock();
		$gateway->id       = 'issue_71705';
		$controller        = WC_Payment_Gateways::instance();
		$original_gateways = $controller->payment_gateways();

		$controller->payment_gateways[ $gateway->id ] = $gateway;
		$gateway->method( 'supports' )->willReturn( true );
		$gateway->expects( $this->once() )->method( 'process_refund' )->willReturn( true );
		$failure = static function () {
			throw new Exception( 'Notification service failed' );
		};
		add_action( 'woocommerce_order_partially_refunded', $failure );

		try {
			$request = new WP_REST_Request( 'POST', '/wc/' . $version . '/orders/' . $order->get_id() . '/refunds' );
			$request->set_body_params(
				array(
					'amount'         => '1.00',
					'api_refund'     => true,
					'api_restock'    => false,
					'compute_totals' => $compute_totals,
				)
			);
			if ( $compute_totals ) {
				$request->set_param(
					'line_items',
					array(
						array(
							'id'           => current( $order->get_items() )->get_id(),
							'refund_total' => 1,
						),
					)
				);
			}
			$response = $this->server->dispatch( $request );
		} finally {
			remove_action( 'woocommerce_order_partially_refunded', $failure );
			$controller->payment_gateways = $original_gateways;
		}

		$this->assertSame( 500, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$data = $response->get_data();
		$this->assertSame( 'woocommerce_refund_post_payment_error', $data['code'] );
		$this->assertTrue( $data['data']['refunded_payment'] );
		$refunds = wc_get_order( $order->get_id() )->get_refunds();
		$this->assertCount( 1, $refunds );
		$this->assertSame( $refunds[0]->get_id(), $data['data']['refund_id'] );
		$this->assertStringContainsString( 'Do not refund again.', $data['message'] );
	}

	/**
	 * Refund endpoint variants.
	 *
	 * @return array
	 */
	public static function data_provider_refund_failure_endpoints(): array {
		return array(
			'v1'                 => array( 'v1', false ),
			'v2'                 => array( 'v2', false ),
			'v3 legacy'          => array( 'v3', false ),
			'v3 computed totals' => array( 'v3', true ),
		);
	}

	/**
	 * Test if line, fees and shipping items are all included in refund response.
	 */
	public function test_items_response_fields() {
		wp_set_current_user( 1 );
		$order = WC_Helper_Order::create_order_with_fees_and_shipping();

		$product_item  = current( $order->get_items( 'line_item' ) );
		$fee_item      = current( $order->get_items( 'fee' ) );
		$shipping_item = current( $order->get_items( 'shipping' ) );

		$refund = wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'reason'     => 'testing',
				'line_items' => array(
					$product_item->get_id()  =>
						array(
							'qty'          => 1,
							'refund_total' => 1,
						),
					$fee_item->get_id()      =>
						array(
							'refund_total' => 10,
						),
					$shipping_item->get_id() =>
						array(
							'refund_total' => 20,
						),
				),
			)
		);

		$this->assertNotWPError( $refund );

		$request = new WP_REST_Request( 'GET', '/wc/v2/orders/' . $order->get_id() . '/refunds/' . $refund->get_id() );

		$response = $this->server->dispatch( $request );
		$data = $response->get_data();

		$this->assertEquals( 200, $response->get_status() );

		$this->assertContains( 'line_items', array_keys( $data ) );
		$this->assertEquals( -1, $data['line_items'][0]['total'] );

		$this->assertContains( 'fee_lines', array_keys( $data ) );
		$this->assertEquals( -10, $data['fee_lines'][0]['total'] );

		$this->assertContains( 'shipping_lines', array_keys( $data ) );
		$this->assertEquals( -20, $data['shipping_lines'][0]['total'] );
	}

	/**
	 * @testdox Creating a V2 refund with incomplete meta_data entries does not cause errors.
	 */
	public function test_create_refund_meta_data_with_incomplete_entries(): void {
		wp_set_current_user( 1 );
		$order = WC_Helper_Order::create_order();
		$order->set_status( 'completed' );
		$order->save();

		$request = new WP_REST_Request( 'POST', '/wc/v2/orders/' . $order->get_id() . '/refunds' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'amount'     => '1.00',
					'api_refund' => false,
					'meta_data'  => $this->get_incomplete_meta_data_input(),
				)
			)
		);

		$response = $this->server->dispatch( $request );
		$this->assertEquals( 201, $response->get_status() );

		$this->assert_incomplete_meta_data_handled_correctly( wc_get_order( $response->get_data()['id'] ) );
	}
}
