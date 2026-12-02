<?php
declare( strict_types = 1 );

use Automattic\WooCommerce\Internal\Admin\EmailPreview\EmailPreview;

/**
 * WC_Email_Customer_Completed_Order test.
 *
 * @covers WC_Email_Customer_Completed_Order
 */
class WC_Email_Customer_Completed_Order_Test extends \WC_Unit_Test_Case {

	/**
	 * The System Under Test.
	 *
	 * @var WC_Email_Customer_Completed_Order
	 */
	private $sut;

	/**
	 * Load email classes and enable email improvements for each test.
	 */
	public function setUp(): void {
		parent::setUp();

		update_option( 'woocommerce_feature_email_improvements_enabled', 'yes' );

		$bootstrap = \WC_Unit_Tests_Bootstrap::instance();
		require_once $bootstrap->plugin_dir . '/includes/emails/class-wc-email.php';
		require_once $bootstrap->plugin_dir . '/includes/emails/class-wc-email-customer-completed-order.php';

		$this->sut = new WC_Email_Customer_Completed_Order();
	}

	/**
	 * @testdox Should use digital-appropriate subject and heading for virtual-only orders.
	 */
	public function test_virtual_only_order_uses_non_shipping_copy(): void {
		$virtual_product = \WC_Helper_Product::create_downloadable_product();
		$virtual_product->set_virtual( true );
		$virtual_product->save();

		$order = wc_create_order();
		$order->add_product( $virtual_product );
		$order->save();

		$this->sut->object = $order;

		$this->assertSame(
			'Your order from ' . wp_specialchars_decode( get_option( 'blogname' ), ENT_QUOTES ) . ' is complete!',
			$this->sut->get_subject(),
			'Virtual-only order should not use shipping subject copy'
		);
		$this->assertSame(
			'Your order is complete!',
			$this->sut->get_heading(),
			'Virtual-only order should not use shipping heading copy'
		);
	}

	/**
	 * @testdox Should keep shipping copy for physical and mixed orders.
	 *
	 * @testWith [false]
	 *           [true]
	 *
	 * @param bool $include_virtual Whether to also include a virtual product in the order.
	 */
	public function test_physical_and_mixed_orders_keep_shipping_copy( bool $include_virtual ): void {
		$physical_product = \WC_Helper_Product::create_simple_product();

		$order = wc_create_order();
		$order->add_product( $physical_product );

		if ( $include_virtual ) {
			$virtual_product = \WC_Helper_Product::create_downloadable_product();
			$virtual_product->set_virtual( true );
			$virtual_product->save();
			$order->add_product( $virtual_product );
		}

		$order->save();

		$this->sut->object = $order;

		$this->assertSame(
			'Your order from ' . wp_specialchars_decode( get_option( 'blogname' ), ENT_QUOTES ) . ' is on its way!',
			$this->sut->get_subject(),
			'Order with physical items should keep shipping subject copy'
		);
		$this->assertSame(
			'Good things are heading your way!',
			$this->sut->get_heading(),
			'Order with physical items should keep shipping heading copy'
		);
	}

	/**
	 * @testdox Should resolve default copy per order when the same email instance is reused.
	 */
	public function test_reused_email_instance_switches_copy_between_physical_and_virtual_orders(): void {
		$physical_product = \WC_Helper_Product::create_simple_product();
		$physical_order   = wc_create_order();
		$physical_order->add_product( $physical_product );
		$physical_order->save();

		$virtual_product = \WC_Helper_Product::create_simple_product();
		$virtual_product->set_virtual( true );
		$virtual_product->save();
		$virtual_order = wc_create_order();
		$virtual_order->add_product( $virtual_product );
		$virtual_order->save();

		$this->sut->object = $physical_order;
		$this->assertSame( 'Good things are heading your way!', $this->sut->get_heading() );

		$this->sut->object = $virtual_order;
		$this->assertSame( 'Your order is complete!', $this->sut->get_heading() );

		$this->sut->object = $physical_order;
		$this->assertSame( 'Good things are heading your way!', $this->sut->get_heading() );
	}

	/**
	 * @testdox Should preserve merchant-customised subject and heading for virtual-only orders.
	 */
	public function test_custom_subject_and_heading_are_not_overridden(): void {
		$this->sut->update_option( 'subject', 'Custom subject for {site_title}' );
		$this->sut->update_option( 'heading', 'Custom heading' );

		$virtual_product = \WC_Helper_Product::create_simple_product();
		$virtual_product->set_virtual( true );
		$virtual_product->save();

		$order = wc_create_order();
		$order->add_product( $virtual_product );
		$order->save();

		$this->sut->object = $order;

		$this->assertSame(
			'Custom subject for ' . wp_specialchars_decode( get_option( 'blogname' ), ENT_QUOTES ),
			$this->sut->get_subject(),
			'Custom subject should not be overridden for virtual-only orders'
		);
		$this->assertSame(
			'Custom heading',
			$this->sut->get_heading(),
			'Custom heading should not be overridden for virtual-only orders'
		);
	}

	/**
	 * @testdox Should keep legacy default copy when email improvements are disabled.
	 */
	public function test_legacy_copy_unchanged_when_email_improvements_disabled(): void {
		update_option( 'woocommerce_feature_email_improvements_enabled', 'no' );
		$email = new WC_Email_Customer_Completed_Order();

		$virtual_product = \WC_Helper_Product::create_simple_product();
		$virtual_product->set_virtual( true );
		$virtual_product->save();

		$order = wc_create_order();
		$order->add_product( $virtual_product );
		$order->save();

		$email->object = $order;

		$this->assertSame(
			'Your ' . wp_specialchars_decode( get_option( 'blogname' ), ENT_QUOTES ) . ' order is now complete',
			$email->get_subject()
		);
		$this->assertSame( 'Thanks for shopping with us', $email->get_heading() );
	}

	/**
	 * @testdox Should keep default shipping copy when no order object is set or in Email Preview.
	 */
	public function test_no_order_and_email_preview_keep_default_copy(): void {
		$this->assertSame(
			'Your order from {site_title} is on its way!',
			$this->sut->get_default_subject(),
			'Settings placeholder without an order should keep the default subject'
		);
		$this->assertSame(
			'Good things are heading your way!',
			$this->sut->get_default_heading(),
			'Settings placeholder without an order should keep the default heading'
		);

		$preview = new EmailPreview();
		$preview->set_email_type( 'WC_Email_Customer_Completed_Order' );
		$this->assertStringContainsString(
			'Good things are heading your way!',
			$preview->render(),
			'Email preview uses a mixed order and should keep the shipping heading'
		);
	}
}
