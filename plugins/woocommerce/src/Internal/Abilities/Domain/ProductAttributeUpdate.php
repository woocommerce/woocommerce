<?php
/**
 * Product attribute update ability definition.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain;

use Automattic\WooCommerce\Abilities\AbilityDefinition;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\ProductAttributeAbilityTrait;

defined( 'ABSPATH' ) || exit;

/**
 * Updates a global product attribute through wc_update_attribute(), which moves the terms,
 * product attributes and variation values to a new slug.
 *
 * Not an ActionableAbility: a global attribute is a table row, not a WC_Data object.
 */
class ProductAttributeUpdate extends AbstractDomainAbility implements AbilityDefinition {

	use ProductAttributeAbilityTrait;

	/**
	 * Input fields that change the attribute.
	 */
	private const FIELDS = array( 'name', 'slug', 'type', 'order_by', 'has_archives' );

	/**
	 * Get the ability name.
	 *
	 * @since 11.5.0
	 * @return string
	 */
	public static function get_name(): string {
		return 'woocommerce/product-attribute-update';
	}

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
			'input_schema'        => self::get_input_schema(),
			'output_schema'       => self::get_output_schema(),
			'execute_callback'    => array( __CLASS__, 'execute' ),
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
	 * Update a global product attribute. Sending the stored values back changes nothing and succeeds.
	 *
	 * @since 11.5.0
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public static function execute( array $input ) {
		if ( ! array_intersect( self::FIELDS, array_keys( $input ) ) ) {
			return new \WP_Error( 'woocommerce_ability_product_attribute_no_fields', __( 'No change was sent. Send at least one attribute field to change, in addition to the id.', 'woocommerce' ), array( 'status' => 400 ) );
		}

		$row = self::get_product_attribute_or_error( $input['id'] );
		if ( is_wp_error( $row ) ) {
			return $row;
		}

		$stored = array(
			'name'         => (string) $row->attribute_label,
			'slug'         => (string) $row->attribute_name,
			'type'         => (string) $row->attribute_type,
			'order_by'     => (string) $row->attribute_orderby,
			'has_archives' => (bool) $row->attribute_public,
		);
		$sent   = array_intersect_key( $input, array_flip( self::FIELDS ) );

		if ( isset( $sent['name'] ) ) {
			$sent['name'] = sanitize_text_field( $sent['name'] );
			if ( '' === $sent['name'] ) {
				return new \WP_Error( 'woocommerce_ability_product_attribute_name_empty', __( 'The attribute name is empty.', 'woocommerce' ), array( 'status' => 400 ) );
			}
		}
		if ( isset( $sent['slug'] ) ) {
			$sent['slug'] = wc_attribute_taxonomy_slug( $sent['slug'] );
		}

		$changes = array_diff_assoc( $sent, $stored );
		if ( ! $changes ) {
			return self::get_response( $input['id'], array() );
		}

		$name = $changes['name'] ?? $stored['name'];
		$slug = $changes['slug'] ?? $stored['slug'];

		if ( isset( $changes['slug'] ) ) {
			$error = self::check_product_attribute_slug( $slug, $input['id'] );
			if ( $error ) {
				return $error;
			}
		}
		if ( isset( $changes['name'] ) || isset( $changes['slug'] ) ) {
			$error = self::check_product_attribute_name( $name, $slug, $input['id'] );
			if ( $error ) {
				return $error;
			}
		}

		// wc_create_attribute() saves a type that no active plugin registers as select, which drops the display it chose.
		if ( ! isset( $changes['type'] ) && ! array_key_exists( $stored['type'], wc_get_attribute_types() ) ) {
			return new \WP_Error(
				'woocommerce_ability_product_attribute_type_unavailable',
				/* translators: %s: attribute type, such as color. */
				sprintf( __( 'The attribute has the type "%s", which no active plugin provides. Saving it would change the type to select, and products would lose the way that type shows the terms. Send a type to choose one, or activate the plugin that provides it first.', 'woocommerce' ), $stored['type'] ),
				array( 'status' => 409 )
			);
		}

		if ( isset( $changes['slug'] ) && true !== ( $input['confirm_slug_change'] ?? false ) ) {
			return new \WP_Error(
				'woocommerce_ability_product_attribute_slug_change_unconfirmed',
				sprintf(
					/* translators: 1: current attribute taxonomy, such as pa_colour, 2: new attribute taxonomy. */
					__( 'Changing the slug renames the taxonomy %1$s to %2$s. Products and variations keep their values, but saved filter links, term archive URLs and code that use %1$s stop working.', 'woocommerce' ),
					wc_attribute_taxonomy_name( $stored['slug'] ),
					wc_attribute_taxonomy_name( $slug )
				) . ' ' . __( 'Ask the merchant, then send the call again with confirm_slug_change set to true.', 'woocommerce' ),
				array(
					'status' => 409,
					'usage'  => self::count_product_attribute_usage( wc_attribute_taxonomy_name( $stored['slug'] ) ),
				)
			);
		}

		$updated = wc_update_attribute( $input['id'], $changes );
		if ( is_wp_error( $updated ) ) {
			return new \WP_Error( 'woocommerce_ability_product_attribute_update_failed', $updated->get_error_message(), array( 'status' => 500 ) );
		}

		$previous = array_intersect_key( $stored, $changes );
		if ( isset( $previous['slug'] ) ) {
			$previous['slug'] = wc_attribute_taxonomy_name( $previous['slug'] );
		}

		return self::get_response( $input['id'], $previous );
	}

	/**
	 * Read the attribute back as stored.
	 *
	 * @param int   $id       Attribute ID.
	 * @param array $previous Stored values of the changed fields, in the output format.
	 * @return array|\WP_Error
	 */
	private static function get_response( int $id, array $previous ) {
		$row = self::get_product_attribute_or_error( $id );
		if ( is_wp_error( $row ) ) {
			return new \WP_Error( 'woocommerce_ability_product_attribute_update_failed', __( 'The attribute was updated but could not be read back.', 'woocommerce' ), array( 'status' => 500 ) );
		}

		$attribute = self::format_product_attribute( $row, 0 );
		if ( is_wp_error( $attribute ) ) {
			return $attribute;
		}

		$response = array( 'attribute' => $attribute );
		if ( $previous ) {
			$response['previous'] = $previous;
		}

		return $response;
	}

	/**
	 * Get the input schema.
	 *
	 * @return array
	 */
	private static function get_input_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'id'                  => array(
					'description' => __( 'Attribute ID from product-attributes-query.', 'woocommerce' ),
					'type'        => 'integer',
					'minimum'     => 1,
				),
				'name'                => array(
					'description' => __( 'Label shown to shoppers, such as Color.', 'woocommerce' ),
					'type'        => 'string',
					'minLength'   => 1,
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
	private static function get_output_schema(): array {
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
