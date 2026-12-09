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

		$block_attributes = $parsed_block['attrs'] ?? array();
		$text_align       = $this->get_text_align( $block_attributes, $figure_classes, $rendering_context );
		$gap              = $rendering_context->get_theme_styles()['spacing']['blockGap'] ?? '16px';

		$table_styles = Styles_Helper::get_block_styles( $block_attributes, $rendering_context, array( 'border', 'background', 'background-color', 'color' ) );
		$table_styles = Styles_Helper::extend_block_styles(
			$table_styles,
			array(
				'border-collapse' => 'separate',
				'text-align'      => $text_align,
			)
		);

		$cell_styles = Styles_Helper::get_block_styles( $block_attributes, $rendering_context, array( 'padding', 'color', 'typography' ) );
		if ( empty( $block_attributes['style']['spacing']['padding'] ) ) {
			$has_background = ! empty( $table_styles['declarations']['background-color'] ) || ! empty( $table_styles['declarations']['background-image'] );
			$cell_styles    = Styles_Helper::extend_block_styles( $cell_styles, array( 'padding' => $has_background ? $gap : "{$gap} 0" ) );
		}
		$cell_styles = Styles_Helper::extend_block_styles( $cell_styles, array( 'text-align' => $text_align ) );

		$table_attrs = array(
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
