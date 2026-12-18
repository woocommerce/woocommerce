<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\VariationGallery;

use Automattic\WooCommerce\Utilities\ArrayUtil;

defined( 'ABSPATH' ) || exit;

/**
 * Choose the image order for a selected variation.
 *
 * @internal
 */
final class GalleryImageResolver {

	/**
	 * Missing attachment IDs for the current site's post cache version.
	 *
	 * @var array<int, bool>
	 */
	private static $missing_attachment_ids = array();

	/**
	 * Site and post-cache version associated with the missing IDs.
	 *
	 * @var string
	 */
	private static $post_cache_version = '';

	/**
	 * Get a valid variation main image, excluding the automatic parent fallback.
	 *
	 * @since 11.5.0
	 *
	 * @param \WC_Product_Variation $variation The selected variation.
	 * @return int Featured image ID, or zero when no variation image is available.
	 */
	public static function get_variation_featured_image_id( \WC_Product_Variation $variation ): int {
		$image_id = $variation->get_image_id();
		$image_id = is_numeric( $image_id ) ? (int) $image_id : 0;
		if ( ! $variation->get_image_id( 'edit' ) ) {
			$parent_data     = $variation->get_parent_data();
			$parent_image_id = (int) ( $parent_data['image_id'] ?? 0 );
			if ( $image_id === $parent_image_id ) {
				return 0;
			}
		}

		return self::has_image_preview( $image_id ) ? $image_id : 0;
	}

	/**
	 * Find the first gallery attachment with an image or generated preview.
	 *
	 * @since 11.5.0
	 *
	 * @param array $gallery_ids Gallery values, possibly supplied by a filter.
	 * @return int Image ID, or zero when no usable photo is available.
	 */
	public static function get_first_gallery_image_id( array $gallery_ids ): int {
		foreach ( $gallery_ids as $image_id ) {
			if ( ! is_int( $image_id ) && ! ( is_string( $image_id ) && ctype_digit( $image_id ) ) ) {
				continue;
			}
			$image_id = (int) $image_id;
			if ( self::has_image_preview( $image_id ) ) {
				return $image_id;
			}
		}
		return 0;
	}

	/**
	 * Load attachment caches together and remember every missing post in the batch.
	 *
	 * @since 11.5.0
	 *
	 * @param int[] $image_ids Attachment IDs.
	 * @return void
	 */
	public static function prime_attachment_caches( array $image_ids ): void {
		$missing_ids = self::get_missing_attachment_ids();
		$image_ids   = array_filter( ArrayUtil::unique_truthy_values( $image_ids ), static fn( $id ) => $id > 0 && ! isset( $missing_ids[ $id ] ) );
		if ( ! empty( $image_ids ) ) {
			// Prime caches to reduce future queries.
			_prime_post_caches( $image_ids );
		}
		foreach ( $image_ids as $image_id ) {
			// Cache additions can be suspended, so confirm absence before remembering a missing post.
			if ( false === wp_cache_get( $image_id, 'posts' ) && ! get_post( $image_id ) ) {
				self::$missing_attachment_ids[ $image_id ] = true;
			}
		}
	}

	/**
	 * Check whether an attachment is an image or has a generated image preview.
	 *
	 * @since 11.5.0
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool Whether the attachment can be displayed in the image gallery.
	 */
	public static function has_image_preview( int $attachment_id ): bool {
		if ( $attachment_id <= 0 ) {
			return false;
		}
		$missing_ids = self::get_missing_attachment_ids();
		if ( isset( $missing_ids[ $attachment_id ] ) ) {
			return false;
		}
		if ( ! get_post( $attachment_id ) ) {
			self::$missing_attachment_ids[ $attachment_id ] = true;
			return false;
		}
		return wp_attachment_is_image( $attachment_id ) || (bool) wp_get_attachment_image_src( $attachment_id, 'full' );
	}

	/**
	 * Reuse missing-post results until post data changes, including on another site.
	 *
	 * @return array<int, bool> Missing attachment IDs.
	 */
	private static function get_missing_attachment_ids(): array {
		$version = get_current_blog_id() . ':' . wp_cache_get_last_changed( 'posts' );
		if ( self::$post_cache_version !== $version ) {
			self::$post_cache_version     = $version;
			self::$missing_attachment_ids = array();
		}
		return self::$missing_attachment_ids;
	}

	/**
	 * Treat the first gallery-only photo as featured, as the editor does on save.
	 *
	 * With $skip_parent_fallback, gallery_ids is empty when the variation has no gallery of its own and its featured image is not in the parent gallery. featured_id is still returned.
	 *
	 * @since 11.5.0
	 *
	 * @param \WC_Product_Variation $variation            Selected variation.
	 * @param bool                  $skip_parent_fallback Whether to leave gallery_ids empty when the variation has no gallery of its own and its featured image is not in the parent gallery.
	 * @return array{featured_id: int, gallery_ids: int[]} Featured image and ordered gallery image IDs. The gallery list starts with the featured image, is empty when the parent fallback is skipped, and contains zero for the placeholder.
	 */
	public static function resolve( \WC_Product_Variation $variation, bool $skip_parent_fallback = false ): array {
		$featured_id = self::get_variation_featured_image_id( $variation );
		$gallery_ids = self::get_valid_image_ids( $variation->get_gallery_image_ids() );

		$parent_featured_id       = 0;
		$parent_gallery_image_ids = array();
		$parent                   = wc_get_product( $variation->get_parent_id() );
		if ( $parent instanceof \WC_Product ) {
			$parent_image_id = (int) $parent->get_image_id();
			if ( self::has_image_preview( $parent_image_id ) ) {
				$parent_featured_id = $parent_image_id;
			}
			$parent_gallery_image_ids = self::get_valid_image_ids( $parent->get_gallery_image_ids() );
		}

		// Sliding to an existing parent thumbnail would leave the parent's main photo in the gallery.
		$featured_is_in_parent_gallery = $featured_id && in_array( $featured_id, $parent_gallery_image_ids, true );
		$skip_gallery                  = $skip_parent_fallback && empty( $gallery_ids ) && ! $featured_is_in_parent_gallery;

		$parent_gallery_ids = array_values( array_diff( $parent_gallery_image_ids, array( $parent_featured_id ) ) );
		$gallery_ids        = ArrayUtil::unique_truthy_values( $gallery_ids );

		if ( ! $featured_id && ! empty( $gallery_ids ) ) {
			$featured_id = array_shift( $gallery_ids );
		}

		if ( ! $featured_id ) {
			$image_ids = ArrayUtil::unique_truthy_values( array_merge( array( $parent_featured_id ), $parent_gallery_ids ) );
			$image_ids = $image_ids ? $image_ids : array( 0 );
		} else {
			// A main photo repeated in the gallery does not count as an extra photo.
			$gallery_ids = array_values( array_diff( $gallery_ids, array( $featured_id ) ) );
			$extra_ids   = $gallery_ids ? $gallery_ids : $parent_gallery_ids;
			$image_ids   = ArrayUtil::unique_truthy_values( array_merge( array( $featured_id ), $extra_ids ) );
		}

		return array(
			'featured_id' => $image_ids[0],
			'gallery_ids' => $skip_gallery ? array() : $image_ids,
		);
	}

	/**
	 * Keep attachment IDs that have an image or generated preview.
	 *
	 * @param array $image_ids Image IDs, possibly supplied by a filter.
	 * @return int[] Valid image IDs in stored order.
	 */
	private static function get_valid_image_ids( array $image_ids ): array {
		$image_ids = array_map( 'intval', $image_ids );
		if ( $image_ids ) {
			self::prime_attachment_caches( $image_ids );
		}
		return array_values( array_filter( $image_ids, array( self::class, 'has_image_preview' ) ) );
	}
}
