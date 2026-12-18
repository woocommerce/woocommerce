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
 * Integration test for Paragraph class
 */
class Paragraph_Test extends \Email_Editor_Integration_Test_Case {
	/**
	 * Paragraph renderer instance
	 *
	 * @var Text
	 */
	private $paragraph_renderer;

	/**
	 * Paragraph block configuration
	 *
	 * @var array
	 */
	private $parsed_paragraph = array(
		'blockName'    => 'core/paragraph',
		'attrs'        => array(
			'style' => array(
				'typography' => array(
					'fontSize' => '16px',
				),
			),
		),
		'innerBlocks'  => array(),
		'innerHTML'    => '<p>Lorem Ipsum</p>',
		'innerContent' => array(
			0 => '<p>Lorem Ipsum</p>',
		),
	);

	/**
	 * Instance of Rendering_Context class
	 *
	 * @var Rendering_Context
	 */
	private $rendering_context;

	/**
	 * Set up the test
	 */
	public function setUp(): void {
		parent::setUp();
		$this->di_container->get( Email_Editor::class )->initialize();
		$this->paragraph_renderer = new Text();
		$theme_controller         = $this->di_container->get( Theme_Controller::class );
		$this->rendering_context  = new Rendering_Context( $theme_controller->get_theme() );
	}

	/**
	 * Test it renders content
	 */
	public function testItRendersContent(): void {
		$rendered = $this->paragraph_renderer->render( '<p>Lorem Ipsum</p>', $this->parsed_paragraph, $this->rendering_context );
		$this->assertStringContainsString( 'width:100%', $rendered );
		$this->assertStringContainsString( 'Lorem Ipsum', $rendered );
		$this->assertStringContainsString( 'font-size:16px;', $rendered );
		$this->assertStringContainsString( 'text-align:left;', $rendered ); // Check the default text-align.
		$this->assertStringContainsString( 'align="left"', $rendered ); // Check the default align.
	}

	/**
	 * Test it renders a paragraph that only contains a personalization tag
	 */
	public function testItRendersParagraphWithOnlyPersonalizationTag(): void {
		$content  = '<p><!--[woocommerce/customer-first-name]--></p>';
		$rendered = $this->paragraph_renderer->render( $content, $this->parsed_paragraph, $this->rendering_context );
		$this->assertStringContainsString( '<!--[woocommerce/customer-first-name]-->', $rendered );

		$content  = "<p>\n\t<!--[woocommerce/customer-first-name default=\"there\"]--> </p>";
		$rendered = $this->paragraph_renderer->render( $content, $this->parsed_paragraph, $this->rendering_context );
		$this->assertStringContainsString( '<!--[woocommerce/customer-first-name default="there"]-->', $rendered );

		$content  = '<p><!--[woocommerce/customer-first-name default="[guest]"]--></p>';
		$rendered = $this->paragraph_renderer->render( $content, $this->parsed_paragraph, $this->rendering_context );
		$this->assertStringContainsString( '<!--[woocommerce/customer-first-name default="[guest]"]-->', $rendered );
	}

	/**
	 * Test it does not render an empty paragraph
	 */
	public function testItDoesNotRenderEmptyParagraph(): void {
		$rendered = $this->paragraph_renderer->render( '<p> </p>', $this->parsed_paragraph, $this->rendering_context );
		$this->assertStringNotContainsString( 'email-text-block', $rendered );

		$rendered = $this->paragraph_renderer->render( '<p><!-- comment --></p>', $this->parsed_paragraph, $this->rendering_context );
		$this->assertStringNotContainsString( 'email-text-block', $rendered );
	}

	/**
	 * Test it uses RTL default alignment when alignment is absent.
	 */
	public function testItRendersContentWithRtlDefaultAlignment(): void {
		$theme_controller = $this->di_container->get( Theme_Controller::class );
		$rtl_context      = new Rendering_Context( $theme_controller->get_theme(), array( 'is_rtl' => true ) );

		$rendered = $this->paragraph_renderer->render( '<p>Lorem Ipsum</p>', $this->parsed_paragraph, $rtl_context );

		$this->assertStringContainsString( 'text-align:right;', $rendered );
		$this->assertStringContainsString( 'align="right"', $rendered );
	}

	/**
	 * Test it preserves explicit left alignment in RTL.
	 */
	public function testItPreservesExplicitLeftAlignmentInRtl(): void {
		$theme_controller                   = $this->di_container->get( Theme_Controller::class );
		$rtl_context                        = new Rendering_Context( $theme_controller->get_theme(), array( 'is_rtl' => true ) );
		$parsed_paragraph                   = $this->parsed_paragraph;
		$parsed_paragraph['attrs']['align'] = 'left';

		$rendered = $this->paragraph_renderer->render( '<p>Lorem Ipsum</p>', $parsed_paragraph, $rtl_context );

		$this->assertStringContainsString( 'text-align:left;', $rendered );
		$this->assertStringContainsString( 'align="left"', $rendered );
	}

	/**
	 * Test it renders content with padding
	 */
	public function testItRendersContentWithPadding(): void {
		$parsed_paragraph = $this->parsed_paragraph;
		$parsed_paragraph['attrs']['style']['spacing']['padding']['top']    = '10px';
		$parsed_paragraph['attrs']['style']['spacing']['padding']['right']  = '20px';
		$parsed_paragraph['attrs']['style']['spacing']['padding']['bottom'] = '30px';
		$parsed_paragraph['attrs']['style']['spacing']['padding']['left']   = '40px';
		$parsed_paragraph['attrs']['align']                                 = 'center';

		$rendered = $this->paragraph_renderer->render( '<p>Lorem Ipsum</p>', $parsed_paragraph, $this->rendering_context );
		$this->assertStringContainsString( 'padding-top:10px;', $rendered );
		$this->assertStringContainsString( 'padding-right:20px;', $rendered );
		$this->assertStringContainsString( 'padding-bottom:30px;', $rendered );
		$this->assertStringContainsString( 'padding-left:40px;', $rendered );
		$this->assertStringContainsString( 'text-align:center;', $rendered );
		$this->assertStringContainsString( 'align="center"', $rendered );
		$this->assertStringContainsString( 'Lorem Ipsum', $rendered );
	}

	/**
	 * Test in renders paragraph borders
	 */
	public function testItRendersBorders(): void {
		$parsed_paragraph                                       = $this->parsed_paragraph;
		$parsed_paragraph['attrs']['style']['border']['width']  = '10px';
		$parsed_paragraph['attrs']['style']['border']['color']  = '#000001';
		$parsed_paragraph['attrs']['style']['border']['radius'] = '20px';

		$content                          = '<p class="has-border-color test-class has-red-border-color">Lorem Ipsum</p>';
		$parsed_paragraph['innerHTML']    = $content;
		$parsed_paragraph['innerContent'] = array( $content );

		$rendered = $this->paragraph_renderer->render( $content, $parsed_paragraph, $this->rendering_context );
		$html     = new \WP_HTML_Tag_Processor( $rendered );
		$html->next_tag( array( 'tag_name' => 'table' ) );
		$table_style = $html->get_attribute( 'style' );
		// Table needs to have border-collapse: separate to make border-radius work.
		$this->assertIsString( $table_style );
		$this->assertStringContainsString( 'border-collapse: separate', $table_style );
		$html->next_tag( array( 'tag_name' => 'td' ) );
		$table_cell_style = $html->get_attribute( 'style' );
		// Border styles are applied to the table cell.
		$this->assertIsString( $table_cell_style );
		$this->assertStringContainsString( 'border-color:#000001', $table_cell_style );
		$this->assertStringContainsString( 'border-radius:20px', $table_cell_style );
		$this->assertStringContainsString( 'border-width:10px', $table_cell_style );
		$table_cell_classes = $html->get_attribute( 'class' );
		$this->assertIsString( $table_cell_classes );
		$this->assertStringContainsString( 'has-border-color test-class has-red-border-color', $table_cell_classes );
		$html->next_tag( array( 'tag_name' => 'p' ) );
		// There are no border styles on the paragraph.
		$paragraph_style = $html->get_attribute( 'style' );
		$this->assertIsString( $paragraph_style );
		$this->assertStringNotContainsString( 'border', $paragraph_style );
	}

	/**
	 * Test it removes inline margin styles (not supported in email renderer).
	 */
	public function testItRemovesInlineMarginStyles(): void {
		$content                          = '<p style="margin-top:10px;margin-bottom:12px;">Lorem Ipsum</p>';
		$parsed_paragraph                 = $this->parsed_paragraph;
		$parsed_paragraph['innerHTML']    = $content;
		$parsed_paragraph['innerContent'] = array( $content );

		$rendered = $this->paragraph_renderer->render( $content, $parsed_paragraph, $this->rendering_context );
		$html     = new \WP_HTML_Tag_Processor( $rendered );
		$html->next_tag( array( 'tag_name' => 'p' ) );

		$paragraph_style = $html->get_attribute( 'style' );
		$this->assertIsString( $paragraph_style );
		$this->assertStringNotContainsString( 'margin', $paragraph_style );

		// Margin styles should also not leak to the wrapper table cell.
		$html = new \WP_HTML_Tag_Processor( $rendered );
		$html->next_tag( array( 'tag_name' => 'td' ) );
		$table_cell_style = $html->get_attribute( 'style' );
		$this->assertIsString( $table_cell_style );
		$this->assertStringNotContainsString( 'margin', $table_cell_style );
	}

	/**
	 * Test it converts block typography
	 */
	public function testItConvertsBlockTypography(): void {
		$parsed_paragraph                                 = $this->parsed_paragraph;
		$parsed_paragraph['attrs']['style']['typography'] = array(
			'textTransform'  => 'uppercase',
			'letterSpacing'  => '1px',
			'textDecoration' => 'underline',
			'fontStyle'      => 'italic',
			'fontWeight'     => 'bold',
			'fontSize'       => '20px',
		);

		$rendered = $this->paragraph_renderer->render( '<p>Lorem Ipsum</p>', $parsed_paragraph, $this->rendering_context );
		$this->assertStringContainsString( 'text-transform:uppercase;', $rendered );
		$this->assertStringContainsString( 'letter-spacing:1px;', $rendered );
		$this->assertStringContainsString( 'text-decoration:underline;', $rendered );
		$this->assertStringContainsString( 'font-style:italic;', $rendered );
		$this->assertStringContainsString( 'font-weight:bold;', $rendered );
		$this->assertStringContainsString( 'font-size:20px;', $rendered );
		$this->assertStringContainsString( 'Lorem Ipsum', $rendered );
	}

	/**
	 * Test it uses inherited color from email_attrs when no color is specified
	 */
	public function testItUsesInheritedColorFromEmailAttrs(): void {
		$parsed_paragraph = $this->parsed_paragraph;

		unset( $parsed_paragraph['attrs']['style']['color'] );
		unset( $parsed_paragraph['attrs']['textColor'] );

		$parsed_paragraph['email_attrs'] = array(
			'color' => '#ff0000',
		);

		$rendered = $this->paragraph_renderer->render( '<p>Lorem Ipsum</p>', $parsed_paragraph, $this->rendering_context );
		$this->assertStringContainsString( 'color:#ff0000;', $rendered );
	}

	/**
	 * Inside a Group with its own font size, a paragraph without one uses the Group's size.
	 *
	 * @dataProvider inherited_font_size_provider
	 * @param string $inherited Font size passed down in email_attrs.
	 * @param string $expected Font size the paragraph renders with.
	 */
	public function testItUsesInheritedFontSizeFromEmailAttrs( string $inherited, string $expected ): void {
		$parsed_paragraph = $this->parsed_paragraph;
		unset( $parsed_paragraph['attrs']['style']['typography'] );
		$parsed_paragraph['email_attrs'] = array( 'font-size' => $inherited );

		$rendered = $this->paragraph_renderer->render( '<p>Lorem Ipsum</p>', $parsed_paragraph, $this->rendering_context );
		$this->assertStringContainsString( 'font-size:' . $expected . ';', $rendered );
	}

	/**
	 * Inherited font sizes and what they render as.
	 */
	public function inherited_font_size_provider(): array {
		return array(
			'px'    => array( '32px', '32px' ),
			'clamp' => array( 'clamp(20px, 2vw, 40px)', '20px' ),
		);
	}

	/**
	 * An inherited font size that isn’t a plain px length adds nothing to the styles.
	 */
	public function testItIgnoresInheritedFontSizeWithExtraDeclarations(): void {
		$parsed_paragraph = $this->parsed_paragraph;
		unset( $parsed_paragraph['attrs']['style']['typography'] );
		$parsed_paragraph['email_attrs'] = array( 'font-size' => '16px;display:none;--x:1px' );

		$rendered = $this->paragraph_renderer->render( '<p>Lorem Ipsum</p>', $parsed_paragraph, $this->rendering_context );
		$this->assertStringNotContainsString( 'display:none', $rendered );
		$this->assertStringNotContainsString( 'font-size', $rendered );
	}

	/**
	 * A paragraph's own font size wins over the inherited one.
	 */
	public function testItPrefersOwnFontSizeOverInheritedOne(): void {
		$parsed_paragraph                = $this->parsed_paragraph;
		$parsed_paragraph['email_attrs'] = array( 'font-size' => '32px' );

		$rendered = $this->paragraph_renderer->render( '<p>Lorem Ipsum</p>', $parsed_paragraph, $this->rendering_context );
		$this->assertStringContainsString( 'font-size:16px;', $rendered );
		$this->assertStringNotContainsString( 'font-size:32px', $rendered );
	}

	/**
	 * Test it extracts alignment from has-text-align-center class when no textAlign attribute is set
	 */
	public function testItExtractsAlignmentFromHasTextAlignCenterClass(): void {
		$parsed_paragraph = $this->parsed_paragraph;
		// Ensure no textAlign or align attributes are set.
		unset( $parsed_paragraph['attrs']['textAlign'] );
		unset( $parsed_paragraph['attrs']['align'] );

		$content                          = '<p class="has-text-align-center">Centered text</p>';
		$parsed_paragraph['innerHTML']    = $content;
		$parsed_paragraph['innerContent'] = array( $content );

		$rendered = $this->paragraph_renderer->render( $content, $parsed_paragraph, $this->rendering_context );
		$this->assertStringContainsString( 'text-align:center;', $rendered );
		$this->assertStringContainsString( 'align="center"', $rendered );
	}

	/**
	 * Test it extracts alignment from has-text-align-right class when no textAlign attribute is set
	 */
	public function testItExtractsAlignmentFromHasTextAlignRightClass(): void {
		$parsed_paragraph = $this->parsed_paragraph;
		// Ensure no textAlign or align attributes are set.
		unset( $parsed_paragraph['attrs']['textAlign'] );
		unset( $parsed_paragraph['attrs']['align'] );

		$content                          = '<p class="has-text-align-right">Right aligned text</p>';
		$parsed_paragraph['innerHTML']    = $content;
		$parsed_paragraph['innerContent'] = array( $content );

		$rendered = $this->paragraph_renderer->render( $content, $parsed_paragraph, $this->rendering_context );
		$this->assertStringContainsString( 'text-align:right;', $rendered );
		$this->assertStringContainsString( 'align="right"', $rendered );
	}

	/**
	 * Test it extracts alignment from has-text-align-left class when no textAlign attribute is set
	 */
	public function testItExtractsAlignmentFromHasTextAlignLeftClass(): void {
		$parsed_paragraph = $this->parsed_paragraph;
		// Ensure no textAlign or align attributes are set.
		unset( $parsed_paragraph['attrs']['textAlign'] );
		unset( $parsed_paragraph['attrs']['align'] );

		$content                          = '<p class="has-text-align-left">Left aligned text</p>';
		$parsed_paragraph['innerHTML']    = $content;
		$parsed_paragraph['innerContent'] = array( $content );

		$rendered = $this->paragraph_renderer->render( $content, $parsed_paragraph, $this->rendering_context );
		$this->assertStringContainsString( 'text-align:left;', $rendered );
		$this->assertStringContainsString( 'align="left"', $rendered );
	}

	/**
	 * Test it prioritizes textAlign attribute over has-text-align-* class
	 */
	public function testItPrioritizesTextAlignAttributeOverClass(): void {
		$parsed_paragraph                       = $this->parsed_paragraph;
		$parsed_paragraph['attrs']['textAlign'] = 'right';
		unset( $parsed_paragraph['attrs']['align'] );

		$content                          = '<p class="has-text-align-center">Text with center class but right attribute</p>';
		$parsed_paragraph['innerHTML']    = $content;
		$parsed_paragraph['innerContent'] = array( $content );

		$rendered = $this->paragraph_renderer->render( $content, $parsed_paragraph, $this->rendering_context );
		// Should use the attribute, not the class.
		$this->assertStringContainsString( 'text-align:right;', $rendered );
		$this->assertStringContainsString( 'align="right"', $rendered );
		$this->assertStringNotContainsString( 'text-align:center;', $rendered );
		$this->assertStringNotContainsString( 'align="center"', $rendered );
	}

	/**
	 * Test it renders the background image once, on the table cell, sized and placed as in the editor.
	 *
	 * @dataProvider background_size_provider
	 * @param string|null $size     Background size saved in the block, or null for none.
	 * @param string[]    $expected Expected background declarations on the table cell.
	 */
	public function testItRendersBackgroundImageOnTableCell( ?string $size, array $expected ): void {
		$background = array( 'backgroundImage' => array( 'url' => 'https://example.com/image.jpg' ) );
		if ( null !== $size ) {
			$background['backgroundSize'] = $size;
		}
		$parsed_paragraph                   = $this->parsed_paragraph;
		$parsed_paragraph['attrs']['style'] = array( 'background' => $background );
		// The markup WordPress 7.2 renders for the block.
		$content = '<p class="has-background" style="background-image:url(&apos;https://example.com/image.jpg&apos;);background-size:' . ( $size ?? 'cover' ) . ';">Lorem Ipsum</p>';

		$rendered = $this->paragraph_renderer->render( $content, $parsed_paragraph, $this->rendering_context );

		$this->assertSame( 1, substr_count( $rendered, 'background-image' ) );
		$html = new \WP_HTML_Tag_Processor( $rendered );
		$this->assertTrue( $html->next_tag( array( 'tag_name' => 'td' ) ) );
		$cell_style = (string) $html->get_attribute( 'style' );
		$this->assertStringContainsString( "background-image:url('https://example.com/image.jpg');", $cell_style );
		foreach ( $expected as $declaration ) {
			$this->assertStringContainsString( $declaration, $cell_style );
		}
	}

	/**
	 * Background sizes saved in the block and the size the table cell gets.
	 *
	 * @return array<string, array{0: string|null, 1: string[]}>
	 */
	public static function background_size_provider(): array {
		return array(
			'no size'      => array( null, array( 'background-size:cover;' ) ),
			'contain size' => array( 'contain', array( 'background-size:contain;', 'background-position:50% 50%;' ) ),
			'tile size'    => array( 'auto', array( 'background-size:auto;' ) ),
		);
	}

	/**
	 * Test it keeps an inline background image when the block attributes have none for the table cell.
	 */
	public function testItKeepsInlineBackgroundImageWithoutBlockAttribute(): void {
		$content = '<p style="background-image:url(&apos;https://example.com/image.jpg&apos;);background-size:cover;color:#ff0000;">Lorem Ipsum</p>';

		$rendered = $this->paragraph_renderer->render( $content, $this->parsed_paragraph, $this->rendering_context );

		$html = new \WP_HTML_Tag_Processor( $rendered );
		$this->assertTrue( $html->next_tag( array( 'tag_name' => 'p' ) ) );
		$this->assertSame( "background-image:url('https://example.com/image.jpg');background-size:cover;color:#ff0000;", (string) $html->get_attribute( 'style' ) );
	}

	/**
	 * Test it removes only the declarations the table cell renders, whatever their values contain.
	 *
	 * @dataProvider inline_background_style_provider
	 * @param string $style    Inline style on the paragraph.
	 * @param string $expected Expected inline style after rendering.
	 */
	public function testItRemovesOnlyDeclarationsRenderedOnTableCell( string $style, string $expected ): void {
		$parsed_paragraph                   = $this->parsed_paragraph;
		$parsed_paragraph['attrs']['style'] = array( 'background' => array( 'backgroundImage' => array( 'url' => 'https://example.com/image.jpg' ) ) );
		$content                            = '<p class="has-background" style="' . esc_attr( $style ) . '">Lorem Ipsum</p>';

		$rendered = $this->paragraph_renderer->render( $content, $parsed_paragraph, $this->rendering_context );

		$html = new \WP_HTML_Tag_Processor( $rendered );
		$this->assertTrue( $html->next_tag( array( 'tag_name' => 'p' ) ) );
		$this->assertSame( $expected, (string) $html->get_attribute( 'style' ) );
	}

	/**
	 * Inline styles on the paragraph and what is left of them after rendering.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function inline_background_style_provider(): array {
		return array(
			'spacing words in URL'          => array( "background-image:url('https://example.com/border-padding-margin.jpg');background-size:cover;color:#ff0000;font-style:italic;", 'color:#ff0000;font-style:italic;' ),
			'semicolon in quoted URL'       => array( 'background-image:url("https://example.com/a;b.jpg");color:#ff0000;font-style:italic;', 'color:#ff0000;font-style:italic;' ),
			'semicolon in unquoted URL'     => array( 'background-image:url(https://example.com/a;b.jpg);color:#ff0000;font-style:italic;', 'color:#ff0000;font-style:italic;' ),
			'escaped quote in URL'          => array( 'background-image:url("https://example.com/a\\";b.jpg");color:#ff0000;', 'color:#ff0000;' ),
			'property name in a value'      => array( "--frame:url('https://example.com/background-image:a.jpg');color:#ff0000;", "--frame:url('https://example.com/background-image:a.jpg');color:#ff0000;" ),
			'semicolon in quoted font name' => array( 'font-family:"Brand;padding:Sans", serif;color:#ff0000;', 'font-family:"Brand;padding:Sans", serif;color:#ff0000;' ),
			'fluid font size'               => array( 'font-size:clamp(1rem, 2vw, 2rem);color:#ff0000;', 'font-size: inherit;color:#ff0000;' ),
			'comment before property name'  => array( '/* note */background-image:url(https://example.com/image.jpg);color:#ff0000;', 'color:#ff0000;' ),
			'escaped bracket in URL'        => array( 'background-image:url(https://example.com/a\\(b.jpg);color:#ff0000;font-style:italic;', 'color:#ff0000;font-style:italic;' ),
			'comment-like text in a value'  => array( '--frame:url(https://example.com/*a*/.jpg);color:#ff0000;', '--frame:url(https://example.com/*a*/.jpg);color:#ff0000;' ),
		);
	}

	/**
	 * Test it renders a background gradient once, on the table cell.
	 */
	public function testItRendersBackgroundGradientOnTableCellOnly(): void {
		$gradient                           = 'linear-gradient(135deg,rgba(6,147,227,0.5) 0%,rgba(155,81,224,0.5) 100%)';
		$parsed_paragraph                   = $this->parsed_paragraph;
		$parsed_paragraph['attrs']['style'] = array( 'background' => array( 'gradient' => $gradient ) );
		// The markup WordPress 7.2 renders for the block.
		$content = '<p class="has-background" style="background-image:' . $gradient . ';">Lorem Ipsum</p>';

		$rendered = $this->paragraph_renderer->render( $content, $parsed_paragraph, $this->rendering_context );

		$this->assertSame( 1, substr_count( $rendered, 'linear-gradient' ) );
		$html = new \WP_HTML_Tag_Processor( $rendered );
		$this->assertTrue( $html->next_tag( array( 'tag_name' => 'td' ) ) );
		$this->assertStringContainsString( "background-image:{$gradient};", (string) $html->get_attribute( 'style' ) );
	}
}
