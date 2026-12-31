<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Ucp;

use Automattic\Jetpack\Constants;
use Automattic\WooCommerce\Internal\Ucp\SigningKey;

/**
 * Tests for UCP response signing and request signature checks.
 */
class MessageSignaturesTest extends \WC_Unit_Test_Case {
	private const BODY = '{"query":"mug"}';

	/**
	 * Context of every line logged under the `ucp-signatures` source.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $logged = array();

	/**
	 * Turn UCP on with later versions served and a signing key, and capture the log.
	 */
	public function setUp(): void {
		parent::setUp();
		add_filter( 'woocommerce_ucp_discovery_file_path', fn() => get_temp_dir() . uniqid( 'wc-ucp-' ) . '/ucp' );
		update_option( 'woocommerce_feature_ucp_multi_version_enabled', 'yes' );
		update_option( 'woocommerce_feature_ucp_enabled', 'yes' );
		Constants::set_constant( SigningKey::CONSTANT, self::private_key() );
		$logger = $this->createMock( \WC_Logger_Interface::class );
		$logger->method( 'log' )->willReturnCallback(
			function ( $level, $message, $context ) {
				if ( 'ucp-signatures' === ( $context['source'] ?? '' ) ) {
					$this->logged[] = $context;
				}
			}
		);
		add_filter( 'woocommerce_logging_class', fn() => $logger );
	}

	/**
	 * Undo the request and REST server globals.
	 */
	public function tearDown(): void {
		unset( $_SERVER['HTTP_SIGNATURE'], $_SERVER['HTTP_SIGNATURE_INPUT'], $_SERVER['HTTP_CONTENT_DIGEST'], $_SERVER['CONTENT_TYPE'], $GLOBALS['HTTP_RAW_POST_DATA'], $GLOBALS['wp_rest_server'] );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		parent::tearDown();
	}

	/**
	 * @testdox The response signature verifies against the published key over the exact status and bytes sent, with later versions served or not.
	 * @testWith ["yes"]
	 *           ["no"]
	 *
	 * @param string $multi_version Whether later versions are served.
	 */
	public function test_response_signature_verifies( string $multi_version ): void {
		update_option( 'woocommerce_feature_ucp_multi_version_enabled', $multi_version );
		$sent = $this->serve( array() );
		$jwk  = SigningKey::public_jwk();

		$digest = 'sha-256=:' . base64_encode( hash( 'sha256', $sent['body'], true ) ) . ':'; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		$this->assertSame( $digest, $sent['headers']['Content-Digest'] );

		$pattern = '/^sig1=(\("@status" "content-digest" "content-type"\);created=\d+;keyid="' . preg_quote( $jwk['kid'], '/' ) . '")$/';
		$this->assertSame( 1, preg_match( $pattern, $sent['headers']['Signature-Input'], $params ) );
		$base = "\"@status\": 200\n\"content-digest\": {$digest}\n\"content-type\": {$sent['headers']['Content-Type']}\n\"@signature-params\": {$params[1]}";

		$this->assertSame( 1, preg_match( '/^sig1=:(.+):$/', $sent['headers']['Signature'], $signature ) );
		$this->assertTrue( self::verifies( $base, $signature[1], $jwk ) );
		$this->assertFalse( self::verifies( str_replace( '200', '201', $base ), $signature[1], $jwk ) );
	}

	/**
	 * @testdox Without a P-256 private key, no key is published and the response is served unsigned.
	 * @testWith ["missing"]
	 *           ["not a key"]
	 *           ["file:///nonexistent/key.pem"]
	 *           ["P-384"]
	 *           ["RSA"]
	 *
	 * @param string $value Constant value, or which key to put in it.
	 */
	public function test_unusable_key_signs_nothing( string $value ): void {
		if ( 'missing' === $value ) {
			Constants::clear_single_constant( SigningKey::CONSTANT );
		} elseif ( 'P-384' === $value ) {
			Constants::set_constant( SigningKey::CONSTANT, self::private_key( array( 'curve_name' => 'secp384r1' ) ) );
		} elseif ( 'RSA' === $value ) {
			Constants::set_constant( SigningKey::CONSTANT, self::private_key( array( 'private_key_type' => OPENSSL_KEYTYPE_RSA ) ) );
		} else {
			Constants::set_constant( SigningKey::CONSTANT, $value );
		}

		$sent = $this->serve( array() );

		$this->assertNull( SigningKey::public_jwk() );
		$this->assertSame( 'success', json_decode( $sent['body'], true )['ucp']['status'] );
		$this->assertSame( array(), array_intersect( array( 'Signature', 'Signature-Input', 'Content-Digest' ), array_keys( $sent['headers'] ) ) );
	}

	/**
	 * @testdox With UCP off, responses carry no signature and requests are not checked.
	 */
	public function test_ucp_off_signs_nothing(): void {
		update_option( 'woocommerce_feature_ucp_enabled', 'no' );

		$sent = $this->serve( array() );

		$this->assertSame( array(), array_intersect( array( 'Signature', 'Signature-Input', 'Content-Digest' ), array_keys( $sent['headers'] ) ) );
		$this->assertSame( array(), $this->logged );
	}

	/**
	 * @testdox A request is served whatever its signature, and the log says why a signed one is not authenticated.
	 * @testWith [null, true, null]
	 *           ["", true, "signature_missing"]
	 *           ["not a signature input", true, "signature_invalid"]
	 *           ["sig1=(\"@authority\");keyid=\"a\"", true, "coverage_insufficient"]
	 *           ["sig1=(\"@method\" \"@authority\" \"@path\" \"content-digest\" \"content-type\");keyid=\"a\"", false, "digest_mismatch"]
	 *           ["sig1=(\"@method\" \"@authority\" \"@path\" \"content-digest\" \"content-type\");keyid=\"a\"", true, "key_not_resolved"]
	 *           ["sig0=(\"@authority\");keyid=\"b\", sig1=(\"@method\" \"@authority\" \"@path\" \"content-digest\" \"content-type\");keyid=\"a\"", true, "key_not_resolved"]
	 *
	 * @param string|null $signature_input Signature-Input header, empty to send only Signature, or null for an unsigned request.
	 * @param bool        $digest_matches  Whether Content-Digest is the digest of the body.
	 * @param string|null $code            Expected log code, or null when nothing is logged.
	 */
	public function test_request_check_only_logs( ?string $signature_input, bool $digest_matches, ?string $code ): void {
		$headers = array();
		if ( null !== $signature_input ) {
			$headers = array_filter(
				array(
					'HTTP_SIGNATURE_INPUT' => $signature_input,
					'HTTP_SIGNATURE'       => 'sig0=:AAAA:, sig1=:AAAA:',
					'HTTP_CONTENT_DIGEST'  => 'sha-256=:' . base64_encode( hash( 'sha256', $digest_matches ? self::BODY : 'other', true ) ) . ':', // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
				)
			);
		}

		$sent = $this->serve( $headers );

		$this->assertSame( 'success', json_decode( $sent['body'], true )['ucp']['status'] );
		$this->assertSame( null === $code ? array() : array( $code ), array_column( $this->logged, 'code' ) );
	}

	/**
	 * Generate a private key as PEM, on P-256 by default.
	 *
	 * @param array<string, int|string> $options Options for openssl_pkey_new().
	 * @return string
	 */
	public static function private_key( array $options = array() ): string {
		$pem = '';
		openssl_pkey_export(
			openssl_pkey_new(
				$options + array(
					'private_key_type' => OPENSSL_KEYTYPE_EC,
					'curve_name'       => 'prime256v1',
				)
			),
			$pem
		);
		return $pem;
	}

	/**
	 * Serve a catalog search through the whole REST server, as an HTTP request would be.
	 *
	 * @param array<string, string> $server_vars Extra `$_SERVER` values.
	 * @return array{headers: array<string, string>, body: string}
	 */
	private function serve( array $server_vars ): array {
		$server = new class() extends \WP_REST_Server {
			/**
			 * Headers sent, by name.
			 *
			 * @var array<string, string>
			 */
			public array $sent = array();

			/**
			 * Record a header instead of sending it.
			 *
			 * @param string $key   Header name.
			 * @param string $value Header value.
			 */
			public function send_header( $key, $value ) {
				$this->sent[ $key ] = $value;
			}

			/**
			 * Leave the process status alone.
			 *
			 * @param int $code HTTP status.
			 */
			protected function set_status( $code ) {}
		};

		// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited, PHPCompatibility.Variables.RemovedPredefinedGlobalVariables
		$GLOBALS['wp_rest_server']     = $server;
		$GLOBALS['HTTP_RAW_POST_DATA'] = self::BODY;
		// phpcs:enable
		$_SERVER = array_merge(
			$_SERVER,
			array(
				'REQUEST_METHOD' => 'POST',
				'CONTENT_TYPE'   => 'application/json',
			),
			$server_vars
		);
		do_action( 'rest_api_init', $server );

		$level = ob_get_level();
		ob_start();
		$server->serve_request( '/wc/ucp/v1/catalog/search' );
		// Flush the buffer the signing opened, as WordPress does at shutdown.
		while ( ob_get_level() > $level + 1 ) {
			ob_end_flush();
		}

		return array(
			'headers' => $server->sent,
			'body'    => (string) ob_get_clean(),
		);
	}

	/**
	 * Verify a base64 `r || s` ES256 signature against a JWK.
	 *
	 * @param string                $data      Signed data.
	 * @param string                $signature Base64 signature.
	 * @param array<string, string> $jwk       Public key.
	 * @return bool
	 */
	private static function verifies( string $data, string $signature, array $jwk ): bool {
		// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$raw = base64_decode( $signature, true );
		self::assertSame( 64, strlen( $raw ) );

		$der = '';
		foreach ( str_split( $raw, 32 ) as $integer ) {
			$integer = ltrim( $integer, "\0" );
			$integer = ord( $integer[0] ) > 127 ? "\0" . $integer : $integer;
			$der    .= "\x02" . chr( strlen( $integer ) ) . $integer;
		}

		// SubjectPublicKeyInfo header of an uncompressed P-256 point.
		$point = hex2bin( '3059301306072a8648ce3d020106082a8648ce3d03010703420004' ) . base64_decode( strtr( $jwk['x'], '-_', '+/' ), true ) . base64_decode( strtr( $jwk['y'], '-_', '+/' ), true );
		$pem   = "-----BEGIN PUBLIC KEY-----\n" . chunk_split( base64_encode( $point ), 64, "\n" ) . "-----END PUBLIC KEY-----\n";
		// phpcs:enable

		return 1 === openssl_verify( $data, "\x30" . chr( strlen( $der ) ) . $der, $pem, OPENSSL_ALGO_SHA256 );
	}
}
