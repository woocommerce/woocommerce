<?php
/**
 * Abstract Order
 *
 * Handles generic order data and database interaction which is extended by both
 * WC_Order (regular orders) and WC_Order_Refund (refunds are negative orders).
 *
 * @class       WC_Abstract_Order
 * @version     3.0.0
 * @package     WooCommerce\Classes
 */

use Automattic\WooCommerce\Caches\OrderCache;
use Automattic\WooCommerce\Enums\OrderItemType;
use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Enums\ProductTaxStatus;
use Automattic\WooCommerce\Enums\ProductType;
use Automattic\WooCommerce\Enums\TaxBasedOn;
use Automattic\WooCommerce\Enums\TaxDisplayMode;
use Automattic\WooCommerce\Internal\CostOfGoodsSold\CogsAwareTrait;
use Automattic\WooCommerce\Internal\CostOfGoodsSold\OrderItemCostInputs;
use Automattic\WooCommerce\Internal\Customers\SearchService as CustomersSearchService;
use Automattic\WooCommerce\Internal\Orders\PaymentInfo;
use Automattic\WooCommerce\Internal\Tax\EnteredLinePrice;
use Automattic\WooCommerce\Internal\Tax\LineTaxCalculator;
use Automattic\WooCommerce\Internal\Tax\TaxRateDataStore;
use Automattic\WooCommerce\Proxies\LegacyProxy;
use Automattic\WooCommerce\Utilities\ArrayUtil;
use Automattic\WooCommerce\Utilities\NumberUtil;
use Automattic\WooCommerce\Utilities\OrderUtil;
use Automattic\WooCommerce\Utilities\StringUtil;

defined( 'ABSPATH' ) || exit;

require_once WC_ABSPATH . 'includes/legacy/abstract-wc-legacy-order.php';

/**
 * WC_Abstract_Order class.
 */
abstract class WC_Abstract_Order extends WC_Abstract_Legacy_Order {
	use WC_Item_Totals;
	use CogsAwareTrait;

	/**
	 * Whether set_coupon_discount_amounts() shares split lines' discounted tax between the coupons. True only while
	 * recalculate_coupons() runs it after the line discounts are set.
	 *
	 * @var bool
	 */
	private $shares_split_line_taxes = false;

	/**
	 * Whether an order item used to calculate sales totals could not be read.
	 *
	 * @since 11.6.0
	 * @var bool
	 */
	protected $item_read_failed = false;

	/**
	 * A missing refund prevents cost calculation but does not affect sales taxes or discounts.
	 *
	 * @since 11.6.0
	 * @var bool
	 */
	protected $refund_read_failed = false;

	/**
	 * Last explicit calculation on the order receiving added products, while the editor is tracking it.
	 *
	 * @var array|null
	 */
	private $added_item_calculation = null;

	/**
	 * Costs saved by extensions before the REST controller starts calculating totals.
	 *
	 * @var ArrayObject<int, array>|null
	 */
	private $rest_item_costs;

	/**
	 * Changes saved on separate copies, visible only while calculating costs.
	 *
	 * @var array
	 */
	private $saved_cost_fields = array();

	/**
	 * Snapshot for the current editor save. The original items and refunds stay fixed.
	 * 'calculated' follows saved copies by line ID, 'priced' records inputs by object.
	 * 'preserve_next' is consumed by one automatic pass. Explicit order costs set
	 * 'order_cost_set' and take precedence over a late 'line_repriced' notification.
	 *
	 * @var array|null
	 */
	private $original_cost_inputs = null;

	/**
	 * Product details to preserve only while automatically rebuilding the order cost.
	 * Explicit cost calculations from totals hooks still use current product costs.
	 *
	 * @var array|null
	 */
	protected $preserved_cost_inputs = null;

	/**
	 * Custom refund deductions waiting for the order cost filter to finish.
	 *
	 * @var array|null
	 */
	protected $calculated_refund_costs = null;

	/**
	 * Clone mode. A clone of an order keeps the meta IDs, so a cached copy does not insert its meta again.
	 *
	 * @var string
	 */
	protected $clone_mode = self::CLONE_MODE_CACHE;

	/**
	 * The exception that stopped the last save(), or null when the last save() wrote the order.
	 *
	 * @var Exception|null
	 */
	private $last_save_error = null;

	/**
	 * Order Data array. This is the core order data exposed in APIs since 3.0.0.
	 *
	 * Notes: cart_tax = cart_tax is the new name for the legacy 'order_tax'
	 * which is the tax for items only, not shipping.
	 *
	 * @since 3.0.0
	 * @var array
	 */
	protected $data = array(
		'parent_id'      => 0,
		'status'         => '',
		'currency'       => '',
		'version'        => '',
		'date_created'   => null,
		'date_modified'  => null,
		'discount_total' => 0,
		'discount_tax'   => 0,
		'shipping_total' => 0,
		'shipping_tax'   => 0,
		'cart_tax'       => 0,
		'total'          => 0,
		'total_tax'      => 0,
	);

	/**
	 * List of properties that were earlier managed by data store. However, since DataStore is a not a stored entity in itself, they used to store data in metadata of the data object.
	 * With custom tables, some of these are moved from metadata to their own columns, but existing code will still try to add them to metadata. This array is used to keep track of such properties.
	 *
	 * Only reason to add a property here is that you are moving properties from DataStore instance to data object. If you are adding a new property, consider adding it to to $data array instead.
	 *
	 * @var array
	 */
	protected $legacy_datastore_props = array(
		'_recorded_coupon_usage_counts',
	);

	/**
	 * Order items will be stored here, sometimes before they persist in the DB.
	 *
	 * @since 3.0.0
	 * @var array<string, array<\WC_Order_Item>>
	 */
	protected $items = array();

	/**
	 * Order items that need deleting are stored here.
	 *
	 * @since 3.0.0
	 * @var array<\WC_Order_Item>
	 */
	protected $items_to_delete = array();

	/**
	 * Monotonic counter used to build collision-free temporary array keys for
	 * not-yet-persisted items.
	 *
	 * Using count() is not safe for this: when items are removed and re-added before
	 * save(), the count repeats a previous value, so two distinct unsaved items
	 * map to the same 'new:<type><N>' key and the second silently overwrites the
	 * first (it is then lost on save()). A never-reused counter guarantees a
	 * unique key for every unsaved item for the lifetime of the object.
	 *
	 * @since 11.1.0
	 * @var int
	 */
	protected $temp_item_id_counter = 0;

	/**
	 * Whether the data store supports deferred item deletion.
	 *
	 * @var bool|null Null until first checked.
	 */
	private $data_store_supports_deferred_item_deletion = null;

	/**
	 * Bulk order item types scheduled for deletion on save().
	 *
	 * Populated by remove_order_items() with a specific item type and processed by
	 * save_items(), so that deletion happens atomically alongside persistence of any
	 * replacement items. Superseded by $bulk_delete_all_items_pending, which removes
	 * every item type.
	 *
	 * @since 11.0.0
	 * @var array<string>
	 */
	protected $item_types_to_bulk_delete = array();

	/**
	 * Item IDs captured for bulk delete by type.
	 *
	 * @since 11.1.0
	 * @var array<string, array<int>>
	 */
	protected $item_ids_to_bulk_delete_by_type = array();

	/**
	 * Whether every order item type should be deleted on the next save().
	 *
	 * Set by remove_order_items() when called with no type (so every item type
	 * should be removed). Processed and reset in save_items().
	 *
	 * @since 11.0.0
	 * @var bool
	 */
	protected $bulk_delete_all_items_pending = false;

	/**
	 * IDs of items captured when a full deferred removal is requested.
	 *
	 * @since 11.1.0
	 * @var array<int>
	 */
	protected $item_ids_to_bulk_delete = array();

	/**
	 * Stores meta in cache for future reads.
	 *
	 * A group must be set to to enable caching.
	 *
	 * @var string
	 */
	protected $cache_group = 'orders';

	/**
	 * Which data store to load.
	 *
	 * @var string
	 */
	protected $data_store_name = 'order';

	/**
	 * This is the name of this object type.
	 *
	 * @var string
	 */
	protected $object_type = 'order';

	/**
	 * Get the order if ID is passed, otherwise the order is new and empty.
	 * This class should NOT be instantiated, but the wc_get_order function or new WC_Order_Factory
	 * should be used. It is possible, but the aforementioned are preferred and are the only
	 * methods that will be maintained going forward.
	 *
	 * @param  int|object|WC_Order $order Order to read.
	 */
	public function __construct( $order = 0 ) {
		if ( $this->has_cogs() && $this->cogs_is_enabled() ) {
			$this->data['cogs_total_value'] = 0;
		}

		$this->data['prices_include_tax'] = wc_prices_include_tax();

		parent::__construct( $order );

		if ( is_numeric( $order ) && $order > 0 ) {
			$this->set_id( $order );
		} elseif ( $order instanceof self ) {
			$this->set_id( $order->get_id() );
		} elseif ( ! empty( $order->ID ) ) {
			$this->set_id( $order->ID );
		} else {
			$this->set_object_read( true );
		}

		$this->data_store = WC_Data_Store::load( $this->data_store_name );

		if ( $this->get_id() > 0 ) {
			$this->data_store->read( $this );
		}
	}

	/**
	 * Clone the order.
	 *
	 * Orders use cache mode. A cached copy keeps its meta IDs, so it does not insert its meta again on save.
	 * Each copy gets its own meta, item, and date objects, so a change to one copy does not reach the others.
	 *
	 * Eventually, Core should stop unsetting meta IDs in WC_Data::__clone() for every subclass, and make
	 * duplication an explicit operation. Duplicating an object does not need to hook into __clone().
	 *
	 * @since 7.6.0
	 */
	public function __clone() {
		parent::__clone();
		$this->original_cost_inputs   = null;
		$this->preserved_cost_inputs  = null;
		$this->added_item_calculation = null;
		$this->rest_item_costs        = null;
		$this->saved_cost_fields      = array();

		foreach ( $this->items as $group => $items ) {
			foreach ( $items as $key => $item ) {
				$mode = $item->get_clone_mode();
				$item->set_clone_mode( self::CLONE_MODE_CACHE );
				$copy = clone $item;
				$item->set_clone_mode( $mode );
				$copy->set_order( $this );
				$copy->set_clone_mode( $mode );
				$this->items[ $group ][ $key ] = $copy;
			}
		}
	}

	/**
	 * Get internal type.
	 *
	 * @return string
	 */
	public function get_type() {
		return 'shop_order';
	}

	/**
	 * Get all class data in array format.
	 *
	 * @since 3.0.0
	 * @return array
	 */
	public function get_data() {
		return array_merge(
			array(
				'id' => $this->get_id(),
			),
			$this->data,
			array(
				'meta_data'      => $this->get_meta_data(),
				'line_items'     => $this->get_items( 'line_item' ),
				'tax_lines'      => $this->get_items( 'tax' ),
				'shipping_lines' => $this->get_items( 'shipping' ),
				'fee_lines'      => $this->get_items( 'fee' ),
				'coupon_lines'   => $this->get_items( 'coupon' ),
			)
		);
	}

	/*
	|--------------------------------------------------------------------------
	| CRUD methods
	|--------------------------------------------------------------------------
	|
	| Methods which create, read, update and delete orders from the database.
	| Written in abstract fashion so that the way orders are stored can be
	| changed more easily in the future.
	|
	| A save method is included for convenience (chooses update or create based
	| on if the order exists yet).
	|
	*/

	/**
	 * Save data to the database.
	 *
	 * @since 3.0.0
	 * @return int order ID
	 */
	public function save() {
		if ( ! $this->data_store ) {
			return $this->get_id();
		}

		$persisted             = false;
		$this->last_save_error = null;

		if ( isset( $this->original_cost_inputs['before_save'] ) ) {
			$before_save = $this->original_cost_inputs['before_save'];
			unset( $this->original_cost_inputs['before_save'] );
		}

		try {
			/**
			 * Trigger action before saving to the DB. Allows you to adjust object props before save.
			 *
			 * @param WC_Data          $this The object being saved.
			 * @param WC_Data_Store_WP $data_store THe data store persisting the data.
			 */
			do_action( 'woocommerce_before_' . $this->object_type . '_object_save', $this, $this->data_store );

			// Include late line calculations without replacing an explicit order cost or pricing new products twice.
			if ( isset( $before_save ) && empty( $this->original_cost_inputs['order_cost_set'] ) && empty( $this->original_cost_inputs['failed'] )
				&& ( ! empty( $this->original_cost_inputs['line_repriced'] ) || $before_save['items'] !== $this->get_editor_item_inputs() ) ) {
				// The item snapshot and any inferred refund deductions belong to the original net cost.
				if ( $before_save['cost'] !== (float) $this->get_prop( 'cogs_total_value', 'edit' ) ) {
					$this->set_calculated_order_cost( $before_save['cost'] );
				}
				$this->rebuild_costs_from_items( true );
			}

			if ( null !== $this->original_cost_inputs ) {
				$this->finish_editor_cost_calculation();
			}

			if ( $this->get_id() ) {
				$this->data_store->update( $this );
			} else {
				$this->data_store->create( $this );
			}

			$this->save_items();

			$persisted = true;

			/**
			 * Trigger action after saving to the DB.
			 *
			 * @param WC_Data          $this The object being saved.
			 * @param WC_Data_Store_WP $data_store THe data store persisting the data.
			 */
			do_action( 'woocommerce_after_' . $this->object_type . '_object_save', $this, $this->data_store );

		} catch ( Exception $e ) {
			// A callback on the after-save action throwing doesn't mean the order wasn't saved.
			if ( ! $persisted ) {
				$this->last_save_error = $e;
			}

			$message_id = $this->get_id() ? $this->get_id() : __( '(no ID)', 'woocommerce' );
			$this->handle_exception(
				$e,
				wp_kses_post(
					sprintf(
						/* translators: 1: Order ID or "(no ID)" if not known. */
						__( 'Error saving order ID %1$s.', 'woocommerce' ),
						$message_id
					)
				)
			);
		}

		return $this->get_id();
	}

	/**
	 * Get the exception that stopped the last save(). save() logs that exception and does not throw it.
	 *
	 * @internal
	 * @since 11.2.2
	 * @return Exception|null The exception, or null when the last save() wrote the order.
	 */
	public function get_last_save_error(): ?Exception {
		return $this->last_save_error;
	}

	/**
	 * Delete the order, set its ID to 0, and return result.
	 *
	 * @since 11.5.0 Returns false when the order has no ID, for example after a previous delete() call.
	 *
	 * @param  bool $force_delete Should the order be deleted permanently.
	 * @return bool result
	 */
	public function delete( $force_delete = false ) {
		if ( ! $this->get_id() ) {
			return false;
		}

		return parent::delete( $force_delete );
	}

	/**
	 * Log an error about this order is exception is encountered.
	 *
	 * @param Exception $e Exception object.
	 * @param string    $message Message regarding exception thrown.
	 * @since 3.7.0
	 * @return void
	 */
	protected function handle_exception( $e, $message = 'Error' ) {
		wc_get_logger()->error(
			$message,
			array(
				'order' => $this,
				'error' => $e,
			)
		);
	}

	/**
	 * Deletes items in bulk if the data store supports it, otherwise deletes them one by one.
	 *
	 * @param array<int> $item_ids IDs of the items to delete.
	 * @return void
	 */
	private function delete_items_by_ids( array $item_ids ): void {
		/**
		 * Data store wrapper.
		 *
		 * @var WC_Data_Store $data_store
		 */
		$data_store = $this->data_store;

		if ( $data_store->has_callable( 'delete_items_by_ids' ) ) {
			$data_store->delete_items_by_ids( $this, $item_ids );
		} else {
			// Custom data stores may not support bulk deletion by IDs, so delete the snapshotted items individually
			// so that items added *after* remove_order_items() are preserved.
			foreach ( array_unique( $item_ids ) as $item_id ) {
				$item = WC_Order_Factory::get_order_item( $item_id );

				if ( $item && $this->get_id() === $item->get_order_id() ) {
					$item->delete();
				}
			}
		}
	}

	/**
	 * Determine whether the data store supports deferred item deletion.
	 *
	 * @return bool
	 */
	private function data_store_supports_deferred_item_deletion(): bool {
		if ( null !== $this->data_store_supports_deferred_item_deletion ) {
			return $this->data_store_supports_deferred_item_deletion;
		}

		/**
		 * Data store wrapper.
		 *
		 * @var WC_Data_Store $data_store
		 */
		$data_store = $this->data_store;

		if ( ! $data_store->has_callable( 'delete_items' ) ) {
			$this->data_store_supports_deferred_item_deletion = true;
			return true;
		}

		$data_store_class = $data_store->get_current_class_name();
		$is_cpt_store     = is_a( $data_store_class, Abstract_WC_Order_Data_Store_CPT::class, true );

		if ( ! $is_cpt_store ) {
			// Standalone data stores opt in to deferred deletion by providing this optional method.
			$this->data_store_supports_deferred_item_deletion = $data_store->has_callable( 'delete_items_by_ids' );
			return $this->data_store_supports_deferred_item_deletion;
		}

		$delete_items_method = new ReflectionMethod( $data_store_class, 'delete_items' );
		if ( Abstract_WC_Order_Data_Store_CPT::class === $delete_items_method->getDeclaringClass()->getName() ) {
			$this->data_store_supports_deferred_item_deletion = true;
			return true;
		}

		if ( ! $data_store->has_callable( 'delete_items_by_ids' ) ) {
			$this->data_store_supports_deferred_item_deletion = false;
			return false;
		}

		$delete_items_by_ids_method = new ReflectionMethod( $data_store_class, 'delete_items_by_ids' );

		$this->data_store_supports_deferred_item_deletion = Abstract_WC_Order_Data_Store_CPT::class !== $delete_items_by_ids_method->getDeclaringClass()->getName();
		return $this->data_store_supports_deferred_item_deletion;
	}

	/**
	 * Get IDs of items currently persisted for this order.
	 *
	 * @param string|null $type Item type, or null for every registered item type.
	 * @return array<int>
	 */
	private function get_persisted_item_ids( $type = null ): array {
		/**
		 * Data store wrapper.
		 *
		 * @var WC_Data_Store $data_store
		 */
		$data_store = $this->data_store;

		if ( $data_store->has_callable( 'get_item_ids' ) ) {
			$item_ids = $data_store->get_item_ids( $this, $type );

			return array_values(
				array_unique(
					array_filter(
						array_map( 'intval', (array) $item_ids ),
						static fn( $item_id ) => $item_id > 0
					)
				)
			);
		}

		$types = null === $type
			? array_keys( $this->get_item_types_to_group() )
			: array( $type );

		$item_ids = array();
		foreach ( $types as $item_type ) {
			if ( ! is_string( $item_type ) || '' === $item_type ) {
				continue;
			}

			// @phpstan-ignore-next-line -- Required order data store method forwarded by WC_Data_Store::__call().
			$items = $this->data_store->read_items( $this, $item_type );
			foreach ( (array) $items as $item ) {
				if ( ! $item instanceof WC_Order_Item ) {
					continue;
				}
				$item_id = absint( $item->get_id() );

				if ( $item_id && $this->get_id() === (int) $item->get_order_id() ) {
					$item_ids[] = $item_id;
				}
			}
		}

		return array_values( array_unique( $item_ids ) );
	}

	/**
	 * Save all order items which are part of this order.
	 *
	 * @return void
	 */
	protected function save_items() {
		$items_changed = false;

		if ( $this->bulk_delete_all_items_pending ) {
			$this->delete_items_by_ids( $this->item_ids_to_bulk_delete );
			$this->bulk_delete_all_items_pending   = false;
			$this->item_ids_to_bulk_delete_by_type = array();
			$this->item_ids_to_bulk_delete         = array();
			$this->item_types_to_bulk_delete       = array();
			$items_changed                         = true;

			/**
			 * Trigger action after removing all order line items from the database.
			 *
			 * @param  WC_Order  $this  The current order object.
			 * @param  string|null $type Order item type. Default null.
			 *
			 * @since 7.8.0
			 */
			do_action( 'woocommerce_removed_order_items', $this, null );
		} elseif ( ! empty( $this->item_types_to_bulk_delete ) ) {
			// Drain the queue one type at a time, dropping each entry only after item deletion succeeds.
			// If a delete or hook callback throws, save()'s catch handles it and any types that have not
			// yet been processed remain queued for the next save() rather than being silently lost.
			foreach ( array_values( array_unique( $this->item_types_to_bulk_delete ) ) as $type ) {
				$item_ids = $this->item_ids_to_bulk_delete_by_type[ $type ] ?? array();
				$this->delete_items_by_ids( $item_ids );
				unset( $this->item_ids_to_bulk_delete_by_type[ $type ] );
				$items_changed                   = true;
				$this->item_types_to_bulk_delete = array_values(
					array_filter(
						$this->item_types_to_bulk_delete,
						static function ( $pending ) use ( $type ) {
							return $pending !== $type;
						}
					)
				);

				/**
				 * This action is documented above.
				 *
				 * @since 7.8.0
				 */
				do_action( 'woocommerce_removed_order_items', $this, $type );
			}//end foreach
		}//end if

		foreach ( $this->items_to_delete as $item ) {
			$item->delete();
			$items_changed = true;
		}
		$this->items_to_delete = array();

		// Add/save items.
		foreach ( $this->items as $item_group => $items ) {
			if ( is_array( $items ) ) {
				$items = array_filter( $items );
				foreach ( $items as $item_key => $item ) {
					$item->set_order_id( $this->get_id() );

					// Refund items do not retain their parent for get_order(). Reuse it for the cost check only.
					$item_id = $this instanceof WC_Order_Refund && $item instanceof WC_Order_Item
						? $item->with_editor_order( $this, array( $item, 'save' ) )
						: $item->save();

					// If ID changed (new item saved to DB)...
					if ( $item_id !== $item_key ) {
						$this->items[ $item_group ][ $item_id ] = $item;

						unset( $this->items[ $item_group ][ $item_key ] );

						$items_changed = true;
					}
				}
			}
		}

		if ( $items_changed ) {
			wp_cache_delete( 'order-needs-processing-' . $this->get_id(), 'orders' );

			// Invalidate the order cache to prevent stale item data.
			// This fixes a race condition where get_items() may have been called
			// before items were saved, caching empty items arrays.
			// See https://github.com/woocommerce/woocommerce/issues/62173.
			if ( OrderUtil::orders_cache_usage_is_enabled() ) {
				wc_get_container()->get( OrderCache::class )->remove( $this->get_id() );
			}
		}
	}

	/*
	|--------------------------------------------------------------------------
	| Getters
	|--------------------------------------------------------------------------
	*/

	/**
	 * Get parent order ID.
	 *
	 * @since 3.0.0
	 * @param  string $context View or edit context.
	 * @return integer
	 */
	public function get_parent_id( $context = 'view' ) {
		return $this->get_prop( 'parent_id', $context );
	}

	/**
	 * Gets order currency.
	 *
	 * @param  string $context View or edit context.
	 * @return string
	 */
	public function get_currency( $context = 'view' ) {
		return $this->get_prop( 'currency', $context );
	}

	/**
	 * Get order_version.
	 *
	 * @param  string $context View or edit context.
	 * @return string
	 */
	public function get_version( $context = 'view' ) {
		return $this->get_prop( 'version', $context );
	}

	/**
	 * Get prices_include_tax.
	 *
	 * @param  string $context View or edit context.
	 * @return bool
	 */
	public function get_prices_include_tax( $context = 'view' ) {
		return $this->get_prop( 'prices_include_tax', $context );
	}

	/**
	 * Get date_created.
	 *
	 * @param  string $context View or edit context.
	 * @return WC_DateTime|NULL object if the date is set or null if there is no date.
	 */
	public function get_date_created( $context = 'view' ) {
		return $this->get_prop( 'date_created', $context );
	}

	/**
	 * Get date_modified.
	 *
	 * @param  string $context View or edit context.
	 * @return WC_DateTime|NULL object if the date is set or null if there is no date.
	 */
	public function get_date_modified( $context = 'view' ) {
		return $this->get_prop( 'date_modified', $context );
	}

	/**
	 * Get date_modified.
	 *
	 * @param  string $context View or edit context.
	 * @return WC_DateTime|NULL object if the date is set or null if there is no date.
	 */
	public function get_date_paid( $context = 'view' ) {
		return $this->get_prop( 'date_paid', $context );
	}

	/**
	 * Get date_modified.
	 *
	 * @param  string $context View or edit context.
	 * @return WC_DateTime|NULL object if the date is set or null if there is no date.
	 */
	public function get_date_completed( $context = 'view' ) {
		return $this->get_prop( 'date_completed', $context );
	}


	/**
	 * Return the order statuses without wc- internal prefix.
	 *
	 * @param  string $context View or edit context.
	 * @return string
	 */
	public function get_status( $context = 'view' ) {
		$status = $this->get_prop( 'status', $context );

		if ( empty( $status ) && 'view' === $context ) {
			/**
			 * In view context, return the default status if no status has been set.
			 *
			 * @since 3.0.0
			 *
			 * @param string $status Default status.
			 */
			$status = apply_filters( 'woocommerce_default_order_status', OrderStatus::PENDING );
		}
		return $status;
	}

	/**
	 * Get discount_total.
	 *
	 * @param  string $context View or edit context.
	 * @return string
	 */
	public function get_discount_total( $context = 'view' ) {
		return $this->get_prop( 'discount_total', $context );
	}

	/**
	 * Get discount_tax.
	 *
	 * @param  string $context View or edit context.
	 * @return string
	 */
	public function get_discount_tax( $context = 'view' ) {
		return $this->get_prop( 'discount_tax', $context );
	}

	/**
	 * Get shipping_total.
	 *
	 * @param  string $context View or edit context.
	 * @return string
	 */
	public function get_shipping_total( $context = 'view' ) {
		return $this->get_prop( 'shipping_total', $context );
	}

	/**
	 * Get shipping_tax.
	 *
	 * @param  string $context View or edit context.
	 * @return string
	 */
	public function get_shipping_tax( $context = 'view' ) {
		return $this->get_prop( 'shipping_tax', $context );
	}

	/**
	 * Gets cart tax amount.
	 *
	 * @param  string $context View or edit context.
	 * @return float
	 */
	public function get_cart_tax( $context = 'view' ) {
		return $this->get_prop( 'cart_tax', $context );
	}

	/**
	 * Gets order grand total including taxes, shipping cost, fees, and coupon discounts. Used in gateways.
	 *
	 * @param  string $context View or edit context.
	 * @return float
	 */
	public function get_total( $context = 'view' ) {
		return $this->get_prop( 'total', $context );
	}

	/**
	 * Get total tax amount. Alias for get_order_tax().
	 *
	 * @param  string $context View or edit context.
	 * @return float
	 */
	public function get_total_tax( $context = 'view' ) {
		return $this->get_prop( 'total_tax', $context );
	}

	/*
	|--------------------------------------------------------------------------
	| Non-CRUD Getters
	|--------------------------------------------------------------------------
	*/

	/**
	 * Gets the total discount amount.
	 *
	 * @param  bool $ex_tax Show discount excl any tax.
	 * @return float
	 */
	public function get_total_discount( $ex_tax = true ) {
		if ( $ex_tax ) {
			$total_discount = (float) $this->get_discount_total();
		} else {
			$total_discount = (float) $this->get_discount_total() + (float) $this->get_discount_tax();
		}
		return apply_filters( 'woocommerce_order_get_total_discount', NumberUtil::round( $total_discount, WC_ROUNDING_PRECISION ), $this );
	}

	/**
	 * Gets order subtotal. Order subtotal is the price of all items excluding taxes, fees, shipping cost, and coupon discounts.
	 * If sale price is set on an item, the subtotal will include this sale discount. E.g. a product with a regular
	 * price of $100 bought at a 50% discount will represent $50 of the subtotal for the order.
	 *
	 * @return float
	 */
	public function get_subtotal() {
		$subtotal = NumberUtil::round( $this->get_cart_subtotal_for_order(), wc_get_price_decimals() );
		return apply_filters( 'woocommerce_order_get_subtotal', (float) $subtotal, $this );
	}

	/**
	 * Get taxes, merged by code, formatted ready for output.
	 *
	 * @return array
	 */
	public function get_tax_totals() {
		$tax_totals = array();

		foreach ( $this->get_items( 'tax' ) as $key => $tax ) {
			$code = $tax->get_rate_code();

			if ( ! isset( $tax_totals[ $code ] ) ) {
				$tax_totals[ $code ]         = new stdClass();
				$tax_totals[ $code ]->amount = 0;
			}

			$tax_totals[ $code ]->id               = $key;
			$tax_totals[ $code ]->rate_id          = $tax->get_rate_id();
			$tax_totals[ $code ]->is_compound      = $tax->is_compound();
			$tax_totals[ $code ]->label            = $tax->get_label();
			$tax_totals[ $code ]->amount          += (float) $tax->get_tax_total() + (float) $tax->get_shipping_tax_total();
			$tax_totals[ $code ]->formatted_amount = wc_price( $tax_totals[ $code ]->amount, array( 'currency' => $this->get_currency() ) );
		}

		if ( apply_filters( 'woocommerce_order_hide_zero_taxes', true ) ) {
			$amounts    = array_filter( wp_list_pluck( $tax_totals, 'amount' ) );
			$tax_totals = array_intersect_key( $tax_totals, $amounts );
		}

		return apply_filters( 'woocommerce_order_get_tax_totals', $tax_totals, $this );
	}

	/**
	 * Get all valid statuses for this order
	 *
	 * @since 3.0.0
	 * @return array Internal status keys e.g. 'wc-processing'
	 */
	protected function get_valid_statuses() {
		return array_keys( wc_get_order_statuses() );
	}

	/**
	 * Whether the order can have a status.
	 *
	 * @since 11.3.0
	 *
	 * @param string $status Status slug, with or without the `wc-` prefix.
	 * @return bool
	 */
	public function is_valid_status( string $status ): bool {
		return in_array( 'wc-' . OrderUtil::remove_status_prefix( $status ), $this->get_valid_statuses(), true );
	}

	/**
	 * Get user ID. Used by orders, not other order types like refunds.
	 *
	 * @param  string $context View or edit context.
	 * @return int
	 */
	public function get_user_id( $context = 'view' ) {
		return 0;
	}

	/**
	 * Get user. Used by orders, not other order types like refunds.
	 *
	 * @return WP_User|false
	 */
	public function get_user() {
		return false;
	}

	/**
	 * Gets information about whether coupon counts were updated.
	 *
	 * @param string $context What the value is for. Valid values are view and edit.
	 *
	 * @return bool True if coupon counts were updated, false otherwise.
	 */
	public function get_recorded_coupon_usage_counts( $context = 'view' ) {
		return wc_string_to_bool( $this->get_prop( 'recorded_coupon_usage_counts', $context ) );
	}

	/**
	 * Get basic order data in array format.
	 *
	 * @return array
	 */
	public function get_base_data() {
		return array_merge(
			array( 'id' => $this->get_id() ),
			$this->data
		);
	}

	/**
	 * Get info about the card used for payment in the order.
	 *
	 * @return array
	 */
	public function get_payment_card_info() {
		return PaymentInfo::get_card_info( $this );
	}

	/*
	|--------------------------------------------------------------------------
	| Setters
	|--------------------------------------------------------------------------
	|
	| Functions for setting order data. These should not update anything in the
	| database itself and should only change what is stored in the class
	| object. However, for backwards compatibility pre 3.0.0 some of these
	| setters may handle both.
	*/

	/**
	 * Set parent order ID.
	 *
	 * @since 3.0.0
	 * @param int $value Value to set.
	 * @return void
	 * @throws WC_Data_Exception Exception thrown if parent ID does not exist or is invalid.
	 */
	public function set_parent_id( $value ) {
		if ( $value && ( $value === $this->get_id() || ! wc_get_order( $value ) ) ) {
			$this->error( 'order_invalid_parent_id', __( 'Invalid parent ID', 'woocommerce' ) );
		}
		$this->set_prop( 'parent_id', absint( $value ) );
	}

	/**
	 * Set order status.
	 *
	 * @since 3.0.0
	 * @param string $new_status Status to change the order to. No internal wc- prefix is required.
	 * @return array details of change
	 */
	public function set_status( $new_status ) {
		$old_status = $this->get_status();
		$new_status = OrderUtil::remove_status_prefix( (string) $new_status );

		$status_exceptions = array( OrderStatus::AUTO_DRAFT, OrderStatus::TRASH );

		// If setting the status, ensure it's set to a valid status.
		if ( true === $this->object_read ) {
			// Only allow valid new status.
			if (
				! in_array( 'wc-' . $new_status, $this->get_valid_statuses(), true )
				&& ! in_array( $new_status, $status_exceptions, true )
			) {
				$new_status = OrderStatus::PENDING;
			}

			// If the status is changing from auto-draft or an unknown status (e.g. draft), assume it was pending for action usage.
			if (
				$old_status
				&& $old_status !== $new_status
				&& (
					OrderStatus::AUTO_DRAFT === $old_status
					|| (
						! in_array( 'wc-' . $old_status, $this->get_valid_statuses(), true )
						&& ! in_array( $old_status, $status_exceptions, true )
					)
				)
			) {
				$old_status = OrderStatus::PENDING;
			}
		}

		$this->set_prop( 'status', $new_status );

		return array(
			'from' => $old_status,
			'to'   => $new_status,
		);
	}

	/**
	 * Set order_version.
	 *
	 * @param string $value Value to set.
	 * @return void
	 * @throws WC_Data_Exception Exception may be thrown if value is invalid.
	 */
	public function set_version( $value ) {
		$this->set_prop( 'version', $value );
	}

	/**
	 * Set order_currency.
	 *
	 * @param string $value Value to set.
	 * @return void
	 * @throws WC_Data_Exception Exception may be thrown if value is invalid.
	 */
	public function set_currency( $value ) {
		if ( $value && ! in_array( $value, array_keys( get_woocommerce_currencies() ), true ) ) {
			$this->error( 'order_invalid_currency', __( 'Invalid currency code', 'woocommerce' ) );
		}
		$this->set_prop( 'currency', $value ? $value : get_woocommerce_currency() );
	}

	/**
	 * Set prices_include_tax.
	 *
	 * @param bool $value Value to set.
	 * @return void
	 * @throws WC_Data_Exception Exception may be thrown if value is invalid.
	 */
	public function set_prices_include_tax( $value ) {
		$this->set_prop( 'prices_include_tax', (bool) $value );
	}

	/**
	 * Set date_created.
	 *
	 * @param  string|integer|null $date UTC timestamp, or ISO 8601 DateTime. If the DateTime string has no timezone or offset, WordPress site timezone will be assumed. Null if there is no date.
	 * @return void
	 * @throws WC_Data_Exception Exception may be thrown if value is invalid.
	 */
	public function set_date_created( $date = null ) {
		$this->set_date_prop( 'date_created', $date );
	}

	/**
	 * Set date_modified.
	 *
	 * @param  string|integer|null $date UTC timestamp, or ISO 8601 DateTime. If the DateTime string has no timezone or offset, WordPress site timezone will be assumed. Null if there is no date.
	 * @return void
	 * @throws WC_Data_Exception Exception may be thrown if value is invalid.
	 */
	public function set_date_modified( $date = null ) {
		$this->set_date_prop( 'date_modified', $date );
	}

	/**
	 * Set discount_total.
	 *
	 * @param string $value Value to set.
	 * @return void
	 * @throws WC_Data_Exception Exception may be thrown if value is invalid.
	 */
	public function set_discount_total( $value ) {
		$this->set_prop( 'discount_total', wc_format_decimal( $value, false, true ) );
	}

	/**
	 * Set discount_tax.
	 *
	 * @param string $value Value to set.
	 * @return void
	 * @throws WC_Data_Exception Exception may be thrown if value is invalid.
	 */
	public function set_discount_tax( $value ) {
		$this->set_prop( 'discount_tax', wc_format_decimal( $value, false, true ) );
	}

	/**
	 * Set shipping_total.
	 *
	 * @param string|int|float $value Value to set.
	 * @return void
	 * @throws WC_Data_Exception Exception may be thrown if value is invalid.
	 */
	public function set_shipping_total( $value ) {
		$this->set_prop( 'shipping_total', wc_format_decimal( $value, false, true ) );
	}

	/**
	 * Set shipping_tax.
	 *
	 * @param string $value Value to set.
	 * @return void
	 * @throws WC_Data_Exception Exception may be thrown if value is invalid.
	 */
	public function set_shipping_tax( $value ) {
		$this->set_prop( 'shipping_tax', wc_format_decimal( $value, false, true ) );
		$this->set_total_tax( (float) $this->get_cart_tax() + (float) $this->get_shipping_tax() );
	}

	/**
	 * Set cart tax.
	 *
	 * @param string $value Value to set.
	 * @return void
	 * @throws WC_Data_Exception Exception may be thrown if value is invalid.
	 */
	public function set_cart_tax( $value ) {
		$this->set_prop( 'cart_tax', wc_format_decimal( $value, false, true ) );
		$this->set_total_tax( (float) $this->get_cart_tax() + (float) $this->get_shipping_tax() );
	}

	/**
	 * Sets order tax (sum of cart and shipping tax). Used internally only.
	 *
	 * @param string $value Value to set.
	 * @return void
	 * @throws WC_Data_Exception Exception may be thrown if value is invalid.
	 */
	protected function set_total_tax( $value ) {
		// We round here because this is a total entry, as opposed to line items in other setters.
		$this->set_prop( 'total_tax', wc_format_decimal( NumberUtil::round( $value, wc_get_price_decimals() ) ) );
	}

	/**
	 * Set total.
	 *
	 * @param string $value Value to set.
	 * @param string $deprecated Function used to set different totals based on this.
	 *
	 * @return bool|void
	 * @throws WC_Data_Exception Exception may be thrown if value is invalid.
	 */
	public function set_total( $value, $deprecated = '' ) {
		if ( $deprecated ) {
			wc_deprecated_argument( 'total_type', '3.0', 'Use dedicated total setter methods instead.' );
			return $this->legacy_set_total( $value, $deprecated );
		}

		if ( ! is_string( $value ) || 0 === strlen( $value ) ) {
			$value = (float) $value;
		}

		$this->set_prop( 'total', wc_format_decimal( $value, wc_get_price_decimals() ) );
	}

	/**
	 * Stores information about whether the coupon usage were counted.
	 *
	 * @param bool|string $value True if counted, false if not.
	 *
	 * @return void
	 */
	public function set_recorded_coupon_usage_counts( $value ) {
		$this->set_prop( 'recorded_coupon_usage_counts', wc_string_to_bool( $value ) );
	}

	/*
	|--------------------------------------------------------------------------
	| Order Item Handling
	|--------------------------------------------------------------------------
	|
	| Order items are used for products, taxes, shipping, and fees within
	| each order.
	*/

	/**
	 * Remove all line items (products, coupons, shipping, taxes) from the order.
	 *
	 * The items are cleared from the in-memory order immediately, but core data stores defer
	 * database deletion until the next call to save(). Custom stores overriding `delete_items()`
	 * without also overriding `delete_items_by_ids()` retain the historical synchronous behavior.
	 *
	 * @param string|null $type Order item type. Default null (remove every type).
	 * @throws Exception If persisted item IDs cannot be read or synchronous item deletion fails.
	 * @return void
	 */
	public function remove_order_items( $type = null ) {

		// Guard against extension code passing non-string values. Anything not
		// a string or null is ignored so it never reaches the deferred queue or
		// the data store. Surface the misuse so it's traceable rather than silent.
		if ( null !== $type && ! is_string( $type ) ) {
			wc_doing_it_wrong(
				__METHOD__,
				sprintf( esc_html( 'remove_order_items() expects a string item type or null; received %s.' ), esc_html( gettype( $type ) ) ),
				'11.0.0'
			);
			return;
		}

		/**
		 * Trigger action before removing all order line items. Allows you to track order items.
		 *
		 * @param  WC_Order  $this  The current order object.
		 * @param  string|null $type Order item type. Default null.
		 *
		 * @since 7.8.0
		 */
		do_action( 'woocommerce_remove_order_items', $this, $type );

		// Unsaved orders (id 0) have no persisted items — there's nothing to defer for deletion.
		$has_persisted_items  = $this->get_id() > 0;
		$delete_synchronously = ! $this->data_store_supports_deferred_item_deletion();

		if ( $delete_synchronously && $has_persisted_items ) {
			// @phpstan-ignore-next-line -- Required order data store method forwarded by WC_Data_Store::__call().
			$this->data_store->delete_items( $this, $type );
		}

		if ( ! empty( $type ) ) {
			if ( $has_persisted_items && ! $delete_synchronously ) {
				$item_ids = $this->get_persisted_item_ids( $type );

				if ( $this->bulk_delete_all_items_pending ) {
					$this->item_ids_to_bulk_delete = array_values(
						array_unique(
							array_merge( $this->item_ids_to_bulk_delete, $item_ids )
						)
					);
				} else {
					$this->item_types_to_bulk_delete[]              = $type;
					$this->item_ids_to_bulk_delete_by_type[ $type ] = array_values(
						array_unique(
							array_merge(
								$this->item_ids_to_bulk_delete_by_type[ $type ] ?? array(),
								$item_ids
							)
						)
					);
				}
			}

			$group = $this->type_to_group( $type );

			if ( $group ) {
				// Set to an empty array (rather than unset) so that subsequent get_items() calls
				// return the in-memory "removed" state without re-reading the still-present rows
				// from the data store.
				$this->items[ $group ] = array();
			}
		} else {
			if ( $has_persisted_items && ! $delete_synchronously ) {
				$item_ids = $this->get_persisted_item_ids();

				foreach ( $this->item_ids_to_bulk_delete_by_type as $typed_item_ids ) {
					$item_ids = array_merge( $item_ids, $typed_item_ids );
				}

				$this->bulk_delete_all_items_pending   = true;
				$this->item_ids_to_bulk_delete         = array_values(
					array_unique(
						array_merge( $this->item_ids_to_bulk_delete, $item_ids )
					)
				);
				$this->item_types_to_bulk_delete       = array();
				$this->item_ids_to_bulk_delete_by_type = array();
			}
			$type_to_group = $this->get_item_types_to_group();
			// Union with currently populated keys so any group already loaded into
			// $this->items (including by direct manipulation) is reset too. This
			// matches the historical "wipe everything" semantics that the original
			// $this->items = array() provided.
			$groups = array_unique(
				array_merge( array_values( $type_to_group ), array_keys( $this->items ) )
			);
			foreach ( $groups as $group ) {
				$this->items[ $group ] = array();
			}
		}

		if ( $delete_synchronously ) {
			/**
			 * This action is documented in save_items().
			 *
			 * @since 7.8.0
			 */
			do_action( 'woocommerce_removed_order_items', $this, $type );
		}
	}

	/**
	 * Convert a type to a types group.
	 *
	 * @param string $type type to lookup.
	 * @return string
	 */
	protected function type_to_group( $type ) {
		$type_to_group = $this->get_item_types_to_group();
		return $type_to_group[ $type ] ?? '';
	}

	/**
	 * Return the item type -> group mapping, after applying the
	 * woocommerce_order_type_to_group filter so extension-registered types are
	 * included.
	 *
	 * @since 11.0.0
	 * @return array<string, string>
	 */
	protected function get_item_types_to_group() {
		/**
		 * Filter the order item type -> group mapping.
		 *
		 * Allows extensions to register custom order item types so they participate
		 * in operations such as get_items() grouping and bulk in-memory clearing.
		 *
		 * @since 3.0.0
		 *
		 * @param array<string, string> $item_types_to_group The default mapping.
		 */
		return (array) apply_filters(
			'woocommerce_order_type_to_group',
			$this->item_types_to_group
		);
	}

	/**
	 * The order item types of Core, mapped to their groups. Extensions add types with the woocommerce_order_type_to_group filter.
	 *
	 * @since 11.5.0
	 * @var array<string, string>
	 */
	public const CORE_ITEM_TYPES_TO_GROUP = array(
		'line_item' => 'line_items',
		'tax'       => 'tax_lines',
		'shipping'  => 'shipping_lines',
		'fee'       => 'fee_lines',
		'coupon'    => 'coupon_lines',
	);

	/**
	 * Mappings of order item types to groups.
	 *
	 * @var array
	 */
	protected array $item_types_to_group = self::CORE_ITEM_TYPES_TO_GROUP;

	/**
	 * Return an array of items/products within this order.
	 *
	 * @param string|array $types Types of line items to get (array or string).
	 * @return WC_Order_Item[]
	 */
	public function get_items( $types = 'line_item' ) {
		$items = array();
		$types = array_filter( (array) $types );

		foreach ( $types as $type ) {
			$group = $this->type_to_group( $type );

			if ( $group ) {
				if ( ! isset( $this->items[ $group ] ) ) {
					$rows       = $this->data_store->read_items( $this, $type );
					$read_items = array_filter( $rows );
					if ( count( $rows ) !== count( $read_items ) ) {
						$this->item_read_failed = true;
					}
					unset( $rows );

					// Prime the product cache to ensure that methods such as needs_processing, get_downloadable_items, and has_downloadable_item run
					// on warm post meta caches for products. This addresses scenarios where the order object was not populated during a batch population.
					if ( 'line_item' === $type && ! empty( $read_items ) ) {
						$product_ids = array_map( static fn( $item ) => $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id(), $read_items );
						_prime_post_caches( array_unique( array_filter( $product_ids ) ) );
					}

					// Set the back-reference to the parent order on each loaded item.
					array_walk(
						$read_items,
						function ( $item ) {
							if ( $item instanceof WC_Order_Item ) {
								$item->set_order( $this );
								$this->track_added_item_cost( $item );
							}
						}
					);

					$this->items[ $group ] = $read_items;
				}
				// Don't use array_merge here because keys are numeric.
				$items = $items + $this->items[ $group ];
			}//end if
		}

		return apply_filters( 'woocommerce_order_get_items', $items, $this, $types );
	}

	/**
	 * Whether an item failed to load before the order's item filters ran.
	 *
	 * @internal
	 * @since 11.6.0
	 */
	public function has_item_read_error(): bool {
		return $this->item_read_failed || $this->refund_read_failed;
	}

	/**
	 * Return array of values for calculations.
	 *
	 * @param string $field Field name to return.
	 *
	 * @return array Array of values.
	 */
	protected function get_values_for_total( $field ) {
		$items = array_map(
			function ( $item ) use ( $field ) {
				return wc_add_number_precision( (float) $item[ $field ], false );
			},
			array_values( $this->get_items() )
		);
		return $items;
	}

	/**
	 * Return an array of coupons within this order.
	 *
	 * @since  3.7.0
	 * @return WC_Order_Item_Coupon[]
	 */
	public function get_coupons() {
		return $this->get_items( 'coupon' );
	}

	/**
	 * Return an array of fees within this order.
	 *
	 * @return WC_Order_item_Fee[]
	 */
	public function get_fees() {
		return $this->get_items( 'fee' );
	}

	/**
	 * Return an array of taxes within this order.
	 *
	 * @return WC_Order_Item_Tax[]
	 */
	public function get_taxes() {
		return $this->get_items( 'tax' );
	}

	/**
	 * Return an array of shipping costs within this order.
	 *
	 * @return WC_Order_Item_Shipping[]
	 */
	public function get_shipping_methods() {
		return $this->get_items( 'shipping' );
	}

	/**
	 * Gets formatted shipping method title.
	 *
	 * @return string
	 */
	public function get_shipping_method() {
		$names = array();
		foreach ( $this->get_shipping_methods() as $shipping_method ) {
			$names[] = $shipping_method->get_name();
		}
		return apply_filters( 'woocommerce_order_shipping_method', implode( ', ', $names ), $this );
	}

	/**
	 * Get used coupon codes only.
	 *
	 * @since 3.7.0
	 * @return array
	 */
	public function get_coupon_codes() {
		$coupon_codes = array();
		$coupons      = $this->get_items( 'coupon' );

		if ( $coupons ) {
			foreach ( $coupons as $coupon ) {
				$coupon_codes[] = $coupon->get_code();
			}
		}
		return $coupon_codes;
	}

	/**
	 * Gets the count of order items of a certain type.
	 *
	 * @param string $item_type Item type to lookup.
	 * @return int|string
	 */
	public function get_item_count( $item_type = '' ) {
		$items = $this->get_items( empty( $item_type ) ? 'line_item' : $item_type );
		$count = 0;

		foreach ( $items as $item ) {
			$count += $item->get_quantity();
		}

		return apply_filters( 'woocommerce_get_item_count', $count, $item_type, $this );
	}

	/**
	 * Get an order item object, based on its type.
	 *
	 * @since  3.0.0
	 * @param  int|string $item_id ID of item to get, or the temporary key of an unsaved item when $load_from_db is false.
	 * @param  bool       $load_from_db Prior to 3.2 this item was loaded direct from WC_Order_Factory, not this object. This param is here for backwards compatibility with that. If false, uses the local items variable instead.
	 * @return WC_Order_Item|false
	 */
	public function get_item( $item_id, $load_from_db = true ) {
		if ( $load_from_db ) {
			$item = WC_Order_Factory::get_order_item( $item_id );
			if ( ( $this->added_item_calculation || $this->original_cost_inputs || $this->rest_item_costs ) && $item instanceof WC_Order_Item && $item->get_order_id( 'edit' ) === $this->get_id()
				&& ( $item->has_cogs() || $item instanceof WC_Order_Item_Shipping || $item instanceof WC_Order_Item_Fee ) ) {
				if ( null !== $this->original_cost_inputs ) {
					$this->original_cost_inputs['calculated'] ??= new ArrayObject();
				}
				$costs = $this->tracked_item_costs();
				if ( $costs ) {
					$item->track_editor_item_costs( $costs, $this, $this->original_cost_inputs['submitted'][ $item->get_id() ]['meta'] ?? array() );
				}
			}
			return $item;
		}

		// Search for item id.
		if ( $this->items ) {
			foreach ( $this->items as $group => $items ) {
				if ( isset( $items[ $item_id ] ) ) {
					return $items[ $item_id ];
				}
			}
		}

		// Load all items of type and cache.
		$type = $this->data_store->get_order_item_type( $this, $item_id );

		if ( ! $type ) {
			return false;
		}

		$items = $this->get_items( $type );

		return ! empty( $items[ $item_id ] ) ? $items[ $item_id ] : false;
	}

	/**
	 * Get key for where a certain item type is stored in _items.
	 *
	 * @since  3.0.0
	 * @param  string $item object Order item (product, shipping, fee, coupon, tax).
	 * @return string
	 */
	protected function get_items_key( $item ) {
		if ( is_a( $item, 'WC_Order_Item_Product' ) ) {
			return 'line_items';
		} elseif ( is_a( $item, 'WC_Order_Item_Fee' ) ) {
			return 'fee_lines';
		} elseif ( is_a( $item, 'WC_Order_Item_Shipping' ) ) {
			return 'shipping_lines';
		} elseif ( is_a( $item, 'WC_Order_Item_Tax' ) ) {
			return 'tax_lines';
		} elseif ( is_a( $item, 'WC_Order_Item_Coupon' ) ) {
			return 'coupon_lines';
		}
		return apply_filters( 'woocommerce_get_items_key', '', $item );
	}

	/**
	 * Get the key an item is stored under in this order's items list.
	 *
	 * Unsaved items are stored under a temporary key such as 'new:fee_lines0' rather than their ID.
	 * Falls back to the item ID when the item isn't in the list, e.g. a filtered copy of a saved item.
	 *
	 * @param WC_Order_Item $item Order item.
	 * @return int|string
	 */
	private function get_stored_item_key( $item ) {
		$items_key = $this->get_items_key( $item );
		$item_key  = $items_key && isset( $this->items[ $items_key ] ) ? array_search( $item, $this->items[ $items_key ], true ) : false;

		return false === $item_key ? $item->get_id() : $item_key;
	}

	/**
	 * Remove item from the order.
	 *
	 * @param int|string $item_id Item ID, or the temporary key of an unsaved item, to delete.
	 * @return false|void
	 */
	public function remove_item( $item_id ) {
		$item      = $this->get_item( $item_id, false );
		$items_key = $item ? $this->get_items_key( $item ) : false;

		if ( ! $items_key ) {
			return false;
		}

		if ( ( $this->items[ $items_key ][ $item_id ] ?? null ) !== $item ) {
			$item_id = $this->get_stored_item_key( $item );
		}

		// Unset and remove later.
		$this->items_to_delete[] = $item;
		unset( $this->items[ $items_key ][ $item_id ] );
	}

	/**
	 * Adds an order item to this order. The order item will not persist until save.
	 *
	 * @since 3.0.0
	 * @param WC_Order_Item $item Order item object (product, shipping, fee, coupon, tax).
	 * @return false|void
	 */
	public function add_item( $item ) {
		$items_key = $this->get_items_key( $item );

		if ( ! $items_key ) {
			return false;
		}
		// Make sure existing items are loaded so we can append this new one.
		if ( ! isset( $this->items[ $items_key ] ) ) {
			$this->items[ $items_key ] = $this->get_items( $item->get_type() );
		}

		// A bundle can save its child before attaching it to the order.
		$this->track_added_item_cost( $item );
		$item instanceof WC_Order_Item ? $item->set_order( $this ) : $item->set_order_id( $this->get_id() );

		// Append new row with generated temporary ID.
		$item_id = $item->get_id();

		if ( $item_id ) {
			$this->items[ $items_key ][ $item_id ] = $item;

			// Scrub this item from deferred bulk deletion snapshots, in case it was removed and then re-added before save().
			$this->item_ids_to_bulk_delete = array_values(
				array_filter(
					$this->item_ids_to_bulk_delete,
					static fn( $deleted_item_id ) => $deleted_item_id !== $item_id
				)
			);

			foreach ( $this->item_ids_to_bulk_delete_by_type as $type => $item_ids ) {
				$this->item_ids_to_bulk_delete_by_type[ $type ] = array_values(
					array_filter(
						$item_ids,
						static fn( $deleted_item_id ) => $deleted_item_id !== $item_id
					)
				);
			}
		} else {
			$this->items[ $items_key ][ 'new:' . $items_key . $this->temp_item_id_counter++ ] = $item;
		}
	}

	/**
	 * Check and records coupon usage tentatively so that counts validation is correct. Display an error if coupon usage limit has been reached.
	 *
	 * If you are using this method, make sure to `release_held_coupons` in case an Exception is thrown.
	 *
	 * @throws Exception When not able to apply coupon.
	 *
	 * @param string $billing_email Billing email of order.
	 * @return void
	 */
	public function hold_applied_coupons( $billing_email ) {
		$held_keys          = array();
		$held_keys_for_user = array();
		$error              = null;

		try {
			foreach ( WC()->cart->get_applied_coupons() as $code ) {
				$coupon = new WC_Coupon( $code );
				if ( ! $coupon->get_data_store() ) {
					continue;
				}

				// Hold coupon for when global coupon usage limit is present.
				if ( 0 < $coupon->get_usage_limit() ) {
					$held_key = $this->hold_coupon( $coupon );
					if ( $held_key ) {
						$held_keys[ $coupon->get_id() ] = $held_key;
					}
				}

				// Hold coupon for when usage limit per customer is enabled.
				if ( 0 < $coupon->get_usage_limit_per_user() ) {

					if ( ! isset( $user_ids_and_emails ) ) {
						$user_alias          = get_current_user_id() ? wp_get_current_user()->ID : sanitize_email( $billing_email );
						$user_ids_and_emails = $this->get_billing_and_current_user_ids_and_aliases( $billing_email );
					}

					$coupon_data_store = $coupon->get_data_store();
					$coupon_aliases    = $user_ids_and_emails;
					if ( $coupon_data_store instanceof WC_Data_Store && $coupon_data_store->has_callable( 'add_recorded_user_ids_to_aliases' ) ) {
						$coupon_aliases = $coupon_data_store->add_recorded_user_ids_to_aliases( $coupon, $user_ids_and_emails );
					}
					$held_key_for_user = $this->hold_coupon_for_users( $coupon, $coupon_aliases, $user_alias );

					if ( $held_key_for_user ) {
						$held_keys_for_user[ $coupon->get_id() ] = $held_key_for_user;
					}
				}
			}
		} catch ( Exception $e ) {
			$error = $e;
		} finally {
			// Even in case of error, we will save keys for whatever coupons that were held so our data remains accurate.
			// We save them in bulk instead of one by one for performance reasons.
			if ( 0 < count( $held_keys_for_user ) || 0 < count( $held_keys ) ) {
				$this->get_data_store()->set_coupon_held_keys( $this, $held_keys, $held_keys_for_user );
			}
			if ( $error instanceof Exception ) {
				throw $error;
			}
		}
	}


	/**
	 * Hold coupon if a global usage limit is defined.
	 *
	 * @param WC_Coupon $coupon Coupon object.
	 *
	 * @return string    Meta key which indicates held coupon.
	 * @throws Exception When can't be held.
	 */
	private function hold_coupon( $coupon ) {
		$result = $coupon->get_data_store()->check_and_hold_coupon( $coupon );
		if ( false === $result ) {
			// translators: Actual coupon code.
			throw new Exception( sprintf( __( 'An unexpected error happened while applying the Coupon %s.', 'woocommerce' ), esc_html( $coupon->get_code() ) ) );
		} elseif ( 0 === $result ) {
			// translators: Actual coupon code.
			throw new Exception( sprintf( __( 'Coupon %s was used in another transaction during this checkout, and coupon usage limit is reached. Please remove the coupon and try again.', 'woocommerce' ), esc_html( $coupon->get_code() ) ) );
		}
		return $result;
	}

	/**
	 * Hold coupon if usage limit per customer is defined.
	 *
	 * @param WC_Coupon $coupon              Coupon object.
	 * @param array     $user_ids_and_emails Array of user Id and emails to check for usage limit.
	 * @param string    $user_alias          User ID or email to use to record current usage.
	 *
	 * @return string    Meta key which indicates held coupon.
	 * @throws Exception When coupon can't be held.
	 */
	private function hold_coupon_for_users( $coupon, $user_ids_and_emails, $user_alias ) {
		$result = $coupon->get_data_store()->check_and_hold_coupon_for_user( $coupon, $user_ids_and_emails, $user_alias );
		if ( false === $result ) {
			// translators: Actual coupon code.
			throw new Exception( sprintf( __( 'An unexpected error happened while applying the Coupon %s.', 'woocommerce' ), esc_html( $coupon->get_code() ) ) );
		} elseif ( 0 === $result ) {
			// translators: Actual coupon code.
			throw new Exception( sprintf( __( 'You have used this coupon %s in another transaction during this checkout, and coupon usage limit is reached. Please remove the coupon and try again.', 'woocommerce' ), esc_html( $coupon->get_code() ) ) );
		}
		return $result;
	}

	/**
	 * Helper method to get all aliases and IDs for current user and provided billing email.
	 *
	 * A logged in customer's uses and holds are recorded under their user ID, so the list includes the current
	 * user's ID and the ID of the account that owns each email.
	 *
	 * @param string $billing_email Billing email to look up for.
	 *
	 * @return array     Array of all aliases and IDs.
	 * @throws Exception When validation fails.
	 */
	private function get_billing_and_current_user_ids_and_aliases( $billing_email ): array {
		$emails   = array( $billing_email );
		$user_ids = array();
		if ( get_current_user_id() ) {
			$emails[]   = wp_get_current_user()->user_email;
			$user_ids[] = get_current_user_id();
		}
		$emails   = array_unique( array_map( 'strtolower', array_map( 'sanitize_email', $emails ) ) );
		$user_ids = array_merge( $user_ids, wc_get_container()->get( CustomersSearchService::class )->find_user_ids_by_billing_email_for_coupons_usage_lookup( $emails ) );

		foreach ( array_filter( $emails ) as $email ) {
			$user = get_user_by( 'email', $email );
			if ( $user ) {
				$user_ids[] = $user->ID;
			}
		}

		return array_merge( array_unique( array_map( 'intval', $user_ids ) ), $emails );
	}

	/**
	 * Apply a coupon to the order and recalculate totals.
	 *
	 * @since 3.2.0
	 * @param string|WC_Coupon $raw_coupon Coupon code or object.
	 * @return true|WP_Error True if applied, error if not.
	 */
	public function apply_coupon( $raw_coupon ) {
		if ( is_a( $raw_coupon, 'WC_Coupon' ) ) {
			$coupon = $raw_coupon;
		} elseif ( is_string( $raw_coupon ) ) {
			$code   = wc_format_coupon_code( $raw_coupon );
			$coupon = new WC_Coupon( $code );

			if ( ! wc_is_same_coupon( $coupon->get_code(), $code ) ) {
				return new WP_Error( 'invalid_coupon', __( 'Invalid coupon code', 'woocommerce' ) );
			}
		} else {
			return new WP_Error( 'invalid_coupon', __( 'Invalid coupon', 'woocommerce' ) );
		}

		// Check to make sure coupon is not already applied.
		$applied_coupons = $this->get_items( 'coupon' );
		foreach ( $applied_coupons as $applied_coupon ) {
			if ( wc_is_same_coupon( $applied_coupon->get_code(), $coupon->get_code() ) ) {
				return new WP_Error(
					'invalid_coupon',
					sprintf(
						/* translators: %s: coupon code */
						esc_html__( 'Coupon code "%s" already applied!', 'woocommerce' ),
						esc_html( $coupon->get_code() )
					)
				);
			}
		}

		$discounts = new WC_Discounts( $this );
		$applied   = $discounts->apply_coupon( $coupon );

		if ( is_wp_error( $applied ) ) {
			return $applied;
		}

		$data_store = $coupon->get_data_store();

		// Check specific for guest checkouts here as well since WC_Cart handles that separately in check_customer_coupons.
		// Order types without a customer ID are treated as guests.
		$customer_id = is_callable( array( $this, 'get_customer_id' ) ) ? $this->get_customer_id() : 0;
		if ( $data_store && 0 === $customer_id && is_callable( array( $this, 'get_billing_email' ) ) ) {
			$usage_count = $data_store->get_usage_by_email( $coupon, $this->get_billing_email() );
			if ( 0 < $coupon->get_usage_limit_per_user() && $usage_count >= $coupon->get_usage_limit_per_user() ) {
				return new WP_Error(
					'invalid_coupon',
					$coupon->get_coupon_error( 106 ),
					array(
						'status' => 400,
					)
				);
			}
		}

		/**
		 * Action to signal that a coupon has been applied to an order.
		 *
		 * @param  WC_Coupon $coupon The applied coupon object.
		 * @param  WC_Order  $order  The current order object.
		 *
		 * @since 7.3
		 */
		do_action( 'woocommerce_order_applied_coupon', $coupon, $this );

		$this->set_coupon_discount_amounts( $discounts );
		/**
		 * Data store wrapper.
		 *
		 * @var WC_Data_Store $order_data_store
		 */
		$order_data_store = $this->get_data_store();
		// Read before the save: when the save itself records the usage, the status hook has already counted this coupon.
		$recorded_before_save = $order_data_store->has_callable( 'get_recorded_coupon_usage_counts' ) && $order_data_store->get_recorded_coupon_usage_counts( $this );

		$this->save();

		// Recalculate totals and taxes.
		$this->recalculate_coupons();

		// Record usage so counts and validation is correct.
		$used_by = $this->get_user_id();

		if ( ! $used_by && is_callable( array( $this, 'get_billing_email' ) ) ) {
			$used_by = $this->get_billing_email();
		}

		if ( $recorded_before_save && $order_data_store->has_callable( 'get_recorded_coupon_usage_counts' ) && $order_data_store->get_recorded_coupon_usage_counts( $this ) ) {
			$coupon->increase_usage_count( $used_by, $this instanceof WC_Order ? $this : null );
			if ( $coupon->get_id() ) {
				$this->save_coupon_usage_identities( array( $coupon->get_id() => $used_by ) + $this->get_coupon_usage_identities() );
			}
		}

		wc_update_coupon_usage_counts( $this->get_id() );

		return true;
	}

	/**
	 * Apply a coupon treating manually edited line item totals as the pre-discount price.
	 *
	 * When the order has no coupons yet, line items whose total differs from their subtotal
	 * adopt that total as the new subtotal, so the discount is calculated from the edited
	 * price and recalculations keep the manual adjustment. On failure the original subtotals
	 * are restored. Call this only where a subtotal/total difference is meant to be treated
	 * as a manual edit, such as the admin order editor; otherwise use apply_coupon().
	 *
	 * @since 11.2.0
	 * @param string|WC_Coupon $raw_coupon Coupon code or object.
	 * @return true|WP_Error True if applied, error if not.
	 */
	public function apply_coupon_using_edited_totals( $raw_coupon ) {
		// With coupons already applied the subtotal/total difference also contains their
		// discounts and the manual portion cannot be separated out, so it is left alone.
		$original_subtotals = empty( $this->get_items( 'coupon' ) ) ? $this->sync_subtotals_with_manually_edited_totals() : array();

		$applied = $this->apply_coupon( $raw_coupon );

		if ( is_wp_error( $applied ) ) {
			$this->restore_item_subtotals( $original_subtotals );
		}

		return $applied;
	}

	/**
	 * Sync the subtotal of line items whose total was manually edited, adopting the edited
	 * total as the new pre-discount price that discounts are calculated from.
	 *
	 * Only called when the order has no coupons applied, since applied coupons make the
	 * subtotal/total difference ambiguous (coupon discount vs manual adjustment).
	 *
	 * @return array Original tax and subtotal values of the changed items, keyed by item ID.
	 */
	private function sync_subtotals_with_manually_edited_totals() {
		$original_subtotals = array();

		foreach ( $this->get_items() as $item_id => $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}

			if ( (float) $item->get_subtotal( 'edit' ) === (float) $item->get_total( 'edit' ) && (float) $item->get_subtotal_tax( 'edit' ) === (float) $item->get_total_tax( 'edit' ) ) {
				continue;
			}

			$taxes = $item->get_taxes( 'edit' );

			$original_subtotals[ $item_id ] = array(
				'subtotal'     => $item->get_subtotal( 'edit' ),
				'subtotal_tax' => $item->get_subtotal_tax( 'edit' ),
				'total_tax'    => $item->get_total_tax( 'edit' ),
				'taxes'        => $taxes,
			);

			$item->set_subtotal( $item->get_total( 'edit' ) );

			// set_taxes() keeps the per-rate tax array and the subtotal_tax/total_tax totals in
			// sync, so consumers see the same value whichever one they read. It is skipped when
			// there is no per-rate data, since it would then zero out the stored tax totals.
			if ( ! empty( $taxes['total'] ) ) {
				$taxes['subtotal'] = $taxes['total'];
				$item->set_taxes( $taxes );
			} else {
				$item->set_subtotal_tax( $item->get_total_tax( 'edit' ) );
			}
		}

		return $original_subtotals;
	}

	/**
	 * Restore item subtotals changed by sync_subtotals_with_manually_edited_totals(), so
	 * that a failed coupon application leaves the in-memory order unchanged.
	 *
	 * @param array $original_subtotals Original tax and subtotal values, keyed by item ID.
	 * @return void
	 */
	private function restore_item_subtotals( array $original_subtotals ) {
		foreach ( $original_subtotals as $item_id => $original ) {
			$item = $this->get_item( $item_id, false );

			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}

			// Restoring the per-rate taxes recomputes both tax totals, so it runs before the
			// stored totals are put back.
			if ( ! empty( $original['taxes']['total'] ) ) {
				$item->set_taxes( $original['taxes'] );
			}

			$item->set_subtotal( $original['subtotal'] );
			$item->set_subtotal_tax( $original['subtotal_tax'] );
			$item->set_total_tax( $original['total_tax'] );
		}
	}

	/**
	 * Remove a coupon from the order and recalculate totals.
	 *
	 * Coupons affect line item totals, but there is no relationship between
	 * coupon and line total, so to remove a coupon we need to work from the
	 * line subtotal (price before discount) and re-apply all coupons in this
	 * order.
	 *
	 * Manual discounts are not affected; those are separate and do not affect
	 * stored line totals.
	 *
	 * @since 3.2.0
	 * @since 7.6.0 Returns a boolean indicating success.
	 *
	 * @param  string $code Coupon code.
	 * @return bool TRUE if coupon was removed, FALSE otherwise.
	 */
	public function remove_coupon( $code ) {
		$coupons = $this->get_items( 'coupon' );
		/**
		 * Data store wrapper.
		 *
		 * @var WC_Data_Store $order_data_store
		 */
		$order_data_store = $this->get_data_store();
		$has_recorded     = $order_data_store->has_callable( 'get_recorded_coupon_usage_counts' ) && $order_data_store->get_recorded_coupon_usage_counts( $this );

		$used_by = $this->get_user_id();
		if ( ! $used_by && is_callable( array( $this, 'get_billing_email' ) ) ) {
			$used_by = $this->get_billing_email();
		}

		// Remove the coupon line.
		foreach ( $coupons as $coupon ) {
			if ( wc_is_same_coupon( $coupon->get_code(), $code ) ) {
				$item_key    = $this->get_stored_item_key( $coupon );
				$stored_item = $this->get_item( $item_key, false );
				$this->remove_item( $item_key );
				$coupon_object = new WC_Coupon( $code );

				if ( $has_recorded ) {
					$this->release_removed_coupon_usage( $stored_item, $coupon_object, $used_by );
				}

				$this->recalculate_coupons();

				/**
				 * Action hook fired when a coupon is removed from an order.
				 *
				 * @param  WC_Coupon $coupon_object The removed coupon object.
				 * @param  WC_Order  $order         The current order object.
				 *
				 * @since 10.8.0
				 */
				do_action( 'woocommerce_order_removed_coupon', $coupon_object, $this );

				return true;
			}
		}

		return false;
	}

	/**
	 * Delete the line of a removed coupon whose use the order counted, and give the use back if this call deleted it.
	 *
	 * @param WC_Order_Item|false $stored_item   Removed coupon line, as stored in this order.
	 * @param WC_Coupon           $coupon_object Removed coupon.
	 * @param int|string          $used_by       User ID or billing email to use when no identity was stored.
	 */
	private function release_removed_coupon_usage( $stored_item, WC_Coupon $coupon_object, $used_by ): void {
		// Read before the line is deleted: a cancellation running meanwhile deletes the identities.
		$identities     = $this->get_coupon_usage_identities();
		$gives_use_back = $this->delete_counted_coupon_line( $stored_item );

		// Null: another call deleted the line, or the delete failed and the use stays counted. Either way the counted flag is left alone.
		if ( null !== $gives_use_back ) {
			$this->clear_recorded_coupon_usage_without_coupons();
		}

		if ( $gives_use_back ) {
			$coupon_object->decrease_usage_count( $identities[ $coupon_object->get_id() ] ?? $used_by );
			unset( $identities[ $coupon_object->get_id() ] );
			$this->save_coupon_usage_identities( $identities );
		}
	}

	/**
	 * Delete the coupon line of an order that counted its use, and tell whether this call should give the use back.
	 *
	 * Only the call that deleted the line gives the use back, and only while the stored order is still counted, so
	 * parallel removals and a parallel cancellation give it back at most once.
	 * If a cancellation, or a removal that empties the order, runs at the same moment, both can skip it and the count stays one too high.
	 *
	 * @param WC_Order_Item|false $stored_item Removed coupon line, as stored in this order.
	 * @return bool|null True if this call should give the coupon's use back, false if not, null if another call deleted the line or the delete failed.
	 */
	private function delete_counted_coupon_line( $stored_item ): ?bool {
		if ( ! $stored_item instanceof WC_Order_Item_Coupon || ! $stored_item->get_id() ) {
			return true;
		}

		/**
		 * Data store wrapper.
		 *
		 * @var WC_Data_Store $item_data_store
		 */
		$item_data_store = $stored_item->get_data_store();
		$deleted         = $item_data_store->delete( $stored_item );
		if ( false === $deleted ) {
			// A database error. The delete that remove_item() queued runs again on save.
			return null;
		}

		// The row is gone, so the delete that remove_item() queued for save() must not run again.
		$stored_item->set_id( 0 );

		// No row deleted: another call deleted the line first. Item data stores that return nothing (custom or
		// overridden) cannot report it, so only the counted check below applies to them.
		if ( null !== $deleted && ! $deleted ) {
			return null;
		}

		/**
		 * Data store wrapper.
		 *
		 * @var WC_Data_Store $order_data_store
		 */
		$order_data_store = $this->get_data_store();
		if ( ! $order_data_store->has_callable( 'get_stored_recorded_coupon_usage_counts' ) ) {
			return true;
		}

		return $order_data_store->get_stored_recorded_coupon_usage_counts( $this );
	}

	/**
	 * Clear the counted flag when the order has no coupon left.
	 */
	private function clear_recorded_coupon_usage_without_coupons(): void {
		$remaining_codes = array_filter( $this->get_coupon_codes(), fn( $remaining_code ) => ! StringUtil::is_null_or_whitespace( $remaining_code ) );
		if ( ! $remaining_codes ) {
			// Mirror the stored flag into this instance so clearing it is tracked as a change and saved.
			$this->set_recorded_coupon_usage_counts( true );
			$this->set_recorded_coupon_usage_counts( false );
		}
	}

	/**
	 * Get the identity each coupon was counted under, keyed by coupon ID.
	 *
	 * Reads and writes go through a fresh order instance, like wc_update_coupon_usage_counts(), so this
	 * instance never holds a stale copy of the key.
	 *
	 * @return array
	 */
	private function get_coupon_usage_identities() {
		$order      = wc_get_order( $this->get_id() );
		$identities = $order ? $order->get_meta( '_coupon_usage_identities' ) : array();

		return is_array( $identities ) ? $identities : array();
	}

	/**
	 * Store the identity each coupon was counted under, or clear it when there are none.
	 *
	 * @param array $identities Identities keyed by coupon ID.
	 * @return void
	 */
	private function save_coupon_usage_identities( array $identities ) {
		$order = wc_get_order( $this->get_id() );
		if ( ! $order ) {
			return;
		}

		if ( $identities ) {
			$order->update_meta_data( '_coupon_usage_identities', $identities );
		} else {
			$order->delete_meta_data( '_coupon_usage_identities' );
		}
		$order->save_meta_data();
	}

	/**
	 * Apply all coupons in this order again to all line items.
	 * This method is public since WooCommerce 3.8.0.
	 *
	 * @since 3.2.0
	 * @return void
	 */
	public function recalculate_coupons() {
		// Totals calls made by coupon filters are explicit. Only the final call belongs to the editor.
		$editor = ! empty( $this->original_cost_inputs['reapply_coupons'] ) && empty( $this->original_cost_inputs['totals_started'] );
		if ( $editor ) {
			$this->original_cost_inputs['totals_started'] = true;
		}

		// Reset line item totals.
		foreach ( $this->get_items() as $item ) {
			$item->set_total( $item->get_subtotal() );
			$item->set_total_tax( $item->get_subtotal_tax() );

			// A line split from its entered price also resets its taxes by rate, so a removed coupon leaves no discount.
			if ( $item instanceof WC_Order_Item_Product && $item->meta_exists( EnteredLinePrice::META_KEY ) ) {
				$taxes = $item->get_taxes();
				$item->set_taxes(
					array(
						'subtotal' => $taxes['subtotal'],
						'total'    => $taxes['subtotal'],
					)
				);
			}
		}

		$discounts = new WC_Discounts( $this );

		foreach ( $this->get_items( 'coupon' ) as $coupon_item ) {
			$coupon_code = $coupon_item->get_code();
			$coupon_id   = wc_get_coupon_id_by_code( $coupon_code );

			// If we have a coupon ID (loaded via wc_get_coupon_id_by_code) we can simply load the new coupon object using the ID.
			if ( $coupon_id ) {
				$coupon_object = new WC_Coupon( $coupon_id );

			} else {

				// If we do not have a coupon ID (was it virtual? has it been deleted?) we must create a temporary coupon using what data we have stored during checkout.
				$coupon_object = $this->get_temporary_coupon( $coupon_item );
				$coupon_object->set_code( $coupon_code );
				$coupon_object->set_virtual( true );

				// If there is no coupon amount (maybe dynamic?), set it to the given **discount** amount so the coupon's same value is applied.
				if ( ! $coupon_object->get_amount() ) {

					// If the order originally had prices including tax, remove the discount + discount tax.
					if ( $this->get_prices_include_tax() ) {
						$coupon_object->set_amount( (float) $coupon_item->get_discount() + (float) $coupon_item->get_discount_tax() );
					} else {
						$coupon_object->set_amount( $coupon_item->get_discount() );
					}
					$coupon_object->set_discount_type( 'fixed_cart' );
				}
			}

			/**
			 * Allow developers to filter this coupon before it gets re-applied to the order.
			 *
			 * @since 3.2.0
			 */
			$coupon_object = apply_filters( 'woocommerce_order_recalculate_coupons_coupon_object', $coupon_object, $coupon_code, $coupon_item, $this );

			if ( $coupon_object ) {
				$discounts->apply_coupon( $coupon_object, false );
			}
		}

		// Line discounts first: a line split from its entered price gets its discounted tax there, which the coupons share.
		$this->set_item_discount_amounts( $discounts );
		$this->shares_split_line_taxes = true;

		try {
			$this->set_coupon_discount_amounts( $discounts );
		} finally {
			$this->shares_split_line_taxes = false;
		}

		// Recalculate totals and taxes.
		if ( ! empty( $this->original_cost_inputs['rest_coupons'] ) ) {
			// A cost filter on a new or edited line can use its discounted sales price.
			unset( $this->original_cost_inputs['priced'] );
			$this->original_cost_inputs['before_discount'] = (float) $this->get_prop( 'cogs_total_value', 'edit' );
		}
		if ( $editor || ! empty( $this->original_cost_inputs['rest_coupons'] ) ) {
			unset( $this->original_cost_inputs['totals_started'] );
		}
		$this->calculate_totals( true );
	}

	/**
	 * Get a coupon object populated from order line item metadata, to be used when reapplying coupons
	 * if the original coupon no longer exists.
	 *
	 * @since 8.7.0
	 *
	 * @param WC_Order_Item_Coupon $coupon_item The order item corresponding to the coupon to reapply.
	 * @returns WC_Coupon Coupon object populated from order line item metadata, or empty if no such metadata exists (should never happen).
	 */
	private function get_temporary_coupon( WC_Order_Item_Coupon $coupon_item ): WC_Coupon {
		$coupon_object = new WC_Coupon();

		// Since WooCommerce 8.7 a succinct 'coupon_info' line item meta entry is created
		// whenever a coupon is applied to an order. Previously a more verbose 'coupon_data' was created.

		$coupon_info = $coupon_item->get_meta( 'coupon_info', true );
		if ( $coupon_info ) {
			$coupon_object->set_short_info( $coupon_info );
			return $coupon_object;
		}

		$coupon_data = $coupon_item->get_meta( 'coupon_data', true );
		if ( $coupon_data ) {
			$coupon_object->set_props( (array) $coupon_data );
		}

		return $coupon_object;
	}

	/**
	 * After applying coupons via the WC_Discounts class, update line items.
	 *
	 * @since 3.2.0
	 * @param WC_Discounts $discounts Discounts class.
	 * @return void
	 */
	protected function set_item_discount_amounts( $discounts ) {
		$item_discounts = $discounts->get_discounts_by_item();
		$is_vat_exempt  = $this->is_vat_exempt();

		$tax_location = $this->get_tax_location();
		$tax_location = array( $tax_location['country'], $tax_location['state'], $tax_location['postcode'], $tax_location['city'] );

		$entered = wc_get_container()->get( EnteredLinePrice::class );

		if ( $item_discounts ) {
			foreach ( $item_discounts as $item_id => $amount ) {
				$item = $this->get_item( $item_id, false );

				if ( $item instanceof WC_Order_Item_Product && $item->meta_exists( EnteredLinePrice::META_KEY )
					&& $entered->apply_discount( $item, (float) $amount, $this->get_tax_rates( $item->get_tax_class(), $tax_location ), $is_vat_exempt ) ) {
					continue;
				}

				// If the prices include tax, discounts should be taken off the tax inclusive prices like in the cart.
				if ( ! $is_vat_exempt && $this->get_prices_include_tax() && wc_tax_enabled() && ProductTaxStatus::TAXABLE === $item->get_tax_status() ) {
					$taxes = WC_Tax::calc_tax( $amount, $this->get_tax_rates( $item->get_tax_class(), $tax_location ), true );

					// Use unrounded taxes so totals will be re-calculated accurately, like in cart.
					$amount = $amount - array_sum( $taxes );
				}

				$item->set_total( max( 0, $item->get_total() - $amount ) );
			}
		}
	}

	/**
	 * After applying coupons via the WC_Discounts class, update or create coupon items.
	 *
	 * @since 3.2.0
	 * @param WC_Discounts $discounts Discounts class.
	 * @return void
	 */
	protected function set_coupon_discount_amounts( $discounts ) {
		$coupons           = $this->get_items( 'coupon' );
		$coupon_code_to_id = wc_list_pluck( $coupons, 'get_id', 'get_code' );
		$all_discounts     = $discounts->get_discounts();
		$coupon_discounts  = $discounts->get_discounts_by_coupon();
		$is_vat_exempt     = $this->is_vat_exempt();

		$tax_location = $this->get_tax_location();
		$tax_location = array(
			$tax_location['country'],
			$tax_location['state'],
			$tax_location['postcode'],
			$tax_location['city'],
		);

		$split_taxes = $this->get_split_line_discount_taxes( $all_discounts );

		if ( $coupon_discounts ) {
			foreach ( $coupon_discounts as $coupon_code => $amount ) {
				// Reuse a coupon line that has no ID yet, so recalculating doesn't add a second line.
				$item_id       = isset( $coupon_code_to_id[ $coupon_code ] ) ? $coupon_code_to_id[ $coupon_code ] : 0;
				$unsaved_item  = $item_id ? null : $this->get_unsaved_coupon_item( $coupon_code );
				$reuse_unsaved = null !== $unsaved_item;

				if ( $item_id ) {
					$coupon_item = $this->get_item( $item_id, false );
				} else {
					$coupon_item = $unsaved_item;
					if ( ! $coupon_item ) {
						$coupon_item = new WC_Order_Item_Coupon();
						$coupon_item->set_code( $coupon_code );
					}

					// Store the coupon definition so recalculation still works if the coupon is deleted later.
					if ( ! $coupon_item->meta_exists( 'coupon_info' ) && ! $coupon_item->meta_exists( 'coupon_data' ) ) {
						$coupon = new WC_Coupon( wc_get_coupon_id_by_code( $coupon_code ) );
						$coupon_item->add_meta_data( 'coupon_info', $coupon->get_short_info() );
					}
				}

				$discount_tax = 0;

				// Work out how much tax has been removed as a result of the discount from this coupon.
				foreach ( $all_discounts[ $coupon_code ] as $item_id => $item_discount_amount ) {
					$item = $this->get_item( $item_id, false );

					if ( $is_vat_exempt || ProductTaxStatus::TAXABLE !== $item->get_tax_status() || ! wc_tax_enabled() ) {
						continue;
					}

					if ( isset( $split_taxes[ $item_id ][ $coupon_code ] ) ) {
						$taxes = $split_taxes[ $item_id ][ $coupon_code ];
					} else {
						$taxes = array_sum( WC_Tax::calc_tax( $item_discount_amount, $this->get_tax_rates( $item->get_tax_class(), $tax_location ), $this->get_prices_include_tax() ) );
						if ( 'yes' !== get_option( 'woocommerce_tax_round_at_subtotal' ) ) {
							$taxes = wc_round_tax_total( $taxes );
						}
					}

					$discount_tax += $taxes;

					if ( $this->get_prices_include_tax() ) {
						$amount = $amount - $taxes;
					}
				}

				$coupon_item->set_discount( $amount );
				$coupon_item->set_discount_tax( $discount_tax );

				if ( ! $reuse_unsaved ) {
					$this->add_item( $coupon_item );
				}
			}
		}
	}

	/**
	 * Share the discounted tax of each line split from its entered price between the coupons that discount it.
	 *
	 * A line's discounted tax is its subtotal tax less its total tax. Each coupon gets a share in proportion to its
	 * discount on the line, so the coupon lines add up to the line.
	 *
	 * @param array $all_discounts Discounts keyed by coupon code, then item ID.
	 * @return array Discounted tax keyed by item ID, then coupon code.
	 */
	private function get_split_line_discount_taxes( array $all_discounts ): array {
		if ( ! $this->shares_split_line_taxes || ! $this->get_prices_include_tax() || self::round_at_subtotal() ) {
			return array();
		}

		$entered    = wc_get_container()->get( EnteredLinePrice::class );
		$calculator = wc_get_container()->get( LineTaxCalculator::class );
		$by_item    = array();
		$shares     = array();
		$unit       = 10 ** wc_get_price_decimals();

		foreach ( $all_discounts as $coupon_code => $item_discounts ) {
			foreach ( $item_discounts as $item_id => $amount ) {
				$by_item[ $item_id ][ $coupon_code ] = (float) $amount;
			}
		}

		foreach ( $by_item as $item_id => $weights ) {
			$item = $this->get_item( $item_id, false );

			if ( ! $item instanceof WC_Order_Item_Product || ! $entered->is_split_line( $item ) ) {
				continue;
			}

			$taxes = $item->get_taxes( 'edit' );
			$tax   = (int) round( ( NumberUtil::array_sum( $taxes['subtotal'] ?? array() ) - NumberUtil::array_sum( $taxes['total'] ?? array() ) ) * $unit );

			$shares[ $item_id ] = array_map( fn( $share ) => $share / $unit, $calculator->share( $tax, $weights ) );
		}

		return $shares;
	}

	/**
	 * Find the unsaved coupon item for a code. A coupon line has no ID until the order is saved.
	 *
	 * @param string $coupon_code Coupon code.
	 * @return WC_Order_Item_Coupon|null
	 */
	private function get_unsaved_coupon_item( string $coupon_code ): ?WC_Order_Item_Coupon {
		foreach ( $this->get_items( 'coupon' ) as $coupon_item ) {
			if ( $coupon_item instanceof WC_Order_Item_Coupon && ! $coupon_item->get_id() && $coupon_item->get_code() === $coupon_code ) {
				return $coupon_item;
			}
		}

		return null;
	}

	/**
	 * Add a product line item to the order. This is the only line item type with
	 * its own method because it saves looking up order amounts (costs are added up for you).
	 *
	 * @param  WC_Product $product Product object.
	 * @param  int        $qty Quantity to add.
	 * @param  array      $args Args for the added product, including an optional tax location for its price.
	 * @return int
	 */
	public function add_product( $product, $qty = 1, $args = array() ) {
		$sets_amounts = isset( $args['subtotal'] ) || isset( $args['total'] ) || isset( $args['totals'] );

		if ( $product ) {
			$order = ArrayUtil::get_value_or_default( $args, 'order' );
			$total = wc_get_price_excluding_tax(
				$product,
				array(
					'qty'          => $qty,
					'order'        => $order,
					'tax_location' => ArrayUtil::get_value_or_default( $args, 'tax_location' ),
				)
			);

			$default_args = array(
				'name'         => $product->get_name(),
				'tax_class'    => $product->get_tax_class(),
				'product_id'   => $product->is_type( ProductType::VARIATION ) ? $product->get_parent_id() : $product->get_id(),
				'variation_id' => $product->is_type( ProductType::VARIATION ) ? $product->get_id() : 0,
				'variation'    => $product->is_type( ProductType::VARIATION ) ? $product->get_attributes() : array(),
				'subtotal'     => $total,
				'total'        => $total,
				'quantity'     => $qty,
			);
		} else {
			$default_args = array(
				'quantity' => $qty,
			);
		}

		$args = wp_parse_args( $args, $default_args );

		// BW compatibility with old args.
		if ( isset( $args['totals'] ) ) {
			foreach ( $args['totals'] as $key => $value ) {
				if ( 'tax' === $key ) {
					$args['total_tax'] = $value;
				} elseif ( 'tax_data' === $key ) {
					$args['taxes'] = $value;
				} else {
					$args[ $key ] = $value;
				}
			}
		}

		$item = wc_get_container()->get( LegacyProxy::class )->get_instance_of( WC_Order_Item_Product::class );
		$item->set_props( $args );
		$item->set_backorder_meta();

		// A line priced from the product is split from that price when the order's taxes are calculated.
		if ( $product instanceof WC_Product && ! $sets_amounts ) {
			wc_get_container()->get( EnteredLinePrice::class )->record_product_line( $item, $product, $this );
		}
		$item->set_order_id( $this->get_id() );
		$this->track_added_item_cost( $item );
		$item->save();
		$this->add_item( $item );
		wc_do_deprecated_action( 'woocommerce_order_add_product', array( $this->get_id(), $item->get_id(), $product, $qty, $args ), '3.0', 'woocommerce_new_order_item action instead' );
		wp_cache_delete( 'order-needs-processing-' . $this->get_id(), 'orders' );
		return $item->get_id();
	}

	/*
	|--------------------------------------------------------------------------
	| Payment Token Handling
	|--------------------------------------------------------------------------
	|
	| Payment tokens are hashes used to take payments by certain gateways.
	|
	*/

	/**
	 * Add a payment token to an order
	 *
	 * @since 2.6
	 * @param WC_Payment_Token $token Payment token object.
	 * @return boolean|int The new token ID or false if it failed.
	 */
	public function add_payment_token( $token ) {
		if ( empty( $token ) || ! ( $token instanceof WC_Payment_Token ) ) {
			return false;
		}

		$token_ids   = $this->data_store->get_payment_token_ids( $this );
		$token_ids[] = $token->get_id();
		$this->data_store->update_payment_token_ids( $this, $token_ids );

		do_action( 'woocommerce_payment_token_added_to_order', $this->get_id(), $token->get_id(), $token, $token_ids );
		return $token->get_id();
	}

	/**
	 * Returns a list of all payment tokens associated with the current order
	 *
	 * @since 2.6
	 * @return array An array of payment token objects
	 */
	public function get_payment_tokens() {
		return $this->data_store->get_payment_token_ids( $this );
	}

	/*
	|--------------------------------------------------------------------------
	| Calculations.
	|--------------------------------------------------------------------------
	|
	| These methods calculate order totals and taxes based on the current data.
	|
	*/

	/**
	 * Calculate shipping total.
	 *
	 * @since 2.2
	 * @return float
	 */
	public function calculate_shipping() {
		$shipping_total = 0;

		foreach ( $this->get_shipping_methods() as $shipping ) {
			$shipping_total += (float) $shipping->get_total();
		}

		$this->set_shipping_total( $shipping_total );
		$this->save();

		return $this->get_shipping_total();
	}

	/**
	 * Get all tax classes for items in the order.
	 *
	 * @since 2.6.3
	 * @return array
	 */
	public function get_items_tax_classes() {
		$found_tax_classes = array();

		foreach ( $this->get_items() as $item ) {
			if ( is_callable( array( $item, 'get_tax_status' ) ) && in_array( $item->get_tax_status(), array( ProductTaxStatus::TAXABLE, ProductTaxStatus::SHIPPING ), true ) ) {
				$found_tax_classes[] = $item->get_tax_class();
			}
		}

		return array_unique( $found_tax_classes );
	}

	/**
	 * Get tax location for this order.
	 *
	 * @since 3.2.0
	 * @param array $args array Override the location.
	 * @return array
	 */
	protected function get_tax_location( $args = array() ) {
		$tax_based_on = get_option( 'woocommerce_tax_based_on' );

		if ( TaxBasedOn::SHIPPING === $tax_based_on && ! $this->get_shipping_country() ) {
			$tax_based_on = TaxBasedOn::BILLING;
		}

		$args = wp_parse_args(
			$args,
			array(
				'country'  => TaxBasedOn::BILLING === $tax_based_on ? $this->get_billing_country() : $this->get_shipping_country(),
				'state'    => TaxBasedOn::BILLING === $tax_based_on ? $this->get_billing_state() : $this->get_shipping_state(),
				'postcode' => TaxBasedOn::BILLING === $tax_based_on ? $this->get_billing_postcode() : $this->get_shipping_postcode(),
				'city'     => TaxBasedOn::BILLING === $tax_based_on ? $this->get_billing_city() : $this->get_shipping_city(),
			)
		);

		/**
		 * Filters whether apply base tax for local pickup shipping method or not.
		 *
		 * @since 6.8.0
		 * @param boolean apply_base_tax Whether apply base tax for local pickup. Default true.
		 */
		$apply_base_tax = true === apply_filters( 'woocommerce_apply_base_tax_for_local_pickup', true );

		/**
		 * Filters local pickup shipping methods.
		 *
		 * @since 6.8.0
		 * @param string[] $local_pickup_methods Local pickup shipping method IDs.
		 */
		$local_pickup_methods = apply_filters( 'woocommerce_local_pickup_methods', array( 'legacy_local_pickup', 'local_pickup' ) );

		$shipping_method_ids = ArrayUtil::select( $this->get_shipping_methods(), 'get_method_id', ArrayUtil::SELECT_BY_OBJECT_METHOD );

		// Set shop base address as a tax location if order has local pickup shipping method.
		if ( $apply_base_tax && count( array_intersect( $shipping_method_ids, $local_pickup_methods ) ) > 0 ) {
			$tax_based_on = TaxBasedOn::BASE;
		}

		// Default to base.
		if ( TaxBasedOn::BASE === $tax_based_on || empty( $args['country'] ) ) {
			$args['country']  = WC()->countries->get_base_country();
			$args['state']    = WC()->countries->get_base_state();
			$args['postcode'] = WC()->countries->get_base_postcode();
			$args['city']     = WC()->countries->get_base_city();
		}

		return apply_filters( 'woocommerce_order_get_tax_location', $args, $this );
	}

	/**
	 * Public wrapper for exposing get_tax_location() method, enabling 3rd parties to get the tax location for an order.
	 *
	 * @since 7.6.0
	 * @param array $args array Override the location.
	 * @return array
	 */
	public function get_taxable_location( $args = array() ) {
		return $this->get_tax_location( $args );
	}

	/**
	 * Get tax rates for an order. Use order's shipping or billing address, defaults to base location.
	 *
	 * @param string $tax_class     Tax class to get rates for.
	 * @param array  $location_args Location to compute rates for. Should be in form: array( country, state, postcode, city).
	 * @param object $customer      Only used to maintain backward compatibility for filter `woocommerce-matched_rates`.
	 *
	 * @return mixed|void Tax rates.
	 */
	protected function get_tax_rates( $tax_class, $location_args = array(), $customer = null ) {
		$tax_location = $this->get_tax_location( $location_args );
		$tax_location = array( $tax_location['country'], $tax_location['state'], $tax_location['postcode'], $tax_location['city'] );
		return WC_Tax::get_rates_from_location( $tax_class, $tax_location, $customer );
	}

	/**
	 * Get the filtered VAT exemption for this order.
	 *
	 * @return bool Whether the order is exempt from VAT.
	 */
	private function is_vat_exempt(): bool {
		/**
		 * Filters whether the order is exempt from VAT.
		 *
		 * @since 3.3.0
		 * @since 11.3.0 Also applied to discounts.
		 *
		 * @param bool              $is_vat_exempt Whether the order is exempt from VAT.
		 * @param WC_Abstract_Order $order         Order instance.
		 */
		return (bool) apply_filters( 'woocommerce_order_is_vat_exempt', 'yes' === $this->get_meta( 'is_vat_exempt' ), $this );
	}

	/**
	 * Calculate taxes for all line items and shipping, and store the totals and tax rows.
	 *
	 * If by default the taxes are based on the shipping address and the current order doesn't
	 * have any, it would use the billing address rather than using the Shopping base location.
	 *
	 * Will use the base country unless customer addresses are set.
	 *
	 * @param array $args Added in 3.0.0 to pass things like location.
	 * @return void
	 */
	public function calculate_taxes( $args = array() ) {
		do_action( 'woocommerce_order_before_calculate_taxes', $args, $this );

		$calculate_tax_for  = $this->get_tax_location( $args );
		$shipping_tax_class = get_option( 'woocommerce_shipping_tax_class' );

		if ( 'inherit' === $shipping_tax_class ) {
			$found_classes      = array_intersect( array_merge( array( '' ), WC_Tax::get_tax_class_slugs() ), $this->get_items_tax_classes() );
			$shipping_tax_class = count( $found_classes ) ? current( $found_classes ) : false;

			// Orders without product line items have no tax class to inherit, so use the standard class.
			if ( false === $shipping_tax_class && 0 === count( $this->get_items() ) ) {
				$shipping_tax_class = '';
			}
		}

		$is_vat_exempt = $this->is_vat_exempt();
		$entered       = wc_get_container()->get( EnteredLinePrice::class );

		// Trigger tax recalculation for all items.
		foreach ( $this->get_items( array( 'line_item', 'fee' ) ) as $item_id => $item ) {
			if ( ! $is_vat_exempt ) {
				$item->calculate_taxes( $calculate_tax_for );
				continue;
			}

			// A line split from its entered price drops its taxes from that price, not from the price before tax.
			if ( ! ( $item instanceof WC_Order_Item_Product && $entered->calculate_taxes( $item, $calculate_tax_for, true ) ) ) {
				$item->set_taxes( false );
			}
		}

		foreach ( $this->get_shipping_methods() as $item_id => $item ) {
			if ( false !== $shipping_tax_class && ! $is_vat_exempt ) {
				$item->calculate_taxes( array_merge( $calculate_tax_for, array( 'tax_class' => $shipping_tax_class ) ) );
			} else {
				$item->set_taxes( false );
			}
		}

		$this->update_taxes();
	}

	/**
	 * Calculate fees for all line items.
	 *
	 * @return float Fee total.
	 */
	public function get_total_fees() {
		return array_reduce(
			$this->get_fees(),
			function ( $carry, $item ) {
				return $carry + (float) $item->get_total();
			},
			0.0
		);
	}

	/**
	 * Update tax lines for the order based on the line item taxes themselves.
	 *
	 * @throws WC_Data_Exception If the order loses a row during a REST or coupon calculation.
	 * @return void
	 */
	public function update_taxes() {
		$cart_taxes     = array();
		$shipping_taxes = array();
		$existing_taxes = $this->get_taxes();
		$saved_rate_ids = array();

		foreach ( $this->get_items( array( 'line_item', 'fee' ) ) as $item_id => $item ) {
			$taxes = $item->get_taxes();
			foreach ( $taxes['total'] as $tax_rate_id => $tax ) {
				$tax_amount = (float) $this->round_line_tax( $tax, false );

				$cart_taxes[ $tax_rate_id ] = isset( $cart_taxes[ $tax_rate_id ] ) ? (float) $cart_taxes[ $tax_rate_id ] + $tax_amount : $tax_amount;
			}
		}

		foreach ( $this->get_shipping_methods() as $item_id => $item ) {
			$taxes = $item->get_taxes();
			foreach ( $taxes['total'] as $tax_rate_id => $tax ) {
				$tax_amount = (float) $tax;

				if ( 'yes' !== get_option( 'woocommerce_tax_round_at_subtotal' ) ) {
					$tax_amount = wc_round_tax_total( $tax_amount );
				}

				$shipping_taxes[ $tax_rate_id ] = isset( $shipping_taxes[ $tax_rate_id ] ) ? (float) $shipping_taxes[ $tax_rate_id ] + $tax_amount : $tax_amount;
			}
		}

		// Keep the editor's normal read order. Do not write partial taxes after a failed read.
		if ( null !== $this->original_cost_inputs && $this->item_read_failed ) {
			// A tax row can become unreadable after validation. Do not save a new address with old taxes.
			if ( ! empty( $this->original_cost_inputs['rest'] ) || ! empty( $this->original_cost_inputs['reapply_coupons'] ) ) {
				throw new WC_Data_Exception( 'woocommerce_unreadable_order_items', esc_html__( 'Could not load all order items.', 'woocommerce' ) );
			}
			return;
		}

		$tax_rate_objects = wc_get_container()->get( TaxRateDataStore::class )->get_rate_objects_for_ids( array_keys( $cart_taxes + $shipping_taxes ) );

		foreach ( $existing_taxes as $tax ) {
			$tax_rate_id = $tax->get_rate_id();
			// Remove taxes which no longer exist for cart/shipping.
			if ( ( ! array_key_exists( $tax_rate_id, $cart_taxes ) && ! array_key_exists( $tax_rate_id, $shipping_taxes ) ) || in_array( $tax_rate_id, $saved_rate_ids, true ) ) {
				$this->remove_item( $this->get_stored_item_key( $tax ) );
				continue;
			}

			$tax_rate_object_or_id = $tax_rate_objects[ $tax_rate_id ] ?? $tax_rate_id;

			$tax->set_rate_id( $tax_rate_id );
			$tax->set_rate_code( WC_Tax::get_rate_code( $tax_rate_object_or_id ) );
			$tax->set_label( WC_Tax::get_rate_label( $tax_rate_object_or_id ) );
			$tax->set_compound( WC_Tax::is_compound( $tax_rate_object_or_id ) );
			$tax->set_rate_percent( WC_Tax::get_rate_percent_value( $tax_rate_object_or_id ) );
			$tax->set_tax_total( $cart_taxes[ $tax_rate_id ] ?? 0 );
			$tax->set_shipping_tax_total( ! empty( $shipping_taxes[ $tax_rate_id ] ) ? $shipping_taxes[ $tax_rate_id ] : 0 );

			$saved_rate_ids[] = $tax_rate_id;
			$tax->save();
		}

		$new_rate_ids = wp_parse_id_list( array_diff( array_keys( $cart_taxes + $shipping_taxes ), $saved_rate_ids ) );

		// New taxes.
		foreach ( $new_rate_ids as $tax_rate_id ) {
			$tax_rate_object_or_id = $tax_rate_objects[ $tax_rate_id ] ?? $tax_rate_id;

			$item = new WC_Order_Item_Tax();
			$item->set_rate_id( $tax_rate_id );
			$item->set_rate_code( WC_Tax::get_rate_code( $tax_rate_object_or_id ) );
			$item->set_label( WC_Tax::get_rate_label( $tax_rate_object_or_id ) );
			$item->set_compound( WC_Tax::is_compound( $tax_rate_object_or_id ) );
			$item->set_rate_percent( WC_Tax::get_rate_percent_value( $tax_rate_object_or_id ) );
			$item->set_tax_total( $cart_taxes[ $tax_rate_id ] ?? 0 );
			$item->set_shipping_tax_total( ! empty( $shipping_taxes[ $tax_rate_id ] ) ? $shipping_taxes[ $tax_rate_id ] : 0 );

			$this->add_item( $item );
		}

		$this->set_shipping_tax( array_sum( $shipping_taxes ) );
		$this->set_cart_tax( array_sum( $cart_taxes ) );
		$this->save();
	}

	/**
	 * Helper function.
	 * If you add all items in this order in cart again, this would be the cart subtotal (assuming all other settings are same).
	 *
	 * @return float Cart subtotal.
	 */
	protected function get_cart_subtotal_for_order() {
		return wc_remove_number_precision(
			$this->get_rounded_items_total(
				$this->get_values_for_total( 'subtotal' )
			)
		);
	}

	/**
	 * Helper function.
	 * If you add all items in this order in cart again, this would be the cart total (assuming all other settings are same).
	 *
	 * @return float Cart total.
	 */
	protected function get_cart_total_for_order() {
		return wc_remove_number_precision(
			$this->get_rounded_items_total(
				$this->get_values_for_total( 'total' )
			)
		);
	}

	/**
	 * Check that all sale items are available before saving taxes and totals.
	 *
	 * @since 11.6.0
	 * @internal
	 * @throws WC_Data_Exception If the prepared order cannot load all its items.
	 */
	public function check_items_before_totals(): void {
		// The order being saved can differ from the instance used for the cost snapshot.
		$this->get_items( array_keys( $this->item_types_to_group ) );
		if ( $this->item_read_failed ) {
			throw new WC_Data_Exception( 'woocommerce_unreadable_order_items', esc_html__( 'Could not load all order items.', 'woocommerce' ) );
		}
	}

	/**
	 * Track converted lines before preparation hooks or the first v1 save can persist them.
	 *
	 * @internal
	 * @since 11.6.0
	 * @param ArrayObject $costs Calculations shared with the REST controller.
	 * @phpstan-param ArrayObject<int, array> $costs
	 */
	public function track_rest_item_costs( ArrayObject $costs ): void {
		$this->rest_item_costs = $costs;
		$this->track_loaded_item_costs();
	}

	/**
	 * Run the normal REST totals and coupon calculations with the order's recorded costs.
	 *
	 * @internal
	 * @since 11.6.0
	 * @param array         $original Costs before REST prepared the items.
	 * @param callable|null $coupons The v3 controller applies coupons after calculating totals.
	 * @throws WC_Data_Exception If the prepared order cannot load all its items.
	 */
	public function calculate_totals_for_rest( array $original, ?callable $coupons = null ): void {
		$previous                   = $this->original_cost_inputs;
		$this->original_cost_inputs = $original;
		$this->rest_item_costs      = null;
		try {
			$this->track_loaded_item_costs();
			$this->calculate_totals( true );
			if ( $coupons ) {
				// Keep the original sale and refund deductions through coupon removal and application.
				$this->original_cost_inputs['rest_coupons'] = true;
				$coupons();
			}
			if ( ! empty( $this->original_cost_inputs['failed'] ) ) {
				// Returning a failed REST request after the items were saved risks a duplicate addition on retry.
				wc_get_logger()->error( 'Could not calculate order costs.', array( 'order_id' => $this->get_id() ) );
			}
		} finally {
			$this->finish_editor_cost_calculation();
			$this->saved_cost_fields    = array();
			$this->original_cost_inputs = $previous;
		}
	}

	/**
	 * Calculate editor totals and report cost failures even when submitted edits require a full recalculation.
	 *
	 * @since 11.6.0
	 * @internal
	 * @param array|null $original_cost_inputs Product details before the editor started saving items.
	 * @param bool       $preserve_costs       Whether unchanged lines should keep their costs.
	 * @param bool       $update_taxes         Whether to save the submitted tax rows before calculating totals.
	 * @return bool Whether the cost calculation succeeded.
	 */
	public function calculate_totals_for_editor( ?array $original_cost_inputs = null, bool $preserve_costs = true, bool $update_taxes = false ): bool {
		$original_cost_inputs = $original_cost_inputs ?? OrderItemCostInputs::capture_order( $this );
		if ( null === $original_cost_inputs ) {
			return false;
		}
		$previous                              = $this->original_cost_inputs;
		$this->original_cost_inputs            = $original_cost_inputs;
		$this->original_cost_inputs['reprice'] = ! $preserve_costs;

		try {
			$this->track_loaded_item_costs();
			if ( $update_taxes ) {
				// Track saves from tax hooks, but keep any totals calculations they request explicit.
				$this->original_cost_inputs['totals_started'] = true;
				$this->update_taxes();
				if ( $this->item_read_failed ) {
					return false;
				}
				unset( $this->original_cost_inputs['totals_started'] );
			}
			$this->calculate_totals( false );
			return empty( $this->original_cost_inputs['failed'] );
		} finally {
			$this->finish_editor_cost_calculation();
			$this->saved_cost_fields    = array();
			$this->original_cost_inputs = $previous;
		}
	}

	/**
	 * Watch for an explicit calculation by an extension while products are added in the editor.
	 *
	 * @internal
	 * @since 11.6.0
	 * @param array $original_costs Costs before the editor added products.
	 */
	public function start_tracking_added_item_costs( array $original_costs ): void {
		$this->added_item_calculation = $original_costs;
		$this->track_loaded_item_costs();
	}

	/**
	 * Saved line calculations shared by item copies during the current edit.
	 *
	 * @return ArrayObject<int, array>|null
	 */
	private function tracked_item_costs(): ?ArrayObject {
		return $this->original_cost_inputs['calculated'] ?? $this->added_item_calculation['calculated'] ?? $this->rest_item_costs;
	}

	/**
	 * Request preparation can load items before tracking begins. Leave other groups unloaded.
	 */
	private function track_loaded_item_costs(): void {
		if ( ! $this->tracked_item_costs() ) {
			return;
		}
		foreach ( $this->items as $group ) {
			foreach ( $group as $item ) {
				$this->track_added_item_cost( $item );
			}
		}
	}

	/**
	 * An addition hook can price any cost-bearing item on this order.
	 *
	 * @param WC_Order_Item $item Item being added or loaded.
	 */
	private function track_added_item_cost( $item ): void {
		$costs = $this->tracked_item_costs();
		if ( $costs && $item instanceof WC_Order_Item && $item->has_cogs() ) {
			$item->track_editor_item_costs( $costs );
		}
	}

	/**
	 * Take the last explicit calculation for comparison with the persisted order.
	 *
	 * @internal
	 * @since 11.6.0
	 */
	public function finish_tracking_added_item_costs(): ?array {
		$calculation                  = $this->added_item_calculation['result'] ?? null;
		$this->added_item_calculation = null;
		return $calculation;
	}

	/**
	 * Rebuild the order cost after adding products or deleting a refund. Only new lines need a current cost.
	 *
	 * @since 11.6.0
	 * @internal
	 * @param array $original_cost_inputs Product details before the edit.
	 * @param bool  $reapply_coupons      Whether to redistribute existing discounts.
	 * @throws Throwable When coupon calculation is interrupted before saving totals.
	 * @return bool Whether the recalculated cost was saved.
	 */
	public function recalculate_costs_after_item_edit( array $original_cost_inputs, bool $reapply_coupons = false ): bool {
		if ( ! $reapply_coupons ) {
			$this->get_items( array_keys( $this->item_types_to_group ) );
			if ( $this->has_item_read_error() ) {
				return false;
			}
		}

		$previous                   = $this->original_cost_inputs;
		$this->original_cost_inputs = $original_cost_inputs;
		try {
			$this->track_loaded_item_costs();
			if ( $reapply_coupons ) {
				// Tax-inclusive discounts need taxes on the added products before coupons are distributed.
				if ( $this->get_prices_include_tax() ) {
					$this->original_cost_inputs['totals_started'] = true;
					$this->calculate_taxes();
					unset( $this->original_cost_inputs['totals_started'] );
				}
				// Reapplying coupons already calculates and saves totals.
				$this->recalculate_coupons();
			} else {
				// Adding products without coupons and deleting refunds do not recalculate order totals.
				// Any totals call during the save is explicit.
				$this->original_cost_inputs['totals_started'] = true;
				$this->original_cost_inputs['before_save']    = $this->prepare_editor_costs_for_save();
				$this->save();
			}
			return ! $this->get_last_save_error() && empty( $this->original_cost_inputs['failed'] );
		} catch ( Throwable $e ) {
			if ( $reapply_coupons ) {
				throw $e;
			}
			wc_get_logger()->error( 'Could not rebuild order costs.', array( 'exception' => $e ) );
		} finally {
			$this->finish_editor_cost_calculation();
			$this->saved_cost_fields    = array();
			$this->original_cost_inputs = $previous;
		}

		return false;
	}

	/**
	 * Calculate totals by looking at the contents of the order. Stores the totals and returns the orders final total.
	 *
	 * @since 2.2
	 * @param  bool $and_taxes Calc taxes if true.
	 * @return float calculated grand total.
	 */
	public function calculate_totals( $and_taxes = true ) {
		// Only the editor's own call preserves costs. Hooks may explicitly recalculate this order.
		$editor    = null !== $this->original_cost_inputs && empty( $this->original_cost_inputs['totals_started'] );
		$completed = $editor && ! empty( $this->original_cost_inputs['completed'] );
		if ( $editor ) {
			$this->original_cost_inputs['totals_started'] = true;
		}
		do_action( 'woocommerce_order_before_calculate_totals', $and_taxes, $this );

		$fees_total        = 0;
		$shipping_total    = 0;
		$cart_subtotal_tax = 0;
		$cart_total_tax    = 0;
		$price_decimals    = wc_get_price_decimals();

		$cart_subtotal = $this->get_cart_subtotal_for_order();
		$cart_total    = (float) $this->get_cart_total_for_order();

		// Sum shipping costs.
		foreach ( $this->get_shipping_methods() as $shipping ) {
			$shipping_total += NumberUtil::round( $shipping->get_total(), $price_decimals );
		}

		$this->set_shipping_total( $shipping_total );

		// Sum fee costs.
		$fee_totals = array();

		foreach ( $this->get_fees() as $fee ) {
			$fee_totals[ spl_object_id( $fee ) ] = (float) $fee->get_total();
		}

		// Let callbacks price products, shipping and fees in their normal order before checking for missing rows.
		if ( $editor && ( ! empty( $this->original_cost_inputs['rest'] ) || ! empty( $this->original_cost_inputs['reapply_coupons'] ) ) ) {
			// Tax providers can still add rows through another instance before calculate_taxes().
			( clone $this )->check_items_before_totals();
			foreach ( $this->original_cost_inputs['posted_meta'] ?? array() as $id => list( $keys, $meta ) ) {
				$item = $this->get_item( $id, false );
				if ( ! $item ) {
					continue;
				}
				$current = OrderItemCostInputs::submitted_item_fields( $item, $keys );
				$this->original_cost_inputs['submitted'][ $id ]['meta'] = $current;
				if ( $current !== $meta ) {
					$this->original_cost_inputs['reprice']        = true;
					$this->original_cost_inputs['changed'][ $id ] = true;
				}
			}
		}

		list( $fees_total ) = $this->cap_negative_fees( $cart_total, $shipping_total );

		// Calculate taxes for items, shipping, discounts. Note; this also triggers save().
		if ( $and_taxes ) {
			$this->calculate_taxes();

			// Lines split from their entered price can get new amounts before tax, so read the item totals again and cap
			// negative fees against them, from the fees' totals before the first cap. If a fee changes, its taxes need
			// calculating again.
			$cart_subtotal = $this->get_cart_subtotal_for_order();
			$cart_total    = (float) $this->get_cart_total_for_order();

			list( $fees_total, $capped ) = $this->cap_negative_fees( $cart_total, $shipping_total, $fee_totals );

			if ( $capped ) {
				$this->calculate_taxes();
			}
		}

		// Sum taxes again so we can work out how much tax was discounted. This uses original values, not those possibly rounded to 2dp.
		foreach ( $this->get_items() as $item ) {
			$taxes = $item->get_taxes();

			foreach ( $taxes['total'] as $tax_rate_id => $tax ) {
				$cart_total_tax += (float) $tax;
			}

			foreach ( $taxes['subtotal'] as $tax_rate_id => $tax ) {
				$cart_subtotal_tax += (float) $tax;
			}
		}

		$this->set_discount_total( NumberUtil::round( $cart_subtotal - $cart_total, $price_decimals ) );
		$this->set_discount_tax( wc_round_tax_total( $cart_subtotal_tax - $cart_total_tax ) );
		$this->set_total( NumberUtil::round( $cart_total + $fees_total + (float) $this->get_shipping_total() + (float) $this->get_cart_tax() + (float) $this->get_shipping_tax(), $price_decimals ) );

		if ( $this->has_cogs() && $this->cogs_is_enabled() ) {
			if ( ! $editor || null === $this->original_cost_inputs || ( $completed && ! $this->has_status( OrderStatus::COMPLETED ) ) ) {
				$this->calculate_cogs_total_value();
			} else {
				$before_save = $this->prepare_editor_costs_for_save();
			}
		}

		/**
		 * Fires after the order totals are calculated.
		 *
		 * @param bool              $and_taxes Whether the taxes were calculated too.
		 * @param WC_Abstract_Order $order     Order object.
		 * @since 3.3.0
		 */
		do_action( 'woocommerce_order_after_calculate_totals', $and_taxes, $this );

		if ( isset( $before_save ) ) {
			$this->original_cost_inputs['before_save'] = $before_save;
		}
		$this->save();

		return $this->get_total();
	}

	/**
	 * Cap negative fees so they don't take the order below zero, and add up the fees.
	 *
	 * @param float   $cart_total     Items total before tax.
	 * @param float   $shipping_total Shipping total before tax.
	 * @param float[] $fee_totals     Fee totals to cap from, keyed by spl_object_id(). Defaults to their current totals.
	 * @return array The fees total, and whether a fee total changed.
	 */
	private function cap_negative_fees( float $cart_total, float $shipping_total, array $fee_totals = array() ): array {
		$price_decimals = wc_get_price_decimals();
		$fees_total     = 0;
		$changed        = false;

		foreach ( $this->get_fees() as $item ) {
			$current   = (float) $item->get_total();
			$fee_total = $fee_totals[ spl_object_id( $item ) ] ?? $current;

			if ( 0 > $fee_total ) {
				$max_discount = NumberUtil::round( $cart_total + $fees_total + $shipping_total, $price_decimals ) * -1;

				if ( $fee_total < $max_discount && 0 > $max_discount ) {
					$fee_total = $max_discount;
				}
			}

			if ( $fee_total !== $current ) {
				$item->set_total( $fee_total );
				$changed = true;
			}

			$fees_total += (float) $item->get_total();
		}

		return array( $fees_total, $changed );
	}

	/**
	 * Get item subtotal - this is the cost before discount.
	 *
	 * @param object $item Item to get total from.
	 * @param bool   $inc_tax (default: false).
	 * @param bool   $round (default: true).
	 * @return float
	 */
	public function get_item_subtotal( $item, $inc_tax = false, $round = true ) {
		$subtotal = 0;

		if ( is_callable( array( $item, 'get_subtotal' ) ) && $item->get_quantity() ) {
			if ( $inc_tax ) {
				$subtotal = ( (float) $item->get_subtotal() + (float) $item->get_subtotal_tax() ) / $item->get_quantity();
			} else {
				$subtotal = ( (float) $item->get_subtotal() ) / $item->get_quantity();
			}

			$subtotal = $round ? NumberUtil::round( $subtotal, wc_get_price_decimals() ) : $subtotal;
		}

		return apply_filters( 'woocommerce_order_amount_item_subtotal', $subtotal, $this, $item, $inc_tax, $round );
	}

	/**
	 * Get line subtotal - this is the cost before discount.
	 *
	 * @param object $item Item to get total from.
	 * @param bool   $inc_tax (default: false).
	 * @param bool   $round (default: true).
	 * @return float
	 */
	public function get_line_subtotal( $item, $inc_tax = false, $round = true ) {
		$subtotal = 0;

		if ( is_callable( array( $item, 'get_subtotal' ) ) ) {
			if ( $inc_tax ) {
				$subtotal = (float) $item->get_subtotal() + (float) $item->get_subtotal_tax();
			} else {
				$subtotal = (float) $item->get_subtotal();
			}

			$subtotal = $round ? NumberUtil::round( $subtotal, wc_get_price_decimals() ) : $subtotal;
		}

		return apply_filters( 'woocommerce_order_amount_line_subtotal', $subtotal, $this, $item, $inc_tax, $round );
	}

	/**
	 * Calculate item cost - useful for gateways.
	 *
	 * @param object $item Item to get total from.
	 * @param bool   $inc_tax (default: false).
	 * @param bool   $round (default: true).
	 * @return float
	 */
	public function get_item_total( $item, $inc_tax = false, $round = true ) {
		$total = 0;

		if ( is_callable( array( $item, 'get_total' ) ) && $item->get_quantity() ) {
			if ( $inc_tax ) {
				$total = ( (float) $item->get_total() + (float) $item->get_total_tax() ) / $item->get_quantity();
			} else {
				$total = ( (float) $item->get_total() ) / $item->get_quantity();
			}

			$total = $round ? NumberUtil::round( $total, wc_get_price_decimals() ) : $total;
		}

		return apply_filters( 'woocommerce_order_amount_item_total', $total, $this, $item, $inc_tax, $round );
	}

	/**
	 * Calculate line total - useful for gateways.
	 *
	 * @param object $item Item to get total from.
	 * @param bool   $inc_tax (default: false).
	 * @param bool   $round (default: true).
	 * @return float
	 */
	public function get_line_total( $item, $inc_tax = false, $round = true ) {
		$total = 0;

		if ( is_callable( array( $item, 'get_total' ) ) ) {
			// Check if we need to add line tax to the line total.
			$total = $inc_tax ? (float) $item->get_total() + (float) $item->get_total_tax() : (float) $item->get_total();

			// Check if we need to round.
			$total = $round ? NumberUtil::round( $total, wc_get_price_decimals() ) : $total;
		}

		return apply_filters( 'woocommerce_order_amount_line_total', $total, $this, $item, $inc_tax, $round );
	}

	/**
	 * Get item tax - useful for gateways.
	 *
	 * @param mixed $item Item to get total from.
	 * @param bool  $round (default: true).
	 * @return float
	 */
	public function get_item_tax( $item, $round = true ) {
		$tax = 0;

		if ( is_callable( array( $item, 'get_total_tax' ) ) && $item->get_quantity() ) {
			$tax = $item->get_total_tax() / $item->get_quantity();
			$tax = $round ? wc_round_tax_total( $tax ) : $tax;
		}

		return apply_filters( 'woocommerce_order_amount_item_tax', $tax, $item, $round, $this );
	}

	/**
	 * Get line tax - useful for gateways.
	 *
	 * @param mixed $item Item to get total from.
	 * @return float
	 */
	public function get_line_tax( $item ) {
		return apply_filters( 'woocommerce_order_amount_line_tax', is_callable( array( $item, 'get_total_tax' ) ) ? wc_round_tax_total( $item->get_total_tax() ) : 0, $item, $this );
	}

	/**
	 * Gets line subtotal - formatted for display.
	 *
	 * @param object $item Item to get total from.
	 * @param string $tax_display Incl or excl tax display mode.
	 * @return string
	 */
	public function get_formatted_line_subtotal( $item, $tax_display = '' ) {
		$tax_display = $tax_display ? $tax_display : get_option( 'woocommerce_tax_display_cart' );

		if ( TaxDisplayMode::EXCLUSIVE === $tax_display ) {
			$ex_tax_label = $this->get_prices_include_tax() ? 1 : 0;

			$subtotal = wc_price(
				$this->get_line_subtotal( $item ),
				array(
					'ex_tax_label' => $ex_tax_label,
					'currency'     => $this->get_currency(),
				)
			);
		} else {
			$subtotal = wc_price( $this->get_line_subtotal( $item, true ), array( 'currency' => $this->get_currency() ) );
		}

		return apply_filters( 'woocommerce_order_formatted_line_subtotal', $subtotal, $item, $this );
	}

	/**
	 * Gets order total - formatted for display.
	 *
	 * @return string
	 */
	public function get_formatted_order_total() {
		$formatted_total = wc_price( $this->get_total(), array( 'currency' => $this->get_currency() ) );
		return apply_filters( 'woocommerce_get_formatted_order_total', $formatted_total, $this );
	}

	/**
	 * Gets subtotal - subtotal is shown before discounts, but with localised taxes.
	 *
	 * @param bool   $compound (default: false).
	 * @param string $tax_display (default: the tax_display_cart value).
	 * @return string
	 */
	public function get_subtotal_to_display( $compound = false, $tax_display = '' ) {
		$tax_display = $tax_display ? $tax_display : get_option( 'woocommerce_tax_display_cart' );
		$subtotal    = (float) $this->get_cart_subtotal_for_order();

		if ( ! $compound ) {

			if ( TaxDisplayMode::INCLUSIVE === $tax_display ) {
				$subtotal_taxes = 0;
				foreach ( $this->get_items() as $item ) {
					$subtotal_taxes += self::round_line_tax( (float) $item->get_subtotal_tax(), false );
				}
				$subtotal += wc_round_tax_total( $subtotal_taxes );
			}

			$subtotal = wc_price( $subtotal, array( 'currency' => $this->get_currency() ) );

			if ( TaxDisplayMode::EXCLUSIVE === $tax_display && $this->get_prices_include_tax() && wc_tax_enabled() ) {
				$subtotal .= ' <small class="tax_label">' . WC()->countries->ex_tax_or_vat() . '</small>';
			}
		} else {
			if ( TaxDisplayMode::INCLUSIVE === $tax_display ) {
				return '';
			}

			// Add Shipping Costs.
			$subtotal += (float) $this->get_shipping_total();

			// Remove non-compound taxes.
			foreach ( $this->get_taxes() as $tax ) {
				if ( $tax->is_compound() ) {
					continue;
				}
				$subtotal = $subtotal + (float) $tax->get_tax_total() + (float) $tax->get_shipping_tax_total();
			}

			// Remove discounts.
			$subtotal = $subtotal - (float) $this->get_total_discount();
			$subtotal = wc_price( $subtotal, array( 'currency' => $this->get_currency() ) );
		}

		return apply_filters( 'woocommerce_order_subtotal_to_display', $subtotal, $compound, $this );
	}

	/**
	 * Gets shipping (formatted).
	 *
	 * @param string $tax_display Excl or incl tax display mode.
	 * @return string
	 */
	public function get_shipping_to_display( $tax_display = '' ) {
		$tax_display = $tax_display ? $tax_display : get_option( 'woocommerce_tax_display_cart' );

		if ( 0 < abs( (float) $this->get_shipping_total() ) ) {

			if ( TaxDisplayMode::EXCLUSIVE === $tax_display ) {

				// Show shipping excluding tax.
				$shipping = wc_price( $this->get_shipping_total(), array( 'currency' => $this->get_currency() ) );

				if ( (float) $this->get_shipping_tax() > 0 && $this->get_prices_include_tax() ) {
					$shipping .= apply_filters( 'woocommerce_order_shipping_to_display_tax_label', '&nbsp;<small class="tax_label">' . WC()->countries->ex_tax_or_vat() . '</small>', $this, $tax_display );
				}
			} else {

				// Show shipping including tax.
				$shipping = wc_price( (float) $this->get_shipping_total() + (float) $this->get_shipping_tax(), array( 'currency' => $this->get_currency() ) );

				if ( (float) $this->get_shipping_tax() > 0 && ! $this->get_prices_include_tax() ) {
					$shipping .= apply_filters( 'woocommerce_order_shipping_to_display_tax_label', '&nbsp;<small class="tax_label">' . WC()->countries->inc_tax_or_vat() . '</small>', $this, $tax_display );
				}
			}

			/* translators: %s: method */
			$shipping .= apply_filters( 'woocommerce_order_shipping_to_display_shipped_via', '&nbsp;<small class="shipped_via">' . sprintf( __( 'via %s', 'woocommerce' ), $this->get_shipping_method() ) . '</small>', $this );

		} elseif ( $this->get_shipping_method() ) {
			$shipping = $this->get_shipping_method();
		} else {
			$shipping = __( 'Free!', 'woocommerce' );
		}

		return apply_filters( 'woocommerce_order_shipping_to_display', $shipping, $this, $tax_display );
	}

	/**
	 * Get the discount amount (formatted).
	 *
	 * @since  2.3.0
	 * @param string $tax_display Excl or incl tax display mode.
	 * @return string
	 */
	public function get_discount_to_display( $tax_display = '' ) {
		$tax_display = $tax_display ? $tax_display : get_option( 'woocommerce_tax_display_cart' );

		/**
		 * Filter the discount amount to display.
		 *
		 * @since 2.7.0.
		 */
		return apply_filters( 'woocommerce_order_discount_to_display', wc_price( $this->get_total_discount( TaxDisplayMode::EXCLUSIVE === $tax_display ), array( 'currency' => $this->get_currency() ) ), $this );
	}

	/**
	 * Add total row for subtotal.
	 *
	 * @param array  $total_rows Reference to total rows array.
	 * @param string $tax_display Excl or incl tax display mode.
	 * @return void
	 */
	protected function add_order_item_totals_subtotal_row( &$total_rows, $tax_display ) {
		$subtotal = $this->get_subtotal_to_display( false, $tax_display );

		if ( $subtotal ) {
			$total_rows['cart_subtotal'] = array(
				'type'  => 'subtotal',
				'label' => __( 'Subtotal:', 'woocommerce' ),
				'value' => $subtotal,
			);
		}
	}

	/**
	 * Add total row for discounts.
	 *
	 * @param array  $total_rows Reference to total rows array.
	 * @param string $tax_display Excl or incl tax display mode.
	 * @return void
	 */
	protected function add_order_item_totals_discount_row( &$total_rows, $tax_display ) {
		if ( $this->get_total_discount( TaxDisplayMode::EXCLUSIVE === $tax_display ) > 0 ) {
			$total_rows['discount'] = array(
				'type'  => 'discount',
				'label' => __( 'Discount:', 'woocommerce' ),
				'value' => '-' . $this->get_discount_to_display( $tax_display ),
			);
		}
	}

	/**
	 * Add total row for shipping.
	 *
	 * @param array  $total_rows Reference to total rows array.
	 * @param string $tax_display Excl or incl tax display mode.
	 * @return void
	 */
	protected function add_order_item_totals_shipping_row( &$total_rows, $tax_display ) {
		if ( $this->get_shipping_method() ) {
			$total_rows['shipping'] = array(
				'type'  => 'shipping',
				'label' => __( 'Shipping:', 'woocommerce' ),
				'value' => $this->get_shipping_to_display( $tax_display ),
				'meta'  => $this->get_shipping_method(),
			);
		}
	}

	/**
	 * Add total row for fees.
	 *
	 * @param array  $total_rows Reference to total rows array.
	 * @param string $tax_display Excl or incl tax display mode.
	 * @return void
	 */
	protected function add_order_item_totals_fee_rows( &$total_rows, $tax_display ) {
		$fees = $this->get_fees();

		if ( $fees ) {
			foreach ( $fees as $id => $fee ) {
				if ( apply_filters( 'woocommerce_get_order_item_totals_excl_free_fees', empty( $fee['line_total'] ) && empty( $fee['line_tax'] ), $id ) ) {
					continue;
				}
				$total_rows[ 'fee_' . $fee->get_id() ] = array(
					'type'  => 'fee',
					'label' => $fee->get_name() . ':',
					'value' => wc_price( TaxDisplayMode::EXCLUSIVE === $tax_display ? (float) $fee->get_total() : (float) $fee->get_total() + (float) $fee->get_total_tax(), array( 'currency' => $this->get_currency() ) ),
				);
			}
		}
	}

	/**
	 * Add total row for taxes.
	 *
	 * @param array  $total_rows Reference to total rows array.
	 * @param string $tax_display Excl or incl tax display mode.
	 * @return void
	 */
	protected function add_order_item_totals_tax_rows( &$total_rows, $tax_display ) {
		// Tax for tax exclusive prices.
		if ( TaxDisplayMode::EXCLUSIVE === $tax_display && wc_tax_enabled() ) {
			if ( 'itemized' === get_option( 'woocommerce_tax_total_display' ) ) {
				foreach ( $this->get_tax_totals() as $code => $tax ) {
					$total_rows[ sanitize_title( $code ) ] = array(
						'type'  => 'tax',
						'label' => $tax->label . ':',
						'value' => $tax->formatted_amount,
					);
				}
			} else {
				$total_rows['tax'] = array(
					'type'  => 'tax',
					'label' => WC()->countries->tax_or_vat() . ':',
					'value' => wc_price( $this->get_total_tax(), array( 'currency' => $this->get_currency() ) ),
				);
			}
		}
	}

	/**
	 * Add total row for grand total.
	 *
	 * @param array  $total_rows Reference to total rows array.
	 * @param string $tax_display Excl or incl tax display mode.
	 * @return void
	 */
	protected function add_order_item_totals_total_row( &$total_rows, $tax_display ) {
		$total_rows['order_total'] = array(
			'type'  => 'total',
			'label' => __( 'Total:', 'woocommerce' ),
			'value' => $this->get_formatted_order_total( $tax_display ),
		);
	}

	/**
	 * Get totals for display on pages and in emails.
	 *
	 * @param mixed $tax_display Excl or incl tax display mode.
	 * @return array
	 */
	public function get_order_item_totals( $tax_display = '' ) {
		$tax_display = $tax_display ? $tax_display : get_option( 'woocommerce_tax_display_cart' );
		$total_rows  = array();

		$this->add_order_item_totals_subtotal_row( $total_rows, $tax_display );
		$this->add_order_item_totals_discount_row( $total_rows, $tax_display );
		$this->add_order_item_totals_shipping_row( $total_rows, $tax_display );
		$this->add_order_item_totals_fee_rows( $total_rows, $tax_display );
		$this->add_order_item_totals_tax_rows( $total_rows, $tax_display );
		$this->add_order_item_totals_total_row( $total_rows, $tax_display );

		return apply_filters( 'woocommerce_get_order_item_totals', $total_rows, $this, $tax_display );
	}

	/*
	|--------------------------------------------------------------------------
	| Conditionals
	|--------------------------------------------------------------------------
	|
	| Checks if a condition is true or false.
	|
	*/

	/**
	 * Checks the order status against a passed in status.
	 *
	 * @param array|string $status Status to check.
	 * @return bool
	 */
	public function has_status( $status ) {
		return apply_filters( 'woocommerce_order_has_status', ( is_array( $status ) && in_array( $this->get_status(), $status, true ) ) || $this->get_status() === $status, $this, $status );
	}

	/**
	 * Check whether this order has a specific shipping method or not.
	 *
	 * @param string $method_id Method ID to check.
	 * @return bool
	 */
	public function has_shipping_method( $method_id ) {
		foreach ( $this->get_shipping_methods() as $shipping_method ) {
			if ( strpos( $shipping_method->get_method_id(), $method_id ) === 0 ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Returns true if the order contains items that need shipping.
	 *
	 * @since 9.9.0
	 * @return bool
	 */
	public function needs_shipping() {
		if ( ! wc_shipping_enabled() || 0 === wc_get_shipping_method_count( true ) ) {
			return false;
		}
		$needs_shipping = false;

		foreach ( $this->get_items() as $item ) {
			if ( ! is_a( $item, 'WC_Order_Item_Product' ) ) {
				continue;
			}

			$product = $item->get_product();
			if ( is_a( $product, 'WC_Product' ) && $product->needs_shipping() ) {
				$needs_shipping = true;
				break;
			}
		}

		/**
		 * Filter to modify the needs shipping value for a given order.
		 *
		 * @since 9.9.0
		 *
		 * @param bool $needs_shipping The value originally calculated.
		 * @param WC_Abstract_Order $order The order for which the value is calculated.
		 */
		return apply_filters( 'woocommerce_order_needs_shipping', $needs_shipping, $this );
	}

	/**
	 * Returns true if the order contains a free product.
	 *
	 * @since 2.5.0
	 * @return bool
	 */
	public function has_free_item() {
		foreach ( $this->get_items() as $item ) {
			if ( ! $item->get_total() ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Get order title.
	 *
	 * @return string Order title.
	 */
	public function get_title(): string {
		if ( method_exists( $this->data_store, 'get_title' ) ) {
			return $this->data_store->get_title( $this );
		} else {
			return __( 'Order', 'woocommerce' );
		}
	}

	/**
	 * Indicates if the current order has an associated Cost of Goods Sold value.
	 *
	 * Derived classes representing orders that have a COGS value should override this method to return "true".
	 *
	 * @since 9.5.0
	 *
	 * @return bool True if this order has an associated Cost of Goods Sold value.
	 */
	public function has_cogs() {
		return false;
	}

	/**
	 * Calculate the Cost of Goods Sold value and set it as the actual value for this order.
	 *
	 * @since 9.5.0
	 *
	 * @throws Throwable When the core calculation fails outside an editor save.
	 * @return float The calculated value.
	 */
	public function calculate_cogs_total_value(): float {
		if ( ! $this->has_cogs() || ! $this->cogs_is_enabled( __METHOD__ ) ) {
			return 0;
		}

		// Only the automatic invocation consumes the request to preserve line costs.
		unset( $this->added_item_calculation['failed'] );
		$automatic = isset( $this->original_cost_inputs['preserve_next'] );
		$preserve  = ! empty( $this->original_cost_inputs['preserve_next'] );
		unset( $this->original_cost_inputs['preserve_next'] );
		$previous                    = $this->preserved_cost_inputs;
		$this->preserved_cost_inputs = $preserve ? $this->original_cost_inputs : null;
		try {
			$cogs_value   = $this->calculate_cogs_total_value_core();
			$refund_costs = $this->calculated_refund_costs;
		} catch ( Throwable $e ) {
			if ( $automatic ) {
				throw $e;
			}
			if ( null !== $this->original_cost_inputs ) {
				// An extension can request a calculation inside a totals hook, outside the automatic rebuild.
				$this->original_cost_inputs['failed'] = true;
			} elseif ( null !== $this->added_item_calculation && $e instanceof WC_Data_Exception && 'woocommerce_unreadable_order_refunds' === $e->getErrorCode() ) {
				// Let the editor rebuild from persisted lines after the addition.
				unset( $this->added_item_calculation['result'] );
			} else {
				throw $e;
			}
			wc_get_logger()->error( 'Could not calculate order costs.', array( 'exception' => $e ) );
			return (float) $this->get_prop( 'cogs_total_value', 'edit' );
		} finally {
			$this->calculated_refund_costs = null;
			$this->preserved_cost_inputs   = $previous;
		}

		if ( $automatic ) {
			// The sum includes line calculations up to this point, but not those made by the order filter.
			unset( $this->original_cost_inputs['line_repriced'] );
		}
		$unfiltered = $cogs_value;
		$preserving = $preserve && empty( $this->original_cost_inputs['reprice'] );

		/**
		 * Filter to modify the Cost of Goods Sold value that gets calculated for a given order.
		 *
		 * When adding products to a completed order without coupons in the editor, the order total
		 * still reflects the previous save. An unchanged Update preserves the calculated cost.
		 * Extensions that depend on the new total must explicitly recalculate costs after totals
		 * are updated. This also reprices existing lines at current product costs.
		 *
		 * With an order cost filter or override, the editor cannot infer whether an item getter
		 * converts stored costs. It uses stored amounts for unchanged lines when adding products
		 * or deleting refunds. Extensions that need converted costs must explicitly call
		 * calculate_cogs_total_value() and save the order. This uses current product costs.
		 *
		 * @since 9.5.0
		 *
		 * @param float $value The value originally calculated.
		 * @param WC_Abstract_Order $order The order for which the value is calculated.
		 */
		$cogs_value = apply_filters( 'woocommerce_calculated_order_cogs_value', $cogs_value, $this );
		if ( null !== $this->original_cost_inputs && ( ! is_numeric( $cogs_value ) || ! empty( $this->original_cost_inputs['failed'] ) ) ) {
			$this->original_cost_inputs['failed'] = true;
			return (float) $this->get_prop( 'cogs_total_value', 'edit' );
		}
		// A pass-through filter can explicitly reprice the same order before returning.
		if ( $preserving && ! empty( $this->original_cost_inputs['reprice'] ) && (float) $unfiltered === (float) $cogs_value ) {
			return (float) $this->get_prop( 'cogs_total_value', 'edit' );
		}
		$this->set_calculated_order_cost( $cogs_value );
		if ( null !== $refund_costs && ( ! $preserve || empty( $this->original_cost_inputs['reprice'] ) ) ) {
			if ( null !== $this->original_cost_inputs ) {
				$this->original_cost_inputs['refund_costs'] = $refund_costs;
			} else {
				$this->apply_refund_costs( $refund_costs );
			}
		}
		if ( $automatic ) {
			unset( $this->original_cost_inputs['order_cost_set'] );
		}

		// An explicit calculation may depend on the final order total, even at line level.
		if ( null !== $this->original_cost_inputs && ! $preserve && empty( $this->original_cost_inputs['failed'] ) ) {
			$this->original_cost_inputs['reprice'] = true;
		}

		if ( null !== $this->added_item_calculation && ! $preserve ) {
			$this->added_item_calculation['result'] = empty( $this->added_item_calculation['failed'] )
				? OrderItemCostInputs::capture_calculation( $this )
				: null;
		}

		return $cogs_value;
	}

	/**
	 * Keep the first unsaved total through all passes, including a reset before a late calculation.
	 *
	 * @param float $value Calculated order cost.
	 */
	private function set_calculated_order_cost( float $value ): void {
		if ( null !== $this->original_cost_inputs ) {
			$prior_total = $this->original_cost_inputs['prior_total'] ?? array_intersect_key( $this->changes, array( 'cogs_total_value' => true ) );
		}
		$this->set_cogs_total_value( $value );
		if ( isset( $prior_total ) ) {
			$this->original_cost_inputs['prior_total'] = $prior_total;
		}
	}

	/**
	 * Apply or discard the unsaved costs before a write or when leaving a totals callback.
	 */
	private function finish_editor_cost_calculation(): void {
		// A late failure invalidates unsaved costs from all calculation passes before this write.
		if ( ! empty( $this->original_cost_inputs['failed'] ) ) {
			if ( isset( $this->original_cost_inputs['prior_total'] ) ) {
				unset( $this->changes['cogs_total_value'] );
				$this->changes += $this->original_cost_inputs['prior_total'];
			}
			foreach ( $this->original_cost_inputs['line_costs'] ?? array() as list( $line, $cost ) ) {
				$line->discard_failed_editor_cost( $cost );
			}
		} elseif ( isset( $this->original_cost_inputs['refund_costs'] ) ) {
			$this->apply_refund_costs( $this->original_cost_inputs['refund_costs'] );
		}
		unset( $this->original_cost_inputs['line_costs'], $this->original_cost_inputs['prior_total'], $this->original_cost_inputs['refund_costs'] );
	}

	/**
	 * Apply deductions only once the corresponding cost calculation has succeeded.
	 *
	 * @param array $costs Custom deductions by refund item ID.
	 */
	private function apply_refund_costs( array $costs ): void {
		if ( $costs ) {
			$this->update_meta_data( OrderItemCostInputs::REFUND_COSTS_META_KEY, $costs );
		} else {
			$this->delete_meta_data( OrderItemCostInputs::REFUND_COSTS_META_KEY );
		}
	}

	/**
	 * A cost calculated on the cached item is already current. A separate get_item() copy must be saved first.
	 *
	 * @internal
	 * @since 11.6.0
	 * @param WC_Order_Item    $line  Repriced line.
	 * @param ArrayObject|null $costs Calculations for the edit that read a separate copy.
	 * @param array|null       $inputs Inputs when a pending line was priced.
	 * @phpstan-param ArrayObject<int, array>|null $costs
	 */
	public function record_editor_item_cost( WC_Order_Item $line, ?ArrayObject $costs = null, ?array $inputs = null ): void {
		if ( null === $this->original_cost_inputs && null === $this->added_item_calculation && null === $this->rest_item_costs ) {
			return;
		}

		// The same item can acquire an ID before the order replaces its temporary key.
		$id   = $line->get_id();
		$item = $line;
		$meta = $this->original_cost_inputs['submitted'][ $id ]['meta'] ?? array();
		if ( null !== $costs ) {
			$group = $this->items[ $this->type_to_group( $line->get_type() ) ] ?? array();
			$item  = $group[ $id ] ?? null;
			if ( ! $item ) {
				foreach ( $group as $candidate ) {
					if ( $candidate->get_id() === $id ) {
						$item = $candidate;
						break;
					}
				}
			}
			$active = $this->tracked_item_costs();
			if ( ! $item || $active !== $costs ) {
				return;
			}
			$cached  = OrderItemCostInputs::capture( $item, array(), true );
			$changes = array_intersect_key( $line->get_changes(), $cached );
			// REST resolves the submitted metadata IDs after preparation and before calculating taxes.
			$metadata = $meta || $this->rest_item_costs || isset( $this->original_cost_inputs['posted_meta'][ $id ] ) ? $item->get_saved_cost_metadata( $line ) : array();
			if ( $changes || $metadata || ! empty( $this->saved_cost_fields[ $id ]['metadata'] ) ) {
				$previous                       = $this->saved_cost_fields[ $id ] ?? array();
				$this->saved_cost_fields[ $id ] = array(
					'item'     => $item,
					'metadata' => $metadata,
					'cached'   => $cached,
					'fields'   => $changes + ( ( $previous['cached'] ?? null ) === $cached ? $previous['fields'] : array() ),
				);
			}
			if ( null === $inputs || OrderItemCostInputs::capture( $line, $meta ) !== $inputs ) {
				return;
			}
			$item->set_cogs_value( $line->get_cogs_value( 'edit' ) );
		}
		if ( null !== $this->original_cost_inputs ) {
			if ( null === $costs ) {
				$this->original_cost_inputs['line_costs'][ spl_object_id( $line ) ] ??= array( $line, $line->get_changes()['cogs_value'] ?? null );
			}
			if ( null === $costs && ( null === $inputs || $meta ) ) {
				$inputs = ( $inputs ?? array() ) + OrderItemCostInputs::capture( $line, $meta );
			}
			$this->original_cost_inputs['priced']        ??= new SplObjectStorage();
			$this->original_cost_inputs['priced'][ $item ] = $inputs;
			$this->original_cost_inputs['line_repriced']   = true;
		}
	}

	/**
	 * Check the items save_items() will persist without calling item filters again.
	 */
	private function get_editor_item_inputs(): array {
		// Pricing a new line can save a separate copy of an earlier line.
		$inputs = array( 'saved' => $this->saved_cost_fields );
		foreach ( $this->items as $group => $lines ) {
			foreach ( $lines as $key => $item ) {
				// Loading an existing coupon during calculation is not a late cost edit.
				if ( $item instanceof WC_Order_Item_Coupon && ! $item->has_cogs() ) {
					continue;
				}
				if ( $item instanceof WC_Order_Item ) {
					$meta                     = $this->original_cost_inputs['submitted'][ $item->get_id() ]['meta'] ?? array();
					$inputs[ $group ][ $key ] = OrderItemCostInputs::capture( $item, $meta, true );
				}
			}
		}
		return $inputs;
	}

	/**
	 * Remember the starting cost and the items priced before the final callbacks.
	 *
	 * @return array{cost: float, items: array}
	 */
	private function prepare_editor_costs_for_save(): array {
		$cost  = (float) $this->get_prop( 'cogs_total_value', 'edit' );
		$items = $this->get_editor_item_inputs();
		$this->rebuild_costs_from_items();
		return array(
			'cost'  => $cost,
			'items' => $items,
		);
	}

	/**
	 * Rebuild the order cost, keeping unchanged line costs unless a submitted edit requires repricing.
	 *
	 * @param bool $late Whether callbacks changed items after the first cost check.
	 */
	private function rebuild_costs_from_items( bool $late = false ): void {
		// A saved copy can have a different product, quantity or shipping method. It must not change tax or sales calculations.
		$restore = array();
		try {
			foreach ( $this->saved_cost_fields as $id => $saved ) {
				$item = $saved['item'];
				if ( OrderItemCostInputs::capture( $item, array(), true ) !== $saved['cached'] ) {
					unset( $this->saved_cost_fields[ $id ] );
					continue;
				}
				$keys      = $this->original_cost_inputs['submitted'][ $id ]['meta'] ?? array();
				$restore[] = $item->use_saved_cost_fields( $saved['fields'], $saved['metadata'], $keys );
			}
			$this->calculate_editor_costs( $late );
		} finally {
			foreach ( $restore as $restore_fields ) {
				$restore_fields();
			}
		}
	}

	/**
	 * Compare the final cost inputs with the original sale.
	 *
	 * @param bool $late Whether callbacks changed items after the first cost check.
	 */
	private function calculate_editor_costs( bool $late ): void {
		$already_repriced = $late && ! empty( $this->original_cost_inputs['reprice'] );
		// Totals hooks can change submitted configuration after the editor has saved each row.
		if ( ! empty( $this->original_cost_inputs['submitted'] ) ) {
			foreach ( $this->get_items( array( OrderItemType::LINE_ITEM, OrderItemType::FEE, OrderItemType::SHIPPING ) ) as $item ) {
				$id     = $item->get_id();
				$fields = $this->original_cost_inputs['submitted'][ $id ]['meta'] ?? array();
				if ( ! $fields ) {
					continue;
				}
				$current = OrderItemCostInputs::capture( $item, $fields );
				$priced  = $this->original_cost_inputs['priced'][ $item ] ?? null;
				$posted  = $this->original_cost_inputs['posted_meta'][ $id ] ?? null;
				if ( $posted && empty( $this->original_cost_inputs['changed'][ $id ] ) && OrderItemCostInputs::matches_saved_fields( $current['meta'] ?? array(), $posted ) ) {
					continue;
				}
				if ( ( $current['meta'] ?? array() ) !== $fields && $current !== $priced ) {
					$this->original_cost_inputs['reprice']        = true;
					$this->original_cost_inputs['changed'][ $id ] = true;
				}
			}
		}
		if ( empty( $this->original_cost_inputs['reprice'] ) ) {
			$previous = $this->original_cost_inputs['items'] ?? array();
			$current  = OrderItemCostInputs::capture_items( $this, null, ! empty( $this->original_cost_inputs['use_getter'] ) );
			if ( null === $current ) {
				$this->original_cost_inputs['failed'] = true;
				return;
			}
			if ( $previous === $current ) {
				return;
			}
			// Reprice both sides of the sale when an existing sale or refund line changes.
			foreach ( $current as $id => $line ) {
				if ( isset( $previous[ $id ]['inputs'] ) && $previous[ $id ]['inputs'] !== $line['inputs'] ) {
					// Check each sale line against its own last calculation after totals or during a coupon-free addition.
					if ( ( $late || false === ( $this->original_cost_inputs['reapply_coupons'] ?? null ) ) && ! isset( $line['inputs']['sale_id'] ) ) {
						continue;
					}
					$this->original_cost_inputs['reprice'] = true;
					break;
				}
			}
		}
		if ( $this instanceof WC_Order && ! empty( $this->original_cost_inputs['refunds'] ) ) {
			OrderItemCostInputs::clear_refund_totals( $this->get_id() );
		}
		// A full calculation already priced the changed inputs. Reuse those prices and any later overrides.
		if ( $already_repriced ) {
			$this->original_cost_inputs['reprice'] = false;
		}
		$this->original_cost_inputs['preserve_next'] = empty( $this->original_cost_inputs['reprice'] );

		try {
			$this->calculate_cogs_total_value();
		} catch ( Throwable $e ) {
			// A failed cost callback must not prevent the editor from saving discounts and taxes.
			$this->original_cost_inputs['failed'] = true;
			wc_get_logger()->error( 'Could not calculate order costs.', array( 'exception' => $e ) );
		} finally {
			unset( $this->original_cost_inputs['preserve_next'] );
		}
	}

	/**
	 * Core method to calculate the Cost of Goods Sold value for this order:
	 * it doesn't check if COGS is enabled at class or system level, doesn't fire hooks, and doesn't set the value as the current one for the order.
	 *
	 * @return float The calculated value.
	 */
	protected function calculate_cogs_total_value_core(): float {

		$value    = 0;
		$deferred = array();
		$coupons  = $this->preserved_cost_inputs['reapply_coupons'] ?? $this->preserved_cost_inputs['rest_coupons'] ?? null;
		foreach ( array_keys( $this->item_types_to_group ) as $item_type ) {
			$order_items = $this->get_items( $item_type );
			foreach ( $order_items as $item ) {
				if ( ! $item->has_cogs() ) {
					continue;
				}

				$original    = $this->preserved_cost_inputs['items'][ $item->get_id() ] ?? null;
				$calculation = $this->preserved_cost_inputs['calculated'][ $item->get_id() ] ?? null;
				// Only a coupon-free editor addition can reuse a calculation for a changed existing product.
				if ( isset( $calculation['inputs'] ) && ! $coupons && ( ! $original || false === $coupons ) ) {
					$original = $calculation;
				}
				// A late order adjustment can reuse prices already calculated for these inputs, including unsaved products.
				$priced  = $this->preserved_cost_inputs['priced'][ $item ] ?? null;
				$inputs  = $priced ?? $original['inputs'] ?? null;
				$fields  = null !== $priced ? ( $this->original_cost_inputs['submitted'][ $item->get_id() ]['meta'] ?? array() ) : array();
				$current = null !== $this->original_cost_inputs ? OrderItemCostInputs::capture( $item, $fields ) : null;
				if ( null === $current || $current !== $inputs ) {
					if ( null !== $current ) {
						$this->original_cost_inputs['priced']        ??= new SplObjectStorage();
						$this->original_cost_inputs['priced'][ $item ] = $current;
					}
					$calculated = $this->calculate_order_item_cost( $item );
					if ( ! $calculated && null !== $this->original_cost_inputs && null === $this->preserved_cost_inputs ) {
						$value += $this->get_recorded_item_cost( $item );
						continue;
					}
				}
				if ( null === $this->preserved_cost_inputs ) {
					$value += $item->get_cogs_value();
				} else {
					$deferred[] = $item;
				}
			}
		}

		// A new line's callback can explicitly reprice earlier lines on the same order.
		foreach ( $deferred as $item ) {
			$cost   = $this->get_recorded_item_cost( $item );
			$value += $cost;
			if ( $item instanceof WC_Order_Item_Product && $item->get_id() ) {
				$this->preserved_cost_inputs['sale_costs'][ $item->get_id() ] = $cost;
			}
			if ( $item instanceof WC_Order_Item_Product && ! isset( $this->preserved_cost_inputs['items'][ $item->get_id() ] ) ) {
				// Products added by an extension can share ID zero until the order is saved.
				$id = $item->get_id();
				$this->preserved_cost_inputs['added_costs'][ $id ] = ( $this->preserved_cost_inputs['added_costs'][ $id ] ?? 0 ) + $cost;
			}
		}
		return $value;
	}

	/**
	 * Read a retained cost in the units used by this order.
	 *
	 * @param WC_Order_Item $item Item with a recorded or explicitly supplied cost.
	 */
	private function get_recorded_item_cost( WC_Order_Item $item ): float {
		$calculation = $this->original_cost_inputs['calculated'][ $item->get_id() ] ?? null;
		// A line that loaded back in its calculated units still needs the getter, even on a zero-cost sale.
		$use_getter = $calculation && OrderItemCostInputs::has_cost_conversion()
			? $calculation['cost'] === (string) $item->get_cogs_value( 'edit' )
			: ! empty( $this->original_cost_inputs['use_getter'] );
		return OrderItemCostInputs::recorded_item_cost( $item, $use_getter );
	}

	/**
	 * Get the lines and deductions recorded before the edit.
	 *
	 * @since 11.6.0
	 */
	protected function get_original_cost_inputs(): array {
		return $this->original_cost_inputs ?? $this->added_item_calculation ?? array();
	}

	/**
	 * A failed editor calculation keeps the recorded line cost so the remaining lines can still be saved.
	 *
	 * @since 11.6.0
	 * @param WC_Order_Item $item Sale or refund item.
	 */
	protected function calculate_order_item_cost( WC_Order_Item $item ): bool {
		if ( null === $this->original_cost_inputs ) {
			$calculated = $item->calculate_cogs_value();
			if ( ! $calculated && null !== $this->added_item_calculation && $this->is_missing_item_cost( $item, $this->added_item_calculation ) ) {
				$this->added_item_calculation['failed'] = true;
			}
			return $calculated;
		}

		try {
			$this->original_cost_inputs['line_costs'][ spl_object_id( $item ) ] ??= array( $item, $item->get_changes()['cogs_value'] ?? null );
			if ( $item->calculate_cogs_value() ) {
				// A later line adjustment must not revive a legacy deduction this calculation replaced.
				if ( isset( $this->original_cost_inputs['refunds']['standard'][ $item->get_id() ] ) ) {
					$this->original_cost_inputs['refunds']['repriced'][ $item->get_id() ] = true;
				}
				return true;
			}

			if ( ! $this->is_missing_item_cost( $item, $this->original_cost_inputs ) ) {
				return false;
			}
		} catch ( Throwable $e ) {
			wc_get_logger()->error( 'Could not calculate the cost of an order item.', array( 'exception' => $e ) );
		}
		$this->original_cost_inputs['failed'] = true;
		return false;
	}

	/**
	 * Check whether a failed calculation left a new or changed line without a usable cost.
	 *
	 * @param WC_Order_Item $item   Sale or refund item.
	 * @param array         $before Cost inputs before the edit.
	 */
	private function is_missing_item_cost( WC_Order_Item $item, array $before ): bool {
		$previous = $before['items'][ $item->get_id() ] ?? null;
		$current  = isset( $previous['inputs']['sale_id'] ) ? OrderItemCostInputs::refund_inputs( $item ) : OrderItemCostInputs::capture( $item, array() );
		// A newly added product can already have a saved cost for a different quantity or product.
		if ( ! $previous && isset( $before['calculated'][ $item->get_id() ]['inputs'] ) ) {
			return $current !== $before['calculated'][ $item->get_id() ]['inputs'];
		}
		// Keep the cost of a deleted product or service, but report a failed replacement.
		if ( $item instanceof WC_Order_Item_Product && ! $item->get_product()
			&& ( $previous['inputs']['product_id'] ?? 0 ) === $current['product_id']
			&& ( $previous['inputs']['variation_id'] ?? 0 ) === $current['variation_id'] ) {
			$id = $current['variation_id'] ? $current['variation_id'] : $current['product_id'];
			if ( ! $id || ! get_post( $id ) ) {
				return false;
			}
		}

		return ! empty( $before['changed'][ $item->get_id() ] )
			|| ( $previous && $current !== $previous['inputs'] )
			|| ( ! $previous && ! $item->get_cogs_value( 'edit' ) );
	}

	/**
	 * Get the value of the Cost of Goods Sold for this order.
	 *
	 * WARNING! If the Cost of Goods Sold feature is disabled this method will always return zero.
	 *
	 * @return float The current value for this order.
	 */
	public function get_cogs_total_value(): float {
		return (float) ( $this->has_cogs() && $this->cogs_is_enabled( __METHOD__ ) ? $this->get_prop( 'cogs_total_value' ) : 0 );
	}

	/**
	 * Set the value of the Cost of Goods Sold for this order.
	 *
	 * WARNING! If the Cost of Goods Sold feature is disabled this method will have no effect.
	 *
	 * @param float $value The value to set for this order.
	 * @return void
	 *
	 * @internal This method is intended for data store usage only, the value set here will be overridden by calculate_cogs_total_value.
	 */
	public function set_cogs_total_value( float $value ) {
		if ( $this->has_cogs() && $this->cogs_is_enabled( __METHOD__ ) ) {
			$this->set_prop( 'cogs_total_value', $value );
			if ( null !== $this->original_cost_inputs ) {
				// A direct override supersedes an earlier calculation in the same save.
				unset( $this->original_cost_inputs['prior_total'] );
				$this->original_cost_inputs['order_cost_set'] = true;
			}
		}
	}

	/**
	 * Return the HTML to render the total Cost of Goods Sold for the order.
	 *
	 * @param array|null $wc_price_arg Arguments to be passed to wc_price, defaults to an array containing only the currency symbol.
	 * @return string
	 */
	public function get_cogs_total_value_html( ?array $wc_price_arg = null ): string {
		if ( ! $this->cogs_is_enabled( __METHOD__ ) || ! $this->has_cogs() ) {
			return '';
		}

		$cogs_total_value = $this->get_cogs_total_value();

		/**
		 * Filter to customize the total Cost of Goods Sold (COGS) value HTML for a given order.
		 *
		 * @since 10.3.0
		 *
		 * @param string   $total_html The formatted total COGS HTML.
		 * @param float    $total      The total COGS value.
		 * @param WC_Abstract_Order $order The order object.
		 */
		return apply_filters(
			'woocommerce_order_cogs_total_value_html',
			wc_price( $cogs_total_value, $wc_price_arg ?? array( 'currency' => $this->get_currency() ) ),
			$cogs_total_value,
			$this
		);
	}
}
