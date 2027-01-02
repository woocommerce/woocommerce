<?php
declare( strict_types = 1 );

/**
 * Tests for WC_Shortcode_My_Account.
 */
class WC_Shortcode_My_Account_Test extends WC_Unit_Test_Case {

	/**
	 * User IDs for which an authentication cookie was generated.
	 *
	 * @var int[]
	 */
	private $auth_cookie_user_ids = array();

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();

		add_action( 'set_auth_cookie', array( $this, 'record_auth_cookie_user_id' ), 10, 4 );
		add_filter( 'send_auth_cookies', '__return_false' );
		add_filter( 'woocommerce_disable_password_change_notification', '__return_true' );
	}

	/**
	 * Record the user ID when WordPress generates an authentication cookie.
	 *
	 * @param string $auth_cookie Authentication cookie value.
	 * @param int    $expire      Login grace period expiration.
	 * @param int    $expiration  Authentication cookie expiration.
	 * @param int    $user_id     User ID.
	 */
	public function record_auth_cookie_user_id( $auth_cookie, $expire, $expiration, $user_id ): void {
		$this->auth_cookie_user_ids[] = $user_id;
	}

	/**
	 * Reset a password without emitting a cookie header from the CLI test runner.
	 *
	 * @param WP_User $user     User whose password is being reset.
	 * @param string  $new_pass New password.
	 */
	private function reset_password( $user, $new_pass ): void {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- setcookie() cannot be mocked and the test bootstrap has already sent output.
		@WC_Shortcode_My_Account::reset_password( $user, $new_pass );
	}

	/**
	 * @testdox Password reset preserves the current user's login.
	 */
	public function test_reset_password_preserves_current_user_login(): void {
		$user = self::factory()->user->create_and_get();
		wp_set_current_user( $user->ID );

		$this->reset_password( $user, 'new-password' );

		$this->assertSame( array( $user->ID ), $this->auth_cookie_user_ids );
	}

	/**
	 * @testdox Password reset does not log in a logged-out user.
	 */
	public function test_reset_password_does_not_log_in_logged_out_user(): void {
		$user = self::factory()->user->create_and_get();
		wp_set_current_user( 0 );

		$this->reset_password( $user, 'new-password' );

		$this->assertEmpty( $this->auth_cookie_user_ids );
		$this->assertSame( 0, get_current_user_id() );
	}

	/**
	 * @testdox Password reset does not replace a different user's login.
	 */
	public function test_reset_password_does_not_replace_different_user_login(): void {
		$current_user = self::factory()->user->create_and_get();
		$reset_user   = self::factory()->user->create_and_get();
		wp_set_current_user( $current_user->ID );

		$this->reset_password( $reset_user, 'new-password' );

		$this->assertEmpty( $this->auth_cookie_user_ids );
		$this->assertSame( $current_user->ID, get_current_user_id() );
	}

	/**
	 * @testdox Account details form keeps the details the customer submitted, and shows the saved ones when nothing was submitted.
	 *
	 * @testWith [{"account_first_name": "Typed", "account_last_name": "Shopper", "account_display_name": "Typed Shopper", "account_email": "typed@example.com"}, ["Typed", "Shopper", "Typed Shopper", "typed@example.com"]]
	 *           [{}, ["Saved", "Customer", "Saved Customer", "saved@example.com"]]
	 *           [{}, ["Saved", "Customer", "ACME\\Support", "saved@example.com"], {"display_name": "ACME\\Support"}]
	 *           [{"account_first_name": ""}, ["", "Customer", "Saved Customer", "saved@example.com"]]
	 *
	 * @param array    $posted   Submitted account details.
	 * @param string[] $expected Expected first name, last name, display name and email field values.
	 * @param array    $saved    Saved user details that override the defaults.
	 */
	public function test_edit_account_form_field_values( array $posted, array $expected, array $saved = array() ): void {
		// wp_insert_user() unslashes its input, so slash it to save backslashes as given.
		$user_id = self::factory()->user->create(
			wp_slash(
				array_merge(
					array(
						'first_name'   => 'Saved',
						'last_name'    => 'Customer',
						'display_name' => 'Saved Customer',
						'user_email'   => 'saved@example.com',
					),
					$saved
				)
			)
		);
		wp_set_current_user( $user_id );

		$fields = array( 'account_first_name', 'account_last_name', 'account_display_name', 'account_email' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Simulates a submitted form.
		$_POST = array_merge( $_POST, $posted );
		try {
			ob_start();
			WC_Shortcode_My_Account::edit_account();
			$html = ob_get_clean();
		} finally {
			foreach ( $fields as $field ) {
				unset( $_POST[ $field ] );
			}
		}

		$document = new DOMDocument();
		$errors   = libxml_use_internal_errors( true );
		$document->loadHTML( '<!doctype html><html><body>' . $html . '</body></html>' );
		libxml_clear_errors();
		libxml_use_internal_errors( $errors );
		$xpath = new DOMXPath( $document );

		$values = array();
		foreach ( $fields as $field ) {
			$inputs = $xpath->query( '//input[@id="' . $field . '"]' );
			$this->assertSame( 1, false === $inputs ? 0 : $inputs->length, "The form should render the {$field} field." );
			$values[] = $inputs->item( 0 )->getAttribute( 'value' );
		}

		$this->assertSame( $expected, $values, 'Account details fields should show the submitted values when present, otherwise the saved user values.' );
	}
}
