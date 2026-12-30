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
 * Integration test for List_Block class
 */
class List_Block_Test extends \Email_Editor_Integration_Test_Case {
	/**
	 * List_Block renderer instance
	 *
	 * @var List_Block
	 */
	private $list_renderer;
	/**
	 * List block configuration
	 *
	 * @var array
	 */
	private $parsed_list = array(
		'blockName'    => 'core/list',
		'attrs'        => array(),
		'innerBlocks'  => array(
			0 => array(
				'blockName'    => 'core/list-item',
				'attrs'        => array(),
				'innerBlocks'  => array(),
				'innerHTML'    => '<li>Item 1</li>',
				'innerContent' => array(
					0 => '<li>Item 1</li>',
				),
			),
			1 => array(
				'blockName'    => 'core/list-item',
				'attrs'        => array(),
				'innerBlocks'  => array(),
				'innerHTML'    => '<li>Item 2</li>',
				'innerContent' => array(
					0 => '<li>Item 2</li>',
				),
			),
		),
		'innerHTML'    => '<ul></ul>',
		'innerContent' => array(
			0 => '<ul>',
			1 => null,
			2 => '</ul>',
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
		$this->list_renderer     = new List_Block();
		$theme_controller        = $this->di_container->get( Theme_Controller::class );
		$this->rendering_context = new Rendering_Context( $theme_controller->get_theme() );
	}

	/**
	 * Test it renders list content
	 */
	public function testItRendersListContent(): void {
		$rendered = $this->list_renderer->render( '<ul><li>Item 1</li><li>Item 2</li></ul>', $this->parsed_list, $this->rendering_context );
		$this->checkValidHTML( $rendered );
		$this->assertStringContainsString( 'Item 1', $rendered );
		$this->assertStringContainsString( 'Item 2', $rendered );
	}

	/**
	 * Test it renders font size from preprocessor
	 */
	public function testItRendersFontSizeFromPreprocessor(): void {
		$parsed_list                = $this->parsed_list;
		$parsed_list['email_attrs'] = array(
			'font-size' => '20px',
		);
		$rendered                   = $this->list_renderer->render( '<ul><li>Item 1</li><li>Item 2</li></ul>', $parsed_list, $this->rendering_context );
		$this->checkValidHTML( $rendered );
		$this->assertStringContainsString( 'Item 1', $rendered );
		$this->assertStringContainsString( 'Item 2', $rendered );
		$this->assertStringContainsString( 'font-size:20px;', $rendered );
	}

	/**
	 * Test it does not double margin-top between render_content() and add_spacer().
	 */
	public function testItDoesNotDoubleMarginTop(): void {
		$parsed_list                = $this->parsed_list;
		$parsed_list['email_attrs'] = array(
			'margin-top' => '20px',
		);
		$rendered                   = $this->list_renderer->render( '<ul><li>Item 1</li></ul>', $parsed_list, $this->rendering_context );
		$this->assertStringContainsString( 'margin-top:20px', $rendered );
		// The inner wrapper div has margin-top, but the outer email-block-layout should not.
		$this->assertStringNotContainsString( 'email-block-layout" style="margin-top', $rendered );
	}

	/**
	 * Test outer spacer uses RTL alignment.
	 */
	public function testItUsesRtlOuterSpacerAlignment(): void {
		$theme_controller = $this->di_container->get( Theme_Controller::class );
		$rtl_context      = new Rendering_Context( $theme_controller->get_theme(), array( 'is_rtl' => true ) );

		$rendered = $this->list_renderer->render( '<ul><li>Item 1</li></ul>', $this->parsed_list, $rtl_context );

		$right_aligned_table_position = strpos( $rendered, 'align="right"' );
		$layout_class_position        = strpos( $rendered, 'email-block-layout' );

		$this->assertNotFalse( $right_aligned_table_position );
		$this->assertNotFalse( $layout_class_position );
		$this->assertGreaterThan( $right_aligned_table_position, $layout_class_position );
	}

	/**
	 * Test it preserves custom set colors
	 */
	public function testItPreservesCustomSetColors(): void {
		$parsed_list = $this->parsed_list;
		$rendered    = $this->list_renderer->render( '<ul style="color:#ff0000;background-color:#000000"><li>Item 1</li><li>Item 2</li></ul>', $parsed_list, $this->rendering_context );
		$this->checkValidHTML( $rendered );
		$this->assertStringContainsString( 'color:#ff0000;', $rendered );
		$this->assertStringContainsString( 'background-color:#000000', $rendered );
	}

	/**
	 * Test reversed ordered lists get an explicit value on each top-level item,
	 * because Gmail and Outlook ignore `<ol reversed>`.
	 *
	 * @dataProvider reversed_list_provider
	 * @param string $list_html       Saved list block markup.
	 * @param array  $expected_values Expected `value` of each top-level item, in order.
	 */
	public function testItNumbersReversedListItems( string $list_html, array $expected_values ): void {
		$parsed_list          = $this->parsed_list;
		$parsed_list['attrs'] = array(
			'ordered'  => true,
			'reversed' => true,
		);
		$rendered             = $this->list_renderer->render( $list_html, $parsed_list, $this->rendering_context );
		$this->checkValidHTML( $rendered );

		$values = array();
		$html   = new \WP_HTML_Tag_Processor( $rendered );
		while ( $html->next_tag( array( 'tag_name' => 'li' ) ) ) {
			$values[] = $html->get_attribute( 'value' );
		}
		$this->assertSame( $expected_values, $values );
	}

	/**
	 * Data provider for testItNumbersReversedListItems.
	 *
	 * @return array<string, array{0: string, 1: array<int, string|null>}>
	 */
	public function reversed_list_provider(): array {
		return array(
			'counts down from the number of items, skipping nested list items' => array(
				'<ol reversed class="wp-block-list"><li>One</li><li>Two<ol class="wp-block-list"><li>Two A</li><li>Two B</li></ol></li><li>Three</li></ol>',
				array( '3', '2', null, null, '1' ),
			),
			'counts down from start' => array(
				'<ol reversed start="10" class="wp-block-list"><li>One</li><li>Two</li><li>Three</li></ol>',
				array( '10', '9', '8' ),
			),
			'counts down from a start of 0 instead of the item count' => array(
				'<ol reversed start="0" class="wp-block-list"><li>One</li><li>Two</li><li>Three</li></ol>',
				array( '0', '-1', '-2' ),
			),
		);
	}

	/**
	 * Test ordered lists that are not reversed keep their markup unchanged.
	 */
	public function testItLeavesNonReversedOrderedListItemsUnchanged(): void {
		$parsed_list          = $this->parsed_list;
		$parsed_list['attrs'] = array( 'ordered' => true );
		$rendered             = $this->list_renderer->render( '<ol start="3" class="wp-block-list"><li>One</li><li>Two</li></ol>', $parsed_list, $this->rendering_context );
		$this->assertStringContainsString( 'class="wp-block-list"><li>One</li><li>Two</li></ol>', $rendered );
	}

	/**
	 * Test it keeps the background image on the list with readable CSS.
	 */
	public function testItRendersBackgroundImage(): void {
		$parsed_list                   = $this->parsed_list;
		$parsed_list['attrs']['style'] = array( 'background' => array( 'backgroundImage' => array( 'url' => 'https://example.com/image.jpg' ) ) );
		// The markup WordPress 7.2 renders for the block.
		$content = '<ul class="has-background" style="background-image:url(&apos;https://example.com/image.jpg&apos;);background-size:cover;"><li>Item 1</li></ul>';

		$rendered = $this->list_renderer->render( $content, $parsed_list, $this->rendering_context );

		$html = new \WP_HTML_Tag_Processor( $rendered );
		$this->assertTrue( $html->next_tag( array( 'tag_name' => 'ul' ) ) );
		$list_style = (string) $html->get_attribute( 'style' );
		$this->assertStringContainsString( "background-image:url('https://example.com/image.jpg');", $list_style );
		$this->assertStringContainsString( 'background-size:cover;', $list_style );
	}
}
