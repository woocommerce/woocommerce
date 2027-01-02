<?php
/**
 * Order Item
 *
 * A class which represents an item within an order and handles CRUD.
 * Uses ArrayAccess to be BW compatible with WC_Orders::get_items().
 *
 * @package WooCommerce\Classes
 * @version 3.0.0
 * @since   3.0.0
 */

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Enums\ProductTaxStatus;
use Automattic\WooCommerce\Enums\ProductType;
use Automattic\WooCommerce\Internal\CostOfGoodsSold\CogsAwareTrait;
use Automattic\WooCommerce\Internal\CostOfGoodsSold\OrderItemCostInputs;

defined( 'ABSPATH' ) || exit;

/**
 * Order item class.
 */
class WC_Order_Item extends WC_Data implements ArrayAccess {
	use CogsAwareTrait;

	/**
	 * Legacy cart item values.
	 *
	 * @deprecated 4.4.0 For legacy actions.
	 * @var array
	 */
	public $legacy_values;

	/**
	 * Legacy cart item keys.
	 *
	 * @deprecated 4.4.0 For legacy actions.
	 * @var string
	 */
	public $legacy_cart_item_key;

	/**
	 * Order Data array. This is the core order data exposed in APIs since 3.0.0.
	 *
	 * @since 3.0.0
	 * @var array
	 */
	protected $data = array(
		'order_id' => 0,
		'name'     => '',
	);

	/**
	 * Stores meta in cache for future reads.
	 * A group must be set to to enable caching.
	 *
	 * @var string
	 */
	protected $cache_group = 'order-items';

	/**
	 * Meta type. This should match up with
	 * the types available at https://developer.wordpress.org/reference/functions/add_metadata/.
	 * WP defines 'post', 'user', 'comment', and 'term'.
	 *
	 * @var string
	 */
	protected $meta_type = 'order_item';

	/**
	 * This is the name of this object type.
	 *
	 * @var string
	 */
	protected $object_type = 'order_item';

	/**
	 * Legacy package key.
	 *
	 * @deprecated 4.4.0 For legacy actions.
	 * @var string
	 */
	public $legacy_package_key;

	/**
	 * The order object is set using set_order. This property was introduced to reduce the number
	 * of wc_get_order calls when working with this class in core and extension workflows.
	 * Stored as a WeakReference to avoid circular reference memory retention in batch/CLI workflows.
	 *
	 * @var null|\WeakReference<\WC_Order>
	 */
	private $order;

	/**
	 * Parent used only to check the status while saving a filtered cost.
	 *
	 * @var WC_Abstract_Order|null
	 */
	private $editor_order;

	/**
	 * Calculations shared by copies of the same line during an editor save.
	 *
	 * @var ArrayObject<int, array>|null
	 */
	private $editor_item_costs;

	/**
	 * Order that supplied this separate item copy during an editor save.
	 *
	 * @var \WeakReference<WC_Abstract_Order>|null
	 */
	private $copy_source;

	/**
	 * Submitted fields to capture when pricing a separate copy.
	 *
	 * @var array
	 */
	private $editor_meta_fields = array();

	/**
	 * Inputs used by the last successful calculation, pending save.
	 *
	 * @var array|null
	 */
	private $calculated_cost_inputs;

	/**
	 * Discard a failed calculation without marking a previously unchanged cost for storage.
	 *
	 * @internal
	 * @since 11.6.0
	 * @param float|null $previous Unsaved cost before calculation, or null when the recorded cost was unchanged.
	 */
	public function discard_failed_editor_cost( ?float $previous ): void {
		$this->calculated_cost_inputs = null;
		if ( null === $previous ) {
			unset( $this->changes['cogs_value'] );
		} elseif ( isset( $this->changes['cogs_value'] ) ) {
			$this->changes['cogs_value'] = $previous;
		}
	}

	/**
	 * Remember explicit costs saved by order editor hooks.
	 *
	 * @internal
	 * @since 11.6.0
	 * @param ArrayObject            $costs  Saved calculations for this edit.
	 * @param WC_Abstract_Order|null $source Order that returned this separate copy.
	 * @param array                  $fields Submitted metadata indexed by ID.
	 * @phpstan-param ArrayObject<int, array> $costs
	 */
	public function track_editor_item_costs( ArrayObject $costs, ?WC_Abstract_Order $source = null, array $fields = array() ): void {
		$this->editor_item_costs  = $costs;
		$this->editor_meta_fields = $fields;
		$this->copy_source        = $source ? \WeakReference::create( $source ) : null;
		if ( null !== $this->calculated_cost_inputs && ! isset( $this->changes['cogs_value'] ) ) {
			$this->record_saved_editor_cost();
		}
	}

	/**
	 * Share a saved calculation with other copies of the line in the same edit.
	 */
	private function record_saved_editor_cost(): void {
		if ( null === $this->editor_item_costs || ! $this->get_id() ) {
			return;
		}
		// REST can supply a cost before tracking begins. Keep its units without assuming which inputs were priced.
		if ( null !== $this->calculated_cost_inputs || ( isset( $this->changes['cogs_value'] ) && OrderItemCostInputs::has_cost_conversion() ) ) {
			$this->editor_item_costs[ $this->get_id() ] = array(
				'inputs' => $this->calculated_cost_inputs ?? $this->editor_item_costs[ $this->get_id() ]['inputs'] ?? null,
				'cost'   => (string) $this->get_cogs_value( 'edit' ),
			);
		}

		$source = $this->copy_source ? $this->copy_source->get() : null;
		if ( $source && $this->get_order_id( 'edit' ) === $source->get_id() ) {
			$source->record_editor_item_cost( $this, $this->editor_item_costs, $this->calculated_cost_inputs );
		}
	}

	/**
	 * Snapshot only loaded metadata. A later write to the cached item must take precedence.
	 *
	 * @internal
	 * @since 11.6.0
	 * @param WC_Order_Item $copy Separate copy just saved.
	 */
	public function get_saved_cost_metadata( WC_Order_Item $copy ): array {
		if ( ! $this->meta_data || null === $copy->meta_data ) {
			return array();
		}

		$cached = array();
		$saved  = array();
		foreach ( $this->meta_data as $meta ) {
			if ( $meta->id && ! $meta->get_changes() ) {
				$cached[ $meta->id ] = $meta->get_data();
			}
		}
		foreach ( $copy->meta_data as $meta ) {
			if ( $meta->id ) {
				$saved[ $meta->id ] = $meta->get_data();
			}
		}
		return $cached === $saved ? array() : array( $cached, $saved );
	}

	/**
	 * Temporarily read saved values during cost calculation without marking sales fields for storage.
	 *
	 * @internal
	 * @since 11.6.0
	 * @param array $fields   Product, fee or shipping fields saved by a separate copy.
	 * @param array $metadata Cached and saved fields at the time the copy was written.
	 * @param array $keys     Submitted metadata indexed by ID.
	 * @return Closure Restore the original fields without running any more filters.
	 */
	public function use_saved_cost_fields( array $fields, array $metadata, array $keys ): Closure {
		$inputs   = OrderItemCostInputs::capture( $this, array(), true );
		$previous = array_intersect_key( $this->data, $inputs, $fields );
		$original = array();
		$added    = array();
		if ( $keys && $metadata && $this->meta_data ) {
			list( $cached, $saved ) = $metadata;
			$replaced               = array();
			foreach ( $this->meta_data as $key => $meta ) {
				if ( ! isset( $keys[ $meta->id ] ) || $meta->get_changes() || ( $cached[ $meta->id ] ?? null ) !== $meta->get_data() || ( $saved[ $meta->id ] ?? null ) === $meta->get_data() ) {
					continue;
				}
				$original[ $key ] = $meta;
				if ( isset( $saved[ $meta->id ] ) ) {
					$this->meta_data[ $key ] = new WC_Meta_Data( $saved[ $meta->id ] );
				} else {
					$replaced[ $meta->key ] = true;
					unset( $this->meta_data[ $key ] );
				}
			}
			// Replacing a unique field deletes its old ID and inserts a new row.
			foreach ( array_diff_key( $saved, $cached ) as $row ) {
				if ( isset( $replaced[ $row['key'] ] ) ) {
					$this->meta_data[] = new WC_Meta_Data( $row );
					$added[]           = array_key_last( $this->meta_data );
				}
			}
		}
		$this->data = array_intersect_key( $fields, $previous ) + $this->data;
		return function () use ( $previous, $original, $added ) {
			$this->data = $previous + $this->data;
			foreach ( $added as $key ) {
				unset( $this->meta_data[ $key ] );
			}
			foreach ( $original as $key => $meta ) {
				$this->meta_data[ $key ] = $meta;
			}
		};
	}

	/**
	 * Reuse the order or refund for cost checks without changing the parent returned to item callbacks.
	 *
	 * @internal
	 * @since 11.6.0
	 * @template TResult
	 * @param WC_Abstract_Order $order Order or refund being saved.
	 * @param callable          $save  Operation that saves this item.
	 * @phpstan-param callable(): TResult $save
	 * @return TResult Result of the operation.
	 */
	public function with_editor_order( WC_Abstract_Order $order, callable $save ) {
		$previous           = $this->editor_order;
		$this->editor_order = $order;
		try {
			return $save();
		} finally {
			$this->editor_order = $previous;
		}
	}

	/**
	 * Keep an unchanged cost when another copy saved it or a filter transformed it on read.
	 *
	 * @internal
	 * @since 11.6.0
	 * @param float $value Filtered cost before saving.
	 */
	public function should_preserve_stored_cost( float $value ): bool {
		if ( isset( $this->editor_item_costs[ $this->get_id() ] ) && null === $this->calculated_cost_inputs ) {
			return true;
		}
		if ( ! $this->get_order_id() || ( ! has_filter( 'woocommerce_load_order_item_cogs_value' ) && $this->get_cogs_value( 'edit' ) === $value ) ) {
			return false;
		}
		$order = $this->editor_order ?? ( $this->copy_source ? $this->copy_source->get() : null );
		if ( ! $order || $this->get_order_id( 'edit' ) !== $order->get_id() ) {
			$order = $this->get_order();
		}
		return $order instanceof WC_Order && $order->has_status( OrderStatus::COMPLETED );
	}

	/**
	 * Constructor.
	 *
	 * @param int|object|array $item ID to load from the DB, or WC_Order_Item object.
	 */
	public function __construct( $item = 0 ) {
		if ( $this->has_cogs() && $this->cogs_is_enabled() ) {
			$this->data['cogs_value'] = null;
		}

		parent::__construct( $item );

		if ( $item instanceof WC_Order_Item ) {
			$this->set_id( $item->get_id() );
		} elseif ( is_numeric( $item ) && $item > 0 ) {
			$this->set_id( $item );
		} else {
			$this->set_object_read( true );
		}

		if ( $this->get_id() && __CLASS__ === get_class( $this ) ) {
			wc_doing_it_wrong( __METHOD__, 'WC_Order_Item should not be instantiated directly.', '9.9.0' );
			return;
		}

		$type             = 'line_item' === $this->get_type() ? 'product' : $this->get_type();
		$this->data_store = WC_Data_Store::load( 'order-item-' . $type );
		if ( $this->get_id() > 0 ) {
			$this->data_store->read( $this );
		}
	}

	/**
	 * Merge changes with data and clear.
	 * Overrides WC_Data::apply_changes.
	 * array_replace_recursive does not work well for order items because it merges taxes instead
	 * of replacing them.
	 *
	 * @since 3.2.0
	 */
	public function apply_changes() {
		$this->record_saved_editor_cost();
		// A standalone bundle child can be saved before add_item() attaches it to the order.
		if ( $this->order || $this->editor_item_costs ) {
			$this->calculated_cost_inputs = null;
		}
		$this->data    = array_replace( $this->data, $this->changes );
		$this->changes = array();
	}

	/*
	|--------------------------------------------------------------------------
	| Getters
	|--------------------------------------------------------------------------
	*/

	/**
	 * Get order ID this meta belongs to.
	 *
	 * @param  string $context What the value is for. Valid values are 'view' and 'edit'.
	 * @return int
	 */
	public function get_order_id( $context = 'view' ) {
		return $this->get_prop( 'order_id', $context );
	}

	/**
	 * Get order item name.
	 *
	 * @param  string $context What the value is for. Valid values are 'view' and 'edit'.
	 * @return string
	 */
	public function get_name( $context = 'view' ) {
		return $this->get_prop( 'name', $context );
	}

	/**
	 * Get order item type. Overridden by child classes.
	 *
	 * @return string
	 */
	public function get_type() {
		return '';
	}

	/**
	 * Get quantity.
	 *
	 * @return int
	 */
	public function get_quantity() {
		return 1;
	}

	/**
	 * Get tax status.
	 *
	 * @return string
	 */
	public function get_tax_status() {
		return ProductTaxStatus::TAXABLE;
	}

	/**
	 * Get tax class.
	 *
	 * @return string
	 */
	public function get_tax_class() {
		return '';
	}

	/**
	 * Get parent order object.
	 *
	 * @since 10.9.0 returns the same order instance associated with the item; previously, a new instance was created on each call.
	 * @return WC_Order
	 */
	public function get_order() {
		$order = $this->order ? $this->order->get() : null;
		return $order ?? wc_get_order( $this->get_order_id() );
	}

	/*
	|--------------------------------------------------------------------------
	| Setters
	|--------------------------------------------------------------------------
	*/

	/**
	 * Set order ID.
	 *
	 * @param int $value Order ID.
	 */
	public function set_order_id( $value ) {
		$order_id = absint( $value );
		$this->set_prop( 'order_id', $order_id );

		$order = $this->order ? $this->order->get() : null;
		if ( null !== $order && $order->get_id() !== $order_id ) {
			$this->order = null;
		}
	}

	/**
	 * Aggregate and set properties based on passed in order object.
	 *
	 * @since 10.9.0
	 * @param WC_Abstract_Order $order Order instance.
	 * @return void
	 */
	public function set_order( $order ) {
		if ( ! ( $order instanceof \WC_Abstract_Order ) ) {
			$this->error( 'order_item_invalid_order', __( 'Invalid order', 'woocommerce' ) );
		}
		$this->set_order_id( $order->get_id() );
		// Don't inject the refund object: get_order() declares a WC_Order return type; WC_Order_Refund would violate that contract.
		if ( $order instanceof \WC_Order ) {
			$this->order = \WeakReference::create( $order );
			if ( null !== $this->calculated_cost_inputs ) {
				$order->record_editor_item_cost( $this, null, $this->calculated_cost_inputs );
				if ( $this->get_id() && ! isset( $this->changes['cogs_value'] ) ) {
					$this->calculated_cost_inputs = null;
				}
			}
		}
	}

	/**
	 * Set order item name.
	 *
	 * @param string $value Item name.
	 */
	public function set_name( $value ) {
		$this->set_prop( 'name', wp_check_invalid_utf8( $value ) );
	}

	/*
	|--------------------------------------------------------------------------
	| Other Methods
	|--------------------------------------------------------------------------
	*/

	/**
	 * Type checking.
	 *
	 * @param  string|array $type Type.
	 * @return boolean
	 */
	public function is_type( $type ) {
		return is_array( $type ) ? in_array( $this->get_type(), $type, true ) : $type === $this->get_type();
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
		if ( '0' !== $this->get_tax_class() && ProductTaxStatus::TAXABLE === $this->get_tax_status() && wc_tax_enabled() ) {
			$calculate_tax_for['tax_class'] = $this->get_tax_class();
			$tax_rates                      = WC_Tax::find_rates( $calculate_tax_for );
			$taxes                          = WC_Tax::calc_tax( $this->get_total(), $tax_rates, false );

			if ( method_exists( $this, 'get_subtotal' ) ) {
				$subtotal_taxes = WC_Tax::calc_tax( $this->get_subtotal(), $tax_rates, false );
				$this->set_taxes(
					array(
						'total'    => $taxes,
						'subtotal' => $subtotal_taxes,
					)
				);
			} else {
				$this->set_taxes( array( 'total' => $taxes ) );
			}
		} else {
			$this->set_taxes( false );
		}

		do_action( 'woocommerce_order_item_after_calculate_taxes', $this, $calculate_tax_for );

		return true;
	}

	/*
	|--------------------------------------------------------------------------
	| Meta Data Handling
	|--------------------------------------------------------------------------
	*/

	/**
	 * Wrapper for get_formatted_meta_data that includes all metadata by default. See https://github.com/woocommerce/woocommerce/pull/30948
	 *
	 * @param string $hideprefix  Meta data prefix, (default: _).
	 * @param bool   $include_all Include all meta data, this stop skip items with values already in the product name.
	 * @return array
	 */
	public function get_all_formatted_meta_data( $hideprefix = '_', $include_all = true ) {
		return $this->get_formatted_meta_data( $hideprefix, $include_all );
	}

	/**
	 * Expands things like term slugs before return.
	 *
	 * @param string $hideprefix  Meta data prefix, (default: _).
	 * @param bool   $include_all Include all meta data, this stop skip items with values already in the product name.
	 * @return array
	 */
	public function get_formatted_meta_data( $hideprefix = '_', $include_all = false ) {
		/**
		 * Metadata objects owned by the order item.
		 *
		 * @var WC_Meta_Data[] $meta_data
		 */
		$meta_data         = $this->get_meta_data();
		$formatted_meta    = array();
		$hideprefix_length = ! empty( $hideprefix ) ? strlen( $hideprefix ) : 0;
		$product           = is_callable( array( $this, 'get_product' ) ) ? $this->get_product() : false;
		$order_item_name   = $this->get_name();

		// Compare entity-decoded copies below: wp_kses_post() normalizes special characters
		// in display values (e.g. "&" to "&amp;") while the item name stores them raw.
		$decoded_item_name = ! $include_all && $product && $product->is_type( ProductType::VARIATION ) ? wp_specialchars_decode( $order_item_name, ENT_QUOTES ) : null;

		foreach ( $meta_data as $meta ) {
			if ( empty( $meta->id ) || '' === $meta->value || ! is_scalar( $meta->value ) || ( $hideprefix_length && substr( $meta->key, 0, $hideprefix_length ) === $hideprefix ) ) {
				continue;
			}

			// Decode a copy so display formatting cannot change metadata saved with the order item.
			$meta          = clone $meta;
			$meta->key     = rawurldecode( (string) $meta->key );
			$meta->value   = rawurldecode( (string) $meta->value );
			$attribute_key = str_replace( 'attribute_', '', $meta->key );
			$display_key   = wc_attribute_label( $attribute_key, $product );
			$display_value = wp_kses_post( $meta->value );

			if ( taxonomy_exists( $attribute_key ) ) {
				$term = get_term_by( 'slug', $meta->value, $attribute_key );
				if ( ! is_wp_error( $term ) && is_object( $term ) && $term->name ) {
					$display_value = $term->name;
				}
			}

			// Skip items with values already in the product details area of the product name.
			if ( null !== $decoded_item_name && wc_is_attribute_in_product_name( wp_specialchars_decode( $display_value, ENT_QUOTES ), $decoded_item_name, $product ) ) {
				continue;
			}

			$formatted_meta[ $meta->id ] = (object) array(
				'key'           => $meta->key,
				'value'         => $meta->value,
				'display_key'   => apply_filters( 'woocommerce_order_item_display_meta_key', $display_key, $meta, $this ),
				'display_value' => wpautop( make_clickable( apply_filters( 'woocommerce_order_item_display_meta_value', $display_value, $meta, $this ) ) ),
			);
		}

		return apply_filters( 'woocommerce_order_item_get_formatted_meta_data', $formatted_meta, $this );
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
	 * OffsetSet for ArrayAccess.
	 *
	 * @param string $offset Offset.
	 * @param mixed  $value  Value.
	 */
	#[\ReturnTypeWillChange]
	public function offsetSet( $offset, $value ) {
		if ( 'item_meta_array' === $offset ) {
			foreach ( $value as $meta_id => $meta ) {
				$this->update_meta_data( $meta->key, $meta->value, $meta_id );
			}
			return;
		}

		if ( array_key_exists( $offset, $this->data ) ) {
			$setter = "set_$offset";
			if ( is_callable( array( $this, $setter ) ) ) {
				$this->$setter( $value );
			}
			return;
		}

		$this->update_meta_data( $offset, $value );
	}

	/**
	 * OffsetUnset for ArrayAccess.
	 *
	 * @param string $offset Offset.
	 */
	#[\ReturnTypeWillChange]
	public function offsetUnset( $offset ) {
		$this->maybe_read_meta_data();

		if ( 'item_meta_array' === $offset || 'item_meta' === $offset ) {
			$this->meta_data = array();
			return;
		}

		if ( array_key_exists( $offset, $this->data ) ) {
			unset( $this->data[ $offset ] );
		}

		if ( array_key_exists( $offset, $this->changes ) ) {
			unset( $this->changes[ $offset ] );
		}

		$this->delete_meta_data( $offset );
	}

	/**
	 * OffsetExists for ArrayAccess.
	 *
	 * @param string $offset Offset.
	 * @return bool
	 */
	#[\ReturnTypeWillChange]
	public function offsetExists( $offset ) {
		$this->maybe_read_meta_data();
		if ( 'item_meta_array' === $offset || 'item_meta' === $offset || array_key_exists( $offset, $this->data ) ) {
			return true;
		}
		return array_key_exists( $offset, wp_list_pluck( $this->meta_data, 'value', 'key' ) ) || array_key_exists( '_' . $offset, wp_list_pluck( $this->meta_data, 'value', 'key' ) );
	}

	/**
	 * OffsetGet for ArrayAccess.
	 *
	 * @param string $offset Offset.
	 * @return mixed
	 */
	#[\ReturnTypeWillChange]
	public function offsetGet( $offset ) {
		$this->maybe_read_meta_data();

		if ( 'item_meta_array' === $offset ) {
			$return = array();

			foreach ( $this->meta_data as $meta ) {
				$return[ $meta->id ] = $meta;
			}

			return $return;
		}

		$meta_values = wp_list_pluck( $this->meta_data, 'value', 'key' );

		if ( 'item_meta' === $offset ) {
			return $meta_values;
		} elseif ( 'type' === $offset ) {
			return $this->get_type();
		} elseif ( array_key_exists( $offset, $this->data ) ) {
			$getter = "get_$offset";
			if ( is_callable( array( $this, $getter ) ) ) {
				return $this->$getter();
			}
		} elseif ( array_key_exists( '_' . $offset, $meta_values ) ) {
			// Item meta was expanded in previous versions, with prefixes removed. This maintains support.
			return $meta_values[ '_' . $offset ];
		} elseif ( array_key_exists( $offset, $meta_values ) ) {
			return $meta_values[ $offset ];
		}

		return null;
	}

	/**
	 * Indicates if the current order item has an associated Cost of Goods Sold value.
	 *
	 * Derived classes representing line items that have a COGS value
	 * should override this method to return "true" and also the 'calculate_cogs_value_core' method.
	 *
	 * @since 9.5.0
	 *
	 * @return bool True if this line item has an associated Cost of Goods Sold value.
	 */
	public function has_cogs(): bool {
		return false;
	}

	/**
	 * Calculate the Cost of Goods Sold value and set it as the actual value for this line item.
	 *
	 * @since 9.5.0
	 *
	 * @return bool True if the value has been calculated successfully (and set as the actual value), false otherwise (and the value hasn't changed).
	 * @throws Exception The class doesn't implement its own version of calculate_cogs_value_core. Derived classes are expected to override that method when has_cogs returns true.
	 */
	public function calculate_cogs_value(): bool {
		if ( ! $this->has_cogs() || ! $this->cogs_is_enabled( __METHOD__ ) ) {
			return false;
		}

		// A bundle can price a child before attaching it, even if it already has an ID.
		$track  = null !== $this->editor_item_costs || ! $this->order;
		$inputs = $track ? OrderItemCostInputs::capture( $this, $this->editor_meta_fields ) : null;
		$value  = $this->calculate_cogs_value_core();

		/**
		 * Filter to modify the Cost of Goods Sold value that gets calculated for a given order item.
		 *
		 * @since 9.5.0
		 *
		 * @param float|null $value The value originally calculated, null if it was not possible to calculate it.
		 * @param WC_Order_Item $line_item The order item for which the value is calculated.
		 */
		$value = apply_filters( 'woocommerce_calculated_order_item_cogs_value', $value, $this );

		if ( is_null( $value ) ) {
			return false;
		}

		$order = $this->order ? $this->order->get() : null;
		if ( $order ) {
			$order->record_editor_item_cost( $this, null, $inputs );
		}
		$this->calculated_cost_inputs = $inputs;
		$this->set_cogs_value( (float) $value );
		// A recalculated raw amount can equal the previously stored, filtered amount.
		if ( $this->get_object_read() && ( has_filter( 'woocommerce_order_item_get_cogs_value' ) || has_filter( 'woocommerce_load_order_item_cogs_value' ) ) ) {
			$this->changes['cogs_value'] = $this->get_cogs_value( 'edit' );
		}
		return true;
	}

	// phpcs:disable Squiz.Commenting.FunctionComment.InvalidNoReturn

	/**
	 * Core method to calculate the Cost of Goods Sold value for this line item:
	 * it doesn't check if COGS is enabled at class or system level, doesn't fire hooks, and doesn't set the value as the current one for the line item.
	 *
	 * @return float|null The calculated value, or null if the value can't be calculated for some reason.
	 * @throws Exception The class doesn't implement its own version of this method. Derived classes are expected to override this method when has_cogs returns true.
	 */
	protected function calculate_cogs_value_core(): ?float {
		// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		throw new Exception(
			sprintf(
				// translators: %1$s = class and method name.
				__( 'Method %1$s is not implemented. Classes overriding has_cogs must override this method too.', 'woocommerce' ),
				__METHOD__
			)
		);
		// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
	}

	// phpcs:enable Squiz.Commenting.FunctionComment.InvalidNoReturn

	/**
	 * Get the value of the Cost of Goods Sold for this order item.
	 *
	 * WARNING! If the Cost of Goods Sold feature is disabled this method will always return zero.
	 *
	 * @param string $context What the value is for. Valid values are view and edit.
	 * @return float The current value for this order item.
	 */
	public function get_cogs_value( $context = 'view' ): float {
		return (float) ( $this->has_cogs() && $this->cogs_is_enabled( __METHOD__ ) ? $this->get_prop( 'cogs_value', $context ) : 0 );
	}

	/**
	 * Set the value of the Cost of Goods Sold for this order item.
	 * Usually you'll want to use calculate_cogs_value instead.
	 *
	 * WARNING! If the Cost of Goods Sold feature is disabled this method will have no effect.
	 *
	 * @param float $value The value to set for this order item.
	 *
	 * @internal This method is intended for data store usage only, the value set here will be overridden by calculate_cogs_value.
	 */
	public function set_cogs_value( float $value ): void {
		if ( $this->has_cogs() && $this->cogs_is_enabled( __METHOD__ ) ) {
			$this->set_prop( 'cogs_value', $value );
		}
	}

	/**
	 * Returns the Cost of Goods Sold value in html format.
	 *
	 * @return string
	 */
	public function get_cogs_value_html(): string {
		if ( ! $this->cogs_is_enabled( __METHOD__ ) ) {
			return '';
		}

		if ( ! $this->has_cogs() ) {
			/**
			 * Filter to customize how a non-existing Cost of Goods Sold value for an order item (whose has_cogs method returns false) gets rendered to HTML.
			 *
			 * @param string $html The rendered HTML.
			 * @param WC_Order_Item $product The order item for which the "there's no cost" indication is rendered.
			 *
			 * @since 9.9.0
			 */
			return apply_filters( 'woocommerce_order_item_no_cogs_html', "<span class='na'>&ndash;</span>", $this );
		}

		$cogs_value      = $this->get_cogs_value();
		$cogs_value_html = wc_price( $cogs_value, array( 'currency' => $this->get_order()->get_currency() ) );

		/**
		 * Filter to customize how the Cost of Goods Sold value for an order item gets rendered to HTML.
		 *
		 * @param string $html The rendered HTML.
		 * @param float $value The cost value that is being rendered.
		 * @param WC_Order_Item $product The order item.
		 *
		 * @since 9.9.0
		 */
		return apply_filters( 'woocommerce_order_item_cogs_html', $cogs_value_html, $cogs_value, $this );
	}

	/**
	 * Get the "cost per unit" tooltip text for the "Cost" (of Goods Sold) column in the order details page.
	 *
	 * @return string "Cost per unit: (formatted cost with currency)" text.
	 */
	public function get_cogs_value_per_unit_tooltip_text(): string {
		if ( ! $this->cogs_is_enabled( __METHOD__ ) || ! $this->has_cogs() ) {
			return '';
		}

		$tooltip_text            = '';
		$quantity                = $this->get_quantity();
		$cogs_value              = $this->get_cogs_value();
		$cost_per_item           = 0;
		$formatted_cost_per_item = '';

		if ( $quantity > 0 && $cogs_value > 0 ) {
			$cost_per_item           = $cogs_value / $quantity;
			$formatted_cost_per_item = wc_price(
				$cost_per_item,
				array(
					'currency' => $this->get_order()->get_currency(),
					'in_span'  => false,
				)
			);
			/* translators: %s = formatted cost with currency symbol. */
			$tooltip_text = sprintf( __( 'Cost per unit: %s', 'woocommerce' ), $formatted_cost_per_item );
		}

		/**
		 * Filter to customize the text of the "Cost per unit" tooltip for the "Cost" (of Goods Sold) column in the order details page.
		 * If an empty string is returned then the tooltip won't be rendered.
		 *
		 * @param string $tooltip_text Original tooltip text, may be an empty string.
		 * @param float $cost_per_item The numerical value of the unit Cost of Goods Sold of the product.
		 * @param string $formatted_cost_per_item The unit Cost of Goods Sold of the product already formatted for display.
		 * @param WC_Order_Item $order_item The order item this filter is being fired for.
		 *
		 * @since 9.9.0
		 */
		return apply_filters( 'woocommerce_order_item_cogs_per_item_tooltip', $tooltip_text, $cost_per_item, $formatted_cost_per_item, $this );
	}

	/**
	 * Returns the refunded Cost of Goods Sold value in html format.
	 *
	 * @param float         $refunded_cost The refunded value.
	 * @param array|null    $wc_price_arg Arguments to be passed to wc_price, defaults to an array containing only the currency symbol.
	 * @param WC_Order|null $order Order that contains this line item, if null, get_order will be invoked.
	 *
	 * @return string
	 */
	public function get_cogs_refund_value_html( float $refunded_cost, ?array $wc_price_arg = null, ?WC_Order $order = null ): string {
		if ( ! $this->cogs_is_enabled( __METHOD__ ) || ! $this->has_cogs() ) {
			return '';
		}

		if ( $refunded_cost > 0 ) {
			$refunded_cost = -$refunded_cost;
		}
		$order ??= $this->get_order();
		$html    = $refunded_cost ? '<small class="refunded">' . wc_price( $refunded_cost, $wc_price_arg ?? array( 'currency' => $order->get_currency() ) ) . '</small>' : '';

		/**
		 * Filter to customize the refunded Cost of Goods Sold (COGS) value HTML for a given order item.
		 *
		 * @since 10.3.0
		 *
		 * @param string $refunded_html The formatted refunded COGS HTML.
		 * @param float  $refunded_cost The refunded cost value (always zero or a negative number).
		 * @param WC_Order_Item $item   The order item object.
		 * @param WC_Order $order       The order object.
		 */
		return apply_filters( 'woocommerce_order_item_cogs_refunded_html', $html, $refunded_cost, $this, $order );
	}

	/**
	 * Convert a legacy scalar tax value to array format.
	 *
	 * Legacy orders may have tax data stored as floats/strings
	 * instead of arrays keyed by tax rate ID. This method attempts to infer the
	 * appropriate tax rate ID from the order context.
	 *
	 * @since 10.5.0
	 *
	 * @param float|string   $value The legacy scalar tax value.
	 * @param WC_Order|false $order The order object, or false/null if unavailable.
	 * @return array Tax data as array, keyed by tax rate ID (or 0 if unknown).
	 */
	protected function convert_legacy_tax_value_to_array( $value, $order = null ) {
		$rate_id = 0;

		// Try to infer tax rate ID from order context.
		$tax_items = $order ? $order->get_taxes() : array();
		if ( ! empty( $tax_items ) ) {
			// Use the first tax rate ID from the order as a best-effort match.
			$first_tax_item = reset( $tax_items );
			if ( $first_tax_item ) {
				$rate_id = $first_tax_item->get_rate_id();
			}
		}

		$converted = array( $rate_id => $value );

		/**
		 * Filter the converted legacy tax value.
		 *
		 * Allows plugins to customize how legacy scalar tax values are converted
		 * to the expected array format.
		 *
		 * @since 10.5.0
		 *
		 * @param array        $converted The converted tax data array.
		 * @param float|string $value     The original legacy scalar value.
		 * @param WC_Order_Item $item     The order item being processed.
		 */
		return apply_filters( 'woocommerce_order_item_legacy_tax_conversion', $converted, $value, $this );
	}
}
