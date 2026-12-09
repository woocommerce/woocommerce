<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\Customers;

/**
 * Tracks new accounts that are not verified yet, and the orders that created them.
 *
 * Creating an account does not log the shopper in, so they have no password until they set one from the new account
 * email. Until then, the order that created the account opens like a guest order. An account is verified once the
 * shopper verifies the email address, logs in, or changes the password.
 *
 * @since 11.5.0
 */
class UnverifiedAccounts {

	/**
	 * User meta set on new accounts. Verifying the email or logging in removes it.
	 */
	private const UNVERIFIED_META_KEY = '_wc_unverified_account';

	/**
	 * Order meta that links the order to the unverified account it created.
	 */
	private const ORDER_LINK_META_KEY = '_wc_unverified_account_link';

	/**
	 * Register hooks.
	 */
	public function __construct() {
		add_action( 'set_auth_cookie', array( $this, 'verify_on_login' ), 10, 4 );
		add_action( 'woocommerce_customer_email_verified', array( $this, 'verify_on_email_verified' ) );
		add_filter( 'woocommerce_rest_prepare_shop_order_object', array( $this, 'remove_order_link_from_response' ) );
		add_filter( 'woocommerce_rest_prepare_shop_subscription_object', array( $this, 'remove_order_link_from_response' ) );
		add_filter( 'woocommerce_rest_api_v4_orders_item_response', array( $this, 'remove_order_link_from_response' ) );
	}

	/**
	 * Create an unverified account with a generated password. The new account email sends the shopper a link to set it.
	 *
	 * @since 11.5.0
	 *
	 * @param string               $email    Customer email address.
	 * @param array<string, mixed> $args     Extra user data passed to wc_create_new_customer().
	 * @param string               $username Username, or an empty string to generate one.
	 * @return int|\WP_Error Account ID, or the error from wc_create_new_customer().
	 */
	public function create_account( string $email, array $args = array(), string $username = '' ) {
		// WordPress saves meta_input before user_register fires, so a plugin that logs the new customer in then verifies it.
		$args['meta_input']                              = (array) ( $args['meta_input'] ?? array() );
		$args['meta_input'][ self::UNVERIFIED_META_KEY ] = '1';

		return wc_create_new_customer( $email, $username, '', $args );
	}

	/**
	 * Link the order to the unverified account it created. The caller saves the order.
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
	 * Whether the order created its account, and that account is not verified yet.
	 *
	 * A logged out visitor then gets the guest order rules for it, in any session. The link includes the order key, so
	 * a copy of it on another order, such as a subscription renewal, does not count.
	 *
	 * @since 11.5.0
	 *
	 * @param \WC_Order $order Order object.
	 * @return bool
	 */
	public function is_unverified_account_order( \WC_Order $order ): bool {
		$account_id = $order->get_customer_id();

		return ! is_user_logged_in()
			&& $account_id > 0
			&& $this->is_unverified( $account_id, (string) $order->get_meta( self::ORDER_LINK_META_KEY ), $order->get_order_key() );
	}

	/**
	 * Whether the account is still unverified, and has the same password as when the link was made.
	 *
	 * @since 11.5.0
	 *
	 * @param int    $account_id Account ID.
	 * @param string $link       Link from get_account_link().
	 * @param string $order_key  Order key the link was made for, or an empty string.
	 * @return bool
	 */
	public function is_unverified( int $account_id, string $link, string $order_key = '' ): bool {
		return '' !== $link
			&& hash_equals( $this->get_account_link( $account_id, $order_key ), $link )
			&& get_user_meta( $account_id, self::UNVERIFIED_META_KEY, true );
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
	 * Remove the order link from order and subscription REST responses and webhook payloads. Subscriptions copy order
	 * meta, so they can hold a copy of it.
	 *
	 * @internal
	 *
	 * @param mixed $response Order response.
	 * @return mixed
	 */
	public function remove_order_link_from_response( $response ) {
		if ( ! $response instanceof \WP_REST_Response ) {
			return $response;
		}

		$data = $response->get_data();

		if ( ! isset( $data['meta_data'] ) || ! is_array( $data['meta_data'] ) ) {
			return $response;
		}

		$data['meta_data'] = array_values(
			array_filter(
				$data['meta_data'],
				static function ( $meta ): bool {
					$key = $meta instanceof \WC_Meta_Data ? $meta->key : ( $meta['key'] ?? '' );

					return self::ORDER_LINK_META_KEY !== $key;
				}
			)
		);
		$response->set_data( $data );

		return $response;
	}

	/**
	 * Verify a new account when someone logs in to it, for example with social login or single sign-on.
	 *
	 * @internal
	 *
	 * @param mixed $auth_cookie Authentication cookie value.
	 * @param mixed $expire      Login grace period expiry.
	 * @param mixed $expiration  Cookie expiry.
	 * @param mixed $user_id     User ID.
	 */
	public function verify_on_login( $auth_cookie, $expire, $expiration, $user_id ): void {
		unset( $auth_cookie, $expire, $expiration );
		$this->verify( absint( $user_id ) );
	}

	/**
	 * Verify a new account when its email address is verified, so clearing the verification later does not reopen it.
	 *
	 * @internal
	 *
	 * @param mixed $user_id User ID.
	 */
	public function verify_on_email_verified( $user_id ): void {
		$this->verify( absint( $user_id ) );
	}

	/**
	 * Mark the account as verified, which ends its links.
	 *
	 * @param int $user_id User ID.
	 */
	private function verify( int $user_id ): void {
		if ( $user_id && get_user_meta( $user_id, self::UNVERIFIED_META_KEY, true ) ) {
			delete_user_meta( $user_id, self::UNVERIFIED_META_KEY );
		}
	}
}
