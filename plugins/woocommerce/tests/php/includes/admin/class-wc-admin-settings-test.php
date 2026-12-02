<?php
declare( strict_types = 1 );

/**
 * Tests for WC_Admin_Settings.
 *
 * @package WooCommerce\Tests\Admin
 */
class WC_Admin_Settings_Test extends WC_Unit_Test_Case {

	/**
	 * Option names used in tests, cleaned up in tearDown().
	 *
	 * @var string[]
	 */
	private array $option_names_to_clean = array();

	/**
	 * Clean up options after each test to ensure test isolation even on assertion failure.
	 */
	public function tearDown(): void {
		foreach ( $this->option_names_to_clean as $option_name ) {
			delete_option( $option_name );
		}
		$this->option_names_to_clean = array();
		unset( $_POST['_wpnonce'], $_POST['save'], $_POST['wc_settings_ui_redirect_to'], $_REQUEST['_wpnonce'] );
		unset( $GLOBALS['current_tab'] );
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	/**
	 * @testdox Should not use the global post as the selection when a searchable page setting is empty.
	 */
	public function test_empty_page_search_does_not_select_global_post(): void {
		$GLOBALS['post'] = self::factory()->post->create_and_get( array( 'post_title' => 'Unrelated global post' ) ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Exercise the global-post fallback; parent teardown restores it.

		$fields = array(
			array(
				'id'    => 'empty_page',
				'type'  => 'single_select_page_with_search',
				'value' => 0,
			),
		);

		ob_start();
		try {
			WC_Admin_Settings::output_fields( $fields );
			$output = (string) ob_get_contents();
		} finally {
			ob_end_clean();
		}

		$this->assertStringNotContainsString( 'Unrelated global post', $output );
		$this->assertSame( 1, substr_count( $output, '<option ' ) );
	}

	/**
	 * @testdox Should preserve percent-encoded sequences in password fields.
	 */
	public function test_save_fields_preserves_percent_encoded_chars_in_password_fields(): void {
		$option_name                   = 'test_password_with_percent';
		$this->option_names_to_clean[] = $option_name;
		$password                      = 'NlP4%EcCx}Na';
		$options                       = array(
			array(
				'id'   => $option_name,
				'type' => 'password',
			),
		);
		$data                          = array(
			$option_name => $password,
		);

		WC_Admin_Settings::save_fields( $options, $data );

		$this->assertSame( $password, get_option( $option_name ), 'Password with %Ec sequence should be preserved' );
	}

	/**
	 * @testdox Should preserve HTML-like characters in password field values.
	 *
	 * Password fields use minimal sanitization (trim + stripslashes only) to avoid corrupting
	 * passwords and API keys, matching WC_Settings_API::validate_password_field(). Characters
	 * like '<' and '>' are valid in secrets and must not be stripped or escaped.
	 */
	public function test_save_fields_preserves_html_like_chars_in_password_fields(): void {
		$option_name                   = 'test_password_html_preserve';
		$this->option_names_to_clean[] = $option_name;
		$options                       = array(
			array(
				'id'   => $option_name,
				'type' => 'password',
			),
		);
		$data                          = array(
			$option_name => '<b>bold</b>secret%E0pass',
		);

		WC_Admin_Settings::save_fields( $options, $data );

		$this->assertSame( '<b>bold</b>secret%E0pass', get_option( $option_name ), 'HTML-like characters should be preserved in password fields' );
	}

	/**
	 * @testdox Should preserve a lone '<' in password field values without truncation.
	 *
	 * PHP's strip_tags() treats a lone '<' as the start of a malformed HTML tag and drops
	 * everything from the '<' onward (e.g. "abc<def" becomes "abc"). Password fields must
	 * not use strip_tags() or wp_strip_all_tags() for this reason.
	 */
	public function test_save_fields_preserves_lone_less_than_in_password_fields(): void {
		$option_name                   = 'test_password_lone_lt';
		$this->option_names_to_clean[] = $option_name;
		$options                       = array(
			array(
				'id'   => $option_name,
				'type' => 'password',
			),
		);
		$data                          = array(
			$option_name => 'pass<word123',
		);

		WC_Admin_Settings::save_fields( $options, $data );

		$this->assertSame( 'pass<word123', get_option( $option_name ), 'A lone < must not truncate the password' );
	}

	/**
	 * @testdox Should preserve literal backslashes in password field values.
	 *
	 * $raw_value is already wp_unslash()ed before reaching the password case,
	 * so no additional stripslashes() should be applied — doing so would strip
	 * legitimate backslashes from API keys and secrets.
	 */
	public function test_save_fields_preserves_backslashes_in_password_fields(): void {
		$option_name                   = 'test_password_backslash';
		$this->option_names_to_clean[] = $option_name;
		$password                      = 'abc\\def';
		$options                       = array(
			array(
				'id'   => $option_name,
				'type' => 'password',
			),
		);
		// save_fields() calls wp_unslash() on $data values, matching how it handles $_POST.
		// WordPress adds magic quotes to $_POST via wp_magic_quotes(), so we must wp_slash()
		// to simulate real form submission — otherwise wp_unslash() eats real backslashes.
		$data = array(
			$option_name => wp_slash( $password ),
		);

		WC_Admin_Settings::save_fields( $options, $data );

		$this->assertSame( $password, get_option( $option_name ), 'Literal backslashes must not be stripped from passwords' );
	}

	/**
	 * @testdox Should trim whitespace from password field values.
	 */
	public function test_save_fields_trims_whitespace_from_password_fields(): void {
		$option_name                   = 'test_password_trim';
		$this->option_names_to_clean[] = $option_name;
		$options                       = array(
			array(
				'id'   => $option_name,
				'type' => 'password',
			),
		);
		$data                          = array(
			$option_name => '  my%20password  ',
		);

		WC_Admin_Settings::save_fields( $options, $data );

		$this->assertSame( 'my%20password', get_option( $option_name ), 'Password should be trimmed but percent sequences preserved' );
	}

	/**
	 * @testdox Should not overwrite an existing password option when the field is absent from POST data.
	 */
	public function test_save_fields_does_not_overwrite_missing_password_field(): void {
		$option_name                   = 'test_password_missing';
		$other_option                  = 'test_other_field';
		$this->option_names_to_clean[] = $option_name;
		$this->option_names_to_clean[] = $other_option;
		$original_password             = 'existing%25secret';
		update_option( $option_name, $original_password );

		$options = array(
			array(
				'id'   => $option_name,
				'type' => 'password',
			),
			array(
				'id'   => $other_option,
				'type' => 'text',
			),
		);
		// $data includes another field but intentionally omits the password field.
		$data = array( $other_option => 'some value' );

		WC_Admin_Settings::save_fields( $options, $data );

		$this->assertSame( $original_password, get_option( $option_name ), 'Existing password should not be overwritten when field is absent from POST data' );
	}

	/**
	 * @testdox Should ignore array values for password fields and preserve the existing option.
	 */
	public function test_save_fields_ignores_array_value_for_password_field(): void {
		$option_name                   = 'test_password_array_injection';
		$this->option_names_to_clean[] = $option_name;
		$original_password             = 'existing_secret';
		update_option( $option_name, $original_password );

		$options = array(
			array(
				'id'   => $option_name,
				'type' => 'password',
			),
		);
		$data    = array( $option_name => array( 'injected' ) );

		WC_Admin_Settings::save_fields( $options, $data );

		$this->assertSame( $original_password, get_option( $option_name ), 'Array values should be rejected and existing password preserved' );
	}

	/**
	 * @testdox Should still sanitize text fields with wc_clean as before.
	 */
	public function test_save_fields_still_sanitizes_text_fields(): void {
		$option_name                   = 'test_text_field';
		$this->option_names_to_clean[] = $option_name;
		$options                       = array(
			array(
				'id'   => $option_name,
				'type' => 'text',
			),
		);
		$data                          = array(
			$option_name => '<b>bold</b> text',
		);

		WC_Admin_Settings::save_fields( $options, $data );

		$this->assertSame( 'bold text', get_option( $option_name ), 'Text fields should still go through wc_clean' );
	}

	/**
	 * @testdox Should keep the saved price separators and render a standard settings error when the submitted separators match.
	 *
	 * @testWith [" ", " ", true]
	 *           [".", ",", false]
	 *
	 * @param string $thousand_separator Submitted thousand separator.
	 * @param string $decimal_separator  Submitted decimal separator.
	 * @param bool   $expects_error      Whether the pair should be rejected.
	 */
	public function test_save_fields_validates_price_separator_pair( string $thousand_separator, string $decimal_separator, bool $expects_error ): void {
		update_option( 'woocommerce_price_thousand_sep', ',' );
		update_option( 'woocommerce_price_decimal_sep', '.' );
		$settings = ( new WC_Settings_General() )->get_settings_for_section( '' );
		$data     = array(
			'woocommerce_price_thousand_sep' => $thousand_separator,
			'woocommerce_price_decimal_sep'  => $decimal_separator,
			'woocommerce_price_num_decimals' => '3',
		);

		$errors = new ReflectionProperty( WC_Admin_Settings::class, 'errors' );
		$errors->setAccessible( true );
		$previous_errors = $errors->getValue();
		$errors->setValue( null, array() );
		ob_start();
		try {
			WC_Admin_Settings::save_fields( $settings, $data );
			WC_Admin_Settings::show_messages();
			$notices = (string) ob_get_contents();
		} finally {
			ob_end_clean();
			$errors->setValue( null, $previous_errors );
		}

		$this->assertSame( $expects_error ? ',' : $thousand_separator, get_option( 'woocommerce_price_thousand_sep' ), 'Unexpected saved thousand separator.' );
		$this->assertSame( $expects_error ? '.' : $decimal_separator, get_option( 'woocommerce_price_decimal_sep' ), 'Unexpected saved decimal separator.' );
		$this->assertSame( 3, wc_get_price_decimals(), 'Other currency settings should still be saved.' );
		if ( $expects_error ) {
			$this->assertStringContainsString( '<div id="message" class="error inline"><p><strong>Use different characters for the thousand and decimal separators. Your previous separators are still in use.</strong></p></div>', $notices );
		} else {
			$this->assertStringNotContainsString( 'class="error inline"', $notices, 'Valid separators should not render a settings error.' );
		}
	}

	/**
	 * @testdox Should redirect to the requested Settings UI destination after saving.
	 */
	public function test_save_redirects_to_settings_ui_destination(): void {
		$redirect_to = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=bacs' );
		$this->prepare_settings_save_request( $redirect_to );

		$intercept_redirect = function ( string $location ) use ( $redirect_to ): string {
			$this->assertSame( $redirect_to, $location );
			throw new RuntimeException( 'wp_redirect intercepted.' );
		};
		add_filter( 'wp_redirect', $intercept_redirect );

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'wp_redirect intercepted.' );

		WC_Admin_Settings::save();
	}

	/**
	 * @testdox Should not redirect after a standard settings save without a Settings UI destination.
	 */
	public function test_save_does_not_redirect_without_settings_ui_destination(): void {
		$this->prepare_settings_save_request();

		$redirect_attempted = false;
		$intercept_redirect = function ( string $location ) use ( &$redirect_attempted ): string {
			$redirect_attempted = true;
			throw new RuntimeException( 'Unexpected redirect to ' . esc_url_raw( $location ) . '.' );
		};
		add_filter( 'wp_redirect', $intercept_redirect );

		try {
			WC_Admin_Settings::save();
		} finally {
			remove_filter( 'wp_redirect', $intercept_redirect );
		}

		$this->assertFalse( $redirect_attempted );
	}

	/**
	 * @testdox Should ignore unsafe Settings UI redirect destinations after saving.
	 */
	public function test_save_ignores_unsafe_settings_ui_destination(): void {
		$this->prepare_settings_save_request( 'https://example.invalid/wp-admin/admin.php?page=wc-settings' );

		$redirect_attempted = false;
		$intercept_redirect = function ( string $location ) use ( &$redirect_attempted ): string {
			$redirect_attempted = true;
			throw new RuntimeException( 'Unexpected redirect to ' . esc_url_raw( $location ) . '.' );
		};
		add_filter( 'wp_redirect', $intercept_redirect );

		try {
			WC_Admin_Settings::save();
		} finally {
			remove_filter( 'wp_redirect', $intercept_redirect );
		}

		$this->assertFalse( $redirect_attempted );
	}

	/**
	 * @testdox Should label radio settings from their visible title.
	 */
	public function test_output_fields_labels_radio_setting_from_visible_title(): void {
		$options = array(
			array(
				'id'       => 'test_radio_setting',
				'title'    => 'Radio title',
				'type'     => 'radio',
				'value'    => 'abc',
				'options'  => array(
					'abc' => 'First option',
					'xyz' => 'Second option',
				),
				'desc_tip' => 'Radio help',
			),
		);

		ob_start();
		try {
			WC_Admin_Settings::output_fields( $options );
			$output = (string) ob_get_contents();
		} finally {
			ob_end_clean();
		}

		$document       = new DOMDocument();
		$previous_state = libxml_use_internal_errors( true );
		$loaded         = $document->loadHTML( '<table>' . $output . '</table>' );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous_state );

		$this->assertTrue( $loaded, 'The radio setting output should be valid enough for DOM parsing.' );

		$xpath = new DOMXPath( $document );

		$header      = '//th[contains(concat(" ", normalize-space(@class), " "), " titledesc ")]';
		$radio_title = $header . '/span[contains(concat(" ", normalize-space(@class), " "), " wc-settings-radio-title ")]';
		$title_text  = $radio_title . '/span[@id="test_radio_setting-title"]';
		$radio       = '//td[contains(concat(" ", normalize-space(@class), " "), " forminp-radio ")]';

		$this->assertSame( 0, $xpath->query( $header . '/label[@for="test_radio_setting"]' )->length );
		$this->assertSame( 0, $xpath->query( $radio_title . '[@id]' )->length );
		$this->assertSame( 1, $xpath->query( $title_text . '[normalize-space(.)="Radio title"]' )->length );
		$this->assertSame( 1, $xpath->query( $radio_title . '/span[contains(concat(" ", normalize-space(@class), " "), " woocommerce-help-tip ")][@aria-label="Radio help"]' )->length );
		$this->assertSame( 1, $xpath->query( $radio . '/fieldset[@aria-labelledby="test_radio_setting-title"]' )->length );
		$this->assertSame( 0, $xpath->query( $radio . '/fieldset/legend' )->length );
		$this->assertSame( 2, $xpath->query( $radio . '//input[@type="radio"]' )->length );
	}

	/**
	 * @testdox Should preserve supported checkbox description tooltip markup and remove unsupported markup.
	 */
	public function test_output_fields_normalizes_checkbox_description_tooltip_html(): void {
		$options = array(
			array(
				'id'       => 'test_checkbox_tooltip',
				'title'    => 'Checkbox title',
				'type'     => 'checkbox',
				'value'    => 'no',
				'desc_tip' => true,
				'desc'     => 'Use <strong>supported</strong> <em onclick="unsupported">formatting</em><script>unsupported</script><iframe src="https://example.com">unsupported</iframe>.',
			),
		);

		ob_start();
		try {
			WC_Admin_Settings::output_fields( $options );
			$output = (string) ob_get_contents();
		} finally {
			ob_end_clean();
		}

		$document       = new DOMDocument();
		$previous_state = libxml_use_internal_errors( true );
		$loaded         = $document->loadHTML( '<table>' . $output . '</table>' );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous_state );

		$this->assertTrue( $loaded, 'The checkbox setting output should be valid enough for DOM parsing.' );

		$xpath       = new DOMXPath( $document );
		$description = '//td[contains(concat(" ", normalize-space(@class), " "), " forminp-checkbox ")]/fieldset/p[contains(concat(" ", normalize-space(@class), " "), " description ")]';

		$this->assertSame( 1, $xpath->query( $description . '//strong[normalize-space(.)="supported"]' )->length );
		$this->assertSame( 1, $xpath->query( $description . '//em[normalize-space(.)="formatting"]' )->length );
		$this->assertSame( 0, $xpath->query( $description . '//*[@onclick]' )->length );
		$this->assertSame( 0, $xpath->query( $description . '//script | ' . $description . '//iframe' )->length );
	}

	/**
	 * @testdox Should keep single-page-select attributes inside their rendered contexts.
	 */
	public function test_output_fields_escapes_single_select_page_attributes(): void {
		$css   = "width: 12px;' onfocus='alert(1)";
		$class = "safe-class' data-pwned='1";
		$this->factory->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
			)
		);
		$options = array(
			array(
				'id'    => 'test_page_setting',
				'title' => 'Page setting',
				'type'  => 'single_select_page',
				'value' => 0,
				'css'   => $css,
				'class' => $class,
			),
		);

		ob_start();
		try {
			WC_Admin_Settings::output_fields( $options );
			$output = (string) ob_get_contents();
		} finally {
			ob_end_clean();
		}

		$document       = new DOMDocument();
		$previous_state = libxml_use_internal_errors( true );
		$loaded         = $document->loadHTML( '<table>' . $output . '</table>' );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous_state );

		$this->assertTrue( $loaded, 'The setting output should remain valid enough for DOM parsing.' );

		$select = ( new DOMXPath( $document ) )->query( '//select[@id="test_page_setting"]' )->item( 0 );
		$this->assertInstanceOf( DOMElement::class, $select );
		$this->assertSame( $css, $select->getAttribute( 'style' ) );
		$this->assertSame( $class, $select->getAttribute( 'class' ) );
		$this->assertFalse( $select->hasAttribute( 'onfocus' ) );
		$this->assertFalse( $select->hasAttribute( 'data-pwned' ) );
	}

	/**
	 * @testdox Should not emit a shared "-title" ID for radio settings that have no ID.
	 */
	public function test_output_fields_does_not_cross_label_id_less_radio_settings(): void {
		$options = array(
			array(
				'title'   => 'First radio',
				'type'    => 'radio',
				'value'   => 'a',
				'options' => array( 'a' => 'First option' ),
			),
			array(
				'title'   => 'Second radio',
				'type'    => 'radio',
				'value'   => 'b',
				'options' => array( 'b' => 'Second option' ),
			),
		);

		ob_start();
		try {
			WC_Admin_Settings::output_fields( $options );
			$output = (string) ob_get_contents();
		} finally {
			ob_end_clean();
		}

		$document       = new DOMDocument();
		$previous_state = libxml_use_internal_errors( true );
		$loaded         = $document->loadHTML( '<table>' . $output . '</table>' );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous_state );

		$this->assertTrue( $loaded, 'The radio setting output should be valid enough for DOM parsing.' );

		$xpath = new DOMXPath( $document );

		$radio_title = '//th[contains(concat(" ", normalize-space(@class), " "), " titledesc ")]/span[contains(concat(" ", normalize-space(@class), " "), " wc-settings-radio-title ")]';
		$fieldset    = '//td[contains(concat(" ", normalize-space(@class), " "), " forminp-radio ")]/fieldset';

		// Both rows render, but neither emits the shared "-title" ID or an aria-labelledby pointing at it.
		$this->assertSame( 2, $xpath->query( $radio_title )->length );
		$this->assertSame( 2, $xpath->query( $fieldset )->length );
		$this->assertSame( 0, $xpath->query( $radio_title . '/span[@id="-title"]' )->length );
		$this->assertSame( 0, $xpath->query( $radio_title . '/span[@id]' )->length );
		$this->assertSame( 0, $xpath->query( $fieldset . '[@aria-labelledby]' )->length );
		// Visible titles are still rendered for both groups.
		$this->assertSame( 1, $xpath->query( $radio_title . '/span[normalize-space(.)="First radio"]' )->length );
		$this->assertSame( 1, $xpath->query( $radio_title . '/span[normalize-space(.)="Second radio"]' )->length );
	}

	/**
	 * @testdox Should treat a non-string radio setting ID as no ID rather than a shared or malformed "-title".
	 */
	public function test_output_fields_normalizes_non_string_radio_ids(): void {
		// Explicit field names isolate title-ID normalization from input naming.
		$options = array(
			array(
				'title'   => 'String zero ID radio',
				'type'    => 'radio',
				'id'      => '0',
				'value'   => 'd',
				'options' => array( 'd' => 'Fourth option' ),
			),
			array(
				'title'      => 'Boolean ID radio',
				'type'       => 'radio',
				'id'         => false,
				'field_name' => 'boolean_id_radio',
				'value'      => 'a',
				'options'    => array( 'a' => 'First option' ),
			),
			array(
				'title'      => 'Array ID radio',
				'type'       => 'radio',
				'id'         => array( 'unexpected' ),
				'field_name' => 'array_id_radio',
				'value'      => 'b',
				'options'    => array( 'b' => 'Second option' ),
			),
			array(
				'title'      => 'Object ID radio',
				'type'       => 'radio',
				'id'         => new stdClass(),
				'field_name' => 'object_id_radio',
				'value'      => 'c',
				'options'    => array( 'c' => 'Third option' ),
			),
		);

		ob_start();
		try {
			WC_Admin_Settings::output_fields( $options );
			$output = (string) ob_get_contents();
		} finally {
			ob_end_clean();
		}

		$document       = new DOMDocument();
		$previous_state = libxml_use_internal_errors( true );
		$loaded         = $document->loadHTML( '<table>' . $output . '</table>' );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous_state );

		$this->assertTrue( $loaded, 'The radio setting output should be valid enough for DOM parsing.' );

		$xpath = new DOMXPath( $document );

		$radio_title = '//th[contains(concat(" ", normalize-space(@class), " "), " titledesc ")]/span[contains(concat(" ", normalize-space(@class), " "), " wc-settings-radio-title ")]';
		$fieldset    = '//td[contains(concat(" ", normalize-space(@class), " "), " forminp-radio ")]/fieldset';

		// All four rows render, with the string zero ID preserved and the non-string IDs omitted.
		$this->assertSame( 4, $xpath->query( $radio_title )->length );
		$this->assertSame( 4, $xpath->query( $fieldset )->length );
		$this->assertSame( 0, $xpath->query( $radio_title . '/span[@id="-title"]' )->length );
		$this->assertSame( 1, $xpath->query( $radio_title . '/span[@id]' )->length );
		$this->assertSame( 1, $xpath->query( $fieldset . '[@aria-labelledby]' )->length );
		$this->assertSame( 1, $xpath->query( $radio_title . '/span[@id="0-title"]' )->length );
		$this->assertSame( 1, $xpath->query( $fieldset . '[@aria-labelledby="0-title"]' )->length );
		// Visible titles are still rendered for every group.
		$this->assertSame( 1, $xpath->query( $radio_title . '/span[normalize-space(.)="String zero ID radio"]' )->length );
		$this->assertSame( 1, $xpath->query( $radio_title . '/span[normalize-space(.)="Boolean ID radio"]' )->length );
		$this->assertSame( 1, $xpath->query( $radio_title . '/span[normalize-space(.)="Array ID radio"]' )->length );
		$this->assertSame( 1, $xpath->query( $radio_title . '/span[normalize-space(.)="Object ID radio"]' )->length );
	}

	/**
	 * @testdox Should render the value save_fields() stored under a field name, or the ID value when it overwrote the whole option.
	 *
	 * @dataProvider saved_field_name_data
	 *
	 * @param string $field_name      Field name of the saved field.
	 * @param array  $posted          Posted form data, as PHP parses it from the request.
	 * @param string $option_name     Option save_fields() should write.
	 * @param mixed  $expected_stored Value that option should hold after the save.
	 * @param string $expected        Value the rendered input should carry.
	 */
	public function test_output_fields_renders_value_saved_through_field_name( string $field_name, array $posted, string $option_name, $expected_stored, string $expected ): void {
		update_option( 'test_field_id', 'id value' );
		$options = array(
			array(
				'id'         => 'test_field_id',
				'field_name' => $field_name,
				'type'       => 'text',
				'default'    => 'default value',
			),
		);

		WC_Admin_Settings::save_fields( $options, $posted );

		$this->assertSame( $expected_stored, get_option( $option_name ) );
		$this->assertStringContainsString( 'value="' . $expected . '"', $this->render_fields( $options ) );
	}

	/**
	 * Data provider for test_output_fields_renders_value_saved_through_field_name().
	 *
	 * @return array<string, array{string, array<string, mixed>, string, mixed, string}>
	 */
	public static function saved_field_name_data(): array {
		return array(
			'nested name'           => array( 'test_parent[key]', array( 'test_parent' => array( 'key' => 'saved value' ) ), 'test_parent', array( 'key' => 'saved value' ), 'saved value' ),
			// PHP turns dots and spaces in a posted name into underscores, and save_fields() does the same through parse_str().
			'rewritten option name' => array( 'test.dotted options[one]', array( 'test_dotted_options' => array( 'one' => 'saved value' ) ), 'test_dotted_options', array( 'one' => 'saved value' ), 'saved value' ),
			// save_fields() writes a setting named 0 over the whole option, so the form reads the ID instead.
			'setting named 0'       => array( 'test_parent[0]', array( 'test_parent' => array( 0 => 'saved value' ) ), 'test_parent', 'saved value', 'id value' ),
		);
	}

	/**
	 * @testdox Should read through the field name only when a value is stored there, and through the ID otherwise.
	 *
	 * @dataProvider field_name_read_data
	 *
	 * @param array  $stored_options Options to store, keyed by option name.
	 * @param mixed  $field_name     Field name of the rendered field.
	 * @param string $expected       Value the rendered input should carry.
	 */
	public function test_output_fields_reads_through_field_name_or_id( array $stored_options, $field_name, string $expected ): void {
		foreach ( $stored_options as $option_name => $option_value ) {
			update_option( $option_name, $option_value );
		}

		$output = $this->render_fields(
			array(
				array(
					'id'         => 'test_field_id',
					'field_name' => $field_name,
					'type'       => 'text',
					'default'    => 'default value',
				),
			)
		);

		$this->assertStringContainsString( 'value="' . $expected . '"', $output );
	}

	/**
	 * Data provider for test_output_fields_reads_through_field_name_or_id().
	 *
	 * @return array<string, array{array<string, mixed>, mixed, string}>
	 */
	public static function field_name_read_data(): array {
		$id_value = array( 'test_field_id' => 'id value' );

		return array(
			'plain name'                => array( array( 'test_plain' => 'plain value' ) + $id_value, 'test_plain', 'plain value' ),
			'empty value under name'    => array( array( 'test_plain' => '' ) + $id_value, 'test_plain', '' ),
			'zero under nested name'    => array( array( 'test_parent' => array( 'key' => '0' ) ) + $id_value, 'test_parent[key]', '0' ),
			'setting named 0'           => array( array( 'test_parent' => array( 0 => 'other value' ) ) + $id_value, 'test_parent[0]', 'id value' ),
			'option named 0'            => array( $id_value, '0', 'id value' ),
			'option named 0 with space' => array( $id_value, ' 0', 'id value' ),
			'encoded nested key'        => array( array( 'test_parent' => array( 'A' => 'decoded value' ) ) + $id_value, 'test_parent[%41]', 'decoded value' ),
			'nothing stored under name' => array( $id_value, 'test_parent[key]', 'id value' ),
			'two levels'                => array( array( 'test_parent' => array( 'deep' => array( 'leaf' => 'deep value' ) ) ) + $id_value, 'test_parent[deep][leaf]', 'id value' ),
			'string option'             => array( array( 'test_string' => 'abc' ) + $id_value, 'test_string[1]', 'id value' ),
			'object value under key'    => array( array( 'test_object' => array( 'key' => new stdClass() ) ) + $id_value, 'test_object[key]', 'id value' ),
			'name split by &'           => array( array( 'test_split' => array( 'key' => 'other value' ) ) + $id_value, 'test_split&other[key]', 'id value' ),
		);
	}

	/**
	 * @testdox Should pass the ID value to a custom field type that save_fields() hands to a legacy update action instead of saving.
	 */
	public function test_output_fields_reads_through_id_for_types_with_legacy_update_action(): void {
		$this->setExpectedDeprecated( 'The woocommerce_update_option_X action' );
		update_option( 'test_field_id', 'id value' );
		update_option( 'test_parent', array( 'key' => 'nested value' ) );
		add_action( 'woocommerce_update_option_test_legacy_type', function () {} );
		$received = null;
		add_action(
			'woocommerce_admin_field_test_legacy_type',
			function ( $field ) use ( &$received ) {
				$received = $field['value'];
			}
		);
		$options = array(
			array(
				'id'         => 'test_field_id',
				'field_name' => 'test_parent[key]',
				'type'       => 'test_legacy_type',
				'default'    => 'default value',
			),
		);

		WC_Admin_Settings::save_fields( $options, array( 'test_parent' => array( 'key' => 'posted value' ) ) );
		$this->render_fields( $options );

		$this->assertSame( array( 'key' => 'nested value' ), get_option( 'test_parent' ) );
		$this->assertSame( 'id value', $received );
	}

	/**
	 * @testdox Should render an explicit empty value without reading the stored values.
	 */
	public function test_output_fields_renders_explicit_value_over_stored_values(): void {
		update_option( 'test_field_id', 'id value' );
		update_option( 'test_parent', array( 'key' => 'nested value' ) );

		$output = $this->render_fields(
			array(
				array(
					'id'         => 'test_field_id',
					'field_name' => 'test_parent[key]',
					'type'       => 'text',
					'default'    => 'default value',
					'value'      => '',
				),
			)
		);

		$this->assertStringContainsString( 'value=""', $output );
	}

	/**
	 * @testdox Should render the value saved through a nested field name for a field with an empty ID.
	 */
	public function test_output_fields_renders_value_saved_for_empty_id(): void {
		$options = array(
			array(
				'id'         => '',
				'field_name' => 'test_parent[key]',
				'type'       => 'text',
				'default'    => 'default value',
			),
		);

		WC_Admin_Settings::save_fields( $options, array( 'test_parent' => array( 'key' => 'saved value' ) ) );

		$this->assertSame( array( 'key' => 'saved value' ), get_option( 'test_parent' ) );
		$this->assertStringContainsString( 'value="saved value"', $this->render_fields( $options ) );
	}

	/**
	 * @testdox Should read a field with is_option set to false through its ID, since save_fields() doesn't save it under its field name.
	 */
	public function test_output_fields_reads_non_option_field_through_id(): void {
		update_option( 'test_field_id', 'id value' );
		update_option( 'test_parent', array( 'key' => 'nested value' ) );
		$options = array(
			array(
				'id'         => 'test_field_id',
				'field_name' => 'test_parent[key]',
				'type'       => 'text',
				'default'    => 'default value',
				'is_option'  => false,
			),
		);

		WC_Admin_Settings::save_fields( $options, array( 'test_parent' => array( 'key' => 'posted value' ) ) );

		$this->assertSame( array( 'key' => 'nested value' ), get_option( 'test_parent' ) );
		$this->assertStringContainsString( 'value="id value"', $this->render_fields( $options ) );
	}

	/**
	 * @testdox Should pass the default to a custom field without an ID, since save_fields() doesn't save it under its field name.
	 */
	public function test_output_fields_passes_default_to_id_less_custom_field(): void {
		update_option( 'test_parent', array( 'rules' => array( 'stored rule' ) ) );

		$received = null;
		add_action(
			'woocommerce_admin_field_test_custom',
			function ( $field ) use ( &$received ) {
				$received = $field['value'];
			}
		);
		$options = array(
			array(
				'type'       => 'test_custom',
				'field_name' => 'test_parent[rules]',
				'default'    => 'default value',
			),
		);

		WC_Admin_Settings::save_fields( $options, array( 'test_parent' => array( 'rules' => 'posted rule' ) ) );
		$this->render_fields( $options );

		$this->assertSame( array( 'rules' => array( 'stored rule' ) ), get_option( 'test_parent' ) );
		$this->assertSame( 'default value', $received );
	}

	/**
	 * Render settings fields and return the output.
	 *
	 * @param array $options Field definitions.
	 * @return string
	 */
	private function render_fields( array $options ): string {
		ob_start();
		try {
			WC_Admin_Settings::output_fields( $options );
			$output = (string) ob_get_contents();
		} finally {
			ob_end_clean();
		}

		return $output;
	}

	/**
	 * @testdox Should render each stored General setting back into its own form field.
	 */
	public function test_output_fields_renders_stored_general_setting_values(): void {
		$store_address = '123 "Evergreen" & Terrace';

		update_option( 'woocommerce_store_address', $store_address );
		update_option( 'woocommerce_price_num_decimals', '3' );
		update_option( 'woocommerce_price_thousand_sep', '.' );
		update_option( 'woocommerce_currency_pos', 'right_space' );

		$output = $this->render_settings_section( new WC_Settings_General(), '' );

		$this->assertSame( $store_address, $this->get_rendered_input_attribute( $output, 'woocommerce_store_address', 'value' ) );
		$this->assertStringContainsString( '123 &quot;Evergreen&quot; &amp; Terrace', $output, 'The stored value should reach the markup escaped for an attribute.' );
		$this->assertSame( '3', $this->get_rendered_input_attribute( $output, 'woocommerce_price_num_decimals', 'value' ) );
		$this->assertSame( '.', $this->get_rendered_input_attribute( $output, 'woocommerce_price_thousand_sep', 'value' ) );
		$this->assertSame( 'right_space', $this->get_selected_option( $output, 'woocommerce_currency_pos' ), 'The stored option should be the selected one.' );
	}

	/**
	 * @testdox Should tick only the checkbox settings that are stored as enabled.
	 */
	public function test_output_fields_renders_stored_checkbox_state(): void {
		update_option( 'woocommerce_allow_tracking', 'yes' );
		update_option( 'woocommerce_show_marketplace_suggestions', 'no' );

		$output = $this->render_settings_section( new WC_Settings_Advanced(), 'woocommerce_com' );

		$this->assertSame( 'checked', $this->get_rendered_input_attribute( $output, 'woocommerce_allow_tracking', 'checked' ), 'The enabled setting should render a ticked checkbox.' );
		$this->assertNull( $this->get_rendered_input_attribute( $output, 'woocommerce_show_marketplace_suggestions', 'checked' ), 'The disabled setting should render an unticked checkbox.' );
	}

	/**
	 * Render the fields of a settings section.
	 *
	 * @param WC_Settings_Page $settings_page Settings page holding the section.
	 * @param string           $section_id    Section to render, an empty string for the default section.
	 * @return string
	 */
	private function render_settings_section( WC_Settings_Page $settings_page, string $section_id ): string {
		ob_start();
		try {
			WC_Admin_Settings::output_fields( $settings_page->get_settings_for_section( $section_id ) );
			$output = (string) ob_get_contents();
		} finally {
			ob_end_clean();
		}

		return $output;
	}

	/**
	 * Get an attribute of a rendered input, or null when the attribute is absent.
	 *
	 * @param string $html      Rendered settings markup.
	 * @param string $input_id  ID of the input to read.
	 * @param string $attribute Attribute to read.
	 * @return string|bool|null
	 */
	private function get_rendered_input_attribute( string $html, string $input_id, string $attribute ) {
		$tags = new WP_HTML_Tag_Processor( $html );

		while ( $tags->next_tag( array( 'tag_name' => 'INPUT' ) ) ) {
			if ( $input_id === $tags->get_attribute( 'id' ) ) {
				return $tags->get_attribute( $attribute );
			}
		}

		$this->fail( "The settings form should render an input with the ID {$input_id}." );
	}

	/**
	 * Get the value of the selected option of a rendered select, or null when no option is selected.
	 *
	 * @param string $html      Rendered settings markup.
	 * @param string $select_id ID of the select to read.
	 * @return string|null
	 */
	private function get_selected_option( string $html, string $select_id ): ?string {
		$tags = new WP_HTML_Tag_Processor( $html );

		while ( $tags->next_tag( array( 'tag_name' => 'SELECT' ) ) ) {
			if ( $select_id !== $tags->get_attribute( 'id' ) ) {
				continue;
			}

			$selected = null;
			while ( null === $selected && $tags->next_tag() && 'OPTION' === $tags->get_tag() ) {
				if ( null !== $tags->get_attribute( 'selected' ) ) {
					$selected = $tags->get_attribute( 'value' );
				}
			}

			return $selected;
		}

		$this->fail( "The settings form should render a select with the ID {$select_id}." );
	}

	/**
	 * Prepare globals used by WC_Admin_Settings::save().
	 *
	 * @param string|null $redirect_to Requested redirect target, or null to omit the Settings UI redirect field.
	 */
	private function prepare_settings_save_request( ?string $redirect_to = null ): void {
		global $current_tab;

		$current_tab = 'settings_ui_redirect_test';
		$this->login_as_administrator();

		$nonce = wp_create_nonce( 'woocommerce-settings' );

		$_POST['_wpnonce']    = $nonce;
		$_POST['save']        = 'Save changes';
		$_REQUEST['_wpnonce'] = $nonce;

		if ( null !== $redirect_to ) {
			$_POST['wc_settings_ui_redirect_to'] = $redirect_to;
		}
	}
}
