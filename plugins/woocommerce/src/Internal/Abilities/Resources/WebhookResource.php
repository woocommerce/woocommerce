<?php
/**
 * WebhookResource class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Resources;

use Automattic\WooCommerce\Enums\ExtensibleAbilitiesResource;

defined( 'ABSPATH' ) || exit;

/**
 * The `webhook` resource, so validators can refuse a webhook change and save callbacks see it. No ability reads or
 * writes extension fields on webhooks.
 *
 * @internal
 *
 * @since 11.5.0
 */
final class WebhookResource extends WCDataResource {

	/**
	 * Slug of the resource.
	 *
	 * @return ExtensibleAbilitiesResource::*
	 */
	protected static function get_name(): string {
		return ExtensibleAbilitiesResource::WEBHOOK;
	}

	/**
	 * Always `webhook`, because webhooks have no subtypes.
	 *
	 * @param \WC_Webhook $subject The webhook.
	 * @return string
	 */
	public static function get_object_type( $subject ): string {
		unset( $subject );
		return ExtensibleAbilitiesResource::WEBHOOK;
	}

	/**
	 * Drop the cached webhook, the cached searches, and the ID lists that decide which webhooks load on a request.
	 *
	 * @param \WC_Webhook $subject The webhook.
	 * @param int         $id      The webhook ID.
	 * @return void
	 */
	public static function clean_cache( $subject, int $id ): void {
		unset( $subject );
		wp_cache_delete( $id, 'webhooks' );
		\WC_Cache_Helper::invalidate_cache_group( 'webhooks' );

		delete_transient( 'woocommerce_webhook_ids' );
		foreach ( array_keys( wc_get_webhook_statuses() ) as $status ) {
			delete_transient( 'woocommerce_webhook_ids_status_' . $status );
		}
	}
}
