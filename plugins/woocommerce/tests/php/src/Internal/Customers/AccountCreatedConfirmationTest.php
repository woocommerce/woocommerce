<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Customers;

use Automattic\WooCommerce\Internal\Customers\AccountCreatedConfirmation;
use Automattic\WooCommerce\Internal\Customers\NewAccountEmailWarning;
use Automattic\WooCommerce\Internal\Customers\UnverifiedAccounts;
use WC_Unit_Test_Case;

/**
 * Tests for the AccountCreatedConfirmation class.
 */
class AccountCreatedConfirmationTest extends WC_Unit_Test_Case {

	/**
	 * The System Under Test.
	 *
	 * @var AccountCreatedConfirmation
	 */
	private $sut;

	/**
	 * The New account email, so its enabled state can be set and restored.
	 *
	 * @var \WC_Email
	 */
	private $email;

	/**
	 * The email's enabled state before the test.
	 *
	 * @var string
	 */
	private $original_enabled;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();
		// The session object is shared across tests, and registration tests leave the email in it.
		WC()->session->set( 'account_created_email', null );
		$this->sut = new AccountCreatedConfirmation();
		$this->sut->init( wc_get_container()->get( UnverifiedAccounts::class ), new NewAccountEmailWarning() );
		$this->email            = WC()->mailer()->get_emails()['WC_Email_Customer_New_Account'];
		$this->original_enabled = $this->email->enabled;
		$this->email->enabled   = 'yes';
	}

	/**
	 * Tear down test fixtures.
	 */
	public function tearDown(): void {
		$this->email->enabled = $this->original_enabled;
		parent::tearDown();
	}

	/**
	 * @testdox The confirmation names the inbox and links to the page for requesting a new link.
	 */
	public function test_render_names_inbox_and_links_to_new_link_page(): void {
		$html = $this->sut->render( 'shopper@example.test' );

		$this->assertStringContainsString( 'Your account has been created.', $html );
		$this->assertStringContainsString( 'Check <strong>shopper@example.test</strong> for a link to set your password.', $html );
		$this->assertStringContainsString( '<a href="' . esc_url( wc_lostpassword_url() ) . '">Get a new link</a>', $html );
	}

	/**
	 * @testdox With the New account email off, the confirmation does not send the shopper to their inbox.
	 */
	public function test_render_without_new_account_email_links_to_lost_password(): void {
		$this->email->enabled = 'no';

		$html = $this->sut->render( 'shopper@example.test' );

		$this->assertStringNotContainsString( 'Check', $html, 'No email is sent, so the shopper should not wait for one.' );
		$this->assertStringContainsString( '<a href="' . esc_url( wc_lostpassword_url() ) . '">get a link to set your password</a>', $html );
	}

	/**
	 * @testdox The email address is escaped.
	 */
	public function test_render_escapes_email(): void {
		$this->assertStringNotContainsString( '<script>', $this->sut->render( '<script>@example.test' ) );
	}

	/**
	 * @testdox The order received page shows the confirmation only for an order whose new account is unverified.
	 */
	public function test_order_received_shows_confirmation_only_for_unverified_account(): void {
		wp_set_current_user( 0 );
		$unverified_accounts = wc_get_container()->get( UnverifiedAccounts::class );
		$customer_id         = $unverified_accounts->create_account( 'order-received-new@example.test' );
		$new_order           = wc_create_order( array( 'customer_id' => $customer_id ) );
		$new_order->set_billing_email( 'order-received-new@example.test' );
		$unverified_accounts->link_order_to_account( $new_order, $customer_id );
		$new_order->save();
		$guest_order = wc_create_order();

		$this->assertStringContainsString( '<strong>order-received-new@example.test</strong>', $this->capture_order_received( $new_order->get_id() ) );
		$this->assertSame( '', $this->capture_order_received( $guest_order->get_id() ), 'A guest order has no new account.' );

		do_action( 'set_auth_cookie', '', 0, 0, $customer_id, 'auth', '' ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
		$this->assertSame( '', $this->capture_order_received( $new_order->get_id() ), 'Once the account is verified, there is nothing left to set up.' );
	}

	/**
	 * @testdox Nothing is shown above the My Account forms unless the shopper just registered.
	 */
	public function test_output_after_registration_only_after_registering(): void {
		ob_start();
		$this->sut->output_after_registration();
		$this->assertSame( '', ob_get_clean(), 'Nothing should show before registering.' );

		$this->sut->show_after_registration( 'new@example.test' );
		ob_start();
		$this->sut->output_after_registration();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'wc-block-order-confirmation-create-account', $html, 'The box should use the order confirmation styles.' );
		$this->assertStringContainsString( '<strong>new@example.test</strong>', $html );
	}

	/**
	 * @testdox Nothing is shown above the My Account forms once the new account's password is set.
	 */
	public function test_output_after_registration_skips_account_with_password(): void {
		$customer_id = wc_create_new_customer( 'password-set@example.test' );
		$this->sut->show_after_registration( 'password-set@example.test' );
		update_user_option( $customer_id, 'default_password_nag', false, true );

		ob_start();
		$this->sut->output_after_registration();

		$this->assertSame( '', ob_get_clean(), 'The shopper set the password from the email, so there is nothing left to do.' );
	}

	/**
	 * @testdox The notice matches the confirmation, including when the New account email is off.
	 */
	public function test_get_notice_follows_new_account_email_setting(): void {
		$this->assertStringContainsString( 'Your account has been created. Check <strong>shopper@example.test</strong>', $this->sut->get_notice( 'shopper@example.test' ) );

		$this->email->enabled = 'no';
		$notice               = $this->sut->get_notice( 'shopper@example.test' );

		$this->assertStringNotContainsString( 'Check', $notice, 'No email is sent, so the shopper should not wait for one.' );
		$this->assertStringContainsString( 'get a link to set your password', $notice );
	}

	/**
	 * @testdox The download notice explains how to set a password, only for an order whose new account is unverified.
	 */
	public function test_get_download_notice_only_for_unverified_account(): void {
		wp_set_current_user( 0 );
		$unverified_accounts = wc_get_container()->get( UnverifiedAccounts::class );
		$customer_id         = $unverified_accounts->create_account( 'download-new@example.test' );
		$new_order           = wc_create_order( array( 'customer_id' => $customer_id ) );
		$unverified_accounts->link_order_to_account( $new_order, $customer_id );
		$new_order->save();
		$new_link = '<a href="' . esc_url( wc_lostpassword_url() ) . '">';

		$this->assertSame(
			'To download your files, set your password first. We emailed you a link when you created your account. Didn’t receive it? ' . $new_link . 'Get a new link</a>',
			$this->sut->get_download_notice( $new_order )
		);
		$this->assertSame( '', $this->sut->get_download_notice( wc_create_order() ), 'A guest order has no new account.' );

		$this->email->enabled = 'no';
		$this->assertSame( 'To download your files, ' . $new_link . 'get a link to set your password</a>.', $this->sut->get_download_notice( $new_order ), 'No email is sent, so the shopper should not wait for one.' );
	}

	/**
	 * Capture the confirmation output for the order received page.
	 *
	 * @param int $order_id Order ID.
	 * @return string
	 */
	private function capture_order_received( int $order_id ): string {
		ob_start();
		$this->sut->output_on_order_received( $order_id );
		return (string) ob_get_clean();
	}
}
