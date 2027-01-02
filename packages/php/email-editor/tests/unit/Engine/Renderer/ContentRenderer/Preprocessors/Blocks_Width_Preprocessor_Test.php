<?php
/**
 * This file is part of the WooCommerce Email Editor package
 *
 * @package Automattic\WooCommerce\EmailEditor
 */

declare(strict_types = 1);
namespace Automattic\WooCommerce\EmailEditor\Engine\Renderer\Preprocessors;

use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Preprocessors\Blocks_Width_Preprocessor;

/**
 * Unit test for Blocks_Width_Preprocessor
 */
class Blocks_Width_Preprocessor_Test extends \Email_Editor_Unit_Test {

	/**
	 * Instance of Blocks_Width_Preprocessor
	 *
	 * @var Blocks_Width_Preprocessor
	 */
	private $preprocessor;

	/**
	 * Layout configuration
	 *
	 * @var array{contentSize: string}
	 */
	private array $layout;

	/**
	 * Styles configuration
	 *
	 * @var array{spacing: array{padding: array{bottom: string, left: string, right: string, top: string}, blockGap: string}} $styles
	 */
	private array $styles;

	/**
	 * Set up the test
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->preprocessor = new Blocks_Width_Preprocessor();
		$this->layout       = array( 'contentSize' => '660px' );
		$this->styles       = array(
			'spacing' => array(
				'padding'  => array(
					'left'   => '10px',
					'right'  => '10px',
					'top'    => '10px',
					'bottom' => '10px',
				),
				'blockGap' => '10px',
			),
		);
	}

	/**
	 * Test it calculates width without padding
	 */
	public function testItCalculatesWidthWithoutPadding(): void {
		$blocks                       = array(
			array(
				'blockName'   => 'core/columns',
				'attrs'       => array(),
				'innerBlocks' => array(
					array(
						'blockName'   => 'core/column',
						'attrs'       => array(
							'width' => '50%',
						),
						'innerBlocks' => array(),
					),
					array(
						'blockName'   => 'core/column',
						'attrs'       => array(
							'width' => '25%',
						),
						'innerBlocks' => array(),
					),
					array(
						'blockName'   => 'core/column',
						'attrs'       => array(
							'width' => '100px',
						),
						'innerBlocks' => array(),
					),
				),
			),
		);
		$styles                       = $this->styles;
		$styles['spacing']['padding'] = array(
			'left'   => '0px',
			'right'  => '0px',
			'top'    => '0px',
			'bottom' => '0px',
		);
		$result                       = $this->preprocessor->preprocess( $blocks, $this->layout, $styles );
		$result                       = $result[0];
		$this->assertEquals( '660px', $result['email_attrs']['width'] );
		$this->assertCount( 3, $result['innerBlocks'] );
		$this->assertEquals( '330px', $result['innerBlocks'][0]['email_attrs']['width'] ); // 660 * 0.5
		$this->assertEquals( '165px', $result['innerBlocks'][1]['email_attrs']['width'] ); // 660 * 0.25
		$this->assertEquals( '100px', $result['innerBlocks'][2]['email_attrs']['width'] );
	}

	/**
	 * Test it calculates width for column with layout padding
	 */
	public function testItCalculatesWidthWithLayoutPadding(): void {
		$blocks = array(
			array(
				'blockName'   => 'core/columns',
				'attrs'       => array(),
				'innerBlocks' => array(
					array(
						'blockName'   => 'core/column',
						'attrs'       => array(
							'width' => '33%',
						),
						'innerBlocks' => array(),
					),
					array(
						'blockName'   => 'core/column',
						'attrs'       => array(
							'width' => '100px',
						),
						'innerBlocks' => array(),
					),
					array(
						'blockName'   => 'core/column',
						'attrs'       => array(
							'width' => '20%',
						),
						'innerBlocks' => array(),
					),
				),
			),
		);
		$result = $this->preprocessor->preprocess( $blocks, $this->layout, $this->styles );
		$result = $result[0];
		$this->assertCount( 3, $result['innerBlocks'] );
		$this->assertEquals( '218px', $result['innerBlocks'][0]['email_attrs']['width'] ); // 660 * 0.33
		$this->assertEquals( '100px', $result['innerBlocks'][1]['email_attrs']['width'] );
		$this->assertEquals( '132px', $result['innerBlocks'][2]['email_attrs']['width'] ); // 660 * 0.2
	}

	/**
	 * Test it calculates width of block in column
	 */
	public function testItCalculatesWidthOfBlockInColumn(): void {
		$blocks       = array(
			array(
				'blockName'   => 'core/columns',
				'attrs'       => array(),
				'innerBlocks' => array(
					array(
						'blockName'   => 'core/column',
						'attrs'       => array(
							'width' => '40%',
							'style' => array(
								'spacing' => array(
									'padding' => array(
										'left'  => '10px',
										'right' => '10px',
									),
								),
							),
						),
						'innerBlocks' => array(
							array(
								'blockName'   => 'core/paragraph',
								'attrs'       => array(),
								'innerBlocks' => array(),
							),
						),
					),
					array(
						'blockName'   => 'core/column',
						'attrs'       => array(
							'width' => '60%',
							'style' => array(
								'spacing' => array(
									'padding' => array(
										'left'  => '25px',
										'right' => '15px',
									),
								),
							),
						),
						'innerBlocks' => array(
							array(
								'blockName'   => 'core/paragraph',
								'attrs'       => array(),
								'innerBlocks' => array(),
							),
						),
					),
				),
			),
		);
		$result       = $this->preprocessor->preprocess( $blocks, $this->layout, $this->styles );
		$inner_blocks = $result[0]['innerBlocks'];

		$this->assertCount( 2, $inner_blocks );
		$this->assertEquals( '264px', $inner_blocks[0]['email_attrs']['width'] ); // 660 * 0.4
		$this->assertEquals( '244px', $inner_blocks[0]['innerBlocks'][0]['email_attrs']['width'] ); // 264 - 10 - 10
		$this->assertEquals( '396px', $inner_blocks[1]['email_attrs']['width'] ); // 660 * 0.6
		$this->assertEquals( '356px', $inner_blocks[1]['innerBlocks'][0]['email_attrs']['width'] ); // 396 - 25 - 15
	}

	/**
	 * Test it calculates width for column with padding
	 */
	public function testItAddsMissingColumnWidth(): void {
		$blocks       = array(
			array(
				'blockName'   => 'core/columns',
				'attrs'       => array(),
				'innerBlocks' => array(
					array(
						'blockName'   => 'core/column',
						'attrs'       => array(),
						'innerBlocks' => array(
							array(
								'blockName'   => 'core/paragraph',
								'attrs'       => array(),
								'innerBlocks' => array(),
							),
						),
					),
					array(
						'blockName'   => 'core/column',
						'attrs'       => array(),
						'innerBlocks' => array(
							array(
								'blockName'   => 'core/paragraph',
								'attrs'       => array(),
								'innerBlocks' => array(),
							),
						),
					),
					array(
						'blockName'   => 'core/column',
						'attrs'       => array(),
						'innerBlocks' => array(
							array(
								'blockName'   => 'core/paragraph',
								'attrs'       => array(),
								'innerBlocks' => array(),
							),
						),
					),
				),
			),
		);
		$result       = $this->preprocessor->preprocess( $blocks, array( 'contentSize' => '620px' ), $this->styles );
		$inner_blocks = $result[0]['innerBlocks'];

		$this->assertCount( 3, $inner_blocks );
		$this->assertEquals( '206.67px', $inner_blocks[0]['email_attrs']['width'] ); // 620 / 3 rounded to 2 decimal places.
		$this->assertEquals( '207px', $inner_blocks[0]['innerBlocks'][0]['email_attrs']['width'] ); // Rounded to integer.
		$this->assertEquals( '206.67px', $inner_blocks[1]['email_attrs']['width'] ); // 620 / 3 rounded to 2 decimal places.
		$this->assertEquals( '207px', $inner_blocks[1]['innerBlocks'][0]['email_attrs']['width'] ); // Rounded to integer.
		$this->assertEquals( '206.67px', $inner_blocks[2]['email_attrs']['width'] ); // 620 / 3 rounded to 2 decimal places.
		$this->assertEquals( '207px', $inner_blocks[2]['innerBlocks'][0]['email_attrs']['width'] ); // Rounded to integer.
	}

	/**
	 * Test it calculates width for column with padding
	 */
	public function testItCalculatesMissingColumnWidth(): void {
		$blocks       = array(
			array(
				'blockName'   => 'core/columns',
				'attrs'       => array(
					'style' => array(
						'spacing' => array(
							'padding' => array(
								'left'  => '25px',
								'right' => '15px',
							),
						),
					),
				),
				'innerBlocks' => array(
					array(
						'blockName'   => 'core/column',
						'attrs'       => array(
							'width' => '33.33%',
						),
						'innerBlocks' => array(),
					),
					array(
						'blockName'   => 'core/column',
						'attrs'       => array(
							'width' => '200px',
						),
						'innerBlocks' => array(),
					),
					array(
						'blockName'   => 'core/column',
						'attrs'       => array(),
						'innerBlocks' => array(),
					),
				),
			),
		);
		$result       = $this->preprocessor->preprocess( $blocks, $this->layout, $this->styles );
		$inner_blocks = $result[0]['innerBlocks'];

		$this->assertCount( 3, $inner_blocks );
		$this->assertEquals( '207px', $inner_blocks[0]['email_attrs']['width'] ); // 620 * 0.3333
		$this->assertEquals( '200px', $inner_blocks[1]['email_attrs']['width'] ); // already defined.
		$this->assertEquals( '213px', $inner_blocks[2]['email_attrs']['width'] ); // 620 - 207 - 200
	}

	/**
	 * Test it calculates width for column with padding
	 */
	public function testItDoesNotSubtractPaddingForFullWidthBlocks(): void {
		$blocks = array(
			array(
				'blockName'   => 'core/columns',
				'attrs'       => array(
					'align' => 'full',
				),
				'innerBlocks' => array(),
			),
			array(
				'blockName'   => 'core/columns',
				'attrs'       => array(),
				'innerBlocks' => array(),
			),
		);
		$result = $this->preprocessor->preprocess( $blocks, $this->layout, $this->styles );

		$this->assertCount( 2, $result );
		$this->assertEquals( '660px', $result[0]['email_attrs']['width'] ); // full width.
		$this->assertEquals( '660px', $result[1]['email_attrs']['width'] ); // no root padding in email_attrs, full width.
	}

	/**
	 * Test it subtracts root padding from block widths when set in email_attrs by Spacing_Preprocessor
	 */
	public function testItSubtractsRootPaddingFromEmailAttrs(): void {
		$blocks = array(
			// Block with root padding (set by Spacing_Preprocessor).
			array(
				'blockName'   => 'core/columns',
				'attrs'       => array(),
				'email_attrs' => array(
					'root-padding-left'  => '10px',
					'root-padding-right' => '10px',
				),
				'innerBlocks' => array(),
			),
			// Block without root padding (e.g., container that manages its own layout).
			array(
				'blockName'   => 'core/group',
				'attrs'       => array(),
				'innerBlocks' => array(),
			),
			// Full-width block with root padding should not be subtracted.
			array(
				'blockName'   => 'core/columns',
				'attrs'       => array(
					'align' => 'full',
				),
				'email_attrs' => array(
					'root-padding-left'  => '10px',
					'root-padding-right' => '10px',
				),
				'innerBlocks' => array(),
			),
		);
		$result = $this->preprocessor->preprocess( $blocks, $this->layout, $this->styles );

		$this->assertCount( 3, $result );
		$this->assertEquals( '640px', $result[0]['email_attrs']['width'] ); // 660 - 10 - 10.
		$this->assertEquals( '660px', $result[1]['email_attrs']['width'] ); // No root padding, full width.
		$this->assertEquals( '660px', $result[2]['email_attrs']['width'] ); // Full-width, not subtracted.
	}

	/**
	 * Test it calculates width for column with padding
	 */
	public function testItCalculatesWidthForColumnWithoutDefinition(): void {
		$blocks = array(
			array(
				'blockName'   => 'core/columns',
				'attrs'       => array(
					'style' => array(
						'spacing' => array(
							'padding' => array(
								'left'  => '25px',
								'right' => '15px',
							),
						),
					),
				),
				'innerBlocks' => array(
					array(
						'blockName'   => 'core/column',
						'attrs'       => array(
							'width' => '140px',
							'style' => array(
								'spacing' => array(
									'padding' => array(
										'left'  => '25px',
										'right' => '15px',
									),
								),
							),
						),
						'innerBlocks' => array(),
					),
					array(
						'blockName'   => 'core/column',
						'attrs'       => array(
							'style' => array(
								'spacing' => array(
									'padding' => array(
										'left'  => '10px',
										'right' => '10px',
									),
								),
							),
						),
						'innerBlocks' => array(),
					),
					array(
						'blockName'   => 'core/column',
						'attrs'       => array(
							'style' => array(
								'spacing' => array(
									'padding' => array(
										'left'  => '20px',
										'right' => '20px',
									),
								),
							),
						),
						'innerBlocks' => array(),
					),
				),
			),
		);

		$result = $this->preprocessor->preprocess( $blocks, $this->layout, $this->styles );
		$this->assertCount( 3, $result[0]['innerBlocks'] );
		$this->assertEquals( '140px', $result[0]['innerBlocks'][0]['email_attrs']['width'] );
		$this->assertEquals( '230px', $result[0]['innerBlocks'][1]['email_attrs']['width'] );
		$this->assertEquals( '250px', $result[0]['innerBlocks'][2]['email_attrs']['width'] );

		$blocks = array(
			array(
				'blockName'   => 'core/columns',
				'attrs'       => array(),
				'innerBlocks' => array(
					array(
						'blockName'   => 'core/column',
						'attrs'       => array(
							'width' => '140px',
							'style' => array(
								'spacing' => array(
									'padding' => array(
										'left'  => '25px',
										'right' => '15px',
									),
								),
							),
						),
						'innerBlocks' => array(),
					),
					array(
						'blockName'   => 'core/column',
						'attrs'       => array(),
						'innerBlocks' => array(),
					),
				),
			),
		);

		$result = $this->preprocessor->preprocess( $blocks, $this->layout, $this->styles );
		$this->assertCount( 2, $result[0]['innerBlocks'] );
		$this->assertEquals( '140px', $result[0]['innerBlocks'][0]['email_attrs']['width'] );
		$this->assertEquals( '520px', $result[0]['innerBlocks'][1]['email_attrs']['width'] );
	}

	/**
	 * Test it calculates width for column with border
	 */
	public function testItCalculatesWidthForColumnWithBorder(): void {
		$blocks = array(
			array(
				'blockName'   => 'core/columns',
				'attrs'       => array(
					'style' => array(
						'border'  => array(
							'width' => '10px',
						),
						'spacing' => array(
							'padding' => array(
								'left'  => '25px',
								'right' => '15px',
							),
						),
					),
				),
				'innerBlocks' => array(
					array(
						'blockName'   => 'core/column',
						'attrs'       => array(
							'width' => '140px',
							'style' => array(
								'border'  => array(
									'left'  => array(
										'width' => '5px',
									),
									'right' => array(
										'width' => '5px',
									),
								),
								'spacing' => array(
									'padding' => array(
										'left'  => '25px',
										'right' => '15px',
									),
								),
							),
						),
						'innerBlocks' => array(),
					),
					array(
						'blockName'   => 'core/column',
						'attrs'       => array(),
						'innerBlocks' => array(
							array(
								'blockName'   => 'core/image',
								'attrs'       => array(),
								'innerBlocks' => array(),
							),
						),
					),
					array(
						'blockName'   => 'core/column',
						'attrs'       => array(
							'style' => array(
								'border'  => array(
									'width' => '15px',
								),
								'spacing' => array(
									'padding' => array(
										'left'  => '20px',
										'right' => '20px',
									),
								),
							),
						),
						'innerBlocks' => array(
							array(
								'blockName'   => 'core/image',
								'attrs'       => array(),
								'innerBlocks' => array(),
							),
						),
					),
				),
			),
		);

		$result = $this->preprocessor->preprocess( $blocks, $this->layout, $this->styles );
		$this->assertCount( 3, $result[0]['innerBlocks'] );
		$this->assertEquals( '140px', $result[0]['innerBlocks'][0]['email_attrs']['width'] );
		$this->assertEquals( '195px', $result[0]['innerBlocks'][1]['email_attrs']['width'] );
		$this->assertEquals( '265px', $result[0]['innerBlocks'][2]['email_attrs']['width'] );
		$image_block = $result[0]['innerBlocks'][1]['innerBlocks'][0];
		$this->assertEquals( '195px', $image_block['email_attrs']['width'] ); // 195 column width, no column border or padding.
		$image_block = $result[0]['innerBlocks'][2]['innerBlocks'][0];
		$this->assertEquals( '195px', $image_block['email_attrs']['width'] ); // 265 - 30 (15px border each side) - 40 (20px padding each side).
	}

	/**
	 * Test it subtracts container padding from block widths
	 */
	public function testItSubtractsContainerPaddingFromEmailAttrs(): void {
		$blocks = array(
			// Block with both root and container padding.
			array(
				'blockName'   => 'core/paragraph',
				'attrs'       => array(),
				'email_attrs' => array(
					'root-padding-left'       => '10px',
					'root-padding-right'      => '10px',
					'container-padding-left'  => '20px',
					'container-padding-right' => '20px',
				),
				'innerBlocks' => array(),
			),
			// Alignfull block: container padding should NOT be subtracted.
			array(
				'blockName'   => 'core/group',
				'attrs'       => array(
					'align' => 'full',
				),
				'email_attrs' => array(),
				'innerBlocks' => array(),
			),
			// Block with only container padding.
			array(
				'blockName'   => 'core/paragraph',
				'attrs'       => array(),
				'email_attrs' => array(
					'container-padding-left'  => '15px',
					'container-padding-right' => '15px',
				),
				'innerBlocks' => array(),
			),
		);
		$result = $this->preprocessor->preprocess( $blocks, $this->layout, $this->styles );

		$this->assertCount( 3, $result );
		// 660 - 10 - 10 (root) - 20 - 20 (container) = 600.
		$this->assertEquals( '600px', $result[0]['email_attrs']['width'] );
		// Full-width: 660px (nothing subtracted).
		$this->assertEquals( '660px', $result[1]['email_attrs']['width'] );
		// 660 - 15 - 15 (container only) = 630.
		$this->assertEquals( '630px', $result[2]['email_attrs']['width'] );
	}

	/**
	 * Test it handles non-string width values
	 */
	public function testItHandlesNonStringWidthValues(): void {
		$styles                       = $this->styles;
		$styles['spacing']['padding'] = array(
			'left'   => '0px',
			'right'  => '0px',
			'top'    => '0px',
			'bottom' => '0px',
		);

		// Test numeric width (should be treated as percentage).
		$blocks = array(
			array(
				'blockName'   => 'core/paragraph',
				'attrs'       => array(
					'width' => 50,
				),
				'innerBlocks' => array(),
			),
		);
		$result = $this->preprocessor->preprocess( $blocks, $this->layout, $styles );
		$this->assertEquals( '330px', $result[0]['email_attrs']['width'] ); // 660 * 0.5

		// Test array width (should default to 100%).
		$blocks = array(
			array(
				'blockName'   => 'core/paragraph',
				'attrs'       => array(
					'width' => array( 'value' => 50 ),
				),
				'innerBlocks' => array(),
			),
		);
		$result = $this->preprocessor->preprocess( $blocks, $this->layout, $styles );
		$this->assertEquals( '660px', $result[0]['email_attrs']['width'] ); // 100% of 660

		// Test boolean width (should default to 100%).
		$blocks = array(
			array(
				'blockName'   => 'core/paragraph',
				'attrs'       => array(
					'width' => true,
				),
				'innerBlocks' => array(),
			),
		);
		$result = $this->preprocessor->preprocess( $blocks, $this->layout, $styles );
		$this->assertEquals( '660px', $result[0]['email_attrs']['width'] ); // 100% of 660
	}

	/**
	 * Test it shrinks two columns saved at 100% each to half the row
	 */
	public function testItShrinksColumnsThatAddUpToMoreThanTheRow(): void {
		$result  = $this->preprocessor->preprocess( $this->get_columns_blocks( array( '100%', '100%' ) ), array( 'contentSize' => '580px' ), $this->styles );
		$columns = $result[0]['innerBlocks'];

		$this->assertEquals( '290px', $columns[0]['email_attrs']['column-width'] );
		$this->assertEquals( '290px', $columns[0]['email_attrs']['width'] );
		$this->assertEquals( '290px', $columns[0]['innerBlocks'][0]['email_attrs']['width'] );
		$this->assertEquals( '290px', $columns[1]['email_attrs']['column-width'] );
		$this->assertEquals( '290px', $columns[1]['email_attrs']['width'] );
		$this->assertEquals( '290px', $columns[1]['innerBlocks'][0]['email_attrs']['width'] );
		$this->assertEquals( '100%', $columns[0]['attrs']['width'], 'Saved attributes are left untouched.' );
	}

	/**
	 * Test it shrinks three columns at 50% each to a third of the row
	 */
	public function testItShrinksThreeColumnsAtHalfWidthToThirds(): void {
		$result  = $this->preprocessor->preprocess( $this->get_columns_blocks( array( '50%', '50%', '50%' ) ), array( 'contentSize' => '600px' ), $this->styles );
		$columns = $result[0]['innerBlocks'];

		$this->assertCount( 3, $columns );
		foreach ( $columns as $column ) {
			$this->assertEquals( '200px', $column['email_attrs']['column-width'] );
			$this->assertEquals( '200px', $column['email_attrs']['width'] );
		}
	}

	/**
	 * Test it compares mixed px and % widths in pixels
	 */
	public function testItShrinksMixedPixelAndPercentColumns(): void {
		$result  = $this->preprocessor->preprocess( $this->get_columns_blocks( array( '400px', '100%' ) ), array( 'contentSize' => '580px' ), $this->styles );
		$columns = $result[0]['innerBlocks'];

		// 400 + 580 = 980, scaled by 580 / 980 and floored to whole pixels.
		$this->assertEquals( '236px', $columns[0]['email_attrs']['column-width'] );
		$this->assertEquals( '343px', $columns[1]['email_attrs']['column-width'] );
	}

	/**
	 * Test it leaves columns that fit the row unchanged
	 */
	public function testItDoesNotShrinkColumnsThatFit(): void {
		$result  = $this->preprocessor->preprocess( $this->get_columns_blocks( array( '30%', '70%' ) ), array( 'contentSize' => '580px' ), $this->styles );
		$columns = $result[0]['innerBlocks'];

		$this->assertArrayNotHasKey( 'column-width', $columns[0]['email_attrs'] );
		$this->assertArrayNotHasKey( 'column-width', $columns[1]['email_attrs'] );
		$this->assertEquals( '174px', $columns[0]['email_attrs']['width'] );
		$this->assertEquals( '406px', $columns[1]['email_attrs']['width'] );
	}

	/**
	 * Test rounding percent widths to whole pixels doesn't count as overflowing
	 */
	public function testItDoesNotShrinkColumnsThatOverflowOnlyByRounding(): void {
		$result  = $this->preprocessor->preprocess( $this->get_columns_blocks( array( '33.33%', '33.33%', '33.33%' ) ), array( 'contentSize' => '620px' ), $this->styles );
		$columns = $result[0]['innerBlocks'];

		$this->assertCount( 3, $columns );
		foreach ( $columns as $column ) {
			$this->assertArrayNotHasKey( 'column-width', $column['email_attrs'] );
			$this->assertEquals( '207px', $column['email_attrs']['width'] );
		}
	}

	/**
	 * Test a column without a width next to a full-width column gets a positive share of the row
	 */
	public function testItGivesUnsetColumnAShareWhenDefinedColumnsFillTheRow(): void {
		$result  = $this->preprocessor->preprocess( $this->get_columns_blocks( array( '100%', null ) ), array( 'contentSize' => '580px' ), $this->styles );
		$columns = $result[0]['innerBlocks'];

		// The unset column gets an equal share (290px), then 580 + 290 is scaled to fit 580 and floored.
		$this->assertEquals( '386px', $columns[0]['email_attrs']['column-width'] );
		$this->assertEquals( '193px', $columns[1]['email_attrs']['column-width'] );
	}

	/**
	 * Test a block with a pixel width gets no more than its column's width, so an image resized wider than its column can't push the row apart
	 */
	public function testItCapsAPixelWidthAtTheColumnWidth(): void {
		$blocks = $this->get_columns_blocks( array( '50%', '50%' ) );

		$blocks[0]['innerBlocks'][0]['innerBlocks'] = array(
			array(
				'blockName'   => 'core/image',
				'attrs'       => array( 'width' => '500px' ),
				'innerBlocks' => array(),
			),
		);

		$result = $this->preprocessor->preprocess( $blocks, array( 'contentSize' => '600px' ), $this->styles );

		$this->assertSame( '300px', $result[0]['innerBlocks'][0]['innerBlocks'][0]['email_attrs']['width'] );
	}

	/**
	 * Test a column that takes root padding keeps the width its row gives it, so an image in a full-width single column fills the email
	 */
	public function testItDoesNotCapAColumnThatTakesRootPadding(): void {
		$blocks = $this->get_columns_blocks( array( null ) );

		$blocks[0]['attrs']['align']                = 'full';
		$blocks[0]['innerBlocks'][0]['email_attrs'] = array(
			'root-padding-left'  => '24px',
			'root-padding-right' => '24px',
		);
		$blocks[0]['innerBlocks'][0]['innerBlocks'] = array(
			array(
				'blockName'   => 'core/image',
				'attrs'       => array(),
				'innerBlocks' => array(),
			),
		);

		$column = $this->preprocessor->preprocess( $blocks, array( 'contentSize' => '600px' ), $this->styles )[0]['innerBlocks'][0];

		$this->assertSame( '600px', $column['email_attrs']['width'] );
		$this->assertSame( '600px', $column['innerBlocks'][0]['email_attrs']['width'] );
	}

	/**
	 * Test a row with no room left (padding wider than the parent) shares the block's own width instead of shrinking to negative widths
	 */
	public function testItFitsColumnsInARowWithNoRoom(): void {
		$blocks = $this->get_columns_blocks( array( '100px', '100px' ) );

		$blocks[0]['attrs']['style']['spacing']['padding'] = array(
			'left'  => '80px',
			'right' => '80px',
		);
		$columns = $this->preprocessor->preprocess( $blocks, array( 'contentSize' => '100px' ), $this->styles )[0]['innerBlocks'];
		$this->assertSame( '50px', $columns[0]['email_attrs']['column-width'] );
		$this->assertSame( '50px', $columns[0]['email_attrs']['width'] );

		// Zero widths in that row would otherwise divide by zero.
		$blocks[0]['innerBlocks'] = $this->get_columns_blocks( array( '0%', '0px' ) )[0]['innerBlocks'];
		$columns                  = $this->preprocessor->preprocess( $blocks, array( 'contentSize' => '100px' ), $this->styles )[0]['innerBlocks'];
		$this->assertArrayNotHasKey( 'column-width', $columns[0]['email_attrs'] );
		$this->assertArrayNotHasKey( 'column-width', $columns[1]['email_attrs'] );
	}

	/**
	 * Test blocks in a column are sized to the space left next to the column gap
	 *
	 * @dataProvider column_gap_provider
	 *
	 * @param string $side Side the gap padding is on: left, or right in RTL.
	 * @param string $gap Gap value saved on the columns block.
	 */
	public function testItSubtractsTheColumnGapFromInnerBlocks( string $side, string $gap ): void {
		$blocks                                     = $this->get_columns_blocks( array( null, null ) );
		$blocks[0]['innerBlocks'][1]['email_attrs'] = array( "padding-$side" => $gap );

		$styles                    = $this->styles;
		$styles['__variables_map'] = array( '--wp--preset--spacing--30' => '30px' );

		$columns = $this->preprocessor->preprocess( $blocks, array( 'contentSize' => '600px' ), $styles )[0]['innerBlocks'];

		$this->assertSame( '300px', $columns[0]['innerBlocks'][0]['email_attrs']['width'] );
		$this->assertSame( '300px', $columns[1]['email_attrs']['width'], 'The gap is inside the column, so the column keeps its width.' );
		$this->assertSame( '270px', $columns[1]['innerBlocks'][0]['email_attrs']['width'] );
	}

	/**
	 * Column gaps that all come to 30px in a 600px row.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function column_gap_provider(): array {
		return array(
			'pixels'     => array( 'left', '30px' ),
			'preset'     => array( 'left', 'var:preset|spacing|30' ),
			'percentage' => array( 'left', '5%' ),
			'RTL'        => array( 'right', '30px' ),
		);
	}

	/**
	 * Test a negative column gap doesn't make inner blocks wider than their column
	 *
	 * @testWith ["left"]
	 *           ["right"]
	 *
	 * @param string $side Side the gap padding is on: left, or right in RTL.
	 */
	public function testItIgnoresNegativeColumnGaps( string $side ): void {
		$blocks                                     = $this->get_columns_blocks( array( null, null ) );
		$blocks[0]['innerBlocks'][1]['email_attrs'] = array( "padding-$side" => '-30px' );

		$columns = $this->preprocessor->preprocess( $blocks, array( 'contentSize' => '600px' ), $this->styles )[0]['innerBlocks'];

		$this->assertSame( '300px', $columns[1]['email_attrs']['width'] );
		$this->assertSame( '300px', $columns[1]['innerBlocks'][0]['email_attrs']['width'] );
	}

	/**
	 * Test the column gap doesn't make inner blocks wider when the gap and the column's padding use up its width
	 */
	public function testItDoesNotWidenInnerBlocksWhenGapAndPaddingFillTheColumn(): void {
		$blocks = $this->get_columns_blocks( array( '100px', '100px' ) );
		foreach ( array( 0, 1 ) as $index ) {
			$blocks[0]['innerBlocks'][ $index ]['attrs']['style']['spacing']['padding'] = array(
				'left'  => '40px',
				'right' => '40px',
			);
		}
		$blocks[0]['innerBlocks'][1]['email_attrs'] = array( 'padding-left' => '30px' );

		$columns = $this->preprocessor->preprocess( $blocks, array( 'contentSize' => '600px' ), $this->styles )[0]['innerBlocks'];

		$this->assertSame( '20px', $columns[0]['innerBlocks'][0]['email_attrs']['width'] );
		$this->assertSame( '20px', $columns[1]['innerBlocks'][0]['email_attrs']['width'] );
	}

	/**
	 * Build a columns block with one paragraph per column.
	 *
	 * @param array<string|null> $widths Saved width per column; null leaves the width unset.
	 * @return array
	 */
	private function get_columns_blocks( array $widths ): array {
		$columns = array();
		foreach ( $widths as $width ) {
			$columns[] = array(
				'blockName'   => 'core/column',
				'attrs'       => null === $width ? array() : array( 'width' => $width ),
				'innerBlocks' => array(
					array(
						'blockName'   => 'core/paragraph',
						'attrs'       => array(),
						'innerBlocks' => array(),
					),
				),
			);
		}
		return array(
			array(
				'blockName'   => 'core/columns',
				'attrs'       => array(),
				'innerBlocks' => $columns,
			),
		);
	}
}
