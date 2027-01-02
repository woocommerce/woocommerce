<?php
/**
 * Handle frontend forms.
 *
 * @package WooCommerce\Classes\
 */

use Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields;
use Automattic\WooCommerce\Blocks\Package;
use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Enums\PaymentGatewayFeature;
use Automattic\WooCommerce\Enums\ProductType;
use Automattic\WooCommerce\Internal\Utilities\Users;
use Automattic\WooCommerce\StoreApi\Utilities\OrderController;

defined( 'ABSPATH' ) || exit;

/**
 * WC_Form_Handler class.
 */
class WC_Form_Handler {

	/**
	 * User meta key tracking the last time the set-password link was resent. Used to rate-limit resends.
	 */
	const SET_PASSWORD_RESEND_META = '_wc_set_password_resend_at';

	/**
	 * Minimum seconds between back-to-back set-password resend requests.
	 */
	const SET_PASSWORD_RESEND_RATE_LIMIT_SECONDS = 60;

	/**
	 * IDs of orders whose cancellation requests cancel_order() handled without an explicit redirect in this request, as keys.
	 *
	 * @var array<int, true>
	 */
	private static $handled_cancel_order_ids = array();

	/**
	 * Whether redirect_after_cancel_order() should redirect once wp_loaded finishes.
	 *
	 * @var bool
	 */
	private static $cancel_order_redirect_pending = false;

	/**
	 * Whether add_expired_form_notice() has already passed its notice to wc_add_notice() in this request.
	 *
	 * @var bool
	 */
	private static $expired_form_notice_added = false;

	/**
	 * Hook in methods.
	 */
	public static function init() {
		add_filter( 'wp_headers', array( __CLASS__, 'set_reset_password_bridge_headers' ), 10 );
		add_action( 'template_redirect', array( __CLASS__, 'redirect_reset_password_link' ) );
		add_action( 'template_redirect', array( __CLASS__, 'resend_set_password' ) );
		add_action( 'template_redirect', array( __CLASS__, 'save_address' ) );
		add_action( 'template_redirect', array( __CLASS__, 'copy_address' ) );
		add_action( 'template_redirect', array( __CLASS__, 'save_account_details' ) );
		add_action( 'wp_loaded', array( __CLASS__, 'checkout_action' ), 20 );
		add_action( 'wp_loaded', array( __CLASS__, 'process_login' ), 20 );
		add_action( 'wp_loaded', array( __CLASS__, 'process_registration' ), 20 );
		add_action( 'wp_loaded', array( __CLASS__, 'process_lost_password' ), 20 );
		add_action( 'wp_loaded', array( __CLASS__, 'process_reset_password' ), 20 );
		add_action( 'wp_loaded', array( __CLASS__, 'cancel_order' ), 20 );
		add_action( 'wp_loaded', array( __CLASS__, 'redirect_after_cancel_order' ), PHP_INT_MAX );
		add_action( 'wp_loaded', array( __CLASS__, 'update_cart_action' ), 20 );
		add_action( 'wp_loaded', array( __CLASS__, 'add_to_cart_action' ), 20 );
		add_filter( 'redirect_canonical', array( __CLASS__, 'remove_add_to_cart_from_canonical_redirect' ), 10, 2 );

		// May need $wp global to access query vars.
		add_action( 'wp', array( __CLASS__, 'pay_action' ), 20 );
		add_action( 'wp', array( __CLASS__, 'add_payment_method_action' ), 20 );
		add_action( 'wp', array( __CLASS__, 'delete_payment_method_action' ), 20 );
		add_action( 'wp', array( __CLASS__, 'set_default_payment_method_action' ), 20 );
	}

	/**
	 * Prevent storage and referrer disclosure of password-reset bridge handles.
	 *
	 * @since 11.2.0
	 * @internal
	 *
	 * @param array<string, string> $headers Response headers.
	 * @return array<string, string> Filtered response headers.
	 */
	public static function set_reset_password_bridge_headers( $headers ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( empty( $_GET['reset-token'] ) || empty( $_GET['show-reset-form'] ) ) {
			return $headers;
		}

		$bridge_handle = wc_clean( wp_unslash( $_GET['reset-token'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! WC_Shortcode_My_Account::is_password_reset_bridge_handle( $bridge_handle ) || ! is_account_page() ) {
			return $headers;
		}

		WC_Cache_Helper::set_nocache_constants();
		$headers = array_merge( $headers, wp_get_nocache_headers() );

		/*
		 * WC_Cache_Helper::prevent_caching() drops no-store for logged-out visitors to preserve
		 * bfcache, and wp_get_nocache_headers() is filterable. Spell the directives out so a page
		 * carrying a reset credential is never stored, whatever those two decided.
		 */
		$headers['Cache-Control']   = 'no-cache, no-store, must-revalidate, max-age=0, private';
		$headers['Referrer-Policy'] = 'no-referrer';

		return $headers;
	}

	/**
	 * Remove key and user ID (or user login, as a fallback) from query string, set cookie, and redirect to account page to show the form.
	 */
	public static function redirect_reset_password_link() {
		if ( is_account_page() && isset( $_GET['key'] ) && is_string( $_GET['key'] ) && ( isset( $_GET['id'] ) || isset( $_GET['login'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended

			// If available, get $user_id from query string parameter for fallback purposes.
			if ( isset( $_GET['login'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$user    = get_user_by( 'login', sanitize_user( wp_unslash( $_GET['login'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$user_id = $user ? $user->ID : 0;
			} else {
				$user_id = absint( $_GET['id'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$user    = get_userdata( $user_id );
			}

			// If the reset token is not for the current user, ignore the reset request (don't redirect).
			$logged_in_user_id = get_current_user_id();
			if ( $logged_in_user_id && $logged_in_user_id !== $user_id ) {
				wc_add_notice( __( 'This password reset key is for a different user account. Please log out and try again.', 'woocommerce' ), 'error' );
				return;
			}

			$action        = isset( $_GET['action'] ) ? sanitize_text_field( wp_unslash( $_GET['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$reset_key     = wp_unslash( $_GET['key'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$value         = sprintf( '%d:%s', $user_id, $reset_key );
			$redirect_args = array(
				'show-reset-form' => 'true',
				'action'          => $action,
			);

			$validated_user = $user ? check_password_reset_key( $reset_key, $user->user_login ) : null;
			$bridge_token   = WC_Shortcode_My_Account::create_password_reset_bridge_token( $validated_user );

			if ( $bridge_token ) {
				$redirect_args['reset-token'] = $bridge_token;
			}

			WC_Shortcode_My_Account::set_reset_password_cookie( $value );
			nocache_headers();
			wp_safe_redirect( add_query_arg( $redirect_args, wc_lostpassword_url() ) );
			exit;
		}
	}

	/**
	 * Resend the change-password link to a logged-in customer who still has a temporary password.
	 *
	 * Triggered by the temporary-password notice on the My Account pages. Generates a fresh
	 * password-reset key for the current user and dispatches the reset-password email, mirroring
	 * the lost-password flow but for the already-authenticated user.
	 *
	 * @since 11.0.0
	 */
	public static function resend_set_password(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['wc-resend-set-password'] ) || ! is_user_logged_in() ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$nonce_value = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';

		if ( ! wp_verify_nonce( $nonce_value, 'wc-resend-set-password' ) ) {
			return;
		}

		$user     = wp_get_current_user();
		$redirect = wc_get_page_permalink( 'myaccount' );

		// Rate-limit resends so the button can't be used to spam the customer's inbox.
		$last_sent_at = (int) get_user_meta( $user->ID, self::SET_PASSWORD_RESEND_META, true );
		if ( $last_sent_at > 0 && ( time() - $last_sent_at ) < self::SET_PASSWORD_RESEND_RATE_LIMIT_SECONDS ) {
			wc_add_notice( __( 'Please wait a moment before requesting another link to change your password.', 'woocommerce' ), 'notice' );
			wp_safe_redirect( $redirect );
			exit;
		}

		$key = get_password_reset_key( $user );

		if ( is_wp_error( $key ) ) {
			wc_add_notice( __( 'Sorry, we were unable to resend the link. Please try again.', 'woocommerce' ), 'error' );
		} else {
			// Persist the rate-limit timestamp before dispatching so two near-simultaneous requests can't both pass.
			// This timestamp also suppresses the temporary-password notice during the cooldown — see
			// WC_Shortcode_My_Account::my_account_add_notices() — so the confirmation below isn't contradicted.
			update_user_meta( $user->ID, self::SET_PASSWORD_RESEND_META, (string) time() );
			// Load email classes so the reset-password notification has a listener.
			WC()->mailer();
			// phpcs:ignore WooCommerce.Commenting.CommentHooks -- Re-fires woocommerce_reset_password_notification, documented in WC_Shortcode_My_Account::retrieve_password().
			do_action( 'woocommerce_reset_password_notification', $user->user_login, $key );
			wc_add_notice( __( 'We have emailed you a new link to change your password.', 'woocommerce' ) );
		}

		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Save and and update a billing or shipping address if the
	 * form was submitted through the user account page.
	 */
	public static function save_address() {
		global $wp;

		$nonce_value = wc_get_var( $_REQUEST['woocommerce-edit-address-nonce'], wc_get_var( $_REQUEST['_wpnonce'], '' ) ); // @codingStandardsIgnoreLine.

		if ( ! wp_verify_nonce( $nonce_value, 'woocommerce-edit_address' ) ) {
			return;
		}

		if ( empty( $_POST['action'] ) || 'edit_address' !== $_POST['action'] ) {
			return;
		}

		wc_nocache_headers();

		$user_id = get_current_user_id();

		if ( $user_id <= 0 ) {
			return;
		}

		$customer = new WC_Customer( $user_id );

		if ( ! $customer ) {
			return;
		}

		$address_type = isset( $wp->query_vars['edit-address'] ) ? wc_edit_address_i18n( sanitize_title( $wp->query_vars['edit-address'] ), true ) : 'billing';

		if ( ! isset( $_POST[ $address_type . '_country' ] ) ) {
			return;
		}

		$address = WC()->countries->get_address_fields( wc_clean( wp_unslash( $_POST[ $address_type . '_country' ] ) ), $address_type . '_' );

		foreach ( $address as $key => $field ) {
			if ( ! isset( $field['type'] ) ) {
				$field['type'] = 'text';
			}

			// Get Value.
			if ( 'checkbox' === $field['type'] ) {
				$value = (int) isset( $_POST[ $key ] );
			} else {
				$value = isset( $_POST[ $key ] ) ? wc_clean( wp_unslash( $_POST[ $key ] ) ) : '';
			}

			// Hook to allow modification of value.
			$value = apply_filters( 'woocommerce_process_myaccount_field_' . $key, $value );

			// Validation: Required fields.
			if ( ! empty( $field['required'] ) && true !== ( $field['hidden'] ?? false ) && empty( $value ) ) {
				/* translators: %s: Field name. */
				wc_add_notice( sprintf( __( '%s is a required field.', 'woocommerce' ), $field['label'] ), 'error', array( 'id' => $key ) );
			}

			if ( ! empty( $value ) ) {
				$value = self::validate_address_field_value( $value, $field, wc_clean( wp_unslash( $_POST[ $address_type . '_country' ] ) ) );
			}

			try {
				// Set prop in customer object.
				if ( is_callable( array( $customer, "set_$key" ) ) ) {
					$customer->{"set_$key"}( $value );
				} else {
					$customer->update_meta_data( $key, $value );
				}
			} catch ( WC_Data_Exception $e ) {
				// Set notices. Ignore invalid billing email, since is already validated.
				if ( 'customer_invalid_billing_email' !== $e->getErrorCode() ) {
					wc_add_notice( $e->getMessage(), 'error' );
				}
			}
		}

		/**
		 * Hook: woocommerce_after_save_address_validation.
		 *
		 * Allow developers to add custom validation logic and throw an error to prevent save.
		 *
		 * @since 3.6.0
		 * @param int         $user_id User ID being saved.
		 * @param string      $address_type Type of address; 'billing' or 'shipping'.
		 * @param array       $address The address fields.
		 * @param WC_Customer $customer The customer object being saved.
		 */
		do_action( 'woocommerce_after_save_address_validation', $user_id, $address_type, $address, $customer );

		if ( 0 < wc_notice_count( 'error' ) ) {
			return;
		}

		$customer->save();

		/**
		 * Hook: woocommerce_customer_save_address.
		 *
		 * Fires after a customer address has been saved.
		 *
		 * @since 3.6.0
		 * @param int    $user_id User ID being saved.
		 * @param string $address_type Type of address; 'billing' or 'shipping'.
		 * @param array  $address The address fields. Since 9.8.0.
		 * @param WC_Customer $customer The customer object being saved. Since 9.8.0.
		 */
		do_action( 'woocommerce_customer_save_address', $user_id, $address_type, $address, $customer );

		if ( 0 < wc_notice_count( 'error' ) ) {
			return;
		}

		wc_add_notice( __( 'Address changed successfully.', 'woocommerce' ) );
		wp_safe_redirect( wc_get_endpoint_url( 'edit-address', '', wc_get_page_permalink( 'myaccount' ) ) );
		exit;
	}

	/**
	 * Apply an address field's validation rules to a value, adding an error notice for each rule it fails.
	 *
	 * @param mixed $value   Field value.
	 * @param array $field   Field definition from WC_Countries::get_address_fields().
	 * @param mixed $country Country code of the address.
	 * @return mixed The value, formatted by the postcode, phone and email rules.
	 */
	private static function validate_address_field_value( $value, $field, $country ) {
		if ( empty( $field['validate'] ) || ! is_array( $field['validate'] ) ) {
			return $value;
		}

		foreach ( $field['validate'] as $rule ) {
			switch ( $rule ) {
				case 'postcode':
					$value = wc_format_postcode( $value, $country );

					if ( '' !== $value && ! WC_Validation::is_postcode( $value, $country ) ) {
						switch ( $country ) {
							case 'IE':
								$postcode_validation_notice = __( 'Please enter a valid Eircode.', 'woocommerce' );
								break;
							default:
								$postcode_validation_notice = __( 'Please enter a valid postcode / ZIP.', 'woocommerce' );
						}
						wc_add_notice( $postcode_validation_notice, 'error' );
					}
					break;
				case 'phone':
					// Strip before validating, so a customer is not rejected over
					// characters they cannot see. A value that is nothing but those
					// characters is not a phone number.
					$value = wc_remove_non_displayable_chars( (string) $value );
					if ( '' === $value || ! WC_Validation::is_phone( $value, is_string( $country ) ? $country : '' ) ) {
						/* translators: %s: Phone number. */
						wc_add_notice( sprintf( __( '%s is not a valid phone number.', 'woocommerce' ), '<strong>' . $field['label'] . '</strong>' ), 'error' );
					}
					break;
				case 'email':
					$value = strtolower( $value );

					if ( ! is_email( $value ) ) {
						/* translators: %s: Email address. */
						wc_add_notice( sprintf( __( '%s is not a valid email address.', 'woocommerce' ), '<strong>' . $field['label'] . '</strong>' ), 'error' );
					}
					break;
			}
		}

		return $value;
	}

	/**
	 * Get the URL that copies the customer's other saved address into an empty address type.
	 *
	 * @since 11.4.0
	 *
	 * @param string $address_type Address type to copy into; 'billing' or 'shipping'.
	 * @return string
	 */
	public static function get_copy_address_url( $address_type ) {
		$address_type = sanitize_key( $address_type );

		return wp_nonce_url(
			add_query_arg( 'copy-address', $address_type, wc_get_endpoint_url( 'edit-address', '', wc_get_page_permalink( 'myaccount' ) ) ),
			'woocommerce-copy-address-' . $address_type
		);
	}

	/**
	 * Get the address type to fill an empty edit address form from, after a copy that couldn't be saved as is.
	 *
	 * Nothing is saved until the customer submits the form, which has its own nonce, and it only shows the
	 * current customer's own addresses, so this read-only request needs no nonce.
	 *
	 * @since 11.4.0
	 * @internal For use by WooCommerce only.
	 *
	 * @param string $address_type Address type being edited; 'billing' or 'shipping'.
	 * @return string The other address type, or an empty string when the form keeps its saved values.
	 */
	public static function get_copy_address_form_source( $address_type ) {
		$source_type = isset( $_GET['copy-address-from'] ) ? sanitize_key( wp_unslash( $_GET['copy-address-from'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only, see the description above.

		if ( '' === $source_type || self::get_copy_address_source_type( $address_type ) !== $source_type ) {
			return '';
		}

		if ( ! self::can_copy_address( $address_type, $source_type, get_current_user_id() ) ) {
			return '';
		}

		$source_country = ( new WC_Customer( get_current_user_id() ) )->{"get_{$source_type}_country"}( 'edit' );

		if ( ! self::is_copy_address_country_allowed( $address_type, $source_country ) ) {
			return '';
		}

		return $source_type;
	}

	/**
	 * Check that a copied address's country is available for the address type it is copied into.
	 *
	 * @param string $target_type Address type being filled.
	 * @param string $country     Country code of the copied address.
	 * @return bool
	 */
	private static function is_copy_address_country_allowed( string $target_type, string $country ): bool {
		$countries = 'shipping' === $target_type ? WC()->countries->get_shipping_countries() : WC()->countries->get_allowed_countries();

		return array_key_exists( $country, $countries );
	}

	/**
	 * Get the address type that a copy into the given address type reads from.
	 *
	 * @param mixed $target_type Address type being filled.
	 * @return string 'shipping' for 'billing', 'billing' for 'shipping', or an empty string for any other value.
	 */
	private static function get_copy_address_source_type( $target_type ): string {
		$source_types = array(
			'billing'  => 'shipping',
			'shipping' => 'billing',
		);

		return is_string( $target_type ) ? ( $source_types[ $target_type ] ?? '' ) : '';
	}

	/**
	 * Check that the target address is empty and the source address is saved, so a copy can't overwrite an address.
	 *
	 * @param string $target_type Address type being filled.
	 * @param string $source_type Address type being copied.
	 * @param int    $user_id     Customer ID.
	 * @return bool
	 */
	private static function can_copy_address( string $target_type, string $source_type, int $user_id ): bool {
		return ! wc_get_account_formatted_address( $target_type, $user_id ) && wc_get_account_formatted_address( $source_type, $user_id );
	}

	/**
	 * Copy the saved billing address into an empty shipping address, or vice versa, from the My Account addresses page.
	 *
	 * The target address is only written when it has not been set up yet, so a stale link cannot overwrite an address.
	 *
	 * @since 11.4.0
	 *
	 * @return void
	 */
	public static function copy_address() {
		if ( ! isset( $_GET['copy-address'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The nonce is verified below.
			return;
		}

		$user_id = get_current_user_id();

		if ( $user_id <= 0 ) {
			return;
		}

		wc_nocache_headers();

		// Browsers and link preloaders mark prefetch requests with these headers. A non-2xx response makes them discard it.
		$purpose = wc_clean( wp_unslash( $_SERVER['HTTP_SEC_PURPOSE'] ?? $_SERVER['HTTP_PURPOSE'] ?? $_SERVER['HTTP_X_PURPOSE'] ?? $_SERVER['HTTP_X_MOZ'] ?? '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized with wc_clean().

		if ( is_string( $purpose ) && false !== stripos( $purpose, 'prefetch' ) ) {
			wp_die( esc_html__( 'The address could not be copied. Please try again.', 'woocommerce' ), '', array( 'response' => 503 ) );
		}

		$target_type  = sanitize_key( wp_unslash( $_GET['copy-address'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The nonce is verified below.
		$source_type  = self::get_copy_address_source_type( $target_type );
		$redirect_url = wc_get_endpoint_url( 'edit-address', '', wc_get_page_permalink( 'myaccount' ) );
		$nonce_value  = isset( $_REQUEST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['_wpnonce'] ) ) : '';

		if ( '' === $source_type ) {
			wc_add_notice( __( 'The address could not be copied. Please try again.', 'woocommerce' ), 'error' );
			wp_safe_redirect( $redirect_url );
			exit;
		}

		if ( ! wp_verify_nonce( $nonce_value, 'woocommerce-copy-address-' . $target_type ) ) {
			wc_add_notice( __( 'The address could not be copied because the link you followed may have expired. Please try again.', 'woocommerce' ), 'error' );
			wp_safe_redirect( $redirect_url );
			exit;
		}

		if ( ! self::can_copy_address( $target_type, $source_type, $user_id ) ) {
			wp_safe_redirect( $redirect_url );
			exit;
		}

		$customer       = new WC_Customer( $user_id );
		$source_country = 'billing' === $source_type ? $customer->get_billing_country( 'edit' ) : $customer->get_shipping_country( 'edit' );

		if ( ! self::is_copy_address_country_allowed( $target_type, $source_country ) ) {
			wc_add_notice( __( 'This address uses a country that is not available for the other address type. Please add the address manually.', 'woocommerce' ), 'error' );
			wp_safe_redirect( $redirect_url );
			exit;
		}

		$address = WC()->countries->get_address_fields( $source_country, $target_type . '_' );

		foreach ( $address as $target_key => $field ) {
			$source_key = $source_type . substr( $target_key, strlen( $target_type ) );
			$getter     = "get_{$source_key}";
			$setter     = "set_{$target_key}";
			// Read stored values, so getter filters are not saved into the other address.
			$value = is_callable( array( $customer, $getter ) ) ? $customer->{$getter}( 'edit' ) : $customer->get_meta( $source_key, true, 'edit' );

			// Keep what the target address already has, such as a billing email or phone, when the copied address has none.
			if ( '' === $value ) {
				$target_getter = "get_{$target_key}";
				$value         = is_callable( array( $customer, $target_getter ) ) ? $customer->{$target_getter}( 'edit' ) : $customer->get_meta( $target_key, true, 'edit' );
			}

			// Shipping has no email field, so fall back to the account email like the edit address form does.
			if ( 'billing_email' === $target_key && ! $value ) {
				$value = $customer->get_email( 'edit' );
			}

			// The other address type can require fields the copied address doesn't have, such as a billing phone.
			if ( ! empty( $field['required'] ) && true !== ( $field['hidden'] ?? false ) && empty( $value ) ) {
				/* translators: %s: Field name. */
				wc_add_notice( sprintf( __( '%s is a required field.', 'woocommerce' ), $field['label'] ), 'error', array( 'id' => $target_key ) );
			}

			if ( ! empty( $value ) ) {
				$value = self::validate_address_field_value( $value, $field, $source_country );
			}

			try {
				if ( is_callable( array( $customer, $setter ) ) ) {
					$customer->{$setter}( $value );
				} else {
					$customer->update_meta_data( $target_key, $value );
				}
			} catch ( WC_Data_Exception $e ) {
				wc_add_notice( $e->getMessage(), 'error' );
			}
		}

		$checkout_fields = Package::container()->get( CheckoutFields::class );
		$field_values    = array();

		foreach ( array_keys( $checkout_fields->get_fields_for_location( 'address' ) ) as $field_key ) {
			$value                      = $checkout_fields->get_field_from_object( $field_key, $customer, $source_type, false );
			$field_values[ $field_key ] = '' === $value ? $checkout_fields->get_field_from_object( $field_key, $customer, $target_type, false ) : $value;
		}

		// Validate the additional fields against the target address, like the edit address form does.
		$errors         = new WP_Error();
		$persist_fields = $checkout_fields->get_valid_customer_field_values( $customer, $field_values, $field_values, 'address', $target_type, $errors );
		$errors->merge_from( $checkout_fields->validate_fields_for_location( $field_values, 'address', $target_type ) );

		foreach ( $errors->get_error_messages() as $error_message ) {
			wc_add_notice( $error_message, 'error' );
		}

		// Set the additional fields before the action below, so it sees the whole copied address. Nothing is saved on errors.
		foreach ( $persist_fields as $field_key => $value ) {
			$checkout_fields->persist_field_for_customer( $field_key, $value, $customer, $target_type );
		}

		/**
		 * Fires before a customer's copied address is saved, so extensions can stop the save by adding an error notice.
		 *
		 * There's no submitted form, so read the copied values from the customer instead of the request. A stopped copy
		 * opens the edit address form filled with the copied address, and saving it runs woocommerce_after_save_address_validation.
		 *
		 * @since 11.4.0
		 *
		 * @param int         $user_id     User ID being saved.
		 * @param string      $target_type Address type being written; 'billing' or 'shipping'.
		 * @param string      $source_type Address type being copied; 'billing' or 'shipping'.
		 * @param WC_Customer $customer    The customer, with the copied address set but not saved.
		 */
		do_action( 'woocommerce_before_copy_address_save', $user_id, $target_type, $source_type, $customer );

		// Open the edit form filled with the copied address instead, so the customer only fixes what the errors point to.
		if ( 0 < wc_notice_count( 'error' ) ) {
			wc_add_notice( __( 'Review the copied address below, then save it.', 'woocommerce' ), 'notice' );
			wp_safe_redirect( add_query_arg( 'copy-address-from', $source_type, wc_get_endpoint_url( 'edit-address', $target_type, wc_get_page_permalink( 'myaccount' ) ) ) );
			exit;
		}

		$customer->save();

		/**
		 * Fires after a customer copies one of their saved addresses into the other address type from My Account.
		 *
		 * @since 11.4.0
		 *
		 * @param int         $user_id     User ID being saved.
		 * @param string      $target_type Address type that was written; 'billing' or 'shipping'.
		 * @param string      $source_type Address type that was copied from; 'billing' or 'shipping'.
		 * @param WC_Customer $customer    The customer object that was saved.
		 */
		do_action( 'woocommerce_customer_copy_address', $user_id, $target_type, $source_type, $customer );

		wc_add_notice( __( 'Address copied successfully.', 'woocommerce' ) );
		wp_safe_redirect( $redirect_url );
		exit;
	}

	/**
	 * Save the password/account details and redirect back to the my account page.
	 */
	public static function save_account_details() {
		$nonce_value = wc_get_var( $_REQUEST['save-account-details-nonce'], wc_get_var( $_REQUEST['_wpnonce'], '' ) ); // @codingStandardsIgnoreLine.

		if ( ! wp_verify_nonce( $nonce_value, 'save_account_details' ) ) {
			return;
		}

		if ( empty( $_POST['action'] ) || 'save_account_details' !== $_POST['action'] ) {
			return;
		}

		wc_nocache_headers();

		$user_id = get_current_user_id();

		if ( $user_id <= 0 ) {
			return;
		}

		$account_first_name   = ! empty( $_POST['account_first_name'] ) ? wc_clean( wp_unslash( $_POST['account_first_name'] ) ) : '';
		$account_last_name    = ! empty( $_POST['account_last_name'] ) ? wc_clean( wp_unslash( $_POST['account_last_name'] ) ) : '';
		$account_display_name = ! empty( $_POST['account_display_name'] ) ? wc_clean( wp_unslash( $_POST['account_display_name'] ) ) : '';
		$account_email        = ! empty( $_POST['account_email'] ) ? wc_clean( wp_unslash( $_POST['account_email'] ) ) : '';
		$pass_cur             = ! empty( $_POST['password_current'] ) ? $_POST['password_current'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
		$pass1                = ! empty( $_POST['password_1'] ) ? $_POST['password_1'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
		$pass2                = ! empty( $_POST['password_2'] ) ? $_POST['password_2'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
		$save_pass            = true;

		// Current user data.
		/** @var WP_User $current_user */ // phpcs:ignore Generic.Commenting.DocComment.MissingShort -- Type hint for PHPStan.
		$current_user         = get_user_by( 'id', $user_id );
		$current_first_name   = $current_user->first_name;
		$current_last_name    = $current_user->last_name;
		$current_email        = $current_user->user_email;
		$current_display_name = wc_clean( $current_user->display_name );

		// New user data.
		$user               = new stdClass();
		$user->ID           = $user_id;
		$user->first_name   = $account_first_name;
		$user->last_name    = $account_last_name;
		$user->display_name = $account_display_name;

		// Prevent display name from being changed to an email address.
		if ( is_email( $account_display_name ) && $account_display_name !== $current_display_name ) {
			wc_add_notice( __( 'Display name cannot be changed to email address due to privacy concern.', 'woocommerce' ), 'error', array( 'id' => 'account_display_name' ) );
		}

		// Handle required fields.
		$required_fields = apply_filters(
			'woocommerce_save_account_details_required_fields',
			array(
				'account_first_name'   => __( 'First name', 'woocommerce' ),
				'account_last_name'    => __( 'Last name', 'woocommerce' ),
				'account_display_name' => __( 'Display name', 'woocommerce' ),
				'account_email'        => __( 'Email address', 'woocommerce' ),
			)
		);

		foreach ( $required_fields as $field_key => $field_name ) {
			if ( empty( $_POST[ $field_key ] ) ) {
				/* translators: %s: Field name. */
				wc_add_notice( sprintf( __( '%s is a required field.', 'woocommerce' ), '<strong>' . esc_html( $field_name ) . '</strong>' ), 'error', array( 'id' => $field_key ) );
			}
		}

		if ( $account_email ) {
			$account_email = sanitize_email( $account_email );
			if ( ! is_email( $account_email ) ) {
				wc_add_notice( __( 'Please provide a valid email address.', 'woocommerce' ), 'error' );
			} elseif ( email_exists( $account_email ) && $account_email !== $current_user->user_email ) {
				wc_add_notice( __( 'This email address is already registered.', 'woocommerce' ), 'error' );
			}
			$user->user_email = $account_email;
		}

		if ( ! empty( $pass_cur ) && empty( $pass1 ) && empty( $pass2 ) ) {
			wc_add_notice( __( 'Please fill out all password fields.', 'woocommerce' ), 'error' );
			$save_pass = false;
		} elseif ( ! empty( $pass1 ) && empty( $pass_cur ) ) {
			wc_add_notice( __( 'Please enter your current password.', 'woocommerce' ), 'error' );
			$save_pass = false;
		} elseif ( ! empty( $pass1 ) && empty( $pass2 ) ) {
			wc_add_notice( __( 'Please re-enter your password.', 'woocommerce' ), 'error' );
			$save_pass = false;
		} elseif ( ( ! empty( $pass1 ) || ! empty( $pass2 ) ) && $pass1 !== $pass2 ) {
			wc_add_notice( __( 'New passwords do not match.', 'woocommerce' ), 'error' );
			$save_pass = false;
		} elseif ( ! empty( $pass1 ) && ! wp_check_password( $pass_cur, $current_user->user_pass, $current_user->ID ) ) {
			wc_add_notice( __( 'Your current password is incorrect.', 'woocommerce' ), 'error' );
			$save_pass = false;
		}

		if ( $pass1 && $save_pass ) {
			$user->user_pass = $pass1;
		}

		// Allow plugins to return their own errors.
		$errors = new WP_Error();
		do_action_ref_array( 'woocommerce_save_account_details_errors', array( &$errors, &$user ) );

		if ( $errors->get_error_messages() ) {
			foreach ( $errors->get_error_messages() as $error ) {
				wc_add_notice( $error, 'error' );
			}
		}

		if ( wc_notice_count( 'error' ) === 0 ) {
			wp_update_user( $user );

			// Update customer object to keep data in sync.
			try {
				$customer = new WC_Customer( $user->ID );

				// Keep billing data in sync if data changed.
				if ( isset( $user->user_email ) && is_email( $user->user_email ) && $current_email !== $user->user_email ) {
					$customer->set_billing_email( $user->user_email );
				}

				if ( $current_first_name !== $user->first_name ) {
					$customer->set_billing_first_name( $user->first_name );
				}

				if ( $current_last_name !== $user->last_name ) {
					$customer->set_billing_last_name( $user->last_name );
				}

				$customer->save();
			} catch ( WC_Data_Exception $e ) {
				// These error messages are already translated.
				wc_add_notice( $e->getMessage(), 'error' );
			} catch ( \Exception $e ) {
				wc_add_notice(
					sprintf(
						/* translators: %s: Error message. */
						__( 'An error occurred while saving account details: %s', 'woocommerce' ),
						esc_html( $e->getMessage() )
					),
					'error'
				);
			}

			/**
			 * Hook: woocommerce_save_account_details.
			 *
			 * @since 3.6.0
			 * @param int $user_id User ID being saved.
			 */
			do_action( 'woocommerce_save_account_details', $user->ID );

			// Notices are checked here so that if something created a notice during the save hooks above, the redirect will not happen.
			if ( 0 === wc_notice_count( 'error' ) ) {
				wc_add_notice( __( 'Account details changed successfully.', 'woocommerce' ) );
				wp_safe_redirect( wc_get_endpoint_url( 'edit-account', '', wc_get_page_permalink( 'myaccount' ) ) );
				exit;
			}
		}
	}

	/**
	 * Process the checkout form.
	 */
	public static function checkout_action() {
		if ( isset( $_POST['woocommerce_checkout_place_order'] ) || isset( $_POST['woocommerce_checkout_update_totals'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			wc_nocache_headers();

			if ( WC()->cart->is_empty() ) {
				wp_safe_redirect( wc_get_cart_url() );
				exit;
			}

			wc_maybe_define_constant( 'WOOCOMMERCE_CHECKOUT', true );

			WC()->checkout()->process_checkout();
		}
	}

	/**
	 * Process the pay form.
	 *
	 * @throws Exception On payment error.
	 */
	public static function pay_action() {
		global $wp;

		if ( isset( $_POST['woocommerce_pay'], $_GET['key'] ) ) {
			wc_nocache_headers();

			$nonce_value = wc_get_var( $_REQUEST['woocommerce-pay-nonce'], wc_get_var( $_REQUEST['_wpnonce'], '' ) ); // @codingStandardsIgnoreLine.

			if ( ! wp_verify_nonce( $nonce_value, 'woocommerce-pay' ) ) {
				return;
			}

			ob_start();

			// Pay for existing order.
			$order_key = is_string( $_GET['key'] ) ? wp_unslash( $_GET['key'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$order_id  = absint( $wp->query_vars['order-pay'] ?? 0 );

			// Checkout can resume this order in a parallel request. Lock it before reading it so both requests see each other's changes.
			if ( ! OrderController::lock_order( $order_id ) ) {
				wc_add_notice( OrderController::get_order_lock_error_message(), 'error' );
				return;
			}

			$order = wc_get_order( $order_id );

			// needs_payment() is true for a checkout-draft, but a draft has not passed checkout validation yet.
			if ( $order instanceof WC_Order && $order_id === $order->get_id() && hash_equals( $order->get_order_key(), $order_key ) && $order->needs_payment() && ! $order->has_status( OrderStatus::CHECKOUT_DRAFT ) ) {
				// The order-pay page explains the refusal: login form, ownership error or email verification.
				if ( ! current_user_can( 'pay_for_order', $order_id ) || Users::should_user_verify_order_email( $order_id, null, 'order-pay' ) ) {
					return;
				}

				do_action( 'woocommerce_before_pay_action', $order );

				WC()->customer->set_props(
					array(
						'billing_country'  => $order->get_billing_country() ? $order->get_billing_country() : null,
						'billing_state'    => $order->get_billing_state() ? $order->get_billing_state() : null,
						'billing_postcode' => $order->get_billing_postcode() ? $order->get_billing_postcode() : null,
						'billing_city'     => $order->get_billing_city() ? $order->get_billing_city() : null,
					)
				);
				WC()->customer->save();

				if ( ! empty( $_POST['terms-field'] ) && empty( $_POST['terms'] ) ) {
					wc_add_notice( __( 'Please read and accept the terms and conditions to proceed with your order.', 'woocommerce' ), 'error' );
					return;
				}

				// Update payment method.
				if ( $order->needs_payment() ) {
					try {
						$payment_method_id  = isset( $_POST['payment_method'] ) ? wc_clean( wp_unslash( $_POST['payment_method'] ) ) : false;
						$available_gateways = WC()->payment_gateways->get_available_payment_gateways();

						if ( ! $payment_method_id && ! empty( $available_gateways ) ) {
							throw new Exception( __( 'Please select a payment method.', 'woocommerce' ) );
						}

						$payment_method = $payment_method_id && isset( $available_gateways[ $payment_method_id ] ) ? $available_gateways[ $payment_method_id ] : false;

						if ( ! $payment_method ) {
							throw new Exception( __( 'Invalid payment method.', 'woocommerce' ) );
						}

						$order->set_payment_method( $payment_method );
						$order->save();

						if ( null !== $order->get_last_save_error() ) {
							throw new Exception( __( 'Your order could not be saved. Please try again.', 'woocommerce' ) );
						}

						$payment_method->validate_fields();

						if ( 0 === wc_notice_count( 'error' ) ) {

							$result = $payment_method->process_payment( $order_id );

							// Redirect to success/confirmation/payment page.
							if ( isset( $result['result'] ) && 'success' === $result['result'] ) {
								$result['order_id'] = $order_id;

								$result = apply_filters( 'woocommerce_payment_successful_result', $result, $order_id );

								wp_redirect( $result['redirect'] ); //phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
								exit;
							}
						}
					} catch ( Exception $e ) {
						wc_add_notice( $e->getMessage(), 'error' );
					}
				} else {
					// No payment was required for order.
					$order->payment_complete();
					wp_safe_redirect( $order->get_checkout_order_received_url() );
					exit;
				}

				do_action( 'woocommerce_after_pay_action', $order );

			}
		}
	}

	/**
	 * Process the add payment method form.
	 */
	public static function add_payment_method_action() {
		if ( isset( $_POST['woocommerce_add_payment_method'], $_POST['payment_method'] ) ) {
			wc_nocache_headers();

			$nonce_value = wc_get_var( $_REQUEST['woocommerce-add-payment-method-nonce'], wc_get_var( $_REQUEST['_wpnonce'], '' ) ); // @codingStandardsIgnoreLine.

			if ( ! wp_verify_nonce( $nonce_value, 'woocommerce-add-payment-method' ) ) {
				return;
			}

			if ( ! apply_filters( 'woocommerce_add_payment_method_form_is_valid', true ) ) {
				return;
			}

			// Test rate limit.
			$current_user_id = get_current_user_id();
			$rate_limit_id   = 'add_payment_method_' . $current_user_id;
			$delay           = (int) apply_filters( 'woocommerce_payment_gateway_add_payment_method_delay', 20 );

			if ( WC_Rate_Limiter::retried_too_soon( $rate_limit_id ) ) {
				wc_add_notice(
					sprintf(
						/* translators: %d number of seconds */
						_n(
							'You cannot add a new payment method so soon after the previous one. Please wait for %d second.',
							'You cannot add a new payment method so soon after the previous one. Please wait for %d seconds.',
							$delay,
							'woocommerce'
						),
						$delay
					),
					'error'
				);
				return;
			}

			WC_Rate_Limiter::set_rate_limit( $rate_limit_id, $delay );

			ob_start();

			$payment_method_id  = wc_clean( wp_unslash( $_POST['payment_method'] ) );
			$available_gateways = WC()->payment_gateways->get_available_payment_gateways();

			if ( isset( $available_gateways[ $payment_method_id ] ) ) {
				$gateway = $available_gateways[ $payment_method_id ];

				if ( ! $gateway->supports( PaymentGatewayFeature::ADD_PAYMENT_METHOD ) && ! $gateway->supports( PaymentGatewayFeature::TOKENIZATION ) ) {
					wc_add_notice( __( 'Invalid payment gateway.', 'woocommerce' ), 'error' );
					return;
				}

				$gateway->validate_fields();

				if ( wc_notice_count( 'error' ) > 0 ) {
					return;
				}

				$result = $gateway->add_payment_method();

				if ( 'success' === $result['result'] ) {
					wc_add_notice( __( 'Payment method successfully added.', 'woocommerce' ) );
				}

				if ( 'failure' === $result['result'] ) {
					wc_add_notice( __( 'Unable to add payment method to your account.', 'woocommerce' ), 'error' );
				}

				if ( ! empty( $result['redirect'] ) ) {
					wp_redirect( $result['redirect'] ); //phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
					exit();
				}
			}
		}
	}

	/**
	 * Process the delete payment method form.
	 */
	public static function delete_payment_method_action() {
		global $wp;

		if ( isset( $wp->query_vars['delete-payment-method'] ) ) {
			wc_nocache_headers();

			$token_id = absint( $wp->query_vars['delete-payment-method'] );
			$token    = WC_Payment_Tokens::get( $token_id );

			if ( is_null( $token ) || get_current_user_id() !== $token->get_user_id() || ! isset( $_REQUEST['_wpnonce'] ) || false === wp_verify_nonce( wp_unslash( $_REQUEST['_wpnonce'] ), 'delete-payment-method-' . $token_id ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				wc_add_notice( __( 'Invalid payment method.', 'woocommerce' ), 'error' );
			} else {
				WC_Payment_Tokens::delete( $token_id );
				wc_add_notice( __( 'Payment method deleted.', 'woocommerce' ) );
			}

			wp_safe_redirect( wc_get_account_endpoint_url( 'payment-methods' ) );
			exit();
		}
	}

	/**
	 * Process the delete payment method form.
	 */
	public static function set_default_payment_method_action() {
		global $wp;

		if ( isset( $wp->query_vars['set-default-payment-method'] ) ) {
			wc_nocache_headers();

			$token_id = absint( $wp->query_vars['set-default-payment-method'] );
			$token    = WC_Payment_Tokens::get( $token_id );

			if ( is_null( $token ) || get_current_user_id() !== $token->get_user_id() || ! isset( $_REQUEST['_wpnonce'] ) || false === wp_verify_nonce( wp_unslash( $_REQUEST['_wpnonce'] ), 'set-default-payment-method-' . $token_id ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				wc_add_notice( __( 'Invalid payment method.', 'woocommerce' ), 'error' );
			} else {
				WC_Payment_Tokens::set_users_default( $token->get_user_id(), intval( $token_id ) );
				wc_add_notice( __( 'This payment method was successfully set as your default.', 'woocommerce' ) );
			}

			wp_safe_redirect( wc_get_account_endpoint_url( 'payment-methods' ) );
			exit();
		}
	}

	/**
	 * Remove from cart/update.
	 */
	public static function update_cart_action() {
		if ( ! ( isset( $_REQUEST['apply_coupon'] ) || isset( $_REQUEST['remove_coupon'] ) || isset( $_REQUEST['remove_item'] ) || isset( $_REQUEST['undo_item'] ) || isset( $_REQUEST['update_cart'] ) || isset( $_REQUEST['proceed'] ) ) ) {
			return;
		}

		wc_maybe_define_constant( 'WOOCOMMERCE_CART', true );

		wc_nocache_headers();

		$nonce_value = wc_get_var( $_REQUEST['woocommerce-cart-nonce'], wc_get_var( $_REQUEST['_wpnonce'], '' ) ); // @codingStandardsIgnoreLine.

		if ( ! empty( $_POST['apply_coupon'] ) && ! empty( $_POST['coupon_code'] ) ) {
			WC()->cart->add_discount( wc_format_coupon_code( wp_unslash( $_POST['coupon_code'] ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		} elseif ( isset( $_GET['remove_coupon'] ) ) {
			WC()->cart->remove_coupon( wc_format_coupon_code( urldecode( wp_unslash( $_GET['remove_coupon'] ) ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		} elseif ( ! empty( $_GET['remove_item'] ) && wp_verify_nonce( $nonce_value, 'woocommerce-cart' ) ) {
			$cart_item_key = sanitize_text_field( wp_unslash( $_GET['remove_item'] ) );
			$cart_item     = WC()->cart->get_cart_item( $cart_item_key );
			$redirect_url  = remove_query_arg( array( 'remove_item', 'add-to-cart', 'added-to-cart', 'order_again', '_wpnonce' ), self::get_cart_action_redirect_base() );

			if ( $cart_item ) {
				$removed = WC()->cart->remove_cart_item( $cart_item_key );

				if ( $removed ) {
					/**
					 * Fires when a cart item is removed from a user request.
					 *
					 * @param string   $cart_item_key Cart item key.
					 * @param \WC_Cart $cart          Cart object.
					 *
					 * @since 10.6.0
					 */
					do_action( 'internal_woocommerce_cart_item_removed_from_user_request', $cart_item_key, WC()->cart );
				}

				$product = wc_get_product( $cart_item['product_id'] );

				/* translators: %s: Item name. */
				$item_removed_title = apply_filters( 'woocommerce_cart_item_removed_title', $product ? sprintf( _x( '&ldquo;%s&rdquo;', 'Item name in quotes', 'woocommerce' ), $product->get_name() ) : __( 'Item', 'woocommerce' ), $cart_item );

				// Don't show undo link if removed item is out of stock.
				if ( $product && $product->is_in_stock() && $product->has_enough_stock( $cart_item['quantity'] ) ) {
					/* Translators: %s Product title. */
					$removed_notice  = sprintf( __( '%s removed.', 'woocommerce' ), $item_removed_title );
					$removed_notice .= ' <a href="' . esc_url( wc_get_cart_undo_url( $cart_item_key ) ) . '" class="restore-item" rel="nofollow">' . __( 'Undo?', 'woocommerce' ) . '</a>';
				} else {
					/* Translators: %s Product title. */
					$removed_notice = sprintf( __( '%s removed.', 'woocommerce' ), $item_removed_title );
				}

				wc_add_notice( $removed_notice, apply_filters( 'woocommerce_cart_item_removed_notice_type', 'success' ) );
				$redirect_url = add_query_arg( 'removed_item', '1', $redirect_url );
			}

			// Always redirect, so the action URL is never the page that renders (and never the base for links on it).
			wp_safe_redirect( $redirect_url );
			exit;
		} elseif ( ! empty( $_GET['undo_item'] ) && isset( $_GET['_wpnonce'] ) && wp_verify_nonce( $nonce_value, 'woocommerce-cart' ) ) {

			// Undo Cart Item.
			$cart_item_key = sanitize_text_field( wp_unslash( $_GET['undo_item'] ) );

			WC()->cart->restore_cart_item( $cart_item_key );

			wp_safe_redirect( remove_query_arg( array( 'undo_item', 'removed_item', '_wpnonce' ), self::get_cart_action_redirect_base() ) );
			exit;
		} elseif ( ! empty( $_GET['remove_item'] ) || ! empty( $_GET['undo_item'] ) ) {
			// The nonce is invalid or expired. Other code may use these query args, so only redirect once the request is known to be for the cart page.
			add_action( 'template_redirect', array( __CLASS__, 'redirect_invalid_cart_item_link' ) );
		}

		// Update Cart - checks apply_coupon too because they are in the same form.
		if ( ( ! empty( $_POST['apply_coupon'] ) || ! empty( $_POST['update_cart'] ) || ! empty( $_POST['proceed'] ) ) && wp_verify_nonce( $nonce_value, 'woocommerce-cart' ) ) {

			$cart_updated = false;
			$cart_totals  = isset( $_POST['cart'] ) ? wp_unslash( $_POST['cart'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

			if ( ! WC()->cart->is_empty() && is_array( $cart_totals ) ) {
				foreach ( WC()->cart->get_cart() as $cart_item_key => $values ) {

					$_product = $values['data'];

					// Skip product if no updated quantity was posted.
					if ( ! isset( $cart_totals[ $cart_item_key ] ) || ! isset( $cart_totals[ $cart_item_key ]['qty'] ) ) {
						continue;
					}

					// Sanitize.
					$quantity = apply_filters( 'woocommerce_stock_amount_cart_item', wc_stock_amount( preg_replace( '/[^0-9\.]/', '', $cart_totals[ $cart_item_key ]['qty'] ) ), $cart_item_key );

					if ( '' === $quantity || $quantity === $values['quantity'] ) {
						continue;
					}

					// Update cart validation.
					$passed_validation = apply_filters( 'woocommerce_update_cart_validation', true, $cart_item_key, $values, $quantity );

					// is_sold_individually.
					if ( $_product->is_sold_individually() && $quantity > 1 ) {
						/* Translators: %s Product title. */
						wc_add_notice( sprintf( __( 'You can only have 1 %s in your cart.', 'woocommerce' ), $_product->get_name() ), 'error' );
						$passed_validation = false;
					}

					if ( $passed_validation ) {
						$old_quantity = $values['quantity'];
						WC()->cart->set_quantity( $cart_item_key, $quantity, false );
						$cart_updated = true;

						/**
						 * Fires when a cart item quantity is updated from a user request.
						 *
						 * @param string   $cart_item_key Cart item key.
						 * @param int|float $quantity     New quantity.
						 * @param int|float $old_quantity Old quantity.
						 * @param \WC_Cart $cart          Cart object.
						 *
						 * @since 10.6.0
						 */
						do_action( 'internal_woocommerce_cart_item_updated_from_user_request', $cart_item_key, $quantity, $old_quantity, WC()->cart );
					}
				}
			}

			// Trigger action - let 3rd parties update the cart if they need to and update the $cart_updated variable.
			$cart_updated = apply_filters( 'woocommerce_update_cart_action_cart_updated', $cart_updated );

			if ( $cart_updated ) {
				WC()->cart->calculate_totals();
			}

			if ( ! empty( $_POST['proceed'] ) ) {
				wp_safe_redirect( wc_get_checkout_url() );
				exit;
			} elseif ( $cart_updated ) {
				wc_add_notice( __( 'Cart updated.', 'woocommerce' ), apply_filters( 'woocommerce_cart_updated_notice_type', 'success' ) );

				if ( wp_get_referer() ) {
					wp_safe_redirect( remove_query_arg( array( 'remove_coupon', 'add-to-cart' ), wp_get_referer() ) );
					exit;
				}
			}
		}
	}

	/**
	 * Get the URL to return to after a cart item is removed or restored: the referring page, or the requested page when there is no referer.
	 *
	 * Callers strip the action arguments from it. The requested page can be a cart shortcode page other than the configured cart page.
	 *
	 * @since 11.4.0
	 *
	 * @return string
	 */
	private static function get_cart_action_redirect_base(): string {
		$referer = wp_get_referer();

		return $referer ? $referer : self::get_requested_path();
	}

	/**
	 * Get the requested path and query string, starting with a single slash.
	 *
	 * A request path such as //example.com/cart/ would otherwise read as a URL on another host. wp_safe_redirect() would reject it, but send the shopper to the admin URL instead of the page they asked for.
	 *
	 * @since 11.4.0
	 *
	 * @return string
	 */
	private static function get_requested_path(): string {
		return '/' . ltrim( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ) ), '/\\' );
	}

	/**
	 * Redirect a cart page request that carries a remove or undo link with an invalid or expired nonce to the same URL without the link's arguments.
	 *
	 * Hooked to template_redirect by update_cart_action() only when it rejects such a link.
	 *
	 * @internal
	 *
	 * @since 11.4.0
	 */
	public static function redirect_invalid_cart_item_link(): void {
		$cart_page_id = wc_get_page_id( 'cart' );

		// wc_get_page_id() returns -1 when no cart page is set.
		if ( $cart_page_id < 1 || ! is_page( $cart_page_id ) ) {
			return;
		}

		wp_safe_redirect( remove_query_arg( array( 'remove_item', 'undo_item', '_wpnonce', 'add-to-cart', 'added-to-cart' ), self::get_requested_path() ) );
		exit;
	}

	/**
	 * Place a previous order again.
	 *
	 * @deprecated 3.5.0 Logic moved to cart session handling.
	 */
	public static function order_again() {
		wc_deprecated_function( 'WC_Form_Handler::order_again', '3.5', 'This method should not be called manually.' );
	}

	/**
	 * Cancel a pending order.
	 */
	public static function cancel_order() {
		if (
			isset( $_GET['cancel_order'] ) &&
			isset( $_GET['order'] ) &&
			isset( $_GET['order_id'] ) &&
			( isset( $_GET['_wpnonce'] ) && wp_verify_nonce( wp_unslash( $_GET['_wpnonce'] ), 'woocommerce-cancel_order' ) ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		) {
			wc_nocache_headers();

			$order_key = is_string( $_GET['order'] ) ? wp_unslash( $_GET['order'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$order_id  = absint( $_GET['order_id'] );

			if ( doing_action( 'wp_loaded' ) ) {
				// Only a wp_loaded dispatch arms the deferred clean redirect. Without an explicit redirect, calls outside wp_loaded return control to the caller.
				self::$cancel_order_redirect_pending = true;
			}

			if ( isset( self::$handled_cancel_order_ids[ $order_id ] ) ) {
				// Already handled earlier in this request, for example by a direct call from another callback.
				return;
			}

			$order = wc_get_order( $order_id );
			/**
			 * Filter valid order statuses for cancel.
			 *
			 * @since 3.5.0
			 *
			 * @param array    $valid_statuses Array of valid order statuses for cancel.
			 * @param WC_Order $order          Order object.
			 */
			$valid_statuses   = apply_filters( 'woocommerce_valid_order_statuses_for_cancel', array( OrderStatus::PENDING, OrderStatus::FAILED ), $order );
			$user_can_cancel  = current_user_can( 'cancel_order', $order_id );
			$order_can_cancel = $order->has_status( $valid_statuses );
			$redirect         = isset( $_GET['redirect'] ) ? wp_unslash( $_GET['redirect'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

			if ( WC()->session instanceof WC_Session_Handler && ! WC()->session->has_session() ) {
				WC()->session->set_customer_session_cookie( true );
			}

			if ( $user_can_cancel && $order_can_cancel && $order->get_id() === $order_id && hash_equals( $order->get_order_key(), $order_key ) ) {

				// Cancel the order + restore stock.
				WC()->session->set( 'order_awaiting_payment', false );
				$order->update_status( OrderStatus::CANCELLED, __( 'Order cancelled by customer.', 'woocommerce' ) );

				wc_add_notice( apply_filters( 'woocommerce_order_cancelled_notice', __( 'Your order was cancelled.', 'woocommerce' ) ), apply_filters( 'woocommerce_order_cancelled_notice_type', 'notice' ) );

				do_action( 'woocommerce_cancelled_order', $order->get_id() );

			} elseif ( $user_can_cancel && ! $order_can_cancel ) {
				wc_add_notice( __( 'Your order can no longer be cancelled. Please contact us if you need assistance.', 'woocommerce' ), 'error' );
			} else {
				wc_add_notice( __( 'Invalid order.', 'woocommerce' ), 'error' );
			}

			if ( $redirect ) {
				wp_safe_redirect( $redirect );
				exit;
			}

			self::$handled_cancel_order_ids[ $order_id ] = true;
		}
	}

	/**
	 * Redirect to a clean URL after cancel_order() handled a request during wp_loaded without an explicit redirect.
	 *
	 * This runs at the end of wp_loaded, after a re-registered priority-20 cancel_order() callback.
	 * Keeping the redirect out of cancel_order() preserves its return behavior for code
	 * that calls it directly without an explicit redirect, while browser requests still
	 * leave the state-changing URL.
	 *
	 * @since 11.2.0
	 */
	public static function redirect_after_cancel_order(): void {
		if ( ! self::$cancel_order_redirect_pending ) {
			return;
		}

		self::$cancel_order_redirect_pending = false;
		self::$handled_cancel_order_ids      = array();

		$request_uri = wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$redirect    = remove_query_arg( array( 'cancel_order', 'order', 'order_id', 'redirect', '_wpnonce' ), $request_uri );
		$redirect    = $redirect ? $redirect : wc_get_cart_url();
		$redirect    = $redirect ? $redirect : home_url();

		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Add to cart action.
	 *
	 * Checks for a valid request, does validation (via hooks) and then redirects if valid.
	 *
	 * @param bool $url (default: false) URL to redirect to.
	 */
	public static function add_to_cart_action( $url = false ) {
		if ( ! isset( $_REQUEST['add-to-cart'] ) || ! is_numeric( wp_unslash( $_REQUEST['add-to-cart'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			return;
		}

		wc_nocache_headers();

		$product_id        = apply_filters( 'woocommerce_add_to_cart_product_id', absint( wp_unslash( $_REQUEST['add-to-cart'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$was_added_to_cart = false;
		$adding_to_cart    = wc_get_product( $product_id );

		if ( ! $adding_to_cart ) {
			return;
		}

		$add_to_cart_handler = apply_filters( 'woocommerce_add_to_cart_handler', $adding_to_cart->get_type(), $adding_to_cart );

		if ( ProductType::VARIABLE === $add_to_cart_handler || ProductType::VARIATION === $add_to_cart_handler ) {
			$was_added_to_cart = self::add_to_cart_handler_variable( $product_id );
			$product_id        = ! empty( $_REQUEST['variation_id'] ) ? absint( wp_unslash( $_REQUEST['variation_id'] ) ) : $product_id; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		} elseif ( ProductType::GROUPED === $add_to_cart_handler ) {
			$was_added_to_cart = self::add_to_cart_handler_grouped( $product_id );
		} elseif ( has_action( 'woocommerce_add_to_cart_handler_' . $add_to_cart_handler ) ) {
			do_action( 'woocommerce_add_to_cart_handler_' . $add_to_cart_handler, $url ); // Custom handler.
		} else {
			$was_added_to_cart = self::add_to_cart_handler_simple( $product_id );
		}

		// If we added the product to the cart we can now optionally do a redirect.
		if ( $was_added_to_cart && 0 === wc_notice_count( 'error' ) ) {
			$quantity = empty( $_REQUEST['quantity'] ) ? 1 : wc_stock_amount( wp_unslash( $_REQUEST['quantity'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

			/**
			 * Fires when an item is added to the cart from a user request.
			 *
			 * @param int       $product_id Product ID.
			 * @param int|float $quantity   Quantity added to the cart.
			 *
			 * @since 10.6.0
			 */
			do_action( 'internal_woocommerce_cart_item_added_from_user_request', $product_id, $quantity );

			$url = apply_filters( 'woocommerce_add_to_cart_redirect', $url, $adding_to_cart );

			if ( $url ) {
				wp_safe_redirect( $url );
				exit;
			} elseif ( 'yes' === get_option( 'woocommerce_cart_redirect_after_add' ) ) {
				wp_safe_redirect( wc_get_cart_url() );
				exit;
			}
		}
	}

	/**
	 * Remove add-to-cart from WordPress's canonical redirect, since add_to_cart_action() has already added the product.
	 *
	 * Redirects to another host (www vs non-www), or from HTTPS to HTTP, keep it, because the cart session cookie may not carry across.
	 *
	 * @since 11.4.0
	 * @internal
	 *
	 * @param string|false $redirect_url  The canonical redirect URL.
	 * @param string       $requested_url The requested URL.
	 * @return string|false The redirect URL.
	 */
	public static function remove_add_to_cart_from_canonical_redirect( $redirect_url, $requested_url = '' ) {
		if ( ! is_string( $redirect_url ) || ! is_string( $requested_url ) ) {
			return $redirect_url;
		}

		if ( ! isset( $_REQUEST['add-to-cart'] ) || ! is_numeric( wp_unslash( $_REQUEST['add-to-cart'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			return $redirect_url;
		}

		$is_https_downgrade = 'https' === strtolower( (string) wp_parse_url( $requested_url, PHP_URL_SCHEME ) ) && 'http' === strtolower( (string) wp_parse_url( $redirect_url, PHP_URL_SCHEME ) );

		if ( $is_https_downgrade || wp_parse_url( $redirect_url, PHP_URL_HOST ) !== wp_parse_url( $requested_url, PHP_URL_HOST ) ) {
			return $redirect_url;
		}

		return remove_query_arg( 'add-to-cart', $redirect_url );
	}

	/**
	 * Handle adding simple products to the cart.
	 *
	 * @since 2.4.6 Split from add_to_cart_action.
	 * @param int $product_id Product ID to add to the cart.
	 * @return bool success or not
	 */
	private static function add_to_cart_handler_simple( $product_id ) {
		if ( ! WC()->cart ) {
			wc_doing_it_wrong( __FUNCTION__, 'Cart is not initialized.', '10.5.0' );
			return false;
		}

		$quantity          = empty( $_REQUEST['quantity'] ) ? 1 : wc_stock_amount( wp_unslash( $_REQUEST['quantity'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$passed_validation = apply_filters( 'woocommerce_add_to_cart_validation', true, $product_id, $quantity );

		if ( $passed_validation && false !== WC()->cart->add_to_cart( $product_id, $quantity ) ) {
			wc_add_to_cart_message( array( $product_id => $quantity ), true );
			return true;
		}
		return false;
	}

	/**
	 * Handle adding grouped products to the cart.
	 *
	 * @since 2.4.6 Split from add_to_cart_action.
	 * @param int $product_id Product ID to add to the cart.
	 * @return bool success or not
	 */
	private static function add_to_cart_handler_grouped( $product_id ) {
		$was_added_to_cart = false;
		$added_to_cart     = array();
		$items             = isset( $_REQUEST['quantity'] ) && is_array( $_REQUEST['quantity'] ) ? wp_unslash( $_REQUEST['quantity'] ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		if ( ! empty( $items ) ) {
			$quantity_set = false;

			foreach ( $items as $item => $quantity ) {
				$item     = absint( $item );
				$quantity = wc_stock_amount( $quantity );
				if ( ! $item || $quantity <= 0 ) {
					continue;
				}
				$quantity_set = true;

				// Add to cart validation.
				$passed_validation = apply_filters( 'woocommerce_add_to_cart_validation', true, $item, $quantity );

				// Suppress total recalculation until finished.
				remove_action( 'woocommerce_add_to_cart', array( WC()->cart, 'calculate_totals' ), 20, 0 );

				if ( $passed_validation && false !== WC()->cart->add_to_cart( $item, $quantity ) ) {
					$was_added_to_cart      = true;
					$added_to_cart[ $item ] = $quantity;
				}

				add_action( 'woocommerce_add_to_cart', array( WC()->cart, 'calculate_totals' ), 20, 0 );
			}

			if ( ! $was_added_to_cart && ! $quantity_set ) {
				wc_add_notice( __( 'Please choose the quantity of items you wish to add to your cart&hellip;', 'woocommerce' ), 'error' );
			} elseif ( $was_added_to_cart ) {
				wc_add_to_cart_message( $added_to_cart );
				WC()->cart->calculate_totals();
				return true;
			}
		} elseif ( $product_id ) {
			/* Link on product archives */
			wc_add_notice( __( 'Please choose a product to add to your cart&hellip;', 'woocommerce' ), 'error' );
		}
		return false;
	}

	/**
	 * Handle adding variable products to the cart.
	 *
	 * @since 2.4.6 Split from add_to_cart_action.
	 * @throws Exception If add to cart fails.
	 * @param int $product_id Product ID to add to the cart.
	 * @return bool success or not
	 */
	private static function add_to_cart_handler_variable( $product_id ) {
		$variation_id = empty( $_REQUEST['variation_id'] ) ? '' : absint( wp_unslash( $_REQUEST['variation_id'] ) );  // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$quantity     = empty( $_REQUEST['quantity'] ) ? 1 : wc_stock_amount( wp_unslash( $_REQUEST['quantity'] ) );  // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$variations   = array();

		$product = wc_get_product( $product_id );

		foreach ( $_REQUEST as $key => $value ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( 'attribute_' !== substr( $key, 0, 10 ) ) {
				continue;
			}

			$variations[ sanitize_title( wp_unslash( $key ) ) ] = wp_unslash( $value );
		}

		$passed_validation = apply_filters( 'woocommerce_add_to_cart_validation', true, $product_id, $quantity, $variation_id, $variations );

		if ( ! $passed_validation ) {
			return false;
		}

		// Prevent parent variable product from being added to cart.
		if ( empty( $variation_id ) && $product && $product->is_type( ProductType::VARIABLE ) && $product->is_viewable() ) {
			if ( self::is_request_for_product_page( $product_id ) ) {
				/* translators: 1: product name */
				$error_message = sprintf( __( 'Please choose product options for %1$s.', 'woocommerce' ), esc_html( $product->get_name() ) );
			} else {
				/* translators: 1: product link, 2: product name */
				$error_message = sprintf( __( 'Please choose product options by visiting <a href="%1$s" title="%2$s">%2$s</a>.', 'woocommerce' ), esc_url( get_permalink( $product_id ) ), esc_html( $product->get_name() ) );
			}

			wc_add_notice( $error_message, 'error' );

			return false;
		}

		if ( false !== WC()->cart->add_to_cart( $product_id, $quantity, $variation_id, $variations ) ) {
			wc_add_to_cart_message( array( $product_id => $quantity ), true );
			return true;
		}

		return false;
	}

	/**
	 * Whether the current request is for the given product's page.
	 *
	 * Plain permalinks put every product on the home URL's path, so the permalink's query vars must match too.
	 * The request is read through get_requested_path(), which keeps the percent-encoded octets of non-ASCII slugs.
	 *
	 * @since 11.5.0
	 * @param int $product_id Product ID.
	 * @return bool
	 */
	private static function is_request_for_product_page( $product_id ): bool {
		$request_url = wp_parse_url( self::get_requested_path() );
		$product_url = wp_parse_url( (string) get_permalink( $product_id ) );

		if ( empty( $request_url['path'] ) || empty( $product_url['path'] ) || untrailingslashit( $request_url['path'] ) !== untrailingslashit( $product_url['path'] ) ) {
			return false;
		}

		wp_parse_str( $request_url['query'] ?? '', $request_query );
		wp_parse_str( $product_url['query'] ?? '', $product_query );

		foreach ( $product_query as $key => $value ) {
			if ( ( $request_query[ $key ] ?? null ) !== $value ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Process the login form.
	 *
	 * @throws Exception On login error.
	 */
	public static function process_login() {

		static $valid_nonce = null;

		if ( null === $valid_nonce ) {
			// The global form-login.php template used `_wpnonce` in template versions < 3.3.0.
			$nonce_value = wc_get_var( $_REQUEST['woocommerce-login-nonce'], wc_get_var( $_REQUEST['_wpnonce'], '' ) ); // @codingStandardsIgnoreLine.

			$valid_nonce = wp_verify_nonce( $nonce_value, 'woocommerce-login' );
		}

		$submitted = isset( $_POST['login'], $_POST['username'], $_POST['password'] ) && is_string( $_POST['username'] ) && is_string( $_POST['password'] );

		if ( $submitted && ! $valid_nonce ) {
			// A form loaded while logged out fails its nonce check once the customer has logged in, for example in another tab.
			if ( ! is_user_logged_in() ) {
				self::add_expired_form_notice( 'woocommerce-login-nonce' );
			}
			return;
		}

		if ( $submitted ) {

			try {
				$creds = array(
					'user_login'    => trim( wp_unslash( $_POST['username'] ) ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
					'user_password' => $_POST['password'], // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
					'remember'      => isset( $_POST['rememberme'] ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				);

				$validation_error = new WP_Error();
				$validation_error = apply_filters( 'woocommerce_process_login_errors', $validation_error, $creds['user_login'], $creds['user_password'] );

				if ( $validation_error->get_error_code() ) {
					throw new Exception( '<strong>' . __( 'Error:', 'woocommerce' ) . '</strong> ' . $validation_error->get_error_message() );
				}

				if ( empty( $creds['user_login'] ) ) {
					throw new Exception( '<strong>' . __( 'Error:', 'woocommerce' ) . '</strong> ' . __( 'Username is required.', 'woocommerce' ) );
				}

				// Perform the login.
				$user = wp_signon( apply_filters( 'woocommerce_login_credentials', $creds ), is_ssl() );

				if ( is_wp_error( $user ) ) {
					throw new Exception( $user->get_error_message() );
				} else {

					// On multisite, ensure user exists on current site, if not add them.
					if ( is_multisite() && ! is_user_member_of_blog( $user->ID, get_current_blog_id() ) ) {
						add_user_to_blog( get_current_blog_id(), $user->ID, 'customer' );
					}

					if ( ! empty( $_POST['redirect'] ) ) {
						$redirect = wp_unslash( $_POST['redirect'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
					} elseif ( wc_get_raw_referer() ) {
						$redirect = wc_get_raw_referer();
					} else {
						$redirect = wc_get_page_permalink( 'myaccount' );
					}

					$redirect = remove_query_arg( array( 'wc_error', 'password-reset' ), $redirect );

					wp_redirect( wp_validate_redirect( apply_filters( 'woocommerce_login_redirect', $redirect, $user ), wc_get_page_permalink( 'myaccount' ) ) ); // phpcs:ignore
					exit;
				}
			} catch ( Exception $e ) {
				wc_add_notice( apply_filters( 'login_errors', $e->getMessage() ), 'error' );
				do_action( 'woocommerce_login_failed' );
			}
		}
	}

	/**
	 * Handle lost password form.
	 */
	public static function process_lost_password() {
		if ( isset( $_POST['wc_reset_password'], $_POST['user_login'] ) ) {
			$nonce_value = wc_get_var( $_REQUEST['woocommerce-lost-password-nonce'], wc_get_var( $_REQUEST['_wpnonce'], '' ) ); // @codingStandardsIgnoreLine.

			if ( ! wp_verify_nonce( $nonce_value, 'lost_password' ) ) {
				self::add_expired_form_notice( 'woocommerce-lost-password-nonce' );
				return;
			}

			$success = WC_Shortcode_My_Account::retrieve_password();

			// If successful, redirect to my account with query arg set.
			if ( $success ) {
				wp_safe_redirect( add_query_arg( 'reset-link-sent', 'true', wc_get_account_endpoint_url( 'lost-password' ) ) );
				exit;
			}
		}
	}

	/**
	 * Handle reset password form.
	 */
	public static function process_reset_password() {
		$nonce_value = wc_get_var( $_REQUEST['woocommerce-reset-password-nonce'], wc_get_var( $_REQUEST['_wpnonce'], '' ) ); // @codingStandardsIgnoreLine.

		if ( ! wp_verify_nonce( $nonce_value, 'reset_password' ) ) {
			if ( isset( $_POST['wc_reset_password'] ) ) {
				self::add_expired_form_notice( 'woocommerce-reset-password-nonce' );
			}
			return;
		}

		$posted_fields = array( 'wc_reset_password', 'password_1', 'password_2', 'reset_key', 'reset_login' );

		foreach ( $posted_fields as $field ) {
			if ( ! isset( $_POST[ $field ] ) ) {
				return;
			}

			if ( in_array( $field, array( 'password_1', 'password_2' ), true ) ) {
				// Don't unslash password fields
				// @see https://github.com/woocommerce/woocommerce/issues/23922.
				$posted_fields[ $field ] = $_POST[ $field ]; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
			} else {
				$posted_fields[ $field ] = wp_unslash( $_POST[ $field ] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			}
		}

		$user = WC_Shortcode_My_Account::check_password_reset_key( $posted_fields['reset_key'], $posted_fields['reset_login'] );

		if ( $user instanceof WP_User ) {
			if ( empty( $posted_fields['password_1'] ) ) {
				wc_add_notice( __( 'Please enter your password.', 'woocommerce' ), 'error' );
			}

			if ( $posted_fields['password_1'] !== $posted_fields['password_2'] ) {
				wc_add_notice( __( 'Passwords do not match.', 'woocommerce' ), 'error' );
			}

			$errors = new WP_Error();

			do_action( 'validate_password_reset', $errors, $user );

			wc_add_wp_error_notices( $errors );

			if ( 0 === wc_notice_count( 'error' ) ) {
				WC_Shortcode_My_Account::reset_password( $user, $posted_fields['password_1'] );

				do_action( 'woocommerce_customer_reset_password', $user );

				wp_safe_redirect( add_query_arg( 'password-reset', 'true', wc_get_page_permalink( 'myaccount' ) ) );
				exit;
			}
		}
	}

	/**
	 * Process the registration form.
	 *
	 * @throws Exception On registration error.
	 */
	public static function process_registration() {
		$nonce_value = isset( $_POST['_wpnonce'] ) ? wp_unslash( $_POST['_wpnonce'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$nonce_value = isset( $_POST['woocommerce-register-nonce'] ) ? wp_unslash( $_POST['woocommerce-register-nonce'] ) : $nonce_value; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		$submitted = isset( $_POST['register'], $_POST['email'] );

		if ( $submitted && ! wp_verify_nonce( $nonce_value, 'woocommerce-register' ) ) {
			// A form loaded while logged out fails its nonce check once the customer has logged in, for example in another tab.
			if ( ! is_user_logged_in() ) {
				self::add_expired_form_notice( 'woocommerce-register-nonce' );
			}
			return;
		}

		if ( $submitted ) {
			if ( 'yes' !== get_option( 'woocommerce_enable_myaccount_registration' ) ) {
				wc_add_notice( __( 'Registration is disabled.', 'woocommerce' ), 'error' );
				return;
			}

			$username = 'no' === get_option( 'woocommerce_registration_generate_username' ) && isset( $_POST['username'] ) ? wp_unslash( $_POST['username'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$password = 'no' === get_option( 'woocommerce_registration_generate_password' ) && isset( $_POST['password'] ) ? $_POST['password'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
			$email    = wp_unslash( $_POST['email'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

			try {
				$validation_error  = new WP_Error();
				$validation_error  = apply_filters( 'woocommerce_process_registration_errors', $validation_error, $username, $password, $email );
				$validation_errors = $validation_error->get_error_messages();

				if ( 1 === count( $validation_errors ) ) {
					throw new Exception( $validation_error->get_error_message() );
				} elseif ( $validation_errors ) {
					foreach ( $validation_errors as $message ) {
						wc_add_notice( '<strong>' . __( 'Error:', 'woocommerce' ) . '</strong> ' . $message, 'error' );
					}
					throw new Exception();
				}

				$new_customer = wc_create_new_customer( sanitize_email( $email ), wc_clean( $username ), $password );

				if ( is_wp_error( $new_customer ) ) {
					throw new Exception( $new_customer->get_error_message() );
				}

				if ( 'yes' === get_option( 'woocommerce_registration_generate_password' ) ) {
					wc_add_notice( __( 'Your account was created successfully and a password has been sent to your email address.', 'woocommerce' ) );
				} else {
					wc_add_notice( __( 'Your account was created successfully. Your login details have been sent to your email address.', 'woocommerce' ) );
				}

				// Only redirect after a forced login - otherwise output a success notice.
				if ( apply_filters( 'woocommerce_registration_auth_new_customer', true, $new_customer ) ) {
					wc_set_customer_auth_cookie( $new_customer );

					if ( ! empty( $_POST['redirect'] ) ) {
						$redirect = wp_sanitize_redirect( wp_unslash( $_POST['redirect'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
					} elseif ( wc_get_raw_referer() ) {
						$redirect = wc_get_raw_referer();
					} else {
						$redirect = wc_get_page_permalink( 'myaccount' );
					}

					wp_redirect( wp_validate_redirect( apply_filters( 'woocommerce_registration_redirect', $redirect ), wc_get_page_permalink( 'myaccount' ) ) ); //phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
					exit;
				}
			} catch ( Exception $e ) {
				if ( $e->getMessage() ) {
					wc_add_notice( '<strong>' . __( 'Error:', 'woocommerce' ) . '</strong> ' . $e->getMessage(), 'error' );
				}
			}
		}
	}

	/**
	 * Tell the customer to resubmit a My Account form whose nonce check failed, for example because the page
	 * holding the form came from a cache older than the nonce lifetime.
	 *
	 * @param string $nonce_field Name of the form's own nonce field.
	 */
	private static function add_expired_form_notice( string $nonce_field ): void {
		// Other plugins can post the same field names, so only forms that carry WooCommerce's own nonce field get the notice.
		if ( ! isset( $_REQUEST[ $nonce_field ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only checks that the field exists; its value already failed verification.
			return;
		}

		$message = __( 'Your session has expired. Please try again.', 'woocommerce' );

		// wc_has_notice() alone misses the notice once a woocommerce_add_error filter has changed its text,
		// so the flag keeps it to one per request.
		if ( self::$expired_form_notice_added || wc_has_notice( $message, 'error' ) ) {
			return;
		}

		self::$expired_form_notice_added = true;
		wc_add_notice( $message, 'error' );
	}
}

WC_Form_Handler::init();
