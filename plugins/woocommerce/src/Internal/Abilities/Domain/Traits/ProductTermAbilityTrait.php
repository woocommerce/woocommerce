<?php
/**
 * Product term ability helpers.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain\Traits;

use Automattic\WooCommerce\Internal\Abilities\ExtensibleAbilitiesRuntime;

defined( 'ABSPATH' ) || exit;

/**
 * Shares the taxonomy input, access check and term output of the product term abilities.
 */
trait ProductTermAbilityTrait {

	/**
	 * Get the taxonomy input schema. The abilities check the taxonomy when they run, because an attribute or an
	 * extension can add one after they register.
	 *
	 * @return array
	 */
	private static function get_taxonomy_input_schema(): array {
		return array(
			'description' => sprintf(
				/* translators: %s: list of taxonomy names. */
				__( 'Product taxonomy: %s, or the slug of a global attribute from product-attributes-query, such as pa_color.', 'woocommerce' ),
				implode( ', ', self::get_product_taxonomies() )
			),
			'type'        => 'string',
			'minLength'   => 1,
		);
	}

	/**
	 * Get the product taxonomies that the term abilities accept, other than global attributes.
	 *
	 * @return string[]
	 */
	private static function get_product_taxonomies(): array {
		$core_taxonomies = array( 'product_cat', 'product_tag', 'product_brand', 'product_shipping_class' );

		/**
		 * Filter the product taxonomies that the product term abilities read and write.
		 *
		 * Global attributes (`pa_*`) are always accepted and cannot be added here. An extension adds a taxonomy
		 * that it registers for the `product` post type, such as one for vendors. The abilities check access with
		 * the capabilities of the taxonomy, as the REST term endpoints do. A taxonomy that does not exist, or
		 * that is not registered for products, is skipped.
		 *
		 * @since 11.5.0
		 *
		 * @param string[] $taxonomies Taxonomy names.
		 */
		$taxonomies = apply_filters( 'woocommerce_ability_product_term_taxonomies', $core_taxonomies );

		if ( ! is_array( $taxonomies ) ) {
			wc_doing_it_wrong( 'woocommerce_ability_product_term_taxonomies', 'The filter must return a list of taxonomy names.', '11.5.0' );
			$taxonomies = $core_taxonomies;
		}

		return array_values(
			array_unique(
				array_filter(
					$taxonomies,
					static fn( $taxonomy ) => is_string( $taxonomy ) && 0 !== strpos( $taxonomy, 'pa_' ) && is_object_in_taxonomy( 'product', $taxonomy )
				)
			)
		);
	}

	/**
	 * Check whether the term abilities accept a taxonomy: a filtered product taxonomy or a global attribute.
	 *
	 * Another plugin can register its own `pa_` taxonomy, so a `pa_` one must be a registered global attribute.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @return bool
	 */
	private static function is_available_product_taxonomy( string $taxonomy ): bool {
		return 0 === strpos( $taxonomy, 'pa_' ) ? taxonomy_is_product_attribute( $taxonomy ) : in_array( $taxonomy, self::get_product_taxonomies(), true );
	}

	/**
	 * Check product term access, as the REST term endpoints do.
	 *
	 * @param string $taxonomy  Taxonomy name.
	 * @param string $context   `read`, `create`, `edit` or `delete`.
	 * @param int    $object_id Term ID, for `edit` and `delete`.
	 * @return bool
	 */
	private static function can_manage_product_terms( string $taxonomy, string $context, int $object_id = 0 ): bool {
		if ( ! self::is_available_product_taxonomy( $taxonomy ) ) {
			// Let the ability tell a store manager which taxonomies it accepts, rather than refuse access.
			return (bool) wc_rest_check_manager_permissions( 'attributes', 'read' );
		}
		return (bool) wc_rest_check_product_term_permissions( $taxonomy, $context, $object_id );
	}

	/**
	 * Get the error for a taxonomy that the term abilities do not accept, such as a deleted attribute.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @return \WP_Error
	 */
	private static function get_unavailable_taxonomy_error( string $taxonomy ): \WP_Error {
		return new \WP_Error(
			'woocommerce_ability_product_term_taxonomy_unknown',
			sprintf(
				/* translators: 1: taxonomy name, 2: list of taxonomy names. */
				__( 'The taxonomy "%1$s" is not available. Use %2$s, or the slug of a global attribute from product-attributes-query.', 'woocommerce' ),
				$taxonomy,
				implode( ', ', self::get_product_taxonomies() )
			),
			array( 'status' => 404 )
		);
	}

	/**
	 * Get the input schemas of the term fields that create and update both write.
	 *
	 * @return array
	 */
	private static function get_term_write_properties(): array {
		return array(
			'name'        => array(
				'type'      => 'string',
				'minLength' => 1,
			),
			'slug'        => array(
				'type'      => 'string',
				'minLength' => 1,
			),
			'parent'      => array(
				'description' => __( 'Parent term ID, for taxonomies with a hierarchy, such as categories and brands. Zero makes a top-level term.', 'woocommerce' ),
				'type'        => 'integer',
				'minimum'     => 0,
			),
			'description' => array( 'type' => 'string' ),
		);
	}

	/**
	 * Refuse a write that WordPress would store differently than asked.
	 *
	 * WordPress accepts a parent from any taxonomy, stores a parent on taxonomies without
	 * hierarchy, and renames a slug in use to a free one instead of failing.
	 *
	 * @param string      $taxonomy  Taxonomy name.
	 * @param string|null $name      Term name, sanitized, or null to skip the name checks.
	 * @param string|null $slug      Term slug, sanitized, or null when none was sent.
	 * @param int         $parent_id Parent term ID.
	 * @param int         $term_id   ID of the term being updated, or zero for a new term.
	 * @return \WP_Error|null
	 */
	private static function check_term_write( string $taxonomy, ?string $name, ?string $slug, int $parent_id, int $term_id = 0 ): ?\WP_Error {
		if ( '' === $name ) {
			return new \WP_Error( 'woocommerce_ability_product_term_name_empty', __( 'The term name is empty.', 'woocommerce' ), array( 'status' => 400 ) );
		}
		// WordPress treats a "0" slug as missing and generates one from the name instead.
		if ( '' === $slug || '0' === $slug ) {
			return new \WP_Error( 'woocommerce_ability_product_term_slug_empty', __( 'The term needs a slug with letters or numbers, other than "0". Send one, or leave slug out to make one from the name.', 'woocommerce' ), array( 'status' => 400 ) );
		}

		if ( $parent_id > 0 ) {
			if ( ! is_taxonomy_hierarchical( $taxonomy ) ) {
				return new \WP_Error(
					'woocommerce_ability_product_term_parent_unsupported',
					/* translators: %s: taxonomy name. */
					sprintf( __( 'Terms of "%s" have no parent. Leave parent out.', 'woocommerce' ), $taxonomy ),
					array( 'status' => 400 )
				);
			}
			if ( ! get_term( $parent_id, $taxonomy ) instanceof \WP_Term ) {
				return new \WP_Error(
					'woocommerce_ability_product_term_parent_not_found',
					/* translators: 1: term ID, 2: taxonomy name. */
					sprintf( __( 'There is no term %1$d in "%2$s" to use as the parent.', 'woocommerce' ), $parent_id, $taxonomy ),
					array( 'status' => 400 )
				);
			}
			if ( $term_id > 0 && ( $parent_id === $term_id || in_array( $term_id, get_ancestors( $parent_id, $taxonomy, 'taxonomy' ), true ) ) ) {
				return new \WP_Error( 'woocommerce_ability_product_term_parent_loop', __( 'A term cannot be its own parent or the parent of one of its ancestors.', 'woocommerce' ), array( 'status' => 400 ) );
			}
		}

		if ( null !== $slug ) {
			$existing = get_term_by( 'slug', $slug, $taxonomy );
			if ( $existing instanceof \WP_Term && $existing->term_id !== $term_id ) {
				return new \WP_Error(
					'woocommerce_ability_product_term_slug_exists',
					/* translators: %s: term slug. */
					sprintf( __( 'Slug "%s" is already in use. Change it, please.', 'woocommerce' ), $slug ),
					array(
						'status' => 400,
						'id'     => $existing->term_id,
					)
				);
			}
		}

		if ( null === $name ) {
			return null;
		}

		$args = array(
			'taxonomy'   => $taxonomy,
			'name'       => $name,
			'hide_empty' => false,
		);
		// WordPress allows a repeated name in different branches of a hierarchy, and nowhere else.
		if ( is_taxonomy_hierarchical( $taxonomy ) ) {
			$args['parent'] = $parent_id;
		}
		$matches = get_terms( $args );
		foreach ( is_array( $matches ) ? $matches : array() as $match ) {
			if ( $match->term_id !== $term_id && 0 === strcasecmp( wp_specialchars_decode( $match->name, ENT_QUOTES ), $name ) ) {
				return new \WP_Error(
					'woocommerce_ability_product_term_name_exists',
					/* translators: %s: term name. */
					sprintf( __( 'A term named "%s" already exists here.', 'woocommerce' ), $name ),
					array(
						'status' => 400,
						'id'     => $match->term_id,
					)
				);
			}
		}

		return null;
	}

	/**
	 * Get the term output schema, with the fields extensions register on product terms.
	 *
	 * @return array
	 */
	private static function get_product_term_output_schema(): array {
		return ExtensibleAbilitiesRuntime::add_fields_schema( self::get_term_schema(), 'product_term' );
	}

	/**
	 * Get the query's term fields without descriptions or the image breakdown.
	 *
	 * A write echoes the agent's own input, so those would cost tokens on every request and tell it nothing.
	 *
	 * @return array
	 */
	private static function get_written_term_output_schema(): array {
		$schema = self::get_term_schema();
		foreach ( $schema['properties'] as $field => $property ) {
			unset( $schema['properties'][ $field ]['description'] );
		}
		$schema['properties']['image'] = array( 'type' => 'object' );
		return ExtensibleAbilitiesRuntime::add_fields_schema( $schema, 'product_term' );
	}

	/**
	 * Format a term with the fields of the WooCommerce term reads.
	 *
	 * @param \WP_Term $term Term to format.
	 * @return array|\WP_Error A WP_Error when an extension field value does not match its schema.
	 */
	private static function format_term( \WP_Term $term ) {
		$output = array(
			'id'          => $term->term_id,
			'name'        => html_entity_decode( $term->name, ENT_QUOTES | ENT_HTML5 ),
			'slug'        => $term->slug,
			'description' => $term->description,
			'count'       => $term->count,
		);
		if ( taxonomy_is_product_attribute( $term->taxonomy ) ) {
			$output['menu_order'] = (int) get_term_meta( $term->term_id, 'order', true );
		} elseif ( in_array( $term->taxonomy, array( 'product_cat', 'product_brand' ), true ) ) {
			$output['parent']     = $term->parent;
			$display              = get_term_meta( $term->term_id, 'display_type', true );
			$output['display']    = $display ? $display : 'default';
			$output['menu_order'] = (int) get_term_meta( $term->term_id, 'order', true );
			$image_id             = (int) get_term_meta( $term->term_id, 'thumbnail_id', true );
			$image                = $image_id ? get_post( $image_id ) : null;
			$image_url            = $image ? wp_get_attachment_url( $image->ID ) : false;
			if ( $image && 'attachment' === $image->post_type && $image_url ) {
				$output['image'] = array(
					'id'   => $image->ID,
					'src'  => $image_url,
					'name' => $image->post_title,
					'alt'  => get_post_meta( $image->ID, '_wp_attachment_image_alt', true ),
				);
				foreach ( array(
					'date_created'  => 'date',
					'date_modified' => 'modified',
				) as $field => $source ) {
					foreach ( array(
						''     => 'local',
						'_gmt' => 'gmt',
					) as $suffix => $timezone ) {
						$date = get_post_datetime( $image, $source, $timezone );
						if ( $date ) {
							if ( 'gmt' === $timezone ) {
								$date = $date->setTimezone( new \DateTimeZone( 'UTC' ) );
							}
							$output['image'][ $field . $suffix ] = $date->format( DATE_RFC3339 );
						}
					}
				}
			}
		} elseif ( is_taxonomy_hierarchical( $term->taxonomy ) ) {
			$output['parent'] = $term->parent;
		}
		return ExtensibleAbilitiesRuntime::add_fields_to_object( $output, 'product_term', $term );
	}

	/**
	 * Get the term output schema, including taxonomy-specific fields.
	 *
	 * @return array
	 */
	private static function get_term_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'id'          => array( 'type' => 'integer' ),
				'name'        => array( 'type' => 'string' ),
				'slug'        => array( 'type' => 'string' ),
				'description' => array( 'type' => 'string' ),
				'count'       => array(
					'type'        => 'integer',
					'description' => __( 'Number of published, catalog-visible products. hide_empty uses stored counts and also retains parents with non-empty children, so a returned term can have count zero.', 'woocommerce' ),
				),
				'parent'      => array( 'type' => 'integer' ),
				'display'     => array( 'type' => 'string' ),
				'menu_order'  => array( 'type' => 'integer' ),
				'image'       => array(
					'type'                 => 'object',
					'properties'           => array(
						'id'                => array( 'type' => 'integer' ),
						'src'               => array( 'type' => 'string' ),
						'name'              => array( 'type' => 'string' ),
						'alt'               => array( 'type' => 'string' ),
						'date_created'      => array(
							'type'   => 'string',
							'format' => 'date-time',
						),
						'date_created_gmt'  => array(
							'type'   => 'string',
							'format' => 'date-time',
						),
						'date_modified'     => array(
							'type'   => 'string',
							'format' => 'date-time',
						),
						'date_modified_gmt' => array(
							'type'   => 'string',
							'format' => 'date-time',
						),
					),
					'additionalProperties' => false,
				),
			),
			'additionalProperties' => false,
		);
	}
}
