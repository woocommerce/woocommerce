<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\POS\StoreApi;

defined( 'ABSPATH' ) || exit;

/**
 * Runs the work of a POS route as a guest, so the operator never becomes the customer.
 *
 * The session, the cart, the customer and the order are all built from the current user. The operator
 * passes the permission check, then the route does its work as user 0 and the operator is put back.
 *
 * @since 11.6.0
 * @internal
 */
final class OperatorSwap {

	/**
	 * Order meta key the POS checkout route stores the operator's user id under.
	 */
	public const ORDER_META_KEY = '_pos_operator_id';

	/**
	 * Operators swapped out by the calls in progress, innermost last.
	 *
	 * @var int[]
	 */
	private static array $operator_ids = array();

	/**
	 * Run a callback as a guest and put the current user back afterwards, also when it throws.
	 *
	 * @since 11.6.0
	 *
	 * @template T
	 * @param callable(): T $callback The work to do as a guest.
	 * @return T
	 */
	public static function run_as_guest( callable $callback ) {
		$operator_id          = get_current_user_id();
		self::$operator_ids[] = $operator_id;

		wp_set_current_user( 0 );

		try {
			return $callback();
		} finally {
			array_pop( self::$operator_ids );
			wp_set_current_user( $operator_id );
		}
	}

	/**
	 * The user id of the operator whose request is being handled as a guest, or 0 when there is none.
	 *
	 * @since 11.6.0
	 */
	public static function get_operator_id(): int {
		$count = count( self::$operator_ids );

		return $count > 0 ? self::$operator_ids[ $count - 1 ] : 0;
	}
}
