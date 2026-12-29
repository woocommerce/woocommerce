<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\StoreApi\Utilities;

use Automattic\WooCommerce\StoreApi\Utilities\DefaultCheckoutRequirements;
use WC_Helper_Product;
use WC_Unit_Test_Case;

/**
 * Tests for the DefaultCheckoutRequirements class.
 */
class DefaultCheckoutRequirementsTest extends WC_Unit_Test_Case {

	/**
	 * The System Under Test.
	 *
	 * @var DefaultCheckoutRequirements
	 */
	private $sut;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->sut = new DefaultCheckoutRequirements();
	}

	/**
	 * @testdox Should require a payment method and validate the addresses.
	 */
	public function test_requires_a_payment_method_and_valid_addresses(): void {
		$this->assertTrue( $this->sut->is_payment_method_required(), 'The web checkout requires a payment method' );
		$this->assertTrue( $this->sut->should_validate_addresses(), 'The web checkout validates the addresses' );
	}

	/**
	 * @testdox Should require a billing email whether or not the order has a downloadable product.
	 * @testWith [false]
	 *           [true]
	 *
	 * @param bool $downloadable Whether the product is downloadable.
	 */
	public function test_requires_a_billing_email( bool $downloadable ): void {
		$order = new \WC_Order();
		$order->add_product( WC_Helper_Product::create_simple_product( true, array( 'downloadable' => $downloadable ) ) );

		$this->assertTrue( $this->sut->is_billing_email_required( $order ), 'The web checkout requires a billing email' );
	}
}
