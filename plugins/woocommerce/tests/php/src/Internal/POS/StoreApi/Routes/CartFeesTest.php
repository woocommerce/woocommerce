<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\POS\StoreApi\Routes;

use Automattic\WooCommerce\Internal\POS\StoreApi\CartToken;
use Automattic\WooCommerce\StoreApi\Utilities\CartTokenUtils;
use Automattic\WooCommerce\Tests\Blocks\Helpers\FixtureData;
use Automattic\WooCommerce\Tests\Internal\POS\StoreApi\PosStoreApiTestCase;

/**
 * Tests for the POS CartAddFee and CartRemoveFee routes and the CartFees class behind them.
 */
class CartFeesTest extends PosStoreApiTestCase {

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
		$this->token = $this->pos_add_items( array( array( 'id' => $this->product_id ) ) )->get_headers()['Cart-Token'];
	}

	/**
	 * @testdox Should show the fee in the cart response and its totals, and keep it for the next request on the token.
	 */
	public function test_fee_is_added_and_kept(): void {
		$response = $this->pos_add_fee( $this->token );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 1, $data['fees'] );
		$this->assertSame( 'fee-1', $data['fees'][0]['key'] );
		$this->assertSame( 'Gift wrapping', $data['fees'][0]['name'] );
		$this->assertSame( '250', $data['fees'][0]['totals']->total );
		$this->assertSame( '250', $data['totals']->total_fees );
		$this->assertSame( '1250', $data['totals']->total_price );

		$next = $this->pos_get_cart( $this->token );

		$this->assertSame( array( 'fee-1' ), wp_list_pluck( $next['fees'], 'key' ) );
		$this->assertSame( '1250', $next['totals']->total_price );
	}

	/**
	 * @testdox Should replace the fee when its id is sent again, and add a fee sent under another id.
	 */
	public function test_repeated_id_replaces_the_fee(): void {
		$this->pos_add_fee( $this->token );
		$this->pos_add_fee( $this->token );
		$this->pos_add_fee(
			$this->token,
			array(
				'name'   => 'Gift wrapping deluxe',
				'amount' => '400',
			)
		);
		$data = $this->pos_add_fee(
			$this->token,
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
		$response = $this->pos_add_fee( $this->token, $fee );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( array(), $this->pos_get_cart( $this->token )['fees'] );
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

		$this->pos_add_fee( $this->token, array( 'amount' => '1000' ) );
		$data = $this->pos_add_fee(
			$this->token,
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
		$response = $this->pos_add_fee( '' );
		$token    = $response->get_headers()['Cart-Token'];

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array(), $response->get_data()['fees'] );
		$this->assertSame( '0', $response->get_data()['totals']->total_price );

		$data = $this->pos_add_items( array( array( 'id' => $this->product_id ) ), $token )->get_data();

		$this->assertSame( array( 'fee-1' ), wp_list_pluck( $data['fees'], 'key' ) );
		$this->assertSame( '1250', $data['totals']->total_price );
	}

	/**
	 * @testdox Should not add the fee on a web request that loads the same session.
	 */
	public function test_web_request_gets_no_fee(): void {
		$this->pos_add_fee( $this->token );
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
	 * @testdox Should keep the stored fees when a cart is emptied outside a POS request.
	 */
	public function test_cart_emptied_outside_a_pos_request_keeps_the_fees(): void {
		$fees = array( 'fee-1' => array( 'name' => 'Gift wrapping' ) );
		wc_load_cart();
		WC()->session->set( 'pos_fees', $fees );

		WC()->cart->empty_cart();

		$this->assertSame( $fees, WC()->session->get( 'pos_fees' ) );
		WC()->session->set( 'pos_fees', null );
	}

	/**
	 * @testdox Should remove the fee, keep the other one, and keep the change for the next request.
	 */
	public function test_removes_the_fee(): void {
		$this->pos_add_fee( $this->token );
		$this->pos_add_fee(
			$this->token,
			array(
				'id'     => 'fee-2',
				'amount' => '100',
			)
		);

		$response = $this->pos_request( 'POST', '/cart/remove-fee', $this->token, array( 'id' => 'fee-1' ) );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $data ) );
		$this->assertSame( array( 'fee-2' ), wp_list_pluck( $data['fees'], 'key' ) );
		$this->assertSame( '100', $data['totals']->total_fees );
		$this->assertSame( '1100', $data['totals']->total_price );
		$this->assertSame( '1100', $this->pos_get_cart( $this->token )['totals']->total_price, 'The removal must be saved to the cart session.' );
	}

	/**
	 * @testdox Should refuse to remove a fee without an id, and under an id the cart has no fee for, and leave the cart as it was.
	 */
	public function test_remove_fee_refuses_a_missing_or_unknown_id(): void {
		$this->pos_add_fee( $this->token );

		$missing = $this->pos_request( 'POST', '/cart/remove-fee', $this->token );
		$unknown = $this->pos_request( 'POST', '/cart/remove-fee', $this->token, array( 'id' => 'no-such-fee' ) );

		$this->assertSame( 400, $missing->get_status() );
		$this->assertSame( 'rest_missing_callback_param', $missing->get_data()['code'] );
		$this->assertSame( 409, $unknown->get_status() );
		$this->assertSame( 'woocommerce_pos_cart_fee_invalid_id', $unknown->get_data()['code'] );
		$this->assertSame( '1250', $this->pos_get_cart( $this->token )['totals']->total_price );
	}
}
