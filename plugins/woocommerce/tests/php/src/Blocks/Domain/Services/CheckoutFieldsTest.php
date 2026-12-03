<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Blocks\Domain\Services;

use Automattic\WooCommerce\Blocks\Package;
use Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields;
use Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFieldsAdmin;
use Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFieldsSchema\DocumentObject;
use WP_UnitTestCase;

/**
 * Tests for CheckoutFields class.
 */
class CheckoutFieldsTest extends WP_UnitTestCase {
	/**
	 * The system under test.
	 *
	 * @var CheckoutFields
	 */
	private $controller;

	/**
	 * Setup test case.
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->register_fields();
		$this->controller = Package::container()->get( CheckoutFields::class );
	}

	/**
	 * Tear down Rest API server and remove fields.
	 */
	public function tearDown(): void {
		$this->unregister_fields();
		parent::tearDown();
	}

	/**
	 * Register fields for testing.
	 */
	private function register_fields() {
		$this->fields = array(
			array(
				'id'                => 'plugin-namespace/gov-id',
				'label'             => 'Government ID',
				'location'          => 'address',
				'type'              => 'text',
				'required'          => true,
				'attributes'        => array(
					'title'          => 'This is a gov id',
					'autocomplete'   => 'gov-id',
					'autocapitalize' => 'none',
					'maxLength'      => '30',
				),
				'sanitize_callback' => function ( $value ) {
					return trim( $value );
				},
				'validate_callback' => function ( $value ) {
					return strlen( $value ) > 3;
				},
			),
			array(
				'id'       => 'plugin-namespace/job-function',
				'label'    => 'What is your main role at your company?',
				'location' => 'contact',
				'required' => true,
				'type'     => 'select',
				'options'  => array(
					array(
						'label' => 'Director',
						'value' => 'director',
					),
					array(
						'label' => 'Engineering',
						'value' => 'engineering',
					),
					array(
						'label' => 'Customer Support',
						'value' => 'customer-support',
					),
					array(
						'label' => 'Other',
						'value' => 'other',
					),
				),
			),
			array(
				'id'       => 'plugin-namespace/leave-on-porch',
				'label'    => __( 'Please leave my package on the porch if I\'m not home', 'woocommerce' ),
				'location' => 'order',
				'type'     => 'checkbox',
			),
			array(
				'id'       => 'plugin-namespace/delivery-date',
				'label'    => 'Preferred delivery date',
				'location' => 'order',
				'type'     => 'date',
			),
			array(
				'id'       => 'plugin-namespace/appointment-date',
				'label'    => 'Appointment date',
				'location' => 'order',
				'type'     => 'date',
				'min'      => 'P0D',
				'max'      => 'P30D',
			),
			array(
				'id'         => 'namespace/vat-number',
				'label'      => 'VAT Number',
				'location'   => 'address',
				'required'   => true,
				'hidden'     => array(
					'customer' => array(
						'properties' => array(
							'address' => array(
								'properties' => array(
									'country' => array(
										'type' => 'string',
										'not'  => array(
											'enum' => array_merge( WC()->countries->get_european_union_countries( 'eu_vat' ), array( 'GB' ) ),
										),
									),
								),
							),
						),
					),
				),
				'validation' => array(
					'type'    => 'string',
					'pattern' => '^[A-Z]{2}[0-9A-Z]{2,12}$',
				),
			),
		);
		array_map( 'woocommerce_register_additional_checkout_field', $this->fields );
	}

	/**
	 * Unregister fields after testing.
	 */
	private function unregister_fields() {
		$fields = $this->controller->get_additional_fields();
		array_map( '__internal_woocommerce_blocks_deregister_checkout_field', array_keys( $fields ) );
	}

	/**
	 * Test get_contextual_fields_for_location returns correct fields for billing location.
	 */
	public function test_get_contextual_fields_for_location_address() {
		$fields = $this->controller->get_contextual_fields_for_location( 'address' );

		$this->assertIsArray( $fields );
		$this->assertArrayHasKey( 'plugin-namespace/gov-id', $fields );
		$this->assertArrayHasKey( 'namespace/vat-number', $fields );
	}

	/**
	 * Test get_contextual_fields_for_location returns correct fields for billing location.
	 */
	public function test_get_contextual_fields_for_location_contact() {
		$fields = $this->controller->get_contextual_fields_for_location( 'contact' );

		$this->assertIsArray( $fields );
		$this->assertArrayHasKey( 'plugin-namespace/job-function', $fields );
	}

	/**
	 * Test get_contextual_fields_for_location returns correct fields for billing location.
	 */
	public function test_get_contextual_fields_for_location_order() {
		$fields = $this->controller->get_contextual_fields_for_location( 'order' );

		$this->assertIsArray( $fields );
		$this->assertArrayHasKey( 'plugin-namespace/leave-on-porch', $fields );
	}

	/**
	 * Test get_contextual_fields_for_location returns correct fields for billing location.
	 */
	public function test_get_contextual_fields_for_location_address_with_context() {
		$customer        = \WC_Helper_Customer::create_mock_customer();
		$document_object = new DocumentObject();
		$document_object->set_context( 'shipping_address' );

		// Test VAT field is shown with UK address.
		$customer->set_shipping_country( 'GB' );
		$customer->set_shipping_state( '' );
		$customer->set_shipping_postcode( 'PP121PP' );
		$document_object->set_customer( $customer );

		$fields = $this->controller->get_contextual_fields_for_location( 'address', $document_object );
		$this->assertArrayHasKey( 'plugin-namespace/gov-id', $fields );
		$this->assertArrayHasKey( 'namespace/vat-number', $fields );

		// Test VAT field is hidden with US address.
		$customer->set_shipping_country( 'US' );
		$customer->set_shipping_state( 'CA' );
		$customer->set_shipping_postcode( '90210' );
		$document_object->set_customer( $customer );

		$fields = $this->controller->get_contextual_fields_for_location( 'address', $document_object );
		$this->assertArrayHasKey( 'plugin-namespace/gov-id', $fields );
		$this->assertArrayNotHasKey( 'namespace/vat-number', $fields );
	}

	/**
	 * @testdox Missing checkboxes stay hidden while saved answers are shown.
	 * @testWith [null, "", null]
	 *           [false, false, "No"]
	 *           [true, true, "Yes"]
	 *
	 * @param bool|null   $saved_value Checkbox answer, or null for a missing value.
	 * @param bool|string $expected_value Expected raw value.
	 * @param string|null $expected_display Expected display value, or null for a hidden field.
	 */
	public function test_order_checkbox_values( ?bool $saved_value, $expected_value, ?string $expected_display ): void {
		$order = new \WC_Order();
		$key   = 'plugin-namespace/leave-on-porch';

		if ( null !== $saved_value ) {
			$this->controller->persist_field_for_order( $key, $saved_value, $order, 'other', false );
		}

		$this->assertSame( $expected_value, $this->controller->get_field_from_object( $key, $order ), 'Missing values must remain distinct from saved unchecked answers.' );

		$fields = $this->controller->get_order_additional_fields_with_values( $order, 'order', 'other', 'view' );
		if ( null === $expected_display ) {
			$this->assertArrayNotHasKey( $key, $fields, 'A missing checkbox must not appear on the order.' );
		} else {
			$this->assertArrayHasKey( $key, $fields, 'A saved checkbox must appear on the order.' );
			$this->assertSame( $expected_display, $fields[ $key ]['value'] );
		}
	}

	/**
	 * @testdox Order fields use saved values and never apply checkout defaults.
	 * @testWith ["text", null, null, null]
	 *           ["text", "", null, null]
	 *           ["text", "Saved answer", "Saved answer", "Saved answer"]
	 *           ["text", "0", "0", "0"]
	 *           ["checkbox", null, null, null]
	 *           ["checkbox", "", null, null]
	 *           ["checkbox", "0", false, "No"]
	 *           ["checkbox", "1", true, "Yes"]
	 *
	 * @param string           $type Field type.
	 * @param string|null      $saved_value Saved answer, or null for a missing value.
	 * @param bool|string|null $expected_edit Expected edit value, or null for an omitted field.
	 * @param string|null      $expected_view Expected display value, or null for an omitted field.
	 */
	public function test_order_fields_do_not_use_defaults( string $type, ?string $saved_value, $expected_edit, ?string $expected_view ): void {
		$key = 'plugin-namespace/default-address-field';
		woocommerce_register_additional_checkout_field(
			array(
				'id'       => $key,
				'label'    => 'Default address field',
				'location' => 'address',
				'type'     => $type,
			)
		);

		$default_calls = 0;
		add_filter(
			"woocommerce_get_default_value_for_{$key}",
			static function () use ( &$default_calls ) {
				++$default_calls;
				return '1';
			}
		);

		$order = new \WC_Order();
		if ( null !== $saved_value ) {
			$this->controller->persist_field_for_order( $key, $saved_value, $order, 'billing', false );
		}

		$this->assertSame( $expected_edit ?? '', $this->controller->get_field_from_object( $key, $order, 'billing', false ), 'The reader must preserve saved values when defaults are disabled.' );

		$expected_values = array(
			'edit' => $expected_edit,
			'view' => $expected_view,
		);
		foreach ( $expected_values as $context => $expected ) {
			$fields = $this->controller->get_order_additional_fields_with_values( $order, 'address', 'billing', $context );
			if ( null === $expected ) {
				$this->assertArrayNotHasKey( $key, $fields, 'Missing and empty answers must not be replaced by defaults.' );
			} else {
				$this->assertArrayHasKey( $key, $fields, 'Saved answers must remain available.' );
				$this->assertSame( $expected, $fields[ $key ]['value'] );
			}
		}

		$this->assertSame( 0, $default_calls, 'Reading order fields must not call the default-value filter.' );
	}

	/**
	 * @testdox Checkbox defaults still apply when no value is saved.
	 * @testWith ["0", false]
	 *           ["1", true]
	 *
	 * @param string $default_value Filtered default value.
	 * @param bool   $expected_value Expected checkbox value.
	 */
	public function test_missing_checkbox_uses_filtered_default( string $default_value, bool $expected_value ): void {
		$key = 'plugin-namespace/leave-on-porch';
		add_filter(
			"woocommerce_get_default_value_for_{$key}",
			static function () use ( $default_value ) {
				return $default_value;
			}
		);

		$this->assertSame( $expected_value, $this->controller->get_field_from_object( $key, new \WC_Order() ), 'The default-value filter must still supply checkbox values.' );
	}

	/**
	 * @testdox Date fields can be registered, with their constraints stored as registered.
	 */
	public function test_date_fields_can_be_registered() {
		$fields = $this->controller->get_additional_fields();

		$this->assertArrayHasKey( 'plugin-namespace/delivery-date', $fields, 'Date fields should be a supported field type.' );
		$this->assertSame( 'date', $fields['plugin-namespace/delivery-date']['type'] );
		$this->assertSame( array(), $fields['plugin-namespace/delivery-date']['validation'], 'A date field without custom rules should not gain a validation schema.' );

		// The constraint rules themselves are covered by DateFieldTypeTest; this only checks registration carries them through unresolved.
		$this->assertSame( 'P0D', $fields['plugin-namespace/appointment-date']['min'] );
		$this->assertSame( 'P30D', $fields['plugin-namespace/appointment-date']['max'] );
	}

	/**
	 * @testdox Old order dates can be edited without the current checkout limits.
	 */
	public function test_order_editor_omits_date_constraints(): void {
		$sut   = Package::container()->get( CheckoutFieldsAdmin::class );
		$order = new \WC_Order();
		$key   = '_wc_other/plugin-namespace/appointment-date';
		$order->set_created_via( 'store-api' );
		$order->update_meta_data( $key, '1900-01-01' );

		$fields = $sut->admin_order_fields( array(), $order );
		$field  = $fields['plugin-namespace/appointment-date'];

		$this->assertSame( '1900-01-01', $field['value'] );
		$this->assertArrayNotHasKey( 'min', $field['custom_attributes'] ?? array() );
		$this->assertArrayNotHasKey( 'max', $field['custom_attributes'] ?? array() );

		$sut->update_callback( $key, '1900-01-02', $order );
		$this->assertSame( '1900-01-02', $order->get_meta( $key ) );
	}

	/**
	 * @testdox Invalid dates still reach custom validation and both validation hooks.
	 */
	public function test_invalid_date_runs_custom_validation_and_hooks(): void {
		$calls = array();
		$field = $this->controller->get_additional_fields()['plugin-namespace/delivery-date'];

		$field['validate_callback'] = static function ( $value ) use ( &$calls ) {
			$calls['callback'] = $value;
			return new \WP_Error( 'custom_date_error', 'Custom validation error.' );
		};

		$hooks = array(
			'__experimental_woocommerce_blocks_validate_additional_field',
			'woocommerce_validate_additional_field',
		);
		$this->setExpectedDeprecated( $hooks[0] );

		foreach ( $hooks as $hook ) {
			add_action(
				$hook,
				static function ( $errors, $key, $value ) use ( &$calls, $hook ) {
					$calls[ $hook ] = array( $key, $value, $errors->get_error_codes() );
				},
				10,
				3
			);
		}

		$errors = $this->controller->validate_field( $field, '2026-02-31' );

		$this->assertSame( '2026-02-31', $calls['callback'] ?? null );
		$this->assertContains( 'woocommerce_invalid_checkout_field', $errors->get_error_codes() );
		$this->assertContains( 'custom_date_error', $errors->get_error_codes() );
		foreach ( $hooks as $hook ) {
			$this->assertArrayHasKey( $hook, $calls, 'Both validation hooks must run after a type error.' );
			$this->assertSame( $field['id'], $calls[ $hook ][0] );
			$this->assertSame( '2026-02-31', $calls[ $hook ][1] );
			$this->assertContains( 'woocommerce_invalid_checkout_field', $calls[ $hook ][2] );
			$this->assertContains( 'custom_date_error', $calls[ $hook ][2] );
		}
	}

	/**
	 * @testdox Date field validation is delegated to the date field type.
	 */
	public function test_date_field_validation_is_delegated() {
		$field = $this->controller->get_additional_fields()['plugin-namespace/delivery-date'];

		$this->assertFalse( $this->controller->validate_field( $field, '2025-08-26' )->has_errors() );
		$this->assertTrue( $this->controller->validate_field( $field, '2025-02-31' )->has_errors() );
	}

	/**
	 * @testdox A date field whose constraints the date field type rejects is not registered.
	 */
	public function test_date_field_with_invalid_constraint_is_not_registered() {
		$this->setExpectedIncorrectUsage( 'woocommerce_register_additional_checkout_field' );

		woocommerce_register_additional_checkout_field(
			array(
				'id'       => 'plugin-namespace/invalid-constraint',
				'label'    => 'Invalid constraint',
				'location' => 'order',
				'type'     => 'date',
				'min'      => 'not-a-date',
			)
		);

		$this->assertArrayNotHasKey( 'plugin-namespace/invalid-constraint', $this->controller->get_additional_fields() );
	}

	/**
	 * @testdox A field whose rules reference another field with $data is registered.
	 */
	public function test_field_with_data_reference_rule_is_registered() {
		$this->register_stay_dates();

		$this->assertArrayHasKey( 'plugin-namespace/check-out', $this->controller->get_additional_fields(), 'A $data reference in a validation rule should not be rejected as an invalid schema.' );
	}

	/**
	 * @testdox A field whose pattern JavaScript cannot compile is registered with a warning and keeps its rules.
	 *
	 * @testWith ["^[0-9]{3}\\-[0-9]{4}$"]
	 *           ["(?i)^abc$"]
	 *           ["^\\@x$"]
	 *           ["\\Aabc\\z"]
	 *           ["^a++$"]
	 *           ["^[[:alpha:]]+$"]
	 *           ["^A\\-", "required"]
	 *           ["^A\\-", "hidden"]
	 *
	 * @param string $pattern    The pattern the browser cannot compile.
	 * @param string $rule_field The field option containing the pattern.
	 */
	public function test_field_with_pattern_javascript_rejects_is_registered( string $pattern, string $rule_field = 'validation' ): void {
		$this->setExpectedIncorrectUsage( 'woocommerce_register_additional_checkout_field' );
		$rules = array(
			'type'    => 'string',
			'pattern' => $pattern,
		);
		if ( 'validation' !== $rule_field ) {
			$rules = array(
				'checkout' => array(
					'properties' => array(
						'customer_note' => $rules,
					),
				),
			);
		}

		woocommerce_register_additional_checkout_field(
			array(
				'id'        => 'plugin-namespace/unsupported-pattern',
				'label'     => 'Unsupported pattern',
				'location'  => 'order',
				$rule_field => $rules,
			)
		);

		$fields = $this->controller->get_additional_fields();
		$this->assertArrayHasKey( 'plugin-namespace/unsupported-pattern', $fields, 'A pattern the browser cannot compile must not block registration.' );
		$registered_pattern = 'validation' === $rule_field
			? $fields['plugin-namespace/unsupported-pattern']['validation']['pattern']
			: $fields['plugin-namespace/unsupported-pattern'][ $rule_field ]['checkout']['properties']['customer_note']['pattern'];
		$this->assertSame( $pattern, $registered_pattern, 'The original pattern must remain available for server-side validation.' );
	}

	/**
	 * @testdox A pattern both engines accept does not block registration.
	 */
	public function test_field_with_pattern_both_engines_accept_is_registered(): void {
		woocommerce_register_additional_checkout_field(
			array(
				'id'         => 'plugin-namespace/supported-pattern',
				'label'      => 'Supported pattern',
				'location'   => 'order',
				'validation' => array(
					'type'    => 'string',
					'pattern' => '^[A-Z]{2}[0-9]{8,12}$',
				),
			)
		);

		$this->assertArrayHasKey( 'plugin-namespace/supported-pattern', $this->controller->get_additional_fields(), 'A pattern both engines accept must remain registered.' );
	}

	/**
	 * @testdox An unsupported pattern in a $data reference is not read as a pattern.
	 */
	public function test_unsupported_pattern_behind_data_reference_is_ignored(): void {
		woocommerce_register_additional_checkout_field(
			array(
				'id'         => 'plugin-namespace/pattern-from-field',
				'label'      => 'Pattern from another field',
				'location'   => 'order',
				'validation' => array(
					'type'    => 'string',
					'pattern' => array( '$data' => '1/plugin~1other-field' ),
				),
			)
		);

		$this->assertArrayHasKey( 'plugin-namespace/pattern-from-field', $this->controller->get_additional_fields(), 'A $data pointer must not be checked as a literal pattern.' );
	}

	/**
	 * @testdox Schema instance data with a property named pattern does not block registration.
	 */
	public function test_pattern_in_instance_data_does_not_block_registration(): void {
		$value = array( 'pattern' => '\\@' );

		woocommerce_register_additional_checkout_field(
			array(
				'id'         => 'plugin-namespace/pattern-in-data',
				'label'      => 'Pattern in data',
				'location'   => 'order',
				'validation' => array(
					'type'     => 'object',
					'const'    => $value,
					'enum'     => array( $value ),
					'default'  => $value,
					'examples' => array( $value ),
				),
			)
		);

		$this->assertArrayHasKey( 'plugin-namespace/pattern-in-data', $this->controller->get_additional_fields(), 'Instance data must not be checked as a regular expression.' );
	}

	/**
	 * @testdox Date comparison schemas default to date strings and keep supplied keywords.
	 *
	 * @testWith [[], "string"]
	 *           [{"type": "string"}, "string"]
	 *           [{"format": "date"}, "string"]
	 *           [{"type": ["string", "null"], "format": "date"}, ["string", "null"]]
	 *
	 * @param array        $schema The supplied schema keywords.
	 * @param string|array $type   The expected schema type.
	 */
	public function test_date_comparison_schema_defaults( array $schema, $type ): void {
		woocommerce_register_additional_checkout_field(
			array(
				'id'         => 'plugin-namespace/check-out',
				'label'      => 'Check-out',
				'location'   => 'order',
				'type'       => 'date',
				'validation' => array_merge( array( 'formatMinimum' => '2026-05-02' ), $schema ),
			)
		);

		$fields = $this->controller->get_additional_fields();
		$this->assertArrayHasKey( 'plugin-namespace/check-out', $fields, 'Date limits should register without explicit type and format keywords.' );
		$field = $fields['plugin-namespace/check-out'];

		$this->assertSame( $type, $field['validation']['type'] );
		$this->assertSame( 'date', $field['validation']['format'] );
		$this->assertTrue( $this->controller->is_valid_field( $field, $this->stay_document_object( '', '2026-05-02' ) ) );
		$this->assertWPError( $this->controller->is_valid_field( $field, $this->stay_document_object( '', '2026-05-01' ) ) );
	}

	/**
	 * @testdox Date schema defaults do not replace invalid keywords supplied by the caller.
	 *
	 * @testWith [{"format": "date-time"}]
	 *           [{"format": null}]
	 *           [{"type": null}]
	 *
	 * @param array $schema The invalid schema keywords.
	 */
	public function test_date_schema_defaults_preserve_invalid_keywords( array $schema ): void {
		$this->setExpectedIncorrectUsage( 'woocommerce_register_additional_checkout_field' );
		woocommerce_register_additional_checkout_field(
			array(
				'id'         => 'plugin-namespace/check-out',
				'label'      => 'Check-out',
				'location'   => 'order',
				'type'       => 'date',
				'validation' => array_merge( array( 'formatMaximum' => '2026-05-02' ), $schema ),
			)
		);

		$this->assertArrayNotHasKey( 'plugin-namespace/check-out', $this->controller->get_additional_fields() );
	}

	/**
	 * @testdox A $data rule orders one date field against another.
	 *
	 * @testWith ["2026-05-01", "2026-05-02", true]
	 *           ["2026-05-01", "2026-05-01", false]
	 *           ["2026-05-04", "2026-05-01", false]
	 *
	 * @param string $check_in  The value of the referenced field.
	 * @param string $check_out The value of the field carrying the rule.
	 * @param bool   $is_valid  Whether the pair should pass validation.
	 */
	public function test_data_reference_rule_compares_two_date_fields( string $check_in, string $check_out, bool $is_valid ) {
		$this->register_stay_dates();

		$field = $this->controller->get_additional_fields()['plugin-namespace/check-out'];

		$this->assertSame(
			$is_valid,
			true === $this->controller->is_valid_field( $field, $this->stay_document_object( $check_in, $check_out ) ),
			sprintf( 'Check-out %s against check-in %s was not judged as expected.', $check_out, $check_in )
		);
	}

	/**
	 * @testdox Optional blank dates do not trigger a cross-field comparison.
	 *
	 * @testWith ["2026-05-01", "", true]
	 *           ["", "2026-05-04", true]
	 *
	 * @param string $check_in  The value of the referenced field.
	 * @param string $check_out The value of the field carrying the rule.
	 * @param bool   $is_valid  Whether the pair should pass validation.
	 */
	public function test_blank_dates_skip_cross_field_comparisons( string $check_in, string $check_out, bool $is_valid ) {
		$this->register_stay_dates( true );

		$field = $this->controller->get_additional_fields()['plugin-namespace/check-out'];

		$this->assertSame( $is_valid, true === $this->controller->is_valid_field( $field, $this->stay_document_object( $check_in, $check_out ) ) );
	}

	/**
	 * @testdox Each field type contributes its own keywords to the REST API value schema.
	 */
	public function test_prepare_field_value_schema() {
		$fields = $this->controller->get_additional_fields();

		$date = $this->controller->prepare_field_value_schema( array( 'type' => 'string' ), $fields['plugin-namespace/delivery-date'] );
		$this->assertSame( 'string', $date['type'] );
		$this->assertArrayNotHasKey( 'pattern', $date, 'Date validation runs outside the REST API value schema.' );

		$checkbox = $this->controller->prepare_field_value_schema( array( 'type' => 'string' ), $fields['plugin-namespace/leave-on-porch'] );
		$this->assertSame( 'boolean', $checkbox['type'] );

		$select = $this->controller->prepare_field_value_schema( array( 'type' => 'string' ), $fields['plugin-namespace/job-function'] );
		$this->assertSame( array( 'director', 'engineering', 'customer-support', 'other' ), $select['enum'] );

		$text = $this->controller->prepare_field_value_schema( array( 'type' => 'string' ), $fields['plugin-namespace/gov-id'] );
		$this->assertSame( array( 'type' => 'string' ), $text, 'A type with no keywords of its own should leave the schema alone.' );
	}

	/**
	 * Registers a pair of date fields where the second must fall after the first.
	 *
	 * @param bool $allow_empty Whether the schema accepts an empty check-out.
	 */
	private function register_stay_dates( bool $allow_empty = false ) {
		$validation = array(
			'type'                   => 'string',
			'format'                 => 'date',
			'formatExclusiveMinimum' => array( '$data' => '1/plugin-namespace~1check-in' ),
		);
		if ( $allow_empty ) {
			$validation = array( 'anyOf' => array( array( 'const' => '' ), $validation ) );
		} else {
			unset( $validation['type'], $validation['format'] );
		}

		woocommerce_register_additional_checkout_field(
			array(
				'id'       => 'plugin-namespace/check-in',
				'label'    => 'Check-in',
				'location' => 'order',
				'type'     => 'date',
			)
		);
		woocommerce_register_additional_checkout_field(
			array(
				'id'         => 'plugin-namespace/check-out',
				'label'      => 'Check-out',
				'location'   => 'order',
				'type'       => 'date',
				'validation' => $validation,
			)
		);
	}

	/**
	 * Builds a document object holding the two stay dates as they reach rule evaluation.
	 *
	 * @param string $check_in  The value of the referenced field.
	 * @param string $check_out The value of the field carrying the rule.
	 * @return DocumentObject
	 */
	private function stay_document_object( string $check_in, string $check_out ): DocumentObject {
		$document_object = new DocumentObject(
			array(
				'checkout' => array(
					'additional_fields' => array(
						'plugin-namespace/check-in'  => $check_in,
						'plugin-namespace/check-out' => $check_out,
					),
				),
			)
		);
		$document_object->set_customer( new \WC_Customer( 0 ) );

		return $document_object;
	}

	/**
	 * @testdox The validate callback returns the rule's errorMessage, falling back to the label-based message.
	 *
	 * @testWith [{"errorMessage": "VAT must be two letters followed by 8 digits."}, "VAT must be two letters followed by 8 digits."]
	 *           [{}, "Please provide a valid VAT number"]
	 *           [{"errorMessage": {"_": {"pattern": "Bad VAT."}}}, "Please provide a valid VAT number"]
	 *
	 * @param array  $message_rules The message keyword added to the rule, if any.
	 * @param string $expected      The expected error message.
	 */
	public function test_validate_callback_uses_error_message( array $message_rules, string $expected ): void {
		woocommerce_register_additional_checkout_field(
			array(
				'id'         => 'plugin-namespace/vat',
				'label'      => 'VAT number',
				'location'   => 'order',
				'type'       => 'text',
				'validation' => array_merge(
					array(
						'type'    => 'string',
						'pattern' => '^[A-Z]{2}[0-9]{8}$',
					),
					$message_rules
				),
			)
		);

		$field           = $this->controller->get_additional_fields()['plugin-namespace/vat'];
		$document_object = new DocumentObject(
			array(
				'checkout' => array(
					'additional_fields' => array( 'plugin-namespace/vat' => 'bad' ),
				),
			)
		);
		$document_object->set_customer( new \WC_Customer( 0 ) );

		$result = call_user_func( $this->controller->get_validate_callback( $field, $document_object ), 'bad', $field );

		$this->assertWPError( $result );
		$this->assertSame( $expected, $result->get_error_message() );
	}

	/**
	 * @testdox A rule using $error is registered with a notice pointing to errorMessage.
	 */
	public function test_field_with_opis_error_keyword_is_registered_with_notice(): void {
		$this->setExpectedIncorrectUsage( 'woocommerce_register_additional_checkout_field' );

		woocommerce_register_additional_checkout_field(
			array(
				'id'         => 'plugin-namespace/vat',
				'label'      => 'VAT number',
				'location'   => 'order',
				'type'       => 'text',
				'validation' => array(
					'type'    => 'string',
					'pattern' => '^[A-Z]{2}[0-9]{8}$',
					'$error'  => 'VAT must be two letters followed by 8 digits.',
				),
			)
		);

		$this->assertArrayHasKey( 'plugin-namespace/vat', $this->controller->get_additional_fields(), 'Using $error must not block registration.' );
	}

	/**
	 * Registering a field before after_setup_theme warns the developer.
	 */
	public function test_registering_before_after_setup_theme_triggers_notice() {
		$this->setExpectedIncorrectUsage( 'woocommerce_register_additional_checkout_field' );

		$saved_action = $GLOBALS['wp_actions']['after_setup_theme'] ?? null;
		unset( $GLOBALS['wp_actions']['after_setup_theme'] );

		try {
			woocommerce_register_additional_checkout_field(
				array(
					'id'       => 'test-namespace/early-field',
					'label'    => 'Early field',
					'location' => 'contact',
				)
			);
		} finally {
			if ( null !== $saved_action ) {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the count cleared above to simulate registering before after_setup_theme.
				$GLOBALS['wp_actions']['after_setup_theme'] = $saved_action;
			}
			__internal_woocommerce_blocks_deregister_checkout_field( 'test-namespace/early-field' );
		}
	}
}
