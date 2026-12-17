<?php
/**
 * Order notes query ability definition file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain;

use Automattic\WooCommerce\Abilities\AbilityDefinition;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\OrderAbilityTrait;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the WooCommerce order notes query ability.
 */
class OrderNotesQuery extends AbstractDomainAbility implements AbilityDefinition {

	use OrderAbilityTrait;

	/**
	 * Get the ability name.
	 *
	 * @return string
	 *
	 * @since 11.3.0
	 */
	public static function get_name(): string {
		return 'woocommerce/order-notes-query';
	}

	/**
	 * Get the ability registration arguments.
	 *
	 * @return array
	 *
	 * @since 11.3.0
	 */
	public static function get_registration_args(): array {
		return array(
			'label'               => __( 'Query order notes', 'woocommerce' ),
			'description'         => __(
				'List every note of an order, newest first.',
				'woocommerce'
			),
			'category'            => 'woocommerce',
			'input_schema'        => self::get_input_schema(),
			'output_schema'       => self::get_output_schema(),
			'execute_callback'    => array( __CLASS__, 'execute' ),
			'permission_callback' => array( __CLASS__, 'can_view_order' ),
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
	 * List the notes of an order.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 *
	 * @since 11.3.0
	 */
	public static function execute( array $input ) {
		$order = self::get_order_from_input( $input );

		if ( is_wp_error( $order ) ) {
			return $order;
		}

		$args = array(
			'order_id' => $order->get_id(),
			'orderby'  => 'date_created_gmt',
			'order'    => 'DESC',
		);
		if ( ! empty( $input['include'] ) ) {
			$args['comment__in'] = $input['include'];
		}
		$notes = wc_get_order_notes( $args );

		return array(
			'notes' => array_map(
				static function ( $note ): array {
					$data = array(
						'id'            => (int) $note->id,
						'author'        => (string) $note->added_by,
						'note'          => (string) $note->content,
						'customer_note' => (bool) $note->customer_note,
					);
					if ( $note->date_created ) {
						$data['date_created'] = $note->date_created->format( 'c' );
					}
					return $data;
				},
				$notes
			),
			'total' => count( $notes ),
		);
	}

	/**
	 * Get the ability input schema.
	 *
	 * @return array
	 */
	private static function get_input_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'id'      => array(
					'type'        => 'integer',
					'description' => __( 'Order ID.', 'woocommerce' ),
					'minimum'     => 1,
				),
				'include' => array(
					'type'        => 'array',
					'description' => __( 'Return only these note IDs of the order, up to 100. An empty list returns every note.', 'woocommerce' ),
					'maxItems'    => 100,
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

	/**
	 * Get the ability output schema.
	 *
	 * @return array
	 */
	private static function get_output_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'notes' => array(
					'type'  => 'array',
					'items' => array(
						'type'                 => 'object',
						'properties'           => array(
							'id'            => array( 'type' => 'integer' ),
							'author'        => array( 'type' => 'string' ),
							'date_created'  => array(
								'type'        => 'string',
								'format'      => 'date-time',
								'description' => __( 'Note creation date. Omitted when no creation date is available.', 'woocommerce' ),
							),
							'note'          => array( 'type' => 'string' ),
							'customer_note' => array( 'type' => 'boolean' ),
						),
						'additionalProperties' => false,
					),
				),
				'total' => array(
					'type'        => 'integer',
					'description' => __( 'Number of matching notes.', 'woocommerce' ),
				),
			),
			'additionalProperties' => false,
		);
	}
}
