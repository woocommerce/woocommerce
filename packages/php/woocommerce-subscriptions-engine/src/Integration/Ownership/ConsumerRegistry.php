<?php
/**
 * ConsumerRegistry - the set of extensions consuming engine functionality.
 *
 * Holds the registrations made through the public {@see Consumers} facade. The due
 * dispatcher only notifies owners that registered a `contract_due_handler`, so the
 * engine stays inert when bundled but unused.
 *
 * Static (not instance state) because registration is a load-time, by-class-name call.
 *
 * @package Automattic\WooCommerce\SubscriptionsEngine\Integration\Ownership
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsEngine\Integration\Ownership;

use Automattic\WooCommerce\SubscriptionsEngine\Api\Consumers;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Support\ArgumentValidator;
use Automattic\WooCommerce\SubscriptionsEngine\Integration\Dispatch\DueDispatcher;
use Automattic\WooCommerce\SubscriptionsEngine\Integration\Support\ArgumentFilter;

defined( 'ABSPATH' ) || exit;

/**
 * Registry of the extensions consuming engine functionality.
 *
 * @internal Engine implementation detail, not part of the public API. Extensions register
 *           and deregister through {@see Consumers}.
 */
final class ConsumerRegistry {

	/**
	 * Configuration keys a consumer may register.
	 */
	private const CONFIG_KEYS = array(
		'contract_due_handler' => true,
	);

	/**
	 * Registered consumers keyed by slug, each with its validated configuration.
	 *
	 * @var array<string, array{contract_due_handler?: callable}>
	 */
	private static $consumers = array();

	/**
	 * Register a consumer extension. The contract is documented on {@see Consumers::register()}.
	 *
	 * @param string               $slug   The consumer extension's slug.
	 * @param array<string, mixed> $config Consumer configuration.
	 */
	public static function register( string $slug, array $config = array() ): void {
		if ( ! ArgumentValidator::is_slug( $slug ) ) {
			self::reject( sprintf( 'Consumer slug "%s" must be 1-64 lowercase letters, digits, hyphens or underscores; nothing is registered.', $slug ) );
			return;
		}

		if ( isset( self::$consumers[ $slug ] ) ) {
			self::reject( sprintf( 'Consumer "%s" is already registered; the first registration is kept.', $slug ) );
			return;
		}

		$filtered_config = ArgumentFilter::filter_known_keys( Consumers::class . '::register', $config, self::CONFIG_KEYS );
		$registration    = array();

		if ( array_key_exists( 'contract_due_handler', $filtered_config ) ) {
			$handler = $filtered_config['contract_due_handler'];
			if ( is_callable( $handler ) ) {
				$registration['contract_due_handler'] = $handler;
			} else {
				self::reject( sprintf( 'The "contract_due_handler" of consumer "%s" must be callable; it is ignored.', $slug ) );
			}
		}

		self::$consumers[ $slug ] = $registration;

		if ( isset( $registration['contract_due_handler'] ) && did_action( 'wp_loaded' ) ) {
			DueDispatcher::ensure_scheduled();
		}
	}

	/**
	 * Remove a consumer registration. The contract is documented on {@see Consumers::unregister()}.
	 *
	 * @param string $slug The consumer extension's registered slug.
	 */
	public static function unregister( string $slug ): void {
		$had_handler = isset( self::$consumers[ $slug ]['contract_due_handler'] );
		unset( self::$consumers[ $slug ] );

		if ( $had_handler ) {
			DueDispatcher::ensure_scheduled();
		}
	}

	/**
	 * The contract due handler a consumer registered, or null when it has none or is not registered.
	 *
	 * @param string $slug The consumer extension's registered slug.
	 */
	public static function get_contract_due_handler( string $slug ): ?callable {
		return self::$consumers[ $slug ]['contract_due_handler'] ?? null;
	}

	/**
	 * The slugs of the consumers that registered a contract due handler (order not significant).
	 *
	 * @return array<int, string>
	 */
	public static function get_slugs_with_contract_due_handler(): array {
		$slugs = array();
		foreach ( self::$consumers as $slug => $registration ) {
			if ( isset( $registration['contract_due_handler'] ) ) {
				$slugs[] = (string) $slug;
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

	/**
	 * Raise the `_doing_it_wrong()` notice for an invalid registration, naming the public facade method.
	 *
	 * @param string $message What is wrong.
	 */
	private static function reject( string $message ): void {
		_doing_it_wrong( Consumers::class . '::register', esc_html( $message ), '0.0.1' );
	}
}
