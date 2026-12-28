<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\Ucp;

use Automattic\WooCommerce\StoreApi\Utilities\Ucp\Utils;
use Automattic\WooCommerce\Utilities\FeaturesUtil;

/**
 * The store's ES256 key pair for UCP HTTP Message Signatures.
 *
 * Without the openssl extension, or while UCP 2026-08-25 is not served, there is no key: none is published and nothing is signed.
 *
 * @since 11.6.0
 * @internal Just for internal use.
 */
final class SigningKey {

	/**
	 * Option holding the private key as PEM. Never autoloaded.
	 */
	public const OPTION = 'woocommerce_ucp_signing_key';

	/**
	 * Whether the store publishes its key and signs with it.
	 *
	 * @return bool
	 */
	public static function is_active(): bool {
		// `keys[]` belongs to UCP 2026-08-25, which this feature gates.
		return Utils::is_enabled() && FeaturesUtil::feature_is_enabled( 'ucp_multi_version' );
	}

	/**
	 * Create the key pair when the store needs one and has none it can use.
	 */
	public static function ensure(): void {
		if ( self::is_active() && null === self::public_jwk() ) {
			self::generate();
		}
	}

	/**
	 * Replace the key pair. The old public key is unpublished at once.
	 *
	 * @return bool False when no new key could be created, which leaves the old one in place.
	 */
	public static function rotate(): bool {
		if ( ! self::generate() ) {
			return false;
		}

		// A static discovery file would keep publishing the old key.
		if ( Utils::is_enabled() ) {
			wc_get_container()->get( UcpDiscovery::class )->maybe_sync_file();
		}

		return true;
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
	 * Create a key pair and store it over any existing one.
	 *
	 * @return bool
	 */
	private static function generate(): bool {
		if ( ! function_exists( 'openssl_pkey_new' ) ) {
			return false;
		}

		$pem = '';
		$key = openssl_pkey_new(
			array(
				'private_key_type' => OPENSSL_KEYTYPE_EC,
				'curve_name'       => 'prime256v1',
			)
		);

		return $key && openssl_pkey_export( $key, $pem ) && update_option( self::OPTION, $pem, false );
	}

	/**
	 * Load the private key. PHP 8 returns an OpenSSLAsymmetricKey object instead of a resource.
	 *
	 * @return resource|false
	 */
	private static function load() {
		if ( ! self::is_active() || ! function_exists( 'openssl_pkey_get_private' ) ) {
			return false;
		}

		$pem = get_option( self::OPTION );

		return is_string( $pem ) ? openssl_pkey_get_private( $pem ) : false;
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
