<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\Utils;

use Automattic\WooCommerce\Blocks\Utils\StyleAttributesUtils;
use WC_Unit_Test_Case;

/**
 * Tests for StyleAttributesUtils.
 */
class StyleAttributesUtilsTest extends WC_Unit_Test_Case {

	/**
	 * @testdox get_classes_and_styles_by_attributes() includes or excludes the requested handlers.
	 *
	 * @dataProvider provider_style_handler_dispatch
	 *
	 * @param array<int, string> $properties       Properties to request.
	 * @param array<int, string> $exclude          Properties to exclude.
	 * @param string             $expected_classes Expected class output.
	 * @param string             $expected_styles  Expected style output.
	 */
	public function test_get_classes_and_styles_by_attributes_dispatches_expected_handlers( array $properties, array $exclude, string $expected_classes, string $expected_styles ): void {
		$attributes = array(
			'className' => 'extra',
			'fontSize'  => 'large',
			'textColor' => 'vivid-red',
			'style'     => array(
				'spacing' => array(
					'padding' => array(
						'top' => '8px',
					),
				),
			),
		);

		$result = StyleAttributesUtils::get_classes_and_styles_by_attributes( $attributes, $properties, $exclude );

		$this->assertSame( $expected_classes, $result['classes'] );
		$this->assertSame( $expected_styles, $result['styles'] );
	}

	/**
	 * @return array<string, array{array<int, string>, array<int, string>, string, string}>
	 */
	public function provider_style_handler_dispatch(): array {
		$all_classes = 'has-font-size has-large-font-size has-text-color has-vivid-red-color extra';
		$padding     = 'padding-top:8px;';

		return array(
			'empty properties'                 => array( array(), array(), $all_classes, $padding ),
			'requested properties'             => array( array( 'font_size', 'extra_classes' ), array(), 'has-font-size has-large-font-size extra', '' ),
			'exclude extra_classes'            => array( array(), array( 'extra_classes' ), 'has-font-size has-large-font-size has-text-color has-vivid-red-color', $padding ),
			'exclude font_size'                => array( array(), array( 'font_size' ), 'has-text-color has-vivid-red-color extra', $padding ),
			'exclude padding'                  => array( array(), array( 'padding' ), $all_classes, '' ),
			'requested and excluded font_size' => array( array( 'font_size' ), array( 'font_size' ), '', '' ),
		);
	}

	/**
	 * @testdox get_manual_serialization_styles() prints presets as core does and adds the classes the style engine leaves out.
	 *
	 * @dataProvider provider_inner_element_styles
	 *
	 * @param array              $attributes       Block attributes.
	 * @param array<int, string> $expected_classes Classes that must be printed, in any order.
	 * @param array<int, string> $expected_styles  CSS declarations that must be printed.
	 */
	public function test_get_manual_serialization_styles( array $attributes, array $expected_classes, array $expected_styles ): void {
		$block_type = new \WP_Block_Type(
			'test/skips-all',
			array(
				'supports' => array(
					'color'                => array( '__experimentalSkipSerialization' => true ),
					'typography'           => array( '__experimentalSkipSerialization' => true ),
					'__experimentalBorder' => array( '__experimentalSkipSerialization' => true ),
					'spacing'              => array( '__experimentalSkipSerialization' => true ),
					'shadow'               => array( '__experimentalSkipSerialization' => true ),
				),
			)
		);
		$result     = StyleAttributesUtils::get_manual_serialization_styles( $attributes, $block_type );

		$classes = array_filter( explode( ' ', $result['classes'] ) );
		sort( $classes );
		sort( $expected_classes );
		$this->assertSame( $expected_classes, $classes );

		$styles = array_filter( explode( ';', $result['styles'] ) );
		sort( $styles );
		sort( $expected_styles );
		$this->assertSame( $expected_styles, $styles );
	}

	/**
	 * @testdox get_manual_serialization_styles() leaves out the supports core already prints on the wrapper.
	 */
	public function test_get_manual_serialization_styles_returns_only_skipped_supports(): void {
		$block_type = new \WP_Block_Type(
			'test/skips-some',
			array(
				'supports' => array(
					'color'                => array( '__experimentalSkipSerialization' => true ),
					'__experimentalBorder' => array( '__experimentalSkipSerialization' => array( 'radius' ) ),
					'spacing'              => array( '__experimentalSkipSerialization' => array( 'padding' ) ),
				),
			)
		);

		$result = StyleAttributesUtils::get_manual_serialization_styles(
			array(
				'textColor' => 'contrast',
				'fontSize'  => 'small',
				'style'     => array(
					'typography' => array( 'letterSpacing' => '1em' ),
					'border'     => array(
						'radius' => array( 'topLeft' => '4px' ),
						'top'    => array( 'width' => '2px' ),
					),
					'spacing'    => array(
						'padding' => array( 'top' => '1px' ),
						'margin'  => array( 'top' => '2px' ),
					),
				),
			),
			$block_type
		);

		$this->assertSame( 'has-text-color has-contrast-color', $result['classes'] );
		$this->assertSame( 'border-top-left-radius:4px;padding-top:1px;', $result['styles'] );
	}

	/**
	 * @return array<string, array{array, array<int, string>, array<int, string>}>
	 */
	public function provider_inner_element_styles(): array {
		return array(
			'color and font size presets become classes' => array(
				array(
					'textColor'       => 'contrast',
					'backgroundColor' => 'base',
					'fontSize'        => 'small',
				),
				array( 'has-text-color', 'has-contrast-color', 'has-background', 'has-base-background-color', 'has-small-font-size', 'has-font-size' ),
				array(),
			),
			'custom gradient'                            => array(
				array( 'style' => array( 'color' => array( 'gradient' => 'linear-gradient(red,blue)' ) ) ),
				array( 'has-background' ),
				array( 'background:linear-gradient(red,blue)' ),
			),
			'border, spacing and shadow presets stay CSS variables' => array(
				array(
					'style' => array(
						'border'  => array(
							'radius' => 'var:preset|border-radius|md',
							'top'    => array(
								'color' => 'var:preset|color|contrast',
								'width' => '2px',
							),
						),
						'spacing' => array( 'padding' => array( 'top' => 'var:preset|spacing|20' ) ),
						'shadow'  => 'var:preset|shadow|natural',
					),
				),
				array(),
				array(
					'border-radius:var(--wp--preset--border-radius--md)',
					'border-top-color:var(--wp--preset--color--contrast)',
					'border-top-width:2px',
					'padding-top:var(--wp--preset--spacing--20)',
					'box-shadow:var(--wp--preset--shadow--natural)',
				),
			),
			'border color preset'                        => array(
				array(
					'borderColor' => 'contrast',
					'style'       => array( 'border' => array( 'width' => '1px' ) ),
				),
				array( 'has-border-color', 'has-contrast-border-color' ),
				array( 'border-width:1px' ),
			),
			'core text align only, not align or a custom textAlign' => array(
				array(
					'textAlign' => 'center',
					'align'     => 'wide',
					'className' => 'extra',
					'style'     => array( 'typography' => array( 'textAlign' => 'right' ) ),
				),
				array( 'has-text-align-right' ),
				array(),
			),
			'presets with malformed style groups'        => array(
				array(
					'textColor'   => 'contrast',
					'fontSize'    => 'small',
					'borderColor' => 'contrast',
					'style'       => array(
						'color'      => 'invalid',
						'typography' => 'invalid',
						'border'     => 'invalid',
					),
				),
				array( 'has-text-color', 'has-contrast-color', 'has-small-font-size', 'has-font-size', 'has-border-color', 'has-contrast-border-color' ),
				array(),
			),
		);
	}
}
