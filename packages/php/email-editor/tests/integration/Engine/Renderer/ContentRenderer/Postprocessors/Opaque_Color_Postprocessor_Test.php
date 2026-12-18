<?php
/**
 * This file is part of the WooCommerce Email Editor package
 *
 * @package Automattic\WooCommerce\EmailEditor
 */

declare(strict_types = 1);

namespace Automattic\WooCommerce\EmailEditor\Tests\Integration\Engine\Renderer\ContentRenderer\Postprocessors;

use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Postprocessors\Border_Style_Postprocessor;
use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Postprocessors\Highlighting_Postprocessor;
use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Postprocessors\Opaque_Color_Postprocessor;
use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Postprocessors\Variables_Postprocessor;
use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Preprocessors\Blocks_Width_Preprocessor;
use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Preprocessors\Cleanup_Preprocessor;
use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Preprocessors\Quote_Preprocessor;
use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Preprocessors\Spacing_Preprocessor;
use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Preprocessors\Typography_Preprocessor;
use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Process_Manager;
use Automattic\WooCommerce\EmailEditor\Engine\Theme_Controller;

/**
 * Integration test for Opaque_Color_Postprocessor
 */
class Opaque_Color_Postprocessor_Test extends \Email_Editor_Integration_Test_Case {
	/**
	 * Runs the postprocessor on one element with the given style.
	 *
	 * @param string $style Style attribute value.
	 */
	private function postprocess( string $style ): string {
		$postprocessor = new Opaque_Color_Postprocessor( $this->di_container->get( Theme_Controller::class ) );
		return $postprocessor->postprocess( '<td style="' . $style . '">Buy</td>' );
	}

	/**
	 * Colors Outlook can't read become plain hex, blended onto the white email background.
	 *
	 * @dataProvider color_provider
	 * @param string $style Style before.
	 * @param string $expected Style after.
	 */
	public function testItTurnsColorsIntoOpaqueHex( string $style, string $expected ): void {
		$this->assertSame( '<td style="' . $expected . '">Buy</td>', $this->postprocess( $style ) );
	}

	/**
	 * Styles and the result after the postprocessor.
	 */
	public function color_provider(): array {
		return array(
			'rgba() background' => array( 'color:#fff;background-color:rgba(255, 0, 0, 0.5)', 'color:#fff;background-color:#ff8080' ),
			'hex in shorthand'  => array( 'border-top:2px solid #cf2e2e80;color: #f008', 'border-top:2px solid #e79696;color: #ff7777' ),
			'space syntax'      => array( 'background-color: rgb(0 0 0 / 50%)', 'background-color: #808080' ),
			'hsla()'            => array( 'color:hsla(120, 100%, 25%, 0.5)', 'color:#80bf80' ),
			'left alone'        => array( 'box-shadow:0 0 4px rgba(0, 0, 0, 0.5);color:rgba(var(--x), 0.5);background-image:linear-gradient(#0008, #fff)', 'box-shadow:0 0 4px rgba(0, 0, 0, 0.5);color:rgba(var(--x), 0.5);background-image:linear-gradient(#0008, #fff)' ),
			'data URL'          => array( 'background-image:url(data:image/png;base64,QUJD);color:#0008', 'background-image:url(data:image/png;base64,QUJD);color:#777777' ),
		);
	}

	/**
	 * A see-through color is blended onto the nearest parent background, which is what other clients show.
	 *
	 * @dataProvider nested_html_provider
	 * @param string $html HTML before.
	 * @param string $expected HTML after.
	 */
	public function testItBlendsOntoParentBackground( string $html, string $expected ): void {
		$postprocessor = new Opaque_Color_Postprocessor( $this->di_container->get( Theme_Controller::class ) );
		$this->assertSame( $expected, $postprocessor->postprocess( $html ) );
	}

	/**
	 * Nested HTML and the result after the postprocessor.
	 */
	public function nested_html_provider(): array {
		return array(
			'ghost button in a dark group'      => array(
				'<div style="background-color:#000000"><td style="background-color:#ffffff80;color:#fff">Buy</td></div>',
				'<div style="background-color:#000000"><td style="background-color:#808080;color:#fff">Buy</td></div>',
			),
			'inline text color in a dark group' => array(
				'<div style="background-color:#000"><p><mark style="background-color:rgba(0, 0, 0, 0);color:#ffffff;border:1px solid rgba(255, 255, 255, 0)">Hi</mark><span style="background-color:#fff0">!</span></p></div>',
				'<div style="background-color:#000"><p><mark style="background-color:transparent;color:#ffffff;border:1px solid #000000">Hi</mark><span style="background-color:transparent">!</span></p></div>',
			),
			'text on its own background'        => array(
				'<td style="color:#ffffff80;background-color:#000000">Hi</td>',
				'<td style="color:#808080;background-color:#000000">Hi</td>',
			),
			'after a closed parent and an img'  => array(
				'<div style="background-color:#000000"></div><img style="background-color:#000000"><p style="color:#00000080">Hi</p>',
				'<div style="background-color:#000000"></div><img style="background-color:#000000"><p style="color:#7f7f7f">Hi</p>',
			),
			'markup only Outlook reads'         => array(
				'<!--[if mso | IE]><td style="background-color:#00000080"><![endif]-->',
				'<!--[if mso | IE]><td style="background-color:#7f7f7f"><![endif]-->',
			),
			'Outlook markup in a dark group'    => array(
				'<div style="background-color:#000000"><!--[if mso | IE]><td style="background-color:#ffffff80;color:#00000080"><![endif]--></div>',
				'<div style="background-color:#000000"><!--[if mso | IE]><td style="background-color:#808080;color:#404040"><![endif]--></div>',
			),
			'markup other clients read first'   => array(
				'<!--[if !mso]><!--><p>Hi</p><!--<![endif]--><div style="background-color:#000000"><!--[if mso | IE]><td style="background-color:#ffffff80"><![endif]--></div>',
				'<!--[if !mso]><!--><p>Hi</p><!--<![endif]--><div style="background-color:#000000"><!--[if mso | IE]><td style="background-color:#808080"><![endif]--></div>',
			),
		);
	}

	/**
	 * A see-through color is blended onto the email background, resolved from the palette when needed.
	 *
	 * @dataProvider background_provider
	 * @param string $background Email background.
	 * @param string $expected Blended color.
	 */
	public function testItBlendsOntoEmailBackground( string $background, string $expected ): void {
		add_filter(
			'woocommerce_email_editor_theme_json',
			static function ( \WP_Theme_JSON $theme ) use ( $background ): \WP_Theme_JSON {
				$theme->merge(
					new \WP_Theme_JSON(
						array(
							'version' => 3,
							'styles'  => array( 'color' => array( 'background' => $background ) ),
						),
						'custom'
					)
				);
				return $theme;
			}
		);

		$this->assertSame( '<td style="color:' . $expected . '">Buy</td>', $this->postprocess( 'color:#ffffff80' ) );
	}

	/**
	 * A large email with an Outlook comment that is never closed keeps its content, and earlier Outlook markup is still converted.
	 */
	public function testItKeepsLargeEmailWithUnclosedOutlookComment(): void {
		$padding = str_repeat( 'a', 1200000 );

		$this->assertSame(
			'<p style="color:#7f7f7f">Hi</p><!--[if mso]><td style="color:#7f7f7f"><![endif]--><!--[if mso]>' . $padding,
			$this->postprocess_html( '<p style="color:#00000080">Hi</p><!--[if mso]><td style="color:#00000080"><![endif]--><!--[if mso]>' . $padding )
		);
	}

	/**
	 * When a regular expression fails, the email keeps its content instead of becoming empty.
	 */
	public function testItKeepsEmailWhenRegularExpressionFails(): void {
		$comment = '<!--[if mso]>' . str_repeat( 'a-', 5000 ) . '<![endif]-->';
		$this->iniSet( 'pcre.jit', '0' );
		$this->iniSet( 'pcre.backtrack_limit', '1000' );

		$this->assertSame( '<p style="color:#7f7f7f">Hi</p>' . $comment, $this->postprocess_html( '<p style="color:#00000080">Hi</p>' . $comment ) );
	}

	/**
	 * A Process_Manager built without the postprocessor, as code written before it existed does, still converts colors.
	 */
	public function testItConvertsColorsInProcessManagerBuiltWithoutIt(): void {
		$process_manager = new Process_Manager(
			$this->di_container->get( Cleanup_Preprocessor::class ),
			$this->di_container->get( Blocks_Width_Preprocessor::class ),
			$this->di_container->get( Typography_Preprocessor::class ),
			$this->di_container->get( Spacing_Preprocessor::class ),
			$this->di_container->get( Quote_Preprocessor::class ),
			$this->di_container->get( Highlighting_Postprocessor::class ),
			$this->di_container->get( Variables_Postprocessor::class ),
			$this->di_container->get( Border_Style_Postprocessor::class )
		);

		$this->assertSame( '<td style="border-top:2px solid #e79696">Hi</td>', $process_manager->postprocess( '<td style="border-top:2px solid #cf2e2e80">Hi</td>' ) );
	}

	/**
	 * Runs the postprocessor on the given HTML.
	 *
	 * @param string $html HTML before.
	 */
	private function postprocess_html( string $html ): string {
		$postprocessor = new Opaque_Color_Postprocessor( $this->di_container->get( Theme_Controller::class ) );
		return $postprocessor->postprocess( $html );
	}

	/**
	 * A see-through email background on the body is blended onto the white page once, not twice.
	 */
	public function testItBlendsBodyBackgroundOntoWhitePage(): void {
		add_filter(
			'woocommerce_email_editor_theme_json',
			static function ( \WP_Theme_JSON $theme ): \WP_Theme_JSON {
				$theme->merge(
					new \WP_Theme_JSON(
						array(
							'version' => 3,
							'styles'  => array( 'color' => array( 'background' => 'rgba(0, 0, 0, 0.5)' ) ),
						),
						'custom'
					)
				);
				return $theme;
			}
		);
		$postprocessor = new Opaque_Color_Postprocessor( $this->di_container->get( Theme_Controller::class ) );

		$this->assertSame(
			'<html><body style="background-color:#808080"><div style="color:#c0c0c0">Hi</div></body></html>',
			$postprocessor->postprocess( '<html><body style="background-color:rgba(0, 0, 0, 0.5)"><div style="color:#ffffff80">Hi</div></body></html>' )
		);
	}

	/**
	 * A document whose body has no background of its own, as a content-only render gives, starts on the email background.
	 */
	public function testItBlendsBodyWithoutBackgroundOntoEmailBackground(): void {
		add_filter(
			'woocommerce_email_editor_theme_json',
			static function ( \WP_Theme_JSON $theme ): \WP_Theme_JSON {
				$theme->merge(
					new \WP_Theme_JSON(
						array(
							'version' => 3,
							'styles'  => array( 'color' => array( 'background' => '#000000' ) ),
						),
						'custom'
					)
				);
				return $theme;
			}
		);
		$postprocessor = new Opaque_Color_Postprocessor( $this->di_container->get( Theme_Controller::class ) );

		$this->assertSame(
			'<html><body style="margin:0"><p style="color:#808080">Hi</p></body></html>',
			$postprocessor->postprocess( '<html><body style="margin:0"><p style="color:#ffffff80">Hi</p></body></html>' )
		);
	}

	/**
	 * Email backgrounds and #ffffff80 blended onto them.
	 */
	public function background_provider(): array {
		return array(
			'short hex'     => array( '#000', '#808080' ),
			'palette color' => array( 'var:preset|color|black', '#808080' ),
			'see-through'   => array( 'rgba(0, 0, 0, 0.5)', '#c0c0c0' ),
			'not a color'   => array( 'url(x)', '#ffffff' ),
		);
	}
}
