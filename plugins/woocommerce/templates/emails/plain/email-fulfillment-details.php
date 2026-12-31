<?php
/**
 * Order fulfillment details table shown in emails as plain text.
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/emails/plain/email-fulfillment-details.php.
 *
 * HOWEVER, on occasion WooCommerce will need to update template files and you
 * (the theme developer) will need to copy the new files to your theme to
 * maintain compatibility. We try to do this as little as possible, but it does
 * happen. When this occurs the version of the template file will be bumped and
 * the readme will list any important changes.
 *
 * @see https://woocommerce.com/document/template-structure/
 * @package WooCommerce\Templates\Emails\Plain
 * @version 11.6.0
 */

use Automattic\WooCommerce\Admin\Features\Fulfillments\FulfillmentUtils;

defined( 'ABSPATH' ) || exit;

if ( null === $fulfillment->get_date_deleted() ) {
	// A line is only printed when it has something to show. esc_url_raw() empties a URL WordPress
	// will not allow, so it also decides about the line, and it prints rather than esc_html()
	// because the plain text pass drops entities it does not know, taking "&#039;" out of a URL.
	$tracking_number = trim( (string) $fulfillment->get_tracking_number() );
	$provider_label  = trim( FulfillmentUtils::get_provider_display_name( $fulfillment ) );
	$tracking_url    = trim( (string) $fulfillment->get_tracking_url() );
	$renderable_url  = esc_url_raw( $tracking_url );

	if ( '' === $tracking_number && '' === $provider_label && '' === $renderable_url ) {
		echo esc_html__( 'No tracking information available for this fulfillment at the moment.', 'woocommerce' ) . "\n\n";
	} else {
		if ( '' !== $tracking_number ) {
			echo esc_html__( 'Tracking Number', 'woocommerce' ) . ': ' . esc_attr( $tracking_number ) . "\n";
		}
		if ( '' !== $provider_label ) {
			echo esc_html__( 'Shipment Provider', 'woocommerce' ) . ': ' . esc_html( $provider_label ) . "\n";
		}
		if ( '' !== $renderable_url ) {
			echo esc_html__( 'Tracking URL', 'woocommerce' ) . ': ' . esc_url_raw( $tracking_url ) . "\n";
		}
		echo "\n";
	}

	if ( $order->get_customer_id() > 0 ) {
		echo esc_html__( 'You can access to more details of your order by visiting My Account > Orders and select the order you wish to see the latest status of the delivery.', 'woocommerce' );
	} elseif ( 'yes' === get_option( 'woocommerce_enable_myaccount_registration' ) ) {
		echo esc_html__( 'Create an account or log in to My Account to see the latest status of your order.', 'woocommerce' );
	}
	echo "\n\n\n";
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

echo wp_kses_post( __( 'Fulfillment summary', 'woocommerce' ) );
echo "\n\n==========\n\n";

if ( $sent_to_admin ) {
	$before = '';
	$after  = '(' . esc_url( $order->get_edit_order_url() ) . ')';
} else {
	$before = '';
	$after  = '';
}

/* translators: %s: Order ID. */
$order_number_string = __( 'Order #%s', 'woocommerce' );
echo wp_kses_post(
	$before . sprintf(
		$order_number_string . $after . ' (%s)',
		$order->get_order_number(),
		wc_format_datetime( $order->get_date_created() )
	)
);
echo "\n\n\n";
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
