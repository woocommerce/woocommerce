<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\POS\StoreApi\Routes;

use Automattic\WooCommerce\Tests\Blocks\Helpers\FixtureData;
use Automattic\WooCommerce\Tests\Internal\POS\StoreApi\PosStoreApiTestCase;

/**
 * Tests for the POS CartUpdateItem and CartRemoveItem routes.
 */
class CartItemRoutesTest extends PosStoreApiTestCase {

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

		$this->log_in_as_operator();
		$response    = $this->pos_add_items(
			array(
				array(
					'id'       => $this->product->get_id(),
					'quantity' => 2,
				),
				array( 'id' => $other->get_id() ),
			)
		);
		$this->token = $response->get_headers()['Cart-Token'];
		$this->keys  = wp_list_pluck( $response->get_data()['items'], 'key' );
	}

	/**
	 * @testdox Should set the quantity, fire the web route's item-updated action as a guest, and keep the change for the next request.
	 */
	public function test_update_item_sets_the_quantity(): void {
		$seen = array();
		add_action(
			'internal_woocommerce_cart_item_updated_from_user_request',
			static function ( $key, $new_quantity, $old_quantity ) use ( &$seen ) {
				$seen[] = array( $key, $new_quantity, $old_quantity, get_current_user_id() );
			},
			10,
			3
		);

		$response = $this->pos_request(
			'POST',
			'/cart/update-item',
			$this->token,
			array(
				'key'      => $this->keys[0],
				'quantity' => 5,
			)
		);
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $data ) );
		$this->assertSame( array( 5, 1 ), wp_list_pluck( $data['items'], 'quantity' ) );
		$this->assertSame( '5400', $data['totals']->total_price );
		$this->assertSame( array( array( $this->keys[0], 5, 2, 0 ) ), $seen );
		$this->assertSame( '5400', $this->pos_get_cart( $this->token )['totals']->total_price, 'The quantity must be saved to the cart session.' );
	}

	/**
	 * @testdox Should set a quantity above the stock the store has on record, as add-items does on POS.
	 */
	public function test_update_item_allows_a_quantity_above_stock(): void {
		$this->product->set_manage_stock( true );
		$this->product->set_stock_quantity( 1 );
		$this->product->save();

		$response = $this->pos_request(
			'POST',
			'/cart/update-item',
			$this->token,
			array(
				'key'      => $this->keys[0],
				'quantity' => 7,
			)
		);

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( 7, $response->get_data()['items'][0]['quantity'] );
	}

	/**
	 * @testdox Should remove the item and keep the change for the next request, and leave an empty cart on its token after the last item.
	 */
	public function test_remove_item_removes_the_item(): void {
		$response = $this->pos_request( 'POST', '/cart/remove-item', $this->token, array( 'key' => $this->keys[1] ) );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $data ) );
		$this->assertSame( array( $this->keys[0] ), wp_list_pluck( $data['items'], 'key' ) );
		$this->assertSame( '2000', $data['totals']->total_price );
		$this->assertSame( '2000', $this->pos_get_cart( $this->token )['totals']->total_price, 'The removal must be saved to the cart session.' );

		$last = $this->pos_request( 'POST', '/cart/remove-item', $this->token, array( 'key' => $this->keys[0] ) );

		$this->assertSame( 200, $last->get_status() );
		$this->assertSame( 0, $last->get_data()['items_count'] );
		$this->assertSame( $this->get_response_session_id( $response ), $this->get_response_session_id( $last ) );
	}

	/**
	 * @testdox Should refuse the request and leave the cart as it was: $_dataName.
	 * @dataProvider provide_refused_requests
	 *
	 * @param string               $path   Path of the route.
	 * @param array<string, mixed> $body   Body parameters.
	 * @param int                  $status Expected response status.
	 * @param string               $code   Expected error code.
	 */
	public function test_refuses_invalid_requests( string $path, array $body, int $status, string $code ): void {
		$response = $this->pos_request( 'POST', $path, $this->token, $body );

		$this->assertSame( $status, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( $code, $response->get_data()['code'] );
		$this->assertSame( '2400', $this->pos_get_cart( $this->token )['totals']->total_price );
	}

	/**
	 * Requests the item routes must refuse.
	 *
	 * @return array<string, array{string, array<string, mixed>, int, string}>
	 */
	public function provide_refused_requests(): array {
		$unknown = array(
			'key'      => 'no-such-key',
			'quantity' => 2,
		);

		return array(
			'update-item without parameters'  => array( '/cart/update-item', array(), 400, 'rest_missing_callback_param' ),
			'update-item with an unknown key' => array( '/cart/update-item', $unknown, 409, 'woocommerce_rest_cart_invalid_key' ),
			'remove-item without parameters'  => array( '/cart/remove-item', array(), 400, 'rest_missing_callback_param' ),
			'remove-item with an unknown key' => array( '/cart/remove-item', array( 'key' => 'no-such-key' ), 409, 'woocommerce_rest_cart_invalid_key' ),
		);
	}
}
