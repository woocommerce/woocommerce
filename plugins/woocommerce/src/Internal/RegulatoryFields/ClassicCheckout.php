<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\RegulatoryFields;

use Automattic\WooCommerce\Internal\RegisterHooksInterface;
use WC_Order;
use WP_Error;

/**
 * Collects regulatory fields on the shortcode checkout.
 *
 * @internal Just for internal use.
 *
 * @since 11.5.0
 */
class ClassicCheckout implements RegisterHooksInterface {

	/**
	 * Prefix of a field's input name and element ID in the checkout form.
	 */
	private const INPUT_PREFIX = 'regulatory_';

	/**
	 * Key the submitted values are kept under in the posted checkout data.
	 */
	private const POSTED_DATA_KEY = 'regulatory_fields';

	/**
	 * CSS class of the element that wraps the fields. The checkout script replaces this element when the address changes.
	 */
	private const WRAPPER_CLASS = 'woocommerce-regulatory-fields';

	/**
	 * Priority on the shipping column's action: after the shipping form and the order notes (10).
	 */
	private const RENDER_PRIORITY = 20;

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
		add_action( 'woocommerce_checkout_shipping', array( $this, 'handle_woocommerce_checkout_shipping' ), self::RENDER_PRIORITY );
		add_filter( 'woocommerce_update_order_review_fragments', array( $this, 'handle_woocommerce_update_order_review_fragments' ) );
		add_filter( 'woocommerce_checkout_posted_data', array( $this, 'handle_woocommerce_checkout_posted_data' ) );
		add_action( 'woocommerce_after_checkout_validation', array( $this, 'handle_woocommerce_after_checkout_validation' ), 10, 2 );
		add_action( 'woocommerce_checkout_create_order', array( $this, 'handle_woocommerce_checkout_create_order' ), 10, 2 );
	}

	/**
	 * Output the fields below the shipping form and the order notes, inside the customer details column.
	 *
	 * @internal
	 */
	public function handle_woocommerce_checkout_shipping(): void {
		// Posted values refill the form after a checkout post fails without JavaScript, like WC_Checkout::get_value() does for core fields.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only re-renders the form; WC_Checkout::process_checkout() verifies the nonce before saving anything.
		$form_data = wp_unslash( $_POST );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from woocommerce_form_field(), which escapes its output.
		echo $this->get_fields_html( is_array( $form_data ) ? $form_data : array() );
	}

	/**
	 * Re-render the fields when the checkout refreshes after an address or shipping method change.
	 *
	 * @internal
	 *
	 * @param mixed $fragments HTML fragments keyed by the selector each one replaces.
	 * @return mixed
	 */
	public function handle_woocommerce_update_order_review_fragments( $fragments ) {
		if ( ! is_array( $fragments ) ) {
			return $fragments;
		}

		// Rendered without the typed values: the checkout script only replaces a fragment whose HTML changed, so the input
		// the shopper is typing in keeps its value and focus until the fields themselves change.
		$fragments[ '.' . self::WRAPPER_CLASS ] = $this->get_fields_html( array() );

		return $fragments;
	}

	/**
	 * Add the submitted values to the posted checkout data.
	 *
	 * The posted data is left as it is when the form has no regulatory field input.
	 *
	 * @internal
	 *
	 * @param mixed $data Posted checkout data.
	 * @return mixed
	 */
	public function handle_woocommerce_checkout_posted_data( $data ) {
		if ( ! is_array( $data ) ) {
			return $data;
		}

		$submitted_values = array();

		foreach ( array_keys( $this->regulatory_fields->get_all_fields() ) as $field_id ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked by WC_Checkout::process_checkout() before the posted data is read.
			if ( ! isset( $_POST[ self::INPUT_PREFIX . $field_id ] ) ) {
				continue;
			}

			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked by WC_Checkout::process_checkout() before the posted data is read.
			$value = wc_clean( wp_unslash( $_POST[ self::INPUT_PREFIX . $field_id ] ) );

			$submitted_values[ $field_id ] = is_string( $value ) ? $value : '';
		}

		if ( ! empty( $submitted_values ) ) {
			$data[ self::POSTED_DATA_KEY ] = $submitted_values;
		}

		return $data;
	}

	/**
	 * Check the submitted values for the fields that apply to the cart.
	 *
	 * @internal
	 *
	 * @param mixed $data   Posted checkout data.
	 * @param mixed $errors Validation errors.
	 */
	public function handle_woocommerce_after_checkout_validation( $data, $errors ): void {
		if ( ! is_array( $data ) || ! $errors instanceof WP_Error ) {
			return;
		}

		$field_errors = new WP_Error();
		$this->regulatory_fields->get_valid_values( $this->regulatory_fields->get_fields_for_cart(), $data[ self::POSTED_DATA_KEY ] ?? array(), $field_errors );

		foreach ( $field_errors->get_error_codes() as $field_id ) {
			$errors->add( self::INPUT_PREFIX . $field_id, $field_errors->get_error_message( $field_id ), array( 'id' => self::INPUT_PREFIX . $field_id ) );
		}
	}

	/**
	 * Store the submitted values on the order being created.
	 *
	 * @internal
	 *
	 * @param mixed $order Order being created.
	 * @param mixed $data  Posted checkout data.
	 */
	public function handle_woocommerce_checkout_create_order( $order, $data ): void {
		if ( ! $order instanceof WC_Order || ! is_array( $data ) ) {
			return;
		}

		$values = $this->regulatory_fields->get_valid_values( $this->regulatory_fields->get_fields_for_cart(), $data[ self::POSTED_DATA_KEY ] ?? array(), new WP_Error() );

		$this->regulatory_fields->set_order_values( $order, $values );

		// The block checkout keeps typed values in the session. Forget them here too, for a shopper who used both checkouts.
		$this->regulatory_fields->set_session_values( array() );
	}

	/**
	 * Build the wrapper element and the fields that apply to the cart.
	 *
	 * The wrapper is always present, so the checkout script has an element to replace once fields start to apply.
	 *
	 * @param array<string|int, mixed> $form_data Checkout form values, used to keep what the shopper already typed.
	 * @return string
	 */
	private function get_fields_html( array $form_data ): string {
		$html = '';

		foreach ( $this->regulatory_fields->get_fields_for_cart() as $field_id => $field ) {
			$value = $form_data[ self::INPUT_PREFIX . $field_id ] ?? '';

			$html .= woocommerce_form_field(
				self::INPUT_PREFIX . $field_id,
				array(
					'type'     => 'text',
					'label'    => $field['label'],
					'required' => $field['required'],
					'class'    => array( 'form-row-wide' ),
					'return'   => true,
				),
				is_string( $value ) ? sanitize_text_field( $value ) : ''
			);
		}

		if ( '' !== $html ) {
			$html = '<h3>' . esc_html__( 'Identification details', 'woocommerce' ) . '</h3>'
				. '<div class="' . esc_attr( self::WRAPPER_CLASS ) . '__field-wrapper">' . $html . '</div>';
		}

		return '<div class="' . esc_attr( self::WRAPPER_CLASS ) . '">' . $html . '</div>';
	}
}
