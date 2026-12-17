<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Admin\Orders;

use Automattic\WooCommerce\Internal\Admin\Orders\CustomerNameFormatter;

/**
 * Tests for the CustomerNameFormatter class.
 */
class CustomerNameFormatterTest extends \WC_Unit_Test_Case {

	/**
	 * The System Under Test.
	 *
	 * @var CustomerNameFormatter
	 */
	private $sut;

	/**
	 * Set up the test.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->sut = new CustomerNameFormatter();
	}

	/**
	 * Tear down the test.
	 */
	public function tearDown(): void {
		remove_filter( 'gettext_with_context_woocommerce', array( $this, 'translate_full_name_family_name_first' ) );

		parent::tearDown();
	}

	/**
	 * @testdox get_full_name orders the name based on the address format of the country.
	 *
	 * @dataProvider data_provider_get_full_name
	 *
	 * @param string $country  Country code.
	 * @param string $expected Expected full name.
	 */
	public function test_get_full_name_uses_country_name_order( string $country, string $expected ): void {
		$this->assertSame( $expected, $this->sut->get_full_name( 'Rachel', 'Green', $country ) );
	}

	/**
	 * Data provider for test_get_full_name_uses_country_name_order.
	 *
	 * @return array[]
	 */
	public function data_provider_get_full_name(): array {
		return array(
			'default format'              => array( 'US', 'Rachel Green' ),
			'country without a format'    => array( 'XX', 'Rachel Green' ),
			'no country'                  => array( '', 'Rachel Green' ),
			'{name} in country format'    => array( 'CN', 'Rachel Green' ),
			'last name first (Japan)'     => array( 'JP', 'Green Rachel' ),
			'last name first (Hungary)'   => array( 'HU', 'Green Rachel' ),
			'last name first (Taiwan)'    => array( 'TW', 'Green Rachel' ),
			'first name first (HK upper)' => array( 'HK', 'Rachel Green' ),
		);
	}

	/**
	 * @testdox get_full_name trims the name when the first or last name is empty.
	 */
	public function test_get_full_name_trims_missing_names(): void {
		$this->assertSame( 'Rachel', $this->sut->get_full_name( 'Rachel', '', 'US' ) );
		$this->assertSame( 'Green', $this->sut->get_full_name( '', 'Green', 'JP' ) );
	}

	/**
	 * @testdox get_full_name doesn't follow a translated full name format.
	 */
	public function test_get_full_name_ignores_translated_full_name_format(): void {
		add_filter( 'gettext_with_context_woocommerce', array( $this, 'translate_full_name_family_name_first' ), 10, 3 );

		$this->assertSame( 'Rachel Green', $this->sut->get_full_name( 'Rachel', 'Green', 'US' ) );
	}

	/**
	 * @testdox with_admin_name_format formats {name} by the address's country and only while the callback runs.
	 */
	public function test_with_admin_name_format_only_changes_addresses_formatted_in_callback(): void {
		add_filter( 'gettext_with_context_woocommerce', array( $this, 'translate_full_name_family_name_first' ), 10, 3 );

		$order = new \WC_Order();
		$order->set_billing_first_name( 'Rachel' );
		$order->set_billing_last_name( 'Green' );
		$order->set_billing_address_1( '90 Bedford Street' );
		$order->set_billing_city( 'New York' );
		$order->set_billing_country( 'US' );

		$admin_address = $this->sut->with_admin_name_format( array( $order, 'get_formatted_billing_address' ) );
		$other_address = $order->get_formatted_billing_address();

		$this->assertStringStartsWith( 'Rachel Green<br/>', $admin_address, 'The admin address should use the first name first.' );
		$this->assertStringStartsWith( 'GreenRachel<br/>', $other_address, 'Addresses formatted elsewhere should keep using the translated format.' );
		$this->assertFalse( has_filter( 'woocommerce_formatted_address_replacements', array( $this->sut, 'handle_formatted_address_replacements' ) ), 'The filter should be removed after the callback.' );
	}

	/**
	 * @testdox with_admin_name_format removes its filter when the callback throws.
	 */
	public function test_with_admin_name_format_removes_filter_on_exception(): void {
		try {
			$this->sut->with_admin_name_format(
				function () {
					throw new \RuntimeException( 'Formatting failed.' );
				}
			);
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'Formatting failed.', $e->getMessage() );
		}

		$this->assertFalse( has_filter( 'woocommerce_formatted_address_replacements', array( $this->sut, 'handle_formatted_address_replacements' ) ) );
	}

	/**
	 * Simulates a locale, such as Chinese, that translates the full name format with the family name first.
	 *
	 * @param string $translation Translated text.
	 * @param string $text        Text to translate.
	 * @param string $context     Context of the text.
	 * @return string
	 */
	public function translate_full_name_family_name_first( $translation, $text, $context ) {
		return '%1$s %2$s' === $text && 'full name' === $context ? '%2$s%1$s' : $translation;
	}
}
