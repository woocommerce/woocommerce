<?php

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Admin\API;

use Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper;
use WC_REST_Unit_Test_Case;
use WP_REST_Request;

/**
 * LaunchYourStoreTest API controller test.
 *
 * @class LaunchYourStoreTest.
 */
class LaunchYourStoreTest extends WC_REST_Unit_Test_Case {
	/**
	 * Endpoint.
	 *
	 * @var string
	 */
	const ENDPOINT = '/wc-admin/launch-your-store';

	/**
	 * Set up.
	 */
	public function setUp(): void {
		parent::setUp();

		// Register an administrator user and log in.
		$this->user = $this->factory->user->create(
			array(
				'role' => 'administrator',
			)
		);
		wp_set_current_user( $this->user );
	}

	/**
	 * Get test order count.
	 *
	 * @return mixed
	 */
	protected function get_order_count() {
		$request = new WP_REST_Request( 'GET', self::ENDPOINT . '/woopayments/test-orders/count' );
		return $this->server->dispatch( $request )->get_data()['count'];
	}

	/**
	 * Check whether any WooPayments test orders exist.
	 *
	 * @return bool
	 */
	protected function has_test_orders() {
		$request = new WP_REST_Request( 'GET', self::ENDPOINT . '/woopayments/test-orders/has' );
		return $this->server->dispatch( $request )->get_data()['has_orders'];
	}

	/**
	 * Add a new test order
	 *
	 * @return void
	 */
	protected function add_test_order() {
		$order = OrderHelper::create_order( $this->user );
		$order->update_meta_data( '_wcpay_mode', 'test' );
		$order->save();
	}

	/**
	 * Add multiple WooPayments test orders.
	 *
	 * @param int $count Number of orders to create.
	 *
	 * @return void
	 */
	protected function add_test_orders( int $count ) {
		for ( $i = 0; $i < $count; $i++ ) {
			$this->add_test_order();
		}
	}

	/**
	 * Test order count.
	 *
	 * @return void
	 */
	public function test_it_returns_test_order_count() {
		$count = $this->get_order_count();
		$this->assertEquals( 0, $count );

		$this->add_test_order();
		$this->add_test_order();

		$count = $this->get_order_count();
		$this->assertEquals( 2, $count );
	}

	/**
	 * Test order presence endpoint.
	 *
	 * @return void
	 */
	public function test_it_returns_whether_test_orders_exist() {
		$this->assertFalse( $this->has_test_orders() );

		$this->add_test_order();

		$this->assertTrue( $this->has_test_orders() );
	}

	/**
	 * Test delete endpoint returns 204.
	 *
	 * @return void
	 */
	public function test_delete_endpoint_returns_204() {
		$request = new WP_REST_Request( 'DELETE', self::ENDPOINT . '/woopayments/test-orders' );
		$status  = $this->server->dispatch( $request )->get_status();
		$this->assertEquals( 204, $status );
	}

	/**
	 * Test delete order endpoint.
	 *
	 * @return void
	 */
	public function test_delete_endpoint_deletes_test_order() {
		$this->add_test_order();
		$this->add_test_order();
		$request = new WP_REST_Request( 'DELETE', self::ENDPOINT . '/woopayments/test-orders' );
		$this->server->dispatch( $request );
		$this->assertEquals( 0, $this->get_order_count() );
		$this->assertFalse( $this->has_test_orders() );
	}

	/**
	 * Test delete endpoint deletes test orders across multiple batches.
	 *
	 * @return void
	 */
	public function test_delete_endpoint_deletes_test_orders_across_multiple_batches() {
		$this->add_test_orders( 101 );

		$request = new WP_REST_Request( 'DELETE', self::ENDPOINT . '/woopayments/test-orders' );
		$this->server->dispatch( $request );

		$this->assertEquals( 0, $this->get_order_count() );
		$this->assertFalse( $this->has_test_orders() );
	}

	/**
	 * @testdox Should initialize the default visibility settings for fresh and existing sites.
	 *
	 * @dataProvider provide_initial_visibility_defaults
	 *
	 * @param string      $fresh_site Whether the site is fresh.
	 * @param string|null $coming_soon Existing coming soon state, or null for an unset option.
	 * @param string      $expected_store_pages_only Expected store-pages-only state.
	 */
	public function test_initialize_coming_soon_defaults( string $fresh_site, ?string $coming_soon, string $expected_store_pages_only ): void {
		update_option( 'fresh_site', $fresh_site );
		update_option( 'woocommerce_store_pages_only', 'yes' );
		delete_option( 'woocommerce_coming_soon' );
		delete_option( 'woocommerce_private_link' );
		delete_option( 'woocommerce_share_key' );
		if ( null !== $coming_soon ) {
			update_option( 'woocommerce_coming_soon', $coming_soon );
		}

		$request  = new WP_REST_Request( 'POST', self::ENDPOINT . '/initialize-coming-soon' );
		$response = $this->server->dispatch( $request );

		$this->assertSame( 200, $response->get_status(), 'Initialization should succeed.' );
		$this->assertTrue( $response->get_data(), 'Initialization should return success.' );
		$this->assertSame( 'yes', get_option( 'woocommerce_coming_soon' ), 'Coming soon should be enabled by default.' );
		$this->assertSame( $expected_store_pages_only, get_option( 'woocommerce_store_pages_only' ), 'The scope should match site freshness.' );
		$this->assertSame( 'no', get_option( 'woocommerce_private_link' ), 'Private links should be disabled by default.' );
		$this->assertSame( 32, strlen( get_option( 'woocommerce_share_key' ) ), 'A share key should be generated.' );
	}

	/**
	 * Provides site freshness and existing visibility states.
	 *
	 * @return array
	 */
	public function provide_initial_visibility_defaults(): array {
		return array(
			'fresh site, unset state'           => array( '1', null, 'no' ),
			'fresh site, live state'            => array( '1', 'no', 'no' ),
			'fresh site, store pages hidden'    => array( '1', 'yes', 'no' ),
			'existing site, unset state'        => array( '0', null, 'yes' ),
			'existing site, live state'         => array( '0', 'no', 'yes' ),
			'existing site, store pages hidden' => array( '0', 'yes', 'yes' ),
		);
	}

	/**
	 * @testdox Should leave all visibility options untouched when the whole site is already hidden.
	 *
	 * @dataProvider provide_whole_site_visibility_states
	 *
	 * @param string|null $store_pages_only Existing scope, or null for an unset option.
	 */
	public function test_initialize_coming_soon_preserves_existing_state( ?string $store_pages_only ): void {
		update_option( 'fresh_site', '0' );
		update_option( 'woocommerce_coming_soon', 'yes' );
		delete_option( 'woocommerce_store_pages_only' );
		if ( null !== $store_pages_only ) {
			update_option( 'woocommerce_store_pages_only', $store_pages_only );
		}
		delete_option( 'woocommerce_private_link' );
		delete_option( 'woocommerce_share_key' );
		$filter_calls = 0;
		$filter       = function () use ( &$filter_calls ) {
			++$filter_calls;
			return 'no';
		};
		add_filter( 'woocommerce_initial_coming_soon', $filter );
		add_filter( 'woocommerce_initial_store_pages_only', $filter );

		try {
			$request  = new WP_REST_Request( 'POST', self::ENDPOINT . '/initialize-coming-soon' );
			$response = $this->server->dispatch( $request );

			$this->assertTrue( $response->get_data(), 'Already initialized stores should return success.' );
			$this->assertSame( 'yes', get_option( 'woocommerce_coming_soon' ), 'Coming soon should remain enabled.' );
			$this->assertSame( $store_pages_only ?? false, get_option( 'woocommerce_store_pages_only' ), 'The whole-site visibility scope should remain untouched.' );
			$this->assertFalse( get_option( 'woocommerce_private_link' ), 'Private link settings should not be initialized.' );
			$this->assertFalse( get_option( 'woocommerce_share_key' ), 'A share key should not be generated.' );
			$this->assertSame( 0, $filter_calls, 'Initialization filters should not run for an already hidden store.' );
		} finally {
			remove_filter( 'woocommerce_initial_coming_soon', $filter );
			remove_filter( 'woocommerce_initial_store_pages_only', $filter );
		}
	}

	/**
	 * Provides scope values that hide the whole site.
	 *
	 * @return array
	 */
	public function provide_whole_site_visibility_states(): array {
		return array(
			'whole site'       => array( 'no' ),
			'unset scope'      => array( null ),
			'empty scope'      => array( '' ),
			'unexpected scope' => array( 'invalid' ),
		);
	}

	/**
	 * @testdox Should run initialization filters on a fresh site with store pages already hidden.
	 */
	public function test_initialize_coming_soon_filters_for_new_store(): void {
		update_option( 'fresh_site', '1' );
		update_option( 'woocommerce_coming_soon', 'yes' );
		update_option( 'woocommerce_store_pages_only', 'yes' );
		$coming_soon_filter = function () {
			return 'no';
		};
		$scope_filter       = function () {
			return 'yes';
		};
		add_filter( 'woocommerce_initial_coming_soon', $coming_soon_filter );
		add_filter( 'woocommerce_initial_store_pages_only', $scope_filter );

		try {
			$request  = new WP_REST_Request( 'POST', self::ENDPOINT . '/initialize-coming-soon' );
			$response = $this->server->dispatch( $request );

			$this->assertTrue( $response->get_data(), 'New store initialization should succeed.' );
			$this->assertSame( 'no', get_option( 'woocommerce_coming_soon' ), 'The coming soon filter should run for new stores.' );
			$this->assertSame( 'yes', get_option( 'woocommerce_store_pages_only' ), 'The scope filter should override the fresh-site default.' );
		} finally {
			remove_filter( 'woocommerce_initial_coming_soon', $coming_soon_filter );
			remove_filter( 'woocommerce_initial_store_pages_only', $scope_filter );
		}
	}

	/**
	 * @testdox Should save filtered initialization states and fall back to defaults for invalid values.
	 *
	 * @dataProvider provide_filtered_visibility_states
	 *
	 * @param mixed  $filtered_value Value returned by initialization filters.
	 * @param string $expected_value Expected stored state.
	 */
	public function test_initialize_coming_soon_filters( $filtered_value, string $expected_value ): void {
		update_option( 'fresh_site', '0' );
		update_option( 'woocommerce_coming_soon', 'no' );
		update_option( 'woocommerce_private_link', 'yes' );
		update_option( 'woocommerce_share_key', 'existing-share-key' );
		$filter = function ( $initial_state ) use ( $filtered_value ) {
			$this->assertSame( 'yes', $initial_state, 'Filters should receive the default before it is saved.' );
			$this->assertSame( 'no', get_option( 'woocommerce_coming_soon' ), 'Filters should run before visibility is saved.' );
			return $filtered_value;
		};
		add_filter( 'woocommerce_initial_coming_soon', $filter );
		add_filter( 'woocommerce_initial_store_pages_only', $filter );

		try {
			$request  = new WP_REST_Request( 'POST', self::ENDPOINT . '/initialize-coming-soon' );
			$response = $this->server->dispatch( $request );

			$this->assertTrue( $response->get_data(), 'Filtered initialization should succeed.' );
			$this->assertSame( $expected_value, get_option( 'woocommerce_coming_soon' ), 'The coming soon state should respect valid filter values.' );
			$this->assertSame( $expected_value, get_option( 'woocommerce_store_pages_only' ), 'The store-pages-only state should respect valid filter values.' );
			$this->assertSame( 'yes', get_option( 'woocommerce_private_link' ), 'Existing private links should be preserved.' );
			$this->assertSame( 'existing-share-key', get_option( 'woocommerce_share_key' ), 'Existing share keys should be preserved.' );
		} finally {
			remove_filter( 'woocommerce_initial_coming_soon', $filter );
			remove_filter( 'woocommerce_initial_store_pages_only', $filter );
		}
	}

	/**
	 * Provides valid and invalid initialization filter values.
	 *
	 * @return array
	 */
	public function provide_filtered_visibility_states(): array {
		return array(
			'enabled'        => array( 'yes', 'yes' ),
			'disabled'       => array( 'no', 'no' ),
			'invalid string' => array( 'invalid', 'yes' ),
			'boolean'        => array( false, 'yes' ),
			'array'          => array( array(), 'yes' ),
		);
	}
}
