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
use Automattic\WooCommerce\EmailEditor\Integrations\Utils\Html_Processing_Helper;
use Automattic\WooCommerce\EmailEditor\Integrations\Utils\Styles_Helper;

/**
 * Video block renderer.
 * Renders core/video blocks, and the video embeds and VideoPress blocks that reuse it,
 * as the video's poster with a play button linking to the video.
 */
class Video extends Cover {
	/**
	 * Aspect ratio (width / height) used when the video's own is unknown.
	 */
	private const DEFAULT_ASPECT_RATIO = 16 / 9;

	/**
	 * Narrowest aspect ratio (width / height) the box follows, so a tall video can't make a huge box.
	 */
	private const MIN_ASPECT_RATIO = 0.5;

	/**
	 * Widest aspect ratio (width / height) the box follows, so a wide video can't make a sliver.
	 */
	private const MAX_ASPECT_RATIO = 4.0;

	/**
	 * Background of the box for a video without a poster: a dark gray that reads as a video player on light and dark emails.
	 */
	private const NO_POSTER_BACKGROUND = '#1e1e1e';

	/**
	 * Renders the video's poster at its own aspect ratio with a play button over it.
	 *
	 * @param string            $block_content Block content.
	 * @param array             $parsed_block Parsed block.
	 * @param Rendering_Context $rendering_context Rendering context.
	 * @return string
	 */
	protected function render_content( string $block_content, array $parsed_block, Rendering_Context $rendering_context ): string {
		$block_attrs = $parsed_block['attrs'] ?? array();

		$poster_url = $this->extract_poster_url( $block_attrs, $parsed_block['innerHTML'] ?? $block_content );

		// Extract video URL: 1) From attrs (e.g., passed by Embed renderer), 2) From content, 3) Post permalink.
		$video_url = $block_attrs['videoUrl'] ?? '';
		if ( empty( $video_url ) || ! is_string( $video_url ) ) {
			$video_url = $this->extract_video_url( $parsed_block['innerHTML'] ?? '' );
		}
		$link_url = ! empty( $video_url ) ? $video_url : $this->get_current_post_url();

		// Without a poster, the box only has the play button to show, which is no use without a link.
		if ( '' === $poster_url && '' === $link_url ) {
			return '';
		}

		$aspect_ratio = $this->get_aspect_ratio( $block_attrs );
		$aspect_ratio = $aspect_ratio > 0 ? max( self::MIN_ASPECT_RATIO, min( self::MAX_ASPECT_RATIO, $aspect_ratio ) ) : self::DEFAULT_ASPECT_RATIO;

		$cell_styles = Styles_Helper::get_block_styles( $block_attrs, $rendering_context, array( 'padding', 'border' ) );

		return sprintf(
			'<table role="presentation" class="email-block-video" border="0" cellpadding="0" cellspacing="0" width="100%%" style="width:100%%;border-collapse:collapse;"><tr><td align="center" style="%s">%s</td></tr></table>',
			esc_attr( $cell_styles['css'] ),
			$this->build_poster_box( $poster_url, $link_url, $aspect_ratio, $this->get_content_width( $parsed_block, $rendering_context ) )
		);
	}

	/**
	 * The poster box: the poster as the background of a cell whose height follows the video's aspect ratio
	 * at any width, with the play button centered in it; without a poster, a plain dark background.
	 * Email clients can't position one element over another, so the cell's height comes from two transparent
	 * spacer images of a fixed 1:32 shape whose width is a percentage of the cell. Outlook for Windows ignores
	 * CSS backgrounds and percentage image widths, so it gets a VML fill of the box over a fixed-height cell.
	 *
	 * @param string $poster_url Poster URL, or '' for none.
	 * @param string $link_url URL the play button links to, or '' for none.
	 * @param float  $aspect_ratio Video aspect ratio (width / height); the poster is cropped to it.
	 * @param int    $block_width Width in px inside the block's padding and border.
	 * @return string Poster box HTML.
	 */
	private function build_poster_box( string $poster_url, string $link_url, float $aspect_ratio, int $block_width ): string {
		$box_share  = $this->get_box_share( $aspect_ratio );
		$box_width  = (int) round( $block_width * $box_share );
		$box_height = (int) round( $box_width / $aspect_ratio );

		// The icon is 48px, smaller in a box too short for it, which it would otherwise stretch taller than its ratio.
		$icon_size = max( 16, min( 48, (int) floor( $box_height * 0.6 ) ) );
		$play_icon = sprintf(
			'<img src="%1$s" width="%3$d" height="%3$d" alt="%2$s" style="display:inline-block;width:%3$dpx;height:%3$dpx;border:0;vertical-align:middle;" />',
			esc_url( $this->get_play_icon_url() ),
			// translators: Alt text for video play button icon.
			esc_attr( __( 'Play', 'woocommerce' ) ),
			$icon_size
		);

		// A 1:32 spacer at 3.125 / ratio percent of the box width is as tall as the box should be.
		// The second one keeps the play icon centered between them. Thin spacers leave the icon room in narrow boxes.
		$spacer = sprintf(
			'<img src="%s" width="%d" height="%d" alt="" style="display:inline-block;width:%s%%;height:auto;border:0;vertical-align:middle;" />',
			esc_url( $this->get_spacer_url() ),
			(int) round( $box_height / 32 ),
			$box_height,
			$this->format_percentage( 3.125 / $aspect_ratio )
		);

		$fluid_content   = $this->link_play_button( $spacer . $play_icon . $spacer, $link_url, 'display:block;' );
		$outlook_content = sprintf(
			'<table role="presentation" border="0" cellpadding="0" cellspacing="0" width="%1$d"><tr><td height="%2$d" align="center" valign="middle" style="height:%2$dpx;">%3$s</td></tr></table>',
			$box_width,
			$box_height,
			$this->link_play_button( $play_icon, $link_url, '' )
		);

		$cell_style = 'text-align:center;font-size:0;line-height:0;white-space:nowrap;';
		if ( '' !== $poster_url ) {
			$background_attrs = sprintf( ' background="%s"', esc_url( $poster_url ) );
			$cell_style       = 'background-image:url("' . esc_url_raw( $poster_url ) . '");background-size:cover;background-position:center;background-repeat:no-repeat;' . $cell_style;
			$outlook_fill     = sprintf( 'fill="true" stroke="false" style="width:%dpx;height:%dpx;"><v:fill type="frame" aspect="atleast" origin="0.5,0.5" position="0.5,0.5" src="%s" />', $box_width, $box_height, esc_url( $poster_url ) );
		} else {
			$background_attrs = ' bgcolor="' . self::NO_POSTER_BACKGROUND . '"';
			$cell_style       = 'background-color:' . self::NO_POSTER_BACKGROUND . ';' . $cell_style;
			$outlook_fill     = sprintf( 'fill="true" fillcolor="%s" stroke="false" style="width:%dpx;height:%dpx;">', self::NO_POSTER_BACKGROUND, $box_width, $box_height );
		}

		return sprintf(
			'<!--[if mso]><v:rect xmlns:v="urn:schemas-microsoft-com:vml" %1$s<v:textbox inset="0,0,0,0"><![endif]-->'
			. '<table role="presentation" border="0" cellpadding="0" cellspacing="0" width="%2$d" style="width:%3$s%%;border-collapse:collapse;margin:0 auto;"><tr>'
			. '<td align="center" valign="middle"%4$s style="%5$s"><!--[if !mso]><!-->%6$s<!--<![endif]--><!--[if mso]>%7$s<![endif]--></td>'
			. '</tr></table>'
			. '<!--[if mso]></v:textbox></v:rect><![endif]-->',
			$outlook_fill,
			$box_width,
			$this->format_percentage( $box_share * 100 ),
			$background_attrs,
			esc_attr( $cell_style ),
			$fluid_content,
			$outlook_content
		);
	}

	/**
	 * Share of the block width the poster box takes. A portrait video's box is narrowed
	 * so it is never taller than the block is wide; return 1.0 to give it the full width.
	 *
	 * @param float $aspect_ratio Video aspect ratio (width / height).
	 * @return float Share of the block width, from 0.5 to 1.
	 */
	private function get_box_share( float $aspect_ratio ): float {
		return min( 1.0, $aspect_ratio );
	}

	/**
	 * Format a CSS percentage value with a "." decimal point whatever the locale, and up to 4 decimals.
	 *
	 * @param float $value Percentage.
	 * @return string Formatted number, without the % sign.
	 */
	private function format_percentage( float $value ): string {
		return rtrim( rtrim( number_format( $value, 4, '.', '' ), '0' ), '.' );
	}

	/**
	 * Wrap play button content in a link to the video, when there is one.
	 *
	 * @param string $content Content to wrap.
	 * @param string $link_url URL to link to, or '' for none.
	 * @param string $style Extra link styles.
	 * @return string Linked content, or the content as is.
	 */
	private function link_play_button( string $content, string $link_url, string $style ): string {
		if ( empty( $link_url ) ) {
			return $content;
		}

		return sprintf(
			'<a href="%s" target="_blank" rel="noopener noreferrer nofollow" style="%stext-decoration:none;">%s</a>',
			esc_url( $link_url ),
			esc_attr( $style ),
			$content
		);
	}

	/**
	 * The width in px inside the block's padding and border: its width in the email (e.g. narrower in a column),
	 * which includes them, else the layout width.
	 *
	 * @param array             $parsed_block Parsed block.
	 * @param Rendering_Context $rendering_context Rendering context.
	 * @return int Width in px.
	 */
	private function get_content_width( array $parsed_block, Rendering_Context $rendering_context ): int {
		$block_width = $parsed_block['email_attrs']['width'] ?? '';
		if ( ! is_string( $block_width ) || ! preg_match( '/^\d+(?:\.\d+)?px$/', $block_width ) ) {
			$block_width = $rendering_context->get_layout_width_without_padding();
		}

		$width = Styles_Helper::parse_value( $block_width );
		return max( 1, (int) ( $width - Styles_Helper::get_horizontal_box_width( $parsed_block['attrs'] ?? array(), $width, $rendering_context ) ) );
	}

	/**
	 * Extract the poster URL: the `poster` attribute when a caller or VideoPress saves it in the block comment,
	 * else the `poster` attribute of the `<video>` tag, which is where core/video saves it.
	 * Returns raw URL - escaping should happen at the final output context.
	 *
	 * @param array  $block_attrs Block attributes.
	 * @param string $block_html The block's saved HTML.
	 * @return string Poster URL or empty string.
	 */
	private function extract_poster_url( array $block_attrs, string $block_html ): string {
		$poster = $block_attrs['poster'] ?? '';
		if ( ! is_string( $poster ) || '' === $poster ) {
			$html   = new \WP_HTML_Tag_Processor( $block_html );
			$poster = $html->next_tag( array( 'tag_name' => 'video' ) ) ? $html->get_attribute( 'poster' ) : '';
		}

		// Use esc_url_raw() to sanitize without HTML entity encoding.
		return is_string( $poster ) && '' !== $poster ? esc_url_raw( $poster ) : '';
	}

	/**
	 * Extract video URL from block content.
	 *
	 * @param string $block_content Block content HTML.
	 * @return string Video URL or empty string.
	 */
	private function extract_video_url( string $block_content ): string {
		// Use Dom_Document_Helper for robust HTML parsing.
		$dom_helper = new Dom_Document_Helper( $block_content );

		// Find the wp-block-embed__wrapper div.
		$wrapper_element = $dom_helper->find_element( 'div' );
		if ( ! $wrapper_element ) {
			return '';
		}

		// Check if this div has the correct class.
		$class_attr = $dom_helper->get_attribute_value( $wrapper_element, 'class' );
		if ( strpos( $class_attr, 'wp-block-embed__wrapper' ) === false ) {
			return '';
		}

		// Get the inner HTML content from the wrapper div.
		$inner_html = $dom_helper->get_element_inner_html( $wrapper_element );

		// Look for HTTP/HTTPS URLs in the inner HTML content.
		$url = Html_Processing_Helper::extract_url_from_text( $inner_html );
		if ( ! empty( $url ) ) {

			// Decode HTML entities and validate URL.
			$url = html_entity_decode( $url, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

			// Validate the URL.
			if ( filter_var( $url, FILTER_VALIDATE_URL ) && wp_http_validate_url( $url ) ) {
				return $url;
			}
		}

		return '';
	}

	/**
	 * The video's aspect ratio (width / height): the `aspectRatio` attribute a caller passes,
	 * else the dimensions of the video attachment. 0 when neither is known.
	 *
	 * @param array $block_attrs Block attributes.
	 * @return float Aspect ratio, or 0.
	 */
	private function get_aspect_ratio( array $block_attrs ): float {
		$aspect_ratio = $this->parse_aspect_ratio( $block_attrs['aspectRatio'] ?? null );
		if ( $aspect_ratio > 0 || empty( $block_attrs['id'] ) || ! is_numeric( $block_attrs['id'] ) ) {
			return $aspect_ratio;
		}

		$metadata = wp_get_attachment_metadata( (int) $block_attrs['id'] );
		if ( ! is_array( $metadata ) || empty( $metadata['width'] ) || empty( $metadata['height'] ) || ! is_numeric( $metadata['width'] ) || ! is_numeric( $metadata['height'] ) ) {
			return 0.0;
		}

		return $this->parse_aspect_ratio( $metadata['width'] . '/' . $metadata['height'] );
	}

	/**
	 * Parse an aspect ratio given as a number (1.7778) or as "width/height" or "width:height" (16/9).
	 *
	 * @param mixed $value Aspect ratio value.
	 * @return float Aspect ratio, or 0 when the value isn't a positive ratio.
	 */
	private function parse_aspect_ratio( $value ): float {
		if ( is_int( $value ) || is_float( $value ) ) {
			$aspect_ratio = (float) $value;
		} elseif ( is_string( $value ) && preg_match( '#^\s*(\d+(?:\.\d+)?)\s*(?:[/:]\s*(\d+(?:\.\d+)?)\s*)?$#', $value, $matches ) ) {
			$denominator  = isset( $matches[2] ) ? (float) $matches[2] : 1.0;
			$aspect_ratio = $denominator > 0 ? (float) $matches[1] / $denominator : 0.0;
		} else {
			return 0.0;
		}

		return is_finite( $aspect_ratio ) && $aspect_ratio > 0 ? $aspect_ratio : 0.0;
	}

	/**
	 * Get the URL for the play button icon.
	 *
	 * @return string Play button icon URL.
	 */
	private function get_play_icon_url(): string {
		$file_name = '/icons/video/play2x.png';
		return plugins_url( $file_name, __FILE__ );
	}

	/**
	 * Get the URL for the transparent 1:32 spacer image that sets the poster box height.
	 *
	 * @return string Spacer image URL.
	 */
	private function get_spacer_url(): string {
		return plugins_url( '/icons/video/spacer-1x32.png', __FILE__ );
	}

	/**
	 * Get the current post permalink with security validation.
	 *
	 * @return string Post permalink or empty string if invalid.
	 */
	private function get_current_post_url(): string {
		global $post;

		if ( ! $post instanceof \WP_Post ) {
			return '';
		}

		$permalink = get_permalink( $post->ID );
		if ( empty( $permalink ) ) {
			return '';
		}

		// Validate URL type and format (following audio block pattern).
		if ( strpos( $permalink, 'https://' ) !== 0 && strpos( $permalink, 'http://' ) !== 0 ) {
			// Reject non-HTTP protocols for security.
			return '';
		}

		// For all HTTP(S) URLs, validate with wp_http_validate_url.
		if ( ! wp_http_validate_url( $permalink ) ) {
			return '';
		}

		return $permalink;
	}
}
