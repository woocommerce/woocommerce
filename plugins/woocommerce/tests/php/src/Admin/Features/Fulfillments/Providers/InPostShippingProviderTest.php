<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Admin\Features\Fulfillments\Providers;

use Automattic\WooCommerce\Admin\Features\Fulfillments\Providers\InPostShippingProvider;
use WC_Unit_Test_Case;

/**
 * Tests for the InPostShippingProvider class.
 */
class InPostShippingProviderTest extends WC_Unit_Test_Case {

	/**
	 * The System Under Test.
	 *
	 * @var InPostShippingProvider
	 */
	private $sut;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->sut = new InPostShippingProvider();
	}

	/**
	 * @testdox Should pass the tracking number to InPost as an encoded number query parameter.
	 *
	 * @testWith ["520000012345678901234567", "https://inpost.pl/sledzenie-przesylek?number=520000012345678901234567"]
	 *           ["AB 12/34&x=1", "https://inpost.pl/sledzenie-przesylek?number=AB%2012%2F34%26x%3D1"]
	 *
	 * @param string $tracking_number The tracking number entered for the fulfillment.
	 * @param string $expected_url    The expected InPost tracking URL.
	 */
	public function test_get_tracking_url_uses_encoded_number_query_parameter( string $tracking_number, string $expected_url ): void {
		$this->assertSame(
			$expected_url,
			$this->sut->get_tracking_url( $tracking_number ),
			"Unexpected InPost tracking URL for '{$tracking_number}'"
		);
	}
}
