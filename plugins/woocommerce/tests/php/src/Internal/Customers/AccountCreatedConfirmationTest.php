<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Customers;

use Automattic\WooCommerce\Internal\Customers\AccountCreatedConfirmation;
use Automattic\WooCommerce\Internal\Customers\NewAccountEmailChange;
use Automattic\WooCommerce\Internal\Customers\NewAccountEmailWarning;
use Automattic\WooCommerce\Internal\Customers\NewAccounts;
use Automattic\WooCommerce\Internal\Customers\NewAccountSession;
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
		// The session object is shared across tests, and registration and checkout tests leave values in it.
		WC()->session->set( 'account_created_email', null );
		WC()->session->set( 'new_account', null );
		$this->sut = new AccountCreatedConfirmation();
		$this->sut->init( wc_get_container()->get( NewAccounts::class ), new NewAccountEmailWarning(), wc_get_container()->get( NewAccountSession::class ), wc_get_container()->get( NewAccountEmailChange::class ) );
		$this->email            = WC()->mailer()->get_emails()['WC_Email_Customer_New_Account'];
		$this->original_enabled = $this->email->enabled;
		$this->email->enabled   = 'yes';
	}

	/**
	 * Tear down test fixtures.
	 */
	public function tearDown(): void {
		$this->email->enabled = $this->original_enabled;
		WC()->session->set( 'new_account', null );
		parent::tearDown();
	}

	/**
	 * @testdox The confirmation sends the shopper to their inbox and links to the page for requesting a new link.
	 */
	public function test_render_points_to_inbox_and_links_to_new_link_page(): void {
		$html = $this->sut->render();

		$this->assertStringContainsString( 'Your account has been created.', $html );
		$this->assertStringContainsString( 'Check your email for a link to set your password.', $html );
		$this->assertStringContainsString( '<a href="' . esc_url( wc_lostpassword_url() ) . '">Get a new link</a>', $html );
	}

	/**
	 * @testdox With the New account email off, the confirmation does not send the shopper to their inbox.
	 */
	public function test_render_without_new_account_email_links_to_lost_password(): void {
		$this->email->enabled = 'no';

		$html = $this->sut->render();

		$this->assertStringNotContainsString( 'Check', $html, 'No email is sent, so the shopper should not wait for one.' );
		$this->assertStringContainsString( '<a href="' . esc_url( wc_lostpassword_url() ) . '">get a link to set your password</a>', $html );
	}

	/**
	 * @testdox The order received page shows the confirmation only for an order whose account is still new.
	 */
	public function test_order_received_shows_confirmation_only_for_new_account(): void {
		wp_set_current_user( 0 );
		$new_accounts = wc_get_container()->get( NewAccounts::class );
		$customer_id  = $new_accounts->create_account( 'order-received-new@example.test' );
		$new_order    = wc_create_order( array( 'customer_id' => $customer_id ) );
		$new_order->set_billing_email( 'order-received-new@example.test' );
		$new_accounts->link_order_to_account( $new_order, $customer_id );
		$new_order->save();
		$guest_order = wc_create_order();

		$html = $this->capture_order_received( $new_order->get_id() );
		$this->assertStringContainsString( 'Check your email for a link to set your password.', $html );
		$this->assertStringNotContainsString( 'order-received-new@example.test', $html, 'The message should not show the email address.' );
		$this->assertSame( '', $this->capture_order_received( $guest_order->get_id() ), 'A guest order has no new account.' );

		do_action( 'set_auth_cookie', '', 0, 0, $customer_id, 'auth', '' ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
		$this->assertSame( '', $this->capture_order_received( $new_order->get_id() ), 'Once the account is verified, there is nothing left to set up.' );
	}

	/**
	 * @testdox Nothing is shown above the My Account forms unless the shopper just registered or this browser has a new account.
	 */
	public function test_output_on_login_form_only_after_registering(): void {
		ob_start();
		$this->sut->output_on_login_form();
		$this->assertSame( '', ob_get_clean(), 'Nothing should show before registering.' );

		$this->sut->show_after_registration( 'new@example.test' );
		ob_start();
		$this->sut->output_on_login_form();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'wc-block-order-confirmation-create-account', $html, 'The box should use the order confirmation styles.' );
		$this->assertStringContainsString( 'Check your email for a link to set your password.', $html );
	}

	/**
	 * @testdox The My Account login form shows the confirmation while this browser has a new account from checkout.
	 */
	public function test_output_on_login_form_while_browser_has_new_account(): void {
		wp_set_current_user( 0 );
		$customer_id = wc_get_container()->get( NewAccountSession::class )->create_or_reuse_account( 'login-form-new@example.test' );

		ob_start();
		$this->sut->output_on_login_form();
		$this->assertStringContainsString( 'We sent a link to set your password to <strong>login-form-new@example.test</strong>', (string) ob_get_clean(), 'The shopper should know where the link went.' );

		do_action( 'set_auth_cookie', '', 0, 0, $customer_id, 'auth', '' ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
		ob_start();
		$this->sut->output_on_login_form();
		$this->assertSame( '', ob_get_clean(), 'Once someone logs in to the account, there is nothing left to set up.' );
	}

	/**
	 * @testdox Nothing is shown above the My Account forms once the new account's password is set.
	 */
	public function test_output_on_login_form_skips_account_with_password(): void {
		$customer_id = wc_create_new_customer( 'password-set@example.test' );
		$this->sut->show_after_registration( 'password-set@example.test' );
		update_user_option( $customer_id, 'default_password_nag', false, true );

		ob_start();
		$this->sut->output_on_login_form();

		$this->assertSame( '', ob_get_clean(), 'The shopper set the password from the email, so there is nothing left to do.' );
	}

	/**
	 * @testdox The notice matches the confirmation, including when the New account email is off.
	 */
	public function test_get_notice_follows_new_account_email_setting(): void {
		$this->assertStringContainsString( 'Your account has been created. Check your email for a link to set your password.', $this->sut->get_notice() );

		$this->email->enabled = 'no';
		$notice               = $this->sut->get_notice();

		$this->assertStringNotContainsString( 'Check', $notice, 'No email is sent, so the shopper should not wait for one.' );
		$this->assertStringContainsString( 'get a link to set your password', $notice );
	}

	/**
	 * @testdox The download notice explains how to set a password, only for an order whose account is still new.
	 */
	public function test_get_download_notice_only_for_new_account(): void {
		wp_set_current_user( 0 );
		$new_accounts = wc_get_container()->get( NewAccounts::class );
		$customer_id  = $new_accounts->create_account( 'download-new@example.test' );
		$new_order    = wc_create_order( array( 'customer_id' => $customer_id ) );
		$new_accounts->link_order_to_account( $new_order, $customer_id );
		$new_order->save();
		$new_link = '<a href="' . esc_url( wc_lostpassword_url() ) . '">';

		$this->assertSame(
			'You must be logged in to download files. Check your email for a link to set your password. Didn’t receive it? ' . $new_link . 'Get a new link</a>',
			$this->sut->get_download_notice( $new_order )
		);
		$this->assertSame( '', $this->sut->get_download_notice( wc_create_order() ), 'A guest order has no new account.' );

		$this->email->enabled = 'no';
		$this->assertSame( 'You must be logged in to download files. To log in, ' . $new_link . 'get a link to set your password</a>.', $this->sut->get_download_notice( $new_order ), 'No email is sent, so the shopper should not wait for one.' );
	}

	/**
	 * @testdox With the New account email filtered off, creating an account sends no email, and a filter can replace the login instructions.
	 */
	public function test_new_account_email_filtered_off_sends_nothing_and_instructions_can_be_replaced(): void {
		$sent       = array();
		$count_mail = function ( $result, $atts ) use ( &$sent ) {
			$sent[] = $atts['to'];
			return true;
		};
		add_filter( 'pre_wp_mail', $count_mail, 10, 2 );
		$new_accounts = wc_get_container()->get( NewAccounts::class );

		try {
			WC()->mailer()->customer_new_account( $new_accounts->create_account( 'email-on@example.test' ), array(), true );
			$this->assertSame( array( 'email-on@example.test' ), $sent, 'With the email on, the new account should get the email.' );

			$sent = array();
			add_filter( 'woocommerce_email_enabled_customer_new_account', '__return_false' );
			WC()->mailer()->customer_new_account( $new_accounts->create_account( 'email-off@example.test' ), array(), true );
			$default = $this->sut->get_notice();

			$replace = function () {
				return 'Log in with your WordPress.com account.';
			};
			add_filter( 'woocommerce_new_account_login_instructions', $replace );
			$replaced = $this->sut->get_notice();
		} finally {
			remove_filter( 'pre_wp_mail', $count_mail, 10 );
			remove_filter( 'woocommerce_email_enabled_customer_new_account', '__return_false' );
			remove_filter( 'woocommerce_new_account_login_instructions', $replace ?? '__return_null' );
		}

		$this->assertSame( array(), $sent, 'With the email filtered off, no email should be sent.' );
		$this->assertStringContainsString( 'get a link to set your password', $default, 'The default message should not send the shopper to their inbox.' );
		$this->assertSame( 'Your account has been created. Log in with your WordPress.com account.', $replaced );
	}

	/**
	 * @testdox A filter can replace the login instructions on the confirmation, the notice and the download message.
	 */
	public function test_filter_replaces_login_instructions(): void {
		$order  = $this->create_new_account_order( 'filtered@example.test' );
		$filter = function () {
			return 'Log in with your <a href="https://example.test/sso">WordPress.com account</a>.';
		};
		add_filter( 'woocommerce_new_account_login_instructions', $filter );

		$html     = $this->sut->render();
		$notice   = $this->sut->get_notice();
		$download = $this->sut->get_download_notice( $order );

		remove_filter( 'woocommerce_new_account_login_instructions', $filter );

		$this->assertStringContainsString( '<p class="wc-block-order-confirmation-create-account-success__detail">Log in with your <a href="https://example.test/sso">WordPress.com account</a>.</p>', $html );
		$this->assertStringNotContainsString( 'set your password', $html );
		$this->assertSame( 'Your account has been created. Log in with your <a href="https://example.test/sso">WordPress.com account</a>.', $notice );
		$this->assertSame( 'You must be logged in to download files. Log in with your <a href="https://example.test/sso">WordPress.com account</a>.', $download );
	}

	/**
	 * @testdox Returning false from the filter leaves only the first sentence of each message.
	 */
	public function test_filter_returning_false_hides_login_instructions(): void {
		$order = $this->create_new_account_order( 'hidden@example.test' );
		add_filter( 'woocommerce_new_account_login_instructions', '__return_false' );

		$html     = $this->sut->render();
		$notice   = $this->sut->get_notice();
		$download = $this->sut->get_download_notice( $order );

		remove_filter( 'woocommerce_new_account_login_instructions', '__return_false' );

		$this->assertStringNotContainsString( 'create-account-success__detail', $html, 'No empty paragraph should be printed.' );
		$this->assertSame( 'Your account has been created.', $notice );
		$this->assertSame( 'You must be logged in to download files.', $download );
	}

	/**
	 * @testdox A filtered value that is not a string keeps the default instructions, and filtered HTML is sanitized.
	 */
	public function test_filter_value_is_validated_and_sanitized(): void {
		add_filter( 'woocommerce_new_account_login_instructions', '__return_null' );
		$notice = $this->sut->get_notice();
		remove_filter( 'woocommerce_new_account_login_instructions', '__return_null' );

		$this->assertStringContainsString( 'Check your email for a link to set your password.', $notice );

		$filter = function () {
			return 'Safe <strong>text</strong><script>alert(1)</script>';
		};
		add_filter( 'woocommerce_new_account_login_instructions', $filter );
		$notice = $this->sut->get_notice();
		remove_filter( 'woocommerce_new_account_login_instructions', $filter );

		$this->assertStringContainsString( 'Safe <strong>text</strong>', $notice );
		$this->assertStringNotContainsString( '<script', $notice );
	}

	/**
	 * Create an order whose account is still new, for a logged out visitor.
	 *
	 * @param string $email Email address of the new account.
	 * @return \WC_Order
	 */
	private function create_new_account_order( string $email ): \WC_Order {
		wp_set_current_user( 0 );
		$new_accounts = wc_get_container()->get( NewAccounts::class );
		$customer_id  = $new_accounts->create_account( $email );
		$order        = wc_create_order( array( 'customer_id' => $customer_id ) );
		$new_accounts->link_order_to_account( $order, $customer_id );
		$order->save();

		return $order;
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
