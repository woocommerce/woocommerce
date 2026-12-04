<?php
/**
 * Unit tests for WC_Customer class.
 *
 * @package WooCommerce\Tests.
 */

declare( strict_types = 1 );

/**
 * Tests for WC_Customer class.
 */
class WC_Customer_Test extends \WC_Unit_Test_Case {
	/**
	 * Data provider: setters that write directly to a class property instead of going through set_prop().
	 *
	 * @return array<string,array>
	 */
	public function data_provider_set_prop_bypassing_setters(): array {
		return array(
			'password'            => array(
				false,
				fn( WC_Customer $customer ) => $customer->set_password( '***' ),
				fn( int $id ) => wp_check_password( '***', get_user_by( 'id', $id )->user_pass ),
			),
			'is_vat_exempt'       => array(
				true,
				fn( WC_Customer $customer ) => $customer->set_is_vat_exempt( true ),
				fn( int $id ) => ( new WC_Customer( $id, true ) )->get_is_vat_exempt(),
			),
			'calculated_shipping' => array(
				true,
				fn( WC_Customer $customer ) => $customer->set_calculated_shipping( true ),
				fn( int $id ) => ( new WC_Customer( $id, true ) )->get_calculated_shipping(),
			),
		);
	}

	/**
	 * @testdox Setters that bypass set_prop() must still persist their value when save() is called on a logged-in customer with no other pending changes.
	 * @dataProvider data_provider_set_prop_bypassing_setters
	 *
	 * @param bool     $use_session True = session data store (Block Checkout); false = DB data store.
	 * @param callable $set         Mutates the customer (calls the setter under test).
	 * @param callable $verify      Returns true when the value was persisted after save().
	 */
	public function test_set_prop_bypass_is_persisted_on_save( bool $use_session, callable $set, callable $verify ): void {
		$user_id = WC_Helper_Customer::create_customer()->get_id();

		if ( $use_session ) {
			WC()->session->init();
		}
		$customer = new WC_Customer( $user_id, $use_session );

		// Precondition: no pending WC_Data changes — same state extensions see at checkout.
		$this->assertEmpty( $customer->get_changes() );

		$set( $customer );
		$customer->save();

		$this->assertTrue( $verify( $user_id ) );
	}

	/**
	 * Test that customer object can be initialized even if wc session is not available.
	 * There are cases when WC()->session is null but we are reading customer object with $session param set to true, for example, when calling methods from WC_Checkout object.
	 */
	public function test_can_create_customer_without_wc_session_initialized() {
		$customer    = WC_Helper_Customer::create_customer();
		$orig_session = WC()->session;
		WC()->session = null;

		$re_fetched_customer = new WC_Customer( $customer->get_id(), true );
		WC()->session        = $orig_session;

		$this->assertInstanceOf( 'WC_Customer', $re_fetched_customer );
	}

	/**
	 * @testdox has_full_shipping_address() still requires the default fields when the default locale entry is missing or not an array.
	 *
	 * @dataProvider provide_broken_default_locale_entries
	 *
	 * @param mixed $default_entry Value to put in the default locale entry, or null to remove the entry.
	 */
	public function test_has_full_shipping_address_requires_default_fields_without_a_default_locale_entry( $default_entry ): void {
		$countries = WC()->countries;
		$countries->get_country_locale();
		if ( null === $default_entry ) {
			unset( $countries->locale['default'] );
		} else {
			$countries->locale['default'] = $default_entry;
		}
		$sut = $this->get_customer_without_shipping_postcode();

		$this->assertFalse( $sut->has_full_shipping_address(), 'A missing postcode should still make the shipping address incomplete.' );
	}

	/**
	 * Broken values for the default entry of the country locale settings.
	 *
	 * @return array<string, array<mixed>>
	 */
	public function provide_broken_default_locale_entries(): array {
		return array(
			'entry removed'      => array( null ),
			'entry not an array' => array( false ),
		);
	}

	/**
	 * @testdox has_full_shipping_address() still requires the default fields when it runs while the country locale settings are being built.
	 */
	public function test_has_full_shipping_address_requires_default_fields_while_country_locale_is_built(): void {
		$sut    = $this->get_customer_without_shipping_postcode();
		$nested = null;
		add_filter(
			'woocommerce_get_country_locale',
			function ( $locale ) use ( $sut, &$nested ) {
				$nested = $sut->has_full_shipping_address();
				return $locale;
			}
		);
		WC()->countries->locale = array();

		WC()->countries->get_country_locale();

		$this->assertFalse( $nested, 'A check made while the locale settings are built should still treat a missing postcode as incomplete.' );
	}

	/**
	 * @testdox has_full_shipping_address() does not recurse when a default address fields callback calls it while the locale settings are being built.
	 */
	public function test_has_full_shipping_address_does_not_recurse_through_default_address_fields_callback(): void {
		$sut    = $this->get_customer_without_shipping_postcode();
		$calls  = 0;
		$nested = null;
		add_filter(
			'woocommerce_default_address_fields',
			function ( $fields ) use ( $sut, &$calls, &$nested ) {
				++$calls;
				// Stop a runaway recursion so a regression fails the assertion below instead of exhausting the process.
				if ( $calls <= 10 ) {
					// The outermost check finishes last, so its result is the one kept.
					$nested = $sut->has_full_shipping_address();
				}
				return $fields;
			}
		);
		WC()->countries->locale = array();

		WC()->countries->get_country_locale();

		$this->assertSame( 2, $calls, 'The default address fields filter should run once for the locale build and once for the nested shipping address check.' );
		$this->assertFalse( $nested, 'The outermost nested check should still treat a missing postcode as incomplete.' );
	}

	/**
	 * @testdox get_taxable_address uses the store address only for a pickup rate listed for a cart package.
	 *
	 * @testWith [ { "0": "local_pickup:2" }, { "0": [ "local_pickup:2", "flat_rate:1" ] }, "US" ]
	 *           [ { "0": "local_pickup:2" }, { "0": [ "flat_rate:1" ] }, "GB" ]
	 *           [ { "0": "flat_rate:1", "other": "local_pickup:2" }, { "0": [ "flat_rate:1" ], "other": [ "local_pickup:2" ] }, "GB" ]
	 *
	 * @param array  $chosen_methods   The `chosen_shipping_methods` session value.
	 * @param array  $listed_rates     The `previous_shipping_methods` session value.
	 * @param string $expected_country The expected taxable country.
	 */
	public function test_get_taxable_address_checks_chosen_pickup( array $chosen_methods, array $listed_rates, string $expected_country ): void {
		update_option( 'woocommerce_default_country', 'US:CA' );
		update_option( 'woocommerce_tax_based_on', 'shipping' );
		WC()->session->set( 'chosen_shipping_methods', $chosen_methods );
		WC()->session->set( 'previous_shipping_methods', $listed_rates );

		$customer = new WC_Customer();
		$customer->set_shipping_country( 'GB' );
		$customer->set_shipping_postcode( 'SW1A 2AA' );
		$customer->set_shipping_city( 'London' );

		$this->assertSame( $expected_country, $customer->get_taxable_address()[0] );
	}

	/**
	 * Get a customer whose US shipping address has everything but a postcode.
	 *
	 * @return WC_Customer
	 */
	private function get_customer_without_shipping_postcode(): WC_Customer {
		$customer = new WC_Customer();
		$customer->set_shipping_country( 'US' );
		$customer->set_shipping_state( 'CA' );
		$customer->set_shipping_city( 'San Francisco' );
		$customer->set_shipping_postcode( '' );

		return $customer;
	}

	/**
	 * Checkout validation counts "0" as a filled in field, so this check has to agree with it;
	 * a shopper whose town is literally "0" must not have shipping withheld.
	 *
	 * @testdox has_full_shipping_address() reads a field the way checkout validation does.
	 *
	 * @dataProvider provide_shipping_city_values
	 *
	 * @param mixed $city     Shipping city to set.
	 * @param bool  $expected Whether the address should read as complete.
	 */
	public function test_has_full_shipping_address_agrees_with_checkout_validation( $city, bool $expected ): void {
		$sut = new WC_Customer();
		$sut->set_shipping_country( 'US' );
		$sut->set_shipping_state( 'CA' );
		$sut->set_shipping_city( $city );
		$sut->set_shipping_postcode( '94103' );

		$this->assertSame( $expected, $sut->has_full_shipping_address() );
	}

	/**
	 * Shipping city values, and whether each should leave the address complete. The non-string
	 * cases matter because a `woocommerce_customer_get_shipping_city` callback can return any type.
	 *
	 * @return array<string, array{0: mixed, 1: bool}>
	 */
	public function provide_shipping_city_values(): array {
		return array(
			'a town named zero'   => array( '0', true ),
			'an ordinary town'    => array( 'San Francisco', true ),
			'nothing typed'       => array( '', false ),
			'only whitespace'     => array( '   ', false ),
			'false from a filter' => array( false, false ),
			'null from a filter'  => array( null, false ),
			'an array'            => array( array(), false ),
		);
	}

	/**
	 * @testdox Address setters strip HTML before the value is stored.
	 */
	public function test_address_setters_strip_html(): void {
		$payload = '<img src=x onerror=alert(1)>';
		$sut     = new WC_Customer();
		$this->setExpectedIncorrectUsage( 'is_internal_meta_key' );

		$sut->set_billing_state( 'CA' );
		$this->assertSame( 'CA', $sut->get_billing_state( 'edit' ), 'A real state code is stored unchanged.' );

		$sut->set_billing_country( $payload );
		$sut->set_shipping_state( $payload );
		$sut->set_shipping_city( 'Town <b>name</b>' );
		$sut->update_meta_data( 'billing_state', $payload );

		$this->assertSame( wc_clean( $payload ), $sut->get_billing_state( 'edit' ), 'Meta writes to billing_state use the same cleaning as the setter.' );
		$this->assertSame( wc_clean( $payload ), $sut->get_billing_country( 'edit' ) );
		$this->assertSame( wc_clean( $payload ), $sut->get_shipping_state( 'edit' ) );
		$this->assertStringNotContainsString( '<', $sut->get_shipping_city( 'edit' ) );
	}
}
