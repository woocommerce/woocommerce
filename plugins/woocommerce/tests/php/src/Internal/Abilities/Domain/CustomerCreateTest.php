<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Internal\Abilities\Domain;

use Automattic\Jetpack\Constants;
use Automattic\WooCommerce\Abilities\ExtensibleAbilities;
use Automattic\WooCommerce\Admin\API\Reports\Customers\DataStore as CustomersDataStore;
use Automattic\WooCommerce\Internal\Abilities\Domain\CustomerCreate;
use Automattic\WooCommerce\Internal\Email\DeferredEmailQueue;
use Automattic\WooCommerce\Tests\Internal\Abilities\ExtensibleAbilitiesTestTrait;
use WC_Unit_Test_Case;

/**
 * Tests the customer-create ability.
 */
class CustomerCreateTest extends WC_Unit_Test_Case {

	use ExtensibleAbilitiesTestTrait;

	private const EMAIL = 'jane@example.com';

	/**
	 * An administrator, who may create customers.
	 *
	 * @var int
	 */
	private static $user_id;

	/**
	 * Emails sent, as the arguments of wp_mail().
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $mails = array();

	/**
	 * Create the administrator.
	 *
	 * @param \WP_UnitTest_Factory $factory WordPress unit test factory.
	 */
	public static function wpSetUpBeforeClass( $factory ): void {
		self::$user_id = $factory->user->create( array( 'role' => 'administrator' ) );
	}

	/**
	 * Log in as the administrator, catch outgoing mail and use the test action queue.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->isolate_extensible_abilities();
		wp_set_current_user( self::$user_id );
		$this->mails = array();
		add_filter(
			'pre_wp_mail',
			function ( $short_circuit, $atts ) {
				unset( $short_circuit );
				$this->mails[] = $atts;
				return true;
			},
			10,
			2
		);
		add_filter( 'woocommerce_queue_class', fn() => \WC_Admin_Test_Action_Queue::class );
		$this->reset_queue_singleton();
	}

	/**
	 * Restore the deferred queue of WC_Emails and the action queue, which outlive the test.
	 */
	public function tearDown(): void {
		try {
			wc_get_container()->get( DeferredEmailQueue::class )->dispatch();
			$deferred_queue = new \ReflectionProperty( \WC_Emails::class, 'deferred_queue' );
			$deferred_queue->setAccessible( true );
			$deferred_queue->setValue( null, null );
			$this->reset_queue_singleton();
		} finally {
			parent::tearDown();
		}
	}

	/**
	 * @testdox Should create a customer with the sent names and addresses, and answer with its IDs only.
	 */
	public function test_creates_a_customer(): void {
		$result = $this->execute(
			array(
				'email'      => self::EMAIL,
				'first_name' => 'Jane',
				'last_name'  => "O'Doe",
				'billing'    => array(
					'address_1' => '1 Main St',
					'city'      => 'San Francisco',
					'state'     => 'CA',
					'postcode'  => '94110',
					'country'   => 'US',
					'email'     => 'billing@example.com',
				),
				'shipping'   => array(
					'city'    => 'Lisbon',
					'country' => 'PT',
				),
			)
		);

		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$user = get_user_by( 'email', self::EMAIL );
		$this->assertInstanceOf( \WP_User::class, $user );
		$this->assertSame( array( 'customer' ), $user->roles );
		$this->assertEquals(
			array(
				'customer' => array(
					'id'      => CustomersDataStore::get_customer_id_by_user_id( $user->ID ),
					'user_id' => $user->ID,
				),
			),
			$result,
			'The answer should hold no personal data, password or link.'
		);
		$this->assertGreaterThan( 0, $result['customer']['id'] );

		$customer = new \WC_Customer( $user->ID );
		$this->assertSame( 'Jane', $customer->get_first_name() );
		$this->assertSame( "O'Doe", $customer->get_last_name() );
		$this->assertSame( '1 Main St', $customer->get_billing_address_1() );
		$this->assertSame( 'CA', $customer->get_billing_state() );
		$this->assertSame( 'billing@example.com', $customer->get_billing_email() );
		$this->assertSame( 'Lisbon', $customer->get_shipping_city() );
		$this->assertSame( 'PT', $customer->get_shipping_country() );
	}

	/**
	 * @testdox Should leave out the customer ID when Analytics does not record the customer role.
	 */
	public function test_omits_the_id_without_an_analytics_row(): void {
		add_filter( 'woocommerce_analytics_customer_roles', fn() => array( 'subscriber' ) );

		$result = $this->execute( array( 'email' => self::EMAIL ) );

		$this->assertSame( array( 'user_id' ), array_keys( $result['customer'] ) );
	}

	/**
	 * @testdox Should refuse a registered email together with every bad address field, and create nothing.
	 */
	public function test_refuses_a_registered_email_and_bad_addresses(): void {
		self::factory()->user->create( array( 'user_email' => self::EMAIL ) );
		$before = count_users()['total_users'];

		$result = $this->execute(
			array(
				'email'    => self::EMAIL,
				'billing'  => array( 'country' => 'XX' ),
				'shipping' => array(
					'country' => 'US',
					'state'   => 'ZZ',
				),
			)
		);

		$this->assertWPError( $result );
		$this->assertSame(
			array(
				'woocommerce_customer_email_exists',
				'woocommerce_customer_billing_country_invalid',
				'woocommerce_customer_shipping_state_invalid',
			),
			$result->get_error_codes()
		);
		$this->assertSame( 409, $result->get_error_data()['status'] );
		$this->assertSame( $before, count_users()['total_users'] );
	}

	/**
	 * @testdox Should answer with the email_exists error when the email gets registered during the call.
	 */
	public function test_reports_an_email_registered_during_the_call(): void {
		$raced = false;
		add_filter(
			'woocommerce_new_customer_username',
			function ( $username ) use ( &$raced ) {
				if ( ! $raced ) {
					$raced = true;
					self::factory()->user->create( array( 'user_email' => self::EMAIL ) );
				}
				return $username;
			}
		);

		$result = $this->execute( array( 'email' => self::EMAIL ) );

		$this->assertTrue( $raced );
		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_customer_email_exists', $result->get_error_code() );
	}

	/**
	 * @testdox Should pass on the refusal of a registration hook without its HTML.
	 */
	public function test_passes_on_a_registration_refusal(): void {
		add_filter( 'woocommerce_registration_errors', fn() => new \WP_Error( 'blocked', '<strong>Error:</strong> Domain blocked.' ) );

		$result = $this->execute( array( 'email' => self::EMAIL ) );

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_customer_registration_refused', $result->get_error_code() );
		$this->assertSame( 'Error: Domain blocked.', $result->get_error_message() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
		$this->assertFalse( email_exists( self::EMAIL ) );
	}

	/**
	 * @testdox Should keep the details of a failed registration hook out of the answer, and leave the email free.
	 */
	public function test_hides_the_details_of_an_unexpected_failure(): void {
		add_action(
			'woocommerce_created_customer',
			static function (): void {
				throw new \RuntimeException( 'Secret detail' );
			}
		);

		$result = $this->execute( array( 'email' => self::EMAIL ) );

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_ability_save_failed', $result->get_error_code() );
		$this->assertStringNotContainsString( 'Secret', $result->get_error_message() );
		$this->assertFalse( email_exists( self::EMAIL ) );
	}

	/**
	 * @testdox Should leave the email free when a registration hook fails with a PHP error.
	 */
	public function test_leaves_the_email_free_after_a_php_error(): void {
		$registered = false;
		add_action(
			'woocommerce_created_customer',
			static function () use ( &$registered ): void {
				$registered = (bool) email_exists( self::EMAIL );
				throw new \Error( 'Failed.' );
			}
		);

		$result = $this->execute( array( 'email' => self::EMAIL ) );

		$this->assertTrue( $registered );
		$this->assertWPError( $result );
		$this->assertFalse( email_exists( self::EMAIL ) );
	}

	/**
	 * @testdox Should leave the email free when an extension changed it and the registration then fails.
	 */
	public function test_leaves_an_email_changed_by_an_extension_free(): void {
		$changed_email = 'changed@example.com';
		$registered    = false;
		add_filter(
			'woocommerce_new_customer_data',
			static function ( $data ) use ( $changed_email ) {
				$data['user_email'] = $changed_email;
				return $data;
			}
		);
		add_action(
			'woocommerce_created_customer',
			static function () use ( $changed_email, &$registered ): void {
				$registered = (bool) email_exists( $changed_email );
				throw new \RuntimeException( 'Failed.' );
			}
		);

		$result = $this->execute( array( 'email' => self::EMAIL ) );

		$this->assertTrue( $registered );
		$this->assertWPError( $result );
		$this->assertFalse( email_exists( $changed_email ) );
	}

	/**
	 * @testdox Should pass on the refusal by WordPress when an extension breaks the user data.
	 */
	public function test_reports_user_data_broken_by_an_extension(): void {
		add_filter( 'wp_pre_insert_user_data', static fn( $data ) => (object) $data );

		$result = $this->execute( array( 'email' => self::EMAIL ) );

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_customer_registration_refused', $result->get_error_code() );
		$this->assertFalse( email_exists( self::EMAIL ) );
	}

	/**
	 * @testdox Should report a failed save and send no email when the database refuses the new user.
	 */
	public function test_reports_a_failed_user_insert(): void {
		global $wpdb;
		$this->arrange_emails( false );
		$refused = false;
		add_filter(
			'query',
			static function ( $query ) use ( $wpdb, &$refused ) {
				if ( 0 !== strpos( $query, "INSERT INTO `{$wpdb->users}`" ) ) {
					return $query;
				}
				$refused = true;
				return '';
			}
		);

		$result = $this->execute( array( 'email' => self::EMAIL ) );

		$this->assertTrue( $refused );
		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_ability_save_failed', $result->get_error_code() );
		$this->assertSame( 500, $result->get_error_data()['status'] );
		$this->assertFalse( email_exists( self::EMAIL ) );
		$this->assertSame( array(), $this->mails );
	}

	/**
	 * @testdox Should refuse to run while Analytics is off.
	 */
	public function test_refuses_without_analytics(): void {
		update_option( 'woocommerce_analytics_enabled', 'no' );

		$result = $this->execute( array( 'email' => self::EMAIL ) );

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_ability_analytics_disabled', $result->get_error_code() );
		$this->assertFalse( email_exists( self::EMAIL ) );
	}

	/**
	 * @testdox Should let a user with the $role role create customers: $allowed.
	 * @testWith ["shop_manager", true]
	 *           ["editor", false]
	 *           ["customer", false]
	 *
	 * @param string $role    Role of the user.
	 * @param bool   $allowed Whether the call is allowed.
	 */
	public function test_permissions( string $role, bool $allowed ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );

		$result = $this->execute( array( 'email' => self::EMAIL ) );

		$this->assertSame( $allowed, is_array( $result ) );
		$this->assertSame( $allowed, (bool) email_exists( self::EMAIL ) );
	}

	/**
	 * @testdox Should refuse the input when $field is $value.
	 * @testWith ["password", "secret"]
	 *           ["username", "jane"]
	 *           ["role", "administrator"]
	 *           ["email", "not-an-email"]
	 *
	 * @param string $field Input field.
	 * @param string $value Its value.
	 */
	public function test_refuses_input_outside_the_schema( string $field, string $value ): void {
		$before = count_users()['total_users'];

		$result = $this->execute( array_merge( array( 'email' => self::EMAIL ), array( $field => $value ) ) );

		$this->assertWPError( $result );
		$this->assertSame( 'ability_invalid_input', $result->get_error_code() );
		$this->assertSame( $before, count_users()['total_users'] );
	}

	/**
	 * @testdox Should refuse a $type $field of $length characters, which Analytics could not store.
	 * @testWith ["billing", "city", 101]
	 *           ["billing", "state", 101]
	 *           ["billing", "postcode", 21]
	 *           ["billing", "phone", 101]
	 *           ["shipping", "phone", 101]
	 *
	 * @param string $type   Address type.
	 * @param string $field  Address field.
	 * @param int    $length Length of its value.
	 */
	public function test_refuses_an_address_field_that_is_too_long( string $type, string $field, int $length ): void {
		$result = $this->execute(
			array(
				'email' => self::EMAIL,
				$type   => array( $field => str_repeat( '1', $length ) ),
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'ability_invalid_input', $result->get_error_code() );
		$this->assertFalse( email_exists( self::EMAIL ) );
	}

	/**
	 * @testdox Should return the customer ID when every address field that Analytics stores has its longest value.
	 */
	public function test_records_the_longest_address_in_analytics(): void {
		$result = $this->execute(
			array(
				'email'    => self::EMAIL,
				'billing'  => array(
					'city'     => str_repeat( 'é', 100 ),
					'state'    => str_repeat( 'S', 100 ),
					'postcode' => str_repeat( '1', 20 ),
					'phone'    => str_repeat( '1', 100 ),
				),
				'shipping' => array( 'phone' => str_repeat( '1', 100 ) ),
			)
		);

		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertArrayHasKey( 'id', $result['customer'] );
	}

	/**
	 * @testdox Should leave an earlier guest order unlinked until the customer sets a password through the emailed link.
	 */
	public function test_links_a_guest_order_once_the_email_is_confirmed(): void {
		$this->arrange_emails( false );
		$order = wc_create_order();
		$order->set_billing_email( self::EMAIL );
		$order->save();

		$result = $this->execute( array( 'email' => self::EMAIL ) );

		$this->assertSame( 0, wc_get_order( $order->get_id() )->get_customer_id() );

		$this->assertCount( 1, $this->mails );
		$this->assertSame( 1, preg_match( '/[?&]key=([A-Za-z0-9]+)/', html_entity_decode( $this->mails[0]['message'] ), $matches ) );
		$user = check_password_reset_key( $matches[1], get_userdata( $result['customer']['user_id'] )->user_login );
		$this->assertInstanceOf( \WP_User::class, $user );
		reset_password( $user, 'a new password' );

		$this->assertSame( $user->ID, wc_get_order( $order->get_id() )->get_customer_id() );
	}

	/**
	 * @testdox Should send the customer one email with a set-password link.
	 */
	public function test_emails_a_set_password_link(): void {
		$this->arrange_emails( false );

		$this->execute( array( 'email' => self::EMAIL ) );

		$this->assertCount( 1, $this->mails );
		$this->assertSame( self::EMAIL, $this->mails[0]['to'] );
		$this->assertStringContainsString( 'action=newaccount', $this->mails[0]['message'] );
	}

	/**
	 * @testdox Should queue one email job when emails are deferred.
	 */
	public function test_queues_a_deferred_email(): void {
		$this->arrange_emails( true );

		$this->execute( array( 'email' => self::EMAIL ) );

		$this->assertSame( array(), $this->mails );
		$this->assertSame( array( 'woocommerce_created_customer' ), $this->get_queued_emails() );
	}

	/**
	 * @testdox Should create the customer without an email when the store turned the email off.
	 */
	public function test_sends_no_email_when_it_is_turned_off(): void {
		update_option( 'woocommerce_customer_new_account_settings', array( 'enabled' => 'no' ) );
		$this->arrange_emails( false );

		$result = $this->execute( array( 'email' => self::EMAIL ) );

		$this->assertIsArray( $result );
		$this->assertSame( array(), $this->mails );
	}

	/**
	 * @testdox Should send and queue no email when an after-save callback rolls the account back, and allow a retry.
	 * @testWith [false]
	 *           [true]
	 *
	 * @param bool $deferred Whether transactional emails are deferred.
	 */
	public function test_sends_nothing_after_a_rollback( bool $deferred ): void {
		$refuse = true;
		$this->enable_extensible_abilities(
			static function () use ( &$refuse ): void {
				ExtensibleAbilities::register_after_save(
					array(
						'resource'  => 'customer',
						'namespace' => 'test-ext',
						'callback'  => static function () use ( &$refuse ) {
							return $refuse ? new \WP_Error( 'test_refused', 'Refused.' ) : null;
						},
					)
				);
			}
		);
		$this->arrange_emails( $deferred );

		$result = $this->execute( array( 'email' => self::EMAIL ) );

		$this->assertWPError( $result );
		$this->assertFalse( email_exists( self::EMAIL ), 'The account should be rolled back.' );
		$this->assertSame( array(), $this->mails );
		$this->assertSame( array(), $this->get_queued_emails() );

		$refuse = false;
		$this->assertIsArray( $this->execute( array( 'email' => self::EMAIL ) ), 'The email should be free again.' );
		$this->assertCount( 1, $deferred ? $this->get_queued_emails() : $this->mails );
	}

	/**
	 * @testdox Should send the email when an after-complete callback fails, because the account stays.
	 */
	public function test_sends_the_email_when_an_after_complete_callback_fails(): void {
		$this->enable_extensible_abilities(
			static function (): void {
				ExtensibleAbilities::register_after_complete(
					array(
						'resource'  => 'customer',
						'namespace' => 'test-ext',
						'callback'  => static function (): void {
							throw new \RuntimeException( 'Failed.' );
						},
					)
				);
			}
		);
		$this->arrange_emails( false );

		$result = $this->execute( array( 'email' => self::EMAIL ) );

		$this->assertWPError( $result );
		$this->assertIsInt( email_exists( self::EMAIL ) );
		$this->assertCount( 1, $this->mails );
	}

	/**
	 * @testdox Should send the email at once when transactions are off, because the account cannot roll back.
	 */
	public function test_sends_at_once_when_transactions_are_off(): void {
		Constants::set_constant( 'WC_USE_TRANSACTIONS', false );
		$this->arrange_emails( false );
		add_action(
			'woocommerce_new_customer',
			static function (): void {
				throw new \RuntimeException( 'Failed.' );
			}
		);

		$result = $this->execute( array( 'email' => self::EMAIL ) );

		$this->assertWPError( $result );
		$this->assertIsInt( email_exists( self::EMAIL ) );
		$this->assertCount( 1, $this->mails );
	}

	/**
	 * Run the ability as it is registered.
	 *
	 * @param array $input Ability input.
	 * @return mixed
	 */
	private function execute( array $input ) {
		return ( new CustomerCreate( CustomerCreate::ABILITY_NAME, CustomerCreate::get_registration_args() ) )->execute( $input );
	}

	/**
	 * Turn the transactional emails on.
	 *
	 * @param bool $deferred Whether they are deferred.
	 */
	private function arrange_emails( bool $deferred ): void {
		add_filter( 'woocommerce_defer_transactional_emails', $deferred ? '__return_true' : '__return_false' );
		$this->enable_transactional_emails();
	}

	/**
	 * Hooks of the emails that the deferred queue holds or scheduled.
	 *
	 * @return string[]
	 */
	private function get_queued_emails(): array {
		wc_get_container()->get( DeferredEmailQueue::class )->dispatch();
		$queue = \WC_Queue::instance();
		$this->assertInstanceOf( \WC_Admin_Test_Action_Queue::class, $queue );

		$hooks = array();
		foreach ( $queue->actions as $action ) {
			if ( 'woocommerce_send_queued_transactional_email' === $action['hook'] ) {
				$hooks[] = $action['args'][0];
			}
		}
		return $hooks;
	}

	/**
	 * Make the next use of WC()->queue() build the queue the woocommerce_queue_class filter names.
	 */
	private function reset_queue_singleton(): void {
		$instance = new \ReflectionProperty( \WC_Queue::class, 'instance' );
		$instance->setAccessible( true );
		$instance->setValue( null, null );
	}
}
