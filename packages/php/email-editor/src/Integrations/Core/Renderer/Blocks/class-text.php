<?php
/**
 * This file is part of the WooCommerce Email Editor package.
 *
 * @package Automattic\WooCommerce\EmailEditor
 */

declare( strict_types = 1 );
namespace Automattic\WooCommerce\EmailEditor\Integrations\Core\Renderer\Blocks;

use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Rendering_Context;
use Automattic\WooCommerce\EmailEditor\Integrations\Utils\Html_Processing_Helper;
use Automattic\WooCommerce\EmailEditor\Integrations\Utils\Styles_Helper;
use Automattic\WooCommerce\EmailEditor\Integrations\Utils\Table_Wrapper_Helper;

/**
 * This renderer covers the core/paragraph, core/heading, core/preformatted and core/site-title blocks.
 */
class Text extends Abstract_Block_Renderer {
	/**
	 * Renders the block content.
	 *
	 * @param string            $block_content Block content.
	 * @param array             $parsed_block Parsed block.
	 * @param Rendering_Context $rendering_context Rendering context.
	 * @return string
	 */
	protected function render_content( string $block_content, array $parsed_block, Rendering_Context $rendering_context ): string {
		// Do not render empty blocks.
		if ( empty( trim( wp_strip_all_tags( $block_content ) ) ) && ! $this->has_personalization_tag( $block_content ) ) {
			return '';
		}

		$block_content        = $this->adjustStyleAttribute( $block_content, ! empty( $parsed_block['attrs']['style']['background']['backgroundImage'] ) );
		$block_attributes     = wp_parse_args(
			$parsed_block['attrs'] ?? array(),
			array(
				'style' => array(),
			)
		);
		$html                 = new \WP_HTML_Tag_Processor( $block_content );
		$classes              = 'email-text-block';
		$alignment_from_class = null;
		if ( $html->next_tag() ) {
			/** @var string $block_classes */ // phpcs:ignore Generic.Commenting.DocComment.MissingShort -- used for phpstan
			$block_classes = $html->get_attribute( 'class' ) ?? '';
			$classes      .= ' ' . $block_classes;

			// Extract text alignment from has-text-align-* classes before they're potentially modified.
			$class_attr = (string) $block_classes;
			if ( false !== strpos( $class_attr, 'has-text-align-center' ) ) {
				$alignment_from_class = 'center';
			} elseif ( false !== strpos( $class_attr, 'has-text-align-right' ) ) {
				$alignment_from_class = 'right';
			} elseif ( false !== strpos( $class_attr, 'has-text-align-left' ) ) {
				$alignment_from_class = 'left';
			}

			// Remove the background and border classes because we render both on the wrapping table cell.
			Html_Processing_Helper::remove_wrapper_handled_classes( $html );
			$block_content = $html->get_updated_html();
		}

		$block_styles      = Styles_Helper::add_background_image_defaults(
			Styles_Helper::get_block_styles( $block_attributes, $rendering_context, array( 'spacing', 'border', 'background', 'background-color', 'color', 'typography' ) )
		);
		$additional_styles = array(
			'min-width'  => '100%', // prevent Gmail App from shrinking the table on mobile devices.
			'word-break' => 'break-word', // prevent long unbreakable words (e.g. URLs) from expanding the table and breaking the email layout.
		);

		// Add fallback text color when no custom text color or preset text color is set.
		if ( empty( $block_styles['declarations']['color'] ) ) {
			$email_styles               = $rendering_context->get_theme_styles();
			$additional_styles['color'] = $parsed_block['email_attrs']['color'] ?? $email_styles['color']['text'] ?? '#000000'; // Fallback for the text color.
		}

		// Use the font size inherited from a parent block (e.g. a Group) when the block sets none.
		if ( empty( $block_styles['declarations']['font-size'] ) && is_string( $parsed_block['email_attrs']['font-size'] ?? null ) ) {
			$inherited_font_size = Styles_Helper::get_static_font_size( $parsed_block['email_attrs']['font-size'] );
			if ( null !== $inherited_font_size ) {
				$additional_styles['font-size'] = $inherited_font_size;
			}
		}

		$additional_styles['text-align'] = $rendering_context->get_default_text_align();
		if ( ! empty( $parsed_block['attrs']['textAlign'] ) ) { // in this case, textAlign needs to be one of 'left', 'center', 'right'.
			$additional_styles['text-align'] = $rendering_context->resolve_text_align( $parsed_block['attrs']['textAlign'] );
		} elseif ( null !== $rendering_context->sanitize_text_align( $parsed_block['attrs']['align'] ?? null ) ) {
			$additional_styles['text-align'] = $rendering_context->resolve_text_align( $parsed_block['attrs']['align'] );
		} elseif ( null !== $alignment_from_class ) {
			$additional_styles['text-align'] = $alignment_from_class;
		}

		$block_styles = Styles_Helper::extend_block_styles( $block_styles, $additional_styles );

		$table_attrs = array(
			'style' => 'border-collapse: separate;', // Needed because of border radius.
			'width' => '100%',
		);

		$cell_attrs = array(
			'class' => $classes,
			'style' => $block_styles['css'],
			'align' => $additional_styles['text-align'],
		);

		return Table_Wrapper_Helper::render_table_wrapper( $block_content, $table_attrs, $cell_attrs );
	}

	/**
	 * Checks whether the content contains a personalization tag, e.g. <!--[woocommerce/customer-first-name]-->.
	 *
	 * @param string $block_content Block content.
	 */
	private function has_personalization_tag( string $block_content ): bool {
		$html = new \WP_HTML_Tag_Processor( $block_content );
		while ( $html->next_token() ) {
			if ( '#comment' === $html->get_token_type() && preg_match( '/^\[[a-zA-Z0-9\-\/]+(?:\s+.*)?\]$/s', trim( $html->get_modifiable_text() ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Removes from the block's inner element the styles that the wrapping table cell renders.
	 *
	 * @param string $block_content Block content.
	 * @param bool   $cell_has_image Whether the wrapping table cell renders a background image from the block attributes.
	 */
	private function adjustStyleAttribute( string $block_content, bool $cell_has_image ): string {
		$html = new \WP_HTML_Tag_Processor( $block_content );

		if ( $html->next_tag() ) {
			$element_style_value = $html->get_attribute( 'style' );
			$element_style       = isset( $element_style_value ) ? strval( $element_style_value ) : '';

			// Padding, margin, border and the background are rendered on the wrapping table cell, so they are
			// removed here; left here, a translucent background would paint twice. The inline background image
			// stays when the cell has none. Declarations are matched by property name, so a value that
			// contains one of these words (an image URL, say) is left alone.
			// The font size is kept as "inherit": the CSS inliner would otherwise add a default that overrides
			// the size on the table cell, and WordPress may write it as clamp(), which many email clients can't read.
			$kept_declarations = array();
			foreach ( $this->split_declarations( $element_style ) as $declaration ) {
				$property = strtolower( trim( (string) strstr( $declaration, ':', true ) ) );
				if ( $this->is_rendered_on_table_cell( $property, $cell_has_image ) ) {
					continue;
				}
				$kept_declarations[] = 'font-size' === $property ? 'font-size: inherit' : $declaration;
			}
			$trailing_semicolon = str_ends_with( rtrim( $element_style ), ';' ) ? ';' : '';
			$element_style      = $kept_declarations ? implode( ';', $kept_declarations ) . $trailing_semicolon : '';
			$html->set_attribute( 'style', $element_style );
			$block_content = $html->get_updated_html();
		}

		return $block_content;
	}

	/**
	 * Splits an inline style into declarations, ignoring semicolons inside quotes and brackets such as url(),
	 * escaped characters and comments.
	 *
	 * @param string $style Inline style.
	 * @return string[] Trimmed, non-empty declarations.
	 */
	private function split_declarations( string $style ): array {
		$declarations = array();
		$current      = '';
		$quote        = '';
		$depth        = 0;
		$length       = strlen( $style );
		for ( $i = 0; $i < $length; $i++ ) {
			$char = $style[ $i ];
			if ( '\\' === $char && $i + 1 < $length ) {
				$current .= $char . $style[ ++$i ];
				continue;
			}
			if ( '' !== $quote ) {
				if ( $char === $quote ) {
					$quote = '';
				}
			} elseif ( 0 === $depth && '/' === $char && '*' === ( $style[ $i + 1 ] ?? '' ) ) {
				$comment_end = strpos( $style, '*/', $i + 2 );
				$i           = false === $comment_end ? $length : $comment_end + 1;
				continue;
			} elseif ( '"' === $char || "'" === $char ) {
				$quote = $char;
			} elseif ( '(' === $char ) {
				++$depth;
			} elseif ( ')' === $char && $depth > 0 ) {
				--$depth;
			} elseif ( ';' === $char && 0 === $depth ) {
				$declarations[] = trim( $current );
				$current        = '';
				continue;
			}
			$current .= $char;
		}
		$declarations[] = trim( $current );

		return array_values(
			array_filter(
				$declarations,
				static function ( string $declaration ): bool {
					return '' !== $declaration;
				}
			)
		);
	}

	/**
	 * Whether the wrapping table cell renders this property, so the inner element must not repeat it.
	 *
	 * @param string $property       Lowercase property name.
	 * @param bool   $cell_has_image Whether the table cell renders a background image.
	 */
	private function is_rendered_on_table_cell( string $property, bool $cell_has_image ): bool {
		foreach ( array( 'padding', 'margin', 'border' ) as $prefix ) {
			if ( str_starts_with( $property, $prefix ) ) {
				return true;
			}
		}
		$background_properties = $cell_has_image
			? array( 'background-color', 'background-image', 'background-size', 'background-position', 'background-repeat', 'background-attachment' )
			: array( 'background-color' );

		return in_array( $property, $background_properties, true );
	}
}
