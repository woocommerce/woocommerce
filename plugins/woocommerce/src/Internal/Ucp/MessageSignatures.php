<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\Ucp;

use Automattic\WooCommerce\Internal\Features\FeaturesController;
use Automattic\WooCommerce\Internal\RegisterHooksInterface;
use Automattic\WooCommerce\StoreApi\Utilities\Ucp\Utils;

/**
 * Signs UCP responses and checks agent request signatures (RFC 9421), as UCP 2026-08-25 describes.
 *
 * Requests are only observed: a failed check is logged and never changes the response.
 * https://ucp.dev/2026-08-25/specification/signatures/
 *
 * @since 11.6.0
 * @internal Just for internal use.
 */
final class MessageSignatures implements RegisterHooksInterface {

	/**
	 * One quoted component identifier with its parameters, e.g. `"signature-agent";key="sig1"`.
	 */
	private const COMPONENT = '"([^"]*+)"((?:;[^\s";()]++(?:"[^"]*+")?+)*+)';

	/**
	 * Register hooks.
	 */
	public function register(): void {
		add_action( FeaturesController::FEATURE_ENABLED_CHANGED_ACTION, array( $this, 'maybe_create_key' ), 10, 2 );
		add_filter( 'rest_pre_serve_request', array( $this, 'handle_request' ), PHP_INT_MAX, 4 );
	}

	/**
	 * Create the signing key when a feature it depends on is turned on.
	 *
	 * @internal
	 *
	 * @param string $feature_id Feature being toggled.
	 * @param bool   $is_enabled Whether the feature is now enabled.
	 */
	public function maybe_create_key( $feature_id, $is_enabled = true ): void {
		if ( $is_enabled && in_array( $feature_id, array( Utils::FEATURE_ID, 'ucp_multi_version' ), true ) ) {
			SigningKey::ensure();
		}
	}

	/**
	 * Check the signature of a UCP request and sign its response.
	 *
	 * @internal
	 *
	 * @param bool              $served  Whether the response was already sent.
	 * @param \WP_HTTP_Response $result  Response to send.
	 * @param \WP_REST_Request  $request Request being answered.
	 * @param \WP_REST_Server   $server  Server instance.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return bool `$served`, unchanged.
	 */
	public function handle_request( $served, $result, $request, $server ) {
		if ( 0 !== stripos( $request->get_route(), '/wc/ucp/' ) || ! SigningKey::is_active() ) {
			return $served;
		}

		$this->log_request_check( $request );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $served || isset( $_GET['_jsonp'] ) ) {
			return $served;
		}

		// The digest covers the exact bytes sent, which only exist once the server has echoed them.
		ob_start(
			function ( string $body, int $phase ) use ( $result, $server ): string {
				// Sign only a body that is output whole: a partial flush has already sent the headers.
				if ( ( PHP_OUTPUT_HANDLER_START | PHP_OUTPUT_HANDLER_FINAL ) === $phase ) {
					foreach ( $this->sign_response( (int) $result->get_status(), $body ) as $name => $value ) {
						$server->send_header( $name, $value );
					}
				}
				return $body;
			}
		);

		return $served;
	}

	/**
	 * Build the signature headers of a response.
	 *
	 * @param int    $status HTTP status.
	 * @param string $body   Response body.
	 * @return array<string, string> Empty when the store has no key.
	 */
	private function sign_response( int $status, string $body ): array {
		$jwk = SigningKey::public_jwk();
		if ( null === $jwk ) {
			return array();
		}

		$headers    = array();
		$components = array( '@status' => (string) $status );
		if ( '' !== $body ) {
			$headers['Content-Digest']    = 'sha-256=:' . self::sha256( $body ) . ':';
			$components['content-digest'] = $headers['Content-Digest'];
			// The value WP_REST_Server::serve_request() sends.
			$components['content-type'] = 'application/json; charset=' . get_option( 'blog_charset' );
		}

		$base = '';
		foreach ( $components as $name => $value ) {
			$base .= '"' . $name . '": ' . $value . "\n";
		}

		$params    = '("' . implode( '" "', array_keys( $components ) ) . '");created=' . time() . ';keyid="' . $jwk['kid'] . '"';
		$signature = SigningKey::sign( $base . '"@signature-params": ' . $params );
		if ( null === $signature ) {
			return array();
		}

		$headers['Signature-Input'] = 'sig1=' . $params;
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		$headers['Signature'] = 'sig1=:' . base64_encode( $signature ) . ':';

		return $headers;
	}

	/**
	 * Log why a request is not authenticated by a signature.
	 *
	 * @param \WP_REST_Request $request Request.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 */
	private function log_request_check( \WP_REST_Request $request ): void {
		$code = $this->check_request( $request );

		// Never log the route: the cart or checkout id in it is all a caller needs to use that session.
		wc_get_logger()->log(
			in_array( $code, array( 'signature_missing', 'key_not_resolved' ), true ) ? \WC_Log_Levels::DEBUG : \WC_Log_Levels::WARNING,
			'UCP request signature not verified: ' . $code,
			array(
				'source'          => 'ucp-signatures',
				'code'            => $code,
				'profile'         => substr( Utils::quoted_header_parameter( (string) $request->get_header( 'UCP-Agent' ), 'profile' ), 0, 500 ),
				'signature_input' => substr( (string) $request->get_header( 'Signature-Input' ), 0, 500 ),
			)
		);
	}

	/**
	 * Run the signature checks that need no agent key.
	 *
	 * The key is in the agent's profile, a remote URL the store does not fetch, so even a well-formed
	 * signature ends as `key_not_resolved`: its cryptographic value is never checked.
	 *
	 * @param \WP_REST_Request $request Request.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return string Why the request is not authenticated.
	 */
	private function check_request( \WP_REST_Request $request ): string {
		$input     = (string) $request->get_header( 'Signature-Input' );
		$signature = (string) $request->get_header( 'Signature' );
		if ( '' === $input || '' === $signature ) {
			return 'signature_missing';
		}

		$body     = (string) $request->get_body();
		$required = array( '@method', '@authority', '@path' );
		if ( array() !== $request->get_query_params() ) {
			$required[] = '@query';
		}
		if ( '' !== $body ) {
			array_push( $required, 'content-digest', 'content-type' );
		}
		foreach ( array( 'idempotency-key', 'ucp-agent', 'signature-agent' ) as $header ) {
			if ( null !== $request->get_header( $header ) ) {
				$required[] = $header;
			}
		}

		// A request may carry several signatures; one that passes is enough.
		$code = 'signature_invalid';
		preg_match_all( '/(?:^|,)[ \t]*+([a-z*][a-z0-9_.*-]*+)=\( *+((?:' . self::COMPONENT . ' *+)*+)\)/', $input, $members, PREG_SET_ORDER );
		foreach ( $members as $member ) {
			if ( ! preg_match( '/(?:^|,)[ \t]*' . preg_quote( $member[1], '/' ) . '=:[A-Za-z0-9+\/]+=*:/', $signature ) ) {
				continue;
			}

			$covered = array();
			preg_match_all( '/' . self::COMPONENT . '/', $member[2], $components, PREG_SET_ORDER );
			foreach ( $components as $component ) {
				// Parameters change what is covered. Only `signature-agent` is specified with one.
				if ( '' === $component[2] || 'signature-agent' === $component[1] ) {
					$covered[] = $component[1];
				}
			}

			if ( array() !== array_diff( $required, $covered ) ) {
				$code = 'coverage_insufficient';
				continue;
			}

			if ( in_array( 'content-digest', $covered, true ) ) {
				preg_match( '/(?:^|,)[ \t]*sha-256=:([A-Za-z0-9+\/=]*):/', (string) $request->get_header( 'Content-Digest' ), $digest );
				if ( ! hash_equals( self::sha256( $body ), $digest[1] ?? '' ) ) {
					$code = 'digest_mismatch';
					continue;
				}
			}

			return 'key_not_resolved';
		}

		return $code;
	}

	/**
	 * Base64 of the SHA-256 digest of a body.
	 *
	 * @param string $body Raw body.
	 * @return string
	 */
	private static function sha256( string $body ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		return base64_encode( hash( 'sha256', $body, true ) );
	}
}
