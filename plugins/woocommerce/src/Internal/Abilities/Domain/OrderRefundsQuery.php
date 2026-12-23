<?php
/**
 * Order refunds query ability definition file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain;

use Automattic\WooCommerce\Internal\Abilities\ExtensibleAbilitiesRuntime;
use Automattic\WooCommerce\Abilities\AbilityDefinition;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\OrderAbilityTrait;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\OrderRefundAbilityTrait;

defined( 'ABSPATH' ) || exit;

/**
 * Lists the refunds of one order, newest first.
 */
class OrderRefundsQuery extends AbstractDomainAbility implements AbilityDefinition {

	use OrderAbilityTrait;
	use OrderRefundAbilityTrait;

	/**
	 * Get the ability name.
	 *
	 * @return string
	 *
	 * @since 11.4.0
	 */
	public static function get_name(): string {
		return 'woocommerce/order-refunds-query';
	}

	/**
	 * Get the ability registration arguments.
	 *
	 * @return array
	 *
	 * @since 11.4.0
	 */
	public static function get_registration_args(): array {
		return array(
			'label'               => __( 'Query order refunds', 'woocommerce' ),
			'description'         => __(
				'List the refunds of an order, newest first. Use the woocommerce/order-refund-create ability to refund an order.',
				'woocommerce'
			),
			'category'            => 'woocommerce',
			'input_schema'        => self::get_input_schema(),
			'output_schema'       => self::get_output_schema(),
			'execute_callback'    => array( __CLASS__, 'execute' ),
			'permission_callback' => array( __CLASS__, 'can_view_order_refunds' ),
			'meta'                => array(
				'show_in_rest' => true,
				'mcp'          => array(
					'public' => true,
					'type'   => 'tool',
				),
				'annotations'  => array(
					'readonly'    => true,
					'idempotent'  => true,
					'destructive' => false,
				),
			),
		);
	}

	/**
	 * List the refunds of an order, only those in `include` when it is sent.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 *
	 * @since 11.4.0
	 */
	public static function execute( array $input ) {
		$order = self::get_order_from_input( $input );

		if ( is_wp_error( $order ) ) {
			return $order;
		}

		$extension_args = ExtensibleAbilitiesRuntime::get_query_args( 'order_refund', $input );
		if ( is_wp_error( $extension_args ) ) {
			return $extension_args;
		}

		$refunds = $order->get_refunds();
		usort(
			$refunds,
			static function ( \WC_Order_Refund $a, \WC_Order_Refund $b ): int {
				$a_created = $a->get_date_created();
				$b_created = $b->get_date_created();

				return array( $b_created ? $b_created->getTimestamp() : 0, $b->get_id() ) <=> array( $a_created ? $a_created->getTimestamp() : 0, $a->get_id() );
			}
		);
		if ( isset( $input['include'] ) ) {
			$refunds = array_filter(
				$refunds,
				static fn( \WC_Order_Refund $refund ): bool => in_array( $refund->get_id(), $input['include'], true )
			);
		}
		if ( isset( $extension_args['include_ids'] ) ) {
			$refunds = array_filter(
				$refunds,
				static fn( \WC_Order_Refund $refund ): bool => in_array( $refund->get_id(), $extension_args['include_ids'], true )
			);
		}
		if ( isset( $extension_args['exclude_ids'] ) ) {
			$refunds = array_filter(
				$refunds,
				static fn( \WC_Order_Refund $refund ): bool => ! in_array( $refund->get_id(), $extension_args['exclude_ids'], true )
			);
		}

		$refunds = array_values( $refunds );
		ExtensibleAbilitiesRuntime::prime( 'order_refund', $refunds );
		$lines = array();
		foreach ( $refunds as $refund ) {
			array_push( $lines, ...array_values( $refund->get_items( array( 'line_item', 'fee', 'shipping' ) ) ) );
		}
		ExtensibleAbilitiesRuntime::prime( 'order_item', $lines );

		$items = array();
		foreach ( $refunds as $refund ) {
			$item = self::format_refund_for_response( $refund );
			if ( is_wp_error( $item ) ) {
				return $item;
			}
			$items[] = $item;
		}

		return array(
			'refunds' => $items,
			'total'   => count( $items ),
		);
	}

	/**
	 * Get the ability input schema.
	 *
	 * @return array
	 */
	private static function get_input_schema(): array {
		$schema = array(
			'type'                 => 'object',
			'properties'           => array(
				'id'      => array(
					'type'        => 'integer',
					'description' => __( 'Order ID.', 'woocommerce' ),
					'minimum'     => 1,
				),
				'include' => array(
					'type'        => 'array',
					'description' => __( 'Limit the result to these refund IDs of the order.', 'woocommerce' ),
					'items'       => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'minItems'    => 1,
					'maxItems'    => 200,
				),
			),
			'required'             => array( 'id' ),
			'additionalProperties' => false,
		);

		return ExtensibleAbilitiesRuntime::add_query_filters_schema( $schema, 'order_refund' );
	}

	/**
	 * Get the ability output schema.
	 *
	 * @return array
	 */
	private static function get_output_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'refunds' => array(
					'type'  => 'array',
					'items' => self::get_refund_output_schema(),
				),
				'total'   => array(
					'type'        => 'integer',
					'description' => __( 'Number of refunds returned.', 'woocommerce' ),
				),
			),
			'additionalProperties' => false,
		);
	}
}
