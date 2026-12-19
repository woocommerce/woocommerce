<?php
namespace Automattic\WooCommerce\Blocks\BlockTypes;

use Automattic\WooCommerce\Blocks\Utils\MiniCartUtils;
use Automattic\WooCommerce\Blocks\Utils\StyleAttributesUtils;

/**
 * MiniCartCheckoutButtonBlock class.
 */
class MiniCartCheckoutButtonBlock extends AbstractInnerBlock {
	/**
	 * Block name.
	 *
	 * @var string
	 */
	protected $block_name = 'mini-cart-checkout-button-block';

	/**
	 * Render the markup for the Mini-Cart Contents block.
	 *
	 * @param array     $attributes Block attributes.
	 * @param string    $content    Block content.
	 * @param \WP_Block $block      Block instance.
	 * @return string Rendered block type output.
	 */
	protected function render( $attributes, $content, $block ) {
		wp_enqueue_style( 'wp-block-button' );

		$default_checkout_text = __( 'Checkout', 'woocommerce' );
		$checkout_text         = $attributes['checkoutButtonLabel'] ? $attributes['checkoutButtonLabel'] : $default_checkout_text;
		$checkout_page_id      = wc_get_page_id( 'checkout' );
		$checkout_page_url     = get_permalink( $checkout_page_id );
		$wrapper_attributes    = get_block_wrapper_attributes(
			array(
				'class' => 'wp-block-button',
			)
		);
		$button_styles         = StyleAttributesUtils::get_manual_serialization_styles( $attributes, $block->block_type );

		ob_start();
		?>
		<div <?php echo $wrapper_attributes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
			<a
				href="<?php echo esc_url( $checkout_page_url ); ?>"
				class="<?php echo esc_attr( trim( 'wc-block-components-button wp-element-button wp-block-button__link wc-block-mini-cart__footer-checkout ' . $button_styles['classes'] ) ); ?>"
				<?php echo $button_styles['styles'] ? 'style="' . esc_attr( $button_styles['styles'] ) . '"' : ''; ?>
				data-wp-bind--aria-disabled="woocommerce/mini-cart::state.isCartUpdating"
				data-wp-on--click="woocommerce/mini-cart::actions.preventCheckoutWhileUpdating"
			>
				<span class="wc-block-components-button__text">
					<?php echo esc_html( $checkout_text ); ?>
				</span>
			</a>
		</div>
		<?php
		return MiniCartUtils::render_button_style( (string) ob_get_clean(), $attributes['className'] ?? '' );
	}
}
