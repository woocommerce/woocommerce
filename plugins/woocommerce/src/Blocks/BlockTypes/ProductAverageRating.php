<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Blocks\BlockTypes;

/**
 * ProductAverageRating class.
 */
class ProductAverageRating extends AbstractBlock {
	use EnableBlockJsonAssetsTrait;

	/**
	 * Block name.
	 *
	 * @var string
	 */
	protected $block_name = 'product-average-rating';

	/**
	 * API version name.
	 *
	 * @var string
	 */
	protected $api_version = '3';

	/**
	 * Overwrite parent method to prevent script registration.
	 *
	 * It is necessary to register and enqueues assets during the render
	 * phase because we want to load assets only if the block has the content.
	 */
	protected function register_block_type_assets() {
		return null;
	}

	/**
	 * Include and render the block.
	 *
	 * @param array    $attributes Block attributes. Default empty array.
	 * @param string   $content    Block content. Default empty string.
	 * @param WP_Block $block      Block instance.
	 * @return string Rendered block type output.
	 */
	protected function render( $attributes, $content, $block ) {
		$post_id = $block->context['postId'];
		$product = wc_get_product( $post_id );

		if ( ! $product || ! $product->get_review_count() ) {
			return '';
		}

		$classes = 'wc-block-components-product-average-rating-counter';
		// Content saved before the block used core's text align still has its own attribute until it's edited.
		if ( ! empty( $attributes['textAlign'] ) ) {
			$classes .= ' has-text-align-' . $attributes['textAlign'];
		}
		if ( ! empty( $attributes['fontSize'] ) ) {
			// Preserve the legacy class for backward compatibility.
			$classes .= ' has-font-size';
		}

		$wrapper_attributes = get_block_wrapper_attributes( array( 'class' => $classes ) );

		return sprintf(
			'<div %1$s>%2$s</div>',
			$wrapper_attributes,
			$product->get_average_rating()
		);
	}
}
