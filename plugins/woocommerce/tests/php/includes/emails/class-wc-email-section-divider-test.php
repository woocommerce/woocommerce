<?php
declare( strict_types = 1 );

/**
 * Section divider tests for the `email-order-details.php` and `email-addresses.php` templates.
 */
class WC_Email_Section_Divider_Test extends \WC_Unit_Test_Case {

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();
		update_option( 'woocommerce_feature_email_improvements_enabled', 'yes' );
	}

	/**
	 * Renders an email template for an order.
	 *
	 * @param string   $template Template name.
	 * @param WC_Order $order    Order.
	 * @return string
	 */
	private function render_template( string $template, WC_Order $order ): string {
		return wc_get_template_html(
			$template,
			array(
				'order'         => $order,
				'sent_to_admin' => false,
				'plain_text'    => false,
				'email'         => new WC_Email(),
			)
		);
	}

	/**
	 * Creates an order with an optional customer note.
	 *
	 * @param string $note Customer note.
	 * @return WC_Order
	 */
	private function create_order( string $note = '' ): WC_Order {
		$order = wc_create_order();
		$order->set_customer_note( $note );
		$order->save();
		return $order;
	}

	/**
	 * @testdox Order details print one divider per section break and mark the wrapper.
	 * @testWith ["", 1]
	 *           ["Leave at the door.", 2]
	 *
	 * @param string $note             Customer note.
	 * @param int    $expected_dividers Expected number of dividers.
	 */
	public function test_order_details_print_dividers( string $note, int $expected_dividers ): void {
		$content = $this->render_template( 'emails/email-order-details.php', $this->create_order( $note ) );

		$this->assertStringContainsString( 'class="has-section-dividers"', $content, 'The wrapper should tell the styles that dividers are printed' );
		$this->assertSame( $expected_dividers, substr_count( $content, '<hr class="email-section-divider"' ), 'Each section break should have one divider' );
	}

	/**
	 * @testdox Addresses print a divider above them.
	 */
	public function test_addresses_print_divider(): void {
		$content = $this->render_template( 'emails/email-addresses.php', $this->create_order() );

		$this->assertSame( 1, substr_count( $content, '<hr class="email-section-divider"' ), 'The addresses should have one divider above them' );
	}

	/**
	 * @testdox No dividers or wrapper class are printed when the divider filter is off.
	 */
	public function test_no_dividers_when_filter_is_off(): void {
		add_filter( 'woocommerce_email_body_display_section_divider', '__return_false' );
		$order = $this->create_order( 'Leave at the door.' );

		$content = $this->render_template( 'emails/email-order-details.php', $order ) . $this->render_template( 'emails/email-addresses.php', $order );

		$this->assertStringNotContainsString( '<hr', $content, 'No dividers should be printed' );
		$this->assertStringNotContainsString( 'has-section-dividers', $content, 'The wrapper should not be marked' );
	}

	/**
	 * @testdox Table bottom borders are hidden only when the dividers are printed.
	 * @testWith [true, false]
	 *           [false, true]
	 *
	 * @param bool $display_dividers Whether the divider filter is on.
	 * @param bool $expect_borders   Whether the table bottom borders should show.
	 */
	public function test_table_borders_depend_on_dividers( bool $display_dividers, bool $expect_borders ): void {
		add_filter( 'woocommerce_email_body_display_section_divider', $display_dividers ? '__return_true' : '__return_false' );
		$content = $this->render_template( 'emails/email-order-details.php', $this->create_order( 'Leave at the door.' ) );

		$html = ( new WC_Email() )->style_inline( '<div id="body_content">' . $content . '</div>' );

		$this->assertSame( 1, preg_match( '/<tr class="order-customer-note">\s*<td[^>]*style="([^"]*)"/', $html, $matches ), 'The note cell should be styled' );
		$this->assertSame( $expect_borders, str_contains( $matches[1], 'border-bottom: 1px solid' ), 'The note border should show only without dividers' );
	}

	/**
	 * @testdox Dividers use the colour that matches the email body.
	 */
	public function test_divider_colour_follows_body_colour(): void {
		update_option( 'woocommerce_email_body_background_color', '#1e1e1e' );
		$content = $this->render_template( 'emails/email-addresses.php', $this->create_order() );

		$html = ( new WC_Email() )->style_inline( '<div id="body_content">' . $content . '</div>' );

		$this->assertMatchesRegularExpression( '/<hr class="email-section-divider" style="[^"]*border-top: 1px solid rgba\(255, ?255, ?255, ?\.2\);"/', $html, 'The divider should be light on a dark body' );
	}
}
