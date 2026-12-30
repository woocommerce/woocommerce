<?php
/**
 * Consumers - register the extensions that consume the engine.
 *
 * @package Automattic\WooCommerce\SubscriptionsEngine\Api
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsEngine\Api;

use Automattic\WooCommerce\SubscriptionsEngine\Core\Support\ArgumentValidator;
use Automattic\WooCommerce\SubscriptionsEngine\Integration\Ownership\ConsumerRegistry;
use Automattic\WooCommerce\SubscriptionsEngine\Integration\Support\ArgumentFilter;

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
	 * Keys accepted by {@see self::register()}, as a key map.
	 *
	 * @var array<string, true>
	 */
	private const CONFIG_KEYS = array(
		'contract_due_handler' => true,
	);

	/**
	 * Register a consumer extension. Register by `init`; a handler registered after `wp_loaded`
	 * schedules the recurring due scan right away. An invalid slug or a repeat registration raises
	 * a `_doing_it_wrong()` notice and registers nothing (the first registration is kept); an
	 * unknown key or a non-callable handler raises a notice and is dropped, the slug still registers.
	 *
	 * @param string               $extension_slug The consumer extension's slug (1-64 of `[a-z0-9_-]`); matches the
	 *                                             `extension_slug` of its plans and contracts.
	 * @param array<string, mixed> $config         `contract_due_handler`: `callable( ContractView $contract, array $context ): void`,
	 *                                             called when a contract is due with `$context['due_at']` (UTC) and
	 *                                             `$context['lock']`, the dispatcher's `ContractLock` (operation
	 *                                             `engine_due_dispatch`). The dispatcher releases the lock when the
	 *                                             handler returns, unless the handler already did, and keeps it until
	 *                                             it expires when the handler throws; see
	 *                                             {@see \Automattic\WooCommerce\SubscriptionsEngine\Integration\Dispatch\DueDispatcher::run_batch()}.
	 */
	public static function register( string $extension_slug, array $config = array() ): void {
		if ( ! ArgumentValidator::is_slug( $extension_slug ) ) {
			self::reject( __METHOD__, sprintf( 'Consumer slug "%s" must be 1-64 lowercase letters, digits, hyphens or underscores; nothing is registered.', $extension_slug ) );
			return;
		}

		if ( ConsumerRegistry::has( $extension_slug ) ) {
			self::reject( __METHOD__, sprintf( 'Consumer "%s" is already registered; the first registration is kept.', $extension_slug ) );
			return;
		}

		$filtered_config = ArgumentFilter::filter_known_keys( __METHOD__, $config, self::CONFIG_KEYS );
		$registration    = array();

		if ( array_key_exists( 'contract_due_handler', $filtered_config ) ) {
			$handler = $filtered_config['contract_due_handler'];
			if ( is_callable( $handler ) ) {
				$registration['contract_due_handler'] = $handler;
			} else {
				self::reject( __METHOD__, sprintf( 'The "contract_due_handler" of consumer "%s" must be callable; it is ignored.', $extension_slug ) );
			}
		}

		ConsumerRegistry::add( $extension_slug, $registration );
	}

	/**
	 * Remove a consumer registration. A deactivating consumer deregisters itself while its code
	 * is still loaded; when it had a due handler, the due dispatcher re-checks its recurring scan
	 * right away and removes it once no owner has a handler. An unknown slug is a no-op; an
	 * invalid one raises a `_doing_it_wrong()` notice.
	 *
	 * @param string $extension_slug The consumer extension's registered slug.
	 */
	public static function unregister( string $extension_slug ): void {
		if ( ! ArgumentValidator::is_slug( $extension_slug ) ) {
			self::reject( __METHOD__, sprintf( 'Consumer slug "%s" must be 1-64 lowercase letters, digits, hyphens or underscores; nothing is registered under it.', $extension_slug ) );
			return;
		}

		ConsumerRegistry::remove( $extension_slug );
	}

	/**
	 * Raise the `_doing_it_wrong()` notice for an invalid call.
	 *
	 * @param string $method  The facade method called.
	 * @param string $message What is wrong.
	 */
	private static function reject( string $method, string $message ): void {
		_doing_it_wrong( esc_html( $method ), esc_html( $message ), '0.0.1' );
	}
}
