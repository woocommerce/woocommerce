<?php
/**
 * Customer Review Order — empty-state thank-you view.
 *
 * Theme-overridable. Copy to `yourtheme/woocommerce/order/customer-review-order-empty.php`.
 *
 * @see https://woocommerce.com/document/template-structure/
 * @package WooCommerce\Templates
 * @version 11.5.0
 *
 * @var WC_Order $order              Order being reviewed.
 * @var int      $reviewed_count     Number of items reviewed on this order.
 * @var bool     $has_pending_review Whether any of those reviews is awaiting approval. Not passed by copies of customer-review-order.php older than 11.5.0.
 */

defined( 'ABSPATH' ) || exit;

if ( ! $order instanceof WC_Order ) {
	return;
}

$meta_line = \Automattic\WooCommerce\Internal\OrderReviews\Meta::line_for_order( $order );
// Block themes texturize the whole page, but skip address elements, so the email goes in one there.
$meta_tag = wp_is_block_theme() ? 'address' : 'p';
?>
<div class="woocommerce-review-order woocommerce-review-order--empty">
	<<?php echo tag_escape( $meta_tag ); ?> class="woocommerce-breadcrumb woocommerce-review-order__meta">
		<?php echo esc_html( $meta_line ); ?>
	</<?php echo tag_escape( $meta_tag ); ?>>

	<h1 class="woocommerce-review-order__empty-title">
		<?php
		if ( $reviewed_count > 0 ) {
			esc_html_e( 'Thank you for your reviews', 'woocommerce' );
		} else {
			// Defensive fallback for direct-URL visits (bookmark, admin-shared link).
			// The email pipeline never schedules or sends when an order has no
			// reviewable items, so customers don't reach this branch via the email.
			esc_html_e( 'Nothing to review here', 'woocommerce' );
		}
		?>
	</h1>

	<p class="woocommerce-review-order__empty-body">
		<?php
		if ( $reviewed_count > 0 ) {
			esc_html_e( 'Your feedback helps other customers make better purchasing decisions.', 'woocommerce' );
		} else {
			esc_html_e( 'There are no products on this order that are open for reviews right now.', 'woocommerce' );
		}
		?>
	</p>

	<?php if ( ! empty( $has_pending_review ) ) : ?>
		<p class="woocommerce-review-order__pending">
			<?php esc_html_e( 'One or more of your reviews are awaiting approval. They will appear once the store approves them.', 'woocommerce' ); ?>
		</p>
	<?php endif; ?>
</div>
