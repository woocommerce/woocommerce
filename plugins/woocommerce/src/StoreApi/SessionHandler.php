<?php
declare(strict_types=1);

namespace Automattic\WooCommerce\StoreApi;

use Automattic\Jetpack\Constants;
use Automattic\WooCommerce\Internal\Session\SessionDataWriter;
use Automattic\WooCommerce\StoreApi\Utilities\CartTokenUtils;
use Automattic\WooCommerce\StoreApi\Utilities\SessionConcurrencyGuard;
use WC_Cache_Helper;
use WC_Session;
defined( 'ABSPATH' ) || exit;

/**
 * SessionHandler class
 *
 * Token-based session handler for the Store API. Unlike WC_Session_Handler which
 * uses browser cookies, this handler uses an HTTP_CART_TOKEN header (JWT-like) to
 * identify sessions. It shares the same database table but has no cookie, cron,
 * or cache layer of its own. It does invalidate WC_Session_Handler's cached rows when
 * writing, so cookie requests for the same customer don't read stale session data.
 *
 * @since 10.7.0
 */
final class SessionHandler extends WC_Session {
	/**
	 * Token from HTTP headers.
	 *
	 * @var string
	 */
	protected $token = '';

	/**
	 * Table name for session data.
	 *
	 * @var string Custom session table name
	 */
	protected $table = '';

	/**
	 * Expiration timestamp.
	 *
	 * @var int
	 */
	protected $session_expiration = 0;

	/**
	 * Constructor for the session class.
	 */
	public function __construct() {
		$this->token = CartTokenUtils::get_request_cart_token();
		$this->table = $GLOBALS['wpdb']->prefix . 'woocommerce_sessions';
	}

	/**
	 * Init hooks and session data.
	 */
	public function init() {
		$this->init_session_from_token();
		SessionConcurrencyGuard::capture( $this, $this->_data );
		add_action( 'shutdown', array( $this, 'save_data' ), 20 );
	}

	/**
	 * Process the token header to load the correct session.
	 *
	 * Checks the token here rather than trusting the caller that selected this handler: the signature, and that a
	 * registered customer's token is only used while that customer is logged in.
	 */
	protected function init_session_from_token() {
		if ( ! CartTokenUtils::validate_cart_token_for_current_user( $this->token ) ) {
			$this->_customer_id       = $this->generate_customer_id();
			$this->session_expiration = CartTokenUtils::get_cart_token_expiration();
			$this->_data              = array();
			$this->set_loaded_session_snapshot( $this->_data );
			return;
		}

		$payload = CartTokenUtils::get_cart_token_payload( $this->token );

		$this->_customer_id       = $payload['user_id'];
		$this->session_expiration = $payload['exp'];
		$this->_data              = (array) $this->get_session( $this->get_customer_id(), array() );
		$this->set_loaded_session_snapshot( $this->_data );

		$this->maybe_merge_guest_cart_on_login();
	}

	/**
	 * Migrate a guest cart token's session to the logged-in user on first authenticated load.
	 *
	 * Token logins (JWT, OAuth, etc.) never fire `wp_login`, so the saved-cart merge flag it sets is
	 * never raised. As in WC_Session_Handler::migrate_guest_session_to_user_session(), guest session
	 * data wins, the user's session cart is folded in, and the flag is set so the cart loader merges
	 * the saved cart. The guest row is then deleted, so a stale guest token can't merge twice.
	 */
	private function maybe_merge_guest_cart_on_login(): void {
		if ( ! is_user_logged_in() || ! $this->is_cart_merge_route() || $this->is_cookie_login_without_nonce() ) {
			return;
		}

		$guest_id = (string) $this->get_customer_id();

		// Only guest tokens (t_...) are merged; a user-scoped token, even another user's, never is.
		if ( 't_' !== substr( $guest_id, 0, 2 ) ) {
			return;
		}

		$user_id    = (string) get_current_user_id();
		$guest_data = $this->_data;
		$guest_cart = (array) $this->get( 'cart', array() );

		// Renew the expiry rather than inheriting the guest token's, which may be about to expire.
		$this->_customer_id       = $user_id;
		$this->session_expiration = CartTokenUtils::get_cart_token_expiration();
		$this->_data              = (array) $this->get_session( $user_id, array() );
		$this->set_loaded_session_snapshot( $this->_data );

		if ( empty( $guest_data ) ) {
			return;
		}

		$user_cart = (array) $this->get( 'cart', array() );

		// Guest data (coupons, shipping, draft order) and guest cart items win on key collision.
		$this->_data  = array_merge( $this->_data, $guest_data );
		$this->_dirty = true;
		$this->set( 'cart', array_merge( $user_cart, $guest_cart ) );

		// WC_Cart_Session::get_cart_from_session() merges the saved cart on the next cart load and
		// writes the result back to the saved cart, as it does after a wp_login.
		update_user_meta( (int) $user_id, '_woocommerce_load_saved_cart_after_login', 1 );

		// Save before deleting the guest row so a fatal in between can't lose the cart.
		$this->save_data();
		$this->delete_session( $guest_id );

		/**
		 * Fires after a customer has logged in, and their guest session id has been
		 * deleted with its data migrated to a customer id.
		 *
		 * In the Store API, `wp_login` doesn't fire for token logins (JWT, OAuth, etc.), so this
		 * fires on the first authenticated request that sends a guest `Cart-Token` with saved
		 * session data. A request logged in by cookie must also send a valid `Nonce` header.
		 * User-scoped tokens and UCP cart routes never trigger it.
		 *
		 * This hook gives extensions the chance to connect the old session id to the
		 * customer id, if the key is being used externally.
		 *
		 * @since 8.8.0
		 * @since 11.5.0 Also fires when a Store API request logs in with a guest cart token.
		 *
		 * @param string $guest_session_id The former session ID, as generated by `::generate_customer_id()`.
		 * @param string $user_session_id The Customer ID that the former session was converted to.
		 */
		do_action( 'woocommerce_guest_session_to_user_id', $guest_id, $user_id );
	}

	/**
	 * Check whether this request can merge a guest cart into the logged-in user's session.
	 *
	 * `WC()->is_store_api_request()` also matches `wc/ucp` routes. A UCP cart is reached by its id alone
	 * and is kept apart from the shopper's own session, even when the shopper is logged in.
	 *
	 * @return bool
	 */
	private function is_cart_merge_route(): bool {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only searched for a fixed string.
		$request_uri = rawurldecode( (string) wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ) );

		// Case-insensitive, as WordPress matches REST routes: /wc/UCP/v1/carts still reaches UCP.
		return WC()->is_store_api_request() && false === stripos( $request_uri, 'wc/ucp/' );
	}

	/**
	 * Check whether the user was logged in by cookie on a request without a valid Store API nonce.
	 *
	 * Another page could send that request from the shopper's browser with its own guest `Cart-Token`
	 * and push its items into their cart. Token logins don't use cookies, so they need no nonce.
	 *
	 * @return bool
	 */
	private function is_cookie_login_without_nonce(): bool {
		// Set by WordPress core when the logged-in cookie authenticates the current user.
		if ( true !== ( $GLOBALS['wp_rest_auth_cookie'] ?? null ) ) {
			return false;
		}

		$nonce = sanitize_text_field( wp_unslash( $_SERVER['HTTP_NONCE'] ?? '' ) );

		return ! wp_verify_nonce( $nonce, 'wc_store_api' );
	}

	/**
	 * Return true if the current user has an active session.
	 *
	 * @return bool
	 */
	public function has_session() {
		return ! empty( $this->_customer_id );
	}

	/**
	 * Generate a unique customer ID for guests, or return user ID if logged in.
	 *
	 * @return string
	 */
	public function generate_customer_id() {
		return is_user_logged_in() ? (string) get_current_user_id() : wc_rand_hash( 't_', 30 );
	}

	/**
	 * Get session unique ID for requests if session is initialized or user ID if logged in.
	 *
	 * @return string
	 */
	public function get_customer_unique_id() {
		if ( $this->has_session() && $this->get_customer_id() ) {
			return $this->get_customer_id();
		}
		return is_user_logged_in() ? (string) get_current_user_id() : '';
	}

	/**
	 * Get session data fresh from storage.
	 *
	 * This re-reads session data from the database rather than returning
	 * in-memory data, ensuring the latest persisted state is returned.
	 *
	 * @return array
	 */
	public function get_session_data() {
		return $this->has_session() ? (array) $this->get_session( $this->get_customer_id(), array() ) : array();
	}

	/**
	 * Returns the session.
	 *
	 * @param string $customer_id Customer ID.
	 * @param mixed  $default_value Default session value.
	 *
	 * @return mixed Returns either the session data or the default value. Returns false if WP setup is in progress.
	 */
	public function get_session( $customer_id, $default_value = false ) {
		global $wpdb;

		// This mimics behaviour from default WC_Session_Handler class. There will be no sessions retrieved while WP setup is due.
		if ( Constants::is_defined( 'WP_SETUP_CONFIG' ) ) {
			return $default_value;
		}

		$value = $wpdb->get_var(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- trusted table name.
				"SELECT session_value FROM {$this->table} WHERE session_key = %s",
				$customer_id
			)
		);

		if ( is_null( $value ) ) {
			$value = $default_value;
		}

		return maybe_unserialize( $value );
	}

	/**
	 * Destroy all session data.
	 *
	 * @return void
	 */
	public function destroy_session() {
		$this->delete_session( $this->get_customer_id() );
		$this->forget_session();
	}

	/**
	 * Forget all session data without destroying persisted storage.
	 *
	 * @return void
	 */
	public function forget_session() {
		$this->_data        = array();
		$this->_dirty       = false;
		$this->_customer_id = null;
		$this->replace_session_on_save();
		SessionConcurrencyGuard::capture( $this, array() );
	}

	/**
	 * Delete the session from the database.
	 *
	 * @param string $customer_id Customer session ID.
	 * @return void
	 */
	public function delete_session( $customer_id ) {
		if ( ! $customer_id ) {
			return;
		}
		$GLOBALS['wpdb']->delete( $this->table, array( 'session_key' => $customer_id ) );
		$this->invalidate_cached_session( (string) $customer_id );
	}

	/**
	 * Save data and delete user session.
	 *
	 * @return void
	 */
	public function save_data() {
		// Dirty if something changed - prevents saving nothing new.
		if ( $this->_dirty ) {
			$writer = wc_get_container()->get( SessionDataWriter::class );

			// Merging writes only the keys this request changed, so changes other requests saved since it loaded are kept.
			if ( $this->should_replace_session_on_save() ) {
				$writer->replace( $this->table, $this->get_customer_id(), (int) $this->session_expiration, $this->_data );
			} else {
				$writer->merge( $this->table, $this->get_customer_id(), (int) $this->session_expiration, $this->_data, $this->get_loaded_session_snapshot() );
			}

			$this->set_loaded_session_snapshot( $this->_data );
			SessionConcurrencyGuard::capture( $this, $this->_data );
			$this->invalidate_cached_session( (string) $this->get_customer_id() );
			$this->_dirty = false;
		}
	}

	/**
	 * Drop the object-cached copy of a session row that WC_Session_Handler keeps.
	 *
	 * This handler reads and writes the table directly, so without this a cookie request for
	 * the same customer could keep reading, and later write back, a stale cached row.
	 *
	 * @param string $customer_id Customer session ID.
	 * @return void
	 */
	private function invalidate_cached_session( string $customer_id ): void {
		wp_cache_delete( WC_Cache_Helper::get_cache_prefix( WC_SESSION_CACHE_GROUP ) . $customer_id, WC_SESSION_CACHE_GROUP );
	}
}
