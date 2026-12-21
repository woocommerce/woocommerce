<?php

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Admin\API;

use Automattic\WooCommerce\Enums\OrderStatus;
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
	 * Add lightweight test-mode orders, without line items, for volume tests.
	 *
	 * @param int $count How many orders to create.
	 * @return int[] Created order IDs.
	 */
	protected function add_empty_test_orders( int $count ): array {
		$order_ids = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$order = wc_create_order();
			$order->update_meta_data( '_wcpay_mode', 'test' );
			$order->save();
			$order_ids[] = $order->get_id();
		}

		return $order_ids;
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

		$count = $this->get_order_count();
		$this->assertEquals( 1, $count );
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
		$request = new WP_REST_Request( 'DELETE', self::ENDPOINT . '/woopayments/test-orders' );
		$this->server->dispatch( $request );
		$this->assertEquals( 0, $this->get_order_count() );
	}

	/**
	 * @testdox Should count all WooPayments test orders regardless of posts_per_page.
	 */
	public function test_count_is_not_capped_by_posts_per_page(): void {
		update_option( 'posts_per_page', 5 );

		$this->add_empty_test_orders( 8 );
		wc_create_order();

		$this->assertSame( 8, $this->get_order_count(), 'Every test order should be counted, and orders without test-mode meta should not be.' );
	}

	/**
	 * @testdox Should trash every WooPayments test order across batches without deleting live orders.
	 */
	public function test_delete_endpoint_trashes_all_test_orders_across_batches(): void {
		$test_order_ids = $this->add_empty_test_orders( 105 );
		$live_order     = wc_create_order();

		$request = new WP_REST_Request( 'DELETE', self::ENDPOINT . '/woopayments/test-orders' );
		$status  = $this->server->dispatch( $request )->get_status();

		$this->assertSame( 204, $status, 'The delete endpoint should return 204.' );
		$this->assertSame( 0, $this->get_order_count(), 'Every test order should be gone from active statuses after the delete request.' );

		$first_test_order = wc_get_order( $test_order_ids[0] );
		$last_test_order  = wc_get_order( $test_order_ids[104] );
		$this->assertInstanceOf( \WC_Order::class, $first_test_order, 'Test orders should be trashed rather than permanently deleted.' );
		$this->assertSame( OrderStatus::TRASH, $first_test_order->get_status(), 'The first test order should be in trash.' );
		$this->assertInstanceOf( \WC_Order::class, $last_test_order, 'Test orders from later batches should be trashed rather than permanently deleted.' );
		$this->assertSame( OrderStatus::TRASH, $last_test_order->get_status(), 'The last test order should be in trash.' );

		$live_order = wc_get_order( $live_order->get_id() );
		$this->assertInstanceOf( \WC_Order::class, $live_order, 'Orders without test-mode meta should survive the delete request.' );
		$this->assertNotSame( OrderStatus::TRASH, $live_order->get_status(), 'Orders without test-mode meta should not be trashed.' );
	}

	/**
	 * @testdox Should stop batch cleanup when a full batch makes no progress.
	 *
	 * @testWith [false, 1]
	 *           [true, 2]
	 *
	 * @param bool $delete_return_value Return value from the woocommerce_pre_delete_order filter.
	 * @param int  $expected_queries    Expected number of test-order batch queries before stopping.
	 */
	public function test_delete_endpoint_stops_when_batch_cannot_be_deleted( bool $delete_return_value, int $expected_queries ): void {
		$this->add_empty_test_orders( 100 );

		$query_count    = 0;
		$count_query    = function ( $results, $args ) use ( &$query_count ) {
			if ( '_wcpay_mode' === ( $args['meta_key'] ?? '' ) ) {
				++$query_count;
			}
			return $results;
		};
		$prevent_delete = function () use ( $delete_return_value ) {
			return $delete_return_value;
		};

		add_filter( 'woocommerce_pre_delete_order', $prevent_delete );
		add_filter( 'woocommerce_order_query', $count_query, 10, 2 );

		try {
			$request = new WP_REST_Request( 'DELETE', self::ENDPOINT . '/woopayments/test-orders' );
			$status  = $this->server->dispatch( $request )->get_status();

			$this->assertSame( 204, $status, 'The delete endpoint should still return 204.' );
			$this->assertSame( $expected_queries, $query_count, 'Cleanup should stop once a batch makes no progress.' );
		} finally {
			remove_filter( 'woocommerce_pre_delete_order', $prevent_delete );
			remove_filter( 'woocommerce_order_query', $count_query, 10 );
		}

		$this->assertSame( 100, $this->get_order_count(), 'Undeletable test orders should remain in place.' );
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
