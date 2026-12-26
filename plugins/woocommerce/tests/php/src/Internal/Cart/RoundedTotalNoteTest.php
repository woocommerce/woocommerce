<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Cart;

use Automattic\WooCommerce\Internal\Cart\RoundedTotalNote;
use WC_Helper_Product;
use WC_Tax;
use WC_Unit_Test_Case;

/**
 * Tests for the RoundedTotalNote class.
 */
class RoundedTotalNoteTest extends WC_Unit_Test_Case {

	/**
	 * The System Under Test.
	 *
	 * @var RoundedTotalNote
	 */
	private $sut;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->sut = new RoundedTotalNote();

		update_option( 'woocommerce_currency', 'GBP' );
		update_option( 'woocommerce_default_country', 'GB' );
		update_option( 'woocommerce_tax_based_on', 'billing' );
		foreach ( array(
			'GB' => '20.0000',
			'NL' => '21.0000',
		) as $country => $rate ) {
			WC_Tax::_insert_tax_rate(
				array(
					'tax_rate_country'  => $country,
					'tax_rate'          => $rate,
					'tax_rate_name'     => 'VAT',
					'tax_rate_priority' => '1',
					'tax_rate_order'    => '1',
				)
			);
		}
	}

	/**
	 * Tear down test fixtures.
	 */
	public function tearDown(): void {
		WC()->cart->empty_cart();
		WC()->customer->set_is_vat_exempt( false );
		parent::tearDown();
	}

	/**
	 * @testdox Explains a line total that doesn't equal the unit price shown × quantity.
	 * @testWith ["1.66", 3, "yes", "no", "incl", "GB", "Rounded to £5.98 from 3 units priced £1.992 (incl. VAT), shown as £1.99 in your cart."]
	 *           ["9.99", 3, "yes", "yes", "excl", "GB", "Rounded to £24.97 after working out VAT on the whole line."]
	 *           ["0.207", 200, "yes", "yes", "excl", "GB", "Rounded to £34.50 from 200 units priced £0.1725 (excl. VAT), shown as £0.17 in your cart."]
	 *           ["1.995", 3, "yes", "yes", "excl", "GB", "Rounded to £4.99 from 3 units priced £1.6625 (excl. VAT), shown as £1.67 in your cart."]
	 *           ["1.995", 2, "no", "no", "excl", "GB", "Rounded to £3.99 from 2 units priced £1.995, shown as £2.00 in your cart."]
	 *           ["0.207", 2, "no", "no", "excl", "GB", "Rounded to £0.41 from 2 units priced £0.207, shown as £0.21 in your cart."]
	 *           ["1.41", 7, "yes", "yes", "incl", "NL", "Rounded to £9.95 from 7 units priced £1.42175 (incl. VAT), shown as £1.42 in your cart."]
	 *           ["1.99", 3, "yes", "yes", "incl", "NL", "Rounded to £6.01 after working out VAT on the whole line."]
	 *           ["9.99", 3, "yes", "yes", "incl", "US", "Rounded to £24.97 after working out VAT on the whole line."]
	 *           ["0.207", 3, "yes", "no", "incl", "GB", "Rounded to £0.74 after working out VAT on the whole line."]
	 *
	 * @param string $price              Product price.
	 * @param int    $quantity           Quantity.
	 * @param string $calc_taxes         Whether taxes are enabled.
	 * @param string $prices_include_tax Whether prices are entered including tax.
	 * @param string $display            Cart tax display.
	 * @param string $country            Customer country.
	 * @param string $expected           Note text.
	 */
	public function test_explains_lines_that_do_not_add_up( string $price, int $quantity, string $calc_taxes, string $prices_include_tax, string $display, string $country, string $expected ): void {
		$this->add_to_cart( $price, $quantity, $calc_taxes, $prices_include_tax, $display, $country );

		$this->assertSame( $expected, $this->get_only_note() );
	}

	/**
	 * @testdox Uses a tax label filtered to HTML as plain text in the note.
	 */
	public function test_note_uses_plain_text_tax_labels(): void {
		$label = fn() => '<small class="tax_label">(incl. VAT)</small>';
		add_filter( 'woocommerce_countries_inc_tax_or_vat', $label );
		$this->add_to_cart( '1.66', 3, 'yes', 'no', 'incl', 'GB' );
		$note = $this->get_only_note();
		remove_filter( 'woocommerce_countries_inc_tax_or_vat', $label );

		$this->assertSame( 'Rounded to £5.98 from 3 units priced £1.992 (incl. VAT), shown as £1.99 in your cart.', $note );
	}

	/**
	 * @testdox Leaves a line alone when the unit price shown × quantity equals the line total.
	 * @testWith ["1.99", 3, "yes", "yes", "incl", "GB"]
	 *           ["1.41", 1, "yes", "yes", "incl", "NL"]
	 *           ["2.10", 4, "no", "no", "excl", "GB"]
	 *           ["1.995", 1, "no", "no", "excl", "GB"]
	 *           ["1.995", 1, "yes", "yes", "excl", "GB"]
	 *
	 * @param string $price              Product price.
	 * @param int    $quantity           Quantity.
	 * @param string $calc_taxes         Whether taxes are enabled.
	 * @param string $prices_include_tax Whether prices are entered including tax.
	 * @param string $display            Cart tax display.
	 * @param string $country            Customer country.
	 */
	public function test_leaves_lines_that_add_up( string $price, int $quantity, string $calc_taxes, string $prices_include_tax, string $display, string $country ): void {
		$this->add_to_cart( $price, $quantity, $calc_taxes, $prices_include_tax, $display, $country );

		$this->assertSame( array(), $this->sut->get_notes( WC()->cart ) );
	}

	/**
	 * @testdox Explains a line in a currency without decimals.
	 */
	public function test_explains_lines_in_currencies_without_decimals(): void {
		update_option( 'woocommerce_currency', 'JPY' );
		update_option( 'woocommerce_price_num_decimals', '0' );
		$this->add_to_cart( '199.5', 3, 'no', 'no', 'excl', 'GB' );

		$this->assertSame( 'Rounded to ¥599 from 3 units priced ¥199.5, shown as ¥200 in your cart.', $this->get_only_note() );
	}

	/**
	 * @testdox Lists the notes in the Store API cart, for the blocks.
	 */
	public function test_store_api_cart_lists_notes(): void {
		$cart_item = $this->add_to_cart( '1.66', 3, 'yes', 'no', 'incl', 'GB' );

		$notes = rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/wc/store/v1/cart' ) )->get_data()['__experimentalNotes'];

		$this->assertSame(
			array(
				array(
					'code'    => 'rounded_line_total',
					'message' => 'Rounded to £5.98 from 3 units priced £1.992 (incl. VAT), shown as £1.99 in your cart.',
					'target'  => $cart_item['key'],
				),
			),
			$notes
		);
	}

	/**
	 * Configure taxes, then add a product to an empty cart.
	 *
	 * @param string $price              Product price.
	 * @param int    $quantity           Quantity.
	 * @param string $calc_taxes         Whether taxes are enabled.
	 * @param string $prices_include_tax Whether prices are entered including tax.
	 * @param string $display            Cart tax display.
	 * @param string $country            Customer country.
	 * @return array The cart item.
	 */
	private function add_to_cart( string $price, int $quantity, string $calc_taxes, string $prices_include_tax, string $display, string $country ): array {
		update_option( 'woocommerce_calc_taxes', $calc_taxes );
		update_option( 'woocommerce_prices_include_tax', $prices_include_tax );
		update_option( 'woocommerce_tax_display_cart', $display );
		WC()->customer->set_billing_country( $country );
		WC()->customer->set_shipping_country( $country );
		WC()->cart->empty_cart();

		$product = WC_Helper_Product::create_simple_product(
			true,
			array(
				'regular_price' => $price,
				'virtual'       => true,
			)
		);
		WC()->cart->add_to_cart( $product->get_id(), $quantity );
		WC()->cart->calculate_totals();

		return current( WC()->cart->get_cart() );
	}

	/**
	 * Get the cart's only note.
	 *
	 * @return string The note's message.
	 */
	private function get_only_note(): string {
		$notes = $this->sut->get_notes( WC()->cart );
		$this->assertCount( 1, $notes );

		return $notes[0]['message'];
	}
}
