<?php
/**
 * Order edit trait file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain\Traits;

use Automattic\WooCommerce\Enums\ProductType;
use Automattic\WooCommerce\Internal\Abilities\ExtensibleAbilitiesRuntime;
use Automattic\WooCommerce\Internal\Admin\Orders\ItemQuantityLimits;
use Automattic\WooCommerce\Internal\Tax\EnteredLinePrice;
use Automattic\WooCommerce\Utilities\NumberUtil;

defined( 'ABSPATH' ) || exit;

/**
 * Address and line rules of the abilities that write an order, as the order screen applies them. The address
 * and line changes stay in memory until the ability saves. The new product lines and the totals wait for the
 * save, which uses the order methods that save. A class that uses this trait also uses OrderAbilityTrait.
 */
trait OrderEditTrait {

	use AddressInputTrait;
	use PaymentGatewayAbilityTrait;

	/**
	 * Product lines that are new, or whose quantity the input or a field sets, for a stock change after the save.
	 *
	 * @var array<int, \WC_Order_Item_Product>
	 */
	private array $changed_product_lines = array();

	/**
	 * Whether recalculate_saved_order() recalculates with the methods that save, and which ones.
	 *
	 * @var string|null `coupons`, `totals` or null.
	 */
	private ?string $recalculate_after_save = null;

	/**
	 * Product lines that wait for the save. order-update adds them with WC_Order::add_product(), and order-create
	 * attaches them to the new order. With the feature on, order-update also keeps the line that the validators see,
	 * and its values before the extension fields were set.
	 *
	 * @var array<int, array{0: \WC_Product, 1: int|float, 2?: \WC_Order_Item_Product, 3?: array}>
	 */
	private array $products_to_add = array();

	/**
	 * Product and shipping lines that the input names, as secondary objects of the `order_item` resource, with
	 * their `extensions` input and their name in the input. The save of the order saves them.
	 *
	 * @var array<int, array{0: \WC_Order_Item, 1: array, 2: string, 3: string}>
	 */
	private array $line_objects = array();

	/**
	 * Whether the input adds, removes or changes lines, so the totals are recalculated as the REST API does.
	 *
	 * @var bool
	 */
	private bool $lines_sent = false;

	/**
	 * Whether the lines of the order can change, by the status that it has before the call.
	 *
	 * @var bool
	 */
	private bool $editable = true;

	/**
	 * The lines of the order before change(), keyed by ID, to find the lines that the call removed.
	 *
	 * @var array<int, \WC_Order_Item>
	 */
	private array $lines_at_start = array();

	/**
	 * Names of the removed lines in the input, keyed by ID, such as `remove_items[0]`.
	 *
	 * @var array<int, string>
	 */
	private array $removal_labels = array();

	/**
	 * Lines that the call removes, from remove_items or from a field write, keyed by ID.
	 *
	 * @var array<int, \WC_Order_Item>
	 */
	private array $removed_lines = array();

	/**
	 * Copies of the removed lines as they were before the save deleted them, with their IDs.
	 *
	 * @var array<int, \WC_Order_Item>
	 */
	private array $deleted_lines = array();

	/**
	 * Forget the line changes of an earlier call, since the ability object is reused, and remember the lines
	 * that the order has before this call changes it.
	 *
	 * @param \WC_Order $order Order.
	 */
	private function reset_line_changes( \WC_Order $order ): void {
		$this->changed_product_lines  = array();
		$this->recalculate_after_save = null;
		$this->products_to_add        = array();
		$this->line_objects           = array();
		$this->lines_sent             = false;
		$this->lines_at_start         = $order->get_id() ? self::lines_by_id( $order->get_items( self::line_types() ) ) : array();
		$this->removal_labels         = array();
		$this->removed_lines          = array();
		$this->deleted_lines          = array();
		$this->editable               = 0 === $order->get_id() || $order->is_editable();
	}

	/**
	 * Once the field writes are applied, compare the lines with the lines at the start, whichever of the input,
	 * an order field or a line field changed them. A line that is new, removed or has new line data, such as a
	 * price, a quantity or a product, changes the order. Meta data does not. On a saved order that is not
	 * editable, such a change is refused. A change to a coupon line is refused on every order.
	 * Otherwise the save calculates the totals, with a line or a price that a `stage_callback` added.
	 *
	 * @param \WC_Order $order Order.
	 * @return \WP_Error|array<int, array{0: \WC_Order_Item, 1: string, 2: string}> The lines of the order that the input
	 *         names, or that a field write added or changed, for their validators and save callbacks.
	 */
	private function finish_line_changes( \WC_Order $order ) {
		$lines = $order->get_items( self::line_types() );
		// The lines of the order decide what is saved, so a new line that a field removed is not added.
		$this->products_to_add = array_values( array_filter( $this->products_to_add, static fn( $entry ) => ! isset( $entry[2] ) || in_array( $entry[2], $lines, true ) ) );

		$this->line_objects = array_values( array_filter( $this->line_objects, static fn( $entry ) => in_array( $entry[0], $lines, true ) ) );

		$this->changed_product_lines = array_values( array_filter( $this->changed_product_lines, static fn( $item ) => in_array( $item, $lines, true ) ) );

		$named    = array_column( $this->line_objects, 0 );
		$previews = array_column( $this->products_to_add, 2 );
		$saving   = array_map( static fn( $entry ) => array( $entry[0], $entry[2], $entry[3] ), $this->line_objects );
		$changed  = ! empty( $this->products_to_add );

		$product_added   = $changed;
		$coupons_changed = false;
		foreach ( $lines as $item ) {
			$is_product = $item instanceof \WC_Order_Item_Product;
			$is_coupon  = $item instanceof \WC_Order_Item_Coupon;
			if ( in_array( $item, $previews, true ) ) {
				continue;
			}
			if ( ! isset( $this->lines_at_start[ $item->get_id() ] ) ) {
				$changed         = true;
				$product_added   = $product_added || $is_product;
				$coupons_changed = $coupons_changed || $is_coupon;
				if ( $is_product ) {
					$this->changed_product_lines[] = $item;
				}
			} elseif ( self::has_new_values( $item ) ) {
				$changed         = true;
				$coupons_changed = $coupons_changed || $is_coupon;
				if ( $is_product && array_key_exists( 'quantity', $item->get_changes() ) && ! in_array( $item, $this->changed_product_lines, true ) ) {
					$this->changed_product_lines[] = $item;
				}
			} else {
				continue;
			}
			if ( ! in_array( $item, $named, true ) ) {
				$saving[] = array( $item, 'order_item', self::line_label( $item ) );
			}
		}
		$this->removed_lines = array_diff_key( $this->lines_at_start, self::lines_by_id( $lines ) );
		$changed             = $changed || ! empty( $this->removed_lines );
		foreach ( $this->removed_lines as $item ) {
			$coupons_changed = $coupons_changed || $item instanceof \WC_Order_Item_Coupon;
		}

		if ( ! $this->editable ) {
			return $changed ? self::order_not_editable( $order ) : $saving;
		}
		if ( $coupons_changed ) {
			return self::coupon_line_changed();
		}
		if ( $changed || $this->lines_sent ) {
			$this->stage_line_totals( $order, $product_added );
		}
		return $saving;
	}

	/**
	 * The lines that the call removes, for the validators of the `order_item` resource.
	 *
	 * @return array<int, array{0: \WC_Order_Item, 1: string, 2: string}>
	 */
	protected function get_objects_to_delete(): array {
		$entries = array();
		foreach ( $this->removed_lines as $id => $item ) {
			$entries[] = array( $item, 'order_item', $this->removal_labels[ $id ] ?? self::line_label( $item ) );
		}
		return $entries;
	}

	/**
	 * The lines that the save removed, for the save callbacks of the `order_item` resource.
	 *
	 * @return array<int, array{0: \WC_Order_Item, 1: string}>
	 */
	protected function get_deleted_objects(): array {
		return array_map( static fn( \WC_Order_Item $item ): array => array( $item, 'order_item' ), $this->deleted_lines );
	}

	/**
	 * Before the save deletes the removed lines, keep a copy of each with its ID for the save callbacks, and
	 * give back the stock of the removed product lines, because the save deletes the line that holds the
	 * reduced amount.
	 *
	 * @return string[] The stock changes, for the order note.
	 */
	private function prepare_removed_lines(): array {
		$this->deleted_lines = array_values( array_map( static fn( \WC_Order_Item $item ) => clone $item, $this->removed_lines ) );

		$notes = array();
		foreach ( $this->removed_lines as $item ) {
			$changed_stock = $item instanceof \WC_Order_Item_Product ? wc_maybe_adjust_line_item_product_stock( $item, 0 ) : false;
			if ( is_array( $changed_stock ) ) {
				$notes[] = $item->get_name() . ' &ndash; ' . $changed_stock['from'] . '&rarr;' . $changed_stock['to'];
			}
		}
		return $notes;
	}

	/**
	 * Key the stored lines by their ID, because a `woocommerce_order_get_items` filter can change the keys.
	 *
	 * @param array<int|string, \WC_Order_Item> $lines Order lines.
	 * @return array<int, \WC_Order_Item>
	 */
	private static function lines_by_id( array $lines ): array {
		$by_id = array();
		foreach ( $lines as $item ) {
			if ( $item->get_id() ) {
				$by_id[ $item->get_id() ] = $item;
			}
		}
		return $by_id;
	}

	/**
	 * Whether a stored line has new line data. An amount set to the value it has, such as `10.00` for `10`, is not new.
	 *
	 * @param \WC_Order_Item $item Order line.
	 * @return bool
	 */
	private static function has_new_values( \WC_Order_Item $item ): bool {
		$amounts = array( 'subtotal', 'subtotal_tax', 'total', 'total_tax', 'taxes', 'amount', 'discount', 'discount_tax' );
		$stored  = $item->get_data();
		foreach ( $item->get_changes() as $name => $value ) {
			if ( ! in_array( $name, $amounts, true ) || ! self::is_same_amount( $stored[ $name ] ?? null, $value ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether two amounts, or two arrays of amounts such as the taxes of a line, are the same number.
	 *
	 * @param mixed $stored Stored amount.
	 * @param mixed $value  New amount.
	 * @return bool
	 */
	private static function is_same_amount( $stored, $value ): bool {
		if ( is_array( $stored ) && is_array( $value ) ) {
			foreach ( array_keys( $stored + $value ) as $key ) {
				if ( ! self::is_same_amount( $stored[ $key ] ?? null, $value[ $key ] ?? null ) ) {
					return false;
				}
			}
			return true;
		}
		if ( is_numeric( $stored ) && is_numeric( $value ) ) {
			return NumberUtil::round( (float) $stored, wc_get_rounding_precision() ) === NumberUtil::round( (float) $value, wc_get_rounding_precision() );
		}
		return $stored === $value;
	}

	/**
	 * The types of line that the abilities compare, and that a field write may add or remove.
	 *
	 * @return string[]
	 */
	private static function line_types(): array {
		return array( 'line_item', 'shipping', 'fee', 'coupon' );
	}

	/**
	 * The name in refusals of a line that the input does not name: its ID, or the name of a new line.
	 *
	 * @param \WC_Order_Item $item Order line.
	 * @return string
	 */
	private static function line_label( \WC_Order_Item $item ): string {
		return $item->get_id() ? 'line ' . $item->get_id() : 'new line "' . $item->get_name() . '"';
	}

	/**
	 * The refusal of a coupon line that a field added, removed or changed, because the line alone does not update the
	 * usage of the coupon or check its limits. WC_Order::apply_coupon() and WC_Order::remove_coupon() do.
	 *
	 * @return \WP_Error
	 */
	private static function coupon_line_changed(): \WP_Error {
		return new \WP_Error(
			'woocommerce_ability_coupon_line_changed',
			__( 'An extension field changed a coupon line of the order directly, so nothing was saved. The extension must call apply_coupon() or remove_coupon() on the order in its after_save_callback, which also update the coupon usage.', 'woocommerce' ),
			array( 'status' => 500 )
		);
	}

	/**
	 * The refusal of a change to the lines of an order that is not editable.
	 *
	 * @param \WC_Order $order Order.
	 * @return \WP_Error
	 */
	private static function order_not_editable( \WC_Order $order ): \WP_Error {
		return new \WP_Error(
			'woocommerce_order_not_editable',
			sprintf(
				/* translators: %s: order status slug. */
				__( 'The lines of an order with the "%s" status cannot change. Move the order to an editable status, such as on-hold, with the woocommerce/order-update-status ability, then send the change again.', 'woocommerce' ),
				$order->get_base_data()['status']
			),
			array( 'status' => 400 )
		);
	}

	/**
	 * Add a line to the secondary objects of the call, with the `extensions` of its input.
	 *
	 * @param \WC_Order_Item $item  Order line.
	 * @param array          $line  Line input.
	 * @param string         $label Name of the line in the input, such as `line_items[0]`.
	 */
	private function add_line_object( \WC_Order_Item $item, array $line, string $label ): void {
		$this->line_objects[] = array( $item, $line['extensions'] ?? array(), 'order_item', $label );
	}

	/**
	 * Add the `extensions` input of the `order_item` fields that apply to a type of line, when the feature is on.
	 *
	 * @param array<string, array> $properties Properties of one line.
	 * @param string               $item_type  Order item type of the line, such as `line_item` or `shipping`.
	 * @return array<string, array>
	 */
	private static function add_line_extensions_schema( array $properties, string $item_type ): array {
		if ( ExtensibleAbilitiesRuntime::is_enabled() ) {
			$properties['extensions'] = ExtensibleAbilitiesRuntime::get_input_schema( 'order_item', self::order_item_field_filter( array( $item_type ) ) );
		}
		return $properties;
	}

	/**
	 * Say what is wrong with each bad extension field of the input and of its lines. The message of a line
	 * starts with the line, as `line_items[0]: `.
	 *
	 * @param array $input Ability input that the schema refused.
	 * @return string[]
	 */
	protected function get_field_refusals( array $input ): array {
		$refusals   = parent::get_field_refusals( $input );
		$properties = $this->get_input_schema()['properties'] ?? array();
		foreach ( array(
			'line_items'     => 'line_item',
			'shipping_lines' => 'shipping',
		) as $key => $item_type ) {
			if ( ! isset( $properties[ $key ]['items']['properties']['extensions'] ) || ! is_array( $input[ $key ] ?? null ) ) {
				continue;
			}
			foreach ( $input[ $key ] as $index => $line ) {
				foreach ( self::describe_bad_fields( $line['extensions'] ?? null, 'order_item', self::order_item_field_filter( array( $item_type ) ) ) as $message ) {
					$refusals[] = $key . '[' . $index . ']: ' . $message;
				}
			}
		}
		return $refusals;
	}

	/**
	 * Leave the totals for recalculate_saved_order() after the lines changed. Coupons apply again after a
	 * product is added, because they were applied before the new line existed.
	 *
	 * @param \WC_Order $order         Order.
	 * @param bool      $product_added Whether a product line was added.
	 */
	private function stage_line_totals( \WC_Order $order, bool $product_added ): void {
		$recalculate_coupons = $product_added && ! empty( $order->get_items( 'coupon' ) );

		$this->recalculate_after_save = $recalculate_coupons ? 'coupons' : 'totals';
	}

	/**
	 * Add the product lines that add_product_line() left for the save.
	 * WC_Order::add_product() saves each line right away.
	 *
	 * @param \WC_Order $order Order.
	 * @return array<int, \WC_Order_Item_Product> The added lines, to delete when the order save fails.
	 */
	private function add_queued_products( \WC_Order $order ): array {
		// All of them first, because a callback that saves the order while a line is added would store the other previews.
		foreach ( array_filter( array_column( $this->products_to_add, 2 ) ) as $preview ) {
			self::drop_preview( $order, $preview );
		}

		$added = array();
		foreach ( $this->products_to_add as $entry ) {
			$preview = $entry[2] ?? null;
			$item    = $order->get_item( $order->add_product( $entry[0], $entry[1], array( 'order' => $order ) ), false );
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			if ( null !== $preview && isset( $entry[3] ) ) {
				self::become_saved_line( $preview, $item->get_id(), $entry[3] );
				$order->add_item( $preview );
				$item = $preview;
			}
			$added[] = $item;
		}

		return $added;
	}

	/**
	 * Build a product line in memory, with the values that WC_Order::add_product() gives a line. set_props() keeps
	 * the default of a value that the line refuses, such as a tax class that does not exist.
	 *
	 * @param \WC_Order   $order    Order.
	 * @param \WC_Product $product  Product.
	 * @param int         $quantity Quantity.
	 * @return \WC_Order_Item_Product
	 */
	private static function build_product_line( \WC_Order $order, \WC_Product $product, int $quantity ): \WC_Order_Item_Product {
		$total = wc_get_price_excluding_tax(
			$product,
			array(
				'qty'   => $quantity,
				'order' => $order,
			)
		);

		$item = new \WC_Order_Item_Product();
		$item->set_props(
			array(
				'product'  => $product,
				'quantity' => $quantity,
				'subtotal' => $total,
				'total'    => $total,
				'order'    => $order,
			)
		);
		$item->set_backorder_meta();
		// A line priced from its product is split from that price when the order's taxes are calculated.
		wc_get_container()->get( EnteredLinePrice::class )->record_priced_line( $item, $product, $order, array() );
		return $item;
	}

	/**
	 * Take a line that only the validators needed out of the order. WC_Order::remove_item() would delete it on the
	 * save, after it became the saved line.
	 *
	 * @param \WC_Order              $order Order.
	 * @param \WC_Order_Item_Product $line  Line.
	 */
	private static function drop_preview( \WC_Order $order, \WC_Order_Item_Product $line ): void {
		( function () use ( $line ) {
			foreach ( $this->items as $key => $items ) {
				$this->items[ $key ] = array_filter( (array) $items, static fn( $item ) => $item !== $line );
			}
		} )->call( $order );
	}

	/**
	 * The properties and the meta of a line.
	 *
	 * @param \WC_Order_Item_Product $item Line.
	 * @return array{0: array, 1: array<string, array>}
	 */
	private static function line_values( \WC_Order_Item_Product $item ): array {
		$meta = array();
		foreach ( $item->get_meta_data() as $entry ) {
			$meta[ $entry->key ][] = $entry->value;
		}
		return array( array_diff_key( array_replace( $item->get_data(), $item->get_changes() ), array_flip( array( 'id', 'order_id', 'meta_data' ) ) ), $meta );
	}

	/**
	 * Turn a previewed line into the line that add_product() saved, and keep what the field writes changed on it. The
	 * object stays the same, so the save callbacks find the fields that were sent for it.
	 *
	 * @param \WC_Order_Item_Product $preview Previewed line.
	 * @param int                    $id      ID of the saved line.
	 * @param array                  $before  Values of the previewed line before the field writes.
	 */
	private static function become_saved_line( \WC_Order_Item_Product $preview, int $id, array $before ): void {
		list( $props, $meta ) = self::line_values( $preview );
		$preview->set_id( $id );
		$preview->set_object_read( false );
		\WC_Data_Store::load( 'order-item-product' )->read( $preview );
		$preview->read_meta_data( true );

		$preview->set_props( array_filter( $props, static fn( $value, $name ) => $value !== $before[0][ $name ], ARRAY_FILTER_USE_BOTH ) );
		foreach ( array_keys( $meta + $before[1] ) as $key ) {
			if ( ( $meta[ $key ] ?? null ) === ( $before[1][ $key ] ?? null ) ) {
				continue;
			}
			$preview->delete_meta_data( $key );
			foreach ( $meta[ $key ] ?? array() as $value ) {
				$preview->add_meta_data( $key, $value );
			}
		}
	}

	/**
	 * Recalculate the saved order with the methods that save, when stage_line_totals() left it for later.
	 * Each step is checked on its own, because the next save clears the error of a failed one.
	 *
	 * @param \WC_Order $order Saved order.
	 * @return null|\WP_Error
	 */
	private function recalculate_saved_order( \WC_Order $order ): ?\WP_Error {
		$steps = array();
		if ( 'coupons' === $this->recalculate_after_save ) {
			if ( $order->get_prices_include_tax() ) {
				$steps[] = array( $order, 'calculate_taxes' );
			}
			$steps[] = array( $order, 'recalculate_coupons' );
		} elseif ( 'totals' === $this->recalculate_after_save ) {
			$steps[] = array( $order, 'calculate_totals' );
		}

		foreach ( $steps as $step ) {
			$step();
			$error = $order->get_last_save_error();
			if ( null !== $error ) {
				wc_get_logger()->error(
					sprintf( 'Ability "%s" failed to save the recalculated order: %s', $this->get_name(), $error->getMessage() ),
					array( 'source' => 'woocommerce-abilities' )
				);
				return self::save_failed();
			}
		}

		return null;
	}

	/**
	 * Change a shipping line in memory, or add a new one when the line has no ID.
	 *
	 * @param \WC_Order $order Order.
	 * @param array     $line  Shipping line input.
	 * @param string    $label Name of the line in the input, such as `shipping_lines[0]`.
	 * @return null|\WP_Error
	 */
	private function set_shipping_line( \WC_Order $order, array $line, string $label ): ?\WP_Error {
		// wc_format_decimal() drops the exponent of a number such as 1e3, which changes its value.
		if ( isset( $line['total'] ) && ( ! is_numeric( $line['total'] ) || false !== stripos( (string) $line['total'], 'e' ) || (float) $line['total'] < 0 ) ) {
			return new \WP_Error(
				'woocommerce_order_shipping_line_total_invalid',
				/* translators: %s: shipping total sent by the client. */
				sprintf( __( '"%s" is not a valid shipping total. Send a decimal number that is not negative, such as 9.99.', 'woocommerce' ), $line['total'] ),
				array( 'status' => 400 )
			);
		}

		if ( empty( $line['id'] ) ) {
			if ( empty( $line['method_title'] ) ) {
				return new \WP_Error(
					'woocommerce_ability_shipping_line_method_title_required',
					__( 'A new shipping line needs a method_title. Send method_title, or send the id of the shipping line to change.', 'woocommerce' ),
					array( 'status' => 400 )
				);
			}

			$item = new \WC_Order_Item_Shipping();
		} else {
			$item = $order->get_item( $line['id'], false );

			if ( ! $item instanceof \WC_Order_Item_Shipping ) {
				return self::line_not_found( $line['id'] );
			}
		}

		if ( isset( $line['method_id'] ) ) {
			$item->set_method_id( sanitize_text_field( $line['method_id'] ) );
		}

		if ( isset( $line['method_title'] ) ) {
			$item->set_method_title( sanitize_text_field( $line['method_title'] ) );
		}

		if ( isset( $line['total'] ) ) {
			$item->set_total( wc_format_decimal( $line['total'] ) );
		}

		if ( empty( $line['id'] ) ) {
			$order->add_item( $item );
		}
		$this->add_line_object( $item, $line, $label );

		return null;
	}

	/**
	 * Set the payment method and its title in memory. Only an enabled gateway is accepted. Nothing is charged
	 * or captured: the gateway only names how the order was paid. The gateway the order already has changes
	 * nothing, so a title that a gateway set for this order stays.
	 *
	 * @param \WC_Order $order      Order.
	 * @param string    $gateway_id Gateway ID sent by the client.
	 * @return null|\WP_Error
	 */
	private static function set_payment_method( \WC_Order $order, string $gateway_id ): ?\WP_Error {
		if ( '' !== $gateway_id && $order->get_payment_method() === $gateway_id ) {
			return null;
		}

		$enabled = array_filter(
			WC()->payment_gateways()->payment_gateways(),
			static fn( $gateway ) => $gateway instanceof \WC_Payment_Gateway && 'yes' === $gateway->enabled
		);

		if ( ! isset( $enabled[ $gateway_id ] ) ) {
			if ( empty( $enabled ) ) {
				/* translators: %s: payment gateway ID sent by the client. */
				$message = sprintf( __( '"%s" is not an enabled payment gateway, and the store has no enabled payment gateways. Enable one with the woocommerce/payment-gateway-update ability, or leave out payment_method.', 'woocommerce' ), $gateway_id );
			} else {
				/* translators: 1: payment gateway ID sent by the client, 2: comma-separated list of gateway IDs. */
				$message = sprintf( __( '"%1$s" is not an enabled payment gateway. Send one of: %2$s.', 'woocommerce' ), $gateway_id, implode( ', ', array_map( 'strval', array_keys( $enabled ) ) ) );
			}

			return new \WP_Error( 'woocommerce_order_payment_method_invalid', $message, array( 'status' => 400 ) );
		}

		$order->set_payment_method( $gateway_id );
		$order->set_payment_method_title( self::get_payment_gateway_title( $enabled[ $gateway_id ] ) );

		return null;
	}

	/**
	 * Input schema of payment_method, shared by order-create and order-update.
	 *
	 * @return array<string, string>
	 */
	private static function get_payment_method_input_schema(): array {
		return array(
			'type'        => 'string',
			'description' => __( 'ID of an enabled payment gateway, such as bacs or cheque, to record how the order was paid. Sets the payment method title from the gateway. Nothing is charged. Use the woocommerce/payment-gateways-query ability to list the gateways.', 'woocommerce' ),
		);
	}

	/**
	 * Check a new product line. The line waits for the save of the ability. With the feature on, the order also
	 * gets it in memory, for its fields and the validators.
	 *
	 * @param \WC_Order $order Order.
	 * @param array     $line  Product line input.
	 * @param string    $label Name of the line in the input, such as `line_items[0]`.
	 * @return null|\WP_Error
	 */
	private function add_product_line( \WC_Order $order, array $line, string $label ): ?\WP_Error {
		$product  = wc_get_product( $line['product_id'] );
		$quantity = $line['quantity'] ?? 1;

		if ( ! $product instanceof \WC_Product ) {
			return new \WP_Error(
				'woocommerce_order_product_not_found',
				/* translators: %d: product ID. */
				sprintf( __( 'Product %d does not exist. Use the woocommerce/products-query ability to find the product ID.', 'woocommerce' ), $line['product_id'] ),
				array( 'status' => 400 )
			);
		}

		if ( $product->is_type( ProductType::VARIABLE ) ) {
			return new \WP_Error(
				'woocommerce_order_product_variable',
				/* translators: %d: product ID. */
				sprintf( __( 'Product %d is a variable product and cannot be added. Send the ID of one of its variations as product_id.', 'woocommerce' ), $line['product_id'] ),
				array( 'status' => 400 )
			);
		}

		$quantity_error = self::check_line_item_quantity( $quantity );
		if ( null !== $quantity_error ) {
			return $quantity_error;
		}
		$quantity = wc_stock_amount( $quantity );

		try {
			wc_get_container()->get( ItemQuantityLimits::class )->validate_new_item_quantity( $quantity, $product );
		} catch ( \Exception $exception ) {
			return self::quantity_error( $exception );
		}

		if ( ExtensibleAbilitiesRuntime::is_enabled() ) {
			$item = self::build_product_line( $order, $product, $quantity );
			$order->add_item( $item );
			if ( $order->get_id() > 0 ) {
				$this->products_to_add[] = array( $product, $quantity, $item, self::line_values( $item ) );
			}
			$this->add_line_object( $item, $line, $label );
		} else {
			$this->products_to_add[] = array( $product, $quantity );
		}

		return null;
	}

	/**
	 * Build the error for a line that the order does not have.
	 *
	 * @param int $item_id Order item ID sent by the client.
	 * @return \WP_Error
	 */
	private static function line_not_found( int $item_id ): \WP_Error {
		return new \WP_Error(
			'woocommerce_order_line_not_found',
			/* translators: %d: order item ID. */
			sprintf( __( 'Item %d is not a line of this order that this ability can change. Use the woocommerce/orders-query ability with include_line_items and include_lines to read the IDs of the product and shipping lines.', 'woocommerce' ), $item_id ),
			array( 'status' => 400 )
		);
	}

	/**
	 * A number, since a woocommerce_stock_amount filter can let the store keep fractional quantities.
	 *
	 * @return array
	 */
	private static function get_line_item_quantity_input_schema(): array {
		return array(
			'type'        => 'number',
			'description' => __( 'Greater than 0. A whole number unless the store sells fractional quantities.', 'woocommerce' ),
			'minimum'     => 0,
		);
	}

	/**
	 * Refuse a quantity of 0 or below, or one the store would round, such as 1.5 where the stock amount filter keeps whole units.
	 *
	 * @param int|float $quantity Quantity sent by the client.
	 * @return null|\WP_Error
	 */
	private static function check_line_item_quantity( $quantity ): ?\WP_Error {
		if ( $quantity > 0 && (float) wc_stock_amount( $quantity ) === (float) $quantity ) {
			return null;
		}

		return new \WP_Error(
			'woocommerce_ability_order_line_item_quantity_invalid',
			wc_is_stock_amount_integer()
				? __( 'Quantity must be a whole number greater than 0.', 'woocommerce' )
				: __( 'Quantity must be greater than 0.', 'woocommerce' ),
			array( 'status' => 400 )
		);
	}

	/**
	 * Build the error for a quantity below the minimum of a product.
	 *
	 * @param \Exception $exception The refusal of ItemQuantityLimits, which names the product and the minimum.
	 * @return \WP_Error
	 */
	private static function quantity_error( \Exception $exception ): \WP_Error {
		return new \WP_Error( 'woocommerce_order_line_item_quantity_invalid', $exception->getMessage(), array( 'status' => 400 ) );
	}
}
