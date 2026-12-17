<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Customers;

use Automattic\WooCommerce\Internal\CustomerEmailVerification\EmailVerificationService;
use Automattic\WooCommerce\Internal\Customers\NewAccountSession;
use Automattic\WooCommerce\Internal\Customers\NewAccounts;
use WC_Helper_Customer;
use WC_Unit_Test_Case;

/**
 * Tests for the NewAccountSession class.
 */
class NewAccountSessionTest extends WC_Unit_Test_Case {

	/**
	 * The System Under Test.
	 *
	 * @var NewAccountSession
	 */
	private $sut;

	/**
	 * Tracks new accounts.
	 *
	 * @var NewAccounts
	 */
	private $new_accounts;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();

		wp_set_current_user( 0 );
		WC()->session->set( 'new_account', null );

		$this->sut          = wc_get_container()->get( NewAccountSession::class );
		$this->new_accounts = wc_get_container()->get( NewAccounts::class );
	}

	/**
	 * Tear down test fixtures.
	 */
	public function tearDown(): void {
		try {
			// The session object is shared across tests and the base class does not reset its data.
			WC()->session->set( 'new_account', null );
			WC()->session->set( 'new_account_pay_link_order', null );
			$this->sut->reset_current_user_before_payment();
		} finally {
			parent::tearDown();
		}
	}

	/**
	 * @testdox Should create an account with a generated password, remember it in the session, and not log the shopper in.
	 */
	public function test_create_or_reuse_account_creates_account_without_logging_in(): void {
		$customer_id = $this->sut->create_or_reuse_account( 'new-shopper@example.com', array( 'first_name' => 'New' ) );

		$this->assertIsInt( $customer_id, 'An account should be created.' );
		$this->assertSame( 0, get_current_user_id(), 'The shopper should stay logged out.' );
		$this->assertSame( $customer_id, WC()->session->get( 'new_account' ), 'The session should remember the new account.' );
		$this->assertTrue( (bool) get_user_option( 'default_password_nag', $customer_id ), 'The account should have a generated password.' );
	}

	/**
	 * @testdox Should reuse the new account this session created when the email matches, ignoring case.
	 */
	public function test_create_or_reuse_account_reuses_the_new_account(): void {
		$customer_id = $this->sut->create_or_reuse_account( 'retry@example.com' );
		$created     = 0;
		$count_new   = function () use ( &$created ) {
			++$created;
		};
		add_action( 'woocommerce_created_customer', $count_new );

		$retry_id = $this->sut->create_or_reuse_account( 'Retry@Example.com' );

		$this->assertSame( $customer_id, $retry_id, 'The retry should reuse the account created earlier in the session.' );
		$this->assertSame( 0, $created, 'No second account should be created.' );
	}

	/**
	 * @testdox Should use a chosen username, and keep it when a retry reuses the account.
	 */
	public function test_create_or_reuse_account_uses_chosen_username(): void {
		$customer_id = $this->sut->create_or_reuse_account( 'chosen@example.com', array(), 'chosen-login' );

		$retry_id = $this->sut->create_or_reuse_account( 'chosen@example.com', array(), 'different-login' );

		$this->assertSame( 'chosen-login', get_userdata( $customer_id )->user_login, 'The account should use the chosen username.' );
		$this->assertSame( $customer_id, $retry_id, 'The retry should reuse the account.' );
		$this->assertSame( 'chosen-login', get_userdata( $retry_id )->user_login, 'A reused account keeps its username.' );
	}

	/**
	 * @testdox Should not reuse the new account for a different email address.
	 */
	public function test_create_or_reuse_account_does_not_reuse_account_for_other_email(): void {
		$customer_id = $this->sut->create_or_reuse_account( 'first@example.com' );

		$other_id = $this->sut->create_or_reuse_account( 'second@example.com' );

		$this->assertIsInt( $other_id );
		$this->assertNotSame( $customer_id, $other_id, 'A different email should get its own account.' );
	}

	/**
	 * @testdox Should ignore the new account once anyone is logged in, because the guest session moves to that user.
	 */
	public function test_logged_in_user_does_not_inherit_new_account(): void {
		$this->sut->create_or_reuse_account( 'inherit@example.com' );
		$other_id = WC_Helper_Customer::create_customer( 'inheritother', 'password', 'inheritother@example.com' )->get_id();

		wp_set_current_user( $other_id );

		$this->assertFalse( $this->sut->has_new_account(), 'A different logged in user should not inherit the new account.' );
	}

	/**
	 * @testdox Should ignore an account stored by another browser's session, such as one cloned from a shared checkout link.
	 */
	public function test_new_account_is_tied_to_the_browser_that_created_it(): void {
		$this->sut->create_or_reuse_account( 'cloned@example.com' );
		$original_customer_id = WC()->session->get_customer_id();

		try {
			$this->set_session_customer_id( 't_another_browser' );

			$this->assertFalse( $this->sut->has_new_account(), 'Another browser should not get the account.' );
			$this->assertWPError( $this->sut->create_or_reuse_account( 'cloned@example.com' ), 'Another browser should not reuse the account.' );
		} finally {
			$this->set_session_customer_id( (string) $original_customer_id );
		}
	}

	/**
	 * @testdox Should reuse the account in another session of the same browser, such as the separate cart of a product-page express button.
	 */
	public function test_new_account_is_reused_in_another_session_of_the_same_browser(): void {
		$customer_id = $this->sut->create_or_reuse_account( 'separate-cart@example.com' );

		// A separate session of the same browser has none of the first session's data.
		WC()->session->set( 'new_account', null );
		$this->assertFalse( $this->sut->has_new_account(), 'The separate session starts without the account.' );

		$this->assertSame( $customer_id, $this->sut->create_or_reuse_account( 'Separate-Cart@example.com' ), 'The retry should reuse the account.' );
		$this->assertTrue( $this->sut->has_new_account(), 'The separate session should now remember the account, so a card saved later goes to it.' );
	}

	/**
	 * @testdox Should not reuse the account from another session of the same browser once it has a new password, someone logged in, or the shopper opted out.
	 *
	 * @dataProvider provider_ends_browser_link
	 *
	 * @param string $how How the link ends.
	 */
	public function test_browser_link_ends( string $how ): void {
		$customer_id = $this->sut->create_or_reuse_account( "ends-{$how}@example.com" );

		if ( 'password' === $how ) {
			wp_set_password( 'chosen-Password-123', $customer_id );
		} elseif ( 'login' === $how ) {
			do_action( 'set_auth_cookie', '', 0, 0, $customer_id, 'auth', '' ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
		} else {
			$this->sut->forget_new_account();
		}
		WC()->session->set( 'new_account', null );

		$this->assertWPError( $this->sut->create_or_reuse_account( "ends-{$how}@example.com" ) );
	}

	/**
	 * Ways the browser link ends.
	 *
	 * @return array<string, array<string>>
	 */
	public function provider_ends_browser_link(): array {
		return array(
			'password change' => array( 'password' ),
			'login'           => array( 'login' ),
			'opt out'         => array( 'forget' ),
		);
	}

	/**
	 * Change the session's customer ID, as another browser would have.
	 *
	 * @param string $customer_id Customer ID.
	 */
	private function set_session_customer_id( string $customer_id ): void {
		$session = WC()->session;
		\Closure::bind(
			function () use ( $customer_id ) {
				$this->_customer_id = $customer_id;
			},
			$session,
			get_class( $session )
		)();
	}

	/**
	 * @testdox A card saved for the logged out shopper goes to the account created in this session, until the session forgets it.
	 */
	public function test_guest_payment_token_goes_to_the_new_account(): void {
		$customer_id = $this->sut->create_or_reuse_account( 'token-owner@example.com' );

		$token = $this->save_card_for_user( 0 );

		$this->assertSame( $customer_id, $token->get_user_id(), 'The card should belong to the new account.' );
		$this->assertTrue( $token->is_default(), 'The first card should be the default.' );
		$this->assertSame( $customer_id, \WC_Payment_Tokens::get( $token->get_id() )->get_user_id(), 'The owner should be saved.' );

		$this->sut->forget_new_account();

		$this->assertSame( 0, $this->save_card_for_user( 0 )->get_user_id(), 'After the shopper unticks "Create an account", a card should stay with the guest order.' );
	}

	/**
	 * @testdox A password change ends the session link, even when it does not verify the email.
	 */
	public function test_password_change_ends_the_session_link(): void {
		$customer_id = $this->sut->create_or_reuse_account( 'admin-set-password@example.com' );

		$this->assertTrue( $this->sut->has_new_account(), 'The session should have the account before the change.' );

		wp_set_password( 'admin-chosen-Password-123', $customer_id );

		$this->assertFalse( wc_get_container()->get( EmailVerificationService::class )->is_verified( $customer_id ), 'Setting the password directly should not verify the email.' );
		$this->assertFalse( $this->sut->has_new_account(), 'The session must not reuse an account that has a new password.' );
		$this->assertWPError( $this->sut->create_or_reuse_account( 'admin-set-password@example.com' ), 'A retry should find the existing account instead of reusing it.' );
		$this->assertSame( 0, $this->save_card_for_user( 0 )->get_user_id(), 'A card saved later should not go to the account.' );
	}

	/**
	 * @testdox Logging in to a new account, for example through a social login, ends both links even though the password and email are unchanged.
	 */
	public function test_login_ends_the_links(): void {
		$customer_id = $this->sut->create_or_reuse_account( 'social-login@example.com' );
		$order       = wc_create_order( array( 'customer_id' => $customer_id ) );
		$this->new_accounts->link_order_to_account( $order, $customer_id );
		$order->save();

		$this->assertTrue( $this->sut->has_new_account(), 'The session should have the account before the login.' );

		do_action( 'set_auth_cookie', '', 0, 0, $customer_id, 'auth', '' ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment

		$this->assertFalse( $this->sut->has_new_account(), 'The session must not reuse an account someone has logged in to.' );
		$this->assertFalse( $this->new_accounts->is_new_account_order( wc_get_order( $order->get_id() ) ), 'The link must not apply to an account someone has logged in to.' );
		$this->assertWPError( $this->sut->create_or_reuse_account( 'social-login@example.com' ), 'A retry should find the existing account instead of reusing it.' );
	}

	/**
	 * @testdox A plugin that logs the new customer in while the account is created ends its new state.
	 */
	public function test_login_during_account_creation_ends_new_state(): void {
		$log_in = static function ( $user_id ) {
			do_action( 'set_auth_cookie', '', 0, 0, $user_id, 'auth', '' ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
		};
		add_action( 'user_register', $log_in );

		$customer_id = $this->sut->create_or_reuse_account( 'auto-login@example.com' );

		$this->assertGreaterThan( 0, $customer_id );
		$this->assertFalse( $this->sut->has_new_account(), 'The session should not keep an account someone logged in to.' );
	}

	/**
	 * Save a card token for a user.
	 *
	 * @param int $user_id User ID.
	 * @return \WC_Payment_Token_CC
	 */
	private function save_card_for_user( int $user_id ): \WC_Payment_Token_CC {
		$token = new \WC_Payment_Token_CC();
		$token->set_token( 'tok_' . wp_generate_password( 8, false ) );
		$token->set_gateway_id( 'test_gateway' );
		$token->set_card_type( 'visa' );
		$token->set_last4( '3184' );
		$token->set_expiry_month( '12' );
		$token->set_expiry_year( '2030' );
		$token->set_user_id( $user_id );
		$token->save();

		return $token;
	}

	/**
	 * @testdox Should make the new account the current user without a login cookie, and make the visitor logged out again before payment.
	 */
	public function test_set_current_user_for_order_switches_without_login(): void {
		$account_id   = self::factory()->user->create( array( 'role' => 'customer' ) );
		$auth_cookies = did_action( 'set_auth_cookie' );

		$this->sut->set_current_user_for_order( $account_id );

		$this->assertSame( $account_id, get_current_user_id(), 'The new account should be the current user.' );
		$this->assertSame( $auth_cookies, did_action( 'set_auth_cookie' ), 'No login cookie should be set.' );

		$this->sut->reset_current_user_before_payment();

		$this->assertSame( 0, get_current_user_id(), 'The visitor should be logged out again.' );
	}

	/**
	 * @testdox Should not change the current user when someone is logged in.
	 */
	public function test_set_current_user_for_order_keeps_logged_in_user(): void {
		$logged_in_id = self::factory()->user->create( array( 'role' => 'customer' ) );
		$account_id   = self::factory()->user->create( array( 'role' => 'customer' ) );
		wp_set_current_user( $logged_in_id );

		$this->sut->set_current_user_for_order( $account_id );
		$this->assertSame( $logged_in_id, get_current_user_id(), 'The logged in user should stay the current user.' );

		$this->sut->reset_current_user_before_payment();
		$this->assertSame( $logged_in_id, get_current_user_id(), 'The reset should not log out a logged in user.' );
	}

	/**
	 * @testdox Should leave the current user alone when something else changed it after the switch.
	 */
	public function test_reset_current_user_before_payment_keeps_user_set_by_others(): void {
		$account_id = self::factory()->user->create( array( 'role' => 'customer' ) );
		$other_id   = self::factory()->user->create( array( 'role' => 'customer' ) );

		$this->sut->set_current_user_for_order( $account_id );
		wp_set_current_user( $other_id );
		$this->sut->reset_current_user_before_payment();

		$this->assertSame( $other_id, get_current_user_id(), 'The reset should only undo its own switch.' );
	}

	/**
	 * @testdox Should log in after the first password only for a customer account, from this site, in the browser that created it.
	 *
	 * @dataProvider provider_log_in_after_setting_password
	 *
	 * @param string $scenario What differs from the creating browser.
	 * @param bool   $expected Whether to log in.
	 */
	public function test_can_log_in_after_setting_password( string $scenario, bool $expected ): void {
		$customer_id = $this->sut->create_or_reuse_account( "set-password-{$scenario}@example.com" );
		$original_id = (string) WC()->session->get_customer_id();

		if ( 'no-header' !== $scenario ) {
			$_SERVER['HTTP_SEC_FETCH_SITE'] = 'cross-site' === $scenario ? 'cross-site' : 'same-origin';
		}
		if ( 'shop-manager' === $scenario ) {
			( new \WP_User( $customer_id ) )->add_role( 'shop_manager' );
		}
		if ( 'subscriber' === $scenario ) {
			( new \WP_User( $customer_id ) )->set_role( 'subscriber' );
		}
		if ( 'password-set' === $scenario ) {
			update_user_option( $customer_id, 'default_password_nag', false, true );
		}

		try {
			if ( 'other-browser' === $scenario ) {
				$this->set_session_customer_id( 't_another_browser' );
			}

			$this->assertSame( $expected, $this->sut->can_log_in_after_setting_password( new \WP_User( $customer_id ) ) );
		} finally {
			$this->set_session_customer_id( $original_id );
			unset( $_SERVER['HTTP_SEC_FETCH_SITE'] );
		}
	}

	/**
	 * Cases for logging in after the first password.
	 *
	 * @return array<string, array{0: string, 1: bool}>
	 */
	public function provider_log_in_after_setting_password(): array {
		return array(
			'creating browser, same origin'      => array( 'creating-browser', true ),
			'form posted from another site'      => array( 'cross-site', false ),
			'browser sends no Sec-Fetch-Site'    => array( 'no-header', false ),
			'another browser'                    => array( 'other-browser', false ),
			'account can open the dashboard'     => array( 'shop-manager', false ),
			'subscription customer (subscriber)' => array( 'subscriber', true ),
			'account already had a password set' => array( 'password-set', false ),
		);
	}

	/**
	 * @testdox Should remember a pay link the shopper cannot open logged out, and send only the account owner there after login, once.
	 */
	public function test_remembers_blocked_pay_link_for_the_owner(): void {
		$customer_id = $this->sut->create_or_reuse_account( 'pay-link@example.com' );
		$order       = $this->create_unpaid_order( $customer_id );
		$other_id    = self::factory()->user->create( array( 'role' => 'customer' ) );

		$this->open_pay_link( $order, true );
		$this->assertSame( '', $this->sut->take_remembered_pay_link( $other_id ), 'Someone else who logs in on this browser should not get the link.' );
		$this->assertSame( '', $this->sut->take_remembered_pay_link( $customer_id ), 'The link should be forgotten once a login used it.' );

		$this->open_pay_link( $order, true );
		$this->assertSame( $order->get_checkout_payment_url(), $this->sut->take_remembered_pay_link( $customer_id ), 'The owner should go back to the pay link.' );
		$this->assertSame( '', $this->sut->take_remembered_pay_link( $customer_id ), 'The link should be used once.' );
	}

	/**
	 * @testdox Should not remember a pay link the shopper can open, or one for an account another browser created.
	 */
	public function test_does_not_remember_pay_link_without_a_block(): void {
		$customer_id = $this->sut->create_or_reuse_account( 'payable@example.com' );
		$order       = $this->create_unpaid_order( $customer_id );
		$original_id = (string) WC()->session->get_customer_id();

		$this->open_pay_link( $order, false );
		$this->assertSame( '', $this->sut->take_remembered_pay_link( $customer_id ), 'Core lets the shopper pay, so there is nothing to come back to.' );

		try {
			$this->set_session_customer_id( 't_another_browser' );
			$this->open_pay_link( $order, true );
		} finally {
			$this->set_session_customer_id( $original_id );
		}
		$this->assertSame( '', $this->sut->take_remembered_pay_link( $customer_id ), 'Another browser should not remember the order.' );
	}

	/**
	 * @testdox Setting the first password in the browser that created the account logs the shopper in and returns them to the pay link.
	 */
	public function test_first_password_logs_in_and_returns_to_pay_link(): void {
		$customer_id = $this->sut->create_or_reuse_account( 'first-password@example.com' );
		$order       = $this->create_unpaid_order( $customer_id );
		$this->open_pay_link( $order, true );

		$location = $this->submit_first_password( $customer_id, 'same-origin' );

		$this->assertSame( $customer_id, get_current_user_id(), 'The shopper should be logged in.' );
		$this->assertSame( $order->get_checkout_payment_url(), $location, 'The shopper should go back to the pay link.' );
		$this->assertStringContainsString( 'you’re logged in', wp_json_encode( wc_get_notices( 'success' ), JSON_UNESCAPED_UNICODE ) );
	}

	/**
	 * @testdox A set-password form posted from another site sets the password but does not log the visitor in.
	 */
	public function test_first_password_from_another_site_does_not_log_in(): void {
		$customer_id = $this->sut->create_or_reuse_account( 'posted-elsewhere@example.com' );

		$location = $this->submit_first_password( $customer_id, 'cross-site' );

		$this->assertSame( 0, get_current_user_id(), 'The visitor should stay logged out.' );
		$this->assertStringContainsString( 'password-reset=new', $location, 'The visitor should see the login form.' );
		$this->assertTrue( wp_check_password( 'Chosen-Password-123!', get_userdata( $customer_id )->user_pass, $customer_id ), 'The password should still be set.' );
	}

	/**
	 * Create an order that needs payment, as checkout does for a new account.
	 *
	 * @param int $customer_id Customer ID.
	 * @return \WC_Order
	 */
	private function create_unpaid_order( int $customer_id ): \WC_Order {
		$order = wc_create_order( array( 'customer_id' => $customer_id ) );
		$order->set_status( 'failed' );
		$order->set_total( 10 );
		// Checkout links the order to its new account, which gives the logged out shopper the guest rules for it.
		$this->new_accounts->link_order_to_account( $order, $customer_id );
		$order->save();

		return $order;
	}

	/**
	 * Open the order's pay link logged out, optionally with an extension that sends logged out visitors to log in.
	 *
	 * @param \WC_Order $order   Order.
	 * @param bool      $blocked Whether the visitor may not pay the order.
	 */
	private function open_pay_link( \WC_Order $order, bool $blocked ): void {
		global $wp;
		$block = static function ( $allcaps, $caps, $args ) {
			unset( $caps );
			if ( isset( $args[0] ) && 'pay_for_order' === $args[0] ) {
				unset( $allcaps['pay_for_order'] );
			}
			return $allcaps;
		};

		$_GET                        = array(
			'pay_for_order' => 'true',
			'key'           => $order->get_order_key(),
		);
		$wp->query_vars['order-pay'] = (string) $order->get_id();
		set_query_var( 'order-pay', (string) $order->get_id() );
		if ( $blocked ) {
			add_filter( 'user_has_cap', $block, 20, 3 );
		}

		try {
			$this->sut->remember_blocked_pay_link();
		} finally {
			remove_filter( 'user_has_cap', $block, 20 );
			unset( $wp->query_vars['order-pay'] );
			set_query_var( 'order-pay', '' );
			$_GET = array();
		}
	}

	/**
	 * Submit the set-password form for the account, and return where the visitor is sent.
	 *
	 * @param int    $customer_id Customer ID.
	 * @param string $fetch_site  Sec-Fetch-Site header value.
	 * @return string Redirect location.
	 */
	private function submit_first_password( int $customer_id, string $fetch_site ): string {
		$intercept = static function ( $location ) {
			throw new \RuntimeException( esc_url_raw( (string) $location ) );
		};
		add_filter( 'wp_redirect', $intercept );
		add_filter( 'send_auth_cookies', '__return_false' );
		add_filter( 'woocommerce_set_cookie_enabled', '__return_false' );
		add_filter( 'pre_wp_mail', '__return_true' );

		$_POST                          = array(
			'woocommerce-reset-password-nonce' => wp_create_nonce( 'reset_password' ),
			'wc_reset_password'                => 'true',
			'password_1'                       => 'Chosen-Password-123!',
			'password_2'                       => 'Chosen-Password-123!',
			'reset_key'                        => get_password_reset_key( get_userdata( $customer_id ) ),
			'reset_login'                      => get_userdata( $customer_id )->user_login,
		);
		$_REQUEST                       = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Build the request the form handler reads.
		$_SERVER['HTTP_SEC_FETCH_SITE'] = $fetch_site;
		wc_clear_notices();

		try {
			// Silence the reset cookie's "headers already sent" warning, as the password reset tests do.
			@\WC_Form_Handler::process_reset_password(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		} catch ( \RuntimeException $redirect ) {
			return $redirect->getMessage();
		} finally {
			remove_filter( 'wp_redirect', $intercept );
			unset( $_SERVER['HTTP_SEC_FETCH_SITE'] );
			$_POST    = array();
			$_REQUEST = array();
		}

		return '';
	}
}
