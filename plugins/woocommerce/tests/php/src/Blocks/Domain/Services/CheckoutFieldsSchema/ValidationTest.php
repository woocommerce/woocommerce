<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Blocks\Domain\Services\CheckoutFieldsSchema;

use Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFieldsSchema\Validation;
use Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFieldsSchema\DocumentObject;
use WP_Error;
use WP_UnitTestCase;

/**
 * Tests for the Validation class.
 */
class ValidationTest extends WP_UnitTestCase {

	/**
	 * @testdox Invalid schemas report the failing keyword and a reason without internal wrappers or placeholders.
	 *
	 * @testWith [{"formatMinimum": "2026-05-01"}, "/", "format"]
	 *           [{"format": "time", "formatMinimum": "2026-05-01"}, "/format", "The value must be \"date\""]
	 *           [{"format": "date", "formatMaximum": 20260501}, "/formatMaximum", "string"]
	 *           [{"format": "date", "formatMaximum": "2026-02-30"}, "/formatMaximum", "date"]
	 *           [{"format": "date", "formatMinimum": {"$data": "not-a-pointer"}}, "/formatMinimum/$data", "json-pointer"]
	 *           [{"anyOf": [{"maxLength": -1}]}, "/anyOf/0/maxLength", "0"]
	 *           [{"pattern": "["}, "/pattern", "regex"]
	 *
	 * @param array  $rules  The invalid schema.
	 * @param string $path   The expected keyword path.
	 * @param string $reason The expected explanation.
	 */
	public function test_schema_error_explains_invalid_keyword( array $rules, string $path, string $reason ): void {
		$error = Validation::is_valid_schema( $rules );

		$this->assertWPError( $error );
		$message = $error->get_error_message();
		$this->assertStringContainsString( 'At "' . $path . '"', $message );
		$this->assertStringContainsString( $reason, $message );
		$this->assertStringNotContainsString( '/properties/test', $message );
		$this->assertStringNotContainsString( '{properties}', $message );
	}

	/**
	 * @testdox PHP-valid schemas with browser-incompatible patterns produce a separate warning with the keyword path.
	 *
	 * @testWith [{"anyOf": [{"not": {"properties": {"pattern": {"pattern": "\\@"}}}}]}, "/anyOf/0/not/properties/pattern/pattern"]
	 *           [{"items": {"pattern": "\\@"}}, "/items/pattern"]
	 *           [{"items": [{"pattern": "\\@"}]}, "/items/0/pattern"]
	 *           [{"patternProperties": {"^[a-z]+\\-$": {"type": "string"}}}, "/patternProperties"]
	 *
	 * @param array  $rules The schema with a browser-incompatible pattern.
	 * @param string $path  The expected keyword path.
	 */
	public function test_browser_incompatible_patterns_preserve_valid_schema( array $rules, string $path ): void {
		$this->assertTrue( Validation::is_valid_schema( $rules ), 'Browser compatibility must not invalidate a PHP-valid schema.' );
		$warning = Validation::find_unsupported_pattern( $rules );

		$this->assertWPError( $warning );
		$message = $warning->get_error_message();
		$this->assertStringContainsString( 'At "' . $path . '"', $message );
		$this->assertStringContainsString( 'JavaScript', $message );
		$this->assertStringNotContainsString( '/properties/test', $message );
	}

	/**
	 * @testdox A $data reference is accepted wherever the keyword's own value would be.
	 *
	 * One keyword per shape draft-07 gives these keywords: a number, a string, and an array.
	 *
	 * @testWith ["exclusiveMinimum"]
	 *           ["pattern"]
	 *           ["required"]
	 *
	 * @param string $keyword The keyword to set a $data reference on.
	 */
	public function test_data_references_are_accepted( string $keyword ) {
		$rules = array( $keyword => array( '$data' => '1/plugin~1other-field' ) );

		$this->assertTrue( Validation::is_valid_schema( $rules ), sprintf( 'The "%s" keyword should accept a $data reference.', $keyword ) );
	}

	/**
	 * @testdox A keyword that cannot take a $data reference still rejects one.
	 */
	public function test_data_reference_on_unsupported_keyword_is_rejected() {
		$this->assertInstanceOf( WP_Error::class, Validation::is_valid_schema( array( 'type' => array( '$data' => '1/plugin~1other-field' ) ) ) );
	}

	/**
	 * @testdox A malformed $data reference is rejected.
	 *
	 * @testWith [{"$data": 1}]
	 *           [{"$data": "1/plugin~1other-field", "extra": true}]
	 *           [{"$data": "not-a-pointer"}]
	 *           [{"$data": "/bad~2escape"}]
	 *
	 * @param array $reference The malformed reference.
	 */
	public function test_malformed_data_references_are_rejected( array $reference ) {
		$this->assertInstanceOf( WP_Error::class, Validation::is_valid_schema( array( 'exclusiveMinimum' => $reference ) ) );
	}

	/**
	 * @testdox Literal keyword values are still validated against their own types.
	 *
	 * @testWith [{"exclusiveMinimum": 20260101}, true]
	 *           [{"exclusiveMinimum": "20260101"}, false]
	 *           [{"type": "nonsense"}, false]
	 *           [{"required": "a"}, false]
	 *
	 * @param array $rules      The rules to validate.
	 * @param bool  $is_allowed Whether the rules should be accepted.
	 */
	public function test_literal_values_keep_their_constraints( array $rules, bool $is_allowed ) {
		$this->assertSame( $is_allowed, ! is_wp_error( Validation::is_valid_schema( $rules ) ), 'Widening a keyword for $data should not let a wrongly typed literal through.' );
	}
	/**
	 * @testdox Date limits compare strings with literal and cross-field bounds.
	 *
	 * @testWith ["formatMinimum", "2026-05-01", false]
	 *           ["formatMinimum", "2026-05-02", true]
	 *           ["formatMinimum", "2026-05-03", true]
	 *           ["formatMaximum", "2026-05-01", true]
	 *           ["formatMaximum", "2026-05-02", true]
	 *           ["formatMaximum", "2026-05-03", false]
	 *           ["formatExclusiveMinimum", "2026-05-01", false]
	 *           ["formatExclusiveMinimum", "2026-05-02", false]
	 *           ["formatExclusiveMinimum", "2026-05-03", true]
	 *           ["formatExclusiveMaximum", "2026-05-01", true]
	 *           ["formatExclusiveMaximum", "2026-05-02", false]
	 *           ["formatExclusiveMaximum", "2026-05-03", false]
	 *           ["formatMaximum", "2026-02-30", false]
	 *           ["formatMaximum", "2026--02--01", false]
	 *           ["formatMaximum", "2026/02/01", false]
	 *
	 * @param string $keyword  The comparison keyword.
	 * @param string $value    The date being validated.
	 * @param bool   $expected Whether the date should pass.
	 */
	public function test_date_format_limits( string $keyword, string $value, bool $expected ): void {
		$sut = $this->createMock( DocumentObject::class );
		$sut->method( 'get_data' )->willReturn(
			array(
				'date'            => $value,
				'hotel/reference' => '2026-05-02',
			)
		);

		foreach ( array( '2026-05-02', array( '$data' => '1/hotel~1reference' ), array( '$data' => '/hotel~1reference' ) ) as $limit ) {
			$rules = array(
				'properties' => array(
					'date' => array(
						'type'   => 'string',
						'format' => 'date',
						$keyword => $limit,
					),
				),
			);

			$this->assertTrue( Validation::is_valid_schema( $rules ) );
			$this->assertSame( $expected, ! is_wp_error( Validation::validate_document_object( $sut, $rules ) ) );
		}
	}

	/**
	 * @testdox Missing and blank date references skip comparison, while wrong types fail.
	 *
	 * @testWith [[], true]
	 *           [{"reference": ""}, true]
	 *           [{"reference": null}, false]
	 *           [{"reference": 20260501}, false]
	 *           [{"reference": false}, false]
	 *
	 * @param array $values   The referenced field values.
	 * @param bool  $expected Whether the comparison should pass.
	 */
	public function test_empty_date_references( array $values, bool $expected ): void {
		$sut = $this->createMock( DocumentObject::class );
		$sut->method( 'get_data' )->willReturn( array_merge( $values, array( 'date' => '2026-05-02' ) ) );
		$rules = array(
			'properties' => array(
				'date' => array(
					'format'        => 'date',
					'formatMinimum' => array( '$data' => '1/reference' ),
				),
			),
		);

		$this->assertSame( $expected, ! is_wp_error( Validation::validate_document_object( $sut, $rules ) ) );
	}

	/**
	 * @testdox Date limit rules require a date format and a date string or valid pointer.
	 *
	 * @testWith [{"formatMinimum": "2026-05-01"}, false]
	 *           [{"format": "time", "formatMinimum": "12:00:00Z"}, false]
	 *           [{"format": "date", "formatMaximum": 20260501}, false]
	 *           [{"format": "date", "formatMaximum": "2026-02-30"}, false]
	 *           [{"format": "date", "formatMinimum": {"$data": "not-a-pointer"}}, false]
	 *           [{"format": "date", "formatMinimum": "2026-05-01"}, true]
	 *           [{"format": "date", "formatMaximum": {"$data": "1/reference"}}, true]
	 *
	 * @param array $rules    The field rules.
	 * @param bool  $expected Whether registration should accept them.
	 */
	public function test_date_limit_schema_registration( array $rules, bool $expected ): void {
		$this->assertSame( $expected, ! is_wp_error( Validation::is_valid_schema( $rules ) ) );
	}

	/**
	 * @testdox The server returns the errorMessage of the rule that failed, as the browser does.
	 *
	 * @testWith ["bad", "VAT must be two letters followed by 8 digits."]
	 *           ["GB12345678", null]
	 *
	 * @param string      $value    The submitted value.
	 * @param string|null $expected The expected error message, or null when the value is valid.
	 */
	public function test_error_message_is_returned_for_failing_rule( string $value, ?string $expected ): void {
		$result = Validation::validate_document_object(
			$this->document_with_vat( $value ),
			$this->vat_rules( array( 'errorMessage' => 'VAT must be two letters followed by 8 digits.' ) )
		);

		if ( null === $expected ) {
			$this->assertTrue( $result );
			return;
		}

		$this->assertWPError( $result );
		$this->assertSame( $expected, $result->get_error_message() );
		$this->assertTrue( $result->get_error_data()['has_custom_message'] );
	}

	/**
	 * @testdox Keyword-specific errorMessage values, including the "_" fallback, are matched to the failing keyword.
	 *
	 * @testWith ["ab", "Too short."]
	 *           ["abcdef", "Wrong format."]
	 *
	 * @param string $value    The submitted value.
	 * @param string $expected The expected error message.
	 */
	public function test_keyword_error_messages_match_failing_keyword( string $value, string $expected ): void {
		$rules = array(
			'properties' => array(
				'vat' => array(
					'type'         => 'string',
					'minLength'    => 3,
					'pattern'      => '^[a-c]+$',
					'errorMessage' => array(
						'minLength' => 'Too short.',
						'_'         => 'Wrong format.',
					),
				),
			),
		);

		$result = Validation::validate_document_object( $this->document_with_vat( $value ), $rules );

		$this->assertWPError( $result );
		$this->assertSame( $expected, $result->get_error_message() );
	}

	/**
	 * @testdox An errorMessage nested inside a combining keyword is used.
	 */
	public function test_error_message_in_nested_subschema_is_used(): void {
		$rules = array(
			'properties' => array(
				'vat' => array(
					'allOf' => array(
						array(
							'pattern'      => '^[A-Z]',
							'errorMessage' => 'Start with a capital letter.',
						),
					),
				),
			),
		);

		$result = Validation::validate_document_object( $this->document_with_vat( 'bad' ), $rules );

		$this->assertWPError( $result );
		$this->assertSame( 'Start with a capital letter.', $result->get_error_message() );
	}

	/**
	 * @testdox Rules without an errorMessage, or with the unsupported $error keyword, keep the generic error.
	 *
	 * @testWith [{}]
	 *           [{"$error": "Opis-only message."}]
	 *
	 * @param array $message_rules The message keyword added to the rule, if any.
	 */
	public function test_generic_error_without_error_message( array $message_rules ): void {
		$result = Validation::validate_document_object( $this->document_with_vat( 'bad' ), $this->vat_rules( $message_rules ) );

		$this->assertWPError( $result );
		$this->assertSame( 'Invalid field.', $result->get_error_message() );
		$this->assertEmpty( $result->get_error_data() );
	}

	/**
	 * @testdox The errorMessage is returned as written, without filling Opis placeholders the browser would show literally.
	 */
	public function test_error_message_placeholders_are_not_filled(): void {
		$result = Validation::validate_document_object(
			$this->document_with_vat( 'bad' ),
			$this->vat_rules( array( 'errorMessage' => 'Must match {pattern}.' ) )
		);

		$this->assertWPError( $result );
		$this->assertSame( 'Must match {pattern}.', $result->get_error_message() );
	}

	/**
	 * @testdox An errorMessage whose text matches an Opis default message is still returned as the custom message.
	 */
	public function test_error_message_matching_an_opis_default_is_used(): void {
		$result = Validation::validate_document_object(
			$this->document_with_vat( 'bad' ),
			$this->vat_rules( array( 'errorMessage' => 'The string should match pattern: {pattern}' ) )
		);

		$this->assertWPError( $result );
		$this->assertSame( 'The string should match pattern: {pattern}', $result->get_error_message() );
		$this->assertTrue( $result->get_error_data()['has_custom_message'] );
	}

	/**
	 * @testdox Unsupported errorMessage shapes are ignored and the value still fails with the generic error.
	 *
	 * @testWith [{"_": {"pattern": "Bad VAT."}}]
	 *           [{"pattern": {"nested": "Bad VAT."}}]
	 *           [{"pattern": ["Bad VAT."]}]
	 *           [{"pattern": 5}]
	 *           [["Bad VAT."]]
	 *
	 * @param array $error_message The malformed errorMessage value.
	 */
	public function test_unsupported_error_message_shapes_keep_the_field_invalid( array $error_message ): void {
		$result = Validation::validate_document_object(
			$this->document_with_vat( 'bad' ),
			$this->vat_rules( array( 'errorMessage' => $error_message ) )
		);

		$this->assertWPError( $result );
		$this->assertSame( 'Invalid field.', $result->get_error_message() );
	}

	/**
	 * @testdox Messages keyed by property name under "required" are used for the missing property.
	 */
	public function test_required_error_message_keyed_by_property(): void {
		$document_object = $this->createMock( DocumentObject::class );
		// Another property keeps the data a JSON object; an empty array would encode as a JSON list.
		$document_object->method( 'get_data' )->willReturn( array( 'company' => 'Central Perk' ) );

		$result = Validation::validate_document_object(
			$document_object,
			array(
				'type'         => 'object',
				'required'     => array( 'vat' ),
				'properties'   => array( 'vat' => array( 'type' => 'string' ) ),
				'errorMessage' => array( 'required' => array( 'vat' => 'Enter your VAT number.' ) ),
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'Enter your VAT number.', $result->get_error_message() );
	}

	/**
	 * @testdox The $error keyword is detected at any depth so its use can be reported.
	 *
	 * @testWith [{"type": "string", "$error": "Message."}, true]
	 *           [{"anyOf": [{"pattern": "^a", "$error": "Message."}]}, true]
	 *           [{"checkout": {"properties": {"customer_note": {"$error": "Message."}}}}, true]
	 *           [{"type": "string", "errorMessage": "Message."}, false]
	 *           [{"properties": {"$error": {"type": "string"}}}, false]
	 *           [{"enum": [{"$error": "Data, not a rule."}]}, false]
	 *
	 * @param array $rules    The rules to check.
	 * @param bool  $expected Whether $error should be found.
	 */
	public function test_uses_opis_error_keyword( array $rules, bool $expected ): void {
		$this->assertSame( $expected, Validation::uses_opis_error_keyword( $rules ) );
	}

	/**
	 * Builds a document object holding a single VAT value.
	 *
	 * @param string $value The VAT value.
	 * @return DocumentObject
	 */
	private function document_with_vat( string $value ): DocumentObject {
		$document_object = $this->createMock( DocumentObject::class );
		$document_object->method( 'get_data' )->willReturn( array( 'vat' => $value ) );

		return $document_object;
	}

	/**
	 * Builds rules requiring the VAT to be two capital letters and eight digits.
	 *
	 * @param array $message_rules Message keywords to add to the VAT rule.
	 * @return array
	 */
	private function vat_rules( array $message_rules = array() ): array {
		return array(
			'properties' => array(
				'vat' => array_merge(
					array(
						'type'    => 'string',
						'pattern' => '^[A-Z]{2}[0-9]{8}$',
					),
					$message_rules
				),
			),
		);
	}
}
