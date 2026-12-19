<?php
namespace Automattic\WooCommerce\Blocks\BlockTypes;

use Automattic\WooCommerce\Blocks\Utils\StyleAttributesUtils;
use Automattic\WooCommerce\Enums\ProductTaxStatus;
use Automattic\WooCommerce\Enums\ProductType;

/**
 * ProductPrice class.
 */
class ProductPrice extends AbstractBlock {

	use EnableBlockJsonAssetsTrait;


	/**
	 * Block name.
	 *
	 * @var string
	 */
	protected $block_name = 'product-price';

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
	 * Register the context.
	 */
	protected function get_block_type_uses_context() {
		return [ 'query', 'queryId', 'postId' ];
	}

	/**
	 * Include and render the block.
	 *
	 * @param array     $attributes Block attributes. Default empty array.
	 * @param string    $content    Block content. Default empty string.
	 * @param \WP_Block $block      Block instance.
	 * @return string Rendered block type output.
	 */
	protected function render( $attributes, $content, $block ) {
		$post_id = isset( $block->context['postId'] ) ? $block->context['postId'] : '';
		$product = wc_get_product( $post_id );

		if ( $product ) {
			$styles_and_classes = StyleAttributesUtils::get_manual_serialization_styles( $attributes, $block->block_type );
			// Content saved before the block used core's text align still has its own attribute until it's edited.
			if ( ! empty( $attributes['textAlign'] ) && is_string( $attributes['textAlign'] ) ) {
				$styles_and_classes['classes'] .= ' has-text-align-' . $attributes['textAlign'];
			}

			$is_descendant_of_product_collection       = isset( $block->context['query']['isProductCollectionBlock'] );
			$is_descendant_of_grouped_product_selector = isset( $block->context['isDescendantOfGroupedProductSelector'] );
			$is_interactive                            = ! $is_descendant_of_product_collection && ! $is_descendant_of_grouped_product_selector && $product->is_type( ProductType::VARIABLE );

			if ( $is_interactive ) {
				// phpcs:ignore Generic.Commenting.DocComment.MissingShort -- Type hint for PHPStan.
				/** @var \WC_Product_Variable $product */
				$prices_vary = $product->get_variation_sale_price( 'min' ) !== $product->get_variation_sale_price( 'max' )
					|| $product->get_variation_regular_price( 'min' ) !== $product->get_variation_regular_price( 'max' );
				// A suffix like {price_including_tax} only shows on the chosen variation's price, so switch to it even when all prices match.
				$has_variation_only_suffix = wc_tax_enabled() && ProductTaxStatus::TAXABLE === $product->get_tax_status() && str_contains( (string) get_option( 'woocommerce_price_display_suffix' ), '{' );

				if ( ! $prices_vary && ! $has_variation_only_suffix ) {
					$is_interactive = false;
				}
			}

			$price_html = $product->get_price_html();
			if ( '' === $price_html && ! $is_interactive ) {
				return '';
			}

			$wrapper_attributes     = array();
			$interactive_attributes = '';
			$context_directive      = '';

			if ( $is_interactive ) {
				wp_enqueue_script_module( 'woocommerce/product-elements' );
				$wrapper_attributes['data-wp-interactive'] = 'woocommerce/product-elements';
				$context_directive                         = wp_interactivity_data_wp_context(
					array(
						'productElementKey' => 'price_html',
					)
				);
				$interactive_attributes                    = 'data-wp-watch="callbacks.updateValue" aria-live="polite" aria-atomic="true"';
			}

			return sprintf(
				'<div %1$s %2$s><div class="wc-block-components-product-price wc-block-grid__product-price %3$s" style="%4$s" %5$s>
					%6$s
				</div></div>',
				get_block_wrapper_attributes( $wrapper_attributes ),
				$context_directive,
				esc_attr( $styles_and_classes['classes'] ),
				esc_attr( $styles_and_classes['styles'] ),
				$interactive_attributes,
				$price_html
			);
		}
	}
}
