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
 * Integration test for Pullquote class
 */
class Pullquote_Test extends \Email_Editor_Integration_Test_Case {
	/**
	 * Test the pullquote renders as a full-width table without the figure and blockquote that mail apps add margins to.
	 *
	 * @dataProvider pullquoteProvider
	 *
	 * @param array    $attrs         Block attributes.
	 * @param string   $block_content Saved block markup.
	 * @param string[] $expected      Markup the email must contain.
	 */
	public function testItRendersThePullquoteWithoutDefaultMargins( array $attrs, string $block_content, array $expected ): void {
		$this->di_container->get( Email_Editor::class )->initialize();
		$rendering_context = new Rendering_Context( $this->di_container->get( Theme_Controller::class )->get_theme() );

		$rendered = ( new Pullquote() )->render(
			$block_content,
			array(
				'blockName' => 'core/pullquote',
				'attrs'     => $attrs,
			),
			$rendering_context
		);

		$this->assertStringNotContainsString( '<figure', $rendered );
		$this->assertStringNotContainsString( '<blockquote', $rendered );
		foreach ( $expected as $markup ) {
			$this->assertStringContainsString( $markup, $rendered );
		}
	}

	/**
	 * Pullquote cases, one per outcome.
	 *
	 * @return array<string, array{0: array, 1: string, 2: string[]}>
	 */
	public function pullquoteProvider(): array {
		return array(
			'centered like on the web, paragraph margins removed, citation kept' => array(
				array(),
				'<figure class="wp-block-pullquote"><blockquote><p>Quote text</p><cite>A. Writer</cite></blockquote></figure>',
				array(
					'text-align:center;" align="center"',
					'<p style="margin: 0;">Quote text</p>',
					'<cite style="display: block; margin: 16px 0 0 0;">A. Writer</cite>',
				),
			),
			'block borders kept'                         => array(
				array(
					'style' => array(
						'border' => array(
							'top'    => array(
								'color' => '#cf2e2e',
								'style' => 'solid',
								'width' => '3px',
							),
							'bottom' => array(
								'color' => '#cf2e2e',
								'style' => 'solid',
								'width' => '3px',
							),
						),
					),
				),
				'<figure class="wp-block-pullquote" style="border-top-color:#cf2e2e;border-top-style:solid;border-top-width:3px;border-bottom-color:#cf2e2e;border-bottom-style:solid;border-bottom-width:3px"><blockquote><p>Quote text</p></blockquote></figure>',
				array( 'style="border-top-color:#cf2e2e;border-top-style:solid;border-top-width:3px;border-bottom-color:#cf2e2e;border-bottom-style:solid;border-bottom-width:3px;border-collapse:separate;' ),
			),
			'left text alignment kept'                   => array(
				array( 'style' => array( 'typography' => array( 'textAlign' => 'left' ) ) ),
				'<figure class="wp-block-pullquote has-text-align-left"><blockquote><p>Quote text</p></blockquote></figure>',
				array( 'text-align:left;" align="left"' ),
			),
			'colors of a legacy solid color pullquote kept' => array(
				array(
					'customMainColor' => '#cf2e2e',
					'customTextColor' => '#ffffff',
					'className'       => 'is-style-solid-color',
				),
				'<figure class="wp-block-pullquote has-background is-style-solid-color" style="background-color:#cf2e2e"><blockquote class="has-text-color" style="color:#ffffff"><p>Quote text</p></blockquote></figure>',
				array( 'style="color:#ffffff;background-color:#cf2e2e;border-collapse:separate;' ),
			),
			'explicit zero padding kept'                 => array(
				array( 'style' => array( 'spacing' => array( 'padding' => '0' ) ) ),
				'<figure class="wp-block-pullquote" style="padding:0"><blockquote><p>Quote text</p></blockquote></figure>',
				array( 'class="email-block-pullquote-content" style="padding:0;text-align:center;"' ),
			),
			'explicit zero padding with a unit kept'     => array(
				array( 'style' => array( 'spacing' => array( 'padding' => '0px' ) ) ),
				'<figure class="wp-block-pullquote" style="padding:0px"><blockquote><p>Quote text</p></blockquote></figure>',
				array( 'class="email-block-pullquote-content" style="padding:0px;text-align:center;"' ),
			),
			'HTML anchor kept'                           => array(
				array( 'anchor' => 'quote' ),
				'<figure id="quote" class="wp-block-pullquote"><blockquote><p>Quote text</p></blockquote></figure>',
				array( 'id="quote" class="email-block-pullquote wp-block-pullquote"' ),
			),
			'floated block renders full width, centered' => array(
				array( 'align' => 'right' ),
				'<figure class="wp-block-pullquote alignright"><blockquote><p>Quote text</p></blockquote></figure>',
				array( 'class="email-block-pullquote wp-block-pullquote"', 'text-align:center;" align="center"' ),
			),
		);
	}
}
