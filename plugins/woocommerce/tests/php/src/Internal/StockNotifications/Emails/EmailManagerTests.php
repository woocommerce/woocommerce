<?php

declare( strict_types = 1 );
namespace Automattic\WooCommerce\Tests\Internal\StockNotifications\Emails;

use Automattic\WooCommerce\Internal\StockNotifications\Config;
use Automattic\WooCommerce\Internal\StockNotifications\Emails\EmailManager;
use Automattic\WooCommerce\Internal\StockNotifications\Emails\EmailTemplatesController;
use Automattic\WooCommerce\Internal\StockNotifications\Notification;
use Automattic\WooCommerce\Internal\StockNotifications\Frontend\MyAccountEndpoint;
use Automattic\WooCommerce\Internal\StockNotifications\Enums\NotificationStatus;
use Automattic\WooCommerce\Tests\Internal\StockNotifications\StockNotificationsFeatureTrait;
use WC_Helper_Product;

/**
 * Tests for EmailManager wrapper methods.
 */
class EmailManagerTests extends \WC_Unit_Test_Case {

	use StockNotificationsFeatureTrait;

	/**
	 * The System Under Test.
	 *
	 * @var EmailManager
	 */
	private $sut;

	/**
	 * Captured `wp_mail()` recipients.
	 *
	 * @var array<string,bool>
	 */
	private $sent_to = array();

	/**
	 * Captured `wp_mail()` message bodies.
	 *
	 * @var string[]
	 */
	private $sent_messages = array();

	/**
	 * What the short-circuited `wp_mail()` reports back.
	 *
	 * @var bool
	 */
	private $wp_mail_result = true;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->enable_stock_notifications_feature();

		// Short-circuit `wp_mail()` so the tests never attempt a real SMTP handoff.
		// Returning a non-null value from `pre_wp_mail` signals WP core to skip the actual send.
		add_filter( 'pre_wp_mail', array( $this, 'capture_pre_wp_mail' ), 10, 2 );

		$this->sut = new EmailManager();
		$this->sut->init();

		// `WC_Emails` is a singleton that keeps whichever email list it built on its first
		// construction for the rest of the process. Reset it so this test's registration
		// via `woocommerce_email_classes` is actually picked up rather than an earlier
		// test's (feature-disabled) build of the list.
		$this->reset_email_singleton();
		WC()->mailer();
	}

	/**
	 * Tear down test fixtures.
	 */
	public function tearDown(): void {
		$this->sent_to        = array();
		$this->sent_messages  = array();
		$this->wp_mail_result = true;
		$this->restore_stock_notifications_feature_option();
		// Discard this test's `WC_Emails` build so later tests rebuild their own from
		// whatever filters are active for them, rather than inheriting this test's list.
		$this->reset_email_singleton();
		parent::tearDown();
		WC()->query->init_query_vars();
	}

	/**
	 * Reset the `WC_Emails` singleton so the next `WC()->mailer()` call rebuilds it.
	 */
	private function reset_email_singleton(): void {
		$instance_property = ( new \ReflectionClass( \WC_Emails::class ) )->getProperty( 'instance' );
		$instance_property->setAccessible( true );
		$instance_property->setValue( null, null );
	}

	/**
	 * `pre_wp_mail` filter: record the recipient and short-circuit the actual send.
	 *
	 * @param bool|null $short_circuit Null means "keep going", non-null short-circuits.
	 * @param array     $atts          Mail arguments.
	 * @return bool
	 */
	public function capture_pre_wp_mail( $short_circuit, $atts ): bool {
		unset( $short_circuit );
		$recipients            = is_array( $atts['to'] ?? null ) ? $atts['to'] : array( $atts['to'] ?? '' );
		$this->sent_messages[] = (string) ( $atts['message'] ?? '' );
		foreach ( $recipients as $recipient ) {
			$this->sent_to[ $recipient ] = true;
		}
		return $this->wp_mail_result;
	}

	/**
	 * @testdox Should report whether the back-in-stock email was actually sent when send_stock_notification_email is called.
	 *
	 * @dataProvider stock_notification_send_outcome_provider
	 *
	 * @param bool $email_enabled  Whether the back-in-stock email is enabled.
	 * @param bool $wp_mail_result What `wp_mail()` reports back.
	 * @param bool $expected       The expected return value.
	 */
	public function test_send_stock_notification_email_returns_whether_sent( bool $email_enabled, bool $wp_mail_result, bool $expected ): void {
		add_filter( 'woocommerce_email_enabled_customer_stock_notification', fn() => $email_enabled );
		$this->wp_mail_result = $wp_mail_result;
		$notification         = $this->build_notification();

		$this->assertSame( $expected, $this->sut->send_stock_notification_email( $notification ) );
		$this->assertSame( $email_enabled, isset( $this->sent_to[ $notification->get_user_email() ] ), 'Mail should only be attempted when the email is enabled.' );
	}

	/**
	 * Data provider for test_send_stock_notification_email_returns_whether_sent.
	 *
	 * @return array[]
	 */
	public function stock_notification_send_outcome_provider(): array {
		return array(
			'email sent'     => array( true, true, true ),
			'email disabled' => array( false, true, false ),
			'wp_mail failed' => array( true, false, false ),
		);
	}

	/**
	 * @testdox Should register the three BIS email classes via woocommerce_email_classes filter.
	 */
	public function test_registers_all_three_bis_email_classes() {
		$emails = WC()->mailer()->get_emails();

		$this->assertArrayHasKey( 'WC_Email_Customer_Stock_Notification', $emails );
		$this->assertArrayHasKey( 'WC_Email_Customer_Stock_Notification_Verify', $emails );
		$this->assertArrayHasKey( 'WC_Email_Customer_Stock_Notification_Verified', $emails );
	}

	/**
	 * @testdox Should send the Core email when the pre-send filter returns null, and otherwise report what the filter decided.
	 *
	 * @dataProvider pre_send_filter_provider
	 *
	 * @param mixed $handled        What the `woocommerce_customer_stock_notification_pre_send` filter returns.
	 * @param bool  $wp_mail_result What `wp_mail()` reports back when Core sends.
	 * @param bool  $expected       The expected return value of deliver_stock_notification.
	 */
	public function test_deliver_stock_notification_honours_pre_send_filter( $handled, bool $wp_mail_result, bool $expected ): void {
		$this->wp_mail_result = $wp_mail_result;
		$notification         = $this->build_notification();
		$received             = array();
		add_filter(
			'woocommerce_customer_stock_notification_pre_send',
			function ( $pre, $filtered_notification, $product ) use ( $handled, &$received ) {
				$received = array( $pre, $filtered_notification->get_id(), $product->get_id() );
				return $handled;
			},
			10,
			3
		);

		$this->assertSame( $expected, $this->sut->deliver_stock_notification( $notification ) );
		$this->assertSame( array( null, $notification->get_id(), $notification->get_product_id() ), $received );
		$this->assertSame( null === $handled, isset( $this->sent_to[ $notification->get_user_email() ] ), 'The Core email should only go out when the filter returns null.' );
	}

	/**
	 * Data provider for test_deliver_stock_notification_honours_pre_send_filter.
	 *
	 * @return array[]
	 */
	public function pre_send_filter_provider(): array {
		return array(
			'null: Core sends'          => array( null, true, true ),
			'null: Core email not sent' => array( null, false, false ),
			'true: handled'             => array( true, true, true ),
			'false: failed'             => array( false, true, false ),
			'WP_Error: failed'          => array( new \WP_Error( 'delivery_failed', 'Provider unreachable.' ), true, false ),
			'string: failed'            => array( 'sent', true, false ),
		);
	}

	/**
	 * @testdox Should log a warning naming the notification whenever the pre-send filter does not report success.
	 *
	 * @dataProvider pre_send_filter_failure_provider
	 *
	 * @param mixed  $handled  What the `woocommerce_customer_stock_notification_pre_send` filter returns.
	 * @param string $expected Text the logged warning must contain.
	 */
	public function test_deliver_stock_notification_logs_a_warning_when_the_pre_send_filter_fails( $handled, string $expected ): void {
		$notification = $this->build_notification();

		$logger = $this->getMockBuilder( \WC_Logger_Interface::class )->getMock();
		$logger->expects( $this->once() )
			->method( 'warning' )
			->with(
				$this->logicalAnd( $this->stringContains( (string) $notification->get_id() ), $this->stringContains( $expected ) ),
				$this->callback( fn( $context ) => 'wc-customer-stock-notifications' === $context['source'] && $notification->get_id() === $context['notification_id'] )
			);
		$use_logger = function () use ( $logger ) {
			return $logger;
		};
		add_filter( 'woocommerce_logging_class', $use_logger );
		$take_over = function () use ( $handled ) {
			return $handled;
		};
		add_filter( 'woocommerce_customer_stock_notification_pre_send', $take_over );

		$result = $this->sut->deliver_stock_notification( $notification );

		remove_filter( 'woocommerce_customer_stock_notification_pre_send', $take_over );
		remove_filter( 'woocommerce_logging_class', $use_logger );

		$this->assertFalse( $result );
		$this->assertEmpty( $this->sent_to );
	}

	/**
	 * Data provider for test_deliver_stock_notification_logs_a_warning_when_the_pre_send_filter_fails.
	 *
	 * @return array[]
	 */
	public function pre_send_filter_failure_provider(): array {
		return array(
			'false'    => array( false, 'returned false' ),
			'WP_Error' => array( new \WP_Error( 'delivery_failed', 'Provider unreachable.' ), 'Provider unreachable.' ),
			'string'   => array( 'sent', 'returned string' ),
			'integer'  => array( 1, 'returned integer' ),
		);
	}

	/**
	 * @testdox Should log a warning instead of failing silently when the email class is missing from the mailer.
	 */
	public function test_send_verify_email_logs_a_warning_when_the_email_is_not_registered() {
		$notification = $this->build_notification();

		$logger = $this->getMockBuilder( \WC_Logger_Interface::class )->getMock();
		$logger->expects( $this->once() )
			->method( 'warning' )
			->with( $this->stringContains( 'WC_Email_Customer_Stock_Notification_Verify' ) );
		$use_logger = function () use ( $logger ) {
			return $logger;
		};
		add_filter( 'woocommerce_logging_class', $use_logger );

		$drop_bis_emails = function ( $emails ) {
			unset( $emails['WC_Email_Customer_Stock_Notification_Verify'] );
			return $emails;
		};
		add_filter( 'woocommerce_email_classes', $drop_bis_emails, 20 );
		$this->reset_email_singleton();

		$this->sut->send_verify_email( $notification );

		remove_filter( 'woocommerce_email_classes', $drop_bis_emails, 20 );
		remove_filter( 'woocommerce_logging_class', $use_logger );

		$this->assertEmpty( $this->sent_to );
	}

	/**
	 * @testdox Should dispatch the verify email to the notification's user email when send_verify_email is called.
	 */
	public function test_send_verify_email_prepares_verify_email_for_notification() {
		$notification = $this->build_notification();

		$this->sut->send_verify_email( $notification );

		$emails = WC()->mailer()->get_emails();
		$verify = $emails['WC_Email_Customer_Stock_Notification_Verify'];
		$this->assertSame( $notification->get_user_email(), $verify->get_recipient() );
		// Behavior assertion: the trigger path actually dispatched mail to the expected recipient.
		$this->assertArrayHasKey( $notification->get_user_email(), $this->sent_to );
	}

	/**
	 * @testdox Should dispatch the verified email to the notification's user email when send_verified_email is called.
	 */
	public function test_send_verified_email_prepares_verified_email_for_notification() {
		$notification = $this->build_notification();

		$this->sut->send_verified_email( $notification );

		$emails   = WC()->mailer()->get_emails();
		$verified = $emails['WC_Email_Customer_Stock_Notification_Verified'];
		$this->assertSame( $notification->get_user_email(), $verified->get_recipient() );
		// Behavior assertion: the trigger path actually dispatched mail to the expected recipient.
		$this->assertArrayHasKey( $notification->get_user_email(), $this->sent_to );
	}

	/**
	 * @testdox Should not save the notification or create an unsubscribe key while sending the stock email.
	 */
	public function test_send_stock_notification_email_does_not_save_or_link_to_unsubscribe() {
		$notification = $this->build_notification();
		$updates      = 0;
		$count        = function () use ( &$updates ) {
			++$updates;
		};
		add_action( 'woocommerce_update_stock_notification', $count );

		$this->sut->send_stock_notification_email( $notification );

		remove_action( 'woocommerce_update_stock_notification', $count );
		$this->assertSame( 0, $updates );
		$this->assertCount( 1, $this->sent_messages );
		$this->assertStringNotContainsString( 'email_link_action=unsubscribe', $this->sent_messages[0] );
		$this->assertEmpty( $notification->get_meta( 'unsubscribe_action_key' ), 'The stock email must not create an unsubscribe key.' );
	}

	/**
	 * @testdox Should build the $email_method action link on home_url() when WordPress core lives in a subdirectory.
	 * @dataProvider provider_email_send_methods
	 *
	 * @param string $email_method EmailManager method that sends the email.
	 */
	public function test_email_action_link_uses_home_url_when_core_is_in_subdirectory( string $email_method ) {
		add_filter( 'option_home', fn() => 'https://shop.example' );
		add_filter( 'option_siteurl', fn() => 'https://shop.example/wp' );
		$notification = $this->build_notification();

		$this->sut->$email_method( $notification );

		$this->assertCount( 1, $this->sent_messages );
		$this->assertStringContainsString( 'https://shop.example/?email_link_action=', $this->sent_messages[0] );
		$this->assertStringNotContainsString( 'https://shop.example/wp', $this->sent_messages[0] );
	}

	/**
	 * EmailManager methods that send a BIS email with an action link.
	 *
	 * @return array<string, array<string>>
	 */
	public function provider_email_send_methods(): array {
		return array(
			'verify'   => array( 'send_verify_email' ),
			'verified' => array( 'send_verified_email' ),
		);
	}

	/**
	 * @testdox Should show the manage link when the account page is reachable, and unsubscribe only in the signed-up email for guests or when it isn't.
	 * @testWith [false, false, "stock-notifications", false, false, true, false]
	 *           [false, false, "restock-alerts", false, false, true, false]
	 *           [false, false, "", false, false, false, false]
	 *           [false, true, "stock-notifications", false, false, false, false]
	 *           [false, true, "", false, false, false, false]
	 *           [false, true, "stock-notifications", false, true, true, false]
	 *           [false, true, "", false, true, false, false]
	 *           [true, false, "stock-notifications", false, false, true, false]
	 *           [true, false, "restock-alerts", false, false, true, false]
	 *           [true, false, "", false, false, false, true]
	 *           [true, true, "stock-notifications", false, false, false, true]
	 *           [true, true, "", false, false, false, true]
	 *           [true, true, "stock-notifications", false, true, true, true]
	 *           [true, true, "", false, true, false, true]
	 *           [false, false, "stock-notifications", true, false, true, false]
	 *           [false, false, "restock-alerts", true, false, true, false]
	 *           [false, false, "", true, false, false, false]
	 *           [false, true, "stock-notifications", true, false, false, false]
	 *           [false, true, "", true, false, false, false]
	 *           [false, true, "stock-notifications", true, true, true, false]
	 *           [false, true, "", true, true, false, false]
	 *           [true, false, "stock-notifications", true, false, true, false]
	 *           [true, false, "restock-alerts", true, false, true, false]
	 *           [true, false, "", true, false, false, true]
	 *           [true, true, "stock-notifications", true, false, false, true]
	 *           [true, true, "", true, false, false, true]
	 *           [true, true, "stock-notifications", true, true, true, true]
	 *           [true, true, "", true, true, false, true]
	 *
	 * @param bool   $verified           Whether to render the signed-up email instead of the back-in-stock email.
	 * @param bool   $guest              Whether the signup belongs to a guest.
	 * @param string $endpoint           The configured account endpoint.
	 * @param bool   $plain_text         Whether to render the plain-text email instead of HTML.
	 * @param bool   $registration       Whether customers can create an account on the My Account page.
	 * @param bool   $expect_manage      Whether the email should link to the notifications page.
	 * @param bool   $expect_unsubscribe Whether the email should have an unsubscribe link.
	 */
	public function test_email_footer_links( bool $verified, bool $guest, string $endpoint, bool $plain_text, bool $registration, bool $expect_manage, bool $expect_unsubscribe ): void {
		update_option( MyAccountEndpoint::ENDPOINT_OPTION, $endpoint );
		update_option( 'woocommerce_enable_myaccount_registration', $registration ? 'yes' : 'no' );
		new MyAccountEndpoint();
		WC()->query->init_query_vars();
		$notification = $this->build_notification();
		if ( ! $guest ) {
			$notification->set_user_id( self::factory()->user->create( array( 'role' => 'customer' ) ) );
			$notification->save();
		}

		$emails = WC()->mailer()->get_emails();
		$sut    = $emails[ $verified ? 'WC_Email_Customer_Stock_Notification_Verified' : 'WC_Email_Customer_Stock_Notification' ];
		$sut->prepare_email( $notification );
		$notification->save();
		$content = $plain_text ? $sut->get_content_plain() : $sut->get_content_html();
		$prompt  = 'Create an account or log in with this email address to manage your notifications.';

		$manage_links = $this->get_links( $content, '/(?<!back-in-)stock-notifications|restock-alerts/' );
		if ( $expect_manage ) {
			$this->assertCount( 1, $manage_links, 'The email must link to the notifications page once.' );
			parse_str( (string) wp_parse_url( $manage_links[0], PHP_URL_QUERY ), $query );
			$this->assertSame( wc_get_account_endpoint_url( $endpoint ), remove_query_arg( array( 'utm_source', 'utm_medium' ), $manage_links[0] ) );
			$this->assertSame( 'back-in-stock-notifications', $query['utm_source'] );
			$this->assertSame( 'email', $query['utm_medium'] );
			$this->assertStringContainsString( 'Manage notifications', $content );
		} else {
			$this->assertSame( array(), $manage_links, 'The email must not link to the notifications page.' );
			$this->assertStringNotContainsString( 'Manage notifications', $content );
		}
		if ( $guest && $expect_manage ) {
			$this->assertStringContainsString( $prompt, $content );
		} else {
			$this->assertStringNotContainsString( $prompt, $content );
		}

		$unsubscribe_links = $this->get_links( $content, '/email_link_action=unsubscribe/' );
		if ( $expect_unsubscribe ) {
			$this->assertCount( 1, $unsubscribe_links, 'The email must have one unsubscribe link.' );
			parse_str( (string) wp_parse_url( $unsubscribe_links[0], PHP_URL_QUERY ), $query );
			$this->assertTrue( ( new Notification( $notification->get_id() ) )->check_unsubscribe_key( $query['email_link_action_key'] ), 'The unsubscribe link must contain the persisted unsubscribe key.' );
			$this->assertSame( (string) $notification->get_id(), $query['notification_id'] );
		} else {
			$this->assertSame( array(), $unsubscribe_links, 'The email must not have an unsubscribe link.' );
			$this->assertStringNotContainsString( 'To stop receiving these messages,', $content );
		}
	}

	/**
	 * Find the URLs in an HTML or plain-text email that match a pattern.
	 *
	 * @param string $content The email content.
	 * @param string $pattern Regex the decoded URL must match.
	 * @return string[] The matching, decoded URLs.
	 */
	private function get_links( string $content, string $pattern ): array {
		preg_match_all( '#https?://[^\s"<]+#', $content, $matches );
		$urls = array_map(
			fn( $url ) => html_entity_decode( $url, ENT_QUOTES ),
			$matches[0]
		);
		return array_values( array_filter( $urls, fn( $url ) => 1 === preg_match( $pattern, $url ) ) );
	}

	/**
	 * @testdox Should include the confirm link and how long it stays active in the plain-text verify email.
	 */
	public function test_plain_verify_email_includes_confirm_link_and_expiration(): void {
		$notification = $this->build_notification();
		$sut          = WC()->mailer()->get_emails()['WC_Email_Customer_Stock_Notification_Verify'];
		$sut->prepare_email( $notification );

		$content = $sut->get_content_plain();

		$this->assertMatchesRegularExpression( '/^Confirm: https?:\/\/\S*email_link_action=verify\S*$/m', html_entity_decode( $content, ENT_QUOTES ) );
		$minutes = (int) floor( Config::get_verification_expiration_time_threshold() / 60 );
		$this->assertStringContainsString( "This link will remain active for {$minutes} minutes.", $content );
	}

	/**
	 * @testdox Should include the product name, attributes, price and product link in the plain-text back in stock email for a $_dataName.
	 * @dataProvider provide_product_types
	 *
	 * @param bool $on_sale_variation Whether to notify about a variation on sale instead of a simple product.
	 */
	public function test_plain_stock_notification_email_includes_product_details( bool $on_sale_variation ): void {
		( new EmailTemplatesController() )->register_template_hooks();
		$product = null;
		if ( $on_sale_variation ) {
			$product = wc_get_product( \WC_Helper_Product::create_variation_product()->get_children()[0] );
			$product->set_sale_price( '5' );
			$product->save();
		}
		$notification = $this->build_notification( $product );
		$product      = $notification->get_product();
		$sut          = WC()->mailer()->get_emails()['WC_Email_Customer_Stock_Notification'];
		$sut->prepare_email( $notification );
		$sut->email_type = 'plain';

		$content = $sut->get_content();

		$this->assertMatchesRegularExpression( '/^' . preg_quote( $product->get_name(), '/' ) . '$/m', $content );
		$this->assertSame( 1, substr_count( $content, $this->get_plain_price( $product->get_regular_price() ) ), 'The regular price must appear once.' );
		if ( $on_sale_variation ) {
			$this->assertSame( 1, substr_count( $content, $this->get_plain_price( $product->get_sale_price() ) ), 'The sale price must appear once.' );
			$this->assertStringContainsString(
				sprintf( 'Original price was: %s. Current price is: %s.', $this->get_plain_price( $product->get_regular_price() ), $this->get_plain_price( $product->get_sale_price() ) ),
				$content
			);
			$this->assertStringContainsString( $notification->get_product_formatted_variation_list( true ), $content );
		}
		$product_links = $this->get_links( $content, '#^' . preg_quote( $product->get_permalink(), '#' ) . '#' );
		$this->assertCount( 1, $product_links, 'The email must link to the product once.' );
	}

	/**
	 * Data provider for the plain-text product details test.
	 *
	 * @return array<string,array{bool}>
	 */
	public function provide_product_types(): array {
		return array(
			'simple product'    => array( false ),
			'variation on sale' => array( true ),
		);
	}

	/**
	 * @testdox Should keep text added through the price HTML filter in the plain-text back in stock email for a product on sale.
	 */
	public function test_plain_stock_notification_email_keeps_filtered_sale_price_text(): void {
		( new EmailTemplatesController() )->register_template_hooks();
		$product = WC_Helper_Product::create_simple_product();
		$product->set_sale_price( '5' );
		$product->save();
		add_filter(
			'woocommerce_get_price_html',
			function ( $price_html ) {
				return $price_html . ' / month';
			}
		);
		$sut = WC()->mailer()->get_emails()['WC_Email_Customer_Stock_Notification'];
		$sut->prepare_email( $this->build_notification( $product ) );
		$sut->email_type = 'plain';

		$content = $sut->get_content();

		$this->assertStringContainsString( ' / month', $content );
		$this->assertSame( 1, substr_count( $content, $this->get_plain_price( $product->get_sale_price() ) ), 'The sale price must appear once.' );
	}

	/**
	 * @testdox Should show each amount once in the plain-text back in stock email when the hidden price copies use single quotes.
	 */
	public function test_plain_stock_notification_email_strips_single_quoted_hidden_price_copies(): void {
		( new EmailTemplatesController() )->register_template_hooks();
		$product = WC_Helper_Product::create_simple_product();
		$product->set_sale_price( '5' );
		$product->save();
		add_filter(
			'woocommerce_get_price_html',
			function ( $price_html ) {
				return str_replace( 'aria-hidden="true"', "aria-hidden='true'", $price_html );
			}
		);
		$sut = WC()->mailer()->get_emails()['WC_Email_Customer_Stock_Notification'];
		$sut->prepare_email( $this->build_notification( $product ) );
		$sut->email_type = 'plain';

		$content = $sut->get_content();

		$this->assertSame( 1, substr_count( $content, $this->get_plain_price( $product->get_sale_price() ) ), 'The sale price must appear once.' );
		$this->assertSame( 1, substr_count( $content, $this->get_plain_price( $product->get_regular_price() ) ), 'The regular price must appear once.' );
	}

	/**
	 * @testdox Should show each end of the price range once in the plain-text back in stock email for a variable product.
	 */
	public function test_plain_stock_notification_email_shows_price_range_once(): void {
		( new EmailTemplatesController() )->register_template_hooks();
		$product = WC_Helper_Product::create_variation_product();
		$sut     = WC()->mailer()->get_emails()['WC_Email_Customer_Stock_Notification'];
		$sut->prepare_email( $this->build_notification( $product ) );
		$sut->email_type = 'plain';

		$content = $sut->get_content();

		$this->assertSame( 1, substr_count( $content, $this->get_plain_price( (string) $product->get_variation_price( 'min' ) ) ), 'The lowest price must appear once.' );
		$this->assertSame( 1, substr_count( $content, $this->get_plain_price( (string) $product->get_variation_price( 'max' ) ) ), 'The highest price must appear once.' );
	}

	/**
	 * @testdox Should fall back to the full price text in the plain-text back in stock email when a filter removes the screen-reader text.
	 */
	public function test_plain_stock_notification_email_falls_back_when_screen_reader_text_is_removed(): void {
		( new EmailTemplatesController() )->register_template_hooks();
		$product = WC_Helper_Product::create_simple_product();
		$product->set_sale_price( '5' );
		$product->save();
		add_filter(
			'woocommerce_get_price_html',
			function ( $price_html ) {
				return preg_replace( '#<span class="screen-reader-text">.*?</span>#s', '', $price_html );
			}
		);
		$sut = WC()->mailer()->get_emails()['WC_Email_Customer_Stock_Notification'];
		$sut->prepare_email( $this->build_notification( $product ) );
		$sut->email_type = 'plain';

		$content = $sut->get_content();

		$this->assertStringContainsString( $this->get_plain_price( $product->get_regular_price() ), $content );
		$this->assertStringContainsString( $this->get_plain_price( $product->get_sale_price() ), $content );
	}

	/**
	 * Format a price as it appears in a plain-text email.
	 *
	 * @param string $price The raw price.
	 * @return string
	 */
	private function get_plain_price( string $price ): string {
		return wp_strip_all_tags( html_entity_decode( wc_price( $price ), ENT_QUOTES ) );
	}

	/**
	 * Build a persisted notification for the given product, or a new in-stock simple product.
	 *
	 * @param \WC_Product|null $product Product to notify about.
	 * @return Notification
	 */
	private function build_notification( ?\WC_Product $product = null ): Notification {
		$product = $product ?? WC_Helper_Product::create_simple_product();

		$notification = new Notification();
		$notification->set_product_id( $product->get_id() );
		$notification->set_status( NotificationStatus::PENDING );
		$notification->set_user_email( 'customer@example.com' );
		$notification->save();

		return $notification;
	}
}
