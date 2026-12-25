<?php
/**
 * Customer Review Order — read-only row for a product already reviewed on this order.
 *
 * Theme-overridable. Copy to `yourtheme/woocommerce/order/customer-review-order-reviewed-row.php`.
 *
 * @see https://woocommerce.com/document/template-structure/
 * @package WooCommerce\Templates
 * @version 11.5.0
 *
 * @var WC_Order_Item_Product $item    Order line item being rendered.
 * @var WC_Product            $product Product attached to the line item.
 * @var int                   $rating  Rating the customer gave, 1-5, or 0 for none.
 * @var string                $text    Review text. Empty for a rating-only review.
 */

defined( 'ABSPATH' ) || exit;

if ( ! $item instanceof WC_Order_Item_Product || ! $product instanceof WC_Product ) {
	return;
}

$product_link      = $product->is_visible() ? get_permalink( $product->get_id() ) : '';
$product_name      = $item->get_name();
$variation_summary = \Automattic\WooCommerce\Internal\OrderReviews\ItemEligibility::format_variation_summary( $item );
?>
<li class="woocommerce-review-order__reviewed-item">
	<p class="woocommerce-review-order__item-title">
		<?php if ( $product_link ) : ?>
			<a href="<?php echo esc_url( $product_link ); ?>" target="_blank" rel="noopener noreferrer">
				<?php echo esc_html( $product_name ); ?>
				<span class="screen-reader-text"><?php esc_html_e( '(opens in a new tab)', 'woocommerce' ); ?></span>
			</a>
		<?php else : ?>
			<?php echo esc_html( $product_name ); ?>
		<?php endif; ?>
		<?php if ( '' !== $variation_summary ) : ?>
			<span class="woocommerce-review-order__item-variation"><?php echo esc_html( $variation_summary ); ?></span>
		<?php endif; ?>
	</p>

	<div class="woocommerce-review-order__item-row">
		<div class="woocommerce-review-order__item-image">
			<?php echo $product->get_image( 'woocommerce_thumbnail' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- get_image() returns escaped HTML. ?>
		</div>

		<div class="woocommerce-review-order__item-rating">
			<p class="woocommerce-review-order__item-rating-label">
				<?php esc_html_e( 'Reviewed', 'woocommerce' ); ?>
			</p>
			<?php echo wc_review_ratings_enabled() ? wc_get_rating_html( $rating ) : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wc_get_rating_html() returns escaped HTML. ?>
		</div>

		<div class="woocommerce-review-order__item-review">
			<?php echo wp_kses_post( wpautop( $text ) ); ?>
		</div>
	</div>
</li>
