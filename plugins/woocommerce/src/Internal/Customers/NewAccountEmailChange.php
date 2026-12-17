<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\Customers;

/**
 * Lets a shopper fix a mistyped email address once, soon after checkout created their account, in the browser they
 * checked out with.
 *
 * The new address gets the set-password link, so a change gives no access until someone opens that link.
 *
 * @since 11.5.0
 */
class NewAccountEmailChange {

	/**
	 * User meta that records when the account's email address was changed, so it can change only once.
	 */
	private const CHANGED_META_KEY = '_wc_new_account_email_changed';

	/**
	 * Nonce action. It starts with "woocommerce", so the nonce of a logged out visitor is tied to their session.
	 */
	private const NONCE_ACTION = 'woocommerce-change-new-account-email';

	/**
	 * Name of the form field that holds the nonce.
	 */
	private const NONCE_FIELD = 'woocommerce-change-new-account-email-nonce';

	/**
	 * Query argument that carries a refused change back to the form, because order received pages do not print notices.
	 */
	private const RESULT_ARG = 'new-account-email';

	/**
	 * How long after the account is created the shopper can see its address and change it, in seconds.
	 */
	private const WINDOW = HOUR_IN_SECONDS;

	/**
	 * Finds the new account this browser created.
	 *
	 * @var NewAccountSession
	 */
	private NewAccountSession $new_account_session;

	/**
	 * Checks whether the store sends the New account email.
	 *
	 * @var NewAccountEmailWarning
	 */
	private NewAccountEmailWarning $new_account_email;

	/**
	 * Tracks new accounts.
	 *
	 * @var NewAccounts
	 */
	private NewAccounts $new_accounts;

	/**
	 * Register hooks.
	 */
	public function __construct() {
		add_action( 'wp_loaded', array( $this, 'handle_change_request' ), 20 );
	}

	/**
	 * Initialize the class with its dependencies.
	 *
	 * @internal
	 *
	 * @param NewAccountSession      $new_account_session Finds the new account this browser created.
	 * @param NewAccountEmailWarning $new_account_email   Checks whether the store sends the New account email.
	 * @param NewAccounts            $new_accounts        Tracks new accounts.
	 */
	final public function init( NewAccountSession $new_account_session, NewAccountEmailWarning $new_account_email, NewAccounts $new_accounts ): void {
		$this->new_account_session = $new_account_session;
		$this->new_account_email   = $new_account_email;
		$this->new_accounts        = $new_accounts;
	}

	/**
	 * Get the account when this browser created it within the last hour and it is still new. Only then is it safe to
	 * show its email address, because this browser typed it.
	 *
	 * @since 11.5.0
	 *
	 * @param int $account_id Account ID.
	 * @return \WP_User|null
	 */
	public function get_recent_browser_account( int $account_id ): ?\WP_User {
		$user = $account_id > 0 ? get_userdata( $account_id ) : false;

		if ( ! $user instanceof \WP_User || time() - (int) strtotime( $user->user_registered . ' UTC' ) > self::WINDOW ) {
			return null;
		}

		return $this->new_account_session->is_browser_account( $user->ID ) ? $user : null;
	}

	/**
	 * Whether the shopper can change the email address of this browser's recent account.
	 *
	 * @since 11.5.0
	 *
	 * @param \WP_User $user Account from get_recent_browser_account().
	 * @return bool
	 */
	public function can_change_email( \WP_User $user ): bool {
		/**
		 * Filters whether a shopper can fix a mistyped email address after checkout created their account.
		 *
		 * Return false when customers do not log in with a WooCommerce password, for example with single sign-on.
		 *
		 * @since 11.5.0
		 *
		 * @param bool     $enabled Whether the change is allowed.
		 * @param \WP_User $user    New account.
		 */
		$enabled = apply_filters( 'woocommerce_new_account_email_change_enabled', true, $user );

		return true === $enabled
			&& $this->new_account_email->is_email_enabled()
			&& $this->new_accounts->is_shopper_account( $user )
			&& ! get_user_meta( $user->ID, self::CHANGED_META_KEY, true )
			// Unfiltered, so a plugin that hides cards from the list cannot hide them here.
			&& array() === \WC_Payment_Tokens::get_tokens(
				array(
					'user_id' => $user->ID,
					'limit'   => 1,
				)
			);
	}

	/**
	 * Get the form that changes the account's email address, as a toggle.
	 *
	 * @since 11.5.0
	 *
	 * @param \WP_User $user     Account from get_recent_browser_account().
	 * @param string   $redirect Page to return to after the change.
	 * @return string HTML.
	 */
	public function render_form( \WP_User $user, string $redirect ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks which message to show.
		$result = isset( $_GET[ self::RESULT_ARG ] ) ? sanitize_key( wp_unslash( $_GET[ self::RESULT_ARG ] ) ) : '';
		$error  = array(
			'invalid' => __( 'Please enter a different, valid email address.', 'woocommerce' ),
			'refused' => __( 'We can’t change the email address for this account. Please contact us for help.', 'woocommerce' ),
		)[ $result ] ?? '';

		$open       = '';
		$error_html = '';
		if ( '' !== $error ) {
			$open       = ' open';
			$error_html = '<p class="wc-account-created-confirmation__change-email-error" role="alert">' . esc_html( $error ) . '</p>';
		}

		// After a refusal the shopper needs the store's help, so the form does not show again.
		$form = '';
		if ( 'refused' !== $result ) {
			$form = '<form method="post">'
				. '<p><label for="wc-new-account-email">' . esc_html__( 'Correct email address', 'woocommerce' ) . '</label>'
				. '<input type="email" class="input-text" id="wc-new-account-email" name="new_account_email" autocomplete="email" required></p>'
				. '<input type="hidden" name="new_account_id" value="' . esc_attr( (string) $user->ID ) . '">'
				. '<input type="hidden" name="redirect" value="' . esc_url( $redirect ) . '">'
				. wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD, false, false )
				. '<p><button type="submit" class="button wp-element-button">' . esc_html__( 'Update email address', 'woocommerce' ) . '</button></p>'
				. '</form>';
		}

		return '<details class="wc-account-created-confirmation__change-email"' . $open . '>'
			. '<summary>' . esc_html__( 'Wrong email address?', 'woocommerce' ) . '</summary>'
			. $error_html
			. $form
			. '</details>';
	}

	/**
	 * Change the email address when the form is posted, then go back to the page it came from.
	 *
	 * @internal
	 */
	public function handle_change_request(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only checks which form was posted; the nonce is verified below.
		if ( ! isset( $_POST[ self::NONCE_FIELD ], $_POST['new_account_id'], $_POST['new_account_email'] ) ) {
			return;
		}

		$result = 'refused';
		if ( $this->new_account_session->is_same_origin_request() && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ) ), self::NONCE_ACTION ) ) {
			$new_email = is_string( $_POST['new_account_email'] ) ? sanitize_email( wp_unslash( $_POST['new_account_email'] ) ) : '';
			$result    = $this->change_email( absint( $_POST['new_account_id'] ), $new_email );
		}

		$redirect = isset( $_POST['redirect'] ) && is_string( $_POST['redirect'] ) ? wp_validate_redirect( esc_url_raw( wp_unslash( $_POST['redirect'] ) ) ) : '';
		$redirect = remove_query_arg( self::RESULT_ARG, '' === $redirect ? wc_get_page_permalink( 'myaccount' ) : $redirect );

		// The box shows the new address after a change, so only a refusal needs a message.
		wp_safe_redirect( '' === $result ? $redirect : add_query_arg( self::RESULT_ARG, $result, $redirect ) );
		exit;
	}

	/**
	 * Check the account and the address, and change the email address.
	 *
	 * @param int    $account_id Posted account ID.
	 * @param string $new_email  Posted email address.
	 * @return string "refused" or "invalid", or an empty string after the change.
	 */
	private function change_email( int $account_id, string $new_email ): string {
		$user = $this->get_recent_browser_account( $account_id );

		if ( null === $user || ! $this->can_change_email( $user ) ) {
			return 'refused';
		}

		// The users table holds 100 characters, and WordPress does not check the length before it saves.
		if ( ! is_email( $new_email ) || strlen( $new_email ) > 100 || 0 === strcasecmp( $new_email, $user->user_email ) ) {
			return 'invalid';
		}

		// Same reply as any other refusal, so the form does not say whether the address has an account. Adding the
		// meta as unique claims the one change before it happens, so a second post close behind is refused.
		if ( email_exists( $new_email ) || ! add_user_meta( $user->ID, self::CHANGED_META_KEY, time(), true ) ) {
			return 'refused';
		}

		$old_email = $user->user_email;

		// WordPress would email the old address, often a stranger's, and tell them the new one.
		add_filter( 'send_email_change_email', '__return_false' );
		try {
			$updated = wp_update_user(
				array(
					'ID'         => $user->ID,
					'user_email' => $new_email,
				)
			);
		} finally {
			remove_filter( 'send_email_change_email', '__return_false' );
		}

		if ( is_wp_error( $updated ) ) {
			// For example, another account took the address a moment ago. Nothing changed, so give the change back.
			delete_user_meta( $user->ID, self::CHANGED_META_KEY );
			return 'existing_user_email' === $updated->get_error_code() ? 'refused' : 'invalid';
		}

		$customer = new \WC_Customer( $user->ID );
		$customer->set_billing_email( $new_email );
		$customer->save();

		// Checkout fills in the session's address, so update it too.
		if ( WC()->customer instanceof \WC_Customer && 0 === WC()->customer->get_id() ) {
			WC()->customer->set_billing_email( $new_email );
			WC()->customer->save();
		}

		$orders = wc_get_orders(
			array(
				'customer_id'   => $user->ID,
				'billing_email' => $old_email,
				// Every order type and status with billing details, so subscriptions (for example "wc-active") and their
				// renewals do not keep the old address.
				'type'          => wc_get_order_types( 'order-meta-boxes' ),
				'status'        => 'all',
				'limit'         => -1,
			)
		);
		foreach ( is_array( $orders ) ? $orders : array() as $order ) {
			$order->set_billing_email( $new_email );
			/* translators: 1: old email address, 2: new email address */
			$order->add_order_note( sprintf( __( 'The customer changed the account and billing email address from %1$s to %2$s after checkout.', 'woocommerce' ), $old_email, $new_email ) );
			$order->save();
		}

		// A new set-password key also stops the link sent to the old address from working.
		WC()->mailer()->customer_new_account( $user->ID, array(), true );

		/**
		 * Fires after a shopper fixes the email address of the account checkout created for them.
		 *
		 * @since 11.5.0
		 *
		 * @param int    $user_id   Account ID.
		 * @param string $old_email Previous email address.
		 * @param string $new_email New email address.
		 */
		do_action( 'woocommerce_new_account_email_changed', $user->ID, $old_email, $new_email );

		return '';
	}
}
