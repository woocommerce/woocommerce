<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Orders;

use Automattic\WooCommerce\Internal\Orders\OrderReceivedAccess;
use Automattic\WooCommerce\Internal\Utilities\Users;
use Automattic\WooCommerce\Utilities\OrderUtil;
use WC_Helper_Customer;
use WC_Order;
use WC_Privacy_Erasers;
use WC_Unit_Test_Case;

/**
 * Tests for the order received page access rules.
 */
class OrderReceivedAccessTest extends WC_Unit_Test_Case {

	/**
	 * The System Under Test.
	 *
	 * @var OrderReceivedAccess
	 */
	private $sut;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->sut = wc_get_container()->get( OrderReceivedAccess::class );
		update_option( 'woocommerce_enable_guest_checkout', 'yes' );
		wp_set_current_user( 0 );
	}

	/**
	 * Tear down test fixtures.
	 */
	public function tearDown(): void {
		WC()->session->set( 'store_api_draft_order', null );
		WC()->session->set( 'customer', null );
		WC()->session->set( 'order_pay_email_verification', null );
		delete_option( 'woocommerce_enable_guest_checkout' );
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	/**
	 * Create a saved order with a billing email. The data store gives it an order key.
	 *
	 * @param int $customer_id Customer ID, or 0 for a guest order.
	 * @return WC_Order
	 */
	private function create_order( int $customer_id = 0 ): WC_Order {
		$order = new WC_Order();
		$order->set_customer_id( $customer_id );
		$order->set_billing_email( 'buyer@example.com' );
		$order->save();

		return $order;
	}

	/**
	 * Create an order placed an hour ago, after the grace period.
	 *
	 * @param int $customer_id Customer ID, or 0 for a guest order.
	 * @return WC_Order
	 */
	private function create_old_order( int $customer_id = 0 ): WC_Order {
		$order = $this->create_order( $customer_id );
		$order->set_date_created( time() - HOUR_IN_SECONDS );
		$order->save();

		return $order;
	}

	/**
	 * @testdox A wrong or empty order key gives no access, even to the owner.
	 */
	public function test_wrong_order_key_gives_no_access(): void {
		$customer = WC_Helper_Customer::create_customer();
		$order    = $this->create_order( $customer->get_id() );
		wp_set_current_user( $customer->get_id() );

		$this->assertFalse( $this->sut->current_user_can_view_order( $order, 'wrong' ) );
		$this->assertFalse( $this->sut->current_user_can_view_order( $order, '' ) );
		$this->assertFalse( $this->sut->guest_can_unlock_order( $order, '' ) );
	}

	/**
	 * @testdox A logged in owner can view their order, and other visitors must log in.
	 */
	public function test_customer_order_needs_the_owner(): void {
		$customer = WC_Helper_Customer::create_customer();
		$order    = $this->create_old_order( $customer->get_id() );
		$key      = $order->get_order_key();

		$this->assertFalse( $this->sut->current_user_can_view_order( $order, $key ), 'A guest must not view a customer order.' );
		$this->assertFalse( $this->sut->guest_can_unlock_order( $order, $key ), 'A guest must log in, not enter an email.' );

		wp_set_current_user( $customer->get_id() );
		$this->assertTrue( $this->sut->current_user_can_view_order( $order, $key ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'customer' ) ) );
		$this->assertFalse( $this->sut->current_user_can_view_order( $order, $key ), 'Another customer must not view the order.' );
	}

	/**
	 * @testdox Turning off woocommerce_order_received_verify_known_shoppers shows customer orders with the key.
	 */
	public function test_verify_known_shoppers_filter_shows_customer_orders(): void {
		$order = $this->create_old_order( WC_Helper_Customer::create_customer()->get_id() );
		add_filter( 'woocommerce_order_received_verify_known_shoppers', '__return_false' );

		$this->assertTrue( $this->sut->current_user_can_view_order( $order, $order->get_order_key() ) );
	}

	/**
	 * @testdox A guest sees a guest order during the grace period, and must unlock it with the email address after it.
	 */
	public function test_guest_order_grace_period_then_unlock(): void {
		$new_order = $this->create_order();
		$old_order = $this->create_old_order();

		$this->assertTrue( $this->sut->current_user_can_view_order( $new_order, $new_order->get_order_key() ), 'A new order is within the grace period.' );
		$this->assertFalse( $this->sut->current_user_can_view_order( $old_order, $old_order->get_order_key() ), 'An old order needs the email address.' );
		$this->assertTrue( $this->sut->guest_can_unlock_order( $old_order, $old_order->get_order_key() ) );
	}

	/**
	 * @testdox A guest cannot unlock a guest order while guest checkout is off.
	 */
	public function test_guest_order_cannot_be_unlocked_without_guest_checkout(): void {
		$order = $this->create_old_order();
		update_option( 'woocommerce_enable_guest_checkout', 'no' );

		$this->assertFalse( $this->sut->guest_can_unlock_order( $order, $order->get_order_key() ) );
	}

	/**
	 * @testdox A guest order without a billing email shows without a check, because no email can unlock it.
	 */
	public function test_guest_order_without_billing_email_shows(): void {
		$order = $this->create_old_order();
		$order->set_billing_email( '' );
		$order->save();

		$this->assertTrue( $this->sut->current_user_can_view_order( $order, $order->get_order_key() ) );
		$this->assertFalse( $this->sut->guest_can_unlock_order( $order, $order->get_order_key() ) );
	}

	/**
	 * @testdox A user who can read private orders sees a guest order without the email step, but still needs the order key.
	 */
	public function test_store_staff_can_view_guest_order(): void {
		$order = $this->create_old_order();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );

		$this->assertTrue( $this->sut->current_user_can_view_order( $order, $order->get_order_key() ) );
		$this->assertFalse( $this->sut->current_user_can_view_order( $order, 'wrong' ) );
	}

	/**
	 * @testdox Reading private orders does not open another customer's order, and the customer role cannot skip the email step.
	 */
	public function test_store_staff_access_is_limited_to_guest_orders(): void {
		$customer_order = $this->create_old_order( WC_Helper_Customer::create_customer()->get_id() );
		$guest_order    = $this->create_old_order();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertFalse( $this->sut->current_user_can_view_order( $customer_order, $customer_order->get_order_key() ), 'An admin must log in as the customer.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'customer' ) ) );
		$this->assertFalse( $this->sut->current_user_can_view_order( $guest_order, $guest_order->get_order_key() ), 'A customer must enter the email address.' );
	}

	/**
	 * @testdox A guest order shows while the session still holds it as the checkout draft.
	 */
	public function test_guest_order_in_session_shows(): void {
		$order = $this->create_old_order();
		WC()->session->set( 'store_api_draft_order', $order->get_id() );

		$this->assertTrue( $this->sut->current_user_can_view_order( $order, $order->get_order_key() ) );
	}

	/**
	 * @testdox An unsaved order never matches an empty session draft.
	 */
	public function test_unsaved_order_is_not_the_session_draft(): void {
		$order = new WC_Order();
		$order->set_order_key( 'wc_order_unsaved' );
		$order->set_billing_email( 'unsaved@example.com' );
		WC()->session->set( 'store_api_draft_order', null );

		$this->assertFalse( $this->sut->current_user_can_view_order( $order, 'wc_order_unsaved' ) );
	}

	/**
	 * @testdox A guest who verified the billing email on the order-pay page does not need to enter it again here.
	 */
	public function test_order_pay_verification_unlocks_order_received(): void {
		$order = $this->create_old_order();

		$this->assertFalse(
			$this->sut->current_user_can_view_order( $order, $order->get_order_key() ),
			'Baseline: an old guest order needs the email address.'
		);

		Users::should_user_verify_order_email( $order->get_id(), $order->get_billing_email(), 'order-pay' );

		$this->assertTrue(
			$this->sut->current_user_can_view_order( $order, $order->get_order_key() ),
			'Verifying the email on the order-pay page stands in for verification here too.'
		);
	}

	/**
	 * @testdox woocommerce_order_email_verification_grace_period can remove the grace period.
	 */
	public function test_grace_period_filter(): void {
		$order = $this->create_order();
		add_filter(
			'woocommerce_order_email_verification_grace_period',
			static function () {
				return -1;
			}
		);

		$this->assertFalse( $this->sut->current_user_can_view_order( $order, $order->get_order_key() ) );
	}

	/**
	 * @testdox The session billing email no longer unlocks a guest order.
	 */
	public function test_session_email_does_not_unlock_guest_order(): void {
		$order = $this->create_old_order();
		WC()->session->set( 'customer', array( 'email' => $order->get_billing_email() ) );

		$this->assertFalse( $this->sut->current_user_can_view_order( $order, $order->get_order_key() ) );
	}

	/**
	 * @testdox woocommerce_order_email_verification_required can remove the email step for guest orders.
	 */
	public function test_email_verification_required_filter(): void {
		$order = $this->create_old_order();
		add_filter( 'woocommerce_order_email_verification_required', '__return_false' );

		$this->assertTrue( $this->sut->current_user_can_view_order( $order, $order->get_order_key() ) );
	}

	/**
	 * @testdox Only the billing email address unlocks the order, in any letter case.
	 */
	public function test_email_unlocks_order(): void {
		$order = $this->create_order();

		$this->assertTrue( $this->sut->email_unlocks_order( $order, strtoupper( $order->get_billing_email() ) ) );
		$this->assertFalse( $this->sut->email_unlocks_order( $order, 'someone-else@example.com' ) );
		$this->assertFalse( $this->sut->email_unlocks_order( $order, '' ) );
	}

	/**
	 * Create an order whose personal data has been removed.
	 *
	 * @param int $age Seconds since the order was placed.
	 * @return WC_Order
	 */
	private function create_anonymized_order( int $age = HOUR_IN_SECONDS ): WC_Order {
		$order = $this->create_order();
		$order->set_date_created( time() - $age );
		$order->save();
		WC_Privacy_Erasers::remove_order_personal_data( $order );

		return wc_get_order( $order->get_id() );
	}

	/**
	 * @testdox None of the rules that skip the email step show an anonymized order to a guest.
	 */
	public function test_guest_cannot_view_anonymized_order(): void {
		$new_order = $this->create_anonymized_order( 0 );
		$this->assertTrue( $this->sut->is_within_grace_period( $new_order ), 'Baseline: the order is within the grace period.' );
		$this->assertFalse( $this->sut->current_user_can_view_order( $new_order, $new_order->get_order_key() ), 'The grace period must not show the order.' );

		$order = $this->create_anonymized_order();
		$key   = $order->get_order_key();
		WC()->session->set( 'store_api_draft_order', $order->get_id() );
		$this->assertFalse( $this->sut->current_user_can_view_order( $order, $key ), 'The session draft must not show the order.' );

		add_filter( 'woocommerce_order_email_verification_required', '__return_false' );
		$this->assertFalse( $this->sut->current_user_can_view_order( $order, $key ), 'Turning off the email step must not show the order.' );

		$order->set_billing_email( '' );
		$order->save();
		$this->assertFalse( $this->sut->current_user_can_view_order( $order, $key ), 'A missing billing email must not show the order.' );
	}

	/**
	 * @testdox An anonymized order that was linked to an account does not show to that account.
	 */
	public function test_linked_customer_cannot_view_anonymized_order(): void {
		$customer = WC_Helper_Customer::create_customer();
		$order    = $this->create_anonymized_order();
		$order->set_customer_id( $customer->get_id() );
		$order->save();
		wp_set_current_user( $customer->get_id() );

		$this->assertFalse( $this->sut->current_user_can_view_order( $order, $order->get_order_key() ) );
	}

	/**
	 * @testdox The placeholder email does not unlock an anonymized order, and the visitor is still asked for an email.
	 */
	public function test_placeholder_email_does_not_unlock_anonymized_order(): void {
		$order = $this->create_anonymized_order();

		$this->assertNotSame( '', $order->get_billing_email(), 'Baseline: an anonymized order has a placeholder email.' );
		$this->assertFalse( $this->sut->email_unlocks_order( $order, $order->get_billing_email() ) );
		$this->assertTrue( $this->sut->guest_can_unlock_order( $order, $order->get_order_key() ), 'The email form must show as it does for any other guest order.' );
	}

	/**
	 * @testdox A user who can read private orders sees an anonymized order, but still needs the order key.
	 */
	public function test_store_staff_can_view_anonymized_order(): void {
		$order = $this->create_anonymized_order();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );

		$this->assertTrue( $this->sut->current_user_can_view_order( $order, $order->get_order_key() ) );
		$this->assertFalse( $this->sut->current_user_can_view_order( $order, 'wrong' ) );
	}

	/**
	 * @testdox OrderUtil exposes the same rules.
	 */
	public function test_order_util_uses_the_same_rules(): void {
		$order = $this->create_old_order();
		$key   = $order->get_order_key();

		$this->assertFalse( OrderUtil::current_user_can_view_order( $order, $key ) );
		$this->assertTrue( OrderUtil::guest_can_unlock_order( $order, $key ) );
	}
}
