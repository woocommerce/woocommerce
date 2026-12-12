<?php
/**
 * Checkout session lock tests.
 */

declare(strict_types=1);

namespace Automattic\WooCommerce\Tests\Blocks\StoreApi\Routes;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\StoreApi\Routes\V1\Checkout as CheckoutRoute;
use Automattic\WooCommerce\StoreApi\Routes\V1\Ucp\CheckoutSessionsComplete;
use Automattic\WooCommerce\StoreApi\Utilities\OrderController;
use Automattic\WooCommerce\StoreApi\Utilities\SessionConcurrencyGuard;

/**
 * Tests for checkout state after order-lock contention.
 */
class CheckoutSessionLockTests extends \WC_Unit_Test_Case {

	/**
	 * @testdox Checkout retains the active session baseline when another handler captures state.
	 */
	public function test_checkout_rejects_changed_persisted_session(): void {
		$sut              = ( new \ReflectionClass( CheckoutRoute::class ) )->newInstanceWithoutConstructor();
		$assert_unchanged = new \ReflectionMethod( CheckoutRoute::class, 'throw_if_persisted_session_changed' );
		$assert_unchanged->setAccessible( true );

		$original_session = WC()->session;
		$session          = new class() extends \WC_Session_Handler {
			/**
			 * Simulated persisted session data.
			 *
			 * @var array
			 */
			public $persisted_data = array( 'version' => 'external' );

			/**
			 * Get the simulated persisted session data.
			 *
			 * @return array
			 */
			public function get_session_data_from_storage(): array {
				return $this->persisted_data;
			}
		};
		WC()->session     = $session;
		SessionConcurrencyGuard::capture( $session, array( 'version' => 'loaded' ) );
		SessionConcurrencyGuard::capture( new \WC_Session_Handler(), array( 'version' => 'temporary-handler' ) );

		try {
			try {
				$assert_unchanged->invoke( $sut );
				$this->fail( 'Checkout should reject a session changed by another request.' );
			} catch ( RouteException $error ) {
				$this->assertSame( 'woocommerce_rest_checkout_session_changed', $error->getErrorCode() );
				$this->assertSame( 409, $error->getCode() );
			}
		} finally {
			WC()->session = $original_session;
		}
	}

	/**
	 * @testdox UCP checkout takes the shared order lock and then refuses session state changed by another request.
	 */
	public function test_ucp_checkout_locks_the_order_and_rejects_changed_persisted_session(): void {
		global $wpdb;

		$sut           = ( new \ReflectionClass( CheckoutSessionsComplete::class ) )->newInstanceWithoutConstructor();
		$open_checkout = new \ReflectionMethod( CheckoutSessionsComplete::class, 'open_checkout' );
		$open_checkout->setAccessible( true );

		$order            = wc_create_order( array( 'status' => 'checkout-draft' ) );
		$original_session = WC()->session;
		$session          = new class() extends \WC_Session_Handler {
			/**
			 * Simulated persisted session data.
			 *
			 * @var array
			 */
			public $persisted_data = array();

			/**
			 * Get the simulated persisted session data.
			 *
			 * @return array
			 */
			public function get_session_data_from_storage(): array {
				return $this->persisted_data;
			}
		};
		$loaded           = array(
			'store_api_draft_order' => $order->get_id(),
			'ucp_checkout'          => array( 'created_at' => time() ),
		);
		$session->set( 'store_api_draft_order', $order->get_id() );
		$session->set( 'ucp_checkout', $loaded['ucp_checkout'] );
		$session->persisted_data = array_merge( $loaded, array( 'external_change' => true ) );
		WC()->session            = $session;
		SessionConcurrencyGuard::capture( $session, $loaded );

		$option_name = OrderController::ORDER_LOCK_OPTION_PREFIX . $order->get_id();
		$expiry      = number_format( microtime( true ) + 0.1, 6, '.', '' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Simulates another request's order lock.
		$wpdb->insert(
			$wpdb->options,
			array(
				'option_name'  => $option_name,
				'option_value' => $expiry,
				'autoload'     => 'no',
			),
			array( '%s', '%s', '%s' )
		);

		try {
			$response = $open_checkout->invoke( $sut, true );

			$this->assertInstanceOf( \WP_REST_Response::class, $response );
			$this->assertSame( 409, $response->get_status() );
			$this->assertSame( 'CONFLICT', $response->get_data()['messages'][0]['code'] );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the lock row as another request would.
			$holder = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $option_name ) );
			$this->assertNotNull( $holder );
			$this->assertNotSame( $expiry, $holder, 'UCP must hold the shared order lock itself before checking the session.' );
		} finally {
			delete_option( $option_name );
			WC()->session = $original_session;
		}
	}

	/**
	 * @testdox Checkout allows current-request changes when persisted session data is unchanged.
	 */
	public function test_checkout_allows_unchanged_persisted_session(): void {
		$sut              = ( new \ReflectionClass( CheckoutRoute::class ) )->newInstanceWithoutConstructor();
		$assert_unchanged = new \ReflectionMethod( CheckoutRoute::class, 'throw_if_persisted_session_changed' );
		$assert_unchanged->setAccessible( true );

		$original_session = WC()->session;
		$session          = new class() extends \WC_Session_Handler {
			/**
			 * Get the unchanged simulated persisted session data.
			 *
			 * @return array
			 */
			public function get_session_data_from_storage(): array {
				return array( 'version' => 'loaded' );
			}
		};
		WC()->session     = $session;
		SessionConcurrencyGuard::capture( $session, array( 'version' => 'loaded' ) );

		try {
			$assert_unchanged->invoke( $sut );
			$this->assertTrue( true );
		} finally {
			WC()->session = $original_session;
		}
	}
}
