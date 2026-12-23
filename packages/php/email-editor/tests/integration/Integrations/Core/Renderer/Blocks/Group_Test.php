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
 * Integration test for Group class
 */
class Group_Test extends \Email_Editor_Integration_Test_Case {
	/**
	 * Group renderer instance
	 *
	 * @var Group
	 */
	private $group_renderer;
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
		$this->group_renderer    = new Group();
		$theme_controller        = $this->di_container->get( Theme_Controller::class );
		$this->rendering_context = new Rendering_Context( $theme_controller->get_theme() );
	}

	/**
	 * Renders a group with an optional background image size.
	 *
	 * @param string|null $size Background size saved on the block, or null for none.
	 * @return string
	 */
	private function render_group_with_background_image( ?string $size ): string {
		$background = array( 'backgroundImage' => array( 'url' => 'https://example.com/image.jpg' ) );
		if ( null !== $size ) {
			$background['backgroundSize'] = $size;
		}
		$parsed_group = array(
			'blockName'    => 'core/group',
			'attrs'        => array( 'style' => array( 'background' => $background ) ),
			'innerBlocks'  => array(),
			'innerHTML'    => '<div class="wp-block-group"></div>',
			'innerContent' => array( '<div class="wp-block-group"></div>' ),
		);
		return $this->group_renderer->render( '<div class="wp-block-group"></div>', $parsed_group, $this->rendering_context );
	}

	/**
	 * Test it keeps the contain background size
	 */
	public function testItKeepsContainBackgroundSize(): void {
		$rendered = $this->render_group_with_background_image( 'contain' );
		$this->assertStringContainsString( 'background-size:contain;', $rendered );
		$this->assertStringContainsString( 'background-position:50% 50%;', $rendered );
		$this->assertStringNotContainsString( 'background-size:cover', $rendered );
	}

	/**
	 * Test it keeps the tile (auto) background size
	 */
	public function testItKeepsTileBackgroundSize(): void {
		$rendered = $this->render_group_with_background_image( 'auto' );
		$this->assertStringContainsString( 'background-size:auto', $rendered );
		$this->assertStringNotContainsString( 'background-size:cover', $rendered );
	}

	/**
	 * Test it falls back to cover when no background size is saved
	 */
	public function testItFallsBackToCoverBackgroundSize(): void {
		$rendered = $this->render_group_with_background_image( null );
		$this->assertStringContainsString( 'background-size:cover', $rendered );
	}
}
