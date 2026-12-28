<?php
/**
 * Tests that every write ability answers from storage.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Internal\Abilities;

use Automattic\WooCommerce\Internal\Abilities\ActionableAbility;
use Automattic\WooCommerce\Abilities\AfterSaveContext;
use Automattic\WooCommerce\Abilities\ExtensibleAbilities;
use Automattic\WooCommerce\Admin\API\Reports\Customers\DataStore as CustomersDataStore;
use Automattic\WooCommerce\Admin\Features\OnboardingTasks\Task;
use Automattic\WooCommerce\Admin\Features\OnboardingTasks\TaskLists;
use Automattic\WooCommerce\Enums\OrderStatus;

/**
 * Each write ability builds its response from what is stored after the save, not from the object it changed in memory.
 * A row changes storage during the save through another object, and the response must show that change.
 */
class WriteAbilityResponsesTest extends \WC_Unit_Test_Case {

	use ExtensibleAbilitiesTestTrait;

	/**
	 * Write abilities that return no object data, with the reason.
	 */
	private const EXCEPTIONS = array(
		'woocommerce/coupon-delete'               => 'Returns what it deleted, which is no longer stored.',
		'woocommerce/order-delete'                => 'Returns what it deleted, which is no longer stored.',
		'woocommerce/product-attribute-delete'    => 'Returns what it deleted, which is no longer stored.',
		'woocommerce/product-delete'              => 'Returns what it deleted, which is no longer stored.',
		'woocommerce/product-term-delete'         => 'Returns what it deleted, which is no longer stored.',
		'woocommerce/shipping-zone-delete'        => 'Returns what it deleted, which is no longer stored.',
		'woocommerce/shipping-zone-method-delete' => 'Returns what it deleted, which is no longer stored.',
		'woocommerce/tax-rate-delete'             => 'Returns what it deleted, which is no longer stored.',
		'woocommerce/customer-create'             => 'Returns only the IDs of the new customer.',
		'woocommerce/webhook-delete'              => 'Returns what it deleted, which is no longer stored.',
		'woocommerce/order-send-email'            => 'Sends an email and returns no object data.',
		'woocommerce/system-status-tool-run'      => 'Runs a maintenance tool and returns its message.',
		'woocommerce/run-agent-readiness-check'   => 'Returns a check result, not an object it saved.',
	);

	/**
	 * An administrator.
	 *
	 * @var int
	 */
	private static $user_id;

	/**
	 * Create the administrator.
	 *
	 * @param \WP_UnitTest_Factory $factory WordPress unit test factory.
	 */
	public static function wpSetUpBeforeClass( $factory ): void {
		self::$user_id = $factory->user->create( array( 'role' => 'administrator' ) );
	}

	/**
	 * Log in as the administrator.
	 */
	public function setUp(): void {
		parent::setUp();
		wp_set_current_user( self::$user_id );
	}

	/**
	 * Load the payment gateways again: the gateway objects outlive the rolled-back options.
	 */
	public function tearDown(): void {
		parent::tearDown();
		wp_cache_flush();
		WC()->payment_gateways()->payment_gateways = array();
		WC()->payment_gateways()->init();
	}

	/**
	 * One row for each registered WooCommerce ability that is not read-only, except the exceptions.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function provider_write_abilities(): array {
		$rows = array();
		foreach ( wp_get_abilities() as $ability ) {
			$name = $ability->get_name();
			if ( 0 === strpos( $name, 'woocommerce/' ) && true !== ( $ability->get_meta()['annotations']['readonly'] ?? null ) && ! isset( self::EXCEPTIONS[ $name ] ) ) {
				$rows[ $name ] = array( $name );
			}
		}
		return $rows;
	}

	/**
	 * @testdox Should list only registered write abilities as exceptions.
	 */
	public function test_exceptions_are_registered_write_abilities(): void {
		foreach ( array_keys( self::EXCEPTIONS ) as $name ) {
			$ability = wp_get_ability( $name );
			$this->assertNotNull( $ability, "{$name} is not registered. Remove it from EXCEPTIONS." );
			$this->assertNotTrue( $ability->get_meta()['annotations']['readonly'] ?? null, "{$name} is read-only. Remove it from EXCEPTIONS." );
		}
	}

	/**
	 * @testdox Should answer $ability_name with what is stored after the save.
	 * @dataProvider provider_write_abilities
	 *
	 * @param string $ability_name Ability to run.
	 */
	public function test_write_ability_answers_from_storage( string $ability_name ): void {
		$arrange = 'arrange_' . str_replace( '-', '_', substr( $ability_name, strlen( 'woocommerce/' ) ) );
		$this->assertTrue(
			method_exists( $this, $arrange ),
			"{$ability_name} is a write ability with no {$arrange}() in this test. Build the response from the object read back from storage after the save, then add {$arrange}(): it returns the input, a write to storage during the save, and the response path that must show it. If the ability returns no object data, add it to EXCEPTIONS with the reason instead."
		);
		$case    = $this->$arrange();
		$ability = wp_get_ability( $ability_name );

		if ( ! isset( $case['hook'] ) ) {
			$this->assertInstanceOf( ActionableAbility::class, $ability, 'A row without a hook needs an ability that runs after-save callbacks.' );
			$write = $case['write'];
			$this->enable_extensible_abilities(
				static function () use ( $ability, $write ): void {
					ExtensibleAbilities::register_after_save(
						array(
							'resource'  => $ability->get_resource(),
							'namespace' => 'storage-test',
							'callback'  => static function ( AfterSaveContext $context ) use ( $write ): void {
								$write( $context->primary() );
							},
						)
					);
				}
			);
		} else {
			$running = false;
			add_action(
				$case['hook'],
				static function ( ...$args ) use ( $case, &$running ): void {
					if ( ! $running ) {
						$running = true;
						$case['write']( ...$args );
						$running = false;
					}
				},
				10,
				5
			);
		}

		$result = $ability->execute( $case['input'] );

		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$value = $result;
		foreach ( $case['path'] as $key ) {
			$this->assertArrayHasKey( $key, $value, 'The response has no ' . implode( '.', $case['path'] ) . '.' );
			$value = $value[ $key ];
		}
		$this->assertSame( $case['expected'], $value, 'The response shows the object in memory, not what is stored.' );
	}

	/**
	 * Arrange coupon-create.
	 *
	 * @return array
	 */
	private function arrange_coupon_create(): array {
		return array(
			'input'    => array( 'code' => 'storage-test' ),
			'write'    => array( $this, 'store_coupon_description' ),
			'path'     => array( 'coupon', 'description' ),
			'expected' => 'Stored',
		);
	}

	/**
	 * Arrange coupon-update.
	 *
	 * @return array
	 */
	private function arrange_coupon_update(): array {
		$coupon = \WC_Helper_Coupon::create_coupon( 'storage-test' );

		return array(
			'input'    => array(
				'id'          => $coupon->get_id(),
				'description' => 'Input',
			),
			'write'    => array( $this, 'store_coupon_description' ),
			'path'     => array( 'coupon', 'description' ),
			'expected' => 'Stored',
		);
	}

	/**
	 * Change the description of a stored coupon.
	 *
	 * @param \WC_Coupon $coupon Coupon the ability saved.
	 */
	public function store_coupon_description( \WC_Coupon $coupon ): void {
		$stored = new \WC_Coupon( $coupon->get_id() );
		$stored->set_description( 'Stored' );
		$stored->save();
	}

	/**
	 * Arrange customer-update. The callback changes a field the call did not send, so it is listed too.
	 *
	 * @return array
	 */
	private function arrange_customer_update(): array {
		$user_id  = self::factory()->user->create( array( 'role' => 'customer' ) );
		$customer = new \WC_Customer( $user_id );
		$customer->set_billing_country( 'US' );
		$customer->save();
		CustomersDataStore::update_registered_customer( $user_id );

		return array(
			'input'    => array(
				'id'         => (int) CustomersDataStore::get_customer_id_by_user_id( $user_id ),
				'first_name' => 'Ana',
			),
			'write'    => static function ( \WC_Customer $saved ): void {
				$stored = new \WC_Customer( $saved->get_id() );
				$stored->set_last_name( 'Stored' );
				$stored->save();
			},
			'path'     => array( 'customer', 'updated_fields' ),
			'expected' => array( 'first_name', 'last_name' ),
		);
	}

	/**
	 * Arrange order-add-note.
	 *
	 * @return array
	 */
	private function arrange_order_add_note(): array {
		$order = wc_create_order();

		return array(
			'input'    => array(
				'id'   => $order->get_id(),
				'note' => 'A note',
			),
			'hook'     => 'woocommerce_order_note_added',
			'write'    => static function ( int $note_id, \WC_Order $order ): void {
				unset( $note_id );
				self::store_order_payment_method_title( $order );
			},
			'path'     => array( 'order', 'payment_method_title' ),
			'expected' => 'Stored',
		);
	}

	/**
	 * Arrange order-create.
	 *
	 * @return array
	 */
	private function arrange_order_create(): array {
		$product = \WC_Helper_Product::create_simple_product();

		return array(
			'input'    => array( 'line_items' => array( array( 'product_id' => $product->get_id() ) ) ),
			'hook'     => 'woocommerce_after_order_object_save',
			'write'    => array( self::class, 'store_order_payment_method_title' ),
			'path'     => array( 'order', 'payment_method_title' ),
			'expected' => 'Stored',
		);
	}

	/**
	 * Arrange order-update.
	 *
	 * @return array
	 */
	private function arrange_order_update(): array {
		$order = wc_create_order();

		return array(
			'input'    => array(
				'id'            => $order->get_id(),
				'customer_note' => 'Input',
			),
			'hook'     => 'woocommerce_after_order_object_save',
			'write'    => array( self::class, 'store_order_payment_method_title' ),
			'path'     => array( 'order', 'payment_method_title' ),
			'expected' => 'Stored',
		);
	}

	/**
	 * Arrange order-update-status.
	 *
	 * @return array
	 */
	private function arrange_order_update_status(): array {
		$order = wc_create_order();

		return array(
			'input'    => array(
				'id'     => $order->get_id(),
				'status' => OrderStatus::COMPLETED,
			),
			'hook'     => 'woocommerce_after_order_object_save',
			'write'    => array( self::class, 'store_order_payment_method_title' ),
			'path'     => array( 'order', 'payment_method_title' ),
			'expected' => 'Stored',
		);
	}

	/**
	 * Change the payment method title of a stored order.
	 *
	 * @param \WC_Order $order Order the ability saved.
	 */
	public static function store_order_payment_method_title( \WC_Order $order ): void {
		$stored = wc_get_order( $order->get_id() );
		$stored->set_payment_method_title( 'Stored' );
		$stored->save();
	}

	/**
	 * Arrange order-refund-create.
	 *
	 * @return array
	 */
	private function arrange_order_refund_create(): array {
		$order = \WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::PROCESSING );
		$order->save();

		return array(
			'input'    => array(
				'id'     => $order->get_id(),
				'amount' => '1',
				'reason' => 'Input',
			),
			'hook'     => 'woocommerce_order_refunded',
			'write'    => static function ( int $order_id, int $refund_id ): void {
				unset( $order_id );
				$stored = wc_get_order( $refund_id );
				$stored->set_reason( 'Stored' );
				$stored->save();
			},
			'path'     => array( 'refund', 'reason' ),
			'expected' => 'Stored',
		);
	}

	/**
	 * Arrange payment-gateway-update.
	 *
	 * @return array
	 */
	private function arrange_payment_gateway_update(): array {
		update_option( 'woocommerce_bacs_settings', array( 'title' => 'Old' ) );

		return array(
			'input'    => array(
				'id'    => 'bacs',
				'title' => 'Input',
			),
			'hook'     => 'update_option_woocommerce_bacs_settings',
			'write'    => static function ( $old_value, $value ): void {
				unset( $old_value );
				update_option( 'woocommerce_bacs_settings', array_merge( (array) $value, array( 'title' => 'Stored' ) ) );
			},
			'path'     => array( 'payment_gateway', 'title' ),
			'expected' => 'Stored',
		);
	}

	/**
	 * Arrange product-attribute-create.
	 *
	 * @return array
	 */
	private function arrange_product_attribute_create(): array {
		return array(
			'input'    => array( 'name' => 'Input' ),
			'hook'     => 'woocommerce_attribute_added',
			'write'    => static function ( int $id ): void {
				wc_update_attribute( $id, array( 'name' => 'Stored' ) );
			},
			'path'     => array( 'attribute', 'name' ),
			'expected' => 'Stored',
		);
	}

	/**
	 * Arrange product-attribute-update.
	 *
	 * @return array
	 */
	private function arrange_product_attribute_update(): array {
		$id = wc_create_attribute( array( 'name' => 'Old' ) );

		return array(
			'input'    => array(
				'id'   => $id,
				'name' => 'Input',
			),
			'write'    => static function ( \stdClass $attribute ): void {
				wc_update_attribute( $attribute->id, array( 'name' => 'Stored' ) );
			},
			'path'     => array( 'attribute', 'name' ),
			'expected' => 'Stored',
		);
	}

	/**
	 * Arrange product-create.
	 *
	 * @return array
	 */
	private function arrange_product_create(): array {
		return array(
			'input'    => array( 'name' => 'Input' ),
			'write'    => array( $this, 'store_product_name' ),
			'path'     => array( 'product', 'name' ),
			'expected' => 'Stored',
		);
	}

	/**
	 * Arrange product-update.
	 *
	 * @return array
	 */
	private function arrange_product_update(): array {
		$product = \WC_Helper_Product::create_simple_product();

		return array(
			'input'    => array(
				'id'   => $product->get_id(),
				'name' => 'Input',
			),
			'write'    => array( $this, 'store_product_name' ),
			'path'     => array( 'product', 'name' ),
			'expected' => 'Stored',
		);
	}

	/**
	 * Change the name of a stored product.
	 *
	 * @param \WC_Product $product Product the ability saved.
	 */
	public function store_product_name( \WC_Product $product ): void {
		$stored = wc_get_product( $product->get_id() );
		$stored->set_name( 'Stored' );
		$stored->save();
	}

	/**
	 * Create a product review.
	 *
	 * @param int $approved 1 for an approved review, 0 for a held one.
	 * @return int Review ID.
	 */
	private function create_review( int $approved ): int {
		return (int) wp_insert_comment(
			array(
				'comment_post_ID'  => \WC_Helper_Product::create_simple_product()->get_id(),
				'comment_type'     => 'review',
				'comment_content'  => 'Input',
				'comment_approved' => $approved,
			)
		);
	}

	/**
	 * Change the content of a stored comment.
	 *
	 * @param \WP_Comment $comment Review or reply the ability saved.
	 */
	public function store_comment_content( \WP_Comment $comment ): void {
		wp_update_comment(
			array(
				'comment_ID'      => (int) $comment->comment_ID,
				'comment_content' => 'Stored',
			)
		);
	}

	/**
	 * Arrange product-review-reply.
	 *
	 * @return array
	 */
	private function arrange_product_review_reply(): array {
		return array(
			'input'    => array(
				'id'      => $this->create_review( 1 ),
				'content' => 'Input',
			),
			'write'    => array( $this, 'store_comment_content' ),
			'path'     => array( 'reply' ),
			'expected' => 'Stored',
		);
	}

	/**
	 * Arrange product-review-update.
	 *
	 * @return array
	 */
	private function arrange_product_review_update(): array {
		return array(
			'input'    => array(
				'id'     => $this->create_review( 0 ),
				'status' => 'approved',
			),
			'write'    => array( $this, 'store_comment_content' ),
			'path'     => array( 'review', 'review' ),
			'expected' => 'Stored',
		);
	}

	/**
	 * Arrange product-term-create.
	 *
	 * @return array
	 */
	private function arrange_product_term_create(): array {
		return array(
			'input'    => array(
				'taxonomy' => 'product_cat',
				'name'     => 'Input',
			),
			'write'    => array( $this, 'store_term_description' ),
			'path'     => array( 'term', 'description' ),
			'expected' => 'Stored',
		);
	}

	/**
	 * Arrange product-term-update.
	 *
	 * @return array
	 */
	private function arrange_product_term_update(): array {
		$term = wp_insert_term( 'Old', 'product_cat' );

		return array(
			'input'    => array(
				'taxonomy' => 'product_cat',
				'id'       => (int) $term['term_id'],
				'name'     => 'Input',
			),
			'write'    => array( $this, 'store_term_description' ),
			'path'     => array( 'term', 'description' ),
			'expected' => 'Stored',
		);
	}

	/**
	 * Change the description of a stored term.
	 *
	 * @param \WP_Term $term Term the ability saved.
	 */
	public function store_term_description( \WP_Term $term ): void {
		wp_update_term( $term->term_id, $term->taxonomy, array( 'description' => 'Stored' ) );
	}

	/**
	 * Arrange settings-update. Saving the address changes the city, which the call saved before.
	 *
	 * @return array
	 */
	private function arrange_settings_update(): array {
		update_option( 'woocommerce_store_city', 'Old' );
		update_option( 'woocommerce_store_address', 'Old' );

		return array(
			'input'    => array(
				'group'    => 'general',
				'settings' => array(
					array(
						'id'    => 'woocommerce_store_city',
						'value' => 'Input',
					),
					array(
						'id'    => 'woocommerce_store_address',
						'value' => 'Input',
					),
				),
			),
			'hook'     => 'update_option_woocommerce_store_address',
			'write'    => static function (): void {
				update_option( 'woocommerce_store_city', 'Stored' );
			},
			'path'     => array( 'settings', 0, 'value' ),
			'expected' => 'Stored',
		);
	}

	/**
	 * Arrange setup-task-dismiss. Marketing counts as complete once actioned, and complete wins over dismissed.
	 *
	 * @return array
	 */
	private function arrange_setup_task_dismiss(): array {
		TaskLists::clear_lists();
		TaskLists::init_default_lists();
		// The payments task looks up WooPayments incentives on WordPress.com.
		add_filter( 'pre_http_request', static fn() => new \WP_Error( 'http_request_blocked', 'Blocked in tests.' ) );
		update_option( Task::DISMISSED_OPTION, array() );
		update_option( Task::ACTIONED_OPTION, array() );

		return array(
			'input'    => array( 'id' => 'marketing' ),
			'hook'     => 'update_option_' . Task::DISMISSED_OPTION,
			'write'    => static function (): void {
				update_option( Task::ACTIONED_OPTION, array( 'marketing' ) );
			},
			'path'     => array( 'task', 'status' ),
			'expected' => 'complete',
		);
	}

	/**
	 * Arrange scheduled-action-run. The empty column makes the job return early.
	 *
	 * @return array
	 */
	private function arrange_scheduled_action_run(): array {
		return array(
			'input'    => array(
				'id'      => as_schedule_single_action( time() + HOUR_IN_SECONDS, 'wc_update_product_lookup_tables_column', array( '' ) ),
				'confirm' => true,
			),
			'hook'     => 'action_scheduler_completed_action',
			'write'    => array( $this, 'store_last_attempt_date' ),
			'path'     => array( 'action', 'last_attempt_date' ),
			'expected' => '2020-01-02T03:04:05+00:00',
		);
	}

	/**
	 * Arrange scheduled-action-cancel.
	 *
	 * @return array
	 */
	private function arrange_scheduled_action_cancel(): array {
		return array(
			'input'    => array(
				'id'      => as_schedule_single_action( time() + HOUR_IN_SECONDS, 'woocommerce_admin_report_export' ),
				'confirm' => true,
			),
			'hook'     => 'action_scheduler_canceled_action',
			'write'    => array( $this, 'store_last_attempt_date' ),
			'path'     => array( 'action', 'last_attempt_date' ),
			'expected' => '2020-01-02T03:04:05+00:00',
		);
	}

	/**
	 * Change the last attempt date of a stored scheduled action.
	 *
	 * @param int $action_id Action ID.
	 */
	public function store_last_attempt_date( int $action_id ): void {
		global $wpdb;
		$wpdb->update( $wpdb->actionscheduler_actions, array( 'last_attempt_gmt' => '2020-01-02 03:04:05' ), array( 'action_id' => $action_id ) );
	}

	/**
	 * Arrange shipping-zone-create.
	 *
	 * @return array
	 */
	private function arrange_shipping_zone_create(): array {
		return array(
			'input'    => array(
				'name'      => 'Input',
				'locations' => array(
					array(
						'code' => 'US',
						'type' => 'country',
					),
				),
			),
			'hook'     => 'woocommerce_after_shipping_zone_object_save',
			'write'    => static function ( \WC_Shipping_Zone $zone ): void {
				$stored = new \WC_Shipping_Zone( $zone->get_id() );
				$stored->set_zone_name( 'Stored' );
				$stored->save();
			},
			'path'     => array( 'zone', 'name' ),
			'expected' => 'Stored',
		);
	}

	/**
	 * Arrange shipping-zone-update.
	 *
	 * @return array
	 */
	private function arrange_shipping_zone_update(): array {
		return array(
			'input'    => array(
				'id'   => $this->create_zone()->get_id(),
				'name' => 'Input',
			),
			'write'    => static function ( \WC_Shipping_Zone $zone ): void {
				$stored = new \WC_Shipping_Zone( $zone->get_id() );
				$stored->set_zone_name( 'Stored' );
				$stored->save();
			},
			'path'     => array( 'zone', 'name' ),
			'expected' => 'Stored',
		);
	}

	/**
	 * Create a shipping zone.
	 *
	 * @return \WC_Shipping_Zone
	 */
	private function create_zone(): \WC_Shipping_Zone {
		$zone = new \WC_Shipping_Zone();
		$zone->set_zone_name( 'Zone' );
		$zone->save();
		return $zone;
	}

	/**
	 * Arrange shipping-zone-method-create.
	 *
	 * @return array
	 */
	private function arrange_shipping_zone_method_create(): array {
		return array(
			'input'    => array(
				'zone_id'   => $this->create_zone()->get_id(),
				'method_id' => 'flat_rate',
			),
			'write'    => array( $this, 'store_method_title' ),
			'path'     => array( 'method', 'title' ),
			'expected' => 'Stored',
		);
	}

	/**
	 * Arrange shipping-zone-method-update.
	 *
	 * @return array
	 */
	private function arrange_shipping_zone_method_update(): array {
		return array(
			'input'    => array(
				'instance_id' => $this->create_zone()->add_shipping_method( 'flat_rate' ),
				'settings'    => array( 'title' => 'Input' ),
			),
			'write'    => array( $this, 'store_method_title' ),
			'path'     => array( 'method', 'title' ),
			'expected' => 'Stored',
		);
	}

	/**
	 * Change the title of a stored shipping method.
	 *
	 * @param \WC_Shipping_Method $method Method the ability saved.
	 */
	public function store_method_title( \WC_Shipping_Method $method ): void {
		$key      = $method->get_instance_option_key();
		$settings = (array) get_option( $key, array() );
		update_option( $key, array_merge( $settings, array( 'title' => 'Stored' ) ) );
	}

	/**
	 * Arrange webhook-create.
	 *
	 * @return array
	 */
	private function arrange_webhook_create(): array {
		add_filter( 'pre_http_request', static fn() => array( 'response' => array( 'code' => 200 ) ) );

		return array(
			'input'    => array(
				'name'             => 'Input',
				'topic'            => 'order.created',
				'delivery_url'     => 'https://example.com/hook',
				'confirm_delivery' => true,
			),
			'write'    => array( $this, 'store_webhook_status' ),
			'path'     => array( 'webhook', 'status' ),
			'expected' => 'paused',
		);
	}

	/**
	 * Arrange webhook-update.
	 *
	 * @return array
	 */
	private function arrange_webhook_update(): array {
		$webhook = new \WC_Webhook();
		$webhook->set_name( 'Old' );
		$webhook->set_topic( 'order.created' );
		$webhook->set_delivery_url( 'https://example.com/hook' );
		$webhook->save();

		return array(
			'input'    => array(
				'id'   => $webhook->get_id(),
				'name' => 'Input',
			),
			'write'    => array( $this, 'store_webhook_status' ),
			'path'     => array( 'webhook', 'status' ),
			'expected' => 'paused',
		);
	}

	/**
	 * Pause a stored webhook.
	 *
	 * @param \WC_Webhook $webhook Webhook the ability saved.
	 */
	public function store_webhook_status( \WC_Webhook $webhook ): void {
		$stored = new \WC_Webhook( $webhook->get_id() );
		$stored->set_status( 'paused' );
		$stored->save();
	}

	/**
	 * Arrange tax-rate-create.
	 *
	 * @return array
	 */
	private function arrange_tax_rate_create(): array {
		return array(
			'input'    => array(
				'rate' => '5',
				'name' => 'Input',
			),
			'hook'     => 'woocommerce_tax_rate_added',
			'write'    => array( $this, 'store_tax_rate_name' ),
			'path'     => array( 'rate', 'name' ),
			'expected' => 'Stored',
		);
	}

	/**
	 * Arrange tax-rate-update.
	 *
	 * @return array
	 */
	private function arrange_tax_rate_update(): array {
		$rate_id = \WC_Tax::_insert_tax_rate(
			array(
				'tax_rate'      => '5',
				'tax_rate_name' => 'Old',
			)
		);

		return array(
			'input'    => array(
				'id'   => $rate_id,
				'name' => 'Input',
			),
			'hook'     => 'woocommerce_tax_rate_updated',
			'write'    => array( $this, 'store_tax_rate_name' ),
			'path'     => array( 'rate', 'name' ),
			'expected' => 'Stored',
		);
	}

	/**
	 * Change the name of a stored tax rate.
	 *
	 * @param int $rate_id Tax rate ID.
	 */
	public function store_tax_rate_name( int $rate_id ): void {
		\WC_Tax::_update_tax_rate( $rate_id, array( 'tax_rate_name' => 'Stored' ) );
	}
}
