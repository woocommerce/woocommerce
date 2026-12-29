<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\POS\StoreApi;

use Automattic\WooCommerce\Internal\POS\StoreApi\CartSessionLoader;
use Automattic\WooCommerce\Internal\POS\StoreApi\CartToken;
use Automattic\WooCommerce\StoreApi\Authentication;
use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\StoreApi\SessionHandler;
use Automattic\WooCommerce\StoreApi\Utilities\CartController;
use Automattic\WooCommerce\StoreApi\Utilities\CartTokenUtils;

/**
 * Tests for the CartSessionLoader class.
 */
class CartSessionLoaderTest extends PosStoreApiTestCase {

	/**
	 * The System Under Test.
	 *
	 * @var CartSessionLoader
	 */
	private $sut;

	/**
	 * Cart controller handed to the loader, as a route would.
	 *
	 * @var CartController
	 */
	private $cart_controller;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->sut             = new CartSessionLoader();
		$this->cart_controller = new CartController();
	}

	/**
	 * @testdox Should create a guest session with a standard t_ id and a six hour life when the request has no token.
	 */
	public function test_creates_a_guest_session_without_a_token(): void {
		$session = $this->sut->load( $this->cart_controller );

		$this->assertMatchesRegularExpression( '/^t_[0-9a-f]{30}$/', $session['session_id'] );
		$this->assertEqualsWithDelta( time() + 6 * HOUR_IN_SECONDS, $session['expiration'], 5 );
		$this->assertInstanceOf( SessionHandler::class, WC()->session );
		$this->assertSame( $session['session_id'], (string) WC()->session->get_customer_id() );
		$this->assertSame( 0, WC()->customer->get_id(), 'The cart must belong to a guest customer.' );
		$this->assertTrue( WC()->cart->is_empty() );
	}

	/**
	 * @testdox Should load the items added in an earlier call when the next call sends the POS token.
	 */
	public function test_items_are_still_there_on_the_next_call(): void {
		$product = \WC_Helper_Product::create_simple_product();

		$session = $this->sut->load( $this->cart_controller );
		WC()->cart->add_to_cart( $product->get_id(), 2 );
		$this->sut->restore();
		$this->end_http_request();

		$this->set_request_cart_token( CartToken::create( $session['session_id'], $session['expiration'] ) );
		$next_session = $this->sut->load( $this->cart_controller );

		$this->assertSame( $session, $next_session );
		$this->assertSame( array( $product->get_id() => 2 ), WC()->cart->get_cart_item_quantities() );
	}

	/**
	 * @testdox Should refuse a token that is not a valid POS token and leave the request untouched: $_dataName.
	 * @dataProvider provide_refused_tokens
	 *
	 * @param callable $make_token Builds the token.
	 */
	public function test_refuses_a_bad_token_without_starting_a_cart( callable $make_token ): void {
		$token          = $make_token();
		$loaded_session = WC()->session;
		$loaded_cart    = WC()->cart;
		$this->set_request_cart_token( $token );

		try {
			$this->sut->load( $this->cart_controller );
			$this->fail( 'A bad token must not load a cart.' );
		} catch ( RouteException $error ) {
			$this->assertSame( 'woocommerce_pos_invalid_cart_token', $error->getErrorCode() );
			$this->assertSame( 400, $error->getCode() );
		} finally {
			$this->sut->restore();
		}

		$this->assertSame( $loaded_session, WC()->session, 'No session may be started for a bad token.' );
		$this->assertSame( $loaded_cart, WC()->cart );
		$this->assertSame( $token, CartTokenUtils::get_request_cart_token() );
		$this->assertFalse( has_filter( 'woocommerce_session_handler', array( CartSessionLoader::class, 'session_handler_class' ) ) );
	}

	/**
	 * Tokens the loader must refuse.
	 *
	 * @return array<string, array{callable}>
	 */
	public function provide_refused_tokens(): array {
		return array(
			'web cart token'    => array(
				static function () {
					return CartTokenUtils::get_cart_token( 't_0123456789abcdef0123456789abcd' );
				},
			),
			'expired POS token' => array(
				static function () {
					return CartToken::create( 't_0123456789abcdef0123456789abcd', time() - 1 );
				},
			),
			'not a token'       => array(
				static function () {
					return 'garbage';
				},
			),
		);
	}

	/**
	 * @testdox Should drop a cart loaded earlier in the request instead of reading it into the POS session.
	 */
	public function test_drops_a_cart_loaded_earlier_in_the_request(): void {
		$product = \WC_Helper_Product::create_simple_product();
		$this->cart_controller->load_cart();
		$earlier_cart = WC()->cart;
		$earlier_cart->add_to_cart( $product->get_id(), 3 );

		$session = $this->sut->load( $this->cart_controller );
		WC()->cart->calculate_totals();

		$this->assertNotSame( $earlier_cart, WC()->cart );
		$this->assertTrue( WC()->cart->is_empty(), 'The POS cart must not inherit the earlier cart.' );
		$this->assertEmpty( WC()->session->get( 'cart' ), 'The earlier cart must not be written into the POS session.' );
		$this->assertSame( $session['session_id'], (string) WC()->session->get_customer_id() );
	}

	/**
	 * @testdox Should put the request's own token back and stop forcing the session handler once the request is handled.
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $with_token Whether the request arrived with a POS token.
	 */
	public function test_restores_the_request_token( bool $with_token ): void {
		$pos_token = $with_token ? CartToken::create( 't_0123456789abcdef0123456789abcd', time() + 600 ) : '';
		$this->set_request_cart_token( $pos_token );

		$this->sut->load( $this->cart_controller );
		$during = CartTokenUtils::get_request_cart_token();
		$this->sut->restore();

		$this->assertTrue( CartTokenUtils::validate_cart_token( $during ), 'The session handler needs a Store API token while the request is handled.' );
		$this->assertSame( $pos_token, CartTokenUtils::get_request_cart_token() );
		$this->assertFalse( has_filter( 'woocommerce_session_handler', array( CartSessionLoader::class, 'session_handler_class' ) ) );
	}

	/**
	 * @testdox Should still load the POS cart when the Store API session handler switch sees the POS token first, and the switch should change nothing.
	 */
	public function test_store_api_session_handler_switch_ignores_the_pos_token(): void {
		$_SERVER['REQUEST_URI'] = '/wp-json/wc/internal/pos/v1/cart';
		$pos_token              = CartToken::create( 't_0123456789abcdef0123456789abcd', time() + 600 );
		$this->set_request_cart_token( $pos_token );
		$loaded_session = WC()->session;

		$this->assertTrue( WC()->is_store_api_request() );
		$handler = ( new Authentication() )->maybe_use_store_api_session_handler( 'WC_Session_Handler' );

		$this->assertSame( 'WC_Session_Handler', $handler, 'The switch must not accept a POS token as a Store API token.' );
		$this->assertSame( $loaded_session, WC()->session, 'The switch must not load a session.' );

		$session = $this->sut->load( $this->cart_controller );

		$this->assertInstanceOf( SessionHandler::class, WC()->session );
		$this->assertSame( 't_0123456789abcdef0123456789abcd', $session['session_id'] );
		$this->assertSame( $session['session_id'], (string) WC()->session->get_customer_id() );
	}

	/**
	 * @testdox Should keep a POS cart out of reach of the web Store API when it is sent the POS token.
	 */
	public function test_web_store_api_refuses_a_pos_token(): void {
		$product = \WC_Helper_Product::create_simple_product();
		$session = $this->sut->load( $this->cart_controller );
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		$this->sut->restore();
		$this->end_http_request();

		$this->set_request_cart_token( CartToken::create( $session['session_id'], $session['expiration'] ) );
		$read = rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/wc/store/v1/cart' ) );

		$this->assertSame( 0, $read->get_data()['items_count'], 'The web cart route must not open the POS cart.' );
		$this->assertNotSame( $session['session_id'], CartTokenUtils::get_cart_token_payload( (string) ( $read->get_headers()['Cart-Token'] ?? '' ) )['user_id'] );

		$write = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/add-item' );
		$write->set_body_params(
			array(
				'id'       => $product->get_id(),
				'quantity' => 1,
			)
		);
		$this->assertSame( 401, rest_get_server()->dispatch( $write )->get_status(), 'Without a valid web token a write needs a nonce.' );
	}
}
