<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\POS\StoreApi;

use Automattic\WooCommerce\Internal\POS\StoreApi\PosCheckoutRequirements;
use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\StoreApi\Utilities\OrderController;
use WC_Helper_Product;
use WC_Unit_Test_Case;

/**
 * Tests for the PosCheckoutRequirements class.
 */
class PosCheckoutRequirementsTest extends WC_Unit_Test_Case {

	/**
	 * The System Under Test.
	 *
	 * @var PosCheckoutRequirements
	 */
	private $sut;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->sut = new PosCheckoutRequirements();
	}

	/**
	 * An unsaved order for one product, with no email and no address.
	 *
	 * @param bool $downloadable Whether the product is downloadable.
	 */
	private function create_order_without_customer_details( bool $downloadable = false ): \WC_Order {
		$product = WC_Helper_Product::create_simple_product( true, array( 'downloadable' => $downloadable ) );
		$order   = new \WC_Order();
		$order->add_product( $product );

		return $order;
	}

	/**
	 * @testdox Should not require a payment method and should not validate the addresses.
	 */
	public function test_lifts_the_payment_method_and_the_address_checks(): void {
		$this->assertFalse( $this->sut->is_payment_method_required(), 'A POS order is paid for after checkout' );
		$this->assertFalse( $this->sut->should_validate_addresses(), 'A POS order may have no address' );
	}

	/**
	 * @testdox Should require a billing email only for an order with a downloadable product.
	 * @testWith [false, false]
	 *           [true, true]
	 *
	 * @param bool $downloadable Whether the product is downloadable.
	 * @param bool $expected     Whether a billing email is required.
	 */
	public function test_requires_a_billing_email_only_for_a_downloadable_product( bool $downloadable, bool $expected ): void {
		$order = $this->create_order_without_customer_details( $downloadable );

		$this->assertSame( $expected, $this->sut->is_billing_email_required( $order ) );
	}

	/**
	 * @testdox Should not require a billing email for an order with no items.
	 */
	public function test_does_not_require_a_billing_email_for_an_empty_order(): void {
		$this->assertFalse( $this->sut->is_billing_email_required( new \WC_Order() ) );
	}

	/**
	 * @testdox Should make the order controller accept an order with no email and no address, which the web one refuses.
	 */
	public function test_order_controller_accepts_an_order_without_email_and_address(): void {
		$order = $this->create_order_without_customer_details();

		( new OrderController( $this->sut ) )->validate_order_before_payment( $order );

		$this->expectException( RouteException::class );
		$this->expectExceptionMessage( 'A valid email address is required' );
		( new OrderController() )->validate_order_before_payment( $order );
	}

	/**
	 * @testdox Should make the order controller require a billing email for an order with a downloadable product.
	 */
	public function test_order_controller_requires_an_email_for_a_downloadable_product(): void {
		$order = $this->create_order_without_customer_details( true );

		$this->expectException( RouteException::class );
		$this->expectExceptionMessage( 'A valid email address is required' );

		( new OrderController( $this->sut ) )->validate_order_before_payment( $order );
	}

	/**
	 * @testdox Should make the order controller refuse a given billing email that is not valid.
	 */
	public function test_order_controller_validates_a_given_email(): void {
		$order = $this->create_order_without_customer_details();
		add_filter( 'woocommerce_order_get_billing_email', fn() => 'not-an-email' );

		$this->expectException( RouteException::class );
		$this->expectExceptionMessage( 'The provided email address (not-an-email) is not valid' );

		( new OrderController( $this->sut ) )->validate_order_before_payment( $order );
	}
}
