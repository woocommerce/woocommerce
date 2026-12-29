<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\POS\StoreApi\Routes;

use Automattic\WooCommerce\Tests\Blocks\Helpers\FixtureData;
use Automattic\WooCommerce\Tests\Internal\POS\StoreApi\PosStoreApiTestCase;

/**
 * Tests for the POS CartUpdateItem route.
 */
class CartUpdateItemTest extends PosStoreApiTestCase {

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
	 * Send a update-item request on the cart of setUp().
	 *
	 * @param array<string, mixed> $body Body parameters.
	 * @return \WP_REST_Response
	 */
	private function send( array $body ): \WP_REST_Response {
		return $this->pos_request( 'POST', '/cart/update-item', $this->token, $body );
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
	 * @testdox Should set the quantity of the item, return the cart, keep the change for the next request and restore the operator.
	 */
	public function test_sets_the_quantity(): void {
		$response = $this->send(
			array(
				'key'      => $this->keys[0],
				'quantity' => 5,
			)
		);
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $data ) );
		$this->assertSame( array( 5, 1 ), wp_list_pluck( $data['items'], 'quantity' ) );
		$this->assertSame( '5400', $data['totals']->total_price );
		$this->assertArrayHasKey( 'Cart-Token', $response->get_headers() );
		$this->assertSame( $this->operator_id, get_current_user_id(), 'The operator must be the current user again.' );
		$this->assertSame( '5400', $this->get_cart()['totals']->total_price, 'The quantity must be saved to the cart session.' );
	}

	/**
	 * @testdox Should fire the web route's item-updated action with the old and the new quantity, as a guest.
	 */
	public function test_fires_the_shared_action_as_guest(): void {
		$seen = array();
		add_action(
			'internal_woocommerce_cart_item_updated_from_user_request',
			static function ( $key, $new_quantity, $old_quantity ) use ( &$seen ) {
				$seen[] = array( $key, $new_quantity, $old_quantity, get_current_user_id() );
			},
			10,
			3
		);

		$this->send(
			array(
				'key'      => $this->keys[0],
				'quantity' => 3,
			)
		);

		$this->assertSame( array( array( $this->keys[0], 3, 2, 0 ) ), $seen );
	}

	/**
	 * @testdox Should set a quantity above the stock the store has on record, as add-items does on POS.
	 */
	public function test_quantity_above_stock_is_allowed(): void {
		$this->product->set_manage_stock( true );
		$this->product->set_stock_quantity( 1 );
		$this->product->save();

		$response = $this->send(
			array(
				'key'      => $this->keys[0],
				'quantity' => 7,
			)
		);

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( 7, $response->get_data()['items'][0]['quantity'] );
	}

	/**
	 * @testdox Should refuse an unknown item key and a quantity the shared rules do not allow, and leave the cart as it was.
	 */
	public function test_refuses_unknown_key_and_bad_quantity(): void {
		$unknown = $this->send(
			array(
				'key'      => 'no-such-key',
				'quantity' => 2,
			)
		);
		$zero    = $this->send(
			array(
				'key'      => $this->keys[0],
				'quantity' => 0,
			)
		);

		$this->assertSame( 409, $unknown->get_status() );
		$this->assertSame( 'woocommerce_rest_cart_invalid_key', $unknown->get_data()['code'] );
		$this->assertSame( 400, $zero->get_status(), (string) wp_json_encode( $zero->get_data() ) );
		$this->assertSame( '2400', $this->get_cart()['totals']->total_price );
	}

	/**
	 * @testdox Should refuse a request without its parameter, a bad cart token and a caller who cannot manage WooCommerce, and leave the cart as it was.
	 */
	public function test_refuses_bad_requests(): void {
		$body = array(
			'key'      => $this->keys[0],
			'quantity' => 5,
		);

		$missing = $this->send( array() );
		$this->set_request_cart_token( 'garbage' );
		$request = new \WP_REST_Request( 'POST', '/wc/internal/pos/v1/cart/update-item' );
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
						'path' => '/wc/internal/pos/v1/cart/update-item',
						'body' => array(
							'key'      => $this->keys[0],
							'quantity' => 5,
						),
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
		$this->assertSame( '5400', $steps[0]['body']['totals']->total_price );
		$this->assertSame( '5400', $steps[1]['body']['totals']->total_price );
		$this->assertSame( $this->operator_id, get_current_user_id() );
	}
}
