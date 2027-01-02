<?php
declare( strict_types=1 );
namespace Automattic\WooCommerce\StoreApi;

use Automattic\WooCommerce\StoreApi\Utilities\RateLimits;
use Automattic\WooCommerce\StoreApi\Utilities\CartTokenUtils;
use Automattic\WooCommerce\Utilities\FeaturesUtil;

/**
 * Authentication class.
 */
class Authentication {
	/**
	 * Whether apply_rate_limiting() sends RateLimit headers.
	 *
	 * @var bool
	 */
	private $send_rate_limit_headers = true;

	/**
	 * Whether apply_rate_limiting() may use the cached counter instead of reading it from the database.
	 *
	 * @var bool
	 */
	private $use_cached_rate_limit = true;

	/**
	 * Hook into WP lifecycle events. This is hooked by the StoreAPI class on `rest_api_init`.
	 */
	public function init() {
		// Core's /batch/v1 also reaches Store API routes, so this runs for every REST request.
		add_filter( 'rest_request_before_callbacks', array( $this, 'sanitize_batch_request' ), 10, 3 );
		add_filter( 'rest_request_before_callbacks', array( $this, 'rate_limit_checkout_request' ), 10, 3 );

		// UCP routes get rate limiting only: the other filters below assume a browser client with a nonce.
		if ( 0 === stripos( $GLOBALS['wp']->query_vars['rest_route'] ?? '', '/wc/ucp/' ) ) {
			add_filter( 'rest_authentication_errors', array( $this, 'rate_limit_ucp_request' ) );
			add_filter( 'rest_authentication_errors', array( $this, 'opt_in_checkout_endpoint' ), 9, 1 );
			return;
		}

		if ( ! $this->is_request_to_store_api() ) {
			return;
		}
		add_filter( 'rest_authentication_errors', array( $this, 'check_authentication' ) );
		add_filter( 'rest_authentication_errors', array( $this, 'opt_in_checkout_endpoint' ), 9, 1 );
		add_action( 'set_logged_in_cookie', array( $this, 'set_logged_in_cookie' ) );
		add_filter( 'rest_pre_serve_request', array( $this, 'send_cors_headers' ), 10, 4 );
		add_filter( 'rest_allowed_cors_headers', array( $this, 'allowed_cors_headers' ) );
		add_filter( 'rest_exposed_cors_headers', array( $this, 'exposed_cors_headers' ) );

		// Remove the default CORS headers--we will add our own.
		remove_filter( 'rest_pre_serve_request', 'rest_send_cors_headers' );
	}

	/**
	 * Stop batch requests from passing untrusted nonces to Store API routes.
	 *
	 * Core's /batch/v1 can't run Store API requests. The Store API batch keeps sub-request nonces, which come from
	 * request data, only when it was sent as JSON or with its own Nonce header. A link or cross-site form can't do either.
	 *
	 * @since 11.4.0
	 * @param mixed            $result  Response to replace the requested version with.
	 * @param array            $handler Route handler used for the request.
	 * @param \WP_REST_Request $request Request used to generate the response.
	 * @phpstan-param mixed            $handler
	 * @phpstan-param mixed            $request
	 * @return mixed
	 */
	public function sanitize_batch_request( $result, $handler, $request ) {
		$callback = is_array( $handler ) ? ( $handler['callback'] ?? null ) : null;
		$requests = $request instanceof \WP_REST_Request ? $request->get_param( 'requests' ) : null;

		if ( ! is_array( $callback ) || ! is_array( $requests ) ) {
			return $result;
		}

		if ( $callback[0] instanceof \WP_REST_Server && 'serve_batch_request_v1' === ( $callback[1] ?? '' ) ) {
			foreach ( $requests as $sub_request ) {
				$path = isset( $sub_request['path'] ) && is_string( $sub_request['path'] ) ? wp_parse_url( $sub_request['path'], PHP_URL_PATH ) : null;

				if ( is_string( $path ) && 0 === stripos( $path, '/wc/store/' ) ) {
					return new \WP_Error( 'woocommerce_rest_invalid_path', __( 'Store API requests must use the Store API batch endpoint.', 'woocommerce' ), array( 'status' => 400 ) );
				}
			}

			return $result;
		}

		$content_type = $request->get_content_type();

		if ( ! $callback[0] instanceof Routes\V1\Batch || $request->get_header( 'Nonce' ) || 'application/json' === trim( $content_type['value'] ?? '' ) ) {
			return $result;
		}

		foreach ( $requests as $index => $sub_request ) {
			foreach ( array_keys( (array) ( $sub_request['headers'] ?? array() ) ) as $name ) {
				if ( 'nonce' === \WP_REST_Request::canonicalize_header_name( (string) $name ) ) {
					unset( $requests[ $index ]['headers'][ $name ] );
				}
			}
		}

		$request->set_param( 'requests', $requests );

		return $result;
	}

	/**
	 * Add allowed cors headers for store API headers.
	 *
	 * @param array $allowed_headers Allowed headers.
	 * @return array
	 */
	public function allowed_cors_headers( $allowed_headers ) {
		$allowed_headers[] = 'Cart-Token';
		$allowed_headers[] = 'Nonce';
		return $allowed_headers;
	}

	/**
	 * Use the Store API session handler when a valid Cart-Token is present.
	 *
	 * @since 10.6.0
	 * @param string $handler Session handler class name.
	 * @return string
	 */
	public function maybe_use_store_api_session_handler( $handler ): string {
		if ( ! WC()->is_store_api_request() && ! $this->has_store_api_route_as_get_parameter() ) {
			return $handler;
		}

		$cart_token = CartTokenUtils::get_request_cart_token();
		if ( $cart_token && CartTokenUtils::validate_cart_token( $cart_token ) ) {
			return SessionHandler::class;
		}
		return $handler;
	}

	/**
	 * Expose Store API headers in CORS responses.
	 * We're explicitly exposing the Cart-Token, not the nonce. Only one of them is needed.
	 *
	 * @param array $exposed_headers Exposed headers.
	 * @return array
	 */
	public function exposed_cors_headers( $exposed_headers ) {
		$exposed_headers[] = 'Cart-Token';
		return $exposed_headers;
	}

	/**
	 * Add CORS headers to a response object.
	 *
	 * These checks prevent access to the Store API from non-allowed origins. By default, the WordPress REST API allows
	 * access from any origin. Because some Store API routes return PII, we need to add our own CORS headers.
	 *
	 * Allowed origins can be changed using the WordPress `allowed_http_origins` or `allowed_http_origin` filters if
	 * access needs to be granted to other domains.
	 *
	 * Users of valid Cart Tokens are also allowed access from any origin, without browser credentials unless the origin is allowed.
	 *
	 * @param bool              $served Whether the request has already been served.
	 * @param \WP_REST_Response $result The response object.
	 * @param \WP_REST_Request  $request The request object.
	 * @param \WP_REST_Server   $server The REST server instance.
	 * @return bool
	 */
	public function send_cors_headers( $served, $result, $request, $server ) {
		$origin = get_http_origin();

		if ( 'null' !== $origin ) {
			$origin = esc_url_raw( $origin );
		}
		$allowed_origin = is_allowed_http_origin( $origin );

		// Send standard CORS headers.
		$server->send_header( 'Access-Control-Allow-Methods', 'OPTIONS, GET, POST, PUT, PATCH, DELETE' );
		if ( $allowed_origin ) {
			$server->send_header( 'Access-Control-Allow-Credentials', 'true' );
		}
		$server->send_header( 'Vary', 'Origin', false );

		// Allow preflight requests, certain http origins, and any origin if a cart token is present. Preflight requests
		// are allowed because we'll be unable to validate cart token headers at that point.
		if ( $this->is_preflight() || CartTokenUtils::validate_cart_token( $this->get_cart_token( $request ) ) || $allowed_origin ) {
			$server->send_header( 'Access-Control-Allow-Origin', $origin );
		}

		// Exit early during preflight requests. This is so someone cannot access API data by sending an OPTIONS request
		// with preflight headers and a _GET property to override the method.
		if ( $this->is_preflight() ) {
			exit;
		}

		return $served;
	}

	/**
	 * Checks if the request has a store API route as a GET `rest_route` parameter.
	 *
	 * @since 10.6.0
	 * @return bool
	 */
	protected function has_store_api_route_as_get_parameter(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Store API
		if ( ! isset( $_GET['rest_route'] ) || ! is_string( $_GET['rest_route'] ) ) {
			return false;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Store API context check.
		$rest_route = rawurldecode( esc_url_raw( wp_unslash( $_GET['rest_route'] ) ) );
		return 0 === stripos( $rest_route, '/wc/store/' );
	}

	/**
	 * Is the request a preflight request? Checks the request method
	 *
	 * @return boolean
	 */
	protected function is_preflight() {
		return isset( $_SERVER['REQUEST_METHOD'], $_SERVER['HTTP_ACCESS_CONTROL_REQUEST_METHOD'], $_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS'], $_SERVER['HTTP_ORIGIN'] ) && 'OPTIONS' === $_SERVER['REQUEST_METHOD'];
	}

	/**
	 * Gets the cart token from the request header.
	 *
	 * @param \WP_REST_Request $request Deprecated since 11.1.0. Unused; kept for subclasses.
	 * @return string
	 */
	protected function get_cart_token( \WP_REST_Request $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Signature kept for backwards compatibility.
		return CartTokenUtils::get_request_cart_token();
	}

	/**
	 * The Store API does not require authentication.
	 *
	 * @param \WP_Error|mixed $result Error from another authentication handler, null if we should handle it, or another value if not.
	 * @return \WP_Error|null|bool
	 */
	public function check_authentication( $result ) {
		// Enable Rate Limiting for logged-in users without 'edit posts' capability.
		if ( ! current_user_can( 'edit_posts' ) ) {
			$result = $this->apply_rate_limiting( $result );
		}

		// Pass through errors from other authentication methods used before this one.
		return ! empty( $result ) ? $result : true;
	}

	/**
	 * Applies Store API rate limiting to a UCP request, passing any other authentication result through unchanged.
	 *
	 * @since 11.4.0
	 * @param \WP_Error|mixed $result Error from another authentication handler, null if we should handle it, or another value if not.
	 * @return \WP_Error|mixed
	 */
	public function rate_limit_ucp_request( $result ) {
		return current_user_can( 'edit_posts' ) ? $result : $this->apply_rate_limiting( $result );
	}

	/**
	 * When the login cookies are set, they are not available until the next page reload. For the Store API, specifically
	 * for returning updated nonces, we need this to be available immediately.
	 *
	 * @param string $logged_in_cookie The value for the logged in cookie.
	 */
	public function set_logged_in_cookie( $logged_in_cookie ) {
		if ( ! defined( 'LOGGED_IN_COOKIE' ) ) {
			return;
		}
		$_COOKIE[ LOGGED_IN_COOKIE ] = $logged_in_cookie;
	}

	/**
	 * Opt in to rate limiting for the checkout endpoint.
	 *
	 * @param \WP_Error|mixed $result Error from another authentication handler, null if we should handle it, or another value if not.
	 * @return \WP_Error|null|bool
	 */
	public function opt_in_checkout_endpoint( $result ) {
		$route = $GLOBALS['wp']->query_vars['rest_route'] ?? '';

		// Of the UCP checkout routes only complete places an order, so only it is matched.
		$is_checkout = $this->is_store_api_checkout_route( $route )
			|| preg_match( '#^/wc/ucp/v\d+/checkout-sessions/[^/]+/complete/?$#i', $route );

		if (
			FeaturesUtil::feature_is_enabled( 'rate_limit_checkout' )
			&& $is_checkout
			&& $this->is_only_post_request()
		) {
			add_filter( 'woocommerce_store_api_rate_limit_options', array( $this, 'get_checkout_rate_limit_options' ), 1, 1 );
		}
		return $result;
	}

	/**
	 * Set the rate limit options used for requests that place an order.
	 *
	 * @internal
	 *
	 * @since 11.5.0
	 * @param array|mixed $options Rate limit options.
	 * @return array
	 */
	public function get_checkout_rate_limit_options( $options ) {
		$options            = is_array( $options ) ? $options : array();
		$options['enabled'] = true;
		$options['limit']   = 3;
		$options['seconds'] = 60;

		return $options;
	}

	/**
	 * Apply the checkout rate limit to a checkout request that opt_in_checkout_endpoint() did not see.
	 *
	 * That method reads the requested URL, which for a batch is the batch route, so checkout requests inside a batch
	 * were never counted. Each one now counts against the same limit as a checkout request sent on its own.
	 *
	 * @internal
	 *
	 * @since 11.5.0
	 * @param mixed            $result  Response to replace the requested version with.
	 * @param array            $handler Route handler used for the request.
	 * @param \WP_REST_Request $request Request used to generate the response.
	 * @phpstan-param mixed            $handler
	 * @phpstan-param mixed            $request
	 * @return mixed
	 */
	public function rate_limit_checkout_request( $result, $handler, $request ) {
		$options_callback = array( $this, 'get_checkout_rate_limit_options' );

		if (
			! $request instanceof \WP_REST_Request
			|| 'POST' !== $request->get_method()
			|| ! $this->is_request_to_store_api()
			|| ! $this->is_store_api_checkout_route( $request->get_route() )
			|| ! FeaturesUtil::feature_is_enabled( 'rate_limit_checkout' )
			|| current_user_can( 'edit_posts' )
			// Already on means opt_in_checkout_endpoint() matched the URL, so the request was already counted.
			|| $this->is_checkout_rate_limit_on()
		) {
			return $result;
		}

		add_filter( 'woocommerce_store_api_rate_limit_options', $options_callback, 1, 1 );
		// Inside a batch the headers would land on the batch response, so send them only when the URL is the checkout route.
		$this->send_rate_limit_headers = $this->is_store_api_checkout_route( $GLOBALS['wp']->query_vars['rest_route'] ?? '' );
		// Other requests may have used the limit since this process cached the counter, for example during a slow batch.
		$this->use_cached_rate_limit = false;
		try {
			return $this->apply_rate_limiting( $result );
		} finally {
			$this->send_rate_limit_headers = true;
			$this->use_cached_rate_limit   = true;
			remove_filter( 'woocommerce_store_api_rate_limit_options', $options_callback, 1 );
		}
	}

	/**
	 * Check if a REST route is a Store API checkout route.
	 *
	 * @param string|mixed $route REST route.
	 * @return bool
	 */
	private function is_store_api_checkout_route( $route ): bool {
		return is_string( $route ) && 0 === stripos( $route, '/wc/store/' ) && 1 === preg_match( '#/wc/store(?:/v\d+)?/checkout#i', $route );
	}

	/**
	 * Check if the checkout rate limit options are applied to the request being rate limited.
	 *
	 * @return bool
	 */
	private function is_checkout_rate_limit_on(): bool {
		return false !== has_filter( 'woocommerce_store_api_rate_limit_options', array( $this, 'get_checkout_rate_limit_options' ) );
	}

	/**
	 * Applies Rate Limiting to the request, and passes through any errors from other authentication methods used before this one.
	 *
	 * @param \WP_Error|mixed $result Error from another authentication handler, null if we should handle it, or another value if not.
	 * @return \WP_Error|null|bool
	 */
	protected function apply_rate_limiting( $result ) {
		$rate_limiting_options = RateLimits::get_options();

		if ( $rate_limiting_options->enabled ) {
			// The checkout limit has its own counter. In a shared one, whichever limit started the window would apply to both.
			$action_id  = $this->is_checkout_rate_limit_on() ? 'store_api_checkout_' : 'store_api_request_';
			$action_id .= self::get_rate_limiting_id( $rate_limiting_options->proxy_support );

			if ( ! $this->use_cached_rate_limit ) {
				RateLimits::delete_cached( $action_id );
			}

			$retry  = RateLimits::is_exceeded_retry_after( $action_id );
			$server = rest_get_server();
			if ( $this->send_rate_limit_headers ) {
				$server->send_header( 'RateLimit-Limit', $rate_limiting_options->limit );
			}

			if ( false !== $retry ) {
				if ( $this->send_rate_limit_headers ) {
					$server->send_header( 'RateLimit-Remaining', 0 );
					$server->send_header( 'RateLimit-Retry-After', $retry );
					$server->send_header( 'RateLimit-Reset', time() + $retry );
				}

				/**
				 * Fires when the rate limit is exceeded.
				 *
				 * @param string $ip_address The IP address of the request.
				 * @param string $action_id  The grouping identifier to the request.
				 *
				 * @since 8.9.0
				 * @since 9.8.0 Added $action_id parameter.
				 */
				do_action(
					'woocommerce_store_api_rate_limit_exceeded',
					self::get_ip_address( $rate_limiting_options->proxy_support ),
					$action_id
				);

				return new \WP_Error(
					'rate_limit_exceeded',
					sprintf(
						'Too many requests. Please wait %d seconds before trying again.',
						$retry
					),
					array( 'status' => 429 )
				);
			}

			$rate_limit = RateLimits::update_rate_limit( $action_id );
			if ( $this->send_rate_limit_headers ) {
				$server->send_header( 'RateLimit-Remaining', $rate_limit->remaining );
				$server->send_header( 'RateLimit-Reset', $rate_limit->reset );
			}
		}

		return $result;
	}

	/**
	 * Generates the request grouping identifier for the rate limiting.
	 *
	 * @param bool $proxy_support Rate Limiting proxy support.
	 *
	 * @return string
	 */
	protected static function get_rate_limiting_id( bool $proxy_support ): string {

		if ( is_user_logged_in() ) {
			$id = (string) get_current_user_id();
		} else {
			$id = md5( self::get_ip_address( $proxy_support ) );
		}

		/**
		 * Filters the rate limiting identifier.
		 *
		 * @param string $id The rate limiting identifier.
		 *
		 * @since 9.8.0
		 */
		$id = apply_filters( 'woocommerce_store_api_rate_limit_id', $id );

		return sanitize_key( $id );
	}

	/**
	 * Check if is request to the Store API.
	 *
	 * @return bool
	 */
	protected function is_request_to_store_api() {
		if ( empty( $GLOBALS['wp']->query_vars['rest_route'] ) ) {
			return false;
		}
		return 0 === stripos( $GLOBALS['wp']->query_vars['rest_route'], '/wc/store/' );
	}

	/**
	 * Returns true only when the request will be dispatched as a POST.
	 *
	 * WordPress rewrites the REST method from the `_method` query arg or the
	 * `X-HTTP-Method-Override` header before authentication and dispatch, so the raw
	 * REQUEST_METHOD is not what the handler runs as. Resolve the method the same way
	 * WP_REST_Server::serve_request() does, or a non-POST request carrying an override
	 * reaches the order-placing handler while slipping past the limit.
	 *
	 * @see https://github.com/wordpress/gutenberg/blob/trunk/packages/api-fetch/src/middlewares/http-v1.ts#L21-L43
	 *
	 * @return bool
	 */
	private function is_only_post_request() {
		// _method wins over the override header, which wins over the real method, as in core. An empty value is ignored rather than dispatched as a blank method.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read to mirror core's pre-dispatch method resolution, not to process input.
		if ( isset( $_GET['_method'] ) && is_string( $_GET['_method'] ) && '' !== $_GET['_method'] ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$method = sanitize_text_field( wp_unslash( $_GET['_method'] ) );
		} elseif ( ! empty( $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] ) ) {
			$method = sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] ) );
		} else {
			$method = sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) );
		}

		return 'POST' === strtoupper( $method );
	}

	/**
	 * Get current user IP Address.
	 *
	 * X_REAL_IP and CLIENT_IP are custom implementations designed to facilitate obtaining a user's ip through proxies, load balancers etc.
	 *
	 * _FORWARDED_FOR (XFF) request header is a de-facto standard header for identifying the originating IP address of a client connecting to a web server through a proxy server.
	 * Note for X_FORWARDED_FOR, Proxy servers can send through this header like this: X-Forwarded-For: client1, proxy1, proxy2.
	 * Make sure we always only send through the first IP in the list which should always be the client IP.
	 * Documentation at https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/X-Forwarded-For
	 *
	 * Forwarded request header contains information that may be added by reverse proxy servers (load balancers, CDNs, and so on).
	 * Documentation at https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Forwarded
	 * Full RFC at https://datatracker.ietf.org/doc/html/rfc7239
	 *
	 * @param boolean $proxy_support Enables/disables proxy support.
	 *
	 * @return string
	 */
	protected static function get_ip_address( bool $proxy_support = false ) {

		if ( ! $proxy_support ) {
			return self::validate_ip( sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? 'unresolved_ip' ) ) );
		}

		if ( array_key_exists( 'HTTP_X_REAL_IP', $_SERVER ) ) {
			return self::validate_ip( sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_REAL_IP'] ) ) );
		}

		if ( array_key_exists( 'HTTP_CLIENT_IP', $_SERVER ) ) {
			return self::validate_ip( sanitize_text_field( wp_unslash( $_SERVER['HTTP_CLIENT_IP'] ) ) );
		}

		if ( array_key_exists( 'HTTP_X_FORWARDED_FOR', $_SERVER ) ) {
			$ips = explode( ',', sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) );
			if ( is_array( $ips ) && ! empty( $ips ) ) {
				return self::validate_ip( trim( $ips[0] ) );
			}
		}

		if ( array_key_exists( 'HTTP_FORWARDED', $_SERVER ) ) {
			// Using regex instead of explode() for a smaller code footprint.
			// Expected format: Forwarded: for=192.0.2.60;proto=http;by=203.0.113.43,for="[2001:db8:cafe::17]:4711"...
			preg_match(
				'/(?<=for\=)[^;,]*/i', // We catch everything on the first "for" entry, and validate later.
				sanitize_text_field( wp_unslash( $_SERVER['HTTP_FORWARDED'] ) ),
				$matches
			);

			if ( strpos( $matches[0] ?? '', '"[' ) !== false ) { // Detect for ipv6, eg "[ipv6]:port".
				preg_match(
					'/(?<=\[).*(?=\])/i', // We catch only the ipv6 and overwrite $matches.
					$matches[0],
					$matches
				);
			}

			if ( ! empty( $matches ) ) {
				return self::validate_ip( trim( $matches[0] ) );
			}
		}

		return '0.0.0.0';
	}

	/**
	 * Uses filter_var() to validate and return ipv4 and ipv6 addresses
	 * Will return 0.0.0.0 if the ip is not valid. This is done to group and still rate limit invalid ips.
	 *
	 * @param string $ip ipv4 or ipv6 ip string.
	 *
	 * @return string
	 */
	protected static function validate_ip( $ip ) {
		$ip = filter_var(
			$ip,
			FILTER_VALIDATE_IP,
			array( FILTER_FLAG_NO_RES_RANGE, FILTER_FLAG_IPV6 )
		);

		return $ip ?: '0.0.0.0';
	}
}
