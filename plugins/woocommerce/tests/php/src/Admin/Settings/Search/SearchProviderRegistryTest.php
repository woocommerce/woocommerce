<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Admin\Settings\Search;

use Automattic\WooCommerce\Admin\Settings\Search\SearchProviderRegistry;
use Automattic\WooCommerce\Internal\Admin\Settings\Search\SearchCache;
use Automattic\WooCommerce\Internal\Admin\Settings\Search\SearchOptions;
use Automattic\WooCommerce\Internal\Admin\Settings\Search\SearchProviderEntries;
use WC_Unit_Test_Case;

/**
 * Tests for the public SearchProviderRegistry class.
 */
class SearchProviderRegistryTest extends WC_Unit_Test_Case {

	/**
	 * The System Under Test.
	 *
	 * @var SearchProviderRegistry
	 */
	private $sut;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();

		// The payment extensions suggested in the Payments screen come with promotions that are fetched from WooCommerce.com.
		add_filter(
			'pre_http_request',
			function ( $response, $args, $url ) {
				return false === strpos( (string) $url, '/wcpay/incentives' ) ? $response : new \WP_Error( 'no_network', 'No network in tests.' );
			},
			10,
			3
		);

		$this->sut = new SearchProviderRegistry();
		$this->sut->init( new SearchOptions() );
	}

	/**
	 * @testdox Should keep the registered providers with their cache key and where they come from, the last registration of an id winning.
	 */
	public function test_register(): void {
		$rows = function (): array {
			return array();
		};

		$this->sut->register( 'flux-capacitor', array( array( 'id' => 'old' ) ) );
		$this->sut->register( 'flux-capacitor', $rows, array( 'cache_key' => 88 ) );
		$this->sut->register( 'hoverboard', array() );

		$providers = $this->sut->get_providers();
		$this->assertSame( array( 'flux-capacitor', 'hoverboard' ), array_keys( $providers ) );
		$this->assertSame( $rows, $providers['flux-capacitor']['rows'] );
		$this->assertSame( '88', $providers['flux-capacitor']['cache_key'] );
		$this->assertNull( $providers['hoverboard']['cache_key'] );
		// Registered from a test of WooCommerce itself.
		$this->assertSame( 'core', $providers['hoverboard']['source'] );
	}

	/**
	 * @testdox Should say whether providers can make network requests, as the store owner chose.
	 */
	public function test_network_requests(): void {
		$this->assertTrue( $this->sut->are_network_requests_allowed() );

		update_option( SearchOptions::NETWORK_OPTION, 'no' );
		$this->assertFalse( $this->sut->are_network_requests_allowed() );
	}

	/**
	 * @testdox Should be what the registration action gives to providers.
	 */
	public function test_registration_action(): void {
		$given = null;
		add_action(
			'woocommerce_settings_search_register_providers',
			function ( $registry ) use ( &$given ) {
				$given = $registry;
			}
		);
		$entries = new SearchProviderEntries();
		$entries->init( new SearchCache(), $this->sut );

		$entries->get_entries(
			array(
				'tabs'           => array(),
				'section_labels' => array(),
				'build'          => 'test',
			)
		);

		$this->assertSame( $this->sut, $given );
	}
}
