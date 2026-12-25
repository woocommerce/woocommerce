<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\StoreApi\Schemas\V1\Ucp;

use Automattic\WooCommerce\StoreApi\Schemas\V1\ProductSchema;

/**
 * Product schema whose item responses carry raw strings, for the UCP catalog routes.
 *
 * Agents compare titles and SKUs literally, so the storefront HTML formatter
 * (texturized quotes, `10x20` to `10&#215;20`) would corrupt what they match on.
 *
 * @since 11.3.0
 */
class UcpProductSchema extends ProductSchema {
	/**
	 * The schema item name.
	 *
	 * @var string
	 */
	protected $title = 'ucp-product';

	/**
	 * The schema item identifier.
	 *
	 * @var string
	 */
	const IDENTIFIER = 'ucp-product';

	/**
	 * Return content unformatted; the UCP mapper derives plain text itself.
	 *
	 * @param string|array $response Data to format.
	 * @return string|array
	 */
	protected function prepare_html_response( $response ) {
		return $response;
	}

	/**
	 * Keep a term's own slug when it is `0`, which the parent replaces with the term name.
	 *
	 * The slug is the value a variation and a cart line hold, so it names the catalog's variants.
	 *
	 * @param string $name Attribute term name.
	 * @param int    $id Attribute term ID.
	 * @param string $slug Attribute term slug.
	 * @return object
	 */
	protected function prepare_product_attribute_value( $name, $id = 0, $slug = '' ) {
		return (object) array(
			'id'   => (int) $id,
			'name' => $name,
			'slug' => '' !== (string) $slug ? $slug : $name,
		);
	}

	/**
	 * Skip term lookups for variations: catalog terms belong to the parent product.
	 *
	 * @param \WC_Product $product Product object.
	 * @param string      $taxonomy Taxonomy name.
	 * @return array Array of terms (id, name, slug).
	 */
	protected function get_term_list( \WC_Product $product, $taxonomy = '' ) {
		if ( $product instanceof \WC_Product_Variation ) {
			return array();
		}

		return parent::get_term_list( $product, $taxonomy );
	}
}
