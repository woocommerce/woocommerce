<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Admin\Orders;

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Internal\Admin\Orders\Edit;
use Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper;
use Automattic\WooCommerce\RestApi\UnitTests\HPOSToggleTrait;
use Automattic\WooCommerce\RestApi\UnitTests\LoggerSpyTrait;

require_once WC_ABSPATH . 'includes/admin/wc-meta-box-functions.php';

/**
 * Tests for saving an order from the order edit screen.
 */
class EditTest extends \WC_Unit_Test_Case {
	use HPOSToggleTrait;
	use LoggerSpyTrait;

	/**
	 * Ensure permanent HPOS tables exist before per-test transactions start.
	 */
	public static function wpSetUpBeforeClass(): void {
		self::setup_cot_tables();
	}

	/**
	 * Set up an admin user and an environment without pending meta box errors.
	 */
	public function setUp(): void {
		parent::setUp();

		add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
		\WC_Admin_Meta_Boxes::$meta_box_errors = array();
	}

	/**
	 * Clear the static state of the meta boxes class.
	 */
	public function tearDown(): void {
		\WC_Admin_Meta_Boxes::$meta_box_errors = array();
		$this->set_saved_meta_boxes( false );

		parent::tearDown();
	}

	/**
	 * @testdox A save missing a required field returns to the order with an error notice, and runs nothing after the failure.
	 *
	 * @dataProvider provider_missing_fields
	 *
	 * @param bool     $hpos           Whether orders are stored in the HPOS tables.
	 * @param string[] $missing_fields Fields to leave out of the request.
	 */
	public function test_save_with_missing_fields_returns_to_order_with_notice( bool $hpos, array $missing_fields ): void {
		$this->toggle_cot_feature_and_usage( $hpos );
		$order   = $this->create_order();
		$item_id = current( $order->get_items() )->get_id();

		$later_steps = 0;
		add_action(
			'woocommerce_process_shop_order_meta',
			function () use ( &$later_steps ) {
				++$later_steps;
			},
			45
		);

		add_filter(
			'woocommerce_redirect_order_location',
			function () {
				return 'https://example.com/order-updated';
			}
		);

		add_filter(
			'woocommerce_order_number',
			function () {
				return 'A-100';
			}
		);

		$redirect = $this->save_order( $hpos, $order, $missing_fields );

		$this->assertSame( $order->get_edit_order_url(), $redirect, 'The merchant should return to the same order, whatever the filter for successful updates returns.' );

		$this->assertCount( 1, \WC_Admin_Meta_Boxes::$meta_box_errors, 'One error notice should be added.' );
		$this->assertStringContainsString(
			sprintf( 'Some changes to order <a href="%s">#A-100</a> weren\'t saved.', esc_url( $order->get_edit_order_url() ) ),
			\WC_Admin_Meta_Boxes::$meta_box_errors[0],
			'The notice should link to the order, because another user may see it on a different page.'
		);

		$saved_order = wc_get_order( $order->get_id() );
		$this->assertSame( OrderStatus::ON_HOLD, $saved_order->get_status(), 'The status should not change.' );
		$this->assertSame( 3, $saved_order->get_item( $item_id )->get_quantity(), 'Items are saved before the failure.' );
		$this->assertSame( 0, $later_steps, 'Steps after the failure should not run.' );

		$this->assertLogged(
			'error',
			'Some order changes were not saved',
			array(
				'missing_fields' => $missing_fields,
				'order_id'       => $order->get_id(),
			)
		);
	}

	/**
	 * Fields to leave out of the request, for each order storage.
	 *
	 * @return array<string, array{bool, string[]}>
	 */
	public function provider_missing_fields(): array {
		$cases = array(
			'status'         => array( 'order_status' ),
			'payment method' => array( '_payment_method' ),
			'hour'           => array( 'order_date_hour' ),
			'minute'         => array( 'order_date_minute' ),
			'second'         => array( 'order_date_second' ),
			'whole time'     => array( 'order_date_hour', 'order_date_minute', 'order_date_second' ),
		);

		$data = array();
		foreach ( $cases as $name => $missing_fields ) {
			$data[ "HPOS, $name" ]  = array( true, $missing_fields );
			$data[ "posts, $name" ] = array( false, $missing_fields );
		}
		return $data;
	}

	/**
	 * Create an on-hold order with one item.
	 *
	 * @return \WC_Order
	 */
	private function create_order(): \WC_Order {
		$order = OrderHelper::create_order();
		$order->set_status( OrderStatus::ON_HOLD );
		$order->save();
		return $order;
	}

	/**
	 * Submit the order form, changing the item quantity to 3 and the status to processing.
	 *
	 * @param bool      $hpos           Whether orders are stored in the HPOS tables.
	 * @param \WC_Order $order          Order to save.
	 * @param string[]  $missing_fields Fields to leave out of the request.
	 * @return string URL the request redirects to, empty when it does not redirect.
	 */
	private function save_order( bool $hpos, \WC_Order $order, array $missing_fields ): string {
		$item_id = current( $order->get_items() )->get_id();
		$request = array(
			'action'                 => 'edit_order',
			'post_ID'                => $order->get_id(),
			'woocommerce_meta_nonce' => wp_create_nonce( 'woocommerce_save_data' ),
			'_wpnonce'               => wp_create_nonce( 'update-order_' . $order->get_id() ),
			'order_status'           => 'wc-processing',
			'_payment_method'        => '',
			'order_date'             => '2026-01-20',
			'order_date_hour'        => '09',
			'order_date_minute'      => '05',
			'order_date_second'      => '07',
			'order_item_id'          => array( $item_id ),
			'order_item_qty'         => array( $item_id => 3 ),
		);

		$_POST    = array_diff_key( $request, array_flip( $missing_fields ) );
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The request includes the nonces the code under test verifies.

		// The code under test exits after redirecting, so stop it at the redirect.
		$redirect_exception = new \RuntimeException( 'Redirected.' );
		$redirect           = '';
		add_filter(
			'wp_redirect',
			function ( $location ) use ( &$redirect, $redirect_exception ) {
				$redirect = $location;
				throw $redirect_exception;
			}
		);

		try {
			if ( $hpos ) {
				set_current_screen( 'woocommerce_page_wc-orders' );
				( new Edit() )->setup( $order );
			} else {
				( new \WC_Admin_Meta_Boxes() )->save_meta_boxes( $order->get_id(), get_post( $order->get_id() ) );
			}
		} catch ( \RuntimeException $e ) {
			if ( $e !== $redirect_exception ) {
				throw $e;
			}
		}

		return $redirect;
	}

	/**
	 * Set whether meta boxes were already saved in this request.
	 *
	 * @param bool $saved Value to set.
	 */
	private function set_saved_meta_boxes( bool $saved ): void {
		$property = new \ReflectionProperty( \WC_Admin_Meta_Boxes::class, 'saved_meta_boxes' );
		$property->setAccessible( true );
		$property->setValue( null, $saved );
	}
}
