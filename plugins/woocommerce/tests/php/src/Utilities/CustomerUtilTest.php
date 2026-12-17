<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Utilities;

use Automattic\WooCommerce\Internal\Customers\NewAccountSession;
use Automattic\WooCommerce\Utilities\CustomerUtil;
use WC_Helper_Customer;
use WC_Unit_Test_Case;

/**
 * Tests for the CustomerUtil class.
 */
class CustomerUtilTest extends WC_Unit_Test_Case {

	/**
	 * Creates and remembers new accounts for the session.
	 *
	 * @var NewAccountSession
	 */
	private $new_account_session;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();

		wp_set_current_user( 0 );
		WC()->session->set( 'new_account', null );
		add_filter( 'pre_wp_mail', '__return_true' );

		$this->new_account_session = wc_get_container()->get( NewAccountSession::class );
	}

	/**
	 * Tear down test fixtures.
	 */
	public function tearDown(): void {
		try {
			// The session object is shared across tests and the base class does not reset its data.
			WC()->session->set( 'new_account', null );
		} finally {
			parent::tearDown();
		}
	}

	/**
	 * @testdox Returns the account this logged out session created for the email address, in any letter case.
	 */
	public function test_returns_the_session_new_account_for_its_email(): void {
		$account_id = $this->new_account_session->create_or_reuse_account( 'session-account@example.com' );

		$this->assertSame( $account_id, CustomerUtil::get_session_new_account_id( 'session-account@example.com' ) );
		$this->assertSame( $account_id, CustomerUtil::get_session_new_account_id( 'Session-Account@Example.com' ) );
		$this->assertSame( $account_id, (int) email_exists( 'session-account@example.com' ), 'Callers compare the result with email_exists().' );
	}

	/**
	 * @testdox Returns 0 for another email address, and for an existing account this session did not create.
	 */
	public function test_returns_zero_for_other_accounts(): void {
		$this->new_account_session->create_or_reuse_account( 'session-account@example.com' );
		WC_Helper_Customer::create_customer( 'existing', 'password', 'existing@example.com' );

		$this->assertSame( 0, CustomerUtil::get_session_new_account_id( 'existing@example.com' ), 'An account the session did not create needs a login.' );
		$this->assertSame( 0, CustomerUtil::get_session_new_account_id( 'nobody@example.com' ) );
		$this->assertSame( 0, CustomerUtil::get_session_new_account_id( '' ) );
	}

	/**
	 * @testdox Returns 0 for a logged in user and for another browser.
	 */
	public function test_returns_zero_outside_the_logged_out_session(): void {
		$account_id = $this->new_account_session->create_or_reuse_account( 'session-account@example.com' );

		wp_set_current_user( $account_id );
		$this->assertSame( 0, CustomerUtil::get_session_new_account_id( 'session-account@example.com' ), 'A logged in user does not get the account.' );

		wp_set_current_user( 0 );
		$session              = WC()->session;
		$original_customer_id = (string) $session->get_customer_id();
		$set_customer_id      = function ( string $customer_id ) use ( $session ) {
			\Closure::bind(
				function () use ( $customer_id ) {
					$this->_customer_id = $customer_id;
				},
				$session,
				get_class( $session )
			)();
		};

		try {
			$set_customer_id( 't_another_browser' );
			$this->assertSame( 0, CustomerUtil::get_session_new_account_id( 'session-account@example.com' ), 'Another browser does not get the account.' );
		} finally {
			$set_customer_id( $original_customer_id );
		}
	}

	/**
	 * @testdox Returns 0 once the account has a new password, because checkout no longer reuses it.
	 */
	public function test_returns_zero_once_the_account_is_no_longer_new(): void {
		$account_id = $this->new_account_session->create_or_reuse_account( 'session-account@example.com' );

		wp_set_password( 'chosen-Password-123', $account_id );

		$this->assertSame( 0, CustomerUtil::get_session_new_account_id( 'session-account@example.com' ) );
	}
}
