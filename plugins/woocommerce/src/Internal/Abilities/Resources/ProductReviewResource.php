<?php
/**
 * ProductReviewResource class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Resources;

use Automattic\WooCommerce\Enums\ExtensibleAbilitiesResource;

defined( 'ABSPATH' ) || exit;

/**
 * The `product_review` resource: product reviews and their replies, as WP_Comment objects. A `meta_query` reads
 * comment meta.
 *
 * @internal
 *
 * @since 11.5.0
 */
final class ProductReviewResource extends AbstractResource {

	/**
	 * Slug of the resource.
	 *
	 * @return ExtensibleAbilitiesResource::*
	 */
	protected static function get_name(): string {
		return ExtensibleAbilitiesResource::PRODUCT_REVIEW;
	}

	/**
	 * The ID of the comment.
	 *
	 * @param \WP_Comment $subject The comment.
	 * @return int
	 */
	public static function get_object_id( $subject ): int {
		return (int) $subject->comment_ID;
	}

	/**
	 * The comment type, such as `review`.
	 *
	 * @param \WP_Comment $subject The comment.
	 * @return string
	 */
	public static function get_object_type( $subject ): string {
		return $subject->comment_type;
	}

	/**
	 * Drop the caches of the comment and of its product. A status change recounts the product's rating and saves
	 * the product.
	 *
	 * @param \WP_Comment $subject The comment.
	 * @param int         $id      The comment ID.
	 * @return void
	 */
	public static function clean_cache( $subject, int $id ): void {
		$product_id = (int) $subject->comment_post_ID;
		clean_comment_cache( $id );
		wp_cache_delete( $id, 'comment_meta' );
		wp_cache_delete( 'comments-' . $product_id, 'counts' );
		\WC_Comments::delete_products_reviews_pending_moderation_counter();
		$product = wc_get_product( $product_id );
		if ( $product instanceof \WC_Product ) {
			ProductResource::clean_cache( $product, $product_id );
		} else {
			clean_post_cache( $product_id );
		}
	}

	/**
	 * The query clauses the list ability runs.
	 *
	 * @return string[]
	 */
	protected static function get_query_clauses(): array {
		return array( 'meta_query', 'include_ids', 'exclude_ids' );
	}
}
