<?php
/**
 * REST API Orders controller
 *
 * Handles requests to the /orders endpoint.
 *
 * @package WooCommerce\RestApi
 * @since    2.6.0
 */

use Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields;
use Automattic\WooCommerce\Blocks\Package;
use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Internal\CostOfGoodsSold\CogsAwareTrait;
use Automattic\WooCommerce\Internal\RestApi\OrderLineItemValidationTrait;
use Automattic\WooCommerce\Internal\Tax\EnteredLinePrice;
use Automattic\WooCommerce\Internal\Utilities\Users;
use Automattic\WooCommerce\Utilities\ArrayUtil;
use Automattic\WooCommerce\Utilities\OrderUtil;
use Automattic\WooCommerce\Utilities\MetaDataUtil;
use Automattic\WooCommerce\Utilities\NumberUtil;
use Automattic\WooCommerce\Utilities\StringUtil;

defined( 'ABSPATH' ) || exit;

/**
 * REST API Orders controller class.
 *
 * @package WooCommerce\RestApi
 * @extends WC_REST_Orders_V2_Controller
 */
class WC_REST_Orders_Controller extends WC_REST_Orders_V2_Controller {
	use CogsAwareTrait;
	use OrderLineItemValidationTrait;

	/**
	 * Endpoint namespace.
	 *
	 * @var non-falsy-string
	 */
	protected $namespace = 'wc/v3';

	/**
	 * Defer item saves and stock adjustments during preparation until the
	 * prepared order has been validated (see validate_coupons()), so a
	 * rejected update persists nothing.
	 *
	 * @var bool
	 */
	protected $defer_item_persistence = true;

	/**
	 * Coupon codes validated by save_object() for the request currently being
	 * saved, so calculate_coupons() does not validate them a second time.
	 * Null while no request has been pre-validated. Request-local: reset at
	 * the start of every save_object() call.
	 *
	 * @var string[]|null
	 */
	private $prepared_coupon_codes = null;

	/**
	 * Validate the coupons in a request against an order, without changing anything.
	 *
	 * Mirrors every rejection calculate_coupons() can produce, including the
	 * ones that otherwise only surface from WC_Order::apply_coupon() after
	 * earlier changes have been saved. Read-only: nothing is applied or saved.
	 *
	 * @throws WC_REST_Exception When a coupon in the request is invalid.
	 * @param WP_REST_Request<array<string, mixed>> $request Request object.
	 * @param WC_Order                              $order   Order data, in its proposed (unsaved) state.
	 * @return string[] Validated coupon codes from the request, in request order.
	 */
	protected function validate_coupons( $request, $order ) {
		if ( ! isset( $request['coupon_lines'] ) ) {
			return array();
		}

		if ( ! $order->get_prices_include_tax() || ! wc_tax_enabled() ) {
			return $this->validate_coupons_against_proposed_state( $request, $order );
		}

		// WC_Discounts::get_object_subtotal() judges tax-inclusive spend
		// limits against the order's stored total tax, which still describes
		// the persisted order, not the proposed one. Project the proposed
		// tax onto the in-memory order for the duration of validation so
		// the spend limits are judged on the proposed gross amount, and
		// restore the stored values afterwards, whatever the outcome. The
		// projection is computed purely (see get_projected_tax_totals()):
		// nothing is calculated on, or saved through, the order itself, and
		// WC_Order::apply_coupon() after the real calculate_totals() in
		// save_object() remains the authoritative check.
		// The snapshot uses the edit context: the view context applies the
		// woocommerce_order_get_cart_tax / _shipping_tax filters, and
		// restoring a filtered value would write it into the order's
		// pending data, where a later save in the same request would
		// persist a value that was never stored.
		$previous_cart_tax     = $order->get_cart_tax( 'edit' );
		$previous_shipping_tax = $order->get_shipping_tax( 'edit' );
		$projected_taxes       = $this->get_projected_tax_totals( $order );

		// The spend basis also reads the line subtotals, which for lines
		// split from an entered price change with the proposed tax
		// location, and WC_Discounts reads fee totals when a coupon is
		// applied. Snapshot the stored amounts of every line the
		// projection recalculated, and of every fee it capped, in the
		// edit context and for the same reason as the tax snapshot
		// above, so they can be put back exactly after validation.
		$previous_split_amounts = array();

		foreach ( $projected_taxes['split_amounts'] as $split_amount ) {
			$split_item               = $split_amount['item'];
			$split_taxes              = $split_item->get_taxes( 'edit' );
			$previous_split_amounts[] = array(
				'item'           => $split_item,
				'subtotal'       => $split_item->get_subtotal( 'edit' ),
				'total'          => $split_item->get_total( 'edit' ),
				'subtotal_taxes' => (array) ( $split_taxes['subtotal'] ?? array() ),
				'total_taxes'    => (array) ( $split_taxes['total'] ?? array() ),
			);
		}

		$previous_fee_totals = array();

		foreach ( $projected_taxes['capped_fee_totals'] as $capped_fee ) {
			$previous_fee_totals[] = array(
				'item'  => $capped_fee['item'],
				'total' => $capped_fee['item']->get_total( 'edit' ),
			);
		}

		try {
			foreach ( $projected_taxes['split_amounts'] as $split_amount ) {
				$split_amount['item']->set_split_amounts( $split_amount['subtotal'], $split_amount['subtotal_taxes'], $split_amount['total'], $split_amount['total_taxes'] );
			}

			foreach ( $projected_taxes['capped_fee_totals'] as $capped_fee ) {
				$capped_fee['item']->set_total( $capped_fee['total'] );
			}

			$order->set_cart_tax( (string) $projected_taxes['cart_tax'] );
			$order->set_shipping_tax( (string) $projected_taxes['shipping_tax'] );

			return $this->validate_coupons_against_proposed_state( $request, $order );
		} finally {
			$order->set_cart_tax( (string) $previous_cart_tax );
			$order->set_shipping_tax( (string) $previous_shipping_tax );

			foreach ( $previous_fee_totals as $previous_fee ) {
				$previous_fee['item']->set_total( $previous_fee['total'] );
			}

			foreach ( $previous_split_amounts as $previous_split ) {
				$previous_split['item']->set_split_amounts( $previous_split['subtotal'], $previous_split['subtotal_taxes'], $previous_split['total'], $previous_split['total_taxes'] );
			}
		}
	}

	/**
	 * Compute the tax totals the proposed order state would produce, without
	 * persisting or firing anything.
	 *
	 * Mirrors WC_Abstract_Order::calculate_taxes() and update_taxes():
	 * each proposed line and fee item is taxed with WC_Tax::calc_tax() at
	 * the rates WC_Tax::find_rates() resolves for the order's tax location
	 * and the item's tax class, shipping items use the shipping tax class
	 * (inheriting the first line tax class when configured to), and the
	 * per-rate amounts are aggregated with update_taxes()' rounding rules.
	 * No order or item method that saves, sets item taxes, or fires order
	 * actions is called; only the value filters inside WC_Tax run, exactly
	 * as they do during a real recalculation.
	 *
	 * Lines split from an entered tax-inclusive price are projected by
	 * running EnteredLinePrice's own split on a clone of the line (see
	 * get_projected_item_taxes()), so the projection matches a real
	 * recalculation for them. A line whose snapshot cannot be matched
	 * (for example, when its order cannot be loaded) is projected from
	 * its stored total as before. The authoritative apply-time
	 * validation still decides accepted requests.
	 *
	 * @param WC_Order $order Order data, in its proposed (unsaved) state.
	 * @return array{cart_tax: float, shipping_tax: float, split_amounts: array<int, array<string, mixed>>, capped_fee_totals: array<int, array<string, mixed>>} Projected tax totals, the split lines' projected amounts, and the fees whose projected total is capped.
	 */
	protected function get_projected_tax_totals( $order ) {
		$calculate_tax_for = $order->get_taxable_location();

		/**
		 * This filter is documented in includes/abstracts/abstract-wc-order.php
		 *
		 * @since 3.3.0
		 */
		$is_vat_exempt = (bool) apply_filters( 'woocommerce_order_is_vat_exempt', 'yes' === $order->get_meta( 'is_vat_exempt' ), $order );

		$shipping_tax_class = get_option( 'woocommerce_shipping_tax_class' );

		if ( 'inherit' === $shipping_tax_class ) {
			$found_classes      = array_intersect( array_merge( array( '' ), WC_Tax::get_tax_class_slugs() ), $order->get_items_tax_classes() );
			$shipping_tax_class = count( $found_classes ) ? current( $found_classes ) : false;

			if ( false === $shipping_tax_class && 0 === count( $order->get_items() ) ) {
				$shipping_tax_class = '';
			}
		}

		$round_at_subtotal = 'yes' === get_option( 'woocommerce_tax_round_at_subtotal' );
		$cart_taxes        = array();
		$shipping_taxes    = array();
		$split_amounts     = array();
		$capped_fee_totals = array();

		if ( ! $is_vat_exempt ) {
			$projected_totals = array();

			/**
			 * Item being taxed.
			 *
			 * @var WC_Order_Item_Product $item
			 */
			foreach ( $order->get_items( 'line_item' ) as $item ) {
				$split_amount = null;

				foreach ( $this->get_projected_item_taxes( $item, $calculate_tax_for, $order, $is_vat_exempt, $round_at_subtotal, $split_amount ) as $tax_rate_id => $tax ) {
					$tax_amount = (float) $tax;

					if ( ! $round_at_subtotal ) {
						$tax_amount = (float) wc_round_tax_total( $tax_amount );
					}

					$cart_taxes[ $tax_rate_id ] = isset( $cart_taxes[ $tax_rate_id ] ) ? (float) $cart_taxes[ $tax_rate_id ] + $tax_amount : $tax_amount;
				}

				if ( null !== $split_amount ) {
					$split_amount['item']                       = $item;
					$split_amounts[]                            = $split_amount;
					$projected_totals[ spl_object_id( $item ) ] = (float) $split_amount['total'];
				}
			}

			// A real recalculation caps negative fees against the totals
			// the split lines recalculate to (see the second
			// cap_negative_fees() call in
			// WC_Abstract_Order::calculate_totals()), so the cap is
			// projected from those totals, not the stored ones.
			$effective_fee_totals = $this->get_projected_capped_fee_totals( $order, $projected_totals, $capped_fee_totals );

			/**
			 * Item being taxed.
			 *
			 * @var WC_Order_Item_Fee $item
			 */
			foreach ( $order->get_items( 'fee' ) as $item ) {
				$fee_split_amount = null;

				foreach ( $this->get_projected_item_taxes( $item, $calculate_tax_for, $order, $is_vat_exempt, $round_at_subtotal, $fee_split_amount, $projected_totals, $effective_fee_totals[ spl_object_id( $item ) ] ?? null ) as $tax_rate_id => $tax ) {
					$tax_amount = (float) $tax;

					if ( ! $round_at_subtotal ) {
						$tax_amount = (float) wc_round_tax_total( $tax_amount );
					}

					$cart_taxes[ $tax_rate_id ] = isset( $cart_taxes[ $tax_rate_id ] ) ? (float) $cart_taxes[ $tax_rate_id ] + $tax_amount : $tax_amount;
				}
			}

			foreach ( $order->get_shipping_methods() as $item ) {
				if ( false === $shipping_tax_class || ! wc_tax_enabled() || 'taxable' !== $item->get_tax_status() ) {
					continue;
				}

				$tax_rates = WC_Tax::find_shipping_rates( array_merge( $calculate_tax_for, array( 'tax_class' => $shipping_tax_class ) ) );
				$taxes     = WC_Tax::calc_tax( (float) $item->get_total(), $tax_rates, false );

				foreach ( $taxes as $tax_rate_id => $tax ) {
					$tax_amount = (float) $tax;

					if ( ! $round_at_subtotal ) {
						$tax_amount = (float) wc_round_tax_total( $tax_amount );
					}

					$shipping_taxes[ $tax_rate_id ] = isset( $shipping_taxes[ $tax_rate_id ] ) ? (float) $shipping_taxes[ $tax_rate_id ] + $tax_amount : $tax_amount;
				}
			}
		}

		return array(
			'cart_tax'          => array_sum( $cart_taxes ),
			'shipping_tax'      => array_sum( $shipping_taxes ),
			'split_amounts'     => $split_amounts,
			'capped_fee_totals' => $capped_fee_totals,
		);
	}

	/**
	 * Project the cap WC_Abstract_Order::calculate_totals() applies to
	 * negative fees, mirroring the private
	 * WC_Abstract_Order::cap_negative_fees(): fees are considered in
	 * order, and each negative fee is floored at the negative of the
	 * items total plus the fees before it and the shipping total, all
	 * rounded to the price decimals. The items total uses the split
	 * lines' projected totals, as the authoritative second cap pass
	 * runs on the recalculated totals.
	 *
	 * @param WC_Order                       $order            Order data, in its proposed (unsaved) state.
	 * @param array<int,float>               $projected_totals Projected line totals keyed by spl_object_id(), for lines the projection recalculated.
	 * @param array<int,array<string,mixed>> $capped_fee_totals Collected fees whose capped total differs from their proposed total.
	 * @return array<int,float> Every fee's effective total after the cap, keyed by spl_object_id().
	 */
	protected function get_projected_capped_fee_totals( $order, $projected_totals, &$capped_fee_totals ) {
		$price_decimals = wc_get_price_decimals();
		$cart_total     = 0.0;

		/**
		 * Item contributing to the items total.
		 *
		 * @var WC_Order_Item_Product $item
		 */
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$cart_total += $projected_totals[ spl_object_id( $item ) ] ?? (float) $item->get_total();
		}

		$cart_total = (float) NumberUtil::round( $cart_total, $price_decimals );

		$shipping_total = 0.0;

		foreach ( $order->get_shipping_methods() as $shipping ) {
			$shipping_total += (float) NumberUtil::round( (float) $shipping->get_total(), $price_decimals );
		}

		$effective_totals = array();
		$fees_total       = 0.0;

		foreach ( $order->get_fees() as $fee ) {
			$fee_total = (float) $fee->get_total();

			if ( 0 > $fee_total ) {
				$max_discount = (float) NumberUtil::round( $cart_total + $fees_total + $shipping_total, $price_decimals ) * -1;

				if ( $fee_total < $max_discount && 0 > $max_discount ) {
					$fee_total = $max_discount;
				}
			}

			if ( $fee_total !== (float) $fee->get_total() ) {
				$capped_fee_totals[] = array(
					'item'  => $fee,
					'total' => $fee_total,
				);
			}

			$effective_totals[ spl_object_id( $fee ) ] = $fee_total;
			$fees_total                               += $fee_total;
		}

		return $effective_totals;
	}

	/**
	 * Compute one line or fee item's proposed taxes purely, mirroring
	 * WC_Order_Item::calculate_taxes() (and the negative-fee apportionment
	 * in WC_Order_Item_Fee::calculate_taxes()) without setting anything
	 * on the item.
	 *
	 * @param WC_Order_Item_Product|WC_Order_Item_Fee $item Item to compute taxes for.
	 * @param array                                   $calculate_tax_for Tax location data.
	 * @param WC_Order                                $order             Order the item belongs to.
	 * @param bool                                    $is_vat_exempt   Whether the customer is VAT exempt.
	 * @param bool                                    $round_at_subtotal Whether tax is rounded at subtotal level.
	 * @param array<string,mixed>|null                $split_amounts   Set to the line's projected split amounts when the line is split from its entered price.
	 * @param array<int,float>                        $projected_totals Projected line totals keyed by spl_object_id(), for lines the projection recalculated.
	 * @param float|null                              $effective_fee_total The fee's total after the projected negative-fee cap, for fee items.
	 * @return array<int, float> Tax amounts keyed by tax rate ID.
	 */
	protected function get_projected_item_taxes( $item, $calculate_tax_for, $order, $is_vat_exempt = false, $round_at_subtotal = false, &$split_amounts = null, $projected_totals = array(), $effective_fee_total = null ) {
		if ( ! wc_tax_enabled() ) {
			return array();
		}

		// A line split from its entered tax-inclusive price is taxed from
		// that entered price by EnteredLinePrice during a real
		// recalculation, which can differ from a calculation on the
		// stored line total by minor rounding units (for example a
		// 9.99 line: split tax 11.66 on a stored net of 58.27, where
		// WC_Tax::calc_tax() on the total gives 11.65). Run the same
		// split on a clone of the item, exactly as
		// WC_Abstract_Order::calculate_taxes() does, and read the
		// clone's taxes; the clone is discarded, so nothing on the
		// order changes. Lines without a snapshot, and lines whose
		// snapshot no longer matches, fall through to the calculation
		// below, as they do in a real recalculation.
		if ( ! $round_at_subtotal && $item instanceof WC_Order_Item_Product && $item->meta_exists( EnteredLinePrice::META_KEY ) ) {
			$clone = clone $item;

			if ( wc_get_container()->get( EnteredLinePrice::class )->calculate_taxes( $clone, $calculate_tax_for, $is_vat_exempt ) ) {
				$split_taxes   = array();
				$clone_taxes   = $clone->get_taxes();
				$split_amounts = array(
					'subtotal'       => $clone->get_subtotal( 'edit' ),
					'total'          => $clone->get_total( 'edit' ),
					'subtotal_taxes' => (array) ( $clone_taxes['subtotal'] ?? array() ),
					'total_taxes'    => (array) ( $clone_taxes['total'] ?? array() ),
				);

				foreach ( (array) ( $clone_taxes['total'] ?? array() ) as $tax_rate_id => $tax ) {
					$split_taxes[ $tax_rate_id ] = (float) $tax;
				}

				return $split_taxes;
			}
		}

		// Negative fees apportion their taxes across the order's tax
		// classes, as WC_Order_Item_Fee::calculate_taxes() does, on the
		// total a real recalculation would leave after capping the fee
		// (see get_projected_capped_fee_totals()).
		if ( $item instanceof WC_Order_Item_Fee && 0 > (float) $item->get_total() ) {
			$fee_total       = null !== $effective_fee_total ? $effective_fee_total : (float) $item->get_total();
			$tax_class_costs = $this->get_projected_tax_class_costs( $order, $projected_totals );
			$total_costs     = array_sum( $tax_class_costs );
			$discount_taxes  = array();

			if ( $total_costs ) {
				foreach ( $tax_class_costs as $tax_class => $tax_class_cost ) {
					if ( 'non-taxable' === $tax_class ) {
						continue;
					}

					$proportion                     = $tax_class_cost / $total_costs;
					$calculate_tax_for['tax_class'] = $tax_class;
					$tax_rates                      = WC_Tax::find_rates( $calculate_tax_for );
					$discount_taxes                 = wc_array_merge_recursive_numeric( $discount_taxes, WC_Tax::calc_tax( $fee_total * $proportion, $tax_rates ) );
				}
			}

			return $discount_taxes;
		}

		if ( '0' === $item->get_tax_class() || 'taxable' !== $item->get_tax_status() ) {
			return array();
		}

		$calculate_tax_for['tax_class'] = $item->get_tax_class();
		$tax_rates                      = WC_Tax::find_rates( $calculate_tax_for );

		return WC_Tax::calc_tax( (float) $item->get_total(), $tax_rates, false );
	}

	/**
	 * Costs per tax class for the negative-fee apportionment, mirroring
	 * WC_Order_Item_Fee::get_tax_class_costs().
	 *
	 * @param WC_Order         $order            Order data.
	 * @param array<int,float> $projected_totals Projected line totals keyed by spl_object_id(), for lines the projection recalculated.
	 * @return array<string, float> Costs keyed by tax class.
	 */
	protected function get_projected_tax_class_costs( $order, $projected_totals = array() ) {
		$order_item_tax_classes = $order->get_items_tax_classes();
		$costs                  = array_fill_keys( $order_item_tax_classes, 0 );
		$costs['non-taxable']   = 0;

		/**
		 * Item contributing to the class costs.
		 *
		 * @var WC_Order_Item_Product|WC_Order_Item_Fee|WC_Order_Item_Shipping $item
		 */
		foreach ( $order->get_items( array( 'line_item', 'fee', 'shipping' ) ) as $item ) {
			$item_total = $projected_totals[ spl_object_id( $item ) ] ?? (float) $item->get_total();

			if ( 0 > $item_total ) {
				continue;
			}

			if ( 'taxable' !== $item->get_tax_status() ) {
				$costs['non-taxable'] += $item_total;
			} elseif ( 'inherit' === $item->get_tax_class() ) {
				$inherit_class            = reset( $order_item_tax_classes );
				$costs[ $inherit_class ] += $item_total;
			} else {
				$tax_class           = $item->get_tax_class();
				$costs[ $tax_class ] = ( $costs[ $tax_class ] ?? 0 ) + $item_total;
			}
		}

		return array_filter( $costs );
	}

	/**
	 * Validate coupons against the proposed order state.
	 *
	 * @throws WC_REST_Exception When a coupon in the request is invalid.
	 * @param WP_REST_Request<array<string, mixed>> $request Request object.
	 * @param WC_Order                              $order   Order data, in its proposed (unsaved) state.
	 * @return string[] Validated coupon codes from the request, in request order.
	 */
	protected function validate_coupons_against_proposed_state( $request, $order ) {

		// Validate input and at the same time store the processed coupon codes to apply.

		$coupon_codes = array();
		$coupons      = array();
		$discounts    = new WC_Discounts( $order );

		$current_order_coupons      = array_values( $order->get_coupons() );
		$current_order_coupon_codes = array_map(
			function ( $coupon ) {
				return wc_strtolower( $coupon->get_code() );
			},
			$current_order_coupons
		);

		foreach ( $request['coupon_lines'] as $item ) {
			if ( ! empty( $item['id'] ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- REST API JSON response, not HTML.
				throw new WC_REST_Exception( 'woocommerce_rest_coupon_item_id_readonly', __( 'Coupon item ID is readonly.', 'woocommerce' ), 400 );
			}

			$coupon_code = ArrayUtil::get_value_or_default( $item, 'code' );
			if ( StringUtil::is_null_or_whitespace( $coupon_code ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- REST API JSON response, not HTML.
				throw new WC_REST_Exception( 'woocommerce_rest_invalid_coupon', __( 'Coupon code is required.', 'woocommerce' ), 400 );
			}

			$coupon_code = wc_format_coupon_code( wc_clean( $coupon_code ) );
			$coupon      = new WC_Coupon( $coupon_code );

			if ( ! in_array( wc_strtolower( $coupon_code ), $current_order_coupon_codes, true ) ) {
				$check_result = $discounts->is_coupon_valid( $coupon );
				if ( is_wp_error( $check_result ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- REST API JSON response, not HTML.
					throw new WC_REST_Exception( 'woocommerce_rest_' . $check_result->get_error_code(), $check_result->get_error_message(), 400 );
				}
			} elseif ( $coupon->get_id() ) {
				// The coupon is already applied to the order. Its eligibility
				// must still be checked against the proposed order state: the
				// update may have removed the items, or changed the totals,
				// that made it eligible. The order's own recorded use is
				// released before the coupon is re-applied (see
				// WC_Order::remove_coupon()), so the global usage limit is
				// checked against the stored count minus that use; checking
				// the stored count itself would wrongly throw an error for
				// single-use coupons. The per-user limit is projected in the
				// mirror loop below instead. The copy is validated in memory
				// only and never saved.
				$check_coupon = new WC_Coupon( $coupon->get_id() );
				if ( $order->get_recorded_coupon_usage_counts() ) {
					$check_coupon->set_usage_count( max( 0, $check_coupon->get_usage_count() - 1 ) );
				}
				$check_coupon->set_usage_limit_per_user( 0 );

				$check_result = $discounts->is_coupon_valid( $check_coupon );
				if ( is_wp_error( $check_result ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- REST API JSON response, not HTML.
					throw new WC_REST_Exception( 'woocommerce_rest_' . $check_result->get_error_code(), $check_result->get_error_message(), 400 );
				}
			}

			$coupon_codes[] = $coupon_code;
			$coupons[]      = $coupon;
		}

		// Mirror, in request order, the remaining checks that run when a coupon
		// is applied, so that a request failing one of them is rejected here
		// instead of after earlier coupons (and order changes) have been saved.
		$seen_codes = array();

		foreach ( $coupons as $index => $coupon ) {
			$coupon_code = $coupon_codes[ $index ];

			// WC_Order::apply_coupon() rejects a code that loads a different coupon.
			if ( ! wc_is_same_coupon( $coupon->get_code(), $coupon_code ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- REST API JSON response, not HTML.
				throw new WC_REST_Exception( 'woocommerce_rest_invalid_coupon', __( 'Invalid coupon code', 'woocommerce' ), 400 );
			}

			// WC_Order::apply_coupon() also rejects a coupon that is already
			// applied. calculate_coupons() removes the order's coupon lines
			// before applying, so within one request this can only be a code
			// the request itself lists more than once.
			if ( isset( $seen_codes[ wc_strtolower( $coupon_code ) ] ) ) {
				throw new WC_REST_Exception(
					'woocommerce_rest_invalid_coupon',
					sprintf(
						/* translators: %s: coupon code */
						esc_html__( 'Coupon code "%s" already applied!', 'woocommerce' ),
						esc_html( $coupon->get_code() )
					),
					400
				);
			}

			$seen_codes[ wc_strtolower( $coupon_code ) ] = true;

			// Usage limit per user. WC_Discounts::is_coupon_valid() checks it
			// for registered customers, but not the guest check that
			// WC_Order::apply_coupon() performs against the billing email;
			// and for a coupon already applied to this order, the counted
			// usage includes the order's own recorded use, which is released
			// before the coupon is re-applied. Project that release here:
			// when the coupon is already applied and its use was recorded
			// under the identity being checked, subtract it from the counted
			// usage. The recorded identity is read from the order; a coupon
			// whose use was recorded always has one stored (both recording
			// paths save it), so a coupon without one contributes no use.
			$coupon_is_applied = in_array( wc_strtolower( $coupon->get_code() ), $current_order_coupon_codes, true );
			$data_store        = $coupon->get_data_store();

			if ( $data_store && 0 < $coupon->get_usage_limit_per_user() ) {
				$customer_id = $order->get_customer_id();

				if ( 0 < $customer_id ) {
					/**
					 * This filter is documented in includes/class-wc-discounts.php
					 *
					 * @since 11.5.0
					 */
					$validate_user_limit = apply_filters( 'woocommerce_coupon_validate_user_usage_limit', true, $customer_id, $coupon, $discounts );

					// Registered customers: only coupons already applied need
					// the projection; new coupons were checked above by
					// WC_Discounts::is_coupon_valid().
					if ( $coupon_is_applied && $validate_user_limit && is_callable( array( $data_store, 'get_usage_by_user_id' ) ) && is_callable( array( $data_store, 'get_tentative_usages_for_user' ) ) ) {
						$usage_count = $data_store->get_usage_by_user_id( $coupon, $customer_id ) - self::projected_own_use( $order, $coupon, (string) $customer_id );

						if ( $usage_count >= $coupon->get_usage_limit_per_user() ) {
							$error_code = $data_store->get_tentative_usages_for_user( $coupon->get_id(), array( $customer_id ) ) > 0 ? WC_Coupon::E_WC_COUPON_USAGE_LIMIT_COUPON_STUCK : WC_Coupon::E_WC_COUPON_USAGE_LIMIT_REACHED;
							// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- REST API JSON response, not HTML.
							throw new WC_REST_Exception( 'woocommerce_rest_invalid_coupon', $coupon->get_coupon_error( $error_code ), 400 );
						}
					}
				} elseif ( is_callable( array( $data_store, 'get_usage_by_email' ) ) ) {
					$usage_count = $data_store->get_usage_by_email( $coupon, $order->get_billing_email() );

					if ( $coupon_is_applied ) {
						$usage_count -= self::projected_own_use( $order, $coupon, $order->get_billing_email() );
					}

					if ( $usage_count >= $coupon->get_usage_limit_per_user() ) {
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- REST API JSON response, not HTML.
						throw new WC_REST_Exception( 'woocommerce_rest_invalid_coupon', $coupon->get_coupon_error( 106 ), 400 );
					}
				}
			}
		}

		return $coupon_codes;
	}

	/**
	 * Whether the order's own recorded use of a coupon was recorded under a
	 * given identity (a customer ID or a billing email), and is therefore
	 * the use the update releases before re-applying the coupon.
	 *
	 * @param WC_Order  $order    Order data.
	 * @param WC_Coupon $coupon   Coupon data.
	 * @param string    $identity Customer ID or billing email being checked.
	 * @return int 1 when the order's recorded use counts under the identity, else 0.
	 */
	protected static function projected_own_use( $order, $coupon, $identity ) {
		if ( ! $order->get_recorded_coupon_usage_counts() ) {
			return 0;
		}

		$identities = $order->get_meta( '_coupon_usage_identities' );

		if ( is_array( $identities ) && array_key_exists( $coupon->get_id(), $identities ) ) {
			return (string) $identities[ $coupon->get_id() ] === $identity ? 1 : 0;
		}

		return 0;
	}

	/**
	 * Calculate coupons.
	 *
	 * @throws WC_REST_Exception When fails to set any item.
	 * @param WP_REST_Request $request Request object.
	 * @param WC_Order        $order   Order data.
	 * @return bool
	 */
	protected function calculate_coupons( $request, $order ) {
		if ( ! isset( $request['coupon_lines'] ) ) {
			return false;
		}

		// Reuse the codes save_object() already validated for this request
		// when available, so each coupon is validated once per request.
		// WC_Order::apply_coupon() below remains the authoritative check.
		$coupon_codes = null !== $this->prepared_coupon_codes
			? $this->prepared_coupon_codes
			: $this->validate_coupons( $request, $order );

		// Remove all coupons first to ensure calculation is correct.
		foreach ( $order->get_items( 'coupon' ) as $existing_coupon ) {
			$order->remove_coupon( $existing_coupon->get_code() );
		}

		// Apply the coupons.
		foreach ( $coupon_codes as $new_coupon ) {
			$results = $order->apply_coupon( $new_coupon );

			if ( is_wp_error( $results ) ) {
				throw new WC_REST_Exception( 'woocommerce_rest_' . $results->get_error_code(), $results->get_error_message(), 400 );
			}
		}

		return true;
	}

	/**
	 * Prepare a single order for create or update.
	 *
	 * @throws WC_REST_Exception When fails to set any item.
	 * @param  WP_REST_Request $request Request object.
	 * @param  bool            $creating If is creating a new object.
	 * @return WP_Error|WC_Data
	 */
	protected function prepare_object_for_database( $request, $creating = false ) {
		$id        = isset( $request['id'] ) ? absint( $request['id'] ) : 0;
		$order     = new WC_Order( $id );
		$schema    = $this->get_item_schema();
		$data_keys = array_keys( array_filter( $schema['properties'], array( $this, 'filter_writable_props' ) ) );

		$this->check_new_line_item_products( $request['line_items'] );

		$item_types = array( 'shipping_lines', 'line_items', 'fee_lines' );

		// Handle all writable props.
		foreach ( array_diff( $data_keys, $item_types ) as $key ) {
			$value = $request[ $key ];

			if ( ! is_null( $value ) ) {
				switch ( $key ) {
					case 'created_via':
						// Created via is only writable on order creation.
						if ( ! $creating ) {
							unset( $request[ $key ] );
						}
						break;
					case 'coupon_lines':
					case 'status':
						// Change should be done later so transitions have new data.
						break;
					case 'billing':
					case 'shipping':
						$this->update_address( $order, $value, $key );
						break;
					case 'meta_data':
						MetaDataUtil::update( $value, $order );
						break;
					default:
						if ( is_callable( array( $order, "set_{$key}" ) ) ) {
							$order->{"set_{$key}"}( $value );
						}
						break;
				}
			}
		}

		// Set items once the address is known, shipping lines first, so new line items are priced at the order's tax location (the base address for local pickup).
		foreach ( array_intersect( $item_types, $data_keys ) as $key ) {
			if ( ! is_array( $request[ $key ] ) ) {
				continue;
			}

			foreach ( $request[ $key ] as $item ) {
				if ( is_array( $item ) ) {
					if ( $this->item_is_null( $item ) || ( isset( $item['quantity'] ) && 0 === $item['quantity'] ) ) {
						$this->remove_item( $order, $key, $item['id'] );
					} else {
						$this->set_item( $order, $key, $item );
					}
				}
			}
		}

		/**
		 * Filters an object before it is inserted via the REST API.
		 *
		 * The dynamic portion of the hook name, `$this->post_type`,
		 * refers to the object type slug.
		 *
		 * @since 7.4.0
		 *
		 * @param WC_Data         $order    Object object.
		 * @param WP_REST_Request $request  Request object.
		 * @param bool            $creating If is creating a new object.
		 */
		return apply_filters( "woocommerce_rest_pre_insert_{$this->post_type}_object", $order, $request, $creating );
	}

	/**
	 * Create or update a line item, overridden to add COGS data as needed.
	 *
	 * @param array  $posted Line item data.
	 * @param string $action 'create' to add line item or 'update' to update it.
	 * @param object $item Passed when updating an item. Null during creation.
	 * @return WC_Order_Item_Product
	 * @throws WC_REST_Exception Invalid data, server error.
	 */
	protected function prepare_line_items( $posted, $action = 'create', $item = null ) {
		$prepared = parent::prepare_line_items( $posted, $action, $item );

		if ( ! $prepared->has_cogs() || ! $this->cogs_is_enabled() ) {
			return $prepared;
		}

		$cogs_value = $posted['cost_of_goods_sold']['value'] ?? null;
		if ( ! is_null( $cogs_value ) ) {
			$prepared->set_cogs_value( (float) $cogs_value );
		}

		return $prepared;
	}

	/**
	 * Wrapper method to remove order items.
	 * When updating, the item ID provided is checked to ensure it is associated
	 * with the order.
	 *
	 * @param WC_Order $order     The order to remove the item from.
	 * @param string   $item_type The item type (from the request, not from the item, e.g. 'line_items' rather than 'line_item').
	 * @param int      $item_id   The ID of the item to remove.
	 *
	 * @return void
	 * @throws WC_REST_Exception If item ID is not associated with order.
	 */
	protected function remove_item( WC_Order $order, string $item_type, int $item_id ): void {
		$item = $order->get_item( $item_id );

		if ( ! $item ) {
			throw new WC_REST_Exception(
				'woocommerce_rest_invalid_item_id',
				esc_html__( 'Order item ID provided is not associated with order.', 'woocommerce' ),
				400
			);
		}

		if ( 'line_items' === $item_type ) {
			if ( $this->defer_item_persistence ) {
				// Restoring the item's stock is deferred until the request
				// has been validated; see apply_deferred_stock_adjustments().
				$this->deferred_stock_adjustments[] = array(
					'item'     => $item,
					'quantity' => 0,
					'note'     => false,
				);
			} else {
				require_once WC_ABSPATH . 'includes/admin/wc-admin-functions.php';
				wc_maybe_adjust_line_item_product_stock( $item, 0 );
			}
		}

		/**
		 * Allow extensions be notified before the item is removed.
		 *
		 * @param WC_Order_Item $item The item object.
		 *
		 * @since 9.3.0.
		 */
		do_action( 'woocommerce_rest_remove_order_item', $item );

		$order->remove_item( $item_id );
	}

	/**
	 * Save an object data.
	 *
	 * @since  3.0.0
	 * @throws WC_REST_Exception But all errors are validated before returning any data.
	 * @param  WP_REST_Request $request  Full details about the request.
	 * @param  bool            $creating If is creating a new object.
	 * @return WC_Data|WP_Error
	 */
	protected function save_object( $request, $creating = false ) {
		$object = null;

		// Request-local state: never let one request (or one batch
		// sub-request) inherit another request's validation or deferrals.
		// The same controller instance can also be re-entered by a nested
		// REST dispatch while an outer request is still being processed
		// (for example when an extension hook performs its own update), so
		// any state belonging to an outer call is saved here and restored
		// when this call completes, whether it returns or throws.
		$previous_prepared_coupon_codes      = $this->prepared_coupon_codes;
		$previous_deferred_stock_adjustments = $this->deferred_stock_adjustments;
		$this->prepared_coupon_codes         = null;
		$this->deferred_stock_adjustments    = array();

		try {
			$object = $this->prepare_object_for_database( $request, $creating );

			if ( is_wp_error( $object ) ) {
				return $object;
			}

			// Make sure gateways are loaded so hooks from gateways fire on save/create.
			WC()->payment_gateways();

			if ( ! is_null( $request['customer_id'] ) && 0 !== $request['customer_id'] ) {
				// The customer must exist, and in a multisite context must be visible to the current user.
				if ( is_wp_error( Users::get_user_in_current_site( $request['customer_id'] ) ) ) {
					throw new WC_REST_Exception( 'woocommerce_rest_invalid_customer_id', __( 'Customer ID is invalid.', 'woocommerce' ), 400 );
				}

				// Make sure customer is part of blog.
				if ( is_multisite() && ! is_user_member_of_blog( $request['customer_id'] ) ) {
					add_user_to_blog( get_current_blog_id(), $request['customer_id'], 'customer' );
				}
			}

			if ( $creating ) {
				$object->set_created_via( ! empty( $request['created_via'] ) ? sanitize_text_field( wp_unslash( $request['created_via'] ) ) : 'rest-api' );
				$object->set_prices_include_tax( wc_prices_include_tax() );
				$object->save();
				$object->calculate_totals();
			} else {
				// Validate coupons against the proposed order before anything
				// is saved, so a request with an invalid coupon is rejected
				// without persisting the other changes it carries.
				if ( $object instanceof WC_Order ) {
					$this->prepared_coupon_codes = $this->validate_coupons( $request, $object );
				}

				// Validation passed: apply the stock adjustments deferred
				// during preparation, before totals are calculated and saved.
				if ( $object instanceof WC_Order ) {
					$this->apply_deferred_stock_adjustments( $object );
				}

				// If items have changed, recalculate order totals.
				if ( isset( $request['billing'] ) || isset( $request['shipping'] ) || isset( $request['line_items'] ) || isset( $request['shipping_lines'] ) || isset( $request['fee_lines'] ) || isset( $request['coupon_lines'] ) ) {
					$object->calculate_totals( true );
				}
			}

			// Set coupons.
			$this->calculate_coupons( $request, $object );

			// Set status.
			if ( ! empty( $request['status'] ) ) {
				$manual_update = isset( $request['manual_update'] ) ? $request['manual_update'] : false;
				$object->set_status( $request['status'], '', $manual_update );
			}

			$object->save();

			// Actions for after the order is saved.
			if ( true === $request['set_paid'] ) {
				if ( $creating || $object->needs_payment() ) {
					$object->payment_complete( $request['transaction_id'] );
				}
			}

			return $this->get_object( $object->get_id() );
		} catch ( WC_Data_Exception $e ) {
			$data = $e->getErrorData();

			if ( $creating && $object && $object->get_id() ) {
				try {
					$object->set_status( 'checkout-draft' );
					$object->save();
					// phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
				} catch ( Exception $_ ) {
					// We don't want a failure in changing the order status
					// to throw on itself, but we don't have anything meaningful
					// to do with this failure either.
				}

				$data['new_draft_order_id'] = $object->get_id();
			}

			return new WP_Error( $e->getErrorCode(), $e->getMessage(), $data );
		} finally {
			// Restore any outer call's state saved on entry (see above).
			$this->prepared_coupon_codes      = $previous_prepared_coupon_codes;
			$this->deferred_stock_adjustments = $previous_deferred_stock_adjustments;
		}
	}

	/**
	 * Prepare objects query.
	 *
	 * @since  3.0.0
	 * @param  WP_REST_Request $request Full details about the request.
	 * @return array
	 */
	protected function prepare_objects_query( $request ) {
		// This is needed to get around an array to string notice in WC_REST_Orders_V2_Controller::prepare_objects_query.
		$statuses = $request['status'];
		unset( $request['status'] );

		$args = parent::prepare_objects_query( $request );

		$args['post_status'] = array();
		foreach ( $statuses as $status ) {
			if ( in_array( $status, $this->get_order_statuses(), true ) ) {
				$args['post_status'][] = 'wc-' . $status;
			} elseif ( 'any' === $status ) {
				// Set status to "any" and short-circuit out.
				$args['post_status'] = 'any';
				break;
			} else {
				$args['post_status'][] = $status;
			}
		}

		// If created_via filter is provided, add it to query args.
		if ( ! empty( $request['created_via'] ) ) {
			if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
				$args['created_via'] = $request['created_via'];
			} else {
				$args['meta_query'][] = array(
					'key'     => '_created_via',
					'value'   => $request['created_via'],
					'compare' => 'IN',
				);
			}
		}

		// Put the statuses back for further processing (next/prev links, etc).
		$request['status'] = $statuses;

		return $args;
	}

	/**
	 * Get the Order's schema, conforming to JSON Schema.
	 *
	 * @return array
	 */
	public function get_item_schema() {
		$schema = parent::get_item_schema();

		$schema['properties']['created_via']['readonly'] = false;

		$schema['properties']['coupon_lines']['items']['properties']['discount']['readonly'] = true;

		$schema['properties']['manual_update'] = array(
			'default'     => false,
			'description' => __( 'Set the action as manual so that the order note registers as "added by user".', 'woocommerce' ),
			'type'        => 'boolean',
			'context'     => array( 'edit' ),
		);

		if ( $this->cogs_is_enabled() ) {
			$schema = $this->add_cogs_related_schema( $schema );
		}

		$schema = $this->add_additional_checkout_fields_schema( $schema );

		return $schema;
	}

	/**
	 * Add the additional checkout fields to the schema.
	 *
	 * @since 11.5.0
	 *
	 * @param array $schema The original schema.
	 * @return array The updated schema.
	 */
	private function add_additional_checkout_fields_schema( array $schema ): array {
		$field_schema = array(
			'type'       => 'object',
			'properties' => array(
				'id'        => array(
					'description' => __( 'Field ID.', 'woocommerce' ),
					'type'        => 'string',
					'context'     => array( 'view', 'edit' ),
					'readonly'    => true,
				),
				'label'     => array(
					'description' => __( 'Field label.', 'woocommerce' ),
					'type'        => 'string',
					'context'     => array( 'view', 'edit' ),
					'readonly'    => true,
				),
				'type'      => array(
					'description' => __( 'Field type, such as text, select or checkbox. New types may be added.', 'woocommerce' ),
					'type'        => 'string',
					'context'     => array( 'view', 'edit' ),
					'readonly'    => true,
				),
				'value'     => array(
					'description' => __( 'Field value formatted for display.', 'woocommerce' ),
					'type'        => 'string',
					'context'     => array( 'view', 'edit' ),
					'readonly'    => true,
				),
				'raw_value' => array(
					'description' => __( 'Field value as stored. Usually a string, or a boolean for checkboxes.', 'woocommerce' ),
					'type'        => array( 'string', 'boolean' ),
					'context'     => array( 'view', 'edit' ),
					'readonly'    => true,
				),
			),
		);

		$groups = array(
			'billing'  => __( 'Additional billing address fields.', 'woocommerce' ),
			'shipping' => __( 'Additional shipping address fields.', 'woocommerce' ),
			'contact'  => __( 'Additional contact fields.', 'woocommerce' ),
			'order'    => __( 'Additional order fields.', 'woocommerce' ),
		);

		$properties = array();
		foreach ( $groups as $group => $description ) {
			$properties[ $group ] = array(
				'description' => $description,
				'type'        => 'array',
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
				'items'       => $field_schema,
			);
		}

		$schema['properties']['additional_checkout_fields'] = array(
			'description' => __( 'Additional checkout fields saved on the order, grouped by location.', 'woocommerce' ),
			'type'        => 'object',
			'context'     => array( 'view', 'edit' ),
			'readonly'    => true,
			'properties'  => $properties,
		);

		return $schema;
	}

	/**
	 * Add the Cost of Goods Sold related fields to the schema.
	 *
	 * @param array $schema The original schema.
	 * @return array The updated schema.
	 */
	private function add_cogs_related_schema( array $schema ): array {
		$schema['properties']['cost_of_goods_sold'] = array(
			'description' => __( 'Cost of Goods Sold data.', 'woocommerce' ),
			'type'        => 'object',
			'context'     => array( 'view', 'edit' ),
			'properties'  => array(
				'total_value' => array(
					'description' => __( 'Total value of the Cost of Goods Sold for the order.', 'woocommerce' ),
					'type'        => 'number',
					'readonly'    => true,
					'context'     => array( 'view', 'edit' ),
				),
			),
		);

		$schema['properties']['line_items']['items']['properties']['cost_of_goods_sold'] = array(
			'description' => __( 'Cost of Goods Sold data. Only present for product line items.', 'woocommerce' ),
			'type'        => 'object',
			'context'     => array( 'view', 'edit' ),
			'properties'  => array(
				'total_value' => array(
					'description' => __( 'Value of the Cost of Goods Sold for the order item.', 'woocommerce' ),
					'type'        => 'number',
					'readonly'    => true,
					'context'     => array( 'view', 'edit' ),
				),
			),
		);

		return $schema;
	}

	/**
	 * Get the query params for collections.
	 *
	 * @return array
	 */
	public function get_collection_params() {
		$params = parent::get_collection_params();

		$params['status'] = array(
			'default'           => 'any',
			'description'       => __( 'Limit result set to orders which have specific statuses.', 'woocommerce' ),
			'type'              => 'array',
			'items'             => array(
				'type' => 'string',
				'enum' => array_merge( array( 'any', OrderStatus::TRASH ), $this->get_order_statuses() ),
			),
			'validate_callback' => 'rest_validate_request_arg',
		);

		$params['created_via'] = array(
			'description'       => __( 'Limit result set to orders created via specific sources (e.g. checkout, admin).', 'woocommerce' ),
			'type'              => 'array',
			'items'             => array(
				'type' => 'string',
			),
			'validate_callback' => 'rest_validate_request_arg',
			'sanitize_callback' => 'wp_parse_list',
		);

		return $params;
	}

	/**
	 * Core method to prepare a single order object for response
	 * (doesn't fire hooks, execute rest_ensure_response, or add links).
	 *
	 * @param  WC_Data         $order  Object data.
	 * @param  WP_REST_Request $request Request object.
	 * @return array Prepared response data.
	 * @since  9.5.0
	 */
	protected function prepare_object_for_response_core( $order, $request ): array {
		$cogs_is_enabled = $this->cogs_is_enabled();

		$data = parent::prepare_object_for_response_core( $order, $request );

		if ( isset( $data['line_items'] ) ) {
			foreach ( $data['line_items'] as &$line_item_data ) {
				if ( isset( $line_item_data['cogs_value'] ) ) {
					if ( $cogs_is_enabled ) {
						$line_item_data['cost_of_goods_sold']['value'] = $line_item_data['cogs_value'];
					}
					unset( $line_item_data['cogs_value'] );
				}
			}
		}

		if ( $cogs_is_enabled ) {
			$data['cost_of_goods_sold']['total_value'] = $order->get_cogs_total_value();
		}

		if ( $order instanceof WC_Order && rest_is_field_included( 'additional_checkout_fields', $this->get_fields_for_response( $request ) ) ) {
			$data['additional_checkout_fields'] = $this->get_additional_checkout_fields_for_response( $order );
		}

		return $data;
	}

	/**
	 * Get the additional checkout fields saved on an order, with labels and display values.
	 *
	 * Only fields that are registered and have a saved value are listed, same as in the order admin screen.
	 *
	 * @since 11.5.0
	 *
	 * @param WC_Order $order The order.
	 * @return array<string, list<array{id: string, label: string, type: string, value: string, raw_value: string|bool}>>
	 */
	private function get_additional_checkout_fields_for_response( WC_Order $order ): array {
		/**
		 * Service class managing checkout fields and its related extensibility points.
		 *
		 * @var CheckoutFields $checkout_fields
		 */
		$checkout_fields = Package::container()->get( CheckoutFields::class );

		$groups = array(
			'billing'  => array( 'address', 'billing' ),
			'shipping' => array( 'address', 'shipping' ),
			'contact'  => array( 'contact', 'other' ),
			'order'    => array( 'order', 'other' ),
		);

		$response = array();
		foreach ( $groups as $response_group => list( $location, $group ) ) {
			$fields = $checkout_fields->get_order_additional_fields_with_values( $order, $location, $group, 'edit' );
			$items  = array();
			foreach ( $fields as $key => $field ) {
				// Field types only format scalar values, so skip anything else stored in the meta.
				if ( ! is_scalar( $field['value'] ) ) {
					continue;
				}

				$display_value = $checkout_fields->format_additional_field_value( $field['value'], $field );
				// Checkout saves text with HTML entities (& as &amp;), so decode it for apps that show plain text.
				$display_value = is_scalar( $display_value ) ? html_entity_decode( (string) $display_value, ENT_QUOTES, 'UTF-8' ) : '';

				$items[] = array(
					'id'        => (string) $key,
					'label'     => (string) ( $field['label'] ?? '' ),
					'type'      => (string) ( $field['type'] ?? '' ),
					'value'     => $display_value,
					'raw_value' => $this->get_saved_additional_field_value( $order, $group, (string) $key, $field ),
				);
			}
			$response[ $response_group ] = $items;
		}

		return $response;
	}

	/**
	 * Get the value saved on the order for an additional checkout field, ignoring the order meta get filter.
	 *
	 * Checkbox values are returned as booleans. A missing or non-scalar saved value is returned as an empty string.
	 *
	 * @since 11.5.0
	 *
	 * @param WC_Order $order The order.
	 * @param string   $group The field group (billing|shipping|other).
	 * @param string   $key   The field ID.
	 * @param array    $field The field definition.
	 * @return string|bool
	 */
	private function get_saved_additional_field_value( WC_Order $order, string $group, string $key, array $field ) {
		$value = $order->get_meta( CheckoutFields::get_group_key( $group ) . $key, true, 'edit' );

		if ( ! is_scalar( $value ) || '' === $value ) {
			return '';
		}

		// Same conversion as CheckboxFieldType::from_storage(), which CheckoutFields doesn't expose.
		if ( 'checkbox' === ( $field['type'] ?? '' ) ) {
			return '1' === $value;
		}

		return (string) $value;
	}
}
