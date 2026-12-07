<?php
declare( strict_types = 1 );

/**
 * Tests for WC_Helper_Subscriptions_API.
 */
class WC_Helper_Subscriptions_API_Test extends \WC_Unit_Test_Case {

	/**
	 * Slug of a plugin that is always present but inactive in the test
	 * environment, used to simulate an "installed but not active" Woo
	 * subscription without depending on WooCommerce's own plugin state.
	 */
	private const INACTIVE_PLUGIN_SLUG = 'akismet';

	/**
	 * Stylesheet of a theme that is always present in the test environment,
	 * used to simulate an "installed but not active" Woo theme subscription.
	 * Must differ from whatever theme is active when the test starts.
	 */
	private const INACTIVE_THEME_SLUG = 'storefront';

	/**
	 * Stylesheet of the theme active before each test, restored afterwards.
	 *
	 * @var string
	 */
	private $original_stylesheet;

	/**
	 * Set up before each test.
	 */
	public function setUp(): void {
		parent::setUp();
		delete_transient( '_woocommerce_helper_subscriptions' );
		deactivate_plugins( self::INACTIVE_PLUGIN_SLUG . '/' . self::INACTIVE_PLUGIN_SLUG . '.php' );
		$this->original_stylesheet = get_stylesheet();
	}

	/**
	 * Tear down after each test.
	 */
	public function tearDown(): void {
		delete_transient( '_woocommerce_helper_subscriptions' );
		deactivate_plugins( self::INACTIVE_PLUGIN_SLUG . '/' . self::INACTIVE_PLUGIN_SLUG . '.php' );
		switch_theme( $this->original_stylesheet );
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	/**
	 * Stage a subscription for an installed-but-inactive theme. Switches to
	 * a different theme first so INACTIVE_THEME_SLUG is guaranteed inactive
	 * regardless of whatever theme the environment starts on.
	 *
	 * @return string The subscription's product_key.
	 */
	private function stage_inactive_theme_subscription(): string {
		switch_theme( 'twentytwentyfive' );

		$product_key = 'test-activate-key';
		set_transient(
			'_woocommerce_helper_subscriptions',
			array(
				array(
					'product_id'   => 999003,
					'product_key'  => $product_key,
					'product_type' => 'theme',
					'zip_slug'     => self::INACTIVE_THEME_SLUG,
					'connections'  => array(),
				),
			),
			HOUR_IN_SECONDS
		);
		return $product_key;
	}

	/**
	 * Stage a subscription for an installed-but-inactive plugin.
	 *
	 * @return string The subscription's product_key.
	 */
	private function stage_inactive_plugin_subscription(): string {
		$product_key = 'test-activate-key';
		set_transient(
			'_woocommerce_helper_subscriptions',
			array(
				array(
					'product_id'   => 999001,
					'product_key'  => $product_key,
					'product_type' => 'plugin',
					'zip_slug'     => self::INACTIVE_PLUGIN_SLUG,
					'connections'  => array(),
				),
			),
			HOUR_IN_SECONDS
		);
		return $product_key;
	}

	/**
	 * Invoke WC_Helper_Subscriptions_API::activate() and capture the JSON it
	 * would have sent, the same interception pattern SubmissionHandlerTest
	 * uses for wp_send_json_* callbacks that would otherwise call wp_die().
	 *
	 * @param string $product_key Product key to activate.
	 * @return array{success:bool, data:mixed, status:int}
	 */
	private function dispatch_activate( string $product_key ): array {
		$response = array(
			'success' => false,
			'data'    => null,
			'status'  => 200,
		);

		// wp_send_json_*() always terminates the request via wp_die(). Throwing
		// from the die handler stops execution at that exact point, the same
		// as a real request would — a no-op handler would instead let
		// activate() keep running past what should be a terminal response.
		add_filter(
			'wp_die_ajax_handler',
			static fn() => static function () {
				throw new RuntimeException( 'wp_die intercepted' );
			}
		);
		add_filter( 'wp_doing_ajax', static fn() => true );

		$request = new WP_REST_Request( 'POST', '/wc/v3/marketplace/subscriptions/activate' );
		$request->set_param( 'product_key', $product_key );

		ob_start();
		try {
			WC_Helper_Subscriptions_API::activate( $request );
		} catch ( RuntimeException $e ) {
			unset( $e );
		}
		$body = (string) ob_get_clean();

		$decoded = json_decode( $body, true );
		if ( is_array( $decoded ) ) {
			$response['success'] = ! empty( $decoded['success'] );
			$response['data']    = $decoded['data'] ?? null;
		}
		return $response;
	}

	/**
	 * @testdox A Shop Manager (manage_woocommerce but not activate_plugins) cannot activate a subscribed plugin.
	 */
	public function test_shop_manager_cannot_activate_plugin(): void {
		$product_key = $this->stage_inactive_plugin_subscription();

		$shop_manager_id = self::factory()->user->create( array( 'role' => 'shop_manager' ) );
		$this->assertFalse( user_can( $shop_manager_id, 'activate_plugins' ), 'Test precondition: shop_manager must not have activate_plugins.' );
		wp_set_current_user( $shop_manager_id );

		$response = $this->dispatch_activate( $product_key );

		$this->assertFalse( $response['success'] );
		$this->assertIsArray( $response['data'] );
		$this->assertStringContainsString( 'permission', $response['data']['message'] );
		$this->assertFalse( is_plugin_active( self::INACTIVE_PLUGIN_SLUG . '/' . self::INACTIVE_PLUGIN_SLUG . '.php' ) );
	}

	/**
	 * @testdox An Administrator (has activate_plugins) can still activate a subscribed plugin.
	 */
	public function test_administrator_can_activate_plugin(): void {
		$product_key = $this->stage_inactive_plugin_subscription();

		$admin_id = self::create_super_admin();
		wp_set_current_user( $admin_id );

		$response = $this->dispatch_activate( $product_key );

		$this->assertTrue( $response['success'] );
		$this->assertTrue( is_plugin_active( self::INACTIVE_PLUGIN_SLUG . '/' . self::INACTIVE_PLUGIN_SLUG . '.php' ) );
	}

	/**
	 * @testdox A Shop Manager (manage_woocommerce but not switch_themes) cannot activate a subscribed theme.
	 */
	public function test_shop_manager_cannot_activate_theme(): void {
		$product_key = $this->stage_inactive_theme_subscription();

		$shop_manager_id = self::factory()->user->create( array( 'role' => 'shop_manager' ) );
		$this->assertFalse( user_can( $shop_manager_id, 'switch_themes' ), 'Test precondition: shop_manager must not have switch_themes.' );
		wp_set_current_user( $shop_manager_id );

		$response = $this->dispatch_activate( $product_key );

		$this->assertFalse( $response['success'] );
		$this->assertIsArray( $response['data'] );
		$this->assertStringContainsString( 'permission', $response['data']['message'] );
		$this->assertNotSame( self::INACTIVE_THEME_SLUG, get_stylesheet() );
	}

	/**
	 * @testdox An Administrator (has switch_themes) can still activate a subscribed theme.
	 */
	public function test_administrator_can_activate_theme(): void {
		$product_key = $this->stage_inactive_theme_subscription();

		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$response = $this->dispatch_activate( $product_key );

		$this->assertTrue( $response['success'] );
		$this->assertSame( self::INACTIVE_THEME_SLUG, get_stylesheet() );
	}

	/**
	 * @testdox A subscription with an unsupported product type cannot be activated, even by an Administrator.
	 */
	public function test_unsupported_product_type_is_rejected(): void {
		$product_key = 'test-activate-key';
		set_transient(
			'_woocommerce_helper_subscriptions',
			array(
				array(
					'product_id'   => 999002,
					'product_key'  => $product_key,
					'product_type' => 'unknown',
					'zip_slug'     => self::INACTIVE_PLUGIN_SLUG,
					'connections'  => array(),
				),
			),
			HOUR_IN_SECONDS
		);

		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$response = $this->dispatch_activate( $product_key );

		$this->assertFalse( $response['success'] );
		$this->assertIsArray( $response['data'] );
		$this->assertStringContainsString( 'not supported', $response['data']['message'] );
	}

	/**
	 * @testdox Should give install links only to users who can install plugins.
	 *
	 * @testWith ["shop_manager", false]
	 *           ["administrator", true]
	 *
	 * @param string $role     Role of the current user.
	 * @param bool   $expected Whether the user may request install links.
	 */
	public function test_install_url_requires_install_plugins( string $role, bool $expected ): void {
		wp_set_current_user( 'administrator' === $role ? self::create_super_admin() : self::factory()->user->create( array( 'role' => $role ) ) );

		$route   = rest_get_server()->get_routes()['/wc/v3/marketplace/subscriptions/install-url'][0];
		$request = new WP_REST_Request( 'GET', '/wc/v3/marketplace/subscriptions/install-url' );

		$this->assertSame( $expected, call_user_func( $route['permission_callback'], $request ) );
	}

	/**
	 * @testdox Should refuse install link requests from a Shop Manager.
	 */
	public function test_install_url_refuses_shop_manager(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );

		$request = new WP_REST_Request( 'GET', '/wc/v3/marketplace/subscriptions/install-url' );
		$request->set_param( 'product_key', 'any' );

		$this->assertSame( 403, rest_get_server()->dispatch( $request )->get_status() );
	}

	/**
	 * Connect the store, cache one subscription and log in a shop manager, so review requests have something to point at.
	 *
	 * @param string $product_key Product key of the cached subscription.
	 */
	private function prepare_review_env( string $product_key = 'review-key' ): void {
		WC_Helper_Options::update(
			'auth',
			array(
				'access_token'        => 'token',
				'access_token_secret' => 'secret',
				'site_id'             => 12,
			)
		);
		set_transient(
			'_woocommerce_helper_subscriptions',
			array(
				array(
					'product_id'  => 123,
					'product_key' => $product_key,
					'zip_slug'    => 'review-extension',
					'connections' => array( 12 ),
				),
			),
			HOUR_IN_SECONDS
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
	}

	/**
	 * Answer every outgoing request with the given status and JSON body, or fail it when the status is 0, and record the requests.
	 *
	 * @param int   $code Response status, or 0 for a transport failure.
	 * @param array $body Response body.
	 * @return ArrayObject Receives each request's URL and args.
	 */
	private function mock_review_url_response( int $code, array $body ): ArrayObject {
		$requests = new ArrayObject();
		add_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) use ( $code, $body, $requests ) {
				$requests[] = array(
					'url'  => $url,
					'args' => $args,
				);
				if ( 0 === $code ) {
					return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
				}
				return array(
					'response' => array( 'code' => $code ),
					'body'     => wp_json_encode( $body ),
				);
			},
			10,
			3
		);
		return $requests;
	}

	/**
	 * Dispatch a review-url request through the REST server.
	 *
	 * @param string $product_key Product key to send.
	 * @return WP_REST_Response
	 */
	private function request_review_url( string $product_key = 'review-key' ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/wc/v3/marketplace/subscriptions/review-url' );
		$request->set_param( 'product_key', $product_key );
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * @testdox Should return the WooCommerce.com review link from a signed request, following the woo_com_base_url filter.
	 * @testWith ["", "https://woocommerce.com/store-review/abc/"]
	 *           ["https://3.woocommerce.test/", "https://3.woocommerce.test/store-review/abc/"]
	 *
	 * @param string $base_url Filtered WooCommerce.com base URL, or empty for the default.
	 * @param string $url      Review link WooCommerce.com returns.
	 */
	public function test_review_url_returns_the_woocommerce_com_link( string $base_url, string $url ): void {
		$this->prepare_review_env();
		if ( $base_url ) {
			add_filter( 'woo_com_base_url', fn() => $base_url );
		}
		$requests = $this->mock_review_url_response( 200, array( 'url' => $url ) );

		$response = $this->request_review_url();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'url' => $url ), $response->get_data() );
		$this->assertCount( 1, $requests, 'Only the review-url request should be made' );
		$this->assertStringContainsString( '/helper/1.0/review-url', $requests[0]['url'] );
		$this->assertSame( 'POST', $requests[0]['args']['method'] );
		$this->assertSame( 'Bearer token', $requests[0]['args']['headers']['Authorization'] );
		$this->assertNotEmpty( $requests[0]['args']['headers']['X-Woo-Signature'] );
		$this->assertSame( array( 'product_key' => 'review-key' ), json_decode( $requests[0]['args']['body'], true ) );
	}

	/**
	 * @testdox Should answer 502 instead of passing on a link it can't trust.
	 * @testWith [0, {}]
	 *           [500, {"url": "https://woocommerce.com/store-review/abc/"}]
	 *           [200, {"message": "no url"}]
	 *           [200, {"url": "https://evil.example/store-review/abc/"}]
	 *           [200, {"url": "https://woocommerce.com.evil.example/"}]
	 *           [200, {"url": "https://woocommerce.com:4443/"}]
	 *           [200, {"url": "http://woocommerce.com/store-review/abc/"}]
	 *           [200, {"url": "javascript:alert(1)"}]
	 *           [200, {"url": "https://evil.example\\@woocommerce.com/"}]
	 *           [200, {"url": "https://woocommerce.com/a\\b"}]
	 *           [200, {"url": "https://evilwoocommerce.com/"}]
	 *           [200, {"url": "https://sub.woocommerce.com/"}]
	 *           [200, {"url": "https://user:pass@woocommerce.com/"}]
	 *
	 * @param int   $code Response status.
	 * @param array $body Response body.
	 */
	public function test_review_url_rejects_unusable_responses( int $code, array $body ): void {
		$this->prepare_review_env();
		$this->mock_review_url_response( $code, $body );

		$response = $this->request_review_url();

		$this->assertSame( 502, $response->get_status() );
		$this->assertSame( 'woocommerce_helper_review_url_failed', $response->get_data()['code'] );
		$this->assertSame( $code, $response->get_data()['data']['upstream_status'] );
	}

	/**
	 * @testdox Should pass on the reconnect advice when the store has no token or WooCommerce.com refuses it.
	 * @testWith [0]
	 *           [401]
	 *           [403]
	 *
	 * @param int $upstream_status WooCommerce.com's answer, or 0 when the store has no token to sign with.
	 */
	public function test_review_url_passes_on_the_authentication_error( int $upstream_status ): void {
		$this->prepare_review_env();
		if ( 0 === $upstream_status ) {
			WC_Helper_Options::update( 'auth', array() );
		}
		$requests = $this->mock_review_url_response( $upstream_status, array() );

		$response = $this->request_review_url();

		$this->assertSame( 502, $response->get_status() );
		$this->assertStringContainsString( 'disconnect your store from WooCommerce.com and reconnect', $response->get_data()['message'] );
		$this->assertSame( $upstream_status, $response->get_data()['data']['upstream_status'] );
		$this->assertCount( $upstream_status ? 1 : 0, $requests );
	}

	/**
	 * @testdox Should answer 400 without asking WooCommerce.com about a key this store doesn't have.
	 * @testWith ["", "review-key"]
	 *           ["unknown-key", "review-key"]
	 *           ["1e3", "1000"]
	 *
	 * @param string $product_key Product key from the request.
	 * @param string $stored_key  Product key of the cached subscription.
	 */
	public function test_review_url_rejects_unknown_keys( string $product_key, string $stored_key ): void {
		$this->prepare_review_env( $stored_key );
		$requests = $this->mock_review_url_response( 200, array( 'url' => 'https://woocommerce.com/' ) );

		$response = $this->request_review_url( $product_key );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'woocommerce_helper_review_unknown_subscription', $response->get_data()['code'] );
		$this->assertCount( 0, $requests, 'No request should reach WooCommerce.com' );
	}

	/**
	 * @testdox Should ask to try again, not report an unknown key, when the subscription list comes back empty.
	 */
	public function test_review_url_asks_to_try_again_without_subscriptions(): void {
		$this->prepare_review_env();
		set_transient( '_woocommerce_helper_subscriptions', array(), HOUR_IN_SECONDS );
		$requests = $this->mock_review_url_response( 200, array( 'url' => 'https://woocommerce.com/' ) );

		$response = $this->request_review_url();

		$this->assertSame( 502, $response->get_status() );
		$this->assertSame( 'woocommerce_helper_review_url_failed', $response->get_data()['code'] );
		$this->assertCount( 0, $requests, 'No request should reach WooCommerce.com' );
	}

	/**
	 * @testdox Should refuse review link requests from users who can't manage WooCommerce.
	 */
	public function test_review_url_requires_manage_woocommerce(): void {
		$this->prepare_review_env();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$requests = $this->mock_review_url_response( 200, array( 'url' => 'https://woocommerce.com/' ) );

		$this->assertSame( 403, $this->request_review_url()->get_status() );
		$this->assertCount( 0, $requests, 'No request should reach WooCommerce.com' );
	}
}
