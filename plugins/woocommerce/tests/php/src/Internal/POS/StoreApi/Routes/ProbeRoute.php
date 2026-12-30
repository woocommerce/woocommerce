<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\POS\StoreApi\Routes;

use Automattic\WooCommerce\Internal\POS\StoreApi\Routes\AbstractPosRoute;

/**
 * A POS route for tests: runs a callback where a real route does its work, at `GET|POST /test-probe`.
 */
class ProbeRoute extends AbstractPosRoute {

	/**
	 * The work of the route. Receives the route and the request; its return value becomes the response data.
	 *
	 * @var callable|null
	 */
	public static $handler = null;

	/**
	 * Runs after the handler of a POST request, where the route base catches nothing. Receives the request.
	 *
	 * @var callable|null
	 */
	public static $after_handler = null;

	/**
	 * Get the path of this REST route.
	 *
	 * @return string
	 */
	public function get_path() {
		return '/test-probe';
	}

	/**
	 * Get method arguments for this REST route.
	 *
	 * @return array<int|string, mixed>
	 */
	public function get_args() {
		return array(
			array(
				'methods'             => 'GET, POST',
				'callback'            => array( $this, 'get_response' ),
				'permission_callback' => array( $this, 'check_permission' ),
			),
		);
	}

	/**
	 * The operator id the route base exposes to its routes.
	 */
	public function operator_id(): int {
		return $this->get_operator_id();
	}

	/**
	 * Run the handler for a GET request.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response
	 */
	protected function get_route_response( \WP_REST_Request $request ) {
		return rest_ensure_response( ( self::$handler )( $this, $request ) );
	}

	/**
	 * Run the handler for a POST request.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response
	 */
	protected function get_route_post_response( \WP_REST_Request $request ) {
		return $this->get_route_response( $request );
	}

	/**
	 * Run the after-handler callback of a POST request.
	 *
	 * @param \WP_REST_Request $request Request object.
	 */
	protected function cart_updated( \WP_REST_Request $request ) {
		if ( null !== self::$after_handler ) {
			( self::$after_handler )( $request );
		}
	}
}
