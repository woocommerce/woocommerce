<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Customers;

use Automattic\WooCommerce\Internal\CustomerEmailVerification\EmailVerificationService;
use Automattic\WooCommerce\Internal\Customers\NewAccounts;
use Automattic\WooCommerce\Utilities\OrderUtil;
use WC_Helper_Customer;
use WC_Unit_Test_Case;

/**
 * Tests for the NewAccounts class.
 */
class NewAccountsTest extends WC_Unit_Test_Case {

	/**
	 * The System Under Test.
	 *
	 * @var NewAccounts
	 */
	private $sut;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();

		wp_set_current_user( 0 );

		$this->sut = wc_get_container()->get( NewAccounts::class );
	}

	/**
	 * @testdox An order that created a new account counts as one in any session, until someone logs in to the account.
	 */
	public function test_is_new_account_order_in_any_session(): void {
		$customer_id = $this->sut->create_account( 'logged-out-access@example.com' );
		$order       = wc_create_order( array( 'customer_id' => $customer_id ) );
		$this->sut->link_order_to_account( $order, $customer_id );
		$order->save();
		$order = wc_get_order( $order->get_id() );

		$this->assertTrue( $this->sut->is_new_account_order( $order ), 'Another session should recognise the order.' );
		$this->assertTrue( current_user_can( 'pay_for_order', $order->get_id() ), 'Another session should be able to pay like a guest.' );

		wc_get_container()->get( EmailVerificationService::class )->mark_verified( $customer_id, 'logged-out-access@example.com' );

		$this->assertFalse( $this->sut->is_new_account_order( $order ), 'The account is no longer new, so its orders need a login.' );
		$this->assertFalse( current_user_can( 'pay_for_order', $order->get_id() ), 'Once the account is no longer new, the shopper must log in to pay.' );

		wc_get_container()->get( EmailVerificationService::class )->clear_verification( $customer_id );

		$this->assertFalse( $this->sut->is_new_account_order( $order ), 'Clearing the verification later should not reopen the order.' );
	}

	/**
	 * @testdox A logged out shopper can resume a guest order or a new account's order, but not the order of an account someone has logged in to.
	 */
	public function test_can_resume_order(): void {
		$customer_id = $this->sut->create_account( 'resume-order@example.com' );
		$order       = wc_create_order( array( 'customer_id' => $customer_id ) );
		$this->sut->link_order_to_account( $order, $customer_id );
		$order->save();
		$order = wc_get_order( $order->get_id() );

		$this->assertTrue( $this->sut->can_resume_order( wc_create_order() ), 'A guest order can be resumed.' );
		$this->assertTrue( $this->sut->can_resume_order( $order ), 'The new account\'s order can be resumed.' );

		do_action( 'set_auth_cookie', '', 0, 0, $customer_id, 'auth', '' ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment

		$this->assertFalse( $this->sut->can_resume_order( $order ), 'Someone has logged in to the account, so a logged out shopper must not take its order.' );

		wp_set_current_user( $customer_id );
		$this->assertTrue( $this->sut->can_resume_order( $order ), 'A logged in shopper can resume their own order.' );
	}

	/**
	 * @testdox Guest orders and orders of other new accounts do not count, including an order moved to another customer.
	 */
	public function test_is_new_account_order_only_for_linked_orders(): void {
		$older_customer = WC_Helper_Customer::create_customer( 'older', 'password', 'older-new@example.com' );
		$older_order    = wc_create_order( array( 'customer_id' => $older_customer->get_id() ) );

		$customer_id = $this->sut->create_account( 'moved-order@example.com' );
		$moved_order = wc_create_order( array( 'customer_id' => $customer_id ) );
		$this->sut->link_order_to_account( $moved_order, $customer_id );
		$moved_order->set_customer_id( $older_customer->get_id() );
		$moved_order->save();

		$this->assertFalse( $this->sut->is_new_account_order( wc_create_order() ), 'A guest order has no account.' );
		$this->assertFalse( $this->sut->is_new_account_order( $older_order ), 'An order without the link needs a login.' );
		$this->assertFalse( $this->sut->is_new_account_order( wc_get_order( $moved_order->get_id() ) ), 'The link only applies to the account the order created.' );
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
		$renewal->update_meta_data( '_wc_new_account_link', $order->get_meta( '_wc_new_account_link' ) );
		$renewal->save();

		$this->assertTrue( $this->sut->is_new_account_order( wc_get_order( $order->get_id() ) ), 'A new order linked before its first save should count.' );
		$this->assertFalse( $this->sut->is_new_account_order( wc_get_order( $renewal->get_id() ) ), 'A copied link should not count.' );
	}

	/**
	 * @testdox link_order_to_account() only links an order that belongs to the given account.
	 */
	public function test_link_order_to_account_requires_matching_customer(): void {
		$customer_id = $this->sut->create_account( 'mark-mismatch@example.com' );
		$guest_order = wc_create_order();

		$this->sut->link_order_to_account( $guest_order, $customer_id );
		$this->sut->link_order_to_account( $guest_order, 0 );

		$this->assertSame( '', $guest_order->get_meta( '_wc_new_account_link' ) );
	}

	/**
	 * Capabilities a logged out shopper has for a guest order, and so for a new account's order.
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
	 * @testdox A logged out shopper can $capability for the order that created a new account, but not for other customer orders.
	 * @dataProvider provider_guest_order_capabilities
	 *
	 * @param string $capability Capability to check.
	 */
	public function test_guest_order_capability_for_new_account_order( string $capability ): void {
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
		$this->assertFalse( current_user_can( $capability, $new_order->get_id() ), 'Once the account is no longer new, the shopper must log in.' );
	}

	/**
	 * @testdox A password change ends the order link, so the order needs a login even when the email is unverified.
	 */
	public function test_password_change_ends_the_order_link(): void {
		$customer_id = $this->sut->create_account( 'password-change-order@example.com' );
		$order       = wc_create_order( array( 'customer_id' => $customer_id ) );
		$this->sut->link_order_to_account( $order, $customer_id );
		$order->save();
		$order = wc_get_order( $order->get_id() );

		$this->assertTrue( $this->sut->is_new_account_order( $order ), 'The linked order should be recognised before the change.' );

		wp_set_password( 'admin-chosen-Password-123', $customer_id );

		$this->assertFalse( $this->sut->is_new_account_order( $order ), 'The link must not apply to an account that has a new password.' );
		$this->assertFalse( current_user_can( 'pay_for_order', $order->get_id() ), 'A logged out shopper must log in to pay.' );
		$this->assertFalse( OrderUtil::guest_can_unlock_order( $order, $order->get_order_key() ), 'A logged out shopper must log in to open the order.' );
	}
}
