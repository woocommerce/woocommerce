<?php
/**
 * Order fulfillment details table shown in emails.
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/emails/email-fulfillment-details.php.
 *
 * HOWEVER, on occasion WooCommerce will need to update template files and you
 * (the theme developer) will need to copy the new files to your theme to
 * maintain compatibility. We try to do this as little as possible, but it does
 * happen. When this occurs the version of the template file will be bumped and
 * the readme will list any important changes.
 *
 * @see https://woocommerce.com/document/template-structure/
 * @package WooCommerce\Templates\Emails
 * @version 11.6.0
 */

use Automattic\WooCommerce\Admin\Features\Fulfillments\FulfillmentUtils;

defined( 'ABSPATH' ) || exit;

$text_align = is_rtl() ? 'right' : 'left';

$heading_class          = 'email-order-detail-heading';
$order_table_class      = 'email-order-details';
$order_total_text_align = 'right';

if ( null === $fulfillment->get_date_deleted() ) {
	// A line is only printed when it has something to show. esc_url() empties a URL WordPress will
	// not allow, so it also decides whether the link is offered at all.
	$tracking_number = trim( (string) $fulfillment->get_tracking_number() );
	$provider_label  = trim( FulfillmentUtils::get_provider_display_name( $fulfillment ) );
	$tracking_url    = trim( (string) $fulfillment->get_tracking_url() );
	$renderable_url  = esc_url( $tracking_url );

	if ( '' === $tracking_number && '' === $provider_label && '' === $renderable_url ) {
		echo '<p>' . esc_html__( 'No tracking information available for this fulfillment at the moment.', 'woocommerce' ) . '</p>';
	} else {
		if ( '' !== $tracking_number ) {
			echo '<p><strong>' . esc_html__( 'Tracking Number', 'woocommerce' ) . ':</strong> ' . esc_attr( $tracking_number ) . '</p>';
		}
		if ( '' !== $provider_label ) {
			echo '<p><strong>' . esc_html__( 'Shipment Provider', 'woocommerce' ) . ':</strong> ' . esc_html( $provider_label ) . '</p>';
		}
		if ( '' !== $renderable_url ) {
			echo '<p><a href="' . esc_url( $tracking_url ) . '" target="_blank">' . esc_attr__( 'Track your shipment', 'woocommerce' ) . '</a></p>';
		}
	}
	$has_account          = $order->get_customer_id() > 0;
	$registration_enabled = 'yes' === get_option( 'woocommerce_enable_myaccount_registration' );

	if ( $has_account ) {
		echo '<br />';
		echo '<p>';
		echo wp_kses_post(
			sprintf(
				/* translators: %s: Link to My Account > Orders page. */
				__( 'You can access more details of your order by visiting <a href="%s" target="_blank">My Account > Orders</a>, and selecting the order you wish to see the latest status for.', 'woocommerce' ),
				site_url( 'my-account/orders/' )
			)
		);
		echo '</p>';
	} elseif ( $registration_enabled ) {
		echo '<br />';
		echo '<p>';
		echo wp_kses_post(
			sprintf(
				/* translators: %s: Link to My Account page. */
				__( 'Create an account or log in to <a href="%s" target="_blank">My Account</a> to see the latest status of your order.', 'woocommerce' ),
				esc_url( wc_get_page_permalink( 'myaccount' ) )
			)
		);
		echo '</p>';
	}
}
	/**
	 * Action hook to add custom content before fulfillment details in email.
	 *
	 * @param WC_Order $order Order object.
	 * @param Fulfillment $fulfillment Fulfillment object.
	 * @param bool     $sent_to_admin Whether it's sent to admin or customer.
	 * @param bool     $plain_text Whether it's a plain text email.
	 * @param WC_Email $email Email object.
	 * @since 2.5.0
	 */
	do_action( 'woocommerce_email_before_fulfillment_table', $order, $fulfillment, $sent_to_admin, $plain_text, $email );
?>

<h2 class="<?php echo esc_attr( $heading_class ); ?>">
	<?php
	echo wp_kses_post( __( 'Fulfillment summary', 'woocommerce' ) );
	if ( $sent_to_admin ) {
		$before = '<a class="link" href="' . esc_url( $order->get_edit_order_url() ) . '">';
		$after  = '</a>';
	} else {
		$before = '';
		$after  = '';
	}
	echo '<br><span>';
	/* translators: %s: Order ID. */
	$order_number_string = __( 'Order #%s', 'woocommerce' );
	echo wp_kses_post( $before . sprintf( $order_number_string . $after . ' (<time datetime="%s">%s</time>)', $order->get_order_number(), $order->get_date_created()->format( 'c' ), wc_format_datetime( $order->get_date_created() ) ) );
	echo '</span>';
	?>
</h2>

<div style="margin-bottom: 24px;">
	<table class="td font-family <?php echo esc_attr( $order_table_class ); ?>" cellspacing="0" cellpadding="6" style="width: 100%;" border="1">
		<tbody>
			<?php
			echo wc_get_email_fulfillment_items( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				$order,
				$fulfillment,
				array(
					'show_sku'      => $sent_to_admin,
					'show_image'    => true,
					'image_size'    => array( 48, 48 ),
					'plain_text'    => $plain_text,
					'sent_to_admin' => $sent_to_admin,
				)
			);
			?>
		</tbody>
	</table>
</div>

<?php

/**
 * Action hook to add custom content after fulfillment details in email.
 *
 * @param WC_Order $order Order object.
 * @param bool     $sent_to_admin Whether it's sent to admin or customer.
 * @param bool     $plain_text Whether it's a plain text email.
 * @param WC_Email $email Email object.
 * @since 2.5.0
 */
do_action( 'woocommerce_email_after_fulfillment_table', $order, $fulfillment, $sent_to_admin, $plain_text, $email );
?>
