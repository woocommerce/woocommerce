<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\RegulatoryFields;

use Automattic\WooCommerce\Internal\RegisterHooksInterface;
use Automattic\WooCommerce\Internal\Utilities\Users;
use WC_Admin_Meta_Boxes;
use WC_Order;
use WP_Error;

/**
 * Shows regulatory fields on the admin order screen, in their own column next to Billing and Shipping, and lets the merchant edit them.
 *
 * @internal Just for internal use.
 *
 * @since 11.5.0
 */
class OrderAdmin implements RegisterHooksInterface {

	/**
	 * Priority on the order save action: after the order screen saves the order's own details (40), before order actions such as sending an email (50).
	 */
	private const SAVE_PRIORITY = 45;

	/**
	 * The regulatory fields service.
	 *
	 * @var RegulatoryFields
	 */
	private RegulatoryFields $regulatory_fields;

	/**
	 * Initialize the class with its dependencies.
	 *
	 * @internal
	 *
	 * @param RegulatoryFields $regulatory_fields The regulatory fields service.
	 */
	final public function init( RegulatoryFields $regulatory_fields ): void {
		$this->regulatory_fields = $regulatory_fields;
	}

	/**
	 * Register hooks and filters.
	 */
	public function register(): void {
		add_action( 'woocommerce_process_shop_order_meta', array( $this, 'handle_woocommerce_process_shop_order_meta' ), self::SAVE_PRIORITY );
	}

	/**
	 * Output a column next to Billing and Shipping, built the same way: the values, and inputs behind the Edit link.
	 *
	 * Called by the order data meta box. Outputs nothing when the order has no regulatory fields, or when its
	 * customer is not a user of the current site, as Billing and Shipping then hide their details.
	 *
	 * @param WC_Order $order Order being shown.
	 */
	public function render_column( WC_Order $order ): void {
		if ( ! $this->is_guest_or_current_site_customer( $order ) ) {
			return;
		}

		$fields = $this->get_order_fields( $order );

		if ( empty( $fields ) ) {
			return;
		}

		echo '<div class="order_data_column order_data_column_regulatory">';
		echo '<h3>' . esc_html__( 'Identification details', 'woocommerce' ) . ' <a href="#" class="edit_address">' . esc_html__( 'Edit', 'woocommerce' ) . '</a></h3>';

		echo '<div class="address">';
		foreach ( $fields as $field ) {
			if ( '' === $field['value'] ) {
				echo '<p class="none_set"><strong>' . esc_html( $field['label'] ) . ':</strong> ' . esc_html__( 'Not provided.', 'woocommerce' ) . '</p>';
			} else {
				echo '<p><strong>' . esc_html( $field['label'] ) . ':</strong> ' . esc_html( $field['value'] ) . '</p>';
			}
		}
		echo '</div>';

		echo '<div class="edit_address">';
		foreach ( $fields as $field ) {
			woocommerce_wp_text_input( $field, $order );
		}
		echo '</div>';

		echo '</div>';
	}

	/**
	 * Store the values the merchant entered when the order is saved from the order screen.
	 *
	 * The order is saved again only when a value changed. Nothing is stored when the order's customer is not a
	 * user of the current site, as Billing and Shipping are then not saved either.
	 *
	 * @internal
	 *
	 * @param mixed $order_id ID of the order being saved.
	 */
	public function handle_woocommerce_process_shop_order_meta( $order_id ): void {
		$order = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order || ! $this->is_guest_or_current_site_customer( $order ) ) {
			return;
		}

		$has_changed_value = false;

		// All fields, not only the ones that apply: the address was saved first and may have moved the order to another country.
		foreach ( array_keys( $this->regulatory_fields->get_all_fields() ) as $field_id ) {
			$input_id = RegulatoryFields::META_PREFIX . $field_id;

			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked by the order screen before it fires this action.
			if ( ! isset( $_POST[ $input_id ] ) ) {
				continue;
			}

			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked by the order screen before it fires this action.
			$submitted_value = wc_clean( wp_unslash( $_POST[ $input_id ] ) );

			if ( ! is_string( $submitted_value ) ) {
				continue;
			}

			$stored_value = $order->get_meta( $input_id );

			$this->update_order_value( $input_id, $submitted_value, $order );

			$has_changed_value = $has_changed_value || $order->get_meta( $input_id ) !== $stored_value;
		}

		if ( $has_changed_value ) {
			$order->save();
		}
	}

	/**
	 * Check that the order is a guest order, or that its customer is a user of the current site.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	private function is_guest_or_current_site_customer( WC_Order $order ): bool {
		$customer_id = $order->get_user_id();

		return 0 === $customer_id || ! is_wp_error( Users::get_user_in_current_site( $customer_id ) );
	}

	/**
	 * Get the inputs for an order: the fields that apply to it, and any field it already has a value for.
	 *
	 * @param WC_Order $order Order.
	 * @return array<string, array<string, string>> Input definitions keyed by input ID, which is the field's meta key.
	 */
	private function get_order_fields( WC_Order $order ): array {
		$display_values = $this->regulatory_fields->get_order_display_values( $order );
		$all_fields     = $this->regulatory_fields->get_all_fields();
		$field_ids      = array_unique( array_merge( array_keys( $this->regulatory_fields->get_fields_for_order( $order ) ), array_keys( $display_values ) ) );
		$inputs         = array();

		foreach ( $field_ids as $field_id ) {
			$inputs[ RegulatoryFields::META_PREFIX . $field_id ] = array(
				'id'            => RegulatoryFields::META_PREFIX . $field_id,
				'label'         => $all_fields[ $field_id ]['label'],
				'value'         => $display_values[ $field_id ]['value'] ?? '',
				'type'          => 'text',
				'wrapper_class' => 'form-field-wide',
			);
		}

		return $inputs;
	}

	/**
	 * Store a value the merchant entered on the order screen. An empty value clears the field.
	 *
	 * A value that is not valid is not stored, and the merchant sees an error. The order is not saved.
	 *
	 * @param string   $input_id ID of the input, which is the field's meta key.
	 * @param string   $value    Submitted value.
	 * @param WC_Order $order    Order being saved.
	 */
	private function update_order_value( string $input_id, string $value, WC_Order $order ): void {
		$field_id = substr( $input_id, strlen( RegulatoryFields::META_PREFIX ) );
		$field    = $this->regulatory_fields->get_all_fields()[ $field_id ] ?? null;

		if ( null === $field ) {
			return;
		}

		$errors = new WP_Error();
		$values = $this->regulatory_fields->get_valid_values( array( $field_id => array_merge( $field, array( 'required' => false ) ) ), array( $field_id => $value ), $errors );

		if ( $errors->has_errors() ) {
			WC_Admin_Meta_Boxes::add_error( $field['label'] . ': ' . $errors->get_error_message() );
			return;
		}

		// The value was typed but nothing was left once separators such as dots and dashes were removed.
		$is_empty_after_normalizing = '' !== $value && ! isset( $values[ $field_id ] );

		if ( $is_empty_after_normalizing ) {
			WC_Admin_Meta_Boxes::add_error( $field['label'] . ': ' . $this->regulatory_fields->get_format( $field )->get_invalid_message() );
			return;
		}

		if ( isset( $values[ $field_id ] ) ) {
			$order->update_meta_data( $input_id, $values[ $field_id ] );
		} else {
			$order->delete_meta_data( $input_id );
		}
	}
}
