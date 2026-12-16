<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\StoreApi\Schemas\V1;

use Automattic\WooCommerce\StoreApi\Schemas\V1\BillingAddressSchema;
use Automattic\WooCommerce\StoreApi\Schemas\ExtendSchema;
use Automattic\WooCommerce\StoreApi\SchemaController;
use Automattic\WooCommerce\StoreApi\Formatters;
use Automattic\WooCommerce\StoreApi\Formatters\MoneyFormatter;
use Automattic\WooCommerce\StoreApi\Formatters\HtmlFormatter;
use Automattic\WooCommerce\StoreApi\Formatters\CurrencyFormatter;
use WC_Unit_Test_Case;

/**
 * Tests Store API address sanitization and response formatting.
 *
 * JSON address values are not magic-quoted, so literal backslashes must remain intact. Address fields are plain text and must not be HTML encoded during a cart or checkout round trip.
 *
 * @see https://github.com/woocommerce/woocommerce/issues/58214
 * @see https://github.com/woocommerce/woocommerce/issues/68162
 */
class AbstractAddressSchemaTest extends WC_Unit_Test_Case {

	/**
	 * The system under test. BillingAddressSchema is the concrete child of
	 * AbstractAddressSchema and exercises the shared sanitize_callback().
	 *
	 * @var BillingAddressSchema
	 */
	private $sut;

	/**
	 * The id of the additional address field registered for these tests.
	 *
	 * @var string
	 */
	private $field_id = 'plugin-namespace/delivery-notes';

	/**
	 * Set up before test.
	 */
	public function setUp(): void {
		parent::setUp();

		add_filter( 'doing_it_wrong_trigger_error', '__return_false' );

		woocommerce_register_additional_checkout_field(
			array(
				'id'       => $this->field_id,
				'label'    => 'Delivery notes',
				'location' => 'address',
				'type'     => 'text',
				'required' => false,
			)
		);

		$formatters = new Formatters();
		$formatters->register( 'money', MoneyFormatter::class );
		$formatters->register( 'html', HtmlFormatter::class );
		$formatters->register( 'currency', CurrencyFormatter::class );

		$extend            = new ExtendSchema( $formatters );
		$schema_controller = new SchemaController( $extend );
		$this->sut         = $schema_controller->get( BillingAddressSchema::IDENTIFIER );
	}

	/**
	 * Tear down after test.
	 */
	public function tearDown(): void {
		__internal_woocommerce_blocks_deregister_checkout_field( $this->field_id );

		parent::tearDown();
	}

	/**
	 * Build a minimal valid address with the given overrides.
	 *
	 * @param array $overrides Fields to override on the base address.
	 * @return array
	 */
	private function make_address( array $overrides = array() ): array {
		return array_merge(
			array(
				'first_name' => 'Jane',
				'last_name'  => 'Doe',
				'company'    => '',
				'address_1'  => '123 Main Street',
				'address_2'  => '',
				'city'       => 'New York',
				'state'      => 'NY',
				'postcode'   => '10001',
				'country'    => 'US',
				'phone'      => '',
				'email'      => 'jane@example.com',
			),
			$overrides
		);
	}

	/**
	 * @testdox Should preserve a trailing backslash in address_2.
	 */
	public function test_preserves_trailing_backslash_in_address_2(): void {
		$address = $this->make_address( array( 'address_2' => 'apt 4\\' ) );

		$result = $this->sut->sanitize_callback( $address, null, 'billing_address' );

		$this->assertSame( 'apt 4\\', $result['address_2'], 'A trailing backslash should not be stripped.' );
	}

	/**
	 * @testdox Should preserve a mid-string backslash in address_1.
	 */
	public function test_preserves_mid_string_backslash_in_address_1(): void {
		$address = $this->make_address( array( 'address_1' => 'a\\b Street' ) );

		$result = $this->sut->sanitize_callback( $address, null, 'billing_address' );

		$this->assertSame( 'a\\b Street', $result['address_1'], 'A mid-string backslash should not be stripped.' );
	}

	/**
	 * @testdox Should not corrupt plain backslash-free fields.
	 */
	public function test_does_not_corrupt_backslash_free_fields(): void {
		$address = $this->make_address(
			array(
				'address_1' => '123 Main Street',
				'address_2' => 'Suite 100',
			)
		);

		$result = $this->sut->sanitize_callback( $address, null, 'billing_address' );

		$this->assertSame( '123 Main Street', $result['address_1'], 'A plain field should be unchanged.' );
		$this->assertSame( 'Suite 100', $result['address_2'], 'A plain field should be unchanged.' );
	}

	/**
	 * @testdox Should strip invisible characters from the phone number it returns.
	 *
	 * Sanitizing rather than validating is what makes the cleaned number the one that gets
	 * stored. Validation used to strip a copy and discard it, so the number saved against the
	 * order kept characters the customer could not see.
	 *
	 * @see https://github.com/woocommerce/woocommerce/issues/58000
	 */
	public function test_strips_invisible_characters_from_phone(): void {
		$address = $this->make_address( array( 'phone' => "+1\u{FE0D}-555-123-4567" ) );

		$result = $this->sut->sanitize_callback( $address, null, 'billing_address' );

		$this->assertSame( '+1-555-123-4567', $result['phone'] );
	}

	/**
	 * @testdox Should accept a phone number up to 100 characters, the size of the order address phone column.
	 */
	public function test_accepts_phone_up_to_column_length(): void {
		$address = $this->make_address( array( 'phone' => str_repeat( '1', 100 ) ) );

		$this->assertTrue( $this->sut->validate_callback( $address, null, 'billing_address' ) );
	}

	/**
	 * @testdox Should reject a phone number longer than 100 characters, which cannot be stored against the order.
	 */
	public function test_rejects_phone_longer_than_column_length(): void {
		$address = $this->make_address( array( 'phone' => str_repeat( '1', 101 ) ) );

		$result = $this->sut->validate_callback( $address, null, 'billing_address' );

		$this->assertWPError( $result );
		$this->assertContains( 'invalid_phone', $result->get_error_codes() );
	}

	/**
	 * @testdox Should leave a phone number without invisible characters alone.
	 */
	public function test_does_not_alter_a_clean_phone(): void {
		$address = $this->make_address( array( 'phone' => '+1 (800) 123-4567' ) );

		$result = $this->sut->sanitize_callback( $address, null, 'billing_address' );

		$this->assertSame( '+1 (800) 123-4567', $result['phone'] );
	}

	/**
	 * @testdox Should return a string phone whatever type the request sent.
	 *
	 * The schema sanitizer coerces the value before the strip runs, so a null or numeric
	 * phone has to reach wc_remove_non_displayable_chars() as a string.
	 */
	public function test_handles_non_string_phone(): void {
		foreach ( array( null, 42 ) as $phone ) {
			$address = $this->make_address( array( 'phone' => $phone ) );

			$result = $this->sut->sanitize_callback( $address, null, 'billing_address' );

			$this->assertIsString( $result['phone'] );
		}
	}

	/**
	 * @testdox Should sanitize address fields as plain text without encoding punctuation.
	 */
	public function test_sanitizes_address_fields_as_plain_text(): void {
		$address = $this->make_address( array( 'company' => 'AT&T <b>Marketing</b>' ) );

		$result = $this->sut->sanitize_callback( $address, null, 'billing_address' );

		$this->assertSame( 'AT&T Marketing', $result['company'] );
	}

	/**
	 * @testdox Should return address fields as sanitized plain text without applying typography.
	 */
	public function test_get_item_response_returns_address_fields_as_plain_text(): void {
		$customer = new \WC_Customer();
		$customer->set_billing_company( 'AT&T <b>Marketing</b>' );

		$result = $this->sut->get_item_response( $customer );

		$this->assertSame( 'AT&T Marketing', $result['company'] );
	}

	/**
	 * @testdox Should not texturize billing email addresses in API responses.
	 */
	public function test_get_item_response_does_not_texturize_billing_email_address(): void {
		$customer = new \WC_Customer();
		$customer->set_billing_email( 'info@48x17.com' );

		$result = $this->sut->get_item_response( $customer );

		$this->assertArrayHasKey( 'email', $result );
		$this->assertSame(
			'info@48x17.com',
			$result['email'],
			'Billing email addresses should be returned as raw data, not typographic display text.'
		);
	}

	/**
	 * @testdox Should collapse embedded line breaks in a free-text field like classic checkout does.
	 */
	public function test_collapses_line_breaks_in_first_name(): void {
		$address = $this->make_address( array( 'first_name' => "Foo\r\nBcc: attacker@example.test\r\nX-Injected:" ) );

		$result = $this->sut->sanitize_callback( $address, null, 'billing_address' );

		$this->assertSame( 'Foo Bcc: attacker@example.test X-Injected:', $result['first_name'] );
	}

	/**
	 * @testdox Should collapse each kind of line break to a single space.
	 * @testWith ["\n"]
	 *           ["\r\n"]
	 *           ["\r"]
	 *
	 * @param string $line_break The line break variant being tested.
	 */
	public function test_collapses_line_breaks_in_free_text_fields( string $line_break ): void {
		$address = $this->make_address(
			array(
				'last_name' => 'Doe' . $line_break . 'Smith',
				'company'   => 'Acme' . $line_break . 'Inc',
				'address_1' => '123 Main' . $line_break . 'Street',
				'address_2' => 'Suite' . $line_break . '100',
				'city'      => 'New' . $line_break . 'York',
			)
		);

		$result = $this->sut->sanitize_callback( $address, null, 'billing_address' );

		$this->assertSame( 'Doe Smith', $result['last_name'] );
		$this->assertSame( 'Acme Inc', $result['company'] );
		$this->assertSame( '123 Main Street', $result['address_1'] );
		$this->assertSame( 'Suite 100', $result['address_2'] );
		$this->assertSame( 'New York', $result['city'] );
	}

	/**
	 * @testdox Should keep accented and apostrophe characters verbatim.
	 */
	public function test_keeps_accented_and_apostrophe_names_verbatim(): void {
		$address = $this->make_address(
			array(
				'first_name' => 'María',
				'last_name'  => "O'Brien",
			)
		);

		$result = $this->sut->sanitize_callback( $address, null, 'billing_address' );

		$this->assertSame( 'María', $result['first_name'] );
		$this->assertSame( "O'Brien", $result['last_name'] );
	}

	/**
	 * @testdox Should sanitize a free-text field the same way classic checkout's wc_clean() would.
	 */
	public function test_sanitizes_address_2_like_classic_checkout(): void {
		$address = $this->make_address( array( 'address_2' => 'Suite%20100' ) );

		$result = $this->sut->sanitize_callback( $address, null, 'billing_address' );

		$this->assertSame( sanitize_text_field( 'Suite%20100' ), $result['address_2'] );
	}

	/**
	 * @testdox Should preserve the existing sanitization of additional address fields.
	 */
	public function test_preserves_additional_address_field_sanitization(): void {
		$address = $this->make_address( array( $this->field_id => 'Suite%20100 & <b>note</b>' ) );

		$result = $this->sut->sanitize_callback( $address, null, 'billing_address' );

		$this->assertSame( 'Suite%20100 &amp; note', $result[ $this->field_id ] );
	}

	/**
	 * @testdox Should not run email through sanitize_text_field before sanitize_email.
	 *
	 * sanitize_text_field() strips percent-encoded octets like "%41" out of a string. A local
	 * part such as "user%41b" is valid per is_email() and untouched by sanitize_email(), so
	 * running it through sanitize_text_field() first would silently change the address.
	 */
	public function test_does_not_mangle_email_with_percent_encoded_characters(): void {
		$email   = 'user%41b@example.com';
		$address = $this->make_address( array( 'email' => $email ) );

		$result = $this->sut->sanitize_callback( $address, null, 'billing_address' );

		$this->assertSame( sanitize_email( $email ), $result['email'] );
	}

	/**
	 * @testdox Should reject a state of "0" when the country has a list of states.
	 *
	 * @testWith ["0"]
	 *           [0]
	 *           [" 0 "]
	 *
	 * @param mixed $state State value as posted.
	 */
	public function test_rejects_state_zero( $state ): void {
		$address = $this->make_address(
			array(
				'country'  => 'CA',
				'state'    => $state,
				'postcode' => 'M5H 2N2',
			)
		);

		$result = $this->sut->validate_callback( $address, new \WP_REST_Request(), 'billing_address' );

		$this->assertWPError( $result, 'A state of "0" is not in the Canadian list and must be refused.' );
		$this->assertContains( 'invalid_state', $result->get_error_codes() );
	}

	/**
	 * @testdox Should reject an email sent as an array with a validation error.
	 */
	public function test_rejects_array_email(): void {
		$address = $this->make_address( array( 'email' => array( 'jane@example.com' ) ) );

		$result = $this->sut->validate_callback( $address, new \WP_REST_Request(), 'billing_address' );

		$this->assertWPError( $result, 'An email sent as an array must be refused.' );
		$this->assertContains( 'invalid_email', $result->get_error_codes() );
	}

	/**
	 * @testdox Should reject an email sent as an empty array with a validation error.
	 */
	public function test_rejects_empty_array_email(): void {
		$address = $this->make_address( array( 'email' => array() ) );

		$result = $this->sut->validate_callback( $address, new \WP_REST_Request(), 'billing_address' );

		$this->assertWPError( $result, 'An email sent as an empty array must be refused.' );
		$this->assertContains( 'invalid_email', $result->get_error_codes() );
	}

	/**
	 * @testdox Should reject a country of "0".
	 */
	public function test_rejects_country_zero(): void {
		$address = $this->make_address(
			array(
				'country' => '0',
				'state'   => '',
			)
		);

		$result = $this->sut->validate_callback( $address, new \WP_REST_Request(), 'billing_address' );

		$this->assertWPError( $result );
		$this->assertContains( 'invalid_country', $result->get_error_codes() );
	}

	/**
	 * @testdox Should accept a partial address with a blank state and postcode.
	 */
	public function test_accepts_blank_state_and_postcode_in_partial_address(): void {
		$result = $this->sut->validate_callback(
			array(
				'state'    => '',
				'postcode' => '',
			),
			new \WP_REST_Request(),
			'billing_address'
		);

		$this->assertTrue( $result );
	}

	/**
	 * @testdox Should format the state for a country code sent in lower case.
	 *
	 * @testWith ["Illinois"]
	 *           ["ıl"]
	 *
	 * @param string $state State value as posted.
	 */
	public function test_formats_state_for_lowercase_country( string $state ): void {
		$address = $this->make_address(
			array(
				'country'  => 'us',
				'state'    => $state,
				'postcode' => '60601',
			)
		);

		$result = $this->sut->sanitize_callback( $address, null, 'billing_address' );

		$this->assertSame( 'US', $result['country'] );
		$this->assertSame( 'IL', $result['state'], 'The state must be formatted for the upper-cased country, which tax and shipping zone lookups match.' );
	}

	/**
	 * @testdox Should sanitize and validate a partial address without a country.
	 */
	public function test_partial_address_without_country(): void {
		$address = array( 'state' => 'Ontario' );

		$sanitized = $this->sut->sanitize_callback( $address, null, 'billing_address' );
		$result    = $this->sut->validate_callback( $address, new \WP_REST_Request(), 'billing_address' );

		$this->assertSame( 'Ontario', $sanitized['state'], 'Without a country there is no state list to format against.' );
		$this->assertTrue( $result );
	}

	/**
	 * @testdox Should validate and format states the same way across the kinds of countries WooCommerce supports.
	 *
	 * @dataProvider provide_states_across_country_types
	 *
	 * @param string      $country        Country code.
	 * @param string      $state          State as posted.
	 * @param string      $postcode       Postcode valid for the country.
	 * @param string|true $expected       True, or the error code validation must return.
	 * @param string|null $expected_state State after sanitization, or null when validation fails.
	 */
	public function test_state_validation_across_country_types( string $country, string $state, string $postcode, $expected, ?string $expected_state ): void {
		$address = $this->make_address(
			array(
				'country'  => $country,
				'state'    => $state,
				'postcode' => $postcode,
			)
		);

		$result = $this->sut->validate_callback( $address, new \WP_REST_Request(), 'billing_address' );

		if ( true === $expected ) {
			$this->assertTrue( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
			$this->assertSame( $expected_state, $this->sut->sanitize_callback( $address, null, 'billing_address' )['state'] );
		} else {
			$this->assertWPError( $result );
			$this->assertContains( $expected, $result->get_error_codes() );
		}
	}

	/**
	 * Countries with a required state list, an optional one, a hidden state field, and a free-text state.
	 *
	 * @return array
	 */
	public function provide_states_across_country_types(): array {
		return array(
			'optional list, blank'        => array( 'DE', '', '10115', true, '' ),
			'optional list, code'         => array( 'DE', 'DE-BE', '10115', true, 'DE-BE' ),
			'optional list, zero'         => array( 'DE', '0', '10115', 'invalid_state', null ),
			'free text'                   => array( 'GB', 'Cambridgeshire', 'CB24 1AB', true, 'Cambridgeshire' ),
			'free text, zero'             => array( 'GB', '0', 'CB24 1AB', true, '0' ),
			'hidden field, empty list'    => array( 'FR', 'Île-de-France', '75001', true, 'Île-de-France' ),
			'lower-case code'             => array( 'MA', 'maagd', '80000', true, 'MAAGD' ),
			'digit code that is not zero' => array( 'PH', '00', '1000', true, '00' ),
			'required list, name to code' => array( 'JP', 'Hokkaido', '060-0001', true, 'JP01' ),
			'required list, zero'         => array( 'JP', '0', '060-0001', 'invalid_state', null ),
		);
	}
}
