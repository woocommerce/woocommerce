<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\Customers;

/**
 * Tells shoppers their new account was created and how to set its password.
 *
 * Shown on the order received page after an account was created at checkout or with the order confirmation
 * "Create account" block, and on My Account after registering there, so the message reads the same everywhere.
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
	 * Message context for the order received page.
	 */
	private const CONTEXT_ORDER_RECEIVED = 'order-received';

	/**
	 * Message context for My Account, after registering there.
	 */
	private const CONTEXT_MY_ACCOUNT = 'my-account';

	/**
	 * Message context for a download from the new account's order.
	 */
	private const CONTEXT_DOWNLOAD = 'download';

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
	 * Register hooks.
	 */
	public function __construct() {
		add_action( 'woocommerce_before_thankyou', array( $this, 'output_on_order_received' ) );
		add_action( 'woocommerce_before_customer_login_form', array( $this, 'output_after_registration' ) );
	}

	/**
	 * Initialize the class with its dependencies.
	 *
	 * @internal
	 *
	 * @param NewAccounts            $new_accounts Tracks new accounts.
	 * @param NewAccountEmailWarning $new_account_email   Checks whether the store sends the New account email.
	 */
	final public function init( NewAccounts $new_accounts, NewAccountEmailWarning $new_account_email ): void {
		$this->new_accounts      = $new_accounts;
		$this->new_account_email = $new_account_email;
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
			$customer = get_userdata( $order->get_customer_id() );
			$this->output( $customer ? $customer->user_email : '', self::CONTEXT_ORDER_RECEIVED );
		}
	}

	/**
	 * Output the confirmation above the My Account login and registration forms.
	 *
	 * @internal
	 */
	public function output_after_registration(): void {
		$session = WC()->session;
		$email   = $session instanceof \WC_Session ? (string) $session->get( self::SESSION_KEY, '' ) : '';

		if ( '' === $email ) {
			return;
		}

		$session->set( self::SESSION_KEY, null );

		// The shopper may have set the password from the email before this page loaded.
		$customer = get_user_by( 'email', $email );
		if ( $customer && ! get_user_option( 'default_password_nag', $customer->ID ) ) {
			return;
		}

		$this->output( $email, self::CONTEXT_MY_ACCOUNT );
	}

	/**
	 * Get the confirmation markup.
	 *
	 * @param string $email   Email address of the new account.
	 * @param string $context Where the confirmation shows: `order-received` or `my-account`.
	 * @return string
	 */
	public function render( string $email, string $context = self::CONTEXT_ORDER_RECEIVED ): string {
		$html = '<p class="wc-block-order-confirmation-create-account-success__title">' . esc_html__( 'Your account has been created.', 'woocommerce' ) . '</p>';
		foreach ( $this->filter_details( $this->get_details( $email ), $email, $context ) as $detail ) {
			$html .= '<p class="wc-block-order-confirmation-create-account-success__detail">' . $detail . '</p>';
		}

		return '<div class="wc-block-order-confirmation-create-account-success" id="create-account" role="status">' . $html . '</div>';
	}

	/**
	 * Get the confirmation as one line, for a notice on a page that cannot show the confirmation box.
	 *
	 * @param string $email Email address of the new account.
	 * @return string
	 */
	public function get_notice( string $email ): string {
		$details = $this->filter_details( $this->get_details( $email ), $email, self::CONTEXT_MY_ACCOUNT );

		return implode( ' ', array_merge( array( esc_html__( 'Your account has been created.', 'woocommerce' ) ), $details ) );
	}

	/**
	 * Get the message for a logged out visitor who opens a download from a new account's order.
	 *
	 * When downloads require login, the shopper has to set a password first, so the message says how.
	 *
	 * @param \WC_Order $order Order the download belongs to.
	 * @return string Empty when the order has no new account, or when a filter removes every line.
	 */
	public function get_download_notice( \WC_Order $order ): string {
		if ( ! $this->new_accounts->is_new_account_order( $order ) ) {
			return '';
		}

		if ( ! $this->new_account_email->is_email_enabled() ) {
			$details = array(
				sprintf(
					/* translators: 1: opening link tag to the lost password page, 2: closing link tag */
					esc_html__( 'To download your files, %1$sget a link to set your password%2$s.', 'woocommerce' ),
					'<a href="' . esc_url( wc_lostpassword_url() ) . '">',
					'</a>'
				),
			);
		} else {
			$details = array(
				esc_html__( 'To download your files, set your password first.', 'woocommerce' ),
				esc_html__( 'We emailed you a link when you created your account.', 'woocommerce' ),
				$this->get_new_link_prompt(),
			);
		}

		$customer = get_userdata( $order->get_customer_id() );

		return implode( ' ', $this->filter_details( $details, $customer ? $customer->user_email : '', self::CONTEXT_DOWNLOAD ) );
	}

	/**
	 * Get the lines that tell the shopper how to set the password.
	 *
	 * @param string $email Email address of the new account.
	 * @return string[]
	 */
	private function get_details( string $email ): array {
		if ( $this->new_account_email->is_email_enabled() ) {
			$details = array(
				sprintf(
					/* translators: %s: customer email address */
					esc_html__( 'Check %s for a link to set your password.', 'woocommerce' ),
					'<strong>' . esc_html( $email ) . '</strong>'
				),
				$this->get_new_link_prompt(),
			);
		} else {
			// The store does not send the New account email, so the shopper has to ask for a link.
			$details = array(
				sprintf(
					/* translators: 1: opening link tag to the lost password page, 2: closing link tag */
					esc_html__( 'To log in, %1$sget a link to set your password%2$s.', 'woocommerce' ),
					'<a href="' . esc_url( wc_lostpassword_url() ) . '">',
					'</a>'
				),
			);
		}

		return $details;
	}

	/**
	 * Let extensions replace the lines that tell the shopper how to set the password.
	 *
	 * @param string[] $details Default lines, as HTML.
	 * @param string   $email   Email address of the new account.
	 * @param string   $context Where the lines show.
	 * @return string[]
	 */
	private function filter_details( array $details, string $email, string $context ): array {
		/**
		 * Filters the lines that tell a shopper how to set the password for a new account.
		 *
		 * They follow "Your account has been created." on the order received and My Account pages. They also show when
		 * a logged out shopper opens a download from the order that created the account. Each line is HTML. Return an
		 * empty array to show no lines. For a download, the default "log in" message then shows instead.
		 *
		 * @since 11.5.0
		 *
		 * @param string[] $details Lines to show, as HTML.
		 * @param string   $email   Email address of the new account.
		 * @param string   $context Where the lines show: `order-received`, `my-account` or `download`.
		 */
		$filtered = apply_filters( 'woocommerce_new_account_password_instructions', $details, $email, $context );

		if ( ! is_array( $filtered ) ) {
			return $details;
		}

		return array_values( array_map( 'wp_kses_post', array_filter( $filtered, 'is_string' ) ) );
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
	 * @param string $email   Email address of the new account.
	 * @param string $context Where the confirmation shows: `order-received` or `my-account`.
	 */
	private function output( string $email, string $context ): void {
		wp_enqueue_style( self::STYLE_HANDLE );

		echo '<div class="wc-block-order-confirmation-create-account wc-account-created-confirmation">' . $this->render( $email, $context ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render() escapes its output.
	}
}
