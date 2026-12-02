<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Admin;

use Automattic\WooCommerce\Admin\Features\PaymentGatewaySuggestions\PaymentGatewaySuggestionsDataSourcePoller;
use Automattic\WooCommerce\Internal\Admin\Events;
use Automattic\WooCommerce\Internal\Admin\RemoteFreeExtensions\RemoteFreeExtensionsDataSourcePoller;
use WC_Unit_Test_Case;

/**
 * Tests for the Events class.
 */
class EventsTest extends WC_Unit_Test_Case {

	/**
	 * @testdox The daily refresh only downloads payment gateway and free extension suggestions when marketplace suggestions are on.
	 * @testWith ["yes", 1, 1]
	 *           ["no", 0, 0]
	 *           [null, 1, 1]
	 *
	 * @param string|null $setting                Marketplace suggestions setting, or null to leave it unset.
	 * @param int         $expected_gateway_requests  Expected requests for payment gateway suggestions.
	 * @param int         $expected_extension_requests Expected requests for free extension suggestions.
	 */
	public function test_data_source_pollers_refresh_respects_marketplace_suggestions_setting( ?string $setting, int $expected_gateway_requests, int $expected_extension_requests ): void {
		delete_option( 'woocommerce_show_marketplace_suggestions' );
		if ( null !== $setting ) {
			update_option( 'woocommerce_show_marketplace_suggestions', $setting );
		}
		update_option( 'woocommerce_task_list_tracked_completed_tasks', array() );
		PaymentGatewaySuggestionsDataSourcePoller::get_instance()->delete_specs_transient();
		RemoteFreeExtensionsDataSourcePoller::get_instance()->delete_specs_transient();

		$requests = array(
			'gateways'   => 0,
			'extensions' => 0,
		);
		add_filter(
			'pre_http_request',
			static function ( $response, $args, $url ) use ( &$requests ) {
				unset( $response, $args ); // Avoid parameter not used PHPCS errors.
				if ( false !== strpos( $url, '/payment-gateway-suggestions/' ) ) {
					++$requests['gateways'];
				} elseif ( false !== strpos( $url, '/obw-free-extensions/' ) ) {
					++$requests['extensions'];
				}

				return array(
					'response' => array( 'code' => 200 ),
					'body'     => '[]',
				);
			},
			10,
			3
		);

		$refresh = new \ReflectionMethod( Events::class, 'possibly_refresh_data_source_pollers' );
		$refresh->setAccessible( true );
		$refresh->invoke( Events::instance() );

		$this->assertSame( $expected_gateway_requests, $requests['gateways'], 'Payment gateway suggestions should be downloaded only when marketplace suggestions are on.' );
		$this->assertSame( $expected_extension_requests, $requests['extensions'], 'Free extension suggestions should be downloaded only when marketplace suggestions are on.' );
	}
}
