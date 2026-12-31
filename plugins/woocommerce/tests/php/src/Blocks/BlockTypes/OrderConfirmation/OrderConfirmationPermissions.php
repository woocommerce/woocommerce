<?php declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\BlockTypes\OrderConfirmation;

use Automattic\WooCommerce\Blocks\BlockTypes\OrderConfirmation\Status as StatusBlock;

/**
 * Test the view permissions shared by the order confirmation blocks.
 */
final class OrderConfirmationPermissions extends \WC_Unit_Test_Case {

	/**
	 * Let guests unlock orders with their billing email.
	 */
	public function set_up() {
		parent::set_up();

		update_option( 'woocommerce_enable_guest_checkout', 'yes' );
	}

	/**
	 * Clear the request state the blocks read.
	 */
	public function tear_down() {
		unset( $_GET['key'], $_POST['email'], $_POST['_wpnonce'] );

		parent::tear_down();
	}

	/**
	 * @testdox A guest who submits the billing email of an ordinary order may view it.
	 */
	public function test_matching_email_grants_access_to_a_guest_order(): void {
		$order = $this->create_aged_guest_order();

		$this->submit_email( $order->get_order_key(), $order->get_billing_email() );

		$this->assertSame(
			'full',
			$this->view_permissions( $order ),
			'The billing email of an ordinary guest order grants access'
		);
	}

	/**
	 * @testdox A guest who submits the placeholder billing email of an anonymized order may not view it.
	 */
	public function test_placeholder_email_does_not_grant_access(): void {
		$order = $this->create_aged_guest_order();
		\WC_Privacy_Erasers::remove_order_personal_data( $order );

		$order = wc_get_order( $order->get_id() );

		$this->submit_email( $order->get_order_key(), $order->get_billing_email() );

		$this->assertFalse(
			$this->view_permissions( $order ),
			'The placeholder billing email does not grant access'
		);
	}

	/**
	 * @testdox The grace period does not grant access to an anonymized order.
	 */
	public function test_grace_period_does_not_grant_access_to_an_anonymized_order(): void {
		$fresh_order = \WC_Helper_Order::create_order( 0 );
		$_GET['key'] = $fresh_order->get_order_key();

		$this->assertSame(
			'full',
			$this->view_permissions( $fresh_order ),
			'A freshly placed guest order is viewable within the grace period'
		);

		$anonymized_order = \WC_Helper_Order::create_order( 0 );
		\WC_Privacy_Erasers::remove_order_personal_data( $anonymized_order );

		$anonymized_order = wc_get_order( $anonymized_order->get_id() );
		$_GET['key']      = $anonymized_order->get_order_key();

		$this->assertFalse(
			$this->view_permissions( $anonymized_order ),
			'An anonymized order is not viewable within the grace period'
		);
	}

	/**
	 * @testdox The confirmation notice of an anonymized order is the same as that of any other guest order.
	 */
	public function test_notice_does_not_reveal_an_anonymized_order(): void {
		$order            = $this->create_aged_guest_order();
		$anonymized_order = $this->create_aged_guest_order();
		\WC_Privacy_Erasers::remove_order_personal_data( $anonymized_order );
		$anonymized_order = wc_get_order( $anonymized_order->get_id() );

		$_GET['key'] = $order->get_order_key();
		$notice      = $this->confirmation_notice( $order );
		$_GET['key'] = $anonymized_order->get_order_key();

		$this->assertStringContainsString( 'woocommerce-verify-email', $notice, 'An ordinary guest order shows the email form' );
		$this->assertSame( $notice, $this->confirmation_notice( $anonymized_order ), 'Both orders show the same notice' );

		$this->submit_email( $order->get_order_key(), 'someone-else@example.com' );
		$failed_notice = $this->confirmation_notice( $order );
		$this->submit_email( $anonymized_order->get_order_key(), $anonymized_order->get_billing_email() );

		$this->assertSame( $failed_notice, $this->confirmation_notice( $anonymized_order ), 'The placeholder email gets the same answer as a wrong email' );
	}

	/**
	 * Create a guest order placed long enough ago that the verification grace period has passed.
	 *
	 * @return \WC_Order
	 */
	private function create_aged_guest_order(): \WC_Order {
		$order = \WC_Helper_Order::create_order( 0 );
		$order->set_date_created( time() - DAY_IN_SECONDS );
		$order->save();

		return $order;
	}

	/**
	 * Populate the request as a visitor submitting the verification form would.
	 *
	 * @param string $order_key Order key to place in the query string.
	 * @param string $email     Email to submit.
	 */
	private function submit_email( string $order_key, string $email ): void {
		$_GET['key']       = $order_key;
		$_POST['email']    = $email;
		$_POST['_wpnonce'] = wp_create_nonce( 'wc_verify_email' );
	}

	/**
	 * Resolve the view permissions the confirmation blocks would apply to the order.
	 *
	 * @param \WC_Order $order Order object.
	 * @return string|false
	 */
	private function view_permissions( \WC_Order $order ) {
		return $this->block_proxy()->view_order_permissions_proxy( $order );
	}

	/**
	 * Render the notice the status block shows when the visitor cannot view the order.
	 *
	 * @param \WC_Order $order Order object.
	 * @return string
	 */
	private function confirmation_notice( \WC_Order $order ): string {
		return $this->block_proxy()->render_confirmation_notice_proxy( $order );
	}

	/**
	 * Build a confirmation block that exposes the shared permission methods.
	 *
	 * @return object
	 */
	private function block_proxy() {
		return new class() extends StatusBlock {
			// phpcs:ignore Squiz.Commenting.FunctionComment.Missing
			public function __construct() {
			}
			// phpcs:ignore Squiz.Commenting.FunctionComment.Missing
			public function view_order_permissions_proxy( $order ) {
				return $this->get_view_order_permissions( $order );
			}
			// phpcs:ignore Squiz.Commenting.FunctionComment.Missing
			public function render_confirmation_notice_proxy( $order ) {
				return $this->render_confirmation_notice( $order );
			}
		};
	}
}
