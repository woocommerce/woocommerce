<?php
/**
 * Customer Review Order page.
 *
 * Theme-overridable. Copy to `yourtheme/woocommerce/order/customer-review-order.php`.
 *
 * @see https://woocommerce.com/document/template-structure/
 * @package WooCommerce\Templates
 * @version 11.5.0
 *
 * @var WC_Order $order Order being reviewed.
 */

defined( 'ABSPATH' ) || exit;

if ( ! $order instanceof WC_Order ) {
	return;
}

$meta_line = \Automattic\WooCommerce\Internal\OrderReviews\Meta::line_for_order( $order );

/**
 * Filter the eligible items rendered on the Review Order page.
 *
 * Defaults to the order's line items. Extensions can use this to hide items
 * that have already been reviewed or are otherwise ineligible.
 *
 * @since 10.8.0
 *
 * @param WC_Order_Item[] $items Order line items.
 * @param WC_Order        $order The order being reviewed.
 */
$items = (array) apply_filters( 'woocommerce_review_order_eligible_items', $order->get_items(), $order );

// The same product can appear on several line items; reviews are stored per
// product/variation, so collapse to one row per review slot.
$items = \Automattic\WooCommerce\Internal\OrderReviews\ItemEligibility::unique_slot_items( $items );

// Batched lookup; without this each decide() call would issue its own query.
\Automattic\WooCommerce\Internal\OrderReviews\ItemEligibility::preload_for_items( $items, $order );

// Skipped rows are counted so the disabled-products notice can render above the form.
$decisions          = array();
$has_unreviewed_row = false;
$has_pending_review = false;
$skipped_count      = 0;
$form_product_id    = 0;
foreach ( $items as $item ) {
	if ( ! $item instanceof WC_Order_Item_Product ) {
		continue;
	}
	$product = $item->get_product();
	if ( ! $product instanceof WC_Product ) {
		continue;
	}

	$decision = \Automattic\WooCommerce\Internal\OrderReviews\ItemEligibility::decide( $item, $order );
	if ( \Automattic\WooCommerce\Internal\OrderReviews\ItemEligibility::STATUS_SKIP === $decision['status'] ) {
		++$skipped_count;
		continue;
	}

	if ( ! ( $decision['comment'] instanceof WP_Comment ) ) {
		$has_unreviewed_row = true;
		$form_product_id    = $product->get_parent_id() ? $product->get_parent_id() : $product->get_id();
	} elseif ( '0' === $decision['comment']->comment_approved ) {
		$has_pending_review = true;
	}

	$decisions[] = array(
		'item'     => $item,
		'product'  => $product,
		'decision' => $decision,
	);
}//end foreach

// Empty-state: no actionable rows remain.
if ( ! $has_unreviewed_row ) {
	$reviewed_count = 0;
	foreach ( $decisions as $entry ) {
		if ( $entry['decision']['comment'] instanceof WP_Comment ) {
			++$reviewed_count;
		}
	}

	wc_get_template(
		'order/customer-review-order-empty.php',
		array(
			'order'              => $order,
			'reviewed_count'     => $reviewed_count,
			'has_pending_review' => $has_pending_review,
		)
	);
	return;
}//end if

$order_key       = (string) $order->get_order_key();
$wp_button_class = wc_wp_theme_get_element_class_name( 'button' ) ? ' ' . wc_wp_theme_get_element_class_name( 'button' ) : '';
// Block themes texturize the whole page, but skip address elements, so the email goes in one there.
$meta_tag = wp_is_block_theme() ? 'address' : 'p';
?>
<div class="woocommerce-review-order">
	<<?php echo tag_escape( $meta_tag ); ?> class="woocommerce-breadcrumb woocommerce-review-order__meta">
		<?php echo esc_html( $meta_line ); ?>
	</<?php echo tag_escape( $meta_tag ); ?>>

	<?php // Focusable so dismissing the notice can hand focus back. ?>
	<h1 class="woocommerce-review-order__title" tabindex="-1">
		<?php esc_html_e( 'Review your order', 'woocommerce' ); ?>
	</h1>

	<p class="woocommerce-review-order__intro">
		<?php esc_html_e( 'Loved something? Not so much? Share a quick review for what you bought. Feel free to skip any product.', 'woocommerce' ); ?>
	</p>

	<?php if ( $skipped_count > 0 ) : ?>
		<div
			class="woocommerce-info woocommerce-review-order__notice"
			role="status"
		>
			<div class="woocommerce-review-order__notice-body">
				<p class="woocommerce-review-order__notice-title">
					<?php esc_html_e( "Don't see all your products?", 'woocommerce' ); ?>
				</p>
				<p class="woocommerce-review-order__notice-text">
					<?php esc_html_e( 'Some products are not open for reviews right now.', 'woocommerce' ); ?>
				</p>
			</div>
			<button
				type="button"
				class="woocommerce-review-order__notice-dismiss"
				aria-label="<?php esc_attr_e( 'Dismiss this notice', 'woocommerce' ); ?>"
			>
				<span aria-hidden="true">&times;</span>
			</button>
		</div>
	<?php endif; ?>

	<?php // Firefox restores fields by position, so a reload could put one product's review on the next. ?>
	<?php // Plugins find the product review form by this ID and the comment-form class. ?>
	<form
		id="commentform"
		class="woocommerce-review-order__form comment-form"
		method="post"
		action="<?php echo esc_url( WC_AJAX::get_endpoint( 'woocommerce_submit_order_reviews' ) ); ?>"
		data-ajax-url="<?php echo esc_url( WC_AJAX::get_endpoint( 'woocommerce_submit_order_reviews' ) ); ?>"
		autocomplete="off"
		novalidate
	>
		<input type="hidden" name="action" value="<?php echo esc_attr( 'woocommerce_submit_order_reviews' ); ?>" />
		<input type="hidden" name="order_id" value="<?php echo esc_attr( (string) $order->get_id() ); ?>" />
		<input type="hidden" name="key" value="<?php echo esc_attr( $order_key ); ?>" />
		<?php wp_nonce_field( 'woocommerce_submit_order_reviews', '_wcnonce' ); ?>

		<ul class="woocommerce-review-order__items">
			<?php
			$row_index = 0;
			foreach ( $decisions as $entry ) {
				$item     = $entry['item'];
				$product  = $entry['product'];
				$decision = $entry['decision'];

				if ( $decision['comment'] instanceof WP_Comment ) {
					$review = \Automattic\WooCommerce\Internal\OrderReviews\ItemEligibility::prefill_for_item( $item, $order );

					wc_get_template(
						'order/customer-review-order-reviewed-row.php',
						array(
							'item'    => $item,
							'product' => $product,
							'rating'  => $review['rating'],
							'text'    => $review['text'],
						)
					);
					continue;
				}

				wc_get_template(
					'order/customer-review-order-row.php',
					array(
						'item'      => $item,
						'product'   => $product,
						'order'     => $order,
						'row_index' => $row_index,
					)
				);
				++$row_index;
			}
			?>
		</ul>

		<?php if ( \Automattic\WooCommerce\Internal\OrderReviews\Endpoint::reviews_as_guest( $order ) ) : ?>
			<?php $name_required = (bool) get_option( 'require_name_email', 1 ); ?>
			<div class="woocommerce-review-order__name">
				<label for="woocommerce-review-order-name">
					<?php esc_html_e( 'Name', 'woocommerce' ); ?>
					<?php if ( $name_required ) : ?>
						<span class="required">*</span>
					<?php endif; ?>
				</label>
				<input
					type="text"
					id="woocommerce-review-order-name"
					class="woocommerce-review-order__name-input input-text"
					name="reviewer_name"
					autocomplete="name"
					maxlength="245"
					<?php echo $name_required ? 'required' : ''; ?>
				/>
				<p id="woocommerce-review-order-name-error" class="woocommerce-review-order__name-error"></p>
			</div>
		<?php endif; ?>

		<div class="woocommerce-review-order__actions">
			<?php
			\Automattic\WooCommerce\Internal\OrderReviews\CommentFormHooks::render_submit(
				'woocommerce-review-order__submit button' . $wp_button_class,
				__( 'Submit reviews', 'woocommerce' ),
				$form_product_id,
				\Automattic\WooCommerce\Internal\OrderReviews\Endpoint::reviews_as_guest( $order )
			);
			?>
		</div>
	</form>

	<?php // Focusable so the script can move focus here once the form is hidden. ?>
	<div class="woocommerce-review-order__success" hidden>
		<h1 class="woocommerce-review-order__empty-title" tabindex="-1">
			<?php esc_html_e( 'Thank you for your reviews', 'woocommerce' ); ?>
		</h1>
		<p class="woocommerce-review-order__empty-body">
			<?php esc_html_e( 'Your feedback helps other customers make better purchasing decisions.', 'woocommerce' ); ?>
		</p>
		<?php // Also shown by the script, when a review sent from this page has to be approved. ?>
		<p class="woocommerce-review-order__pending" <?php echo $has_pending_review ? '' : 'hidden'; ?>>
			<?php esc_html_e( 'One or more of your reviews are awaiting approval. They will appear once the store approves them.', 'woocommerce' ); ?>
		</p>
	</div>
</div>
