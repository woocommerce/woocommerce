<?php

namespace Automattic\WooCommerce\Tests\Internal\Utilities;

use ActionScheduler_Logger;
use ActionScheduler_Store;
use Automattic\WooCommerce\Internal\Utilities\Users;
use WC_Helper_Customer;
use WC_Helper_Order;
use WC_Privacy_Erasers;
use WC_Install;
use WC_Unit_Test_Case;

class UsersTest extends WC_Unit_Test_Case {
	/**
	 * Within a multisite network, the same order IDs can be re-used across multiple blogs. This test describes our
	 * management of this problem, in relation to our caching of the last order placed by each user.
	 *
	 * To test this, we contrive a situation where two separate users place orders on different blogs within the same
	 * network, and where those orders have the same ID. Then, ensure we don't expose information about one customer's
	 * order to the other customer.
	 */
	public function test_get_last_customer_order() {
		$this->skipWithoutMultisite();

		$customer = WC_Helper_Customer::create_customer( 'test1', 'pass1', 'test1@example.com' )->get_id();
		$subsite  = $this->make_network_site( '/site-1/' );

		// Create some network-wide user meta data, and repeat using the equivalent network-aware functionality from
		// the Users utility.
		update_user_meta( $customer, 'test_data', 'foo' );
		Users::update_site_user_meta( $customer, 'test_data', 'bar' );

		// Switch to our subsite, and ensure meta data is appropriately isolated.
		switch_to_blog( $subsite );

		$this->assertEquals(
			'foo',
			get_user_meta( $customer, 'test_data', true ),
			'It remains possible to fetch the network-wide user meta using standard WP functions.'
		);

		$this->assertNotEquals(
			'bar',
			Users::get_site_user_meta( $customer, 'test_data', true ),
			'Site-specific user meta set at network level is unavailable in the context of a subsite.'
		);

		Users::update_site_user_meta( $customer, 'test_data', 'baz' );

		$this->assertEquals(
			'baz',
			Users::get_site_user_meta( $customer, 'test_data', true ),
			'Once site-specific user meta is set, it will successfully be fetched.'
		);

		$this->assertEquals(
			'foo',
			get_user_meta( $customer, 'test_data', true ),
			'Network-wide user meta remains isolated from site-specific user meta (unless a prefix collision occurs.'
		);

		$this->assertFalse(
			Users::delete_site_user_meta( $customer, 'test_data', 'bad' ),
			'Deletion of site-specific user meta follows the same rules as delete_user_meta when a previous value is provided.'
		);

		$this->assertTrue(
			Users::delete_site_user_meta( $customer, 'test_data', 'baz' ),
			'Deletion of site-specific user meta follows the same rules as delete_user_meta when a previous value is provided.'
		);

		wp_delete_site( $subsite );
		restore_current_blog();
	}

	/**
	 * @testDox Test that we can retrieve a user in the current site.
	 */
	public function test_get_user_in_current_site() {
		$this->skipWithoutMultisite();
		$this->register_legacy_proxy_function_mocks(
			array(
				'user_can' => function ( $user, $capability ) use ( &$manage_network_users ) {
					return 'manage_network_users' === $capability ? $manage_network_users : user_can( $user, $capability );
				},
			)
		);

		// We start with a customer and we make the active user a regular (non super-)admin within the same site.
		$customer             = WC_Helper_Customer::create_customer( 'users_test1', 'pass1', 'users_test1@example.com' );
		$active_user          = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$manage_network_users = false;

		wp_set_current_user( $active_user );
		$this->assertEquals(
			$customer->get_id(),
			Users::get_user_in_current_site( $customer->get_id() )->ID,
			'The active user can see customers who belong to the same site.'
		);

		// We create and switch to a new site within the network. Initially, neither test user is added to this site.
		$subsite = $this->make_network_site( '/independently-operated-site-within-network/' );
		switch_to_blog( $subsite );

		$this->assertWPError(
			Users::get_user_in_current_site( $customer->get_id() ),
			'The active user cannot see the customer, as neither are part of the same site.'
		);

		add_user_to_blog( $subsite, $active_user, 'administrator' );
		$this->assertWPError(
			Users::get_user_in_current_site( $customer->get_id() ),
			'The active user cannot see a customer who is not part of the same site.'
		);

		$manage_network_users = true;
		$this->assertEquals(
			$customer->get_id(),
			Users::get_user_in_current_site( $customer->get_id() )->ID,
			'An active user with manage_network_users capabilities can see customers even if they do not belong to the current site.'
		);

		$manage_network_users = false;
		update_site_option( 'woocommerce_network_wide_customers', 'yes' );
		$this->assertEquals(
			$customer->get_id(),
			Users::get_user_in_current_site( $customer->get_id() )->ID,
			'An active user can see customers who do not belong to the current site if the legacy woocommerce_network_wide_customers mode is enabled.'
		);

		wp_delete_site( $subsite );
		restore_current_blog();
	}

	/**
	 * Creates a new subsite on the network.
	 *
	 * This work is expensive, so should probably be moved to the bootstrap phase (if we detect the tests are running in
	 * a multisite environment) and we can re-use the schema instead of recreating them. Currently, though, this is one
	 * of the only areas where we require this.
	 *
	 * @param string $path Subsite blog path.
	 *
	 * @return int
	 */
	private function make_network_site( string $path ): int {
		$blog_id = $this->factory->blog->create(
			array(
				'path' => $path,
			)
		);

		switch_to_blog( $blog_id );
		WC_Install::install();
		ActionScheduler_Store::instance()->init();
		ActionScheduler_Logger::instance()->init();
		restore_current_blog();

		return $blog_id;
	}

	/**
	 * @testdox A matching billing email should stand in for verification on an ordinary guest order.
	 */
	public function test_matching_email_skips_verification_for_a_guest_order(): void {
		wp_set_current_user( 0 );

		$order = $this->create_aged_guest_order();

		$this->assertFalse(
			Users::should_user_verify_order_email( $order->get_id(), $order->get_billing_email() ),
			'The billing email of an ordinary guest order stands in for verification'
		);
	}

	/**
	 * @testdox The placeholder billing email of an anonymized order should not stand in for verification.
	 */
	public function test_placeholder_email_does_not_skip_verification(): void {
		wp_set_current_user( 0 );

		$order = $this->create_aged_guest_order();
		WC_Privacy_Erasers::remove_order_personal_data( $order );

		$order = wc_get_order( $order->get_id() );

		$this->assertTrue(
			Users::should_user_verify_order_email( $order->get_id(), $order->get_billing_email() ),
			'The placeholder billing email does not stand in for verification'
		);
	}

	/**
	 * @testdox The grace period should not open an anonymized order.
	 */
	public function test_grace_period_does_not_open_an_anonymized_order(): void {
		wp_set_current_user( 0 );

		$fresh_order = WC_Helper_Order::create_order( 0 );

		$this->assertFalse(
			Users::should_user_verify_order_email( $fresh_order->get_id() ),
			'A freshly placed guest order is readable within the grace period'
		);

		$anonymized_order = WC_Helper_Order::create_order( 0 );
		WC_Privacy_Erasers::remove_order_personal_data( $anonymized_order );

		$this->assertTrue(
			Users::should_user_verify_order_email( $anonymized_order->get_id() ),
			'An anonymized order is not readable within the grace period'
		);
	}

	/**
	 * @testdox A payment verification remembered for a guest order should not survive its anonymization.
	 */
	public function test_remembered_payment_verification_does_not_survive_anonymization(): void {
		wp_set_current_user( 0 );

		if ( is_null( wc()->session ) ) {
			wc()->initialize_session();
		}

		$order = $this->create_aged_guest_order();

		// Verifying the billing email on the payment page is remembered for later requests.
		$this->assertFalse(
			Users::should_user_verify_order_email( $order->get_id(), $order->get_billing_email(), 'order-pay' ),
			'A matching billing email verifies the shopper on the payment page'
		);
		$this->assertFalse(
			Users::should_user_verify_order_email( $order->get_id(), null, 'order-pay' ),
			'The remembered verification stands in for the email on a later request'
		);

		WC_Privacy_Erasers::remove_order_personal_data( $order );

		$order = wc_get_order( $order->get_id() );

		$this->assertTrue(
			Users::should_user_verify_order_email( $order->get_id(), null, 'order-pay' ),
			'The remembered verification no longer stands in once the order has been anonymized'
		);
		$this->assertTrue(
			Users::should_user_verify_order_email( $order->get_id(), $order->get_billing_email(), 'order-pay' ),
			'The placeholder billing email cannot restore the verification'
		);
	}

	/**
	 * @testdox has_verified_order_payment_email() reports a payment-page verification directly.
	 */
	public function test_has_verified_order_payment_email(): void {
		wp_set_current_user( 0 );

		if ( is_null( wc()->session ) ) {
			wc()->initialize_session();
		}

		$order = $this->create_aged_guest_order();

		$this->assertFalse(
			Users::has_verified_order_payment_email( $order ),
			'Nothing has been verified yet'
		);

		Users::should_user_verify_order_email( $order->get_id(), $order->get_billing_email(), 'order-pay' );

		$this->assertTrue(
			Users::has_verified_order_payment_email( $order ),
			'Verifying the billing email on the payment page is remembered for the rest of the session'
		);
	}

	/**
	 * @testdox An anonymized order that never had a billing email should still require verification.
	 */
	public function test_anonymized_order_without_a_billing_email_requires_verification(): void {
		wp_set_current_user( 0 );

		// Orders created by hand, or through a checkout with the field removed, can have no billing
		// email. The eraser leaves empty values alone but still flags the order as anonymized.
		$order = $this->create_aged_guest_order();
		$order->set_billing_email( '' );
		$order->save();

		WC_Privacy_Erasers::remove_order_personal_data( $order );

		$order = wc_get_order( $order->get_id() );

		$this->assertSame( '', $order->get_billing_email(), 'The order still has no billing email' );
		$this->assertTrue(
			Users::should_user_verify_order_email( $order->get_id() ),
			'An anonymized order with no billing email is not readable without verification'
		);
	}

	/**
	 * @testdox A shop manager should still be able to view an anonymized order.
	 */
	public function test_shop_manager_can_view_an_anonymized_order(): void {
		$order = $this->create_aged_guest_order();
		WC_Privacy_Erasers::remove_order_personal_data( $order );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'shop_manager' ) ) );

		$this->assertFalse(
			Users::should_user_verify_order_email( $order->get_id() ),
			'A shop manager reads an anonymized order through their own capabilities'
		);
	}

	/**
	 * Create a guest order placed long enough ago that the verification grace period has passed.
	 *
	 * @return \WC_Order
	 */
	private function create_aged_guest_order(): \WC_Order {
		$order = WC_Helper_Order::create_order( 0 );
		$order->set_date_created( time() - DAY_IN_SECONDS );
		$order->save();

		return $order;
	}
}
