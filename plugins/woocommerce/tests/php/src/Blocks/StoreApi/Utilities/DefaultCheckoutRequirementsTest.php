<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\StoreApi\Utilities;

use Automattic\WooCommerce\StoreApi\Utilities\DefaultCheckoutRequirements;
use WC_Unit_Test_Case;

/**
 * Tests for the DefaultCheckoutRequirements class.
 */
class DefaultCheckoutRequirementsTest extends WC_Unit_Test_Case {

	/**
	 * @testdox Should require a payment method.
	 */
	public function test_requires_a_payment_method(): void {
		$sut = new DefaultCheckoutRequirements();

		$this->assertTrue( $sut->is_payment_method_required(), 'The web checkout requires a payment method' );
	}
}
