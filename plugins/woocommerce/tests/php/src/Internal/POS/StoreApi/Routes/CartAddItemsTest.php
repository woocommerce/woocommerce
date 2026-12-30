<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\POS\StoreApi\Routes;

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Internal\POS\StoreApi\CartToken;
use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\Tests\Blocks\Helpers\FixtureData;
use Automattic\WooCommerce\Tests\Internal\POS\StoreApi\PosStoreApiTestCase;

/**
 * Tests for the POS CartAddItems route.
 */
class CartAddItemsTest extends PosStoreApiTestCase {

	/**
	 * Products the tests add to the cart.
	 *
	 * @var \WC_Product[]
	 */
	private array $products;

	/**
	 * Create the products and log in.
	 */
	public function setUp(): void {
		parent::setUp();

		$fixtures       = new FixtureData();
		$this->products = array(
			$fixtures->get_simple_product(
				array(
					'name'          => 'POS Product 1',
					'regular_price' => 10,
				)
			),
			$fixtures->get_simple_product(
				array(
					'name'          => 'POS Product 2',
					'regular_price' => 7,
				)
			),
			$fixtures->get_simple_product(
				array(
					'name'          => 'POS Product 3',
					'regular_price' => 3,
				)
			),
		);

		$this->log_in_as_operator();
	}

	/**
	 * @testdox Should add every item of the request and return the cart in the shared schema.
	 */
	public function test_adds_several_items(): void {
		$response = $this->pos_request(
			'POST',
			'/cart/add-items',
			'',
			array(
				'items' => array(
					array(
						'id'       => $this->products[0]->get_id(),
						'quantity' => 2,
					),
					array( 'id' => $this->products[1]->get_id() ),
					array(
						'id'       => $this->products[2]->get_id(),
						'quantity' => 1,
					),
				),
			)
		);
		$data     = $response->get_data();

		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( 4, $data['items_count'] );
		$this->assertSame(
			array( $this->products[0]->get_id(), $this->products[1]->get_id(), $this->products[2]->get_id() ),
			wp_list_pluck( $data['items'], 'id' )
		);
		$this->assertSame( array( 2, 1, 1 ), wp_list_pluck( $data['items'], 'quantity' ) );
		$this->assertSame( '3000', $data['totals']->total_items );

		$next = $this->pos_request( 'GET', '/cart', $response->get_headers()['Cart-Token'] )->get_data();

		$this->assertSame( 4, $next['items_count'], 'The items must be saved to the cart session.' );
	}

	/**
	 * @testdox Should calculate totals once for the request while the per-item hooks still run for every item.
	 */
	public function test_calculates_totals_once(): void {
		$counts  = array(
			'totals' => 0,
			'data'   => 0,
			'added'  => 0,
			'core'   => 0,
		);
		$notes   = array();
		$counter = static function ( string $key ) use ( &$counts ) {
			return static function ( $value = null ) use ( &$counts, $key ) {
				++$counts[ $key ];
				return $value;
			};
		};
		add_action( 'woocommerce_before_calculate_totals', $counter( 'totals' ) );
		add_action( 'internal_woocommerce_cart_item_added_from_user_request', $counter( 'added' ) );
		add_action( 'woocommerce_add_to_cart', $counter( 'core' ) );
		add_filter( 'woocommerce_store_api_add_to_cart_data', $counter( 'data' ) );
		add_filter(
			'woocommerce_store_api_add_to_cart_data',
			static function ( $data, $request ) use ( &$notes ) {
				$notes[] = $request['note'];
				return $data;
			},
			10,
			2
		);

		$response = $this->pos_request(
			'POST',
			'/cart/add-items',
			'',
			array(
				'items' => array(
					array(
						'id'   => $this->products[0]->get_id(),
						'note' => 'first',
					),
					array(
						'id'   => $this->products[1]->get_id(),
						'note' => 'second',
					),
					array(
						'id'   => $this->products[2]->get_id(),
						'note' => 'third',
					),
				),
			)
		);

		$this->assertSame( 201, $response->get_status() );
		$this->assertSame(
			array(
				'totals' => 1,
				'data'   => 3,
				'added'  => 3,
				'core'   => 3,
			),
			$counts
		);
		$this->assertSame( array( 'first', 'second', 'third' ), $notes, 'Extensions must be able to read each item\'s own data.' );
		$this->assertSame( '2000', $response->get_data()['totals']->total_price );
	}

	/**
	 * @testdox Should leave WC_Cart recalculating totals after each added item once the request is handled.
	 */
	public function test_restores_per_item_totals(): void {
		$cart = null;
		$this->register_probe_route(
			static function () use ( &$cart ) {
				$cart = WC()->cart;
				return array();
			}
		);

		$this->set_request_cart_token( '' );
		rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/wc/internal/pos/v1/test-probe' ) );
		$request = new \WP_REST_Request( 'POST', '/wc/internal/pos/v1/cart/add-items' );
		$request->set_body_params( array( 'items' => array( array( 'id' => $this->products[0]->get_id() ) ) ) );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( 20, has_action( 'woocommerce_add_to_cart', array( $cart, 'calculate_totals' ) ) );
	}

	/**
	 * @testdox Should leave the cart as it was and report a result for each item when one of them cannot be added.
	 */
	public function test_failing_item_leaves_the_cart_untouched(): void {
		$this->products[2]->set_status( 'draft' );
		$this->products[2]->save();
		$first = $this->pos_request( 'POST', '/cart/add-items', '', array( 'items' => array( array( 'id' => $this->products[0]->get_id() ) ) ) );
		$token = $first->get_headers()['Cart-Token'];

		$response = $this->pos_request(
			'POST',
			'/cart/add-items',
			$token,
			array(
				'items' => array(
					array(
						'id'       => $this->products[1]->get_id(),
						'quantity' => 2,
					),
					array( 'id' => $this->products[2]->get_id() ),
					array(
						'id'       => $this->products[0]->get_id(),
						'quantity' => 5,
					),
					array( 'id' => 999999 ),
				),
			)
		);
		$data     = $response->get_data();

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'woocommerce_pos_cart_add_items_failed', $data['code'] );
		$this->assertSame( $data['data']['items'][1]['message'], $data['message'], 'The message is the first failed item\'s.' );
		$this->assertSame(
			array(
				array(
					'index'   => 0,
					'id'      => $this->products[1]->get_id(),
					'success' => true,
				),
				array(
					'index'   => 1,
					'id'      => $this->products[2]->get_id(),
					'success' => false,
					'code'    => 'woocommerce_rest_product_not_purchasable',
				),
				array(
					'index'   => 2,
					'id'      => $this->products[0]->get_id(),
					'success' => true,
				),
				array(
					'index'   => 3,
					'id'      => 999999,
					'success' => false,
					'code'    => 'woocommerce_rest_cart_invalid_product',
				),
			),
			array_map(
				static function ( array $item ) {
					unset( $item['message'] );
					return $item;
				},
				$data['data']['items']
			)
		);

		$cart = $this->pos_request( 'GET', '/cart', $token )->get_data();

		$this->assertSame( array( $this->products[0]->get_id() ), wp_list_pluck( $cart['items'], 'id' ) );
		$this->assertSame( 1, $cart['items'][0]['quantity'] );
		$this->assertSame( '1000', $cart['totals']->total_price );
	}

	/**
	 * Start a cart holding two of the first product, a coupon and a fee.
	 *
	 * @return string The cart token.
	 */
	private function start_cart_with_coupon_and_fee(): string {
		( new FixtureData() )->get_coupon(
			array(
				'code'   => 'one-off',
				'amount' => 1,
			)
		);
		$items = array(
			array(
				'id'       => $this->products[0]->get_id(),
				'quantity' => 2,
			),
		);
		$token = (string) $this->pos_request( 'POST', '/cart/add-items', '', array( 'items' => $items ) )->get_headers()['Cart-Token'];
		$this->pos_request( 'POST', '/cart/apply-coupon', $token, array( 'code' => 'one-off' ) );
		$this->pos_request(
			'POST',
			'/cart/add-fee',
			$token,
			array(
				'id'     => 'fee-1',
				'name'   => 'Gift wrapping',
				'amount' => '250',
			)
		);

		return $token;
	}

	/**
	 * What a cart response says about the cart's items, coupons, fees and total.
	 *
	 * @param array<string, mixed> $cart Cart response data.
	 * @return array<string, mixed>
	 */
	private function summarize_cart( array $cart ): array {
		return array(
			'items'   => array_column( $cart['items'], 'quantity', 'id' ),
			'coupons' => wp_list_pluck( $cart['coupons'], 'code' ),
			'fees'    => wp_list_pluck( $cart['fees'], 'name' ),
			'total'   => $cart['totals']->total_price,
		);
	}

	/**
	 * @testdox Should add to what the cart holds, keeping its coupons and fees, when replace is not sent or false.
	 * @testWith [{}]
	 *           [{"replace": false}]
	 *
	 * @param array<string, mixed> $params Body parameters besides the items.
	 */
	public function test_adds_to_the_cart_by_default( array $params ): void {
		$token = $this->start_cart_with_coupon_and_fee();

		$response = $this->pos_request( 'POST', '/cart/add-items', $token, array_merge( $params, array( 'items' => array( array( 'id' => $this->products[0]->get_id() ) ) ) ) );

		$this->assertSame( 201, $response->get_status() );
		$this->assertSame(
			array(
				'items'   => array( $this->products[0]->get_id() => 3 ),
				'coupons' => array( 'one-off' ),
				'fees'    => array( 'Gift wrapping' ),
				'total'   => '3150',
			),
			$this->summarize_cart( $response->get_data() )
		);
	}

	/**
	 * @testdox Should drop the items, coupons and fees the cart holds before adding the items when replace is true.
	 */
	public function test_replace_empties_the_cart_first(): void {
		$token = $this->start_cart_with_coupon_and_fee();

		$response = $this->pos_request(
			'POST',
			'/cart/add-items',
			$token,
			array(
				'replace' => true,
				'items'   => array( array( 'id' => $this->products[1]->get_id() ) ),
			)
		);

		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( CartToken::get_session( $token ), CartToken::get_session( $response->get_headers()['Cart-Token'] ), 'The cart keeps its session.' );
		$expected = array(
			'items'   => array( $this->products[1]->get_id() => 1 ),
			'coupons' => array(),
			'fees'    => array(),
			'total'   => '700',
		);
		$this->assertSame( $expected, $this->summarize_cart( $response->get_data() ) );
		$this->assertSame( $expected, $this->summarize_cart( $this->pos_request( 'GET', '/cart', $token )->get_data() ), 'The stored cart is the replaced one.' );
	}

	/**
	 * @testdox Should leave the items, coupons and fees of the cart as they were when an item fails with replace.
	 */
	public function test_failed_replace_leaves_the_cart_untouched(): void {
		$token  = $this->start_cart_with_coupon_and_fee();
		$before = $this->summarize_cart( $this->pos_request( 'GET', '/cart', $token )->get_data() );

		$response = $this->pos_request(
			'POST',
			'/cart/add-items',
			$token,
			array(
				'replace' => true,
				'items'   => array(
					array( 'id' => $this->products[1]->get_id() ),
					array( 'id' => 999999 ),
				),
			)
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'woocommerce_pos_cart_add_items_failed', $response->get_data()['code'] );
		$this->assertSame(
			array(
				'items'   => array( $this->products[0]->get_id() => 2 ),
				'coupons' => array( 'one-off' ),
				'fees'    => array( 'Gift wrapping' ),
				'total'   => '2150',
			),
			$before
		);
		$this->assertSame( $before, $this->summarize_cart( $this->pos_request( 'GET', '/cart', $token )->get_data() ) );
	}

	/**
	 * @testdox Should keep the order of a failed checkout in the session when a replace is refused.
	 */
	public function test_failed_replace_keeps_the_session_order(): void {
		$token    = $this->start_cart_with_coupon_and_fee();
		$callback = static function () {
			throw new RouteException( 'test_extension_failure', 'An extension refused the order.', 400 );
		};
		add_action( 'woocommerce_store_api_checkout_order_processed', $callback );
		$this->pos_request( 'POST', '/checkout', $token );
		remove_action( 'woocommerce_store_api_checkout_order_processed', $callback );
		$this->pos_request(
			'POST',
			'/cart/add-items',
			$token,
			array(
				'replace' => true,
				'items'   => array( array( 'id' => 999999 ) ),
			)
		);

		$response = $this->pos_request( 'POST', '/checkout', $token );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertCount( 1, wc_get_orders( array( 'status' => array_merge( array_keys( wc_get_order_statuses() ), array( 'wc-checkout-draft', OrderStatus::AUTO_DRAFT ) ) ) ), 'The retried checkout reuses the order of the failed one.' );
	}

	/**
	 * @testdox Should add a variation, by its own id or by its parent's id and attributes.
	 */
	public function test_adds_variations(): void {
		$fixtures  = new FixtureData();
		$variable  = $fixtures->get_variable_product(
			array( 'name' => 'POS Variable' ),
			array( $fixtures->get_product_attribute( 'size', array( 'small', 'large' ) ) )
		);
		$small     = $fixtures->get_variation_product( $variable->get_id(), array( 'pa_size' => 'small' ) );
		$large     = $fixtures->get_variation_product( $variable->get_id(), array( 'pa_size' => 'large' ), array( 'regular_price' => '12' ) );
		$attribute = static function ( string $value ) {
			return array(
				array(
					'attribute' => 'pa_size',
					'value'     => $value,
				),
			);
		};

		$response = $this->pos_request(
			'POST',
			'/cart/add-items',
			'',
			array(
				'items' => array(
					array(
						'id'        => $small->get_id(),
						'variation' => $attribute( 'small' ),
					),
					array(
						'id'        => $variable->get_id(),
						'quantity'  => 2,
						'variation' => $attribute( 'large' ),
					),
				),
			)
		);
		$data     = $response->get_data();

		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( array( $small->get_id(), $large->get_id() ), wp_list_pluck( $data['items'], 'id' ) );
		$this->assertSame( 'large', $data['items'][1]['variation'][0]['value'] );
		$this->assertSame( '3400', $data['totals']->total_price );
	}

	/**
	 * @testdox Should refuse a request whose items are missing, empty or malformed: $_dataName.
	 * @dataProvider provide_invalid_bodies
	 *
	 * @param array<string, mixed> $body Request body.
	 */
	public function test_refuses_invalid_bodies( array $body ): void {
		$response = $this->pos_request( 'POST', '/cart/add-items', '', $body );

		$this->assertSame( 400, $response->get_status() );
		$this->assertArrayNotHasKey( 'Cart-Token', $response->get_headers() );
	}

	/**
	 * Bodies the route must refuse before touching the cart.
	 *
	 * @return array<string, array{array<string, mixed>}>
	 */
	public function provide_invalid_bodies(): array {
		return array(
			'no items'        => array( array() ),
			'empty items'     => array( array( 'items' => array() ) ),
			'items not array' => array( array( 'items' => 'x' ) ),
			'item without id' => array( array( 'items' => array( array( 'quantity' => 1 ) ) ) ),
		);
	}

	/**
	 * @testdox Should refuse a caller who cannot manage WooCommerce.
	 */
	public function test_requires_permission(): void {
		wp_set_current_user( 0 );

		$response = $this->pos_request( 'POST', '/cart/add-items', '', array( 'items' => array( array( 'id' => $this->products[0]->get_id() ) ) ) );

		$this->assertSame( 401, $response->get_status() );
	}
}
