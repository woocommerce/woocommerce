<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\BlockTypes\OrderConfirmation;

use Automattic\WooCommerce\Blocks\BlockTypes\OrderConfirmation\AbstractOrderConfirmationBlock;
use Automattic\WooCommerce\Enums\OrderStatus;
use WC_Order;
use WC_Order_Refund;
use WC_Unit_Test_Case;

/**
 * Tests for order-confirmation order lookup and order key validation.
 */
final class AbstractOrderConfirmationBlockTest extends WC_Unit_Test_Case {
	/**
	 * The System Under Test.
	 *
	 * @var AbstractOrderConfirmationBlock
	 */
	private $sut;

	/**
	 * Set up the test proxy.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->sut = new class() extends AbstractOrderConfirmationBlock {
			// phpcs:ignore Squiz.Commenting.FunctionComment.Missing
			public function __construct() {
			}
			// phpcs:ignore Squiz.Commenting.FunctionComment.Missing
			public function has_valid_order_key_proxy( WC_Order $order ): bool {
				return $this->has_valid_order_key( $order );
			}
			// phpcs:ignore Squiz.Commenting.FunctionComment.Missing
			public function get_view_order_permissions_proxy( WC_Order $order ) {
				return $this->get_view_order_permissions( $order );
			}
			// phpcs:ignore Squiz.Commenting.FunctionComment.Missing
			protected function render_content( $order, $permission = false, $attributes = array(), $content = '' ) {
				return '';
			}
		};
	}

	/**
	 * @testdox An array order key is treated as invalid instead of reaching hash_equals().
	 */
	public function test_array_order_key_is_treated_as_invalid(): void {
		$order       = \WC_Helper_Order::create_order();
		$_GET['key'] = array( $order->get_order_key() );

		$this->assertFalse( $this->sut->has_valid_order_key_proxy( $order ), 'An array key must be rejected without reaching hash_equals().' );
	}

	/**
	 * @testdox A string order key still validates.
	 */
	public function test_string_order_key_still_validates(): void {
		$order       = \WC_Helper_Order::create_order();
		$_GET['key'] = $order->get_order_key();

		$this->assertTrue( $this->sut->has_valid_order_key_proxy( $order ), 'A valid string key must keep validating.' );
	}

	/**
	 * @testdox After the grace period, the billing email unlocks a guest order only while guest checkout is on.
	 */
	public function test_billing_email_unlocks_guest_order_with_guest_checkout(): void {
		$order = wc_create_order();
		$order->set_billing_email( 'guest-unlock@example.com' );
		$order->set_date_created( time() - HOUR_IN_SECONDS );
		$order->save();
		$_GET['key']       = $order->get_order_key();
		$_POST['_wpnonce'] = wp_create_nonce( 'wc_verify_email' );
		$_POST['email']    = strtoupper( $order->get_billing_email() );

		update_option( 'woocommerce_enable_guest_checkout', 'yes' );
		$with_guest_checkout = $this->sut->get_view_order_permissions_proxy( $order );
		update_option( 'woocommerce_enable_guest_checkout', 'no' );
		$without_guest_checkout = $this->sut->get_view_order_permissions_proxy( $order );

		unset( $_GET['key'], $_POST['_wpnonce'], $_POST['email'] );
		delete_option( 'woocommerce_enable_guest_checkout' );

		$this->assertSame( 'full', $with_guest_checkout );
		$this->assertFalse( $without_guest_checkout );
	}

	/**
	 * @testdox A user who can read private orders sees a guest order after the grace period without entering the email.
	 */
	public function test_store_staff_can_view_guest_order(): void {
		$order = wc_create_order();
		$order->set_billing_email( 'guest-staff@example.com' );
		$order->set_date_created( time() - HOUR_IN_SECONDS );
		$order->save();
		$_GET['key'] = $order->get_order_key();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );

		$permission = $this->sut->get_view_order_permissions_proxy( $order );

		unset( $_GET['key'] );
		wp_set_current_user( 0 );

		$this->assertSame( 'full', $permission );
	}

	/**
	 * @testdox The billing email never unlocks another customer's order, even when a subclass permits email verification.
	 */
	public function test_billing_email_does_not_unlock_customer_order_for_permissive_subclass(): void {
		$sut   = new class() extends AbstractOrderConfirmationBlock {
			// phpcs:ignore Squiz.Commenting.FunctionComment.Missing
			public function __construct() {
			}
			// phpcs:ignore Squiz.Commenting.FunctionComment.Missing
			public function get_view_order_permissions_proxy( WC_Order $order ) {
				return $this->get_view_order_permissions( $order );
			}
			// phpcs:ignore Squiz.Commenting.FunctionComment.Missing
			protected function email_verification_permitted( $order ) {
				return true;
			}
			// phpcs:ignore Squiz.Commenting.FunctionComment.Missing
			protected function render_content( $order, $permission = false, $attributes = array(), $content = '' ) {
				return '';
			}
		};
		$order = wc_create_order( array( 'customer_id' => self::factory()->user->create( array( 'role' => 'customer' ) ) ) );
		$order->set_billing_email( 'customer-unlock@example.com' );
		$order->save();
		wp_set_current_user( 0 );
		$_GET['key']       = $order->get_order_key();
		$_POST['_wpnonce'] = wp_create_nonce( 'wc_verify_email' );
		$_POST['email']    = $order->get_billing_email();
		update_option( 'woocommerce_enable_guest_checkout', 'yes' );

		$permission = $sut->get_view_order_permissions_proxy( $order );

		unset( $_GET['key'], $_POST['_wpnonce'], $_POST['email'] );
		delete_option( 'woocommerce_enable_guest_checkout' );

		$this->assertFalse( $permission );
	}

	/**
	 * @testdox The status block shows the invalid order message for a refund ID.
	 *
	 * @testWith [null]
	 *           ["wc_order_incorrect"]
	 *
	 * @param string|null $order_key Order key in the URL, or null when it is missing.
	 */
	public function test_status_block_shows_invalid_order_message_for_refund_id( ?string $order_key ): void {
		$html = $this->render_order_received_block( 'order-confirmation-status', $this->create_refund()->get_id(), $order_key );

		$this->assertStringContainsString( 'Please check your email for the order confirmation.', $html, 'A refund ID must get the same message as an unknown order.' );
		$this->assertStringContainsString( 'give your email a quick check for the confirmation.', $html, 'A refund ID must get the same notice as an unknown order.' );
	}

	/**
	 * @testdox The downloads blocks render nothing for a refund ID.
	 *
	 * @testWith ["order-confirmation-downloads", null]
	 *           ["order-confirmation-downloads", "wc_order_incorrect"]
	 *           ["order-confirmation-downloads-wrapper", null]
	 *           ["order-confirmation-downloads-wrapper", "wc_order_incorrect"]
	 *
	 * @param string      $block_name Block name without the namespace.
	 * @param string|null $order_key  Order key in the URL, or null when it is missing.
	 */
	public function test_downloads_blocks_render_nothing_for_refund_id( string $block_name, ?string $order_key ): void {
		$html = $this->render_order_received_block( $block_name, $this->create_refund()->get_id(), $order_key );

		$this->assertSame( '', $html, 'A refund ID must not show any downloads.' );
	}

	/**
	 * @testdox The status block shows the order for a valid order ID and key.
	 */
	public function test_status_block_shows_order_for_valid_order_id_and_key(): void {
		$order = wc_create_order();
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();

		$html = $this->render_order_received_block( 'order-confirmation-status', $order->get_id(), $order->get_order_key() );

		$this->assertStringContainsString( 'Order completed', $html, 'The status block must show the status of the order.' );
	}

	/**
	 * Create a refund for a guest order.
	 *
	 * @return WC_Order_Refund
	 */
	private function create_refund(): WC_Order_Refund {
		$refund = new WC_Order_Refund();
		$refund->set_parent_id( wc_create_order()->get_id() );
		$refund->save();

		return $refund;
	}

	/**
	 * Render a registered block as the order received page does for the ID and key in the URL.
	 *
	 * @param string      $block_name Block name without the namespace.
	 * @param int         $order_id   Order ID in the URL.
	 * @param string|null $order_key  Order key in the URL, or null when it is missing.
	 * @return string
	 */
	private function render_order_received_block( string $block_name, int $order_id, ?string $order_key ): string {
		set_query_var( 'order-received', $order_id );

		if ( null !== $order_key ) {
			$_GET['key'] = $order_key;
		}

		return do_blocks( "<!-- wp:woocommerce/{$block_name} --><p>Inner content</p><!-- /wp:woocommerce/{$block_name} -->" );
	}
}
