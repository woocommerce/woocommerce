<?php
/**
 * Products query ability definition file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain;

use Automattic\WooCommerce\Abilities\AbilityDefinition;
use Automattic\WooCommerce\Abilities\ExtensibleAbilities;
use Automattic\WooCommerce\Enums\ProductType;
use Automattic\WooCommerce\Internal\Abilities\AbilitiesLoader;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\ProductAbilityTrait;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the WooCommerce products query ability.
 */
class ProductsQuery extends AbstractDomainAbility implements AbilityDefinition {

	use ProductAbilityTrait;

	/**
	 * Query var that limits a query to the children of these product types.
	 */
	private const PARENT_TYPES_QUERY_VAR = 'woocommerce_ability_parent_types';

	/**
	 * Taxonomies of the term filters, keyed by input property.
	 */
	private const TERM_FILTERS = array(
		'category' => 'product_cat',
		'tag'      => 'product_tag',
		'brand'    => 'product_brand',
	);

	/**
	 * Get the ability name.
	 *
	 * @return string
	 *
	 * @since 10.9.0
	 */
	public static function get_name(): string {
		return 'woocommerce/products-query';
	}

	/**
	 * Get the ability registration arguments.
	 *
	 * @return array
	 *
	 * @since 10.9.0
	 */
	public static function get_registration_args(): array {
		return array(
			'label'               => __( 'Query products', 'woocommerce' ),
			'description'         => __(
				'Find a product by ID or list matches by newest creation date first, with highest ID first for ties. To scan the live catalog, start on page 1. Pass each next_cursor unchanged as cursor with the same filters until next_cursor is absent. The totals cover all current matches on each request. Products that match throughout the scan appear once if their creation dates stay the same. Changing a creation date can cause a product to be skipped or repeated.',
				'woocommerce'
			),
			'category'            => 'woocommerce',
			'input_schema'        => self::get_input_schema(),
			'output_schema'       => self::get_output_schema(),
			'execute_callback'    => array( __CLASS__, 'execute' ),
			'permission_callback' => array( __CLASS__, 'can_query_products' ),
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
	 * Query products.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 *
	 * @since 10.9.0
	 */
	public static function execute( array $input ) {
		$cursor = null;
		if ( isset( $input['cursor'] ) ) {
			if ( isset( $input['id'] ) || ( $input['page'] ?? 1 ) > 1 ) {
				return new \WP_Error(
					'woocommerce_ability_conflicting_cursor',
					__( 'Use the cursor with the same filters and omit the product ID and page number.', 'woocommerce' ),
					array( 'status' => 400 )
				);
			}

			$cursor = self::decode_cursor( $input['cursor'] );
			if ( null === $cursor ) {
				return new \WP_Error(
					'woocommerce_ability_invalid_cursor',
					__( 'Pass the next_cursor returned by a previous product query.', 'woocommerce' ),
					array( 'status' => 400 )
				);
			}
		}

		if ( ! empty( $input['id'] ) && ! empty( $input['filters'] ) ) {
			return new \WP_Error(
				'woocommerce_ability_filters_with_id',
				__( 'Send either an id or filters, not both.', 'woocommerce' ),
				array( 'status' => 400 )
			);
		}

		if ( ! empty( $input['id'] ) ) {
			$product = self::get_product_from_input( $input );

			if ( is_wp_error( $product ) ) {
				return $product;
			}

			$products = self::format_products_for_response( array( $product ) );
			if ( is_wp_error( $products ) ) {
				return $products;
			}

			return array(
				'products'    => $products,
				'total'       => 1,
				'total_pages' => 1,
				'page'        => 1,
				'per_page'    => 1,
			);
		}

		$page     = $input['page'] ?? 1;
		$per_page = $input['per_page'] ?? 10;
		$args     = array(
			'limit'    => $per_page,
			'page'     => $page,
			'paginate' => true,
			'return'   => 'objects',
			'orderby'  => array(
				'date' => 'DESC',
				'ID'   => 'DESC',
			),
		);

		foreach ( array( 'status', 'stock_status' ) as $field ) {
			if ( ! empty( $input[ $field ] ) ) {
				$args[ $field ] = $input[ $field ];
			}
		}

		if ( ! empty( $input['sku'] ) ) {
			$args['sku'] = wc_clean( $input['sku'] );
		}

		if ( ! empty( $input['global_unique_id'] ) ) {
			$args['global_unique_id'] = $input['global_unique_id'];
		}

		if ( isset( $input['type'] ) ) {
			$args['type'] = $input['type'];
			$parent_types = self::get_variation_subclass_parent_types()[ $input['type'] ] ?? array();

			if ( ! empty( $parent_types ) ) {
				$args['type']                         = ProductType::VARIATION;
				$args[ self::PARENT_TYPES_QUERY_VAR ] = $parent_types;
			}
		}

		if ( ! empty( $input['parent_id'] ) ) {
			$args['parent'] = $input['parent_id'];
			$args['type']   = $args['type'] ?? ProductType::VARIATION;
		}

		if ( ! empty( $args['global_unique_id'] ) && ! isset( $args['type'] ) ) {
			$args['type'] = array_merge( array_keys( wc_get_product_types() ), array( ProductType::VARIATION ) );
		}

		foreach ( array( 'virtual', 'downloadable' ) as $field ) {
			if ( isset( $input[ $field ] ) ) {
				$args[ $field ] = $input[ $field ];
			}
		}

		if ( ! empty( $input['search'] ) ) {
			$args['s'] = wc_clean( $input['search'] );
		}

		$extension_args = ExtensibleAbilities::get_query_args( 'product', $input );
		if ( is_wp_error( $extension_args ) ) {
			return $extension_args;
		}
		$id_query_vars = array(
			'include_ids' => 'post__in',
			'exclude_ids' => 'post__not_in',
		);
		foreach ( $id_query_vars as $key => $query_var ) {
			if ( isset( $extension_args[ $key ] ) ) {
				$extension_args[ $query_var ] = $extension_args[ $key ];
				unset( $extension_args[ $key ] );
			}
		}

		foreach ( self::TERM_FILTERS as $field => $taxonomy ) {
			if ( ! empty( $input[ $field ] ) ) {
				$extension_args['tax_query'][] = array(
					'taxonomy' => $taxonomy,
					'field'    => 'term_id',
					'terms'    => $input[ $field ],
				);
			}
		}

		$args[ AbilitiesLoader::EXTENSION_QUERY_VAR ] = $extension_args;

		add_filter( 'posts_where', array( __CLASS__, 'limit_to_parent_types' ), 10, 2 );
		try {
			$results = null === $cursor ? wc_get_products( $args ) : self::query_after_cursor( $args, $cursor );

			$products = $results->products ?? array();
			$total    = isset( $results->total ) ? (int) $results->total : count( $products );
			$pages    = isset( $results->max_num_pages ) ? (int) $results->max_num_pages : (int) ceil( $total / $per_page );
			$has_more = $page < $pages;

			// A cursor narrows the rows counted by WP_Query. Empty numbered pages can also lose their count.
			if ( null !== $cursor || ( 0 === $total && empty( $products ) && $page > 1 ) ) {
				$count_args           = $args;
				$count_args['page']   = 1;
				$count_args['return'] = 'ids';
				$count                = wc_get_products( $count_args );
				$total                = (int) ( $count->total ?? 0 );
				$pages                = isset( $count->max_num_pages ) ? (int) $count->max_num_pages : (int) ceil( $total / $per_page );
			}
		} finally {
			remove_filter( 'posts_where', array( __CLASS__, 'limit_to_parent_types' ) );
		}

		$next_cursor = null;
		if ( $has_more && $products ) {
			$last = end( $products );
			// WP_Query sorts by the stored local post_date, which can differ from a formatted product date.
			$date        = get_post_field( 'post_date', $last->get_id(), 'raw' );
			$next_cursor = base64_encode( $date . '|' . $last->get_id() ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		}

		$image_ids = array_unique( array_merge( array(), ...array_map( array( __CLASS__, 'get_product_image_ids' ), $products ) ) );
		if ( ! empty( $image_ids ) ) {
			_prime_post_caches( $image_ids );
		}

		$products = self::format_products_for_response( $products );
		if ( is_wp_error( $products ) ) {
			return $products;
		}

		$response = array(
			'products'    => $products,
			'total'       => $total,
			'total_pages' => $pages,
			'page'        => $page,
			'per_page'    => $per_page,
		);
		if ( null !== $cursor ) {
			unset( $response['page'] );
		}
		if ( null !== $next_cursor ) {
			$response['next_cursor'] = $next_cursor;
		}
		return $response;
	}

	/**
	 * Read the stored local post date and positive product ID from a continuation token.
	 *
	 * @param string $token Input cursor.
	 * @return array{string, int}|null
	 */
	private static function decode_cursor( string $token ): ?array {
		$decoded = base64_decode( $token, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $decoded || ! preg_match( '/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\|([1-9]\d*)$/D', $decoded, $parts ) ) {
			return null;
		}

		$date = date_parse_from_format( 'Y-m-d H:i:s', $parts[1] );
		$id   = (int) $parts[2];
		if ( $date['warning_count'] || $date['error_count'] || (string) $id !== $parts[2] ) {
			return null;
		}

		return array( $parts[1], $id );
	}

	/**
	 * Read products after the last (post_date, ID) pair, even if that product has been deleted.
	 *
	 * @param array              $args   Product query arguments.
	 * @param array{string, int} $cursor Date and ID from the previous page.
	 * @return array|\stdClass Result from the product data store.
	 */
	private static function query_after_cursor( array $args, array $cursor ) {
		$args['woocommerce_products_query_cursor'] = $cursor;
		$where_after_cursor                        = static function ( $where, $query ) {
			global $wpdb;
			$boundary = $query->get( 'woocommerce_products_query_cursor' );
			if ( ! $boundary ) {
				return $where;
			}

			return $where . $wpdb->prepare(
				" AND ( {$wpdb->posts}.post_date < %s OR ( {$wpdb->posts}.post_date = %s AND {$wpdb->posts}.ID < %d ) )",
				$boundary[0],
				$boundary[0],
				$boundary[1]
			);
		};

		add_filter( 'posts_where', $where_after_cursor, 10, 2 );
		try {
			return wc_get_products( $args );
		} finally {
			remove_filter( 'posts_where', $where_after_cursor );
		}
	}

	/**
	 * Limit a query to the children of the product types in its query var.
	 *
	 * The limit is a subquery, so paging counts the right rows and no parent IDs
	 * load into memory. Other queries do not have the query var, so a query that a
	 * hook runs inside this ability's query stays the same.
	 *
	 * @internal
	 *
	 * @since 11.4.0
	 *
	 * @param string    $where WHERE clause.
	 * @param \WP_Query $query Query.
	 * @return string
	 */
	public static function limit_to_parent_types( $where, $query ) {
		global $wpdb;

		$parent_types = $query->get( self::PARENT_TYPES_QUERY_VAR );

		if ( empty( $parent_types ) ) {
			return $where;
		}

		$placeholders = implode( ', ', array_fill( 0, count( $parent_types ), '%s' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		return $where . $wpdb->prepare(
			" AND {$wpdb->posts}.post_parent IN (
				SELECT tr.object_id FROM {$wpdb->term_relationships} tr
				INNER JOIN {$wpdb->term_taxonomy} tt ON tr.term_taxonomy_id = tt.term_taxonomy_id
				INNER JOIN {$wpdb->terms} t ON tt.term_id = t.term_id
				WHERE tt.taxonomy = 'product_type' AND t.slug IN ( {$placeholders} )
			)",
			$parent_types
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
	}

	/**
	 * Check product read access.
	 *
	 * @param mixed $input Ability input.
	 * @return bool
	 *
	 * @since 10.9.0
	 */
	public static function can_query_products( $input = array() ): bool {
		$product_id = self::get_product_permission_id( self::get_id_from_input( $input ) );

		return (bool) wc_rest_check_post_permissions( 'product', 'read', $product_id );
	}

	/**
	 * Get the ability output schema.
	 *
	 * @return array
	 */
	private static function get_output_schema(): array {
		$schema                        = self::get_collection_output_schema( 'products', self::get_product_output_schema() );
		$schema['properties']['total'] = array(
			'type'        => 'integer',
			'description' => __( 'Number of matching products across the entire live catalog at the time of this request, including products before the cursor. This can change between requests.', 'woocommerce' ),
		);

		$schema['properties']['products']['description']    = __( 'Matching products in this batch. A cursor request can return an empty batch even when total is positive.', 'woocommerce' );
		$schema['properties']['total_pages']['description'] = __( 'Number of numbered pages for all current matches at this per_page size. This can change between requests. Follow next_cursor until it is absent to finish a scan.', 'woocommerce' );
		$schema['properties']['page']['description']        = __( 'Requested page number. Omitted when continuing with a cursor.', 'woocommerce' );
		$schema['properties']['next_cursor']                = array(
			'type'        => 'string',
			'description' => __( 'Opaque identifier for the next batch in descending creation date and ID order. Pass it unchanged as cursor. Omitted at the end of the scan.', 'woocommerce' ),
		);

		return $schema;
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
				'id'               => array(
					'type'        => 'integer',
					'description' => __( 'Look up one product by ID. Omit id to list or scan products.', 'woocommerce' ),
					'minimum'     => 1,
				),
				'search'           => array( 'type' => 'string' ),
				'sku'              => array(
					'type'        => 'string',
					'description' => __( 'Limit results to products with SKUs that partially match this string. Use * to match products with any non-empty SKU.', 'woocommerce' ),
				),
				'global_unique_id' => array(
					'type'        => 'array',
					'description' => __( 'Exact GTINs, UPCs, EANs or ISBNs. Matches any of them. Finds variations too, unless category, tag or brand is also sent.', 'woocommerce' ),
					'maxItems'    => 100,
					'items'       => array(
						'type'      => 'string',
						'minLength' => 1,
						'pattern'   => self::get_global_unique_id_input_pattern(),
					),
				),
				'status'           => array(
					'type' => 'string',
					'enum' => self::get_product_query_status_slugs(),
				),
				'type'             => self::get_product_type_schema( array_values( array_unique( array_merge( array_keys( self::get_supported_product_type_configs() ), array_keys( self::get_variation_subclass_parent_types() ) ) ) ) ),
				'parent_id'        => array(
					'type'        => 'integer',
					'description' => __( 'Limit results to the variations of this variable product.', 'woocommerce' ),
					'minimum'     => 1,
				),
				'virtual'          => array(
					'type'        => 'boolean',
					'description' => __( 'Limit results to products that are not shipped (true) or that are shipped (false).', 'woocommerce' ),
				),
				'downloadable'     => array(
					'type'        => 'boolean',
					'description' => __( 'Limit results to products that have files to download (true) or that do not (false).', 'woocommerce' ),
				),
				'stock_status'     => array(
					'type' => 'string',
					'enum' => array_keys( wc_get_product_stock_status_options() ),
				),
				'category'         => self::get_term_filter_input_schema( __( 'Only products in any of these product category IDs, including their child categories.', 'woocommerce' ) ),
				'tag'              => self::get_term_filter_input_schema( __( 'Only products with any of these product tag IDs.', 'woocommerce' ) ),
				'brand'            => self::get_term_filter_input_schema( __( 'Only products of any of these brand IDs, including their child brands.', 'woocommerce' ) ),
				'cursor'           => array(
					'type'        => 'string',
					'maxLength'   => 64,
					'description' => __( 'Pass next_cursor from the previous response exactly as received. Treat it as an opaque identifier. Do not decode, modify, or construct it. Repeat the same filters and omit page and id. The scan resumes even if the last returned product was deleted. New matches in the part already scanned are skipped. New matches in the part still to scan can appear.', 'woocommerce' ),
				),
				'page'             => array(
					'type'        => 'integer',
					'description' => __( 'Request a numbered page. Adding or removing products can shift items between numbered pages. For a full scan, start on page 1 and omit page when continuing with a cursor.', 'woocommerce' ),
					'default'     => 1,
					'minimum'     => 1,
				),
				'per_page'         => array(
					'type'        => 'integer',
					'description' => __( 'Maximum number of products to return in this batch. You can change the batch size when continuing with a cursor.', 'woocommerce' ),
					'default'     => 10,
					'minimum'     => 1,
					'maximum'     => 100,
				),
			),
			'additionalProperties' => false,
			'default'              => array(),
		);
		return ExtensibleAbilities::add_query_filters_schema( $schema, 'product' );
	}

	/**
	 * Schema of a filter that takes term IDs.
	 *
	 * @param string $description Filter description.
	 * @return array
	 */
	private static function get_term_filter_input_schema( string $description ): array {
		return array(
			'type'        => 'array',
			'description' => $description,
			'items'       => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
		);
	}
}
