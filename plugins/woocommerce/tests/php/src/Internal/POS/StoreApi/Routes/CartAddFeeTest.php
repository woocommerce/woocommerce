<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\POS\StoreApi\Routes;

use Automattic\WooCommerce\Internal\POS\StoreApi\CartFees;
use Automattic\WooCommerce\Internal\POS\StoreApi\CartToken;
use Automattic\WooCommerce\StoreApi\Utilities\CartTokenUtils;
use Automattic\WooCommerce\StoreApi\Utilities\OrderController;
use Automattic\WooCommerce\Tests\Blocks\Helpers\FixtureData;
use Automattic\WooCommerce\Tests\Internal\POS\StoreApi\PosStoreApiTestCase;

/**
 * Tests for the POS CartAddFee route and the CartFees class behind it.
 */
class CartAddFeeTest extends PosStoreApiTestCase {

	/**
	 * Token of a cart holding one product at 10.
	 *
	 * @var string
	 */
	private string $token;

	/**
	 * Id of the product in the cart.
	 *
	 * @var int
	 */
	private int $product_id;

	/**
	 * Fill a cart.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->product_id = ( new FixtureData() )->get_simple_product( array( 'regular_price' => 10 ) )->get_id();

		$this->log_in_as_operator();
		$this->token = $this->pos_request( 'POST', '/cart/add-items', '', array( 'items' => array( array( 'id' => $this->product_id ) ) ) )->get_headers()['Cart-Token'];
	}

	/**
	 * Send an add-fee request.
	 *
	 * @param array<string, mixed> $fee   Body parameters, merged over a valid fee.
	 * @param string|null          $token Cart token, or null for the cart of setUp().
	 * @return \WP_REST_Response
	 */
	private function add_fee( array $fee = array(), ?string $token = null ): \WP_REST_Response {
		return $this->pos_request(
			'POST',
			'/cart/add-fee',
			$token ?? $this->token,
			array_merge(
				array(
					'id'     => 'fee-1',
					'name'   => 'Gift wrapping',
					'amount' => '250',
				),
				$fee
			)
		);
	}

	/**
	 * @testdox Should show the fee in the cart response and its totals, and keep it for the next request on the token.
	 */
	public function test_fee_is_added_and_kept(): void {
		$response = $this->add_fee();
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 1, $data['fees'] );
		$this->assertSame( 'fee-1', $data['fees'][0]['key'] );
		$this->assertSame( 'Gift wrapping', $data['fees'][0]['name'] );
		$this->assertSame( '250', $data['fees'][0]['totals']->total );
		$this->assertSame( '250', $data['totals']->total_fees );
		$this->assertSame( '1250', $data['totals']->total_price );

		$next = $this->pos_request( 'GET', '/cart', $this->token )->get_data();

		$this->assertSame( array( 'fee-1' ), wp_list_pluck( $next['fees'], 'key' ) );
		$this->assertSame( '1250', $next['totals']->total_price );
	}

	/**
	 * @testdox Should replace the fee when its id is sent again, and add a fee sent under another id.
	 */
	public function test_repeated_id_replaces_the_fee(): void {
		$this->add_fee();
		$this->add_fee();
		$this->add_fee(
			array(
				'name'   => 'Gift wrapping deluxe',
				'amount' => '400',
			)
		);
		$data = $this->add_fee(
			array(
				'id'     => 'fee-2',
				'amount' => '100',
			)
		)->get_data();

		$this->assertSame(
			array(
				'fee-1' => 'Gift wrapping deluxe',
				'fee-2' => 'Gift wrapping',
			),
			wp_list_pluck( $data['fees'], 'name', 'key' )
		);
		$this->assertSame( '500', $data['totals']->total_fees );
		$this->assertSame( '1500', $data['totals']->total_price );
	}

	/**
	 * @testdox Should refuse a fee that is not a positive amount with an id and a name: $_dataName.
	 * @dataProvider provide_invalid_fees
	 *
	 * @param array<string, mixed> $fee Body parameters, merged over a valid fee.
	 */
	public function test_refuses_invalid_fees( array $fee ): void {
		$response = $this->add_fee( $fee );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( array(), $this->pos_request( 'GET', '/cart', $this->token )->get_data()['fees'] );
	}

	/**
	 * Fees the route must refuse.
	 *
	 * @return array<string, array{array<string, mixed>}>
	 */
	public function provide_invalid_fees(): array {
		return array(
			'negative amount'      => array( array( 'amount' => '-250' ) ),
			'zero amount'          => array( array( 'amount' => '0' ) ),
			'decimal amount'       => array( array( 'amount' => '2.50' ) ),
			'amount with currency' => array( array( 'amount' => '$250' ) ),
			'amount not a string'  => array( array( 'amount' => 250 ) ),
			'leading zero'         => array( array( 'amount' => '0250' ) ),
			'empty amount'         => array( array( 'amount' => '' ) ),
			'too large amount'     => array( array( 'amount' => '1000000000000' ) ),
			'empty id'             => array( array( 'id' => '' ) ),
			'id with other chars'  => array( array( 'id' => 'fee 1<b>' ) ),
			'id zero'              => array( array( 'id' => '0' ) ),
			'blank name'           => array( array( 'name' => '  ' ) ),
			'unknown tax class'    => array( array( 'tax_class' => 'no-such-class' ) ),
		);
	}

	/**
	 * @testdox Should add tax to a taxable fee and none to a fee that is not taxable.
	 */
	public function test_taxable_fee(): void {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_default_country', 'US:CA' );
		\WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country' => 'US',
				'tax_rate'         => '10.0000',
				'tax_rate_name'    => 'TAX',
				'tax_rate_class'   => '',
			)
		);

		$this->add_fee( array( 'amount' => '1000' ) );
		$data = $this->add_fee(
			array(
				'id'      => 'fee-2',
				'amount'  => '2000',
				'taxable' => true,
			)
		)->get_data();
		$tax  = wp_list_pluck( wp_list_pluck( $data['fees'], 'totals', 'key' ), 'total_tax' );

		$this->assertSame( '0', $tax['fee-1'] );
		$this->assertSame( '200', $tax['fee-2'] );
		$this->assertSame( '200', $data['totals']->total_fees_tax );
	}

	/**
	 * @testdox Should hold a fee added to an empty cart until the cart has an item.
	 */
	public function test_fee_waits_for_the_first_item(): void {
		$response = $this->add_fee( array(), '' );
		$token    = $response->get_headers()['Cart-Token'];

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array(), $response->get_data()['fees'] );
		$this->assertSame( '0', $response->get_data()['totals']->total_price );

		$data = $this->pos_request( 'POST', '/cart/add-items', $token, array( 'items' => array( array( 'id' => $this->product_id ) ) ) )->get_data();

		$this->assertSame( array( 'fee-1' ), wp_list_pluck( $data['fees'], 'key' ) );
		$this->assertSame( '1250', $data['totals']->total_price );
	}

	/**
	 * @testdox Should not add the fee on a web request that loads the same session.
	 */
	public function test_web_request_gets_no_fee(): void {
		$this->add_fee();
		$session = CartToken::get_session( $this->token );
		wp_set_current_user( 0 );

		$this->set_request_cart_token( CartTokenUtils::get_cart_token( $session['session_id'] ) );
		$response = rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/wc/store/v1/cart' ) );
		$data     = $response->get_data();
		$stored   = WC()->session->get( 'pos_fees' );
		$this->end_http_request();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 1, $data['items_count'], 'The web request must have loaded the session of the POS cart.' );
		$this->assertArrayHasKey( 'fee-1', $stored, 'The session the web request loaded must hold the POS fee.' );
		$this->assertSame( array(), $data['fees'] );
		$this->assertSame( '1000', $data['totals']->total_price );
	}

	/**
	 * @testdox Should do nothing when its hooks fire outside a POS request.
	 */
	public function test_hooks_do_nothing_outside_a_pos_request(): void {
		$fees = array(
			'fee-1' => array(
				'name'      => 'Gift wrapping',
				'amount'    => 250,
				'taxable'   => false,
				'tax_class' => '',
			),
		);
		wc_load_cart();
		WC()->session->set( 'pos_fees', $fees );
		WC()->cart->add_to_cart( $this->product_id );

		CartFees::handle_cart_calculate_fees( WC()->cart );
		CartFees::handle_cart_emptied();

		$this->assertSame( array(), WC()->cart->get_fees() );
		$this->assertSame( $fees, WC()->session->get( 'pos_fees' ) );

		WC()->cart->empty_cart();
		WC()->session->set( 'pos_fees', null );
	}

	/**
	 * @testdox Should have the fee on the cart where checkout builds the order, and drop it when the cart is emptied after the sale.
	 */
	public function test_fee_reaches_the_order_and_ends_with_the_sale(): void {
		$this->add_fee();
		$this->register_probe_route(
			static function () {
				$order = ( new OrderController() )->create_order_from_cart();
				$fees  = array();
				foreach ( $order->get_fees() as $fee ) {
					$fees[ $fee->get_name() ] = $fee->get_total();
				}
				WC()->cart->empty_cart();

				return array(
					'fees'  => $fees,
					'total' => $order->get_total(),
				);
			}
		);

		$order = $this->pos_request( 'POST', '/test-probe', $this->token )->get_data();

		$this->assertSame( array( 'Gift wrapping' => '2.5' ), $order['fees'] );
		$this->assertSame( '12.50', $order['total'] );

		$data = $this->pos_request( 'POST', '/cart/add-items', $this->token, array( 'items' => array( array( 'id' => $this->product_id ) ) ) )->get_data();

		$this->assertSame( array(), $data['fees'], 'The next sale on the same token must start without the fee.' );
		$this->assertSame( '1000', $data['totals']->total_price );
	}

	/**
	 * @testdox Should refuse a caller who cannot manage WooCommerce.
	 */
	public function test_requires_permission(): void {
		wp_set_current_user( 0 );

		$this->assertSame( 401, $this->add_fee()->get_status() );
	}
}
