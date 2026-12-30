<?php
/**
 * ConsumerRegistry - the set of extensions consuming engine functionality.
 *
 * Holds the registrations made through the public `Api\Consumers` facade, which validates them.
 * Static (not instance state) because registration is a load-time, by-class-name call.
 *
 * @package Automattic\WooCommerce\SubscriptionsEngine\Integration\Ownership
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsEngine\Integration\Ownership;

use Automattic\WooCommerce\SubscriptionsEngine\Integration\Dispatch\DueDispatcher;

defined( 'ABSPATH' ) || exit;

/**
 * Registry of the extensions consuming engine functionality.
 *
 * @internal Written through {@see \Automattic\WooCommerce\SubscriptionsEngine\Api\Consumers} only, which validates
 *           every registration. Not part of the public API.
 */
final class ConsumerRegistry {

	/**
	 * Registered consumers keyed by slug, each with its validated configuration.
	 *
	 * @var array<string, array{contract_due_handler?: callable}>
	 */
	private static $consumers = array();

	/**
	 * Store a validated registration. A due handler added after `wp_loaded` schedules the
	 * recurring due scan right away.
	 *
	 * @param string                                 $extension_slug The consumer extension's slug.
	 * @param array{contract_due_handler?: callable} $registration   Validated configuration.
	 */
	public static function add( string $extension_slug, array $registration ): void {
		self::$consumers[ $extension_slug ] = $registration;

		if ( isset( $registration['contract_due_handler'] ) && did_action( 'wp_loaded' ) ) {
			DueDispatcher::ensure_scheduled();
		}
	}

	/**
	 * Whether the extension is registered.
	 *
	 * @param string $extension_slug The consumer extension's slug.
	 */
	public static function has( string $extension_slug ): bool {
		return isset( self::$consumers[ $extension_slug ] );
	}

	/**
	 * Remove a registration. When it had a due handler, the due dispatcher re-checks its recurring
	 * scan right away. An unknown slug is a no-op.
	 *
	 * @param string $extension_slug The consumer extension's registered slug.
	 */
	public static function remove( string $extension_slug ): void {
		$had_handler = isset( self::$consumers[ $extension_slug ]['contract_due_handler'] );
		unset( self::$consumers[ $extension_slug ] );

		if ( $had_handler ) {
			DueDispatcher::ensure_scheduled();
		}
	}

	/**
	 * The contract due handler a consumer registered, or null when it has none or is not registered.
	 *
	 * @param string $extension_slug The consumer extension's registered slug.
	 */
	public static function get_contract_due_handler( string $extension_slug ): ?callable {
		return self::$consumers[ $extension_slug ]['contract_due_handler'] ?? null;
	}

	/**
	 * The slugs of the consumers that registered a contract due handler (order not significant).
	 *
	 * @return array<int, string>
	 */
	public static function get_slugs_with_contract_due_handler(): array {
		$slugs = array();
		foreach ( self::$consumers as $extension_slug => $registration ) {
			if ( isset( $registration['contract_due_handler'] ) ) {
				$slugs[] = (string) $extension_slug;
			}
		}

		return $slugs;
	}

	/**
	 * Clear every registration.
	 *
	 * @internal Public only so test setUp can isolate per-test state. Not part
	 *           of the consumer API.
	 */
	public static function reset(): void {
		self::$consumers = array();
	}
}
