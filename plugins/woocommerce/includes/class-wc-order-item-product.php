<?php
/**
 * Order Line Item (product)
 *
 * @package WooCommerce\Classes
 * @version 3.0.0
 * @since   3.0.0
 */

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Enums\ProductTaxStatus;
use Automattic\WooCommerce\Enums\ProductType;
use Automattic\WooCommerce\Utilities\ArrayUtil;
use Automattic\WooCommerce\Utilities\MetaDataUtil;
use Automattic\WooCommerce\Utilities\NumberUtil;
use Automattic\WooCommerce\Utilities\OrderUtil;

defined( 'ABSPATH' ) || exit;

/**
 * Order item product class.
 */
class WC_Order_Item_Product extends WC_Order_Item {

	/**
	 * Meta key for the backordered quantity on an order item.
	 */
	const BACKORDER_META_KEY = 'Backordered';

	/**
	 * Legacy values.
	 *
	 * @deprecated 4.4.0 For legacy actions.
	 * @var array
	 */
	public $legacy_values;

	/**
	 * Legacy cart item key.
	 *
	 * @deprecated 4.4.0 For legacy actions.
	 * @var string
	 */
	public $legacy_cart_item_key;

	/**
	 * The tax status of the line: the product's when the line was created or, for a line saved before statuses were
	 * recorded, the one the tax it carries shows. An empty string until it is recorded.
	 *
	 * Not a prop: the data store keeps it in the internal `_product_tax_status` item meta, out of the item's data and meta data.
	 *
	 * @var string
	 */
	private $recorded_tax_status = '';

	/**
	 * Order Data array. This is the core order data exposed in APIs since 3.0.0.
	 *
	 * @since 3.0.0
	 * @var array
	 */
	protected $extra_data = array(
		'product_id'   => 0,
		'variation_id' => 0,
		'quantity'     => 1,
		'tax_class'    => '',
		'subtotal'     => 0,
		'subtotal_tax' => 0,
		'total'        => 0,
		'total_tax'    => 0,
		'taxes'        => array(
			'subtotal' => array(),
			'total'    => array(),
		),
	);

	/*
	|--------------------------------------------------------------------------
	| Setters
	|--------------------------------------------------------------------------
	*/

	/**
	 * Set quantity.
	 *
	 * @param int $value Quantity.
	 */
	public function set_quantity( $value ) {
		$this->set_prop( 'quantity', wc_stock_amount( $value ) );
	}

	/**
	 * Set tax class.
	 *
	 * @param string $value Tax class.
	 */
	public function set_tax_class( $value ) {
		if ( $value && ! in_array( $value, WC_Tax::get_tax_class_slugs(), true ) ) {
			$this->error( 'order_item_product_invalid_tax_class', __( 'Invalid tax class', 'woocommerce' ) );
		}
		$this->set_prop( 'tax_class', $value );
	}

	/**
	 * Set Product ID
	 *
	 * @param int $value Product ID.
	 */
	public function set_product_id( $value ) {
		if ( $value > 0 && 'product' !== get_post_type( absint( $value ) ) ) {
			$this->error( 'order_item_product_invalid_product_id', __( 'Invalid product ID', 'woocommerce' ) );
		}
		$this->set_prop( 'product_id', absint( $value ) );
	}

	/**
	 * Set variation ID.
	 *
	 * @param int $value Variation ID.
	 */
	public function set_variation_id( $value ) {
		if ( $value > 0 && 'product_variation' !== get_post_type( $value ) ) {
			$this->error(
				'order_item_product_invalid_variation_id',
				__( 'Invalid variation ID', 'woocommerce' ),
				400,
				array( 'variation_id' => $value )
			);
		}
		$this->set_prop( 'variation_id', absint( $value ) );
	}

	/**
	 * Line subtotal (before discounts).
	 *
	 * @param string $value Subtotal.
	 */
	public function set_subtotal( $value ) {
		$value = wc_format_decimal( $value );

		if ( ! is_numeric( $value ) ) {
			$value = 0;
		}

		$this->set_prop( 'subtotal', $value );
	}

	/**
	 * Line total (after discounts).
	 *
	 * @param string $value Total.
	 */
	public function set_total( $value ) {
		$value = wc_format_decimal( $value );

		if ( ! is_numeric( $value ) ) {
			$value = 0;
		}

		$this->set_prop( 'total', $value );

		// Subtotal cannot be less than total.
		if ( '' === $this->get_subtotal() || $this->get_subtotal() < $this->get_total() ) {
			$this->set_subtotal( $value );
		}
	}

	/**
	 * Line subtotal tax (before discounts).
	 *
	 * @param string $value Subtotal tax.
	 */
	public function set_subtotal_tax( $value ) {
		$this->set_prop( 'subtotal_tax', wc_format_decimal( $value ) );
	}

	/**
	 * Line total tax (after discounts).
	 *
	 * @param string $value Total tax.
	 */
	public function set_total_tax( $value ) {
		$this->set_prop( 'total_tax', wc_format_decimal( $value ) );
	}

	/**
	 * Set line taxes and totals for passed in taxes.
	 *
	 * @since 10.5.0 Handles legacy scalar tax values by converting to arrays.
	 * When legacy data is detected, attempts to infer tax rate ID from order context.
	 *
	 * @param array $raw_tax_data Raw tax data. 'total' and 'subtotal' should be arrays keyed by tax rate ID,
	 * but scalar values (floats/strings) are accepted for legacy compatibility.
	 */
	public function set_taxes( $raw_tax_data ) {
		$raw_tax_data = MetaDataUtil::maybe_unserialize_no_classes( $raw_tax_data );
		$tax_data     = array(
			'total'    => array(),
			'subtotal' => array(),
		);
		if ( is_array( $raw_tax_data ) && ! empty( $raw_tax_data['total'] ) && ! empty( $raw_tax_data['subtotal'] ) ) {
			$subtotal = $raw_tax_data['subtotal'];
			$total    = $raw_tax_data['total'];

			if (
				( is_scalar( $total ) || ArrayUtil::is_flat_scalar_array( $total ) )
				&& ( is_scalar( $subtotal ) || ArrayUtil::is_flat_scalar_array( $subtotal ) )
			) {
				// Handle legacy data where total/subtotal might be floats/strings instead of arrays.
				// Convert scalar values to array format to preserve the tax amount.
				$has_legacy_data = ! is_array( $subtotal ) || ! is_array( $total );

				if ( $has_legacy_data ) {
					$order = $this->get_order();
					if ( ! is_array( $subtotal ) ) {
						$subtotal = $this->convert_legacy_tax_value_to_array( $subtotal, $order );
					}
					if ( ! is_array( $total ) ) {
						$total = $this->convert_legacy_tax_value_to_array( $total, $order );
					}
					// Log legacy data format for debugging purposes.
					wc_get_logger()->warning(
						sprintf(
							/* translators: %d: order item ID */
							__( 'Order item #%d contains legacy tax data format. Tax rate ID information is unavailable.', 'woocommerce' ),
							$this->get_id()
						),
						array(
							'source'        => 'woocommerce-order-item-product',
							'order_item_id' => $this->get_id(),
							'order_id'      => $order ? $order->get_id() : 0,
						)
					);
				}

				$tax_data['subtotal'] = array_map( 'wc_format_decimal', $subtotal );
				$tax_data['total']    = array_map( 'wc_format_decimal', $total );

				// Subtotal cannot be less than total!
				if ( NumberUtil::array_sum( $tax_data['subtotal'] ) < NumberUtil::array_sum( $tax_data['total'] ) ) {
					$tax_data['subtotal'] = $tax_data['total'];
				}
			}
		}
		$this->set_prop( 'taxes', $tax_data );

		if ( 'yes' === get_option( 'woocommerce_tax_round_at_subtotal' ) ) {
			$this->set_total_tax( NumberUtil::array_sum( $tax_data['total'] ) );
			$this->set_subtotal_tax( NumberUtil::array_sum( $tax_data['subtotal'] ) );
		} else {
			$this->set_total_tax( NumberUtil::array_sum( array_map( 'wc_round_tax_total', $tax_data['total'] ) ) );
			$this->set_subtotal_tax( NumberUtil::array_sum( array_map( 'wc_round_tax_total', $tax_data['subtotal'] ) ) );
		}
	}

	/**
	 * Set variation data (stored as meta data - write only).
	 *
	 * @param array $data Key/Value pairs.
	 */
	public function set_variation( $data = array() ) {
		if ( is_array( $data ) ) {
			foreach ( $data as $key => $value ) {
				$this->add_meta_data( str_replace( 'attribute_', '', $key ), $value, true );
			}
		}
	}

	/**
	 * Aggregate and set properties based on passed in product object.
	 *
	 * @param WC_Product $product Product instance.
	 * @return void
	 */
	public function set_product( $product ) {
		if ( ! ( $product instanceof \WC_Product ) ) {
			$this->error( 'order_item_product_invalid_product', __( 'Invalid product', 'woocommerce' ) );
		}
		if ( $product->is_type( ProductType::VARIATION ) ) {
			$this->set_product_id( $product->get_parent_id() );
			$this->set_variation_id( $product->get_id() );
			$this->set_variation( is_callable( array( $product, 'get_variation_attributes' ) ) ? $product->get_variation_attributes() : array() );
		} else {
			$this->set_product_id( $product->get_id() );
			$this->set_variation_id( 0 );
			// Any variation attribute meta written by a previous set_variation() call is left in
			// place on purpose: it is stored with the `attribute_` prefix stripped, so a key like
			// `color` is indistinguishable from a merchant's own custom meta and clearing it here
			// risks deleting real data. Removing that stale display meta is tracked in #66733.
		}
		$this->set_name( $product->get_name() );
		$this->set_tax_class( $product->get_tax_class() );
		$this->set_recorded_tax_status( $product->get_tax_status() );
	}

	/**
	 * Record the product's current tax status on the line, so later tax recalculations use the status it was sold with.
	 * A line without a product is recorded as taxable.
	 *
	 * @since 11.5.0
	 *
	 * @param WC_Product|null $product The product the line was created from. Defaults to the line's product, loaded by ID.
	 * @return void
	 */
	public function record_tax_status( $product = null ) {
		if ( ! $product instanceof WC_Product ) {
			$product = $this->get_product();
		}
		// A line without a product has always been taxable.
		$this->set_recorded_tax_status( $product instanceof WC_Product ? $product->get_tax_status() : ProductTaxStatus::TAXABLE );
	}

	/**
	 * Get the tax status recorded when the line was created.
	 *
	 * @internal For the order item data store.
	 *
	 * @return string The recorded status, or an empty string when none was recorded.
	 */
	public function get_recorded_tax_status() {
		return $this->recorded_tax_status;
	}

	/**
	 * Set the tax status recorded for the line. Values that are not a product tax status clear it.
	 *
	 * @internal For the order item data store.
	 *
	 * @param string $tax_status Product tax status.
	 * @return void
	 */
	public function set_recorded_tax_status( $tax_status ) {
		$this->recorded_tax_status = in_array( $tax_status, array( ProductTaxStatus::TAXABLE, ProductTaxStatus::SHIPPING, ProductTaxStatus::NONE ), true ) ? $tax_status : '';
	}

	/**
	 * Set meta data for backordered products.
	 */
	public function set_backorder_meta() {
		$product = $this->get_product();
		if ( $product && $product->backorders_require_notification() && $product->is_on_backorder( $this->get_quantity() ) ) {
			$legacy_backorder_meta_key = OrderUtil::get_legacy_backorder_meta_key( $this );
			if ( self::BACKORDER_META_KEY !== $legacy_backorder_meta_key ) {
				$this->delete_meta_data( $legacy_backorder_meta_key );
			}

			$this->add_meta_data( self::BACKORDER_META_KEY, (string) ( $this->get_quantity() - max( 0, $product->get_stock_quantity() ) ), true );
		}
	}

	/*
	|--------------------------------------------------------------------------
	| Getters
	|--------------------------------------------------------------------------
	*/

	/**
	 * Get order item type.
	 *
	 * @return string
	 */
	public function get_type() {
		return 'line_item';
	}

	/**
	 * Get product ID.
	 *
	 * @param  string $context What the value is for. Valid values are 'view' and 'edit'.
	 * @return int
	 */
	public function get_product_id( $context = 'view' ) {
		return $this->get_prop( 'product_id', $context );
	}

	/**
	 * Get variation ID.
	 *
	 * @param  string $context What the value is for. Valid values are 'view' and 'edit'.
	 * @return int
	 */
	public function get_variation_id( $context = 'view' ) {
		return $this->get_prop( 'variation_id', $context );
	}

	/**
	 * Get quantity.
	 *
	 * @param  string $context What the value is for. Valid values are 'view' and 'edit'.
	 * @return int
	 */
	public function get_quantity( $context = 'view' ) {
		return $this->get_prop( 'quantity', $context );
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
	 * Gets the item subtotal. This is the price of the item times the quantity
	 * excluding taxes before coupon discounts.
	 *
	 * @param  string $context What the value is for. Valid values are 'view' and 'edit'.
	 * @return string
	 */
	public function get_subtotal( $context = 'view' ) {
		return $this->get_prop( 'subtotal', $context );
	}

	/**
	 * Get subtotal tax.
	 *
	 * @param  string $context What the value is for. Valid values are 'view' and 'edit'.
	 * @return string
	 */
	public function get_subtotal_tax( $context = 'view' ) {
		return $this->get_prop( 'subtotal_tax', $context );
	}

	/**
	 * Gets the item total. This is the price of the item times the quantity
	 * excluding taxes after coupon discounts.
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
	 * Get taxes.
	 *
	 * @param  string $context What the value is for. Valid values are 'view' and 'edit'.
	 * @return array
	 */
	public function get_taxes( $context = 'view' ) {
		return $this->get_prop( 'taxes', $context );
	}

	/**
	 * Get the associated product.
	 *
	 * @return WC_Product|bool
	 */
	public function get_product() {
		$product_id = $this->get_variation_id() ? $this->get_variation_id() : $this->get_product_id();
		$product    = wc_get_product( $product_id );

		// Backwards compatible filter from WC_Order::get_product_from_item().
		/** @var WC_Product|false $product */ // phpcs:ignore Generic.Commenting.DocComment.MissingShort
		if ( has_filter( 'woocommerce_get_product_from_item' ) ) {
			/**
			 * Modifies the product object returned by \WC_Order_Item_Product::get_product.
			 *
			 * @since 2.7.0 filter introduction.
			 *
			 * @param WC_Product|false      $product   Product instance.
			 * @param WC_Order_Item_Product $line_item Line item instance.
			 * @param WC_Order              $order     Order Instance.
			 */
			$product = apply_filters( 'woocommerce_get_product_from_item', $product, $this, $this->get_order() );
		}
		/**
		 * Modifies the product object returned by \WC_Order_Item_Product::get_product.
		 *
		 * @since 2.7.0 filter introduction.
		 *
		 * @param WC_Product|false      $product   Product instance.
		 * @param WC_Order_Item_Product $line_item Line item instance.
		 */
		$product = apply_filters( 'woocommerce_order_item_product', $product, $this );

		return $product;
	}

	/**
	 * Get the Download URL.
	 *
	 * @param  int $download_id Download ID.
	 * @return string
	 */
	public function get_item_download_url( $download_id ) {
		$order = $this->get_order();

		return $order ? add_query_arg(
			array(
				'download_file' => $this->get_variation_id() ? $this->get_variation_id() : $this->get_product_id(),
				'order'         => $order->get_order_key(),
				'email'         => rawurlencode( $order->get_billing_email() ),
				'key'           => $download_id,
			),
			trailingslashit( home_url() )
		) : '';
	}

	/**
	 * Get any associated downloadable files.
	 *
	 * @return array
	 */
	public function get_item_downloads() {
		$files      = array();
		$product    = $this->get_product();
		$order      = $this->get_order();
		$product_id = $this->get_variation_id() ? $this->get_variation_id() : $this->get_product_id();

		if ( ! $product || ! $order || ! $product->is_downloadable() || ! $order->is_download_permitted() ) {
			return array();
		}

		$email_hash         = function_exists( 'hash' ) ? hash( 'sha256', $order->get_billing_email() ) : sha1( $order->get_billing_email() );
		$data_store         = WC_Data_Store::load( 'customer-download' );
		$customer_downloads = $data_store->get_downloads(
			array(
				'user_email' => $order->get_billing_email(),
				'order_id'   => $order->get_id(),
				'product_id' => $product_id,
			)
		);
		foreach ( $customer_downloads as $customer_download ) {
			$download_id = $customer_download->get_download_id();

			if ( $product->has_file( $download_id ) ) {
				$file                  = $product->get_file( $download_id );
				$files[ $download_id ] = $file->get_data();
				$files[ $download_id ]['downloads_remaining'] = $customer_download->get_downloads_remaining();
				$files[ $download_id ]['access_expires']      = $customer_download->get_access_expires();
				$files[ $download_id ]['download_url']        = add_query_arg(
					array(
						'download_file' => $product_id,
						'order'         => $order->get_order_key(),
						'uid'           => $email_hash,
						'key'           => $download_id,
					),
					trailingslashit( home_url() )
				);
			}
		}

		/**
		 * Filters the list of downloadable files for an order item.
		 *
		 * @since 2.7.0
		 *
		 * @param array                 $files Array of downloadable file data.
		 * @param WC_Order_Item_Product $item  The order item product object.
		 * @param WC_Order              $order The order object.
		 */
		$files = apply_filters( 'woocommerce_get_item_downloads', $files, $this, $order );

		if ( ! is_array( $files ) ) {
			return array();
		}

		return $files;
	}

	/**
	 * Get tax status.
	 *
	 * @return string
	 */
	public function get_tax_status() {
		if ( '' === $this->recorded_tax_status && $this->get_id() > 0 ) {
			// A saved line without a status was saved before statuses were recorded, and carried no tax when it was read.
			$this->recorded_tax_status = $this->get_tax_status_from_what_was_charged();
		}
		if ( '' !== $this->recorded_tax_status ) {
			return $this->recorded_tax_status;
		}

		// A line that is being created, or an older one whose order is still to be paid, follows its product.
		$product = $this->get_product();
		return $product ? $product->get_tax_status() : ProductTaxStatus::TAXABLE;
	}

	/**
	 * The tax status of a line that was saved before statuses were recorded, from what the line and its order were
	 * charged. The product is not read: its status may have changed since the sale, or the product may be gone.
	 *
	 * @return string A product tax status, or an empty string while the order is still to be paid: the line then
	 *                follows its product.
	 */
	private function get_tax_status_from_what_was_charged(): string {
		if ( array() !== array_filter( $this->get_taxes( 'edit' ) ) ) {
			// The line has been taxed since it was read.
			return ProductTaxStatus::TAXABLE;
		}

		$order = $this->get_order();
		if ( ! $order instanceof WC_Order ) {
			// A refund's line, or a line whose order is gone, carries no tax and keeps that.
			return ProductTaxStatus::NONE;
		}
		if ( ! $order->is_paid() && ! $order->get_date_paid( 'edit' ) ) {
			return '';
		}

		// The order was paid with no tax on the line, and the line keeps that. Shipping that takes its tax class from
		// the order's lines is taxed in the class of a line that is taxable or "shipping only". So a line in the
		// class shipping was charged in, when no taxed line is in it, was sold as "shipping only": saying so keeps
		// that tax, where "not taxable" would give shipping another class or none.
		$rate_ids = array();
		foreach ( $order->get_shipping_methods() as $shipping ) {
			$rate_ids = array_merge( $rate_ids, array_keys( $shipping->get_taxes( 'edit' )['total'] ?? array() ) );
		}
		if ( array() === $rate_ids ) {
			return ProductTaxStatus::NONE;
		}

		// Rates that are gone do not tell their class: any class is then taken for the one shipping was charged in.
		$shipping_classes = self::get_tax_classes_of_rates( $rate_ids );
		$tax_class        = $this->get_tax_class();
		if ( array() !== $shipping_classes && ! in_array( $tax_class, $shipping_classes, true ) ) {
			return ProductTaxStatus::NONE;
		}
		foreach ( $order->get_items() as $line ) {
			$is_taxed = $line instanceof WC_Order_Item_Product && array() !== array_filter( $line->get_taxes( 'edit' ) );
			if ( $is_taxed && $line->get_tax_class() === $tax_class ) {
				// A taxed line already gives shipping this class.
				return ProductTaxStatus::NONE;
			}
		}

		return ProductTaxStatus::SHIPPING;
	}

	/**
	 * The tax classes of the given tax rates, leaving out the rates that no longer exist.
	 *
	 * @param array<int|string> $rate_ids Tax rate IDs.
	 * @return string[] Tax class slugs, the standard class as an empty string.
	 */
	private static function get_tax_classes_of_rates( array $rate_ids ): array {
		$tax_classes = array();
		foreach ( array_unique( $rate_ids ) as $rate_id ) {
			$rate = WC_Tax::_get_tax_rate( (int) $rate_id );
			if ( is_array( $rate ) ) {
				$tax_classes[] = (string) $rate['tax_rate_class'];
			}
		}

		return array_unique( $tax_classes );
	}

	/**
	 * Get formatted meta data for the item.
	 *
	 * This overrides the parent method to conditionally remove backorder
	 * meta data when the order is marked as completed.
	 *
	 * @param string $hideprefix  Meta data prefix, (default: _).
	 * @param bool   $include_all Include all meta data, this stop skip items with values already in the product name.
	 * @return array
	 */
	public function get_formatted_meta_data( $hideprefix = '_', $include_all = false ) {
		$formatted_meta = parent::get_formatted_meta_data( $hideprefix, $include_all );

		if ( ! is_array( $formatted_meta ) ) {
			return $formatted_meta;
		}

		$order = $this->get_order();

		if ( $order && $order->has_status( OrderStatus::COMPLETED ) ) {
			// Older orders may have stored this note under the site's translated word for "Backordered" at the time.
			$legacy_backorder_meta_key = OrderUtil::get_legacy_backorder_meta_key( $this );

			foreach ( $formatted_meta as $meta_id => $meta ) {
				if ( isset( $meta->key ) && ( self::BACKORDER_META_KEY === $meta->key || $legacy_backorder_meta_key === $meta->key ) ) {
					unset( $formatted_meta[ $meta_id ] );
				}
			}

			return $formatted_meta;
		}

		foreach ( $formatted_meta as $meta ) {
			/**
			 * Formatted meta entry.
			 *
			 * @var \stdClass $meta
			 */
			if ( ! isset( $meta->key ) || self::BACKORDER_META_KEY !== $meta->key ) {
				continue;
			}

			// Leave the label alone if woocommerce_order_item_display_meta_key already customized it. That filter gets the final say on the displayed label.
			if ( self::BACKORDER_META_KEY === $meta->display_key ) {
				$meta->display_key = OrderUtil::get_legacy_backorder_meta_key( $this );
			}
			break;
		}

		return $formatted_meta;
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
		if ( 'line_subtotal' === $offset ) {
			$offset = 'subtotal';
		} elseif ( 'line_subtotal_tax' === $offset ) {
			$offset = 'subtotal_tax';
		} elseif ( 'line_total' === $offset ) {
			$offset = 'total';
		} elseif ( 'line_tax' === $offset ) {
			$offset = 'total_tax';
		} elseif ( 'line_tax_data' === $offset ) {
			$offset = 'taxes';
		} elseif ( 'qty' === $offset ) {
			$offset = 'quantity';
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
		wc_deprecated_function( 'WC_Order_Item_Product::offsetSet', '4.4.0', '' );
		if ( 'line_subtotal' === $offset ) {
			$offset = 'subtotal';
		} elseif ( 'line_subtotal_tax' === $offset ) {
			$offset = 'subtotal_tax';
		} elseif ( 'line_total' === $offset ) {
			$offset = 'total';
		} elseif ( 'line_tax' === $offset ) {
			$offset = 'total_tax';
		} elseif ( 'line_tax_data' === $offset ) {
			$offset = 'taxes';
		} elseif ( 'qty' === $offset ) {
			$offset = 'quantity';
		}
		parent::offsetSet( $offset, $value );
	}

	/**
	 * OffsetExists for ArrayAccess.
	 *
	 * @param string $offset Offset.
	 * @return bool
	 */
	#[\ReturnTypeWillChange]
	public function offsetExists( $offset ) {
		if ( in_array( $offset, array( 'line_subtotal', 'line_subtotal_tax', 'line_total', 'line_tax', 'line_tax_data', 'item_meta_array', 'item_meta', 'qty' ), true ) ) {
			return true;
		}
		return parent::offsetExists( $offset );
	}

	/**
	 * Indicates that product line items have an associated Cost of Goods Sold value.
	 * Note that this is true even if the product has np COGS value (in that case the COGS value for the line item will be zero)-
	 *
	 * @return bool Always true.
	 */
	public function has_cogs(): bool {
		return true;
	}

	/**
	 * Calculate the Cost of Goods Sold value for this line item.
	 *
	 * @return float|null The calculated value, null if the product associated to the line item no longer exists.
	 */
	public function calculate_cogs_value_core(): ?float {
		$product = $this->get_product();
		if ( ! $product ) {
			return null;
		}

		$cogs_per_unit = $product->get_cogs_total_value();
		return $cogs_per_unit * $this->get_quantity();
	}
}
