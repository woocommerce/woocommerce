<?php
/**
 * Order Line Item (fee)
 *
 * Fee is an amount of money charged for a particular piece of work
 * or for a particular right or service, and not supposed to be negative.
 *
 * @package WooCommerce\Classes
 * @version 3.0.0
 * @since   3.0.0
 */

use Automattic\WooCommerce\Enums\ProductTaxStatus;
use Automattic\WooCommerce\Utilities\ArrayUtil;
use Automattic\WooCommerce\Utilities\MetaDataUtil;
use Automattic\WooCommerce\Utilities\NumberUtil;

defined( 'ABSPATH' ) || exit;

/**
 * Order item fee.
 */
class WC_Order_Item_Fee extends WC_Order_Item {
	/**
	 * Legacy fee data.
	 *
	 * @deprecated 4.4.0 For legacy actions.
	 * @var object
	 */
	public $legacy_fee = '';

	/**
	 * Legacy fee key.
	 *
	 * @deprecated 4.4.0 For legacy actions.
	 * @var string
	 */
	public $legacy_fee_key = '';

	/**
	 * Tax location of the negative fee calculation in progress, used to find the rates that apply to shipping.
	 *
	 * @var array|null
	 */
	private $tax_location = null;

	/**
	 * Order Data array. This is the core order data exposed in APIs since 3.0.0.
	 *
	 * @since 3.0.0
	 * @var array
	 */
	protected $extra_data = array(
		'tax_class'  => '',
		'tax_status' => ProductTaxStatus::TAXABLE,
		'amount'     => '',
		'total'      => '',
		'total_tax'  => '',
		'taxes'      => array(
			'total' => array(),
		),
	);

	/**
	 * Get item costs grouped by tax class.
	 *
	 * @since  3.2.0
	 * @param  WC_Order $order Order object.
	 * @return array
	 */
	protected function get_tax_class_costs( $order ) {
		$order_item_tax_classes = $order->get_items_tax_classes();
		$costs                  = array_fill_keys( $order_item_tax_classes, 0 );
		$costs['non-taxable']   = 0;
		$shipping_class         = null;

		foreach ( $order->get_items( array( 'line_item', 'fee', 'shipping' ) ) as $item ) {
			if ( 0 > $item->get_total() ) {
				continue;
			}
			if ( ProductTaxStatus::TAXABLE !== $item->get_tax_status() ) {
				$costs['non-taxable'] += $item->get_total();
			} elseif ( 'shipping' === $item->get_type() ) {
				// Every shipping line uses the shipping tax class setting, so the class only needs resolving once.
				$shipping_class           = $shipping_class ?? $this->get_shipping_tax_class( $order, $order_item_tax_classes, $item->get_tax_class() );
				$costs[ $shipping_class ] = ( $costs[ $shipping_class ] ?? 0 ) + $item->get_total();
			} else {
				// Fee lines can use a tax class that no product line uses.
				$tax_class           = $item->get_tax_class();
				$costs[ $tax_class ] = ( $costs[ $tax_class ] ?? 0 ) + $item->get_total();
			}
		}

		return array_filter( $costs );
	}

	/**
	 * Get the tax class a shipping line counts as when splitting a negative fee.
	 *
	 * Resolves inherit shipping like WC_Abstract_Order::calculate_taxes() (standard first, then the order in the tax settings),
	 * and counts shipping as non-taxable when no shipping tax rate applies to its class, so the fee only takes tax off shipping
	 * that is taxed.
	 *
	 * @param WC_Order $order                  Order object.
	 * @param string[] $order_item_tax_classes Tax classes of the order's taxable product lines.
	 * @param string   $shipping_tax_class     The shipping line's tax class: a class slug, '' for standard, or 'inherit'.
	 * @return string
	 */
	private function get_shipping_tax_class( $order, $order_item_tax_classes, $shipping_tax_class ) {
		$tax_class = (string) $shipping_tax_class;

		if ( 'inherit' === $tax_class ) {
			$found_classes = array_intersect( array_merge( array( '' ), WC_Tax::get_tax_class_slugs() ), $order_item_tax_classes );

			if ( $found_classes ) {
				$tax_class = current( $found_classes );
			} elseif ( count( $order->get_items() ) ) {
				return 'non-taxable';
			} else {
				$tax_class = '';
			}
		}

		if ( is_array( $this->tax_location ) && ! WC_Tax::find_shipping_rates( array_merge( $this->tax_location, array( 'tax_class' => $tax_class ) ) ) ) {
			return 'non-taxable';
		}

		return $tax_class;
	}

	/**
	 * Calculate item taxes.
	 *
	 * @since  3.2.0
	 * @param  array $calculate_tax_for Location data to get taxes for. Required.
	 * @return bool  True if taxes were calculated.
	 */
	public function calculate_taxes( $calculate_tax_for = array() ) {
		if ( ! isset( $calculate_tax_for['country'], $calculate_tax_for['state'], $calculate_tax_for['postcode'], $calculate_tax_for['city'] ) ) {
			return false;
		}

		// Fee totals may be stored as a blank string (e.g. a fee saved with its value cleared). Coerce to a
		// float so a non-numeric total is treated as 0, avoiding a TypeError during tax calculation.
		$total = (float) $this->get_total();

		// Use regular calculation unless the fee is negative.
		if ( 0 <= $total ) {
			return parent::calculate_taxes( $calculate_tax_for );
		}

		if ( wc_tax_enabled() && $this->get_order() ) {
			// Apportion taxes to order items, shipping, and fees.
			$order              = $this->get_order();
			$this->tax_location = $calculate_tax_for;
			$tax_class_costs    = $this->get_tax_class_costs( $order );
			$this->tax_location = null;
			$total_costs        = NumberUtil::array_sum( $tax_class_costs );
			$discount_taxes     = array();
			if ( $total_costs ) {
				foreach ( $tax_class_costs as $tax_class => $tax_class_cost ) {
					if ( 'non-taxable' === $tax_class ) {
						continue;
					}
					$proportion                     = $tax_class_cost / $total_costs;
					$cart_discount_proportion       = $total * $proportion;
					$calculate_tax_for['tax_class'] = $tax_class;
					$tax_rates                      = WC_Tax::find_rates( $calculate_tax_for );
					$discount_taxes                 = wc_array_merge_recursive_numeric( $discount_taxes, WC_Tax::calc_tax( $cart_discount_proportion, $tax_rates ) );
				}
			}
			$this->set_taxes( array( 'total' => $discount_taxes ) );
		} else {
			$this->set_taxes( false );
		}

		do_action( 'woocommerce_order_item_fee_after_calculate_taxes', $this, $calculate_tax_for );

		return true;
	}

	/*
	|--------------------------------------------------------------------------
	| Setters
	|--------------------------------------------------------------------------
	*/

	/**
	 * Set fee amount.
	 *
	 * @param string $value Amount.
	 */
	public function set_amount( $value ) {
		$this->set_prop( 'amount', wc_format_decimal( $value ) );
	}

	/**
	 * Set tax class.
	 *
	 * @param string $value Tax class.
	 */
	public function set_tax_class( $value ) {
		if ( $value && ! in_array( $value, WC_Tax::get_tax_class_slugs(), true ) ) {
			$this->error( 'order_item_fee_invalid_tax_class', __( 'Invalid tax class', 'woocommerce' ) );
		}
		$this->set_prop( 'tax_class', $value );
	}

	/**
	 * Set tax_status.
	 *
	 * @param string $value Tax status.
	 */
	public function set_tax_status( $value ) {
		if ( in_array( $value, array( ProductTaxStatus::TAXABLE, ProductTaxStatus::NONE ), true ) ) {
			$this->set_prop( 'tax_status', $value );
		} else {
			$this->set_prop( 'tax_status', ProductTaxStatus::TAXABLE );
		}
	}

	/**
	 * Set total.
	 *
	 * @param string $amount Fee amount (do not enter negative amounts).
	 */
	public function set_total( $amount ) {
		$this->set_prop( 'total', wc_format_decimal( $amount ) );
	}

	/**
	 * Set total tax.
	 *
	 * @param string $amount Amount.
	 */
	public function set_total_tax( $amount ) {
		$this->set_prop( 'total_tax', wc_format_decimal( $amount ) );
	}

	/**
	 * Set taxes.
	 *
	 * This is an array of tax ID keys with total amount values.
	 *
	 * @since 10.5.0 Handles legacy scalar tax values by converting to arrays.
	 *
	 * @param array $raw_tax_data Raw tax data.
	 */
	public function set_taxes( $raw_tax_data ) {
		$raw_tax_data = MetaDataUtil::maybe_unserialize_no_classes( $raw_tax_data );
		$tax_data     = array(
			'total' => array(),
		);
		if ( is_array( $raw_tax_data ) && ! empty( $raw_tax_data['total'] ) ) {
			$total = $raw_tax_data['total'];

			if ( is_scalar( $total ) || ArrayUtil::is_flat_scalar_array( $total ) ) {
				// Handle legacy data where total might be a float/string instead of an array.
				if ( ! is_array( $total ) ) {
					$order = $this->get_order();
					$total = $this->convert_legacy_tax_value_to_array( $total, $order );

					// Log legacy data format for debugging purposes.
					wc_get_logger()->warning(
						sprintf(
							/* translators: %d: order item ID */
							__( 'Order item #%d contains legacy tax data format. Tax rate ID information is unavailable.', 'woocommerce' ),
							$this->get_id()
						),
						array(
							'source'        => 'woocommerce-order-item-fee',
							'order_item_id' => $this->get_id(),
							'order_id'      => $order ? $order->get_id() : 0,
						)
					);
				}

				$tax_data['total'] = array_map( 'wc_format_decimal', $total );
			}
		}
		$this->set_prop( 'taxes', $tax_data );

		if ( 'yes' === get_option( 'woocommerce_tax_round_at_subtotal' ) ) {
			$this->set_total_tax( NumberUtil::array_sum( $tax_data['total'] ) );
		} else {
			$this->set_total_tax( NumberUtil::array_sum( array_map( 'wc_round_tax_total', $tax_data['total'] ) ) );
		}
	}

	/*
	|--------------------------------------------------------------------------
	| Getters
	|--------------------------------------------------------------------------
	*/

	/**
	 * Get fee amount.
	 *
	 * @param  string $context What the value is for. Valid values are 'view' and 'edit'.
	 * @return string
	 */
	public function get_amount( $context = 'view' ) {
		return $this->get_prop( 'amount', $context );
	}

	/**
	 * Get order item name.
	 *
	 * @param  string $context What the value is for. Valid values are 'view' and 'edit'.
	 * @return string
	 */
	public function get_name( $context = 'view' ) {
		$name = $this->get_prop( 'name', $context );
		if ( 'view' === $context ) {
			return $name ? $name : __( 'Fee', 'woocommerce' );
		} else {
			return $name;
		}
	}

	/**
	 * Get order item type.
	 *
	 * @return string
	 */
	public function get_type() {
		return 'fee';
	}

	/**
	 * Get tax class.
	 *
	 * @param  string $context What the value is for. Valid values are 'view' and 'edit'.
	 * @return string
	 */
	public function get_tax_class( $context = 'view' ) {
		return $this->get_prop( 'tax_class', $context );
	}

	/**
	 * Get tax status.
	 *
	 * @param  string $context What the value is for. Valid values are 'view' and 'edit'.
	 * @return string
	 */
	public function get_tax_status( $context = 'view' ) {
		return $this->get_prop( 'tax_status', $context );
	}

	/**
	 * Get total fee.
	 *
	 * @param  string $context What the value is for. Valid values are 'view' and 'edit'.
	 * @return string
	 */
	public function get_total( $context = 'view' ) {
		return $this->get_prop( 'total', $context );
	}

	/**
	 * Get total tax.
	 *
	 * @param  string $context What the value is for. Valid values are 'view' and 'edit'.
	 * @return string
	 */
	public function get_total_tax( $context = 'view' ) {
		return $this->get_prop( 'total_tax', $context );
	}

	/**
	 * Get fee taxes.
	 *
	 * @param  string $context What the value is for. Valid values are 'view' and 'edit'.
	 * @return array
	 */
	public function get_taxes( $context = 'view' ) {
		return $this->get_prop( 'taxes', $context );
	}

	/*
	|--------------------------------------------------------------------------
	| Array Access Methods
	|--------------------------------------------------------------------------
	|
	| For backwards compatibility with legacy arrays.
	|
	*/

	/**
	 * OffsetGet for ArrayAccess/Backwards compatibility.
	 *
	 * @param string $offset Offset.
	 * @return mixed
	 */
	#[\ReturnTypeWillChange]
	public function offsetGet( $offset ) {
		if ( 'line_total' === $offset ) {
			$offset = 'total';
		} elseif ( 'line_tax' === $offset ) {
			$offset = 'total_tax';
		} elseif ( 'line_tax_data' === $offset ) {
			$offset = 'taxes';
		}
		return parent::offsetGet( $offset );
	}

	/**
	 * OffsetSet for ArrayAccess/Backwards compatibility.
	 *
	 * @deprecated 4.4.0
	 * @param string $offset Offset.
	 * @param mixed  $value  Value.
	 */
	#[\ReturnTypeWillChange]
	public function offsetSet( $offset, $value ) {
		wc_deprecated_function( 'WC_Order_Item_Fee::offsetSet', '4.4.0', '' );
		if ( 'line_total' === $offset ) {
			$offset = 'total';
		} elseif ( 'line_tax' === $offset ) {
			$offset = 'total_tax';
		} elseif ( 'line_tax_data' === $offset ) {
			$offset = 'taxes';
		}
		parent::offsetSet( $offset, $value );
	}

	/**
	 * OffsetExists for ArrayAccess
	 *
	 * @param string $offset Offset.
	 * @return bool
	 */
	#[\ReturnTypeWillChange]
	public function offsetExists( $offset ) {
		if ( in_array( $offset, array( 'line_total', 'line_tax', 'line_tax_data' ), true ) ) {
			return true;
		}
		return parent::offsetExists( $offset );
	}
}
