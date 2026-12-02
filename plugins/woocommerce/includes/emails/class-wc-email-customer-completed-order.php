<?php
/**
 * Class WC_Email_Customer_Completed_Order file.
 *
 * @package WooCommerce\Emails
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

if ( ! class_exists( 'WC_Email_Customer_Completed_Order', false ) ) :

	/**
	 * Customer Completed Order Email.
	 *
	 * Order complete emails are sent to the customer when the order is marked complete and usual indicates that the order has been shipped.
	 *
	 * @class       WC_Email_Customer_Completed_Order
	 * @version     2.0.0
	 * @package     WooCommerce\Classes\Emails
	 * @extends     WC_Email
	 */
	class WC_Email_Customer_Completed_Order extends WC_Email {

		/**
		 * Constructor.
		 */
		public function __construct() {
			$this->id             = 'customer_completed_order';
			$this->customer_email = true;
			$this->title          = __( 'Completed order', 'woocommerce' );
			$this->email_group    = 'order-updates';
			$this->template_html  = 'emails/customer-completed-order.php';
			$this->template_plain = 'emails/plain/customer-completed-order.php';
			$this->placeholders   = array(
				'{order_date}'   => '',
				'{order_number}' => '',
			);

			// Triggers for this email.
			add_action( 'woocommerce_order_status_completed_notification', array( $this, 'trigger' ), 10, 2 );

			// Call parent constructor.
			parent::__construct();

			// Must be after parent's constructor which sets `email_improvements_enabled` property.
			$this->description = $this->email_improvements_enabled
				? __( 'Send an email to customers notifying them that their order is complete and has been shipped', 'woocommerce' )
				: __( 'Order complete emails are sent to customers when their orders are marked completed and usually indicate that their orders have been shipped.', 'woocommerce' );

			if ( $this->block_email_editor_enabled ) {
				$this->title       = __( 'Order fulfilled', 'woocommerce' );
				$this->description = __( 'Notifies customers when their order has been shipped.', 'woocommerce' );
			}
		}

		/**
		 * Trigger the sending of this email.
		 *
		 * @param int            $order_id The order ID.
		 * @param WC_Order|false $order Order object.
		 */
		public function trigger( $order_id, $order = false ) {
			$this->setup_locale();

			if ( $order_id && ! is_a( $order, 'WC_Order' ) ) {
				$order = wc_get_order( $order_id );
			}

			if ( is_a( $order, 'WC_Order' ) ) {
				$this->object                         = $order;
				$this->recipient                      = $this->object->get_billing_email();
				$this->placeholders['{order_date}']   = wc_format_datetime( $this->object->get_date_created() );
				$this->placeholders['{order_number}'] = $this->object->get_order_number();
			}

			$this->send_notification();

			$this->restore_locale();
		}

		/**
		 * Check whether the current order contains only virtual products.
		 *
		 * @return bool
		 */
		private function is_virtual_only_order(): bool {
			if ( ! $this->object instanceof WC_Order ) {
				return false;
			}

			$items = $this->object->get_items();
			if ( empty( $items ) ) {
				return false;
			}

			$has_product_item = false;
			foreach ( $items as $item ) {
				if ( ! $item instanceof WC_Order_Item_Product ) {
					continue;
				}
				$product = $item->get_product();
				if ( ! $product instanceof WC_Product ) {
					return false;
				}
				$has_product_item = true;
				if ( ! $product->is_virtual() ) {
					return false;
				}
			}

			return $has_product_item;
		}

		/**
		 * Get email subject.
		 *
		 * @since  3.1.0
		 * @return string
		 */
		public function get_default_subject() {
			if ( $this->email_improvements_enabled ) {
				return $this->is_virtual_only_order()
					? __( 'Your order from {site_title} is complete!', 'woocommerce' )
					: __( 'Your order from {site_title} is on its way!', 'woocommerce' );
			}

			return __( 'Your {site_title} order is now complete', 'woocommerce' );
		}

		/**
		 * Get email heading.
		 *
		 * @since  3.1.0
		 * @return string
		 */
		public function get_default_heading() {
			if ( $this->email_improvements_enabled ) {
				return $this->is_virtual_only_order()
					? __( 'Your order is complete!', 'woocommerce' )
					: __( 'Good things are heading your way!', 'woocommerce' );
			}

			return __( 'Thanks for shopping with us', 'woocommerce' );
		}

		/**
		 * Get email subject.
		 *
		 * Avoids passing a dynamic default to get_option(), which caches non-null
		 * empty values in $this->settings across orders on the same instance.
		 *
		 * @since 11.5.0
		 * @return string
		 */
		public function get_subject() {
			$subject = $this->get_option_or_transient( 'subject' );
			if ( ! is_string( $subject ) || '' === $subject ) {
				$subject = $this->get_default_subject();
			}

			/**
			 * This filter is documented in includes/emails/class-wc-email.php.
			 *
			 * @since 2.0.0
			 */
			$subject = apply_filters( 'woocommerce_email_subject_' . $this->id, $this->format_string( $subject ), $this->object, $this );
			if ( $this->block_email_editor_enabled ) {
				$subject = $this->personalizer->personalize_transactional_rich_text_as_plain_text( $subject, $this );
			}
			return $subject;
		}

		/**
		 * Get email heading.
		 *
		 * Avoids passing a dynamic default to get_option(), which caches non-null
		 * empty values in $this->settings across orders on the same instance.
		 *
		 * @since 11.5.0
		 * @return string
		 */
		public function get_heading() {
			$heading = $this->get_option_or_transient( 'heading' );
			if ( ! is_string( $heading ) || '' === $heading ) {
				$heading = $this->get_default_heading();
			}

			/**
			 * This filter is documented in includes/emails/class-wc-email.php.
			 *
			 * @since 2.0.0
			 */
			return apply_filters( 'woocommerce_email_heading_' . $this->id, $this->format_string( $heading ), $this->object, $this );
		}

		/**
		 * Get content html.
		 *
		 * @return string
		 */
		public function get_content_html() {
			return wc_get_template_html(
				$this->template_html,
				array(
					'order'              => $this->object,
					'email_heading'      => $this->get_heading(),
					'additional_content' => $this->get_additional_content(),
					'sent_to_admin'      => false,
					'plain_text'         => false,
					'email'              => $this,
				)
			);
		}

		/**
		 * Get content plain.
		 *
		 * @return string
		 */
		public function get_content_plain() {
			return wc_get_template_html(
				$this->template_plain,
				array(
					'order'              => $this->object,
					'email_heading'      => $this->get_heading(),
					'additional_content' => $this->get_additional_content(),
					'sent_to_admin'      => false,
					'plain_text'         => true,
					'email'              => $this,
				)
			);
		}

		/**
		 * Default content to show below main email content.
		 *
		 * @since 3.7.0
		 * @return string
		 */
		public function get_default_additional_content() {
			return $this->email_improvements_enabled
				? __( 'Thanks again! If you need any help with your order, please contact us at {store_email}.', 'woocommerce' )
				: __( 'Thanks for shopping with us.', 'woocommerce' );
		}
	}

endif;

return new WC_Email_Customer_Completed_Order();
