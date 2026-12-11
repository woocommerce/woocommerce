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
	 * Random value stored with the claim, naming this request as its owner.
	 *
	 * @var string
	 */
	private $token;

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
	 * @param string $token Value stored with the claim, naming its owner.
	 */
	private function __construct( string $key, string $token ) {
		$this->key   = $key;
		$this->token = $token;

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
		$key     = self::KEY_PREFIX . hash( 'sha256', $session_key );
		$token   = bin2hex( random_bytes( 32 ) );
		$claimed = IdempotencyStore::try_begin( $key, $token );

		if ( false === $claimed && self::take_over_stale( $key, $token ) ) {
			return new self( $key, $token );
		}

		// The prior claim may have been released between the failed insert and stale takeover.
		if ( false === $claimed ) {
			$claimed = IdempotencyStore::try_begin( $key, $token );
		}

		return true === $claimed ? new self( $key, $token ) : $claimed;
	}

	/**
	 * Take over a claim whose owner has gone away, making this request its owner.
	 *
	 * @param string $key Stored claim key.
	 * @param string $token Value naming the new owner.
	 * @return bool True when this request now owns the claim.
	 */
	private static function take_over_stale( string $key, string $token ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A mutex: the write must reach the database.
		$taken = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->prefix}wc_ucp_idempotency_keys
					SET request_fingerprint = %s, created_at = %s
					WHERE idempotency_key = %s AND state = %s AND created_at < %s",
				$token,
				gmdate( 'Y-m-d H:i:s' ),
				$key,
				IdempotencyStore::STATE_IN_PROGRESS,
				gmdate( 'Y-m-d H:i:s', time() - IdempotencyStore::STALE_CLAIM_SECONDS )
			)
		);

		return 1 === $taken;
	}

	/**
	 * Whether this request still owns the claim, which a request that outlived it may not. An owned claim is renewed.
	 *
	 * @return bool
	 */
	public function is_held(): bool {
		global $wpdb;

		if ( $this->released ) {
			return false;
		}

		// Restarts the stale countdown, so a claim proven held now cannot be taken over for STALE_CLAIM_SECONDS.
		// Ownership is read separately: an update within the same second changes nothing and reports no rows.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A mutex: the write must reach the database.
		$renewed = $wpdb->update(
			$wpdb->prefix . 'wc_ucp_idempotency_keys',
			array( 'created_at' => gmdate( 'Y-m-d H:i:s' ) ),
			array(
				'idempotency_key'     => $this->key,
				'request_fingerprint' => $this->token,
			)
		);

		// A renewal that failed leaves the countdown running, so the claim cannot be relied on.
		if ( false === $renewed ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Another request may have just taken the claim over; a cache would answer stale.
		$owned = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}wc_ucp_idempotency_keys WHERE idempotency_key = %s AND request_fingerprint = %s",
				$this->key,
				$this->token
			)
		);

		return 1 === (int) $owned;
	}

	/**
	 * Release the checkout so a later request can proceed.
	 *
	 * Only while this request still owns the claim: one taken over after going stale is its new owner's.
	 *
	 * @internal
	 */
	public function release(): void {
		if ( $this->released ) {
			return;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A mutex: the write must reach the database.
		$wpdb->delete(
			$wpdb->prefix . 'wc_ucp_idempotency_keys',
			array(
				'idempotency_key'     => $this->key,
				'request_fingerprint' => $this->token,
			)
		);
		$this->released = true;
		remove_action( 'shutdown', array( $this, 'release' ), PHP_INT_MAX );
	}
}
