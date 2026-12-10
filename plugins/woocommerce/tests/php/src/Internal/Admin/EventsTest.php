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
	 * @testWith ["yes", 1]
	 *           ["no", 0]
	 *           [null, 1]
	 *
	 * @param string|null $setting           Marketplace suggestions setting, or null to leave it unset.
	 * @param int         $expected_requests Expected requests for each of the two suggestion lists.
	 */
	public function test_data_source_pollers_refresh_respects_marketplace_suggestions_setting( ?string $setting, int $expected_requests ): void {
		delete_option( 'woocommerce_show_marketplace_suggestions' );
		if ( null !== $setting ) {
			update_option( 'woocommerce_show_marketplace_suggestions', $setting );
		}
		update_option( 'woocommerce_task_list_tracked_completed_tasks', array() );
		PaymentGatewaySuggestionsDataSourcePoller::get_instance()->delete_specs_transient();
		RemoteFreeExtensionsDataSourcePoller::get_instance()->delete_specs_transient();

		$this->http_responder = static fn() => array(
			'response' => array( 'code' => 200 ),
			'body'     => '[]',
		);

		$refresh = new \ReflectionMethod( Events::class, 'possibly_refresh_data_source_pollers' );
		$refresh->setAccessible( true );
		$refresh->invoke( Events::instance() );

		$this->assertCount( $expected_requests, $this->requests_to( '/payment-gateway-suggestions/' ), 'Payment gateway suggestions should be downloaded only when marketplace suggestions are on.' );
		$this->assertCount( $expected_requests, $this->requests_to( '/obw-free-extensions/' ), 'Free extension suggestions should be downloaded only when marketplace suggestions are on.' );
	}

	/**
	 * Recorded HTTP requests whose URL contains the given path.
	 *
	 * @param string $path URL fragment to match.
	 * @return array
	 */
	private function requests_to( string $path ): array {
		return array_filter( $this->http_requests, static fn( $request ) => str_contains( $request['url'], $path ) );
	}
}
