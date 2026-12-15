<?php
namespace Automattic\WooCommerce\Blocks\BlockTypes;

use Automattic\WooCommerce\Blocks\Utils\MiniCartUtils;

/**
 * MiniCartCartButtonBlock class.
 */
class MiniCartCartButtonBlock extends AbstractInnerBlock {
	/**
	 * Block name.
	 *
	 * @var string
	 */
	protected $block_name = 'mini-cart-cart-button-block';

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

		$default_cart_text  = __( 'Cart', 'woocommerce' );
		$cart_text          = $attributes['cartButtonLabel'] ? $attributes['cartButtonLabel'] : $default_cart_text;
		$cart_page_id       = wc_get_page_id( 'cart' );
		$cart_page_url      = get_permalink( $cart_page_id );
		$classes            = implode(
			' ',
			array_filter(
				array(
					'wc-block-components-button',
					'wp-element-button wp-block-button__link wc-block-mini-cart__footer-cart',
					// Default style class is not added by default, so it needs to be added manually if it doesn't exist.
					( ! isset( $attributes['className'] ) || strpos( $attributes['className'], 'is-style-' ) === false ) ? 'is-style-outline' : '',
				)
			)
		);
		$wrapper_attributes = get_block_wrapper_attributes(
			array(
				'href'  => esc_url( $cart_page_url ),
				'class' => $classes,
			)
		);
		$is_outline         = in_array( 'is-style-outline', (array) preg_split( '/\s+/', $classes . ' ' . ( $attributes['className'] ?? '' ) ), true );

		ob_start();

		?>
		<div class="wp-block-button<?php echo $is_outline ? ' is-style-outline' : ''; ?>" style="display: contents">
			<a <?php echo $wrapper_attributes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
				<div class="wc-block-components-button__text">
					<?php echo esc_html( $cart_text ); ?>
				</div>
			</a>
		</div>
		<?php
		return MiniCartUtils::render_button_style( (string) ob_get_clean(), $is_outline );
	}
}
