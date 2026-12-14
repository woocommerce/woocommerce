<?php

declare( strict_types = 1);

/**
 * WC_Brands_Import_Export class.
 *
 * Adds the Brands column to the product CSV importer and exporter, in wp-admin and elsewhere (e.g. WP-CLI).
 *
 * Important: For internal use only by the Automattic\WooCommerce\Internal\Brands package.
 *
 * @since 11.5.0
 */
class WC_Brands_Import_Export {

	/**
	 * Register the product CSV import and export hooks.
	 */
	public static function init(): void {
		add_filter( 'woocommerce_csv_product_import_mapping_options', array( __CLASS__, 'add_column_to_importer_exporter' ), 10 );
		add_filter( 'woocommerce_csv_product_import_mapping_default_columns', array( __CLASS__, 'add_default_column_mapping' ), 10 );
		add_filter( 'woocommerce_product_importer_formatting_callbacks', array( __CLASS__, 'add_formatting_callback' ), 10, 2 );
		add_action( 'woocommerce_product_import_inserted_product_object', array( __CLASS__, 'process_import' ), 10, 2 );
		add_filter( 'woocommerce_product_export_column_names', array( __CLASS__, 'add_column_to_importer_exporter' ), 10 );
		add_filter( 'woocommerce_product_export_product_default_columns', array( __CLASS__, 'add_column_to_importer_exporter' ), 10 );
		add_filter( 'woocommerce_product_export_product_column_brand_ids', array( __CLASS__, 'get_column_value_brand_ids' ), 10, 2 );
	}

	/**
	 * Add csv column for importing/exporting.
	 *
	 * @param  array $options Mapping options.
	 * @return array $options
	 */
	public static function add_column_to_importer_exporter( $options ) {
		$options['brand_ids'] = __( 'Brands', 'woocommerce' );
		return $options;
	}

	/**
	 * Add default column mapping.
	 *
	 * @param  array $mappings Mappings.
	 * @return array $mappings
	 */
	public static function add_default_column_mapping( $mappings ) {
		$new_mapping = array( __( 'Brands', 'woocommerce' ) => 'brand_ids' );
		return array_merge( $mappings, $new_mapping );
	}

	/**
	 * Add formatting callback for brand_ids during CSV import.
	 *
	 * @param  array               $callbacks Formatting callbacks.
	 * @param  WC_Product_Importer $importer  Importer instance.
	 * @return array $callbacks
	 */
	public static function add_formatting_callback( $callbacks, $importer ) {
		$mapped_keys = $importer->get_mapped_keys();

		// Find the index of brand_ids in the mapped keys.
		$brand_ids_index = array_search( 'brand_ids', $mapped_keys, true );

		// If brand_ids exists in the mapping, add our custom parser.
		if ( false !== $brand_ids_index ) {
			$callbacks[ $brand_ids_index ] = array( __CLASS__, 'parse_brands_field' );
		}

		return $callbacks;
	}

	/**
	 * Add brands to newly imported product.
	 *
	 * @param WC_Product $product Product being imported.
	 * @param array      $data    Raw CSV data.
	 */
	public static function process_import( $product, $data ): void {
		if ( empty( $data['brand_ids'] ) || ! is_array( $data['brand_ids'] ) ) {
			return;
		}

		$brand_ids = array_map( 'intval', $data['brand_ids'] );
		wp_set_object_terms( $product->get_id(), $brand_ids, 'product_brand' );
	}

	/**
	 * Parse brands field from a CSV during import.
	 *
	 * Based on WC_Product_CSV_Importer::parse_categories_field()
	 *
	 * @param string $value Field value.
	 * @return array
	 */
	public static function parse_brands_field( $value ) {

		if ( empty( $value ) ) {
			return array();
		}

		// Based on WC_Product_Importer::explode_values().
		$values    = str_replace( '\\,', '::separator::', explode( ',', $value ) );
		$row_terms = array();
		foreach ( $values as $row_value ) {
			$row_terms[] = trim( str_replace( '::separator::', ',', $row_value ) );
		}

		$brands = array();
		foreach ( $row_terms as $row_term ) {
			$parent = null;
			$_terms = array_map( 'trim', explode( '>', $row_term ) );
			$total  = count( $_terms );

			foreach ( $_terms as $index => $_term ) {
				// Don't allow users without capabilities to create new brands.
				if ( ! current_user_can( 'manage_product_terms' ) ) {
					break;
				}

				$term = term_exists( $_term, 'product_brand', $parent );

				if ( is_array( $term ) ) {
					$term_id = (int) $term['term_id'];
				} else {
					$term = wp_insert_term( $_term, 'product_brand', array( 'parent' => intval( $parent ) ) );

					if ( is_wp_error( $term ) ) {
						break; // We cannot continue if the term cannot be inserted.
					}

					$term_id = (int) $term['term_id'];
				}

				// Only requires assign the last category.
				if ( ( 1 + $index ) === $total ) {
					$brands[] = $term_id;
				} else {
					// Store parent to be able to insert or query brands based in parent ID.
					$parent = $term_id;
				}
			}
		}

		return $brands;
	}

	/**
	 * Get brands column value for csv export.
	 *
	 * @param string     $value   What will be exported.
	 * @param WC_Product $product Product being exported.
	 * @return string    Brands separated by commas and child brands as "parent > child".
	 */
	public static function get_column_value_brand_ids( $value, $product ) {
		$terms = wp_get_post_terms( $product->get_id(), 'product_brand', array( 'fields' => 'ids' ) );

		if ( is_wp_error( $terms ) || ! $terms ) {
			return '';
		}

		$brand_ids = wp_parse_id_list( $terms );

		// Based on WC_CSV_Exporter::format_term_ids().
		$formatted_brands = array();
		foreach ( $brand_ids as $brand_id ) {
			$formatted_term = array();
			$ancestor_ids   = array_reverse( get_ancestors( $brand_id, 'product_brand' ) );

			foreach ( $ancestor_ids as $ancestor_id ) {
				$term = get_term( $ancestor_id, 'product_brand' );
				if ( $term && ! is_wp_error( $term ) ) {
					$formatted_term[] = $term->name;
				}
			}

			$term = get_term( $brand_id, 'product_brand' );

			if ( $term && ! is_wp_error( $term ) ) {
				$formatted_term[] = $term->name;
			}

			$formatted_brands[] = implode( ' > ', $formatted_term );
		}

		// Based on WC_CSV_Exporter::implode_values().
		$values_to_implode = array();
		foreach ( $formatted_brands as $brand ) {
			$values_to_implode[] = str_replace( ',', '\\,', $brand );
		}

		return implode( ', ', $values_to_implode );
	}
}
