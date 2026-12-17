<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Abilities\Domain;

use Automattic\WooCommerce\Abilities\ExtensibleAbilities;
use Automattic\WooCommerce\Internal\Abilities\ExtensibleAbilitiesRuntime;
use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Tests\Internal\Abilities\ExtensibleAbilitiesTestTrait;
use Automattic\WooCommerce\Internal\Abilities\Domain\OrderCreate;
use Automattic\Jetpack\Constants;
use WC_Helper_Product;
use WC_Unit_Test_Case;

/**
 * Tests for the order-create ability.
 */
class OrderCreateTest extends WC_Unit_Test_Case {

	use ExtensibleAbilitiesTestTrait;

	/**
	 * An administrator, who may create orders.
	 *
	 * @var int
	 */
	private static $acting_user_id;

	/**
	 * The user outlives each test's rollback; WordPress deletes it after the class.
	 *
	 * @param \WP_UnitTest_Factory $factory WordPress unit test factory.
	 */
	public static function wpSetUpBeforeClass( $factory ): void {
		self::$acting_user_id = $factory->user->create( array( 'role' => 'administrator' ) );
	}

	/**
	 * Log in as an administrator, who may create orders.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->isolate_extensible_abilities();
		wp_set_current_user( self::$acting_user_id );
	}

	/**
	 * Reload the gateways, whose instances and cached settings outlive the rolled-back gateway settings.
	 */
	public function tearDown(): void {
		parent::tearDown();

		wp_cache_flush();
		WC()->payment_gateways()->payment_gateways = array();
		WC()->payment_gateways()->init();
	}

	/**
	 * Feature states.
	 *
	 * @return array<string, array{0: bool}>
	 */
	public function feature_states(): array {
		return array(
			'feature on'  => array( true ),
			'feature off' => array( false ),
		);
	}

	/**
	 * @testdox Should create a processing order with its customer, addresses, note and lines, reduce the stock and fire the paid status hooks.
	 *
	 * @dataProvider feature_states
	 * @param bool $enabled Whether the extensible abilities feature is on.
	 */
	public function test_creates_a_processing_order( bool $enabled ): void {
		$this->set_feature( $enabled );
		$customer  = self::factory()->user->create( array( 'role' => 'customer' ) );
		$simple    = WC_Helper_Product::create_simple_product(
			true,
			array(
				'regular_price'  => '10',
				'manage_stock'   => true,
				'stock_quantity' => 10,
			)
		);
		$variation = $this->create_variable_product()[1];
		$paid      = did_action( 'woocommerce_order_status_pending_to_processing' );
		$edits     = did_action( 'woocommerce_order_edit_status' );

		$result = $this->execute(
			array(
				'customer_id'    => $customer,
				'status'         => OrderStatus::PROCESSING,
				'billing'        => array(
					'first_name' => 'Ana',
					'email'      => 'ana@example.com',
					'country'    => 'PT',
					'postcode'   => '1000-001',
				),
				'shipping'       => array(
					'city'    => 'Lisbon',
					'country' => 'PT',
				),
				'customer_note'  => 'Phone order.',
				'line_items'     => array(
					array(
						'product_id' => $simple->get_id(),
						'quantity'   => 3,
					),
					array( 'product_id' => $variation->get_id() ),
				),
				'shipping_lines' => array(
					array(
						'method_id'    => 'flat_rate',
						'method_title' => 'Flat rate',
						'total'        => '5',
					),
				),
			)
		);

		$order = wc_get_order( $result['order']['id'] );
		$lines = array_values( $order->get_items() );
		$this->assertSame( OrderStatus::PROCESSING, $order->get_status() );
		$this->assertSame( OrderCreate::CREATED_VIA, $order->get_created_via() );
		$this->assertSame( get_woocommerce_currency(), $order->get_currency() );
		$this->assertSame( $customer, $order->get_customer_id() );
		$this->assertSame( 'ana@example.com', $order->get_billing_email() );
		$this->assertSame( 'Lisbon', $order->get_shipping_city() );
		$this->assertSame( 'Phone order.', $order->get_customer_note() );
		$this->assertCount( 2, $lines );
		$this->assertSame( 3, $lines[0]->get_quantity() );
		$this->assertSame( $variation->get_id(), $lines[1]->get_variation_id() );
		$this->assertCount( 1, $order->get_shipping_methods() );
		$this->assertSame( '45.00', $order->get_total() );
		$this->assertEqualsCanonicalizing( array_keys( $order->get_items() ), array_column( $result['order']['line_items'], 'id' ) );
		$this->assertSame( array_keys( $order->get_shipping_methods() ), array_column( $result['order']['shipping_lines'], 'id' ) );
		$this->assertSame( 7, wc_get_product( $simple->get_id() )->get_stock_quantity(), 'A paid status should reduce the stock once.' );
		$this->assertSame( $paid + 1, did_action( 'woocommerce_order_status_pending_to_processing' ), 'The order should move from pending, which sends the order emails.' );
		$this->assertSame( $edits, did_action( 'woocommerce_order_edit_status' ), 'Creating an order is not a manual status change.' );
	}

	/**
	 * @testdox Should create a pending guest order without reducing the stock when no status or customer is sent.
	 *
	 * @dataProvider feature_states
	 * @param bool $enabled Whether the extensible abilities feature is on.
	 */
	public function test_creates_a_pending_guest_order( bool $enabled ): void {
		$this->set_feature( $enabled );
		$product = WC_Helper_Product::create_simple_product(
			true,
			array(
				'manage_stock'   => true,
				'stock_quantity' => 10,
			)
		);

		$result = $this->execute(
			array(
				'line_items' => array(
					array(
						'product_id' => $product->get_id(),
						'quantity'   => 2,
					),
				),
			)
		);

		$order = wc_get_order( $result['order']['id'] );
		$this->assertSame( OrderStatus::PENDING, $order->get_status() );
		$this->assertSame( 0, $order->get_customer_id() );
		$this->assertSame( '20.00', $order->get_total() );
		$this->assertSame( 10, wc_get_product( $product->get_id() )->get_stock_quantity() );
	}

	/**
	 * @testdox Should move an order without a status from pending to the default status that an extension sets, and reduce the stock.
	 *
	 * @dataProvider feature_states
	 * @param bool $enabled Whether the extensible abilities feature is on.
	 */
	public function test_uses_the_filtered_default_status( bool $enabled ): void {
		$this->set_feature( $enabled );
		add_filter( 'woocommerce_default_order_status', static fn() => OrderStatus::ON_HOLD );
		$product = WC_Helper_Product::create_simple_product(
			true,
			array(
				'manage_stock'   => true,
				'stock_quantity' => 10,
			)
		);
		$held    = did_action( 'woocommerce_order_status_pending_to_on-hold' );

		$result = $this->execute(
			array(
				'line_items' => array(
					array(
						'product_id' => $product->get_id(),
						'quantity'   => 2,
					),
				),
			)
		);

		$this->assertSame( OrderStatus::ON_HOLD, wc_get_order( $result['order']['id'] )->get_status() );
		$this->assertSame( $held + 1, did_action( 'woocommerce_order_status_pending_to_on-hold' ) );
		$this->assertSame( 8, wc_get_product( $product->get_id() )->get_stock_quantity() );
	}

	/**
	 * @testdox Should roll back the order when an after-save callback throws, or name the saved order when there is no transaction.
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $transactions Whether WC_USE_TRANSACTIONS is on.
	 */
	public function test_reports_the_saved_order_when_an_after_save_callback_throws( bool $transactions ): void {
		Constants::set_constant( 'WC_USE_TRANSACTIONS', $transactions );
		$this->enable_extensible_abilities(
			static function (): void {
				ExtensibleAbilities::register_after_save(
					array(
						'resource'  => 'order',
						'namespace' => 'test-ext',
						'callback'  => static function (): void {
							throw new \Exception( 'Forced after-save failure' );
						},
					)
				);
			}
		);
		$before  = $this->get_order_ids();
		$product = WC_Helper_Product::create_simple_product();

		$error = $this->execute_error(
			array(
				'status'     => OrderStatus::PROCESSING,
				'line_items' => array( array( 'product_id' => $product->get_id() ) ),
			)
		);

		$created = array_values( array_diff( $this->get_order_ids(), $before ) );
		$this->assertCount( $transactions ? 0 : 1, $created );
		$this->assertSame( $created[0] ?? null, $error->get_error_data()['id'] ?? null );
	}

	/**
	 * @testdox Should refuse every bad customer, address, payment method and line in one error, and create no order.
	 *
	 * @dataProvider feature_states
	 * @param bool $enabled Whether the extensible abilities feature is on.
	 */
	public function test_refuses_bad_input_and_creates_nothing( bool $enabled ): void {
		$this->set_feature( $enabled );
		$this->enable_gateway( 'bacs', 'Bank transfer' );
		$variable = $this->create_variable_product()[0];
		$before   = $this->get_order_ids();

		$error = $this->execute_error(
			array(
				'customer_id'    => PHP_INT_MAX,
				'status'         => OrderStatus::PROCESSING,
				'billing'        => array( 'email' => 'not-an-email' ),
				'payment_method' => 'unknown_gateway',
				'line_items'     => array(
					array( 'product_id' => PHP_INT_MAX ),
					array( 'product_id' => $variable->get_id() ),
				),
				'shipping_lines' => array(
					array(
						'method_title' => 'Express',
						'total'        => '-1',
					),
				),
			)
		);

		$this->assertEqualsCanonicalizing(
			array(
				'woocommerce_ability_order_customer_not_found',
				'woocommerce_ability_order_billing_email_invalid',
				'woocommerce_ability_order_payment_method_invalid',
				'woocommerce_ability_order_product_not_found',
				'woocommerce_ability_order_product_variable',
				'woocommerce_ability_order_shipping_line_total_invalid',
			),
			$error->get_error_codes()
		);
		$this->assertEqualsCanonicalizing( $before, $this->get_order_ids() );
	}

	/**
	 * @testdox Should create a pending order with the payment method and its title from an enabled gateway.
	 *
	 * @dataProvider feature_states
	 * @param bool $enabled Whether the extensible abilities feature is on.
	 */
	public function test_creates_an_order_with_a_payment_method( bool $enabled ): void {
		$this->set_feature( $enabled );
		$this->enable_gateway( 'cheque', 'Purchase order' );
		$product = WC_Helper_Product::create_simple_product();

		$result = $this->execute(
			array(
				'payment_method' => 'cheque',
				'line_items'     => array( array( 'product_id' => $product->get_id() ) ),
			)
		);

		$order = wc_get_order( $result['order']['id'] );
		$this->assertSame( 'cheque', $order->get_payment_method() );
		$this->assertSame( 'Purchase order', $order->get_payment_method_title() );
		$this->assertSame( OrderStatus::PENDING, $order->get_status() );
		$this->assertNull( $order->get_date_paid() );
	}

	/**
	 * @testdox Should fire woocommerce_new_order with the product lines on the order, and woocommerce_new_order_item with the order ID.
	 */
	public function test_fires_the_new_order_hooks_with_the_lines_and_the_order_id(): void {
		$product            = WC_Helper_Product::create_simple_product();
		$lines_on_new_order = null;
		$line_order_ids     = array();
		add_action(
			'woocommerce_new_order',
			static function ( $order_id, $order ) use ( &$lines_on_new_order ): void {
				$lines_on_new_order = count( $order->get_items() );
			},
			10,
			2
		);
		add_action(
			'woocommerce_new_order_item',
			static function ( $item_id, $item, $order_id ) use ( &$line_order_ids ): void {
				if ( $item instanceof \WC_Order_Item_Product ) {
					$line_order_ids[] = $order_id;
				}
			},
			10,
			3
		);

		$result = $this->execute(
			array( 'line_items' => array( array( 'product_id' => $product->get_id() ) ) )
		);

		$this->assertSame( 1, $lines_on_new_order, 'A listener of the new order should see its product line.' );
		$this->assertSame( array( $result['order']['id'] ), $line_order_ids, 'A listener of the new line should get the ID of its order.' );
	}

	/**
	 * @testdox Should pass the order to woocommerce_get_product_from_item while it builds a product line.
	 */
	public function test_passes_the_order_to_the_product_from_item_filter(): void {
		$product = WC_Helper_Product::create_simple_product();
		$orders  = array();
		add_filter(
			'woocommerce_get_product_from_item',
			static function ( $line_product, $item, $order ) use ( &$orders ) {
				unset( $item );
				$orders[] = $order;
				return $line_product;
			},
			10,
			3
		);

		$this->execute(
			array( 'line_items' => array( array( 'product_id' => $product->get_id() ) ) )
		);

		$this->assertNotEmpty( $orders );
		$this->assertContainsOnlyInstancesOf( \WC_Order::class, $orders, 'A listener of the filter should get the order, as checkout and the admin give it.' );
	}

	/**
	 * @testdox Should create the order with the default tax class on a line whose product reports a tax class that does not exist.
	 */
	public function test_creates_the_order_when_a_product_reports_an_unknown_tax_class(): void {
		$product = WC_Helper_Product::create_simple_product();
		add_filter( 'woocommerce_product_get_tax_class', static fn() => 'no-such-class' );

		$result = $this->execute(
			array( 'line_items' => array( array( 'product_id' => $product->get_id() ) ) )
		);

		$line = array_values( wc_get_order( $result['order']['id'] )->get_items() )[0];
		$this->assertSame( '', $line->get_tax_class(), 'The line should keep the default tax class, as WC_Order::add_product() does.' );
		$this->assertSame( $product->get_name(), $line->get_name() );
	}

	/**
	 * @testdox Should roll back the order when its status cannot be set, or name the saved order when there is no transaction.
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $transactions Whether WC_USE_TRANSACTIONS is on.
	 */
	public function test_rolls_back_or_reports_the_order_when_its_status_change_fails( bool $transactions ): void {
		Constants::set_constant( 'WC_USE_TRANSACTIONS', $transactions );
		$this->set_feature( false );
		$before  = $this->get_order_ids();
		$product = WC_Helper_Product::create_simple_product();
		add_action(
			'woocommerce_before_order_object_save',
			static function ( \WC_Order $order ): void {
				if ( $order->get_id() && OrderStatus::PROCESSING === $order->get_status() ) {
					throw new \Exception( 'Forced status save failure' );
				}
			}
		);

		$error = $this->execute_error(
			array(
				'status'     => OrderStatus::PROCESSING,
				'line_items' => array( array( 'product_id' => $product->get_id() ) ),
			)
		);

		$created = array_values( array_diff( $this->get_order_ids(), $before ) );
		$this->assertSame( 'woocommerce_order_status_update_failed', $error->get_error_code() );
		$this->assertCount( $transactions ? 0 : 1, $created );
		$this->assertSame( $created[0] ?? null, $error->get_error_data()['id'] ?? null );
	}

	/**
	 * @testdox Should accept a customer from another site of a multisite network only for a user who can manage network users.
	 *
	 * @testWith [false]
	 *           [true]
	 *
	 * @param bool $network_admin Whether the current user can manage network users.
	 */
	public function test_accepts_a_customer_from_another_site_only_for_a_network_admin( bool $network_admin ): void {
		$customer = self::factory()->user->create( array( 'role' => 'customer' ) );
		$product  = WC_Helper_Product::create_simple_product();
		$this->register_legacy_proxy_function_mocks(
			array(
				'is_multisite'           => static fn() => true,
				'is_user_member_of_blog' => static fn() => false,
				'user_can'               => static fn() => $network_admin,
			)
		);

		$result = wp_get_ability( OrderCreate::ABILITY_NAME )->execute(
			array(
				'customer_id' => $customer,
				'line_items'  => array( array( 'product_id' => $product->get_id() ) ),
			)
		);

		if ( $network_admin ) {
			$this->assertIsArray( $result );
			$this->assertSame( $customer, wc_get_order( $result['order']['id'] )->get_customer_id() );
		} else {
			$this->assertWPError( $result );
			$this->assertSame( array( 'woocommerce_ability_order_customer_not_found' ), $result->get_error_codes() );
		}
	}

	/**
	 * @testdox Should refuse a shipping total in exponent notation, which formatting would save as another amount.
	 */
	public function test_refuses_a_shipping_total_with_an_exponent(): void {
		$product = WC_Helper_Product::create_simple_product();

		$error = $this->execute_error(
			array(
				'line_items'     => array( array( 'product_id' => $product->get_id() ) ),
				'shipping_lines' => array(
					array(
						'method_title' => 'Express',
						'total'        => '1e3',
					),
				),
			)
		);

		$this->assertSame( array( 'woocommerce_ability_order_shipping_line_total_invalid' ), $error->get_error_codes() );
	}

	/**
	 * @testdox Should refuse and roll back a pending order whose recalculated totals cannot be saved, with the feature off.
	 */
	public function test_refuses_the_order_when_the_recalculation_does_not_save(): void {
		$this->set_feature( false );
		$before  = $this->get_order_ids();
		$product = WC_Helper_Product::create_simple_product();
		$saves   = 0;
		add_action(
			'woocommerce_before_order_object_save',
			static function () use ( &$saves ): void {
				if ( ++$saves > 1 ) {
					throw new \Exception( 'Forced recalculation save failure' );
				}
			}
		);

		$error = $this->execute_error(
			array( 'line_items' => array( array( 'product_id' => $product->get_id() ) ) )
		);

		$this->assertSame( 'woocommerce_ability_save_failed', $error->get_error_code() );
		$this->assertEqualsCanonicalizing( $before, $this->get_order_ids() );
	}

	/**
	 * @testdox Should refuse an input without a line item, a shipping line without a method title, and a line item without a product.
	 *
	 * @testWith [{}]
	 *           [{"customer_note": "Call back."}]
	 *           [{"line_items": [{"product_id": 1}], "shipping_lines": [{"total": "3"}]}]
	 *           [{"line_items": [{"quantity": 2}]}]
	 *
	 * @param array $input Ability input.
	 */
	public function test_schema_refuses_missing_lines( array $input ): void {
		$schema = wp_get_ability( OrderCreate::ABILITY_NAME )->get_input_schema();

		$this->assertWPError( rest_validate_value_from_schema( $input, $schema, 'input' ) );
	}

	/**
	 * @testdox Should refuse a user who cannot create orders.
	 */
	public function test_refuses_user_without_create_capability(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'customer' ) ) );

		$this->assertFalse( OrderCreate::can_create_order() );
	}

	/**
	 * @testdox Should write the fields of a product line and a shipping line, and total the order after the field writes.
	 */
	public function test_writes_line_fields_before_the_totals(): void {
		$this->enable_extensible_abilities(
			static function (): void {
				ExtensibleAbilities::register_field(
					array(
						'resource'       => 'order_item',
						'namespace'      => 'test-ext',
						'field'          => 'surcharge',
						'object_types'   => array( 'include' => array( 'line_item' ) ),
						'input_schema'   => array( 'type' => 'integer' ),
						'stage_callback' => static function ( \WC_Order_Item_Product $item, int $value ) {
							$item->set_total( (string) ( (float) $item->get_total() + $value ) );
						},
					)
				);
				ExtensibleAbilities::register_field(
					array(
						'resource'       => 'order_item',
						'namespace'      => 'test-ext',
						'field'          => 'tracking',
						'object_types'   => array( 'include' => array( 'shipping' ) ),
						'input_schema'   => array( 'type' => 'string' ),
						'stage_callback' => static fn( \WC_Order_Item_Shipping $item, string $value ) => $item->update_meta_data( '_test_tracking', $value ),
					)
				);
			}
		);
		$this->register_abilities_again( 'woocommerce/order-create' );
		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( '10' );
		$product->save();

		$result = $this->execute(
			array(
				'line_items'     => array(
					array(
						'product_id' => $product->get_id(),
						'extensions' => array( 'test-ext' => array( 'surcharge' => 5 ) ),
					),
				),
				'shipping_lines' => array(
					array(
						'method_title' => 'Courier',
						'total'        => '3',
						'extensions'   => array( 'test-ext' => array( 'tracking' => 'TRK1' ) ),
					),
				),
			)
		);

		$order = wc_get_order( $result['order']['id'] );
		$this->assertEquals( 18, (float) $order->get_total(), 'The totals should include the price that the field gave the line.' );
		$this->assertSame( 'TRK1', current( $order->get_items( 'shipping' ) )->get_meta( '_test_tracking' ) );
	}

	/**
	 * Run order-create and check it succeeded.
	 *
	 * @param array $input Ability input.
	 * @return array
	 */
	private function execute( array $input ): array {
		$result = wp_get_ability( OrderCreate::ABILITY_NAME )->execute( $input );

		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );

		return $result;
	}

	/**
	 * Run order-create and check it was refused.
	 *
	 * @param array $input Ability input.
	 * @return \WP_Error
	 */
	private function execute_error( array $input ): \WP_Error {
		$result = wp_get_ability( OrderCreate::ABILITY_NAME )->execute( $input );

		$this->assertWPError( $result );

		return $result;
	}

	/**
	 * IDs of every order, of any status.
	 *
	 * @return int[]
	 */
	private function get_order_ids(): array {
		return wc_get_orders(
			array(
				'limit'  => -1,
				'return' => 'ids',
				'status' => array_keys( wc_get_order_statuses() ),
			)
		);
	}

	/**
	 * Turn the extensible abilities feature on or off. The test transaction rolls the option back.
	 *
	 * @param bool $enabled Whether the feature is on.
	 */
	private function set_feature( bool $enabled ): void {
		if ( $enabled ) {
			$this->enable_extensible_abilities();
			return;
		}
		update_option( 'woocommerce_feature_' . ExtensibleAbilitiesRuntime::FEATURE_ID . '_enabled', 'no' );
	}

	/**
	 * Create a variable product with one variation priced at 10.
	 *
	 * @return array{0: \WC_Product_Variable, 1: \WC_Product_Variation}
	 */
	private function create_variable_product(): array {
		return WC_Helper_Product::create_variation_product_with_global_attributes(
			'Variable product',
			array( 'pa_size' => 'small' ),
			array( 'size' => array( 'small' ) )
		);
	}

	/**
	 * Enable a gateway with a title, and reload the gateways so the change applies.
	 *
	 * @param string $id    Gateway ID.
	 * @param string $title Gateway title.
	 */
	private function enable_gateway( string $id, string $title ): void {
		update_option(
			'woocommerce_' . $id . '_settings',
			array(
				'enabled' => 'yes',
				'title'   => $title,
			)
		);
		WC()->payment_gateways()->payment_gateways = array();
		WC()->payment_gateways()->init();
	}
}
