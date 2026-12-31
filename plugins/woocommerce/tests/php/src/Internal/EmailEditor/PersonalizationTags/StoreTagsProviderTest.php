<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\EmailEditor\PersonalizationTags;

use Automattic\WooCommerce\Admin\Features\Fulfillments\Fulfillment;
use Automattic\WooCommerce\EmailEditor\Engine\Logger\Email_Editor_Logger;
use Automattic\WooCommerce\EmailEditor\Engine\PersonalizationTags\Personalization_Tags_Registry;
use Automattic\WooCommerce\EmailEditor\Engine\Personalizer;
use Automattic\WooCommerce\Internal\EmailEditor\PersonalizationTags\StoreTagsProvider;
use Automattic\WooCommerce\Internal\EmailEditor\WCTransactionalEmails\WCTransactionalEmailPostsGenerator;
use WC_Helper_Order;
use WC_Unit_Test_Case;

/**
 * Tests for the StoreTagsProvider class: which store values an email shows.
 */
class StoreTagsProviderTest extends WC_Unit_Test_Case {

	/**
	 * Registry with the store tags registered.
	 *
	 * @var Personalization_Tags_Registry
	 */
	private $registry;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();
		if ( ! class_exists( \WC_Email::class ) ) {
			require_once WC_ABSPATH . 'includes/emails/class-wc-email.php';
		}
		$this->registry = new Personalization_Tags_Registry( new Email_Editor_Logger() );
		( new StoreTagsProvider() )->register_tags( $this->registry );
	}

	/**
	 * @testdox Uses the email's sender name and address when the email sets them.
	 */
	public function test_store_name_and_email_from_wc_email(): void {
		$wc_email = $this->create_wc_email( 'Shop Team', 'team@example.com' );

		$this->assertSame( 'Shop Team', $this->value( 'store-name', array( 'wc_email' => $wc_email ) ) );
		$this->assertSame( 'team@example.com', $this->value( 'store-email', array( 'wc_email' => $wc_email ) ) );
	}

	/**
	 * @testdox Falls back to the site name, with quotes decoded, and the admin email.
	 */
	public function test_store_name_and_email_fallbacks(): void {
		update_option( 'blogname', "Pavel's \"Best\" Shop" );
		update_option( 'admin_email', 'admin@example.com' );

		$this->assertSame( "Pavel's \"Best\" Shop", $this->value( 'store-name', array( 'wc_email' => $this->create_wc_email( '', 'team@example.com' ) ) ) );
		$this->assertSame( 'admin@example.com', $this->value( 'store-email', array() ) );
	}

	/**
	 * @testdox Shows the store name and address as text in HTML content.
	 */
	public function test_store_name_and_address_are_escaped_in_html(): void {
		update_option( 'woocommerce_store_address', '<i>1 Main St</i>' );
		$personalizer = new Personalizer( $this->registry );
		$personalizer->set_context( array( 'wc_email' => $this->create_wc_email( '<b>Shop</b> & Co', 'team@example.com' ) ) );

		$html = $personalizer->personalize_content( '<p><!--[woocommerce/store-name]--> <!--[woocommerce/store-address]--></p>' );

		$this->assertStringContainsString( '&lt;b&gt;Shop&lt;/b&gt; &amp; Co', $html );
		$this->assertStringContainsString( '&lt;i&gt;1 Main St&lt;/i&gt;', $html );
		$this->assertStringNotContainsString( '<b>', $html );
		$this->assertStringNotContainsString( '<i>', $html );
	}

	/**
	 * @testdox Shows the customer note with its line breaks, and nothing without a note.
	 */
	public function test_admin_order_note(): void {
		$wc_email                = $this->create_wc_email( '', '' );
		$wc_email->customer_note = "First line\nSecond line";

		$this->assertSame( "First line<br />\nSecond line", $this->value( 'admin-order-note', array( 'wc_email' => $wc_email ) ) );
		$this->assertSame( '', $this->value( 'admin-order-note', array( 'wc_email' => $this->create_wc_email( '', '' ) ) ) );
	}

	/**
	 * @testdox The email heading tag shows the heading of the email being sent.
	 */
	public function test_email_heading_uses_the_email_heading(): void {
		require_once WC_ABSPATH . 'includes/emails/class-wc-email-customer-processing-order.php';

		$this->assertSame( 'Thank you for your order', $this->value( 'email-heading', array( 'wc_email' => new \WC_Email_Customer_Processing_Order() ) ) );
		$this->assertSame( '', $this->value( 'email-heading', array() ) );
	}

	/**
	 * @testdox The email heading tag escapes the heading exactly once in HTML.
	 */
	public function test_email_heading_is_escaped_once_in_html(): void {
		require_once WC_ABSPATH . 'includes/emails/class-wc-email-customer-processing-order.php';
		add_filter(
			'woocommerce_email_heading_customer_processing_order',
			function () {
				return 'Packed & ready';
			}
		);

		$personalizer = new Personalizer( $this->registry );
		$personalizer->set_context( array( 'wc_email' => new \WC_Email_Customer_Processing_Order() ) );

		$this->assertSame( '<h2>Packed &amp; ready</h2>', $personalizer->personalize_content( '<h2><!--[woocommerce/email-heading]--></h2>' ) );
	}

	/**
	 * @testdox The block completed order email uses completion copy for virtual-only orders and shipping copy otherwise.
	 *
	 * @testWith [true, "Your order is complete!", "Good things are heading your way!"]
	 *           [false, "Good things are heading your way!", "Your order is complete!"]
	 *
	 * @param bool   $virtual_only Whether the order holds only a virtual product.
	 * @param string $expected     Heading the email should show.
	 * @param string $unexpected   Heading the email should not show.
	 */
	public function test_block_completed_order_heading_follows_the_order( bool $virtual_only, string $expected, string $unexpected ): void {
		update_option( 'woocommerce_feature_email_improvements_enabled', 'yes' );
		require_once WC_ABSPATH . 'includes/emails/class-wc-email-customer-completed-order.php';

		$product = \WC_Helper_Product::create_simple_product();
		if ( $virtual_only ) {
			$product->set_virtual( true );
			$product->save();
		}
		$order = wc_create_order();
		$order->add_product( $product );
		$order->save();

		$email         = new \WC_Email_Customer_Completed_Order();
		$email->object = $order;

		$personalizer = new Personalizer( $this->registry );
		$personalizer->set_context( array( 'wc_email' => $email ) );
		$html = $personalizer->personalize_content( WCTransactionalEmailPostsGenerator::render_block_template_html( $email ) );

		$this->assertStringContainsString( $expected, $html );
		$this->assertStringNotContainsString( $unexpected, $html );
	}

	/**
	 * @testdox The block fulfillment created email heading matches the number of fulfilled items.
	 *
	 * @testWith [1, "Your item is on the way!"]
	 *           [2, "Your items are on the way!"]
	 *
	 * @param int    $quantity Quantity fulfilled per order item.
	 * @param string $expected Heading the email should show.
	 */
	public function test_block_fulfillment_created_heading_follows_the_items( int $quantity, string $expected ): void {
		$email = $this->create_fulfillment_email( $quantity );

		$personalizer = new Personalizer( $this->registry );
		$personalizer->set_context( array( 'wc_email' => $email ) );
		$html = $personalizer->personalize_content( WCTransactionalEmailPostsGenerator::render_block_template_html( $email ) );

		$this->assertStringContainsString( $expected, $html );
	}

	/**
	 * Build a triggered fulfillment created email whose fulfillment covers the order at the given quantity.
	 *
	 * @param int $quantity Quantity fulfilled per order item.
	 * @return \WC_Email_Customer_Fulfillment_Created
	 */
	private function create_fulfillment_email( int $quantity ): \WC_Email_Customer_Fulfillment_Created {
		require_once WC_ABSPATH . 'includes/emails/class-wc-email-customer-fulfillment-created.php';

		$order = WC_Helper_Order::create_order();
		$items = array();
		foreach ( array_keys( $order->get_items() ) as $item_id ) {
			$items[] = array(
				'item_id' => $item_id,
				'qty'     => $quantity,
			);
		}

		$fulfillment = new Fulfillment();
		$fulfillment->set_items( $items );

		// The fulfillment is private on the email, so triggering is the only way to attach it.
		$email = new \WC_Email_Customer_Fulfillment_Created();
		$email->trigger( $order->get_id(), $fulfillment, $order );

		return $email;
	}

	/**
	 * Resolves a tag in the given context.
	 *
	 * @param string $tag     Tag name without the woocommerce/ prefix.
	 * @param array  $context Personalization context.
	 */
	private function value( string $tag, array $context ): string {
		return $this->registry->get_by_token( "[woocommerce/{$tag}]" )->execute_callback( $context );
	}

	/**
	 * Email with the given sender.
	 *
	 * @param string $from_name    Sender name.
	 * @param string $from_address Sender address.
	 * @return \WC_Email&\PHPUnit\Framework\MockObject\MockObject
	 */
	private function create_wc_email( string $from_name, string $from_address ) {
		$wc_email = $this->createMock( \WC_Email::class );
		$wc_email->method( 'get_from_name' )->willReturn( $from_name );
		$wc_email->method( 'get_from_address' )->willReturn( $from_address );
		return $wc_email;
	}
}
