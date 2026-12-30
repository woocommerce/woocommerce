<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\POS\StoreApi;

use Automattic\WooCommerce\StoreApi\Utilities\JsonWebToken;

defined( 'ABSPATH' ) || exit;

/**
 * The cart token POS sends in the `Cart-Token` header.
 *
 * Signed with its own secret and issuer, so the web Store API refuses it and POS refuses web tokens.
 *
 * @since 11.6.0
 * @internal
 */
final class CartToken {

	/**
	 * The `iss` claim of a POS cart token.
	 */
	public const ISSUER = 'wc/internal/pos';

	/**
	 * How long a POS cart lives, in seconds.
	 */
	public const LIFETIME = 6 * HOUR_IN_SECONDS;

	/**
	 * Create a token for a cart session.
	 *
	 * @since 11.6.0
	 *
	 * @param string $session_id Session id, a guest `t_` id.
	 * @param int    $expiration Unix time the token and its session expire.
	 */
	public static function create( string $session_id, int $expiration ): string {
		return JsonWebToken::create(
			array(
				'user_id' => $session_id,
				'exp'     => $expiration,
				'iss'     => self::ISSUER,
			),
			self::get_secret()
		);
	}

	/**
	 * Read the session a token names.
	 *
	 * @since 11.6.0
	 *
	 * @param string $token Token from the request.
	 * @return array{session_id: string, expiration: int}|null Null unless this store issued the token for POS and it has not expired.
	 */
	public static function get_session( string $token ): ?array {
		if ( ! JsonWebToken::validate( $token, self::get_secret() ) ) {
			return null;
		}

		$payload    = get_object_vars( JsonWebToken::get_parts( $token ) )['payload'] ?? null;
		$claims     = is_object( $payload ) ? get_object_vars( $payload ) : array();
		$session_id = $claims['user_id'] ?? '';

		// A POS cart is always a guest session: an id without the guest prefix could name a user's own session.
		if ( self::ISSUER !== ( $claims['iss'] ?? '' ) || ! is_string( $session_id ) || 0 !== strpos( $session_id, 't_' ) ) {
			return null;
		}

		return array(
			'session_id' => $session_id,
			'expiration' => (int) ( $claims['exp'] ?? 0 ),
		);
	}

	/**
	 * Unix time a cart created now expires.
	 *
	 * @since 11.6.0
	 */
	public static function get_new_expiration(): int {
		return time() + self::LIFETIME;
	}

	/**
	 * The signing secret, different from the web cart token's.
	 */
	private static function get_secret(): string {
		return wp_salt( 'wc_pos_cart_token' );
	}
}
