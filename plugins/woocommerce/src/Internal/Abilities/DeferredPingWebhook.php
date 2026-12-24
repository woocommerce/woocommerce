<?php
/**
 * DeferredPingWebhook class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities;

defined( 'ABSPATH' ) || exit;

/**
 * A webhook that holds back its ping until the save is final. The webhook data store pings the delivery URL during
 * the save, which would keep the database transaction open for the whole HTTP request, and would reach the URL even
 * when the save is rolled back.
 *
 * @internal
 *
 * @since 11.5.0
 */
final class DeferredPingWebhook extends \WC_Webhook {

	/**
	 * Whether the save asked for a ping.
	 *
	 * @var bool
	 */
	private bool $ping_requested = false;

	/**
	 * Remember the ping instead of sending it.
	 *
	 * @since 11.5.0
	 *
	 * @return bool
	 */
	public function deliver_ping() {
		$this->ping_requested = true;
		return true;
	}

	/**
	 * Whether the save asked for a ping. The caller sends it on a freshly loaded webhook, because a ping saves the
	 * whole object and would overwrite what an extension stored during the save.
	 *
	 * @since 11.5.0
	 *
	 * @return bool
	 */
	public function is_ping_requested(): bool {
		return $this->ping_requested;
	}
}
