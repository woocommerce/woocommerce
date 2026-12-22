<?php
/**
 * Order refund ability trait file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain\Traits;

use Automattic\WooCommerce\Enums\ExtensibleAbilitiesResource;
use Automattic\WooCommerce\Internal\Abilities\ExtensibleAbilitiesRuntime;
use Automattic\WooCommerce\Utilities\OrderUtil;

defined( 'ABSPATH' ) || exit;

/**
 * Output of a refund for the order refund abilities. Amounts are positive, though a refund stores its lines as
 * negative copies of the order lines. The class that uses it also uses DomainAbilityHelpers and OrderAbilityTrait.
 */
trait OrderRefundAbilityTrait {

	/**
	 * Check refund access to an order, with the refund create permission that the refunds REST endpoint checks. A
	 * refund ID passes for users who could refund its order, so the lookup can name that order instead of failing
	 * as a permission error.
	 *
	 * @param mixed $input Ability input.
	 * @return bool
	 */
	public static function can_refund_order( $input = array() ): bool {
		return wc_rest_check_post_permissions( 'shop_order_refund', 'create' )
			&& ( self::is_refund_id_with_order_access( $input, 'edit' ) || self::can_edit_order( $input ) );
	}

	/**
	 * Check read access to the refunds of an order. A refund ID passes for users who could read its order, so the
	 * lookup can name that order instead of failing as a permission error.
	 *
	 * @param mixed $input Ability input.
	 * @return bool
	 */
	public static function can_view_order_refunds( $input = array() ): bool {
		return self::is_refund_id_with_order_access( $input, 'read' ) || self::can_view_order( $input );
	}

	/**
	 * Whether the input ID is a refund and the user has the given access to the order it belongs to.
	 *
	 * @param mixed  $input   Ability input.
	 * @param string $context `read` or `edit`, as for wc_rest_check_post_permissions().
	 * @return bool
	 */
	private static function is_refund_id_with_order_access( $input, string $context ): bool {
		$id = self::get_id_from_input( $input );
		if ( $id <= 0 || 'shop_order_refund' !== OrderUtil::get_order_type( $id ) ) {
			return false;
		}

		$refund = wc_get_order( $id );

		return $refund instanceof \WC_Order_Refund
			&& $refund->get_parent_id() > 0
			&& self::check_order_permission( $refund->get_parent_id(), $context );
	}

	/**
	 * Get the output schema of a refund.
	 *
	 * @return array
	 */
	protected static function get_refund_output_schema(): array {
		$schema = array(
			'type'                 => 'object',
			'properties'           => array(
				'id'               => array(
					'type'        => 'integer',
					'description' => __( 'Refund ID.', 'woocommerce' ),
				),
				'order_id'         => array( 'type' => 'integer' ),
				'amount'           => array( 'type' => 'string' ),
				'reason'           => array(
					'type'        => 'string',
					'description' => __( 'Reason for the refund. Omitted when none was given.', 'woocommerce' ),
				),
				'refunded_by'      => array(
					'type'        => 'integer',
					'description' => __( 'ID of the user who made the refund. Omitted when nobody was logged in.', 'woocommerce' ),
				),
				'refunded_payment' => array(
					'type'        => 'boolean',
					'description' => __( 'Whether WooCommerce recorded that the payment gateway refunded the payment. False for a manual refund, but also when the gateway or an extension refunded it and the refund was not marked as paid, so check with the gateway when a refund error asked you to.', 'woocommerce' ),
				),
				'date_created'     => array(
					'type'        => 'string',
					'format'      => 'date-time',
					'description' => __( 'Refund date in the store timezone.', 'woocommerce' ),
				),
				'line_items'       => array(
					'type'        => 'array',
					'description' => __( 'Order lines that the refund covers. Empty for a refund of an amount only.', 'woocommerce' ),
					'items'       => ExtensibleAbilitiesRuntime::add_fields_schema(
						array(
							'type'                 => 'object',
							'properties'           => array(
								'refunded_item_id' => array(
									'type'        => 'integer',
									'description' => __( 'ID of the order line.', 'woocommerce' ),
								),
								'name'             => array( 'type' => 'string' ),
								'quantity'         => array( 'type' => 'number' ),
								'total'            => array(
									'type'        => 'string',
									'description' => __( 'Amount refunded for the line, excluding tax. Negative for a discount or credit line.', 'woocommerce' ),
								),
								'total_tax'        => array( 'type' => 'string' ),
							),
							'additionalProperties' => false,
						),
						ExtensibleAbilitiesResource::ORDER_ITEM,
						self::order_item_field_filter( array( 'line_item', 'fee', 'shipping' ) )
					),
				),
			),
			'additionalProperties' => false,
		);

		return ExtensibleAbilitiesRuntime::add_fields_schema( $schema, 'order_refund' );
	}

	/**
	 * Format a refund as it is stored after a save, so the response shows what hooks and after-save callbacks wrote.
	 *
	 * @param \WC_Order_Refund $refund Saved refund.
	 * @return array|\WP_Error A WP_Error when the refund cannot be read back.
	 */
	protected static function format_saved_refund_for_response( \WC_Order_Refund $refund ) {
		$stored = wc_get_order( $refund->get_id() );
		if ( ! $stored instanceof \WC_Order_Refund ) {
			return new \WP_Error( 'woocommerce_ability_order_refund_not_read_back', __( 'The refund was saved but could not be read back.', 'woocommerce' ), array( 'status' => 500 ) );
		}

		return self::format_refund_for_response( $stored );
	}

	/**
	 * Format a refund for the ability output.
	 *
	 * @param \WC_Order_Refund $refund Saved refund.
	 * @return array|\WP_Error
	 */
	protected static function format_refund_for_response( \WC_Order_Refund $refund ) {
		$data = array(
			'id'               => $refund->get_id(),
			'order_id'         => $refund->get_parent_id(),
			'amount'           => self::format_amount_for_response( $refund->get_amount() ),
			'refunded_payment' => $refund->get_refunded_payment(),
			'line_items'       => array(),
		);

		$reason = $refund->get_reason();
		if ( is_scalar( $reason ) && ! is_bool( $reason ) && '' !== (string) $reason ) {
			$data['reason'] = (string) $reason;
		}

		if ( $refund->get_refunded_by() > 0 ) {
			$data['refunded_by'] = $refund->get_refunded_by();
		}

		$date_created = self::format_date_for_response( $refund->get_date_created(), false );
		if ( null !== $date_created ) {
			$data['date_created'] = $date_created;
		}

		foreach ( $refund->get_items( array( 'line_item', 'fee', 'shipping' ) ) as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product && ! $item instanceof \WC_Order_Item_Fee && ! $item instanceof \WC_Order_Item_Shipping ) {
				continue;
			}
			$line = ExtensibleAbilitiesRuntime::add_fields_to_object(
				array(
					'refunded_item_id' => (int) $item->get_meta( '_refunded_item_id' ),
					'name'             => $item->get_name(),
					'quantity'         => abs( (float) $item->get_quantity() ),
					'total'            => self::format_refunded_amount( $item->get_total() ),
					'total_tax'        => self::format_refunded_amount( $item->get_total_tax() ),
				),
				ExtensibleAbilitiesResource::ORDER_ITEM,
				$item
			);
			if ( is_wp_error( $line ) ) {
				return $line;
			}
			$data['line_items'][] = $line;
		}

		return ExtensibleAbilitiesRuntime::add_fields_to_object( $data, 'order_refund', $refund );
	}

	/**
	 * Refund lines store the refunded amount negated, so a credit line, refunded with a negative amount, stays negative.
	 *
	 * @param string|float $stored Amount as stored on the refund line.
	 * @return string
	 */
	private static function format_refunded_amount( $stored ): string {
		$amount = (float) $stored;

		return self::format_amount_for_response( 0.0 === $amount ? 0.0 : -$amount );
	}
}
