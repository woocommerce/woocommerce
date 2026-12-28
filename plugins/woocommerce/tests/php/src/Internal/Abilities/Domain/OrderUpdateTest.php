<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Abilities\Domain;

use Automattic\Jetpack\Constants;
use Automattic\WooCommerce\Abilities\ExtensibleAbilities;
use Automattic\WooCommerce\Internal\Abilities\ExtensibleAbilitiesRuntime;
use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Internal\Tax\EnteredLinePrice;
use Automattic\WooCommerce\Tests\Internal\Abilities\ExtensibleAbilitiesTestTrait;
use WC_Helper_Order;
use WC_Helper_Product;
use WC_Unit_Test_Case;

/**
 * Tests for the address, shipping line and product line rules of the order-update ability.
 */
class OrderUpdateTest extends WC_Unit_Test_Case {

	use ExtensibleAbilitiesTestTrait;

	/**
	 * An administrator, who may edit orders.
	 *
	 * @var int
	 */
	private static $administrator_id;

	/**
	 * The user outlives each test's rollback; WordPress deletes it after the class.
	 *
	 * @param \WP_UnitTest_Factory $factory WordPress unit test factory.
	 */
	public static function wpSetUpBeforeClass( $factory ): void {
		self::$administrator_id = $factory->user->create( array( 'role' => 'administrator' ) );
	}

	/**
	 * Log in as the administrator.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->isolate_extensible_abilities();
		wp_set_current_user( self::$administrator_id );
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
	 * @testdox Should set only the sent address fields and format the postcode for its country.
	 */
	public function test_sets_only_sent_address_fields(): void {
		$order = wc_create_order();
		$order->set_billing_last_name( 'Sormani' );
		$order->save();

		$this->execute(
			array(
				'id'       => $order->get_id(),
				'billing'  => array(
					'first_name' => 'Ana',
					'email'      => 'ana@example.com',
				),
				'shipping' => array(
					'city'     => 'London',
					'country'  => 'GB',
					'postcode' => 'sw1a1aa',
				),
			)
		);

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'Ana', $order->get_billing_first_name() );
		$this->assertSame( 'Sormani', $order->get_billing_last_name(), 'A field that is not sent should keep its value.' );
		$this->assertSame( 'ana@example.com', $order->get_billing_email() );
		$this->assertSame( 'London', $order->get_shipping_city() );
		$this->assertSame( 'GB', $order->get_shipping_country() );
		$this->assertSame( 'SW1A 1AA', $order->get_shipping_postcode() );
	}

	/**
	 * @testdox Should change other address fields while the saved state no longer matches the saved country.
	 */
	public function test_outdated_saved_state_does_not_block_other_fields(): void {
		$order = wc_create_order();
		$order->set_billing_country( 'US' );
		$order->set_billing_state( 'XX' );
		$order->save();

		$result = $this->execute(
			array(
				'id'      => $order->get_id(),
				'billing' => array( 'phone' => '555-0199' ),
			)
		);

		$this->assertNotWPError( $result );
		$this->assertSame( '555-0199', wc_get_order( $order->get_id() )->get_billing_phone() );
	}

	/**
	 * @testdox Should refuse every bad address field in one error, check the state against the saved country, and save nothing.
	 */
	public function test_refuses_every_bad_address_field_and_saves_nothing(): void {
		$order = wc_create_order();
		$order->set_billing_email( 'admin@example.org' );
		$order->set_billing_country( 'US' );
		$order->set_billing_state( 'NY' );
		$order->save();

		$error = $this->execute_error(
			array(
				'id'            => $order->get_id(),
				'billing'       => array(
					'email'    => 'not-an-email',
					'state'    => 'ZZ',
					'postcode' => 'ABCDE',
				),
				'shipping'      => array(
					'country'  => 'XX',
					'postcode' => 'not checked',
				),
				'customer_note' => 'Leave at the door.',
			)
		);

		$this->assertEqualsCanonicalizing(
			array(
				'woocommerce_order_billing_email_invalid',
				'woocommerce_order_billing_state_invalid',
				'woocommerce_order_billing_postcode_invalid',
				'woocommerce_order_shipping_country_invalid',
			),
			$error->get_error_codes(),
			'A bad country should skip the postcode check, which depends on the country.'
		);

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'admin@example.org', $order->get_billing_email() );
		$this->assertSame( 'NY', $order->get_billing_state() );
		$this->assertSame( '', $order->get_customer_note(), 'A refused address should stop the other fields from saving.' );
	}

	/**
	 * @testdox Should strip tags from the customer note.
	 */
	public function test_sanitizes_customer_note(): void {
		$order = wc_create_order();

		$this->execute(
			array(
				'id'            => $order->get_id(),
				'customer_note' => '<b>Leave</b> at the door.',
			)
		);

		$this->assertSame( 'Leave at the door.', wc_get_order( $order->get_id() )->get_customer_note() );
	}

	/**
	 * @testdox Should change a shipping line, add one, and recalculate the totals.
	 *
	 * @dataProvider feature_states
	 * @param bool $enabled Whether the extensible abilities feature is on.
	 */
	public function test_changes_and_adds_shipping_lines( bool $enabled ): void {
		$this->set_feature( $enabled );
		$order       = WC_Helper_Order::create_order();
		$shipping_id = array_key_first( $order->get_shipping_methods() );

		$this->execute(
			array(
				'id'             => $order->get_id(),
				'shipping_lines' => array(
					array(
						'id'    => $shipping_id,
						'total' => '5',
					),
					array(
						'method_id'    => 'local_pickup',
						'method_title' => 'Pickup',
						'total'        => '0',
					),
				),
			)
		);

		$order = wc_get_order( $order->get_id() );
		$lines = array_values( $order->get_shipping_methods() );
		$this->assertCount( 2, $lines );
		$this->assertSame( '5', $lines[0]->get_total() );
		$this->assertSame( 'Flat rate shipping', $lines[0]->get_method_title(), 'A field that is not sent should keep its value.' );
		$this->assertSame( 'local_pickup', $lines[1]->get_method_id() );
		$this->assertSame( 'Pickup', $lines[1]->get_method_title() );
		$this->assertSame( '45.00', $order->get_total(), 'Four products at 10 plus 5 shipping.' );
	}

	/**
	 * @testdox Should refuse every bad shipping line in one error and save nothing.
	 */
	public function test_refuses_bad_shipping_lines(): void {
		$order = WC_Helper_Order::create_order();

		$error = $this->execute_error(
			array(
				'id'             => $order->get_id(),
				'shipping_lines' => array(
					array( 'total' => '3' ),
					array(
						'method_title' => 'Express',
						'total'        => '-1',
					),
					array(
						'id'    => PHP_INT_MAX,
						'total' => '3',
					),
				),
			)
		);

		$this->assertEqualsCanonicalizing(
			array(
				'woocommerce_ability_shipping_line_method_title_required',
				'woocommerce_order_shipping_line_total_invalid',
				'woocommerce_order_line_not_found',
			),
			$error->get_error_codes()
		);
		$this->assertCount( 1, wc_get_order( $order->get_id() )->get_shipping_methods() );
	}

	/**
	 * @testdox Should accept a shipping total that has no digit before or after the decimal point.
	 *
	 * @testWith [".5", "0.50"]
	 *           ["5.", "5.00"]
	 *
	 * @param string $total    Shipping total sent.
	 * @param string $expected Shipping total saved.
	 */
	public function test_accepts_a_shipping_total_without_leading_or_trailing_digits( string $total, string $expected ): void {
		$order = WC_Helper_Order::create_order();
		$line  = current( $order->get_shipping_methods() );

		$this->execute(
			array(
				'id'             => $order->get_id(),
				'shipping_lines' => array(
					array(
						'id'    => $line->get_id(),
						'total' => $total,
					),
				),
			)
		);

		$this->assertSame( $expected, wc_format_decimal( current( wc_get_order( $order->get_id() )->get_shipping_methods() )->get_total(), 2 ) );
	}

	/**
	 * @testdox Should add a simple product and a variation, with one as the default quantity, and recalculate the totals.
	 *
	 * @dataProvider feature_states
	 * @param bool $enabled Whether the extensible abilities feature is on.
	 */
	public function test_adds_product_lines( bool $enabled ): void {
		$this->set_feature( $enabled );
		$order     = WC_Helper_Order::create_order();
		$simple    = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => '7' ) );
		$variation = $this->create_variable_product()[1];

		$result = $this->execute(
			array(
				'id'         => $order->get_id(),
				'line_items' => array(
					array(
						'product_id' => $simple->get_id(),
						'quantity'   => 2,
					),
					array( 'product_id' => $variation->get_id() ),
				),
			)
		);

		$order = wc_get_order( $order->get_id() );
		$added = array_values( array_slice( $order->get_items(), 1 ) );
		$this->assertCount( 2, $added );
		$this->assertSame( $simple->get_id(), $added[0]->get_product_id() );
		$this->assertSame( 2, $added[0]->get_quantity() );
		$this->assertSame( $variation->get_id(), $added[1]->get_variation_id() );
		$this->assertSame( 1, $added[1]->get_quantity() );
		$this->assertEqualsCanonicalizing( array_keys( $order->get_items() ), array_column( $result['order']['line_items'], 'id' ), 'The output should carry the IDs of the added lines.' );
		$this->assertSame( '74.00', $order->get_total() );
	}

	/**
	 * @testdox Should refuse an added line whose recalculated totals cannot be saved, with the feature off.
	 */
	public function test_refuses_a_line_when_the_recalculation_does_not_save(): void {
		$this->set_feature( false );
		$order   = WC_Helper_Order::create_order();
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
			array(
				'id'         => $order->get_id(),
				'line_items' => array( array( 'product_id' => $product->get_id() ) ),
			)
		);

		$this->assertSame( 'woocommerce_ability_save_failed', $error->get_error_code() );
		$this->assertCount( 1, wc_get_order( $order->get_id() )->get_items() );
	}

	/**
	 * @testdox Should split a line priced including tax again at a new quantity, so the customer pays the price × quantity.
	 */
	public function test_splits_a_tax_inclusive_line_at_a_new_quantity(): void {
		update_option( 'woocommerce_prices_include_tax', 'yes' );
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_tax_round_at_subtotal', 'no' );
		update_option( 'woocommerce_default_country', 'GB' );
		update_option( 'woocommerce_tax_based_on', 'billing' );
		\WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'GB',
				'tax_rate'          => '20.0000',
				'tax_rate_name'     => 'VAT',
				'tax_rate_priority' => '1',
				'tax_rate_order'    => '1',
				'tax_rate_class'    => '',
			)
		);
		$product = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => '9.99' ) );
		$order   = wc_create_order();
		$order->set_billing_country( 'GB' );
		$order->save();
		$order->add_product( $product, 1, array( 'order' => $order ) );
		$order->calculate_totals( true );

		$this->execute(
			array(
				'id'         => $order->get_id(),
				'line_items' => array(
					array(
						'id'       => array_key_first( $order->get_items() ),
						'quantity' => 3,
					),
				),
			)
		);

		$updated = wc_get_order( $order->get_id() );
		$item    = current( $updated->get_items() );

		$this->assertSame( '29.97', $updated->get_total() );
		$this->assertIsArray( $item->get_meta( EnteredLinePrice::META_KEY ), 'Snapshot kept' );
		$this->assertSame( round( (float) $item->get_total(), 2 ), (float) $item->get_total(), 'Whole-penny price before tax' );
	}

	/**
	 * @testdox Should refuse every bad product line in one error and save nothing.
	 */
	public function test_refuses_bad_product_lines(): void {
		$order    = WC_Helper_Order::create_order();
		$variable = $this->create_variable_product()[0];
		$simple   = WC_Helper_Product::create_simple_product();
		add_filter( 'woocommerce_quantity_input_min_admin', static fn() => 5 );

		$error = $this->execute_error(
			array(
				'id'         => $order->get_id(),
				'line_items' => array(
					array( 'product_id' => PHP_INT_MAX ),
					array( 'product_id' => $variable->get_id() ),
					array(
						'product_id' => $simple->get_id(),
						'quantity'   => 2,
					),
					array(
						'id'         => array_key_first( $order->get_items() ),
						'product_id' => $simple->get_id(),
					),
				),
			)
		);

		$this->assertEqualsCanonicalizing(
			array(
				'woocommerce_order_product_not_found',
				'woocommerce_order_product_variable',
				'woocommerce_order_line_item_quantity_invalid',
				'woocommerce_ability_line_item_target_invalid',
			),
			$error->get_error_codes()
		);
		$this->assertCount( 1, wc_get_order( $order->get_id() )->get_items() );
	}

	/**
	 * @testdox Should refuse a fractional quantity on a changed line that the store would round, and scale the line to it when the store sells fractional quantities.
	 */
	public function test_changes_a_line_to_a_fractional_quantity_only_when_the_store_keeps_it(): void {
		$order   = WC_Helper_Order::create_order();
		$line_id = array_key_first( $order->get_items() );
		$input   = array(
			'id'         => $order->get_id(),
			'line_items' => array(
				array(
					'id'       => $line_id,
					'quantity' => 1.5,
				),
			),
		);

		$error = $this->execute_error( $input );

		$this->assertSame( array( 'woocommerce_order_line_item_quantity_invalid' ), $error->get_error_codes() );
		$this->assertSame( 400, $error->get_error_data()['status'] );
		$this->assertSame( 4, wc_get_order( $order->get_id() )->get_item( $line_id )->get_quantity(), 'A refused line should keep its quantity.' );

		remove_filter( 'woocommerce_stock_amount', 'intval' );
		add_filter( 'woocommerce_stock_amount', 'floatval' );

		$this->execute( $input );

		$item = wc_get_order( $order->get_id() )->get_item( $line_id );
		$this->assertSame( 1.5, $item->get_quantity() );
		$this->assertSame( 15.0, (float) $item->get_subtotal(), 'The subtotal should keep the price of 10 per unit.' );
		$this->assertSame( 15.0, (float) $item->get_total(), 'The total should keep the price of 10 per unit.' );
	}

	/**
	 * @testdox Should reduce the stock of an added product on an on-hold order and note the change.
	 *
	 * @dataProvider feature_states
	 * @param bool $enabled Whether the extensible abilities feature is on.
	 */
	public function test_added_line_reduces_stock_on_on_hold_order( bool $enabled ): void {
		$this->set_feature( $enabled );
		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::ON_HOLD );
		$order->save();
		$product = WC_Helper_Product::create_simple_product(
			true,
			array(
				'manage_stock'   => true,
				'stock_quantity' => 10,
			)
		);

		$this->execute(
			array(
				'id'         => $order->get_id(),
				'line_items' => array(
					array(
						'product_id' => $product->get_id(),
						'quantity'   => 3,
					),
				),
			)
		);

		$this->assertSame( 7, wc_get_product( $product->get_id() )->get_stock_quantity() );
		$notes = wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' );
		$this->assertContains( 'Adjusted stock: ' . $product->get_name() . ' (10&rarr;7)', $notes );
	}

	/**
	 * @testdox Should set the payment method and its title from an enabled gateway, without paying the order.
	 *
	 * @dataProvider feature_states
	 * @param bool $enabled Whether the extensible abilities feature is on.
	 */
	public function test_sets_the_payment_method_without_paying_the_order( bool $enabled ): void {
		$this->set_feature( $enabled );
		$this->enable_gateway( 'cheque', 'Purchase order' );
		$order = wc_create_order();

		$result = $this->execute(
			array(
				'id'             => $order->get_id(),
				'payment_method' => 'cheque',
			)
		);

		$this->assertSame( 'cheque', $result['order']['payment_method'] );
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'cheque', $order->get_payment_method() );
		$this->assertSame( 'Purchase order', $order->get_payment_method_title() );
		$this->assertSame( OrderStatus::PENDING, $order->get_status() );
		$this->assertNull( $order->get_date_paid() );
	}

	/**
	 * @testdox Should refuse a gateway that is not enabled, name the enabled gateways, and save nothing.
	 */
	public function test_refuses_a_payment_method_that_is_not_enabled(): void {
		$this->enable_gateway( 'bacs', 'Bank transfer' );
		$order = wc_create_order();
		$order->set_payment_method( 'bacs' );
		$order->save();

		$error = $this->execute_error(
			array(
				'id'             => $order->get_id(),
				'payment_method' => 'cheque',
				'customer_note'  => 'Paid by purchase order.',
			)
		);

		$this->assertSame( array( 'woocommerce_order_payment_method_invalid' ), $error->get_error_codes() );
		$this->assertStringEndsWith( 'Send one of: bacs.', $error->get_error_message(), 'Only enabled gateways should be offered.' );
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'bacs', $order->get_payment_method() );
		$this->assertSame( '', $order->get_customer_note() );
	}

	/**
	 * @testdox Should keep the payment method title when the call sends the gateway the order already has, even a disabled one.
	 */
	public function test_keeps_the_payment_method_title_when_the_gateway_does_not_change(): void {
		$order = wc_create_order();
		$order->set_payment_method( 'bacs' );
		$order->set_payment_method_title( 'Bank transfer (ref 123)' );
		$order->save();

		$this->execute(
			array(
				'id'             => $order->get_id(),
				'payment_method' => 'bacs',
			)
		);

		$this->assertSame( 'Bank transfer (ref 123)', wc_get_order( $order->get_id() )->get_payment_method_title() );
	}

	/**
	 * Run order-update and check it succeeded.
	 *
	 * @param array $input Ability input.
	 * @return array
	 */
	private function execute( array $input ): array {
		$result = wp_get_ability( 'woocommerce/order-update' )->execute( $input );

		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );

		return $result;
	}

	/**
	 * @testdox Should write an order_item field on a product line, and total the order after the field write.
	 */
	public function test_writes_a_line_field_before_the_totals(): void {
		$this->enable_line_field( array() );
		$order  = WC_Helper_Order::create_order();
		$item   = current( $order->get_items() );
		$before = (float) $order->get_total();

		$this->execute(
			array(
				'id'         => $order->get_id(),
				'line_items' => array(
					array(
						'id'         => $item->get_id(),
						'extensions' => array( 'test-ext' => array( 'surcharge' => 5 ) ),
					),
				),
			)
		);

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( '5', $order->get_item( $item->get_id() )->get_meta( '_test_surcharge' ) );
		$this->assertEquals( $before + 5, (float) $order->get_total(), 'The totals should include the price that the field gave the line.' );
	}

	/**
	 * @testdox Should refuse a line field whose object types leave out the line, and name the line.
	 */
	public function test_refuses_a_line_field_of_another_line_type(): void {
		$this->enable_line_field( array( 'include' => array( 'shipping' ) ) );
		$order = WC_Helper_Order::create_order();
		$item  = current( $order->get_items() );

		$error = $this->execute_error(
			array(
				'id'         => $order->get_id(),
				'line_items' => array(
					array(
						'id'         => $item->get_id(),
						'extensions' => array( 'test-ext' => array( 'surcharge' => 5 ) ),
					),
				),
			)
		);

		$this->assertStringStartsWith( 'line_items[0]: ', $error->get_error_message() );
	}

	/**
	 * @testdox Should give the order_item after-save callbacks a removed line as a deleted order item.
	 */
	public function test_removed_line_reaches_the_after_save_callbacks_as_a_deleted_order_item(): void {
		$deleted       = null;
		$order_deleted = null;
		$this->enable_extensible_abilities(
			static function () use ( &$deleted, &$order_deleted ): void {
				ExtensibleAbilities::register_after_save(
					array(
						'resource'  => 'order_item',
						'namespace' => 'test-ext',
						'callback'  => static function ( $context ) use ( &$deleted ) {
							$deleted = $context->deleted();
							return null;
						},
					)
				);
				ExtensibleAbilities::register_after_save(
					array(
						'resource'  => 'order',
						'namespace' => 'test-ext',
						'callback'  => static function ( $context ) use ( &$order_deleted ) {
							$order_deleted = $context->deleted();
							return null;
						},
					)
				);
			}
		);
		$order = WC_Helper_Order::create_order();
		$item  = current( $order->get_items() );

		$this->execute(
			array(
				'id'           => $order->get_id(),
				'remove_items' => array( $item->get_id() ),
			)
		);

		$this->assertIsArray( $deleted, 'The order_item callbacks should run for a call that only removes a line.' );
		$this->assertCount( 1, $deleted );
		$this->assertInstanceOf( \WC_Order_Item_Product::class, $deleted[0] );
		$this->assertSame( $item->get_id(), $deleted[0]->get_id() );
		$this->assertSame( array(), $order_deleted, 'The order callbacks should not get the deleted order items.' );
	}

	/**
	 * @testdox Should total the order again when an order field changes the price of its lines, for a stored line and a new one.
	 */
	public function test_totals_the_lines_that_an_order_field_repriced(): void {
		$this->enable_extensible_abilities(
			static function (): void {
				ExtensibleAbilities::register_field(
					array(
						'resource'       => 'order',
						'namespace'      => 'test-ext',
						'field'          => 'flat_price',
						'input_schema'   => array( 'type' => 'integer' ),
						'stage_callback' => static function ( \WC_Order $order, int $price ) {
							foreach ( $order->get_items() as $item ) {
								$item->set_total( (string) $price );
							}
						},
					)
				);
			}
		);
		$this->register_abilities_again( 'woocommerce/order-update' );
		$product = WC_Helper_Product::create_simple_product();
		$order   = wc_create_order();
		$order->add_product( $product, 1 );
		$order->calculate_totals();
		$order->save();

		$this->execute(
			array(
				'id'         => $order->get_id(),
				'extensions' => array( 'test-ext' => array( 'flat_price' => 3 ) ),
			)
		);
		$this->assertEquals( 3, wc_get_order( $order->get_id() )->get_total() );

		$this->execute(
			array(
				'id'         => $order->get_id(),
				'line_items' => array( array( 'product_id' => $product->get_id() ) ),
				'extensions' => array( 'test-ext' => array( 'flat_price' => 4 ) ),
			)
		);
		$this->assertEquals( 8, wc_get_order( $order->get_id() )->get_total() );
	}

	/**
	 * @testdox Should not add a new line that an order field removed, or give it to the callbacks.
	 */
	public function test_does_not_add_a_new_line_that_an_order_field_removed(): void {
		$objects = array();
		$this->enable_extensible_abilities(
			static function () use ( &$objects ): void {
				ExtensibleAbilities::register_field(
					array(
						'resource'       => 'order',
						'namespace'      => 'test-ext',
						'field'          => 'drop_new',
						'input_schema'   => array( 'type' => 'boolean' ),
						'stage_callback' => static function ( \WC_Order $order ) {
							foreach ( $order->get_items() as $key => $item ) {
								if ( 0 === $item->get_id() ) {
									$order->remove_item( $key );
								}
							}
						},
					)
				);
				ExtensibleAbilities::register_validator(
					array(
						'resource'  => 'order',
						'namespace' => 'test-ext',
						'callback'  => static function ( $context ) use ( &$objects ) {
							$objects[] = count( $context->objects() );
							return null;
						},
					)
				);
				ExtensibleAbilities::register_after_save(
					array(
						'resource'  => 'order_item',
						'namespace' => 'test-ext',
						'callback'  => static function ( $context ) use ( &$objects ) {
							$objects[] = count( $context->saved() );
							return null;
						},
					)
				);
			}
		);
		$this->register_abilities_again( 'woocommerce/order-update' );
		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::ON_HOLD );
		$order->save();
		$ids = array_keys( $order->get_items() );

		$this->execute(
			array(
				'id'         => $order->get_id(),
				'line_items' => array( array( 'product_id' => WC_Helper_Product::create_simple_product()->get_id() ) ),
				'extensions' => array( 'test-ext' => array( 'drop_new' => true ) ),
			)
		);

		$this->assertSame( $ids, array_keys( wc_get_order( $order->get_id() )->get_items() ) );
		$this->assertSame( array( 1 ), $objects, 'The callbacks should only get the order.' );
	}

	/**
	 * @testdox Should treat a line that a field write removed as a removed line: validated, deleted and its stock given back.
	 */
	public function test_removes_a_line_that_a_stage_callback_removed(): void {
		$deleting = array();
		$this->enable_extensible_abilities(
			static function () use ( &$deleting ): void {
				ExtensibleAbilities::register_field(
					array(
						'resource'       => 'order',
						'namespace'      => 'test-ext',
						'field'          => 'drop_line',
						'input_schema'   => array( 'type' => 'integer' ),
						'stage_callback' => static fn( \WC_Order $order, int $item_id ) => $order->remove_item( $item_id ),
					)
				);
				ExtensibleAbilities::register_validator(
					array(
						'resource'  => 'order_item',
						'namespace' => 'test-ext',
						'callback'  => static function ( $context ) use ( &$deleting ) {
							if ( $context->deleting() ) {
								$deleting[] = $context->object()->get_id();
							}
							return null;
						},
					)
				);
			}
		);
		$this->register_abilities_again( 'woocommerce/order-update' );
		$product = WC_Helper_Product::create_simple_product();
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 10 );
		$product->save();
		$order = WC_Helper_Order::create_order();
		$order->add_product( $product, 2 );
		$order->set_status( OrderStatus::ON_HOLD );
		$order->save();
		wc_reduce_stock_levels( $order->get_id() );
		$line = current( array_filter( $order->get_items(), static fn( $item ) => $item->get_product_id() === $product->get_id() ) );
		$this->assertSame( 8, wc_get_product( $product->get_id() )->get_stock_quantity() );

		$this->execute(
			array(
				'id'         => $order->get_id(),
				'extensions' => array( 'test-ext' => array( 'drop_line' => $line->get_id() ) ),
			)
		);

		$this->assertSame( array( $line->get_id() ), $deleting, 'The order_item validators should check the removed line as deleted.' );
		$this->assertFalse( wc_get_order( $order->get_id() )->get_item( $line->get_id() ) );
		$this->assertSame( 10, wc_get_product( $product->get_id() )->get_stock_quantity(), 'The stock of the removed line should come back.' );
	}

	/**
	 * @testdox Should start the refusal of each line with its place in the input, or with its name when a field write added it.
	 */
	public function test_names_each_refused_line(): void {
		$extra = WC_Helper_Product::create_simple_product();
		$extra->set_name( 'Bundled extra' );
		$extra->save();
		$this->enable_extensible_abilities(
			static function () use ( $extra ): void {
				ExtensibleAbilities::register_field(
					array(
						'resource'       => 'order',
						'namespace'      => 'test-ext',
						'field'          => 'add_extra',
						'input_schema'   => array( 'type' => 'boolean' ),
						'stage_callback' => static function ( \WC_Order $order ) use ( $extra ) {
							$line = new \WC_Order_Item_Product();
							$line->set_product( $extra );
							$order->add_item( $line );
						},
					)
				);
				ExtensibleAbilities::register_validator(
					array(
						'resource'  => 'order_item',
						'namespace' => 'test-ext',
						'callback'  => static fn() => new \WP_Error( 'refused', 'Refused.' ),
					)
				);
			}
		);
		$this->register_abilities_again( 'woocommerce/order-update' );
		$order    = WC_Helper_Order::create_order();
		$item     = current( $order->get_items() );
		$shipping = current( $order->get_items( 'shipping' ) );
		$removed  = $order->get_item( $order->add_product( $extra, 1 ) );
		$order->save();

		$error = $this->execute_error(
			array(
				'id'             => $order->get_id(),
				'line_items'     => array(
					array( 'product_id' => $extra->get_id() ),
					array(
						'id'       => $item->get_id(),
						'quantity' => 2,
					),
				),
				'shipping_lines' => array( array( 'id' => $shipping->get_id() ) ),
				'remove_items'   => array( $removed->get_id() ),
				'extensions'     => array( 'test-ext' => array( 'add_extra' => true ) ),
			)
		);

		$message = $error->get_error_message();
		foreach ( array( 'line_items[0]: ', 'line_items[1]: ', 'shipping_lines[0]: ', 'remove_items[0]: ', 'new line "Bundled extra": ' ) as $label ) {
			$this->assertStringContainsString( $label . 'Refused.', $message );
		}
	}

	/**
	 * @testdox Should write a line field that changes no line cost without a new total, on an order with the status $status.
	 *
	 * @testWith ["processing"]
	 *           ["pending"]
	 * @param string $status Order status. The lines of a processing order cannot change.
	 */
	public function test_writes_a_line_field_without_a_new_total( string $status ): void {
		$this->enable_line_field( array(), false );
		$order = WC_Helper_Order::create_order();
		$order->set_total( '99' );
		$order->set_status( $status );
		$order->save();
		$item  = current( $order->get_items() );
		$total = $order->get_total();

		$this->execute(
			array(
				'id'         => $order->get_id(),
				'line_items' => array(
					array(
						'id'         => $item->get_id(),
						'extensions' => array( 'test-ext' => array( 'surcharge' => 5 ) ),
					),
				),
			)
		);

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( '5', $order->get_item( $item->get_id() )->get_meta( '_test_surcharge' ) );
		$this->assertSame( $total, $order->get_total(), 'A total set by hand should stay.' );
	}

	/**
	 * Changes to the lines of an order, by the input or by a field write.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function line_changes(): array {
		return array(
			'new quantity'                      => array( 'quantity' ),
			'same quantity'                     => array( 'same_quantity' ),
			'removed line'                      => array( 'remove' ),
			'new quantity with an editable status from a field' => array( 'editable_status' ),
			'new product line'                  => array( 'product' ),
			'new shipping line'                 => array( 'shipping' ),
			'line field that changes the price' => array( 'line_field' ),
			'order field that adds a line'      => array( 'order_field' ),
		);
	}

	/**
	 * @testdox Should refuse to change the lines of an order that is not editable, and change nothing, for a $change.
	 *
	 * @dataProvider line_changes
	 * @param string $change What changes the lines.
	 */
	public function test_refuses_a_line_change_on_an_order_that_is_not_editable( string $change ): void {
		$extra = WC_Helper_Product::create_simple_product();
		$this->enable_extensible_abilities(
			static function () use ( $extra ): void {
				ExtensibleAbilities::register_field(
					array(
						'resource'       => 'order_item',
						'namespace'      => 'test-ext',
						'field'          => 'surcharge',
						'input_schema'   => array( 'type' => 'integer' ),
						'stage_callback' => static function ( \WC_Order_Item_Product $item, int $value ) {
							$item->set_total( (string) ( (float) $item->get_total() + $value ) );
						},
					)
				);
				ExtensibleAbilities::register_field(
					array(
						'resource'       => 'order',
						'namespace'      => 'test-ext',
						'field'          => 'add_extra',
						'input_schema'   => array( 'type' => 'boolean' ),
						'stage_callback' => static function ( \WC_Order $order ) use ( $extra ) {
							$line = new \WC_Order_Item_Product();
							$line->set_product( $extra );
							$line->set_quantity( 1 );
							$line->set_subtotal( 7 );
							$line->set_total( 7 );
							$order->add_item( $line );
						},
					)
				);
				self::register_status_field();
			}
		);
		$this->register_abilities_again( 'woocommerce/order-update' );
		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::PROCESSING );
		$order->save();
		$item   = current( $order->get_items() );
		$total  = $order->get_total();
		$inputs = array(
			'quantity'        => array(
				'line_items' => array(
					array(
						'id'       => $item->get_id(),
						'quantity' => 1,
					),
				),
			),
			'same_quantity'   => array(
				'line_items' => array(
					array(
						'id'       => $item->get_id(),
						'quantity' => 4,
					),
				),
			),
			'remove'          => array( 'remove_items' => array( $item->get_id() ) ),
			'product'         => array( 'line_items' => array( array( 'product_id' => $extra->get_id() ) ) ),
			'shipping'        => array(
				'shipping_lines' => array(
					array(
						'method_title' => 'Courier',
						'total'        => '5',
					),
				),
			),
			'line_field'      => array(
				'line_items' => array(
					array(
						'id'         => $item->get_id(),
						'extensions' => array( 'test-ext' => array( 'surcharge' => 5 ) ),
					),
				),
			),
			'order_field'     => array( 'extensions' => array( 'test-ext' => array( 'add_extra' => true ) ) ),
			'editable_status' => array(
				'line_items' => array(
					array(
						'id'       => $item->get_id(),
						'quantity' => 1,
					),
				),
				'extensions' => array( 'test-ext' => array( 'status' => OrderStatus::ON_HOLD ) ),
			),
		);

		$error = $this->execute_error( array( 'id' => $order->get_id() ) + $inputs[ $change ] );

		$this->assertSame( 'woocommerce_order_not_editable', $error->get_error_code() );
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( $total, $order->get_total() );
		$this->assertSame( array( $item->get_id() ), array_keys( $order->get_items() ) );
		$this->assertSame( 4, $order->get_item( $item->get_id() )->get_quantity() );
	}

	/**
	 * @testdox Should validate, total and reduce the stock of a line that a stage_callback added to the order.
	 */
	public function test_validates_and_totals_a_line_that_a_stage_callback_added(): void {
		$extra = WC_Helper_Product::create_simple_product();
		$extra->set_manage_stock( true );
		$extra->set_stock_quantity( 10 );
		$extra->save();
		$validated = array();
		$this->enable_extensible_abilities(
			static function () use ( $extra, &$validated ): void {
				ExtensibleAbilities::register_field(
					array(
						'resource'       => 'order_item',
						'namespace'      => 'test-ext',
						'field'          => 'add_extra',
						'input_schema'   => array( 'type' => 'boolean' ),
						'stage_callback' => static function ( \WC_Order_Item $item ) use ( $extra ) {
							$line = new \WC_Order_Item_Product();
							$line->set_product( $extra );
							$line->set_quantity( 1 );
							$line->set_subtotal( 7 );
							$line->set_total( 7 );
							$item->get_order()->add_item( $line );
						},
					)
				);
				ExtensibleAbilities::register_validator(
					array(
						'resource'  => 'order_item',
						'namespace' => 'test-ext',
						'callback'  => static function ( $context ) use ( &$validated ) {
							$validated[] = $context->object()->get_product_id();
							return null;
						},
					)
				);
			}
		);
		$this->register_abilities_again( 'woocommerce/order-update' );
		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::ON_HOLD );
		$order->save();
		$item   = current( $order->get_items() );
		$before = (float) $order->get_total();

		$this->execute(
			array(
				'id'         => $order->get_id(),
				'line_items' => array(
					array(
						'id'         => $item->get_id(),
						'extensions' => array( 'test-ext' => array( 'add_extra' => true ) ),
					),
				),
			)
		);

		$order = wc_get_order( $order->get_id() );
		$this->assertContains( $extra->get_id(), $validated, 'The order_item validators should run on the added line.' );
		$this->assertContains( $extra->get_id(), array_map( static fn( $line ) => $line->get_product_id(), array_values( $order->get_items() ) ) );
		$this->assertEquals( $before + 7, (float) $order->get_total(), 'The totals should include the added line.' );
		$this->assertSame( 9, wc_get_product( $extra->get_id() )->get_stock_quantity(), 'The stock of the added line should be reduced.' );
	}

	/**
	 * @testdox Should validate a line that the field of another line changed, and refuse a line that is sent twice.
	 */
	public function test_validates_each_changed_line_once(): void {
		$this->enable_extensible_abilities(
			static function (): void {
				ExtensibleAbilities::register_field(
					array(
						'resource'       => 'order_item',
						'namespace'      => 'test-ext',
						'field'          => 'other_quantity',
						'input_schema'   => array( 'type' => 'integer' ),
						'stage_callback' => static function ( \WC_Order_Item_Product $item, int $quantity ) {
							foreach ( $item->get_order()->get_items() as $other ) {
								if ( $other !== $item ) {
									$other->set_quantity( $quantity );
								}
							}
						},
					)
				);
				ExtensibleAbilities::register_validator(
					array(
						'resource'  => 'order_item',
						'namespace' => 'test-ext',
						'callback'  => static fn( $context ) => $context->object()->get_quantity() > 5 ? new \WP_Error( 'test_too_many', 'Too many.' ) : null,
					)
				);
			}
		);
		$this->register_abilities_again( 'woocommerce/order-update' );
		$order = WC_Helper_Order::create_order();
		$order->add_product( WC_Helper_Product::create_simple_product(), 1 );
		$order->set_status( OrderStatus::ON_HOLD );
		$order->save();
		list( $first, $second ) = array_keys( $order->get_items() );
		$line                   = array(
			'id'         => $first,
			'extensions' => array( 'test-ext' => array( 'other_quantity' => 9 ) ),
		);

		$other    = $this->execute_error(
			array(
				'id'         => $order->get_id(),
				'line_items' => array( $line ),
			)
		);
		$repeated = $this->execute_error(
			array(
				'id'         => $order->get_id(),
				'line_items' => array( $line, $line ),
			)
		);

		$this->assertSame( "line $second: Too many.", $other->get_error_message() );
		$this->assertSame( 1, wc_get_order( $order->get_id() )->get_item( $second )->get_quantity() );
		$this->assertSame( 'woocommerce_ability_line_repeated', $repeated->get_error_code() );
	}

	/**
	 * Register an order_item field that stores its value and can add it to the line total, and register order-update again so
	 * its input schema has the field.
	 *
	 * @param array $object_types  The object_types of the field.
	 * @param bool  $changes_total Whether the field adds its value to the line total.
	 */
	private function enable_line_field( array $object_types, bool $changes_total = true ): void {
		$this->enable_extensible_abilities(
			static function () use ( $object_types, $changes_total ): void {
				ExtensibleAbilities::register_field(
					array_filter(
						array(
							'resource'       => 'order_item',
							'namespace'      => 'test-ext',
							'field'          => 'surcharge',
							'object_types'   => $object_types,
							'input_schema'   => array( 'type' => 'integer' ),
							'stage_callback' => static function ( \WC_Order_Item_Product $item, int $value ) use ( $changes_total ) {
								if ( $changes_total ) {
									$item->set_total( (string) ( (float) $item->get_total() + $value ) );
								}
								$item->update_meta_data( '_test_surcharge', (string) $value );
							},
						)
					)
				);
			}
		);
		$this->register_abilities_again( 'woocommerce/order-update' );
	}

	/**
	 * Run order-update and check it was refused.
	 *
	 * @param array $input Ability input.
	 * @return \WP_Error
	 */
	private function execute_error( array $input ): \WP_Error {
		$result = wp_get_ability( 'woocommerce/order-update' )->execute( $input );

		$this->assertWPError( $result );

		return $result;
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

	/**
	 * @testdox Should apply a status that a field sets once the lines are saved and totalled, and reduce the stock once.
	 */
	public function test_applies_the_status_of_a_field_after_the_lines(): void {
		$this->enable_extensible_abilities(
			static function (): void {
				self::register_status_field();
			}
		);
		$this->register_abilities_again( 'woocommerce/order-update' );
		$product = WC_Helper_Product::create_simple_product(
			true,
			array(
				'regular_price'  => 7,
				'price'          => 7,
				'manage_stock'   => true,
				'stock_quantity' => 10,
			)
		);
		$order   = wc_create_order();
		$seen    = array();
		$hook    = static function ( $order_id, $changed ) use ( &$seen ) {
			$seen[] = (float) $changed->get_total();
		};
		add_action( 'woocommerce_order_status_on-hold', $hook, 10, 2 );

		$result = $this->execute(
			array(
				'id'         => $order->get_id(),
				'line_items' => array(
					array(
						'product_id' => $product->get_id(),
						'quantity'   => 2,
					),
				),
				'extensions' => array( 'test-ext' => array( 'status' => OrderStatus::ON_HOLD ) ),
			)
		);

		$this->assertSame( OrderStatus::ON_HOLD, $result['order']['status'] );
		$this->assertSame( array( 14.0 ), $seen, 'The status hook runs once and sees the final total.' );
		$this->assertSame( 8, wc_get_product( $product->get_id() )->get_stock_quantity() );
	}

	/**
	 * @testdox Should reduce the stock of a line sent with the quantity it has, when its stock was not reduced yet.
	 *
	 * @dataProvider feature_states
	 * @param bool $enabled Whether the extensible abilities feature is on.
	 */
	public function test_same_quantity_reduces_stock_that_was_not_reduced( bool $enabled ): void {
		$this->set_feature( $enabled );
		$product = WC_Helper_Product::create_simple_product(
			true,
			array(
				'manage_stock'   => true,
				'stock_quantity' => 10,
			)
		);
		$order   = wc_create_order();
		$order->set_status( OrderStatus::ON_HOLD );
		$order->save();
		$item_id = $order->add_product( $product, 2 );
		$order->save();

		$this->execute(
			array(
				'id'         => $order->get_id(),
				'line_items' => array(
					array(
						'id'       => $item_id,
						'quantity' => 2,
					),
				),
			)
		);

		$this->assertSame( 8, wc_get_product( $product->get_id() )->get_stock_quantity() );
	}

	/**
	 * @testdox Should store what a woocommerce_new_order_item callback changes on a new line without saving it.
	 *
	 * @dataProvider feature_states
	 * @param bool $enabled Whether the extensible abilities feature is on.
	 */
	public function test_stores_the_unsaved_changes_of_a_new_line_callback( bool $enabled ): void {
		$this->set_feature( $enabled );
		$order   = wc_create_order();
		$product = WC_Helper_Product::create_simple_product();
		add_action(
			'woocommerce_new_order_item',
			static function ( $item_id, $item ) {
				if ( $item instanceof \WC_Order_Item_Product ) {
					$item->set_total( '3' );
					$item->add_meta_data( 'gift', 'yes' );
				}
			},
			10,
			2
		);

		$this->execute(
			array(
				'id'         => $order->get_id(),
				'line_items' => array( array( 'product_id' => $product->get_id() ) ),
			)
		);

		$saved = wc_get_order( $order->get_id() );
		$line  = array_values( $saved->get_items() )[0];
		$this->assertSame( '3', $line->get_total() );
		$this->assertSame( 'yes', $line->get_meta( 'gift' ) );
		$this->assertSame( '3.00', $saved->get_total() );
	}

	/**
	 * @testdox Should store each new line once when an extension saves the order while a line is added.
	 */
	public function test_stores_each_new_line_once_when_a_callback_saves_the_order(): void {
		$this->set_feature( true );
		$order    = wc_create_order();
		$products = array( WC_Helper_Product::create_simple_product(), WC_Helper_Product::create_simple_product() );
		add_action(
			'woocommerce_new_order_item',
			static function ( $item_id, $item ) {
				if ( $item instanceof \WC_Order_Item_Product ) {
					$item->get_order()->save();
				}
			},
			10,
			2
		);

		$this->execute(
			array(
				'id'         => $order->get_id(),
				'line_items' => array_map( static fn( $product ) => array( 'product_id' => $product->get_id() ), $products ),
			)
		);

		$this->assertSame(
			array( $products[0]->get_id(), $products[1]->get_id() ),
			array_values( array_map( static fn( $item ) => $item->get_product_id(), wc_get_order( $order->get_id() )->get_items() ) )
		);
	}

	/**
	 * @testdox Should refuse a coupon line that a field changes directly, and accept apply_coupon() and remove_coupon() after the save.
	 *
	 * @testWith [""]
	 *           ["tenoff"]
	 * @param string $applied Coupon that the order has before the call. The fields toggle it.
	 */
	public function test_changes_coupons_only_after_the_save( string $applied ): void {
		$this->enable_extensible_abilities(
			static function (): void {
				$field = array(
					'resource'     => 'order',
					'namespace'    => 'test-ext',
					'input_schema' => array( 'type' => 'boolean' ),
				);
				ExtensibleAbilities::register_field(
					$field + array(
						'field'          => 'toggle_line',
						'stage_callback' => static function ( \WC_Order $order ) {
							$lines = $order->get_items( 'coupon' );
							if ( ! empty( $lines ) ) {
								$order->remove_item( array_key_first( $lines ) );
								return;
							}
							$line = new \WC_Order_Item_Coupon();
							$line->set_code( 'tenoff' );
							$order->add_item( $line );
						},
					)
				);
				ExtensibleAbilities::register_field(
					$field + array(
						'field'               => 'toggle_coupon',
						'after_save_callback' => static function ( \WC_Order $order ) {
							if ( empty( $order->get_items( 'coupon' ) ) ) {
								$order->apply_coupon( 'tenoff' );
							} else {
								$order->remove_coupon( 'tenoff' );
							}
						},
					)
				);
			}
		);
		$this->register_abilities_again( 'woocommerce/order-update' );
		\WC_Helper_Coupon::create_coupon(
			'tenoff',
			'publish',
			array(
				'discount_type' => 'percent',
				'coupon_amount' => '10',
			)
		);
		$order = wc_create_order();
		$order->add_product( WC_Helper_Product::create_simple_product( true, array( 'regular_price' => '10' ) ), 1 );
		$order->calculate_totals();
		if ( '' !== $applied ) {
			$order->apply_coupon( $applied );
		}
		$state  = static fn() => array( (float) wc_get_order( $order->get_id() )->get_total(), ( new \WC_Coupon( 'tenoff' ) )->get_usage_count() );
		$toggle = static fn( string $field ) => array(
			'id'         => $order->get_id(),
			'extensions' => array( 'test-ext' => array( $field => true ) ),
		);
		$with   = array( 9.0, 1 );
		$out    = array( 10.0, 0 );

		$error = $this->execute_error( $toggle( 'toggle_line' ) );
		$this->assertSame( 'woocommerce_ability_coupon_line_changed', $error->get_error_code() );
		$this->assertSame( '' === $applied ? $out : $with, $state() );

		$this->execute( $toggle( 'toggle_coupon' ) );
		$this->assertSame( '' === $applied ? $with : $out, $state() );
	}

	/**
	 * @testdox Should change the note of an order that is not editable when a filter gives its lines other keys.
	 *
	 * @dataProvider feature_states
	 * @param bool $enabled Whether the extensible abilities feature is on.
	 */
	public function test_changes_the_note_when_a_filter_changes_the_keys_of_the_lines( bool $enabled ): void {
		$this->set_feature( $enabled );
		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::PROCESSING );
		$order->save();
		add_filter( 'woocommerce_order_get_items', 'array_values' );

		$this->execute(
			array(
				'id'            => $order->get_id(),
				'customer_note' => 'Ring the bell',
			)
		);

		$this->assertSame( 'Ring the bell', wc_get_order( $order->get_id() )->get_customer_note() );
	}

	/**
	 * @testdox Should keep the total of an order when a field sets a line to the price it has.
	 */
	public function test_keeps_the_total_when_a_field_sets_the_same_price(): void {
		$this->enable_extensible_abilities(
			static function (): void {
				ExtensibleAbilities::register_field(
					array(
						'resource'       => 'order',
						'namespace'      => 'test-ext',
						'field'          => 'price',
						'input_schema'   => array( 'type' => 'string' ),
						'stage_callback' => static function ( \WC_Order $order, string $price ) {
							foreach ( $order->get_items() as $item ) {
								$item->set_subtotal( $price );
								$item->set_total( $price );
							}
						},
					)
				);
			}
		);
		$this->register_abilities_again( 'woocommerce/order-update' );
		$order = wc_create_order();
		$order->add_product( WC_Helper_Product::create_simple_product( true, array( 'regular_price' => '10' ) ), 1 );
		$order->set_total( '99' );
		$order->save();
		$input = array(
			'id'         => $order->get_id(),
			'extensions' => array( 'test-ext' => array( 'price' => '10.00' ) ),
		);

		$this->execute( $input );
		$this->assertEquals( 99, wc_get_order( $order->get_id() )->get_total() );

		$input['extensions']['test-ext']['price'] = '10.01';
		$this->execute( $input );
		$this->assertEquals( 10.01, wc_get_order( $order->get_id() )->get_total() );
	}

	/**
	 * Register an order field that sets the status of the order.
	 */
	private static function register_status_field(): void {
		ExtensibleAbilities::register_field(
			array(
				'resource'       => 'order',
				'namespace'      => 'test-ext',
				'field'          => 'status',
				'input_schema'   => array( 'type' => 'string' ),
				'stage_callback' => static function ( \WC_Order $order, string $status ) {
					$order->set_status( $status );
				},
			)
		);
	}
}
