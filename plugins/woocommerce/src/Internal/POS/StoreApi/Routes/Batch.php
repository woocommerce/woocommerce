<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\POS\StoreApi\Routes;

use Automattic\WooCommerce\Internal\POS\StoreApi\IdempotencyKey;
use Automattic\WooCommerce\StoreApi\Utilities\CartTokenUtils;

defined( 'ABSPATH' ) || exit;

/**
 * Runs several POS requests as one: `POST /wc/internal/pos/v1/batch`.
 *
 * A sale is sent as one request: add the items, add the fees, apply the coupons, check out. The steps
 * run in order on one cart, each through the REST server, so each gets its own argument validation and
 * permission check. Unlike the Store API batch, the batch stops at the first step that fails: a sale
 * must not reach checkout with a cart that is not the one the cashier built.
 *
 * A batch that checks out once can carry an `Idempotency-Key` header, or its checkout step can. A
 * batch whose key already placed an order runs none of its steps and returns that order as the
 * response of its checkout step, the only entry of `responses`.
 *
 * @since 11.5.0
 * @internal
 */
class Batch extends AbstractPosRoute {

	/**
	 * The route identifier.
	 *
	 * @var string
	 */
	const IDENTIFIER = 'pos-batch';

	/**
	 * The route's schema.
	 *
	 * @var string
	 */
	const SCHEMA_TYPE = 'batch';

	/**
	 * The most steps one batch can have.
	 */
	public const MAX_STEPS = 25;

	/**
	 * Get the path of this REST route.
	 *
	 * @return string
	 */
	public function get_path() {
		return '/batch';
	}

	/**
	 * Get method arguments for this REST route.
	 *
	 * @return array<int|string, mixed> An array of endpoints.
	 */
	public function get_args() {
		return array(
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'get_response' ),
				'permission_callback' => array( $this, 'check_permission' ),
				'args'                => array(
					'requests' => array(
						'description' => __( 'The requests to run, in order. The batch stops at the first one that fails.', 'woocommerce' ),
						'type'        => 'array',
						'required'    => true,
						'minItems'    => 1,
						'maxItems'    => self::MAX_STEPS,
						'items'       => array(
							'type'       => 'object',
							'properties' => array(
								'method'  => array(
									'type'    => 'string',
									'enum'    => array( 'GET', 'POST', 'PUT', 'PATCH', 'DELETE' ),
									'default' => 'POST',
								),
								'path'    => array(
									'description' => __( 'Path of a Point of Sale route, starting with /wc/internal/pos/v1/.', 'woocommerce' ),
									'type'        => 'string',
									'required'    => true,
								),
								'body'    => array(
									'type'                 => 'object',
									'properties'           => array(),
									'additionalProperties' => true,
								),
								'headers' => array(
									'type'                 => 'object',
									'properties'           => array(),
									'additionalProperties' => array(
										'type' => 'string',
									),
								),
							),
						),
					),
				),
			),
		);
	}

	/**
	 * Run the steps in order and return the responses of the ones that ran, the failed one last.
	 *
	 * The batch does none of the work of a POS route itself: no swap to a guest and no cart session.
	 * Each step does both in its own handler, after its permission check has seen the operator.
	 *
	 * @since 11.5.0
	 *
	 * @param \WP_REST_Request $request Request object.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return \WP_REST_Response
	 */
	public function get_response( \WP_REST_Request $request ) {
		$steps = array();

		foreach ( (array) $request['requests'] as $step ) {
			$step_request = $this->get_step_request( (array) $step );

			if ( null === $step_request ) {
				return $this->error_to_response(
					new \WP_Error(
						'woocommerce_pos_batch_invalid_path',
						__( 'A batch can only run Point of Sale routes, and not another batch.', 'woocommerce' ),
						array( 'status' => 400 )
					)
				);
			}

			$steps[] = $step_request;
		}

		$key = $this->get_idempotency_key( $request, $steps );

		if ( is_wp_error( $key ) ) {
			return $this->error_to_response( $key );
		}

		if ( null === $key ) {
			return $this->run_steps( $steps );
		}

		if ( ! IdempotencyKey::lock( $key ) ) {
			return $this->error_to_response( IdempotencyKey::get_key_in_use_error() );
		}

		try {
			$fingerprint   = IdempotencyKey::get_batch_fingerprint( (array) $request['requests'] );
			$checkout_step = $steps[ $this->get_checkout_step_indexes( $steps )[0] ];
			$checkout_step->set_header( IdempotencyKey::HEADER, $key );
			$order = IdempotencyKey::find_order( $key );

			if ( null === $order ) {
				IdempotencyKey::set_batch_fingerprint( $fingerprint );

				return $this->run_steps( $steps );
			}

			if ( ! hash_equals( (string) $order->get_meta( IdempotencyKey::BATCH_FINGERPRINT_META_KEY ), $fingerprint ) ) {
				return $this->error_to_response( IdempotencyKey::get_key_reused_error() );
			}

			// The cart steps would fail on what the first run used up, such as a coupon with one use. With no cart token, checkout answers with the order.
			$checkout_step->remove_header( 'Cart-Token' );
			$batch_response = $this->without_request_cart_token( fn() => $this->run_steps( array( $checkout_step ) ) );
			$batch_response->header( IdempotencyKey::REPLAYED_HEADER, 'true' );

			return $batch_response;
		} finally {
			IdempotencyKey::set_batch_fingerprint( null );
			IdempotencyKey::unlock( $key );
		}
	}

	/**
	 * Run the steps in order, stopping at the first that fails, and return what they answered.
	 *
	 * @param \WP_REST_Request[] $steps Requests of the steps.
	 *
	 * @phpstan-param array<int, \WP_REST_Request<array<string, mixed>>> $steps
	 */
	private function run_steps( array $steps ): \WP_REST_Response {
		$responses  = array();
		$cart_token = null;

		foreach ( $steps as $step_request ) {
			$response    = $this->dispatch_step( $step_request );
			$cart_token  = $response->get_headers()['Cart-Token'] ?? null;
			$responses[] = rest_get_server()->envelope_response( $response, false )->get_data();

			if ( $response->is_error() ) {
				break;
			}
		}

		$batch_response = new \WP_REST_Response( array( 'responses' => $responses ), \WP_Http::MULTI_STATUS );
		$batch_response->header( 'Cache-Control', 'no-store' );

		// The token of the cart as the last step left it. A checkout that placed the order leaves none.
		if ( is_string( $cart_token ) ) {
			$batch_response->header( 'Cart-Token', $cart_token );
		}

		return $batch_response;
	}

	/**
	 * The idempotency key of the batch: the one in its own header, or the one of its only checkout step.
	 *
	 * @param \WP_REST_Request   $request Request of the batch.
	 * @param \WP_REST_Request[] $steps   Requests of the steps.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 * @phpstan-param array<int, \WP_REST_Request<array<string, mixed>>> $steps
	 *
	 * @return string|\WP_Error|null Null when the batch has no key that covers it: its checkout steps then use their own.
	 */
	private function get_idempotency_key( \WP_REST_Request $request, array $steps ) {
		$batch_key = IdempotencyKey::get_from_request( $request );
		$indexes   = $this->get_checkout_step_indexes( $steps );

		if ( 1 !== count( $indexes ) ) {
			return null === $batch_key ? null : new \WP_Error(
				'woocommerce_pos_idempotency_key_needs_one_checkout',
				__( 'A batch with an idempotency key must check out exactly once.', 'woocommerce' ),
				array( 'status' => 400 )
			);
		}

		$step_key = IdempotencyKey::get_from_request( $steps[ $indexes[0] ] );

		if ( null !== $batch_key && null !== $step_key && $batch_key !== $step_key ) {
			return new \WP_Error(
				'woocommerce_pos_idempotency_key_conflict',
				__( 'The batch and its checkout step carry different idempotency keys. Send one of them, or the same key in both.', 'woocommerce' ),
				array( 'status' => 400 )
			);
		}

		$key = $batch_key ?? $step_key;

		return null === $key || IdempotencyKey::is_valid( $key ) ? $key : IdempotencyKey::get_invalid_key_error();
	}

	/**
	 * Positions of the steps that place an order.
	 *
	 * @param \WP_REST_Request[] $steps Requests of the steps.
	 *
	 * @phpstan-param array<int, \WP_REST_Request<array<string, mixed>>> $steps
	 *
	 * @return int[]
	 */
	private function get_checkout_step_indexes( array $steps ): array {
		$indexes = array();

		foreach ( $steps as $index => $step_request ) {
			// The REST server matches routes without regard to case.
			if ( 'POST' === $step_request->get_method() && 0 === strcasecmp( '/' . self::ROUTE_NAMESPACE . '/checkout', $step_request->get_route() ) ) {
				$indexes[] = $index;
			}
		}

		return $indexes;
	}

	/**
	 * Build the request of one step, or nothing when its path is not one a batch may run.
	 *
	 * @param array<string, mixed> $step One entry of `requests`.
	 *
	 * @phpstan-return \WP_REST_Request<array<string, mixed>>|null
	 *
	 * @return \WP_REST_Request|null
	 */
	private function get_step_request( array $step ): ?\WP_REST_Request {
		$url  = wp_parse_url( is_string( $step['path'] ?? null ) ? $step['path'] : '' );
		$path = is_array( $url ) ? untrailingslashit( $url['path'] ?? '' ) : '';

		// The REST server matches routes without regard to case, so the batch route is looked for the same way.
		if ( 0 !== strpos( $path, '/' . self::ROUTE_NAMESPACE . '/' ) || 0 === strcasecmp( '/' . self::ROUTE_NAMESPACE . $this->get_path(), $path ) ) {
			return null;
		}

		$step_request = new \WP_REST_Request( is_string( $step['method'] ?? null ) ? $step['method'] : 'POST', $path );

		if ( is_array( $url ) && isset( $url['query'] ) ) {
			$query_params = array();
			wp_parse_str( $url['query'], $query_params );
			$step_request->set_query_params( $query_params );
		}

		if ( isset( $step['body'] ) && is_array( $step['body'] ) ) {
			$step_request->set_body_params( $step['body'] );
		}

		if ( isset( $step['headers'] ) && is_array( $step['headers'] ) ) {
			$step_request->set_headers( $step['headers'] );
		}

		return $step_request;
	}

	/**
	 * Send one step through the REST server.
	 *
	 * POS routes read the cart token from the HTTP request, so a step uses the token of the batch, or the
	 * cart the first step created when the batch has none. A step that names its own token gets it for
	 * as long as it runs.
	 *
	 * @param \WP_REST_Request $step_request Request of the step.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $step_request
	 *
	 * @return \WP_REST_Response
	 */
	private function dispatch_step( \WP_REST_Request $step_request ): \WP_REST_Response {
		$step_token = $step_request->get_header( 'cart_token' );

		if ( ! is_string( $step_token ) || '' === $step_token ) {
			return rest_get_server()->dispatch( $step_request );
		}

		$batch_token = CartTokenUtils::get_request_cart_token();
		// phpcs:ignore WooCommerceStoreApi.StoreApi.CartTokenSource.ServerSuperglobalWrite -- The step's own token, for the step only; the POS session loader validates it.
		$_SERVER['HTTP_CART_TOKEN'] = $step_token;

		try {
			return rest_get_server()->dispatch( $step_request );
		} finally {
			if ( '' === $batch_token ) {
				// phpcs:ignore WooCommerceStoreApi.StoreApi.CartTokenSource.ServerSuperglobal -- Clearing the slot, not reading the token from it.
				unset( $_SERVER['HTTP_CART_TOKEN'] );
			} else {
				// phpcs:ignore WooCommerceStoreApi.StoreApi.CartTokenSource.ServerSuperglobalWrite -- Restoring the value the batch arrived with.
				$_SERVER['HTTP_CART_TOKEN'] = $batch_token;
			}
		}
	}
}
