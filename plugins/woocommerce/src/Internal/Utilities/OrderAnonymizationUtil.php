<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\Utilities;

use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Helpers for orders whose personal data has been removed.
 *
 * @since 11.4.2
 */
final class OrderAnonymizationUtil {

	/**
	 * Meta key flagging an order whose personal data has been removed.
	 */
	public const ANONYMIZED_META_KEY = '_anonymized';

	/**
	 * Indicates if the order's personal data has been removed.
	 *
	 * Every such order carries the same placeholder billing email, so that address identifies no
	 * one. Code that treats a supplied billing email as proof the visitor placed the order must
	 * consult this first. Anything that is not an order reports false, so callers need no type
	 * check of their own, but false means "not anonymized", never "access granted".
	 *
	 * @since 11.4.2
	 *
	 * @param mixed $order Order to check; any other value is reported as not anonymized.
	 * @return bool
	 */
	public static function is_anonymized( $order ): bool {
		if ( ! $order instanceof WC_Order ) {
			return false;
		}

		return 'yes' === $order->get_meta( self::ANONYMIZED_META_KEY, true );
	}
}
