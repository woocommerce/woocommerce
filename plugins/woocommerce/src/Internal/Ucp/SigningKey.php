<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\Ucp;

use Automattic\Jetpack\Constants;
use Automattic\WooCommerce\StoreApi\Utilities\Ucp\Utils;
use Automattic\WooCommerce\Utilities\FeaturesUtil;

/**
 * The store's ES256 key for UCP HTTP Message Signatures, read from a constant in wp-config.php.
 *
 * Without a usable key, or while UCP 2026-08-25 is not served, none is published and nothing is signed.
 *
 * @since 11.6.0
 * @internal Just for internal use.
 */
final class SigningKey {

	/**
	 * Constant holding the P-256 private key: PEM text, or a `file://` path to it.
	 */
	public const CONSTANT = 'WC_UCP_SIGNING_KEY';

	/**
	 * Whether the store publishes its key and signs with it, once it has a usable one.
	 *
	 * @return bool
	 */
	public static function is_active(): bool {
		// `keys[]` belongs to UCP 2026-08-25, which this feature gates.
		return Utils::is_enabled() && FeaturesUtil::feature_is_enabled( 'ucp_multi_version' );
	}

	/**
	 * The public key as a JWK, with its RFC 7638 thumbprint as `kid`.
	 *
	 * @return array<string, string>|null Null when there is no usable key.
	 */
	public static function public_jwk(): ?array {
		$key     = self::load();
		$details = $key ? openssl_pkey_get_details( $key ) : false;
		if ( ! is_array( $details ) || ! isset( $details['ec']['x'], $details['ec']['y'] ) ) {
			return null;
		}

		// Only the coordinates are taken: `$details['ec']` also holds the private `d`.
		$jwk = array(
			'crv' => 'P-256',
			'kty' => 'EC',
			'x'   => self::base64url( self::pad( $details['ec']['x'] ) ),
			'y'   => self::base64url( self::pad( $details['ec']['y'] ) ),
		);

		// The thumbprint hashes exactly these members, in this order.
		$kid = self::base64url( hash( 'sha256', (string) wp_json_encode( $jwk ), true ) );

		return array( 'kid' => $kid ) + $jwk + array(
			'use' => 'sig',
			'alg' => 'ES256',
		);
	}

	/**
	 * Sign data with ES256.
	 *
	 * @param string $data Data to sign.
	 * @return string|null The 64-byte `r || s` signature, or null when there is no usable key.
	 */
	public static function sign( string $data ): ?string {
		$key = self::load();
		$der = '';
		if ( ! $key || ! openssl_sign( $data, $der, $key, OPENSSL_ALGO_SHA256 ) ) {
			return null;
		}

		// OpenSSL returns DER: 0x30 len 0x02 len(r) r 0x02 len(s) s. RFC 9421 section 3.3.4 needs r and s at a fixed width.
		$r_length = ord( $der[3] );

		return self::pad( substr( $der, 4, $r_length ) ) . self::pad( substr( $der, 6 + $r_length ) );
	}

	/**
	 * Load the private key, if it is on P-256. PHP 8 returns an OpenSSLAsymmetricKey object instead of a resource.
	 *
	 * @return resource|false
	 */
	private static function load() {
		if ( ! self::is_active() || ! function_exists( 'openssl_pkey_get_private' ) ) {
			return false;
		}

		$value = Constants::get_constant( self::CONSTANT );
		// A file outside open_basedir raises a warning, which must not reach the response.
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$key     = is_string( $value ) ? @openssl_pkey_get_private( $value ) : false;
		$details = $key ? openssl_pkey_get_details( $key ) : false;

		return 'prime256v1' === ( $details['ec']['curve_name'] ?? '' ) ? $key : false;
	}

	/**
	 * Left-pad an unsigned big-endian integer to 32 bytes.
	 *
	 * @param string $value Bytes, with or without leading zeros.
	 * @return string
	 */
	private static function pad( string $value ): string {
		return str_pad( ltrim( $value, "\0" ), 32, "\0", STR_PAD_LEFT );
	}

	/**
	 * Encode bytes as unpadded base64url.
	 *
	 * @param string $value Bytes.
	 * @return string
	 */
	private static function base64url( string $value ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		return rtrim( strtr( base64_encode( $value ), '+/', '-_' ), '=' );
	}
}
