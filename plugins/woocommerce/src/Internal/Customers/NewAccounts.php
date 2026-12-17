<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\Customers;

/**
 * Tracks new accounts, and the orders that created them.
 *
 * An account is new until someone logs in to it, sets its password, or verifies its email address. Creating an account
 * does not log the shopper in, so they have no password until they set one from the new account email. Until then, the
 * order that created the account opens like a guest order.
 *
 * @since 11.5.0
 */
class NewAccounts {

	/**
	 * User meta set on new accounts. Logging in or verifying the email removes it.
	 */
	private const NEW_ACCOUNT_META_KEY = '_wc_new_account';

	/**
	 * Order meta that links the order to the new account it created.
	 */
	private const ORDER_LINK_META_KEY = '_wc_new_account_link';

	/**
	 * User meta that links a new account to the browser that created it, so another session of that browser can reuse it.
	 */
	private const BROWSER_LINK_META_KEY = '_wc_new_account_browser';

	/**
	 * Register hooks.
	 */
	public function __construct() {
		add_action( 'set_auth_cookie', array( $this, 'end_on_login' ), 10, 4 );
		add_action( 'woocommerce_customer_email_verified', array( $this, 'end_on_email_verified' ) );
	}

	/**
	 * Create a new account with a generated password. The new account email sends the shopper a link to set it.
	 *
	 * @since 11.5.0
	 *
	 * @param string               $email    Customer email address.
	 * @param array<string, mixed> $args     Extra user data passed to wc_create_new_customer().
	 * @param string               $username Username, or an empty string to generate one.
	 * @return int|\WP_Error Account ID, or the error from wc_create_new_customer().
	 */
	public function create_account( string $email, array $args = array(), string $username = '' ) {
		// WordPress saves meta_input before user_register fires, so a plugin that logs the new customer in then ends its new state.
		$args['meta_input']                               = (array) ( $args['meta_input'] ?? array() );
		$args['meta_input'][ self::NEW_ACCOUNT_META_KEY ] = '1';

		return wc_create_new_customer( $email, $username, '', $args );
	}

	/**
	 * Link the order to the new account it created. The caller saves the order.
	 *
	 * @since 11.5.0
	 *
	 * @param \WC_Order $order      Order object.
	 * @param int       $account_id ID of the account the order created.
	 */
	public function link_order_to_account( \WC_Order $order, int $account_id ): void {
		if ( $account_id > 0 && $order->get_customer_id() === $account_id ) {
			// A new order gets its key when it is first saved. Set it now, because the link uses it.
			if ( '' === $order->get_order_key() ) {
				$order->set_order_key( wc_generate_order_key() );
			}

			$order->update_meta_data( self::ORDER_LINK_META_KEY, $this->get_account_link( $account_id, $order->get_order_key() ) );
		}
	}

	/**
	 * Link the new account to the browser that created it.
	 *
	 * Some plugins check out in a separate session of the same browser, for example express payment buttons on product
	 * pages. The link lets a retry from another of those sessions reuse the account.
	 *
	 * @since 11.5.0
	 *
	 * @param int    $account_id Account ID.
	 * @param string $browser_id The session's customer ID, which comes from the browser's session cookie.
	 */
	public function link_account_to_browser( int $account_id, string $browser_id ): void {
		$link = $this->get_browser_link( $account_id, $browser_id );

		if ( '' !== $link ) {
			update_user_meta( $account_id, self::BROWSER_LINK_META_KEY, $link );
		}
	}

	/**
	 * Remove the link between the new account and the browser that created it.
	 *
	 * @since 11.5.0
	 *
	 * @param int $account_id Account ID.
	 */
	public function unlink_account_from_browser( int $account_id ): void {
		if ( $account_id > 0 ) {
			delete_user_meta( $account_id, self::BROWSER_LINK_META_KEY );
		}
	}

	/**
	 * Whether the account is still new and was created by this browser, with the password it had then.
	 *
	 * @since 11.5.0
	 *
	 * @param int    $account_id Account ID.
	 * @param string $browser_id The session's customer ID, which comes from the browser's session cookie.
	 * @return bool
	 */
	public function is_browser_account( int $account_id, string $browser_id ): bool {
		$stored = (string) get_user_meta( $account_id, self::BROWSER_LINK_META_KEY, true );
		$link   = $this->get_browser_link( $account_id, $browser_id );

		return '' !== $stored
			&& '' !== $link
			&& hash_equals( $link, $stored )
			&& (bool) get_user_meta( $account_id, self::NEW_ACCOUNT_META_KEY, true );
	}

	/**
	 * Whether checkout can resume the order. A logged out shopper cannot resume the order of an account someone has
	 * logged in to since, so unticking "Create an account" does not take the order away from that account.
	 *
	 * @since 11.5.0
	 *
	 * @param \WC_Order $order Order object.
	 * @return bool
	 */
	public function can_resume_order( \WC_Order $order ): bool {
		return is_user_logged_in() || ! $order->get_customer_id() || $this->is_new_account_order( $order );
	}

	/**
	 * Whether the order created its account, and that account is still new.
	 *
	 * A logged out visitor then gets the guest order rules for it, in any session. The link includes the order key, so
	 * a copy of it on another order, such as a subscription renewal, does not count.
	 *
	 * @since 11.5.0
	 *
	 * @param \WC_Order $order Order object.
	 * @return bool
	 */
	public function is_new_account_order( \WC_Order $order ): bool {
		$account_id = $order->get_customer_id();

		return ! is_user_logged_in()
			&& $account_id > 0
			&& $this->is_new( $account_id, (string) $order->get_meta( self::ORDER_LINK_META_KEY ), $order->get_order_key() );
	}

	/**
	 * Whether the account is still new, and has the same password as when the link was made.
	 *
	 * @since 11.5.0
	 *
	 * @param int    $account_id Account ID.
	 * @param string $link       Link from get_account_link().
	 * @param string $order_key  Order key the link was made for, or an empty string.
	 * @return bool
	 */
	public function is_new( int $account_id, string $link, string $order_key = '' ): bool {
		return '' !== $link
			&& hash_equals( $this->get_account_link( $account_id, $order_key ), $link )
			&& get_user_meta( $account_id, self::NEW_ACCOUNT_META_KEY, true );
	}

	/**
	 * Whether the account can only shop. It has none of the capabilities that open the WordPress dashboard, the same
	 * ones WC_Admin::prevent_admin_access() checks, so customer and subscriber roles pass and staff roles do not.
	 *
	 * @since 11.5.0
	 *
	 * @param \WP_User $user Account.
	 * @return bool
	 */
	public function is_shopper_account( \WP_User $user ): bool {
		if ( is_super_admin( $user->ID ) ) {
			return false;
		}

		foreach ( array( 'edit_posts', 'manage_woocommerce', 'view_admin_dashboard' ) as $capability ) {
			if ( user_can( $user, $capability ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Get a link to the account: a keyed hash of its stored password hash, so the link ends when the password changes.
	 *
	 * @since 11.5.0
	 *
	 * @param int    $account_id Account ID.
	 * @param string $order_key  Order key the link is for, or an empty string.
	 * @return string Link, or an empty string when the account does not exist.
	 */
	public function get_account_link( int $account_id, string $order_key = '' ): string {
		$user = get_user_by( 'id', $account_id );

		return $user instanceof \WP_User ? wp_hash( $user->user_pass . '|' . $order_key ) : '';
	}

	/**
	 * End the new state when someone logs in to the account, for example with social login or single sign-on.
	 *
	 * @internal
	 *
	 * @param mixed $auth_cookie Authentication cookie value.
	 * @param mixed $expire      Login grace period expiry.
	 * @param mixed $expiration  Cookie expiry.
	 * @param mixed $user_id     User ID.
	 */
	public function end_on_login( $auth_cookie, $expire, $expiration, $user_id ): void {
		unset( $auth_cookie, $expire, $expiration );
		$this->end_new_state( absint( $user_id ) );
	}

	/**
	 * End the new state when the account's email address is verified, so clearing the verification later does not reopen it.
	 *
	 * @internal
	 *
	 * @param mixed $user_id User ID.
	 */
	public function end_on_email_verified( $user_id ): void {
		$this->end_new_state( absint( $user_id ) );
	}

	/**
	 * End the account's new state, which ends its links.
	 *
	 * @param int $user_id User ID.
	 */
	private function end_new_state( int $user_id ): void {
		if ( $user_id && get_user_meta( $user_id, self::NEW_ACCOUNT_META_KEY, true ) ) {
			delete_user_meta( $user_id, self::NEW_ACCOUNT_META_KEY );
			$this->unlink_account_from_browser( $user_id );
		}
	}

	/**
	 * Get the browser link: a keyed hash of the site, the browser's customer ID and the account link, so it ends when the
	 * password changes. The site ID keeps the link to one site, because subsites of a network can share a session cookie.
	 *
	 * @param int    $account_id Account ID.
	 * @param string $browser_id The session's customer ID.
	 * @return string Link, or an empty string when the account does not exist or there is no customer ID.
	 */
	private function get_browser_link( int $account_id, string $browser_id ): string {
		$account_link = '' === $browser_id ? '' : $this->get_account_link( $account_id );

		return '' === $account_link ? '' : wp_hash( get_current_blog_id() . '|' . $browser_id . '|' . $account_link );
	}
}
