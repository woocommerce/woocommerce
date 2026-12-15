<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Customers;

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Internal\Customers\AccountCreatedConfirmation;
use Automattic\WooCommerce\Internal\Customers\NewAccountEmailChange;
use Automattic\WooCommerce\Internal\Customers\NewAccountSession;
use Automattic\WooCommerce\Internal\Customers\NewAccounts;
use WC_Unit_Test_Case;

/**
 * Tests for the NewAccountEmailChange class.
 */
class NewAccountEmailChangeTest extends WC_Unit_Test_Case {

	/**
	 * The System Under Test.
	 *
	 * @var NewAccountEmailChange
	 */
	private $sut;

	/**
	 * Creates and finds the new account this browser created.
	 *
	 * @var NewAccountSession
	 */
	private $new_account_session;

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
	 * Recipients of the emails sent during the test.
	 *
	 * @var string[]
	 */
	private $sent_to = array();

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();

		wp_set_current_user( 0 );
		WC()->session->set( 'new_account', null );
		$this->sut                 = wc_get_container()->get( NewAccountEmailChange::class );
		$this->new_account_session = wc_get_container()->get( NewAccountSession::class );
		$this->email               = WC()->mailer()->get_emails()['WC_Email_Customer_New_Account'];
		$this->original_enabled    = $this->email->enabled;
		$this->email->enabled      = 'yes';
		$this->sent_to             = array();

		add_filter(
			'pre_wp_mail',
			function ( $short_circuit, $atts ) {
				unset( $short_circuit );
				$this->sent_to = array_merge( $this->sent_to, (array) $atts['to'] );
				return true;
			},
			10,
			2
		);
	}

	/**
	 * Tear down test fixtures.
	 */
	public function tearDown(): void {
		$this->email->enabled = $this->original_enabled;
		WC()->session->set( 'new_account', null );
		unset( $_SERVER['HTTP_SEC_FETCH_SITE'] );
		$_POST = array();
		$_GET  = array();
		parent::tearDown();
	}

	/**
	 * @testdox The browser that created the account can fix its email address once, and the link goes to the new address only.
	 */
	public function test_changes_email_once(): void {
		$account_id  = $this->new_account_session->create_or_reuse_account( 'typo@exmaple.test' );
		$order       = $this->create_order( $account_id, 'typo@exmaple.test' );
		$draft_order = $this->create_order( $account_id, 'typo@exmaple.test' );
		$draft_order->set_status( OrderStatus::CHECKOUT_DRAFT );
		$draft_order->save();
		$guest_order = $this->create_order( 0, 'fixed@example.test' );
		$changes     = array();
		add_action(
			'woocommerce_new_account_email_changed',
			function ( $user_id, $old_email, $new_email ) use ( &$changes ) {
				$changes[] = array( $user_id, $old_email, $new_email );
			},
			10,
			3
		);

		WC()->customer = new \WC_Customer( 0, true );
		WC()->customer->set_billing_email( 'typo@exmaple.test' );

		$location = $this->post_change( $account_id, 'fixed@example.test' );

		$this->assertSame( 'https://example.test/back', $location, 'The shopper should go back to the page with no message.' );
		$this->assertSame( 'fixed@example.test', WC()->customer->get_billing_email(), 'Checkout should not offer the old address again.' );
		$this->assertSame( 'fixed@example.test', get_userdata( $account_id )->user_email );
		$this->assertSame( 'fixed@example.test', ( new \WC_Customer( $account_id ) )->get_billing_email() );
		$this->assertSame( 'fixed@example.test', wc_get_order( $order->get_id() )->get_billing_email(), 'The account’s order should follow.' );
		$this->assertSame( 'fixed@example.test', wc_get_order( $draft_order->get_id() )->get_billing_email(), 'Orders in any status should follow, as subscriptions use their own statuses.' );
		$this->assertSame( array( 'fixed@example.test' ), $this->sent_to, 'Only the new address should get an email: the New account email, not a change notice to the old one.' );
		$this->assertSame( array( array( $account_id, 'typo@exmaple.test', 'fixed@example.test' ) ), $changes );
		$this->assertSame( 0, wc_get_order( $guest_order->get_id() )->get_customer_id(), 'Guest orders of the new address should not join the unverified account.' );
		$this->assertFalse( $this->sut->can_change_email( get_userdata( $account_id ) ), 'The email address should change only once.' );
	}

	/**
	 * @testdox A refused change leaves the account alone and says so without telling why.
	 *
	 * @dataProvider provider_refused
	 *
	 * @param string $scenario What is different from an allowed change.
	 */
	public function test_refuses_change( string $scenario ): void {
		$account_id  = $this->new_account_session->create_or_reuse_account( "refused-{$scenario}@example.test" );
		$original_id = (string) WC()->session->get_customer_id();
		$fetch_site  = 'cross-site' === $scenario ? 'cross-site' : 'same-origin';
		$nonce       = 'bad-nonce' === $scenario ? 'not-a-nonce' : null;
		$new_email   = 'refused-new@example.test';

		switch ( $scenario ) {
			case 'old-account':
				wp_update_user(
					array(
						'ID'              => $account_id,
						'user_registered' => gmdate( 'Y-m-d H:i:s', time() - 2 * HOUR_IN_SECONDS ),
					)
				);
				break;
			case 'changed-before':
				update_user_meta( $account_id, '_wc_new_account_email_changed', time() );
				break;
			case 'saved-card':
				$this->save_card( $account_id );
				break;
			case 'staff':
				( new \WP_User( $account_id ) )->add_role( 'shop_manager' );
				break;
			case 'email-off':
				$this->email->enabled = 'no';
				break;
			case 'filtered-off':
				add_filter( 'woocommerce_new_account_email_change_enabled', '__return_false' );
				break;
			case 'address-taken':
				self::factory()->user->create( array( 'user_email' => $new_email ) );
				break;
			case 'logged-in':
				wp_set_current_user( self::factory()->user->create( array( 'role' => 'customer' ) ) );
				break;
		}

		try {
			if ( 'other-browser' === $scenario ) {
				$this->set_session_customer_id( 't_another_browser' );
			}
			$location = $this->post_change( $account_id, $new_email, $fetch_site, $nonce );
		} finally {
			$this->set_session_customer_id( $original_id );
		}

		$this->assertStringContainsString( 'new-account-email=refused', $location );
		$this->assertSame( "refused-{$scenario}@example.test", get_userdata( $account_id )->user_email, 'The email address should not change.' );
		$this->assertSame( array(), $this->sent_to, 'No email should go out.' );
	}

	/**
	 * Ways a change is refused.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function provider_refused(): array {
		return array(
			'form posted from another site'    => array( 'cross-site' ),
			'nonce does not match the session' => array( 'bad-nonce' ),
			'another browser'                  => array( 'other-browser' ),
			'someone is logged in'             => array( 'logged-in' ),
			'account older than an hour'       => array( 'old-account' ),
			'email already changed once'       => array( 'changed-before' ),
			'account has a saved card'         => array( 'saved-card' ),
			'account can open the dashboard'   => array( 'staff' ),
			'New account email is off'         => array( 'email-off' ),
			'turned off by a filter'           => array( 'filtered-off' ),
			'new address has an account'       => array( 'address-taken' ),
		);
	}

	/**
	 * @testdox An invalid, unchanged or too long address is rejected without using up the one change.
	 *
	 * @testWith ["not-an-email"]
	 *           ["Same@Example.test"]
	 *           ["aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa@bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb.test"]
	 *
	 * @param string $new_email Posted address.
	 */
	public function test_rejects_invalid_address_without_using_the_change( string $new_email ): void {
		$account_id = $this->new_account_session->create_or_reuse_account( 'same@example.test' );

		$this->assertStringContainsString( 'new-account-email=invalid', $this->post_change( $account_id, $new_email ) );
		$this->assertSame( 'same@example.test', get_userdata( $account_id )->user_email );
		$this->assertSame( array(), $this->sent_to );
		$this->assertTrue( $this->sut->can_change_email( get_userdata( $account_id ) ), 'The shopper should still be able to fix the address.' );
	}

	/**
	 * @testdox Posted fields sent as arrays are refused without an error.
	 */
	public function test_refuses_array_fields(): void {
		$account_id = $this->new_account_session->create_or_reuse_account( 'array@example.test' );

		$location = $this->post_change(
			$account_id,
			'fixed@example.test',
			'same-origin',
			null,
			array(
				'new_account_email' => array( 'fixed@example.test' ),
				'redirect'          => array( 'https://example.test/back' ),
			)
		);

		$this->assertStringContainsString( 'new-account-email=invalid', $location );
		$this->assertSame( 'array@example.test', get_userdata( $account_id )->user_email );
	}

	/**
	 * @testdox The box shows the address and the form to the browser that created the account, and neither to anyone else.
	 */
	public function test_box_shows_address_and_form_only_to_creating_browser(): void {
		$account_id   = $this->new_account_session->create_or_reuse_account( 'shown@example.test' );
		$confirmation = wc_get_container()->get( AccountCreatedConfirmation::class );
		$original_id  = (string) WC()->session->get_customer_id();

		$html = $confirmation->render( $account_id, 'https://example.test/back' );
		$this->assertStringContainsString( '<strong>shown@example.test</strong>', $html );
		$this->assertStringContainsString( 'name="new_account_email"', $html );

		$this->assertStringNotContainsString( 'shown@example.test', $confirmation->render(), 'Without an account the message stays general.' );

		try {
			$this->set_session_customer_id( 't_another_browser' );
			$html = $confirmation->render( $account_id, 'https://example.test/back' );
		} finally {
			$this->set_session_customer_id( $original_id );
		}
		$this->assertStringNotContainsString( 'shown@example.test', $html, 'Another browser should not see the address.' );
		$this->assertStringNotContainsString( 'new_account_email', $html, 'Another browser should not see the form.' );
	}

	/**
	 * @testdox A refused change shows the message in the open toggle without the form, because order received pages do not print notices.
	 */
	public function test_form_shows_refusal(): void {
		$account_id                = $this->new_account_session->create_or_reuse_account( 'message@example.test' );
		$_GET['new-account-email'] = 'refused';

		$html = $this->sut->render_form( get_userdata( $account_id ), 'https://example.test/back' );

		$this->assertStringContainsString( '<details class="wc-account-created-confirmation__change-email" open>', $html );
		$this->assertStringContainsString( 'Please contact us for help.', $html );
		$this->assertStringNotContainsString( '<form', $html, 'The shopper needs the store’s help, so the form should not show again.' );
	}

	/**
	 * @testdox An invalid address shows the message with the form, so the shopper can fix it.
	 */
	public function test_form_shows_invalid_address_message_with_form(): void {
		$account_id                = $this->new_account_session->create_or_reuse_account( 'retry@example.test' );
		$_GET['new-account-email'] = 'invalid';

		$html = $this->sut->render_form( get_userdata( $account_id ), 'https://example.test/back' );

		$this->assertStringContainsString( 'Please enter a different, valid email address.', $html );
		$this->assertStringContainsString( '<form method="post">', $html );
	}

	/**
	 * Post the change form, and return where the visitor is sent.
	 *
	 * @param int         $account_id Account ID.
	 * @param string      $new_email  New email address.
	 * @param string      $fetch_site Sec-Fetch-Site header value.
	 * @param string|null $nonce      Nonce, or null for a valid one.
	 * @param array       $overrides  Posted fields that replace the defaults.
	 * @return string Redirect location.
	 */
	private function post_change( int $account_id, string $new_email, string $fetch_site = 'same-origin', ?string $nonce = null, array $overrides = array() ): string {
		$intercept = static function ( $location ) {
			throw new \RuntimeException( esc_url_raw( (string) $location ) );
		};
		add_filter( 'wp_redirect', $intercept );
		add_filter(
			'allowed_redirect_hosts',
			static function ( $hosts ) {
				$hosts[] = 'example.test';
				return $hosts;
			}
		);

		$posted                         = array(
			'woocommerce-change-new-account-email-nonce' => $nonce ?? wp_create_nonce( 'woocommerce-change-new-account-email' ),
			'new_account_id'                             => (string) $account_id,
			'new_account_email'                          => $new_email,
			'redirect'                                   => 'https://example.test/back',
		);
		$_POST                          = array_merge( $posted, $overrides );
		$_SERVER['HTTP_SEC_FETCH_SITE'] = $fetch_site;
		// Creating the account already sent the New account email to the first address.
		$this->sent_to = array();

		try {
			$this->sut->handle_change_request();
		} catch ( \RuntimeException $redirect ) {
			return $redirect->getMessage();
		} finally {
			remove_filter( 'wp_redirect', $intercept );
		}

		return '';
	}

	/**
	 * Create an order for a customer.
	 *
	 * @param int    $customer_id Customer ID, or 0 for a guest order.
	 * @param string $email       Billing email address.
	 * @return \WC_Order
	 */
	private function create_order( int $customer_id, string $email ): \WC_Order {
		$order = wc_create_order( array( 'customer_id' => $customer_id ) );
		$order->set_billing_email( $email );
		if ( $customer_id ) {
			wc_get_container()->get( NewAccounts::class )->link_order_to_account( $order, $customer_id );
		}
		$order->save();

		return $order;
	}

	/**
	 * Save a card for the account.
	 *
	 * @param int $user_id User ID.
	 */
	private function save_card( int $user_id ): void {
		$token = new \WC_Payment_Token_CC();
		$token->set_token( 'tok_email_change' );
		// Tokens only count for registered gateways.
		$token->set_gateway_id( 'bacs' );
		$token->set_card_type( 'visa' );
		$token->set_last4( '4242' );
		$token->set_expiry_month( '12' );
		$token->set_expiry_year( '2030' );
		$token->set_user_id( $user_id );
		$token->save();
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
}
