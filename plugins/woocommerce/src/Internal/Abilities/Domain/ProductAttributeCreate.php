<?php
/**
 * Product attribute create ability definition.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain;

use Automattic\WooCommerce\Internal\Abilities\ActionableAbility;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\DomainAbilityHelpers;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\ProductAttributeAbilityTrait;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\ProductAttributeWriteTrait;

defined( 'ABSPATH' ) || exit;

/**
 * Creates a global product attribute. Its terms come from the product writes that use it.
 */
class ProductAttributeCreate extends ActionableAbility {

	use ProductAttributeAbilityTrait;
	use ProductAttributeWriteTrait;
	use DomainAbilityHelpers;

	/** Ability name. */
	public const ABILITY_NAME = 'woocommerce/product-attribute-create';

	/**
	 * Get the ability registration arguments.
	 *
	 * @since 11.4.0
	 * @return array
	 */
	public static function get_registration_args(): array {
		return array(
			'label'               => __( 'Create product attribute', 'woocommerce' ),
			'description'         => __( 'Create a global product attribute, such as Color or Size. Product writes then use it by ID or name, with global set to true, and create its terms from the options they send.', 'woocommerce' ),
			'category'            => 'woocommerce',
			'input_schema'        => self::build_input_schema(),
			'output_schema'       => self::get_entity_output_schema( 'attribute', self::get_product_attribute_schema() ),
			'permission_callback' => array( __CLASS__, 'can_create_attribute' ),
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
	 * Check product attribute create access.
	 *
	 * @since 11.4.0
	 * @return bool
	 */
	public static function can_create_attribute(): bool {
		return self::can_manage_product_attributes( 'create' );
	}

	/**
	 * A new attribute, with the defaults of wc_create_attribute().
	 *
	 * @param array $input Ability input.
	 * @return \stdClass
	 */
	protected function load( array $input ) {
		unset( $input );
		$this->changed_by_input = false;

		return (object) array(
			'id'           => 0,
			'name'         => '',
			'slug'         => '',
			'type'         => 'select',
			'order_by'     => 'menu_order',
			'has_archives' => false,
		);
	}

	/**
	 * Check the name and slug, then set the fields on the new attribute.
	 *
	 * @param \stdClass $subject New attribute.
	 * @param array     $input   Ability input.
	 * @return null|\WP_Error
	 */
	protected function change( $subject, array $input ) {
		$name = sanitize_text_field( $input['name'] );
		if ( '' === $name ) {
			return new \WP_Error( 'woocommerce_ability_product_attribute_name_empty', __( 'The attribute name is empty.', 'woocommerce' ), array( 'status' => 400 ) );
		}

		// A slug of only punctuation sanitizes to nothing, and wc_create_attribute() then makes one from the name.
		$slug = wc_attribute_taxonomy_slug( $input['slug'] ?? '' );
		$slug = '' === $slug ? wc_attribute_taxonomy_slug( $name ) : $slug;

		$error = self::check_product_attribute_slug( $slug, 0 ) ?? self::check_product_attribute_name( $name, $slug, 0 );
		if ( $error ) {
			return $error;
		}

		$this->stage_attribute_fields(
			$subject,
			array(
				'name'         => $name,
				'slug'         => wc_attribute_taxonomy_name( $slug ),
				'type'         => $input['type'] ?? 'select',
				'order_by'     => $input['order_by'] ?? 'menu_order',
				'has_archives' => $input['has_archives'] ?? false,
			)
		);

		return null;
	}

	/**
	 * Return the created attribute.
	 *
	 * @param \stdClass $subject Created attribute.
	 * @return array|\WP_Error
	 */
	protected function prepare_response( $subject ) {
		$stored = $this->read_back_attribute( $subject );
		if ( is_wp_error( $stored ) ) {
			return $stored;
		}
		$attribute = self::format_product_attribute( $stored, 0 );

		return is_wp_error( $attribute ) ? $attribute : array( 'attribute' => $attribute );
	}

	/**
	 * Get the input schema.
	 *
	 * @return array
	 */
	private static function build_input_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'name'         => array(
					'description' => __( 'Label shown to shoppers, such as Color. At most 200 characters.', 'woocommerce' ),
					'type'        => 'string',
					'minLength'   => 1,
					'maxLength'   => 200,
				),
				'slug'         => array(
					'description' => __( 'Slug, with or without the pa_ prefix. Defaults to one made from the name.', 'woocommerce' ),
					'type'        => 'string',
					'minLength'   => 1,
				),
				'type'         => array(
					'type'    => 'string',
					'enum'    => array_keys( wc_get_attribute_types() ),
					'default' => 'select',
				),
				'order_by'     => array(
					'description' => __( 'Default sort order of the terms. name_num sorts names as numbers.', 'woocommerce' ),
					'type'        => 'string',
					'enum'        => array( 'menu_order', 'name', 'name_num', 'id' ),
					'default'     => 'menu_order',
				),
				'has_archives' => array(
					'description' => __( 'Give each term a public archive page.', 'woocommerce' ),
					'type'        => 'boolean',
					'default'     => false,
				),
			),
			'required'             => array( 'name' ),
			'additionalProperties' => false,
		);
	}
}
