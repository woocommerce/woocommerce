<?php
/**
 * WCCOM Site Agent Readiness REST API Controller
 *
 * Handles requests to /agent-readiness.
 *
 * @package WooCommerce\WCCom\API
 * @since   11.5.0
 */

declare( strict_types = 1 );

use Automattic\WooCommerce\Internal\AgentReadiness\ReportAbility;

defined( 'ABSPATH' ) || exit;

/**
 * REST API WCCOM Agent Readiness Controller Class.
 */
class WC_REST_WCCOM_Site_Agent_Readiness_Controller extends WC_REST_WCCOM_Site_Controller {

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'agent-readiness';

	/**
	 * Register the routes for the Agent Readiness Controller.
	 *
	 * @since 11.5.0
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'handle_report_request' ),
					'permission_callback' => array( $this, 'check_permission' ),
				),
			),
		);
	}

	/**
	 * Check whether user has permission to access controller's endpoints.
	 *
	 * @since 11.5.0
	 * @param WP_User $user User object.
	 * @return bool
	 */
	public function user_has_permission( $user ): bool {
		return user_can( $user, 'manage_woocommerce' );
	}

	/**
	 * The store's last agent readiness report, as the woocommerce/get-agent-readiness ability returns it, without
	 * the figures taken from the store's orders: the order count and each check's share of sales.
	 *
	 * @since  11.5.0
	 * @param  WP_REST_Request<array<string, mixed>> $request Full details about the request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_report_request( $request ) {
		unset( $request );
		$data = ReportAbility::execute( array() );
		if ( is_array( $data['report'] ?? null ) ) {
			unset( $data['report']['sales'] );
			foreach ( (array) ( $data['report']['checks'] ?? array() ) as $index => $check ) {
				unset( $data['report']['checks'][ $index ]['sales_share'], $data['report']['checks'][ $index ]['ranked_share'] );
			}
		}
		return $this->get_response(
			array(
				'success' => true,
				'data'    => $data,
			)
		);
	}
}
