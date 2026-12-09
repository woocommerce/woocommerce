<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Customers;

use Automattic\WooCommerce\Internal\CustomerEmailVerification\EmailVerificationService;
use Automattic\WooCommerce\Internal\CustomerEmailVerification\VerificationEventListener;
use Automattic\WooCommerce\Internal\Customers\UnverifiedAccounts;
use Automattic\WooCommerce\Utilities\OrderUtil;
use WC_Helper_Customer;
use WC_Unit_Test_Case;

/**
 * Tests for the UnverifiedAccounts class.
 */
class UnverifiedAccountsTest extends WC_Unit_Test_Case {

	/**
	 * The System Under Test.
	 *
	 * @var UnverifiedAccounts
	 */
	private $sut;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();

		wp_set_current_user( 0 );

		$this->sut = wc_get_container()->get( UnverifiedAccounts::class );
	}

	/**
	 * @testdox An order that created an unverified account counts as one in any session, until the account is verified.
	 */
	public function test_is_unverified_account_order_in_any_session(): void {
		$customer_id = $this->sut->create_account( 'logged-out-access@example.com' );
		$order       = wc_create_order( array( 'customer_id' => $customer_id ) );
		$this->sut->link_order_to_account( $order, $customer_id );
		$order->save();
		$order = wc_get_order( $order->get_id() );

		$this->assertTrue( $this->sut->is_unverified_account_order( $order ), 'Another session should recognise the order.' );
		$this->assertTrue( current_user_can( 'pay_for_order', $order->get_id() ), 'Another session should be able to pay like a guest.' );

		wc_get_container()->get( EmailVerificationService::class )->mark_verified( $customer_id, 'logged-out-access@example.com' );

		$this->assertFalse( $this->sut->is_unverified_account_order( $order ), 'A verified account has a password, so its orders need a login.' );
		$this->assertFalse( current_user_can( 'pay_for_order', $order->get_id() ), 'Once verified, the shopper must log in to pay.' );

		wc_get_container()->get( EmailVerificationService::class )->clear_verification( $customer_id );

		$this->assertFalse( $this->sut->is_unverified_account_order( $order ), 'Clearing the verification later should not reopen the order.' );
	}

	/**
	 * @testdox Guest orders and orders of other unverified accounts do not count, including an order moved to another customer.
	 */
	public function test_is_unverified_account_order_only_for_linked_orders(): void {
		$older_customer = WC_Helper_Customer::create_customer( 'older', 'password', 'older-unverified@example.com' );
		$older_order    = wc_create_order( array( 'customer_id' => $older_customer->get_id() ) );

		$customer_id = $this->sut->create_account( 'moved-order@example.com' );
		$moved_order = wc_create_order( array( 'customer_id' => $customer_id ) );
		$this->sut->link_order_to_account( $moved_order, $customer_id );
		$moved_order->set_customer_id( $older_customer->get_id() );
		$moved_order->save();

		$this->assertFalse( $this->sut->is_unverified_account_order( wc_create_order() ), 'A guest order has no account.' );
		$this->assertFalse( $this->sut->is_unverified_account_order( $older_order ), 'An order without the link needs a login.' );
		$this->assertFalse( $this->sut->is_unverified_account_order( wc_get_order( $moved_order->get_id() ) ), 'The link only applies to the account the order created.' );
	}

	/**
	 * @testdox A copy of the link on another order of the same account, such as a subscription renewal, does not count.
	 */
	public function test_copied_link_does_not_count_on_another_order(): void {
		$customer_id = $this->sut->create_account( 'copied-link@example.com' );
		$order       = new \WC_Order();
		$order->set_customer_id( $customer_id );
		$this->sut->link_order_to_account( $order, $customer_id );
		$order->save();

		$renewal = wc_create_order( array( 'customer_id' => $customer_id ) );
		$renewal->update_meta_data( '_wc_unverified_account_link', $order->get_meta( '_wc_unverified_account_link' ) );
		$renewal->save();

		$this->assertTrue( $this->sut->is_unverified_account_order( wc_get_order( $order->get_id() ) ), 'A new order linked before its first save should count.' );
		$this->assertFalse( $this->sut->is_unverified_account_order( wc_get_order( $renewal->get_id() ) ), 'A copied link should not count.' );
	}

	/**
	 * @testdox link_order_to_account() only links an order that belongs to the given account.
	 */
	public function test_link_order_to_account_requires_matching_customer(): void {
		$customer_id = $this->sut->create_account( 'mark-mismatch@example.com' );
		$guest_order = wc_create_order();

		$this->sut->link_order_to_account( $guest_order, $customer_id );
		$this->sut->link_order_to_account( $guest_order, 0 );

		$this->assertSame( '', $guest_order->get_meta( '_wc_unverified_account_link' ) );
	}

	/**
	 * @testdox The REST API returns the order's other meta, but not the order link.
	 */
	public function test_rest_order_response_leaves_out_the_order_link(): void {
		$this->create_rest_server_with_routes( array( array( new \WC_REST_Orders_Controller(), 'register_routes' ) ) );

		$customer_id = $this->sut->create_account( 'rest-meta@example.com' );
		$order       = wc_create_order( array( 'customer_id' => $customer_id ) );
		$this->sut->link_order_to_account( $order, $customer_id );
		$order->update_meta_data( 'gift_note', 'Happy birthday' );
		$order->save();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$response = rest_do_request( new \WP_REST_Request( 'GET', '/wc/v3/orders/' . $order->get_id() ) );
		$keys     = wp_list_pluck( $response->get_data()['meta_data'], 'key' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertContains( 'gift_note', $keys );
		$this->assertNotContains( '_wc_unverified_account_link', $keys );
	}

	/**
	 * Capabilities a logged out shopper has for a guest order, and so for an unverified new account's order.
	 *
	 * @return array<string, array{string}>
	 */
	public function provider_guest_order_capabilities(): array {
		return array(
			'pay'    => array( 'pay_for_order' ),
			'cancel' => array( 'cancel_order' ),
		);
	}

	/**
	 * @testdox A logged out shopper can $capability for the order that created an unverified account, but not for other customer orders.
	 * @dataProvider provider_guest_order_capabilities
	 *
	 * @param string $capability Capability to check.
	 */
	public function test_guest_order_capability_for_unverified_account_order( string $capability ): void {
		$customer_id = $this->sut->create_account( "{$capability}@example.com" );
		$other_id    = WC_Helper_Customer::create_customer( "{$capability}other", 'password', "{$capability}other@example.com" )->get_id();
		$new_order   = wc_create_order( array( 'customer_id' => $customer_id ) );
		$other_order = wc_create_order( array( 'customer_id' => $other_id ) );
		$this->sut->link_order_to_account( $new_order, $customer_id );
		$new_order->save();

		$this->assertTrue( current_user_can( $capability, $new_order->get_id() ), 'The new account order should be allowed while logged out.' );
		$this->assertFalse( current_user_can( $capability, $other_order->get_id() ), 'Another customer order should still need a login.' );

		wp_set_current_user( $other_id );
		$this->assertFalse( current_user_can( $capability, $new_order->get_id() ), 'A different logged in customer should not get access.' );

		wp_set_current_user( 0 );
		wc_get_container()->get( EmailVerificationService::class )->mark_verified( $customer_id, "{$capability}@example.com" );
		$this->assertFalse( current_user_can( $capability, $new_order->get_id() ), 'Once verified, the shopper must log in.' );
	}

	/**
	 * @testdox Setting a password from the new account email verifies the account and links the shopper's past guest orders.
	 */
	public function test_password_set_from_new_account_email_verifies_account(): void {
		add_filter( 'pre_wp_mail', '__return_true' );
		// Send the new account email in this request, so its key exists before the assertions.
		add_filter( 'woocommerce_defer_transactional_emails', '__return_false' );
		$this->enable_transactional_emails();
		$emails = WC()->mailer()->get_emails();
		wc_get_container()->get( VerificationEventListener::class );
		$guest_order = wc_create_order();
		$guest_order->set_billing_email( 'set-password@example.com' );
		$guest_order->save();

		$customer_id = $this->sut->create_account( 'set-password@example.com' );

		$this->assertIsInt( $customer_id, 'An account should be created.' );
		parse_str( (string) wp_parse_url( (string) $emails['WC_Email_Customer_New_Account']->set_password_url, PHP_URL_QUERY ), $query );
		$user = check_password_reset_key( (string) ( $query['key'] ?? '' ), get_user_by( 'id', $customer_id )->user_login );
		$this->assertInstanceOf( \WP_User::class, $user, 'The new account email should carry a valid set-password key.' );
		$verification = wc_get_container()->get( EmailVerificationService::class );
		$this->assertFalse( $verification->is_verified( $customer_id ), 'The account should stay unverified until the password is set.' );

		reset_password( $user, 'chosen-Password-123' );

		$this->assertTrue( $verification->is_verified( $customer_id ), 'Setting the password from the emailed link should verify the account.' );
		$this->assertSame( $customer_id, wc_get_order( $guest_order->get_id() )->get_customer_id(), 'The guest order should be linked to the verified account.' );
	}

	/**
	 * @testdox A password change ends the order link, so the order needs a login even when the email is unverified.
	 */
	public function test_password_change_ends_the_order_link(): void {
		$customer_id = $this->sut->create_account( 'verified-order@example.com' );
		$order       = wc_create_order( array( 'customer_id' => $customer_id ) );
		$this->sut->link_order_to_account( $order, $customer_id );
		$order->save();
		$order = wc_get_order( $order->get_id() );

		$this->assertTrue( $this->sut->is_unverified_account_order( $order ), 'The linked order should be recognised before the change.' );

		wp_set_password( 'admin-chosen-Password-123', $customer_id );

		$this->assertFalse( $this->sut->is_unverified_account_order( $order ), 'The link must not apply to an account that has a new password.' );
		$this->assertFalse( current_user_can( 'pay_for_order', $order->get_id() ), 'A logged out shopper must log in to pay.' );
		$this->assertFalse( OrderUtil::guest_can_unlock_order( $order, $order->get_order_key() ), 'A logged out shopper must log in to open the order.' );
	}
}
