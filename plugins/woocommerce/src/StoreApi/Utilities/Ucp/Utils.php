<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\StoreApi\Utilities\Ucp;

use Automattic\WooCommerce\StoreApi\Utilities\JsonWebToken;
use Automattic\WooCommerce\Utilities\FeaturesUtil;

/**
 * Shared helpers for the UCP (Universal Commerce Protocol) routes.
 */
class Utils {
	/**
	 * UCP specification version these routes implement.
	 */
	const VERSION = '2026-04-08';

	/**
	 * Feature id gating the UCP routes, stored as `woocommerce_feature_ucp_enabled`.
	 */
	const FEATURE_ID = 'ucp';

	/**
	 * Capability served by `POST /catalog/search`.
	 */
	const CAPABILITY_CATALOG_SEARCH = 'dev.ucp.shopping.catalog.search';

	/**
	 * Capability served by `POST /catalog/lookup` and `POST /catalog/product`.
	 */
	const CAPABILITY_CATALOG_LOOKUP = 'dev.ucp.shopping.catalog.lookup';

	/**
	 * Capability served by the `/carts` routes.
	 */
	const CAPABILITY_CART = 'dev.ucp.shopping.cart';

	/**
	 * Capability served by the `/checkout-sessions` routes.
	 */
	const CAPABILITY_CHECKOUT = 'dev.ucp.shopping.checkout';

	/**
	 * Extension of the cart and checkout capabilities that takes discount codes.
	 */
	const CAPABILITY_DISCOUNT = 'dev.ucp.shopping.discount';

	/**
	 * ISO 4217 minor units that aren't 2, by currency code. Null for codes WooCommerce lists that ISO 4217 has no minor unit for.
	 */
	const CURRENCY_MINOR_UNITS = array(
		'BHD' => 3,
		'BIF' => 0,
		'BTC' => null,
		'BYR' => 0,
		'CLP' => 0,
		'DJF' => 0,
		'GNF' => 0,
		'IQD' => 3,
		'IRT' => null,
		'ISK' => 0,
		'JOD' => 3,
		'JPY' => 0,
		'KMF' => 0,
		'KRW' => 0,
		'KWD' => 3,
		'LYD' => 3,
		'OMR' => 3,
		'PRB' => null,
		'PYG' => 0,
		'RWF' => 0,
		'TND' => 3,
		'UGX' => 0,
		'VND' => 0,
		'VUV' => 0,
		'XAF' => 0,
		'XOF' => 0,
		'XPF' => 0,
	);

	/**
	 * How long a cart or checkout id lasts from creation, in seconds.
	 *
	 * @return int
	 */
	public static function session_lifetime(): int {
		/**
		 * Filters how long a UCP cart or checkout id lasts from creation, in seconds.
		 *
		 * Keep it at or below the lifetime of the `continue_url` link, which is 48 hours from the response
		 * that carried it unless `wc_session_expiration` changes it. Above that, a link the buyer was given
		 * earlier stops opening the cart while the id still works.
		 *
		 * @since 11.4.0
		 *
		 * @param int $seconds Lifetime, raised to one minute if shorter. Default three hours.
		 */
		$lifetime = (int) apply_filters( 'woocommerce_ucp_session_lifetime', 3 * HOUR_IN_SECONDS );

		// The floor keeps a token from expiring within the request that minted it.
		return $lifetime > 0 ? max( MINUTE_IN_SECONDS, $lifetime ) : 3 * HOUR_IN_SECONDS;
	}

	/**
	 * Mint the id of a cart or checkout session.
	 *
	 * Signed with a secret of its own, so it is no Store API `Cart-Token` and no `session` link token.
	 *
	 * @param string $customer_id Key of the WooCommerce session the id addresses.
	 * @param int    $expiration Unix time the id stops working.
	 * @return string
	 */
	public static function session_id( string $customer_id, int $expiration ): string {
		return JsonWebToken::create(
			array(
				'user_id' => $customer_id,
				'exp'     => $expiration,
				'iss'     => 'ucp',
			),
			self::session_id_secret()
		);
	}

	/**
	 * Read the session key and expiry out of a cart or checkout id.
	 *
	 * @param string $id Cart or checkout id.
	 * @return array{user_id: string, exp: int} Both empty unless the id is signed here and has not expired.
	 */
	public static function session_id_payload( string $id ): array {
		$payload = JsonWebToken::validate( $id, self::session_id_secret() ) ? ( JsonWebToken::get_parts( $id )->payload ?? null ) : null;

		if ( 'ucp' !== ( $payload->iss ?? '' ) ) {
			return array(
				'user_id' => '',
				'exp'     => 0,
			);
		}

		return array(
			'user_id' => (string) ( $payload->user_id ?? '' ),
			'exp'     => (int) ( $payload->exp ?? 0 ),
		);
	}

	/**
	 * Secret the cart and checkout ids are signed with.
	 *
	 * @return string
	 */
	private static function session_id_secret(): string {
		return 'ucp@' . wp_salt();
	}

	/**
	 * Whether the UCP routes are registered.
	 *
	 * @return bool
	 */
	public static function is_enabled(): bool {
		return FeaturesUtil::feature_is_enabled( self::FEATURE_ID );
	}

	/**
	 * Whether the checkout routes are served.
	 *
	 * They take guest orders only and create no account, so a store that requires one serves none of them.
	 *
	 * @return bool
	 */
	public static function is_checkout_enabled(): bool {
		return ! WC()->checkout()->is_registration_required();
	}

	/**
	 * Build the `ucp` envelope every UCP response carries.
	 *
	 * UCP requires `capabilities` to name only what is relevant to the operation being
	 * answered: its own capability, and the extensions declared on it.
	 *
	 * @param string $capability One of the CAPABILITY_* constants.
	 * @param string $status Response status, `success` or `error`.
	 * @return array
	 */
	public static function response_metadata( string $capability, string $status ): array {
		$declarations = self::capability_declarations();
		$capabilities = array( $capability => array( $declarations[ $capability ] ?? array( 'version' => self::VERSION ) ) );

		foreach ( $declarations as $name => $declaration ) {
			if ( in_array( $capability, $declaration['extends'] ?? array(), true ) ) {
				$capabilities[ $name ] = array( $declaration );
			}
		}

		return array(
			'version'      => self::VERSION,
			'status'       => $status,
			'capabilities' => $capabilities,
		);
	}

	/**
	 * Spec and schema references for every capability the store serves, keyed by capability name.
	 *
	 * @return array
	 */
	public static function capability_declarations(): array {
		$declarations = array(
			self::CAPABILITY_CATALOG_SEARCH => array(
				'version' => self::VERSION,
				'spec'    => 'https://ucp.dev/' . self::VERSION . '/specification/catalog/search',
				'schema'  => 'https://ucp.dev/' . self::VERSION . '/schemas/shopping/catalog_search.json',
			),
			self::CAPABILITY_CATALOG_LOOKUP => array(
				'version' => self::VERSION,
				'spec'    => 'https://ucp.dev/' . self::VERSION . '/specification/catalog/lookup',
				'schema'  => 'https://ucp.dev/' . self::VERSION . '/schemas/shopping/catalog_lookup.json',
			),
			self::CAPABILITY_CART           => array(
				'version' => self::VERSION,
				'spec'    => 'https://ucp.dev/' . self::VERSION . '/specification/cart',
				'schema'  => 'https://ucp.dev/' . self::VERSION . '/schemas/shopping/cart.json',
			),
			self::CAPABILITY_CHECKOUT       => array(
				'version' => self::VERSION,
				'spec'    => 'https://ucp.dev/' . self::VERSION . '/specification/checkout',
				'schema'  => 'https://ucp.dev/' . self::VERSION . '/schemas/shopping/checkout.json',
			),
		);

		if ( ! self::is_checkout_enabled() ) {
			unset( $declarations[ self::CAPABILITY_CHECKOUT ] );
		}

		// A store with coupons turned off has no code to apply.
		if ( wc_coupons_enabled() ) {
			$declarations[ self::CAPABILITY_DISCOUNT ] = array(
				'version' => self::VERSION,
				'extends' => array_values( array_intersect( array( self::CAPABILITY_CART, self::CAPABILITY_CHECKOUT ), array_keys( $declarations ) ) ),
				'spec'    => 'https://ucp.dev/' . self::VERSION . '/specification/discount',
				'schema'  => 'https://ucp.dev/' . self::VERSION . '/schemas/shopping/discount.json',
			);
		}

		return $declarations;
	}

	/**
	 * Build a UCP error response.
	 *
	 * The envelope shape every route shares. `$status` follows the UCP split: a malformed
	 * request keeps a non-2xx status, a valid request that ends in a refusal is a business
	 * outcome reported at 200 through `ucp.status` and `messages`.
	 *
	 * @param string $capability One of the CAPABILITY_* constants.
	 * @param string $code Error code.
	 * @param string $message Error message.
	 * @param string $severity Error severity.
	 * @param int    $status HTTP status.
	 * @param string $path JSONPath of the offending field.
	 * @return \WP_REST_Response
	 */
	public static function error_response( string $capability, string $code, string $message, string $severity, int $status, string $path = '$' ): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'ucp'      => self::response_metadata( $capability, 'error' ),
				'messages' => array(
					array(
						'type'         => 'error',
						'code'         => $code,
						'content'      => $message,
						'severity'     => $severity,
						'path'         => $path,
						'content_type' => 'plain',
					),
				),
			),
			$status
		);
	}

	/**
	 * Refuse a request that brought a body or form fields under anything other than a JSON content type.
	 *
	 * A UCP request is a JSON document, so a form or query payload is never read in its
	 * place. A bare request, such as a `cancel`, carries nothing and is not refused.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @param string           $capability One of the CAPABILITY_* constants.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return \WP_REST_Response|null The 415 refusal, or null when the request may be read.
	 */
	public static function refuse_non_json_payload( \WP_REST_Request $request, string $capability ): ?\WP_REST_Response {
		if ( $request->is_json_content_type() ) {
			return null;
		}

		if ( '' === trim( (string) $request->get_body() ) && array() === $request->get_body_params() ) {
			return null;
		}

		return self::error_response( $capability, 'VALIDATION_ERROR', __( 'UCP requests must be sent as application/json.', 'woocommerce' ), 'recoverable', 415 );
	}

	/**
	 * Refuse a request whose `UCP-Agent` header names a protocol version other than VERSION.
	 *
	 * No `supported_versions` are published, so only an exact match is served. A header without a version is not refused.
	 * https://ucp.dev/2026-04-08/specification/overview/#request-time-validation
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @param string           $capability One of the CAPABILITY_* constants.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return \WP_REST_Response|null The 422 refusal, or null when the version is served.
	 */
	public static function refuse_unsupported_version( \WP_REST_Request $request, string $capability ): ?\WP_REST_Response {
		$version = self::quoted_header_parameter( (string) $request->get_header( 'UCP-Agent' ), 'version' );

		if ( '' === $version || self::VERSION === $version ) {
			return null;
		}

		return self::error_response(
			$capability,
			'version_unsupported',
			/* translators: 1: protocol version the agent asked for, 2: protocol version the store implements. */
			sprintf( __( 'UCP version %1$s is not supported. This store implements version %2$s.', 'woocommerce' ), $version, self::VERSION ),
			'unrecoverable',
			422
		);
	}

	/**
	 * Unescaped value of one double-quoted parameter, matched by its exact name.
	 *
	 * A match counts only outside quotes, at the start of the header or after whitespace, a semicolon or a comma.
	 * A repeated name resolves to its last occurrence, as RFC 8941 requires for a dictionary key.
	 *
	 * @param string $header Header value.
	 * @param string $name   Parameter name.
	 * @return string Empty when the parameter is absent.
	 */
	public static function quoted_header_parameter( string $header, string $name ): string {
		// Each match is one whole quoted string, `\"` and `\\` escapes included, so text inside a value is never read as a parameter.
		preg_match_all( '/"((?:[^"\\\\]++|\\\\.)*+)"/', $header, $strings, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );

		$prefix = $name . '=';
		$value  = '';
		foreach ( $strings as $string ) {
			$start = $string[0][1] - strlen( $prefix );
			if ( $start < 0 || substr( $header, $start, strlen( $prefix ) ) !== $prefix ) {
				continue;
			}

			if ( 0 === $start || false !== strpos( " \t;,", $header[ $start - 1 ] ) ) {
				// Keep scanning rather than return: the last matching occurrence wins.
				$value = strtr(
					$string[1][0],
					array(
						'\\"'  => '"',
						'\\\\' => '\\',
					)
				);
			}
		}

		return $value;
	}

	/**
	 * Read a parameter from the JSON document alone.
	 *
	 * `get_param()` would also resolve it from the form body or the query string. UCP defines
	 * the request as the document, so nothing carried elsewhere is allowed to act.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @param string           $name Parameter name.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return mixed|null The value, or null when the document has none.
	 */
	public static function json_param( \WP_REST_Request $request, string $name ) {
		$params = $request->get_json_params();

		return is_array( $params ) && array_key_exists( $name, $params ) ? $params[ $name ] : null;
	}

	/**
	 * Translate a cart error code into the UCP code closest to it.
	 *
	 * The cart names more reasons than UCP does, so the ones an agent can act on
	 * differently — retry smaller, fix the quantity, or re-read the cart — stay apart
	 * and the rest collapse.
	 *
	 * @param string $code Store API or stock reservation error code.
	 * @param string $fallback UCP code for a cart error UCP has no closer name for.
	 * @return string One of `out_of_stock`, `not_found`, `invalid_quantity` or the fallback.
	 */
	public static function cart_error_code( string $code, string $fallback = 'item_unavailable' ): string {
		switch ( $code ) {
			case 'woocommerce_rest_product_out_of_stock':
			case 'woocommerce_rest_product_partially_out_of_stock':
			case 'woocommerce_rest_product_too_many_in_cart':
			case 'woocommerce_product_out_of_stock':
			case 'woocommerce_product_not_enough_stock':
				return 'out_of_stock';
			case 'woocommerce_rest_cart_invalid_key':
				return 'not_found';
			case 'woocommerce_rest_product_invalid_quantity':
			case 'invalid_quantity':
			case 'readonly_quantity':
				return 'invalid_quantity';
			default:
				return $fallback;
		}
	}

	/**
	 * Get a currency's ISO 4217 minor unit, the number of decimals UCP reads amounts in.
	 *
	 * @since 11.5.0
	 *
	 * @param string $currency Currency code.
	 * @return int|null Null when ISO 4217 has none for the code.
	 */
	public static function currency_minor_unit( string $currency ): ?int {
		$currency = strtoupper( $currency );
		return array_key_exists( $currency, self::CURRENCY_MINOR_UNITS ) ? self::CURRENCY_MINOR_UNITS[ $currency ] : 2;
	}

	/**
	 * Get the store currency's minor unit when the store's number of decimals, which UCP amounts are given in, differs from it.
	 *
	 * @since 11.5.0
	 *
	 * @return int|null Null when they match, or when the currency has no ISO 4217 minor unit.
	 */
	public static function mismatched_minor_unit(): ?int {
		$minor_unit = self::currency_minor_unit( get_woocommerce_currency() );
		return null !== $minor_unit && wc_get_price_decimals() !== $minor_unit ? $minor_unit : null;
	}

	/**
	 * Add a warning to a UCP response while its amounts are not in the currency's minor unit.
	 *
	 * @since 11.5.0
	 *
	 * @param \WP_REST_Response $response UCP response.
	 * @return \WP_REST_Response
	 */
	public static function add_minor_unit_warning( \WP_REST_Response $response ): \WP_REST_Response {
		$minor_unit = self::mismatched_minor_unit();
		$data       = $response->get_data();
		if ( null === $minor_unit || ! is_array( $data ) ) {
			return $response;
		}

		$data['messages']   = is_array( $data['messages'] ?? null ) ? $data['messages'] : array();
		$data['messages'][] = array(
			'type'         => 'warning',
			'code'         => 'amounts_not_in_minor_unit',
			'content'      => sprintf(
				/* translators: 1: number of decimals the amounts are given in, 2: currency code, 3: the currency's ISO 4217 minor unit. */
				__( 'Amounts in this response are in %1$d decimals, but the minor unit of %2$s is %3$d decimals, so they may be misread.', 'woocommerce' ),
				wc_get_price_decimals(),
				get_woocommerce_currency(),
				$minor_unit
			),
			'content_type' => 'plain',
		);
		$response->set_data( $data );

		return $response;
	}
}
