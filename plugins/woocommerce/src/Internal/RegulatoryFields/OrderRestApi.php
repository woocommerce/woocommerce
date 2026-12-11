<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\RegulatoryFields;

use Automattic\WooCommerce\Internal\RegisterHooksInterface;
use WC_Order;
use WP_Error;
use WP_REST_Request;

/**
 * Checks regulatory field values written through the REST API orders endpoint before the order is saved.
 *
 * A value can arrive in the `regulatory_fields` property or as the field's meta key in `meta_data`.
 * A request that sends neither is left alone, so a value is never required.
 *
 * @internal Just for internal use.
 *
 * @since 11.5.0
 */
class OrderRestApi implements RegisterHooksInterface {

	/**
	 * Error code of a request rejected because of a regulatory field. The Store API uses the same code.
	 */
	private const ERROR_CODE = 'woocommerce_rest_invalid_regulatory_field';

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
		add_filter( 'woocommerce_rest_pre_insert_shop_order_object', array( $this, 'handle_woocommerce_rest_pre_insert_shop_order_object' ), 10, 3 );
	}

	/**
	 * Check the regulatory field values a request sends, and store them normalized on the order.
	 *
	 * An empty value clears the field. A value equal to the stored one is accepted as it is, so a client
	 * that reads an order and sends its meta back is not rejected.
	 *
	 * @internal
	 *
	 * @param mixed $order    Order about to be saved, or an error from an earlier callback.
	 * @param mixed $request  Request the order was built from.
	 * @param mixed $creating Whether the order is being created.
	 * @return mixed The order, or a WP_Error when a value is not valid.
	 */
	public function handle_woocommerce_rest_pre_insert_shop_order_object( $order, $request = null, $creating = false ) {
		if ( ! $order instanceof WC_Order || ! $request instanceof WP_REST_Request ) {
			return $order;
		}

		$submitted_values = $this->get_submitted_values( $request );

		if ( $submitted_values instanceof WP_Error ) {
			return $submitted_values;
		}

		if ( empty( $submitted_values ) ) {
			return $order;
		}

		$all_fields    = $this->regulatory_fields->get_all_fields();
		$stored_values = $creating ? array() : $this->get_stored_values( $order );

		foreach ( $submitted_values as $field_id => $submitted_value ) {
			$meta_key     = RegulatoryFields::META_PREFIX . $field_id;
			$is_unchanged = isset( $stored_values[ $field_id ] ) && $stored_values[ $field_id ] === $submitted_value;

			if ( $is_unchanged ) {
				// `meta_data` is written to the order before this filter runs, so a different value sent there for the same field is replaced.
				$order->update_meta_data( $meta_key, $submitted_value );
				continue;
			}

			$errors       = new WP_Error();
			$valid_values = $this->regulatory_fields->get_valid_values(
				array( $field_id => array_merge( $all_fields[ $field_id ], array( 'required' => false ) ) ),
				array( $field_id => $submitted_value ),
				$errors
			);

			if ( $errors->has_errors() ) {
				return $this->get_error( $errors->get_error_message(), $field_id );
			}

			// The value was sent but nothing was left once separators such as dots and dashes were removed.
			$is_empty_after_normalizing = '' !== trim( $submitted_value ) && ! isset( $valid_values[ $field_id ] );

			if ( $is_empty_after_normalizing ) {
				return $this->get_error( $this->regulatory_fields->get_format( $all_fields[ $field_id ] )->get_invalid_message(), $field_id );
			}

			if ( isset( $valid_values[ $field_id ] ) ) {
				$order->update_meta_data( $meta_key, $valid_values[ $field_id ] );
			} else {
				$order->delete_meta_data( $meta_key );
			}
		}

		return $order;
	}

	/**
	 * Get the regulatory field values a request sends, from `meta_data` and from the `regulatory_fields` property.
	 *
	 * The property wins when both hold a value for the same field.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return array<string, string>|WP_Error Submitted values keyed by field ID, or an error for a value that can't be read.
	 */
	private function get_submitted_values( WP_REST_Request $request ) {
		$all_fields = $this->regulatory_fields->get_all_fields();
		$raw_values = array();

		$meta_data = $request->get_param( 'meta_data' );
		foreach ( is_array( $meta_data ) ? $meta_data : array() as $meta ) {
			$meta_key = is_array( $meta ) && is_string( $meta['key'] ?? null ) ? $meta['key'] : '';
			$field_id = 0 === strpos( $meta_key, RegulatoryFields::META_PREFIX ) ? substr( $meta_key, strlen( RegulatoryFields::META_PREFIX ) ) : '';

			if ( isset( $all_fields[ $field_id ] ) ) {
				$raw_values[ $field_id ] = $meta['value'] ?? '';
			}
		}

		$property = $request->get_param( 'regulatory_fields' );
		foreach ( is_array( $property ) ? $property : array() as $field_id => $value ) {
			if ( ! isset( $all_fields[ $field_id ] ) ) {
				/* translators: %s: field ID sent in the request, such as br_tax_id. */
				return $this->get_error( sprintf( __( '%s is not a regulatory field.', 'woocommerce' ), $field_id ), (string) $field_id );
			}

			$raw_values[ $field_id ] = $value;
		}

		$submitted_values = array();
		foreach ( $raw_values as $field_id => $value ) {
			if ( null !== $value && ! is_scalar( $value ) ) {
				return $this->get_error( $this->regulatory_fields->get_format( $all_fields[ $field_id ] )->get_invalid_message(), $field_id );
			}

			$submitted_values[ $field_id ] = (string) $value;
		}

		return $submitted_values;
	}

	/**
	 * Get the values the order has in the database, before the request's changes.
	 *
	 * @param WC_Order $order Order being updated.
	 * @return array<string, string> Values keyed by field ID.
	 */
	private function get_stored_values( WC_Order $order ): array {
		$stored_order = wc_get_order( $order->get_id() );

		return $stored_order instanceof WC_Order ? $this->regulatory_fields->get_order_values( $stored_order ) : array();
	}

	/**
	 * Build the error a rejected request gets.
	 *
	 * @param string $message  Message for the client.
	 * @param string $field_id ID of the field the error is about.
	 * @return WP_Error
	 */
	private function get_error( string $message, string $field_id ): WP_Error {
		return new WP_Error(
			self::ERROR_CODE,
			$message,
			array(
				'status' => 400,
				'field'  => $field_id,
			)
		);
	}
}
