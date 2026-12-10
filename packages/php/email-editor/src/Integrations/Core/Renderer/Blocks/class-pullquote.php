<?php
/**
 * This file is part of the WooCommerce Email Editor package
 *
 * @package Automattic\WooCommerce\EmailEditor
 */

declare( strict_types = 1 );
namespace Automattic\WooCommerce\EmailEditor\Integrations\Core\Renderer\Blocks;

use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Rendering_Context;
use Automattic\WooCommerce\EmailEditor\Integrations\Utils\Dom_Document_Helper;
use Automattic\WooCommerce\EmailEditor\Integrations\Utils\Styles_Helper;
use Automattic\WooCommerce\EmailEditor\Integrations\Utils\Table_Wrapper_Helper;

/**
 * Renders a pullquote block as a full-width table, so mail apps don't add their default
 * `figure` and `blockquote` margins around it.
 */
class Pullquote extends Abstract_Block_Renderer {
	/**
	 * Renders the block content
	 *
	 * @param string            $block_content Block content.
	 * @param array             $parsed_block Parsed block.
	 * @param Rendering_Context $rendering_context Rendering context.
	 * @return string
	 */
	protected function render_content( string $block_content, array $parsed_block, Rendering_Context $rendering_context ): string {
		$dom_helper = new Dom_Document_Helper( $block_content );
		$blockquote = $dom_helper->find_element( 'blockquote' );
		if ( ! $blockquote ) {
			return $block_content;
		}

		$figure_classes = wp_parse_list( $dom_helper->get_attribute_value_by_tag_name( 'figure', 'class' ) ?? '' );
		// Align left or right floats the block on the web. Email has no float, so it renders full width.
		$figure_classes = array_diff( $figure_classes, array( 'alignleft', 'alignright' ) );

		$block_attributes = $this->migrate_legacy_colors( $parsed_block['attrs'] ?? array(), $figure_classes );
		$text_align       = $this->get_text_align( $block_attributes, $figure_classes, $rendering_context );
		$gap              = $rendering_context->get_theme_styles()['spacing']['blockGap'] ?? null;
		$gap              = is_string( $gap ) && '' !== $gap ? $gap : '16px';

		$table_styles = Styles_Helper::get_block_styles( $block_attributes, $rendering_context, array( 'border', 'background', 'background-color', 'color' ) );
		$table_styles = Styles_Helper::extend_block_styles(
			$table_styles,
			array(
				'border-collapse' => 'separate',
				'text-align'      => $text_align,
			)
		);

		$cell_styles = Styles_Helper::get_block_styles( $block_attributes, $rendering_context, array( 'padding', 'color', 'typography' ) );
		$padding     = $block_attributes['style']['spacing']['padding'] ?? null;
		if ( null === $padding || '' === $padding || array() === $padding ) {
			$has_background = ! empty( $table_styles['declarations']['background-color'] ) || ! empty( $table_styles['declarations']['background-image'] );
			$cell_styles    = Styles_Helper::extend_block_styles( $cell_styles, array( 'padding' => $has_background ? $gap : "{$gap} 0" ) );
		}
		$cell_styles = Styles_Helper::extend_block_styles( $cell_styles, array( 'text-align' => $text_align ) );

		$figure = new \WP_HTML_Tag_Processor( $block_content );
		$anchor = $figure->next_tag( array( 'tag_name' => 'figure' ) ) ? $figure->get_attribute( 'id' ) : null;

		$table_attrs = array(
			'id'    => is_string( $anchor ) ? $anchor : '',
			'class' => trim( 'email-block-pullquote ' . implode( ' ', $figure_classes ) ),
			'style' => $table_styles['css'],
			'width' => '100%',
		);

		$cell_attrs = array(
			'class' => 'email-block-pullquote-content',
			'style' => $cell_styles['css'],
			'align' => $text_align,
			'width' => '100%',
		);

		return Table_Wrapper_Helper::render_table_wrapper(
			$this->remove_text_margins( $dom_helper->get_element_inner_html( $blockquote ), $gap ),
			$table_attrs,
			$cell_attrs
		);
	}

	/**
	 * Moves the colors of pullquotes saved before color block supports into the attributes they use now,
	 * the same way the editor's block deprecation does. The main color is the background of the
	 * solid color style and the border color otherwise.
	 *
	 * @param array    $block_attributes Block attributes.
	 * @param string[] $figure_classes Classes of the block's figure.
	 * @return array
	 */
	private function migrate_legacy_colors( array $block_attributes, array $figure_classes ): array {
		$is_solid_color = in_array( 'is-style-solid-color', $figure_classes, true );
		$main_color     = $block_attributes['mainColor'] ?? null;
		if ( is_string( $main_color ) && '' !== $main_color ) {
			$block_attributes[ $is_solid_color ? 'backgroundColor' : 'borderColor' ] ??= $main_color;
		}

		$legacy_style      = array();
		$custom_main_color = $block_attributes['customMainColor'] ?? null;
		if ( is_string( $custom_main_color ) && '' !== $custom_main_color ) {
			$legacy_style = $is_solid_color
				? array( 'color' => array( 'background' => $custom_main_color ) )
				: array( 'border' => array( 'color' => $custom_main_color ) );
		}
		$custom_text_color = $block_attributes['customTextColor'] ?? null;
		if ( is_string( $custom_text_color ) && '' !== $custom_text_color ) {
			$legacy_style['color']['text'] = $custom_text_color;
		}

		// The block's current style wins over the legacy colors.
		$style                     = $block_attributes['style'] ?? array();
		$block_attributes['style'] = array_replace_recursive( $legacy_style, is_array( $style ) ? $style : array() );

		return $block_attributes;
	}

	/**
	 * Gets the text alignment: the block's own setting, then its alignment class, then center like on the web.
	 *
	 * @param array             $block_attributes Block attributes.
	 * @param string[]          $figure_classes Classes of the block's figure.
	 * @param Rendering_Context $rendering_context Rendering context.
	 * @return string
	 */
	private function get_text_align( array $block_attributes, array $figure_classes, Rendering_Context $rendering_context ): string {
		$text_align = $rendering_context->sanitize_text_align( $block_attributes['style']['typography']['textAlign'] ?? null )
			?? $rendering_context->sanitize_text_align( $block_attributes['textAlign'] ?? null );
		if ( null !== $text_align ) {
			return $text_align;
		}

		foreach ( $figure_classes as $class_name ) {
			if ( 0 === strpos( $class_name, 'has-text-align-' ) ) {
				$text_align = $rendering_context->sanitize_text_align( substr( $class_name, strlen( 'has-text-align-' ) ) );
				if ( null !== $text_align ) {
					return $text_align;
				}
			}
		}

		return 'center';
	}

	/**
	 * Replaces mail apps' default paragraph margins with the block gap between paragraphs and before the citation.
	 *
	 * @param string $content Inner HTML of the blockquote.
	 * @param string $gap Block gap.
	 * @return string
	 */
	private function remove_text_margins( string $content, string $gap ): string {
		$processor = new \WP_HTML_Tag_Processor( $content );
		$is_first  = true;
		while ( $processor->next_tag() ) {
			$tag_name = $processor->get_tag();
			if ( 'P' !== $tag_name && 'CITE' !== $tag_name ) {
				continue;
			}

			$margin = $is_first ? '0' : "{$gap} 0 0 0";
			$style  = 'CITE' === $tag_name ? "display: block; margin: {$margin};" : "margin: {$margin};";
			$own    = $processor->get_attribute( 'style' );
			$processor->set_attribute( 'style', is_string( $own ) && '' !== $own ? $style . ' ' . $own : $style );
			$is_first = false;
		}

		return $processor->get_updated_html();
	}
}
