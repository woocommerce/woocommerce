<?php
declare( strict_types = 1 );

/**
 * WC_Email_Customer_Review_Request test.
 *
 * @covers WC_Email_Customer_Review_Request
 */
class WC_Email_Customer_Review_Request_Test extends \WC_Unit_Test_Case {

	/**
	 * The System Under Test.
	 *
	 * @var WC_Email_Customer_Review_Request
	 */
	private $sut;

	/**
	 * Load up the email classes since they aren't loaded by default.
	 *
	 * `WC_Emails::init()` only registers the review-request email class
	 * when the `customer_review_request` feature flag is on, so the suite
	 * has to enable the option (and re-init the mailer to pick up the
	 * flag change) before exercising the mailer-level registration. Doing
	 * it here makes every test self-contained rather than relying on the
	 * incidental order of other OrderReviews suites that also flip the flag.
	 */
	public function setUp(): void {
		parent::setUp();

		update_option( 'woocommerce_feature_customer_review_request_enabled', 'yes' );

		$bootstrap = \WC_Unit_Tests_Bootstrap::instance();
		require_once $bootstrap->plugin_dir . '/includes/emails/class-wc-email.php';
		require_once $bootstrap->plugin_dir . '/includes/emails/class-wc-email-customer-review-request.php';

		$this->ensure_review_order_page();

		WC()->mailer()->init();

		$this->sut = new WC_Email_Customer_Review_Request();
	}

	/**
	 * Reset the feature flag between tests so the suite doesn't leak the
	 * enabled state into unrelated test classes that assume the default.
	 */
	public function tearDown(): void {
		delete_option( 'woocommerce_feature_customer_review_request_enabled' );

		parent::tearDown();
	}

	/**
	 * Make sure the WC-managed Review Order page exists for tests that build a
	 * URL through the endpoint. The bootstrap install seeds the page, but the
	 * stored option can outlive the post across test runs, so re-create it
	 * defensively if `woocommerce_review_order_page_id` doesn't resolve.
	 */
	private function ensure_review_order_page(): void {
		$page_id = (int) get_option( 'woocommerce_review_order_page_id' );
		if ( $page_id > 0 && get_post( $page_id ) instanceof \WP_Post ) {
			return;
		}

		$new_page_id = wp_insert_post(
			array(
				'post_title'   => 'Review your order',
				'post_name'    => 'review-order',
				'post_status'  => 'publish',
				'post_type'    => 'page',
				'post_content' => '<!-- wp:shortcode -->[woocommerce_review_order]<!-- /wp:shortcode -->',
			)
		);
		if ( ! is_wp_error( $new_page_id ) && $new_page_id > 0 ) {
			update_option( 'woocommerce_review_order_page_id', $new_page_id );
		}
	}

	/**
	 * @testdox Email is disabled by default so it has no effect on sites that don't opt in.
	 */
	public function test_disabled_by_default(): void {
		// Option is intentionally unset, mirroring a fresh install.
		$this->assertFalse( $this->sut->is_enabled() );
	}

	/**
	 * @testdox Default delay is seven days and feeds the delay_seconds helper.
	 */
	public function test_default_delay_seconds(): void {
		$this->assertSame( 7 * DAY_IN_SECONDS, $this->sut->get_delay_seconds() );
	}

	/**
	 * @testdox Admin-entered delay_days is clamped to 1..60 before conversion.
	 */
	public function test_delay_days_is_clamped(): void {
		$this->sut->update_option( 'delay_days', '0' );
		$this->assertSame( 1 * DAY_IN_SECONDS, $this->sut->get_delay_seconds() );

		$this->sut->update_option( 'delay_days', '200' );
		$this->assertSame( 60 * DAY_IN_SECONDS, $this->sut->get_delay_seconds() );

		$this->sut->update_option( 'delay_days', '14' );
		$this->assertSame( 14 * DAY_IN_SECONDS, $this->sut->get_delay_seconds() );
	}

	/**
	 * @testdox A negative stored delay_days clamps to MIN_DELAY_DAYS rather than flipping positive.
	 */
	public function test_delay_days_clamps_negative_to_minimum(): void {
		$this->sut->update_option( 'delay_days', '-5' );
		$this->assertSame( 1 * DAY_IN_SECONDS, $this->sut->get_delay_seconds() );
	}

	/**
	 * @testdox The woocommerce_review_request_delay_seconds filter wins over the admin setting.
	 */
	public function test_delay_seconds_filter_overrides_setting(): void {
		$this->sut->update_option( 'delay_days', '7' );

		$override = static function () {
			return 90;
		};
		add_filter( 'woocommerce_review_request_delay_seconds', $override );

		$this->assertSame( 90, $this->sut->get_delay_seconds() );
	}

	/**
	 * @testdox Review Order URL references the review-order endpoint and carries the order key.
	 */
	public function test_review_order_url_shape(): void {
		$order = \Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper::create_order();
		$this->sut->trigger( $order->get_id() );

		$url = $this->sut->get_review_order_url();

		// wc_get_endpoint_url renders as "review-order/{id}/" on pretty permalinks
		// and "review-order={id}" on plain permalinks — accept either.
		$this->assertMatchesRegularExpression(
			'#review-order[/=]' . $order->get_id() . '#',
			$url
		);
		$this->assertStringContainsString( 'key=' . $order->get_order_key(), $url );
	}

	/**
	 * @testdox get_review_order_url returns empty string when no order is bound.
	 */
	public function test_review_order_url_empty_without_order(): void {
		$this->assertSame( '', $this->sut->get_review_order_url() );
	}

	/**
	 * @testdox woocommerce_review_order_url filter can replace the generated URL.
	 */
	public function test_review_order_url_filterable(): void {
		$order = \Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper::create_order();
		$this->sut->trigger( $order->get_id() );

		$override = static function () {
			return 'https://example.test/custom';
		};
		add_filter( 'woocommerce_review_order_url', $override );

		$this->assertSame( 'https://example.test/custom', $this->sut->get_review_order_url() );
	}

	/**
	 * @testdox Settings form exposes the delay_days field alongside the standard WC_Email fields.
	 */
	public function test_form_fields_expose_delay(): void {
		$this->sut->init_form_fields();

		$this->assertArrayHasKey( 'enabled', $this->sut->form_fields );
		$this->assertArrayHasKey( 'delay_days', $this->sut->form_fields );
		$this->assertSame( 'number', $this->sut->form_fields['delay_days']['type'] );
		$this->assertSame( '1', $this->sut->form_fields['delay_days']['custom_attributes']['min'] );
		$this->assertSame( '60', $this->sut->form_fields['delay_days']['custom_attributes']['max'] );
	}

	/**
	 * @testdox Class registers as a known WC_Email so the WC Settings > Emails page renders it.
	 */
	public function test_is_registered_with_wc_emails(): void {
		$emails = WC()->mailer()->get_emails();

		$this->assertArrayHasKey( 'WC_Email_Customer_Review_Request', $emails );
	}

	/**
	 * @testdox Calling trigger() with an invalid order id after a valid call does not dispatch to the previous recipient.
	 */
	public function test_trigger_clears_state_on_invalid_order(): void {
		$this->sut->update_option( 'enabled', 'yes' );
		$this->sut->enabled = 'yes';

		$order = \Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper::create_order();

		// First call populates recipient + placeholders from a valid order.
		$this->sut->trigger( $order->get_id() );

		// Second call with an invalid id should not fall through with the previous state.
		$mailer = tests_retrieve_phpmailer_instance();
		$before = count( $mailer->mock_sent );
		$this->sut->trigger( 0 );
		$after = count( $mailer->mock_sent );

		$this->assertSame( $before, $after, 'trigger() must not send to the previous order\'s recipient when called with an invalid id.' );
		$this->assertSame( '', $this->sut->recipient );
		$this->assertFalse( $this->sut->object );
	}

	/**
	 * @testdox trigger() is a no-op when the email is disabled (default state).
	 */
	public function test_trigger_is_noop_when_disabled(): void {
		$order = \Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper::create_order();

		$mailer = tests_retrieve_phpmailer_instance();
		$before = count( $mailer->mock_sent );
		$this->sut->trigger( $order->get_id() );
		$after = count( $mailer->mock_sent );

		$this->assertSame( $before, $after, 'Disabled review-request email must not dispatch any mail.' );
	}

	/**
	 * @testdox trigger() refuses to send when the order is no longer in an eligible status.
	 *
	 * Defence-in-depth against the scheduler missing a transition out of
	 * `completed` (WOOPLUG-6672): even if the action fires, the email must
	 * not go out for an order that is no longer eligible.
	 */
	public function test_trigger_skips_when_order_not_in_eligible_status(): void {
		$this->sut->update_option( 'enabled', 'yes' );
		$this->sut->enabled = 'yes';

		$order = \Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper::create_order();
		$order->set_status( 'completed' );
		$order->save();
		$order->set_status( 'processing' );
		$order->save();

		$mailer = tests_retrieve_phpmailer_instance();
		$before = count( $mailer->mock_sent );
		$this->sut->trigger( $order->get_id() );
		$after = count( $mailer->mock_sent );

		$this->assertSame( $before, $after, 'Review-request email must not dispatch for non-eligible status.' );
	}

	/**
	 * @testdox trigger() skips orders whose items all have reviews disabled.
	 *
	 * Eligibility can change between scheduling and sending — e.g. the admin
	 * disables product reviews site-wide during the delay window — so the
	 * email gates on `ItemEligibility::has_actionable_items()` at send time.
	 */
	public function test_trigger_skips_when_no_actionable_items(): void {
		$this->sut->update_option( 'enabled', 'yes' );
		$this->sut->enabled = 'yes';

		$product = \WC_Helper_Product::create_simple_product();
		$product->set_reviews_allowed( false );
		$product->save();

		$order = \Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper::create_order( 1, $product );
		$order->set_status( 'completed' );
		$order->save();

		$mailer = tests_retrieve_phpmailer_instance();
		$before = count( $mailer->mock_sent );
		$this->sut->trigger( $order->get_id() );
		$after = count( $mailer->mock_sent );

		$this->assertSame( $before, $after, 'Review-request email must not dispatch when nothing on the order is reviewable.' );
	}

	/**
	 * @testdox trigger() skips an order without a billing email, even when a filter supplies the recipient.
	 * @testWith ["", 0]
	 *           ["customer@example.com", 1]
	 *
	 * @param string $billing_email Billing email of the order.
	 * @param int    $expected      Expected number of emails.
	 */
	public function test_trigger_requires_a_billing_email( string $billing_email, int $expected ): void {
		$this->sut->update_option( 'enabled', 'yes' );
		$this->sut->enabled = 'yes';
		add_filter(
			'woocommerce_email_recipient_customer_review_request',
			function () {
				return 'someone@example.com';
			}
		);

		// A guest order, since saving fills an empty billing email from the customer's account.
		$order = \Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper::create_order( 0 );
		$order->set_billing_email( $billing_email );
		$order->set_status( 'completed' );
		$order->save();

		$mailer = tests_retrieve_phpmailer_instance();
		$before = count( $mailer->mock_sent );
		$this->sut->trigger( $order->get_id() );

		$this->assertSame( $expected, count( $mailer->mock_sent ) - $before );
	}

	/**
	 * @testdox trigger() follows the sign-in and registration settings at send time for a guest order.
	 * @dataProvider provider_guest_sign_in_settings
	 *
	 * @param array $options     Options to set after the order is completed.
	 * @param bool  $has_account Whether an account uses the order's billing email.
	 * @param int   $expected    Expected number of emails.
	 */
	public function test_trigger_skips_guests_who_cannot_sign_in( array $options, bool $has_account, int $expected ): void {
		$order = \Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper::create_order( 0 );
		$order->set_billing_email( 'guest@example.com' );
		$order->set_status( 'completed' );
		$order->save();

		if ( $has_account ) {
			self::factory()->user->create( array( 'user_email' => 'guest@example.com' ) );
		}
		update_option( 'woocommerce_myaccount_page_id', self::factory()->post->create( array( 'post_type' => 'page' ) ) );
		foreach ( $options as $name => $value ) {
			update_option( $name, $value );
		}

		$this->assertSame( $expected, $this->count_emails_sent_for( $order ) );

		// The result is the same when an admin runs the scheduled action by hand.
		wp_set_current_user( 1 );
		$this->assertSame( $expected, $this->count_emails_sent_for( $order ) );
	}

	/**
	 * Settings that decide whether a guest can sign in to review.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: bool, 2: int}>
	 */
	public function provider_guest_sign_in_settings(): array {
		$account_page   = 'woocommerce_myaccount_page_id';
		$registration   = 'woocommerce_enable_myaccount_registration';
		$login_required = array(
			'comment_registration' => 1,
			$registration          => 'no',
			'users_can_register'   => 0,
		);

		return array(
			'sign-in not required'                => array( array( $registration => 'no' ), false, 1 ),
			'verified owners only'                => array( array( 'woocommerce_review_rating_verification_required' => 'yes' ), false, 1 ),
			'cannot register'                     => array( $login_required, false, 0 ),
			'cannot register, but has account'    => array( $login_required, true, 1 ),
			'can register on My Account'          => array( array_merge( $login_required, array( $registration => 'yes' ) ), false, 1 ),
			'My Account registration is off'      => array( array_merge( $login_required, array( 'users_can_register' => 1 ) ), false, 0 ),
			'no My Account page, can register'    => array(
				array_merge(
					$login_required,
					array(
						'users_can_register' => 1,
						$account_page        => 0,
					)
				),
				false,
				1,
			),
			'no My Account page, cannot register' => array( array_merge( $login_required, array( $account_page => 0 ) ), false, 0 ),
		);
	}

	/**
	 * @testdox trigger() sends to a customer with an account, even when nobody can register and the billing email differs.
	 */
	public function test_trigger_sends_to_registered_customers_when_registration_is_off(): void {
		update_option( 'comment_registration', 1 );
		update_option( 'woocommerce_enable_myaccount_registration', 'no' );
		$order = \Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper::create_order( self::factory()->user->create() );
		$order->set_billing_email( 'other-address@example.com' );
		$order->set_status( 'completed' );
		$order->save();

		$this->assertSame( 1, $this->count_emails_sent_for( $order ) );
	}

	/**
	 * @testdox trigger() skips an order whose personal data was erased.
	 */
	public function test_trigger_skips_erased_orders(): void {
		$order = \Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper::create_order( 0 );
		$order->set_status( 'completed' );
		$order->save();
		$this->assertSame( 1, $this->count_emails_sent_for( $order ) );

		WC_Privacy_Erasers::remove_order_personal_data( $order );

		$this->assertSame( 0, $this->count_emails_sent_for( $order ) );
	}

	/**
	 * @testdox trigger() skips an order that still points to a deleted account.
	 */
	public function test_trigger_skips_orders_of_missing_accounts(): void {
		$customer_id = self::factory()->user->create();
		$order       = \Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper::create_order( $customer_id );
		$order->set_status( 'completed' );
		$order->save();
		$this->assertSame( 1, $this->count_emails_sent_for( $order ) );

		remove_action( 'deleted_user', 'wc_reset_order_customer_id_on_deleted_user' );
		wp_delete_user( $customer_id );

		$this->assertSame( 0, $this->count_emails_sent_for( $order ) );
	}

	/**
	 * Trigger the email for an order and count what was sent.
	 *
	 * @param WC_Order $order The order.
	 */
	private function count_emails_sent_for( WC_Order $order ): int {
		$this->sut->update_option( 'enabled', 'yes' );
		$this->sut->enabled = 'yes';

		$mailer = tests_retrieve_phpmailer_instance();
		$before = count( $mailer->mock_sent );
		$this->sut->trigger( $order->get_id() );

		return count( $mailer->mock_sent ) - $before;
	}

	/**
	 * @testdox The woocommerce_review_order_eligible_statuses filter widens the eligible set for trigger().
	 */
	public function test_trigger_eligible_statuses_filter_can_widen(): void {
		$this->sut->update_option( 'enabled', 'yes' );
		$this->sut->enabled = 'yes';

		$order = \Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper::create_order();
		$order->set_status( 'processing' );
		$order->save();

		$widen_statuses = static function () {
			return array( 'completed', 'processing' );
		};
		add_filter( 'woocommerce_review_order_eligible_statuses', $widen_statuses );

		$mailer = tests_retrieve_phpmailer_instance();
		$before = count( $mailer->mock_sent );
		try {
			$this->sut->trigger( $order->get_id() );
			$after = count( $mailer->mock_sent );
		} finally {
			remove_filter( 'woocommerce_review_order_eligible_statuses', $widen_statuses );
		}

		$this->assertSame( $before + 1, $after, 'Filter must allow non-default statuses to receive the email.' );
	}
}
