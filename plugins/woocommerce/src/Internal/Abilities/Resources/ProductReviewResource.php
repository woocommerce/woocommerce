<?php
/**
 * ProductReviewResource class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Resources;

use Automattic\WooCommerce\Abilities\Resources\AbstractResource;

defined( 'ABSPATH' ) || exit;

/**
 * Product reviews are WP_Comment objects, which keep no cache that a rollback leaves stale.
 *
 * @since 11.5.0
 */
final class ProductReviewResource extends AbstractResource {

	/**
	 * Core's `product_review` resource.
	 *
	 * @return string
	 */
	public function get_name(): string {
		return 'product_review';
	}

	/**
	 * Zero while the review is not saved yet.
	 *
	 * @param \WP_Comment $subject A review.
	 * @return int
	 */
	public function get_object_id( $subject ): int {
		return (int) $subject->comment_ID;
	}

	/**
	 * The comment type, such as `review`.
	 *
	 * @param \WP_Comment $subject A review.
	 * @return string
	 */
	public function get_object_type( $subject ): string {
		return (string) $subject->comment_type;
	}
}
