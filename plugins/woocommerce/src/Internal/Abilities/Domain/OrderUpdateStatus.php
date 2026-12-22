<?php
/**
 * Order update status ability definition file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain;

use Automattic\WooCommerce\Internal\Abilities\ActionableAbility;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\DomainAbilityHelpers;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\OrderAbilityTrait;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\OrderStatusPreviewTrait;
use Automattic\WooCommerce\Internal\Abilities\ExtensibleAbilitiesRuntime;

defined( 'ABSPATH' ) || exit;

/**
 * The WooCommerce order update status ability. It runs the steps of
 * ActionableAbility. The validators see the new status in memory, and save() then changes it with
 * WC_Order::update_status(), so its hooks run as on the order screen.
 */
class OrderUpdateStatus extends ActionableAbility {

	use DomainAbilityHelpers;
	use OrderAbilityTrait;
	use OrderStatusPreviewTrait;

	/**
	 * The current status, the new status and its note, while save() still has to change it.
	 *
	 * @var array{0: string, 1: string, 2: string}|null
	 */
	private ?array $pending_status = null;

	/**
	 * Ability name.
	 */
	public const ABILITY_NAME = 'woocommerce/order-update-status';

	/**
	 * Get the ability registration arguments.
	 *
	 * @return array
	 *
	 * @since 10.9.0
	 */
	public static function get_registration_args(): array {
		return array(
			'label'               => __( 'Update order status', 'woocommerce' ),
			'description'         => __(
				'Update an order status.',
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
		return self::get_order_from_input( $input );
	}

	/**
	 * Check the new status, and show it to the fields and the validators with the feature on. With the feature off, change
	 * it with WC_Order::update_status(), which also saves, so save() does nothing.
	 *
	 * @param \WC_Order $subject Order.
	 * @param array     $input   Ability input.
	 * @return null|\WP_Error
	 */
	public function change( $subject, array $input ) {
		$this->pending_status = null;
		$status               = $input['status'];

		if ( $status === $subject->get_status() ) {
			return new \WP_Error(
				'woocommerce_order_status_unchanged',
				__(
					'Order already has this status. Use the woocommerce/order-add-note ability to add a note without changing status.',
					'woocommerce'
				),
				array( 'status' => 400 )
			);
		}

		if ( ! $subject->is_valid_status( $status ) ) {
			return new \WP_Error(
				'woocommerce_order_status_invalid',
				/* translators: %s: order status slug. */
				sprintf( __( 'This order cannot have the "%s" status.', 'woocommerce' ), $status ),
				array( 'status' => 400 )
			);
		}

		if ( ! ExtensibleAbilitiesRuntime::is_enabled() ) {
			return self::update_status( $subject, $status, self::get_note( $input ) );
		}

		$this->pending_status = array( $subject->get_status( 'edit' ), $status, self::get_note( $input ) );
		self::preview_status( $subject, $status );
		return null;
	}

	/**
	 * Put the current status back, so save() changes it with its hooks to the status that the validators saw.
	 *
	 * @param object $subject Order.
	 */
	protected function after_validators( $subject ): void {
		if ( null !== $this->pending_status && $subject instanceof \WC_Order ) {
			$this->pending_status[1] = self::end_status_preview( $subject, $this->pending_status[0] );
		}
	}

	/**
	 * Change the status and save the order. With the feature off, change() already did.
	 *
	 * @param \WC_Order $subject Order.
	 * @return null|\WP_Error
	 */
	public function save( $subject ) {
		return null === $this->pending_status ? null : self::update_status( $subject, $this->pending_status[1], $this->pending_status[2] );
	}

	/**
	 * Change the status with WC_Order::update_status(), as a manual change. The
	 * order's own rules run, and the order is saved.
	 *
	 * @param \WC_Order $order  Order.
	 * @param string    $status New status, without the wc- prefix.
	 * @param string    $note   Status change note.
	 * @return null|\WP_Error
	 */
	private static function update_status( \WC_Order $order, string $status, string $note ): ?\WP_Error {
		try {
			$updated = $order->update_status( $status, $note, true );
		} catch ( \Exception $e ) {
			return new \WP_Error(
				'woocommerce_order_status_update_failed',
				$e->getMessage(),
				array( 'status' => 400 )
			);
		}

		if ( ! $updated ) {
			return new \WP_Error(
				'woocommerce_order_status_update_failed',
				__( 'Failed to update order status.', 'woocommerce' ),
				array( 'status' => 500 )
			);
		}

		return null;
	}

	/**
	 * The ability output for the saved order.
	 *
	 * @param \WC_Order $subject Saved order.
	 * @return array|\WP_Error
	 */
	public function prepare_response( $subject ) {
		$order = self::format_saved_order_for_response( $subject );
		if ( is_wp_error( $order ) ) {
			return $order;
		}

		return array( 'order' => $order );
	}

	/**
	 * Get the status change note from the input.
	 *
	 * @param array $input Ability input.
	 * @return string
	 */
	private static function get_note( array $input ): string {
		return isset( $input['note'] ) ? wp_kses_post( $input['note'] ) : '';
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
				'id'     => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'status' => array(
					'type'        => 'string',
					'description' => __( 'Order status slug without the wc- prefix. Custom order types may add their own statuses.', 'woocommerce' ),
					'enum'        => self::get_query_order_status_slugs(),
				),
				'note'   => array(
					'type'        => 'string',
					'description' => __( 'Optional status change note. Safe HTML is allowed. Use the woocommerce/order-add-note ability for notes without a status change.', 'woocommerce' ),
				),
			),
			'required'             => array( 'id', 'status' ),
			'additionalProperties' => false,
		);
	}
}
