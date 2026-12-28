<?php
/**
 * Payment gateway ability trait file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain\Traits;

defined( 'ABSPATH' ) || exit;

/**
 * Gateway output built from public properties only. Gateway settings hold API
 * keys and passwords, so only the saved title, description and instructions are read.
 */
trait PaymentGatewayAbilityTrait {

	/**
	 * Gateway response item; `$order` is its 0-based position at checkout.
	 *
	 * @param \WC_Payment_Gateway $gateway Gateway.
	 * @param int                 $order   Checkout position.
	 * @return array
	 */
	protected static function format_payment_gateway_for_response( \WC_Payment_Gateway $gateway, int $order ): array {
		// The description getter runs checkout filters that may expect a cart.
		$item = array(
			'id'           => (string) $gateway->id,
			'title'        => self::get_payment_gateway_title( $gateway ),
			'method_title' => (string) $gateway->get_method_title(),
			'description'  => (string) ( $gateway->description ? $gateway->description : $gateway->get_option( 'description' ) ),
			'enabled'      => 'yes' === $gateway->enabled,
			'order'        => $order,
		);

		if ( self::has_text_setting( $gateway, 'instructions' ) ) {
			$item['instructions'] = (string) $gateway->get_option( 'instructions' );
		}

		return $item;
	}

	/**
	 * Whether merchants can edit this text on the gateway's settings screen. Section headings are
	 * fields too, so a matching key alone is not enough.
	 *
	 * @since 11.5.0
	 *
	 * @param \WC_Payment_Gateway $gateway Gateway.
	 * @param string              $key     Setting key.
	 * @return bool
	 */
	protected static function has_text_setting( \WC_Payment_Gateway $gateway, string $key ): bool {
		$field = $gateway->get_form_fields()[ $key ] ?? null;

		return is_array( $field ) && in_array( $gateway->get_field_type( $field ), array( 'text', 'safe_text', 'textarea' ), true );
	}

	/**
	 * Saved title of a gateway. The title getter runs a checkout filter that may expect a cart.
	 *
	 * @since 11.5.0
	 *
	 * @param \WC_Payment_Gateway $gateway Gateway.
	 * @return string
	 */
	protected static function get_payment_gateway_title( \WC_Payment_Gateway $gateway ): string {
		return (string) ( $gateway->title ? $gateway->title : $gateway->get_option( 'title' ) );
	}

	/**
	 * Closed item shape, so no settings field can be added to the output.
	 *
	 * @return array
	 */
	protected static function get_payment_gateway_item_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'id'           => array( 'type' => 'string' ),
				'title'        => array(
					'type'        => 'string',
					'description' => __( 'Title shown to customers at checkout. Can be empty.', 'woocommerce' ),
				),
				'method_title' => array(
					'type'        => 'string',
					'description' => __( 'Name of the payment method or provider.', 'woocommerce' ),
				),
				'description'  => array(
					'type'        => 'string',
					'description' => __( 'Description shown to customers at checkout. Can be empty.', 'woocommerce' ),
				),
				'instructions' => array(
					'type'        => 'string',
					'description' => __( 'Instructions shown to customers after they place an order, on the order confirmation page and in emails. Can be empty. Omitted when the gateway has no instructions setting.', 'woocommerce' ),
				),
				'enabled'      => array( 'type' => 'boolean' ),
				'order'        => array(
					'type'        => 'integer',
					'description' => __( 'Position in the checkout order, starting at 0.', 'woocommerce' ),
				),
			),
			'additionalProperties' => false,
		);
	}

	/**
	 * Unknown-gateway error shared by the gateway abilities.
	 *
	 * @return \WP_Error
	 */
	protected static function payment_gateway_not_found(): \WP_Error {
		return new \WP_Error(
			'woocommerce_payment_gateway_not_found',
			__( 'Payment gateway not found. Use the woocommerce/payment-gateways-query ability to list gateway IDs.', 'woocommerce' ),
			array( 'status' => 404 )
		);
	}
}
