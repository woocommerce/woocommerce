<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\POS\StoreApi;

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\StoreApi\Utilities\CartController;

defined( 'ABSPATH' ) || exit;

/**
 * The key a POS client sends with a sale so that sending the sale again does not place a second order.
 *
 * The client makes up one key per sale and sends it in the `Idempotency-Key` header of the checkout or
 * batch request. The order the sale becomes stores the key. A later request with the same key gets that
 * order back, for as long as the key is remembered.
 *
 * @since 11.5.0
 * @internal
 */
final class IdempotencyKey {

	/**
	 * Request header the client sends the key in.
	 */
	public const HEADER = 'Idempotency-Key';

	/**
	 * Response header that marks a response as the order of an earlier request, not a new one.
	 */
	public const REPLAYED_HEADER = 'Idempotent-Replayed';

	/**
	 * Order meta key the key is stored under.
	 */
	public const ORDER_META_KEY = '_pos_idempotency_key';

	/**
	 * Order meta key of the fingerprint of the cart the order was placed from.
	 */
	public const CART_FINGERPRINT_META_KEY = '_pos_idempotency_cart';

	/**
	 * Order meta key of the id of the customer the order was placed for.
	 */
	public const CUSTOMER_META_KEY = '_pos_idempotency_customer';

	/**
	 * Order meta key of the fingerprint of the batch request the order was placed by, when it was a batch.
	 */
	public const BATCH_FINGERPRINT_META_KEY = '_pos_idempotency_batch';

	/**
	 * Seconds a key is remembered for, counted from the creation of its order.
	 *
	 * A retry follows its first attempt within seconds, or within hours when a device was offline.
	 * The limit also keeps the lookup to the orders of one day.
	 */
	public const LIFETIME = DAY_IN_SECONDS;

	/**
	 * The most orders one call of forget_expired_keys() takes the key off.
	 */
	public const FORGET_BATCH_SIZE = 100;

	/**
	 * Seconds a request waits for another request that is using the same key.
	 */
	public const LOCK_TIMEOUT = 5;

	/**
	 * Name prefix of the options row that marks a key as in use.
	 */
	public const LOCK_OPTION_PREFIX = 'wc_pos_idempotency_lock_';

	/**
	 * Seconds after which the lock of a request that never released it can be taken over.
	 */
	private const LOCK_TTL = 60;

	/**
	 * What a key looks like: 16 to 64 letters, digits, hyphens and underscores, which fits a UUID.
	 */
	private const PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_-]{15,63}$/';

	/**
	 * The locks this process holds: the release time stored in the row and the number of holders, by key.
	 *
	 * @var array<string, array{expiry: string, holders: int}>
	 */
	private static array $locks = array();

	/**
	 * Fingerprint of the batch request whose steps are running, or null outside a batch with a key.
	 *
	 * @var string|null
	 */
	private static ?string $batch_fingerprint = null;

	/**
	 * The key a request carries, or null when it carries none.
	 *
	 * @since 11.5.0
	 *
	 * @param \WP_REST_Request $request Request object.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 */
	public static function get_from_request( \WP_REST_Request $request ): ?string {
		$key = $request->get_header( self::HEADER );

		return is_string( $key ) && '' !== $key ? $key : null;
	}

	/**
	 * Whether a key has the form of one.
	 *
	 * @since 11.5.0
	 *
	 * @param string $key Key from a request.
	 */
	public static function is_valid( string $key ): bool {
		return 1 === preg_match( self::PATTERN, $key );
	}

	/**
	 * The error of a key that does not have the form of one.
	 *
	 * @since 11.5.0
	 */
	public static function get_invalid_key_error(): \WP_Error {
		return new \WP_Error(
			'woocommerce_pos_idempotency_key_invalid',
			__( 'The idempotency key must be 16 to 64 letters, digits, hyphens or underscores.', 'woocommerce' ),
			array( 'status' => 400 )
		);
	}

	/**
	 * The error of a key that another request is using and did not release in time.
	 *
	 * @since 11.5.0
	 */
	public static function get_key_in_use_error(): \WP_Error {
		return new \WP_Error(
			'woocommerce_pos_idempotency_key_in_use',
			__( 'Another request with this idempotency key is still being processed. Please try again.', 'woocommerce' ),
			array( 'status' => 409 )
		);
	}

	/**
	 * The error of a key that already placed an order for a different sale.
	 *
	 * @since 11.5.0
	 */
	public static function get_key_reused_error(): \WP_Error {
		return new \WP_Error(
			'woocommerce_pos_idempotency_key_reused',
			__( 'This idempotency key was already used for a different sale. Use a new key.', 'woocommerce' ),
			array( 'status' => 409 )
		);
	}

	/**
	 * Give this request exclusive use of a key until it calls unlock(), waiting a while for a request that has it.
	 *
	 * An options row is the mutex, claimed and taken over when stale the way OrderController::lock_order()
	 * does it. A batch and its checkout step hold the same lock, so it counts its holders.
	 *
	 * @since 11.5.0
	 *
	 * @param string $key A valid key.
	 * @return bool False when another request still holds the key after the wait.
	 */
	public static function lock( string $key ): bool {
		global $wpdb;

		if ( isset( self::$locks[ $key ] ) ) {
			++self::$locks[ $key ]['holders'];

			return true;
		}

		$option_name = self::get_lock_option_name( $key );
		$give_up_at  = microtime( true ) + self::LOCK_TIMEOUT;
		// A contended INSERT fails on the duplicate key by design.
		$suppress = $wpdb->suppress_errors( true );

		try {
			while ( true ) {
				$time   = microtime( true );
				$now    = number_format( $time, 6, '.', '' );
				$expiry = number_format( $time + self::LOCK_TTL, 6, '.', '' );

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The unique option_name key makes the INSERT a mutex.
				$acquired = $wpdb->insert(
					$wpdb->options,
					array(
						'option_name'  => $option_name,
						'option_value' => $expiry,
						'autoload'     => 'no',
					),
					array( '%s', '%s', '%s' )
				);

				if ( ! $acquired ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Takes over a lock whose release time has passed.
					$acquired = $wpdb->query(
						$wpdb->prepare(
							"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value < %s",
							$expiry,
							$option_name,
							$now
						)
					);
				}

				if ( $acquired ) {
					self::$locks[ $key ] = array(
						'expiry'  => $expiry,
						'holders' => 1,
					);

					return true;
				}

				if ( $time >= $give_up_at ) {
					return false;
				}

				usleep( 50000 );
			}
		} finally {
			$wpdb->suppress_errors( $suppress );
		}
	}

	/**
	 * Give up one hold on a key. The last one releases the key for other requests.
	 *
	 * @since 11.5.0
	 *
	 * @param string $key Key given to lock().
	 */
	public static function unlock( string $key ): void {
		global $wpdb;

		if ( ! isset( self::$locks[ $key ] ) || --self::$locks[ $key ]['holders'] > 0 ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Removes the row only while it is still this request's.
		$wpdb->delete(
			$wpdb->options,
			array(
				'option_name'  => self::get_lock_option_name( $key ),
				'option_value' => self::$locks[ $key ]['expiry'],
			),
			array( '%s', '%s' )
		);

		unset( self::$locks[ $key ] );
	}

	/**
	 * The order a key placed, or null when it placed none that still counts.
	 *
	 * An order in the trash does not count: nobody paid for it and the cleanup of abandoned checkouts, or
	 * the merchant, removed it. A draft does not count either: only a finished checkout stores the key.
	 *
	 * @since 11.5.0
	 *
	 * @param string $key A valid key.
	 */
	public static function find_order( string $key ): ?\WC_Order {
		$orders = wc_get_orders(
			array(
				'type'         => 'shop_order',
				'status'       => array_keys( wc_get_order_statuses() ),
				'date_created' => '>' . ( time() - self::LIFETIME ),
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- An equality on key and value, which the orders meta table indexes; the date keeps the posts store to one day of orders.
				'meta_key'     => self::ORDER_META_KEY,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Same.
				'meta_value'   => $key,
				'orderby'      => 'ID',
				'order'        => 'DESC',
				'limit'        => 1,
			)
		);
		$order  = is_array( $orders ) ? reset( $orders ) : null;

		return $order instanceof \WC_Order && $key === $order->get_meta( self::ORDER_META_KEY ) ? $order : null;
	}

	/**
	 * Take the key off orders older than keys are remembered for, oldest first.
	 *
	 * The posts store finds a key by reading every order that carries one, so the cleanup of abandoned
	 * checkouts calls this to keep those to the orders of the last day.
	 *
	 * @since 11.5.0
	 *
	 * @return int The number of orders the key was taken off.
	 */
	public static function forget_expired_keys(): int {
		$orders = wc_get_orders(
			array(
				'type'         => 'shop_order',
				'status'       => array_merge( array_keys( wc_get_order_statuses() ), array( OrderStatus::TRASH ) ),
				'date_created' => '<' . ( time() - self::LIFETIME ),
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Reads the orders that still carry a key, which this method keeps few.
				'meta_key'     => self::ORDER_META_KEY,
				'meta_compare' => 'EXISTS',
				'orderby'      => 'ID',
				'order'        => 'ASC',
				'limit'        => self::FORGET_BATCH_SIZE,
			)
		);
		$count = 0;

		foreach ( is_array( $orders ) ? $orders : array() as $order ) {
			if ( ! $order instanceof \WC_Order ) {
				continue;
			}

			$order->delete_meta_data( self::ORDER_META_KEY );
			$order->delete_meta_data( self::CART_FINGERPRINT_META_KEY );
			$order->delete_meta_data( self::CUSTOMER_META_KEY );
			$order->delete_meta_data( self::BATCH_FINGERPRINT_META_KEY );
			$order->save_meta_data();
			++$count;
		}

		return $count;
	}

	/**
	 * Store the key on the order it placed, with the fingerprints a later request is compared with.
	 *
	 * @since 11.5.0
	 *
	 * @param \WC_Order $order            The order the checkout placed.
	 * @param string    $key              The key of the request.
	 * @param string    $cart_fingerprint Fingerprint of the cart the order was placed from.
	 * @param int       $customer_id      Id of the customer the order was placed for, or 0 for a guest.
	 */
	public static function tag_order( \WC_Order $order, string $key, string $cart_fingerprint, int $customer_id = 0 ): void {
		$order->update_meta_data( self::ORDER_META_KEY, $key );
		$order->update_meta_data( self::CART_FINGERPRINT_META_KEY, $cart_fingerprint );
		$order->update_meta_data( self::CUSTOMER_META_KEY, (string) $customer_id );

		if ( null !== self::$batch_fingerprint ) {
			$order->update_meta_data( self::BATCH_FINGERPRINT_META_KEY, self::$batch_fingerprint );
		}

		$order->save_meta_data();
	}

	/**
	 * A fingerprint of what the loaded cart sells: its lines, coupons, fees, taxes and total.
	 *
	 * @since 11.5.0
	 *
	 * @param CartController $cart_controller Cart controller of the route. Its cart must have its totals calculated.
	 */
	public static function get_cart_fingerprint( CartController $cart_controller ): string {
		$hashes = $cart_controller->get_cart_hashes();

		return md5( $hashes['line_items'] . $hashes['coupons'] . $hashes['fees'] . $hashes['taxes'] );
	}

	/**
	 * A fingerprint of the steps of a batch request, the same for the same steps whatever the order of their properties.
	 *
	 * @since 11.5.0
	 *
	 * @param array<int|string, mixed> $requests The `requests` parameter of the batch.
	 */
	public static function get_batch_fingerprint( array $requests ): string {
		return hash( 'sha256', (string) wp_json_encode( self::sort_by_key( $requests ) ) );
	}

	/**
	 * Remember the fingerprint of the batch whose steps are about to run, or forget it with null.
	 *
	 * @since 11.5.0
	 *
	 * @param string|null $fingerprint Fingerprint of the batch request.
	 */
	public static function set_batch_fingerprint( ?string $fingerprint ): void {
		self::$batch_fingerprint = $fingerprint;
	}

	/**
	 * Name of the options row that marks a key as in use.
	 *
	 * @param string $key A valid key.
	 */
	private static function get_lock_option_name( string $key ): string {
		return self::LOCK_OPTION_PREFIX . md5( $key );
	}

	/**
	 * Sort the named properties of a decoded JSON value, at every depth. Lists keep their order.
	 *
	 * @param mixed $value Decoded JSON value.
	 * @return mixed
	 */
	private static function sort_by_key( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}

		$value = array_map( array( self::class, 'sort_by_key' ), $value );

		if ( ! wp_is_numeric_array( $value ) ) {
			ksort( $value );
		}

		return $value;
	}
}
