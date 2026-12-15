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
	 * 1) We need to remove padding because we render padding on wrapping table cell
	 * 2) We also need to replace font-size to avoid clamp() because clamp() is not supported in many email clients.
	 * The font size values is automatically converted to clamp() when WP site theme is configured to use fluid layouts.
	 * Currently (WP 6.5), there is no way to disable this behavior.
	 *
	 * @param string $block_content Block content.
	 * @param bool   $cell_has_image Whether the wrapping table cell renders a background image from the block attributes.
	 */
	private function adjustStyleAttribute( string $block_content, bool $cell_has_image ): string {
		$html = new \WP_HTML_Tag_Processor( $block_content );

		if ( $html->next_tag() ) {
			$element_style_value = $html->get_attribute( 'style' );
			$element_style       = isset( $element_style_value ) ? strval( $element_style_value ) : '';

			// Remove the background for the same reason we remove the background classes: the wrapping
			// table cell renders it from the block attributes, and left here it paints twice. Markup that
			// carries an inline background color without the matching attribute loses it, the same way
			// padding, margin, and border below already behave. An inline image stays when the cell has none.
			// The lookbehind keeps the match anchored to the start of a property name, so a longer
			// property that merely ends in "background-color" (a custom property, say) is not cut in
			// half, which would leave its prefix fused to the following declaration. Property names
			// are case-insensitive in CSS and a colon may be surrounded by whitespace, so both are
			// matched — unlike the class names below, which the CSS inliner matches case-sensitively.
			// This runs first, so the padding, margin and border patterns below never see an image URL.
			// A quoted URL is matched as a whole, because it may contain a semicolon.
			$background_properties = $cell_has_image ? 'color|image|size|position|repeat|attachment' : 'color';
			$element_style         = (string) preg_replace( '/(?<![a-z-])background-(?:' . $background_properties . ')\s*:\s*(?:"[^"]*"|\'[^\']*\'|[^;"\'])+;?/i', '', $element_style );

			// Padding may contain value like 10px or variable like var(--spacing-10).
			$element_style = (string) preg_replace( '/padding[^:]*:.?[0-9a-z-()]+;?/', '', $element_style );

			// Margin is not supported in email renderer, so we need to remove it.
			$element_style = (string) preg_replace( '/margin[^:]*:.?[0-9a-z-()]+;?/', '', $element_style );

			// Remove border styles. We apply border styles on the wrapping table cell.
			$element_style = (string) preg_replace( '/border[^:]*:.?[0-9a-z-()#]+;?/', '', $element_style );

			// We define the font-size on the wrapper element, but we need to keep font-size definition here
			// to prevent CSS Inliner from adding a default value and overriding the value set by user, which is on the wrapper element.
			// The value provided by WP uses clamp() function which is not supported in many email clients.
			$element_style = (string) preg_replace( '/font-size:[^;]+;?/', 'font-size: inherit;', $element_style );
			/** @var string $element_style */ // phpcs:ignore Generic.Commenting.DocComment.MissingShort -- used for phpstan
			$html->set_attribute( 'style', $element_style );
			$block_content = $html->get_updated_html();
		}

		return $block_content;
	}
}
