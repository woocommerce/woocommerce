<?php
declare( strict_types = 1 );

use Automattic\WooCommerce\EmailEditor\Email_Editor_Container;
use Automattic\WooCommerce\EmailEditor\Engine\PersonalizationTags\Personalization_Tag;
use Automattic\WooCommerce\EmailEditor\Engine\Personalizer;
use Automattic\WooCommerce\EmailEditor\Engine\PersonalizationTags\Personalization_Tags_Registry;
use Automattic\WooCommerce\Internal\Features\FeaturesController;

/**
 * WC_Email test.
 *
 * @covers WC_Email
 */
class WC_Email_Test extends \WC_Unit_Test_Case {

	/**
	 * Original value of the email_improvements feature flag.
	 *
	 * @var bool
	 */
	private $email_improvements_was_enabled;

	/**
	 * Enable email improvements so Cc/Bcc settings would normally be honoured, and load the email classes.
	 */
	public function setUp(): void {
		parent::setUp();

		$features_controller                  = wc_get_container()->get( FeaturesController::class );
		$this->email_improvements_was_enabled = $features_controller->feature_is_enabled( 'email_improvements' );
		$features_controller->change_feature_enable( 'email_improvements', true );

		WC()->mailer();
	}

	/**
	 * Restore the feature flag.
	 */
	public function tearDown(): void {
		wc_get_container()->get( FeaturesController::class )->change_feature_enable( 'email_improvements', $this->email_improvements_was_enabled );

		parent::tearDown();
	}

	/**
	 * @testdox With the block email editor, the subject keeps text after a "<" that does not start a tag and decodes entities.
	 */
	public function test_block_editor_subject_keeps_text_after_less_than_sign(): void {
		$features_controller = wc_get_container()->get( FeaturesController::class );
		$was_enabled         = $features_controller->feature_is_enabled( 'block_email_editor' );
		$features_controller->change_feature_enable( 'block_email_editor', true );
		$email  = new WC_Email_Customer_Processing_Order();
		$filter = function () {
			return '<strong>I <3 Shoes</strong> &amp; more';
		};
		add_filter( 'woocommerce_email_subject_' . $email->id, $filter );

		try {
			$this->assertSame( 'I <3 Shoes & more', $email->get_subject() );
		} finally {
			remove_filter( 'woocommerce_email_subject_' . $email->id, $filter );
			$features_controller->change_feature_enable( 'block_email_editor', $was_enabled );
		}
	}

	/**
	 * @testdox With the block email editor, tag values in the subject and preheader are not parsed as HTML a second time.
	 */
	public function test_block_editor_subject_and_preheader_keep_literal_tag_text_from_values(): void {
		$features_controller = wc_get_container()->get( FeaturesController::class );
		$was_enabled         = $features_controller->feature_is_enabled( 'block_email_editor' );
		$features_controller->change_feature_enable( 'block_email_editor', true );
		$registry = Email_Editor_Container::container()->get( Personalization_Tags_Registry::class );
		$registry->register(
			new Personalization_Tag(
				'Sale',
				'[wc-email-test/sale]',
				'Test',
				function () {
					return '&lt;em&gt;Sale&lt;/em&gt;';
				}
			)
		);
		$email  = new WC_Email_Customer_Processing_Order();
		$filter = function () {
			return '<strong>Big</strong> <!--[wc-email-test/sale]-->';
		};
		add_filter( 'woocommerce_email_subject_' . $email->id, $filter );
		add_filter( 'woocommerce_email_preheader' . $email->id, $filter );

		try {
			$this->assertSame( 'Big <em>Sale</em>', $email->get_subject() );
			$this->assertSame( 'Big <em>Sale</em>', $email->get_preheader() );

			// The merchant's own text is not parsed as HTML again either, so a "<" in it can't hide a tag.
			$filter_text = function () {
				return '<strong>Big</strong> a&lt;b <!-- [wc-email-test/sale] -->';
			};
			add_filter( 'woocommerce_email_subject_' . $email->id, $filter_text, 20 );
			add_filter( 'woocommerce_email_preheader' . $email->id, $filter_text, 20 );
			$this->assertSame( 'Big a<b <em>Sale</em>', $email->get_subject() );
			$this->assertSame( 'Big a<b <em>Sale</em>', $email->get_preheader() );
			remove_filter( 'woocommerce_email_subject_' . $email->id, $filter_text, 20 );
			remove_filter( 'woocommerce_email_preheader' . $email->id, $filter_text, 20 );
		} finally {
			remove_filter( 'woocommerce_email_subject_' . $email->id, $filter );
			remove_filter( 'woocommerce_email_preheader' . $email->id, $filter );
			$registry->unregister( '[wc-email-test/sale]' );
			$features_controller->change_feature_enable( 'block_email_editor', $was_enabled );
		}
	}

	/**
	 * @testdox With the block email editor, getting a subject without tags still sets the personalization context the body uses.
	 */
	public function test_block_editor_subject_without_tags_sets_personalization_context(): void {
		$features_controller = wc_get_container()->get( FeaturesController::class );
		$was_enabled         = $features_controller->feature_is_enabled( 'block_email_editor' );
		$features_controller->change_feature_enable( 'block_email_editor', true );
		$personalizer = Email_Editor_Container::container()->get( Personalizer::class );
		$personalizer->set_context( array() );
		$order         = WC_Helper_Order::create_order();
		$email         = new WC_Email_Customer_Processing_Order();
		$email->object = $order;
		$filter        = function () {
			return 'Your order';
		};
		add_filter( 'woocommerce_email_subject_' . $email->id, $filter );

		try {
			$this->assertSame( 'Your order', $email->get_subject() );
			$this->assertSame( $order, $personalizer->get_context()['order'] ?? null );
		} finally {
			remove_filter( 'woocommerce_email_subject_' . $email->id, $filter );
			$personalizer->set_context( array() );
			$features_controller->change_feature_enable( 'block_email_editor', $was_enabled );
		}
	}

	/**
	 * @testdox With the block email editor, emails that build their own subject also get it as plain text.
	 */
	public function test_block_editor_invoice_subject_is_plain_text(): void {
		$features_controller = wc_get_container()->get( FeaturesController::class );
		$was_enabled         = $features_controller->feature_is_enabled( 'block_email_editor' );
		$features_controller->change_feature_enable( 'block_email_editor', true );
		update_option( 'woocommerce_customer_invoice_settings', array( 'subject' => '<strong>Invoice</strong> a&lt;b' ) );
		$email         = new WC_Email_Customer_Invoice();
		$email->object = WC_Helper_Order::create_order();

		try {
			$this->assertSame( 'Invoice a<b', $email->get_subject() );
		} finally {
			delete_option( 'woocommerce_customer_invoice_settings' );
			$features_controller->change_feature_enable( 'block_email_editor', $was_enabled );
		}
	}

	/**
	 * @testdox With the block email editor, the POS refunded order subject is filled in and converted to plain text.
	 */
	public function test_block_editor_pos_refunded_order_subject_is_plain_text(): void {
		$features_controller = wc_get_container()->get( FeaturesController::class );
		$was_enabled         = $features_controller->feature_is_enabled( 'block_email_editor' );
		$features_controller->change_feature_enable( 'block_email_editor', true );
		$registry = Email_Editor_Container::container()->get( Personalization_Tags_Registry::class );
		$registry->register(
			new Personalization_Tag(
				'Store',
				'[wc-email-test/store]',
				'Test',
				function () {
					return 'Tom &amp; Jerry';
				}
			)
		);
		update_option( 'woocommerce_customer_pos_refunded_order_settings', array( 'subject_full' => '<strong>Refund</strong> a&lt;b from <!--[wc-email-test/store]-->' ) );
		$email         = new WC_Email_Customer_POS_Refunded_Order();
		$email->object = WC_Helper_Order::create_order();

		try {
			$this->assertSame( 'Refund a<b from Tom & Jerry', $email->get_subject() );
		} finally {
			delete_option( 'woocommerce_customer_pos_refunded_order_settings' );
			$registry->unregister( '[wc-email-test/store]' );
			$features_controller->change_feature_enable( 'block_email_editor', $was_enabled );
		}
	}

	/**
	 * @testdox Emails that do not support Cc/Bcc hide the fields and ignore stored or directly set values.
	 */
	public function test_cc_bcc_are_ignored_when_email_does_not_support_them(): void {
		update_option(
			'woocommerce_no_cc_bcc_test_settings',
			array(
				'cc'  => 'cc@example.com',
				'bcc' => 'bcc@example.com',
			)
		);
		$email = $this->create_email_without_cc_bcc_support();

		$this->assertSame( 'cc@example.com', $email->get_option( 'cc' ), 'Fixture: stored value must be readable under this option key' );
		$this->assertFalse( $email->supports_cc_bcc() );
		$this->assertNull( $email->cc, 'Constructor must not load the stored Cc' );
		$this->assertNull( $email->bcc, 'Constructor must not load the stored Bcc' );
		$this->assertArrayNotHasKey( 'cc', $email->get_form_fields() );
		$this->assertArrayNotHasKey( 'bcc', $email->get_form_fields() );
		$this->assertStringNotContainsString( 'Cc:', $email->get_headers(), 'Stored Cc must be ignored' );
		$this->assertStringNotContainsString( 'Bcc:', $email->get_headers(), 'Stored Bcc must be ignored' );

		$email->cc  = 'cc@example.com';
		$email->bcc = 'bcc@example.com';

		$this->assertStringNotContainsString( 'Cc:', $email->get_headers(), 'Cc set on the object must be ignored' );
		$this->assertStringNotContainsString( 'Bcc:', $email->get_headers(), 'Bcc set on the object must be ignored' );
	}

	/**
	 * @testdox The Cc/Bcc recipient filters still apply to emails that do not support Cc/Bcc.
	 *
	 * @testWith ["cc", "Cc"]
	 *           ["bcc", "Bcc"]
	 *
	 * @param string $type   Filter type: cc or bcc.
	 * @param string $header Header name the filtered value must appear under.
	 */
	public function test_cc_bcc_filters_apply_when_email_does_not_support_them( string $type, string $header ): void {
		add_filter(
			"woocommerce_email_{$type}_recipient_no_cc_bcc_test",
			function ( $value ) {
				$this->assertSame( '', $value, 'Filter must not receive a stored value' );
				return 'audit@example.com';
			}
		);
		$email          = $this->create_email_without_cc_bcc_support();
		$email->{$type} = 'stored@example.com';

		$this->assertStringContainsString( "{$header}: audit@example.com", $email->get_headers() );
	}

	/**
	 * @testdox Emails that carry a credential do not support Cc/Bcc.
	 *
	 * @testWith ["WC_Email_Customer_Reset_Password"]
	 *           ["WC_Email_Customer_New_Account"]
	 *           ["Automattic\\WooCommerce\\Internal\\CustomerEmailVerification\\Emails\\CustomerVerifyEmail"]
	 *           ["Automattic\\WooCommerce\\Internal\\StockNotifications\\Emails\\CustomerStockNotificationVerifyEmail"]
	 *
	 * @param string $class_name Email class name.
	 */
	public function test_credential_emails_do_not_support_cc_bcc( string $class_name ): void {
		$this->assertFalse( ( new $class_name() )->supports_cc_bcc() );
	}

	/**
	 * @testdox Plain-text emails keep an apostrophe that the template escaped in the heading.
	 *
	 * @testWith ["Your order's complete"]
	 *           ["L'été est là"]
	 *
	 * @param string $heading Email heading with an apostrophe.
	 */
	public function test_plain_email_keeps_apostrophe_in_heading( string $heading ): void {
		$email             = new WC_Email_Customer_Completed_Order();
		$email->object     = WC_Helper_Order::create_order();
		$email->email_type = 'plain';
		add_filter(
			'woocommerce_email_heading_customer_completed_order',
			function () use ( $heading ) {
				return $heading;
			}
		);

		$this->assertStringContainsString( str_replace( "'", '&#039;', $heading ), $email->get_content_plain(), 'Fixture: the plain template must escape the apostrophe' );
		$this->assertStringContainsString( $heading, $email->get_content() );
	}

	/**
	 * @testdox The plain-text rules turn decimal and hexadecimal apostrophe codes into an apostrophe.
	 *
	 * @testWith ["&#39;"]
	 *           ["&#x27;"]
	 *
	 * @param string $code Apostrophe character reference.
	 */
	public function test_plain_text_rules_turn_numeric_apostrophe_codes_into_apostrophe( string $code ): void {
		$email = new WC_Email_Customer_Completed_Order();

		$this->assertSame( "Your order's complete", preg_replace( $email->plain_search, $email->plain_replace, "Your order{$code}s complete" ) );
	}

	/**
	 * @testdox The plain-text rules still turn &rsquo; into an apostrophe.
	 */
	public function test_plain_text_rules_turn_rsquo_into_apostrophe(): void {
		$email = new WC_Email_Customer_Completed_Order();

		$this->assertSame( "Your order's complete", preg_replace( $email->plain_search, $email->plain_replace, 'Your order&rsquo;s complete' ) );
	}

	/**
	 * @testdox Plain-text order emails keep a currency symbol that wc_price() writes as an HTML entity.
	 *
	 * @testWith ["JPY", "¥"]
	 *           ["INR", "₹"]
	 *           ["BRL", "R$"]
	 *           ["GEL", "₾"]
	 *
	 * @param string $currency Order currency.
	 * @param string $symbol   Expected currency symbol.
	 */
	public function test_plain_email_keeps_currency_symbol( string $currency, string $symbol ): void {
		$email = $this->create_completed_order_email( $currency, 'plain' );

		$this->assertMatchesRegularExpression( '/' . preg_quote( $symbol, '/' ) . '\d/u', $email->get_content() );
	}

	/**
	 * @testdox The text part of a multipart order email keeps a currency symbol that wc_price() writes as an HTML entity.
	 */
	public function test_multipart_email_text_part_keeps_currency_symbol(): void {
		$email          = $this->create_completed_order_email( 'INR', 'multipart' );
		$email->sending = true;

		$mailer = $email->handle_multipart( new \PHPMailer\PHPMailer\PHPMailer() );

		$this->assertMatchesRegularExpression( '/₹\d/u', $mailer->AltBody ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
	}

	/**
	 * @testdox Plain-text conversion decodes entities the rules don't handle, keeps the rules' own output, and drops what can't be decoded.
	 *
	 * @testWith ["&yen;10", "¥10"]
	 *           ["&#8377;10", "₹10"]
	 *           ["&#x20a9;10", "₩10"]
	 *           ["&#82;&#36;10", "R$10"]
	 *           ["&euro;10", "EUR10"]
	 *           ["&pound;10", "£10"]
	 *           ["&#36;10", "$10"]
	 *           ["&copy; Shop", "(c) Shop"]
	 *           ["x&notanentity;y", "xy"]
	 *           ["x&#13;y", "xy"]
	 *           ["x&#146;y", "xy"]
	 *           ["x&#10;y", "xy"]
	 *           ["x&NewLine;y", "xy"]
	 *           ["x&#9;y", "xy"]
	 *           ["x&Tab;y", "xy"]
	 *           ["x&#12;y", "xy"]
	 *           ["Code: &#x26;ABC;", "Code: &ABC;"]
	 *
	 * @param string $plain_template Output of the plain template.
	 * @param string $expected       Expected plain-text email content.
	 */
	public function test_plain_text_conversion_of_entities( string $plain_template, string $expected ): void {
		$email = $this->create_plain_email_with_content( $plain_template );

		$this->assertSame( $expected, $email->get_content() );
	}

	/**
	 * @testdox A plain-text rule that an extension adds before the catch-all rule still wins over decoding.
	 */
	public function test_plain_text_conversion_applies_extension_rule_before_decoding(): void {
		$email = $this->create_plain_email_with_content( '&yen;10' );
		array_unshift( $email->plain_search, '/&yen;/' );
		array_unshift( $email->plain_replace, 'JPY ' );

		$this->assertSame( 'JPY 10', $email->get_content() );
	}

	/**
	 * @testdox Plain-text conversion still decodes entities when an extension removed an earlier rule.
	 */
	public function test_plain_text_conversion_decodes_entities_after_a_rule_is_removed(): void {
		$email = $this->create_plain_email_with_content( '&yen;10' );
		unset( $email->plain_search[1], $email->plain_replace[1] );

		$this->assertSame( '¥10', $email->get_content() );
	}

	/**
	 * @testdox Plain-text conversion leaves entities alone when an extension removed the catch-all rule.
	 */
	public function test_plain_text_conversion_without_catch_all_rule_keeps_entities(): void {
		$email     = $this->create_plain_email_with_content( '&yen;10' );
		$catch_all = array_search( '/&[^&\s;]+;/i', $email->plain_search, true );
		unset( $email->plain_search[ $catch_all ], $email->plain_replace[ $catch_all ] );

		$this->assertSame( '&yen;10', $email->get_content() );
	}

	/**
	 * @testdox Plain-text conversion uses an extension's own replacement for the catch-all rule instead of decoding.
	 */
	public function test_plain_text_conversion_keeps_custom_catch_all_replacement(): void {
		$email     = $this->create_plain_email_with_content( '&yen;10' );
		$catch_all = array_search( '/&[^&\s;]+;/i', $email->plain_search, true );

		$email->plain_replace[ $catch_all ] = '[unsupported]';

		$this->assertSame( '[unsupported]10', $email->get_content() );
	}

	/**
	 * @testdox Plain-text conversion accepts a single replacement string for all rules.
	 */
	public function test_plain_text_conversion_with_replacement_string(): void {
		$email = $this->create_plain_email_with_content( 'a&yen;b' );

		$email->plain_replace = '';

		$this->assertSame( 'ab', $email->get_content() );
	}

	/**
	 * @testdox Plain-text emails are wrapped at 70 bytes by default, which can break CJK text between a name and its honorific.
	 */
	public function test_plain_email_is_wrapped_at_70_bytes_by_default(): void {
		$email = $this->create_plain_email_with_content( '通知 - 山田 太郎 様の注文番号123はキャンセルされました。' );

		$this->assertSame( "通知 - 山田 太郎\n様の注文番号123はキャンセルされました。", $email->get_content() );
	}

	/**
	 * @testdox The plain-text wrap width filter receives the default width and the email, and changes the width.
	 */
	public function test_plain_text_wrap_width_filter_changes_width(): void {
		$email  = $this->create_plain_email_with_content( 'one two three four' );
		$seen   = array();
		$filter = function ( $width, $filtered_email ) use ( &$seen ) {
			$seen = array( $width, $filtered_email );
			return 8;
		};
		add_filter( 'woocommerce_email_plain_text_wrap_width', $filter, 10, 2 );

		try {
			$this->assertSame( "one two\nthree\nfour", $email->get_content() );
			$this->assertSame( array( 70, $email ), $seen );
		} finally {
			remove_filter( 'woocommerce_email_plain_text_wrap_width', $filter, 10 );
		}
	}

	/**
	 * @testdox A plain-text wrap width of 0 or less turns wrapping off, a fractional one is rounded up, and one that is not numeric falls back to 70.
	 *
	 * @testWith [0, false]
	 *           [-1, false]
	 *           ["0", false]
	 *           [-0.5, false]
	 *           [0.5, true]
	 *           ["0.5", true]
	 *           [null, true]
	 *           ["abc", true]
	 *
	 * @param mixed $width   Filtered width.
	 * @param bool  $wrapped Whether the text is wrapped.
	 */
	public function test_plain_text_wrap_width_filter_off_or_default( $width, bool $wrapped ): void {
		// Two 35-byte words: they stay on one line at 75 bytes, and break at the space at 70 bytes or less.
		$first  = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
		$second = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
		$email  = $this->create_plain_email_with_content( $first . ' ' . $second );
		$filter = function () use ( $width ) {
			return $width;
		};
		add_filter( 'woocommerce_email_plain_text_wrap_width', $filter );

		try {
			$this->assertSame( $first . ( $wrapped ? "\n" : ' ' ) . $second, $email->get_content() );
		} finally {
			remove_filter( 'woocommerce_email_plain_text_wrap_width', $filter );
		}
	}

	/**
	 * @testdox A fractional plain-text wrap width is rounded up.
	 *
	 * @testWith [0.5, "a\nb\nc"]
	 *           [2.2, "a b\nc"]
	 *           [2.5, "a b\nc"]
	 *
	 * @param float  $width    Filtered width.
	 * @param string $expected Expected content.
	 */
	public function test_plain_text_wrap_width_filter_rounds_fraction_up( float $width, string $expected ): void {
		$email  = $this->create_plain_email_with_content( 'a b c' );
		$filter = function () use ( $width ) {
			return $width;
		};
		add_filter( 'woocommerce_email_plain_text_wrap_width', $filter );

		try {
			$this->assertSame( $expected, $email->get_content() );
		} finally {
			remove_filter( 'woocommerce_email_plain_text_wrap_width', $filter );
		}
	}

	/**
	 * @testdox A plain-text wrap width that is not a finite number falls back to 70.
	 *
	 * @dataProvider provider_non_finite_wrap_widths
	 *
	 * @param float $width Filtered width.
	 */
	public function test_plain_text_wrap_width_filter_non_finite_falls_back_to_default( float $width ): void {
		// 75 bytes: one line at 75 bytes or without wrapping, one break before the last word at 70 bytes, and a break at every space at 1 byte.
		$first  = 'a b aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
		$second = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
		$email  = $this->create_plain_email_with_content( $first . ' ' . $second );
		$filter = function () use ( $width ) {
			return $width;
		};
		add_filter( 'woocommerce_email_plain_text_wrap_width', $filter );

		try {
			$this->assertSame( $first . "\n" . $second, $email->get_content() );
		} finally {
			remove_filter( 'woocommerce_email_plain_text_wrap_width', $filter );
		}
	}

	/**
	 * Wrap widths that are not finite numbers.
	 *
	 * @return array<string, array{float}>
	 */
	public static function provider_non_finite_wrap_widths(): array {
		return array(
			'NAN'  => array( NAN ),
			'INF'  => array( INF ),
			'-INF' => array( -INF ),
		);
	}

	/**
	 * @testdox A plain-text wrap width that is too large for an integer leaves the text unwrapped.
	 *
	 * @dataProvider provider_oversized_wrap_widths
	 *
	 * @param int|float $width Filtered width.
	 */
	public function test_plain_text_wrap_width_filter_oversized_width_does_not_wrap( $width ): void {
		// 100 words of 50 bytes: longer than 4096 bytes, which is what 2 ** 64 + 4096 becomes when cast to an integer.
		$text   = implode( ' ', array_fill( 0, 100, str_repeat( 'a', 50 ) ) );
		$email  = $this->create_plain_email_with_content( $text );
		$filter = function () use ( $width ) {
			return $width;
		};
		add_filter( 'woocommerce_email_plain_text_wrap_width', $filter );

		try {
			$this->assertSame( $text, $email->get_content() );
		} finally {
			remove_filter( 'woocommerce_email_plain_text_wrap_width', $filter );
		}
	}

	/**
	 * Wrap widths at or beyond the largest integer.
	 *
	 * @return array<string, array{int|float}>
	 */
	public static function provider_oversized_wrap_widths(): array {
		return array(
			'PHP_INT_MAX'    => array( PHP_INT_MAX ),
			'1e19'           => array( 1e19 ),
			'2 ** 64 + 4096' => array( 2 ** 64 + 4096 ),
			'PHP_FLOAT_MAX'  => array( PHP_FLOAT_MAX ),
		);
	}

	/**
	 * @testdox The text part of a multipart email gets the filter with a default width of 75.
	 */
	public function test_multipart_text_part_follows_wrap_width_filter(): void {
		$text              = implode( ' ', array_fill( 0, 20, 'word' ) );
		$email             = $this->create_plain_email_with_content( $text );
		$email->email_type = 'multipart';
		$email->sending    = true;
		$seen              = null;
		$filter            = function ( $width ) use ( &$seen ) {
			$seen = $width;
			return 0;
		};
		add_filter( 'woocommerce_email_plain_text_wrap_width', $filter );

		try {
			$mailer = $email->handle_multipart( new \PHPMailer\PHPMailer\PHPMailer() );
			$this->assertSame( 75, $seen );
			$this->assertSame( $text, $mailer->AltBody ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		} finally {
			remove_filter( 'woocommerce_email_plain_text_wrap_width', $filter );
		}
	}

	/**
	 * Create a Completed order email for an order in the given currency.
	 *
	 * @param string $currency   Order currency.
	 * @param string $email_type Email type.
	 * @return WC_Email_Customer_Completed_Order
	 */
	private function create_completed_order_email( string $currency, string $email_type ): WC_Email_Customer_Completed_Order {
		// WC_Emails adds this callback once, in its constructor, and the test hook snapshot removes it after the first test.
		add_action( 'woocommerce_email_order_details', array( WC()->mailer(), 'order_details' ), 10, 4 );

		$order = WC_Helper_Order::create_order();
		$order->set_currency( $currency );
		$order->save();

		$email             = new WC_Email_Customer_Completed_Order();
		$email->object     = $order;
		$email->email_type = $email_type;

		return $email;
	}

	/**
	 * Create a plain-text email whose plain template outputs the given content.
	 *
	 * @param string $content Plain template output.
	 * @return WC_Email
	 */
	private function create_plain_email_with_content( string $content ): WC_Email {
		$email = new class() extends WC_Email {
			/**
			 * Plain template output.
			 *
			 * @var string
			 */
			public $plain_content = '';

			/**
			 * Return the plain template output.
			 *
			 * @return string
			 */
			public function get_content_plain() {
				return $this->plain_content;
			}
		};

		$email->plain_content = $content;
		$email->email_type    = 'plain';

		return $email;
	}

	/**
	 * Create an email that opts out of Cc/Bcc support.
	 *
	 * @return WC_Email
	 */
	private function create_email_without_cc_bcc_support(): WC_Email {
		return new class() extends WC_Email {
			/**
			 * Constructor.
			 */
			public function __construct() {
				$this->id              = 'no_cc_bcc_test';
				$this->supports_cc_bcc = false;
				parent::__construct();
			}
		};
	}
}
