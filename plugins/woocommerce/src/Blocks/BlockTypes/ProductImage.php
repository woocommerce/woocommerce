<?php
namespace Automattic\WooCommerce\Blocks\BlockTypes;

use Automattic\WooCommerce\Blocks\Utils\ProductGalleryUtils;
use Automattic\WooCommerce\Blocks\Utils\StyleAttributesUtils;

/**
 * ProductImage class.
 */
class ProductImage extends AbstractBlock {
	use EnableBlockJsonAssetsTrait;

	/**
	 * Block name.
	 *
	 * @var string
	 */
	protected $block_name = 'product-image';

	/**
	 * API version name.
	 *
	 * @var string
	 */
	protected $api_version = '3';

	/**
	 * It is necessary to register and enqueues assets during the render phase because we want to load assets only if the block has the content.
	 */
	protected function register_block_type_assets() {
		return null;
	}

	/**
	 * Register the context.
	 */
	protected function get_block_type_uses_context() {
		return [ 'query', 'queryId', 'postId', 'displayLayout' ];
	}

	/**
	 * Get the block's attributes.
	 *
	 * @param array $attributes Block attributes. Default empty array.
	 * @return array  Block attributes merged with defaults.
	 */
	private function parse_attributes( $attributes ) {
		// These should match what's set in JS `registerBlockType`.
		$defaults = array(
			'showProductLink' => true,
			'imageSizing'     => 'single',
			'productId'       => 'number',
			'scale'           => 'cover',
		);

		return wp_parse_args( $attributes, $defaults );
	}

	/**
	 * Render on Sale Badge.
	 *
	 * @param \WC_Product $product Product object.
	 * @param array       $attributes Attributes.
	 * @return string
	 */
	private function render_on_sale_badge( $product, $attributes ) {
		if (
			! $product->is_on_sale()
			|| ! isset( $attributes['showSaleBadge'] )
			|| ( isset( $attributes['showSaleBadge'] ) && false === $attributes['showSaleBadge'] )
		) {
			return '';
		}

		$align = $attributes['saleBadgeAlign'] ?? 'right';

		$block = new \WP_Block(
			array(
				'blockName' => 'woocommerce/product-sale-badge',
				'attrs'     => array(
					'align' => $align,
				),
			),
			array(
				'postId' => $product->get_id(),
			)
		);

		return $block->render();
	}

	/**
	 * Render anchor.
	 *
	 * @param \WC_Product $product       Product object.
	 * @param string      $on_sale_badge Return value from $render_image.
	 * @param string      $product_image Return value from $render_on_sale_badge.
	 * @param array       $attributes    Attributes.
	 * @param string      $inner_blocks_content Rendered HTML of inner blocks.
	 * @return string
	 */
	private function render_anchor( $product, $on_sale_badge, $product_image, $attributes, $inner_blocks_content ) {
		$product_permalink = $product->get_permalink();

		$is_link = isset( $attributes['showProductLink'] ) ? $attributes['showProductLink'] : true;

		$padding_styles = wp_style_engine_get_styles(
			array(
				'spacing' => array(
					'padding' => $attributes['style']['spacing']['padding'] ?? null,
				),
			)
		);

		$inner_blocks_container = sprintf(
			'<div class="wc-block-components-product-image__inner-container" style="%1$s">%2$s</div>',
			esc_attr( isset( $padding_styles['css'] ) ? $padding_styles['css'] : '' ),
			$inner_blocks_content
		);

		if ( ! $is_link ) {
			return $on_sale_badge . $product_image . $inner_blocks_container;
		}

		return sprintf(
			'<a href="%1$s" data-wp-on--click="woocommerce/product-collection::actions.viewProduct">%2$s%3$s%4$s</a>',
			esc_url( $product_permalink ),
			$on_sale_badge,
			$product_image,
			$inner_blocks_container
		);
	}

	/**
	 * Get the store thumbnail aspect ratio from WooCommerce Customizer settings.
	 *
	 * @return string|null CSS aspect ratio value (e.g. "1/1", "4/3"), or null when uncropped.
	 */
	private function get_store_thumbnail_aspect_ratio() {
		$cropping = get_option( 'woocommerce_thumbnail_cropping', '1:1' );

		if ( 'uncropped' === $cropping ) {
			return null;
		}

		if ( 'custom' === $cropping ) {
			$width  = max( 1, (float) get_option( 'woocommerce_thumbnail_cropping_custom_width', '4' ) );
			$height = max( 1, (float) get_option( 'woocommerce_thumbnail_cropping_custom_height', '3' ) );

			return $width . '/' . $height;
		}

		return str_replace( ':', '/', $cropping );
	}

	/**
	 * Resolve the aspect ratio for a product image.
	 *
	 * Block-level overrides take priority over store thumbnail cropping settings.
	 *
	 * @param array $attributes Parsed block attributes.
	 * @return string|null CSS aspect ratio value, or null when no ratio should be applied.
	 */
	private function resolve_aspect_ratio( $attributes ) {
		if ( ! empty( $attributes['style']['dimensions']['aspectRatio'] ) ) {
			return $attributes['style']['dimensions']['aspectRatio'];
		}

		if ( ! empty( $attributes['aspectRatio'] ) ) {
			return $attributes['aspectRatio'];
		}

		// For backwards compatibility, we interpret "thumbnail" as following
		// the store thumbnail cropping settings.
		// "cropped" was used as a synonym for "thumbnail" in the past, but it's now deprecated.
		if ( 'thumbnail' === $attributes['imageSizing'] || 'cropped' === $attributes['imageSizing'] ) {
			return $this->get_store_thumbnail_aspect_ratio();
		}

		return null;
	}

	/**
	 * Render Image.
	 *
	 * @param \WC_Product $product Product object.
	 * @param array       $attributes Parsed attributes.
	 * @param int|null    $image_id Optional image ID from context.
	 * @param array       $context Block context.
	 * @return string
	 */
	private function render_image( $product, $attributes, $image_id = null, $context = array() ) {
		$image_size      = 'large';
		$image_style     = '';
		$default_loading = $this->get_default_loading_attr( $context );

		if ( ! empty( $attributes['height'] ) ) {
			$image_style .= sprintf( 'height:%s;', $attributes['height'] );
		}
		if ( ! empty( $attributes['width'] ) ) {
			$image_style .= sprintf( 'width:%s;', $attributes['width'] );
		}
		if ( ! empty( $attributes['scale'] ) ) {
			$image_style .= sprintf( 'object-fit:%s;', $attributes['scale'] );
		}

		$aspect_ratio = $this->resolve_aspect_ratio( $attributes );
		// Don't write "auto" (Original) inline: it would hide the ratio the browser reads from the image's
		// width and height. WordPress lays out lazy images before they load, and without that ratio
		// it falls back to a 1500px tall placeholder box.
		if ( $aspect_ratio && 'auto' !== $aspect_ratio ) {
			$image_style .= sprintf( 'aspect-ratio:%s;', $aspect_ratio );
		}

		if ( ! empty( $attributes['style']['dimensions']['minHeight'] ) ) {
			$image_style .= sprintf( 'min-height:%s;', $attributes['style']['dimensions']['minHeight'] );
		}

		$featured_image_id          = (int) $product->get_image_id();
		$provided_image_id_is_valid = false;

		if ( $image_id ) {
			$gallery_image_ids          = ProductGalleryUtils::get_all_image_ids( $product );
			$available_image_ids        = array_merge( [ $featured_image_id ], $gallery_image_ids );
			$provided_image_id_is_valid = in_array( $image_id, $available_image_ids, true );
		}

		$target_image_id = $provided_image_id_is_valid ? $image_id : $featured_image_id;

		if ( ! $target_image_id ) {
			return wc_placeholder_img(
				$image_size,
				array(
					'style'         => $image_style,
					'data-image-id' => 0,
				)
			);
		}

		$alt_text = get_post_meta( $target_image_id, '_wp_attachment_image_alt', true );

		/**
		 * Filters the loading attribute for product images.
		 *
		 * Allowed values are 'lazy', 'eager', and 'auto'. Any other value will result in default browser behavior.
		 *
		 * @since 10.6.0
		 * @since 11.5.0 Defaults to 'eager' for the first row of images in a Product Collection that shows the main query.
		 *
		 * @param string $loading_attr The loading attribute. Default 'lazy'.
		 * @param int    $image_id     Target image ID.
		 */
		$loading_attr = apply_filters(
			'woocommerce_product_image_loading_attr',
			$default_loading,
			$target_image_id,
		);

		$loading_attr    = is_string( $loading_attr ) ? strtolower( trim( $loading_attr ) ) : '';
		$allowed_loading = array( 'lazy', 'eager', 'auto' );

		if ( ! in_array( $loading_attr, $allowed_loading, true ) ) {
			$loading_attr = '';
		}

		$attr = array(
			'alt'           => empty( $alt_text ) ? $product->get_title() : $alt_text,
			'data-testid'   => 'product-image',
			'data-image-id' => $target_image_id,
			'style'         => $image_style,
		);

		if ( ! empty( $loading_attr ) ) {
			$attr['loading'] = $loading_attr;
		}

		// Lazy images get `sizes="auto"` from core. Eager ones need a size that fits the grid, or the browser downloads the largest file.
		if ( 'eager' === $loading_attr ) {
			$grid_sizes = $this->get_grid_image_sizes( $context['displayLayout'] ?? array() );
			if ( '' !== $grid_sizes ) {
				$attr['sizes'] = $grid_sizes;
			}
		}

		$srcset_aspect_ratio = $aspect_ratio;
		if ( is_numeric( $srcset_aspect_ratio ) ) {
			$srcset_aspect_ratio = (string) $srcset_aspect_ratio . '/1';
		}

		$adjust_srcset = function ( $sources, $size_array, $image_src, $image_meta ) use ( $srcset_aspect_ratio ) {
			if (
				! is_string( $srcset_aspect_ratio ) ||
				! is_array( $sources ) ||
				! is_array( $image_meta ) ||
				! isset( $image_meta['width'], $image_meta['height'] ) ||
				! is_numeric( $image_meta['width'] ) ||
				! is_numeric( $image_meta['height'] ) ||
				$image_meta['width'] <= 0 ||
				$image_meta['height'] <= 0
			) {
				return $sources;
			}

			$aspect_ratio_parts = explode( '/', $srcset_aspect_ratio );

			if (
				count( $aspect_ratio_parts ) !== 2 ||
				! is_numeric( $aspect_ratio_parts[0] ) ||
				! is_numeric( $aspect_ratio_parts[1] ) ||
				$aspect_ratio_parts[0] <= 0 ||
				$aspect_ratio_parts[1] <= 0
			) {
				return $sources;
			}

			$block_aspect_ratio = $aspect_ratio_parts[0] / $aspect_ratio_parts[1];
			$image_aspect_ratio = $image_meta['width'] / $image_meta['height'];

			if ( $image_aspect_ratio > $block_aspect_ratio ) {
				$stretch_factor = $image_aspect_ratio / $block_aspect_ratio;

				foreach ( $sources as $key => $source ) {
					if ( ! is_array( $source ) || ! isset( $source['value'] ) || ! is_numeric( $source['value'] ) ) {
						continue;
					}
					$sources[ $key ]['value'] = max( 1, (int) round( $source['value'] / $stretch_factor ) );
				}
			}

			return $sources;
		};

		$maybe_adjust_srcset =
			'cover' === $attributes['scale'] &&
			is_string( $srcset_aspect_ratio ) &&
			false !== strpos( $srcset_aspect_ratio, '/' );

		if ( $maybe_adjust_srcset ) {
			add_filter( 'wp_calculate_image_srcset', $adjust_srcset, 10, 4 );
		}

		try {
			$image_html = $provided_image_id_is_valid ? wp_get_attachment_image( $image_id, $image_size, false, $attr ) : $product->get_image( $image_size, $attr );
		} finally {
			if ( $maybe_adjust_srcset ) {
				remove_filter( 'wp_calculate_image_srcset', $adjust_srcset, 10 );
			}
		}

		return $image_html;
	}

	/**
	 * Get the default loading attribute for a product image.
	 *
	 * Images in a Product Collection that shows the main query (shop, category pages) are counted with core's
	 * content media counter, so the first row loads eagerly. Core then adds `fetchpriority="high"` to the first
	 * eligible one. The collection loops over a copy of the main query, so core's own `in_the_loop()` check
	 * never matches it.
	 *
	 * @param array $context Block context.
	 * @return string 'eager' or 'lazy'.
	 */
	private function get_default_loading_attr( $context ) {
		if ( empty( $context['query']['inherit'] ) || is_admin() || wp_is_serving_rest_request() ) {
			return 'lazy';
		}

		$is_within_threshold = wp_increase_content_media_count( 0 ) < $this->get_eager_image_count( $context['displayLayout'] ?? array() );
		wp_increase_content_media_count();

		return $is_within_threshold ? 'eager' : 'lazy';
	}

	/**
	 * Get how many images of a main query Product Collection load eagerly.
	 *
	 * A grid loads its first row. Other layouts, such as lists and carousels, use core's threshold.
	 *
	 * @param mixed $display_layout The `displayLayout` block context.
	 * @return int Number of images to load eagerly.
	 */
	private function get_eager_image_count( $display_layout ) {
		$columns = $this->get_grid_columns( $display_layout );

		return $columns > 0 ? $columns : wp_omit_loading_attr_threshold();
	}

	/**
	 * Get a `sizes` value matching the Product Template grid.
	 *
	 * The grid shows one column below 600px and the chosen number of columns above it.
	 * `calc( 100vw / columns )` is an upper bound, so the chosen file is never too small.
	 *
	 * @param mixed $display_layout The `displayLayout` block context.
	 * @return string The sizes value, or an empty string when the layout is not a multi-column grid.
	 */
	private function get_grid_image_sizes( $display_layout ) {
		$columns = $this->get_grid_columns( $display_layout );
		if ( $columns < 2 ) {
			return '';
		}

		return sprintf( '(max-width: 599px) 100vw, calc(100vw / %d)', $columns );
	}

	/**
	 * Get the number of columns of a Product Template grid.
	 *
	 * @param mixed $display_layout The `displayLayout` block context.
	 * @return int Number of columns from 1 to 6, or 0 when the layout is not a grid.
	 */
	private function get_grid_columns( $display_layout ) {
		if ( ! is_array( $display_layout ) || 'flex' !== ( $display_layout['type'] ?? '' ) ) {
			return 0;
		}

		$columns = absint( $display_layout['columns'] ?? 0 );

		return $columns <= 6 ? $columns : 0;
	}

	/**
	 * Extra data passed through from server to client for block.
	 *
	 * @param array $attributes  Any attributes that currently are available from the block.
	 *                           Note, this will be empty in the editor context when the block is
	 *                           not in the post content on editor load.
	 */
	protected function enqueue_data( array $attributes = [] ) {
		$this->asset_data_registry->add( 'placeholderImgSrcFullSize', wc_placeholder_img_src( 'woocommerce_single' ) );
		$this->asset_data_registry->add( 'thumbnailAspectRatio', $this->get_store_thumbnail_aspect_ratio() );
	}

	/**
	 * Include and render the block
	 *
	 * @param array    $attributes Block attributes. Default empty array.
	 * @param string   $content    Block content. Default empty string.
	 * @param WP_Block $block      Block instance.
	 * @return string Rendered block type output.
	 */
	protected function render( $attributes, $content, $block ) {
		$parsed_attributes     = $this->parse_attributes( $attributes );
		$classes_and_styles    = StyleAttributesUtils::get_classes_and_styles_by_attributes( $attributes, array(), array( 'extra_classes', 'padding' ) );
		$context               = $block->context;
		$post_id               = isset( $context['postId'] ) ? $context['postId'] : '';
		$image_id              = isset( $context['imageId'] ) ? (int) $context['imageId'] : null;
		$product               = wc_get_product( $post_id );
		$resolved_aspect_ratio = $this->resolve_aspect_ratio( $parsed_attributes );
		$aspect_ratio_class    = 'wc-block-components-product-image--aspect-ratio-' . ( $resolved_aspect_ratio ? str_replace( '/', '-', $resolved_aspect_ratio ) : 'auto' );

		$classes = implode(
			' ',
			array_filter(
				array(
					'wc-block-components-product-image wc-block-grid__product-image',
					$aspect_ratio_class,
					esc_attr( $classes_and_styles['classes'] ),
				)
			)
		);

		$wrapper_attributes = get_block_wrapper_attributes(
			array(
				'class' => esc_attr( $classes ),
				'style' => esc_attr( $classes_and_styles['styles'] ),
			)
		);

		if ( $product ) {
			$inner_content = $this->render_anchor(
				$product,
				$this->render_on_sale_badge( $product, $parsed_attributes ),
				$this->render_image( $product, $parsed_attributes, $image_id, $context ),
				$attributes,
				$content
			);

			return sprintf(
				'<div %1$s>%2$s</div>',
				$wrapper_attributes,
				$inner_content
			);
		}

		return '';
	}
}
