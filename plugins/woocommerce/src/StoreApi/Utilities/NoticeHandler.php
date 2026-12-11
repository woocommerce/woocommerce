<?php
namespace Automattic\WooCommerce\StoreApi\Utilities;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use WP_Error;

/**
 * NoticeHandler class.
 * Helper class to handle notices.
 */
class NoticeHandler {

	/**
	 * Notices that were queued when the cart loaded from the session, or null if none were recorded.
	 *
	 * @var array|null
	 */
	private static $earlier_notices = null;

	/**
	 * How many Store API requests are running, so a batch and its sub-requests share one record.
	 *
	 * @var int
	 */
	private static $request_depth = 0;

	/**
	 * Start ignoring notices queued by earlier requests, until stop_ignoring_earlier_notices() runs.
	 *
	 * The notices are recorded when the cart loads from the session, so notices added while loading it still count.
	 * A cart that loaded before the request started is left alone, and all its notices count.
	 *
	 * @internal
	 * @since 11.5.0
	 */
	public static function start_ignoring_earlier_notices(): void {
		++self::$request_depth;

		if ( 1 === self::$request_depth && ! did_action( 'woocommerce_load_cart_from_session' ) ) {
			add_action( 'woocommerce_load_cart_from_session', array( self::class, 'record_earlier_notices' ), PHP_INT_MIN );
		}
	}

	/**
	 * Stop ignoring the notices recorded since start_ignoring_earlier_notices().
	 *
	 * @internal
	 * @since 11.5.0
	 */
	public static function stop_ignoring_earlier_notices(): void {
		self::$request_depth = max( 0, self::$request_depth - 1 );

		if ( 0 === self::$request_depth ) {
			remove_action( 'woocommerce_load_cart_from_session', array( self::class, 'record_earlier_notices' ), PHP_INT_MIN );
			self::$earlier_notices = null;
		}
	}

	/**
	 * Record the notices queued before the cart loads from the session.
	 *
	 * @internal
	 * @since 11.5.0
	 */
	public static function record_earlier_notices(): void {
		if ( null === self::$earlier_notices ) {
			self::$earlier_notices = (array) wc_get_notices();
		}
	}

	/**
	 * Convert queued error notices into an exception.
	 *
	 * For example, Payment methods may add error notices during validate_fields call to prevent checkout.
	 * Since we're not rendering notices at all, we need to convert them to exceptions.
	 *
	 * This method will find the first error message and thrown an exception instead. Discards notices once complete.
	 * Notices queued by earlier requests are not converted.
	 *
	 * @throws RouteException If an error notice is detected, Exception is thrown.
	 *
	 * @param string $error_code Error code for the thrown exceptions.
	 */
	public static function convert_notices_to_exceptions( $error_code = 'unknown_server_error' ) {
		$error_notices = self::get_new_error_notices();

		// Prevent notices from being output later on.
		wc_clear_notices();

		foreach ( $error_notices as $error_notice ) {
			throw new RouteException( $error_code, wp_strip_all_tags( $error_notice['notice'] ), 400 );
		}
	}

	/**
	 * Collects queued error notices into a \WP_Error.
	 *
	 * For example, cart validation processes may add error notices to prevent checkout.
	 * Since we're not rendering notices at all, we need to catch them and group them in a single WP_Error instance.
	 * Notices queued by earlier requests are not collected.
	 *
	 * Unlike `convert_notices_to_exceptions()`, this does not clear the notice queue. Callers
	 * that need it cleared are responsible for doing so.
	 *
	 * @param string $error_code Error code for each notice added to the WP_Error object.
	 *
	 * @return \WP_Error The WP_Error object containing all error notices.
	 */
	public static function convert_notices_to_wp_errors( $error_code = 'unknown_server_error' ) {
		$errors = new WP_Error();

		foreach ( self::get_new_error_notices() as $error_notice ) {
			$errors->add( $error_code, wp_strip_all_tags( $error_notice['notice'] ) );
		}

		return $errors;
	}

	/**
	 * Get the queued error notices, leaving out one copy of each notice recorded by record_earlier_notices().
	 *
	 * @return array
	 */
	private static function get_new_error_notices(): array {
		$error_notices = 0 === wc_notice_count( 'error' ) ? array() : (array) wc_get_notices( 'error' );

		foreach ( self::$earlier_notices['error'] ?? array() as $earlier_notice ) {
			$key = array_search( $earlier_notice, $error_notices, true );

			if ( false !== $key ) {
				unset( $error_notices[ $key ] );
			}
		}

		return array_values( $error_notices );
	}
}
