<?php
/**
 * Order create ability class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain;

use Automattic\WooCommerce\Internal\Abilities\ActionableAbility;
use Automattic\WooCommerce\Internal\Abilities\ExtensibleAbilitiesRuntime;
use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\DomainAbilityHelpers;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\OrderAbilityTrait;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\OrderEditTrait;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\StagedOrderChangeTrait;
use Automattic\WooCommerce\Internal\Email\HeldEmails;
use Automattic\WooCommerce\Internal\Tax\EnteredLinePrice;
use Automattic\WooCommerce\Internal\Utilities\DatabaseTransaction;
use Automattic\WooCommerce\Internal\Utilities\Users;

defined( 'ABSPATH' ) || exit;

/**
 * The WooCommerce order create ability. The order starts at pending and moves to the sent or default
 * status on its save, so the status hooks run as on the order screen: a paid status reduces the stock
 * and sends the emails.
 */
class OrderCreate extends ActionableAbility {

	use DomainAbilityHelpers;
	use OrderAbilityTrait;
	use StagedOrderChangeTrait {
		finish_change as finish_staged_change;
	}
	use OrderEditTrait;

	/**
	 * Ability name.
	 */
	public const ABILITY_NAME = 'woocommerce/order-create';

	/**
	 * The created_via value of the orders that this ability creates.
	 */
	public const CREATED_VIA = 'ability';

	/**
	 * Status that the input sent, or the default status. save() applies it once the order has an ID.
	 *
	 * @var string
	 */
	private string $status = '';

	/**
	 * Whether change() staged the status. The save then keeps the staged status, which a stage_callback may have changed.
	 *
	 * @var bool
	 */
	private bool $was_staged = false;

	/**
	 * True while the current call holds its emails in a HeldEmails frame that is still open.
	 *
	 * @var bool
	 */
	private bool $holding_emails = false;

	/**
	 * Get the ability registration arguments.
	 *
	 * @return array
	 *
	 * @since 11.4.0
	 */
	public static function get_registration_args(): array {
		return array(
			'label'               => __( 'Create order', 'woocommerce' ),
			'description'         => __(
				'Create an order, as the order screen does, for example for a phone order. Without customer_id, the order is a guest order. payment_method records how the order was paid, for example by bank transfer, and charges nothing. Without status, the order gets the default status of the store, which is pending payment unless an extension changes it. A processing, on-hold or completed status reduces the stock of the products and sends the order emails to the store and the customer, so confirm the status before you send it.',
				'woocommerce'
			),
			'category'            => 'woocommerce',
			'input_schema'        => self::build_input_schema(),
			'output_schema'       => self::get_entity_output_schema( 'order', self::get_order_output_schema() ),
			'permission_callback' => array( __CLASS__, 'can_create_order' ),
			'meta'                => array(
				'show_in_rest' => true,
				'mcp'          => array(
					'public' => true,
					'type'   => 'tool',
				),
				'annotations'  => array(
					'readonly'    => false,
					'idempotent'  => false,
					'destructive' => false,
				),
			),
		);
	}

	/**
	 * Check that the user may create orders.
	 *
	 * @return bool
	 *
	 * @since 11.4.0
	 */
	public static function can_create_order(): bool {
		return wc_rest_check_post_permissions( 'shop_order', 'create' );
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
	 * Create the order and hold the transactional emails its save triggers until the order is saved, so a rollback
	 * drops them. finish_change() releases them once the write is kept, or prepare_response() with the
	 * extensible_abilities feature off. Without a transaction nothing rolls back, so the emails go out at once.
	 *
	 * @param mixed $input Ability input.
	 * @return mixed The ability output, or a WP_Error.
	 */
	public function execute_change( $input = null ) {
		if ( ! DatabaseTransaction::is_enabled() ) {
			return parent::execute_change( $input );
		}

		$held_emails          = wc_get_container()->get( HeldEmails::class );
		$outer_holding_emails = $this->holding_emails;
		$held_emails->start();
		$this->holding_emails = true;
		try {
			return parent::execute_change( $input );
		} finally {
			$this->drop_unreleased_emails( $held_emails );
			$this->holding_emails = $outer_holding_emails;
		}
	}

	/**
	 * Drop the held emails when the call ended without reaching prepare_response(), so the order was not saved.
	 *
	 * @param HeldEmails $held_emails Held emails.
	 */
	private function drop_unreleased_emails( HeldEmails $held_emails ): void {
		if ( $this->holding_emails ) {
			$held_emails->drop();
		}
	}

	/**
	 * Build an order in memory with the store defaults that wc_create_order() sets.
	 *
	 * @param array $input Ability input.
	 * @return \WC_Order
	 */
	public function load( array $input ) {
		$order = new \WC_Order();
		$order->set_created_via( self::CREATED_VIA );
		$order->set_currency( get_woocommerce_currency() );
		$order->set_prices_include_tax( wc_prices_include_tax() );

		return $order;
	}

	/**
	 * Set the customer, addresses, payment method and lines in memory. save() sets the status. Every refusal comes back in one error.
	 * The product and shipping lines are the secondary objects, of the `order_item` resource.
	 *
	 * @param \WC_Order $subject New order.
	 * @param array     $input   Ability input.
	 * @return \WP_Error|array<int, array{0: \WC_Order_Item, 1: array, 2: string, 3: string}>
	 */
	public function change( $subject, array $input ) {
		$this->reset_line_changes( $subject );
		$this->was_staged = $subject->is_staged();
		$this->status     = $input['status'] ?? $subject->get_status();
		// Start at pending without recording a transition, so a filtered default such as on-hold still runs its status hooks.
		$subject->set_object_read( false );
		$subject->set_status( OrderStatus::PENDING );
		$subject->set_object_read( true );

		$refused = new \WP_Error();
		if ( isset( $input['customer_id'] ) ) {
			if ( is_wp_error( Users::get_user_in_current_site( $input['customer_id'] ) ) ) {
				$refused->add(
					'woocommerce_ability_order_customer_not_found',
					/* translators: %d: user ID. */
					sprintf( __( 'User %d is not a user of this site. Send the ID of a customer of this site, or leave out customer_id for a guest order.', 'woocommerce' ), $input['customer_id'] ),
					array( 'status' => 400 )
				);
			} else {
				$subject->set_customer_id( $input['customer_id'] );
			}
		}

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

		foreach ( $input['shipping_lines'] ?? array() as $index => $line ) {
			$error = $this->set_shipping_line( $subject, $line, 'shipping_lines[' . $index . ']' );
			if ( is_wp_error( $error ) ) {
				$refused->merge_from( $error );
			}
		}

		foreach ( $input['line_items'] ?? array() as $index => $line ) {
			$error = $this->add_product_line( $subject, $line, 'line_items[' . $index . ']' );
			if ( is_wp_error( $error ) ) {
				$refused->merge_from( $error );
			}
		}

		if ( $refused->has_errors() ) {
			return $refused;
		}

		$this->lines_sent = ! empty( $input['line_items'] ) || ! empty( $input['shipping_lines'] );

		return $this->line_objects;
	}

	/**
	 * Stage the totals once the field writes are applied, then the status.
	 *
	 * @param \WC_Order $subject New order.
	 * @return \WP_Error|array<int, array{0: \WC_Order_Item, 1: string, 2: string}>
	 */
	protected function after_field_writes( $subject ) {
		$added = $this->finish_line_changes( $subject );
		if ( is_wp_error( $added ) ) {
			return $added;
		}

		// On a staged order, the status is staged, so save() finds it set, unless a stage_callback already moved the order off pending. Not a manual change, as in REST and wc_create_order().
		if ( $this->was_staged && $subject->has_status( OrderStatus::PENDING ) && $subject->get_status() !== $this->status ) {
			$subject->stage_status( $this->status );
		}

		return $added;
	}

	/**
	 * Save the order. The order saves as pending with its lines, is recalculated with the methods that save,
	 * and then moves to its status with WC_Order::update_status(), which needs an order ID. A staged order
	 * keeps the status it saved with.
	 *
	 * @param \WC_Order $subject New order.
	 * @return null|\WP_Error
	 */
	public function save( $subject ) {
		$this->attach_queued_products( $subject );
		$saved = parent::save( $subject );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		$failed = $this->recalculate_saved_order( $subject );
		if ( null === $failed && ! $this->was_staged && $subject->get_status() !== $this->status && ! $subject->update_status( $this->status ) ) {
			$failed = new \WP_Error(
				'woocommerce_order_status_update_failed',
				__( 'The status of the order could not be set.', 'woocommerce' ),
				array( 'status' => 500 )
			);
		}

		// A transaction rolls back the pending order that parent::save() wrote. Without one, the order stays, so the caller needs its ID.
		return null !== $failed && ! DatabaseTransaction::is_enabled() ? ExtensibleAbilitiesRuntime::saved_write_error( $failed, $this->get_resource(), $subject->get_id() ) : $failed;
	}

	/**
	 * Attach the product lines that add_product_line() left for the save, with the values that
	 * WC_Order::add_product() gives a line. The order save writes them, so each line is stored with the order ID.
	 * set_props() keeps the default of a value that the line refuses, such as a tax class that does not exist.
	 *
	 * @param \WC_Order $order New order.
	 */
	private function attach_queued_products( \WC_Order $order ): void {
		foreach ( $this->products_to_add as list( $product, $quantity ) ) {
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
			$order->add_item( $item );
		}
	}

	/**
	 * Run the held status hooks, then release the emails they and the save triggered, once the write is kept. The
	 * order is final then, so an error in a later step cannot drop its emails.
	 *
	 * @param object $subject The order.
	 * @param bool   $kept    Whether the write was kept.
	 */
	protected function finish_change( $subject, bool $kept ): void {
		try {
			$this->finish_staged_change( $subject, $kept );
		} finally {
			if ( $kept ) {
				$this->release_held_emails();
			}
		}
	}

	/**
	 * Send the emails that the call held, once.
	 */
	private function release_held_emails(): void {
		if ( $this->holding_emails ) {
			$this->holding_emails = false;
			wc_get_container()->get( HeldEmails::class )->release();
		}
	}

	/**
	 * The ability output for the saved order. It includes the lines, so the client gets their IDs.
	 *
	 * @param \WC_Order $subject Saved order.
	 * @return array|\WP_Error
	 */
	public function prepare_response( $subject ) {
		$this->release_held_emails();

		$order = self::format_saved_order_for_response( $subject, array( 'line_items', 'lines' ) );
		if ( is_wp_error( $order ) ) {
			return $order;
		}

		return array( 'order' => $order );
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
				'customer_id'    => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'status'         => array(
					'type'        => 'string',
					'description' => __( 'Order status slug without the wc- prefix. Defaults to the default status of the store.', 'woocommerce' ),
					'enum'        => self::get_allowed_order_status_slugs(),
				),
				'billing'        => self::get_address_input_schema( array_merge( self::get_address_fields(), array( 'email' ) ) ),
				'shipping'       => self::get_address_input_schema( self::get_address_fields() ),
				'customer_note'  => array( 'type' => 'string' ),
				'payment_method' => self::get_payment_method_input_schema(),
				'line_items'     => array(
					'type'        => 'array',
					'description' => __( 'Product lines. A variation uses its own ID as product_id. The price is the current price of the product.', 'woocommerce' ),
					'minItems'    => 1,
					'items'       => array(
						'type'                 => 'object',
						'properties'           => self::add_line_extensions_schema(
							array(
								'product_id' => array(
									'type'    => 'integer',
									'minimum' => 1,
								),
								'quantity'   => array(
									'type'    => 'integer',
									'minimum' => 1,
								),
							),
							'line_item'
						),
						'required'             => array( 'product_id' ),
						'additionalProperties' => false,
					),
				),
				'shipping_lines' => array(
					'type'     => 'array',
					'minItems' => 1,
					'items'    => array(
						'type'                 => 'object',
						'properties'           => self::add_line_extensions_schema(
							array(
								'method_id'    => array( 'type' => 'string' ),
								'method_title' => array( 'type' => 'string' ),
								'total'        => array( 'type' => 'string' ),
							),
							'shipping'
						),
						'required'             => array( 'method_title' ),
						'additionalProperties' => false,
					),
				),
			),
			'required'             => array( 'line_items' ),
			'additionalProperties' => false,
		);
	}
}
