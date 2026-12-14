<?php
/**
 * A class of utilities for dealing with customers.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Utilities;

use Automattic\WooCommerce\Internal\Customers\NewAccountSession;

/**
 * A class of utilities for dealing with customers.
 *
 * @since 11.5.0
 */
final class CustomerUtil {

	/**
	 * Get the account this logged out browser created at checkout for an email address, while the account is new.
	 *
	 * Checkout does not log the shopper in after it creates an account. If the payment fails, a retry reuses the
	 * account. Code that checks email_exists() for logged out shoppers before checkout runs can call this to skip its
	 * "please log in" error for that account. Any session of the browser counts, such as the separate cart of a
	 * product-page express button. The result is 0 for a logged in user, for another browser, and once someone has
	 * logged in to the account or set its password.
	 *
	 * @since 11.5.0
	 *
	 * @param string $email Email address, for example the billing email posted at checkout.
	 * @return int Account ID, or 0 when this browser did not create a new account for the email address.
	 */
	public static function get_session_new_account_id( string $email ): int {
		return wc_get_container()->get( NewAccountSession::class )->get_new_account_id_for_email( $email );
	}
}
