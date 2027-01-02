<?php
/**
 * Product ability trait file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain\Traits;

use Automattic\WooCommerce\Internal\Abilities\ExtensibleAbilitiesRuntime;
use Automattic\WooCommerce\Enums\ProductStockStatus;
use Automattic\WooCommerce\Enums\ProductStatus;
use Automattic\WooCommerce\Enums\ProductTaxStatus;
use Automattic\WooCommerce\Enums\ProductType;
use Automattic\WooCommerce\Abilities\ExtensibleAbilities;

defined( 'ABSPATH' ) || exit;

/**
 * Shared product helpers for WooCommerce domain ability definitions.
 */
trait ProductAbilityTrait {

	/**
	 * Get the product create input schema.
	 *
	 * @return array
	 */
	protected static function get_product_create_input_schema(): array {
		return self::get_product_mutation_input_schema( true );
	}

	/**
	 * Get the product update input schema.
	 *
	 * @return array
	 */
	protected static function get_product_update_input_schema(): array {
		return self::get_product_mutation_input_schema( false );
	}

	/**
	 * Get the input schema of product-create or product-update.
	 *
	 * The schema is one flat object with the fields of every supported product
	 * type. The description of `type` lists the fields that each type takes,
	 * and the ability refuses a field that the type does not take with
	 * `woocommerce_ability_field_unsupported`, naming the fields it takes.
	 *
	 * @param bool $creating Whether the schema is for product-create.
	 * @return array
	 */
	private static function get_product_mutation_input_schema( bool $creating ): array {
		$configs     = self::get_supported_product_type_configs( $creating );
		$fields      = array_merge( ...array_values( array_column( $configs, 'fields' ) ) );
		$type_schema = self::get_product_type_schema( array_keys( $configs ) );
		$lines       = array();

		foreach ( $configs as $product_type => $config ) {
			$lines[] = $product_type . ': ' . implode( ', ', $config['fields'] );
		}

		$type_schema['description'] .= ' ' . __( 'Fields each type takes.', 'woocommerce' ) . ' ' . implode( '; ', $lines ) . '.';

		if ( $creating ) {
			$type_schema['default']      = ProductType::SIMPLE;
			$type_schema['description'] .= ' ' . __( 'A product without a type is simple.', 'woocommerce' );
		} else {
			$type_schema['description'] .= ' ' . __( 'Changing the type of a variable product deletes all its variations for good. Only a change between two variable types can keep them, when the extension that owns one of the types says so. A variation cannot change its type.', 'woocommerce' );
		}

		$properties = $creating ? array() : array(
			'id' => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
		);

		return array(
			'type'                 => 'object',
			'properties'           => array_merge(
				$properties,
				array( 'type' => $type_schema ),
				self::add_product_type_notes(
					array_merge(
						self::get_product_mutation_field_schemas_for_fields( $fields, false, $creating ),
						in_array( 'attributes', $fields, true ) ? array( 'attributes' => self::get_product_input_attributes_schema() ) : array()
					),
					$configs
				)
			),
			'additionalProperties' => false,
		) + ( $creating ? array() : array( 'required' => array( 'id' ) ) );
	}

	/**
	 * Get the schema of the `attributes` input. A variable product takes
	 * attributes with their options, and a variation takes the option it picks
	 * for each attribute. The ability checks the shape against the type. An
	 * update of a variation refuses `attributes` and names its parent route.
	 *
	 * @return array
	 */
	private static function get_product_input_attributes_schema(): array {
		return array(
			'type'        => 'array',
			'description' => __( 'On a variable product, the attributes with their options. On a variation, the option it picks for each attribute of its parent.', 'woocommerce' ),
			'items'       => array(
				'anyOf' => array(
					self::get_product_attributes_schema( false )['items'],
					self::get_product_attributes_schema( true )['items'],
				),
			),
		);
	}

	/**
	 * Get the schema of the `attributes` input and output.
	 *
	 * A parent product lists each attribute with its options. A variation lists
	 * the one option it picks for each attribute of its parent. An attribute
	 * with `global: true` or an `id` is a global attribute.
	 *
	 * @param bool $for_variation Whether the schema is for a variation.
	 * @return array
	 */
	private static function get_product_attributes_schema( bool $for_variation ): array {
		if ( $for_variation ) {
			return array(
				'type'        => 'array',
				'description' => __( 'The option this variation picks for each attribute of its parent, by attribute name or global attribute id. For a global attribute the option is the term slug. An attribute with no option matches any option of the attribute.', 'woocommerce' ),
				'items'       => array(
					'type'                 => 'object',
					'properties'           => array(
						'id'     => self::get_global_attribute_id_schema(),
						'name'   => array( 'type' => 'string' ),
						'option' => array( 'type' => 'string' ),
					),
					'additionalProperties' => false,
				),
			);
		}

		return array(
			'type'        => 'array',
			'description' => __( 'Attributes of the product, such as Size with the options S, M and L. Each variation picks one option of every attribute that is for variations. A name is an attribute of this product only, unless global is true or an id names a global attribute. The options of a global attribute are term names or slugs, and missing terms are created.', 'woocommerce' ),
			'items'       => array(
				'type'                 => 'object',
				'properties'           => array(
					'id'        => self::get_global_attribute_id_schema(),
					'name'      => array( 'type' => 'string' ),
					'global'    => array(
						'type'        => 'boolean',
						'description' => __( 'Use the global attribute with this name. The input is refused when there is none. Defaults to false.', 'woocommerce' ),
					),
					'options'   => array(
						'type'     => 'array',
						'items'    => array( 'type' => 'string' ),
						'minItems' => 1,
					),
					'visible'   => array(
						'type'        => 'boolean',
						'description' => __( 'Whether the attribute shows on the product page. Defaults to true.', 'woocommerce' ),
					),
					'variation' => array(
						'type'        => 'boolean',
						'description' => __( 'Whether the variations pick an option of this attribute. Defaults to true. An attribute that is not for variations only shows on the product page.', 'woocommerce' ),
					),
				),
				'required'             => array( 'options' ),
				'additionalProperties' => false,
			),
		);
	}

	/**
	 * Get the default selections of a variable product.
	 *
	 * @return array
	 */
	private static function get_default_attributes_schema(): array {
		$schema                      = self::get_product_attributes_schema( true );
		$schema['description']       = __( 'Preselected variation options by attribute name or global attribute ID. Use the term slug for a global option. An empty list clears all defaults.', 'woocommerce' );
		$schema['items']['required'] = array( 'option' );

		return $schema;
	}

	/**
	 * Get the schema of the `id` of an attribute.
	 *
	 * @return array
	 */
	private static function get_global_attribute_id_schema(): array {
		return array(
			'type'        => 'integer',
			'description' => __( 'ID of a global attribute. 0 or absent for an attribute of this product only.', 'woocommerce' ),
			'minimum'     => 0,
		);
	}

	/**
	 * Get the schema of the `variations` input of a variable product. Each
	 * item takes the fields of a variation and, when the feature is on, the
	 * `extensions` input of the product resource. On an update an item with an
	 * `id` changes that variation, an item without one creates a variation,
	 * and `delete` removes one. Variations that the input does not name stay
	 * as they are.
	 *
	 * @param bool $creating Whether the schema is for a create.
	 * @return array
	 */
	private static function get_product_variations_input_schema( bool $creating ): array {
		$properties = array();
		if ( ! $creating ) {
			$properties['id']     = array(
				'type'        => 'integer',
				'description' => __( 'ID of the variation to change. Leave it out to create a variation.', 'woocommerce' ),
				'minimum'     => 1,
			);
			$properties['delete'] = array(
				'type'        => 'boolean',
				'description' => __( 'Delete the variation with this id.', 'woocommerce' ),
			);
		}
		$properties = array_merge( $properties, self::get_product_mutation_field_schemas_for_fields( self::get_variation_config()['fields'], true ) );

		if ( ExtensibleAbilitiesRuntime::is_enabled() ) {
			$properties['extensions'] = ExtensibleAbilitiesRuntime::get_input_schema( 'product', array( self::class, 'field_applies_to_variations' ) );
		}

		return array(
			'type'        => 'array',
			'description' => $creating
				? __( 'Variations to create with the product. Each one picks one option of every attribute, and no two pick the same options.', 'woocommerce' )
				: __( 'Variations to create, change or delete. An item with an id changes or deletes that variation, an item without one creates a variation. Other variations stay as they are.', 'woocommerce' ),
			'maxItems'    => 100,
			'items'       => array(
				'type'                 => 'object',
				'properties'           => $properties,
				'required'             => $creating ? array( 'attributes' ) : array(),
				'additionalProperties' => false,
			),
		);
	}

	/**
	 * Say in the description of a field which product types take it, when not
	 * every type does.
	 *
	 * @param array<string, array> $field_schemas Field schemas keyed by field.
	 * @param array<string, array> $configs       Product type configurations keyed by type.
	 * @return array<string, array>
	 */
	private static function add_product_type_notes( array $field_schemas, array $configs ): array {
		foreach ( $field_schemas as $field => $field_schema ) {
			$product_types = array_keys(
				array_filter(
					$configs,
					static fn( array $config ): bool => in_array( $field, $config['fields'], true )
				)
			);
			if ( count( $product_types ) < count( $configs ) ) {
				/* translators: %s: Comma-separated list of product types. */
				$applies_to                             = sprintf( __( 'Applies to: %s.', 'woocommerce' ), implode( ', ', $product_types ) );
				$field_schemas[ $field ]['description'] = trim( ( $field_schema['description'] ?? '' ) . ' ' . $applies_to );
			}
		}
		return $field_schemas;
	}

	/**
	 * Get the product type schema.
	 *
	 * @param array<int, string> $product_types Product types to allow.
	 * @return array
	 */
	protected static function get_product_type_schema( array $product_types ): array {
		return array(
			'type'        => 'string',
			'description' => __( 'Product type, from the product types that WooCommerce and extensions register.', 'woocommerce' ),
			'enum'        => $product_types,
		);
	}

	/**
	 * Get product mutation field schemas keyed by input field.
	 *
	 * @param bool $for_variation Whether the `attributes` schema is the one of a variation.
	 * @return array<string, array>
	 */
	private static function get_product_mutation_field_schemas( bool $for_variation = false ): array {
		return array(
			'name'               => array(
				'type'        => 'string',
				'description' => __( 'Required, except on a variation, which takes its name from its parent.', 'woocommerce' ),
			),
			'parent_id'          => array(
				'type'        => 'integer',
				'description' => __( 'ID of the variable product this variation belongs to.', 'woocommerce' ),
				'minimum'     => 1,
			),
			'attributes'         => self::get_product_attributes_schema( $for_variation ),
			'default_attributes' => self::get_default_attributes_schema(),
			'variations'         => array( 'type' => 'array' ),
			'sku'                => array( 'type' => 'string' ),
			'global_unique_id'   => array(
				'type'        => 'string',
				'description' => __( 'GTIN, UPC, EAN or ISBN, unique in the store. Empty removes it.', 'woocommerce' ),
				'pattern'     => self::get_global_unique_id_input_pattern(),
			),
			'mpn'                => array(
				'type'        => 'string',
				'description' => __( 'Manufacturer part number. Empty removes it.', 'woocommerce' ),
			),
			'regular_price'      => array(
				'type'        => 'string',
				'description' => __( 'Decimal price as a string, without a currency symbol or thousand separators.', 'woocommerce' ),
				'pattern'     => self::get_product_price_input_pattern(),
			),
			'sale_price'         => array(
				'type'        => 'string',
				'description' => __( 'Decimal price as a string, without a currency symbol or thousand separators.', 'woocommerce' ),
				'pattern'     => self::get_product_price_input_pattern(),
			),
			'description'        => array(
				'type'        => 'string',
				'description' => __( 'Product description content. Safe HTML is allowed.', 'woocommerce' ),
			),
			'short_description'  => array(
				'type'        => 'string',
				'description' => __( 'Short product description content. Safe HTML is allowed.', 'woocommerce' ),
			),
			'status'             => array(
				'type' => 'string',
				'enum' => $for_variation ? self::get_variation_status_slugs() : self::get_product_mutation_status_slugs(),
			),
			'virtual'            => array(
				'type'        => 'boolean',
				'description' => __( 'Whether the product is not shipped.', 'woocommerce' ),
			),
			'downloadable'       => array(
				'type'        => 'boolean',
				'description' => __( 'Whether the product gives the customer files to download.', 'woocommerce' ),
			),
			'manage_stock'       => array(
				'type'        => 'boolean',
				'description' => __( 'Whether the product tracks its stock quantity. On a variable product, a variation that does not track its own stock uses the stock of the product.', 'woocommerce' ),
			),
			'backorders'         => array(
				'type'        => 'string',
				'enum'        => array( 'no', 'notify', 'yes' ),
				'description' => __( 'Whether to allow backorders. Requires manage_stock. Use notify to allow backorders and notify the customer.', 'woocommerce' ),
			),
			'low_stock_amount'   => array(
				'anyOf'       => array(
					array(
						'type'    => 'integer',
						'minimum' => 0,
					),
					array( 'type' => 'null' ),
				),
				'description' => __( 'Setting a low stock threshold requires manage_stock. Use null to clear the threshold even when stock tracking is off.', 'woocommerce' ),
			),
			'stock_quantity'     => array(
				'type'        => self::get_product_stock_quantity_schema_type(),
				'description' => __( 'Available stock quantity when product-level stock management is used.', 'woocommerce' ),
			),
			'stock_status'       => array(
				'type' => 'string',
				'enum' => array_keys( wc_get_product_stock_status_options() ),
			),
			'external_url'       => array(
				'type'        => 'string',
				'description' => __( 'External destination URL for external products.', 'woocommerce' ),
				'format'      => 'uri',
			),
			'button_text'        => array(
				'type'        => 'string',
				'description' => __( 'Button text for external products.', 'woocommerce' ),
			),
			'grouped_products'   => array(
				'type'        => 'array',
				'description' => __( 'Product IDs to include as children of a grouped product.', 'woocommerce' ),
				'items'       => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
			),
			'categories'         => self::get_product_id_list_input_schema( __( 'Category IDs, replacing the current ones. Empty means the default category.', 'woocommerce' ) ),
			'tags'               => self::get_product_id_list_input_schema( __( 'Tag IDs, replacing the current ones.', 'woocommerce' ) ),
			'brands'             => self::get_product_id_list_input_schema( __( 'Brand IDs, replacing the current ones.', 'woocommerce' ) ),
			'featured_image_id'  => array(
				'type'        => 'integer',
				'description' => __( 'Featured image attachment ID. Omit to keep the current image. Set to 0 to clear it. A variation can then display its parent’s image.', 'woocommerce' ),
				'minimum'     => 0,
			),
			'images'             => self::get_product_id_list_input_schema( __( 'Gallery image attachment IDs in display order. Replaces the gallery. Use an empty list to clear it.', 'woocommerce' ) ),
			'catalog_visibility' => array(
				'type' => 'string',
				'enum' => array_keys( wc_get_product_visibility_options() ),
			),
			'featured'           => array( 'type' => 'boolean' ),
			'date_on_sale_from'  => array(
				'type'        => 'string',
				'description' => __( 'Store time, YYYY-MM-DD or YYYY-MM-DDTHH:MM:SS, or a date-time with a UTC offset as products-query returns it. Empty removes it.', 'woocommerce' ),
				'pattern'     => self::get_product_date_input_pattern(),
			),
			'date_on_sale_to'    => array(
				'type'        => 'string',
				'description' => __( 'Store time, YYYY-MM-DD to end with that day or YYYY-MM-DDTHH:MM:SS, or a date-time with a UTC offset as products-query returns it. Empty removes it.', 'woocommerce' ),
				'pattern'     => self::get_product_date_input_pattern(),
			),
			'tax_status'         => array(
				'type' => 'string',
				'enum' => array( ProductTaxStatus::TAXABLE, ProductTaxStatus::SHIPPING, ProductTaxStatus::NONE ),
			),
			'tax_class'          => array(
				'type'        => 'string',
				'description' => __( 'Store tax class slug. Use an empty string or "standard" for standard rates, or "parent" on a variation to inherit its parent’s tax class.', 'woocommerce' ),
			),
			'sold_individually'  => array(
				'type'        => 'boolean',
				'description' => __( 'Limit to one per order.', 'woocommerce' ),
			),
			'weight'             => array(
				'type'        => 'string',
				'description' => sprintf(
					/* translators: %s: weight unit, such as kg. */
					__( 'Decimal in %s. Empty removes it.', 'woocommerce' ),
					get_option( 'woocommerce_weight_unit' )
				),
				'pattern'     => self::get_product_measurement_input_pattern(),
			),
			'dimensions'         => array(
				'type'                 => 'object',
				'description'          => sprintf(
					/* translators: %s: dimension unit, such as cm. */
					__( 'Decimals in %s. Only the keys sent change.', 'woocommerce' ),
					get_option( 'woocommerce_dimension_unit' )
				),
				'properties'           => array_fill_keys(
					array( 'length', 'width', 'height' ),
					array(
						'type'    => 'string',
						'pattern' => self::get_product_measurement_input_pattern(),
					)
				),
				'additionalProperties' => false,
			),
			'shipping_class'     => array(
				'type'        => 'string',
				'description' => __( 'Shipping class slug. Empty removes it.', 'woocommerce' ),
			),
		);
	}

	/**
	 * Schema of an input that takes positive IDs.
	 *
	 * @param string $description Field description.
	 * @return array
	 */
	private static function get_product_id_list_input_schema( string $description ): array {
		return array(
			'type'        => 'array',
			'description' => $description,
			'items'       => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
		);
	}

	/**
	 * Get product mutation field schemas for a set of fields.
	 *
	 * @param array<int, string> $fields        Field names.
	 * @param bool               $for_variation Whether the `attributes` schema is the one of a variation.
	 * @param bool               $creating      Whether the `variations` schema is the one of a create.
	 * @return array<string, array>
	 */
	private static function get_product_mutation_field_schemas_for_fields( array $fields, bool $for_variation = false, bool $creating = false ): array {
		$schemas = self::get_product_mutation_field_schemas( $for_variation );
		$result  = array();

		foreach ( $schemas as $field => $schema ) {
			if ( in_array( $field, $fields, true ) ) {
				$result[ $field ] = 'variations' === $field ? self::get_product_variations_input_schema( $creating ) : $schema;
			}
		}

		return $result;
	}

	/**
	 * Get the configuration of every supported product type, keyed by type.
	 *
	 * @param bool $creating Whether the fields are for a create.
	 * @return array<string, array{fields: array<int, string>, product_props: array<string, mixed>}>
	 */
	private static function get_supported_product_type_configs( bool $creating = false ): array {
		$configs = array();

		foreach ( array_merge( array_keys( wc_get_product_types() ), array( ProductType::VARIATION ) ) as $product_type ) {
			$config = self::get_product_class_config( \WC_Product_Factory::get_product_classname( 0, $product_type ), $product_type, $creating );

			if ( ! is_wp_error( $config ) ) {
				$configs[ $product_type ] = $config;
			}
		}

		return $configs;
	}

	/**
	 * The fields of a variation, as an item of the `variations` input of its
	 * parent. As a product of its own it also takes `parent_id` on create.
	 *
	 * @return array{fields: array<int, string>, product_props: array<string, mixed>}
	 */
	protected static function get_variation_config(): array {
		return array(
			'fields'        => array( 'sku', 'global_unique_id', 'mpn', 'description', 'status', 'featured_image_id', 'virtual', 'downloadable', 'attributes', 'tax_class', 'regular_price', 'sale_price', 'manage_stock', 'stock_quantity', 'backorders', 'low_stock_amount', 'stock_status' ),
			'product_props' => array(),
		);
	}

	/**
	 * Get the configuration of a product class.
	 *
	 * The product class decides which Core fields apply. A class that extends
	 * a Core class gets the fields of that class. A variable type accepts
	 * `attributes` and `variations`. A variation accepts `parent_id` and
	 * `attributes` on create only: on update its options change through the
	 * `variations` input of its parent. An item of that input takes the create
	 * fields without `parent_id`. The owner of a type changes the list with the
	 * `woocommerce_ability_product_type_fields` filter.
	 *
	 * `WC_Product_Factory` returns `WC_Product_Simple` itself for a type that
	 * has no class. Such a type is refused. A class that extends
	 * `WC_Product_Simple`, such as a subscription, is a class of its own.
	 *
	 * @param string $classname    Product class.
	 * @param string $product_type Product type.
	 * @param bool   $creating     Whether the fields are for a create.
	 * @return array{fields: array<int, string>, product_props: array<string, mixed>}|\WP_Error
	 */
	private static function get_product_class_config( string $classname, string $product_type, bool $creating = false ) {
		if ( \WC_Product_Simple::class === $classname && ProductType::SIMPLE !== $product_type ) {
			return self::get_invalid_product_type_error();
		}

		$fields        = self::get_common_product_mutation_fields();
		$product_props = array();
		$price_fields  = array( 'regular_price', 'sale_price', 'date_on_sale_from', 'date_on_sale_to', 'tax_status', 'tax_class' );
		$stock_fields  = array( 'manage_stock', 'stock_quantity', 'backorders', 'low_stock_amount', 'stock_status' );

		if ( is_a( $classname, \WC_Product_Variation::class, true ) ) {
			$fields = self::get_variation_config()['fields'];
			if ( $creating ) {
				$fields[] = 'parent_id';
			} else {
				$fields = array_values( array_diff( $fields, array( 'attributes' ) ) );
			}
		} elseif ( is_a( $classname, \WC_Product_Variable::class, true ) ) {
			$fields        = array_merge( $fields, array( 'attributes', 'default_attributes', 'variations', 'tax_status', 'tax_class', 'sold_individually', 'weight', 'dimensions', 'shipping_class', 'manage_stock', 'stock_quantity', 'backorders', 'low_stock_amount' ) );
			$product_props = array(
				'date_on_sale_from' => null,
				'date_on_sale_to'   => null,
			);
		} elseif ( is_a( $classname, \WC_Product_External::class, true ) ) {
			$fields        = array_merge( $fields, $price_fields, array( 'external_url', 'button_text' ) );
			$product_props = array(
				'virtual'        => false,
				'downloadable'   => false,
				'manage_stock'   => false,
				'stock_quantity' => '',
				'stock_status'   => ProductStockStatus::IN_STOCK,
			);
		} elseif ( is_a( $classname, \WC_Product_Grouped::class, true ) ) {
			$fields        = array_merge( $fields, array( 'grouped_products' ) );
			$product_props = array(
				'manage_stock'   => false,
				'stock_quantity' => '',
			);
		} else {
			$fields = array_merge( $fields, array( 'virtual', 'downloadable', 'weight', 'dimensions', 'shipping_class' ) );

			if ( is_a( $classname, \WC_Product_Simple::class, true ) ) {
				$fields = array_merge( $fields, $price_fields, $stock_fields, array( 'sold_individually' ) );
			}
		}

		/**
		 * Filter the Core fields that the product abilities accept for a product type.
		 *
		 * WooCommerce picks the fields from the product class. The owner of a
		 * type adds a Core field that its type needs, such as a price for a
		 * bundle, or removes one. An extension field names its types in
		 * `object_types` of `ExtensibleAbilities::register_field()`.
		 *
		 * @since 11.4.0
		 *
		 * @param array<int, string> $fields       Field names.
		 * @param string             $product_type Product type.
		 */
		$fields = apply_filters( 'woocommerce_ability_product_type_fields', $fields, $product_type );

		// Added after the filter so callbacks written before featured_image_id existed still get it whenever they keep images.
		$images_position = is_array( $fields ) ? array_search( 'images', array_values( $fields ), true ) : false;
		if ( false !== $images_position && ! in_array( 'featured_image_id', $fields, true ) ) {
			$fields = array_values( $fields );
			array_splice( $fields, (int) $images_position, 0, array( 'featured_image_id' ) );
		}

		return array(
			'fields'        => $fields,
			'product_props' => $product_props,
		);
	}

	/**
	 * The error for a product type that the ability does not support.
	 *
	 * @return \WP_Error
	 */
	private static function get_unsupported_product_type_error(): \WP_Error {
		return new \WP_Error(
			'woocommerce_product_type_unsupported',
			__( 'Product type is not supported by this ability.', 'woocommerce' ),
			array( 'status' => 400 )
		);
	}

	/**
	 * The error for a product type without a class.
	 *
	 * @return \WP_Error
	 */
	private static function get_invalid_product_type_error(): \WP_Error {
		return new \WP_Error(
			'woocommerce_product_type_invalid',
			__( 'Invalid product type.', 'woocommerce' ),
			array( 'status' => 400 )
		);
	}

	/**
	 * Get the product object of a product type.
	 *
	 * @param string $product_type Product type.
	 * @param int    $product_id   Product ID, or 0 for a new product.
	 * @return \WC_Product|\WP_Error
	 */
	protected static function get_product_object_for_type( string $product_type, int $product_id = 0 ) {
		$product = wc_get_product_object( $product_type, $product_id );

		if ( $product->get_type() !== $product_type ) {
			return self::get_invalid_product_type_error();
		}

		return $product;
	}

	/**
	 * Get the configuration for a product object, from its class.
	 *
	 * @param \WC_Product $product  Product object.
	 * @param bool        $creating Whether the fields are for a create.
	 * @return array|\WP_Error
	 */
	protected static function get_product_config_for_product( \WC_Product $product, bool $creating = false ) {
		return self::get_product_class_config( get_class( $product ), $product->get_type(), $creating );
	}

	/**
	 * Get fields shared by all supported product types.
	 *
	 * @return array<int, string>
	 */
	private static function get_common_product_mutation_fields(): array {
		return array( 'name', 'sku', 'global_unique_id', 'mpn', 'description', 'short_description', 'status', 'categories', 'tags', 'brands', 'images', 'catalog_visibility', 'featured' );
	}

	/**
	 * Allowed product post-status slugs for mutation abilities.
	 *
	 * Mirrors the REST products controller mutation enum.
	 *
	 * @return array<int, string>
	 */
	protected static function get_product_mutation_status_slugs(): array {
		return array_merge(
			array_keys( get_post_statuses() ),
			array( ProductStatus::FUTURE )
		);
	}

	/**
	 * The statuses a variation can have. WooCommerce counts a variation as a
	 * child of its parent only when it is published or private.
	 *
	 * @return array<int, string>
	 */
	protected static function get_variation_status_slugs(): array {
		return array( ProductStatus::PUBLISH, ProductStatus::PRIVATE );
	}

	/**
	 * Allowed product post-status slugs for product output.
	 *
	 * @return array<int, string>
	 */
	protected static function get_product_output_status_slugs(): array {
		return array_values(
			array_unique(
				array_merge(
					self::get_product_mutation_status_slugs(),
					array( ProductStatus::AUTO_DRAFT, ProductStatus::TRASH )
				)
			)
		);
	}

	/**
	 * Allowed product post-status slugs for query abilities.
	 *
	 * @return array<int, string>
	 */
	protected static function get_product_query_status_slugs(): array {
		return array_merge(
			array( ProductStatus::FUTURE, ProductStatus::TRASH ),
			array_keys( get_post_statuses() )
		);
	}

	/**
	 * Get a product from ability input.
	 *
	 * @param array $input Ability input.
	 * @return \WC_Product|\WP_Error
	 */
	protected static function get_product_from_input( array $input ) {
		$product = wc_get_product( $input['id'] );

		if ( ! $product ) {
			return new \WP_Error(
				'woocommerce_product_not_found',
				__( 'Product not found.', 'woocommerce' ),
				array( 'status' => 404 )
			);
		}

		return $product;
	}

	/**
	 * Set supported product properties from ability input. A refused value does not stop the other values, and every refusal comes back in one error.
	 *
	 * @param \WC_Product $product        Product object.
	 * @param array       $input          Ability input.
	 * @param array       $product_config Product type configuration.
	 * @return null|\WP_Error
	 */
	protected static function set_product_props_from_input( \WC_Product $product, array $input, array $product_config ) {
		$refused          = new \WP_Error();
		$validation_error = self::validate_product_fields_for_config( $product, $input, $product_config );
		if ( is_wp_error( $validation_error ) ) {
			$refused->merge_from( $validation_error );
		}

		$setters = array(
			'parent_id'          => 'set_parent_id',
			'name'               => 'set_name',
			'sku'                => 'set_sku',
			'global_unique_id'   => 'set_global_unique_id',
			'mpn'                => 'set_mpn',
			'regular_price'      => 'set_regular_price',
			'sale_price'         => 'set_sale_price',
			'description'        => 'set_description',
			'short_description'  => 'set_short_description',
			'status'             => 'set_status',
			'virtual'            => 'set_virtual',
			'downloadable'       => 'set_downloadable',
			'manage_stock'       => 'set_manage_stock',
			'backorders'         => 'set_backorders',
			'low_stock_amount'   => 'set_low_stock_amount',
			'stock_quantity'     => 'set_stock_quantity',
			'stock_status'       => 'set_stock_status',
			'external_url'       => 'set_product_url',
			'button_text'        => 'set_button_text',
			'grouped_products'   => 'set_children',
			'attributes'         => 'set_attributes',
			'default_attributes' => 'set_default_attributes',
			'categories'         => 'set_category_ids',
			'tags'               => 'set_tag_ids',
			'brands'             => 'set_brand_ids',
			'featured_image_id'  => 'set_image_id',
			'images'             => 'set_gallery_image_ids',
			'catalog_visibility' => 'set_catalog_visibility',
			'featured'           => 'set_featured',
			'date_on_sale_from'  => 'set_date_on_sale_from',
			'date_on_sale_to'    => 'set_date_on_sale_to',
			'tax_status'         => 'set_tax_status',
			'tax_class'          => 'set_tax_class',
			'sold_individually'  => 'set_sold_individually',
			'weight'             => 'set_weight',
			'shipping_class'     => 'set_shipping_class_id',
		);

		// Read both fields before either setter runs so a request can swap the featured image with a gallery image.
		$current_image_ids = array();
		if ( $product->get_id() && ( isset( $input['featured_image_id'] ) || isset( $input['images'] ) ) ) {
			$current_image_ids   = $product->get_gallery_image_ids( 'edit' );
			$current_image_ids[] = (int) $product->get_image_id( 'edit' );
		}

		foreach ( $setters as $field => $setter ) {
			if (
				! in_array( $field, $product_config['fields'], true )
				|| ! array_key_exists( $field, $input )
				|| ! is_callable( array( $product, $setter ) )
			) {
				continue;
			}

			$prepared_value = self::prepare_product_field_value( $product, $field, $input[ $field ], $current_image_ids );
			if ( is_wp_error( $prepared_value ) ) {
				$refused->merge_from( $prepared_value );
				continue;
			}

			try {
				$product->{$setter}( $prepared_value );
			} catch ( \WC_Data_Exception $exception ) {
				$refused->merge_from( self::get_product_data_exception_error( $exception ) );
			}
		}

		if ( isset( $input['dimensions'] ) && in_array( 'dimensions', $product_config['fields'], true ) ) {
			self::set_product_dimensions( $product, array_map( 'wc_format_decimal', $input['dimensions'] ) );
		}

		return $refused->has_errors() ? $refused : null;
	}

	/**
	 * Refuse a status change to a published status when the current user
	 * cannot publish products. Keeping the current status is allowed.
	 *
	 * @param \WC_Product|null $product Saved product or variation, or null for a new one.
	 * @param array            $input   Input that may carry a `status`.
	 * @return null|\WP_Error
	 */
	protected static function check_publish_permission( ?\WC_Product $product, array $input ) {
		$status = $input['status'] ?? '';
		if (
			! in_array( $status, array( ProductStatus::PUBLISH, ProductStatus::FUTURE, ProductStatus::PRIVATE ), true )
			|| ( $product && $product->get_status() === $status )
			// phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce registers the publish_products capability.
			|| current_user_can( 'publish_products' )
		) {
			return null;
		}

		return new \WP_Error(
			'woocommerce_product_publish_forbidden',
			__( 'You are not allowed to publish products.', 'woocommerce' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * The product whose permissions decide access to a product ID. A variation
	 * follows its parent: a published variation of a draft parent is as hidden
	 * as the parent, and whoever may edit the parent may edit its variations.
	 *
	 * @param int $product_id Product or variation ID.
	 * @return int The parent ID for a variation, else the ID itself.
	 */
	protected static function get_product_permission_id( int $product_id ): int {
		if ( $product_id > 0 && 'product_variation' === get_post_type( $product_id ) ) {
			$parent_id = wp_get_post_parent_id( $product_id );
			return $parent_id > 0 ? $parent_id : $product_id;
		}

		return $product_id;
	}

	/**
	 * Check an `edit` or `delete` permission on a product ID, as the REST API does.
	 * An ID that is not a product or variation passes for users who could act on
	 * any product and read private ones, so they get the not-found error instead
	 * of a permission error.
	 *
	 * @param int    $product_id Product or variation ID.
	 * @param string $context    `edit` or `delete`.
	 * @return bool
	 */
	protected static function check_product_permission( int $product_id, string $context ): bool {
		if ( $product_id <= 0 ) {
			return false;
		}

		if ( in_array( get_post_type( $product_id ), array( 'product', 'product_variation' ), true ) ) {
			return (bool) wc_rest_check_post_permissions( 'product', $context, self::get_product_permission_id( $product_id ) );
		}

		if ( ! wc_rest_check_post_permissions( 'product', 'read' ) ) {
			return false;
		}

		if ( 'edit' === $context ) {
			return (bool) wc_rest_check_post_permissions( 'product', 'batch' );
		}

		$type_object = get_post_type_object( 'product' );
		$permission  = $type_object instanceof \WP_Post_Type && current_user_can( $type_object->cap->delete_others_posts );

		/**
		 * Filter a REST API permission check, as wc_rest_check_post_permissions() does.
		 *
		 * @since 2.6.0
		 *
		 * @param bool   $permission Whether the current user has the permission.
		 * @param string $context    Permission context.
		 * @param int    $object_id  Object ID, 0 for no object.
		 * @param string $post_type  Post type.
		 */
		return (bool) apply_filters( 'woocommerce_rest_check_permissions', $permission, 'delete', 0, 'product' );
	}

	/**
	 * Refuse the term fields with terms the current user may not assign. An
	 * existing term needs `assign_term`, as the WordPress REST API checks it,
	 * so per-term restrictions apply. Clearing a field, or an attribute option
	 * that the save creates as a term, needs the taxonomy's `assign_terms`,
	 * and so does dropping an attribute whose key is a product taxonomy, global
	 * or local, as the save clears that taxonomy's terms.
	 * On create an empty field changes nothing, and terms that do not exist
	 * are left to the not-found error.
	 *
	 * @param array            $input   Ability input.
	 * @param \WC_Product|null $product The product to update, null on create.
	 * @return null|\WP_Error
	 */
	protected static function check_term_assign_permission( array $input, ?\WC_Product $product ): ?\WP_Error {
		$refused    = array();
		$taxonomies = self::get_product_term_taxonomies() + array( 'shipping_class' => 'product_shipping_class' );
		foreach ( array_intersect_key( $taxonomies, $input ) as $field => $taxonomy ) {
			$value = $input[ $field ];
			if ( array() === $value || '' === $value ) {
				$terms = null === $product ? array() : array( null );
			} else {
				if ( 'shipping_class' === $field ) {
					$terms = array( get_term_by( 'slug', sanitize_title( $value ), $taxonomy ) );
				} else {
					_prime_term_caches( $value );
					$terms = array_map( static fn( int $term_id ) => get_term( $term_id, $taxonomy ), $value );
				}
				$terms = array_filter( $terms, static fn( $term ) => $term instanceof \WP_Term );
			}
			if ( ! self::can_assign_terms( $taxonomy, $terms ) ) {
				$refused[] = $field;
			}
		}

		if ( isset( $input['attributes'] ) ) {
			$attribute_terms = array();
			foreach ( $input['attributes'] as $item ) {
				$taxonomy = isset( $item['options'] ) ? self::get_global_attribute_taxonomy( $item ) : '';
				if ( '' === $taxonomy ) {
					continue;
				}
				$attribute_terms[ $taxonomy ] = array();
				foreach ( array_map( 'sanitize_text_field', $item['options'] ) as $option ) {
					$term                           = get_term_by( 'slug', $option, $taxonomy );
					$term                           = $term instanceof \WP_Term ? $term : get_term_by( 'name', $option, $taxonomy );
					$attribute_terms[ $taxonomy ][] = $term instanceof \WP_Term ? $term : null;
				}
			}
			if ( null !== $product && ! $product instanceof \WC_Product_Variation ) {
				$kept_keys = array();
				foreach ( $input['attributes'] as $item ) {
					$taxonomy    = self::get_global_attribute_taxonomy( $item );
					$kept_keys[] = sanitize_title( '' === $taxonomy ? sanitize_text_field( trim( $item['name'] ?? '' ) ) : $taxonomy );
				}
				foreach ( array_diff( array_keys( $product->get_attributes( 'edit' ) ), $kept_keys ) as $key ) {
					$taxonomy = taxonomy_exists( $key ) ? $key : urldecode( $key );
					if ( is_object_in_taxonomy( 'product', $taxonomy ) ) {
						$attribute_terms[ $taxonomy ][] = null;
					}
				}
			}
			foreach ( $attribute_terms as $taxonomy => $terms ) {
				if ( ! self::can_assign_terms( $taxonomy, $terms ) ) {
					$refused[] = 'attributes';
					break;
				}
			}
		}

		if ( empty( $refused ) ) {
			return null;
		}

		return new \WP_Error(
			'woocommerce_product_term_assign_forbidden',
			sprintf(
				/* translators: %s: comma-separated input fields, such as categories. */
				__( 'You are not allowed to assign the terms in these fields: %s.', 'woocommerce' ),
				implode( ', ', $refused )
			),
			array(
				'status' => rest_authorization_required_code(),
				'fields' => $refused,
			)
		);
	}

	/**
	 * Whether the current user may assign terms of a taxonomy. A null entry
	 * stands for no term to check, so it needs the taxonomy's `assign_terms`.
	 *
	 * @param string               $taxonomy_name Taxonomy.
	 * @param array<\WP_Term|null> $terms        Terms.
	 * @return bool
	 */
	private static function can_assign_terms( string $taxonomy_name, array $terms ): bool {
		$taxonomy = get_taxonomy( $taxonomy_name );
		if ( ! $taxonomy instanceof \WP_Taxonomy ) {
			return true;
		}

		foreach ( $terms as $term ) {
			$allowed = $term instanceof \WP_Term ? current_user_can( 'assign_term', $term->term_id ) : current_user_can( $taxonomy->cap->assign_terms );
			if ( ! $allowed ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Taxonomies of the input fields that take term IDs.
	 *
	 * @return array<string, string>
	 */
	private static function get_product_term_taxonomies(): array {
		return array(
			'categories' => 'product_cat',
			'tags'       => 'product_tag',
			'brands'     => 'product_brand',
		);
	}

	/**
	 * Check an `edit` or `delete` permission on a loaded product. The check on
	 * the input ID passes for an ID that was not a product yet, and a product
	 * may have been created at that ID since.
	 *
	 * @param \WC_Product $product Loaded product or variation.
	 * @param string      $context `edit` or `delete`.
	 * @return null|\WP_Error
	 */
	protected static function recheck_product_permission( \WC_Product $product, string $context ): ?\WP_Error {
		// The data store clears a variation's parent ID when its post parent is not a product.
		$parent_id     = $product instanceof \WC_Product_Variation ? $product->get_parent_id( 'edit' ) : 0;
		$permission_id = $parent_id > 0 ? $parent_id : $product->get_id();

		if ( wc_rest_check_post_permissions( 'product', $context, $permission_id ) ) {
			return null;
		}

		return new \WP_Error(
			'woocommerce_product_forbidden',
			'delete' === $context ? __( 'You are not allowed to delete this product.', 'woocommerce' ) : __( 'You are not allowed to edit this product.', 'woocommerce' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * The variable parent of a saved variation. The call syncs and saves it
	 * after the variation, so it is a secondary object of the call.
	 *
	 * @param \WC_Product $product Product.
	 * @return \WC_Product_Variable|null Null when the product is not a variation of a variable product.
	 */
	protected static function get_variable_parent( \WC_Product $product ): ?\WC_Product_Variable {
		$parent = $product instanceof \WC_Product_Variation && $product->get_parent_id() > 0 ? wc_get_product( $product->get_parent_id() ) : null;

		return $parent instanceof \WC_Product_Variable ? $parent : null;
	}

	/**
	 * Build a new variation of a parent, in memory.
	 *
	 * The product factory picks the class of a saved variation from its post,
	 * and a new variation has no post yet. The owner of a variable type names
	 * the type of its variations here, so the fields and validators of that type
	 * run before the save.
	 *
	 * @param \WC_Product_Variable $parent_product Parent, saved or not.
	 * @return \WC_Product_Variation|\WP_Error
	 */
	protected static function get_new_variation( \WC_Product_Variable $parent_product ) {
		/**
		 * Filter the product type of a new variation of a variable product.
		 *
		 * The product factory must build a `WC_Product_Variation` subclass for
		 * the type, by its class name or through the `woocommerce_product_class`
		 * filter. The subclass must have a data store and answer true to
		 * `is_type( 'variation' )`, as WooCommerce expects of any variation.
		 *
		 * @since 11.4.0
		 *
		 * @param string               $variation_type Product type. Default `variation`.
		 * @param \WC_Product_Variable $parent_product Parent, saved or not.
		 */
		$variation_type = (string) apply_filters( 'woocommerce_ability_variation_product_type', ProductType::VARIATION, $parent_product );
		$variation      = self::get_product_object_for_type( $variation_type );

		if ( is_wp_error( $variation ) || $variation instanceof \WC_Product_Variation ) {
			return $variation;
		}

		return self::get_invalid_product_type_error();
	}

	/**
	 * Get the variable product types behind each variation subclass.
	 *
	 * A variation has no product type term, so only the type of its parent tells
	 * which subclass it is. `variation` itself is not listed, because it covers
	 * every variation.
	 *
	 * @return array<string, array<int, string>> Parent types, keyed by variation type.
	 */
	protected static function get_variation_subclass_parent_types(): array {
		$parent_types = array();

		foreach ( array_keys( wc_get_product_types() ) as $product_type ) {
			$product_type = (string) $product_type;
			$parent       = is_a( \WC_Product_Factory::get_product_classname( 0, $product_type ), \WC_Product_Variable::class, true ) ? self::get_product_object_for_type( $product_type ) : null;
			$variation    = $parent instanceof \WC_Product_Variable ? self::get_new_variation( $parent ) : null;

			if ( $variation instanceof \WC_Product_Variation && ProductType::VARIATION !== $variation->get_type() ) {
				$parent_types[ $variation->get_type() ][] = $product_type;
			}
		}

		return $parent_types;
	}

	/**
	 * Build the variations that a `variations` input names, in memory. An item
	 * with an `id` loads that variation of the parent and changes it, or marks
	 * it for deletion. An item without one builds a new variation. Each saved
	 * variation must pick one option of every attribute of the parent, and no
	 * two variations of the parent may pick the same options or carry the same
	 * SKU. The database SKU check runs on each save and does not see the other
	 * new variations, so the call checks them here.
	 *
	 * @param \WC_Product_Variable $parent_product Parent, with its attributes set. Saved or not.
	 * @param array                $items          Items of the `variations` input.
	 * @return array{save: array<int, array{0: \WC_Product_Variation, 1: array}>, delete: \WC_Product_Variation[]}|\WP_Error A variation to save comes with the `extensions` input of its item.
	 * @throws \WC_Data_Exception When a variation setter rejects a value.
	 */
	protected static function plan_variations( \WC_Product_Variable $parent_product, array $items ) {
		$plan  = array(
			'save'   => array(),
			'delete' => array(),
		);
		$named = array();

		_prime_post_caches( array_filter( array_map( static fn( $item ) => (int) ( $item['id'] ?? 0 ), $items ) ) );

		foreach ( array_values( $items ) as $index => $item ) {
			$position = $index + 1;
			$id       = $item['id'] ?? 0;
			$delete   = $item['delete'] ?? false;

			if ( $delete && ( $id <= 0 || count( $item ) > 2 ) ) {
				return new \WP_Error(
					'woocommerce_product_variation_invalid',
					/* translators: %d: variation position. */
					sprintf( __( 'Variation %d: an item with delete takes an id and nothing else.', 'woocommerce' ), $position ),
					array( 'status' => 400 )
				);
			}

			if ( $id > 0 ) {
				$variation = wc_get_product( $id );
				if ( ! $variation instanceof \WC_Product_Variation || $variation->get_parent_id() !== $parent_product->get_id() ) {
					return new \WP_Error(
						'woocommerce_product_variation_not_found',
						/* translators: %d: variation position. */
						sprintf( __( 'Variation %d is not a variation of this product.', 'woocommerce' ), $position ),
						array( 'status' => 404 )
					);
				}
				if ( isset( $named[ $id ] ) ) {
					return new \WP_Error(
						'woocommerce_product_variation_invalid',
						/* translators: %d: variation position. */
						sprintf( __( 'Variation %d names a variation that an earlier item already names.', 'woocommerce' ), $position ),
						array( 'status' => 400 )
					);
				}
				$named[ $id ] = true;
				if ( $delete ) {
					$plan['delete'][] = $variation;
					continue;
				}
				$error = self::check_publish_permission( $variation, $item );
				if ( is_wp_error( $error ) ) {
					return $error;
				}
			} else {
				$variation = self::get_new_variation( $parent_product );
				if ( is_wp_error( $variation ) ) {
					return $variation;
				}
				if ( $parent_product->get_id() > 0 ) {
					$variation->set_parent_id( $parent_product->get_id() );
				}
				if ( ! $variation->get_status( 'edit' ) ) {
					$variation->set_status( ProductStatus::PUBLISH );
				}
				$error = self::check_publish_permission( null, array( 'status' => $item['status'] ?? $variation->get_status( 'edit' ) ) );
				if ( is_wp_error( $error ) ) {
					return $error;
				}
			}

			$config = self::get_product_class_config( get_class( $variation ), $variation->get_type(), true );
			if ( is_wp_error( $config ) ) {
				return $config;
			}
			$config['fields'] = array_values( array_diff( $config['fields'], array( 'parent_id' ) ) );

			$error = self::set_product_props_from_input( $variation, array_diff_key( $item, array_flip( array( 'id', 'delete', 'extensions' ) ) ), $config );
			if ( is_wp_error( $error ) ) {
				return $error;
			}

			$error = self::check_variation_attributes( $variation, $parent_product, $position );
			if ( is_wp_error( $error ) ) {
				return $error;
			}

			$plan['save'][] = array( $variation, $item['extensions'] ?? array() );
		}

		$error = self::check_variation_siblings( $parent_product, array_column( $plan['save'], 0 ), $named );
		if ( is_wp_error( $error ) ) {
			return $error;
		}

		return $plan;
	}

	/**
	 * The variations of a parent, from the data store. `WC_Product_Variable::get_children()`
	 * runs the `woocommerce_get_children` filter, which a plugin can use to hide
	 * variations from a user, so checks and output read the data store instead.
	 *
	 * @param \WC_Product_Variable $parent_product Parent product.
	 * @param bool                 $force_read     Whether to skip the children cache.
	 * @return array{all: array<int, int>, visible: array<int, int>}
	 */
	private static function read_variation_children( \WC_Product_Variable $parent_product, bool $force_read ): array {
		return $parent_product->get_data_store()->read_children( $parent_product, $force_read ); // @phpstan-ignore method.notFound (WC_Data_Store forwards the call to the variable product data store)
	}

	/**
	 * Check that no variation picks the same options as another variation in
	 * the list or a saved variation of the parent, and that no variation in the
	 * list carries the SKU or GTIN of the parent or of another variation in the
	 * list. A saved variation that the input names is left out, because the
	 * input changes or deletes it. `set_sku()` and `set_global_unique_id()`
	 * already check a value against the saved products, but not against the
	 * parent's value before the parent is saved.
	 *
	 * @param \WC_Product_Variable    $parent_product Parent product.
	 * @param \WC_Product_Variation[] $variations     Variations to save, in input order.
	 * @param array<int, true>        $named          IDs of the saved variations that the input names.
	 * @return null|\WP_Error
	 */
	protected static function check_variation_siblings( \WC_Product_Variable $parent_product, array $variations, array $named = array() ) {
		$combinations = array();
		$parent_sku   = $parent_product->get_sku( 'edit' );
		$skus         = '' === $parent_sku ? array() : array( $parent_sku => true );
		$parent_gtin  = $parent_product->get_global_unique_id( 'edit' );
		$gtins        = '' === $parent_gtin ? array() : array( strtoupper( $parent_gtin ) => true );
		$child_ids    = $parent_product->get_id() > 0 ? self::read_variation_children( $parent_product, true )['all'] : array();
		_prime_post_caches( $child_ids );
		foreach ( $child_ids as $child_id ) {
			$child = isset( $named[ $child_id ] ) ? null : wc_get_product( $child_id );
			if ( $child instanceof \WC_Product_Variation ) {
				$combinations[ self::get_variation_combination( $child ) ] = true;
			}
		}
		foreach ( array_values( $variations ) as $index => $variation ) {
			$position    = $index + 1;
			$combination = self::get_variation_combination( $variation );
			if ( isset( $combinations[ $combination ] ) ) {
				return new \WP_Error(
					'woocommerce_product_variation_duplicate',
					/* translators: %d: variation position. */
					sprintf( __( 'Variation %d picks the same options as another variation.', 'woocommerce' ), $position ),
					array( 'status' => 400 )
				);
			}
			$combinations[ $combination ] = true;

			$sku = $variation->get_sku( 'edit' );
			if ( '' !== $sku && isset( $skus[ $sku ] ) ) {
				return new \WP_Error(
					'woocommerce_product_variation_sku_duplicate',
					/* translators: %d: variation position. */
					sprintf( __( 'Variation %d repeats the SKU of the product or of another variation. Give each one its own SKU.', 'woocommerce' ), $position ),
					array( 'status' => 400 )
				);
			}
			$skus[ $sku ] = true;

			$gtin = strtoupper( $variation->get_global_unique_id( 'edit' ) );
			if ( '' !== $gtin && isset( $gtins[ $gtin ] ) ) {
				return new \WP_Error(
					'woocommerce_product_variation_global_unique_id_duplicate',
					/* translators: %d: variation position. */
					sprintf( __( 'Variation %d repeats the GTIN of the product or of another variation. Give each one its own GTIN.', 'woocommerce' ), $position ),
					array( 'status' => 400 )
				);
			}
			$gtins[ $gtin ] = true;
		}

		return null;
	}

	/**
	 * The options a variation picks, as one string to compare variations with.
	 *
	 * @param \WC_Product_Variation $variation Variation.
	 * @return string
	 */
	private static function get_variation_combination( \WC_Product_Variation $variation ): string {
		$attributes = $variation->get_attributes();
		ksort( $attributes );
		return (string) wp_json_encode( $attributes );
	}

	/**
	 * Save the planned variations of a saved parent, delete the ones marked
	 * for deletion, then sync the parent with its variations. A failed save
	 * returns an error, and the transaction of the pipeline rolls back the
	 * earlier saves.
	 *
	 * @param \WC_Product_Variable $parent_product Saved parent.
	 * @param array                $plan           The plan from plan_variations().
	 * @param string               $failure_code   Error code to use when a save fails.
	 * @return null|\WP_Error
	 */
	protected static function save_variations( \WC_Product_Variable $parent_product, array $plan, string $failure_code ) {
		foreach ( $plan['save'] as list( $variation ) ) {
			$variation->set_parent_id( $parent_product->get_id() );
			$error = self::save_product( $variation, $failure_code );
			if ( is_wp_error( $error ) ) {
				return $error;
			}
		}

		foreach ( $plan['delete'] as $variation ) {
			$variation_id = $variation->get_id();
			if ( ! $variation->delete( true ) || null !== get_post( $variation_id ) ) {
				return new \WP_Error( $failure_code, __( 'Failed to delete a variation.', 'woocommerce' ), array( 'status' => 500 ) );
			}
		}

		if ( empty( $plan['save'] ) && empty( $plan['delete'] ) ) {
			return null;
		}

		self::sync_variable_parent( $parent_product );

		return null;
	}

	/**
	 * Sync a parent with its variations after they changed: reload its
	 * children from the data store, then sync its price range and stock status.
	 *
	 * @param \WC_Product_Variable $parent_product Saved parent.
	 */
	protected static function sync_variable_parent( \WC_Product_Variable $parent_product ): void {
		$children = self::read_variation_children( $parent_product, true );
		$parent_product->set_children( $children['all'] );
		$parent_product->set_visible_children( $children['visible'] );
		\WC_Product_Variable::sync( $parent_product );
		$parent_product->set_price( (string) get_post_meta( $parent_product->get_id(), '_price', true ) );
	}

	/**
	 * Build the attributes of a product from input. A parent gets
	 * WC_Product_Attribute objects: a taxonomy attribute with term ids for a
	 * global attribute, like the REST API builds, else a local attribute. An
	 * option without a term keeps its name, and the save creates the term. A
	 * variation gets the option it picks for each attribute, keyed by the
	 * attribute slug, or by the taxonomy for a global attribute id.
	 *
	 * @param \WC_Product $product Product object.
	 * @param array       $value   The `attributes` input.
	 * @return array|\WP_Error
	 */
	private static function prepare_product_attributes( \WC_Product $product, array $value ) {
		if ( $product instanceof \WC_Product_Variation ) {
			$attributes = array();
			foreach ( $value as $item ) {
				if ( isset( $item['options'] ) ) {
					return self::get_invalid_product_attributes_error();
				}
				$key = empty( $item['id'] ) ? sanitize_title( $item['name'] ?? '' ) : wc_attribute_taxonomy_name_by_id( $item['id'] );
				if ( '' === $key ) {
					return self::get_invalid_product_attributes_error();
				}
				$attributes[ $key ] = isset( $item['option'] ) ? wc_clean( $item['option'] ) : '';
			}
			return $attributes;
		}

		$attributes = array();
		foreach ( $value as $position => $item ) {
			$options  = array_map( 'sanitize_text_field', $item['options'] ?? array() );
			$taxonomy = self::get_global_attribute_taxonomy( $item );
			$name     = '' === $taxonomy ? sanitize_text_field( trim( $item['name'] ?? '' ) ) : $taxonomy;
			if ( '' === $taxonomy && ( ! empty( $item['id'] ) || ( $item['global'] ?? false ) ) ) {
				return new \WP_Error(
					'woocommerce_product_attributes_invalid',
					sprintf(
						/* translators: %s: attribute name or id. */
						__( 'There is no global attribute "%s".', 'woocommerce' ),
						$item['id'] ?? $item['name'] ?? ''
					),
					array( 'status' => 400 )
				);
			}
			if ( '' === $name || empty( $options ) ) {
				return self::get_invalid_product_attributes_error();
			}
			$attribute = new \WC_Product_Attribute();
			if ( '' !== $taxonomy ) {
				$attribute->set_id( wc_attribute_taxonomy_id_by_name( $taxonomy ) );
				foreach ( $options as $index => $option ) {
					$term              = get_term_by( 'slug', $option, $taxonomy );
					$term              = $term instanceof \WP_Term ? $term : get_term_by( 'name', $option, $taxonomy );
					$options[ $index ] = $term instanceof \WP_Term ? $term->term_id : $option;
				}
				$options = array_values( array_unique( $options ) );
			}
			$attribute->set_name( $name );
			$attribute->set_options( $options );
			$attribute->set_position( (int) $position );
			$attribute->set_visible( $item['visible'] ?? true );
			$attribute->set_variation( $item['variation'] ?? true );
			$attributes[ sanitize_title( $name ) ] = $attribute;
		}

		if ( count( $attributes ) !== count( $value ) ) {
			return new \WP_Error(
				'woocommerce_product_attributes_invalid',
				__( 'Two attributes have the same name.', 'woocommerce' ),
				array( 'status' => 400 )
			);
		}

		return $attributes;
	}

	/**
	 * The taxonomy of the global attribute that an `attributes` item names: by
	 * `id`, or by a `name` that matches a global attribute, with or without the
	 * `pa_` prefix.
	 *
	 * @param array $item Item of the `attributes` input.
	 * @return string The taxonomy, such as `pa_size`, or an empty string for a local attribute.
	 */
	private static function get_global_attribute_taxonomy( array $item ): string {
		if ( ! empty( $item['id'] ) ) {
			return wc_attribute_taxonomy_name_by_id( $item['id'] );
		}

		$name = trim( $item['name'] ?? '' );
		if ( ! ( $item['global'] ?? false ) || '' === $name ) {
			return '';
		}

		if ( wc_attribute_taxonomy_id_by_name( $name ) > 0 ) {
			return wc_attribute_taxonomy_name( wc_attribute_taxonomy_slug( $name ) );
		}

		foreach ( wc_get_attribute_taxonomies() as $taxonomy ) {
			if ( 0 === strcasecmp( (string) $taxonomy->attribute_label, $name ) ) {
				return wc_attribute_taxonomy_name( (string) $taxonomy->attribute_name );
			}
		}

		return '';
	}

	/**
	 * The values a variation can pick for an attribute: the term slugs of a
	 * global attribute, or the options of a local one. An option of a global
	 * attribute that has no term yet gives the slug that the save creates.
	 *
	 * @param \WC_Product_Attribute $attribute Attribute of the parent.
	 * @return array<int, string>
	 */
	private static function get_attribute_option_slugs( \WC_Product_Attribute $attribute ): array {
		if ( ! $attribute->is_taxonomy() ) {
			return array_map( 'strval', $attribute->get_options() );
		}

		$slugs = array();
		foreach ( $attribute->get_options() as $option ) {
			$term    = is_int( $option ) ? get_term( $option, $attribute->get_name() ) : null;
			$slugs[] = $term instanceof \WP_Term ? $term->slug : sanitize_title( (string) $option );
		}

		return $slugs;
	}

	/**
	 * Check defaults against the product's options, including attributes set in this request.
	 * A default may cover just one attribute and need not match an existing variation.
	 *
	 * @param \WC_Product $product Product being changed.
	 * @param array       $items   Default selections.
	 * @return array<string, string>|\WP_Error
	 */
	private static function prepare_default_attributes( \WC_Product $product, array $items ) {
		$attributes = $product->get_attributes( 'edit' );
		$defaults   = array();
		foreach ( $items as $item ) {
			$key = empty( $item['id'] ) ? sanitize_title( $item['name'] ?? '' ) : wc_attribute_taxonomy_name_by_id( $item['id'] );
			if ( ! isset( $attributes[ $key ] ) && empty( $item['id'] ) ) {
				$key = wc_attribute_taxonomy_name( $key );
			}
			$attribute = $attributes[ $key ] ?? null;
			if ( ! $attribute || ! $attribute->get_variation() || isset( $defaults[ $key ] ) ) {
				return new \WP_Error(
					'woocommerce_product_default_attributes_invalid',
					__( 'Each entry in default_attributes must identify a different variation attribute of this product.', 'woocommerce' ),
					array( 'status' => 400 )
				);
			}

			$option = $attribute->is_taxonomy() ? sanitize_title( $item['option'] ) : $item['option'];
			if ( '' === $option || ! in_array( $option, self::get_attribute_option_slugs( $attribute ), true ) ) {
				return new \WP_Error(
					'woocommerce_product_default_attributes_invalid',
					sprintf(
						/* translators: 1: attribute name, 2: selected option. */
						__( 'The default_attributes option "%2$s" is not available for "%1$s" on this product.', 'woocommerce' ),
						$attribute->get_name(),
						$item['option']
					),
					array( 'status' => 400 )
				);
			}
			$defaults[ $key ] = $option;
		}

		return $defaults;
	}

	/**
	 * Check that a variation picks one option of every variation attribute of
	 * its parent, and nothing else. An attribute name matches the parent's
	 * local attribute first, then its global attribute. The variation then
	 * stores each option as the parent lists it: the term slug for a global
	 * attribute, as `WC_Product_Variation` stores it.
	 *
	 * @param \WC_Product_Variation $variation      Variation, with its attributes set from input.
	 * @param \WC_Product_Variable  $parent_product Parent product, saved or not.
	 * @param int                   $position       Position of the variation in the input, for the message. 0 for a single variation.
	 * @return null|\WP_Error
	 */
	protected static function check_variation_attributes( \WC_Product_Variation $variation, \WC_Product_Variable $parent_product, int $position = 0 ) {
		$options = array();
		foreach ( $parent_product->get_attributes() as $slug => $attribute ) {
			if ( $attribute->get_variation() ) {
				$options[ $slug ] = self::get_attribute_option_slugs( $attribute );
			}
		}

		$attributes = array();
		foreach ( $variation->get_attributes() as $slug => $option ) {
			if ( ! isset( $options[ $slug ] ) && isset( $options[ wc_attribute_taxonomy_name( $slug ) ] ) ) {
				$slug = wc_attribute_taxonomy_name( $slug );
			}
			$attributes[ $slug ] = (string) $option;
		}

		$missing = array_diff_key( $options, $attributes );
		if ( empty( $options ) || ! empty( $missing ) || count( $attributes ) !== count( $options ) ) {
			return new \WP_Error(
				'woocommerce_product_variation_attributes_invalid',
				sprintf(
					/* translators: 1: "Variation N" or "The variation", 2: comma-separated attribute names. */
					__( '%1$s must pick one option of each of these attributes: %2$s.', 'woocommerce' ),
					self::get_variation_label( $position ),
					implode( ', ', array_keys( $options ) )
				),
				array( 'status' => 400 )
			);
		}

		foreach ( $attributes as $slug => $option ) {
			if ( '' === $option || in_array( $option, $options[ $slug ], true ) ) {
				continue;
			}
			if ( ! in_array( sanitize_title( $option ), $options[ $slug ], true ) ) {
				return new \WP_Error(
					'woocommerce_product_variation_attributes_invalid',
					sprintf(
						/* translators: 1: "Variation N" or "The variation", 2: attribute name, 3: option. */
						__( '%1$s picks the option "%3$s" that the attribute "%2$s" does not have.', 'woocommerce' ),
						self::get_variation_label( $position ),
						$slug,
						$option
					),
					array( 'status' => 400 )
				);
			}
			$attributes[ $slug ] = sanitize_title( $option );
		}

		$variation->set_attributes( $attributes );

		return null;
	}

	/**
	 * How an error names a variation: by its position in a list, or alone.
	 *
	 * @param int $position Position in the input, or 0 for a single variation.
	 * @return string
	 */
	private static function get_variation_label( int $position ): string {
		/* translators: %d: variation position in the input. */
		return $position > 0 ? sprintf( __( 'Variation %d', 'woocommerce' ), $position ) : __( 'The variation', 'woocommerce' );
	}

	/**
	 * Get the error for an `attributes` input of the wrong shape.
	 *
	 * @return \WP_Error
	 */
	private static function get_invalid_product_attributes_error(): \WP_Error {
		return new \WP_Error(
			'woocommerce_product_attributes_invalid',
			__( 'Each attribute needs a name and, on a parent product, at least one option. On a variation, the option is a single value, and no option matches any option.', 'woocommerce' ),
			array( 'status' => 400 )
		);
	}

	/**
	 * Set only the dimensions in the input, so the others keep their value.
	 *
	 * @param \WC_Product           $product    Product object.
	 * @param array<string, string> $dimensions Dimensions keyed by length, width or height.
	 */
	private static function set_product_dimensions( \WC_Product $product, array $dimensions ): void {
		$setters = array(
			'length' => 'set_length',
			'width'  => 'set_width',
			'height' => 'set_height',
		);

		foreach ( array_intersect_key( $dimensions, $setters ) as $dimension => $value ) {
			$product->{$setters[ $dimension ]}( $value );
		}
	}

	/**
	 * Apply product type configuration to a product object.
	 *
	 * @param \WC_Product $product        Product object.
	 * @param array       $product_config Product type configuration.
	 */
	protected static function apply_product_type_config( \WC_Product $product, array $product_config ): void {
		$prop_setters = array(
			'virtual'           => 'set_virtual',
			'downloadable'      => 'set_downloadable',
			'manage_stock'      => 'set_manage_stock',
			'stock_quantity'    => 'set_stock_quantity',
			'stock_status'      => 'set_stock_status',
			'date_on_sale_from' => 'set_date_on_sale_from',
			'date_on_sale_to'   => 'set_date_on_sale_to',
		);

		foreach ( $product_config['product_props'] as $prop => $value ) {
			$setter = $prop_setters[ $prop ] ?? '';

			if ( '' !== $setter && is_callable( array( $product, $setter ) ) ) {
				$product->{$setter}( $value );
			}
		}
	}

	/**
	 * Refuse a Core field that the product type does not take.
	 *
	 * @param \WC_Product $product        Product object.
	 * @param array       $input          Ability input.
	 * @param array       $product_config Product type configuration.
	 * @return null|\WP_Error
	 */
	private static function validate_product_fields_for_config( \WC_Product $product, array $input, array $product_config ) {
		$supported   = $product_config['fields'];
		$unsupported = array_diff( array_keys( $input ), array( 'id', 'type', 'extensions' ), $supported );

		if ( empty( $unsupported ) ) {
			return null;
		}

		$message = sprintf(
			/* translators: 1: product type, 2: comma-separated list of the fields sent, 3: comma-separated list of the fields the type takes. */
			__( 'The %1$s product type does not take %2$s. It takes %3$s.', 'woocommerce' ),
			$product->get_type(),
			implode( ', ', $unsupported ),
			implode( ', ', $supported )
		);

		$parent = in_array( 'attributes', $unsupported, true ) ? self::get_variable_parent( $product ) : null;
		if ( null !== $parent && self::parent_route_takes_attributes( $parent, $product ) ) {
			$message .= ' ' . sprintf(
				/* translators: %d: parent product ID. */
				__( 'To change the options of a variation, update its parent product %d and send the variation in the variations input, with its id and attributes.', 'woocommerce' ),
				$parent->get_id()
			);
		}

		$message .= ' ' . __( 'No product changes were saved.', 'woocommerce' );

		/* translators: Suggested next steps for the caller, usually an agent acting on behalf of the merchant, when omitting a field would change the requested result. */
		$message .= ' ' . __( 'If you can fulfill the request another way, do so. If you can do only part and the merchant’s conditions allow it, explain what they would need to do and ask whether they want you to do your part. Wait for their agreement.', 'woocommerce' );

		return new \WP_Error( 'woocommerce_ability_field_unsupported', $message, array( 'status' => 400 ) );
	}

	/**
	 * Whether an update of the parent takes `variations`, and an item of that
	 * input takes `attributes` for this variation. That item uses the create
	 * fields, so when it takes `attributes`, the refusal came from a direct update.
	 *
	 * @param \WC_Product_Variable $parent_product Parent.
	 * @param \WC_Product          $variation      Variation.
	 * @return bool
	 */
	private static function parent_route_takes_attributes( \WC_Product_Variable $parent_product, \WC_Product $variation ): bool {
		$parent_config    = self::get_product_config_for_product( $parent_product );
		$variation_config = self::get_product_config_for_product( $variation, true );

		return ! is_wp_error( $parent_config ) && in_array( 'variations', $parent_config['fields'], true )
			&& ! is_wp_error( $variation_config ) && in_array( 'attributes', $variation_config['fields'], true );
	}

	/**
	 * Prepare a product field value before passing it to the product setter.
	 *
	 * @param \WC_Product $product           Product being changed.
	 * @param string      $field             Field name.
	 * @param mixed       $value             Field value.
	 * @param int[]       $current_image_ids Image IDs already assigned to the product.
	 * @return mixed|\WP_Error
	 */
	private static function prepare_product_field_value( \WC_Product $product, string $field, $value, array $current_image_ids ) {
		if ( 'attributes' === $field ) {
			return self::prepare_product_attributes( $product, $value );
		}

		if ( 'default_attributes' === $field ) {
			return self::prepare_default_attributes( $product, $value );
		}

		if ( 'low_stock_amount' === $field && null === $value ) {
			return '';
		}

		if ( 'backorders' === $field || 'low_stock_amount' === $field ) {
			// A variation can use its parent's stock without tracking its own.
			if ( ! $product->get_manage_stock( 'edit' ) || ! $product->managing_stock() ) {
				return new \WP_Error(
					'woocommerce_ability_product_stock_management_required',
					sprintf(
						/* translators: %s: product stock field. */
						__( '%s requires stock management to be enabled in the store and manage_stock to be true on this product or variation.', 'woocommerce' ),
						$field
					),
					array( 'status' => 400 )
				);
			}

			return $value;
		}

		if ( 'tax_class' === $field ) {
			if ( '' === $value || 'standard' === $value || ( 'parent' === $value && $product instanceof \WC_Product_Variation ) || in_array( $value, \WC_Tax::get_tax_class_slugs(), true ) ) {
				return $value;
			}

			return new \WP_Error(
				'woocommerce_ability_product_tax_class_not_found',
				__( 'Use an existing tax class slug for tax_class, an empty string or "standard" for standard rates, or "parent" on a variation to inherit its parent’s tax class.', 'woocommerce' ),
				array( 'status' => 400 )
			);
		}

		if ( in_array( $field, array( 'name', 'description', 'short_description' ), true ) && is_string( $value ) ) {
			return wp_kses_post( $value );
		}

		if ( in_array( $field, array( 'status', 'stock_status', 'external_url' ), true ) ) {
			return $value;
		}

		if ( in_array( $field, array( 'regular_price', 'sale_price' ), true ) ) {
			return wc_format_decimal( $value );
		}

		$term_taxonomies = self::get_product_term_taxonomies();
		if ( isset( $term_taxonomies[ $field ] ) ) {
			return self::prepare_product_term_ids( $field, $value, $term_taxonomies[ $field ] );
		}

		if ( 'images' === $field ) {
			return self::prepare_product_image_ids( $value, $current_image_ids );
		}

		if ( 'featured_image_id' === $field ) {
			if ( 0 === $value ) {
				return '';
			}
			$image_ids = self::prepare_product_image_ids( array( $value ), $current_image_ids );

			return is_wp_error( $image_ids ) ? $image_ids : $value;
		}

		if ( in_array( $field, array( 'date_on_sale_from', 'date_on_sale_to' ), true ) ) {
			return self::prepare_product_sale_date( $field, $value );
		}

		if ( 'weight' === $field ) {
			return wc_format_decimal( $value );
		}

		if ( 'shipping_class' === $field ) {
			return self::prepare_product_shipping_class_id( $value );
		}

		if ( is_string( $value ) ) {
			return wc_clean( $value );
		}

		return $value;
	}

	/**
	 * Check that every ID is a term of the taxonomy.
	 *
	 * @param string $field    Input field, for the error message.
	 * @param int[]  $value    Term IDs.
	 * @param string $taxonomy Taxonomy.
	 * @return array<int, int>|\WP_Error
	 */
	private static function prepare_product_term_ids( string $field, array $value, string $taxonomy ) {
		$term_ids = array_values( array_unique( $value ) );

		$missing_ids = array_filter( $term_ids, static fn( int $term_id ): bool => ! get_term( $term_id, $taxonomy ) instanceof \WP_Term );

		if ( ! empty( $missing_ids ) ) {
			return new \WP_Error(
				'woocommerce_product_term_not_found',
				sprintf(
					/* translators: 1: input field, such as categories. 2: comma-separated term IDs. */
					__( 'These %1$s do not exist: %2$s.', 'woocommerce' ),
					$field,
					implode( ', ', $missing_ids )
				),
				array( 'status' => 400 )
			);
		}

		return $term_ids;
	}

	/**
	 * Validate image attachments and require read access for new assignments.
	 *
	 * @param int[] $value       Requested attachment IDs.
	 * @param int[] $current_ids Featured and gallery IDs already assigned to this product.
	 * @return array<int, int>|\WP_Error
	 */
	private static function prepare_product_image_ids( array $value, array $current_ids ) {
		$image_ids   = array_values( array_unique( $value ) );
		$current_ids = array_fill_keys( $current_ids, true );
		$invalid_ids = array_filter(
			$image_ids,
			static fn( int $image_id ): bool => ! wp_attachment_is_image( $image_id )
				|| ( ! isset( $current_ids[ $image_id ] ) && ! current_user_can( 'read_post', $image_id ) )
		);

		if ( ! empty( $invalid_ids ) ) {
			return new \WP_Error(
				'woocommerce_product_image_invalid',
				sprintf(
					/* translators: %s: comma-separated attachment IDs. */
					__( 'Cannot use these IDs as image attachments: %s.', 'woocommerce' ),
					implode( ', ', $invalid_ids )
				),
				array( 'status' => 400 )
			);
		}

		return $image_ids;
	}

	/**
	 * A sale date in store time, or a timestamp when it has a UTC offset. A date-only end keeps the sale running until the end of that day.
	 *
	 * @param string $field Input field.
	 * @param string $value Date string, or empty to remove the date.
	 * @return string|int|\WP_Error
	 */
	private static function prepare_product_sale_date( string $field, string $value ) {
		if ( '' === $value ) {
			return $value;
		}

		if ( ! checkdate( (int) substr( $value, 5, 2 ), (int) substr( $value, 8, 2 ), (int) substr( $value, 0, 4 ) ) ) {
			return new \WP_Error(
				'woocommerce_product_date_invalid',
				__( 'Sale dates must be real dates and times, such as 2030-01-31 or 2030-01-31T18:30:00.', 'woocommerce' ),
				array( 'status' => 400 )
			);
		}

		if ( 'date_on_sale_to' === $field && 10 === strlen( $value ) ) {
			return $value . ' 23:59:59';
		}

		// WC_Data reads an offset only on a time with seconds, so the offset is resolved here.
		if ( false !== strpbrk( substr( $value, 10 ), 'Z+-' ) ) {
			return ( new \DateTimeImmutable( $value ) )->getTimestamp();
		}

		return $value;
	}

	/**
	 * Get a schema-compatible pattern for sale date inputs.
	 *
	 * @return string
	 */
	private static function get_product_date_input_pattern(): string {
		return '^(?:[0-9]{4}-[0-9]{2}-[0-9]{2}(?:[T ](?:[01][0-9]|2[0-3]):[0-5][0-9](?::[0-5][0-9])?(?:Z|[+-](?:[01][0-9]|2[0-3]):[0-5][0-9])?)?)?$';
	}

	/**
	 * Get the term ID of a shipping class slug, or 0 for an empty slug.
	 *
	 * @param string $value Shipping class slug.
	 * @return int|\WP_Error
	 */
	private static function prepare_product_shipping_class_id( string $value ) {
		if ( '' === $value ) {
			return 0;
		}

		$term = get_term_by( 'slug', sanitize_title( $value ), 'product_shipping_class' );

		if ( ! $term instanceof \WP_Term ) {
			return new \WP_Error(
				'woocommerce_product_shipping_class_not_found',
				sprintf(
					/* translators: %s: shipping class slug sent in the input. */
					__( 'Shipping class "%s" not found. Send the slug of an existing shipping class, or an empty string to remove it.', 'woocommerce' ),
					$value
				),
				array( 'status' => 400 )
			);
		}

		return $term->term_id;
	}

	/**
	 * Characters a GTIN input may contain. The setter would strip any other character, so the schema
	 * refuses it instead. The pattern ends with (?![\s\S]) because $ also matches before a final newline.
	 *
	 * @return string
	 */
	private static function get_global_unique_id_input_pattern(): string {
		return '^[' . \WC_Product::GLOBAL_UNIQUE_ID_CHARACTERS . ']*(?![\s\S])';
	}

	/**
	 * Get a schema-compatible pattern for non-negative weight and dimension inputs.
	 *
	 * @return string
	 */
	private static function get_product_measurement_input_pattern(): string {
		$decimal_separators = preg_quote( implode( '', self::get_product_price_decimal_separators() ), '/' );

		return '^(?:[0-9]+(?:[' . $decimal_separators . '][0-9]+)?|[' . $decimal_separators . '][0-9]+|)$';
	}

	/**
	 * Get a schema-compatible pattern for product price inputs.
	 *
	 * @return string
	 */
	private static function get_product_price_input_pattern(): string {
		$decimal_separators        = array_map(
			static function ( string $separator ): string {
				return preg_quote( $separator, '/' );
			},
			self::get_product_price_decimal_separators()
		);
		$decimal_separator_pattern = implode( '', $decimal_separators );

		return '^(?:-?(?:[0-9]+(?:[' . $decimal_separator_pattern . '][0-9]+)?|[' . $decimal_separator_pattern . '][0-9]+)|)$';
	}

	/**
	 * Get decimal separators accepted by WooCommerce decimal formatting.
	 *
	 * @return array<int, string>
	 */
	private static function get_product_price_decimal_separators(): array {
		$locale = localeconv();

		return array_values(
			array_unique(
				array_filter(
					array(
						wc_get_price_decimal_separator(),
						$locale['decimal_point'] ?? '',
						$locale['mon_decimal_point'] ?? '',
					),
					static function ( $separator ): bool {
						return is_string( $separator ) && '' !== $separator;
					}
				)
			)
		);
	}

	/**
	 * Convert a WooCommerce data exception to a WordPress error.
	 *
	 * @param \WC_Data_Exception $exception Exception.
	 * @return \WP_Error
	 */
	protected static function get_product_data_exception_error( \WC_Data_Exception $exception ): \WP_Error {
		return new \WP_Error(
			$exception->getErrorCode(),
			$exception->getMessage(),
			$exception->getErrorData()
		);
	}

	/**
	 * Save a product and return a failure if WooCommerce did not persist it.
	 *
	 * @param \WC_Product $product      Product object.
	 * @param string      $failure_code Error code to use when save returns no ID.
	 * @return null|\WP_Error
	 */
	protected static function save_product( \WC_Product $product, string $failure_code ) {
		try {
			$product_id = $product->save();
		} catch ( \WC_Data_Exception $exception ) {
			return self::get_product_data_exception_error( $exception );
		} catch ( \Exception $exception ) {
			if ( function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->error(
					'WooCommerce domain ability failed to save product.',
					array(
						'source'        => 'woocommerce-abilities',
						'failure_code'  => $failure_code,
						'product_id'    => $product->get_id(),
						'exception'     => get_class( $exception ),
						'error_message' => $exception->getMessage(),
					)
				);
			}

			return new \WP_Error(
				$failure_code,
				__( 'Failed to save product.', 'woocommerce' ),
				array( 'status' => 500 )
			);
		}

		if ( $product_id <= 0 || $product->get_id() <= 0 ) {
			return new \WP_Error(
				$failure_code,
				__( 'Failed to save product.', 'woocommerce' ),
				array( 'status' => 500 )
			);
		}

		return null;
	}

	/**
	 * Format a product as it is stored after a save, so the response shows what hooks and after-save callbacks wrote.
	 *
	 * @param \WC_Product $product Saved product object.
	 * @return array|\WP_Error A WP_Error when the product cannot be read back.
	 */
	protected static function format_saved_product_for_response( \WC_Product $product ) {
		$stored = wc_get_product( $product->get_id() );
		if ( ! $stored instanceof \WC_Product ) {
			return new \WP_Error( 'woocommerce_product_not_read_back', __( 'The product was saved but could not be read back.', 'woocommerce' ), array( 'status' => 500 ) );
		}

		return self::format_product_for_response( $stored );
	}

	/**
	 * Format products for ability output. One product that fails returns its error.
	 *
	 * @param \WC_Product[] $products Product objects.
	 * @return array|\WP_Error
	 */
	protected static function format_products_for_response( array $products ) {
		ExtensibleAbilitiesRuntime::prime( 'product', $products );
		$formatted = array();
		foreach ( $products as $product ) {
			$data = self::format_product_for_response( $product );
			if ( is_wp_error( $data ) ) {
				return $data;
			}
			$formatted[] = $data;
		}
		return $formatted;
	}

	/**
	 * Format a product for ability output.
	 *
	 * @param \WC_Product $product Product object.
	 * @return array|\WP_Error A WP_Error when an extension field value does not match its schema.
	 */
	protected static function format_product_for_response( \WC_Product $product ) {
		$stock_quantity   = $product->get_stock_quantity();
		$low_stock_amount = $product->get_low_stock_amount();
		$permalink        = $product->get_permalink();

		$images = array();
		foreach ( $product->get_gallery_image_ids() as $attachment_id ) {
			$image = self::format_product_image_for_response( (int) $attachment_id );
			if ( null !== $image ) {
				$images[] = $image;
			}
		}

		$attributes = self::format_product_attributes( $product );
		$data       = array(
			'id'                 => $product->get_id(),
			'name'               => $product->get_name(),
			'slug'               => $product->get_slug(),
			'type'               => $product->get_type(),
			'status'             => $product->get_status(),
			'sku'                => $product->get_sku(),
			'global_unique_id'   => $product->get_global_unique_id(),
			'mpn'                => $product->get_mpn(),
			'currency'           => get_woocommerce_currency(),
			'currency_symbol'    => html_entity_decode(
				get_woocommerce_currency_symbol(),
				ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401
			),
			'price'              => self::format_amount_for_response( $product->get_price() ),
			'regular_price'      => self::format_amount_for_response( $product->get_regular_price() ),
			'sale_price'         => self::format_amount_for_response( $product->get_sale_price() ),
			'on_sale'            => (bool) $product->is_on_sale(),
			'stock_status'       => $product->get_stock_status(),
			'manage_stock'       => (bool) $product->get_manage_stock(),
			'sold_individually'  => (bool) $product->get_sold_individually(),
			'virtual'            => (bool) $product->get_virtual(),
			'downloadable'       => (bool) $product->get_downloadable(),
			'grouped_products'   => $product instanceof \WC_Product_Grouped ? array_map( 'absint', $product->get_children( 'edit' ) ) : array(),
			'categories'         => self::format_product_terms_for_response( $product->get_category_ids( 'edit' ), 'product_cat' ),
			'tags'               => self::format_product_terms_for_response( $product->get_tag_ids( 'edit' ), 'product_tag' ),
			'brands'             => self::format_product_terms_for_response( $product->get_brand_ids( 'edit' ), 'product_brand' ),
			'catalog_visibility' => $product->get_catalog_visibility(),
			'featured'           => (bool) $product->get_featured(),
			'description'        => $product->get_description(),
			'short_description'  => $product->get_short_description(),
			'images'             => $images,
			'weight'             => $product->get_weight(),
			'dimensions'         => array(
				'length' => $product->get_length(),
				'width'  => $product->get_width(),
				'height' => $product->get_height(),
			),
			'shipping_required'  => (bool) $product->needs_shipping(),
			'shipping_class'     => $product->get_shipping_class(),
			'shipping_class_id'  => $product->get_shipping_class_id(),
			'tax_status'         => $product->get_tax_status(),
			'tax_class'          => $product instanceof \WC_Product_Variation ? $product->get_tax_class( 'edit' ) : $product->get_tax_class(),
			'backorders'         => $product->get_backorders(),
			'parent_id'          => (int) $product->get_parent_id(),
			'attributes'         => array_values( $attributes ),
			'variation_ids'      => $product instanceof \WC_Product_Variable ? self::read_variation_children( $product, false )['all'] : array(),
		);

		if ( $product instanceof \WC_Product_Variable ) {
			$data['default_attributes'] = array();
			foreach ( $product->get_default_attributes() as $key => $option ) {
				$attribute = $attributes[ $key ] ?? null;
				if ( empty( $attribute['variation'] ) || '' === $option || ! in_array( $option, $attribute['options'], true ) ) {
					continue;
				}
				$data['default_attributes'][] = array(
					'id'     => $attribute['id'],
					'name'   => $attribute['name'],
					'option' => $option,
				);
			}
		}

		if ( false !== $permalink ) {
			$data['permalink'] = $permalink;
		}
		if ( null !== $stock_quantity ) {
			$data['stock_quantity'] = wc_stock_amount( $stock_quantity );
		}
		if ( is_numeric( $low_stock_amount ) ) {
			$data['low_stock_amount'] = wc_stock_amount( (float) $low_stock_amount );
		}
		if ( $product instanceof \WC_Product_External ) {
			$external_url = $product->get_product_url();
			$button_text  = $product->get_button_text();
			if ( '' !== $external_url ) {
				$data['external_url'] = $external_url;
			}
			if ( '' !== $button_text ) {
				$data['button_text'] = $button_text;
			}
		}

		$data += array_filter(
			array(
				'featured_image'    => self::format_product_image_for_response( self::get_featured_image_id_for_response( $product ) ),
				'date_on_sale_from' => self::format_date_for_response( $product->get_date_on_sale_from( 'edit' ), false ),
				'date_on_sale_to'   => self::format_date_for_response( $product->get_date_on_sale_to( 'edit' ), false ),
				'date_created'      => self::format_date_for_response( $product->get_date_created(), false ),
				'date_created_gmt'  => self::format_date_for_response( $product->get_date_created() ),
				'date_modified'     => self::format_date_for_response( $product->get_date_modified(), false ),
				'date_modified_gmt' => self::format_date_for_response( $product->get_date_modified() ),
			)
		);

		return ExtensibleAbilitiesRuntime::add_fields_to_object( $data, 'product', $product );
	}

	/**
	 * Format the attributes of a product for output, in the shape of the
	 * `attributes` input: options on a parent, one option on a variation.
	 *
	 * @param \WC_Product $product Product object.
	 * @return array<int|string, array<string, mixed>> Attributes keyed by slug.
	 */
	private static function format_product_attributes( \WC_Product $product ): array {
		$output = array();

		foreach ( $product->get_attributes() as $slug => $attribute ) {
			if ( $attribute instanceof \WC_Product_Attribute ) {
				$output[ $slug ] = array(
					'id'        => $attribute->get_id(),
					'name'      => wc_attribute_label( $attribute->get_name(), $product ),
					'options'   => self::get_attribute_option_slugs( $attribute ),
					'visible'   => (bool) $attribute->get_visible(),
					'variation' => (bool) $attribute->get_variation(),
				);
			} else {
				$picked = array(
					'id'   => taxonomy_is_product_attribute( (string) $slug ) ? wc_attribute_taxonomy_id_by_name( (string) $slug ) : 0,
					'name' => wc_attribute_label( (string) $slug, $product ),
				);
				if ( '' !== (string) $attribute ) {
					$picked['option'] = (string) $attribute;
				}
				$output[ $slug ] = $picked;
			}
		}

		return $output;
	}

	/**
	 * Get the output schema of product-create and product-update: the product,
	 * and the variations the call created or changed.
	 *
	 * @return array
	 */
	protected static function get_product_mutation_output_schema(): array {
		$schema = self::get_entity_output_schema( 'product', self::get_product_output_schema() );

		$schema['properties']['variations'] = array(
			'type'        => 'array',
			'description' => __( 'The variations the call created or changed, in input order. Deleted variations are not listed.', 'woocommerce' ),
			'items'       => ExtensibleAbilitiesRuntime::add_fields_schema( self::get_single_product_output_schema(), 'product', array( self::class, 'field_applies_to_variations' ) ),
		);

		return $schema;
	}

	/**
	 * Build the response of product-create and product-update. The slug comes
	 * from the stored post, because the data store does not set the slug that
	 * WordPress generates back on the object.
	 *
	 * @param \WC_Product             $product    Saved product.
	 * @param \WC_Product_Variation[] $variations Variations the call saved, in input order.
	 * @return array|\WP_Error A WP_Error when an extension field value does not match its schema.
	 */
	protected static function format_product_mutation_response( \WC_Product $product, array $variations ) {
		$formatted = array();
		foreach ( array_merge( array( $product ), array_values( $variations ) ) as $saved ) {
			$data = self::format_saved_product_for_response( $saved );
			if ( is_wp_error( $data ) ) {
				return $data;
			}
			$formatted[] = array_merge( $data, array( 'slug' => (string) get_post_field( 'post_name', $saved->get_id() ) ) );
		}

		return array(
			'product'    => array_shift( $formatted ),
			'variations' => $formatted,
		);
	}

	/**
	 * Whether a product field can apply to a variation, from its `object_types`.
	 *
	 * The variation schemas list a field for every `WC_Product_Variation`
	 * subclass type, such as one from the `woocommerce_ability_variation_product_type`
	 * filter. A field with an `exclude` list is listed unless it excludes
	 * `variation`, which then covers every variation. With `exact`, a variation
	 * of another type can still take it. A write still refuses the field when it
	 * does not apply to the variation.
	 *
	 * @param array<string, mixed> $args Field arguments from `register_field()`.
	 * @return bool
	 */
	public static function field_applies_to_variations( array $args ): bool {
		if ( empty( $args['object_types'] ) ) {
			return true;
		}
		if ( isset( $args['object_types']['exclude'] ) ) {
			return ! empty( $args['object_types']['exact'] ) || ! in_array( ProductType::VARIATION, $args['object_types']['exclude'], true );
		}
		foreach ( $args['object_types']['include'] as $object_type ) {
			if ( is_a( \WC_Product_Factory::get_product_classname( 0, $object_type ), \WC_Product_Variation::class, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Terms of a product in one taxonomy. Loading a product caches its terms, so this adds no query per product.
	 *
	 * @param array<int, int|string> $term_ids Term IDs of the product.
	 * @param string                 $taxonomy Taxonomy, such as `product_cat`.
	 * @return array<int, array{id: int, name: string, slug: string}>
	 */
	private static function format_product_terms_for_response( array $term_ids, string $taxonomy ): array {
		if ( ! taxonomy_exists( $taxonomy ) ) {
			return array();
		}

		$terms = array();

		foreach ( $term_ids as $term_id ) {
			$term = get_term( (int) $term_id, $taxonomy );

			if ( $term instanceof \WP_Term ) {
				$terms[] = array(
					'id'   => $term->term_id,
					'name' => html_entity_decode( $term->name, ENT_QUOTES | ENT_HTML5 ),
					'slug' => $term->slug,
				);
			}
		}

		return $terms;
	}

	/**
	 * Keep the attachment ID even when its full-size URL is unavailable.
	 *
	 * @param int $attachment_id Image attachment ID.
	 * @return array|null
	 */
	private static function format_product_image_for_response( int $attachment_id ): ?array {
		if ( ! $attachment_id || ! wp_attachment_is_image( $attachment_id ) ) {
			return null;
		}

		$image = array( 'id' => $attachment_id );
		$src   = wp_get_attachment_image_src( $attachment_id, 'full' );
		if ( is_array( $src ) ) {
			$image['src'] = (string) $src[0];
		}
		$image['name'] = get_post_field( 'post_title', $attachment_id );
		$image['alt']  = (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true );

		return $image;
	}

	/**
	 * Get the featured image for editing. For variations, skip display filters and parent fallback so callers can write back the stored selection.
	 *
	 * @param \WC_Product $product Product object.
	 * @return int
	 */
	private static function get_featured_image_id_for_response( \WC_Product $product ): int {
		return (int) $product->get_image_id( $product instanceof \WC_Product_Variation ? 'edit' : 'view' );
	}

	/**
	 * Attachment IDs of a product's featured image and gallery, without duplicates.
	 *
	 * @param \WC_Product $product Product object.
	 * @return array<int, int>
	 */
	protected static function get_product_image_ids( \WC_Product $product ): array {
		$image_ids = array_merge( array( self::get_featured_image_id_for_response( $product ) ), array_map( 'intval', $product->get_gallery_image_ids() ) );

		return array_values( array_unique( array_filter( $image_ids ) ) );
	}

	/**
	 * Get the schema for a single product in a response.
	 *
	 * @return array
	 */
	protected static function get_product_output_schema(): array {
		return ExtensibleAbilitiesRuntime::add_fields_schema( self::get_single_product_output_schema(), 'product' );
	}

	/**
	 * Get the schema of a product in a response.
	 *
	 * @return array
	 */
	private static function get_single_product_output_schema(): array {
		$image_schema = array(
			'type'                 => 'object',
			'properties'           => array(
				'id'   => array( 'type' => 'integer' ),
				'src'  => array(
					'type'   => 'string',
					'format' => 'uri',
				),
				'name' => array( 'type' => 'string' ),
				'alt'  => array( 'type' => 'string' ),
			),
			'additionalProperties' => false,
		);

		return array(
			'type'                 => 'object',
			'properties'           => array(
				'id'                 => array( 'type' => 'integer' ),
				'name'               => array( 'type' => 'string' ),
				'slug'               => array( 'type' => 'string' ),
				'permalink'          => array(
					'type'        => 'string',
					'description' => __( 'Product permalink. Omitted when no public permalink is available.', 'woocommerce' ),
					'format'      => 'uri',
				),
				'type'               => array(
					'type'        => 'string',
					'description' => __( 'Internal product type slug, such as simple, external, grouped, variable or variation.', 'woocommerce' ),
				),
				'status'             => array(
					'type' => 'string',
					'enum' => self::get_product_output_status_slugs(),
				),
				'sku'                => array( 'type' => 'string' ),
				'global_unique_id'   => array( 'type' => 'string' ),
				'mpn'                => array( 'type' => 'string' ),
				'currency'           => array(
					'type' => 'string',
					'enum' => array_keys( get_woocommerce_currencies() ),
				),
				'currency_symbol'    => array( 'type' => 'string' ),
				'price'              => array(
					'type'        => 'string',
					'description' => __( 'Decimal price as a string, without a currency symbol.', 'woocommerce' ),
				),
				'regular_price'      => array(
					'type'        => 'string',
					'description' => __( 'Decimal price as a string, without a currency symbol.', 'woocommerce' ),
				),
				'sale_price'         => array(
					'type'        => 'string',
					'description' => __( 'Decimal price as a string, without a currency symbol.', 'woocommerce' ),
				),
				'on_sale'            => array(
					'type'        => 'boolean',
					'description' => __( 'Whether the sale price applies now, taking the sale dates into account.', 'woocommerce' ),
				),
				'date_on_sale_from'  => array(
					'type'        => 'string',
					'description' => __( 'Start of the sale in the store timezone. Omitted when the sale has no start date.', 'woocommerce' ),
					'format'      => 'date-time',
				),
				'date_on_sale_to'    => array(
					'type'        => 'string',
					'description' => __( 'End of the sale in the store timezone. Omitted when the sale has no end date.', 'woocommerce' ),
					'format'      => 'date-time',
				),
				'stock_status'       => array(
					'type' => 'string',
					'enum' => array_keys( wc_get_product_stock_status_options() ),
				),
				'stock_quantity'     => array(
					'type'        => self::get_product_stock_quantity_schema_type(),
					'description' => __( 'Current stock quantity. Omitted when no stock quantity is set.', 'woocommerce' ),
				),
				'manage_stock'       => array( 'type' => 'boolean' ),
				'sold_individually'  => array( 'type' => 'boolean' ),
				'virtual'            => array( 'type' => 'boolean' ),
				'downloadable'       => array( 'type' => 'boolean' ),
				'external_url'       => array(
					'type'        => 'string',
					'description' => __( 'External product URL. Omitted when the product is not external or no URL is set.', 'woocommerce' ),
					'format'      => 'uri',
				),
				'button_text'        => array(
					'type'        => 'string',
					'description' => __( 'Button text. Omitted when the product is not external or no button text is set.', 'woocommerce' ),
				),
				'grouped_products'   => array(
					'type'        => 'array',
					'description' => __( 'Product IDs included as children of a grouped product.', 'woocommerce' ),
					'items'       => array( 'type' => 'integer' ),
				),
				'parent_id'          => array(
					'type'        => 'integer',
					'description' => __( 'ID of the variable product of a variation, or 0.', 'woocommerce' ),
				),
				'attributes'         => array(
					'type'        => 'array',
					'description' => __( 'Attributes with their options on a product, or the option each attribute picks on a variation. For a global attribute the options are term slugs.', 'woocommerce' ),
					'items'       => array(
						'type'                 => 'object',
						'properties'           => array(
							'id'        => array(
								'type'        => 'integer',
								'description' => __( 'ID of the global attribute, or 0 for an attribute of this product only.', 'woocommerce' ),
							),
							'name'      => array( 'type' => 'string' ),
							'options'   => array(
								'type'  => 'array',
								'items' => array( 'type' => 'string' ),
							),
							'option'    => array(
								'type'        => 'string',
								'description' => __( 'The option a variation picks. Omitted when the variation matches any option.', 'woocommerce' ),
							),
							'visible'   => array( 'type' => 'boolean' ),
							'variation' => array(
								'type'        => 'boolean',
								'description' => __( 'Whether the variations pick an option of this attribute.', 'woocommerce' ),
							),
						),
						'required'             => array( 'name' ),
						'additionalProperties' => false,
					),
				),
				'default_attributes' => self::get_default_attributes_schema(),
				'categories'         => self::get_product_terms_output_schema(),
				'tags'               => self::get_product_terms_output_schema(),
				'brands'             => self::get_product_terms_output_schema(),
				'catalog_visibility' => array(
					'type' => 'string',
					'enum' => array_keys( wc_get_product_visibility_options() ),
				),
				'featured'           => array( 'type' => 'boolean' ),
				'description'        => array( 'type' => 'string' ),
				'short_description'  => array( 'type' => 'string' ),
				'featured_image'     => $image_schema + array( 'description' => __( 'Featured image. Omitted when none is set on the product or variation, including when a variation displays only its parent’s image.', 'woocommerce' ) ),
				'images'             => array(
					'type'        => 'array',
					'description' => __( 'Gallery images in stored order.', 'woocommerce' ),
					'items'       => $image_schema,
				),
				'weight'             => array(
					'type'        => 'string',
					'description' => sprintf(
						/* translators: %s: weight unit, such as kg. */
						__( 'Decimal string in %s, or empty when not set.', 'woocommerce' ),
						get_option( 'woocommerce_weight_unit' )
					),
				),
				'dimensions'         => array(
					'type'                 => 'object',
					'description'          => sprintf(
						/* translators: %s: dimension unit, such as cm. */
						__( 'Decimal strings in %s, each empty when not set.', 'woocommerce' ),
						get_option( 'woocommerce_dimension_unit' )
					),
					'properties'           => array(
						'length' => array( 'type' => 'string' ),
						'width'  => array( 'type' => 'string' ),
						'height' => array( 'type' => 'string' ),
					),
					'additionalProperties' => false,
				),
				'shipping_required'  => array( 'type' => 'boolean' ),
				'shipping_class'     => array(
					'type'        => 'string',
					'description' => __( 'Shipping class slug, or empty when the product has none.', 'woocommerce' ),
				),
				'shipping_class_id'  => array(
					'type'        => 'integer',
					'description' => __( 'Shipping class term ID, or 0 when the product has none.', 'woocommerce' ),
				),
				'tax_status'         => array(
					'type' => 'string',
					'enum' => array( ProductTaxStatus::TAXABLE, ProductTaxStatus::SHIPPING, ProductTaxStatus::NONE ),
				),
				'tax_class'          => array(
					'type'        => 'string',
					'description' => __( 'Tax class slug, an empty string for standard rates, or "parent" when a variation inherits its parent’s tax class.', 'woocommerce' ),
				),
				'backorders'         => array(
					'type' => 'string',
					'enum' => array_keys( wc_get_product_backorder_options() ),
				),
				'low_stock_amount'   => array(
					'type'        => self::get_product_stock_quantity_schema_type(),
					'description' => __( 'Low stock threshold of the product. Omitted when the store-wide threshold applies.', 'woocommerce' ),
				),
				'variation_ids'      => array(
					'type'        => 'array',
					'description' => __( 'IDs of the variations of a variable product.', 'woocommerce' ),
					'items'       => array( 'type' => 'integer' ),
				),
				'date_created'       => array(
					'type'        => 'string',
					'format'      => 'date-time',
					'description' => __( 'Product creation date in the store timezone. Omitted when no creation date is available.', 'woocommerce' ),
				),
				'date_created_gmt'   => array(
					'type'        => 'string',
					'format'      => 'date-time',
					'description' => __( 'Product creation date in UTC. Omitted when no creation date is available.', 'woocommerce' ),
				),
				'date_modified'      => array(
					'type'        => 'string',
					'format'      => 'date-time',
					'description' => __( 'Product modification date in the store timezone. Omitted when no modification date is available.', 'woocommerce' ),
				),
				'date_modified_gmt'  => array(
					'type'        => 'string',
					'format'      => 'date-time',
					'description' => __( 'Product modification date in UTC. Omitted when no modification date is available.', 'woocommerce' ),
				),
			),
			'additionalProperties' => false,
		);
	}

	/**
	 * Schema of a product's terms in one taxonomy.
	 *
	 * @return array
	 */
	private static function get_product_terms_output_schema(): array {
		return array(
			'type'  => 'array',
			'items' => array(
				'type'                 => 'object',
				'properties'           => array(
					'id'   => array( 'type' => 'integer' ),
					'name' => array( 'type' => 'string' ),
					'slug' => array( 'type' => 'string' ),
				),
				'additionalProperties' => false,
			),
		);
	}

	/**
	 * Get the schema type for product stock quantities.
	 *
	 * WooCommerce stock quantities can support fractional values when the
	 * stock amount filter is configured to return non-integer amounts.
	 *
	 * @return string
	 */
	protected static function get_product_stock_quantity_schema_type(): string {
		return wc_is_stock_amount_integer() ? 'integer' : 'number';
	}
}
