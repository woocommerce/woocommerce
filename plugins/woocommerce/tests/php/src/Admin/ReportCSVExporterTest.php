<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Admin;

use Automattic\WooCommerce\Admin\ReportCSVExporter;
use WC_Unit_Test_Case;

/**
 * Tests for the ReportCSVExporter class.
 */
class ReportCSVExporterTest extends WC_Unit_Test_Case {

	/**
	 * The System Under Test.
	 *
	 * @var ReportCSVExporter
	 */
	private $sut;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->sut = new ReportCSVExporter();
	}

	/**
	 * @testdox A formula that would start a cell in a spreadsheet that splits on semicolons is escaped.
	 *
	 * @dataProvider provide_values_with_a_formula_inside
	 *
	 * @param string $value    Report value.
	 * @param string $expected Escaped value.
	 */
	public function test_formula_inside_a_value_is_escaped( string $value, string $expected ): void {
		$this->assertSame( $expected, $this->sut->escape_data( $value ) );
	}

	/**
	 * Values holding a formula after a semicolon or a line break.
	 *
	 * @return array<string, array{string, string}>
	 */
	public function provide_values_with_a_formula_inside(): array {
		return array(
			'equals after a semicolon'           => array( 'a;=label', "a;'=label" ),
			'plus after a semicolon'             => array( 'a;+1+1', "a;'+1+1" ),
			'minus after a semicolon'            => array( 'a;-1+1', "a;'-1+1" ),
			'at sign after a semicolon'          => array( 'a;@SUM(1)', "a;'@SUM(1)" ),
			'every formula in the value'         => array( 'a;=1;b;=2', "a;'=1;b;'=2" ),
			'space before the formula'           => array( 'a; =label', "a;' =label" ),
			'spaces around an opening quote'     => array( 'a; " =label"', 'a;\' " =label"' ),
			'ordinary text starting with minus'  => array( 'Gift set; -limited edition', "Gift set;' -limited edition" ),
			'entity-encoded category name'       => array( 'Sale &gt;=50%', "Sale &gt;'=50%" ),
			'tab before the formula'             => array( "a;\t=1+1", "a;'\t=1+1" ),
			'quote before the formula'           => array( 'a;"=1+1"', 'a;\'"=1+1"' ),
			'several quotes before the formula'  => array( 'a;"""=1+1', 'a;\'"""=1+1' ),
			'carriage return before the formula' => array( "a;\r=1+1", "a;'\r'=1+1" ),
			'formula on a new line'              => array( "a\n=1+1", "a\n'=1+1" ),
			'formula after a Windows line break' => array( "a\r\n=1+1", "a\r\n'=1+1" ),
			'repeated carriage returns'          => array( "a\r\r\rb", "a\r'\r'\rb" ),
			'line break after a semicolon'       => array( "a;\n=1+1", "a;\n'=1+1" ),
			'formula at the start and inside'    => array( '=1;=2', "'=1;'=2" ),
			'multibyte text around the formula'  => array( 'Škofja Loka;=1+1', "Škofja Loka;'=1+1" ),
			'text that is not valid UTF-8'       => array( "caf\xE9;=1+1", "caf\xE9;'=1+1" ),
		);
	}

	/**
	 * @testdox Ordinary text and closing quotes after a separator are preserved.
	 *
	 * @testWith ["Paris; France"]
	 *           ["a; \"limited edition\""]
	 *           ["{\"note\":\"see below;\"}"]
	 *           ["a;b=c"]
	 *           ["a=b"]
	 *           ["Unit 4 - Rear"]
	 *           ["line one\nline two"]
	 *           [""]
	 *
	 * @param string $value Report value.
	 */
	public function test_value_without_a_formula_inside_is_unchanged( string $value ): void {
		$this->assertSame( $value, $this->sut->escape_data( $value ) );
	}

	/**
	 * @testdox Numbers are not escaped.
	 *
	 * @testWith [-42]
	 *           [-4.2]
	 *
	 * @param int|float $value Report value.
	 */
	public function test_numbers_are_unchanged( $value ): void {
		$this->assertSame( $value, $this->sut->escape_data( $value ) );
	}
}
