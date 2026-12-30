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
		$this->assertTrue( $sut->is_billing_email_required(), 'The web checkout requires a billing email' );
		$this->assertTrue( $sut->should_validate_addresses(), 'The web checkout validates the addresses' );
	}

	/**
	 * @testdox Should keep each value apart from the other two.
	 * @testWith [false, true, true]
	 *           [true, false, true]
	 *           [true, true, false]
	 *
	 * @param bool $payment_method_required Whether a payment method is required.
	 * @param bool $billing_email_required  Whether a billing email is required.
	 * @param bool $addresses_validated     Whether the addresses are validated.
	 */
	public function test_each_value_is_read_back_from_its_own_getter( bool $payment_method_required, bool $billing_email_required, bool $addresses_validated ): void {
		$sut = new CheckoutRequirements( $payment_method_required, $billing_email_required, $addresses_validated );

		$this->assertSame( $payment_method_required, $sut->is_payment_method_required() );
		$this->assertSame( $billing_email_required, $sut->is_billing_email_required() );
		$this->assertSame( $addresses_validated, $sut->should_validate_addresses() );
	}
}
