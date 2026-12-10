<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Abilities\Domain;

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Internal\Abilities\AbilitiesLoader;
use WC_Unit_Test_Case;

/**
 * Tests for the order-send-email ability.
 */
class OrderSendEmailTest extends WC_Unit_Test_Case {

	/**
	 * An administrator, who may edit any order, that every test starts as.
	 *
	 * @var int
	 */
	private static $administrator_id;

	/**
	 * Whether a test registered the ability again with extension emails.
	 *
	 * @var bool
	 */
	private bool $registered_again = false;

	/**
	 * Create the shared administrator.
	 *
	 * @param \WP_UnitTest_Factory $factory WordPress unit test factory.
	 */
	public static function wpSetUpBeforeClass( $factory ): void {
		self::$administrator_id = $factory->user->create( array( 'role' => 'administrator' ) );
	}

	/**
	 * Log in as the shared administrator.
	 */
	public function setUp(): void {
		parent::setUp();

		wp_set_current_user( self::$administrator_id );
	}

	/**
	 * Register the ability again without the extension emails of the test.
	 */
	public function tearDown(): void {
		if ( $this->registered_again ) {
			remove_all_filters( 'woocommerce_ability_order_send_email_emails' );
			$this->register_ability_again();
			$this->registered_again = false;
		}

		parent::tearDown();
	}

	/**
	 * @testdox Should send the named email to the billing email and keep the status.
	 *
	 * @dataProvider provider_order_emails
	 *
	 * @param string $email  Email name.
	 * @param string $status Order status.
	 */
	public function test_sends_named_email( string $email, string $status ): void {
		$order = $this->create_order( $status );
		$order->set_billing_email( 'customer@example.com' );
		$order->save();
		$mails   = array();
		$capture = static function ( $short_circuit, $atts ) use ( &$mails ) {
			unset( $short_circuit );
			$mails[] = $atts;
			return true;
		};
		add_filter( 'pre_wp_mail', $capture, 10, 2 );

		$result = wp_get_ability( 'woocommerce/order-send-email' )->execute(
			array(
				'id'    => $order->get_id(),
				'email' => $email,
			)
		);
		remove_filter( 'pre_wp_mail', $capture );

		$this->assertArrayHasKey( 'order_id', $result );
		$this->assertSame( $order->get_id(), $result['order_id'] );
		$this->assertArrayHasKey( 'email', $result );
		$this->assertSame( $email, $result['email'] );
		$this->assertCount( 1, $mails );
		$this->assertSame( 'customer@example.com', $mails[0]['to'] );
		$this->assertSame( $status, wc_get_order( $order->get_id() )->get_status() );
	}

	/**
	 * The emails that the order send email ability sends.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public function provider_order_emails(): array {
		return array(
			'invoice'    => array( 'invoice', 'pending' ),
			'processing' => array( 'processing', 'processing' ),
			'completed'  => array( 'completed', 'completed' ),
		);
	}

	/**
	 * @testdox Should refuse to send an order email that does not apply, and send nothing.
	 */
	public function test_refuses_an_email_that_does_not_apply(): void {
		$mails   = 0;
		$capture = static function () use ( &$mails ) {
			++$mails;
			return true;
		};

		$ability          = wp_get_ability( 'woocommerce/order-send-email' );
		$pending_order    = $this->create_order( 'pending' );
		$processing_order = $this->create_order( 'processing' );
		// Count only what the ability sends: moving the second order to processing can send its own emails.
		add_filter( 'pre_wp_mail', $capture );

		$mismatch = $ability->execute(
			array(
				'id'    => $pending_order->get_id(),
				'email' => 'completed',
			)
		);

		add_filter( 'woocommerce_order_get_billing_email', '__return_empty_string' );
		$no_recipient = $ability->execute(
			array(
				'id'    => $pending_order->get_id(),
				'email' => 'invoice',
			)
		);

		remove_filter( 'woocommerce_order_get_billing_email', '__return_empty_string' );

		add_filter( 'woocommerce_email_enabled_customer_processing_order', '__return_false' );
		$disabled = $ability->execute(
			array(
				'id'    => $processing_order->get_id(),
				'email' => 'processing',
			)
		);
		remove_filter( 'woocommerce_email_enabled_customer_processing_order', '__return_false' );
		remove_filter( 'pre_wp_mail', $capture );

		$this->assertSame( 'woocommerce_ability_order_email_status_mismatch', $mismatch->get_error_code() );
		$this->assertSame( 'woocommerce_ability_order_email_no_recipient', $no_recipient->get_error_code() );
		$this->assertSame( 'woocommerce_ability_order_email_disabled', $disabled->get_error_code() );
		$this->assertSame( 0, $mails );

		add_filter( 'pre_wp_mail', '__return_false' );
		$failed = $ability->execute(
			array(
				'id'    => $processing_order->get_id(),
				'email' => 'invoice',
			)
		);
		remove_filter( 'pre_wp_mail', '__return_false' );

		$this->assertSame( 'woocommerce_ability_order_email_send_failed', $failed->get_error_code() );
	}

	/**
	 * @testdox Should send the order emails that extensions add with the filter in their statuses only, and send a store email without a billing email.
	 */
	public function test_sends_the_order_emails_of_extensions(): void {
		$this->add_extension_order_emails();
		$on_hold_order = $this->create_order( 'on-hold' );
		$on_hold_order->set_billing_email( 'customer@example.com' );
		$on_hold_order->save();
		$pending_order = $this->create_order( 'pending' );
		$ability       = wp_get_ability( 'woocommerce/order-send-email' );
		$mails         = array();
		$capture       = static function ( $short_circuit, $atts ) use ( &$mails ) {
			unset( $short_circuit );
			$mails[] = $atts;
			return true;
		};
		add_filter( 'pre_wp_mail', $capture, 10, 2 );

		$on_hold = $ability->execute(
			array(
				'id'    => $on_hold_order->get_id(),
				'email' => 'test-ext/on-hold',
			)
		);
		$note    = $ability->execute(
			array(
				'id'    => $pending_order->get_id(),
				'email' => 'test-ext/note',
			)
		);
		add_filter( 'woocommerce_order_get_billing_email', '__return_empty_string' );
		$new_order = $ability->execute(
			array(
				'id'    => $pending_order->get_id(),
				'email' => 'test-ext/new-order',
			)
		);
		remove_filter( 'woocommerce_order_get_billing_email', '__return_empty_string' );
		$mismatch = $ability->execute(
			array(
				'id'    => $pending_order->get_id(),
				'email' => 'test-ext/on-hold',
			)
		);
		remove_filter( 'pre_wp_mail', $capture );

		$schema = $ability->get_input_schema()['properties']['email'];
		$this->assertSame( array( 'invoice', 'processing', 'completed', 'test-ext/on-hold', 'test-ext/note', 'test-ext/new-order' ), $schema['enum'] );
		$this->assertStringContainsString( 'test-ext/on-hold: Tells the customer that the order is on hold. Statuses: on-hold, failed.', $schema['description'] );
		$this->assertSame( 'test-ext/on-hold', $on_hold['email'] );
		$this->assertSame( 'test-ext/note', $note['email'] );
		$this->assertSame( 'test-ext/new-order', $new_order['email'] );
		$this->assertCount( 3, $mails );
		$this->assertSame( 'customer@example.com', $mails[0]['to'] );
		$this->assertStringContainsString( 'Pay the second payment.', $mails[1]['message'] );
		$this->assertSame( get_option( 'admin_email' ), $mails[2]['to'] );
		$this->assertSame( 'woocommerce_ability_order_email_status_mismatch', $mismatch->get_error_code() );
		$this->assertStringContainsString( 'on-hold, failed', $mismatch->get_error_message() );
		$this->assertStringContainsString( '(invoice, test-ext/note, test-ext/new-order)', $mismatch->get_error_message() );
	}

	/**
	 * @testdox Should drop an order email with invalid arguments from the filter, with a notice: $_dataName.
	 *
	 * @dataProvider provider_invalid_order_emails
	 *
	 * @param mixed $emails What the filter callback returns next to Core's emails, or instead of them when it is not an array.
	 */
	public function test_drops_an_invalid_order_email( $emails ): void {
		$this->setExpectedIncorrectUsage( 'woocommerce_ability_order_send_email_emails' );
		add_filter(
			'woocommerce_ability_order_send_email_emails',
			static function ( $core_emails ) use ( $emails ) {
				return is_array( $emails ) ? $core_emails + $emails : $emails;
			}
		);
		$this->register_ability_again();

		$schema = wp_get_ability( 'woocommerce/order-send-email' )->get_input_schema()['properties']['email'];

		$this->assertSame( array( 'invoice', 'processing', 'completed' ), $schema['enum'] );
	}

	/**
	 * Invalid returns of the order emails filter.
	 *
	 * @return array<string, array{0: mixed}>
	 */
	public function provider_invalid_order_emails(): array {
		$args = array(
			'email_class' => 'WC_Email_Customer_Note',
			'description' => 'Sends a note.',
		);

		return array(
			'integer key'             => array( array( $args ) ),
			'key without a namespace' => array( array( 'on-hold' => $args ) ),
			'arguments not an array'  => array( array( 'test-ext/note' => 'note' ) ),
			'no email class'          => array( array( 'test-ext/note' => array( 'description' => 'Sends a note.' ) ) ),
			'statuses not strings'    => array( array( 'test-ext/note' => $args + array( 'statuses' => array( 1 ) ) ) ),
			'trigger not callable'    => array( array( 'test-ext/note' => $args + array( 'trigger_callback' => 'not_a_function' ) ) ),
			'filter returns no array' => array( 'test-ext/note' ),
		);
	}

	/**
	 * @testdox Should point to the logs, not the mail setup, when the trigger callback of an extension order email throws.
	 */
	public function test_reports_a_throwing_trigger_callback(): void {
		$this->add_extension_order_emails(
			array(
				'test-ext/broken' => array(
					'email_class'      => 'WC_Email_Customer_Note',
					'description'      => 'Throws before it sends.',
					'trigger_callback' => static function () {
						throw new \RuntimeException( 'Broken template.' );
					},
				),
			)
		);

		$logger        = $this->getMockBuilder( \WC_Logger_Interface::class )->getMock();
		$logger_filter = static function () use ( $logger ) {
			return $logger;
		};
		$logger
			->expects( $this->once() )
			->method( 'error' )
			->with(
				$this->stringContains( 'Broken template.' ),
				$this->callback(
					static function ( $context ): bool {
						return 'extensible-abilities' === ( $context['source'] ?? null );
					}
				)
			);
		add_filter( 'woocommerce_logging_class', $logger_filter );

		try {
			$result = wp_get_ability( 'woocommerce/order-send-email' )->execute(
				array(
					'id'    => $this->create_order( 'pending' )->get_id(),
					'email' => 'test-ext/broken',
				)
			);
		} finally {
			remove_filter( 'woocommerce_logging_class', $logger_filter );
		}

		$this->assertSame( 'woocommerce_ability_order_email_send_failed', $result->get_error_code() );
		$this->assertStringContainsString( 'WooCommerce > Status > Logs', $result->get_error_message() );
	}

	/**
	 * Add order emails of an extension through the filter, then register the abilities again so the
	 * input schema lists them. Without `$emails`, adds one email sent with the default trigger in two
	 * statuses, one whose trigger takes other arguments, and a store email, both sent in any status.
	 *
	 * @param array<string, array<string, mixed>> $emails Emails to add instead of the default ones.
	 */
	private function add_extension_order_emails( array $emails = array() ): void {
		$emails += array(
			'test-ext/on-hold'   => array(
				'email_class' => 'WC_Email_Customer_On_Hold_Order',
				'description' => 'Tells the customer that the order is on hold.',
				'statuses'    => array( 'wc-on-hold', OrderStatus::FAILED ),
			),
			'test-ext/note'      => array(
				'email_class'      => 'WC_Email_Customer_Note',
				'description'      => 'Sends a reminder note.',
				'trigger_callback' => static function ( \WC_Email $email, \WC_Order $order ) {
					$email->trigger(
						array(
							'order_id'      => $order->get_id(),
							'customer_note' => 'Pay the second payment.',
						)
					);
				},
			),
			'test-ext/new-order' => array(
				'email_class' => 'WC_Email_New_Order',
				'description' => 'Tells the store about the order.',
			),
		);
		add_filter(
			'woocommerce_ability_order_send_email_emails',
			static function ( $core_emails ) use ( $emails ) {
				return array_merge( $core_emails, $emails );
			}
		);
		$this->register_ability_again();
	}

	/**
	 * Create an order with a status.
	 *
	 * @param string $status Order status.
	 * @return \WC_Order
	 */
	private function create_order( string $status ): \WC_Order {
		$order = \WC_Helper_Order::create_order();
		$order->set_status( $status );
		$order->save();

		return wc_get_order( $order->get_id() );
	}

	/**
	 * Register the ability again, so its input schema reads the emails filter again.
	 */
	private function register_ability_again(): void {
		$this->registered_again = true;
		wp_unregister_ability( 'woocommerce/order-send-email' );

		$callback = array( AbilitiesLoader::class, 'register_abilities' );
		add_action( 'wp_abilities_api_init', $callback );
		do_action( 'wp_abilities_api_init' ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- WordPress core action.
		remove_action( 'wp_abilities_api_init', $callback );
	}
}
