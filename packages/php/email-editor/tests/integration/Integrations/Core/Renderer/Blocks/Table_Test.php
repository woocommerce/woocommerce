<?php
/**
 * This file is part of the WooCommerce Email Editor package
 *
 * @package Automattic\WooCommerce\EmailEditor
 */

declare( strict_types = 1 );
namespace Automattic\WooCommerce\EmailEditor\Integrations\Core\Renderer\Blocks;

use Automattic\WooCommerce\EmailEditor\Engine\Email_Editor;
use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Content_Renderer;
use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Rendering_Context;
use Automattic\WooCommerce\EmailEditor\Engine\Theme_Controller;
use Automattic\WooCommerce\EmailEditor\Integrations\Core\Initializer;

/**
 * Integration test for Table class
 */
class Table_Test extends \Email_Editor_Integration_Test_Case {
	/**
	 * Text too long for a short column, so its column takes the width the short ones leave.
	 */
	private const LONG_TEXT = 'Set the order type to market, then check the amount before you confirm the trade.';

	/**
	 * A word no email client can break on whitespace, which is what widens the email.
	 */
	private const UNBREAKABLE_WORD = 'EACMP_BREAKING_UNRECOVERABLE_INVARIANT_WITH_A_NAME_FAR_WIDER_THAN_THE_EMAIL';

	/**
	 * Table renderer instance
	 *
	 * @var Table
	 */
	private $table_renderer;

	/**
	 * Content of the table block
	 *
	 * @var string
	 */
	private $table_content = '
    <figure class="wp-block-table">
        <table>
            <thead>
                <tr>
                    <th>Header 1</th>
                    <th>Header 2</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <td>Cell 1</td>
                    <td>Cell 2</td>
                </tr>
                <tr>
                    <td>Cell 3</td>
                    <td>Cell 4</td>
                </tr>
            </tbody>
        </table>
    </figure>
  ';

	/**
	 * Simple table content without figure wrapper
	 *
	 * @var string
	 */
	private $simple_table_content = '
    <table>
        <thead>
            <tr>
                <th>Header 1</th>
                <th>Header 2</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td>Cell 1</td>
                <td>Cell 2</td>
            </tr>
        </tbody>
    </table>
  ';

	/**
	 * Parse table block configuration
	 *
	 * @var array
	 */
	private $parsed_table = array(
		'blockName'    => 'core/table',
		'attrs'        => array(
			'textAlign' => 'left',
			'style'     => array(),
		),
		'email_attrs'  => array(
			'width' => '640px',
			'color' => '#000000',
		),
		'innerBlocks'  => array(),
		'innerHTML'    => '',
		'innerContent' => array(),
	);

	/**
	 * Instance of Rendering_Context class
	 *
	 * @var Rendering_Context
	 */
	private $rendering_context;

	/**
	 * Block type that was given an email render callback, so tearDown can restore it.
	 *
	 * @var \WP_Block_Type|null
	 */
	private $wired_block_type = null;

	/**
	 * The email render callback core/table had before the test set one.
	 *
	 * @var mixed
	 */
	private $previous_email_callback = null;

	/**
	 * Set up before each test
	 */
	public function setUp(): void {
		parent::setUp();
		$this->di_container->get( Email_Editor::class )->initialize();
		$this->table_renderer    = new Table();
		$theme_controller        = $this->di_container->get( Theme_Controller::class );
		$this->rendering_context = new Rendering_Context( $theme_controller->get_theme() );
	}

	/**
	 * Clean up after each test.
	 */
	public function tearDown(): void {
		if ( $this->wired_block_type ) {
			$this->wired_block_type->__set( 'render_email_callback', $this->previous_email_callback );
			$this->wired_block_type = null;
		}
		parent::tearDown();
	}

	/**
	 * Test it renders table content
	 */
	public function testItRendersTableContent(): void {
		$parsed_table              = $this->parsed_table;
		$parsed_table['innerHTML'] = $this->table_content;

		$rendered = $this->table_renderer->render( $this->table_content, $parsed_table, $this->rendering_context );
		$this->assertStringContainsString( 'Header 1', $rendered );
		$this->assertStringContainsString( 'Header 2', $rendered );
		$this->assertStringContainsString( 'Cell 1', $rendered );
		$this->assertStringContainsString( 'Cell 2', $rendered );
		$this->assertStringContainsString( 'Cell 3', $rendered );
		$this->assertStringContainsString( 'Cell 4', $rendered );
	}

	/**
	 * Test a border color slug the palette defines is rendered.
	 */
	public function testItRendersResolvableBorderColorSlug(): void {
		$parsed_table                             = $this->parsed_table;
		$parsed_table['innerHTML']                = $this->simple_table_content;
		$parsed_table['attrs']['borderColor']     = 'vivid-purple';
		$parsed_table['attrs']['style']['border'] = array( 'width' => '2px' );

		$rendered = $this->table_renderer->render( $this->simple_table_content, $parsed_table, $this->rendering_context );
		$this->assertStringContainsString( 'solid #9b51e0', $rendered );
	}

	/**
	 * Test a border color slug the palette cannot resolve falls back to the table's own color.
	 *
	 * Two things are pinned. The slug must not reach the markup: sanitize_color() accepts a bare
	 * identifier through its permissive named-color branch. And the border must not be black:
	 * sanitize_color() turns the empty string the slug resolves to into `#000000`, which is why
	 * get_custom_border_color() reports no color rather than sanitizing.
	 */
	public function testItFallsBackToTableColorForUnresolvableBorderColorSlug(): void {
		$parsed_table                             = $this->parsed_table;
		$parsed_table['innerHTML']                = $this->simple_table_content;
		$parsed_table['email_attrs']['color']     = '#abcdef';
		$parsed_table['attrs']['borderColor']     = 'theme-4';
		$parsed_table['attrs']['style']['border'] = array( 'width' => '2px' );

		$rendered = $this->table_renderer->render( $this->simple_table_content, $parsed_table, $this->rendering_context );
		$this->assertStringContainsString( 'solid #abcdef', $rendered );
		$this->assertStringNotContainsString( 'theme-4', $rendered );
		$this->assertStringNotContainsString( 'solid #000000', $rendered );
	}

	/**
	 * Test it uses RTL default wrapper and cell alignment when alignment is absent.
	 */
	public function testItRendersTableWithRtlDefaultAlignment(): void {
		$theme_controller = $this->di_container->get( Theme_Controller::class );
		$rtl_context      = new Rendering_Context( $theme_controller->get_theme(), array( 'is_rtl' => true ) );
		$parsed_table     = $this->parsed_table;
		unset( $parsed_table['attrs']['textAlign'] );
		$parsed_table['innerHTML'] = $this->table_content;

		$rendered = $this->table_renderer->render( $this->table_content, $parsed_table, $rtl_context );

		$this->assertStringContainsString( 'text-align:right;', $rendered );
		$this->assertStringContainsString( 'align="right"', $rendered );
	}

	/**
	 * Test it preserves explicit table cell alignment in RTL.
	 */
	public function testItPreservesExplicitCellAlignmentInRtl(): void {
		$theme_controller = $this->di_container->get( Theme_Controller::class );
		$rtl_context      = new Rendering_Context( $theme_controller->get_theme(), array( 'is_rtl' => true ) );
		$parsed_table     = $this->parsed_table;
		unset( $parsed_table['attrs']['textAlign'] );
		$content                   = '<table><tbody><tr><td data-align="left">Cell</td><td class="has-text-align-center">Cell 2</td></tr></tbody></table>';
		$parsed_table['innerHTML'] = $content;

		$rendered = $this->table_renderer->render( $content, $parsed_table, $rtl_context );

		$this->assertStringContainsString( 'text-align: left', $rendered );
		$this->assertStringContainsString( 'text-align: center', $rendered );
	}

	/**
	 * Test it extracts table from figure wrapper
	 */
	public function testItExtractsTableFromFigureWrapper(): void {
		$parsed_table              = $this->parsed_table;
		$parsed_table['innerHTML'] = $this->table_content;

		$rendered = $this->table_renderer->render( $this->table_content, $parsed_table, $this->rendering_context );
		$this->assertStringNotContainsString( '<figure', $rendered );
		$this->assertStringNotContainsString( '</figure>', $rendered );
		$this->assertStringContainsString( '<table', $rendered );
		$this->assertStringContainsString( '</table>', $rendered );
	}

	/**
	 * Test it renders table without figure wrapper
	 */
	public function testItRendersTableWithoutFigureWrapper(): void {
		$parsed_table              = $this->parsed_table;
		$parsed_table['innerHTML'] = $this->simple_table_content;

		$rendered = $this->table_renderer->render( $this->simple_table_content, $parsed_table, $this->rendering_context );
		$this->assertStringContainsString( 'Header 1', $rendered );
		$this->assertStringContainsString( 'Cell 1', $rendered );
		$this->assertStringContainsString( '<table', $rendered );
		$this->assertStringContainsString( '</table>', $rendered );
	}

	/**
	 * Test it renders email-compatible table attributes
	 */
	public function testItRendersEmailCompatibleTableAttributes(): void {
		$parsed_table              = $this->parsed_table;
		$parsed_table['innerHTML'] = $this->simple_table_content;

		$rendered = $this->table_renderer->render( $this->simple_table_content, $parsed_table, $this->rendering_context );
		$this->assertStringContainsString( 'border="1"', $rendered );
		$this->assertStringContainsString( 'cellpadding="8"', $rendered );
		$this->assertStringContainsString( 'cellspacing="0"', $rendered );
		$this->assertStringContainsString( 'role="presentation"', $rendered );
		$this->assertStringContainsString( 'width="100%"', $rendered );
		$this->assertStringContainsString( 'border-collapse: collapse', $rendered );
	}

	/**
	 * Test it renders email-compatible cell attributes
	 */
	public function testItRendersEmailCompatibleCellAttributes(): void {
		$parsed_table              = $this->parsed_table;
		$parsed_table['innerHTML'] = $this->simple_table_content;

		$rendered = $this->table_renderer->render( $this->simple_table_content, $parsed_table, $this->rendering_context );
		$this->assertStringContainsString( 'valign="top"', $rendered );
		$this->assertStringContainsString( 'vertical-align: top', $rendered );
		$this->assertStringContainsString( 'border: 1px solid', $rendered );
		$this->assertStringContainsString( 'padding: 8px', $rendered );
	}

	/**
	 * Test it preserves figcaption content as table caption
	 */
	public function testItPreservesFigcaptionAsCaption(): void {
		$table_with_caption = '
		<figure class="wp-block-table">
			<table>
				<thead>
					<tr>
						<th>Header 1</th>
						<th>Header 2</th>
					</tr>
				</thead>
				<tbody>
					<tr>
						<td>Cell 1</td>
						<td>Cell 2</td>
					</tr>
				</tbody>
			</table>
			<figcaption>Table caption text</figcaption>
		</figure>
		';

		$parsed_table              = $this->parsed_table;
		$parsed_table['innerHTML'] = $table_with_caption;

		$rendered = $this->table_renderer->render( $table_with_caption, $parsed_table, $this->rendering_context );

		// Check that the caption content is preserved with proper styling outside the table.
		$this->assertStringContainsString( '<div class="wp-element-caption" style="text-align: center; margin-top: 8px;', $rendered );
		$this->assertStringContainsString( '>Table caption text</div>', $rendered );
		// Check that the caption is not inside the table element.
		$this->assertStringNotContainsString( '<caption', $rendered );
	}

	/**
	 * Test it renders tables with rich content (links, paragraphs, etc.)
	 */
	public function testItRendersTablesWithRichContent(): void {
		$table_with_rich_content = '
		<figure class="wp-block-table">
			<table>
				<thead>
					<tr>
						<th>Header with <strong>bold</strong></th>
						<th>Header with <em>italic</em></th>
					</tr>
				</thead>
				<tbody>
					<tr>
						<td>Cell with <a href="https://example.com">link</a></td>
						<td>Cell with <span style="color: red;">styled text</span></td>
					</tr>
					<tr>
						<td>Cell with <p>paragraph</p></td>
						<td>Cell with <code>code</code></td>
					</tr>
				</tbody>
			</table>
		</figure>
		';

		$parsed_table              = $this->parsed_table;
		$parsed_table['innerHTML'] = $table_with_rich_content;

		$rendered = $this->table_renderer->render( $table_with_rich_content, $parsed_table, $this->rendering_context );

		// Check that rich content is preserved.
		$this->assertStringContainsString( '<strong>bold</strong>', $rendered );
		$this->assertStringContainsString( '<em>italic</em>', $rendered );
		$this->assertStringContainsString( '<a href="https://example.com">link</a>', $rendered );
		$this->assertStringContainsString( '<span style="color: red;">styled text</span>', $rendered );
		$this->assertStringContainsString( '<p>paragraph</p>', $rendered );
		$this->assertStringContainsString( '<code>code</code>', $rendered );
	}

	/**
	 * Test it renders striped tables with background styling and header/footer borders
	 */
	public function testItRendersStripedTablesWithBackgroundStyling(): void {
		$striped_table_content = '
		<!-- wp:table {"className":"is-style-stripes","backgroundColor":"light-green-cyan"} -->
		<figure class="wp-block-table is-style-stripes">
			<table class="has-light-green-cyan-background-color has-background has-fixed-layout">
				<thead>
					<tr>
						<th>Header</th>
						<th>Number</th>
						<th>Col 3</th>
					</tr>
				</thead>
				<tbody>
					<tr>
						<td>Test</td>
						<td>One</td>
						<td>Photo</td>
					</tr>
					<tr>
						<td>Test</td>
						<td>Two</td>
						<td>Test</td>
					</tr>
					<tr>
						<td>Test</td>
						<td>Three</td>
						<td>This</td>
					</tr>
				</tbody>
				<tfoot>
					<tr>
						<td>Footer</td>
						<td></td>
						<td></td>
					</tr>
				</tfoot>
			</table>
			<figcaption class="wp-element-caption">Table caption.</figcaption>
		</figure>
		<!-- /wp:table -->
		';

		$parsed_table              = $this->parsed_table;
		$parsed_table['innerHTML'] = $striped_table_content;
		$parsed_table['attrs']     = array(
			'className'       => 'is-style-stripes',
			'backgroundColor' => 'light-green-cyan',
		);

		$rendered = $this->table_renderer->render( $striped_table_content, $parsed_table, $this->rendering_context );

		// Check that striped rows have background color.
		$this->assertStringContainsString( 'background-color: #f8f9fa', $rendered );
		// Check that caption is preserved outside the table.
		$this->assertStringContainsString( 'Table caption.', $rendered );
		// Check that the table has a border.
		$this->assertStringContainsString( 'border: 1px solid', $rendered );
		// Check that header has thicker bottom border (when no custom border is set).
		$this->assertStringContainsString( 'border-bottom: 3px solid', $rendered );
		// Check that footer has thicker top border (when no custom border is set).
		$this->assertStringContainsString( 'border-top: 3px solid', $rendered );
	}

	/**
	 * Test it renders text alignment
	 */
	public function testItRendersTextAlignment(): void {
		$parsed_table                       = $this->parsed_table;
		$parsed_table['innerHTML']          = $this->simple_table_content;
		$parsed_table['attrs']['textAlign'] = 'center';

		$rendered = $this->table_renderer->render( $this->simple_table_content, $parsed_table, $this->rendering_context );
		$this->assertStringContainsString( 'text-align:center;', $rendered );
		$this->assertStringContainsString( 'align="center"', $rendered );
	}

	/**
	 * Test it renders custom colors
	 */
	public function testItRendersCustomColors(): void {
		$parsed_table              = $this->parsed_table;
		$parsed_table['innerHTML'] = $this->simple_table_content;
		$parsed_table['attrs']['style']['color']['background'] = '#ff0000';
		$parsed_table['attrs']['style']['color']['text']       = '#00ff00';

		$rendered = $this->table_renderer->render( $this->simple_table_content, $parsed_table, $this->rendering_context );
		$this->assertStringContainsString( 'background-color:#ff0000', $rendered );
		$this->assertStringContainsString( 'color:#00ff00;', $rendered );
	}

	/**
	 * Test it uses inherited color from email_attrs when no color is specified
	 */
	public function testItUsesInheritedColorFromEmailAttrs(): void {
		$parsed_table              = $this->parsed_table;
		$parsed_table['innerHTML'] = $this->simple_table_content;

		unset( $parsed_table['attrs']['style']['color'] );

		$parsed_table['email_attrs'] = array(
			'color' => '#ff0000',
		);

		$rendered = $this->table_renderer->render( $this->simple_table_content, $parsed_table, $this->rendering_context );
		$this->assertStringContainsString( 'color:#ff0000;', $rendered );
	}



	/**
	 * Test it renders table with custom styles
	 */
	public function testItRendersTableWithCustomStyles(): void {
		$parsed_table              = $this->parsed_table;
		$parsed_table['innerHTML'] = $this->simple_table_content;
		$parsed_table['attrs']['style']['spacing']['padding']['top']    = '20px';
		$parsed_table['attrs']['style']['spacing']['padding']['bottom'] = '20px';
		$parsed_table['attrs']['style']['typography']['fontSize']       = '18px';

		$rendered = $this->table_renderer->render( $this->simple_table_content, $parsed_table, $this->rendering_context );
		$this->assertStringContainsString( 'padding-top:20px;', $rendered );
		$this->assertStringContainsString( 'padding-bottom:20px;', $rendered );
		$this->assertStringContainsString( 'font-size:18px;', $rendered );
	}

	/**
	 * Test it renders table with border styles
	 */
	public function testItRendersTableWithBorderStyles(): void {
		$parsed_table                                      = $this->parsed_table;
		$parsed_table['innerHTML']                         = $this->simple_table_content;
		$parsed_table['attrs']['style']['border']['width'] = '2px';
		$parsed_table['attrs']['style']['border']['color'] = '#333333';

		$rendered = $this->table_renderer->render( $this->simple_table_content, $parsed_table, $this->rendering_context );
		// Check that the table has the custom border (color may be processed by Styles_Helper).
		$this->assertStringContainsString( 'border: 2px solid', $rendered );
		// Check that individual cells have padding and consistent borders.
		$this->assertStringContainsString( 'padding: 8px', $rendered );
		// Check that header/footer borders are NOT applied when custom border is set.
		$this->assertStringNotContainsString( 'border-bottom: 3px solid', $rendered );
		$this->assertStringNotContainsString( 'border-top: 3px solid', $rendered );
	}

	/**
	 * Test it removes background classes from table
	 */
	public function testItRemovesBackgroundClassesFromTable(): void {
		$table_content_with_background = '<figure class="wp-block-table"><table class="has-background has-blue-background-color">' .
			'<thead><tr><th>Header</th></tr></thead>' .
			'<tbody><tr><td>Cell</td></tr></tbody>' .
			'</table></figure>';

		$parsed_table              = $this->parsed_table;
		$parsed_table['innerHTML'] = $table_content_with_background;

		$rendered = $this->table_renderer->render( $table_content_with_background, $parsed_table, $this->rendering_context );
		$this->assertStringNotContainsString( 'has-background', $rendered );
		$this->assertStringContainsString( 'has-blue-background-color', $rendered );
	}

	/**
	 * Test it removes border classes from table
	 */
	public function testItRemovesBorderClassesFromTable(): void {
		$table_content_with_border = '<figure class="wp-block-table"><table class="has-border has-top-border">' .
			'<thead><tr><th>Header</th></tr></thead>' .
			'<tbody><tr><td>Cell</td></tr></tbody>' .
			'</table></figure>';

		$parsed_table              = $this->parsed_table;
		$parsed_table['innerHTML'] = $table_content_with_border;

		$rendered = $this->table_renderer->render( $table_content_with_border, $parsed_table, $this->rendering_context );
		$this->assertStringNotContainsString( 'has-border', $rendered );
		$this->assertStringNotContainsString( 'has-top-border', $rendered );
	}

	/**
	 * Test it renders table wrapper with proper structure
	 */
	public function testItRendersTableWrapperWithProperStructure(): void {
		$parsed_table              = $this->parsed_table;
		$parsed_table['innerHTML'] = $this->simple_table_content;

		$rendered = $this->table_renderer->render( $this->simple_table_content, $parsed_table, $this->rendering_context );
		$this->assertStringContainsString( 'email-table-block', $rendered );
		$this->assertStringContainsString( 'border-collapse: separate', $rendered );
		$this->assertMatchesRegularExpression( '/min-width:\s*100%/i', $rendered );
	}

	/**
	 * Test it renders table with border color attribute
	 */
	public function testItRendersTableWithBorderColorAttribute(): void {
		$parsed_table                         = $this->parsed_table;
		$parsed_table['innerHTML']            = $this->simple_table_content;
		$parsed_table['attrs']['borderColor'] = 'vivid-purple';

		$rendered = $this->table_renderer->render( $this->simple_table_content, $parsed_table, $this->rendering_context );
		// The border color should be translated from the slug to an actual color value.
		// Since we don't have the actual color translation in tests, we check for the border structure.
		$this->assertStringContainsString( 'border: 1px solid', $rendered );
		// Check that individual cells have padding but no borders.
		$this->assertStringContainsString( 'padding: 8px', $rendered );
	}

	/**
	 * Test it renders table with custom border width and color
	 */
	public function testItRendersTableWithCustomBorderWidthAndColor(): void {
		$parsed_table                                      = $this->parsed_table;
		$parsed_table['innerHTML']                         = $this->simple_table_content;
		$parsed_table['attrs']['borderColor']              = 'vivid-purple';
		$parsed_table['attrs']['style']['border']['width'] = '22px';

		$rendered = $this->table_renderer->render( $this->simple_table_content, $parsed_table, $this->rendering_context );
		// Check that the custom border width is applied to the table.
		$this->assertStringContainsString( 'border: 22px solid', $rendered );
		// Check that individual cells have padding and consistent borders.
		$this->assertStringContainsString( 'padding: 8px', $rendered );
		// Check that header/footer borders are NOT applied when custom border is set.
		$this->assertStringNotContainsString( 'border-bottom: 3px solid', $rendered );
		$this->assertStringNotContainsString( 'border-top: 3px solid', $rendered );
	}

	/**
	 * Test it keeps caption outside table borders
	 */
	public function testItKeepsCaptionOutsideTableBorders(): void {
		$table_with_caption = '
		<figure class="wp-block-table">
			<table>
				<thead>
					<tr>
						<th>Header 1</th>
						<th>Header 2</th>
					</tr>
				</thead>
				<tbody>
					<tr>
						<td>Cell 1</td>
						<td>Cell 2</td>
					</tr>
				</tbody>
			</table>
			<figcaption>Table caption text</figcaption>
		</figure>
		';

		$parsed_table              = $this->parsed_table;
		$parsed_table['innerHTML'] = $table_with_caption;

		$rendered = $this->table_renderer->render( $table_with_caption, $parsed_table, $this->rendering_context );

		// Check that the caption appears outside the table as a div.
		$this->assertStringContainsString( '<div class="wp-element-caption" style="text-align: center; margin-top: 8px;', $rendered );
		$this->assertStringContainsString( '>Table caption text</div>', $rendered );
		// Check that the caption is not inside the table element.
		$this->assertStringNotContainsString( '<caption', $rendered );
	}

	/**
	 * Test it applies per-cell text alignment
	 */
	public function testItAppliesPerCellTextAlignment(): void {
		$table_with_alignment = '
		<figure class="wp-block-table">
			<table>
				<thead>
					<tr>
						<th class="has-text-align-center" data-align="center">Centered Header</th>
						<th class="has-text-align-left" data-align="left">Left Header</th>
						<th class="has-text-align-right" data-align="right">Right Header</th>
					</tr>
				</thead>
				<tbody>
					<tr>
						<td class="has-text-align-center" data-align="center">Centered Cell</td>
						<td class="has-text-align-left" data-align="left">Left Cell</td>
						<td class="has-text-align-right" data-align="right">Right Cell</td>
					</tr>
				</tbody>
			</table>
		</figure>
		';

		$parsed_table              = $this->parsed_table;
		$parsed_table['innerHTML'] = $table_with_alignment;

		$rendered = $this->table_renderer->render( $table_with_alignment, $parsed_table, $this->rendering_context );

		// Check that center alignment is applied.
		$this->assertStringContainsString( 'text-align: center;', $rendered );
		// Check that left alignment is applied.
		$this->assertStringContainsString( 'text-align: left;', $rendered );
		// Check that right alignment is applied.
		$this->assertStringContainsString( 'text-align: right;', $rendered );
	}

	/**
	 * Test it falls back to data-align when class is not present
	 */
	public function testItFallsBackToDataAlign(): void {
		$table_with_data_align = '
		<figure class="wp-block-table">
			<table>
				<thead>
					<tr>
						<th data-align="center">Centered Header</th>
						<th data-align="right">Right Header</th>
					</tr>
				</thead>
				<tbody>
					<tr>
						<td data-align="center">Centered Cell</td>
						<td data-align="right">Right Cell</td>
					</tr>
				</tbody>
			</table>
		</figure>
		';

		$parsed_table              = $this->parsed_table;
		$parsed_table['innerHTML'] = $table_with_data_align;

		$rendered = $this->table_renderer->render( $table_with_data_align, $parsed_table, $this->rendering_context );

		// Check that alignments are applied from data-align attributes.
		$this->assertStringContainsString( 'text-align: center;', $rendered );
		$this->assertStringContainsString( 'text-align: right;', $rendered );
	}

	/**
	 * Test it centers header cells without alignment, like the editor does, while body cells stay left.
	 */
	public function testItCentersHeaderCellsWithoutExplicitAlignment(): void {
		$parsed_table = $this->parsed_table;
		unset( $parsed_table['attrs']['textAlign'] );
		$parsed_table['innerHTML'] = $this->simple_table_content;

		$rendered = $this->table_renderer->render( $this->simple_table_content, $parsed_table, $this->rendering_context );

		$html = new \WP_HTML_Tag_Processor( $rendered );

		$this->assertTrue( $html->next_tag( array( 'tag_name' => 'TH' ) ) );
		$this->assertStringContainsString( 'text-align: center;', (string) $html->get_attribute( 'style' ) );

		$this->assertTrue( $html->next_tag( array( 'tag_name' => 'TD' ) ) );
		$this->assertStringContainsString( 'text-align: left;', (string) $html->get_attribute( 'style' ) );
	}

	/**
	 * Test it keeps explicit header cell alignment instead of the centered fallback.
	 */
	public function testItPreservesExplicitHeaderCellAlignment(): void {
		$content = '<table><thead><tr><th class="has-text-align-right">Header</th><th data-align="left">Header 2</th></tr></thead></table>';

		$parsed_table = $this->parsed_table;
		unset( $parsed_table['attrs']['textAlign'] );
		$parsed_table['innerHTML'] = $content;

		$rendered = $this->table_renderer->render( $content, $parsed_table, $this->rendering_context );

		$html = new \WP_HTML_Tag_Processor( $rendered );

		$this->assertTrue( $html->next_tag( array( 'tag_name' => 'TH' ) ) );
		$this->assertStringContainsString( 'text-align: right;', (string) $html->get_attribute( 'style' ) );

		$this->assertTrue( $html->next_tag( array( 'tag_name' => 'TH' ) ) );
		$this->assertStringContainsString( 'text-align: left;', (string) $html->get_attribute( 'style' ) );
	}

	/**
	 * Test it applies fixed table layout when has-fixed-layout class is present
	 */
	public function testItAppliesFixedTableLayout(): void {
		$table_with_fixed_layout = '
		<figure class="wp-block-table">
			<table class="has-fixed-layout">
				<thead>
					<tr>
						<th>Header 1</th>
						<th>Header 2</th>
					</tr>
				</thead>
				<tbody>
					<tr>
						<td>Cell 1</td>
						<td>Cell 2</td>
					</tr>
				</tbody>
			</table>
		</figure>
		';

		$parsed_table              = $this->parsed_table;
		$parsed_table['innerHTML'] = $table_with_fixed_layout;

		$rendered = $this->table_renderer->render( $table_with_fixed_layout, $parsed_table, $this->rendering_context );

		// Check that table-layout: fixed is applied.
		$this->assertStringContainsString( 'table-layout: fixed;', $rendered );
	}

	/**
	 * Test every table gets a fixed layout, so a short label keeps a readable column beside a
	 * long value instead of being squeezed to one letter per line.
	 */
	public function testItGivesEveryTableAFixedLayout(): void {
		$rendered = $this->render_table(
			'<thead><tr><th>Code</th><th>Value</th></tr></thead>
			<tbody><tr><td>GR-1</td><td>' . self::UNBREAKABLE_WORD . '</td></tr></tbody>'
		);

		$this->assertStringContainsString( 'table-layout: fixed', $this->get_table_style( $rendered ) );
	}

	/**
	 * Test the column count cannot push a table past the width a phone gives it.
	 *
	 * A per-cell minimum would: they accumulate, so six columns at 3em need 391px where a
	 * 390px phone, less the email's 24px of root padding either side, leaves 342px. Equal
	 * columns divide that width however many there are.
	 */
	public function testASixColumnTableStillFitsThePhone(): void {
		$rendered = $this->render_table(
			'<thead><tr><th>A</th><th>B</th><th>C</th><th>D</th><th>E</th><th>F</th></tr></thead>
			<tbody><tr><td>1</td><td>2</td><td>3</td><td>4</td><td>5</td><td>6</td></tr></tbody>'
		);

		$this->assertStringContainsString( 'table-layout: fixed', $this->get_table_style( $rendered ) );

		$styles = $this->get_cell_styles( $rendered );
		$this->assertCount( 12, $styles );
		foreach ( $styles as $style ) {
			$this->assertStringNotContainsString( 'min-width', $style, 'A per-cell minimum would accumulate across columns.' );
		}
	}

	/**
	 * Test every cell wraps long unbreakable words, so a wide cell can't widen the email.
	 */
	public function testItWrapsLongWordsInCells(): void {
		$styles = $this->get_cell_styles(
			$this->render_table(
				'<thead><tr><th>' . self::UNBREAKABLE_WORD . '</th></tr></thead>
				<tbody><tr><td>' . self::UNBREAKABLE_WORD . '</td></tr></tbody>'
			)
		);

		$this->assertCount( 2, $styles );
		foreach ( $styles as $style ) {
			$this->assertStringContainsString( 'word-break: break-word', $style );
		}
	}

	/**
	 * Test a short column beside a long one gets a pixel width for its longest line, so its words
	 * fit however narrow the screen, and the long column takes the rest.
	 *
	 * The estimate allows 0.85em a capital, 0.7em any other character and 1.2em a CJK character
	 * or emoji, so capitals, bold headers and wider fonts fit, plus 17px of padding and border.
	 *
	 * @dataProvider sized_tables_provider
	 *
	 * @param string               $rows     Table rows.
	 * @param array<string, mixed> $attrs    Block attributes.
	 * @param string[]             $expected Width of each first-row cell.
	 */
	public function testItGivesShortColumnsAPixelWidth( string $rows, array $attrs, array $expected ): void {
		$this->assertSame( $expected, $this->get_first_row_widths( $this->render_table( $rows, '', $attrs ) ) );
	}

	/**
	 * Tables with short columns beside a long one.
	 *
	 * @return array<string, array{string, array<string, mixed>, string[]}>
	 */
	public function sized_tables_provider(): array {
		$rows = '<tbody>
			<tr><td>Open your account and pick the fund you want from the list on the trade screen.</td><td>Buy</td></tr>
			<tr><td>Set the order type to market, then check the amount before you confirm the trade.</td><td>Market</td></tr>
			<tr><td>Keep the confirmation email for your records.</td><td>Done</td></tr>
		</tbody>';

		return array(
			// "Market": 0.85em + 5 x 0.7em = 4.35em at 16px, plus 17px.
			'long instructions beside short values' => array( $rows, array(), array( '', '87px' ) ),
			// At 18px, "Market" needs 4.35em x 18px, plus 17px.
			'the same table at 18px'                => array(
				$rows,
				array( 'style' => array( 'typography' => array( 'fontSize' => '18px' ) ) ),
				array( '', '96px' ),
			),
			// "MARKET" under a bold "TOTAL" header: 6 x 0.85em.
			'capitals under a bold header'          => array(
				'<thead><tr><th>Instructions</th><th>TOTAL</th></tr></thead><tbody><tr><td>Set the order type to market, then check the amount before you confirm the trade.</td><td>MARKET</td></tr></tbody>',
				array(),
				array( '', '99px' ),
			),
			// Bold, italic, links, code and line breaks don't change the estimate, so "Market" still sets the width.
			'formatted text in a short column'      => array(
				'<tbody><tr><td>Set the order type to market, then check the amount before you confirm the trade.</td><td><a href="https://example.com"><strong>Market</strong></a><br><em>Bu</em><i>y</i><br><b>Done</b><br><code>Sell</code></td></tr></tbody>',
				array(),
				array( '', '87px' ),
			),
			// "お届け予定日": 6 x 1.2em.
			'CJK text in a short column'            => array(
				'<tbody><tr><td>Set the order type to market, then check the amount before you confirm the trade.</td><td>お届け予定日</td></tr></tbody>',
				array(),
				array( '', '133px' ),
			),
		);
	}

	/**
	 * Test every table outside the simple case keeps equal columns, as it did before columns were sized.
	 *
	 * @dataProvider equal_column_tables_provider
	 *
	 * @param string               $rows        Table rows.
	 * @param string               $table_attributes Attributes of the table element.
	 * @param array<string, mixed> $attrs            Block attributes.
	 */
	public function testItKeepsEqualColumns( string $rows, string $table_attributes, array $attrs ): void {
		$widths = $this->get_first_row_widths( $this->render_table( str_replace( 'LONG_TEXT', self::LONG_TEXT, $rows ), $table_attributes, $attrs ) );

		$this->assertSame( array_fill( 0, count( $widths ), '' ), $widths );
		$this->assertGreaterThan( 1, count( $widths ) );
	}

	/**
	 * Tables that keep equal columns.
	 *
	 * @return array<string, array{string, string, array<string, mixed>}>
	 */
	public function equal_column_tables_provider(): array {
		$rows = '<tbody><tr><td>LONG_TEXT</td><td>Market</td></tr></tbody>';

		return array(
			'Fixed width table cells on'                  => array( $rows, 'class="has-fixed-layout"', array() ),
			'letter spacing, which widens the text'       => array( $rows, '', array( 'style' => array( 'typography' => array( 'letterSpacing' => '0.15em' ) ) ) ),
			'a text transform, which can add capitals'    => array( $rows, '', array( 'style' => array( 'typography' => array( 'textTransform' => 'uppercase' ) ) ) ),
			'letter spacing on the table element'         => array( $rows, 'style="letter-spacing:0.2em"', array() ),
			'a text transform on the table element'       => array( $rows, 'style="text-transform:uppercase"', array() ),
			'preserved whitespace from the table element' => array( '<tbody><tr><td>LONG_TEXT</td><td>M          M</td></tr></tbody>', 'style="white-space:pre"', array() ),
			'a font size that is not in px'               => array( $rows, '', array( 'style' => array( 'typography' => array( 'fontSize' => 'larger' ) ) ) ),
			'a font size relative to an unknown size'     => array( $rows, '', array( 'style' => array( 'typography' => array( 'fontSize' => '2em' ) ) ) ),
			// Only text, strong, b, em, i, a, code and br may sit in the cells, and nothing in the table may have a style.
			'an inline font size'                         => array( '<tbody><tr><td>LONG_TEXT</td><td><span style="font-size:32px">Market</span></td></tr></tbody>', '', array() ),
			'preserved whitespace'                        => array( '<tbody><tr><td>LONG_TEXT</td><td><span style="white-space:pre">M          M</span></td></tr></tbody>', '', array() ),
			'a span without a style'                      => array( '<tbody><tr><td>LONG_TEXT</td><td><span>Market</span></td></tr></tbody>', '', array() ),
			'a mark element'                              => array( '<tbody><tr><td>LONG_TEXT</td><td><mark>Market</mark></td></tr></tbody>', '', array() ),
			'a style on a cell'                           => array( '<tbody><tr><td>LONG_TEXT</td><td style="font-size:32px">Market</td></tr></tbody>', '', array() ),
			// Source newlines collapse to spaces, so this is one 27-character line, not four short ones.
			'newlines in the cell source'                 => array( "<tbody><tr><td>LONG_TEXT</td><td>MARKET\nMARKET\nMARKET\nMARKET</td></tr></tbody>", '', array() ),
			// The short column's 235px plus 17px of padding and border for each long column is over 250px.
			'long columns left without room'              => array( '<tbody><tr><td>ABCDEFGHIJKLMNOP</td><td>LONG_TEXT</td><td>LONG_TEXT</td><td>LONG_TEXT</td></tr></tbody>', '', array() ),
			'a border thicker than 1px'                   => array( $rows, '', array( 'style' => array( 'border' => array( 'width' => '3px' ) ) ) ),
			'a column span'                               => array( '<tbody><tr><td>LONG_TEXT</td><td colspan="2">Note</td></tr></tbody>', '', array() ),
			'a row span'                                  => array( '<tbody><tr><td>LONG_TEXT</td><td rowspan="2">Buy</td></tr><tr><td>LONG_TEXT</td><td>Done</td></tr></tbody>', '', array() ),
			'five columns'                                => array( '<tbody><tr><td>LONG_TEXT</td><td>A</td><td>B</td><td>C</td><td>D</td></tr></tbody>', '', array() ),
			'rows with different numbers of cells'        => array( '<tbody><tr><td>LONG_TEXT</td><td>Buy</td></tr><tr><td>LONG_TEXT</td><td>Buy</td><td>Extra</td></tr></tbody>', '', array() ),
			'an image, whose width text cannot measure'   => array( '<tbody><tr><td><img src="https://example.com/thumbnail.png" alt="" width="120" height="120"></td><td>LONG_TEXT</td></tr></tbody>', '', array() ),
			'no long column to take the rest'             => array( '<tbody><tr><td>Buy</td><td>Market</td></tr></tbody>', '', array() ),
			'short columns wider than 250px together'     => array( '<tbody><tr><td>LONG_TEXT</td><td>Settlement date</td><td>Account number</td></tr></tbody>', '', array() ),
		);
	}

	/**
	 * Test a row of thousands of cells, or of cells spanning the most columns HTML allows, renders
	 * with equal columns without running out of memory.
	 *
	 * @dataProvider huge_rows_provider
	 *
	 * @param string $cell A cell, repeated 5000 times.
	 */
	public function testItHandlesAHugeRowWithinBoundedMemory( string $cell ): void {
		$table               = '<figure class="wp-block-table"><table><tbody><tr>' . str_repeat( $cell, 5000 ) . '</tr></tbody></table></figure>';
		$parsed              = $this->parsed_table;
		$parsed['innerHTML'] = $table;

		$memory_limit = (string) ini_get( 'memory_limit' );
		ini_set( 'memory_limit', (string) ( memory_get_usage() + 64 * 1024 * 1024 ) ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- The bound is what the test checks.
		try {
			$rendered = $this->table_renderer->render( $table, $parsed, $this->rendering_context );
		} finally {
			ini_set( 'memory_limit', $memory_limit ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed
		}

		$this->assertSame( array_fill( 0, 5000, '' ), $this->get_first_row_widths( $rendered ) );
	}

	/**
	 * Rows too large to size.
	 *
	 * @return array<string, array{string}>
	 */
	public function huge_rows_provider(): array {
		return array(
			'5000 cells'                       => array( '<td>x</td>' ),
			'5000 cells spanning 1000 columns' => array( '<td colspan="1000">x</td>' ),
		);
	}

	/**
	 * Test it does not apply fixed layout when class is not present
	 */
	public function testItDoesNotApplyFixedLayoutWithoutClass(): void {
		$table_without_fixed_layout = '
		<figure class="wp-block-table">
			<table>
				<thead>
					<tr>
						<th>Header 1</th>
						<th>Header 2</th>
					</tr>
				</thead>
				<tbody>
					<tr>
						<td>Cell 1</td>
						<td>Cell 2</td>
					</tr>
				</tbody>
			</table>
		</figure>
		';

		$parsed_table              = $this->parsed_table;
		$parsed_table['innerHTML'] = $table_without_fixed_layout;

		$rendered = $this->table_renderer->render( $table_without_fixed_layout, $parsed_table, $this->rendering_context );

		// Check that table-layout: fixed is NOT applied.
		$this->assertStringNotContainsString( 'table-layout: fixed;', $rendered );
	}

	/**
	 * Test it preserves alignment classes for editor UI compatibility
	 */
	public function testItPreservesAlignmentClassesForEditorUI(): void {
		$table_with_alignment_classes = '
		<figure class="wp-block-table">
			<table>
				<thead>
					<tr>
						<th class="has-text-align-center">Centered Header</th>
						<th class="has-text-align-right">Right Header</th>
					</tr>
				</thead>
				<tbody>
					<tr>
						<td class="has-text-align-center">Centered Cell</td>
						<td class="has-text-align-right">Right Cell</td>
					</tr>
				</tbody>
			</table>
		</figure>
		';

		$parsed_table              = $this->parsed_table;
		$parsed_table['innerHTML'] = $table_with_alignment_classes;

		$rendered = $this->table_renderer->render( $table_with_alignment_classes, $parsed_table, $this->rendering_context );

		// Check that alignment classes are preserved for editor UI compatibility.
		$this->assertStringContainsString( 'has-text-align-center', $rendered );
		$this->assertStringContainsString( 'has-text-align-right', $rendered );

		// Check that alignment styles are also applied correctly.
		$this->assertStringContainsString( 'text-align: center;', $rendered );
		$this->assertStringContainsString( 'text-align: right;', $rendered );
	}

	/**
	 * Test it handles figure without class attribute gracefully
	 */
	public function testItHandlesFigureWithoutClassAttribute(): void {
		$input               = '<figure><table><tbody><tr><td>Cell</td></tr></tbody></table></figure>';
		$parsed              = $this->parsed_table;
		$parsed['innerHTML'] = $input;
		$rendered            = $this->table_renderer->render( $input, $parsed, $this->rendering_context );
		$this->assertStringContainsString( '<table', $rendered );
	}

	/**
	 * Give core/table the email render callback Bootstrap gives it in production.
	 *
	 * The block settings filter only runs when a block is registered, and core blocks are
	 * already registered by the time a test boots the editor.
	 */
	private function wire_table_renderer(): void {
		$initializer = $this->di_container->get( Initializer::class );
		$initializer->initialize();

		$block_type = \WP_Block_Type_Registry::get_instance()->get_registered( 'core/table' );
		$this->assertInstanceOf( \WP_Block_Type::class, $block_type );

		$settings = $initializer->update_block_settings( array( 'name' => 'core/table' ) );
		$this->assertArrayHasKey( 'render_email_callback', $settings );

		$this->previous_email_callback = get_object_vars( $block_type )['render_email_callback'] ?? null;
		$this->wired_block_type        = $block_type;
		$block_type->__set( 'render_email_callback', $settings['render_email_callback'] );
	}

	/**
	 * Render an email holding one table block and return the HTML.
	 *
	 * The cell wrapping rules live in the shared stylesheet, so they only reach the cells once
	 * the content renderer has inlined it. Rendering the block on its own would miss them.
	 *
	 * @param string               $rows        Table rows.
	 * @param string               $table_attributes Attributes of the table element.
	 * @param array<string, mixed> $attrs            Block attributes.
	 */
	private function render_table( string $rows, string $table_attributes = '', array $attrs = array() ): string {
		$this->wire_table_renderer();

		$table   = '<figure class="wp-block-table"><table' . ( $table_attributes ? ' ' . $table_attributes : '' ) . '>' . $rows . '</table></figure>';
		$content = '<!-- wp:table ' . ( $attrs ? wp_json_encode( $attrs ) . ' ' : '' ) . '-->' . $table . '<!-- /wp:table -->';

		$email_post_id = $this->factory->post->create( array( 'post_content' => $content ) );
		$this->assertIsInt( $email_post_id );
		$email_post = get_post( $email_post_id );
		$this->assertInstanceOf( \WP_Post::class, $email_post );

		$template          = new \WP_Block_Template();
		$template->id      = 'template-id';
		$template->content = '<!-- wp:post-content /-->';

		$html = $this->di_container->get( Content_Renderer::class )->render( $email_post, $template );

		// Only this renderer sets cellpadding, so without it the block fell back to the engine's
		// generic renderer and the test would be measuring the wrong markup.
		$this->assertStringContainsString( 'cellpadding="8"', $html, 'The table block should reach the email through its own renderer.' );

		return $html;
	}

	/**
	 * Return the style attribute of every cell of the table block in the rendered HTML.
	 *
	 * An email is built out of layout tables, so the cells are selected from the table block
	 * rather than from the document, which holds many cells that are not the block's.
	 *
	 * @param string $html Rendered HTML.
	 * @return string[]
	 */
	private function get_cell_styles( string $html ): array {
		$document = new \DOMDocument();
		libxml_use_internal_errors( true );
		$document->loadHTML( '<?xml encoding="utf-8" ?>' . $html );
		libxml_clear_errors();

		$cells = ( new \DOMXPath( $document ) )->query(
			"//*[contains(concat(' ', normalize-space(@class), ' '), ' wp-block-table ')]//*[self::td or self::th]"
		);
		$this->assertInstanceOf( \DOMNodeList::class, $cells );

		$styles = array();
		foreach ( $cells as $cell ) {
			$this->assertInstanceOf( \DOMElement::class, $cell );
			$styles[] = $cell->getAttribute( 'style' );
		}

		return $styles;
	}

	/**
	 * Return the inline width of each cell in the table block's first row, which a fixed layout
	 * sizes the columns from. Fails unless the width attribute agrees.
	 *
	 * @param string $html Rendered HTML.
	 * @return string[]
	 */
	private function get_first_row_widths( string $html ): array {
		$document = new \DOMDocument();
		libxml_use_internal_errors( true );
		$document->loadHTML( '<?xml encoding="utf-8" ?>' . $html );
		libxml_clear_errors();

		$cells = ( new \DOMXPath( $document ) )->query(
			"(//*[contains(concat(' ', normalize-space(@class), ' '), ' wp-block-table ')]//tr)[1]/*[self::td or self::th]"
		);
		$this->assertInstanceOf( \DOMNodeList::class, $cells );

		$widths = array();
		foreach ( $cells as $cell ) {
			$this->assertInstanceOf( \DOMElement::class, $cell );
			preg_match( '/(?:^|;)\s*width:\s*([^;]+)/', $cell->getAttribute( 'style' ), $style_width );
			$width = trim( $style_width[1] ?? '' );
			// The attribute carries a pixel width as a bare number, which is what Outlook reads.
			$this->assertSame( (string) preg_replace( '/px$/', '', $width ), $cell->getAttribute( 'width' ), 'The width attribute and the inline width should match.' );
			if ( '' !== $width && 'px' === substr( $width, -2 ) ) {
				// A pixel width includes the cell's padding and border, so it must not be added again.
				$this->assertStringContainsString( 'box-sizing: border-box', $cell->getAttribute( 'style' ) );
			}
			$widths[] = $width;
		}

		return $widths;
	}

	/**
	 * Return the style attribute of the table block's own table element.
	 *
	 * @param string $html Rendered HTML.
	 */
	private function get_table_style( string $html ): string {
		$processor = new \WP_HTML_Tag_Processor( $html );

		while ( $processor->next_tag( array( 'tag_name' => 'TABLE' ) ) ) {
			$class = (string) $processor->get_attribute( 'class' );
			if ( false !== strpos( $class, 'wp-block-table' ) ) {
				return (string) $processor->get_attribute( 'style' );
			}
		}

		$this->fail( 'The rendered email holds no table block.' );
	}
}
