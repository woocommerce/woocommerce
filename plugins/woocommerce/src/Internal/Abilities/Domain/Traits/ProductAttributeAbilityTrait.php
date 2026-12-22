<?php
/**
 * Global product attribute ability helpers.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain\Traits;

use Automattic\WooCommerce\Enums\ExtensibleAbilitiesResource;
use Automattic\WooCommerce\Internal\Abilities\ExtensibleAbilitiesRuntime;

defined( 'ABSPATH' ) || exit;

/**
 * Formats global attributes with the fields of the `wc/v3` attribute reads.
 */
trait ProductAttributeAbilityTrait {

	use ProductTermAbilityTrait;

	/**
	 * Check product attribute access, as the REST attribute endpoints do.
	 *
	 * @param string $context `read`, `create`, `edit` or `delete`.
	 * @return bool
	 */
	private static function can_manage_product_attributes( string $context ): bool {
		return (bool) wc_rest_check_manager_permissions( 'attributes', $context );
	}

	/**
	 * Get an attribute as wc_get_attribute() returns it, the object of the `product_attribute` resource.
	 *
	 * @param int $id Attribute ID.
	 * @return \stdClass|\WP_Error
	 */
	private static function get_product_attribute_or_error( int $id ) {
		return wc_get_attribute( $id ) ?? new \WP_Error(
			'woocommerce_ability_product_attribute_not_found',
			/* translators: %d: attribute ID. */
			sprintf( __( 'No global product attribute has the ID %d.', 'woocommerce' ), $id ),
			array( 'status' => 404 )
		);
	}

	/**
	 * Check a slug before it is stored, so a write fails before it changes anything.
	 *
	 * @param string $slug       Slug without the pa_ prefix.
	 * @param int    $exclude_id Attribute that may already have the slug.
	 * @return \WP_Error|null
	 */
	private static function check_product_attribute_slug( string $slug, int $exclude_id ): ?\WP_Error {
		// wc_create_attribute() stores an empty slug as a row that no attribute read returns.
		if ( '' === $slug ) {
			return new \WP_Error( 'woocommerce_ability_product_attribute_slug_empty', __( 'The attribute has no slug with letters or numbers, and its name has none to make one from.', 'woocommerce' ), array( 'status' => 400 ) );
		}

		$max_length = wc_get_attribute_slug_max_byte_length();
		if ( strlen( $slug ) > $max_length ) {
			return new \WP_Error(
				'woocommerce_ability_product_attribute_slug_too_long',
				/* translators: 1: attribute slug, 2: most bytes a slug may have. */
				sprintf( __( 'Slug "%1$s" is longer than the %2$d bytes a slug can have.', 'woocommerce' ), $slug, $max_length ),
				array( 'status' => 400 )
			);
		}

		if ( wc_check_if_attribute_name_is_reserved( $slug ) ) {
			return new \WP_Error(
				'woocommerce_ability_product_attribute_slug_reserved',
				/* translators: %s: attribute slug. */
				sprintf( __( 'Slug "%s" is reserved by WordPress.', 'woocommerce' ), $slug ),
				array( 'status' => 400 )
			);
		}

		// Check the attribute table, not only registered taxonomies as wc_create_attribute() does, and report the existing ID.
		$existing_id = wc_attribute_taxonomy_id_by_name( $slug );
		if ( ( $existing_id > 0 && $existing_id !== $exclude_id ) || ( 0 === $existing_id && taxonomy_exists( wc_attribute_taxonomy_name( $slug ) ) ) ) {
			return new \WP_Error(
				'woocommerce_ability_product_attribute_slug_exists',
				/* translators: %s: attribute slug. */
				sprintf( __( 'Slug "%s" is already in use.', 'woocommerce' ), $slug ),
				array_filter(
					array(
						'status' => 400,
						'id'     => $existing_id,
					)
				)
			);
		}

		return null;
	}

	/**
	 * Check that product writes can still tell the attribute apart from every other one by name.
	 * Product writes resolve a name by its sanitized slug first, then by label ignoring case.
	 * Only a changed name or slug is compared, so a clash that already exists does not block other changes.
	 *
	 * @param string $name         Attribute label.
	 * @param string $slug         Slug without the pa_ prefix.
	 * @param int    $exclude_id   Attribute being written, which is not compared with itself.
	 * @param bool   $name_changed Whether the write sets the name.
	 * @param bool   $slug_changed Whether the write sets the slug.
	 * @return \WP_Error|null
	 */
	private static function check_product_attribute_name( string $name, string $slug, int $exclude_id, bool $name_changed = true, bool $slug_changed = true ): ?\WP_Error {
		$name_slug = wc_attribute_taxonomy_slug( $name );
		foreach ( wc_get_attribute_taxonomies() as $attribute ) {
			if ( (int) $attribute->attribute_id === $exclude_id ) {
				continue;
			}
			if ( $name_changed && 0 === strcasecmp( (string) $attribute->attribute_label, $name ) ) {
				return new \WP_Error(
					'woocommerce_ability_product_attribute_name_exists',
					/* translators: %s: attribute name. */
					sprintf( __( 'A global attribute named "%s" already exists.', 'woocommerce' ), $attribute->attribute_label ),
					array(
						'status' => 400,
						'id'     => (int) $attribute->attribute_id,
					)
				);
			}
			if ( ( $slug_changed && wc_attribute_taxonomy_slug( (string) $attribute->attribute_label ) === $slug ) || ( $name_changed && $attribute->attribute_name === $name_slug ) ) {
				return new \WP_Error(
					'woocommerce_ability_product_attribute_name_ambiguous',
					/* translators: 1: attribute name, 2: existing attribute name. */
					sprintf( __( 'Product writes could not tell "%1$s" apart from the global attribute "%2$s". Choose another name or slug.', 'woocommerce' ), $name, $attribute->attribute_label ),
					array(
						'status' => 400,
						'id'     => (int) $attribute->attribute_id,
					)
				);
			}
		}

		return null;
	}

	/**
	 * Count the products that have the attribute and the variations that select one of its terms.
	 * A product can list the attribute without terms, so the attribute meta counts as well as the terms.
	 * Trashed and draft products count, since they lose the attribute too.
	 *
	 * @param string $taxonomy Attribute taxonomy, such as pa_color.
	 * @return array{products: int, variations: int}|\WP_Error The error when a count query failed.
	 */
	private static function count_product_attribute_usage( string $taxonomy ) {
		global $wpdb;

		$products   = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM (
					SELECT tr.object_id AS product_id
					FROM {$wpdb->term_relationships} AS tr
					INNER JOIN {$wpdb->term_taxonomy} AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
					WHERE tt.taxonomy = %s
					UNION
					SELECT post_id AS product_id FROM {$wpdb->postmeta}
					WHERE meta_key = '_product_attributes' AND meta_value LIKE %s
				) AS products",
				$taxonomy,
				'%' . $wpdb->esc_like( '"' . sanitize_title( $taxonomy ) . '"' ) . '%'
			)
		);
		$variations = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT( DISTINCT post_id ) FROM {$wpdb->postmeta} WHERE meta_key = %s",
				'attribute_' . sanitize_title( $taxonomy )
			)
		);

		if ( null === $products || null === $variations ) {
			return new \WP_Error( 'woocommerce_ability_product_attribute_usage_failed', __( 'The products that use the attribute could not be counted.', 'woocommerce' ), array( 'status' => 500 ) );
		}

		return array(
			'products'   => (int) $products,
			'variations' => (int) $variations,
		);
	}

	/**
	 * Format a global attribute and load up to `$term_limit` of its terms, in the attribute's own term order.
	 * The terms stay `WP_Term` objects until format_product_attribute_terms() formats them.
	 * An attribute whose terms the user cannot read, as product-terms-query checks it, gets no terms.
	 *
	 * @param \stdClass $attribute  Attribute as wc_get_attribute() returns it.
	 * @param int       $term_limit Most terms to return. Zero returns none.
	 * @return array|\WP_Error The error of an extension field that failed, or of the term count.
	 */
	private static function format_product_attribute( \stdClass $attribute, int $term_limit ) {
		$taxonomy = (string) $attribute->slug;
		$output   = ExtensibleAbilitiesRuntime::add_fields_to_object(
			array(
				'id'           => (int) $attribute->id,
				'name'         => (string) $attribute->name,
				'slug'         => $taxonomy,
				'type'         => (string) $attribute->type,
				'order_by'     => (string) $attribute->order_by,
				'has_archives' => (bool) $attribute->has_archives,
				'term_count'   => 0,
				'terms'        => array(),
			),
			ExtensibleAbilitiesResource::PRODUCT_ATTRIBUTE,
			$attribute
		);
		if ( is_wp_error( $output ) ) {
			return $output;
		}

		// An attribute created in this request has no taxonomy until the next init.
		if ( ! taxonomy_exists( $taxonomy ) ) {
			return $output;
		}

		$count = wp_count_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
			)
		);
		if ( is_wp_error( $count ) ) {
			return $count;
		}
		$output['term_count'] = (int) $count;

		if ( 0 === $term_limit || 0 === $output['term_count'] || ! self::can_manage_product_terms( $taxonomy, 'read' ) ) {
			return $output;
		}

		$terms = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
				'number'     => $term_limit,
			)
		);
		if ( is_wp_error( $terms ) ) {
			return $terms;
		}

		$output['terms'] = array_values( $terms );

		return $output;
	}

	/**
	 * Format the terms of a list of attributes. Terms carry the same fields as in product-terms-query,
	 * extension fields included. The prime callbacks run once, with the terms of every attribute.
	 *
	 * @param array[] $attributes Attributes from format_product_attribute().
	 * @return array[]|\WP_Error The error of an extension field that failed.
	 */
	private static function format_product_attribute_terms( array $attributes ) {
		ExtensibleAbilitiesRuntime::prime( ExtensibleAbilitiesResource::PRODUCT_TERM, array_merge( ...array_column( $attributes, 'terms' ) ) );
		foreach ( $attributes as $index => $attribute ) {
			foreach ( $attribute['terms'] as $key => $term ) {
				$data = self::format_term( $term );
				if ( is_wp_error( $data ) ) {
					return $data;
				}
				$attributes[ $index ]['terms'][ $key ] = $data;
			}
		}

		return $attributes;
	}

	/**
	 * Get the attribute output schema.
	 *
	 * @return array
	 */
	private static function get_product_attribute_schema(): array {
		return ExtensibleAbilitiesRuntime::add_fields_schema(
			array(
				'type'                 => 'object',
				'properties'           => array(
					'id'           => array( 'type' => 'integer' ),
					'name'         => array(
						'type'        => 'string',
						'description' => __( 'Label. Product writes accept it as the name of a global attribute.', 'woocommerce' ),
					),
					'slug'         => array(
						'type'        => 'string',
						'description' => __( 'Taxonomy of the attribute terms, such as pa_color.', 'woocommerce' ),
					),
					'type'         => array( 'type' => 'string' ),
					'order_by'     => array(
						'type'        => 'string',
						'description' => __( 'Default sort order of the terms.', 'woocommerce' ),
					),
					'has_archives' => array( 'type' => 'boolean' ),
					'term_count'   => array(
						'type'        => 'integer',
						'description' => __( 'Number of terms. Use product-terms-query with the slug as taxonomy to page through more terms than terms lists.', 'woocommerce' ),
					),
					'terms'        => array(
						'type'  => 'array',
						'items' => ExtensibleAbilitiesRuntime::add_fields_schema(
							array(
								'type'                 => 'object',
								'properties'           => array(
									'id'          => array( 'type' => 'integer' ),
									'name'        => array( 'type' => 'string' ),
									'slug'        => array( 'type' => 'string' ),
									'description' => array( 'type' => 'string' ),
									'menu_order'  => array( 'type' => 'integer' ),
									'count'       => array( 'type' => 'integer' ),
								),
								'additionalProperties' => false,
							),
							ExtensibleAbilitiesResource::PRODUCT_TERM
						),
					),
				),
				'additionalProperties' => false,
			),
			ExtensibleAbilitiesResource::PRODUCT_ATTRIBUTE
		);
	}
}
