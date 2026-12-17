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
	 * @return int Account ID, or 0 when there is none.
	 */
	private function get_new_account_id(): int {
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
	 * @param int $account_id Account ID.
	 * @return bool
	 */
	private function is_browser_account( int $account_id ): bool {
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
