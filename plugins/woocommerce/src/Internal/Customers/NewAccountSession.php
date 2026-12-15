<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\Customers;

/**
 * Remembers the new account a logged out shopper created at checkout, for the rest of their session.
 *
 * The shopper is not logged in after creating an account. If the payment fails, a retry reuses the new account
 * instead of failing with an "account already exists" error for an account they cannot log in to yet.
 *
 * @since 11.5.0
 */
class NewAccountSession {

	/**
	 * Session key that stores the ID of the new account this session created or reused.
	 */
	private const SESSION_KEY = 'new_account';

	/**
	 * Session key that stores the order whose pay link the shopper opened before they could log in.
	 */
	private const PAY_LINK_SESSION_KEY = 'new_account_pay_link_order';

	/**
	 * Tracks new accounts.
	 *
	 * @var NewAccounts
	 */
	private NewAccounts $new_accounts;

	/**
	 * The new account that is the current user while checkout creates the order, or 0.
	 *
	 * @var int
	 */
	private int $current_user_account_id = 0;

	/**
	 * Register hooks.
	 */
	public function __construct() {
		add_action( 'woocommerce_new_payment_token', array( $this, 'assign_guest_payment_token' ), 10, 2 );
		// Before extensions that send logged out visitors to log in, such as Subscriptions at priority 100.
		add_action( 'template_redirect', array( $this, 'remember_blocked_pay_link' ), 5 );
		add_filter( 'woocommerce_login_redirect', array( $this, 'send_to_remembered_pay_link' ), 20, 2 );
	}

	/**
	 * Initialize the class with its dependencies.
	 *
	 * @internal
	 *
	 * @param NewAccounts $new_accounts Tracks new accounts.
	 */
	final public function init( NewAccounts $new_accounts ): void {
		$this->new_accounts = $new_accounts;
	}

	/**
	 * Create a new account, or reuse the new account this session already created for the same email address.
	 *
	 * A reused account keeps its username, because WordPress usernames cannot be changed.
	 *
	 * @since 11.5.0
	 *
	 * @param string               $email    Customer email address.
	 * @param array<string, mixed> $args     Extra user data passed to wc_create_new_customer().
	 * @param string               $username Username, or an empty string to generate one.
	 * @return int|\WP_Error Account ID, or the error from wc_create_new_customer().
	 */
	public function create_or_reuse_account( string $email, array $args = array(), string $username = '' ) {
		$account_id = $this->get_new_account_id_for_email( $email );

		if ( $account_id ) {
			// The account may come from another session of this browser, so remember it in this one too.
			$this->store_new_account( $account_id );

			return $account_id;
		}

		$account_id = $this->new_accounts->create_account( $email, $args, $username );

		if ( ! is_wp_error( $account_id ) ) {
			$this->store_new_account( $account_id );
		}

		return $account_id;
	}

	/**
	 * Whether this session created an account that is still new.
	 *
	 * @since 11.5.0
	 *
	 * @return bool
	 */
	public function has_new_account(): bool {
		return $this->get_new_account_id() > 0;
	}

	/**
	 * Make the new account the current user while checkout creates the order, so extensions that read the current
	 * user on order hooks see the account. No login cookie is sent, so the next request is logged out again.
	 *
	 * @since 11.5.0
	 *
	 * @param int $account_id New account ID.
	 */
	public function set_current_user_for_order( int $account_id ): void {
		if ( $account_id > 0 && ! is_user_logged_in() ) {
			wp_set_current_user( $account_id );
			$this->current_user_account_id = $account_id;
		}
	}

	/**
	 * Make the visitor logged out again before payment. Gateways create nonces for follow-up requests, such as
	 * 3D Secure, and those requests are logged out.
	 *
	 * @since 11.5.0
	 */
	public function reset_current_user_before_payment(): void {
		if ( $this->current_user_account_id > 0 && get_current_user_id() === $this->current_user_account_id ) {
			wp_set_current_user( 0 );
		}

		$this->current_user_account_id = 0;
	}

	/**
	 * Forget this session's new account, for example when the shopper unticks "Create an account" on a retry. A card
	 * saved later in the session then stays with the guest order.
	 *
	 * @since 11.5.0
	 */
	public function forget_new_account(): void {
		$session = WC()->session;

		if ( $session instanceof \WC_Session ) {
			$this->new_accounts->unlink_account_from_browser( $this->get_new_account_id() );
			$session->set( self::SESSION_KEY, null );
		}
	}

	/**
	 * Give a card saved for a logged out shopper to the new account they created in this session.
	 *
	 * Some gateways save the card for the current user, for example in a 3D Secure step after checkout. The shopper is
	 * not logged in, so the card would otherwise belong to nobody.
	 *
	 * @internal
	 *
	 * @param mixed $token_id Payment token ID.
	 * @param mixed $token    Payment token.
	 */
	public function assign_guest_payment_token( $token_id, $token ): void {
		unset( $token_id );

		if ( ! $token instanceof \WC_Payment_Token || 0 !== $token->get_user_id() ) {
			return;
		}

		$account_id = $this->get_new_account_id();

		if ( ! $account_id ) {
			return;
		}

		$token->set_user_id( $account_id );
		if ( null === \WC_Payment_Tokens::get_customer_default_token( $account_id ) ) {
			$token->set_default( true );
		}
		$token->save();
	}

	/**
	 * Whether to log the shopper in after they set the first password of their new account.
	 *
	 * Only the browser that created the account qualifies. A form on another site can post another account's set-password
	 * link from a visitor's browser, but it cannot give that browser the session the account is linked to. Call this before
	 * the password changes, because the browser link includes the password hash.
	 *
	 * @since 11.5.0
	 *
	 * @param \WP_User $user Account whose password is being set.
	 * @return bool
	 */
	public function can_log_in_after_setting_password( \WP_User $user ): bool {
		return $this->is_same_origin_request()
			&& $this->new_accounts->is_shopper_account( $user )
			&& ( ! is_multisite() || count( get_blogs_of_user( $user->ID ) ) <= 1 )
			&& (bool) get_user_option( 'default_password_nag', $user->ID )
			&& $this->is_browser_account( $user->ID );
	}

	/**
	 * Whether the browser says the request came from a page on this site. A form posted from another site fails, and so
	 * does a browser that does not send the Sec-Fetch-Site header.
	 *
	 * @since 11.5.0
	 *
	 * @return bool
	 */
	public function is_same_origin_request(): bool {
		$fetch_site = isset( $_SERVER['HTTP_SEC_FETCH_SITE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_SEC_FETCH_SITE'] ) ) : '';

		return 'same-origin' === $fetch_site;
	}

	/**
	 * Remember the pay link of an order from this browser's new account when the shopper cannot pay it logged out, for
	 * example because an extension sends them to log in first. After they log in, they come back to it.
	 *
	 * @internal
	 */
	public function remember_blocked_pay_link(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only; the order key proves access.
		if ( is_user_logged_in() || ! isset( $_GET['pay_for_order'], $_GET['key'] ) || ! is_wc_endpoint_url( 'order-pay' ) ) {
			return;
		}

		$order_key = wc_clean( wp_unslash( $_GET['key'] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$order = wc_get_order( absint( get_query_var( 'order-pay' ) ) );

		if (
			! $order instanceof \WC_Order
			|| ! is_string( $order_key )
			|| ! hash_equals( $order->get_order_key(), $order_key )
			|| ! $order->needs_payment()
			|| current_user_can( 'pay_for_order', $order->get_id() )
			|| ! $this->is_browser_account( $order->get_customer_id() )
		) {
			return;
		}

		WC()->session->set( self::PAY_LINK_SESSION_KEY, $order->get_id() );
	}

	/**
	 * Send a shopper who logs in to the pay link this browser remembered.
	 *
	 * @internal
	 *
	 * @param mixed $redirect Redirect URL.
	 * @param mixed $user     User who logged in.
	 * @return mixed
	 */
	public function send_to_remembered_pay_link( $redirect, $user ) {
		$pay_link = $user instanceof \WP_User ? $this->take_remembered_pay_link( $user->ID ) : '';

		return '' === $pay_link ? $redirect : $pay_link;
	}

	/**
	 * Get the pay link this browser remembered for the user, and forget it. The link is built again from the order, and
	 * only when the order belongs to the user and still needs payment.
	 *
	 * @since 11.5.0
	 *
	 * @param int $user_id User who logged in.
	 * @return string Pay link, or an empty string.
	 */
	public function take_remembered_pay_link( int $user_id ): string {
		$session  = WC()->session;
		$order_id = $session instanceof \WC_Session ? $session->get( self::PAY_LINK_SESSION_KEY ) : null;

		if ( null === $order_id ) {
			return '';
		}

		$session->set( self::PAY_LINK_SESSION_KEY, null );
		$order = is_int( $order_id ) ? wc_get_order( $order_id ) : false;

		return $user_id > 0 && $order instanceof \WC_Order && $order->get_customer_id() === $user_id && $order->needs_payment()
			? $order->get_checkout_payment_url()
			: '';
	}

	/**
	 * Get this session's new account when it has the given email address. Checkout reuses this account on a retry.
	 *
	 * @since 11.5.0
	 *
	 * @param string $email Customer email address.
	 * @return int Account ID, or 0 when there is no account to reuse.
	 */
	public function get_new_account_id_for_email( string $email ): int {
		$user = '' === $email ? false : get_user_by( 'email', $email );

		return $user instanceof \WP_User && $this->is_browser_account( $user->ID ) ? $user->ID : 0;
	}

	/**
	 * Get this session's account while it is still new.
	 *
	 * @since 11.5.0
	 *
	 * @return int Account ID, or 0 when there is none.
	 */
	public function get_new_account_id(): int {
		$session    = WC()->session;
		$account_id = $session instanceof \WC_Session ? $session->get( self::SESSION_KEY ) : 0;

		return is_int( $account_id ) && $this->is_browser_account( $account_id ) ? $account_id : 0;
	}

	/**
	 * Whether the account is still new and this browser created it, for a logged out visitor.
	 *
	 * A logged in user never gets it: a guest session moves to whoever logs in on the same browser. Another browser,
	 * such as one that opened a shared checkout link, has another session customer ID, so it does not get it either.
	 *
	 * @since 11.5.0
	 *
	 * @param int $account_id Account ID.
	 * @return bool
	 */
	public function is_browser_account( int $account_id ): bool {
		$session = WC()->session;

		return ! is_user_logged_in()
			&& $session instanceof \WC_Session
			&& $this->new_accounts->is_browser_account( $account_id, (string) $session->get_customer_id() );
	}

	/**
	 * Link the new account to this browser, and remember it in this session.
	 *
	 * @param int $account_id Account ID.
	 */
	private function store_new_account( int $account_id ): void {
		$session = WC()->session;

		if ( $session instanceof \WC_Session ) {
			$this->new_accounts->link_account_to_browser( $account_id, (string) $session->get_customer_id() );
			$session->set( self::SESSION_KEY, $account_id );
		}
	}
}
