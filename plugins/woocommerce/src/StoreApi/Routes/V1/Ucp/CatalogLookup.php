<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\StoreApi\Routes\V1\Ucp;

use Automattic\WooCommerce\StoreApi\Utilities\Ucp\Utils;

/**
 * UCP `POST /catalog/lookup` route.
 */
class CatalogLookup extends AbstractCatalogRoute {
	/**
	 * The route identifier.
	 *
	 * @var string
	 */
	const IDENTIFIER = 'ucp-catalog-lookup';

	/**
	 * Maximum number of `ids` honoured per lookup request.
	 *
	 * Each id costs a product load plus a full transform on an unauthenticated
	 * endpoint. Unlike category filters, an over-long list is rejected rather than
	 * truncated: silently dropping requested ids would report existing products as
	 * missing.
	 */
	const MAX_LOOKUP_IDS = 50;

	/**
	 * Get the path of this REST route.
	 *
	 * @return string
	 */
	public function get_path() {
		return self::get_path_regex();
	}

	/**
	 * Get the path of this rest route.
	 *
	 * @return string
	 */
	public static function get_path_regex() {
		return '/catalog/lookup';
	}

	/**
	 * The UCP capability this route serves.
	 *
	 * @return string
	 */
	protected function get_capability(): string {
		return Utils::CAPABILITY_CATALOG_LOOKUP;
	}

	/**
	 * Request body arguments accepted by this route.
	 *
	 * `ids` is deliberately not marked required: a missing list answers with the
	 * UCP `VALIDATION_ERROR` envelope rather than `rest_missing_callback_param`.
	 *
	 * @return array
	 */
	protected function get_request_args(): array {
		return array_merge(
			parent::get_request_args(),
			array(
				'ids'     => array(
					'description' => __( 'Product or variant identifiers to look up.', 'woocommerce' ),
					'type'        => 'array',
					'items'       => array( 'type' => array( 'string', 'integer' ) ),
				),
				'filters' => array(
					'description' => __( 'Filter criteria to narrow the returned products and variants.', 'woocommerce' ),
					'type'        => 'object',
				),
			)
		);
	}

	/**
	 * Handle the request.
	 *
	 * @param \WP_REST_Request $request Request object.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return \WP_REST_Response
	 */
	protected function get_route_post_response( \WP_REST_Request $request ) {
		$raw_ids = Utils::json_param( $request, 'ids' );

		if ( ! is_array( $raw_ids ) || empty( $raw_ids ) ) {
			return $this->ucp_error( 'VALIDATION_ERROR', __( 'ids is required.', 'woocommerce' ), 'recoverable', 400 );
		}

		// Deduplicate before counting: repeating one id is not a reason to reject,
		// and each distinct id is what actually costs a product load.
		$ids = array_values( array_unique( array_map( 'strval', $raw_ids ) ) );

		if ( count( $ids ) > self::MAX_LOOKUP_IDS ) {
			// `request_too_large` is the code UCP conformance names for a request
			// over a batch size limit, which is exactly what an over-long id list is.
			return $this->ucp_error(
				'request_too_large',
				sprintf(
					/* translators: %d: maximum number of ids accepted per lookup request. */
					__( 'ids accepts at most %d entries per request.', 'woocommerce' ),
					self::MAX_LOOKUP_IDS
				),
				'recoverable',
				400
			);
		}

		$filters = (array) ( Utils::json_param( $request, 'filters' ) ?? array() );
		$invalid = $this->validate_price_filter( $filters );
		if ( null !== $invalid ) {
			return $invalid;
		}

		$messages = array();

		$currency_warning = $this->currency_warning( $this->get_context( $request ), $this->store_currency() );
		if ( null !== $currency_warning ) {
			$messages[] = $currency_warning;
		}

		// Several identifiers can resolve to the same product (a product id and one
		// of its variation ids, say), so group them and emit one entry per product
		// carrying every identifier that resolved to it.
		$groups = array();
		$known  = array();

		foreach ( $ids as $id ) {
			$resolved = $this->resolve_product( $id );

			if ( null === $resolved ) {
				continue;
			}

			$known[ $id ] = true;
			$product_id   = (int) $resolved['product']->get_id();

			if ( ! isset( $groups[ $product_id ] ) ) {
				$groups[ $product_id ] = array(
					'product' => $resolved['product'],
					'inputs'  => array(),
				);
			}

			$groups[ $product_id ]['inputs'][] = array(
				'id'         => $id,
				'variant_id' => $resolved['variant_id'],
			);
		}

		// One response spans several mapping calls here, so the per-response state
		// is started explicitly rather than by the mapper.
		$price_bounds = $this->price_bounds( $filters );
		$this->mapper()->begin_response( $price_bounds );

		$products = array();
		$found    = array();
		foreach ( $groups as $group ) {
			$product = $this->mapper()->map_lookup_product( $group['product'], $group['inputs'] );

			foreach ( $product['variants'] as $variant ) {
				$found += array_flip( array_column( $variant['inputs'], 'id' ) );
			}

			// `variants` cannot be empty: a product none of its identifiers reached, or the filters leave nothing of, is left out.
			if ( ! empty( $product['variants'] ) ) {
				$products[] = $product;
			}
		}

		// Every identifier has an outcome: a variant carrying it, or a miss. A known product
		// the price filter leaves nothing of says so, as product detail does.
		foreach ( array_diff( $ids, array_keys( $found ) ) as $id ) {
			$filtered = ! empty( $price_bounds ) && isset( $known[ $id ] );

			$messages[] = array(
				'type'         => 'info',
				'code'         => 'not_found',
				'content'      => sprintf(
					$filtered
						/* translators: %s: product identifier. */
						? __( 'No variant of product "%s" matches the filters.', 'woocommerce' )
						/* translators: %s: product identifier. */
						: __( 'Product "%s" not found.', 'woocommerce' ),
					$id
				),
				'path'         => $filtered ? '$.filters' : '$.ids',
				'content_type' => 'plain',
			);
		}

		$messages = array_merge(
			$messages,
			$this->truncation_messages( $this->mapper()->take_truncations(), $products, '$.products' )
		);

		$response = array(
			'ucp'      => $this->ucp_metadata( 'success' ),
			'products' => $products,
		);

		if ( ! empty( $messages ) ) {
			$response['messages'] = $messages;
		}

		return new \WP_REST_Response( $response, 200 );
	}
}
