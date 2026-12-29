<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\POS\StoreApi;

use Automattic\WooCommerce\Internal\POS\StoreApi\Routes\AbstractPosRoute;
use Automattic\WooCommerce\Internal\POS\StoreApi\Routes\Batch;
use Automattic\WooCommerce\Internal\POS\StoreApi\Routes\Cart;
use Automattic\WooCommerce\Internal\POS\StoreApi\Routes\CartAddFee;
use Automattic\WooCommerce\Internal\POS\StoreApi\Routes\CartAddItems;
use Automattic\WooCommerce\Internal\POS\StoreApi\Routes\CartApplyCoupon;
use Automattic\WooCommerce\Internal\POS\StoreApi\Routes\CartRemoveCoupon;
use Automattic\WooCommerce\Internal\POS\StoreApi\Routes\CartRemoveFee;
use Automattic\WooCommerce\Internal\POS\StoreApi\Routes\CartRemoveItem;
use Automattic\WooCommerce\Internal\POS\StoreApi\Routes\CartUpdateItem;
use Automattic\WooCommerce\Internal\POS\StoreApi\Routes\Checkout;
use Automattic\WooCommerce\Internal\RegisterHooksInterface;
use Automattic\WooCommerce\StoreApi\SchemaController;
use Automattic\WooCommerce\StoreApi\StoreApi;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the POS Store API: the `wc/internal/pos/v1` routes and the request context they rely on.
 *
 * @since 11.5.0
 * @internal
 */
class PosStoreApi implements RegisterHooksInterface {

	/**
	 * The POS route classes.
	 *
	 * @var array<int, class-string<AbstractPosRoute>>
	 */
	private const ROUTES = array(
		Batch::class,
		Cart::class,
		CartAddFee::class,
		CartAddItems::class,
		CartApplyCoupon::class,
		CartRemoveCoupon::class,
		CartRemoveFee::class,
		CartRemoveItem::class,
		CartUpdateItem::class,
		Checkout::class,
	);

	/**
	 * Register the hooks.
	 *
	 * @since 11.5.0
	 */
	public function register(): void {
		Context::register();
		CartFees::register();
		Policies::register();
		AbandonedCheckouts::register();
		add_action( 'rest_api_init', array( $this, 'handle_rest_api_init' ) );
	}

	/**
	 * Handle the rest_api_init hook.
	 *
	 * @internal
	 */
	public function handle_rest_api_init(): void {
		if ( wc_rest_should_load_namespace( AbstractPosRoute::ROUTE_NAMESPACE ) ) {
			$this->register_routes();
		}
	}

	/**
	 * Register the POS routes with the REST server.
	 *
	 * @since 11.5.0
	 */
	public function register_routes(): void {
		$schema_controller = StoreApi::container()->get( SchemaController::class );

		foreach ( self::ROUTES as $route_class ) {
			$route = new $route_class( $schema_controller, $schema_controller->get( $route_class::SCHEMA_TYPE, $route_class::SCHEMA_VERSION ) );
			$path  = $route->get_path();

			if ( $path ) {
				register_rest_route( AbstractPosRoute::ROUTE_NAMESPACE, $path, $route->get_args() );
			}
		}
	}
}
