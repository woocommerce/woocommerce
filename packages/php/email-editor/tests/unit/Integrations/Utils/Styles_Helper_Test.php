<?php
/**
 * This file is part of the WooCommerce Email Editor package
 *
 * @package Automattic\WooCommerce\EmailEditor
 */

declare(strict_types = 1);

namespace Automattic\WooCommerce\EmailEditor\Integrations\Utils;

use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Rendering_Context;

/**
 * Unit test for Styles_Helper class.
 */
class Styles_Helper_Test extends \Email_Editor_Unit_Test {
	/**
	 * Test it parses float from string with default unit.
	 */
	public function testItParsesValueWithDefaultUnit(): void {
		$this->assertSame( 12.5, Styles_Helper::parse_value( '12.5px' ) );
		$this->assertSame( 100.0, Styles_Helper::parse_value( '100px' ) );
		$this->assertSame( 0.0, Styles_Helper::parse_value( '0px' ) );
	}

	/**
	 * Test it parses float from string with custom unit.
	 */
	public function testItParsesValueWithCustomUnit(): void {
		$this->assertSame( 1.25, Styles_Helper::parse_value( '1.25em' ) );
		$this->assertSame( 80.0, Styles_Helper::parse_value( '80%' ) );
	}

	/**
	 * Test it parses negative values.
	 */
	public function testItParsesNegativeValues(): void {
		$this->assertSame( -12.5, Styles_Helper::parse_value( '-12.5px' ) );
		$this->assertSame( -100.0, Styles_Helper::parse_value( '-100em' ) );
	}

	/**
	 * Test it handles invalid values.
	 */
	public function testItHandlesInvalidValues(): void {
		$this->assertSame( 0.0, Styles_Helper::parse_value( 'invalid' ) );
		$this->assertSame( 0.0, Styles_Helper::parse_value( '' ) );
		$this->assertSame( 0.0, Styles_Helper::parse_value( 'px' ) );
	}

	/**
	 * Test it parses numeric values.
	 */
	public function testItParsesNumericValues(): void {
		$this->assertSame( 12.5, Styles_Helper::parse_value( 12.5 ) );
		$this->assertSame( 100.0, Styles_Helper::parse_value( 100 ) );
	}

	/**
	 * Test it parses negative numeric values.
	 */
	public function testItParsesNegativeNumericValues(): void {
		$this->assertSame( -12.5, Styles_Helper::parse_value( -12.5 ) );
		$this->assertSame( -100.0, Styles_Helper::parse_value( -100 ) );
	}

	/**
	 * Test it parses style string to associative array.
	 */
	public function testItParsesStylesToArray(): void {
		$input    = 'margin: 10px; padding: 5px; color: red;';
		$expected = array(
			'margin'  => '10px',
			'padding' => '5px',
			'color'   => 'red',
		);
		$this->assertSame( $expected, Styles_Helper::parse_styles_to_array( $input ) );
	}

	/**
	 * Test it ignores malformed styles.
	 */
	public function testItIgnoresMalformedStyles(): void {
		$input    = 'margin: 10px; broken-style color red; font-size: 12px;';
		$expected = array(
			'margin'    => '10px',
			'font-size' => '12px',
		);
		$this->assertSame( $expected, Styles_Helper::parse_styles_to_array( $input ) );
	}

	/**
	 * Test it trims whitespace in styles.
	 */
	public function testItTrimsWhitespace(): void {
		$input    = '  margin : 10px ; color :  blue ; ';
		$expected = array(
			'margin' => '10px',
			'color'  => 'blue',
		);
		$this->assertSame( $expected, Styles_Helper::parse_styles_to_array( $input ) );
	}

	/**
	 * Test it handles empty styles string.
	 */
	public function testItHandlesEmptyStylesString(): void {
		$this->assertSame( array(), Styles_Helper::parse_styles_to_array( '' ) );
		$this->assertSame( array(), Styles_Helper::parse_styles_to_array( '   ' ) );
	}

	/**
	 * Test it handles styles with colons in values.
	 */
	public function testItHandlesStylesWithColonsInValues(): void {
		$input    = 'background: url(http://example.com); color: red;';
		$expected = array(
			'background' => 'url(http://example.com)',
			'color'      => 'red',
		);
		$this->assertSame( $expected, Styles_Helper::parse_styles_to_array( $input ) );
	}

	/**
	 * Test it tells a literal color from a palette slug.
	 */
	public function testItIdentifiesColorLiterals(): void {
		$this->assertTrue( Styles_Helper::is_color_literal( '#abcdef' ) );
		$this->assertTrue( Styles_Helper::is_color_literal( '#abc' ) );
		$this->assertTrue( Styles_Helper::is_color_literal( '#abcd' ) );
		$this->assertTrue( Styles_Helper::is_color_literal( '#aabbccdd' ) );
		$this->assertTrue( Styles_Helper::is_color_literal( '  #abcdef  ' ) );

		// Any functional notation, including CSS Color 4/5 forms and nesting.
		$this->assertTrue( Styles_Helper::is_color_literal( 'rgb(1, 2, 3)' ) );
		$this->assertTrue( Styles_Helper::is_color_literal( 'rgba(1, 2, 3, 0.5)' ) );
		$this->assertTrue( Styles_Helper::is_color_literal( 'hsl(1, 2%, 3%)' ) );
		$this->assertTrue( Styles_Helper::is_color_literal( 'oklch(0.7 0.1 200)' ) );
		$this->assertTrue( Styles_Helper::is_color_literal( 'var(--wp--preset--color--base)' ) );
		$this->assertTrue( Styles_Helper::is_color_literal( 'color-mix(in srgb, red, blue)' ) );

		// Incomplete values are not colors, and emitting one is the invalid declaration this check
		// exists to prevent.
		$this->assertFalse( Styles_Helper::is_color_literal( '#' ) );
		$this->assertFalse( Styles_Helper::is_color_literal( '#zz' ) );
		$this->assertFalse( Styles_Helper::is_color_literal( '#abcd1' ) );
		$this->assertFalse( Styles_Helper::is_color_literal( 'rgb(' ) );
		$this->assertFalse( Styles_Helper::is_color_literal( 'oklch(' ) );

		// A bare word is a slug, including one that names a CSS color or keyword. Classic themes
		// register such slugs in PHP, and the email palette does not carry their colors.
		$this->assertFalse( Styles_Helper::is_color_literal( 'blue' ) );
		$this->assertFalse( Styles_Helper::is_color_literal( 'gray' ) );
		$this->assertFalse( Styles_Helper::is_color_literal( 'rebeccapurple' ) );
		$this->assertFalse( Styles_Helper::is_color_literal( 'transparent' ) );
		$this->assertFalse( Styles_Helper::is_color_literal( 'currentColor' ) );
		$this->assertFalse( Styles_Helper::is_color_literal( 'buttontext' ) );
		$this->assertFalse( Styles_Helper::is_color_literal( 'theme-4' ) );
		$this->assertFalse( Styles_Helper::is_color_literal( 'primary' ) );
		$this->assertFalse( Styles_Helper::is_color_literal( 'dark-gray' ) );
		$this->assertFalse( Styles_Helper::is_color_literal( '' ) );
	}

	/**
	 * Color values, and whether email clients can render them.
	 *
	 * @return array<string, array{mixed, bool}>
	 */
	public function emailSafeColorProvider(): array {
		return array(
			'hex'                        => array( '#abcdef', true ),
			'short hex'                  => array( '#abc', true ),
			'hex with alpha'             => array( '#aabbccdd', true ),
			'uppercase hex in spaces'    => array( '  #ABCDEF  ', true ),
			'rgb'                        => array( 'rgb(1, 2, 3)', true ),
			'rgba'                       => array( 'rgba(1, 2, 3, 0.5)', true ),
			'hsl, space separated'       => array( 'hsl(120deg 50% 50%)', true ),
			'hsla, uppercase'            => array( 'HSLA(120, 50%, 50%, 0.3)', true ),
			'keyword'                    => array( 'white', true ),
			'keyword, mixed case'        => array( 'currentColor', true ),

			// Twenty Twenty-Five’s accent-6.
			'color-mix'                  => array( 'color-mix(in srgb, currentColor 20%, transparent)', false ),
			'light-dark'                 => array( 'light-dark(#ffffff, #000000)', false ),
			'preset variable'            => array( 'var(--wp--preset--color--base)', false ),
			'oklch'                      => array( 'oklch(0.7 0.1 200)', false ),
			'rgb with a nested variable' => array( 'rgb(var(--red), 0, 0)', false ),
			'rgba with calc'             => array( 'rgba(0, 0, 0, calc(1 - 0.5))', false ),
			'unclosed function'          => array( 'rgb(1, 2, 3', false ),
			'incomplete hex'             => array( '#zz', false ),
			'not a color value'          => array( 'dark-gray', false ),
			'empty'                      => array( '', false ),
			'not a string'               => array( array( '#abcdef' ), false ),
		);
	}

	/**
	 * Test it tells a color email clients can render from one they drop.
	 *
	 * @dataProvider emailSafeColorProvider
	 *
	 * @param mixed $color    Color value.
	 * @param bool  $expected Whether email clients can render it.
	 */
	public function testItIdentifiesEmailSafeColors( $color, bool $expected ): void {
		$this->assertSame( $expected, Styles_Helper::is_email_safe_color( $color ) );
	}

	/**
	 * Test it resolves a slug against every palette origin, highest priority first.
	 */
	public function testItResolvesColorsFromEveryPaletteOrigin(): void {
		$settings = array(
			'color' => array(
				'palette' => array(
					'default' => array(
						array(
							'slug'  => 'core-slug',
							'color' => '#111111',
						),
						array(
							'slug'  => 'shared',
							'color' => '#aaaaaa',
						),
					),
					'theme'   => array(
						array(
							'slug'  => 'theme-slug',
							'color' => '#222222',
						),
						array(
							'slug'  => 'shared',
							'color' => '#bbbbbb',
						),
					),
					'blocks'  => array(
						array(
							'slug'  => 'block-slug',
							'color' => '#333333',
						),
					),
					'custom'  => array(
						array(
							'slug'  => 'user-slug',
							'color' => '#DDEEFF',
						),
						array(
							'slug'  => 'shared',
							'color' => '#cccccc',
						),
					),
				),
			),
		);

		// A color the user defined in the email's own global styles resolves, not just the theme's.
		$this->assertSame( '#ddeeff', Styles_Helper::resolve_color_from_palette( $settings, 'user-slug' ) );
		$this->assertSame( '#222222', Styles_Helper::resolve_color_from_palette( $settings, 'theme-slug' ) );
		$this->assertSame( '#333333', Styles_Helper::resolve_color_from_palette( $settings, 'block-slug' ) );
		$this->assertSame( '#111111', Styles_Helper::resolve_color_from_palette( $settings, 'core-slug' ) );

		// On a slug several origins define, the highest priority origin wins.
		$this->assertSame( '#cccccc', Styles_Helper::resolve_color_from_palette( $settings, 'shared' ) );

		// A slug no origin defines yields nothing, so the caller skips the declaration.
		$this->assertSame( '', Styles_Helper::resolve_color_from_palette( $settings, 'theme-4' ) );

		// A literal still passes through, and an absent palette is not a fatal.
		$this->assertSame( '#012345', Styles_Helper::resolve_color_from_palette( $settings, '#012345' ) );
		$this->assertSame( '', Styles_Helper::resolve_color_from_palette( array(), 'theme-4' ) );
		$this->assertSame( '#012345', Styles_Helper::resolve_color_from_palette( array(), '#012345' ) );

		// A bare word is a slug even when it names a CSS color, so it resolves to nothing.
		$this->assertSame( '', Styles_Helper::resolve_color_from_palette( $settings, 'blue' ) );
	}

	/**
	 * Color slug values observed on real emails, and what each resolves to.
	 *
	 * Drawn from a read-only sample of sent newsletters whose blocks name a color slug. Append new
	 * values found in the wild rather than reasoning about whether the matcher covers their shape.
	 *
	 * `null` means the value resolves to nothing, so the caller omits the declaration and the block
	 * keeps the surrounding theme color.
	 *
	 * @return array<string, array{string, string|null}>
	 */
	public function observedColorSlugProvider(): array {
		return array(
			// Palette slugs the email cannot resolve: left behind by a theme switch, or registered
			// by a classic theme in PHP, which the email palette does not carry.
			'theme palette slug'          => array( 'theme-4', null ),
			'semantic slug'               => array( 'primary', null ),
			'semantic slug, foreground'   => array( 'foreground', null ),
			'hyphenated gray slug'        => array( 'dark-gray', null ),
			'hyphenated gray slug, light' => array( 'light-gray', null ),

			// Classic themes' palette slugs that happen to name a CSS color. They are slugs like any
			// other, and the CSS color is not the color the theme defines.
			'named color, gray'           => array( 'gray', null ),
			'named color, blue'           => array( 'blue', null ),
			'named color, green'          => array( 'green', null ),
			'named color, orange'         => array( 'orange', null ),

			// Literal colors, which reach these attributes too and pass through untouched.
			'hex'                         => array( '#abcdef', '#abcdef' ),
			'rgb'                         => array( 'rgb(1, 2, 3)', 'rgb(1, 2, 3)' ),
			'preset variable'             => array( 'var(--wp--preset--color--base)', 'var(--wp--preset--color--base)' ),
		);
	}

	/**
	 * Test every observed slug value resolves the way it should against a palette that defines none of them.
	 *
	 * @dataProvider observedColorSlugProvider
	 *
	 * @param string      $value    Value of a color block attribute.
	 * @param string|null $expected Expected color, or null when nothing should be emitted.
	 */
	public function testItResolvesObservedColorSlugs( string $value, ?string $expected ): void {
		// A palette that defines none of the values above.
		$settings = array(
			'color' => array(
				'palette' => array(
					'theme' => array(
						array(
							'slug'  => 'base',
							'color' => '#ffffff',
						),
						array(
							'slug'  => 'contrast',
							'color' => '#000000',
						),
					),
				),
			),
		);

		$this->assertSame(
			null === $expected ? '' : $expected,
			Styles_Helper::resolve_color_from_palette( $settings, $value )
		);
	}

	/**
	 * Test a palette origin that is not an array does not take the render down.
	 *
	 * The palette arrives through the `woocommerce_email_editor_theme_json` filter, and a non-array
	 * origin reaching array_merge() is a TypeError rather than a warning.
	 */
	public function testItSurvivesAPaletteOriginThatIsNotAnArray(): void {
		$settings = array(
			'color' => array(
				'palette' => array(
					'custom' => 'not-an-array',
					'theme'  => array(
						array(
							'slug'  => 'usable',
							'color' => '#cccccc',
						),
					),
				),
			),
		);

		$this->assertSame( '#cccccc', Styles_Helper::resolve_color_from_palette( $settings, 'usable' ) );
		$this->assertSame( '', Styles_Helper::resolve_color_from_palette( $settings, 'theme-4' ) );
	}

	/**
	 * Test a literal is returned trimmed but not case-folded.
	 *
	 * A palette color is lowercased; a literal cannot be, because the custom property name inside
	 * `var()` is case-sensitive.
	 */
	public function testItTrimsButDoesNotCaseFoldALiteral(): void {
		$this->assertSame( '#ABCDEF', Styles_Helper::resolve_color_from_palette( array(), '  #ABCDEF  ' ) );
		$this->assertSame(
			'var(--wp--preset--color--myBrand)',
			Styles_Helper::resolve_color_from_palette( array(), ' var(--wp--preset--color--myBrand) ' )
		);
	}

	/**
	 * Test a slug several origins define yields exactly one definition, the highest priority one.
	 *
	 * A lookup reads the first entry and the stylesheet's cascade reads the last, so one entry per
	 * slug is what stops a block's color depending on which route it arrives through.
	 */
	public function testItReturnsOneDefinitionPerSlug(): void {
		$settings = array(
			'color' => array(
				'palette' => array(
					'default' => array(
						array(
							'slug'  => 'shared',
							'color' => '#aaaaaa',
						),
						array(
							'slug'  => 'core-only',
							'color' => '#111111',
						),
					),
					'theme'   => array(
						array(
							'slug'  => 'shared',
							'color' => '#bbbbbb',
						),
					),
					'custom'  => array(
						array(
							'slug'  => 'shared',
							'color' => '#cccccc',
						),
					),
				),
			),
		);

		$definitions = Styles_Helper::palette_definitions( $settings );
		$slugs       = array_column( $definitions, 'slug' );

		$this->assertSame( array( 'shared', 'core-only' ), $slugs );
		$this->assertCount( 1, array_keys( $slugs, 'shared', true ) );

		// The one definition kept is the one the lookup resolves to, so both agree.
		$this->assertSame( '#cccccc', $definitions[0]['color'] );
		$this->assertSame( '#cccccc', Styles_Helper::resolve_color_from_palette( $settings, 'shared' ) );
	}

	/**
	 * Test a palette entry without a usable slug and color is dropped rather than reaching a caller.
	 *
	 * The palette arrives through a filter, and callers read `slug` and `color` directly.
	 */
	public function testItDropsUnusablePaletteEntries(): void {
		$settings = array(
			'color' => array(
				'palette' => array(
					'theme' => array(
						array( 'color' => '#aaaaaa' ),
						array(
							'slug'  => 123,
							'color' => '#bbbbbb',
						),
						array( 'slug' => 'no-color' ),
						array(
							'slug'  => 'empty-color',
							'color' => '   ',
						),
						array(
							'slug'  => 'array-color',
							'color' => array( '#dddddd' ),
						),
						'not-an-array',
						array(
							'slug'  => 'usable',
							'color' => '#cccccc',
						),
					),
				),
			),
		);

		$definitions = Styles_Helper::palette_definitions( $settings );

		$this->assertSame( array( 'usable' ), array_column( $definitions, 'slug' ) );
		$this->assertSame( '#cccccc', Styles_Helper::resolve_color_from_palette( $settings, 'usable' ) );
		$this->assertSame( '', Styles_Helper::resolve_color_from_palette( $settings, 'no-color' ) );
	}

	/**
	 * Test an incomplete higher-priority entry does not shut out an origin that defines the slug.
	 *
	 * An entry that only names the slug must not discard the `default` color, which the palette
	 * does define.
	 */
	public function testItPrefersALowerPriorityOriginOverAColorlessDuplicate(): void {
		$settings = array(
			'color' => array(
				'palette' => array(
					'default' => array(
						array(
							'slug'  => 'shared',
							'color' => '#aaaaaa',
						),
					),
					'custom'  => array(
						array( 'slug' => 'shared' ),
					),
				),
			),
		);

		$definitions = Styles_Helper::palette_definitions( $settings );

		$this->assertCount( 1, $definitions );
		$this->assertSame( '#aaaaaa', $definitions[0]['color'] );
		$this->assertSame( '#aaaaaa', Styles_Helper::resolve_color_from_palette( $settings, 'shared' ) );
	}

	/**
	 * Test a slug that names a CSS color still resolves from the palette.
	 *
	 * Classic themes register slugs like `blue`, so the lookup has to reach the palette rather than
	 * read the word as a color.
	 */
	public function testItResolvesASlugThatNamesACssColorFromThePalette(): void {
		$settings = array(
			'color' => array(
				'palette' => array(
					'theme' => array(
						array(
							'slug'  => 'blue',
							'color' => '#0000AA',
						),
					),
				),
			),
		);

		$this->assertSame( '#0000aa', Styles_Helper::resolve_color_from_palette( $settings, 'blue' ) );
	}

	/**
	 * Test it gets normalized block styles with color translations.
	 */
	public function testItGetsNormalizedBlockStylesWithColorTranslations(): void {
		$block_attributes = array(
			'backgroundColor' => 'primary',
			'textColor'       => 'secondary',
			'borderColor'     => 'accent',
			'style'           => array(
				'spacing' => array(
					'padding' => '10px',
				),
			),
		);

		/**
		 * Rendering_Context mock for using in test.
		 *
		 * @var Rendering_Context&\PHPUnit\Framework\MockObject\MockObject $rendering_context
		 */
		$rendering_context = $this->createMock( Rendering_Context::class );
		$rendering_context->method( 'translate_slug_to_color' )
			->willReturnMap(
				array(
					array( 'primary', '#ff0000' ),
					array( 'secondary', '#00ff00' ),
					array( 'accent', '#0000ff' ),
				)
			);

		$result = Styles_Helper::get_normalized_block_styles( $block_attributes, $rendering_context );

		$expected = array(
			'color'   => array(
				'background' => '#ff0000',
				'text'       => '#00ff00',
			),
			'border'  => array(
				'color' => '#0000ff',
			),
			'spacing' => array(
				'padding' => '10px',
			),
		);

		$this->assertSame( $expected, $result );
	}

	/**
	 * Test that a color slug the palette cannot resolve produces no declaration.
	 *
	 * The slug as a value (`background-color: theme-4`) is invalid CSS that mail clients drop, which
	 * costs the block its color. Omitting the declaration lets the surrounding theme color show
	 * through, which is what the editor previews.
	 */
	public function testItOmitsUnresolvedColorSlugsFromNormalizedBlockStyles(): void {
		$block_attributes = array(
			'backgroundColor' => 'theme-4',
			'textColor'       => 'primary',
			'borderColor'     => 'theme-9',
			'style'           => array(
				'spacing' => array(
					'padding' => '10px',
				),
			),
		);

		/**
		 * Rendering_Context mock for using in test.
		 *
		 * @var Rendering_Context&\PHPUnit\Framework\MockObject\MockObject $rendering_context
		 */
		$rendering_context = $this->createMock( Rendering_Context::class );
		$rendering_context->method( 'translate_slug_to_color' )
			->willReturnMap(
				array(
					array( 'primary', '#00ff00' ),
					array( 'theme-4', '' ),
					array( 'theme-9', '' ),
				)
			);

		$result = Styles_Helper::get_normalized_block_styles( $block_attributes, $rendering_context );

		$expected = array(
			'color'   => array(
				'text' => '#00ff00',
			),
			'spacing' => array(
				'padding' => '10px',
			),
		);

		$this->assertSame( $expected, $result );
	}

	/**
	 * Test it gets normalized block styles without color attributes.
	 */
	public function testItGetsNormalizedBlockStylesWithoutColorAttributes(): void {
		$block_attributes = array(
			'style' => array(
				'spacing' => array(
					'padding' => '10px',
				),
			),
		);

		/**
		 * Rendering_Context mock for using in test.
		 *
		 * @var Rendering_Context&\PHPUnit\Framework\MockObject\MockObject $rendering_context
		 */
		$rendering_context = $this->createMock( Rendering_Context::class );

		$result = Styles_Helper::get_normalized_block_styles( $block_attributes, $rendering_context );

		$expected = array(
			'spacing' => array(
				'padding' => '10px',
			),
		);

		$this->assertSame( $expected, $result );
	}

	/**
	 * Test it gets normalized block styles with empty color values.
	 */
	public function testItGetsNormalizedBlockStylesWithEmptyColorValues(): void {
		$block_attributes = array(
			'backgroundColor' => '',
			'textColor'       => null,
			'borderColor'     => false,
			'style'           => array(
				'spacing' => array(
					'padding' => '10px',
				),
			),
		);

		/**
		 * Rendering_Context mock for using in test.
		 *
		 * @var Rendering_Context&\PHPUnit\Framework\MockObject\MockObject $rendering_context
		 */
		$rendering_context = $this->createMock( Rendering_Context::class );

		$result = Styles_Helper::get_normalized_block_styles( $block_attributes, $rendering_context );

		$expected = array(
			'spacing' => array(
				'padding' => '10px',
			),
		);

		$this->assertSame( $expected, $result );
	}

	/**
	 * Test it gets styles from block with default parameters.
	 */
	public function testItGetsStylesFromBlockWithDefaultParameters(): void {
		$block_styles = array(
			'spacing' => array(
				'padding' => '10px',
			),
		);

		$result = Styles_Helper::get_styles_from_block( $block_styles );

		$this->assertIsArray( $result['declarations'] );
		$this->assertIsString( $result['css'] );
		$this->assertIsString( $result['classnames'] );
	}

	/**
	 * Test it gets styles from empty block.
	 */
	public function testItGetsStylesFromEmptyBlock(): void {
		$result = Styles_Helper::get_styles_from_block( array() );

		$expected = Styles_Helper::$empty_block_styles;
		$this->assertSame( $expected, $result );
	}

	/**
	 * Test it can unset unsupported props using variable depth paths.
	 */
	public function testItUnsetsUnsupportedPropsWithVariableDepthPaths(): void {
		global $wp_filters, $__email_editor_last_wp_style_engine_get_styles_call;
		$wp_filters = array();
		$__email_editor_last_wp_style_engine_get_styles_call = null;

		add_filter(
			'woocommerce_email_editor_styles_unsupported_props',
			function ( $unsupported_props ) {
				$unsupported_props['padding-top'] = array( 'spacing', 'padding', 'top' );
				return $unsupported_props;
			}
		);

		$block_styles = array(
			'spacing' => array(
				'padding' => array(
					'top'    => '12px',
					'bottom' => '8px',
				),
				'margin'  => array(
					'top' => '10px',
				),
			),
		);

		Styles_Helper::get_styles_from_block( $block_styles );

		$this->assertIsArray( $__email_editor_last_wp_style_engine_get_styles_call );
		$this->assertArrayHasKey( 'block_styles', $__email_editor_last_wp_style_engine_get_styles_call );
		$passed_block_styles = $__email_editor_last_wp_style_engine_get_styles_call['block_styles'];

		// Default behavior: margin is removed.
		$this->assertArrayHasKey( 'spacing', $passed_block_styles );
		$this->assertArrayNotHasKey( 'margin', $passed_block_styles['spacing'] );

		// New behavior: deeper paths can be unset too.
		$this->assertArrayHasKey( 'padding', $passed_block_styles['spacing'] );
		$this->assertArrayNotHasKey( 'top', $passed_block_styles['spacing']['padding'] );
		$this->assertSame( '8px', $passed_block_styles['spacing']['padding']['bottom'] );
	}

	/**
	 * Test it extends block styles with CSS declarations.
	 */
	public function testItExtendsBlockStylesWithCssDeclarations(): void {
		$block_styles = array(
			'declarations' => array(
				'padding' => '10px',
			),
			'css'          => 'padding: 10px;',
			'classnames'   => 'test-class',
		);

		$css_declarations = array(
			'margin' => '20px',
			'color'  => 'red',
		);

		$result = Styles_Helper::extend_block_styles( $block_styles, $css_declarations );

		$expected_declarations = array(
			'padding' => '10px',
			'margin'  => '20px',
			'color'   => 'red',
		);

		$this->assertSame( $expected_declarations, $result['declarations'] );
		$this->assertStringContainsString( 'padding: 10px', $result['css'] );
		$this->assertStringContainsString( 'margin: 20px', $result['css'] );
		$this->assertStringContainsString( 'color: red', $result['css'] );
		$this->assertSame( 'test-class', $result['classnames'] );
	}

	/**
	 * Test it extends block styles with empty declarations.
	 */
	public function testItExtendsBlockStylesWithEmptyDeclarations(): void {
		$block_styles = array(
			'declarations' => array(
				'padding' => '10px',
			),
			'css'          => 'padding: 10px;',
			'classnames'   => 'test-class',
		);

		$result = Styles_Helper::extend_block_styles( $block_styles, array() );

		$this->assertSame( array( 'padding' => '10px' ), $result['declarations'] );
		$this->assertSame( 'padding: 10px;', $result['css'] );
		$this->assertSame( 'test-class', $result['classnames'] );
	}

	/**
	 * Test it extends block styles with invalid WP_Style_Engine structure.
	 */
	public function testItExtendsBlockStylesWithInvalidStructure(): void {
		$css_declarations = array(
			'margin' => '20px',
			'color'  => 'red',
		);

		$result = Styles_Helper::extend_block_styles( array( 'something' => 'else' ), $css_declarations );

		$this->assertSame( $css_declarations, $result['declarations'] );

		$result = Styles_Helper::extend_block_styles( array( 'declarations' => 'invalid-declarations' ), $css_declarations );

		$this->assertSame( $css_declarations, $result['declarations'] );
	}

	/**
	 * Test it gets block styles.
	 */
	public function testItGetsBlockStyles(): void {
		$block_attributes = array(
			'backgroundColor' => 'primary',
			'textAlign'       => 'center',
			'style'           => array(
				'spacing' => array(
					'padding' => '10px',
				),
			),
		);

		/**
		 * Rendering_Context mock for using in test.
		 *
		 * @var Rendering_Context&\PHPUnit\Framework\MockObject\MockObject $rendering_context
		 */
		$rendering_context = $this->createMock( Rendering_Context::class );
		$rendering_context->method( 'translate_slug_to_color' )
			->willReturn( '#ff0000' );

		$result = Styles_Helper::get_block_styles( $block_attributes, $rendering_context, array( 'spacing', 'background-color', 'text-align' ) );

		$this->assertArrayHasKey( 'css', $result );
		$this->assertArrayHasKey( 'declarations', $result );
		$this->assertArrayHasKey( 'classnames', $result );
		$this->assertIsString( $result['css'] );
		$this->assertIsArray( $result['declarations'] );
		$this->assertIsString( $result['classnames'] );
	}

	/**
	 * Test it gets block styles with empty properties.
	 */
	public function testItGetsBlockStylesWithEmptyProperties(): void {
		$block_attributes = array(
			'style' => array(
				'spacing' => array(
					'padding' => '10px',
				),
			),
		);

		/**
		 * Rendering_Context mock for using in test.
		 *
		 * @var Rendering_Context&\PHPUnit\Framework\MockObject\MockObject $rendering_context
		 */
		$rendering_context = $this->createMock( Rendering_Context::class );

		$result = Styles_Helper::get_block_styles( $block_attributes, $rendering_context, array() );

		$this->assertSame( Styles_Helper::$empty_block_styles, $result );
	}

	/**
	 * Test it gets block styles with unknown properties.
	 */
	public function testItGetsBlockStylesWithUnknownProperties(): void {
		$block_attributes = array(
			'style' => array(
				'spacing' => array(
					'padding' => '10px',
				),
			),
		);

		/**
		 * Rendering_Context mock for using in test.
		 *
		 * @var Rendering_Context&\PHPUnit\Framework\MockObject\MockObject $rendering_context
		 */
		$rendering_context = $this->createMock( Rendering_Context::class );

		$properties = array( 'unknown-property' );

		$result = Styles_Helper::get_block_styles( $block_attributes, $rendering_context, $properties );

		$this->assertSame( Styles_Helper::$empty_block_styles, $result );
	}

	/**
	 * Test it converts to px.
	 */
	public function testItConvertsToPx(): void {
		$this->assertSame( '16px', Styles_Helper::convert_to_px( '16px' ) );
		$this->assertSame( '16px', Styles_Helper::convert_to_px( '1rem' ) );
		$this->assertSame( '16px', Styles_Helper::convert_to_px( '1em' ) );
		$this->assertSame( '16px', Styles_Helper::convert_to_px( '100%' ) );
		$this->assertSame( '16px', Styles_Helper::convert_to_px( '100vh' ) );
		$this->assertSame( '20px', Styles_Helper::convert_to_px( '1rem', true, 20 ) ); // uses a different base font size.
		$this->assertSame( '25px', Styles_Helper::convert_to_px( '50%', true, 50 ) );
	}

	/**
	 * Test it converts to px with fallback.
	 */
	public function testItConvertsToPxWithFallback(): void {
		$this->assertSame( '16px', Styles_Helper::convert_to_px( '16new' ) );
		$this->assertSame( null, Styles_Helper::convert_to_px( '16new', false ) );
		$this->assertSame( '10px', Styles_Helper::convert_to_px( '1max', true, 10 ) );
		$this->assertSame( null, Styles_Helper::convert_to_px( '1vmin', false, 10 ) );
	}

	/**
	 * Test it converts clamp to static px.
	 */
	public function testItConvertsClampToStaticPx(): void {
		$this->assertSame( '16px', Styles_Helper::clamp_to_static_px( 'clamp(16px, 100%, 32px)' ) );
		$this->assertSame( '34px', Styles_Helper::clamp_to_static_px( 'clamp(2.15rem, 2.15rem + ((1vw - 0.2rem) * 1.333), 3rem)' ) );
		$this->assertSame( '32px', Styles_Helper::clamp_to_static_px( 'clamp(16px, 100%, 32px)', 'max' ) );
		$this->assertSame( '112px', Styles_Helper::clamp_to_static_px( 'clamp(2.15rem, 2.15rem + ((1vw - 0.2rem) * 1.333), max(1rem, 7rem))', 'max' ) );
		$this->assertSame( '24px', Styles_Helper::clamp_to_static_px( 'clamp(16px, 100%, 32px)', 'avg' ) );
		$this->assertSame( '22px', Styles_Helper::clamp_to_static_px( 'clamp(min(12px, 100%), 100%, max(24px, 32px))', 'avg' ) );
	}

	/**
	 * Test it returns original value if invalid clamp.
	 */
	public function testItReturnsOriginalValueIfInvalidClamp(): void {
		$this->assertSame( 'clamp (16px, 100%, 32px)', Styles_Helper::clamp_to_static_px( 'clamp (16px, 100%, 32px)' ) );
		$this->assertSame( 'clamp(2.15rem)', Styles_Helper::clamp_to_static_px( 'clamp(2.15rem)' ) );
	}

	/**
	 * Test it removes css unit.
	 */
	public function testItRemovesCssUnit(): void {
		$this->assertSame( '16', Styles_Helper::remove_css_unit( '16px' ) );
		$this->assertSame( '16', Styles_Helper::remove_css_unit( '16rem' ) );
		$this->assertSame( '16', Styles_Helper::remove_css_unit( '16em' ) );
		$this->assertSame( '100', Styles_Helper::remove_css_unit( '100%' ) );
		$this->assertSame( '100', Styles_Helper::remove_css_unit( '100vh' ) );
	}

	/**
	 * A font size becomes a plain px length an email can use, or null when it can't.
	 *
	 * @dataProvider static_font_size_provider
	 * @param string      $input Font size.
	 * @param string|null $expected Static px length, or null.
	 */
	public function testItConvertsFontSizeToStaticPx( string $input, ?string $expected ): void {
		$this->assertSame( $expected, Styles_Helper::get_static_font_size( $input ) );
	}

	/**
	 * Font sizes and their static px value.
	 */
	public function static_font_size_provider(): array {
		return array(
			'px'                 => array( '32px', '32px' ),
			'rem'                => array( '2rem', '32px' ),
			'clamp'              => array( 'clamp(20px, 2vw, 40px)', '20px' ),
			'extra declarations' => array( '16px;display:none;--x:1px', null ),
			'unknown'            => array( 'large', null ),
		);
	}

	/**
	 * Test percentages resolve against the containing width, including one written without a leading zero.
	 *
	 * @dataProvider provide_percentage_lengths
	 * @param string     $value CSS length.
	 * @param float|null $expected Expected length in px.
	 */
	public function testItResolvesPercentagesAgainstTheContainingWidth( string $value, ?float $expected ): void {
		$this->assertSame( $expected, Styles_Helper::resolve_percentage_to_px( $value, 600 ) );
	}

	/**
	 * Lengths and their size in px in a 600px containing block.
	 *
	 * @return array<string, array{string, float|null}>
	 */
	public function provide_percentage_lengths(): array {
		return array(
			'whole percentage' => array( '5%', 30.0 ),
			'no leading zero'  => array( '.5%', 3.0 ),
			'not a percentage' => array( '5px', null ),
		);
	}

	/**
	 * Test it keeps a background position the block sets, including zero.
	 */
	public function testItKeepsBackgroundPositionSetByBlock(): void {
		$block_styles = array(
			'declarations' => array(
				'background-image'    => "url('https://example.com/image.jpg')",
				'background-size'     => 'contain',
				'background-position' => '0',
			),
			'css'          => '',
			'classnames'   => '',
		);

		$result = Styles_Helper::add_background_image_defaults( $block_styles );

		$this->assertSame( '0', $result['declarations']['background-position'] );
	}

	/**
	 * Only plain rgb() and hsl() colors are let through; any other function is still refused.
	 *
	 * @dataProvider color_function_declaration_provider
	 * @param string $declaration Declaration the style engine checks.
	 * @param bool   $expected Whether it is allowed.
	 */
	public function testItAllowsOnlyPlainColorFunctions( string $declaration, bool $expected ): void {
		$this->assertSame( $expected, Styles_Helper::allow_color_functions( false, $declaration ) );
	}

	/**
	 * Declarations and whether they are allowed.
	 */
	public function color_function_declaration_provider(): array {
		return array(
			'rgba()'              => array( 'background-color: rgba(17, 17, 17, 0.85)', true ),
			'hsl() space syntax'  => array( 'border: 1px solid hsl(120deg 50% 50% / 0.5)', true ),
			'url() beside color'  => array( 'background: url(x) rgba(0, 0, 0, 0.5)', false ),
			'variable in color'   => array( 'color: rgba(var(--x), 1)', false ),
			'other function name' => array( 'color: xrgb(0, 0, 0)', false ),
		);
	}
}
