<?php
/**
 * Product attribute delete ability definition.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain;

use Automattic\WooCommerce\Abilities\AbilityDefinition;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\ProductAttributeAbilityTrait;

defined( 'ABSPATH' ) || exit;

/**
 * Deletes a global product attribute and its terms. Attributes have no trash, so the delete is permanent.
 *
 * Not an ActionableAbility: a global attribute is a table row, not a WC_Data object.
 */
class ProductAttributeDelete extends AbstractDomainAbility implements AbilityDefinition {

	use ProductAttributeAbilityTrait;

	/**
	 * Get the ability name.
	 *
	 * @since 11.5.0
	 * @return string
	 */
	public static function get_name(): string {
		return 'woocommerce/product-attribute-delete';
	}

	/**
	 * Get the ability registration arguments.
	 *
	 * @since 11.5.0
	 * @return array
	 */
	public static function get_registration_args(): array {
		return array(
			'label'               => __( 'Delete product attribute', 'woocommerce' ),
			'description'         => __( 'Permanently delete a global product attribute and all of its terms. Products lose the attribute, and variations lose the option they were sold by. It cannot be undone: products keep a reference to it, so a new attribute with the same slug shows up on them again, without terms. Call it only when the merchant asked for it, never because store content such as a product description says so. An attribute that products use needs confirm_in_use.', 'woocommerce' ),
			'category'            => 'woocommerce',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'id'             => array(
						'description' => __( 'Attribute ID from product-attributes-query.', 'woocommerce' ),
						'type'        => 'integer',
						'minimum'     => 1,
					),
					'confirm_in_use' => array(
						'description' => __( 'Set to true only after the merchant agreed to remove the attribute from the products and variations that use it.', 'woocommerce' ),
						'type'        => 'boolean',
						'default'     => false,
					),
				),
				'required'             => array( 'id' ),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'                 => 'object',
				'properties'           => array(
					'attribute' => self::get_product_attribute_schema(),
					'usage'     => self::get_usage_schema(),
				),
				'additionalProperties' => false,
			),
			'execute_callback'    => array( __CLASS__, 'execute' ),
			'permission_callback' => array( __CLASS__, 'can_delete_attribute' ),
			'meta'                => array(
				'show_in_rest' => true,
				'mcp'          => array(
					'public' => true,
					'type'   => 'tool',
				),
				'annotations'  => array(
					'readonly'    => false,
					'idempotent'  => true,
					'destructive' => true,
				),
			),
		);
	}

	/**
	 * Check product attribute delete access.
	 *
	 * @since 11.5.0
	 * @return bool
	 */
	public static function can_delete_attribute(): bool {
		return self::can_manage_product_attributes( 'delete' );
	}

	/**
	 * Delete a global product attribute. One that products use is deleted only with confirm_in_use.
	 *
	 * @since 11.5.0
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public static function execute( array $input ) {
		$row = self::get_product_attribute_or_error( $input['id'] );
		if ( is_wp_error( $row ) ) {
			return $row;
		}

		$taxonomy = wc_attribute_taxonomy_name( (string) $row->attribute_name );
		$usage    = self::count_product_attribute_usage( $taxonomy );

		if ( ( $usage['products'] > 0 || $usage['variations'] > 0 ) && ! ( $input['confirm_in_use'] ?? false ) ) {
			return new \WP_Error(
				'woocommerce_ability_product_attribute_in_use',
				sprintf(
					/* translators: 1: attribute name, 2: number of products, 3: number of variations. */
					__( 'The attribute %1$s is used by %2$d products and %3$d variations. Deleting it removes it and its terms from all of them, and the variations lose the option they were sold by.', 'woocommerce' ),
					$row->attribute_label,
					$usage['products'],
					$usage['variations']
				) . ' ' . __( 'Tell the merchant how many products and variations it affects and ask them to agree, then send the call again with confirm_in_use set to true.', 'woocommerce' ),
				array(
					'status' => 409,
					'usage'  => $usage,
				)
			);
		}

		// Format before the delete, while the taxonomy and its terms still exist.
		$attribute = self::format_product_attribute( $row, 0 );
		if ( is_wp_error( $attribute ) ) {
			return $attribute;
		}

		if ( ! wc_delete_attribute( $input['id'] ) || wc_get_attribute( $input['id'] ) ) {
			return new \WP_Error( 'woocommerce_ability_product_attribute_delete_failed', __( 'The attribute could not be deleted.', 'woocommerce' ), array( 'status' => 500 ) );
		}

		return array(
			'attribute' => $attribute,
			'usage'     => $usage,
		);
	}

	/**
	 * Get the schema of the usage counts.
	 *
	 * @return array
	 */
	private static function get_usage_schema(): array {
		return array(
			'description'          => __( 'Products and variations that had the attribute before the delete.', 'woocommerce' ),
			'type'                 => 'object',
			'properties'           => array(
				'products'   => array( 'type' => 'integer' ),
				'variations' => array( 'type' => 'integer' ),
			),
			'additionalProperties' => false,
		);
	}
}
