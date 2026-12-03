<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\StoreApi\Utilities\Ucp;

/**
 * Serializes completion requests for one UCP checkout session.
 *
 * Caller-supplied idempotency keys only serialize requests that reuse the same key. This claim
 * uses the checkout ID instead, so different keys cannot complete one checkout concurrently.
 *
 * @internal
 */
final class CheckoutCompletionClaim {
	/**
	 * Prefix that keeps internal claims separate from caller-supplied idempotency keys.
	 */
	private const KEY_PREFIX = 'ucp-complete:';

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
	}

	/**
	 * Try to claim exclusive completion of a checkout session.
	 *
	 * @param string $checkout_id Checkout session identifier.
	 * @return self|false|null The owned claim, false when another request owns it, or null when the store is unavailable.
	 */
	public static function acquire( string $checkout_id ) {
		$key         = self::key( $checkout_id );
		$fingerprint = hash( 'sha256', $checkout_id );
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
	 * Release the checkout so a later completion can proceed.
	 */
	public function release(): void {
		if ( $this->released ) {
			return;
		}

		IdempotencyStore::delete( $this->key );
		$this->released = true;
	}

	/**
	 * Build the internal claim key.
	 *
	 * The checkout ID is hashed because it is opaque and may exceed the idempotency table's key width.
	 *
	 * @param string $checkout_id Checkout session identifier.
	 * @return string
	 */
	private static function key( string $checkout_id ): string {
		return self::KEY_PREFIX . hash( 'sha256', $checkout_id );
	}
}
