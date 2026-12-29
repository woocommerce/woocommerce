<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\POS\StoreApi;

defined( 'ABSPATH' ) || exit;

/**
 * Tells whether the REST route being handled right now is a POS Store API route.
 *
 * Follows the REST server's dispatches instead of reading the URL, so it is true only between the
 * moment a `wc/internal/pos/` route is matched and the moment its response is ready. Dispatches can
 * nest (the POS batch route dispatches its steps), so the answer always describes the innermost one.
 *
 * @since 11.5.0
 * @internal
 */
final class Context {

	/**
	 * Path prefix shared by every POS Store API route, whatever its version.
	 */
	private const ROUTE_PREFIX = '/wc/internal/pos/';

	/**
	 * One entry per REST dispatch in progress, outermost first: true when it is a POS route.
	 *
	 * @var bool[]
	 */
	private static array $dispatches = array();

	/**
	 * Number of outermost dispatches seen so far in this PHP process.
	 *
	 * @var int
	 */
	private static int $outer_dispatch_count = 0;

	/**
	 * Start following REST dispatches.
	 *
	 * @since 11.5.0
	 */
	public static function register(): void {
		add_filter( 'rest_request_before_callbacks', array( self::class, 'handle_rest_request_before_callbacks' ), PHP_INT_MIN, 3 );
		add_filter( 'rest_request_after_callbacks', array( self::class, 'handle_rest_request_after_callbacks' ), PHP_INT_MAX );
	}

	/**
	 * Whether a matched POS Store API route is being handled right now.
	 *
	 * @since 11.5.0
	 */
	public static function is_pos_request(): bool {
		if ( true !== end( self::$dispatches ) ) {
			return false;
		}

		self::forget_ended_dispatches();

		return true === end( self::$dispatches );
	}

	/**
	 * Identifies the outermost REST dispatch in progress, or 0 when there is none.
	 *
	 * Steps of one batch share it, which lets them share state they must not share with another request.
	 *
	 * @since 11.5.0
	 */
	public static function get_outer_dispatch_id(): int {
		self::forget_ended_dispatches();

		return count( self::$dispatches ) > 0 ? self::$outer_dispatch_count : 0;
	}

	/**
	 * Handle the rest_request_before_callbacks hook: a route was matched and is about to be handled.
	 *
	 * @internal
	 *
	 * @param mixed $response Response so far, passed through unchanged.
	 * @param mixed $handler  Route handler matched for the request.
	 * @param mixed $request  Request being dispatched.
	 * @return mixed
	 */
	public static function handle_rest_request_before_callbacks( $response, $handler, $request ) {
		self::forget_ended_dispatches( 1 );

		if ( 0 === count( self::$dispatches ) ) {
			++self::$outer_dispatch_count;
		}

		self::$dispatches[] = is_array( $handler )
			&& isset( $handler['callback'] )
			&& $request instanceof \WP_REST_Request
			&& 0 === stripos( $request->get_route(), self::ROUTE_PREFIX );

		return $response;
	}

	/**
	 * Handle the rest_request_after_callbacks hook: the innermost dispatch has its response.
	 *
	 * @internal
	 *
	 * @param mixed $response Response, passed through unchanged.
	 * @return mixed
	 */
	public static function handle_rest_request_after_callbacks( $response ) {
		self::forget_ended_dispatches();
		array_pop( self::$dispatches );

		return $response;
	}

	/**
	 * Drop the entries of dispatches that are no longer running.
	 *
	 * A dispatch that ends with an uncaught error never reaches its after-callbacks hook, so its entry
	 * would stay. The call stack tells how many dispatches are really in progress.
	 *
	 * @param int $without_entry Dispatches in progress that have no entry yet.
	 */
	private static function forget_ended_dispatches( int $without_entry = 0 ): void {
		if ( array() === self::$dispatches ) {
			return;
		}

		$running = 0;
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Reads the call stack to count the dispatches in progress, not for debugging.
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) {
			// Both hooks this class follows are fired by this method, once per dispatch.
			if ( 'respond_to_request' === $frame['function'] && is_a( $frame['class'] ?? '', \WP_REST_Server::class, true ) ) {
				++$running;
			}
		}

		self::$dispatches = array_slice( self::$dispatches, 0, max( 0, $running - $without_entry ) );
	}
}
