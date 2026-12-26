<?php
/**
 * HTML to Text Converter unit tests
 *
 * @package Automattic\WooCommerce\EmailEditor
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\EmailEditor\Engine\Renderer;

/**
 * Unit tests for Html2Text class
 *
 * These tests are adapted from soundasleep/html2text to ensure
 * no regressions occurred during the integration.
 */
class Html2Text_Test extends \Email_Editor_Unit_Test {

	/**
	 * Test anchor links conversion
	 */
	public function test_anchors(): void {
		$html     = '<a href="http://example.com">Click here</a>';
		$expected = '[Click here](http://example.com)';

		$result = Html2Text::convert( $html );

		$this->assertEquals( $expected, $result );
	}

	/**
	 * Test inline formatting does not split a preformatted line, and later lines keep their indentation
	 */
	public function test_preformatted_text_keeps_lines_and_indentation(): void {
		$html = "<p>Before</p><pre>one <a href=\"https://example.com\">link</a> <em>two</em> three\n\tfour</pre>";

		$this->assertEquals( "Before\n\none [link](https://example.com) two three\n\tfour", Html2Text::convert( $html ) );
	}

	/**
	 * Test a line break tag inside preformatted text keeps the next line's indentation
	 */
	public function test_preformatted_line_break_tag_keeps_indentation(): void {
		$this->assertEquals( "one\n    two", Html2Text::convert( '<pre>one<br>    two</pre>' ) );
	}

	/**
	 * Test the first preformatted line keeps its indentation too
	 */
	public function test_preformatted_first_line_keeps_indentation(): void {
		$this->assertEquals( "Before\n\n  first\n  second\n\nAfter", Html2Text::convert( "<p>Before</p><pre>  first\n  second</pre><p>After</p>" ) );
	}

	/**
	 * Test anchor links with drop_links option
	 */
	public function test_anchors_drop_links(): void {
		$html     = '<a href="http://example.com">Click here</a>';
		$expected = 'Click here';

		$result = Html2Text::convert( $html, array( 'drop_links' => true ) );

		$this->assertEquals( $expected, $result );
	}

	/**
	 * Test Html2Text-specific functionality and edge cases
	 *
	 * @dataProvider html_conversion_provider
	 * @param string $html HTML input to convert.
	 * @param string $expected Expected text output.
	 * @param array  $options Optional conversion options.
	 */
	public function test_html_conversion( string $html, string $expected, array $options = array() ): void {
		$result = Html2Text::convert( $html, $options );
		$this->assertEquals( $expected, $result );
	}

	/**
	 * Data provider for HTML conversion tests
	 * Focus on Html2Text-specific functionality and edge cases
	 *
	 * @return array<string, array<int, mixed>>
	 */
	public function html_conversion_provider(): array {
		return array(
			'horizontal_rule'                           => array(
				'Before<hr>After',
				"Before\n---------------------------------------------------------------\nAfter",
			),
			'same_url_link'                             => array(
				'<a href="http://example.com">http://example.com</a>',
				'http://example.com',
			),
			'mailto_link'                               => array(
				'<a href="mailto:test@example.com">test@example.com</a>',
				'test@example.com',
			),
			'image_without_alt'                         => array(
				'<img src="image.jpg">',
				'',
			),
			'image_alt_before_inline_text'              => array(
				'<p><img src="logo.png" alt="Logo"><strong>Welcome</strong></p>',
				'[Logo] Welcome',
			),
			'image_title_before_text'                   => array(
				'<p><img src="logo.png" alt="Alt" title="Title">Body</p>',
				'[Title] Body',
			),
			'image_empty_alt_before_text'               => array(
				'<p><img src="logo.png" alt="">Welcome</p>',
				'Welcome',
			),
			'image_alt_at_end_of_line'                  => array(
				'<p>See <img src="logo.png" alt="Logo"></p>',
				'See [Logo]',
			),
			'image_alt_before_nbsp_spacer'              => array(
				'<p><img src="logo.png" alt="Logo"><span style="display:block">&nbsp;</span><strong>Welcome</strong></p>',
				'[Logo] Welcome',
			),
			'image_alt_before_space'                    => array(
				'<p><img src="logo.png" alt="Logo"> Welcome</p>',
				'[Logo] Welcome',
			),
			'image_alt_before_nbsp'                     => array(
				'<p><img src="logo.png" alt="Logo">&nbsp;Welcome</p>',
				'[Logo] Welcome',
			),
			'image_alt_comment_then_space'              => array(
				'<p><img src="logo.png" alt="Logo"><!-- note --> Welcome</p>',
				'[Logo] Welcome',
			),
			'image_alt_comment_then_text'               => array(
				'<p><img src="logo.png" alt="Logo"><!-- note -->Welcome</p>',
				'[Logo] Welcome',
			),
			'image_alt_before_spaced_element'           => array(
				'<p><img src="logo.png" alt="Logo"><span> Welcome</span></p>',
				'[Logo] Welcome',
			),
			'image_alt_before_nested_spaced_element'    => array(
				'<p><img src="logo.png" alt="Logo"><strong><em> Welcome</em></strong></p>',
				'[Logo] Welcome',
			),
			'image_alt_before_zwnj_then_space'          => array(
				'<p><img src="logo.png" alt="Logo">&zwnj; Welcome</p>',
				'[Logo] Welcome',
			),
			'image_alt_before_empty_element_then_space' => array(
				'<p><img src="logo.png" alt="Logo"><span><!-- note --></span> Welcome</p>',
				'[Logo] Welcome',
			),
			'image_alt_before_nbsp_spacer_then_space'   => array(
				'<p><img src="logo.png" alt="Logo"><span style="display:block">&nbsp;</span> Welcome</p>',
				'[Logo] Welcome',
			),
			'image_alt_inside_element_before_space'     => array(
				'<p><span><img src="logo.png" alt="Logo"></span> Welcome</p>',
				'[Logo] Welcome',
			),
			'image_alt_before_link_with_leading_space'  => array(
				'<p><img src="logo.png" alt="Logo"><a href="https://example.com"> Welcome</a></p>',
				'[Logo] [Welcome](https://example.com)',
			),
			'image_alt_before_script'                   => array(
				'<p><img src="logo.png" alt="Logo"><script> hidden</script>Welcome</p>',
				'[Logo] Welcome',
			),
			'image_alt_before_exclamation'              => array(
				'<p>Hello <img src="world.png" alt="world">!</p>',
				'Hello [world]!',
			),
			'image_alt_before_period'                   => array(
				'<p>See <img src="logo.png" alt="Logo">.</p>',
				'See [Logo].',
			),
			'image_alt_before_comma'                    => array(
				'<p><img src="logo.png" alt="Logo">, then text</p>',
				'[Logo], then text',
			),
			'image_alt_before_closing_paren'            => array(
				'<p>(see <img src="logo.png" alt="Logo">)</p>',
				'(see [Logo])',
			),
			'image_alt_before_closing_quote'            => array(
				'<p>“<img src="logo.png" alt="Logo">”</p>',
				'“[Logo]”',
			),
			'image_alt_before_ascii_closing_quote'      => array(
				'<p>&quot;<img src="logo.png" alt="Logo">&quot;</p>',
				'"[Logo]"',
			),
			'image_title_before_ascii_single_quote'     => array(
				'<p>\'<img src="logo.png" alt="Alt" title="Title">\'</p>',
				"'[Title]'",
			),
			'image_alt_before_possessive'               => array(
				'<p><img src="logo.png" alt="Acme">\'s news</p>',
				"[Acme]'s news",
			),
			'image_alt_before_cjk_full_stop'            => array(
				'<p><img src="logo.png" alt="ロゴ">。</p>',
				'[ロゴ]。',
			),
			'image_title_before_question_mark'          => array(
				'<p>Seen <img src="logo.png" alt="Alt" title="Title">?</p>',
				'Seen [Title]?',
			),
			'image_alt_before_opening_paren'            => array(
				'<p><img src="logo.png" alt="Logo">(beta)</p>',
				'[Logo] (beta)',
			),
			'consecutive_image_alts'                    => array(
				'<p><img src="a.png" alt="A"><img src="b.png" alt="B"> Welcome</p>',
				'[A] [B] Welcome',
			),
			'nul_in_input_is_dropped'                   => array(
				"<p>Wel\0come</p>",
				'Welcome',
			),
			'drop_links_option'                         => array(
				'<a href="http://example.com">Click here</a>',
				'Click here',
				array( 'drop_links' => true ),
			),
			'bold_unmarked_by_default'                  => array(
				'<p>A <strong>bold</strong> word</p>',
				'A bold word',
			),
			'bold_marked'                               => array(
				'<p>A <strong>bold</strong> and <b> two words </b>, <strong> </strong>end</p>',
				'A *bold* and  *two words* , end',
				array( 'mark_bold' => true ),
			),
			'tag_link_target'                           => array(
				'<a href="#" data-link-href="[woocommerce/store-url]">Shop</a>',
				'[Shop]([woocommerce/store-url])',
				array( 'tag_link_targets' => true ),
			),
			'tag_link_without_text'                     => array(
				'<a href="#" data-link-href="[woocommerce/store-url]"><img src="logo.png"></a>',
				'',
				array( 'tag_link_targets' => true ),
			),
			'tag_link_with_title_label'                 => array(
				'<a title="Shop" data-link-href="[woocommerce/store-url]"><img src="logo.png"></a>',
				'[Shop]([woocommerce/store-url])',
				array( 'tag_link_targets' => true ),
			),
			'tag_link_ignored_by_default'               => array(
				'<a href="#" data-link-href="[woocommerce/store-url]">Shop</a> and <a data-link-href="[other/x]">here</a>',
				'[Shop](#) and here',
			),
			'nested_divs_complex'                       => array(
				'<div>Outer<div>Middle<div>Inner</div></div></div>',
				"Outer\nMiddle\nInner",
			),
		);
	}

	/**
	 * Test non-breaking spaces conversion
	 */
	public function test_non_breaking_spaces(): void {
		$html     = 'Hello&nbsp;world&nbsp;&nbsp;test';
		$expected = 'Hello world test';

		$result = Html2Text::convert( $html );

		$this->assertEquals( $expected, $result );
	}

	/**
	 * Test zero-width non-joiners are kept inside words, and spacers made of them add nothing
	 *
	 * @dataProvider zero_width_non_joiner_provider
	 * @param string $html     The input HTML.
	 * @param string $expected The expected text.
	 */
	public function test_zero_width_non_joiners( string $html, string $expected ): void {
		$this->assertSame( $expected, Html2Text::convert( $html ) );
	}

	/**
	 * Zero-width non-joiner cases
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function zero_width_non_joiner_provider(): array {
		return array(
			'inside a Persian word'   => array( "<p>\u{0645}\u{06CC}\u{200C}\u{062E}\u{0648}\u{0627}\u{0647}\u{0645}</p>", "\u{0645}\u{06CC}\u{200C}\u{062E}\u{0648}\u{0627}\u{0647}\u{0645}" ),
			'end of a Malayalam word' => array( '<p>&#x0D28;&#x0D4D;&zwnj;</p>', "\u{0D28}\u{0D4D}\u{200C}" ),
			'two between letters'     => array( '<p>a&zwnj;&zwnj;b</p>', "a\u{200C}\u{200C}b" ),
			'spacer paragraph'        => array( '<p>Above</p><p>&zwnj;</p><p>Below</p>', "Above\n\nBelow" ),
			'spacer between blocks'   => array( '<div>Above</div>&zwnj;<div>Below</div>', "Above\nBelow" ),
			'preheader padding'       => array( '<div>&zwnj;&nbsp;&zwnj;&nbsp;</div><p>Hi</p>', 'Hi' ),
		);
	}

	/**
	 * Test escape sequences written as plain text are not treated as special characters
	 */
	public function test_escape_sequence_text_is_kept(): void {
		$this->assertSame( 'Use \u00a0 or \u200c in JSON', Html2Text::convert( '<p>Use \u00a0 or \u200c in JSON</p>' ) );
	}

	/**
	 * Test empty input
	 */
	public function test_empty_input(): void {
		$result = Html2Text::convert( '' );
		$this->assertEquals( '', $result );
	}

	/**
	 * Test HTML entities
	 */
	public function test_html_entities(): void {
		$html     = 'Hello &quot;world&quot; &amp; &lt;test&gt; &#039;quote&#039;';
		$expected = 'Hello "world" & <test> \'quote\'';

		$result = Html2Text::convert( $html );

		$this->assertEquals( $expected, $result );
	}

	/**
	 * Test ignore_errors option with invalid HTML
	 */
	public function test_ignore_errors_option(): void {
		$html = '<p>Unclosed paragraph<div>Invalid nesting</p></div>';

		// Should not throw exception with ignore_errors = true.
		$result = Html2Text::convert( $html, array( 'ignore_errors' => true ) );
		$this->assertIsString( $result );
		$this->assertStringContainsString( 'Unclosed paragraph', $result );
		$this->assertStringContainsString( 'Invalid nesting', $result );
	}

	/**
	 * Test invalid option throws exception
	 */
	public function test_invalid_option_throws_exception(): void {
		$previous_error_log = ini_get( 'error_log' );
		ini_set( 'error_log', '/dev/null' ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- this is to prevent the error from outputting to the screen.

		try {
			$this->expectException( \InvalidArgumentException::class );
			$this->expectExceptionMessage( 'Invalid option provided for html2text conversion.' );

			Html2Text::convert( '<p>Test</p>', array( 'invalid_option' => true ) );
		} finally {
			if ( false !== $previous_error_log ) {
				ini_set( 'error_log', (string) $previous_error_log ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- restore the previous value.
			}
		}
	}

	/**
	 * Test char_set option
	 */
	public function test_char_set_option(): void {
		$html   = '<p>Test with UTF-8: café</p>';
		$result = Html2Text::convert( $html, array( 'char_set' => 'UTF-8' ) );

		$this->assertStringContainsString( 'café', $result );
	}

	/**
	 * Test Microsoft Office document detection and processing
	 */
	public function test_office_document_processing(): void {
		$html = '<html xmlns:o="urn:schemas-microsoft-com:office:office"><body><o:p>Office content</o:p><p class="MsoNormal">Normal paragraph</p></body></html>';

		$result = Html2Text::convert( $html );

		// Office namespace tags should be removed.
		$this->assertStringNotContainsString( '<o:p>', $result );
		$this->assertStringContainsString( 'Office content', $result );
		$this->assertStringContainsString( 'Normal paragraph', $result );
	}

	/**
	 * Test Html2Text-specific link processing edge cases
	 */
	public function test_link_edge_cases(): void {
		// Test empty link.
		$html   = '<a href="">Empty link</a>';
		$result = Html2Text::convert( $html );
		$this->assertEquals( 'Empty link', $result );

		// Test link with title attribute.
		$html   = '<a href="http://example.com" title="Example Site">Link</a>';
		$result = Html2Text::convert( $html );
		$this->assertEquals( '[Link](http://example.com)', $result );

		// Test link with name attribute (anchor).
		$html   = '<a name="section1">Section</a>';
		$result = Html2Text::convert( $html );
		$this->assertEquals( '[Section]', $result );
	}

	/**
	 * Test Html2Text text rendering edge cases
	 */
	public function test_text_rendering_edge_cases(): void {
		// Test multiple consecutive nbsp.
		$html   = 'Word&nbsp;&nbsp;&nbsp;spacing';
		$result = Html2Text::convert( $html );
		$this->assertEquals( 'Word spacing', $result );

		// Test mixed whitespace normalization.
		$html   = "Text\t\t\twith\n\n\nvarious   whitespace";
		$result = Html2Text::convert( $html );
		$this->assertEquals( 'Text with various whitespace', $result );
	}

	/**
	 * Test Html2Text character set detection and processing
	 */
	public function test_character_set_processing(): void {
		// Test auto charset detection.
		$html   = '<p>UTF-8 content: àáâãäå</p>';
		$result = Html2Text::convert( $html, array( 'char_set' => 'auto' ) );
		$this->assertStringContainsString( 'àáâãäå', $result );

		// Test explicit UTF-8.
		$result = Html2Text::convert( $html, array( 'char_set' => 'UTF-8' ) );
		$this->assertStringContainsString( 'àáâãäå', $result );
	}

	/**
	 * Test old-style boolean options (backwards compatibility)
	 */
	public function test_old_style_boolean_options(): void {
		$html = '<p>Test</p>';

		// Test old-style ignore_errors = true.
		$result = Html2Text::convert( $html, true );
		$this->assertIsString( $result );

		// Test old-style ignore_errors = false.
		$result = Html2Text::convert( $html, false );
		$this->assertIsString( $result );
	}

	/**
	 * An element with the separator attribute becomes a row of dashes.
	 */
	public function test_separator_attribute_renders_dashes(): void {
		$result = Html2Text::convert( '<p>Above</p><table data-email-separator="1"><tr><td>&nbsp;</td></tr></table><p>Below</p>' );

		$this->assertMatchesRegularExpression( '/Above\s+-{20,}\s+Below/', $result );
	}

	/**
	 * A separator-like class name is not the marker, so the block keeps its text.
	 */
	public function test_separator_class_name_keeps_content(): void {
		$result = Html2Text::convert( '<div class="email-block-separator"><p>Hello</p></div>' );

		$this->assertStringContainsString( 'Hello', $result );
		$this->assertStringNotContainsString( '-----', $result );
	}

	/**
	 * Test default options
	 */
	public function test_default_options(): void {
		$expected_defaults = array(
			'ignore_errors'    => false,
			'drop_links'       => false,
			'char_set'         => 'auto',
			'mark_bold'        => false,
			'tag_link_targets' => false,
		);

		$this->assertEquals( $expected_defaults, Html2Text::default_options() );
	}
}
