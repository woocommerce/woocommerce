<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\POS\StoreApi\Routes;

use Automattic\WooCommerce\Tests\Blocks\Helpers\FixtureData;
use Automattic\WooCommerce\Tests\Internal\POS\StoreApi\PosStoreApiTestCase;

/**
 * Tests for the POS CartRemoveItem route.
 */
class CartRemoveItemTest extends PosStoreApiTestCase {

	/**
	 * The operator's user id.
	 *
	 * @var int
	 */
	private int $operator_id;

	/**
	 * Token of a cart holding two of a product at 10 and one of a product at 4.
	 *
	 * @var string
	 */
	private string $token;

	/**
	 * Cart item keys of the two products, the one at 10 first.
	 *
	 * @var string[]
	 */
	private array $keys;

	/**
	 * The product at 10.
	 *
	 * @var \WC_Product
	 */
	private \WC_Product $product;

	/**
	 * Fill a cart.
	 */
	public function setUp(): void {
		parent::setUp();

		$fixtures      = new FixtureData();
		$this->product = $fixtures->get_simple_product( array( 'regular_price' => 10 ) );
		$other         = $fixtures->get_simple_product( array( 'regular_price' => 4 ) );

		$this->operator_id = $this->log_in_as_operator();
		$response          = $this->pos_add_items(
			array(
				array(
					'id'       => $this->product->get_id(),
					'quantity' => 2,
				),
				array( 'id' => $other->get_id() ),
			)
		);
		$this->token       = $response->get_headers()['Cart-Token'];
		$this->keys        = wp_list_pluck( $response->get_data()['items'], 'key' );
	}

	/**
	 * Send a remove-item request on the cart of setUp().
	 *
	 * @param array<string, mixed> $body Body parameters.
	 * @return \WP_REST_Response
	 */
	private function send( array $body ): \WP_REST_Response {
		return $this->pos_request( 'POST', '/cart/remove-item', $this->token, $body );
	}

	/**
	 * The cart of setUp() as it is now.
	 *
	 * @return array<string, mixed>
	 */
	private function get_cart(): array {
		return $this->pos_request( 'GET', '/cart', $this->token )->get_data();
	}

	/**
	 * @testdox Should remove the item, return the cart, keep the change for the next request and restore the operator.
	 */
	public function test_removes_the_item(): void {
		$response = $this->send( array( 'key' => $this->keys[1] ) );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $data ) );
		$this->assertSame( array( $this->keys[0] ), wp_list_pluck( $data['items'], 'key' ) );
		$this->assertSame( '2000', $data['totals']->total_price );
		$this->assertArrayHasKey( 'Cart-Token', $response->get_headers() );
		$this->assertSame( $this->operator_id, get_current_user_id(), 'The operator must be the current user again.' );
		$this->assertSame( '2000', $this->get_cart()['totals']->total_price, 'The removal must be saved to the cart session.' );
	}

	/**
	 * @testdox Should leave an empty cart, still on its token, when the last item is removed.
	 */
	public function test_removing_the_last_item_leaves_an_empty_cart(): void {
		$this->send( array( 'key' => $this->keys[0] ) );
		$response = $this->send( array( 'key' => $this->keys[1] ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 0, $response->get_data()['items_count'] );
		$this->assertArrayHasKey( 'Cart-Token', $response->get_headers() );
	}

	/**
	 * @testdox Should refuse an unknown item key and leave the cart as it was.
	 */
	public function test_refuses_an_unknown_key(): void {
		$response = $this->send( array( 'key' => 'no-such-key' ) );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'woocommerce_rest_cart_invalid_key', $response->get_data()['code'] );
		$this->assertSame( '2400', $this->get_cart()['totals']->total_price );
		$this->assertSame( $this->operator_id, get_current_user_id() );
	}

	/**
	 * @testdox Should refuse a request without its parameter, a bad cart token and a caller who cannot manage WooCommerce, and leave the cart as it was.
	 */
	public function test_refuses_bad_requests(): void {
		$body = array( 'key' => $this->keys[1] );

		$missing = $this->send( array() );
		$this->set_request_cart_token( 'garbage' );
		$request = new \WP_REST_Request( 'POST', '/wc/internal/pos/v1/cart/remove-item' );
		$request->set_body_params( $body );
		$bad_token = rest_get_server()->dispatch( $request );
		$operator  = get_current_user_id();
		wp_set_current_user( 0 );
		$guest = $this->send( $body );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'customer' ) ) );
		$customer = $this->send( $body );
		wp_set_current_user( $this->operator_id );

		$this->assertSame( 400, $missing->get_status() );
		$this->assertSame( 'rest_missing_callback_param', $missing->get_data()['code'] );
		$this->assertSame( 400, $bad_token->get_status() );
		$this->assertSame( 'woocommerce_pos_invalid_cart_token', $bad_token->get_data()['code'] );
		$this->assertSame( $this->operator_id, $operator, 'The operator must be the current user again after a refused token.' );
		$this->assertSame( 401, $guest->get_status() );
		$this->assertSame( 403, $customer->get_status() );
		$this->assertSame( 'woocommerce_pos_cannot_access', $customer->get_data()['code'] );
		$this->assertSame( '2400', $this->get_cart()['totals']->total_price );
	}

	/**
	 * @testdox Should work as a step of a batch, on the cart token of the batch.
	 */
	public function test_works_in_a_batch(): void {
		$response = $this->pos_request(
			'POST',
			'/batch',
			$this->token,
			array(
				'requests' => array(
					array(
						'path' => '/wc/internal/pos/v1/cart/remove-item',
						'body' => array( 'key' => $this->keys[1] ),
					),
					array(
						'method' => 'GET',
						'path'   => '/wc/internal/pos/v1/cart',
					),
				),
			)
		);

		$this->assertSame( 207, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$steps = $response->get_data()['responses'];
		$this->assertSame( array( 200, 200 ), array_column( $steps, 'status' ), (string) wp_json_encode( $steps ) );
		$this->assertSame( '2000', $steps[0]['body']['totals']->total_price );
		$this->assertSame( '2000', $steps[1]['body']['totals']->total_price );
		$this->assertSame( $this->operator_id, get_current_user_id() );
	}
}
