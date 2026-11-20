<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\RegulatoryFields;

use Automattic\WooCommerce\Internal\RegulatoryFields\OrderEmails;
use Automattic\WooCommerce\Internal\RegulatoryFields\RegulatoryFields;
use WC_Order;
use WC_Unit_Test_Case;

/**
 * Tests for the OrderEmails class.
 */
class OrderEmailsTest extends WC_Unit_Test_Case {

	/**
	 * The System Under Test.
	 *
	 * @var OrderEmails
	 */
	private $sut;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->sut = new OrderEmails();
		$this->sut->init( new RegulatoryFields() );
	}

	/**
	 * @testdox Should output the heading, the label and the formatted value as plain text lines under the addresses, without a box, for the customer and the merchant.
	 *
	 * @testWith [false, "yes", "<b class=\"address-title\">Identification details</b>"]
	 *           [true, "yes", "<b class=\"address-title\">Identification details</b>"]
	 *           [false, "no", "<h2>Identification details</h2>"]
	 *
	 * @param bool   $sent_to_admin      Whether the email goes to the merchant.
	 * @param string $email_improvements Value of the email improvements feature option.
	 * @param string $expected_heading   Heading markup, which follows the address headings.
	 */
	public function test_outputs_own_section( bool $sent_to_admin, string $email_improvements, string $expected_heading ): void {
		update_option( 'woocommerce_feature_email_improvements_enabled', $email_improvements );
		$order = new WC_Order();
		$order->update_meta_data( '_wc_regulatory_br_tax_id', '52998224725' );

		ob_start();
		$this->sut->handle_woocommerce_email_customer_details( $order, $sent_to_admin, false );
		$html = ob_get_clean();

		$this->assertStringContainsString( $expected_heading, $html );
		$this->assertStringContainsString( '<strong>CPF/CNPJ</strong>: 529.982.247-25', $html );
		$this->assertStringNotContainsString( 'additional-fields', $html, 'The boxed list style of additional fields should not be used.' );
	}

	/**
	 * @testdox Should output the heading and the value as text lines in a plain text email.
	 */
	public function test_outputs_plain_text_section(): void {
		$order = new WC_Order();
		$order->update_meta_data( '_wc_regulatory_br_tax_id', '52998224725' );

		ob_start();
		$this->sut->handle_woocommerce_email_customer_details( $order, false, true );

		$this->assertSame( "\nIDENTIFICATION DETAILS\n\nCPF/CNPJ: 529.982.247-25\n", ob_get_clean() );
	}

	/**
	 * @testdox Should output nothing, not even the heading, for an order without a value.
	 */
	public function test_outputs_nothing_without_value(): void {
		ob_start();
		$this->sut->handle_woocommerce_email_customer_details( new WC_Order() );

		$this->assertSame( '', ob_get_clean() );
	}
}
