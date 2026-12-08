<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\StoreApi\Utilities\Ucp;

/**
 * Serializes the requests that change one UCP checkout session.
 *
 * Caller-supplied idempotency keys only serialize requests that reuse the same key. This claim
 * is keyed on the session instead, so different keys cannot change one checkout concurrently.
 *
 * @internal
 */
final class CheckoutSessionClaim {
	/**
	 * Prefix that keeps internal claims separate from caller-supplied idempotency keys.
	 */
	private const KEY_PREFIX = 'ucp-checkout:';

	/**
	 * Stored claim key.
	 *
	 * @var string
	 */
	private $key;

	/**
	 * Whether the claim has been released.
	 *
	 * @var bool
	 */
	private $released = false;

	/**
	 * Constructor.
	 *
	 * @param string $key Stored claim key.
	 */
	private function __construct( string $key ) {
		$this->key = $key;

		// A fatal error or timeout skips the caller's release. Runs after the session handlers save at priority 20.
		add_action( 'shutdown', array( $this, 'release' ), PHP_INT_MAX );
	}

	/**
	 * Try to claim exclusive use of a checkout session.
	 *
	 * @param string $session_key Key of the session the checkout lives in, not the id the request named it by.
	 * @return self|false|null The owned claim, false when another request owns it, or null when the store is unavailable.
	 */
	public static function acquire( string $session_key ) {
		$key         = self::KEY_PREFIX . hash( 'sha256', $session_key );
		$fingerprint = hash( 'sha256', $session_key );
		$claimed     = IdempotencyStore::try_begin( $key, $fingerprint );

		if ( true === $claimed ) {
			return new self( $key );
		}

		if ( false === $claimed && IdempotencyStore::try_take_over_stale( $key, IdempotencyStore::STALE_CLAIM_SECONDS ) ) {
			return new self( $key );
		}

		// The prior claim may have been released between the failed insert and stale takeover.
		if ( false === $claimed ) {
			$claimed = IdempotencyStore::try_begin( $key, $fingerprint );

			if ( true === $claimed ) {
				return new self( $key );
			}
		}

		return $claimed;
	}

	/**
	 * Release the checkout so a later request can proceed.
	 *
	 * @internal
	 */
	public function release(): void {
		if ( $this->released ) {
			return;
		}

		IdempotencyStore::delete( $this->key );
		$this->released = true;
		remove_action( 'shutdown', array( $this, 'release' ), PHP_INT_MAX );
	}
}
