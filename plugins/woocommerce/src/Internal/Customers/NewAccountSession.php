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
	 * Session key that stores the new account, the ID of the session that created it, and a link to the account.
	 */
	private const SESSION_KEY = 'new_account';

	/**
	 * Tracks unverified accounts.
	 *
	 * @var UnverifiedAccounts
	 */
	private UnverifiedAccounts $unverified_accounts;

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
	 * @param UnverifiedAccounts $unverified_accounts Tracks unverified accounts.
	 */
	final public function init( UnverifiedAccounts $unverified_accounts ): void {
		$this->unverified_accounts = $unverified_accounts;
	}

	/**
	 * Create an unverified account, or reuse the new account this session already created for the same email address.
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
			return $account_id;
		}

		$account_id = $this->unverified_accounts->create_account( $email, $args, $username );

		if ( ! is_wp_error( $account_id ) ) {
			$this->store_new_account( $account_id );
		}

		return $account_id;
	}

	/**
	 * Whether this session created a new account that is not verified yet.
	 *
	 * @since 11.5.0
	 *
	 * @return bool
	 */
	public function has_new_account(): bool {
		return $this->get_new_account_id() > 0;
	}

	/**
	 * Whether the order belongs to this session's new account. Only that session can keep the account on an order.
	 *
	 * @since 11.5.0
	 *
	 * @param \WC_Order $order Order object.
	 * @return bool
	 */
	public function is_new_account_order( \WC_Order $order ): bool {
		$account_id = $order->get_customer_id();

		return $account_id > 0 && $account_id === $this->get_new_account_id();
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
	 * Get this session's new account when it has the given email address.
	 *
	 * @param string $email Customer email address.
	 * @return int Account ID, or 0 when there is no account to reuse.
	 */
	private function get_new_account_id_for_email( string $email ): int {
		$account_id = $this->get_new_account_id();
		$user       = $account_id ? get_user_by( 'id', $account_id ) : false;

		return $user instanceof \WP_User && 0 === strcasecmp( $user->user_email, $email ) ? $account_id : 0;
	}

	/**
	 * Get this session's new account while it is unverified.
	 *
	 * A logged in user never gets it: a guest session moves to whoever logs in on the same browser. A session cloned
	 * from a shared checkout link gets a new session ID, so it does not get it either.
	 *
	 * @return int Account ID, or 0 when there is none.
	 */
	private function get_new_account_id(): int {
		$session = WC()->session;

		if ( is_user_logged_in() || ! $session instanceof \WC_Session ) {
			return 0;
		}

		$stored = $session->get( self::SESSION_KEY );

		if ( ! is_array( $stored ) || ( $stored['session'] ?? '' ) !== (string) $session->get_customer_id() ) {
			return 0;
		}

		$account_id = absint( $stored['id'] ?? 0 );

		return $account_id && $this->unverified_accounts->is_unverified( $account_id, (string) ( $stored['link'] ?? '' ) ) ? $account_id : 0;
	}

	/**
	 * Store the new account in the session.
	 *
	 * @param int $account_id Account ID.
	 */
	private function store_new_account( int $account_id ): void {
		$session = WC()->session;

		if ( $session instanceof \WC_Session ) {
			$session->set(
				self::SESSION_KEY,
				array(
					'id'      => $account_id,
					'session' => (string) $session->get_customer_id(),
					'link'    => $this->unverified_accounts->get_account_link( $account_id ),
				)
			);
		}
	}
}
