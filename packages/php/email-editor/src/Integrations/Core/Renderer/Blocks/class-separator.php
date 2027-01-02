<?php
/**
 * This file is part of the WooCommerce Email Editor package
 *
 * @package Automattic\WooCommerce\EmailEditor
 */

declare( strict_types = 1 );
namespace Automattic\WooCommerce\EmailEditor\Integrations\Core\Renderer\Blocks;

use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Rendering_Context;
use Automattic\WooCommerce\EmailEditor\Engine\Renderer\Html2Text;
use Automattic\WooCommerce\EmailEditor\Integrations\Utils\Html_Processing_Helper;
use Automattic\WooCommerce\EmailEditor\Integrations\Utils\Styles_Helper;
use Automattic\WooCommerce\EmailEditor\Integrations\Utils\Table_Wrapper_Helper;

/**
 * Renders a separator block as a table, since email clients style <hr> inconsistently.
 */
class Separator extends Abstract_Block_Renderer {
	/**
	 * Widest the dots row may get, in px, so it fits a 320px phone screen after the email’s padding.
	 * The editor CSS in theme.json uses the same limit.
	 */
	private const MAX_DOTS_WIDTH = 240;

	/**
	 * Renders the block content.
	 *
	 * @param string            $block_content Block content.
	 * @param array             $parsed_block Parsed block.
	 * @param Rendering_Context $rendering_context Rendering context.
	 * @return string
	 */
	protected function render_content( string $block_content, array $parsed_block, Rendering_Context $rendering_context ): string {
		$attributes = $parsed_block['attrs'] ?? array();
		$classes    = explode( ' ', (string) ( $attributes['className'] ?? '' ) );
		$color      = $this->get_color( $attributes, $parsed_block['email_attrs'] ?? array(), $rendering_context );

		if ( in_array( 'is-style-dots', $classes, true ) ) {
			// Match the editor: dots are 1.5× the inherited text size, spaced 2em apart.
			$font_size = Styles_Helper::parse_value( Styles_Helper::get_static_font_size( (string) ( $parsed_block['email_attrs']['font-size'] ?? '' ) ) ?? '16px' );
			$dots_size = (int) round( 1.5 * $font_size );
			// The cell grows to fit its content, so cap the spacing to fit the column and a phone screen.
			// The row is 3 dots (counted as 1em each, a safe overestimate) plus 4 spacings.
			$max_width = min( self::MAX_DOTS_WIDTH, (int) Styles_Helper::parse_value( $parsed_block['email_attrs']['width'] ?? self::MAX_DOTS_WIDTH ) );
			$spacing   = max( 0, min( 2 * $dots_size, (int) floor( ( $max_width - 3 * $dots_size ) / 4 ) ) );
			return Table_Wrapper_Helper::render_table_wrapper(
				'&#183;&#183;&#183;',
				array(
					Html2Text::HR_ATTRIBUTE => '1',
					'align'                 => 'center',
					'width'                 => '100%',
				),
				array(
					'align' => 'center',
					'style' => "color:{$color};font-family:serif;font-size:{$dots_size}px;line-height:1;mso-line-height-rule:exactly;letter-spacing:{$spacing}px;padding-left:{$spacing}px;",
				)
			);
		}

		$is_wide = in_array( 'is-style-wide', $classes, true );
		return Table_Wrapper_Helper::render_table_wrapper(
			'&nbsp;',
			array(
				Html2Text::HR_ATTRIBUTE => '1',
				'align'                 => 'center',
				'width'                 => $is_wide ? '100%' : '100',
				// min-width stops the Gmail app from shrinking the table on mobile, as in the Text block.
				'style'                 => 'width:' . ( $is_wide ? '100%;min-width:100%' : '100px' ) . ';border-collapse:collapse;',
			),
			array(
				'style' => "border-top:2px solid {$color};font-size:0;line-height:0;height:0;mso-line-height-rule:exactly;",
			)
		);
	}

	/**
	 * Returns the separator color: the color picked in the editor, or the inherited text color.
	 *
	 * The editor stores the separator color as the background color.
	 *
	 * @param array             $attributes Block attributes.
	 * @param array             $email_attrs Email attributes.
	 * @param Rendering_Context $rendering_context Rendering context.
	 */
	private function get_color( array $attributes, array $email_attrs, Rendering_Context $rendering_context ): string {
		$styles = Styles_Helper::get_block_styles( $attributes, $rendering_context, array( 'background-color' ) );
		$color  = (string) ( $styles['declarations']['background-color'] ?? $email_attrs['color'] ?? '#000000' );

		// The opaque color postprocessor blends a see-through color, since Outlook can’t read alpha.
		return Html_Processing_Helper::sanitize_color( $color );
	}
}
