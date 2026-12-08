<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\RegulatoryFields;

use WC_Helper_Order;
use WC_Order;
use WC_Unit_Test_Case;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Tests for the OrderRestApi class, through the REST API orders endpoints it hooks into.
 */
class OrderRestApiTest extends WC_Unit_Test_Case {

	private const META_KEY = '_wc_regulatory_br_tax_id';

	/**
	 * Run every request as an administrator.
	 */
	public function setUp(): void {
		parent::setUp();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * @testdox Should store the value sent in the given way, without punctuation, and return it.
	 *
	 * @testWith [{"regulatory_fields": {"br_tax_id": "529.982.247-25"}}, "52998224725"]
	 *           [{"regulatory_fields": {"br_tax_id": "11.222.333/0001-81"}}, "11222333000181"]
	 *           [{"meta_data": [{"key": "_wc_regulatory_br_tax_id", "value": "529.982.247-25"}]}, "52998224725"]
	 *
	 * @param array<string, mixed> $body     Request body.
	 * @param string               $expected Expected stored value.
	 */
	public function test_update_stores_valid_value( array $body, string $expected ): void {
		$order = WC_Helper_Order::create_order();

		$response = $this->update_order( $order, $body );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $expected, wc_get_order( $order->get_id() )->get_meta( self::META_KEY ) );
		$this->assertSame( array( 'br_tax_id' => $expected ), (array) $response->get_data()['regulatory_fields'] );
	}

	/**
	 * @testdox Should reject the request and keep the stored value when the value sent in the given way is not valid.
	 *
	 * @testWith [{"regulatory_fields": {"br_tax_id": "not-a-cpf"}}]
	 *           [{"regulatory_fields": {"br_tax_id": "529.982.247-26"}}]
	 *           [{"regulatory_fields": {"br_tax_id": "---"}}]
	 *           [{"meta_data": [{"key": "_wc_regulatory_br_tax_id", "value": "not-a-cpf"}]}]
	 *           [{"meta_data": [{"key": "_wc_regulatory_br_tax_id", "value": "./-"}]}]
	 *           [{"meta_data": [{"key": "_wc_regulatory_br_tax_id", "value": ["529.982.247-25"]}]}]
	 *
	 * @param array<string, mixed> $body Request body.
	 */
	public function test_update_rejects_invalid_value( array $body ): void {
		$order = $this->create_order_with_tax_id( '52998224725' );

		$response = $this->update_order( $order, $body );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'woocommerce_rest_invalid_regulatory_field', $response->get_data()['code'] );
		$this->assertSame( 'br_tax_id', $response->get_data()['data']['field'] );
		$this->assertSame( '52998224725', wc_get_order( $order->get_id() )->get_meta( self::META_KEY ) );
	}

	/**
	 * @testdox Should reject a field ID that is not a regulatory field.
	 */
	public function test_update_rejects_unknown_field(): void {
		$order = WC_Helper_Order::create_order();

		$response = $this->update_order( $order, array( 'regulatory_fields' => array( 'xx_unknown' => '123' ) ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'woocommerce_rest_invalid_regulatory_field', $response->get_data()['code'] );
		$this->assertSame( 'xx_unknown', $response->get_data()['data']['field'] );
	}

	/**
	 * @testdox Should clear the stored value when an empty value is sent in the given way.
	 *
	 * @testWith [{"regulatory_fields": {"br_tax_id": ""}}]
	 *           [{"regulatory_fields": {"br_tax_id": "  "}}]
	 *           [{"meta_data": [{"key": "_wc_regulatory_br_tax_id", "value": ""}]}]
	 *
	 * @param array<string, mixed> $body Request body.
	 */
	public function test_update_clears_value( array $body ): void {
		$order = $this->create_order_with_tax_id( '52998224725' );

		$response = $this->update_order( $order, $body );

		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( wc_get_order( $order->get_id() )->meta_exists( self::META_KEY ) );
	}

	/**
	 * @testdox Should leave the stored value alone when the request does not send a regulatory field.
	 *
	 * @testWith [{"customer_note": "Leave at the door"}]
	 *           [{"meta_data": [{"key": "_erp_reference", "value": "A-1"}]}]
	 *           [{"regulatory_fields": {}}]
	 *
	 * @param array<string, mixed> $body Request body.
	 */
	public function test_update_without_regulatory_field_keeps_value( array $body ): void {
		$order = $this->create_order_with_tax_id( '52998224725' );

		$response = $this->update_order( $order, $body );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( '52998224725', wc_get_order( $order->get_id() )->get_meta( self::META_KEY ) );
	}

	/**
	 * @testdox Should accept a client sending back the stored value unchanged, even one that would not pass the check today.
	 */
	public function test_update_accepts_unchanged_stored_value(): void {
		$order = $this->create_order_with_tax_id( 'stored-before-the-check' );

		$body     = array(
			'meta_data' => array(
				array(
					'key'   => self::META_KEY,
					'value' => 'stored-before-the-check',
				),
			),
		);
		$response = $this->update_order( $order, $body );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'stored-before-the-check', wc_get_order( $order->get_id() )->get_meta( self::META_KEY ) );
	}

	/**
	 * @testdox Should use the regulatory_fields property when a request also sends the field's meta key.
	 */
	public function test_update_property_wins_over_meta(): void {
		$order = WC_Helper_Order::create_order();

		$body     = array(
			'meta_data'         => array(
				array(
					'key'   => self::META_KEY,
					'value' => 'not-a-cpf',
				),
			),
			'regulatory_fields' => array( 'br_tax_id' => '529.982.247-25' ),
		);
		$response = $this->update_order( $order, $body );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( '52998224725', wc_get_order( $order->get_id() )->get_meta( self::META_KEY ) );
	}

	/**
	 * @testdox Should keep the stored value when regulatory_fields sends it unchanged and meta_data sends another value.
	 */
	public function test_update_unchanged_property_wins_over_meta(): void {
		$order = $this->create_order_with_tax_id( '52998224725' );

		$body     = array(
			'meta_data'         => array(
				array(
					'key'   => self::META_KEY,
					'value' => 'not-a-cpf',
				),
			),
			'regulatory_fields' => array( 'br_tax_id' => '52998224725' ),
		);
		$response = $this->update_order( $order, $body );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( '52998224725', wc_get_order( $order->get_id() )->get_meta( self::META_KEY ) );
	}

	/**
	 * @testdox Should create an order delivered to Brazil with or without the value, which is not required over REST.
	 *
	 * @testWith [{}, ""]
	 *           [{"regulatory_fields": {"br_tax_id": "529.982.247-25"}}, "52998224725"]
	 *           [{"meta_data": [{"key": "_wc_regulatory_br_tax_id", "value": "529.982.247-25"}]}, "52998224725"]
	 *
	 * @param array<string, mixed> $extra_body Request body on top of the Brazilian address.
	 * @param string               $expected   Expected stored value, or empty for none.
	 */
	public function test_create_order_for_brazil( array $extra_body, string $expected ): void {
		$response = $this->create_order( $extra_body );

		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( $expected, wc_get_order( $response->get_data()['id'] )->get_meta( self::META_KEY ) );
	}

	/**
	 * @testdox Should not create an order when the value sent with it is not valid.
	 */
	public function test_create_rejects_invalid_value(): void {
		$order_count = count( wc_get_orders( array( 'return' => 'ids' ) ) );

		$response = $this->create_order( array( 'regulatory_fields' => array( 'br_tax_id' => 'not-a-cpf' ) ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'woocommerce_rest_invalid_regulatory_field', $response->get_data()['code'] );
		$this->assertCount( $order_count, wc_get_orders( array( 'return' => 'ids' ) ) );
	}

	/**
	 * @testdox Should check the value on the v2 orders endpoint too.
	 */
	public function test_update_rejects_invalid_value_on_v2(): void {
		$order = WC_Helper_Order::create_order();

		$response = $this->update_order( $order, array( 'regulatory_fields' => array( 'br_tax_id' => 'not-a-cpf' ) ), 'v2' );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'woocommerce_rest_invalid_regulatory_field', $response->get_data()['code'] );
	}

	/**
	 * Create a saved order with a stored CPF/CNPJ value.
	 *
	 * @param string $value Value to store.
	 * @return WC_Order
	 */
	private function create_order_with_tax_id( string $value ): WC_Order {
		$order = WC_Helper_Order::create_order();
		$order->update_meta_data( self::META_KEY, $value );
		$order->save();

		return $order;
	}

	/**
	 * Send an update for an order to the orders endpoint.
	 *
	 * @param WC_Order             $order   Order to update.
	 * @param array<string, mixed> $body    Request body.
	 * @param string               $version REST API version.
	 * @return WP_REST_Response
	 */
	private function update_order( WC_Order $order, array $body, string $version = 'v3' ): WP_REST_Response {
		$request = new WP_REST_Request( 'PUT', "/wc/{$version}/orders/" . $order->get_id() );
		$request->set_body_params( $body );

		return rest_do_request( $request );
	}

	/**
	 * Create an order delivered to Brazil through the orders endpoint.
	 *
	 * @param array<string, mixed> $extra_body Request body on top of the Brazilian address.
	 * @return WP_REST_Response
	 */
	private function create_order( array $extra_body ): WP_REST_Response {
		$address = array(
			'first_name' => 'Ana',
			'last_name'  => 'Silva',
			'address_1'  => 'Rua Augusta 100',
			'city'       => 'São Paulo',
			'state'      => 'SP',
			'postcode'   => '01310-100',
			'country'    => 'BR',
		);

		$request = new WP_REST_Request( 'POST', '/wc/v3/orders' );
		$request->set_body_params(
			array_merge(
				array(
					'billing'  => $address,
					'shipping' => $address,
				),
				$extra_body
			)
		);

		return rest_do_request( $request );
	}
}
