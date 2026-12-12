<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Blocks\BlockTypes;

use Automattic\WooCommerce\Blocks\Utils\ProductAvailabilityUtils;
use Automattic\WooCommerce\Enums\ProductType;
use Automattic\WooCommerce\Enums\StockDisplayFormat;
use WC_Product;

/**
 * ProductStockIndicator class.
 */
class ProductStockIndicator extends AbstractBlock {

	use EnableBlockJsonAssetsTrait;

	/**
	 * Block name.
	 *
	 * @var string
	 */
	protected $block_name = 'product-stock-indicator';

	/**
	 * API version name.
	 *
	 * @var string
	 */
	protected $api_version = '3';

	/**
	 * Register script and style assets for the block type before it is registered.
	 *
	 * This registers the scripts; it does not enqueue them.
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
	 * Get product types that should not display stock indicators.
	 *
	 * @return array
	 */
	protected function get_product_types_without_stock_indicator() {
		return array( ProductType::EXTERNAL, ProductType::GROUPED );
	}

	/**
	 * Extra data passed through from server to client for block.
	 *
	 * @param array $attributes  Any attributes that currently are available from the block.
	 *                           Note, this will be empty in the editor context when the block is
	 *                           not in the post content on editor load.
	 */
	protected function enqueue_data( array $attributes = [] ) {
		parent::enqueue_data( $attributes );

		$this->asset_data_registry->add( 'productTypesWithoutStockIndicator', $this->get_product_types_without_stock_indicator() );
	}

	/**
	 * Whether the product is low on stock, using the same rule as the Store API's low_stock_remaining.
	 *
	 * @param \WC_Product $product Product to check.
	 * @return bool
	 */
	private function is_low_stock( $product ): bool {
		$stock_quantity = $product->get_stock_quantity();

		return StockDisplayFormat::NEVER !== get_option( 'woocommerce_stock_format' )
			&& null !== $stock_quantity
			&& $stock_quantity <= wc_get_low_stock_amount( $product );
	}

	/**
	 * Renders the stock indicator block.
	 *
	 * This method handles both direct product context and global product context,
	 * ensuring the stock indicator displays correctly in various template scenarios.
	 *
	 * @param array    $attributes Block attributes. Default empty array.
	 * @param string   $content    Block content. Default empty string.
	 * @param WP_Block $block      Block instance.
	 * @return string Rendered block type output.
	 */
	protected function render( $attributes, $content, $block ) {
		global $product;

		if ( ! empty( $content ) ) {
			parent::register_block_type_assets();
			$this->register_chunk_translations( [ $this->block_name ] );
			return $content;
		}
		$post_id           = isset( $block->context['postId'] ) ? $block->context['postId'] : '';
		$product_to_render = wc_get_product( $post_id );

		// Use the global product if the product to render can't be retrieved from the context.
		if ( ! $product_to_render instanceof WC_Product ) {
			$product_to_render = $product;
		}

		if ( ! $product_to_render || in_array( $product_to_render->get_type(), $this->get_product_types_without_stock_indicator(), true ) ) {
			return '';
		}

		$availability = ProductAvailabilityUtils::get_product_availability( $product_to_render );

		$is_descendant_of_product_collection       = isset( $block->context['query']['isProductCollectionBlock'] );
		$is_descendant_of_grouped_product_selector = isset( $block->context['isDescendantOfGroupedProductSelector'] );
		$is_interactive                            = ! $is_descendant_of_product_collection && ! $is_descendant_of_grouped_product_selector && $product_to_render->is_type( ProductType::VARIABLE );

		if ( empty( $availability['availability'] ) && ! $is_interactive ) {
			return '';
		}

		$hide_when_in_stock = ! empty( $attributes['hideWhenInStock'] );

		if ( $hide_when_in_stock && ! $is_interactive && 'in-stock' === $availability['class'] && ! $this->is_low_stock( $product_to_render ) ) {
			return '';
		}

		$total_stock = $product_to_render->get_stock_quantity();

		$classes = 'wc-block-components-product-stock-indicator wc-block-components-product-stock-indicator--' . $availability['class'];
		if ( ! empty( $attributes['fontSize'] ) ) {
			// Preserve the legacy class for backward compatibility.
			$classes .= ' has-font-size';
		}

		$is_backorder_notification_visible = $product_to_render->is_in_stock() && $product_to_render->backorders_require_notification();

		if ( empty( $content ) && $is_backorder_notification_visible && $total_stock > 0 ) {
			$low_stock_text = sprintf(
				/* translators: %d is number of items in stock for product */
				__( '%d left in stock', 'woocommerce' ),
				$total_stock
			);
		}

		$wrapper_attributes = array( 'class' => $classes );

		if ( $is_interactive && 'out-of-stock' !== $availability['class'] ) {
			wp_enqueue_script_module( 'woocommerce/product-elements' );
			$wrapper_attributes['data-wp-interactive'] = 'woocommerce/products';
			$wrapper_attributes['data-wp-text']        = 'state.productInContext.stock_availability.text';
			$wrapper_attributes['aria-live']           = 'polite';
			$wrapper_attributes['aria-atomic']         = 'true';
			if ( $hide_when_in_stock ) {
				// Matches the JS getter, so the in-stock label is already empty before the scripts load.
				wp_interactivity_state(
					'woocommerce/product-elements',
					array(
						'stockIndicatorText' => static function () {
							$product = wp_interactivity_state( 'woocommerce/products' )['productInContext'] ?? null;
							$product = $product instanceof \Closure ? $product() : $product;
							$status  = (array) ( $product['stock_availability'] ?? array() );

							if ( 'in-stock' === ( $status['class'] ?? null ) && null === ( $product['low_stock_remaining'] ?? null ) ) {
								return '';
							}

							return $status['text'] ?? '';
						},
					)
				);
				$wrapper_attributes['data-wp-text'] = 'woocommerce/product-elements::state.stockIndicatorText';
			}
		}

		$output_text = $low_stock_text ?? $availability['availability'];

		return sprintf(
			'<div %1$s>%2$s</div>',
			get_block_wrapper_attributes( $wrapper_attributes ),
			wp_kses_post( $output_text )
		);
	}
}
