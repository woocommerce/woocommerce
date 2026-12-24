<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Blocks\BlockTypes;

/**
 * Product Filter: Removable Chips Block.
 */
final class ProductFilterRemovableChips extends AbstractBlock {

	use EnableBlockJsonAssetsTrait;

	/**
	 * Block name.
	 *
	 * @var string
	 */
	protected $block_name = 'product-filter-removable-chips';

	/**
	 * Render the block.
	 *
	 * @param array    $attributes Block attributes.
	 * @param string   $content    Block content.
	 * @param WP_Block $block      Block instance.
	 * @return string Rendered block type output.
	 */
	protected function render( $attributes, $content, $block ) {
		if (
			empty( $block->context['woocommerce/removableItems'] )
		) {
			return '';
		}

		$filter_items = $block->context['woocommerce/removableItems']['items'] ?? array();

		$style = '';

		$tags = new \WP_HTML_Tag_Processor( $content );
		if ( $tags->next_tag( array( 'class_name' => 'wc-block-product-filter-removable-chips' ) ) ) {
			$classes = $tags->get_attribute( 'class' );
			$style   = $tags->get_attribute( 'style' );
		}

		// The border color reaches the chips through a variable in the saved markup, so only the other border styles go on each chip.
		$item_border = $attributes['style']['border'] ?? null;
		if ( is_array( $item_border ) ) {
			unset( $item_border['color'] );
			foreach ( array( 'top', 'right', 'bottom', 'left' ) as $side ) {
				unset( $item_border[ $side ]['color'] );
			}
		}
		$item_style = wp_style_engine_get_styles( array( 'border' => $item_border ) )['css'] ?? '';

		$wrapper_attributes = array(
			'data-wp-interactive' => 'woocommerce/product-filters',
			'data-wp-key'         => wp_unique_prefixed_id( $this->get_full_block_name() ),
			'class'               => esc_attr( $classes ),
			'style'               => esc_attr( $style ),
		);

		ob_start();
		?>

		<div <?php echo get_block_wrapper_attributes( $wrapper_attributes ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
			<ul class="wc-block-product-filter-removable-chips__items">
				<template
					data-wp-each--item="state.removableItems"
					data-wp-each-key="context.item.id"
				>
					<li class="wc-block-product-filter-removable-chips__item"<?php echo $item_style ? ' style="' . esc_attr( $item_style ) . '"' : ''; ?>>
						<span class="wc-block-product-filter-removable-chips__label" data-wp-text="context.item.label"></span>
						<button
							type="button"
							class="wc-block-product-filter-removable-chips__remove"
							data-wp-bind--aria-label="state.removeItemLabel"
							data-wp-on--click="actions.remove"
						>
							<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="25" height="25" class="wc-block-product-filter-removable-chips__remove-icon" aria-hidden="true" focusable="false"><path d="M12 13.06l3.712 3.713 1.061-1.06L13.061 12l3.712-3.712-1.06-1.06L12 10.938 8.288 7.227l-1.061 1.06L10.939 12l-3.712 3.712 1.06 1.061L12 13.061z"></path></svg>
							<span class="screen-reader-text" data-wp-text="state.removeItemLabel"></span>
						</button>
					</li>
				</template>
				<?php foreach ( $filter_items as $item ) : ?>
					<?php
					$remove_label = sprintf(
						/* translators: %s: item label. */
						__( 'Remove filter: %s', 'woocommerce' ),
						$item['label']
					);
					?>
					<li class="wc-block-product-filter-removable-chips__item"<?php echo $item_style ? ' style="' . esc_attr( $item_style ) . '"' : ''; ?> data-wp-each-child
						<?php echo wp_interactivity_data_wp_context( array( 'item' => $item ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					>
						<span class="wc-block-product-filter-removable-chips__label">
							<?php echo esc_html( $item['label'] ); ?>
						</span>
						<button
							type="button"
							class="wc-block-product-filter-removable-chips__remove"
							aria-label="<?php echo esc_attr( $remove_label ); ?>"
							data-wp-on--click="actions.remove"
						>
							<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="25" height="25" class="wc-block-product-filter-removable-chips__remove-icon" aria-hidden="true" focusable="false"><path d="M12 13.06l3.712 3.713 1.061-1.06L13.061 12l3.712-3.712-1.06-1.06L12 10.938 8.288 7.227l-1.061 1.06L10.939 12l-3.712 3.712 1.06 1.061L12 13.061z"></path></svg>
							<span class="screen-reader-text"><?php echo esc_html( $remove_label ); ?></span>
						</button>
					</li>
				<?php endforeach; ?>
			</ul>
		</div>

		<?php
		return ob_get_clean();
	}
}
