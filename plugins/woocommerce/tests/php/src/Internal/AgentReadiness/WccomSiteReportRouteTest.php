<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\AgentReadiness;

use Automattic\WooCommerce\Internal\AgentReadiness\AgentReadiness;
use Automattic\WooCommerce\Internal\AgentReadiness\ReportAbility;
use WC_REST_Unit_Test_Case;
use WP_REST_Request;

/**
 * Tests for the route WooCommerce.com reads a connected store's agent readiness report through.
 */
class WccomSiteReportRouteTest extends WC_REST_Unit_Test_Case {

	private const ROUTE = '/wccom-site/v3/agent-readiness';

	/**
	 * @testdox The route is registered.
	 */
	public function test_route_is_registered(): void {
		$this->assertArrayHasKey( self::ROUTE, rest_get_server()->get_routes() );
	}

	/**
	 * @testdox A request WooCommerce.com did not authenticate is refused.
	 */
	public function test_unauthenticated_request_is_refused(): void {
		wp_set_current_user( 0 );

		$response = rest_get_server()->dispatch( new WP_REST_Request( 'GET', self::ROUTE ) );

		$this->assertSame( 401, $response->get_status() );
		$this->assertSame( 'not_authenticated', $response->get_data()['code'] );
	}

	/**
	 * @testdox A user who can't manage the store is refused.
	 */
	public function test_user_without_the_capability_is_refused(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$response = rest_get_server()->dispatch( new WP_REST_Request( 'GET', self::ROUTE ) );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'forbidden', $response->get_data()['code'] );
	}

	/**
	 * @testdox A store manager gets what the agent readiness ability returns, without the figures taken from orders.
	 */
	public function test_returns_the_report_without_sales_figures(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		wc_get_container()->get( AgentReadiness::class )->refresh_report();
		$stored                              = get_option( AgentReadiness::REPORT_OPTION );
		$stored['sales']                     = array(
			'days'     => 90,
			'orders'   => 12,
			'imported' => true,
		);
		$stored['checks'][0]['sales_share']  = 0.4;
		$stored['checks'][0]['ranked_share'] = 0.4;
		update_option( AgentReadiness::REPORT_OPTION, $stored );
		$ability = ReportAbility::execute( array() );
		$this->assertSame( 12, $ability['report']['sales']['orders'], 'The ability should return the order count this route leaves out' );
		$this->assertSame( 0.4, $ability['report']['checks'][0]['sales_share'] ?? $ability['report']['checks'][0]['ranked_share'] ?? null, 'The ability should return the share this route leaves out' );

		$response = rest_get_server()->dispatch( new WP_REST_Request( 'GET', self::ROUTE ) );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $data['success'] );
		$this->assertArrayHasKey( 'scan_pending', $data['data'] );
		$this->assertNotEmpty( $data['data']['report']['store_checks'] );
		$this->assertSame( array_column( $ability['report']['checks'], 'id' ), array_column( $data['data']['report']['checks'], 'id' ) );
		$this->assertArrayNotHasKey( 'sales', $data['data']['report'] );
		foreach ( $data['data']['report']['checks'] as $check ) {
			$this->assertArrayNotHasKey( 'sales_share', $check );
			$this->assertArrayNotHasKey( 'ranked_share', $check );
		}
	}

	/**
	 * @testdox Before the first check the route returns no report.
	 */
	public function test_returns_no_report_before_the_first_check(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		delete_option( AgentReadiness::REPORT_OPTION );

		$data = rest_get_server()->dispatch( new WP_REST_Request( 'GET', self::ROUTE ) )->get_data();

		$this->assertArrayNotHasKey( 'report', $data['data'] );
		$this->assertArrayHasKey( 'scan_pending', $data['data'] );
	}
}
