<?php
/**
 * This file is part of the WooCommerce Email Editor package.
 *
 * @package Automattic\WooCommerce\EmailEditor
 */

declare(strict_types = 1);
namespace Automattic\WooCommerce\EmailEditor\Engine\Renderer;

use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Content_Renderer;
use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Css_Selector_Normalizer;
use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Process_Manager;
use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Rendering_Context;
use Automattic\WooCommerce\EmailEditor\Engine\Templates\Templates;
use Automattic\WooCommerce\EmailEditor\Engine\Theme_Controller;
use Automattic\WooCommerce\EmailEditor\Engine\Theme_Json_Cache;
use Automattic\WooCommerce\EmailEditor\Engine\PersonalizationTags\Personalization_Tags_Registry;
use Automattic\WooCommerce\EmailEditor\Engine\Personalizer;
use Automattic\WooCommerce\EmailEditor\TemplateNotFoundException;
use Automattic\WooCommerce\EmailEditor\Integrations\Utils\Styles_Helper;
use WP_Style_Engine;

/**
 * Class Renderer
 */
class Renderer {
	/**
	 * Theme controller
	 *
	 * @var Theme_Controller
	 */
	private Theme_Controller $theme_controller;

	/**
	 * Content renderer
	 *
	 * @var Content_Renderer
	 */
	private Content_Renderer $content_renderer;

	/**
	 * Templates
	 *
	 * @var Templates
	 */
	private Templates $templates;

	/**
	 * Css inliner
	 *
	 * @var Css_Inliner
	 */
	private Css_Inliner $css_inliner;

	/**
	 * Process manager
	 *
	 * @var Process_Manager
	 */
	private Process_Manager $process_manager;

	/**
	 * Map of placeholders to full HTML comment tags for restoration.
	 *
	 * @var array
	 */
	private array $personalization_tag_placeholders = array();

	const TEMPLATE_FILE        = 'template-canvas.php';
	const TEMPLATE_STYLES_FILE = 'template-canvas.css';


	/**
	 * Renderer constructor.
	 *
	 * @param Content_Renderer              $content_renderer Content renderer.
	 * @param Templates                     $templates Templates.
	 * @param Css_Inliner                   $css_inliner CSS Inliner.
	 * @param Theme_Controller              $theme_controller Theme controller.
	 * @param Personalization_Tags_Registry $personalization_tags_registry Personalization tags registry. No longer used.
	 * @param Process_Manager               $process_manager Process manager.
	 */
	public function __construct(
		Content_Renderer $content_renderer,
		Templates $templates,
		Css_Inliner $css_inliner,
		Theme_Controller $theme_controller,
		Personalization_Tags_Registry $personalization_tags_registry,
		Process_Manager $process_manager
	) {
		$this->content_renderer = $content_renderer;
		$this->templates        = $templates;
		$this->theme_controller = $theme_controller;
		$this->css_inliner      = $css_inliner;
		$this->process_manager  = $process_manager;
		// The registry is no longer needed, but integrators construct the Renderer directly, so the signature stays.
		unset( $personalization_tags_registry );
	}

	/**
	 * Renders the email template
	 *
	 * To render block markup that has no backing post (e.g. file-based
	 * templates), use {@see self::render_from_content()} instead.
	 *
	 * @param \WP_Post $post Post object.
	 * @param string   $subject Email subject.
	 * @param string   $pre_header An email preheader or preview text is the short snippet of text that follows the subject line in an inbox. See https://kb.mailpoet.com/article/418-preview-text.
	 * @param string   $language Email language.
	 * @param string   $meta_robots Optional string. Can be left empty for sending, but you can provide a value (e.g. noindex, nofollow) when you want to display email html in a browser.
	 * @param string   $template_slug Optional block template slug used for cases when email doesn't have associated template.
	 * @return array
	 * @throws TemplateNotFoundException When the block template does not exist.
	 */
	public function render( \WP_Post $post, string $subject, string $pre_header, string $language, string $meta_robots = '', string $template_slug = '' ): array {
		if ( ! $template_slug ) {
			$template_slug = get_page_template_slug( $post ) ? get_page_template_slug( $post ) : 'email-general';
		}
		$template = $this->templates->get_block_template( $template_slug );
		if ( ! $template instanceof \WP_Block_Template ) {
			throw TemplateNotFoundException::create()
				->withMessage( sprintf( 'Email template "%s" not found.', $template_slug ) )
				->withTemplateSlug( $template_slug );
		}

		$previous_rendering_context = $this->content_renderer->get_current_rendering_context();
		$allows_color_functions     = Styles_Helper::start_allowing_color_functions();
		try {
			$this->theme_controller->begin_render_cache();
			$rendering_context = $this->content_renderer->create_rendering_context( $language, $post, $template );
			$this->content_renderer->set_rendering_context( $rendering_context );
			$email_styles   = $this->theme_controller->get_styles();
			$content_result = $this->content_renderer->render_without_css_inline( $post, $template );
			$template_html  = $content_result['html'];
			$content_styles = $content_result['styles'];
			$layout         = $this->theme_controller->get_layout_settings();

			ob_start();
			include self::TEMPLATE_FILE;
			$rendered_template = (string) ob_get_clean();

			$template_styles  =
			WP_Style_Engine::compile_css(
				array(
					'background-color' => $email_styles['color']['background'] ?? 'inherit',
					'color'            => $email_styles['color']['text'] ?? 'inherit',
					'padding-top'      => $email_styles['spacing']['padding']['top'] ?? '0px',
					'padding-bottom'   => $email_styles['spacing']['padding']['bottom'] ?? '0px',
					'font-family'      => $email_styles['typography']['fontFamily'] ?? 'inherit',
					'font-weight'      => $email_styles['typography']['fontWeight'] ?? 'inherit',
					'font-style'       => $email_styles['typography']['fontStyle'] ?? 'inherit',
					'letter-spacing'   => $email_styles['typography']['letterSpacing'] ?? 'normal',
					'line-height'      => $email_styles['typography']['lineHeight'] ?? '1.5',
					'font-size'        => $email_styles['typography']['fontSize'] ?? 'inherit',
					'direction'        => $rendering_context->get_text_direction(),
					'text-align'       => $rendering_context->get_default_text_align(),
				),
				'body, .email_layout_wrapper'
			);
			$template_styles .= WP_Style_Engine::compile_css(
				array(
					'direction'  => $rendering_context->get_text_direction(),
					'text-align' => $rendering_context->get_default_text_align(),
				),
				'.email_content_wrapper, .email_preheader'
			);
			$template_styles .= '.email_layout_wrapper { box-sizing: border-box;}';
			$template_styles .= file_get_contents( __DIR__ . '/' . self::TEMPLATE_STYLES_FILE );
			$template_styles  = Css_Selector_Normalizer::normalize( wp_strip_all_tags( (string) apply_filters( 'woocommerce_email_renderer_styles', $template_styles, $post ) ) );

			// Single CSS inlining pass: combine content and template styles, then inline all at once.
			$all_styles        = '<style>' . $template_styles . $content_styles . '</style>';
			$rendered_template = $this->inline_css_styles( $all_styles . $rendered_template );

			// Postprocess after CSS inlining (border normalization, CSS variable replacement, etc.).
			$rendered_template = $this->process_manager->postprocess( $rendered_template );
			$rendered_template = $this->apply_html_attributes( $rendered_template, $rendering_context );

			// This is a workaround to support link :hover in some clients. Ideally we would remove the ability to set :hover
			// however this is not possible using the color panel from Gutenberg.
			if ( isset( $email_styles['elements']['link'][':hover']['color']['text'] ) ) {
				$rendered_template = str_replace( '<!-- Forced Styles -->', '<style>a:hover { color: ' . esc_attr( $email_styles['elements']['link'][':hover']['color']['text'] ) . ' !important; }</style>', $rendered_template );
			}

			return array(
				'html' => $rendered_template,
				'text' => $this->render_text_version( $rendered_template ),
			);
		} finally {
			$this->theme_controller->end_render_cache();
			if ( $allows_color_functions ) {
				Styles_Helper::stop_allowing_color_functions();
			}
			$this->content_renderer->restore_rendering_context( $previous_rendering_context );
			if ( is_multisite() && ms_is_switched() ) {
				Theme_Json_Cache::clean_on_next_blog_switch();
			}
		}
	}

	/**
	 * Renders block markup that has no backing post.
	 *
	 * Use this for content that only exists outside the database. A synthetic
	 * post (ID 0) is built internally, and because there is no post to carry
	 * a template association, the block template slug must always be provided.
	 *
	 * @param string $content       Block HTML markup to render.
	 * @param string $template_slug Block template slug to render the content with.
	 * @param string $subject Email subject.
	 * @param string $pre_header An email preheader or preview text is the short snippet of text that follows the subject line in an inbox. See https://kb.mailpoet.com/article/418-preview-text.
	 * @param string $language Email language.
	 * @param string $meta_robots Optional string. Can be left empty for sending, but you can provide a value (e.g. noindex, nofollow) when you want to display email html in a browser.
	 * @return array
	 * @throws TemplateNotFoundException When the block template does not exist.
	 *
	 * @since 2.16.0
	 */
	public function render_from_content( string $content, string $template_slug, string $subject, string $pre_header, string $language = 'en', string $meta_robots = '' ): array {
		$synthetic_post = new \WP_Post(
			(object) array(
				'ID'           => 0,
				'post_status'  => 'publish',
				'post_content' => $content,
			)
		);

		return $this->render( $synthetic_post, $subject, $pre_header, $language, $meta_robots, $template_slug );
	}

	/**
	 * Inlines CSS styles into the HTML
	 *
	 * @param string $template HTML template.
	 * @return string
	 */
	private function inline_css_styles( $template ) {
		return $this->css_inliner->from_html( $template )->inline_css()->render();
	}

	/**
	 * Apply document-level language and direction attributes after CSS inlining.
	 *
	 * @param string            $template HTML template.
	 * @param Rendering_Context $rendering_context Rendering context.
	 * @return string
	 */
	private function apply_html_attributes( string $template, Rendering_Context $rendering_context ): string {
		$processor = new \WP_HTML_Tag_Processor( $template );
		if ( ! $processor->next_tag( array( 'tag_name' => 'html' ) ) ) {
			return $template;
		}

		$language = $rendering_context->get_language();
		if ( $language ) {
			$processor->set_attribute( 'lang', str_replace( '_', '-', $language ) );
		}
		$processor->set_attribute( 'dir', $rendering_context->get_text_direction() );

		return $processor->get_updated_html();
	}

	/**
	 * Renders the text version of the email template.
	 *
	 * @param string $template HTML template.
	 * @return string
	 */
	private function render_text_version( $template ) {
		$template = ( mb_detect_encoding( $template, 'UTF-8', true ) ) ? $template : mb_convert_encoding( $template, 'UTF-8', mb_list_encodings() );

		// Ensure template is a string before processing.
		if ( ! is_string( $template ) ) {
			return '';
		}

		// Preserve personalization tags by temporarily replacing them with unique placeholders.
		$template = $this->preserve_personalization_tags( $template );

		$result = Html2Text::convert(
			(string) $template,
			array(
				'ignore_errors'    => true,
				'mark_bold'        => true,
				'tag_link_targets' => true,
			)
		);
		if ( ! $result ) {
			return '';
		}

		// Restore personalization tags from placeholders.
		$result = $this->restore_personalization_tags( $result );

		return $result;
	}

	/**
	 * Preserves personalization tags by replacing them with unique placeholders (not inside comments).
	 *
	 * @param string $template HTML template.
	 * @return string
	 */
	private function preserve_personalization_tags( string $template ): string {
		$this->personalization_tag_placeholders = array();
		$counter                                = 0;

		// Match every comment that looks like a personalization tag, registered or not: a plugin may
		// register its tags only before personalizing, and Html2Text would drop the comment.
		$template = preg_replace_callback(
			'/<!--\[[a-zA-Z0-9\-\/]+' . Personalizer::TAG_ARGUMENTS_PATTERN . '\]-->/',
			function ( $matches ) use ( &$counter ) {
				$placeholder = 'PERSONALIZATION_TAG_PLACEHOLDER_' . $counter;
				$this->personalization_tag_placeholders[ $placeholder ] = $matches[0];
				++$counter;
				return $placeholder;
			},
			$template
		);

		return $template ?? '';
	}

	/**
	 * Restores personalization tags from placeholders
	 *
	 * @param string $text Text content.
	 * @return string
	 */
	private function restore_personalization_tags( string $text ): string {
		if ( empty( $this->personalization_tag_placeholders ) ) {
			return $text;
		}
		// Bold text made of only a tag is not marked, so an empty tag value leaves no stray "**".
		$text = (string) preg_replace( '/\*(PERSONALIZATION_TAG_PLACEHOLDER_\d+)\*/', '$1', $text );
		// Placeholders are numbered, so PERSONALIZATION_TAG_PLACEHOLDER_1 is a prefix of _10, _11 and
		// so on. strtr() matches the longest key at each position and never re-scans text it has
		// already replaced, so a short placeholder cannot match inside a longer one.
		return strtr( $text, $this->personalization_tag_placeholders );
	}
}
