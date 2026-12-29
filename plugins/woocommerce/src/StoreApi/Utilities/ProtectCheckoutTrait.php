<?php
declare(strict_types=1);
namespace Automattic\WooCommerce\StoreApi\Utilities;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\Internal\Checkout\PaymentRecovery;

/**
 * Protects a checkout request around placing the order: resets the order between requests, locks the order, refuses
 * a session another request changed, builds the error responses, and saves the order and releases its holds on failure.
 *
 * The using class must extend AbstractCartRoute, use ProcessCheckoutTrait, and declare a private $order property.
 *
 * @internal This trait is not part of the public API and may change at any time.
 */
trait ProtectCheckoutTrait {
	/**
	 * Clear the order held from a previous request. One route instance can serve several requests
	 * in the same PHP process, so each request must resolve its own order.
	 */
	private function reset_request_state(): void {
		$this->order = null;
	}

	/**
	 * Process an order, and save the order as far as it got when that fails.
	 *
	 * @throws \Throwable On error, after the order was saved.
	 * @param \WP_REST_Request<array<string, mixed>> $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function process_order_and_save_on_failure( \WP_REST_Request $request ) { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint
		try {
			return $this->process_order( $request );
		} catch ( \Throwable $exception ) {
			if ( $this->order ) {
				// The optimistic order save bounced back, persist the order as it is to preserve the intermediate state.
				try {
					$this->order->save();
				} catch ( \Throwable $save_exception ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
					// Ignore the save exception, the root cause will be bubbled up via re-throwing $exception.
				}
				$this->forget_draft_order_if_not_saved( $this->order );
			}
			throw $exception;
		}
	}

	/**
	 * Free up the stock and the coupons the order of a failed checkout holds.
	 */
	private function release_order_holds_after_failure(): void {
		// If we encountered an exception, free up stock and release held coupons. Only an order
		// that moved past awaiting payment keeps both: its stock is committed and its coupons
		// are spent. Everything else still needs the cleanup, a fully discounted order and one
		// that never left checkout-draft included.
		// Re-read the order first, since a gateway that advanced it may have done so on its own
		// instance, leaving the one held here reporting a stale status.
		$order = $this->order instanceof \WC_Order ? PaymentRecovery::refresh_order( $this->order ) : null;

		if ( $order && ! PaymentRecovery::order_moved_past_payment( $order ) ) {
			wc_release_stock_for_order( $order );
			wc_release_coupons_for_order( $order );
		}
	}

	/**
	 * Close the place-order log of a checkout that failed.
	 *
	 * @param \WP_REST_Response $response The error response of the checkout.
	 */
	private function log_place_order_failure( \WP_REST_Response $response ): void {
		// Step logs the exception. If nothing abnormal occurred (a 4xx failure, like a validation error or a decline), the log is removed.
		// If something unexpected happened (a 5xx failure), the log is kept so it can be debugged.
		wc_log_order_step(
			'[Store API #FAIL] Placing Order failed',
			array(
				'status' => $response->get_status(),
				'data'   => $response->get_data(),
			),
			$response->get_status() < 500
		);
	}

	/**
	 * Get route response when something went wrong.
	 *
	 * @param string $error_code String based error code.
	 * @param string $error_message User facing error message.
	 * @param int    $http_status_code HTTP status. Defaults to 500.
	 * @param array  $additional_data  Extra data (key value pairs) to expose in the error response.
	 * @return \WP_Error WP Error object.
	 */
	protected function get_route_error_response( $error_code, $error_message, $http_status_code = 500, $additional_data = [] ) {
		$error_from_message = new \WP_Error(
			$error_code,
			$error_message
		);
		// 409 is when there was a conflict, so we return the cart so the client can resolve it.
		if ( 409 === $http_status_code ) {
			return $this->add_data_to_error_object( $error_from_message, $additional_data, $http_status_code, true );
		}
		return $this->add_data_to_error_object( $error_from_message, $additional_data, $http_status_code );
	}

	/**
	 * Get route response when something went wrong.
	 *
	 * @param \WP_Error $error_object User facing error message.
	 * @param int       $http_status_code HTTP status. Defaults to 500.
	 * @param array     $additional_data  Extra data (key value pairs) to expose in the error response.
	 * @return \WP_Error WP Error object.
	 */
	protected function get_route_error_response_from_object( $error_object, $http_status_code = 500, $additional_data = [] ) {
		// 409 is when there was a conflict, so we return the cart so the client can resolve it.
		if ( 409 === $http_status_code ) {
			return $this->add_data_to_error_object( $error_object, $additional_data, $http_status_code, true );
		}
		return $this->add_data_to_error_object( $error_object, $additional_data, $http_status_code );
	}

	/**
	 * Adds additional data to the \WP_Error object.
	 *
	 * @param \WP_Error $error The error object to add the cart to.
	 * @param array     $data The data to add to the error object.
	 * @param int       $http_status_code The HTTP status code this error should return.
	 * @param bool      $include_cart Whether the cart should be included in the error data.
	 * @return \WP_Error The \WP_Error with the cart added.
	 */
	private function add_data_to_error_object( $error, $data, $http_status_code, bool $include_cart = false ) {
		$data = array_merge( $data, [ 'status' => $http_status_code ] );
		if ( $include_cart ) {
			$data = array_merge( $data, [ 'cart' => $this->cart_schema->get_item_response( $this->cart_controller->get_cart_for_response() ) ] );
		}
		$error->add_data( $data );
		return $error;
	}

	/**
	 * Refuse to use a session that another request changed after this request loaded it.
	 *
	 * Mutations made by this request are allowed because the session handler compares the latest persisted data with
	 * the persisted data that initialized this request, not with its current in-memory data.
	 *
	 * @throws RouteException If another request changed the persisted session.
	 */
	private function throw_if_persisted_session_changed(): void {
		if ( $this->has_persisted_session_changed() ) {
			throw new RouteException(
				'woocommerce_rest_checkout_session_changed',
				esc_html__( 'Your cart changed during checkout. Please review it and try again.', 'woocommerce' ),
				409
			);
		}
	}

	/**
	 * Whether another request changed the persisted session after this request loaded it.
	 *
	 * @return bool
	 */
	private function has_persisted_session_changed(): bool {
		return WC()->session && SessionConcurrencyGuard::has_changed( WC()->session );
	}

	/**
	 * Give this request exclusive use of an order, or confirm that it still has it, and refuse the request otherwise.
	 *
	 * Checkout and other order writers must hold the same lock so an order cannot change between validation and placement.
	 *
	 * @see OrderController::lock_order()
	 *
	 * @throws RouteException If another request is using the order. Returns HTTP 409 with the cart so the client can refresh.
	 * @param int $order_id Order ID.
	 */
	private function lock_order_or_throw( int $order_id ): void {
		if ( ! OrderController::lock_order( $order_id ) ) {
			throw new RouteException(
				'woocommerce_rest_checkout_order_locked',
				esc_html( OrderController::get_order_lock_error_message() ),
				409
			);
		}
	}
}
