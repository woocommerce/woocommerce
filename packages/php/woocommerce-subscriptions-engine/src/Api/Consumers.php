<?php
/**
 * Consumers - register the extensions that consume the engine.
 *
 * @package Automattic\WooCommerce\SubscriptionsEngine\Api
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsEngine\Api;

use Automattic\WooCommerce\SubscriptionsEngine\Integration\Ownership\ConsumerRegistry;

defined( 'ABSPATH' ) || exit;

/**
 * Public registration facade for consumer extensions.
 *
 * A consumer extension registers its slug on load, identifying itself as an owner of the
 * primitives it drives, with an optional configuration. The due dispatcher only notifies owners
 * that registered a `contract_due_handler`, so the engine stays inert when bundled but unused.
 * Final and static-only.
 */
final class Consumers {

	/**
	 * Register a consumer extension by its slug (1-64 lowercase letters, digits, hyphens or
	 * underscores, as every engine owner slug). An invalid slug, a repeat registration, an unknown key
	 * or a non-callable handler gets `_doing_it_wrong()`: an invalid slug registers nothing, the first
	 * registration is kept and an invalid key is dropped. Register by `init`; a handler registered after
	 * `wp_loaded` schedules the recurring due scan right away.
	 *
	 * @param string               $slug   The consumer extension's slug; matches the `extension_slug`
	 *                                     of its plans and contracts.
	 * @param array<string, mixed> $config Consumer configuration. `contract_due_handler`:
	 *                                     `callable( ContractView $contract, array $context ): void`,
	 *                                     called when a contract is due, with `$context['due_at']`
	 *                                     (UTC) and `$context['lock']` (the dispatcher's
	 *                                     `ContractLock`, operation `engine_due_dispatch`, which
	 *                                     other callers see while the handler runs). The
	 *                                     dispatcher releases the lock when the
	 *                                     handler returns, unless the handler already did, and keeps
	 *                                     it until it expires when the handler throws. A handler
	 *                                     that leaves the contract due (same due moment) is notified
	 *                                     again by a later or overlapping scan; moving or clearing
	 *                                     the due moment stops that.
	 */
	public static function register( string $slug, array $config = array() ): void {
		ConsumerRegistry::register( $slug, $config );
	}

	/**
	 * Remove a consumer registration. A deactivating consumer deregisters itself while its code
	 * is still loaded; when it had a due handler, the due dispatcher re-checks its recurring scan
	 * right away and removes it once no owner has a handler. An unknown slug is a no-op.
	 *
	 * @param string $slug The consumer extension's registered slug.
	 */
	public static function unregister( string $slug ): void {
		ConsumerRegistry::unregister( $slug );
	}
}
