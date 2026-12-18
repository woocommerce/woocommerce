<?php
/**
 * This file is part of the WooCommerce Email Editor package.
 *
 * @package Automattic\WooCommerce\EmailEditor
 */

declare(strict_types = 1);
namespace Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer;

use Automattic\WooCommerce\EmailEditor\Email_Editor_Container;
use Automattic\WooCommerce\EmailEditor\Engine\Theme_Controller;
use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Postprocessors\Highlighting_Postprocessor;
use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Postprocessors\Opaque_Color_Postprocessor;
use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Postprocessors\Postprocessor;
use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Postprocessors\Variables_Postprocessor;
use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Preprocessors\Blocks_Width_Preprocessor;
use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Preprocessors\Cleanup_Preprocessor;
use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Preprocessors\Context_Aware_Preprocessor;
use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Preprocessors\Preprocessor;
use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Preprocessors\Spacing_Preprocessor;
use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Preprocessors\Typography_Preprocessor;
use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Preprocessors\Quote_Preprocessor;
use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Postprocessors\Border_Style_Postprocessor;

/**
 * Class Process_Manager
 */
class Process_Manager {
	/**
	 * List of preprocessors
	 *
	 * @var Preprocessor[]
	 */
	private $preprocessors = array();

	/**
	 * List of postprocessors
	 *
	 * @var Postprocessor[]
	 */
	private $postprocessors = array();

	/**
	 * Process_Manager constructor.
	 *
	 * @param Cleanup_Preprocessor            $cleanup_preprocessor Cleanup preprocessor.
	 * @param Blocks_Width_Preprocessor       $blocks_width_preprocessor Blocks width preprocessor.
	 * @param Typography_Preprocessor         $typography_preprocessor Typography preprocessor.
	 * @param Spacing_Preprocessor            $spacing_preprocessor Spacing preprocessor.
	 * @param Quote_Preprocessor              $quote_preprocessor Quote preprocessor.
	 * @param Highlighting_Postprocessor      $highlighting_postprocessor Highlighting postprocessor.
	 * @param Variables_Postprocessor         $variables_postprocessor Variables postprocessor.
	 * @param Border_Style_Postprocessor      $border_style_postprocessor Border style postprocessor.
	 * @param Opaque_Color_Postprocessor|null $opaque_color_postprocessor Opaque color postprocessor. Optional, so code that builds this class itself keeps working; a default one, with the package's shared Theme_Controller, is used then.
	 */
	public function __construct(
		Cleanup_Preprocessor $cleanup_preprocessor,
		Blocks_Width_Preprocessor $blocks_width_preprocessor,
		Typography_Preprocessor $typography_preprocessor,
		Spacing_Preprocessor $spacing_preprocessor,
		Quote_Preprocessor $quote_preprocessor,
		Highlighting_Postprocessor $highlighting_postprocessor,
		Variables_Postprocessor $variables_postprocessor,
		Border_Style_Postprocessor $border_style_postprocessor,
		?Opaque_Color_Postprocessor $opaque_color_postprocessor = null
	) {
		$this->register_preprocessor( $cleanup_preprocessor );
		// Spacing must run before Width: it sets root-padding-left/right in
		// email_attrs, which the Width preprocessor reads to subtract root
		// padding only from blocks that actually receive it.
		$this->register_preprocessor( $spacing_preprocessor );
		$this->register_preprocessor( $blocks_width_preprocessor );
		$this->register_preprocessor( $typography_preprocessor );
		$this->register_preprocessor( $quote_preprocessor );
		$this->register_postprocessor( $highlighting_postprocessor );
		$this->register_postprocessor( $border_style_postprocessor );
		$this->register_postprocessor( $variables_postprocessor );
		// Runs after the variables postprocessor, since a theme color can be a variable.
		$this->register_postprocessor( $opaque_color_postprocessor ?? new Opaque_Color_Postprocessor( Email_Editor_Container::container()->get( Theme_Controller::class ) ) );
	}

	/**
	 * Method to preprocess blocks
	 *
	 * @param array                                                                                                               $parsed_blocks Parsed blocks.
	 * @param array{contentSize: string, wideSize?: string, allowEditing?: bool, allowCustomContentAndWideSize?: bool}            $layout Layout.
	 * @param array{spacing: array{padding: array{bottom: string, left?: string, right?: string, top: string}, blockGap: string}} $styles Styles.
	 * @param Rendering_Context|null                                                                                              $rendering_context Rendering context.
	 * @return array
	 */
	public function preprocess( array $parsed_blocks, array $layout, array $styles, ?Rendering_Context $rendering_context = null ): array {
		foreach ( $this->preprocessors as $preprocessor ) {
			$parsed_blocks = $preprocessor instanceof Context_Aware_Preprocessor
				? $preprocessor->preprocess_with_context( $parsed_blocks, $layout, $styles, $rendering_context )
				: $preprocessor->preprocess( $parsed_blocks, $layout, $styles );
		}
		return $parsed_blocks;
	}

	/**
	 * Method to postprocess the content
	 *
	 * @param string $html HTML content.
	 * @return string
	 */
	public function postprocess( string $html ): string {
		foreach ( $this->postprocessors as $postprocessor ) {
			$html = $postprocessor->postprocess( $html );
		}
		return $html;
	}

	/**
	 * Register preprocessor
	 *
	 * @param Preprocessor $preprocessor Preprocessor.
	 */
	public function register_preprocessor( Preprocessor $preprocessor ): void {
		$this->preprocessors[] = $preprocessor;
	}

	/**
	 * Register postprocessor
	 *
	 * @param Postprocessor $postprocessor Postprocessor.
	 */
	public function register_postprocessor( Postprocessor $postprocessor ): void {
		$this->postprocessors[] = $postprocessor;
	}
}
