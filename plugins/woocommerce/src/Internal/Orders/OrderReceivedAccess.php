<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\Orders;

use Automattic\WooCommerce\Internal\Utilities\OrderAnonymizationUtil;
use Automattic\WooCommerce\Internal\Utilities\Users;

/**
 * Decides who can see an order on the order received page.
 *
 * The order received shortcode and the order confirmation blocks share these rules. Every visitor needs the order key.
 * A logged in owner then sees the order. Other orders that belong to a customer need a login. A guest sees a guest
 * order for a short time after checkout, and after that unlocks it by entering the billing email address, unless they
 * already did so while paying for the order on the 'order pay' page. Store staff who can read private orders see
 * guest orders without the email step. Once an order's personal data is removed, only they can see it, and other
 * visitors get the same email form as for any guest order.
 *
 * @since 11.5.0
 */
class OrderReceivedAccess {

	/**
	 * Context passed to the email verification filters.
	 */
	private const CONTEXT = 'order-received';

	/**
	 * Whether the current visitor can see the order details without entering an email address.
	 *
	 * @since 11.5.0
	 *
	 * @param \WC_Order $order     Order object.
	 * @param string    $order_key Order key from the request.
	 * @return bool
	 */
	public function current_user_can_view_order( \WC_Order $order, string $order_key ): bool {
		if ( ! $this->key_matches( $order, $order_key ) ) {
			return false;
		}

		// This comes before the checks below because some of them show the order without asking for an email.
		if ( OrderAnonymizationUtil::is_anonymized( $order ) ) {
			return current_user_can( 'read_private_shop_orders' );
		}

		$customer_id = $order->get_customer_id();

		if ( $customer_id ) {
			return get_current_user_id() === $customer_id || ! $this->verify_known_shoppers();
		}

		// An order without a billing email can never be unlocked, so there is nothing to ask for.
		if (
			'' === (string) $order->get_billing_email()
			|| $this->is_session_order( $order )
			|| $this->is_within_grace_period( $order )
			|| Users::has_verified_order_payment_email( $order )
		) {
			return true;
		}

		if ( current_user_can( 'read_private_shop_orders' ) ) {
			return true;
		}

		/**
		 * Provides an opportunity to override the (potential) requirement for shoppers to verify their email address
		 * before we show information such as the order summary, or order payment page.
		 *
		 * @since 7.9.0
		 *
		 * @param bool      $email_verification_required If email verification is required.
		 * @param \WC_Order $order                       The relevant order.
		 * @param string    $context                     The context under which we are performing this check.
		 */
		return ! apply_filters( 'woocommerce_order_email_verification_required', true, $order, self::CONTEXT );
	}

	/**
	 * Whether a guest can unlock the order details by entering the order's billing email address.
	 *
	 * Guests can unlock guest orders while guest checkout is on. Orders that belong to a customer need a login instead.
	 * This stays true for an anonymized order, which no email unlocks, so that the page looks the same as for other orders.
	 *
	 * @since 11.5.0
	 *
	 * @param \WC_Order $order     Order object.
	 * @param string    $order_key Order key from the request.
	 * @return bool
	 */
	public function guest_can_unlock_order( \WC_Order $order, string $order_key ): bool {
		return $this->key_matches( $order, $order_key )
			&& '' !== (string) $order->get_billing_email()
			&& ! $order->get_customer_id()
			&& 'yes' === get_option( 'woocommerce_enable_guest_checkout' );
	}

	/**
	 * Whether an email address that a guest entered matches the order's billing email address.
	 *
	 * The caller checks the form nonce first.
	 *
	 * @since 11.5.0
	 *
	 * @param \WC_Order $order Order object.
	 * @param string    $email Email address the guest entered.
	 * @return bool
	 */
	public function email_unlocks_order( \WC_Order $order, string $email ): bool {
		// All anonymized orders share one placeholder billing email, so a match proves nothing.
		if ( OrderAnonymizationUtil::is_anonymized( $order ) ) {
			return false;
		}

		$billing_email = (string) $order->get_billing_email();

		return '' !== $billing_email && '' !== $email && 0 === strcasecmp( $email, $billing_email );
	}

	/**
	 * Whether the order was created within the grace period, when guests see it without entering an email address.
	 *
	 * @since 11.5.0
	 *
	 * @param \WC_Order $order Order object.
	 * @return bool
	 */
	public function is_within_grace_period( \WC_Order $order ): bool {
		/**
		 * Controls the grace period within which we do not require any sort of email verification step before rendering
		 * the 'order received' or 'order pay' pages.
		 *
		 * To eliminate the grace period, set to zero (or to a negative value).
		 *
		 * @since 8.0.0
		 *
		 * @param int       $grace_period Time in seconds after an order is placed before email verification may be required.
		 * @param \WC_Order $order        The order for which this grace period is being assessed.
		 * @param string    $context      Indicates the context in which we might verify the email address. Typically 'order-pay' or 'order-received'.
		 */
		$grace_period = (int) apply_filters( 'woocommerce_order_email_verification_grace_period', 10 * MINUTE_IN_SECONDS, $order, self::CONTEXT );
		$date_created = $order->get_date_created();

		return $date_created instanceof \WC_DateTime && time() - $date_created->getTimestamp() <= $grace_period;
	}

	/**
	 * Whether the order key from the request matches the order. An empty key never matches.
	 *
	 * @param \WC_Order $order     Order object.
	 * @param string    $order_key Order key from the request.
	 * @return bool
	 */
	private function key_matches( \WC_Order $order, string $order_key ): bool {
		return '' !== $order_key && $order->key_is_valid( $order_key );
	}

	/**
	 * Whether customers must log in to see their orders.
	 *
	 * @return bool
	 */
	private function verify_known_shoppers(): bool {
		/**
		 * Indicates if known (non-guest) shoppers need to be logged in before we let
		 * them access the order received page.
		 *
		 * @since 8.4.0
		 *
		 * @param bool $verify_known_shoppers If verification is required.
		 */
		return (bool) apply_filters( 'woocommerce_order_received_verify_known_shoppers', true );
	}

	/**
	 * Whether the current session still holds the order as its checkout draft.
	 *
	 * @param \WC_Order $order Order object.
	 * @return bool
	 */
	private function is_session_order( \WC_Order $order ): bool {
		$session  = WC()->session;
		$draft_id = $session instanceof \WC_Session ? (int) $session->get( 'store_api_draft_order' ) : 0;

		return $draft_id > 0 && $order->get_id() === $draft_id;
	}
}
