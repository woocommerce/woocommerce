<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\StoreApi\Utilities\Ucp;

/**
 * Fingerprints a UCP request, binding an `Idempotency-Key` to the payload it was first used with.
 *
 * Covers the method, the resolved route — which carries the cart id — and the body. The body
 * enters the hash as the raw bytes `Content-Digest` covers, per
 * https://ucp.dev/2026-04-08/specification/signatures/#replay-protection.
 */
class RequestFingerprint {
	/**
	 * Fingerprint a request.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @param string           $version UCP version the request is served under, so a key replayed under another version is not answered with this one's response.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return string 64 character hex digest.
	 */
	public static function compute( \WP_REST_Request $request, string $version = Utils::VERSION ): string {
		// Utils::VERSION adds nothing, so fingerprints stored before versions were negotiated still match.
		$prefix = Utils::VERSION === $version ? '' : $version . "\n";

		return hash(
			'sha256',
			$prefix . strtoupper( (string) $request->get_method() ) . "\n" . (string) $request->get_route() . "\n" . (string) $request->get_body()
		);
	}
}
