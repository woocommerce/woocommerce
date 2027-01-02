<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\CostOfGoodsSold;

use Automattic\WooCommerce\Enums\OrderItemType;
use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Utilities\FeaturesUtil;
use WC_Abstract_Order;
use WC_Cache_Helper;
use WC_Order;
use WC_Order_Item;
use WC_Order_Item_Fee;
use WC_Order_Item_Product;
use WC_Order_Item_Shipping;

/**
 * Order item values that can affect costs during an order update.
 *
 * @internal
 * @since 11.6.0
 */
final class OrderItemCostInputs {

	/**
	 * Custom deductions used by the parent order, indexed by refund item ID.
	 *
	 * @since 11.6.0
	 */
	public const REFUND_COSTS_META_KEY = '_cogs_refund_costs';

	/**
	 * Refund deletion clears the IDs before the parent save clears the amounts used by cost filters.
	 *
	 * @since 11.6.0
	 * @param int $order_id Parent order ID.
	 */
	public static function clear_refund_totals( int $order_id ): void {
		$prefix = WC_Cache_Helper::get_cache_prefix( 'orders' );
		foreach ( array( 'total_refunded', 'total_tax_refunded', 'total_shipping_tax_refunded', 'total_shipping_refunded' ) as $key ) {
			wp_cache_delete( $prefix . $key . $order_id, 'orders' );
		}
	}

	/**
	 * A failed order query or an unreadable refund can leave a partial list in cache. Check IDs without loading the objects.
	 *
	 * @since 11.6.0
	 * @param WC_Order $order   Order being edited.
	 * @param array    $refunds Refunds returned by the order.
	 */
	public static function has_all_refunds( WC_Order $order, array $refunds ): bool {
		if ( ! $order->get_id() ) {
			return true;
		}
		$ids    = wc_get_orders(
			array(
				'type'   => 'shop_order_refund',
				'parent' => $order->get_id(),
				'limit'  => -1,
				'return' => 'ids',
			)
		);
		$loaded = array_map( static fn( $refund ) => $refund->get_id(), $refunds );
		if ( is_array( $ids ) && ! array_diff( $ids, $loaded ) && ! array_diff( $loaded, $ids ) ) {
			return true;
		}
		wp_cache_delete( WC_Cache_Helper::get_cache_prefix( 'orders' ) . 'refund_ids' . $order->get_id(), 'orders' );
		return false;
	}

	/**
	 * Compare against the values the existing form and save handler produce on an unchanged submission.
	 * Only normalize the cost snapshot. The editor still saves metadata as before.
	 *
	 * @since 11.6.0
	 * @param WC_Order_Item $line       Original order item.
	 * @param array         $keys       Submitted custom field keys by ID.
	 * @param bool          $items_only Whether the fields came from the serialized items table.
	 * @return array
	 */
	public static function capture_form_fields( WC_Order_Item $line, array $keys, bool $items_only ): array {
		$inputs = self::capture( $line, $keys );
		foreach ( $inputs['meta'] ?? array() as $id => list( $key, $value ) ) {
			// Browsers decode entities in inputs and discard the first newline in a textarea.
			$key   = str_replace( array( "\r", "\n" ), '', html_entity_decode( $key, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			$value = preg_replace( '/^\n/', '', $value );
			if ( $line instanceof WC_Order_Item_Shipping ) {
				$key = $items_only ? $key : wp_slash( $key );
			} else {
				$key = substr( $items_only ? wp_unslash( $key ) : $key, 0, 255 );
			}
			$inputs['meta'][ $id ] = array( $key, $items_only ? wp_unslash( $value ) : $value );
		}
		return $inputs;
	}

	/**
	 * WordPress saves fields independently. Some may keep their original value while others use the form value.
	 *
	 * @since 11.6.0
	 * @param array $stored Current field values by ID.
	 * @param array $fields Submitted keys, original values and optional browser values.
	 */
	public static function matches_saved_fields( array $stored, array $fields ): bool {
		if ( array_keys( $stored ) !== array_keys( $fields[1] ) ) {
			return false;
		}
		foreach ( $stored as $id => $value ) {
			if ( $value !== $fields[1][ $id ] && ( $fields[2][ $id ] ?? null ) !== $value ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Compare submitted fields in storage units, excluding unrelated changes such as stock reduction.
	 *
	 * @since 11.6.0
	 * @param WC_Order_Item $item Order item.
	 * @param array         $keys Submitted field names.
	 * @return array
	 */
	public static function submitted_item_fields( WC_Order_Item $item, array $keys ): array {
		$ids = array();
		foreach ( $item->get_meta_data() as $meta ) {
			if ( in_array( $meta->key, $keys, true ) ) {
				$ids[ $meta->id ] = true;
			}
		}
		return self::capture( $item, $ids )['meta'] ?? array();
	}

	/**
	 * REST saves existing items while preparing the order, before calculating taxes and totals.
	 *
	 * @since 11.6.0
	 * @param \WP_REST_Request $request Order update request.
	 * @throws \WC_Data_Exception If the original costs cannot be loaded.
	 * @return array|null Original costs for a completed order that will recalculate totals.
	 */
	public static function capture_rest_update( \WP_REST_Request $request ): ?array {
		if ( empty( $request['id'] ) || ( ! empty( $request['status'] ) && OrderStatus::COMPLETED !== $request['status'] )
			|| ! FeaturesUtil::feature_is_enabled( 'cost_of_goods_sold' )
			|| ! ( isset( $request['billing'] ) || isset( $request['shipping'] ) || isset( $request['line_items'] ) || isset( $request['shipping_lines'] ) || isset( $request['fee_lines'] ) || isset( $request['coupon_lines'] ) ) ) {
			return null;
		}

		// The REST controllers prepare a WC_Order even if the order factory uses an extension subclass.
		try {
			$order = new WC_Order( absint( $request['id'] ) );
		} catch ( \Exception $e ) {
			throw new \WC_Data_Exception( 'woocommerce_unreadable_order_items', esc_html__( 'Could not load all order items.', 'woocommerce' ) );
		}
		if ( ! $order->has_status( OrderStatus::COMPLETED ) || ! $order->has_cogs() ) {
			return null;
		}

		$original = self::capture_order( $order );
		if ( null === $original ) {
			throw new \WC_Data_Exception( 'woocommerce_unreadable_order_items', esc_html__( 'Could not load all order items.', 'woocommerce' ) );
		}

		foreach ( array( 'line_items', 'shipping_lines', 'fee_lines' ) as $group ) {
			foreach ( (array) $request[ $group ] as $posted ) {
				if ( ! empty( $posted['id'] ) && ! empty( $posted['meta_data'] ) ) {
					$item = $order->get_item( absint( $posted['id'] ), false );
					if ( $item ) {
						// A metadata ID can select a different key, including a deletion with an empty key.
						$keys = array_merge( $original['posted_meta'][ $item->get_id() ][0] ?? array(), array_column( (array) $posted['meta_data'], 'key' ) );
						$ids  = array_map( 'absint', array_column( (array) $posted['meta_data'], 'id' ) );
						if ( $ids ) {
							$keys = array_merge( $keys, array_intersect_key( array_column( $item->get_meta_data(), 'key', 'id' ), array_flip( $ids ) ) );
						}
						$original['posted_meta'][ $item->get_id() ] = array( $keys, self::submitted_item_fields( $item, $keys ) );
					}
				}
			}
		}
		// A pre-insert callback can save a recalculated copy before the order saves its cached lines.
		$original['calculated'] = new \ArrayObject();
		$original['rest']       = true;
		return $original;
	}

	/**
	 * A failed refund lookup makes the cost snapshot incomplete.
	 *
	 * @param WC_Abstract_Order $order  Order being edited.
	 * @param bool              $verify Check the initial list against stored refund IDs.
	 */
	private static function read_refunds( WC_Abstract_Order $order, bool $verify = false ): ?array {
		if ( ! $order instanceof WC_Order ) {
			return array();
		}
		try {
			$refunds = $order->get_refunds();
			return ! $verify || self::has_all_refunds( $order, $refunds ) ? $refunds : null;
		} catch ( \Throwable $e ) {
			wc_get_logger()->error( 'Could not verify order refunds.', array( 'exception' => $e ) );
			return null;
		}
	}

	/**
	 * Capture the sale before the editor or an extension changes its items or refunds.
	 *
	 * @since 11.6.0
	 * @param WC_Abstract_Order $order Order being edited.
	 * @return array|null Null when an item could not be loaded.
	 */
	public static function capture_order( WC_Abstract_Order $order ): ?array {
		$refunds = self::read_refunds( $order, true );
		if ( null === $refunds ) {
			return null;
		}

		// With an order adjustment, keep the extension's storage conversion without applying a display getter.
		$getter = has_filter( 'woocommerce_order_item_get_cogs_value' );
		$load   = has_filter( 'woocommerce_load_order_item_cogs_value' );
		$save   = has_filter( 'woocommerce_save_order_item_cogs_value' );
		$loaded = $load && $save && ! $getter && self::has_order_adjustment( $order );
		$items  = self::capture_items( $order, $refunds, $loaded );
		if ( null === $items ) {
			return null;
		}
		$original = array(
			'completed'  => $order->has_status( OrderStatus::COMPLETED ),
			'items'      => $items,
			'refunds'    => $refunds ? self::capture_refunds( $order, $refunds, $loaded ) : array(),
			'use_getter' => $loaded,
		);
		if ( ! $save || ( ! $getter && ! $load ) || $loaded ) {
			return $original;
		}

		// When storage units are ambiguous, additions alone can keep the original order contribution.
		foreach ( $order->get_items( array( OrderItemType::LINE_ITEM, OrderItemType::FEE, OrderItemType::SHIPPING, OrderItemType::TAX, OrderItemType::COUPON ) ) as $line ) {
			if ( ! $line->has_cogs() ) {
				continue;
			}
			$stored = wc_get_order_item_meta( $line->get_id(), '_cogs_value', true );
			if ( is_numeric( $stored ) && ( (float) $stored !== $line->get_cogs_value( 'edit' ) || ( $getter && (float) $stored !== $line->get_cogs_value() ) ) ) {
				$original['cost_total'] = self::recorded_order_cost( $order );
				break;
			}
		}

		// Only use a getter for the entire edit when it alone explains the recorded net cost.
		if ( isset( $original['cost_total'] ) && ! self::has_order_adjustment( $order ) ) {
			$history = $refunds ? $original['refunds'] : self::capture_refunds( $order, array() );
			if ( ! self::matches_order_cost( $history ) ) {
				$filtered = self::capture_refunds( $order, $refunds, true );
				if ( self::matches_order_cost( $filtered ) ) {
					$original['use_getter'] = true;
					$original['items']      = self::capture_items( $order, $refunds, true );
					$original['refunds']    = $refunds ? $filtered : array();
				}
			}
		}
		return $original;
	}

	/**
	 * Check whether the sale less standard or uniquely identifiable custom deductions matches the order cost.
	 *
	 * @param array $history Cost of the sale and its refunds in the same units.
	 */
	private static function matches_order_cost( array $history ): bool {
		return isset( $history['adjustment'] ) && ( abs( $history['adjustment'] ) < 0.000001 || self::custom_refund_costs( $history ) );
	}

	/**
	 * Read the current cost without applying display filters.
	 *
	 * @param WC_Abstract_Order $order Order being edited.
	 */
	private static function recorded_order_cost( WC_Abstract_Order $order ): float {
		return (float) ( $order->get_changes()['cogs_total_value'] ?? $order->get_base_data()['cogs_total_value'] ?? 0 );
	}

	/**
	 * A subclass or filter can adjust costs even for refunds without product lines.
	 *
	 * @since 11.6.0
	 * @param WC_Abstract_Order $order Order being edited.
	 */
	public static function has_order_adjustment( WC_Abstract_Order $order ): bool {
		// The admin order subclass inherits both cost methods unchanged.
		return has_filter( 'woocommerce_calculated_order_cogs_value' )
			|| WC_Order::class !== ( new \ReflectionMethod( $order, 'calculate_cogs_total_value_core' ) )->getDeclaringClass()->getName()
			|| WC_Abstract_Order::class !== ( new \ReflectionMethod( $order, 'calculate_cogs_total_value' ) )->getDeclaringClass()->getName();
	}

	/**
	 * A save filter can reverse a conversion made on load or by the getter.
	 *
	 * @since 11.6.0
	 */
	public static function has_cost_conversion(): bool {
		return has_filter( 'woocommerce_save_order_item_cogs_value' )
			&& ( has_filter( 'woocommerce_order_item_get_cogs_value' ) || has_filter( 'woocommerce_load_order_item_cogs_value' ) );
	}

	/**
	 * Compare an explicit calculation with the persisted order at the precision used by metadata.
	 * Include refund amounts even after a temporary order filter has been removed.
	 *
	 * @since 11.6.0
	 * @param WC_Abstract_Order $order Order receiving products.
	 */
	public static function capture_calculation( WC_Abstract_Order $order ): ?array {
		$items = self::capture_items( $order, null, false, true );
		if ( null === $items ) {
			return null;
		}
		return array(
			'total' => (string) self::recorded_order_cost( $order ),
			'items' => $items,
		);
	}

	/**
	 * Check the whole calculation in stored units or, with a paired save filter, in getter units.
	 * The previous order total can include an adjustment, so it cannot identify those units.
	 *
	 * @since 11.6.0
	 * @param WC_Order $order    Persisted order.
	 * @param array    $explicit Calculation made by an extension.
	 */
	public static function matches_calculation( WC_Order $order, array $explicit ): bool {
		if ( (string) self::recorded_order_cost( $order ) !== $explicit['total'] ) {
			return false;
		}
		$items = $explicit['items'];
		foreach ( $items as $key => $line ) {
			if ( isset( $line['pending'] ) ) {
				// A bundle can have several lines without IDs until save_items() runs.
				$id = $line['pending']->get_id();
				if ( ! $id || isset( $items[ $id ] ) ) {
					return false;
				}
				unset( $line['pending'], $items[ $key ] );
				$items[ $id ] = $line;
			}
		}
		ksort( $items );
		$refunds = $order->get_refunds();
		$saved   = self::capture_items( $order, $refunds, false, true );
		if ( $saved === $items ) {
			return true;
		}
		return null !== $saved && self::has_cost_conversion()
			&& self::capture_items( $order, $refunds, true, true ) === $items;
	}

	/**
	 * Compare saved costs separately from the inputs so a hook can reprice a line itself.
	 *
	 * @since 11.6.0
	 * @param WC_Abstract_Order $order      Order being edited.
	 * @param array|null        $refunds    Refunds already loaded for this order.
	 * @param bool              $use_getter Whether to compare costs in filtered units.
	 * @param bool              $explicit   Whether to match an explicit calculation across a save.
	 * @return array|null Null when an item could not be loaded.
	 */
	public static function capture_items( WC_Abstract_Order $order, ?array $refunds = null, bool $use_getter = false, bool $explicit = false ): ?array {
		$items = array();
		$lines = $order->get_items( array( OrderItemType::LINE_ITEM, OrderItemType::FEE, OrderItemType::SHIPPING, OrderItemType::TAX, OrderItemType::COUPON ) );
		if ( $order->has_item_read_error() ) {
			return null;
		}
		if ( $order instanceof WC_Order ) {
			$refunds = $refunds ?? self::read_refunds( $order );
			if ( null === $refunds ) {
				return null;
			}
			$adjusts = $explicit || self::has_order_adjustment( $order );
			foreach ( $refunds as $refund ) {
				if ( $adjusts ) {
					// An order adjustment can depend on refunds without product lines.
					$items[ 'refund_' . $refund->get_id() ] = $refund->get_amount( 'edit' );
				}
				$refund_lines = $refund->get_items();
				if ( $refund->has_item_read_error() ) {
					return null;
				}
				foreach ( $refund_lines as $line ) {
					$items[ $line->get_id() ] = array(
						'inputs' => self::refund_inputs( $line ),
						'cost'   => self::recorded_item_cost( $line, ! $explicit && $use_getter ),
					);
				}
			}
		}
		foreach ( $lines as $item ) {
			$id = $item->get_id();
			// Even products without their own cost can affect order-level adjustments.
			if ( $item instanceof WC_Order_Item_Product || $item->has_cogs() ) {
				$line = array(
					'inputs' => self::capture( $item, array() ),
					'cost'   => self::recorded_item_cost( $item, $use_getter ),
				);
				if ( $explicit ) {
					$line['cost'] = (string) $line['cost'];
				}
			} elseif ( ! empty( $adjusts ) && ( $item instanceof WC_Order_Item_Shipping || $item instanceof WC_Order_Item_Fee ) ) {
				$line = self::capture( $item, array(), true );
			} else {
				continue;
			}
			// An unsaved fee or shipping line must not share the product additions key.
			if ( ! $id && ( $explicit || ! $item instanceof WC_Order_Item_Product ) ) {
				$id              = -spl_object_id( $item );
				$line['pending'] = $item;
			}
			$items[ $id ] = $line;
		}
		ksort( $items );
		return $items;
	}

	/**
	 * Use the saved amount after a filtered read or save, unless the extension
	 * controls both storage and loading.
	 *
	 * @since 11.6.0
	 * @param WC_Order_Item $item       Sale or refund line.
	 * @param bool          $use_getter Whether the getter converts stored costs to order units.
	 */
	public static function recorded_item_cost( WC_Order_Item $item, bool $use_getter = false ): float {
		// A pending calculation contributes its filtered value until the item is saved.
		if ( $use_getter || isset( $item->get_changes()['cogs_value'] ) ) {
			return $item->get_cogs_value();
		}
		$filtered_load = has_filter( 'woocommerce_load_order_item_cogs_value' );
		if ( $item->get_id() && ( $filtered_load || has_filter( 'woocommerce_order_item_get_cogs_value' ) ) ) {
			$stored        = wc_get_order_item_meta( $item->get_id(), '_cogs_value', true );
			$filtered_save = has_filter( 'woocommerce_save_order_item_cogs_value' );
			// Without core metadata, the load filter never runs. An extension can supply the cost through the getter.
			if ( '' === $stored ) {
				return $filtered_save ? $item->get_cogs_value() : 0.0;
			}
			if ( is_numeric( $stored ) ) {
				return (float) $stored;
			}
		}
		return $item->get_cogs_value( 'edit' );
	}

	/**
	 * Prefer the deductions used by the parent order. For older orders without a record,
	 * compare saved and prorated deductions with the historical total.
	 *
	 * @param WC_Abstract_Order $order      Original order.
	 * @param array             $refunds    Original refunds.
	 * @param bool              $use_getter Whether to calculate in filtered units.
	 */
	private static function capture_refunds( WC_Abstract_Order $order, array $refunds, bool $use_getter = false ): array {
		$total     = self::recorded_order_cost( $order );
		$deduction = -$total;
		$lines     = array();
		foreach ( $order->get_items() as $line ) {
			$lines[ $line->get_id() ] = $line;
			$deduction               += self::recorded_item_cost( $line, $use_getter );
		}

		$recorded  = $refunds ? $order->get_meta( self::REFUND_COSTS_META_KEY, true, 'edit' ) : array();
		$recorded  = is_array( $recorded ) ? $recorded : array();
		$saved     = array();
		$standard  = array();
		$confirmed = array();
		foreach ( $refunds as $refund ) {
			foreach ( $refund->get_items() as $item ) {
				if ( $item->has_cogs() ) {
					$id              = $item->get_id();
					$standard[ $id ] = self::refund_cost( $item, $lines, $use_getter );
					$known           = self::recorded_refund_cost( $item, $recorded );
					if ( null === $known ) {
						// A replacement product invalidates the previous deduction.
						if ( $item instanceof WC_Order_Item_Product && ! isset( $recorded[ $id ] ) && self::refunded_sale( $item, $lines ) ) {
							$saved[ $id ] = abs( self::recorded_item_cost( $item, $use_getter ) );
						}
					} else {
						// Exclude confirmed overrides when inferring other, older deductions.
						$confirmed[ $id ] = $known;
						$deduction       -= $known - $standard[ $id ];
					}
				}
			}
		}

		// An order adjustment can explain the difference between the sale and the recorded total.
		if ( self::has_order_adjustment( $order ) ) {
			return array( 'standard' => $standard );
		}

		foreach ( $order->get_items( array( OrderItemType::FEE, OrderItemType::SHIPPING, OrderItemType::TAX, OrderItemType::COUPON ) ) as $item ) {
			if ( $item->has_cogs() ) {
				$deduction += self::recorded_item_cost( $item, $use_getter );
			}
		}

		return array(
			'total'      => $total,
			'saved'      => $saved,
			'confirmed'  => $confirmed,
			'standard'   => $standard,
			'adjustment' => $deduction - array_sum( $standard ),
		);
	}

	/**
	 * Undo only known deductions when other legacy refunds cannot be allocated.
	 *
	 * @since 11.6.0
	 * @param array $original Order snapshot before deletion.
	 * @param array $current  Remaining cost inputs.
	 */
	public static function cost_after_refund_removal( array $original, array $current ): ?float {
		$removed = array_diff_key( $original['items'], $current );
		if ( ! $removed || array_diff_key( $original['items'], $removed ) !== $current ) {
			return null;
		}

		$history = $original['refunds'];
		$total   = $history['total'];
		foreach ( $removed as $id => $line ) {
			if ( isset( $history['confirmed'][ $id ] ) ) {
				$total += $history['confirmed'][ $id ];
			} elseif ( isset( $history['saved'][ $id ] ) && abs( $history['saved'][ $id ] - $history['standard'][ $id ] ) < 0.000001 ) {
				$total += $history['standard'][ $id ];
			} else {
				return null;
			}
		}
		foreach ( $history['saved'] as $id => $cost ) {
			if ( abs( $cost - $history['standard'][ $id ] ) >= 0.000001 ) {
				return $total;
			}
		}
		return null;
	}

	/**
	 * Keep custom costs only when a unique combination of saved and prorated refund
	 * costs explains the recorded total. Limit the number of candidate totals on large orders.
	 *
	 * @since 11.6.0
	 * @param array $refunds Refund costs before the edit.
	 * @return array|null Null when a legacy deduction cannot be assigned uniquely.
	 */
	public static function custom_refund_costs( array $refunds ): ?array {
		if ( ! isset( $refunds['adjustment'] ) || abs( $refunds['adjustment'] ) < 0.000001 ) {
			return array();
		}

		// Start with all refunds prorated. Each saved cost can replace its prorated cost once.
		$matches = array( '0.000000' => array( 0.0, array() ) );
		foreach ( $refunds['saved'] as $id => $cost ) {
			$difference = $cost - $refunds['standard'][ $id ];
			if ( abs( $difference ) < 0.000001 ) {
				continue;
			}

			foreach ( $matches as list( $amount, $items ) ) {
				// Round only the lookup key. Prorated costs can have repeating decimals.
				$total = $amount + $difference;
				$key   = sprintf( '%.6F', $total );
				// Null means that more than one set of refunds gives the same amount.
				$unique          = null !== $items && ! isset( $matches[ $key ] );
				$matches[ $key ] = array( $total, $unique ? $items + array( $id => $cost ) : null );
				if ( count( $matches ) > 256 ) {
					return null;
				}
			}
		}
		$match = null;
		foreach ( $matches as list( $amount, $items ) ) {
			if ( abs( $amount - $refunds['adjustment'] ) < 0.000001 ) {
				if ( null === $items || null !== $match ) {
					return null;
				}
				$match = $items;
			}
		}
		return $match ?? ( empty( $refunds['saved'] ) ? array() : null );
	}

	/**
	 * Identify the sale and quantity even when the catalog product no longer exists.
	 *
	 * @since 11.6.0
	 * @param WC_Order_Item $item Refund item.
	 */
	public static function refund_inputs( WC_Order_Item $item ): array {
		$inputs = array( 'sale_id' => absint( $item->get_meta( '_refunded_item_id', true, 'edit' ) ) );
		if ( $item instanceof WC_Order_Item_Product ) {
			$inputs['quantity'] = (string) $item->get_quantity( 'edit' );
			$inputs            += self::product_ids( $item );
		}
		return $inputs;
	}

	/**
	 * The CRUD setters reject deleted catalog IDs even when the line still stores them.
	 *
	 * @param WC_Order_Item_Product $item Sale or refund line.
	 */
	private static function product_ids( WC_Order_Item_Product $item ): array {
		$ids = array();
		foreach ( array( 'product_id', 'variation_id' ) as $key ) {
			$id          = $item->{"get_$key"}( 'edit' );
			$ids[ $key ] = $id || ! $item->get_id() || isset( $item->get_changes()[ $key ] ) ? $id : absint( wc_get_order_item_meta( $item->get_id(), '_' . $key, true ) );
		}
		return $ids;
	}

	/**
	 * Read a saved deduction for an unchanged refund line. JSON can turn whole amounts into integers.
	 *
	 * @since 11.6.0
	 * @param WC_Order_Item $item     Refund item.
	 * @param array         $recorded Deductions on the parent order.
	 */
	public static function recorded_refund_cost( WC_Order_Item $item, array $recorded ): ?float {
		$entry = $recorded[ $item->get_id() ] ?? null;
		$cost  = $entry['cost'] ?? null;
		if ( ( is_int( $cost ) || is_float( $cost ) ) && is_finite( $cost ) && $cost >= 0 && ( $entry['inputs'] ?? null ) === self::refund_inputs( $item ) ) {
			return (float) $cost;
		}
		return null;
	}

	/**
	 * Find the original sale when the refund still refers to the same product and variation.
	 *
	 * @param WC_Order_Item_Product $item  Refund item.
	 * @param array                 $lines Sale lines by ID.
	 */
	private static function refunded_sale( WC_Order_Item_Product $item, array $lines ): ?WC_Order_Item_Product {
		$line = $lines[ absint( $item->get_meta( '_refunded_item_id', true, 'edit' ) ) ] ?? null;
		if ( ! $line instanceof WC_Order_Item_Product
			|| $line->get_quantity( 'edit' ) <= 0
			|| self::product_ids( $line ) !== self::product_ids( $item ) ) {
			return null;
		}
		return $line;
	}

	/**
	 * Prorate only a standard refund of the same product and variation.
	 *
	 * @since 11.6.0
	 * @param WC_Order_Item $item       Refund item.
	 * @param array         $lines      Sale lines by ID.
	 * @param bool          $use_getter Whether to calculate in filtered units.
	 * @param array         $sale_costs Costs already counted in this order calculation, keyed by sale line ID.
	 */
	public static function refund_cost( WC_Order_Item $item, array $lines, bool $use_getter = false, array $sale_costs = array() ): float {
		if ( $item instanceof WC_Order_Item_Product ) {
			$line = self::refunded_sale( $item, $lines );
			if ( $line ) {
				$cost = $sale_costs[ $line->get_id() ] ?? self::recorded_item_cost( $line, $use_getter );
				return abs( $cost / $line->get_quantity( 'edit' ) * $item->get_quantity( 'edit' ) );
			}
		}
		return abs( self::recorded_item_cost( $item, $use_getter ) );
	}

	/**
	 * Capture the product details and submitted custom fields before or after save hooks run.
	 *
	 * @since 11.6.0
	 * @param WC_Order_Item $item        Order item.
	 * @param array         $meta_keys   Submitted field names indexed by metadata ID.
	 * @param bool          $adjustments Include fields used for order adjustments on items without costs.
	 * @return array
	 */
	public static function capture( WC_Order_Item $item, array $meta_keys, bool $adjustments = false ): array {
		$inputs = array();
		if ( $item instanceof WC_Order_Item_Product ) {
			$inputs             = self::product_ids( $item );
			$inputs['quantity'] = (string) $item->get_quantity( 'edit' );
		} elseif ( $item instanceof WC_Order_Item_Shipping || $item instanceof WC_Order_Item_Fee ) {
			$costed = $item->has_cogs();
			if ( $costed ) {
				$inputs['total'] = (float) $item->get_total( 'edit' );
			}
			if ( ( $costed || $adjustments ) && $item instanceof WC_Order_Item_Shipping ) {
				// The editor can supply a default label without changing the shipping method.
				$inputs['method_id']   = $item->get_method_id( 'edit' );
				$inputs['instance_id'] = $item->get_instance_id( 'edit' );
			} elseif ( $costed || $adjustments ) {
				$inputs['name'] = html_entity_decode( (string) $item->get_name( 'edit' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				if ( $costed ) {
					$inputs['tax_class'] = $item->get_tax_class( 'edit' );
				}
			}
		}

		if ( $meta_keys ) {
			foreach ( $item->get_meta_data() as $meta ) {
				if ( ! isset( $meta_keys[ (int) $meta->id ] ) ) {
					continue;
				}

				// Browsers submit CRLF even for unchanged textareas.
				$value = $meta->value;
				if ( is_scalar( $value ) ) {
					$value = str_replace( array( "\r\n", "\r" ), "\n", (string) $value );
				}
				$inputs['meta'][ (int) $meta->id ] = array( $meta->key, maybe_serialize( $value ) );
			}
		}

		return $inputs;
	}
}
