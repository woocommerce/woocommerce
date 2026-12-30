<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\StoreApi;

use Automattic\WooCommerce\Internal\StoreApi\CheckoutRequirements;
use WC_Unit_Test_Case;

/**
 * Tests for the CheckoutRequirements class.
 */
class CheckoutRequirementsTest extends WC_Unit_Test_Case {

	/**
	 * @testdox Should require what the web checkout requires when no values are given.
	 */
	public function test_defaults_are_the_web_checkout_requirements(): void {
		$sut = new CheckoutRequirements();

		$this->assertTrue( $sut->is_payment_method_required(), 'The web checkout requires a payment method' );
	}
}
