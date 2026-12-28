<?php
/**
 * Webhook ability trait file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain\Traits;

use Automattic\WooCommerce\Internal\Abilities\DeferredPingWebhook;
use Automattic\WooCommerce\Internal\Abilities\Resources\WebhookResource;

defined( 'ABSPATH' ) || exit;

/**
 * Schemas, formatting and checks of the webhook abilities. The secret is never part of a response.
 */
trait WebhookAbilityTrait {

	/**
	 * Get the error for a webhook ID that does not exist.
	 *
	 * @return \WP_Error
	 */
	protected static function get_webhook_not_found_error(): \WP_Error {
		return new \WP_Error( 'woocommerce_webhook_not_found', __( 'Webhook not found.', 'woocommerce' ), array( 'status' => 404 ) );
	}

	/**
	 * Format a webhook for an ability response.
	 *
	 * @param \WC_Webhook $webhook Webhook to format.
	 * @return array
	 */
	protected static function format_webhook_for_response( \WC_Webhook $webhook ): array {
		return array_filter(
			array(
				'id'            => $webhook->get_id(),
				'name'          => (string) $webhook->get_name(),
				'status'        => (string) $webhook->get_status(),
				'topic'         => (string) $webhook->get_topic(),
				'delivery_url'  => (string) $webhook->get_delivery_url(),
				'failure_count' => (int) $webhook->get_failure_count(),
				'date_created'  => self::format_date_for_response( $webhook->get_date_created() ),
				'date_modified' => self::format_date_for_response( $webhook->get_date_modified() ),
			),
			static fn( $value ): bool => null !== $value
		);
	}

	/**
	 * Get the output schema of a webhook.
	 *
	 * @return array
	 */
	protected static function get_webhook_output_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'id'            => array( 'type' => 'integer' ),
				'name'          => array( 'type' => 'string' ),
				'status'        => array(
					'type'        => 'string',
					'description' => __( 'An active webhook sends data. A paused one was stopped by the merchant. A disabled one was stopped by the merchant, or by WooCommerce after repeated failed deliveries.', 'woocommerce' ),
				),
				'topic'         => array(
					'type'        => 'string',
					'description' => __( 'The event that sends data, such as order.created.', 'woocommerce' ),
				),
				'delivery_url'  => array(
					'type'        => 'string',
					'description' => __( 'The URL that receives the data.', 'woocommerce' ),
				),
				'failure_count' => array(
					'type'        => 'integer',
					'description' => __( 'Failed deliveries since the last successful one, not counting the one that disabled the webhook. Neither a new delivery URL, reactivating, nor a successful test request resets it, so a repaired webhook keeps its count until the next successful delivery.', 'woocommerce' ),
				),
				'date_created'  => array(
					'type'   => 'string',
					'format' => 'date-time',
				),
				'date_modified' => array(
					'type'   => 'string',
					'format' => 'date-time',
				),
			),
			'additionalProperties' => false,
		);
	}

	/**
	 * Get the output schema of the ping error.
	 *
	 * @return array
	 */
	protected static function get_ping_error_schema(): array {
		return array(
			'type'        => 'string',
			'description' => __( 'Why the test request to the delivery URL failed. The webhook is saved anyway. Left out when the request succeeded or none was sent.', 'woocommerce' ),
		);
	}

	/**
	 * Get the input schema of the fields that create and update share.
	 *
	 * @return array
	 */
	protected static function get_webhook_write_properties(): array {
		return array(
			'name'         => array(
				'type'        => 'string',
				'description' => __( 'Webhook name, shown only to the store team. Up to 200 characters.', 'woocommerce' ),
				'minLength'   => 1,
				'maxLength'   => 200,
			),
			'topic'        => array(
				'type'        => 'string',
				'description' => __( 'The event that sends data: a resource (order, product, customer or coupon) and an event (created, updated or deleted), such as order.created. Products, orders and coupons also have restored. Up to 200 characters.', 'woocommerce' ),
				'minLength'   => 1,
				'maxLength'   => 200,
			),
			'delivery_url' => array(
				'type'        => 'string',
				'format'      => 'uri',
				'description' => __( 'The URL that receives the data. It must start with https://. Up to 2048 characters.', 'woocommerce' ),
				'minLength'   => 1,
				'maxLength'   => 2048,
			),
			'secret'       => array(
				'type'        => 'string',
				'description' => __( 'Secret that signs each delivery. It is never returned. Up to 200 characters.', 'woocommerce' ),
				'minLength'   => 1,
				'maxLength'   => 200,
			),
		);
	}

	/**
	 * Get the input schema of the flag that confirms where data goes.
	 *
	 * @return array
	 */
	protected static function get_confirm_delivery_schema(): array {
		return array(
			'type'        => 'boolean',
			'description' => __( 'Set to true only after the merchant saw the topic and the full delivery URL and agreed to send data there.', 'woocommerce' ),
			'default'     => false,
		);
	}

	/**
	 * Clean a webhook name.
	 *
	 * @param string $name Name from the input.
	 * @return string|\WP_Error
	 */
	protected static function prepare_webhook_name( string $name ) {
		$name = sanitize_text_field( $name );
		if ( '' === $name ) {
			return new \WP_Error( 'woocommerce_webhook_invalid_name', __( 'The webhook name must contain visible text.', 'woocommerce' ), array( 'status' => 400 ) );
		}
		return $name;
	}

	/**
	 * Check a topic. Topics that listen to any WooCommerce action are refused, because the data they send cannot be
	 * described to the merchant who has to agree to it.
	 *
	 * @param string $topic Topic from the input.
	 * @return string|\WP_Error
	 */
	protected static function prepare_webhook_topic( string $topic ) {
		$topic = strtolower( $topic );

		if ( 0 === strpos( $topic, 'action.' ) ) {
			return new \WP_Error( 'woocommerce_webhook_topic_not_supported', __( 'Topics that listen to a WooCommerce action can only be set in the webhook settings.', 'woocommerce' ), array( 'status' => 400 ) );
		}
		if ( ! wc_is_webhook_valid_topic( $topic ) ) {
			return new \WP_Error(
				'woocommerce_webhook_invalid_topic',
				sprintf(
					/* translators: %s: comma-separated list of topics. */
					__( 'The webhook topic is not valid. Valid topics include: %s.', 'woocommerce' ),
					implode( ', ', array_keys( array_filter( \WC_Webhook::get_default_topic_hooks() ) ) )
				),
				array( 'status' => 400 )
			);
		}
		return $topic;
	}

	/**
	 * Check a delivery URL. Unlike the REST API, plain HTTP is refused, because deliveries carry customer data.
	 *
	 * @param string $url URL from the input.
	 * @return string|\WP_Error
	 */
	protected static function prepare_webhook_delivery_url( string $url ) {
		$url = esc_url_raw( $url, array( 'https' ) );
		if ( 0 !== strpos( $url, 'https://' ) || ! wc_is_valid_url( $url ) ) {
			return new \WP_Error( 'woocommerce_webhook_invalid_delivery_url', __( 'The delivery URL must be a valid URL that starts with https://.', 'woocommerce' ), array( 'status' => 400 ) );
		}
		return $url;
	}

	/**
	 * Get the error that asks for the merchant's agreement before data goes to a URL.
	 *
	 * @param string $topic Topic the webhook would have.
	 * @param string $url   Delivery URL the webhook would have.
	 * @return \WP_Error
	 */
	protected static function get_confirmation_error( string $topic, string $url ): \WP_Error {
		return new \WP_Error(
			'woocommerce_ability_confirmation_required',
			sprintf(
				/* translators: 1: webhook topic, such as order.created, 2: delivery URL. */
				__( 'Nothing was saved. This webhook would send store data to %2$s each time %1$s happens.', 'woocommerce' ),
				$topic,
				$url
			) . ' ' . __( 'Show the merchant the topic and the full delivery URL and ask them to agree, then send the call again with confirm_delivery set to true.', 'woocommerce' ),
			array(
				'status'       => 409,
				'topic'        => $topic,
				'delivery_url' => $url,
			)
		);
	}

	/**
	 * Clear the caches again and send the ping. A request that ran during the transaction can have cached the ID
	 * lists from before the commit, and those decide which webhooks fire.
	 *
	 * @param DeferredPingWebhook $webhook Saved webhook.
	 * @return string|null Why the ping failed, or null.
	 */
	protected static function finish_webhook_save( DeferredPingWebhook $webhook ): ?string {
		WebhookResource::clean_cache( $webhook, $webhook->get_id() );
		$saved = $webhook->is_ping_requested() ? wc_get_webhook( $webhook->get_id() ) : null;
		$ping  = $saved ? $saved->deliver_ping() : null;

		return is_wp_error( $ping ) ? $ping->get_error_message() : null;
	}

	/**
	 * Get the stored webhook in the form of the response.
	 *
	 * @param int $id Webhook ID.
	 * @return array|\WP_Error
	 */
	protected static function get_webhook_response( int $id ) {
		$webhook = wc_get_webhook( $id );

		return $webhook ? self::format_webhook_for_response( $webhook ) : self::get_webhook_not_found_error();
	}
}
