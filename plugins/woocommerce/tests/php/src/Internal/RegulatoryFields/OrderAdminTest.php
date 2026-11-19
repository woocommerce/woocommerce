<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\RegulatoryFields;

use Automattic\WooCommerce\Internal\RegulatoryFields\OrderAdmin;
use Automattic\WooCommerce\Internal\RegulatoryFields\RegulatoryFields;
use WC_Admin_Meta_Boxes;
use WC_Order;
use WC_Unit_Test_Case;

/**
 * Tests for the OrderAdmin class.
 */
class OrderAdminTest extends WC_Unit_Test_Case {

	private const META_KEY = '_wc_regulatory_br_tax_id';

	/**
	 * The System Under Test.
	 *
	 * @var OrderAdmin
	 */
	private $sut;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();
		require_once WC_ABSPATH . 'includes/admin/wc-meta-box-functions.php';
		$this->sut = new OrderAdmin();
		$this->sut->init( new RegulatoryFields() );
	}

	/**
	 * Tear down test fixtures.
	 */
	public function tearDown(): void {
		try {
			WC_Admin_Meta_Boxes::$meta_box_errors = array();
			unset( $_POST[ self::META_KEY ] );
		} finally {
			parent::tearDown();
		}
	}

	/**
	 * @testdox Should output a column with an Edit link, "Not provided" and an empty input for an order billed to Brazil that has no value yet.
	 */
	public function test_outputs_column_without_value_for_brazil_order(): void {
		$order = new WC_Order();
		$order->set_billing_country( 'BR' );

		$html = $this->render_section( $order );

		$this->assertStringStartsWith( '<div class="order_data_column order_data_column_regulatory"><h3>Identification details <a href="#" class="edit_address">Edit</a></h3>', $html );
		$this->assertStringContainsString( '<div class="address"><p class="none_set"><strong>CPF/CNPJ:</strong> Not provided.</p></div>', $html );
		$this->assertMatchesRegularExpression( '/<div class="edit_address">.*name="' . self::META_KEY . '"[^>]*value=""/s', $html );
	}

	/**
	 * @testdox Should show a stored value formatted, as text and in the input, even when the field no longer applies to the order.
	 */
	public function test_shows_stored_value_when_field_no_longer_applies(): void {
		$order = new WC_Order();
		$order->set_billing_country( 'US' );
		$order->update_meta_data( self::META_KEY, '52998224725' );

		$html = $this->render_section( $order );

		$this->assertStringContainsString( '<div class="address"><p><strong>CPF/CNPJ:</strong> 529.982.247-25</p></div>', $html );
		$this->assertMatchesRegularExpression( '/name="' . self::META_KEY . '"[^>]*value="529\.982\.247-25"/', $html );
	}

	/**
	 * @testdox Should output nothing, not even the column, for an order the fields do not apply to and that has no value.
	 */
	public function test_outputs_nothing_for_other_orders(): void {
		$order = new WC_Order();
		$order->set_billing_country( 'US' );

		$this->assertSame( '', $this->render_section( $order ) );
	}

	/**
	 * @testdox Should keep the stored value and report an error when the submitted value is not valid.
	 */
	public function test_save_rejects_invalid_value(): void {
		$order_id = $this->create_brazil_order( '52998224725' );

		$this->save_order_with_submitted_value( $order_id, '529.982.247-26' );

		$this->assertSame( '52998224725', wc_get_order( $order_id )->get_meta( self::META_KEY ) );
		$this->assertCount( 1, WC_Admin_Meta_Boxes::$meta_box_errors );
	}

	/**
	 * @testdox Should clear the stored value when the merchant empties the input, without an error.
	 */
	public function test_save_clears_value(): void {
		$order_id = $this->create_brazil_order( '52998224725' );

		$this->save_order_with_submitted_value( $order_id, '' );

		$this->assertSame( '', wc_get_order( $order_id )->get_meta( self::META_KEY ) );
		$this->assertSame( array(), WC_Admin_Meta_Boxes::$meta_box_errors );
	}

	/**
	 * @testdox Should keep the stored value when the save request does not include the input.
	 */
	public function test_save_keeps_value_when_input_is_not_submitted(): void {
		$order_id = $this->create_brazil_order( '52998224725' );

		$this->sut->handle_woocommerce_process_shop_order_meta( $order_id );

		$this->assertSame( '52998224725', wc_get_order( $order_id )->get_meta( self::META_KEY ) );
	}

	/**
	 * @testdox Should not save the order again when the submitted value is the one already stored.
	 */
	public function test_save_does_not_resave_unchanged_order(): void {
		$order_id = $this->create_brazil_order( '52998224725' );
		$saves    = 0;
		add_action(
			'woocommerce_update_order',
			function () use ( &$saves ) {
				++$saves;
			}
		);

		$this->save_order_with_submitted_value( $order_id, '529.982.247-25' );

		$this->assertSame( 0, $saves );
	}

	/**
	 * Render the column for an order.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	private function render_section( WC_Order $order ): string {
		ob_start();
		$this->sut->render_column( $order );

		return (string) ob_get_clean();
	}

	/**
	 * Create a saved order billed to Brazil, so the field applies to it.
	 *
	 * @param string $stored_value Value the order already has, or an empty string for none.
	 * @return int Order ID.
	 */
	private function create_brazil_order( string $stored_value = '' ): int {
		$order = new WC_Order();
		$order->set_billing_country( 'BR' );

		if ( '' !== $stored_value ) {
			$order->update_meta_data( self::META_KEY, $stored_value );
		}

		return $order->save();
	}

	/**
	 * Run the save handler as the order screen does, with a value typed in the field's input.
	 *
	 * @param int    $order_id        Order ID.
	 * @param string $submitted_value Value in the input.
	 */
	private function save_order_with_submitted_value( int $order_id, string $submitted_value ): void {
		$_POST[ self::META_KEY ] = $submitted_value;

		$this->sut->handle_woocommerce_process_shop_order_meta( $order_id );
	}
}
