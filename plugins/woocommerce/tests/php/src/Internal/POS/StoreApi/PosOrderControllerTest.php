<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\POS\StoreApi;

use Automattic\WooCommerce\Internal\POS\StoreApi\PosOrderController;
use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\StoreApi\Utilities\OrderController;
use WC_Helper_Product;
use WC_Unit_Test_Case;

/**
 * Tests for the PosOrderController class.
 */
class PosOrderControllerTest extends WC_Unit_Test_Case {

	/**
	 * The System Under Test.
	 *
	 * @var PosOrderController
	 */
	private $sut;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->sut = new PosOrderController();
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
	 * @testdox Should accept an order with no billing email, which the web controller refuses.
	 */
	public function test_skips_the_email_without_a_downloadable_product(): void {
		$order = $this->create_order_without_customer_details();

		$this->sut->validate_order_before_payment( $order );

		$this->expectException( RouteException::class );
		$this->expectExceptionMessage( 'A valid email address is required' );
		( new OrderController() )->validate_order_before_payment( $order );
	}

	/**
	 * @testdox Should accept an order with no address, which the web controller refuses.
	 */
	public function test_skips_the_addresses(): void {
		$order = $this->create_order_without_customer_details();
		$order->set_billing_email( 'ada@example.com' );

		$this->sut->validate_order_before_payment( $order );

		$this->expectException( RouteException::class );
		$this->expectExceptionMessage( 'Sorry, we do not allow orders from the provided country' );
		( new OrderController() )->validate_order_before_payment( $order );
	}

	/**
	 * @testdox Should require a billing email for an order with a downloadable product.
	 */
	public function test_requires_an_email_for_a_downloadable_product(): void {
		$order = $this->create_order_without_customer_details( true );

		$this->expectException( RouteException::class );
		$this->expectExceptionMessage( 'A valid email address is required' );

		$this->sut->validate_order_before_payment( $order );
	}

	/**
	 * @testdox Should accept an order with a downloadable product once it has a billing email.
	 */
	public function test_accepts_a_downloadable_product_with_an_email(): void {
		$order = $this->create_order_without_customer_details( true );
		$order->set_billing_email( 'ada@example.com' );

		$this->assertNull( $this->sut->validate_order_before_payment( $order ) );
	}

	/**
	 * @testdox Should refuse a given billing email that is not valid, even when an email is not required.
	 */
	public function test_validates_a_given_email(): void {
		$order = $this->create_order_without_customer_details();
		add_filter( 'woocommerce_order_get_billing_email', fn() => 'not-an-email' );

		$this->expectException( RouteException::class );
		$this->expectExceptionMessage( 'The provided email address (not-an-email) is not valid' );

		$this->sut->validate_order_before_payment( $order );
	}
}
