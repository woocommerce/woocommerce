<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\StoreApi\Utilities\Ucp;

use Automattic\WooCommerce\Internal\ProductVariations\VariationMatcher;
use Automattic\WooCommerce\StoreApi\Utilities\JsonWebToken;
use Automattic\WooCommerce\Utilities\FeaturesUtil;

/**
 * Shared helpers for the UCP (Universal Commerce Protocol) routes.
 */
class Utils {
	/**
	 * Default UCP specification version.
	 */
	const VERSION = '2026-04-08';

	/**
	 * Feature id gating the UCP routes, stored as `woocommerce_feature_ucp_enabled`.
	 */
	const FEATURE_ID = 'ucp';

	/**
	 * Version the current request is served under.
	 *
	 * @var string
	 */
	private static $negotiated_version = self::VERSION;

	/**
	 * Order line meta holding the catalog id the line was bought under, which later catalog edits must not change.
	 */
	const ITEM_ID_META_KEY = '_ucp_item_id';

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
	 * Extension of the checkout capability that ships to an address and takes a shipping option, from version 2026-08-25.
	 */
	const CAPABILITY_FULFILLMENT = 'dev.ucp.shopping.fulfillment';

	/**
	 * ISO 4217 minor unit of every currency in i18n/currencies.php, by code; a test checks none is missing.
	 * Withdrawn codes keep their last minor unit, and codes ISO 4217 doesn't define are null.
	 * These are not the num_decimals defaults in i18n/locale-info.php, which are per-country display
	 * conventions and differ for some currencies, so don't sync one with the other.
	 */
	const CURRENCY_MINOR_UNITS = array(
		'AED' => 2,
		'AFN' => 2,
		'ALL' => 2,
		'AMD' => 2,
		'ANG' => 2,
		'AOA' => 2,
		'ARS' => 2,
		'AUD' => 2,
		'AWG' => 2,
		'AZN' => 2,
		'BAM' => 2,
		'BBD' => 2,
		'BDT' => 2,
		'BGN' => 2,
		'BHD' => 3,
		'BIF' => 0,
		'BMD' => 2,
		'BND' => 2,
		'BOB' => 2,
		'BRL' => 2,
		'BSD' => 2,
		'BTC' => null,
		'BTN' => 2,
		'BWP' => 2,
		'BYN' => 2,
		'BYR' => 0,
		'BZD' => 2,
		'CAD' => 2,
		'CDF' => 2,
		'CHF' => 2,
		'CHW' => 2,
		'CLP' => 0,
		'CNY' => 2,
		'COP' => 2,
		'CRC' => 2,
		'CUC' => 2,
		'CUP' => 2,
		'CVE' => 2,
		'CZK' => 2,
		'DJF' => 0,
		'DKK' => 2,
		'DOP' => 2,
		'DZD' => 2,
		'EGP' => 2,
		'ERN' => 2,
		'ETB' => 2,
		'EUR' => 2,
		'FJD' => 2,
		'FKP' => 2,
		'GBP' => 2,
		'GEL' => 2,
		'GGP' => null,
		'GHS' => 2,
		'GIP' => 2,
		'GMD' => 2,
		'GNF' => 0,
		'GTQ' => 2,
		'GYD' => 2,
		'HKD' => 2,
		'HNL' => 2,
		'HRK' => 2,
		'HTG' => 2,
		'HUF' => 2,
		'IDR' => 2,
		'ILS' => 2,
		'IMP' => null,
		'INR' => 2,
		'IQD' => 3,
		'IRR' => 2,
		'IRT' => null,
		'ISK' => 0,
		'JEP' => null,
		'JMD' => 2,
		'JOD' => 3,
		'JPY' => 0,
		'KES' => 2,
		'KGS' => 2,
		'KHR' => 2,
		'KMF' => 0,
		'KPW' => 2,
		'KRW' => 0,
		'KWD' => 3,
		'KYD' => 2,
		'KZT' => 2,
		'LAK' => 2,
		'LBP' => 2,
		'LKR' => 2,
		'LRD' => 2,
		'LSL' => 2,
		'LYD' => 3,
		'MAD' => 2,
		'MDL' => 2,
		'MGA' => 2,
		'MKD' => 2,
		'MMK' => 2,
		'MNT' => 2,
		'MOP' => 2,
		'MRU' => 2,
		'MUR' => 2,
		'MVR' => 2,
		'MWK' => 2,
		'MXN' => 2,
		'MYR' => 2,
		'MZN' => 2,
		'NAD' => 2,
		'NGN' => 2,
		'NIO' => 2,
		'NOK' => 2,
		'NPR' => 2,
		'NZD' => 2,
		'OMR' => 3,
		'PAB' => 2,
		'PEN' => 2,
		'PGK' => 2,
		'PHP' => 2,
		'PKR' => 2,
		'PLN' => 2,
		'PRB' => null,
		'PYG' => 0,
		'QAR' => 2,
		'RON' => 2,
		'RSD' => 2,
		'RUB' => 2,
		'RWF' => 0,
		'SAR' => 2,
		'SBD' => 2,
		'SCR' => 2,
		'SDG' => 2,
		'SEK' => 2,
		'SGD' => 2,
		'SHP' => 2,
		'SLL' => 2,
		'SOS' => 2,
		'SRD' => 2,
		'SSP' => 2,
		'STN' => 2,
		'SYP' => 2,
		'SZL' => 2,
		'THB' => 2,
		'TJS' => 2,
		'TMT' => 2,
		'TND' => 3,
		'TOP' => 2,
		'TRY' => 2,
		'TTD' => 2,
		'TWD' => 2,
		'TZS' => 2,
		'UAH' => 2,
		'UGX' => 0,
		'USD' => 2,
		'UYU' => 2,
		'UZS' => 2,
		'VEF' => 2,
		'VES' => 2,
		'VND' => 0,
		'VUV' => 0,
		'WST' => 2,
		'XAF' => 0,
		'XCD' => 2,
		'XOF' => 0,
		'XPF' => 0,
		'YER' => 2,
		'ZAR' => 2,
		'ZMW' => 2,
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
		$declarations = self::capability_declarations( self::$negotiated_version );
		$capabilities = array( $capability => array( $declarations[ $capability ] ?? array( 'version' => self::$negotiated_version ) ) );

		foreach ( $declarations as $name => $declaration ) {
			if ( in_array( $capability, $declaration['extends'] ?? array(), true ) ) {
				$capabilities[ $name ] = array( $declaration );
			}
		}

		return array(
			'version'      => self::$negotiated_version,
			'status'       => $status,
			'capabilities' => $capabilities,
		);
	}

	/**
	 * Spec and schema references for every capability the store serves, keyed by capability name.
	 *
	 * @param string $version UCP version the references are for.
	 * @return array
	 */
	public static function capability_declarations( string $version = self::VERSION ): array {
		// Versions after VERSION publish these pages under `shopping/`, and the extensions under `shopping/extensions/`.
		$moved = self::VERSION !== $version;
		$spec  = 'https://ucp.dev/' . $version . '/specification/' . ( $moved ? 'shopping/' : '' );

		$declarations = array(
			self::CAPABILITY_CATALOG_SEARCH => array(
				'version' => $version,
				'spec'    => $spec . 'catalog/search',
				'schema'  => 'https://ucp.dev/' . $version . '/schemas/shopping/catalog_search.json',
			),
			self::CAPABILITY_CATALOG_LOOKUP => array(
				'version' => $version,
				'spec'    => $spec . 'catalog/lookup',
				'schema'  => 'https://ucp.dev/' . $version . '/schemas/shopping/catalog_lookup.json',
			),
			self::CAPABILITY_CART           => array(
				'version' => $version,
				'spec'    => $spec . 'cart',
				'schema'  => 'https://ucp.dev/' . $version . '/schemas/shopping/cart.json',
			),
			self::CAPABILITY_CHECKOUT       => array(
				'version' => $version,
				'spec'    => $spec . 'checkout',
				'schema'  => 'https://ucp.dev/' . $version . '/schemas/shopping/checkout.json',
			),
		);

		if ( ! self::is_checkout_enabled() ) {
			unset( $declarations[ self::CAPABILITY_CHECKOUT ] );
		}

		// A store with coupons turned off has no code to apply.
		if ( wc_coupons_enabled() ) {
			$declarations[ self::CAPABILITY_DISCOUNT ] = array(
				'version' => $version,
				'extends' => array_values( array_intersect( array( self::CAPABILITY_CART, self::CAPABILITY_CHECKOUT ), array_keys( $declarations ) ) ),
				'spec'    => $spec . ( $moved ? 'extensions/' : '' ) . 'discount',
				'schema'  => 'https://ucp.dev/' . $version . '/schemas/shopping/discount.json',
			);
		}

		if ( $moved && isset( $declarations[ self::CAPABILITY_CHECKOUT ] ) && wc_shipping_enabled() ) {
			$declarations[ self::CAPABILITY_FULFILLMENT ] = array(
				'version' => $version,
				'extends' => array( self::CAPABILITY_CHECKOUT ),
				'spec'    => $spec . 'extensions/fulfillment',
				'schema'  => 'https://ucp.dev/' . $version . '/schemas/shopping/fulfillment.json',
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
	 * Capabilities each version after VERSION is served for, by version.
	 *
	 * A capability joins a version's list as its routes learn that version; until then the version is refused.
	 *
	 * @return array<string, array<int, string>>
	 */
	private static function later_versions(): array {
		return array(
			'2026-08-25' => array( self::CAPABILITY_CHECKOUT ),
		);
	}

	/**
	 * Versions a capability's routes serve, VERSION first.
	 *
	 * @since 11.5.0
	 *
	 * @param string $capability One of the CAPABILITY_* constants.
	 * @return array<int, string>
	 */
	public static function served_versions( string $capability ): array {
		$versions = array( self::VERSION );

		// Temporary: removed once they are served by default.
		if ( FeaturesUtil::feature_is_enabled( 'ucp_multi_version' ) ) {
			foreach ( self::later_versions() as $version => $capabilities ) {
				if ( in_array( $capability, $capabilities, true ) ) {
					$versions[] = $version;
				}
			}
		}

		return $versions;
	}

	/**
	 * Version the current request is served under, as settled by refuse_unsupported_version().
	 *
	 * @since 11.5.0
	 *
	 * @return string
	 */
	public static function negotiated_version(): string {
		return self::$negotiated_version;
	}

	/**
	 * Whether the current request is served with the fulfillment extension.
	 *
	 * @since 11.6.0
	 *
	 * @return bool
	 */
	public static function is_fulfillment_served(): bool {
		return isset( self::capability_declarations( self::$negotiated_version )[ self::CAPABILITY_FULFILLMENT ] );
	}

	/**
	 * Settle the version a request is served under, refusing one the capability's routes do not serve.
	 *
	 * The version is the one the `UCP-Agent` header names, and VERSION when it names none.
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
		// Reset first: the slot is per-process, and the refusal below must not carry an earlier request's version.
		self::$negotiated_version = self::VERSION;

		$version = self::quoted_header_parameter( (string) $request->get_header( 'UCP-Agent' ), 'version' );
		$served  = self::served_versions( $capability );

		if ( '' === $version || in_array( $version, $served, true ) ) {
			self::$negotiated_version = '' === $version ? self::VERSION : $version;
			return null;
		}

		return self::error_response(
			$capability,
			'version_unsupported',
			sprintf(
				/* translators: 1: protocol version the agent asked for, 2: protocol versions the store implements, comma separated. */
				_n(
					'UCP version %1$s is not supported. This store implements version %2$s.',
					'UCP version %1$s is not supported. This store implements versions %2$s.',
					count( $served ),
					'woocommerce'
				),
				$version,
				implode( ', ', $served )
			),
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
	 * Name a variation as the catalog does: its id, then the values chosen for the attributes
	 * it leaves as "Any", e.g. `123:pa_size=large&pa_color=red`.
	 *
	 * @param int   $variation_id Variation id.
	 * @param array $attributes Attribute values by `attribute_` key; only "Any" attributes are read.
	 * @return string
	 */
	public static function variant_id( int $variation_id, array $attributes ): string {
		$chosen = array();

		foreach ( wc_get_product_variation_attributes( $variation_id ) as $key => $own ) {
			if ( '' === $own && '' !== (string) ( $attributes[ $key ] ?? '' ) ) {
				$chosen[ substr( $key, strlen( 'attribute_' ) ) ] = (string) $attributes[ $key ];
			}
		}

		return $variation_id . ( $chosen ? ':' . http_build_query( $chosen, '', '&', PHP_QUERY_RFC3986 ) : '' );
	}

	/**
	 * Split a variant id into its product id and the attribute values it carries.
	 *
	 * @param string $id Product or variant id.
	 * @return array{0: int, 1: array<string, string>} Product id, 0 when malformed, and values by `attribute_` key.
	 */
	public static function parse_variant_id( string $id ): array {
		$parts = explode( ':', $id, 2 );
		$query = $parts[1] ?? '';

		// parse_str() warns past max_input_vars; no product has this many attributes.
		if ( substr_count( $query, '&' ) >= 100 ) {
			return array( 0, array() );
		}

		parse_str( $query, $values );

		$attributes = array();
		foreach ( $values as $key => $value ) {
			if ( is_string( $value ) ) {
				$attributes[ 'attribute_' . $key ] = $value;
			}
		}

		return array( ctype_digit( $parts[0] ) ? (int) $parts[0] : 0, $attributes );
	}

	/**
	 * Resolve a catalog id to the product it identifies.
	 *
	 * A variant id must meet the cart's rules: canonical form, an offered value for every
	 * "Any" attribute or for none, and no earlier variation matching the same values.
	 *
	 * @param string $id Product or variant id.
	 * @return array{product: \WC_Product, id: string}|null The product and its canonical id, or null when nothing matched.
	 */
	public static function resolve_variant_id( string $id ): ?array {
		list( $product_id, $values ) = self::parse_variant_id( $id );

		$product   = wc_get_product( $product_id );
		$canonical = self::variant_id( $product_id, $values );

		// Leading zeros aside, only the id the catalog hands out resolves.
		if ( ! $product instanceof \WC_Product || $product_id . (string) strstr( $id, ':' ) !== $canonical ) {
			return null;
		}

		if ( $product instanceof \WC_Product_Variation && $values ) {
			$variation = array_merge( wc_get_product_variation_attributes( $product_id ), $values );
			$parent    = wc_get_product( $product->get_parent_id() );
			$offered   = $parent instanceof \WC_Product ? $parent->get_attributes() : array();

			foreach ( $values as $key => $value ) {
				$attribute = $offered[ substr( $key, strlen( 'attribute_' ) ) ] ?? null;

				if ( ! $attribute instanceof \WC_Product_Attribute || ! in_array( $value, array_map( 'strval', $attribute->get_slugs() ), true ) ) {
					return null;
				}
			}

			if ( in_array( '', $variation, true ) || wc_get_container()->get( VariationMatcher::class )->has_earlier_match( $product, $variation ) ) {
				return null;
			}
		}

		return array(
			'product' => $product,
			'id'      => $canonical,
		);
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
	 * @return int|null Null for a code ISO 4217 doesn't define or this class doesn't know, such as one added by a plugin.
	 */
	public static function currency_minor_unit( string $currency ): ?int {
		return self::CURRENCY_MINOR_UNITS[ strtoupper( $currency ) ] ?? null;
	}

	/**
	 * Get a currency's minor unit when the number of decimals amounts are given in differs from it.
	 *
	 * @since 11.5.0
	 *
	 * @param string $currency Currency code.
	 * @param int    $decimals Number of decimals the amounts are given in.
	 * @return int|null Null when they match, or when the currency's minor unit is unknown.
	 */
	public static function mismatched_minor_unit( string $currency, int $decimals ): ?int {
		$minor_unit = self::currency_minor_unit( $currency );
		return null !== $minor_unit && $decimals !== $minor_unit ? $minor_unit : null;
	}

	/**
	 * Build the warning a UCP response carries while its amounts are not in their currency's minor unit.
	 *
	 * @since 11.5.0
	 *
	 * @param string $currency Currency code of the amounts.
	 * @param int    $decimals Number of decimals the amounts are given in.
	 * @return array|null Null when the amounts are in the minor unit.
	 */
	public static function minor_unit_warning( string $currency, int $decimals ): ?array {
		$minor_unit = self::mismatched_minor_unit( $currency, $decimals );
		if ( null === $minor_unit ) {
			return null;
		}

		return array(
			'type'         => 'warning',
			'code'         => 'amounts_not_in_minor_unit',
			'content'      => sprintf(
				/* translators: 1: number of decimals the amounts are given in, 2: currency code, 3: the currency's ISO 4217 minor unit. */
				__( 'Amounts in this response are in %1$d decimals, but the minor unit of %2$s is %3$d decimals, so they may be misread.', 'woocommerce' ),
				$decimals,
				$currency,
				$minor_unit
			),
			'content_type' => 'plain',
		);
	}
}
