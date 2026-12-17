<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\Customers;

/**
 * Tells shoppers their new account was created and how to set its password.
 *
 * Shown on the order received page after an account was created at checkout or with the order confirmation
 * "Create account" block, and on the My Account login form after registering there or while this browser has a new
 * account, so the message reads the same everywhere.
 *
 * @since 11.5.0
 */
class AccountCreatedConfirmation {

	/**
	 * Style handle of the order confirmation "Create account" block, which styles the confirmation box.
	 */
	private const STYLE_HANDLE = 'wc-blocks-style-order-confirmation-create-account';

	/**
	 * Session key that keeps the email address of the account registered from My Account until the confirmation shows.
	 */
	private const SESSION_KEY = 'account_created_email';

	/**
	 * Tracks new accounts.
	 *
	 * @var NewAccounts
	 */
	private NewAccounts $new_accounts;

	/**
	 * Checks whether the store sends the New account email.
	 *
	 * @var NewAccountEmailWarning
	 */
	private NewAccountEmailWarning $new_account_email;

	/**
	 * Finds the new account this browser created.
	 *
	 * @var NewAccountSession
	 */
	private NewAccountSession $new_account_session;

	/**
	 * Lets the shopper fix a mistyped email address.
	 *
	 * @var NewAccountEmailChange
	 */
	private NewAccountEmailChange $email_change;

	/**
	 * Register hooks.
	 */
	public function __construct() {
		add_action( 'woocommerce_before_thankyou', array( $this, 'output_on_order_received' ) );
		add_action( 'woocommerce_before_customer_login_form', array( $this, 'output_on_login_form' ) );
	}

	/**
	 * Initialize the class with its dependencies.
	 *
	 * @internal
	 *
	 * @param NewAccounts            $new_accounts        Tracks new accounts.
	 * @param NewAccountEmailWarning $new_account_email   Checks whether the store sends the New account email.
	 * @param NewAccountSession      $new_account_session Finds the new account this browser created.
	 * @param NewAccountEmailChange  $email_change        Lets the shopper fix a mistyped email address.
	 */
	final public function init( NewAccounts $new_accounts, NewAccountEmailWarning $new_account_email, NewAccountSession $new_account_session, NewAccountEmailChange $email_change ): void {
		$this->new_accounts        = $new_accounts;
		$this->new_account_email   = $new_account_email;
		$this->new_account_session = $new_account_session;
		$this->email_change        = $email_change;
	}

	/**
	 * Show the confirmation above the My Account forms on the next page, after the shopper registers there.
	 *
	 * @param string $email Email address of the new account.
	 */
	public function show_after_registration( string $email ): void {
		if ( WC()->session instanceof \WC_Session ) {
			WC()->session->set( self::SESSION_KEY, $email );
		}
	}

	/**
	 * Output the confirmation on the order received page while the order's account is still new.
	 *
	 * @internal
	 *
	 * @param mixed $order_id Order ID.
	 */
	public function output_on_order_received( $order_id ): void {
		$order = wc_get_order( absint( $order_id ) );

		if ( $order instanceof \WC_Order && $this->new_accounts->is_new_account_order( $order ) ) {
			$this->output( $order->get_customer_id(), $order->get_checkout_order_received_url() );
		}
	}

	/**
	 * Output the confirmation above the My Account login and registration forms, after the shopper registers there, or
	 * while this browser has a new account from checkout. A shopper who comes back to log in then knows a link is waiting.
	 *
	 * @internal
	 */
	public function output_on_login_form(): void {
		if ( $this->take_registered_without_password() ) {
			$this->output();
			return;
		}

		$account_id = $this->new_account_session->get_new_account_id();
		if ( $account_id > 0 ) {
			$this->output( $account_id, wc_get_page_permalink( 'myaccount' ) );
		}
	}

	/**
	 * Whether the shopper just registered from My Account and has not set the password yet. Clears the note, so the
	 * confirmation shows once.
	 *
	 * @return bool
	 */
	private function take_registered_without_password(): bool {
		$session = WC()->session;
		$email   = $session instanceof \WC_Session ? (string) $session->get( self::SESSION_KEY, '' ) : '';

		if ( '' === $email ) {
			return false;
		}

		$session->set( self::SESSION_KEY, null );

		// The shopper may have set the password from the email before this page loaded.
		$customer = get_user_by( 'email', $email );

		return ! $customer || (bool) get_user_option( 'default_password_nag', $customer->ID );
	}

	/**
	 * Get the confirmation markup.
	 *
	 * The browser that created the account sees the address the link went to for the first hour, so a typo stands out,
	 * and can fix it once. Everyone else sees the message without the address.
	 *
	 * @param int    $account_id Account the message is about, or 0 when it is not known.
	 * @param string $redirect   Page to return to after the email address changes.
	 * @return string
	 */
	public function render( int $account_id = 0, string $redirect = '' ): string {
		$account      = $this->email_change->get_recent_browser_account( $account_id );
		$html         = '<p class="wc-block-order-confirmation-create-account-success__title">' . esc_html__( 'Your account has been created.', 'woocommerce' ) . '</p>';
		$instructions = $this->get_login_instructions( $account ? $account->user_email : '' );
		if ( '' !== $instructions ) {
			$html .= '<p class="wc-block-order-confirmation-create-account-success__detail">' . $instructions . '</p>';
		}

		$box = '<div class="wc-block-order-confirmation-create-account-success" id="create-account" role="status">' . $html . '</div>';

		if ( $account && '' !== $redirect && $this->email_change->can_change_email( $account ) ) {
			$box .= $this->email_change->render_form( $account, $redirect );
		}

		return $box;
	}

	/**
	 * Get the confirmation as one line, for a notice on a page that cannot show the confirmation box.
	 *
	 * @return string
	 */
	public function get_notice(): string {
		return $this->with_login_instructions( esc_html__( 'Your account has been created.', 'woocommerce' ) );
	}

	/**
	 * Get the message for a logged out visitor who opens a download from a new account's order.
	 *
	 * When downloads require login, the shopper has to set a password first, so the message says how.
	 *
	 * @param \WC_Order $order Order the download belongs to.
	 * @return string Empty when the order has no new account.
	 */
	public function get_download_notice( \WC_Order $order ): string {
		if ( ! $this->new_accounts->is_new_account_order( $order ) ) {
			return '';
		}

		return $this->with_login_instructions( esc_html__( 'You must be logged in to download files.', 'woocommerce' ) );
	}

	/**
	 * Add the login instructions after a message, when there are any.
	 *
	 * @param string $message Escaped message.
	 * @return string
	 */
	private function with_login_instructions( string $message ): string {
		$instructions = $this->get_login_instructions();

		return '' === $instructions ? $message : $message . ' ' . $instructions;
	}

	/**
	 * Get the text that tells the shopper how to log in to the new account.
	 *
	 * @param string $email Address the link went to, when the shopper may see it, or an empty string.
	 * @return string HTML, or an empty string when a filter hides the instructions.
	 */
	private function get_login_instructions( string $email = '' ): string {
		if ( $this->new_account_email->is_email_enabled() ) {
			if ( '' === $email ) {
				$sent_to = esc_html__( 'Check your email for a link to set your password.', 'woocommerce' );
			} else {
				/* translators: %s: email address */
				$sent_to = sprintf( esc_html__( 'We sent a link to set your password to %s.', 'woocommerce' ), '<strong>' . esc_html( $email ) . '</strong>' );
			}
			$instructions = $sent_to . ' ' . $this->get_new_link_prompt();
		} else {
			// The store does not send the New account email, so the shopper has to ask for a link.
			$instructions = sprintf(
				/* translators: 1: opening link tag to the lost password page, 2: closing link tag */
				esc_html__( 'To log in, %1$sget a link to set your password%2$s.', 'woocommerce' ),
				'<a href="' . esc_url( wc_lostpassword_url() ) . '">',
				'</a>'
			);
		}

		/**
		 * Filters the text that tells a shopper how to log in to the account they just created.
		 *
		 * It follows "Your account has been created." on the order received and My Account pages, and "You must be
		 * logged in to download files." when a download needs a login. Return false to show no instructions, for example
		 * when the store logs customers in another way.
		 *
		 * @since 11.5.0
		 *
		 * @param string $instructions Instructions, as HTML.
		 */
		$filtered = apply_filters( 'woocommerce_new_account_login_instructions', $instructions );

		if ( false === $filtered ) {
			return '';
		}

		return is_string( $filtered ) ? wp_kses_post( $filtered ) : $instructions;
	}

	/**
	 * Get the line that links to the page for requesting a new set-password email.
	 *
	 * @return string
	 */
	private function get_new_link_prompt(): string {
		return sprintf(
			/* translators: %s: link to request a new set-password email */
			esc_html__( 'Didn’t receive it? %s', 'woocommerce' ),
			'<a href="' . esc_url( wc_lostpassword_url() ) . '">' . esc_html__( 'Get a new link', 'woocommerce' ) . '</a>'
		);
	}

	/**
	 * Output the confirmation box.
	 *
	 * @param int    $account_id Account the message is about, or 0 when it is not known.
	 * @param string $redirect   Page to return to after the email address changes.
	 */
	private function output( int $account_id = 0, string $redirect = '' ): void {
		wp_enqueue_style( self::STYLE_HANDLE );

		echo '<div class="wc-block-order-confirmation-create-account wc-account-created-confirmation">' . $this->render( $account_id, $redirect ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render() escapes its output.
	}
}
