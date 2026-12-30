<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\POS\StoreApi;

defined( 'ABSPATH' ) || exit;

/**
 * Tells whether a POS Store API route is doing its work right now.
 *
 * The POS routes run their permission check and their handler through run(), which marks the context
 * for exactly as long as the callback runs. Calls can nest: the POS batch route runs its steps inside its own.
 *
 * @since 11.6.0
 * @internal
 */
final class Context {

	/**
	 * Number of run() calls in progress.
	 *
	 * @var int
	 */
	private static int $depth = 0;

	/**
	 * Number of outermost run() calls started so far in this PHP process.
	 *
	 * @var int
	 */
	private static int $outer_run_count = 0;

	/**
	 * Run a callback as the work of a POS Store API route. The context ends with it, also when it throws.
	 *
	 * @since 11.6.0
	 *
	 * @template T
	 * @param callable(): T $callback The work of the route.
	 * @return T
	 */
	public static function run( callable $callback ) {
		if ( 0 === self::$depth ) {
			++self::$outer_run_count;
		}

		++self::$depth;

		try {
			return $callback();
		} finally {
			--self::$depth;
		}
	}

	/**
	 * Whether a POS Store API route is doing its work right now.
	 *
	 * @since 11.6.0
	 */
	public static function is_pos_request(): bool {
		return self::$depth > 0;
	}

	/**
	 * Identifies the outermost run() call in progress, or 0 when there is none.
	 *
	 * The steps of one batch run inside the batch route's call and share its id, which lets them share
	 * state they must not share with another request.
	 *
	 * @since 11.6.0
	 */
	public static function get_outer_run_id(): int {
		return self::$depth > 0 ? self::$outer_run_count : 0;
	}
}
