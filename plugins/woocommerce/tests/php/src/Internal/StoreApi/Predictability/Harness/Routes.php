<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Internal\StoreApi\Predictability\Harness;

/**
 * Names Store API cart routes the way the model does.
 */
class Routes {

	/**
	 * Route identifiers by the pattern of their path under /wc/store/v1.
	 *
	 * @var array<string, string>
	 */
	const PATTERNS = array(
		'#^/cart$#'                      => 'cart',
		'#^/cart/add-item$#'             => 'cart/add-item',
		'#^/cart/update-item$#'          => 'cart/update-item',
		'#^/cart/remove-item$#'          => 'cart/remove-item',
		'#^/cart/apply-coupon$#'         => 'cart/apply-coupon',
		'#^/cart/remove-coupon$#'        => 'cart/remove-coupon',
		'#^/cart/coupons$#'              => 'cart/coupons',
		'#^/cart/coupons/[^/]+$#'        => 'cart/coupons/{code}',
		'#^/cart/items$#'                => 'cart/items',
		'#^/cart/items/[^/]+$#'          => 'cart/items/{key}',
		'#^/cart/select-shipping-rate$#' => 'cart/select-shipping-rate',
		'#^/cart/update-customer$#'      => 'cart/update-customer',
		'#^/cart/extensions$#'           => 'cart/extensions',
		'#^/batch$#'                     => 'batch',
	);

	/**
	 * The route identifier of a Store API path, such as "cart/items/{key}" for "/wc/store/v1/cart/items/abc".
	 *
	 * @param string $path Path, with or without the /wc/store/v1 prefix.
	 * @return string The identifier, or the path itself when it is not a cart route.
	 */
	public static function identify( string $path ): string {
		$relative = preg_replace( '#^/wc/store(/v1)?#', '', untrailingslashit( (string) wp_parse_url( $path, PHP_URL_PATH ) ) );
		foreach ( self::PATTERNS as $pattern => $route ) {
			if ( preg_match( $pattern, $relative ) ) {
				return $route;
			}
		}
		return $path;
	}
}
