<?php
/**
 * Order update ability class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain;

use Automattic\WooCommerce\Internal\Abilities\ActionableAbility;
use Automattic\WooCommerce\Internal\Abilities\ExtensibleAbilitiesRuntime;
use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\DomainAbilityHelpers;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\OrderAbilityTrait;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\OrderEditTrait;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\OrderStatusPreviewTrait;
use Automattic\WooCommerce\Internal\Admin\Orders\ItemQuantityLimits;
use Automattic\WooCommerce\Internal\Orders\OrderNoteGroup;

defined( 'ABSPATH' ) || exit;

/**
 * The WooCommerce order update ability. It runs the steps of ActionableAbility.
 * Every change stays in memory until save(), so a refusal from a later change
 * saves nothing.
 */
class OrderUpdate extends ActionableAbility {

	use DomainAbilityHelpers;
	use OrderAbilityTrait;
	use OrderEditTrait;
	use OrderStatusPreviewTrait;

	/**
	 * The status that an extension field set, for save() to change once the lines and the totals are saved.
	 *
	 * @var string|null
	 */
	private ?string $new_status = null;

	/**
	 * Ability name.
	 */
	public const ABILITY_NAME = 'woocommerce/order-update';

	/**
	 * Get the ability registration arguments.
	 *
	 * @return array
	 *
	 * @since 11.4.0
	 */
	public static function get_registration_args(): array {
		return array(
			'label'               => __( 'Update order', 'woocommerce' ),
			'description'         => __(
				'Update the addresses, customer note, payment method, product lines and shipping lines of an order. Setting the payment method charges nothing, and a later refund through the gateway goes to the new one. Fields that are not sent keep their value. Adding, removing or changing a line recalculates the totals and needs an order status that allows editing, such as on-hold. Extension data on a line can change at any status, as long as it leaves the line itself unchanged. Use the woocommerce/order-update-status ability to change the status.',
				'woocommerce'
			),
			'category'            => 'woocommerce',
			'input_schema'        => self::build_input_schema(),
			'output_schema'       => self::get_entity_output_schema( 'order', self::get_order_output_schema() ),
			'permission_callback' => array( __CLASS__, 'can_edit_order' ),
			'meta'                => array(
				'show_in_rest' => true,
				'mcp'          => array(
					'public' => true,
					'type'   => 'tool',
				),
				'annotations'  => array(
					'readonly'    => false,
					'idempotent'  => false,
					'destructive' => true,
				),
			),
		);
	}

	/**
	 * Resource that the ability changes.
	 *
	 * @return string
	 */
	public function get_resource(): string {
		return 'order';
	}

	/**
	 * Load the order to change.
	 *
	 * @param array $input Ability input.
	 * @return \WC_Order|\WP_Error
	 */
	public function load( array $input ) {
		$order = self::get_order_from_input( $input );

		if ( is_wp_error( $order ) ) {
			return $order;
		}

		if ( empty( array_diff( array_keys( $input ), array( 'id' ) ) ) ) {
			return new \WP_Error(
				'woocommerce_ability_no_fields',
				__( 'No change was sent. Send at least one order field to change, in addition to the id.', 'woocommerce' ),
				array( 'status' => 400 )
			);
		}

		return $order;
	}

	/**
	 * Change the order in memory. A refused address or line does not stop the
	 * others, and every refusal comes back in one error. The product and shipping
	 * lines that the call adds or changes are the secondary objects, of the `order_item` resource.
	 *
	 * @param \WC_Order $subject Order.
	 * @param array     $input   Ability input.
	 * @return null|\WP_Error|array<int, array{0: \WC_Order_Item, 1: array, 2: string, 3: string}>
	 */
	public function change( $subject, array $input ) {
		$this->new_status = null;
		$this->reset_line_changes( $subject );

		$refused = new \WP_Error();
		foreach ( array( 'billing', 'shipping' ) as $address_type ) {
			$error = isset( $input[ $address_type ] ) ? self::set_address( $subject, 'order', $address_type, $input[ $address_type ] ) : null;
			if ( is_wp_error( $error ) ) {
				$refused->merge_from( $error );
			}
		}

		if ( isset( $input['customer_note'] ) ) {
			$subject->set_customer_note( sanitize_textarea_field( $input['customer_note'] ) );
		}

		$error = isset( $input['payment_method'] ) ? self::set_payment_method( $subject, $input['payment_method'] ) : null;
		if ( is_wp_error( $error ) ) {
			$refused->merge_from( $error );
		}

		if ( ! empty( $input['remove_items'] ) || ! empty( $input['shipping_lines'] ) || ! empty( $input['line_items'] ) ) {
			$error = $this->editable || ! self::sends_line_changes( $input ) ? $this->change_lines( $subject, $input ) : self::order_not_editable( $subject );
			if ( is_wp_error( $error ) ) {
				$refused->merge_from( $error );
			}
		}

		return $refused->has_errors() ? $refused : $this->line_objects;
	}

	/**
	 * Check and total the lines once the field writes are applied. On an order that is not editable, the
	 * call is refused when a field adds or removes a line or changes the data of one.
	 *
	 * @param \WC_Order $subject Order.
	 * @return \WP_Error|array<int, array{0: \WC_Order_Item, 1: string, 2: string}>
	 */
	protected function after_field_writes( $subject ) {
		return $this->finish_line_changes( $subject );
	}

	/**
	 * Take the status that a field set off the order, so the order is saved and totalled with its old status first.
	 *
	 * @param object $subject Order.
	 */
	protected function after_validators( $subject ): void {
		if ( $subject instanceof \WC_Order && array_key_exists( 'status', $subject->get_changes() ) ) {
			$this->new_status = self::end_status_preview( $subject );
		}
	}

	/**
	 * Save the order, recalculate it, and change the product
	 * stock of the changed lines in the same way as the order screen. A removed line restores its stock before
	 * the save, because the save deletes the line that holds the reduced amount. After a successful save, one
	 * order note lists the stock changes, in the same format as the order screen. A status that a field set comes
	 * last, so its hooks see the saved lines and the final total, and reduce the stock once.
	 *
	 * @param \WC_Order $subject Changed order.
	 * @return null|\WP_Error
	 */
	public function save( $subject ) {
		require_once WC_ABSPATH . 'includes/admin/wc-admin-functions.php';

		$stock_notes = $this->prepare_removed_lines();

		$added = $this->add_queued_products( $subject );

		$saved = parent::save( $subject );

		if ( is_wp_error( $saved ) ) {
			foreach ( $added as $item ) {
				$item->delete();
			}
			return $saved;
		}

		$this->changed_product_lines = array_merge( $this->changed_product_lines, $added );

		$recalculated = $this->recalculate_saved_order( $subject );
		if ( is_wp_error( $recalculated ) ) {
			foreach ( $added as $item ) {
				$item->delete();
			}
			return $recalculated;
		}

		if ( in_array( $subject->get_status(), array( OrderStatus::PROCESSING, OrderStatus::COMPLETED, OrderStatus::ON_HOLD ), true ) ) {
			foreach ( $this->changed_product_lines as $item ) {
				$changed_stock = wc_maybe_adjust_line_item_product_stock( $item );
				if ( is_array( $changed_stock ) ) {
					$stock_notes[] = $item->get_name() . ' (' . $changed_stock['from'] . '&rarr;' . $changed_stock['to'] . ')';
				}
			}
		}

		if ( ! empty( $stock_notes ) ) {
			/* translators: %s item name. */
			$subject->add_order_note( sprintf( __( 'Adjusted stock: %s', 'woocommerce' ), implode( ', ', $stock_notes ) ), 0, true, array( 'note_group' => OrderNoteGroup::PRODUCT_STOCK ) );
		}

		return null === $this->new_status ? null : self::update_status( $subject, $this->new_status );
	}

	/**
	 * The ability output for the stored order, so it shows what the after-save callbacks wrote.
	 * It includes the lines, so the client gets the IDs of the lines it added.
	 *
	 * @param \WC_Order $subject Saved order.
	 * @return array|\WP_Error
	 */
	public function prepare_response( $subject ) {
		$order = self::format_saved_order_for_response( $subject, array( 'line_items', 'lines' ) );
		if ( is_wp_error( $order ) ) {
			return $order;
		}

		return array( 'order' => $order );
	}

	/**
	 * Remove and change lines in memory, and check the new lines. save() adds the new lines and
	 * recalculates the totals. Coupons apply again after a product is added, because
	 * they were applied before the new line existed. Every refused line comes
	 * back in one error, and then nothing is recalculated.
	 *
	 * @param \WC_Order $order Order.
	 * @param array     $input Ability input.
	 * @return null|\WP_Error
	 */
	private function change_lines( \WC_Order $order, array $input ): ?\WP_Error {
		$refused = new \WP_Error();
		if ( ExtensibleAbilitiesRuntime::is_enabled() ) {
			$ids = array_filter( array_column( array_merge( $input['line_items'] ?? array(), $input['shipping_lines'] ?? array() ), 'id' ) );
			foreach ( array_unique( array_diff_key( $ids, array_unique( $ids ) ) ) as $id ) {
				$refused->add(
					'woocommerce_ability_line_repeated',
					/* translators: %d: order item ID. */
					sprintf( __( 'Line %d is in the input more than once. Send every change to a line in one entry.', 'woocommerce' ), $id ),
					array( 'status' => 400 )
				);
			}
		}
		foreach ( $input['remove_items'] ?? array() as $index => $item_id ) {
			$item = $order->get_item( $item_id, false );

			if ( ! $item instanceof \WC_Order_Item_Product && ! $item instanceof \WC_Order_Item_Shipping ) {
				$refused->merge_from( self::line_not_found( $item_id ) );
				continue;
			}

			$this->removal_labels[ $item->get_id() ] = 'remove_items[' . $index . ']';
			$order->remove_item( $item_id );
		}

		foreach ( $input['shipping_lines'] ?? array() as $index => $line ) {
			$error = $this->set_shipping_line( $order, $line, 'shipping_lines[' . $index . ']' );
			if ( is_wp_error( $error ) ) {
				$refused->merge_from( $error );
			}
		}

		foreach ( $input['line_items'] ?? array() as $index => $line ) {
			if ( empty( $line['id'] ) === empty( $line['product_id'] ) ) {
				$refused->add(
					'woocommerce_ability_line_item_target_invalid',
					__( 'Each entry in line_items needs exactly one target. Send id to change a line, or product_id to add a line.', 'woocommerce' ),
					array( 'status' => 400 )
				);
				continue;
			}

			$label = 'line_items[' . $index . ']';
			$error = empty( $line['id'] ) ? $this->add_product_line( $order, $line, $label ) : $this->change_product_line( $order, $line, $label );
			if ( is_wp_error( $error ) ) {
				$refused->merge_from( $error );
			}
		}

		if ( $refused->has_errors() ) {
			return $refused;
		}

		$this->lines_sent = self::sends_line_changes( $input );

		return null;
	}

	/**
	 * Whether the input adds, removes or changes a line. An entry with only the `extensions` of a stored line does not.
	 *
	 * @param array $input Ability input.
	 * @return bool
	 */
	private static function sends_line_changes( array $input ): bool {
		if ( ! empty( $input['remove_items'] ) ) {
			return true;
		}
		foreach ( array_merge( $input['line_items'] ?? array(), $input['shipping_lines'] ?? array() ) as $line ) {
			if ( ! isset( $line['id'], $line['extensions'] ) || ! empty( array_diff_key( $line, array_flip( array( 'id', 'extensions' ) ) ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Give a product line a new quantity in memory, when the input sends one. The subtotal and the total
	 * keep their price per unit, so a custom price or a discount stays. A line that only gets `extensions`
	 * keeps its quantity.
	 *
	 * @param \WC_Order $order Order.
	 * @param array     $line  Product line input.
	 * @param string    $label Name of the line in the input, such as `line_items[0]`.
	 * @return null|\WP_Error
	 */
	private function change_product_line( \WC_Order $order, array $line, string $label ): ?\WP_Error {
		$item = $order->get_item( $line['id'], false );

		if ( ! $item instanceof \WC_Order_Item_Product ) {
			return self::line_not_found( $line['id'] );
		}

		if ( ! isset( $line['quantity'] ) && ! isset( $line['extensions'] ) ) {
			return new \WP_Error(
				'woocommerce_ability_line_item_quantity_required',
				ExtensibleAbilitiesRuntime::is_enabled()
					/* translators: %d: order item ID. */
					? sprintf( __( 'Nothing to change on line %d. Send quantity or extensions to change the line, or send its ID in remove_items to remove it.', 'woocommerce' ), $line['id'] )
					/* translators: %d: order item ID. */
					: sprintf( __( 'Nothing to change on line %d. Send quantity to change the line, or send its ID in remove_items to remove it.', 'woocommerce' ), $line['id'] ),
				array( 'status' => 400 )
			);
		}

		$this->add_line_object( $item, $line, $label );
		if ( ! isset( $line['quantity'] ) ) {
			return null;
		}

		$quantity_error = self::check_line_item_quantity( $line['quantity'] );
		if ( null !== $quantity_error ) {
			return $quantity_error;
		}
		$quantity = wc_stock_amount( $line['quantity'] );

		try {
			wc_get_container()->get( ItemQuantityLimits::class )->validate_posted_item_quantities(
				$order,
				array( 'order_item_qty' => array( $line['id'] => $quantity ) )
			);
		} catch ( \Exception $exception ) {
			return self::quantity_error( $exception );
		}

		$old_quantity = (float) $item->get_quantity();
		$ratio        = $old_quantity > 0 ? $quantity / $old_quantity : 1;

		$subtotal = (float) $item->get_subtotal() * $ratio;
		// Total first: set_total() raises a lower subtotal, which a line split from its entered price can have.
		$item->set_total( (string) ( (float) $item->get_total() * $ratio ) );
		$item->set_subtotal( (string) $subtotal );
		// Scale the taxes too, as the order screen does, so a line split from its entered price is split again at the new quantity.
		$taxes = $item->get_taxes();
		$scale = fn( $tax ) => '' === $tax ? $tax : (string) ( (float) $tax * $ratio );
		$item->set_taxes(
			array(
				'subtotal' => array_map( $scale, (array) ( $taxes['subtotal'] ?? array() ) ),
				'total'    => array_map( $scale, (array) ( $taxes['total'] ?? array() ) ),
			)
		);
		$item->set_quantity( $quantity );

		$this->changed_product_lines[] = $item;

		return null;
	}

	/**
	 * Get the ability input schema.
	 *
	 * @return array
	 */
	private static function build_input_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'id'             => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'billing'        => self::get_address_input_schema( array_merge( self::get_address_fields(), array( 'email' ) ) ),
				'shipping'       => self::get_address_input_schema( self::get_address_fields() ),
				'customer_note'  => array( 'type' => 'string' ),
				'payment_method' => self::get_payment_method_input_schema(),
				'line_items'     => array(
					'type'        => 'array',
					'description' => __( 'Send id and quantity to change a line, or product_id and quantity to add one. A variation uses its own ID as product_id.', 'woocommerce' ),
					'minItems'    => 1,
					'items'       => array(
						'type'                 => 'object',
						'properties'           => self::add_line_extensions_schema(
							array(
								'id'         => array(
									'type'    => 'integer',
									'minimum' => 1,
								),
								'product_id' => array(
									'type'    => 'integer',
									'minimum' => 1,
								),
								'quantity'   => self::get_line_item_quantity_input_schema(),
							),
							'line_item'
						),
						'additionalProperties' => false,
					),
				),
				'shipping_lines' => array(
					'type'        => 'array',
					'description' => __( 'Send id to change a line. Without id, this adds a line, which needs method_title.', 'woocommerce' ),
					'minItems'    => 1,
					'items'       => array(
						'type'                 => 'object',
						'properties'           => self::add_line_extensions_schema(
							array(
								'id'           => array(
									'type'    => 'integer',
									'minimum' => 1,
								),
								'method_id'    => array( 'type' => 'string' ),
								'method_title' => array( 'type' => 'string' ),
								'total'        => array( 'type' => 'string' ),
							),
							'shipping'
						),
						'additionalProperties' => false,
					),
				),
				'remove_items'   => array(
					'type'        => 'array',
					'description' => __( 'IDs of the product and shipping lines to remove.', 'woocommerce' ),
					'minItems'    => 1,
					'items'       => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
			),
			'required'             => array( 'id' ),
			'additionalProperties' => false,
		);
	}
}
