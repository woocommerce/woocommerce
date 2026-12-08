<?php
/**
 * This file is part of the WooCommerce Email Editor package
 *
 * @package Automattic\WooCommerce\EmailEditor
 */

declare(strict_types = 1);
namespace Automattic\WooCommerce\EmailEditor\Integrations\Core\Renderer\Blocks;

use Automattic\WooCommerce\EmailEditor\Engine\Email_Editor;
use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Rendering_Context;
use Automattic\WooCommerce\EmailEditor\Engine\Theme_Controller;

/**
 * Integration test for Column class
 */
class Column_Test extends \Email_Editor_Integration_Test_Case {
	/**
	 * Column renderer instance
	 *
	 * @var Column
	 */
	private $column_renderer;
	/**
	 * Parsed column block
	 *
	 * @var array
	 */
	private $parsed_column = array(
		'blockName'    => 'core/column',
		'email_attrs'  => array(
			'width' => '300px',
		),
		'attrs'        => array(),
		'innerBlocks'  => array(
			0 => array(
				'blockName'    => 'core/paragraph',
				'attrs'        => array(),
				'innerBlocks'  => array(),
				'innerHTML'    => '<p>Column content</p>',
				'innerContent' => array(
					0 => '<p>Column content</p>',
				),
			),
		),
		'innerHTML'    => '<div class="wp-block-column"></div>',
		'innerContent' => array(
			0 => '<div class="wp-block-column">',
			1 => null,
			2 => '</div>',
		),
	);
	/**
	 * Instance of Rendering_Context class
	 *
	 * @var Rendering_Context
	 */
	private $rendering_context;

	/**
	 * Set up before each test
	 */
	public function setUp(): void {
		parent::setUp();
		$this->di_container->get( Email_Editor::class )->initialize();
		$this->column_renderer   = new Column();
		$theme_controller        = $this->di_container->get( Theme_Controller::class );
		$this->rendering_context = new Rendering_Context( $theme_controller->get_theme() );
	}

	/**
	 * Test it renders column content
	 */
	public function testItRendersColumnContent(): void {
		$rendered = $this->column_renderer->render( '<p>Column content</p>', $this->parsed_column, $this->rendering_context );
		$this->checkValidHTML( $rendered );
		$this->assertStringContainsString( 'Column content', $rendered );
	}

	/**
	 * Test it contains columns styles
	 */
	public function testItContainsColumnsStyles(): void {
		$parsed_column          = $this->parsed_column;
		$parsed_column['attrs'] = array(
			'style' => array(
				'border'  => array(
					'bottom' => array(
						'color' => '#111111',
						'width' => '1px',
					),
					'left'   => array(
						'color' => '#222222',
						'width' => '2px',
						'style' => 'dashed',
					),
					'right'  => array(
						'color' => '#333333',
						'width' => '3px',
					),
					'top'    => array(
						'color' => '#444444',
						'width' => '4px',
					),
					'radius' => array(
						'bottomLeft'  => '5px',
						'bottomRight' => '10px',
						'topLeft'     => '15px',
						'topRight'    => '20px',
					),
				),
				'color'   => array(
					'background' => '#abcdef',
				),
				'spacing' => array(
					'padding' => array(
						'bottom' => '5px',
						'left'   => '15px',
						'right'  => '20px',
						'top'    => '10px',
					),
				),
			),
		);
		$rendered               = $this->column_renderer->render( '', $parsed_column, $this->rendering_context );
		$this->checkValidHTML( $rendered );
		$this->assertStringContainsString( 'background-color:#abcdef;', $rendered );
		$this->assertStringContainsString( 'border-bottom-left-radius:5px;', $rendered );
		$this->assertStringContainsString( 'border-bottom-right-radius:10px;', $rendered );
		$this->assertStringContainsString( 'border-top-left-radius:15px;', $rendered );
		$this->assertStringContainsString( 'border-top-right-radius:20px;', $rendered );
		$this->assertStringContainsString( 'border-top-color:#444444;', $rendered );
		$this->assertStringContainsString( 'border-top-width:4px;', $rendered );
		$this->assertStringContainsString( 'border-right-color:#333333;', $rendered );
		$this->assertStringContainsString( 'border-right-width:3px;', $rendered );
		$this->assertStringContainsString( 'border-bottom-color:#111111;', $rendered );
		$this->assertStringContainsString( 'border-bottom-width:1px;', $rendered );
		$this->assertStringContainsString( 'border-left-color:#222222;', $rendered );
		$this->assertStringContainsString( 'border-left-width:2px;', $rendered );
		$this->assertStringContainsString( 'border-left-style:dashed;', $rendered );
		$this->assertStringContainsString( 'padding-bottom:5px;', $rendered );
		$this->assertStringContainsString( 'padding-left:15px;', $rendered );
		$this->assertStringContainsString( 'padding-right:20px;', $rendered );
		$this->assertStringContainsString( 'padding-top:10px;', $rendered );
		$this->assertStringContainsString( 'vertical-align:top;', $rendered ); // Check for the default value of vertical alignment.
	}

	/**
	 * Test it contains expected vertical alignment
	 */
	public function testItContainsExpectedVerticalAlignment(): void {
		$parsed_column                               = $this->parsed_column;
		$parsed_column['attrs']['verticalAlignment'] = 'bottom';
		$rendered                                    = $this->column_renderer->render( '', $parsed_column, $this->rendering_context );
		$this->checkValidHTML( $rendered );
		$this->assertStringContainsString( 'vertical-align:bottom;', $rendered );
	}

	/**
	 * Test it sets custom color and background
	 */
	public function testItSetsCustomColorAndBackground(): void {
		$parsed_column                                    = $this->parsed_column;
		$parsed_column['attrs']['style']['color']['text'] = '#123456';
		$parsed_column['attrs']['style']['color']['background'] = '#654321';
		$rendered = $this->column_renderer->render( '', $parsed_column, $this->rendering_context );
		$this->checkValidHTML( $rendered );
		$this->assertStringContainsString( 'color:#123456;', $rendered );
		$this->assertStringContainsString( 'background-color:#654321;', $rendered );
	}

	/**
	 * Test it preserves classes set by editor
	 */
	public function testItPreservesClassesSetByEditor(): void {
		$parsed_column = $this->parsed_column;
		$content       = '<div class="wp-block-column editor-class-1 another-class"></div>';
		$parsed_column['attrs']['style']['color']['background'] = '#654321';
		$rendered = $this->column_renderer->render( $content, $parsed_column, $this->rendering_context );
		$this->checkValidHTML( $rendered );
		$this->assertStringContainsString( 'wp-block-column editor-class-1 another-class', $rendered );
	}

	/**
	 * Test it preserves percentage width attributes.
	 */
	public function testItPreservesPercentageWidthAttributes(): void {
		$parsed_column                   = $this->parsed_column;
		$parsed_column['attrs']['width'] = '33.33%';
		$rendered                        = $this->column_renderer->render( '<p>Column content</p>', $parsed_column, $this->rendering_context );
		$this->checkValidHTML( $rendered );
		$this->assertStringContainsString( 'width="33.33%"', $rendered );
	}

	/**
	 * Test it uses numeric width attributes for pixel widths.
	 */
	public function testItUsesNumericWidthAttributesForPixelWidths(): void {
		$parsed_column                   = $this->parsed_column;
		$parsed_column['attrs']['width'] = '220px';
		$rendered                        = $this->column_renderer->render( '<p>Column content</p>', $parsed_column, $this->rendering_context );
		$this->checkValidHTML( $rendered );
		$this->assertStringContainsString( 'width="220"', $rendered );
		$this->assertStringNotContainsString( 'width="220px"', $rendered );
	}

	/**
	 * Test it uses the shrunk width set by Blocks_Width_Preprocessor instead of the saved width.
	 */
	public function testItUsesShrunkColumnWidthFromEmailAttrs(): void {
		$parsed_column                                = $this->parsed_column;
		$parsed_column['attrs']['width']              = '100%';
		$parsed_column['email_attrs']['column-width'] = '290px';
		$rendered                                     = $this->column_renderer->render( '<p>Column content</p>', $parsed_column, $this->rendering_context );
		$this->checkValidHTML( $rendered );
		$this->assertStringContainsString( 'width="290"', $rendered );
		$this->assertStringNotContainsString( 'width="100%"', $this->get_column_cell_tag( $rendered ) );
	}

	/**
	 * Return the opening tag of the column's outer cell.
	 *
	 * @param string $rendered Rendered column.
	 * @return string
	 */
	private function get_column_cell_tag( string $rendered ): string {
		preg_match( '/<td[^>]*wp-block-column[^>]*>/', $rendered, $matches );
		$this->assertNotEmpty( $matches, 'Column cell not found.' );
		return $matches[0];
	}

	/**
	 * Test it applies padding-left from email_attrs (set by Spacing_Preprocessor for columns blockGap)
	 */
	public function testItAppliesPaddingLeftFromEmailAttrs(): void {
		$parsed_column                                = $this->parsed_column;
		$parsed_column['email_attrs']['padding-left'] = '30px';
		$rendered                                     = $this->column_renderer->render( '<p>Column content</p>', $parsed_column, $this->rendering_context );
		$this->checkValidHTML( $rendered );
		$this->assertStringContainsString( 'padding-left:30px', $rendered );
	}

	/**
	 * Test it applies padding-left with preset variable from email_attrs (set by Spacing_Preprocessor for columns blockGap)
	 * Verifies that wp_style_engine_get_styles transforms var:preset|spacing|30 to CSS variable format
	 */
	public function testItAppliesPaddingLeftWithPresetVariableFromEmailAttrs(): void {
		$parsed_column                                = $this->parsed_column;
		$parsed_column['email_attrs']['padding-left'] = 'var:preset|spacing|30';
		$rendered                                     = $this->column_renderer->render( '<p>Column content</p>', $parsed_column, $this->rendering_context );
		$this->checkValidHTML( $rendered );
		// wp_style_engine_get_styles transforms var:preset|spacing|30 to var(--wp--preset--spacing--30).
		$this->assertStringContainsString( 'var(--wp--preset--spacing--30)', $rendered );
	}

	/**
	 * Renders a column with a background image and an optional size.
	 *
	 * @param string|null $size Background size saved on the block, or null for none.
	 * @return string
	 */
	private function render_column_with_background_image( ?string $size ): string {
		$parsed_column = $this->parsed_column;
		$background    = array( 'backgroundImage' => array( 'url' => 'https://example.com/image.jpg' ) );
		if ( null !== $size ) {
			$background['backgroundSize'] = $size;
		}
		$parsed_column['attrs']['style']['background'] = $background;
		return $this->column_renderer->render( '<p>Column content</p>', $parsed_column, $this->rendering_context );
	}

	/**
	 * Test it defaults the background size to cover when an image has no size
	 */
	public function testItDefaultsBackgroundSizeToCoverWhenImageHasNoSize(): void {
		$rendered = $this->render_column_with_background_image( null );
		$this->assertStringContainsString( 'background-size:cover', $rendered );
	}

	/**
	 * Test it keeps the saved background size
	 */
	public function testItKeepsSavedBackgroundSize(): void {
		$rendered = $this->render_column_with_background_image( 'contain' );
		$this->assertStringContainsString( 'background-size:contain', $rendered );
		$this->assertStringNotContainsString( 'background-size:cover', $rendered );
	}

	/**
	 * Test it does not add a background size without a background image
	 */
	public function testItDoesNotAddBackgroundSizeWithoutImage(): void {
		$rendered = $this->column_renderer->render( '<p>Column content</p>', $this->parsed_column, $this->rendering_context );
		$this->assertStringNotContainsString( 'background-size', $rendered );
	}
}
