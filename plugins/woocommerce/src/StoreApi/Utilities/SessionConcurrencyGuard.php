<?php
/**
 * Detects persisted session changes during checkout.
 */

declare(strict_types=1);

namespace Automattic\WooCommerce\StoreApi\Utilities;

use WC_Session;

/**
 * Retains persisted session state most recently loaded or saved by each handler.
 *
 * @internal
 */
final class SessionConcurrencyGuard {

	/**
	 * Persisted session data keyed by session-handler object.
	 *
	 * @var \SplObjectStorage<WC_Session, array>|null
	 */
	private static $baselines;

	/**
	 * Capture persisted session data loaded or saved by a handler.
	 *
	 * @param WC_Session $session Session handler.
	 * @param array      $data Persisted session data that was loaded or saved.
	 */
	public static function capture( WC_Session $session, array $data ): void {
		self::get_baselines()[ $session ] = $data;
	}

	/**
	 * Check whether persisted data changed after it was last loaded or saved by this handler.
	 *
	 * @param WC_Session $session Session handler.
	 * @return bool
	 */
	public static function has_changed( WC_Session $session ): bool {
		$persisted_data = self::get_persisted_data( $session );

		return null !== $persisted_data && ! hash_equals( self::hash( self::get_baselines()[ $session ] ), self::hash( $persisted_data ) );
	}

	/**
	 * Get the persisted values that changed after they were last loaded or saved by this handler.
	 *
	 * @since 11.5.0
	 *
	 * @param WC_Session $session Session handler.
	 * @return array<string, array{mixed, mixed}> The value last loaded or saved and the one persisted now, null when missing, by session key.
	 */
	public static function get_changes( WC_Session $session ): array {
		$persisted_data = self::get_persisted_data( $session );

		if ( null === $persisted_data ) {
			return array();
		}

		$baseline = self::get_baselines()[ $session ];
		$changes  = array();

		foreach ( array_keys( $baseline + $persisted_data ) as $key ) {
			$values = array( $baseline[ $key ] ?? null, $persisted_data[ $key ] ?? null );

			if ( $values[0] !== $values[1] ) {
				$changes[ $key ] = $values;
			}
		}

		return $changes;
	}

	/**
	 * Read the persisted data of a handler whose persisted state was captured.
	 *
	 * @param WC_Session $session Session handler.
	 * @return array|null Null when there is nothing to compare.
	 */
	private static function get_persisted_data( WC_Session $session ): ?array {
		if ( ! self::get_baselines()->offsetExists( $session ) ) {
			return null;
		}

		if ( method_exists( $session, 'get_session_data_from_storage' ) ) {
			return (array) $session->get_session_data_from_storage();
		}

		return method_exists( $session, 'get_session_data' ) ? (array) $session->get_session_data() : null;
	}

	/**
	 * Get the persisted session data registry.
	 *
	 * @return \SplObjectStorage<WC_Session, array>
	 */
	private static function get_baselines(): \SplObjectStorage {
		if ( ! self::$baselines ) {
			/**
			 * Persisted session data registry.
			 *
			 * @var \SplObjectStorage<WC_Session, array> $baselines
			 */
			$baselines       = new \SplObjectStorage();
			self::$baselines = $baselines;
		}

		return self::$baselines;
	}

	/**
	 * Get a stable hash for persisted session data.
	 *
	 * @param array $data Session data to hash.
	 * @return string
	 */
	private static function hash( array $data ): string {
		return hash( 'sha256', maybe_serialize( $data ) );
	}
}
