<?php
/**
 * Lets one CAPTCHA answer cover every review sent together.
 *
 * @package WooCommerce\Classes
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\OrderReviews;

defined( 'ABSPATH' ) || exit;

/**
 * Reuses a CAPTCHA service's approval while the reviews of one submission are saved.
 *
 * Plugins check the CAPTCHA for every review, but services accept each code only once.
 *
 * @since 11.5.0
 * @internal
 */
final class CaptchaResponses {

	/**
	 * Approved responses, keyed by request.
	 *
	 * @var array<string, array>
	 */
	private array $approved = array();

	/**
	 * Start reusing approvals.
	 *
	 * @since 11.5.0
	 */
	public function start(): void {
		add_filter( 'pre_http_request', array( $this, 'reuse' ), 10, 3 );
		add_filter( 'http_response', array( $this, 'remember' ), 10, 3 );
	}

	/**
	 * Stop reusing approvals and forget them.
	 *
	 * @since 11.5.0
	 */
	public function stop(): void {
		remove_filter( 'pre_http_request', array( $this, 'reuse' ), 10 );
		remove_filter( 'http_response', array( $this, 'remember' ), 10 );
		$this->approved = array();
	}

	/**
	 * Answer a repeated check with the approval already received.
	 *
	 * @since 11.5.0
	 *
	 * @param mixed $response False, or a response another callback set.
	 * @param mixed $args     Request arguments.
	 * @param mixed $url      Request URL.
	 * @return mixed
	 */
	public function reuse( $response, $args, $url ) {
		return false === $response ? ( $this->approved[ self::key( $args, $url ) ] ?? false ) : $response;
	}

	/**
	 * Keep the response when a CAPTCHA service approved the code.
	 *
	 * @since 11.5.0
	 *
	 * @param mixed $response HTTP response.
	 * @param mixed $args     Request arguments.
	 * @param mixed $url      Request URL.
	 * @return mixed
	 */
	public function remember( $response, $args, $url ) {
		if ( ! is_array( $response ) || ! is_string( $url ) ) {
			return $response;
		}

		// Cloudflare, Google, hCaptcha and Friendly Captcha all name this endpoint the same.
		$is_check = 'siteverify' === basename( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		$body     = $is_check ? json_decode( wp_remote_retrieve_body( $response ), true ) : null;
		$approved = is_array( $body ) && true === ( $body['success'] ?? null );

		/**
		 * Filter whether a response approves a single-use CAPTCHA code.
		 *
		 * When it does, the same request gets the same response for the other reviews sent together
		 * from the Review Order page.
		 *
		 * @since 11.5.0
		 *
		 * @param bool   $approved Whether the response approves a CAPTCHA code.
		 * @param array  $response HTTP response, as `wp_remote_request()` returns it.
		 * @param string $url      Request URL.
		 */
		if ( true === apply_filters( 'woocommerce_review_order_captcha_approved', $approved, $response, $url ) ) {
			$this->approved[ self::key( $args, $url ) ] = $response;
		}
		return $response;
	}

	/**
	 * Identify a request, so only an identical one gets the same response.
	 *
	 * @param mixed $args Request arguments.
	 * @param mixed $url  Request URL.
	 * @return string
	 */
	private static function key( $args, $url ): string {
		return md5( (string) wp_json_encode( array( $url, $args['method'] ?? '', $args['body'] ?? '' ) ) );
	}
}
