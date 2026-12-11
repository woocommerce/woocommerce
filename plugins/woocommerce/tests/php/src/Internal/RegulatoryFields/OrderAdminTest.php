<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\RegulatoryFields;

use Automattic\WooCommerce\Internal\RegulatoryFields\OrderAdmin;
use Automattic\WooCommerce\Internal\RegulatoryFields\RegulatoryFields;
use Automattic\WooCommerce\RestApi\UnitTests\HPOSToggleTrait;
use Automattic\WooCommerce\Utilities\OrderUtil;
use WC_Admin_Meta_Boxes;
use WC_Order;
use WC_Unit_Test_Case;

/**
 * Tests for the OrderAdmin class.
 */
class OrderAdminTest extends WC_Unit_Test_Case {
	use HPOSToggleTrait;

	private const META_KEY = '_wc_regulatory_br_tax_id';

	/**
	 * A customer ID with no user, which Users::get_user_in_current_site() rejects as it does a user of another site.
	 */
	private const MISSING_USER_ID = 999999;

	/**
	 * The System Under Test.
	 *
	 * @var OrderAdmin
	 */
	private $sut;

	/**
	 * Whether orders were in the HPOS tables before the test.
	 *
	 * @var bool
	 */
	private bool $original_hpos_status;

	/**
	 * Create the HPOS tables before the per-test transactions start.
	 */
	public static function wpSetUpBeforeClass(): void {
		self::setup_cot_tables();
	}

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->original_hpos_status = OrderUtil::custom_orders_table_usage_is_enabled();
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
			$this->toggle_cot_feature_and_usage( $this->original_hpos_status );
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
	 * @testdox Should output nothing when the order's customer is not a user of the current site, as Billing and Shipping hide their details.
	 */
	public function test_outputs_nothing_when_customer_is_not_in_current_site(): void {
		$order = new WC_Order();
		$order->set_billing_country( 'BR' );
		$order->set_customer_id( self::MISSING_USER_ID );
		$order->update_meta_data( self::META_KEY, '52998224725' );

		$this->assertSame( '', $this->render_section( $order ) );
	}

	/**
	 * @testdox Should store the submitted value when the order screen fires its save action, with orders in the HPOS tables and in the posts table.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $uses_hpos Whether orders are stored in the HPOS tables.
	 */
	public function test_save_action_stores_value_in_both_order_storages( bool $uses_hpos ): void {
		$this->toggle_cot_feature_and_usage( $uses_hpos );
		$order_id = $this->create_brazil_order();
		remove_all_actions( 'woocommerce_process_shop_order_meta' );
		$this->sut->register();
		$_POST[ self::META_KEY ] = '529.982.247-25';

		// The HPOS order screen passes the order as the second argument, the posts screen passes the post.
		do_action( 'woocommerce_process_shop_order_meta', $order_id, $uses_hpos ? wc_get_order( $order_id ) : get_post( $order_id ) ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Documented where the order screens fire it.

		$order_value = wc_get_order( $order_id )->get_meta( self::META_KEY );
		$post_value  = get_post_meta( $order_id, self::META_KEY, true );
		// Storage cannot be switched back while an order exists in only one of the two.
		wc_get_order( $order_id )->delete( true );

		$this->assertSame( '52998224725', $order_value );
		$this->assertSame( $uses_hpos ? '' : '52998224725', $post_value );
		$this->assertSame( array(), WC_Admin_Meta_Boxes::$meta_box_errors );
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
	 * @testdox Should keep the stored value and report an error when the submitted value is only separators.
	 */
	public function test_save_rejects_value_of_only_separators(): void {
		$order_id = $this->create_brazil_order( '52998224725' );

		$this->save_order_with_submitted_value( $order_id, '---' );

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
	 * @testdox Should keep the stored value when the submitted value is not text.
	 */
	public function test_save_ignores_value_that_is_not_text(): void {
		$order_id                = $this->create_brazil_order( '52998224725' );
		$_POST[ self::META_KEY ] = array( '111.444.777-35' );

		$this->sut->handle_woocommerce_process_shop_order_meta( $order_id );

		$this->assertSame( '52998224725', wc_get_order( $order_id )->get_meta( self::META_KEY ) );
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
	 * @testdox Should store a submitted value when the address save before it moved the order away from Brazil.
	 */
	public function test_save_stores_value_after_country_changed_away_from_brazil(): void {
		$order_id = $this->create_brazil_order();
		$order    = wc_get_order( $order_id );
		$order->set_billing_country( 'US' );
		$order->save();

		$this->save_order_with_submitted_value( $order_id, '529.982.247-25' );

		$this->assertSame( '52998224725', wc_get_order( $order_id )->get_meta( self::META_KEY ) );
		$this->assertSame( array(), WC_Admin_Meta_Boxes::$meta_box_errors );
	}

	/**
	 * @testdox Should keep the stored value when the order's customer is not a user of the current site, as Billing and Shipping are not saved either.
	 */
	public function test_save_keeps_value_when_customer_is_not_in_current_site(): void {
		$order_id = $this->create_brazil_order( '52998224725' );
		$order    = wc_get_order( $order_id );
		$order->set_customer_id( self::MISSING_USER_ID );
		$order->save();

		$this->save_order_with_submitted_value( $order_id, '111.444.777-35' );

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
