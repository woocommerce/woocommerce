<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\POS\StoreApi\Routes;

use Automattic\WooCommerce\Internal\POS\StoreApi\CartSessionLoader;
use Automattic\WooCommerce\Internal\POS\StoreApi\CartToken;
use Automattic\WooCommerce\Internal\POS\StoreApi\OperatorSwap;
use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\StoreApi\Routes\V1\AbstractCartRoute;
use Automattic\WooCommerce\StoreApi\SchemaController;
use Automattic\WooCommerce\StoreApi\Utilities\CartTokenUtils;
use Automattic\WooCommerce\StoreApi\Schemas\V1\AbstractSchema;

defined( 'ABSPATH' ) || exit;

/**
 * Base of the POS Store API routes.
 *
 * Reuses the Store API cart route's cart handling, error handling and schemas. Owns what POS does
 * differently: the namespace, the permission check, no nonce, the POS cart token and session, and
 * the swap to a guest around the handler.
 *
 * @since 11.5.0
 * @internal
 */
abstract class AbstractPosRoute extends AbstractCartRoute {

	/**
	 * Namespace of the POS Store API routes.
	 */
	public const ROUTE_NAMESPACE = 'wc/internal/pos/v1';

	/**
	 * Route namespace.
	 *
	 * @var string
	 */
	protected $namespace = self::ROUTE_NAMESPACE;

	/**
	 * Loader of the POS cart session.
	 *
	 * @var CartSessionLoader
	 */
	private CartSessionLoader $session_loader;

	/**
	 * The cart session loaded for the request being handled, or null when none is loaded.
	 *
	 * @var array{session_id: string, expiration: int}|null
	 */
	private ?array $cart_session = null;

	/**
	 * Whether the request being handled asked the loader for a session, so the loader has a token to restore.
	 *
	 * @var bool
	 */
	private bool $session_load_started = false;

	/**
	 * Constructor.
	 *
	 * @param SchemaController $schema_controller Schema Controller instance.
	 * @param AbstractSchema   $schema Schema class for this route.
	 */
	public function __construct( SchemaController $schema_controller, AbstractSchema $schema ) {
		parent::__construct( $schema_controller, $schema );

		$this->session_loader = wc_get_container()->get( CartSessionLoader::class );
	}

	/**
	 * Permission callback of every POS route: the operator must be able to manage WooCommerce.
	 *
	 * @since 11.5.0
	 *
	 * @return true|\WP_Error
	 */
	public function check_permission() {
		if ( current_user_can( 'manage_woocommerce' ) ) {
			return true;
		}

		return new \WP_Error(
			'woocommerce_pos_cannot_access',
			__( 'Sorry, you are not allowed to use Point of Sale.', 'woocommerce' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * Get the route response, doing all the work as a guest.
	 *
	 * The swap starts before the session and cart load, which would otherwise be keyed on the operator.
	 * A route that only dispatches other POS routes, like batch, overrides this without swapping: each
	 * of its steps swaps on its own, after its own permission check has seen the operator.
	 *
	 * @since 11.5.0
	 *
	 * @param \WP_REST_Request $request Request object.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return \WP_REST_Response
	 */
	public function get_response( \WP_REST_Request $request ) {
		return OperatorSwap::run_as_guest(
			function () use ( $request ) {
				$this->cart_session         = null;
				$this->session_load_started = false;

				try {
					return parent::get_response( $request );
				} finally {
					$this->restore_request_cart_token();
				}
			}
		);
	}

	/**
	 * The user id of the operator who sent the request being handled.
	 *
	 * @since 11.5.0
	 */
	protected function get_operator_id(): int {
		return OperatorSwap::get_operator_id();
	}

	/**
	 * Delete the cart session of the request being handled. The response then carries no cart token.
	 *
	 * @since 11.5.0
	 */
	protected function discard_cart_session(): void {
		$this->session_loader->discard();
		$this->cart_session = null;
	}

	/**
	 * Run a callback as if the request had arrived without a cart token.
	 *
	 * @since 11.5.0
	 *
	 * @template T
	 * @param callable(): T $callback The work to do.
	 * @return T
	 */
	protected function without_request_cart_token( callable $callback ) {
		$token = CartTokenUtils::get_request_cart_token();
		// phpcs:ignore WooCommerceStoreApi.StoreApi.CartTokenSource.ServerSuperglobal -- Clearing the slot, not reading the token from it.
		unset( $_SERVER['HTTP_CART_TOKEN'] );

		try {
			return $callback();
		} finally {
			if ( '' !== $token ) {
				// phpcs:ignore WooCommerceStoreApi.StoreApi.CartTokenSource.ServerSuperglobalWrite -- Restoring the value the request arrived with.
				$_SERVER['HTTP_CART_TOKEN'] = $token;
			}
		}
	}

	/**
	 * Put the request's own cart token back, if this request swapped it for the session handler.
	 */
	private function restore_request_cart_token(): void {
		if ( $this->session_load_started ) {
			$this->session_loader->restore();
			$this->session_load_started = false;
		}
	}

	/**
	 * Load the cart session the POS cart token names.
	 *
	 * Unlike the web routes, quantities are not lowered to the stock left: POS decides what stock means.
	 *
	 * @param \WP_REST_Request $request Request object.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 *
	 * @throws RouteException When the cart token is invalid, expired or not a POS token.
	 * @throws \Throwable When the cart cannot be loaded.
	 *
	 * @return void
	 */
	protected function load_cart_session( \WP_REST_Request $request ) {
		$this->session_load_started = true;
		$this->cart_session         = $this->session_loader->load( $this->cart_controller );
	}

	/**
	 * Report a refused cart token as what it is, and anything else as the web routes do.
	 *
	 * @param \Throwable $error The error that occurred while loading the cart session.
	 * @return \WP_REST_Response
	 */
	protected function get_cart_session_error_response( \Throwable $error ) {
		if ( $error instanceof RouteException ) {
			return $this->error_to_response(
				$this->get_route_error_response( $error->getErrorCode(), $error->getMessage(), $error->getCode(), $error->getAdditionalData() )
			);
		}

		return parent::get_cart_session_error_response( $error );
	}

	/**
	 * POS requests carry no nonce.
	 *
	 * Safe because the cookie session is never read: the cart is reached only through a POS cart
	 * token, and core REST applies its own cookie nonce rule to cookie-authenticated requests.
	 *
	 * @param \WP_REST_Request $request Request object.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return bool
	 */
	protected function requires_nonce( \WP_REST_Request $request ) {
		return false;
	}

	/**
	 * Add the POS response headers. The web routes' nonce and user headers are left out.
	 *
	 * @param \WP_REST_Response $response The response object.
	 * @return \WP_REST_Response
	 */
	protected function add_response_headers( \WP_REST_Response $response ) {
		$response->header( 'Cache-Control', 'no-store' );

		$cart_token = $this->get_cart_token();

		if ( null !== $cart_token && WC()->cart instanceof \WC_Cart ) {
			$response->header( 'Cart-Token', $cart_token );
			$response->header( 'Cart-Hash', WC()->cart->get_cart_hash() );
		}

		return $response;
	}

	/**
	 * The POS cart token of the session loaded for this request.
	 *
	 * It keeps the session's expiration, so a token never outlives the session row it names.
	 *
	 * @return string|null Null when no session was loaded, as for a refused token.
	 */
	protected function get_cart_token() {
		if ( null === $this->cart_session ) {
			return null;
		}

		return CartToken::create( $this->cart_session['session_id'], $this->cart_session['expiration'] );
	}
}
