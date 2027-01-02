<?php
/**
 * Class WC_AJAX_Test file.
 *
 * @package WooCommerce\Tests\WC_AJAX.
 */

declare( strict_types = 1 );

use Automattic\WooCommerce\Admin\Features\Fulfillments\FulfillmentsController;
use Automattic\WooCommerce\Enums\OrderInternalStatus;
use Automattic\WooCommerce\Enums\OrderItemType;
use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Internal\CostOfGoodsSold\CogsAwareUnitTestSuiteTrait;
use Automattic\WooCommerce\Internal\CostOfGoodsSold\OrderItemCostInputs;
use Automattic\WooCommerce\Internal\Orders\CouponsController;
use Automattic\WooCommerce\Internal\Orders\TaxesController;
use Automattic\WooCommerce\Proxies\LegacyProxy;

/**
 * Class WC_AJAX_Test file.
 */
class WC_AJAX_Test extends \WP_Ajax_UnitTestCase {
	use CogsAwareUnitTestSuiteTrait;

	/**
	 * Refund units of a product in the order editor tests.
	 *
	 * @param WC_Order $order   Original sale.
	 * @param int      $item_id Sale item ID.
	 * @param int      $qty     Units to refund.
	 */
	private function refund_units( WC_Order $order, int $item_id, int $qty = 1 ): WC_Order_Refund {
		$refund = wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => 10,
				'line_items' => array(
					$item_id => array(
						'qty'          => $qty,
						'refund_total' => 10,
					),
				),
			)
		);
		$this->assertInstanceOf( WC_Order_Refund::class, $refund );
		return $refund;
	}

	/**
	 * @testdox A completed order keeps the correct cost on Update after adding a product or deleting an item refund.
	 *
	 * @testWith ["add", 50]
	 *           ["add_adjusted", 55]
	 *           ["add_explicit", 66]
	 *           ["add_nested", 60]
	 *           ["add_nested_pass", 60]
	 *           ["add_nested_string", 60]
	 *           ["add_nested_item", 60]
	 *           ["add_price_in_filter", 60]
	 *           ["add_explicit_refund", 63]
	 *           ["add_serialized", 50]
	 *           ["add_with_coupon", 50]
	 *           ["add_changes_status", 60]
	 *           ["add_totals_status", 60]
	 *           ["add_coupon_status", 60]
	 *           ["add_with_edits", 50]
	 *           ["add_bundle", 60]
	 *           ["add_service", 53]
	 *           ["add_recorded", 53]
	 *           ["add_partial_batch", 40]
	 *           ["add_partial_coupon", 40]
	 *           ["add_hook_error", 40]
	 *           ["add_store_error", 40]
	 *           ["add_coupon_error", 40]
	 *           ["delete_hook_error", 40]
	 *           ["delete_store_error", 40]
	 *           ["delete_vetoed", 32]
	 *           ["delete_post_vetoed", 32]
	 *           ["delete_post_error", 40]
	 *           ["delete_replacement", 52]
	 *           ["delete_refund", 40]
	 *           ["delete_explicit", 60]
	 *           ["delete_on_update", 40]
	 *           ["delete_amount_only", 40]
	 *           ["delete_amount_callback", 60]
	 *           ["delete_amount_on_update", 40]
	 *           ["delete_one_refund", 40]
	 *
	 * @param string $action   Order editor action.
	 * @param float  $expected Expected order cost.
	 */
	public function test_completed_order_cost_after_item_edit( string $action, float $expected ): void {
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = new WC_Order();
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();
		$item_id = $order->add_product( $product, 5 );
		$order->calculate_totals();

		if ( 0 === strpos( $action, 'add' ) ) {
			if ( in_array( $action, array( 'add_with_coupon', 'add_changes_status', 'add_totals_status', 'add_coupon_status', 'add_coupon_error' ), true ) ) {
				WC_Helper_Coupon::create_coupon( 'discount', array( 'coupon_amount' => '10' ) );
				$order->apply_coupon( 'discount' );
			} elseif ( 'add_partial_coupon' === $action ) {
				WC_Helper_Coupon::create_coupon(
					'discount',
					array(
						'discount_type' => 'percent',
						'coupon_amount' => '10',
					)
				);
				$order->apply_coupon( 'discount' );
			} elseif ( 'add_explicit_refund' === $action ) {
				$this->refund_units( $order, $item_id );
				add_filter(
					'woocommerce_calculated_order_item_cogs_value',
					static function ( $cost, $item ) {
						return $item->get_quantity() < 0 ? -3 : $cost;
					},
					10,
					2
				);
			}
			$product->set_cogs_value( 10 );
			$product->save();
			add_filter( 'wc_order_is_editable', '__return_true' );
			$_POST['security'] = wp_create_nonce( 'order-item' );
			$_POST['order_id'] = $order->get_id();
			$_POST['data']     = array(
				array(
					'id'  => $product->get_id(),
					'qty' => 1,
				),
			);
			if ( in_array( $action, array( 'add_nested', 'add_nested_pass', 'add_nested_string', 'add_nested_item' ), true ) ) {
				add_filter(
					'add_nested_item' === $action ? 'woocommerce_calculated_order_item_cogs_value' : 'woocommerce_calculated_order_cogs_value',
					static function ( $value, $current ) use ( $action ) {
						static $called = false;
						if ( $called ) {
							return $value;
						}
						$called = true;
						if ( $current instanceof WC_Order_Item ) {
							$current->get_order()->calculate_cogs_total_value();
							return $value;
						}
						$result = $current->calculate_cogs_total_value();
						return 'add_nested_string' === $action ? wc_format_decimal( $value ) : ( 'add_nested_pass' === $action ? $value : $result );
					},
					10,
					2
				);
			}
			if ( 'add_price_in_filter' === $action ) {
				add_filter(
					'woocommerce_calculated_order_cogs_value',
					static function ( $value, $current ) use ( $item_id ) {
						$current->get_items()[ $item_id ]->calculate_cogs_value();
						return $value;
					},
					10,
					2
				);
			}
			if ( 'add_adjusted' === $action ) {
				$empty_tax = new WC_Order_Item_Tax();
				$empty_tax->set_rate_id( WC_Tax::_insert_tax_rate( array( 'tax_rate' => '5.0000' ) ) );
				$order->add_item( $empty_tax );
				$order->save();
				$rate         = WC_Tax::_insert_tax_rate( array( 'tax_rate' => '10.0000' ) );
				$historic_tax = new WC_Order_Item_Tax();
				$historic_tax->set_rate_id( $rate );
				$historic_tax->set_rate_percent( 7 );
				$historic_tax->set_label( 'Original rate' );
				$order->add_item( $historic_tax );
				$order->save();
				add_action(
					'woocommerce_ajax_add_order_item_meta',
					static function ( $id, $item ) use ( $rate ) {
						$item->set_taxes(
							array(
								'total'    => array( $rate => '1' ),
								'subtotal' => array( $rate => '1' ),
							)
						);
						$item->save();
					},
					10,
					2
				);
			}
			if ( 'add_explicit' === $action || 'add_explicit_refund' === $action ) {
				add_action(
					'woocommerce_ajax_order_items_added',
					static function ( $items, $current ) {
						$current->calculate_totals( false );
					},
					10,
					2
				);
			}
			if ( in_array( $action, array( 'add_adjusted', 'add_explicit', 'add_explicit_refund', 'add_partial_batch', 'add_partial_coupon' ), true ) ) {
				add_filter(
					'woocommerce_calculated_order_cogs_value',
					static function ( $value, $current ) {
						return $value + 0.1 * $current->get_total();
					},
					10,
					2
				);
			} elseif ( 'add_serialized' === $action ) {
				$meta_id = wc_add_order_item_meta( $item_id, 'Acme\\Pickup', 'A\\B' );
				// phpcs:disable WordPress.DB.SlowDBQuery -- Serialized order editor fields.
				$_POST['items'] = http_build_query(
					array(
						'order_item_id' => array( $item_id ),
						'meta_key'      => array( $item_id => array( $meta_id => 'Acme\\Pickup' ) ),
						'meta_value'    => array( $item_id => array( $meta_id => 'A\\B' ) ),
					)
				);
				// phpcs:enable WordPress.DB.SlowDBQuery
			} elseif ( 'add_with_coupon' === $action ) {
				add_filter( 'woocommerce_calculated_order_item_cogs_value', 'floatval' );
			} elseif ( 'add_coupon_status' === $action ) {
				add_filter(
					'woocommerce_order_recalculate_coupons_coupon_object',
					static function ( $coupon, $code, $item, $current ) {
						$current->set_status( OrderStatus::PROCESSING );
						return $coupon;
					},
					10,
					4
				);
			} elseif ( 'add_changes_status' === $action || 'add_totals_status' === $action ) {
				add_action(
					'add_totals_status' === $action ? 'woocommerce_order_before_calculate_totals' : 'woocommerce_ajax_order_items_added',
					static function ( $items, $current_order ) {
						$current_order->update_status( OrderStatus::PROCESSING );
					},
					10,
					2
				);
			} elseif ( 'add_with_edits' === $action ) {
				$_POST['items'] = http_build_query( array( 'order_item_id' => array( $item_id ) ) );
			} elseif ( 'add_service' === $action || 'add_recorded' === $action ) {
				add_action(
					'woocommerce_ajax_order_items_added',
					static function ( $items, $current_order ) use ( $action, $product ) {
						$service = new WC_Order_Item_Product();
						if ( 'add_recorded' === $action ) {
							$service->set_product( $product );
						}
						$service->set_name( 'Service' );
						$service->set_cogs_value( 3 );
						$current_order->add_item( $service );
						$current_order->save();
					},
					10,
					2
				);
				add_filter(
					'woocommerce_calculated_order_item_cogs_value',
					static function ( $value, $item ) {
						return 'Service' === $item->get_name() ? null : $value;
					},
					10,
					2
				);
			} elseif ( 'add_bundle' === $action ) {
				add_action(
					'woocommerce_ajax_add_order_item_meta',
					static function ( $placeholder_id, $item, $current_order ) use ( $product ) {
						$current_order->add_product( $product, 2 );
						$current_order->remove_item( $placeholder_id );
						$current_order->save();
					},
					10,
					3
				);
			} elseif ( 'add_coupon_error' === $action ) {
				add_filter(
					'woocommerce_order_recalculate_coupons_coupon_object',
					static function ( $coupon, $code ) {
						if ( 'discount' === $code ) {
							throw new Exception( 'Cannot reapply coupon.' );
						}
						return $coupon;
					},
					10,
					2
				);
			} elseif ( 'add_store_error' === $action ) {
				add_filter(
					'woocommerce_save_order_item_cogs_value',
					static function ( $value ) {
						static $first = true;
						if ( $first ) {
							$first = false;
							throw new Exception( 'Interrupted while saving the new product.' );
						}
						return $value;
					}
				);
			} elseif ( 'add_hook_error' === $action ) {
				add_filter(
					'woocommerce_ajax_order_item',
					static function ( $item ) use ( $product ) {
						if ( $item->get_product_id() === $product->get_id() ) {
							throw new TypeError( 'Failed to configure the saved product.' );
						}
						return $item;
					}
				);
			}
			if ( 'add_partial_batch' === $action || 'add_partial_coupon' === $action ) {
				$_POST['data'][] = array(
					'id'  => PHP_INT_MAX,
					'qty' => 1,
				);
			}
			$this->do_ajax( 'woocommerce_add_order_item' );
			if ( 'add_adjusted' === $action ) {
				$taxes = ( new WC_Order( $order->get_id() ) )->get_taxes();
				$this->assertArrayHasKey( $empty_tax->get_id(), $taxes );
				$this->assertEquals( 0, $taxes[ $historic_tax->get_id() ]->get_tax_total() );
				$this->assertEquals( 7, $taxes[ $historic_tax->get_id() ]->get_rate_percent() );
				$this->assertSame( 'Original rate', $taxes[ $historic_tax->get_id() ]->get_label() );
			} elseif ( 'add_partial_coupon' === $action ) {
				$this->assertEquals( 45, ( new WC_Order( $order->get_id() ) )->get_total() );
			}
		} else {
			if ( 0 === strpos( $action, 'delete_amount_' ) ) {
				if ( 'delete_amount_only' === $action ) {
					$order->add_item( new WC_Order_Item_Shipping() );
					$order->save();
				}
				$calls = 0;
				add_filter(
					'woocommerce_calculated_order_cogs_value',
					static function ( $value, $current ) use ( &$calls ) {
						++$calls;
						return $current instanceof WC_Order ? $value - 0.8 * $current->get_total_refunded() : $value;
					},
					10,
					2
				);
				$refund = wc_create_refund(
					array(
						'order_id' => $order->get_id(),
						'amount'   => 10,
					)
				);
			} else {
				$refund = $this->refund_units( $order, $item_id );
			}
			if ( 'delete_one_refund' === $action ) {
				$product->set_cogs_value( 10 );
				$product->save();
				$refund = $this->refund_units( $order, $item_id );
			}
			$this->assertSame( 'delete_one_refund' === $action ? 30.0 : 32.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
			$product->set_cogs_value( 12 );
			$product->save();
			if ( in_array( $action, array( 'delete_post_vetoed', 'delete_post_error' ), true ) && Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
				$this->markTestSkipped( 'Only the posts data store delegates refund deletion to WordPress.' );
			}
			$error_hooks = array(
				'delete_hook_error'  => 'woocommerce_refund_deleted',
				'delete_store_error' => 'woocommerce_delete_order_refund',
				'delete_post_error'  => 'deleted_post',
			);
			if ( 'delete_vetoed' === $action || 'delete_post_vetoed' === $action ) {
				add_filter( 'delete_vetoed' === $action ? 'woocommerce_pre_delete_order_refund' : 'pre_delete_post', '__return_false' );
				add_filter( 'woocommerce_calculated_order_cogs_value', '__return_zero' );
			} elseif ( isset( $error_hooks[ $action ] ) ) {
				add_action(
					$error_hooks[ $action ],
					static function () {
						throw new Exception( 'Refund callback failed.' );
					}
				);
			} elseif ( 'delete_explicit' === $action ) {
				$recalculate = static function ( $parent_order ) use ( &$recalculate ) {
					remove_action( 'woocommerce_before_order_object_save', $recalculate );
					$parent_order->calculate_totals( false );
				};
				add_action( 'woocommerce_before_order_object_save', $recalculate );
			} elseif ( 'delete_replacement' === $action ) {
				$this->assertEquals( 10, $order->get_total_refunded() );
				add_filter(
					'woocommerce_calculated_order_item_cogs_value',
					static function ( $cost, $line ) {
						return $cost + $line->get_order()->get_total_refunded();
					},
					10,
					2
				);
				add_action(
					'woocommerce_refund_deleted',
					static function ( $refund_id, $order_id ) use ( $product ) {
						( new WC_Order( $order_id ) )->add_product( $product, 1 );
					},
					10,
					2
				);
			}
			if ( 0 === strpos( $action, 'delete_amount_' ) ) {
				$this->assertEquals( 10, $order->get_total_refunded() );
				$calls = 0;
			}
			if ( 'delete_amount_callback' === $action ) {
				add_action(
					'woocommerce_refund_deleted',
					static function ( $refund_id, $order_id ) {
						$current = wc_get_order( $order_id );
						$current->calculate_cogs_total_value();
						$current->save();
					},
					10,
					2
				);
			}
			if ( 'delete_on_update' === $action || 'delete_amount_on_update' === $action ) {
				add_action(
					'woocommerce_before_save_order_items',
					static function () use ( $refund ) {
						$refund->delete( true );
					}
				);
				wc_save_order_items( $order->get_id(), array( 'order_status' => OrderInternalStatus::COMPLETED ) );
			} else {
				$_POST['security']  = wp_create_nonce( 'order-item' );
				$_POST['refund_id'] = $refund->get_id();
				$response           = $this->do_ajax( 'woocommerce_delete_refund' );
				if ( 'delete_amount_only' === $action ) {
					$this->assertSame( 1, $calls );
				}
				if ( isset( $error_hooks[ $action ] ) ) {
					$this->assertFalse( $response['success'] ?? null );
				}
			}
		}

		$order = new WC_Order( $order->get_id() );
		$this->assertSame( $expected, $order->get_cogs_total_value() );
		$repriced = in_array( $action, array( 'delete_one_refund', 'add_changes_status', 'add_totals_status', 'add_coupon_status', 'add_nested', 'add_nested_pass', 'add_nested_string', 'add_nested_item', 'add_price_in_filter', 'add_explicit', 'add_explicit_refund' ), true );
		$this->assertSame( in_array( $action, array( 'delete_explicit', 'delete_amount_callback' ), true ) ? 60.0 : ( $repriced ? 50.0 : 40.0 ), ( new WC_Order_Item_Product( $item_id ) )->get_cogs_value() );
		if ( 'add' === $action ) {
			$_POST['items'] = http_build_query( array( 'order_item_id' => array_keys( $order->get_items() ) ) );
			$this->do_ajax( 'woocommerce_save_order_items' );
			$this->assertSame( $expected, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
		}
		wc_save_order_items(
			$order->get_id(),
			array(
				'order_status'  => OrderInternalStatus::COMPLETED,
				'order_item_id' => array_keys( $order->get_items() ),
			)
		);
		$this->assertSame( $expected, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox A sale-only handling cost does not increase the cost of a remaining refund.
	 */
	public function test_refund_cost_excludes_sale_handling_cost(): void {
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		add_filter(
			'woocommerce_calculated_order_item_cogs_value',
			static function ( $value, $item ) {
				return $item->get_quantity() > 0 ? $value + 1 : $value;
			},
			10,
			2
		);
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = new WC_Order();
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();
		$item_id = $order->add_product( $product, 6 );
		$order->calculate_totals();
		$this->refund_units( $order, $item_id );
		$this->refund_units( $order, $item_id );
		$refund             = $this->refund_units( $order, $item_id );
		$_POST['security']  = wp_create_nonce( 'order-item' );
		$_POST['refund_id'] = $refund->get_id();
		$this->do_ajax( 'woocommerce_delete_refund' );
		$this->assertSame( 33.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox The editor stops adding products when a pending edit fails to calculate or save costs.
	 *
	 * @testWith ["save"]
	 *           ["added"]
	 *           ["changed"]
	 *
	 * @param string $failure Fail the save or the calculation of an added or changed line.
	 */
	public function test_pending_edit_save_failure_stops_add( string $failure ): void {
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$item_id = $order->add_product( $product, 5 );
		$order->calculate_totals();

		if ( 'save' === $failure ) {
			add_action(
				'woocommerce_before_order_object_save',
				static function ( $current ) {
					if ( 24.0 === $current->get_cogs_total_value() ) {
						throw new Exception( 'Cannot save totals.' );
					}
				}
			);
		} else {
			add_action(
				'woocommerce_before_save_order_items',
				static function ( $id ) use ( $product, $failure, $item_id ) {
					if ( 'added' === $failure ) {
						( new WC_Order( $id ) )->add_product( $product, 1 );
					} else {
						$item = new WC_Order_Item_Product( $item_id );
						$item->set_quantity( 3 );
						$item->save();
					}
				}
			);
			add_filter( 'woocommerce_calculated_order_item_cogs_value', '__return_null' );
		}
		$_POST['security'] = wp_create_nonce( 'order-item' );
		$_POST['order_id'] = $order->get_id();
		$_POST['items']    = http_build_query(
			array(
				'order_item_id'  => array( $item_id ),
				'order_item_qty' => array( $item_id => 'added' === $failure ? '5' : '3' ),
			)
		);
		$_POST['data']     = array(
			array(
				'id'  => $product->get_id(),
				'qty' => 1,
			),
		);
		$response          = $this->do_ajax( 'woocommerce_add_order_item' );
		$this->assertFalse( $response['success'] );
		$this->assertCount( 'added' === $failure ? 2 : 1, ( new WC_Order( $order->get_id() ) )->get_items() );
		if ( 'changed' === $failure ) {
			$this->assertEquals( 3, ( new WC_Order_Item_Product( $item_id ) )->get_quantity() );
			$this->assertStringContainsString( 'costs', $response['data']['error'] );
		}
	}

	/**
	 * @testdox An unrelated sale edit keeps the deduction of an unchanged refund.
	 *
	 * @testWith [true]
	 *           [false]
	 *           [true, true]
	 *
	 * @param bool $legacy  Whether the custom refund predates the parent record.
	 * @param bool $display Whether the order cost has a display conversion.
	 */
	public function test_unrelated_edit_preserves_refund( bool $legacy, bool $display = false ): void {
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$other   = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 10 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$first   = $order->add_product( $product, 5 );
		$second  = $order->add_product( $other, 1 );
		$order->calculate_totals();
		$half_cost = static function ( $cost, $item ) {
			return $item->get_quantity() < 0 ? $cost / 2 : $cost;
		};
		add_filter( 'woocommerce_calculated_order_item_cogs_value', $half_cost, 10, 2 );
		$this->refund_units( $order, $first );
		remove_filter( 'woocommerce_calculated_order_item_cogs_value', $half_cost );
		$order = new WC_Order( $order->get_id() );
		$this->assertSame( 46.0, $order->get_cogs_total_value() );
		if ( $legacy ) {
			$order->delete_meta_data( OrderItemCostInputs::REFUND_COSTS_META_KEY );
			$order->save();
			if ( $display ) {
				$this->_setRole( 'administrator' );
				$convert = static fn( $value ) => 2 * $value;
				add_filter( 'woocommerce_order_get_cogs_total_value', $convert );
				add_filter( 'woocommerce_save_order_cogs_value', static fn( $value ) => $value / 2 );
				$addition = array(
					'id'  => $other->get_id(),
					'qty' => 1,
				);
				$this->add_items_to_order( $order->get_id(), array( $addition ) );
				remove_filter( 'woocommerce_order_get_cogs_total_value', $convert );
				$this->assertSame( 56.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
				return;
			}
			$inputs = OrderItemCostInputs::capture_order( $order );
			$order->get_items()[ $second ]->set_cogs_value( 12 );
			$this->assertTrue( $order->calculate_totals_for_editor( $inputs ) );
		} else {
			add_filter(
				'woocommerce_calculated_order_item_cogs_value',
				static function ( $cost, $item ) {
					return $item->get_quantity() < 0 ? null : $cost;
				},
				10,
				2
			);
			$inputs = OrderItemCostInputs::capture_order( $order );
			$order->get_items()[ $second ]->set_quantity( 2 );
			$this->assertTrue( $order->calculate_totals_for_editor( $inputs, false ) );
		}
		$this->assertSame( $legacy ? 48.0 : 56.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox A custom refund remains fixed when a sale-only reprice briefly matches its deduction.
	 */
	public function test_sale_only_repricing_keeps_custom_refund(): void {
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$item_id = $order->add_product( $product, 5 );
		$order->calculate_totals();
		add_filter(
			'woocommerce_calculated_order_item_cogs_value',
			static function ( $cost, $item ) {
				return $item->get_quantity() < 0 ? -10 : $cost;
			},
			10,
			2
		);
		$this->refund_units( $order, $item_id );
		$this->assertSame( 30.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
		foreach ( array( 50, 60 ) as $cost ) {
			$current = new WC_Order( $order->get_id() );
			$inputs  = OrderItemCostInputs::capture_order( $current );
			$current->get_items()[ $item_id ]->set_cogs_value( $cost );
			$this->assertTrue( $current->calculate_totals_for_editor( $inputs ) );
			$this->assertSame( $cost - 10.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
		}
	}

	/**
	 * An unsuccessful edit must not replace the refund deduction behind the recorded cost.
	 */
	public function test_late_failure_keeps_refund_deduction(): void {
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$item_id = $order->add_product( $product, 5 );
		$order->calculate_totals();
		$deduction = 4;
		add_filter(
			'woocommerce_calculated_order_item_cogs_value',
			static function ( $cost, $item ) use ( &$deduction ) {
				return $item->get_quantity() < 0 ? -$deduction : $cost;
			},
			10,
			2
		);
		$this->refund_units( $order, $item_id );
		$order  = new WC_Order( $order->get_id() );
		$before = $order->get_meta( OrderItemCostInputs::REFUND_COSTS_META_KEY );
		$this->assertSame( 36.0, $order->get_cogs_total_value() );
		$this->assertNotEmpty( $before );

		$deduction = 6;
		add_action(
			'woocommerce_order_after_calculate_totals',
			static function ( $taxes, $current ) use ( $product ) {
				$line = new WC_Order_Item_Product();
				$line->set_product( $product );
				$current->add_item( $line );
				add_filter( 'woocommerce_calculated_order_cogs_value', '__return_null' );
			},
			10,
			2
		);
		$this->assertFalse( $order->calculate_totals_for_editor( null, false ) );
		$saved = new WC_Order( $order->get_id() );
		$this->assertSame( 36.0, $saved->get_cogs_total_value() );
		$this->assertSame( $before, $saved->get_meta( OrderItemCostInputs::REFUND_COSTS_META_KEY ) );
	}

	/**
	 * @testdox A pending quantity edit keeps the recalculated refund deduction across separate additions.
	 */
	public function test_completed_order_pending_edit_with_refund(): void {
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$item_id = $order->add_product( $product, 5 );
		$order->calculate_totals();
		$half_cost = static function ( $cost, $item ) {
			return $item->get_quantity() < 0 ? $cost / 2 : $cost;
		};
		add_filter( 'woocommerce_calculated_order_item_cogs_value', $half_cost, 10, 2 );
		$this->refund_units( $order, $item_id );
		$this->assertSame( 36.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
		$product->set_cogs_value( 10 );
		$product->save();
		$_POST['security'] = wp_create_nonce( 'order-item' );
		$_POST['order_id'] = $order->get_id();
		$_POST['items']    = http_build_query(
			array(
				'order_item_id'  => array( $item_id ),
				'order_item_qty' => array( $item_id => '4' ),
			)
		);
		$additions         = array(
			array(
				'id'  => $product->get_id(),
				'qty' => 1,
			),
		);
		$_POST['data']     = $additions;
		$response          = $this->do_ajax( 'woocommerce_add_order_item' );
		$this->assertTrue( $response['success'] );
		$this->assertSame( 45.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
		$refunds = ( new WC_Order( $order->get_id() ) )->get_refunds();
		$lines   = reset( $refunds )->get_items();
		$this->assertSame( 4.0, abs( reset( $lines )->get_cogs_value( 'edit' ) ) );
		remove_filter( 'woocommerce_calculated_order_item_cogs_value', $half_cost );
		unset( $_POST['items'] );
		$this->add_items_to_order( $order->get_id(), $additions );
		$this->assertSame( 55.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );

		$product->set_cogs_value( 12 );
		$product->save();
		add_filter( 'woocommerce_calculated_order_cogs_value', 'floatval' );
		$this->add_items_to_order( $order->get_id(), $additions );
		$updated = new WC_Order( $order->get_id() );
		$this->assertSame( 67.0, $updated->get_cogs_total_value() );

		// Explicitly returning to standard costs must retire the custom deduction.
		$updated->calculate_totals();
		$this->assertSame( 72.0, $updated->get_cogs_total_value() );
		$this->assertFalse( $updated->meta_exists( OrderItemCostInputs::REFUND_COSTS_META_KEY ) );
		$this->add_items_to_order( $order->get_id(), $additions );
		$this->assertSame( 84.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox An added product uses the latest deduction even when an extension changes the order.
	 *
	 * @testWith ["deleted", 46]
	 *           ["json", 46]
	 *           ["hook", 55]
	 *           ["partial", 46]
	 *           ["legacy", 50]
	 *           ["failed_refund", 55]
	 *           ["failed_standard", 50]
	 *           ["failed_filtered", 50]
	 *           ["failed_legacy", 46]
	 *           ["offset", 36]
	 *           ["replacement", 45]
	 *
	 * @param string $scenario Change before the editor finishes adding a product.
	 * @param float  $expected Expected cost after adding the product.
	 */
	public function test_completed_order_latest_deduction( string $scenario, float $expected ): void {
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$other   = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 10 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$item_id = $order->add_product( $product, 5 );
		$order->calculate_totals();
		$half_cost = static function ( $cost, $item ) {
			return $item->get_quantity() < 0 ? $cost / 2 : $cost;
		};
		if ( ! in_array( $scenario, array( 'failed_standard', 'failed_filtered' ), true ) ) {
			add_filter( 'woocommerce_calculated_order_item_cogs_value', $half_cost, 10, 2 );
		}
		$refund = $this->refund_units( $order, $item_id );
		$product->set_cogs_value( 'offset' === $scenario ? 6.5 : 10 );
		$product->save();
		$order = new WC_Order( $order->get_id() );
		if ( 'replacement' === $scenario ) {
			$lines = $refund->get_items();
			$line  = reset( $lines );
			$line->set_product( $other );
			$line->calculate_cogs_value();
			$line->save();
		} elseif ( 'deleted' === $scenario ) {
			$product->delete( true );
		} elseif ( 'json' === $scenario ) {
			$key = OrderItemCostInputs::REFUND_COSTS_META_KEY;
			$order->update_meta_data( $key, json_decode( wp_json_encode( $order->get_meta( $key ) ), true ) );
			$order->save();
		} elseif ( 0 === strpos( $scenario, 'failed_' ) ) {
			if ( 'failed_legacy' === $scenario ) {
				$order->delete_meta_data( OrderItemCostInputs::REFUND_COSTS_META_KEY );
				$order->save();
			} else {
				$order->calculate_totals( false );
				$this->assertSame( $expected - 10, $order->get_cogs_total_value() );
			}
			if ( 'failed_filtered' === $scenario ) {
				add_filter( 'woocommerce_calculated_order_cogs_value', 'floatval' );
			}
			add_filter(
				'woocommerce_calculated_order_item_cogs_value',
				static function ( $cost, $item ) {
					if ( $item->get_quantity() < 0 ) {
						throw new Exception( 'Cannot cost this refund.' );
					}
					return $cost;
				},
				20,
				2
			);
			$order = new WC_Order( $order->get_id() );
			$this->assertFalse( $order->calculate_totals_for_editor( null, false ) );
			$updated = new WC_Order( $order->get_id() );
			$this->assertSame( $expected - 10, $updated->get_cogs_total_value() );
			if ( 'failed_legacy' === $scenario ) {
				$this->assertFalse( $updated->meta_exists( OrderItemCostInputs::REFUND_COSTS_META_KEY ) );
			}
		} elseif ( in_array( $scenario, array( 'hook', 'legacy', 'offset' ), true ) ) {
			if ( 'hook' !== $scenario ) {
				$order->delete_meta_data( OrderItemCostInputs::REFUND_COSTS_META_KEY );
				$order->save();
				remove_filter( 'woocommerce_calculated_order_item_cogs_value', $half_cost );
			}
			add_action(
				'woocommerce_ajax_order_items_added',
				static function ( $items, $current ) {
					$current->calculate_totals( false );
				},
				10,
				2
			);
		} else {
			$failed = $order->add_product( $other, 1 );
			add_filter(
				'woocommerce_calculated_order_item_cogs_value',
				static function ( $cost, $item ) use ( $failed ) {
					if ( $failed === $item->get_id() ) {
						throw new Exception( 'Cannot cost this item.' );
					}
					return $cost;
				},
				10,
				2
			);
			$this->assertFalse( $order->calculate_totals_for_editor( null, false ) );
			$this->assertSame( 36.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
		}
		$this->add_items_to_order(
			$order->get_id(),
			array(
				array(
					'id'  => $other->get_id(),
					'qty' => 1,
				),
			)
		);
		$this->assertSame( $expected, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox A product without its own cost still affects order-level cost adjustments.
	 */
	public function test_completed_order_add_product_without_cost_support(): void {
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		$uncosted = new class() extends WC_Order_Item_Product {
			/**
			 * This product does not contribute an item cost.
			 */
			public function has_cogs(): bool {
				return false;
			}
		};
		add_filter(
			'woocommerce_get_order_item_classname',
			static function ( $classname ) use ( $uncosted ) {
				return WC_Order_Item_Product::class === $classname ? get_class( $uncosted ) : $classname;
			}
		);
		add_filter(
			'woocommerce_calculated_order_cogs_value',
			static function ( $value, $current ) {
				return $value + count( $current->get_items() );
			},
			10,
			2
		);
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$product = WC_Helper_Product::create_simple_product();
		$this->add_items_to_order(
			$order->get_id(),
			array(
				array(
					'id'  => $product->get_id(),
					'qty' => 1,
				),
			)
		);
		$updated = new WC_Order( $order->get_id() );
		$this->assertEquals( 0, $updated->get_total() );
		$this->assertSame( 1.0, $updated->get_cogs_total_value() );
	}

	/**
	 * @testdox An extension can supply a saved cost without using the core cost metadata.
	 *
	 * @testWith [false]
	 *           [true]
	 *
	 * @param bool $load Whether a load filter remains registered for older rows.
	 */
	public function test_external_line_cost_storage( bool $load ): void {
		$this->_setRole( 'administrator' );
		if ( $load ) {
			add_filter( 'woocommerce_load_order_item_cogs_value', 'floatval' );
		}
		$this->enable_cogs_feature();
		$costs = array();
		add_filter(
			'woocommerce_save_order_item_cogs_value',
			static function ( $cost, $item ) use ( &$costs ) {
				$costs[ $item->get_id() ] = $cost;
				return null;
			},
			10,
			2
		);
		add_filter(
			'woocommerce_order_item_get_cogs_value',
			static function ( $cost, $item ) use ( &$costs ) {
				return isset( $item->get_changes()['cogs_value'] ) ? $cost : ( $costs[ $item->get_id() ] ?? $cost );
			},
			10,
			2
		);
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$item_id = $order->add_product( $product, 5 );
		$order->calculate_totals();
		$refund = $this->refund_units( $order, $item_id );
		$this->assertSame( 32.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
		$product->set_cogs_value( 10 );
		$product->save();
		$addition = array(
			'id'  => $product->get_id(),
			'qty' => 1,
		);
		$this->add_items_to_order( $order->get_id(), array( $addition ) );
		$this->assertSame( 42.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
		$_POST['security']  = wp_create_nonce( 'order-item' );
		$_POST['refund_id'] = $refund->get_id();
		$this->do_ajax( 'woocommerce_delete_refund' );
		$this->assertSame( 50.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox An editor calculation counts converted carrier costs in order units even if no product uses the conversion.
	 *
	 * @testWith ["delete", 16]
	 *           ["add", 26]
	 *           ["coupon", 26]
	 *           ["reprice", 26]
	 *           ["reprice_method", 26]
	 *           ["coupon_reprice", 26]
	 *
	 * @param string $edit     Editor action.
	 * @param float  $expected Expected saved order cost.
	 */
	public function test_editor_converted_shipping_cost( string $edit, float $expected ): void {
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		$shipping = new class() extends WC_Order_Item_Shipping {
			/**
			 * The carrier has its own cost.
			 */
			public function has_cogs(): bool {
				return true;
			}

			/**
			 * Return the current carrier cost.
			 */
			protected function calculate_cogs_value_core(): ?float {
				return 8;
			}
		};
		add_filter( 'woocommerce_get_order_item_classname', static fn( $classname ) => WC_Order_Item_Shipping::class === $classname ? get_class( $shipping ) : $classname );
		add_filter( 'woocommerce_order_item_get_cogs_value', static fn( $cost, $line ) => $line instanceof WC_Order_Item_Shipping ? 2 * $cost : $cost, 10, 2 );
		add_filter( 'woocommerce_save_order_item_cogs_value', static fn( $cost, $line ) => $line instanceof WC_Order_Item_Shipping ? $cost / 2 : $cost, 10, 2 );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 0 ) );
		$item_id = $order->add_product( $product, 2 );
		$order->add_item( $shipping );
		$order->calculate_totals();
		$this->assertSame( 16.0, $order->get_cogs_total_value() );
		if ( 'delete' === $edit ) {
			$refund             = $this->refund_units( $order, $item_id );
			$_POST['security']  = wp_create_nonce( 'order-item' );
			$_POST['refund_id'] = $refund->get_id();
			$this->do_ajax( 'woocommerce_delete_refund' );
		} else {
			$coupon = 0 === strpos( $edit, 'coupon' );
			if ( $coupon ) {
				WC_Helper_Coupon::create_coupon( 'discount', array( 'coupon_amount' => '1' ) );
				$this->assertTrue( $order->apply_coupon( 'discount' ) );
			}
			if ( false !== strpos( $edit, 'reprice' ) ) {
				$product->set_cogs_value( 10 );
				$product->save();
				$shipping->set_cogs_value( 0 );
				$shipping->save();
				$order->set_cogs_total_value( 0 );
				$order->save();
				add_action(
					$coupon ? 'woocommerce_order_before_calculate_totals' : 'woocommerce_ajax_order_items_added',
					static function ( $unused, $current ) use ( $shipping, $edit ) {
						$line = $current->get_shipping_methods()[ $shipping->get_id() ];
						if ( 'reprice_method' === $edit ) {
							$line->set_method_id( 'local_pickup' );
						}
						$line->calculate_cogs_value();
						$line->save();
					},
					10,
					2
				);
			}
			$addition = array(
				'id'  => WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 10 ) )->get_id(),
				'qty' => 1,
			);
			$this->add_items_to_order( $order->get_id(), array( $addition ) );
		}
		$this->assertSame( $expected, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox A failed refund read cannot make a callback calculation look complete on retry.
	 *
	 * @testWith [false]
	 *           [true]
	 *           [false, true]
	 *           [false, true, false]
	 *           [true, true, false]
	 *
	 * @param bool $custom Whether the remaining refund has a custom deduction.
	 * @param bool $query  Whether the refund query fails instead of a line read.
	 * @param bool $cached Whether the remaining refund IDs were loaded before the query.
	 */
	public function test_refund_callback_missing_line( bool $custom, bool $query = false, bool $cached = true ): void {
		if ( $query && ! Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$this->markTestSkipped( 'Only HPOS uses the orders table query filter.' );
		}
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$item_id = $order->add_product( $product, 5 );
		$order->calculate_totals();
		$first   = $this->refund_units( $order, $item_id );
		$partial = $custom && $query ? array( $this->refund_units( $order, $item_id )->get_id() ) : array();
		$half    = static fn( $cost, $item ) => $item->get_quantity() < 0 && ! in_array( $item->get_order_id(), $partial, true ) ? $cost / 2 : $cost;
		if ( $custom ) {
			add_filter( 'woocommerce_calculated_order_item_cogs_value', $half, 10, 2 );
		}
		$lines = $this->refund_units( $order, $item_id )->get_items();
		remove_filter( 'woocommerce_calculated_order_item_cogs_value', $half );
		if ( $partial ) {
			$this->assertSame( 24.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
		}
		$id   = reset( $lines )->get_id();
		$read = false;
		add_action(
			'woocommerce_refund_deleted',
			static function ( $refund_id, $order_id ) use ( $id, &$read, $query, $cached, $partial ) {
				$current = wc_get_order( $order_id );
				if ( $query ) {
					if ( $cached ) {
						$current->get_refunds();
					}
					add_filter(
						'woocommerce_hpos_pre_query',
						static function ( $result, $orders ) use ( &$read, $partial ) {
							if ( ! $read && in_array( 'shop_order_refund', (array) $orders->get( 'type' ), true ) ) {
								$read = true;
								return array( $partial, count( $partial ), 1 );
							}
							return $result;
						},
						10,
						2
					);
				} else {
					add_filter(
						'woocommerce_load_order_item_cogs_value',
						static function ( $cost, $line ) use ( $id, &$read ) {
							if ( ! $read && $line->get_id() === $id ) {
								$read = true;
								throw new Exception( 'Unreadable refund.' );
							}
							return $cost;
						},
						10,
						2
					);
				}
				$current->calculate_cogs_total_value();
				$current->save();
			},
			10,
			2
		);
		$_POST['security']  = wp_create_nonce( 'order-item' );
		$_POST['refund_id'] = $first->get_id();
		$this->do_ajax( 'woocommerce_delete_refund' );
		$this->assertTrue( $read );
		$this->assertSame( $partial ? 28.0 : ( $custom ? 36.0 : 32.0 ), ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox A refund loaded before a concurrent deletion cannot be deducted after deletion.
	 */
	public function test_completed_order_detects_removed_refund(): void {
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$item_id = $order->add_product( $product, 5 );
		$order->calculate_totals();
		$refund  = $this->refund_units( $order, $item_id );
		$earlier = ( new WC_Order( $order->get_id() ) )->get_refunds();
		$this->assertCount( 1, $earlier );
		$refund->delete( true );
		$this->assertFalse( OrderItemCostInputs::has_all_refunds( $order, $earlier ) );
	}

	/**
	 * @testdox Reloading an order with a stale refund ID allows a completed order edit.
	 */
	public function test_reload_with_stale_refund_ids(): void {
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$item_id = $order->add_product( $product, 5 );
		$order->calculate_totals();
		$refund = $this->refund_units( $order, $item_id );
		$id     = $refund->get_id();
		$refund->delete( true );
		wp_cache_set( WC_Cache_Helper::get_cache_prefix( 'orders' ) . 'refund_ids' . $order->get_id(), array( $id ), 'orders' );
		$fields = array(
			'order_item_id'  => array( $item_id ),
			'order_item_qty' => array( $item_id => '3' ),
		);
		try {
			wc_save_order_items( $order->get_id(), $fields, true );
		} catch ( WC_Data_Exception $e ) {
			$this->assertSame( 'woocommerce_unreadable_order_items', $e->getErrorCode() );
		}
		wc_save_order_items( $order->get_id(), $fields, true );
		$this->assertSame( 24.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox A refund deletion callback can explicitly adjust the remaining order cost.
	 *
	 * @testWith [false, 43]
	 *           [true, 40]
	 *           [false, 24, true]
	 *           [false, 43, false, true]
	 *
	 * @param bool  $batch    Whether a second deletion follows the adjustment.
	 * @param float $expected Final order cost.
	 * @param bool  $change   Whether the quantity changes between calculation and save.
	 * @param bool  $early    Whether WordPress triggers the callback before the refund ID cache clears.
	 */
	public function test_refund_deleted_callback_cost( bool $batch, float $expected, bool $change = false, bool $early = false ): void {
		if ( $early && Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$this->markTestSkipped( 'Only the posts data store delegates refund deletion to WordPress.' );
		}
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$item_id = $order->add_product( $product, 5 );
		$order->calculate_totals();
		$refund = $this->refund_units( $order, $item_id );
		$ids    = $batch ? array( $refund->get_id(), $this->refund_units( $order, $item_id )->get_id() ) : $refund->get_id();
		add_action(
			$early ? 'after_delete_post' : 'woocommerce_refund_deleted',
			static function ( $refund_id ) use ( $refund, $item_id, $change ) {
				if ( $refund_id !== $refund->get_id() ) {
					return;
				}
				$current = wc_get_order( $refund->get_parent_id() );
				$adjust  = static fn( $cost ) => $cost + 3;
				add_filter( 'woocommerce_calculated_order_cogs_value', $adjust );
				$current->calculate_cogs_total_value();
				remove_filter( 'woocommerce_calculated_order_cogs_value', $adjust );
				if ( $change ) {
					$current->get_items()[ $item_id ]->set_quantity( 3 );
				}
				$current->save();
			}
		);
		$_POST['security']  = wp_create_nonce( 'order-item' );
		$_POST['refund_id'] = $ids;
		$this->do_ajax( 'woocommerce_delete_refund' );
		$this->assertSame( $expected, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * A load filter alone does not establish the units of a recorded refund.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $inverse Whether saving converts the cost back to storage units.
	 */
	public function test_delete_refund_with_load_filter( bool $inverse ): void {
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		add_filter( 'woocommerce_save_order_item_cogs_value', static fn( $value ) => $inverse ? $value / 2 : $value );
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$item_id = $order->add_product( $product, 5 );
		$order->calculate_totals();
		$refund = $this->refund_units( $order, $item_id );
		$this->assertSame( 32.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );

		add_filter( 'woocommerce_load_order_item_cogs_value', static fn( $value ) => 2 * $value );
		$_POST['security']  = wp_create_nonce( 'order-item' );
		$_POST['refund_id'] = $refund->get_id();
		$this->do_ajax( 'woocommerce_delete_refund' );
		$this->assertSame( 40.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox Deleting a refund restores the sale cost in order units with a paired getter and save filter.
	 *
	 * @testWith [true]
	 *           [false]
	 *           [true, true]
	 *
	 * @param bool $inverse Whether the save filter reverses the getter.
	 * @param bool $hook    Whether a hook removes the last refund during Update.
	 */
	public function test_delete_refund_with_item_getter( bool $inverse, bool $hook = false ): void {
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		add_filter( 'woocommerce_order_item_get_cogs_value', static fn( $value ) => 2 * $value );
		add_filter( 'woocommerce_save_order_item_cogs_value', static fn( $value ) => $inverse ? $value / 2 : $value );
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$item_id = $order->add_product( $product, 5 );
		$order->calculate_totals();
		$this->assertSame( 80.0, $order->get_cogs_total_value() );
		$refund = $this->refund_units( $order, $item_id );
		$this->assertSame( 64.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
		$other = $this->refund_units( $order, $item_id );
		$this->assertSame( 48.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
		$product->set_cogs_value( 10 );
		$product->save();

		$_POST['security']  = wp_create_nonce( 'order-item' );
		$_POST['refund_id'] = $refund->get_id();
		$this->do_ajax( 'woocommerce_delete_refund' );
		$saved = new WC_Order( $order->get_id() );
		$this->assertSame( 64.0, $saved->get_cogs_total_value() );
		if ( $hook ) {
			add_action( 'woocommerce_before_save_order_items', static fn() => $other->delete( true ) );
			wc_save_order_items( $order->get_id(), array( 'order_status' => OrderInternalStatus::COMPLETED ) );
		} else {
			$_POST['security']  = wp_create_nonce( 'order-item' );
			$_POST['refund_id'] = $other->get_id();
			$this->do_ajax( 'woocommerce_delete_refund' );
		}
		$this->assertSame( 80.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox Removing a refund loads item metadata in batches for the sale and the refund.
	 *
	 * @testWith [false]
	 *           [true]
	 *
	 * @param bool $cold_refund Whether to clear the refund item caches too.
	 */
	public function test_refund_deletion_zero_cost_queries( bool $cold_refund ): void {
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$free    = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 0 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$order->add_product( $product, 5 );
		for ( $i = 0; $i < 5; ++$i ) {
			$order->add_product( $free );
		}
		$order->calculate_totals();
		$refund = wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => 10,
				'line_items' => array_fill_keys( array_keys( $order->get_items() ), array( 'qty' => 1 ) ),
			)
		);
		$this->assertInstanceOf( WC_Order_Refund::class, $refund );
		foreach ( $cold_refund ? array( $order, $refund ) : array( $order ) as $parent ) {
			wp_cache_delete( 'order-items-' . $parent->get_id(), 'orders' );
			foreach ( $parent->get_items() as $item ) {
				wp_cache_delete( $item->get_id(), 'order_item_meta' );
				wp_cache_delete( WC_Data::generate_meta_cache_key( $item->get_id(), 'order-items' ), 'order-items' );
			}
		}
		$queries = array();
		$count   = static function ( $query ) use ( &$queries ) {
			if ( false !== strpos( $query, 'woocommerce_order_itemmeta' ) && 0 === strpos( $query, 'SELECT' ) ) {
				$queries[] = $query;
			}
			return $query;
		};

		$_POST['security']  = wp_create_nonce( 'order-item' );
		$_POST['refund_id'] = $refund->get_id();
		add_filter( 'query', $count );
		$this->do_ajax( 'woocommerce_delete_refund' );
		remove_filter( 'query', $count );
		$this->assertSame( 40.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
		// Posts storage primes the sale and refund in separate batches and reads the refund tax aggregate.
		$limit = Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ? 2 : ( $cold_refund ? 5 : 3 );
		$this->assertLessThanOrEqual( $limit, count( $queries ), implode( "\n", $queries ) );
	}

	/**
	 * @testdox A getter paired with an inverse save filter keeps costs in the same units across additions.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $batch Whether to add both products in the same request.
	 */
	public function test_editor_add_with_inverse_item_getter( bool $batch ): void {
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		add_filter( 'woocommerce_order_item_get_cogs_value', static fn( $value ) => 2 * $value );
		add_filter( 'woocommerce_save_order_item_cogs_value', static fn( $value ) => $value / 2 );
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$item_id = $order->add_product( $product, 1 );
		$order->calculate_totals();
		$this->assertSame( 8.0, (float) wc_get_order_item_meta( $item_id, '_cogs_value', true ) );
		$this->assertSame( 16.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
		$addition = array(
			'id'  => $product->get_id(),
			'qty' => 1,
		);
		if ( $batch ) {
			$this->add_items_to_order( $order->get_id(), array( $addition, $addition ) );
		} else {
			$this->add_items_to_order( $order->get_id(), array( $addition ) );
			$this->assertSame( 32.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
			$this->add_items_to_order( $order->get_id(), array( $addition ) );
		}
		$this->assertSame( 48.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox An order cost filter makes an item conversion indistinguishable from an order adjustment.
	 *
	 * @testWith ["adjustment", 48]
	 *           ["conversion", 24]
	 *           ["refund", 32]
	 *
	 * @param string $scenario Extension behavior and editor action.
	 * @param float  $expected Cost using the stored amount for unchanged items.
	 */
	public function test_editor_ambiguous_order_adjustment( string $scenario, float $expected ): void {
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		$double = static fn( $value ) => 2 * $value;
		if ( 'adjustment' === $scenario ) {
			add_filter( 'woocommerce_calculated_order_cogs_value', $double );
		} else {
			add_filter( 'woocommerce_order_item_get_cogs_value', $double );
			add_filter( 'woocommerce_save_order_item_cogs_value', static fn( $value ) => $value / 2 );
		}
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$item_id = $order->add_product( $product, 'refund' === $scenario ? 5 : 1 );
		$order->calculate_totals();

		if ( 'adjustment' === $scenario ) {
			// The getter was added after the order adjustment was recorded.
			add_filter( 'woocommerce_order_item_get_cogs_value', $double );
			add_filter( 'woocommerce_save_order_item_cogs_value', 'floatval' );
		} else {
			add_filter( 'woocommerce_calculated_order_cogs_value', 'floatval' );
		}
		if ( 'refund' === $scenario ) {
			$refund = $this->refund_units( $order, $item_id );
			$this->refund_units( $order, $item_id );
			$_POST['security']  = wp_create_nonce( 'order-item' );
			$_POST['refund_id'] = $refund->get_id();
			$this->do_ajax( 'woocommerce_delete_refund' );
		} else {
			$this->assertSame( 16.0, $order->get_cogs_total_value() );
			$this->assertSame( 8.0, (float) wc_get_order_item_meta( $item_id, '_cogs_value', true ) );
			$addition = array(
				'id'  => $product->get_id(),
				'qty' => 1,
			);
			$this->add_items_to_order( $order->get_id(), array( $addition ) );
		}

		$updated = new WC_Order( $order->get_id() );
		$this->assertSame( $expected, $updated->get_cogs_total_value() );
		if ( 'adjustment' !== $scenario ) {
			$updated->calculate_cogs_total_value();
			$updated->save();
			$this->assertSame( 'refund' === $scenario ? 64.0 : 32.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
		}
	}

	/**
	 * @testdox Editor additions honor explicit prices during coupon callbacks and the final save.
	 *
	 * @testWith ["coupon"]
	 *           ["converted"]
	 *           ["converted_save"]
	 *           ["save"]
	 *           ["override"]
	 *           ["nested"]
	 *
	 * @param string $when When the extension requests a price.
	 */
	public function test_editor_addition_price_hooks( string $when ): void {
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		$converted = in_array( $when, array( 'converted', 'converted_save' ), true );
		if ( $converted ) {
			add_filter( 'woocommerce_order_item_get_cogs_value', static fn( $cost ) => 2 * $cost );
			add_filter( 'woocommerce_save_order_item_cogs_value', static fn( $cost ) => $cost / 2 );
		}
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => $converted ? 0 : 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$item_id = $order->add_product( $product );
		$order->calculate_totals();
		if ( in_array( $when, array( 'coupon', 'nested', 'converted' ), true ) ) {
			WC_Helper_Coupon::create_coupon( 'discount', array( 'coupon_amount' => '1' ) );
			$this->assertTrue( $order->apply_coupon( 'discount' ) );
		}
		$product->set_cogs_value( 10 );
		$product->save();
		if ( $converted ) {
			add_action(
				'converted_save' === $when ? 'woocommerce_before_order_object_save' : 'woocommerce_order_after_calculate_totals',
				static function ( $first, $second ) {
					$current = $first instanceof WC_Order ? $first : $second;
					$lines   = $current->get_items();
					$added   = end( $lines );
					$added->calculate_cogs_value();
					$added->save();
				},
				10,
				2
			);
		} elseif ( 'nested' === $when ) {
			add_action(
				'woocommerce_order_after_calculate_totals',
				static function ( $taxes, $current ) use ( $item_id ) {
					$current->save();
					$current->get_items()[ $item_id ]->calculate_cogs_value();
				},
				10,
				2
			);
		} elseif ( 'coupon' === $when ) {
			$seen = null;
			add_filter(
				'woocommerce_order_recalculate_coupons_coupon_object',
				static function ( $coupon, $code, $item, $current ) use ( &$seen ) {
					$current->calculate_totals( false );
					$seen = $current->get_cogs_total_value();
					return $coupon;
				},
				10,
				4
			);
		} else {
			add_action(
				'woocommerce_before_order_object_save',
				static function ( $current ) use ( $when, $item_id ) {
					if ( 18.0 === $current->get_cogs_total_value() ) {
						$current->get_items()[ $item_id ]->calculate_cogs_value();
						if ( 'override' === $when ) {
							$current->set_cogs_total_value( 17 );
						}
					}
				}
			);
		}
		$addition = array(
			'id'  => $product->get_id(),
			'qty' => 1,
		);
		$this->add_items_to_order( $order->get_id(), array( $addition ) );
		if ( 'coupon' === $when ) {
			$this->assertSame( 20.0, $seen );
		}
		$this->assertSame( 'override' === $when ? 17.0 : 20.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox Pricing a new product can change the quantity of an earlier product.
	 */
	public function test_editor_quantity_change_during_calculation(): void {
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 10 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$id      = $order->add_product( $product );
		$order->calculate_totals();
		add_filter(
			'woocommerce_calculated_order_item_cogs_value',
			static function ( $cost, $line ) use ( $id ) {
				if ( $line->get_id() !== $id ) {
					$other = $line->get_order()->get_item( $id );
					$other->set_quantity( 2 );
					$other->save();
				}
				return $cost;
			},
			10,
			2
		);
		$addition = array(
			'id'  => $product->get_id(),
			'qty' => 1,
		);
		$this->add_items_to_order( $order->get_id(), array( $addition ) );
		$updated = new WC_Order( $order->get_id() );
		$this->assertSame( 20.0, $updated->get_items()[ $id ]->get_cogs_value() );
		$this->assertSame( 30.0, $updated->get_cogs_total_value() );
	}

	/**
	 * @testdox A final save callback can change a product quantity with or without calculating its cost.
	 *
	 * @testWith ["new", 30]
	 *           ["existing", 30]
	 *           ["priced", 33]
	 *           ["copy", 33]
	 *           ["copy_unpriced", 30]
	 *           ["copy_again", 40]
	 *           ["copy_conflict", 40]
	 *           ["changed", 40]
	 *
	 * @param string $edit     Change made by the extension.
	 * @param float  $expected Expected order cost.
	 */
	public function test_editor_final_quantity_change( string $edit, float $expected ): void {
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 10 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$id      = $order->add_product( $product );
		$order->calculate_totals();
		add_action(
			'woocommerce_before_order_object_save',
			static function ( $current ) use ( $id, $edit ) {
				if ( 20.0 !== $current->get_cogs_total_value() ) {
					return;
				}
				$items = $current->get_items();
				$item  = 'new' === $edit ? end( $items ) : $items[ $id ];
				$copy  = 0 === strpos( $edit, 'copy' );
				if ( 'copy_conflict' === $edit ) {
					$item->set_quantity( 3 );
				}
				if ( $copy ) {
					$item = $current->get_item( $id );
				}
				$item->set_quantity( 2 );
				if ( 'priced' === $edit || 'changed' === $edit || ( $copy && 'copy_unpriced' !== $edit ) ) {
					$adjust = static fn( $value ) => $value + 3;
					add_filter( 'woocommerce_calculated_order_item_cogs_value', $adjust );
					$item->calculate_cogs_value();
					remove_filter( 'woocommerce_calculated_order_item_cogs_value', $adjust );
					if ( 'changed' === $edit ) {
						$item->set_quantity( 3 );
					}
				}
				if ( $copy ) {
					$item->save();
				}
				if ( 'copy_again' === $edit ) {
					$second = $current->get_item( $id );
					$second->set_quantity( 3 );
					$second->save();
				}
			}
		);
		$addition = array(
			'id'  => $product->get_id(),
			'qty' => 1,
		);
		$this->add_items_to_order( $order->get_id(), array( $addition ) );
		$updated = new WC_Order( $order->get_id() );
		$lines   = $updated->get_items();
		$edited  = 'new' === $edit ? end( $lines ) : $lines[ $id ];
		$this->assertEquals( 40.0 === $expected ? 3 : 2, $edited->get_quantity() );
		$this->assertSame( $expected - 10, $edited->get_cogs_value() );
		$this->assertSame( $expected, $updated->get_cogs_total_value() );
	}

	/**
	 * @testdox A product added during Update contributes the saved calculation in order units.
	 *
	 * @testWith [false]
	 *           [true]
	 *
	 * @param bool $copy Whether to price a separate copy of a child still under a temporary key.
	 */
	public function test_editor_added_line_units( bool $copy ): void {
		$this->enable_cogs_feature();
		add_filter( 'woocommerce_order_item_get_cogs_value', static fn( $cost ) => 2 * $cost );
		add_filter( 'woocommerce_save_order_item_cogs_value', static fn( $cost ) => $cost / 2 );
		$order = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$order->add_product( WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 0 ) ) );
		$order->calculate_totals();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 10 ) );
		add_action(
			'woocommerce_order_before_calculate_totals',
			static function ( $taxes, $current ) use ( $product, $copy ) {
				if ( $copy ) {
					$child = new WC_Order_Item_Product();
					$child->set_product( $product );
					$current->add_item( $child );
					$child->save();
					$item = $current->get_item( $child->get_id() );
				} else {
					$id   = $current->add_product( $product );
					$item = $current->get_items()[ $id ];
				}
				$item->calculate_cogs_value();
				$item->save();
			},
			10,
			2
		);
		wc_save_order_items( $order->get_id(), array( 'order_status' => OrderInternalStatus::COMPLETED ) );
		$updated = new WC_Order( $order->get_id() );
		$lines   = $updated->get_items();
		$this->assertSame( 20.0, $updated->get_cogs_total_value() );
		$this->assertSame( 20.0, end( $lines )->get_cogs_value() );
	}

	/**
	 * @testdox A coupon-free addition retains the extension price only for the quantity it priced.
	 *
	 * @testWith [false, 23]
	 *           [true, 30]
	 *           [false, 23, true]
	 *
	 * @param bool  $changed  Whether the quantity changed again after the calculation.
	 * @param float $expected Expected cost of the edited line.
	 * @param bool  $another  Whether a second line also needs repricing.
	 */
	public function test_editor_changed_quantity_during_addition( bool $changed, float $expected, bool $another = false ): void {
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 10 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$id      = $order->add_product( $product );
		$second  = $another ? $order->add_product( $product ) : 0;
		$order->calculate_totals();
		add_action(
			'woocommerce_ajax_order_items_added',
			static function ( $items, $current ) use ( $id, $changed, $second ) {
				$line = $current->get_items()[ $id ];
				$line->set_quantity( 2 );
				$adjust = static fn( $cost ) => $cost + 3;
				add_filter( 'woocommerce_calculated_order_item_cogs_value', $adjust );
				$line->calculate_cogs_value();
				remove_filter( 'woocommerce_calculated_order_item_cogs_value', $adjust );
				if ( $changed ) {
					$line->set_quantity( 3 );
				}
				$line->save();
				if ( $second ) {
					$other = $current->get_items()[ $second ];
					$other->set_quantity( 3 );
					$other->save();
				}
			},
			10,
			2
		);
		$addition = array(
			'id'  => $product->get_id(),
			'qty' => 1,
		);
		$this->add_items_to_order( $order->get_id(), array( $addition ) );
		$updated = new WC_Order( $order->get_id() );
		$this->assertSame( $expected, $updated->get_items()[ $id ]->get_cogs_value() );
		if ( $second ) {
			$this->assertSame( 30.0, $updated->get_items()[ $second ]->get_cogs_value() );
		}
		$total = $expected + 10 + ( $another ? 30 : 0 );
		$this->assertSame( $total, $updated->get_cogs_total_value() );
		wc_save_order_items( $order->get_id(), array( 'order_status' => OrderInternalStatus::COMPLETED ) );
		$this->assertSame( $total, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox A bundle can price children before or after attachment without losing their adjustments.
	 *
	 * @testWith ["pending"]
	 *           ["product"]
	 *           ["copy"]
	 *           ["saved"]
	 *           ["assigned"]
	 *
	 * @param string $mode How the extension attaches and prices the bundle children.
	 */
	public function test_editor_late_bundle_cost( string $mode ): void {
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$order->add_product( $product );
		$order->calculate_totals();
		if ( 'copy' === $mode ) {
			WC_Helper_Coupon::create_coupon( 'discount', array( 'coupon_amount' => '1' ) );
			$this->assertTrue( $order->apply_coupon( 'discount' ) );
		}
		$product->set_cogs_value( 10 );
		$product->save();
		add_action(
			'woocommerce_before_order_object_save',
			static function ( $current ) use ( $product, $mode ) {
				if ( 18.0 !== $current->get_cogs_total_value() ) {
					return;
				}
				foreach ( array( 4, 6 ) as $price ) {
					if ( 'product' === $mode || 'copy' === $mode ) {
						$id    = $current->add_product( $product );
						$child = 'copy' === $mode ? $current->get_item( $id ) : $current->get_items()[ $id ];
					} else {
						$child = new WC_Order_Item_Product();
						$child->set_product( $product );
						if ( 'assigned' === $mode ) {
							$current->add_item( $child );
							$child->save();
						} elseif ( 'pending' === $mode && 4 === $price ) {
							$current->add_item( $child );
						}
					}
					$adjust = static fn() => $price;
					add_filter( 'woocommerce_calculated_order_item_cogs_value', $adjust );
					$child->calculate_cogs_value();
					remove_filter( 'woocommerce_calculated_order_item_cogs_value', $adjust );
					if ( 'saved' === $mode ) {
						$child->set_order_id( $current->get_id() );
						$child->save();
						$current->add_item( $child );
					} elseif ( 'pending' === $mode && 6 === $price ) {
						$current->add_item( $child );
					} elseif ( 'copy' === $mode || ( 'product' === $mode && 6 === $price ) ) {
						$child->save();
					}
				}
			}
		);
		$addition = array(
			'id'  => $product->get_id(),
			'qty' => 1,
		);
		$this->add_items_to_order( $order->get_id(), array( $addition ) );
		$updated = new WC_Order( $order->get_id() );
		$this->assertSame( array( 8.0, 10.0, 4.0, 6.0 ), array_values( array_map( static fn( $line ) => $line->get_cogs_value(), $updated->get_items() ) ) );
		$this->assertSame( 28.0, $updated->get_cogs_total_value() );
	}

	/**
	 * @testdox Saved product costs follow the last calculation on the edited order.
	 *
	 * @testWith ["after", 10, 10]
	 *           ["override", 10, 17]
	 *           ["cached", 10, 10]
	 *           ["latest", 13, 13]
	 *           ["inclusive", 10, 20]
	 *           ["addition", 10, 20]
	 *           ["late", 10, 20]
	 *           ["late_override", 10, 17]
	 *           ["late_adjusted", 10, 23]
	 *
	 * @param string $when     When the extension prices the line.
	 * @param float  $expected Expected saved line cost.
	 * @param float  $total    Expected order cost.
	 */
	public function test_editor_saved_cost_sequence( string $when, float $expected, float $total ): void {
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		$adding = in_array( $when, array( 'inclusive', 'addition', 'late', 'late_override', 'late_adjusted' ), true );
		if ( 'inclusive' === $when ) {
			update_option( 'woocommerce_calc_taxes', 'yes' );
			update_option( 'woocommerce_prices_include_tax', 'yes' );
		}
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$item_id = $order->add_product( $product );
		$order->calculate_totals();
		if ( $adding ) {
			WC_Helper_Coupon::create_coupon( 'discount', array( 'coupon_amount' => '1' ) );
			$this->assertTrue( $order->apply_coupon( 'discount' ) );
		}
		$product->set_cogs_value( 10 );
		$product->save();

		if ( 'late_adjusted' === $when ) {
			// Only the first calculation receives the temporary adjustment on the new product.
			$adjust = static function ( $cost, $item ) use ( $item_id, &$adjust ) {
				if ( $item_id !== $item->get_id() ) {
					remove_filter( 'woocommerce_calculated_order_item_cogs_value', $adjust );
					return $cost + 3;
				}
				return $cost;
			};
			add_filter( 'woocommerce_calculated_order_item_cogs_value', $adjust, 10, 2 );
		}
		$price = static function ( $current ) use ( $item_id, $when ) {
			$item = 'cached' === $when ? $current->get_items()[ $item_id ] : $current->get_item( $item_id );
			$item->calculate_cogs_value();
			$item->save();
		};
		if ( 'inclusive' === $when ) {
			add_action(
				'woocommerce_after_order_object_save',
				static function ( $current ) use ( $price ) {
					static $called = false;
					if ( ! $called ) {
						$called = true;
						$price( $current );
					}
				}
			);
		} elseif ( 'addition' === $when ) {
			add_filter(
				'woocommerce_calculated_order_item_cogs_value',
				static function ( $value, $line ) use ( $price, $item_id ) {
					if ( $line->get_id() !== $item_id ) {
						$price( $line->get_order() );
					}
					return $value;
				},
				10,
				2
			);
		} else {
			add_action(
				'latest' === $when ? 'woocommerce_order_before_calculate_totals' : 'woocommerce_order_after_calculate_totals',
				static function ( $taxes, $current ) use ( $price, $item_id, $when ) {
					$price( $current );
					if ( 'latest' === $when ) {
						$adjust = static fn( $cost ) => $cost + 3;
						add_filter( 'woocommerce_calculated_order_item_cogs_value', $adjust );
						$item   = $current->get_items()[ $item_id ];
						$item->calculate_cogs_value();
						$item->save();
						remove_filter( 'woocommerce_calculated_order_item_cogs_value', $adjust );
					} elseif ( in_array( $when, array( 'override', 'late_override' ), true ) ) {
						$current->set_cogs_total_value( 17 );
					}
				},
				10,
				2
			);
		}

		if ( $adding ) {
			$addition = array(
				'id'  => $product->get_id(),
				'qty' => 1,
			);
			$this->add_items_to_order( $order->get_id(), array( $addition ) );
		} else {
			wc_save_order_items( $order->get_id(), array( 'order_status' => OrderInternalStatus::COMPLETED ) );
		}
		$this->assertSame( $total, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
		$this->assertSame( $expected, ( new WC_Order_Item_Product( $item_id ) )->get_cogs_value() );
	}

	/**
	 * @testdox A late calculation on another line keeps the refund deduction chosen during the quantity edit.
	 *
	 * @testWith [true, 52]
	 *           [false, 56]
	 *           [true, 52, true]
	 *
	 * @param bool  $available Whether the refund can be repriced.
	 * @param float $expected  Expected cost with a recalculated or retained deduction.
	 * @param bool  $recorded  Whether the original deduction was recorded on the order.
	 */
	public function test_editor_late_cost_with_refund( bool $available, float $expected, bool $recorded = false ): void {
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		$order = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$sale  = $order->add_product( WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) ), 5 );
		$other = $order->add_product( WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 10 ) ) );
		$order->calculate_totals();
		$custom = static fn( $value, $item ) => $item->get_quantity() < 0 ? -4 : $value;
		add_filter( 'woocommerce_calculated_order_item_cogs_value', $custom, 10, 2 );
		$this->refund_units( $order, $sale );
		remove_filter( 'woocommerce_calculated_order_item_cogs_value', $custom );
		$order = new WC_Order( $order->get_id() );
		if ( ! $recorded ) {
			$order->delete_meta_data( OrderItemCostInputs::REFUND_COSTS_META_KEY );
			$order->save();
		}
		$this->assertSame( 46.0, $order->get_cogs_total_value() );
		if ( ! $available ) {
			add_filter( 'woocommerce_calculated_order_item_cogs_value', static fn( $value, $item ) => $item->get_quantity() < 0 ? null : $value, 10, 2 );
		}
		add_action(
			'woocommerce_order_after_calculate_totals',
			static function ( $taxes, $current ) use ( $other ) {
				$current->get_items()[ $other ]->calculate_cogs_value();
			},
			10,
			2
		);
		wc_save_order_items(
			$order->get_id(),
			array(
				'order_status'   => OrderInternalStatus::COMPLETED,
				'order_item_id'  => array( $other ),
				'order_item_qty' => array( $other => '2' ),
			)
		);
		$this->assertSame( $expected, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox A quantity edit includes a late line adjustment unless the callback sets an explicit order cost.
	 *
	 * @testWith [false, 19]
	 *           [true, 17]
	 *           [false, 19, true]
	 *
	 * @param bool  $override Whether the callback also sets the order cost.
	 * @param float $expected Expected saved order cost.
	 * @param bool  $early    Whether the editor replaced an earlier override during repricing.
	 */
	public function test_editor_late_quantity_cost( bool $override, float $expected, bool $early = false ): void {
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$item_id = $order->add_product( $product );
		$order->calculate_totals();
		if ( $early ) {
			add_action( 'woocommerce_order_before_calculate_totals', static fn( $taxes, $current ) => $current->set_cogs_total_value( 5 ), 10, 2 );
		}
		add_action(
			'woocommerce_order_after_calculate_totals',
			static function ( $taxes, $current ) use ( $item_id, $override ) {
				$adjust = static fn( $cost ) => $cost + 3;
				add_filter( 'woocommerce_calculated_order_item_cogs_value', $adjust );
				$item   = $current->get_item( $item_id );
				$item->calculate_cogs_value();
				$item->save();
				remove_filter( 'woocommerce_calculated_order_item_cogs_value', $adjust );
				if ( $override ) {
					$current->set_cogs_total_value( 17 );
				}
			},
			10,
			2
		);
		wc_save_order_items(
			$order->get_id(),
			array(
				'order_status'   => OrderInternalStatus::COMPLETED,
				'order_item_id'  => array( $item_id ),
				'order_item_qty' => array( $item_id => '2' ),
			)
		);
		$this->assertSame( $expected, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
		$this->assertSame( 19.0, ( new WC_Order_Item_Product( $item_id ) )->get_cogs_value() );
	}

	/**
	 * @testdox Reversing a temporary line price restores the recorded order cost, including a manual adjustment.
	 *
	 * @testWith [8]
	 *           [7]
	 *
	 * @param float $recorded Order cost before the edit.
	 */
	public function test_editor_reversed_line_price( float $recorded ): void {
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$item_id = $order->add_product( $product );
		$order->calculate_totals();
		$order->set_cogs_total_value( $recorded );
		$order->save();

		$price = static function ( $taxes, $current ) use ( $item_id ) {
			$current->get_items()[ $item_id ]->calculate_cogs_value();
		};
		add_action(
			'woocommerce_order_before_calculate_totals',
			static function ( $taxes, $current ) use ( $price ) {
				$adjust = static fn( $cost ) => $cost + 5;
				add_filter( 'woocommerce_calculated_order_item_cogs_value', $adjust );
				$price( $taxes, $current );
				remove_filter( 'woocommerce_calculated_order_item_cogs_value', $adjust );
			},
			10,
			2
		);
		add_action( 'woocommerce_order_after_calculate_totals', $price, 10, 2 );

		wc_save_order_items( $order->get_id(), array( 'order_status' => OrderInternalStatus::COMPLETED ) );
		$this->assertSame( 8.0, ( new WC_Order_Item_Product( $item_id ) )->get_cogs_value() );
		$this->assertSame( $recorded, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox A product addition retains a historical deduction that matches neither the saved nor prorated refund.
	 */
	public function test_ambiguous_refund_addition_with_unmatched_cost(): void {
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$id      = $order->add_product( $product, 5 );
		$order->calculate_totals();
		$this->refund_units( $order, $id );
		$order = new WC_Order( $order->get_id() );
		$order->set_cogs_total_value( 37 );
		$order->save();
		$addition = array(
			'id'  => $product->get_id(),
			'qty' => 1,
		);
		$this->add_items_to_order( $order->get_id(), array( $addition ) );
		$this->assertSame( 45.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox Adding a product or deleting a known deduction preserves the net cost when legacy deductions cannot be assigned.
	 *
	 * @testWith [false]
	 *           [true]
	 *           [false, true]
	 *           [true, true]
	 *
	 * @param bool $over_limit Whether the refund combinations exceed the inference limit.
	 * @param bool $delete     Delete a separate refund instead of adding a product.
	 */
	public function test_ambiguous_refund_addition( bool $over_limit, bool $delete = false ): void {
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$id      = $order->add_product( $product, $over_limit ? 600 : 10 );
		if ( $delete ) {
			$second_id = $order->add_product( WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 5 ) ) );
		}
		$order->calculate_totals();
		if ( $delete ) {
			$remove = $this->refund_units( $order, $second_id );
		}
		// Nine distinct powers of two produce 512 possible deductions.
		$quantities = $over_limit ? array( 1, 2, 4, 8, 16, 32, 64, 128, 256 ) : array( 1, 1, 2 );
		foreach ( $quantities as $quantity ) {
			$this->refund_units( $order, $id, $quantity );
		}

		// A later sale cost of 100 leaves two ways to deduct 36 (8 + 8 + 20 or 10 + 10 + 16).
		$product->set_cogs_value( 10 );
		$product->save();
		$order = new WC_Order( $order->get_id() );
		$order->get_items()[ $id ]->set_cogs_value( $over_limit ? 6000 : 100 );
		// For 511 refunded units, only the first unit retained its original cost of 8.
		$order->set_cogs_total_value( $over_limit ? 892 : 64 );
		$order->save();
		if ( $delete ) {
			$_POST['security']  = wp_create_nonce( 'order-item' );
			$_POST['refund_id'] = $remove->get_id();
			$this->do_ajax( 'woocommerce_delete_refund' );
			$this->assertSame( $over_limit ? 897.0 : 69.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
			return;
		}
		$addition = array(
			'id'  => $product->get_id(),
			'qty' => 1,
		);
			$this->add_items_to_order( $order->get_id(), array( $addition ) );
		$this->assertSame( $over_limit ? 902.0 : 74.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox A second calculation on a new line uses the same historical net cost as the first.
	 *
	 * @testWith [true, 46]
	 *           [false, 18]
	 *           [true, 46, true]
	 *           [true, 45, true]
	 *
	 * @param bool  $refund   Whether the order has a legacy custom refund or an ambiguous loaded cost.
	 * @param float $expected Net cost after adding the new product.
	 * @param bool  $rest     Whether REST reapplies the coupon.
	 */
	public function test_editor_late_addition_cost( bool $refund, float $expected, bool $rest = false ): void {
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$item_id = $order->add_product( $product, $refund ? 5 : 1 );
		$order->calculate_totals();
		WC_Helper_Coupon::create_coupon( 'discount', array( 'coupon_amount' => '1' ) );
		$this->assertTrue( $order->apply_coupon( 'discount' ) );
		if ( $refund ) {
			$custom = static fn( $value, $item ) => $item->get_quantity() < 0 ? -4 : $value;
			add_filter( 'woocommerce_calculated_order_item_cogs_value', $custom, 10, 2 );
			$this->refund_units( $order, $item_id );
			remove_filter( 'woocommerce_calculated_order_item_cogs_value', $custom );
			$order = new WC_Order( $order->get_id() );
			$order->delete_meta_data( OrderItemCostInputs::REFUND_COSTS_META_KEY );
			$order->save();
			$this->assertSame( 36.0, $order->get_cogs_total_value() );
		} else {
			add_filter( 'woocommerce_load_order_item_cogs_value', static fn( $value ) => 2 * $value );
			add_filter( 'woocommerce_save_order_item_cogs_value', 'floatval' );
		}
		$product->set_cogs_value( 10 );
		$product->save();
		if ( $rest ) {
			if ( 45.0 === $expected ) {
				add_filter( 'woocommerce_calculated_order_item_cogs_value', static fn( $cost, $item ) => (float) $item->get_total() < 10 ? 9 : $cost, 10, 2 );
			}
			$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order->get_id() );
			$request->set_param( 'line_items', array( array( 'product_id' => $product->get_id() ) ) );
			$request->set_param( 'coupon_lines', array( array( 'code' => 'discount' ) ) );
			$this->assertSame( 200, rest_do_request( $request )->get_status() );
			$saved = new WC_Order( $order->get_id() );
			$this->assertEquals( 59, $saved->get_total() );
			$this->assertSame( $expected, $saved->get_cogs_total_value() );
			return;
		}
		add_action(
			'woocommerce_order_after_calculate_totals',
			static function ( $taxes, $current ) {
				$lines = $current->get_items();
				end( $lines )->calculate_cogs_value();
			},
			10,
			2
		);
		$addition = array(
			'id'  => $product->get_id(),
			'qty' => 1,
		);
		$this->add_items_to_order( $order->get_id(), array( $addition ) );
		$this->assertSame( $expected, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox An editor callback can reprice a single product through get_item() without repricing other lines.
	 *
	 * @testWith [true]
	 *           [false]
	 *           [true, true]
	 *
	 * @param bool $save  Whether the callback saves the cost.
	 * @param bool $taxes Whether the calculation happens when saving taxes.
	 */
	public function test_editor_reprice_separate_line( bool $save, bool $taxes = false ): void {
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$item_id = $order->add_product( $product );
		$other   = $order->add_product( $product );
		$order->calculate_totals();
		$product->set_cogs_value( 10 );
		$product->save();

		add_action(
			$taxes ? 'woocommerce_after_order_object_save' : 'woocommerce_order_before_calculate_totals',
			static function ( $first, $second ) use ( $item_id, $save, $taxes ) {
				static $called = false;
				if ( $called ) {
					return;
				}
				$called  = true;
				$current = $taxes ? $first : $second;
				$item    = $current->get_item( $item_id );
				$item->calculate_cogs_value();
				if ( $save ) {
					$item->save();
				}
			},
			10,
			2
		);
		wc_save_order_items( $order->get_id(), array( 'order_status' => OrderInternalStatus::COMPLETED ) );
		$this->assertSame( $save ? 10.0 : 8.0, ( new WC_Order_Item_Product( $item_id ) )->get_cogs_value() );
		$this->assertSame( 8.0, ( new WC_Order_Item_Product( $other ) )->get_cogs_value() );
		$this->assertSame( $save ? 18.0 : 16.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox Repricing an existing line during an addition counts both products in the same units.
	 *
	 * @testWith [true, false]
	 *           [false, false]
	 *           [true, true]
	 *           [false, true]
	 *           [true, true, true]
	 *           [false, true, true]
	 *           [true, true, true, true]
	 *           [false, true, true, true]
	 *
	 * @param bool $inverse    Whether storage reverses the getter.
	 * @param bool $coupon     Whether to reprice while reapplying a coupon.
	 * @param bool $separate   Whether to save a separate copy before the coupon calculation.
	 * @param bool $save_order Whether the hook also saves the order with an older nonzero cost.
	 */
	public function test_reprice_existing_line_during_addition( bool $inverse, bool $coupon, bool $separate = false, bool $save_order = false ): void {
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		add_filter( 'woocommerce_order_item_get_cogs_value', static fn( $value ) => 2 * $value );
		add_filter( 'woocommerce_save_order_item_cogs_value', static fn( $value ) => $inverse ? $value / 2 : $value );
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => $save_order ? 8 : 0 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$item_id = $order->add_product( $product );
		$order->calculate_totals();
		if ( $coupon ) {
			WC_Helper_Coupon::create_coupon( 'discount', array( 'coupon_amount' => '1' ) );
			$this->assertTrue( $order->apply_coupon( 'discount' ) );
		}
		$product->set_cogs_value( 10 );
		$product->save();

		$hook    = $coupon && ! $separate ? 'woocommerce_order_before_calculate_totals' : 'woocommerce_ajax_order_items_added';
		$reprice = static function ( $unused, $current ) use ( $item_id, $separate, $save_order ) {
			$item = $separate ? $current->get_item( $item_id ) : $current->get_items()[ $item_id ];
			$item->calculate_cogs_value();
			$item->save();
			if ( $save_order ) {
				$current->update_meta_data( 'bundle_label', 'Gift' );
				$current->save();
			}
		};
		add_action( $hook, $reprice, 10, 2 );
		$addition = array(
			'id'  => $product->get_id(),
			'qty' => 1,
		);
		$this->add_items_to_order( $order->get_id(), array( $addition ) );
		remove_action( $hook, $reprice );
		$this->assertSame( 40.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
		wc_save_order_items( $order->get_id(), array( 'order_status' => OrderInternalStatus::COMPLETED ) );
		$this->assertSame( 40.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox An explicit calculation on a previously free line uses order units even after an early save.
	 *
	 * @testWith [true, true]
	 *           [false, true]
	 *           [true, false]
	 *           [false, false]
	 *           [true, true, true]
	 *           [false, true, true]
	 *           [true, false, true]
	 *           [false, false, true]
	 *
	 * @param bool $inverse Whether storage reverses the getter.
	 * @param bool $early   Whether the extension saves the line before the order is reloaded.
	 * @param bool $refund  Whether one of two units was refunded.
	 */
	public function test_reprice_zero_cost_line( bool $inverse, bool $early, bool $refund = false ): void {
		$this->enable_cogs_feature();
		add_filter( 'woocommerce_order_item_get_cogs_value', static fn( $value ) => 2 * $value );
		add_filter( 'woocommerce_save_order_item_cogs_value', static fn( $value ) => $inverse ? $value / 2 : $value );
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 0 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$item_id = $order->add_product( $product, $refund ? 2 : 1 );
		$order->calculate_totals();
		if ( $refund ) {
			$this->refund_units( $order, $item_id );
		}
		$this->assertSame( 0.0, $order->get_cogs_total_value() );
		$product->set_cogs_value( 10 );
		$product->save();

		$reprice = static function ( $item, $current = null ) use ( $item_id ) {
			if ( $current ) {
				$item = $current->get_items()[ $item_id ];
			}
			$item->calculate_cogs_value();
			$item->save();
		};
		$hook    = $early ? 'woocommerce_before_save_order_item' : 'woocommerce_order_before_calculate_totals';
		$fields  = array(
			'order_status'  => OrderInternalStatus::COMPLETED,
			'order_item_id' => array( $item_id ),
		);
		add_action( $hook, $reprice, 10, 2 );
		wc_save_order_items( $order->get_id(), $fields );
		remove_action( $hook, $reprice );
		$this->assertSame( 20.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
		wc_save_order_items( $order->get_id(), $fields );
		$this->assertSame( 20.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox The first paid lines use the same cost units whether an extension or the editor prices them.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $inverse Whether storage reverses the getter.
	 */
	public function test_mixed_cost_calculations_after_free_product( bool $inverse ): void {
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		add_filter( 'woocommerce_order_item_get_cogs_value', static fn( $value ) => 2 * $value );
		add_filter( 'woocommerce_save_order_item_cogs_value', static fn( $value ) => $inverse ? $value / 2 : $value );
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 10 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$order->add_product( WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 0 ) ) );
		$order->calculate_totals();
		$this->assertSame( 0.0, $order->get_cogs_total_value() );

		add_action(
			'woocommerce_ajax_add_order_item_meta',
			static function ( $id, $item ) {
				static $first = true;
				if ( $first ) {
					$first = false;
					$item->calculate_cogs_value();
					$item->save();
				}
			},
			10,
			2
		);
		$addition = array(
			'id'  => $product->get_id(),
			'qty' => 1,
		);
		$this->add_items_to_order( $order->get_id(), array( $addition, $addition ) );
		$this->assertSame( 40.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
		wc_save_order_items( $order->get_id(), array( 'order_status' => OrderInternalStatus::COMPLETED ) );
		$this->assertSame( 40.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox An unchanged sale keeps its recorded contribution across separate and batched additions.
	 *
	 * @testWith [false]
	 *           [true]
	 *           [false, true]
	 *           [true, true]
	 *           [true, false, true]
	 *
	 * @param bool $paired       Whether the storage filter encodes the cost on save.
	 * @param bool $ambiguous   Whether both filters are active on a line stored as 8 and loaded as 16.
	 * @param bool $order_value Whether the order getter converts the value for display.
	 */
	public function test_completed_order_loaded_line_cost( bool $paired, bool $ambiguous = false, bool $order_value = false ): void {
		if ( $ambiguous && ! $paired ) {
			add_filter( 'woocommerce_save_order_item_cogs_value', 'floatval' );
		}
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		if ( $paired ) {
			add_filter(
				'woocommerce_save_order_item_cogs_value',
				static function ( $value ) {
					return $value / 2;
				}
			);
		}
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$item_id = $order->add_product( $product, 1 );
		$order->calculate_totals();
		$batch = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$batch->add_product( $product, 1 );
		$batch->calculate_totals();
		if ( $paired && $ambiguous ) {
			// The same stored amount can also represent a converted cost with an outdated order total.
			foreach ( array( $batch, $order ) as $sale ) {
				$lines = $sale->get_items();
				$line  = reset( $lines );
				$line->set_cogs_value( 16 );
				$line->save();
			}
		}
		add_filter(
			'woocommerce_load_order_item_cogs_value',
			static function ( $value ) {
				return 2 * $value;
			}
		);
		wc_save_order_items(
			$order->get_id(),
			array(
				'order_status'  => OrderInternalStatus::COMPLETED,
				'order_item_id' => array( $item_id ),
			)
		);
		$this->assertSame( $paired && ! $ambiguous ? 4.0 : 8.0, (float) wc_get_order_item_meta( $item_id, '_cogs_value', true ) );
		$this->assertSame( $paired && ! $ambiguous ? 8.0 : 16.0, ( new WC_Order_Item_Product( $item_id ) )->get_cogs_value() );
		$this->assertSame( 8.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
		if ( $order_value ) {
			$display = static fn( $value ) => 2 * $value;
			add_filter( 'woocommerce_order_get_cogs_total_value', $display );
			add_filter( 'woocommerce_save_order_cogs_value', static fn( $value ) => $value / 2 );
		}
		$addition = array(
			'id'  => $product->get_id(),
			'qty' => 1,
		);
		$this->add_items_to_order( $batch->get_id(), array( $addition, $addition ) );
		$this->add_items_to_order( $order->get_id(), array( $addition ) );
		$this->add_items_to_order( $order->get_id(), array( $addition ) );
		if ( $order_value ) {
			remove_filter( 'woocommerce_order_get_cogs_total_value', $display );
		}
		$this->assertSame(
			array( 24.0, 24.0 ),
			array( ( new WC_Order( $batch->get_id() ) )->get_cogs_total_value(), ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() )
		);
	}

	/**
	 * @testdox A real cost change during an addition still updates the order when storage filters are registered.
	 *
	 * @testWith ["line", 28]
	 *           ["adjustment", 27]
	 *           ["unchanged_storage", 16]
	 *           ["unsaved", 32]
	 *           ["refund", 16]
	 *
	 * @param string $scenario Change made by the extension.
	 * @param float  $expected Final order cost.
	 */
	public function test_product_addition_with_cost_filters( string $scenario, float $expected ): void {
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$item_id = $order->add_product( $product, 'refund' === $scenario ? 2 : 1 );
		$order->calculate_totals();
		if ( 'refund' === $scenario ) {
			$this->refund_units( $order, $item_id );
			$this->assertSame( 8.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
		}
		if ( in_array( $scenario, array( 'line', 'unsaved' ), true ) ) {
			WC_Helper_Coupon::create_coupon( 'discount', array( 'coupon_amount' => '1' ) );
			$order->apply_coupon( 'discount' );
		}
		add_filter( 'woocommerce_save_order_item_cogs_value', 'floatval' );
		add_filter(
			'woocommerce_load_order_item_cogs_value',
			static function ( $value ) use ( $scenario ) {
				return 'unchanged_storage' === $scenario ? $value : 2 * $value;
			}
		);
		if ( 'line' === $scenario ) {
			add_action(
				'woocommerce_order_before_calculate_totals',
				static function ( $taxes, $current ) use ( $item_id ) {
					$current->get_items()[ $item_id ]->set_cogs_value( 20 );
				},
				10,
				2
			);
		} elseif ( 'unsaved' === $scenario ) {
			add_action(
				'woocommerce_order_before_calculate_totals',
				static function ( $taxes, $current ) use ( $product ) {
					for ( $i = 0; $i < 2; ++$i ) {
						$line = new WC_Order_Item_Product();
						$line->set_product( $product );
						$current->add_item( $line );
					}
				},
				10,
				2
			);
		} elseif ( 'adjustment' === $scenario ) {
			add_filter(
				'woocommerce_calculated_order_cogs_value',
				static function ( $cost ) {
					return $cost + 3;
				}
			);
		} elseif ( 'unchanged_storage' === $scenario ) {
			$order->set_cogs_total_value( 5 );
			$order->save();
		}
		$this->add_items_to_order(
			$order->get_id(),
			array(
				array(
					'id'  => $product->get_id(),
					'qty' => 1,
				),
			)
		);
		$this->assertSame( $expected, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox Repeated completed order updates do not compound filtered line costs.
	 *
	 * @testWith ["unchanged", 16]
	 *           ["quantity", 32]
	 *           ["early", 20]
	 *           ["late", 32]
	 *           ["late_saved", 20]
	 *           ["pass_through", 20]
	 *           ["zero", 0]
	 *
	 * @param string $edit     Change before the second save.
	 * @param float  $expected Stored cost of the original line.
	 */
	public function test_completed_order_filtered_line_cost( string $edit, float $expected ): void {
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		add_filter(
			'woocommerce_order_item_get_cogs_value',
			static function ( $value ) {
				return 2 * $value;
			}
		);
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$item_id = $order->add_product( $product, 1 );
		$order->calculate_totals();
		$this->assertSame( 16.0, ( new WC_Order_Item_Product( $item_id ) )->get_cogs_value( 'edit' ) );
		$form = array(
			'order_status'  => OrderInternalStatus::COMPLETED,
			'order_item_id' => array( $item_id ),
		);
		if ( 'quantity' === $edit ) {
			$form['order_item_qty'] = array( $item_id => '2' );
		} elseif ( 'early' === $edit ) {
			$product->set_cogs_value( 10 );
			$product->save();
			add_action(
				'woocommerce_before_save_order_item',
				static function ( $line ) {
					$line->calculate_cogs_value();
				}
			);
		} elseif ( in_array( $edit, array( 'late', 'late_saved', 'pass_through', 'zero' ), true ) ) {
			if ( 'zero' === $edit ) {
				add_filter(
					'woocommerce_order_item_get_cogs_value',
					static function ( $value, $item ) use ( $item_id ) {
						return $item_id === $item->get_id() ? 0 : $value;
					},
					20,
					2
				);
			}
			if ( 'pass_through' === $edit ) {
				add_filter( 'woocommerce_save_order_item_cogs_value', 'floatval' );
			}
			$product->set_cogs_value( 'late' === $edit ? 16 : 10 );
			$product->save();
			add_action(
				'woocommerce_order_before_calculate_totals',
				static function ( $taxes, $current ) use ( $item_id, $edit ) {
					$line = $current->get_items()[ $item_id ];
					$line->calculate_cogs_value();
					if ( 'late' !== $edit ) {
						$line->save();
					}
				},
				10,
				2
			);
		}
		for ( $i = 0; $i < 2; ++$i ) {
			wc_save_order_items( $order->get_id(), $form );
			$this->assertSame( $expected, ( new WC_Order_Item_Product( $item_id ) )->get_cogs_value( 'edit' ) );
			$this->assertSame( $expected, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
		}
		$addition = array(
			'id'  => $product->get_id(),
			'qty' => 1,
		);
		$this->add_items_to_order( $order->get_id(), array( $addition ) );
		$this->assertSame( $expected + 2 * $product->get_cogs_value(), ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
		$this->assertSame( $expected, ( new WC_Order_Item_Product( $item_id ) )->get_cogs_value( 'edit' ) );

		// An explicit storage adjustment must still run when the line itself is unchanged.
		add_filter(
			'woocommerce_save_order_item_cogs_value',
			static function () {
				return 17;
			}
		);
		( new WC_Order_Item_Product( $item_id ) )->save();
		$this->assertSame( 17.0, ( new WC_Order_Item_Product( $item_id ) )->get_cogs_value( 'edit' ) );
	}

	/**
	 * @testdox A proportional refund follows a repriced sale when a filter adjusts both costs.
	 */
	public function test_filtered_refund_tracks_sale_cost(): void {
		$this->enable_cogs_feature();
		add_filter(
			'woocommerce_order_item_get_cogs_value',
			static function ( $value ) {
				return 2 * $value;
			}
		);
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$item_id = $order->add_product( $product, 5 );
		$order->calculate_totals();
		$this->refund_units( $order, $item_id );
		$this->assertSame( 64.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );

		$product->set_cogs_value( 10 );
		$product->save();
		add_action(
			'woocommerce_before_save_order_item',
			static function ( $line ) {
				$line->calculate_cogs_value();
			}
		);
		wc_save_order_items(
			$order->get_id(),
			array(
				'order_status'  => OrderInternalStatus::COMPLETED,
				'order_item_id' => array( $item_id ),
			)
		);
		$this->assertSame( 100.0, ( new WC_Order_Item_Product( $item_id ) )->get_cogs_value( 'edit' ) );
		$this->assertSame( 80.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox The last successful refund deduction survives another product addition after a failed calculation.
	 */
	public function test_retained_refund_cost_on_next_addition(): void {
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$item_id = $order->add_product( $product, 5 );
		$order->calculate_totals();
		$this->refund_units( $order, $item_id );
		$product->set_cogs_value( 10 );
		$product->save();
		add_filter( 'woocommerce_calculated_order_cogs_value', 'floatval' );
		add_filter(
			'woocommerce_calculated_order_item_cogs_value',
			static function ( $value, $item ) {
				return $item->get_meta( '_refunded_item_id' ) ? null : $value;
			},
			10,
			2
		);
		wc_save_order_items(
			$order->get_id(),
			array(
				'order_status'   => OrderInternalStatus::COMPLETED,
				'order_item_id'  => array( $item_id ),
				'order_item_qty' => array( $item_id => '4' ),
			)
		);
		$this->assertSame( 32.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
		$addition = array(
			'id'  => $product->get_id(),
			'qty' => 1,
		);
		$this->add_items_to_order( $order->get_id(), array( $addition ) );
		$this->assertSame( 42.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox An explicit refund line calculation updates its parent without repricing the sale.
	 *
	 * @testWith [false]
	 *           [true]
	 *
	 * @param bool $legacy Whether a previous refund predates stored deductions.
	 */
	public function test_explicit_refund_line_cost_on_update( bool $legacy ): void {
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$item_id = $order->add_product( $product, 5 );
		$order->calculate_totals();
		if ( $legacy ) {
			$custom = static function ( $value, $item ) {
				return $item->get_quantity() < 0 ? -4 : $value;
			};
			add_filter( 'woocommerce_calculated_order_item_cogs_value', $custom, 10, 2 );
			$this->refund_units( $order, $item_id );
			remove_filter( 'woocommerce_calculated_order_item_cogs_value', $custom );
		}
		$refund = $this->refund_units( $order, $item_id );
		if ( $legacy ) {
			$order = new WC_Order( $order->get_id() );
			$order->delete_meta_data( OrderItemCostInputs::REFUND_COSTS_META_KEY );
			$order->set_cogs_total_value( 28 );
			$order->save();
		}
		$product->set_cogs_value( 10 );
		$product->save();
		add_filter(
			'woocommerce_calculated_order_item_cogs_value',
			static function ( $value, $item ) {
				return $item->get_quantity() < 0 ? -3 : $value;
			},
			10,
			2
		);
		add_action(
			'woocommerce_before_save_order_items',
			static function () use ( $refund ) {
				$items = $refund->get_items();
				$line  = reset( $items );
				$line->calculate_cogs_value();
				$line->save();
			}
		);
		wc_save_order_items( $order->get_id(), array( 'order_status' => OrderInternalStatus::COMPLETED ) );
		$this->assertSame( $legacy ? 33.0 : 37.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
		$addition = array(
			'id'  => $product->get_id(),
			'qty' => 1,
		);
		$this->add_items_to_order( $order->get_id(), array( $addition ) );
		$updated = new WC_Order( $order->get_id() );
		$this->assertSame( $legacy ? 43.0 : 47.0, $updated->get_cogs_total_value() );
		$this->assertCount( 1, $updated->get_meta( OrderItemCostInputs::REFUND_COSTS_META_KEY ) );
	}

	/**
	 * @testdox Relinking a refund to a different sale of the same product recalculates its deduction.
	 */
	public function test_refund_relinked_on_update(): void {
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$first   = $order->add_product( $product, 2 );
		$second  = $order->add_product( $product, 2 );
		$order->calculate_totals();
		add_filter(
			'woocommerce_calculated_order_item_cogs_value',
			static function ( $cost, $item ) use ( $second ) {
				return $second === (int) $item->get_meta( '_refunded_item_id' ) ? -4 : $cost;
			},
			10,
			2
		);
		$refund = $this->refund_units( $order, $first );
		$this->assertSame( 24.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
		add_action(
			'woocommerce_before_save_order_items',
			static function () use ( $refund, $second ) {
				$items = $refund->get_items();
				$line  = reset( $items );
				$line->update_meta_data( '_refunded_item_id', $second );
				$line->save();
			}
		);
		wc_save_order_items( $order->get_id(), array( 'order_status' => OrderInternalStatus::COMPLETED ) );
		$this->assertSame( 28.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox A changed refund quantity recalculates its custom deduction on Update or product addition.
	 *
	 * @testWith [8]
	 *           [14]
	 *           [8, true]
	 *           [8, false, true]
	 *
	 * @param float $cost Current unit cost.
	 * @param bool  $fail Whether the new refund calculation fails.
	 * @param bool  $add  Whether the change happens while adding a product.
	 */
	public function test_completed_order_edited_refund_quantity( float $cost, bool $fail = false, bool $add = false ): void {
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$item_id = $order->add_product( $product, 5 );
		$order->calculate_totals();
		add_filter(
			'woocommerce_calculated_order_item_cogs_value',
			static function ( $value, $item ) {
				return $item->get_quantity() < 0 ? $value / 2 : $value;
			},
			10,
			2
		);
		$refund = $this->refund_units( $order, $item_id );
		$this->assertSame( 36.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
		if ( $fail ) {
			add_filter(
				'woocommerce_calculated_order_item_cogs_value',
				static function ( $value, $item ) {
					return $item->get_quantity() < 0 ? null : $value;
				},
				20,
				2
			);
		}
		$product->set_cogs_value( $cost );
		$product->save();
		add_action(
			$add ? 'woocommerce_ajax_order_items_added' : 'woocommerce_before_save_order_items',
			static function () use ( $refund ) {
				$items = $refund->get_items();
				$line  = reset( $items );
				$line->set_quantity( -2 );
				$line->save();
			}
		);
		for ( $i = 0; $i < 2; ++$i ) {
			if ( $add && 0 === $i ) {
				$addition = array(
					'id'  => $product->get_id(),
					'qty' => 1,
				);
				$this->add_items_to_order( $order->get_id(), array( $addition ) );
			} else {
				wc_save_order_items( $order->get_id(), array( 'order_status' => OrderInternalStatus::COMPLETED ) );
			}
			$updated = new WC_Order( $order->get_id() );
			$this->assertSame( $fail ? 36.0 : ( $add ? 5 : 4 ) * $cost, $updated->get_cogs_total_value() );
			if ( $fail ) {
				$this->assertTrue( $updated->meta_exists( OrderItemCostInputs::REFUND_COSTS_META_KEY ) );
			}
			$this->assertSame( 5 * $cost, ( new WC_Order_Item_Product( $item_id ) )->get_cogs_value() );
		}
	}

	/**
	 * @testdox Order subclasses use the recorded total until an extension explicitly recalculates it.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $discount Whether the order subclass applies a fixed discount.
	 */
	public function test_completed_order_subclass_totals( bool $discount ): void {
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 10 ) );
		$order   = new class() extends WC_Order {
			/**
			 * Apply a fixed discount.
			 */
			protected function get_cart_total_for_order() {
				return parent::get_cart_total_for_order() - (float) $this->get_meta( '_fixed_discount' );
			}

			/**
			 * Add ten percent of the sale total to costs.
			 */
			protected function calculate_cogs_total_value_core(): float {
				return parent::calculate_cogs_total_value_core() + 0.1 * $this->get_total();
			}
		};
		$order->set_status( OrderStatus::COMPLETED );
		$order->update_meta_data( '_fixed_discount', $discount ? 5 : 0 );
		$order->save();
		$order->add_product( $product, 5 );
		$order->calculate_totals( false );
		add_filter(
			'woocommerce_order_class',
			static function ( $order_class, $type, $id ) use ( $order ) {
				return $id === $order->get_id() ? get_class( $order ) : $order_class;
			},
			20,
			3
		);
		$addition = array(
			'id'  => $product->get_id(),
			'qty' => 1,
		);
		$this->add_items_to_order( $order->get_id(), array( $addition ) );
		$updated = new WC_Order( $order->get_id() );
		$this->assertEquals( $discount ? 45 : 50, $updated->get_total() );
		$this->assertSame( $discount ? 64.5 : 65.0, $updated->get_cogs_total_value() );
		$updated = wc_get_order( $order->get_id() );
		$updated->calculate_totals( false );
		$this->assertEquals( $discount ? 55 : 60, $updated->get_total() );
		$this->assertSame( $discount ? 65.5 : 66.0, $updated->get_cogs_total_value() );
	}

	/**
	 * @testdox Order subclasses can adjust costs for refunds without product lines.
	 */
	public function test_completed_order_subclass_amount_refund(): void {
		$this->enable_cogs_feature();
		$order = new class() extends WC_Order {
			/**
			 * Deduct the amount reimbursed by the merchant.
			 */
			protected function calculate_cogs_total_value_core(): float {
				$refunded = $this->get_total_refunded();
				return parent::calculate_cogs_total_value_core() - $refunded;
			}
		};
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();
		$order->add_product( WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) ), 5 );
		$order->calculate_totals();
		$refund = wc_create_refund(
			array(
				'order_id' => $order->get_id(),
				'amount'   => 10,
			)
		);
		$order->calculate_totals( false );
		$this->assertSame( 30.0, $order->get_cogs_total_value() );
		$this->assertEquals( 10, $order->get_total_refunded() );
		$inputs = OrderItemCostInputs::capture_order( $order );
		$refund->delete( true );
		$order->calculate_totals_for_editor( $inputs );
		$this->assertSame( 40.0, $order->get_cogs_total_value() );
	}

	/**
	 * @testdox A tax filter that omits subtotals does not interrupt a product addition.
	 */
	public function test_completed_order_partial_tax_filter(): void {
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$order->add_product( $product, 1 );
		$order->calculate_totals( false );
		add_filter(
			'woocommerce_order_item_get_taxes',
			static function ( $taxes ) {
				unset( $taxes['subtotal'] );
				return $taxes;
			}
		);
		$addition = array(
			'id'  => $product->get_id(),
			'qty' => 1,
		);
		$this->add_items_to_order( $order->get_id(), array( $addition ) );
		$this->assertSame( 16.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox Adding a product without coupons updates costs without changing the recorded order amounts.
	 *
	 * @testWith ["import"]
	 *           ["replace"]
	 *           ["fees"]
	 *           ["adjustment"]
	 *
	 * @param string $scenario Extension behavior during the addition.
	 */
	public function test_coupon_free_addition_only_updates_costs( string $scenario ): void {
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$item_id = $order->add_product( $product, 5 );
		if ( 'replace' === $scenario ) {
			$items = $order->get_items();
			$items[ $item_id ]->set_taxes(
				array(
					'total'    => array( 1 => '5' ),
					'subtotal' => array( 1 => '5' ),
				)
			);
			$order->update_taxes();
		}
		$order->calculate_totals( false );
		if ( 'import' === $scenario ) {
			$order->set_cart_tax( '5' );
			$order->set_shipping_total( '15' );
			$order->set_shipping_tax( '2' );
			$order->set_discount_total( '10' );
			$order->set_total( '62' );
			$order->save();
		}
		$product->set_cogs_value( 10 );
		$product->save();
		if ( 'adjustment' === $scenario ) {
			add_filter(
				'woocommerce_calculated_order_cogs_value',
				static fn( $cost, $current ) => $cost + 0.1 * $current->get_total(),
				10,
				2
			);
		} elseif ( 'replace' === $scenario || 'fees' === $scenario ) {
			add_action(
				'woocommerce_ajax_order_items_added',
				static function ( $items, $current ) use ( $item_id, $scenario ) {
					if ( 'replace' === $scenario ) {
						$current->remove_item( $item_id );
						$lines = $current->get_items();
						end( $lines )->set_taxes(
							array(
								'total'    => array( 2 => '1' ),
								'subtotal' => array( 2 => '1' ),
							)
						);
					} else {
						foreach ( array( '-5.06', '-5.06', '-60' ) as $amount ) {
							$fee = new WC_Order_Item_Fee();
							$fee->set_total( $amount );
							$current->add_item( $fee );
						}
					}
					$current->save();
				},
				10,
				2
			);
		}
		$before = did_action( 'woocommerce_order_before_calculate_totals' );
		$after  = did_action( 'woocommerce_order_after_calculate_totals' );
		$item   = array(
			'id'  => $product->get_id(),
			'qty' => 1,
		);
		$this->add_items_to_order( $order->get_id(), array( $item ) );
		$updated = new WC_Order( $order->get_id() );
		$this->assertSame( $before, did_action( 'woocommerce_order_before_calculate_totals' ) );
		$this->assertSame( $after, did_action( 'woocommerce_order_after_calculate_totals' ) );
		$this->assertEquals( $order->get_total(), $updated->get_total() );
		$this->assertEquals( $order->get_cart_tax(), $updated->get_cart_tax() );
		$this->assertEquals( $order->get_shipping_total(), $updated->get_shipping_total() );
		$this->assertEquals( $order->get_shipping_tax(), $updated->get_shipping_tax() );
		$this->assertEquals( $order->get_discount_total(), $updated->get_discount_total() );
		if ( 'fees' === $scenario ) {
			$this->assertEquals( -70.12, $updated->get_total_fees() );
		}
		if ( 'replace' === $scenario ) {
			$this->assertSame( 10.0, $updated->get_cogs_total_value() );
			$this->assertSame( array_keys( $order->get_taxes() ), array_keys( $updated->get_taxes() ) );
			return;
		}
		$this->assertSame( 40.0, ( new WC_Order_Item_Product( $item_id ) )->get_cogs_value() );
		$this->assertSame( 'adjustment' === $scenario ? 55.0 : 50.0, $updated->get_cogs_total_value() );
		if ( 'adjustment' === $scenario ) {
			wc_save_order_items( $order->get_id(), array( 'order_status' => OrderInternalStatus::COMPLETED ) );
			$updated = new WC_Order( $order->get_id() );
			$this->assertEquals( 60, $updated->get_total() );
			$this->assertSame( 55.0, $updated->get_cogs_total_value() );
			// Explicit recalculation uses the current sale total and current product costs.
			$this->assertSame( 66.0, $updated->calculate_cogs_total_value() );
		}
	}

	/**
	 * @testdox A refund missing from the first read prevents a partial edit and is visible again after recovery.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $delete Whether to delete another refund instead of adding a product.
	 */
	public function test_missing_refund_before_edit( bool $delete ): void {
		// Keep admin_init from switching order storage after the test creates refunds.
		delete_option( WC_Install::NEWLY_INSTALLED_OPTION );
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$item_id = $order->add_product( $product, 5 );
		$order->calculate_totals();
		$refund = $this->refund_units( $order, $item_id );
		$other  = $delete ? $this->refund_units( $order, $item_id ) : null;
		$added  = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 10 ) );
		wp_cache_delete( WC_Cache_Helper::get_cache_prefix( 'orders' ) . 'refund_ids' . $order->get_id(), 'orders' );
		wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class )->remove( $refund->get_id() );

		$fail = static fn( $order_class, $type, $id ) => $refund->get_id() === (int) $id ? 'MissingOrderClass' : $order_class;
		add_filter( 'woocommerce_order_class', $fail, 10, 3 );

		$_POST['security'] = wp_create_nonce( 'order-item' );
		if ( $other ) {
			$_POST['refund_id'] = $other->get_id();
			$response           = $this->do_ajax( 'woocommerce_delete_refund' );
		} else {
			$_POST['order_id'] = $order->get_id();
			$_POST['data']     = array(
				array(
					'id'  => $added->get_id(),
					'qty' => 1,
				),
			);
			$response          = $this->do_ajax( 'woocommerce_add_order_item' );
		}
		remove_filter( 'woocommerce_order_class', $fail );
		$updated = new WC_Order( $order->get_id() );
		$this->assertSame( $delete ? 24.0 : 32.0, $updated->get_cogs_total_value() );
		$this->assertFalse( $response['success'] ?? null );
		$this->assertCount( $delete ? 2 : 1, $updated->get_refunds() );
		$this->assertCount( 1, $updated->get_items() );
	}

	/**
	 * @testdox A failed refund lookup reports an error and keeps the recorded cost if the remaining refunds cannot be read.
	 *
	 * @testWith [true]
	 *           [false]
	 *           [false, false]
	 *           [false, false, true]
	 *
	 * @param bool $throws Whether a callback throws while reading the second refund.
	 * @param bool $batch  Whether the second refund is also requested for deletion.
	 * @param bool $query  Whether the HPOS refund query fails before loading the objects.
	 */
	public function test_interrupted_refund_lookup( bool $throws, bool $batch = true, bool $query = false ): void {
		if ( $query && ! Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$this->markTestSkipped( 'Only HPOS uses the orders table query filter.' );
		}
		delete_option( WC_Install::NEWLY_INSTALLED_OPTION );
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$item_id = $order->add_product( $product, 5 );
		$order->calculate_totals();
		$first  = $this->refund_units( $order, $item_id );
		$second = $this->refund_units( $order, $item_id );
		add_action(
			'woocommerce_refund_deleted',
			static function () use ( $second, $throws, $query ) {
				if ( $query ) {
					$fail_query = static function ( $result, $orders ) use ( &$fail_query ) {
						if ( in_array( 'shop_order_refund', (array) $orders->get( 'type' ), true ) ) {
							remove_filter( 'woocommerce_hpos_pre_query', $fail_query );
							throw new Exception( 'Cannot query refunds.' );
						}
						return $result;
					};
					add_filter( 'woocommerce_hpos_pre_query', $fail_query, 10, 2 );
					return;
				}
				wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class )->remove( $second->get_id() );
				$fail_once = static function ( $order_class, $type, $id ) use ( $second, $throws, &$fail_once ) {
					if ( $second->get_id() !== (int) $id ) {
						return $order_class;
					}
					remove_filter( 'woocommerce_order_class', $fail_once );
					if ( $throws ) {
						throw new TypeError( 'Cannot load refund.' );
					}
					return 'MissingOrderClass';
				};
				add_filter( 'woocommerce_order_class', $fail_once, 10, 3 );
			}
		);
		$_POST['security']  = wp_create_nonce( 'order-item' );
		$_POST['refund_id'] = $batch ? array( $first->get_id(), $second->get_id() ) : $first->get_id();
		$response           = $this->do_ajax( 'woocommerce_delete_refund' );
		$this->assertFalse( $response['success'] ?? null );
		$updated = new WC_Order( $order->get_id() );
		$this->assertSame( $batch ? 32.0 : 24.0, $updated->get_cogs_total_value() );
		$this->assertCount( 1, $updated->get_refunds() );
	}

	/**
	 * @testdox A temporary adjustment saved by the product addition hook survives the automatic cost update.
	 *
	 * @testWith ["saved", 53]
	 *           ["partial", 53]
	 *           ["unsaved", 50]
	 *           ["additional", 60]
	 *           ["decimal", 46.3]
	 *           ["refund", 43]
	 *           ["inverse", 103]
	 *           ["passthrough", 103]
	 *           ["retry", 53]
	 *           ["service", 53]
	 *           ["bundle", 73]
	 *           ["float_bundle", 73]
	 *
	 * @param string $scenario Changes made by the extension.
	 * @param float  $expected Expected order cost.
	 */
	public function test_saved_cost_during_addition( string $scenario, float $expected ): void {
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		if ( in_array( $scenario, array( 'inverse', 'passthrough' ), true ) ) {
			add_filter( 'woocommerce_order_item_get_cogs_value', static fn( $value ) => 2 * $value );
			add_filter( 'woocommerce_save_order_item_cogs_value', static fn( $value ) => 'inverse' === $scenario ? $value / 2 : $value );
		}
		if ( 'float_bundle' === $scenario ) {
			remove_filter( 'woocommerce_stock_amount', 'intval' );
			add_filter( 'woocommerce_stock_amount', 'floatval' );
		}
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 10 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$item_id = $order->add_product( $product, 4 );
		$order->calculate_totals();
		if ( 'refund' === $scenario ) {
			$this->refund_units( $order, $item_id );
		}
		if ( 'decimal' === $scenario ) {
			$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 1.1 ) );
		}
		add_action(
			'woocommerce_ajax_order_items_added',
			static function ( $items, $current ) use ( $scenario, $product ) {
				if ( 'retry' === $scenario ) {
					add_filter( 'woocommerce_calculated_order_item_cogs_value', '__return_null' );
					$current->calculate_totals( false );
					remove_filter( 'woocommerce_calculated_order_item_cogs_value', '__return_null' );
				} elseif ( 'bundle' === $scenario || 'float_bundle' === $scenario ) {
					for ( $i = 0; $i < 2; $i++ ) {
						$line = new WC_Order_Item_Product();
						$line->set_product( $product );
						$current->add_item( $line );
					}
				} elseif ( 'service' === $scenario ) {
					$current->add_item( new WC_Order_Item_Product() );
					$current->save();
				}
				$adjust = static fn( $value ) => $value + 3;
				add_filter( 'woocommerce_calculated_order_cogs_value', $adjust );
				if ( 'unsaved' === $scenario ) {
					$current->calculate_cogs_total_value();
				} else {
					$current->calculate_totals( false );
				}
				if ( 'additional' === $scenario ) {
					$current->add_product( $product );
				}
				remove_filter( 'woocommerce_calculated_order_cogs_value', $adjust );
				if ( 'partial' === $scenario ) {
					throw new Exception( 'Interrupted after saving the cost.' );
				}
			},
			10,
			2
		);
		$addition = array(
			'id'  => $product->get_id(),
			'qty' => 'decimal' === $scenario ? 3 : 1,
		);
		if ( 'partial' === $scenario ) {
			$_POST['security'] = wp_create_nonce( 'order-item' );
			$_POST['order_id'] = $order->get_id();
			$_POST['data']     = array( $addition );
			$this->assertFalse( $this->do_ajax( 'woocommerce_add_order_item' )['success'] );
		} else {
			$this->add_items_to_order( $order->get_id(), array( $addition ) );
		}
		$this->assertSame( $expected, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
		if ( in_array( $scenario, array( 'inverse', 'passthrough' ), true ) ) {
			$this->add_items_to_order( $order->get_id(), array( $addition ) );
			$this->assertSame( 123.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
		}
	}

	/**
	 * @testdox A creation hook calculating totals can see the product that has just been saved.
	 */
	public function test_product_creation_hook_totals(): void {
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$order->add_product( $product, 5 );
		$order->calculate_totals();
		add_action(
			'woocommerce_new_order_item',
			static function ( $id, $item ) {
				$item->get_order()->calculate_totals( false );
			},
			10,
			2
		);
		$addition = array(
			'id'  => $product->get_id(),
			'qty' => 1,
		);
		$this->add_items_to_order( $order->get_id(), array( $addition ) );
		$updated = new WC_Order( $order->get_id() );
		$this->assertEquals( 60, $updated->get_total() );
		$this->assertSame( 48.0, $updated->get_cogs_total_value() );
	}

	/**
	 * @testdox An explicit item calculation saved in the product addition hook survives the editor cost update.
	 *
	 * @testWith ["saved", 13]
	 *           ["zero", 0]
	 *           ["created", 13]
	 *           ["created_zero", 0]
	 *           ["before", 23]
	 *           ["bundle", 13]
	 *           ["bundle_saved", 13]
	 *           ["bundle_attached", 13]
	 *           ["bundle_id", 13]
	 *           ["order_save", 13]
	 *           ["order_save_zero", 0]
	 *           ["unsaved", 10]
	 *           ["changed", 20]
	 *           ["inverse", 26]
	 *           ["order_save_inverse", 26]
	 *           ["passthrough", 26]
	 *
	 * @param string $scenario Changes made by the extension.
	 * @param float  $expected Expected added item cost.
	 */
	public function test_saved_line_cost_during_addition( string $scenario, float $expected ): void {
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		if ( in_array( $scenario, array( 'inverse', 'order_save_inverse', 'passthrough' ), true ) ) {
			add_filter( 'woocommerce_order_item_get_cogs_value', static fn( $value ) => 2 * $value );
			add_filter( 'woocommerce_save_order_item_cogs_value', static fn( $value ) => in_array( $scenario, array( 'inverse', 'order_save_inverse' ), true ) ? $value / 2 : $value );
		}
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 10 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$order->add_product( $product, 4 );
		$order->calculate_totals();
		add_action(
			0 === strpos( $scenario, 'created' ) ? 'woocommerce_new_order_item' : 'woocommerce_ajax_add_order_item_meta',
			static function ( $id, $item, $current_order ) use ( $scenario, $product ) {
				if ( 0 === strpos( $scenario, 'bundle' ) ) {
					$item = new WC_Order_Item_Product();
					$item->set_product( $product );
					if ( 'bundle' !== $scenario ) {
						$item->set_order_id( $current_order->get_id() );
					}
					if ( in_array( $scenario, array( 'bundle_attached', 'bundle_id' ), true ) ) {
						$item->save();
						if ( 'bundle_attached' === $scenario ) {
							$current_order->add_item( $item );
						}
					}
				}
				if ( 'before' === $scenario ) {
					$item->set_quantity( 2 );
				}
				$adjust = static fn( $value ) => in_array( $scenario, array( 'zero', 'created_zero', 'order_save_zero' ), true ) ? 0 : $value + 3;
				add_filter( 'woocommerce_calculated_order_item_cogs_value', $adjust );
				$item->calculate_cogs_value();
				remove_filter( 'woocommerce_calculated_order_item_cogs_value', $adjust );
				if ( 'changed' === $scenario ) {
					$item->set_quantity( 2 );
				}
				if ( in_array( $scenario, array( 'bundle_saved', 'bundle_id' ), true ) ) {
					$item->save();
					$current_order->add_item( $item );
				} elseif ( 'bundle' === $scenario ) {
					$current_order->add_item( $item );
					$current_order->save();
				} elseif ( 'unsaved' !== $scenario ) {
					$item->save();
					if ( 0 === strpos( $scenario, 'order_save' ) ) {
						$current_order->update_meta_data( 'bundle_label', 'Gift' );
						$current_order->save();
					}
				}
			},
			10,
			3
		);
		$addition = array(
			'id'  => $product->get_id(),
			'qty' => 1,
		);
		$this->add_items_to_order( $order->get_id(), array( $addition ) );
		$updated = new WC_Order( $order->get_id() );
		$lines   = $updated->get_items();
		$this->assertSame( in_array( $scenario, array( 'inverse', 'order_save_inverse' ), true ) ? 13.0 : $expected, end( $lines )->get_cogs_value( 'edit' ) );
		$this->assertSame( $order->get_cogs_total_value() + $expected + ( 0 === strpos( $scenario, 'bundle' ) ? 10 : 0 ), $updated->get_cogs_total_value() );
	}

	/**
	 * @testdox A second successful read cannot validate a calculation that omitted a refund.
	 */
	public function test_transient_refund_failure_in_explicit_addition(): void {
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$item_id = $order->add_product( $product, 5 );
		$order->calculate_totals();
		$lines = $this->refund_units( $order, $item_id )->get_items();
		$id    = reset( $lines )->get_id();
		add_action(
			'woocommerce_ajax_order_items_added',
			static function ( $items, $current ) use ( $id ) {
				$fail = static function ( $cost, $line ) use ( $id ) {
					static $failed = false;
					if ( ! $failed && $line->get_id() === $id ) {
						$failed = true;
						throw new Exception( 'Unreadable refund.' );
					}
					return $cost;
				};
				add_filter( 'woocommerce_load_order_item_cogs_value', $fail, 10, 2 );
				$current->calculate_totals( false );
				remove_filter( 'woocommerce_load_order_item_cogs_value', $fail );
			},
			10,
			2
		);
		$addition = array(
			'id'  => $product->get_id(),
			'qty' => 1,
		);
		$this->add_items_to_order( $order->get_id(), array( $addition ) );
		$this->assertSame( 40.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox A refund read failure during an explicit calculation reports an incomplete editor save.
	 */
	public function test_nested_cost_calculation_with_unreadable_refund(): void {
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$item_id = $order->add_product( $product, 5 );
		$order->calculate_totals();
		$lines = $this->refund_units( $order, $item_id )->get_items();
		$id    = reset( $lines )->get_id();
		add_action(
			'woocommerce_order_before_calculate_totals',
			static function ( $and_taxes, $current ) use ( $id ) {
				add_filter(
					'woocommerce_load_order_item_cogs_value',
					static function ( $cost, $line ) use ( $id ) {
						if ( $line->get_id() === $id ) {
							throw new Exception( 'Unreadable refund.' );
						}
						return $cost;
					},
					10,
					2
				);
				$current->calculate_cogs_total_value();
			},
			10,
			2
		);
		$this->assertFalse( wc_save_order_items( $order->get_id(), array( 'order_status' => OrderInternalStatus::COMPLETED ), true ) );
		$this->assertSame( 32.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox The editor reports a deleted new product or a refund that becomes unreadable during cost calculation.
	 *
	 * @testWith [false]
	 *           [true]
	 *
	 * @param bool $refund Whether a refund becomes unreadable instead of the added product.
	 */
	public function test_incomplete_cost_during_addition( bool $refund ): void {
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$other   = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 10 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$item_id = $order->add_product( $product, 5 );
		$order->calculate_totals();
		if ( $refund ) {
			$lines = $this->refund_units( $order, $item_id )->get_items();
			$id    = reset( $lines )->get_id();
			$fail  = static function ( $cost, $line ) use ( $id ) {
				if ( $line->get_id() === $id ) {
					throw new Exception( 'Unreadable refund.' );
				}
				return $cost;
			};
			add_filter(
				'woocommerce_calculated_order_item_cogs_value',
				static function ( $cost ) use ( $fail ) {
					add_filter( 'woocommerce_load_order_item_cogs_value', $fail, 10, 2 );
					return $cost;
				}
			);
		} else {
			add_action( 'woocommerce_ajax_order_items_added', static fn() => $other->delete( true ) );
		}
		$_POST['security'] = wp_create_nonce( 'order-item' );
		$_POST['order_id'] = $order->get_id();
		$_POST['data']     = array(
			array(
				'id'  => $other->get_id(),
				'qty' => 1,
			),
		);

		$response = $this->do_ajax( 'woocommerce_add_order_item' );
		$updated  = new WC_Order( $order->get_id() );
		$this->assertSame( $refund ? 32.0 : 40.0, $updated->get_cogs_total_value() );
		$this->assertFalse( $response['success'] ?? null );
		$this->assertTrue( $response['data']['reload_items'] ?? false );
	}

	/**
	 * @testdox A failed read of an existing product cannot make the new product the entire order cost.
	 *
	 * @testWith [false]
	 *           [true]
	 *           [true, true]
	 *
	 * @param bool $late   Whether the read starts failing after the new product is saved.
	 * @param bool $coupon Whether tax-inclusive coupon processing would recalculate taxes.
	 */
	public function test_editor_unreadable_line_during_addition( bool $late, bool $coupon = false ): void {
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		if ( $coupon ) {
			update_option( 'woocommerce_calc_taxes', 'yes' );
			update_option( 'woocommerce_prices_include_tax', 'yes' );
			WC_Tax::_insert_tax_rate( array( 'tax_rate' => '10.0000' ) );
		}
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$item_id = $order->add_product( $product, 5 );
		$order->calculate_totals();
		if ( $coupon ) {
			WC_Helper_Coupon::create_coupon( 'discount', array( 'coupon_amount' => '10' ) );
			$order->apply_coupon( 'discount' );
			$this->assertGreaterThan( 0, $order->get_cart_tax() );
		}
		$product->set_cogs_value( 10 );
		$product->save();
		$fail = static function ( $cost, $line ) use ( $item_id ) {
			if ( $line->get_id() === $item_id ) {
				throw new Exception( 'Unreadable cost.' );
			}
			return $cost;
		};
		if ( $late ) {
			add_action( 'woocommerce_ajax_order_items_added', static fn() => add_filter( 'woocommerce_load_order_item_cogs_value', $fail, 10, 2 ) );
		} else {
			add_filter( 'woocommerce_load_order_item_cogs_value', $fail, 10, 2 );
		}
		$_POST['security'] = wp_create_nonce( 'order-item' );
		$_POST['order_id'] = $order->get_id();
		$_POST['data']     = array(
			array(
				'id'  => $product->get_id(),
				'qty' => 1,
			),
		);

		$response = $this->do_ajax( 'woocommerce_add_order_item' );
		remove_filter( 'woocommerce_load_order_item_cogs_value', $fail );
		$updated = new WC_Order( $order->get_id() );
		$this->assertSame( $order->get_cart_tax(), $updated->get_cart_tax() );
		$this->assertSame( 40.0, $updated->get_cogs_total_value() );
		$this->assertFalse( $response['success'] ?? null );
		$this->assertCount( $late ? 2 : 1, $updated->get_items() );
	}

	/**
	 * @testdox An editor error after a new field is saved requires fresh metadata IDs before retrying.
	 *
	 * @testWith ["save_order_items"]
	 *           ["add_order_item"]
	 *           ["save_order_items", true]
	 *           ["add_order_item", true]
	 *
	 * @param string $action     Editor operation.
	 * @param bool   $unreadable Whether loading the line fails before saving anything.
	 */
	public function test_reload_after_saved_item_meta( string $action, bool $unreadable = false ): void {
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$item_id = $order->add_product( $product, 5 );
		$order->calculate_totals();
		if ( $unreadable ) {
			add_filter(
				'woocommerce_load_order_item_cogs_value',
				static function () {
					throw new Exception( 'Cannot load the item.' );
				}
			);
		} else {
			add_filter( 'woocommerce_calculated_order_item_cogs_value', '__return_null' );
		}
		$_POST['security'] = wp_create_nonce( 'order-item' );
		$_POST['order_id'] = $order->get_id();
		// phpcs:disable WordPress.DB.SlowDBQuery -- The order editor submits these form fields.
		$_POST['items'] = http_build_query(
			array(
				'order_item_id' => array( $item_id ),
				'meta_key'      => array( $item_id => array( 'new-1' => 'Label' ) ),
				'meta_value'    => array( $item_id => array( 'new-1' => 'Gift' ) ),
			)
		);
		// phpcs:enable WordPress.DB.SlowDBQuery

		$response = $this->do_ajax( 'woocommerce_' . $action );
		$this->assertFalse( $response['success'] ?? null );
		$this->assertSame( $unreadable ? array() : array( 'Gift' ), wc_get_order_item_meta( $item_id, 'Label', false ) );
		$this->assertSame( ! $unreadable, $response['data']['reload_items'] ?? false );
	}

	/**
	 * @testdox A failed addition updates costs for persisted products without redistributing coupons or changing the amount paid.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $partial Whether a product was added before validation failed.
	 */
	public function test_editor_partial_addition_reload( bool $partial ): void {
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product(
			true,
			array(
				'regular_price' => '20',
				'cogs_value'    => 8,
			)
		);
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$item_id = $order->add_product( $product, 1 );
		$order->calculate_totals();
		WC_Helper_Coupon::create_coupon( 'discount', array( 'coupon_amount' => '10' ) );
		$order->apply_coupon( 'discount' );
		$this->assertEquals( 10, $order->get_total() );

		$_POST['security'] = wp_create_nonce( 'order-item' );
		$_POST['order_id'] = $order->get_id();
		$_POST['data']     = array();
		if ( $partial ) {
			$_POST['data'][] = array(
				'id'  => $product->get_id(),
				'qty' => 1,
			);
		}
		$_POST['data'][] = array(
			'id'  => PHP_INT_MAX,
			'qty' => 1,
		);

		$response = $this->do_ajax( 'woocommerce_add_order_item' );
		$this->assertFalse( $response['success'] ?? null );
		$saved = new WC_Order( $order->get_id() );
		$this->assertEquals( 10, ( new WC_Order_Item_Product( $item_id ) )->get_total() );
		$this->assertEquals( 10, $saved->get_total() );
		$this->assertEquals( 10, $saved->get_discount_total() );
		$this->assertEquals( 8, $saved->get_cogs_total_value() );
		$this->assertSame( $partial, $response['data']['reload_items'] ?? false );
	}

	/**
	 * @testdox A failed order write cannot apply an old calculation to a new configuration on the next Update.
	 */
	public function test_editor_does_not_replay_failed_cost_write(): void {
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$id      = $order->add_product( $product, 5 );
		$order->calculate_totals();
		$fail = static function () use ( $id ) {
			wc_update_order_item_meta( $id, 'Finish', 'Gloss' );
			throw new Exception( 'Cannot write order.' );
		};
		add_action( 'woocommerce_before_order_object_save', $fail );
		$_POST['security'] = wp_create_nonce( 'order-item' );
		$_POST['order_id'] = $order->get_id();
		$_POST['data']     = array(
			array(
				'id'  => $product->get_id(),
				'qty' => 1,
			),
		);
		try {
			$response = $this->do_ajax( 'woocommerce_add_order_item' );
		} finally {
			remove_action( 'woocommerce_before_order_object_save', $fail );
		}
		$this->assertFalse( $response['success'] );
		$this->assertSame( 'Gloss', wc_get_order_item_meta( $id, 'Finish', true ) );
		wc_save_order_items( $order->get_id(), array(), true );
		$saved = new WC_Order( $order->get_id() );
		$this->assertCount( 2, $saved->get_items() );
		$this->assertEquals( 60, $saved->get_total() );
		$this->assertSame( 40.0, $saved->get_cogs_total_value() );
	}

	/**
	 * @testdox The editor reports a failed cost save after the underlying item change has persisted.
	 *
	 * @testWith ["add_order_item", "coupon_import"]
	 *           ["add_order_item", "save"]
	 *           ["delete_refund", "save"]
	 *           ["delete_refund", "reload"]
	 *           ["delete_refund", "load"]
	 *           ["delete_refund", "parent"]
	 *           ["delete_refund", "snapshot"]
	 *           ["add_order_item", "throw"]
	 *           ["add_order_item", "explicit"]
	 *           ["add_order_item", "null"]
	 *           ["add_order_item", "coupon"]
	 *           ["add_order_item", "coupon_throw"]
	 *           ["add_order_item", "coupon_order_throw"]
	 *           ["add_order_item", "type_error"]
	 *           ["add_order_item", "service_error"]
	 *           ["add_order_item", "item_save"]
	 *           ["add_order_item", "unavailable"]
	 *           ["add_order_item", "explicit_unavailable"]
	 *           ["add_order_item", "changed_quantity"]
	 *           ["add_order_item", "coupon_quantity"]
	 *
	 * @param string $action Order editor action.
	 * @param string $error  Failure during save or calculation.
	 */
	public function test_editor_reports_failed_cost_save( string $action, string $error ): void {
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = new WC_Order();
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();
		$item_id = $order->add_product( $product, 5 );
		$order->calculate_totals();

		$_POST['security'] = wp_create_nonce( 'order-item' );
		if ( 'delete_refund' === $action ) {
			$_POST['refund_id'] = $this->refund_units( $order, $item_id )->get_id();
		} else {
			$_POST['order_id'] = $order->get_id();
			$_POST['data']     = array(
				array(
					'id'  => $product->get_id(),
					'qty' => 1,
				),
			);
		}
		if ( 'explicit' === $error ) {
			$calculate = static function ( $taxes, $current ) {
				$current->calculate_cogs_total_value();
			};
			add_action( 'woocommerce_order_before_calculate_totals', $calculate, 10, 2 );
		}
		if ( 'service_error' === $error ) {
			add_action(
				'woocommerce_ajax_order_items_added',
				static function ( $items, $current_order ) {
					$current_order->add_item( new WC_Order_Item_Product() );
					$current_order->save();
				},
				10,
				2
			);
		}
		$with_coupon = 'explicit' === $error || 0 === strpos( $error, 'coupon' );
		if ( $with_coupon ) {
			if ( 'coupon_import' === $error ) {
				update_option( 'woocommerce_calc_taxes', 'yes' );
				update_option( 'woocommerce_prices_include_tax', 'no' );
				WC_Tax::_insert_tax_rate( array( 'tax_rate' => '10.0000' ) );
			}
			WC_Helper_Coupon::create_coupon( 'discount', array( 'coupon_amount' => '10' ) );
			$order->apply_coupon( 'discount' );
			if ( 'coupon_import' === $error ) {
				$this->assertEquals( 4, $order->get_cart_tax() );
				$line = $order->get_item( $item_id );
				$line->set_taxes( array() );
				$line->save();
			}
		}
		if ( 'null' === $error || 'item_save' === $error ) {
			$_POST['data'][] = array(
				'id'  => $product->get_id(),
				'qty' => 2,
			);
		}
		$hook = 'save' === $error ? 'woocommerce_before_order_object_save' : 'woocommerce_calculated_order_item_cogs_value';
		if ( 'coupon_order_throw' === $error ) {
			$hook = 'woocommerce_calculated_order_cogs_value';
		} elseif ( 'item_save' === $error ) {
			$hook = 'woocommerce_before_order_item_object_save';
		}
		$failure = static function ( $value, $item ) use ( $error ) {
			if ( 'service_error' === $error && $item->get_product_id() ) {
				return $value;
			}
			if ( 'item_save' === $error && 8.0 !== $value->get_cogs_value() ) {
				return;
			}
			if ( 'null' === $error && 2 === $item->get_quantity() ) {
				return $value;
			}
			if ( 'null' === $error || 'coupon' === $error || 'coupon_import' === $error ) {
				return null;
			}
			if ( 'type_error' === $error ) {
				throw new TypeError( 'Cannot save cost.' );
			}
			throw new Exception( 'Cannot save cost.' );
		};
		if ( in_array( $error, array( 'changed_quantity', 'coupon_quantity' ), true ) ) {
			add_action(
				'woocommerce_ajax_order_items_added',
				static function ( $items ) {
					$item = reset( $items );
					$item->calculate_cogs_value();
					$item->set_quantity( 2 );
					$item->save();
				}
			);
			$failure = static fn( $value, $line ) => 2 === $line->get_quantity() ? null : $value;
			add_filter( $hook, $failure, 10, 2 );
		} elseif ( 'unavailable' === $error || 'explicit_unavailable' === $error ) {
			if ( 'explicit_unavailable' === $error ) {
				add_action( 'woocommerce_ajax_order_items_added', static fn( $items, $current ) => $current->calculate_totals( false ), 10, 2 );
			}
			$hook    = 'woocommerce_order_item_product';
			$failure = static fn( $value, $line ) => $line->get_id() === $item_id ? $value : false;
			add_filter( $hook, $failure, 10, 2 );
		} elseif ( 'snapshot' === $error ) {
			$hook    = 'woocommerce_order_has_status';
			$failure = static function () {
				throw new TypeError( 'Cannot read order status.' );
			};
			add_filter( $hook, $failure );
		} elseif ( in_array( $error, array( 'load', 'parent', 'reload' ), true ) ) {
			$hook           = 'woocommerce_order_class';
			$failure        = static function ( $order_class, $type, $id ) use ( $order ) {
				return $order->get_id() === (int) $id ? 'MissingOrderClass' : $order_class;
			};
			$disable_parent = static function () use ( $hook, $failure, $order ) {
				wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class )->remove( $order->get_id() );
				add_filter( $hook, $failure, 100, 3 );
			};
			if ( 'load' === $error ) {
				add_action( 'wp_ajax_woocommerce_delete_refund', $disable_parent, 1 );
			} elseif ( 'parent' === $error ) {
				add_action(
					'wp_ajax_woocommerce_delete_refund',
					static function () use ( $disable_parent ) {
						add_filter(
							'woocommerce_order_refund_get_parent_id',
							static function ( $id ) use ( $disable_parent ) {
								$disable_parent();
								return $id;
							}
						);
					},
					1
				);
			} else {
				add_action( 'woocommerce_refund_deleted', $disable_parent );
			}
		} else {
			add_action( $hook, $failure, 10, 2 );
		}
		$before   = did_action( 'woocommerce_order_before_calculate_totals' );
		$response = $this->do_ajax( 'woocommerce_' . $action );
		remove_action( $hook, $failure, isset( $disable_parent ) ? 100 : 10 );
		if ( isset( $calculate ) ) {
			remove_action( 'woocommerce_order_before_calculate_totals', $calculate );
		}
		if ( in_array( $error, array( 'load', 'parent', 'snapshot' ), true ) ) {
			$this->assertFalse( $response['success'] ?? null );
			$this->assertCount( 1, ( new WC_Order( $order->get_id() ) )->get_refunds() );
			return;
		}
		$this->assertFalse( $response['success'] ?? null );
		if ( 'add_order_item' === $action ) {
			$this->assertTrue( $response['data']['reload_items'] ?? false );
		}
		if ( $with_coupon ) {
			$this->assertSame( $before + 1, did_action( 'woocommerce_order_before_calculate_totals' ) );
			$this->assertEquals( 'coupon_import' === $error ? 55 : 50, ( new WC_Order( $order->get_id() ) )->get_total() );
		}
		if ( 'null' === $error || 'item_save' === $error ) {
			$lines = ( new WC_Order( $order->get_id() ) )->get_items();
			$this->assertSame( 0.0, end( $lines )->get_cogs_value() );
		}
		if ( 'null' === $error ) {
			$this->assertEquals( 50, ( new WC_Order( $order->get_id() ) )->get_total() );
			$this->assertStringNotContainsString( 'totals could not be saved', $response['data']['error'] );
		}
		$this->assertStringContainsString( 'cost', $response['data']['error'] );
		$this->assertStringNotContainsString( 'Cannot save cost.', $response['data']['error'] );

		$product->set_cogs_value( 12 );
		$product->save();
		wc_save_order_items( $order->get_id(), array( 'order_status' => OrderInternalStatus::COMPLETED ) );
		// The order can reach storage before a line save fails. An unchanged Update never replays either write.
		$original = 'delete_refund' === $action ? 32.0 : 40.0;
		$this->assertSame( 'item_save' === $error ? 64.0 : $original, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox A repriced standard refund and a custom refund retain their combined deduction on Update.
	 *
	 * @testWith [1]
	 *           [2]
	 *
	 * @param int $standard_refunds Number of refunds at the old unit cost.
	 */
	public function test_update_with_mixed_refund_costs( int $standard_refunds ): void {
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = new WC_Order();
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();
		$item_id = $order->add_product( $product, 5 );
		$order->calculate_totals();
		for ( $i = 0; $i < $standard_refunds; $i++ ) {
			$this->refund_units( $order, $item_id );
		}
		$product->set_cogs_value( 10 );
		$product->save();
		$custom = static function ( $value, $item ) {
			return -2 === $item->get_quantity() ? -6 : $value;
		};
		add_filter( 'woocommerce_calculated_order_item_cogs_value', $custom, 10, 2 );
		$second = $this->refund_units( $order, $item_id, 2 );
		remove_filter( 'woocommerce_calculated_order_item_cogs_value', $custom );

		add_filter( 'woocommerce_calculated_order_cogs_value', 'floatval' );
		wc_save_order_items( $order->get_id(), array( 'order_status' => OrderInternalStatus::COMPLETED ) );
		$this->assertSame( 44.0 - 10 * $standard_refunds, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );

		$this->_setRole( 'administrator' );
		$_POST['security']  = wp_create_nonce( 'order-item' );
		$_POST['refund_id'] = $second->get_id();
		$this->do_ajax( 'woocommerce_delete_refund' );
		$this->assertSame( 50.0 - 10 * $standard_refunds, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox Deleting a repriced standard refund keeps two zero-cost refunds, including on older orders.
	 *
	 * @testWith [false]
	 *           [true]
	 *
	 * @param bool $legacy Whether the order predates stored refund deductions.
	 */
	public function test_delete_standard_refund_with_multiple_custom_refunds( bool $legacy ): void {
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$item_id = $order->add_product( $product, 10 );
		$order->calculate_totals();
		$this->refund_units( $order, $item_id );
		$standard = $this->refund_units( $order, $item_id );
		$product->set_cogs_value( 10 );
		$product->save();
		add_filter(
			'woocommerce_calculated_order_item_cogs_value',
			static function ( $value, $item ) {
				return -2 === $item->get_quantity() ? 0 : $value;
			},
			10,
			2
		);
		$first  = $this->refund_units( $order, $item_id, 2 );
		$second = $this->refund_units( $order, $item_id, 2 );
		$order  = new WC_Order( $order->get_id() );
		$this->assertSame( 80.0, $order->get_cogs_total_value() );
		$this->assertCount( 2, $order->get_meta( OrderItemCostInputs::REFUND_COSTS_META_KEY ) );
		if ( $legacy ) {
			$order->delete_meta_data( OrderItemCostInputs::REFUND_COSTS_META_KEY );
			$order->save();
		}

		$_POST['security']  = wp_create_nonce( 'order-item' );
		$_POST['refund_id'] = $standard->get_id();
		$this->do_ajax( 'woocommerce_delete_refund' );
		$this->assertSame( 90.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
		foreach ( array( $first, $second ) as $refund ) {
			$_POST['refund_id'] = $refund->get_id();
			$this->do_ajax( 'woocommerce_delete_refund' );
		}
		$order = new WC_Order( $order->get_id() );
		$this->assertSame( 90.0, $order->get_cogs_total_value() );
		$this->assertFalse( $order->meta_exists( OrderItemCostInputs::REFUND_COSTS_META_KEY ) );
	}

	/**
	 * @testdox Standard refunds follow the repriced sale when saving edits or a hook updates its cost.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $add Add a product while changing quantity.
	 */
	public function test_refund_follows_repriced_sale( bool $add ): void {
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = new WC_Order();
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();
		$item_id = $order->add_product( $product, 5 );
		$order->calculate_totals();
		$this->refund_units( $order, $item_id );
		$product->set_cogs_value( 10 );
		$product->save();
		$form = array( 'order_item_id' => array( $item_id ) );
		if ( $add ) {
			$form['order_item_qty'] = array( $item_id => '3' );
			$_POST['items']         = http_build_query( $form );
			$_POST['order_id']      = $order->get_id();
			$_POST['security']      = wp_create_nonce( 'order-item' );
			$_POST['data']          = array(
				array(
					'id'  => $product->get_id(),
					'qty' => 1,
				),
			);
			$this->do_ajax( 'woocommerce_add_order_item' );
		} else {
			add_action(
				'woocommerce_before_save_order_item',
				static function ( $item ) {
					$item->calculate_cogs_value();
				}
			);
			$form['order_status'] = OrderInternalStatus::COMPLETED;
			wc_save_order_items( $order->get_id(), $form );
		}
		$this->assertSame( $add ? 30.0 : 50.0, ( new WC_Order_Item_Product( $item_id ) )->get_cogs_value() );
		$this->assertSame( $add ? 30.0 : 40.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox Replacing a product on a sale does not transfer its new cost to the old product's refund.
	 *
	 * @testWith [false]
	 *           [true]
	 *
	 * @param bool $deleted Whether both products were removed from the catalog.
	 */
	public function test_refund_cost_after_replacing_product( bool $deleted ): void {
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		$product     = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$replacement = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 20 ) );
		$order       = new WC_Order();
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();
		$item_id = $order->add_product( $product, 5 );
		$order->calculate_totals();
		$this->refund_units( $order, $item_id );
		$item = new WC_Order_Item_Product( $item_id );
		$item->set_product( $replacement );
		$item->calculate_cogs_value();
		$item->save();
		if ( $deleted ) {
			$product->delete( true );
			$replacement->delete( true );
			$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		}

		$this->add_items_to_order(
			$order->get_id(),
			array(
				array(
					'id'  => $product->get_id(),
					'qty' => 1,
				),
			)
		);
		$this->assertSame( 100.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox Rebuilding costs uses the sale's unit cost for standard refunds and keeps custom refund costs.
	 *
	 * @testWith ["add", null, 52]
	 *           ["subclass", null, 52]
	 *           ["subclass", -3, 59]
	 *           ["adjusted", null, 54]
	 *           ["delete", null, 40]
	 *           ["add", 0, 62]
	 *           ["delete", -3, 47]
	 *
	 * @param string     $action      Order editor action.
	 * @param float|null $custom_cost An extension's cost for the remaining refund, or null for Core.
	 * @param float      $expected    Expected cost of the order.
	 */
	public function test_editor_uses_recorded_costs_for_remaining_refund( string $action, ?float $custom_cost, float $expected ): void {
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		if ( 'subclass' === $action ) {
			$extended = new class() extends WC_Order_Item_Product {};
			add_filter(
				'woocommerce_get_order_item_classname',
				static function ( $classname ) use ( $extended ) {
					return WC_Order_Item_Product::class === $classname ? get_class( $extended ) : $classname;
				}
			);
		}
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = new WC_Order();
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();
		$item_id = $order->add_product( $product, 5 );
		$order->calculate_totals();
		if ( 'adjusted' === $action ) {
			add_filter(
				'woocommerce_calculated_order_cogs_value',
				static function ( $value ) {
					return $value + 2;
				}
			);
		}
		$adjust_cost = static function ( $value, $item ) use ( $custom_cost ) {
			return null !== $custom_cost && $item->get_meta( '_refunded_item_id' ) ? $custom_cost : $value;
		};
		add_filter( 'woocommerce_calculated_order_item_cogs_value', $adjust_cost, 10, 2 );
		$this->refund_units( $order, $item_id );
		$product->set_cogs_value( 10 );
		$product->save();
		$order = new WC_Order( $order->get_id() );
		$order->calculate_totals();
		$refund = 'delete' === $action ? $this->refund_units( $order, $item_id ) : null;
		$product->set_cogs_value( 12 );
		$product->save();

		remove_filter( 'woocommerce_calculated_order_item_cogs_value', $adjust_cost );
		if ( null === $custom_cost ) {
			add_filter( 'woocommerce_order_get_items', 'array_values' );
		}
		if ( 'delete' === $action ) {
			$this->assertInstanceOf( WC_Order_Refund::class, $refund );
			$_POST['security']  = wp_create_nonce( 'order-item' );
			$_POST['refund_id'] = $refund->get_id();
			$this->do_ajax( 'woocommerce_delete_refund' );
		} else {
			$this->add_items_to_order(
				$order->get_id(),
				array(
					array(
						'id'  => $product->get_id(),
						'qty' => 1,
					),
				)
			);
		}
		$this->assertSame( $expected, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
		$this->assertSame( 50.0, ( new WC_Order_Item_Product( $item_id ) )->get_cogs_value() );
	}

	/**
	 * @testdox Refund errors expose the retained refund and warn that the gateway already returned the payment.
	 */
	public function test_refund_line_items_preserves_post_payment_error(): void {
		$this->_setRole( 'administrator' );
		$order = wc_create_order();
		$order->set_total( 100 );
		$order->set_payment_method( 'issue_71705' );
		$order->save();

		$gateway           = $this->getMockBuilder( WC_Payment_Gateway::class )->disableOriginalConstructor()->onlyMethods( array( 'supports', 'process_refund' ) )->getMock();
		$gateway->id       = 'issue_71705';
		$controller        = WC_Payment_Gateways::instance();
		$original_gateways = $controller->payment_gateways();

		$controller->payment_gateways[ $gateway->id ] = $gateway;
		$gateway->method( 'supports' )->willReturn( true );
		$gateway->expects( $this->once() )->method( 'process_refund' )->willReturn( true );
		$failure = static function () {
			throw new Exception( 'Notification service failed' );
		};
		add_action( 'woocommerce_order_partially_refunded', $failure );

		$_POST['security']             = wp_create_nonce( 'order-item' );
		$_POST['order_id']             = $order->get_id();
		$_POST['refund_amount']        = '25';
		$_POST['refunded_amount']      = '0';
		$_POST['line_item_qtys']       = '{}';
		$_POST['line_item_totals']     = '{}';
		$_POST['line_item_tax_totals'] = '{}';
		$_POST['api_refund']           = 'true';
		try {
			$response = $this->do_ajax( 'woocommerce_refund_line_items' );
		} finally {
			remove_action( 'woocommerce_order_partially_refunded', $failure );
			$controller->payment_gateways = $original_gateways;
		}

		$this->assertFalse( $response['success'] );
		$this->assertSame( 'woocommerce_refund_post_payment_error', $response['data']['code'] );
		$this->assertTrue( $response['data']['refunded_payment'] );
		$refunds = wc_get_order( $order->get_id() )->get_refunds();
		$this->assertCount( 1, $refunds );
		$this->assertSame( $refunds[0]->get_id(), $response['data']['refund_id'] );
		$this->assertStringContainsString( 'Do not refund again.', $response['data']['error'] );
	}

	/**
	 * Taxonomy that stores custom shipping providers.
	 */
	private const PROVIDER_TAXONOMY = 'wc_fulfillment_shipping_provider';

	/**
	 * Sets up the test fixture.
	 */
	public function set_up() {
		parent::set_up();

		// The WP AJAX test case removes these before the class runs, but mixed
		// test sequences can re-add core admin hooks before individual tests.
		remove_action( 'admin_init', '_maybe_update_core' );
		remove_action( 'admin_init', '_maybe_update_plugins' );
		remove_action( 'admin_init', '_maybe_update_themes' );
	}

	/**
	 * @testdox Should return a rendered page of notes with pagination for an order editor.
	 */
	public function test_get_order_notes_page(): void {
		$this->_setRole( 'administrator' );
		$order = wc_create_order();
		for ( $i = 1; $i <= 11; $i++ ) {
			$order->add_order_note( 'Pagination note ' . $i );
		}

		$_POST['security'] = wp_create_nonce( 'get-order-notes' );
		$_POST['order_id'] = $order->get_id();
		$_POST['page']     = 2;

		$response = $this->do_ajax( 'woocommerce_get_order_notes' );

		$this->assertTrue( $response['success'], 'An order editor should be able to load notes.' );
		$this->assertStringContainsString( 'Pagination note 1</p>', $response['data']['html'], 'The second page should contain the oldest note.' );
		$this->assertStringNotContainsString( 'Pagination note 2</p>', $response['data']['html'], 'The response should not contain notes from the first page.' );
		$this->assertStringContainsString( '1 of 11 notes', $response['data']['html'], 'The count should reflect the current page.' );
		$this->assertStringContainsString( 'data-page="2"', $response['data']['html'], 'The response should identify the current page.' );
	}

	/**
	 * @testdox Should deny access to order notes to a customer with a valid nonce.
	 */
	public function test_get_order_notes_denies_customer(): void {
		$this->_setRole( 'customer' );
		$order = wc_create_order();
		$order->add_order_note( 'Private order note' );
		$_POST['security'] = wp_create_nonce( 'get-order-notes' );
		$_POST['order_id'] = $order->get_id();

		$response = $this->do_ajax( 'woocommerce_get_order_notes' );

		$this->assertFalse( $response['success'], 'Customers must not be able to read private notes.' );
		$this->assertEmpty( $response['data'], 'An unauthorized response must not disclose note content.' );
	}

	/**
	 * @testdox Should reject a request for order notes without a valid nonce.
	 */
	public function test_get_order_notes_requires_nonce(): void {
		$this->_setRole( 'administrator' );
		$_POST['order_id'] = wc_create_order()->get_id();
		$_POST['security'] = 'invalid';

		$response = $this->do_ajax( 'woocommerce_get_order_notes' );

		$this->assertNotTrue( $response['success'] ?? false, 'A request with an invalid nonce must not succeed.' );
	}

	/**
	 * @testdox Should paginate item mutation notes only when the request opts in.
	 * @param string $action AJAX action without the WooCommerce prefix.
	 * @param bool   $paginate Whether to request paginated notes.
	 * @testWith ["add_order_item", false]
	 *           ["add_order_item", true]
	 *           ["remove_order_coupon", false]
	 *           ["remove_order_coupon", true]
	 *           ["remove_order_item", false]
	 *           ["remove_order_item", true]
	 *           ["save_order_items", false]
	 *           ["save_order_items", true]
	 */
	public function test_order_item_notes_pagination_is_opt_in( string $action, bool $paginate ): void {
		$this->_setRole( 'administrator' );
		$order   = wc_create_order();
		$product = WC_Helper_Product::create_simple_product();
		$item_id = $order->add_product( $product );
		for ( $i = 1; $i <= 11; $i++ ) {
			$order->add_order_note( 'Compatibility note ' . $i );
		}

		$_POST['order_id'] = $order->get_id();
		$_POST['security'] = wp_create_nonce( 'order-item' );
		unset( $_POST['paginate_notes'] );
		if ( $paginate ) {
			$_POST['paginate_notes'] = true;
		}

		switch ( $action ) {
			case 'add_order_item':
				$_POST['data'] = array(
					array(
						'id'  => $product->get_id(),
						'qty' => 1,
					),
				);
				break;
			case 'remove_order_coupon':
				$coupon = new WC_Coupon();
				$coupon->set_code( 'notes-pagination' );
				$coupon->save();
				$order->apply_coupon( $coupon );
				$_POST['coupon'] = $coupon->get_code();
				break;
			case 'remove_order_item':
				$_POST['order_item_ids'] = array( $item_id );
				break;
			case 'save_order_items':
				$_POST['items'] = '';
				break;
		}

		$response = $this->run_order_item_action( $action );

		$this->assertTrue( $response['success'], 'The order item mutation should succeed.' );
		$html = $response['data']['notes_html'];
		$this->assertStringContainsString( 'Compatibility note 11</p>', $html, 'The newest fixture note should be included.' );
		if ( $paginate ) {
			$this->assertSame( 10, substr_count( $html, '<li rel=' ), 'An opted-in response should contain one page of notes.' );
			$this->assertStringNotContainsString( 'Compatibility note 1</p>', $html, 'An opted-in response should omit the oldest note.' );
		} else {
			$this->assertStringContainsString( 'Compatibility note 1</p>', $html, 'Legacy requests should receive the oldest note too.' );
		}
	}

	/**
	 * Run an order item request without letting the endpoint catch the AJAX response.
	 *
	 * @param string $action Order item action without the WooCommerce prefix.
	 * @return array Decoded response.
	 */
	private function run_order_item_action( string $action ): array {
		// An Error bypasses endpoint catch blocks, matching wp_die() exiting a real request.
		$stop_request = new Error( 'AJAX response sent.' );
		$die_handler  = function () use ( $stop_request ) {
			return function () use ( $stop_request ) {
				$this->_last_response .= ob_get_clean();
				throw $stop_request;
			};
		};
		add_filter( 'wp_die_ajax_handler', $die_handler, PHP_INT_MAX );
		try {
			$this->do_ajax( 'woocommerce_' . $action );
		} catch ( Error $error ) {
			if ( $error !== $stop_request ) {
				throw $error;
			}
		} finally {
			remove_filter( 'wp_die_ajax_handler', $die_handler, PHP_INT_MAX );
		}
		$response             = json_decode( $this->_last_response, true );
		$this->_last_response = false;
		return $response;
	}

	/**
	 * @testdox Filtering costs does not add parent order reads when the editor restores stock for removed lines.
	 *
	 * @testWith ["woocommerce_load_order_item_cogs_value"]
	 *           ["woocommerce_order_item_get_cogs_value"]
	 *
	 * @param string $hook Filter transforming line costs.
	 */
	public function test_ajax_stock_removal_filtered_cost_parent_reads( string $hook ): void {
		$this->_setRole( 'administrator' );
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 20 );
		$product->save();
		$reads = array();
		foreach ( array( false, true ) as $filtered ) {
			$order = wc_create_order( array( 'status' => OrderStatus::PROCESSING ) );
			for ( $i = 0; $i < 3; ++$i ) {
				$order->add_product( $product );
			}
			$order->calculate_totals();
			wc_reduce_stock_levels( $order );
			$this->assertSame( 17, wc_get_product( $product->get_id() )->get_stock_quantity() );
			if ( $filtered ) {
				add_filter( $hook, static fn( $cost ) => $cost * 2 );
			}
			$_POST['order_id']       = $order->get_id();
			$_POST['security']       = wp_create_nonce( 'order-item' );
			$_POST['order_item_ids'] = array_keys( $order->get_items() );
			$before                  = did_filter( 'woocommerce_order_class' );
			$this->run_order_item_action( 'remove_order_item' );
			$reads[] = did_filter( 'woocommerce_order_class' ) - $before;
			$this->assertSame( 20, wc_get_product( $product->get_id() )->get_stock_quantity() );
			$this->assertEmpty( wc_get_order( $order->get_id() )->get_items() );
		}
		$this->assertLessThanOrEqual( $reads[0], $reads[1] );
	}

	/**
	 * Stock should not be reduced from AJAX when an item is added to an order.
	 */
	public function test_add_item_to_pending_payment_order() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 1000 );
		$product->save();

		$order = WC_Helper_Order::create_order();

		$data = array(
			array(
				'id'  => $product->get_id(),
				'qty' => 10,
			),
		);
		// Call private method `maybe_add_order_item`.
		$maybe_add_order_item_func = function () use ( $order, $data ) {
			return static::maybe_add_order_item( $order->get_id(), '', $data );
		};
		$maybe_add_order_item_func->call( new WC_AJAX() );

		// Refresh from DB.
		$product = wc_get_product( $product->get_id() );

		// Stock should not have been reduced because order status is 'pending'.
		$this->assertEquals( 1000, $product->get_stock_quantity() );
		$line_items = $order->get_items();
		foreach ( $line_items as $line_item ) {
			if ( $line_item->get_product_id() === $product->get_id() ) {
				$this->assertEquals( false, $line_item->get_meta( '_reduced_stock', true ) );
			}
		}
	}

	/**
	 * Stock should be reduced from AJAX when an item is added to an order, when status is being changed
	 */
	public function test_add_item_to_processing_order() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 1000 );
		$product->save();

		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::PENDING );
		$order->save();

		$data = array(
			array(
				'id'  => $product->get_id(),
				'qty' => 10,
			),
		);
		// Call private method `maybe_add_order_item`.
		$maybe_add_order_item_func = function () use ( $order, $data ) {
			return static::maybe_add_order_item( $order->get_id(), '', $data );
		};
		$maybe_add_order_item_func->call( new WC_AJAX() );
		$order->set_status( OrderStatus::PROCESSING );
		$order->save();

		// Refresh from DB.
		$product = wc_get_product( $product->get_id() );

		$this->assertEquals( 990, $product->get_stock_quantity() );
		$line_items = $order->get_items();
		foreach ( $line_items as $line_item ) {
			if ( $line_item->get_product_id() === $product->get_id() ) {
				$this->assertEquals( 10, $line_item->get_meta( '_reduced_stock', true ) );
			}
		}
	}

	/**
	 * Call the private `maybe_add_order_item` method.
	 *
	 * @param int   $order_id     Order ID.
	 * @param array $items_to_add Items to add.
	 * @param array $tax_location Tax location entered in the order editor.
	 */
	private function add_items_to_order( int $order_id, array $items_to_add, array $tax_location = array() ): void {
		$maybe_add_order_item_func = function () use ( $order_id, $items_to_add, $tax_location ) {
			return static::maybe_add_order_item( $order_id, '', $items_to_add, $tax_location );
		};
		$maybe_add_order_item_func->call( new WC_AJAX() );
	}

	/**
	 * @testdox Adding products with a coupon leaves fee pricing to the totals callback.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $enabled Track costs.
	 */
	public function test_editor_coupon_fee_price( bool $enabled ): void {
		$this->_setRole( 'administrator' );
		if ( $enabled ) {
			$this->enable_cogs_feature();
		}
		WC_Helper_Coupon::create_coupon(
			'tenpercent',
			array(
				'discount_type' => 'percent',
				'coupon_amount' => '10',
			)
		);
		$product = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 10 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$fee     = new WC_Order_Item_Fee();
		$fee->set_total( 5 );
		$order->add_item( $fee );
		$order->add_product( $product, 5 );
		$order->calculate_totals();
		$this->assertTrue( $order->apply_coupon( 'tenpercent' ) );
		$price = static function ( $taxes, $current ) use ( $fee ) {
			$copy = $current->get_item( $fee->get_id() );
			$copy->set_total( 10 );
			$copy->save();
		};
		add_action( 'woocommerce_order_before_calculate_totals', $price, 10, 2 );
		try {
			$addition = array(
				'id'  => $product->get_id(),
				'qty' => 1,
			);
			$this->add_items_to_order( $order->get_id(), array( $addition ) );
		} finally {
			remove_action( 'woocommerce_order_before_calculate_totals', $price );
		}
		$saved = new WC_Order( $order->get_id() );
		$this->assertSame( 10.0, (float) $saved->get_item( $fee->get_id() )->get_total() );
		$this->assertSame( 64.0, (float) $saved->get_total() );
	}

	/**
	 * @testdox Should apply a coupon to products added after the coupon was applied to an empty order.
	 */
	public function test_add_item_after_coupon_on_empty_order_applies_discount(): void {
		WC_Helper_Coupon::create_coupon(
			'tenpercent',
			array(
				'discount_type' => 'percent',
				'coupon_amount' => '10',
			)
		);
		$product = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 10 ) );
		$order   = wc_create_order();

		$result = $order->apply_coupon( 'tenpercent' );
		$this->assertTrue( $result, 'The coupon should apply to the empty order' );

		$this->add_items_to_order(
			$order->get_id(),
			array(
				array(
					'id'  => $product->get_id(),
					'qty' => 2,
				),
			)
		);

		$order       = wc_get_order( $order->get_id() );
		$coupon_item = current( $order->get_items( 'coupon' ) );
		$line_item   = current( $order->get_items() );

		$this->assertEquals( 2, $coupon_item->get_discount(), 'The coupon discount should include the added product' );
		$this->assertEquals( 18, $line_item->get_total(), 'The added line item should be discounted' );
		$this->assertEquals( 18, $order->get_total(), 'The order total should include the coupon discount' );
	}

	/**
	 * @testdox Should apply an existing coupon to a product added to an order that already has items.
	 */
	public function test_add_item_after_coupon_on_order_with_items_applies_discount(): void {
		WC_Helper_Coupon::create_coupon(
			'tenpercent',
			array(
				'discount_type' => 'percent',
				'coupon_amount' => '10',
			)
		);
		$product_a = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 10 ) );
		$product_b = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 10 ) );
		$order     = wc_create_order();
		$order->add_product( $product_a, 1 );
		$order->calculate_totals();
		$order->apply_coupon( 'tenpercent' );

		$this->add_items_to_order(
			$order->get_id(),
			array(
				array(
					'id'  => $product_b->get_id(),
					'qty' => 1,
				),
			)
		);

		$order       = wc_get_order( $order->get_id() );
		$coupon_item = current( $order->get_items( 'coupon' ) );

		foreach ( $order->get_items() as $line_item ) {
			$this->assertEquals( 9, $line_item->get_total(), 'Every line item should be discounted' );
		}
		$this->assertEquals( 2, $coupon_item->get_discount(), 'The coupon discount should include both products' );
		$this->assertEquals( 18, $order->get_total(), 'The order total should include the coupon discount' );
	}

	/**
	 * @testdox Should use the editor tax location when coupons are applied again to an added product.
	 */
	public function test_add_item_after_coupon_uses_editor_tax_location(): void {
		$order     = $this->add_item_to_coupon_order_with_editor_tax_location( false );
		$line_item = current( $order->get_items() );

		$this->assertEquals( 21.6, $line_item->get_total(), 'The added line item should be discounted' );
		$this->assertEqualsWithDelta( 1.94, (float) $line_item->get_total_tax(), 0.01, 'The line tax should use the editor country rate' );
		$this->assertEqualsWithDelta( 23.54, (float) $order->get_total(), 0.01, 'The order total should use the editor country tax' );
		$this->assertSame( '', $order->get_billing_country(), 'The unsaved billing country must not be persisted' );
	}

	/**
	 * @testdox Should use the editor tax location for the coupon discount when prices include tax.
	 */
	public function test_add_item_after_coupon_uses_editor_tax_location_with_prices_including_tax(): void {
		$order     = $this->add_item_to_coupon_order_with_editor_tax_location( true );
		$line_item = current( $order->get_items() );

		$this->assertEqualsWithDelta( 22.21, (float) $order->get_total(), 0.01, 'The order total should be 10% off the price with the editor country tax' );
		$this->assertEqualsWithDelta( 0.09, (float) $line_item->get_total_tax() / (float) $line_item->get_total(), 0.001, 'The line tax should use the editor country rate' );
		$this->assertSame( '', $order->get_billing_country(), 'The unsaved billing country must not be persisted' );
	}

	/**
	 * Create an order with a 10% coupon in a store based in BE (6% tax), then add a product priced 24 with NL (9% tax) typed in the editor.
	 *
	 * @param bool $prices_include_tax Whether prices are entered with tax.
	 * @return WC_Order The order loaded again after the product was added.
	 */
	private function add_item_to_coupon_order_with_editor_tax_location( bool $prices_include_tax ): WC_Order {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', $prices_include_tax ? 'yes' : 'no' );
		update_option( 'woocommerce_default_country', 'BE' );
		update_option( 'woocommerce_tax_based_on', 'billing' );

		WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'BE',
				'tax_rate'          => '6.0000',
				'tax_rate_name'     => 'Belgian VAT',
				'tax_rate_priority' => 1,
				'tax_rate_class'    => '',
			)
		);
		WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'NL',
				'tax_rate'          => '9.0000',
				'tax_rate_name'     => 'Dutch VAT',
				'tax_rate_priority' => 1,
				'tax_rate_class'    => '',
			)
		);

		WC_Helper_Coupon::create_coupon(
			'tenpercent',
			array(
				'discount_type' => 'percent',
				'coupon_amount' => '10',
			)
		);
		$product = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 24 ) );
		$order   = wc_create_order();
		$order->apply_coupon( 'tenpercent' );

		$this->add_items_to_order(
			$order->get_id(),
			array(
				array(
					'id'  => $product->get_id(),
					'qty' => 1,
				),
			),
			array(
				'country'  => 'NL',
				'state'    => '',
				'postcode' => '',
				'city'     => '',
			)
		);

		return wc_get_order( $order->get_id() );
	}

	/**
	 * @testdox Should keep edited line totals when adding a product to an order without coupons.
	 */
	public function test_add_item_to_order_without_coupons_keeps_line_totals(): void {
		$product_a = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 10 ) );
		$product_b = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 10 ) );
		$order     = wc_create_order();
		$item_id   = $order->add_product( $product_a, 1 );
		$item      = $order->get_item( $item_id );
		$item->set_total( 5 );
		$item->save();

		$this->add_items_to_order(
			$order->get_id(),
			array(
				array(
					'id'  => $product_b->get_id(),
					'qty' => 1,
				),
			)
		);

		$order = wc_get_order( $order->get_id() );

		$this->assertEquals( 5, $order->get_item( $item_id )->get_total(), 'The edited line total should not be reset' );
	}

	/**
	 * Creating an API Key with too long of a description should report failure.
	 */
	public function test_create_api_key_long_description_failure() {
		$this->_setRole( 'administrator' );

		$description  = 'This_description_is_really_very_long_and_is_meant_to_exceed_the_database_column_length_of_200_characters_';
		$description .= $description;

		$_POST['security']    = wp_create_nonce( 'update-api-key' );
		$_POST['key_id']      = 0;
		$_POST['user']        = 1;
		$_POST['permissions'] = 'read';
		$_POST['description'] = $description;

		$output_buffering_level = ob_get_level();

		try {
			$this->_handleAjax( 'woocommerce_update_api_key' );
		} catch ( WPAjaxDieContinueException $e ) {
			unset( $e );
		} finally {
			// wp_die() doesn't actually occur, so clean up any output buffer
			// WC_AJAX::update_api_key leaves open, keeping the level balanced.
			while ( ob_get_level() > $output_buffering_level ) {
				ob_end_clean();
			}
		}

		$response = json_decode( $this->_last_response, true );

		$this->assertFalse( $response['success'] );
		$this->assertEquals( $response['data']['message'], 'There was an error generating your API Key.' );
	}

	/**
	 * @testdox Creating an API key succeeds for an existing user, fails for one that does not exist, the key can still be edited afterward without changing its user, re-pointing it to another missing user is rejected, and a non-numeric user is treated the same as a missing one.
	 *
	 * @testWith ["administrator"]
	 *           ["shop_manager"]
	 *
	 * @param string $role Role of the user submitting the form.
	 */
	public function test_create_api_key_requires_existing_user( string $role ): void {
		global $wpdb;

		$this->_setRole( $role );

		$existing_user_id = $this->factory->user->create( array( 'role' => 'customer' ) );

		$_POST = array(
			'security'    => wp_create_nonce( 'update-api-key' ),
			'key_id'      => 0,
			'user'        => $existing_user_id,
			'permissions' => 'read_write',
			'description' => 'Key for an existing user',
		);

		$response = $this->do_ajax( 'woocommerce_update_api_key' );

		$this->assertTrue( $response['success'] );

		$key_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT key_id FROM {$wpdb->prefix}woocommerce_api_keys WHERE user_id = %d", $existing_user_id ) );

		$_POST = array(
			'security'    => wp_create_nonce( 'update-api-key' ),
			'key_id'      => $key_id,
			'user'        => $existing_user_id,
			'permissions' => 'read_write',
			'description' => 'Updated description',
		);

		$response = $this->do_ajax( 'woocommerce_update_api_key' );

		$this->assertTrue( $response['success'] );

		$missing_user_id = 999999;

		$_POST = array(
			'security'    => wp_create_nonce( 'update-api-key' ),
			'key_id'      => 0,
			'user'        => $missing_user_id,
			'permissions' => 'read_write',
			'description' => 'Key for a missing user',
		);

		$response = $this->do_ajax( 'woocommerce_update_api_key' );

		$this->assertFalse( $response['success'] );
		$this->assertSame( 'You do not have permission to manage API keys for the selected user.', $response['data']['message'] );
		$this->assertSame(
			0,
			(int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}woocommerce_api_keys WHERE user_id = %d", $missing_user_id ) ),
			'No key should be stored for a user ID that is not in use.'
		);

		$_POST = array(
			'security'    => wp_create_nonce( 'update-api-key' ),
			'key_id'      => $key_id,
			'user'        => $missing_user_id,
			'permissions' => 'read_write',
			'description' => 'Re-pointed key',
		);

		$response = $this->do_ajax( 'woocommerce_update_api_key' );

		$this->assertFalse( $response['success'] );
		$this->assertSame( 'You do not have permission to manage API keys for the selected user.', $response['data']['message'] );
		$this->assertSame(
			$existing_user_id,
			(int) $wpdb->get_var( $wpdb->prepare( "SELECT user_id FROM {$wpdb->prefix}woocommerce_api_keys WHERE key_id = %d", $key_id ) ),
			'Re-pointing an existing key to a missing user should leave its user unchanged.'
		);

		$_POST = array(
			'security'    => wp_create_nonce( 'update-api-key' ),
			'key_id'      => 0,
			'user'        => 'abc',
			'permissions' => 'read_write',
			'description' => 'Key for a non-numeric user',
		);

		$response = $this->do_ajax( 'woocommerce_update_api_key' );

		$this->assertFalse( $response['success'] );
		$this->assertSame( 'You do not have permission to manage API keys for the selected user.', $response['data']['message'] );
		$this->assertSame(
			0,
			(int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}woocommerce_api_keys WHERE user_id = 0" ),
			'A non-numeric user should not collapse to a key stored for user_id 0.'
		);
	}

	/**
	 * @testdox An administrator can edit an orphaned API key without changing its user.
	 */
	public function test_administrator_can_edit_orphaned_api_key(): void {
		global $wpdb;

		$this->_setRole( 'administrator' );

		$orphaned_user_id = 999999;
		$consumer_key     = 'ck_' . wc_rand_hash();

		$wpdb->insert(
			$wpdb->prefix . 'woocommerce_api_keys',
			array(
				'user_id'         => $orphaned_user_id,
				'description'     => 'Orphaned key',
				'permissions'     => 'read',
				'consumer_key'    => wc_api_hash( $consumer_key ),
				'consumer_secret' => 'cs_' . wc_rand_hash(),
				'truncated_key'   => substr( $consumer_key, -7 ),
			)
		);
		$key_id = $wpdb->insert_id;

		$_POST = array(
			'security'    => wp_create_nonce( 'update-api-key' ),
			'key_id'      => $key_id,
			'user'        => $orphaned_user_id,
			'permissions' => 'read_write',
			'description' => 'Fixed description',
		);

		$response = $this->do_ajax( 'woocommerce_update_api_key' );

		$this->assertTrue( $response['success'] );
		$this->assertSame(
			'read_write',
			$wpdb->get_var( $wpdb->prepare( "SELECT permissions FROM {$wpdb->prefix}woocommerce_api_keys WHERE key_id = %d", $key_id ) )
		);
	}

	/**
	 * @testdox A shop manager cannot take over an existing key by pointing it at their own account.
	 */
	public function test_shop_manager_cannot_take_over_existing_key(): void {
		global $wpdb;

		$admin_id     = $this->factory->user->create( array( 'role' => 'administrator' ) );
		$consumer_key = 'ck_' . wc_rand_hash();

		$wpdb->insert(
			$wpdb->prefix . 'woocommerce_api_keys',
			array(
				'user_id'         => $admin_id,
				'description'     => 'Administrator key',
				'permissions'     => 'read',
				'consumer_key'    => wc_api_hash( $consumer_key ),
				'consumer_secret' => 'cs_' . wc_rand_hash(),
				'truncated_key'   => substr( $consumer_key, -7 ),
			)
		);
		$key_id = $wpdb->insert_id;

		$shop_manager_id = $this->factory->user->create( array( 'role' => 'shop_manager' ) );
		wp_set_current_user( $shop_manager_id );

		$_POST = array(
			'security'    => wp_create_nonce( 'update-api-key' ),
			'key_id'      => $key_id,
			'user'        => $shop_manager_id,
			'permissions' => 'read_write',
			'description' => 'Taken over key',
		);

		$response = $this->do_ajax( 'woocommerce_update_api_key' );

		$this->assertFalse( $response['success'] );
		$this->assertSame( 'You do not have permission to edit this API Key.', $response['data']['message'] );
		$this->assertSame(
			$admin_id,
			(int) $wpdb->get_var( $wpdb->prepare( "SELECT user_id FROM {$wpdb->prefix}woocommerce_api_keys WHERE key_id = %d", $key_id ) ),
			'The key should still belong to the administrator.'
		);
	}

	/**
	 * @testdox Removing a coupon via AJAX shows the coupon-removed message from WC_Coupon::get_coupon_message().
	 */
	public function test_remove_coupon_uses_coupon_removed_message(): void {
		$coupon = WC_Helper_Coupon::create_coupon( 'ajaxremove' );
		WC()->cart->empty_cart();
		WC()->cart->add_to_cart( WC_Helper_Product::create_simple_product()->get_id() );
		WC()->cart->apply_coupon( $coupon->get_code() );
		wc_clear_notices();

		$response = $this->do_remove_coupon_request( $coupon->get_code() );

		$this->assertStringContainsString( 'Coupon code removed successfully.', $response, 'The default coupon-removed message should be shown.' );
		$this->assertStringNotContainsString( 'Coupon has been removed.', $response, 'The old hardcoded message should no longer be shown.' );
		$this->assertNotContains( $coupon->get_code(), WC()->cart->get_applied_coupons(), 'The coupon should be removed from the cart.' );
	}

	/**
	 * @testdox Removing a coupon via AJAX respects the woocommerce_coupon_message filter.
	 */
	public function test_remove_coupon_message_is_filterable(): void {
		$coupon = WC_Helper_Coupon::create_coupon( 'ajaxremovefiltered' );
		WC()->cart->empty_cart();
		WC()->cart->add_to_cart( WC_Helper_Product::create_simple_product()->get_id() );
		WC()->cart->apply_coupon( $coupon->get_code() );
		wc_clear_notices();

		$filter_args = array();
		$filter      = function ( $msg, $msg_code, $filtered_coupon ) use ( &$filter_args ) {
			$filter_args = array( $msg_code, $filtered_coupon->get_code() );
			return WC_Coupon::WC_COUPON_REMOVED === $msg_code ? 'Custom coupon removed message.' : $msg;
		};
		add_filter( 'woocommerce_coupon_message', $filter, 10, 3 );

		try {
			$response = $this->do_remove_coupon_request( $coupon->get_code() );
		} finally {
			remove_filter( 'woocommerce_coupon_message', $filter, 10 );
		}

		$this->assertStringContainsString( 'Custom coupon removed message.', $response, 'The filtered message should be shown.' );
		$this->assertSame( array( WC_Coupon::WC_COUPON_REMOVED, $coupon->get_code() ), $filter_args, 'The filter should receive the removed code and the removed coupon.' );
	}

	/**
	 * Runs the woocommerce_remove_coupon AJAX action and returns its output.
	 *
	 * @param string $coupon_code Coupon code to remove.
	 * @return string
	 */
	private function do_remove_coupon_request( string $coupon_code ): string {
		$_POST['security'] = wp_create_nonce( 'remove-coupon' );
		$_POST['coupon']   = $coupon_code;

		try {
			$this->_handleAjax( 'woocommerce_remove_coupon' );
		} catch ( WPAjaxDieContinueException $e ) {
			unset( $e );
		} finally {
			unset( $_POST['security'], $_POST['coupon'] );
		}

		return (string) $this->_last_response;
	}

	/**
	 * @testdox Saving a new shipping class with a blank slug generates and returns its persisted slug.
	 */
	public function test_shipping_classes_save_changes_generates_slug(): void {
		$had_current_tab          = array_key_exists( 'current_tab', $GLOBALS );
		$had_current_section      = array_key_exists( 'current_section', $GLOBALS );
		$original_current_tab     = $GLOBALS['current_tab'] ?? null;
		$original_current_section = $GLOBALS['current_section'] ?? null;
		$name                     = 'Poster Pack ' . wp_unique_id();
		$expected_slug            = sanitize_title( $name );
		$description              = 'Posters, stickers, and other flat items.';

		try {
			$this->_setRole( 'administrator' );
			$_POST    = array(
				'wc_shipping_classes_nonce' => wp_create_nonce( 'wc_shipping_classes_nonce' ),
				'changes'                   => array(
					'new-row' => array(
						'newRow'      => true,
						'name'        => $name,
						'slug'        => '',
						'description' => $description,
					),
				),
			);
			$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test installs the real nonce immediately above.

			// WC_Shipping::get_shipping_classes() memoizes into a public property that nothing
			// resets, so a warm cache would omit the new term from the response.
			WC_Shipping::instance()->shipping_classes = array();

			$response = $this->do_ajax( 'woocommerce_shipping_classes_save_changes' );
			$this->assertTrue( $response['success'] ?? false, 'The registered AJAX action should report success.' );

			$term = get_term_by( 'slug', $expected_slug, 'product_shipping_class' );
			$this->assertInstanceOf( WP_Term::class, $term, 'The blank-slug request should create a shipping-class term.' );
			if ( ! $term instanceof WP_Term ) {
				throw new RuntimeException( 'The shipping-class term could not be reloaded.' );
			}
			$term_id = $term->term_id;

			$this->assertSame( $name, $term->name );
			$this->assertSame( $description, $term->description );

			$response_rows = $response['data']['shipping_classes'] ?? array();
			$matching_rows = array_values(
				array_filter(
					$response_rows,
					static fn ( array $row ): bool => (int) ( $row['term_id'] ?? 0 ) === $term_id
				)
			);
			$this->assertCount( 1, $matching_rows, 'The AJAX response should contain the new shipping class exactly once.' );
			$this->assertSame( $expected_slug, $matching_rows[0]['slug'] );
			$this->assertSame( $name, $matching_rows[0]['name'] );
			$this->assertSame( $description, $matching_rows[0]['description'] );
		} finally {
			// Only state the base lifecycle does not own is restored here.
			// `WP_Ajax_UnitTestCase::tear_down()` clears `$_POST` and the current
			// user, `clean_up_global_scope()` clears `$_REQUEST` before the next
			// test, and the transaction rollback removes the term. What survives
			// is the shipping class list, which `WC_Shipping` memoizes on a public
			// property, and the two settings globals the handler assigns before it
			// fires `woocommerce_update_options`.
			WC_Shipping::instance()->shipping_classes = array();

			if ( $had_current_tab ) {
				$GLOBALS['current_tab'] = $original_current_tab;
			} else {
				unset( $GLOBALS['current_tab'] );
			}
			if ( $had_current_section ) {
				$GLOBALS['current_section'] = $original_current_section;
			} else {
				unset( $GLOBALS['current_section'] );
			}
		}
	}

	/**
	 * Test to verify that term color is saved in AJAX calls, but only for terms belonging to a visual attribute.
	 *
	 * @testdox Should save term color only when adding visual attribute terms via AJAX.
	 */
	public function test_add_new_attribute_saves_color_and_image_only_for_visual_attributes(): void {
		$original_theme      = wp_get_theme()->get_stylesheet();
		$visual_attribute_id = null;
		$text_attribute_id   = null;
		$visual_taxonomy     = null;
		$text_taxonomy       = null;
		$visual_term_id      = 0;
		$image_term_id       = 0;
		$color_type_term_id  = 0;
		$text_term_id        = 0;
		$image_id            = 0;
		$suffix              = (string) wp_rand( 1000, 9999 );

		try {
			switch_theme( 'twentytwentyfour' );
			delete_option( 'woocommerce_feature_wc_visual_attribute_enabled' );
			$this->assertTrue(
				wc_get_container()->get( \Automattic\WooCommerce\Internal\Features\FeaturesController::class )->change_feature_enable( 'wc-visual-attribute', true ),
				'The visual attribute feature should be toggled on.'
			);

			$visual_attribute_id = wc_create_attribute(
				array(
					'name' => 'Visual AJAX ' . $suffix,
					'type' => 'wc-visual',
				)
			);
			$text_attribute_id   = wc_create_attribute(
				array(
					'name' => 'Text AJAX ' . $suffix,
					'type' => 'select',
				)
			);

			$this->assertIsInt( $visual_attribute_id, 'The visual attribute should be created.' );
			$this->assertIsInt( $text_attribute_id, 'The text attribute should be created.' );

			$visual_taxonomy = $this->register_attribute_taxonomy_for_test( $visual_attribute_id );
			$text_taxonomy   = $this->register_attribute_taxonomy_for_test( $text_attribute_id );

			$this->_setRole( 'administrator' );

			$_POST['security']                 = wp_create_nonce( 'add-attribute' );
			$_POST['taxonomy']                 = $visual_taxonomy;
			$_POST['term']                     = 'Cerulean ' . $suffix;
			$_POST['wc_visual_attribute_type'] = 'color';
			$_POST['term_color']               = '#336699';

			$visual_response = $this->do_ajax( 'woocommerce_add_new_attribute' );
			$visual_term_id  = isset( $visual_response['term_id'] ) ? absint( $visual_response['term_id'] ) : 0;

			$this->assertNotEmpty( $visual_term_id, 'The visual attribute term should be created.' );
			$this->assertSame( '#336699', get_term_meta( $visual_term_id, 'color', true ), 'Visual attribute terms should store the posted color.' );
			$this->assertSame( '', get_term_meta( $visual_term_id, 'image', true ), 'Visual attribute terms should not store image meta when only color is posted.' );

			$image_id = wp_insert_attachment(
				array(
					'post_title'     => 'Visual AJAX term image',
					'post_type'      => 'attachment',
					'post_mime_type' => 'image/jpeg',
				)
			);
			$this->assertIsInt( $image_id, 'The image should be created.' );

			update_post_meta( $image_id, '_wp_attached_file', 'visual-ajax-term-image.jpg' );

			$_POST['security']                 = wp_create_nonce( 'add-attribute' );
			$_POST['taxonomy']                 = $visual_taxonomy;
			$_POST['term']                     = 'Color selected ' . $suffix;
			$_POST['wc_visual_attribute_type'] = 'color';
			$_POST['term_color']               = '#445566';
			$_POST['term_image']               = (string) $image_id;

			$color_type_response = $this->do_ajax( 'woocommerce_add_new_attribute' );
			$color_type_term_id  = isset( $color_type_response['term_id'] ) ? absint( $color_type_response['term_id'] ) : 0;

			$this->assertNotEmpty( $color_type_term_id, 'The visual attribute term with selected color type should be created.' );
			$this->assertSame( '#445566', get_term_meta( $color_type_term_id, 'color', true ), 'Selected color type should store color even when image is posted.' );
			$this->assertSame( '', get_term_meta( $color_type_term_id, 'image', true ), 'Selected color type should ignore stale image values.' );

			$_POST['security']                 = wp_create_nonce( 'add-attribute' );
			$_POST['taxonomy']                 = $visual_taxonomy;
			$_POST['term']                     = 'Pattern ' . $suffix;
			$_POST['wc_visual_attribute_type'] = 'image';
			$_POST['term_color']               = '#abcdef';
			$_POST['term_image']               = (string) $image_id;

			$image_response = $this->do_ajax( 'woocommerce_add_new_attribute' );
			$image_term_id  = isset( $image_response['term_id'] ) ? absint( $image_response['term_id'] ) : 0;

			$this->assertNotEmpty( $image_term_id, 'The visual attribute term with image should be created.' );
			$this->assertSame( (string) $image_id, get_term_meta( $image_term_id, 'image', true ), 'Selected image type should store image even when color is posted.' );
			$this->assertSame( '', get_term_meta( $image_term_id, 'color', true ), 'Selected image type should ignore stale color values.' );

			$_POST['security']   = wp_create_nonce( 'add-attribute' );
			$_POST['taxonomy']   = $text_taxonomy;
			$_POST['term']       = 'Plain ' . $suffix;
			$_POST['term_color'] = '#abcdef';

			$text_response = $this->do_ajax( 'woocommerce_add_new_attribute' );
			$text_term_id  = isset( $text_response['term_id'] ) ? absint( $text_response['term_id'] ) : 0;

			$this->assertNotEmpty( $text_term_id, 'The text attribute term should be created.' );
			$this->assertSame( '', get_term_meta( $text_term_id, 'color', true ), 'Text attribute terms should ignore posted colors.' );
		} finally {
			unset( $_POST['security'], $_POST['taxonomy'], $_POST['term'], $_POST['wc_visual_attribute_type'], $_POST['term_color'], $_POST['term_image'] );

			if ( $image_id ) {
				wp_delete_attachment( $image_id, true );
			}

			if ( $visual_term_id && taxonomy_exists( $visual_taxonomy ) ) {
				wp_delete_term( $visual_term_id, $visual_taxonomy );
			}

			if ( $image_term_id && taxonomy_exists( $visual_taxonomy ) ) {
				wp_delete_term( $image_term_id, $visual_taxonomy );
			}

			if ( $color_type_term_id && taxonomy_exists( $visual_taxonomy ) ) {
				wp_delete_term( $color_type_term_id, $visual_taxonomy );
			}

			if ( $text_term_id && taxonomy_exists( $text_taxonomy ) ) {
				wp_delete_term( $text_term_id, $text_taxonomy );
			}

			if ( is_int( $visual_attribute_id ) ) {
				wc_delete_attribute( $visual_attribute_id );
			}

			if ( is_int( $text_attribute_id ) ) {
				wc_delete_attribute( $text_attribute_id );
			}

			global $wc_product_attributes;
			foreach ( array_filter( array( $visual_taxonomy, $text_taxonomy ) ) as $taxonomy ) {
				if ( taxonomy_exists( $taxonomy ) ) {
					unregister_taxonomy( $taxonomy );
				}
				unset( $wc_product_attributes[ $taxonomy ] );
			}

			delete_option( 'woocommerce_feature_wc_visual_attribute_enabled' );
			switch_theme( $original_theme );
		}//end try
	}

	/**
	 * @testdox Should include an exact taxonomy term match beyond the result limit.
	 */
	public function test_json_search_taxonomy_terms_includes_exact_name_beyond_limit(): void {
		$fixture = null;

		try {
			$term_names = array();
			for ( $index = 0; $index < 50; ++$index ) {
				$term_names[] = sprintf( 'Candidate 6 %02d', $index );
			}
			$term_names[] = '6';

			$fixture       = $this->create_attribute_taxonomy_fixture_for_test( $term_names );
			$exact_term_id = $fixture['term_ids']['6'];

			$filter_call_count = 0;
			$filter_taxonomy   = null;
			$filter_saw_exact  = false;
			$filter_callback   = function ( $terms, $taxonomy ) use ( &$filter_call_count, &$filter_taxonomy, &$filter_saw_exact, $exact_term_id ) {
				++$filter_call_count;
				$filter_taxonomy  = $taxonomy;
				$filter_saw_exact = in_array( $exact_term_id, wp_list_pluck( $terms, 'term_id' ), true );

				return $terms;
			};

			add_filter( 'woocommerce_json_search_found_product_attribute_terms', $filter_callback, 20, 2 );

			$exact_query_count = 0;
			$this->track_exact_taxonomy_term_queries_for_test( $fixture['taxonomy'], '6', $exact_query_count );

			$response = $this->search_taxonomy_terms_via_ajax_for_test( $fixture['taxonomy'], '6', 50, 'menu_order' );

			$this->assertCount( 50, $response, 'The response should respect the requested result limit.' );
			$this->assertCount( 50, array_unique( wp_list_pluck( $response, 'term_id' ) ), 'The response should not contain duplicate terms.' );
			$this->assertSame( $exact_term_id, $response[0]['term_id'], 'The exact term match should be the first response item.' );
			$this->assertSame( 1, $filter_call_count, 'The final results filter should run once.' );
			$this->assertTrue( $filter_saw_exact, 'The final results filter should receive the exact term match.' );
			$this->assertSame( $fixture['taxonomy'], $filter_taxonomy, 'The final results filter should receive the requested taxonomy unchanged.' );
			$this->assertSame( 1, $exact_query_count, 'The omitted exact match should trigger one bounded exact-name term query.' );
		} finally {
			if ( null !== $fixture ) {
				$this->unregister_attribute_taxonomy_fixture_for_test( $fixture );
			}
		}
	}

	/**
	 * @testdox Should include an exact taxonomy term match when a filter supplies the default empty offset.
	 */
	public function test_json_search_taxonomy_terms_includes_exact_name_with_empty_offset(): void {
		$fixture = null;

		try {
			$fixture = $this->create_attribute_taxonomy_fixture_for_test(
				array(
					'Candidate 6 00',
					'Candidate 6 01',
					'Candidate 6 02',
					'6',
				)
			);

			// WP_Term_Query documents an empty string as its own "no offset" default.
			add_filter(
				'woocommerce_product_attribute_terms',
				static function ( $args ) {
					$args['offset'] = '';

					return $args;
				}
			);

			$exact_query_count = 0;
			$this->track_exact_taxonomy_term_queries_for_test( $fixture['taxonomy'], '6', $exact_query_count );

			$response = $this->search_taxonomy_terms_via_ajax_for_test( $fixture['taxonomy'], '6', 3, 'menu_order' );

			$this->assertSame(
				array( '6', 'Candidate 6 00', 'Candidate 6 01' ),
				wp_list_pluck( $response, 'name' ),
				'An empty filtered offset should still recover the omitted exact match.'
			);
			$this->assertSame( 1, $exact_query_count, 'An empty filtered offset should trigger one bounded exact-name term query.' );
		} finally {
			if ( null !== $fixture ) {
				$this->unregister_attribute_taxonomy_fixture_for_test( $fixture );
			}
		}
	}

	/**
	 * @testdox Should preserve the ordering of a visible exact taxonomy term match.
	 */
	public function test_json_search_taxonomy_terms_does_not_promote_visible_exact_name(): void {
		$fixture = null;

		try {
			$fixture = $this->create_attribute_taxonomy_fixture_for_test(
				array(
					'Alpha candidate first',
					'Alpha',
					'Alpha candidate third',
					'Alpha candidate fourth',
				)
			);

			$exact_query_count = 0;
			$this->track_exact_taxonomy_term_queries_for_test( $fixture['taxonomy'], 'Alpha', $exact_query_count );

			$response = $this->search_taxonomy_terms_via_ajax_for_test( $fixture['taxonomy'], 'Alpha', 3, 'menu_order' );

			$this->assertSame(
				array( 'Alpha candidate first', 'Alpha', 'Alpha candidate third' ),
				wp_list_pluck( $response, 'name' ),
				'The visible exact match should retain its menu order position.'
			);
			$this->assertCount(
				3,
				array_unique( wp_list_pluck( $response, 'term_id' ) ),
				'The response should contain three unique term IDs.'
			);
			$this->assertSame( 0, $exact_query_count, 'A byte-identical visible exact match should not trigger a fallback term query.' );
		} finally {
			if ( null !== $fixture ) {
				$this->unregister_attribute_taxonomy_fixture_for_test( $fixture );
			}
		}
	}

	/**
	 * @testdox Should preserve the ordering of a visible database-equivalent exact taxonomy term match.
	 */
	public function test_json_search_taxonomy_terms_deduplicates_visible_collation_equivalent_name(): void {
		$fixture = null;

		try {
			$fixture = $this->create_attribute_taxonomy_fixture_for_test(
				array(
					'Alpha candidate first',
					'Álpha',
					'Alpha candidate third',
					'Alpha candidate fourth',
				)
			);

			$exact_query_count = 0;
			$this->track_exact_taxonomy_term_queries_for_test( $fixture['taxonomy'], 'alpha', $exact_query_count );

			$response = $this->search_taxonomy_terms_via_ajax_for_test( $fixture['taxonomy'], 'alpha', 3, 'menu_order' );

			$this->assertSame(
				array( 'Alpha candidate first', 'Álpha', 'Alpha candidate third' ),
				wp_list_pluck( $response, 'name' ),
				'The database-equivalent visible exact match should retain its menu order position.'
			);
			$this->assertCount( 3, array_unique( wp_list_pluck( $response, 'term_id' ) ), 'The response should contain three unique term IDs.' );
			$this->assertSame( 1, $exact_query_count, 'The database-authoritative comparison should use one bounded exact-name term query.' );
		} finally {
			if ( null !== $fixture ) {
				$this->unregister_attribute_taxonomy_fixture_for_test( $fixture );
			}
		}
	}

	/**
	 * @testdox Should respect exclusion of an exact taxonomy term match through the query arguments filter.
	 */
	public function test_json_search_taxonomy_terms_respects_filtered_exact_term_exclusion(): void {
		$fixture = null;

		try {
			$fixture = $this->create_attribute_taxonomy_fixture_for_test(
				array(
					'Candidate 6 first',
					'Candidate 6 second',
					'Candidate 6 third',
					'6',
				)
			);

			$exact_term_id     = $fixture['term_ids']['6'];
			$filter_call_count = 0;
			$filter_callback   = function ( $args ) use ( &$filter_call_count, $exact_term_id ) {
				++$filter_call_count;
				$args['exclude'] = array( $exact_term_id );

				return $args;
			};

			add_filter( 'woocommerce_product_attribute_terms', $filter_callback );

			$exact_query_count = 0;
			$this->track_exact_taxonomy_term_queries_for_test( $fixture['taxonomy'], '6', $exact_query_count );

			$response     = $this->search_taxonomy_terms_via_ajax_for_test( $fixture['taxonomy'], '6', 3, 'menu_order' );
			$response_ids = wp_list_pluck( $response, 'term_id' );

			$this->assertCount( 3, $response, 'The response should contain the requested number of terms.' );
			$this->assertNotContains( $exact_term_id, $response_ids, 'The excluded exact term should not appear in the response.' );
			$this->assertSame( 1, $filter_call_count, 'The product attribute term query arguments filter should run exactly once.' );
			$this->assertSame( 1, $exact_query_count, 'The full supported response should perform at most one exact-name term query.' );
		} finally {
			if ( null !== $fixture ) {
				$this->unregister_attribute_taxonomy_fixture_for_test( $fixture );
			}
		}
	}

	/**
	 * @testdox Should preserve a full broad response when no exact taxonomy term exists.
	 */
	public function test_json_search_taxonomy_terms_preserves_full_response_without_exact_name(): void {
		$fixture = null;

		try {
			$fixture = $this->create_attribute_taxonomy_fixture_for_test(
				array(
					'Candidate 6 first',
					'Candidate 6 second',
					'Candidate 6 third',
				)
			);

			$exact_query_count = 0;
			$this->track_exact_taxonomy_term_queries_for_test( $fixture['taxonomy'], '6', $exact_query_count );

			$response = $this->search_taxonomy_terms_via_ajax_for_test( $fixture['taxonomy'], '6', 3, 'menu_order' );

			$this->assertSame(
				array( 'Candidate 6 first', 'Candidate 6 second', 'Candidate 6 third' ),
				wp_list_pluck( $response, 'name' ),
				'The broad result should remain unchanged when no exact term exists.'
			);
			$this->assertSame( 1, $exact_query_count, 'A full supported response should perform only one bounded exact-name term query.' );
		} finally {
			if ( null !== $fixture ) {
				$this->unregister_attribute_taxonomy_fixture_for_test( $fixture );
			}
		}
	}

	/**
	 * @testdox Should reject an exact taxonomy term returned from another taxonomy.
	 */
	public function test_json_search_taxonomy_terms_rejects_exact_name_from_other_taxonomy(): void {
		$requested_fixture = null;
		$foreign_fixture   = null;

		try {
			$term_names = array(
				'Candidate 6 first',
				'Candidate 6 second',
				'Candidate 6 third',
			);

			$requested_fixture = $this->create_attribute_taxonomy_fixture_for_test( $term_names );
			$foreign_fixture   = $this->create_attribute_taxonomy_fixture_for_test( array( '6' ) );

			add_action(
				'pre_get_terms',
				static function ( $query ) use ( $requested_fixture, $foreign_fixture ) {
					$query_taxonomies = (array) ( $query->query_vars['taxonomy'] ?? array() );
					$query_names      = (array) ( $query->query_vars['name'] ?? array() );

					if ( in_array( $requested_fixture['taxonomy'], $query_taxonomies, true ) && in_array( '6', $query_names, true ) ) {
						$query->query_vars['taxonomy'] = array( $foreign_fixture['taxonomy'] );
					}
				}
			);

			$response = $this->search_taxonomy_terms_via_ajax_for_test( $requested_fixture['taxonomy'], '6', 3, 'menu_order' );

			$this->assertSame( $term_names, wp_list_pluck( $response, 'name' ), 'A foreign exact term should not displace the requested taxonomy results.' );
			$this->assertNotContains( $foreign_fixture['term_ids']['6'], wp_list_pluck( $response, 'term_id' ), 'The response should not contain a term from another taxonomy.' );
		} finally {
			if ( null !== $foreign_fixture ) {
				$this->unregister_attribute_taxonomy_fixture_for_test( $foreign_fixture );
			}

			if ( null !== $requested_fixture ) {
				$this->unregister_attribute_taxonomy_fixture_for_test( $requested_fixture );
			}
		}
	}

	/**
	 * @testdox Should treat the search string zero as a valid exact taxonomy term name.
	 */
	public function test_json_search_taxonomy_terms_includes_exact_zero_name(): void {
		$fixture = null;

		try {
			$fixture = $this->create_attribute_taxonomy_fixture_for_test(
				array(
					'Candidate 0 first',
					'Candidate 0 second',
					'Candidate 0 third',
					'0',
				)
			);

			$response = $this->search_taxonomy_terms_via_ajax_for_test( $fixture['taxonomy'], '0', 3, 'menu_order' );

			$this->assertCount( 3, $response, 'The response should retain its configured cap.' );
			$this->assertSame( $fixture['term_ids']['0'], $response[0]['term_id'], 'The exact zero-named term should be the first result.' );
		} finally {
			if ( null !== $fixture ) {
				$this->unregister_attribute_taxonomy_fixture_for_test( $fixture );
			}
		}
	}

	/**
	 * @testdox Should leave unsupported filtered taxonomy search argument shapes unchanged.
	 *
	 * @dataProvider unsupported_taxonomy_term_search_argument_provider
	 *
	 * @param Closure $filter_callback         Applies the unsupported filtered argument shape.
	 * @param Closure $project_response        Projects the AJAX response into the value under assertion.
	 * @param Closure $resolve_expected        Resolves the expected value from the runtime fixture.
	 * @param string  $response_assertion_text Explains the expected pass-through behavior.
	 */
	public function test_json_search_taxonomy_terms_leaves_unsupported_filtered_shapes_unchanged( Closure $filter_callback, Closure $project_response, Closure $resolve_expected, string $response_assertion_text ): void {
		$fixture = null;

		try {
			$term_names = array(
				'Candidate 6 00',
				'Candidate 6 01',
				'Candidate 6 02',
				'Candidate 6 03',
				'Candidate 6 04',
				'6',
			);
			$fixture    = $this->create_attribute_taxonomy_fixture_for_test( $term_names );

			add_filter(
				'woocommerce_product_attribute_terms',
				$filter_callback
			);

			$exact_query_count = 0;
			$this->track_exact_taxonomy_term_queries_for_test( $fixture['taxonomy'], '6', $exact_query_count );

			$response = $this->search_taxonomy_terms_via_ajax_for_test( $fixture['taxonomy'], '6', 3, 'menu_order' );

			$this->assertSame( 0, $exact_query_count, 'Unsupported filtered argument shapes should not trigger the exact-name term query.' );
			$this->assertSame(
				$resolve_expected(
					array(
						'fixture'    => $fixture,
						'term_names' => $term_names,
					)
				),
				$project_response( $response ),
				$response_assertion_text
			);
		} finally {
			if ( null !== $fixture ) {
				$this->unregister_attribute_taxonomy_fixture_for_test( $fixture );
			}
		}
	}

	/**
	 * Unsupported filtered taxonomy search argument shapes.
	 *
	 * @return array<string, array{Closure, Closure, Closure, string}>
	 */
	public function unsupported_taxonomy_term_search_argument_provider(): array {
		$pluck_names = static fn( $response ) => wp_list_pluck( $response, 'name' );
		$unchanged   = static fn( $response ) => $response;

		$first_three_names = static fn( $context ) => array_slice( $context['term_names'], 0, 3 );
		$offset_names      = static fn( $context ) => array_slice( $context['term_names'], 1, 3 );
		$all_names         = static fn( $context ) => $context['term_names'];
		$first_three_ids   = static fn( $context ) => array_slice( array_values( $context['fixture']['term_ids'] ), 0, 3 );

		return array(
			'string arguments' => array(
				static fn( $args ) => http_build_query( $args ),
				$pluck_names,
				$first_three_names,
				'A string argument shape should retain the broad response.',
			),
			'alternate fields' => array(
				static function ( $args ) {
					$args['fields'] = 'ids';

					return $args;
				},
				$unchanged,
				$first_three_ids,
				'Alternate field shapes should pass through unchanged.',
			),
			'taxonomy array'   => array(
				static function ( $args ) {
					$args['taxonomy'] = array( $args['taxonomy'] );

					return $args;
				},
				$pluck_names,
				$first_three_names,
				'A taxonomy array should retain the broad response.',
			),
			'nonzero offset'   => array(
				static function ( $args ) {
					$args['offset'] = 1;

					return $args;
				},
				$pluck_names,
				$offset_names,
				'A nonzero offset should retain the requested broad window.',
			),
			'absent limit'     => array(
				static function ( $args ) {
					unset( $args['number'] );

					return $args;
				},
				$pluck_names,
				$all_names,
				'An absent limit should retain the unbounded broad response.',
			),
			'non-finite limit' => array(
				static function ( $args ) {
					$args['number'] = 'INF';

					return $args;
				},
				$pluck_names,
				$all_names,
				'A non-finite limit should retain the unbounded broad response.',
			),
			'decimal limit'    => array(
				static function ( $args ) {
					$args['number'] = '3.5';

					return $args;
				},
				$pluck_names,
				$first_three_names,
				'A decimal limit should retain the broad response.',
			),
			'decimal offset'   => array(
				static function ( $args ) {
					$args['offset'] = '0.0';

					return $args;
				},
				$pluck_names,
				$first_three_names,
				'A decimal offset should retain the broad response.',
			),
			'term query error' => array(
				static function ( $args ) {
					$args['taxonomy'] = 'not_a_registered_taxonomy';

					return $args;
				},
				static fn( $response ) => isset( $response['errors']['invalid_taxonomy'] ),
				static fn() => true,
				'A term-query error should pass through unchanged.',
			),
			'competing search' => array(
				static function ( $args ) {
					$args['search'] = 'Candidate';

					return $args;
				},
				$pluck_names,
				$first_three_names,
				'A competing filtered search selector should retain the broad response.',
			),
			'competing name'   => array(
				static function ( $args ) {
					$args['name'] = array(
						'Candidate 6 00',
						'Candidate 6 01',
						'Candidate 6 02',
					);

					return $args;
				},
				$pluck_names,
				$first_three_names,
				'A competing filtered name selector should retain the broad response.',
			),
		);
	}

	/**
	 * @testdox Should leave an empty taxonomy search and hierarchical attribute taxonomy unchanged.
	 */
	public function test_json_search_taxonomy_terms_skips_empty_and_hierarchical_searches(): void {
		$fixture = null;

		try {
			$term_names = array( 'Alpha first', 'Alpha second', 'Alpha third', 'Alpha' );
			$fixture    = $this->create_attribute_taxonomy_fixture_for_test( $term_names );

			$empty_response = $this->search_taxonomy_terms_via_ajax_for_test( $fixture['taxonomy'], '', 3, 'menu_order' );
			$this->assertSame( array_slice( $term_names, 0, 3 ), wp_list_pluck( $empty_response, 'name' ), 'An empty search should retain the broad response.' );

			unregister_taxonomy( $fixture['taxonomy'] );
			register_taxonomy(
				$fixture['taxonomy'],
				array( 'product' ),
				array(
					'hierarchical' => true,
					'capabilities' => array(
						'manage_terms' => 'manage_product_terms',
						'edit_terms'   => 'edit_product_terms',
						'delete_terms' => 'delete_product_terms',
						'assign_terms' => 'assign_product_terms',
					),
				)
			);

			$exact_query_count = 0;
			$this->track_exact_taxonomy_term_queries_for_test( $fixture['taxonomy'], 'Alpha', $exact_query_count );
			$hierarchical_response = $this->search_taxonomy_terms_via_ajax_for_test( $fixture['taxonomy'], 'Alpha', 3, 'menu_order' );

			$this->assertSame( array_slice( $term_names, 0, 3 ), wp_list_pluck( $hierarchical_response, 'name' ), 'A hierarchical attribute taxonomy should retain the broad response.' );
			$this->assertSame( 0, $exact_query_count, 'A hierarchical attribute taxonomy should not trigger an exact-name term query.' );
		} finally {
			if ( null !== $fixture ) {
				$this->unregister_attribute_taxonomy_fixture_for_test( $fixture );
			}
		}
	}

	/**
	 * Count exact-name term queries for a taxonomy during a test.
	 *
	 * The parent test fixture restores ordinary hooks after each test.
	 *
	 * @param string $taxonomy         Taxonomy to observe.
	 * @param string $name             Exact name to observe.
	 * @param int    $exact_query_count Exact-query counter, passed by reference.
	 */
	private function track_exact_taxonomy_term_queries_for_test( string $taxonomy, string $name, int &$exact_query_count ): void {
		add_action(
			'pre_get_terms',
			function ( $query ) use ( $taxonomy, $name, &$exact_query_count ) {
				$query_taxonomies = (array) ( $query->query_vars['taxonomy'] ?? array() );
				$query_names      = (array) ( $query->query_vars['name'] ?? array() );

				if ( in_array( $taxonomy, $query_taxonomies, true ) && in_array( $name, $query_names, true ) ) {
					++$exact_query_count;
				}
			}
		);
	}

	/**
	 * Register a product attribute taxonomy created inside a test.
	 *
	 * @param int $attribute_id Attribute ID.
	 * @return string
	 */
	private function register_attribute_taxonomy_for_test( int $attribute_id ): string {
		global $wc_product_attributes;

		$taxonomy             = wc_attribute_taxonomy_name_by_id( $attribute_id );
		$attribute_taxonomies = wc_get_attribute_taxonomies();

		$wc_product_attributes[ $taxonomy ] = $attribute_taxonomies[ 'id:' . $attribute_id ];

		register_taxonomy(
			$taxonomy,
			array( 'product' ),
			array(
				'capabilities' => array(
					'manage_terms' => 'manage_product_terms',
					'edit_terms'   => 'edit_product_terms',
					'delete_terms' => 'delete_product_terms',
					'assign_terms' => 'assign_product_terms',
				),
			)
		);

		return $taxonomy;
	}

	/**
	 * Create a global product attribute and ordered terms for a test.
	 *
	 * @param string[] $term_names Term names in menu order.
	 * @return array{taxonomy: string, term_ids: array<array-key, int>}
	 */
	private function create_attribute_taxonomy_fixture_for_test( array $term_names ): array {
		$fixture = array(
			'taxonomy' => '',
			'term_ids' => array(),
		);

		try {
			$suffix       = wp_unique_id();
			$attribute_id = wc_create_attribute(
				array(
					'name'     => 'AJAX search fixture ' . $suffix,
					'slug'     => 'ajax_search_' . $suffix,
					'type'     => 'select',
					'order_by' => 'menu_order',
				)
			);

			if ( ! is_int( $attribute_id ) ) {
				throw new RuntimeException( 'The product attribute fixture could not be created.' );
			}

			$fixture['taxonomy'] = $this->register_attribute_taxonomy_for_test( $attribute_id );

			foreach ( $term_names as $menu_order => $term_name ) {
				$term = wp_insert_term( $term_name, $fixture['taxonomy'] );

				if ( is_wp_error( $term ) ) {
					throw new RuntimeException( 'A product attribute term fixture could not be created.' );
				}

				$term_id                           = (int) $term['term_id'];
				$fixture['term_ids'][ $term_name ] = $term_id;
				wc_set_term_order( $term_id, $menu_order, $fixture['taxonomy'] );
			}
		} catch ( Throwable $throwable ) {
			$this->unregister_attribute_taxonomy_fixture_for_test( $fixture );
			throw $throwable;
		}

		return $fixture;
	}

	/**
	 * Unregister the process state for a global product attribute fixture.
	 *
	 * Database writes are rolled back by the parent test case transaction.
	 *
	 * @param array{taxonomy: string, term_ids: array<array-key, int>} $fixture Fixture data.
	 */
	private function unregister_attribute_taxonomy_fixture_for_test( array $fixture ): void {
		global $wc_product_attributes;

		if ( taxonomy_exists( $fixture['taxonomy'] ) ) {
			unregister_taxonomy( $fixture['taxonomy'] );
		}

		unset( $wc_product_attributes[ $fixture['taxonomy'] ] );
	}

	/**
	 * Run an authenticated taxonomy term AJAX search for a test.
	 *
	 * @param string $taxonomy Taxonomy to search.
	 * @param string $term     Search term.
	 * @param int    $limit    Maximum result count.
	 * @param string $orderby  Result ordering.
	 * @return array
	 */
	private function search_taxonomy_terms_via_ajax_for_test( string $taxonomy, string $term, int $limit, string $orderby ): array {
		$original_get     = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Preserve test globals before building the authenticated request.
		$original_post    = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Preserve test globals before building the authenticated request.
		$original_request = $_REQUEST; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Preserve test globals before building the authenticated request.
		$original_user_id = get_current_user_id();

		try {
			$this->_setRole( 'administrator' );
			$_GET = array(
				'security' => wp_create_nonce( 'search-taxonomy-terms' ),
				'taxonomy' => $taxonomy,
				'term'     => $term,
				'limit'    => $limit,
				'orderby'  => $orderby,
			);

			$response = $this->do_ajax( 'woocommerce_json_search_taxonomy_terms' );

			if ( ! is_array( $response ) ) {
				throw new RuntimeException( 'The taxonomy term AJAX response should be an array.' );
			}

			return $response;
		} finally {
			$_GET     = $original_get;
			$_POST    = $original_post;
			$_REQUEST = $original_request;
			wp_set_current_user( $original_user_id );
		}
	}

	/**
	 * Test coupon and recalculation of totals sequences when product prices are tax inclusive.
	 */
	public function test_apply_coupon_with_tax_inclusive_settings() {
		update_option( 'woocommerce_prices_include_tax', 'yes' );
		update_option( 'woocommerce_tax_based_on', 'base' );
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_default_country', 'IN:AP' );

		$tax_rate = array(
			'tax_rate_country' => 'IN',
			'tax_rate_state'   => '',
			'tax_rate'         => '20',
			'tax_rate_name'    => 'tax',
			'tax_rate_order'   => '1',
			'tax_rate_class'   => '',
		);

		WC_Tax::_insert_tax_rate( $tax_rate );

		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( 120 );
		$product->save();

		$coupon = new WC_Coupon();
		$coupon->set_code( '10off' );
		$coupon->set_discount_type( 'percent' );
		$coupon->set_amount( 10 );
		$coupon->save();

		$order = wc_create_order();
		$order->add_product( $product, 1 );

		$container          = wc_get_container();
		$coupons_controller = $container->get( CouponsController::class );
		$taxes_controller   = $container->get( TaxesController::class );

		$item        = current( $order->get_items() );
		$item_id     = $item->get_id();
		$items_array = array(
			'order_item_id'  => array( $item_id ),
			'order_item_qty' => array( $item_id => $item->get_quantity() ),
			'line_subtotal'  => array( $item_id => $item->get_subtotal() ),
			'line_total'     => array( $item_id => $item->get_total() ),
		);

		$calc_taxes_post_variables = array(
			'order_id' => $order->get_id(),
			'items'    => http_build_query( $items_array ),
			'country'  => $tax_rate['tax_rate_country'],
			'state'    => $tax_rate['tax_rate_state'],
		);

		$add_coupon_post_variables = array(
			'order_id' => $order->get_id(),
			'coupon'   => $coupon->get_code(),
		);

		$taxes_controller->calc_line_taxes( $calc_taxes_post_variables );
		$coupons_controller->add_coupon_discount( $add_coupon_post_variables );

		$order = wc_get_order( $order->get_id() );
		$this->assertEquals( 108, $order->get_total() );
	}

	/**
	 * @testdox Should paginate tax rate search results and find rates by location code.
	 */
	public function test_json_search_tax_rates_supports_pagination_and_location_search(): void {
		global $wpdb;

		$this->_setRole( 'administrator' );

		$first_rate_id = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => 'CA',
				'tax_rate'          => '7.2500',
				'tax_rate_name'     => 'Pagination fixture California rate',
				'tax_rate_priority' => 1,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate_order'    => 1,
				'tax_rate_class'    => '',
			)
		);
		WC_Tax::_update_tax_rate_postcodes( $first_rate_id, '90001' );

		$second_rate_id = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => 'NY',
				'tax_rate'          => '8.8750',
				'tax_rate_name'     => 'Pagination fixture New York rate',
				'tax_rate_priority' => 1,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate_order'    => 2,
				'tax_rate_class'    => '',
			)
		);
		WC_Tax::_update_tax_rate_postcodes( $second_rate_id, '10001' );

		try {
			$_GET['security'] = wp_create_nonce( 'search-tax-rates' );
			$_GET['term']     = 'Pagination fixture';
			$_GET['page']     = 1;
			$_GET['per_page'] = 1;

			$response = $this->do_ajax( 'woocommerce_json_search_tax_rates' );

			$this->assertSame( 1, $response['pagination']['page'] );
			$this->assertSame( 1, $response['pagination']['per_page'] );
			$this->assertSame( 2, $response['pagination']['total'] );
			$this->assertSame( 2, $response['pagination']['total_pages'] );
			$this->assertFalse( $response['pagination']['has_prev'] );
			$this->assertTrue( $response['pagination']['has_next'] );
			$this->assertCount( 1, $response['results'] );
			$this->assertSame( $first_rate_id, $response['results'][0]['id'] );

			$_GET['page'] = 2;
			$response     = $this->do_ajax( 'woocommerce_json_search_tax_rates' );

			$this->assertSame( 2, $response['pagination']['page'] );
			$this->assertFalse( $response['pagination']['has_next'] );
			$this->assertTrue( $response['pagination']['has_prev'] );
			$this->assertCount( 1, $response['results'] );
			$this->assertSame( $second_rate_id, $response['results'][0]['id'] );

			$_GET['page'] = 99;
			$response     = $this->do_ajax( 'woocommerce_json_search_tax_rates' );

			$this->assertSame( 2, $response['pagination']['page'] );
			$this->assertCount( 1, $response['results'] );
			$this->assertSame( $second_rate_id, $response['results'][0]['id'] );

			$_GET['term'] = '10001';
			$_GET['page'] = 1;
			$response     = $this->do_ajax( 'woocommerce_json_search_tax_rates' );

			$this->assertSame( 1, $response['pagination']['page'] );
			$this->assertSame( 1, $response['pagination']['per_page'] );
			$this->assertSame( 1, $response['pagination']['total'] );
			$this->assertFalse( $response['pagination']['has_next'] );
			$this->assertCount( 1, $response['results'] );
			$this->assertSame( $second_rate_id, $response['results'][0]['id'] );
			$this->assertSame( 'Pagination fixture New York rate', $response['results'][0]['label'] );
			$this->assertSame( 'US-NY-PAGINATION FIXTURE NEW YORK RATE-1', $response['results'][0]['rate_code'] );
			$this->assertSame( '8.875%', $response['results'][0]['rate_percent'] );
		} finally {
			unset( $_GET['security'], $_GET['term'], $_GET['page'], $_GET['per_page'] );
			$wpdb->delete( $wpdb->prefix . 'woocommerce_tax_rate_locations', array( 'tax_rate_id' => $first_rate_id ) );
			$wpdb->delete( $wpdb->prefix . 'woocommerce_tax_rate_locations', array( 'tax_rate_id' => $second_rate_id ) );
			$wpdb->delete( $wpdb->prefix . 'woocommerce_tax_rates', array( 'tax_rate_id' => $first_rate_id ) );
			$wpdb->delete( $wpdb->prefix . 'woocommerce_tax_rates', array( 'tax_rate_id' => $second_rate_id ) );
			wp_set_current_user( 0 );
		}
	}

	/**
	 * @testdox Should find tax rates by their visible tax class labels.
	 */
	public function test_json_search_tax_rates_supports_tax_class_label_search(): void {
		global $wpdb;

		$this->_setRole( 'administrator' );

		$tax_class              = WC_Tax::create_tax_class( 'Reduced rate', 'reduced-rate' );
		$created_tax_class_slug = is_wp_error( $tax_class ) ? null : $tax_class['slug'];

		$standard_rate_id = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => 'CA',
				'tax_rate'          => '7.2500',
				'tax_rate_name'     => 'California base rate',
				'tax_rate_priority' => 1,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate_order'    => 1,
				'tax_rate_class'    => '',
			)
		);

		$reduced_rate_id = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => 'NY',
				'tax_rate'          => '4.0000',
				'tax_rate_name'     => 'Reduced class rate',
				'tax_rate_priority' => 1,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate_order'    => 2,
				'tax_rate_class'    => 'reduced-rate',
			)
		);

		try {
			$_GET['security'] = wp_create_nonce( 'search-tax-rates' );
			$_GET['page']     = 1;
			$_GET['per_page'] = 100;

			$_GET['term'] = 'Standard';
			$response     = $this->do_ajax( 'woocommerce_json_search_tax_rates' );
			$rate_ids     = array_column( $response['results'], 'id' );

			$this->assertContains( $standard_rate_id, $rate_ids );
			$standard_results = array_filter(
				$response['results'],
				function ( $result ) use ( $standard_rate_id ) {
					return $standard_rate_id === $result['id'];
				}
			);
			$standard_result  = current( $standard_results );
			$this->assertIsArray( $standard_result );
			$this->assertSame( 'Standard', $standard_result['tax_class'] );

			$_GET['term'] = 'Reduced rate';
			$response     = $this->do_ajax( 'woocommerce_json_search_tax_rates' );
			$rate_ids     = array_column( $response['results'], 'id' );

			$this->assertContains( $reduced_rate_id, $rate_ids );
			$reduced_results = array_filter(
				$response['results'],
				function ( $result ) use ( $reduced_rate_id ) {
					return $reduced_rate_id === $result['id'];
				}
			);
			$reduced_result  = current( $reduced_results );
			$this->assertIsArray( $reduced_result );
			$this->assertSame( 'Reduced rate', $reduced_result['tax_class'] );
		} finally {
			unset( $_GET['security'], $_GET['term'], $_GET['page'], $_GET['per_page'] );
			$wpdb->delete( $wpdb->prefix . 'woocommerce_tax_rates', array( 'tax_rate_id' => $standard_rate_id ) );
			$wpdb->delete( $wpdb->prefix . 'woocommerce_tax_rates', array( 'tax_rate_id' => $reduced_rate_id ) );
			if ( $created_tax_class_slug ) {
				WC_Tax::delete_tax_class_by( 'slug', $created_tax_class_slug );
			}
			wp_set_current_user( 0 );
		}
	}

	/**
	 * @testdox Should find tax rates by displayed percentages, rate codes, and fallback labels.
	 */
	public function test_json_search_tax_rates_supports_displayed_value_search(): void {
		global $wpdb;

		$this->_setRole( 'administrator' );

		$named_rate_id = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => 'NY',
				'tax_rate'          => '8.8750',
				'tax_rate_name'     => 'Displayed value fixture rate',
				'tax_rate_priority' => 1,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate_order'    => 1,
				'tax_rate_class'    => '',
			)
		);

		$unnamed_rate_id = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'ZZ',
				'tax_rate_state'    => 'ZZ',
				'tax_rate'          => '3.5000',
				'tax_rate_name'     => '',
				'tax_rate_priority' => 1,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate_order'    => 2,
				'tax_rate_class'    => '',
			)
		);

		try {
			$_GET['security'] = wp_create_nonce( 'search-tax-rates' );
			$_GET['page']     = 1;
			$_GET['per_page'] = 100;

			// The results table shows "8.875%", so that string has to find the rate.
			$_GET['term'] = '8.875%';
			$response     = $this->do_ajax( 'woocommerce_json_search_tax_rates' );

			$this->assertContains( $named_rate_id, array_column( $response['results'], 'id' ) );

			// The full rate code is derived from several columns and must be searchable as shown.
			$_GET['term'] = 'US-NY-DISPLAYED VALUE FIXTURE RATE-1';
			$response     = $this->do_ajax( 'woocommerce_json_search_tax_rates' );

			$this->assertSame( 1, $response['pagination']['total'] );
			$this->assertSame( $named_rate_id, $response['results'][0]['id'] );

			$_GET['term'] = 'us-ny-displayed value';
			$response     = $this->do_ajax( 'woocommerce_json_search_tax_rates' );

			$this->assertContains( $named_rate_id, array_column( $response['results'], 'id' ) );

			// Rates without a name are shown under the store's tax or VAT label.
			$_GET['term'] = WC()->countries->tax_or_vat();
			$response     = $this->do_ajax( 'woocommerce_json_search_tax_rates' );

			$this->assertContains( $unnamed_rate_id, array_column( $response['results'], 'id' ) );

			$_GET['term'] = 'ZZ-ZZ-TAX-1';
			$response     = $this->do_ajax( 'woocommerce_json_search_tax_rates' );

			$this->assertSame( 1, $response['pagination']['total'] );
			$this->assertSame( $unnamed_rate_id, $response['results'][0]['id'] );
			$this->assertSame( 'ZZ-ZZ-TAX-1', $response['results'][0]['rate_code'] );
		} finally {
			unset( $_GET['security'], $_GET['term'], $_GET['page'], $_GET['per_page'] );
			$wpdb->delete( $wpdb->prefix . 'woocommerce_tax_rates', array( 'tax_rate_id' => $named_rate_id ) );
			$wpdb->delete( $wpdb->prefix . 'woocommerce_tax_rates', array( 'tax_rate_id' => $unnamed_rate_id ) );
			wp_set_current_user( 0 );
		}
	}

	/**
	 * @testdox Should return each tax rate once when listing results without a search term.
	 */
	public function test_json_search_tax_rates_without_a_term_lists_all_rates(): void {
		global $wpdb;

		$this->_setRole( 'administrator' );

		$first_rate_id = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => 'CA',
				'tax_rate'          => '7.2500',
				'tax_rate_name'     => 'Unfiltered listing fixture one',
				'tax_rate_priority' => 1,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate_order'    => 1,
				'tax_rate_class'    => '',
			)
		);
		WC_Tax::_update_tax_rate_postcodes( $first_rate_id, '90001' );

		$second_rate_id = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => 'NY',
				'tax_rate'          => '8.8750',
				'tax_rate_name'     => 'Unfiltered listing fixture two',
				'tax_rate_priority' => 1,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate_order'    => 2,
				'tax_rate_class'    => '',
			)
		);
		WC_Tax::_update_tax_rate_postcodes( $second_rate_id, '10001,10002,10003' );

		$expected_total = absint( $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}woocommerce_tax_rates" ) );

		try {
			$_GET['security'] = wp_create_nonce( 'search-tax-rates' );
			$_GET['term']     = '';
			$_GET['page']     = 1;
			$_GET['per_page'] = 100;

			$response = $this->do_ajax( 'woocommerce_json_search_tax_rates' );
			$rate_ids = array_column( $response['results'], 'id' );

			// A rate with several postcodes must still be counted once.
			$this->assertSame( $expected_total, $response['pagination']['total'] );
			$this->assertContains( $first_rate_id, $rate_ids );
			$this->assertContains( $second_rate_id, $rate_ids );
			$this->assertSame( count( $rate_ids ), count( array_unique( $rate_ids ) ) );
		} finally {
			unset( $_GET['security'], $_GET['term'], $_GET['page'], $_GET['per_page'] );
			$wpdb->delete( $wpdb->prefix . 'woocommerce_tax_rate_locations', array( 'tax_rate_id' => $first_rate_id ) );
			$wpdb->delete( $wpdb->prefix . 'woocommerce_tax_rate_locations', array( 'tax_rate_id' => $second_rate_id ) );
			$wpdb->delete( $wpdb->prefix . 'woocommerce_tax_rates', array( 'tax_rate_id' => $first_rate_id ) );
			$wpdb->delete( $wpdb->prefix . 'woocommerce_tax_rates', array( 'tax_rate_id' => $second_rate_id ) );
			wp_set_current_user( 0 );
		}
	}

	/**
	 * @testdox Applying a coupon in the order editor calculates the discount from a manually edited line total.
	 */
	public function test_add_coupon_discount_uses_manually_edited_line_total() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( 100 );
		$product->save();

		$coupon = new WC_Coupon();
		$coupon->set_code( '10off-edited' );
		$coupon->set_discount_type( 'percent' );
		$coupon->set_amount( 10 );
		$coupon->save();

		$order = wc_create_order();
		$order->add_product( $product, 1 );
		$order->calculate_totals();
		foreach ( $order->get_items() as $item ) {
			$item->set_total( 50 );
			$item->save();
		}
		$order->calculate_totals();
		$order->save();

		wc_get_container()->get( CouponsController::class )->add_coupon_discount(
			array(
				'order_id' => $order->get_id(),
				'coupon'   => $coupon->get_code(),
			)
		);

		$order = wc_get_order( $order->get_id() );
		$item  = current( $order->get_items() );
		$this->assertEquals( 50, $item->get_subtotal(), 'The edited line total should become the new pre-discount price' );
		$this->assertEquals( 45, $item->get_total(), 'The discount should be taken off the edited price' );
		$this->assertEquals( 45, $order->get_total() );
	}

	/**
	 * @testdox Product search decodes URL-encoded characters before returning plain text names.
	 * @dataProvider product_search_name_provider
	 *
	 * @param string $search_term          Product search term.
	 * @param string $product_name         Product name.
	 * @param string $expected_result_name Expected product name in the response.
	 */
	public function test_json_search_products_returns_plain_text_names( string $search_term, string $product_name, string $expected_result_name ): void {
		$this->_setRole( 'administrator' );

		$product = WC_Helper_Product::create_simple_product();
		$product->set_name( $product_name );
		$product->save();

		$_GET['term']     = $search_term;
		$_GET['include']  = array( $product->get_id() );
		$_GET['security'] = wp_create_nonce( 'search-products' );

		try {
			$response = $this->do_ajax( 'woocommerce_json_search_products' );
		} finally {
			unset( $_GET['term'], $_GET['include'], $_GET['security'] );
		}

		$this->assertSame(
			sprintf( '%s (%s)', $expected_result_name, $product->get_sku() ),
			$response[ $product->get_id() ],
			'Product search should return a stripped, plain text product name.'
		);
	}

	/**
	 * Product names used to verify AJAX search response formatting.
	 *
	 * @return array<string, array<string>>
	 */
	public function product_search_name_provider(): array {
		return array(
			'plain punctuation'    => array( 'Ben', "Ben & Jerry's", "Ben & Jerry's" ),
			'URL-encoded space'    => array( 'Coffee', 'Coffee%20Mug', 'Coffee Mug' ),
			'URL-encoded HTML tag' => array( 'Text', 'Text %3Cspan%3Einside%3C/span%3E', 'Text inside' ),
			'HTML tag'             => array( 'Text', 'Text <span>inside</span>', 'Text inside' ),
		);
	}

	/**
	 * @testdox Customer search escapes HTML in customer names.
	 *
	 * @throws Automattic\WooCommerce\Internal\DependencyManagement\ContainerException If the LegacyProxy cannot be retrieved.
	 */
	public function test_json_search_customers_escapes_html_in_names(): void {
		$legacy_proxy = wc_get_container()->get( LegacyProxy::class );

		try {
			$legacy_proxy->reset();
			$legacy_proxy->register_function_mocks(
				array(
					'check_ajax_referer' => fn () => true,
				)
			);

			$customer = WC_Helper_Customer::create_customer( 'test1', 'pass1', 'test1@example.com' );
			$customer->set_first_name( 'Test' );
			$customer->set_last_name( '<img src=x onerror=alert(1)>' );
			$customer->save();

			wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
			$_GET['term'] = $customer->get_id();

			$response = $this->do_ajax( 'woocommerce_json_search_customers' );
		} finally {
			unset( $_GET['term'] );
			wp_set_current_user( 0 );
			$legacy_proxy->reset();
		}

		$this->assertSame(
			sprintf( 'Test &lt;img src=x onerror=alert(1)&gt; (#%1$d &ndash; test1@example.com)', $customer->get_id() ),
			$response[ $customer->get_id() ],
			'Customer search results should contain escaped names.'
		);
	}

	/**
	 * Describe JSON search, particularly as it relates to handling searches for users in a
	 * multisite context (it should generally not be possible to retrieve information about
	 * users who have not been added to the current blog).
	 *
	 * @throws Automattic\WooCommerce\Internal\DependencyManagement\ContainerException If the LegacyProxy cannot be retrieved.
	 */
	public function test_json_search_customers(): void {
		$this->markTestSkipped( 'Skipping this test temporarily due to intermittent failures. Needs proper investigation.' );

		// This class does not inherit from WC_Unit_Test_Case, so we're handling the legacy proxy mechanics ourselves.
		$legacy_proxy = wc_get_container()->get( LegacyProxy::class );
		$legacy_proxy->reset();

		$is_member_of_blog    = true;
		$is_multisite         = false;
		$manage_network_users = false;

		$legacy_proxy->register_function_mocks(
			array(
				'check_ajax_referer'     => fn () => true,
				'is_multisite'           => function () use ( &$is_multisite ) {
					return $is_multisite;
				},
				'is_user_member_of_blog' => function () use ( &$is_member_of_blog ) {
					return $is_member_of_blog;
				},
				'user_can'               => function ( $user_id, $capability ) use ( &$manage_network_users ) {
					if ( 'manage_network_users' === $capability ) {
						return $manage_network_users;
					}
					// Return true for other capabilities since we're testing with an admin user.
					return true;
				},
			)
		);

		$customer_id = WC_Helper_Customer::create_customer( 'test1', 'pass1', 'test1@example.com' )->get_id();
		$admin_id    = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );
		$_GET['term'] = $customer_id;

		$response = $this->do_ajax( 'woocommerce_json_search_customers' );
		$this->assertEquals(
			$customer_id,
			key( $response ),
			'If an admin searches for a specific customer ID, and the customer is part of the same blog, it should be possible to retrieve their details.'
		);

		// Let's repeat the test, but simulate being inside a multisite network where the user is not a member of the blog.
		$is_member_of_blog = false;
		$is_multisite      = true;
		$response          = $this->do_ajax( 'woocommerce_json_search_customers' );
		$this->assertEmpty(
			$response,
			'If an admin searches for a specific customer ID, and the customer is not part of the same blog, then it should NOT be possible to retrieve their details.'
		);

		// Clean-up.
		unset( $_GET['term'] );
		wp_set_current_user( 0 );
		$legacy_proxy->reset();
	}

	/**
	 * @testdox Should only hide users from the REST API key owner search for a shop manager tagging the request with the API Keys context.
	 * @param string $current_role Role of the user performing the search.
	 * @param bool   $with_context Whether the request is tagged with the API Keys search context.
	 * @param string $target_role Role of the user being searched for, or "self" to search for the current user.
	 * @param bool   $expect_visible Whether the target user should appear in the results.
	 * @testWith ["administrator", true, "shop_manager", true]
	 *           ["administrator", false, "shop_manager", true]
	 *           ["shop_manager", true, "customer", true]
	 *           ["shop_manager", true, "shop_manager", false]
	 *           ["shop_manager", false, "shop_manager", true]
	 *           ["shop_manager", true, "administrator", false]
	 *           ["shop_manager", true, "subscriber", false]
	 *           ["shop_manager", true, "self", true]
	 */
	public function test_json_search_api_key_users_filters_by_role_and_context( string $current_role, bool $with_context, string $target_role, bool $expect_visible ): void {
		$current_user_id = self::factory()->user->create( array( 'role' => $current_role ) );
		$target_id       = 'customer' === $target_role
			? WC_Helper_Customer::create_customer( 'api-key-target', 'pass1', 'api-key-target@example.com' )->get_id()
			: ( 'self' === $target_role ? $current_user_id : self::factory()->user->create( array( 'role' => $target_role ) ) );

		try {
			wp_set_current_user( $current_user_id );
			$_GET['security'] = wp_create_nonce( 'search-customers' );
			$_GET['term']     = (string) $target_id;
			if ( $with_context ) {
				$_GET['context'] = 'admin_rest_api_keys';
			}

			// WC_Admin_API_Keys normally loads via WC_Admin::includes() on 'init', which only runs on
			// a real admin request. The ajax test harness never flips is_admin() to true until after
			// 'init' has already fired, so nothing hooks its search filter unless we load it here.
			new WC_Admin_API_Keys();

			$response = $this->do_ajax( 'woocommerce_json_search_customers' );

			if ( $expect_visible ) {
				$this->assertArrayHasKey( $target_id, $response );
			} else {
				$this->assertArrayNotHasKey( $target_id, $response );
			}
		} finally {
			unset( $_GET['security'], $_GET['term'], $_GET['context'] );
			wp_set_current_user( 0 );
		}
	}

	/**
	 * Describes the behavior of the `get_customer_details` ajax endpoint, particularly in relation to
	 * permissions of the requesting user.
	 *
	 * @throws Automattic\WooCommerce\Internal\DependencyManagement\ContainerException If the LegacyProxy cannot be retrieved.
	 */
	public function test_get_customer_details(): void {
		// This class does not inherit from WC_Unit_Test_Case, so we're handling the legacy proxy mechanics ourselves.
		$legacy_proxy = wc_get_container()->get( LegacyProxy::class );
		$legacy_proxy->reset();

		$customer_id       = 0;
		$is_member_of_blog = true;
		$is_multisite      = true;

		$legacy_proxy->register_function_mocks(
			array(
				'check_ajax_referer'     => fn () => true,
				'is_multisite'           => function () use ( &$is_multisite ) {
					return $is_multisite;
				},
				'is_user_member_of_blog' => function () use ( &$is_member_of_blog ) {
					return $is_member_of_blog;
				},
				'filter_input'           => function ( int $method, string $key, int $filter = FILTER_DEFAULT, $options = 0 ) use ( &$customer_id ) {
					if ( INPUT_POST === $method && 'user_id' === $key ) {
						return $customer_id;
					}

					return filter_input( $method, $key, $filter, $options );
				},
				'wp_die'                 => fn () => '',
			)
		);

		$customer_id = WC_Helper_Customer::create_customer( 'test2', 'pass2', 'test2@example.com' )->get_id();
		$admin_id    = self::factory()->user->create( array( 'role' => 'administrator' ) );

		wp_set_current_user( $admin_id );
		$_POST['user_id'] = $customer_id;

		$response = $this->do_ajax( 'woocommerce_get_customer_details' );
		$this->assertIsArray(
			$response,
			'If the customer is part of the blog, an array of information is supplied.'
		);

		$is_member_of_blog = false;
		$response          = $this->do_ajax( 'woocommerce_get_customer_details' );
		$this->assertNull(
			$response,
			'If the customer is not part of the blog, we do not get back any customer information (in reality, the request was ended with wp_die).'
		);
	}

	/**
	 * @testdox Should fire internal_woocommerce_cart_item_added_from_user_request when adding an item via AJAX.
	 */
	public function test_add_to_cart_fires_cart_item_added_from_user_request(): void {
		$product = WC_Helper_Product::create_simple_product();

		$_POST['product_id'] = $product->get_id();
		$_POST['quantity']   = 3;

		$captured_args = array();
		$callback      = function ( $product_id, $quantity ) use ( &$captured_args ) {
			$captured_args = array(
				'product_id' => $product_id,
				'quantity'   => $quantity,
			);
		};

		add_action( 'internal_woocommerce_cart_item_added_from_user_request', $callback, 10, 2 );

		$this->do_ajax( 'woocommerce_add_to_cart' );

		$this->assertNotEmpty( $captured_args, 'The action should have been fired' );
		$this->assertSame( $product->get_id(), $captured_args['product_id'] );
		$this->assertEquals( 3, $captured_args['quantity'] );

		remove_action( 'internal_woocommerce_cart_item_added_from_user_request', $callback );

		WC()->cart->empty_cart();
		unset( $_POST['product_id'], $_POST['quantity'] );
		$product->delete( true );
	}

	/**
	 * @testdox Should fire internal_woocommerce_cart_item_added_from_user_request with variation ID when adding a variation via AJAX.
	 */
	public function test_add_to_cart_fires_cart_item_added_from_user_request_for_variation(): void {
		$product = new \WC_Product_Variable();
		$product->set_name( 'Test Variable Product' );
		$attribute = WC_Helper_Product::create_product_attribute_object( 'color', array( 'blue' ) );
		$product->set_attributes( array( $attribute ) );
		$product->save();

		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $product->get_id() );
		$variation->set_attributes( array( 'pa_color' => 'blue' ) );
		$variation->set_regular_price( 10 );
		$variation->save();

		$_POST['product_id'] = $variation->get_id();
		$_POST['quantity']   = 2;

		$captured_args = array();
		$callback      = function ( $product_id, $quantity ) use ( &$captured_args ) {
			$captured_args = array(
				'product_id' => $product_id,
				'quantity'   => $quantity,
			);
		};

		add_action( 'internal_woocommerce_cart_item_added_from_user_request', $callback, 10, 2 );

		$this->do_ajax( 'woocommerce_add_to_cart' );

		$this->assertNotEmpty( $captured_args, 'The action should have been fired' );
		$this->assertSame( $variation->get_id(), $captured_args['product_id'], 'The product_id should be the variation ID, not the parent product ID' );
		$this->assertEquals( 2, $captured_args['quantity'] );

		remove_action( 'internal_woocommerce_cart_item_added_from_user_request', $callback );

		WC()->cart->empty_cart();
		unset( $_POST['product_id'], $_POST['quantity'] );
		$variation->delete( true );
		$product->delete( true );
	}

	/**
	 * @testdox Should fire internal_woocommerce_cart_item_removed_from_user_request when removing an item via AJAX.
	 */
	public function test_remove_from_cart_fires_cart_item_removed_from_user_request(): void {
		$product = WC_Helper_Product::create_simple_product();

		WC()->cart->empty_cart();
		$cart_item_key = WC()->cart->add_to_cart( $product->get_id(), 1 );

		$_POST['cart_item_key'] = $cart_item_key;

		$captured_args = array();
		$callback      = function ( $key, $cart ) use ( &$captured_args ) {
			$captured_args = array(
				'cart_item_key' => $key,
				'cart'          => $cart,
			);
		};

		add_action( 'internal_woocommerce_cart_item_removed_from_user_request', $callback, 10, 2 );

		$this->do_ajax( 'woocommerce_remove_from_cart' );

		$this->assertNotEmpty( $captured_args, 'The action should have been fired' );
		$this->assertSame( $cart_item_key, $captured_args['cart_item_key'] );
		$this->assertInstanceOf( WC_Cart::class, $captured_args['cart'] );

		remove_action( 'internal_woocommerce_cart_item_removed_from_user_request', $callback );

		WC()->cart->empty_cart();
		unset( $_POST['cart_item_key'] );
		$product->delete( true );
	}

	/**
	 * @testdox Should clear variation sale dates when bulk schedule dates are blank.
	 * @group ajax
	 */
	public function test_bulk_sale_schedule_clears_blank_dates(): void {
		$variation = new WC_Product_Variation();
		$variation->set_date_on_sale_from( '2026-06-01 00:00:00' );
		$variation->set_date_on_sale_to( '2026-06-30 23:59:59' );
		$variation->save();

		$method = new ReflectionMethod( WC_AJAX::class, 'variation_bulk_action_variable_sale_schedule' );
		$method->setAccessible( true );

		$method->invokeArgs(
			null,
			array(
				array( $variation->get_id() ),
				array(
					'date_from' => '',
					'date_to'   => '',
				),
			)
		);

		$variation = wc_get_product( $variation->get_id() );

		$this->assertNull( $variation->get_date_on_sale_from( 'edit' ), 'The sale start date should be cleared when the bulk action start date is blank.' );
		$this->assertNull( $variation->get_date_on_sale_to( 'edit' ), 'The sale end date should be cleared when the bulk action end date is blank.' );

		$variation->delete( true );
	}

	/**
	 * @testdox Should set variation sale prices from their regular prices.
	 * @testWith ["100", "10", "", "90"]
	 *           ["100", "10%", "", "90"]
	 *           ["100.55", "10.25", "", "90.3"]
	 *           ["100.55", "10.5%", "", "89.99"]
	 *           ["45", "23.5%", "", "34.43"]
	 *           ["5", "10", "", "0"]
	 *           ["", "10%", "", ""]
	 *           ["100", "0", "25", ""]
	 *           ["100", "0%", "25", ""]
	 *           ["100", "", "25", "25"]
	 *           ["100", "invalid", "25", "25"]
	 *           ["100", "-10", "25", "25"]
	 *
	 * @param string $regular_price Regular price.
	 * @param string $adjustment Price adjustment.
	 * @param string $sale_price Existing sale price.
	 * @param string $expected_sale_price Expected sale price.
	 */
	public function test_bulk_sale_price_from_regular_price( string $regular_price, string $adjustment, string $sale_price, string $expected_sale_price ): void {
		$variation = new WC_Product_Variation();
		$variation->set_regular_price( $regular_price );
		$variation->set_sale_price( $sale_price );
		$variation->save();

		$method = new ReflectionMethod( WC_AJAX::class, 'variation_bulk_action_variable_sale_price_from_regular_price' );
		$method->setAccessible( true );
		$method->invokeArgs( null, array( array( $variation->get_id() ), array( 'value' => $adjustment ) ) );

		$variation = wc_get_product( $variation->get_id() );

		$this->assertSame( $expected_sale_price, $variation->get_sale_price( 'edit' ), 'The sale price should be calculated from the regular price.' );
	}

	/**
	 * @testdox Should not decrease variation prices below zero with the bulk edit action.
	 * @testWith ["regular_price", "15", "0"]
	 *           ["regular_price", "150%", "0"]
	 *           ["regular_price", "4", "6"]
	 *           ["regular_price", "25%", "7.5"]
	 *           ["sale_price", "15", "0"]
	 *
	 * @param string $field Price field to decrease: regular_price or sale_price.
	 * @param string $decrease Amount or percentage to decrease the price by.
	 * @param string $expected_price Expected price after the decrease.
	 */
	public function test_bulk_price_decrease_does_not_go_below_zero( string $field, string $decrease, string $expected_price ): void {
		$this->_setRole( 'administrator' );

		$product = new WC_Product_Variable();
		$product->save();

		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $product->get_id() );
		if ( 'sale_price' === $field ) {
			// The sale price must stay below the regular price, or it is cleared on save.
			$variation->set_regular_price( '20' );
			$variation->set_sale_price( '10' );
		} else {
			$variation->set_regular_price( '10' );
		}
		$variation->save();

		$_POST['security']    = wp_create_nonce( 'bulk-edit-variations' );
		$_POST['product_id']  = $product->get_id();
		$_POST['bulk_action'] = "variable_{$field}_decrease";
		$_POST['data']        = array( 'value' => $decrease );

		$this->do_ajax( 'woocommerce_bulk_edit_variations' );

		$variation = wc_get_product( $variation->get_id() );

		$this->assertSame( $expected_price, $variation->{"get_$field"}( 'edit' ), 'The decreased price should not be negative.' );
	}

	/**
	 * @testdox Adding a custom field renders a Delete button with a valid delete nonce.
	 */
	public function test_order_add_meta_delete_button_uses_name_value_nonce(): void {
		$this->_setRole( 'administrator' );
		$order = WC_Helper_Order::create_order();

		$_POST['_ajax_nonce-add-meta'] = wp_create_nonce( 'add-meta' );
		$_POST['order_id']             = $order->get_id();
		$_POST['metakeyinput']         = 'my_test_key';
		$_POST['metavalue']            = 'my_test_value';

		$output_buffering_level = ob_get_level();

		try {
			// Note that _handleAjax makes use of output buffering, which the die
			// handler usually cleans up; the finally block below closes only any
			// buffer it leaves dangling so the buffer level stays balanced.
			$this->_handleAjax( 'woocommerce_order_add_meta' );
		} catch ( WPAjaxDieContinueException $e ) {
			unset( $e );
		} finally {
			while ( ob_get_level() > $output_buffering_level ) {
				ob_end_clean();
			}
		}

		$this->assertStringContainsString(
			'::_ajax_nonce=',
			(string) $this->_last_response,
			'Delete button should use the _ajax_nonce= token.'
		);
	}

	/**
	 * @testdox Update order review reports errors separately from the legacy result and preserves reload behavior.
	 * @dataProvider update_order_review_notice_cases_provider
	 *
	 * @param array[]       $notices             Notices to add during the checkout update.
	 * @param string        $expected_result     Expected legacy AJAX result, which only reports whether a notice was rendered.
	 * @param bool          $expected_has_errors Expected error flag.
	 * @param bool          $reload_checkout     Whether the callback requests a checkout reload.
	 * @param string[]|null $rendered_types      Notice types a `woocommerce_notice_types` filter keeps, or null for no filter. An empty list suppresses every notice, the way Funnel Builder does on AJAX requests.
	 * @param bool          $as_iterator         Whether the filter returns the types as an `ArrayIterator` instead of an array.
	 */
	public function test_update_order_review_classifies_notices( array $notices, string $expected_result, bool $expected_has_errors, bool $reload_checkout, ?array $rendered_types = null, bool $as_iterator = false ): void {
		$product            = null;
		$original_post      = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Restored after the AJAX fixture.
		$original_customer  = clone WC()->customer;
		$session_keys       = array( 'chosen_shipping_methods', 'chosen_payment_method', 'reload_checkout', 'refresh_totals', 'customer' );
		$original_session   = array();
		$captured_post_data = null;
		$post_data          = 'payment_method=test-gateway';

		foreach ( $session_keys as $session_key ) {
			$original_session[ $session_key ] = array(
				'exists' => isset( WC()->session->{$session_key} ),
				'value'  => WC()->session->get( $session_key ),
			);
		}

		try {
			wc_clear_notices();
			unset( WC()->session->reload_checkout, WC()->session->refresh_totals );
			WC()->cart->empty_cart();

			$product       = WC_Helper_Product::create_simple_product();
			$cart_item_key = WC()->cart->add_to_cart( $product->get_id(), 1 );
			$this->assertNotFalse( $cart_item_key, 'The checkout update fixture product should be added to the cart.' );

			$callback = static function ( $received_post_data ) use ( $notices, $reload_checkout, &$captured_post_data ) {
				$captured_post_data = $received_post_data;
				foreach ( $notices as $notice ) {
					wc_add_notice( $notice['message'], $notice['type'] );
				}
				if ( $reload_checkout ) {
					WC()->session->set( 'reload_checkout', true );
				}
			};
			add_action( 'woocommerce_checkout_update_order_review', $callback, 10, 1 );

			if ( null !== $rendered_types ) {
				add_filter(
					'woocommerce_notice_types',
					static function () use ( $rendered_types, $as_iterator ) {
						return $as_iterator ? new ArrayIterator( $rendered_types ) : $rendered_types;
					}
				);
			}

			$_POST = array(
				'security'  => wp_create_nonce( 'update-order-review' ),
				'post_data' => $post_data,
			);

			$response = $this->do_ajax( 'woocommerce_update_order_review' );

			$this->assertIsArray( $response, 'The checkout update should return a JSON array.' );
			$this->assertSame( $post_data, $captured_post_data, 'The public update hook should receive the exact posted checkout data.' );
			$this->assertSame( $expected_result, $response['result'], 'The legacy result should keep reporting whether any notice was rendered.' );
			$this->assertSame( $expected_has_errors, $response['has_errors'], 'Only a response containing an error notice should report errors.' );
			$this->assertSame( $reload_checkout, $response['reload'], 'The response should preserve the requested reload state.' );
			$this->assertArrayHasKey( '.woocommerce-checkout-review-order-table', $response['fragments'], 'The order review fragment should remain present.' );
			$this->assertArrayHasKey( '.woocommerce-checkout-payment', $response['fragments'], 'The checkout payment fragment should remain present.' );

			if ( $reload_checkout || array() === $rendered_types || empty( $notices ) ) {
				$this->assertSame( '', $response['messages'], 'The response should carry no rendered notices.' );
			} else {
				foreach ( $notices as $notice ) {
					if ( null !== $rendered_types && ! in_array( $notice['type'], $rendered_types, true ) ) {
						$this->assertStringNotContainsString( $notice['message'], $response['messages'], 'The response should leave out notice types the filter removed.' );
						continue;
					}
					$this->assertStringContainsString( $notice['message'], $response['messages'], 'The response should retain each rendered notice message.' );
					$this->assertStringContainsString( $notice['class'], $response['messages'], 'The response should retain each rendered notice type.' );
				}
			}
		} finally {
			wc_clear_notices();
			WC()->cart->empty_cart();
			if ( $product instanceof WC_Product ) {
				$product->delete( true );
			}
			WC()->customer = $original_customer;
			foreach ( $original_session as $session_key => $session_state ) {
				if ( $session_state['exists'] ) {
					WC()->session->set( $session_key, $session_state['value'] );
				} else {
					unset( WC()->session->{$session_key} );
				}
			}
			$_POST = $original_post;
		}
	}

	/**
	 * Data provider for update order review notice classification.
	 *
	 * The legacy result stays `failure` whenever a notice was rendered, whatever its type, so only
	 * the error flag tells a real failure apart from a success or info notice. Both report what
	 * rendered, so a queued error that a filter keeps off the page counts for neither, even when
	 * the filter still lets other notice types through.
	 *
	 * @return array[]
	 */
	public static function update_order_review_notice_cases_provider(): array {
		return array(
			'no notices'                     => array(
				array(),
				'success',
				false,
				false,
			),
			'success notice'                 => array(
				array(
					array(
						'type'    => 'success',
						'message' => 'Coupon applied.',
						'class'   => 'woocommerce-message',
					),
				),
				'failure',
				false,
				false,
			),
			'neutral notice'                 => array(
				array(
					array(
						'type'    => 'notice',
						'message' => 'Address details updated.',
						'class'   => 'woocommerce-info',
					),
				),
				'failure',
				false,
				false,
			),
			'error notice'                   => array(
				array(
					array(
						'type'    => 'error',
						'message' => 'A checkout error occurred.',
						'class'   => 'woocommerce-error',
					),
				),
				'failure',
				true,
				false,
			),
			'mixed notices with an error'    => array(
				array(
					array(
						'type'    => 'success',
						'message' => 'Coupon applied.',
						'class'   => 'woocommerce-message',
					),
					array(
						'type'    => 'error',
						'message' => 'A checkout error occurred.',
						'class'   => 'woocommerce-error',
					),
				),
				'failure',
				true,
				false,
			),
			'error notice with reload'       => array(
				array(
					array(
						'type'    => 'error',
						'message' => 'Payment method configuration changed.',
						'class'   => 'woocommerce-error',
					),
				),
				'success',
				false,
				true,
			),
			'error notice kept off the page' => array(
				array(
					array(
						'type'    => 'error',
						'message' => 'A checkout error occurred.',
						'class'   => 'woocommerce-error',
					),
				),
				'success',
				false,
				false,
				array(),
			),
			'error notice kept off the page beside a success notice' => array(
				array(
					array(
						'type'    => 'success',
						'message' => 'Coupon applied.',
						'class'   => 'woocommerce-message',
					),
					array(
						'type'    => 'error',
						'message' => 'A checkout error occurred.',
						'class'   => 'woocommerce-error',
					),
				),
				'failure',
				false,
				false,
				array( 'success', 'notice' ),
			),
			'error notice through a filter returning an iterator' => array(
				array(
					array(
						'type'    => 'error',
						'message' => 'A checkout error occurred.',
						'class'   => 'woocommerce-error',
					),
				),
				'failure',
				true,
				false,
				array( 'error', 'success', 'notice' ),
				true,
			),
		);
	}

	/**
	 * Data provider for test_product_ordering.
	 *
	 * Columns: sorting_idx, previd_idx (-1 = none), nextid_idx (-1 = none), expected menu_orders [P1..P5].
	 */
	public function product_ordering_provider(): array {
		return array(
			'last to first'             => array( 4, -1, 0, array( 2, 3, 4, 5, 1 ) ),
			'first to last'             => array( 0, 4, -1, array( 5, 1, 2, 3, 4 ) ),
			'middle one position left'  => array( 2, 0, 1, array( 1, 3, 2, 4, 5 ) ),
			'middle one position right' => array( 2, 3, 4, array( 1, 2, 4, 3, 5 ) ),
			'middle to first'           => array( 2, -1, 0, array( 2, 3, 1, 4, 5 ) ),
			'middle to last'            => array( 2, 4, -1, array( 1, 2, 5, 3, 4 ) ),
			'drop in place'             => array( 2, 1, 3, array( 1, 2, 3, 4, 5 ) ),
		);
	}

	/**
	 * @testdox 'product_ordering' (legacy algorithm) moves a product to the correct position and shifts the affected range.
	 * @dataProvider product_ordering_provider
	 *
	 * @param int   $sorting_idx     Index (0-based) of the product being dragged.
	 * @param int   $previd_idx      Index of the product immediately before the drop target, or -1 if dropped at the top.
	 * @param int   $nextid_idx      Index of the product immediately after the drop target, or -1 if dropped at the bottom.
	 * @param int[] $expected_orders Expected menu_order values indexed by original product position [P1..P5].
	 */
	public function test_product_ordering_using_legacy_algorithm( int $sorting_idx, int $previd_idx, int $nextid_idx, array $expected_orders ): void {
		global $wpdb;

		$this->_setRole( 'administrator' );
		$this->setExpectedDeprecated( 'woocommerce_after_single_product_ordering' );

		// Attach a listener to force the legacy branching path.
		$legacy_hook = function () {};
		add_action( 'woocommerce_after_single_product_ordering', $legacy_hook );

		$products = array();
		for ( $i = 1; $i <= 5; ++$i ) {
			$product                 = WC_Helper_Product::create_simple_product();
			$product_id              = $product->get_id();
			$products[ $product_id ] = $product;
			wp_update_post(
				array(
					'ID'         => $product_id,
					'menu_order' => $i,
				)
			);
		}
		$product_ids = array_keys( $products );

		$_POST['security'] = wp_create_nonce( 'product-ordering' );
		$_POST['id']       = $product_ids[ $sorting_idx ];
		$_POST['previd']   = $previd_idx >= 0 ? $product_ids[ $previd_idx ] : 0;
		$_POST['nextid']   = $nextid_idx >= 0 ? $product_ids[ $nextid_idx ] : 0;

		$this->do_ajax( 'woocommerce_product_ordering' );

		unset( $_POST['security'], $_POST['id'], $_POST['previd'], $_POST['nextid'] );
		remove_action( 'woocommerce_after_single_product_ordering', $legacy_hook );

		foreach ( $product_ids as $idx => $product_id ) {
			$actual = (int) $wpdb->get_var( $wpdb->prepare( "SELECT menu_order FROM {$wpdb->posts} WHERE ID = %d", $product_id ) );
			$this->assertSame( $expected_orders[ $idx ], $actual, "Product at index {$idx} has wrong menu_order." );
			$products[ $product_id ]->delete( true );
		}
	}

	/**
	 * @testdox 'product_ordering' (range algorithm) moves a product to the correct position and shifts the affected range.
	 * @dataProvider product_ordering_provider
	 *
	 * @param int   $sorting_idx     Index (0-based) of the product being dragged.
	 * @param int   $previd_idx      Index of the product immediately before the drop target, or -1 if dropped at the top.
	 * @param int   $nextid_idx      Index of the product immediately after the drop target, or -1 if dropped at the bottom.
	 * @param int[] $expected_orders Expected menu_order values indexed by original product position [P1..P5].
	 */
	public function test_product_ordering_using_range_algorithm( int $sorting_idx, int $previd_idx, int $nextid_idx, array $expected_orders ): void {
		global $wpdb;

		$this->_setRole( 'administrator' );

		$products = array();
		for ( $i = 1; $i <= 5; ++$i ) {
			$product                 = WC_Helper_Product::create_simple_product();
			$product_id              = $product->get_id();
			$products[ $product_id ] = $product;
			wp_update_post(
				array(
					'ID'         => $product_id,
					'menu_order' => $i,
				)
			);
		}
		$product_ids = array_keys( $products );

		$_POST['security'] = wp_create_nonce( 'product-ordering' );
		$_POST['id']       = $product_ids[ $sorting_idx ];
		$_POST['previd']   = $previd_idx >= 0 ? $product_ids[ $previd_idx ] : 0;
		$_POST['nextid']   = $nextid_idx >= 0 ? $product_ids[ $nextid_idx ] : 0;

		$this->do_ajax( 'woocommerce_product_ordering' );

		unset( $_POST['security'], $_POST['id'], $_POST['previd'], $_POST['nextid'] );
		foreach ( $product_ids as $idx => $product_id ) {
			$actual = (int) $wpdb->get_var( $wpdb->prepare( "SELECT menu_order FROM {$wpdb->posts} WHERE ID = %d", $product_id ) );
			$this->assertSame( $expected_orders[ $idx ], $actual, "Product at index {$idx} has wrong menu_order." );
			$products[ $product_id ]->delete( true );
		}
	}

	/**
	 * @testdox 'product_ordering' fires 'woocommerce_after_product_ordering' with the moved product ID and full positions map.
	 */
	public function test_product_ordering_fires_after_product_ordering_action(): void {
		$this->_setRole( 'administrator' );
		$this->setExpectedDeprecated( 'woocommerce_after_product_ordering' );

		$products = array();
		for ( $i = 1; $i <= 2; ++$i ) {
			$product                 = WC_Helper_Product::create_simple_product();
			$product_id              = $product->get_id();
			$products[ $product_id ] = $product;
			wp_update_post(
				array(
					'ID'         => $product_id,
					'menu_order' => $i,
				)
			);
		}
		$product_ids = array_keys( $products );

		$hook_fired = false;
		$captured   = array();
		$hook       = function ( $sorting_id, $all_positions ) use ( &$hook_fired, &$captured ) {
			$hook_fired = true;
			$captured   = array(
				'sorting_id'    => $sorting_id,
				'all_positions' => $all_positions,
			);
		};
		add_action( 'woocommerce_after_product_ordering', $hook, 10, 2 );

		// Move the last one to the front.
		$_POST['security'] = wp_create_nonce( 'product-ordering' );
		$_POST['id']       = $product_ids[1];
		$_POST['previd']   = 0;
		$_POST['nextid']   = $product_ids[0];

		$this->do_ajax( 'woocommerce_product_ordering' );

		unset( $_POST['security'], $_POST['id'], $_POST['previd'], $_POST['nextid'] );
		remove_action( 'woocommerce_after_product_ordering', $hook, 10 );

		$this->assertTrue( $hook_fired, 'woocommerce_after_product_ordering was not fired.' );
		$this->assertSame( $product_ids[1], $captured['sorting_id'] );
		$this->assertSame(
			array(
				$product_ids[0] => 2,
				$product_ids[1] => 1,
			),
			$captured['all_positions']
		);

		foreach ( $product_ids as $product_id ) {
			$products[ $product_id ]->delete( true );
		}
	}

	/**
	 * @testdox 'product_ordering' (fast path) fires the process_moved and process_reindexed hooks with correct payloads.
	 */
	public function test_product_ordering_fires_fast_path_hooks(): void {
		$this->_setRole( 'administrator' );

		$setup    = array(
			'Alpha' => 1,
			'Beta'  => 2,
			'Gamma' => 3,
			'Delta' => 0,
			'Echo'  => 0,
		);
		$ids      = array();
		$products = array();
		foreach ( $setup as $name => $menu_order ) {
			$product = new \WC_Product_Simple();
			$product->set_name( $name );
			$product->set_menu_order( $menu_order );
			$product->save();
			$ids[ $name ]                   = $product->get_id();
			$products[ $product->get_id() ] = $product;
		}

		$moved_captured     = array();
		$reindexed_captured = array();
		$moved_hook         = function ( $sorting_id, $moved ) use ( &$moved_captured ) {
			$moved_captured = array(
				'sorting_id' => $sorting_id,
				'moved'      => $moved,
			);
		};
		$reindexed_hook     = function ( $sorting_id, $reindexed ) use ( &$reindexed_captured ) {
			$reindexed_captured = array(
				'sorting_id' => $sorting_id,
				'reindexed'  => $reindexed,
			);
		};
		add_action( 'woocommerce_product_ordering_process_moved_products', $moved_hook, 10, 2 );
		add_action( 'woocommerce_product_ordering_process_reindexed_products', $reindexed_hook, 10, 2 );

		$_POST['security'] = wp_create_nonce( 'product-ordering' );
		$_POST['id']       = $ids['Gamma'];
		$_POST['previd']   = $ids['Delta'];
		$_POST['nextid']   = $ids['Echo'];

		$this->do_ajax( 'woocommerce_product_ordering' );

		unset( $_POST['security'], $_POST['id'], $_POST['previd'], $_POST['nextid'] );
		remove_action( 'woocommerce_product_ordering_process_moved_products', $moved_hook, 10 );
		remove_action( 'woocommerce_product_ordering_process_reindexed_products', $reindexed_hook, 10 );

		$this->assertSame(
			array(
				'sorting_id' => $ids['Gamma'],
				'reindexed'  => array( $ids['Delta'] => 1 ),
			),
			$reindexed_captured
		);
		$this->assertSame(
			array(
				'sorting_id' => $ids['Gamma'],
				'moved'      => array(
					$ids['Gamma'] => 2,
					$ids['Echo']  => 3,
					$ids['Alpha'] => 4,
					$ids['Beta']  => 5,
				),
			),
			$moved_captured
		);

		array_walk( $products, static fn( $p ) => $p->delete( true ) );
	}

	/**
	 * @testdox Refunding a 0% taxed line item via the AJAX handler preserves the 0-rate tax line on the refund order.
	 */
	public function test_refund_line_items_preserves_zero_rate_tax(): void {
		update_option( 'woocommerce_calc_taxes', 'yes' );

		$rate_id = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => '',
				'tax_rate_state'    => '',
				'tax_rate'          => '0.0000',
				'tax_rate_name'     => 'Zero Rate',
				'tax_rate_priority' => '1',
				'tax_rate_compound' => '0',
				'tax_rate_shipping' => '1',
				'tax_rate_order'    => '1',
				'tax_rate_class'    => '',
			)
		);

		$product = WC_Helper_Product::create_simple_product();

		$order = new WC_Order();
		$order->add_product( $product, 1 );
		$order->calculate_totals( true );
		$order->save();

		$item_id = array_keys( $order->get_items( 'line_item' ) )[0];

		$this->_setRole( 'administrator' );

		// The exact payload shape the admin refund form serializes: the tax
		// amount arrives as a numeric 0 (accounting.unformat of an empty field).
		$_POST['security']             = wp_create_nonce( 'order-item' );
		$_POST['order_id']             = $order->get_id();
		$_POST['refund_amount']        = $order->get_total();
		$_POST['refunded_amount']      = '0';
		$_POST['refund_reason']        = '';
		$_POST['line_item_qtys']       = wp_json_encode( array( $item_id => 1 ) );
		$_POST['line_item_totals']     = wp_json_encode( array( $item_id => $order->get_total() ) );
		$_POST['line_item_tax_totals'] = wp_json_encode( array( $item_id => array( $rate_id => 0 ) ) );
		$_POST['api_refund']           = 'false';

		$response = $this->do_ajax( 'woocommerce_refund_line_items' );

		$this->assertTrue( $response['success'] ?? false, 'The AJAX refund request should succeed.' );

		$refunds = wc_get_order( $order->get_id() )->get_refunds();
		$this->assertCount( 1, $refunds, 'One refund should be created for the order.' );

		$refund_tax_items = $refunds[0]->get_items( 'tax' );
		$this->assertCount( 1, $refund_tax_items, 'The 0% tax line must be carried over to the refund order.' );
		$this->assertEquals(
			$rate_id,
			array_values( $refund_tax_items )[0]->get_rate_id(),
			'The preserved tax line must reference the 0% rate.'
		);

		unset( $_POST['security'], $_POST['order_id'], $_POST['refund_amount'], $_POST['refunded_amount'], $_POST['refund_reason'], $_POST['line_item_qtys'], $_POST['line_item_totals'], $_POST['line_item_tax_totals'], $_POST['api_refund'] );
		WC_Tax::_delete_tax_rate( $rate_id );
	}

	/**
	 * @testdox An amount-only AJAX refund on a multi-item order creates no line items and keeps downloads of unrefunded products.
	 */
	public function test_refund_line_items_amount_only_skips_untouched_items(): void {
		$product = WC_Helper_Product::create_simple_product();

		$downloadable_product = WC_Helper_Product::create_simple_product();
		$downloadable_product->set_downloadable( true );
		$downloadable_product->save();

		$order = new WC_Order();
		$order->add_product( $product, 1 );
		$order->add_product( $downloadable_product, 1 );
		$order->calculate_totals();
		$order->save();

		$download = new WC_Customer_Download();
		$download->set_user_id( 1 );
		$download->set_order_id( $order->get_id() );
		$download->set_product_id( $downloadable_product->get_id() );
		$download->set_download_id( wp_generate_uuid4() );
		$download->save();

		$item_ids = array_keys( $order->get_items( 'line_item' ) );

		$this->_setRole( 'administrator' );

		// An amount-only refund: the form posts no qtys, but a 0 total and a 0
		// tax amount for every row in the order (those inputs are not gated).
		$totals     = array();
		$tax_totals = array();
		foreach ( $item_ids as $item_id ) {
			$totals[ $item_id ]     = 0;
			$tax_totals[ $item_id ] = array( 1 => 0 );
		}

		$_POST['security']             = wp_create_nonce( 'order-item' );
		$_POST['order_id']             = $order->get_id();
		$_POST['refund_amount']        = '5';
		$_POST['refunded_amount']      = '0';
		$_POST['refund_reason']        = '';
		$_POST['line_item_qtys']       = wp_json_encode( array() );
		$_POST['line_item_totals']     = wp_json_encode( $totals );
		$_POST['line_item_tax_totals'] = wp_json_encode( $tax_totals );
		$_POST['api_refund']           = 'false';

		$response = $this->do_ajax( 'woocommerce_refund_line_items' );

		$this->assertTrue( $response['success'] ?? false, 'The AJAX refund request should succeed.' );

		$refunds = wc_get_order( $order->get_id() )->get_refunds();
		$this->assertCount( 1, $refunds, 'One refund should be created for the order.' );
		$this->assertCount( 0, $refunds[0]->get_items( 'line_item' ), 'Untouched items must not become refund line items.' );
		$this->assertCount( 0, $refunds[0]->get_items( 'tax' ), 'Untouched items must not produce refund tax items.' );

		$download_data_store = WC_Data_Store::load( 'customer-download' );
		$remaining_downloads = $download_data_store->get_downloads(
			array(
				'order_id'   => $order->get_id(),
				'product_id' => $downloadable_product->get_id(),
			)
		);
		$this->assertCount( 1, $remaining_downloads, 'Download permissions for a product that was not refunded must be kept.' );

		unset( $_POST['security'], $_POST['order_id'], $_POST['refund_amount'], $_POST['refunded_amount'], $_POST['refund_reason'], $_POST['line_item_qtys'], $_POST['line_item_totals'], $_POST['line_item_tax_totals'], $_POST['api_refund'] );
	}

	/**
	 * @testdox Refunding more units of a line item than were ordered is rejected and creates no refund.
	 */
	public function test_refund_line_items_rejects_quantity_above_ordered_quantity(): void {
		$order   = $this->create_order_for_refund_quantity_test( 1 );
		$item_id = array_keys( $order->get_items() )[0];

		$response = $this->do_refund_line_items_request( $order, $item_id, 2, '20' );

		$this->assertFalse( $response['success'] ?? true, 'The AJAX refund request should fail.' );
		$this->assertSame( 'Line item quantity cannot be greater than the remaining refundable quantity (1).', $response['data']['error'] ?? '', 'The error should state the remaining refundable quantity.' );
		$this->assertCount( 0, wc_get_order( $order->get_id() )->get_refunds(), 'No refund should be created.' );
	}

	/**
	 * @testdox A refund that would exceed the quantity left after earlier refunds is rejected.
	 */
	public function test_refund_line_items_rejects_quantity_above_remaining_quantity(): void {
		$order   = $this->create_order_for_refund_quantity_test( 2 );
		$item_id = array_keys( $order->get_items() )[0];

		$response = $this->do_refund_line_items_request( $order, $item_id, 1, '10' );
		$this->assertTrue( $response['success'] ?? false, 'The first refund of 1 unit should succeed.' );

		$response = $this->do_refund_line_items_request( wc_get_order( $order->get_id() ), $item_id, 2, '20' );

		$this->assertFalse( $response['success'] ?? true, 'The second refund of 2 units should fail.' );
		$this->assertSame( 'Line item quantity cannot be greater than the remaining refundable quantity (1).', $response['data']['error'] ?? '', 'The error should state the remaining refundable quantity.' );

		$order = wc_get_order( $order->get_id() );
		$this->assertCount( 1, $order->get_refunds(), 'Only the first refund should exist.' );
		$this->assertSame( -1, $order->get_qty_refunded_for_item( $item_id ), 'Only 1 unit should be refunded.' );
	}

	/**
	 * @testdox Refunding the units left after an earlier partial refund still works.
	 */
	public function test_refund_line_items_allows_refunding_remaining_quantity(): void {
		$order   = $this->create_order_for_refund_quantity_test( 2 );
		$item_id = array_keys( $order->get_items() )[0];

		$this->do_refund_line_items_request( $order, $item_id, 1, '10' );
		$response = $this->do_refund_line_items_request( wc_get_order( $order->get_id() ), $item_id, 1, '10' );

		$this->assertTrue( $response['success'] ?? false, 'Refunding the last remaining unit should succeed.' );

		$order = wc_get_order( $order->get_id() );
		$this->assertCount( 2, $order->get_refunds(), 'Both refunds should exist.' );
		$this->assertSame( -2, $order->get_qty_refunded_for_item( $item_id ), 'Both units should be refunded.' );
	}

	/**
	 * @testdox Fractional quantities are checked against the exact fractional remainder when stock amounts allow decimals.
	 */
	public function test_refund_line_items_checks_fractional_remaining_quantity(): void {
		remove_filter( 'woocommerce_stock_amount', 'intval' );
		add_filter( 'woocommerce_stock_amount', 'floatval' );

		try {
			$order   = $this->create_order_for_refund_quantity_test( 2.3 );
			$item_id = array_keys( $order->get_items() )[0];

			$response = $this->do_refund_line_items_request( $order, $item_id, 0.1, '1' );
			$this->assertTrue( $response['success'] ?? false, 'Refunding 0.1 units should succeed.' );

			$response = $this->do_refund_line_items_request( wc_get_order( $order->get_id() ), $item_id, 2.3, '23' );
			$this->assertFalse( $response['success'] ?? true, 'Refunding more than the 2.2 units left should fail.' );
			$this->assertSame( 'Line item quantity cannot be greater than the remaining refundable quantity (2.2).', $response['data']['error'] ?? '', 'The error should state the fractional remaining quantity.' );

			$response = $this->do_refund_line_items_request( wc_get_order( $order->get_id() ), $item_id, 2.2, '22' );
			$this->assertTrue( $response['success'] ?? false, 'Refunding exactly the 2.2 units left should succeed despite float rounding in 2.3 - 0.1.' );
		} finally {
			remove_filter( 'woocommerce_stock_amount', 'floatval' );
			add_filter( 'woocommerce_stock_amount', 'intval' );
		}
	}

	/**
	 * @testdox Refunding an order that does not exist returns an error instead of a fatal.
	 */
	public function test_refund_line_items_rejects_missing_order(): void {
		$order   = $this->create_order_for_refund_quantity_test( 1 );
		$item_id = array_keys( $order->get_items() )[0];
		$order->delete( true );

		$response = $this->do_refund_line_items_request( $order, $item_id, 1, '10' );

		$this->assertFalse( $response['success'] ?? true, 'The AJAX refund request should fail.' );
		$this->assertSame( 'Invalid order ID.', $response['data']['error'] ?? '', 'The error should say the order ID is invalid.' );
	}

	/**
	 * Creates an order with a $10 product at the given quantity plus a $100 product, so the
	 * refund amount limit never blocks a refund before the quantity check does.
	 *
	 * @param int|float $quantity Quantity of the first (cheaper) product.
	 * @return WC_Order
	 */
	private function create_order_for_refund_quantity_test( $quantity ): WC_Order {
		$expensive_product = WC_Helper_Product::create_simple_product();
		$expensive_product->set_regular_price( 100 );
		$expensive_product->save();

		$order = new WC_Order();
		$order->add_product( WC_Helper_Product::create_simple_product(), $quantity );
		$order->add_product( $expensive_product, 1 );
		$order->calculate_totals();
		$order->save();

		return $order;
	}

	/**
	 * Posts a single line item refund through the admin AJAX handler.
	 *
	 * @param WC_Order  $order   Order to refund.
	 * @param int       $item_id Order item ID to refund.
	 * @param int|float $qty     Quantity to refund.
	 * @param string    $amount  Amount to refund, used for both the line and the refund total.
	 * @return array|null Decoded JSON response.
	 */
	private function do_refund_line_items_request( WC_Order $order, int $item_id, $qty, string $amount ): ?array {
		$this->_setRole( 'administrator' );

		$_POST['security']             = wp_create_nonce( 'order-item' );
		$_POST['order_id']             = $order->get_id();
		$_POST['refund_amount']        = $amount;
		$_POST['refunded_amount']      = (string) $order->get_total_refunded();
		$_POST['refund_reason']        = '';
		$_POST['line_item_qtys']       = wp_json_encode( array( $item_id => $qty ) );
		$_POST['line_item_totals']     = wp_json_encode( array( $item_id => $amount ) );
		$_POST['line_item_tax_totals'] = wp_json_encode( array() );
		$_POST['api_refund']           = 'false';

		try {
			return $this->do_ajax( 'woocommerce_refund_line_items' );
		} finally {
			unset( $_POST['security'], $_POST['order_id'], $_POST['refund_amount'], $_POST['refunded_amount'], $_POST['refund_reason'], $_POST['line_item_qtys'], $_POST['line_item_totals'], $_POST['line_item_tax_totals'], $_POST['api_refund'] );
		}
	}

	/**
	 * The ?wc-ajax=get_variation endpoint renders the matched variation's description through
	 * wc_format_content(), which fires the woocommerce_short_description filter. Eager block registration is
	 * skipped on AJAX requests, so Bootstrap registers WooCommerce block types on demand there — otherwise a
	 * block in a variation description would render empty. See Bootstrap::maybe_register_blocks_from_content.
	 *
	 * @testdox The get_variation AJAX endpoint registers WooCommerce block types on demand for a variation description block.
	 */
	public function test_get_variation_registers_block_types_on_demand_for_description(): void {
		$registry = WP_Block_Type_Registry::get_instance();

		// Snapshot and unregister WooCommerce blocks so this test mirrors a request whose eager registration
		// was skipped; on-demand registration should then re-register them when the description is rendered.
		$snapshot = array();
		foreach ( $registry->get_all_registered() as $name => $block_type ) {
			if ( 0 === strpos( $name, 'woocommerce/' ) ) {
				$snapshot[ $name ] = $block_type;
				$registry->unregister( $name );
			}
		}

		// The on-demand registration asks the shared BlockTypesController whether register_blocks() already ran
		// this request; the test bootstrap ran it once for the whole PHPUnit process, so clear the flag too.
		$this->set_register_blocks_has_run_flag( false );

		// A foundational block register_blocks() always registers (not gated behind a theme/feature flag).
		$sample = 'woocommerce/product-price';
		$this->assertNotEmpty( $snapshot, 'The test bootstrap should have registered WooCommerce blocks to snapshot.' );

		$posted_keys = array();

		try {
			$product   = WC_Helper_Product::create_variation_product();
			$children  = $product->get_children();
			$variation = wc_get_product( $children[0] );
			$variation->set_description( '<!-- wp:woocommerce/product-price /-->' );
			$variation->save();

			$_POST['product_id'] = $product->get_id();
			$posted_keys[]       = 'product_id';
			foreach ( $variation->get_attributes() as $attribute_name => $attribute_value ) {
				$key           = 'attribute_' . $attribute_name;
				$_POST[ $key ] = $attribute_value;
				$posted_keys[] = $key;
			}

			$this->assertFalse( $registry->is_registered( $sample ), 'Blocks should start unregistered for this test.' );

			$response = $this->do_ajax( 'woocommerce_get_variation' );

			$this->assertIsArray( $response, 'The get_variation endpoint should return the matched variation.' );
			$this->assertSame(
				$variation->get_id(),
				$response['variation_id'],
				'The endpoint should match the variation carrying the block description.'
			);
			$this->assertTrue(
				$registry->is_registered( $sample ),
				'Hitting ?wc-ajax=get_variation should register block types on demand so a variation description block renders.'
			);
		} finally {
			foreach ( $posted_keys as $key ) {
				unset( $_POST[ $key ] );
			}

			// Delete the created posts so they do not leak into later tests. Guarded because
			// create_variation_product() could throw before either is assigned.
			if ( isset( $variation ) ) {
				$variation->delete( true );
			}
			if ( isset( $product ) ) {
				$product->delete( true );
			}

			foreach ( array_keys( $registry->get_all_registered() ) as $name ) {
				if ( 0 === strpos( (string) $name, 'woocommerce/' ) ) {
					$registry->unregister( $name );
				}
			}
			foreach ( $snapshot as $block_type ) {
				$registry->register( $block_type );
			}
			$this->set_register_blocks_has_run_flag( true );
		}
	}

	/**
	 * Set the static registration flag on BlockTypesController.
	 *
	 * The flag records whether register_blocks() ran in the current request, and Bootstrap's on-demand block
	 * registration consults it. Tests that simulate a request whose eager registration was skipped must clear
	 * it alongside unregistering the block types, and restore it afterwards. It is static, so this sets it on
	 * the class, not on any one container instance.
	 *
	 * @param bool $has_run The flag value to set.
	 */
	private function set_register_blocks_has_run_flag( bool $has_run ): void {
		$property = new \ReflectionProperty( \Automattic\WooCommerce\Blocks\BlockTypesController::class, 'register_blocks_has_run' );
		$property->setAccessible( true );
		$property->setValue( null, $has_run );
	}

	/**
	 * @testdox add_order_item rejects a negative quantity with a JSON error and adds nothing to the order.
	 */
	public function test_add_order_item_rejects_negative_quantity() {
		$this->_setRole( 'administrator' );

		$product            = \WC_Helper_Product::create_simple_product();
		$order              = \WC_Helper_Order::create_order();
		$initial_item_count = count( $order->get_items() );

		$_POST['order_id'] = $order->get_id();
		$_POST['security'] = wp_create_nonce( 'order-item' );
		$_POST['data']     = array(
			array(
				'id'  => (string) $product->get_id(),
				'qty' => '-2',
			),
		);

		$response = $this->do_ajax( 'woocommerce_add_order_item' );

		$this->assertFalse( $response['success'] );

		$order = wc_get_order( $order->get_id() );
		$this->assertCount( $initial_item_count, $order->get_items() );
	}

	/**
	 * @testdox add_order_item still accepts a positive quantity.
	 */
	public function test_add_order_item_accepts_positive_quantity() {
		$this->_setRole( 'administrator' );

		$product            = \WC_Helper_Product::create_simple_product();
		$order              = \WC_Helper_Order::create_order();
		$initial_item_count = count( $order->get_items() );

		$_POST['order_id'] = $order->get_id();
		$_POST['security'] = wp_create_nonce( 'order-item' );
		$_POST['data']     = array(
			array(
				'id'  => (string) $product->get_id(),
				'qty' => '2',
			),
		);

		$response = $this->do_ajax( 'woocommerce_add_order_item' );

		$this->assertTrue( $response['success'] );

		$order = wc_get_order( $order->get_id() );
		$this->assertCount( $initial_item_count + 1, $order->get_items() );
	}

	/**
	 * @testdox Adding a product uses the unsaved editor tax location without saving the order address.
	 * @dataProvider add_order_item_editor_tax_location_cases
	 *
	 * @param string $tax_based_on Whether taxes use the billing or shipping address.
	 * @param bool   $has_customer Whether the order has a customer with a saved base-country address.
	 */
	public function test_add_order_item_uses_unsaved_tax_location( string $tax_based_on, bool $has_customer ): void {
		$this->_setRole( 'administrator' );

		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'yes' );
		update_option( 'woocommerce_default_country', 'BE' );
		update_option( 'woocommerce_tax_based_on', $tax_based_on );
		add_filter( 'woocommerce_adjust_non_base_location_prices', '__return_false' );

		WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'BE',
				'tax_rate'          => '6.0000',
				'tax_rate_name'     => 'Belgian VAT',
				'tax_rate_priority' => 1,
				'tax_rate_class'    => '',
			)
		);
		WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'NL',
				'tax_rate'          => '9.0000',
				'tax_rate_name'     => 'Dutch VAT',
				'tax_rate_priority' => 1,
				'tax_rate_class'    => '',
			)
		);

		$product = WC_Helper_Product::create_simple_product(
			true,
			array(
				'regular_price' => '24',
				'price'         => '24',
			)
		);

		$order = wc_create_order();
		if ( $has_customer ) {
			$customer = WC_Helper_Customer::create_customer( 'tax-location-customer', wp_generate_password(), 'tax-location@example.com' );
			$customer->set_billing_country( 'BE' );
			$customer->save();
			$order->set_customer_id( $customer->get_id() );
			$order->save();
		}

		$_POST['order_id'] = $order->get_id();
		$_POST['security'] = wp_create_nonce( 'order-item' );
		$_POST['data']     = array(
			array(
				'id'  => $product->get_id(),
				'qty' => 1,
			),
		);
		$_POST['country']  = 'NL';
		$_POST['state']    = '';
		$_POST['postcode'] = '';
		$_POST['city']     = '';

		$response = $this->do_ajax( 'woocommerce_add_order_item' );

		$this->assertTrue( $response['success'], 'The product should be added successfully.' );
		$stored_order = wc_get_order( $order->get_id() );
		$this->assertCount( 1, $stored_order->get_items(), 'The product should appear on the order.' );
		$item = current( $stored_order->get_items() );
		$this->assertEqualsWithDelta( 24 / 1.09, (float) $item->get_total(), 0.0001, 'The line price should exclude the editor location tax rate.' );
		$this->assertSame( '', $stored_order->get_billing_country(), 'The unsaved billing country must not be persisted.' );
		$this->assertSame( '', $stored_order->get_shipping_country(), 'The unsaved shipping country must not be persisted.' );
	}

	/**
	 * Editor address cases for the Add product request.
	 *
	 * @return array
	 */
	public function add_order_item_editor_tax_location_cases(): array {
		return array(
			'billing guest'    => array( 'billing', false ),
			'billing customer' => array( 'billing', true ),
			'shipping guest'   => array( 'shipping', false ),
		);
	}

	/**
	 * @testdox Adding a product with no editor country uses the assigned customer's tax location.
	 */
	public function test_add_order_item_without_editor_country_uses_customer_tax_location(): void {
		$this->_setRole( 'administrator' );

		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'yes' );
		update_option( 'woocommerce_default_country', 'NL' );
		update_option( 'woocommerce_tax_based_on', 'billing' );
		add_filter( 'woocommerce_adjust_non_base_location_prices', '__return_false' );

		WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'BE',
				'tax_rate'          => '6.0000',
				'tax_rate_name'     => 'Belgian VAT',
				'tax_rate_priority' => 1,
				'tax_rate_class'    => '',
			)
		);
		WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'NL',
				'tax_rate'          => '9.0000',
				'tax_rate_name'     => 'Dutch VAT',
				'tax_rate_priority' => 1,
				'tax_rate_class'    => '',
			)
		);

		$product  = WC_Helper_Product::create_simple_product(
			true,
			array(
				'regular_price' => '24',
				'price'         => '24',
			)
		);
		$customer = WC_Helper_Customer::create_customer( 'tax-fallback-customer', wp_generate_password(), 'tax-fallback@example.com' );
		$customer->set_billing_country( 'BE' );
		$customer->save();

		$order = wc_create_order();
		$order->set_customer_id( $customer->get_id() );
		$order->save();

		$_POST['order_id'] = $order->get_id();
		$_POST['security'] = wp_create_nonce( 'order-item' );
		$_POST['data']     = array(
			array(
				'id'  => $product->get_id(),
				'qty' => 1,
			),
		);
		$_POST['country']  = '';

		$response = $this->do_ajax( 'woocommerce_add_order_item' );

		$this->assertTrue( $response['success'], 'The product should be added successfully.' );
		$stored_order = wc_get_order( $order->get_id() );
		$this->assertCount( 1, $stored_order->get_items(), 'The product should appear on the order.' );
		$item = current( $stored_order->get_items() );
		$this->assertEqualsWithDelta( 24 / 1.06, (float) $item->get_total(), 0.0001, 'The net price should use the customer’s Belgian rate rather than the Dutch base rate.' );
	}

	/**
	 * @testdox save_order_items rejects a negative quantity and leaves the stored item untouched.
	 */
	public function test_save_order_items_rejects_negative_quantity() {
		$this->_setRole( 'administrator' );

		$order        = \WC_Helper_Order::create_order();
		$items        = array_values( $order->get_items() );
		$item         = $items[0];
		$item_id      = $item->get_id();
		$original_qty = $item->get_quantity();

		$_POST['order_id'] = $order->get_id();
		$_POST['security'] = wp_create_nonce( 'order-item' );
		$_POST['items']    = http_build_query(
			array(
				'order_item_id'  => array( $item_id ),
				'order_item_qty' => array( $item_id => '-1' ),
				'line_total'     => array( $item_id => '-10' ),
				'line_subtotal'  => array( $item_id => '-10' ),
			)
		);

		$response = $this->do_ajax( 'woocommerce_save_order_items' );

		$this->assertFalse( $response['success'] );

		$fresh_item = \WC_Order_Factory::get_order_item( $item_id );
		$this->assertEquals( $original_qty, $fresh_item->get_quantity() );
	}

	/**
	 * @testdox save_order_items accepts a valid positive quantity change.
	 */
	public function test_save_order_items_accepts_positive_quantity() {
		$this->_setRole( 'administrator' );

		$order   = \WC_Helper_Order::create_order();
		$items   = array_values( $order->get_items() );
		$item    = $items[0];
		$item_id = $item->get_id();

		$_POST['order_id'] = $order->get_id();
		$_POST['security'] = wp_create_nonce( 'order-item' );
		$_POST['items']    = http_build_query(
			array(
				'order_item_id'  => array( $item_id ),
				'order_item_qty' => array( $item_id => '3' ),
				'line_total'     => array( $item_id => '30' ),
				'line_subtotal'  => array( $item_id => '30' ),
			)
		);

		$response = $this->do_ajax( 'woocommerce_save_order_items' );

		$this->assertTrue( $response['success'] );

		$fresh_item = \WC_Order_Factory::get_order_item( $item_id );
		$this->assertEquals( 3, $fresh_item->get_quantity() );
	}

	/**
	 * @testdox remove_order_item rejects a negative quantity passed through the pre-delete save and deletes nothing.
	 */
	public function test_remove_order_item_rejects_negative_quantity_in_passthrough() {
		$this->_setRole( 'administrator' );

		$order        = \WC_Helper_Order::create_order();
		$items        = array_values( $order->get_items() );
		$item         = $items[0];
		$item_id      = $item->get_id();
		$original_qty = $item->get_quantity();

		$_POST['order_id']       = $order->get_id();
		$_POST['security']       = wp_create_nonce( 'order-item' );
		$_POST['order_item_ids'] = array( $item_id );
		$_POST['items']          = http_build_query(
			array(
				'order_item_id'  => array( $item_id ),
				'order_item_qty' => array( $item_id => '-1' ),
				'line_total'     => array( $item_id => '-10' ),
				'line_subtotal'  => array( $item_id => '-10' ),
			)
		);

		$response = $this->do_ajax( 'woocommerce_remove_order_item' );

		$this->assertFalse( $response['success'] );

		$fresh_item = \WC_Order_Factory::get_order_item( $item_id );
		$this->assertInstanceOf( \WC_Order_Item_Product::class, $fresh_item, 'The item should not have been deleted.' );
		$this->assertEquals( $original_qty, $fresh_item->get_quantity() );
	}

	/**
	 * @testdox Percentage order fees added via AJAX are calculated on the order items excluding tax.
	 *
	 * @testWith ["25%", 25.0, 5.0, 150.0]
	 *           ["-25%", -25.0, -5.0, 90.0]
	 *
	 * @param string $amount          Fee amount posted to the AJAX handler.
	 * @param float  $expected_fee    Expected fee line total (ex tax).
	 * @param float  $expected_fee_tax Expected fee tax.
	 * @param float  $expected_total  Expected order grand total.
	 */
	public function test_add_order_fee_percentage_uses_items_excluding_tax( string $amount, float $expected_fee, float $expected_fee_tax, float $expected_total ): void {
		$order = $this->create_order_with_20_percent_tax();

		$fee = $this->add_order_fee_via_ajax( $order, $amount );

		$this->assertEquals( $expected_fee, (float) $fee->get_total(), 'Fee total should be a percentage of the items excluding tax.' );
		$this->assertEquals( $expected_fee_tax, (float) $fee->get_total_tax(), 'Fee tax should be calculated on the fee amount.' );
		$this->assertEquals( $expected_total, (float) $fee->get_order()->get_total(), 'Order total should include the fee and its tax.' );
	}

	/**
	 * @testdox Percentage order fees leave shipping out of their base.
	 */
	public function test_add_order_fee_percentage_excludes_shipping_from_base(): void {
		$order = $this->create_order_with_20_percent_tax();

		$shipping = new WC_Order_Item_Shipping();
		$shipping->set_method_title( 'Flat rate' );
		$shipping->set_method_id( 'flat_rate' );
		$shipping->set_total( 10 );
		$order->add_item( $shipping );
		$order->calculate_totals( true );
		$order->save();

		$fee = $this->add_order_fee_via_ajax( $order, '10%' );

		// The base is the items (100), not items plus shipping (110), so 10% is 10, not 11.
		$this->assertEquals( 10.0, (float) $fee->get_total(), 'Percentage fee should leave shipping out of its base.' );
	}

	/**
	 * @testdox Percentage order fees leave existing fees out of their base.
	 */
	public function test_add_order_fee_percentage_excludes_existing_fees_from_base(): void {
		$order = $this->create_order_with_20_percent_tax();
		$this->add_order_fee_via_ajax( $order, '10%' );

		$fee = $this->add_order_fee_via_ajax( $order, '10%' );

		// The first fee (10) is not part of the base, so the second 10% is 10 again, not 11.
		$this->assertEquals( 10.0, (float) $fee->get_total(), 'Percentage fee should leave existing fees out of its base.' );
		$this->assertEquals( 144.0, (float) $fee->get_order()->get_total(), 'Order total should include both fees and their tax.' );
	}

	/**
	 * @testdox Percentage order fees are calculated on the items after coupon discounts.
	 */
	public function test_add_order_fee_percentage_uses_items_after_discounts(): void {
		$order = $this->create_order_with_20_percent_tax();
		$this->apply_10_percent_coupon( $order );

		$fee = $this->add_order_fee_via_ajax( $order, '10%' );

		// The coupon brings the items to 90, so 10% is 9.
		$this->assertEquals( 9.0, (float) $fee->get_total(), 'Percentage fee should use the items after discounts.' );
	}

	/**
	 * @testdox Percentage order fees ignore a filtered discount total.
	 */
	public function test_add_order_fee_percentage_ignores_filtered_discount_total(): void {
		$order = $this->create_order_with_20_percent_tax();
		$this->apply_10_percent_coupon( $order );
		add_filter( 'woocommerce_order_get_discount_total', '__return_zero' );

		$fee = $this->add_order_fee_via_ajax( $order, '10%' );

		// The line items total 90 after the coupon, so the base stays 90 even though the filter reports no discount.
		$this->assertEquals( 9.0, (float) $fee->get_total(), 'Percentage fee should ignore a filtered discount total.' );
	}

	/**
	 * @testdox Percentage order fees ignore a filtered order subtotal.
	 */
	public function test_add_order_fee_percentage_ignores_filtered_subtotal(): void {
		$order = $this->create_order_with_20_percent_tax();
		add_filter( 'woocommerce_order_get_subtotal', '__return_zero' );

		$fee = $this->add_order_fee_via_ajax( $order, '10%' );

		// The line items total 100, so the fee stays 10 even though the filter reports a subtotal of 0.
		$this->assertEquals( 10.0, (float) $fee->get_total(), 'Percentage fee should ignore a filtered subtotal.' );
	}

	/**
	 * @testdox Percentage order fees ignore a filtered line item total.
	 */
	public function test_add_order_fee_percentage_ignores_filtered_item_total(): void {
		$order = $this->create_order_with_20_percent_tax();
		add_filter( 'woocommerce_order_item_get_total', '__return_zero' );

		$fee = $this->add_order_fee_via_ajax( $order, '10%' );

		// The stored line total is 100, so the fee stays 10. The filter also zeroes the fee when read in view context.
		$this->assertEquals( 10.0, (float) $fee->get_total( 'edit' ), 'Percentage fee should ignore a filtered line item total.' );
	}

	/**
	 * @testdox Percentage order fees round the line items the same way as the order subtotal.
	 *
	 * @testWith ["no", 24.99, 14.99]
	 *           ["yes", 25.0, 15.0]
	 *
	 * @param string $round_at_subtotal Value of the "Round tax at subtotal level" option.
	 * @param float  $expected_subtotal Expected order items subtotal.
	 * @param float  $expected_fee      Expected fee line total.
	 */
	public function test_add_order_fee_percentage_rounds_line_items_like_the_subtotal( string $round_at_subtotal, float $expected_subtotal, float $expected_fee ): void {
		update_option( 'woocommerce_tax_round_at_subtotal', $round_at_subtotal );
		$product = WC_Helper_Product::create_simple_product();
		$order   = new WC_Order();
		for ( $i = 0; $i < 3; $i++ ) {
			// 8.333333 is the net line total stored for a 10.00 price that includes 20% tax.
			$order->add_product(
				$product,
				1,
				array(
					'subtotal' => 8.333333,
					'total'    => 8.333333,
				)
			);
		}
		$order->calculate_totals( false );
		$order->save();
		$this->assertEquals( $expected_subtotal, (float) $order->get_subtotal(), 'Fixture order should show the expected items subtotal.' );

		$fee = $this->add_order_fee_via_ajax( $order, '60%' );

		// Rounding each line gives 8.33 × 3 = 24.99, so 60% is 14.99; without it the base is 24.999999 and 60% is 15.00.
		$this->assertEquals( $expected_fee, (float) $fee->get_total(), 'Percentage fee should be taken from the items subtotal the order shows.' );
	}

	/**
	 * @testdox Percentage order fees use the items excluding tax when prices are entered including tax.
	 */
	public function test_add_order_fee_percentage_with_prices_including_tax(): void {
		$order = $this->create_order_with_20_percent_tax( true );

		$fee = $this->add_order_fee_via_ajax( $order, '10%' );

		// The $100 price includes 16.67 tax, so the items are 83.33 and 10% is 8.33 plus 1.67 tax.
		$this->assertEquals( 8.33, (float) $fee->get_total(), 'Fee total should be a percentage of the items excluding tax.' );
		$this->assertEquals( 1.67, (float) $fee->get_total_tax(), 'Fee tax should be calculated on the fee amount.' );
		$this->assertEquals( 110.0, (float) $fee->get_order()->get_total(), 'Order total should include the fee and its tax.' );
	}

	/**
	 * @testdox Percentage order fees are rounded to the store's price decimals.
	 */
	public function test_add_order_fee_percentage_is_rounded_to_price_decimals(): void {
		$order = $this->create_order_with_20_percent_tax();

		$fee = $this->add_order_fee_via_ajax( $order, '12.345%' );

		// 12.345% of the net 100 is 12.345, which rounds half up to 12.35. Before
		// rounding was applied the full 12.345 reached the fee line.
		$this->assertEquals( 12.35, (float) $fee->get_total(), 'Percentage fee should be rounded to the price decimals.' );
	}

	/**
	 * @testdox Fixed-amount order fees added via AJAX are stored as posted and taxed.
	 */
	public function test_add_order_fee_fixed_amount_is_stored_as_posted(): void {
		$order = $this->create_order_with_20_percent_tax();

		$fee = $this->add_order_fee_via_ajax( $order, '12.5' );

		$this->assertEquals( 12.5, (float) $fee->get_total(), 'Fixed fee amount should be stored as posted.' );
		$this->assertEquals( 2.5, (float) $fee->get_total_tax(), 'Fixed fee tax should remain 20% of the fee.' );
		$this->assertEquals( 135.0, (float) $fee->get_order()->get_total(), 'Order total should include the fixed fee and its tax.' );
	}

	/**
	 * Create an order for one $100 product with a 20% tax rate for order fee AJAX tests.
	 *
	 * @param bool $prices_include_tax Whether the $100 price includes tax.
	 * @return WC_Order
	 */
	private function create_order_with_20_percent_tax( bool $prices_include_tax = false ): WC_Order {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', $prices_include_tax ? 'yes' : 'no' );

		WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => '',
				'tax_rate_state'    => '',
				'tax_rate'          => '20.0000',
				'tax_rate_name'     => 'Tax',
				'tax_rate_priority' => '1',
				'tax_rate_compound' => '0',
				'tax_rate_shipping' => '1',
				'tax_rate_order'    => '1',
				'tax_rate_class'    => '',
			)
		);

		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( 100 );
		$product->save();

		$order = new WC_Order();
		$order->add_product( $product, 1 );
		$order->calculate_totals( true );
		$order->save();

		$this->assertEquals( $prices_include_tax ? 16.67 : 20.0, (float) $order->get_total_tax(), 'Fixture order should have a 20% tax line.' );
		$this->assertEquals( $prices_include_tax ? 100.0 : 120.0, (float) $order->get_total(), 'Fixture order should have the expected gross total.' );

		return $order;
	}

	/**
	 * Apply a 10% percentage coupon to an order for order fee AJAX tests.
	 *
	 * @param WC_Order $order Order to apply the coupon to.
	 */
	private function apply_10_percent_coupon( WC_Order $order ): void {
		WC_Helper_Coupon::create_coupon(
			'tenpercent',
			array(
				'discount_type' => 'percent',
				'coupon_amount' => '10',
			)
		);
		$this->assertTrue( $order->apply_coupon( 'tenpercent' ), 'Fixture coupon should apply.' );
	}

	/**
	 * Add a fee to an order through the admin AJAX handler and return the new fee line.
	 *
	 * Asserts that the request succeeds and adds exactly one fee to the order.
	 *
	 * @param WC_Order $order  Order to add the fee to.
	 * @param string   $amount Fee amount as typed in the admin prompt, fixed or with a trailing "%".
	 * @return WC_Order_Item_Fee
	 */
	private function add_order_fee_via_ajax( WC_Order $order, string $amount ): WC_Order_Item_Fee {
		$fee_count = count( wc_get_order( $order->get_id() )->get_fees() );

		$this->_setRole( 'administrator' );
		$_POST['security'] = wp_create_nonce( 'order-item' );
		$_POST['order_id'] = $order->get_id();
		$_POST['amount']   = $amount;

		$response = $this->do_ajax( 'woocommerce_add_order_fee' );

		unset( $_POST['security'], $_POST['order_id'], $_POST['amount'] );

		$this->assertTrue( $response['success'] ?? false, 'Adding a fee via AJAX should succeed.' );

		$fees = wc_get_order( $order->get_id() )->get_fees();
		$this->assertCount( $fee_count + 1, $fees, 'Exactly one fee should be added to the order.' );

		return end( $fees );
	}

	/**
	 * The Grant access product search must honor the include/exclude parameters so
	 * already-granted products do not reappear in the results.
	 *
	 * @see https://github.com/woocommerce/woocommerce/issues/68101
	 */
	public function test_json_search_downloadable_products_honors_include_and_exclude(): void {
		$product_one = WC_Helper_Product::create_simple_product();
		$product_one->set_name( 'Exclusit Download One' );
		$product_one->set_downloadable( true );
		$product_one->save();

		$product_two = WC_Helper_Product::create_simple_product();
		$product_two->set_name( 'Exclusit Download Two' );
		$product_two->set_downloadable( true );
		$product_two->save();

		$this->_setRole( 'administrator' );

		$_GET['security'] = wp_create_nonce( 'search-products' );
		$_GET['term']     = 'Exclusit Download';
		$_GET['exclude']  = array( $product_one->get_id() );

		$response = $this->do_ajax( 'woocommerce_json_search_downloadable_products_and_variations' );

		$this->assertIsArray( $response, 'The search should return a result set.' );
		$this->assertArrayHasKey( $product_two->get_id(), $response, 'The non-excluded product must be part of the results.' );
		$this->assertArrayNotHasKey( $product_one->get_id(), $response, 'An excluded (already granted) product must not reappear in the results.' );

		// The include allowlist must be honored as well.
		unset( $_GET['exclude'] );
		$_GET['security'] = wp_create_nonce( 'search-products' );
		$_GET['include']  = array( $product_one->get_id() );

		$response = $this->do_ajax( 'woocommerce_json_search_downloadable_products_and_variations' );

		$this->assertIsArray( $response, 'The include search should return a result set.' );
		$this->assertArrayHasKey( $product_one->get_id(), $response, 'The included product must be part of the results.' );
		$this->assertArrayNotHasKey( $product_two->get_id(), $response, 'A product outside the include allowlist must not be part of the results.' );
	}

	/**
	 * @testdox An expired checkout session should return its notice inside the shared notices wrapper.
	 */
	public function test_update_order_review_expired_wraps_notice(): void {
		$original_post = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Preserve test globals before building the request.

		try {
			WC()->cart->empty_cart();

			$_POST = array(
				'security'  => wp_create_nonce( 'update-order-review' ),
				'post_data' => '',
			);

			$response = $this->do_ajax( 'woocommerce_update_order_review' );

			$this->assertIsArray( $response, 'The expired checkout update should return a JSON array.' );
			$this->assertArrayHasKey( 'form.woocommerce-checkout', $response['fragments'] );
			$this->assertMatchesRegularExpression(
				'#^<div class="woocommerce-notices-wrapper">\s*<(ul|div) class="[^"]*(woocommerce-error|is-error)[^"]*"[^>]*>.*Sorry, your session has expired\..*</div>$#s',
				$response['fragments']['form.woocommerce-checkout'],
				'The replacement fragment should be the expired notice inside the notices wrapper.'
			);
		} finally {
			$_POST = $original_post;
		}
	}

	/**
	 * @testdox A rejected checkout update nonce should ask for one reload, then show the expired notice.
	 */
	public function test_update_order_review_reloads_once_for_rejected_nonce(): void {
		$original_post = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Preserve test globals before building the request.

		try {
			wp_set_current_user( self::factory()->user->create( array( 'role' => 'customer' ) ) );
			unset( WC()->session->reload_checkout_for_nonce );

			$_POST = array(
				'security'  => 'stale-nonce',
				'post_data' => '',
			);

			$response = $this->do_ajax( 'woocommerce_update_order_review' );

			$this->assertSame( array( 'reload' => true ), $response, 'The first rejected nonce should only ask the checkout to reload.' );
			$this->assertTrue( WC()->session->get( 'reload_checkout_for_nonce' ), 'The session should remember that a reload was requested.' );

			$response = $this->do_ajax( 'woocommerce_update_order_review' );

			$this->assertIsArray( $response, 'The second rejected nonce should return a JSON array.' );
			$this->assertArrayNotHasKey( 'reload', $response, 'A second rejected nonce should not reload again.' );
			$this->assertStringContainsString( 'Sorry, your session has expired.', $response['fragments']['form.woocommerce-checkout'], 'A second rejected nonce should show the expired notice.' );
		} finally {
			unset( WC()->session->reload_checkout_for_nonce );
			$_POST = $original_post;
		}
	}

	/**
	 * @testdox A rejected checkout update nonce should show the expired notice when the guest has no session to remember the reload.
	 */
	public function test_update_order_review_skips_reload_without_session(): void {
		$original_post    = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Preserve test globals before building the request.
		$original_cookies = $_COOKIE;
		$original_session = WC()->session;

		try {
			wp_set_current_user( 0 );
			$_COOKIE      = array();
			WC()->session = new WC_Session_Handler();
			WC()->session->init_session_cookie();

			$this->assertFalse( WC()->session->has_session(), 'The guest should start without a cookie-backed session.' );

			$_POST = array(
				'security'  => 'stale-nonce',
				'post_data' => '',
			);

			$response = $this->do_ajax( 'woocommerce_update_order_review' );

			$this->assertIsArray( $response, 'The rejected nonce should return a JSON array.' );
			$this->assertArrayNotHasKey( 'reload', $response, 'Without a session the checkout should not be asked to reload.' );
			$this->assertStringContainsString( 'Sorry, your session has expired.', $response['fragments']['form.woocommerce-checkout'], 'Without a session the expired notice should show.' );
		} finally {
			WC()->session = $original_session;
			$_POST        = $original_post;
			$_COOKIE      = $original_cookies;
		}
	}

	/**
	 * @testdox A checkout update with a valid nonce should clear the pending nonce reload flag.
	 */
	public function test_update_order_review_valid_nonce_clears_reload_flag(): void {
		$original_post = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Preserve test globals before building the request.

		try {
			WC()->cart->empty_cart();
			WC()->session->set( 'reload_checkout_for_nonce', true );

			$_POST = array(
				'security'  => wp_create_nonce( 'update-order-review' ),
				'post_data' => '',
			);

			$this->do_ajax( 'woocommerce_update_order_review' );

			$this->assertNull( WC()->session->get( 'reload_checkout_for_nonce' ), 'A valid nonce should let a later stale page reload again.' );
		} finally {
			unset( WC()->session->reload_checkout_for_nonce );
			$_POST = $original_post;
		}
	}

	/**
	 * @testdox A checkout update converts posted state names to state codes before calculating totals.
	 */
	public function test_update_order_review_converts_state_names_to_codes(): void {
		$original_post     = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Restored after the AJAX fixture.
		$original_customer = clone WC()->customer;
		$product           = null;

		try {
			WC()->cart->empty_cart();
			$product = WC_Helper_Product::create_simple_product();
			WC()->cart->add_to_cart( $product->get_id(), 1 );

			$_POST = array(
				'security'  => wp_create_nonce( 'update-order-review' ),
				'post_data' => '',
				'country'   => 'US',
				'state'     => 'Hawaii',
				's_country' => 'US',
				's_state'   => 'ıL',
			);

			$this->do_ajax( 'woocommerce_update_order_review' );

			$this->assertSame( 'HI', WC()->customer->get_billing_state(), 'The billing state name should be stored as its code.' );
			$this->assertSame( 'IL', WC()->customer->get_shipping_state(), 'The shipping state spelling should be stored as its code.' );
		} finally {
			wc_clear_notices();
			WC()->cart->empty_cart();
			if ( $product instanceof WC_Product ) {
				$product->delete( true );
			}
			WC()->customer = $original_customer;
			$_POST         = $original_post;
		}
	}

	/**
	 * @testdox Saving shipping providers is rejected when the fulfillments feature is disabled.
	 */
	public function test_shipping_providers_save_changes_rejects_when_feature_disabled(): void {
		update_option( 'woocommerce_feature_fulfillments_enabled', 'no' );
		$this->_setRole( 'administrator' );

		$_POST    = array(
			'wc_shipping_providers_nonce' => wp_create_nonce( 'wc_shipping_providers_nonce' ),
			'changes'                     => array(),
		);
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test installs the real nonce immediately above.

		$response = $this->do_ajax( 'woocommerce_shipping_providers_save_changes' );

		$this->assertFalse( $response['success'] ?? true, 'A disabled feature should reject the request.' );
		$this->assertSame( 'feature_disabled', $response['data'] ?? null );
	}

	/**
	 * @testdox Saving shipping providers is rejected when the nonce or changes payload is missing.
	 */
	public function test_shipping_providers_save_changes_rejects_missing_fields(): void {
		$this->enable_fulfillments_feature();
		$this->_setRole( 'administrator' );

		// Nonce present, but the changes payload is absent.
		$_POST    = array(
			'wc_shipping_providers_nonce' => wp_create_nonce( 'wc_shipping_providers_nonce' ),
		);
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test installs the real nonce immediately above.

		$response = $this->do_ajax( 'woocommerce_shipping_providers_save_changes' );

		$this->assertFalse( $response['success'] ?? true, 'A missing changes payload should reject the request.' );
		$this->assertSame( 'missing_fields', $response['data'] ?? null );
	}

	/**
	 * @testdox Saving shipping providers is rejected when the nonce is invalid.
	 */
	public function test_shipping_providers_save_changes_rejects_bad_nonce(): void {
		$this->enable_fulfillments_feature();
		$this->_setRole( 'administrator' );

		$_POST    = array(
			'wc_shipping_providers_nonce' => 'not-a-valid-nonce',
			'changes'                     => array(),
		);
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test asserts the invalid nonce is rejected.

		$response = $this->do_ajax( 'woocommerce_shipping_providers_save_changes' );

		$this->assertFalse( $response['success'] ?? true, 'An invalid nonce should reject the request.' );
		$this->assertSame( 'bad_nonce', $response['data'] ?? null );
	}

	/**
	 * @testdox Saving shipping providers is rejected for a user without the manage_woocommerce capability.
	 */
	public function test_shipping_providers_save_changes_rejects_without_capability(): void {
		$this->enable_fulfillments_feature();

		// A customer passes the nonce check (it is tied to the current user) but lacks manage_woocommerce.
		$this->_setRole( 'customer' );

		$_POST    = array(
			'wc_shipping_providers_nonce' => wp_create_nonce( 'wc_shipping_providers_nonce' ),
			'changes'                     => array(),
		);
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test installs the real nonce immediately above.

		$response = $this->do_ajax( 'woocommerce_shipping_providers_save_changes' );

		$this->assertFalse( $response['success'] ?? true, 'A user without manage_woocommerce should be rejected.' );
		$this->assertSame( 'missing_capabilities', $response['data'] ?? null );
	}

	/**
	 * @testdox The nonce is checked before the capability, so a bad nonce is rejected even without manage_woocommerce.
	 */
	public function test_shipping_providers_save_changes_checks_nonce_before_capability(): void {
		$this->enable_fulfillments_feature();
		$this->_setRole( 'customer' );

		$_POST    = array(
			'wc_shipping_providers_nonce' => 'not-a-valid-nonce',
			'changes'                     => array(),
		);
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test asserts the invalid nonce is rejected.

		$response = $this->do_ajax( 'woocommerce_shipping_providers_save_changes' );

		$this->assertFalse( $response['success'] ?? true, 'A bad nonce should reject the request.' );
		$this->assertSame( 'bad_nonce', $response['data'] ?? null, 'The nonce guard runs before the capability guard.' );
	}

	/**
	 * @testdox Saving shipping providers is rejected when the changes payload is not an array.
	 */
	public function test_shipping_providers_save_changes_rejects_non_array_changes(): void {
		$this->enable_fulfillments_feature();
		$this->_setRole( 'administrator' );

		$_POST    = array(
			'wc_shipping_providers_nonce' => wp_create_nonce( 'wc_shipping_providers_nonce' ),
			'changes'                     => 'not-an-array',
		);
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test installs the real nonce immediately above.

		$response = $this->do_ajax( 'woocommerce_shipping_providers_save_changes' );

		$this->assertFalse( $response['success'] ?? true, 'A non-array changes payload should reject the request.' );
		$this->assertSame( 'invalid_changes', $response['data'] ?? null );
	}

	/**
	 * @testdox Creating a new custom provider persists its term, slug, and URL meta, and returns it in the response.
	 */
	public function test_shipping_providers_save_changes_creates_new_provider(): void {
		$this->enable_fulfillments_feature();
		$name          = 'Acme Couriers ' . wp_unique_id();
		$expected_slug = sanitize_title( $name );

		$response = $this->post_provider_changes(
			array(
				'new-row' => array(
					'newRow'                => true,
					'name'                  => $name,
					'tracking_url_template' => 'https://acme.test/track/__PLACEHOLDER__',
					'icon'                  => 'https://acme.test/logo.png',
				),
			)
		);

		$this->assertTrue( $response['success'] ?? false, 'Creating a provider should succeed.' );
		$this->assertArrayNotHasKey( 'error', $response['data'], 'A valid creation should not return an error.' );

		$term = get_term_by( 'slug', $expected_slug, self::PROVIDER_TAXONOMY );
		$this->assertInstanceOf( WP_Term::class, $term, 'The provider term should be created.' );
		if ( ! $term instanceof WP_Term ) {
			throw new RuntimeException( 'The provider term could not be reloaded.' );
		}

		$this->assertSame( $name, $term->name );
		$this->assertSame( 'https://acme.test/track/__PLACEHOLDER__', get_term_meta( $term->term_id, 'tracking_url_template', true ) );
		$this->assertSame( 'https://acme.test/logo.png', get_term_meta( $term->term_id, 'icon', true ) );

		$matching_rows = array_values(
			array_filter(
				$response['data']['shipping_providers'] ?? array(),
				static fn ( array $row ): bool => (int) ( $row['term_id'] ?? 0 ) === $term->term_id
			)
		);
		$this->assertCount( 1, $matching_rows, 'The response should contain the new provider exactly once.' );
		$this->assertSame( $expected_slug, $matching_rows[0]['slug'] );
		$this->assertSame( $name, $matching_rows[0]['name'] );
	}

	/**
	 * @testdox A new provider whose explicit slug matches a built-in provider key is rejected and not created.
	 */
	public function test_shipping_providers_save_changes_rejects_explicit_builtin_slug(): void {
		$this->enable_fulfillments_feature();

		$response = $this->post_provider_changes(
			array(
				'new-row' => array(
					'newRow' => true,
					'name'   => 'Pretend Amazon',
					'slug'   => 'amazon-logistics',
				),
			)
		);

		$this->assertTrue( $response['success'] ?? false, 'The handler reports validation problems via the error field, not a failed request.' );
		$this->assertStringContainsString( 'built-in shipping provider', $response['data']['error'] ?? '' );
		$this->assertFalse( get_term_by( 'name', 'Pretend Amazon', self::PROVIDER_TAXONOMY ), 'No term should be created for a reserved slug.' );
	}

	/**
	 * @testdox A new provider whose auto-generated slug collides with a built-in key is rolled back and reported.
	 */
	public function test_shipping_providers_save_changes_rejects_autogenerated_builtin_slug(): void {
		$this->enable_fulfillments_feature();

		// No explicit slug: sanitize_title( 'Amazon Logistics' ) === 'amazon-logistics', a built-in key.
		$response = $this->post_provider_changes(
			array(
				'new-row' => array(
					'newRow' => true,
					'name'   => 'Amazon Logistics',
				),
			)
		);

		$this->assertTrue( $response['success'] ?? false, 'The handler reports validation problems via the error field, not a failed request.' );
		$this->assertStringContainsString( 'auto-generated slug conflicts', $response['data']['error'] ?? '' );
		$this->assertFalse( get_term_by( 'slug', 'amazon-logistics', self::PROVIDER_TAXONOMY ), 'The colliding term should be deleted after detection.' );
	}

	/**
	 * @testdox Updating an existing provider changes its name but leaves the slug immutable.
	 */
	public function test_shipping_providers_save_changes_slug_is_immutable_on_update(): void {
		$this->enable_fulfillments_feature();
		$term_id = $this->create_custom_provider_term( 'Original Name', 'original-slug' );

		$response = $this->post_provider_changes(
			array(
				(string) $term_id => array(
					'name' => 'Renamed Provider',
					'slug' => 'hacked-slug',
				),
			)
		);

		$this->assertTrue( $response['success'] ?? false, 'Updating a provider should succeed.' );

		$term = get_term( $term_id, self::PROVIDER_TAXONOMY );
		$this->assertInstanceOf( WP_Term::class, $term );
		$this->assertSame( 'Renamed Provider', $term->name, 'The name should be updated.' );
		$this->assertSame( 'original-slug', $term->slug, 'The slug should be ignored on update.' );
	}

	/**
	 * @testdox Deleting a provider referenced by a fulfillment is blocked and reported.
	 */
	public function test_shipping_providers_save_changes_blocks_deleting_provider_in_use(): void {
		$this->enable_fulfillments_feature();
		$term_id = $this->create_custom_provider_term( 'In Use Provider', 'in-use-provider' );
		$this->seed_fulfillment_for_provider( 'in-use-provider' );

		$response = $this->post_provider_changes(
			array(
				(string) $term_id => array( 'deleted' => true ),
			)
		);

		$this->assertTrue( $response['success'] ?? false, 'The handler reports the block via the error field, not a failed request.' );
		$this->assertStringContainsString( 'used by existing fulfillments', $response['data']['error'] ?? '' );
		$this->assertInstanceOf( WP_Term::class, get_term( $term_id, self::PROVIDER_TAXONOMY ), 'The in-use provider should not be deleted.' );
	}

	/**
	 * @testdox Deleting a provider that no fulfillment references removes the term.
	 */
	public function test_shipping_providers_save_changes_deletes_unused_provider(): void {
		$this->enable_fulfillments_feature();
		$term_id = $this->create_custom_provider_term( 'Unused Provider', 'unused-provider' );

		$response = $this->post_provider_changes(
			array(
				(string) $term_id => array( 'deleted' => true ),
			)
		);

		$this->assertTrue( $response['success'] ?? false, 'Deleting an unused provider should succeed.' );
		$this->assertArrayNotHasKey( 'error', $response['data'], 'Deleting an unused provider should not report an error.' );
		$this->assertNull( get_term( $term_id, self::PROVIDER_TAXONOMY ), 'The unused provider should be deleted.' );
	}

	/**
	 * @testdox An invalid tracking URL is rejected and the existing value is preserved.
	 * @testWith ["javascript:alert(document.domain)"]
	 *           ["ftp://example.test/track/__PLACEHOLDER__"]
	 *           ["not-a-url"]
	 *
	 * @param string $invalid_url The rejected tracking URL template.
	 */
	public function test_shipping_providers_save_changes_rejects_invalid_tracking_url( string $invalid_url ): void {
		$this->enable_fulfillments_feature();
		$term_id = $this->create_custom_provider_term(
			'URL Provider',
			'url-provider',
			array( 'tracking_url_template' => 'https://existing.test/track/__PLACEHOLDER__' )
		);

		$response = $this->post_provider_changes(
			array(
				(string) $term_id => array( 'tracking_url_template' => $invalid_url ),
			)
		);

		$this->assertTrue( $response['success'] ?? false, 'The handler reports URL problems via the error field, not a failed request.' );
		$this->assertStringContainsString( 'valid HTTP or HTTPS URL', $response['data']['error'] ?? '' );
		$this->assertSame(
			'https://existing.test/track/__PLACEHOLDER__',
			get_term_meta( $term_id, 'tracking_url_template', true ),
			'A rejected URL should leave the stored value untouched.'
		);
	}

	/**
	 * @testdox An empty tracking URL clears the stored value.
	 */
	public function test_shipping_providers_save_changes_clears_tracking_url_with_empty_string(): void {
		$this->enable_fulfillments_feature();
		$term_id = $this->create_custom_provider_term(
			'Clearable Provider',
			'clearable-provider',
			array( 'tracking_url_template' => 'https://existing.test/track/__PLACEHOLDER__' )
		);

		$response = $this->post_provider_changes(
			array(
				(string) $term_id => array( 'tracking_url_template' => '' ),
			)
		);

		$this->assertTrue( $response['success'] ?? false, 'Clearing a tracking URL should succeed.' );
		$this->assertSame( '', get_term_meta( $term_id, 'tracking_url_template', true ), 'An empty string should clear the stored URL.' );
	}

	/**
	 * @testdox A wp_insert_term failure while creating a provider is surfaced in the response error.
	 */
	public function test_shipping_providers_save_changes_surfaces_insert_term_error(): void {
		$this->enable_fulfillments_feature();

		$fail_insert = static function () {
			return new WP_Error( 'insert_failed', 'Could not insert the term.' );
		};
		add_filter( 'pre_insert_term', $fail_insert );

		try {
			$response = $this->post_provider_changes(
				array(
					'new-row' => array(
						'newRow' => true,
						'name'   => 'Doomed Provider',
					),
				)
			);
		} finally {
			remove_filter( 'pre_insert_term', $fail_insert );
		}

		$this->assertTrue( $response['success'] ?? false, 'The handler reports insert failures via the error field, not a failed request.' );
		$this->assertSame( 'Could not insert the term.', $response['data']['error'] ?? '' );
		$this->assertFalse( get_term_by( 'name', 'Doomed Provider', self::PROVIDER_TAXONOMY ), 'No term should remain after an insert failure.' );
	}

	/**
	 * @testdox A wp_update_term failure for an unknown term id is surfaced in the response error.
	 */
	public function test_shipping_providers_save_changes_surfaces_update_term_error(): void {
		$this->enable_fulfillments_feature();

		// A numeric, non-newRow key for a term that does not exist makes wp_update_term return a WP_Error.
		$response = $this->post_provider_changes(
			array(
				'999999' => array( 'name' => 'Ghost Provider' ),
			)
		);

		$this->assertTrue( $response['success'] ?? false, 'The handler reports update failures via the error field, not a failed request.' );
		$this->assertNotEmpty( $response['data']['error'] ?? '', 'An update failure should be reported in the error field.' );
		$this->assertFalse( get_term_by( 'name', 'Ghost Provider', self::PROVIDER_TAXONOMY ), 'A failed update should not create a term.' );
	}

	/**
	 * Enable the fulfillments feature and register its taxonomy and classes.
	 */
	private function enable_fulfillments_feature(): void {
		update_option( 'woocommerce_feature_fulfillments_enabled', 'yes' );
		wc_get_container()->get( FulfillmentsController::class )->initialize_fulfillments();
	}

	/**
	 * Build the request payload with a valid admin nonce and fire the save-changes action.
	 *
	 * @param array $changes The changes payload to submit.
	 * @return array|null The decoded AJAX response.
	 */
	private function post_provider_changes( array $changes ) {
		$this->_setRole( 'administrator' );

		$_POST    = array(
			'wc_shipping_providers_nonce' => wp_create_nonce( 'wc_shipping_providers_nonce' ),
			'changes'                     => $changes,
		);
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test installs the real nonce immediately above.

		return $this->do_ajax( 'woocommerce_shipping_providers_save_changes' );
	}

	/**
	 * Create a custom shipping provider term with optional meta.
	 *
	 * @param string               $name The provider name.
	 * @param string               $slug The provider slug.
	 * @param array<string, mixed> $meta Term meta to set after creation.
	 * @return int The created term id.
	 */
	private function create_custom_provider_term( string $name, string $slug, array $meta = array() ): int {
		$term = wp_insert_term( $name, self::PROVIDER_TAXONOMY, array( 'slug' => $slug ) );
		$this->assertIsArray( $term, 'The fixture provider term should be created.' );

		$term_id = (int) $term['term_id'];
		foreach ( $meta as $key => $value ) {
			update_term_meta( $term_id, $key, $value );
		}

		return $term_id;
	}

	/**
	 * Insert a non-deleted fulfillment that references a provider slug, as the in-use check expects.
	 *
	 * @param string $provider_slug The provider slug the fulfillment references.
	 */
	private function seed_fulfillment_for_provider( string $provider_slug ): void {
		global $wpdb;
		$now = current_time( 'mysql', true );

		$wpdb->insert(
			$wpdb->prefix . 'wc_order_fulfillments',
			array(
				'entity_type'  => WC_Order::class,
				'entity_id'    => 1,
				'status'       => 'unfulfilled',
				'is_fulfilled' => 0,
				'date_updated' => $now,
			)
		);

		$wpdb->insert(
			$wpdb->prefix . 'wc_order_fulfillment_meta',
			// Column names of a custom fulfillments table, not a slow postmeta query.
			array(
				'fulfillment_id' => (int) $wpdb->insert_id,
				'meta_key'       => '_shipment_provider', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'     => wp_json_encode( $provider_slug ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'date_updated'   => $now,
			)
		);
	}

	/**
	 * Does the 'hard work' of triggering an ajax endpoint and capturing the response.
	 *
	 * @param string $ajax_action The action to be triggered.
	 *
	 * @return array|null
	 */
	private function do_ajax( string $ajax_action ) {
		$output_buffering_level = ob_get_level();

		try {
			// Note that _handleAjax makes use of output buffering, which the die
			// handler usually cleans up; the finally block below closes only any
			// buffer it leaves dangling so the buffer level stays balanced.
			$this->_handleAjax( $ajax_action );
		} catch ( Exception $e ) {
			unset( $e );
		} finally {
			while ( ob_get_level() > $output_buffering_level ) {
				ob_end_clean();
			}
		}

		$result               = json_decode( $this->_last_response, true );
		$this->_last_response = false;

		return $result;
	}
}
