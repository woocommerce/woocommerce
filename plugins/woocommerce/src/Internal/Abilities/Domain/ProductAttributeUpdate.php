<?php
/**
 * Product attribute update ability definition.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain;

use Automattic\WooCommerce\Internal\Abilities\ActionableAbility;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\DomainAbilityHelpers;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\ProductAttributeAbilityTrait;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\ProductAttributeWriteTrait;

defined( 'ABSPATH' ) || exit;

/**
 * Updates a global product attribute through wc_update_attribute(), which moves the terms,
 * product attributes and variation values to a new slug.
 */
class ProductAttributeUpdate extends ActionableAbility {

	use ProductAttributeAbilityTrait;
	use ProductAttributeWriteTrait;
	use DomainAbilityHelpers;

	/** Ability name. */
	public const ABILITY_NAME = 'woocommerce/product-attribute-update';

	/**
	 * Input fields that change the attribute.
	 */
	private const FIELDS = array( 'name', 'slug', 'type', 'order_by', 'has_archives' );

	/**
	 * The attribute as stored before the call.
	 *
	 * @var \stdClass|null
	 */
	private ?\stdClass $stored = null;

	/**
	 * Get the ability registration arguments.
	 *
	 * @since 11.5.0
	 * @return array
	 */
	public static function get_registration_args(): array {
		return array(
			'label'               => __( 'Update product attribute', 'woocommerce' ),
			'description'         => __( 'Change the name, slug, type, term sort order or archives of a global product attribute. A new slug renames its pa_ taxonomy: products and variations keep their values, but saved filter links and term archive URLs with the old slug stop working, so a slug change also needs confirm_slug_change. Returns previous with the stored values of the changed fields; send them back to undo the change.', 'woocommerce' ),
			'category'            => 'woocommerce',
			'input_schema'        => self::build_input_schema(),
			'output_schema'       => self::build_output_schema(),
			'permission_callback' => array( __CLASS__, 'can_update_attribute' ),
			'meta'                => array(
				'show_in_rest' => true,
				'mcp'          => array(
					'public' => true,
					'type'   => 'tool',
				),
				'annotations'  => array(
					'readonly'    => false,
					'idempotent'  => true,
					'destructive' => false,
				),
			),
		);
	}

	/**
	 * Check product attribute edit access.
	 *
	 * @since 11.5.0
	 * @return bool
	 */
	public static function can_update_attribute(): bool {
		return self::can_manage_product_attributes( 'edit' );
	}

	/**
	 * Load the attribute, and keep its stored values for `previous`.
	 *
	 * @param array $input Ability input.
	 * @return \stdClass|\WP_Error
	 */
	protected function load( array $input ) {
		$this->changed_by_input = false;
		$this->stored           = null;

		if ( ! array_intersect( array_merge( self::FIELDS, array( 'extensions' ) ), array_keys( $input ) ) ) {
			return new \WP_Error( 'woocommerce_ability_product_attribute_no_fields', __( 'No change was sent. Send at least one attribute field to change, in addition to the id.', 'woocommerce' ), array( 'status' => 400 ) );
		}

		$attribute = self::get_product_attribute_or_error( $input['id'] );
		if ( is_wp_error( $attribute ) ) {
			return $attribute;
		}
		$this->stored = clone $attribute;

		return $attribute;
	}

	/**
	 * Check the fields that differ from the stored values, then set them on the attribute.
	 * Sending the stored values back changes nothing.
	 *
	 * @param \stdClass $subject Attribute to change.
	 * @param array     $input   Ability input.
	 * @return null|\WP_Error
	 */
	protected function change( $subject, array $input ) {
		$sent = array_intersect_key( $input, array_flip( self::FIELDS ) );
		if ( isset( $sent['name'] ) ) {
			$sent['name'] = sanitize_text_field( $sent['name'] );
			if ( '' === $sent['name'] ) {
				return new \WP_Error( 'woocommerce_ability_product_attribute_name_empty', __( 'The attribute name is empty.', 'woocommerce' ), array( 'status' => 400 ) );
			}
		}
		if ( isset( $sent['slug'] ) ) {
			$sent['slug'] = wc_attribute_taxonomy_name( wc_attribute_taxonomy_slug( $sent['slug'] ) );
		}

		$changes = array_diff_assoc( $sent, array_intersect_key( get_object_vars( $subject ), $sent ) );
		if ( ! $changes ) {
			return null;
		}

		$name = $changes['name'] ?? $subject->name;
		$slug = wc_attribute_taxonomy_slug( $changes['slug'] ?? $subject->slug );
		if ( isset( $changes['slug'] ) ) {
			$error = self::check_product_attribute_slug( $slug, $subject->id );
			if ( $error ) {
				return $error;
			}
		}
		if ( isset( $changes['name'] ) || isset( $changes['slug'] ) ) {
			$error = self::check_product_attribute_name( $name, $slug, $subject->id, isset( $changes['name'] ), isset( $changes['slug'] ) );
			if ( $error ) {
				return $error;
			}
		}

		if ( isset( $changes['slug'] ) && true !== ( $input['confirm_slug_change'] ?? false ) ) {
			return new \WP_Error(
				'woocommerce_ability_product_attribute_slug_change_unconfirmed',
				sprintf(
					/* translators: 1: current attribute taxonomy, such as pa_colour, 2: new attribute taxonomy. */
					__( 'Changing the slug renames the taxonomy %1$s to %2$s. Products and variations keep their values, but saved filter links, term archive URLs and code that use %1$s stop working.', 'woocommerce' ),
					$subject->slug,
					$changes['slug']
				) . ' ' . __( 'Ask the merchant, then send the call again with confirm_slug_change set to true.', 'woocommerce' ),
				array(
					'status' => 409,
					'usage'  => self::count_product_attribute_usage( $subject->slug ),
				)
			);
		}

		$this->stage_attribute_fields( $subject, $changes );

		return null;
	}

	/**
	 * Return the saved attribute, and the stored values of the fields the call changed.
	 *
	 * @param \stdClass $subject Saved attribute.
	 * @return array|\WP_Error
	 */
	protected function prepare_response( $subject ) {
		$saved = $this->read_back_attribute( $subject );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		$attribute = self::format_product_attribute( $saved, 0 );
		if ( is_wp_error( $attribute ) ) {
			return $attribute;
		}

		$response = array( 'attribute' => $attribute );
		if ( $this->stored ) {
			$previous = array();
			foreach ( self::FIELDS as $field ) {
				if ( $this->stored->$field !== $saved->$field ) {
					$previous[ $field ] = $this->stored->$field;
				}
			}
			if ( $previous ) {
				$response['previous'] = $previous;
			}
		}

		return $response;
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
				'id'                  => array(
					'description' => __( 'Attribute ID from product-attributes-query.', 'woocommerce' ),
					'type'        => 'integer',
					'minimum'     => 1,
				),
				'name'                => array(
					'description' => __( 'Label shown to shoppers, such as Color. At most 200 characters.', 'woocommerce' ),
					'type'        => 'string',
					'minLength'   => 1,
					'maxLength'   => 200,
				),
				'slug'                => array(
					'description' => __( 'New slug, with or without the pa_ prefix. Needs confirm_slug_change.', 'woocommerce' ),
					'type'        => 'string',
					'minLength'   => 1,
				),
				'type'                => array(
					'description' => __( 'How the terms show. Plugins can add types, such as color swatches.', 'woocommerce' ),
					'type'        => 'string',
					'enum'        => array_keys( wc_get_attribute_types() ),
				),
				'order_by'            => array(
					'description' => __( 'Default sort order of the terms. name_num sorts names as numbers.', 'woocommerce' ),
					'type'        => 'string',
					'enum'        => array( 'menu_order', 'name', 'name_num', 'id' ),
				),
				'has_archives'        => array(
					'description' => __( 'Give each term a public archive page.', 'woocommerce' ),
					'type'        => 'boolean',
				),
				'confirm_slug_change' => array(
					'description' => __( 'Set to true only after the merchant agreed to the slug change.', 'woocommerce' ),
					'type'        => 'boolean',
				),
			),
			'required'             => array( 'id' ),
			'additionalProperties' => false,
		);
	}

	/**
	 * Get the output schema.
	 *
	 * @return array
	 */
	private static function build_output_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'attribute' => self::get_product_attribute_schema(),
				'previous'  => array(
					'description'          => __( 'Stored values of the fields this call changed. Absent when nothing changed.', 'woocommerce' ),
					'type'                 => 'object',
					'properties'           => array(
						'name'         => array( 'type' => 'string' ),
						'slug'         => array( 'type' => 'string' ),
						'type'         => array( 'type' => 'string' ),
						'order_by'     => array( 'type' => 'string' ),
						'has_archives' => array( 'type' => 'boolean' ),
					),
					'additionalProperties' => false,
				),
			),
			'additionalProperties' => false,
		);
	}
}
