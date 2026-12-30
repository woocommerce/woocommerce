<?php
/**
 * UCP Cart Route Tests.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\StoreApi\Routes;

use Automattic\WooCommerce\StoreApi\Routes\V1\Ucp\AbstractCartRoute;
use Automattic\WooCommerce\StoreApi\SessionHandler;
use Automattic\WooCommerce\StoreApi\Utilities\CartTokenUtils;
use Automattic\WooCommerce\StoreApi\Utilities\Ucp\CartMapper;
use Automattic\WooCommerce\StoreApi\Utilities\Ucp\Utils;

/**
 * Tests for the /wc/ucp/v1/carts endpoints.
 */
class UcpCart extends UcpCartTestCase {
	/**
	 * Protocol version the suite runs under.
	 */
	protected const VERSION = '2026-04-08';

	/**
	 * Published product IDs shared by the class, oldest first.
	 *
	 * @var int[]
	 */
	private static $product_ids = array();

	/**
	 * A product with exactly one unit in stock.
	 *
	 * @var int
	 */
	private static $limited_stock_id = 0;

	/**
	 * Variable parent id and one of its variation ids.
	 *
	 * @var array{parent: int, variation: int}
	 */
	private static $variable = array(
		'parent'    => 0,
		'variation' => 0,
	);

	/**
	 * The global size attribute the class fixtures created, or 0 when one already existed.
	 *
	 * @var int
	 */
	private static $size_attribute_id = 0;

	/**
	 * Create immutable fixtures before route registration starts.
	 */
	public static function wpSetUpBeforeClass(): void {
		$products = self::create_class_fixture_products(
			array(
				array(
					'name'          => 'UCP Cart Mug',
					'regular_price' => '19.99',
					'price'         => '19.99',
					'sku'           => 'ucp-cart-mug',
				),
				array(
					'name'          => 'UCP Cart Poster',
					'regular_price' => '5.00',
					'price'         => '5.00',
					'sku'           => 'ucp-cart-poster',
				),
			)
		);

		self::$product_ids = array_map(
			static function ( $product ) {
				return $product->get_id();
			},
			$products
		);

		$limited = self::create_class_fixture_products(
			array(
				array(
					'name'           => 'UCP Cart Last One',
					'regular_price'  => '9.00',
					'price'          => '9.00',
					'manage_stock'   => true,
					'stock_quantity' => 1,
				),
			)
		);

		self::$limited_stock_id = $limited[0]->get_id();

		$fixtures             = new \Automattic\WooCommerce\Tests\Blocks\Helpers\FixtureData();
		$attribute_ids_before = array_map( 'intval', wc_get_attribute_taxonomy_ids() );
		$size                 = $fixtures->get_product_attribute( 'size', array( 'small', 'large' ) );
		// The helper matches "size" as a label before a slug, so check the ID it returns, not the slug.
		$size_existed            = in_array( (int) $size['attribute_id'], $attribute_ids_before, true );
		self::$size_attribute_id = $size_existed ? 0 : $size['attribute_id'];
		$parent                  = $fixtures->get_variable_product( array( 'name' => 'UCP Cart Tee' ), array( $size ) );
		$variation               = $fixtures->get_variation_product(
			$parent->get_id(),
			array( 'pa_size' => 'small' ),
			array( 'regular_price' => '12.00' )
		);

		// Sync so the parent reports a price and therefore passes is_purchasable(), as a
		// real variable product does — that is what makes the parent reach add_to_cart
		// unless the route refuses it first.
		\WC_Product_Variable::sync( $parent->get_id() );

		self::$variable = array(
			'parent'    => $parent->get_id(),
			'variation' => $variation->get_id(),
		);
	}

	/**
	 * Delete class fixtures.
	 */
	public static function wpTearDownAfterClass(): void {
		self::delete_class_fixture_products(
			array_merge(
				self::$product_ids,
				array( self::$limited_stock_id, self::$variable['variation'], self::$variable['parent'] )
			)
		);

		// Class fixtures are committed, so a created attribute would outlive the class, and a later
		// fixture asking for a "Size" attribute would get this one with its lowercase label.
		if ( self::$size_attribute_id ) {
			wc_delete_attribute( self::$size_attribute_id );
			self::$size_attribute_id = 0;
		}
	}

	/**
	 * Start every test from a fresh request, as a UCP client would.
	 */
	protected function setUp(): void {
		parent::setUp();

		// No request has run yet, so there is nothing to persist. Saving here would write the harness's own
		// session, and leave its cookie flag and its concurrency baseline changed for every later test.
		$this->simulate_new_request( '', false );
	}

	/**
	 * Dispatch a request with a JSON body.
	 *
	 * @param string $method HTTP method.
	 * @param string $path Route path under /wc/ucp/v1.
	 * @param array  $body Request body.
	 * @return \WP_REST_Response
	 */
	protected function request( string $method, string $path, array $body = array() ) {
		$request = new \WP_REST_Request( $method, '/wc/ucp/v1' . $path );
		$request->set_header( 'content-type', 'application/json' );

		// This class names no version, as an agent of the default one may; a subclass names its own.
		if ( self::VERSION !== static::VERSION ) {
			$request->set_header( 'UCP-Agent', 'profile="https://agent.example/profile.json"; version="' . static::VERSION . '"' );
		}

		// A write needs a key of its own, since idempotency is enforced by default. The
		// key is what these tests are not about: see the UcpIdempotency suite for that.
		$request->set_header( 'Idempotency-Key', wp_generate_uuid4() );
		$request->set_body( wp_json_encode( $body ) );

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Create a cart holding the given line items.
	 *
	 * @param array $line_items UCP line items.
	 * @return array The response data.
	 */
	private function create_cart( array $line_items ): array {
		$response = $this->request( 'POST', '/carts', array( 'line_items' => $line_items ) );

		$this->assertSame( 200, $response->get_status() );

		return $response->get_data();
	}

	/**
	 * Build a UCP line item for one of the fixture products.
	 *
	 * @param int $index Fixture index.
	 * @param int $quantity Quantity.
	 * @return array
	 */
	protected function line_item( int $index, int $quantity ): array {
		return array(
			'item'     => array( 'id' => (string) self::$product_ids[ $index ] ),
			'quantity' => $quantity,
		);
	}

	/**
	 * Start a request the way a fresh HTTP request would.
	 *
	 * The session and cart are loaded once per process. Persist what the current
	 * request would save on shutdown, then drop them and the "loaded" marker so the
	 * next route builds its own session handler through `wc_load_cart()`, exactly as a
	 * real REST request does; a UCP route then binds the token handler to the token it
	 * minted or was given.
	 *
	 * @param string $cart_token Cart token the next request carries, or '' for none.
	 * @param bool   $persist    Whether to save the current session first, as the end of a request does.
	 */
	private function simulate_new_request( string $cart_token = '', bool $persist = true ): void {
		if ( $persist && WC()->session ) {
			// WC_Session_Handler::save_data() is a no-op without a session cookie, and no
			// cookie is ever sent in this suite. A real cart request sets one through
			// woocommerce_set_cart_cookies, so flip the same flag before saving.
			if ( WC()->session instanceof \WC_Session_Handler ) {
				$has_cookie = new \ReflectionProperty( WC()->session, '_has_cookie' );
				$has_cookie->setAccessible( true );
				$has_cookie->setValue( WC()->session, true );
			}

			WC()->session->save_data();
		}

		if ( '' === $cart_token ) {
			unset( $_SERVER['HTTP_CART_TOKEN'] );
		} else {
			$_SERVER['HTTP_CART_TOKEN'] = $cart_token;
		}

		WC()->session  = null;
		WC()->customer = null;
		WC()->cart     = null;
		// Per-process "already done" markers a real request would not carry over.
		unset( $GLOBALS['wp_actions']['woocommerce_load_cart_from_session'], $GLOBALS['wp_actions']['woocommerce_after_calculate_totals'] );
	}

	/**
	 * Read one entry out of a UCP totals array.
	 *
	 * @param array  $totals Totals array.
	 * @param string $type Total type.
	 * @return int|null
	 */
	private function total( array $totals, string $type ) {
		foreach ( $totals as $entry ) {
			if ( $type === $entry['type'] ) {
				return $entry['amount'];
			}
		}

		return null;
	}

	/**
	 * The routes must not exist unless a site opts in.
	 */
	public function test_routes_are_not_registered_by_default(): void {
		delete_option( self::FEATURE_OPTION );
		$this->initialize_store_api_server();

		$this->assertSame( 404, $this->request( 'POST', '/carts' )->get_status() );
		$this->assertSame( 404, $this->request( 'GET', '/carts/abc' )->get_status() );
		$this->assertSame( 404, $this->request( 'POST', '/carts/abc/cancel' )->get_status() );
	}

	/**
	 * A UCP cart route never reads the browser's session cookie.
	 *
	 * Cart creation carries no token, so the parent would leave the cookie handler in
	 * place and bind the route to whatever cart the caller's cookie names. With
	 * `line_items` read as the complete desired state, a cross-site POST would then
	 * rewrite that shopper's cart, and `requires_nonce()` returning false leaves nothing
	 * else in the way. The handler is fixed for every route here instead.
	 */
	public function test_cart_routes_never_bind_to_the_session_cookie(): void {
		unset( $_SERVER['HTTP_CART_TOKEN'] );

		$routes = new \Automattic\WooCommerce\StoreApi\RoutesController( new \Automattic\WooCommerce\StoreApi\SchemaController( $this->mock_extend ) );
		$route  = $routes->get( 'ucp-carts', 'ucp' );

		$bind = new \ReflectionMethod( $route, 'load_cart_session' );
		$bind->setAccessible( true );
		$bind->invoke( $route, new \WP_REST_Request( 'POST', '/wc/ucp/v1/carts' ) );

		$this->assertSame(
			SessionHandler::class,
			apply_filters( 'woocommerce_session_handler', \WC_Session_Handler::class )
		);
	}

	/**
	 * A request naming more lines than the ceiling is refused before any product lookup.
	 */
	public function test_create_cart_refuses_too_many_line_items(): void {
		$line_items = array_fill( 0, AbstractCartRoute::LINE_ITEMS_MAX + 1, $this->line_item( 0, 1 ) );

		$response = $this->request( 'POST', '/carts', array( 'line_items' => $line_items ) );
		$data     = $response->get_data();

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'error', $data['ucp']['status'] );
		$this->assertSame( 'VALIDATION_ERROR', $data['messages'][0]['code'] );
		$this->assertSame( '$.line_items', $data['messages'][0]['path'] );

		// Exactly the ceiling is still accepted.
		$this->create_cart( array_slice( $line_items, 0, AbstractCartRoute::LINE_ITEMS_MAX ) );
	}

	/**
	 * A product that exists but no cart line can hold — here a grouped product — is
	 * reported `item_unavailable`, not `not_found`: the id resolves, it just is not orderable.
	 */
	public function test_create_cart_refuses_an_unpurchasable_product_type(): void {
		$grouped = new \WC_Product_Grouped();
		$grouped->set_name( 'UCP Grouped' );
		$grouped_id = $grouped->save();

		$response = $this->request( 'POST', '/carts', array( 'line_items' => array( array( 'item' => array( 'id' => (string) $grouped_id ) ) ) ) );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'error', $data['ucp']['status'] );
		$this->assertSame( 'item_unavailable', $data['messages'][0]['code'] );
		$this->assertSame( '$.line_items[0].item.id', $data['messages'][0]['path'] );
	}

	/**
	 * An id that matches no product at all stays `not_found`, keeping it apart from a
	 * product that exists but cannot be ordered.
	 */
	public function test_create_cart_reports_an_unknown_product_id_as_not_found(): void {
		$response = $this->request( 'POST', '/carts', array( 'line_items' => array( array( 'item' => array( 'id' => '99999999' ) ) ) ) );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'error', $data['ucp']['status'] );
		$this->assertSame( 'not_found', $data['messages'][0]['code'] );
	}

	/**
	 * A quantity-limit refusal is reported as `invalid_quantity`, distinct from a gone item.
	 *
	 * An agent can act on the two differently — fix the quantity vs. drop the line — so the
	 * mapping keeps them apart instead of collapsing both to `item_unavailable`.
	 */
	public function test_update_cart_reports_a_quantity_limit_as_invalid_quantity(): void {
		$created = $this->create_cart( array( $this->line_item( 0, 1 ) ) );

		// Cap the product at one per cart, then ask for two.
		$cap = static function () {
			return 1;
		};
		add_filter( 'woocommerce_store_api_product_quantity_maximum', $cap );

		$response = $this->request( 'PUT', '/carts/' . $created['id'], array( 'line_items' => array( $this->line_item( 0, 2 ) ) ) );
		$data     = $response->get_data();

		remove_filter( 'woocommerce_store_api_product_quantity_maximum', $cap );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'error', $data['ucp']['status'] );
		$this->assertSame( 'invalid_quantity', $data['messages'][0]['code'] );

		// A refused update leaves the cart alone.
		$this->assertCount( 1, $this->request( 'GET', '/carts/' . $created['id'] )->get_data()['line_items'] );
	}

	/**
	 * A failure the Store API base class reports in its own shape is re-shaped for UCP.
	 *
	 * The parent refuses to load a cart whose session failed earlier in the process; that
	 * is the same exit a throwing plugin or a session error reaches.
	 */
	public function test_errors_from_the_store_api_base_class_wear_the_ucp_envelope(): void {
		$cart_id = $this->create_cart( array( $this->line_item( 0, 1 ) ) )['id'];

		\WC_Cart_Session::set_updates_enabled_for_cart( WC()->cart, false );

		$response = $this->request( 'GET', '/carts/' . $cart_id );
		$data     = $response->get_data();

		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( 'error', $data['ucp']['status'] );
		$this->assertSame( 'TRANSPORT_ERROR', $data['messages'][0]['code'] );
		$this->assertSame( 'unrecoverable', $data['messages'][0]['severity'] );
		$this->assertArrayNotHasKey( 'code', $data, 'The Store API error shape must not leak through.' );
	}

	/**
	 * A cart error the parent reports keeps its UCP code and status; only errors UCP has
	 * no name for become transport errors.
	 */
	public function test_parent_errors_keep_their_cart_code(): void {
		$route  = rest_get_server()->get_routes()['/wc/ucp/v1/carts'][0]['callback'][0];
		$method = new \ReflectionMethod( $route, 'error_to_response' );
		$method->setAccessible( true );

		$refused = $method->invoke( $route, new \WP_Error( 'woocommerce_rest_product_out_of_stock', 'Gone.', array( 'status' => 409 ) ) );
		$this->assertSame( 409, $refused->get_status() );
		$this->assertSame( 'out_of_stock', $refused->get_data()['messages'][0]['code'] );
		$this->assertSame( 'recoverable', $refused->get_data()['messages'][0]['severity'] );
		$this->assertSame( 'Gone.', $refused->get_data()['messages'][0]['content'] );

		$unknown = $method->invoke( $route, new \WP_Error( 'woocommerce_rest_cart_error', 'Session failed.', array( 'status' => 500 ) ) );
		$this->assertSame( 500, $unknown->get_status() );
		$this->assertSame( 'TRANSPORT_ERROR', $unknown->get_data()['messages'][0]['code'] );
		$this->assertSame( 'unrecoverable', $unknown->get_data()['messages'][0]['severity'] );
	}

	/**
	 * @testdox Creating a cart answers the UCP cart shape, with amounts in minor units.
	 */
	public function test_create_cart_returns_ucp_cart(): void {
		$data = $this->create_cart( array( $this->line_item( 0, 2 ) ) );

		$this->assertSame( static::VERSION, $data['ucp']['version'] );
		$this->assertSame( 'success', $data['ucp']['status'] );
		// The envelope names only the capability relevant to the operation answered, and its extensions.
		$this->assertSame( array( 'dev.ucp.shopping.cart', 'dev.ucp.shopping.discount' ), array_keys( $data['ucp']['capabilities'] ) );

		$this->assertNotEmpty( $data['id'] );
		$this->assertSame( get_woocommerce_currency(), $data['currency'] );

		$this->assertCount( 1, $data['line_items'] );
		$line_item = $data['line_items'][0];
		$this->assertSame( (string) self::$product_ids[0], $line_item['item']['id'] );
		$this->assertSame( 'UCP Cart Mug', $line_item['item']['title'] );
		$this->assertSame( 1999, $line_item['item']['price'] );
		$this->assertSame( 2, $line_item['quantity'] );
		$this->assertSame( 3998, $this->total( $line_item['totals'], 'subtotal' ) );

		$this->assertSame( 3998, $this->total( $data['totals'], 'subtotal' ) );
		$this->assertSame( 3998, $this->total( $data['totals'], 'total' ) );

		// `tax` is always present, zero included (schema allows it); a zero `discount` is omitted.
		$this->assertSame( 0, $this->total( $data['totals'], 'tax' ) );
		$this->assertNull( $this->total( $data['totals'], 'discount' ) );
	}

	/**
	 * @testdox A cart in a currency whose minor unit isn't the store's number of decimals carries a warning.
	 */
	public function test_cart_warns_when_decimals_differ_from_the_minor_unit(): void {
		update_option( 'woocommerce_currency', 'JPY' );

		$data = $this->create_cart( array( $this->line_item( 0, 1 ) ) );

		$this->assertSame( 'success', $data['ucp']['status'] );
		$this->assertSame(
			array( 'Amounts in this response are in 2 decimals, but the minor unit of JPY is 0 decimals, so they may be misread.' ),
			array_column( wp_list_filter( $data['messages'] ?? array(), array( 'code' => 'amounts_not_in_minor_unit' ) ), 'content' )
		);
	}

	/**
	 * @testdox The continue URL names the cart's session with a link token, which is not a cart token.
	 */
	public function test_continue_url_carries_a_link_token_not_the_cart_token(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'customer' ) ) );
		$data = $this->create_cart( array( $this->line_item( 0, 1 ) ) );

		$query = array();
		wp_parse_str( (string) wp_parse_url( $data['continue_url'], PHP_URL_QUERY ), $query );

		$this->assertSame(
			Utils::session_id_payload( $data['id'] )['user_id'],
			CartTokenUtils::get_cart_link_customer_id( $query['session'] )
		);
		$this->assertFalse( CartTokenUtils::validate_cart_token( $query['session'] ) );
		$this->assertStringStartsWith( wc_get_cart_url(), $data['continue_url'] );
	}

	/**
	 * Line items outside the JSON document do not act.
	 */
	public function test_line_items_in_the_query_string_are_ignored(): void {
		$request = new \WP_REST_Request( 'POST', '/wc/ucp/v1/carts' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_header( 'Idempotency-Key', wp_generate_uuid4() );
		$request->set_query_params( array( 'line_items' => array( $this->line_item( 0, 2 ) ) ) );
		$request->set_body( '{}' );

		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'success', $response->get_data()['ucp']['status'] );
		$this->assertSame( array(), $response->get_data()['line_items'] );
	}

	/**
	 * A payload under any other content type is refused rather than read.
	 */
	public function test_a_non_json_payload_is_refused(): void {
		$request = new \WP_REST_Request( 'POST', '/wc/ucp/v1/carts' );
		$request->set_header( 'content-type', 'application/x-www-form-urlencoded' );
		$request->set_body_params( array( 'line_items' => array( $this->line_item( 0, 2 ) ) ) );

		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 415, $response->get_status() );
		$this->assertSame( 'error', $response->get_data()['ucp']['status'] );
		$this->assertSame( 'VALIDATION_ERROR', $response->get_data()['messages'][0]['code'] );
	}

	/**
	 * A cart reads back with the contents it was created with.
	 */
	public function test_get_cart_returns_the_same_contents(): void {
		$created = $this->create_cart( array( $this->line_item( 0, 1 ) ) );

		$response = $this->request( 'GET', '/carts/' . $created['id'] );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $created['id'], $data['id'] );
		$this->assertSame( $created['line_items'], $data['line_items'] );
	}

	/**
	 * An update is a full replacement: a product left out of `line_items` is removed.
	 */
	public function test_update_cart_replaces_line_items(): void {
		$created = $this->create_cart( array( $this->line_item( 0, 1 ) ) );

		$both = $this->request(
			'PUT',
			'/carts/' . $created['id'],
			array(
				'line_items' => array(
					$this->line_item( 0, 3 ),
					$this->line_item( 1, 1 ),
				),
			)
		)->get_data();

		$this->assertCount( 2, $both['line_items'] );
		$this->assertSame( array( 3, 1 ), wp_list_pluck( $both['line_items'], 'quantity' ) );

		// Dropping a line must remove it, not merge the two payloads.
		$dropped = $this->request(
			'PUT',
			'/carts/' . $created['id'],
			array( 'line_items' => array( $this->line_item( 1, 1 ) ) )
		)->get_data();

		$this->assertCount( 1, $dropped['line_items'] );
		$this->assertSame( (string) self::$product_ids[1], $dropped['line_items'][0]['item']['id'] );
		$this->assertSame( 500, $this->total( $dropped['totals'], 'total' ) );
	}

	/**
	 * Add a second line of a fixture product, distinguished only by cart item data.
	 *
	 * This is the shape a product add-on or personalization field produces: the same
	 * product on two lines, because the cart item key hashes the extra data.
	 *
	 * @param int $index Fixture index.
	 * @param int $quantity Quantity.
	 */
	private function add_personalized_line( int $index, int $quantity ): void {
		WC()->cart->add_to_cart( self::$product_ids[ $index ], $quantity, 0, array(), array( 'engraving' => 'For Ada' ) );
		WC()->cart->calculate_totals();
	}

	/**
	 * Echoing a cart back unchanged must leave it unchanged.
	 *
	 * Two lines of one product are told apart by `line_items[].id`, the cart item key.
	 * Reconciling on the product alone would write the summed quantity onto one line and
	 * leave the other standing, so a no-op round trip would grow the cart every time.
	 */
	public function test_update_cart_round_trip_does_not_inflate_duplicate_lines(): void {
		$created = $this->create_cart( array( $this->line_item( 0, 1 ) ) );
		$this->add_personalized_line( 0, 2 );

		$read = $this->request( 'GET', '/carts/' . $created['id'] )->get_data();

		$this->assertCount( 2, $read['line_items'] );
		$this->assertSame( 5997, $this->total( $read['totals'], 'total' ) );
		$this->assertNotSame( $read['line_items'][0]['id'], $read['line_items'][1]['id'] );

		$echoed = $this->request( 'PUT', '/carts/' . $created['id'], array( 'line_items' => $read['line_items'] ) )->get_data();

		$this->assertSame( array( 1, 2 ), wp_list_pluck( $echoed['line_items'], 'quantity' ) );
		$this->assertSame( 5997, $this->total( $echoed['totals'], 'total' ) );
	}

	/**
	 * Clearing the cart removes every line, including duplicates of one product.
	 */
	public function test_update_cart_clears_duplicate_lines_of_one_product(): void {
		$created = $this->create_cart( array( $this->line_item( 0, 1 ) ) );
		$this->add_personalized_line( 0, 2 );

		$cleared = $this->request( 'PUT', '/carts/' . $created['id'], array( 'line_items' => array() ) )->get_data();

		$this->assertSame( array(), $cleared['line_items'] );
	}

	/**
	 * A payload naming no line ids describes the cart by product, so duplicates collapse.
	 */
	public function test_update_cart_collapses_duplicate_lines_when_no_id_is_given(): void {
		$created = $this->create_cart( array( $this->line_item( 0, 1 ) ) );
		$this->add_personalized_line( 0, 2 );

		$collapsed = $this->request(
			'PUT',
			'/carts/' . $created['id'],
			array( 'line_items' => array( $this->line_item( 0, 4 ) ) )
		)->get_data();

		$this->assertCount( 1, $collapsed['line_items'] );
		$this->assertSame( 4, $collapsed['line_items'][0]['quantity'] );
		$this->assertSame( 7996, $this->total( $collapsed['totals'], 'total' ) );
	}

	/**
	 * A line id the cart no longer holds falls back to the product it names.
	 */
	public function test_update_cart_ignores_a_stale_line_id(): void {
		$created = $this->create_cart( array( $this->line_item( 0, 1 ) ) );

		$stale = array_merge( $this->line_item( 0, 2 ), array( 'id' => 'a-line-that-is-gone' ) );

		$updated = $this->request( 'PUT', '/carts/' . $created['id'], array( 'line_items' => array( $stale ) ) )->get_data();

		$this->assertCount( 1, $updated['line_items'] );
		$this->assertSame( 2, $updated['line_items'][0]['quantity'] );
	}

	/**
	 * Omitting `line_items` leaves the cart alone; an empty list clears it.
	 */
	public function test_update_cart_distinguishes_omitted_from_empty_line_items(): void {
		$created = $this->create_cart( array( $this->line_item( 0, 1 ) ) );

		$untouched = $this->request( 'PUT', '/carts/' . $created['id'] )->get_data();
		$this->assertCount( 1, $untouched['line_items'] );

		$cleared = $this->request( 'PUT', '/carts/' . $created['id'], array( 'line_items' => array() ) )->get_data();
		$this->assertSame( array(), $cleared['line_items'] );
	}

	/**
	 * Only PUT updates a cart, as the cart REST binding specifies.
	 *
	 * PATCH matters most: `line_items` is the complete desired state, so a partial
	 * payload taken as an update would delete every line it left out.
	 */
	public function test_only_put_updates_a_cart(): void {
		$created = $this->create_cart( array( $this->line_item( 0, 1 ) ) );

		foreach ( array( 'POST', 'PATCH', 'DELETE' ) as $method ) {
			$response = $this->request( $method, '/carts/' . $created['id'], array( 'line_items' => array() ) );

			$this->assertSame( 404, $response->get_status(), $method . ' on a cart' );
			$this->assertSame( 'rest_no_route', $response->get_data()['code'], $method . ' on a cart' );
		}

		// None of them emptied the cart.
		$this->assertCount( 1, $this->request( 'GET', '/carts/' . $created['id'] )->get_data()['line_items'] );
	}

	/**
	 * @testdox A line item's quantity unit is not read under 2026-04-08.
	 */
	public function test_quantity_unit(): void {
		$line                          = $this->line_item( 0, 2 );
		$line['item']['quantity_unit'] = array(
			'unit'         => 'KGM',
			'scale'        => 2,
			'display_text' => 'kg',
		);

		$response = $this->request( 'POST', '/carts', array( 'line_items' => array( $line ) ) );

		$this->assertSame( 2, $response->get_data()['line_items'][0]['quantity'] );
	}

	/**
	 * @testdox Malformed line items are refused in the envelope, with the offending path.
	 */
	public function test_update_cart_reports_invalid_line_items(): void {
		$created = $this->create_cart( array( $this->line_item( 0, 1 ) ) );

		$missing_id = $this->request(
			'PUT',
			'/carts/' . $created['id'],
			array( 'line_items' => array( array( 'quantity' => 1 ) ) )
		);

		$this->assertSame( 400, $missing_id->get_status() );
		$this->assertSame( 'error', $missing_id->get_data()['ucp']['status'] );
		$this->assertSame( 'VALIDATION_ERROR', $missing_id->get_data()['messages'][0]['code'] );
		$this->assertSame( '$.line_items[0].item.id', $missing_id->get_data()['messages'][0]['path'] );

		$zero_quantity = $this->request(
			'PUT',
			'/carts/' . $created['id'],
			array( 'line_items' => array( array_merge( $this->line_item( 0, 1 ), array( 'quantity' => 0 ) ) ) )
		);

		$this->assertSame( 400, $zero_quantity->get_status() );
		$this->assertSame( '$.line_items[0].quantity', $zero_quantity->get_data()['messages'][0]['path'] );

		$fractional_quantity = $this->request(
			'PUT',
			'/carts/' . $created['id'],
			array( 'line_items' => array( array_merge( $this->line_item( 0, 1 ), array( 'quantity' => 1.5 ) ) ) )
		);

		$this->assertSame( 400, $fractional_quantity->get_status() );
		$this->assertSame( '$.line_items[0].quantity', $fractional_quantity->get_data()['messages'][0]['path'] );

		// A well-formed payload naming an id the store cannot sell is a business outcome,
		// reported at 200 like every other `not_found`, not a malformed request.
		$unknown_product = $this->request(
			'PUT',
			'/carts/' . $created['id'],
			array(
				'line_items' => array(
					array(
						'item'     => array( 'id' => '99999999' ),
						'quantity' => 1,
					),
				),
			)
		);

		$this->assertSame( 200, $unknown_product->get_status() );
		$this->assertSame( 'error', $unknown_product->get_data()['ucp']['status'] );
		$this->assertSame( 'not_found', $unknown_product->get_data()['messages'][0]['code'] );
		$this->assertSame( '$.line_items[0].item.id', $unknown_product->get_data()['messages'][0]['path'] );

		// The cart itself is untouched by a refused update.
		$this->assertCount( 1, $this->request( 'GET', '/carts/' . $created['id'] )->get_data()['line_items'] );
	}

	/**
	 * A variable product is bought by naming one of its variants.
	 *
	 * The variant id is what catalog hands out, and what the cart echoes back, so an id
	 * from search round-trips into a cart without translation.
	 */
	public function test_create_cart_accepts_a_variation_id(): void {
		$data = $this->create_cart(
			array(
				array(
					'item'     => array( 'id' => (string) self::$variable['variation'] ),
					'quantity' => 2,
				),
			)
		);

		$this->assertCount( 1, $data['line_items'] );
		$this->assertSame( (string) self::$variable['variation'], $data['line_items'][0]['item']['id'] );
		// The parent title plus the variation's attribute values, as WC names a variation.
		$this->assertSame( 'UCP Cart Tee - small', $data['line_items'][0]['item']['title'] );
		$this->assertSame( 1200, $data['line_items'][0]['item']['price'] );
		$this->assertSame( 2400, $this->total( $data['totals'], 'total' ) );
	}

	/**
	 * @testdox A variant of an "Any" variation should go into a cart under the id naming its value, and come back under it.
	 */
	public function test_cart_holds_a_variant_of_an_any_variation(): void {
		$fixtures   = new \Automattic\WooCommerce\Tests\Blocks\Helpers\FixtureData();
		$parent     = $fixtures->get_variable_product( array( 'name' => 'UCP Any Tee' ), array( $fixtures->get_product_attribute( 'size', array( 'small', 'large' ) ) ) );
		$bare_id    = (string) $fixtures->get_variation_product( $parent->get_id(), array( 'pa_size' => '' ) )->get_id();
		$slugs      = wc_get_product_terms( $parent->get_id(), 'pa_size', array( 'fields' => 'slugs' ) );
		$line_items = array(
			array(
				'item'     => array( 'id' => $bare_id . ':pa_size=' . $slugs[0] ),
				'quantity' => 1,
			),
			array(
				'item'     => array( 'id' => $bare_id . ':pa_size=' . $slugs[1] ),
				'quantity' => 2,
			),
		);

		$created = $this->create_cart( $line_items );
		$ids     = static function ( array $cart ): array {
			return array_column( array_column( $cart['line_items'], 'item' ), 'id' );
		};

		$this->assertSame( array( $bare_id . ':pa_size=' . $slugs[0], $bare_id . ':pa_size=' . $slugs[1] ), $ids( $created ) );

		// The same items sent back, without line ids, leave both lines as they are.
		$resent = $this->request( 'PUT', '/carts/' . $created['id'], array( 'line_items' => $line_items ) )->get_data();

		$this->assertSame( $ids( $created ), $ids( $resent ) );
		$this->assertSame( array( 1, 2 ), wp_list_pluck( $resent['line_items'], 'quantity' ) );

		// The bare id names no value for the open attribute, so it is not orderable.
		$bare = $this->request( 'POST', '/carts', array( 'line_items' => array( array( 'item' => array( 'id' => $bare_id ) ) ) ) )->get_data();

		$this->assertSame( 'error', $bare['ucp']['status'] );
	}

	/**
	 * A variable parent is refused, in the envelope, telling the agent to name a variant.
	 *
	 * The parent reports a price so it passes `is_purchasable()`, and letting it through
	 * would reach `CartController::add_to_cart()` and surface a Store API error shape with
	 * no `ucp` object for a client to read.
	 */
	public function test_create_cart_refuses_a_variable_parent(): void {
		$response = $this->request(
			'POST',
			'/carts',
			array(
				'line_items' => array(
					array(
						'item'     => array( 'id' => (string) self::$variable['parent'] ),
						'quantity' => 1,
					),
				),
			)
		);
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'error', $data['ucp']['status'] );
		$this->assertSame( 'item_unavailable', $data['messages'][0]['code'] );
		$this->assertSame( '$.line_items[0].item.id', $data['messages'][0]['path'] );
	}

	/**
	 * A stock ceiling is reported as `out_of_stock`, in the envelope, with the cart's message.
	 *
	 * The cart distinguishes more refusals than UCP names codes for, so the ones an agent
	 * can act on differently are kept apart: a stock ceiling invites a smaller quantity,
	 * where `item_unavailable` would only say "no".
	 */
	public function test_update_cart_reports_a_stock_ceiling_as_out_of_stock(): void {
		$created = $this->create_cart( array( $this->line_item( 0, 1 ) ) );

		$response = $this->request(
			'PUT',
			'/carts/' . $created['id'],
			array(
				'line_items' => array(
					array(
						'item'     => array( 'id' => (string) self::$limited_stock_id ),
						'quantity' => 5,
					),
				),
			)
		);
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'error', $data['ucp']['status'] );
		$this->assertSame( 'out_of_stock', $data['messages'][0]['code'] );
		// The cart's own wording names the product and what is left, which is actionable.
		$this->assertStringContainsString( 'not enough stock', $data['messages'][0]['content'] );

		// A refused update leaves the cart alone.
		$this->assertCount( 1, $this->request( 'GET', '/carts/' . $created['id'] )->get_data()['line_items'] );
	}

	/**
	 * A product that is entirely out of stock is refused on add, mapped to `out_of_stock`.
	 */
	public function test_add_out_of_stock_product_is_reported_as_out_of_stock(): void {
		$product = new \WC_Product_Simple();
		$product->set_name( 'UCP Sold Out' );
		$product->set_regular_price( '7.00' );
		$product->set_stock_status( 'outofstock' );
		$sold_out_id = $product->save();

		$response = $this->request( 'POST', '/carts', array( 'line_items' => array( array( 'item' => array( 'id' => (string) $sold_out_id ) ) ) ) );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'error', $data['ucp']['status'] );
		$this->assertSame( 'out_of_stock', $data['messages'][0]['code'] );
		$this->assertSame( '$.line_items', $data['messages'][0]['path'] );
	}

	/**
	 * An id this store never signed is reported as not found, in the envelope.
	 */
	public function test_unknown_cart_id_is_not_found(): void {
		$response = $this->request( 'GET', '/carts/not-a-real-token' );
		$data     = $response->get_data();

		// UCP clients read ucp.status and messages, not the HTTP status.
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'error', $data['ucp']['status'] );
		$this->assertSame( 'not_found', $data['messages'][0]['code'] );
		$this->assertArrayNotHasKey( 'line_items', $data );
		$this->assertSame( 'no-store', $response->get_headers()['Cache-Control'] ?? null, 'A 200 not-found must not be cacheable.' );
	}

	/**
	 * A cart an extension preloaded is not written by a UCP create: it mints its own session.
	 */
	public function test_preloaded_cookie_session_is_not_written_by_create(): void {
		$cookie_customer = $this->preload_cookie_cart();

		$response = $this->request( 'POST', '/carts', array( 'line_items' => array( $this->line_item( 1, 5 ) ) ) );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'success', $data['ucp']['status'] );

		// The returned id is signed from the session the create wrote to. It must be a fresh
		// token, not the preloaded cookie session, or the create clobbered that shopper's cart.
		$written_customer = Utils::session_id_payload( $data['id'] )['user_id'];
		$this->assertNotSame( $cookie_customer, $written_customer, 'A create must not write the preloaded cookie session.' );
	}

	/**
	 * A UCP response carries the cache directive and none of the Store API browser headers.
	 *
	 * The parent's builder re-mints a `Cart-Token` for whatever session is in memory, so on
	 * a not-found answer, built before the route binds a session, it would sign the cookie
	 * session of the shopper whose browser the request rode in on.
	 */
	public function test_responses_carry_only_the_cache_directive(): void {
		$expected = array( 'Cache-Control' => 'no-store' );

		$this->preload_cookie_cart();

		foreach ( array( array( 'GET', '' ), array( 'PUT', '' ), array( 'POST', '/cancel' ) ) as list( $method, $suffix ) ) {
			$response = $this->request( $method, '/carts/not-a-real-token' . $suffix );

			$this->assertSame( 'not_found', $response->get_data()['messages'][0]['code'], $method . $suffix );
			$this->assertSame( $expected, $response->get_headers(), $method . $suffix . ' must not sign the preloaded session.' );
		}

		$created = $this->request( 'POST', '/carts', array( 'line_items' => array( $this->line_item( 1, 1 ) ) ) );
		$this->assertSame( 'success', $created->get_data()['ucp']['status'] );
		$this->assertSame( $expected, $created->get_headers(), 'create' );
	}

	/**
	 * Stand in for an extension that loads the cart on `init`.
	 *
	 * Leaves a cookie session with one line in memory and the "loaded" marker set, so a
	 * route's handler swap would be a no-op unless the route discards it first.
	 *
	 * @return string The preloaded session's customer id.
	 */
	private function preload_cookie_cart(): string {
		WC()->initialize_session();
		WC()->initialize_cart();
		WC()->cart->add_to_cart( self::$product_ids[0], 1 );
		$GLOBALS['wp_actions']['woocommerce_load_cart_from_session'] = 1; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulates an extension that already loaded the cart.

		$this->assertInstanceOf( \WC_Session_Handler::class, WC()->session );

		return (string) WC()->session->get_customer_id();
	}

	/**
	 * Cancel answers with the cart as it stood, then the id stops resolving.
	 */
	public function test_cancel_cart_returns_prior_state_then_not_found(): void {
		$created = $this->create_cart( array( $this->line_item( 0, 2 ) ) );

		$cancelled = $this->request( 'POST', '/carts/' . $created['id'] . '/cancel' );
		$data      = $cancelled->get_data();

		$this->assertSame( 200, $cancelled->get_status() );
		$this->assertSame( 'success', $data['ucp']['status'] );
		// "Business MUST return the cart state before deletion."
		$this->assertCount( 1, $data['line_items'] );
		$this->assertSame( 2, $data['line_items'][0]['quantity'] );
		$this->assertSame( 'CANCELED', $data['messages'][0]['code'] );
		$this->assertArrayNotHasKey( 'continue_url', $data );

		foreach ( array( 'GET', 'PUT' ) as $method ) {
			$after = $this->request( $method, '/carts/' . $created['id'] )->get_data();
			$this->assertSame( 'not_found', $after['messages'][0]['code'], $method . ' on a cancelled cart' );
		}

		$again = $this->request( 'POST', '/carts/' . $created['id'] . '/cancel' )->get_data();
		$this->assertSame( 'not_found', $again['messages'][0]['code'] );
	}

	/**
	 * A caller can still create carts after cancelling one.
	 *
	 * Creation never inherits a session, so the sticky cancellation marker on the old
	 * cart's row cannot reach the new cart.
	 */
	public function test_a_cart_can_be_created_after_cancelling_one(): void {
		$cancelled = $this->create_cart( array( $this->line_item( 0, 1 ) ) );
		$this->request( 'POST', '/carts/' . $cancelled['id'] . '/cancel' );

		$this->simulate_new_request();
		$fresh = $this->create_cart( array( $this->line_item( 1, 2 ) ) );

		$this->assertCount( 1, $fresh['line_items'] );
		$this->assertSame( 2, $fresh['line_items'][0]['quantity'] );
		$this->assertFalse( (bool) WC()->session->get( AbstractCartRoute::CANCELLED_SESSION_KEY ) );

		$this->simulate_new_request( $fresh['id'] );
		$read_back = $this->request( 'GET', '/carts/' . $fresh['id'] )->get_data();
		$this->assertSame( $fresh['id'], $read_back['id'] );
		$this->assertSame( $fresh['line_items'], $read_back['line_items'] );
	}

	/**
	 * A read recalculates, so totals match the prices shown.
	 *
	 * The session stores the totals from the last request; `prices` come from the live
	 * product. A price change in between would otherwise show a new unit price next to
	 * old line and cart totals.
	 */
	public function test_reading_a_cart_recalculates_totals(): void {
		$created = $this->create_cart( array( $this->line_item( 0, 2 ) ) );
		$this->assertSame( 3998, $this->total( $created['totals'], 'total' ) );

		$product = wc_get_product( self::$product_ids[0] );
		$product->set_regular_price( '10.00' );
		$product->save();

		try {
			$this->simulate_new_request( $created['id'] );
			$data = $this->request( 'GET', '/carts/' . $created['id'] )->get_data();
		} finally {
			$product->set_regular_price( '19.99' );
			$product->save();
		}

		$this->assertSame( 1000, $data['line_items'][0]['item']['price'] );
		$this->assertSame( 2000, $this->total( $data['line_items'][0]['totals'], 'subtotal' ) );
		$this->assertSame( 2000, $this->total( $data['totals'], 'total' ) );
	}

	/**
	 * Items are named by id only; a SKU is not an identifier the catalog hands out.
	 */
	public function test_create_cart_does_not_resolve_items_by_sku(): void {
		$data = $this->request( 'POST', '/carts', array( 'line_items' => array( array( 'item' => array( 'id' => 'ucp-cart-mug' ) ) ) ) )->get_data();

		$this->assertSame( 'error', $data['ucp']['status'] );
		$this->assertSame( 'not_found', $data['messages'][0]['code'] );
		$this->assertSame( '$.line_items[0].item.id', $data['messages'][0]['path'] );
	}

	/**
	 * A failure that is not a cart refusal still leaves the cart as it was.
	 *
	 * Removals run before adds, so a hook throwing during an add would otherwise leave
	 * the cart emptied of what the update was replacing.
	 */
	public function test_update_cart_restores_contents_when_a_hook_throws(): void {
		$created = $this->create_cart( array( $this->line_item( 0, 2 ) ) );

		$explode = function () {
			throw new \RuntimeException( 'hook failure' );
		};
		add_action( 'woocommerce_store_api_validate_add_to_cart', $explode );

		try {
			$response = $this->request( 'PUT', '/carts/' . $created['id'], array( 'line_items' => array( $this->line_item( 1, 1 ) ) ) );
		} finally {
			remove_action( 'woocommerce_store_api_validate_add_to_cart', $explode );
		}

		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( 'TRANSPORT_ERROR', $response->get_data()['messages'][0]['code'] );

		$this->simulate_new_request( $created['id'] );
		$data = $this->request( 'GET', '/carts/' . $created['id'] )->get_data();

		$this->assertCount( 1, $data['line_items'] );
		$this->assertSame( (string) self::$product_ids[0], $data['line_items'][0]['item']['id'] );
		$this->assertSame( 2, $data['line_items'][0]['quantity'] );
	}

	/**
	 * Creating a cart as a logged-in user must not touch that user's own session.
	 *
	 * The token handler keys a tokenless session on the user id, so without a minted
	 * guest id the empty new session would be saved over the shopper's stored cart.
	 */
	public function test_create_cart_while_logged_in_leaves_the_user_session_alone(): void {
		global $wpdb;

		$user_id = self::factory()->user->create( array( 'role' => 'customer' ) );
		wp_set_current_user( $user_id );

		$stored = maybe_serialize( array( 'cart' => array( 'keep-me' => array( 'quantity' => 3 ) ) ) );
		$wpdb->insert(
			$wpdb->prefix . 'woocommerce_sessions',
			array(
				'session_key'    => (string) $user_id,
				'session_value'  => $stored,
				'session_expiry' => time() + DAY_IN_SECONDS,
			)
		);

		try {
			$this->simulate_new_request();
			$created = $this->create_cart( array( $this->line_item( 0, 1 ) ) );
			$this->assertNotSame( (string) $user_id, Utils::session_id_payload( $created['id'] )['user_id'] );

			// What shutdown would write.
			WC()->session->save_data();
		} finally {
			wp_set_current_user( 0 );
		}

		$this->assertSame(
			$stored,
			$wpdb->get_var( $wpdb->prepare( "SELECT session_value FROM {$wpdb->prefix}woocommerce_sessions WHERE session_key = %s", (string) $user_id ) ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	/**
	 * A cancelled cart id stays dead on a later request.
	 *
	 * Covers what the single-process checks cannot: the marker is written to the
	 * cancelled cart's own session row, and a request carrying that id loads the row
	 * back and is refused.
	 */
	public function test_a_cancelled_cart_id_is_still_not_found_on_a_later_request(): void {
		$cancelled = $this->create_cart( array( $this->line_item( 0, 1 ) ) );
		$this->request( 'POST', '/carts/' . $cancelled['id'] . '/cancel' );

		// A later request with no token: a different caller, or the same one without cookies.
		$this->simulate_new_request();
		$fresh = $this->create_cart( array( $this->line_item( 1, 1 ) ) );
		$this->assertNotSame( $cancelled['id'], $fresh['id'] );

		// A request that does carry the cancelled id.
		$this->simulate_new_request( $cancelled['id'] );

		foreach ( array( 'GET', 'PUT' ) as $method ) {
			$response = $this->request( $method, '/carts/' . $cancelled['id'] );

			$this->assertSame( 'not_found', $response->get_data()['messages'][0]['code'], $method . ' on a cancelled cart' );
			$this->assertArrayNotHasKey( 'line_items', $response->get_data() );
		}

		$this->assertSame(
			'not_found',
			$this->request( 'POST', '/carts/' . $cancelled['id'] . '/cancel' )->get_data()['messages'][0]['code']
		);
	}

	/**
	 * Creating a cart with a `Cart-Token` header mints a fresh session instead of
	 * binding to the named one, so a cancelled cart cannot be revived that way.
	 */
	public function test_create_cart_ignores_a_cart_token_header(): void {
		$cancelled = $this->create_cart( array( $this->line_item( 0, 1 ) ) );
		$this->request( 'POST', '/carts/' . $cancelled['id'] . '/cancel' );

		// As over HTTP, the bootstrap has already bound the session to the header's token.
		$this->simulate_new_request( CartTokenUtils::get_cart_token( Utils::session_id_payload( $cancelled['id'] )['user_id'] ) );
		$fresh = $this->create_cart( array( $this->line_item( 1, 1 ) ) );

		$this->assertNotSame(
			Utils::session_id_payload( $cancelled['id'] )['user_id'],
			Utils::session_id_payload( $fresh['id'] )['user_id']
		);

		$this->simulate_new_request( $cancelled['id'] );
		$this->assertSame( 'not_found', $this->request( 'GET', '/carts/' . $cancelled['id'] )->get_data()['messages'][0]['code'] );
	}

	/**
	 * @testdox The cart id opens the cart on the UCP routes only: not through the Store API, nor as a session link.
	 */
	public function test_cart_id_is_no_store_api_credential(): void {
		$created = $this->create_cart( array( $this->line_item( 0, 1 ) ) );

		$this->assertFalse( CartTokenUtils::validate_cart_token( $created['id'] ) );
		$this->assertSame( '', CartTokenUtils::get_cart_link_customer_id( $created['id'] ) );

		$this->simulate_new_request( $created['id'] );
		$store_api = rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/wc/store/v1/cart' ) );

		$this->assertSame( array(), $store_api->get_data()['items'] );
	}

	/**
	 * @testdox An expired cart id and a Store API cart token for the same session are both refused.
	 */
	public function test_expired_ids_and_store_api_tokens_are_refused(): void {
		$created     = $this->create_cart( array( $this->line_item( 0, 1 ) ) );
		$session_key = Utils::session_id_payload( $created['id'] )['user_id'];

		foreach ( array( Utils::session_id( $session_key, time() - 1 ), CartTokenUtils::get_cart_token( $session_key ) ) as $id ) {
			$this->simulate_new_request();
			$this->assertSame( 'not_found', $this->request( 'GET', '/carts/' . $id )->get_data()['messages'][0]['code'] );
		}
	}

	/**
	 * @testdox The continue URL is for the bound session, even when the id has expired since the request was admitted.
	 */
	public function test_continue_url_survives_the_id_expiring_mid_request(): void {
		$session_key = Utils::session_id_payload( $this->create_cart( array( $this->line_item( 0, 1 ) ) )['id'] )['user_id'];
		$expired_id  = Utils::session_id( $session_key, time() - 1 );

		$query = array();
		wp_parse_str( (string) wp_parse_url( ( new CartMapper() )->continue_url( $expired_id ), PHP_URL_QUERY ), $query );
		$this->assertSame( $session_key, CartTokenUtils::get_cart_link_customer_id( $query['session'] ?? '' ) );
	}

	/**
	 * @testdox The expiry is set when the cart is created, and the session row ends with it.
	 */
	public function test_cart_expiry_is_fixed_at_creation(): void {
		global $wpdb;

		$one_hour = static function (): int {
			return HOUR_IN_SECONDS;
		};
		add_filter( 'woocommerce_ucp_session_lifetime', $one_hour );
		$created = $this->create_cart( array( $this->line_item( 0, 1 ) ) );
		remove_filter( 'woocommerce_ucp_session_lifetime', $one_hour );
		$payload = Utils::session_id_payload( $created['id'] );

		$this->assertSame( gmdate( 'c', $payload['exp'] ), $created['expires_at'] );
		$this->assertEqualsWithDelta( time() + HOUR_IN_SECONDS, $payload['exp'], 5 );

		$this->simulate_new_request();
		$read = $this->request( 'PUT', '/carts/' . $created['id'], array( 'line_items' => array( $this->line_item( 0, 2 ) ) ) )->get_data();
		$this->simulate_new_request();

		$this->assertSame( $created['id'], $read['id'] );
		$this->assertSame( $created['expires_at'], $read['expires_at'] );
		$this->assertSame(
			$payload['exp'],
			(int) $wpdb->get_var( $wpdb->prepare( "SELECT session_expiry FROM {$wpdb->prefix}woocommerce_sessions WHERE session_key = %s", $payload['user_id'] ) )
		);
	}

	/**
	 * Cancelling a cart must not break a storefront session cloned from it.
	 *
	 * The marker lives in the WooCommerce session, which the buyer's browser can
	 * reach through `continue_url`, so only the UCP routes may act on it.
	 */
	public function test_cancelling_a_cart_leaves_the_storefront_session_usable(): void {
		$created = $this->create_cart( array( $this->line_item( 0, 1 ) ) );
		$this->request( 'POST', '/carts/' . $created['id'] . '/cancel' );

		$this->assertTrue( (bool) WC()->session->get( AbstractCartRoute::CANCELLED_SESSION_KEY ) );

		$store_api = rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/wc/store/v1/cart' ) );

		$this->assertSame( 200, $store_api->get_status() );
		$this->assertSame( array(), $store_api->get_data()['items'] );
	}

	/**
	 * A cart request leaves the token slot as it found it.
	 *
	 * The slot is per-process, so a route that kept its token there would bind the next
	 * dispatch in the same process — `rest_do_request()` from other code, or a test — to
	 * this cart's session.
	 */
	public function test_a_cart_request_does_not_leak_its_token_to_the_next_dispatch(): void {
		$created = $this->create_cart( array( $this->line_item( 0, 1 ) ) );

		$this->assertSame( '', CartTokenUtils::get_request_cart_token(), 'after create' );

		$this->request( 'GET', '/carts/' . $created['id'] );
		$this->assertSame( '', CartTokenUtils::get_request_cart_token(), 'after read' );

		$this->request( 'PUT', '/carts/' . $created['id'], array( 'line_items' => array( $this->line_item( 0, 2 ) ) ) );
		$this->assertSame( '', CartTokenUtils::get_request_cart_token(), 'after update' );

		// A request that arrived with its own token keeps it, rather than being cleared.
		$inherited                  = CartTokenUtils::get_cart_token( 't_another_session' );
		$_SERVER['HTTP_CART_TOKEN'] = $inherited;
		$this->request( 'GET', '/carts/' . $created['id'] );
		$this->assertSame( $inherited, CartTokenUtils::get_request_cart_token(), 'inherited token preserved' );

		// The request object is left as it arrived too, with or without a header of its own.
		$request = new \WP_REST_Request( 'GET', '/wc/ucp/v1/carts/' . $created['id'] );
		rest_get_server()->dispatch( $request );
		$this->assertNull( $request->get_header( 'Cart-Token' ), 'no header added' );

		$request->set_header( 'Cart-Token', $inherited );
		rest_get_server()->dispatch( $request );
		$this->assertSame( $inherited, $request->get_header( 'Cart-Token' ), 'inherited header preserved' );
	}

	/**
	 * The cart id comes from the path only, never from the body or query string.
	 */
	public function test_cart_id_is_read_from_the_path_only(): void {
		$created = $this->create_cart( array( $this->line_item( 0, 1 ) ) );

		$request = new \WP_REST_Request( 'GET', '/wc/ucp/v1/carts/' . $created['id'] );
		$request->set_query_params( array( 'id' => 'someone-elses-token' ) );

		$this->assertSame( $created['id'], rest_get_server()->dispatch( $request )->get_data()['id'] );
	}

	/**
	 * Item prices are pre-tax whatever the cart display setting, so price times
	 * quantity equals the line subtotal and tax is only in the itemised totals.
	 */
	public function test_item_price_is_pre_tax_under_inclusive_cart_display(): void {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_tax_display_cart', 'incl' );
		$rate_id = \WC_Tax::_insert_tax_rate(
			array(
				'tax_rate'       => '10.0000',
				'tax_rate_name'  => 'UCP VAT',
				'tax_rate_class' => '',
			)
		);

		try {
			$data = $this->create_cart( array( $this->line_item( 0, 2 ) ) );
		} finally {
			\WC_Tax::_delete_tax_rate( $rate_id );
			update_option( 'woocommerce_calc_taxes', 'no' );
			update_option( 'woocommerce_tax_display_cart', 'excl' );
		}

		// 19.99 at 10%: the price stays 19.99, the tax line carries the 10%.
		$this->assertSame( 1999, $data['line_items'][0]['item']['price'] );
		$this->assertSame( 3998, $this->total( $data['line_items'][0]['totals'], 'subtotal' ) );
		$this->assertSame( 3998, $this->total( $data['totals'], 'subtotal' ) );
		$this->assertSame( 400, $this->total( $data['totals'], 'tax' ) );
		$this->assertSame( 4398, $this->total( $data['totals'], 'total' ) );
	}

	/**
	 * Agents compare titles literally, so the storefront HTML formatter must not
	 * reach them, the same way catalog keeps product names raw.
	 */
	public function test_item_title_is_raw(): void {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Frame 10x20 "Classic"' );
		$product->set_regular_price( '7.00' );
		$product_id = $product->save();

		$data = $this->create_cart( array( array( 'item' => array( 'id' => (string) $product_id ) ) ) );

		$this->assertSame( 'Frame 10x20 "Classic"', $data['line_items'][0]['item']['title'] );
	}

	/**
	 * Errors the Store API cart validation reports, such as an extension refusing the
	 * cart through `woocommerce_store_api_cart_errors`, reach the agent as recoverable
	 * messages instead of surfacing at checkout.
	 */
	public function test_reading_a_cart_reports_store_api_cart_errors(): void {
		$created = $this->create_cart( array( $this->line_item( 0, 1 ) ) );
		$this->assertArrayNotHasKey( 'messages', $created );

		$refuse = function ( \WP_Error $errors ) {
			$errors->add( 'woocommerce_rest_product_partially_out_of_stock', 'Only 1 of "UCP Cart Mug" left.' );
		};
		add_action( 'woocommerce_store_api_cart_errors', $refuse );

		try {
			$data = $this->request( 'GET', '/carts/' . $created['id'] )->get_data();
		} finally {
			remove_action( 'woocommerce_store_api_cart_errors', $refuse );
		}

		$this->assertSame( 'success', $data['ucp']['status'] );
		$this->assertCount( 1, $data['line_items'] );
		$this->assertSame( 'out_of_stock', $data['messages'][0]['code'] );
		$this->assertSame( 'warning', $data['messages'][0]['type'] );
		$this->assertSame( 'recoverable', $data['messages'][0]['severity'] );
		$this->assertSame( '$.line_items', $data['messages'][0]['path'] );
		$this->assertSame( 'Only 1 of "UCP Cart Mug" left.', $data['messages'][0]['content'] );
	}

	/**
	 * @testdox Submitted discount codes apply as coupons, and each rejected one is warned about at its index.
	 */
	public function test_discount_codes_apply_and_rejected_codes_are_warned(): void {
		\WC_Helper_Coupon::create_coupon( 'save5', array( 'coupon_amount' => '5' ) );
		$expired = new \WC_Coupon();
		$expired->set_code( 'gone10' );
		$expired->set_amount( 10 );
		$expired->set_date_expires( time() - DAY_IN_SECONDS );
		$expired->save();

		$data = $this->request(
			'POST',
			'/carts',
			array(
				'line_items' => array( $this->line_item( 0, 2 ) ),
				'discounts'  => array( 'codes' => array( ' SAVE5 ', 'nope', 'gone10' ) ),
			)
		)->get_data();

		$this->assertSame( array( 'save5', 'nope', 'gone10' ), $data['discounts']['codes'], 'Rejected codes are still echoed.' );
		$this->assertSame(
			array(
				array(
					'code'   => 'save5',
					'title'  => 'save5',
					'amount' => 500,
				),
			),
			$data['discounts']['applied']
		);
		$this->assertSame( -500, $this->total( $data['totals'], 'discount' ) );
		$this->assertSame( 3498, $this->total( $data['totals'], 'total' ) );
		$this->assertSame(
			array(
				'$.discounts.codes[1]' => 'discount_code_invalid',
				'$.discounts.codes[2]' => 'discount_code_expired',
			),
			array_column( $data['messages'], 'code', 'path' )
		);
		$this->assertSame( array( 'warning', 'warning' ), array_column( $data['messages'], 'type' ) );

		$too_many = $this->request( 'POST', '/carts', array( 'discounts' => array( 'codes' => array_fill( 0, AbstractCartRoute::DISCOUNT_CODES_MAX + 1, 'save5' ) ) ) );
		$this->assertSame( 400, $too_many->get_status() );
		$this->assertSame( '$.discounts.codes', $too_many->get_data()['messages'][0]['path'] );
	}

	/**
	 * @testdox Submitted codes replace the applied ones, an empty list clears them, and omitting them leaves them alone.
	 */
	public function test_discount_codes_replace_the_applied_set(): void {
		\WC_Helper_Coupon::create_coupon( 'save5', array( 'coupon_amount' => '5' ) );
		\WC_Helper_Coupon::create_coupon( 'take2', array( 'coupon_amount' => '2' ) );
		$created = $this->request(
			'POST',
			'/carts',
			array(
				'line_items' => array( $this->line_item( 0, 1 ) ),
				'discounts'  => array( 'codes' => array( 'save5' ) ),
			)
		)->get_data();
		$path    = '/carts/' . $created['id'];

		$this->simulate_new_request( $created['id'] );
		$replaced = $this->request( 'PUT', $path, array( 'discounts' => array( 'codes' => array( 'take2' ) ) ) )->get_data();
		$this->assertSame( array( 'take2' ), array_column( $replaced['discounts']['applied'], 'code' ) );

		$this->simulate_new_request( $created['id'] );
		$untouched = $this->request( 'PUT', $path, array( 'line_items' => array( $this->line_item( 0, 2 ) ) ) )->get_data();
		$this->assertSame( array( 'take2' ), $untouched['discounts']['codes'], 'Without a submission the applied codes are echoed.' );

		$this->simulate_new_request( $created['id'] );
		$cleared = $this->request( 'PUT', $path, array( 'discounts' => array( 'codes' => array() ) ) )->get_data();
		$this->assertSame(
			array(
				'codes'   => array(),
				'applied' => array(),
			),
			$cleared['discounts']
		);
		$this->assertNull( $this->total( $cleared['totals'], 'discount' ) );
	}

	/**
	 * @testdox A store with coupons off declares no discount extension and rejects every submitted code.
	 */
	public function test_discount_codes_are_rejected_when_coupons_are_disabled(): void {
		\WC_Helper_Coupon::create_coupon( 'save5', array( 'coupon_amount' => '5' ) );
		update_option( 'woocommerce_enable_coupons', 'no' );

		$data = $this->request(
			'POST',
			'/carts',
			array(
				'line_items' => array( $this->line_item( 0, 1 ) ),
				'discounts'  => array( 'codes' => array( 'save5' ) ),
			)
		)->get_data();

		$this->assertSame( array( 'dev.ucp.shopping.cart' ), array_keys( $data['ucp']['capabilities'] ) );
		$this->assertArrayNotHasKey( 'discounts', $data );
		$this->assertSame( 'discount_code_invalid', $data['messages'][0]['code'] );
		$this->assertSame( '$.discounts.codes[0]', $data['messages'][0]['path'] );
		$this->assertSame( 1999, $this->total( $data['totals'], 'total' ) );
	}
}
